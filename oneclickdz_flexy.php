<?php
/**
 * OneClickDZ Flexy integration primitives.
 * No supplier request is made unless an API key is configured.
 */

const ONECLICKDZ_BASE_URL = 'https://api.oneclickdz.com/v3';
const ONECLICKDZ_DZD_PER_USD = 250;

function oneclickdz_mobile_operator(string $phone): ?string
{
    $digits = preg_replace('/\\D+/', '', $phone);
    if (!is_string($digits) || !preg_match('/^0[567][0-9]{8}$/', $digits)) return null;
    return match (substr($digits, 0, 2)) {
        '07' => 'DJEZZY',
        '05' => 'OOREDOO',
        '06' => 'MOBILIS',
        default => null,
    };
}

function oneclickdz_normalize_mobile(string $phone): ?string
{
    $digits = preg_replace('/\\D+/', '', $phone);
    if (!is_string($digits) || !preg_match('/^0[567][0-9]{8}$/', $digits)) return null;
    return $digits;
}

/** Parse a DZD amount with up to two decimal places into integer centimes. */
function oneclickdz_parse_dzd_centimes(string $amount): int
{
    $value = trim($amount);
    if (!preg_match('/^(?:0|[1-9][0-9]*)(?:\\.[0-9]{1,2})?$/', $value)) {
        throw new InvalidArgumentException('مبلغ الدينار غير صالح.');
    }
    [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '0');
    $wholeValue = (int) $whole;
    $fractionValue = (int) str_pad($fraction, 2, '0');
    if ($wholeValue > intdiv(PHP_INT_MAX - $fractionValue, 100)) {
        throw new InvalidArgumentException('مبلغ الدينار أكبر من الحد المسموح.');
    }
    $centimes = ($wholeValue * 100) + $fractionValue;
    if ($centimes <= 0) throw new InvalidArgumentException('المبلغ يجب أن يكون أكبر من صفر.');
    return $centimes;
}

/** Convert DZD centimes to USD cents using the agreed 250 DZD/USD rate. */
function oneclickdz_dzd_centimes_to_usd_cents(int $dzdCentimes): int
{
    if ($dzdCentimes <= 0) throw new InvalidArgumentException('مبلغ الدينار غير صالح.');
    return intdiv($dzdCentimes + ONECLICKDZ_DZD_PER_USD - 1, ONECLICKDZ_DZD_PER_USD);
}

/** Convenience conversion for whole-DZD amounts. */
function oneclickdz_dzd_to_usd_cents(int $dzd): int
{
    if ($dzd <= 0 || $dzd > intdiv(PHP_INT_MAX, 100)) {
        throw new InvalidArgumentException('مبلغ الدينار غير صالح.');
    }
    return oneclickdz_dzd_centimes_to_usd_cents($dzd * 100);
}

function oneclickdz_apply_markup_cents(int $baseCents, string $mode = 'none', int $value = 0): int
{
    if ($baseCents < 0 || $value < 0) throw new InvalidArgumentException('قيمة التسعير غير صالحة.');
    if ($baseCents === 0) return 0;
    if ($mode === 'fixed') {
        if ($baseCents > PHP_INT_MAX - $value) throw new InvalidArgumentException('السعر أكبر من الحد المسموح.');
        return $baseCents + $value;
    }
    if ($mode === 'percent') {
        if ($value > 500 || $baseCents > intdiv(PHP_INT_MAX - 9999, max(1, $value))) {
            throw new InvalidArgumentException('نسبة هامش الربح أو السعر غير صالحة.');
        }
        return $baseCents + intdiv(($baseCents * $value) + 9999, 10000);
    }
    if ($mode === 'none') return $baseCents;
    throw new InvalidArgumentException('نمط هامش الربح غير معروف.');
}

function oneclickdz_api_key(): string
{
    return defined('ONECLICKDZ_API_KEY') ? trim((string) ONECLICKDZ_API_KEY) : '';
}

/** Normalize the documented v3 success/error envelope without losing trace IDs. */
function oneclickdz_normalize_api_response(array $decoded, int $httpStatus): array
{
    $requestId = isset($decoded['requestId']) && is_string($decoded['requestId'])
        ? $decoded['requestId'] : null;
    if ($httpStatus < 200 || $httpStatus >= 300 || ($decoded['success'] ?? false) !== true) {
        $error = is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
        return [
            'ok' => false,
            'http_status' => $httpStatus,
            'error_code' => isset($error['code']) ? (string) $error['code'] : 'SUPPLIER_ERROR',
            'error' => isset($error['message']) ? (string) $error['message'] : 'Supplier request failed',
            'details' => is_array($error['details'] ?? null) ? $error['details'] : [],
            'request_id' => $requestId,
        ];
    }
    return [
        'ok' => true,
        'http_status' => $httpStatus,
        'data' => is_array($decoded['data'] ?? null) ? $decoded['data'] : [],
        'request_id' => $requestId,
    ];
}

/** Return SANDBOX or PRODUCTION only after validating the key with the provider. */
function oneclickdz_api_environment(): ?string
{
    $result = oneclickdz_api_request('GET', '/validate');
    if (empty($result['ok'])) return null;
    $type = strtoupper((string) ($result['data']['apiKey']['type'] ?? ''));
    return in_array($type, ['SANDBOX', 'PRODUCTION'], true) ? $type : null;
}

/** Keep only billers explicitly marked ACTIVE by the supplier. */
function oneclickdz_active_bill_partners(array $partners): array
{
    $active = [];
    foreach ($partners as $name => $details) {
        if (!is_string($name) || !is_array($details)) continue;
        if (strtoupper((string) ($details['status'] ?? '')) === 'ACTIVE') {
            $active[] = $name;
        }
    }
    return $active;
}

/**
 * Make a bounded API request. Missing credentials fail closed and never trigger
 * a network request. The caller must interpret supplier states explicitly.
 */
function oneclickdz_api_request(string $method, string $path, ?array $payload = null): array
{
    $key = oneclickdz_api_key();
    if ($key === '') {
        return ['ok' => false, 'configured' => false, 'error' => 'API key is not configured'];
    }
    $method = strtoupper($method);
    if (!preg_match('#^/[a-zA-Z0-9/_?=&.-]*$#', $path)
        || !in_array($method, ['GET', 'POST'], true)) {
        throw new InvalidArgumentException('OneClickDZ request is invalid.');
    }
    if ($path !== '/validate') {
        $validation = oneclickdz_api_request('GET', '/validate');
        $actualEnvironment = strtoupper((string) ($validation['data']['apiKey']['type'] ?? ''));
        $expectedEnvironment = defined('ONECLICKDZ_EXPECT_ENV')
            ? strtoupper(trim((string) ONECLICKDZ_EXPECT_ENV)) : 'SANDBOX';
        if (empty($validation['ok']) || !in_array($expectedEnvironment, ['SANDBOX', 'PRODUCTION'], true)
            || $actualEnvironment !== $expectedEnvironment) {
            return ['ok' => false, 'configured' => true, 'error' => 'API key environment does not match the configured environment'];
        }
    }
    if ($method === 'POST' && (!defined('ONECLICKDZ_ORDERS_ENABLED') || (string) ONECLICKDZ_ORDERS_ENABLED !== '1')) {
        return ['ok' => false, 'configured' => true, 'orders_enabled' => false, 'error' => 'Supplier orders are disabled'];
    }
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'configured' => true, 'error' => 'cURL is unavailable'];
    }
    $url = ONECLICKDZ_BASE_URL . $path;
    $ch = curl_init($url);
    if ($ch === false) return ['ok' => false, 'configured' => true, 'error' => 'Transport initialization failed'];
    $headers = ['X-Access-Token: ' . $key, 'Accept: application/json'];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_NOSIGNAL => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
    ];
    if ($payload !== null) {
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            curl_close($ch);
            return ['ok' => false, 'configured' => true, 'error' => 'Invalid JSON payload'];
        }
        $options[CURLOPT_POSTFIELDS] = $encoded;
        $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
    }
    curl_setopt_array($ch, $options);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $transportError = $body === false ? curl_error($ch) : '';
    curl_close($ch);
    if (!is_string($body)) {
        error_log('OneClickDZ transport failure: ' . substr((string) $transportError, 0, 180));
        return ['ok' => false, 'configured' => true, 'error' => 'Supplier connection failed'];
    }
    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        error_log('OneClickDZ returned non-JSON response; HTTP ' . $status);
        return ['ok' => false, 'configured' => true, 'http_status' => $status, 'error' => 'Invalid supplier response'];
    }
    $normalized = oneclickdz_normalize_api_response($decoded, $status);
    if (empty($normalized['ok'])) {
        error_log('OneClickDZ API error ' . (string) ($normalized['error_code'] ?? 'UNKNOWN')
            . ($normalized['request_id'] ? ' request=' . $normalized['request_id'] : ''));
    }
    return ['configured' => true] + $normalized;
}
