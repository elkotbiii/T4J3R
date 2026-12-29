<?php
/**
 * One-time USD recharge codes and USD referral rewards for CR7 STORE.
 * All monetary credits use the wallet ledger and database transactions.
 */

function wallet_codes_referrals_bootstrap(mysqli $db): void
{
    $ddl = [
        "CREATE TABLE IF NOT EXISTS wallet_recharge_codes (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            code VARCHAR(32) NOT NULL,
            amount_cents BIGINT NOT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'active',
            redeemed_by BIGINT NULL,
            redeemed_at DATETIME NULL,
            created_by BIGINT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_wallet_recharge_code (code),
            KEY idx_wallet_recharge_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS wallet_referral_profiles (
            user_id BIGINT NOT NULL PRIMARY KEY,
            referral_code VARCHAR(20) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_wallet_referral_code (referral_code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS wallet_referrals (
            user_id BIGINT NOT NULL PRIMARY KEY,
            referrer_id BIGINT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_wallet_referrer (referrer_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS wallet_referral_commissions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            order_id BIGINT NOT NULL,
            referrer_id BIGINT NOT NULL,
            referred_user_id BIGINT NOT NULL,
            order_amount_cents BIGINT NOT NULL,
            commission_cents BIGINT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_wallet_referral_order (order_id),
            KEY idx_wallet_referral_owner (referrer_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    ];
    foreach ($ddl as $sql) {
        if (!$db->query($sql)) {
            throw new RuntimeException('تعذر تجهيز نظام أكواد الشحن والإحالة.');
        }
    }
}

function wallet_recharge_code_create(mysqli $db, int $amountCents, int $adminId): string
{
    if ($amountCents < 1 || $amountCents > 100000000 || $adminId <= 0) {
        throw new InvalidArgumentException('قيمة كود الشحن غير صالحة.');
    }
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $suffix = '';
        for ($i = 0; $i < 10; $i++) $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        $code = 'CR7-' . $suffix;
        $stmt = $db->prepare("INSERT IGNORE INTO wallet_recharge_codes (code,amount_cents,created_by) VALUES (?,?,?)");
        if (!$stmt) throw new RuntimeException('تعذر إنشاء كود الشحن.');
        $stmt->bind_param('sii', $code, $amountCents, $adminId);
        $ok = $stmt->execute();
        $inserted = $stmt->affected_rows === 1;
        $stmt->close();
        if ($ok && $inserted) return $code;
    }
    throw new RuntimeException('تعذر إنشاء كود فريد. أعد المحاولة.');
}

function wallet_recharge_code_redeem(mysqli $db, int $userId, string $rawCode): array
{
    $code = strtoupper(trim($rawCode));
    if ($userId <= 0 || !preg_match('/^CR7-[A-HJ-NP-Z2-9]{10}$/', $code)) {
        throw new DomainException('الكود غير صحيح أو سبق استخدامه.');
    }
    $db->begin_transaction();
    try {
        $stmt = $db->prepare("SELECT id,amount_cents,status FROM wallet_recharge_codes WHERE code=? LIMIT 1 FOR UPDATE");
        if (!$stmt) throw new RuntimeException('تعذر التحقق من كود الشحن.');
        $stmt->bind_param('s', $code);
        if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر التحقق من كود الشحن.'); }
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row || (string) $row['status'] !== 'active' || (int) $row['amount_cents'] <= 0) {
            throw new DomainException('الكود غير صحيح أو سبق استخدامه.');
        }
        $codeId = (int) $row['id'];
        $amountCents = (int) $row['amount_cents'];
        $credit = wallet_apply_in_transaction(
            $db, $userId, $amountCents, 'credit',
            'recharge-code:' . $codeId, 'recharge_code', (string) $codeId,
            'استرداد كود شحن CR7 STORE'
        );
        $used = $db->prepare("UPDATE wallet_recharge_codes SET status='redeemed',redeemed_by=?,redeemed_at=CURRENT_TIMESTAMP WHERE id=? AND status='active'");
        if (!$used) throw new RuntimeException('تعذر تثبيت استخدام كود الشحن.');
        $used->bind_param('ii', $userId, $codeId);
        if (!$used->execute() || $used->affected_rows !== 1) {
            $used->close();
            throw new DomainException('الكود غير صحيح أو سبق استخدامه.');
        }
        $used->close();
        $db->commit();
        return ['amount_cents' => $amountCents, 'balance_cents' => (int) $credit['balance_cents']];
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

function wallet_referral_code(mysqli $db, int $userId): string
{
    if ($userId <= 0) throw new InvalidArgumentException('معرّف المستخدم غير صالح.');
    $stmt = $db->prepare('SELECT referral_code FROM wallet_referral_profiles WHERE user_id=? LIMIT 1');
    if (!$stmt) throw new RuntimeException('تعذر قراءة رابط الإحالة.');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($row && preg_match('/^[A-Z0-9]{8}$/', (string) $row['referral_code'])) return (string) $row['referral_code'];

    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $code = '';
        for ($i = 0; $i < 8; $i++) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        $insert = $db->prepare('INSERT IGNORE INTO wallet_referral_profiles (user_id,referral_code) VALUES (?,?)');
        if (!$insert) throw new RuntimeException('تعذر إنشاء كود الإحالة.');
        $insert->bind_param('is', $userId, $code);
        $insert->execute();
        $inserted = $insert->affected_rows === 1;
        $insert->close();
        if ($inserted) return $code;
        $stmt = $db->prepare('SELECT referral_code FROM wallet_referral_profiles WHERE user_id=? LIMIT 1');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row) return (string) $row['referral_code'];
    }
    throw new RuntimeException('تعذر إنشاء كود إحالة فريد.');
}

function wallet_referral_resolve_code(mysqli $db, string $code): ?int
{
    $code = strtoupper(trim($code));
    if (!preg_match('/^[A-Z0-9]{8}$/', $code)) return null;
    $stmt = $db->prepare('SELECT user_id FROM wallet_referral_profiles WHERE referral_code=? LIMIT 1');
    if (!$stmt) return null;
    $stmt->bind_param('s', $code);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? (int) $row['user_id'] : null;
}

function wallet_referral_set_attribution(mysqli $db, int $userId, int $referrerId): bool
{
    if ($userId <= 0 || $referrerId <= 0 || $userId === $referrerId) return false;
    $stmt = $db->prepare('INSERT IGNORE INTO wallet_referrals (user_id,referrer_id) VALUES (?,?)');
    if (!$stmt) throw new RuntimeException('تعذر حفظ الإحالة.');
    $stmt->bind_param('ii', $userId, $referrerId);
    $ok = $stmt->execute();
    $inserted = $stmt->affected_rows === 1;
    $stmt->close();
    return $ok && $inserted;
}

function wallet_referral_award_for_order(mysqli $db, int $buyerId, int $orderId, int $orderAmountCents): array
{
    if ($buyerId <= 0 || $orderId <= 0 || $orderAmountCents <= 0) return ['credited' => false];
    $commissionCents = intdiv($orderAmountCents * 3, 100);
    if ($commissionCents <= 0) return ['credited' => false];
    $db->begin_transaction();
    try {
        $existing = $db->prepare('SELECT id,referrer_id,commission_cents FROM wallet_referral_commissions WHERE order_id=? LIMIT 1 FOR UPDATE');
        if (!$existing) throw new RuntimeException('تعذر فحص عمولة الإحالة.');
        $existing->bind_param('i', $orderId);
        $existing->execute();
        $prior = $existing->get_result()->fetch_assoc();
        $existing->close();
        if ($prior) {
            $db->commit();
            return ['credited' => false, 'duplicate' => true];
        }
        $ref = $db->prepare('SELECT referrer_id FROM wallet_referrals WHERE user_id=? LIMIT 1 FOR UPDATE');
        if (!$ref) throw new RuntimeException('تعذر قراءة صاحب رابط الإحالة.');
        $ref->bind_param('i', $buyerId);
        $ref->execute();
        $row = $ref->get_result()->fetch_assoc();
        $ref->close();
        // A concurrent completion for the same buyer may have waited on this
        // attribution row. Re-check the unique order record after acquiring it.
        $existing = $db->prepare('SELECT id FROM wallet_referral_commissions WHERE order_id=? LIMIT 1 FOR UPDATE');
        if (!$existing) throw new RuntimeException('تعذر إعادة فحص عمولة الإحالة.');
        $existing->bind_param('i', $orderId);
        $existing->execute();
        $alreadyAwarded = $existing->get_result()->fetch_assoc();
        $existing->close();
        if ($alreadyAwarded) {
            $db->commit();
            return ['credited' => false, 'duplicate' => true];
        }
        $referrerId = (int) ($row['referrer_id'] ?? 0);
        if ($referrerId <= 0 || $referrerId === $buyerId) {
            $db->commit();
            return ['credited' => false];
        }
        $credit = wallet_apply_in_transaction(
            $db, $referrerId, $commissionCents, 'credit',
            'referral-order:' . $orderId, 'referral_commission', (string) $orderId,
            'عمولة إحالة 3% من الطلب #' . $orderId
        );
        $insert = $db->prepare('INSERT INTO wallet_referral_commissions (order_id,referrer_id,referred_user_id,order_amount_cents,commission_cents) VALUES (?,?,?,?,?)');
        if (!$insert) throw new RuntimeException('تعذر تسجيل عمولة الإحالة.');
        $insert->bind_param('iiiii', $orderId, $referrerId, $buyerId, $orderAmountCents, $commissionCents);
        if (!$insert->execute()) { $insert->close(); throw new RuntimeException('تعذر تسجيل عمولة الإحالة.'); }
        $insert->close();
        $db->commit();
        return ['credited' => true, 'referrer_id' => $referrerId, 'commission_cents' => $commissionCents, 'balance_cents' => (int) $credit['balance_cents']];
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

function wallet_referral_stats(mysqli $db, int $userId): array
{
    $invited = 0;
    $earned = 0;
    $stmt = $db->prepare('SELECT COUNT(*) AS total FROM wallet_referrals WHERE referrer_id=?');
    if ($stmt) {
        $stmt->bind_param('i', $userId);
        if ($stmt->execute()) $invited = (int) (($stmt->get_result()->fetch_assoc()['total'] ?? 0));
        $stmt->close();
    }
    $stmt = $db->prepare('SELECT COALESCE(SUM(commission_cents),0) AS total FROM wallet_referral_commissions WHERE referrer_id=?');
    if ($stmt) {
        $stmt->bind_param('i', $userId);
        if ($stmt->execute()) $earned = (int) (($stmt->get_result()->fetch_assoc()['total'] ?? 0));
        $stmt->close();
    }
    return ['invited' => $invited, 'earned_cents' => $earned, 'paid_cents' => 0];
}
