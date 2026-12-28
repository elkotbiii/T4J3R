<?php
// End-to-end Chargily webhook verification and exactly-once wallet credit test.
// Uses only a local fake API and the disposable CI MySQL database.
putenv('CHARGLILY_SECRET_KEY=ci-chargily-secret');
putenv('CHARGLILY_PUBLIC_KEY=ci-chargily-public');
putenv('CHARGLILY_BASE_URL=http://127.0.0.1:8766/api/v2');
putenv('CHARGLILY_MODE=test');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../wallet.php';

$host = getenv('WALLET_TEST_DB_HOST') ?: '127.0.0.1';
$user = getenv('WALLET_TEST_DB_USER') ?: 'root';
$pass = getenv('WALLET_TEST_DB_PASSWORD') ?: '';
$name = getenv('WALLET_TEST_DB_NAME') ?: 'kilwa_wallet_test';
$port = (int) (getenv('WALLET_TEST_DB_PORT') ?: 3306);
if ($name !== 'kilwa_wallet_test' || !in_array($host, ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('Refusing to run Chargily webhook integration test outside the disposable local CI database.');
}
$db = new mysqli($host, $user, $pass, $name, $port);
$db->set_charset('utf8mb4');
wallet_bootstrap($db);

$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    $checks++;
};
$users = [910051, 910052];
try {
    $db->query('DELETE FROM wallet_ledger WHERE user_id IN (910051,910052)');
    $db->query('DELETE FROM wallet_accounts WHERE user_id IN (910051,910052)');
    $db->query('DELETE FROM wallet_chargily_checkouts WHERE user_id IN (910051,910052)');

    $paidOrder = 'KILWA-910051-abcdef123456';
    wallet_chargily_checkout_intent_create($db, 910051, $paidOrder, 500, 200, 'cib');
    wallet_chargily_checkout_attach($db, $paidOrder, 'ci-checkout-paid-123');

    $event = json_encode([
        'id' => 'ci-event-paid-1',
        'type' => 'checkout.paid',
        'data' => ['id' => 'ci-checkout-paid-123', 'status' => 'paid'],
    ], JSON_UNESCAPED_SLASHES);
    $signature = hash_hmac('sha256', $event, (string) CHARGLILY_SECRET_KEY);
    $first = wallet_chargily_handle_webhook($db, $event, $signature);
    $check(!empty($first['ok']) && !empty($first['credited']) && empty($first['duplicate']), 'signed paid checkout credits wallet');
    $check((int) ($first['amount_cents'] ?? 0) === 200, 'credit uses the locally stored USD amount, not webhook-supplied data');

    $balance = $db->query('SELECT balance_cents FROM wallet_accounts WHERE user_id=910051')->fetch_assoc();
    $check((int) ($balance['balance_cents'] ?? 0) === 200, 'wallet balance is credited exactly once');
    $ledger = $db->query("SELECT COUNT(*) AS n FROM wallet_ledger WHERE user_id=910051 AND idempotency_key='chargily-checkout:ci-checkout-paid-123'")->fetch_assoc();
    $check((int) ($ledger['n'] ?? 0) === 1, 'one idempotent ledger entry is created');

    $duplicate = wallet_chargily_handle_webhook($db, $event, $signature);
    $check(!empty($duplicate['ok']) && !empty($duplicate['duplicate']), 'duplicate paid webhook is safely acknowledged');
    $balance = $db->query('SELECT balance_cents FROM wallet_accounts WHERE user_id=910051')->fetch_assoc();
    $check((int) ($balance['balance_cents'] ?? 0) === 200, 'duplicate webhook does not add balance again');

    $badSignature = wallet_chargily_handle_webhook($db, $event, 'invalid-signature');
    $check(empty($badSignature['ok']) && (int) ($badSignature['http_code'] ?? 0) === 403, 'invalid HMAC signature is rejected');

    $mismatchOrder = 'KILWA-910052-abcdef123456';
    wallet_chargily_checkout_intent_create($db, 910052, $mismatchOrder, 500, 200, 'cib');
    wallet_chargily_checkout_attach($db, $mismatchOrder, 'ci-checkout-mismatch');
    $mismatchEvent = json_encode([
        'id' => 'ci-event-mismatch-1',
        'type' => 'checkout.paid',
        'data' => ['id' => 'ci-checkout-mismatch', 'status' => 'paid'],
    ], JSON_UNESCAPED_SLASHES);
    $mismatchSignature = hash_hmac('sha256', $mismatchEvent, (string) CHARGLILY_SECRET_KEY);
    $mismatch = wallet_chargily_handle_webhook($db, $mismatchEvent, $mismatchSignature);
    $check(!empty($mismatch['ok']) && empty($mismatch['credited']) && !empty($mismatch['rejected']), 'remote amount mismatch is rejected');
    $noCredit = $db->query('SELECT balance_cents FROM wallet_accounts WHERE user_id=910052')->fetch_assoc();
    $check((int) ($noCredit['balance_cents'] ?? 0) === 0, 'mismatched amount never credits wallet');

    echo "OK: {$checks} Chargily webhook integration checks passed.\n";
} finally {
    $db->query('DELETE FROM wallet_ledger WHERE user_id IN (910051,910052)');
    $db->query('DELETE FROM wallet_accounts WHERE user_id IN (910051,910052)');
    $db->query('DELETE FROM wallet_chargily_checkouts WHERE user_id IN (910051,910052)');
    $db->close();
}
