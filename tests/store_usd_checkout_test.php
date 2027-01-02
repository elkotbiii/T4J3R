<?php
require_once __DIR__ . '/../wallet.php';
require_once __DIR__ . '/../store.php';

$passed = 0;
$check = static function (bool $condition, string $label) use (&$passed): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $passed++;
};

$check(store_pricing_calculate_cents(1000, 'percent', 2000) === 1200, '20 percent markup uses integer basis points');
$check(store_pricing_calculate_cents(1001, 'percent', 2000) === 1202, 'fractional cent rounds up');
$check(store_pricing_calculate_cents(1000, 'percent', 0) === 1000, 'zero markup');
$check(store_usd_decimal_to_micros('0.000001') === 1, 'S7SH provider price parsing preserves exact micro-dollar values');
$check(store_usd_unit_micros_to_cents(5000, 1000) === 500, 'S7SH unit pricing multiplies before cent rounding');
$check(store_usd_money(12345) === '$123.45', 'USD formatting');
$GLOBALS['ACTIVE_USER_CURRENCY'] = 'DZD';
$check(store_usd_money(400) === '1,000 دج', 'S7SH catalog price follows the selected DZD display currency');
$GLOBALS['ACTIVE_USER_CURRENCY'] = 'USD';
$adminInputNotice = store_admin_order_input_notice(['email' => 'customer@example.test', 'password' => 'do-not-send-this']);
$check(strpos($adminInputNotice, 'customer@example.test') === false && strpos($adminInputNotice, 'do-not-send-this') === false, 'admin order notice never includes customer input values');
$check(strpos($adminInputNotice, 'محفوظة في سجل الطلب') !== false, 'admin order notice explains that inputs remain in the order record');
$check(store_admin_order_input_notice([]) === '', 'admin order notice omits input note when no inputs were supplied');

$missingHmac = new StoreS7SH('https://api.s7shapp.com/api/client/v1', 'test-api-key', '');
$check(!$missingHmac->configured(), 'S7SH is not configured without the mandatory HMAC secret');
$missingHmacResult = $missingHmac->request('GET', '/profile');
$check(!$missingHmacResult['ok'] && $missingHmacResult['code'] === 'hmac_not_configured',
    'S7SH requests fail closed without HMAC and do not contact the provider');
$withHmac = new StoreS7SH('https://api.s7shapp.com/api/client/v1', 'test-api-key', 'test-hmac-secret');
$check($withHmac->configured(), 'S7SH is configured only with both API key and HMAC secret');
$check(store_map_provider_status('review_required', false) === 'review', 'provider review_required never appears as processing');
$check(store_map_provider_status('unknown_future_state', false) === 'review', 'unknown provider states fail closed into manual review');
$check(store_map_provider_status('processing', false) === 'processing', 'explicit provider processing state remains processing');
$check(store_map_provider_status('completed', true) === 'completed', 'explicit provider completion remains completed');
$check(store_map_provider_status('rejected', false) === 'review', 'non-final provider rejection remains pollable for reconciliation');
$check(store_map_provider_status('cancelled', false) === 'review', 'non-final provider cancellation remains pollable');
$check(store_map_provider_status('rejected', true) === 'rejected', 'final provider rejection can trigger refund');
$check(store_map_provider_status('cancelled', true) === 'rejected', 'final provider cancellation can trigger refund');

$check(store_pricing_calculate_cents(0, 'percent', 2000) === 0, 'missing provider cost cannot create a sale price');
foreach ([-1, 100001] as $invalidMarkup) {
    $thrown = false;
    try {
        store_pricing_calculate_cents(100, 'percent', $invalidMarkup);
    } catch (InvalidArgumentException $e) {
        $thrown = true;
    }
    $check($thrown, 'reject invalid integer markup basis points');
}

echo "OK: {$passed} USD store pricing checks passed.\n";
