<?php
/** Authenticated backup encryption and legacy recovery helpers. */
function encrypt_backup_data($data, $key) {
if (!is_string($key) || strlen($key) < 32) {
    throw new RuntimeException('BACKUP_ENCRYPTION_KEY must be configured with at least 32 bytes.');
}
$iv = random_bytes(12);
$tag = '';
$derivedKey = hash('sha256', $key, true);
$encrypted = openssl_encrypt((string) $data, 'aes-256-gcm', $derivedKey, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
if ($encrypted === false || strlen($tag) !== 16) {
    throw new RuntimeException('تعذر تشفير النسخة الاحتياطية.');
}
return base64_encode("KILWA-BACKUP-V2\0" . $iv . $tag . $encrypted);
}


function decrypt_backup_data($encrypted_data, $key) {
if (!is_string($key) || $key === '') { return false; }
$decoded = base64_decode((string) $encrypted_data, true);
if ($decoded === false) { return false; }
$v2Prefix = "KILWA-BACKUP-V2\0";
if (str_starts_with($decoded, $v2Prefix)) {
    if (strlen($key) < 32 || strlen($decoded) <= strlen($v2Prefix) + 28) { return false; }
    $offset = strlen($v2Prefix);
    $iv = substr($decoded, $offset, 12);
    $tag = substr($decoded, $offset + 12, 16);
    $ciphertext = substr($decoded, $offset + 28);
    return openssl_decrypt($ciphertext, 'aes-256-gcm', hash('sha256', $key, true), OPENSSL_RAW_DATA, $iv, $tag);
}
// Legacy CBC backups are accepted only through the explicitly configured recovery key.
// CBC has no authentication; restore_backup_from_file applies a strict schema allowlist.
if (!str_contains($decoded, '::')) { return false; }
[$encrypted, $iv] = explode('::', $decoded, 2);
if (strlen($iv) !== openssl_cipher_iv_length('aes-256-cbc')) { return false; }
return openssl_decrypt($encrypted, 'aes-256-cbc', $key, 0, $iv);
}
