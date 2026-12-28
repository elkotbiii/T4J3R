<?php
$GLOBALS['smm_test_settings'] = ['smm_live_orders' => '0'];
function store_setting(mysqli $db, string $key, string $default = ''): string {
    return (string) ($GLOBALS['smm_test_settings'][$key] ?? $default);
}
function wallet_env_value(string $key, string $default = ''): string {
    $value = getenv($key);
    return $value === false ? $default : (string) $value;
}
function store_pricing_sale_cents(mysqli $db, string $provider, int $categoryId, int $costCents, ?int $override = null): int {
    return $override !== null && $override > 0 ? $override : $costCents;
}
$GLOBALS['smm_mock_calls'] = [];
function rshqApiRequest($site, $key, array $params) {
    $GLOBALS['smm_mock_calls'][] = $params;
    switch ($params['action'] ?? '') {
        case 'add': return (object) ['order' => 12345];
        case 'refill': return (object) ['refill' => 678];
        case 'refill_status': return (object) ['status' => 'Completed'];
        case 'cancel': return [['order' => 12345, 'cancel' => 1]];
        default: return (object) ['error' => 'unexpected action'];
    }
}
require_once __DIR__ . '/../store_smm.php';

$passed = 0;
$check = static function (bool $condition, string $message) use (&$passed): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    $passed++;
};

$legacyMap = store_smm_legacy_section_map([
    'qsm' => ['قسم انستغرام-old-section'],
    'NAMES' => ['old-section' => 'قسم انستغرام'],
    'IFWORK>' => ['old-section' => 'WORK'],
    'IDSSS' => ['old-section' => ['smm-old-123']]
]);
$check(($legacyMap['smm-old-123']['name'] ?? '') === 'قسم انستغرام', 'legacy section name is retained for its provider service');
$check(($legacyMap['smm-old-123']['receiving'] ?? false) === true, 'legacy open section remains open');
$closedMap = store_smm_legacy_section_map([
    'qsm' => ['قسم تيليجرام-old-closed'],
    'NAMES' => ['old-closed' => 'قسم تيليجرام'],
    'IFWORK>' => ['old-closed' => 'NOT'],
    'IDSSS' => ['old-closed' => ['smm-old-456']]
]);
$check(($closedMap['smm-old-456']['receiving'] ?? true) === false, 'legacy closed section remains unavailable');
$check(store_smm_comments_lines("one\r\ntwo\rthree") === ['one', 'two', 'three'], 'custom comments normalize CRLF and CR into separate lines');
$placed = store_smm_place_order(['sSite'=>'mock.example','sToken'=>'secret'], ['provider_service_id'=>'55'], ['smm_link'=>'https://example.com/post','smm_comments'=>"first\nsecond"], 2);
$check(!empty($placed['ok']) && $placed['order_id'] === '12345', 'custom comments order returns provider order id');
$lastCall = end($GLOBALS['smm_mock_calls']);
$check(($lastCall['comments'] ?? '') === "first\nsecond" && !isset($lastCall['quantity']), 'custom comments API uses comments field instead of quantity');
$placedQuantity = store_smm_place_order(['sSite'=>'mock.example','sToken'=>'secret'], ['provider_service_id'=>'55'], ['smm_link'=>'https://example.com/post'], 250);
$lastCall = end($GLOBALS['smm_mock_calls']);
$check(!empty($placedQuantity['ok']) && ($lastCall['quantity'] ?? 0) === 250, 'ordinary SMM order continues to use quantity');
$refill = store_smm_refill(['sSite'=>'mock.example','sToken'=>'secret'], '12345');
$check(!empty($refill['ok']) && $refill['refill_id'] === '678', 'SMM refill action returns refill identifier');
$refillStatus = store_smm_refill_status(['sSite'=>'mock.example','sToken'=>'secret'], '678');
$check(($refillStatus['status'] ?? '') === 'Completed', 'SMM refill status action reads provider state');
$cancel = store_smm_cancel(['sSite'=>'mock.example','sToken'=>'secret'], ['12345','12346','12345']);
$lastCall = end($GLOBALS['smm_mock_calls']);
$check(!empty($cancel['ok']) && ($lastCall['orders'] ?? '') === '12345,12346', 'SMM cancel action deduplicates provider order ids');
$check(store_smm_rate_to_micros('0.000001') === 1, 'minimum supported fractional USD precision is retained');
$check(store_smm_rate_to_micros('0.0025') === 2500, 'fractional-cent provider rate is parsed exactly');
$check(store_smm_rate_to_micros('1.234567') === 1234567, 'six decimal USD rate is parsed exactly');
$check(store_smm_rate_to_micros('1e2') === 0, 'scientific notation is rejected');
$check(store_smm_rate_to_micros('-0.25') === 0, 'negative provider rate is rejected');
$check(store_smm_cost_cents_for_quantity(500000, 1000) === 50, '$0.50 per thousand costs 50 cents for 1,000 units');
$check(store_smm_cost_cents_for_quantity(500000, 500) === 25, '$0.50 per thousand costs 25 cents for 500 units');
$check(store_smm_cost_cents_for_quantity(2500, 1000) === 1, 'sub-cent provider cost rounds up only once at final USD-cent charge');
$check(store_smm_cost_cents_for_quantity(2500, 5000) === 2, 'fractional cents accumulate accurately across quantity');
$check(store_smm_money_per_thousand(2500) === '$0.0025', 'admin display preserves provider precision');
$check(store_smm_money_per_thousand(500000) === '$0.5', 'admin display trims insignificant zeroes');

$fakeDb = mysqli_init();
$GLOBALS['smm_test_settings']['smm_live_orders'] = '0';
putenv('SMM_LIVE=1');
$check(!store_smm_live_enabled($fakeDb, ['sSite' => 'panel.example', 'sToken' => 'token']), 'live ordering stays disabled until admin enables it');
$GLOBALS['smm_test_settings']['smm_live_orders'] = '1';
$check(store_smm_live_enabled($fakeDb, ['sSite' => 'panel.example', 'sToken' => 'token']), 'live ordering requires both environment and admin opt-in');
putenv('SMM_LIVE=0');
$check(!store_smm_live_enabled($fakeDb, ['sSite' => 'panel.example', 'sToken' => 'token']), 'environment kill switch overrides admin opt-in');
$check(!store_smm_live_enabled($fakeDb, ['sSite' => '', 'sToken' => 'token']), 'missing provider credentials disable live ordering');

$fakeService = ['category_id' => 4, 'cost_usd_micros' => 500000, 'price_override_cents' => null];
$fakeOffer = ['cost_usd_micros' => 500000, 'price_override_cents' => 200];
$check(store_smm_sale_price_cents($fakeDb, $fakeService, $fakeOffer, 500) === 100, 'per-product override scales to requested quantity');
$check(store_smm_sale_price_cents($fakeDb, $fakeService, ['cost_usd_micros' => 500000], 1000) === 50, 'section markup starts from exact supplier cost');
try {
    store_smm_cost_cents_for_quantity(PHP_INT_MAX, 2);
    $check(false, 'overflow must throw');
} catch (OverflowException $e) {
    $check(true, 'overflow is rejected safely');
}

fwrite(STDOUT, "SMM pricing tests passed: {$passed}\n");
