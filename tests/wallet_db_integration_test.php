<?php
// Keep TRC-20 approval tests isolated from production secrets and addresses.
putenv('USDT_TRC20_ADDRESS=2fed9518aeb57b485752b49fda568ae13f8216be');
putenv('BARIDIMOB_ACCOUNT=1111111111111111');
putenv('CCP_ACCOUNT_NUMBER=1234567890');
putenv('CCP_KEY=99');
putenv('CCP_BENEFICIARY_FIRST_NAME=Test');
putenv('CCP_BENEFICIARY_LAST_NAME=User');
require_once __DIR__ . '/../wallet.php';
require_once __DIR__ . '/../store.php';
require_once __DIR__ . '/../binance_pay.php';
require_once __DIR__ . '/../oneclickdz_flexy.php';
require_once __DIR__ . '/../tron_usdt_scan.php';

$host = getenv('WALLET_TEST_DB_HOST') ?: '127.0.0.1';
$user = getenv('WALLET_TEST_DB_USER') ?: 'root';
$pass = getenv('WALLET_TEST_DB_PASSWORD') ?: '';
$name = getenv('WALLET_TEST_DB_NAME') ?: 'kilwa_wallet_test';
$port = (int) (getenv('WALLET_TEST_DB_PORT') ?: 3306);

// This integration harness deliberately drops and recreates columns. Require
// an explicit opt-in and a dedicated disposable database name before connecting.
if (getenv('WALLET_TEST_ALLOW_SCHEMA_RESET') !== '1') {
    throw new RuntimeException('Refusing destructive wallet integration test: set WALLET_TEST_ALLOW_SCHEMA_RESET=1 only for a disposable test database.');
}
if ($name !== 'kilwa_wallet_test') {
    throw new RuntimeException('Refusing destructive wallet integration test: WALLET_TEST_DB_NAME must be exactly kilwa_wallet_test.');
}
if (!in_array($host, ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('Refusing destructive wallet integration test: database host must be local CI/test MySQL.');
}
$db = new mysqli($host, $user, $pass, $name, $port);
$db->set_charset('utf8mb4');
wallet_bootstrap($db);
store_bootstrap($db);
oneclickdz_orders_bootstrap($db);

// These legacy DZD rails are no longer seeded by production bootstrap (the
// current user-facing rails are Chargily). Keep explicit disabled rows only in
// this disposable integration database to exercise legacy deposit accounting.
$legacyPaymentFixture = $db->prepare("INSERT INTO wallet_payment_methods (method_key,label,account_info,instructions,enabled)
    VALUES (?, ?, ?, 'CI-only legacy payment fixture', 0)
    ON DUPLICATE KEY UPDATE label=VALUES(label), account_info=VALUES(account_info), instructions=VALUES(instructions), enabled=0");
foreach ([
    ['ccp', 'CI CCP', '1234567890 (Clé: 99) Test User'],
    ['baridimob', 'CI BaridiMob', '1111111111111111'],
] as [$methodKey, $label, $accountInfo]) {
    $legacyPaymentFixture->bind_param('sss', $methodKey, $label, $accountInfo);
    if (!$legacyPaymentFixture->execute()) {
        throw new RuntimeException('Could not create legacy DZD payment test fixture.');
    }
}
$legacyPaymentFixture->close();

// This suite intentionally simulates old schemas. Restore additive columns and
// remove reserved CI fixtures even when an assertion throws or the process exits.
$scanStateBeforeCleanup = null;
$scanStateCaptured = false;
register_shutdown_function(static function () use ($db, &$scanStateBeforeCleanup, &$scanStateCaptured): void {
    if (!$db instanceof mysqli || $db->connect_errno) return;
    try {
        $db->rollback();
        wallet_bootstrap($db);
        store_bootstrap($db);

        $cleanupSql = [
            "DELETE g FROM wallet_deposit_reference_guard g JOIN wallet_deposits d ON d.id=g.deposit_id WHERE d.user_id BETWEEN 910000 AND 930099",
            "DELETE FROM wallet_ledger WHERE user_id BETWEEN 910000 AND 930099",
            "DELETE FROM oneclickdz_orders WHERE user_id BETWEEN 910000 AND 930099",
            "DELETE FROM wallet_chargily_checkouts WHERE user_id BETWEEN 910000 AND 930099",
            "DELETE FROM wallet_chargily_checkouts WHERE user_id BETWEEN 910000 AND 930099",
            "DELETE FROM wallet_deposits WHERE user_id BETWEEN 910000 AND 930099",
            "DELETE FROM wallet_accounts WHERE user_id BETWEEN 910000 AND 930099",
            "UPDATE wallet_payment_methods SET enabled=0 WHERE method_key='chargily_cib'",
            "UPDATE wallet_payment_methods SET enabled=0 WHERE method_key='chargily_cib'",
            "DELETE FROM store_orders WHERE user_id BETWEEN 910000 AND 930099",
            "DELETE o FROM store_offers o JOIN store_services s ON s.id=o.service_id WHERE s.name LIKE 'CI %'",
            "DELETE FROM store_services WHERE name LIKE 'CI %'",
            "DELETE FROM wallet_payment_methods WHERE method_key='test_usdt'",
            "DELETE FROM wallet_deposit_reference_guard WHERE method_key='test_usdt'",
        ];
        foreach ($cleanupSql as $sql) {
            if (!$db->query($sql)) throw new RuntimeException('CI fixture cleanup failed: ' . $db->error);
        }
        $tableExists = static function (string $table) use ($db): bool {
            $stmt = $db->prepare("SELECT COUNT(*) AS n FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?");
            $stmt->bind_param('s', $table);
            $stmt->execute();
            $exists = (int) ($stmt->get_result()->fetch_assoc()['n'] ?? 0) > 0;
            $stmt->close();
            return $exists;
        };
        if ($tableExists('binance_pay_webhook_events')) {
            $db->query("DELETE FROM binance_pay_webhook_events WHERE merchant_trade_no LIKE 'CI-%'");
        }
        if ($tableExists('binance_pay_orders')) {
            $db->query("DELETE FROM binance_pay_orders WHERE merchant_trade_no LIKE 'CI-%'");
        }

        if ($scanStateCaptured) {
            if (is_array($scanStateBeforeCleanup)) {
                $stmt = $db->prepare("INSERT INTO tron_usdt_scan_state (state_key,cursor_value,watermark_timestamp,window_max_timestamp) VALUES ('events',?,?,?) ON DUPLICATE KEY UPDATE cursor_value=VALUES(cursor_value),watermark_timestamp=VALUES(watermark_timestamp),window_max_timestamp=VALUES(window_max_timestamp)");
                $cursor = $scanStateBeforeCleanup['cursor_value'];
                $watermark = (int) $scanStateBeforeCleanup['watermark_timestamp'];
                $windowMax = (int) $scanStateBeforeCleanup['window_max_timestamp'];
                $stmt->bind_param('sii', $cursor, $watermark, $windowMax);
                $stmt->execute();
                $stmt->close();
            } else {
                $db->query("DELETE FROM tron_usdt_scan_state WHERE state_key='events'");
            }
        }
        $db->commit();
    } catch (Throwable $cleanupError) {
        fwrite(STDERR, "CI cleanup warning: " . $cleanupError->getMessage() . "\n");
    }
});

// Simulate the pre-DZD wallet schema: preserve an existing pending deposit while
// the three later DZD snapshot columns are absent, then run the real bootstrap.
$legacyDepositKey = 'ci-legacy-schema-' . bin2hex(random_bytes(8));
$legacyDepositInsert = $db->prepare("INSERT INTO wallet_deposits (user_id,amount_cents,payment_method,payment_reference,proof_file_id,status,actual_amount_cents,acknowledged,idempotency_key) VALUES (910063,100,'ccp','','legacy-proof','pending',0,1,?)");
$legacyDepositInsert->bind_param('s', $legacyDepositKey);
if (!$legacyDepositInsert->execute()) throw new RuntimeException('Could not create legacy deposit fixture.');
$legacyDepositId = (int) $legacyDepositInsert->insert_id;
$legacyDepositInsert->close();
if (!$db->query("ALTER TABLE wallet_deposits
    DROP COLUMN actual_amount_dzd,
    DROP COLUMN exchange_rate_dzd_per_usd,
    DROP COLUMN credited_amount_cents")) {
    throw new RuntimeException('Could not simulate the pre-DZD wallet schema: ' . $db->error);
}
wallet_bootstrap($db);
$legacySchemaCheck = $db->prepare("SELECT user_id,amount_cents,payment_method,status,proof_file_id,actual_amount_dzd,exchange_rate_dzd_per_usd,credited_amount_cents FROM wallet_deposits WHERE id=?");
$legacySchemaCheck->bind_param('i', $legacyDepositId);
$legacySchemaCheck->execute();
$legacySchemaRow = $legacySchemaCheck->get_result()->fetch_assoc();
$legacySchemaCheck->close();
if (!$legacySchemaRow
    || (int) $legacySchemaRow['user_id'] !== 910063
    || (int) $legacySchemaRow['amount_cents'] !== 100
    || $legacySchemaRow['payment_method'] !== 'ccp'
    || $legacySchemaRow['status'] !== 'pending'
    || $legacySchemaRow['proof_file_id'] !== 'legacy-proof'
    || (int) $legacySchemaRow['actual_amount_dzd'] !== 0
    || (int) $legacySchemaRow['exchange_rate_dzd_per_usd'] !== 0
    || (int) $legacySchemaRow['credited_amount_cents'] !== 0) {
    throw new RuntimeException('Wallet bootstrap did not preserve legacy deposits and add safe zero-valued DZD columns.');
}
$legacyDepositDelete = $db->prepare("DELETE FROM wallet_deposits WHERE id=?");
$legacyDepositDelete->bind_param('i', $legacyDepositId);
$legacyDepositDelete->execute();
$legacyDepositDelete->close();

// Simulate an older points-only store schema and prove that USD columns are
// added with zero defaults without converting or overwriting legacy point prices.
$legacyServiceName = 'ci-legacy-store-' . bin2hex(random_bytes(6));
$legacyServiceInsert = $db->prepare("INSERT INTO store_services (category_id,name,provider,price_points,active) VALUES (1,?,'manual',120,0)");
$legacyServiceInsert->bind_param('s', $legacyServiceName);
$legacyServiceInsert->execute();
$legacyServiceId = (int) $legacyServiceInsert->insert_id;
$legacyServiceInsert->close();
$legacyOfferInsert = $db->prepare("INSERT INTO store_offers (service_id,name,qty,price_points,active) VALUES (?, 'Legacy points package', 1, 60, 0)");
$legacyOfferInsert->bind_param('i', $legacyServiceId);
$legacyOfferInsert->execute();
$legacyOfferId = (int) $legacyOfferInsert->insert_id;
$legacyOfferInsert->close();
if (!$db->query("ALTER TABLE store_services DROP COLUMN price_usd_cents")
    || !$db->query("ALTER TABLE store_offers DROP COLUMN price_usd_cents")
    || !$db->query("ALTER TABLE store_orders DROP COLUMN amount_usd_cents")) {
    throw new RuntimeException('Could not simulate the legacy points-only store schema: ' . $db->error);
}
store_bootstrap($db);
$legacyStoreCheck = $db->prepare("SELECT s.price_points AS service_points,s.price_usd_cents AS service_usd,o.price_points AS offer_points,o.price_usd_cents AS offer_usd FROM store_services s JOIN store_offers o ON o.service_id=s.id WHERE s.id=? AND o.id=?");
$legacyStoreCheck->bind_param('ii', $legacyServiceId, $legacyOfferId);
$legacyStoreCheck->execute();
$legacyStoreRow = $legacyStoreCheck->get_result()->fetch_assoc();
$legacyStoreCheck->close();
if (!$legacyStoreRow
    || (int) $legacyStoreRow['service_points'] !== 120
    || (int) $legacyStoreRow['offer_points'] !== 60
    || (int) $legacyStoreRow['service_usd'] !== 0
    || (int) $legacyStoreRow['offer_usd'] !== 0) {
    throw new RuntimeException('Store bootstrap changed legacy point prices or failed to add zero-valued USD prices.');
}
// Updating the USD sale price must not overwrite either legacy points value.
store_set_service_price_usd($db, $legacyServiceId, 250);
$legacyPricePreservation = $db->prepare("SELECT s.price_points AS service_points,s.price_usd_cents AS service_usd,o.price_points AS offer_points,o.price_usd_cents AS offer_usd FROM store_services s JOIN store_offers o ON o.service_id=s.id WHERE s.id=? AND o.id=?");
$legacyPricePreservation->bind_param('ii', $legacyServiceId, $legacyOfferId);
$legacyPricePreservation->execute();
$legacyPriceRow = $legacyPricePreservation->get_result()->fetch_assoc();
$legacyPricePreservation->close();
if (!$legacyPriceRow
    || (int) $legacyPriceRow['service_points'] !== 120
    || (int) $legacyPriceRow['offer_points'] !== 60
    || (int) $legacyPriceRow['service_usd'] !== 250
    || (int) $legacyPriceRow['offer_usd'] !== 250) {
    throw new RuntimeException('Updating a USD service price changed legacy point prices or failed to update the USD prices.');
}
$legacyOfferDelete = $db->prepare("DELETE FROM store_offers WHERE id=?");
$legacyOfferDelete->bind_param('i', $legacyOfferId);
$legacyOfferDelete->execute();
$legacyOfferDelete->close();
$legacyServiceDelete = $db->prepare("DELETE FROM store_services WHERE id=?");
$legacyServiceDelete->bind_param('i', $legacyServiceId);
$legacyServiceDelete->execute();
$legacyServiceDelete->close();

// Chargily payment rails are seeded with instructions but remain disabled by default.
$chargilyMethods = [];
$chargilyResult = $db->query("SELECT method_key,label,account_info,enabled FROM wallet_payment_methods WHERE method_key='chargily_cib'");
while ($chargilyRow = $chargilyResult->fetch_assoc()) $chargilyMethods[$chargilyRow['method_key']] = $chargilyRow;
if (!isset($chargilyMethods['chargily_cib'])
    || trim((string) $chargilyMethods['chargily_cib']['account_info']) === ''
    || (int) $chargilyMethods['chargily_cib']['enabled'] !== 0
    || stripos((string) $chargilyMethods['chargily_cib']['label'], 'CIB / SATIM') === false) {
    throw new RuntimeException('The single CIB / SATIM Chargily rail must be seeded with instructions and remain disabled by default.');
}

// A stale in-flight provider poll must not overwrite a provider-final state.
$finalStateKey = 'ci-final-state-' . bin2hex(random_bytes(8));
$finalStateInsert = $db->prepare("INSERT INTO store_orders (user_id,service_id,offer_id,wallet_ledger_key,status,provider_status,provider_final) VALUES (910097,1,1,?,'review','review_required',1)");
$finalStateInsert->bind_param('s', $finalStateKey);
$finalStateInsert->execute();
$finalStateId = (int) $finalStateInsert->insert_id;
$finalStateInsert->close();
// A stale poll says "rejected/final", but the already-accepted final review
// snapshot must win and the stale response must not trigger a refund.
$stalePollRejected = !store_apply_provider_snapshot(
    $db, $finalStateId, 'rejected', 'rejected', true, 'stale-ref', '{}', 0
);
$staleCreateRejected = !store_apply_provider_create_snapshot(
    $db, $finalStateId, 'rejected', 'stale-provider-uuid', 'rejected', true, 'stale-create-ref', 0, '{}'
);
$staleErrorRejected = !store_apply_provider_error(
    $db, $finalStateId, 'insufficient_balance', 'stale create error'
);
$finalStateRow = $db->prepare("SELECT status,provider_status,provider_final FROM store_orders WHERE id=?");
$finalStateRow->bind_param('i', $finalStateId);
$finalStateRow->execute();
$finalState = $finalStateRow->get_result()->fetch_assoc();
$finalStateRow->close();
$finalStatePreserved = $finalState && $finalState['status'] === 'review' && $finalState['provider_status'] === 'review_required' && (int) $finalState['provider_final'] === 1;
$finalStateCleanup = $db->prepare("DELETE FROM store_orders WHERE id=?");
$finalStateCleanup->bind_param('i', $finalStateId);
$finalStateCleanup->execute();
$finalStateCleanup->close();

// Manual completion must never turn a refunded order back into a completed one.
$refundedOrderKey = 'ci-manual-complete-refunded-' . bin2hex(random_bytes(8));
$refundedOrderInsert = $db->prepare("INSERT INTO store_orders (user_id,service_id,offer_id,wallet_ledger_key,status) VALUES (910099,1,1,?,'refunded')");
$refundedOrderInsert->bind_param('s', $refundedOrderKey);
$refundedOrderInsert->execute();
$refundedOrderId = (int) $refundedOrderInsert->insert_id;
$refundedOrderInsert->close();
$manualCompleteRejected = !store_mark_order_completed($db, $refundedOrderId);
$refundedOrderRow = $db->prepare("SELECT status FROM store_orders WHERE id=?");
$refundedOrderRow->bind_param('i', $refundedOrderId);
$refundedOrderRow->execute();
$refundedOrderStatus = $refundedOrderRow->get_result()->fetch_assoc();
$refundedOrderRow->close();
$refundedOrderPreserved = $refundedOrderStatus && $refundedOrderStatus['status'] === 'refunded';
$refundedOrderCleanup = $db->prepare("DELETE FROM store_orders WHERE id=?");
$refundedOrderCleanup->bind_param('i', $refundedOrderId);
$refundedOrderCleanup->execute();
$refundedOrderCleanup->close();

// Legacy points orders must only announce manual review if the guarded state
// transition actually wins; terminal orders remain untouched.
$legacyReviewKey = 'ci-legacy-review-terminal-' . bin2hex(random_bytes(8));
$legacyReviewInsert = $db->prepare("INSERT INTO store_orders (user_id,service_id,offer_id,wallet_ledger_key,status) VALUES (910097,1,1,?,'completed')");
$legacyReviewInsert->bind_param('s', $legacyReviewKey);
$legacyReviewInsert->execute();
$legacyReviewId = (int) $legacyReviewInsert->insert_id;
$legacyReviewInsert->close();
$legacyReviewRejected = !store_mark_legacy_order_review($db, $legacyReviewId, 'must not overwrite completed');
$legacyReviewRow = $db->prepare("SELECT status FROM store_orders WHERE id=?");
$legacyReviewRow->bind_param('i', $legacyReviewId);
$legacyReviewRow->execute();
$legacyReviewStatus = $legacyReviewRow->get_result()->fetch_assoc();
$legacyReviewRow->close();
$legacyReviewPreserved = $legacyReviewStatus && $legacyReviewStatus['status'] === 'completed';
$legacyReviewCleanup = $db->prepare("DELETE FROM store_orders WHERE id=?");
$legacyReviewCleanup->bind_param('i', $legacyReviewId);
$legacyReviewCleanup->execute();
$legacyReviewCleanup->close();

// Completion delivery lease: recover a crashed worker's stale claim, but do
// not reclaim legacy proof_sent rows that predate the lease timestamp.
$deliveryLeaseKey = 'ci-delivery-lease-' . bin2hex(random_bytes(8));
$deliveryLeaseInsert = $db->prepare("INSERT INTO store_orders (user_id,service_id,offer_id,wallet_ledger_key,status,proof_sent,proof_sent_at) VALUES (910098,1,1,?,'completed',1,DATE_SUB(NOW(), INTERVAL 6 MINUTE))");
$deliveryLeaseInsert->bind_param('s', $deliveryLeaseKey);
$deliveryLeaseInsert->execute();
$deliveryLeaseId = (int) $deliveryLeaseInsert->insert_id;
$deliveryLeaseInsert->close();
$deliveryCandidates = store_completion_delivery_candidates($db, 10);
$staleDeliveryIsScanned = in_array($deliveryLeaseId, array_map(static fn($row) => (int) $row['id'], $deliveryCandidates), true);
$deliveryLeaseClaim = $db->prepare("UPDATE store_orders SET proof_sent=1, proof_sent_at=NOW(), proof_sent_token='lease-new' WHERE id=? AND status='completed' AND (proof_sent=0 OR (proof_sent=1 AND proof_sent_at IS NOT NULL AND proof_sent_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)))");
$deliveryLeaseClaim->bind_param('i', $deliveryLeaseId);
$deliveryLeaseClaim->execute();
$staleLeaseReclaimed = $deliveryLeaseClaim->affected_rows === 1;
$deliveryLeaseClaim->close();
$deliveryLeaseLegacy = $db->prepare("UPDATE store_orders SET proof_sent=1, proof_sent_at=NOW(), proof_sent_token='lease-third' WHERE id=? AND status='completed' AND (proof_sent=0 OR (proof_sent=1 AND proof_sent_at IS NOT NULL AND proof_sent_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)))");
$deliveryLeaseLegacy->bind_param('i', $deliveryLeaseId);
$deliveryLeaseLegacy->execute();
$freshLeaseProtected = $deliveryLeaseLegacy->affected_rows === 0;
$deliveryLeaseLegacy->close();
$staleLeaseRelease = $db->prepare("UPDATE store_orders SET proof_sent=0, proof_sent_at=NULL, proof_sent_token='' WHERE id=? AND status='completed' AND proof_sent=1 AND proof_sent_token='lease-old'");
$staleLeaseRelease->bind_param('i', $deliveryLeaseId);
$staleLeaseRelease->execute();
$staleReleaseBlocked = $staleLeaseRelease->affected_rows === 0;
$staleLeaseRelease->close();
$leaseTokenRow = $db->prepare("SELECT proof_sent,proof_sent_token FROM store_orders WHERE id=?");
$leaseTokenRow->bind_param('i', $deliveryLeaseId);
$leaseTokenRow->execute();
$leaseToken = $leaseTokenRow->get_result()->fetch_assoc();
$leaseTokenRow->close();
$newLeasePreserved = $leaseToken && (int) $leaseToken['proof_sent'] === 1 && $leaseToken['proof_sent_token'] === 'lease-new';
$deliveryLeaseCleanup = $db->prepare("DELETE FROM store_orders WHERE id=?");
$deliveryLeaseCleanup->bind_param('i', $deliveryLeaseId);
$deliveryLeaseCleanup->execute();
$deliveryLeaseCleanup->close();

$checkoutKeyProbe = 'ci-store-key-' . bin2hex(random_bytes(8));
$checkoutKeyInsert = $db->prepare("INSERT INTO store_orders (user_id,service_id,offer_id,wallet_ledger_key) VALUES (910099,1,1,?)");
$checkoutKeyInsert->bind_param('s', $checkoutKeyProbe);
$checkoutKeyInsert->execute();
$checkoutKeyFirstId = (int) $checkoutKeyInsert->insert_id;
$checkoutKeyDuplicateRejected = false;
try {
    $checkoutKeyInsert->execute();
} catch (mysqli_sql_exception $e) {
    $checkoutKeyDuplicateRejected = true;
}
$checkoutKeyInsert->close();
$checkoutKeyCleanup = $db->prepare("DELETE FROM store_orders WHERE id=?");
$checkoutKeyCleanup->bind_param('i', $checkoutKeyFirstId);
$checkoutKeyCleanup->execute();
$checkoutKeyCleanup->close();

tron_usdt_scan_bootstrap($db);
$scanStateInitial = $db->query("SELECT cursor_value,watermark_timestamp,window_max_timestamp FROM tron_usdt_scan_state WHERE state_key='events'")->fetch_assoc();
$scanStateBeforeCleanup = $scanStateInitial;
$scanStateCaptured = true;
$checkScanCursor = static function (?string $expected) use ($db): bool {
    $row = $db->query("SELECT cursor_value FROM tron_usdt_scan_state WHERE state_key='events'")->fetch_assoc();
    return $row && $row['cursor_value'] === $expected;
};
tron_usdt_scan_save_state($db, 'ci-fingerprint-001', 1800000000000, 1800000005000);
$scanCursorPersisted = $checkScanCursor('ci-fingerprint-001');
$scanWindow = $db->query("SELECT watermark_timestamp,window_max_timestamp FROM tron_usdt_scan_state WHERE state_key='events'")->fetch_assoc();
$scanWindowPersisted = (int) $scanWindow['watermark_timestamp'] === 1800000000000
    && (int) $scanWindow['window_max_timestamp'] === 1800000005000;
tron_usdt_scan_save_state($db, null, 1800000000000, null);
$scanCursorCleared = $checkScanCursor(null);
$scanInvalidCursorRejected = false;
try {
    tron_usdt_scan_save_state($db, str_repeat('x', 2049), 1800000000000, 1800000005000);
} catch (InvalidArgumentException $e) {
    $scanInvalidCursorRejected = true;
}

$passed = 0;
$check = static function (bool $condition, string $label) use (&$passed): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        throw new RuntimeException('Integration assertion failed: ' . $label);
    }
    $passed++;
};
$check(wallet_deposit_status_label('pending', 'ar') === 'قيد المراجعة',
    'customer deposit pending status is localized in Arabic');
$check(wallet_deposit_status_label('approved', 'ar') === 'تمت الموافقة',
    'customer deposit approved status is localized in Arabic');
$check(wallet_deposit_status_label('rejected', 'ar') === 'مرفوض',
    'customer deposit rejected status is localized in Arabic');
$check(wallet_deposit_status_label('pending', 'en') === 'Pending review',
    'customer deposit pending status is localized in English');
$check(wallet_deposit_status_label('approved', 'en') === 'Approved',
    'customer deposit approved status is localized in English');
$check(wallet_deposit_status_label('rejected', 'en') === 'Rejected',
    'customer deposit rejected status is localized in English');
$check(wallet_deposit_status_label('unexpected', 'en') === 'Unknown status'
    && wallet_deposit_status_label('unexpected', 'ar') === 'حالة غير معروفة',
    'unknown customer deposit statuses never leak raw internal values');
$check(wallet_ui_text('main_menu', 'ar') === '🔙 القائمة الرئيسية'
    && wallet_ui_text('main_menu', 'en') === '🔙 Main menu',
    'wallet main menu button is localized');
$check(str_contains(wallet_ui_text('choose_payment', 'ar'), 'اختر طريقة')
    && str_contains(wallet_ui_text('choose_payment', 'en'), 'Choose a method'),
    'wallet payment selection prompt is localized');
$check(str_contains(wallet_ui_text('ccp_title', 'ar'), 'الشحن بـ CCP / BaridiMob')
    && str_contains(wallet_ui_text('ccp_title', 'en'), 'Top up via CCP / BaridiMob'),
    'CCP and BaridiMob support instructions are localized');
$check(wallet_ui_text('cancel', 'en') === '❌ Cancel'
    && wallet_ui_text('back', 'en') === '⬅️ Back',
    'wallet payment keyboard navigation is localized');

$adminDepositMessages = [
    'admin_approved_notified', 'admin_approved_notify_failed', 'admin_approved_duplicate',
    'admin_rejected_notified', 'admin_rejected_notify_failed', 'admin_callback_approved',
    'admin_callback_rejected', 'admin_final_approved', 'admin_final_rejected',
    'admin_action_failed', 'admin_new_deposit_title', 'admin_user', 'admin_method',
    'admin_requested_amount', 'admin_local_amount', 'admin_fx_rate', 'admin_estimated_balance',
    'admin_fx_unavailable', 'admin_transferred_amount', 'admin_reference', 'admin_ccp_reference',
    'admin_acknowledged', 'admin_ack_missing', 'admin_approve_button', 'admin_reject_button',
    'admin_proof_caption', 'admin_settings_title', 'admin_settings_description', 'admin_enabled',
    'admin_disabled', 'admin_refresh_pending', 'admin_wallet_home', 'admin_binance_review_title',
    'admin_binance_review_description', 'admin_provider_order', 'admin_original_amount',
    'admin_transaction_id', 'admin_deposit_id', 'admin_deposit_status', 'admin_unlinked',
    'admin_tron_review_title', 'admin_tron_review_description', 'admin_tron_pending',
    'admin_tron_quarantined', 'admin_match_matched', 'admin_match_unmatched',
    'admin_match_amount_mismatch', 'admin_match_ambiguous', 'admin_match_deposit_closed',
    'admin_match_receipt_mismatch', 'admin_txid', 'admin_contract', 'admin_event_index', 'admin_sender',
    'admin_recipient', 'admin_amount', 'admin_match_status', 'admin_linked_deposit',
    'admin_date', 'admin_no_pending', 'admin_pending_title', 'admin_amount_transferred',
    'admin_payment_method', 'admin_receipt_caption', 'admin_access_only', 'admin_action_only',
    'admin_deposit_not_found', 'admin_already_approved', 'admin_already_rejected',
    'admin_not_pending', 'admin_method_account_missing', 'admin_binance_config_missing',
    'admin_method_update_failed',
];
foreach ($adminDepositMessages as $messageKey) {
    $check(wallet_ui_text($messageKey, 'ar') !== $messageKey
        && wallet_ui_text($messageKey, 'en') !== $messageKey,
        'admin deposit review message ' . $messageKey . ' is localized in both languages');
}
$check(str_contains(wallet_ui_text('admin_approved_notified', 'en'), '#{id}')
    && str_contains(wallet_ui_text('admin_approved_notified', 'ar'), '#{id}')
    && str_contains(wallet_ui_text('admin_rejected_notify_failed', 'en'), 'Telegram'),
    'admin deposit notifications preserve request placeholders and delivery status');
$check(str_contains(wallet_ui_text('admin_new_deposit_title', 'en'), '#{id}')
    && str_contains(wallet_ui_text('admin_pending_title', 'en'), '{user}')
    && str_contains(wallet_ui_text('admin_approve_button', 'en'), 'Approve')
    && str_contains(wallet_ui_text('admin_approve_button', 'ar'), 'اعتماد'),
    'wallet admin deposit queue translations preserve identifiers and localized actions');
$check(str_contains(wallet_ui_text('admin_binance_review_description', 'en'), 'No automatic debit or credit')
    && str_contains(wallet_ui_text('admin_tron_review_description', 'en'), 'cannot approve or credit'),
    'localized provider review notices preserve manual-only wallet credit safeguards');
$check(wallet_ui_text('admin_contract', 'ar') === 'عقد USDT:'
    && wallet_ui_text('admin_contract', 'en') === 'USDT contract:',
    'TRC-20 admin review displays the verified contract label in Arabic and English');

$walletPromptKeys = [
    'payment_details', 'payment_amount_dzd', 'payment_amount_usd', 'payment_amount_local',
    'custom_dzd_prompt', 'amount_invalid_usd', 'amount_invalid_local', 'amount_local_min',
    'amount_invalid_dzd', 'actual_amount_prompt', 'actual_amount_exceeds',
    'reference_prompt', 'txid_prompt', 'baridi_reference_prompt', 'ccp_proof_prompt',
    'baridi_reference_invalid', 'ccp_no_reference', 'reference_invalid', 'txid_invalid',
    'proof_prompt', 'proof_as_photo', 'proof_image_error', 'review_title',
    'review_transferred', 'review_expected', 'review_reference', 'review_ccp_not_required',
    'acknowledge', 'deposit_registered', 'deposit_requested', 'deposit_admin_review',
    'deposit_created_failed', 'deposit_session_expired', 'deposit_cancelled',
    'deposit_customer_approved', 'deposit_customer_rejected',
    'binance_open_button', 'binance_status_button', 'binance_ready', 'binance_pending',
    'binance_closed', 'binance_review', 'binance_link_mismatch', 'binance_deposit_pending',
    'binance_deposit_duplicate', 'binance_check_failed', 'binance_conflict',
    'binance_not_found', 'binance_create_failed', 'binance_disabled', 'binance_keep_order',
    'binance_existing', 'binance_cancel_blocked', 'cib_invoice_created', 'cib_pay_button',
    'cib_cancel', 'cib_invoice_failed', 'cib_invoice_link_error', 'cib_pending', 'cib_deposit_pending',
    'cib_proof_review', 'generic_review', 'profile_phone_step', 'profile_email_step',
    'profile_name_step', 'profile_phone_invalid', 'profile_phone_wrong_user',
    'profile_phone_share', 'profile_email_invalid', 'profile_name_invalid',
    'profile_save_failed', 'profile_saved', 'profile_cancelled', 'profile_back',
    'cib_exchange_unavailable', 'cib_customer_unavailable', 'cib_intent_failed',
];
foreach ($walletPromptKeys as $promptKey) {
    $check(wallet_ui_text($promptKey, 'ar') !== $promptKey
        && wallet_ui_text($promptKey, 'en') !== $promptKey,
        'wallet prompt ' . $promptKey . ' is localized in Arabic and English');
}
// CIB/SATIM paid callbacks create one pending deposit and never credit directly.
$chargilyMethodUpdate = $db->prepare("UPDATE wallet_payment_methods SET enabled=1,account_info='CI-only destination' WHERE method_key='chargily_cib'");
if (!$chargilyMethodUpdate || !$chargilyMethodUpdate->execute()) throw new RuntimeException('Could not enable CIB fixture for integration tests.');
$chargilyMethodUpdate->close();
$cibOrder = 'KILWA-910041-' . substr(bin2hex(random_bytes(8)), 0, 12);
$cibCheckout = 'CI-CHARGILY-' . strtoupper(bin2hex(random_bytes(5)));
wallet_chargily_checkout_intent_create($db, 910041, $cibOrder, 500, 200, 'cib');
$cibVerified = ['ok'=>true,'checkout_id'=>$cibCheckout,'status'=>'paid','amount'=>500,'currency'=>'DZD','payment_method'=>'cib',
    'paid_at'=>date('c'),'raw'=>['metadata'=>['order_id'=>$cibOrder]]];
$cibRecorded = wallet_chargily_record_verified_payment($db, $cibCheckout, $cibVerified);
$cibDepositId = (int)($cibRecorded['deposit_id'] ?? 0);
$cibDeposit = $cibDepositId > 0 ? wallet_get_deposit($db, $cibDepositId) : null;
$cibCheckoutRow = $db->prepare("SELECT checkout_id,status,deposit_id FROM wallet_chargily_checkouts WHERE order_id=?");
$cibCheckoutRow->bind_param('s',$cibOrder);$cibCheckoutRow->execute();
$cibCheckoutData=$cibCheckoutRow->get_result()->fetch_assoc();$cibCheckoutRow->close();
$check(!empty($cibRecorded['ok']) && empty($cibRecorded['credited'])
    && $cibDeposit && $cibDeposit['status']==='pending'
    && $cibCheckoutData && $cibCheckoutData['status']==='payment_received'
    && hash_equals($cibCheckout,(string)$cibCheckoutData['checkout_id'])
    && (int)$cibCheckoutData['deposit_id']===$cibDepositId
    && wallet_balance($db,910041)===0,
    'verified CIB webhook creates one pending admin-review deposit without wallet credit');
wallet_chargily_checkout_attach($db,$cibOrder,$cibCheckout);
$cibWrongMethod=$cibVerified;$cibWrongMethod['payment_method']='edahabia';
$cibWrongMethodResult=wallet_chargily_record_verified_payment($db,$cibCheckout,$cibWrongMethod);
$check(empty($cibWrongMethodResult['ok']),
    'CIB webhook rejects a verified checkout paid through a different payment method');
$cibDuplicate=wallet_chargily_record_verified_payment($db,$cibCheckout,$cibVerified);
$check(!empty($cibDuplicate['duplicate']) && (int)$cibDuplicate['deposit_id']===$cibDepositId
    && wallet_balance($db,910041)===0,
    'early CIB webhook attach race and duplicate delivery remain idempotent');
$cibApproved=wallet_approve_deposit($db,$cibDepositId,900041);
$cibApprovedAgain=wallet_approve_deposit($db,$cibDepositId,900042);
$cibLedger=$db->prepare("SELECT COUNT(*) AS n FROM wallet_ledger WHERE idempotency_key=?");
$cibLedgerKey='deposit:'.$cibDepositId;$cibLedger->bind_param('s',$cibLedgerKey);$cibLedger->execute();
$cibLedgerCount=(int)($cibLedger->get_result()->fetch_assoc()['n']??0);$cibLedger->close();
$check(empty($cibApproved['duplicate']) && !empty($cibApprovedAgain['duplicate'])
    && wallet_balance($db,910041)===200 && $cibLedgerCount===1,
    'CIB wallet credit occurs exactly once and only after explicit admin approval');

$cibRejectOrder='KILWA-910042-'.substr(bin2hex(random_bytes(8)),0,12);
$cibRejectCheckout='CI-CHARGILY-'.strtoupper(bin2hex(random_bytes(5)));
wallet_chargily_checkout_intent_create($db,910042,$cibRejectOrder,750,300,'edahabia');
$cibRejectVerified=$cibVerified;$cibRejectVerified['checkout_id']=$cibRejectCheckout;
$cibRejectVerified['amount']=750;$cibRejectVerified['payment_method']='edahabia';
$cibRejectVerified['raw']['metadata']['order_id']=$cibRejectOrder;
$cibRejectResult=wallet_chargily_record_verified_payment($db,$cibRejectCheckout,$cibRejectVerified);
$cibRejectDepositId=(int)($cibRejectResult['deposit_id']??0);
wallet_reject_deposit($db,$cibRejectDepositId,900041);
$cibRejectedState=$db->prepare("SELECT status FROM wallet_chargily_checkouts WHERE order_id=?");
$cibRejectedState->bind_param('s',$cibRejectOrder);$cibRejectedState->execute();
$cibRejectedStatus=(string)($cibRejectedState->get_result()->fetch_assoc()['status']??'');$cibRejectedState->close();
$check($cibRejectedStatus==='rejected' && wallet_balance($db,910042)===0,
    'rejected CIB deposit stays uncredited and closes the provider checkout');

$binancePrompt = str_replace('{trade}', 'CI-ORDER-123', wallet_ui_text('binance_ready', 'en'));
$depositPrompt = str_replace('{id}', '42', wallet_ui_text('deposit_registered', 'en'));
$check(str_contains($binancePrompt, 'CI-ORDER-123') && str_contains($binancePrompt, "\n")
    && !str_contains($binancePrompt, chr(92) . 'n'),
    'localized Binance checkout prompt interpolates order number and renders real line breaks');
$check(str_contains($depositPrompt, '#42')
    && str_contains(wallet_ui_text('payment_details', 'en'), 'Payment method')
    && str_contains(wallet_ui_text('payment_details', 'ar'), 'وسيلة الدفع'),
    'localized deposit confirmation and method labels render correctly');

$hadRshq = array_key_exists('rshq', $GLOBALS);
$previousRshq = $GLOBALS['rshq'] ?? null;
$GLOBALS['rshq'] = ['user_languages' => [910111 => 'en', 910112 => 'ar']];
$check(wallet_ui_language_for_user(910111) === 'en'
    && wallet_ui_language_for_user(910112) === 'ar'
    && wallet_ui_language_for_user(910113) === 'ar',
    'wallet notifications use the saved customer language and safely default to Arabic');
if ($hadRshq) $GLOBALS['rshq'] = $previousRshq;
else unset($GLOBALS['rshq']);

$approvedEnglishNotice = str_replace(
    ['{id}', '{amount}', '{balance}'],
    ['42', '$5.00', '$7.50'],
    wallet_ui_text('deposit_customer_approved', 'en')
);
$rejectedEnglishNotice = str_replace('{id}', '43', wallet_ui_text('deposit_customer_rejected', 'en'));
$approvedArabicNotice = str_replace(
    ['{id}', '{amount}', '{balance}'],
    ['42', '$5.00', '$7.50'],
    wallet_ui_text('deposit_customer_approved', 'ar')
);
$check(str_contains($approvedEnglishNotice, 'request #42 was approved')
    && str_contains($approvedEnglishNotice, '$5.00')
    && str_contains($approvedEnglishNotice, '$7.50')
    && str_contains($rejectedEnglishNotice, 'request #43 was rejected'),
    'wallet approval and rejection customer notices are fully localized in English');
$check(str_contains($approvedArabicNotice, 'تمت الموافقة')
    && str_contains($approvedArabicNotice, '#42')
    && str_contains($approvedArabicNotice, '$7.50'),
    'wallet approval customer notice preserves Arabic text and interpolated amounts');
// Local DZD deposits: CCP requires no transfer reference; BaridiMob keeps leading zeros.
// Neither request credits funds until an admin approves it, and the approval stores the FX snapshot.
putenv('LOCAL_DZD_PER_USD=250');
$ccpLocalId = wallet_create_deposit(
    $db, 910061, 200, 'ccp', '', 'ci-ccp-receipt',
    'wallet-deposit:910061:' . bin2hex(random_bytes(16)), 200, true, true, 500
);
$check(wallet_balance($db, 910061) === 0, 'CCP DZD deposit remains uncredited before admin approval');
$ccpLocalApproval = wallet_approve_deposit($db, $ccpLocalId, 900001);
$ccpLocalAgain = wallet_approve_deposit($db, $ccpLocalId, 900001);
$ccpLocalRow = wallet_get_deposit($db, $ccpLocalId);
$check(wallet_balance($db, 910061) === 200
    && (int) $ccpLocalRow['actual_amount_dzd'] === 500
    && (int) $ccpLocalRow['exchange_rate_dzd_per_usd'] === 250
    && (int) $ccpLocalRow['credited_amount_cents'] === 200,
    'CCP approval stores 500 DZD, locks 250 DZD/USD, and credits exactly USD 2.00');
$check(wallet_total_approved_deposits_cents($db, 910061) === 200,
    'account total payments equals approved deposits, not remaining wallet balance');
$check(($ccpLocalAgain['duplicate'] ?? false) === true,
    'repeated CCP approval does not credit the wallet twice');

// An approved deposit is terminal and cannot be rejected after wallet credit.
$rejectApprovedBlocked = false;
try {
    wallet_reject_deposit($db, $ccpLocalId, 900002);
} catch (DomainException $e) {
    $rejectApprovedBlocked = true;
}
$approvedDepositAfterReject = wallet_get_deposit($db, $ccpLocalId);
$check($rejectApprovedBlocked && $approvedDepositAfterReject
    && $approvedDepositAfterReject['status'] === 'approved'
    && wallet_balance($db, 910061) === 200,
    'approved deposit cannot be rejected or have its credited balance reversed');

$baridiLocalId = wallet_create_deposit(
    $db, 910062, 200, 'baridimob', '0000123456', 'ci-baridi-receipt',
    'wallet-deposit:910062:' . bin2hex(random_bytes(16)), 200, true, true, 500
);
$baridiLocalRow = wallet_get_deposit($db, $baridiLocalId);
$check($baridiLocalRow && $baridiLocalRow['payment_reference'] === '0000123456',
    'BaridiMob numeric reference preserves leading zeros');
$baridiDuplicateRejected = false;
try {
    wallet_create_deposit(
        $db, 910063, 200, 'baridimob', '0000123456', 'ci-baridi-duplicate',
        'wallet-deposit:910063:' . bin2hex(random_bytes(16)), 200, true, true, 500
    );
} catch (DomainException $e) {
    $baridiDuplicateRejected = true;
}
$check($baridiDuplicateRejected, 'BaridiMob reference cannot be reused by another deposit');
// Change the configured rate after submission: approval must snapshot the rate in force then.
putenv('LOCAL_DZD_PER_USD=200');
$baridiApproval = wallet_approve_deposit($db, $baridiLocalId, 900001);
$baridiApprovedRow = wallet_get_deposit($db, $baridiLocalId);
$check(wallet_balance($db, 910062) === 250
    && (int) $baridiApprovedRow['exchange_rate_dzd_per_usd'] === 200
    && (int) $baridiApprovedRow['credited_amount_cents'] === 250,
    'BaridiMob approval locks the approval-time rate and credits the corresponding USD amount');
$check(wallet_total_approved_deposits_cents($db, 910062) === 250,
    'BaridiMob approved amount is reflected in total payments');
putenv('LOCAL_DZD_PER_USD=100');
$lowRateLocalId = wallet_create_deposit(
    $db, 910064, 100, 'ccp', '', 'ci-ccp-low-rate-receipt',
    'wallet-deposit:910064:' . bin2hex(random_bytes(16)), 100, true, true, 100
);
$lowRateApproved = wallet_approve_deposit($db, $lowRateLocalId, 900001);
$lowRateRow = wallet_get_deposit($db, $lowRateLocalId);
$check(wallet_balance($db, 910064) === 100
    && (int) $lowRateRow['exchange_rate_dzd_per_usd'] === 100
    && (int) $lowRateRow['credited_amount_cents'] === 100,
    'approval minimum follows the configured FX rate rather than a hard-coded DZD threshold');
putenv('LOCAL_DZD_PER_USD=250');

// Exercise two independent PHP processes approving the same pending deposit.
// Both workers wait at a pipe barrier, then race through the real approval function.
$parallelDepositId = wallet_create_deposit(
    $db, 910080, 200, 'ccp', '', 'ci-parallel-approval',
    'wallet-deposit:910080:' . bin2hex(random_bytes(16)), 200, true, true, 500
);
$parallelProcesses = [];
$parallelLaunchFailed = false;
for ($worker = 0; $worker < 2; $worker++) {
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/wallet_approval_concurrency_worker.php', (string) $parallelDepositId, '900001'],
        $descriptors,
        $pipes,
        dirname(__DIR__),
        null,
        ['bypass_shell' => true]
    );
    if (!is_resource($process)) {
        $parallelLaunchFailed = true;
        break;
    }
    $parallelProcesses[] = ['process' => $process, 'pipes' => $pipes];
}
$parallelResults = [];
if (!$parallelLaunchFailed && count($parallelProcesses) === 2) {
    foreach ($parallelProcesses as $worker) {
        fwrite($worker['pipes'][0], "GO\n");
        fclose($worker['pipes'][0]);
    }
    foreach ($parallelProcesses as $worker) {
        $stdout = stream_get_contents($worker['pipes'][1]);
        $stderr = stream_get_contents($worker['pipes'][2]);
        fclose($worker['pipes'][1]);
        fclose($worker['pipes'][2]);
        $exitCode = proc_close($worker['process']);
        $decoded = json_decode((string) $stdout, true);
        $parallelResults[] = [
            'exit_code' => $exitCode,
            'result' => is_array($decoded) ? $decoded : null,
            'stderr' => trim((string) $stderr),
        ];
    }
} else {
    foreach ($parallelProcesses as $worker) {
        fclose($worker['pipes'][0]);
        fclose($worker['pipes'][1]);
        fclose($worker['pipes'][2]);
        proc_terminate($worker['process']);
        proc_close($worker['process']);
    }
}
$parallelApprovedRow = wallet_get_deposit($db, $parallelDepositId);
$parallelLedgerStmt = $db->prepare("SELECT COUNT(*) AS n FROM wallet_ledger WHERE idempotency_key=?");
$parallelLedgerKey = 'deposit:' . $parallelDepositId;
$parallelLedgerStmt->bind_param('s', $parallelLedgerKey);
$parallelLedgerStmt->execute();
$parallelLedgerCount = (int) $parallelLedgerStmt->get_result()->fetch_assoc()['n'];
$parallelLedgerStmt->close();
$parallelSuccessful = count($parallelResults) === 2
    && count(array_filter($parallelResults, static fn(array $item): bool =>
        $item['exit_code'] === 0 && is_array($item['result']) && ($item['result']['ok'] ?? false)
    )) === 2;
$parallelDuplicateCount = count(array_filter($parallelResults, static fn(array $item): bool =>
    is_array($item['result']) && ($item['result']['duplicate'] ?? false)
));
$check(!$parallelLaunchFailed && $parallelSuccessful && $parallelDuplicateCount === 1
    && $parallelApprovedRow && $parallelApprovedRow['status'] === 'approved'
    && wallet_balance($db, 910080) === 200 && $parallelLedgerCount === 1,
    'two independent concurrent admin approvals serialize to one wallet credit and one ledger row');

// Race an admin approval against an admin rejection on a separate pending deposit.
// Exactly one terminal transition may win; a losing action must be blocked.
$raceDepositId = wallet_create_deposit(
    $db, 910081, 300, 'ccp', '', 'ci-approval-rejection-race',
    'wallet-deposit:910081:' . bin2hex(random_bytes(16)), 300, true, true, 750
);
$raceProcesses = [];
$raceLaunchFailed = false;
foreach (['approve', 'reject'] as $action) {
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/wallet_approval_concurrency_worker.php', (string) $raceDepositId, '900001', $action],
        $descriptors,
        $pipes,
        dirname(__DIR__),
        null,
        ['bypass_shell' => true]
    );
    if (!is_resource($process)) {
        $raceLaunchFailed = true;
        break;
    }
    $raceProcesses[] = ['process' => $process, 'pipes' => $pipes];
}
$raceResults = [];
if (!$raceLaunchFailed && count($raceProcesses) === 2) {
    foreach ($raceProcesses as $worker) {
        fwrite($worker['pipes'][0], "GO\n");
        fclose($worker['pipes'][0]);
    }
    foreach ($raceProcesses as $worker) {
        $stdout = stream_get_contents($worker['pipes'][1]);
        $stderr = stream_get_contents($worker['pipes'][2]);
        fclose($worker['pipes'][1]);
        fclose($worker['pipes'][2]);
        $exitCode = proc_close($worker['process']);
        $decoded = json_decode((string) $stdout, true);
        $raceResults[] = [
            'exit_code' => $exitCode,
            'result' => is_array($decoded) ? $decoded : null,
            'stderr' => trim((string) $stderr),
        ];
    }
} else {
    foreach ($raceProcesses as $worker) {
        fclose($worker['pipes'][0]);
        fclose($worker['pipes'][1]);
        fclose($worker['pipes'][2]);
        proc_terminate($worker['process']);
        proc_close($worker['process']);
    }
}
$raceRow = wallet_get_deposit($db, $raceDepositId);
$raceLedgerStmt = $db->prepare("SELECT COUNT(*) AS n FROM wallet_ledger WHERE idempotency_key=?");
$raceLedgerKey = 'deposit:' . $raceDepositId;
$raceLedgerStmt->bind_param('s', $raceLedgerKey);
$raceLedgerStmt->execute();
$raceLedgerCount = (int) $raceLedgerStmt->get_result()->fetch_assoc()['n'];
$raceLedgerStmt->close();
$raceOutcomes = array_map(
    static fn(array $item): string => (string) ($item['result']['outcome'] ?? ''),
    $raceResults
);
$raceApproved = $raceRow && $raceRow['status'] === 'approved';
$raceRejected = $raceRow && $raceRow['status'] === 'rejected';
$raceConsistent = ($raceApproved && wallet_balance($db, 910081) === 300 && $raceLedgerCount === 1)
    || ($raceRejected && wallet_balance($db, 910081) === 0 && $raceLedgerCount === 0);
$check(!$raceLaunchFailed && count($raceResults) === 2
    && count(array_filter($raceResults, static fn(array $item): bool => $item['exit_code'] === 0 && !empty($item['result']['ok']))) === 2
    && count(array_filter($raceOutcomes, static fn(string $outcome): bool => in_array($outcome, ['approved', 'rejected'], true))) === 1
    && count(array_filter($raceOutcomes, static fn(string $outcome): bool => $outcome === 'blocked')) === 1
    && ($raceApproved || $raceRejected) && $raceConsistent,
    'concurrent wallet approval and rejection produce one terminal state with matching ledger credit');

// Clean isolated local deposit rows and ledger/account records.
foreach ([$ccpLocalId, $baridiLocalId, $lowRateLocalId] as $localDepositId) {
    $localIdString = (string) $localDepositId;
    $localLedger = $db->prepare("DELETE FROM wallet_ledger WHERE source_type='deposit' AND source_ref=?");
    $localLedger->bind_param('s', $localIdString);
    $localLedger->execute();
    $localLedger->close();
    $localDelete = $db->prepare('DELETE FROM wallet_deposits WHERE id=?');
    $localDelete->bind_param('s', $localIdString);
    $localDelete->execute();
    $localDelete->close();
}
$baridiHash = wallet_reference_hash('0000123456');
$baridiGuardDelete = $db->prepare("DELETE FROM wallet_deposit_reference_guard WHERE method_key='baridimob' AND reference_hash=?");
$baridiGuardDelete->bind_param('s', $baridiHash);
$baridiGuardDelete->execute();
$baridiGuardDelete->close();
foreach ([910061, 910062, 910064] as $localUserId) {
    $localUserString = (string) $localUserId;
    $localAccountDelete = $db->prepare('DELETE FROM wallet_accounts WHERE user_id=?');
    $localAccountDelete->bind_param('s', $localUserString);
    $localAccountDelete->execute();
    $localAccountDelete->close();
}


// The additive wallet-column helper is safe to call repeatedly and verifies identifiers.
$schemaProbe = 'ci_wallet_schema_' . bin2hex(random_bytes(5));
if (!$db->query("CREATE TABLE `{$schemaProbe}` (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB")) {
    throw new RuntimeException('Could not create wallet schema probe table.');
}
wallet_ensure_column($db, $schemaProbe, 'added_flag', 'added_flag TINYINT(1) NOT NULL DEFAULT 0');
wallet_ensure_column($db, $schemaProbe, 'added_flag', 'added_flag TINYINT(1) NOT NULL DEFAULT 0');
$schemaProbeCheck = $db->prepare("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME='added_flag'");
$schemaProbeCheck->bind_param('s', $schemaProbe);
$schemaProbeCheck->execute();
$schemaProbeExists = (bool) $schemaProbeCheck->get_result()->fetch_assoc();
$schemaProbeCheck->close();
$db->query("DROP TABLE `{$schemaProbe}`");
if (!$schemaProbeExists) throw new RuntimeException('wallet_ensure_column did not add the expected column.');
$invalidSchemaIdentifierRejected = false;
try {
    wallet_ensure_column($db, 'wallet_deposits; DROP TABLE wallet_accounts', 'bad', 'bad INT');
} catch (InvalidArgumentException $e) {
    $invalidSchemaIdentifierRejected = true;
}
if (!$invalidSchemaIdentifierRejected) throw new RuntimeException('wallet_ensure_column accepted an unsafe identifier.');


$catalogSuffix = bin2hex(random_bytes(5));
$categoryName = 'ci-usd-catalog-' . $catalogSuffix;
$categoryInsert = $db->prepare("INSERT INTO store_categories (name,emoji,sort) VALUES (?,'',999)");
$categoryInsert->bind_param('s', $categoryName);
$categoryInsert->execute();
$catalogCategoryId = (int) $categoryInsert->insert_id;
$categoryInsert->close();
$serviceName = 'ci-usd-service-' . $catalogSuffix;
$serviceInsert = $db->prepare("INSERT INTO store_services (category_id,name,provider,active) VALUES (?,?,'s7sh',1)");
$serviceInsert->bind_param('is', $catalogCategoryId, $serviceName);
$serviceInsert->execute();
$catalogServiceId = (int) $serviceInsert->insert_id;
$serviceInsert->close();
$offerInsert = $db->prepare("INSERT INTO store_offers (service_id,name,qty,price_points,price_usd_cents,active) VALUES (?,?,1,?,?,?)");
$validOfferName = 'ci-valid-usd-' . $catalogSuffix;
$legacyOfferName = 'ci-legacy-points-' . $catalogSuffix;
$inactiveOfferName = 'ci-inactive-usd-' . $catalogSuffix;
$legacyPoints = 999;
$validUsd = 250;
$active = 1;
$offerInsert->bind_param('isiii', $catalogServiceId, $validOfferName, $legacyPoints, $validUsd, $active);
$offerInsert->execute();
$legacyUsd = 0;
$legacyOfferInsert = $db->prepare("INSERT INTO store_offers (service_id,name,qty,price_points,price_usd_cents,active) VALUES (?,?,1,999,?,1)");
$legacyOfferInsert->bind_param('isi', $catalogServiceId, $legacyOfferName, $legacyUsd);
$legacyOfferInsert->execute();
$inactiveUsd = 500;
$inactive = 0;
$offerInsert->bind_param('isiii', $catalogServiceId, $inactiveOfferName, $legacyPoints, $inactiveUsd, $inactive);
$offerInsert->execute();
$offerInsert->close();
$legacyOfferInsert->close();
$customerOffers = store_offers($db, $catalogServiceId);
$check(count($customerOffers) === 1
    && (int) $customerOffers[0]['price_usd_cents'] === 250
    && (string) $customerOffers[0]['name'] === $validOfferName,
    'customer catalog shows active USD-priced offers only, never legacy points-only or disabled offers');
$adminOffers = store_offers($db, $catalogServiceId, false);
$check(count($adminOffers) === 3, 'admin catalog can still inspect legacy and disabled offers');
$db->query("DELETE FROM store_offers WHERE service_id=" . $catalogServiceId);
$db->query("DELETE FROM store_services WHERE id=" . $catalogServiceId);
$db->query("DELETE FROM store_categories WHERE id=" . $catalogCategoryId);


$check($stalePollRejected, 'stale provider poll cannot overwrite a final provider state or trigger refund');
$check($staleCreateRejected, 'stale provider create response cannot overwrite a final provider state');
$check($staleErrorRejected, 'stale provider create error cannot overwrite or refund a final order');
$check((bool) $finalStatePreserved, 'final provider state remains intact after stale provider responses');
$check($manualCompleteRejected && $refundedOrderPreserved, 'manual completion cannot overwrite a refunded order');
$check($legacyReviewRejected && $legacyReviewPreserved, 'legacy review transition cannot overwrite a completed order');
$check($staleDeliveryIsScanned, 'stale completed delivery lease is selected for retry');
$check($staleLeaseReclaimed, 'stale completion delivery lease can be reclaimed');
$check($freshLeaseProtected, 'fresh completion delivery lease cannot be claimed twice');
$check($staleReleaseBlocked && $newLeasePreserved, 'expired worker cannot release a newer delivery lease');

$check($checkoutKeyDuplicateRejected, 'store checkout idempotency key is unique at the database boundary');
$check(store_provider_result_requires_refund('rejected', true),
    'final provider rejection is eligible for the verified refund path');
$check(store_provider_result_requires_refund('cancelled', true),
    'final provider cancellation is eligible for the verified refund path');
$check(!store_provider_result_requires_refund('rejected', false)
    && !store_provider_result_requires_refund('processing', true)
    && !store_provider_result_requires_refund('unknown', true),
    'non-final and ambiguous provider states never trigger automatic refunds');

require_once __DIR__ . '/../backup_restore.php';
$restoreProbe = 'restore_probe_data';
$db->query("DROP TABLE IF EXISTS `$restoreProbe`");
$db->query("CREATE TABLE `$restoreProbe` (`key` VARCHAR(255) PRIMARY KEY, `value` LONGTEXT)");
$db->query("INSERT INTO `$restoreProbe` (`key`, `value`) VALUES ('keep', 'original')");
$restoreFailureRejected = false;
try {
    backup_restore_tables($db, [
        $restoreProbe => [
            ['key' => 'duplicate', 'value' => 'first'],
            ['key' => 'duplicate', 'value' => 'second'],
        ],
    ], [$restoreProbe]);
} catch (Throwable $e) {
    $restoreFailureRejected = true;
}
$restoreOriginal = $db->query("SELECT `value` FROM `$restoreProbe` WHERE `key`='keep'")->fetch_assoc();
$restoreStages = $db->query("SELECT COUNT(*) AS n FROM information_schema.tables
    WHERE table_schema=DATABASE() AND table_name LIKE 'restore_probe_data_stage_%'")->fetch_assoc();
$check($restoreFailureRejected && $restoreOriginal && $restoreOriginal['value'] === 'original'
    && (int) ($restoreStages['n'] ?? -1) === 0,
    'failed restore staging leaves original table intact and removes partial staging tables');
backup_restore_tables($db, [
    $restoreProbe => [
        ['key' => 'restored-a', 'value' => 'alpha'],
        ['key' => 'restored-b', 'value' => 'beta'],
    ],
], [$restoreProbe]);
$restoreRows = $db->query("SELECT `key`, `value` FROM `$restoreProbe` ORDER BY `key`")->fetch_all(MYSQLI_ASSOC);
$check($restoreRows === [
    ['key' => 'restored-a', 'value' => 'alpha'],
    ['key' => 'restored-b', 'value' => 'beta'],
], 'successful restore atomically replaces table contents with staged backup rows');
$db->query("DROP TABLE IF EXISTS `$restoreProbe`");

$restoreMissingProbe = 'restore_probe_missing_data';
$db->query("DROP TABLE IF EXISTS `$restoreMissingProbe`");
$missingTableRejected = false;
try {
    backup_restore_tables($db, [
        $restoreProbe => [['key' => 'partial', 'value' => 'must-not-restore']],
    ], [$restoreProbe, $restoreMissingProbe]);
} catch (InvalidArgumentException $e) {
    $missingTableRejected = true;
}
$missingTableUntouched = (int) $db->query("SELECT COUNT(*) AS n FROM information_schema.tables
    WHERE table_schema=DATABASE() AND table_name LIKE 'restore_probe_data_stage_%'")->fetch_assoc()['n'] === 0;
$check($missingTableRejected && $missingTableUntouched,
    'restore rejects incomplete allowlists before staging any table');

$restoreNewTable = 'restore_probe_new_data';
$db->query("DROP TABLE IF EXISTS `$restoreNewTable`");
backup_restore_tables($db, [
    $restoreNewTable => [
        ['key' => 'created-a', 'value' => 'new-table'],
    ],
], [$restoreNewTable]);
$newTableRow = $db->query("SELECT `value` FROM `$restoreNewTable` WHERE `key`='created-a'")->fetch_assoc();
$check($newTableRow && $newTableRow['value'] === 'new-table',
    'successful restore creates an allowlisted table that did not previously exist');
$db->query("DROP TABLE IF EXISTS `$restoreNewTable`");


if (!defined('S7SH_LIVE') || (string) S7SH_LIVE !== '1') {
    store_save_setting($db, 'live_orders', '1');
    $check(!store_live_orders_enabled($db),
        'stale database live_orders=1 cannot enable provider purchases without environment opt-in');
    store_save_setting($db, 'live_orders', '0');
    $check(!store_live_orders_enabled($db),
        'provider purchases remain disabled after database live-order flag is reset');
}



$check($scanStateInitial && $scanStateInitial['cursor_value'] === null
    && (int) $scanStateInitial['watermark_timestamp'] > 0
    && $scanStateInitial['window_max_timestamp'] === null,
    'TRC-20 scanner starts with a bounded recent-history window and no active cursor');
$db->query("UPDATE tron_usdt_scan_state SET cursor_value='legacy-fingerprint',watermark_timestamp=0,window_max_timestamp=NULL WHERE state_key='events'");
tron_usdt_scan_bootstrap($db);
$scanRecovered = $db->query("SELECT cursor_value,watermark_timestamp,window_max_timestamp FROM tron_usdt_scan_state WHERE state_key='events'")->fetch_assoc();
$check($scanRecovered && $scanRecovered['cursor_value'] === null
    && (int) $scanRecovered['watermark_timestamp'] > 0
    && $scanRecovered['window_max_timestamp'] === null,
    'TRC-20 scanner resets legacy fingerprints that lack a fixed time window');
$db->query("UPDATE tron_usdt_scan_state SET cursor_value=NULL,watermark_timestamp=0,window_max_timestamp=NULL WHERE state_key='events'");
tron_usdt_scan_bootstrap($db);
$scanEmptyLegacy = $db->query("SELECT watermark_timestamp FROM tron_usdt_scan_state WHERE state_key='events'")->fetch_assoc();
$check($scanEmptyLegacy && (int) $scanEmptyLegacy['watermark_timestamp'] > 0,
    'TRC-20 scanner bounds legacy empty state instead of accidentally starting from genesis');
$check($scanCursorPersisted && $scanWindowPersisted && $scanCursorCleared,
    'TRC-20 scanner persists a fixed pagination window and resets it after completion');
$check($scanInvalidCursorRejected,
    'TRC-20 scanner rejects oversized pagination fingerprints');
$check(
    tron_usdt_scan_next_watermark(1800000000000) === 1799999400000
        && tron_usdt_scan_next_watermark(500000) === 0,
    'TRC-20 scanner advances from the completed fixed window even when no events arrive'
);

$tronRecipient = '2fed9518aeb57b485752b49fda568ae13f8216be';
$tronTransaction = strtolower(bin2hex(random_bytes(32)));
$tronEvent = [
    'contract_address' => TRON_USDT_MAINNET_CONTRACT,
    'event_name' => 'Transfer',
    'event_index' => 7,
    'transaction_id' => $tronTransaction,
    'block_number' => 70000000,
    'block_timestamp' => 1800000000000,
    '_unconfirmed' => false,
    'result' => [
        '_from' => 'c7cbcd70d47bfd9ed0e58cb41392d505e2fca39c',
        '_to' => $tronRecipient,
        '_value' => '5000000',
    ],
];
$ledgerBeforeTron = (int) $db->query('SELECT COUNT(*) AS n FROM wallet_ledger')->fetch_assoc()['n'];
$tronContractHex = tron_usdt_address_hex20(TRON_USDT_MAINNET_CONTRACT);
$tronSenderHex = $tronEvent['result']['_from'];
$tronRecipientHex = $tronRecipient;
$tronTopics = [
    'ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef',
    str_repeat('0', 24) . $tronSenderHex,
    str_repeat('0', 24) . $tronRecipientHex,
];
$tronLogs = array_fill(0, 7, []);
$tronLogs[] = ['address' => $tronContractHex, 'topics' => $tronTopics, 'data' => str_pad(dechex(5000000), 64, '0', STR_PAD_LEFT)];
$tronReceipt = [
    'id' => $tronTransaction,
    'blockNumber' => 70000000,
    'result' => 'SUCCESS',
    'receipt' => ['result' => 'SUCCESS'],
    'log' => $tronLogs,
];
$tronStored = tron_usdt_store_transfer_event($db, $tronEvent, $tronRecipient, true);
$receiptRetryBefore = $db->prepare('SELECT receipt_checked_at FROM tron_usdt_events WHERE transaction_id=? AND event_index=7');
$receiptRetryBefore->bind_param('s', $tronTransaction);
$receiptRetryBefore->execute();
$receiptRetryBeforeRow = $receiptRetryBefore->get_result()->fetch_assoc();
$receiptRetryBefore->close();
$markReceiptChecked = $db->prepare('UPDATE tron_usdt_events SET receipt_checked_at=NOW() WHERE transaction_id=? AND event_index=7');
$markReceiptChecked->bind_param('s', $tronTransaction);
$markReceiptChecked->execute();
$markReceiptChecked->close();
$receiptRetryEligible = $db->prepare("SELECT COUNT(*) AS n FROM tron_usdt_events WHERE transaction_id=? AND event_index=7
    AND status='awaiting_receipt' AND (receipt_checked_at IS NULL OR receipt_checked_at < NOW() - INTERVAL 1 MINUTE)");
$receiptRetryEligible->bind_param('s', $tronTransaction);
$receiptRetryEligible->execute();
$receiptRetryEligibleCount = (int) $receiptRetryEligible->get_result()->fetch_assoc()['n'];
$receiptRetryEligible->close();
$check($receiptRetryBeforeRow && $receiptRetryBeforeRow['receipt_checked_at'] === null
    && $receiptRetryEligibleCount === 0,
    'TRC-20 missing receipt retries are throttled for one minute without marking a receipt verified');
$tronDuplicate = tron_usdt_store_transfer_event($db, $tronEvent, $tronRecipient, true);
$tronConflictEvent = $tronEvent;
$tronConflictEvent['result']['_value'] = '6000000';
$tronConflict = tron_usdt_store_transfer_event($db, $tronConflictEvent, $tronRecipient, true);
$tronVerified = tron_usdt_verify_stored_event($db, $tronTransaction, 7, $tronReceipt);
$tronVerifiedAgain = tron_usdt_verify_stored_event($db, $tronTransaction, 7, $tronReceipt);
$tronRowStmt = $db->prepare('SELECT status,amount_cents FROM tron_usdt_events WHERE transaction_id=? AND event_index=7 LIMIT 1');
$tronRowStmt->bind_param('s', $tronTransaction);
$tronRowStmt->execute();
$tronRow = $tronRowStmt->get_result()->fetch_assoc();
$tronRowStmt->close();
$ledgerAfterTron = (int) $db->query('SELECT COUNT(*) AS n FROM wallet_ledger')->fetch_assoc()['n'];
$check($tronStored === 'stored', 'first confirmed TRC-20 transfer event is stored');
$check($tronDuplicate === 'duplicate', 'repeated TRC-20 event is idempotent');
$check($tronConflict === 'conflict', 'same TRC-20 event identity with changed amount is rejected');
$check($tronVerified === 'verified' && $tronVerifiedAgain === 'already_verified',
    'TRC-20 event advances to manual review only after a matching solidified receipt');
$tronBadReceiptTxid = strtolower(bin2hex(random_bytes(32)));
$tronBadReceiptEvent = $tronEvent;
$tronBadReceiptEvent['event_index'] = 9;
$tronBadReceiptEvent['transaction_id'] = $tronBadReceiptTxid;
$tronBadReceipt = $tronReceipt;
$tronBadReceipt['id'] = $tronBadReceiptTxid;
$tronBadReceipt['log'][9] = $tronBadReceipt['log'][7];
$tronBadReceipt['receipt']['result'] = 'REVERT';
$tronBadReceiptStored = tron_usdt_store_transfer_event($db, $tronBadReceiptEvent, $tronRecipient, true);
$tronBadReceiptResult = tron_usdt_verify_stored_event($db, $tronBadReceiptTxid, 9, $tronBadReceipt);
$tronBadReceiptRowStmt = $db->prepare('SELECT status,match_status FROM tron_usdt_events WHERE transaction_id=? AND event_index=9');
$tronBadReceiptRowStmt->bind_param('s', $tronBadReceiptTxid);
$tronBadReceiptRowStmt->execute();
$tronBadReceiptRow = $tronBadReceiptRowStmt->get_result()->fetch_assoc();
$tronBadReceiptRowStmt->close();
$check($tronBadReceiptStored === 'stored' && $tronBadReceiptResult === 'review_required'
    && $tronBadReceiptRow && $tronBadReceiptRow['status'] === 'review_required'
    && $tronBadReceiptRow['match_status'] === 'receipt_mismatch',
    'TRC-20 reverted solidified receipt is quarantined with an explicit reason');

$tronTamperedTxid = strtolower(bin2hex(random_bytes(32)));
$tronTamperedEvent = $tronEvent;
$tronTamperedEvent['event_index'] = 11;
$tronTamperedEvent['transaction_id'] = $tronTamperedTxid;
$tronTamperedReceipt = $tronReceipt;
$tronTamperedReceipt['id'] = $tronTamperedTxid;
$tronTamperedReceipt['log'][11] = $tronTamperedReceipt['log'][7];
$tronTamperedReceipt['log'][11]['topics'][2] = str_repeat('0', 24) . str_repeat('a', 40);
$tronTamperedStored = tron_usdt_store_transfer_event($db, $tronTamperedEvent, $tronRecipient, true);
$tronTamperedResult = tron_usdt_verify_stored_event($db, $tronTamperedTxid, 11, $tronTamperedReceipt);
$tronTamperedRowStmt = $db->prepare('SELECT status,match_status FROM tron_usdt_events WHERE transaction_id=? AND event_index=11');
$tronTamperedRowStmt->bind_param('s', $tronTamperedTxid);
$tronTamperedRowStmt->execute();
$tronTamperedRow = $tronTamperedRowStmt->get_result()->fetch_assoc();
$tronTamperedRowStmt->close();
$check($tronTamperedStored === 'stored' && $tronTamperedResult === 'review_required'
    && $tronTamperedRow && $tronTamperedRow['status'] === 'review_required'
    && $tronTamperedRow['match_status'] === 'receipt_mismatch',
    'TRC-20 receipt with a forged recipient topic is quarantined');

$tronDepositTxid = $tronTransaction;
$tronDeposit = wallet_create_deposit(
    $db,
    910050,
    500,
    'usdt_trc20',
    $tronDepositTxid,
    'ci-trc20-proof',
    'wallet-deposit:910050:' . bin2hex(random_bytes(16)),
    500,
    true,
    true
);
$duplicateTronReferenceRejected = false;
try {
    wallet_create_deposit(
        $db,
        910054,
        500,
        'usdt_trc20',
        $tronDepositTxid,
        'ci-trc20-duplicate-user-proof',
        'wallet-deposit:910054:' . bin2hex(random_bytes(16)),
        500,
        true,
        true
    );
} catch (DomainException $e) {
    $duplicateTronReferenceRejected = true;
}
$check($duplicateTronReferenceRejected && wallet_balance($db, 910054) === 0,
    'TRC-20 TXID cannot be reused by a second user with a fresh deposit idempotency key');
$alternateTronReferenceRejected = false;
try {
    wallet_create_deposit(
        $db,
        910055,
        500,
        'usdt_trc20',
        '0x' . strtoupper($tronDepositTxid),
        'ci-trc20-alternate-spelling',
        'wallet-deposit:910055:' . bin2hex(random_bytes(16)),
        500,
        true,
        true
    );
} catch (DomainException $e) {
    $alternateTronReferenceRejected = true;
}
$check($alternateTronReferenceRejected && wallet_balance($db, 910055) === 0,
    'TRC-20 TXID reuse is rejected across uppercase and optional 0x spellings');
$tronMatch = tron_usdt_match_verified_event($db, $tronTransaction, 7, $tronRecipient);
$tronMatchAgain = tron_usdt_match_verified_event($db, $tronTransaction, 7, $tronRecipient);
$tronMatchStmt = $db->prepare('SELECT matched_deposit_id,match_status FROM tron_usdt_events WHERE transaction_id=? AND event_index=7');
$tronMatchStmt->bind_param('s', $tronTransaction);
$tronMatchStmt->execute();
$tronMatchRow = $tronMatchStmt->get_result()->fetch_assoc();
$tronMatchStmt->close();
$check($tronMatch === 'matched' && $tronMatchAgain === 'already_matched',
    'verified TRC-20 event links to one exact pending deposit idempotently');
$check($tronMatchRow && (int) $tronMatchRow['matched_deposit_id'] === $tronDeposit
    && $tronMatchRow['match_status'] === 'matched',
    'TRC-20 event stores the unique matched deposit reference');
$balanceBeforeTronApproval = wallet_balance($db, 910050);
$check($balanceBeforeTronApproval === 0,
    'verified and matched TRC-20 transfer remains uncredited before admin approval');
$tronApproved = wallet_approve_deposit($db, $tronDeposit, 900001);
$balanceAfterTronApproval = wallet_balance($db, 910050);
$tronApprovedAgain = wallet_approve_deposit($db, $tronDeposit, 900001);
$tronLedgerStmt = $db->prepare("SELECT COUNT(*) AS n FROM wallet_ledger WHERE idempotency_key=?");
$tronLedgerKey = 'deposit:' . $tronDeposit;
$tronLedgerStmt->bind_param('s', $tronLedgerKey);
$tronLedgerStmt->execute();
$tronLedgerCount = (int) $tronLedgerStmt->get_result()->fetch_assoc()['n'];
$tronLedgerStmt->close();
$check($balanceBeforeTronApproval === 0 && $balanceAfterTronApproval === 500
    && wallet_balance($db, 910050) === 500,
    'admin approval credits the exact verified TRC-20 amount once');
$check(($tronApprovedAgain['duplicate'] ?? false) === true && $tronLedgerCount === 1,
    'repeated TRC-20 admin approval is idempotent with one ledger credit');
$lateTronTxid = strtolower(bin2hex(random_bytes(32)));
$lateTronEvent = $tronEvent;
$lateTronEvent['event_index'] = 10;
$lateTronEvent['transaction_id'] = $lateTronTxid;
$lateTronReceipt = $tronReceipt;
$lateTronReceipt['id'] = $lateTronTxid;
$lateTronReceipt['log'][10] = $lateTronReceipt['log'][7];
$lateStored = tron_usdt_store_transfer_event($db, $lateTronEvent, $tronRecipient, true);
$lateVerified = tron_usdt_verify_stored_event($db, $lateTronTxid, 10, $lateTronReceipt);
$lateUnmatched = tron_usdt_match_verified_event($db, $lateTronTxid, 10, $tronRecipient);
$lateRowStmt = $db->prepare('SELECT match_checked_at FROM tron_usdt_events WHERE transaction_id=? AND event_index=10');
$lateRowStmt->bind_param('s', $lateTronTxid);
$lateRowStmt->execute();
$lateRow = $lateRowStmt->get_result()->fetch_assoc();
$lateRowStmt->close();
$lateNotDueStmt = $db->prepare("SELECT COUNT(*) AS n FROM tron_usdt_events WHERE transaction_id=? AND event_index=10
    AND status='pending_review' AND match_status='unmatched'
    AND (match_checked_at IS NULL OR match_checked_at < NOW() - INTERVAL 1 MINUTE)");
$lateNotDueStmt->bind_param('s', $lateTronTxid);
$lateNotDueStmt->execute();
$lateNotDueCount = (int) $lateNotDueStmt->get_result()->fetch_assoc()['n'];
$lateNotDueStmt->close();
$check($lateStored === 'stored' && $lateVerified === 'verified' && $lateUnmatched === 'unmatched'
    && $lateRow && $lateRow['match_checked_at'] !== null && $lateNotDueCount === 0,
    'TRC-20 unmatched event records a retry time and leaves the due queue fairly');
$lateTronDeposit = wallet_create_deposit(
    $db,
    910053,
    500,
    'usdt_trc20',
    $lateTronTxid,
    'ci-trc20-late-proof',
    'wallet-deposit:910053:' . bin2hex(random_bytes(16)),
    500,
    true,
    true
);
$db->query("UPDATE tron_usdt_events SET match_checked_at=NOW() - INTERVAL 2 MINUTE WHERE transaction_id='" . $db->real_escape_string($lateTronTxid) . "' AND event_index=10");
$lateDueStmt = $db->prepare("SELECT COUNT(*) AS n FROM tron_usdt_events WHERE transaction_id=? AND event_index=10
    AND status='pending_review' AND match_status='unmatched'
    AND (match_checked_at IS NULL OR match_checked_at < NOW() - INTERVAL 1 MINUTE)");
$lateDueStmt->bind_param('s', $lateTronTxid);
$lateDueStmt->execute();
$lateDueCount = (int) $lateDueStmt->get_result()->fetch_assoc()['n'];
$lateDueStmt->close();
$lateMatched = tron_usdt_match_verified_event($db, $lateTronTxid, 10, $tronRecipient);
$check($lateDueCount === 1 && $lateMatched === 'matched',
    'TRC-20 unmatched event becomes eligible and links after a matching deposit request arrives');
$tronMismatchTransaction = strtolower(bin2hex(random_bytes(32)));
$tronMismatchEvent = $tronEvent;
$tronMismatchEvent['event_index'] = 8;
$tronMismatchEvent['transaction_id'] = $tronMismatchTransaction;
$tronMismatchReceipt = $tronReceipt;
$tronMismatchReceipt['id'] = $tronMismatchTransaction;
$tronMismatchReceipt['log'][8] = $tronMismatchReceipt['log'][7];
$tronMismatchStored = tron_usdt_store_transfer_event($db, $tronMismatchEvent, $tronRecipient, true);
$tronMismatchVerified = tron_usdt_verify_stored_event($db, $tronMismatchTransaction, 8, $tronMismatchReceipt);
$tronMismatchDeposit = wallet_create_deposit(
    $db,
    910052,
    500,
    'usdt_trc20',
    $tronMismatchTransaction,
    'ci-trc20-proof-mismatch',
    'wallet-deposit:910052:' . bin2hex(random_bytes(16)),
    400,
    true,
    true
);
$tronMismatchResult = tron_usdt_match_verified_event($db, $tronMismatchTransaction, 8, $tronRecipient);
$tronMismatchRowStmt = $db->prepare('SELECT matched_deposit_id,match_status FROM tron_usdt_events WHERE transaction_id=? AND event_index=8');
$tronMismatchRowStmt->bind_param('s', $tronMismatchTransaction);
$tronMismatchRowStmt->execute();
$tronMismatchRow = $tronMismatchRowStmt->get_result()->fetch_assoc();
$tronMismatchRowStmt->close();
$check($tronMismatchStored === 'stored' && $tronMismatchVerified === 'verified'
    && $tronMismatchResult === 'amount_mismatch',
    'TRC-20 amount mismatch is quarantined instead of being linked');
$check($tronMismatchRow && $tronMismatchRow['matched_deposit_id'] === null
    && $tronMismatchRow['match_status'] === 'amount_mismatch',
    'TRC-20 amount mismatch never claims the deposit request');
$tronMismatchApprovalRejected = false;
try {
    wallet_approve_deposit($db, $tronMismatchDeposit, 900001);
} catch (DomainException $e) {
    $tronMismatchApprovalRejected = true;
}
$check($tronMismatchApprovalRejected && wallet_balance($db, 910052) === 0,
    'TRC-20 deposit with a mismatched actual amount cannot be approved or credited');
$unmatchedTronTxid = strtolower(bin2hex(random_bytes(32)));
$badTronDeposit = wallet_create_deposit(
    $db,
    910051,
    500,
    'usdt_trc20',
    $unmatchedTronTxid,
    'ci-trc20-proof-invalid',
    'wallet-deposit:910051:' . bin2hex(random_bytes(16)),
    500,
    true,
    true
);
$badTronApprovalRejected = false;
try {
    wallet_approve_deposit($db, $badTronDeposit, 900001);
} catch (DomainException $e) {
    $badTronApprovalRejected = true;
}
$check($badTronApprovalRejected && wallet_balance($db, 910051) === 0,
    'TRC-20 deposit with a valid TXID but no verified matching event cannot be approved');
$check($tronRow && $tronRow['status'] === 'pending_review' && (int) $tronRow['amount_cents'] === 500,
    'TRC-20 event is retained for review with exact integer cents');
$check($ledgerBeforeTron === $ledgerAfterTron, 'TRC-20 event ingestion never credits or debits wallet ledger');
foreach ([$tronDeposit, $lateTronDeposit, $tronMismatchDeposit, $badTronDeposit] as $tronDepositId) {
    $cleanup = $db->prepare('DELETE FROM wallet_deposits WHERE id=?');
    $cleanup->bind_param('i', $tronDepositId);
    $cleanup->execute();
    $cleanup->close();
}
foreach ([$tronDepositTxid, $lateTronTxid, $tronMismatchTransaction, $unmatchedTronTxid] as $tronReference) {
    $hash = wallet_reference_hash($tronReference);
    $cleanup = $db->prepare("DELETE FROM wallet_deposit_reference_guard WHERE method_key='usdt_trc20' AND reference_hash=?");
    $cleanup->bind_param('s', $hash);
    $cleanup->execute();
    $cleanup->close();
}
$lateEventCleanup = $db->prepare('DELETE FROM tron_usdt_events WHERE transaction_id=?');
$lateEventCleanup->bind_param('s', $lateTronTxid);
$lateEventCleanup->execute();
$lateEventCleanup->close();
$tronBadReceiptCleanup = $db->prepare('DELETE FROM tron_usdt_events WHERE transaction_id=?');
$tronBadReceiptCleanup->bind_param('s', $tronBadReceiptTxid);
$tronBadReceiptCleanup->execute();
$tronBadReceiptCleanup->close();
$tronMismatchCleanup = $db->prepare('DELETE FROM tron_usdt_events WHERE transaction_id=?');
$tronMismatchCleanup->bind_param('s', $tronMismatchTransaction);
$tronMismatchCleanup->execute();
$tronMismatchCleanup->close();
$tronCleanup = $db->prepare('DELETE FROM tron_usdt_events WHERE transaction_id=?');
$tronCleanup->bind_param('s', $tronTransaction);
$tronCleanup->execute();
$tronCleanup->close();

$binanceTrade = 'CI-BINANCE-' . strtoupper(bin2hex(random_bytes(6)));
$binanceTxn = 'CI-TXN-' . strtoupper(bin2hex(random_bytes(6)));
$binanceBody = json_encode([
    'bizType' => 'PAY',
    'bizStatus' => 'PAY_SUCCESS',
    'data' => json_encode([
        'merchantTradeNo' => $binanceTrade,
        'transactionId' => $binanceTxn,
        'totalFee' => '5.00',
        'currency' => 'USDT',
    ], JSON_UNESCAPED_SLASHES),
], JSON_UNESCAPED_SLASHES);
$binanceFirst = binance_pay_store_event($db, 'CI-CERT-OLD', $binanceTrade, $binanceTxn, 'PAY_SUCCESS', '5.00', 'USDT', $binanceBody);
$check($binanceFirst === 'stored', 'first verified Binance Pay event is durably stored');
$binanceRetry = binance_pay_store_event($db, 'CI-CERT-NEW', $binanceTrade, $binanceTxn, 'PAY_SUCCESS', '5.00', 'USDT', $binanceBody);
$check($binanceRetry === 'duplicate', 'same provider event remains idempotent across certificate rotation');
$binanceConflict = binance_pay_store_event($db, 'CI-CERT-NEW', $binanceTrade, $binanceTxn, 'PAY_SUCCESS', '6.00', 'USDT', $binanceBody . ' ');
$check($binanceConflict === 'conflict', 'same provider event identity with changed payload is rejected');
$binanceCountStmt = $db->prepare('SELECT COUNT(*) AS n FROM binance_pay_webhook_events WHERE merchant_trade_no=?');
$binanceCountStmt->bind_param('s', $binanceTrade);
$binanceCountStmt->execute();
$binanceCount = $binanceCountStmt->get_result()->fetch_assoc();
$binanceCountStmt->close();
$check((int) $binanceCount['n'] === 1, 'duplicate Binance Pay notifications create one inbox row');
$binanceDelete = $db->prepare('DELETE FROM binance_pay_webhook_events WHERE merchant_trade_no=?');
$binanceDelete->bind_param('s', $binanceTrade);
$binanceDelete->execute();
$binanceDelete->close();

$integratedTrade = 'CIINTEGRATED' . strtoupper(bin2hex(random_bytes(4)));
$integratedTxn = 'CI-INTEGRATED-TXN-' . strtoupper(bin2hex(random_bytes(4)));
binance_pay_create_order_intent($db, 910028, 500, $integratedTrade);
binance_pay_attach_checkout($db, [
    'merchant_trade_no' => $integratedTrade,
    'prepay_id' => 'CIPREPAY' . strtoupper(bin2hex(random_bytes(4))),
    'checkout_url' => 'https://pay.binance.com/checkout/ci-integrated',
    'currency' => 'USDT',
    'amount_cents' => 500,
    'expire_time' => 1800003600000,
]);
$integratedBody = json_encode([
    'bizType' => 'PAY',
    'bizStatus' => 'PAY_SUCCESS',
    'data' => json_encode([
        'merchantTradeNo' => $integratedTrade,
        'transactionId' => $integratedTxn,
        'totalFee' => '5.00',
        'currency' => 'USDT',
    ], JSON_UNESCAPED_SLASHES),
], JSON_UNESCAPED_SLASHES);
$integratedStored = binance_pay_store_event(
    $db, 'CI-INTEGRATED-CERT', $integratedTrade, $integratedTxn,
    'PAY_SUCCESS', '5.00', 'USDT', $integratedBody
);
$integratedMatched = binance_pay_reconcile_order_event(
    $db, $integratedTrade, '5.00', 'USDT', 'PAY_SUCCESS', $integratedTxn
);
$integratedRetry = binance_pay_store_event(
    $db, 'CI-INTEGRATED-CERT-ROTATED', $integratedTrade, $integratedTxn,
    'PAY_SUCCESS', '5.00', 'USDT', $integratedBody
);
$integratedRetryReconcile = binance_pay_reconcile_order_event(
    $db, $integratedTrade, '5.00', 'USDT', 'PAY_SUCCESS', $integratedTxn
);
$integratedConflict = binance_pay_store_event(
    $db, 'CI-INTEGRATED-CERT-ROTATED', $integratedTrade, $integratedTxn,
    'PAY_SUCCESS', '6.00', 'USDT', $integratedBody . ' '
);
$integratedOrder = binance_pay_get_local_order($db, $integratedTrade);
$integratedInboxCount = $db->prepare(
    'SELECT COUNT(*) AS n FROM binance_pay_webhook_events WHERE merchant_trade_no=?'
);
$integratedInboxCount->bind_param('s', $integratedTrade);
$integratedInboxCount->execute();
$integratedInboxRow = $integratedInboxCount->get_result()->fetch_assoc();
$integratedInboxCount->close();
$check(
    $integratedStored === 'stored'
        && $integratedMatched === 'matched'
        && $integratedRetry === 'duplicate'
        && $integratedRetryReconcile === 'duplicate'
        && $integratedConflict === 'conflict'
        && $integratedOrder['status'] === 'payment_received'
        && (int) $integratedOrder['amount_cents'] === 500
        && (int) $integratedInboxRow['n'] === 1
        && wallet_balance($db, 910028) === 0,
    'integrated Binance inbox, reconciliation, retry and conflict preserve one payment_received order without wallet credit'
);
$integratedEventCleanup = $db->prepare(
    'DELETE FROM binance_pay_webhook_events WHERE merchant_trade_no=?'
);
$integratedEventCleanup->bind_param('s', $integratedTrade);
$integratedEventCleanup->execute();
$integratedEventCleanup->close();
$integratedOrderCleanup = $db->prepare(
    'DELETE FROM binance_pay_orders WHERE merchant_trade_no=?'
);
$integratedOrderCleanup->bind_param('s', $integratedTrade);
$integratedOrderCleanup->execute();
$integratedOrderCleanup->close();



$ciRsa = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
$ciRsaDetails = $ciRsa ? openssl_pkey_get_details($ciRsa) : false;
$ciPublicPem = is_array($ciRsaDetails) ? (string) ($ciRsaDetails['key'] ?? '') : '';
if ($ciPublicPem === '') throw new RuntimeException('Could not generate CI certificate key.');
$newCertSerial = 'ABCDEF0123456789ABCDEF0123456789';
$legacyCertSerial = 'CI-LEGACY-CERT';
$newCertResponse = json_encode([
    'status' => 'SUCCESS',
    'data' => [['certSerial' => $newCertSerial, 'certPublic' => $ciPublicPem]],
]);
$legacyCertResponse = json_encode([
    'status' => 'SUCCESS',
    'data' => [['certSerial' => $legacyCertSerial, 'certPublic' => $ciPublicPem]],
]);
$certificateApiCalls = 0;
$certificateFetcher = static function (string $url, string $body, array $headers) use (
    &$certificateApiCalls,
    $newCertResponse,
    $legacyCertResponse
): array {
    $certificateApiCalls++;
    return [
        'status' => 200,
        'body' => str_ends_with($url, '/certificates-new') ? $newCertResponse : $legacyCertResponse,
    ];
};
$certificateCache = binance_pay_refresh_certificate_cache(
    $db,
    'CI-BINANCE-API-KEY',
    'CI-BINANCE-API-SECRET',
    $certificateFetcher,
    1800000000000
);
$check(
    isset($certificateCache[$newCertSerial], $certificateCache[$legacyCertSerial])
        && $certificateApiCalls === 2,
    'certificate refresh caches both new and legacy Binance public keys'
);
$cachedCertificates = binance_pay_load_certificate_cache(
    $db,
    'CI-BINANCE-API-KEY',
    'CI-BINANCE-API-SECRET',
    $newCertSerial,
    $certificateFetcher,
    1800000001000
);
$check(
    isset($cachedCertificates[$newCertSerial]) && $certificateApiCalls === 2,
    'fresh certificate cache avoids an unnecessary external API request'
);
$unknownCertificates = binance_pay_load_certificate_cache(
    $db,
    'CI-BINANCE-API-KEY',
    'CI-BINANCE-API-SECRET',
    'UNKNOWN-CI-SERIAL',
    $certificateFetcher,
    1800000002000
);
$check(
    !isset($unknownCertificates['UNKNOWN-CI-SERIAL']) && $certificateApiCalls === 2,
    'unknown certificate serial cannot trigger repeated refreshes inside one minute'
);
$db->query('DELETE FROM binance_pay_certificate_cache');
$db->query('DELETE FROM binance_pay_certificate_cache_meta');


$tradeOne = 'CIORDER' . strtoupper(bin2hex(random_bytes(5)));
$intentOne = binance_pay_create_order_intent($db, 910020, 1250, $tradeOne);
$intentRetry = binance_pay_create_order_intent($db, 910020, 1250, $tradeOne);
$check(
    $intentOne['merchant_trade_no'] === $tradeOne
        && $intentRetry['merchant_trade_no'] === $tradeOne,
    'Binance Pay order intent retries return the same local order'
);
$intentConflictRejected = false;
try {
    binance_pay_create_order_intent($db, 910021, 1250, $tradeOne);
} catch (DomainException $e) {
    $intentConflictRejected = true;
}
$check($intentConflictRejected, 'Binance merchant trade number cannot be rebound to another user');
$checkoutDetails = [
    'merchant_trade_no' => $tradeOne,
    'prepay_id' => 'CIPREPAY' . strtoupper(bin2hex(random_bytes(5))),
    'checkout_url' => 'https://pay.binance.com/checkout/ci-order',
    'currency' => 'USDT',
    'amount_cents' => 1250,
    'expire_time' => 1800003600000,
];
$checkoutAttached = binance_pay_attach_checkout($db, $checkoutDetails);
$checkoutRetry = binance_pay_attach_checkout($db, $checkoutDetails);
$check(
    $checkoutAttached === 'attached' && $checkoutRetry === 'duplicate',
    'Binance Pay checkout response attaches once and exact retry is idempotent'
);
$matchedEvent = binance_pay_reconcile_order_event($db, $tradeOne, '12.50', 'USDT', 'PAY_SUCCESS', 'CI-TXN-ONE');
$duplicateEvent = binance_pay_reconcile_order_event($db, $tradeOne, '12.50', 'USDT', 'PAY_SUCCESS', 'CI-TXN-ONE');
$check(
    $matchedEvent === 'matched' && $duplicateEvent === 'duplicate',
    'verified Binance Pay success matches order and repeated event is idempotent'
);
$conflictingSecondTxn = binance_pay_reconcile_order_event($db, $tradeOne, '12.50', 'USDT', 'PAY_SUCCESS', 'CI-TXN-SECOND');
$check(
    $conflictingSecondTxn === 'review_required',
    'a second transaction ID for an already matched order forces manual review'
);
$check(
    wallet_balance($db, 910020) === 0,
    'verified Binance Pay notification matching never credits the wallet by itself'
);

$tradeMismatch = 'CIMISMATCH' . strtoupper(bin2hex(random_bytes(4)));
binance_pay_create_order_intent($db, 910022, 1250, $tradeMismatch);
$mismatchResult = binance_pay_reconcile_order_event($db, $tradeMismatch, '12.51', 'USDT', 'PAY_SUCCESS', 'CI-TXN-MISMATCH');
$correctedAfterMismatch = binance_pay_reconcile_order_event($db, $tradeMismatch, '12.50', 'USDT', 'PAY_SUCCESS', 'CI-TXN-MISMATCH');
$check(
    $mismatchResult === 'review_required' && $correctedAfterMismatch === 'review_required',
    'Binance amount mismatch remains in manual review even if a later event differs'
);

$tradeTxnReuse = 'CITXNREUSE' . strtoupper(bin2hex(random_bytes(4)));
binance_pay_create_order_intent($db, 910023, 1250, $tradeTxnReuse);
$reusedTransaction = binance_pay_reconcile_order_event($db, $tradeTxnReuse, '12.50', 'USDT', 'PAY_SUCCESS', 'CI-TXN-ONE');
$check($reusedTransaction === 'review_required', 'one Binance transaction ID cannot match multiple local orders');

$tradeClosed = 'CICLOSED' . strtoupper(bin2hex(random_bytes(4)));
binance_pay_create_order_intent($db, 910024, 500, $tradeClosed);
$closedResult = binance_pay_reconcile_order_event($db, $tradeClosed, '5.00', 'USDT', 'PAY_CLOSED', '');
$successAfterClosed = binance_pay_reconcile_order_event($db, $tradeClosed, '5.00', 'USDT', 'PAY_SUCCESS', 'CI-TXN-CLOSED-LATE');
$closedLateOrder = binance_pay_get_local_order($db, $tradeClosed);
$unknownResult = binance_pay_reconcile_order_event($db, 'CI-UNKNOWN-ORDER', '5.00', 'USDT', 'PAY_SUCCESS', 'CI-TXN-UNKNOWN');
$check(
    $closedResult === 'closed'
        && $successAfterClosed === 'review_required'
        && $closedLateOrder['status'] === 'review_required'
        && wallet_balance($db, 910024) === 0
        && $unknownResult === 'unmatched',
    'late Binance success after close is persisted for manual review without wallet credit'
);
$deleteBinanceOrders = $db->prepare('DELETE FROM binance_pay_orders WHERE merchant_trade_no IN (?,?,?,?)');
$deleteBinanceOrders->bind_param('ssss', $tradeOne, $tradeMismatch, $tradeTxnReuse, $tradeClosed);
$deleteBinanceOrders->execute();
$deleteBinanceOrders->close();

$lateClosedTrade = 'CILATECLOSED' . strtoupper(bin2hex(random_bytes(4)));
binance_pay_create_order_intent($db, 910025, 700, $lateClosedTrade);
$lateClosedCheckout = [
    'merchant_trade_no' => $lateClosedTrade,
    'prepay_id' => 'CIPREPAY' . strtoupper(bin2hex(random_bytes(4))),
    'checkout_url' => 'https://pay.binance.com/checkout/ci-late-closed',
    'currency' => 'USDT',
    'amount_cents' => 700,
    'expire_time' => 1800003600000,
];
binance_pay_attach_checkout($db, $lateClosedCheckout);
$latePayment = binance_pay_reconcile_order_event($db, $lateClosedTrade, '7.00', 'USDT', 'PAY_SUCCESS', 'CI-TXN-LATE-CLOSED');
$lateClose = binance_pay_reconcile_order_event($db, $lateClosedTrade, '7.00', 'USDT', 'PAY_CLOSED', '');
$lateClosedOrder = binance_pay_get_local_order($db, $lateClosedTrade);
$check(
    $latePayment === 'matched'
        && $lateClose === 'review_required'
        && $lateClosedOrder['status'] === 'review_required'
        && wallet_balance($db, 910025) === 0,
    'late PAY_CLOSED after a received payment freezes the contradictory order for review without wallet credit'
);
$lateClosedCleanup = $db->prepare('DELETE FROM binance_pay_orders WHERE merchant_trade_no=?');
$lateClosedCleanup->bind_param('s', $lateClosedTrade);
$lateClosedCleanup->execute();
$lateClosedCleanup->close();

$refundRejectedTrade = 'CIREFREJECT' . strtoupper(bin2hex(random_bytes(4)));
binance_pay_create_order_intent($db, 910026, 1500, $refundRejectedTrade);
$refundRejectedPrepay = 'CIPREPAYRJ01';
binance_pay_attach_checkout($db, [
    'merchant_trade_no' => $refundRejectedTrade,
    'prepay_id' => $refundRejectedPrepay,
    'checkout_url' => 'https://pay.binance.com/checkout/ci-refund-rejected',
    'currency' => 'USDT',
    'amount_cents' => 1500,
    'expire_time' => 1800003600000,
]);
binance_pay_reconcile_order_event($db, $refundRejectedTrade, '15.00', 'USDT', 'PAY_SUCCESS', 'CI-TXN-REFUND-REJECTED');
$refundRejectedResult = binance_pay_reconcile_refund_event(
    $db, $refundRejectedTrade, $refundRejectedPrepay, 'CI-REFUND-REJECTED',
    '15.00', '5.00', '5.00', 'USDT', 'REFUND_REJECTED'
);
$refundRejectedOrder = binance_pay_get_local_order($db, $refundRejectedTrade);
$check(
    $refundRejectedResult === 'refund_rejected'
        && $refundRejectedOrder['status'] === 'payment_received'
        && wallet_balance($db, 910026) === 0,
    'rejected Binance refund leaves the verified payment state unchanged and never credits the wallet'
);
$refundRejectedCleanup = $db->prepare('DELETE FROM binance_pay_orders WHERE merchant_trade_no=?');
$refundRejectedCleanup->bind_param('s', $refundRejectedTrade);
$refundRejectedCleanup->execute();
$refundRejectedCleanup->close();

$refundSuccessTrade = 'CIREFSUCCESS' . strtoupper(bin2hex(random_bytes(4)));
binance_pay_create_order_intent($db, 910027, 1500, $refundSuccessTrade);
$refundSuccessPrepay = 'CIPREPAYRS01';
binance_pay_attach_checkout($db, [
    'merchant_trade_no' => $refundSuccessTrade,
    'prepay_id' => $refundSuccessPrepay,
    'checkout_url' => 'https://pay.binance.com/checkout/ci-refund-success',
    'currency' => 'USDT',
    'amount_cents' => 1500,
    'expire_time' => 1800003600000,
]);
binance_pay_reconcile_order_event($db, $refundSuccessTrade, '15.00', 'USDT', 'PAY_SUCCESS', 'CI-TXN-REFUND-SUCCESS');
$refundSuccessResult = binance_pay_reconcile_refund_event(
    $db, $refundSuccessTrade, $refundSuccessPrepay, 'CI-REFUND-SUCCESS',
    '15.00', '5.00', '5.00', 'USDT', 'REFUND_SUCCESS'
);
$refundSuccessOrder = binance_pay_get_local_order($db, $refundSuccessTrade);
$refundSuccessDuplicate = binance_pay_reconcile_refund_event(
    $db, $refundSuccessTrade, $refundSuccessPrepay, 'CI-REFUND-SUCCESS',
    '15.00', '5.00', '5.00', 'USDT', 'REFUND_SUCCESS'
);
$refundSuccessAfterDuplicate = binance_pay_get_local_order($db, $refundSuccessTrade);
$check(
    $refundSuccessResult === 'review_required'
        && $refundSuccessDuplicate === 'review_required'
        && $refundSuccessOrder['status'] === 'review_required'
        && $refundSuccessAfterDuplicate['status'] === 'review_required'
        && wallet_balance($db, 910027) === 0,
    'repeated successful partial Binance refund remains idempotent and never mutates wallet balance'
);
$refundSuccessCleanup = $db->prepare('DELETE FROM binance_pay_orders WHERE merchant_trade_no=?');
$refundSuccessCleanup->bind_param('s', $refundSuccessTrade);
$refundSuccessCleanup->execute();
$refundSuccessCleanup->close();

$binanceMethod = 'binance_pay';
$binanceAccount = 'CI-BINANCE-ONLY-DO-NOT-USE';
$binanceLabel = 'CI Binance Pay';
$binanceMethodStmt = $db->prepare("INSERT INTO wallet_payment_methods (method_key,label,account_info,instructions,enabled) VALUES (?,?,?,'CI only',1) ON DUPLICATE KEY UPDATE account_info=VALUES(account_info),enabled=1");
$binanceMethodStmt->bind_param('sss', $binanceMethod, $binanceLabel, $binanceAccount);
$binanceMethodStmt->execute();
$binanceMethodStmt->close();

$binanceDepositTrade = 'CIDEPOSIT' . strtoupper(bin2hex(random_bytes(5)));
$binanceDepositTxn = 'CI-DEPOSIT-TXN-' . strtoupper(bin2hex(random_bytes(5)));
binance_pay_create_order_intent($db, 910030, 1500, $binanceDepositTrade);
binance_pay_attach_checkout($db, [
    'merchant_trade_no' => $binanceDepositTrade,
    'prepay_id' => 'CIPREPAY' . strtoupper(bin2hex(random_bytes(5))),
    'checkout_url' => 'https://pay.binance.com/checkout/ci-deposit',
    'currency' => 'USDT',
    'amount_cents' => 1500,
    'expire_time' => 1800003600000,
]);
$binanceDepositMatch = binance_pay_reconcile_order_event($db, $binanceDepositTrade, '15.00', 'USDT', 'PAY_SUCCESS', $binanceDepositTxn);
$check($binanceDepositMatch === 'matched', 'verified Binance Pay order matches before wallet deposit creation');
$binanceDepositNonce = substr(hash('sha256', 'binancepay:' . $binanceDepositTrade), 0, 32);
$binanceDepositReference = 'BINANCEPAY:' . $binanceDepositTxn;
$binanceProofMarker = 'binancepay:' . $binanceDepositTrade;
$binanceDepositId = wallet_create_deposit(
    $db,
    910030,
    1500,
    $binanceMethod,
    $binanceDepositReference,
    $binanceProofMarker,
    'wallet-deposit:910030:' . $binanceDepositNonce,
    1500,
    true,
    true
);
$binanceDepositRetry = wallet_create_deposit(
    $db,
    910030,
    1500,
    $binanceMethod,
    $binanceDepositReference,
    $binanceProofMarker,
    'wallet-deposit:910030:' . $binanceDepositNonce,
    1500,
    true,
    true
);
$binanceLink = binance_pay_link_wallet_deposit($db, $binanceDepositTrade, 910030, $binanceDepositId);
$binanceLinkRetry = binance_pay_link_wallet_deposit($db, $binanceDepositTrade, 910030, $binanceDepositId);
$check(
    $binanceDepositMatch === 'matched'
        && $binanceDepositRetry === $binanceDepositId
        && $binanceLink === 'linked'
        && $binanceLinkRetry === 'duplicate',
    'verified Binance Pay creates and links exactly one pending wallet deposit'
);
$check(wallet_balance($db, 910030) === 0, 'Binance Pay pending deposit remains uncredited until admin approval');
$refundedBinanceRejected = false;
try {
    wallet_approve_deposit($db, $binanceDepositId, 900001, static function (string $tradeNo) use ($binanceDepositTrade): array {
        return [
            'merchant_trade_no' => $tradeNo,
            'status' => 'REFUNDED',
            'currency' => 'USDT',
            'amount_cents' => 1500,
            'transaction_id' => 'CI-DEPOSIT-TXN-REFUNDED',
        ];
    });
} catch (DomainException $e) {
    $refundedBinanceRejected = true;
}
$check(
    $refundedBinanceRejected && wallet_balance($db, 910030) === 0,
    'Binance Pay deposit approval rejects a refunded provider order without crediting wallet'
);
$binanceDepositCredit = wallet_approve_deposit($db, $binanceDepositId, 900001, static function (string $tradeNo) use ($binanceDepositTrade, $binanceDepositTxn): array {
    return [
        'merchant_trade_no' => $tradeNo,
        'status' => 'PAID',
        'currency' => 'USDT',
        'amount_cents' => 1500,
        'transaction_id' => $binanceDepositTxn,
    ];
});
$binanceDepositCreditRetry = wallet_approve_deposit($db, $binanceDepositId, 900002);
$check(
    empty($binanceDepositCredit['duplicate'])
        && !empty($binanceDepositCreditRetry['duplicate'])
        && wallet_balance($db, 910030) === 1500,
    'admin approval credits a currently PAID Binance Pay deposit once and only once'
);
$refundOrder = binance_pay_get_local_order($db, $binanceDepositTrade);
$refundRequestId = 'CI-REFUND-' . strtoupper(bin2hex(random_bytes(5)));
$refundBody = json_encode([
    'bizType' => 'PAY_REFUND',
    'bizStatus' => 'REFUND_SUCCESS',
    'data' => json_encode([
        'merchantTradeNo' => $binanceDepositTrade,
        'totalFee' => '15.00',
        'currency' => 'USDT',
        'refundInfo' => [
            'prepayId' => (string) $refundOrder['prepay_id'],
            'refundRequestId' => $refundRequestId,
            'orderAmount' => '15.00',
            'refundAmount' => '5.00',
            'refundedAmount' => '5.00',
        ],
    ], JSON_UNESCAPED_SLASHES),
], JSON_UNESCAPED_SLASHES);
$refundInbox = binance_pay_store_event(
    $db, 'CI-REFUND-CERT', $binanceDepositTrade, $refundRequestId,
    'REFUND_SUCCESS', '15.00', 'USDT', $refundBody, 'PAY_REFUND'
);
$refundInboxRetry = binance_pay_store_event(
    $db, 'CI-REFUND-CERT-ROTATED', $binanceDepositTrade, $refundRequestId,
    'REFUND_SUCCESS', '15.00', 'USDT', $refundBody, 'PAY_REFUND'
);
$secondPartialRefundId = 'CI-REFUND-SECOND-' . strtoupper(bin2hex(random_bytes(3)));
$secondPartialRefundBody = json_encode([
    'bizType' => 'PAY_REFUND',
    'bizStatus' => 'REFUND_SUCCESS',
    'data' => json_encode([
        'merchantTradeNo' => $binanceDepositTrade,
        'totalFee' => '15.00',
        'currency' => 'USDT',
        'refundInfo' => [
            'prepayId' => (string) $refundOrder['prepay_id'],
            'refundRequestId' => $secondPartialRefundId,
            'orderAmount' => '15.00',
            'refundAmount' => '3.00',
            'refundedAmount' => '8.00',
        ],
    ], JSON_UNESCAPED_SLASHES),
], JSON_UNESCAPED_SLASHES);
$secondPartialRefundStored = binance_pay_store_event(
    $db, 'CI-REFUND-CERT', $binanceDepositTrade, $secondPartialRefundId,
    'REFUND_SUCCESS', '15.00', 'USDT', $secondPartialRefundBody, 'PAY_REFUND'
);
$refundEventCountStmt = $db->prepare("SELECT COUNT(*) AS n FROM binance_pay_webhook_events WHERE merchant_trade_no=?");
$refundEventCountStmt->bind_param('s', $binanceDepositTrade);
$refundEventCountStmt->execute();
$refundEventCount = (int) $refundEventCountStmt->get_result()->fetch_assoc()['n'];
$refundEventCountStmt->close();
$refundReconciled = binance_pay_reconcile_refund_event(
    $db,
    $binanceDepositTrade,
    (string) $refundOrder['prepay_id'],
    $refundRequestId,
    '15.00',
    '5.00',
    '5.00',
    'USDT',
    'REFUND_SUCCESS'
);
$refundTotalMismatch = binance_pay_reconcile_refund_event(
    $db,
    $binanceDepositTrade,
    (string) $refundOrder['prepay_id'],
    'CI-REFUND-TOTAL-MISMATCH',
    '15.00',
    '1.00',
    '1.00',
    'USDT',
    'REFUND_SUCCESS',
    '14.99'
);
$check(
    $refundTotalMismatch === 'review_required'
        && wallet_balance($db, 910030) === 1500,
    'refund webhook totalFee mismatch is escalated without changing wallet balance'
);
$refundedOrder = binance_pay_get_local_order($db, $binanceDepositTrade);
$check(
    $refundInbox === 'stored'
        && $refundInboxRetry === 'duplicate'
        && $secondPartialRefundStored === 'stored'
        && $refundEventCount >= 2
        && $refundReconciled === 'review_required'
        && $refundedOrder['status'] === 'review_required'
        && wallet_balance($db, 910030) === 1500,
    'partial Binance refund is stored idempotently and freezes the order for manual ledger review without auto-debit'
);
// A provider refund can arrive while our local payment state is stale.
// It must still put the provider order in the admin's review_required queue.
$staleRefundTrade = 'CISTALEREFUND' . strtoupper(bin2hex(random_bytes(3)));
binance_pay_create_order_intent($db, 910031, 900, $staleRefundTrade);
$staleRefundCheckout = [
    'merchant_trade_no' => $staleRefundTrade,
    'prepay_id' => 'CIPREPAY' . strtoupper(bin2hex(random_bytes(3))),
    'checkout_url' => 'https://pay.binance.com/checkout/ci-stale-refund',
    'currency' => 'USDT',
    'amount_cents' => 900,
    'expire_time' => 1800003600000,
];
binance_pay_attach_checkout($db, $staleRefundCheckout);
$staleRefundResult = binance_pay_reconcile_refund_event(
    $db,
    $staleRefundTrade,
    $staleRefundCheckout['prepay_id'],
    'CI-STALE-REFUND',
    '9.00',
    '2.00',
    '2.00',
    'USDT',
    'REFUND_SUCCESS',
    '9.00'
);
$staleRefundOrder = binance_pay_get_local_order($db, $staleRefundTrade);
$staleRefundQueue = wallet_binance_review_orders($db, 100);
$staleRefundVisible = count(array_filter(
    $staleRefundQueue,
    static fn(array $row): bool => $row['merchant_trade_no'] === $staleRefundTrade
)) === 1;
$check(
    $staleRefundResult === 'review_required'
        && $staleRefundOrder['status'] === 'review_required'
        && $staleRefundVisible
        && wallet_balance($db, 910031) === 0,
    'successful refund on a stale checkout state is visible in admin review without wallet mutation'
);
$staleRefundCleanup = $db->prepare('DELETE FROM binance_pay_orders WHERE merchant_trade_no=?');
$staleRefundCleanup->bind_param('s', $staleRefundTrade);
$staleRefundCleanup->execute();
$staleRefundCleanup->close();

$invalidRefundRejected = false;
try {
    binance_pay_reconcile_refund_event(
        $db, $binanceDepositTrade, (string) $refundOrder['prepay_id'],
        'CI-INVALID-REFUND', '15.00', '16.00', '16.00', 'USDT', 'REFUND_SUCCESS'
    );
} catch (DomainException $e) {
    $invalidRefundRejected = true;
}
$check($invalidRefundRejected, 'refund amount above original order amount is rejected');
$rejectedRefundId = 'CIPREPAY' . strtoupper(bin2hex(random_bytes(4)));
$rejectedRefundBody = json_encode([
    'bizType' => 'PAY_REFUND',
    'bizIdStr' => $rejectedRefundId,
    'bizStatus' => 'REFUND_REJECTED',
    'data' => json_encode([
        'merchantTradeNo' => $binanceDepositTrade,
        'totalFee' => '15.00',
        'currency' => 'USDT',
    ], JSON_UNESCAPED_SLASHES),
], JSON_UNESCAPED_SLASHES);
$rejectedRefundStored = binance_pay_store_event(
    $db, 'CI-REFUND-CERT', $binanceDepositTrade, $rejectedRefundId,
    'REFUND_REJECTED', '15.00', 'USDT', $rejectedRefundBody, 'PAY_REFUND'
);
$rejectedRefundRetry = binance_pay_store_event(
    $db, 'CI-REFUND-CERT-ROTATED', $binanceDepositTrade, $rejectedRefundId,
    'REFUND_REJECTED', '15.00', 'USDT', $rejectedRefundBody, 'PAY_REFUND'
);
$check(
    $rejectedRefundStored === 'stored' && $rejectedRefundRetry === 'duplicate',
    'Binance REFUND_REJECTED notification without optional refundInfo is stored idempotently'
);
$refundEventCleanup = $db->prepare('DELETE FROM binance_pay_webhook_events WHERE merchant_trade_no=?');
$refundEventCleanup->bind_param('s', $binanceDepositTrade);
$refundEventCleanup->execute();
$refundEventCleanup->close();
$binanceDepositCleanup = $db->prepare('DELETE FROM binance_pay_orders WHERE merchant_trade_no=?');
$binanceDepositCleanup->bind_param('s', $binanceDepositTrade);
$binanceDepositCleanup->execute();
$binanceDepositCleanup->close();
$binanceLedgerCleanup = $db->prepare('DELETE FROM wallet_ledger WHERE user_id=?');
$binanceCleanupUser = '910030';
$binanceLedgerCleanup->bind_param('s', $binanceCleanupUser);
$binanceLedgerCleanup->execute();
$binanceLedgerCleanup->close();
$binanceDepositCleanup = $db->prepare('DELETE FROM wallet_deposits WHERE id=?');
$binanceDepositCleanup->bind_param('i', $binanceDepositId);
$binanceDepositCleanup->execute();
$binanceDepositCleanup->close();
$binanceAccountCleanup = $db->prepare('DELETE FROM wallet_accounts WHERE user_id=?');
$binanceAccountCleanup->bind_param('s', $binanceCleanupUser);
$binanceAccountCleanup->execute();
$binanceAccountCleanup->close();

$method = 'test_usdt';
$account = 'TEST-ONLY-DO-NOT-USE';
$label = 'Test USDT';
$stmt = $db->prepare("INSERT INTO wallet_payment_methods (method_key,label,account_info,instructions,enabled) VALUES (?,?,?,'CI only',1) ON DUPLICATE KEY UPDATE account_info=VALUES(account_info),enabled=1");
$stmt->bind_param('sss', $method, $label, $account);
$stmt->execute();
$stmt->close();

$overpaymentRejected = false;
try {
    wallet_create_deposit(
        $db,
        910009,
        500,
        $method,
        'CI-OVERPAY-' . strtoupper(bin2hex(random_bytes(6))),
        'test-proof-overpay',
        'wallet-deposit:910009:' . bin2hex(random_bytes(16)),
        501,
        true
    );
} catch (InvalidArgumentException $e) {
    $overpaymentRejected = true;
}
$check($overpaymentRejected, 'deposit cannot claim an actual transfer greater than the requested amount');

$nonce1 = bin2hex(random_bytes(16));
$reference1 = 'CI-' . strtoupper(bin2hex(random_bytes(8)));
$deposit1 = wallet_create_deposit($db, 910001, 1250, $method, $reference1, 'test-proof-1', 'wallet-deposit:910001:' . $nonce1, 1250, true);
$check(wallet_balance($db, 910001) === 0, 'creating a deposit does not credit the wallet');

$depositRetry = wallet_create_deposit($db, 910001, 1250, $method, $reference1, 'test-proof-1', 'wallet-deposit:910001:' . $nonce1, 1250, true);
$check($depositRetry === $deposit1, 'exact deposit retry returns the original request');
$depositRows = $db->prepare("SELECT COUNT(*) AS n FROM wallet_deposits WHERE idempotency_key=?");
$depositKey = 'wallet-deposit:910001:' . $nonce1;
$depositRows->bind_param('s', $depositKey);
$depositRows->execute();
$depositRow = $depositRows->get_result()->fetch_assoc();
$depositRows->close();
$check((int) $depositRow['n'] === 1, 'exact deposit retry does not create a second request');

$credit = wallet_approve_deposit($db, $deposit1, 900001);
$check(empty($credit['duplicate']), 'first approval is not a duplicate');
$check(wallet_balance($db, 910001) === 1250, 'first approval credits exact transferred amount');
$again = wallet_approve_deposit($db, $deposit1, 900002);
$check(!empty($again['duplicate']), 'second admin approval is idempotent');
$check(wallet_balance($db, 910001) === 1250, 'second approval does not credit twice');
$ledger = $db->query("SELECT COUNT(*) AS n FROM wallet_ledger WHERE idempotency_key='deposit:" . $deposit1 . "'")->fetch_assoc();
$check((int) $ledger['n'] === 1, 'approval creates exactly one ledger entry');
$approvedAudit = $db->query("SELECT status,reviewed_by,reviewed_at FROM wallet_deposits WHERE id=" . (int) $deposit1)->fetch_assoc();
$check($approvedAudit && $approvedAudit['status'] === 'approved'
    && (int) $approvedAudit['reviewed_by'] === 900001
    && !empty($approvedAudit['reviewed_at'])
    && strtotime((string) $approvedAudit['reviewed_at']) !== false,
    'approval records the original approving admin and a valid review timestamp; duplicate approval cannot overwrite them');

$duplicateRejected = false;
try {
    wallet_create_deposit($db, 910002, 500, $method, strtolower($reference1), 'test-proof-duplicate', 'wallet-deposit:910002:' . bin2hex(random_bytes(16)), 500, true);
} catch (DomainException $e) {
    $duplicateRejected = true;
}
$check($duplicateRejected, 'same payment reference cannot be reused with different casing');

$nonce2 = bin2hex(random_bytes(16));
$deposit2 = wallet_create_deposit($db, 910003, 700, $method, 'CI-' . strtoupper(bin2hex(random_bytes(8))), 'test-proof-2', 'wallet-deposit:910003:' . $nonce2, 700, true);
$invalidRejectActorRejected = false;
try {
    wallet_reject_deposit($db, $deposit2, 0);
} catch (InvalidArgumentException $e) {
    $invalidRejectActorRejected = true;
}
$deposit2BeforeReject = $db->query("SELECT status FROM wallet_deposits WHERE id=" . (int) $deposit2)->fetch_assoc();
$check($invalidRejectActorRejected && $deposit2BeforeReject && $deposit2BeforeReject['status'] === 'pending',
    'wallet deposit rejection requires a positive admin actor and leaves the request untouched');

wallet_reject_deposit($db, $deposit2, 900001);
$check(wallet_balance($db, 910003) === 0, 'rejected deposit does not credit wallet');
$rejectThenApprove = false;
try {
    wallet_approve_deposit($db, $deposit2, 900001);
} catch (DomainException $e) {
    $rejectThenApprove = true;
}
$check($rejectThenApprove, 'rejected deposit cannot subsequently be approved');
$duplicateRejectBlocked = false;
try {
    wallet_reject_deposit($db, $deposit2, 900002);
} catch (DomainException $e) {
    $duplicateRejectBlocked = true;
}
$deposit2AfterDuplicateReject = $db->query("SELECT status,reviewed_by,reviewed_at FROM wallet_deposits WHERE id=" . (int) $deposit2)->fetch_assoc();
$check($duplicateRejectBlocked && $deposit2AfterDuplicateReject
    && $deposit2AfterDuplicateReject['status'] === 'rejected'
    && (int) $deposit2AfterDuplicateReject['reviewed_by'] === 900001
    && !empty($deposit2AfterDuplicateReject['reviewed_at'])
    && strtotime((string) $deposit2AfterDuplicateReject['reviewed_at']) !== false
    && wallet_balance($db, 910003) === 0,
    'rejection records the original rejecting admin and a valid review timestamp; duplicate rejection cannot overwrite them or credit the wallet');

// Service-level price must never be copied to every package in a multi-offer service.
$multiService = $db->prepare("INSERT INTO store_services (category_id,name,provider,provider_service_id,active) VALUES (1,?,'manual',NULL,0)");
$multiName = 'CI Multi Offer ' . bin2hex(random_bytes(4));
$multiService->bind_param('s', $multiName);
$multiService->execute();
$multiServiceId = (int) $multiService->insert_id;
$multiService->close();
$multiOffer = $db->prepare("INSERT INTO store_offers (service_id,name,qty,price_points,active) VALUES (?, ?, 1, 0, 0)");
$multiOfferNameA = 'CI package A';
$multiOfferNameB = 'CI package B';
$multiOffer->bind_param('is', $multiServiceId, $multiOfferNameA);
$multiOffer->execute();
$multiOfferA = (int) $multiOffer->insert_id;
$multiOffer->bind_param('is', $multiServiceId, $multiOfferNameB);
$multiOffer->execute();
$multiOfferB = (int) $multiOffer->insert_id;
$multiOffer->close();
store_set_service_price_usd($db, $multiServiceId, 250);
$multiPriceCount = $db->prepare("SELECT COUNT(*) AS c FROM store_offers WHERE service_id=? AND price_usd_cents>0");
$multiPriceCount->bind_param('i', $multiServiceId);
$multiPriceCount->execute();
$multiPriceRow = $multiPriceCount->get_result()->fetch_assoc();
$multiPriceCount->close();
$check((int) $multiPriceRow['c'] === 0,
    'setting a service price does not copy one price across multiple offers');

$singleService = $db->prepare("INSERT INTO store_services (category_id,name,provider,provider_service_id,active) VALUES (1,?,'manual',NULL,0)");
$singleName = 'CI Single Offer ' . bin2hex(random_bytes(4));
$singleService->bind_param('s', $singleName);
$singleService->execute();
$singleServiceId = (int) $singleService->insert_id;
$singleService->close();
$singleOffer = $db->prepare("INSERT INTO store_offers (service_id,name,qty,price_points,active) VALUES (?, 'CI default package', 1, 0, 0)");
$singleOffer->bind_param('i', $singleServiceId);
$singleOffer->execute();
$singleOfferId = (int) $singleOffer->insert_id;
$singleOffer->close();
store_set_service_price_usd($db, $singleServiceId, 375);
$singlePrice = $db->prepare("SELECT price_usd_cents FROM store_offers WHERE id=?");
$singlePrice->bind_param('i', $singleOfferId);
$singlePrice->execute();
$singlePriceRow = $singlePrice->get_result()->fetch_assoc();
$singlePrice->close();
$check((int) $singlePriceRow['price_usd_cents'] === 375,
    'a single default offer can safely inherit its service price');
$db->query("DELETE FROM store_offers WHERE id IN (" . (int) $multiOfferA . "," . (int) $multiOfferB . "," . (int) $singleOfferId . ")");
$db->query("DELETE FROM store_services WHERE id IN (" . (int) $multiServiceId . "," . (int) $singleServiceId . ")");

$storeOrderId = 0;
$storeUserId = 910001;
$debitKey = 'store-order:ci-' . bin2hex(random_bytes(12));
$db->begin_transaction();
try {
    $serviceId = 990001;
    $offerId = 990001;
    $amountUsd = 500;
    $insertOrder = $db->prepare("INSERT INTO store_orders (user_id,service_id,offer_id,service_name,offer_name,qty,amount_points,amount_usd_cents,wallet_ledger_key,status) VALUES (?, ?, ?, 'CI Test Product', 'CI Test Offer', 1, 0, ?, ?, 'pending')");
    $insertOrder->bind_param('iiiis', $storeUserId, $serviceId, $offerId, $amountUsd, $debitKey);
    if (!$insertOrder->execute()) throw new RuntimeException('Could not create isolated CI store order.');
    $storeOrderId = (int) $insertOrder->insert_id;
    $insertOrder->close();
    wallet_apply_in_transaction($db, $storeUserId, $amountUsd, 'debit', $debitKey, 'store_order', (string) $storeOrderId, 'CI test purchase');
    $db->commit();
} catch (Throwable $e) {
    $db->rollback();
    throw $e;
}
$check(wallet_balance($db, $storeUserId) === 750, 'store purchase debits wallet atomically once');
$debitCount = $db->prepare("SELECT COUNT(*) AS n FROM wallet_ledger WHERE idempotency_key=?");
$debitCount->bind_param('s', $debitKey);
$debitCount->execute();
$debitRow = $debitCount->get_result()->fetch_assoc();
$debitCount->close();
$check((int) $debitRow['n'] === 1, 'store purchase creates exactly one debit ledger entry');

// Replaying an old key after a later wallet movement must return the live balance.
$replayUserId = 910064;
wallet_change($db, $replayUserId, 1000, 'credit', 'ci-replay-seed-' . bin2hex(random_bytes(8)), 'ci_test', 'replay', 'CI replay seed');
$replayKey = 'ci-replay-debit-' . bin2hex(random_bytes(8));
wallet_change($db, $replayUserId, 200, 'debit', $replayKey, 'ci_test', 'replay', 'CI original debit');
wallet_change($db, $replayUserId, 300, 'credit', 'ci-replay-credit-' . bin2hex(random_bytes(8)), 'ci_test', 'replay', 'CI later credit');
$replayedOldEntry = wallet_change($db, $replayUserId, 200, 'debit', $replayKey, 'ci_test', 'replay', 'CI replay debit');
$check(!empty($replayedOldEntry['duplicate']) && $replayedOldEntry['balance_cents'] === 1100
    && wallet_balance($db, $replayUserId) === 1100,
    'replaying an old wallet key returns the current balance after later movements');

$duplicateDebit = wallet_change(
    $db, $storeUserId, 500, 'debit', $debitKey, 'store_order', (string) $storeOrderId, 'duplicate CI purchase'
);
$check(!empty($duplicateDebit['duplicate']) && wallet_balance($db, $storeUserId) === 750,
    'replaying the same store debit key does not debit the USD wallet twice');
$mismatchedDebitRejected = false;
try {
    wallet_change($db, $storeUserId, 501, 'debit', $debitKey, 'store_order', (string) $storeOrderId, 'mismatched CI replay');
} catch (RuntimeException $e) {
    $mismatchedDebitRejected = true;
}
$check($mismatchedDebitRejected && wallet_balance($db, $storeUserId) === 750,
    'reusing a store debit key with a different amount is rejected without changing balance');

$reconciliationBefore = wallet_reconciliation_report($db, 50);
$check(isset($reconciliationBefore['accounts_checked'], $reconciliationBefore['chain_mismatches'])
    && $reconciliationBefore['accounts_checked'] > 0,
    'wallet reconciliation report reads account and ledger state');

$reconcileUserId = 910065;
wallet_change($db, $reconcileUserId, 500, 'credit', 'ci-reconcile-' . bin2hex(random_bytes(8)), 'ci_test', 'reconcile', 'CI reconciliation fixture');
$corruptBalance = $db->prepare("UPDATE wallet_accounts SET balance_cents=400 WHERE user_id=?");
$corruptBalance->bind_param('i', $reconcileUserId);
$corruptBalance->execute();
$corruptBalance->close();
$reconciliationMismatch = wallet_reconciliation_report($db, 50);
$reconcileStillCorrupt = wallet_balance($db, $reconcileUserId) === 400;
$check($reconciliationMismatch['current_balance_mismatches'] >= 1 && $reconcileStillCorrupt,
    'wallet reconciliation detects balance mismatch without modifying account balances');
$inferredOpening = false;
foreach ($reconciliationMismatch['inferred_opening_balances'] as $opening) {
    if ((int) $opening['user_id'] === $reconcileUserId && (int) $opening['balance_cents'] === 0) {
        $inferredOpening = true;
        break;
    }
}
$check($inferredOpening, 'wallet reconciliation reports inferred opening balance without assuming historical opening funds');

$corruptLedger = $db->prepare("UPDATE wallet_ledger SET entry_type='invalid_ci_type' WHERE user_id=?");
$corruptLedger->bind_param('i', $reconcileUserId);
$corruptLedger->execute();
$corruptLedger->close();
$invalidLedgerReport = wallet_reconciliation_report($db, 50);
$check($invalidLedgerReport['invalid_ledger_entries'] >= 1,
    'wallet reconciliation flags malformed ledger entry types');
$restoreLedger = $db->prepare("UPDATE wallet_ledger SET entry_type='credit' WHERE user_id=?");
$restoreLedger->bind_param('i', $reconcileUserId);
$restoreLedger->execute();
$restoreLedger->close();

$restoreBalance = $db->prepare("UPDATE wallet_accounts SET balance_cents=500 WHERE user_id=?");
$restoreBalance->bind_param('i', $reconcileUserId);
$restoreBalance->execute();
$restoreBalance->close();

$insufficientRejected = false;
try {
    wallet_change($db, $storeUserId, 100000, 'debit', 'ci-insufficient-' . bin2hex(random_bytes(8)), 'store_order', 'ci-insufficient');
} catch (DomainException $e) {
    $insufficientRejected = true;
}
$check($insufficientRejected && wallet_balance($db, $storeUserId) === 750, 'insufficient funds leave wallet unchanged');

$refund = wallet_refund_store_order($db, $storeOrderId, 900001, 'CI test provider rejection');
$check(empty($refund['duplicate']), 'first store refund is applied');
$check(wallet_balance($db, $storeUserId) === 1250, 'provider rejection restores exact purchase amount');
$refundAgain = wallet_refund_store_order($db, $storeOrderId, 900002, 'CI duplicate refund');
$check(!empty($refundAgain['duplicate']), 'repeated store refund is idempotent');
$check(wallet_balance($db, $storeUserId) === 1250, 'repeated refund does not credit wallet twice');
$refundCount = $db->prepare("SELECT COUNT(*) AS n FROM wallet_ledger WHERE idempotency_key=?");
$refundKey = 'store-order-refund:' . $storeOrderId;
$refundCount->bind_param('s', $refundKey);
$refundCount->execute();
$refundRow = $refundCount->get_result()->fetch_assoc();
$refundCount->close();
$check((int) $refundRow['n'] === 1, 'store refund creates exactly one refund ledger entry');

$completedRefundKey = 'store-order:ci-completed-refund-' . bin2hex(random_bytes(8));
$completedRefundInsert = $db->prepare("INSERT INTO store_orders (user_id,service_id,offer_id,service_name,offer_name,qty,amount_points,amount_usd_cents,wallet_ledger_key,status) VALUES (?, 990003, 990003, 'CI Completed Product', 'CI Completed Offer', 1, 0, 500, ?, 'completed')");
$completedRefundInsert->bind_param('is', $storeUserId, $completedRefundKey);
if (!$completedRefundInsert->execute()) throw new RuntimeException('Could not create completed CI store order.');
$completedRefundOrderId = (int) $completedRefundInsert->insert_id;
$completedRefundInsert->close();
$completedRefund = wallet_refund_store_order($db, $completedRefundOrderId, 900001, 'CI must not refund completed order');
$completedRefundState = $db->prepare("SELECT status FROM store_orders WHERE id=?");
$completedRefundState->bind_param('i', $completedRefundOrderId);
$completedRefundState->execute();
$completedRefundRow = $completedRefundState->get_result()->fetch_assoc();
$completedRefundState->close();
$check(!empty($completedRefund['duplicate'])
    && $completedRefundRow && $completedRefundRow['status'] === 'completed'
    && wallet_balance($db, $storeUserId) === 1250,
    'manual or repeated refund cannot credit wallet or alter a completed order');

$unverifiedOrderId = 0;
$unverifiedKey = 'store-order:ci-unverified-' . bin2hex(random_bytes(8));
$insertUnverified = $db->prepare("INSERT INTO store_orders (user_id,service_id,offer_id,service_name,offer_name,qty,amount_points,amount_usd_cents,wallet_ledger_key,status) VALUES (?, ?, ?, 'CI Unverified Product', 'CI Unverified Offer', 1, 0, 300, ?, 'review')");
$unverifiedService = 990002;
$unverifiedOffer = 990002;
$insertUnverified->bind_param('iiis', $storeUserId, $unverifiedService, $unverifiedOffer, $unverifiedKey);
if (!$insertUnverified->execute()) throw new RuntimeException('Could not create unverified CI order.');
$unverifiedOrderId = (int) $insertUnverified->insert_id;
$insertUnverified->close();
$unverifiedRejected = false;
try {
    wallet_refund_store_order($db, $unverifiedOrderId, 900001, 'CI must reject missing debit');
} catch (DomainException $e) {
    $unverifiedRejected = true;
}
$check($unverifiedRejected, 'refund rejects an order without a matching original debit');
$check(wallet_balance($db, $storeUserId) === 1250, 'unverified refund leaves wallet unchanged');

// OneClickDZ provider refunds and order status must commit or roll back together.
$internetRefundRef = 'CI-INTERNET-' . strtoupper(bin2hex(random_bytes(5)));
$mobileRefundRef = 'CI-MOBILE-' . strtoupper(bin2hex(random_bytes(5)));
$fulfilledMobileRef = 'CI-MOBILE-DONE-' . strtoupper(bin2hex(random_bytes(4)));
oneclickdz_order_record($db, 930070, 'internet', $internetRefundRef, 'CI-PROVIDER-INET', 'PENDING', 50000, 400, 'CI ADSL');
oneclickdz_order_record($db, 930071, 'mobile', $mobileRefundRef, 'CI-PROVIDER-MOB', 'PENDING', 62500, 500, 'CI MOBILIS');
oneclickdz_order_record($db, 930073, 'mobile', $fulfilledMobileRef, 'CI-PROVIDER-DONE', 'FULFILLED', 25000, 200, 'CI Ooredoo');

$internetRefundState = oneclickdz_internet_apply_status($db, 930070, $internetRefundRef, 'REFUNDED', 'CI-PROVIDER-INET');
$internetRefundRetry = oneclickdz_internet_apply_status($db, 930070, $internetRefundRef, 'REFUNDED', 'CI-PROVIDER-INET');
$internetLedgerKey = 'ocdz-internet-refund:' . substr(hash('sha256', $internetRefundRef), 0, 48);
$internetLedgerStmt = $db->prepare("SELECT COUNT(*) AS n FROM wallet_ledger WHERE idempotency_key=?");
$internetLedgerStmt->bind_param('s', $internetLedgerKey);
$internetLedgerStmt->execute();
$internetLedgerCount = (int) $internetLedgerStmt->get_result()->fetch_assoc()['n'];
$internetLedgerStmt->close();
$internetOrder = oneclickdz_order_find($db, 930070, $internetRefundRef);
$check($internetRefundState === 'REFUNDED' && $internetRefundRetry === 'REFUNDED'
    && $internetOrder && $internetOrder['status'] === 'REFUNDED'
    && wallet_balance($db, 930070) === 400
    && $internetLedgerCount === 1,
    'internet provider refund and REFUNDED order state commit atomically and remain idempotent');

$mobileRefundState = oneclickdz_mobile_apply_status($db, 930071, $mobileRefundRef, 'REFUNDED', 'CI-PROVIDER-MOB');
$mobileRefundRetry = oneclickdz_mobile_apply_status($db, 930071, $mobileRefundRef, 'REFUNDED', 'CI-PROVIDER-MOB');
$mobileLedgerKey = 'ocdz-mobile-refund:' . substr(hash('sha256', $mobileRefundRef), 0, 48);
$mobileLedgerStmt = $db->prepare("SELECT COUNT(*) AS n FROM wallet_ledger WHERE idempotency_key=?");
$mobileLedgerStmt->bind_param('s', $mobileLedgerKey);
$mobileLedgerStmt->execute();
$mobileLedgerCount = (int) $mobileLedgerStmt->get_result()->fetch_assoc()['n'];
$mobileOrder = oneclickdz_order_find($db, 930071, $mobileRefundRef);
$mobileRefundDiagnostics = [
    'first_state' => $mobileRefundState,
    'retry_state' => $mobileRefundRetry,
    'order_status' => $mobileOrder['status'] ?? null,
    'balance' => wallet_balance($db, 930071),
    'ledger_count' => $mobileLedgerCount,
];
$check($mobileRefundState === 'REFUNDED' && $mobileRefundRetry === 'REFUNDED'
    && $mobileOrder && $mobileOrder['status'] === 'REFUNDED'
    && wallet_balance($db, 930071) === 500
    && $mobileLedgerCount === 1,
    'mobile provider refund and REFUNDED order state commit atomically and remain idempotent: ' . json_encode($mobileRefundDiagnostics));

$fulfilledMobileResult = oneclickdz_mobile_apply_status($db, 930073, $fulfilledMobileRef, 'REFUNDED');
$check($fulfilledMobileResult === 'FULFILLED'
    && wallet_balance($db, 930073) === 0
    && oneclickdz_order_find($db, 930073, $fulfilledMobileRef)['status'] === 'FULFILLED',
    'mobile order already fulfilled cannot be refunded by a later stale provider status');

// When invoked from the webhook's existing transaction, the helper must not commit it.
$outerTransactionRef = 'CI-INTERNET-OUTER-' . strtoupper(bin2hex(random_bytes(4)));
oneclickdz_order_record($db, 930074, 'internet', $outerTransactionRef, 'CI-PROVIDER-OUTER', 'PENDING', 30000, 250, 'CI outer transaction');
$db->begin_transaction();
$outerTransactionState = oneclickdz_internet_apply_status($db, 930074, $outerTransactionRef, 'REFUNDED', null, false);
$outerTransactionVisible = $outerTransactionState === 'REFUNDED'
    && wallet_balance($db, 930074) === 250
    && oneclickdz_order_find($db, 930074, $outerTransactionRef)['status'] === 'REFUNDED';
$db->rollback();
$outerTransactionRolledBack = wallet_balance($db, 930074) === 0
    && oneclickdz_order_find($db, 930074, $outerTransactionRef)['status'] === 'PENDING';
$check($outerTransactionVisible && $outerTransactionRolledBack,
    'OneClickDZ refund participates in an existing webhook transaction and rolls back with its caller');

// A conflicting pre-existing idempotency key must roll back the status transition too.
$rollbackRef = 'CI-INTERNET-ROLLBACK-' . strtoupper(bin2hex(random_bytes(4)));
$rollbackKey = 'ocdz-internet-refund:' . substr(hash('sha256', $rollbackRef), 0, 48);
oneclickdz_order_record($db, 930072, 'internet', $rollbackRef, 'CI-PROVIDER-ROLLBACK', 'PENDING', 50000, 450, 'CI rollback');
wallet_change($db, 930072, 100, 'refund', $rollbackKey, 'oneclickdz_internet', $rollbackRef, 'CI conflicting key');
$refundConflictRejected = false;
try {
    oneclickdz_internet_apply_status($db, 930072, $rollbackRef, 'REFUNDED');
} catch (RuntimeException $e) {
    $refundConflictRejected = true;
}
$rollbackOrder = oneclickdz_order_find($db, 930072, $rollbackRef);
$check($refundConflictRejected && $rollbackOrder && $rollbackOrder['status'] === 'PENDING'
    && wallet_balance($db, 930072) === 100,
    'failed OneClickDZ refund ledger validation rolls back the provider order status transition');

$db->begin_transaction();
try {
    if ($completedRefundOrderId > 0) {
        $cleanup = $db->prepare("DELETE FROM store_orders WHERE id=?");
        $cleanup->bind_param('i', $completedRefundOrderId);
        $cleanup->execute();
        $cleanup->close();
    }
    if ($unverifiedOrderId > 0) {
        $cleanup = $db->prepare("DELETE FROM store_orders WHERE id=?");
        $cleanup->bind_param('i', $unverifiedOrderId);
        $cleanup->execute();
        $cleanup->close();
    }
    if ($storeOrderId > 0) {
        $cleanup = $db->prepare("DELETE FROM wallet_ledger WHERE source_type IN ('store_order','store_order_refund') AND source_ref=?");
        $orderIdString = (string) $storeOrderId;
        $cleanup->bind_param('s', $orderIdString);
        $cleanup->execute();
        $cleanup->close();
        $cleanup = $db->prepare("DELETE FROM store_orders WHERE id=?");
        $cleanup->bind_param('i', $storeOrderId);
        $cleanup->execute();
        $cleanup->close();
    }
    $ids = [$deposit1, $deposit2];
    foreach ($ids as $id) {
        $idString = (string) $id;
        $cleanup = $db->prepare("DELETE FROM wallet_ledger WHERE source_type='deposit' AND source_ref=?");
        $cleanup->bind_param('s', $idString);
        $cleanup->execute();
        $cleanup->close();
        $cleanup = $db->prepare("DELETE FROM wallet_deposits WHERE id=?");
        $cleanup->bind_param('s', $idString);
        $cleanup->execute();
        $cleanup->close();
    }
    foreach ([910001, 910003, 930070, 930071, 930072, 930073, 930074] as $uid) {
        $uidString = (string) $uid;
        $cleanup = $db->prepare("DELETE FROM wallet_accounts WHERE user_id=?");
        $cleanup->bind_param('s', $uidString);
        $cleanup->execute();
        $cleanup->close();
    }
    $db->query("DELETE FROM oneclickdz_orders WHERE user_id BETWEEN 930070 AND 930074");
    $db->query("DELETE FROM wallet_deposit_reference_guard WHERE method_key='test_usdt'");
    $db->query("DELETE FROM wallet_payment_methods WHERE method_key='test_usdt'");
    $db->commit();
} catch (Throwable $e) {
    $db->rollback();
    throw $e;
}

echo "OK: {$passed} MySQL wallet integration checks passed.\\n";
