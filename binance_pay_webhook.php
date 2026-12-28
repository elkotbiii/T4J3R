<?php
/**
 * Binance Pay webhook inbox.
 *
 * Public endpoint: /binance_pay_webhook.php
 * This endpoint verifies and durably stores provider events only. It NEVER
 * credits a customer wallet. A separately reviewed reconciler must match the
 * merchant order and atomically apply the wallet ledger before auto-credit.
 */
declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/binance_pay.php';

function binance_webhook_respond(int $status, string $code): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(
        binance_pay_webhook_ack_payload($status, $code),
        JSON_UNESCAPED_SLASHES
    );
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    binance_webhook_respond(405, 'METHOD_NOT_ALLOWED');
}

$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($contentLength > 262144) {
    binance_webhook_respond(413, 'PAYLOAD_TOO_LARGE');
}

$rawBody = file_get_contents('php://input');
if (!is_string($rawBody) || $rawBody === '' || strlen($rawBody) > 262144) {
    binance_webhook_respond(400, 'EMPTY_OR_INVALID_BODY');
}

$headers = function_exists('getallheaders') ? getallheaders() : [];
if (!is_array($headers)) $headers = [];
foreach ($_SERVER as $name => $value) {
    if (str_starts_with($name, 'HTTP_')) {
        $headerName = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($name, 5)))));
        $headers[$headerName] = $value;
    }
}
if (isset($_SERVER['CONTENT_TYPE'])) $headers['Content-Type'] = $_SERVER['CONTENT_TYPE'];

$apiKey = defined('BINANCE_PAY_API_KEY') ? BINANCE_PAY_API_KEY : '';
$secretKey = defined('BINANCE_PAY_SECRET_KEY') ? BINANCE_PAY_SECRET_KEY : '';
if ($apiKey === '' || $secretKey === '') {
    binance_webhook_respond(503, 'BINANCE_API_CREDENTIALS_NOT_CONFIGURED');
}
$newSerial = binance_pay_header($headers, 'BinancePay-Certificate-SN-New');
$legacySerial = binance_pay_header($headers, 'BinancePay-Certificate-SN');
$requestedSerial = $newSerial !== '' ? $newSerial : $legacySerial;

$db = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
if ($db->connect_errno) binance_webhook_respond(503, 'DATABASE_UNAVAILABLE');
$db->set_charset('utf8mb4');
try {
    $certificates = binance_pay_load_certificate_cache(
        $db,
        $apiKey,
        $secretKey,
        $requestedSerial
    );
} catch (Throwable $e) {
    $db->close();
    binance_webhook_respond(503, 'CERTIFICATE_REFRESH_FAILED');
}
if (!isset($certificates[$requestedSerial])) {
    $db->close();
    binance_webhook_respond(401, 'UNKNOWN_CERTIFICATE');
}

$verified = binance_pay_verify_webhook_signature($headers, $rawBody, $certificates);
if (empty($verified['valid'])) {
    binance_webhook_respond(401, 'SIGNATURE_REJECTED');
}

$event = json_decode($rawBody, true);
$eventType = (string) ($event['bizType'] ?? '');
$status = (string) ($event['bizStatus'] ?? '');
$validPaymentEvent = $eventType === 'PAY' && in_array($status, ['PAY_SUCCESS', 'PAY_CLOSED'], true);
$validRefundEvent = $eventType === 'PAY_REFUND' && in_array($status, ['REFUND_SUCCESS', 'REFUND_REJECTED'], true);
if (!is_array($event) || (!$validPaymentEvent && !$validRefundEvent)) {
    binance_webhook_respond(400, 'UNSUPPORTED_EVENT');
}

$data = $event['data'] ?? null;
if (is_string($data)) $data = json_decode($data, true);
if (!is_array($data)) binance_webhook_respond(400, 'INVALID_EVENT_DATA');

$merchantTradeNo = trim((string) ($data['merchantTradeNo'] ?? ''));
$amount = trim((string) ($data['totalFee'] ?? ''));
$currency = strtoupper(trim((string) ($data['currency'] ?? '')));
$transactionId = '';
$refundInfo = null;
if ($validPaymentEvent) {
    $transactionId = trim((string) ($data['transactionId'] ?? ''));
} else {
    $refundInfo = $data['refundInfo'] ?? null;
    if (is_string($refundInfo)) $refundInfo = json_decode($refundInfo, true);
    if ($refundInfo !== null && !is_array($refundInfo)) {
        binance_webhook_respond(400, 'INVALID_REFUND_INFO');
    }
    if (is_array($refundInfo)) {
        $transactionId = trim((string) ($refundInfo['refundRequestId'] ?? ''));
    } elseif ($status === 'REFUND_REJECTED') {
        // Binance documents refundInfo as optional. For a rejected refund
        // without details, bizIdStr identifies the original prepay order.
        $transactionId = trim((string) ($event['bizIdStr'] ?? ''));
    }
}

if ($merchantTradeNo === '' || strlen($merchantTradeNo) > 32
    || !preg_match('/^[A-Za-z0-9]+$/D', $merchantTradeNo)
    || $amount === '' || !preg_match('/^(?:0|[1-9][0-9]*)(?:\\.[0-9]{1,8})?$/D', $amount)
    || $currency !== 'USDT'
    || ($validRefundEvent && $transactionId === '')
    || ($status === 'PAY_SUCCESS' && $transactionId === '')
    || strlen($transactionId) > ($validRefundEvent ? 64 : 128)) {
    binance_webhook_respond(400, 'INVALID_PROVIDER_EVENT_FIELDS');
}
if ($status === 'REFUND_SUCCESS' && !is_array($refundInfo)) {
    binance_webhook_respond(400, 'INCOMPLETE_REFUND_INFO');
}
if (is_array($refundInfo)) {
    foreach (['prepayId', 'orderAmount', 'refundAmount', 'refundedAmount'] as $requiredRefundField) {
        if (!isset($refundInfo[$requiredRefundField]) || !is_scalar($refundInfo[$requiredRefundField])) {
            binance_webhook_respond(400, 'INCOMPLETE_REFUND_INFO');
        }
    }
}

$serial = (string) ($verified['certificate_serial'] ?? '');

try {
    $stored = binance_pay_store_event(
        $db,
        $serial,
        $merchantTradeNo,
        $transactionId,
        $status,
        $amount,
        $currency,
        $rawBody,
        $eventType
    );
} catch (Throwable $e) {
    $db->close();
    binance_webhook_respond(503, 'INBOX_WRITE_FAILED');
}

if ($stored === 'conflict') {
    $db->close();
    binance_webhook_respond(409, 'EVENT_KEY_CONFLICT');
}

try {
    if ($validPaymentEvent) {
        $reconciliation = binance_pay_reconcile_order_event(
            $db,
            $merchantTradeNo,
            $amount,
            $currency,
            $status,
            $transactionId
        );
    } elseif ($status === 'REFUND_REJECTED' && !is_array($refundInfo)) {
        // Record the final rejection without changing the payment order.
        $reconciliation = 'refund_rejected';
    } else {
        $reconciliation = binance_pay_reconcile_refund_event(
            $db,
            $merchantTradeNo,
            (string) $refundInfo['prepayId'],
            $transactionId,
            (string) $refundInfo['orderAmount'],
            (string) $refundInfo['refundAmount'],
            (string) $refundInfo['refundedAmount'],
            $currency,
            $status,
            $amount
        );
    }
    $eventKey = hash('sha256', implode("\n", [
        'BINANCE_PAY', $eventType, $merchantTradeNo, $transactionId, $status
    ]));
    $processingStatus = match ($reconciliation) {
        'matched', 'duplicate' => 'payment_matched',
        'closed' => 'closed',
        'refund_rejected' => 'refund_rejected',
        default => 'review_required',
    };
    $mark = $db->prepare('UPDATE binance_pay_webhook_events SET processing_status=? WHERE event_key=?');
    if (!$mark) throw new RuntimeException('Could not update webhook reconciliation status.');
    $mark->bind_param('ss', $processingStatus, $eventKey);
    if (!$mark->execute()) throw new RuntimeException('Could not update webhook reconciliation status.');
    $mark->close();
} catch (Throwable $e) {
    $db->close();
    binance_webhook_respond(503, 'RECONCILIATION_PENDING');
}
$db->close();

// Binance retries are acknowledged only after durable storage and local
// order matching. Wallet credit is intentionally not performed here.
binance_webhook_respond(200, 'SUCCESS');
