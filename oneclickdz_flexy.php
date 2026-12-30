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

/** Convert a DZD amount to USD cents, rounding up to avoid undercharging. */
function oneclickdz_dzd_to_usd_cents(int $dzd): int
{
    if ($dzd <= 0 || $dzd > intdiv(PHP_INT_MAX, 100)) {
        throw new InvalidArgumentException('مبلغ الدينار غير صالح.');
    }
    return intdiv(($dzd * 100) + ONECLICKDZ_DZD_PER_USD - 1, ONECLICKDZ_DZD_PER_USD);
}

function oneclickdz_apply_markup_cents(int $baseCents, string $mode = 'none', int $value = 0): int
{
    if ($baseCents < 0 || $value < 0) throw new InvalidArgumentException('قيمة التسعير غير صالحة.');
    if ($baseCents === 0) return 0;
    return match ($mode) {
        'none' => $baseCents,
        'fixed' => $baseCents + $value,
        'percent' => $baseCents + intdiv(($baseCents * $value) + 9999, 10000),
        default => throw new InvalidArgumentException('نمط هامش الربح غير معروف.'),
    };
}

function oneclickdz_api_key(): string
{
    return defined('ONECLICKDZ_API_KEY') ? trim((string) ONECLICKDZ_API_KEY) : '';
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
    if (!preg_match('#^/[a-zA-Z0-9/_?=&.-]*$#', $path)
        || !in_array(strtoupper($method), ['GET', 'POST'], true)) {
        throw new InvalidArgumentException('OneClickDZ request is invalid.');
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
    if ($status < 200 || $status >= 300) {
        error_log('OneClickDZ API returned HTTP ' . $status);
        return ['ok' => false, 'configured' => true, 'http_status' => $status, 'response' => $decoded];
    }
    return ['ok' => true, 'configured' => true, 'http_status' => $status, 'data' => $decoded];
}
