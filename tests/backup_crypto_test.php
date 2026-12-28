<?php
require_once __DIR__ . '/../backup_crypto.php';

function backup_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$key = 'test-backup-key-with-at-least-32-bytes-123456';
$plain = json_encode([
    'metadata' => ['bot_id' => 'test-bot'],
    'rshq_data' => [['key' => 'mode', 'value' => 'active']],
], JSON_THROW_ON_ERROR);

$encrypted = encrypt_backup_data($plain, $key);
backup_assert(is_string($encrypted) && $encrypted !== '', 'GCM encryption returns ciphertext');
backup_assert(decrypt_backup_data($encrypted, $key) === $plain, 'GCM round trip');
backup_assert(decrypt_backup_data($encrypted, 'wrong-key-with-at-least-32-bytes-123456') === false, 'wrong key is rejected');

$raw = base64_decode($encrypted, true);
$raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 1);
$tampered = base64_encode($raw);
backup_assert(decrypt_backup_data($tampered, $key) === false, 'tampered GCM ciphertext is rejected');
backup_assert(decrypt_backup_data('not-base64%%%', $key) === false, 'malformed base64 is rejected');

$legacyKey = 'legacy-recovery-key-for-tests';
$iv = random_bytes(openssl_cipher_iv_length('aes-256-cbc'));
$legacyCiphertext = openssl_encrypt($plain, 'aes-256-cbc', $legacyKey, 0, $iv);
$legacyBackup = base64_encode($legacyCiphertext . '::' . $iv);
backup_assert(decrypt_backup_data($legacyBackup, $legacyKey) === $plain, 'legacy CBC recovery remains available with explicit key');
backup_assert(decrypt_backup_data($legacyBackup, '') === false, 'empty recovery key is rejected');

$thrown = false;
try {
    encrypt_backup_data($plain, 'short');
} catch (RuntimeException $e) {
    $thrown = true;
}
backup_assert($thrown, 'short encryption key is rejected');

echo "Backup crypto tests passed.\n";
