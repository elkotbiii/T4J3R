<?php
/**
 * USDT TRC-20 event validation and durable inbox.
 *
 * This module records confirmed provider evidence only. It never creates a
 * wallet deposit and never credits/debits a customer balance.
 */

const TRON_USDT_MAINNET_CONTRACT = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
const TRON_USDT_TOKEN_DECIMALS = 6;
const TRON_USDT_BASE_UNITS_PER_CENT = 10000;

/** Normalize a TRON transaction ID to its canonical 64-character lowercase hex form. */
function tron_usdt_normalize_transaction_id(string $transactionId): string
{
    $transactionId = strtolower(trim($transactionId));
    if (str_starts_with($transactionId, '0x')) $transactionId = substr($transactionId, 2);
    if (!preg_match('/^[a-f0-9]{64}$/D', $transactionId)) {
        throw new InvalidArgumentException('TXID الخاص بشبكة TRON يجب أن يتكون من 64 خانة hex.');
    }
    return $transactionId;
}

/** Create the append-only provider event inbox. */
function tron_usdt_bootstrap(mysqli $db): void
{
    $sql = "CREATE TABLE IF NOT EXISTS tron_usdt_events (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        event_key CHAR(64) NOT NULL,
        transaction_id CHAR(64) NOT NULL,
        event_index INT UNSIGNED NOT NULL,
        contract_address VARCHAR(64) NOT NULL,
        sender_address VARCHAR(64) NOT NULL,
        recipient_address VARCHAR(64) NOT NULL,
        token_value_base_units VARCHAR(80) NOT NULL,
        amount_cents BIGINT NOT NULL,
        block_number BIGINT UNSIGNED NULL,
        block_timestamp BIGINT UNSIGNED NULL,
        payload_hash CHAR(64) NOT NULL,
        raw_payload LONGTEXT NOT NULL,
        status VARCHAR(24) NOT NULL DEFAULT 'awaiting_receipt',
        matched_deposit_id BIGINT UNSIGNED NULL,
        match_status VARCHAR(24) NOT NULL DEFAULT 'unmatched',
        matched_at DATETIME NULL,
        receipt_checked_at DATETIME NULL,
        match_checked_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_tron_usdt_event_key (event_key),
        UNIQUE KEY uq_tron_usdt_tx_event (transaction_id, event_index),
        KEY idx_tron_usdt_status (status, created_at),
        KEY idx_tron_usdt_receipt_retry (status, receipt_checked_at, created_at),
        KEY idx_tron_usdt_match_retry (status, match_status, match_checked_at, created_at),
        KEY idx_tron_usdt_recipient (recipient_address, created_at),
        UNIQUE KEY uq_tron_usdt_matched_deposit (matched_deposit_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (!$db->query($sql)) {
        throw new RuntimeException('تعذر تجهيز سجل تحويلات USDT TRC-20: ' . $db->error);
    }
    foreach ([
        'matched_deposit_id' => 'BIGINT UNSIGNED NULL',
        'match_status' => "VARCHAR(24) NOT NULL DEFAULT 'unmatched'",
        'matched_at' => 'DATETIME NULL',
        'receipt_checked_at' => 'DATETIME NULL',
        'match_checked_at' => 'DATETIME NULL',
    ] as $column => $definition) {
        $check = $db->prepare("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tron_usdt_events' AND COLUMN_NAME=? LIMIT 1");
        if (!$check) throw new RuntimeException('تعذر فحص حقول مطابقة تحويلات TRC20.');
        $check->bind_param('s', $column);
        if (!$check->execute()) throw new RuntimeException('تعذر فحص حقول مطابقة تحويلات TRC20.');
        $exists = (bool) $check->get_result()->fetch_assoc();
        $check->close();
        if (!$exists && !$db->query("ALTER TABLE tron_usdt_events ADD COLUMN {$column} {$definition}")) {
            throw new RuntimeException('تعذر تحديث حقول مطابقة تحويلات TRC20.');
        }
    }
    $retryIndex = $db->query("SHOW INDEX FROM tron_usdt_events WHERE Key_name='idx_tron_usdt_receipt_retry'");
    if (!$retryIndex || $retryIndex->num_rows === 0) {
        if (!$db->query("ALTER TABLE tron_usdt_events ADD KEY idx_tron_usdt_receipt_retry (status, receipt_checked_at, created_at)")) {
            throw new RuntimeException('تعذر تجهيز فهرس إعادة محاولة إيصالات TRC20.');
        }
    }
    $matchRetryIndex = $db->query("SHOW INDEX FROM tron_usdt_events WHERE Key_name='idx_tron_usdt_match_retry'");
    if (!$matchRetryIndex || $matchRetryIndex->num_rows === 0) {
        if (!$db->query("ALTER TABLE tron_usdt_events ADD KEY idx_tron_usdt_match_retry (status, match_status, match_checked_at, created_at)")) {
            throw new RuntimeException('تعذر تجهيز فهرس إعادة محاولة مطابقة TRC20.');
        }
    }
    $index = $db->query("SHOW INDEX FROM tron_usdt_events WHERE Key_name='uq_tron_usdt_matched_deposit'");
    if (!$index || $index->num_rows === 0) {
        if (!$db->query("ALTER TABLE tron_usdt_events ADD UNIQUE KEY uq_tron_usdt_matched_deposit (matched_deposit_id)")) {
            throw new RuntimeException('تعذر تأمين عدم تكرار ربط طلب إيداع TRC20.');
        }
    }
}

/** Convert six-decimal token base units to exact USD cents without floats. */
function tron_usdt_base_units_to_cents(string $value): int
{
    if (!preg_match('/^[0-9]{1,80}$/D', $value)) {
        throw new InvalidArgumentException('قيمة تحويل USDT غير صالحة.');
    }
    $normalized = ltrim($value, '0');
    if ($normalized === '') $normalized = '0';
    if (strlen($normalized) > strlen((string) PHP_INT_MAX)) {
        throw new InvalidArgumentException('قيمة تحويل USDT تتجاوز الحد المدعوم.');
    }
    $baseUnits = (int) $normalized;
    if ((string) $baseUnits !== $normalized && $baseUnits !== 0) {
        throw new InvalidArgumentException('قيمة تحويل USDT تتجاوز الحد المدعوم.');
    }
    if ($baseUnits <= 0 || $baseUnits % TRON_USDT_BASE_UNITS_PER_CENT !== 0) {
        throw new InvalidArgumentException('مبلغ USDT يجب أن يطابق دقة السنت الواحد.');
    }
    return intdiv($baseUnits, TRON_USDT_BASE_UNITS_PER_CENT);
}

/**
 * Normalize one TronGrid contract-event record.
 * Caller must have requested only_confirmed=true. Any explicitly unconfirmed
 * event is rejected even if the caller claims a confirmed-only query.
 */
function tron_usdt_normalize_transfer_event(
    array $event,
    string $receivingAddress,
    bool $onlyConfirmedQuery
): ?array {
    if (!$onlyConfirmedQuery) {
        throw new DomainException('لا تقبل أحداث TRON من استعلام يتضمن تحويلات غير مؤكدة.');
    }
    if ($receivingAddress === '' || strlen($receivingAddress) > 64) {
        throw new InvalidArgumentException('عنوان استقبال USDT غير صالح.');
    }

    $contract = (string) ($event['contract_address'] ?? $event['caller_contract_address'] ?? '');
    $eventName = (string) ($event['event_name'] ?? '');
    if ($contract !== TRON_USDT_MAINNET_CONTRACT || $eventName !== 'Transfer') {
        return null;
    }
    if (($event['_unconfirmed'] ?? false) === true) {
        throw new DomainException('تحويل TRON غير مؤكد.');
    }
    if (array_key_exists('success', $event) && $event['success'] !== true) {
        throw new DomainException('فشل تنفيذ حدث تحويل TRON.');
    }

    $result = $event['result'] ?? null;
    if (!is_array($result)) {
        throw new InvalidArgumentException('بيانات حدث تحويل TRON ناقصة.');
    }
    $sender = (string) ($result['_from'] ?? $result['from'] ?? '');
    $recipient = (string) ($result['_to'] ?? $result['to'] ?? '');
    $value = (string) ($result['_value'] ?? $result['value'] ?? '');
    if ($sender === '' || strlen($sender) > 64 || !preg_match('/^[0-9]{1,80}$/D', $value)) {
        throw new InvalidArgumentException('حقول تحويل USDT غير صالحة.');
    }
    try {
        $senderHex = tron_usdt_address_hex20($sender);
        $recipientHex = tron_usdt_address_hex20($recipient);
        $receivingHex = tron_usdt_address_hex20($receivingAddress);
    } catch (Throwable $e) {
        throw new InvalidArgumentException('عنوان المرسل أو المستلم في حدث TRON غير صالح.');
    }
    if (!hash_equals($receivingHex, $recipientHex)) return null;

    $transactionId = strtolower((string) ($event['transaction_id'] ?? ''));
    if (!preg_match('/^[a-f0-9]{64}$/D', $transactionId)) {
        throw new InvalidArgumentException('معرّف معاملة TRON غير صالح.');
    }
    $eventIndex = $event['event_index'] ?? null;
    if (!is_int($eventIndex) && !(is_string($eventIndex) && preg_match('/^[0-9]{1,10}$/D', $eventIndex))) {
        throw new InvalidArgumentException('رقم حدث TRON مفقود أو غير صالح.');
    }
    $eventIndex = (int) $eventIndex;
    if ($eventIndex < 0 || $eventIndex > 4294967295) {
        throw new InvalidArgumentException('رقم حدث TRON خارج النطاق.');
    }

    try {
        $amountCents = tron_usdt_base_units_to_cents($value);
    } catch (InvalidArgumentException $e) {
        // A transfer that cannot be represented safely in the USD-cent wallet
        // must not stall the whole event page or become a credit candidate.
        return null;
    }
    $blockNumber = $event['block_number'] ?? null;
    $blockTimestamp = $event['block_timestamp'] ?? null;
    foreach (['block_number' => $blockNumber, 'block_timestamp' => $blockTimestamp] as $field => $number) {
        if ($number !== null && (!is_int($number) && !(is_string($number) && preg_match('/^[0-9]{1,20}$/D', $number)))) {
            throw new InvalidArgumentException('بيانات كتلة TRON غير صالحة: ' . $field);
        }
    }

    $normalized = [
        'transaction_id' => $transactionId,
        'event_index' => $eventIndex,
        'contract_address' => $contract,
        'sender_address' => $senderHex,
        'recipient_address' => $recipientHex,
        'token_value_base_units' => ltrim($value, '0') === '' ? '0' : ltrim($value, '0'),
        'amount_cents' => $amountCents,
        'block_number' => $blockNumber === null ? null : (int) $blockNumber,
        'block_timestamp' => $blockTimestamp === null ? null : (int) $blockTimestamp,
    ];
    $normalized['event_key'] = hash('sha256', implode(':', [
        $normalized['transaction_id'],
        (string) $normalized['event_index'],
        $normalized['contract_address'],
    ]));
    $normalized['payload_hash'] = hash('sha256', json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $normalized['raw_payload'] = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    return $normalized;
}

/**
 * Decode a TRON Base58Check address and return its 20-byte hex payload.
 * TronGrid event parameters commonly use 0x-prefixed 20-byte hex instead.
 */
function tron_usdt_address_hex20(string $address): string
{
    $address = trim($address);
    if (preg_match('/^(?:0x)?41[a-fA-F0-9]{40}$/D', $address)) {
        return strtolower(substr(preg_replace('/^0x/i', '', $address), 2));
    }
    if (preg_match('/^(?:0x)?[a-fA-F0-9]{40}$/D', $address)) {
        return strtolower(preg_replace('/^0x/i', '', $address));
    }
    $alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
    if ($address === '' || strlen($address) > 64) {
        throw new InvalidArgumentException('عنوان TRON غير صالح.');
    }
    $bytes = [0];
    for ($i = 0, $length = strlen($address); $i < $length; $i++) {
        $digit = strpos($alphabet, $address[$i]);
        if ($digit === false) throw new InvalidArgumentException('عنوان TRON يحتوي محارف غير صالحة.');
        $carry = $digit;
        for ($j = 0; $j < count($bytes); $j++) {
            $carry += $bytes[$j] * 58;
            $bytes[$j] = $carry & 255;
            $carry = intdiv($carry, 256);
        }
        while ($carry > 0) {
            $bytes[] = $carry & 255;
            $carry = intdiv($carry, 256);
        }
    }
    $leadingZeroes = 0;
    while ($leadingZeroes < strlen($address) && $address[$leadingZeroes] === '1') $leadingZeroes++;
    while (count($bytes) > 0 && end($bytes) === 0) array_pop($bytes);
    $decoded = str_repeat("\0", $leadingZeroes);
    for ($i = count($bytes) - 1; $i >= 0; $i--) $decoded .= chr($bytes[$i]);
    if (strlen($decoded) !== 25) throw new InvalidArgumentException('طول عنوان TRON غير صحيح.');
    $payload = substr($decoded, 0, 21);
    $checksum = substr($decoded, 21, 4);
    $expected = substr(hash('sha256', hash('sha256', $payload, true), true), 0, 4);
    if (!hash_equals($expected, $checksum) || ord($payload[0]) !== 0x41) {
        throw new InvalidArgumentException('فشل التحقق من عنوان TRON أو الشبكة.');
    }
    return bin2hex(substr($payload, 1));
}

/** Convert a 32-byte uint256 hex value to decimal text without GMP or floats. */
function tron_usdt_hex_uint256_to_decimal(string $hex): string
{
    $hex = strtolower(preg_replace('/^0x/i', '', trim($hex)));
    if (!preg_match('/^[a-f0-9]{1,64}$/D', $hex)) {
        throw new InvalidArgumentException('قيمة uint256 في إيصال TRON غير صالحة.');
    }
    $decimal = '0';
    foreach (str_split($hex) as $character) {
        $carry = hexdec($character);
        $digits = '';
        for ($i = strlen($decimal) - 1; $i >= 0; $i--) {
            $value = ((int) $decimal[$i]) * 16 + $carry;
            $digits = (string) ($value % 10) . $digits;
            $carry = intdiv($value, 10);
        }
        while ($carry > 0) {
            $digits = (string) ($carry % 10) . $digits;
            $carry = intdiv($carry, 10);
        }
        $decimal = ltrim($digits, '0');
        if ($decimal === '') $decimal = '0';
    }
    return $decimal;
}

/**
 * Verify a discovered Transfer against the solidified transaction receipt.
 * Returns false for any mismatch; never changes wallet or deposit state.
 */
function tron_usdt_verify_solidified_receipt(array $receipt, array $transfer): bool
{
    if (strtolower((string) ($receipt['id'] ?? '')) !== $transfer['transaction_id']) return false;
    if (($receipt['result'] ?? null) === 'FAILED') return false;
    if (($receipt['receipt']['result'] ?? null) !== 'SUCCESS') return false;
    if (isset($transfer['block_number']) && (int) ($receipt['blockNumber'] ?? -1) !== (int) $transfer['block_number']) return false;

    $logs = $receipt['log'] ?? null;
    $index = $transfer['event_index'];
    if (!is_array($logs) || !isset($logs[$index]) || !is_array($logs[$index])) return false;
    $log = $logs[$index];
    $topics = $log['topics'] ?? null;
    if (!is_array($topics) || count($topics) < 3) return false;
    $transferTopic = 'ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

    try {
        $contractHex = tron_usdt_address_hex20($transfer['contract_address']);
        $senderHex = tron_usdt_address_hex20($transfer['sender_address']);
        $recipientHex = tron_usdt_address_hex20($transfer['recipient_address']);
    } catch (Throwable $e) {
        return false;
    }
    $logContract = strtolower(preg_replace('/^0x/i', '', (string) ($log['address'] ?? '')));
    if ($logContract !== $contractHex) return false;
    if (strtolower((string) $topics[0]) !== $transferTopic) return false;
    if (!preg_match('/^[a-f0-9]{64}$/Di', (string) $topics[1]) || substr(strtolower($topics[1]), -40) !== $senderHex) return false;
    if (!preg_match('/^[a-f0-9]{64}$/Di', (string) $topics[2]) || substr(strtolower($topics[2]), -40) !== $recipientHex) return false;
    try {
        $receiptValue = tron_usdt_hex_uint256_to_decimal((string) ($log['data'] ?? ''));
    } catch (Throwable $e) {
        return false;
    }
    return $receiptValue === $transfer['token_value_base_units'];
}

/**
 * Verify a stored event against its solidified receipt and advance it to manual review.
 * Receipt mismatches are quarantined; missing receipts must be retried by the caller.
 */
function tron_usdt_verify_stored_event(mysqli $db, string $transactionId, int $eventIndex, array $receipt): string
{
    $transactionId = tron_usdt_normalize_transaction_id($transactionId);
    if ($eventIndex < 0) throw new InvalidArgumentException('فهرس حدث TRON غير صالح.');

    $db->begin_transaction();
    try {
        $select = $db->prepare("SELECT transaction_id,event_index,contract_address,sender_address,
            recipient_address,token_value_base_units,block_number,status
            FROM tron_usdt_events WHERE transaction_id=? AND event_index=? FOR UPDATE");
        if (!$select) throw new RuntimeException('تعذر تجهيز قراءة حدث TRON.');
        $select->bind_param('si', $transactionId, $eventIndex);
        if (!$select->execute()) throw new RuntimeException('تعذر قراءة حدث TRON.');
        $row = $select->get_result()->fetch_assoc();
        $select->close();
        if (!$row) {
            $db->commit();
            return 'not_found';
        }
        if ($row['status'] === 'pending_review') {
            $db->commit();
            return 'already_verified';
        }
        if ($row['status'] !== 'awaiting_receipt') {
            $db->commit();
            return 'not_eligible';
        }

        $transfer = [
            'transaction_id' => $row['transaction_id'],
            'event_index' => (int) $row['event_index'],
            'contract_address' => $row['contract_address'],
            'sender_address' => $row['sender_address'],
            'recipient_address' => $row['recipient_address'],
            'token_value_base_units' => $row['token_value_base_units'],
            'block_number' => $row['block_number'] === null ? null : (int) $row['block_number'],
        ];
        $valid = tron_usdt_verify_solidified_receipt($receipt, $transfer);
        $nextStatus = $valid ? 'pending_review' : 'review_required';
        $nextMatchStatus = $valid ? 'unmatched' : 'receipt_mismatch';
        $update = $db->prepare("UPDATE tron_usdt_events SET status=?,match_status=?,receipt_checked_at=NOW() WHERE transaction_id=?
            AND event_index=? AND status='awaiting_receipt'");
        if (!$update) throw new RuntimeException('تعذر تجهيز تحديث حالة حدث TRON.');
        $update->bind_param('sssi', $nextStatus, $nextMatchStatus, $transactionId, $eventIndex);
        if (!$update->execute()) throw new RuntimeException('تعذر تحديث حالة حدث TRON.');
        $update->close();
        $db->commit();
        return $valid ? 'verified' : 'review_required';
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

/**
 * Link a receipt-verified transfer to exactly one pending TRC20 deposit request.
 * Matching is by TXID, exact receiving address, one event to that address in
 * the transaction, and exact actual amount. This never credits the wallet.
 */
function tron_usdt_match_verified_event(mysqli $db, string $transactionId, int $eventIndex, string $receivingAddress): string
{
    $transactionId = tron_usdt_normalize_transaction_id($transactionId);
    if ($eventIndex < 0) throw new InvalidArgumentException('فهرس حدث TRON غير صالح.');
    $recipientHex = tron_usdt_address_hex20($receivingAddress);

    $db->begin_transaction();
    try {
        // Lock the deposit first, matching the lock order used by admin approval.
        $depositStmt = $db->prepare("SELECT id,user_id,amount_cents,actual_amount_cents,status
            FROM wallet_deposits
            WHERE payment_method='usdt_trc20' AND LOWER(TRIM(payment_reference))=?
            FOR UPDATE");
        if (!$depositStmt) throw new RuntimeException('تعذر تجهيز البحث عن طلب إيداع TRC20.');
        $depositStmt->bind_param('s', $transactionId);
        if (!$depositStmt->execute()) throw new RuntimeException('تعذر البحث عن طلب إيداع TRC20.');
        $deposits = $depositStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $depositStmt->close();

        $eventStmt = $db->prepare("SELECT transaction_id,event_index,recipient_address,amount_cents,status,
            matched_deposit_id,match_status FROM tron_usdt_events
            WHERE transaction_id=? AND event_index=? FOR UPDATE");
        if (!$eventStmt) throw new RuntimeException('تعذر قفل حدث TRC20 للمطابقة.');
        $eventStmt->bind_param('si', $transactionId, $eventIndex);
        if (!$eventStmt->execute()) throw new RuntimeException('تعذر قراءة حدث TRC20 للمطابقة.');
        $event = $eventStmt->get_result()->fetch_assoc();
        $eventStmt->close();
        if (!$event) {
            $db->commit();
            return 'not_found';
        }
        if ($event['status'] !== 'pending_review') {
            $db->commit();
            return 'not_verified';
        }
        if ($event['matched_deposit_id'] !== null) {
            $db->commit();
            return 'already_matched';
        }
        if (!hash_equals($recipientHex, strtolower((string) $event['recipient_address']))) {
            $db->commit();
            return 'recipient_mismatch';
        }

        $countStmt = $db->prepare("SELECT COUNT(*) AS n FROM tron_usdt_events
            WHERE transaction_id=? AND recipient_address=?");
        if (!$countStmt) throw new RuntimeException('تعذر فحص تكرار أحداث TRC20 للمعاملة.');
        $countStmt->bind_param('ss', $transactionId, $recipientHex);
        if (!$countStmt->execute()) throw new RuntimeException('تعذر فحص تكرار أحداث TRC20 للمعاملة.');
        $eventCount = (int) $countStmt->get_result()->fetch_assoc()['n'];
        $countStmt->close();
        if ($eventCount !== 1) {
            $status = 'ambiguous';
            $update = $db->prepare("UPDATE tron_usdt_events SET match_status=?,match_checked_at=NOW() WHERE transaction_id=? AND event_index=? AND matched_deposit_id IS NULL");
            $update->bind_param('ssi', $status, $transactionId, $eventIndex);
            if (!$update->execute()) throw new RuntimeException('تعذر عزل مطابقة TRC20 الملتبسة.');
            $update->close();
            $db->commit();
            return 'ambiguous';
        }
        if (count($deposits) === 0) {
            $status = 'unmatched';
            $update = $db->prepare("UPDATE tron_usdt_events SET match_status=?,match_checked_at=NOW() WHERE transaction_id=? AND event_index=? AND matched_deposit_id IS NULL");
            $update->bind_param('ssi', $status, $transactionId, $eventIndex);
            if (!$update->execute()) throw new RuntimeException('تعذر حفظ حالة تحويل TRC20 غير المرتبط.');
            $update->close();
            $db->commit();
            return 'unmatched';
        }
        if (count($deposits) !== 1) {
            $status = 'ambiguous';
            $update = $db->prepare("UPDATE tron_usdt_events SET match_status=?,match_checked_at=NOW() WHERE transaction_id=? AND event_index=? AND matched_deposit_id IS NULL");
            $update->bind_param('ssi', $status, $transactionId, $eventIndex);
            if (!$update->execute()) throw new RuntimeException('تعذر عزل طلبات TRC20 المكررة.');
            $update->close();
            $db->commit();
            return 'ambiguous';
        }

        $deposit = $deposits[0];
        if ((string) $deposit['status'] !== 'pending') {
            $status = 'deposit_closed';
            $update = $db->prepare("UPDATE tron_usdt_events SET match_status=?,match_checked_at=NOW() WHERE transaction_id=? AND event_index=? AND matched_deposit_id IS NULL");
            if (!$update) throw new RuntimeException('تعذر حفظ حالة طلب TRC20 المغلق.');
            $update->bind_param('ssi', $status, $transactionId, $eventIndex);
            if (!$update->execute()) throw new RuntimeException('تعذر حفظ حالة طلب TRC20 المغلق.');
            $update->close();
            $db->commit();
            return 'deposit_not_pending';
        }
        if ((int) $deposit['actual_amount_cents'] !== (int) $event['amount_cents']
            || (int) $deposit['amount_cents'] < (int) $event['amount_cents']) {
            $status = 'amount_mismatch';
            $update = $db->prepare("UPDATE tron_usdt_events SET match_status=?,match_checked_at=NOW() WHERE transaction_id=? AND event_index=? AND matched_deposit_id IS NULL");
            $update->bind_param('ssi', $status, $transactionId, $eventIndex);
            if (!$update->execute()) throw new RuntimeException('تعذر حفظ اختلاف مبلغ تحويل TRC20.');
            $update->close();
            $db->commit();
            return 'amount_mismatch';
        }

        $depositId = (string) $deposit['id'];
        $status = 'matched';
        $update = $db->prepare("UPDATE tron_usdt_events SET matched_deposit_id=?,match_status=?,matched_at=NOW(),match_checked_at=NOW()
            WHERE transaction_id=? AND event_index=? AND status='pending_review' AND matched_deposit_id IS NULL");
        if (!$update) throw new RuntimeException('تعذر تجهيز ربط تحويل TRC20 بطلب الإيداع.');
        $update->bind_param('sssi', $depositId, $status, $transactionId, $eventIndex);
        if (!$update->execute() || $update->affected_rows !== 1) {
            throw new RuntimeException('تعذر إتمام ربط تحويل TRC20 بطلب الإيداع.');
        }
        $update->close();
        $db->commit();
        return 'matched';
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

/** Perform a bounded HTTPS request to the official TronGrid mainnet API. */
function tron_usdt_api_request(string $method, string $path, array $query = [], ?array $body = null): array
{
    $apiKey = wallet_env_value('TRONGRID_API_KEY');
    if ($apiKey === '') throw new RuntimeException('TRONGRID_API_KEY غير مضبوط في Railway.');
    if (!function_exists('curl_init')) throw new RuntimeException('امتداد cURL مطلوب لاتصال TronGrid.');

    $allowedPaths = [
        '/v1/contracts/' . TRON_USDT_MAINNET_CONTRACT . '/events',
        '/walletsolidity/gettransactioninfobyid',
    ];
    if (!in_array($path, $allowedPaths, true)) throw new InvalidArgumentException('مسار TronGrid غير مسموح.');
    $url = 'https://api.trongrid.io' . $path;
    if ($query !== []) $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);

    $headers = ['Accept: application/json', 'Tron-PRO-API-KEY: ' . $apiKey];
    if ($body !== null) $headers[] = 'Content-Type: application/json';
    $curl = curl_init($url);
    if ($curl === false) throw new RuntimeException('تعذر بدء اتصال TronGrid.');
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
    ];
    if ($body !== null) $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    curl_setopt_array($curl, $options);
    $responseBody = curl_exec($curl);
    $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curlError = curl_error($curl);
    curl_close($curl);
    if (!is_string($responseBody)) throw new RuntimeException('فشل اتصال TronGrid: ' . $curlError);
    if ($httpStatus !== 200) throw new RuntimeException('TronGrid أعاد HTTP ' . $httpStatus . '.');
    try {
        $decoded = json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw new RuntimeException('استجابة TronGrid ليست JSON صالحاً.');
    }
    if (!is_array($decoded) || isset($decoded['Error']) || isset($decoded['error'])) {
        throw new RuntimeException('استجابة TronGrid تحتوي خطأ.');
    }
    return $decoded;
}

/** Fetch one confirmed-only page of USDT Transfer events. */
function tron_usdt_fetch_events_page(?string $fingerprint = null, ?int $minTimestamp = null, ?int $maxTimestamp = null): array
{
    $query = [
        'event_name' => 'Transfer',
        'only_confirmed' => 'true',
        'limit' => 200,
        'order_by' => 'block_timestamp,asc',
    ];
    if ($minTimestamp !== null) {
        if ($minTimestamp < 0) throw new InvalidArgumentException('أدنى توقيت TRON غير صالح.');
        $query['min_timestamp'] = $minTimestamp;
    }
    if ($maxTimestamp !== null) {
        if ($maxTimestamp < 0 || ($minTimestamp !== null && $maxTimestamp < $minTimestamp)) {
            throw new InvalidArgumentException('أقصى توقيت TRON غير صالح.');
        }
        $query['max_timestamp'] = $maxTimestamp;
    }
    if ($fingerprint !== null && $fingerprint !== '') {
        if (strlen($fingerprint) > 2048 || preg_match('/[\r\n]/', $fingerprint)) {
            throw new InvalidArgumentException('مؤشر ترقيم TronGrid غير صالح.');
        }
        $query['fingerprint'] = $fingerprint;
    }
    $response = tron_usdt_api_request(
        'GET',
        '/v1/contracts/' . TRON_USDT_MAINNET_CONTRACT . '/events',
        $query
    );
    if (!isset($response['data']) || !is_array($response['data'])) {
        throw new RuntimeException('استجابة أحداث USDT من TronGrid ناقصة.');
    }
    $meta = $response['meta'] ?? [];
    return [
        'data' => $response['data'],
        'fingerprint' => is_array($meta) && isset($meta['fingerprint']) && is_string($meta['fingerprint'])
            ? $meta['fingerprint'] : null,
        'page_size' => is_array($meta) && isset($meta['page_size']) ? (int) $meta['page_size'] : count($response['data']),
    ];
}

/** Return the solidified receipt, or null while the transaction is not yet visible. */
function tron_usdt_fetch_solidified_receipt(string $transactionId): ?array
{
    $transactionId = tron_usdt_normalize_transaction_id($transactionId);
    $response = tron_usdt_api_request(
        'POST',
        '/walletsolidity/gettransactioninfobyid',
        [],
        ['value' => $transactionId]
    );
    if ($response === []) return null;
    if (strtolower((string) ($response['id'] ?? '')) !== $transactionId) {
        throw new RuntimeException('إيصال TronGrid لا يطابق معرّف المعاملة المطلوب.');
    }
    return $response;
}

/** Store one normalized event idempotently; never mutates the wallet. */
function tron_usdt_store_transfer_event(mysqli $db, array $event, string $receivingAddress, bool $onlyConfirmedQuery): string
{
    $transfer = tron_usdt_normalize_transfer_event($event, $receivingAddress, $onlyConfirmedQuery);
    if ($transfer === null) return 'ignored';

    $db->begin_transaction();
    try {
        $insert = $db->prepare("INSERT IGNORE INTO tron_usdt_events
            (event_key,transaction_id,event_index,contract_address,sender_address,recipient_address,
             token_value_base_units,amount_cents,block_number,block_timestamp,payload_hash,raw_payload,status)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?, 'awaiting_receipt')");
        if (!$insert) throw new RuntimeException('تعذر تجهيز حفظ حدث USDT.');
        $blockNumber = $transfer['block_number'] === null ? null : (string) $transfer['block_number'];
        $blockTimestamp = $transfer['block_timestamp'] === null ? null : (string) $transfer['block_timestamp'];
        $insert->bind_param(
            'ssissssissss',
            $transfer['event_key'],
            $transfer['transaction_id'],
            $transfer['event_index'],
            $transfer['contract_address'],
            $transfer['sender_address'],
            $transfer['recipient_address'],
            $transfer['token_value_base_units'],
            $transfer['amount_cents'],
            $blockNumber,
            $blockTimestamp,
            $transfer['payload_hash'],
            $transfer['raw_payload']
        );
        if (!$insert->execute()) throw new RuntimeException('تعذر حفظ حدث USDT: ' . $insert->error);
        $inserted = $insert->affected_rows === 1;
        $insert->close();
        if (!$inserted) {
            $lookup = $db->prepare('SELECT payload_hash FROM tron_usdt_events WHERE event_key=? FOR UPDATE');
            if (!$lookup) throw new RuntimeException('تعذر فحص حدث USDT السابق.');
            $lookup->bind_param('s', $transfer['event_key']);
            $lookup->execute();
            $prior = $lookup->get_result()->fetch_assoc();
            $lookup->close();
            if (!$prior || !hash_equals((string) $prior['payload_hash'], $transfer['payload_hash'])) {
                $db->commit();
                return 'conflict';
            }
            $db->commit();
            return 'duplicate';
        }
        $db->commit();
        return 'stored';
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}
