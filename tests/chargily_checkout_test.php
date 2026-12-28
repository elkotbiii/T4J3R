<?php
// Regression tests for Chargily Pay API URL construction and provider errors.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../wallet.php';

$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $checks++;
};

$check(
    chargily_currency() === 'dzd',
    'Chargily API v2 checkout currency is lowercase dzd'
);

$check(
    chargily_build_url('https://pay.chargily.net/test/api/v2', '/checkouts')
        === 'https://pay.chargily.net/test/api/v2/checkouts',
    'test API base joins /checkouts with one separator and keeps /v2'
);
$check(
    chargily_build_url('https://pay.chargily.net/api/v2/', 'checkouts')
        === 'https://pay.chargily.net/api/v2/checkouts',
    'live API base with trailing slash does not create a double slash'
);
$check(
    chargily_build_url('https://pay.chargily.net/api/v2', '/checkouts/abc123')
        === 'https://pay.chargily.net/api/v2/checkouts/abc123',
    'checkout verification endpoint keeps the API v2 path'
);

$providerError = chargily_provider_error(['message' => 'Invalid payment_method'], 422);
$check(
    $providerError === 'رفضت مزود الدفع الطلب (HTTP 422): Invalid payment_method',
    'HTTP errors surface the provider message and status code'
);
$emptyError = chargily_provider_error([], 401);
$check(
    strpos($emptyError, 'HTTP 401') !== false,
    'provider errors without a message still expose the HTTP status'
);
$nestedError = chargily_provider_error(['errors' => ['payment_method' => ['Unsupported method']]], 422);
$check(
    strpos($nestedError, 'Unsupported method') !== false,
    'validation error arrays are converted to a concise diagnostic'
);

echo "OK: {$checks} Chargily checkout checks passed.\n";
