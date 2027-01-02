<?php
require_once __DIR__ . '/cr7_levels.php';
require_once __DIR__ . '/store_pricing.php';
require_once __DIR__ . '/store_smm.php';
/**
 * CR7-DZ Store for Kilwa bot — S7SH recharge services store.
 * Adds: الخدمات ← 🛒 المتجر (أقسام ← خدمات ← عروض ← متطلبات وسعر ← دفع من الرصيد)
 * and an admin panel to manage the catalog, S7SH connection and orders.
 *
 * Requires: $db (mysqli), $rshq (array, saved with SETJSON), bot(), $joo (admin id).
 */

/* ------------------------------------------------------------------ */
/*  Low level helpers                                                  */
/* ------------------------------------------------------------------ */

function store_q(mysqli $db, string $sql, string $types = '', array $params = [])
{
    try {
        $stmt = $db->prepare($sql);
        if (!$stmt) {
            return false;
        }
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        if (!$stmt->execute()) {
            return false;
        }
        $res = $stmt->get_result();
        if ($res === false) {
            return true; // write query
        }
        $rows = [];
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        return $rows;
    } catch (Throwable $e) {
        return false;
    }
}

function store_one(mysqli $db, string $sql, string $types = '', array $params = [])
{
    $rows = store_q($db, $sql, $types, $params);
    return (is_array($rows) && isset($rows[0])) ? $rows[0] : null;
}

function store_esc(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Keep customer-supplied credentials and identifiers out of broadcast admin notifications. */
function store_admin_order_input_notice(array $inputs): string
{
    return $inputs
        ? "\n🛡️ بيانات العميل محفوظة في سجل الطلب ولا تُعرض ضمن إشعار الإدارة."
        : '';
}

function store_num($v): int
{
    return (int) round((float) $v);
}

/** Positive integer id coming from the provider (numeric package id). */
function store_is_int_id(string $v): bool
{
    return $v !== '' && preg_match('/^[0-9]+$/', $v) === 1;
}

function store_setting(mysqli $db, string $key, $default = '')
{
    $row = store_one($db, "SELECT `value` FROM store_settings WHERE `key`=?", 's', [$key]);
    return $row ? $row['value'] : $default;
}

/**
 * Real provider orders require an explicit Railway opt-in AND the admin toggle.
 * A stale database setting alone must never activate live purchases.
 */
function store_live_orders_enabled(mysqli $db): bool
{
    return defined('S7SH_LIVE')
        && (string) S7SH_LIVE === '1'
        && (string) store_setting($db, 'live_orders', '0') === '1';
}

function store_save_setting(mysqli $db, string $key, $value): void
{
    store_q(
        $db,
        "INSERT INTO store_settings (`key`,`value`) VALUES (?,?) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)",
        'ss',
        [$key, (string) $value]
    );
}

function store_balance(array $rshq, $uid): int
{
    return 0; // Legacy points are never read by the USD store.
}

/** Only products with an official supplier identifier and a verified USD cost may be sold. */
function store_verified_provider_sql(): string
{
    return "((provider='s7sh' AND provider_service_id IS NOT NULL AND provider_service_id<>'' AND cost_usd_cents>0)
        OR (provider='canboso' AND provider_service_id IS NOT NULL AND provider_service_id<>'' AND cost_usd_cents>0)
        OR (provider='smm' AND provider_service_id IS NOT NULL AND provider_service_id<>'' AND cost_usd_micros>0))";
}

function store_service_has_verified_provider_cost(array $service): bool
{
    $provider = strtolower((string) ($service['provider'] ?? ''));
    $providerId = trim((string) ($service['provider_service_id'] ?? ''));
    if ($providerId === '') return false;
    if (in_array($provider, ['s7sh', 'canboso'], true)) return (int) ($service['cost_usd_cents'] ?? 0) > 0;
    if ($provider === 'smm') return (int) ($service['cost_usd_micros'] ?? 0) > 0;
    return false;
}
function store_s7sh_support_only(string $name): bool
{
    $name = mb_strtolower(trim($name), 'UTF-8');
    foreach (['afk arena','tiktok','tik tok','qodar','art of conquest','doomsday','clash of clans','clash royale','palmon','rise of','zooba','warpath'] as $needle) {
        if (mb_strpos($name, $needle, 0, 'UTF-8') !== false) return true;
    }
    return false;
}
function store_s7sh_is_arza_live(string $name): bool
{
    return mb_strpos(mb_strtolower(trim($name), 'UTF-8'), 'arza live', 0, 'UTF-8') !== false;
}
function store_s7sh_public_visibility_sql(): string
{
    return '(' . store_verified_provider_sql() . " OR fulfillment_mode='support' OR availability_status='unavailable')";
}
function store_service_status_label(array $service): string
{
    if ((string) ($service['availability_status'] ?? 'available') !== 'available') return '🔴 غير متاحة';
    if ((string) ($service['fulfillment_mode'] ?? 'automatic') === 'support') return '📩 عبر الدعم';
    return '🟢 متاحة';
}
function store_service_status_style(array $service): string
{
    return (string) ($service['availability_status'] ?? 'available') === 'available' ? 'success' : 'danger';
}
function store_usd_money(int $cents): string
{
    return function_exists('wallet_format_usd') ? wallet_format_display_currency($cents)
        : '$' . intdiv(abs($cents), 100) . '.' . str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
}
/**
 * Parse provider USD decimals into integer 10^-10 USD units.
 *
 * S7SH quantity unit prices may carry 10 decimal places. Keeping those digits
 * until multiplying by the requested minimum quantity prevents valid unit
 * rates from being rounded down to zero cents before the quantity is applied.
 */
function store_usd_decimal_to_units_10dp($amount): int
{
    $raw = trim((string) $amount);
    if (!preg_match('/^(?:0|[1-9][0-9]{0,8})(?:\\.[0-9]{1,10})?$/', $raw)) return 0;
    $parts = explode('.', $raw, 2);
    $whole = (int) $parts[0];
    $scale = 10000000000;
    if ($whole > intdiv(PHP_INT_MAX - 9999999999, $scale)) return 0;
    $fraction = isset($parts[1]) ? (int) str_pad($parts[1], 10, '0') : 0;
    return ($whole * $scale) + $fraction;
}

/**
 * Backward-compatible six-decimal helpers retained for existing callers/tests.
 * New S7SH quantity imports should use the 10dp helpers above.
 */
function store_usd_decimal_to_micros($amount): int
{
    $raw = trim((string) $amount);
    if (!preg_match('/^(?:0|[1-9][0-9]{0,8})(?:\\.[0-9]{1,6})?$/', $raw)) return 0;
    return intdiv(store_usd_decimal_to_units_10dp($raw), 10000);
}

function store_usd_micros_to_cents(int $micros): int
{
    if ($micros <= 0) return 0;
    return intdiv($micros, 10000) + (($micros % 10000) > 0 ? 1 : 0);
}

function store_usd_unit_micros_to_cents(int $unitMicros, int $quantity): int
{
    if ($unitMicros <= 0 || $quantity <= 0) return 0;
    if ($unitMicros > intdiv(PHP_INT_MAX, $quantity)) {
        throw new OverflowException('USD provider cost overflow.');
    }
    $totalMicros = $unitMicros * $quantity;
    return store_usd_micros_to_cents($totalMicros);
}

function store_usd_units_10dp_to_cents(int $units): int
{
    if ($units <= 0) return 0;
    return intdiv($units, 100000000) + (($units % 100000000) > 0 ? 1 : 0);
}

function store_usd_unit_units_10dp_to_cents(int $unitUnits, int $quantity): int
{
    if ($unitUnits <= 0 || $quantity <= 0) return 0;
    if ($unitUnits > intdiv(PHP_INT_MAX, $quantity)) {
        throw new OverflowException('USD provider cost overflow.');
    }
    $totalUnits = $unitUnits * $quantity;
    return intdiv($totalUnits, 100000000) + (($totalUnits % 100000000) > 0 ? 1 : 0);
}

/**
 * Save a service-level USD price without assigning one price to a multi-offer
 * catalog. A single default offer may inherit the service price; multiple
 * offers must each be priced explicitly by an administrator.
 */
function store_set_service_price_usd(mysqli $db, int $serviceId, int $priceCents): void
{
    if ($serviceId <= 0 || $priceCents <= 0) {
        throw new InvalidArgumentException('Invalid service USD price.');
    }
    $service = store_service($db, $serviceId);
    $isSmm = (string) ($service['provider'] ?? '') === 'smm';
    $storedSalePrice = $isSmm ? store_smm_scale_cents($priceCents, 1) : $priceCents;
    store_q($db, "UPDATE store_services SET price_usd_cents=?, price_override_cents=? WHERE id=?", 'iii', [$storedSalePrice, $priceCents, $serviceId]);
    $count = store_one($db, "SELECT COUNT(*) AS c FROM store_offers WHERE service_id=?", 'i', [$serviceId]);
    if ((int) ($count['c'] ?? 0) === 1) {
        store_q($db, "UPDATE store_offers SET price_usd_cents=?, price_override_cents=? WHERE service_id=?", 'iii', [$storedSalePrice, $priceCents, $serviceId]);
    }
}

/** Admin gate: reuses the host bot's admins table / isAdmin() helper. */
function store_is_admin(mysqli $db, $uid): bool
{
    $owner = $GLOBALS['joo'] ?? null;
    if (is_scalar($owner) && (string) $owner !== '' && (string) $owner === (string) $uid) {
        return true;
    }
    if (isset($GLOBALS['kznn']) && $GLOBALS['kznn'] instanceof mysqli && function_exists('isAdmin')) {
        try {
            if (isAdmin($GLOBALS['kznn'], $uid)) {
                return true;
            }
        } catch (Throwable $e) {
            // fall through to the local check
        }
    }
    $row = store_one($db, "SELECT user_id FROM admins WHERE user_id=? LIMIT 1", 's', [(string) $uid]);
    return (bool) $row;
}

/** All bot admins, for order notifications. */
function store_admin_ids(mysqli $db): array
{
    $ids = [];
    $owner = $GLOBALS['joo'] ?? null;
    if (is_scalar($owner) && (string) $owner !== '') {
        $ids[] = (int) $owner;
    }
    $rows = store_q($db, "SELECT user_id FROM admins");
    if (is_array($rows)) {
        foreach ($rows as $r) {
            $id = (int) $r['user_id'];
            if ($id > 0 && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
    }
    return $ids;
}

/* ------------------------------------------------------------------ */
/*  Schema + defaults                                                  */
/* ------------------------------------------------------------------ */

function store_commit(mysqli $db): void
{
    // The host bot keeps a transaction open on every request; commit our
    // writes and re-open it so the host's own flow is unaffected.
    $db->commit();
    $db->begin_transaction();
}

function store_add_column(mysqli $db, string $table, string $column, string $ddl): void
{
    $exists = store_one(
        $db,
        "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
          WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1",
        'ss',
        [$table, $column]
    );
    if ($exists) {
        return;
    }
    try {
        if (!$db->query("ALTER TABLE `{$table}` ADD COLUMN {$ddl}")) {
            throw new RuntimeException('تعذر إضافة العمود ' . $table . '.' . $column . ': ' . $db->error);
        }
    } catch (Throwable $e) {
        // A concurrent webhook may have added the same column after our
        // INFORMATION_SCHEMA check. Suppress only that verified race.
        $verified = store_one(
            $db,
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1",
            'ss',
            [$table, $column]
        );
        if (!$verified) {
            throw new RuntimeException('فشلت ترقية قاعدة بيانات المتجر عند العمود ' . $table . '.' . $column . '.', 0, $e);
        }
    }
}

function store_ensure_checkout_key_unique(mysqli $db): void
{
    $lock = $db->query("SELECT GET_LOCK('kilwa_store_checkout_key_migration', 10) AS acquired");
    if (!$lock || (int) ($lock->fetch_assoc()['acquired'] ?? 0) !== 1) {
        throw new RuntimeException('تعذر الحصول على قفل ترقية مفاتيح طلبات المتجر.');
    }
    try {
        $column = $db->query("SELECT IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='store_orders' AND COLUMN_NAME='wallet_ledger_key' LIMIT 1");
        $columnInfo = $column ? $column->fetch_assoc() : null;
        if (!$columnInfo) {
            throw new RuntimeException('عمود مفتاح خصم الطلب غير موجود.');
        }

        $duplicates = $db->query("SELECT wallet_ledger_key
            FROM store_orders
            WHERE wallet_ledger_key IS NOT NULL AND wallet_ledger_key <> ''
            GROUP BY wallet_ledger_key HAVING COUNT(*) > 1 LIMIT 1");
        if (!$duplicates) throw new RuntimeException('تعذر فحص مفاتيح طلبات المتجر المكررة.');
        if ($duplicates->num_rows > 0) {
            throw new RuntimeException('توجد مفاتيح خصم مكررة في طلبات المتجر؛ أوقفنا ترقية قاعدة البيانات لحين تسويتها يدويًا.');
        }

        // Empty legacy values must become NULL so multiple old rows can coexist
        // under the unique key. Avoid an ALTER TABLE (implicit commit) on every
        // bot update once the column is already nullable.
        if (strtoupper((string) $columnInfo['IS_NULLABLE']) !== 'YES') {
            if (!$db->query("UPDATE store_orders SET wallet_ledger_key=NULL WHERE wallet_ledger_key=''")) {
                throw new RuntimeException('تعذر تنظيف مفاتيح الطلبات القديمة الفارغة.');
            }
            if (!$db->query("ALTER TABLE store_orders MODIFY wallet_ledger_key VARCHAR(120) NULL DEFAULT NULL")) {
                throw new RuntimeException('تعذر جعل مفاتيح الطلبات القديمة اختيارية.');
            }
        }

        // A composite UNIQUE index is not sufficient: the idempotency key
        // itself must be unique regardless of any additional indexed columns.
        $index = $db->query("SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='store_orders' AND NON_UNIQUE=0
            GROUP BY INDEX_NAME HAVING COUNT(*)=1
                AND SUM(COLUMN_NAME='wallet_ledger_key')=1 LIMIT 1");
        if (!$index) throw new RuntimeException('تعذر فحص قيد تفرد مفاتيح الطلبات.');
        if (!$index->fetch_assoc()) {
            if (!$db->query("ALTER TABLE store_orders ADD UNIQUE KEY uq_store_wallet_ledger_key (wallet_ledger_key)")) {
                throw new RuntimeException('تعذر فرض تفرد مفتاح خصم طلب المتجر.');
            }
        }
    } finally {
        $db->query("SELECT RELEASE_LOCK('kilwa_store_checkout_key_migration')");
    }
}

function store_bootstrap(mysqli $db): void
{
    // Always run idempotent additive migrations below. Older deployments may
    // already have boot_v=2 while lacking the newer USD columns.
    $ddl = function (string $sql) use ($db): void {
        if (!$db->query($sql)) {
            throw new RuntimeException('فشل تجهيز مخطط متجر الخدمات: ' . $db->error);
        }
    };
    $ddl("CREATE TABLE IF NOT EXISTS store_categories (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(120) NOT NULL,
        emoji VARCHAR(24) NOT NULL DEFAULT '',
        sort INT NOT NULL DEFAULT 0,
        active TINYINT(1) NOT NULL DEFAULT 1,
        UNIQUE KEY uq_store_cat_name (name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $ddl("CREATE TABLE IF NOT EXISTS store_services (
        id INT AUTO_INCREMENT PRIMARY KEY,
        category_id INT NOT NULL,
        name VARCHAR(200) NOT NULL,
        description TEXT,
        provider VARCHAR(20) NOT NULL DEFAULT 's7sh',
        provider_service_id VARCHAR(64) NULL DEFAULT NULL,
        price_points INT NOT NULL DEFAULT 0,
        cost_usd_cents INT NOT NULL DEFAULT 0,
        min_qty INT NOT NULL DEFAULT 1,
        max_qty INT NOT NULL DEFAULT 1,
        qty_step INT NOT NULL DEFAULT 1,
        requirements TEXT,
        active TINYINT(1) NOT NULL DEFAULT 1,
        sort INT NOT NULL DEFAULT 0,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_store_provider (provider, provider_service_id),
        KEY k_store_cat (category_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $ddl("CREATE TABLE IF NOT EXISTS store_offers (
        id INT AUTO_INCREMENT PRIMARY KEY,
        service_id INT NOT NULL,
        name VARCHAR(200) NOT NULL,
        qty INT NOT NULL DEFAULT 1,
        price_points INT NOT NULL DEFAULT 0,
        requirements TEXT,
        active TINYINT(1) NOT NULL DEFAULT 1,
        sort INT NOT NULL DEFAULT 0,
        KEY k_store_svc (service_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $ddl("CREATE TABLE IF NOT EXISTS store_orders (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT NOT NULL,
        service_id INT NOT NULL,
        offer_id INT NOT NULL DEFAULT 0,
        service_name VARCHAR(200) NOT NULL DEFAULT '',
        offer_name VARCHAR(200) NOT NULL DEFAULT '',
        qty INT NOT NULL DEFAULT 1,
        amount_points INT NOT NULL DEFAULT 0,
        status VARCHAR(24) NOT NULL DEFAULT 'pending',
        inputs TEXT,
        provider_order_uuid VARCHAR(64) NOT NULL DEFAULT '',
        provider_order_id VARCHAR(64) NOT NULL DEFAULT '',
        note VARCHAR(255) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY k_store_user (user_id),
        KEY k_store_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $ddl("CREATE TABLE IF NOT EXISTS store_settings (
        `key` VARCHAR(64) PRIMARY KEY,
        `value` LONGTEXT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $ddl("CREATE TABLE IF NOT EXISTS store_pricing_rules (
        provider VARCHAR(20) NOT NULL,
        category_id INT NOT NULL,
        markup_mode VARCHAR(12) NOT NULL DEFAULT 'percent',
        markup_value INT NOT NULL DEFAULT 2000,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (provider, category_id),
        KEY k_store_pricing_category (category_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    store_add_column($db, 'store_services', 'price_override_cents', 'price_override_cents INT NULL DEFAULT NULL');
    store_add_column($db, 'store_offers', 'price_override_cents', 'price_override_cents INT NULL DEFAULT NULL');
    // SMM provider rates can be fractional cents per 1,000 units. Keep exact
    // USD micros for cost calculations; final customer charges remain integer cents.
    store_add_column($db, 'store_services', 'cost_usd_micros', 'cost_usd_micros BIGINT NOT NULL DEFAULT 0');
    store_add_column($db, 'store_offers', 'cost_usd_micros', 'cost_usd_micros BIGINT NOT NULL DEFAULT 0');
    $ddl("ALTER TABLE store_services MODIFY provider_service_id VARCHAR(64) NULL DEFAULT NULL");

    // v2: real S7SH catalog (categories + packages) and live order tracking.
    store_add_column($db, 'store_categories', 'provider_category_id', 'provider_category_id BIGINT NULL DEFAULT NULL');
    store_add_column($db, 'store_categories', 'category_scope', "category_scope VARCHAR(24) NOT NULL DEFAULT 'market'");
    // Seed the six curated market sections before category migrations remap
    // legacy provider categories, even when the database is only partially populated.
    $defaults = [
        ['التطبيقات', '📱', 1],
        ['الألعاب', '🎮', 2],
        ['الجوال والاتصالات', '📶', 3],
        ['بطاقات الهدايا', '🎁', 4],
        ['الاشتراكات', '📺', 5],
        ['خدمات حصرية', '💎', 6],
    ];
    foreach ($defaults as $cat) {
        store_q($db, "INSERT IGNORE INTO store_categories (name,emoji,sort) VALUES (?,?,?)", 'ssi', $cat);
    }
    store_ensure_category_scope_indexes($db);
    store_migrate_provider_category_scopes($db);
    store_add_column($db, 'store_services', 'provider_category_id', 'provider_category_id BIGINT NULL DEFAULT NULL');
    store_migrate_s7sh_category_scope($db);
    store_migrate_legacy_smm_market_categories($db);
    store_migrate_s7sh_market_assignments_v1($db);
    store_add_column($db, 'store_services', 'image_url', 'image_url VARCHAR(500) NULL DEFAULT NULL');
    store_add_column($db, 'store_services', 'pricing_mode', "pricing_mode VARCHAR(24) NOT NULL DEFAULT ''");
    store_add_column($db, 'store_services', 'requires_code', 'requires_code TINYINT(1) NOT NULL DEFAULT 0');
    store_add_column($db, 'store_services', 'uid_field', 'uid_field VARCHAR(64) NULL DEFAULT NULL');
    store_add_column($db, 'store_services', 'fulfillment_mode', "fulfillment_mode VARCHAR(16) NOT NULL DEFAULT 'automatic'");
    store_add_column($db, 'store_services', 'availability_status', "availability_status VARCHAR(16) NOT NULL DEFAULT 'available'");
    store_add_column($db, 'store_services', 'admin_disabled', 'admin_disabled TINYINT(1) NOT NULL DEFAULT 0');
    store_add_column($db, 'store_offers', 'admin_disabled', 'admin_disabled TINYINT(1) NOT NULL DEFAULT 0');
    store_add_column($db, 'store_offers', 'provider', "provider VARCHAR(20) NOT NULL DEFAULT ''");
    store_add_column($db, 'store_offers', 'provider_package_id', 'provider_package_id BIGINT NULL DEFAULT NULL');
    store_add_column($db, 'store_offers', 'provider_section_id', 'provider_section_id VARCHAR(64) NULL DEFAULT NULL');
    store_add_column($db, 'store_offers', 'provider_option_id', 'provider_option_id VARCHAR(64) NULL DEFAULT NULL');
    store_add_column($db, 'store_offers', 'group_label', 'group_label VARCHAR(160) NULL DEFAULT NULL');
    store_add_column($db, 'store_offers', 'cost_usd_cents', 'cost_usd_cents INT NOT NULL DEFAULT 0');
    // DEV-2 additive USD price columns. Legacy points columns remain untouched.
    store_add_column($db, 'store_services', 'price_usd_cents', 'price_usd_cents INT NOT NULL DEFAULT 0');
    store_add_column($db, 'store_offers', 'price_usd_cents', 'price_usd_cents INT NOT NULL DEFAULT 0');
    store_add_column($db, 'store_orders', 'amount_usd_cents', 'amount_usd_cents INT NOT NULL DEFAULT 0');
    store_add_column($db, 'store_orders', 'completed_at', 'completed_at DATETIME NULL DEFAULT NULL');
    cr7_levels_bootstrap($db);
    store_add_column($db, 'store_orders', 'wallet_ledger_key', "wallet_ledger_key VARCHAR(120) NOT NULL DEFAULT ''");
    // A checkout idempotency key must be unique at the database boundary. This
    // prevents two concurrent Telegram callbacks from creating two provider orders
    // while wallet_apply_in_transaction correctly debits only once.
    store_ensure_checkout_key_unique($db);

    store_add_column($db, 'store_orders', 'provider_reference', 'provider_reference VARCHAR(64) NOT NULL DEFAULT \'\'');
    store_add_column($db, 'store_orders', 'provider_status', 'provider_status VARCHAR(24) NOT NULL DEFAULT \'\'');
    store_add_column($db, 'store_orders', 'provider_final', 'provider_final TINYINT(1) NOT NULL DEFAULT 0');
    store_add_column($db, 'store_orders', 'merchant_ref', 'merchant_ref VARCHAR(100) NOT NULL DEFAULT \'\'');
    store_add_column($db, 'store_orders', 'provider_total_minor', 'provider_total_minor INT NOT NULL DEFAULT 0');
    store_add_column($db, 'store_orders', 'provider_result', 'provider_result TEXT NULL DEFAULT NULL');
    store_add_column($db, 'store_orders', 'last_checked_at', 'last_checked_at DATETIME NULL DEFAULT NULL');
    // Fair Canboso exact-lookup rotation; unlike second-resolution timestamps,
    // this monotonic sequence cannot leave a batch tied at the front forever.
    store_add_column($db, 'store_orders', 'canboso_lookup_seq', 'canboso_lookup_seq BIGINT UNSIGNED NOT NULL DEFAULT 0');
    store_add_column($db, 'store_orders', 'proof_sent', 'proof_sent TINYINT(1) NOT NULL DEFAULT 0');
    store_add_column($db, 'store_orders', 'proof_sent_at', 'proof_sent_at DATETIME NULL DEFAULT NULL');
    store_add_column($db, 'store_orders', 'proof_sent_token', "proof_sent_token VARCHAR(64) NOT NULL DEFAULT ''");



    $defaults = [
        'base_url' => 'https://api.s7shapp.com/api/client/v1',
        'api_key' => '',
        'hmac_secret' => '',
        'live_orders' => '0',
    ];
    foreach ($defaults as $key => $value) {
        $exists = store_one($db, "SELECT `key` FROM store_settings WHERE `key`=?", 's', [$key]);
        if (!$exists) {
            store_save_setting($db, $key, $value);
        }
    }

    // Seed connection values from Railway variables on a fresh/rebuilt database.
    $envSeed = [
        'api_key' => defined('S7SH_API_KEY') ? S7SH_API_KEY : '',
        'hmac_secret' => defined('S7SH_HMAC_SECRET') ? S7SH_HMAC_SECRET : '',
        'base_url' => defined('S7SH_BASE_URL') ? S7SH_BASE_URL : '',
        'live_orders' => defined('S7SH_LIVE') ? S7SH_LIVE : '',
    ];
    foreach ($envSeed as $key => $value) {
        if ($value === '' || $value === null) {
            continue;
        }
        $current = (string) store_setting($db, $key, '');
        if ($current === '') {
            store_save_setting($db, $key, $value);
        }
    }

    store_save_setting($db, 'boot_v', '2');
    store_commit($db);
}

/* ------------------------------------------------------------------ */
/*  S7SH API client (Client API v1, HMAC-SHA256)                       */
/* ------------------------------------------------------------------ */

class StoreS7SH
{
    private string $base;
    private string $key;
    private string $secret;
    private string $basePath;

    public function __construct(string $base, string $key, string $secret)
    {
        $base = rtrim(trim($base), '/');
        if ($base === '') {
            $base = 'https://api.s7shapp.com/api/client/v1';
        }
        $path = (string) (parse_url($base, PHP_URL_PATH) ?: '');
        if (strpos($path, '/api/client/v1') === false) {
            $base .= '/api/client/v1';
            $path = '/api/client/v1';
        }
        $this->base = $base;
        $this->basePath = rtrim($path, '/');
        $this->key = trim($key);
        $this->secret = trim($secret);
    }

    public function configured(): bool
    {
        // The provider account is configured only when both Bearer and HMAC
        // credentials exist. HMAC is mandatory for this integration.
        return $this->key !== '' && $this->secret !== '';
    }

    private function headers(string $method, string $pathQuery, string $body): array
    {
        $headers = [
            'Authorization: Bearer ' . $this->key,
            'Accept: application/json',
        ];
        if ($body !== '') {
            $headers[] = 'Content-Type: application/json';
        }
        if ($this->secret !== '') {
            $timestamp = (string) time();
            $nonce = store_uuid();
            // S7SH signs the full path from /api/client/v1/ including the query.
            $canonical = implode("\n", [
                'S7SH-HMAC-V1',
                strtoupper($method),
                $this->basePath . $pathQuery,
                $timestamp,
                $nonce,
                hash('sha256', $body),
            ]);
            $signature = hash_hmac('sha256', $canonical, $this->secret);
            $headers[] = 'X-S7SH-Timestamp: ' . $timestamp;
            $headers[] = 'X-S7SH-Nonce: ' . $nonce;
            $headers[] = 'X-S7SH-Signature: sha256=' . $signature;
        }
        return $headers;
    }

    /** @return array{ok:bool,data:?array,error:?string,status:int,code:string} */
    public function request(string $method, string $path, array $query = [], ?array $payload = null, int $timeout = 25): array
    {
        if ($this->key === '' || $this->secret === '') {
            return [
                'ok' => false,
                'data' => null,
                'error' => 'إعداد اتصال S7SH غير مكتمل؛ يلزم مفتاح API وسر HMAC.',
                'status' => 0,
                'code' => 'hmac_not_configured',
            ];
        }
        $queryString = $query ? http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '';
        $pathQuery = $path . ($queryString !== '' ? '?' . $queryString : '');
        $body = $payload === null ? '' : json_encode($payload, JSON_UNESCAPED_UNICODE);
        $ch = curl_init($this->base . $pathQuery);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $this->headers($method, $pathQuery, (string) $body),
        ]);
        if ($body !== '') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            return ['ok' => false, 'data' => null, 'error' => 'تعذر الاتصال بـ S7SH: ' . $curlError, 'status' => 0, 'code' => 'network_error'];
        }
        $json = json_decode($raw, true);
        if (!is_array($json)) {
            return ['ok' => false, 'data' => null, 'error' => 'استجابة S7SH ليست JSON صالحًا (HTTP ' . $status . ')', 'status' => $status, 'code' => 'invalid_json'];
        }
        if ($status < 200 || $status >= 300 || ($json['success'] ?? null) !== true) {
            $message = $json['message'] ?? ('فشل S7SH HTTP ' . $status);
            return [
                'ok' => false,
                'data' => $json,
                'error' => (string) $message,
                'status' => $status,
                'code' => (string) ($json['code'] ?? 'http_error'),
            ];
        }
        return ['ok' => true, 'data' => $json, 'error' => null, 'status' => $status, 'code' => ''];
    }

    public function profile(): array
    {
        return $this->request('GET', '/profile', [], null, 12);
    }

    public function categories(): array
    {
        return $this->request('GET', '/categories', ['per_page' => 100], null, 20);
    }

    /** @return array{0: array, 1: ?string} */
    public function list_all_services(): array
    {
        $services = [];
        $page = 1;
        $lastPage = 1;
        do {
            $res = $this->request('GET', '/services', ['page' => $page, 'per_page' => 100], null, 30);
            if (!$res['ok']) {
                return [$services, $res['error']];
            }
            $data = $res['data']['data'] ?? [];
            if (!is_array($data)) {
                return [$services, 'تنسيق كتالوج S7SH غير متوافق مع API v1'];
            }
            foreach ($data as $item) {
                if (is_array($item)) {
                    $services[] = $item;
                }
            }
            $lastPage = (int) ($res['data']['meta']['last_page'] ?? 1);
            $page++;
        } while ($page <= $lastPage && $page <= 200);
        return [$services, null];
    }

    private function purchaseInput(?string $sectionId, ?string $optionId, array $input): array
    {
        if ($sectionId !== null && $sectionId !== '') {
            $input['_section_id'] = $sectionId;
        }
        if ($optionId !== null && $optionId !== '') {
            $input['_section_option_id'] = $optionId;
        }
        return $input;
    }

    public function quote(?int $serviceId, int $qty, ?int $packageId = null, array $input = [], ?string $sectionId = null, ?string $optionId = null): array
    {
        $body = ['service_id' => $serviceId, 'quantity' => $qty];
        if ($packageId !== null && $packageId > 0) {
            $body['package_id'] = $packageId;
        }
        $input = $this->purchaseInput($sectionId, $optionId, $input);
        if ($input) {
            $body['input_payload'] = $input;
        }
        return $this->request('POST', '/quote', [], $body);
    }

    public function create_order(
        int $serviceId,
        int $qty,
        string $uuid,
        int $maxTotalMinor,
        array $input,
        string $merchantOrderRef,
        string $merchantItemRef,
        ?int $packageId = null,
        ?string $sectionId = null,
        ?string $optionId = null,
        string $clientLabel = 'kilwa-store'
    ): array {
        $body = [
            'service_id' => $serviceId,
            'quantity' => $qty,
            'order_uuid' => $uuid,
            'max_total_minor' => $maxTotalMinor,
            'merchant_order_ref' => $merchantOrderRef,
            'merchant_item_ref' => $merchantItemRef,
            'client_label' => $clientLabel,
        ];
        if ($packageId !== null && $packageId > 0) {
            $body['package_id'] = $packageId;
        }
        $input = $this->purchaseInput($sectionId, $optionId, $input);
        if ($input) {
            $body['input_payload'] = $input;
        }
        return $this->request('POST', '/orders', [], $body, 35);
    }

    public function order_status(string $uuid, int $timeout = 20): array
    {
        return $this->request('GET', '/orders/' . rawurlencode($uuid), [], null, $timeout);
    }
}

function store_uuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function store_client(mysqli $db): ?StoreS7SH
{
    $key = trim((string) store_setting($db, 'api_key', ''));
    if ($key === '' && defined('S7SH_API_KEY')) {
        $key = trim((string) S7SH_API_KEY);
    }
    if ($key === '') {
        return null;
    }
    $secret = trim((string) store_setting($db, 'hmac_secret', ''));
    if ($secret === '' && defined('S7SH_HMAC_SECRET')) {
        $secret = trim((string) S7SH_HMAC_SECRET);
    }
    $base = trim((string) store_setting($db, 'base_url', ''));
    if ($base === '' && defined('S7SH_BASE_URL')) {
        $base = (string) S7SH_BASE_URL;
    }
    return new StoreS7SH($base, $key, $secret);
}

/**
 * Cached /profile call: the first screen shows the S7SH account and wallet.
 * @return array{ok:bool,data:array,error:string,code:string,status:int,cached:bool}
 */
function store_profile(mysqli $db, bool $force = false): array
{
    $cachedAt = (int) store_setting($db, 'profile_cached_at', '0');
    $cached = json_decode((string) store_setting($db, 'profile_cache', ''), true);
    if (!$force && $cachedAt > 0 && (time() - $cachedAt) < 120 && is_array($cached)) {
        return ['ok' => true, 'data' => $cached, 'error' => '', 'code' => '', 'status' => 200, 'cached' => true];
    }
    $client = store_client($db);
    if ($client === null) {
        return ['ok' => false, 'data' => [], 'error' => 'لم يُضبط مفتاح S7SH API بعد.', 'code' => 'not_configured', 'status' => 0, 'cached' => false];
    }
    $res = $client->profile();
    if (!$res['ok']) {
        return ['ok' => false, 'data' => [], 'error' => (string) $res['error'], 'code' => (string) ($res['code'] ?? ''), 'status' => (int) $res['status'], 'cached' => false];
    }
    $data = $res['data']['data'] ?? [];
    if (!is_array($data)) {
        $data = [];
    }
    store_save_setting($db, 'profile_cache', json_encode($data, JSON_UNESCAPED_UNICODE));
    store_save_setting($db, 'profile_cached_at', (string) time());
    store_commit($db);
    return ['ok' => true, 'data' => $data, 'error' => '', 'code' => '', 'status' => 200, 'cached' => false];
}

function store_connection_line(array $profile, bool $showBalance = false): string
{
    if (!$profile['ok']) {
        return '🔌 الاتصال: ❌ غير متاح — ' . store_esc(mb_substr($profile['error'], 0, 120));
    }
    $d = $profile['data'];
    $state = (string) ($d['state'] ?? '');
    $balance = (string) ($d['balance'] ?? '0.00');
    $mode = strtoupper((string) ($d['transport_mode'] ?? ''));
    $line = '🔌 الاتصال: ✅ متصل' . ($mode !== '' ? ' (' . $mode . ')' : '');
    if ($showBalance) {
        $line .= ' · الرصيد: <b>$' . store_esc($balance) . '</b>';
    }
    if ($state === 'frozen') {
        $line .= "\n⛔ الحساب مجمّد مؤقتًا — الشراء متوقف.";
    }
    if (!empty($d['low_balance'])) {
        $line .= $showBalance
            ? "\n⚠️ رصيد المتجر لدى S7SH منخفض — قد تتوقف الطلبات."
            : "\n⚠️ الشحن مباشر؛ قد يتأخر تنفيذ بعض الطلبات.";
    }
    return $line;
}

/* ------------------------------------------------------------------ */
/*  Catalog parsing / import from S7SH                                 */
/* ------------------------------------------------------------------ */

function store_parse_fields($service): array
{
    $fields = null;
    foreach (['order_fields', 'requirements', 'input_fields'] as $k) {
        if (isset($service[$k]) && is_array($service[$k])) {
            $fields = $service[$k];
            break;
        }
    }
    $out = [];
    if (!is_array($fields)) {
        return $out;
    }
    $i = 0;
    foreach ($fields as $f) {
        $i++;
        if (is_array($f)) {
            $label = trim((string) ($f['label'] ?? $f['name'] ?? $f['key'] ?? ('حقل ' . $i)));
            $key = trim((string) ($f['key'] ?? ('f' . $i)));
            $type = strtolower(trim((string) ($f['type'] ?? 'text')));
            $required = (bool) ($f['required'] ?? false);
            $options = [];
            if (isset($f['options']) && is_array($f['options'])) {
                foreach ($f['options'] as $opt) {
                    if (is_array($opt)) {
                        $ov = $opt['value'] ?? $opt['key'] ?? $opt['id'] ?? '';
                        $ol = $opt['label'] ?? $opt['name'] ?? $ov;
                        if ((string) $ov !== '') {
                            $options[] = ['value' => (string) $ov, 'label' => (string) $ol];
                        }
                    } elseif (is_scalar($opt)) {
                        $options[] = ['value' => (string) $opt, 'label' => (string) $opt];
                    }
                }
            }
            $minLength = isset($f['min_length']) && is_numeric($f['min_length']) ? (int) $f['min_length'] : 0;
            $maxLength = isset($f['max_length']) && is_numeric($f['max_length']) ? (int) $f['max_length'] : 5000;
            $placeholder = trim((string) ($f['placeholder'] ?? ''));
            $help = trim((string) ($f['help_text'] ?? ''));
        } else {
            $label = trim((string) $f);
            $key = 'f' . $i;
            $type = 'text';
            $required = true;
            $options = [];
            $minLength = 0;
            $maxLength = 5000;
            $placeholder = '';
            $help = '';
        }
        if ($label === '') {
            continue;
        }
        if (!in_array($type, ['text', 'number', 'phone', 'email', 'select'], true)) {
            $type = 'text';
        }
        $out[] = [
            'key' => $key !== '' ? $key : 'f' . $i,
            'label' => $label,
            'type' => $type,
            'required' => $required,
            'options' => $options,
            'min_length' => max(0, $minLength),
            'max_length' => max(1, $maxLength),
            'placeholder' => $placeholder,
            'help_text' => $help,
        ];
    }
    return $out;
}

function store_normalize_category_name(string $name): string
{
    $name = trim($name);
    $name = str_replace(['اللإشتراكات', 'الإشتراكات', 'الاشتراكات'], 'الاشتراكات', $name);
    return $name;
}

function store_category_emoji(string $name): string
{
    $map = [
        'التطبيقات' => '📱',
        'الألعاب' => '🎮',
        'الجوال والاتصالات' => '📶',
        'بطاقات الهدايا' => '🎁',
        'الاشتراكات' => '📺',
        'خدمات حصرية' => '💎',
        'أخرى' => '📦',
    ];
    return $map[$name] ?? '📦';
}

/**
 * Keep the provider's official product name while adding an Arabic label for
 * widely recognized services. Unknown names remain unchanged; never guess.
 */
/**
 * CR7 STORE premium Telegram emoji catalogue.
 * IDs are applied to HTML message text and supported Telegram keyboard buttons
 * through icon_custom_emoji_id (the bot owner must have Telegram Premium).
 */
function store_custom_emoji_catalog(): array
{
    return [
        ['💳','6039883573446584060',['redotpay','ريدوت باي','ريدوتباي']],
        ['🟡','6039582908555992947',['binance','بايننس','بينانس']],
        ['📮','6042014083383828495',['baridimob','بريدي موب','بريديموب']],
        ['💵','6039754827506918138',['usdt']],
        ['🔶','6039801591110837135',['bybit','بايبيت']],
        ['💻','5798713493259559634',['chatgpt plus','شاتجبتي']],
        ['🤖','6039449841879228393',['chatgpt','شات جبتي','شات جي بي تي']],
        ['✨','6039524497000767282',['gemini','جيميناي']],
        ['⚡','6039843041840209509',['grok','جروك']],
        ['🎬','6041785475159563756',['capcut','كاب كت']],
        ['🎵','6039425034148127030',['spotify','سبوتيفاي']],
        ['📺','6039416869415297229',['youtube','يوتيوب']],
        ['🍥','6041656832299113858',['crunchyroll','crunchyrool']],
        ['🍿','6039504203280296029',['amazon prime video','amazon prime','امازون برايم']],
        ['👻','6039695947800256643',['snapchat','سناب شات']],
        ['🎨','6039719024659542735',['canva','كانفا']],
        ['🌈','6039465647358878362',['picsart','بيسكارت']],
        ['🔺','6039617843819977804',['adobe express','ادوبي اكسبراس']],
        ['🔺','6039403172764589545',['adobe','ادوبي']],
        ['🧩','6039330931414670538',['figma','فيڨما','فيغما']],
        ['📝','6039334676626155763',['notion','نوشن']],
        ['📹','6039441732980973278',['zoom','زووم']],
        ['💼','6039439452353339970',['linkedin','ليندينك','لينكدإن']],
        ['🎓','6039430518821362916',['coursera','كورسيرا']],
        ['📚','6039328388794031848',['udemy','يوديمي']],
        ['🦉','6039599465654918993',['duolingo','دولينجو']],
        ['💻','6039365909628330651',['jetbrains','jetbraine','jetbrains edu']],
        ['💻','6039752826052158218',['replit','ريبلايت']],
        ['💗','6039566377226870814',['lovable','لوفابل']],
        ['📖','6039673120049079788',['elevenlabs reader','eleven labs reader','ايلافن لابس ريادر']],
        ['🧠','6039691506804071829',['muse ai','ميوز']],
        ['📄','6039753878319144456',['ilovepdf','i love pdf','اي لوف بي دي اف']],
        ['🔒','6039389647912575012',['nordvpn','nord vpn','نورد في بي ان']],
        ['🦈','6039503971352059456',['surfshark','سيرف شارك']],
        ['🔐','6039865547468840880',['protonvpn','proton vpn','بروتون في بي ان']],
        ['📽','5773965999074188332',['gamma','كاما gamma']],
        ['🎥','5771650663809295221',['kling','كلينغ']],
        ['⚡','5773751839119909083',['bolt.new','bolt new','بولت. نيو']],
        ['✳','5798399307811922055',['claude','كلاود اي']],
        ['🎵','5852442447505812822',['suno']],
        ['🎬','5852499798204096747',['higgsfield','هيكس فيلد']],
        ['🎬','5852645260156477961',['veo 3','فيو 3']],
        ['🤖','5852798448755025762',['mous ai','mouse ai','ماوس اي']],
        ['🎙','5852635003774575407',['wispr flow pro','wisper flow pro']],
        ['💻','5852977557481202226',['langsmith']],
        ['🔍','5852626431019853070',['pangram professional','pangram']],
        ['🌙','5850725409775165659',['kimi ai','kimi','كيمي اي']],
        ['🚂','5852457475596361993',['railway']],
        ['🛡','5852499970002789312',['sentry']],
        ['🦔','5852543886043390737',['posthog scale','posthog']],
        ['🐱','5852935818989020162',['github']],
        ['📩','5852865720827781711',['customer.io','customer io']],
        ['💬','5850255613367428606',['fin ai agent','fin ai']],
        ['🍓','5852584619513225402',['jam team','jam']],
        ['🎥','5852553996396405076',['supercut pro','supercut']],
        ['⌨','5852486715733712887',['text expander']],
        ['💳','5852738813134119002',['stripe atlas']],
        ['🏦','5852603294031028568',['mercury']],
        ['🎨','5852840230196880172',['framer pro','framer']],
        ['📱','5852592449238606047',['mobbin team','mobbin']],
        ['📖','5852667405007856404',['readwise']],
        ['🏟','5852466061235987599',['dazn']],
        ['📚','5850363086334076295',['scribd']],
        ['🎲','5852650865088799112',['wordwall pro','wordwall']],
        ['🛡','5852971140800062345',['expressvpn','express vpn']],
        ['🌐','5850345275104699954',['hostinger']],
        ['🐳','5852778593121215328',['deepseek']],
        // General CR7 STORE interface icons from the News Emoji pack (only context-matched text).
        ['👀','5210956306952758910',['عرض التفاصيل','معاينة','preview','details']],
        ['🙂','5461117441612462242',['أهلاً','مرحبا','welcome']],
        ['⚡','5456140674028019486',['فوري','سريع','instant','fast']],
        ['❗','5274099962655816924',['تنبيه','ملاحظة مهمة','notice']],
        ['‼️','5440660757194744323',['خطأ مهم','critical error']],
        ['❓','5436113877181941026',['مساعدة','سؤال','help','question']],
        ['⚠️','5447644880824181073',['تحذير','تنبيه','warning']],
        ['🌐','5447410659077661506',['اللغة','الموقع','الرابط','language','website','url']],
        ['💬','5443038326535759644',['الدعم','الدعم الفني','تواصل','اتصل بنا','محادثة','support','contact','customer service']],
        ['📊','5231200819986047254',['الإحصائيات','الإحصائيات','التقرير','السجل','تاريخ العمليات','statistics','report','history','transaction history']],
        ['🔼','5449683594425410231',['زيادة','صاعد','increase','up']],
        ['🔽','5447183459602669338',['انخفاض','نازل','decrease','down']],
        ['📈','5244837092042750681',['نمو','ارتفاع','growth','increase']],
        ['📉','5246762912428603768',['تراجع','انخفاض','decline','decrease']],
        ['✔️','5206607081334906820',['تم بنجاح','مكتمل','نجاح','تم التأكيد','تم الحفظ','success','completed','confirmed','saved']],
        ['❌','5210952531676504517',['فشل','غير صحيح','تعذر','مرفوض','ملغي','failed','invalid','rejected','cancelled']],
        ['🔔','5458603043203327669',['إشعار','تنبيه جديد','notification']],
        ['📌','5397782960512444700',['مهم','مثبت','ملاحظة']],
        ['💲','5409048419211682843',['الرصيد','رصيدك','رصيد المحفظة','المحفظة','المبلغ','قيمة','السعر','التكلفة','balance','wallet balance','amount','price','cost']],
        ['💱','5402186569006210455',['تحويل العملات','تحويل الرصيد','سعر الصرف','الدينار','الدولار','دج','exchange','currency','conversion','exchange rate']],
        ['➡️','5416117059207572332',['التالي','متابعة','استمرار','الخطوة التالية','next','continue','proceed']],
        ['🔥','5424972470023104089',['الأكثر طلباً','مميز','hot','popular']],
        ['💥','5276032951342088188',['عرض قوي','خصم كبير','deal']],
        ['🔍','5231012545799666522',['بحث','ابحث','search']],
        ['🛡','5251203410396458957',['آمن','حماية','secure','security']],
        ['🔗','5271604874419647061',['رابط','link']],
        ['🖥','5282843764451195532',['المتجر','الصفحة','store','page']],
        ['ℹ️','5334544901428229844',['معلومات','تفاصيل','information','details']],
        ['💯','5341498088408234504',['مضمون','كامل','100%']],
        ['🆕','5382357040008021292',['جديد','new']],
        ['🔜','5440621591387980068',['قريباً','قريبا','soon']],
        ['📍','5391032818111363540',['الموقع','العنوان','location','address']],
        ['💎','5427168083074628963',['حصري','مميز','premium','exclusive']],
        ['⭐','5438496463044752972',['مفضل','تقييم','favorite','rating']],
        ['👑','5217822164362739968',['VIP','ملكي','premium']],
        ['✉️','5253742260054409879',['رسالة','البريد','message','email']],
        ['🔒','5296369303661067030',['مقفل','محمي','secure','locked']],
        ['⚙️','5341715473882955310',['الإعدادات','إعدادات','تفضيلات','settings','preferences']],
        ['⬇️','5406745015365943482',['تحميل','تنزيل','download']],
        ['🗓','5413879192267805083',['التاريخ','الموعد','date','schedule']],
        ['💡','5422439311196834318',['نصيحة','اقتراح','فكرة','tip','idea']],
        ['🥇','5440539497383087970',['الأول','المركز الأول','first']],
        ['🥈','5447203607294265305',['الثاني','المركز الثاني','second']],
        ['🥉','5453902265922376865',['الثالث','المركز الثالث','third']],
        ['🆓','5406756500108501710',['مجاني','مجانًا','بدون مقابل','free','no charge']],
        ['🚨','5395695537687123235',['عاجل','مشكلة','urgent','alert']],
        ['🛍','5406683434124859552',['تخفيض','خصم','sale','discount']],
        ['🏠','5416041192905265756',['الرئيسية','الصفحة الرئيسية','القائمة الرئيسية','home','main menu']],
        ['🎉','5461151367559141950',['تهانينا','مبروك','تمت العملية','congratulations']],
    ];
}


/** Return the matching app custom-emoji ID for subscription category tiles. */
function store_product_custom_emoji_id(string $name): string
{
    $normalized = mb_strtolower(trim($name), 'UTF-8');
    // Only the app/product entries at the start of the catalogue are valid here.
    foreach (array_slice(store_custom_emoji_catalog(), 0, 68) as [$emoji, $id, $needles]) {
        foreach ($needles as $needle) {
            if ($needle !== '' && mb_strpos($normalized, mb_strtolower($needle, 'UTF-8')) !== false) {
                return (string) $id;
            }
        }
    }
    return '';
}

/**
 * Resolve a Telegram Premium custom emoji ID for a button from its semantic label.
 * The catalogue IDs are shared with the custom emoji renderer used in message text.
 */
function store_button_custom_emoji_id(string $label): string
{
    $normalized = mb_strtolower(trim($label), 'UTF-8');
    if ($normalized === '') {
        return '';
    }

    $catalog = store_custom_emoji_catalog();
    foreach ($catalog as [$emoji, $id, $needles]) {
        foreach ($needles as $needle) {
            $needle = mb_strtolower(trim((string) $needle), 'UTF-8');
            if ($needle !== '' && mb_strpos($normalized, $needle) !== false) {
                return (string) $id;
            }
        }
    }

    // General-purpose interface meanings mapped to the matching icons in the
    // existing CR7 custom-emoji pack (use the generic UI entry, not a product logo).
    $semanticIcons = [
        '💲' => ['المحفظة', 'wallet', 'balance', 'الرصيد', 'السعر', 'المبلغ'],
        '💱' => ['العملة', 'currency', 'exchange', 'تحويل العملات'],
        '🖥' => ['المنتجات', 'المنتج', 'المتجر', 'catalog', 'products', 'store'],
        '➡️' => ['التالي', 'متابعة', 'next', 'continue'],
        '⚙️' => ['الإعدادات', 'اعدادات', 'settings'],
        '❓' => ['مساعدة', 'help', 'سؤال'],
        '💬' => ['الدعم', 'تواصل', 'support', 'contact'],
        '🏠' => ['الرئيسية', 'home', 'main menu'],
        '📊' => ['الإحصائيات', 'احصائيات', 'statistics', 'stats'],
        '🆓' => ['مجاني', 'free'],
        '🎁' => ['دعوة', 'الدعوات', 'referral', 'invite'],
        '✔️' => ['تأكيد', 'حفظ', 'تم', 'confirm', 'save', 'success'],
        '❌' => ['إلغاء', 'الغاء', 'رفض', 'cancel', 'reject'],
        '🌐' => ['اللغة', 'language', 'internet', 'الإنترنت'],
        '💳' => ['شحن', 'إيداع', 'ايداع', 'top up', 'deposit', 'recharge', 'payment', 'دفع'],
    ];
    foreach ($semanticIcons as $symbol => $terms) {
        foreach ($terms as $term) {
            if (mb_strpos($normalized, mb_strtolower($term, 'UTF-8')) === false) {
                continue;
            }
            // The catalogue contains product-specific and generic variants;
            // retain the last matching ID, which is the general UI icon.
            $matchedId = '';
            foreach ($catalog as [$catalogEmoji, $catalogId]) {
                if ($catalogEmoji === $symbol) {
                    $matchedId = (string) $catalogId;
                }
            }
            if ($matchedId !== '') {
                return $matchedId;
            }
        }
    }

    return '';
}

/** Wrap only a product/payment icon immediately followed by its matching name. */
function store_apply_custom_emoji_html(string $text): string
{
    foreach (store_custom_emoji_catalog() as [$emoji, $id, $names]) {
        foreach ($names as $name) {
            $pattern = '/(' . preg_quote($emoji, '/') . ')(?=\\s*[^\\n<]{0,90}?' . preg_quote($name, '/') . ')/iu';
            $text = preg_replace_callback($pattern, static function ($m) use ($id) {
                return '<tg-emoji emoji-id="' . $id . '">' . $m[1] . '</tg-emoji>';
            }, $text) ?? $text;
        }
    }
    return $text;
}

function store_display_name(string $name): string
{
    $name = trim($name);
    $normalized = mb_strtolower($name, 'UTF-8');
    // Broad bilingual dictionary for categories, apps, games and digital products.
    // The provider's original English name is always preserved after the Arabic label.
    $aliases = [
        'الألعاب' => ['games', 'gaming'],
        'التطبيقات' => ['applications', 'apps', 'software'],
        'الجوال والاتصالات' => ['mobile & communication', 'mobile services', 'telecom', 'communication'],
        'بطاقات الهدايا' => ['gift cards', 'giftcard'],
        'الاشتراكات' => ['subscriptions', 'subscription'],
        'الخدمات الحصرية' => ['exclusive services', 'premium services'],
        'فري فاير' => ['free fire', 'freefire'],
        'ببجي موبايل' => ['pubg mobile', 'pubg'],
        'كول أوف ديوتي موبايل' => ['call of duty mobile', 'cod mobile'],
        'موبايل ليجندز' => ['mobile legends', 'mlbb'],
        'جينشن إمباكت' => ['genshin impact'],
        'فورتنايت' => ['fortnite'],
        'ماينكرافت' => ['minecraft'],
        'روبلوكس' => ['roblox'],
        'كلاش أوف كلانس' => ['clash of clans'],
        'كلاش رويال' => ['clash royale'],
        'إي إيه سبورتس إف سي' => ['ea sports fc', 'fifa mobile', 'fc mobile'],
        'أبيكس ليجندز' => ['apex legends'],
        'فري فاير ماكس' => ['free fire max'],
        'فالورانت' => ['valorant'],
        'ليج أوف ليجندز' => ['league of legends', 'wild rift'],
        'ستيم' => ['steam'],
        'بلايستيشن' => ['playstation', 'psn', 'ps plus'],
        'إكس بوكس' => ['xbox', 'game pass'],
        'تيك توك' => ['tiktok'],
        'إنستغرام' => ['instagram'],
        'فيسبوك' => ['facebook'],
        'يوتيوب' => ['youtube'],
        'تيليجرام' => ['telegram'],
        'واتساب' => ['whatsapp'],
        'سناب شات' => ['snapchat'],
        'إكس' => ['twitter', ' x '],
        'تويتش' => ['twitch'],
        'ديسكورد' => ['discord'],
        'نتفلكس' => ['netflix'],
        'سبوتيفاي' => ['spotify'],
        'شاهد' => ['shahid'],
        'ديزني بلس' => ['disney plus', 'disney+'],
        'أمازون برايم' => ['amazon prime'],
        'آبل' => ['apple'],
        'جوجل' => ['google'],
        'مايكروسوفت' => ['microsoft'],
        'كانفا' => ['canva'],
        'كاب كت' => ['capcut'],
        'تروكولر' => ['truecaller'],
        'كوينبيس' => ['coinbase'],
        'بينانس' => ['binance'],
        'باي بال' => ['paypal'],
        'بطاقات آيتونز' => ['itunes', 'app store'],
        'بطاقات جوجل بلاي' => ['google play'],
        'بطاقات أمازون' => ['amazon gift'],
        'بطاقات روبلوكس' => ['robux'],
    ];
    foreach ($aliases as $arabic => $needles) {
        foreach ($needles as $needle) {
            if (mb_strpos($normalized, mb_strtolower($needle, 'UTF-8')) !== false) {
                if (mb_strpos($normalized, mb_strtolower($arabic, 'UTF-8')) === false) {
                    $name = $arabic . ' | ' . $name;
                }
                break 2;
            }
        }
    }
    // Prefix the matching catalogue icon while preserving the provider's original name.
    foreach (store_custom_emoji_catalog() as [$emoji, $customId, $needles]) {
        foreach ($needles as $needle) {
            if (mb_strpos($normalized, mb_strtolower($needle, 'UTF-8')) !== false) {
                if (mb_strpos($name, $emoji, 0, 'UTF-8') !== 0) $name = $emoji . ' ' . $name;
                break 2;
            }
        }
    }
    return $name;
}

/** Return an English-only label for digital subscription app categories. */
function store_subscription_english_name(string $name): string
{
    $display = trim(store_display_name($name));
    $parts = preg_split('/\\s*\\|\\s*/u', $display) ?: [];
    foreach ($parts as $part) {
        $part = trim($part);
        if ($part !== '' && preg_match('/[A-Za-z]/', $part)) {
            $part = preg_replace('/[\\x{0600}-\\x{06FF}\\x{0750}-\\x{077F}\\x{08A0}-\\x{08FF}]+/u', '', $part) ?? $part;
            return trim(preg_replace('/\\s{2,}/u', ' ', $part) ?? $part);
        }
    }

    $known = [
        'شات جي بي تي' => 'ChatGPT', 'تشات جي بي تي' => 'ChatGPT',
        'كلاود' => 'Claude', 'جيميني' => 'Gemini', 'جروك' => 'Grok',
        'كاب كت' => 'CapCut', 'كانفا' => 'Canva', 'أدوبي' => 'Adobe',
        'جيم سباارك' => 'Genspark', 'جنس بارك' => 'Genspark',
        'جيميل' => 'Gmail', 'لينكدإن' => 'LinkedIn', 'لينكد ان' => 'LinkedIn',
        'فيسبوك' => 'Facebook', 'تيك توك' => 'TikTok', 'تيليجرام' => 'Telegram',
        'يوتيوب' => 'YouTube', 'نتفلكس' => 'Netflix', 'سبوتيفاي' => 'Spotify',
        'أمازون' => 'Amazon', 'مايكروسوفت' => 'Microsoft', 'آبل' => 'Apple',
        'ديسكورد' => 'Discord', 'نوشن' => 'Notion', 'زوم' => 'Zoom',
    ];
    $key = mb_strtolower(trim($name), 'UTF-8');
    return $known[$key] ?? $display;
}

/** Pull the official S7SH categories and keep their ids on the local rows. */
function store_sync_categories(mysqli $db, StoreS7SH $client): array
{
    $res = $client->categories();
    if (!$res['ok']) return [0, (string) $res['error']];
    $rows = $res['data']['data'] ?? [];
    if (!is_array($rows)) return [0, 'تنسيق أقسام S7SH غير متوافق.'];
    $saved = 0;
    $sort = 0;
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        $providerId = (int) ($row['id'] ?? 0);
        $name = store_normalize_category_name((string) ($row['name'] ?? ''));
        if ($providerId <= 0 || $name === '') continue;
        $sort++;
        $local = store_one($db, "SELECT * FROM store_categories WHERE provider_category_id=? AND category_scope='s7sh' LIMIT 1", 'i', [$providerId]);
        if (!$local) $local = store_one($db, "SELECT * FROM store_categories WHERE name=? AND category_scope='s7sh' LIMIT 1", 's', [$name]);
        if ($local) {
            $emoji = trim((string) ($local['emoji'] ?? ''));
            if ($emoji === '') $emoji = store_category_emoji($name);
            store_q($db, "UPDATE store_categories SET name=?,emoji=?,provider_category_id=?,sort=?,active=1,category_scope='s7sh' WHERE id=?",
                'ssiii', [$name,$emoji,$providerId,$sort,(int)$local['id']]);
        } else {
            store_q($db, "INSERT INTO store_categories (name,emoji,sort,active,provider_category_id,category_scope) VALUES (?,?,?,1,?,'s7sh')",
                'ssii', [$name,store_category_emoji($name),$sort,$providerId]);
        }
        $saved++;
    }
    store_commit($db);
    return [$saved, ''];
}

function store_ensure_category_scope_indexes(mysqli $db): void
{
    $old = store_one($db, "SELECT COUNT(*) AS c FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='store_categories' AND INDEX_NAME='uq_store_cat_name'");
    if ((int)($old['c'] ?? 0) > 0) {
        if (!$db->query("ALTER TABLE store_categories DROP INDEX uq_store_cat_name")) {
            throw new RuntimeException('تعذر فصل فهرس أسماء الأقسام القديمة: ' . $db->error);
        }
    }
    $new = store_one($db, "SELECT COUNT(*) AS c FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='store_categories' AND INDEX_NAME='uq_store_cat_scope_name'");
    if ((int)($new['c'] ?? 0) === 0 && !$db->query("ALTER TABLE store_categories ADD UNIQUE KEY uq_store_cat_scope_name (category_scope,name)")) {
        throw new RuntimeException('تعذر إنشاء فهرس نطاقات الأقسام: ' . $db->error);
    }
}

/** Move legacy social-network sections to SMM and remove their stale market copies. */
function store_migrate_legacy_smm_market_categories(mysqli $db): void
{
    $done = store_one($db, "SELECT value FROM store_settings WHERE `key`='legacy_smm_market_cleanup_v2' LIMIT 1");
    if ($done && (string)($done['value'] ?? '') === '1') return;

    $legacyTokens = [
        'bigo live','facebook','instagram','kwai','snapchat','spotify','telegram','threads',
        'tiktok','twitter','whatsapp','youtube','فيسبوك','انستغرام','إنستغرام','انستجرام',
        'سناب شات','سبوتيفاي','تلغرام','تيليجرام','تيك توك','واتساب','يوتيوب','إكس','اكس',
    ];
    $rows = store_q($db, "SELECT id,name FROM store_categories
        WHERE category_scope='market' AND provider_category_id IS NULL ORDER BY id") ?: [];
    foreach ($rows as $row) {
        $oldId = (int)$row['id'];
        $name = store_normalize_category_name((string)$row['name']);
        $lower = mb_strtolower($name, 'UTF-8');
        $isLegacySmm = false;
        foreach ($legacyTokens as $token) {
            if (mb_strpos($lower, mb_strtolower($token, 'UTF-8')) !== false) { $isLegacySmm = true; break; }
        }
        $existingSmm = store_one($db, "SELECT id FROM store_categories WHERE name=? AND category_scope='smm' LIMIT 1", 's', [$name]);
        if (!$isLegacySmm && !$existingSmm) continue;

        $smmTargetId = (int)($existingSmm['id'] ?? 0);
        if ($smmTargetId <= 0) $smmTargetId = store_category_id_for_name($db, $name, 'smm');
        if ($smmTargetId > 0 && $smmTargetId !== $oldId) {
            store_q($db, "INSERT IGNORE INTO store_pricing_rules (provider,category_id,markup_mode,markup_value,updated_at) SELECT 'smm',?,markup_mode,markup_value,updated_at FROM store_pricing_rules WHERE provider='smm' AND category_id=?", 'ii', [$smmTargetId,$oldId]);
            store_q($db, "DELETE FROM store_pricing_rules WHERE provider='smm' AND category_id=?", 'i', [$oldId]);
            store_q($db, "UPDATE store_services SET category_id=? WHERE category_id=? AND provider='smm'", 'ii', [$smmTargetId,$oldId]);
        }

        $remaining = (int)(store_one($db, "SELECT COUNT(*) AS c FROM store_services WHERE category_id=?", 'i', [$oldId])['c'] ?? 0);
        if ($remaining === 0 && $smmTargetId !== $oldId) {
            store_q($db, "DELETE FROM store_pricing_rules WHERE category_id=?", 'i', [$oldId]);
            store_q($db, "DELETE FROM store_categories WHERE id=? AND category_scope='market'", 'i', [$oldId]);
        } elseif ($smmTargetId === $oldId) {
            store_q($db, "UPDATE store_categories SET category_scope='smm' WHERE id=?", 'i', [$oldId]);
        }
    }
    store_q($db, "INSERT INTO store_settings (`key`,`value`) VALUES ('legacy_smm_market_cleanup_v2','1') ON DUPLICATE KEY UPDATE `value`='1'");
    store_commit($db);
}

/** Keep S7SH provider taxonomy internal; customer-facing market sections stay curated. */
// Provider category IDs are metadata, never public marketplace category rows.
function store_migrate_s7sh_category_scope(mysqli $db): void
{
    $done = store_one($db, "SELECT value FROM store_settings WHERE `key`='s7sh_category_scope_v1' LIMIT 1");
    if ($done && (string)($done['value'] ?? '') === '1') return;
    $market = store_categories($db, false, 'market');
    $rows = store_q($db, "SELECT id,name,provider_category_id FROM store_categories WHERE provider_category_id IS NOT NULL AND category_scope='market' ORDER BY id") ?: [];
    foreach ($rows as $row) {
        $oldId = (int)$row['id'];
        $name = store_normalize_category_name((string)$row['name']);
        if ($name === '') continue;
        $targetId = 0;
        foreach ($market as $candidate) {
            if (store_normalize_category_name((string)$candidate['name']) === $name) { $targetId = (int)$candidate['id']; break; }
        }
        if ($targetId <= 0 && $market) $targetId = store_guess_category($db, $name, $market);
        if ($targetId <= 0 && $market) $targetId = store_default_market_category_id($db, $market);
        if ($targetId > 0) {
            store_q($db, "INSERT IGNORE INTO store_pricing_rules (provider,category_id,markup_mode,markup_value,updated_at) SELECT 's7sh',?,markup_mode,markup_value,updated_at FROM store_pricing_rules WHERE provider='s7sh' AND category_id=?", 'ii', [$targetId,$oldId]);
            store_q($db, "DELETE FROM store_pricing_rules WHERE provider='s7sh' AND category_id=?", 'i', [$oldId]);
            store_q($db, "UPDATE store_services SET category_id=? WHERE provider='s7sh' AND provider_category_id=?", 'ii', [$targetId,(int)$row['provider_category_id']]);
        }
        store_q($db, "UPDATE store_categories SET category_scope='s7sh' WHERE id=?", 'i', [$oldId]);
    }
    store_q($db, "INSERT INTO store_settings (`key`,`value`) VALUES ('s7sh_category_scope_v1','1') ON DUPLICATE KEY UPDATE `value`='1'");
    store_commit($db);
}

/** Move existing provider-linked rows into isolated namespaces without deleting services or pricing. */
function store_migrate_provider_category_scopes(mysqli $db): void
{
    $done = store_one($db, "SELECT value FROM store_settings WHERE `key`='category_scope_migration_v1' LIMIT 1");
    if ($done && (string)($done['value'] ?? '') === '1') return;
    foreach (['smm' => 'smm', 'canboso' => 'subscriptions'] as $provider => $scope) {
        $rows = store_q($db, "SELECT DISTINCT c.name,c.emoji,c.sort FROM store_services s INNER JOIN store_categories c ON c.id=s.category_id WHERE s.provider=? ORDER BY c.sort,c.id", 's', [$provider]) ?: [];
        foreach ($rows as $row) {
            $name = store_normalize_category_name((string)$row['name']);
            if ($name === '') continue;
            store_q($db, "INSERT INTO store_categories (name,emoji,sort,active,category_scope) VALUES (?,?,?,1,?) ON DUPLICATE KEY UPDATE emoji=IF(emoji='',VALUES(emoji),emoji)", 'ssis', [$name, (string)($row['emoji'] ?? store_category_emoji($name)), (int)($row['sort'] ?? 99), $scope]);
            $target = store_one($db, "SELECT id FROM store_categories WHERE name=? AND category_scope=? LIMIT 1", 'ss', [$name, $scope]);
            if ($target) {
                // Carry provider-specific markup to the new scoped category before moving services.
                store_q($db, "INSERT IGNORE INTO store_pricing_rules (provider,category_id,markup_mode,markup_value,updated_at) SELECT provider,?,markup_mode,markup_value,updated_at FROM store_pricing_rules WHERE provider=? AND category_id IN (SELECT id FROM (SELECT c2.id FROM store_categories c2 WHERE c2.name=? AND c2.category_scope='market') legacy)", 'iss', [(int)$target['id'], $provider, $name]);
                store_q($db, "DELETE FROM store_pricing_rules WHERE provider=? AND category_id IN (SELECT id FROM (SELECT c2.id FROM store_categories c2 WHERE c2.name=? AND c2.category_scope='market') legacy)", 'ss', [$provider, $name]);
                store_q($db, "UPDATE store_services SET category_id=? WHERE provider=? AND category_id IN (SELECT id FROM (SELECT c2.id FROM store_categories c2 WHERE c2.name=? AND c2.category_scope='market') legacy)", 'iss', [(int)$target['id'], $provider, $name]);
            }
        }
    }
    store_q($db, "INSERT INTO store_settings (`key`,`value`) VALUES ('category_scope_migration_v1','1') ON DUPLICATE KEY UPDATE `value`='1'");
    store_commit($db);
}

function store_category_id_for_name(mysqli $db, string $name, string $scope = 'market'): int
{
    if (!in_array($scope, ['market', 'smm', 'subscriptions'], true)) $scope = 'market';
    $name = store_normalize_category_name($name);
    $row = store_one($db, "SELECT id FROM store_categories WHERE name=? AND category_scope=? LIMIT 1", 'ss', [$name, $scope]);
    if ($row) return (int) $row['id'];
    store_q($db, "INSERT INTO store_categories (name,emoji,sort,active,category_scope) VALUES (?,?,?,1,?)", 'ssis', [$name, store_category_emoji($name), 99, $scope]);
    return (int) $db->insert_id;
}

function store_category_id_for_provider(mysqli $db, int $providerId, string $name, array $categories): int
{
    if ($providerId > 0) {
        $row = store_one($db, "SELECT name FROM store_categories WHERE provider_category_id=? AND category_scope='s7sh' LIMIT 1", 'i', [$providerId]);
        if ($row && trim((string)$row['name']) !== '') $name = (string)$row['name'];
    }
    foreach ($categories as $cat) {
        if (store_normalize_category_name((string)$cat['name']) === store_normalize_category_name($name)) return (int)$cat['id'];
    }
    $target = store_guess_category($db, $name, $categories);
    return $target > 0 ? $target : store_default_market_category_id($db, $categories);
}

function store_default_market_category_id(mysqli $db, array $categories): int
{
    foreach ($categories as $cat) {
        if (store_normalize_category_name((string)$cat['name']) === store_normalize_category_name('التطبيقات')) return (int)$cat['id'];
    }
    return 0;
}

function store_guess_category(mysqli $db, string $name, array $categories): int
{
    $lower = mb_strtolower(trim($name), 'UTF-8');
    $rules = [
        // Subscription products must be checked before generic platform names.
        5 => ['youtube premium','spotify premium','netflix','spotify','shahid','subscription','اشتراك','شاهد','نتفليكس','سبوتيفاي','iptv','osn','disney','canva pro','chatgpt plus','openai'],
        4 => ['gift card','giftcard','gift cards','gift','card','بطاقة','هدية','itunes','google play','steam wallet','playstation','amazon gift','امازون','بطاقات'],
        2 => ['pubg','free fire','game','gaming','minecraft','fortnite','roblox','ببجي','فري فاير','ماين كرافت','ألعاب','العاب'],
        3 => ['vodafone','djezzy','ooredoo','mobilis','recharge','mobile topup','شحن رصيد','رصيد','اتصالات','جوال','هاتف','sim','جيزي','أوريدو','موبيليس'],
        6 => ['exclusive','حصرية','vip','خاص','خدمات حصرية'],
        1 => ['youtube','telegram','whatsapp','facebook','instagram','tiktok','snapchat','twitter','threads','bigo','kwai','تطبيق','فيسبوك','انستقرام','إنستغرام','تيك توك','واتساب','تلغرام','يوتيوب','سناب شات','إكس','اكس','تطبيقات','apps','application'],
    ];
    foreach ($rules as $sort => $words) {
        foreach ($words as $word) {
            if ($word !== '' && mb_strpos($lower, mb_strtolower($word, 'UTF-8')) !== false) {
                foreach ($categories as $cat) {
                    if ((int)($cat['sort'] ?? 0) === $sort) return (int)$cat['id'];
                }
            }
        }
    }
    // No guessed match: let the caller try the product name, then use the explicit apps fallback.
    return 0;
}

/** Restore S7SH services to the six curated market sections using the provider category IDs retained on each service. */
function store_migrate_s7sh_market_assignments_v1(mysqli $db): void
{
    $done = store_one($db, "SELECT value FROM store_settings WHERE `key`='s7sh_market_assignments_v1' LIMIT 1");
    if ($done && (string)($done['value'] ?? '') === '1') return;

    $market = store_categories($db, false, 'market');
    if (!$market) return;
    $services = store_q($db, "SELECT id,category_id,provider_category_id,name FROM store_services WHERE provider='s7sh' ORDER BY id") ?: [];
    foreach ($services as $service) {
        $providerCategoryName = '';
        $providerCategoryId = (int)($service['provider_category_id'] ?? 0);
        if ($providerCategoryId > 0) {
            $providerCategory = store_one($db, "SELECT name FROM store_categories WHERE provider_category_id=? AND category_scope='s7sh' LIMIT 1", 'i', [$providerCategoryId]);
            $providerCategoryName = trim((string)($providerCategory['name'] ?? ''));
        }

        // Prefer the product title when it is specific (e.g. YouTube Premium),
        // then fall back to the official provider category label.
        $targetId = store_guess_category($db, (string)$service['name'], $market);
        if ($targetId <= 0 && $providerCategoryName !== '') {
            $targetId = store_guess_category($db, $providerCategoryName, $market);
        }
        if ($targetId <= 0) $targetId = store_default_market_category_id($db, $market);
        if ($targetId <= 0) continue;

        $oldCategoryId = (int)$service['category_id'];
        if ($oldCategoryId === $targetId) continue;

        // Preserve the old S7SH category markup when moving the service to its restored section.
        store_q($db, "INSERT IGNORE INTO store_pricing_rules (provider,category_id,markup_mode,markup_value,updated_at) SELECT 's7sh',?,markup_mode,markup_value,updated_at FROM store_pricing_rules WHERE provider='s7sh' AND category_id=?", 'ii', [$targetId,$oldCategoryId]);
        store_q($db, "UPDATE store_services SET category_id=? WHERE id=? AND provider='s7sh'", 'ii', [$targetId,(int)$service['id']]);
    }

    // Remove only empty legacy social-network market rows; never delete products, offers or orders.
    $legacy = ['bigo live','facebook','instagram','kwai','snapchat','spotify','telegram','threads','tiktok','twitter','whatsapp','youtube',
        'فيسبوك','انستغرام','إنستغرام','انستجرام','سناب شات','سبوتيفاي','تلغرام','تيليجرام','تيك توك','واتساب','يوتيوب','إكس','اكس'];
    foreach (store_categories($db, false, 'market') as $cat) {
        $name = mb_strtolower(store_normalize_category_name((string)$cat['name']), 'UTF-8');
        $isLegacy = false;
        foreach ($legacy as $token) {
            if (mb_strpos($name, mb_strtolower($token, 'UTF-8')) !== false) { $isLegacy = true; break; }
        }
        if (!$isLegacy) continue;
        $id = (int)$cat['id'];
        $remaining = (int)(store_one($db, "SELECT COUNT(*) AS c FROM store_services WHERE category_id=?", 'i', [$id])['c'] ?? 0);
        if ($remaining === 0) {
            store_q($db, "DELETE FROM store_pricing_rules WHERE provider='s7sh' AND category_id=?", 'i', [$id]);
            store_q($db, "DELETE FROM store_categories WHERE id=? AND category_scope='market' AND provider_category_id IS NULL", 'i', [$id]);
        }
    }
    store_q($db, "INSERT INTO store_settings (`key`,`value`) VALUES ('s7sh_market_assignments_v1','1') ON DUPLICATE KEY UPDATE `value`='1'");
    store_commit($db);
}

/**
 * Sync the full S7SH catalog: official categories, services and every package.
 * Existing offers are matched by provider package id, so manual price edits
 * survive a re-import; packages removed by S7SH are disabled, not deleted.
 */
function store_import_catalog(mysqli $db, ?int $forcedCategory = null, ?StoreS7SH $clientOverride = null, ?array &$diagnostics = null): array
{
    // Optional injected client keeps provider catalog imports deterministic in integration tests.
    // Production callers omit it and continue using the configured HMAC client.
    $client = $clientOverride ?? store_client($db);
    if ($client === null) {
        return [false, 'أضف مفتاح S7SH API أولًا من إعدادات المتجر.'];
    }

    [$catCount, $catError] = store_sync_categories($db, $client);
    [$services, $error] = $client->list_all_services();
    if ($error !== null) {
        return [false, 'تعذر جلب الكتالوج: ' . $error];
    }
    if (!$services) {
        return [false, 'لم يرجع S7SH أي خدمة.'];
    }

    $categories = store_categories($db, false, 'market');
    $costCentsOf = static function ($price): int {
        return store_usd_units_10dp_to_cents(store_usd_decimal_to_units_10dp($price));
    };

    $added = 0;
    $updated = 0;
    $skipped = 0;
    $skipInvalidRow = 0;
    $skipMissingIdentity = 0;
    $skipActiveZeroPrice = 0;
    $skipNoPositivePrice = 0;
    $skipNoOfferStructure = 0;
    $skipOfferStructureWithoutPrice = 0;
    $skipPriceShapeSamples = [];
    $offerCount = 0;

    foreach ($services as $item) {
        if (!is_array($item)) {
            $skipped++;
            $skipInvalidRow++;
            continue;
        }
        $pid = (string) ($item['id'] ?? $item['service_id'] ?? '');
        $name = trim((string) ($item['name'] ?? $item['title'] ?? ''));
        if ($pid === '' || $name === '') {
            $skipped++;
            $skipMissingIdentity++;
            continue;
        }

        $providerCatId = (int) ($item['category_id'] ?? 0);
        $catName = '';
        foreach ($categories as $cat) {
            if ($providerCatId > 0 && (int) ($cat['provider_category_id'] ?? 0) === $providerCatId) {
                $catName = (string) $cat['name'];
                break;
            }
        }
        $catId = $forcedCategory
            ?: store_category_id_for_provider($db, $providerCatId, $catName !== '' ? $catName : $name, $categories);
        $priceUsdCents = static function (int $costCents, $override = null) use ($db, $catId): int {
            return store_pricing_sale_cents($db, 's7sh', $catId, $costCents, $override);
        };

        $pricing = is_array($item['pricing'] ?? null) ? $item['pricing'] : [];
        // Allow services with fixed price but no packages
        $hasFixedPrice = isset($pricing['fixed_price']) && $pricing['fixed_price'] > 0;
        $mode = (string) ($pricing['mode'] ?? '');
        $fields = store_parse_fields($item);
        $uidField = '';
        if (is_array($item['uid_check'] ?? null) && !empty($item['uid_check']['id_field'])) {
            $uidField = (string) $item['uid_check']['id_field'];
        }
        $requiresCode = !empty($item['requires_code_during_execution']) ? 1 : 0;
        $providerAvailable = (($item['is_available'] ?? true) === true)
            && (($item['service_status'] ?? 'active') !== 'inactive');
        $available = $providerAvailable && (($item['api_orderable'] ?? true) === true);
        $supportOnly = store_s7sh_support_only($name);
        $min = isset($pricing['min_quantity']) ? max(1, store_num($pricing['min_quantity'])) : (isset($item['min_quantity']) ? max(1, store_num($item['min_quantity'])) : 1);
        $max = isset($pricing['max_quantity']) ? max($min, store_num($pricing['max_quantity'])) : (isset($item['max_quantity']) ? max($min, store_num($item['max_quantity'])) : max($min, 1));
        $step = isset($pricing['quantity_step']) ? max(1, store_num($pricing['quantity_step'])) : (isset($item['quantity_step']) ? max(1, store_num($item['quantity_step'])) : 1);

        // ----- collect this service's offers (packages first, then sections) -----
        $offers = [];
        $addOffer = function (array $o) use (&$offers): void {
            $key = (string) ($o['key'] ?? '');
            if ($key === '' || isset($offers[$key])) {
                return;
            }
            $offers[$key] = $o;
        };

        $packages = is_array($pricing['packages'] ?? null) ? $pricing['packages'] : [];
        // Allow services without packages if they have a fixed price
        $hasPackages = false;
        foreach ($packages as $sort => $pkg) {
            if (!is_array($pkg)) {
                continue;
            }
            $pkgId = (string) ($pkg['id'] ?? '');
            if ($pkgId === '' || !store_is_int_id($pkgId)) {
                continue;
            }
            $hasPackages = true;
            $pkgName = trim((string) ($pkg['name'] ?? ''));
            if ($pkgName === '') {
                $pkgName = $name;
            }
            $cost = $costCentsOf($pkg['price'] ?? $pricing['fixed_price'] ?? $item['price'] ?? 0);
            $group = trim((string) ($pkg['group_label'] ?? ''));
            $addOffer([
                'key' => 'p' . $pkgId,
                'package_id' => (int) $pkgId,
                'section_id' => '',
                'option_id' => '',
                'name' => $pkgName,
                'group' => $group,
                'qty' => 1,
                'cost' => $cost,
                'usd_cents' => $priceUsdCents($cost),
                'requirements' => $fields,
                'active' => $available && (($pkg['is_available'] ?? true) === true) ? 1 : 0,
                'sort' => $sort + 1,
            ]);
        }

        $sections = is_array($item['purchase_sections'] ?? null) ? $item['purchase_sections'] : [];
        foreach ($sections as $section) {
            if (!is_array($section)) {
                continue;
            }
            $sectionId = trim((string) ($section['id'] ?? ''));
            if ($sectionId === '' || (($section['is_available'] ?? true) !== true)) {
                continue;
            }
            $sectionFields = store_parse_fields($section);
            if (!$sectionFields) {
                $sectionFields = $fields;
            }
            $sectionPackages = is_array($section['packages'] ?? null) ? $section['packages'] : [];
            if (!$sectionPackages) {
                continue;
            }
            foreach ($sectionPackages as $sort => $pkg) {
                if (!is_array($pkg)) {
                    continue;
                }
                $oid = trim((string) ($pkg['id'] ?? ''));
                if ($oid === '') {
                    continue;
                }
                $isNumeric = store_is_int_id($oid);
                $pkgName = trim((string) ($pkg['name'] ?? ''));
                if ($pkgName === '') {
                    $pkgName = $name;
                }
                $cost = $costCentsOf($pkg['price'] ?? $section['price'] ?? $item['price'] ?? 0);
                // "legacy-*" sections mirror pricing.packages; keying them by the
                // numeric package id dedupes the mirror instead of listing it twice.
                $isLegacy = strpos($sectionId, 'legacy-') === 0;
                $addOffer([
                    'key' => ($isNumeric && $isLegacy) ? 'p' . $oid : 's' . $sectionId . ':' . $oid,
                    'package_id' => $isNumeric ? (int) $oid : null,
                    'section_id' => $sectionId,
                    'option_id' => $isNumeric ? '' : $oid,
                    'name' => $pkgName,
                    'group' => trim((string) ($section['name'] ?? '')),
                    'qty' => 1,
                    'cost' => $cost,
                    'usd_cents' => $priceUsdCents($cost),
                    'requirements' => $sectionFields,
                    'active' => $available && (($pkg['is_available'] ?? true) === true) ? 1 : 0,
                    'sort' => 100 + $sort,
                ]);
            }
        }

        if (!$offers) {
            $fixedUnits = 0;
            foreach (['fixed_price', 'unit_price', 'price'] as $k) {
                if (isset($pricing[$k])) {
                    $fixedUnits = store_usd_decimal_to_units_10dp($pricing[$k]);
                    if ($fixedUnits > 0) break;
                }
            }
            if ($fixedUnits <= 0 && isset($item['price'])) {
                $fixedUnits = store_usd_decimal_to_units_10dp($item['price']);
            }
            $qty = max(1, $min);
            // Keep fractional-cent supplier rates exact until the full offer quantity is priced.
            $cost = store_usd_unit_units_10dp_to_cents($fixedUnits, $qty);
            $addOffer([
                'key' => 'default',
                'package_id' => null,
                'section_id' => '',
                'option_id' => '',
                'name' => $mode === 'quantity' && $qty > 1 ? ($qty . ' × ' . $name) : $name,
                'group' => '',
                'qty' => $qty,
                'cost' => $cost,
                'usd_cents' => $priceUsdCents($cost),
                'requirements' => $fields,
                'active' => ($available && $fixedUnits > 0) ? 1 : 0,
                'sort' => 1,
            ]);
        }

        usort($offers, fn($a, $b) => ((int) $a['sort'] <=> (int) $b['sort']));

        // Missing or zero prices from an active provider offer are not valid updates.
        // Skip the whole service before any upsert so known-good USD prices and
        // existing offer availability cannot be destroyed by a partial API response.
        $invalidActivePrice = false;
        $candidateMinCost = 0;
        $hasAnyValidPrice = false;
        foreach ($offers as $offerCandidate) {
            $candidateCost = (int) ($offerCandidate['cost'] ?? 0);
            $isActive = (int) ($offerCandidate['active'] ?? 0) === 1;
            if ($isActive && $candidateCost <= 0) {
                $invalidActivePrice = true;
                // Don't break - check if there are other valid prices
            }
            if ($candidateCost > 0) {
                $hasAnyValidPrice = true;
                $candidateMinCost = $candidateMinCost === 0
                    ? $candidateCost
                    : min($candidateMinCost, $candidateCost);
            }
        }
        $arzaLiveUnavailable = store_s7sh_is_arza_live($name) && (!$available || $candidateMinCost <= 0);
        $hasPackageRows = is_array($pricing['packages'] ?? null) && count($pricing['packages']) > 0;
        $hasSectionRows = is_array($item['purchase_sections'] ?? null) && count($item['purchase_sections']) > 0;
        // Lenient: allow service if it has any valid price, even if active price issue
        if ($candidateMinCost <= 0 && !$hasAnyValidPrice) {
            $skipped++;
            if ($invalidActivePrice) {
                $skipActiveZeroPrice++;
            } else {
                $skipNoPositivePrice++;
                if (!$hasPackageRows && !$hasSectionRows) {
                    $skipNoOfferStructure++;
                } else {
                    $skipOfferStructureWithoutPrice++;
                }
                if (count($skipPriceShapeSamples) < 5) {
                    $firstPackage = $hasPackageRows && is_array($pricing['packages'][0] ?? null) ? $pricing['packages'][0] : [];
                    $quantityPackages = $pricing['quantity_packages'] ?? null;
                    $firstQuantityPackage = is_array($quantityPackages) && is_array($quantityPackages[0] ?? null) ? $quantityPackages[0] : [];
                    $firstSection = $hasSectionRows && is_array($item['purchase_sections'][0] ?? null) ? $item['purchase_sections'][0] : [];
                    $firstSectionPackage = is_array($firstSection['packages'][0] ?? null) ? $firstSection['packages'][0] : [];
                    $allowedQuantities = $firstSection['allowed_quantities'] ?? null;
                    // Expose only whitelisted price/quantity fields and their PHP types/values.
                    // Never serialize the raw provider row: it may contain customer or credential data.
                    $safePriceValue = static function (array $source, string $key): array {
                        if (!array_key_exists($key, $source)) {
                            return ['present' => false];
                        }
                        $value = $source[$key];
                        $type = gettype($value);
                        if (is_string($value)) {
                            $value = mb_substr($value, 0, 80, 'UTF-8');
                        } elseif (!is_int($value) && !is_float($value) && !is_bool($value) && $value !== null) {
                            $value = is_array($value) ? '[array]' : '[non-scalar]';
                        }
                        return ['present' => true, 'type' => $type, 'value' => $value];
                    };
                    $pricingPriceValues = [];
                    foreach (['fixed_price', 'unit_price', 'price'] as $priceKey) {
                        $pricingPriceValues[$priceKey] = $safePriceValue($pricing, $priceKey);
                    }
                    $skipPriceShapeSamples[] = [
                        'id' => $pid,
                        'name' => $name,
                        'pricing_keys' => array_keys($pricing),
                        'pricing_mode' => $mode,
                        'pricing_price_values' => $pricingPriceValues,
                        'service_price' => $safePriceValue($item, 'price'),
                        'currency' => $safePriceValue($pricing, 'currency'),
                        'pricing_min_quantity' => $safePriceValue($pricing, 'min_quantity'),
                        'pricing_max_quantity' => $safePriceValue($pricing, 'max_quantity'),
                        'pricing_quantity_step' => $safePriceValue($pricing, 'quantity_step'),
                        'package_count' => $hasPackageRows ? count($pricing['packages']) : 0,
                        'first_package_keys' => array_keys($firstPackage),
                        'first_package_price' => $safePriceValue($firstPackage, 'price'),
                        'quantity_packages_type' => gettype($quantityPackages),
                        'quantity_packages_count' => is_array($quantityPackages) ? count($quantityPackages) : 0,
                        'first_quantity_package_keys' => array_keys($firstQuantityPackage),
                        'first_quantity_package_price' => $safePriceValue($firstQuantityPackage, 'price'),
                        'first_quantity_package_quantity' => $safePriceValue($firstQuantityPackage, 'quantity'),
                        'first_quantity_package_id' => $safePriceValue($firstQuantityPackage, 'id'),
                        'section_count' => $hasSectionRows ? count($item['purchase_sections']) : 0,
                        'first_section_id' => $safePriceValue($firstSection, 'id'),
                        'first_section_keys' => array_keys($firstSection),
                        'first_section_price' => $safePriceValue($firstSection, 'price'),
                        'first_section_available' => $safePriceValue($firstSection, 'is_available'),
                        'first_section_fulfillment_type' => $safePriceValue($firstSection, 'fulfillment_type'),
                        'first_section_min_quantity' => $safePriceValue($firstSection, 'min_quantity'),
                        'first_section_max_quantity' => $safePriceValue($firstSection, 'max_quantity'),
                        'first_section_quantity_step' => $safePriceValue($firstSection, 'quantity_step'),
                        'first_section_allowed_quantities_type' => gettype($allowedQuantities),
                        'first_section_allowed_quantities_count' => is_array($allowedQuantities) ? count($allowedQuantities) : 0,
                        'first_section_customer_amount' => $safePriceValue($firstSection, 'customer_amount'),
                        'first_section_package_count' => is_array($firstSection['packages'] ?? null) ? count($firstSection['packages']) : 0,
                        'first_section_package_keys' => array_keys($firstSectionPackage),
                        'first_section_package_price' => $safePriceValue($firstSectionPackage, 'price'),
                    ];
                }
            }
            if (mb_stripos($name, 'blood strike', 0, 'UTF-8') !== false && $candidateMinCost <= 0 && !$hasPackageRows && !$hasSectionRows) {
                $duplicate = store_one($db, "SELECT id,cost_usd_cents FROM store_services WHERE provider='s7sh' AND provider_service_id=? LIMIT 1", 's', [$pid]);
                if ($duplicate && (int) ($duplicate['cost_usd_cents'] ?? 0) <= 0) {
                    $localOffers = (int) (store_one($db, "SELECT COUNT(*) AS c FROM store_offers WHERE service_id=?", 'i', [(int) $duplicate['id']])['c'] ?? 0);
                    if ($localOffers === 0) store_q($db, "DELETE FROM store_services WHERE id=? AND provider='s7sh' AND provider_service_id=?", 'is', [(int) $duplicate['id'], $pid]);
                }
            }
            continue;
        }

        $minCost = $candidateMinCost;

        // ----- upsert the service -----
        $exists = store_one($db, "SELECT * FROM store_services WHERE provider='s7sh' AND provider_service_id=?", 's', [$pid]);
        $fieldsJson = json_encode($fields, JSON_UNESCAPED_UNICODE);
        $image = trim((string) ($item['image_url'] ?? ''));
        if ($exists) {
            $serviceId = (int) $exists['id'];
            $active = !empty($exists['admin_disabled']) ? 0 : 1;
            $serviceRetail = $priceUsdCents($minCost, $exists['price_override_cents'] ?? null);
            $fulfillmentMode = $supportOnly ? 'support' : 'automatic';
            $availabilityStatus = ($supportOnly || ($available && $candidateMinCost > 0)) ? 'available' : 'unavailable';
            store_q(
                $db,
                "UPDATE store_services SET category_id=?, provider_category_id=?, name=?, description=?, image_url=?, pricing_mode=?, price_usd_cents=?, cost_usd_cents=?, min_qty=?, max_qty=?, qty_step=?, requirements=?, requires_code=?, uid_field=?, active=?, fulfillment_mode=?, availability_status=?, updated_at=NOW() WHERE id=?",
                'iissssiiiiisisissi',
                [$catId, $providerCatId, $name, trim((string) ($item['description'] ?? '')), $image, $mode, $serviceRetail, $minCost, $min, $max, $step, $fieldsJson, $requiresCode, $uidField, $active, $fulfillmentMode, $availabilityStatus, $serviceId]
            );
            $updated++;
        } else {
            $fulfillmentMode = $supportOnly ? 'support' : 'automatic';
            $availabilityStatus = ($supportOnly || ($available && $candidateMinCost > 0)) ? 'available' : 'unavailable';
            store_q(
                $db,
                "INSERT INTO store_services (category_id,provider_category_id,name,description,image_url,provider,provider_service_id,pricing_mode,price_points,price_usd_cents,cost_usd_cents,min_qty,max_qty,qty_step,requirements,requires_code,uid_field,active,fulfillment_mode,availability_status,sort) VALUES (?,?,?,?,?,'s7sh',?,?,0,?,?,?,?,?,?,?,?,?,?,?,0)",
                'iisssssiiiiisisiss',
                [$catId, $providerCatId, $name, trim((string) ($item['description'] ?? '')), $image, $pid, $mode, $priceUsdCents($minCost), $minCost, $min, $max, $step, $fieldsJson, $requiresCode, $uidField, 1, $fulfillmentMode, $availabilityStatus]
            );
            $serviceId = (int) $db->insert_id;
            $added++;
        }

        // ----- upsert the packages/offers -----
        $keepIds = [];
        foreach ($offers as $o) {
            $pkgId = $o['package_id'] !== null ? (int) $o['package_id'] : null;
            $sectionId = (string) $o['section_id'];
            $optionId = (string) $o['option_id'];
            $existing = null;
            if ($pkgId !== null) {
                $existing = store_one($db, "SELECT * FROM store_offers WHERE service_id=? AND provider_package_id=? AND COALESCE(provider_section_id,'')=? LIMIT 1", 'iis', [$serviceId, $pkgId, $sectionId]);
            } elseif ($optionId !== '') {
                $existing = store_one($db, "SELECT * FROM store_offers WHERE service_id=? AND provider_option_id=? LIMIT 1", 'is', [$serviceId, $optionId]);
            } elseif ($sectionId !== '') {
                $existing = store_one($db, "SELECT * FROM store_offers WHERE service_id=? AND provider_section_id=? AND provider_package_id IS NULL AND provider_option_id='' LIMIT 1", 'is', [$serviceId, $sectionId]);
            } else {
                $existing = store_one($db, "SELECT * FROM store_offers WHERE service_id=? AND provider='s7sh' AND provider_package_id IS NULL AND provider_option_id='' AND (provider_section_id IS NULL OR provider_section_id='') LIMIT 1", 'i', [$serviceId]);
            }
            $reqJson = json_encode($o['requirements'], JSON_UNESCAPED_UNICODE);
            if ($existing) {
                $offerId = (int) $existing['id'];
                $active = !empty($existing['admin_disabled']) ? 0 : (int) $o['active'];
                $offerRetail = $priceUsdCents((int) $o['cost'], $existing['price_override_cents'] ?? null);
                store_q(
                    $db,
                    "UPDATE store_offers SET provider='s7sh', provider_package_id=?, provider_section_id=?, provider_option_id=?, name=?, group_label=?, qty=?, price_usd_cents=?, cost_usd_cents=?, requirements=?, active=?, sort=? WHERE id=?",
                    'issssiiisiii',
                    [$pkgId, $sectionId, $optionId, $o['name'], $o['group'], (int) $o['qty'], $offerRetail, (int) $o['cost'], $reqJson, $active, (int) $o['sort'], $offerId]
                );
            } else {
                store_q(
                    $db,
                    "INSERT INTO store_offers (service_id,provider,provider_package_id,provider_section_id,provider_option_id,name,group_label,qty,price_points,price_usd_cents,cost_usd_cents,requirements,active,sort) VALUES (?,'s7sh',?,?,?,?,?,?,?,?,?,?,?,?)",
                    'iissssiiiisii',
                    [$serviceId, $pkgId, $sectionId, $optionId, $o['name'], $o['group'], (int) $o['qty'], 0, (int) $o['usd_cents'], (int) $o['cost'], $reqJson, (int) $o['active'], (int) $o['sort']]
                );
                $offerId = (int) $db->insert_id;
            }
            $keepIds[] = $offerId;
            $offerCount++;
        }
        if ($keepIds) {
            $in = implode(',', array_fill(0, count($keepIds), '?'));
            $types = 'i' . str_repeat('i', count($keepIds));
            $params = array_merge([$serviceId], $keepIds);
            store_q($db, "UPDATE store_offers SET active=0 WHERE service_id=? AND provider='s7sh' AND id NOT IN ($in)", $types, $params);
        }
    }

    store_commit($db);
    $skipDetails = " (تفصيل التجاهل: بيانات غير صالحة {$skipInvalidRow}، معرّف/اسم ناقص {$skipMissingIdentity}، سعر نشط صفر/مفقود {$skipActiveZeroPrice}، بلا أي سعر موجب {$skipNoPositivePrice} [بلا بنية عروض معروفة {$skipNoOfferStructure}، لها عروض لكن أسعارها غير قابلة للاستخدام {$skipOfferStructureWithoutPrice}])";
    $diagnostics = $skipPriceShapeSamples;
    $shapeDetails = $skipPriceShapeSamples
        ? ' أمثلة لبنية الخدمات غير المسعّرة: ' . json_encode($skipPriceShapeSamples, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        : '';
    return [true, "تمت المزامنة: {$catCount} قسم، {$added} خدمة جديدة، {$updated} محدّثة، {$offerCount} باقة/عرض، {$skipped} متجاهل." . $skipDetails . $shapeDetails];
}

/* ------------------------------------------------------------------ */
/*  Small view helpers                                                 */
/* ------------------------------------------------------------------ */

function store_categories(mysqli $db, bool $onlyActive = true, string $scope = 'market'): array
{
    $allowed = ['market', 'smm', 'subscriptions'];
    if (!in_array($scope, $allowed, true)) $scope = 'market';
    $sql = "SELECT * FROM store_categories WHERE category_scope=?"
        . ($scope === 'market' ? " AND provider_category_id IS NULL" : "")
        . ($onlyActive ? " AND active=1" : "") . " ORDER BY sort,id";
    return store_q($db, $sql, 's', [$scope]) ?: [];
}

function store_service(mysqli $db, int $id): ?array
{
    return store_one($db, "SELECT * FROM store_services WHERE id=?", 'i', [$id]);
}

function store_offer(mysqli $db, int $id): ?array
{
    return store_one($db, "SELECT * FROM store_offers WHERE id=?", 'i', [$id]);
}

function store_offers(mysqli $db, int $serviceId, bool $onlyActive = true): array
{
    // Customer catalog must never expose legacy points-only or zero-priced offers.
    $sql = "SELECT * FROM store_offers WHERE service_id=?"
        . ($onlyActive ? " AND active=1 AND price_usd_cents>0" : "")
        . " ORDER BY sort,price_usd_cents,id";
    return store_q($db, $sql, 'i', [$serviceId]) ?: [];
}

function store_requirements_of(array $service, array $offer): array
{
    $fields = json_decode((string) ($offer['requirements'] ?? ''), true);
    if (!is_array($fields) || !$fields) {
        $fields = json_decode((string) ($service['requirements'] ?? ''), true);
    }
    return is_array($fields) ? $fields : [];
}

function store_money(mysqli $db, int $points): string
{
    return 'يتطلب مراجعة مالية';
}

function store_usd_from_points(mysqli $db, int $points): string
{
    return 'غير متاح';
}

function store_user_points(mysqli $db, array $rshq, int $uid): int
{
    return 0;
}

/* ------------------------------------------------------------------ */
/*  Telegram render helpers                                            */
/* ------------------------------------------------------------------ */


/** Provider-isolated catalog entry used by the Canboso subscriptions button. */
function store_show_provider_categories(mysqli $db, array $rshq, $chat_id, $message_id, string $provider): void
{
    if (!in_array($provider, ['canboso', 'smm'], true)) { store_show_categories($db, $rshq, $chat_id, $message_id); return; }
    $verifiedSql = store_verified_provider_sql();
    $totalRow = store_one($db, "SELECT COUNT(*) AS c FROM store_services WHERE provider=? AND active=1 AND {$verifiedSql}", 's', [$provider]);
    $total = (int) ($totalRow['c'] ?? 0);
    $scope = $provider === 'smm' ? 'smm' : 'subscriptions';
    $cats = store_categories($db, true, $scope);

    $rows = [];
    $row = [];
    foreach ($cats as $cat) {
        $countRow = store_one($db, "SELECT COUNT(*) AS c FROM store_services WHERE provider=? AND category_id=? AND active=1 AND {$verifiedSql}", 'si', [$provider, (int) $cat['id']]);
        $count = (int) ($countRow['c'] ?? 0);
        if ($count <= 0) continue;

        $categoryName = (string) $cat['name'];
        $label = store_display_name($categoryName);
        $button = [
            'text' => $label,
            'callback_data' => 'st|cbc|' . $provider . '|' . (int) $cat['id'] . '|0',
            'style' => 'primary',
        ];

        // Digital subscription app tiles use English-only labels and a three-column layout.
        if ($provider === 'canboso') {
            $customEmojiId = store_product_custom_emoji_id($categoryName);
            $englishLabel = store_subscription_english_name($categoryName);
            if ($customEmojiId !== '') {
                $button['icon_custom_emoji_id'] = $customEmojiId;
                $button['text'] = $englishLabel;
            } else {
                $button['text'] = trim((string) ($cat['emoji'] ?? '') . ' ' . $englishLabel);
            }
        } else {
            $button['text'] = trim((string) ($cat['emoji'] ?? '') . ' ' . $label) . ' (' . $count . ')';
        }

        $row[] = $button;
        $columns = $provider === 'canboso' ? 3 : 2;
        if (count($row) === $columns) { $rows[] = $row; $row = []; }
    }
    if ($row) $rows[] = $row;

    if ($provider === 'smm') {
        array_unshift($rows, [[
            'text' => '🗂 كل الخدمات (' . $total . ')',
            'callback_data' => 'st|cball|' . $provider . '|0',
            'style' => 'primary',
        ]]);
    }
    $rows[] = [['text' => $provider === 'canboso' ? '🔎 البحث عن اشتراك' : '🔎 البحث عن خدمة',
        'callback_data' => 'st|findp|' . $provider . '|0', 'style' => 'success']];
    if ($provider === 'canboso') {
        $rows[] = [['text' => '🧾 طلباتي من الاشتراكات', 'callback_data' => 'st|ord', 'style' => 'success']];
    }
    $rows[] = [['text' => '🔙 رجوع', 'callback_data' => 'tobot', 'style' => 'danger']];

    if ($provider === 'canboso') {
        $body = "💎 <b>الاشتراكات الرقمية</b>\n━━━━━━━━━━━━━━━━━━\n"
            . "اختر التطبيق لعرض العروض المتاحة:";
    } else {
        $body = "📈 <b>قسم خدمات الرشق SMM</b>\n━━━━━━━━━━━━━━━━━━\n"
            . "الخدمات المتاحة: <b>{$total}</b>\n"
            . ($total > 0 ? "اختر القسم أو اعرض كل الخدمات من الأزرار بالأسفل." : "لا توجد خدمات SMM متاحة حاليًا. تحقق من إعدادات المزود ومزامنة الكتالوج.")
            . "\n━━━━━━━━━━━━━━━━━━\n💵 الأسعار بالدولار من المورد مع هامش الربح المعتمد.";
    }
    bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id, 'text' => $body,
        'parse_mode' => 'HTML', 'reply_markup' => json_encode(['inline_keyboard' => $rows])]);
}

function store_show_provider_services(mysqli $db, array $rshq, $chat_id, $message_id, string $provider, int $categoryId, int $page): void
{
    if (!in_array($provider, ['canboso', 'smm'], true)) { store_show_provider_categories($db, $rshq, $chat_id, $message_id, 'smm'); return; }
    $verifiedSql = store_verified_provider_sql();
    $perPage = 8;
    if ($categoryId > 0) {
        $scope = $provider === 'smm' ? 'smm' : 'subscriptions';
        $cat = store_one($db, "SELECT * FROM store_categories WHERE id=? AND category_scope=? LIMIT 1", 'is', [$categoryId, $scope]);
        if (!$cat) { store_show_provider_categories($db, $rshq, $chat_id, $message_id, $provider); return; }
        $totalRow = store_one($db, "SELECT COUNT(*) AS c FROM store_services WHERE provider=? AND category_id=? AND active=1 AND {$verifiedSql}", 'si', [$provider, $categoryId]);
        $services = store_q($db, "SELECT * FROM store_services WHERE provider=? AND category_id=? AND active=1 AND {$verifiedSql} ORDER BY sort,id LIMIT ? OFFSET ?",
            'siii', [$provider, $categoryId, $perPage, max(0,$page)*$perPage]) ?: [];
        $title = store_display_name((string) $cat['name']);
    } else {
        $totalRow = store_one($db, "SELECT COUNT(*) AS c FROM store_services WHERE provider=? AND active=1 AND {$verifiedSql}", 's', [$provider]);
        $services = store_q($db, "SELECT * FROM store_services WHERE provider=? AND active=1 AND {$verifiedSql} ORDER BY category_id,sort,id LIMIT ? OFFSET ?",
            'sii', [$provider, $perPage, max(0,$page)*$perPage]) ?: [];
        $title = 'كل الاشتراكات';
    }
    $total = (int) ($totalRow['c'] ?? 0);
    $pages = max(1, (int) ceil($total / $perPage));
    $page = max(0, min($page, $pages - 1));
    $rows = [];
    foreach ($services as $svc) $rows[] = [['text' => '✨ ' . store_display_name((string) $svc['name']),
        'callback_data' => 'st|cs|' . (int) $svc['id'] . '|0|' . $provider, 'style' => 'primary']];
    $nav = [];
    if ($page > 0) $nav[] = ['text' => '⬅️ السابق', 'callback_data' => $categoryId > 0
        ? 'st|cbc|' . $provider . '|' . $categoryId . '|' . ($page - 1) : 'st|cball|' . $provider . '|' . ($page - 1), 'style' => 'primary'];
    if ($page + 1 < $pages) $nav[] = ['text' => 'التالي ➡️', 'callback_data' => $categoryId > 0
        ? 'st|cbc|' . $provider . '|' . $categoryId . '|' . ($page + 1) : 'st|cball|' . $provider . '|' . ($page + 1), 'style' => 'primary'];
    if ($nav) $rows[] = $nav;
    $rows[] = [['text' => '🔙 أقسام الاشتراكات', 'callback_data' => 'st|cbhome', 'style' => 'danger']];
    $body = "💎 <b>" . store_esc($title) . "</b>\n━━━━━━━━━━━━━━━━━━\nالمنتجات: <b>{$total}</b> · الصفحة " . ($page + 1) . " من {$pages}";
    if (!$services) $body .= "\n📭 لا توجد منتجات متاحة في هذا القسم.";
    bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id, 'text' => $body,
        'parse_mode' => 'HTML', 'reply_markup' => json_encode(['inline_keyboard' => $rows])]);
}

function store_show_categories(mysqli $db, array $rshq, $chat_id, $message_id): void
{
    $cats = store_categories($db, true, 'market');
    $verifiedSql = store_s7sh_public_visibility_sql();
    $total = (int) (store_one($db, "SELECT COUNT(*) AS c FROM store_services WHERE active=1 AND provider='s7sh' AND {$verifiedSql}")['c'] ?? 0);
    $profile = store_profile($db);

    $rows = [];
    $rows[] = [[
        'text' => '🗂 كل الأقسام (' . $total . ')',
        'callback_data' => 'st|all|0',
        'style' => 'primary',
    ]];
    $row = [];
    foreach ($cats as $cat) {
        $count = store_one($db, "SELECT COUNT(*) AS c FROM store_services WHERE category_id=? AND active=1 AND provider='s7sh' AND {$verifiedSql}", 'i', [(int) $cat['id']]);
        $count = (int) ($count['c'] ?? 0);
        // the auto-created "أخرى" bucket stays hidden while empty
        if ($cat['name'] === 'أخرى' && $count === 0) {
            continue;
        }
        $label = trim(($cat['emoji'] ?? '') . ' ' . store_display_name((string) $cat['name'])) . ' (' . $count . ')';
        $row[] = ['text' => $label, 'callback_data' => 'st|c|' . $cat['id'] . '|0', 'style' => 'primary'];
        if (count($row) === 2) {
            $rows[] = $row;
            $row = [];
        }
    }
    if ($row) {
        $rows[] = $row;
    }
    $rows[] = [['text' => '🔎 بحث عن خدمة في كل المتجر', 'callback_data' => 'st|find|0', 'style' => 'success']];
    $rows[] = [
        ['text' => '🧾 طلباتي من المتجر', 'callback_data' => 'st|ord', 'style' => 'success'],
        ['text' => '🔄 تحديث الاتصال', 'callback_data' => 'st|conn', 'style' => 'success'],
    ];
    $rows[] = [['text' => '🔙 رجوع', 'callback_data' => 'tobot', 'style' => 'danger']];

    $text = "📦 <b>كل المنتجات</b>\n\n"
        . "✅ متوفّر: <b>{$total}</b>\n"
        . "<blockquote>⚡ التسليم فوري وتلقائي</blockquote>\n\n"
        . "اختر منتجاً ⬇️";

    bot('EditMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => $text,
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => $rows]),
    ]);
}

function store_show_all_services(mysqli $db, array $rshq, $chat_id, $message_id, int $page): void
{
    $perPage = 8;
    $verifiedSql = store_s7sh_public_visibility_sql();
    $total = (int) (store_one($db, "SELECT COUNT(*) AS c FROM store_services WHERE active=1 AND provider='s7sh' AND {$verifiedSql}")['c'] ?? 0);
    $pages = max(1, (int) ceil($total / $perPage));
    $page = max(0, min($page, $pages - 1));
    $services = store_q(
        $db,
        "SELECT * FROM store_services WHERE active=1 AND provider='s7sh' AND {$verifiedSql} ORDER BY category_id,sort,id LIMIT ? OFFSET ?",
        'ii',
        [$perPage, $page * $perPage]
    ) ?: [];
    $rows = [];
    foreach ($services as $svc) {
        $rows[] = [[
            'text' => store_display_name((string) $svc['name']),
            'callback_data' => 'st|s|' . $svc['id'] . '|0',
            'style' => store_service_status_style($svc),
        ]];
    }
    $nav = [];
    if ($page > 0) {
        $nav[] = ['text' => '⬅️ السابق', 'callback_data' => 'st|all|' . ($page - 1), 'style' => 'primary'];
    }
    if ($page + 1 < $pages) {
        $nav[] = ['text' => 'التالي ➡️', 'callback_data' => 'st|all|' . ($page + 1), 'style' => 'primary'];
    }
    if ($nav) {
        $rows[] = $nav;
    }
    $rows[] = [['text' => '🔎 بحث في كل الخدمات', 'callback_data' => 'st|find|0', 'style' => 'success']];
    $rows[] = [['text' => '🔙 الأقسام', 'callback_data' => 'st|home', 'style' => 'danger']];
    $pageNumber = $page + 1;
    $pageCount = max(1, $pages);
    $allServicesText = "✨ <b>أهلاً بك عزيزي في قسم 🗂 كل الأقسام</b>\n"
        . "━━━━━━━━━━━━━━━━━━\n"
        . ($total
            ? "📦 الخدمات المتاحة : • <b>{$total}</b> •\n"
                . "📄 الصفحة : • <b>{$pageNumber}</b> • من • <b>{$pageCount}</b> •\n\n"
                . "🛍️ تصفح جميع الخدمات واختر ما يناسبك من الأزرار بالأسفل.\n"
                . "🔎 ابحث عن أي خدمة في جميع الأقسام للوصول إليها بسرعة.\n"
                . "━━━━━━━━━━━━━━━━━━\n"
                . "💜 نتمنى لك تجربة تسوق ممتعة!"
            : "📭 لا توجد خدمات متاحة حاليًا.\n"
                . "🔄 يمكنك العودة لاحقًا وتصفح المتجر من جديد.");
    bot('EditMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => $allServicesText,
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => $rows]),
    ]);
}

function store_show_services(mysqli $db, array $rshq, $chat_id, $message_id, int $catId, int $page): void
{
    if ($catId === 0) {
        store_show_all_services($db, $rshq, $chat_id, $message_id, $page);
        return;
    }
    $cat = store_one($db, "SELECT * FROM store_categories WHERE id=?", 'i', [$catId]);
    if (!$cat) {
        store_show_categories($db, $rshq, $chat_id, $message_id);
        return;
    }
    $perPage = 8;
    $verifiedSql = store_s7sh_public_visibility_sql();
    $total = store_one($db, "SELECT COUNT(*) AS c FROM store_services WHERE category_id=? AND active=1 AND provider='s7sh' AND {$verifiedSql}", 'i', [$catId]);
    $total = (int) ($total['c'] ?? 0);
    $pages = max(1, (int) ceil($total / $perPage));
    $page = max(0, min($page, $pages - 1));
    $services = store_q(
        $db,
        "SELECT * FROM store_services WHERE category_id=? AND active=1 AND provider='s7sh' AND {$verifiedSql} ORDER BY sort,id LIMIT ? OFFSET ?",
        'iii',
        [$catId, $perPage, $page * $perPage]
    ) ?: [];

    $rows = [];
    foreach ($services as $svc) {
        $rows[] = [[
            'text' => store_display_name((string) $svc['name']),
            'callback_data' => 'st|s|' . $svc['id'] . '|0',
            'style' => store_service_status_style($svc),
        ]];
    }
    $nav = [];
    if ($page > 0) {
        $nav[] = ['text' => '⬅️ السابق', 'callback_data' => 'st|c|' . $catId . '|' . ($page - 1), 'style' => 'primary'];
    }
    if ($page + 1 < $pages) {
        $nav[] = ['text' => 'التالي ➡️', 'callback_data' => 'st|c|' . $catId . '|' . ($page + 1), 'style' => 'primary'];
    }
    if ($nav) {
        $rows[] = $nav;
    }
    $rows[] = [['text' => '🔎 بحث داخل هذا القسم', 'callback_data' => 'st|find|' . $catId, 'style' => 'success']];
    $rows[] = [['text' => '🔙 الأقسام', 'callback_data' => 'st|home', 'style' => 'danger']];

    $title = trim(($cat['emoji'] ?? '') . ' ' . store_display_name((string) $cat['name']));
    $categoryTitle = store_esc($title);
    $pageNumber = $page + 1;
    $pageCount = max(1, $pages);
    $sectionText = "✨ <b>أهلاً بك عزيزي في قسم {$categoryTitle}</b>\n"
        . "━━━━━━━━━━━━━━━━━━\n"
        . ($total
            ? "📦 الخدمات المتاحة : • <b>{$total}</b> •\n"
                . "📄 الصفحة : • <b>{$pageNumber}</b> • من • <b>{$pageCount}</b> •\n\n"
                . "🛍️ اختر الخدمة التي تناسبك من الأزرار بالأسفل.\n"
                . "🔎 يمكنك البحث داخل هذا القسم للوصول إلى خدمتك بسرعة.\n"
                . "━━━━━━━━━━━━━━━━━━\n"
                . "💜 نتمنى لك تجربة تسوق ممتعة!"
            : "📭 لا توجد خدمات متاحة في هذا القسم حاليًا.\n"
                . "🔄 يمكنك العودة لاحقًا أو تصفح قسم آخر.");
    bot('EditMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => $sectionText,
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => $rows]),
    ]);
}

function store_provider_search_prompt(array &$rshq, $chat_id, $message_id, $uid, string $provider): void
{
    if (!in_array($provider, ['canboso', 'smm'], true)) $provider = 'canboso';
    $rshq['store_search'][$uid] = ['category_id' => 0, 'provider' => $provider, 'awaiting' => true];
    SETJSON($rshq);
    $label = $provider === 'canboso' ? 'الاشتراكات الرقمية' : 'خدمات الرشق SMM';
    bot('EditMessageText', [
        'chat_id' => $chat_id, 'message_id' => $message_id,
        'text' => "🔎 <b>البحث في {$label}</b>\n\nأرسل اسم المنتج أو كلمة منه.\n\nأرسل /cancel للإلغاء.",
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => [[['text' => '🔙 رجوع', 'callback_data' => $provider === 'canboso' ? 'st|cbhome' : 'st|smhome']]]]),
    ]);
}

function store_search_prompt(array &$rshq, $chat_id, $message_id, $uid, int $categoryId = 0): void
{
    $rshq['store_search'][$uid] = ['category_id' => max(0, $categoryId), 'provider' => 's7sh', 'awaiting' => true];
    SETJSON($rshq);
    $scope = $categoryId > 0 ? 'داخل القسم الحالي' : 'في جميع الأقسام';
    bot('EditMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => "🔎 <b>البحث عن خدمة</b>\n\nأرسل اسم الخدمة أو كلمة منها {$scope}.\nمثال: متابعين انستغرام أو TikTok views.\n\nأرسل /cancel للإلغاء.",
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => [[['text' => '🔙 رجوع', 'callback_data' => $categoryId > 0 ? 'st|c|' . $categoryId . '|0' : 'st|home']]]]),
    ]);
}

function store_show_search_results(mysqli $db, array $rshq, $chat_id, $message_id, $uid, int $page = 0): void
{
    $state = $rshq['store_search'][$uid] ?? [];
    $query = trim((string) ($state['query'] ?? ''));
    $categoryId = max(0, (int) ($state['category_id'] ?? 0));
    if ($query === '') {
        $provider = (string) ($state['provider'] ?? 's7sh');
        if (in_array($provider, ['canboso', 'smm'], true)) store_provider_search_prompt($rshq, $chat_id, $message_id, $uid, $provider);
        else store_search_prompt($rshq, $chat_id, $message_id, $uid, $categoryId);
        return;
    }
    $like = '%' . $query . '%';
    $verifiedSql = store_verified_provider_sql();
    $provider = (string) ($state['provider'] ?? 's7sh');
    if (!in_array($provider, ['s7sh', 'canboso', 'smm'], true)) $provider = 's7sh';
    $visibilitySql = $provider === 's7sh' ? store_s7sh_public_visibility_sql() : $verifiedSql;
    $where = "active=1 AND provider='" . $provider . "' AND " . $visibilitySql . ' AND (name LIKE ? OR description LIKE ?)';
    $types = 'ss';
    $params = [$like, $like];
    if ($categoryId > 0) {
        $where .= ' AND category_id=?';
        $types .= 'i';
        $params[] = $categoryId;
    }
    $countRow = store_one($db, "SELECT COUNT(*) AS c FROM store_services WHERE {$where}", $types, $params);
    $total = (int) ($countRow['c'] ?? 0);
    $perPage = 8;
    $pages = max(1, (int) ceil($total / $perPage));
    $page = max(0, min($page, $pages - 1));
    $rowsData = store_q($db, "SELECT * FROM store_services WHERE {$where} ORDER BY category_id,sort,id LIMIT ? OFFSET ?",
        $types . 'ii', array_merge($params, [$perPage, $page * $perPage])) ?: [];
    $rows = [];
    foreach ($rowsData as $svc) {
        $label = store_display_name((string) $svc['name']);
        $rows[] = [[
            'text' => ($provider === 's7sh' ? mb_substr($label, 0, 48, 'UTF-8') : '✨ ' . mb_substr($label, 0, 48, 'UTF-8')) ,
            'callback_data' => $provider === 's7sh'
                ? 'st|s|' . (int) $svc['id'] . '|0'
                : 'st|cs|' . (int) $svc['id'] . '|0|' . $provider,
            'style' => $provider === 's7sh' ? store_service_status_style($svc) : 'primary',
        ]];
    }
    $nav = [];
    if ($page > 0) $nav[] = ['text' => '⬅️ السابق', 'callback_data' => 'st|results|' . ($page - 1) . '|' . $provider, 'style' => 'danger'];
    if ($page + 1 < $pages) $nav[] = ['text' => 'التالي ➡️', 'callback_data' => 'st|results|' . ($page + 1) . '|' . $provider, 'style' => 'primary'];
    if ($nav) $rows[] = $nav;
    $rows[] = [['text' => '🔎 بحث جديد', 'callback_data' => in_array($provider, ['canboso', 'smm'], true)
        ? 'st|findp|' . $provider . '|0' : 'st|find|' . $categoryId]];
    $rows[] = [['text' => $provider === 'canboso' ? '🔙 الاشتراكات الرقمية' : ($provider === 'smm' ? '🔙 قسم الرشق' : ($categoryId > 0 ? '🔙 العودة للقسم' : '🔙 كل الأقسام')),
        'callback_data' => $provider === 'canboso' ? 'st|cbhome' : ($provider === 'smm' ? 'st|smhome' : ($categoryId > 0 ? 'st|c|' . $categoryId . '|0' : 'st|home'))]];
    $method = $message_id ? 'EditMessageText' : 'sendMessage';
    $payload = [
        'chat_id' => $chat_id,
        'text' => "🔎 <b>نتائج البحث</b>\nالكلمة: " . store_esc($query) . "\nالنتائج: {$total} — صفحة " . ($page + 1) . " من {$pages}",
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => $rows]),
    ];
    if ($message_id) $payload['message_id'] = $message_id;
    bot($method, $payload);
}

function store_show_service(mysqli $db, array $rshq, $chat_id, $message_id, int $serviceId, int $page, string $providerFilter = ''): void
{
    $svc = store_service($db, $serviceId);
    $isSupportService = $svc && (string) ($svc['fulfillment_mode'] ?? 'automatic') === 'support';
    $isUnavailableService = $svc && (string) ($svc['availability_status'] ?? 'available') !== 'available';
    if (!$svc || (!$isSupportService && !$isUnavailableService && !store_service_has_verified_provider_cost($svc))
        || ($providerFilter !== '' && (string) ($svc['provider'] ?? '') !== $providerFilter)) {
        if ($providerFilter !== '') store_show_provider_categories($db, $rshq, $chat_id, $message_id, $providerFilter);
        else store_show_categories($db, $rshq, $chat_id, $message_id);
        return;
    }
    if ($isUnavailableService) {
        $back = $providerFilter !== '' ? 'st|cbc|' . $providerFilter . '|' . (int) $svc['category_id'] . '|0' : 'st|c|' . (int) $svc['category_id'] . '|0';
        bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id, 'text' => "🔴 <b>" . store_esc(store_display_name((string) $svc['name'])) . "</b>\n\nهذه الخدمة غير متاحة حاليًا. ستتحول إلى 🟢 متاحة تلقائيًا عند تأكيد عودتها من المزود.", 'parse_mode' => 'HTML', 'reply_markup' => json_encode(['inline_keyboard' => [[['text' => '🔙 رجوع', 'callback_data' => $back, 'style' => 'danger']]]])]);
        return;
    }
    if ($isSupportService) {
        $desc = trim((string) ($svc['description'] ?? ''));
        $text = "📩 <b>" . store_esc(store_display_name((string) $svc['name'])) . "</b>\n\n" . ($desc !== '' ? store_esc(mb_substr($desc, 0, 500, 'UTF-8')) . "\n\n" : '') . "هذه الخدمة تُطلب عبر الدعم الفني فقط.\nلن يتم خصم أي مبلغ من محفظتك عند طلبها عبر الدعم.";
        $back = $providerFilter !== '' ? 'st|cbc|' . $providerFilter . '|' . (int) $svc['category_id'] . '|0' : 'st|c|' . (int) $svc['category_id'] . '|0';
        bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id, 'text' => $text, 'parse_mode' => 'HTML', 'reply_markup' => json_encode(['inline_keyboard' => [[['text' => '📩 اطلب عبر الدعم', 'url' => 'https://t.me/T4J_3R', 'style' => 'success']], [['text' => '🔙 الخدمات', 'callback_data' => $back, 'style' => 'danger']]]])]);
        return;
    }
    $offers = store_offers($db, $serviceId);
    if (!$offers) {
        bot('EditMessageText', [
            'chat_id' => $chat_id,
            'message_id' => $message_id,
            'text' => '⚠️ لا توجد عروض منشورة لهذه الخدمة حاليًا.',
            'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => '🔙 رجوع', 'callback_data' => 'st|c|' . $svc['category_id'] . '|0', 'style' => 'danger']],
            ]]),
        ]);
        return;
    }
    $perPage = 8;
    $pages = max(1, (int) ceil(count($offers) / $perPage));
    $page = max(0, min($page, $pages - 1));
    $slice = array_slice($offers, $page * $perPage, $perPage);

    $rows = [];
    foreach ($slice as $offer) {
        $group = trim((string) ($offer['group_label'] ?? ''));
        $label = ($group !== '' ? $group . ' · ' : '') . store_display_name((string) $offer['name']);
        $isSmmOffer = (string) ($svc['provider'] ?? '') === 'smm';
        $offerDisplayCents = $isSmmOffer
            ? store_smm_sale_price_cents($db, $svc, $offer, 1000)
            : (int) $offer['price_usd_cents'];
        $unitLabel = $isSmmOffer ? ' / 1000' : '';
        $rows[] = [[
            'text' => '💠 ' . $label . ' — ' . store_usd_money($offerDisplayCents) . $unitLabel,
            'callback_data' => $providerFilter !== '' ? ('st|co|' . $offer['id'] . '|' . $providerFilter) : ('st|o|' . $offer['id']),
            'style' => 'success',
        ]];
    }
    $nav = [];
    if ($page > 0) {
        $nav[] = ['text' => '⬅️ السابق', 'callback_data' => 'st|s|' . $serviceId . '|' . ($page - 1), 'style' => 'danger'];
    }
    if ($page + 1 < $pages) {
        $nav[] = ['text' => 'التالي ➡️', 'callback_data' => 'st|s|' . $serviceId . '|' . ($page + 1), 'style' => 'primary'];
    }
    if ($nav) {
        $rows[] = $nav;
    }
    $rows[] = [['text' => '🔙 الخدمات', 'callback_data' => $providerFilter !== ''
        ? ('st|cbc|' . $providerFilter . '|' . (int) $svc['category_id'] . '|0')
        : ('st|c|' . $svc['category_id'] . '|0'), 'style' => 'danger']];

    $desc = trim((string) $svc['description']);
    $text = "✨ <b>" . store_esc(store_display_name((string) $svc['name'])) . "</b>\n";
    if ($desc !== '') {
        $text .= "\n" . store_esc(mb_substr($desc, 0, 600)) . "\n";
    }
    $text .= "\n🟢 متاحة للشراء المباشر. اختر العرض المناسب لك:";
    bot('EditMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => $text,
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => $rows]),
    ]);
}

function store_show_offer(mysqli $db, array $rshq, $chat_id, $message_id, int $offerId, string $providerFilter = ''): void
{
    $offer = store_offer($db, $offerId);
    if (!$offer) {
        store_show_categories($db, $rshq, $chat_id, $message_id);
        return;
    }
    $svc = store_service($db, (int) $offer['service_id']);
    if (!$svc || ($providerFilter !== '' && (string) ($svc['provider'] ?? '') !== $providerFilter)) {
        if ($providerFilter !== '') store_show_provider_categories($db, $rshq, $chat_id, $message_id, $providerFilter);
        else store_show_categories($db, $rshq, $chat_id, $message_id);
        return;
    }
    if ((int) $offer['active'] !== 1 || (int) $svc['active'] !== 1
        || (string) ($svc['fulfillment_mode'] ?? 'automatic') === 'support'
        || (string) ($svc['availability_status'] ?? 'available') !== 'available'
        || !store_service_has_verified_provider_cost($svc)
        || (int) ($offer['price_usd_cents'] ?? 0) <= 0) {
        bot('EditMessageText', [
            'chat_id' => $chat_id,
            'message_id' => $message_id,
            'text' => '⚠️ هذا العرض غير متاح حاليًا أو لم يُضبط سعره.',
            'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => '🔙 العودة إلى العروض', 'callback_data' => 'st|s|' . (int) $svc['id'] . '|0']],
            ]]),
        ]);
        return;
    }
    $fields = store_requirements_of($svc, $offer);

    $group = trim((string) ($offer['group_label'] ?? ''));
    $isSmm = (string) ($svc['provider'] ?? '') === 'smm';
    $lines = [
        '🛒 <b>' . store_esc($offer['name']) . '</b>',
        '📦 الخدمة: ' . store_esc($svc['name']),
        ($group !== '' ? '🗂 المجموعة: ' . store_esc($group) : ''),
        $isSmm
            ? '💰 السعر لكل 1000: <b>' . store_usd_money(store_smm_sale_price_cents($db, $svc, $offer, 1000)) . '</b>'
            : '💰 السعر: <b>' . store_usd_money((int) ($offer['price_usd_cents'] ?? 0)) . '</b>',
        $isSmm ? '🔢 الكمية المسموحة: ' . (int) $svc['min_qty'] . ' – ' . (int) $svc['max_qty'] : '📥 الكمية: ' . (int) $offer['qty'],
    ];
    $lines = array_values(array_filter($lines, fn($l) => $l !== ''));
    if (trim((string) $svc['description']) !== '') {
        $lines[] = '📝 ' . store_esc(mb_substr(trim((string) $svc['description']), 0, 500));
    }
    $lines[] = '';
    if ($fields) {
        $lines[] = '📋 <b>المطلوب لإتمام الطلب:</b>';
        foreach ($fields as $f) {
            $hint = '';
            if (!empty($f['options'])) {
                $opts = array_map(fn($o) => (string) $o['label'], $f['options']);
                $hint = ' — ' . implode(' / ', array_slice($opts, 0, 6));
            }
            $lines[] = '• ' . store_esc($f['label']) . ($f['required'] ? ' <i>(إجباري)</i>' : '') . store_esc($hint);
        }
    } else {
        $lines[] = '📋 لا توجد متطلبات إضافية لهذا العرض.';
    }
    $lines[] = '';

    bot('EditMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => implode("\n", $lines),
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => [
            [['text' => '✅ شراء الآن', 'callback_data' => 'st|buy|' . $offerId, 'style' => 'success']],
            [['text' => '🔙 العروض', 'callback_data' => $providerFilter !== ''
                ? ('st|cs|' . (int) $svc['id'] . '|0|' . $providerFilter)
                : ('st|s|' . $svc['id'] . '|0'), 'style' => 'danger']],
        ]]),
    ]);
}

function store_show_orders(mysqli $db, array $rshq, $chat_id, $message_id, int $uid, int $page = 0): void
{
    $perPage = 8;
    $total = store_one($db, "SELECT COUNT(*) AS c FROM store_orders WHERE user_id=?", 'i', [$uid]);
    $total = (int) ($total['c'] ?? 0);
    $pages = max(1, (int) ceil($total / $perPage));
    $page = max(0, min($page, $pages - 1));
    $orders = store_q(
        $db,
        "SELECT * FROM store_orders WHERE user_id=? ORDER BY id DESC LIMIT ? OFFSET ?",
        'iii',
        [$uid, $perPage, $page * $perPage]
    ) ?: [];

    $labels = [
        'pending' => '⏳ بانتظار التنفيذ',
        'processing' => '⚙️ قيد التنفيذ',
        'completed' => '✅ مكتمل',
        'rejected' => '❌ مرفوض',
        'refunded' => '💸 مسترجع',
        'review' => '🔎 مراجعة الإدارة',
    ];
    $lines = ['🧾 <b>طلباتي من المتجر</b>', ''];
    if (!$orders) {
        $lines[] = 'لا توجد طلبات بعد.';
    }
    foreach ($orders as $o) {
        $line = '#' . (int) $o['id'] . ' · ' . store_esc($o['offer_name'] ?: $o['service_name'])
            . ' · ' . ((int) ($o['amount_usd_cents'] ?? 0) > 0 ? store_usd_money((int) $o['amount_usd_cents']) : store_money($db, (int) $o['amount_points']))
            . ' · ' . ($labels[$o['status']] ?? $o['status']);
        if ((string) ($o['provider_reference'] ?? '') !== '') {
            $line .= ' · <code>' . store_esc($o['provider_reference']) . '</code>';
        }
        $lines[] = $line;
    }
    $lines[] = '';
    $rows = [];
    $nav = [];
    if ($page > 0) {
        $nav[] = ['text' => '⬅️', 'callback_data' => 'st|ord|' . ($page - 1)];
    }
    if ($page + 1 < $pages) {
        $nav[] = ['text' => '➡️', 'callback_data' => 'st|ord|' . ($page + 1)];
    }
    if ($nav) {
        $rows[] = $nav;
    }
    $rows[] = [['text' => '🔄 تحديث الحالات', 'callback_data' => 'st|ord|' . $page, 'style' => 'success']];
    $rows[] = [['text' => '🔙 المتجر', 'callback_data' => 'st|home', 'style' => 'danger']];

    bot('EditMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => implode("\n", $lines),
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => $rows]),
    ]);
}

/* ------------------------------------------------------------------ */
/*  Buyer flow                                                         */
/* ------------------------------------------------------------------ */

function store_flow_get(array $rshq, $uid): ?array
{
    $flow = $rshq['store_flow'][$uid] ?? null;
    return is_array($flow) ? $flow : null;
}

function store_flow_set(array &$rshq, $uid, ?array $flow): void
{
    if ($flow === null) {
        unset($rshq['store_flow'][$uid]);
    } else {
        $rshq['store_flow'][$uid] = $flow;
    }
    SETJSON($rshq);
}

function store_begin_offer(mysqli $db, array &$rshq, $chat_id, $uid, int $offerId): void
{
    $offer = store_offer($db, $offerId);
    $svc = $offer ? store_service($db, (int) $offer['service_id']) : null;
    if (!$offer || !$svc || (int) $offer['active'] !== 1 || (int) $svc['active'] !== 1
        || (string) ($svc['fulfillment_mode'] ?? 'automatic') === 'support'
        || (string) ($svc['availability_status'] ?? 'available') !== 'available'
        || !store_service_has_verified_provider_cost($svc)
        || (int) ($offer['price_usd_cents'] ?? 0) <= 0) {
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⚠️ هذا العرض غير متاح أو لم يُضبط سعره بعد.']);
        return;
    }
    if ((string) ($svc['provider'] ?? '') === 'canboso') {
        if (!canboso_live_enabled()) {
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⏸️ متجر الاشتراكات الرقمية غير مفعّل للشراء حاليًا.']);
            return;
        }
        $openOrder = store_one($db,
            "SELECT id FROM store_orders WHERE user_id=? AND service_id=? AND status IN ('pending','processing','review') ORDER BY id DESC LIMIT 1",
            'ii', [(int) $uid, (int) $svc['id']]
        );
        if ($openOrder) {
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⏳ لديك طلب سابق لهذا الاشتراك قيد التحقق (#' . (int) $openOrder['id'] . '). لن نكرر الشراء حتى تُحسم حالته.']);
            return;
        }
    }
    $fields = store_requirements_of($svc, $offer);
    if (!$fields) {
        store_flow_set($rshq, $uid, [
            't' => 'ready',
            'checkout_key' => bin2hex(random_bytes(16)),
            'offer' => $offerId,
            'values' => [],
            'name' => $offer['name'],
            'price' => (int) ($offer['price_usd_cents'] ?? 0),
            'qty' => max(1, (int) $offer['qty']),
        ]);
        store_send_confirm($db, $rshq, $chat_id, $uid);
        return;
    }
    $first = $fields[0];
    store_flow_set($rshq, $uid, [
        't' => 'fields',
        'checkout_key' => bin2hex(random_bytes(16)),
        'offer' => $offerId,
        'idx' => 0,
        'values' => [],
        'fields' => $fields,
        'qty' => max(1, (int) $offer['qty']),
    ]);
    $hint = [
        'text' => '✍️ أرسل قيمة: <b>' . store_esc($first['label']) . '</b>',
        'number' => '🔢 أرسل رقمًا صحيحًا للحقل: <b>' . store_esc($first['label']) . '</b>',
        'phone' => '📱 أرسل رقم الهاتف للحقل: <b>' . store_esc($first['label']) . '</b>',
        'email' => '📧 أرسل بريدًا إلكترونيًا للحقل: <b>' . store_esc($first['label']) . '</b>',
    ];
    bot('sendMessage', [
        'chat_id' => $chat_id,
        'text' => ($hint[$first['type']] ?? $hint['text']) . ($first['required'] ? ' (إجباري)' : ' (اختياري، أرسل - للتخطي)'),
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => [
            [['text' => '❌ إلغاء الطلب', 'callback_data' => 'st|cancel', 'style' => 'danger']],
        ]]),
    ]);
}

function store_send_confirm(mysqli $db, array &$rshq, $chat_id, $uid): void
{
    $flow = store_flow_get($rshq, $uid);
    if (!$flow || ($flow['t'] ?? '') !== 'ready') {
        return;
    }
    $offer = store_offer($db, (int) $flow['offer']);
    $svc = $offer ? store_service($db, (int) $offer['service_id']) : null;
    if (!$offer || !$svc || (string) ($svc['fulfillment_mode'] ?? 'automatic') === 'support'
        || (string) ($svc['availability_status'] ?? 'available') !== 'available'
        || !store_service_has_verified_provider_cost($svc)) {
        store_flow_set($rshq, $uid, null);
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⛔ لا يمكن بيع هذا المنتج قبل توفر سعر موثوق من المزود.']);
        return;
    }
    $inputs = is_array($flow['values'] ?? null) ? $flow['values'] : [];
    $providerType = (string) ($svc['provider'] ?? 's7sh');
    $smmComments = $providerType === 'smm' ? store_smm_comments_lines((string) ($inputs['smm_comments'] ?? '')) : [];
    $qty = $providerType === 'smm' ? ($smmComments ? count($smmComments) : (int) ($inputs['smm_quantity'] ?? 0)) : max(1, (int) ($flow['qty'] ?? $offer['qty']));
    if ($providerType === 'smm') {
        if ($qty < (int) $svc['min_qty'] || $qty > (int) $svc['max_qty']) {
            store_flow_set($rshq, $uid, null);
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⚠️ الكمية خارج حدود الخدمة لدى المزود. ابدأ الطلب من جديد.']);
            return;
        }
        if (!store_smm_live_enabled($db, $rshq)) {
            store_flow_set($rshq, $uid, null);
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⏸️ الشراء من مزود الرشق غير مفعّل حاليًا. لم يُخصم أي رصيد.']);
            return;
        }
    }
    $balance = wallet_balance($db, (int) $uid);
    $price = $providerType === 'smm'
        ? store_smm_sale_price_cents($db, $svc, $offer, $qty)
        : (int) ($offer['price_usd_cents'] ?? 0);
    if ($price <= 0) {
        store_flow_set($rshq, $uid, null);
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⛔ هذا العرض لا يملك سعرًا صالحًا؛ أوقفنا الشراء.']);
        return;
    }

    $live = store_live_orders_enabled($db);
    $client = store_client($db);
    $providerId = (int) $svc['provider_service_id'];
    $useProvider = ((string) ($svc['provider'] ?? 's7sh') === 's7sh' && $client !== null && $live && $providerId > 0);
    $totalMinor = 0;
    $providerError = '';
    $providerEnough = true;

    if (!$useProvider && $providerType !== 'smm') {
        $price = (int) ($offer['price_usd_cents'] ?? 0);
    }

    if ($useProvider) {
        $quote = $client->quote(
            $providerId,
            $qty,
            !empty($offer['provider_package_id']) ? (int) $offer['provider_package_id'] : null,
            $inputs,
            (string) ($offer['provider_section_id'] ?? ''),
            (string) ($offer['provider_option_id'] ?? '')
        );
        if (!$quote['ok']) {
            $providerError = (string) $quote['error'];
        } else {
            $qd = $quote['data']['data'] ?? [];
            $totalMinor = (int) ($qd['total_minor'] ?? 0);
            $providerEnough = ($qd['sufficient_balance'] ?? true) !== false;
            if ($totalMinor > 0) {
                $overrideCents = $offer['price_override_cents'] ?? $svc['price_override_cents'] ?? null;
                $price = store_pricing_sale_cents($db, 's7sh', (int) $svc['category_id'], $totalMinor, $overrideCents);
            }
        }
    }

    if ($providerError !== '') {
        store_flow_set($rshq, $uid, null);
        bot('sendMessage', [
            'chat_id' => $chat_id,
            'text' => "⚠️ تعذر حساب سعر الطلب لدى S7SH، لم يُخصم أي رصيد.\n\n<code>" . store_esc(mb_substr($providerError, 0, 250)) . "</code>\n\nحاول لاحقًا أو تواصل مع الإدارة.",
            'parse_mode' => 'HTML',
        ]);
        return;
    }
    if (!$providerEnough) {
        store_flow_set($rshq, $uid, null);
        bot('sendMessage', [
            'chat_id' => $chat_id,
            'text' => "⚠️ رصيد المتجر لدى S7SH غير كافٍ لتنفيذ هذا الطلب حاليًا.\nلم يُخصم من رصيدك شيء. تواصل مع الإدارة.",
        ]);
        return;
    }

    $lines = [
        '🧾 <b>معاينة الطلب</b>',
        '━━━━━━━━━━━━━━',
        '📦 ' . store_esc($svc['name']),
        '💠 ' . store_esc($offer['name']),
        '📥 الكمية: ' . $qty,
        '💰 السعر: <b>' . store_usd_money($price) . '</b>',
    ];
    if ($useProvider && $totalMinor > 0) {
        $lines[] = '💵 سعر المزود: ' . store_usd_money($totalMinor);
    }
    $lines[] = '💳 رصيد محفظتك: <b>' . store_usd_money($balance) . '</b>';
    if (!empty($flow['values'])) {
        $lines[] = '';
        $lines[] = '📋 بيانات الطلب:';
        foreach ($flow['fields'] ?? [] as $f) {
            $val = $flow['values'][$f['key']] ?? '';
            if ($val !== '') {
                $lines[] = '• ' . store_esc($f['label']) . ': <code>' . store_esc($val) . '</code>';
            }
        }
    }
    $lines[] = '';
    $enough = $price > 0 && $balance >= $price;
    $lines[] = $enough
        ? '✅ رصيد محفظتك كافٍ. اضغط «تأكيد الدفع» ليُخصم المبلغ ويُرسل الطلب.'
        : ($price <= 0 ? '⛔ سعر هذا العرض غير مضبوط؛ أوقفنا الشراء لحماية رصيدك.' : '⚠️ رصيد محفظتك لا يكفي. اشحنها أولًا ثم أعد المعاينة.');

    $buttons = [];
    if ($enough) {
        $buttons[] = [['text' => '✅ تأكيد الدفع', 'callback_data' => 'st|pay', 'style' => 'success']];
    }
    $buttons[] = [['text' => '🔄 إعادة المعاينة', 'callback_data' => 'st|confirm', 'style' => 'primary']];
    $buttons[] = [['text' => '❌ إلغاء', 'callback_data' => 'st|cancel', 'style' => 'danger']];

    $flow['t'] = 'ready';
    $flow['currency'] = 'USD';
    if (empty($flow['checkout_key'])) $flow['checkout_key'] = bin2hex(random_bytes(16));
    $flow['offer'] = (int) $offer['id'];
    $flow['price'] = $price;
    $flow['qty'] = $qty;
    $flow['total_minor'] = $totalMinor;
    $flow['provider_checked'] = $useProvider ? 1 : 0;
    store_flow_set($rshq, $uid, $flow);

    bot('sendMessage', [
        'chat_id' => $chat_id,
        'text' => implode("\n", $lines),
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => $buttons]),
    ]);
}

function store_provider_result_requires_refund(string $status, bool $final): bool
{
    return $final && in_array(strtolower(trim($status)), ['rejected', 'cancelled', 'canceled'], true);
}

function store_map_provider_status(string $status, bool $final): string
{
    $status = strtolower(trim($status));
    if ($status === 'completed') {
        return 'completed';
    }
    if ($status === 'rejected' || $status === 'cancelled' || $status === 'canceled') {
        // A non-final rejection may still be revised by the provider. Keep it
        // in the open-order polling set until the provider marks it final.
        return $final ? 'rejected' : 'review';
    }
    if (in_array($status, ['review', 'review_required', 'unknown', 'manual_review'], true)) {
        return 'review';
    }
    if ($status === 'processing' || $status === 'pending' || $status === 'in_progress') {
        return 'processing';
    }
    // Unknown provider states are ambiguous. Never present them as processing;
    // keep the order held for explicit reconciliation.
    return 'review';
}

function store_format_result($result): string
{
    if (is_string($result)) {
        return trim($result);
    }
    if (!is_array($result)) {
        return '';
    }
    if (isset($result['delivery']) && function_exists('canboso_result_text')) {
        return canboso_result_text(['data' => $result]);
    }
    if (array_is_list($result)) {
        $parts = [];
        foreach ($result as $item) {
            if (is_array($item)) {
                $parts[] = (string) ($item['label'] ?? $item['value'] ?? json_encode($item, JSON_UNESCAPED_UNICODE));
            } else {
                $parts[] = (string) $item;
            }
        }
        return implode("\n", array_filter($parts, fn($v) => trim((string) $v) !== ''));
    }
    $parts = [];
    foreach ($result as $k => $v) {
        $parts[] = is_scalar($v) ? ($k . ': ' . $v) : ($k . ': ' . json_encode($v, JSON_UNESCAPED_UNICODE));
    }
    return implode("\n", $parts);
}

function store_notify_completion(mysqli $db, int $orderId): void
{
    $order = store_one($db, "SELECT * FROM store_orders WHERE id=?", 'i', [$orderId]);
    if (!$order) {
        return;
    }
    // Referral commissions are awarded only after a provider-confirmed completed
    // order. The wallet ledger and unique order key make repeated syncs idempotent.
    if ((string) ($order['status'] ?? '') === 'completed' && (int) ($order['amount_usd_cents'] ?? 0) > 0) {
        try {
            wallet_referral_award_for_order(
                $db,
                (int) $order['user_id'],
                $orderId,
                (int) $order['amount_usd_cents']
            );
        } catch (Throwable $e) {
            error_log('Referral commission award failed for store order #' . $orderId . ': ' . $e->getMessage());
        }
    }
    // Keep legacy sent rows (no timestamp) protected from duplicate delivery,
    // but allow the five-minute lease below to reclaim a crashed sender.
    if ((int) $order['proof_sent'] === 1) {
        $sentAt = trim((string) ($order['proof_sent_at'] ?? ''));
        if ($sentAt === '' || strtotime($sentAt) >= time() - 300) {
            return;
        }
    }
    $result = store_format_result(json_decode((string) ($order['provider_result'] ?? ''), true));
    $text = "✅ <b>تم تنفيذ طلبك #{$orderId}</b>\n"
        . "━━━━━━━━━━━━━━\n"
        . '📦 ' . store_esc($order['service_name']) . "\n"
        . '💠 ' . store_esc($order['offer_name']) . ' × ' . (int) $order['qty'] . "\n"
        . '💰 ' . ((int) ($order['amount_usd_cents'] ?? 0) > 0 ? store_usd_money((int) $order['amount_usd_cents']) : store_money($db, (int) $order['amount_points'])) . "\n";
    if ((string) $order['provider_reference'] !== '') {
        $text .= '🔖 مرجع S7SH: <code>' . store_esc($order['provider_reference']) . "</code>\n";
    }
    if ($result !== '') {
        $text .= "\n📋 نتيجة التنفيذ:\n" . store_esc(mb_substr($result, 0, 3000)) . "\n";
    }
    $text .= "\n🕒 " . date('Y-m-d H:i');
    // Claim delivery atomically before sending so concurrent sync workers
    // cannot deliver the same credentials/result twice.
    // A worker crash after claiming must not strand delivery forever. A five-minute
    // lease permits a later sync pass to retry; legacy sent rows with no timestamp
    // are deliberately not reclaimed to avoid duplicate historical deliveries.
    // A unique token prevents an expired worker from releasing a newer worker's claim.
    $claimToken = bin2hex(random_bytes(16));
    $claim = $db->prepare("UPDATE store_orders SET proof_sent=1, proof_sent_at=NOW(), proof_sent_token=? WHERE id=? AND status='completed' AND (proof_sent=0 OR (proof_sent=1 AND proof_sent_at IS NOT NULL AND proof_sent_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)))");
    if (!$claim) return;
    $claim->bind_param('si', $claimToken, $orderId);
    if (!$claim->execute() || $claim->affected_rows !== 1) {
        $claim->close();
        return;
    }
    $claim->close();
    store_commit($db);
    // Telegram's bot() wrapper returns the decoded Bot API response. If the
    // API explicitly rejects the message (or the request fails), release the
    // claim so a later sync pass can retry delivery.
    $sent = false;
    try {
        $response = bot('sendMessage', [
            'chat_id' => (int) $order['user_id'],
            'text' => $text,
            'parse_mode' => 'HTML',
        ]);
        $sent = is_object($response) && !empty($response->ok);
    } catch (Throwable $e) {
        $sent = false;
    }
    if (!$sent) {
        $release = $db->prepare("UPDATE store_orders SET proof_sent=0, proof_sent_at=NULL, proof_sent_token='' WHERE id=? AND status='completed' AND proof_sent=1 AND proof_sent_token=?");
        if ($release) {
            $release->bind_param('is', $orderId, $claimToken);
            $release->execute();
            $release->close();
            store_commit($db);
        }
    }
}

function store_mark_legacy_order_review(mysqli $db, int $orderId, string $note): bool
{
    if ($orderId <= 0) {
        return false;
    }
    $stmt = $db->prepare("UPDATE store_orders SET status='review', note=? WHERE id=? AND status NOT IN ('refunded','completed')");
    if (!$stmt) {
        return false;
    }
    $note = mb_substr($note, 0, 250);
    $stmt->bind_param('si', $note, $orderId);
    $ok = $stmt->execute() && $stmt->affected_rows === 1;
    $stmt->close();
    return $ok;
}

function store_refund_order(mysqli $db, array &$rshq, array $order, string $reason = '', bool $notify = true): void
{
    $orderId = (int) ($order['id'] ?? 0);
    $uid = (string) ($order['user_id'] ?? '');
    if ($orderId <= 0 || $uid === '') {
        return;
    }
    $current = store_one($db, "SELECT status FROM store_orders WHERE id=?", 'i', [$orderId]);
    if (!$current || in_array((string) $current['status'], ['refunded', 'completed'], true)) {
        return;
    }
    $usdAmount = (int) ($order['amount_usd_cents'] ?? 0);
    if ($usdAmount > 0) {
        $refund = wallet_refund_store_order($db, $orderId, (int) ($GLOBALS['joo'] ?? 0), $reason);
        // A concurrent completion may win after the preliminary read above.
        // The wallet helper re-checks the locked row; never announce a refund
        // when that authoritative transaction reports a terminal duplicate.
        if (!empty($refund['duplicate'])) {
            return;
        }
        $amountText = wallet_format_display_currency($usdAmount);
    } else {
        // Historical points are not money in the USD wallet. A legacy order
        // must be reconciled manually; do not credit either points or dollars.
        $reviewNote = 'Legacy points order requires manual reconciliation. ' . $reason;
        if (!store_mark_legacy_order_review($db, $orderId, $reviewNote)) {
            // A concurrent completion/refund may have won after the preliminary
            // read. Do not send a stale "needs review" notification.
            return;
        }
        store_commit($db);
        if ($notify) {
            bot('sendMessage', [
                'chat_id' => (int) $uid,
                'text' => "🔎 طلبك القديم #{$orderId} (" . ($order['offer_name'] ?? '') . ") يحتاج مراجعة مالية لأن سعره غير محفوظ بالدولار. لم نضف أي رصيد تلقائيًا. ستراجعه الإدارة.",
                'parse_mode' => 'HTML',
            ]);
            bot('sendMessage', [
                'chat_id' => (int) ($GLOBALS['joo'] ?? 0),
                'text' => "⚠️ طلب قديم يحتاج تسوية يدوية #{$orderId}. المستخدم: {$uid}. السبب: " . store_esc($reason),
                'parse_mode' => 'HTML',
            ]);
        }
        return;
    }
    if ($notify) {
        bot('sendMessage', [
            'chat_id' => (int) $uid,
            'text' => "💸 تم استرجاع رصيد طلبك #{$orderId} (" . ($order['offer_name'] ?? '') . ").\n"
                . 'المبلغ: ' . $amountText . ($reason !== '' ? "\nالسبب: " . store_esc($reason) : ''),
            'parse_mode' => 'HTML',
        ]);
    }
}

function store_apply_provider_create_snapshot(mysqli $db, int $orderId, string $local, string $providerUuid, string $providerStatus, bool $final, string $reference, int $totalMinor, string $result): bool
{
    if ($orderId <= 0) {
        return false;
    }
    $stmt = $db->prepare(
        "UPDATE store_orders SET status=?, provider_order_uuid=?, provider_status=?, provider_final=?, provider_reference=?, provider_total_minor=?, provider_result=?, note='' WHERE id=? AND status NOT IN ('completed','refunded') AND provider_final=0"
    );
    if (!$stmt) {
        return false;
    }
    $finalInt = $final ? 1 : 0;
    $stmt->bind_param('sssisisi', $local, $providerUuid, $providerStatus, $finalInt, $reference, $totalMinor, $result, $orderId);
    $ok = $stmt->execute() && $stmt->affected_rows === 1;
    $stmt->close();
    return $ok;
}

function store_mark_order_completed(mysqli $db, int $orderId): bool
{
    if ($orderId <= 0) {
        return false;
    }
    $stmt = $db->prepare("UPDATE store_orders SET status='completed', completed_at=NOW(), proof_sent=0 WHERE id=? AND status IN ('pending','processing','review')");
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('i', $orderId);
    $ok = $stmt->execute() && $stmt->affected_rows === 1;
    $stmt->close();
    if ($ok) {
        $owner = $db->prepare("SELECT user_id FROM store_orders WHERE id=? LIMIT 1");
        if ($owner) {
            $owner->bind_param('i', $orderId);
            if ($owner->execute()) {
                $order = $owner->get_result()->fetch_assoc();
                $telegramId = (int) ($order['user_id'] ?? 0);
                if ($telegramId > 0) {
                    try {
                        cr7_levels_sync_user($db, $telegramId);
                    } catch (Throwable $e) {
                        // The completed order remains authoritative; the next levels
                        // screen safely retries the idempotent reward synchronization.
                        error_log('[cr7-levels] reward sync failed: ' . get_class($e));
                    }
                }
            }
            $owner->close();
        }
    }
    return $ok;
}

function store_apply_provider_error(mysqli $db, int $orderId, string $providerCode, string $note): bool
{
    if ($orderId <= 0) {
        return false;
    }
    $stmt = $db->prepare("UPDATE store_orders SET status='review', provider_status=?, note=? WHERE id=? AND status NOT IN ('completed','refunded') AND provider_final=0");
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('ssi', $providerCode, $note, $orderId);
    $ok = $stmt->execute() && $stmt->affected_rows === 1;
    $stmt->close();
    return $ok;
}

function store_apply_provider_snapshot(mysqli $db, int $orderId, string $local, string $providerStatus, bool $final, string $reference, string $result, int $totalMinor): bool
{
    if ($orderId <= 0) {
        return false;
    }
    $stmt = $db->prepare(
        "UPDATE store_orders SET status=?, provider_status=?, provider_final=?, provider_reference=?, provider_result=?, provider_total_minor=? WHERE id=? AND status NOT IN ('completed','refunded') AND provider_final=0"
    );
    if (!$stmt) {
        return false;
    }
    $finalInt = $final ? 1 : 0;
    $stmt->bind_param('ssissii', $local, $providerStatus, $finalInt, $reference, $result, $totalMinor, $orderId);
    $ok = $stmt->execute() && $stmt->affected_rows === 1;
    $stmt->close();
    return $ok;
}

function store_completion_delivery_candidates(mysqli $db, int $limit = 10): array
{
    $limit = max(1, min(50, $limit));
    $rows = store_q(
        $db,
        "SELECT id FROM store_orders WHERE status='completed' AND (proof_sent=0 OR (proof_sent=1 AND proof_sent_at IS NOT NULL AND proof_sent_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE))) ORDER BY id ASC LIMIT {$limit}"
    );
    return is_array($rows) ? $rows : [];
}

function store_retry_completion_deliveries(mysqli $db, int $limit = 10): int
{
    // Completed orders are not part of provider polling. Scan them separately
    // so crashes between status commit and Telegram claim, as well as expired
    // delivery leases, are actually retried on later bot updates.
    $rows = store_completion_delivery_candidates($db, $limit);
    $attempted = 0;
    foreach ($rows as $row) {
        $id = (int) ($row['id'] ?? 0);
        if ($id > 0) {
            store_notify_completion($db, $id);
            $attempted++;
        }
    }
    return $attempted;
}

function store_sync_order(mysqli $db, array &$rshq, array $order, int $timeout = 20): void
{
    $uuid = (string) ($order['provider_order_uuid'] ?? '');
    if ($uuid === '' || in_array((string) ($order['status'] ?? ''), ['completed', 'refunded'], true)) {
        return;
    }
    $service = store_service($db, (int) ($order['service_id'] ?? 0));
    if (!$service || (string) ($service['provider'] ?? 's7sh') !== 's7sh') {
        return;
    }
    $client = store_client($db);
    if ($client === null) {
        return;
    }
    $res = $client->order_status($uuid, $timeout);
    $orderId = (int) $order['id'];
    store_q($db, "UPDATE store_orders SET last_checked_at=NOW() WHERE id=?", 'i', [$orderId]);
    if (!$res['ok']) {
        store_commit($db);
        return;
    }
    $d = $res['data']['data'] ?? [];
    if (!is_array($d) || (array_key_exists('found', $d) && $d['found'] === false)) {
        store_commit($db);
        return;
    }
    $pstatus = (string) ($d['status'] ?? 'pending');
    $final = !empty($d['final']);
    $local = store_map_provider_status($pstatus, $final);
    $reference = (string) ($d['reference'] ?? ($order['provider_reference'] ?? ''));
    $result = json_encode($d['result'] ?? [], JSON_UNESCAPED_UNICODE);
    $totalMinor = (int) ($d['total_minor'] ?? ($order['provider_total_minor'] ?? 0));

    // Only the worker that atomically applies the provider snapshot may
    // trigger follow-up actions. A stale poll must not refund or notify based
    // on a response rejected by the provider_final/terminal-state guard.
    $applied = store_apply_provider_snapshot($db, $orderId, $local, $pstatus, $final, $reference, (string) $result, $totalMinor);
    store_commit($db);
    if (!$applied) {
        return;
    }

    if (store_provider_result_requires_refund($pstatus, $final)) {
        store_refund_order($db, $rshq, array_merge($order, ['status' => $local]), 'رفض المزود الطلب', true);
    } elseif ($local === 'completed') {
        store_notify_completion($db, $orderId);
    }
}

function store_sync_open_orders(mysqli $db, array &$rshq, ?int $uid = null, int $limit = 10, int $timeout = 20): int
{
    $limit = max(1, min(50, $limit));
    $sql = "SELECT o.* FROM store_orders o
            INNER JOIN store_services s ON s.id=o.service_id
            WHERE o.status IN ('pending','processing','review')
            AND ((s.provider='s7sh' AND o.provider_order_uuid<>'') OR (s.provider='smm' AND o.provider_reference<>''))
            AND o.provider_final=0
            AND (o.last_checked_at IS NULL OR o.last_checked_at < (NOW() - INTERVAL 30 SECOND))";
    $types = '';
    $params = [];
    if ($uid !== null) {
        $sql .= " AND user_id=?";
        $types = 'i';
        $params[] = $uid;
    }
    $sql .= " ORDER BY id ASC LIMIT {$limit}";
    $orders = store_q($db, $sql, $types, $params) ?: [];
    $checked = 0;
    foreach ($orders as $order) {
        $service = store_service($db, (int) ($order['service_id'] ?? 0));
        if ($service && (string) ($service['provider'] ?? '') === 'smm') {
            store_sync_smm_order($db, $rshq, $order);
        } else {
            store_sync_order($db, $rshq, $order, $timeout);
        }
        $checked++;
    }
    return $checked;
}

/**
 * Opportunistic background sync: called on each webhook update, throttled to
 * one provider poll per window so a completed order reaches the buyer without
 * waiting for them to open "طلباتي". No cron needed on Railway.
 */
function store_tick(mysqli $db, array &$rshq): void
{
    // Delivery retries are independent of provider availability and live-order
    // configuration; a completed purchase still needs its Telegram result.
    store_retry_completion_deliveries($db, 10);
    $s7shReady = store_live_orders_enabled($db) && store_client($db) !== null;
    $smmReady = trim((string) ($rshq['sSite'] ?? '')) !== '' && trim((string) ($rshq['sToken'] ?? '')) !== '';
    if (!$s7shReady && !$smmReady) {
        return;
    }
    $window = 30;
    $last = (int) store_setting($db, 'sync_at', '0');
    if ($last > 0 && (time() - $last) < $window) {
        return;
    }
    store_save_setting($db, 'sync_at', (string) time());
    store_commit($db);
    store_sync_open_orders($db, $rshq, null, 1, 8);
}


function store_pay(mysqli $db, array &$rshq, $chat_id, $uid): void
{
    $flow = store_flow_get($rshq, $uid);
    if (!$flow || ($flow['t'] ?? '') !== 'ready') {
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⌛ انتهت جلسة الطلب. ابدأ من جديد عبر المتجر.']);
        return;
    }
    $offer = store_offer($db, (int) $flow['offer']);
    $svc = $offer ? store_service($db, (int) $offer['service_id']) : null;
    if (!$offer || !$svc || (int) $offer['active'] !== 1 || (int) $svc['active'] !== 1
        || (string) ($svc['fulfillment_mode'] ?? 'automatic') === 'support'
        || (string) ($svc['availability_status'] ?? 'available') !== 'available'
        || !store_service_has_verified_provider_cost($svc)
        || (int) ($offer['price_usd_cents'] ?? 0) <= 0) {
        store_flow_set($rshq, $uid, null);
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⚠️ هذا العرض لم يعد متاحًا أو لا يملك سعرًا صالحًا.']);
        return;
    }
    if (($flow['currency'] ?? '') !== 'USD') {
        store_flow_set($rshq, $uid, null);
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => 'ℹ️ تم تحديث إعدادات الطلب. أعد بدءه للحصول على معاينة جديدة.']);
        return;
    }
    $providerType = (string) ($svc['provider'] ?? 's7sh');
    $inputs = is_array($flow['values'] ?? null) ? $flow['values'] : [];
    $smmComments = $providerType === 'smm' ? store_smm_comments_lines((string) ($inputs['smm_comments'] ?? '')) : [];
    $qty = $providerType === 'smm' ? ($smmComments ? count($smmComments) : (int) ($inputs['smm_quantity'] ?? 0)) : max(1, (int) ($flow['qty'] ?? $offer['qty']));
    $price = (int) ($flow['price'] ?? 0);
    if ($providerType === 'smm') {
        if (!store_smm_live_enabled($db, $rshq)) {
            store_flow_set($rshq, $uid, null);
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⏸️ الشراء من مزود الرشق غير مفعّل حاليًا. لم يُخصم أي رصيد.']);
            return;
        }
        $freshSmmPrice = store_smm_sale_price_cents($db, $svc, $offer, $qty);
        if ($qty < (int) $svc['min_qty'] || $qty > (int) $svc['max_qty'] || $freshSmmPrice <= 0) {
            store_flow_set($rshq, $uid, null);
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⚠️ تعذر تأكيد كمية أو سعر الخدمة لدى المزود. لم يُخصم أي رصيد.']);
            return;
        }
        if ($freshSmmPrice !== $price) {
            $flow['price'] = $freshSmmPrice;
            $flow['qty'] = $qty;
            store_flow_set($rshq, $uid, $flow);
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => '🔄 تم تحديث السعر حسب كمية الخدمة. راجع السعر الجديد قبل الدفع.']);
            store_send_confirm($db, $rshq, $chat_id, $uid);
            return;
        }
        $price = $freshSmmPrice;
    }
    $balance = wallet_balance($db, (int) $uid);
    if ($price <= 0) {
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⛔ سعر هذا العرض غير مضبوط. أوقفنا الشراء، راجع الإدارة.']);
        return;
    }
    if ($balance < $price) {
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⚠️ رصيد محفظتك لا يكفي لإتمام الطلب.']);
        return;
    }

    $client = store_client($db);
    $live = store_live_orders_enabled($db);
    $providerId = (int) $svc['provider_service_id'];
    $useProvider = ($providerType === 's7sh' && $client !== null && $live && $providerId > 0);
    if ($providerType === 'canboso') {
        if (!canboso_live_enabled()) {
            store_flow_set($rshq, $uid, null);
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⏸️ متجر الاشتراكات الرقمية غير مفعّل للشراء حاليًا. لم يُخصم أي رصيد.']);
            return;
        }
        $openOrder = store_one($db,
            "SELECT id FROM store_orders WHERE user_id=? AND service_id=? AND status IN ('pending','processing','review') ORDER BY id DESC LIMIT 1",
            'ii', [(int) $uid, (int) $svc['id']]
        );
        if ($openOrder) {
            store_flow_set($rshq, $uid, null);
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⏳ لديك طلب سابق لهذا الاشتراك قيد التحقق (#' . (int) $openOrder['id'] . '). لم يُخصم أي رصيد جديد.']);
            return;
        }
    }
    $totalMinor = (int) ($flow['total_minor'] ?? 0);

    // In manual/offline mode, never charge a stale preview after an admin price edit.
    if (!$useProvider && $providerType !== 'smm' && $price !== (int) $offer['price_usd_cents']) {
        $flow['price'] = (int) $offer['price_usd_cents'];
        store_flow_set($rshq, $uid, $flow);
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '🔄 تغيّر سعر العرض. لم يُخصم أي رصيد؛ أعد مراجعة السعر الجديد.']);
        store_send_confirm($db, $rshq, $chat_id, $uid);
        return;
    }

    // Re-quote right before charging: S7SH prices move with the USD rate, and
    // max_total_minor must match the amount actually charged. A price change
    // sends the buyer back to the preview instead of charging silently.
    if ($useProvider) {
        $quote = $client->quote(
            $providerId,
            $qty,
            !empty($offer['provider_package_id']) ? (int) $offer['provider_package_id'] : null,
            is_array($flow['values'] ?? null) ? $flow['values'] : [],
            (string) ($offer['provider_section_id'] ?? ''),
            (string) ($offer['provider_option_id'] ?? '')
        );
        if (!$quote['ok']) {
            bot('sendMessage', [
                'chat_id' => $chat_id,
                'text' => "⚠️ تعذر تأكيد سعر الطلب لدى S7SH، لم يُخصم أي رصيد.\n\n<code>"
                    . store_esc(mb_substr((string) $quote['error'], 0, 250)) . '</code>',
                'parse_mode' => 'HTML',
            ]);
            return;
        }
        $qd = $quote['data']['data'] ?? [];
        $freshMinor = (int) ($qd['total_minor'] ?? 0);
        if (($qd['sufficient_balance'] ?? true) === false || $freshMinor <= 0) {
            bot('sendMessage', [
                'chat_id' => $chat_id,
                'text' => '⚠️ رصيد المتجر لدى S7SH غير كافٍ لتنفيذ الطلب حاليًا، لم يُخصم من رصيدك شيء.',
            ]);
            return;
        }
        $overrideCents = $offer['price_override_cents'] ?? $svc['price_override_cents'] ?? null;
        $freshPrice = store_pricing_sale_cents($db, 's7sh', (int) $svc['category_id'], $freshMinor, $overrideCents);
        if ($freshPrice !== $price) {
            $flow['price'] = $freshPrice;
            $flow['total_minor'] = $freshMinor;
            $flow['t'] = 'ready';
            store_flow_set($rshq, $uid, $flow);
            bot('sendMessage', [
                'chat_id' => $chat_id,
                'text' => '🔄 تغيّر سعر المزود قليلًا، لم يُخصم أي رصيد. هذه معاينة محدّثة:',
            ]);
            store_send_confirm($db, $rshq, $chat_id, $uid);
            return;
        }
        $totalMinor = $freshMinor;
    }

    // Consume the ready flow and use its stable key to make repeat taps idempotent.
    $checkoutKey = (string) ($flow['checkout_key'] ?? '');
    if (!preg_match('/^[a-f0-9]{32}$/', $checkoutKey)) $checkoutKey = bin2hex(random_bytes(16));
    store_flow_set($rshq, $uid, null);

    $uuid = store_uuid();
    $status = 'pending';
    $note = '';
    $providerOrderId = $uuid;
    $providerReference = '';
    $providerStatus = '';
    $providerFinal = 0;
    $providerResult = '';

    // 1) create the order and debit the USD wallet in one DB transaction.
    $ledgerKey = 'store-order:' . $checkoutKey;
    $existingOrder = store_one($db, "SELECT id FROM store_orders WHERE wallet_ledger_key=? LIMIT 1", 's', [$ledgerKey]);
    if ($existingOrder) {
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => 'ℹ️ تم استلام هذا الطلب مسبقًا. راجع «طلباتي من المتجر».']);
        return;
    }
    $orderId = 0;
    try {
        $uidValue = (string) $uid;
        $serviceIdValue = (string) (int) $svc['id'];
        $offerIdValue = (string) (int) $offer['id'];
        $qtyValue = (string) $qty;
        $amountValue = (string) $price;
        $inputsJson = json_encode($inputs, JSON_UNESCAPED_UNICODE);
        $empty = '';
        $totalValue = (string) $totalMinor;
        $insert = $db->prepare("INSERT INTO store_orders
            (user_id,service_id,offer_id,service_name,offer_name,qty,amount_points,amount_usd_cents,wallet_ledger_key,status,inputs,provider_order_uuid,merchant_ref,provider_total_minor,note)
            VALUES (?,?,?,?,?,?,0,?,?,?,?,?,?,?,?)");
        if (!$insert) throw new RuntimeException('تعذر تجهيز تسجيل الطلب.');
        $insert->bind_param('ssssssssssssss', $uidValue, $serviceIdValue, $offerIdValue, $svc['name'], $offer['name'], $qtyValue, $amountValue, $ledgerKey, $status, $inputsJson, $uuid, $empty, $totalValue, $empty);
        if (!$insert->execute()) { $insert->close(); throw new RuntimeException('تعذر تسجيل الطلب.'); }
        $orderId = (int) $insert->insert_id;
        $insert->close();
        $merchantRef = (string) $orderId;
        $updateRef = $db->prepare("UPDATE store_orders SET merchant_ref=? WHERE id=?");
        if (!$updateRef) throw new RuntimeException('تعذر حفظ مرجع الطلب.');
        $updateRef->bind_param('si', $merchantRef, $orderId);
        if (!$updateRef->execute() || $updateRef->affected_rows !== 1) { $updateRef->close(); throw new RuntimeException('تعذر حفظ مرجع الطلب.'); }
        $updateRef->close();
        wallet_apply_in_transaction($db, (int) $uid, $price, 'debit', $ledgerKey, 'store_order', (string) $orderId, 'شراء ' . mb_substr((string) $offer['name'], 0, 180));
        if ($providerType === 'canboso') {
            $concurrent = store_one($db,
                "SELECT id FROM store_orders WHERE user_id=? AND service_id=? AND id<>? AND status IN ('pending','processing','review') LIMIT 1 FOR UPDATE",
                'iii', [(int) $uid, (int) $svc['id'], $orderId]
            );
            if ($concurrent) throw new DomainException('CANBOSO_DUPLICATE_OPEN_ORDER');
        }
        store_commit($db);
    } catch (Throwable $e) {
        $db->rollback();
        // The lookup is read-only; do not leave a new transaction open on this
        // error path after the atomic checkout transaction has been rolled back.
        $already = store_one($db, "SELECT id FROM store_orders WHERE wallet_ledger_key=? LIMIT 1", 's', [$ledgerKey]);
        $openCanboso = $providerType === 'canboso'
            ? store_one($db, "SELECT id FROM store_orders WHERE user_id=? AND service_id=? AND status IN ('pending','processing','review') ORDER BY id DESC LIMIT 1", 'ii', [(int) $uid, (int) $svc['id']])
            : null;
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => $already
            ? 'ℹ️ تم تسجيل هذا الطلب مسبقًا. راجع «طلباتي من المتجر».'
            : ($openCanboso
                ? '⏳ يوجد طلب سابق لهذا الاشتراك قيد التحقق (#' . (int) $openCanboso['id'] . '). لم يُخصم أي رصيد جديد.'
                : '⚠️ تعذر تسجيل الطلب أو خصم المحفظة؛ لم يتم إرسال الطلب للمزود. حاول مجددًا.')]);
        return;
    }

    // 2) Canboso digital subscription fulfilment.
    // Reuse the checkout ledger key as the upstream idempotency key. Ambiguous
    // network/429/5xx outcomes stay held for reconciliation; never blind-retry.
    if ($providerType === 'canboso') {
        $canbosoPurchaseInput = [
            'product_id' => (string) $svc['provider_service_id'],
            'quantity' => $qty,
            'customer_email' => (string) ($inputs['customer_email'] ?? ''),
            'slot_months' => (int) ($inputs['slot_months'] ?? 0),
            'idempotency_key' => $ledgerKey,
        ];
        if (isset($inputs['customer_accounts']) && trim((string) $inputs['customer_accounts']) !== '') {
            $canbosoPurchaseInput['customer_accounts'] = (string) $inputs['customer_accounts'];
        }
        $purchase = canboso_purchase($canbosoPurchaseInput);
        if (!empty($purchase['ok'])) {
            $payload = $purchase['data']['data'] ?? $purchase['data'];
            $providerOrder = is_array($payload['order'] ?? null) ? $payload['order'] : [];
            $referenceSource = $providerOrder;
            foreach (['orderCode', 'order_code', 'order_id', 'id'] as $referenceField) {
                if (empty($referenceSource[$referenceField]) && !empty($payload[$referenceField])) {
                    $referenceSource[$referenceField] = $payload[$referenceField];
                }
            }
            $providerReference = canboso_order_reference($referenceSource);
            // HTTP 200 means the purchase was accepted, not necessarily fulfilled.
            // Manual slot/account-upgrade orders can remain paid; missing status is
            // therefore unknown/review and must never be promoted to completed.
            $upstreamStatus = strtolower(trim((string) ($providerOrder['status'] ?? 'unknown')));
            $providerStatus = $upstreamStatus !== '' ? $upstreamStatus : 'unknown';
            $providerFinal = in_array($providerStatus, ['completed','complete','success','fulfilled','done','failed','rejected','cancelled','canceled'], true) ? 1 : 0;
            $status = canboso_status_is_completed($providerStatus) ? 'completed' : 'review';
            $providerResult = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($providerReference === '' && !$providerFinal) {
                $providerResult = canboso_reconciliation_snapshot(['ok' => true, 'data' => $purchase['data']]);
            }
            $stmt = $db->prepare("UPDATE store_orders SET status=?,provider_status=?,provider_final=?,provider_reference=?,provider_total_minor=?,provider_result=?,note='',last_checked_at=NOW() WHERE id=? AND status='pending'");
            $snapshotSaved = false;
            if ($stmt) {
                $providerCost = (int) ($svc['cost_usd_cents'] ?? 0);
                $stmt->bind_param('ssisisi', $status, $providerStatus, $providerFinal, $providerReference, $providerCost, $providerResult, $orderId);
                $snapshotSaved = $stmt->execute() && $stmt->affected_rows === 1;
                $stmt->close();
            }
            if (!$snapshotSaved) {
                $status = 'review';
                $note = 'تعذر حفظ نتيجة Canboso محليًا؛ يلزم فحص الطلب قبل أي إعادة محاولة.';
                store_q($db, "UPDATE store_orders SET status='review',provider_status='unknown',provider_final=0,note=? WHERE id=? AND status='pending'", 'si', [$note, $orderId]);
            }
            store_commit($db);
            if ($snapshotSaved && $status === 'completed') {
                store_notify_completion($db, $orderId);
            } elseif ($snapshotSaved && in_array($providerStatus, ['failed','rejected','cancelled','canceled'], true)) {
                $orderRow = store_one($db, "SELECT * FROM store_orders WHERE id=?", 'i', [$orderId]);
                if ($orderRow) {
                    store_refund_order($db, $rshq, $orderRow, 'أكد Canboso أن تنفيذ الطلب فشل.', true);
                    $current = store_one($db, "SELECT status FROM store_orders WHERE id=?", 'i', [$orderId]);
                    $status = $current ? (string) $current['status'] : 'review';
                }
            }
        } else {
            $http = (int) ($purchase['status'] ?? 0);
            // 409 can mean an upstream purchase is still in progress or an
            // idempotency conflict. Never refund it as a definitive rejection.
            $ambiguous = !empty($purchase['ambiguous']) || in_array($http, [0, 408, 409, 429], true) || $http >= 500;
            $providerStatus = $ambiguous ? 'unknown' : 'failed';
            $err = mb_substr((string) ($purchase['error'] ?? 'تعذر إتمام طلب Canboso.'), 0, 240);
            $retrySnapshot = $ambiguous ? canboso_reconciliation_snapshot($purchase) : '';
            store_q($db,
                "UPDATE store_orders SET status='review',provider_status=?,provider_final=0,note=?,provider_result=?,last_checked_at=NOW() WHERE id=? AND status='pending'",
                'sssi',
                [$providerStatus, $err, $retrySnapshot, $orderId]
            );
            store_commit($db);
            if (!$ambiguous && $http >= 400 && $http < 500) {
                $orderRow = store_one($db, "SELECT * FROM store_orders WHERE id=?", 'i', [$orderId]);
                if ($orderRow) {
                    store_refund_order($db, $rshq, $orderRow, 'رفض Canboso الطلب قبل التنفيذ: ' . $err, true);
                    $current = store_one($db, "SELECT status FROM store_orders WHERE id=?", 'i', [$orderId]);
                    $status = $current ? (string) $current['status'] : 'review';
                }
            } else {
                $status = 'review';
                $note = $err;
            }
        }
    }

    // 3) Standard SMM-panel fulfilment. An ambiguous response is held for review;
    // never issue a blind retry because the provider may already have accepted it.
    if ($providerType === 'smm') {
        $placed = store_smm_place_order($rshq, $svc, $inputs, $qty);
        if (!empty($placed['ok'])) {
            $providerReference = (string) $placed['order_id'];
            $providerStatus = 'pending';
            $providerResult = json_encode($placed['snapshot'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $offerCostMicros = (int) ($offer['cost_usd_micros'] ?? 0);
            $serviceCostMicros = (int) ($svc['cost_usd_micros'] ?? 0);
            $providerCost = store_smm_cost_cents_for_quantity($offerCostMicros > 0 ? $offerCostMicros : $serviceCostMicros, $qty);
            store_q($db,
                "UPDATE store_orders SET status='pending',provider_status='pending',provider_final=0,provider_reference=?,provider_total_minor=?,provider_result=?,note='',last_checked_at=NULL WHERE id=? AND status='pending'",
                'sisi', [$providerReference, $providerCost, $providerResult, $orderId]
            );
            store_commit($db);
            $status = 'pending';
        } else {
            $status = 'review';
            $providerStatus = 'unknown';
            $note = mb_substr((string) ($placed['error'] ?? 'لم يؤكد مزود الرشق نتيجة الطلب.'), 0, 240);
            store_q($db,
                "UPDATE store_orders SET status='review',provider_status='unknown',provider_final=0,note=?,last_checked_at=NOW() WHERE id=? AND status='pending'",
                'si', [$note, $orderId]
            );
            store_commit($db);
        }
    }

    // 4) S7SH fulfilment; ambiguous failures stay held for admin review.
    if ($useProvider) {
        $maxTotal = $totalMinor > 0 ? $totalMinor : max(1, (int) ($svc['cost_usd_cents'] ?? 0));
        $create = $client->create_order(
            $providerId,
            $qty,
            $uuid,
            $maxTotal,
            $inputs,
            (string) $orderId,
            '1',
            !empty($offer['provider_package_id']) ? (int) $offer['provider_package_id'] : null,
            (string) ($offer['provider_section_id'] ?? ''),
            (string) ($offer['provider_option_id'] ?? ''),
            'kilwa-store'
        );
        if ($create['ok']) {
            $d = $create['data']['data'] ?? [];
            $providerStatus = (string) ($d['status'] ?? 'pending');
            $providerFinal = !empty($d['final']) ? 1 : 0;
            $status = store_map_provider_status($providerStatus, (bool) $providerFinal);
            $providerOrderId = (string) ($d['order_uuid'] ?? $uuid);
            $providerReference = (string) ($d['reference'] ?? '');
            $providerResult = json_encode($d['result'] ?? [], JSON_UNESCAPED_UNICODE);
            $totalMinor = (int) ($d['total_minor'] ?? $totalMinor);
            $createSnapshotApplied = store_apply_provider_create_snapshot(
                $db, $orderId, $status, $providerOrderId, $providerStatus,
                (bool) $providerFinal, $providerReference, $totalMinor, (string) $providerResult
            );
            store_commit($db);
            if (!$createSnapshotApplied) {
                // A concurrent poll may already have committed a newer/final state.
                // Use the database's authoritative state for all subsequent messages.
                $currentOrder = store_one($db, "SELECT status,provider_reference,note FROM store_orders WHERE id=?", 'i', [$orderId]);
                if ($currentOrder) {
                    $status = (string) $currentOrder['status'];
                    $providerReference = (string) $currentOrder['provider_reference'];
                    $note = (string) $currentOrder['note'];
                }
            } elseif ($status === 'completed') {
                store_notify_completion($db, $orderId);
            } elseif (store_provider_result_requires_refund($providerStatus, (bool) $providerFinal)) {
                // A definitive rejection returned by the create endpoint must
                // follow the same verified, idempotent refund path as later polling.
                store_refund_order($db, $rshq, [
                    'id' => $orderId,
                    'user_id' => $uid,
                    'amount_points' => 0,
                    'amount_usd_cents' => $price,
                    'wallet_ledger_key' => $ledgerKey,
                    'offer_name' => $offer['name'],
                ], 'رفض المزود الطلب نهائيًا', true);
                $currentOrder = store_one($db, "SELECT status FROM store_orders WHERE id=?", 'i', [$orderId]);
                $status = $currentOrder ? (string) $currentOrder['status'] : 'review';
            }
        } else {
            $code = (string) ($create['code'] ?? '');
            $http = (int) ($create['status'] ?? 0);
            $err = mb_substr((string) $create['error'], 0, 250);
            $errorSnapshotApplied = store_apply_provider_error(
                $db, $orderId, $code !== '' ? $code : ($http === 402 ? 'insufficient_balance' : 'unknown'), $err
            );
            store_commit($db);
            if ($errorSnapshotApplied && ($http === 402 || $code === 'insufficient_balance')) {
                store_refund_order($db, $rshq, [
                    'id' => $orderId,
                    'user_id' => $uid,
                    'amount_points' => 0,
                    'amount_usd_cents' => $price,
                    'wallet_ledger_key' => $ledgerKey,
                    'offer_name' => $offer['name'],
                ], 'رصيد المتجر لدى S7SH غير كافٍ', true);
                $currentOrder = store_one($db, "SELECT status FROM store_orders WHERE id=?", 'i', [$orderId]);
                $status = $currentOrder ? (string) $currentOrder['status'] : 'review';
            } else {
                // Ambiguous errors never refund. A stale create response must
                // not overwrite a newer provider-final or terminal state.
                $currentOrder = store_one($db, "SELECT status,note FROM store_orders WHERE id=?", 'i', [$orderId]);
                $status = $currentOrder ? (string) $currentOrder['status'] : 'review';
                $note = $currentOrder ? (string) $currentOrder['note'] : $err;
            }
        }
    }

    $labels = [
        'pending' => '⏳ تم استلام طلبك وسيتم تنفيذه قريبًا.',
        'processing' => '⚙️ تم إرسال الطلب إلى S7SH وهو قيد التنفيذ.',
        'completed' => '✅ تم تنفيذ طلبك بنجاح.',
        'review' => '🔎 طلبك قيد مراجعة الإدارة وسيتم التواصل معك.',
        'refunded' => '💸 تعذر تنفيذ الطلب وأُعيد رصيدك بالكامل.',
    ];
    if ($status !== 'refunded' && $status !== 'completed') {
        bot('sendMessage', [
            'chat_id' => $chat_id,
            'text' => "✅ <b>تم إنشاء طلبك #{$orderId}</b>\n"
                . store_esc($svc['name']) . ' — ' . store_esc($offer['name']) . ' × ' . $qty . "\n"
                . '💰 ' . store_usd_money($price) . "\n\n"
                . ($labels[$status] ?? 'تم استلام الطلب.')
                . ($providerReference !== '' ? "\n🔖 مرجع S7SH: <code>" . store_esc($providerReference) . "</code>" : ''),
            'parse_mode' => 'HTML',
        ]);
    }

    $notify = store_admin_ids($db);
    $adminText = "🛒 <b>طلب متجر جديد #{$orderId}</b>\n"
        . '👤 المستخدم: <code>' . store_esc((string) $uid) . "</code>\n"
        . '📦 ' . store_esc($svc['name']) . "\n"
        . '💠 ' . store_esc($offer['name']) . ' × ' . $qty . "\n"
        . '💰 ' . store_usd_money($price) . "\n"
        . '📋 الحالة: ' . $status
        . ($providerReference !== '' ? "\n🔖 " . store_esc($providerReference) : '')
        . ($note !== '' ? "\n⚠️ " . store_esc($note) : '')
        . store_admin_order_input_notice($inputs);
    foreach ($notify as $adminChat) {
        bot('sendMessage', ['chat_id' => $adminChat, 'text' => $adminText, 'parse_mode' => 'HTML']);
    }
}

/* ------------------------------------------------------------------ */
/*  Callback router                                                    */
/* ------------------------------------------------------------------ */

function store_callback(mysqli $db, array &$rshq, $chat_id, $message_id, $uid, string $data): void
{
    $parts = explode('|', $data);
    $action = $parts[1] ?? 'home';

    // Stop the button spinner on fast navigation. Admin actions answer later
    // themselves, because some of them need to show an alert.
    $cq = (string) ($GLOBALS['store_cq_id'] ?? '');
    if ($cq !== '' && $action !== 'a') {
        bot('answerCallbackQuery', ['callback_query_id' => $cq]);
    }

    if ($action === 'cbhome') {
        store_show_provider_categories($db, $rshq, $chat_id, $message_id, 'canboso');
    } elseif ($action === 'smhome') {
        store_show_provider_categories($db, $rshq, $chat_id, $message_id, 'smm');
    } elseif ($action === 'cbc') {
        store_show_provider_services($db, $rshq, $chat_id, $message_id, (string) ($parts[2] ?? ''), (int) ($parts[3] ?? 0), (int) ($parts[4] ?? 0));
    } elseif ($action === 'cball') {
        store_show_provider_services($db, $rshq, $chat_id, $message_id, (string) ($parts[2] ?? ''), 0, (int) ($parts[3] ?? 0));
    } elseif ($action === 'cs') {
        store_show_service($db, $rshq, $chat_id, $message_id, (int) ($parts[2] ?? 0), (int) ($parts[3] ?? 0), (string) ($parts[4] ?? ''));
    } elseif ($action === 'co') {
        store_show_offer($db, $rshq, $chat_id, $message_id, (int) ($parts[2] ?? 0), (string) ($parts[3] ?? ''));
    } elseif ($action === 'home') {
        store_show_categories($db, $rshq, $chat_id, $message_id);
    } elseif ($action === 'conn') {
        store_profile($db, true);
        store_show_categories($db, $rshq, $chat_id, $message_id);
    } elseif ($action === 'all') {
        store_show_all_services($db, $rshq, $chat_id, $message_id, (int) ($parts[2] ?? 0));
    } elseif ($action === 'c') {
        store_show_services($db, $rshq, $chat_id, $message_id, (int) ($parts[2] ?? 0), (int) ($parts[3] ?? 0));
    } elseif ($action === 'findp') {
        store_provider_search_prompt($rshq, $chat_id, $message_id, $uid, (string) ($parts[2] ?? 'canboso'));
    } elseif ($action === 'find') {
        store_search_prompt($rshq, $chat_id, $message_id, $uid, (int) ($parts[2] ?? 0));
    } elseif ($action === 'results') {
        store_show_search_results($db, $rshq, $chat_id, $message_id, $uid, (int) ($parts[2] ?? 0));
    } elseif ($action === 's') {
        store_show_service($db, $rshq, $chat_id, $message_id, (int) ($parts[2] ?? 0), (int) ($parts[3] ?? 0));
    } elseif ($action === 'o') {
        store_show_offer($db, $rshq, $chat_id, $message_id, (int) ($parts[2] ?? 0));
    } elseif ($action === 'buy') {
        store_begin_offer($db, $rshq, $chat_id, $uid, (int) ($parts[2] ?? 0));
    } elseif ($action === 'confirm') {
        store_send_confirm($db, $rshq, $chat_id, $uid);
    } elseif ($action === 'pay') {
        store_pay($db, $rshq, $chat_id, $uid);
    } elseif ($action === 'cancel') {
        store_flow_set($rshq, $uid, null);
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '❌ تم إلغاء الطلب.']);
    } elseif ($action === 'ord') {
        store_sync_open_orders($db, $rshq, (int) $uid, 5);
        store_show_orders($db, $rshq, $chat_id, $message_id, (int) $uid, (int) ($parts[2] ?? 0));
    } elseif ($action === 'a') {
        store_admin_router($db, $rshq, $chat_id, $message_id, $uid, $parts);
    } else {
        store_show_categories($db, $rshq, $chat_id, $message_id);
    }
}

/* ------------------------------------------------------------------ */
/*  Message handler (buyer inputs + admin inputs)                      */
/* ------------------------------------------------------------------ */

function store_message(mysqli $db, array &$rshq, $text, $chat_id, $uid): bool
{
    $text = trim((string) $text);

    // ---- admin prompt ----
    $admin = $rshq['store_admin'][$uid] ?? null;
    if (is_array($admin) && ($text !== '' && $text[0] !== '/')) {
        $needsNumber = in_array($admin['a'] ?? '', ['svc_price', 'offer_qty', 'offer_price'], true);
        if ($needsNumber && (!is_numeric($text) || (float) $text <= 0)) {
            // keep the prompt armed until a valid number arrives
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⚠️ أرسل رقمًا أكبر من صفر.']);
            return true;
        }
        unset($rshq['store_admin'][$uid]);
        SETJSON($rshq); // persist the cleared prompt before handling the value
        store_admin_input($db, $rshq, $chat_id, $uid, $admin, $text);
        return true;
    }

    // ---- buyer catalog search input ----
    $search = $rshq['store_search'][$uid] ?? null;
    if (is_array($search) && !empty($search['awaiting'])) {
        if ($text === '/cancel') {
            unset($rshq['store_search'][$uid]);
            SETJSON($rshq);
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => 'تم إلغاء البحث.']);
            return true;
        }
        if ($text === '' || mb_strlen($text, 'UTF-8') < 2) {
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => 'اكتب كلمتين على الأقل للبحث عن الخدمة.']);
            return true;
        }
        if (mb_strlen($text, 'UTF-8') > 100) $text = mb_substr($text, 0, 100, 'UTF-8');
        $rshq['store_search'][$uid]['query'] = $text;
        $rshq['store_search'][$uid]['awaiting'] = false;
        SETJSON($rshq);
        store_show_search_results($db, $rshq, $chat_id, null, $uid, 0);
        return true;
    }

    // ---- buyer field input ----
    $flow = store_flow_get($rshq, $uid);
    if (!$flow || ($flow['t'] ?? '') !== 'fields') {
        return false;
    }
    $idx = (int) ($flow['idx'] ?? 0);
    $fields = $flow['fields'] ?? [];
    $field = $fields[$idx] ?? null;
    if (!$field) {
        store_flow_set($rshq, $uid, null);
        return false;
    }
    $value = trim($text);
    if ($value === '-') {
        $value = '';
    }
    if ($field['required'] && $value === '') {
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⚠️ هذا الحقل إجباري. أرسل قيمة لـ: ' . $field['label']]);
        return true;
    }
    if ($value !== '') {
        if ($field['type'] === 'number' && !ctype_digit($value)) {
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => '🔢 أرسل عددًا صحيحًا بدون كسور لـ: ' . $field['label']]);
            return true;
        }
        if ($field['type'] === 'number') {
            $numericValue = (int) $value;
            if (isset($field['min']) && $numericValue < (int) $field['min']) {
                bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⚠️ الحد الأدنى لهذا الحقل هو ' . (int) $field['min'] . '.']);
                return true;
            }
            if (isset($field['max']) && $numericValue > (int) $field['max']) {
                bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⚠️ الحد الأقصى لهذا الحقل هو ' . (int) $field['max'] . '.']);
                return true;
            }
            if (isset($field['step']) && (int) $field['step'] > 1 && ($numericValue % (int) $field['step']) !== 0) {
                bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⚠️ يجب أن تكون الكمية من مضاعفات ' . (int) $field['step'] . '.']);
                return true;
            }
        }
        if ($field['key'] === 'smm_link' && !preg_match('/^(?:https?:\\/\\/|@)[^\\s]{2,1995}$/i', $value)) {
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => '🔗 أرسل رابطًا صحيحًا يبدأ بـ https:// أو اسم مستخدم يبدأ بـ @.']);
            return true;
        }
        if (isset($field['min_length']) && mb_strlen($value, 'UTF-8') < (int) $field['min_length']) {
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⚠️ القيمة قصيرة جدًا.']);
            return true;
        }
        if (isset($field['max_length']) && mb_strlen($value, 'UTF-8') > (int) $field['max_length']) {
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⚠️ القيمة طويلة جدًا.']);
            return true;
        }
        if ($field['type'] === 'email' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => '📧 أرسل بريدًا إلكترونيًا صالحًا لـ: ' . $field['label']]);
            return true;
        }
        if ($field['type'] === 'phone' && !preg_match('/^\+?[0-9\s\-]{6,20}$/', $value)) {
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => '📱 أرسل رقم هاتف صالحًا لـ: ' . $field['label']]);
            return true;
        }
        if (mb_strlen($value) > 5000) {
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⚠️ النص طويل جدًا، اختصره.']);
            return true;
        }
    }
    $flow['values'][$field['key']] = $value;
    $idx++;
    $flow['idx'] = $idx;
    if ($idx < count($fields)) {
        $next = $fields[$idx];
        $flow['idx'] = $idx;
        store_flow_set($rshq, $uid, $flow);
        $hint = [
            'text' => '✍️ أرسل قيمة: ',
            'number' => '🔢 أرسل رقمًا للحقل: ',
            'phone' => '📱 أرسل رقم الهاتف للحقل: ',
            'email' => '📧 أرسل البريد للحقل: ',
        ];
        bot('sendMessage', [
            'chat_id' => $chat_id,
            'text' => ($hint[$next['type']] ?? $hint['text']) . '<b>' . store_esc($next['label']) . '</b>'
                . ($next['required'] ? ' (إجباري)' : ' (اختياري، أرسل - للتخطي)'),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [[['text' => '❌ إلغاء', 'callback_data' => 'st|cancel', 'style' => 'danger']]]]),
        ]);
        return true;
    }
    $flow['t'] = 'ready';
    store_flow_set($rshq, $uid, $flow);
    store_send_confirm($db, $rshq, $chat_id, $uid);
    return true;
}

/* ------------------------------------------------------------------ */
/*  Admin panel                                                        */
/* ------------------------------------------------------------------ */

function store_admin_router(mysqli $db, array &$rshq, $chat_id, $message_id, $uid, array $p): void
{
    if (!store_is_admin($db, $uid)) {
        bot('answerCallbackQuery', ['callback_query_id' => $GLOBALS['store_cq_id'] ?? '', 'text' => '⛔ للإدارة فقط', 'show_alert' => true]);
        return;
    }
    $sub = $p[2] ?? 'home';


    if ($sub === 'canboso') {
        $count = (int) (store_one($db, "SELECT COUNT(*) c FROM store_services WHERE provider='canboso'")['c'] ?? 0);
        $open = (int) (store_one($db, "SELECT COUNT(*) c FROM store_orders o INNER JOIN store_services s ON s.id=o.service_id WHERE s.provider='canboso' AND o.status IN ('pending','processing','review')")['c'] ?? 0);
        $configured = canboso_is_configured();
        $body = "💎 <b>إدارة متجر Canboso</b>\n━━━━━━━━━━━━━━\n"
            . "مفتاح Buyer API: " . ($configured ? "✅ مضبوط" : "❌ غير مضبوط") . "\n"
            . "المنتجات المسجلة: {$count}\nالطلبات المفتوحة: {$open}\n"
            . "الشراء المباشر: ⏸️ معطل في بيئة الاختبار\n\n"
            . "المزامنة واختبار الرصيد عمليات قراءة فقط؛ لا تنشئ مشتريات.";
        bot('EditMessageText', ['chat_id'=>$chat_id, 'message_id'=>$message_id, 'text'=>$body, 'parse_mode'=>'HTML',
            'reply_markup'=>json_encode(['inline_keyboard'=>[
                [['text'=>'🔌 اختبار المفتاح وقراءة الرصيد','callback_data'=>'st|a|cbtest']],
                [['text'=>'📥 مزامنة منتجات Canboso','callback_data'=>'st|a|cbsync']],
                [['text'=>'🔄 مزامنة حالة الطلبات','callback_data'=>'st|a|cborders']],
                [['text'=>'🗂 أقسام منتجات Canboso','callback_data'=>'st|a|cats|subscriptions']],
                [['text'=>'🔙 إدارة المتجر','callback_data'=>'st|a','style'=>'danger']],
            ]])]);
        return;
    }
    if ($sub === 'cbtest') {
        if (!canboso_is_configured()) $body = "❌ أضف CANBOSO_API_KEY في Railway Variables. لا ترسل المفتاح في المحادثة.";
        else {
            $balance = canboso_balance();
            if (!empty($balance['ok'])) {
                $payload = $balance['data']['data'] ?? $balance['data'];
                $body = "✅ <b>اتصال Canboso ناجح</b>\n"
                    . "الرصيد: <b>" . store_esc((string)($payload['balanceText'] ?? $payload['balance'] ?? 'غير متاح')) . "</b> "
                    . store_esc((string)($payload['walletCurrency'] ?? 'USD')) . "\n"
                    . "الشراء المباشر ما زال معطلاً.";
            } else $body = "❌ <b>فشل الاتصال</b>\n" . store_esc(canboso_response_error_message($balance));
        }
        bot('EditMessageText',['chat_id'=>$chat_id,'message_id'=>$message_id,'text'=>$body,'parse_mode'=>'HTML',
            'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>'🔙 إدارة Canboso','callback_data'=>'st|a|canboso']]]])]);
        return;
    }
    if ($sub === 'cbsync') {
        [$ok, $message] = canboso_sync_catalog($db);
        bot('EditMessageText',['chat_id'=>$chat_id,'message_id'=>$message_id,
            'text'=>($ok ? '✅ ' : '⚠️ ') . store_esc($message) . "\n\nلم يتم إنشاء أي طلب شراء.",
            'parse_mode'=>'HTML','reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>'🔙 إدارة Canboso','callback_data'=>'st|a|canboso']]]])]);
        return;
    }
    if ($sub === 'cborders') {
        [$ok, $message] = canboso_sync_orders($db, $rshq);
        bot('EditMessageText',['chat_id'=>$chat_id,'message_id'=>$message_id,
            'text'=>($ok ? '✅ ' : '⚠️ ') . store_esc($message),
            'parse_mode'=>'HTML','reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>'🔙 إدارة Canboso','callback_data'=>'st|a|canboso']]]])]);
        return;
    }
    if ($sub === 'home') {
        $cats = store_one($db, "SELECT COUNT(*) c FROM store_categories WHERE category_scope='market'")['c'] ?? 0;
        $svcs = store_one($db, "SELECT COUNT(*) c FROM store_services WHERE provider='s7sh'")['c'] ?? 0;
        $activeSvcs = store_one($db, "SELECT COUNT(*) c FROM store_services WHERE provider='s7sh' AND active=1")['c'] ?? 0;
        $sellableSvcs = store_one($db, "SELECT COUNT(*) c FROM store_services WHERE provider='s7sh' AND active=1 AND " . store_verified_provider_sql())['c'] ?? 0;
        $offs = store_one($db, "SELECT COUNT(*) c FROM store_offers o INNER JOIN store_services s ON s.id=o.service_id WHERE s.provider='s7sh'")['c'] ?? 0;
        $ordr = store_one($db, "SELECT COUNT(*) c FROM store_orders WHERE status IN ('pending','review','processing')")['c'] ?? 0;
        $key = (string) store_setting($db, 'api_key', '');
        if ($key === '' && defined('S7SH_API_KEY')) {
            $key = (string) S7SH_API_KEY;
        }
        $live = store_live_orders_enabled($db);
        $profile = store_profile($db);
        $text = "🛒 <b>إدارة متجر S7SH</b>\n"
            . "━━━━━━━━━━━━━━\n"
            . store_connection_line($profile, true) . "\n"
            . "━━━━━━━━━━━━━━\n\n"
            . "الأقسام: {$cats} · الخدمات المستوردة: {$svcs} · النشطة: {$activeSvcs}\n"
            . "القابلة للبيع حاليًا: {$sellableSvcs} · الباقات/العروض: {$offs}\n"
            . 'طلبات مفتوحة: ' . $ordr . "\n"
            . 'اتصال S7SH: ' . ($key !== '' ? '✅ مضبوط' : '❌ غير مضبوط') . "\n"
            . 'الشراء المباشر: ' . ($live ? '✅ مفعل' : '⏸️ معطل (طلبات يدوية)');
        bot('EditMessageText', [
            'chat_id' => $chat_id, 'message_id' => $message_id, 'text' => $text, 'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => '🗂 الأقسام', 'callback_data' => 'st|a|cats'], ['text' => '📦 الخدمات', 'callback_data' => 'st|a|svcs']],
                [['text' => '🧾 الطلبات', 'callback_data' => 'st|a|orders|0'], ['text' => '⚙️ إعدادات S7SH', 'callback_data' => 'st|a|set']],
                [['text' => '🛠 إصلاح ومزامنة الكتالوج', 'callback_data' => 'st|a|sync', 'style' => 'success']],
                [['text' => '🔄 تحديث الاتصال', 'callback_data' => 'st|a|test', 'style' => 'primary']],
                [['text' => '💎 إدارة متجر Canboso', 'callback_data' => 'st|a|canboso']],
                [['text' => '🔙 رجوع', 'callback_data' => 'setting', 'style' => 'danger']],
            ]]),
        ]);
        return;
    }

    if ($sub === 'test') {
        $profile = store_profile($db, true);
        if ($profile['ok']) {
            $d = $profile['data'];
            $text = "✅ <b>الاتصال بـ S7SH ناجح</b>\n\n"
                . 'الحساب: ' . store_esc((string) ($d['name'] ?? '')) . "\n"
                . 'الرصيد: <b>$' . store_esc((string) ($d['balance'] ?? '0.00')) . "</b>\n"
                . 'طريقة الربط: ' . store_esc(strtoupper((string) ($d['transport_mode'] ?? ''))) . "\n"
                . 'نطاق الكتالوج: ' . store_esc((string) ($d['catalog_scope'] ?? '')) . "\n"
                . 'الحالة: ' . store_esc((string) ($d['state'] ?? '')) . "\n"
                . (!empty($d['low_balance']) ? "⚠️ الرصيد منخفض.\n" : '');
        } else {
            $text = "❌ <b>فشل الاتصال بـ S7SH</b>\n\n"
                . 'السبب: ' . store_esc($profile['error']) . "\n"
                . 'الرمز: <code>' . store_esc((string) $profile['code']) . "</code>\n"
                . 'HTTP: ' . (int) $profile['status'];
        }
        $text .= "\n━━━━━━━━━━━━━━\n";
        if (canboso_is_configured()) {
            $cb = canboso_balance();
            if (!empty($cb['ok'])) {
                $bd = $cb['data']['data'] ?? $cb['data'];
                $text .= "✅ <b>الاتصال بـ Canboso ناجح</b>\n"
                    . 'رصيد حساب المورد: <b>' . store_esc((string) ($bd['balanceText'] ?? $bd['balance'] ?? 'غير متاح')) . ' '
                    . store_esc((string) ($bd['walletCurrency'] ?? 'USD')) . "</b>\n"
                    . 'الشراء المباشر: ' . (canboso_live_enabled() ? '✅ مفعل' : '⏸️ معطل');
            } else {
                $text .= "❌ <b>فشل الاتصال بـ Canboso</b>\n"
                    . store_esc(canboso_response_error_message($cb, 'تعذر قراءة رصيد المورد.'));
            }
        } else {
            $text .= "⏸️ <b>Canboso غير مضبوط</b>\nأضف CANBOSO_API_KEY إلى Railway.";
        }
        bot('EditMessageText', [
            'chat_id' => $chat_id, 'message_id' => $message_id, 'text' => $text, 'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [[['text' => '🔙 إدارة المتجر', 'callback_data' => 'st|a', 'style' => 'danger']]]]),
        ]);
        return;
    }

    if ($sub === 'sync') {
        $callbackId = (string) ($GLOBALS['store_cq_id'] ?? '');
        if ($callbackId !== '') {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'بدأت مزامنة المتجر.']);
        }
        $progress = bot('EditMessageText', [
            'chat_id' => $chat_id,
            'message_id' => $message_id,
            'text' => "⏳ <b>جارٍ تنفيذ مزامنة المتجر...</b>\n\nقد تستغرق العملية بعض الوقت. لا تضغط زر المزامنة مرة أخرى.",
            'parse_mode' => 'HTML',
        ]);
        if (!is_object($progress) || empty($progress->ok)) {
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⏳ جارٍ تنفيذ مزامنة المتجر... يرجى الانتظار.']);
        }

        $s7shDiagnostics = [];
        [$s7shOk, $s7shMsg] = store_import_catalog($db, null, null, $s7shDiagnostics);
        if (canboso_is_configured()) {
            [$canbosoOk, $canbosoMsg] = canboso_sync_catalog($db);
            [$canbosoOrdersOk, $canbosoOrdersMsg] = canboso_sync_orders($db, $rshq);
        } else {
            $canbosoOk = false;
            $canbosoOrdersOk = false;
            $canbosoMsg = 'Canboso غير مضبوط: أضف CANBOSO_API_KEY إلى Railway.';
            $canbosoOrdersMsg = 'مزامنة طلبات المورد غير متاحة حتى ضبط المفتاح.';
        }
        [$smmOk, $smmMsg] = store_smm_sync_catalog($db, $rshq);
        // Build a readable, provider-separated synchronization report.
        $allOk = $s7shOk && $canbosoOk && $canbosoOrdersOk && $smmOk;

        $canbosoParts = preg_split('/\\R/u', trim((string) $canbosoMsg)) ?: [];
        $canbosoHeadline = (string) (array_shift($canbosoParts) ?? $canbosoMsg);
        $categoryLine = '';
        foreach ($canbosoParts as $part) {
            if (preg_match('/^الأقسام:\\s*(.*)$/u', trim($part), $matches)) {
                $categoryLine = trim((string) $matches[1]);
                break;
            }
        }
        $categoryItems = $categoryLine !== '' ? preg_split('/\\s*·\\s*/u', $categoryLine) : [];
        $categoryRows = [];
        foreach (array_chunk(array_values(array_filter($categoryItems)), 3) as $group) {
            $categoryRows[] = '   ' . implode('   │   ', array_map('store_esc', $group));
        }
        $categoryRowsTotal = count($categoryRows);
        $categoryRows = array_slice($categoryRows, 0, 8);
        if ($categoryRowsTotal > count($categoryRows)) {
            $categoryRows[] = '   ... وبقية الأقسام (' . ($categoryRowsTotal - count($categoryRows)) . ' مجموعات أخرى).';
        }
        $s7shSummary = preg_replace('/ أمثلة لبنية الخدمات غير المسعّرة: .*/us', ' تفاصيل عينات الأسعار ستصل في رسالة منفصلة.', (string) $s7shMsg);

        $report = "📊 <b>تقرير مزامنة المتجر</b>\n";
        $report .= "━━━━━━━━━━━━━━━━━━\n";
        $report .= "🔌 <b>أولاً: S7SH</b>\n";
        $report .= ($s7shOk ? "🟢 " : "🔴 ") . store_esc((string) $s7shSummary) . "\n\n";

        $report .= "💎 <b>ثانيًا: Canboso – المنتجات الرقمية</b>\n";
        $report .= ($canbosoOk ? "🟢 " : "🔴 ") . store_esc($canbosoHeadline) . "\n";
        if ($categoryRows) {
            $report .= "📂 <b>توزيع المنتجات حسب الأقسام:</b>\n" . implode("\n", $categoryRows) . "\n";
        }
        $report .= "\n📦 <b>حالة طلبات Canboso</b>\n";
        $report .= ($canbosoOrdersOk ? "🟢 " : "🔴 ") . store_esc((string) $canbosoOrdersMsg) . "\n\n";

        $report .= "📈 <b>ثالثًا: خدمات الرشق SMM</b>\n";
        $report .= ($smmOk ? "🟢 " : "🔴 ") . store_esc((string) $smmMsg) . "\n";
        $report .= "━━━━━━━━━━━━━━━━━━\n";
        $report .= $allOk ? "✅ <b>اكتملت جميع عمليات المزامنة بنجاح.</b>" : "⚠️ <b>اكتملت المزامنة جزئيًا؛ راجع القسم الذي يحمل علامة 🔴.</b>";
        if (mb_strlen($report, 'UTF-8') > 3500) {
            $report = "📊 <b>تقرير مزامنة المتجر</b>\n━━━━━━━━━━━━━━━━━━\n"
                . "🔌 <b>S7SH</b>\n" . ($s7shOk ? "🟢 " : "🔴 ") . store_esc(mb_substr((string) $s7shSummary, 0, 650, 'UTF-8')) . "\n\n"
                . "💎 <b>Canboso</b>\n" . ($canbosoOk ? "🟢 " : "🔴 ") . store_esc(mb_substr($canbosoHeadline, 0, 500, 'UTF-8')) . "\n"
                . "📦 <b>طلبات Canboso</b>\n" . ($canbosoOrdersOk ? "🟢 " : "🔴 ") . store_esc(mb_substr((string) $canbosoOrdersMsg, 0, 500, 'UTF-8')) . "\n\n"
                . "📈 <b>SMM</b>\n" . ($smmOk ? "🟢 " : "🔴 ") . store_esc(mb_substr((string) $smmMsg, 0, 500, 'UTF-8')) . "\n"
                . "━━━━━━━━━━━━━━━━━━\n" . ($allOk ? "✅ <b>اكتملت المزامنة.</b>" : "⚠️ <b>اكتملت المزامنة جزئيًا.</b>");
        }

        $finalResult = bot('EditMessageText', [
            'chat_id' => $chat_id,
            'message_id' => $message_id,
            'text' => $report,
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [[['text' => '🔙 إدارة المتجر', 'callback_data' => 'st|a']]]]),
        ]);
        if (!is_object($finalResult) || empty($finalResult->ok)) {
            bot('sendMessage', [
                'chat_id' => $chat_id,
                'text' => $report,
                'parse_mode' => 'HTML',
                'reply_markup' => json_encode(['inline_keyboard' => [[['text' => '🔙 إدارة المتجر', 'callback_data' => 'st|a']]]]),
            ]);
        }
        foreach ($s7shDiagnostics as $index => $sample) {
            $sampleText = "🔎 S7SH — عينة بنية خدمة غير مسعّرة (" . ($index + 1) . '/' . count($s7shDiagnostics) . ")\n"
                . json_encode($sample, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (mb_strlen($sampleText, 'UTF-8') > 3500) {
                $sampleText = mb_substr($sampleText, 0, 3450, 'UTF-8') . "\n[تم اختصار العينة لتناسب حدود Telegram]";
            }
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => $sampleText]);
        }
        return;
    }

    if ($sub === 'cats') {
        $scope = (string)($p[3] ?? 'market');
        if (!in_array($scope, ['market','smm','subscriptions'], true)) $scope = 'market';
        $cats = store_categories($db, false, $scope);
        $rows = [
            [
                ['text' => ($scope === 'market' ? '✅ ' : '') . '🛍 الماركت', 'callback_data' => 'st|a|cats|market'],
                ['text' => ($scope === 'smm' ? '✅ ' : '') . '📈 الرشق', 'callback_data' => 'st|a|cats|smm'],
                ['text' => ($scope === 'subscriptions' ? '✅ ' : '') . '💎 الاشتراكات', 'callback_data' => 'st|a|cats|subscriptions'],
            ],
        ];
        foreach ($cats as $c) {
            $rows[] = [
                ['text' => ($c['emoji'] ?? '') . ' ' . $c['name'] . ((int)$c['active'] ? '' : ' (معطل)'), 'callback_data' => 'st|a|cat|' . $c['id'] . '||' . $scope],
                ['text' => (int)$c['active'] ? '👁' : '🚫', 'callback_data' => 'st|a|cat|' . $c['id'] . '|t|' . $scope],
                ['text' => '🗑', 'callback_data' => 'st|a|cat|' . $c['id'] . '|d|' . $scope],
            ];
            if ($scope === 'market') $rows[] = [['text' => '💲 تسعير القسم', 'callback_data' => 'st|a|pr|' . (int)$c['id'] . '|s7sh|market']];
            elseif ($scope === 'subscriptions') $rows[] = [['text' => '💲 تسعير القسم', 'callback_data' => 'st|a|pr|' . (int)$c['id'] . '|canboso|subscriptions']];
        }
        $rows[] = [['text' => '➕ إضافة قسم', 'callback_data' => 'st|a|catadd|' . $scope, 'style' => 'success']];
        $back = $scope === 'smm' ? 'smm_panel' : ($scope === 'subscriptions' ? 'st|a|canboso' : 'st|a');
        $rows[] = [['text' => '🔙 رجوع', 'callback_data' => $back, 'style' => 'danger']];
        $heading = $scope === 'market' ? '🛍 أقسام الماركت S7SH' : ($scope === 'smm' ? '📈 أقسام الرشق SMM' : '💎 أقسام الاشتراكات الرقمية');
        bot('EditMessageText', ['chat_id'=>$chat_id,'message_id'=>$message_id,'text'=>$heading,'parse_mode'=>'HTML',
            'reply_markup'=>json_encode(['inline_keyboard'=>$rows])]);
        return;
    }

    if ($sub === 'pr' && isset($p[3])) {
        $categoryId = (int) $p[3];
        $provider = strtolower((string) ($p[4] ?? ''));
        $category = store_one($db, "SELECT name FROM store_categories WHERE id=? LIMIT 1", 'i', [$categoryId]);
        if (!$category) {
            store_admin_router($db, $rshq, $chat_id, $message_id, $uid, ['st', 'a', 'cats']);
            return;
        }
        if (!in_array($provider, ['s7sh', 'canboso', 'smm'], true)) {
            $categoryScope = (string) ($p[5] ?? '');
            $providers = $categoryScope === 'subscriptions' ? ['canboso'] : ($categoryScope === 'smm' ? ['smm'] : ['s7sh']);
            $rows = [];
            foreach ($providers as $providerOption) {
                $rows[] = [['text' => strtoupper($providerOption), 'callback_data' => 'st|a|pr|' . $categoryId . '|' . $providerOption]];
            }
            $rows[] = [['text' => '🔙 الأقسام', 'callback_data' => 'st|a|cats' . ($categoryScope !== '' ? '|' . $categoryScope : ''), 'style' => 'danger']];
            bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id,
                'text' => '💲 <b>تسعير القسم: ' . store_esc((string) $category['name']) . '</b>' . "\n" . 'اختر المزود لتحديد هامش الربح.',
                'parse_mode' => 'HTML', 'reply_markup' => json_encode(['inline_keyboard' => $rows])]);
            return;
        }
        $rule = store_pricing_get_rule($db, $provider, $categoryId);
        $ruleText = $rule['mode'] === 'fixed'
            ? 'ربح ثابت لكل منتج: ' . store_usd_money((int) $rule['value'])
            : 'نسبة الربح: ' . number_format(((int) $rule['value']) / 100, 2) . '%';
        $rows = [
            [['text' => '📈 هامش نسبة مئوية', 'callback_data' => 'st|a|prset|' . $categoryId . '|' . $provider . '|percent']],
            [['text' => ((($GLOBALS['ACTIVE_USER_CURRENCY'] ?? 'USD') === 'DZD') ? '💵 ربح ثابت بالدينار' : '💵 ربح ثابت بالدولار'), 'callback_data' => 'st|a|prset|' . $categoryId . '|' . $provider . '|fixed']],
            [['text' => '🔙 اختيار المزود', 'callback_data' => 'st|a|pr|' . $categoryId]],
        ];
        bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => '💲 <b>تسعير ' . store_esc((string) $category['name']) . ' — ' . strtoupper($provider) . '</b>' . "\n"
                . 'التكلفة الأصلية محفوظة من المزود.' . "\n" . store_esc($ruleText)
                . "\n\n" . ((($GLOBALS['ACTIVE_USER_CURRENCY'] ?? 'USD') === 'DZD') ? 'أرسل نسبة مثل 3 أو ربحًا ثابتًا مثل 25 دج لكل منتج.' : 'أرسل نسبة مثل 3 أو ربحًا ثابتًا مثل 0.10 دولار لكل منتج.'),
            'parse_mode' => 'HTML', 'reply_markup' => json_encode(['inline_keyboard' => $rows])]);
        return;
    }

    if ($sub === 'prset' && isset($p[3], $p[4], $p[5])) {
        $categoryId = (int) $p[3];
        $provider = strtolower((string) $p[4]);
        $mode = (string) $p[5];
        if (!in_array($provider, ['s7sh', 'canboso', 'smm'], true) || !in_array($mode, ['percent', 'fixed'], true)) {
            bot('answerCallbackQuery', ['callback_query_id' => $GLOBALS['store_cq_id'] ?? '', 'text' => 'إعداد تسعير غير صالح.', 'show_alert' => true]);
            return;
        }
        $rshq['store_admin'][$uid] = ['a' => 'pricing_rule_value', 'category' => $categoryId, 'provider' => $provider, 'pricing_mode' => $mode];
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => $mode === 'percent'
            ? 'أرسل نسبة الربح المئوية للقسم، مثال: 3 أو 3.5.'
            : ((($GLOBALS['ACTIVE_USER_CURRENCY'] ?? 'USD') === 'DZD') ? 'أرسل الربح الثابت بالدينار لكل منتج، مثال: 25.' : 'أرسل الربح الثابت بالدولار لكل منتج، مثال: 0.10.')]);
        return;
    }

    if ($sub === 'cat' && isset($p[3])) {
        $catId = (int)$p[3];
        $op = (string)($p[4] ?? '');
        $scope = (string)($p[5] ?? 'market');
        if (!in_array($scope, ['market','smm','subscriptions'], true)) $scope = 'market';
        $exists = store_one($db, "SELECT id FROM store_categories WHERE id=? AND category_scope=? LIMIT 1", 'is', [$catId,$scope]);
        if (!$exists) {
            bot('answerCallbackQuery',['callback_query_id'=>$GLOBALS['store_cq_id'] ?? '','text'=>'القسم غير موجود ضمن هذا المتجر.','show_alert'=>true]);
        } elseif ($op === 't') {
            store_q($db, "UPDATE store_categories SET active=1-active WHERE id=? AND category_scope=?", 'is', [$catId,$scope]);
        } elseif ($op === 'd') {
            $n = store_one($db, "SELECT COUNT(*) c FROM store_services WHERE category_id=?", 'i', [$catId]);
            if ((int)($n['c'] ?? 0) > 0) {
                bot('answerCallbackQuery',['callback_query_id'=>$GLOBALS['store_cq_id'] ?? '','text'=>'لا يمكن حذف قسم يحتوي خدمات.','show_alert'=>true]);
            } else {
                store_q($db, "DELETE FROM store_categories WHERE id=? AND category_scope=?", 'is', [$catId,$scope]);
            }
        }
        store_admin_router($db,$rshq,$chat_id,$message_id,$uid,['st','a','cats',$scope]);
        return;
    }

    if ($sub === 'catadd') {
        $scope = (string)($p[3] ?? 'market');
        if (!in_array($scope, ['market','smm','subscriptions'], true)) $scope = 'market';
        $rshq['store_admin'][$uid] = ['a'=>'cat_add','scope'=>$scope];
        SETJSON($rshq);
        bot('sendMessage',['chat_id'=>$chat_id,'text'=>'أرسل اسم القسم الجديد (' . ($scope === 'market' ? 'للماركت' : ($scope === 'smm' ? 'للرشق' : 'للاشتراكات')) . ') ويمكن أن يبدأ بإيموجي.']);
        return;
    }

    if ($sub === 'svcs') {
        $rows = [];
        foreach (store_categories($db, false, 'market') as $c) {
            $n = store_one($db, "SELECT COUNT(*) c FROM store_services WHERE category_id=?", 'i', [(int) $c['id']]);
            $rows[] = [['text' => ($c['emoji'] ?? '') . ' ' . $c['name'] . ' (' . (int) ($n['c'] ?? 0) . ')', 'callback_data' => 'st|a|svc|' . $c['id'] . '|0']];
        }
        $rows[] = [['text' => '🔙 إدارة المتجر', 'callback_data' => 'st|a', 'style' => 'danger']];
        bot('EditMessageText', [
            'chat_id' => $chat_id, 'message_id' => $message_id, 'text' => '📦 اختر القسم لعرض خدماته:',
            'reply_markup' => json_encode(['inline_keyboard' => $rows]),
        ]);
        return;
    }

    if ($sub === 'svc' && isset($p[3])) {
        $catId = (int) $p[3];
        $page = (int) ($p[4] ?? 0);
        $per = 8;
        $total = store_one($db, "SELECT COUNT(*) c FROM store_services WHERE category_id=?", 'i', [$catId]);
        $total = (int) ($total['c'] ?? 0);
        $pages = max(1, (int) ceil($total / $per));
        $page = max(0, min($page, $pages - 1));
        $svcs = store_q($db, "SELECT * FROM store_services WHERE category_id=? ORDER BY sort,id LIMIT ? OFFSET ?", 'iii', [$catId, $per, $page * $per]) ?: [];
        $rows = [];
        foreach ($svcs as $s) {
            $rows[] = [
                ['text' => ((int) $s['active'] ? '✅' : '⛔') . ' ' . $s['name'] . ' — ' . store_usd_money((int) ($s['price_usd_cents'] ?? 0)), 'callback_data' => 'st|a|sv|' . $s['id']],
                ['text' => '👁', 'callback_data' => 'st|a|sv|' . $s['id'] . '|t'],
                ['text' => '🗑', 'callback_data' => 'st|a|sv|' . $s['id'] . '|d'],
            ];
        }
        $nav = [];
        if ($page > 0) {
            $nav[] = ['text' => '⬅️', 'callback_data' => 'st|a|svc|' . $catId . '|' . ($page - 1)];
        }
        if ($page + 1 < $pages) {
            $nav[] = ['text' => '➡️', 'callback_data' => 'st|a|svc|' . $catId . '|' . ($page + 1)];
        }
        if ($nav) {
            $rows[] = $nav;
        }
        $rows[] = [['text' => '➕ إضافة خدمة', 'callback_data' => 'st|a|svadd|' . $catId, 'style' => 'success']];
        $rows[] = [['text' => '🔙 رجوع', 'callback_data' => 'st|a|svcs', 'style' => 'danger']];
        bot('EditMessageText', [
            'chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => '📦 <b>خدمات القسم</b> — ' . ($total ? "صفحة " . ($page + 1) . "/{$pages}" : 'لا توجد خدمات'),
            'parse_mode' => 'HTML', 'reply_markup' => json_encode(['inline_keyboard' => $rows]),
        ]);
        return;
    }

    if ($sub === 'sv' && isset($p[3]) && isset($p[4]) && in_array($p[4], ['price', 'reqs', 'desc', 'pid'], true)) {
        $svcId = (int) $p[3];
        $what = $p[4];
        $serviceForPrompt = store_service($db, $svcId);
        if ($what === 'price') {
            $offerCount = store_one($db, "SELECT COUNT(*) AS c FROM store_offers WHERE service_id=?", 'i', [$svcId]);
            if ((int) ($offerCount['c'] ?? 0) > 1) {
                bot('sendMessage', ['chat_id' => $chat_id, 'text' => 'هذه الخدمة تحتوي عدة عروض. افتح «العروض» واضبط سعر كل عرض بشكل مستقل حتى لا يُفرض سعر واحد على باقات مختلفة.']);
                return;
            }
        }
        $isSmmPrice = $what === 'price' && (string) ($serviceForPrompt['provider'] ?? '') === 'smm';
        $prompts = [
            'price' => $isSmmPrice ? ((($GLOBALS['ACTIVE_USER_CURRENCY'] ?? 'USD') === 'DZD') ? 'أرسل سعر البيع بالدينار لكل 1000 وحدة (مثال: 190 دج).' : 'أرسل سعر البيع بالدولار لكل 1000 وحدة (مثال: 0.75).') : ((($GLOBALS['ACTIVE_USER_CURRENCY'] ?? 'USD') === 'DZD') ? 'أرسل سعر الخدمة بالدينار (مثال: 625 دج).' : 'أرسل سعر الخدمة بالدولار (مثال: 2.50).'),
            'reqs' => "أرسل متطلبات الخدمة، كل سطر: اسم الحقل|نوع|إجباري\nالنوع: text أو number أو phone أو email، والإجباري 1 أو 0.\nمثال:\nمعرّف اللاعب|text|1\nالبريد|email|0\nأرسل - لحذف المتطلبات.",
            'desc' => 'أرسل وصف الخدمة الجديد (أو - لحذفه).',
            'pid' => 'أرسل معرّف خدمة S7SH (service id) لهذه الخدمة.',
        ];
        $rshq['store_admin'][$uid] = ['a' => 'svc_' . $what, 'id' => $svcId];
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => $prompts[$what]]);
        return;
    }

    if ($sub === 'sv' && isset($p[3])) {
        $svcId = (int) $p[3];
        $op = $p[4] ?? '';
        if ($op === 't') {
            store_q($db, "UPDATE store_services SET active=1-active, admin_disabled=1-admin_disabled WHERE id=?", 'i', [$svcId]);
            store_commit($db);
            store_admin_router($db, $rshq, $chat_id, $message_id, $uid, ['st', 'a', 'sv', (string) $svcId]);
            return;
        }
        if ($op === 'd') {
            store_q($db, "DELETE FROM store_offers WHERE service_id=?", 'i', [$svcId]);
            store_q($db, "DELETE FROM store_services WHERE id=?", 'i', [$svcId]);
            store_commit($db);
            store_admin_router($db, $rshq, $chat_id, $message_id, $uid, ['st', 'a', 'svcs']);
            return;
        }
        $svc = store_service($db, $svcId);
        if (!$svc) {
            store_admin_router($db, $rshq, $chat_id, $message_id, $uid, ['st', 'a', 'svcs']);
            return;
        }
        $reqs = json_decode((string) $svc['requirements'], true);
        $reqText = is_array($reqs) ? implode(', ', array_map(fn($f) => $f['label'], $reqs)) : 'لا يوجد';
        $isSmmService = (string) ($svc['provider'] ?? '') === 'smm';
        $adminSmmOffer = $isSmmService ? store_one($db, "SELECT * FROM store_offers WHERE service_id=? AND provider='smm' ORDER BY id LIMIT 1", 'i', [$svcId]) : null;
        $sourcePriceText = $isSmmService
            ? store_smm_money_per_thousand((int) ($svc['cost_usd_micros'] ?? 0)) . ' / 1000'
            : store_usd_money((int) ($svc['cost_usd_cents'] ?? 0));
        $salePriceText = $isSmmService
            ? store_usd_money(store_smm_sale_price_cents($db, $svc, $adminSmmOffer ?? [], 1000)) . ' / 1000'
            : store_usd_money((int) ($svc['price_usd_cents'] ?? 0));
        $customPriceSet = !empty($svc['price_override_cents']) || !empty($adminSmmOffer['price_override_cents']);
        $text = "📦 <b>" . store_esc($svc['name']) . "</b>\n\n"
            . 'المعرّف الداخلي: ' . (int) $svc['id'] . "\n"
            . 'المزود: ' . strtoupper((string) ($svc['provider'] ?? '')) . "\n"
            . 'معرّف المزود: ' . store_esc((string) $svc['provider_service_id']) . "\n"
            . 'السعر الأصلي من المزود: ' . $sourcePriceText . "\n"
            . 'سعر البيع الحالي: ' . $salePriceText . "\n"
            . 'سعر مخصص: ' . ($customPriceSet ? 'نعم' : 'لا — حسب قاعدة القسم') . "\n"
            . 'الحد الأدنى/الأقصى: ' . (int) $svc['min_qty'] . '/' . (int) $svc['max_qty'] . "\n"
            . 'المتطلبات: ' . store_esc($reqText) . "\n"
            . 'الحالة: ' . ((int) $svc['active'] ? 'منشورة ✅' : 'معطلة ⛔');
        bot('EditMessageText', [
            'chat_id' => $chat_id, 'message_id' => $message_id, 'text' => $text, 'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => '💠 العروض', 'callback_data' => 'st|a|off|' . $svcId], ['text' => '💰 السعر', 'callback_data' => 'st|a|sv|' . $svcId . '|price']],
                [['text' => '📝 المتطلبات', 'callback_data' => 'st|a|sv|' . $svcId . '|reqs'], ['text' => '📝 الوصف', 'callback_data' => 'st|a|sv|' . $svcId . '|desc']],
                [['text' => '🆔 معرّف المزود', 'callback_data' => 'st|a|sv|' . $svcId . '|pid'], ['text' => '👁 تفعيل/تعطيل', 'callback_data' => 'st|a|sv|' . $svcId . '|t']],
                [['text' => '🔙 رجوع', 'callback_data' => 'st|a|svc|' . $svc['category_id'] . '|0', 'style' => 'danger']],
            ]]),
        ]);
        return;
    }

    if ($sub === 'svadd' && isset($p[3])) {
        $rshq['store_admin'][$uid] = ['a' => 'svc_add_name', 'cat' => (int) $p[3]];
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => 'أرسل اسم الخدمة الجديدة.']);
        return;
    }

    if ($sub === 'off' && isset($p[3])) {
        $svcId = (int) $p[3];
        $offers = store_offers($db, $svcId, false);
        $rows = [];
        $offerService = store_service($db, $svcId);
        foreach ($offers as $o) {
            $offerListPrice = (string) ($offerService['provider'] ?? '') === 'smm'
                ? store_usd_money(store_smm_sale_price_cents($db, $offerService, $o, 1000)) . ' / 1000'
                : store_usd_money((int) ($o['price_usd_cents'] ?? 0));
            $rows[] = [
                ['text' => ((int) $o['active'] ? '✅' : '⛔') . ' ' . $o['name'] . ' — ' . $offerListPrice, 'callback_data' => 'st|a|ofe|' . $o['id']],
                ['text' => '👁', 'callback_data' => 'st|a|ofe|' . $o['id'] . '|t'],
                ['text' => '🗑', 'callback_data' => 'st|a|ofe|' . $o['id'] . '|d'],
            ];
        }
        $rows[] = [['text' => '➕ إضافة عرض', 'callback_data' => 'st|a|offadd|' . $svcId, 'style' => 'success']];
        $rows[] = [['text' => '🔙 رجوع', 'callback_data' => 'st|a|sv|' . $svcId, 'style' => 'danger']];
        bot('EditMessageText', [
            'chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => '💠 <b>عروض الخدمة</b>', 'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => $rows]),
        ]);
        return;
    }

    if ($sub === 'ofe' && isset($p[3])) {
        $offerId = (int) $p[3];
        $op = $p[4] ?? '';
        if ($op === 't') {
            store_q($db, "UPDATE store_offers SET active=1-active, admin_disabled=1-admin_disabled WHERE id=?", 'i', [$offerId]);
        } elseif ($op === 'd') {
            store_q($db, "DELETE FROM store_offers WHERE id=?", 'i', [$offerId]);
        } elseif ($op === 'price' || $op === 'qty' || $op === 'name') {
            $rshq['store_admin'][$uid] = ['a' => 'offer_' . $op, 'id' => $offerId];
            SETJSON($rshq);
            $offerForPrompt = store_offer($db, $offerId);
            $serviceForOfferPrompt = $offerForPrompt ? store_service($db, (int) $offerForPrompt['service_id']) : null;
            $pricePrompt = (string) ($serviceForOfferPrompt['provider'] ?? '') === 'smm'
                ? ((($GLOBALS['ACTIVE_USER_CURRENCY'] ?? 'USD') === 'DZD') ? 'أرسل سعر البيع بالدينار لكل 1000 وحدة (مثال: 190 دج).' : 'أرسل سعر البيع بالدولار لكل 1000 وحدة (مثال: 0.75).')
                : ((($GLOBALS['ACTIVE_USER_CURRENCY'] ?? 'USD') === 'DZD') ? 'أرسل سعر العرض بالدينار (مثال: 625 دج).' : 'أرسل سعر العرض بالدولار (مثال: 2.50).');
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => $op === 'price' ? $pricePrompt : ($op === 'qty' ? 'أرسل كمية العرض (رقم).' : 'أرسل اسم العرض.')]);
            return;
        }
        $offer = store_offer($db, $offerId);
        if ($offer) {
            $offerService = store_service($db, (int) $offer['service_id']);
            $offerProvider = (string) ($offerService['provider'] ?? $offer['provider'] ?? '');
            $isSmmOffer = $offerProvider === 'smm';
            $offerOriginalCost = $isSmmOffer
                ? store_smm_money_per_thousand((int) ($offer['cost_usd_micros'] ?? 0)) . ' / 1000'
                : store_usd_money((int) ($offer['cost_usd_cents'] ?? 0));
            $offerDisplayPrice = $isSmmOffer
                ? store_usd_money(store_smm_sale_price_cents($db, $offerService, $offer, 1000)) . ' / 1000'
                : store_usd_money((int) ($offer['price_usd_cents'] ?? 0));
            $offerHasOverride = !empty($offer['price_override_cents']) || ($isSmmOffer && !empty($offerService['price_override_cents']));
            $text = "💠 <b>" . store_esc($offer['name']) . "</b>\n\nالكمية: " . (int) $offer['qty']
                . "\nتكلفة المزود الأصلية: " . $offerOriginalCost
                . "\nسعر البيع الحالي: " . $offerDisplayPrice
                . "\nسعر مخصص: " . ($offerHasOverride ? 'نعم' : 'لا — حسب قاعدة القسم')
                . "\nالحالة: " . ((int) $offer['active'] ? 'منشور ✅' : 'معطل ⛔');
            bot('EditMessageText', [
                'chat_id' => $chat_id, 'message_id' => $message_id, 'text' => $text, 'parse_mode' => 'HTML',
                'reply_markup' => json_encode(['inline_keyboard' => [
                    [['text' => '✏️ الاسم', 'callback_data' => 'st|a|ofe|' . $offerId . '|name'], ['text' => '💰 السعر', 'callback_data' => 'st|a|ofe|' . $offerId . '|price']],
                    [['text' => '🔢 الكمية', 'callback_data' => 'st|a|ofe|' . $offerId . '|qty'], ['text' => '👁 تفعيل/تعطيل', 'callback_data' => 'st|a|ofe|' . $offerId . '|t']],
                    [['text' => '🔙 رجوع', 'callback_data' => 'st|a|off|' . (int) $offer['service_id'], 'style' => 'danger']],
                ]]),
            ]);
            return;
        }
        store_admin_router($db, $rshq, $chat_id, $message_id, $uid, ['st', 'a', 'svcs']);
        return;
    }

    if ($sub === 'offadd' && isset($p[3])) {
        $rshq['store_admin'][$uid] = ['a' => 'offer_add_name', 'svc' => (int) $p[3]];
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => 'أرسل اسم العرض الجديد (مثال: شهر واحد).']);
        return;
    }

    if ($sub === 'set' && isset($p[3])) {
        $what = $p[3];
        if ($what === 'live') {
            $cur = (string) store_setting($db, 'live_orders', '0');
            store_save_setting($db, 'live_orders', $cur === '1' ? '0' : '1');
            store_commit($db);
            store_admin_router($db, $rshq, $chat_id, $message_id, $uid, ['st', 'a', 'set']);
            return;
        }
        $map = ['key' => 'api_key', 'secret' => 'hmac_secret', 'base' => 'base_url'];
        if (isset($map[$what])) {
            $rshq['store_admin'][$uid] = ['a' => 'set_' . $what];
            SETJSON($rshq);
            $prompts = [
                'key' => 'أرسل مفتاح S7SH API.',
                'secret' => 'أرسل سر HMAC.',
                'base' => 'أرسل رابط API الأساسي، مثال: https://api.s7shapp.com/api/client/v1',
            ];
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => $prompts[$what]]);
            return;
        }
    }

    if ($sub === 'set') {
        $base = (string) store_setting($db, 'base_url', '');
        if ($base === '' && defined('S7SH_BASE_URL')) {
            $base = (string) S7SH_BASE_URL;
        }
        $key = (string) store_setting($db, 'api_key', '');
        if ($key === '' && defined('S7SH_API_KEY')) {
            $key = (string) S7SH_API_KEY;
        }
        $secret = (string) store_setting($db, 'hmac_secret', '');
        if ($secret === '' && defined('S7SH_HMAC_SECRET')) {
            $secret = (string) S7SH_HMAC_SECRET;
        }
        $live = store_live_orders_enabled($db);
        $text = "⚙️ <b>إعدادات S7SH</b>\n\n"
            . 'الرابط: <code>' . store_esc($base) . "</code>\n"
            . 'المفتاح: ' . ($key !== '' ? '✅ مضبوط' : '❌ فارغ') . "\n"
            . 'سر HMAC: ' . ($secret !== '' ? '✅ مضبوط' : '❌ فارغ') . "\n"
            . 'عملة البيع: ' . (($GLOBALS['ACTIVE_USER_CURRENCY'] ?? 'USD') === 'DZD' ? 'الدينار الجزائري' : 'الدولار الأمريكي') . "\n"
            . 'الشراء المباشر: ' . ($live ? '✅ مفعل' : '⏸️ معطل');
        bot('EditMessageText', [
            'chat_id' => $chat_id, 'message_id' => $message_id, 'text' => $text, 'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => '🔑 تعيين المفتاح', 'callback_data' => 'st|a|set|key'], ['text' => '🔐 تعيين سر HMAC', 'callback_data' => 'st|a|set|secret']],
                [['text' => '🌐 الرابط', 'callback_data' => 'st|a|set|base']],
                [['text' => '✅ الشراء المباشر', 'callback_data' => 'st|a|set|live']],
                [['text' => '🔙 رجوع', 'callback_data' => 'st|a', 'style' => 'danger']],
            ]]),
        ]);
        return;
    }

    if ($sub === 'orders') {
        $page = (int) ($p[3] ?? 0);
        $per = 6;
        $total = store_one($db, "SELECT COUNT(*) c FROM store_orders WHERE status IN ('pending','review','processing')");
        $totalOpen = (int) ($total['c'] ?? 0);
        $pages = max(1, (int) ceil($totalOpen / $per));
        $page = max(0, min($page, $pages - 1));
        $orders = store_q($db, "SELECT * FROM store_orders WHERE status IN ('pending','review','processing') ORDER BY id ASC LIMIT ? OFFSET ?", 'ii', [$per, $page * $per]) ?: [];
        $lines = ['🧾 <b>طلبات المتجر المفتوحة</b> — ' . $totalOpen];
        $rows = [];
        foreach ($orders as $o) {
            $lines[] = '';
            $lines[] = '#' . (int) $o['id'] . ' · ' . store_esc($o['offer_name']) . ' × ' . (int) $o['qty'];
            $orderAmount = (int) ($o['amount_usd_cents'] ?? 0) > 0
                ? store_usd_money((int) $o['amount_usd_cents'])
                : store_money($db, (int) $o['amount_points']);
            $lines[] = '👤 <code>' . store_esc((string) $o['user_id']) . '</code> · ' . $orderAmount;
            $rows[] = [
                ['text' => '✅ #' . $o['id'], 'callback_data' => 'st|a|odone|' . $o['id'], 'style' => 'success'],
                ['text' => '💸 استرجاع #' . $o['id'], 'callback_data' => 'st|a|oref|' . $o['id'], 'style' => 'danger'],
            ];
        }
        if (!$orders) {
            $lines[] = 'لا توجد طلبات مفتوحة.';
        }
        $nav = [];
        if ($page > 0) {
            $nav[] = ['text' => '⬅️', 'callback_data' => 'st|a|orders|' . ($page - 1)];
        }
        if ($page + 1 < $pages) {
            $nav[] = ['text' => '➡️', 'callback_data' => 'st|a|orders|' . ($page + 1)];
        }
        if ($nav) {
            $rows[] = $nav;
        }
        $rows[] = [['text' => '🔄 مزامنة الحالات من S7SH', 'callback_data' => 'st|a|osync', 'style' => 'success']];
        $rows[] = [['text' => '🔙 إدارة المتجر', 'callback_data' => 'st|a', 'style' => 'danger']];
        bot('EditMessageText', [
            'chat_id' => $chat_id, 'message_id' => $message_id, 'text' => implode("\n", $lines),
            'parse_mode' => 'HTML', 'reply_markup' => json_encode(['inline_keyboard' => $rows]),
        ]);
        return;
    }

    if ($sub === 'osync') {
        $done = store_sync_open_orders($db, $rshq, null, 20, 15);
        bot('answerCallbackQuery', [
            'callback_query_id' => (string) ($GLOBALS['store_cq_id'] ?? ''),
            'text' => 'تم فحص ' . $done . ' طلب',
        ]);
        store_admin_router($db, $rshq, $chat_id, $message_id, $uid, ['st', 'a', 'orders', '0']);
        return;
    }

    if (($sub === 'odone' || $sub === 'oref') && isset($p[3])) {
        $orderId = (int) $p[3];
        $order = store_one($db, "SELECT * FROM store_orders WHERE id=?", 'i', [$orderId]);
        if ($order && in_array($order['status'], ['pending', 'review', 'processing'], true)) {
            if ($sub === 'odone') {
                $completed = store_mark_order_completed($db, $orderId);
                store_commit($db);
                if ($completed) {
                    store_notify_completion($db, $orderId);
                }
            } else {
                store_refund_order($db, $rshq, $order, 'استرجاع يدوي من الإدارة', true);
            }
        }
        store_admin_router($db, $rshq, $chat_id, $message_id, $uid, ['st', 'a', 'orders', '0']);
        return;
    }
}

function store_admin_input(mysqli $db, array &$rshq, $chat_id, $uid, array $prompt, string $text): void
{
    $a = $prompt['a'] ?? '';
    $ok = function (string $msg) use ($chat_id, $db) {
        store_commit($db);
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => $msg]);
    };

    if ($a === 'cat_add') {
        $name = mb_substr(trim($text), 0, 120);
        if ($name === '') { $ok('⚠️ الاسم فارغ.'); return; }
        $scope = (string)($prompt['scope'] ?? 'market');
        if (!in_array($scope, ['market','smm','subscriptions'], true)) $scope = 'market';
        $emoji = '';
        if (preg_match('/^(\X)\s+(.+)$/u', $name, $m)) { $emoji = $m[1]; $name = $m[2]; }
        store_q($db, "INSERT IGNORE INTO store_categories (name,emoji,sort,category_scope) VALUES (?,?,99,?)", 'sss', [$name,$emoji,$scope]);
        $ok('✅ تم إضافة القسم «' . $name . '» إلى ' . ($scope === 'market' ? 'الماركت' : ($scope === 'smm' ? 'الرشق' : 'الاشتراكات')) . '.');
        return;
    }

    if ($a === 'svc_add_name') {
        $catId = (int) ($prompt['cat'] ?? 0);
        $name = mb_substr(trim($text), 0, 200);
        if ($name === '') {
            $ok('⚠️ الاسم فارغ.');
            return;
        }
        store_q($db, "INSERT INTO store_services (category_id,name,description,provider,provider_service_id,price_points,min_qty,max_qty,qty_step,active) VALUES (?,?,'','s7sh',NULL,0,1,1,1,0)", 'is', [$catId, $name]);
        $svcId = (int) $db->insert_id;
        store_q($db, "INSERT INTO store_offers (service_id,name,qty,price_points,active) VALUES (?,?,1,0,0)", 'is', [$svcId, $name]);
        $rshq['store_admin'][$uid] = ['a' => 'svc_price', 'id' => $svcId];
        SETJSON($rshq);
        $priceUnitPrompt = (($GLOBALS['ACTIVE_USER_CURRENCY'] ?? 'USD') === 'DZD')
            ? 'أرسل سعرها بالدينار الآن (مثال: 625 دج).'
            : 'أرسل سعرها بالدولار الآن (مثال: 2.50).';
        $ok("✅ أُنشئت الخدمة «{$name}» (معطلة حتى تكمل إعدادها).\n" . $priceUnitPrompt);
        return;
    }

    if ($a === 'svc_price' || $a === 'svc_pid' || $a === 'svc_desc' || $a === 'svc_reqs') {
        $svcId = (int) ($prompt['id'] ?? 0);
        if ($a === 'svc_price') {
            try { $priceCents = wallet_parse_display_amount_to_usd_cents($text); } catch (Throwable $e) {
                $ok((($GLOBALS['ACTIVE_USER_CURRENCY'] ?? 'USD') === 'DZD')
                    ? '⚠️ أرسل سعرًا صحيحًا بالدينار من مضاعفات 5، مثال: 625.'
                    : '⚠️ أرسل سعرًا صحيحًا بالدولار، مثال: 2.50.'); return;
            }
            store_set_service_price_usd($db, $svcId, $priceCents);
            $ok('✅ تم حفظ السعر بعملة المحفظة الحالية.');
            return;
        }
        if ($a === 'svc_pid') {
            $pid = trim($text);
            store_q($db, "UPDATE store_services SET provider_service_id=? WHERE id=?", 'si', [$pid === '' ? null : $pid, $svcId]);
            $ok('✅ تم حفظ معرّف S7SH.');
            return;
        }
        if ($a === 'svc_desc') {
            $desc = $text === '-' ? '' : mb_substr($text, 0, 2000);
            store_q($db, "UPDATE store_services SET description=? WHERE id=?", 'si', [$desc, $svcId]);
            $ok('✅ تم حفظ الوصف.');
            return;
        }
        // requirements
        if (trim($text) === '-') {
            store_q($db, "UPDATE store_services SET requirements='' WHERE id=?", 'i', [$svcId]);
            $ok('✅ حُذفت المتطلبات.');
            return;
        }
        $fields = [];
        $lines = preg_split('/\r\n|\r|\n/', $text);
        $i = 0;
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = array_map('trim', explode('|', $line));
            $label = $parts[0] ?? '';
            if ($label === '') {
                continue;
            }
            $type = strtolower($parts[1] ?? 'text');
            if (!in_array($type, ['text', 'number', 'phone', 'email'], true)) {
                $type = 'text';
            }
            $required = ($parts[2] ?? '1') === '1';
            $i++;
            $fields[] = ['key' => 'f' . $i, 'label' => mb_substr($label, 0, 80), 'type' => $type, 'required' => $required];
        }
        store_q($db, "UPDATE store_services SET requirements=?, active=1 WHERE id=?", 'si', [json_encode($fields, JSON_UNESCAPED_UNICODE), $svcId]);
        $ok('✅ حُفظت المتطلبات وفُعّلت الخدمة.');
        return;
    }

    if ($a === 'pricing_rule_value') {
        $categoryId = (int) ($prompt['category'] ?? 0);
        $provider = strtolower((string) ($prompt['provider'] ?? ''));
        $mode = (string) ($prompt['pricing_mode'] ?? '');
        if ($mode === 'percent') {
            $value = trim($text);
            if (!preg_match('/^(?:0|[0-9]{1,3})(?:\\.[0-9]{1,2})?$/', $value)) {
                $ok('⚠️ أرسل نسبة صحيحة مثل 3 أو 3.5.');
                return;
            }
            $parts = explode('.', $value, 2);
            $markupValue = ((int) $parts[0]) * 100 + (isset($parts[1]) ? (int) str_pad($parts[1], 2, '0') : 0);
            if ($markupValue > 100000) { $ok('⚠️ النسبة أكبر من الحد المسموح.'); return; }
        } else {
            try { $markupValue = wallet_parse_display_amount_to_usd_cents($text); } catch (Throwable $e) {
                $ok('⚠️ أرسل ربحًا ثابتًا بالدولار، مثال: 0.10.');
                return;
            }
        }
        try {
            store_pricing_save_rule($db, $provider, $categoryId, $mode, $markupValue);
        } catch (Throwable $e) {
            $ok('⚠️ تعذر حفظ قاعدة التسعير.');
            return;
        }
        $ok('✅ تم حفظ هامش الربح للقسم والمزود. ستطبّق القاعدة عند المزامنة القادمة دون مضاعفة الهامش.');
        return;
    }

    if ($a === 'offer_add_name') {
        $svcId = (int) ($prompt['svc'] ?? 0);
        $name = mb_substr(trim($text), 0, 200);
        if ($name === '') {
            $ok('⚠️ الاسم فارغ.');
            return;
        }
        store_q($db, "INSERT INTO store_offers (service_id,name,qty,price_points,active) VALUES (?,?,1,0,0)", 'is', [$svcId, $name]);
        $offerId = (int) $db->insert_id;
        $rshq['store_admin'][$uid] = ['a' => 'offer_qty', 'id' => $offerId, 'next' => 'offer_price'];
        SETJSON($rshq);
        $ok('✅ أُنشئ العرض. أرسل الكمية (مثال: 1).');
        return;
    }

    if ($a === 'offer_qty' || $a === 'offer_price' || $a === 'offer_name') {
        $offerId = (int) ($prompt['id'] ?? 0);
        if ($a === 'offer_name') {
            store_q($db, "UPDATE store_offers SET name=? WHERE id=?", 'si', [mb_substr(trim($text), 0, 200), $offerId]);
            $ok('✅ تم حفظ الاسم.');
            return;
        }
        if (!is_numeric($text) || (int) $text < 0) {
            $ok('⚠️ أرسل رقمًا صحيحًا.');
            return;
        }
        if ($a === 'offer_qty') {
            store_q($db, "UPDATE store_offers SET qty=? WHERE id=?", 'ii', [max(1, (int) $text), $offerId]);
            $rshq['store_admin'][$uid] = ['a' => 'offer_price', 'id' => $offerId];
            SETJSON($rshq);
            $ok((($GLOBALS['ACTIVE_USER_CURRENCY'] ?? 'USD') === 'DZD')
                ? '✅ حُفظت الكمية. أرسل سعر العرض بالدينار (مثال: 625 دج).'
                : '✅ حُفظت الكمية. أرسل سعر العرض بالدولار (مثال: 2.50).');
        } else {
            try { $priceCents = wallet_parse_display_amount_to_usd_cents($text); } catch (Throwable $e) {
                $ok((($GLOBALS['ACTIVE_USER_CURRENCY'] ?? 'USD') === 'DZD')
                    ? '⚠️ أرسل سعر العرض بالدينار من مضاعفات 5، مثال: 625.'
                    : '⚠️ أرسل سعر العرض بالدولار، مثال: 2.50.'); return;
            }
            $offerForPrice = store_offer($db, $offerId);
            $serviceForPrice = $offerForPrice ? store_service($db, (int) $offerForPrice['service_id']) : null;
            $isSmmOffer = (string) ($serviceForPrice['provider'] ?? '') === 'smm';
            $storedOfferPrice = $isSmmOffer ? store_smm_scale_cents($priceCents, 1) : $priceCents;
            store_q($db, "UPDATE store_offers SET price_usd_cents=?, price_override_cents=?, active=1 WHERE id=?", 'iii', [$storedOfferPrice, $priceCents, $offerId]);
            $ok('✅ حُفظ سعر العرض بعملة المحفظة الحالية وفُعّل.');
        }
        return;
    }

    if ($a === 'set_key' || $a === 'set_secret' || $a === 'set_base') {
        $map = ['set_key' => 'api_key', 'set_secret' => 'hmac_secret', 'set_base' => 'base_url'];
        $key = $map[$a];
        store_save_setting($db, $key, trim($text));
        $ok('✅ تم الحفظ.');
        return;
    }

    $ok('ℹ️ لم أفهم الإدخال. حاول من جديد.');
}
