<?php
require_once __DIR__ . '/../wallet.php';
require_once __DIR__ . '/../fox_usd.php';

function fox_usd_test_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

fox_usd_test_assert(fox_country_id(['country_id' => 'US']) === 'US', 'country id mapping');
fox_usd_test_assert(fox_name(['country_name' => 'United States']) === 'United States', 'country name mapping');
fox_usd_test_assert(fox_price(['price_usd' => 1.25]) === 125, 'USD decimal to cents');
fox_usd_test_assert(fox_price(['price_usd_cents' => 125]) === 125, 'USD cents mapping');
fox_usd_test_assert(fox_stock(['stock' => 0]) === '0', 'zero stock is preserved');
fox_usd_test_assert(fox_stock(['available' => true]) === 'متاح', 'boolean stock mapping');
fox_usd_test_assert(fox_list(['data' => ['countries' => [['id' => 'US']]]])[0]['id'] === 'US', 'nested country list mapping');
fox_usd_test_assert(fox_usd(125) === '$1.25', 'USD display formatting');
$GLOBALS['ACTIVE_USER_CURRENCY'] = 'DZD';
fox_usd_test_assert(fox_usd(400) === '1,000 دج', 'FOX product prices follow the selected DZD display currency');
$GLOBALS['ACTIVE_USER_CURRENCY'] = 'USD';
fox_usd_test_assert(fox_country_display_name(['country_code' => 'DZ', 'country_name' => 'Algeria']) === 'الجزائر', 'Arabic country name');
fox_usd_test_assert(fox_country_display_name(['name' => 'dz']) === 'الجزائر', 'lowercase country code in name field resolves to Arabic');
fox_usd_test_assert(fox_country_display_name(['country_code' => 'AF']) === 'أفغانستان', 'country names cover countries outside the previous short list');
fox_usd_test_assert(fox_country_display_name(['name' => 'zz']) === 'دولة غير معروفة', 'unknown two-letter codes are never displayed to customers');
fox_usd_test_assert(fox_country_display_name(['country_name_ar' => 'الجزائر', 'country_name' => 'Algeria']) === 'الجزائر', 'provider Arabic country name takes precedence');
fox_usd_test_assert(fox_country_flag(['country_code' => 'DZ']) === '🇩🇿', 'country flag from ISO2');
fox_usd_test_assert(fox_country_button_label(['country_code' => 'DZ', 'country_name' => 'Algeria', 'price_usd' => 0.66]) === 'الجزائر 🇩🇿 — $0.66', 'single-line Arabic country and USD price label');
$fortyCountries = [];
for ($i = 0; $i < 45; $i++) {
    $fortyCountries[] = ['country_code' => 'DZ', 'country_name' => 'Algeria', 'price_usd' => 0.66];
}
$firstCountryPage = fox_country_button_rows($fortyCountries, 0, 40);
fox_usd_test_assert(count($firstCountryPage) === 20, '40 countries are arranged in 20 rows');
fox_usd_test_assert(count($firstCountryPage[0]) === 2, 'two country buttons per row');
fox_usd_test_assert(count($firstCountryPage[19]) === 2, 'last row on first page contains two countries');
$secondCountryPage = fox_country_button_rows($fortyCountries, 1, 40);
fox_usd_test_assert(count($secondCountryPage) === 3 && count($secondCountryPage[2]) === 1, 'remaining countries paginate correctly');

fox_usd_test_assert(preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', fox_uuid()) === 1, 'client_ref UUID v4 format');
fox_usd_test_assert(fox_order_id_is_after_attempt_watermark(501, 500), 'new FOX order ID after claim watermark blocks duplicate purchase');
fox_usd_test_assert(!fox_order_id_is_after_attempt_watermark(499, 500), 'older FOX order ID before claim watermark does not block a new purchase');
fox_usd_test_assert(!fox_order_id_is_after_attempt_watermark(500, 500), 'watermark itself is not a newly created order');
fox_usd_test_assert(fox_purchase_claim_can_be_released(['purchase_started'=>true,'purchase_started_at'=>1000], false, 1060) === false, 'fresh FOX purchase claim cannot be reclaimed');


fox_usd_test_assert(fox_purchase_claim_can_be_released(['purchase_started'=>true,'purchase_started_at'=>1000], false, 1120) === true, 'stale FOX claim without a recorded order can be released');
fox_usd_test_assert(fox_purchase_claim_can_be_released(['purchase_started'=>true,'purchase_started_at'=>1000], true, 1120) === false, 'stale FOX claim with an unresolved debited order stays locked');
fox_usd_test_assert(fox_purchase_claim_can_be_released(['purchase_started'=>true], false, 1120) === true, 'legacy FOX claim without timestamp is recoverable only when no unresolved order exists');


$source = file_get_contents(__DIR__ . '/../fox_usd.php');
fox_usd_test_assert(is_string($source) && strpos($source, "rshq['coin']") === false, 'FOX must not read legacy points wallet');
fox_usd_test_assert(strpos($source, 'fox_points(') === false, 'FOX must not calculate legacy points');

echo "FOX USD helper tests passed\n";
