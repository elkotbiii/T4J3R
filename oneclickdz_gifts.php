<?php
/**
 * Gift-card order persistence and idempotent wallet settlement.
 * Card values and serials are never stored in the database or logs.
 */
if (!function_exists('oneclickdz_gift_bootstrap')) {
function oneclickdz_gift_bootstrap(mysqli $db): void
{
    $giftSql = "CREATE TABLE IF NOT EXISTS oneclickdz_gift_orders (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        reference VARCHAR(80) NOT NULL,
        product_id VARCHAR(100) NOT NULL,
        type_id VARCHAR(100) NOT NULL,
        product_title VARCHAR(160) NOT NULL,
        type_name VARCHAR(160) NOT NULL,
        quantity INT UNSIGNED NOT NULL,
        unit_price_usd_cents BIGINT UNSIGNED NOT NULL,
        total_usd_cents BIGINT UNSIGNED NOT NULL,
        provider_order_id VARCHAR(120) NULL,
        status VARCHAR(24) NOT NULL DEFAULT 'SUBMITTING',
        fulfilled_quantity INT UNSIGNED NOT NULL DEFAULT 0,
        refund_usd_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY oneclickdz_gift_reference_unique (reference),
        KEY oneclickdz_gift_user_created (user_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    $deliverySql = "CREATE TABLE IF NOT EXISTS oneclickdz_gift_deliveries (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        reference VARCHAR(80) NOT NULL,
        serial_hash CHAR(64) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY oneclickdz_gift_delivery_unique (reference, serial_hash),
        KEY oneclickdz_gift_delivery_user (user_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (!$db->query($giftSql) || !$db->query($deliverySql)) {
        throw new RuntimeException('تعذر تجهيز سجل بطاقات الهدايا.');
    }
}
}

if (!function_exists('oneclickdz_gift_order_begin')) {
function oneclickdz_gift_order_begin(mysqli $db, int $userId, string $reference, string $productId, string $typeId,
    string $productTitle, string $typeName, int $supplierUnitDzdCentimes, int $unitPriceUsdCents, int $quantity): array
{
    if ($userId <= 0) throw new InvalidArgumentException('gift_invalid_user_id');
    if (preg_match('/^CR7GIFT-[A-Z0-9-]{8,80}$/', $reference) !== 1) throw new InvalidArgumentException('gift_invalid_reference');
    if (preg_match('/^[a-zA-Z0-9_-]{1,100}$/', $productId) !== 1) throw new InvalidArgumentException('gift_invalid_product_id');
    if (preg_match('/^[a-zA-Z0-9_-]{1,100}$/', $typeId) !== 1) throw new InvalidArgumentException('gift_invalid_type_id');
    if ($quantity < 1 || $quantity > 10) throw new InvalidArgumentException('gift_invalid_quantity');
    if ($supplierUnitDzdCentimes <= 0) throw new InvalidArgumentException('gift_invalid_supplier_amount');
    if ($unitPriceUsdCents <= 0) throw new InvalidArgumentException('gift_invalid_customer_price');
    if ($unitPriceUsdCents > intdiv(PHP_INT_MAX, $quantity)) throw new InvalidArgumentException('gift_customer_total_overflow');
    $totalUsdCents = $unitPriceUsdCents * $quantity;
    if ($supplierUnitDzdCentimes > intdiv(PHP_INT_MAX, $quantity)) throw new InvalidArgumentException('قيمة الطلب أكبر من الحد المسموح.');
    $amountDzdCentimes = $supplierUnitDzdCentimes * $quantity;
    $db->begin_transaction();
    try {
        $debit = wallet_apply_in_transaction($db, $userId, $totalUsdCents, 'debit',
            'ocdz-gift-debit:' . substr(hash('sha256', $reference), 0, 48),
            'oneclickdz_gift', $reference, 'Gift card purchase');
        $service = 'gift';
        $status = 'PENDING';
        $providerId = null;
        $label = substr(trim($productTitle . ' · ' . $typeName), 0, 80);
        $order = $db->prepare("INSERT INTO oneclickdz_orders
            (user_id, service, reference, provider_order_id, status, amount_dzd_centimes, amount_usd_cents, destination_label)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        if (!$order) throw new RuntimeException('تعذر إنشاء سجل بطاقة الهدية.');
        $order->bind_param('issssiis', $userId, $service, $reference, $providerId, $status, $amountDzdCentimes, $totalUsdCents, $label);
        if (!$order->execute()) { $order->close(); throw new RuntimeException('تعذر حفظ سجل بطاقة الهدية.'); }
        $order->close();
        $gift = $db->prepare("INSERT INTO oneclickdz_gift_orders
            (user_id, reference, product_id, type_id, product_title, type_name, quantity, unit_price_usd_cents, total_usd_cents, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'SUBMITTING')");
        if (!$gift) throw new RuntimeException('تعذر حفظ تفاصيل بطاقة الهدية.');
        $gift->bind_param('isssssiii', $userId, $reference, $productId, $typeId, $productTitle, $typeName,
            $quantity, $unitPriceUsdCents, $totalUsdCents);
        if (!$gift->execute()) { $gift->close(); throw new RuntimeException('تعذر حفظ تفاصيل بطاقة الهدية.'); }
        $gift->close();
        $db->commit();
        return ['amount_usd_cents' => $totalUsdCents, 'wallet_balance_cents' => (int) $debit['balance_cents']];
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}
}

if (!function_exists('oneclickdz_gift_catalog_categories')) {
function oneclickdz_gift_catalog_categories(array $data): array
{
    $categories = $data['categories'] ?? [];
    if (!is_array($categories)) return [];
    return array_values(array_filter($categories, static function ($category): bool {
        return is_array($category) && trim((string) ($category['title'] ?? '')) !== ''
            && is_array($category['products'] ?? null);
    }));
}
}
if (!function_exists('oneclickdz_gift_product_types')) {
function oneclickdz_gift_product_types(array $data): array
{
    $types = $data['types'] ?? [];
    if (!is_array($types)) return [];
    return array_values(array_filter($types, static function ($type): bool {
        return is_array($type) && preg_match('/^[a-zA-Z0-9_-]{1,100}$/', (string) ($type['id'] ?? '')) === 1
            && is_numeric($type['price'] ?? null) && (float) $type['price'] > 0
            && (int) ($type['quantity'] ?? 0) > 0;
    }));
}
}
if (!function_exists('oneclickdz_gift_order_mark_unknown')) {
function oneclickdz_gift_order_mark_unknown(mysqli $db, int $userId, string $reference): void
{
    $stmt = $db->prepare("UPDATE oneclickdz_gift_orders SET status='UNKNOWN' WHERE user_id=? AND reference=?");
    if (!$stmt) throw new RuntimeException('تعذر حفظ حالة طلب بطاقة الهدية.');
    $stmt->bind_param('is', $userId, $reference);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر حفظ حالة طلب بطاقة الهدية.'); }
    $stmt->close();
    oneclickdz_order_update_status($db, $userId, $reference, 'UNKNOWN');
}
}

if (!function_exists('oneclickdz_gift_order_mark_unknown')) {
function oneclickdz_gift_order_mark_unknown(mysqli $db, int $userId, string $reference): void
{
    $stmt = $db->prepare("UPDATE oneclickdz_gift_orders SET status='UNKNOWN' WHERE user_id=? AND reference=?");
    if (!$stmt) throw new RuntimeException('تعذر حفظ حالة طلب بطاقة الهدية.');
    $stmt->bind_param('is', $userId, $reference);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر حفظ حالة طلب بطاقة الهدية.'); }
    $stmt->close();
    oneclickdz_order_update_status($db, $userId, $reference, 'UNKNOWN');
}
}
if (!function_exists('oneclickdz_gift_order_set_provider')) {
function oneclickdz_gift_order_set_provider(mysqli $db, int $userId, string $reference, string $providerOrderId, string $status = 'HANDLING'): void
{
    if (!preg_match('/^[a-zA-Z0-9_-]{1,120}$/', $providerOrderId)
        || !in_array($status, ['HANDLING', 'UNKNOWN', 'FULFILLED', 'PARTIALLY_FILLED', 'REFUNDED'], true)) {
        throw new InvalidArgumentException('بيانات استجابة مزود بطاقات الهدايا غير صالحة.');
    }
    $stmt = $db->prepare("UPDATE oneclickdz_gift_orders SET provider_order_id=?, status=? WHERE user_id=? AND reference=?");
    if (!$stmt) throw new RuntimeException('تعذر حفظ رقم طلب المزود.');
    $stmt->bind_param('ssis', $providerOrderId, $status, $userId, $reference);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر حفظ رقم طلب المزود.'); }
    $stmt->close();
    oneclickdz_order_update_status($db, $userId, $reference, $status, $providerOrderId);
}
}

if (!function_exists('oneclickdz_gift_order_settle')) {
function oneclickdz_gift_order_settle(mysqli $db, int $userId, string $reference, string $providerStatus, int $fulfilledQuantity): array
{
    $providerStatus = strtoupper($providerStatus);
    if (!in_array($providerStatus, ['HANDLING', 'FULFILLED', 'PARTIALLY_FILLED', 'REFUNDED', 'UNKNOWN'], true)) {
        throw new InvalidArgumentException('حالة بطاقة الهدية غير معروفة.');
    }
    $db->begin_transaction();
    try {
        $stmt = $db->prepare("SELECT quantity, unit_price_usd_cents, status FROM oneclickdz_gift_orders
            WHERE user_id=? AND reference=? LIMIT 1 FOR UPDATE");
        if (!$stmt) throw new RuntimeException('تعذر قراءة طلب بطاقة الهدية.');
        $stmt->bind_param('is', $userId, $reference);
        if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر قراءة طلب بطاقة الهدية.'); }
        $order = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$order) throw new RuntimeException('طلب بطاقة الهدية غير موجود.');
        $quantity = (int) $order['quantity'];
        $current = strtoupper((string) $order['status']);
        if (in_array($current, ['FULFILLED', 'PARTIALLY_FILLED', 'REFUNDED'], true)) {
            $db->commit();
            return ['status' => $current, 'duplicate' => true, 'refund_usd_cents' => 0];
        }
        if (in_array($providerStatus, ['HANDLING', 'UNKNOWN'], true)) {
            $db->commit();
            return ['status' => $providerStatus, 'duplicate' => false, 'refund_usd_cents' => 0];
        }
        $fulfilledQuantity = $providerStatus === 'FULFILLED' ? $quantity
            : ($providerStatus === 'REFUNDED' ? 0 : max(0, min($quantity, $fulfilledQuantity)));
        if ($providerStatus === 'PARTIALLY_FILLED' && $fulfilledQuantity >= $quantity) $providerStatus = 'FULFILLED';
        if ($providerStatus === 'PARTIALLY_FILLED' && $fulfilledQuantity === 0) $providerStatus = 'REFUNDED';
        $refund = ($quantity - $fulfilledQuantity) * (int) $order['unit_price_usd_cents'];
        if ($refund > 0) {
            wallet_apply_in_transaction($db, $userId, $refund, 'refund',
                'ocdz-gift-refund:' . substr(hash('sha256', $reference), 0, 48),
                'oneclickdz_gift', $reference, 'Gift card unfulfilled quantity refund');
        }
        $update = $db->prepare("UPDATE oneclickdz_gift_orders SET status=?, fulfilled_quantity=?, refund_usd_cents=?
            WHERE user_id=? AND reference=?");
        if (!$update) throw new RuntimeException('تعذر تحديث تسوية بطاقة الهدية.');
        $update->bind_param('siiis', $providerStatus, $fulfilledQuantity, $refund, $userId, $reference);
        if (!$update->execute()) { $update->close(); throw new RuntimeException('تعذر تحديث تسوية بطاقة الهدية.'); }
        $update->close();
        oneclickdz_order_update_status($db, $userId, $reference, $providerStatus);
        $db->commit();
        return ['status' => $providerStatus, 'duplicate' => false, 'refund_usd_cents' => $refund,
            'fulfilled_quantity' => $fulfilledQuantity];
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}
}

if (!function_exists('oneclickdz_gift_order_find')) {
function oneclickdz_gift_order_find(mysqli $db, int $userId, string $reference): ?array
{
    $stmt = $db->prepare("SELECT reference, product_id, type_id, product_title, type_name, quantity,
        unit_price_usd_cents, total_usd_cents, provider_order_id, status, fulfilled_quantity, refund_usd_cents
        FROM oneclickdz_gift_orders WHERE user_id=? AND reference=? LIMIT 1");
    if (!$stmt) throw new RuntimeException('تعذر البحث عن طلب بطاقة الهدية.');
    $stmt->bind_param('is', $userId, $reference);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر البحث عن طلب بطاقة الهدية.'); }
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}
}

if (!function_exists('oneclickdz_gift_card_dedupe_key')) {
function oneclickdz_gift_card_dedupe_key(array $card): ?string
{
    $serial = trim((string) ($card['serial'] ?? ''));
    if ($serial !== '') return $serial;
    $value = trim((string) ($card['value'] ?? ''));
    return $value === '' ? null : 'value-hash:' . hash('sha256', $value);
}
}
if (!function_exists('oneclickdz_gift_card_was_delivered')) {
function oneclickdz_gift_card_was_delivered(mysqli $db, int $userId, string $reference, string $serial): bool
{
    $hash = hash('sha256', $serial);
    $stmt = $db->prepare("SELECT id FROM oneclickdz_gift_deliveries WHERE user_id=? AND reference=? AND serial_hash=? LIMIT 1");
    if (!$stmt) throw new RuntimeException('تعذر التحقق من تسليم بطاقة الهدية.');
    $stmt->bind_param('iss', $userId, $reference, $hash);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر التحقق من تسليم بطاقة الهدية.'); }
    $found = (bool) $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $found;
}
}
if (!function_exists('oneclickdz_gift_card_mark_delivered')) {
function oneclickdz_gift_card_mark_delivered(mysqli $db, int $userId, string $reference, string $serial): void
{
    $hash = hash('sha256', $serial);
    $stmt = $db->prepare("INSERT IGNORE INTO oneclickdz_gift_deliveries (user_id, reference, serial_hash) VALUES (?, ?, ?)");
    if (!$stmt) throw new RuntimeException('تعذر حفظ تسليم بطاقة الهدية.');
    $stmt->bind_param('iss', $userId, $reference, $hash);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر حفظ تسليم بطاقة الهدية.'); }
    $stmt->close();
}
}
