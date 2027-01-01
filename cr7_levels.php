<?php
/**
 * CR7 STORE loyalty levels and permanent PTS.
 * PTS come only from completed USD store purchases plus one-time level rewards.
 */

function cr7_levels_config(): array
{
    return [
        ['key' => 'default', 'name' => 'Default', 'threshold_cents' => 0, 'reward_pts' => 0, 'emoji' => '⚪'],
        ['key' => 'bronze', 'name' => 'Bronze', 'threshold_cents' => 2000, 'reward_pts' => 100, 'emoji' => '🥉'],
        ['key' => 'silver', 'name' => 'Silver', 'threshold_cents' => 10000, 'reward_pts' => 250, 'emoji' => '🥈'],
        ['key' => 'gold', 'name' => 'Gold', 'threshold_cents' => 25000, 'reward_pts' => 500, 'emoji' => '🥇'],
        ['key' => 'platinum', 'name' => 'Platinum', 'threshold_cents' => 50000, 'reward_pts' => 1000, 'emoji' => '💎'],
    ];
}

function cr7_levels_base_index(int $eligibleSpendCents): int
{
    $index = 0;
    foreach (cr7_levels_config() as $i => $level) {
        if ($eligibleSpendCents >= (int) $level['threshold_cents']) $index = $i;
    }
    return $index;
}

/** One tier is lost for each complete 30-day period without a completed purchase. */
function cr7_levels_effective_index(int $eligibleSpendCents, int $inactiveDays): int
{
    $base = cr7_levels_base_index(max(0, $eligibleSpendCents));
    return max(0, $base - intdiv(max(0, $inactiveDays), 30));
}

function cr7_levels_purchase_points(int $eligibleSpendCents): int
{
    return intdiv(max(0, $eligibleSpendCents), 100);
}

function cr7_levels_bootstrap(mysqli $db): void
{
    $sql = "CREATE TABLE IF NOT EXISTS cr7_level_rewards (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        telegram_id BIGINT NOT NULL,
        level_key VARCHAR(16) NOT NULL,
        points INT UNSIGNED NOT NULL,
        granted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_cr7_level_reward_user (telegram_id, level_key),
        KEY idx_cr7_level_reward_user (telegram_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    if (!$db->query($sql)) {
        throw new RuntimeException('تعذر تجهيز سجل مكافآت مستويات CR7 STORE.');
    }
}

/** Idempotently grant every one-time promotion reward already earned by this account. */
function cr7_levels_sync_user(mysqli $db, int $telegramId): void
{
    if ($telegramId <= 0) return;
    cr7_levels_bootstrap($db);
    $stmt = $db->prepare("SELECT COALESCE(SUM(amount_usd_cents),0) AS spend
        FROM store_orders WHERE user_id=? AND status='completed' AND amount_usd_cents>0");
    if (!$stmt) throw new RuntimeException('تعذر قراءة مشتريات العميل لنظام المستويات.');
    $stmt->bind_param('i', $telegramId);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('تعذر حساب مشتريات العميل لنظام المستويات.');
    }
    $spend = (int) (($stmt->get_result()->fetch_assoc()['spend'] ?? 0));
    $stmt->close();

    foreach (cr7_levels_config() as $level) {
        if ($level['key'] === 'default' || $spend < (int) $level['threshold_cents']) continue;
        $grant = $db->prepare("INSERT IGNORE INTO cr7_level_rewards (telegram_id,level_key,points) VALUES (?,?,?)");
        if (!$grant) throw new RuntimeException('تعذر تجهيز مكافأة المستوى.');
        $key = (string) $level['key'];
        $points = (int) $level['reward_pts'];
        $grant->bind_param('isi', $telegramId, $key, $points);
        $ok = $grant->execute();
        $grant->close();
        if (!$ok) throw new RuntimeException('تعذر تسجيل مكافأة المستوى.');
    }
}

/** Current customer snapshot. Spend is lifetime completed spend; rank decays with inactivity. */
function cr7_levels_get_summary(mysqli $db, int $telegramId): array
{
    cr7_levels_sync_user($db, $telegramId);
    $stmt = $db->prepare("SELECT
        COALESCE(SUM(amount_usd_cents),0) AS spend,
        MAX(COALESCE(completed_at,created_at)) AS last_purchase,
        CASE WHEN MAX(COALESCE(completed_at,created_at)) IS NULL THEN 0
             ELSE GREATEST(0,TIMESTAMPDIFF(DAY,MAX(COALESCE(completed_at,created_at)),NOW())) END AS inactive_days
        FROM store_orders
        WHERE user_id=? AND status='completed' AND amount_usd_cents>0");
    if (!$stmt) throw new RuntimeException('تعذر تحميل ملخص مستويات العميل.');
    $stmt->bind_param('i', $telegramId);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('تعذر تحميل ملخص مستويات العميل.');
    }
    $row = $stmt->get_result()->fetch_assoc() ?: [];
    $stmt->close();

    $reward = $db->prepare("SELECT COALESCE(SUM(points),0) AS points FROM cr7_level_rewards WHERE telegram_id=?");
    if (!$reward) throw new RuntimeException('تعذر تحميل نقاط مكافآت العميل.');
    $reward->bind_param('i', $telegramId);
    $reward->execute();
    $bonusPoints = (int) (($reward->get_result()->fetch_assoc()['points'] ?? 0));
    $reward->close();

    $spend = max(0, (int) ($row['spend'] ?? 0));
    $inactiveDays = max(0, (int) ($row['inactive_days'] ?? 0));
    $baseIndex = cr7_levels_base_index($spend);
    $currentIndex = cr7_levels_effective_index($spend, $inactiveDays);
    $levels = cr7_levels_config();
    return [
        'spend_cents' => $spend,
        'purchase_points' => cr7_levels_purchase_points($spend),
        'bonus_points' => $bonusPoints,
        'total_points' => cr7_levels_purchase_points($spend) + $bonusPoints,
        'base_level_index' => $baseIndex,
        'level_index' => $currentIndex,
        'base_level' => $levels[$baseIndex],
        'level' => $levels[$currentIndex],
        'inactive_days' => $inactiveDays,
        'last_purchase' => (string) ($row['last_purchase'] ?? ''),
        'levels' => $levels,
    ];
}
