<?php
/**
 * CR7 STORE manual-stock free-gift redemptions.
 * Sensitive delivery payloads are encrypted at rest; this module never logs them.
 */
if (!function_exists('cr7_free_gift_products')) {
function cr7_free_gift_products(): array
{
    return [
        'muse' => ['title' => '🎨 Muse Ai (1b - حساب جاهز)', 'price_cents' => 11, 'stars' => 11, 'invites' => 2, 'type' => 'single'],
        'netflix' => ['title' => '🍿 (4K) نتفلكس مشترك · 7 أيام', 'price_cents' => 37, 'stars' => 37, 'invites' => 3, 'type' => 'single'],
        'canva' => ['title' => '🎨 Canva Pro Invite (شهر)', 'price_cents' => 19, 'stars' => 19, 'invites' => 5, 'type' => 'canva'],
    ];
}
}

if (!function_exists('cr7_free_gift_encryption_key')) {
function cr7_free_gift_encryption_key(): string
{
    $secret = defined('BACKUP_ENCRYPTION_KEY') ? trim((string) BACKUP_ENCRYPTION_KEY) : '';
    if ($secret === '') {
        throw new RuntimeException('FREE_GIFT_ENCRYPTION_KEY_NOT_CONFIGURED');
    }
    return hash('sha256', $secret, true);
}
}

if (!function_exists('cr7_free_gift_encrypt')) {
function cr7_free_gift_encrypt(array $payload): string
{
    $key = cr7_free_gift_encryption_key();
    $nonce = random_bytes(12);
    $tag = '';
    $plain = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($plain)) throw new RuntimeException('FREE_GIFT_PAYLOAD_ENCODING_FAILED');
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
    if (!is_string($cipher)) throw new RuntimeException('FREE_GIFT_PAYLOAD_ENCRYPTION_FAILED');
    return base64_encode($nonce . $tag . $cipher);
}
}

if (!function_exists('cr7_free_gift_decrypt')) {
function cr7_free_gift_decrypt(string $encoded): array
{
    $raw = base64_decode($encoded, true);
    if (!is_string($raw) || strlen($raw) < 29) throw new RuntimeException('FREE_GIFT_PAYLOAD_INVALID');
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', cr7_free_gift_encryption_key(),
        OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    if (!is_string($plain)) throw new RuntimeException('FREE_GIFT_PAYLOAD_DECRYPTION_FAILED');
    $payload = json_decode($plain, true);
    if (!is_array($payload)) throw new RuntimeException('FREE_GIFT_PAYLOAD_INVALID');
    return $payload;
}
}

if (!function_exists('cr7_free_gift_bootstrap')) {
function cr7_free_gift_bootstrap(mysqli $db): void
{
    $queries = [
        "CREATE TABLE IF NOT EXISTS cr7_free_gift_inventory (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            product_key VARCHAR(20) NOT NULL,
            delivery_mode VARCHAR(20) NOT NULL DEFAULT 'single',
            payload_cipher MEDIUMTEXT NOT NULL,
            max_uses INT UNSIGNED NOT NULL DEFAULT 1,
            remaining_uses INT UNSIGNED NOT NULL DEFAULT 1,
            reserved_uses INT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(16) NOT NULL DEFAULT 'available',
            added_by BIGINT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY cr7_gift_stock_product_status (product_key,status),
            CONSTRAINT cr7_gift_stock_product CHECK (product_key IN ('muse','netflix','canva')),
            CONSTRAINT cr7_gift_stock_mode CHECK (delivery_mode IN ('single','code','personal_link','shared_link'))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS cr7_free_gift_invites (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            referrer_id BIGINT UNSIGNED NOT NULL,
            invited_user_id BIGINT UNSIGNED NOT NULL,
            product_key VARCHAR(20) NOT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'available',
            verified_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            used_at TIMESTAMP NULL,
            UNIQUE KEY cr7_gift_invite_unique (invited_user_id,product_key),
            KEY cr7_gift_invite_progress (referrer_id,product_key,status),
            KEY cr7_gift_invite_user (invited_user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS cr7_free_gift_admin_sessions (
            admin_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            product_key VARCHAR(20) NOT NULL,
            delivery_mode VARCHAR(20) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS cr7_free_gift_redemptions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            request_token CHAR(32) NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            product_key VARCHAR(20) NOT NULL,
            inventory_id BIGINT UNSIGNED NOT NULL,
            invites_used INT UNSIGNED NOT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'reserved',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            delivered_at TIMESTAMP NULL,
            expires_at TIMESTAMP NULL,
            customer_email_cipher MEDIUMTEXT NULL,
            notification_status VARCHAR(12) NOT NULL DEFAULT 'pending',
            notification_claimed_at DATETIME NULL,
            UNIQUE KEY cr7_gift_request_unique (request_token),
            UNIQUE KEY cr7_gift_user_product_unique (user_id,product_key),
            KEY cr7_gift_redemption_stock (inventory_id,status),
            CONSTRAINT cr7_gift_redemption_product CHECK (product_key IN ('muse','netflix','canva'))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    ];
    foreach ($queries as $sql) {
        if (!$db->query($sql)) throw new RuntimeException('تعذر تجهيز جداول التفعيل المجاني.');
    }
    $notifyColumn = $db->query("SHOW COLUMNS FROM cr7_free_gift_redemptions LIKE 'notification_status'");
    if ($notifyColumn && $notifyColumn->num_rows === 0) {
        if (!$db->query("ALTER TABLE cr7_free_gift_redemptions ADD COLUMN notification_status VARCHAR(12) NOT NULL DEFAULT 'pending' AFTER customer_email_cipher")) {
            throw new RuntimeException('تعذر تحديث حالة إشعار طلبات Canva.');
        }
    }
    $claimColumn = $db->query("SHOW COLUMNS FROM cr7_free_gift_redemptions LIKE 'notification_claimed_at'");
    if ($claimColumn && $claimColumn->num_rows === 0) {
        if (!$db->query("ALTER TABLE cr7_free_gift_redemptions ADD COLUMN notification_claimed_at DATETIME NULL AFTER notification_status")) {
            throw new RuntimeException('تعذر تحديث مهلة إشعار Canva.');
        }
    }
    $column = $db->query("SHOW COLUMNS FROM cr7_free_gift_redemptions LIKE 'customer_email_cipher'");
    if ($column && $column->num_rows === 0) {
        if (!$db->query("ALTER TABLE cr7_free_gift_redemptions ADD COLUMN customer_email_cipher MEDIUMTEXT NULL AFTER expires_at")) {
            throw new RuntimeException('تعذر تحديث مخطط طلبات Canva.');
        }
    }
    $uniqueIndex = $db->query("SHOW INDEX FROM cr7_free_gift_redemptions WHERE Key_name='cr7_gift_user_product_unique'");
    if ($uniqueIndex && $uniqueIndex->num_rows > 0) {
        if (!$db->query("ALTER TABLE cr7_free_gift_redemptions DROP INDEX cr7_gift_user_product_unique")) {
            throw new RuntimeException('تعذر تحديث فهرس طلبات التفعيل.');
        }
    }
    $lookupIndex = $db->query("SHOW INDEX FROM cr7_free_gift_redemptions WHERE Key_name='cr7_gift_user_product_lookup'");
    if ($lookupIndex && $lookupIndex->num_rows === 0) {
        if (!$db->query("ALTER TABLE cr7_free_gift_redemptions ADD INDEX cr7_gift_user_product_lookup (user_id,product_key,status)")) {
            throw new RuntimeException('تعذر إنشاء فهرس طلبات التفعيل.');
        }
    }
}
}

if (!function_exists('cr7_free_gift_set_admin_session')) {
function cr7_free_gift_set_admin_session(mysqli $db, int $adminId, string $productKey, string $mode): void
{
    if (!isset(cr7_free_gift_products()[$productKey])) throw new InvalidArgumentException('FREE_GIFT_PRODUCT_INVALID');
    $allowed = $productKey === 'canva' ? ['personal_link','code','shared_link'] : ['single','code'];
    if (!in_array($mode, $allowed, true)) throw new InvalidArgumentException('FREE_GIFT_MODE_INVALID');
    $stmt = $db->prepare("REPLACE INTO cr7_free_gift_admin_sessions (admin_id,product_key,delivery_mode) VALUES (?,?,?)");
    if (!$stmt) throw new RuntimeException('تعذر حفظ جلسة إضافة المخزون.');
    $stmt->bind_param('iss', $adminId, $productKey, $mode);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر حفظ جلسة إضافة المخزون.'); }
    $stmt->close();
}
}

if (!function_exists('cr7_free_gift_get_admin_session')) {
function cr7_free_gift_get_admin_session(mysqli $db, int $adminId): ?array
{
    $stmt = $db->prepare("SELECT product_key,delivery_mode FROM cr7_free_gift_admin_sessions WHERE admin_id=? LIMIT 1");
    if (!$stmt) return null;
    $stmt->bind_param('i', $adminId);
    if (!$stmt->execute()) { $stmt->close(); return null; }
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}
}

if (!function_exists('cr7_free_gift_clear_admin_session')) {
function cr7_free_gift_clear_admin_session(mysqli $db, int $adminId): void
{
    $stmt = $db->prepare("DELETE FROM cr7_free_gift_admin_sessions WHERE admin_id=?");
    if ($stmt) { $stmt->bind_param('i', $adminId); $stmt->execute(); $stmt->close(); }
}
}

if (!function_exists('cr7_free_gift_add_stock')) {
function cr7_free_gift_add_stock(mysqli $db, string $productKey, string $mode, array $payload, int $adminId, int $uses = 1): int
{
    $products = cr7_free_gift_products();
    if (!isset($products[$productKey]) || $adminId <= 0 || $uses < 1 || $uses > 10000) {
        throw new InvalidArgumentException('FREE_GIFT_STOCK_INPUT_INVALID');
    }
    $allowed = $productKey === 'canva' ? ['personal_link','code','shared_link'] : ['single','code'];
    if (!in_array($mode, $allowed, true) || !$payload) throw new InvalidArgumentException('FREE_GIFT_STOCK_MODE_INVALID');
    foreach ($payload as $key => $value) {
        if (!is_string($key) || (!is_string($value) && !is_numeric($value))) throw new InvalidArgumentException('FREE_GIFT_STOCK_PAYLOAD_INVALID');
        $payload[$key] = trim((string) $value);
        if ($payload[$key] === '') throw new InvalidArgumentException('FREE_GIFT_STOCK_PAYLOAD_INVALID');
    }
    $cipher = cr7_free_gift_encrypt($payload);
    $stmt = $db->prepare("INSERT INTO cr7_free_gift_inventory
        (product_key,delivery_mode,payload_cipher,max_uses,remaining_uses,added_by)
        VALUES (?,?,?,?,?,?)");
    if (!$stmt) throw new RuntimeException('تعذر إضافة عنصر المخزون.');
    $stmt->bind_param('sssiii', $productKey, $mode, $cipher, $uses, $uses, $adminId);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر إضافة عنصر المخزون.'); }
    $id = (int) $stmt->insert_id;
    $stmt->close();
    return $id;
}
}

if (!function_exists('cr7_free_gift_stock_stats')) {
function cr7_free_gift_stock_stats(mysqli $db): array
{
    $stats = [];
    foreach (cr7_free_gift_products() as $key => $_product) {
        $stmt = $db->prepare("SELECT
            COALESCE(SUM(GREATEST(remaining_uses-reserved_uses,0)),0) AS available,
            COALESCE(SUM(reserved_uses),0) AS reserved,
            COALESCE(SUM(max_uses-remaining_uses),0) AS delivered
            FROM cr7_free_gift_inventory WHERE product_key=? AND (product_key<>'canva' OR delivery_mode='single')");
        if (!$stmt) throw new RuntimeException('تعذر قراءة إحصاءات المخزون.');
        $stmt->bind_param('s', $key);
        if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر قراءة إحصاءات المخزون.'); }
        $stats[$key] = $stmt->get_result()->fetch_assoc() ?: ['available'=>0,'reserved'=>0,'delivered'=>0];
        $stmt->close();
    }
    return $stats;
}
}

if (!function_exists('cr7_free_gift_invite_progress')) {
function cr7_free_gift_invite_progress(mysqli $db, int $userId): array
{
    if ($userId <= 0) throw new InvalidArgumentException('FREE_GIFT_USER_INVALID');
    $result = [];
    foreach (cr7_free_gift_products() as $key => $product) {
        $stmt = $db->prepare("SELECT
            SUM(status='available') AS available,
            SUM(status='used') AS used
            FROM cr7_free_gift_invites WHERE referrer_id=? AND product_key=?");
        if (!$stmt) throw new RuntimeException('تعذر قراءة رصيد الدعوات.');
        $stmt->bind_param('is', $userId, $key);
        if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر قراءة رصيد الدعوات.'); }
        $row = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();
        $result[$key] = [
            'required' => (int) $product['invites'],
            'available' => (int) ($row['available'] ?? 0),
            'used' => (int) ($row['used'] ?? 0),
        ];
    }
    return $result;
}
}

if (!function_exists('cr7_free_gift_record_pending_invite')) {
function cr7_free_gift_record_pending_invite(mysqli $db, int $referrerId, int $invitedUserId): bool
{
    if ($referrerId <= 0 || $invitedUserId <= 0 || $referrerId === $invitedUserId) return false;
    foreach (array_keys(cr7_free_gift_products()) as $productKey) {
        $stmt = $db->prepare("INSERT IGNORE INTO cr7_free_gift_invites
            (referrer_id,invited_user_id,product_key,status) VALUES (?,?,?,'pending')");
        if (!$stmt) throw new RuntimeException('تعذر حفظ الدعوة.');
        $stmt->bind_param('iis', $referrerId, $invitedUserId, $productKey);
        if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر حفظ الدعوة.'); }
        $affected = $stmt->affected_rows;
        $stmt->close();
        if ($affected !== 1) return false;
    }
    return true;
}
}

if (!function_exists('cr7_free_gift_verify_pending_invites')) {
function cr7_free_gift_verify_pending_invites(mysqli $db, int $referrerId): array
{
    if ($referrerId <= 0) return ['verified'=>0,'revoked'=>0,'pending'=>0];
    $channels = [];
    $channelResult = $db->query("SELECT channel_id FROM forced_channels WHERE is_active=1 AND channel_id<>''");
    if ($channelResult) {
        while ($row = $channelResult->fetch_assoc()) $channels[] = (string)$row['channel_id'];
        $channelResult->free();
    }
    $stmt = $db->prepare("SELECT DISTINCT invited_user_id FROM cr7_free_gift_invites
        WHERE referrer_id=? AND status IN ('pending','available')");
    if (!$stmt) throw new RuntimeException('تعذر قراءة الدعوات.');
    $stmt->bind_param('i', $referrerId);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر قراءة الدعوات.'); }
    $users = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $verified = 0; $revoked = 0; $pending = 0;
    foreach ($users as $userRow) {
        $invitee = (int)$userRow['invited_user_id'];
        $joined = true;
        foreach ($channels as $channelId) {
            $member = bot('getChatMember', ['chat_id'=>$channelId,'user_id'=>$invitee]);
            $status = (string)($member->result->status ?? '');
            if (!($member->ok ?? false) || !in_array($status,['member','administrator','creator'],true)) {
                $joined = false; break;
            }
        }
        if ($joined) {
            $update = $db->prepare("UPDATE cr7_free_gift_invites SET status='available'
                WHERE referrer_id=? AND invited_user_id=? AND status='pending'");
            if (!$update) throw new RuntimeException('تعذر اعتماد الدعوة.');
            $update->bind_param('ii',$referrerId,$invitee);
            if (!$update->execute()) { $update->close(); throw new RuntimeException('تعذر اعتماد الدعوة.'); }
            if ($update->affected_rows > 0) $verified++;
            $update->close();
        } else {
            $update = $db->prepare("UPDATE cr7_free_gift_invites SET status='revoked'
                WHERE referrer_id=? AND invited_user_id=? AND status='available'");
            if (!$update) throw new RuntimeException('تعذر تحديث حالة الدعوة.');
            $update->bind_param('ii',$referrerId,$invitee);
            if (!$update->execute()) { $update->close(); throw new RuntimeException('تعذر تحديث حالة الدعوة.'); }
            if ($update->affected_rows > 0) $revoked++;
            $update->close();
            $pending++;
        }
    }
    return ['verified'=>$verified,'revoked'=>$revoked,'pending'=>$pending];
}
}

if (!function_exists('cr7_free_gift_record_verified_invite')) {
function cr7_free_gift_record_verified_invite(mysqli $db, int $referrerId, int $invitedUserId): bool
{
    if ($referrerId <= 0 || $invitedUserId <= 0 || $referrerId === $invitedUserId) return false;
    $db->begin_transaction();
    try {
        foreach (array_keys(cr7_free_gift_products()) as $productKey) {
            $stmt = $db->prepare("INSERT IGNORE INTO cr7_free_gift_invites
                (referrer_id,invited_user_id,product_key,status) VALUES (?,?,?,'available')");
            if (!$stmt) throw new RuntimeException('تعذر تسجيل الدعوة.');
            $stmt->bind_param('iis', $referrerId, $invitedUserId, $productKey);
            if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر تسجيل الدعوة.'); }
            $stmt->close();
        }
        $db->commit();
        return true;
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}
}

if (!function_exists('cr7_free_gift_expire_reservations')) {
function cr7_free_gift_expire_reservations(mysqli $db): int
{
    $result = $db->query("SELECT request_token,user_id FROM cr7_free_gift_redemptions
        WHERE status='reserved' AND expires_at IS NOT NULL AND expires_at<NOW() LIMIT 100");
    if (!$result) return 0;
    $expired = $result->fetch_all(MYSQLI_ASSOC);
    $result->free();
    $count = 0;
    foreach ($expired as $row) {
        if (cr7_free_gift_cancel_reservation($db,(string)$row['request_token'],(int)$row['user_id'])) $count++;
    }
    return $count;
}
}

if (!function_exists('cr7_free_gift_reserve')) {
function cr7_free_gift_reserve(mysqli $db, int $userId, string $productKey): array
{
    $products = cr7_free_gift_products();
    if ($userId <= 0 || !isset($products[$productKey])) throw new InvalidArgumentException('FREE_GIFT_REDEMPTION_INVALID');
    $required = (int) $products[$productKey]['invites'];
    $token = bin2hex(random_bytes(16));
    $db->begin_transaction();
    try {
        $existing = $db->prepare("SELECT id,status FROM cr7_free_gift_redemptions
            WHERE user_id=? AND product_key=? AND status IN ('reserved','delivering','awaiting_admin','delivered') FOR UPDATE");
        if (!$existing) throw new RuntimeException('تعذر فحص طلب الاستبدال.');
        $existing->bind_param('is', $userId, $productKey);
        if (!$existing->execute()) { $existing->close(); throw new RuntimeException('تعذر فحص طلب الاستبدال.'); }
        $old = $existing->get_result()->fetch_assoc();
        $existing->close();
        if ($old) throw new RuntimeException('FREE_GIFT_ALREADY_REDEEMED_OR_PENDING');

        $invites = $db->prepare("SELECT id FROM cr7_free_gift_invites
            WHERE referrer_id=? AND product_key=? AND status='available'
            ORDER BY id ASC LIMIT ? FOR UPDATE");
        if (!$invites) throw new RuntimeException('تعذر حجز الدعوات.');
        $invites->bind_param('isi', $userId, $productKey, $required);
        if (!$invites->execute()) { $invites->close(); throw new RuntimeException('تعذر حجز الدعوات.'); }
        $inviteRows = $invites->get_result()->fetch_all(MYSQLI_ASSOC);
        $invites->close();
        if (count($inviteRows) < $required) throw new RuntimeException('FREE_GIFT_INVITES_INSUFFICIENT');

        if ($productKey === 'canva') {
            // Canva is fulfilled manually by the store owner; create one internal
            // reservation slot instead of requiring a preloaded invitation link.
            $manualCipher = cr7_free_gift_encrypt(['manual_invite'=>'1']);
            $manual = $db->prepare("INSERT INTO cr7_free_gift_inventory
                (product_key,delivery_mode,payload_cipher,max_uses,remaining_uses,added_by)
                VALUES ('canva','single',?,1,1,0)");
            if (!$manual) throw new RuntimeException('تعذر تجهيز طلب دعوة Canva.');
            $manual->bind_param('s', $manualCipher);
            if (!$manual->execute()) { $manual->close(); throw new RuntimeException('تعذر تجهيز طلب دعوة Canva.'); }
            $manualId = (int)$manual->insert_id;
            $manual->close();
            $item = ['id'=>$manualId,'delivery_mode'=>'manual_invite','payload_cipher'=>$manualCipher];
        } else {
            $stock = $db->prepare("SELECT id,delivery_mode,payload_cipher,remaining_uses,reserved_uses
                FROM cr7_free_gift_inventory
                WHERE product_key=? AND status='available' AND remaining_uses>reserved_uses
                ORDER BY id ASC LIMIT 1 FOR UPDATE");
            if (!$stock) throw new RuntimeException('تعذر حجز المنتج من المخزون.');
            $stock->bind_param('s', $productKey);
            if (!$stock->execute()) { $stock->close(); throw new RuntimeException('تعذر حجز المنتج من المخزون.'); }
            $item = $stock->get_result()->fetch_assoc();
            $stock->close();
            if (!$item) throw new RuntimeException('FREE_GIFT_OUT_OF_STOCK');
        }

        $update = $db->prepare("UPDATE cr7_free_gift_inventory SET reserved_uses=reserved_uses+1 WHERE id=? AND remaining_uses>reserved_uses");
        if (!$update) throw new RuntimeException('تعذر تثبيت حجز المخزون.');
        $inventoryId = (int) $item['id'];
        $update->bind_param('i', $inventoryId);
        if (!$update->execute() || $update->affected_rows !== 1) { $update->close(); throw new RuntimeException('FREE_GIFT_STOCK_RACE'); }
        $update->close();

        $insert = $db->prepare("INSERT INTO cr7_free_gift_redemptions
            (request_token,user_id,product_key,inventory_id,invites_used,status,expires_at) VALUES (?,?,?,?,?,'reserved',DATE_ADD(NOW(), INTERVAL 10 MINUTE))");
        if (!$insert) throw new RuntimeException('تعذر إنشاء طلب الاستبدال.');
        $insert->bind_param('sissi', $token, $userId, $productKey, $inventoryId, $required);
        if (!$insert->execute()) { $insert->close(); throw new RuntimeException('تعذر إنشاء طلب الاستبدال.'); }
        $insert->close();

        $ids = array_map(static fn($row) => (int) $row['id'], $inviteRows);
        $mark = $db->prepare("UPDATE cr7_free_gift_invites SET status='reserved' WHERE referrer_id=? AND product_key=? AND status='available' AND id IN (" . implode(',', $ids) . ")");
        if (!$mark) throw new RuntimeException('تعذر تثبيت حجز الدعوات.');
        $mark->bind_param('is', $userId, $productKey);
        if (!$mark->execute() || $mark->affected_rows !== $required) { $mark->close(); throw new RuntimeException('FREE_GIFT_INVITE_RACE'); }
        $mark->close();
        $payload = cr7_free_gift_decrypt((string)$item['payload_cipher']);
        $db->commit();
        return ['token'=>$token,'product'=>$products[$productKey],'inventory_id'=>$inventoryId,
            'delivery_mode'=>(string)$item['delivery_mode'],'payload'=>$payload];
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}
}

if (!function_exists('cr7_free_gift_get_reservation')) {
function cr7_free_gift_get_reservation(mysqli $db, string $token, int $userId): ?array
{
    $stmt = $db->prepare("SELECT r.product_key,r.inventory_id,r.invites_used,i.payload_cipher,i.delivery_mode
        FROM cr7_free_gift_redemptions r JOIN cr7_free_gift_inventory i ON i.id=r.inventory_id
        WHERE r.request_token=? AND r.user_id=? AND r.status='reserved' LIMIT 1");
    if (!$stmt) return null;
    $stmt->bind_param('si', $token, $userId);
    if (!$stmt->execute()) { $stmt->close(); return null; }
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    if (!$row) return null;
    $row['payload'] = cr7_free_gift_decrypt((string)$row['payload_cipher']);
    unset($row['payload_cipher']);
    return $row;
}
}

if (!function_exists('cr7_free_gift_begin_delivery')) {
function cr7_free_gift_begin_delivery(mysqli $db, string $token, int $userId): bool
{
    $stmt = $db->prepare("UPDATE cr7_free_gift_redemptions SET status='delivering'
        WHERE request_token=? AND user_id=? AND status='reserved'");
    if (!$stmt) throw new RuntimeException('تعذر بدء التسليم.');
    $stmt->bind_param('si', $token, $userId);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر بدء التسليم.'); }
    $ok = $stmt->affected_rows === 1;
    $stmt->close();
    return $ok;
}
}

if (!function_exists('cr7_free_gift_cancel_reservation')) {
function cr7_free_gift_cancel_reservation(mysqli $db, string $token, int $userId, bool $allowDelivering = false): bool
{
    $allowedState = $allowDelivering ? "status IN ('reserved','delivering')" : "status='reserved'";
    $db->begin_transaction();
    try {
        $stmt = $db->prepare("SELECT id,product_key,inventory_id,invites_used FROM cr7_free_gift_redemptions
            WHERE request_token=? AND user_id=? AND " . $allowedState . " FOR UPDATE");
        if (!$stmt) throw new RuntimeException('تعذر قراءة الحجز.');
        $stmt->bind_param('si', $token, $userId);
        if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر قراءة الحجز.'); }
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) { $db->commit(); return false; }
        $inventoryId = (int) $row['inventory_id'];
        $productKey = (string) $row['product_key'];
        $release = $db->prepare("UPDATE cr7_free_gift_inventory SET reserved_uses=GREATEST(reserved_uses-1,0) WHERE id=?");
        $release->bind_param('i', $inventoryId);
        if (!$release->execute()) throw new RuntimeException('تعذر تحرير المخزون.');
        $release->close();
        $invites = $db->prepare("UPDATE cr7_free_gift_invites SET status='available' WHERE referrer_id=? AND product_key=? AND status='reserved' ORDER BY id ASC LIMIT " . (int)$row['invites_used']);
        $invites->bind_param('is', $userId, $productKey);
        if (!$invites->execute()) throw new RuntimeException('تعذر تحرير الدعوات.');
        $invites->close();
        $finish = $db->prepare("UPDATE cr7_free_gift_redemptions SET status='cancelled' WHERE id=? AND " . $allowedState);

        $redemptionId = (int)$row['id'];
        $finish->bind_param('i', $redemptionId);
        if (!$finish->execute()) throw new RuntimeException('تعذر إلغاء الحجز.');
        $finish->close();
        $db->commit();
        return true;
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}
}

if (!function_exists('cr7_free_gift_finalize_redemption')) {
function cr7_free_gift_finalize_redemption(mysqli $db, string $token, int $userId): bool
{
    $db->begin_transaction();
    try {
        $stmt = $db->prepare("SELECT id,product_key,inventory_id,invites_used FROM cr7_free_gift_redemptions
            WHERE request_token=? AND user_id=? AND status='delivering' FOR UPDATE");
        if (!$stmt) throw new RuntimeException('تعذر قراءة طلب التسليم.');
        $stmt->bind_param('si', $token, $userId);
        if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر قراءة طلب التسليم.'); }
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) { $db->commit(); return false; }
        $inventoryId = (int)$row['inventory_id'];
        $redemptionId = (int)$row['id'];
        $productKey = (string)$row['product_key'];
        $uses = (int)$row['invites_used'];
        $consume = $db->prepare("UPDATE cr7_free_gift_inventory SET reserved_uses=reserved_uses-1,remaining_uses=remaining_uses-1,
            status=IF(remaining_uses-1<=0,'depleted','available') WHERE id=? AND reserved_uses>0 AND remaining_uses>0");
        $consume->bind_param('i', $inventoryId);
        if (!$consume->execute() || $consume->affected_rows !== 1) throw new RuntimeException('FREE_GIFT_STOCK_FINALIZE_FAILED');
        $consume->close();
        $invite = $db->prepare("UPDATE cr7_free_gift_invites SET status='used',used_at=NOW()
            WHERE referrer_id=? AND product_key=? AND status='reserved' ORDER BY id ASC LIMIT " . $uses);
        $invite->bind_param('is', $userId, $productKey);
        if (!$invite->execute() || $invite->affected_rows !== $uses) throw new RuntimeException('FREE_GIFT_INVITE_FINALIZE_FAILED');
        $invite->close();
        $done = $db->prepare("UPDATE cr7_free_gift_redemptions SET status='delivered',delivered_at=NOW() WHERE id=? AND status='delivering'");
        $done->bind_param('i', $redemptionId);
        if (!$done->execute() || $done->affected_rows !== 1) throw new RuntimeException('FREE_GIFT_REDEMPTION_FINALIZE_FAILED');
        $done->close();
        $db->commit();
        return true;
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

if (!function_exists('cr7_free_gift_submit_canva_email')) {
function cr7_free_gift_submit_canva_email(mysqli $db, string $token, int $userId, string $email): bool
{
    $email = trim($email);
    if ($userId <= 0 || !filter_var($email, FILTER_VALIDATE_EMAIL)) return false;
    $cipher = cr7_free_gift_encrypt(['email'=>$email]);
    $stmt = $db->prepare("UPDATE cr7_free_gift_redemptions
        SET customer_email_cipher=?,status='awaiting_admin',expires_at=NULL
        WHERE request_token=? AND user_id=? AND product_key='canva' AND status='reserved'");
    if (!$stmt) throw new RuntimeException('تعذر حفظ بريد Canva.');
    $stmt->bind_param('ssi', $cipher, $token, $userId);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر حفظ بريد Canva.'); }
    $ok = $stmt->affected_rows === 1;
    $stmt->close();
    return $ok;
}
}

if (!function_exists('cr7_free_gift_get_canva_request')) {
function cr7_free_gift_get_canva_request(mysqli $db, string $token): ?array
{
    $stmt = $db->prepare("SELECT user_id,customer_email_cipher FROM cr7_free_gift_redemptions
        WHERE request_token=? AND product_key='canva' AND status='awaiting_admin' LIMIT 1");
    if (!$stmt) return null;
    $stmt->bind_param('s', $token);
    if (!$stmt->execute()) { $stmt->close(); return null; }
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    if (!$row || empty($row['customer_email_cipher'])) return null;
    $payload = cr7_free_gift_decrypt((string)$row['customer_email_cipher']);
    return ['user_id'=>(int)$row['user_id'],'email'=>(string)($payload['email']??'')];
}
}

if (!function_exists('cr7_free_gift_claim_canva_notification')) {
function cr7_free_gift_claim_canva_notification(mysqli $db, string $token): ?int
{
    $stmt = $db->prepare("UPDATE cr7_free_gift_redemptions SET notification_status='sending',notification_claimed_at=NOW()
        WHERE request_token=? AND product_key='canva' AND status='delivered'
          AND (notification_status='pending' OR (notification_status='sending'
               AND (notification_claimed_at IS NULL OR notification_claimed_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE))))");
    if (!$stmt) throw new RuntimeException('تعذر حجز إشعار Canva.');
    $stmt->bind_param('s', $token);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر حجز إشعار Canva.'); }
    $claimed = $stmt->affected_rows === 1;
    $stmt->close();
    if (!$claimed) return null;
    $read = $db->prepare("SELECT user_id FROM cr7_free_gift_redemptions WHERE request_token=? AND product_key='canva' AND status='delivered' AND notification_status='sending' LIMIT 1");
    if (!$read) throw new RuntimeException('تعذر قراءة مستلم إشعار Canva.');
    $read->bind_param('s', $token);
    if (!$read->execute()) { $read->close(); throw new RuntimeException('تعذر قراءة مستلم إشعار Canva.'); }
    $row = $read->get_result()->fetch_assoc();
    $read->close();
    return $row ? (int)$row['user_id'] : null;
}
}

if (!function_exists('cr7_free_gift_finish_canva_notification')) {
function cr7_free_gift_finish_canva_notification(mysqli $db, string $token, bool $sent): bool
{
    $status = $sent ? 'sent' : 'pending';
    $stmt = $db->prepare("UPDATE cr7_free_gift_redemptions SET notification_status=?,notification_claimed_at=NULL
        WHERE request_token=? AND product_key='canva' AND status='delivered' AND notification_status='sending'");
    if (!$stmt) throw new RuntimeException('تعذر تحديث حالة إشعار Canva.');
    $stmt->bind_param('ss', $status, $token);
    $ok = $stmt->execute() && $stmt->affected_rows === 1;
    $stmt->close();
    return $ok;
}
}

if (!function_exists('cr7_free_gift_canva_completion_action')) {
function cr7_free_gift_canva_completion_action(string $status): string
{
    if ($status === 'awaiting_admin') return 'finalize';
    if ($status === 'delivered') return 'notify';
    return 'reject';
}
}

if (!function_exists('cr7_free_gift_complete_canva_request')) {
function cr7_free_gift_complete_canva_request(mysqli $db, string $token): ?int
{
    $db->begin_transaction();
    try {
        $stmt = $db->prepare("SELECT id,user_id,inventory_id,invites_used,status,customer_email_cipher FROM cr7_free_gift_redemptions
            WHERE request_token=? AND product_key='canva' FOR UPDATE");
        if (!$stmt) throw new RuntimeException('تعذر قراءة طلب Canva.');
        $stmt->bind_param('s', $token);
        if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر قراءة طلب Canva.'); }
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) { $db->commit(); return null; }
        $userId = (int)$row['user_id'];
        $action = cr7_free_gift_canva_completion_action((string)$row['status']);
        if ($action === 'notify') {
            $db->commit();
            return $userId;
        }
        if ($action !== 'finalize' || empty($row['customer_email_cipher'])) {
            $db->commit();
            return null;
        }
        $emailPayload = cr7_free_gift_decrypt((string)$row['customer_email_cipher']);
        if (!filter_var((string)($emailPayload['email'] ?? ''), FILTER_VALIDATE_EMAIL)) {
            $db->commit();
            return null;
        }
        $redemptionId = (int)$row['id'];
        $userId = (int)$row['user_id'];
        $inventoryId = (int)$row['inventory_id'];
        $uses = (int)$row['invites_used'];
        $claim = $db->prepare("UPDATE cr7_free_gift_redemptions SET status='delivering' WHERE id=? AND status='awaiting_admin'");
        if (!$claim) throw new RuntimeException('تعذر تثبيت طلب Canva.');
        $claim->bind_param('i', $redemptionId);
        if (!$claim->execute() || $claim->affected_rows !== 1) { $claim->close(); throw new RuntimeException('CANVA_REQUEST_ALREADY_CLAIMED'); }
        $claim->close();
        $consume = $db->prepare("UPDATE cr7_free_gift_inventory SET reserved_uses=reserved_uses-1,remaining_uses=remaining_uses-1,
            status=IF(remaining_uses-1<=0,'depleted','available') WHERE id=? AND reserved_uses>0 AND remaining_uses>0");
        if (!$consume) throw new RuntimeException('تعذر تحديث مخزون Canva.');
        $consume->bind_param('i', $inventoryId);
        if (!$consume->execute() || $consume->affected_rows !== 1) { $consume->close(); throw new RuntimeException('FREE_GIFT_STOCK_FINALIZE_FAILED'); }
        $consume->close();
        $invite = $db->prepare("UPDATE cr7_free_gift_invites SET status='used',used_at=NOW()
            WHERE referrer_id=? AND product_key='canva' AND status='reserved' ORDER BY id ASC LIMIT " . $uses);
        if (!$invite) throw new RuntimeException('تعذر تحديث دعوات Canva.');
        $invite->bind_param('i', $userId);
        if (!$invite->execute() || $invite->affected_rows !== $uses) { $invite->close(); throw new RuntimeException('FREE_GIFT_INVITE_FINALIZE_FAILED'); }
        $invite->close();
        $done = $db->prepare("UPDATE cr7_free_gift_redemptions SET status='delivered',delivered_at=NOW() WHERE id=? AND status='delivering'");
        if (!$done) throw new RuntimeException('تعذر إكمال طلب Canva.');
        $done->bind_param('i', $redemptionId);
        if (!$done->execute() || $done->affected_rows !== 1) { $done->close(); throw new RuntimeException('FREE_GIFT_REDEMPTION_FINALIZE_FAILED'); }
        $done->close();
        $db->commit();
        return $userId;
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}
}
}
