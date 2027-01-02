<?php
require_once __DIR__ . '/../webhook_security.php';
require_once __DIR__ . '/../wallet.php';
require_once __DIR__ . '/../oneclickdz_flexy.php';

$passed = 0;
$check = static function (bool $condition, string $label) use (&$passed): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $passed++;
};

putenv('KILWA_WALLET_TEST_ENV=railway-value');
$check(wallet_env_value('KILWA_WALLET_TEST_ENV') === 'railway-value', 'wallet reads Railway-style environment variables');
putenv('KILWA_WALLET_TEST_ENV');

putenv('BARIDIMOB_ACCOUNT=1111111111111111');
putenv('CCP_ACCOUNT_NUMBER=1234567890');
putenv('CCP_KEY=99');
putenv('CCP_BENEFICIARY_FIRST_NAME=Test');
putenv('CCP_BENEFICIARY_LAST_NAME=User');
$baridiInfo = wallet_local_payment_account_info('baridimob');
$ccpInfo = wallet_local_payment_account_info('ccp');
$check($baridiInfo === '1111111111111111' && !str_contains($baridiInfo, 'Test'),
    'BaridiMob destination contains only its account number');
$check($ccpInfo === "1234567890 (Clé: 99)" . PHP_EOL . "الاسم: Test User",
    'CCP destination includes the beneficiary name only on CCP');
putenv('BARIDIMOB_ACCOUNT');
putenv('CCP_ACCOUNT_NUMBER');
putenv('CCP_KEY');
putenv('CCP_BENEFICIARY_FIRST_NAME');
putenv('CCP_BENEFICIARY_LAST_NAME');
$check(wallet_local_payment_account_info('baridimob') === ''
    && wallet_local_payment_account_info('ccp') === '',
    'local payment destinations fail closed when Railway values are absent');

$check(wallet_is_private_chat(12345, 12345), 'wallet accepts private chat context');
$check(!wallet_is_private_chat(-10012345, 12345), 'wallet dispatcher ignores group chat messages');
$check(legacy_point_callback_is_blocked('buy_product|section|item'), 'legacy point product purchase callback is blocked');
$check(legacy_point_callback_is_blocked('set_currency'), 'legacy point currency editor is blocked');
$check(legacy_point_callback_is_blocked('set_join_points'), 'legacy channel subscription point rewards are blocked');
$check(legacy_point_callback_is_blocked('set_leave_penalty'), 'legacy channel leave point penalties are blocked');
$check(legacy_point_callback_is_blocked('setshare'), 'legacy referral point rewards are blocked');
$check(legacy_point_callback_is_blocked('user_funding_main'), 'legacy point-funded channel marketplace is blocked');
$check(legacy_point_callback_is_blocked('tmoil-kilwa'), 'legacy channel funding order entry point is blocked');
$check(legacy_point_callback_is_blocked('getv'), 'legacy join-to-earn point callback is blocked');
$check(legacy_point_callback_is_blocked('joins'), 'legacy point reward channel flow is blocked');
$check(legacy_point_callback_is_blocked('skip_channel'), 'legacy point reward channel skip flow is blocked');
$check(legacy_point_callback_is_blocked('hdiaa'), 'legacy daily point reward is blocked');
$check(legacy_point_callback_is_blocked('plus'), 'legacy free-point gathering screen is blocked');
$check(legacy_point_callback_is_blocked('coins'), 'legacy admin point balance adjustment callback is blocked');
$check(legacy_point_callback_is_blocked('set_referral_points'), 'all legacy point reward settings are blocked');
$check(legacy_point_callback_is_blocked('set_daily_points'), 'all legacy daily point settings are blocked');
$check(legacy_point_callback_is_blocked('set_coin_balance'), 'all legacy coin balance callbacks are blocked');
$check(legacy_point_callback_is_blocked('asia_charge_settings'), 'legacy AsiaCell admin settings are blocked');
$check(legacy_point_callback_is_blocked('stars_charge_settings'), 'legacy Stars admin settings are blocked');
$check(!legacy_point_callback_is_blocked('rshqG'), 'cleaned USD admin dashboard remains reachable');
$check(legacy_point_mode_is_blocked('coins2'), 'stale admin point adjustment input state is blocked');
$check(legacy_point_mode_is_blocked('msfrn'), 'stale admin point-reset input state is blocked');
$check(legacy_point_callback_is_blocked('hdiamk'), 'legacy points gift-code creation callback is blocked');
$check(legacy_point_mode_is_blocked('hdiMk0'), 'stale points gift-code creation input is blocked');
$check(legacy_point_mode_is_blocked('SETd'), 'stale SMM quantity entry using points is blocked');
$check(legacy_point_mode_is_blocked('MJK'), 'stale SMM link entry using points is blocked');
$check(legacy_point_mode_is_blocked('PROG'), 'stale SMM confirmation state using points is blocked');
$check(legacy_point_mode_is_blocked('set_product_price'), 'stale point-market product pricing input is blocked');
$check(!legacy_point_callback_is_blocked('service'), 'current USD store callback remains available');
$check(!legacy_point_callback_is_blocked('w|deposit'), 'current USD wallet callbacks remain available');
$check(legacy_point_mode_is_blocked('transer'), 'legacy point transfer text mode is blocked');
$check(legacy_point_mode_is_blocked('set_asia_points'), 'legacy point top-up setting mode is blocked');
$check(legacy_point_mode_is_blocked('set_referral_points'), 'all legacy point reward text modes are blocked');
$check(legacy_point_mode_is_blocked('points_transfer'), 'legacy points transfer text mode is blocked');
$check(legacy_point_mode_is_blocked('set_coin_balance'), 'legacy coin adjustment text mode is blocked');
$check(!legacy_point_mode_is_blocked('wallet_deposit_amount'), 'USD wallet text flow remains available');
$check(!legacy_point_mode_is_blocked('store_search'), 'USD store search flow remains available');

$check(wallet_parse_cents('1') === 100, 'whole dollar');
$check(wallet_parse_cents('1.2') === 120, 'one fractional digit');
$check(wallet_parse_cents('1.20') === 120, 'two fractional digits');
$check(wallet_parse_cents('0.01') === 1, 'one cent');
$check(wallet_dzd_to_usd_cents(250) === 100, '250 DZD converts exactly to USD 1.00');
$check(wallet_dzd_to_usd_cents(500) === 200, '500 DZD converts exactly to USD 2.00');
$check(wallet_dzd_to_usd_cents(2500) === 1000, '2500 DZD converts exactly to USD 10.00');
$badDzd = false;
try { wallet_dzd_to_usd_cents(251); } catch (InvalidArgumentException $e) { $badDzd = true; }
$check($badDzd, 'reject DZD values that cannot convert to exact USD cents');
putenv('LOCAL_DZD_PER_USD=300');
$check(wallet_local_preview_usd_cents(500) === null,
    'admin preview reports inexact conversion instead of throwing when the rate changes');
$check(wallet_local_rate_display() === '300 دج / USD',
    'admin preview displays the currently configured exchange rate');
putenv('LOCAL_DZD_PER_USD=invalid');
$check(wallet_local_preview_usd_cents(500) === null
    && wallet_local_rate_display() === 'غير مضبوط',
    'admin preview remains safe when the configured exchange rate is invalid');
putenv('LOCAL_DZD_PER_USD=250');
$check(wallet_format_usd(0) === '$0.00', 'zero formatting');
$check(wallet_format_usd(12345) === '$123.45', 'positive formatting');
$check(wallet_format_usd(-5) === '-$0.05', 'negative formatting');
$GLOBALS['ACTIVE_USER_CURRENCY'] = 'USD';
$check(wallet_format_display_currency(100) === '$1.00', 'USD display preference preserves dollar formatting');
$GLOBALS['ACTIVE_USER_CURRENCY'] = 'DZD';
$check(wallet_format_display_currency(100) === '250 دج', 'DZD wallet currency converts one dollar to 250 DZD');
$check(wallet_format_display_currency(400) === '1,000 دج', 'DZD wallet currency converts four dollars to one thousand dinars');
$check(wallet_format_display_currency(123) === '307.50 دج', 'DZD price display preserves half-dinar precision');
$check(oneclickdz_gift_customer_price_usd_cents('250') === 100,
    'OneClickDZ gift-card supplier price converts to canonical USD cents');
$check(oneclickdz_gift_customer_price_usd_cents('2500') === 1000,
    'OneClickDZ gift-card ten-dollar price remains exact before display conversion');
$giftFixedMarkup = oneclickdz_gift_markup_parameters('fixed', 50);
$check($giftFixedMarkup === ['mode' => 'fixed', 'value' => 20],
    'OneClickDZ gift-card fixed DZD markup converts to canonical USD cents');
$giftPercentMarkup = oneclickdz_gift_markup_parameters('percent', 5);
$check($giftPercentMarkup === ['mode' => 'percent', 'value' => 500],
    'OneClickDZ gift-card percentage markup remains in basis points');
$GLOBALS['ACTIVE_USER_CURRENCY'] = 'USD';
$check(wallet_format_display_currency(oneclickdz_gift_customer_price_usd_cents('250')) === '$1.00',
    'OneClickDZ gift-card catalog price displays in USD mode');
$GLOBALS['ACTIVE_USER_CURRENCY'] = 'DZD';
$check(wallet_format_display_currency(oneclickdz_gift_customer_price_usd_cents('250')) === '250 دج',
    'OneClickDZ gift-card catalog price displays in DZD mode');
$check(wallet_format_display_currency(oneclickdz_gift_customer_price_usd_cents('100')) === '100 دج',
    'OneClickDZ gift-card sub-dollar price remains supported in DZD mode');
$check(wallet_format_display_currency(-400) === '-1,000 دج', 'negative DZD balance conversion preserves its sign');
$check(wallet_parse_display_amount_to_usd_cents('255', 'DZD') === 102, 'five-dinar increments convert exactly to USD cents');
$check(wallet_format_display_currency(400, 'USD') === '$4.00', 'USD switch restores the exact original dollar balance');
$check(wallet_parse_display_amount_to_usd_cents('1000', 'DZD') === 400, 'DZD top-up input converts one thousand dinars into four USD');
$check(wallet_parse_display_amount_to_usd_cents('250', 'DZD') === 100, 'DZD top-up minimum converts into one USD');
$check(wallet_parse_display_amount_to_usd_cents('25', 'DZD') === 10, 'DZD catalog price below one dollar converts exactly');
$invalidSmallDzd = false;
try { wallet_parse_display_amount_to_usd_cents('26', 'DZD'); } catch (InvalidArgumentException $e) { $invalidSmallDzd = true; }
$check($invalidSmallDzd, 'DZD catalog price rejects fractional-cent conversion');
$invalidDzdInput = false;
try { wallet_parse_display_amount_to_usd_cents('252', 'DZD'); } catch (InvalidArgumentException $e) { $invalidDzdInput = true; }
$check($invalidDzdInput, 'DZD top-up rejects amounts that cannot map exactly to USD cents');
$GLOBALS['ACTIVE_USER_CURRENCY'] = 'USD';
$check(wallet_reference_hash(' TX-001 ') === wallet_reference_hash('tx-001'), 'payment reference normalization');
$txidFixture = str_repeat('a1', 32);
$check(tron_usdt_normalize_transaction_id($txidFixture) === $txidFixture,
    'TRON TXID canonical lowercase hex is accepted');
$check(tron_usdt_normalize_transaction_id('0x' . strtoupper($txidFixture)) === $txidFixture,
    'TRON TXID accepts optional 0x prefix and uppercase hex');
$badTxidRejected = false;
try {
    tron_usdt_normalize_transaction_id('0x1234');
} catch (InvalidArgumentException $e) {
    $badTxidRejected = true;
}
$check($badTxidRejected, 'TRON TXID rejects malformed or short identifiers');
$check(wallet_reference_hash('000123') !== wallet_reference_hash('123'), 'payment reference preserves leading zeros');
$invalidReference = false;
try {
    wallet_reference_hash('   ');
} catch (InvalidArgumentException $e) {
    $invalidReference = true;
}
$check($invalidReference, 'reject empty payment reference');

foreach (['', '0', '-1', '1.234', '01.00', '1,50', '1 USD', '.50'] as $invalid) {
    $thrown = false;
    try {
        wallet_parse_cents($invalid);
    } catch (InvalidArgumentException $e) {
        $thrown = true;
    }
    $check($thrown, 'reject invalid amount: ' . var_export($invalid, true));
}


$check(tron_usdt_base_units_to_cents('5000000') === 500, 'TRC-20 six-decimal USDT converts to integer cents');
$check(tron_usdt_base_units_to_cents('10000') === 1, 'TRC-20 one-cent amount');
foreach (['0', '1', '1234567', '-10000', '1.00', '99999999999999999999999999999999999999999999999999999999999999999999999999999999'] as $invalidUnits) {
    $thrown = false;
    try { tron_usdt_base_units_to_cents($invalidUnits); }
    catch (InvalidArgumentException $e) { $thrown = true; }
    $check($thrown, 'reject invalid or sub-cent TRC-20 amount: ' . $invalidUnits);
}
$tronRecipient = '2fed9518aeb57b485752b49fda568ae13f8216be';
$tronEvent = [
    'contract_address' => TRON_USDT_MAINNET_CONTRACT,
    'event_name' => 'Transfer',
    'event_index' => 3,
    'transaction_id' => str_repeat('a', 64),
    'block_number' => 70000000,
    'block_timestamp' => 1800000000000,
    '_unconfirmed' => false,
    'result' => ['_from' => 'c7cbcd70d47bfd9ed0e58cb41392d505e2fca39c', '_to' => $tronRecipient, '_value' => '1250000'],
];
$tronNormalized = tron_usdt_normalize_transfer_event($tronEvent, $tronRecipient, true);
$check(is_array($tronNormalized) && $tronNormalized['amount_cents'] === 125
    && $tronNormalized['event_index'] === 3 && strlen($tronNormalized['event_key']) === 64,
    'normalize confirmed USDT Transfer event with transaction and log index');
$subCentEvent = $tronEvent;
$subCentEvent['result']['_value'] = '1234567';
$check(tron_usdt_normalize_transfer_event($subCentEvent, $tronRecipient, true) === null,
    'ignore sub-cent USDT transfers safely instead of stalling the scanner page');
$wrongContract = $tronEvent;
$wrongContract['contract_address'] = 'TWrongTokenContractAddress123456789';
$check(tron_usdt_normalize_transfer_event($wrongContract, $tronRecipient, true) === null, 'ignore non-USDT TRC-20 contract');
$wrongRecipient = $tronEvent;
$wrongRecipient['result']['_to'] = '1111111111111111111111111111111111111111';
$check(tron_usdt_normalize_transfer_event($wrongRecipient, $tronRecipient, true) === null, 'ignore transfer to another recipient');
$unconfirmed = $tronEvent;
$unconfirmed['_unconfirmed'] = true;
$thrown = false;
try { tron_usdt_normalize_transfer_event($unconfirmed, $tronRecipient, true); }
catch (DomainException $e) { $thrown = true; }
$check($thrown, 'reject explicitly unconfirmed TRON event');
$thrown = false;
try { tron_usdt_normalize_transfer_event($tronEvent, $tronRecipient, false); }
catch (DomainException $e) { $thrown = true; }
$check($thrown, 'reject TRON event sourced from non-confirmed-only query');
$missingIndex = $tronEvent;
unset($missingIndex['event_index']);
$thrown = false;
try { tron_usdt_normalize_transfer_event($missingIndex, $tronRecipient, true); }
catch (InvalidArgumentException $e) { $thrown = true; }
$check($thrown, 'reject TRON event without stable event index');


$check(
    tron_usdt_address_hex20('TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t') === 'a614f803b6fd780986a42c78ec9c7f77e6ded13c',
    'decode official USDT Base58Check contract to canonical hex'
);
$check(tron_usdt_address_hex20('0x2fed9518aeb57b485752b49fda568ae13f8216be') === $tronRecipient,
    'normalize TronGrid 0x recipient hex');
$check(tron_usdt_address_hex20('412fed9518aeb57b485752b49fda568ae13f8216be') === $tronRecipient,
    'normalize TRON 41-prefixed 21-byte hex recipient');
$check(tron_usdt_address_hex20('0x412fed9518aeb57b485752b49fda568ae13f8216be') === $tronRecipient,
    'normalize 0x-prefixed TRON 41-byte hex recipient');
$check(tron_usdt_hex_uint256_to_decimal('1312d0') === '1250000',
    'decode uint256 event value without floating point');
$topic = 'ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';
$receiptLog = [
    'address' => 'a614f803b6fd780986a42c78ec9c7f77e6ded13c',
    'topics' => [
        $topic,
        str_pad($tronNormalized['sender_address'], 64, '0', STR_PAD_LEFT),
        str_pad($tronNormalized['recipient_address'], 64, '0', STR_PAD_LEFT),
    ],
    'data' => str_pad('1312d0', 64, '0', STR_PAD_LEFT),
];
$receipt = [
    'id' => $tronNormalized['transaction_id'],
    'blockNumber' => 70000000,
    'receipt' => ['result' => 'SUCCESS'],
    'log' => [[], [], [], $receiptLog],
];
$check(tron_usdt_verify_solidified_receipt($receipt, $tronNormalized),
    'accept matching solidified USDT Transfer receipt');
$failedReceipt = $receipt;
$failedReceipt['receipt']['result'] = 'REVERT';
$check(!tron_usdt_verify_solidified_receipt($failedReceipt, $tronNormalized),
    'reject reverted smart-contract receipt');
$wrongReceiptAmount = $receipt;
$wrongReceiptAmount['log'][3]['data'] = str_pad('1312d1', 64, '0', STR_PAD_LEFT);
$check(!tron_usdt_verify_solidified_receipt($wrongReceiptAmount, $tronNormalized),
    'reject solidified receipt with different token amount');
$wrongReceiptRecipient = $receipt;
$wrongReceiptRecipient['log'][3]['topics'][2] = str_pad('1111111111111111111111111111111111111111', 64, '0', STR_PAD_LEFT);
$check(!tron_usdt_verify_solidified_receipt($wrongReceiptRecipient, $tronNormalized),
    'reject solidified receipt sent to a different address');


putenv('TRONGRID_API_KEY');
$thrown = false;
try { tron_usdt_fetch_events_page(); }
catch (RuntimeException $e) { $thrown = str_contains($e->getMessage(), 'TRONGRID_API_KEY'); }
$check($thrown, 'TRON event scanner fails closed when TronGrid API key is missing');
$thrown = false;
try { tron_usdt_fetch_solidified_receipt('not-a-transaction-id'); }
catch (InvalidArgumentException $e) { $thrown = true; }
$check($thrown, 'TRON receipt client rejects malformed transaction IDs before network access');

echo "OK: {$passed} wallet money checks passed.\n";
