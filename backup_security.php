<?php
/** Central authorization checks for sensitive backup operations. */
function backup_is_authorized_admin($database, $userId): bool {
    if (!is_numeric($userId) || (int) $userId <= 0) { return false; }
    if ((int) $userId === (int) OWNER_ID) { return true; }
    return function_exists('isAdmin') && isAdmin($database, (int) $userId);
}

function backup_is_private_admin($database, $userId, $chatId, $chatType): bool {
    if ($chatType !== 'private' || !is_numeric($chatId) || (int) $chatId !== (int) $userId) {
        return false;
    }
    return backup_is_authorized_admin($database, $userId);
}

function backup_validate_payload(array $backupData, string $expectedBotId): bool {
    $requiredTables = ['rshq_data', 'tmoil_data', 'modes_data', 'joo_data', 'timer_data'];
    if (!isset($backupData['metadata']) || !is_array($backupData['metadata'])
        || !isset($backupData['metadata']['bot_id'])
        || (string) $backupData['metadata']['bot_id'] !== $expectedBotId) {
        return false;
    }
    $keys = array_keys($backupData);
    sort($keys);
    $expectedKeys = array_merge($requiredTables, ['metadata']);
    sort($expectedKeys);
    if ($keys !== $expectedKeys) { return false; }

    foreach ($requiredTables as $table) {
        $rows = $backupData[$table];
        if (!is_array($rows) || count($rows) > 100000) { return false; }
        foreach ($rows as $row) {
            if (!is_array($row) || !array_key_exists('key', $row) || !array_key_exists('value', $row)
                || !is_string($row['key']) || !is_string($row['value']) || strlen($row['key']) > 255) {
                return false;
            }
        }
    }
    return true;
}
