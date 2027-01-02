<?php
require_once __DIR__ . '/../oneclickdz_flexy.php';
require_once __DIR__ . '/../oneclickdz_gifts.php';
require_once __DIR__ . '/../oneclickdz_free_gifts.php';
require_once __DIR__ . '/../cr7_levels.php';

$checks = 0;
$check = static function (bool $condition, string $label) use (&$checks): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $checks++;
};

$check(oneclickdz_qr_decode_file('/path/that/does/not/exist') === null, 'QR decoder rejects missing files safely');
$check(oneclickdz_mobile_operator('0779145485') === 'DJEZZY', '07 maps to Djezzy');
$check(oneclickdz_mobile_refund_message(['refund_message' => '  سبب الإرجاع  ']) === 'سبب الإرجاع', 'mobile refund message is trimmed and preserved');
$check(oneclickdz_mobile_refund_message([]) === 'لم تكتمل التعبئة وأعاد المزود المبلغ إلى محفظتك.', 'mobile refund message has a safe Arabic fallback');
$check(mb_strlen(oneclickdz_mobile_refund_message(['refund_message' => str_repeat('a', 600)]), 'UTF-8') === 400, 'mobile refund message is bounded to 400 UTF-8 characters');
$check(oneclickdz_mobile_operator('0551234567') === 'OOREDOO', '05 maps to Ooredoo');
$check(oneclickdz_mobile_operator('0661234567') === 'MOBILIS', '06 maps to Mobilis');
$check(oneclickdz_mobile_operator('0461234567') === null, 'unsupported prefix rejected');
$check(oneclickdz_mobile_operator('061234567') === null, 'short number rejected');
$check(oneclickdz_normalize_mobile('07 79-145-485') === '0779145485', 'mobile number normalized');
$mobilePlanFixture = [
    'dynamicPlans' => [
        ['code' => 'PREPAID_DJEZZY', 'name' => 'Djezzy Prepaid', 'operator' => 'Djezzy', 'cost' => 0.995, 'isEnabled' => true, 'min_amount' => 100, 'max_amount' => 10000],
        ['code' => 'FACTURE_DJEZZY', 'name' => 'Djezzy Bill', 'operator' => 'Djezzy', 'cost' => 0.995, 'isEnabled' => true, 'min_amount' => 100, 'max_amount' => 10000],
        ['code' => 'PREPAID_OOREDOO', 'name' => 'Ooredoo Prepaid', 'operator' => 'Ooredoo', 'cost' => 0.98, 'isEnabled' => true, 'min_amount' => 100, 'max_amount' => 5000],
        ['code' => 'PREPAID_MOBILIS_OFF', 'name' => 'Disabled Mobilis', 'operator' => 'Mobilis', 'cost' => 0.98, 'isEnabled' => false, 'min_amount' => 100, 'max_amount' => 5000],
    ],
];
$regularMobilePlans = oneclickdz_mobile_dynamic_plans($mobilePlanFixture, 'DJEZZY', 'REGULAR');
$check(count($regularMobilePlans) === 1 && $regularMobilePlans[0]['code'] === 'PREPAID_DJEZZY', 'mobile regular plans are filtered by operator and enabled status');
$invoiceMobilePlans = oneclickdz_mobile_dynamic_plans($mobilePlanFixture, 'DJEZZY', 'INVOICE');
$check(count($invoiceMobilePlans) === 1 && $invoiceMobilePlans[0]['code'] === 'FACTURE_DJEZZY', 'mobile invoice plans use FACTURE plan codes');
$check(count(oneclickdz_mobile_dynamic_plans($mobilePlanFixture, 'OOREDOO', 'REGULAR')) === 1, 'mobile plan filtering supports Ooredoo');
$check(count(oneclickdz_mobile_dynamic_plans($mobilePlanFixture, 'MOBILIS', 'REGULAR')) === 0, 'disabled mobile plans are never offered');
$check(oneclickdz_mobile_send_payload('PREPAID_DJEZZY', '0779145485', 500, 'CR7MOB-20270102120000-0123456789ABCDEF') === [
    'plan_code' => 'PREPAID_DJEZZY', 'MSSIDN' => '0779145485', 'amount' => 500, 'ref' => 'CR7MOB-20270102120000-0123456789ABCDEF'
], 'mobile send payload matches documented v3 contract');
$invalidMobilePayload = false;
try { oneclickdz_mobile_send_payload('PREPAID_DJEZZY', '0779145485', 0, 'CR7MOB-20270102120000-0123456789ABCDEF'); }
catch (InvalidArgumentException $e) { $invalidMobilePayload = true; }
$check($invalidMobilePayload, 'mobile send rejects zero amount before API access');
$invalidMobileRef = false;
try { oneclickdz_mobile_send_payload('PREPAID_DJEZZY', '0779145485', 500, 'bad'); }
catch (InvalidArgumentException $e) { $invalidMobileRef = true; }
$check($invalidMobileRef, 'mobile send rejects malformed reference before API access');
$check(oneclickdz_mobile_customer_price_dzd(500, '0.98') === 500, 'Mobilis 2 percent supplier discount keeps 500 DZD customer price');
$check(oneclickdz_mobile_customer_price_dzd(1000, '0.995') === 1000, 'Djezzy/Ooredoo 0.5 percent supplier discount keeps 1000 DZD customer price');
$check(oneclickdz_mobile_customer_price_dzd(10000, '0.995') === 10000, 'mobile customer price remains exact for 10000 DZD top-up');
require_once __DIR__ . '/../oneclickdz_flexy.php';
require_once __DIR__ . '/../oneclickdz_gifts.php';
require_once __DIR__ . '/../oneclickdz_free_gifts.php';
require_once __DIR__ . '/../cr7_levels.php';

$checks = 0;
$check = static function (bool $condition, string $label) use (&$checks): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $checks++;
};

$check(oneclickdz_mobile_operator('0779145485') === 'DJEZZY', '07 maps to Djezzy');
$check(oneclickdz_mobile_refund_message(['refund_message' => '  سبب الإرجاع  ']) === 'سبب الإرجاع', 'mobile refund message is trimmed and preserved');
$check(oneclickdz_mobile_refund_message([]) === 'لم تكتمل التعبئة وأعاد المزود المبلغ إلى محفظتك.', 'mobile refund message has a safe Arabic fallback');
$check(mb_strlen(oneclickdz_mobile_refund_message(['refund_message' => str_repeat('a', 600)]), 'UTF-8') === 400, 'mobile refund message is bounded to 400 UTF-8 characters');
$check(oneclickdz_mobile_operator('0551234567') === 'OOREDOO', '05 maps to Ooredoo');
$check(oneclickdz_mobile_operator('0661234567') === 'MOBILIS', '06 maps to Mobilis');
$check(oneclickdz_mobile_operator('0461234567') === null, 'unsupported prefix rejected');
$check(oneclickdz_mobile_operator('061234567') === null, 'short number rejected');
$check(oneclickdz_normalize_mobile('07 79-145-485') === '0779145485', 'mobile number normalized');
$mobilePlanFixture = [
    'dynamicPlans' => [
        ['code' => 'PREPAID_DJEZZY', 'name' => 'Djezzy Prepaid', 'operator' => 'Djezzy', 'cost' => 0.995, 'isEnabled' => true, 'min_amount' => 100, 'max_amount' => 10000],
        ['code' => 'FACTURE_DJEZZY', 'name' => 'Djezzy Bill', 'operator' => 'Djezzy', 'cost' => 0.995, 'isEnabled' => true, 'min_amount' => 100, 'max_amount' => 10000],
        ['code' => 'PREPAID_OOREDOO', 'name' => 'Ooredoo Prepaid', 'operator' => 'Ooredoo', 'cost' => 0.98, 'isEnabled' => true, 'min_amount' => 100, 'max_amount' => 5000],
        ['code' => 'PREPAID_MOBILIS_OFF', 'name' => 'Disabled Mobilis', 'operator' => 'Mobilis', 'cost' => 0.98, 'isEnabled' => false, 'min_amount' => 100, 'max_amount' => 5000],
    ],
];
$regularMobilePlans = oneclickdz_mobile_dynamic_plans($mobilePlanFixture, 'DJEZZY', 'REGULAR');
$check(count($regularMobilePlans) === 1 && $regularMobilePlans[0]['code'] === 'PREPAID_DJEZZY', 'mobile regular plans are filtered by operator and enabled status');
$invoiceMobilePlans = oneclickdz_mobile_dynamic_plans($mobilePlanFixture, 'DJEZZY', 'INVOICE');
$check(count($invoiceMobilePlans) === 1 && $invoiceMobilePlans[0]['code'] === 'FACTURE_DJEZZY', 'mobile invoice plans use FACTURE plan codes');
$check(count(oneclickdz_mobile_dynamic_plans($mobilePlanFixture, 'OOREDOO', 'REGULAR')) === 1, 'mobile plan filtering supports Ooredoo');
$check(count(oneclickdz_mobile_dynamic_plans($mobilePlanFixture, 'MOBILIS', 'REGULAR')) === 0, 'disabled mobile plans are never offered');
$check(oneclickdz_mobile_send_payload('PREPAID_DJEZZY', '0779145485', 500, 'CR7MOB-20270102120000-0123456789ABCDEF') === [
    'plan_code' => 'PREPAID_DJEZZY', 'MSSIDN' => '0779145485', 'amount' => 500, 'ref' => 'CR7MOB-20270102120000-0123456789ABCDEF'
], 'mobile send payload matches documented v3 contract');
$invalidMobilePayload = false;
try { oneclickdz_mobile_send_payload('PREPAID_DJEZZY', '0779145485', 0, 'CR7MOB-20270102120000-0123456789ABCDEF'); }
catch (InvalidArgumentException $e) { $invalidMobilePayload = true; }
$check($invalidMobilePayload, 'mobile send rejects zero amount before API access');
$invalidMobileRef = false;
try { oneclickdz_mobile_send_payload('PREPAID_DJEZZY', '0779145485', 500, 'bad'); }
catch (InvalidArgumentException $e) { $invalidMobileRef = true; }
$check($invalidMobileRef, 'mobile send rejects malformed reference before API access');
$check(oneclickdz_mobile_customer_price_dzd(500, '0.995') === 500, '498 DZD supplier cost rounds to 500 DZD with 2 DZD margin');
$check(oneclickdz_mobile_customer_price_dzd(1000, '0.998') === 1000, '998 DZD supplier cost rounds to 1000 DZD with 2 DZD margin');
$check(oneclickdz_mobile_customer_price_dzd(1000, '0.997') === 1000, '997 DZD supplier cost rounds to 1000 DZD with 3 DZD margin');
$check(oneclickdz_mobile_customer_price_dzd(1000, '0.995') === 1000, '995 DZD supplier cost rounds to 1000 DZD with 5 DZD margin');
$check(oneclickdz_mobile_customer_price_dzd(1000, '0.98') === 1000, '980 DZD supplier cost rounds to 1000 DZD');
$check(oneclickdz_mobile_customer_price_dzd(500, '1.00') === 500, 'exact 500 DZD supplier cost has zero markup');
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
$check(oneclickdz_active_bill_partners(oneclickdz_bill_partners_from_response(['partners' => ['ADE' => ['status' => 'ACTIVE']]])) === ['ADE'], 'nested supplier partner map is normalized');
$check(oneclickdz_bill_partner_fields('ADE') === ['electronic_payment_key'], 'ADE account schema');
$check(oneclickdz_bill_partner_fields('SONELGAZ') === ['invoice_number', 'amount_without_stamp', 'ebb_key'], 'SONELGAZ account schema');
$check(oneclickdz_bill_qr_supported('SONELGAZ') && oneclickdz_bill_qr_supported('SEAAL') && oneclickdz_bill_qr_supported('ADE'), 'QR enabled only for the three supported invoice providers');
$check(!oneclickdz_bill_qr_supported('SEOR') && !oneclickdz_bill_qr_supported('SEACO') && !oneclickdz_bill_qr_supported('AADL') && !oneclickdz_bill_qr_supported('Algérie Télécom'), 'QR disabled for manual-only providers');
$check(array_column(oneclickdz_bill_input_schema('SEOR'), 'key') === ['contrat', 'facture'], 'SEOR manual form fields');
$check(array_column(oneclickdz_bill_input_schema('SEACO'), 'key') === ['client', 'facture'], 'SEACO manual form fields');
$check(array_column(oneclickdz_bill_input_schema('AADL'), 'key') === ['codeloc'], 'AADL manual form field');
$check(array_column(oneclickdz_bill_input_schema('Algérie Télécom'), 'key') === ['phone_number'], 'Algerie Telecom manual-only phone field');
$check(oneclickdz_ade_epk_normalize('17040 2E103 152HK 0331P 1GI6Q') === '170402E103152HK0331P1GI6Q', 'ADE EPK five groups normalized');
$check(oneclickdz_seaal_qr_parse('https://fatourati.seaal.dz/142384/140127') === ['code_client' => '142384', 'code_contrat' => '140127'], 'SEAAL QR URL extracts client and contract codes');
$check(oneclickdz_seaal_qr_parse('https://fatourati.seaal.dz/142384/140127?x=1') === null, 'SEAAL QR parser rejects query-bearing URLs');
$check(oneclickdz_seaal_qr_parse('https://evil.example/142384/140127') === null, 'SEAAL QR parser rejects non-SEAAL hosts');
$sonelgazQr = '116260203374-1116P005119-234112710780169-10328.13-923-827';
$check(oneclickdz_sonelgaz_qr_parse($sonelgazQr) === [
    'invoice_number' => '116260203374', 'amount_without_stamp' => '10328.13', 'ebb_key' => '827', 'ebp_key' => '923',
], 'SONELGAZ QR extracts invoice, amount, EBP and EBB with exact field mapping');
$check(oneclickdz_sonelgaz_qr_parse('116260203374-1116P005119-234112710780169-10328.13-92-827') === null, 'SONELGAZ QR rejects malformed EBP segment');
$check(oneclickdz_sonelgaz_qr_parse('116260203374-1116P005119-234112710780169-0-923-827') === null, 'SONELGAZ QR rejects zero amount');
$check(oneclickdz_sandbox_sonelgaz_invoice_is_test('9876543210'), 'SONELGAZ sandbox success test invoice is recognized');
$check(oneclickdz_sandbox_sonelgaz_invoice_is_test('4004004004'), 'SONELGAZ sandbox decline test invoice is recognized');
$check(oneclickdz_sandbox_sonelgaz_invoice_is_test('6006006006'), 'SONELGAZ sandbox refund test invoice is recognized');
$check(oneclickdz_sandbox_sonelgaz_invoice_is_test('0000000003'), 'SONELGAZ sandbox no-bills test invoice is recognized');
$check(!oneclickdz_sandbox_sonelgaz_invoice_is_test('116260203374'), 'real customer SONELGAZ invoice is blocked from misleading sandbox default');
$check(oneclickdz_bill_account_is_valid('SONELGAZ', ['invoice_number' => '9876543210', 'amount_without_stamp' => '1200.00', 'ebb_key' => '123456']), 'documented SONELGAZ sandbox account with 10-digit invoice and 6-digit EBB is accepted');
$check(oneclickdz_bill_account_is_valid('SONELGAZ', ['invoice_number' => '116260203374', 'amount_without_stamp' => '10328.13', 'ebb_key' => '827']), 'SONELGAZ QR account with 12-digit invoice and 3-digit EBB remains accepted');
$check(!oneclickdz_bill_account_is_valid('SONELGAZ', ['invoice_number' => '9876543210', 'amount_without_stamp' => '1200.00', 'ebb_key' => '12']), 'SONELGAZ EBB shorter than documented formats is rejected');




$check(oneclickdz_ade_epk_normalize('170402E103152HK0331P1GI6Q') !== null, 'ADE EPK compact value accepted');
$check(oneclickdz_ade_epk_normalize('17040 2E103') === null, 'short ADE EPK rejected');
$check(oneclickdz_bill_account_is_valid('ADE', ['electronic_payment_key' => '17040 2E103 152HK 0331P 1GI6Q']), 'valid ADE EPK accepted');
$check(!oneclickdz_bill_account_is_valid('ADE', ['electronic_payment_key' => '12345']), 'invalid ADE EPK rejected');
$check(oneclickdz_bill_account_is_valid('Algérie Télécom', ['phone_number' => '023456789']), 'Algérie Télécom 9-digit landline accepted');
$check(!oneclickdz_bill_account_is_valid('Algérie Télécom', ['phone_number' => '0779145485']), 'mobile number rejected for landline biller');
$check(oneclickdz_bill_account_is_valid('SONELGAZ', ['invoice_number' => '313260119713', 'amount_without_stamp' => '100.50', 'ebb_key' => '169']), 'SONELGAZ required fields and amount validated');
$sonelgazUserInvoice = ['invoice_number' => '116260203374', 'amount_without_stamp' => '10328.13', 'ebb_key' => '827'];
$check(oneclickdz_bill_account_is_valid('SONELGAZ', $sonelgazUserInvoice), 'SONELGAZ supplied invoice fields pass strict validation');
$sonelgazUserPayload = oneclickdz_bill_account_payload('SONELGAZ', $sonelgazUserInvoice);
$check($sonelgazUserPayload === ['sonelgaz' => ['invoice_number' => '116260203374', 'amount_without_stamp' => '10328.13', 'ebb_key' => '827']], 'SONELGAZ supplied invoice maps to exact nested API payload');
$check(!oneclickdz_bill_account_is_valid('SONELGAZ', ['invoice_number' => '123', 'amount_without_stamp' => '10328.13', 'ebb_key' => '827']), 'SONELGAZ rejects malformed invoice number');
$check(oneclickdz_bill_account_is_valid('SONELGAZ', ['invoice_number' => '9876543210', 'amount_without_stamp' => '1200.00', 'ebb_key' => '123456']), 'SONELGAZ accepts documented six-digit sandbox EBB key');
$check(!oneclickdz_bill_account_is_valid('SONELGAZ', ['invoice_number' => '116260203374', 'amount_without_stamp' => '10328.13', 'ebb_key' => '1234567']), 'SONELGAZ rejects EBB keys longer than six digits');

$check(!oneclickdz_bill_account_is_valid('SONELGAZ', ['invoice_number' => '313260119713', 'amount_without_stamp' => '0.00', 'ebb_key' => '169']), 'zero SONELGAZ amount rejected');
$check(!oneclickdz_bill_account_is_valid('SEAAL', ['code_client' => '123']), 'missing SEAAL contract rejected');
$sonelgazPayload = oneclickdz_bill_account_payload('SONELGAZ', ['invoice_number' => '313260119713', 'amount_without_stamp' => '28491.72', 'ebb_key' => '169']);
$check(isset($sonelgazPayload['sonelgaz']['invoice_number']) && !isset($sonelgazPayload['invoice_number']), 'SONELGAZ account uses documented nested schema');
$seaalPayload = oneclickdz_bill_account_payload('SEAAL', ['code_client' => '100001', 'code_contrat' => '446563']);
$check($seaalPayload === ['seaal' => ['code_client' => '100001', 'code_contrat' => '446563']], 'SEAAL account uses documented nested schema');
$adePayload = oneclickdz_bill_account_payload('ADE', ['electronic_payment_key' => '17040 2E103 152HK 0331P 1GI6Q']);
$check($adePayload['electronic_payment_key'] === '170402E103152HK0331P1GI6Q', 'ADE account EPK normalized for API');
$billQuote = oneclickdz_bill_quote(['billId' => 'BILL-001', 'amount' => '19128.08', 'fee' => '153.02', 'label' => 'فاتورة اختبار']);
$check($billQuote['amount_centimes'] === 1912808, 'bill amount parsed into integer centimes');
$check($billQuote['provider_fee_centimes'] === 15302 && $billQuote['store_margin_centimes'] === 5000, 'provider fee and internal margin remain separate');
$check($billQuote['service_fee_centimes'] === 20302 && $billQuote['total_centimes'] === 1933110, 'customer service fee combines provider fee and store margin');
$check($billQuote['wallet_usd_cents'] === 7733, 'DZD total converted to USD wallet cents using ceiling');
$check(!str_contains(json_encode($billQuote), 'رسوم CR7 STORE'), 'quote contains no customer-visible store-fee label');
$sonelgaz1200Quote = oneclickdz_bill_quote(['billId' => 'SONELGAZ-1200', 'amount' => '1200.00', 'fee' => '40.00', 'label' => 'Facture SONELGAZ']);
$check($sonelgaz1200Quote['provider_fee_centimes'] === 4000 && $sonelgaz1200Quote['store_margin_centimes'] === 5000, 'SONELGAZ 1200 DZD example keeps 40 DZD supplier fee and 50 DZD store margin distinct');
$check($sonelgaz1200Quote['service_fee_centimes'] === 9000 && $sonelgaz1200Quote['total_centimes'] === 129000, 'SONELGAZ 1200 DZD quote displays 90 DZD combined service fee and 1290 DZD total');
$check($sonelgaz1200Quote['wallet_usd_cents'] === 516, 'SONELGAZ 1290 DZD quote reserves exactly 516 wallet cents at 250 DZD/USD');
$check(oneclickdz_bill_normalize_payment_status('SUCCESS') === 'SUCCESS', 'explicit bill payment success remains success');
$check(oneclickdz_bill_normalize_payment_status('FAILED') === 'FAILED', 'explicit bill payment failure remains definitive');
$check(oneclickdz_bill_normalize_payment_status('REFUNDED') === 'REFUNDED', 'explicit bill refund remains definitive');
$check(oneclickdz_bill_normalize_payment_status('PROCESSING') === 'PROCESSING', 'processing bill payment remains reserved');
$check(oneclickdz_bill_normalize_payment_status('PENDING') === 'PENDING', 'pending bill payment remains unresolved');
$check(oneclickdz_bill_normalize_payment_status('READY') === 'UNKNOWN', 'unexpected READY bill payment state never triggers refund');
$check(oneclickdz_bill_normalize_payment_status('PAYMENT_DECLINED_PENDING') === 'UNKNOWN', 'unrecognized bill payment state never triggers refund');
$check(oneclickdz_bill_account_is_valid('SEAAL', ['code_client' => '100001', 'code_contrat' => '446563']), 'valid SEAAL codes accepted');
$check(oneclickdz_bill_account_is_valid('SEAAL', ['code_client' => '142384', 'code_contrat' => '140127']), 'previously supplied SEAAL invoice sample codes accepted');
$seaalSamplePayload = oneclickdz_bill_account_payload('SEAAL', ['code_client' => '142384', 'code_contrat' => '140127']);
$check($seaalSamplePayload === ['seaal' => ['code_client' => '142384', 'code_contrat' => '140127']], 'previously supplied SEAAL sample maps to exact provider payload');
$check(!oneclickdz_bill_account_is_valid('SEAAL', ['code_client' => '1', 'code_contrat' => '446563']), 'short SEAAL client code rejected');
$check(oneclickdz_bill_account_is_valid('AADL', ['codeloc' => '1112223334']), 'valid AADL housing code accepted');
$check(!oneclickdz_bill_account_is_valid('AADL', ['codeloc' => '12345']), 'short AADL housing code rejected');
$check(oneclickdz_bill_account_is_valid('SEOR', ['contrat' => '284 932', 'facture' => '00102026S000000001']), 'valid SEOR identifiers accepted');
$check(!oneclickdz_bill_account_is_valid('SEOR', ['contrat' => '284 932', 'facture' => '123']), 'invalid SEOR invoice rejected');
$check(oneclickdz_bill_account_is_valid('SEACO', ['client' => '1000001', 'facture' => '9000000000001']), 'valid SEACO identifiers accepted');
$check(!oneclickdz_bill_account_is_valid('SEACO', ['client' => '10001', 'facture' => '9000000000001']), 'invalid SEACO client code rejected');
$invalidPayRejected = false;
try { oneclickdz_bill_pay('bad', 'BILL-001', 'CR7PAY-20261230120000-0123456789abcdef'); }
catch (InvalidArgumentException $e) { $invalidPayRejected = true; }
$check($invalidPayRejected, 'bill payment rejects invalid transaction id before any API call');
$invalidBillRejected = false;
try { oneclickdz_bill_pay('68cdf0a2b7c1e4d5f6a7b8c9', '', 'CR7PAY-20261230120000-0123456789abcdef'); }
catch (InvalidArgumentException $e) { $invalidBillRejected = true; }
$check($invalidBillRejected, 'bill payment rejects empty bill id before any API call');
$check(oneclickdz_bill_payment_receipt('bad')['ok'] === false, 'receipt download rejects invalid transaction id');
$refOne = oneclickdz_new_reference();
$refTwo = oneclickdz_new_reference();
$check($refOne !== $refTwo && preg_match('/^CR7-[0-9]{14}-[A-F0-9]{16}$/', $refOne) === 1, 'unique unpredictable references generated');
$invalidAdsl = oneclickdz_internet_check_number('ADSL', '0779145485');
$check($invalidAdsl['ok'] === false && $invalidAdsl['error_code'] === 'ERR_PHONE', 'mobile number rejected for ADSL validation');
$invalid4g = oneclickdz_internet_check_number('4G', '023456789');
$check($invalid4g['ok'] === false && $invalid4g['error_code'] === 'ERR_PHONE', 'landline number rejected for 4G validation');
$invalidTypeRejected = false;
try { oneclickdz_internet_products('MOBILE'); } catch (InvalidArgumentException $e) { $invalidTypeRejected = true; }
$check($invalidTypeRejected, 'internet products only accept ADSL or 4G');
$check(oneclickdz_internet_customer_price(490, 500) === 500, 'ADSL/4G 500 DZD offer is sold at face value');
$check(oneclickdz_internet_customer_price(980, 1000) === 1000, 'internet 1000 DZD offer is sold at face value');
$check(oneclickdz_internet_customer_price(1960, 2000) === 2000, 'internet 2000 DZD offer is sold at face value');
$check(oneclickdz_internet_customer_price(2940, 3000) === 3000, 'internet 3000 DZD offer is sold at face value');
$check(oneclickdz_internet_customer_price(9800, 10000) === 10000, 'internet 10000 DZD offer is sold at face value');
$check(oneclickdz_internet_customer_price(500, 500) === 500, 'internet exact supplier cost keeps face value');
$check(oneclickdz_internet_send_payload('ADSL', '033123456', 1500, 'CR7-TEST-123456') === [
    'type' => 'ADSL', 'number' => '033123456', 'value' => 1500, 'ref' => 'CR7-TEST-123456'
], 'internet send uses documented v3 payload');
$check(oneclickdz_internet_send_payload('4G', '213778037340', 2000, 'CR7-TEST-123457')['type'] === '4G', '4G internet payload uses 213 plus nine digits');
$check(oneclickdz_internet_send_payload('4G', '213778037340', 2000, 'CR7-TEST-123457') === [
    'type' => '4G', 'number' => '213778037340', 'value' => 2000, 'ref' => 'CR7-TEST-123457'
], 'IDOOM 4G send payload matches the OneClickDZ SDK contract');
$invalidInternetSend = false;
try { oneclickdz_internet_send_payload('4G', '033123456', 1500, 'CR7-TEST-123458'); }
catch (InvalidArgumentException $e) { $invalidInternetSend = true; }
$check($invalidInternetSend, 'ADSL number rejected from 4G send payload');
$invalidInternetRef = false;
try { oneclickdz_internet_send_payload('ADSL', '033123456', 1500, 'bad'); }
catch (InvalidArgumentException $e) { $invalidInternetRef = true; }
$check($invalidInternetRef, 'internet send requires a safe unique reference');
$invalidProductRejected = false;
try { oneclickdz_gift_check_product('bad product id'); } catch (InvalidArgumentException $e) { $invalidProductRejected = true; }
$check($invalidProductRejected, 'gift product identifier is validated before API access');
$check(oneclickdz_gift_customer_price_usd_cents('7799') === 3120, 'gift card default customer price equals supplier price with zero markup');
$giftCategories = oneclickdz_gift_catalog_categories(['categories' => [
    ['title' => 'Twitch', 'products' => [['id' => 'tw_us', 'title' => 'Twitch US']]],
    ['title' => '', 'products' => []],
    ['title' => 'Broken', 'products' => 'invalid'],
]]);
$check(count($giftCategories) === 1 && $giftCategories[0]['title'] === 'Twitch', 'gift catalog parser keeps only valid categories');
$giftTypes = oneclickdz_gift_product_types(['types' => [
    ['id' => 'type_25', 'name' => '$25', 'price' => 7799, 'quantity' => 500],
    ['id' => 'type_empty', 'name' => '$50', 'price' => 15598, 'quantity' => 0],
    ['id' => 'bad type', 'name' => 'Bad', 'price' => 500, 'quantity' => 3],
]]);
$check(count($giftTypes) === 1 && $giftTypes[0]['id'] === 'type_25', 'gift type parser excludes invalid ids and unavailable stock');
$check(oneclickdz_gift_card_dedupe_key(['value' => 'CODE-123', 'serial' => 'SERIAL-123']) === 'SERIAL-123', 'gift card delivery uses provider serial as deduplication key');
$check(oneclickdz_gift_card_dedupe_key(['value' => 'CODE-123']) === 'value-hash:' . hash('sha256', 'CODE-123'), 'gift card delivery can deduplicate safely without a serial field');
$check(oneclickdz_gift_card_dedupe_key(['serial' => '']) === null, 'gift card without code and serial is not delivered');
$check(oneclickdz_gift_customer_price_usd_cents('7799', 'none', 0) === 3120, 'gift card markup can be explicitly disabled');
$check(oneclickdz_gift_customer_price_usd_cents('7799', 'fixed', 25) === 3145, 'gift card fixed markup is opt-in and expressed in USD cents');
$check(oneclickdz_gift_customer_price_usd_cents('7799', 'percent', 300) === 3214, 'gift card percentage markup is opt-in and expressed in basis points');
$giftNoMarkup = oneclickdz_gift_markup_parameters('none', 0);
$check($giftNoMarkup === ['mode' => 'none', 'value' => 0], 'admin can select zero gift-card markup');
$giftFixedMarkup = oneclickdz_gift_markup_parameters('fixed', 50);
$check($giftFixedMarkup === ['mode' => 'fixed', 'value' => 20], 'admin fixed markup in DZD converts to wallet USD cents');
$check(oneclickdz_gift_customer_price_usd_cents('7799', $giftFixedMarkup['mode'], $giftFixedMarkup['value']) === 3140, 'fixed DZD markup is applied per gift card');
$giftPercentMarkup = oneclickdz_gift_markup_parameters('percent', 5);
$check($giftPercentMarkup === ['mode' => 'percent', 'value' => 500], 'admin percentage converts to basis points');
$check(oneclickdz_gift_customer_price_usd_cents('7799', $giftPercentMarkup['mode'], $giftPercentMarkup['value']) === 3276, 'percentage markup is applied to gift card supplier cost');
$invalidGiftMarkup = false;
try { oneclickdz_gift_markup_parameters('percent', 51); } catch (InvalidArgumentException $e) { $invalidGiftMarkup = true; }
$check($invalidGiftMarkup, 'gift-card percentage is capped at fifty percent');
$giftPayload = oneclickdz_gift_place_order_payload('product_123', 'type_456', 2);
$check($giftPayload === ['productId' => 'product_123', 'typeId' => 'type_456', 'quantity' => 2], 'gift order uses documented v3 payload');
$invalidGiftQuantity = false;
try { oneclickdz_gift_place_order_payload('product_123', 'type_456', 0); }
catch (InvalidArgumentException $e) { $invalidGiftQuantity = true; }
$check($invalidGiftQuantity, 'gift order rejects zero quantity');
$invalidGiftType = false;
try { oneclickdz_gift_place_order_payload('product_123', 'bad type', 1); }
catch (InvalidArgumentException $e) { $invalidGiftType = true; }
$check($invalidGiftType, 'gift order rejects malformed type identifier');
$invalidGiftOrderId = false;
try { oneclickdz_gift_check_order('../bad'); }
catch (InvalidArgumentException $e) { $invalidGiftOrderId = true; }
$check($invalidGiftOrderId, 'gift order status rejects unsafe order identifier');

$check(cr7_free_gift_canva_completion_action('awaiting_admin') === 'finalize', 'Canva admin confirmation finalizes a pending manual invitation');
$check(cr7_free_gift_canva_completion_action('delivered') === 'notify', 'Canva original admin button retries notification after delivery already committed');
$check(cr7_free_gift_canva_completion_action('delivering') === 'reject', 'Canva in-progress delivery cannot be finalized twice');
$check(cr7_free_gift_canva_completion_action('cancelled') === 'reject', 'Canva cancelled request cannot be fulfilled');
$check(cr7_levels_base_index(1999) === 0, 'less than $20 stays Default');
$check(cr7_levels_base_index(2000) === 1, '$20 reaches Bronze');
$check(cr7_levels_base_index(9999) === 1, 'below $100 stays Bronze');
$check(cr7_levels_base_index(10000) === 2, '$100 reaches Silver');
$check(cr7_levels_base_index(25000) === 3, '$250 reaches Gold');
$check(cr7_levels_base_index(50000) === 4, '$500 reaches Platinum');
$check(cr7_levels_effective_index(25000, 29) === 3, 'no downgrade before 30 inactive days');
$check(cr7_levels_effective_index(25000, 30) === 2, 'Gold drops one tier after 30 inactive days');
$check(cr7_levels_effective_index(25000, 60) === 1, 'Gold drops one additional tier after 60 inactive days');
$check(cr7_levels_effective_index(50000, 120) === 0, 'Platinum drops one tier per 30-day inactive period');
$check(cr7_levels_effective_index(50000, 0) === 4, 'new purchase activity restores spend-earned rank');
$check(cr7_levels_purchase_points(1999) === 19, 'purchase points accumulate by completed whole USD');
$check(cr7_levels_purchase_points(2000) === 20, '$20 completed spend earns 20 purchase PTS');
$check(array_column(cr7_levels_config(), 'reward_pts') === [0,100,250,500,1000], 'promotion rewards match agreed one-time PTS values');
echo "OK: {$checks} OneClickDZ helper checks passed.\n";
