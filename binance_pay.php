<?php
/**
 * Binance Pay webhook signature verification primitives.
 *
 * This file intentionally does not credit wallets or acknowledge webhooks.
 * Callers must verify the provider event and atomically reconcile it to a
 * persisted merchant order before any wallet ledger mutation.
 */

/**
 * Read an HTTP header case-insensitively from a getallheaders()-style array.
 */
function binance_pay_header(array $headers, string $wanted): string
{
    foreach ($headers as $name => $value) {
        if (strcasecmp((string) $name, $wanted) === 0 && is_scalar($value)) {
            return trim((string) $value);
        }
    }
    return '';
}

/**
 * Verify Binance Pay's RSA/SHA-256 webhook signature.
 *
 * $certificates is a map of exact certificate serial => PEM public key,
 * populated from Binance's certificate query API and refreshed by the caller.
 * New headers are preferred; if either new header is present, both are
 * mandatory and legacy headers are never used as a fallback.
 */
function binance_pay_verify_webhook_signature(
    array $headers,
    string $rawBody,
    array $certificates,
    ?int $nowMilliseconds = null
): array {
    $timestamp = binance_pay_header($headers, 'BinancePay-Timestamp');
    $nonce = binance_pay_header($headers, 'BinancePay-Nonce');
    $newSerial = binance_pay_header($headers, 'BinancePay-Certificate-SN-New');
    $newSignature = binance_pay_header($headers, 'BinancePay-Signature-New');

    if ($timestamp === '' || !ctype_digit($timestamp)
        || $nonce === '' || !preg_match('/^[A-Za-z0-9]{32}$/D', $nonce)) {
        return ['valid' => false, 'reason' => 'invalid_headers'];
    }

    $nowMilliseconds ??= (int) floor(microtime(true) * 1000);
    $sentAt = (int) $timestamp;
    if ($sentAt <= 0 || abs($nowMilliseconds - $sentAt) > 300000) {
        return ['valid' => false, 'reason' => 'stale_timestamp'];
    }

    if ($newSerial !== '' || $newSignature !== '') {
        if ($newSerial === '' || $newSignature === ''
            || !preg_match('/^[A-F0-9]{32}$/D', $newSerial)) {
            return ['valid' => false, 'reason' => 'incomplete_new_signature'];
        }
        $serial = $newSerial;
        $signature = $newSignature;
    } else {
        $serial = binance_pay_header($headers, 'BinancePay-Certificate-SN');
        $signature = binance_pay_header($headers, 'BinancePay-Signature');
        if ($serial === '' || $signature === '') {
            return ['valid' => false, 'reason' => 'missing_signature'];
        }
    }

    if (!isset($certificates[$serial]) || !is_string($certificates[$serial])
        || trim($certificates[$serial]) === '') {
        return ['valid' => false, 'reason' => 'unknown_certificate'];
    }

    $decodedSignature = base64_decode($signature, true);
    if ($decodedSignature === false || $decodedSignature === '') {
        return ['valid' => false, 'reason' => 'invalid_signature_encoding'];
    }

    $publicKey = openssl_pkey_get_public($certificates[$serial]);
    if ($publicKey === false) {
        return ['valid' => false, 'reason' => 'invalid_certificate_key'];
    }

    // Binance specifies LF separators and a trailing LF after the raw body.
    $payload = $timestamp . "\n" . $nonce . "\n" . $rawBody . "\n";
    $verified = openssl_verify($payload, $decodedSignature, $publicKey, OPENSSL_ALGO_SHA256);
    if ($verified !== 1) {
        return ['valid' => false, 'reason' => 'signature_mismatch'];
    }

    return ['valid' => true, 'reason' => 'verified', 'certificate_serial' => $serial];
}


/**
 * Persist a verified Binance Pay event in the durable inbox.
 * Returns "stored", "duplicate", or "conflict". This function never credits
 * a wallet. The provider transaction identity deliberately excludes the
 * certificate serial so certificate rotation cannot create a second event.
 */
function binance_pay_store_event(
    mysqli $db,
    string $certificateSerial,
    string $merchantTradeNo,
    string $transactionId,
    string $status,
    string $amount,
    string $currency,
    string $rawBody,
    string $eventType = 'PAY'
): string {
    $validEvent = ($eventType === 'PAY' && in_array($status, ['PAY_SUCCESS', 'PAY_CLOSED'], true))
        || ($eventType === 'PAY_REFUND' && in_array($status, ['REFUND_SUCCESS', 'REFUND_REJECTED'], true));
    if ($merchantTradeNo === '' || strlen($merchantTradeNo) > 128
        || strlen($transactionId) > 128
        || !$validEvent
        || !preg_match('/^(?:0|[1-9][0-9]*)(?:\\.[0-9]{1,8})?$/D', $amount)
        || !preg_match('/^[A-Z]{3,12}$/D', $currency)
        || $rawBody === '' || strlen($rawBody) > 262144) {
        throw new InvalidArgumentException('Invalid Binance Pay event data.');
    }
    if (($eventType === 'PAY' && $status === 'PAY_SUCCESS' && $transactionId === '')
        || ($eventType === 'PAY_REFUND' && $transactionId === '')) {
        throw new InvalidArgumentException('Successful provider event requires an event reference.');
    }

    $schema = "CREATE TABLE IF NOT EXISTS binance_pay_webhook_events (
        event_key CHAR(64) NOT NULL PRIMARY KEY,
        payload_sha256 CHAR(64) NOT NULL,
        certificate_serial VARCHAR(64) NOT NULL,
        merchant_trade_no VARCHAR(128) NOT NULL,
        transaction_id VARCHAR(128) NOT NULL DEFAULT '',
        event_status VARCHAR(24) NOT NULL,
        total_fee VARCHAR(40) NOT NULL,
        currency VARCHAR(12) NOT NULL,
        raw_payload MEDIUMBLOB NOT NULL,
        processing_status VARCHAR(24) NOT NULL DEFAULT 'pending_review',
        received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_binance_trade (merchant_trade_no),
        KEY idx_binance_processing (processing_status, received_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (!$db->query($schema)) {
        throw new RuntimeException('Could not create Binance Pay inbox table.');
    }

    $eventKey = hash('sha256', implode("\n", [
        'BINANCE_PAY', $eventType, $merchantTradeNo, $transactionId, $status
    ]));
    $payloadHash = hash('sha256', $rawBody);
    $db->begin_transaction();
    try {
        $stmt = $db->prepare("INSERT INTO binance_pay_webhook_events
            (event_key,payload_sha256,certificate_serial,merchant_trade_no,transaction_id,event_status,total_fee,currency,raw_payload,processing_status)
            VALUES (?,?,?,?,?,?,?,?,?,'pending_review')
            ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)");
        if (!$stmt) throw new RuntimeException('Could not prepare Binance Pay inbox insert.');
        $stmt->bind_param(
            'sssssssss',
            $eventKey,
            $payloadHash,
            $certificateSerial,
            $merchantTradeNo,
            $transactionId,
            $status,
            $amount,
            $currency,
            $rawBody
        );
        if (!$stmt->execute()) {
            $stmt->close();
            throw new RuntimeException('Could not persist Binance Pay inbox event.');
        }
        $inserted = $stmt->affected_rows === 1;
        $stmt->close();

        $check = $db->prepare('SELECT payload_sha256 FROM binance_pay_webhook_events WHERE event_key=? LIMIT 1');
        if (!$check) throw new RuntimeException('Could not verify Binance Pay inbox event.');
        $check->bind_param('s', $eventKey);
        $check->execute();
        $row = $check->get_result()->fetch_assoc();
        $check->close();
        if (!$row || !hash_equals((string) $row['payload_sha256'], $payloadHash)) {
            $db->rollback();
            return 'conflict';
        }
        if (!$db->commit()) throw new RuntimeException('Could not commit Binance Pay inbox event.');
        return $inserted ? 'stored' : 'duplicate';
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}


/**
 * Build the authenticated Binance Pay API headers for a raw JSON body.
 * Binance Pay API requests use HMAC-SHA512; webhook notifications use RSA.
 */
function binance_pay_api_headers(
    string $apiKey,
    string $secretKey,
    string $body,
    ?int $timestampMilliseconds = null,
    ?string $nonce = null
): array {
    if ($apiKey === '' || $secretKey === '') {
        throw new InvalidArgumentException('Binance Pay API credentials are not configured.');
    }
    $timestampMilliseconds ??= (int) floor(microtime(true) * 1000);
    $nonce ??= bin2hex(random_bytes(16));
    if (!preg_match('/^[A-Za-z0-9]{32}$/D', $nonce)) {
        throw new InvalidArgumentException('Binance Pay nonce must contain 32 ASCII characters.');
    }
    $timestamp = (string) $timestampMilliseconds;
    $payload = $timestamp . "\n" . $nonce . "\n" . $body . "\n";
    $signature = strtoupper(hash_hmac('sha512', $payload, $secretKey));
    return [
        'Content-Type' => 'application/json',
        'BinancePay-Timestamp' => $timestamp,
        'BinancePay-Nonce' => $nonce,
        'BinancePay-Certificate-SN' => $apiKey,
        'BinancePay-Signature' => $signature,
    ];
}

/**
 * Parse the response from Binance's certificate query endpoint into a
 * certificate-serial => PEM map. Both the new and legacy APIs return a list.
 */
function binance_pay_parse_certificates_response(string $responseBody): array
{
    $response = json_decode($responseBody, true);
    if (!is_array($response) || ($response['status'] ?? '') !== 'SUCCESS'
        || !isset($response['data']) || !is_array($response['data'])) {
        throw new RuntimeException('Binance Pay certificate API returned an invalid response.');
    }
    $certificates = [];
    foreach ($response['data'] as $certificate) {
        if (!is_array($certificate)) continue;
        $serial = trim((string) ($certificate['certSerial'] ?? ''));
        $public = trim((string) ($certificate['certPublic'] ?? ''));
        if ($serial === '' || $public === '' || strlen($serial) > 128) continue;
        if (openssl_pkey_get_public($public) === false) continue;
        $certificates[$serial] = $public;
    }
    return $certificates;
}

/**
 * Fetch one certificate list from Binance. $httpRequest is injectable for
 * deterministic tests and must return ['status' => int, 'body' => string].
 */
function binance_pay_fetch_certificate_list(
    string $apiKey,
    string $secretKey,
    string $path,
    ?callable $httpRequest = null,
    ?int $nowMilliseconds = null
): array {
    if (!in_array($path, [
        '/binancepay/openapi/certificates-new',
        '/binancepay/openapi/certificates',
    ], true)) {
        throw new InvalidArgumentException('Unsupported Binance Pay certificate endpoint.');
    }
    $body = '{}';
    $headers = binance_pay_api_headers(
        $apiKey,
        $secretKey,
        $body,
        $nowMilliseconds,
        bin2hex(random_bytes(16))
    );
    if ($httpRequest === null) {
        $httpRequest = static function (string $url, string $requestBody, array $requestHeaders): array {
            $headerLines = [];
            foreach ($requestHeaders as $name => $value) {
                $headerLines[] = $name . ': ' . $value;
            }
            $context = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'header' => implode("\r\n", $headerLines),
                    'content' => $requestBody,
                    'timeout' => 8,
                    'ignore_errors' => true,
                    'follow_location' => 0,
                    'max_redirects' => 0,
                ],
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ],
            ]);
            $responseBody = @file_get_contents($url, false, $context);
            $status = 0;
            foreach ($http_response_header ?? [] as $line) {
                if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $match)) {
                    $status = (int) $match[1];
                }
            }
            return ['status' => $status, 'body' => is_string($responseBody) ? $responseBody : ''];
        };
    }

    $response = $httpRequest('https://bpay.binanceapi.com' . $path, $body, $headers);
    if (!is_array($response) || (int) ($response['status'] ?? 0) !== 200
        || !is_string($response['body'] ?? null)) {
        throw new RuntimeException('Binance Pay certificate API request failed.');
    }
    return binance_pay_parse_certificates_response($response['body']);
}

/**
 * Refresh both certificate generations and persist them in a DB-backed cache.
 * An empty new-certificate list is valid until Binance enables the new keys.
 */
function binance_pay_refresh_certificate_cache(
    mysqli $db,
    string $apiKey,
    string $secretKey,
    ?callable $httpRequest = null,
    ?int $nowMilliseconds = null
): array {
    $nowMilliseconds ??= (int) floor(microtime(true) * 1000);
    $schema = "CREATE TABLE IF NOT EXISTS binance_pay_certificate_cache (
        cert_serial VARCHAR(128) NOT NULL PRIMARY KEY,
        cert_public MEDIUMTEXT NOT NULL,
        cert_generation VARCHAR(16) NOT NULL,
        fetched_at BIGINT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (!$db->query($schema)) throw new RuntimeException('Could not create Binance certificate cache.');
    $metaSchema = "CREATE TABLE IF NOT EXISTS binance_pay_certificate_cache_meta (
        cache_name VARCHAR(32) NOT NULL PRIMARY KEY,
        refreshed_at BIGINT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (!$db->query($metaSchema)) throw new RuntimeException('Could not create Binance certificate cache metadata.');

    $newCertificates = binance_pay_fetch_certificate_list(
        $apiKey, $secretKey, '/binancepay/openapi/certificates-new', $httpRequest, $nowMilliseconds
    );
    $legacyCertificates = binance_pay_fetch_certificate_list(
        $apiKey, $secretKey, '/binancepay/openapi/certificates', $httpRequest, $nowMilliseconds
    );

    $db->begin_transaction();
    try {
        $delete = $db->prepare('DELETE FROM binance_pay_certificate_cache');
        if (!$delete || !$delete->execute()) throw new RuntimeException('Could not replace Binance certificate cache.');
        $delete->close();

        $insert = $db->prepare('INSERT INTO binance_pay_certificate_cache (cert_serial,cert_public,cert_generation,fetched_at) VALUES (?,?,?,?)');
        if (!$insert) throw new RuntimeException('Could not prepare Binance certificate cache insert.');
        foreach (['new' => $newCertificates, 'legacy' => $legacyCertificates] as $generation => $list) {
            foreach ($list as $serial => $publicKey) {
                $insert->bind_param('sssi', $serial, $publicKey, $generation, $nowMilliseconds);
                if (!$insert->execute()) throw new RuntimeException('Could not store Binance certificate.');
            }
        }
        $insert->close();
        $meta = $db->prepare("INSERT INTO binance_pay_certificate_cache_meta (cache_name,refreshed_at)
            VALUES ('all',?) ON DUPLICATE KEY UPDATE refreshed_at=VALUES(refreshed_at)");
        if (!$meta) throw new RuntimeException('Could not update Binance certificate cache timestamp.');
        $meta->bind_param('i', $nowMilliseconds);
        if (!$meta->execute()) throw new RuntimeException('Could not update Binance certificate cache timestamp.');
        $meta->close();
        if (!$db->commit()) throw new RuntimeException('Could not commit Binance certificate cache.');
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
    return $newCertificates + $legacyCertificates;
}

/**
 * Load a cached certificate map. Refresh daily, or on an unknown serial no
 * more than once per minute, as required to avoid attacker-triggered API spam.
 */
function binance_pay_load_certificate_cache(
    mysqli $db,
    string $apiKey,
    string $secretKey,
    string $requestedSerial,
    ?callable $httpRequest = null,
    ?int $nowMilliseconds = null
): array {
    $nowMilliseconds ??= (int) floor(microtime(true) * 1000);
    $db->query("CREATE TABLE IF NOT EXISTS binance_pay_certificate_cache (
        cert_serial VARCHAR(128) NOT NULL PRIMARY KEY,
        cert_public MEDIUMTEXT NOT NULL,
        cert_generation VARCHAR(16) NOT NULL,
        fetched_at BIGINT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->query("CREATE TABLE IF NOT EXISTS binance_pay_certificate_cache_meta (
        cache_name VARCHAR(32) NOT NULL PRIMARY KEY,
        refreshed_at BIGINT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $cache = [];
    $result = $db->query('SELECT cert_serial,cert_public FROM binance_pay_certificate_cache');
    if ($result) {
        while ($row = $result->fetch_assoc()) $cache[(string) $row['cert_serial']] = (string) $row['cert_public'];
        $result->free();
    }
    $meta = $db->query("SELECT refreshed_at FROM binance_pay_certificate_cache_meta WHERE cache_name='all' LIMIT 1");
    $metaRow = $meta ? $meta->fetch_assoc() : null;
    if ($meta) $meta->free();
    $lastRefresh = (int) ($metaRow['refreshed_at'] ?? 0);
    $stale = $lastRefresh <= 0 || ($nowMilliseconds - $lastRefresh) >= 86400000;
    $unknown = $requestedSerial !== '' && !isset($cache[$requestedSerial]);
    $unknownRefreshAllowed = $unknown && ($lastRefresh <= 0 || ($nowMilliseconds - $lastRefresh) >= 60000);

    if ($stale || $unknownRefreshAllowed) {
        $cache = binance_pay_refresh_certificate_cache($db, $apiKey, $secretKey, $httpRequest, $nowMilliseconds);
    }
    return $cache;
}


/**
 * Send a signed Binance Pay JSON POST request. The exact serialized body
 * passed to the signer is the exact byte string sent over HTTPS.
 */
function binance_pay_signed_api_post(
    string $apiKey,
    string $secretKey,
    string $path,
    array $payload,
    ?callable $httpRequest = null,
    ?int $nowMilliseconds = null
): array {
    if (!preg_match('#^/binancepay/openapi/[a-z0-9/_-]+$#D', $path)) {
        throw new InvalidArgumentException('Unsupported Binance Pay API path.');
    }
    $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($body)) throw new RuntimeException('Could not serialize Binance Pay request.');
    $headers = binance_pay_api_headers(
        $apiKey,
        $secretKey,
        $body,
        $nowMilliseconds,
        bin2hex(random_bytes(16))
    );

    if ($httpRequest === null) {
        $httpRequest = static function (string $url, string $requestBody, array $requestHeaders): array {
            $headerLines = [];
            foreach ($requestHeaders as $name => $value) $headerLines[] = $name . ': ' . $value;
            $context = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'header' => implode("\r\n", $headerLines),
                    'content' => $requestBody,
                    'timeout' => 12,
                    'ignore_errors' => true,
                    'follow_location' => 0,
                    'max_redirects' => 0,
                ],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $responseBody = @file_get_contents($url, false, $context);
            $status = 0;
            foreach ($http_response_header ?? [] as $line) {
                if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $match)) $status = (int) $match[1];
            }
            return ['status' => $status, 'body' => is_string($responseBody) ? $responseBody : ''];
        };
    }

    $response = $httpRequest('https://bpay.binanceapi.com' . $path, $body, $headers);
    if (!is_array($response) || (int) ($response['status'] ?? 0) !== 200
        || !is_string($response['body'] ?? null)) {
        throw new RuntimeException('Binance Pay API request failed.');
    }
    $decoded = json_decode($response['body'], true);
    if (!is_array($decoded)) throw new RuntimeException('Binance Pay API returned invalid JSON.');
    if (($decoded['status'] ?? '') !== 'SUCCESS') {
        throw new RuntimeException('Binance Pay API rejected the request.');
    }
    return $decoded;
}

/** Convert a decimal amount with at most two fractional digits into cents. */
function binance_pay_decimal_to_cents(string $amount): int
{
    if (!preg_match('/^(0|[1-9][0-9]*)(?:\\.([0-9]{1,8}))?$/D', $amount, $matches)) {
        throw new InvalidArgumentException('Invalid Binance Pay amount precision.');
    }
    $whole = (int) $matches[1];
    $fractionInput = (string) ($matches[2] ?? '');
    if (strlen($fractionInput) > 2 && trim(substr($fractionInput, 2), '0') !== '') {
        throw new InvalidArgumentException('Binance Pay amount exceeds wallet cent precision.');
    }
    $fraction = str_pad(substr($fractionInput, 0, 2), 2, '0');
    if ($whole > intdiv(PHP_INT_MAX - (int) $fraction, 100)) {
        throw new InvalidArgumentException('Binance Pay amount is out of range.');
    }
    return ($whole * 100) + (int) $fraction;
}

/**
 * Create a USDT wallet top-up checkout order. This function does not create
 * or credit a local wallet deposit; the caller must persist the merchant
 * trade number and expected amount before exposing the checkout URL.
 */
function binance_pay_create_usdt_order(
    string $apiKey,
    string $secretKey,
    string $merchantTradeNo,
    int $amountCents,
    string $webhookUrl,
    ?callable $httpRequest = null,
    ?int $nowMilliseconds = null
): array {
    if (!preg_match('/^[A-Za-z0-9]{1,32}$/D', $merchantTradeNo)
        || $amountCents < 100 || $amountCents > 100000000) {
        throw new InvalidArgumentException('Invalid Binance Pay merchant order identity or amount.');
    }
    $webhook = parse_url($webhookUrl);
    if (!is_array($webhook) || strtolower((string) ($webhook['scheme'] ?? '')) !== 'https'
        || empty($webhook['host']) || isset($webhook['user']) || isset($webhook['pass'])) {
        throw new InvalidArgumentException('Binance Pay webhook URL must be HTTPS.');
    }
    $amount = sprintf('%d.%02d', intdiv($amountCents, 100), $amountCents % 100);
    $payload = [
        'env' => ['terminalType' => 'APP'],
        'merchantTradeNo' => $merchantTradeNo,
        'orderAmount' => $amount,
        'currency' => 'USDT',
        'description' => 'USD Wallet Deposit',
        'goodsDetails' => [[
            'goodsType' => '02',
            'goodsCategory' => '6000',
            'referenceGoodsId' => $merchantTradeNo,
            'goodsName' => 'USD Wallet Deposit',
        ]],
        'webhookUrl' => $webhookUrl,
    ];
    $response = binance_pay_signed_api_post(
        $apiKey,
        $secretKey,
        '/binancepay/openapi/v3/order',
        $payload,
        $httpRequest,
        $nowMilliseconds
    );
    $data = $response['data'] ?? null;
    if (!is_array($data)) throw new RuntimeException('Binance Pay order response is missing data.');
    $checkoutUrl = (string) ($data['checkoutUrl'] ?? '');
    $checkout = parse_url($checkoutUrl);
    if (!is_array($checkout) || strtolower((string) ($checkout['scheme'] ?? '')) !== 'https'
        || strtolower((string) ($checkout['host'] ?? '')) !== 'pay.binance.com') {
        throw new RuntimeException('Binance Pay returned an unexpected checkout URL.');
    }
    $returnedCurrency = strtoupper((string) ($data['currency'] ?? ''));
    $returnedAmount = (string) ($data['totalFee'] ?? '');
    if ($returnedCurrency !== 'USDT'
        || binance_pay_decimal_to_cents($returnedAmount) !== $amountCents
        || trim((string) ($data['prepayId'] ?? '')) === '') {
        throw new RuntimeException('Binance Pay order response does not match the requested amount and currency.');
    }
    return [
        'merchant_trade_no' => $merchantTradeNo,
        'prepay_id' => (string) $data['prepayId'],
        'checkout_url' => $checkoutUrl,
        'currency' => $returnedCurrency,
        'amount_cents' => $amountCents,
        'expire_time' => (int) ($data['expireTime'] ?? 0),
    ];
}


/** Generate a Binance-compliant unique merchant trade number (letters/digits only). */
function binance_pay_generate_trade_no(): string
{
    return 'KW' . strtoupper(bin2hex(random_bytes(15)));
}

/**
 * Persist a local order intent BEFORE calling Binance Create Order. Retries
 * with the same trade number are accepted only when user and amount match.
 */
function binance_pay_create_order_intent(
    mysqli $db,
    int $userId,
    int $amountCents,
    string $merchantTradeNo
): array {
    if ($userId <= 0 || $amountCents < 100 || $amountCents > 100000000
        || !preg_match('/^[A-Za-z0-9]{1,32}$/D', $merchantTradeNo)) {
        throw new InvalidArgumentException('Invalid Binance Pay order intent.');
    }
    $schema = "CREATE TABLE IF NOT EXISTS binance_pay_orders (
        merchant_trade_no VARCHAR(32) NOT NULL PRIMARY KEY,
        user_id BIGINT NOT NULL,
        amount_cents BIGINT NOT NULL,
        currency VARCHAR(12) NOT NULL DEFAULT 'USDT',
        status VARCHAR(24) NOT NULL DEFAULT 'creating',
        prepay_id VARCHAR(64) NOT NULL DEFAULT '',
        checkout_url VARCHAR(512) NOT NULL DEFAULT '',
        expire_time BIGINT NOT NULL DEFAULT 0,
        transaction_id VARCHAR(128) NULL DEFAULT NULL,
        deposit_id BIGINT UNSIGNED NULL DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_binance_order_transaction (transaction_id),
        KEY idx_binance_order_user (user_id, created_at),
        KEY idx_binance_order_status (status, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (!$db->query($schema)) throw new RuntimeException('Could not create Binance Pay order table.');
    $depositColumn = $db->query("SHOW COLUMNS FROM binance_pay_orders LIKE 'deposit_id'");
    if (!$depositColumn || $depositColumn->num_rows === 0) {
        if (!$db->query("ALTER TABLE binance_pay_orders ADD COLUMN deposit_id BIGINT UNSIGNED NULL DEFAULT NULL")) {
            throw new RuntimeException('Could not add Binance Pay wallet deposit link.');
        }
    }

    $stmt = $db->prepare("INSERT INTO binance_pay_orders (merchant_trade_no,user_id,amount_cents)
        VALUES (?,?,?) ON DUPLICATE KEY UPDATE merchant_trade_no=VALUES(merchant_trade_no)");
    if (!$stmt) throw new RuntimeException('Could not prepare Binance Pay order intent.');
    $stmt->bind_param('sii', $merchantTradeNo, $userId, $amountCents);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Could not persist Binance Pay order intent.');
    }
    $stmt->close();

    $select = $db->prepare('SELECT * FROM binance_pay_orders WHERE merchant_trade_no=? LIMIT 1');
    if (!$select) throw new RuntimeException('Could not read Binance Pay order intent.');
    $select->bind_param('s', $merchantTradeNo);
    $select->execute();
    $order = $select->get_result()->fetch_assoc();
    $select->close();
    if (!$order || (int) $order['user_id'] !== $userId
        || (int) $order['amount_cents'] !== $amountCents
        || $order['currency'] !== 'USDT') {
        throw new DomainException('Binance Pay merchant trade number is already bound to another order.');
    }
    return $order;
}

/**
 * Read a previously persisted Binance order without creating or changing it.
 */
function binance_pay_get_local_order(mysqli $db, string $merchantTradeNo): ?array
{
    if (!preg_match('/^[A-Za-z0-9]{1,32}$/D', $merchantTradeNo)) {
        throw new InvalidArgumentException('Invalid Binance Pay merchant trade number.');
    }
    $stmt = $db->prepare('SELECT * FROM binance_pay_orders WHERE merchant_trade_no=? LIMIT 1');
    if (!$stmt) throw new RuntimeException('Could not read local Binance Pay order.');
    $stmt->bind_param('s', $merchantTradeNo);
    if (!$stmt->execute()) throw new RuntimeException('Could not read local Binance Pay order.');
    $order = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $order;
}

/**
 * Link a pending wallet deposit to a verified provider order exactly once.
 * This function does not approve the deposit or credit the wallet.
 */
function binance_pay_link_wallet_deposit(
    mysqli $db,
    string $merchantTradeNo,
    int $userId,
    int $depositId
): string {
    if ($userId <= 0 || $depositId <= 0) {
        throw new InvalidArgumentException('Invalid Binance Pay deposit link.');
    }
    $db->begin_transaction();
    try {
        $select = $db->prepare('SELECT user_id,status,deposit_id FROM binance_pay_orders WHERE merchant_trade_no=? FOR UPDATE');
        if (!$select) throw new RuntimeException('Could not lock Binance Pay order for deposit linking.');
        $select->bind_param('s', $merchantTradeNo);
        if (!$select->execute()) throw new RuntimeException('Could not lock Binance Pay order for deposit linking.');
        $order = $select->get_result()->fetch_assoc();
        $select->close();
        if (!$order || (int) $order['user_id'] !== $userId || $order['status'] !== 'payment_received') {
            throw new DomainException('Binance Pay order is not eligible for wallet deposit linking.');
        }
        $existingDepositId = (int) ($order['deposit_id'] ?? 0);
        if ($existingDepositId > 0) {
            if ($existingDepositId !== $depositId) {
                throw new DomainException('Binance Pay order is already linked to another wallet deposit.');
            }
            $db->commit();
            return 'duplicate';
        }
        $update = $db->prepare('UPDATE binance_pay_orders SET deposit_id=? WHERE merchant_trade_no=? AND deposit_id IS NULL');
        if (!$update) throw new RuntimeException('Could not prepare Binance Pay deposit link.');
        $depositIdString = (string) $depositId;
        $update->bind_param('ss', $depositIdString, $merchantTradeNo);
        if (!$update->execute() || $update->affected_rows !== 1) {
            $update->close();
            throw new RuntimeException('Could not save Binance Pay deposit link.');
        }
        $update->close();
        if (!$db->commit()) throw new RuntimeException('Could not commit Binance Pay deposit link.');
        return 'linked';
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

/** Save the checkout response without ever changing a payment to a credited state. */
function binance_pay_attach_checkout(mysqli $db, array $checkout): string
{
    $tradeNo = (string) ($checkout['merchant_trade_no'] ?? '');
    $prepayId = (string) ($checkout['prepay_id'] ?? '');
    $checkoutUrl = (string) ($checkout['checkout_url'] ?? '');
    $amountCents = (int) ($checkout['amount_cents'] ?? 0);
    $currency = strtoupper((string) ($checkout['currency'] ?? ''));
    $expireTime = (int) ($checkout['expire_time'] ?? 0);
    $url = parse_url($checkoutUrl);
    if (!preg_match('/^[A-Za-z0-9]{1,32}$/D', $tradeNo)
        || $prepayId === '' || strlen($prepayId) > 64
        || !is_array($url) || strtolower((string) ($url['scheme'] ?? '')) !== 'https'
        || strtolower((string) ($url['host'] ?? '')) !== 'pay.binance.com'
        || $currency !== 'USDT' || $amountCents < 100) {
        throw new InvalidArgumentException('Invalid Binance Pay checkout details.');
    }

    $db->begin_transaction();
    try {
        $select = $db->prepare('SELECT amount_cents,currency,status,prepay_id,checkout_url FROM binance_pay_orders WHERE merchant_trade_no=? FOR UPDATE');
        if (!$select) throw new RuntimeException('Could not lock Binance Pay order.');
        $select->bind_param('s', $tradeNo);
        $select->execute();
        $order = $select->get_result()->fetch_assoc();
        $select->close();
        if (!$order || (int) $order['amount_cents'] !== $amountCents || $order['currency'] !== $currency) {
            throw new DomainException('Binance Pay checkout does not match the local order.');
        }
        if ($order['prepay_id'] !== '' || $order['checkout_url'] !== '') {
            if ($order['prepay_id'] !== $prepayId || $order['checkout_url'] !== $checkoutUrl) {
                throw new DomainException('Conflicting Binance Pay checkout response.');
            }
            $db->commit();
            return 'duplicate';
        }
        $update = $db->prepare("UPDATE binance_pay_orders SET prepay_id=?,checkout_url=?,expire_time=?,
            status=IF(status='creating','checkout_created',status) WHERE merchant_trade_no=?");
        if (!$update) throw new RuntimeException('Could not attach Binance Pay checkout.');
        $update->bind_param('ssis', $prepayId, $checkoutUrl, $expireTime, $tradeNo);
        if (!$update->execute()) throw new RuntimeException('Could not save Binance Pay checkout.');
        $update->close();
        if (!$db->commit()) throw new RuntimeException('Could not commit Binance Pay checkout.');
        return 'attached';
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

/**
 * Match a verified provider event to a persisted order intent. A mismatch or
 * unknown trade number is retained for manual review; this function NEVER
 * credits the wallet.
 */
function binance_pay_reconcile_order_event(
    mysqli $db,
    string $merchantTradeNo,
    string $amount,
    string $currency,
    string $status,
    string $transactionId
): string {
    if (!in_array($status, ['PAY_SUCCESS', 'PAY_CLOSED'], true)) {
        throw new InvalidArgumentException('Unsupported Binance Pay event status.');
    }
    $db->begin_transaction();
    try {
        $select = $db->prepare('SELECT amount_cents,currency,status,transaction_id FROM binance_pay_orders WHERE merchant_trade_no=? FOR UPDATE');
        if (!$select) throw new RuntimeException('Could not lock local Binance Pay order.');
        $select->bind_param('s', $merchantTradeNo);
        $select->execute();
        $order = $select->get_result()->fetch_assoc();
        $select->close();
        if (!$order) {
            $db->commit();
            return 'unmatched';
        }
        if ($order['status'] === 'review_required') {
            $db->commit();
            return 'review_required';
        }
        if ($order['status'] === 'closed' && $status === 'PAY_SUCCESS') {
            $review = $db->prepare("UPDATE binance_pay_orders SET status='review_required' WHERE merchant_trade_no=? AND status='closed'");
            if (!$review) throw new RuntimeException('Could not flag late Binance payment after close.');
            $review->bind_param('s', $merchantTradeNo);
            if (!$review->execute()) throw new RuntimeException('Could not flag late Binance payment after close.');
            $review->close();
            if (!$db->commit()) throw new RuntimeException('Could not commit late Binance payment review state.');
            return 'review_required';
        }

        if ($status === 'PAY_CLOSED') {
            if (in_array($order['status'], ['payment_received', 'review_required'], true)) {
                if ($order['status'] !== 'review_required') {
                    $review = $db->prepare("UPDATE binance_pay_orders SET status='review_required' WHERE merchant_trade_no=?");
                    if (!$review) throw new RuntimeException('Could not flag contradictory Binance close event.');
                    $review->bind_param('s', $merchantTradeNo);
                    if (!$review->execute()) throw new RuntimeException('Could not flag contradictory Binance close event.');
                    $review->close();
                }
                if (!$db->commit()) throw new RuntimeException('Could not commit contradictory Binance close event.');
                return 'review_required';
            }
            $update = $db->prepare("UPDATE binance_pay_orders SET status='closed' WHERE merchant_trade_no=? AND status IN ('creating','checkout_created','closed')");
            $update->bind_param('s', $merchantTradeNo);
            $update->execute();
            $update->close();
            $db->commit();
            return 'closed';
        }

        $amountMatches = false;
        try {
            $amountMatches = binance_pay_decimal_to_cents($amount) === (int) $order['amount_cents'];
        } catch (Throwable $e) {
            $amountMatches = false;
        }
        if (strtoupper($currency) !== 'USDT' || $order['currency'] !== 'USDT'
            || !$amountMatches || $transactionId === '' || strlen($transactionId) > 128) {
            $update = $db->prepare("UPDATE binance_pay_orders SET status='review_required' WHERE merchant_trade_no=?");
            $update->bind_param('s', $merchantTradeNo);
            $update->execute();
            $update->close();
            $db->commit();
            return 'review_required';
        }

        $existingTxn = $db->prepare('SELECT merchant_trade_no FROM binance_pay_orders WHERE transaction_id=? AND merchant_trade_no<>? LIMIT 1');
        if (!$existingTxn) throw new RuntimeException('Could not check Binance transaction reuse.');
        $existingTxn->bind_param('ss', $transactionId, $merchantTradeNo);
        $existingTxn->execute();
        $txnOwner = $existingTxn->get_result()->fetch_assoc();
        $existingTxn->close();
        if ($txnOwner) {
            $update = $db->prepare("UPDATE binance_pay_orders SET status='review_required' WHERE merchant_trade_no=?");
            $update->bind_param('s', $merchantTradeNo);
            $update->execute();
            $update->close();
            $db->commit();
            return 'review_required';
        }

        if ($order['status'] === 'payment_received') {
            $sameTransaction = hash_equals((string) $order['transaction_id'], $transactionId);
            if (!$sameTransaction) {
                $review = $db->prepare("UPDATE binance_pay_orders SET status='review_required' WHERE merchant_trade_no=?");
                $review->bind_param('s', $merchantTradeNo);
                if (!$review->execute()) throw new RuntimeException('Could not flag conflicting Binance transaction.');
                $review->close();
            }
            $db->commit();
            return $sameTransaction ? 'duplicate' : 'review_required';
        }
        $update = $db->prepare("UPDATE binance_pay_orders SET status='payment_received',transaction_id=? WHERE merchant_trade_no=?");
        if (!$update) throw new RuntimeException('Could not record verified Binance Pay payment.');
        $update->bind_param('ss', $transactionId, $merchantTradeNo);
        if (!$update->execute()) throw new RuntimeException('Could not record verified Binance Pay payment.');
        $update->close();
        if (!$db->commit()) throw new RuntimeException('Could not commit Binance Pay reconciliation.');
        return 'matched';
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}


/**
 * Reconcile a verified Binance refund notification. Any successful partial or
 * full refund freezes the linked provider order for manual ledger review; this
 * function never debits or credits a wallet.
 */
function binance_pay_reconcile_refund_event(
    mysqli $db,
    string $merchantTradeNo,
    string $prepayId,
    string $refundRequestId,
    string $orderAmount,
    string $refundAmount,
    string $refundedAmount,
    string $currency,
    string $status,
    ?string $webhookTotalFee = null
): string {
    if (!in_array($status, ['REFUND_SUCCESS', 'REFUND_REJECTED'], true)
        || !preg_match('/^[A-Za-z0-9]{1,32}$/D', $merchantTradeNo)
        || $prepayId === '' || strlen($prepayId) > 19
        || $refundRequestId === '' || strlen($refundRequestId) > 64
        || strtoupper($currency) !== 'USDT') {
        throw new InvalidArgumentException('Invalid Binance Pay refund event.');
    }

    $orderCents = binance_pay_decimal_to_cents($orderAmount);
    $refundCents = binance_pay_decimal_to_cents($refundAmount);
    $refundedCents = binance_pay_decimal_to_cents($refundedAmount);
    $webhookTotalCents = $webhookTotalFee === null
        ? $orderCents
        : binance_pay_decimal_to_cents($webhookTotalFee);
    if ($orderCents <= 0 || $refundCents <= 0 || $refundedCents < $refundCents
        || $refundedCents > $orderCents || $webhookTotalCents <= 0) {
        throw new DomainException('Binance refund amounts are inconsistent.');
    }

    $db->begin_transaction();
    try {
        $select = $db->prepare('SELECT amount_cents,currency,status,prepay_id FROM binance_pay_orders WHERE merchant_trade_no=? FOR UPDATE');
        if (!$select) throw new RuntimeException('Could not lock Binance order for refund reconciliation.');
        $select->bind_param('s', $merchantTradeNo);
        if (!$select->execute()) throw new RuntimeException('Could not read Binance order for refund reconciliation.');
        $order = $select->get_result()->fetch_assoc();
        $select->close();
        if (!$order) {
            $db->commit();
            return 'unmatched';
        }
        if ((int) $order['amount_cents'] !== $orderCents
            || $webhookTotalCents !== $orderCents
            || (string) $order['currency'] !== 'USDT'
            || !hash_equals((string) $order['prepay_id'], $prepayId)) {
            $review = $db->prepare("UPDATE binance_pay_orders SET status='review_required' WHERE merchant_trade_no=?");
            if (!$review) throw new RuntimeException('Could not flag mismatched Binance refund.');
            $review->bind_param('s', $merchantTradeNo);
            if (!$review->execute()) throw new RuntimeException('Could not flag mismatched Binance refund.');
            $review->close();
            $db->commit();
            return 'review_required';
        }

        if ($status === 'REFUND_REJECTED') {
            $db->commit();
            return 'refund_rejected';
        }

        // A successful provider refund is authoritative evidence that money
        // moved back, even if our local payment state is stale or unexpected.
        // Always surface the provider order in the admin review queue.
        $review = $db->prepare("UPDATE binance_pay_orders SET status='review_required' WHERE merchant_trade_no=?");
        if (!$review) throw new RuntimeException('Could not flag refunded Binance order.');
        $review->bind_param('s', $merchantTradeNo);
        if (!$review->execute()) throw new RuntimeException('Could not flag refunded Binance order.');
        $review->close();
        if (!$db->commit()) throw new RuntimeException('Could not commit Binance refund reconciliation.');
        return 'review_required';
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}


/**
 * Query a previously created Binance order by its local merchant trade number.
 * This is the recovery path after an uncertain Create Order network outcome;
 * it never creates a new order and never credits the wallet.
 */
function binance_pay_query_order(
    string $apiKey,
    string $secretKey,
    string $merchantTradeNo,
    ?callable $httpRequest = null,
    ?int $nowMilliseconds = null
): array {
    if (!preg_match('/^[A-Za-z0-9]{1,32}$/D', $merchantTradeNo)) {
        throw new InvalidArgumentException('Invalid Binance Pay merchant trade number.');
    }
    $response = binance_pay_signed_api_post(
        $apiKey,
        $secretKey,
        '/binancepay/openapi/v2/order/query',
        ['merchantTradeNo' => $merchantTradeNo],
        $httpRequest,
        $nowMilliseconds
    );
    $data = $response['data'] ?? null;
    if (!is_array($data)
        || (string) ($data['merchantTradeNo'] ?? '') !== $merchantTradeNo
        || !in_array(($data['status'] ?? ''), [
            'INITIAL', 'PENDING', 'PAID', 'CANCELED', 'ERROR',
            'REFUNDING', 'REFUNDED', 'FULL_REFUNDED', 'EXPIRED',
        ], true)) {
        throw new RuntimeException('Binance Pay query response does not match the local order.');
    }
    $currency = strtoupper((string) ($data['currency'] ?? ''));
    $amount = binance_pay_decimal_to_cents((string) ($data['orderAmount'] ?? ''));
    if ($currency !== 'USDT') {
        throw new RuntimeException('Binance Pay query returned an unexpected currency.');
    }
    return [
        'merchant_trade_no' => $merchantTradeNo,
        'prepay_id' => (string) ($data['prepayId'] ?? ''),
        'transaction_id' => (string) ($data['transactionId'] ?? ''),
        'status' => (string) $data['status'],
        'currency' => $currency,
        'amount_cents' => $amount,
        'create_time' => (int) ($data['createTime'] ?? 0),
        'transact_time' => (int) ($data['transactTime'] ?? 0),
    ];
}


/** Build the documented Binance Pay webhook acknowledgement envelope. */
function binance_pay_webhook_ack_payload(int $httpStatus, string $code): array
{
    $success = $httpStatus >= 200 && $httpStatus < 300 && $code === 'SUCCESS';
    return [
        'returnCode' => $success ? 'SUCCESS' : 'FAIL',
        'returnMessage' => $success ? null : $code,
    ];
}
