<?php
define('OWNER_ID', '7001');
function isAdmin($database, $userId) {
    return in_array((int) $userId, $database['admins'] ?? [], true);
}
require_once __DIR__ . '/../backup_security.php';

function security_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}
$db = ['admins' => [7002]];
security_assert(backup_is_authorized_admin($db, 7001), 'configured owner is authorized');
security_assert(backup_is_authorized_admin($db, 7002), 'registered admin is authorized');
security_assert(!backup_is_authorized_admin($db, 7003), 'ordinary user is rejected');
security_assert(!backup_is_authorized_admin($db, 'invalid'), 'invalid user ID is rejected');
security_assert(backup_is_private_admin($db, 7001, 7001, 'private'), 'owner private chat is allowed');
security_assert(!backup_is_private_admin($db, 7001, -100123, 'supergroup'), 'group chat is rejected');
security_assert(!backup_is_private_admin($db, 7003, 7003, 'private'), 'non-admin private chat is rejected');
security_assert(!backup_is_private_admin($db, 7001, 7002, 'private'), 'chat must belong to the acting admin');

$validPayload = [
    'metadata' => ['bot_id' => '7001'],
    'rshq_data' => [['key' => 'a', 'value' => '1']],
    'tmoil_data' => [],
    'modes_data' => [],
    'joo_data' => [],
    'timer_data' => [],
];
security_assert(backup_validate_payload($validPayload, '7001'), 'complete valid payload is accepted');
security_assert(!backup_validate_payload($validPayload, '7002'), 'backup for another bot is rejected');
$missingTable = $validPayload;
unset($missingTable['timer_data']);
security_assert(!backup_validate_payload($missingTable, '7001'), 'partial backup is rejected');
$unknownTable = $validPayload;
$unknownTable['wallet_ledger'] = [];
security_assert(!backup_validate_payload($unknownTable, '7001'), 'unknown table is rejected');
$badRow = $validPayload;
$badRow['rshq_data'] = [['key' => ['not' => 'a string'], 'value' => '1']];
security_assert(!backup_validate_payload($badRow, '7001'), 'invalid row shape is rejected');

echo "Backup authorization and payload validation tests passed.\n";
