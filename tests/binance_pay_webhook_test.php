<?php
require_once __DIR__ . '/../binance_pay.php';

$passed = 0;
$check = static function (bool $condition, string $label) use (&$passed): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $passed++;
};

$successAck = binance_pay_webhook_ack_payload(200, 'SUCCESS');
$failureAck = binance_pay_webhook_ack_payload(503, 'DATABASE_UNAVAILABLE');
$check(
    $successAck === ['returnCode' => 'SUCCESS', 'returnMessage' => null]
        && $failureAck === ['returnCode' => 'FAIL', 'returnMessage' => 'DATABASE_UNAVAILABLE'],
    'webhook acknowledgement uses Binance returnCode and returnMessage envelope'
);

$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
if ($key === false) throw new RuntimeException('Could not generate ephemeral RSA key for test.');
$details = openssl_pkey_get_details($key);
if (!is_array($details) || empty($details['key'])) throw new RuntimeException('Could not export ephemeral public key.');
$publicPem = $details['key'];

$timestamp = '1800000000000';
$now = 1800000000000;
$nonce = 'AbCdEf0123456789AbCdEf0123456789';
$body = '{"bizType":"PAY","bizStatus":"PAY_SUCCESS","data":"{}"}';
$payload = $timestamp . "\n" . $nonce . "\n" . $body . "\n";
$signature = '';
if (!openssl_sign($payload, $signature, $key, OPENSSL_ALGO_SHA256)) {
    throw new RuntimeException('Could not sign test payload.');
}
$encoded = base64_encode($signature);
$newSerial = '0123456789ABCDEF0123456789ABCDEF';

$newHeaders = [
    'binancepay-timestamp' => $timestamp,
    'BINANCEPAY-NONCE' => $nonce,
    'BinancePay-Certificate-SN-New' => $newSerial,
    'BinancePay-Signature-New' => $encoded,
];
$valid = binance_pay_verify_webhook_signature($newHeaders, $body, [$newSerial => $publicPem], $now);
$check(!empty($valid['valid']) && $valid['certificate_serial'] === $newSerial, 'new Binance certificate signature verifies case-insensitive headers');

$legacyHeaders = [
    'BinancePay-Timestamp' => $timestamp,
    'BinancePay-Nonce' => $nonce,
    'BinancePay-Certificate-SN' => 'legacy-serial',
    'BinancePay-Signature' => $encoded,
];
$legacy = binance_pay_verify_webhook_signature($legacyHeaders, $body, ['legacy-serial' => $publicPem], $now);
$check(!empty($legacy['valid']), 'legacy signature verifies during documented transition');

$tampered = binance_pay_verify_webhook_signature($newHeaders, $body . ' ', [$newSerial => $publicPem], $now);
$check(empty($tampered['valid']) && $tampered['reason'] === 'signature_mismatch', 'tampered raw body is rejected');

$stale = binance_pay_verify_webhook_signature($newHeaders, $body, [$newSerial => $publicPem], $now + 300001);
$check(empty($stale['valid']) && $stale['reason'] === 'stale_timestamp', 'timestamp outside five-minute window is rejected');

$unknown = binance_pay_verify_webhook_signature($newHeaders, $body, [], $now);
$check(empty($unknown['valid']) && $unknown['reason'] === 'unknown_certificate', 'unknown certificate serial is rejected');

$partialNewHeaders = $legacyHeaders;
$partialNewHeaders['BinancePay-Certificate-SN-New'] = $newSerial;
$partial = binance_pay_verify_webhook_signature($partialNewHeaders, $body, ['legacy-serial' => $publicPem], $now);
$check(empty($partial['valid']) && $partial['reason'] === 'incomplete_new_signature', 'partial new headers never fall back to legacy signature');

$badNonceHeaders = $newHeaders;
$badNonceHeaders['BINANCEPAY-NONCE'] = 'short';
$badNonce = binance_pay_verify_webhook_signature($badNonceHeaders, $body, [$newSerial => $publicPem], $now);
$check(empty($badNonce['valid']) && $badNonce['reason'] === 'invalid_headers', 'malformed nonce is rejected');


$apiKey = 'CI-API-IDENTITY-KEY';
$apiSecret = 'CI-API-SECRET-DO-NOT-USE';
$requestBody = '{}';
$apiTimestamp = 1800000000000;
$apiNonce = '0123456789abcdef0123456789ABCDEF';
$apiHeaders = binance_pay_api_headers($apiKey, $apiSecret, $requestBody, $apiTimestamp, $apiNonce);
$expectedApiSignature = strtoupper(hash_hmac(
    'sha512',
    $apiTimestamp . "\n" . $apiNonce . "\n" . $requestBody . "\n",
    $apiSecret
));
$check(
    $apiHeaders['BinancePay-Signature'] === $expectedApiSignature
        && $apiHeaders['BinancePay-Certificate-SN'] === $apiKey,
    'Binance API certificate request uses the documented HMAC-SHA512 signature'
);

$certificateResponse = json_encode([
    'status' => 'SUCCESS',
    'data' => [['certSerial' => $newSerial, 'certPublic' => $publicPem]],
]);
$parsedCertificates = binance_pay_parse_certificates_response($certificateResponse);
$check(
    isset($parsedCertificates[$newSerial])
        && $parsedCertificates[$newSerial] === trim($publicPem),
    'certificate API response is indexed by exact serial and validates its public key'
);

$apiRequestChecked = false;
$fetchedCertificates = binance_pay_fetch_certificate_list(
    $apiKey,
    $apiSecret,
    '/binancepay/openapi/certificates-new',
    static function (string $url, string $body, array $headers) use (
        &$apiRequestChecked,
        $apiKey,
        $apiSecret,
        $certificateResponse,
        $apiTimestamp
    ): array {
        $payload = $headers['BinancePay-Timestamp'] . "\n"
            . $headers['BinancePay-Nonce'] . "\n" . $body . "\n";
        $expected = strtoupper(hash_hmac('sha512', $payload, $apiSecret));
        $apiRequestChecked = str_ends_with($url, '/binancepay/openapi/certificates-new')
            && $body === '{}'
            && $headers['BinancePay-Certificate-SN'] === $apiKey
            && hash_equals($expected, $headers['BinancePay-Signature']);
        return ['status' => 200, 'body' => $certificateResponse];
    },
    $apiTimestamp
);
$check(
    $apiRequestChecked && isset($fetchedCertificates[$newSerial]),
    'certificate retrieval signs the exact request and parses Binance response'
);

$invalidResponseRejected = false;
try {
    binance_pay_parse_certificates_response('{"status":"FAIL","data":[]}');
} catch (RuntimeException $e) {
    $invalidResponseRejected = true;
}
$check($invalidResponseRejected, 'failed certificate API response is rejected');


$check(
    binance_pay_decimal_to_cents('10.00') === 1000
        && binance_pay_decimal_to_cents('10.00000000') === 1000
        && binance_pay_decimal_to_cents('10.25') === 1025,
    'Binance decimal amounts convert to cents without floating point'
);
$precisionRejected = false;
try {
    binance_pay_decimal_to_cents('10.001');
} catch (InvalidArgumentException $e) {
    $precisionRejected = true;
}
$check($precisionRejected, 'Binance fractional amounts below one cent are rejected');

$orderApiChecked = false;
$orderResponse = json_encode([
    'status' => 'SUCCESS',
    'data' => [
        'prepayId' => '1234567890123456789',
        'checkoutUrl' => 'https://pay.binance.com/checkout/ci-order-token',
        'totalFee' => '12.50',
        'currency' => 'USDT',
        'expireTime' => 1800003600000,
    ],
]);
$order = binance_pay_create_usdt_order(
    $apiKey,
    $apiSecret,
    'CIORDER123456789',
    1250,
    'https://example.com/binance_pay_webhook.php',
    static function (string $url, string $body, array $headers) use (
        &$orderApiChecked,
        $apiKey,
        $apiSecret,
        $orderResponse
    ): array {
        $decoded = json_decode($body, true);
        $payload = $headers['BinancePay-Timestamp'] . "\n"
            . $headers['BinancePay-Nonce'] . "\n" . $body . "\n";
        $expected = strtoupper(hash_hmac('sha512', $payload, $apiSecret));
        $orderApiChecked = str_ends_with($url, '/binancepay/openapi/v3/order')
            && ($decoded['merchantTradeNo'] ?? '') === 'CIORDER123456789'
            && ($decoded['orderAmount'] ?? '') === '12.50'
            && ($decoded['currency'] ?? '') === 'USDT'
            && $headers['BinancePay-Certificate-SN'] === $apiKey
            && hash_equals($expected, $headers['BinancePay-Signature']);
        return ['status' => 200, 'body' => $orderResponse];
    },
    1800000000000
);
$check(
    $orderApiChecked && $order['checkout_url'] === 'https://pay.binance.com/checkout/ci-order-token'
        && $order['amount_cents'] === 1250,
    'USDT order creation signs the request and validates returned checkout amount'
);

$orderMismatchRejected = false;
try {
    binance_pay_create_usdt_order(
        $apiKey,
        $apiSecret,
        'CIORDERMISMATCH',
        1250,
        'https://example.com/binance_pay_webhook.php',
        static function (): array {
            return ['status' => 200, 'body' => json_encode([
                'status' => 'SUCCESS',
                'data' => [
                    'prepayId' => '987654321',
                    'checkoutUrl' => 'https://pay.binance.com/checkout/ci',
                    'totalFee' => '12.49',
                    'currency' => 'USDT',
                ],
            ])];
        },
        1800000000000
    );
} catch (RuntimeException $e) {
    $orderMismatchRejected = true;
}
$check($orderMismatchRejected, 'Binance order with a mismatched total is rejected');


$queryApiChecked = false;
$queryResponse = json_encode([
    'status' => 'SUCCESS',
    'data' => [
        'merchantTradeNo' => 'CIQUERY123',
        'prepayId' => '1234567890123456789',
        'transactionId' => 'CI-QUERY-TXN',
        'status' => 'PAID',
        'currency' => 'USDT',
        'orderAmount' => '12.50',
        'createTime' => 1800000000000,
        'transactTime' => 1800000001000,
    ],
]);
$queriedOrder = binance_pay_query_order(
    $apiKey,
    $apiSecret,
    'CIQUERY123',
    static function (string $url, string $body, array $headers) use (
        &$queryApiChecked,
        $apiKey,
        $apiSecret,
        $queryResponse
    ): array {
        $payload = $headers['BinancePay-Timestamp'] . "\n"
            . $headers['BinancePay-Nonce'] . "\n" . $body . "\n";
        $expected = strtoupper(hash_hmac('sha512', $payload, $apiSecret));
        $queryApiChecked = str_ends_with($url, '/binancepay/openapi/v2/order/query')
            && ($decoded = json_decode($body, true))['merchantTradeNo'] === 'CIQUERY123'
            && $headers['BinancePay-Certificate-SN'] === $apiKey
            && hash_equals($expected, $headers['BinancePay-Signature']);
        return ['status' => 200, 'body' => $queryResponse];
    },
    1800000000000
);
$check(
    $queryApiChecked && $queriedOrder['status'] === 'PAID'
        && $queriedOrder['amount_cents'] === 1250
        && $queriedOrder['transaction_id'] === 'CI-QUERY-TXN',
    'Binance query order verifies local trade number and exact USDT amount'
);

$queryMismatchRejected = false;
try {
    binance_pay_query_order(
        $apiKey,
        $apiSecret,
        'CIQUERYOTHER',
        static function () use ($queryResponse): array {
            return ['status' => 200, 'body' => $queryResponse];
        },
        1800000000000
    );
} catch (RuntimeException $e) {
    $queryMismatchRejected = true;
}
$check($queryMismatchRejected, 'Binance query response for a different trade number is rejected');



$expiredQueryResponse = json_encode([
    'status' => 'SUCCESS',
    'data' => [
        'merchantTradeNo' => 'CIEXPIRED123',
        'prepayId' => 'CI-EXPIRED-PREPAY',
        'transactionId' => '',
        'status' => 'EXPIRED',
        'currency' => 'USDT',
        'orderAmount' => '12.50',
        'createTime' => 1800000000000,
        'transactTime' => 0,
    ],
]);
$expiredOrder = binance_pay_query_order(
    $apiKey,
    $apiSecret,
    'CIEXPIRED123',
    static function () use ($expiredQueryResponse): array {
        return ['status' => 200, 'body' => $expiredQueryResponse];
    },
    1800000000000
);
$check(
    $expiredOrder['status'] === 'EXPIRED'
        && $expiredOrder['amount_cents'] === 1250
        && $expiredOrder['transaction_id'] === '',
    'Binance query preserves EXPIRED as a terminal provider state without fabricating a transaction'
);

$nonPaidQueryStates = ['INITIAL', 'PENDING', 'CANCELED', 'ERROR', 'REFUNDING', 'REFUNDED', 'FULL_REFUNDED'];
foreach ($nonPaidQueryStates as $queryState) {
    $queryTradeNo = 'CISTATE' . preg_replace('/[^A-Z]/', '', $queryState);
    $stateResponse = json_encode([
        'status' => 'SUCCESS',
        'data' => [
            'merchantTradeNo' => $queryTradeNo,
            'prepayId' => 'CI-PREPAY-' . $queryState,
            'transactionId' => '',
            'status' => $queryState,
            'currency' => 'USDT',
            'orderAmount' => '12.50',
            'createTime' => 1800000000000,
            'transactTime' => 0,
        ],
    ]);
    $stateOrder = binance_pay_query_order(
        $apiKey,
        $apiSecret,
        $queryTradeNo,
        static function () use ($stateResponse): array {
            return ['status' => 200, 'body' => $stateResponse];
        },
        1800000000000
    );
    $check(
        $stateOrder['status'] === $queryState
            && $stateOrder['amount_cents'] === 1250
            && $stateOrder['transaction_id'] === '',
        'Binance query preserves ' . $queryState . ' without inventing a payment transaction'
    );
}

echo "PASS: {$passed} Binance Pay signature, certificate, and order and query checks\n";
