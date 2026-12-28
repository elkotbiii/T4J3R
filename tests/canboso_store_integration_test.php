<?php
require_once __DIR__ . '/../wallet.php';
require_once __DIR__ . '/../store.php';
require_once __DIR__ . '/../canboso.php';

$host = getenv('WALLET_TEST_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('WALLET_TEST_DB_PORT') ?: 3306);
$user = getenv('WALLET_TEST_DB_USER') ?: 'root';
$password = getenv('WALLET_TEST_DB_PASSWORD') ?: 'root';
$name = getenv('WALLET_TEST_DB_NAME') ?: 'kilwa_wallet_test';

// This integration test deletes and rebuilds provider catalog fixtures. It may
// run only against the explicitly opted-in, disposable local CI database.
if (getenv('WALLET_TEST_ALLOW_SCHEMA_RESET') !== '1'
    || $name !== 'kilwa_wallet_test'
    || !in_array($host, ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('Refusing destructive Canboso integration test: explicit opt-in, local host, and kilwa_wallet_test database are required.');
}
$db = new mysqli($host, $user, $password, $name, $port);
if ($db->connect_errno) {
    fwrite(STDERR, "Could not connect to MySQL test database: {$db->connect_error}\n");
    exit(1);
}
$db->set_charset('utf8mb4');

$GLOBALS['store_test_bot_calls'] = 0;
$GLOBALS['store_test_last_edit'] = null;
if (!function_exists('bot')) {
    function bot($method, $params = []) {
        if ($method === 'sendMessage') $GLOBALS['store_test_bot_calls']++;
        if ($method === 'EditMessageText') $GLOBALS['store_test_last_edit'] = $params;
        return (object) ['ok' => true];
    }
}

$passed = 0;
$check = static function (bool $condition, string $label) use (&$passed): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $passed++;
};

putenv('CANBOSO_API_KEY=unit-test-key');
putenv('CANBOSO_API_BASE_URL=http://127.0.0.1:8765/api/v2/telegram-buyer');
putenv('CANBOSO_API_AUTH_MODE=query_body');

wallet_bootstrap($db);
store_bootstrap($db);
$subscriptionCategoryId = store_category_id_for_name($db, 'الاشتراكات', 'subscriptions');
store_pricing_save_rule($db, 'canboso', $subscriptionCategoryId, 'fixed', 10);
store_pricing_save_rule($db, 's7sh', $subscriptionCategoryId, 'percent', 300);
$canbosoRule = store_pricing_get_rule($db, 'canboso', $subscriptionCategoryId);
$s7shRule = store_pricing_get_rule($db, 's7sh', $subscriptionCategoryId);
$check($canbosoRule['mode'] === 'fixed' && (int) $canbosoRule['value'] === 10, 'Canboso section rule is independent and fixed at $0.10');
$check($s7shRule['mode'] === 'percent' && (int) $s7shRule['value'] === 300, 'S7SH section rule is independent at 3 percent');
$db->query("DELETE FROM store_offers WHERE provider='canboso'");
$db->query("DELETE FROM store_services WHERE provider='canboso'");

[$ok, $message] = canboso_sync_catalog($db);
$check($ok, 'Canboso catalog sync succeeds against the mock v2 API');
$service = store_one($db, "SELECT * FROM store_services WHERE provider='canboso' AND provider_service_id='mock-sub-001' LIMIT 1");
$check((bool) $service, 'Canboso product is inserted into the existing store services table');
$serviceCategory = store_one($db, "SELECT name,category_scope FROM store_categories WHERE id=? LIMIT 1", 'i', [(int) $service['category_id']]);
$check(($serviceCategory['name'] ?? '') === 'منتجات أخرى' && ($serviceCategory['category_scope'] ?? '') === 'subscriptions',
    'unrecognized Canboso products are retained in the subscriptions catch-all category');
$check((int) $service['cost_usd_cents'] === 250, 'supplier USD price is stored as integer cents');
$check((int) $service['price_usd_cents'] === 260, '$0.10 section profit is applied once to Canboso provider cost');
$check((int) $service['active'] === 1, 'available USD product is active');
$requirements = json_decode((string) $service['requirements'], true);
$check(is_array($requirements) && count($requirements) === 2, 'product purchase requirements are saved');
$offer = store_one($db, "SELECT * FROM store_offers WHERE service_id=? AND provider='canboso' LIMIT 1", 'i', [(int) $service['id']]);
$check((bool) $offer, 'Canboso product is represented by an offer in the existing store');
$check((int) $offer['price_usd_cents'] === 260, 'offer price uses the same section rule in USD cents');
store_show_provider_categories($db, [], 1, 1, 'canboso');
$canbosoMenu = json_decode((string) ($GLOBALS['store_test_last_edit']['reply_markup'] ?? ''), true);
$canbosoCallbacks = [];
foreach (($canbosoMenu['inline_keyboard'] ?? []) as $buttonRow) {
    foreach ($buttonRow as $button) $canbosoCallbacks[] = (string) ($button['callback_data'] ?? '');
}
$check((bool) array_filter($canbosoCallbacks, static fn($callback) => str_starts_with($callback, 'st|cbc|canboso|')),
    'dedicated Canboso menu exposes only provider-scoped category callbacks');
$check((bool) array_filter($canbosoCallbacks, static fn($callback) => str_contains($callback, '|' . (int) $service['category_id'] . '|')),
    'Canboso menu exposes the category assigned to the imported product');
store_show_provider_services($db, [], 1, 1, 'canboso', (int) $service['category_id'], 0);
$canbosoServicesMenu = json_decode((string) ($GLOBALS['store_test_last_edit']['reply_markup'] ?? ''), true);
$canbosoServiceCallbacks = [];
foreach (($canbosoServicesMenu['inline_keyboard'] ?? []) as $buttonRow) {
    foreach ($buttonRow as $button) $canbosoServiceCallbacks[] = (string) ($button['callback_data'] ?? '');
}
$check((bool) array_filter($canbosoServiceCallbacks, static fn($callback) => str_starts_with($callback, 'st|cs|') && str_ends_with($callback, '|canboso')),
    'Canboso service listing keeps provider scope when opening a product');
$overrideCents = 499;
store_q($db, 'UPDATE store_offers SET price_override_cents=?,price_usd_cents=? WHERE id=?', 'iii', [$overrideCents, $overrideCents, (int) $offer['id']]);
// Historical points are compatibility data only: provider sync must not rewrite them.
store_q($db, 'UPDATE store_services SET price_points=120 WHERE id=?', 'i', [(int) $service['id']]);
store_q($db, 'UPDATE store_offers SET price_points=60 WHERE id=?', 'i', [(int) $offer['id']]);

[$okAgain, $messageAgain] = canboso_sync_catalog($db);
$check($okAgain, 'repeated Canboso catalog sync succeeds');
$again = store_one($db, "SELECT COUNT(*) AS n FROM store_services WHERE provider='canboso' AND provider_service_id='mock-sub-001'");
$check((int) ($again['n'] ?? 0) === 1, 'repeated sync updates instead of duplicating a product');
$serviceAgain = store_one($db, "SELECT * FROM store_services WHERE provider='canboso' AND provider_service_id='mock-sub-001' LIMIT 1");
$offerAgain = store_one($db, "SELECT * FROM store_offers WHERE service_id=? AND provider='canboso' LIMIT 1", 'i', [(int) $serviceAgain['id']]);
$check((int) $serviceAgain['price_usd_cents'] === 260, 'repeated sync recalculates from provider cost without compounding markup');
$check((int) $offerAgain['price_usd_cents'] === 499 && (int) $offerAgain['price_override_cents'] === 499, 'per-product sale override survives repeated provider sync');
$check((int) $serviceAgain['price_points'] === 120 && (int) $offerAgain['price_points'] === 60,
    'repeated Canboso provider sync preserves legacy points columns without using them for USD pricing');

// The exact-lookup cursor must move beyond the first 20 rows even when
// all checks happen in the same database second.
// Keep the rotation assertion isolated from orders left by earlier test runs.
$db->query("DELETE FROM store_orders WHERE service_id IN (SELECT id FROM store_services WHERE provider='canboso')");
$rotationIds = [];
$rotationInsert = $db->prepare("INSERT INTO store_orders
    (user_id,service_id,offer_id,service_name,offer_name,qty,amount_points,amount_usd_cents,wallet_ledger_key,status,provider_reference,provider_status,provider_final,provider_result)
    VALUES (?,?,?,?,?,1,0,100,?,'review',?,'paid',0,'{}')");
$check((bool) $rotationInsert, 'prepare Canboso lookup rotation fixtures');
for ($i = 1; $i <= 25; $i++) {
    $rotationUser = 880000000 + $i;
    $rotationService = (int) $serviceAgain['id'];
    $rotationOffer = (int) $offerAgain['id'];
    $rotationServiceName = (string) $serviceAgain['name'];
    $rotationOfferName = (string) $offerAgain['name'];
    $rotationKey = 'store-order:rotation-test-' . $i;
    $rotationReference = 'ROTATE-' . $i;
    $rotationInsert->bind_param('iiissss', $rotationUser, $rotationService, $rotationOffer, $rotationServiceName, $rotationOfferName, $rotationKey, $rotationReference);
    $check($rotationInsert->execute(), 'insert Canboso rotation fixture ' . $i);
    $rotationIds[] = (int) $db->insert_id;
}
$rotationInsert->close();
$firstLookupBatch = canboso_lookup_candidates($db, 20);
$check(count($firstLookupBatch) === 20, 'first Canboso exact-lookup batch contains 20 orders');
foreach ($firstLookupBatch as $candidate) {
    $check(canboso_mark_lookup_attempt($db, (int) $candidate['id']), 'mark Canboso lookup cursor for order ' . (int) $candidate['id']);
}
$secondLookupBatch = canboso_lookup_candidates($db, 20);
$firstLookupIds = array_map(static fn($row) => (int) $row['id'], $firstLookupBatch);
$secondLookupIds = array_map(static fn($row) => (int) $row['id'], $secondLookupBatch);
$untouchedRotationIds = array_values(array_diff($rotationIds, $firstLookupIds));
sort($untouchedRotationIds);
$nextBatchHead = array_slice($secondLookupIds, 0, count($untouchedRotationIds));
$check(count($secondLookupBatch) === 20, 'second Canboso exact-lookup batch remains full-sized');
$check(count($untouchedRotationIds) === 5, 'five Canboso rotation fixtures remain untouched after first batch');
$check($nextBatchHead === $untouchedRotationIds, 'second batch prioritizes all five untouched orders before revisiting older checked orders');
$check(count(array_intersect($untouchedRotationIds, $firstLookupIds)) === 0, 'untouched Canboso orders were not part of the first batch');
$db->query("DELETE FROM store_orders WHERE wallet_ledger_key LIKE 'store-order:rotation-test-%'");

// An ambiguous provider response is replayed only after its cooldown, using
// the exact stored order inputs and the original unique Idempotency-Key.
$reconcileKey = 'store-order:integration-reconcile-001';
$reconcileInputs = json_encode(['customer_email' => 'reconcile@example.test', 'slot_months' => 3], JSON_UNESCAPED_UNICODE);
$reconcileSnapshot = canboso_reconciliation_snapshot(['status' => 503, 'ambiguous' => true], time() - 120);
$insertRetry = $db->prepare("INSERT INTO store_orders
    (user_id,service_id,offer_id,service_name,offer_name,qty,amount_points,amount_usd_cents,wallet_ledger_key,status,inputs,provider_order_uuid,merchant_ref,provider_total_minor,provider_reference,provider_status,provider_final,provider_result,last_checked_at)
    VALUES (?,?,?,?,?,?,0,?,?,'review',?,?, '',0,'','unknown',0,?,DATE_SUB(NOW(), INTERVAL 2 SECOND))");
$check((bool) $insertRetry, 'prepare ambiguous Canboso order fixture');
$retryUser = 987654321;
$retryService = (int) $serviceAgain['id'];
$retryOffer = (int) $offerAgain['id'];
$retryServiceName = (string) $serviceAgain['name'];
$retryOfferName = (string) $offerAgain['name'];
$retryQty = 1;
$retryAmount = 499;
$retryUuid = 'integration-reconcile-uuid';
$insertRetry->bind_param('iiissiissss', $retryUser, $retryService, $retryOffer, $retryServiceName, $retryOfferName, $retryQty, $retryAmount, $reconcileKey, $reconcileInputs, $retryUuid, $reconcileSnapshot);
$check($insertRetry->execute(), 'insert ambiguous Canboso order fixture');
$retryOrderId = (int) $insertRetry->insert_id;
$insertRetry->close();
$rshq = [];
[$reconcileOk, $reconcileMessage] = canboso_sync_orders($db, $rshq);
$check($reconcileOk, 'Canboso order sync completes after an ambiguous purchase');
$reconciledOrder = store_one($db, 'SELECT * FROM store_orders WHERE id=?', 'i', [$retryOrderId]);
$check(($reconciledOrder['status'] ?? '') === 'completed', 'same-key replay recovers original completed Canboso order');
$check(($reconciledOrder['provider_reference'] ?? '') === 'MOCK-CB-001', 'same-key replay restores provider order reference');
$reconciledPayload = json_decode((string) ($reconciledOrder['provider_result'] ?? ''), true);
$check(($reconciledPayload['received']['idempotency'] ?? '') === $reconcileKey, 'reconciliation sends the original checkout idempotency key');

// A sender crash after claiming completion must be recoverable after its lease.
$db->query("UPDATE store_orders SET proof_sent=1,proof_sent_at=DATE_SUB(NOW(), INTERVAL 6 MINUTE),proof_sent_token='stale-test-claim' WHERE id=" . $retryOrderId);
$botCallsBeforeLeaseRetry = (int) $GLOBALS['store_test_bot_calls'];
store_notify_completion($db, $retryOrderId);
$check((int) $GLOBALS['store_test_bot_calls'] === $botCallsBeforeLeaseRetry + 1, 'expired completion delivery lease is reclaimed and sent again');
$leaseRetry = store_one($db, 'SELECT proof_sent,proof_sent_at,proof_sent_token FROM store_orders WHERE id=?', 'i', [$retryOrderId]);
$check((int) ($leaseRetry['proof_sent'] ?? 0) === 1 && (string) ($leaseRetry['proof_sent_token'] ?? '') !== 'stale-test-claim', 'reclaimed delivery claim replaces the stale token');

$db->query("DELETE FROM store_orders WHERE wallet_ledger_key='store-order:integration-reconcile-001'");
$db->query("DELETE FROM store_offers WHERE provider='canboso'");
$db->query("DELETE FROM store_services WHERE provider='canboso'");
$db->commit();
$db->close();
putenv('CANBOSO_API_KEY');
putenv('CANBOSO_API_BASE_URL');
putenv('CANBOSO_API_AUTH_MODE');

echo "OK: {$passed} Canboso store integration checks passed.\n";
