<?php
/** Stage and atomically swap allowlisted backup tables. */
function backup_restore_tables(mysqli $db, array $backupData, array $allowedTables): void {
    if (!$allowedTables) {
        throw new InvalidArgumentException('Restore allowlist cannot be empty.');
    }
    $allowed = [];
    foreach ($allowedTables as $table) {
        if (!is_string($table) || !preg_match('/^[a-z][a-z0-9_]*_data$/', $table)
            || isset($allowed[$table]) || !array_key_exists($table, $backupData)
            || !is_array($backupData[$table])) {
            throw new InvalidArgumentException('Restore payload is missing, duplicating, or misnaming an allowlisted table.');
        }
        $allowed[$table] = true;
    }
    foreach (array_keys($backupData) as $payloadKey) {
        if ($payloadKey !== 'metadata' && (!is_string($payloadKey) || !isset($allowed[$payloadKey]))) {
            throw new InvalidArgumentException('Restore payload contains a table outside the allowlist.');
        }
    }

    $stageTables = [];
    $oldTables = [];
    $renamed = false;
    try {
        foreach ($allowedTables as $table) {
            $suffix = bin2hex(random_bytes(6));
            $stage = $table . '_stage_' . $suffix;
            $old = $table . '_old_' . $suffix;
            $stageTables[$table] = $stage;
            $oldTables[$table] = $old;
            if (!$db->query("CREATE TABLE `$stage` (`key` VARCHAR(255) PRIMARY KEY, `value` LONGTEXT)")) {
                throw new RuntimeException('Unable to create restore staging table: ' . $table);
            }
            $stmt = $db->prepare("INSERT INTO `$stage` (`key`, `value`) VALUES (?, ?)");
            if (!$stmt) throw new RuntimeException('Unable to prepare restore staging insert: ' . $table);
            try {
                foreach ($backupData[$table] as $row) {
                    if (!$stmt->bind_param('ss', $row['key'], $row['value']) || !$stmt->execute()) {
                        throw new RuntimeException('Unable to insert restore staging row: ' . $table);
                    }
                }
            } catch (Throwable $insertError) {
                $stmt->close();
                throw $insertError;
            }
            $stmt->close();
            $countResult = $db->query("SELECT COUNT(*) AS row_count FROM `$stage`");
            if (!$countResult) throw new RuntimeException('Unable to verify restore staging rows: ' . $table);
            $stagedCount = (int) ($countResult->fetch_assoc()['row_count'] ?? -1);
            $countResult->free();
            if ($stagedCount !== count($backupData[$table])) {
                throw new RuntimeException('Restore staging row count mismatch: ' . $table);
            }
        }
        if (!$stageTables) throw new RuntimeException('No allowlisted backup tables were supplied.');
        $renameParts = [];
        foreach ($stageTables as $table => $stage) {
            $check = $db->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
            if (!$check) throw new RuntimeException('Unable to inspect current restore table.');
            $check->bind_param('s', $table);
            if (!$check->execute()) {
                $check->close();
                throw new RuntimeException('Unable to inspect current restore table.');
            }
            $check->store_result();
            $exists = $check->num_rows > 0;
            $check->close();
            if ($exists) $renameParts[] = "`$table` TO `" . $oldTables[$table] . "`";
            $renameParts[] = "`$stage` TO `$table`";
        }
        if (!$renameParts || !$db->query('RENAME TABLE ' . implode(', ', $renameParts))) {
            throw new RuntimeException('Atomic restore table swap failed.');
        }
        $renamed = true;
        foreach ($oldTables as $old) {
            try {
                if (!$db->query("DROP TABLE IF EXISTS `$old`")) error_log('Backup restore cleanup deferred for ' . $old);
            } catch (Throwable $cleanupError) {
                error_log('Backup restore cleanup deferred for ' . $old . ': ' . $cleanupError->getMessage());
            }
        }
    } catch (Throwable $e) {
        if (!$renamed) foreach ($stageTables as $stage) {
            try { $db->query("DROP TABLE IF EXISTS `$stage`"); }
            catch (Throwable $cleanupError) {
                error_log('Backup restore staging cleanup deferred for ' . $stage . ': ' . $cleanupError->getMessage());
            }
        }
        throw $e;
    }
}
