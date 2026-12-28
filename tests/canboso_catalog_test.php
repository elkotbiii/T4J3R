<?php
require_once __DIR__ . '/../wallet.php';
require_once __DIR__ . '/../canboso.php';

$passed = 0;
$check = static function (bool $condition, string $label) use (&$passed): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $passed++;
};

$check(canboso_api_base() === 'https://canboso.com/api/v2/telegram-buyer', 'default v2 buyer API base');
$rateHeaders = canboso_rate_limit_headers("HTTP/1.1 429 Too Many Requests\r\nRetry-After: 300\r\nX-RateLimit-Scope: products_buyer\r\nX-RateLimit-Penalty-Level: 2\r\nX-RateLimit-Limit: 30\r\nX-RateLimit-Remaining: 0\r\nX-RateLimit-Reset: 1785063900\r\n");
$check(($rateHeaders['retry_after'] ?? 0) === 300, 'parse Canboso Retry-After seconds');
$check(($rateHeaders['scope'] ?? '') === 'products_buyer' && ($rateHeaders['penalty_level'] ?? 0) === 2, 'parse Canboso rate-limit scope and penalty level');
$check(($rateHeaders['limit'] ?? 0) === 30 && ($rateHeaders['remaining'] ?? -1) === 0 && ($rateHeaders['reset'] ?? 0) === 1785063900, 'parse Canboso rate-limit bucket counters');
$bodyRateDetails = canboso_rate_limit_details('', ['rateLimit' => ['scope' => 'global_key', 'penaltyLevel' => 3, 'retryAfter' => 900]]);
$check(($bodyRateDetails['retry_after'] ?? 0) === 900 && ($bodyRateDetails['scope'] ?? '') === 'global_key', 'read Canboso rate-limit retry details from JSON body');
$check(($bodyRateDetails['penalty_level'] ?? 0) === 3, 'read Canboso penalty level from JSON body');
$headerWins = canboso_rate_limit_details("Retry-After: 12\r\nX-RateLimit-Scope: nginx_ip\r\n", ['rateLimit' => ['scope' => 'global_ip', 'retryAfter' => 900]]);
$check(($headerWins['retry_after'] ?? 0) === 12 && ($headerWins['scope'] ?? '') === 'nginx_ip', 'prefer authoritative Canboso response headers over JSON hints');
$rateWaitMessage = canboso_response_error_message([
    'status' => 429,
    'error' => 'Too many requests.',
    'retry_after' => 300,
    'rate_limit' => ['scope' => 'global_key'],
]);
$check(str_contains($rateWaitMessage, '300') && str_contains($rateWaitMessage, 'global_key'), 'show exact wait and rate-limit scope to the admin');



$check(canboso_order_reference(['orderCode' => 'CB-100']) === 'CB-100', 'read Canboso camel-case order code');
$check(canboso_order_reference(['order_code' => 'CB-101']) === 'CB-101', 'read Canboso snake-case order code');
$check(canboso_order_reference(['order_id' => 'CB-102']) === 'CB-102', 'read Canboso order id fallback');
$check(canboso_order_reference(['id' => 'CB-103']) === 'CB-103', 'read Canboso generic id fallback');
$check(canboso_order_reference(['orderCode' => '', 'id' => 'CB-104']) === 'CB-104', 'skip empty order code and use fallback');
$check(canboso_order_reference(['orderCode' => str_repeat('A', 80)]) === str_repeat('A', 64), 'bound provider reference length');
$check(canboso_status_is_completed('completed'), 'recognize completed order status');
$check(canboso_status_is_completed('complete'), 'recognize complete order status');
$check(canboso_status_is_completed('done'), 'recognize done order status');
$check(canboso_status_is_completed('success'), 'recognize success order status');
$check(canboso_status_is_completed('fulfilled'), 'recognize fulfilled order status');
$rateLimitedSnapshot = json_decode(canboso_reconciliation_snapshot(['status' => 429, 'retry_after' => 300], 1000), true);
$check(($rateLimitedSnapshot['_canboso_reconcile']['retry_after_until'] ?? 0) === 1300, 'persist exact Canboso Retry-After deadline');
$check(!canboso_reconciliation_is_due(['provider_result' => json_encode($rateLimitedSnapshot)], 1299), 'do not reconcile before Retry-After expires');
$check(canboso_reconciliation_is_due(['provider_result' => json_encode($rateLimitedSnapshot)], 1300), 'allow reconciliation at Retry-After deadline');
$fallback429 = json_decode(canboso_reconciliation_snapshot(['status' => 429], 2000), true);
$check(($fallback429['_canboso_reconcile']['retry_delay_seconds'] ?? 0) === 12, 'use documented 12-second quiet period when Retry-After is absent');
$conflictDelay = canboso_retry_delay_seconds(['status' => 409]);
$check($conflictDelay === 30, 'cool down idempotency conflict and purchase-in-progress responses');
$serverErrorDelay = canboso_retry_delay_seconds(['status' => 503]);
$check($serverErrorDelay === 60, 'cool down ambiguous server errors before same-key replay');

foreach (['paid', 'processing', 'pending', 'review', 'failed', 'rejected', 'cancelled'] as $nonCompletedStatus) {
    $check(!canboso_status_is_completed($nonCompletedStatus), 'do not complete a Canboso order with status ' . $nonCompletedStatus);
}

$check(canboso_product_price_cents(['price' => ['amount' => '4.25', 'currency' => 'USD']]) === 425, 'parse current v2 USD price object');
$check(canboso_product_price_cents(['price' => ['amount' => '12.50', 'currency' => 'USDT']]) === 1250, 'accept current v2 USDT price object');
$check(canboso_product_price_cents(['usdPricing' => '4.25']) === 425, 'support legacy explicit USD product price');
$check(canboso_product_price_cents(['walletCurrency' => 'USD', 'walletPricing' => '3']) === 300, 'accept wallet price only when the provider explicitly reports USD');
$check(canboso_product_price_cents(['walletPricing' => '3']) === 0, 'reject wallet price with unknown currency');
$check(canboso_product_price_cents(['walletCurrency' => 'EUR', 'walletPricing' => '3']) === 0, 'reject unsupported non-USD currency');
$check(canboso_product_price_cents(['price' => ['amount' => '25000', 'currency' => 'VND']]) === 0, 'do not invent FX for foreign-currency products');
$categoryCases = [
    [['name' => 'ChatGPT Plus 1 Month'], 'ChatGPT'],
    [['name' => 'API-GPT Premium Key'], 'API-GPT'],
    [['name' => 'Claude Pro Account'], 'Claude'],
    [['name' => 'Gemini Advanced'], 'Gemini'],
    [['name' => 'Grok Premium'], 'Grok'],
    [['name' => 'Veo Ultra'], 'إنشاء الصور والفيديو'],
    [['name' => 'CapCut Pro'], 'CapCut'],
    [['name' => 'Canva Teams'], 'Canva'],

    [['name' => 'ADMIN CANVA'], 'Canva'],
    [['name' => 'Admin Cavan Pro 50 SLOT 12 Months warranty 24H'], 'Canva'],
    [['productName' => 'ADMIN CANVA PRO 1 YEAR'], 'Canva'],
    [['name' => 'API CODEX'], 'API-GPT'],
    [['name' => 'TOKEN CODEX'], 'API-GPT'],
    [['name' => 'ADMIN MS365 PREMIUM 1TB 5 SLOTS 1 YEAR full warranty'], 'Microsoft'],
    [['name' => 'Adobe Creative Cloud'], 'Adobe'],
    [['name' => 'HeyGen Creator'], 'HeyGen'],
    [['name' => 'Gmail Account'], 'Gmail'],
    [['name' => 'GPM Login'], 'GPM Login'],
    [['name' => 'Facebook Account'], 'Facebook'],
    [['name' => 'Instagram Account'], 'Instagram'],
    [['name' => 'TikTok Account'], 'TikTok'],
    [['name' => 'Telegram Premium'], 'Telegram'],
    [['name' => 'YouTube Premium'], 'YouTube'],
    [['name' => 'Spotify Premium'], 'Spotify'],
    [['name' => 'Netflix Account'], 'Netflix'],
    [['name' => 'ElevenLabs Creator'], 'ElevenLabs'],
    [['name' => 'Lovable Pro'], 'Lovable'],
    [['name' => 'Proton Mail Plus'], 'Proton'],
    [['name' => 'Pipit Pro Annual'], 'Pipit Pro'],
    [['name' => 'Muse AI Premium'], 'Muse AI'],
    [['name' => 'LinkedIn Premium'], 'LinkedIn'],
    [['name' => 'Suno Pro'], 'Suno'],
    [['name' => 'Genspark Plus'], 'Genspark'],
    [['name' => 'Coursera Plus'], 'Coursera'],
    [['name' => 'Amazon VIP 1.2.3'], 'Amazon VIP'],
    [['name' => 'Meitu VIP'], 'Meitu'],
    [['name' => 'MB Bank Account'], 'MB Bank'],
    [['name' => 'Microsoft 365'], 'Microsoft'],
    [['name' => 'Midjourney Image Generator'], 'إنشاء الصور والفيديو'],
    [['name' => 'Runway Gen-3 Video'], 'إنشاء الصور والفيديو'],
    [['name' => 'Unknown Digital Subscription'], 'منتجات أخرى'],
    [['name' => 'Unlisted Digital Product'], 'منتجات أخرى'],
    [['name' => 'Generic GPT endpoint', 'productType' => 'api'], 'API-GPT'],
];
foreach ($categoryCases as [$productCase, $expectedCategory]) {
    $check(canboso_classify_product($productCase) === $expectedCategory,
        'classify Canboso product ' . ($productCase['name'] ?? 'unnamed') . ' into ' . $expectedCategory);
}


$requirements = canboso_product_requirements([
    'purchaseRequirements' => [
        'customerEmail' => true,
        'slotMonths' => true,
        'allowedMonths' => [1, 3, 6],
    ],
]);
$check(count($requirements) === 2, 'map email and subscription duration requirements');
$check($requirements[0]['key'] === 'customer_email' && $requirements[0]['type'] === 'email', 'email field mapping');
$check($requirements[1]['key'] === 'slot_months' && $requirements[1]['type'] === 'select', 'slot duration select mapping');
$check($requirements[1]['options'][2]['value'] === '6', 'slot duration options preserved');
$accountRequirements = canboso_product_requirements(['purchaseRequirements' => ['customerAccounts' => true]]);
$check(count($accountRequirements) === 1 && $accountRequirements[0]['key'] === 'customer_accounts', 'map upgrade-account customerAccounts requirement');
$check($accountRequirements[0]['required'] && $accountRequirements[0]['max_length'] === 5000, 'require bounded multiline customer account input');

$result = canboso_result_text(['data' => ['order' => ['orderCode' => 'CB-123', 'status' => 'completed'], 'delivery' => ['accounts' => [['user' => 'demo@example.test', 'password' => 'test-only', 'expiryText' => '30 days']]]]]);
$check(str_contains($result, 'demo@example.test') && str_contains($result, 'test-only') && str_contains($result, 'CB-123'), 'format v2 order code and delivered account credentials');
$missingKey = canboso_request('GET', 'products');
$check(!$missingKey['ok'] && $missingKey['code'] === 'not_configured', 'missing buyer key fails closed without a network request');

putenv('CANBOSO_API_KEY=unit-test-key');
putenv('CANBOSO_LIVE=0');
$check(canboso_is_configured() && !canboso_live_enabled(), 'catalog access configuration does not imply live purchasing');
putenv('CANBOSO_LIVE=1');
$check(canboso_live_enabled(), 'live purchasing requires explicit enablement plus buyer key');

putenv('CANBOSO_API_BASE_URL=http://127.0.0.1:8765/api/v2/telegram-buyer');
putenv('CANBOSO_API_AUTH_MODE=query_body');
$productsResponse = canboso_products();
$check($productsResponse['ok'] && count($productsResponse['products']) === 1, 'GET v2 products endpoint');
$check(($productsResponse['raw']['received_key'] ?? '') === 'unit-test-key', 'buyer key sent as GET query parameter');
$exactOrders = canboso_orders('CB-OLDER-ORDER');
$exactPayload = $exactOrders['data']['data'] ?? $exactOrders['data'] ?? [];
$check($exactOrders['ok'] && ($exactPayload['received_order_code'] ?? '') === 'CB-OLDER-ORDER', 'request exact Canboso orderCode history lookup');
$invalidExactOrders = canboso_orders(' ');
$check(!$invalidExactOrders['ok'] && $invalidExactOrders['code'] === 'invalid_order_code', 'reject empty exact orderCode without network request');

$product = $productsResponse['products'][0];
$check(($product['productId'] ?? '') === 'mock-sub-001', 'normalize v2 product identifier');
$check(canboso_product_price_cents($product) === 250, 'read v2 USD product price');
$requirementsV2 = canboso_product_requirements($product);
$check(count($requirementsV2) === 2 && $requirementsV2[0]['key'] === 'customer_email', 'read v2 purchase requirements');

$purchaseResponse = canboso_purchase([
    'product_id' => 'mock-sub-001',
    'quantity' => 1,
    'customer_email' => 'demo@example.test',
    'slot_months' => 3,
    'idempotency_key' => 'store-order:test-123',
]);
$check($purchaseResponse['ok'], 'POST v2 purchase endpoint');
$received = $purchaseResponse['data']['data']['received'] ?? [];
$check(($received['key'] ?? '') === 'unit-test-key', 'buyer key sent in purchase JSON body');
$check(($received['idempotency'] ?? '') === 'store-order:test-123', 'stable Idempotency-Key header forwarded');
$replayOrder = [
    'wallet_ledger_key' => 'store-order:stable-reconcile-key',
    'qty' => 2,
    'inputs' => json_encode([
        'customer_email' => 'repeat@example.test',
        'slot_months' => 3,
        'customer_accounts' => "one@example.test\ntwo@example.test",
    ]),
];
$replayed = canboso_purchase_for_order($replayOrder, ['provider_service_id' => 'mock-upgrade-001']);
$replayedBody = $replayed['data']['data']['received'] ?? [];

$check($replayed['ok'] && ($replayedBody['idempotency'] ?? '') === 'store-order:stable-reconcile-key', 'replay purchase with original persisted idempotency key');
$check(($replayedBody['product_id'] ?? '') === 'mock-upgrade-001' && ($replayedBody['quantity'] ?? 0) === 2, 'reconstruct original product and quantity for idempotent replay');
$check(($replayedBody['customer_email'] ?? '') === 'repeat@example.test' && ($replayedBody['slot_months'] ?? 0) === 3, 'reconstruct original optional purchase fields');
$check(($replayedBody['customer_accounts'] ?? []) === ['one@example.test', 'two@example.test'], 'reconstruct exact per-unit customer account array');

$check(($received['product_id'] ?? '') === 'mock-sub-001' && (int) ($received['slot_months'] ?? 0) === 3, 'purchase request fields forwarded');
$accountsPurchase = canboso_purchase([
    'product_id' => 'mock-upgrade-001',
    'quantity' => 2,
    'customer_accounts' => "first@example.test\nsecond@example.test",
    'idempotency_key' => 'store-order:test-124',
]);
$check($accountsPurchase['ok'], 'POST upgrade-account purchase with per-unit accounts');
$accountsReceived = $accountsPurchase['data']['data']['received'] ?? [];
$check(($accountsReceived['customer_accounts'] ?? []) === ['first@example.test', 'second@example.test'], 'send customer_accounts as one array item per quantity');
$mismatchPurchase = canboso_purchase([
    'product_id' => 'mock-upgrade-001',
    'quantity' => 2,
    'customer_accounts' => "only-one@example.test",
    'idempotency_key' => 'store-order:test-125',
]);
$check(!$mismatchPurchase['ok'] && $mismatchPurchase['code'] === 'customer_accounts_quantity_mismatch', 'reject account count that differs from purchase quantity without network request');
$deliveryText = canboso_result_text(['data' => $purchaseResponse['data']]);
$check(str_contains($deliveryText, 'demo@example.test') && str_contains($deliveryText, 'test-password-only'), 'format v2 delivered account credentials');

putenv('CANBOSO_API_KEY');
putenv('CANBOSO_LIVE');
putenv('CANBOSO_API_BASE_URL');
putenv('CANBOSO_API_AUTH_MODE');

echo "OK: {$passed} Canboso adapter checks\n";
