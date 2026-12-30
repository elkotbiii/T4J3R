<?php
require_once __DIR__ . '/../oneclickdz_flexy.php';

$checks = 0;
$check = static function (bool $condition, string $label) use (&$checks): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $checks++;
};

$check(oneclickdz_mobile_operator('0779145485') === 'DJEZZY', '07 maps to Djezzy');
$check(oneclickdz_mobile_operator('0551234567') === 'OOREDOO', '05 maps to Ooredoo');
$check(oneclickdz_mobile_operator('0661234567') === 'MOBILIS', '06 maps to Mobilis');
$check(oneclickdz_mobile_operator('0461234567') === null, 'unsupported prefix rejected');
$check(oneclickdz_mobile_operator('061234567') === null, 'short number rejected');
$check(oneclickdz_normalize_mobile('07 79-145-485') === '0779145485', 'mobile number normalized');
$check(oneclickdz_dzd_to_usd_cents(250) === 100, '250 DZD equals $1.00');
$check(oneclickdz_dzd_to_usd_cents(1000) === 400, '1000 DZD equals $4.00');
$check(oneclickdz_dzd_to_usd_cents(578) === 232, 'fractional cent conversion rounds up safely');
$check(oneclickdz_parse_dzd_centimes('577.50') === 57750, 'parse half-dinar amount without floating point');
$check(oneclickdz_dzd_centimes_to_usd_cents(57750) === 231, '577.50 DZD equals $2.31 exactly');
$check(oneclickdz_apply_markup_cents(231, 'none', 0) === 231, 'default markup is zero');
$check(oneclickdz_apply_markup_cents(231, 'fixed', 10) === 241, 'fixed ten-cent markup');
$check(oneclickdz_apply_markup_cents(231, 'percent', 300) === 238, 'three percent markup rounds up');
$check(oneclickdz_api_request('GET', '/validate')['configured'] === false, 'missing API key fails closed');
$apiSuccess = oneclickdz_normalize_api_response(['success' => true, 'data' => ['apiKey' => ['type' => 'SANDBOX']], 'requestId' => 'req_test'], 200);
$check($apiSuccess['ok'] === true && $apiSuccess['data']['apiKey']['type'] === 'SANDBOX', 'successful v3 envelope is unwrapped');
$apiFailure = oneclickdz_normalize_api_response(['success' => false, 'error' => ['code' => 'ERR_PHONE', 'message' => 'Invalid phone'], 'requestId' => 'req_fail'], 200);
$check($apiFailure['ok'] === false && $apiFailure['error_code'] === 'ERR_PHONE' && $apiFailure['request_id'] === 'req_fail', 'v3 logical errors are not treated as success');
$activeBillers = oneclickdz_active_bill_partners(['ADE' => ['status' => 'ACTIVE'], 'AADL' => ['status' => 'UNAVAILABLE'], 'SONELGAZ' => ['status' => 'ACTIVE']]);
$check($activeBillers === ['ADE', 'SONELGAZ'], 'only billers explicitly active at supplier are exposed');

echo "OK: {$checks} OneClickDZ helper checks passed.\n";
