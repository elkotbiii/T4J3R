<?php
declare(strict_types=1);

require_once __DIR__ . '/../wallet.php';

$depositId = (int) ($argv[1] ?? 0);
$adminId = (int) ($argv[2] ?? 0);
$host = getenv('WALLET_TEST_DB_HOST') ?: '127.0.0.1';
$user = getenv('WALLET_TEST_DB_USER') ?: 'root';
$pass = getenv('WALLET_TEST_DB_PASSWORD') ?: '';
$name = getenv('WALLET_TEST_DB_NAME') ?: 'kilwa_wallet_test';
$port = (int) (getenv('WALLET_TEST_DB_PORT') ?: 3306);

try {
    if ($depositId <= 0 || $adminId <= 0 || $name !== 'kilwa_wallet_test'
        || !in_array($host, ['127.0.0.1', 'localhost'], true)) {
        throw new RuntimeException('Unsafe or invalid concurrency-test arguments.');
    }
    $db = new mysqli($host, $user, $pass, $name, $port);
    $db->set_charset('utf8mb4');

    // Parent releases both workers only after both independent DB connections
    // have started. The two approvals then contend on the same InnoDB row lock.
    $gate = fgets(STDIN);
    if (trim((string) $gate) !== 'GO') {
        throw new RuntimeException('Concurrency worker did not receive its start signal.');
    }

    $action = (string) ($argv[3] ?? 'approve');
    $duplicate = false;
    $balanceCents = -1;
    try {
        if ($action === 'reject') {
            wallet_reject_deposit($db, $depositId, $adminId);
            $outcome = 'rejected';
        } elseif ($action === 'approve') {
            $result = wallet_approve_deposit($db, $depositId, $adminId);
            $duplicate = (bool) ($result['duplicate'] ?? false);
            $balanceCents = (int) ($result['balance_cents'] ?? -1);
            $outcome = $duplicate ? 'duplicate' : 'approved';
        } else {
            throw new RuntimeException('Unsupported concurrency worker action.');
        }
    } catch (DomainException $e) {
        $outcome = 'blocked';
    }
    echo json_encode(['ok' => true, 'outcome' => $outcome, 'duplicate' => $duplicate, 'balance_cents' => $balanceCents], JSON_UNESCAPED_SLASHES) . PHP_EOL;
    $db->close();
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
