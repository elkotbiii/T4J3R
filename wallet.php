<?php
/**
 * USD customer wallet foundation for Kilwa Talabatuna.
 *
 * Money is stored as integer cents. All balance changes are append-only
 * ledger entries guarded by a database transaction and a unique idempotency key.
 * This module deliberately does not migrate or delete legacy points.
 */

require_once __DIR__ . '/binance_pay.php';
require_once __DIR__ . '/tron_usdt.php';

// Telegram Stars conversion: 150 Stars = 1 USD. Keep amounts in integer cents.
const WALLET_STARS_PER_USD = 150;
const WALLET_STARS_MAX = 150000000; // 150,000,000 Stars = 1,000,000 USD

function wallet_stars_to_usd_cents(int $stars): int
{
    if ($stars < WALLET_STARS_PER_USD || $stars > WALLET_STARS_MAX) {
        throw new InvalidArgumentException('عدد النجوم غير صالح: يجب أن يكون بين 150 و150,000,000 نجمة.');
    }
    // Floor so the wallet never credits more USD than the Stars paid for.
    return intdiv($stars * 100, WALLET_STARS_PER_USD);
}

/**
 * Compatibility gate for legacy point-only callback routes.
 * Keep the existing Telegram keyboard layout intact, but prevent stale buttons
 * from mutating the retired JSON points balance during the USD migration.
 */


/**
 * Block only known legacy point-purchase/earning input states. USD wallet and
 * current store conversations use their own isolated flow state and remain live.
 */


function wallet_parse_cents($amount): int
{
    $value = trim((string) $amount);
    if (!preg_match('/^(?:0|[1-9][0-9]*)(?:\\.[0-9]{1,2})?$/', $value)) {
        throw new InvalidArgumentException('المبلغ غير صالح. استخدم مثالاً مثل 5 أو 5.25');
    }
    $parts = explode('.', $value, 2);
    $whole = (int) $parts[0];
    $fraction = isset($parts[1]) ? (int) str_pad($parts[1], 2, '0') : 0;
    if ($whole > intdiv(PHP_INT_MAX - $fraction, 100)) {
        throw new InvalidArgumentException('المبلغ أكبر من الحد المسموح.');
    }
    $cents = ($whole * 100) + $fraction;
    if ($cents <= 0) {
        throw new InvalidArgumentException('يجب أن يكون المبلغ أكبر من صفر.');
    }
    return $cents;
}

function wallet_reference_hash(string $reference): string
{
    $normalized = mb_strtolower(trim($reference), 'UTF-8');
    if ($normalized === '' || mb_strlen($normalized) > 160) {
        throw new InvalidArgumentException('مرجع التحويل غير صالح.');
    }
    return hash('sha256', $normalized);
}

function wallet_local_exchange_rate(): int
{
    $value = wallet_env_value('LOCAL_DZD_PER_USD');
    if ($value === '') return 250;
    if (!preg_match('/^[1-9][0-9]{0,4}$/', $value) || (int) $value > 10000) {
        throw new RuntimeException('سعر صرف الدينار المحلي غير صالح.');
    }
    return (int) $value;
}

function wallet_dzd_to_usd_cents(int $dzd, ?int $rate = null): int
{
    $rate = $rate ?? wallet_local_exchange_rate();
    if ($rate < 1 || $dzd < $rate || $dzd > intdiv(PHP_INT_MAX, 100) || (($dzd * 100) % $rate) !== 0) {
        throw new InvalidArgumentException('المبلغ يجب أن يكون على الأقل دولارًا واحدًا ويقبل التحويل الدقيق إلى سنتيمات.');
    }
    return intdiv($dzd * 100, $rate);
}

function wallet_format_dzd(int $dzd): string
{
    return number_format($dzd, 0, '.', ',') . ' دج';
}

function wallet_local_preview_usd_cents(int $dzd): ?int
{
    try {
        return wallet_dzd_to_usd_cents($dzd);
    } catch (Throwable $e) {
        return null;
    }
}

function wallet_local_rate_display(): string
{
    try {
        return wallet_local_exchange_rate() . ' دج / USD';
    } catch (Throwable $e) {
        return 'غير مضبوط';
    }
}

function wallet_format_usd(int $cents): string
{
    $sign = $cents < 0 ? '-' : '';
    $absolute = abs($cents);
    return $sign . '$' . intdiv($absolute, 100) . '.' . str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
}

/**
 * Format USD-cent values for display only. The ledger remains denominated in USD.
 */
function wallet_format_display_currency(int $usdCents, ?string $currency = null): string
{
    $currency = $currency ?? (string) ($GLOBALS['ACTIVE_USER_CURRENCY'] ?? 'USD');
    if ($currency !== 'DZD') return wallet_format_usd($usdCents);

    $rate = wallet_local_exchange_rate();
    $negative = $usdCents < 0;
    $absolute = abs($usdCents);
    $wholeDzd = intdiv($absolute, 100) * $rate;
    $fractionDzd = intdiv(($absolute % 100) * $rate + 50, 100);
    return ($negative ? '-' : '') . wallet_format_dzd($wholeDzd + $fractionDzd);
}

function wallet_env_value(string $name): string
{
    $value = getenv($name);
    if ($value === false && isset($_ENV[$name])) $value = $_ENV[$name];
    if ($value === false || !is_scalar($value)) return '';
    return trim((string) $value);
}

/**
 * Add a wallet column safely when multiple webhook workers bootstrap together.
 * MySQL error 1060 is tolerated only after INFORMATION_SCHEMA confirms the column exists.
 */
function wallet_ensure_column(mysqli $db, string $table, string $column, string $definition): void
{
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $table) || !preg_match('/^[a-zA-Z0-9_]+$/', $column)) {
        throw new InvalidArgumentException('اسم حقل مخطط المحفظة غير صالح.');
    }
    $check = $db->prepare("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1");
    if (!$check) throw new RuntimeException('تعذر فحص مخطط المحفظة.');
    $check->bind_param('ss', $table, $column);
    if (!$check->execute()) {
        $check->close();
        throw new RuntimeException('تعذر فحص مخطط المحفظة.');
    }
    $exists = (bool) $check->get_result()->fetch_assoc();
    $check->close();
    if ($exists) return;

    if ($db->query("ALTER TABLE `{$table}` ADD COLUMN {$definition}")) return;
    $alterError = (int) $db->errno;
    if ($alterError !== 1060) {
        throw new RuntimeException('تعذر تحديث مخطط المحفظة: ' . $db->error);
    }

    // Another worker may have added this exact column after our first check.
    $verify = $db->prepare("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1");
    if (!$verify) throw new RuntimeException('تعذر التحقق من تحديث مخطط المحفظة.');
    $verify->bind_param('ss', $table, $column);
    if (!$verify->execute()) {
        $verify->close();
        throw new RuntimeException('تعذر التحقق من تحديث مخطط المحفظة.');
    }
    $existsAfterRace = (bool) $verify->get_result()->fetch_assoc();
    $verify->close();
    if (!$existsAfterRace) {
        throw new RuntimeException('تعذر تحديث مخطط المحفظة بعد تعارض متزامن.');
    }
}

/** Build owner-provided local receiving details from Railway variables only. */
// Display without explicitly mentioning "Chargily" in the label
function wallet_local_payment_account_info(string $methodKey): string
{
    if ($methodKey === 'baridimob') {
        $account = wallet_env_value('BARIDIMOB_ACCOUNT');
        return preg_match('/^[0-9]{16,24}$/', $account) ? $account : '';
    }
    if ($methodKey === 'ccp') {
        $number = wallet_env_value('CCP_ACCOUNT_NUMBER');
        $key = wallet_env_value('CCP_KEY') ?: wallet_env_value('CCP_ACCOUNT_KEY');
        $first = wallet_env_value('CCP_BENEFICIARY_FIRST_NAME');
        $last = wallet_env_value('CCP_BENEFICIARY_LAST_NAME');
        if (!preg_match('/^[0-9]{6,12}$/', $number)
            || !preg_match('/^[0-9]{1,3}$/', $key)
            || $first === '' || $last === ''
            || mb_strlen($first) > 40 || mb_strlen($last) > 40
            || preg_match('/[\x00-\x1F\x7F]/', $first . $last)) {
            return '';
        }
        return $number . ' (Clé: ' . $key . ')' . PHP_EOL . "الاسم: " . $first . ' ' . $last;
    }
    return '';
}

function wallet_bootstrap(mysqli $db): void
{
    $check = $db->prepare("SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='wallet_meta' LIMIT 1");
    if (!$check) throw new RuntimeException('تعذر فحص إصدار المحفظة.');
    $check->execute();
    $metaExists = (bool) $check->get_result()->fetch_assoc();
    $check->close();
    // Run every CREATE TABLE IF NOT EXISTS on each bootstrap. A version marker
    // must never skip creation of a table missing from a partially migrated DB.
    $statements = [
        "CREATE TABLE IF NOT EXISTS wallet_meta (
            meta_key VARCHAR(64) NOT NULL PRIMARY KEY,
            meta_value VARCHAR(255) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS wallet_accounts (
            user_id BIGINT NOT NULL PRIMARY KEY,
            balance_cents BIGINT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT chk_wallet_nonnegative CHECK (balance_cents >= 0)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS wallet_ledger (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT NOT NULL,
            entry_type VARCHAR(24) NOT NULL,
            amount_cents BIGINT NOT NULL,
            balance_after_cents BIGINT NOT NULL,
            idempotency_key VARCHAR(120) NOT NULL,
            source_type VARCHAR(32) NOT NULL,
            source_ref VARCHAR(120) NOT NULL DEFAULT '',
            note VARCHAR(255) NOT NULL DEFAULT '',
            actor_id BIGINT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_wallet_idempotency (idempotency_key),
            KEY idx_wallet_user_created (user_id, created_at),
            KEY idx_wallet_source (source_type, source_ref)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS wallet_deposits (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT NOT NULL,
            amount_cents BIGINT NOT NULL,
            payment_method VARCHAR(32) NOT NULL,
            payment_reference VARCHAR(160) NOT NULL DEFAULT '',
            proof_file_id VARCHAR(255) NOT NULL DEFAULT '',
            status VARCHAR(16) NOT NULL DEFAULT 'pending',
            actual_amount_cents BIGINT NOT NULL DEFAULT 0,
            actual_amount_dzd BIGINT NOT NULL DEFAULT 0,
            exchange_rate_dzd_per_usd INT NOT NULL DEFAULT 0,
            credited_amount_cents BIGINT NOT NULL DEFAULT 0,
            acknowledged TINYINT(1) NOT NULL DEFAULT 0,
            idempotency_key VARCHAR(120) NOT NULL,
            reviewed_by BIGINT NULL,
            reviewed_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_wallet_deposit_idem (idempotency_key),
            KEY idx_wallet_deposit_user (user_id, created_at),
            KEY idx_wallet_deposit_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS wallet_payment_methods (
            method_key VARCHAR(32) NOT NULL PRIMARY KEY,
            label VARCHAR(64) NOT NULL,
            account_info VARCHAR(255) NOT NULL DEFAULT '',
            instructions TEXT NOT NULL,
            enabled TINYINT(1) NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS wallet_deposit_reference_guard (
            method_key VARCHAR(32) NOT NULL,
            reference_hash CHAR(64) NOT NULL,
            deposit_id BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (method_key, reference_hash),
            UNIQUE KEY uq_wallet_reference_deposit (deposit_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    ];
    foreach ($statements as $sql) {
        if (!$db->query($sql)) {
            throw new RuntimeException('تعذر تجهيز جداول المحفظة بالدولار: ' . $db->error);
        }
    }
    if (!$db->query("CREATE TABLE IF NOT EXISTS wallet_chargily_checkouts (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        checkout_id VARCHAR(80) NULL,
        order_id VARCHAR(120) NOT NULL,
        user_id BIGINT NOT NULL,
        amount_dzd BIGINT NOT NULL,
        credit_amount_cents BIGINT NOT NULL,
        currency VARCHAR(8) NOT NULL DEFAULT 'DZD',
        payment_method VARCHAR(24) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'creating',
        paid_at DATETIME NULL,
        credited_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_chargily_checkout_id (checkout_id),
        UNIQUE KEY uq_chargily_order_id (order_id),
        KEY idx_chargily_user_created (user_id, created_at),
        KEY idx_chargily_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")) {
        throw new RuntimeException('تعذر تجهيز سجل فواتير مزود الدفع.');
    }
    wallet_ensure_column($db, 'wallet_chargily_checkouts', 'deposit_id',
        'deposit_id BIGINT UNSIGNED NULL');
    if (!$db->query("CREATE TABLE IF NOT EXISTS wallet_chargily_customers (
        user_id BIGINT NOT NULL PRIMARY KEY,
        full_name VARCHAR(120) NOT NULL,
        email VARCHAR(190) NOT NULL,
        phone VARCHAR(24) NOT NULL,
        chargily_customer_id VARCHAR(80) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")) {
        throw new RuntimeException('تعذر تجهيز بيانات عملاء مزود الدفع.');
    }
    // Additive compatibility for older databases; safe under concurrent webhook bootstrap.
    wallet_ensure_column($db, 'wallet_deposits', 'actual_amount_cents',
        'actual_amount_cents BIGINT NOT NULL DEFAULT 0');
    wallet_ensure_column($db, 'wallet_deposits', 'actual_amount_dzd',
        'actual_amount_dzd BIGINT NOT NULL DEFAULT 0');
    wallet_ensure_column($db, 'wallet_deposits', 'exchange_rate_dzd_per_usd',
        'exchange_rate_dzd_per_usd INT NOT NULL DEFAULT 0');
    wallet_ensure_column($db, 'wallet_deposits', 'credited_amount_cents',
        'credited_amount_cents BIGINT NOT NULL DEFAULT 0');
    wallet_ensure_column($db, 'wallet_deposits', 'acknowledged',
        'acknowledged TINYINT(1) NOT NULL DEFAULT 0');

    // Payment credentials stay internal; public labels do not expose the provider name.
    // CCP / BaridiMob is support-assisted and never creates an online checkout.
    $seeds = [
        ['binance_pay', 'Binance Pay', wallet_env_value('BINANCE_PAY_ID'), wallet_env_value('BINANCE_PAY_INSTRUCTIONS')],
        ['bybit', 'Bybit', wallet_env_value('BYBIT_PAY_ID'), wallet_env_value('BYBIT_PAY_INSTRUCTIONS')],
        ['usdt_trc20', 'USDT TRC20', wallet_env_value('USDT_TRC20_ADDRESS'), wallet_env_value('USDT_TRC20_INSTRUCTIONS')],
        ['chargily_cib', '💳 CIB / SATIM', wallet_env_value('CHARGLILY_CIB_INSTRUCTIONS') ?: 'الدفع الإلكتروني باستخدام بطاقة CIB / SATIM عبر رابط الدفع الآمن.', wallet_env_value('CHARGLILY_CIB_INSTRUCTIONS') ?: 'الدفع الإلكتروني باستخدام بطاقة CIB / SATIM عبر رابط الدفع الآمن.'],
        ['telegram_stars', 'Telegram Stars', 'telegram-stars', 'Telegram Stars verified payment']
    ];
    $seed = $db->prepare("INSERT IGNORE INTO wallet_payment_methods (method_key,label,account_info,instructions,enabled) VALUES (?,?,?,?,?)");
    $refresh = $db->prepare("UPDATE wallet_payment_methods
        SET label=?,
            account_info=CASE WHEN method_key IN ('baridimob','ccp') THEN ?
                WHEN ?<>'' THEN ? ELSE account_info END,
            instructions=IF(?<>'',?,instructions)
        WHERE method_key=?");
    if (!$seed || !$refresh) throw new RuntimeException('تعذر تجهيز وسائل الدفع.');
    foreach ($seeds as [$methodKey, $label, $accountInfo, $instructions]) {
        $enabled = 0; // Require an explicit admin enable action after reviewing the configured destination.
        $seed->bind_param('ssssi', $methodKey, $label, $accountInfo, $instructions, $enabled);
        if (!$seed->execute()) throw new RuntimeException('تعذر تسجيل وسيلة الدفع.');
        $refresh->bind_param('sssssss', $label, $accountInfo, $accountInfo, $accountInfo, $instructions, $instructions, $methodKey);
        if (!$refresh->execute()) throw new RuntimeException('تعذر تحديث وسيلة الدفع.');
    }
    $seed->close();
    $refresh->close();

    tron_usdt_bootstrap($db);

    if (!$db->query("INSERT INTO wallet_meta (meta_key, meta_value) VALUES ('schema_version','2') ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value)")) {
        throw new RuntimeException('تعذر حفظ إصدار مخطط المحفظة.');
    }
}

/**
 * Chargily Pay integration (دعم CCP و BaridiMob عبر مزود الدفع).
 * يحتفظ بنفس البنية والأزرار الملونة الخاصة بالبوت.
 */

function chargily_is_configured(): bool
{
    return trim((string) CHARGLILY_SECRET_KEY) !== '' && trim((string) CHARGLILY_PUBLIC_KEY) !== '';
}

function chargily_base_url(): string
{
    // CHARGLILY_BASE_URL already includes the API version (/api/v2 or /test/api/v2).
    return rtrim(trim((string) CHARGLILY_BASE_URL), '/');
}

/** Join the configured API base and endpoint with exactly one slash. */
function chargily_build_url(string $baseUrl, string $path): string
{
    $base = rtrim(trim($baseUrl), '/');
    $endpoint = ltrim(trim($path), '/');
    return $base . ($endpoint === '' ? '' : '/' . $endpoint);
}

/** Extract a concise provider error without returning raw response bodies. */
function chargily_provider_error(array $data, int $httpCode): string
{
    $message = '';
    foreach (['message', 'error_description', 'error'] as $key) {
        if (!array_key_exists($key, $data)) continue;
        $value = $data[$key];
        if (is_string($value) || is_numeric($value)) {
            $message = trim((string) $value);
        } elseif (is_array($value)) {
            $message = (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if ($message !== '') break;
    }
    if ($message === '' && isset($data['errors']) && is_array($data['errors'])) {
        $message = (string) json_encode($data['errors'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $message = trim(preg_replace('/[\\x00-\\x1F\\x7F]+/u', ' ', strip_tags($message)) ?? '');
    if ($message === '') $message = 'لم يوضح المزود سبب الرفض.';
    if (function_exists('mb_substr')) $message = mb_substr($message, 0, 300, 'UTF-8');
    else $message = substr($message, 0, 300);
    return 'رفضت مزود الدفع الطلب (HTTP ' . $httpCode . '): ' . $message;
}

function chargily_request(string $method, string $path, ?array $body = null, array $extraHeaders = []): array
{
    if (!chargily_is_configured()) {
        return ['ok' => false, 'error' => 'خدمة الدفع الإلكتروني غير مهيأة حاليًا.'];
    }
    $url = chargily_build_url(chargily_base_url(), $path);
    $headers = [
        'Accept: application/json',
        'Content-Type: application/json',
        'Authorization: Bearer ' . (string) CHARGLILY_SECRET_KEY,
        'X-Chargily-Public-Key: ' . (string) CHARGLILY_PUBLIC_KEY,
    ];
    foreach ($extraHeaders as $k => $v) {
        $headers[] = $k . ': ' . $v;
    }
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    if ($method !== 'GET' && $body !== null) {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    } elseif ($method === 'DELETE') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
    }
    $response = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    if ($response === false) {
        error_log('[chargily] transport failure ' . json_encode([
            'method' => strtoupper($method), 'path' => $path, 'http_code' => $httpCode,
            'error' => $curlError,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return ['ok' => false, 'error' => 'تعذر الاتصال بخدمة مزود الدفع. حاول لاحقًا.', 'http_code' => $httpCode];
    }
    $decoded = json_decode($response, true);
    if (!is_array($decoded)) {
        error_log('[chargily] invalid response ' . json_encode([
            'method' => strtoupper($method), 'path' => $path, 'http_code' => $httpCode,
            'response_bytes' => strlen($response),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return ['ok' => false, 'error' => 'أعادت مزود الدفع استجابة غير مفهومة (HTTP ' . $httpCode . ').', 'http_code' => $httpCode];
    }
    if ($httpCode < 200 || $httpCode >= 300) {
        $providerError = chargily_provider_error($decoded, $httpCode);
        error_log('[chargily] API rejected request ' . json_encode([
            'method' => strtoupper($method), 'path' => $path, 'http_code' => $httpCode,
            'provider_error' => $providerError,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return ['ok' => false, 'error' => $providerError, 'http_code' => $httpCode];
    }
    return ['ok' => true, 'http_code' => $httpCode, 'data' => $decoded];
}

function wallet_chargily_profile_keyboard(string $step): array
{
    $rows = [];
    if ($step === 'chargily_customer_phone') {
        $rows[] = [['text' => '📱 مشاركة رقم الهاتف', 'request_contact' => true]];
    }
    $rows[] = [['text' => 'رجوع']];
    $rows[] = [['text' => 'إلغاء التسجيل']];
    return ['keyboard' => $rows, 'resize_keyboard' => true, 'one_time_keyboard' => false, 'is_persistent' => true];
}

function wallet_chargily_remove_keyboard(): array
{
    return ['remove_keyboard' => true];
}

/** Load the customer's saved Chargily billing profile. */
function wallet_chargily_customer_profile(mysqli $db, int $userId): ?array
{
    $stmt = $db->prepare('SELECT full_name,email,phone,chargily_customer_id FROM wallet_chargily_customers WHERE user_id=? LIMIT 1');
    if (!$stmt) throw new RuntimeException('تعذر قراءة بيانات العميل.');
    $stmt->bind_param('i', $userId);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر قراءة بيانات العميل.'); }
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

/** Save a validated billing profile without exposing it in logs or bot messages. */
function wallet_chargily_customer_profile_save(mysqli $db, int $userId, string $name, string $email, string $phone): void
{
    $stmt = $db->prepare("INSERT INTO wallet_chargily_customers (user_id,full_name,email,phone) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE full_name=VALUES(full_name),email=VALUES(email),phone=VALUES(phone)");
    if (!$stmt) throw new RuntimeException('تعذر حفظ بيانات العميل.');
    $stmt->bind_param('isss', $userId, $name, $email, $phone);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر حفظ بيانات العميل.'); }
    $stmt->close();
}

/** Create and persist a Chargily customer once, then reuse its ID for later checkouts. */
function wallet_chargily_ensure_customer(mysqli $db, int $userId): array
{
    $profile = wallet_chargily_customer_profile($db, $userId);
    if (!$profile) return ['ok' => false, 'error' => 'بيانات العميل غير مكتملة. أعد اختيار وسيلة الدفع.'];
    $customerId = trim((string) ($profile['chargily_customer_id'] ?? ''));
    if ($customerId !== '') return ['ok' => true, 'customer_id' => $customerId];

    $created = chargily_request('POST', '/customers', [
        'name' => (string) $profile['full_name'],
        'email' => (string) $profile['email'],
        'phone' => (string) $profile['phone'],
    ]);
    if (!$created['ok']) return $created;
    $customerId = trim((string) ($created['data']['id'] ?? ''));
    if ($customerId === '') return ['ok' => false, 'error' => 'لم تُرجع مزود الدفع معرّف العميل.'];

    $save = $db->prepare('UPDATE wallet_chargily_customers SET chargily_customer_id=? WHERE user_id=?');
    if (!$save) return ['ok' => false, 'error' => 'تعذر حفظ معرّف العميل لدى مزود الدفع.'];
    $save->bind_param('si', $customerId, $userId);
    $ok = $save->execute();
    $save->close();
    if (!$ok) return ['ok' => false, 'error' => 'تعذر حفظ معرّف العميل لدى مزود الدفع.'];
    return ['ok' => true, 'customer_id' => $customerId];
}

/** Chargily Pay API v2 requires the ISO currency code in lowercase. */
function chargily_currency(): string
{
    return 'dzd';
}

function chargily_create_checkout(int $amountDzd, string $orderId, string $description, string $paymentMethod, string $customerId): array
{
    if ($amountDzd < 100) {
        return ['ok' => false, 'error' => 'المبلغ الأقل لشحن الرصيد هو 100 دج.'];
    }
    $successUrl = trim((string) CHARGLILY_PAY_SUCCESS_URL);
    $cancelUrl = trim((string) CHARGLILY_PAY_CANCEL_URL);
    $webhookUrl = defined('CHARGLILY_WEBHOOK_URL') ? trim((string) CHARGLILY_WEBHOOK_URL) : wallet_env_value('CHARGLILY_WEBHOOK_URL');
    $body = [
        'amount' => $amountDzd,
        'currency' => chargily_currency(),
        'description' => $description,
        'payment_method' => $paymentMethod,
        'customer_id' => $customerId,
        'metadata' => ['order_id' => $orderId],
    ];
    if ($successUrl !== '') {
        $body['success_url'] = $successUrl;
    }
    if ($cancelUrl !== '') {
        $body['failure_url'] = $cancelUrl;
    }
    if ($webhookUrl !== '') {
        $body['webhook_endpoint'] = $webhookUrl;
    }
    $result = chargily_request('POST', '/checkouts', $body);
    if (!$result['ok']) {
        return $result;
    }
    $data = $result['data'] ?? [];
    $checkoutId = trim((string) ($data['id'] ?? ''));
    $paymentUrl = trim((string) ($data['url'] ?? $data['checkout_url'] ?? ''));
    if ($checkoutId === '' || !filter_var($paymentUrl, FILTER_VALIDATE_URL)
        || strtolower((string) parse_url($paymentUrl, PHP_URL_SCHEME)) !== 'https') {
        error_log('[chargily] successful checkout response missing a valid id or HTTPS payment URL');
        return ['ok' => false, 'error' => 'استجابة مزود الدفع لا تحتوي على معرّف فاتورة ورابط دفع HTTPS صالحين.', 'http_code' => $result['http_code'] ?? 200];
    }
    return [
        'ok' => true,
        'checkout_id' => $checkoutId,
        'payment_url' => $paymentUrl,
        'status' => (string) ($data['status'] ?? 'pending'),
        'amount' => (int) ($data['amount'] ?? $amountDzd),
        'currency' => (string) ($data['currency'] ?? 'DZD'),
        'payment_method' => (string) ($data['payment_method'] ?? $paymentMethod),
        'raw' => $data,
    ];
}

function chargily_verify_checkout(string $checkoutId): array
{
    $result = chargily_request('GET', '/checkouts/' . $checkoutId);
    if (!$result['ok']) {
        return $result;
    }
    $data = $result['data'] ?? [];
    return [
        'ok' => true,
        'checkout_id' => (string) ($data['id'] ?? $checkoutId),
        'status' => (string) ($data['status'] ?? ''),
        'amount' => (int) ($data['amount'] ?? 0),
        'currency' => (string) ($data['currency'] ?? 'DZD'),
        'payment_method' => (string) ($data['payment_method'] ?? ''),
        'paid_at' => (string) ($data['paid_at'] ?? ''),
        'raw' => $data,
    ];
}

/**
 * Persist the local intent before contacting Chargily. This closes the race
 * where a fast payment webhook arrives before the checkout can be linked.
 */
function wallet_chargily_checkout_intent_create(
    mysqli $db,
    int $userId,
    string $orderId,
    int $amountDzd,
    int $creditCents,
    string $paymentMethod
): void {
    if ($userId <= 0 || $amountDzd < 100 || $creditCents < 100
        || !preg_match('/^KILWA-[0-9]+-[a-f0-9]{12}$/', $orderId)
        || !in_array($paymentMethod, ['cib', 'edahabia'], true)) {
        throw new InvalidArgumentException('بيانات فاتورة مزود الدفع غير صالحة.');
    }
    $stmt = $db->prepare("INSERT INTO wallet_chargily_checkouts
        (order_id,user_id,amount_dzd,credit_amount_cents,currency,payment_method,status)
        VALUES (?, ?, ?, ?, 'DZD', ?, 'creating')");
    if (!$stmt) throw new RuntimeException('تعذر تجهيز سجل فاتورة مزود الدفع.');
    $userIdString = (string) $userId;
    $amountString = (string) $amountDzd;
    $creditString = (string) $creditCents;
    $stmt->bind_param('sssss', $orderId, $userIdString, $amountString, $creditString, $paymentMethod);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('تعذر حفظ سجل فاتورة مزود الدفع.');
    }
    $stmt->close();
}

function wallet_chargily_checkout_attach(mysqli $db, string $orderId, string $checkoutId): void {
    if ($checkoutId === '' || strlen($checkoutId) > 80) {
        throw new InvalidArgumentException('معرّف فاتورة مزود الدفع غير صالح.');
    }
    $stmt = $db->prepare("UPDATE wallet_chargily_checkouts SET checkout_id=?, status='pending'
        WHERE order_id=? AND status='creating' AND checkout_id IS NULL");
    if (!$stmt) throw new RuntimeException('تعذر ربط فاتورة مزود الدفع بطلب الشحن.');
    $stmt->bind_param('ss', $checkoutId, $orderId);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر تأكيد ربط فاتورة مزود الدفع بطلب الشحن.'); }
    $changed = $stmt->affected_rows;
    $stmt->close();
    if ($changed === 1) return;
    // The paid webhook can win the race and attach this exact checkout first.
    $check = $db->prepare("SELECT checkout_id,status FROM wallet_chargily_checkouts WHERE order_id=? LIMIT 1");
    if (!$check) throw new RuntimeException('تعذر التحقق من ربط فاتورة مزود الدفع.');
    $check->bind_param('s', $orderId);
    if (!$check->execute()) { $check->close(); throw new RuntimeException('تعذر التحقق من ربط فاتورة مزود الدفع.'); }
    $row = $check->get_result()->fetch_assoc();
    $check->close();
    if (!$row || !hash_equals($checkoutId, (string) ($row['checkout_id'] ?? ''))
        || !in_array((string) ($row['status'] ?? ''), ['pending','payment_received','approved','rejected'], true)) {
        throw new RuntimeException('تعذر تأكيد ربط فاتورة مزود الدفع بطلب الشحن.');
    }
}

function wallet_chargily_checkout_mark_failed(mysqli $db, string $orderId): void {
    $stmt = $db->prepare("UPDATE wallet_chargily_checkouts SET status='failed' WHERE order_id=? AND status='creating'");
    if (!$stmt) throw new RuntimeException('تعذر تحديث حالة طلب مزود الدفع.');
    $stmt->bind_param('s', $orderId);
    $stmt->execute();
    $stmt->close();
}

/**
 * Persist a provider-verified paid checkout as one pending admin-review deposit.
 * This function never changes the wallet balance or ledger.
 */
function wallet_chargily_record_verified_payment(mysqli $db, string $checkoutId, array $verified): array {
    $orderId = trim((string) ($verified['raw']['metadata']['order_id'] ?? ''));
    if ($checkoutId === '' || strlen($checkoutId) > 80
        || !hash_equals($checkoutId, (string) ($verified['checkout_id'] ?? ''))
        || strtolower((string) ($verified['status'] ?? '')) !== 'paid'
        || strtoupper((string) ($verified['currency'] ?? '')) !== 'DZD'
        || !preg_match('/^KILWA-[0-9]+-[a-f0-9]{12}$/', $orderId)
        || (int) ($verified['amount'] ?? 0) < 100) {
        return ['ok'=>false,'http_code'=>422,'error'=>'verified checkout does not match a valid local intent'];
    }
    $db->begin_transaction();
    try {
        // Match the pre-created order intent, not checkout_id: the webhook may
        // arrive before Telegram has attached the provider checkout identifier.
        $stmt=$db->prepare("SELECT id,order_id,user_id,amount_dzd,credit_amount_cents,currency,payment_method,status,checkout_id,deposit_id
            FROM wallet_chargily_checkouts WHERE order_id=? LIMIT 1 FOR UPDATE");
        if(!$stmt) throw new RuntimeException('تعذر قراءة سجل فاتورة مزود الدفع.');
        $stmt->bind_param('s',$orderId);
        if(!$stmt->execute()){ $stmt->close(); throw new RuntimeException('تعذر قراءة سجل فاتورة مزود الدفع.'); }
        $local=$stmt->get_result()->fetch_assoc() ?: null; $stmt->close();
        if(!$local){$db->rollback();error_log('[chargily] paid checkout has no local intent; requesting retry');return ['ok'=>false,'http_code'=>503,'retry'=>true,'error'=>'local intent not found'];}
        if((int)$verified['amount']!==(int)$local['amount_dzd']
            || strtoupper((string)$verified['currency'])!==strtoupper((string)$local['currency'])
            || !in_array((string)$local['payment_method'],['cib','edahabia'],true)
            || (trim((string)($verified['payment_method']??''))!=='' && strtolower(trim((string)$verified['payment_method']))!==strtolower((string)$local['payment_method']))
            || ((string)($local['checkout_id']??'')!=='' && !hash_equals((string)$local['checkout_id'],$checkoutId))){
            $db->rollback();error_log('[chargily] paid checkout amount/currency/order mismatch');
            return ['ok'=>false,'http_code'=>422,'error'=>'checkout mismatch'];
        }
        if(in_array((string)$local['status'],['payment_received','approved','rejected'],true) && (int)($local['deposit_id']??0)>0){
            $db->commit();
            return ['ok'=>true,'credited'=>false,'duplicate'=>true,'deposit_id'=>(int)$local['deposit_id'],
                'user_id'=>(int)$local['user_id'],'amount_cents'=>(int)$local['credit_amount_cents']];
        }
        if(!in_array((string)$local['status'],['creating','pending'],true)){
            $db->rollback();return ['ok'=>false,'http_code'=>503,'retry'=>true,'error'=>'local intent is not eligible'];
        }
        $uid=(int)$local['user_id'];$cents=(int)$local['credit_amount_cents'];
        if($uid<=0||$cents<100||$cents>100000000) throw new DomainException('مبلغ فاتورة مزود الدفع غير صالح.');
        $method='chargily_cib';$reference='CHARGILY:'.$checkoutId;$proof='chargilypay:'.$checkoutId;
        $idem='wallet-deposit:'.$uid.':'.substr(hash('sha256','chargily:'.$checkoutId),0,32);
        $hash=wallet_reference_hash($reference);
        $priorStmt=$db->prepare("SELECT id,user_id,amount_cents,actual_amount_cents,payment_method,payment_reference,proof_file_id FROM wallet_deposits WHERE idempotency_key=? LIMIT 1 FOR UPDATE");
        if(!$priorStmt)throw new RuntimeException('تعذر فحص طلب الإيداع السابق.');
        $priorStmt->bind_param('s',$idem);
        if(!$priorStmt->execute()){$priorStmt->close();throw new RuntimeException('تعذر فحص طلب الإيداع السابق.');}
        $prior=$priorStmt->get_result()->fetch_assoc() ?: null;$priorStmt->close();
        if($prior){
            if((int)$prior['user_id']!==$uid||(int)$prior['amount_cents']!==$cents||(int)$prior['actual_amount_cents']!==$cents
                ||$prior['payment_method']!==$method||!hash_equals((string)$prior['payment_reference'],$reference)||!hash_equals((string)$prior['proof_file_id'],$proof))
                throw new RuntimeException('تعارض طلب إيداع مزود الدفع المكرر.');
            $depositId=(int)$prior['id'];
        }else{
            $guard=$db->prepare("INSERT IGNORE INTO wallet_deposit_reference_guard(method_key,reference_hash) VALUES(?,?)");
            if(!$guard)throw new RuntimeException('تعذر تأمين مرجع الفاتورة.');
            $guard->bind_param('ss',$method,$hash);
            if(!$guard->execute()||$guard->affected_rows!==1){$guard->close();throw new DomainException('مرجع فاتورة مزود الدفع مستخدم مسبقًا.');}
            $guard->close();
            $ins=$db->prepare("INSERT INTO wallet_deposits(user_id,amount_cents,actual_amount_cents,acknowledged,payment_method,payment_reference,proof_file_id,idempotency_key)
                VALUES(?,?,?,1,?,?,?,?)");
            if(!$ins)throw new RuntimeException('تعذر تجهيز طلب الإيداع.');
            $uidS=(string)$uid;$centsS=(string)$cents;
            $ins->bind_param('sssssss',$uidS,$centsS,$centsS,$method,$reference,$proof,$idem);
            if(!$ins->execute()){$ins->close();throw new RuntimeException('تعذر تسجيل طلب الإيداع.');}
            $depositId=(int)$ins->insert_id;$ins->close();
            $link=$db->prepare("UPDATE wallet_deposit_reference_guard SET deposit_id=? WHERE method_key=? AND reference_hash=?");
            if(!$link)throw new RuntimeException('تعذر ربط مرجع الفاتورة.');
            $link->bind_param('iss',$depositId,$method,$hash);
            if(!$link->execute()||$link->affected_rows!==1){$link->close();throw new RuntimeException('تعذر تثبيت مرجع الفاتورة.');}
            $link->close();
        }
        $paid=(string)($verified['paid_at']??'');$ts=$paid!==''?strtotime($paid):false;$paidAt=$ts!==false?date('Y-m-d H:i:s',$ts):null;
        $up=$db->prepare("UPDATE wallet_chargily_checkouts SET checkout_id=?,status='payment_received',paid_at=COALESCE(?,CURRENT_TIMESTAMP),deposit_id=? WHERE id=? AND status IN ('creating','pending')");
        if(!$up)throw new RuntimeException('تعذر تحديث حالة الفاتورة.');
        $depositS=(string)$depositId;$localS=(string)$local['id'];
        $up->bind_param('ssss',$checkoutId,$paidAt,$depositS,$localS);
        if(!$up->execute()||$up->affected_rows!==1){$up->close();throw new RuntimeException('تعذر تثبيت حالة الدفع المستلمة.');}
        $up->close();$db->commit();
        return ['ok'=>true,'credited'=>false,'duplicate'=>false,'deposit_id'=>$depositId,'user_id'=>$uid,'amount_cents'=>$cents,'checkout_id'=>$checkoutId];
    }catch(Throwable $e){$db->rollback();throw $e;}
}

/** Verify provider signature and remote checkout; record a pending deposit only. */
function wallet_chargily_handle_webhook(mysqli $db, string $rawBody, string $signature): array {
    $secret=trim((string)CHARGLILY_SECRET_KEY);
    if($secret===''||$rawBody===''||strlen($rawBody)>1048576||trim($signature)==='')return ['ok'=>false,'http_code'=>403,'error'=>'invalid webhook envelope'];
    if(!hash_equals(hash_hmac('sha256',$rawBody,$secret),trim($signature)))return ['ok'=>false,'http_code'=>403,'error'=>'invalid webhook signature'];
    $event=json_decode($rawBody,true);
    if(!is_array($event)||!is_string($event['type']??null)||!is_array($event['data']??null))return ['ok'=>false,'http_code'=>400,'error'=>'invalid webhook payload'];
    if($event['type']!=='checkout.paid')return ['ok'=>true,'credited'=>false,'ignored'=>true];
    $checkoutId=trim((string)($event['data']['id']??''));
    if($checkoutId===''||strlen($checkoutId)>80)return ['ok'=>false,'http_code'=>400,'error'=>'missing checkout id'];
    $verified=chargily_verify_checkout($checkoutId);
    if(empty($verified['ok']))return ['ok'=>false,'http_code'=>503,'retry'=>true,'error'=>(string)($verified['error']??'checkout verification failed')];
    if(!hash_equals($checkoutId,(string)($verified['checkout_id']??''))
        ||strtolower((string)($verified['status']??''))!=='paid'||strtoupper((string)($verified['currency']??''))!=='DZD'){
        error_log('[chargily] paid webhook rejected: remote identity/status/currency mismatch');
        return ['ok'=>false,'http_code'=>422,'error'=>'remote checkout mismatch'];
    }
    return wallet_chargily_record_verified_payment($db,$checkoutId,$verified);
}

/** Must be called inside an active transaction. */
function wallet_apply_in_transaction(
    mysqli $db,
    int $userId,
    int $amountCents,
    string $entryType,
    string $idempotencyKey,
    string $sourceType,
    string $sourceRef = '',
    string $note = '',
    ?int $actorId = null
): array {
    if ($userId <= 0 || $amountCents <= 0) {
        throw new InvalidArgumentException('بيانات حركة المحفظة غير صالحة.');
    }
    if (!in_array($entryType, ['credit', 'debit', 'refund', 'adjustment'], true)) {
        throw new InvalidArgumentException('نوع حركة المحفظة غير صالح.');
    }
    if ($idempotencyKey === '' || strlen($idempotencyKey) > 120) {
        throw new InvalidArgumentException('مفتاح منع التكرار غير صالح.');
    }

    $existing = $db->prepare("SELECT user_id, amount_cents, entry_type FROM wallet_ledger WHERE idempotency_key=? LIMIT 1");
    if (!$existing) throw new RuntimeException('تعذر فحص حركة المحفظة.');
    $existing->bind_param('s', $idempotencyKey);
    $existing->execute();
    $prior = $existing->get_result()->fetch_assoc();
    $existing->close();
    if ($prior) {
        if ((int) $prior['user_id'] !== $userId || (int) $prior['amount_cents'] !== $amountCents || $prior['entry_type'] !== $entryType) {
            throw new RuntimeException('تعارض مفتاح عملية مالية مكرر.');
        }
        // A replay reports the live account balance, not the historical
        // balance_after_cents captured when the original entry was written.
        $current = $db->prepare("SELECT balance_cents FROM wallet_accounts WHERE user_id=? FOR UPDATE");
        if (!$current) throw new RuntimeException('تعذر قراءة رصيد المحفظة الحالي.');
        $current->bind_param('s', $userId);
        if (!$current->execute()) throw new RuntimeException('تعذر قراءة رصيد المحفظة الحالي.');
        $currentRow = $current->get_result()->fetch_assoc();
        $current->close();
        if (!$currentRow) throw new RuntimeException('حركة المحفظة موجودة دون حساب رصيد مطابق.');
        return ['duplicate' => true, 'balance_cents' => (int) $currentRow['balance_cents']];
    }

    $create = $db->prepare("INSERT IGNORE INTO wallet_accounts (user_id, balance_cents) VALUES (?, 0)");
    $create->bind_param('s', $userId);
    if (!$create->execute()) throw new RuntimeException('تعذر إنشاء محفظة العميل.');
    $create->close();

    $lock = $db->prepare("SELECT balance_cents FROM wallet_accounts WHERE user_id=? FOR UPDATE");
    $lock->bind_param('s', $userId);
    if (!$lock->execute()) throw new RuntimeException('تعذر قراءة رصيد المحفظة.');
    $row = $lock->get_result()->fetch_assoc();
    $lock->close();
    if (!$row) throw new RuntimeException('محفظة العميل غير موجودة.');

    // Recheck after acquiring the account lock. Another transaction may
    // have inserted this idempotency key while this request waited for the lock.
    $existing = $db->prepare("SELECT user_id, amount_cents, entry_type FROM wallet_ledger WHERE idempotency_key=? LIMIT 1 FOR UPDATE");
    if (!$existing) throw new RuntimeException('تعذر إعادة فحص حركة المحفظة.');
    $existing->bind_param('s', $idempotencyKey);
    if (!$existing->execute()) throw new RuntimeException('تعذر إعادة فحص حركة المحفظة.');
    $prior = $existing->get_result()->fetch_assoc();
    $existing->close();
    if ($prior) {
        if ((int) $prior['user_id'] !== $userId || (int) $prior['amount_cents'] !== $amountCents || $prior['entry_type'] !== $entryType) {
            throw new RuntimeException('تعارض مفتاح عملية مالية مكرر.');
        }
        return ['duplicate' => true, 'balance_cents' => (int) $row['balance_cents']];
    }

    $before = (int) $row['balance_cents'];
    $after = $entryType === 'debit' ? $before - $amountCents : $before + $amountCents;
    if ($after < 0) {
        throw new DomainException('رصيدك بالدولار غير كافٍ لإتمام العملية.');
    }
    if ($after < 0 || $after > PHP_INT_MAX) {
        throw new OverflowException('تجاوز رصيد المحفظة الحد المسموح.');
    }

    $update = $db->prepare("UPDATE wallet_accounts SET balance_cents=? WHERE user_id=?");
    $afterString = (string) $after;
    $userIdString = (string) $userId;
    $update->bind_param('ss', $afterString, $userIdString);
    if (!$update->execute() || $update->affected_rows !== 1) {
        $update->close();
        throw new RuntimeException('تعذر تحديث رصيد المحفظة.');
    }
    $update->close();

    $insert = $db->prepare("INSERT INTO wallet_ledger
        (user_id, entry_type, amount_cents, balance_after_cents, idempotency_key, source_type, source_ref, note, actor_id)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $userIdString = (string) $userId;
    $amountString = (string) $amountCents;
    $afterString = (string) $after;
    $actorString = $actorId === null ? null : (string) $actorId;
    $insert->bind_param('sssssssss', $userIdString, $entryType, $amountString, $afterString, $idempotencyKey, $sourceType, $sourceRef, $note, $actorString);
    if (!$insert->execute()) {
        $insert->close();
        throw new RuntimeException('تعذر تسجيل الحركة المالية.');
    }
    $insert->close();
    return ['duplicate' => false, 'balance_cents' => $after];
}

function wallet_change(
    mysqli $db,
    int $userId,
    int $amountCents,
    string $entryType,
    string $idempotencyKey,
    string $sourceType,
    string $sourceRef = '',
    string $note = '',
    ?int $actorId = null
): array {
    $db->begin_transaction();
    try {
        $result = wallet_apply_in_transaction($db, $userId, $amountCents, $entryType, $idempotencyKey, $sourceType, $sourceRef, $note, $actorId);
        $db->commit();
        return $result;
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

function wallet_total_approved_deposits_cents(mysqli $db, int $userId): int
{
    $stmt = $db->prepare("SELECT COALESCE(SUM(credited_amount_cents),0) AS total FROM wallet_deposits WHERE user_id=? AND status='approved'");
    if (!$stmt) return 0;
    $userIdString = (string) $userId;
    $stmt->bind_param('s', $userIdString);
    if (!$stmt->execute()) { $stmt->close(); return 0; }
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return max(0, (int) ($row['total'] ?? 0));
}

function wallet_total_debits_cents(mysqli $db, int $userId): int
{
    $stmt = $db->prepare("SELECT COALESCE(SUM(amount_cents),0) AS total FROM wallet_ledger WHERE user_id=? AND entry_type='debit'");
    if (!$stmt) return 0;
    $stmt->bind_param('i', $userId);
    if (!$stmt->execute()) { $stmt->close(); return 0; }
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return max(0, (int) ($row['total'] ?? 0));
}

/**
 * Read-only wallet reconciliation. The first ledger row establishes an inferred
 * opening balance; later rows must form an exact balance chain. No writes occur.
 */
function wallet_reconciliation_report(mysqli $db, int $issueLimit = 100): array
{
    $issueLimit = max(1, min(1000, $issueLimit));
    $report = [
        'accounts_checked' => 0,
        'accounts_with_ledger' => 0,
        'ledger_entries_checked' => 0,
        'chain_mismatches' => 0,
        'invalid_ledger_entries' => 0,
        'current_balance_mismatches' => 0,
        'nonzero_accounts_without_ledger' => 0,
        'orphan_ledger_entries' => 0,
        'inferred_opening_balances' => [],
        'issues' => [],
    ];
    $addIssue = static function (array &$report, int $limit, array $issue): void {
        if (count($report['issues']) < $limit) $report['issues'][] = $issue;
    };

    $sql = "SELECT a.user_id, a.balance_cents AS account_balance,
                   l.id AS ledger_id, l.entry_type, l.amount_cents, l.balance_after_cents
            FROM wallet_accounts a
            LEFT JOIN wallet_ledger l ON l.user_id=a.user_id
            ORDER BY a.user_id ASC, l.id ASC";
    $result = $db->query($sql);
    if (!$result) throw new RuntimeException('تعذر قراءة بيانات مطابقة المحفظة.');

    $activeUser = null;
    $accountBalance = 0;
    $lastLedgerBalance = null;
    $previousLedgerId = null;
    $activeHasLedger = false;
    $finishAccount = static function () use (&$report, &$activeUser, &$accountBalance, &$lastLedgerBalance, &$addIssue, $issueLimit): void {
        if ($activeUser === null) return;
        if ($lastLedgerBalance === null) {
            if ($accountBalance !== 0) {
                $report['nonzero_accounts_without_ledger']++;
                $addIssue($report, $issueLimit, [
                    'type' => 'nonzero_account_without_ledger',
                    'user_id' => (int) $activeUser,
                    'account_balance_cents' => $accountBalance,
                ]);
            }
        } elseif ($lastLedgerBalance !== $accountBalance) {
            $report['current_balance_mismatches']++;
            $addIssue($report, $issueLimit, [
                'type' => 'current_balance_mismatch',
                'user_id' => (int) $activeUser,
                'ledger_balance_cents' => $lastLedgerBalance,
                'account_balance_cents' => $accountBalance,
            ]);
        }
    };

    while ($row = $result->fetch_assoc()) {
        $userId = (int) $row['user_id'];
        if ($activeUser === null || $userId !== $activeUser) {
            $finishAccount();
            $activeUser = $userId;
            $accountBalance = (int) $row['account_balance'];
            $lastLedgerBalance = null;
            $previousLedgerId = null;
            $activeHasLedger = false;
            $report['accounts_checked']++;
        }

        if ($row['ledger_id'] === null) continue;
        if (!$activeHasLedger) {
            $activeHasLedger = true;
            $report['accounts_with_ledger']++;
        }
        $report['ledger_entries_checked']++;
        $ledgerId = (int) $row['ledger_id'];
        $entryType = (string) $row['entry_type'];
        $amount = (int) $row['amount_cents'];
        $recordedAfter = (int) $row['balance_after_cents'];

        if (!in_array($entryType, ['credit', 'debit', 'refund', 'adjustment'], true) || $amount <= 0 || $recordedAfter < 0) {
            $report['invalid_ledger_entries']++;
            $addIssue($report, $issueLimit, [
                'type' => 'invalid_ledger_entry',
                'user_id' => $userId,
                'ledger_id' => $ledgerId,
                'entry_type' => $entryType,
                'amount_cents' => $amount,
                'balance_after_cents' => $recordedAfter,
            ]);
            // The recorded balance remains the only available anchor for the next row.
            $lastLedgerBalance = $recordedAfter;
            $previousLedgerId = $ledgerId;
            continue;
        }

        $isDebit = $entryType === 'debit';
        if ($lastLedgerBalance === null) {
            if ($isDebit) {
                if ($amount > PHP_INT_MAX - $recordedAfter) {
                    $report['chain_mismatches']++;
                    $addIssue($report, $issueLimit, [
                        'type' => 'opening_balance_overflow',
                        'user_id' => $userId,
                        'ledger_id' => $ledgerId,
                    ]);
                } else {
                    $openingBalance = $recordedAfter + $amount;
                    if (count($report['inferred_opening_balances']) < $issueLimit) {
                        $report['inferred_opening_balances'][] = [
                            'user_id' => $userId,
                            'balance_cents' => $openingBalance,
                        ];
                    }
                }
            } elseif ($recordedAfter < $amount) {
                $report['chain_mismatches']++;
                $addIssue($report, $issueLimit, [
                    'type' => 'invalid_inferred_opening_balance',
                    'user_id' => $userId,
                    'ledger_id' => $ledgerId,
                    'inferred_opening_balance_cents' => $recordedAfter - $amount,
                ]);
            } else {
                $openingBalance = $recordedAfter - $amount;
                if (count($report['inferred_opening_balances']) < $issueLimit) {
                    $report['inferred_opening_balances'][] = [
                        'user_id' => $userId,
                        'balance_cents' => $openingBalance,
                    ];
                }
            }
        } else {
            $overflow = !$isDebit && $amount > PHP_INT_MAX - $lastLedgerBalance;
            $expected = $isDebit ? $lastLedgerBalance - $amount : ($overflow ? null : $lastLedgerBalance + $amount);
            if ($overflow || $expected !== $recordedAfter) {
                $report['chain_mismatches']++;
                $addIssue($report, $issueLimit, [
                    'type' => $overflow ? 'ledger_balance_overflow' : 'ledger_chain_mismatch',
                    'user_id' => $userId,
                    'ledger_id' => $ledgerId,
                    'previous_ledger_id' => $previousLedgerId,
                    'expected_balance_cents' => $expected,
                    'recorded_balance_cents' => $recordedAfter,
                ]);
            }
        }

        $lastLedgerBalance = $recordedAfter;
        $previousLedgerId = $ledgerId;
    }
    $result->free();
    $finishAccount();

    $orphans = $db->query("SELECT l.id, l.user_id FROM wallet_ledger l
        LEFT JOIN wallet_accounts a ON a.user_id=l.user_id
        WHERE a.user_id IS NULL ORDER BY l.id ASC");
    if (!$orphans) throw new RuntimeException('تعذر فحص الحركات اليتيمة في دفتر المحفظة.');
    while ($row = $orphans->fetch_assoc()) {
        $report['orphan_ledger_entries']++;
        $addIssue($report, $issueLimit, [
            'type' => 'ledger_entry_without_account',
            'user_id' => (int) $row['user_id'],
            'ledger_id' => (int) $row['id'],
        ]);
    }
    $orphans->free();
    $report['inferred_opening_balances_truncated'] = max(
        0,
        $report['accounts_with_ledger'] - count($report['inferred_opening_balances'])
    );
    $report['issues_truncated'] = max(0,
        $report['chain_mismatches'] + $report['invalid_ledger_entries']
        + $report['current_balance_mismatches'] + $report['nonzero_accounts_without_ledger']
        + $report['orphan_ledger_entries'] - count($report['issues']));
    return $report;
}

function wallet_balance(mysqli $db, int $userId): int
{
    $stmt = $db->prepare("SELECT balance_cents FROM wallet_accounts WHERE user_id=? LIMIT 1");
    if (!$stmt) throw new RuntimeException('تعذر قراءة رصيد المحفظة.');
    $userIdString = (string) $userId;
    $stmt->bind_param('s', $userIdString);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? (int) $row['balance_cents'] : 0;
}

/** Create a pending deposit only; this function never credits the wallet. */
function wallet_create_deposit(
    mysqli $db,
    int $userId,
    int $amountCents,
    string $paymentMethod,
    string $paymentReference,
    string $proofFileId,
    string $idempotencyKey,
    int $actualAmountCents = 0,
    bool $acknowledged = false,
    bool $allowDisabledMethod = false,
    int $actualAmountDzd = 0
): int {
    if ($paymentMethod === 'usdt_trc20') {
        // Canonicalize at the persistence boundary so alternate TXID spellings
        // (uppercase or an optional 0x prefix) cannot bypass the single-use guard.
        $paymentReference = tron_usdt_normalize_transaction_id($paymentReference);
    }
    $isLocalDzd = in_array($paymentMethod, ['baridimob', 'ccp'], true);
    $validReference = $paymentMethod === 'ccp' ? trim($paymentReference) === ''
        : ($paymentMethod === 'baridimob' ? (bool) preg_match('/^[0-9]{6,32}$/', $paymentReference)
            : (trim($paymentReference) !== '' && mb_strlen($paymentReference) <= 160));
    if ($userId <= 0 || $amountCents < 100 || $amountCents > 100000000
        || $actualAmountCents < 100 || $actualAmountCents > $amountCents || !$acknowledged
        || !$validReference || (!$isLocalDzd && $actualAmountDzd !== 0)
        || ($isLocalDzd && wallet_dzd_to_usd_cents($actualAmountDzd) !== $actualAmountCents)
        || trim($proofFileId) === '' || mb_strlen($proofFileId) > 255
        || !preg_match('/^[a-z0-9_]{2,32}$/', $paymentMethod)
        || !preg_match('/^wallet-deposit:[0-9]+:[a-f0-9]{32}$/', $idempotencyKey)) {
        throw new InvalidArgumentException('بيانات طلب الإيداع غير صالحة.');
    }
    $db->begin_transaction();
    try {
        $existing = $db->prepare("SELECT id, user_id, amount_cents, actual_amount_cents, actual_amount_dzd, payment_method, payment_reference, proof_file_id, acknowledged FROM wallet_deposits WHERE idempotency_key=? LIMIT 1");
        if (!$existing) throw new RuntimeException('تعذر فحص طلب الإيداع السابق.');
        $existing->bind_param('s', $idempotencyKey);
        $existing->execute();
        $prior = $existing->get_result()->fetch_assoc();
        $existing->close();
        if ($prior) {
            if ((int) $prior['user_id'] !== $userId
                || (int) $prior['amount_cents'] !== $amountCents
                || (int) $prior['actual_amount_cents'] !== $actualAmountCents
                || (int) ($prior['actual_amount_dzd'] ?? 0) !== $actualAmountDzd
                || $prior['payment_method'] !== $paymentMethod
                || !hash_equals((string) $prior['payment_reference'], $paymentReference)
                || !hash_equals((string) $prior['proof_file_id'], $proofFileId)
                || (int) $prior['acknowledged'] !== 1) {
                throw new RuntimeException('تعارض مفتاح طلب إيداع مكرر.');
            }
            $db->commit();
            return (int) $prior['id'];
        }
        $methodCheck = $db->prepare("SELECT enabled,account_info FROM wallet_payment_methods WHERE method_key=? FOR UPDATE");
        if (!$methodCheck) throw new RuntimeException('تعذر التحقق من وسيلة الدفع.');
        $methodCheck->bind_param('s', $paymentMethod);
        $methodCheck->execute();
        $methodRow = $methodCheck->get_result()->fetch_assoc();
        $methodCheck->close();
        if (!$methodRow || (!$allowDisabledMethod
            && ((int) $methodRow['enabled'] !== 1 || trim((string) $methodRow['account_info']) === ''))) {
            throw new DomainException('وسيلة الدفع لم تعد مفعّلة.');
        }
        // A TXID/reference is single-use per payment rail, even when a user
        // starts a fresh deposit flow with a different nonce.
        $referenceHash = '';
        if ($paymentReference !== '') {
            $normalizedReference = mb_strtolower(trim($paymentReference), 'UTF-8');
            $legacyCheck = $db->prepare("SELECT id FROM wallet_deposits WHERE payment_method=? AND LOWER(TRIM(payment_reference))=? LIMIT 1 FOR UPDATE");
            if (!$legacyCheck) throw new RuntimeException('تعذر فحص مرجع التحويل السابق.');
            $legacyCheck->bind_param('ss', $paymentMethod, $normalizedReference);
            $legacyCheck->execute();
            $legacyDuplicate = $legacyCheck->get_result()->fetch_assoc();
            $legacyCheck->close();
            if ($legacyDuplicate) throw new DomainException('رقم العملية مستخدم في طلب شحن سابق.');
            $referenceHash = wallet_reference_hash($paymentReference);
            $guard = $db->prepare("INSERT IGNORE INTO wallet_deposit_reference_guard (method_key, reference_hash) VALUES (?, ?)");
            if (!$guard) throw new RuntimeException('تعذر تأمين مرجع التحويل.');
            $guard->bind_param('ss', $paymentMethod, $referenceHash);
            if (!$guard->execute() || $guard->affected_rows !== 1) {
                $guard->close();
                throw new DomainException('رقم العملية مستخدم في طلب شحن سابق.');
            }
            $guard->close();
        }

        $stmt = $db->prepare("INSERT INTO wallet_deposits
            (user_id, amount_cents, actual_amount_cents, actual_amount_dzd, acknowledged, payment_method, payment_reference, proof_file_id, idempotency_key)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        if (!$stmt) throw new RuntimeException('تعذر تجهيز طلب الإيداع.');
        $userIdString = (string) $userId;
        $amountString = (string) $amountCents;
        $actualAmountString = (string) $actualAmountCents;
        $actualDzdString = (string) $actualAmountDzd;
        $acknowledgedValue = 1;
        $stmt->bind_param('sssssssss', $userIdString, $amountString, $actualAmountString, $actualDzdString, $acknowledgedValue, $paymentMethod, $paymentReference, $proofFileId, $idempotencyKey);
        if (!$stmt->execute()) {
            throw new RuntimeException('تعذر تسجيل طلب الإيداع.');
        }
        $id = (int) $stmt->insert_id;
        $stmt->close();
        if ($referenceHash !== '') {
            $linkGuard = $db->prepare("UPDATE wallet_deposit_reference_guard SET deposit_id=? WHERE method_key=? AND reference_hash=?");
            if (!$linkGuard) throw new RuntimeException('تعذر ربط مرجع التحويل بطلب الشحن.');
            $linkGuard->bind_param('iss', $id, $paymentMethod, $referenceHash);
            if (!$linkGuard->execute() || $linkGuard->affected_rows !== 1) {
                $linkGuard->close();
                throw new RuntimeException('تعذر حفظ مرجع التحويل بصورة آمنة.');
            }
            $linkGuard->close();
        }
        $db->commit();
        return $id;
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

/** Approve exactly once. Approval and wallet credit share one transaction. */
function wallet_approve_deposit(mysqli $db, int $depositId, int $adminId, ?callable $binanceStatusVerifier = null): array
{
    if ($depositId <= 0 || $adminId <= 0) throw new InvalidArgumentException('بيانات الموافقة غير صالحة.');
    $db->begin_transaction();
    try {
        $stmt = $db->prepare("SELECT * FROM wallet_deposits WHERE id=? FOR UPDATE");
        if (!$stmt) throw new RuntimeException('تعذر تجهيز قفل طلب الإيداع.');
        $stmt->bind_param('i', $depositId);
        if (!$stmt->execute()) throw new RuntimeException('تعذر قراءة طلب الإيداع.');
        $deposit = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$deposit) throw new RuntimeException('طلب الإيداع غير موجود.');
        if ($deposit['status'] === 'approved') {
            $db->commit();
            return ['duplicate' => true, 'balance_cents' => wallet_balance($db, (int) $deposit['user_id'])];
        }
        if ($deposit['status'] !== 'pending') throw new DomainException('طلب الإيداع ليس قيد الانتظار.');
        $isLocalDzd = in_array((string) $deposit['payment_method'], ['baridimob', 'ccp'], true);
        $minimumLocalDzd = $isLocalDzd ? wallet_local_exchange_rate() : 0;
        if ((int) ($deposit['acknowledged'] ?? 0) !== 1 || trim((string) ($deposit['proof_file_id'] ?? '')) === ''
            || ($isLocalDzd ? (int) ($deposit['actual_amount_dzd'] ?? 0) < $minimumLocalDzd : (int) ($deposit['actual_amount_cents'] ?? 0) < 100)) {
            throw new DomainException('طلب الإيداع لا يحتوي على إقرار أو مبلغ أو إثبات صالح.');
        }

        // Binance Pay can transition to a refund state after its initial PAY_SUCCESS
        // notification. Re-query the provider while the deposit is locked and fail
        // closed unless the exact linked order is still PAID for the same USDT amount
        // and transaction. Other payment methods keep their existing approval path.
        if ((string) $deposit['payment_method'] === 'binance_pay') {
            $orderStmt = $db->prepare('SELECT merchant_trade_no,user_id,amount_cents,currency,status,transaction_id FROM binance_pay_orders WHERE deposit_id=? FOR UPDATE');
            if (!$orderStmt) throw new RuntimeException('تعذر التحقق من طلب Binance Pay المرتبط.');
            $orderStmt->bind_param('i', $depositId);
            if (!$orderStmt->execute()) throw new RuntimeException('تعذر التحقق من طلب Binance Pay المرتبط.');
            $providerOrder = $orderStmt->get_result()->fetch_assoc();
            $orderStmt->close();
            if (!$providerOrder
                || (int) $providerOrder['user_id'] !== (int) $deposit['user_id']
                || (int) $providerOrder['amount_cents'] !== (int) $deposit['amount_cents']
                || (string) $providerOrder['currency'] !== 'USDT'
                || (string) $providerOrder['status'] !== 'payment_received'
                || trim((string) $providerOrder['transaction_id']) === '') {
                throw new DomainException('طلب Binance Pay غير مطابق أو يحتاج إلى مراجعة يدوية؛ لم تتم إضافة الرصيد.');
            }

            if ($binanceStatusVerifier === null) {
                if (!defined('BINANCE_PAY_API_KEY') || !defined('BINANCE_PAY_SECRET_KEY')
                    || trim((string) BINANCE_PAY_API_KEY) === '' || trim((string) BINANCE_PAY_SECRET_KEY) === '') {
                    throw new DomainException('تعذر إعادة التحقق من Binance Pay؛ لم تتم إضافة الرصيد.');
                }
                $binanceStatusVerifier = static function (string $tradeNo): array {
                    return binance_pay_query_order(
                        (string) BINANCE_PAY_API_KEY,
                        (string) BINANCE_PAY_SECRET_KEY,
                        $tradeNo
                    );
                };
            }

            try {
                $liveOrder = $binanceStatusVerifier((string) $providerOrder['merchant_trade_no']);
            } catch (Throwable $e) {
                throw new DomainException('تعذر التأكد من حالة Binance Pay الحالية؛ أوقفنا الاعتماد دون إضافة الرصيد.');
            }
            if (!is_array($liveOrder)
                || (string) ($liveOrder['merchant_trade_no'] ?? '') !== (string) $providerOrder['merchant_trade_no']
                || (string) ($liveOrder['status'] ?? '') !== 'PAID'
                || (string) ($liveOrder['currency'] ?? '') !== 'USDT'
                || (int) ($liveOrder['amount_cents'] ?? 0) !== (int) $providerOrder['amount_cents']
                || trim((string) ($liveOrder['transaction_id'] ?? '')) === ''
                || !hash_equals((string) $providerOrder['transaction_id'], (string) $liveOrder['transaction_id'])) {
                throw new DomainException('حالة Binance Pay ليست PAID أو تغيّر المبلغ/مرجع المعاملة؛ لم تتم إضافة الرصيد.');
            }
        }

        if ((string) $deposit['payment_method'] === 'chargily_cib') {
            $cs=$db->prepare("SELECT user_id,credit_amount_cents,checkout_id,status FROM wallet_chargily_checkouts WHERE deposit_id=? LIMIT 1 FOR UPDATE");
            if(!$cs)throw new RuntimeException('تعذر التحقق من فاتورة CIB / SATIM.');
            $cs->bind_param('i',$depositId);
            if(!$cs->execute()){$cs->close();throw new RuntimeException('تعذر قراءة فاتورة CIB / SATIM.');}
            $co=$cs->get_result()->fetch_assoc();$cs->close();
            if(!$co||(int)$co['user_id']!==(int)$deposit['user_id']||(int)$co['credit_amount_cents']!==(int)$deposit['actual_amount_cents']
                ||$co['status']!=='payment_received'||!hash_equals('CHARGILY:'.(string)$co['checkout_id'],(string)$deposit['payment_reference']))
                throw new DomainException('فاتورة CIB / SATIM غير متحققة أو غير مطابقة؛ لم تتم إضافة الرصيد.');
        }

        if ((string) $deposit['payment_method'] === 'usdt_trc20') {
            try {
                $txid = tron_usdt_normalize_transaction_id((string) $deposit['payment_reference']);
            } catch (InvalidArgumentException $e) {
                throw new DomainException('طلب TRC20 لا يحتوي على TXID صالح؛ لم تتم إضافة الرصيد.');
            }
            if (trim((string) USDT_TRC20_ADDRESS) === '') {
                throw new DomainException('عنوان استقبال TRC20 غير مضبوط؛ لم تتم إضافة الرصيد.');
            }
            $expectedRecipient = tron_usdt_address_hex20((string) USDT_TRC20_ADDRESS);
            $tronStmt = $db->prepare("SELECT amount_cents,recipient_address FROM tron_usdt_events
                WHERE transaction_id=? AND matched_deposit_id=? AND status='pending_review'
                    AND match_status='matched' LIMIT 1 FOR UPDATE");
            if (!$tronStmt) throw new RuntimeException('تعذر التحقق من تحويل TRC20 قبل الاعتماد.');
            $depositIdForTron = (string) $depositId;
            $tronStmt->bind_param('ss', $txid, $depositIdForTron);
            if (!$tronStmt->execute()) throw new RuntimeException('تعذر قراءة تحويل TRC20 قبل الاعتماد.');
            $tronEvent = $tronStmt->get_result()->fetch_assoc();
            $tronStmt->close();
            if (!$tronEvent
                || (int) $tronEvent['amount_cents'] !== (int) $deposit['actual_amount_cents']
                || !hash_equals($expectedRecipient, strtolower((string) $tronEvent['recipient_address']))) {
                throw new DomainException('لم يتم العثور على تحويل TRC20 مؤكد ومطابق لرقم المعاملة والمبلغ وعنوان الاستقبال؛ لم تتم إضافة الرصيد.');
            }
        }

        $creditedAmountCents = ((int) ($deposit['actual_amount_cents'] ?? 0) > 0
            ? (int) $deposit['actual_amount_cents'] : (int) $deposit['amount_cents']);
        if ($isLocalDzd) {
            // Snapshot the configured exchange rate at approval, then use only that immutable rate.
            $lockedRate = wallet_local_exchange_rate();
            $creditedAmountCents = wallet_dzd_to_usd_cents((int) $deposit['actual_amount_dzd'], $lockedRate);
            $fx = $db->prepare("UPDATE wallet_deposits SET exchange_rate_dzd_per_usd=?, credited_amount_cents=? WHERE id=? AND status='pending'");
            if (!$fx) throw new RuntimeException('تعذر حفظ سعر الصرف المعتمد.');
            $rateString = (string) $lockedRate;
            $creditString = (string) $creditedAmountCents;
            $depositIdString = (string) $depositId;
            $fx->bind_param('sss', $rateString, $creditString, $depositIdString);
            if (!$fx->execute() || $fx->affected_rows !== 1) {
                $fx->close();
                throw new RuntimeException('تعذر تثبيت سعر الصرف لهذا الطلب.');
            }
            $fx->close();
        }
        $credit = wallet_apply_in_transaction(
            $db,
            (int) $deposit['user_id'],
            $creditedAmountCents,
            'credit',
            'deposit:' . $depositId,
            'deposit',
            (string) $depositId,
            'اعتماد إيداع #' . $depositId,
            $adminId
        );
        $update = $db->prepare("UPDATE wallet_deposits SET status='approved', reviewed_by=?, reviewed_at=NOW() WHERE id=? AND status='pending'");
        $adminString = (string) $adminId;
        $depositIdString = (string) $depositId;
        $update->bind_param('ss', $adminString, $depositIdString);
        if (!$update->execute() || $update->affected_rows !== 1) throw new RuntimeException('تعذر اعتماد طلب الإيداع.');
        $update->close();
        if ((string)$deposit['payment_method']==='chargily_cib') {
            $cu=$db->prepare("UPDATE wallet_chargily_checkouts SET status='approved',credited_at=CURRENT_TIMESTAMP WHERE deposit_id=? AND status='payment_received'");
            if(!$cu)throw new RuntimeException('تعذر تثبيت اعتماد فاتورة CIB / SATIM.');
            $cu->bind_param('i',$depositId);
            if(!$cu->execute()||$cu->affected_rows!==1){$cu->close();throw new RuntimeException('تعذر تثبيت اعتماد فاتورة CIB / SATIM.');}
            $cu->close();
        }
        $db->commit();
        return $credit;
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

function wallet_recent_deposits(mysqli $db, string $status = 'pending', int $limit = 20): array
{
    if (!in_array($status, ['pending', 'approved', 'rejected', 'all'], true)) {
        throw new InvalidArgumentException('حالة طلبات الإيداع غير صالحة.');
    }
    $limit = max(1, min(100, $limit));
    if ($status === 'all') {
        $result = $db->query("SELECT id, user_id, amount_cents, actual_amount_cents, actual_amount_dzd, exchange_rate_dzd_per_usd, credited_amount_cents, payment_method, payment_reference, proof_file_id, status, created_at FROM wallet_deposits ORDER BY id DESC LIMIT " . $limit);
    } else {
        $stmt = $db->prepare("SELECT id, user_id, amount_cents, actual_amount_cents, actual_amount_dzd, exchange_rate_dzd_per_usd, credited_amount_cents, payment_method, payment_reference, proof_file_id, status, created_at FROM wallet_deposits WHERE status=? ORDER BY id DESC LIMIT " . $limit);
        $stmt->bind_param('s', $status);
        $stmt->execute();
        $result = $stmt->get_result();
    }
    if (!$result) throw new RuntimeException('تعذر جلب طلبات الإيداع.');
    $rows = [];
    while ($row = $result->fetch_assoc()) $rows[] = $row;
    if (isset($stmt)) $stmt->close();
    return $rows;
}

/**
 * Return Binance Pay provider orders that were frozen for manual review.
 * This is an administrative visibility queue only; it never changes balances.
 */
function wallet_binance_review_orders(mysqli $db, int $limit = 20): array
{
    // Binance tables are initialized lazily on the first checkout. The admin
    // panel must remain usable before any customer has created a Binance order.
    $table = $db->query("SHOW TABLES LIKE 'binance_pay_orders'");
    if (!$table || $table->num_rows === 0) return [];

    $limit = max(1, min(100, $limit));
    $sql = "SELECT b.merchant_trade_no,b.user_id,b.amount_cents,b.currency,b.transaction_id,
                b.deposit_id,b.updated_at,d.status AS deposit_status
            FROM binance_pay_orders b
            LEFT JOIN wallet_deposits d ON d.id=b.deposit_id
            WHERE b.status='review_required'
            ORDER BY b.updated_at DESC
            LIMIT " . $limit;
    $result = $db->query($sql);
    if (!$result) throw new RuntimeException('تعذر جلب طلبات Binance Pay التي تحتاج إلى مراجعة.');
    $rows = [];
    while ($row = $result->fetch_assoc()) $rows[] = $row;
    return $rows;
}

function wallet_get_deposit(mysqli $db, int $depositId): ?array
{
    if ($depositId <= 0) return null;
    $stmt = $db->prepare("SELECT * FROM wallet_deposits WHERE id=? LIMIT 1");
    if (!$stmt) throw new RuntimeException('تعذر جلب طلب الإيداع.');
    $stmt->bind_param('i', $depositId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

function wallet_user_deposits(mysqli $db, int $userId, int $limit = 20): array
{
    if ($userId <= 0) return [];
    $limit = max(1, min(100, $limit));
    $stmt = $db->prepare("SELECT id,user_id,amount_cents,actual_amount_cents,actual_amount_dzd,exchange_rate_dzd_per_usd,credited_amount_cents,payment_method,payment_reference,status,created_at FROM wallet_deposits WHERE user_id=? ORDER BY id DESC LIMIT " . $limit);
    if (!$stmt) throw new RuntimeException('تعذر جلب طلبات الشحن.');
    $id = (string) $userId;
    $stmt->bind_param('s', $id);
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = [];
    while ($row = $result->fetch_assoc()) $rows[] = $row;
    $stmt->close();
    return $rows;
}

/** Return a stable customer-facing deposit status in the selected language. */
function wallet_deposit_status_label(string $status, ?string $language = null): string
{
    $language = strtolower((string) ($language ?? ($GLOBALS['ACTIVE_USER_LANG'] ?? (defined('USER_LANG') ? USER_LANG : 'ar'))));
    $labels = [
        'ar' => [
            'pending' => 'قيد المراجعة',
            'approved' => 'تمت الموافقة',
            'rejected' => 'مرفوض',
        ],
        'en' => [
            'pending' => 'Pending review',
            'approved' => 'Approved',
            'rejected' => 'Rejected',
        ],
    ];
    $language = $language === 'en' ? 'en' : 'ar';
    return $labels[$language][strtolower(trim($status))] ?? ($language === 'en' ? 'Unknown status' : 'حالة غير معروفة');
}

function wallet_recent_ledger(mysqli $db, int $userId, int $limit = 20): array
{
    if ($userId <= 0) return [];
    $limit = max(1, min(100, $limit));
    $stmt = $db->prepare("SELECT entry_type, amount_cents, balance_after_cents, source_type, source_ref, note, created_at FROM wallet_ledger WHERE user_id=? ORDER BY id DESC LIMIT " . $limit);
    if (!$stmt) throw new RuntimeException('تعذر جلب سجل المحفظة.');
    $userIdString = (string) $userId;
    $stmt->bind_param('s', $userIdString);
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = [];
    while ($row = $result->fetch_assoc()) $rows[] = $row;
    $stmt->close();
    return $rows;
}

/**
 * Atomically refund a USD-funded store order exactly once.
 * The order status lock and wallet ledger credit share one DB transaction.
 */
function wallet_refund_store_order(mysqli $db, int $orderId, int $actorId = 0, string $reason = ''): array
{
    if ($orderId <= 0) throw new InvalidArgumentException('رقم الطلب غير صالح.');
    $db->begin_transaction();
    try {
        $stmt = $db->prepare("SELECT id, user_id, amount_usd_cents, wallet_ledger_key, status FROM store_orders WHERE id=? FOR UPDATE");
        if (!$stmt) throw new RuntimeException('تعذر قفل الطلب للاسترجاع.');
        $stmt->bind_param('i', $orderId);
        if (!$stmt->execute()) throw new RuntimeException('تعذر قراءة الطلب للاسترجاع.');
        $order = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$order) throw new RuntimeException('الطلب غير موجود.');
        if (in_array((string) $order['status'], ['refunded', 'completed'], true)) {
            $db->commit();
            return ['duplicate' => true, 'balance_cents' => wallet_balance($db, (int) $order['user_id'])];
        }
        $amount = (int) $order['amount_usd_cents'];
        $ledgerKey = (string) ($order['wallet_ledger_key'] ?? '');
        if ($amount <= 0 || $ledgerKey === '') {
            throw new DomainException('لا يمكن استرجاع طلب لا يملك خصمًا موثقًا من محفظة الدولار.');
        }
        $debitStmt = $db->prepare("SELECT user_id, entry_type, amount_cents FROM wallet_ledger WHERE idempotency_key=? FOR UPDATE");
        if (!$debitStmt) throw new RuntimeException('تعذر التحقق من حركة خصم الطلب.');
        $debitStmt->bind_param('s', $ledgerKey);
        if (!$debitStmt->execute()) throw new RuntimeException('تعذر قراءة حركة خصم الطلب.');
        $debit = $debitStmt->get_result()->fetch_assoc();
        $debitStmt->close();
        if (!$debit
            || (int) $debit['user_id'] !== (int) $order['user_id']
            || (string) $debit['entry_type'] !== 'debit'
            || (int) $debit['amount_cents'] !== $amount) {
            throw new DomainException('حركة خصم الطلب غير مطابقة؛ أوقفنا الاسترجاع للمراجعة اليدوية.');
        }
        $credit = wallet_apply_in_transaction(
            $db,
            (int) $order['user_id'],
            $amount,
            'refund',
            'store-order-refund:' . $orderId,
            'store_order_refund',
            (string) $orderId,
            mb_substr($reason, 0, 200),
            $actorId > 0 ? $actorId : null
        );
        $update = $db->prepare("UPDATE store_orders SET status='refunded', note=? WHERE id=? AND status NOT IN ('refunded','completed')");
        if (!$update) throw new RuntimeException('تعذر تحديث حالة الطلب بعد الاسترجاع.');
        $reason = mb_substr($reason, 0, 250);
        $update->bind_param('si', $reason, $orderId);
        if (!$update->execute() || $update->affected_rows !== 1) {
            $update->close();
            throw new RuntimeException('تعذر تثبيت استرجاع الطلب.');
        }
        $update->close();
        $db->commit();
        return $credit;
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

function wallet_reject_deposit(mysqli $db, int $depositId, int $adminId): void
{
    if ($depositId <= 0 || $adminId <= 0) throw new InvalidArgumentException('بيانات رفض الإيداع غير صالحة.');
    $db->begin_transaction();
    try {
        $stmt = $db->prepare("UPDATE wallet_deposits SET status='rejected', reviewed_by=?, reviewed_at=NOW() WHERE id=? AND status='pending'");
        if (!$stmt) throw new RuntimeException('تعذر تجهيز رفض طلب الإيداع.');
        $adminString = (string) $adminId;
        $depositIdString = (string) $depositId;
        $stmt->bind_param('ss', $adminString, $depositIdString);
        if (!$stmt->execute() || $stmt->affected_rows !== 1) throw new DomainException('طلب الإيداع غير موجود أو تمت مراجعته مسبقاً.');
        $stmt->close();
        $cu=$db->prepare("UPDATE wallet_chargily_checkouts c JOIN wallet_deposits d ON d.id=c.deposit_id
            SET c.status='rejected' WHERE d.id=? AND d.payment_method='chargily_cib' AND c.status='payment_received'");
        if(!$cu)throw new RuntimeException('تعذر تحديث حالة فاتورة CIB / SATIM.');
        $cu->bind_param('i',$depositId);
        if(!$cu->execute()){$cu->close();throw new RuntimeException('تعذر تحديث حالة فاتورة CIB / SATIM.');}
        $cu->close();
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}


function wallet_payment_methods(mysqli $db, bool $enabledOnly = true): array
{
    $sql = "SELECT method_key,label,account_info,instructions,enabled FROM wallet_payment_methods"
        . ($enabledOnly ? " WHERE enabled=1 AND account_info<>''" : "")
        . " ORDER BY label";
    $result = $db->query($sql);
    if (!$result) throw new RuntimeException('تعذر جلب وسائل الدفع.');
    $rows = [];
    while ($row = $result->fetch_assoc()) {
        if ($enabledOnly && $row['method_key'] === 'binance_pay' && !wallet_binance_is_configured()) {
            continue;
        }
        $rows[] = $row;
    }
    return $rows;
}

function wallet_is_admin(mysqli $db, int $userId): bool
{
    if ($userId <= 0) return false;
    if (defined('OWNER_ID') && (string) OWNER_ID === (string) $userId) return true;
    if (function_exists('store_is_admin')) {
        try { return store_is_admin($db, $userId); } catch (Throwable $e) { /* fallback */ }
    }
    $stmt = $db->prepare("SELECT user_id FROM admins WHERE user_id=? LIMIT 1");
    if (!$stmt) return false;
    $id = (string) $userId;
    $stmt->bind_param('s', $id);
    $stmt->execute();
    $found = (bool) $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $found;
}

function wallet_admin_ids(mysqli $db): array
{
    $ids = [];
    if (defined('OWNER_ID') && (int) OWNER_ID > 0) $ids[] = (int) OWNER_ID;
    $owner = $GLOBALS['joo'] ?? null;
    if (is_scalar($owner) && (int) $owner > 0) $ids[] = (int) $owner;
    try {
        $result = $db->query("SELECT user_id FROM admins");
        if ($result) while ($row = $result->fetch_assoc()) {
            $id = (int) $row['user_id'];
            if ($id > 0 && !in_array($id, $ids, true)) $ids[] = $id;
        }
    } catch (Throwable $e) { /* the owner remains a notification target */ }
    return array_values(array_unique($ids));
}

function wallet_ui_language(): string
{
    $language = strtolower((string) ($GLOBALS['ACTIVE_USER_LANG'] ?? (defined('USER_LANG') ? USER_LANG : 'ar')));
    return $language === 'en' ? 'en' : 'ar';
}

/** Resolve the saved language of the wallet owner, not the reviewing admin. */
function wallet_ui_language_for_user(int $userId): string
{
    $language = 'ar';
    if ($userId > 0 && isset($GLOBALS['rshq']) && is_array($GLOBALS['rshq'])
        && function_exists('getUserLanguage')) {
        $language = (string) getUserLanguage($GLOBALS['rshq'], $userId);
    } elseif ($userId > 0 && isset($GLOBALS['rshq']['user_languages'][$userId])) {
        $language = (string) $GLOBALS['rshq']['user_languages'][$userId];
    }
    return strtolower($language) === 'en' ? 'en' : 'ar';
}

function wallet_ui_text(string $key, ?string $language = null): string
{
    $language = $language ?? wallet_ui_language();
    $translations = [
        'ar' => [
            'main_menu' => '🔙 القائمة الرئيسية',
            'choose_payment' => '💳 <b>المحفظة</b>\n\n💰 الرصيد: <b>{balance}</b>\nحدود الشحن: <b>$0.1 — $100</b>\n\nاختر طريقة ⬇️',
            'custom_amount' => '👛 مبلغ مخصص',
            'cancel' => '❌ إلغاء',
            'ccp_title' => '🫥 <b>الشحن بـ CCP / BaridiMob</b>\n<blockquote>بالدينار · مع الدعم مباشرة</blockquote>\n1️⃣ ابعث المبلغ للإدارة\n2️⃣ تستلم بيانات الحساب وتحوّل\n3️⃣ تستلم كود الشحن وتكتبه هنا لإضافة الرصيد\n\n🛡 الشحن يتمّ عبر الإدارة فقط.',
            'ccp_admin' => '💬 الدفع عبر الإدارة',
            'back' => '⬅️ رجوع',
            'payment_details' => 'وسيلة الدفع: <b>{method}</b>',
            'payment_amount_dzd' => '\\n<blockquote>أرسل مبلغ الشحن بالدينار الجزائري (دج)، مثال: <code>1000</code>.</blockquote>',
            'payment_amount_usd' => '\\n\\nأرسل المبلغ المطلوب بالدولار، مثال: <code>10.00</code>.',
            'payment_amount_local' => '\\nسعر الصرف: <b>{rate} دج = 1 USD</b>. أرسل المبلغ الذي حوّلته بالدينار (مضاعفات 5 دج، والحد الأدنى {rate} دج).',
            'custom_dzd_prompt' => '👛 <b>مبلغ مخصص</b>\\n\\n<blockquote>أرسل المبلغ بالدينار الجزائري (دج).</blockquote>',
            'start_again' => 'ابدأ اختيار وسيلة الدفع من جديد.',
            'method_unavailable' => 'وسيلة الدفع هذه غير متاحة حاليًا. اختر وسيلة أخرى.',
            'binance_unconfigured' => 'خدمة Binance Pay غير مهيأة بالكامل حاليًا.',
            'binance_config_required' => 'Binance Pay غير مهيأ: يلزم ضبط إعدادات التاجر ورابط webhook الآمن في Railway.',
            'card_unavailable' => 'تعذر تفعيل الدفع الإلكتروني حاليًا. يرجى التواصل مع الإدارة.',
            'local_unavailable' => 'وسائل الدفع المحلية غير متاحة مؤقتًا بسبب عدم ضبط سعر الصرف في إعدادات النظام.',
            'amount_invalid_usd' => 'أرسل مبلغًا صالحًا بالدولار، مثال: 10.00 (الحد الأقصى 1,000,000 دولار).',
            'amount_invalid_local' => 'أرسل مبلغًا صحيحًا بالدينار دون كسور، مثال: 2500.',
            'amount_local_min' => 'المبلغ غير صالح. الحد الأدنى {rate} دج، ويجب أن يكون من مضاعفات 5 دج.',
            'amount_invalid_dzd' => 'المبلغ غير صالح للشحن بالدولار. الحد الأدنى هو {rate}، ويجب أن يقبل التحويل الدقيق إلى سنتيمات الدولار. لم يتم إنشاء أي فاتورة.',
            'amount_over_limit' => 'المبلغ يتجاوز الحد المسموح. لم يتم إنشاء أي فاتورة.',
            'actual_amount_prompt' => 'أرسل المبلغ الذي حوّلته فعليًا بالدولار (مثال: 10.00).',
            'actual_amount_exceeds' => 'المبلغ المحوّل لا يمكن أن يتجاوز المبلغ المطلوب. أرسل المبلغ الصحيح أو ألغِ الطلب وابدأ من جديد.',
            'reference_prompt' => 'أرسل رقم العملية أو TXID الخاص بالتحويل.',
            'txid_prompt' => 'أرسل TXID معاملة TRON (64 خانة hex). يمكنك إرسال المعرّف مع أو دون 0x.',
            'baridi_reference_prompt' => 'أرسل رقم عملية BaridiMob الرقمي كما هو، مع الحفاظ على الأصفار في بدايته.',
            'ccp_proof_prompt' => 'أرسل صورة إيصال CCP. لا نطلب رقم عملية لـ CCP.',
            'baridi_reference_invalid' => 'مرجع BaridiMob يجب أن يحتوي على أرقام فقط، مع الحفاظ على الأصفار الأولى.',
            'ccp_no_reference' => 'CCP لا يحتاج إلى رقم عملية. أرسل صورة الإيصال مباشرة.',
            'reference_invalid' => 'أرسل مرجع تحويل صالحًا لا يتجاوز 160 حرفًا.',
            'txid_invalid' => 'TXID غير صالح. أرسل معرّف معاملة TRON المكوّن من 64 خانة hex، ويمكنك نسخه مع أو دون 0x.',
            'proof_prompt' => 'أرسل صورة واضحة لإثبات التحويل.',
            'proof_as_photo' => 'أرسل صورة الإيصال كصورة، أو اكتب /cancel للإلغاء.',
            'proof_image_error' => 'تعذر قراءة الصورة. أعد إرسالها.',
            'review_title' => 'راجع بيانات طلب الشحن:',
            'review_transferred' => 'المبلغ المحوّل:',
            'review_expected' => 'الرصيد المتوقع:',
            'review_reference' => 'المرجع:',
            'review_ccp_not_required' => 'غير مطلوب لـ CCP',
            'acknowledge' => '☑️ أقر بصحة البيانات وأوافق على المراجعة',
            'deposit_registered' => '✅ تم تسجيل طلب الشحن #{id}.',
            'deposit_requested' => 'المبلغ المطلوب:',
            'deposit_admin_review' => 'سيتم تثبيت سعر الصرف وإضافة الرصيد بعد مراجعة الإدارة.',
            'deposit_customer_approved' => '✅ تمت الموافقة على طلب الشحن #{id}. تمت إضافة {amount} إلى محفظتك. رصيدك الحالي: {balance}',
            'deposit_customer_rejected' => '❌ تم رفض طلب الشحن #{id}. إذا كنت تعتقد أن هناك خطأ، تواصل مع الدعم: @T4J_3R.',
            'admin_approved_notified' => '✅ تم اعتماد طلب الشحن #{id} وإضافة الرصيد مرة واحدة، وتم إشعار العميل.',
            'admin_approved_notify_failed' => '✅ تم اعتماد طلب الشحن #{id} وإضافة الرصيد مرة واحدة، لكن تعذر إرسال إشعار Telegram للعميل. يرجى إبلاغه يدويًا.',
            'admin_approved_duplicate' => 'هذا الطلب معتمد سابقًا. لم تتم إضافة أي رصيد جديد.',
            'admin_rejected_notified' => 'تم رفض طلب الشحن #{id} وتم إشعار العميل.',
            'admin_rejected_notify_failed' => 'تم رفض طلب الشحن #{id}، لكن تعذر إرسال إشعار Telegram للعميل. يرجى إبلاغه يدويًا.',
            'admin_callback_approved' => 'تمت مراجعة طلب الشحن واعتماده.',
            'admin_callback_rejected' => 'تم رفض طلب الشحن.',
            'admin_final_approved' => 'تم اعتماد هذا الطلب بالفعل؛ لم تتم إضافة رصيد جديد من هذه المحاولة.',
            'admin_final_rejected' => 'تم رفض هذا الطلب بالفعل؛ لا يمكن تغيير حالته.',
            'admin_action_failed' => 'تعذر تنفيذ الإجراء. تحقق من حالة الطلب قبل إعادة المحاولة.',
            'admin_new_deposit_title' => '💵 <b>طلب شحن جديد #{id}</b>',
            'admin_user' => 'المستخدم:',
            'admin_method' => 'وسيلة الدفع:',
            'admin_requested_amount' => 'المبلغ المطلوب:',
            'admin_local_amount' => 'المبلغ بالدينار:',
            'admin_fx_rate' => 'سعر الصرف المتوقع عند الاعتماد:',
            'admin_estimated_balance' => 'الرصيد التقديري:',
            'admin_fx_unavailable' => 'غير قابل للتحويل بدقة بالسعر الحالي',
            'admin_transferred_amount' => 'المبلغ المحوّل:',
            'admin_reference' => 'المرجع:',
            'admin_ccp_reference' => 'غير مطلوب (CCP)',
            'admin_acknowledged' => 'تم',
            'admin_ack_missing' => 'غير موجود',
            'admin_approve_button' => '✅ اعتماد وإضافة المبلغ المحوّل',
            'admin_reject_button' => '❌ رفض الطلب',
            'admin_proof_caption' => 'إثبات تحويل طلب الشحن #{id}',
            'admin_settings_title' => '⚙️ <b>إدارة محفظة الدولار</b>',
            'admin_settings_description' => 'فعّل أو عطّل وسيلة الدفع. بيانات الاستلام للقراءة فقط وتُدار من متغيرات Railway.',
            'admin_enabled' => '🟢 مفعّلة',
            'admin_disabled' => '⚪ معطّلة',
            'admin_refresh_pending' => '🔄 تحديث طلبات الشحن المعلّقة',
            'admin_wallet_home' => '🔙 المحفظة',
            'admin_binance_review_title' => '⚠️ <b>طلبات Binance Pay تحتاج إلى مراجعة يدوية</b>',
            'admin_binance_review_description' => 'لم يتم تنفيذ أي خصم أو إضافة تلقائية. راجع حالة الاسترداد والدفتر المالي قبل التسوية.',
            'admin_provider_order' => 'طلب المزود:',
            'admin_original_amount' => 'المبلغ الأصلي:',
            'admin_transaction_id' => 'رقم المعاملة:',
            'admin_deposit_id' => 'طلب الشحن:',
            'admin_deposit_status' => 'حالة الإيداع:',
            'admin_unlinked' => 'غير مرتبط',
            'admin_tron_review_title' => '🔎 <b>تحويلات USDT TRC-20 المطابقة للإيصال أو المعزولة للمراجعة</b>',
            'admin_tron_review_description' => 'لا يوجد اعتماد أو إضافة رصيد من هذه القائمة؛ طابق التحويل مع طلب العميل وراجع المعاملة يدوياً.',
            'admin_tron_pending' => 'إيصال موثّق — بانتظار المراجعة',
            'admin_tron_quarantined' => 'تعارض في الإيصال — معزول للمراجعة',
            'admin_match_matched' => 'مرتبط بطلب شحن محدد',
            'admin_match_unmatched' => 'لم يُربط بطلب شحن بعد',
            'admin_match_amount_mismatch' => 'اختلاف في المبلغ',
            'admin_match_ambiguous' => 'معاملة ملتبسة — أكثر من حدث',
            'admin_match_deposit_closed' => 'طلب الشحن مغلق أو مرفوض',
            'admin_match_receipt_mismatch' => 'الإيصال لا يطابق الحدث',
            'admin_txid' => 'TXID:',
            'admin_contract' => 'عقد USDT:',
            'admin_event_index' => 'فهرس الحدث:',
            'admin_sender' => 'المرسل:',
            'admin_recipient' => 'المستلم:',
            'admin_amount' => 'المبلغ:',
            'admin_match_status' => 'حالة المطابقة:',
            'admin_linked_deposit' => 'طلب الإيداع المرتبط:',
            'admin_date' => 'التاريخ:',
            'admin_no_pending' => 'لا توجد طلبات شحن معلّقة حاليًا.',
            'admin_pending_title' => 'طلب الشحن #{id} · المستخدم {user}',
            'admin_amount_transferred' => 'المحوّل:',
            'admin_payment_method' => 'الوسيلة:',
            'admin_receipt_caption' => 'إثبات طلب الشحن #{id}',
            'admin_access_only' => '⛔ هذا القسم للإدارة فقط.',
            'admin_action_only' => '⛔ هذا الإجراء مخصص للإدارة فقط.',
            'admin_deposit_not_found' => 'طلب الشحن غير موجود.',
            'admin_already_approved' => 'تم اعتماد هذا الطلب مسبقًا؛ لم تتم إضافة رصيد جديد.',
            'admin_already_rejected' => 'هذا الطلب مرفوض مسبقًا ولا يمكن اعتماده أو رفضه مرة أخرى.',
            'admin_not_pending' => 'حالة هذا الطلب لم تعد معلّقة.',
            'admin_method_account_missing' => 'لا يمكن تفعيل الوسيلة قبل ضبط بيانات الاستلام في Railway Variables.',
            'admin_binance_config_missing' => 'لا يمكن تفعيل Binance Pay قبل ضبط مفاتيح API ورابط HTTPS للـ webhook في Railway Variables.',
            'admin_method_update_failed' => 'تعذر تحديث وسيلة الدفع. حاول مجددًا.',
            'deposit_created_failed' => '⚠️ تعذر تسجيل طلب الشحن. لم تتم إضافة أي رصيد؛ أعد المحاولة من زر الإقرار.',
            'deposit_session_expired' => 'انتهت جلسة طلب الشحن. ابدأ من جديد.',
            'deposit_cancelled' => 'تم إلغاء طلب الشحن.',
            'binance_open_button' => '💳 فتح الدفع الآمن عبر Binance Pay',
            'binance_status_button' => '🔄 تحقّق من حالة الدفع',
            'binance_ready' => 'تم تجهيز طلب الدفع بالدولار عبر Binance Pay.\\nرقم الطلب: <code>{trade}</code>\\nبعد إتمام الدفع، اضغط «تحقّق من حالة الدفع». لا تنشئ طلبًا جديدًا إذا تأخر الرد.',
            'binance_pending' => 'لم تؤكد Binance Pay اكتمال الدفع بعد. الحالة الحالية: {status}',
            'binance_closed' => 'تم إغلاق طلب Binance Pay دون دفع. يمكنك بدء طلب شحن جديد.',
            'binance_review' => 'وصلت نتيجة دفع تحتاج إلى مراجعة يدوية بسبب عدم تطابق بيانات الطلب. لم يتم إنشاء رصيد.',
            'binance_link_mismatch' => 'تعذر مطابقة الدفع مع الطلب المحلي. تم إيقاف الإضافة للمراجعة اليدوية.',
            'binance_deposit_pending' => '✅ تم التحقق من الدفع بنجاح وتسجيل طلب شحن معلّق للإدارة (#{id}).\\nالمبلغ: {amount}\\nسيُضاف الرصيد بعد اعتماد الإدارة فقط.',
            'binance_deposit_duplicate' => 'تم تسجيل الدفع سابقًا وربطه بطلب الشحن #{id}. لا يلزم إنشاء طلب آخر؛ الرصيد ينتظر اعتماد الإدارة.',
            'binance_check_failed' => 'تعذر التحقق من الدفع الآن. لم تتم إضافة أي رصيد. أعد المحاولة من زر التحقق في الطلب نفسه.',
            'binance_conflict' => 'توجد نتيجة متعارضة بين حالة الطلب وإشعار الدفع. أوقفنا الإجراء وأحلنا الطلب للمراجعة اليدوية.',
            'binance_not_found' => 'طلب الدفع غير موجود أو لا يخص حسابك.',
            'binance_create_failed' => 'تعذر إنشاء طلب Binance Pay لأن إعدادات التاجر أو رابط HTTPS للـ webhook غير مكتملة. لم ننشئ طلبًا جديدًا.',
            'binance_disabled' => 'تم إيقاف Binance Pay من الإدارة قبل إنشاء الطلب. اختر وسيلة دفع متاحة.',
            'binance_keep_order' => 'تعذر تأكيد إنشاء رابط الدفع. احتفظنا برقم الطلب نفسه لتجنب التكرار؛ استخدم زر التحقق أو تواصل مع الإدارة إذا لم يظهر رابط الدفع.',
            'binance_existing' => 'لديك طلب Binance Pay قائم. استخدم أزرار فتح الدفع أو التحقق في الرسالة السابقة.',
            'binance_cancel_blocked' => 'لديك طلب Binance Pay قائم. تحقّق من حالته أولاً؛ لا تنشئ طلبًا جديدًا لنفس عملية الدفع.',
            'cib_invoice_created' => '✅ <b>تم إنشاء طلب الدفع بنجاح</b>\\nالمبلغ: <b>{dzd}</b> (الرصيد المتوقع: {usd} USD)\\nطريقة الدفع: <b>{method}</b>\\nالمرجع: <code>{order}</code>\\n\\nاضغط زر الدفع لإكمال العملية. بعد تأكيد الدفع سيُرسل طلبك إلى الإدارة للمراجعة، ولن يضاف الرصيد إلا بعد الموافقة.',
            'cib_pay_button' => '💳 إتمام الدفع',
            'cib_cancel' => '❌ إلغاء',
            'cib_invoice_failed' => 'تعذر إنشاء رابط الدفع حاليًا. جرب لاحقًا أو تواصل مع الإدارة.',
            'cib_invoice_link_error' => 'تم تجهيز الفاتورة لكن تعذر ربطها بطلب محفظتك بأمان. لا تكمل الدفع؛ تواصل مع الإدارة.',
            'cib_pending' => '⏳ طلب الدفع ما زال قيد الانتظار. افتح زر الدفع لإكمال العملية. بعد التأكيد ستتم مراجعة الإيداع من الإدارة قبل إضافة الرصيد.',
            'cib_deposit_pending' => '✅ تم التحقق من الدفع وتسجيل طلب الشحن #{id} للمراجعة الإدارية.\\nالمبلغ: {amount}\\nسيُضاف الرصيد بعد موافقة الإدارة فقط.',
            'cib_proof_review' => 'راجع بيانات طلب الدفع:\\nالوسيلة: <b>{method}</b>\\nالمبلغ: <b>{dzd}</b> (تقريباً {usd} USD)\\nرقم الفاتورة: <code>{invoice}</code>\\n\\nاضغط الإقرار لإرسال الطلب للمراجعة. لن يضاف الرصيد قبل اعتماد الإدارة.',
            'generic_review' => 'اضغط زر الإقرار في رسالة مراجعة البيانات لإرسال طلبك.',
            'cancel_blocked_binance' => 'طلب Binance Pay تم إنشاؤه أو قد يكون قيد الإنشاء. استخدم زر التحقق أولاً ولا تبدأ طلبًا جديدًا.',
            'binance_not_paid_yet' => 'لم تؤكد Binance Pay اكتمال الدفع بعد. الحالة الحالية: {status}',
            'profile_phone_step' => '<b>أنشئ دفعك</b>\\n\\n<b>الخطوة 1 من 3 · رقم الهاتف</b>\\nاضغط على زر مشاركة رقم الهاتف أدناه لاستخدام الرقم المرتبط بحسابك على Telegram.',
            'profile_email_step' => '<b>أنشئ دفعك</b>\\n\\n<b>الخطوة 2 من 3 · البريد الإلكتروني</b>\\nأرسل عنوان بريدك الإلكتروني، مثل you@example.com.',
            'profile_name_step' => '<b>أنشئ دفعك</b>\\n\\n<b>الخطوة 3 من 3 · الاسم الكامل</b>\\nأرسل الاسم الذي سيظهر في الفاتورة. يمكنك استخدام لغتك.',
            'profile_phone_invalid' => 'رقم الهاتف المشارك غير صالح. حاول مشاركة الرقم مجددًا.',
            'profile_phone_wrong_user' => 'يجب مشاركة رقم هاتف حسابك أنت، وليس جهة اتصال أخرى.',
            'profile_phone_share' => 'اضغط زر «مشاركة رقم الهاتف» لإرسال الرقم المرتبط بحساب Telegram.',
            'profile_email_invalid' => 'البريد الإلكتروني غير صالح. أعد إرساله بصيغة صحيحة مثل you@example.com.',
            'profile_name_invalid' => 'الاسم غير صالح. أرسل اسمًا من حرفين إلى 120 حرفًا.',
            'profile_save_failed' => 'تعذر حفظ بيانات الدفع الآن. لم يتم إنشاء أي فاتورة. حاول لاحقًا.',
            'profile_saved' => '<b>✅ تم حفظ بيانات الفوترة بنجاح</b>\\nلن نطلب منك إدخالها مرة أخرى.\\n\\n💳 <b>اختر مبلغ الشحن بالدينار الجزائري (دج)</b>',
            'profile_cancelled' => 'تم إلغاء تسجيل بيانات الدفع.',
            'profile_back' => 'تم الرجوع. اختر وسيلة الدفع من المحفظة مجددًا.',
            'cib_exchange_unavailable' => 'تعذر التحقق من سعر الصرف حاليًا. لم يتم إنشاء أي فاتورة؛ حاول لاحقًا أو تواصل مع الإدارة.',
            'cib_customer_unavailable' => 'تعذر تجهيز بيانات الدفع حاليًا. لم يتم إنشاء فاتورة؛ حاول لاحقًا أو تواصل مع الإدارة.',
            'cib_intent_failed' => 'تعذر حفظ طلب الشحن بأمان. لم يتم إنشاء فاتورة. حاول لاحقًا.',
        ],
        'en' => [
            'main_menu' => '🔙 Main menu',
            'choose_payment' => '💳 <b>Wallet</b>\n\n💰 Balance: <b>{balance}</b>\nTop-up limits: <b>$0.1 — $100</b>\n\nChoose a method ⬇️',
            'custom_amount' => '👛 Custom amount',
            'cancel' => '❌ Cancel',
            'ccp_title' => '🫥 <b>Top up via CCP / BaridiMob</b>\n<blockquote>In DZD · handled directly by support</blockquote>\n1️⃣ Send the amount to the admin\n2️⃣ Receive the account details and make the transfer\n3️⃣ Receive a recharge code and enter it here to add the balance\n\n🛡 This top-up method is handled by the admin only.',
            'ccp_admin' => '💬 Pay via admin',
            'back' => '⬅️ Back',
            'payment_details' => 'Payment method: <b>{method}</b>',
            'payment_amount_dzd' => '\\n<blockquote>Enter the top-up amount in Algerian dinars (DZD), e.g. <code>1000</code>.</blockquote>',
            'payment_amount_usd' => '\\n\\nSend the requested amount in USD, e.g. <code>10.00</code>.',
            'payment_amount_local' => '\\nExchange rate: <b>{rate} DZD = 1 USD</b>. Send the amount you transferred in DZD (multiples of 5 DZD; minimum {rate} DZD).',
            'custom_dzd_prompt' => '👛 <b>Custom amount</b>\\n\\n<blockquote>Send the amount in Algerian dinars (DZD).</blockquote>',
            'start_again' => 'Please choose a payment method again from your wallet.',
            'method_unavailable' => 'This payment method is currently unavailable. Choose another method.',
            'binance_unconfigured' => 'Binance Pay is not fully configured at the moment.',
            'binance_config_required' => 'Binance Pay is not configured. The merchant settings and secure webhook URL must be configured in Railway.',
            'card_unavailable' => 'Electronic payment is temporarily unavailable. Please contact support.',
            'local_unavailable' => 'Local payment methods are temporarily unavailable because the system exchange rate is not configured.',
            'amount_invalid_usd' => 'Send a valid USD amount, e.g. 10.00 (maximum: $1,000,000).',
            'amount_invalid_local' => 'Send a valid whole amount in DZD, e.g. 2500.',
            'amount_local_min' => 'Invalid amount. Minimum: {rate} DZD, in multiples of 5 DZD.',
            'amount_invalid_dzd' => 'This DZD amount cannot be converted precisely to USD cents. Minimum: {rate}. No invoice was created.',
            'amount_over_limit' => 'The amount exceeds the allowed limit. No invoice was created.',
            'actual_amount_prompt' => 'Send the amount you actually transferred in USD (e.g. 10.00).',
            'actual_amount_exceeds' => 'The transferred amount cannot exceed the requested amount. Send the correct amount or cancel and start again.',
            'reference_prompt' => 'Send the transfer reference or TXID.',
            'txid_prompt' => 'Send the TRON transaction TXID (64 hexadecimal characters). You may include or omit the 0x prefix.',
            'baridi_reference_prompt' => 'Send the BaridiMob transaction number exactly as shown, preserving any leading zeros.',
            'ccp_proof_prompt' => 'Send a photo of your CCP receipt. A transaction number is not required for CCP.',
            'baridi_reference_invalid' => 'The BaridiMob reference must contain digits only. Preserve any leading zeros.',
            'ccp_no_reference' => 'CCP does not require a transaction number. Send the receipt photo directly.',
            'reference_invalid' => 'Send a valid transfer reference of no more than 160 characters.',
            'txid_invalid' => 'Invalid TXID. Send the 64-character hexadecimal TRON transaction ID, with or without 0x.',
            'proof_prompt' => 'Send a clear photo of your transfer receipt.',
            'proof_as_photo' => 'Send the receipt as a photo, or type /cancel to cancel.',
            'proof_image_error' => 'We could not read the image. Please send it again.',
            'review_title' => 'Review your top-up details:',
            'review_transferred' => 'Amount transferred:',
            'review_expected' => 'Expected balance:',
            'review_reference' => 'Reference:',
            'review_ccp_not_required' => 'Not required for CCP',
            'acknowledge' => '☑️ I confirm these details and agree to the review',
            'deposit_registered' => '✅ Top-up request #{id} has been submitted.',
            'deposit_requested' => 'Requested amount:',
            'deposit_admin_review' => 'The exchange rate will be finalized and the balance added after admin review.',
            'deposit_customer_approved' => '✅ Your top-up request #{id} was approved. {amount} has been added to your wallet. Current balance: {balance}',
            'deposit_customer_rejected' => '❌ Your top-up request #{id} was rejected. If you believe this is a mistake, contact support: @T4J_3R.',
            'admin_approved_notified' => '✅ Top-up request #{id} was approved and credited once. The customer was notified.',
            'admin_approved_notify_failed' => '✅ Top-up request #{id} was approved and credited once, but Telegram could not notify the customer. Please inform them manually.',
            'admin_approved_duplicate' => 'This request was already approved. No additional balance was added.',
            'admin_rejected_notified' => 'Top-up request #{id} was rejected. The customer was notified.',
            'admin_rejected_notify_failed' => 'Top-up request #{id} was rejected, but Telegram could not notify the customer. Please inform them manually.',
            'admin_callback_approved' => 'Top-up request review completed and approved.',
            'admin_callback_rejected' => 'Top-up request rejected.',
            'admin_final_approved' => 'This request was already approved. No additional balance was added by this attempt.',
            'admin_final_rejected' => 'This request was already rejected and cannot be changed.',
            'admin_action_failed' => 'Could not complete the action. Check the request status before trying again.',
            'admin_new_deposit_title' => '💵 <b>New top-up request #{id}</b>',
            'admin_user' => 'User:',
            'admin_method' => 'Payment method:',
            'admin_requested_amount' => 'Requested amount:',
            'admin_local_amount' => 'Amount in DZD:',
            'admin_fx_rate' => 'Exchange rate at approval:',
            'admin_estimated_balance' => 'Estimated balance:',
            'admin_fx_unavailable' => 'Cannot be converted precisely at the current rate',
            'admin_transferred_amount' => 'Amount transferred:',
            'admin_reference' => 'Reference:',
            'admin_ccp_reference' => 'Not required (CCP)',
            'admin_acknowledged' => 'Confirmed',
            'admin_ack_missing' => 'Missing',
            'admin_approve_button' => '✅ Approve and credit transferred amount',
            'admin_reject_button' => '❌ Reject request',
            'admin_proof_caption' => 'Transfer proof for top-up request #{id}',
            'admin_settings_title' => '⚙️ <b>Wallet administration</b>',
            'admin_settings_description' => 'Enable or disable payment methods. Receiving details are read-only and managed through Railway variables.',
            'admin_enabled' => '🟢 Enabled',
            'admin_disabled' => '⚪ Disabled',
            'admin_refresh_pending' => '🔄 Refresh pending top-up requests',
            'admin_wallet_home' => '🔙 Wallet',
            'admin_binance_review_title' => '⚠️ <b>Binance Pay requests requiring manual review</b>',
            'admin_binance_review_description' => 'No automatic debit or credit was performed. Review the refund state and ledger before reconciliation.',
            'admin_provider_order' => 'Provider order:',
            'admin_original_amount' => 'Original amount:',
            'admin_transaction_id' => 'Transaction ID:',
            'admin_deposit_id' => 'Top-up request:',
            'admin_deposit_status' => 'Deposit status:',
            'admin_unlinked' => 'Not linked',
            'admin_tron_review_title' => '🔎 <b>USDT TRC-20 transfers matched to receipts or quarantined for review</b>',
            'admin_tron_review_description' => 'This list cannot approve or credit funds. Match each transfer to the customer request and review it manually.',
            'admin_tron_pending' => 'Verified receipt — awaiting review',
            'admin_tron_quarantined' => 'Receipt conflict — quarantined for review',
            'admin_match_matched' => 'Linked to a specific top-up request',
            'admin_match_unmatched' => 'Not linked to a top-up request',
            'admin_match_amount_mismatch' => 'Amount mismatch',
            'admin_match_ambiguous' => 'Ambiguous transaction — multiple events',
            'admin_match_deposit_closed' => 'Top-up request is closed or rejected',
            'admin_match_receipt_mismatch' => 'Receipt does not match the event',
            'admin_txid' => 'TXID:',
            'admin_contract' => 'USDT contract:',
            'admin_event_index' => 'Event index:',
            'admin_sender' => 'Sender:',
            'admin_recipient' => 'Recipient:',
            'admin_amount' => 'Amount:',
            'admin_match_status' => 'Match status:',
            'admin_linked_deposit' => 'Linked deposit:',
            'admin_date' => 'Date:',
            'admin_no_pending' => 'There are no pending top-up requests.',
            'admin_pending_title' => 'Top-up request #{id} · user {user}',
            'admin_amount_transferred' => 'Transferred:',
            'admin_payment_method' => 'Method:',
            'admin_receipt_caption' => 'Receipt for request #{id}',
            'admin_access_only' => '⛔ This section is for administrators only.',
            'admin_action_only' => '⛔ This action is restricted to administrators.',
            'admin_deposit_not_found' => 'Top-up request not found.',
            'admin_already_approved' => 'This request was already approved. No additional balance was added.',
            'admin_already_rejected' => 'This request was already rejected and cannot be approved or rejected again.',
            'admin_not_pending' => 'This request is no longer pending.',
            'admin_method_account_missing' => 'Set the receiving details in Railway Variables before enabling this method.',
            'admin_binance_config_missing' => 'Configure the Binance Pay API keys and HTTPS webhook URL in Railway Variables before enabling this method.',
            'admin_method_update_failed' => 'Could not update the payment method. Please try again.',
            'deposit_created_failed' => '⚠️ Could not submit the top-up request. No balance was added. Please retry using the confirmation button.',
            'deposit_session_expired' => 'Your top-up session has expired. Please start again.',
            'deposit_cancelled' => 'Top-up request cancelled.',
            'binance_open_button' => '💳 Pay securely with Binance Pay',
            'binance_status_button' => '🔄 Check payment status',
            'binance_ready' => 'Your Binance Pay USD payment request is ready.\\nOrder: <code>{trade}</code>\\nAfter paying, tap “Check payment status”. Do not create another request if the response is delayed.',
            'binance_pending' => 'Binance Pay has not confirmed the payment yet. Current status: {status}',
            'binance_closed' => 'The Binance Pay request was closed without payment. You can start a new top-up.',
            'binance_review' => 'The payment result requires manual review because the order details do not match. No wallet balance was created.',
            'binance_link_mismatch' => 'We could not match the payment to the local order. Credit has been stopped for manual review.',
            'binance_deposit_pending' => '✅ Payment verified. Top-up request #{id} is awaiting admin review.\\nAmount: {amount}\\nFunds will be added only after admin approval.',
            'binance_deposit_duplicate' => 'This payment was already recorded and linked to top-up request #{id}. Do not create another request; the balance is awaiting admin approval.',
            'binance_check_failed' => 'Could not verify the payment right now. No balance was added. Retry using the verification button on the same request.',
            'binance_conflict' => 'The order status conflicts with the payment notification. We stopped processing and sent the request for manual review.',
            'binance_not_found' => 'Payment request not found, or it does not belong to your account.',
            'binance_create_failed' => 'Could not create a Binance Pay request because the merchant settings or HTTPS webhook URL are incomplete. No new request was created.',
            'binance_disabled' => 'Binance Pay was disabled by the administrator before the request was created. Choose an available payment method.',
            'binance_keep_order' => 'We could not confirm that the payment link was created. The same order number has been retained to prevent duplicates. Use the status button or contact support if no link appears.',
            'binance_existing' => 'You already have a Binance Pay request. Use the payment or status buttons in the previous message.',
            'binance_cancel_blocked' => 'You already have a Binance Pay request. Check its status first; do not create another request for the same payment.',
            'cib_invoice_created' => '✅ <b>Your payment request has been created</b>\\nAmount: <b>{dzd}</b> (expected balance: {usd} USD)\\nPayment method: <b>{method}</b>\\nReference: <code>{order}</code>\\n\\nTap Pay to complete the transaction. After payment is confirmed, your request goes to admin review; funds are added only after approval.',
            'cib_pay_button' => '💳 Complete payment',
            'cib_cancel' => '❌ Cancel',
            'cib_invoice_failed' => 'Could not create the payment link right now. Please try later or contact support.',
            'cib_invoice_link_error' => 'The invoice was created, but we could not securely link it to your wallet request. Do not pay; contact support.',
            'cib_pending' => '⏳ Your payment request is still pending. Open the payment button to complete it. After confirmation, an administrator will review the deposit before funds are added.',
            'cib_deposit_pending' => '✅ Payment verified. Top-up request #{id} is awaiting admin review.\\nAmount: {amount}\\nFunds will be added only after admin approval.',
            'cib_proof_review' => 'Review your payment details:\\nMethod: <b>{method}</b>\\nAmount: <b>{dzd}</b> (approximately {usd} USD)\\nInvoice: <code>{invoice}</code>\\n\\nTap confirm to submit the request for review. Funds will not be added before admin approval.',
            'generic_review' => 'Tap the confirmation button in the details review message to submit your request.',
            'cancel_blocked_binance' => 'Your Binance Pay request has been created or may still be processing. Check its status first; do not start another request.',
            'binance_not_paid_yet' => 'Binance Pay has not confirmed the payment yet. Current status: {status}',
            'profile_phone_step' => '<b>Set up your payment</b>\\n\\n<b>Step 1 of 3 · Phone number</b>\\nTap the button below to share the phone number linked to your Telegram account.',
            'profile_email_step' => '<b>Set up your payment</b>\\n\\n<b>Step 2 of 3 · Email address</b>\\nSend your email address, e.g. you@example.com.',
            'profile_name_step' => '<b>Set up your payment</b>\\n\\n<b>Step 3 of 3 · Full name</b>\\nSend the name that should appear on the invoice.',
            'profile_phone_invalid' => 'The shared phone number is invalid. Please share it again.',
            'profile_phone_wrong_user' => 'Please share your own Telegram account phone number, not another contact’s number.',
            'profile_phone_share' => 'Tap “Share phone number” to send the number linked to your Telegram account.',
            'profile_email_invalid' => 'Invalid email address. Send a valid address, e.g. you@example.com.',
            'profile_name_invalid' => 'Invalid name. Send a name between 2 and 120 characters.',
            'profile_save_failed' => 'Could not save your payment details. No invoice was created. Please try later.',
            'profile_saved' => '<b>✅ Billing details saved</b>\\nYou will not need to enter them again.\\n\\n💳 <b>Choose your top-up amount in DZD</b>',
            'profile_cancelled' => 'Payment details registration cancelled.',
            'profile_back' => 'Back. Please choose a payment method from your wallet again.',
            'cib_exchange_unavailable' => 'Could not verify the exchange rate. No invoice was created. Please try later or contact support.',
            'cib_customer_unavailable' => 'Could not prepare your payment details. No invoice was created. Please try later or contact support.',
            'cib_intent_failed' => 'Could not securely save your top-up request. No invoice was created. Please try later.',
        ],
    ];
    $language = $language === 'en' ? 'en' : 'ar';
    $value = $translations[$language][$key] ?? $key;
    $value = str_replace('\\\\n', "\n", $value);
    return str_replace('\\n', "\n", $value);
}

function wallet_show_home(mysqli $db, int $chatId, int $userId): void
{
    $balance = wallet_balance($db, $userId);
    $lang = defined('USER_LANG') ? USER_LANG : 'ar';
    bot('sendMessage', [
        'chat_id' => $chatId,
        'text' => t('wallet_title', ['balance' => wallet_format_display_currency($balance)], $lang),
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => [
            [['text' => t('btn_deposit', [], $lang), 'callback_data' => 'w|deposit']],
            [['text' => '🔙 القائمة الرئيسية', 'callback_data' => 'tobot']],
        ]]),
    ]);
}

function wallet_public_payment_text(string $text): string
{
    $text = preg_replace('/chargily(?:\\s*pay)?/iu', '', $text) ?? $text;
    $text = preg_replace('/شارجيلي(?:\\s*Pay)?/iu', '', $text) ?? $text;
    $text = preg_replace('/[ \\t]{2,}/u', ' ', $text) ?? $text;
    return trim($text);
}

function wallet_amount_keyboard(): array
{
    $lang = wallet_ui_language();
    return ['inline_keyboard' => [
        [
            ['text' => $lang === 'en' ? '250 DZD' : '250 دج', 'callback_data' => 'w|quick|250'],
            ['text' => $lang === 'en' ? '500 DZD' : '500 دج', 'callback_data' => 'w|quick|500'],
            ['text' => $lang === 'en' ? '1000 DZD' : '1000 دج', 'callback_data' => 'w|quick|1000'],
        ],
        [
            ['text' => $lang === 'en' ? '1500 DZD' : '1500 دج', 'callback_data' => 'w|quick|1500'],
            ['text' => $lang === 'en' ? '2000 DZD' : '2000 دج', 'callback_data' => 'w|quick|2000'],
        ],
        [['text' => wallet_ui_text('custom_amount', $lang), 'callback_data' => 'w|custom']],
        [['text' => wallet_ui_text('cancel', $lang), 'callback_data' => 'w|cancel']],
    ]];
}

function wallet_show_ccp_support(int $chatId): void
{
    $lang = wallet_ui_language();
    bot('sendMessage', [
        'chat_id' => $chatId,
        'text' => wallet_ui_text('ccp_title', $lang),
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => [
            [['text' => wallet_ui_text('ccp_admin', $lang), 'url' => 'https://t.me/T4J_3R']],
            [['text' => wallet_ui_text('back', $lang), 'callback_data' => 'w|deposit']],
        ]]),
    ]);
}

function wallet_show_methods(mysqli $db, int $chatId, int $userId): void
{
    $lang = wallet_ui_language();
    $methods = wallet_payment_methods($db, true);
    $enabled = [];
    foreach ($methods as $method) {
        $enabled[(string) $method['method_key']] = true;
    }

    $rows = [];
    if (!empty($enabled['bybit'])) {
        $rows[] = [['text' => '🔶 Bybit', 'callback_data' => 'w|method|bybit']];
    }
    if (!empty($enabled['binance_pay'])) {
        $rows[] = [['text' => '🟡 Binance Pay', 'callback_data' => 'w|method|binance_pay']];
    }
    if (!empty($enabled['usdt_trc20'])) {
        $rows[] = [['text' => '💵 USDT TRC20', 'callback_data' => 'w|method|usdt_trc20']];
    }
    if (!empty($enabled['chargily_cib']) && chargily_is_configured()) {
        $rows[] = [['text' => '💳 CIB / SATIM', 'callback_data' => 'w|method|chargily_cib']];
    }
    $rows[] = [['text' => '📮 CCP / BaridiMob', 'callback_data' => 'w|support_ccp']];
    $rows[] = [['text' => $lang === 'en' ? '⭐ Top up via Telegram Stars' : '⭐ شحن عبر نجوم Telegram', 'callback_data' => 'w|stars']];
    $rows[] = [['text' => wallet_ui_text('main_menu', $lang), 'callback_data' => 'tobot']];

    $walletText = str_replace(
        '{balance}',
        '$' . wallet_format_display_currency(wallet_balance($db, $userId)),
        wallet_ui_text('choose_payment', $lang)
    );
    bot('sendMessage', [
        'chat_id' => $chatId,
        'text' => $walletText,
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => $rows]),
    ]);
}

function wallet_notify_admins(mysqli $db, array $deposit): void
{
    $methodLabel = (string) $deposit['payment_method'];
    foreach (wallet_payment_methods($db, false) as $method) {
        if ($method['method_key'] === $deposit['payment_method']) $methodLabel = wallet_public_payment_text((string) $method['label']);
    }
    foreach (wallet_admin_ids($db) as $adminId) {
        $lang = wallet_ui_language_for_user((int) $adminId);
        $local = in_array((string) $deposit['payment_method'], ['baridimob', 'ccp'], true);
        $estimated = $local ? wallet_local_preview_usd_cents((int) $deposit['actual_amount_dzd']) : null;
        $text = str_replace('{id}', (string) (int) $deposit['id'], wallet_ui_text('admin_new_deposit_title', $lang)) . "\n"
            . wallet_ui_text('admin_user', $lang) . ' <code>' . (int) $deposit['user_id'] . "</code>\n"
            . wallet_ui_text('admin_method', $lang) . ' ' . htmlspecialchars($methodLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n"
            . wallet_ui_text('admin_requested_amount', $lang) . ' <b>' . wallet_format_display_currency((int) $deposit['amount_cents']) . "</b>\n"
            . ($local
                ? wallet_ui_text('admin_local_amount', $lang) . ' <b>' . wallet_format_dzd((int) $deposit['actual_amount_dzd']) . "</b>\n"
                    . wallet_ui_text('admin_fx_rate', $lang) . ' ' . wallet_local_rate_display() . "\n"
                    . wallet_ui_text('admin_estimated_balance', $lang) . ' <b>' . ($estimated === null
                        ? wallet_ui_text('admin_fx_unavailable', $lang) : wallet_format_display_currency($estimated)) . "</b>\n"
                : wallet_ui_text('admin_transferred_amount', $lang) . ' <b>' . wallet_format_display_currency((int) $deposit['actual_amount_cents']) . "</b>\n")
            . wallet_ui_text('admin_reference', $lang) . ' <code>' . htmlspecialchars((string) $deposit['payment_method'] === 'ccp'
                ? wallet_ui_text('admin_ccp_reference', $lang) : (string) $deposit['payment_reference'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>\n"
            . (!empty($deposit['acknowledged']) ? wallet_ui_text('admin_acknowledged', $lang) : wallet_ui_text('admin_ack_missing', $lang));
        bot('sendMessage', [
            'chat_id' => $adminId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => wallet_ui_text('admin_approve_button', $lang), 'callback_data' => 'w|approve|' . (int) $deposit['id']]],
                [['text' => wallet_ui_text('admin_reject_button', $lang), 'callback_data' => 'w|reject|' . (int) $deposit['id']]],
            ]]),
        ]);
        $proofId = (string) ($deposit['proof_file_id'] ?? '');
        if ($proofId !== '' && !str_starts_with($proofId, 'binancepay:') && !str_starts_with($proofId, 'telegram-stars:') && !str_starts_with($proofId, 'chargilypay:')) {
            bot('sendPhoto', [
                'chat_id' => $adminId,
                'photo' => $proofId,
                'caption' => str_replace('{id}', (string) (int) $deposit['id'], wallet_ui_text('admin_proof_caption', $lang)),
            ]);
        }
    }
}

function wallet_show_admin(mysqli $db, int $chatId): void
{
    $lang = wallet_ui_language_for_user($chatId);
    $methods = wallet_payment_methods($db, false);
    $rows = [];
    foreach ($methods as $method) {
        if ((string) $method['method_key'] === 'telegram_stars') continue;
        $state = ((int) $method['enabled'] === 1 && $method['account_info'] !== '')
            ? wallet_ui_text('admin_enabled', $lang) : wallet_ui_text('admin_disabled', $lang);
        $rows[] = [[
            'text' => $state . ' · ' . wallet_public_payment_text((string) $method['label']),
            'callback_data' => 'w|toggle|' . $method['method_key'],
        ]];
    }
    $rows[] = [['text' => wallet_ui_text('admin_refresh_pending', $lang), 'callback_data' => 'w|admin']];
    $rows[] = [['text' => wallet_ui_text('admin_wallet_home', $lang), 'callback_data' => 'w|home']];
    bot('sendMessage', [
        'chat_id' => $chatId,
        'text' => wallet_ui_text('admin_settings_title', $lang) . "\n" . wallet_ui_text('admin_settings_description', $lang),
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => $rows]),
    ]);
    $reviewOrders = wallet_binance_review_orders($db, 20);
    if ($reviewOrders) {
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => wallet_ui_text('admin_binance_review_title', $lang) . "\n" . wallet_ui_text('admin_binance_review_description', $lang),
            'parse_mode' => 'HTML',
        ]);
        foreach ($reviewOrders as $reviewOrder) {
            $depositStatus = (string) ($reviewOrder['deposit_status'] ?? '');
            $depositLabel = $depositStatus === '' ? wallet_ui_text('admin_unlinked', $lang) : $depositStatus;
            bot('sendMessage', [
                'chat_id' => $chatId,
                'text' => wallet_ui_text('admin_provider_order', $lang) . ' ' . (string) $reviewOrder['merchant_trade_no']
                    . "\n" . wallet_ui_text('admin_user', $lang) . ' ' . (int) $reviewOrder['user_id']
                    . "\n" . wallet_ui_text('admin_original_amount', $lang) . ' ' . wallet_format_display_currency((int) $reviewOrder['amount_cents'])
                    . "\n" . wallet_ui_text('admin_transaction_id', $lang) . ' ' . (string) ($reviewOrder['transaction_id'] ?? '')
                    . "\n" . wallet_ui_text('admin_deposit_id', $lang) . ' ' . (int) ($reviewOrder['deposit_id'] ?? 0)
                    . "\n" . wallet_ui_text('admin_deposit_status', $lang) . ' ' . $depositLabel,
            ]);
        }
    }

    // TRC-20 events are evidence-only. Show verified receipt matches and
    // quarantined mismatches for visibility; never offer a wallet-credit button here.
    $tronEvents = $db->query("SELECT transaction_id,event_index,contract_address,sender_address,recipient_address,
        amount_cents,status,matched_deposit_id,match_status,created_at FROM tron_usdt_events
        WHERE status IN ('pending_review','review_required')
        ORDER BY created_at DESC,id DESC LIMIT 20");
    if ($tronEvents && $tronEvents->num_rows > 0) {
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => wallet_ui_text('admin_tron_review_title', $lang) . "\n" . wallet_ui_text('admin_tron_review_description', $lang),
            'parse_mode' => 'HTML',
        ]);
        while ($event = $tronEvents->fetch_assoc()) {
            $statusLabel = $event['status'] === 'pending_review'
                ? wallet_ui_text('admin_tron_pending', $lang) : wallet_ui_text('admin_tron_quarantined', $lang);
            $matchKey = 'admin_match_' . (string) $event['match_status'];
            $matchStatusLabel = wallet_ui_text($matchKey, $lang);
            if ($matchStatusLabel === $matchKey) $matchStatusLabel = wallet_ui_text('admin_match_unmatched', $lang);
            bot('sendMessage', [
                'chat_id' => $chatId,
                'text' => $statusLabel
                    . "\n" . wallet_ui_text('admin_txid', $lang) . ' ' . (string) $event['transaction_id']
                    . "\n" . wallet_ui_text('admin_contract', $lang) . ' ' . (string) $event['contract_address']
                    . "\n" . wallet_ui_text('admin_event_index', $lang) . ' ' . (int) $event['event_index']
                    . "\n" . wallet_ui_text('admin_sender', $lang) . ' ' . (string) $event['sender_address']
                    . "\n" . wallet_ui_text('admin_recipient', $lang) . ' ' . (string) $event['recipient_address']
                    . "\n" . wallet_ui_text('admin_amount', $lang) . ' ' . wallet_format_display_currency((int) $event['amount_cents'])
                    . "\n" . wallet_ui_text('admin_match_status', $lang) . ' ' . $matchStatusLabel
                    . "\n" . wallet_ui_text('admin_linked_deposit', $lang) . ' ' . (int) ($event['matched_deposit_id'] ?? 0)
                    . "\n" . wallet_ui_text('admin_date', $lang) . ' ' . (string) $event['created_at'],
            ]);
        }
    }

    $pending = wallet_recent_deposits($db, 'pending', 30);
    if (!$pending) {
        bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('admin_no_pending', $lang)]);
        return;
    }
    foreach ($pending as $deposit) {
        $methodLabel = $deposit['payment_method'];
        foreach ($methods as $method) {
            if ($method['method_key'] === $deposit['payment_method']) $methodLabel = wallet_public_payment_text((string) $method['label']);
        }
        $local = in_array((string) $deposit['payment_method'], ['baridimob', 'ccp'], true);
        $estimated = $local ? wallet_local_preview_usd_cents((int) $deposit['actual_amount_dzd']) : null;
        $pendingTitle = str_replace(
            ['{id}', '{user}'],
            [(string) (int) $deposit['id'], (string) (int) $deposit['user_id']],
            wallet_ui_text('admin_pending_title', $lang)
        );
        $pendingText = $pendingTitle . "\n"
            . wallet_ui_text('admin_requested_amount', $lang) . ' ' . wallet_format_display_currency((int) $deposit['amount_cents']) . "\n"
            . ($local
                ? wallet_ui_text('admin_amount_transferred', $lang) . ' ' . wallet_format_dzd((int) $deposit['actual_amount_dzd']) . "\n"
                    . wallet_ui_text('admin_fx_rate', $lang) . ' ' . wallet_local_rate_display() . "\n"
                    . wallet_ui_text('admin_estimated_balance', $lang) . ' ' . ($estimated === null
                        ? wallet_ui_text('admin_fx_unavailable', $lang) : wallet_format_display_currency($estimated)) . "\n"
                : wallet_ui_text('admin_amount_transferred', $lang) . ' ' . wallet_format_display_currency((int) $deposit['actual_amount_cents']) . "\n")
            . wallet_ui_text('admin_payment_method', $lang) . ' ' . $methodLabel . "\n"
            . wallet_ui_text('admin_reference', $lang) . ' ' . ((string) $deposit['payment_method'] === 'ccp'
                ? wallet_ui_text('admin_ccp_reference', $lang) : (string) $deposit['payment_reference']);
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => $pendingText,
            'reply_markup' => json_encode(['inline_keyboard' => [[
                ['text' => wallet_ui_text('admin_approve_button', $lang), 'callback_data' => 'w|approve|' . (int) $deposit['id']],
                ['text' => wallet_ui_text('admin_reject_button', $lang), 'callback_data' => 'w|reject|' . (int) $deposit['id']],
            ]]]),
        ]);
        $proofId = (string) ($deposit['proof_file_id'] ?? '');
        if ($proofId !== '' && !str_starts_with($proofId, 'binancepay:') && !str_starts_with($proofId, 'telegram-stars:') && !str_starts_with($proofId, 'chargilypay:')) {
            bot('sendPhoto', [
                'chat_id' => $chatId,
                'photo' => $proofId,
                'caption' => str_replace('{id}', (string) (int) $deposit['id'], wallet_ui_text('admin_receipt_caption', $lang)),
            ]);
        }
    }
}

function wallet_stars_parse_payload(string $payload): ?array
{
    if (!preg_match('/^stars_payment\\|([1-9][0-9]{0,8})\\|([1-9][0-9]{0,19})\\|([a-f0-9]{32})$/D', $payload, $matches)) {
        return null;
    }
    $stars = (int) $matches[1];
    $userId = (int) $matches[2];
    if ($stars < WALLET_STARS_PER_USD || $stars > WALLET_STARS_MAX || $userId <= 0) return null;
    return ['stars' => $stars, 'user_id' => $userId, 'nonce' => $matches[3]];
}

function wallet_stars_validate_precheckout($query): bool
{
    if (!is_object($query)) return false;
    $invoice = wallet_stars_parse_payload((string) ($query->invoice_payload ?? ''));
    return $invoice !== null
        && strtoupper((string) ($query->currency ?? '')) === 'XTR'
        && (int) ($query->total_amount ?? 0) === (int) $invoice['stars']
        && (int) ($query->from->id ?? 0) === (int) $invoice['user_id'];
}

function wallet_stars_validate_successful_payment($payment, int $payerUserId): ?array
{
    if (!is_object($payment) || $payerUserId <= 0) return null;
    $invoice = wallet_stars_parse_payload((string) ($payment->invoice_payload ?? ''));
    $chargeId = trim((string) ($payment->telegram_payment_charge_id ?? ''));
    if ($invoice === null
        || strtoupper((string) ($payment->currency ?? '')) !== 'XTR'
        || (int) ($payment->total_amount ?? 0) !== (int) $invoice['stars']
        || (int) $invoice['user_id'] !== $payerUserId
        || $chargeId === ''
        || strlen($chargeId) > 160) {
        return null;
    }
    $invoice['charge_id'] = $chargeId;
    return $invoice;
}

/**
 * Credit a verified Telegram Stars payment exactly once via the USD ledger.
 * The Telegram payment charge ID makes retries idempotent.
 */
function wallet_credit_telegram_stars_payment(mysqli $db, $payment, int $payerUserId, int $ownerId = 0): array
{
    $verified = wallet_stars_validate_successful_payment($payment, $payerUserId);
    if ($verified === null) {
        throw new InvalidArgumentException('بيانات دفع Telegram Stars غير صالحة أو غير مطابقة.');
    }
    $stars = (int) $verified['stars'];
    $targetUserId = (int) $verified['user_id'];
    $chargeId = (string) $verified['charge_id'];
    $amountCents = wallet_stars_to_usd_cents($stars);
    $actorId = $ownerId > 0 ? $ownerId : $targetUserId;
    $nonce = substr(hash('sha256', 'telegram-stars-charge:' . $chargeId), 0, 32);
    $depositId = wallet_create_deposit(
        $db,
        $targetUserId,
        $amountCents,
        'telegram_stars',
        $chargeId,
        'telegram-stars:' . $chargeId,
        'wallet-deposit:' . $targetUserId . ':' . $nonce,
        $amountCents,
        true,
        true
    );
    // Telegram's successful_payment is authoritative; approve exactly once.
    $credit = wallet_approve_deposit($db, $depositId, $actorId);
    return [
        'ok' => true,
        'duplicate' => (bool) ($credit['duplicate'] ?? false),
        'deposit_id' => $depositId,
        'target_user_id' => $targetUserId,
        'stars' => $stars,
        'usd_cents' => $amountCents,
        'balance_cents' => (int) ($credit['balance_cents'] ?? 0),
    ];
}

function wallet_binance_is_configured(): bool
{
    if (!defined('BINANCE_PAY_API_KEY') || !defined('BINANCE_PAY_SECRET_KEY') || !defined('BINANCE_PAY_WEBHOOK_URL')) {
        return false;
    }
    $url = parse_url((string) BINANCE_PAY_WEBHOOK_URL);
    return trim((string) BINANCE_PAY_API_KEY) !== ''
        && trim((string) BINANCE_PAY_SECRET_KEY) !== ''
        && is_array($url)
        && strtolower((string) ($url['scheme'] ?? '')) === 'https'
        && trim((string) ($url['host'] ?? '')) !== '';
}

/** Send a secure checkout link for an order that is already persisted locally. */
function wallet_send_binance_checkout(int $chatId, string $tradeNo, string $checkoutUrl): void
{
    $keyboard = [];
    if ($checkoutUrl !== '') {
        $keyboard[] = [['text' => wallet_ui_text('binance_open_button'), 'url' => $checkoutUrl]];
    }
    $keyboard[] = [['text' => wallet_ui_text('binance_status_button'), 'callback_data' => 'w|binance_status|' . $tradeNo]];
    bot('sendMessage', [
        'chat_id' => $chatId,
        'text' => str_replace('{trade}', htmlspecialchars($tradeNo, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), wallet_ui_text('binance_ready')),
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => $keyboard]),
    ]);
}

/** Query Binance, reconcile the exact order, and create a pending admin-review deposit. */
function wallet_binance_check_payment(mysqli $db, array &$rshq, int $chatId, int $userId, string $tradeNo): void
{
    if (!wallet_binance_is_configured()) {
        bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('binance_unconfigured')]);
        return;
    }
    try {
        $order = binance_pay_get_local_order($db, $tradeNo);
        if (!$order || (int) $order['user_id'] !== $userId) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('binance_not_found')]);
            return;
        }
        $query = binance_pay_query_order(
            (string) BINANCE_PAY_API_KEY,
            (string) BINANCE_PAY_SECRET_KEY,
            $tradeNo
        );
        if (in_array($query['status'], ['CANCELED', 'ERROR', 'EXPIRED'], true)) {
            $closeResult = binance_pay_reconcile_order_event(
                $db,
                $tradeNo,
                sprintf('%d.%02d', intdiv((int) $query['amount_cents'], 100), (int) $query['amount_cents'] % 100),
                (string) $query['currency'],
                'PAY_CLOSED',
                ''
            );
            if ($closeResult !== 'closed') {
                bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('binance_conflict')]);
                return;
            }
            $activeFlow = $rshq['wallet_flow'][$userId] ?? null;
            if (is_array($activeFlow) && hash_equals((string) ($activeFlow['merchant_trade_no'] ?? ''), $tradeNo)) {
                unset($rshq['wallet_flow'][$userId]);
                SETJSON($rshq);
            }
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('binance_closed')]);
            return;
        }
        if ($query['status'] !== 'PAID') {
            $checkoutUrl = (string) ($order['checkout_url'] ?? '');
            $keyboard = [];
            if ($checkoutUrl !== '') {
                $keyboard[] = [['text' => wallet_ui_text('binance_open_button'), 'url' => $checkoutUrl]];
            }
            $keyboard[] = [['text' => wallet_ui_text('binance_status_button'), 'callback_data' => 'w|binance_status|' . $tradeNo]];
            bot('sendMessage', [
                'chat_id' => $chatId,
                'text' => str_replace('{status}', htmlspecialchars((string) $query['status'], ENT_QUOTES, 'UTF-8'), wallet_ui_text('binance_pending')),
                'reply_markup' => json_encode(['inline_keyboard' => $keyboard]),
            ]);
            return;
        }

        $amountText = sprintf('%d.%02d', intdiv((int) $query['amount_cents'], 100), (int) $query['amount_cents'] % 100);
        $reconciliation = binance_pay_reconcile_order_event(
            $db,
            $tradeNo,
            $amountText,
            (string) $query['currency'],
            'PAY_SUCCESS',
            (string) $query['transaction_id']
        );
        if (!in_array($reconciliation, ['matched', 'duplicate'], true)) {
            bot('sendMessage', [
                'chat_id' => $chatId,
                'text' => wallet_ui_text('binance_review'),
            ]);
            return;
        }
        $order = binance_pay_get_local_order($db, $tradeNo);
        if (!$order || $order['status'] !== 'payment_received'
            || (int) $order['amount_cents'] !== (int) $query['amount_cents']) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('binance_link_mismatch')]);
            return;
        }

        $reference = 'BINANCEPAY:' . (string) $query['transaction_id'];
        $proofMarker = 'binancepay:' . $tradeNo;
        $nonce = substr(hash('sha256', 'binancepay:' . $tradeNo), 0, 32);
        $depositId = wallet_create_deposit(
            $db,
            $userId,
            (int) $order['amount_cents'],
            'binance_pay',
            $reference,
            $proofMarker,
            'wallet-deposit:' . $userId . ':' . $nonce,
            (int) $query['amount_cents'],
            true,
            true
        );
        $linkStatus = binance_pay_link_wallet_deposit($db, $tradeNo, $userId, $depositId);
        $activeFlow = $rshq['wallet_flow'][$userId] ?? null;
        if (is_array($activeFlow) && hash_equals((string) ($activeFlow['merchant_trade_no'] ?? ''), $tradeNo)) {
            unset($rshq['wallet_flow'][$userId]);
            SETJSON($rshq);
        }
        if ($linkStatus === 'linked') {
            $deposit = wallet_get_deposit($db, $depositId);
            if ($deposit) wallet_notify_admins($db, $deposit);
            bot('sendMessage', [
                'chat_id' => $chatId,
                'text' => str_replace(['{id}', '{amount}'], [(string) $depositId, wallet_format_display_currency((int) $query['amount_cents'])], wallet_ui_text('binance_deposit_pending')),
            ]);
        } else {
            bot('sendMessage', [
                'chat_id' => $chatId,
                'text' => str_replace('{id}', (string) $depositId, wallet_ui_text('binance_deposit_duplicate')),
            ]);
        }
    } catch (Throwable $e) {
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => wallet_ui_text('binance_check_failed'),
        ]);
    }
}

function wallet_callback(mysqli $db, array &$rshq, int $chatId, int $userId, string $data): void
{
    if (!wallet_is_private_chat($chatId, $userId)) {
        // Do not post wallet or payment guidance into group chats.
        $callbackId = (string) ($GLOBALS['store_cq_id'] ?? '');
        if ($callbackId !== '') {
            bot('answerCallbackQuery', [
                'callback_query_id' => $callbackId,
                'text' => '🔒 استخدم محفظة الدولار في المحادثة الخاصة مع البوت.',
                'show_alert' => true
            ]);
        }
        return;
    }
    $parts = explode('|', $data);
    $action = $parts[1] ?? 'home';
    $callbackId = (string) ($GLOBALS['store_cq_id'] ?? '');
    $adminLanguage = wallet_ui_language_for_user($userId);
    // Keep approve/reject callbacks unanswered until their atomic outcome is known.
    // This lets stale/racing admin buttons show the actual final state in an alert.
    if ($callbackId !== '' && !in_array($action, ['approve', 'reject'], true)) {
        bot('answerCallbackQuery', ['callback_query_id' => $callbackId]);
    }

    if ($action === 'home') {
        wallet_show_home($db, $chatId, $userId);
        return;
    }
    if ($action === 'deposit') {
        wallet_show_methods($db, $chatId, $userId);
        return;
    }
    if ($action === 'stars') {
        $lang = defined('USER_LANG') ? USER_LANG : 'ar';
        $nonce = bin2hex(random_bytes(16));
        $rshq['wallet_flow'][$userId] = [
            'step' => 'stars_amount',
            'method' => 'telegram_stars',
            'nonce' => $nonce,
            'stars' => 0,
        ];
        SETJSON($rshq);
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => t('stars_title', [], $lang),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [[['text' => t('btn_cancel', [], $lang), 'callback_data' => 'w|cancel']]]]),
        ]);
        return;
    }
    if ($action === 'binance_status') {
        wallet_binance_check_payment($db, $rshq, $chatId, $userId, (string) ($parts[2] ?? ''));
        return;
    }
    if ($action === 'support_ccp') {
        wallet_show_ccp_support($chatId);
        return;
    }
    if ($action === 'quick' || $action === 'custom') {
        $flow = $rshq['wallet_flow'][$userId] ?? null;
        if (!is_array($flow) || ($flow['step'] ?? '') !== 'chargily_dzd_amount') {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('start_again')]);
            return;
        }
        if ($action === 'custom') {
            bot('sendMessage', [
                'chat_id' => $chatId,
                'text' => wallet_ui_text('custom_dzd_prompt'),
                'parse_mode' => 'HTML',
                'reply_markup' => json_encode(['inline_keyboard' => [[['text' => wallet_ui_text('cancel'), 'callback_data' => 'w|cancel']]]]),
            ]);
            return;
        }
        $quickAmount = (int) ($parts[2] ?? 0);
        if (!in_array($quickAmount, [250, 500, 1000, 1500, 2000], true)) return;
        wallet_message($db, $rshq, (object) ['text' => (string) $quickAmount], $chatId, $userId);
        return;
    }
    if ($action === 'method') {
        $key = (string) ($parts[2] ?? '');
        // Edahabia is handled through the same CIB / SATIM electronic payment option.
        if ($key === 'chargily_edahabia') $key = 'chargily_cib';
        if (in_array($key, ['ccp', 'baridimob'], true)) {
            wallet_show_ccp_support($chatId);
            return;
        }
        $method = null;
        foreach (wallet_payment_methods($db, true) as $candidate) {
            if ($candidate['method_key'] === $key) { $method = $candidate; break; }
        }
        if (!$method) {
                $lang = defined('USER_LANG') ? USER_LANG : 'ar';
                bot('sendMessage', ['chat_id' => $chatId, 'text' => t('error_payment_method', [], $lang)]);
                return;
            }
        if ($key === 'binance_pay' && !wallet_binance_is_configured()) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('binance_config_required')]);
            return;
        }
        $isChargily = in_array($key, ['chargily_edahabia', 'chargily_cib'], true);
        $isLocalDzd = in_array($key, ['baridimob', 'ccp'], true);
        $useChargily = $isChargily && chargily_is_configured();
        if ($isChargily && !$useChargily) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('card_unavailable')]);
            return;
        }
        if ($isLocalDzd && !$useChargily) {
            try {
                wallet_local_exchange_rate();
            } catch (Throwable $e) {
                bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('local_unavailable')]);
                return;
            }
        }
        $nonce = bin2hex(random_bytes(16));
        $rshq['wallet_flow'][$userId] = [
            'step' => 'requested_amount',
            'method' => $key,
            'nonce' => $nonce,
            'requested_cents' => 0,
            'actual_cents' => 0,
            'reference' => '',
            'proof_file_id' => '',
        ];
        SETJSON($rshq);
        $cardLabel = match ($key) {
            'bybit' => 'Bybit',
            'binance_pay' => 'Binance Pay',
            'usdt_trc20' => 'USDT TRC20',
            'chargily_cib', 'chargily_edahabia' => 'CIB / SATIM',
            default => wallet_public_payment_text((string) ($method['label'] ?? $key)),
        };
        // Provider implementation names are never exposed in customer-facing copy.
        $details = str_replace('{method}', htmlspecialchars($cardLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), wallet_ui_text('payment_details'));
        if ($useChargily) {
            $chargilyMethod = 'cib';
            $savedCustomer = wallet_chargily_customer_profile($db, (int) $userId);
            $rshq['wallet_flow'][$userId] = [
                'step' => $savedCustomer ? 'chargily_dzd_amount' : 'chargily_customer_phone',
                'method' => $key,
                'chargily_payment_method' => $chargilyMethod,
                'payment_flow_version' => 2,
                'nonce' => $nonce,
                'requested_cents' => 0,
                'actual_cents' => 0,
                'actual_dzd' => 0,
                'reference' => '',
                'proof_file_id' => '',
                'chargily_checkout_id' => '',
                'chargily_payment_url' => '',
            ];
            SETJSON($rshq);
            if ($savedCustomer) {
                $prompt = wallet_ui_text('payment_amount_dzd');
            } else {
                $prompt = "\n" . wallet_ui_text('profile_phone_step');
            }
        } else {
            $rshq['wallet_flow'][$userId] = [
                'step' => $isLocalDzd ? 'local_dzd_amount' : 'requested_amount',
                'method' => $key,
                'nonce' => $nonce,
                'requested_cents' => 0,
                'actual_cents' => 0,
                'actual_dzd' => 0,
                'reference' => '',
                'proof_file_id' => '',
            ];
            SETJSON($rshq);
            $prompt = $isLocalDzd
                ? str_replace('{rate}', (string) wallet_local_exchange_rate(), wallet_ui_text('payment_amount_local'))
                : wallet_ui_text('payment_amount_usd');
        }
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => $details . $prompt,
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode($useChargily && empty($savedCustomer) ? wallet_chargily_profile_keyboard('chargily_customer_phone') : ($useChargily ? wallet_amount_keyboard() : ['inline_keyboard' => [[['text' => wallet_ui_text('cancel'), 'callback_data' => 'w|cancel']]]])),
        ]);
        return;
    }
    if ($action === 'cancel') {
        $activeFlow = $rshq['wallet_flow'][$userId] ?? null;
        if (is_array($activeFlow) && ($activeFlow['step'] ?? '') === 'binance_pending') {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('binance_cancel_blocked')]);
            return;
        }
        unset($rshq['wallet_flow'][$userId]);
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('deposit_cancelled')]);
        return;
    }
    if ($action === 'ack') {
        $flow = $rshq['wallet_flow'][$userId] ?? null;
        if (!is_array($flow) || ($flow['step'] ?? '') !== 'acknowledge' || empty($flow['proof_file_id'])) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('deposit_session_expired')]);
            return;
        }
        unset($rshq['wallet_flow'][$userId]);
        SETJSON($rshq);
        try {
            $depositId = wallet_create_deposit(
                $db,
                $userId,
                (int) $flow['requested_cents'],
                (string) $flow['method'],
                (string) $flow['reference'],
                (string) $flow['proof_file_id'],
                'wallet-deposit:' . $userId . ':' . (string) $flow['nonce'],
                (int) $flow['actual_cents'],
                true,
                false,
                (int) ($flow['actual_dzd'] ?? 0)
            );
            $deposit = [
                'id' => $depositId,
                'user_id' => $userId,
                'amount_cents' => (int) $flow['requested_cents'],
                'actual_amount_cents' => (int) $flow['actual_cents'],
                'actual_amount_dzd' => (int) ($flow['actual_dzd'] ?? 0),
                'payment_method' => (string) $flow['method'],
                'payment_reference' => (string) $flow['reference'],
                'proof_file_id' => (string) $flow['proof_file_id'],
                'acknowledged' => 1,
            ];
            wallet_notify_admins($db, $deposit);
            bot('sendMessage', [
                'chat_id' => $chatId,
                'text' => str_replace('{id}', (string) $depositId, wallet_ui_text('deposit_registered')) . "\n"
                    . (in_array((string) $flow['method'], ['baridimob', 'ccp'], true)
                        ? wallet_ui_text('review_transferred') . ' ' . wallet_format_dzd((int) $flow['actual_dzd']) . "\n"
                            . wallet_ui_text('review_expected') . ' ' . wallet_format_display_currency((int) $flow['actual_cents']) . "\n"
                        : wallet_ui_text('deposit_requested') . ' ' . wallet_format_display_currency((int) $flow['requested_cents']) . "\n"
                            . wallet_ui_text('review_transferred') . ' ' . wallet_format_display_currency((int) $flow['actual_cents']) . "\n")
                    . wallet_ui_text('deposit_admin_review'),
            ]);
        } catch (Throwable $e) {
            $rshq['wallet_flow'][$userId] = $flow;
            SETJSON($rshq);
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('deposit_created_failed')]);
        }
        return;
    }
    if ($action === 'history') {
        $ledger = wallet_recent_ledger($db, $userId, 15);
        $deposits = wallet_user_deposits($db, $userId, 15);
        $historyLanguage = strtolower((string) ($GLOBALS['ACTIVE_USER_LANG'] ?? (defined('USER_LANG') ? USER_LANG : 'ar'))) === 'en' ? 'en' : 'ar';
        $lines = $historyLanguage === 'en'
            ? ['📒 <b>Wallet History</b>', 'Balance: <b>' . wallet_format_display_currency(wallet_balance($db, $userId)) . '</b>', '']
            : ['📒 <b>سجل محفظتك</b>', 'الرصيد: <b>' . wallet_format_display_currency(wallet_balance($db, $userId)) . '</b>', ''];
        foreach ($deposits as $d) {
            $depositValue = in_array((string) $d['payment_method'], ['baridimob', 'ccp'], true)
                ? wallet_format_dzd((int) $d['actual_amount_dzd']) . ' · ' . wallet_format_display_currency((int) ($d['credited_amount_cents'] ?: $d['actual_amount_cents']))
                : wallet_format_display_currency((int) ($d['actual_amount_cents'] ?: $d['amount_cents']));
            $statusLabel = wallet_deposit_status_label((string) $d['status'], $historyLanguage);
            $lines[] = '#' . (int) $d['id'] . ' · ' . $depositValue . ' · ' . $statusLabel;
        }
        foreach ($ledger as $entry) {
            $lines[] = htmlspecialchars((string) $entry['note'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . ' · ' . wallet_format_display_currency((int) $entry['amount_cents'])
                . ' · ' . wallet_format_display_currency((int) $entry['balance_after_cents']);
        }
        if (count($lines) === 3) $lines[] = $historyLanguage === 'en' ? 'No wallet activity yet.' : 'لا توجد حركات بعد.';
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => implode("\n", $lines),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [[['text' => $historyLanguage === 'en' ? '🔙 Wallet' : '🔙 المحفظة', 'callback_data' => 'w|home']]]]),
        ]);
        return;
    }
    if ($action === 'admin') {
        if (!wallet_is_admin($db, $userId)) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('admin_access_only', $adminLanguage)]);
            return;
        }
        wallet_show_admin($db, $chatId);
        return;
    }
    if ($action === 'toggle') {
        if (!wallet_is_admin($db, $userId)) {
            if ($callbackId !== '') {
                bot('answerCallbackQuery', [
                    'callback_query_id' => $callbackId,
                    'text' => wallet_ui_text('admin_action_only', $adminLanguage),
                    'show_alert' => true,
                ]);
            }
            return;
        }
        $key = (string) ($parts[2] ?? '');
        $stmt = $db->prepare("SELECT enabled,account_info FROM wallet_payment_methods WHERE method_key=? LIMIT 1");
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $method = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$method) return;
        $enabled = (int) $method['enabled'] === 1 ? 0 : 1;
        if ($enabled === 1 && trim((string) $method['account_info']) === '') {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('admin_method_account_missing', $adminLanguage)]);
            return;
        }
        if ($enabled === 1 && $key === 'binance_pay' && !wallet_binance_is_configured()) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('admin_binance_config_missing', $adminLanguage)]);
            return;
        }
        $update = $db->prepare("UPDATE wallet_payment_methods SET enabled=? WHERE method_key=?");
        $update->bind_param('is', $enabled, $key);
        if (!$update->execute()) {
            $update->close();
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('admin_method_update_failed', $adminLanguage)]);
            return;
        }
        $update->close();
        // This single-row settings update runs in autocommit mode. Do not
        // leave a transaction open while rendering the admin deposit queue.
        wallet_show_admin($db, $chatId);
        return;
    }
    if ($action === 'approve' || $action === 'reject') {
        if (!wallet_is_admin($db, $userId)) {
            if ($callbackId !== '') {
                bot('answerCallbackQuery', [
                    'callback_query_id' => $callbackId,
                    'text' => wallet_ui_text('admin_action_only', $adminLanguage),
                    'show_alert' => true,
                ]);
            }
            return;
        }
        $depositId = (int) ($parts[2] ?? 0);
        $depositBeforeAction = wallet_get_deposit($db, $depositId);
        if (!$depositBeforeAction) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => wallet_ui_text('admin_deposit_not_found', $adminLanguage), 'show_alert' => true]);
            return;
        }
        if ((string) $depositBeforeAction['status'] !== 'pending') {
            $statusLabels = [
                'approved' => wallet_ui_text('admin_already_approved', $adminLanguage),
                'rejected' => wallet_ui_text('admin_already_rejected', $adminLanguage),
            ];
            $currentStatusMessage = $statusLabels[(string) $depositBeforeAction['status']] ?? wallet_ui_text('admin_not_pending', $adminLanguage);
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => $currentStatusMessage, 'show_alert' => true]);
            $staleMessageId = (int) ($GLOBALS['wallet_callback_message_id'] ?? 0);
            $staleChatId = (int) ($GLOBALS['wallet_callback_chat_id'] ?? 0);
            if ($staleMessageId > 0 && $staleChatId > 0) {
                bot('editMessageReplyMarkup', ['chat_id' => $staleChatId, 'message_id' => $staleMessageId, 'reply_markup' => json_encode(['inline_keyboard' => []])]);
            }
            return;
        }
        try {
            if ($action === 'approve') {
                $result = wallet_approve_deposit($db, $depositId, $userId);
                $deposit = wallet_get_deposit($db, $depositId);
                if ($deposit && empty($result['duplicate'])) {
                    $customerLanguage = wallet_ui_language_for_user((int) $deposit['user_id']);
                    $customerNoticeText = str_replace(
                        ['{id}', '{amount}', '{balance}'],
                        [
                            (string) $depositId,
                            wallet_format_display_currency((int) ($deposit['credited_amount_cents'] ?: ($deposit['actual_amount_cents'] ?: $deposit['amount_cents']))),
                            wallet_format_display_currency((int) $result['balance_cents']),
                        ],
                        wallet_ui_text('deposit_customer_approved', $customerLanguage)
                    );
                    $customerNotice = bot('sendMessage', [
                        'chat_id' => (int) $deposit['user_id'],
                        'text' => $customerNoticeText,
                    ]);
                    $customerNotified = is_object($customerNotice) && !empty($customerNotice->ok);
                    bot('sendMessage', [
                        'chat_id' => $chatId,
                        'text' => str_replace('{id}', (string) $depositId, wallet_ui_text(
                            $customerNotified ? 'admin_approved_notified' : 'admin_approved_notify_failed', $adminLanguage
                        )),
                    ]);
                } else {
                    bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('admin_approved_duplicate', $adminLanguage)]);
                }
            } else {
                wallet_reject_deposit($db, $depositId, $userId);
                $deposit = wallet_get_deposit($db, $depositId);
                $customerNotified = false;
                if ($deposit) {
                    $customerLanguage = wallet_ui_language_for_user((int) $deposit['user_id']);
                    $customerNotice = bot('sendMessage', [
                        'chat_id' => (int) $deposit['user_id'],
                        'text' => str_replace('{id}', (string) $depositId, wallet_ui_text('deposit_customer_rejected', $customerLanguage)),
                    ]);
                    $customerNotified = is_object($customerNotice) && !empty($customerNotice->ok);
                }
                bot('sendMessage', [
                    'chat_id' => $chatId,
                    'text' => str_replace('{id}', (string) $depositId, wallet_ui_text(
                        $customerNotified ? 'admin_rejected_notified' : 'admin_rejected_notify_failed', $adminLanguage
                    )),
                ]);
            }
            if ($callbackId !== '') {
                bot('answerCallbackQuery', [
                    'callback_query_id' => $callbackId,
                    'text' => wallet_ui_text($action === 'approve' ? 'admin_callback_approved' : 'admin_callback_rejected', $adminLanguage),
                ]);
            }
            $actionMessageId = (int) ($GLOBALS['wallet_callback_message_id'] ?? 0);
            $actionChatId = (int) ($GLOBALS['wallet_callback_chat_id'] ?? 0);
            if ($actionMessageId > 0 && $actionChatId > 0) {
                bot('editMessageReplyMarkup', ['chat_id' => $actionChatId, 'message_id' => $actionMessageId, 'reply_markup' => json_encode(['inline_keyboard' => []])]);
            }
        } catch (Throwable $e) {
            // Another administrator may have completed the opposite action after
            // our initial read. Report the committed state, not a misleading error.
            $latestDeposit = null;
            try {
                $latestDeposit = wallet_get_deposit($db, $depositId);
            } catch (Throwable $readError) {
                error_log('[wallet] Could not reload deposit after admin action conflict: ' . get_class($readError));
            }
            $latestStatus = (string) ($latestDeposit['status'] ?? '');
            $finalMessages = [
                'approved' => wallet_ui_text('admin_final_approved', $adminLanguage),
                'rejected' => wallet_ui_text('admin_final_rejected', $adminLanguage),
            ];
            $callbackMessage = $finalMessages[$latestStatus] ?? wallet_ui_text('admin_action_failed', $adminLanguage);
            if ($callbackId !== '') {
                bot('answerCallbackQuery', [
                    'callback_query_id' => $callbackId,
                    'text' => $callbackMessage,
                    'show_alert' => true,
                ]);
            }
            if ($latestStatus !== 'pending') {
                $actionMessageId = (int) ($GLOBALS['wallet_callback_message_id'] ?? 0);
                $actionChatId = (int) ($GLOBALS['wallet_callback_chat_id'] ?? 0);
                if ($actionMessageId > 0 && $actionChatId > 0) {
                    bot('editMessageReplyMarkup', ['chat_id' => $actionChatId, 'message_id' => $actionMessageId, 'reply_markup' => json_encode(['inline_keyboard' => []])]);
                }
            }
        }
        return;
    }
}

function wallet_is_private_chat(int $chatId, int $userId): bool
{
    return $chatId === $userId;
}

function wallet_message(mysqli $db, array &$rshq, $message, int $chatId, int $userId): bool
{
    // This dispatcher is called for every Telegram message. Ignore group and
    // supergroup traffic so wallet handling cannot swallow unrelated bot flows.
    if (!wallet_is_private_chat($chatId, $userId)) {
        return false;
    }
    $text = trim((string) ($message->text ?? ''));
    if ($text === '/walletadmin' && wallet_is_admin($db, $userId)) {
        wallet_show_admin($db, $chatId);
        return true;
    }
    $flow = $rshq['wallet_flow'][$userId] ?? null;
    if (!is_array($flow)) return false;
    if ($text === '/cancel') {
        if (($flow['step'] ?? '') === 'binance_pending') {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => 'طلب Binance Pay تم إنشاؤه أو قد يكون قيد الإنشاء. استخدم زر التحقق أولاً ولا تبدأ طلبًا جديدًا.']);
            return true;
        }
        unset($rshq['wallet_flow'][$userId]);
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chatId, 'text' => 'تم إلغاء طلب الشحن.']);
        return true;
    }
    $step = (string) ($flow['step'] ?? '');
    if (in_array((string) ($flow['method'] ?? ''), ['ccp', 'baridimob'], true)) {
        unset($rshq['wallet_flow'][$userId]);
        SETJSON($rshq);
        wallet_show_ccp_support($chatId);
        return true;
    }
    if (str_starts_with($step, 'chargily_') && (int) ($flow['payment_flow_version'] ?? 0) !== 2) {
        unset($rshq['wallet_flow'][$userId]);
        SETJSON($rshq);
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => "🔄 تم تحديث طرق الدفع. أعد اختيار وسيلة الدفع من المحفظة.\n\n💳 CIB / SATIM (تشمل البطاقة الذهبية): دفع إلكتروني.\n🏦 بريدي موب / CCP: عبر الإدارة فقط.",
            'parse_mode' => 'HTML',
        ]);
        return true;
    }
    if ($step === 'binance_pending') {
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => 'لديك طلب Binance Pay قائم. استخدم أزرار فتح الدفع أو التحقق في الرسالة السابقة.',
        ]);
        return true;
    }
    if (in_array($text, ['إلغاء التسجيل', 'رجوع'], true)) {
        if ($text === 'إلغاء التسجيل') {
            unset($rshq['wallet_flow'][$userId]);
            SETJSON($rshq);
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_cancelled'), 'reply_markup' => json_encode(wallet_chargily_remove_keyboard())]);
            return true;
        }
        if ($step === 'chargily_customer_email') {
            $flow['step'] = 'chargily_customer_phone';
            unset($flow['customer_email']);
            $rshq['wallet_flow'][$userId] = $flow;
            SETJSON($rshq);
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_phone_step'), 'parse_mode' => 'HTML', 'reply_markup' => json_encode(wallet_chargily_profile_keyboard('chargily_customer_phone'))]);
            return true;
        }
        if ($step === 'chargily_customer_name') {
            $flow['step'] = 'chargily_customer_email';
            unset($flow['customer_name']);
            $rshq['wallet_flow'][$userId] = $flow;
            SETJSON($rshq);
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_email_step'), 'parse_mode' => 'HTML', 'reply_markup' => json_encode(wallet_chargily_profile_keyboard('chargily_customer_email'))]);
            return true;
        }
        unset($rshq['wallet_flow'][$userId]);
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_back'), 'reply_markup' => json_encode(wallet_chargily_remove_keyboard())]);
        wallet_show_methods($db, $chatId, $userId);
        return true;
    }
    if ($step === 'chargily_customer_phone') {
        $contact = $message->contact ?? null;
        if (!$contact || !isset($contact->phone_number)) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_phone_share'), 'reply_markup' => json_encode(wallet_chargily_profile_keyboard('chargily_customer_phone'))]);
            return true;
        }
        if (isset($contact->user_id) && (int) $contact->user_id !== $userId) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_phone_wrong_user'), 'reply_markup' => json_encode(wallet_chargily_profile_keyboard('chargily_customer_phone'))]);
            return true;
        }
        $phoneInput = preg_replace('/[\\s().-]+/u', '', (string) $contact->phone_number) ?? '';
        if (preg_match('/^0[5-7][0-9]{8}$/', $phoneInput)) {
            $phone = '+213' . substr($phoneInput, 1);
        } elseif (preg_match('/^213[5-7][0-9]{8}$/', $phoneInput)) {
            $phone = '+' . $phoneInput;
        } elseif (preg_match('/^\\+?[1-9][0-9]{7,14}$/', $phoneInput)) {
            $phone = str_starts_with($phoneInput, '+') ? $phoneInput : '+' . $phoneInput;
        } else {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_phone_invalid'), 'reply_markup' => json_encode(wallet_chargily_profile_keyboard('chargily_customer_phone'))]);
            return true;
        }
        $flow['customer_phone'] = $phone;
        $flow['step'] = 'chargily_customer_email';
        $rshq['wallet_flow'][$userId] = $flow;
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_email_step'), 'parse_mode' => 'HTML', 'reply_markup' => json_encode(wallet_chargily_profile_keyboard('chargily_customer_email'))]);
        return true;
    }
    if ($step === 'chargily_customer_email') {
        $email = trim($text);
        if (strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_email_invalid'), 'reply_markup' => json_encode(wallet_chargily_profile_keyboard('chargily_customer_email'))]);
            return true;
        }
        $flow['customer_email'] = $email;
        $flow['step'] = 'chargily_customer_name';
        $rshq['wallet_flow'][$userId] = $flow;
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_name_step'), 'parse_mode' => 'HTML', 'reply_markup' => json_encode(wallet_chargily_profile_keyboard('chargily_customer_name'))]);
        return true;
    }
    if ($step === 'chargily_customer_name') {
        $name = trim(preg_replace('/[\\x00-\\x1F\\x7F]+/u', ' ', $text) ?? '');
        if (mb_strlen($name, 'UTF-8') < 2 || mb_strlen($name, 'UTF-8') > 120) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_name_invalid'), 'reply_markup' => json_encode(wallet_chargily_profile_keyboard('chargily_customer_name'))]);
            return true;
        }
        try {
            wallet_chargily_customer_profile_save($db, (int) $userId, $name, (string) ($flow['customer_email'] ?? ''), (string) ($flow['customer_phone'] ?? ''));
        } catch (Throwable $e) {
            error_log('[wallet] Chargily customer profile save failed: ' . get_class($e));
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_save_failed'), 'reply_markup' => json_encode(wallet_chargily_profile_keyboard('chargily_customer_name'))]);
            return true;
        }
        unset($flow['customer_name'], $flow['customer_email'], $flow['customer_phone']);
        $flow['step'] = 'chargily_dzd_amount';
        $rshq['wallet_flow'][$userId] = $flow;
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_saved'), 'parse_mode' => 'HTML', 'reply_markup' => json_encode(wallet_amount_keyboard())]);
        return true;
    }
    if ($step === 'stars_amount') {
        $lang = defined('USER_LANG') ? USER_LANG : 'ar';
        $digits = preg_replace('/[ ,٬]/u', '', $text);
        if (!is_string($digits) || !preg_match('/^[0-9]{1,9}$/', $digits)) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => t('stars_invalid', [], $lang)]);
            return true;
        }
        $stars = (int) $digits;
        if ($stars < WALLET_STARS_PER_USD || $stars > WALLET_STARS_MAX) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => t('stars_invalid', [], $lang)]);
            return true;
        }
        $usdCents = wallet_stars_to_usd_cents($stars); // 150 stars = 100 cents = $1
        $flow = $rshq['wallet_flow'][$userId] ?? [];
        $nonce = strtolower((string) ($flow['nonce'] ?? ''));
        if (!preg_match('/^[a-f0-9]{32}$/D', $nonce)) {
            $nonce = bin2hex(random_bytes(16));
        }
        $flow['nonce'] = $nonce;
        $flow['stars'] = $stars;
        $flow['actual_cents'] = $usdCents;
        $flow['requested_cents'] = $usdCents;
        $flow['step'] = 'stars_invoice';
        $rshq['wallet_flow'][$userId] = $flow;
        SETJSON($rshq);
        $usdDisplay = sprintf('%.2f', $usdCents / 100);
        $invoicePayload = 'stars_payment|' . $stars . '|' . (int) $userId . '|' . $nonce;
        // Telegram verifies the XTR invoice before the wallet is credited.
        try {
            $invoiceTitle = t('stars_invoice_title', [], $lang);
            $invoiceDescription = t('stars_invoice_desc', ['stars' => $stars, 'usd' => $usdDisplay], $lang);
            $invoiceLabel = t('stars_invoice_label', ['stars' => $stars], $lang);
            $result = bot('sendInvoice', [
                'chat_id' => $chatId,
                'title' => $invoiceTitle,
                'description' => $invoiceDescription,
                'payload' => $invoicePayload,
                'provider_token' => '',
                'currency' => 'XTR',
                'prices' => json_encode(
                    [['label' => $invoiceLabel, 'amount' => $stars]],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                ),
                // Telegram requires the Pay button first; the cancel action can
                // safely sit directly beneath it on the same invoice message.
                'reply_markup' => json_encode(['inline_keyboard' => [
                    [[
                        'text' => t('stars_pay_button', ['stars' => $stars], $lang),
                        'pay' => true,
                    ]],
                    [[
                        'text' => t('btn_cancel', [], $lang),
                        'callback_data' => 'w|cancel',
                    ]],
                ]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            $invoiceAccepted = (is_object($result) && ($result->ok ?? false) === true) || $result === true;
            if (!$invoiceAccepted) {
                bot('sendMessage', ['chat_id' => $chatId, 'text' => t('stars_error', [], $lang)]);
            }
        } catch (Throwable $e) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => t('stars_error', [], $lang)]);
        }
        return true;
    }
    if ($step === 'chargily_dzd_amount') {
        $digits = preg_replace('/[ ,٬]/u', '', $text);
        if (!is_string($digits) || !preg_match('/^[0-9]{1,9}$/', $digits)) {
            $lang = defined('USER_LANG') ? USER_LANG : 'ar';
            bot('sendMessage', ['chat_id' => $chatId, 'text' => t('amount_invalid_dzd', [], $lang)]);
            return true;
        }
        $dzd = (int) $digits;

        // Validate and convert before creating a remote checkout. Otherwise an
        // invalid DZD amount can leave an orphaned Chargily invoice and throw
        // after the provider has already accepted the request.
        try {
            $usdCents = wallet_dzd_to_usd_cents($dzd);
        } catch (InvalidArgumentException $e) {
            bot('sendMessage', [
                'chat_id' => $chatId,
                'text' => str_replace('{rate}', wallet_local_rate_display(), wallet_ui_text('amount_invalid_dzd')),
            ]);
            return true;
        } catch (Throwable $e) {
            error_log('[wallet] Chargily DZD conversion unavailable: ' . get_class($e));
            bot('sendMessage', [
                'chat_id' => $chatId,
                'text' => wallet_ui_text('cib_exchange_unavailable'),
            ]);
            return true;
        }
        if ($usdCents > 100000000) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('amount_over_limit')]);
            return true;
        }

        $orderId = 'KILWA-' . (int) $userId . '-' . substr(hash('sha256', microtime(true)), 0, 12);
        $pm = (string) ($flow['chargily_payment_method'] ?? 'edahabia');
        $pmLabel = 'CIB / SATIM';
        $customer = wallet_chargily_ensure_customer($db, (int) $userId);
        if (!$customer['ok']) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('cib_customer_unavailable')]);
            return true;
        }
        try {
            wallet_chargily_checkout_intent_create($db, (int) $userId, $orderId, $dzd, $usdCents, $pm);
        } catch (Throwable $e) {
            error_log('[wallet] Chargily checkout intent creation failed: ' . get_class($e));
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('cib_intent_failed')]);
            return true;
        }

        $result = chargily_create_checkout($dzd, $orderId, 'شحن محفظة الدولار (' . $pmLabel . ')', $pm, (string) $customer['customer_id']);
        if (!$result['ok']) {
            try { wallet_chargily_checkout_mark_failed($db, $orderId); }
            catch (Throwable $e) { error_log('[wallet] Chargily failed-intent update failed: ' . get_class($e)); }
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('cib_invoice_failed')]);
            return true;
        }
        try {
            wallet_chargily_checkout_attach($db, $orderId, (string) $result['checkout_id']);
        } catch (Throwable $e) {
            error_log('[wallet] Chargily checkout link persistence failed: ' . get_class($e));
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('cib_invoice_link_error')]);
            return true;
        }
        $flow['actual_dzd'] = $dzd;
        $flow['requested_cents'] = $usdCents;
        $flow['actual_cents'] = $usdCents;
        $flow['chargily_checkout_id'] = (string) $result['checkout_id'];
        $flow['chargily_payment_url'] = (string) $result['payment_url'];
        $flow['step'] = 'chargily_pending_payment';
        $rshq['wallet_flow'][$userId] = $flow;
        SETJSON($rshq);
        $kb = [
            [['text' => wallet_ui_text('cib_pay_button'), 'url' => (string) $result['payment_url']]],
            [['text' => wallet_ui_text('cib_cancel'), 'callback_data' => 'w|cancel']],
        ];
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => str_replace(['{dzd}', '{usd}', '{method}', '{order}'], [wallet_format_dzd($dzd), wallet_format_display_currency($flow['requested_cents']), htmlspecialchars($pmLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), htmlspecialchars($orderId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')], wallet_ui_text('cib_invoice_created')),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => $kb]),
        ]);
        return true;
    }
    if ($step === 'local_dzd_amount') {
        $digits = preg_replace('/[ ,٬]/u', '', $text);
        if (!is_string($digits) || !preg_match('/^[0-9]{1,9}$/', $digits)) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('amount_invalid_local')]);
            return true;
        }
        $dzd = (int) $digits;
        try { $usdCents = wallet_dzd_to_usd_cents($dzd); }
        catch (Throwable $e) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => str_replace('{rate}', (string) wallet_local_exchange_rate(), wallet_ui_text('amount_local_min'))]);
            return true;
        }
        if ($usdCents > 100000000) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('amount_over_limit')]);
            return true;
        }
        $flow['actual_dzd'] = $dzd;
        $flow['requested_cents'] = $usdCents;
        $flow['actual_cents'] = $usdCents;
        $flow['step'] = (string) ($flow['method'] ?? '') === 'baridimob' ? 'reference' : 'proof';
        $rshq['wallet_flow'][$userId] = $flow;
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chatId, 'text' => (string) $flow['method'] === 'baridimob'
            ? wallet_ui_text('baridi_reference_prompt')
            : wallet_ui_text('ccp_proof_prompt')]);
        return true;
    }
    if ($step === 'requested_amount' || $step === 'actual_amount') {
        try {
            $amount = wallet_parse_cents($text);
            if ($amount < 100) throw new InvalidArgumentException('الحد الأدنى دولار واحد.');
            if ($amount > 100000000) throw new InvalidArgumentException('المبلغ أكبر من الحد.');
        } catch (Throwable $e) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('amount_invalid_usd')]);
            return true;
        }
        if ($step === 'requested_amount') {
            $flow['requested_cents'] = $amount;
            if (($flow['method'] ?? '') === 'binance_pay') {
                if (!wallet_binance_is_configured()) {
                    bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('binance_create_failed')]);
                    return true;
                }
                $binanceEnabled = false;
                foreach (wallet_payment_methods($db, true) as $activeMethod) {
                    if ($activeMethod['method_key'] === 'binance_pay') {
                        $binanceEnabled = true;
                        break;
                    }
                }
                if (!$binanceEnabled) {
                    bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('binance_disabled')]);
                    return true;
                }
                $tradeNo = (string) ($flow['merchant_trade_no'] ?? '');
                if ($tradeNo === '') {
                    $tradeNo = binance_pay_generate_trade_no();
                    $flow['merchant_trade_no'] = $tradeNo;
                }
                $flow['step'] = 'binance_pending';
                $rshq['wallet_flow'][$userId] = $flow;
                SETJSON($rshq);
                try {
                    $localOrder = binance_pay_create_order_intent($db, $userId, $amount, $tradeNo);
                    $checkoutUrl = (string) ($localOrder['checkout_url'] ?? '');
                    if ($checkoutUrl === '') {
                        $checkout = binance_pay_create_usdt_order(
                            (string) BINANCE_PAY_API_KEY,
                            (string) BINANCE_PAY_SECRET_KEY,
                            $tradeNo,
                            $amount,
                            (string) BINANCE_PAY_WEBHOOK_URL
                        );
                        binance_pay_attach_checkout($db, $checkout);
                        $checkoutUrl = (string) $checkout['checkout_url'];
                    }
                    wallet_send_binance_checkout($chatId, $tradeNo, $checkoutUrl);
                } catch (Throwable $e) {
                    wallet_send_binance_checkout($chatId, $tradeNo, '');
                    bot('sendMessage', [
                        'chat_id' => $chatId,
                        'text' => wallet_ui_text('binance_keep_order'),
                    ]);
                }
                return true;
            }
            $flow['step'] = 'actual_amount';
            $rshq['wallet_flow'][$userId] = $flow;
            SETJSON($rshq);
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('actual_amount_prompt')]);
        } else {
            if ($amount > (int) ($flow['requested_cents'] ?? 0)) {
                bot('sendMessage', [
                    'chat_id' => $chatId,
                    'text' => wallet_ui_text('actual_amount_exceeds'),
                ]);
                return true;
            }
            $flow['actual_cents'] = $amount;
            $flow['step'] = 'reference';
            $rshq['wallet_flow'][$userId] = $flow;
            SETJSON($rshq);
            $referencePrompt = (string) ($flow['method'] ?? '') === 'usdt_trc20'
                ? wallet_ui_text('txid_prompt')
                : wallet_ui_text('reference_prompt');
            bot('sendMessage', ['chat_id' => $chatId, 'text' => $referencePrompt]);
        }
        return true;
    }
    if ($step === 'chargily_pending_payment') {
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => wallet_ui_text('cib_pending'),
        ]);
        return true;
    }
    if ($step === 'chargily_await_proof') {
        $photos = $message->photo ?? null;
        if (!is_array($photos) || count($photos) === 0) {
            $lang = defined('USER_LANG') ? USER_LANG : 'ar';
            bot('sendMessage', ['chat_id' => $chatId, 'text' => t('review_data', [], $lang)]);
            return true;
        }
        $lastPhoto = $photos[count($photos) - 1] ?? null;
        $fileId = is_object($lastPhoto) ? (string) ($lastPhoto->file_id ?? '') : (string) ($lastPhoto['file_id'] ?? '');
        if ($fileId === '') {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('proof_image_error')]);
            return true;
        }
        $flow['proof_file_id'] = $fileId;
        $flow['step'] = 'acknowledge';
        $rshq['wallet_flow'][$userId] = $flow;
        SETJSON($rshq);
        $method = (string) ($flow['method'] ?? '');
        $pmLabel = 'CIB / SATIM';
        $invId = (string) ($flow['chargily_checkout_id'] ?? '');
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => str_replace(['{method}', '{dzd}', '{usd}', '{invoice}'], [htmlspecialchars($pmLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), wallet_format_dzd((int) $flow['actual_dzd']), wallet_format_display_currency((int) $flow['actual_cents']), htmlspecialchars($invId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')], wallet_ui_text('cib_proof_review')),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => wallet_ui_text('acknowledge'), 'callback_data' => 'w|ack']],
                [['text' => wallet_ui_text('cancel'), 'callback_data' => 'w|cancel']],
            ]]),
        ]);
        return true;
    }
    if ($step === 'reference') {
        if ((string) ($flow['method'] ?? '') === 'baridimob') {
            if (!preg_match('/^[0-9]{6,32}$/', $text)) {
                bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('baridi_reference_invalid')]);
                return true;
            }
        } elseif ((string) ($flow['method'] ?? '') === 'ccp') {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('ccp_no_reference')]);
            return true;
        } elseif ($text === '' || mb_strlen($text) > 160) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('reference_invalid')]);
            return true;
        }
        if ((string) ($flow['method'] ?? '') === 'usdt_trc20') {
            try {
                $text = tron_usdt_normalize_transaction_id($text);
            } catch (InvalidArgumentException $e) {
                bot('sendMessage', [
                    'chat_id' => $chatId,
                    'text' => wallet_ui_text('txid_invalid'),
                ]);
                return true;
            }
        }
        $flow['reference'] = $text;
        $flow['step'] = 'proof';
        $rshq['wallet_flow'][$userId] = $flow;
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('proof_prompt')]);
        return true;
    }
    if ($step === 'proof') {
        $photos = $message->photo ?? [];
        if (!is_array($photos) || !$photos) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('proof_as_photo')]);
            return true;
        }
        $lastPhoto = $photos[count($photos) - 1] ?? null;
        $fileId = is_object($lastPhoto) ? (string) ($lastPhoto->file_id ?? '') : (string) ($lastPhoto['file_id'] ?? '');
        if ($fileId === '') {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('proof_image_error')]);
            return true;
        }
        $flow['proof_file_id'] = $fileId;
        $flow['step'] = 'acknowledge';
        $rshq['wallet_flow'][$userId] = $flow;
        SETJSON($rshq);
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => wallet_ui_text('review_title') . "\n" . wallet_ui_text('review_transferred') . ' ' . (in_array((string) $flow['method'], ['baridimob', 'ccp'], true)
                ? wallet_format_dzd((int) $flow['actual_dzd']) . "\n" . wallet_ui_text('review_expected') . ' ' . wallet_format_display_currency((int) $flow['actual_cents'])
                : wallet_format_display_currency((int) $flow['actual_cents']))
                . "\n" . wallet_ui_text('review_reference') . ' ' . ($flow['reference'] !== '' ? htmlspecialchars((string) $flow['reference'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : wallet_ui_text('review_ccp_not_required'))
                . "\n\n" . wallet_ui_text('deposit_admin_review'),
            'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => wallet_ui_text('acknowledge'), 'callback_data' => 'w|ack']],
                [['text' => wallet_ui_text('cancel'), 'callback_data' => 'w|cancel']],
            ]]),
        ]);
        return true;
    }
    if ($step === 'acknowledge') {
        bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('generic_review')]);
        return true;
    }
    return false;
}
 . intdiv($absolute, 100) . '.' . str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
}

/**
 * Format a USD-cent amount in the active user's display currency.
 * Ledger values remain USD cents; this function only changes presentation.
 */
function wallet_format_display_currency(int $usdCents, ?string $currency = null): string
{
    $currency = $currency ?? (string) ($GLOBALS['ACTIVE_USER_CURRENCY'] ?? 'USD');
    if ($currency !== 'DZD') return wallet_format_display_currency($usdCents);

    $rate = wallet_local_exchange_rate();
    $negative = $usdCents < 0;
    $absolute = abs($usdCents);
    $wholeDzd = intdiv($absolute, 100) * $rate;
    $fractionDzd = intdiv(($absolute % 100) * $rate + 50, 100);
    $dzd = $wholeDzd + $fractionDzd;
    return ($negative ? '-' : '') . wallet_format_dzd($dzd);
}

function wallet_env_value(string $name): string
{
    $value = getenv($name);
    if ($value === false && isset($_ENV[$name])) $value = $_ENV[$name];
    if ($value === false || !is_scalar($value)) return '';
    return trim((string) $value);
}

/**
 * Add a wallet column safely when multiple webhook workers bootstrap together.
 * MySQL error 1060 is tolerated only after INFORMATION_SCHEMA confirms the column exists.
 */
function wallet_ensure_column(mysqli $db, string $table, string $column, string $definition): void
{
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $table) || !preg_match('/^[a-zA-Z0-9_]+$/', $column)) {
        throw new InvalidArgumentException('اسم حقل مخطط المحفظة غير صالح.');
    }
    $check = $db->prepare("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1");
    if (!$check) throw new RuntimeException('تعذر فحص مخطط المحفظة.');
    $check->bind_param('ss', $table, $column);
    if (!$check->execute()) {
        $check->close();
        throw new RuntimeException('تعذر فحص مخطط المحفظة.');
    }
    $exists = (bool) $check->get_result()->fetch_assoc();
    $check->close();
    if ($exists) return;

    if ($db->query("ALTER TABLE `{$table}` ADD COLUMN {$definition}")) return;
    $alterError = (int) $db->errno;
    if ($alterError !== 1060) {
        throw new RuntimeException('تعذر تحديث مخطط المحفظة: ' . $db->error);
    }

    // Another worker may have added this exact column after our first check.
    $verify = $db->prepare("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1");
    if (!$verify) throw new RuntimeException('تعذر التحقق من تحديث مخطط المحفظة.');
    $verify->bind_param('ss', $table, $column);
    if (!$verify->execute()) {
        $verify->close();
        throw new RuntimeException('تعذر التحقق من تحديث مخطط المحفظة.');
    }
    $existsAfterRace = (bool) $verify->get_result()->fetch_assoc();
    $verify->close();
    if (!$existsAfterRace) {
        throw new RuntimeException('تعذر تحديث مخطط المحفظة بعد تعارض متزامن.');
    }
}

/** Build owner-provided local receiving details from Railway variables only. */
// Display without explicitly mentioning "Chargily" in the label
function wallet_local_payment_account_info(string $methodKey): string
{
    if ($methodKey === 'baridimob') {
        $account = wallet_env_value('BARIDIMOB_ACCOUNT');
        return preg_match('/^[0-9]{16,24}$/', $account) ? $account : '';
    }
    if ($methodKey === 'ccp') {
        $number = wallet_env_value('CCP_ACCOUNT_NUMBER');
        $key = wallet_env_value('CCP_KEY') ?: wallet_env_value('CCP_ACCOUNT_KEY');
        $first = wallet_env_value('CCP_BENEFICIARY_FIRST_NAME');
        $last = wallet_env_value('CCP_BENEFICIARY_LAST_NAME');
        if (!preg_match('/^[0-9]{6,12}$/', $number)
            || !preg_match('/^[0-9]{1,3}$/', $key)
            || $first === '' || $last === ''
            || mb_strlen($first) > 40 || mb_strlen($last) > 40
            || preg_match('/[\x00-\x1F\x7F]/', $first . $last)) {
            return '';
        }
        return $number . ' (Clé: ' . $key . ')' . PHP_EOL . "الاسم: " . $first . ' ' . $last;
    }
    return '';
}

function wallet_bootstrap(mysqli $db): void
{
    $check = $db->prepare("SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='wallet_meta' LIMIT 1");
    if (!$check) throw new RuntimeException('تعذر فحص إصدار المحفظة.');
    $check->execute();
    $metaExists = (bool) $check->get_result()->fetch_assoc();
    $check->close();
    // Run every CREATE TABLE IF NOT EXISTS on each bootstrap. A version marker
    // must never skip creation of a table missing from a partially migrated DB.
    $statements = [
        "CREATE TABLE IF NOT EXISTS wallet_meta (
            meta_key VARCHAR(64) NOT NULL PRIMARY KEY,
            meta_value VARCHAR(255) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS wallet_accounts (
            user_id BIGINT NOT NULL PRIMARY KEY,
            balance_cents BIGINT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT chk_wallet_nonnegative CHECK (balance_cents >= 0)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS wallet_ledger (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT NOT NULL,
            entry_type VARCHAR(24) NOT NULL,
            amount_cents BIGINT NOT NULL,
            balance_after_cents BIGINT NOT NULL,
            idempotency_key VARCHAR(120) NOT NULL,
            source_type VARCHAR(32) NOT NULL,
            source_ref VARCHAR(120) NOT NULL DEFAULT '',
            note VARCHAR(255) NOT NULL DEFAULT '',
            actor_id BIGINT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_wallet_idempotency (idempotency_key),
            KEY idx_wallet_user_created (user_id, created_at),
            KEY idx_wallet_source (source_type, source_ref)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS wallet_deposits (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT NOT NULL,
            amount_cents BIGINT NOT NULL,
            payment_method VARCHAR(32) NOT NULL,
            payment_reference VARCHAR(160) NOT NULL DEFAULT '',
            proof_file_id VARCHAR(255) NOT NULL DEFAULT '',
            status VARCHAR(16) NOT NULL DEFAULT 'pending',
            actual_amount_cents BIGINT NOT NULL DEFAULT 0,
            actual_amount_dzd BIGINT NOT NULL DEFAULT 0,
            exchange_rate_dzd_per_usd INT NOT NULL DEFAULT 0,
            credited_amount_cents BIGINT NOT NULL DEFAULT 0,
            acknowledged TINYINT(1) NOT NULL DEFAULT 0,
            idempotency_key VARCHAR(120) NOT NULL,
            reviewed_by BIGINT NULL,
            reviewed_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_wallet_deposit_idem (idempotency_key),
            KEY idx_wallet_deposit_user (user_id, created_at),
            KEY idx_wallet_deposit_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS wallet_payment_methods (
            method_key VARCHAR(32) NOT NULL PRIMARY KEY,
            label VARCHAR(64) NOT NULL,
            account_info VARCHAR(255) NOT NULL DEFAULT '',
            instructions TEXT NOT NULL,
            enabled TINYINT(1) NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS wallet_deposit_reference_guard (
            method_key VARCHAR(32) NOT NULL,
            reference_hash CHAR(64) NOT NULL,
            deposit_id BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (method_key, reference_hash),
            UNIQUE KEY uq_wallet_reference_deposit (deposit_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    ];
    foreach ($statements as $sql) {
        if (!$db->query($sql)) {
            throw new RuntimeException('تعذر تجهيز جداول المحفظة بالدولار: ' . $db->error);
        }
    }
    if (!$db->query("CREATE TABLE IF NOT EXISTS wallet_chargily_checkouts (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        checkout_id VARCHAR(80) NULL,
        order_id VARCHAR(120) NOT NULL,
        user_id BIGINT NOT NULL,
        amount_dzd BIGINT NOT NULL,
        credit_amount_cents BIGINT NOT NULL,
        currency VARCHAR(8) NOT NULL DEFAULT 'DZD',
        payment_method VARCHAR(24) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'creating',
        paid_at DATETIME NULL,
        credited_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_chargily_checkout_id (checkout_id),
        UNIQUE KEY uq_chargily_order_id (order_id),
        KEY idx_chargily_user_created (user_id, created_at),
        KEY idx_chargily_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")) {
        throw new RuntimeException('تعذر تجهيز سجل فواتير مزود الدفع.');
    }
    wallet_ensure_column($db, 'wallet_chargily_checkouts', 'deposit_id',
        'deposit_id BIGINT UNSIGNED NULL');
    if (!$db->query("CREATE TABLE IF NOT EXISTS wallet_chargily_customers (
        user_id BIGINT NOT NULL PRIMARY KEY,
        full_name VARCHAR(120) NOT NULL,
        email VARCHAR(190) NOT NULL,
        phone VARCHAR(24) NOT NULL,
        chargily_customer_id VARCHAR(80) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")) {
        throw new RuntimeException('تعذر تجهيز بيانات عملاء مزود الدفع.');
    }
    // Additive compatibility for older databases; safe under concurrent webhook bootstrap.
    wallet_ensure_column($db, 'wallet_deposits', 'actual_amount_cents',
        'actual_amount_cents BIGINT NOT NULL DEFAULT 0');
    wallet_ensure_column($db, 'wallet_deposits', 'actual_amount_dzd',
        'actual_amount_dzd BIGINT NOT NULL DEFAULT 0');
    wallet_ensure_column($db, 'wallet_deposits', 'exchange_rate_dzd_per_usd',
        'exchange_rate_dzd_per_usd INT NOT NULL DEFAULT 0');
    wallet_ensure_column($db, 'wallet_deposits', 'credited_amount_cents',
        'credited_amount_cents BIGINT NOT NULL DEFAULT 0');
    wallet_ensure_column($db, 'wallet_deposits', 'acknowledged',
        'acknowledged TINYINT(1) NOT NULL DEFAULT 0');

    // Payment credentials stay internal; public labels do not expose the provider name.
    // CCP / BaridiMob is support-assisted and never creates an online checkout.
    $seeds = [
        ['binance_pay', 'Binance Pay', wallet_env_value('BINANCE_PAY_ID'), wallet_env_value('BINANCE_PAY_INSTRUCTIONS')],
        ['bybit', 'Bybit', wallet_env_value('BYBIT_PAY_ID'), wallet_env_value('BYBIT_PAY_INSTRUCTIONS')],
        ['usdt_trc20', 'USDT TRC20', wallet_env_value('USDT_TRC20_ADDRESS'), wallet_env_value('USDT_TRC20_INSTRUCTIONS')],
        ['chargily_cib', '💳 CIB / SATIM', wallet_env_value('CHARGLILY_CIB_INSTRUCTIONS') ?: 'الدفع الإلكتروني باستخدام بطاقة CIB / SATIM عبر رابط الدفع الآمن.', wallet_env_value('CHARGLILY_CIB_INSTRUCTIONS') ?: 'الدفع الإلكتروني باستخدام بطاقة CIB / SATIM عبر رابط الدفع الآمن.'],
        ['telegram_stars', 'Telegram Stars', 'telegram-stars', 'Telegram Stars verified payment']
    ];
    $seed = $db->prepare("INSERT IGNORE INTO wallet_payment_methods (method_key,label,account_info,instructions,enabled) VALUES (?,?,?,?,?)");
    $refresh = $db->prepare("UPDATE wallet_payment_methods
        SET label=?,
            account_info=CASE WHEN method_key IN ('baridimob','ccp') THEN ?
                WHEN ?<>'' THEN ? ELSE account_info END,
            instructions=IF(?<>'',?,instructions)
        WHERE method_key=?");
    if (!$seed || !$refresh) throw new RuntimeException('تعذر تجهيز وسائل الدفع.');
    foreach ($seeds as [$methodKey, $label, $accountInfo, $instructions]) {
        $enabled = 0; // Require an explicit admin enable action after reviewing the configured destination.
        $seed->bind_param('ssssi', $methodKey, $label, $accountInfo, $instructions, $enabled);
        if (!$seed->execute()) throw new RuntimeException('تعذر تسجيل وسيلة الدفع.');
        $refresh->bind_param('sssssss', $label, $accountInfo, $accountInfo, $accountInfo, $instructions, $instructions, $methodKey);
        if (!$refresh->execute()) throw new RuntimeException('تعذر تحديث وسيلة الدفع.');
    }
    $seed->close();
    $refresh->close();

    tron_usdt_bootstrap($db);

    if (!$db->query("INSERT INTO wallet_meta (meta_key, meta_value) VALUES ('schema_version','2') ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value)")) {
        throw new RuntimeException('تعذر حفظ إصدار مخطط المحفظة.');
    }
}

/**
 * Chargily Pay integration (دعم CCP و BaridiMob عبر مزود الدفع).
 * يحتفظ بنفس البنية والأزرار الملونة الخاصة بالبوت.
 */

function chargily_is_configured(): bool
{
    return trim((string) CHARGLILY_SECRET_KEY) !== '' && trim((string) CHARGLILY_PUBLIC_KEY) !== '';
}

function chargily_base_url(): string
{
    // CHARGLILY_BASE_URL already includes the API version (/api/v2 or /test/api/v2).
    return rtrim(trim((string) CHARGLILY_BASE_URL), '/');
}

/** Join the configured API base and endpoint with exactly one slash. */
function chargily_build_url(string $baseUrl, string $path): string
{
    $base = rtrim(trim($baseUrl), '/');
    $endpoint = ltrim(trim($path), '/');
    return $base . ($endpoint === '' ? '' : '/' . $endpoint);
}

/** Extract a concise provider error without returning raw response bodies. */
function chargily_provider_error(array $data, int $httpCode): string
{
    $message = '';
    foreach (['message', 'error_description', 'error'] as $key) {
        if (!array_key_exists($key, $data)) continue;
        $value = $data[$key];
        if (is_string($value) || is_numeric($value)) {
            $message = trim((string) $value);
        } elseif (is_array($value)) {
            $message = (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if ($message !== '') break;
    }
    if ($message === '' && isset($data['errors']) && is_array($data['errors'])) {
        $message = (string) json_encode($data['errors'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $message = trim(preg_replace('/[\\x00-\\x1F\\x7F]+/u', ' ', strip_tags($message)) ?? '');
    if ($message === '') $message = 'لم يوضح المزود سبب الرفض.';
    if (function_exists('mb_substr')) $message = mb_substr($message, 0, 300, 'UTF-8');
    else $message = substr($message, 0, 300);
    return 'رفضت مزود الدفع الطلب (HTTP ' . $httpCode . '): ' . $message;
}

function chargily_request(string $method, string $path, ?array $body = null, array $extraHeaders = []): array
{
    if (!chargily_is_configured()) {
        return ['ok' => false, 'error' => 'خدمة الدفع الإلكتروني غير مهيأة حاليًا.'];
    }
    $url = chargily_build_url(chargily_base_url(), $path);
    $headers = [
        'Accept: application/json',
        'Content-Type: application/json',
        'Authorization: Bearer ' . (string) CHARGLILY_SECRET_KEY,
        'X-Chargily-Public-Key: ' . (string) CHARGLILY_PUBLIC_KEY,
    ];
    foreach ($extraHeaders as $k => $v) {
        $headers[] = $k . ': ' . $v;
    }
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    if ($method !== 'GET' && $body !== null) {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    } elseif ($method === 'DELETE') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
    }
    $response = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    if ($response === false) {
        error_log('[chargily] transport failure ' . json_encode([
            'method' => strtoupper($method), 'path' => $path, 'http_code' => $httpCode,
            'error' => $curlError,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return ['ok' => false, 'error' => 'تعذر الاتصال بخدمة مزود الدفع. حاول لاحقًا.', 'http_code' => $httpCode];
    }
    $decoded = json_decode($response, true);
    if (!is_array($decoded)) {
        error_log('[chargily] invalid response ' . json_encode([
            'method' => strtoupper($method), 'path' => $path, 'http_code' => $httpCode,
            'response_bytes' => strlen($response),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return ['ok' => false, 'error' => 'أعادت مزود الدفع استجابة غير مفهومة (HTTP ' . $httpCode . ').', 'http_code' => $httpCode];
    }
    if ($httpCode < 200 || $httpCode >= 300) {
        $providerError = chargily_provider_error($decoded, $httpCode);
        error_log('[chargily] API rejected request ' . json_encode([
            'method' => strtoupper($method), 'path' => $path, 'http_code' => $httpCode,
            'provider_error' => $providerError,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return ['ok' => false, 'error' => $providerError, 'http_code' => $httpCode];
    }
    return ['ok' => true, 'http_code' => $httpCode, 'data' => $decoded];
}

function wallet_chargily_profile_keyboard(string $step): array
{
    $rows = [];
    if ($step === 'chargily_customer_phone') {
        $rows[] = [['text' => '📱 مشاركة رقم الهاتف', 'request_contact' => true]];
    }
    $rows[] = [['text' => 'رجوع']];
    $rows[] = [['text' => 'إلغاء التسجيل']];
    return ['keyboard' => $rows, 'resize_keyboard' => true, 'one_time_keyboard' => false, 'is_persistent' => true];
}

function wallet_chargily_remove_keyboard(): array
{
    return ['remove_keyboard' => true];
}

/** Load the customer's saved Chargily billing profile. */
function wallet_chargily_customer_profile(mysqli $db, int $userId): ?array
{
    $stmt = $db->prepare('SELECT full_name,email,phone,chargily_customer_id FROM wallet_chargily_customers WHERE user_id=? LIMIT 1');
    if (!$stmt) throw new RuntimeException('تعذر قراءة بيانات العميل.');
    $stmt->bind_param('i', $userId);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر قراءة بيانات العميل.'); }
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

/** Save a validated billing profile without exposing it in logs or bot messages. */
function wallet_chargily_customer_profile_save(mysqli $db, int $userId, string $name, string $email, string $phone): void
{
    $stmt = $db->prepare("INSERT INTO wallet_chargily_customers (user_id,full_name,email,phone) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE full_name=VALUES(full_name),email=VALUES(email),phone=VALUES(phone)");
    if (!$stmt) throw new RuntimeException('تعذر حفظ بيانات العميل.');
    $stmt->bind_param('isss', $userId, $name, $email, $phone);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر حفظ بيانات العميل.'); }
    $stmt->close();
}

/** Create and persist a Chargily customer once, then reuse its ID for later checkouts. */
function wallet_chargily_ensure_customer(mysqli $db, int $userId): array
{
    $profile = wallet_chargily_customer_profile($db, $userId);
    if (!$profile) return ['ok' => false, 'error' => 'بيانات العميل غير مكتملة. أعد اختيار وسيلة الدفع.'];
    $customerId = trim((string) ($profile['chargily_customer_id'] ?? ''));
    if ($customerId !== '') return ['ok' => true, 'customer_id' => $customerId];

    $created = chargily_request('POST', '/customers', [
        'name' => (string) $profile['full_name'],
        'email' => (string) $profile['email'],
        'phone' => (string) $profile['phone'],
    ]);
    if (!$created['ok']) return $created;
    $customerId = trim((string) ($created['data']['id'] ?? ''));
    if ($customerId === '') return ['ok' => false, 'error' => 'لم تُرجع مزود الدفع معرّف العميل.'];

    $save = $db->prepare('UPDATE wallet_chargily_customers SET chargily_customer_id=? WHERE user_id=?');
    if (!$save) return ['ok' => false, 'error' => 'تعذر حفظ معرّف العميل لدى مزود الدفع.'];
    $save->bind_param('si', $customerId, $userId);
    $ok = $save->execute();
    $save->close();
    if (!$ok) return ['ok' => false, 'error' => 'تعذر حفظ معرّف العميل لدى مزود الدفع.'];
    return ['ok' => true, 'customer_id' => $customerId];
}

/** Chargily Pay API v2 requires the ISO currency code in lowercase. */
function chargily_currency(): string
{
    return 'dzd';
}

function chargily_create_checkout(int $amountDzd, string $orderId, string $description, string $paymentMethod, string $customerId): array
{
    if ($amountDzd < 100) {
        return ['ok' => false, 'error' => 'المبلغ الأقل لشحن الرصيد هو 100 دج.'];
    }
    $successUrl = trim((string) CHARGLILY_PAY_SUCCESS_URL);
    $cancelUrl = trim((string) CHARGLILY_PAY_CANCEL_URL);
    $webhookUrl = defined('CHARGLILY_WEBHOOK_URL') ? trim((string) CHARGLILY_WEBHOOK_URL) : wallet_env_value('CHARGLILY_WEBHOOK_URL');
    $body = [
        'amount' => $amountDzd,
        'currency' => chargily_currency(),
        'description' => $description,
        'payment_method' => $paymentMethod,
        'customer_id' => $customerId,
        'metadata' => ['order_id' => $orderId],
    ];
    if ($successUrl !== '') {
        $body['success_url'] = $successUrl;
    }
    if ($cancelUrl !== '') {
        $body['failure_url'] = $cancelUrl;
    }
    if ($webhookUrl !== '') {
        $body['webhook_endpoint'] = $webhookUrl;
    }
    $result = chargily_request('POST', '/checkouts', $body);
    if (!$result['ok']) {
        return $result;
    }
    $data = $result['data'] ?? [];
    $checkoutId = trim((string) ($data['id'] ?? ''));
    $paymentUrl = trim((string) ($data['url'] ?? $data['checkout_url'] ?? ''));
    if ($checkoutId === '' || !filter_var($paymentUrl, FILTER_VALIDATE_URL)
        || strtolower((string) parse_url($paymentUrl, PHP_URL_SCHEME)) !== 'https') {
        error_log('[chargily] successful checkout response missing a valid id or HTTPS payment URL');
        return ['ok' => false, 'error' => 'استجابة مزود الدفع لا تحتوي على معرّف فاتورة ورابط دفع HTTPS صالحين.', 'http_code' => $result['http_code'] ?? 200];
    }
    return [
        'ok' => true,
        'checkout_id' => $checkoutId,
        'payment_url' => $paymentUrl,
        'status' => (string) ($data['status'] ?? 'pending'),
        'amount' => (int) ($data['amount'] ?? $amountDzd),
        'currency' => (string) ($data['currency'] ?? 'DZD'),
        'payment_method' => (string) ($data['payment_method'] ?? $paymentMethod),
        'raw' => $data,
    ];
}

function chargily_verify_checkout(string $checkoutId): array
{
    $result = chargily_request('GET', '/checkouts/' . $checkoutId);
    if (!$result['ok']) {
        return $result;
    }
    $data = $result['data'] ?? [];
    return [
        'ok' => true,
        'checkout_id' => (string) ($data['id'] ?? $checkoutId),
        'status' => (string) ($data['status'] ?? ''),
        'amount' => (int) ($data['amount'] ?? 0),
        'currency' => (string) ($data['currency'] ?? 'DZD'),
        'payment_method' => (string) ($data['payment_method'] ?? ''),
        'paid_at' => (string) ($data['paid_at'] ?? ''),
        'raw' => $data,
    ];
}

/**
 * Persist the local intent before contacting Chargily. This closes the race
 * where a fast payment webhook arrives before the checkout can be linked.
 */
function wallet_chargily_checkout_intent_create(
    mysqli $db,
    int $userId,
    string $orderId,
    int $amountDzd,
    int $creditCents,
    string $paymentMethod
): void {
    if ($userId <= 0 || $amountDzd < 100 || $creditCents < 100
        || !preg_match('/^KILWA-[0-9]+-[a-f0-9]{12}$/', $orderId)
        || !in_array($paymentMethod, ['cib', 'edahabia'], true)) {
        throw new InvalidArgumentException('بيانات فاتورة مزود الدفع غير صالحة.');
    }
    $stmt = $db->prepare("INSERT INTO wallet_chargily_checkouts
        (order_id,user_id,amount_dzd,credit_amount_cents,currency,payment_method,status)
        VALUES (?, ?, ?, ?, 'DZD', ?, 'creating')");
    if (!$stmt) throw new RuntimeException('تعذر تجهيز سجل فاتورة مزود الدفع.');
    $userIdString = (string) $userId;
    $amountString = (string) $amountDzd;
    $creditString = (string) $creditCents;
    $stmt->bind_param('sssss', $orderId, $userIdString, $amountString, $creditString, $paymentMethod);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('تعذر حفظ سجل فاتورة مزود الدفع.');
    }
    $stmt->close();
}

function wallet_chargily_checkout_attach(mysqli $db, string $orderId, string $checkoutId): void {
    if ($checkoutId === '' || strlen($checkoutId) > 80) {
        throw new InvalidArgumentException('معرّف فاتورة مزود الدفع غير صالح.');
    }
    $stmt = $db->prepare("UPDATE wallet_chargily_checkouts SET checkout_id=?, status='pending'
        WHERE order_id=? AND status='creating' AND checkout_id IS NULL");
    if (!$stmt) throw new RuntimeException('تعذر ربط فاتورة مزود الدفع بطلب الشحن.');
    $stmt->bind_param('ss', $checkoutId, $orderId);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر تأكيد ربط فاتورة مزود الدفع بطلب الشحن.'); }
    $changed = $stmt->affected_rows;
    $stmt->close();
    if ($changed === 1) return;
    // The paid webhook can win the race and attach this exact checkout first.
    $check = $db->prepare("SELECT checkout_id,status FROM wallet_chargily_checkouts WHERE order_id=? LIMIT 1");
    if (!$check) throw new RuntimeException('تعذر التحقق من ربط فاتورة مزود الدفع.');
    $check->bind_param('s', $orderId);
    if (!$check->execute()) { $check->close(); throw new RuntimeException('تعذر التحقق من ربط فاتورة مزود الدفع.'); }
    $row = $check->get_result()->fetch_assoc();
    $check->close();
    if (!$row || !hash_equals($checkoutId, (string) ($row['checkout_id'] ?? ''))
        || !in_array((string) ($row['status'] ?? ''), ['pending','payment_received','approved','rejected'], true)) {
        throw new RuntimeException('تعذر تأكيد ربط فاتورة مزود الدفع بطلب الشحن.');
    }
}

function wallet_chargily_checkout_mark_failed(mysqli $db, string $orderId): void {
    $stmt = $db->prepare("UPDATE wallet_chargily_checkouts SET status='failed' WHERE order_id=? AND status='creating'");
    if (!$stmt) throw new RuntimeException('تعذر تحديث حالة طلب مزود الدفع.');
    $stmt->bind_param('s', $orderId);
    $stmt->execute();
    $stmt->close();
}

/**
 * Persist a provider-verified paid checkout as one pending admin-review deposit.
 * This function never changes the wallet balance or ledger.
 */
function wallet_chargily_record_verified_payment(mysqli $db, string $checkoutId, array $verified): array {
    $orderId = trim((string) ($verified['raw']['metadata']['order_id'] ?? ''));
    if ($checkoutId === '' || strlen($checkoutId) > 80
        || !hash_equals($checkoutId, (string) ($verified['checkout_id'] ?? ''))
        || strtolower((string) ($verified['status'] ?? '')) !== 'paid'
        || strtoupper((string) ($verified['currency'] ?? '')) !== 'DZD'
        || !preg_match('/^KILWA-[0-9]+-[a-f0-9]{12}$/', $orderId)
        || (int) ($verified['amount'] ?? 0) < 100) {
        return ['ok'=>false,'http_code'=>422,'error'=>'verified checkout does not match a valid local intent'];
    }
    $db->begin_transaction();
    try {
        // Match the pre-created order intent, not checkout_id: the webhook may
        // arrive before Telegram has attached the provider checkout identifier.
        $stmt=$db->prepare("SELECT id,order_id,user_id,amount_dzd,credit_amount_cents,currency,payment_method,status,checkout_id,deposit_id
            FROM wallet_chargily_checkouts WHERE order_id=? LIMIT 1 FOR UPDATE");
        if(!$stmt) throw new RuntimeException('تعذر قراءة سجل فاتورة مزود الدفع.');
        $stmt->bind_param('s',$orderId);
        if(!$stmt->execute()){ $stmt->close(); throw new RuntimeException('تعذر قراءة سجل فاتورة مزود الدفع.'); }
        $local=$stmt->get_result()->fetch_assoc() ?: null; $stmt->close();
        if(!$local){$db->rollback();error_log('[chargily] paid checkout has no local intent; requesting retry');return ['ok'=>false,'http_code'=>503,'retry'=>true,'error'=>'local intent not found'];}
        if((int)$verified['amount']!==(int)$local['amount_dzd']
            || strtoupper((string)$verified['currency'])!==strtoupper((string)$local['currency'])
            || !in_array((string)$local['payment_method'],['cib','edahabia'],true)
            || (trim((string)($verified['payment_method']??''))!=='' && strtolower(trim((string)$verified['payment_method']))!==strtolower((string)$local['payment_method']))
            || ((string)($local['checkout_id']??'')!=='' && !hash_equals((string)$local['checkout_id'],$checkoutId))){
            $db->rollback();error_log('[chargily] paid checkout amount/currency/order mismatch');
            return ['ok'=>false,'http_code'=>422,'error'=>'checkout mismatch'];
        }
        if(in_array((string)$local['status'],['payment_received','approved','rejected'],true) && (int)($local['deposit_id']??0)>0){
            $db->commit();
            return ['ok'=>true,'credited'=>false,'duplicate'=>true,'deposit_id'=>(int)$local['deposit_id'],
                'user_id'=>(int)$local['user_id'],'amount_cents'=>(int)$local['credit_amount_cents']];
        }
        if(!in_array((string)$local['status'],['creating','pending'],true)){
            $db->rollback();return ['ok'=>false,'http_code'=>503,'retry'=>true,'error'=>'local intent is not eligible'];
        }
        $uid=(int)$local['user_id'];$cents=(int)$local['credit_amount_cents'];
        if($uid<=0||$cents<100||$cents>100000000) throw new DomainException('مبلغ فاتورة مزود الدفع غير صالح.');
        $method='chargily_cib';$reference='CHARGILY:'.$checkoutId;$proof='chargilypay:'.$checkoutId;
        $idem='wallet-deposit:'.$uid.':'.substr(hash('sha256','chargily:'.$checkoutId),0,32);
        $hash=wallet_reference_hash($reference);
        $priorStmt=$db->prepare("SELECT id,user_id,amount_cents,actual_amount_cents,payment_method,payment_reference,proof_file_id FROM wallet_deposits WHERE idempotency_key=? LIMIT 1 FOR UPDATE");
        if(!$priorStmt)throw new RuntimeException('تعذر فحص طلب الإيداع السابق.');
        $priorStmt->bind_param('s',$idem);
        if(!$priorStmt->execute()){$priorStmt->close();throw new RuntimeException('تعذر فحص طلب الإيداع السابق.');}
        $prior=$priorStmt->get_result()->fetch_assoc() ?: null;$priorStmt->close();
        if($prior){
            if((int)$prior['user_id']!==$uid||(int)$prior['amount_cents']!==$cents||(int)$prior['actual_amount_cents']!==$cents
                ||$prior['payment_method']!==$method||!hash_equals((string)$prior['payment_reference'],$reference)||!hash_equals((string)$prior['proof_file_id'],$proof))
                throw new RuntimeException('تعارض طلب إيداع مزود الدفع المكرر.');
            $depositId=(int)$prior['id'];
        }else{
            $guard=$db->prepare("INSERT IGNORE INTO wallet_deposit_reference_guard(method_key,reference_hash) VALUES(?,?)");
            if(!$guard)throw new RuntimeException('تعذر تأمين مرجع الفاتورة.');
            $guard->bind_param('ss',$method,$hash);
            if(!$guard->execute()||$guard->affected_rows!==1){$guard->close();throw new DomainException('مرجع فاتورة مزود الدفع مستخدم مسبقًا.');}
            $guard->close();
            $ins=$db->prepare("INSERT INTO wallet_deposits(user_id,amount_cents,actual_amount_cents,acknowledged,payment_method,payment_reference,proof_file_id,idempotency_key)
                VALUES(?,?,?,1,?,?,?,?)");
            if(!$ins)throw new RuntimeException('تعذر تجهيز طلب الإيداع.');
            $uidS=(string)$uid;$centsS=(string)$cents;
            $ins->bind_param('sssssss',$uidS,$centsS,$centsS,$method,$reference,$proof,$idem);
            if(!$ins->execute()){$ins->close();throw new RuntimeException('تعذر تسجيل طلب الإيداع.');}
            $depositId=(int)$ins->insert_id;$ins->close();
            $link=$db->prepare("UPDATE wallet_deposit_reference_guard SET deposit_id=? WHERE method_key=? AND reference_hash=?");
            if(!$link)throw new RuntimeException('تعذر ربط مرجع الفاتورة.');
            $link->bind_param('iss',$depositId,$method,$hash);
            if(!$link->execute()||$link->affected_rows!==1){$link->close();throw new RuntimeException('تعذر تثبيت مرجع الفاتورة.');}
            $link->close();
        }
        $paid=(string)($verified['paid_at']??'');$ts=$paid!==''?strtotime($paid):false;$paidAt=$ts!==false?date('Y-m-d H:i:s',$ts):null;
        $up=$db->prepare("UPDATE wallet_chargily_checkouts SET checkout_id=?,status='payment_received',paid_at=COALESCE(?,CURRENT_TIMESTAMP),deposit_id=? WHERE id=? AND status IN ('creating','pending')");
        if(!$up)throw new RuntimeException('تعذر تحديث حالة الفاتورة.');
        $depositS=(string)$depositId;$localS=(string)$local['id'];
        $up->bind_param('ssss',$checkoutId,$paidAt,$depositS,$localS);
        if(!$up->execute()||$up->affected_rows!==1){$up->close();throw new RuntimeException('تعذر تثبيت حالة الدفع المستلمة.');}
        $up->close();$db->commit();
        return ['ok'=>true,'credited'=>false,'duplicate'=>false,'deposit_id'=>$depositId,'user_id'=>$uid,'amount_cents'=>$cents,'checkout_id'=>$checkoutId];
    }catch(Throwable $e){$db->rollback();throw $e;}
}

/** Verify provider signature and remote checkout; record a pending deposit only. */
function wallet_chargily_handle_webhook(mysqli $db, string $rawBody, string $signature): array {
    $secret=trim((string)CHARGLILY_SECRET_KEY);
    if($secret===''||$rawBody===''||strlen($rawBody)>1048576||trim($signature)==='')return ['ok'=>false,'http_code'=>403,'error'=>'invalid webhook envelope'];
    if(!hash_equals(hash_hmac('sha256',$rawBody,$secret),trim($signature)))return ['ok'=>false,'http_code'=>403,'error'=>'invalid webhook signature'];
    $event=json_decode($rawBody,true);
    if(!is_array($event)||!is_string($event['type']??null)||!is_array($event['data']??null))return ['ok'=>false,'http_code'=>400,'error'=>'invalid webhook payload'];
    if($event['type']!=='checkout.paid')return ['ok'=>true,'credited'=>false,'ignored'=>true];
    $checkoutId=trim((string)($event['data']['id']??''));
    if($checkoutId===''||strlen($checkoutId)>80)return ['ok'=>false,'http_code'=>400,'error'=>'missing checkout id'];
    $verified=chargily_verify_checkout($checkoutId);
    if(empty($verified['ok']))return ['ok'=>false,'http_code'=>503,'retry'=>true,'error'=>(string)($verified['error']??'checkout verification failed')];
    if(!hash_equals($checkoutId,(string)($verified['checkout_id']??''))
        ||strtolower((string)($verified['status']??''))!=='paid'||strtoupper((string)($verified['currency']??''))!=='DZD'){
        error_log('[chargily] paid webhook rejected: remote identity/status/currency mismatch');
        return ['ok'=>false,'http_code'=>422,'error'=>'remote checkout mismatch'];
    }
    return wallet_chargily_record_verified_payment($db,$checkoutId,$verified);
}

/** Must be called inside an active transaction. */
function wallet_apply_in_transaction(
    mysqli $db,
    int $userId,
    int $amountCents,
    string $entryType,
    string $idempotencyKey,
    string $sourceType,
    string $sourceRef = '',
    string $note = '',
    ?int $actorId = null
): array {
    if ($userId <= 0 || $amountCents <= 0) {
        throw new InvalidArgumentException('بيانات حركة المحفظة غير صالحة.');
    }
    if (!in_array($entryType, ['credit', 'debit', 'refund', 'adjustment'], true)) {
        throw new InvalidArgumentException('نوع حركة المحفظة غير صالح.');
    }
    if ($idempotencyKey === '' || strlen($idempotencyKey) > 120) {
        throw new InvalidArgumentException('مفتاح منع التكرار غير صالح.');
    }

    $existing = $db->prepare("SELECT user_id, amount_cents, entry_type FROM wallet_ledger WHERE idempotency_key=? LIMIT 1");
    if (!$existing) throw new RuntimeException('تعذر فحص حركة المحفظة.');
    $existing->bind_param('s', $idempotencyKey);
    $existing->execute();
    $prior = $existing->get_result()->fetch_assoc();
    $existing->close();
    if ($prior) {
        if ((int) $prior['user_id'] !== $userId || (int) $prior['amount_cents'] !== $amountCents || $prior['entry_type'] !== $entryType) {
            throw new RuntimeException('تعارض مفتاح عملية مالية مكرر.');
        }
        // A replay reports the live account balance, not the historical
        // balance_after_cents captured when the original entry was written.
        $current = $db->prepare("SELECT balance_cents FROM wallet_accounts WHERE user_id=? FOR UPDATE");
        if (!$current) throw new RuntimeException('تعذر قراءة رصيد المحفظة الحالي.');
        $current->bind_param('s', $userId);
        if (!$current->execute()) throw new RuntimeException('تعذر قراءة رصيد المحفظة الحالي.');
        $currentRow = $current->get_result()->fetch_assoc();
        $current->close();
        if (!$currentRow) throw new RuntimeException('حركة المحفظة موجودة دون حساب رصيد مطابق.');
        return ['duplicate' => true, 'balance_cents' => (int) $currentRow['balance_cents']];
    }

    $create = $db->prepare("INSERT IGNORE INTO wallet_accounts (user_id, balance_cents) VALUES (?, 0)");
    $create->bind_param('s', $userId);
    if (!$create->execute()) throw new RuntimeException('تعذر إنشاء محفظة العميل.');
    $create->close();

    $lock = $db->prepare("SELECT balance_cents FROM wallet_accounts WHERE user_id=? FOR UPDATE");
    $lock->bind_param('s', $userId);
    if (!$lock->execute()) throw new RuntimeException('تعذر قراءة رصيد المحفظة.');
    $row = $lock->get_result()->fetch_assoc();
    $lock->close();
    if (!$row) throw new RuntimeException('محفظة العميل غير موجودة.');

    // Recheck after acquiring the account lock. Another transaction may
    // have inserted this idempotency key while this request waited for the lock.
    $existing = $db->prepare("SELECT user_id, amount_cents, entry_type FROM wallet_ledger WHERE idempotency_key=? LIMIT 1 FOR UPDATE");
    if (!$existing) throw new RuntimeException('تعذر إعادة فحص حركة المحفظة.');
    $existing->bind_param('s', $idempotencyKey);
    if (!$existing->execute()) throw new RuntimeException('تعذر إعادة فحص حركة المحفظة.');
    $prior = $existing->get_result()->fetch_assoc();
    $existing->close();
    if ($prior) {
        if ((int) $prior['user_id'] !== $userId || (int) $prior['amount_cents'] !== $amountCents || $prior['entry_type'] !== $entryType) {
            throw new RuntimeException('تعارض مفتاح عملية مالية مكرر.');
        }
        return ['duplicate' => true, 'balance_cents' => (int) $row['balance_cents']];
    }

    $before = (int) $row['balance_cents'];
    $after = $entryType === 'debit' ? $before - $amountCents : $before + $amountCents;
    if ($after < 0) {
        throw new DomainException('رصيدك بالدولار غير كافٍ لإتمام العملية.');
    }
    if ($after < 0 || $after > PHP_INT_MAX) {
        throw new OverflowException('تجاوز رصيد المحفظة الحد المسموح.');
    }

    $update = $db->prepare("UPDATE wallet_accounts SET balance_cents=? WHERE user_id=?");
    $afterString = (string) $after;
    $userIdString = (string) $userId;
    $update->bind_param('ss', $afterString, $userIdString);
    if (!$update->execute() || $update->affected_rows !== 1) {
        $update->close();
        throw new RuntimeException('تعذر تحديث رصيد المحفظة.');
    }
    $update->close();

    $insert = $db->prepare("INSERT INTO wallet_ledger
        (user_id, entry_type, amount_cents, balance_after_cents, idempotency_key, source_type, source_ref, note, actor_id)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $userIdString = (string) $userId;
    $amountString = (string) $amountCents;
    $afterString = (string) $after;
    $actorString = $actorId === null ? null : (string) $actorId;
    $insert->bind_param('sssssssss', $userIdString, $entryType, $amountString, $afterString, $idempotencyKey, $sourceType, $sourceRef, $note, $actorString);
    if (!$insert->execute()) {
        $insert->close();
        throw new RuntimeException('تعذر تسجيل الحركة المالية.');
    }
    $insert->close();
    return ['duplicate' => false, 'balance_cents' => $after];
}

function wallet_change(
    mysqli $db,
    int $userId,
    int $amountCents,
    string $entryType,
    string $idempotencyKey,
    string $sourceType,
    string $sourceRef = '',
    string $note = '',
    ?int $actorId = null
): array {
    $db->begin_transaction();
    try {
        $result = wallet_apply_in_transaction($db, $userId, $amountCents, $entryType, $idempotencyKey, $sourceType, $sourceRef, $note, $actorId);
        $db->commit();
        return $result;
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

function wallet_total_approved_deposits_cents(mysqli $db, int $userId): int
{
    $stmt = $db->prepare("SELECT COALESCE(SUM(credited_amount_cents),0) AS total FROM wallet_deposits WHERE user_id=? AND status='approved'");
    if (!$stmt) return 0;
    $userIdString = (string) $userId;
    $stmt->bind_param('s', $userIdString);
    if (!$stmt->execute()) { $stmt->close(); return 0; }
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return max(0, (int) ($row['total'] ?? 0));
}

function wallet_total_debits_cents(mysqli $db, int $userId): int
{
    $stmt = $db->prepare("SELECT COALESCE(SUM(amount_cents),0) AS total FROM wallet_ledger WHERE user_id=? AND entry_type='debit'");
    if (!$stmt) return 0;
    $stmt->bind_param('i', $userId);
    if (!$stmt->execute()) { $stmt->close(); return 0; }
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return max(0, (int) ($row['total'] ?? 0));
}

/**
 * Read-only wallet reconciliation. The first ledger row establishes an inferred
 * opening balance; later rows must form an exact balance chain. No writes occur.
 */
function wallet_reconciliation_report(mysqli $db, int $issueLimit = 100): array
{
    $issueLimit = max(1, min(1000, $issueLimit));
    $report = [
        'accounts_checked' => 0,
        'accounts_with_ledger' => 0,
        'ledger_entries_checked' => 0,
        'chain_mismatches' => 0,
        'invalid_ledger_entries' => 0,
        'current_balance_mismatches' => 0,
        'nonzero_accounts_without_ledger' => 0,
        'orphan_ledger_entries' => 0,
        'inferred_opening_balances' => [],
        'issues' => [],
    ];
    $addIssue = static function (array &$report, int $limit, array $issue): void {
        if (count($report['issues']) < $limit) $report['issues'][] = $issue;
    };

    $sql = "SELECT a.user_id, a.balance_cents AS account_balance,
                   l.id AS ledger_id, l.entry_type, l.amount_cents, l.balance_after_cents
            FROM wallet_accounts a
            LEFT JOIN wallet_ledger l ON l.user_id=a.user_id
            ORDER BY a.user_id ASC, l.id ASC";
    $result = $db->query($sql);
    if (!$result) throw new RuntimeException('تعذر قراءة بيانات مطابقة المحفظة.');

    $activeUser = null;
    $accountBalance = 0;
    $lastLedgerBalance = null;
    $previousLedgerId = null;
    $activeHasLedger = false;
    $finishAccount = static function () use (&$report, &$activeUser, &$accountBalance, &$lastLedgerBalance, &$addIssue, $issueLimit): void {
        if ($activeUser === null) return;
        if ($lastLedgerBalance === null) {
            if ($accountBalance !== 0) {
                $report['nonzero_accounts_without_ledger']++;
                $addIssue($report, $issueLimit, [
                    'type' => 'nonzero_account_without_ledger',
                    'user_id' => (int) $activeUser,
                    'account_balance_cents' => $accountBalance,
                ]);
            }
        } elseif ($lastLedgerBalance !== $accountBalance) {
            $report['current_balance_mismatches']++;
            $addIssue($report, $issueLimit, [
                'type' => 'current_balance_mismatch',
                'user_id' => (int) $activeUser,
                'ledger_balance_cents' => $lastLedgerBalance,
                'account_balance_cents' => $accountBalance,
            ]);
        }
    };

    while ($row = $result->fetch_assoc()) {
        $userId = (int) $row['user_id'];
        if ($activeUser === null || $userId !== $activeUser) {
            $finishAccount();
            $activeUser = $userId;
            $accountBalance = (int) $row['account_balance'];
            $lastLedgerBalance = null;
            $previousLedgerId = null;
            $activeHasLedger = false;
            $report['accounts_checked']++;
        }

        if ($row['ledger_id'] === null) continue;
        if (!$activeHasLedger) {
            $activeHasLedger = true;
            $report['accounts_with_ledger']++;
        }
        $report['ledger_entries_checked']++;
        $ledgerId = (int) $row['ledger_id'];
        $entryType = (string) $row['entry_type'];
        $amount = (int) $row['amount_cents'];
        $recordedAfter = (int) $row['balance_after_cents'];

        if (!in_array($entryType, ['credit', 'debit', 'refund', 'adjustment'], true) || $amount <= 0 || $recordedAfter < 0) {
            $report['invalid_ledger_entries']++;
            $addIssue($report, $issueLimit, [
                'type' => 'invalid_ledger_entry',
                'user_id' => $userId,
                'ledger_id' => $ledgerId,
                'entry_type' => $entryType,
                'amount_cents' => $amount,
                'balance_after_cents' => $recordedAfter,
            ]);
            // The recorded balance remains the only available anchor for the next row.
            $lastLedgerBalance = $recordedAfter;
            $previousLedgerId = $ledgerId;
            continue;
        }

        $isDebit = $entryType === 'debit';
        if ($lastLedgerBalance === null) {
            if ($isDebit) {
                if ($amount > PHP_INT_MAX - $recordedAfter) {
                    $report['chain_mismatches']++;
                    $addIssue($report, $issueLimit, [
                        'type' => 'opening_balance_overflow',
                        'user_id' => $userId,
                        'ledger_id' => $ledgerId,
                    ]);
                } else {
                    $openingBalance = $recordedAfter + $amount;
                    if (count($report['inferred_opening_balances']) < $issueLimit) {
                        $report['inferred_opening_balances'][] = [
                            'user_id' => $userId,
                            'balance_cents' => $openingBalance,
                        ];
                    }
                }
            } elseif ($recordedAfter < $amount) {
                $report['chain_mismatches']++;
                $addIssue($report, $issueLimit, [
                    'type' => 'invalid_inferred_opening_balance',
                    'user_id' => $userId,
                    'ledger_id' => $ledgerId,
                    'inferred_opening_balance_cents' => $recordedAfter - $amount,
                ]);
            } else {
                $openingBalance = $recordedAfter - $amount;
                if (count($report['inferred_opening_balances']) < $issueLimit) {
                    $report['inferred_opening_balances'][] = [
                        'user_id' => $userId,
                        'balance_cents' => $openingBalance,
                    ];
                }
            }
        } else {
            $overflow = !$isDebit && $amount > PHP_INT_MAX - $lastLedgerBalance;
            $expected = $isDebit ? $lastLedgerBalance - $amount : ($overflow ? null : $lastLedgerBalance + $amount);
            if ($overflow || $expected !== $recordedAfter) {
                $report['chain_mismatches']++;
                $addIssue($report, $issueLimit, [
                    'type' => $overflow ? 'ledger_balance_overflow' : 'ledger_chain_mismatch',
                    'user_id' => $userId,
                    'ledger_id' => $ledgerId,
                    'previous_ledger_id' => $previousLedgerId,
                    'expected_balance_cents' => $expected,
                    'recorded_balance_cents' => $recordedAfter,
                ]);
            }
        }

        $lastLedgerBalance = $recordedAfter;
        $previousLedgerId = $ledgerId;
    }
    $result->free();
    $finishAccount();

    $orphans = $db->query("SELECT l.id, l.user_id FROM wallet_ledger l
        LEFT JOIN wallet_accounts a ON a.user_id=l.user_id
        WHERE a.user_id IS NULL ORDER BY l.id ASC");
    if (!$orphans) throw new RuntimeException('تعذر فحص الحركات اليتيمة في دفتر المحفظة.');
    while ($row = $orphans->fetch_assoc()) {
        $report['orphan_ledger_entries']++;
        $addIssue($report, $issueLimit, [
            'type' => 'ledger_entry_without_account',
            'user_id' => (int) $row['user_id'],
            'ledger_id' => (int) $row['id'],
        ]);
    }
    $orphans->free();
    $report['inferred_opening_balances_truncated'] = max(
        0,
        $report['accounts_with_ledger'] - count($report['inferred_opening_balances'])
    );
    $report['issues_truncated'] = max(0,
        $report['chain_mismatches'] + $report['invalid_ledger_entries']
        + $report['current_balance_mismatches'] + $report['nonzero_accounts_without_ledger']
        + $report['orphan_ledger_entries'] - count($report['issues']));
    return $report;
}

function wallet_balance(mysqli $db, int $userId): int
{
    $stmt = $db->prepare("SELECT balance_cents FROM wallet_accounts WHERE user_id=? LIMIT 1");
    if (!$stmt) throw new RuntimeException('تعذر قراءة رصيد المحفظة.');
    $userIdString = (string) $userId;
    $stmt->bind_param('s', $userIdString);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? (int) $row['balance_cents'] : 0;
}

/** Create a pending deposit only; this function never credits the wallet. */
function wallet_create_deposit(
    mysqli $db,
    int $userId,
    int $amountCents,
    string $paymentMethod,
    string $paymentReference,
    string $proofFileId,
    string $idempotencyKey,
    int $actualAmountCents = 0,
    bool $acknowledged = false,
    bool $allowDisabledMethod = false,
    int $actualAmountDzd = 0
): int {
    if ($paymentMethod === 'usdt_trc20') {
        // Canonicalize at the persistence boundary so alternate TXID spellings
        // (uppercase or an optional 0x prefix) cannot bypass the single-use guard.
        $paymentReference = tron_usdt_normalize_transaction_id($paymentReference);
    }
    $isLocalDzd = in_array($paymentMethod, ['baridimob', 'ccp'], true);
    $validReference = $paymentMethod === 'ccp' ? trim($paymentReference) === ''
        : ($paymentMethod === 'baridimob' ? (bool) preg_match('/^[0-9]{6,32}$/', $paymentReference)
            : (trim($paymentReference) !== '' && mb_strlen($paymentReference) <= 160));
    if ($userId <= 0 || $amountCents < 100 || $amountCents > 100000000
        || $actualAmountCents < 100 || $actualAmountCents > $amountCents || !$acknowledged
        || !$validReference || (!$isLocalDzd && $actualAmountDzd !== 0)
        || ($isLocalDzd && wallet_dzd_to_usd_cents($actualAmountDzd) !== $actualAmountCents)
        || trim($proofFileId) === '' || mb_strlen($proofFileId) > 255
        || !preg_match('/^[a-z0-9_]{2,32}$/', $paymentMethod)
        || !preg_match('/^wallet-deposit:[0-9]+:[a-f0-9]{32}$/', $idempotencyKey)) {
        throw new InvalidArgumentException('بيانات طلب الإيداع غير صالحة.');
    }
    $db->begin_transaction();
    try {
        $existing = $db->prepare("SELECT id, user_id, amount_cents, actual_amount_cents, actual_amount_dzd, payment_method, payment_reference, proof_file_id, acknowledged FROM wallet_deposits WHERE idempotency_key=? LIMIT 1");
        if (!$existing) throw new RuntimeException('تعذر فحص طلب الإيداع السابق.');
        $existing->bind_param('s', $idempotencyKey);
        $existing->execute();
        $prior = $existing->get_result()->fetch_assoc();
        $existing->close();
        if ($prior) {
            if ((int) $prior['user_id'] !== $userId
                || (int) $prior['amount_cents'] !== $amountCents
                || (int) $prior['actual_amount_cents'] !== $actualAmountCents
                || (int) ($prior['actual_amount_dzd'] ?? 0) !== $actualAmountDzd
                || $prior['payment_method'] !== $paymentMethod
                || !hash_equals((string) $prior['payment_reference'], $paymentReference)
                || !hash_equals((string) $prior['proof_file_id'], $proofFileId)
                || (int) $prior['acknowledged'] !== 1) {
                throw new RuntimeException('تعارض مفتاح طلب إيداع مكرر.');
            }
            $db->commit();
            return (int) $prior['id'];
        }
        $methodCheck = $db->prepare("SELECT enabled,account_info FROM wallet_payment_methods WHERE method_key=? FOR UPDATE");
        if (!$methodCheck) throw new RuntimeException('تعذر التحقق من وسيلة الدفع.');
        $methodCheck->bind_param('s', $paymentMethod);
        $methodCheck->execute();
        $methodRow = $methodCheck->get_result()->fetch_assoc();
        $methodCheck->close();
        if (!$methodRow || (!$allowDisabledMethod
            && ((int) $methodRow['enabled'] !== 1 || trim((string) $methodRow['account_info']) === ''))) {
            throw new DomainException('وسيلة الدفع لم تعد مفعّلة.');
        }
        // A TXID/reference is single-use per payment rail, even when a user
        // starts a fresh deposit flow with a different nonce.
        $referenceHash = '';
        if ($paymentReference !== '') {
            $normalizedReference = mb_strtolower(trim($paymentReference), 'UTF-8');
            $legacyCheck = $db->prepare("SELECT id FROM wallet_deposits WHERE payment_method=? AND LOWER(TRIM(payment_reference))=? LIMIT 1 FOR UPDATE");
            if (!$legacyCheck) throw new RuntimeException('تعذر فحص مرجع التحويل السابق.');
            $legacyCheck->bind_param('ss', $paymentMethod, $normalizedReference);
            $legacyCheck->execute();
            $legacyDuplicate = $legacyCheck->get_result()->fetch_assoc();
            $legacyCheck->close();
            if ($legacyDuplicate) throw new DomainException('رقم العملية مستخدم في طلب شحن سابق.');
            $referenceHash = wallet_reference_hash($paymentReference);
            $guard = $db->prepare("INSERT IGNORE INTO wallet_deposit_reference_guard (method_key, reference_hash) VALUES (?, ?)");
            if (!$guard) throw new RuntimeException('تعذر تأمين مرجع التحويل.');
            $guard->bind_param('ss', $paymentMethod, $referenceHash);
            if (!$guard->execute() || $guard->affected_rows !== 1) {
                $guard->close();
                throw new DomainException('رقم العملية مستخدم في طلب شحن سابق.');
            }
            $guard->close();
        }

        $stmt = $db->prepare("INSERT INTO wallet_deposits
            (user_id, amount_cents, actual_amount_cents, actual_amount_dzd, acknowledged, payment_method, payment_reference, proof_file_id, idempotency_key)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        if (!$stmt) throw new RuntimeException('تعذر تجهيز طلب الإيداع.');
        $userIdString = (string) $userId;
        $amountString = (string) $amountCents;
        $actualAmountString = (string) $actualAmountCents;
        $actualDzdString = (string) $actualAmountDzd;
        $acknowledgedValue = 1;
        $stmt->bind_param('sssssssss', $userIdString, $amountString, $actualAmountString, $actualDzdString, $acknowledgedValue, $paymentMethod, $paymentReference, $proofFileId, $idempotencyKey);
        if (!$stmt->execute()) {
            throw new RuntimeException('تعذر تسجيل طلب الإيداع.');
        }
        $id = (int) $stmt->insert_id;
        $stmt->close();
        if ($referenceHash !== '') {
            $linkGuard = $db->prepare("UPDATE wallet_deposit_reference_guard SET deposit_id=? WHERE method_key=? AND reference_hash=?");
            if (!$linkGuard) throw new RuntimeException('تعذر ربط مرجع التحويل بطلب الشحن.');
            $linkGuard->bind_param('iss', $id, $paymentMethod, $referenceHash);
            if (!$linkGuard->execute() || $linkGuard->affected_rows !== 1) {
                $linkGuard->close();
                throw new RuntimeException('تعذر حفظ مرجع التحويل بصورة آمنة.');
            }
            $linkGuard->close();
        }
        $db->commit();
        return $id;
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

/** Approve exactly once. Approval and wallet credit share one transaction. */
function wallet_approve_deposit(mysqli $db, int $depositId, int $adminId, ?callable $binanceStatusVerifier = null): array
{
    if ($depositId <= 0 || $adminId <= 0) throw new InvalidArgumentException('بيانات الموافقة غير صالحة.');
    $db->begin_transaction();
    try {
        $stmt = $db->prepare("SELECT * FROM wallet_deposits WHERE id=? FOR UPDATE");
        if (!$stmt) throw new RuntimeException('تعذر تجهيز قفل طلب الإيداع.');
        $stmt->bind_param('i', $depositId);
        if (!$stmt->execute()) throw new RuntimeException('تعذر قراءة طلب الإيداع.');
        $deposit = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$deposit) throw new RuntimeException('طلب الإيداع غير موجود.');
        if ($deposit['status'] === 'approved') {
            $db->commit();
            return ['duplicate' => true, 'balance_cents' => wallet_balance($db, (int) $deposit['user_id'])];
        }
        if ($deposit['status'] !== 'pending') throw new DomainException('طلب الإيداع ليس قيد الانتظار.');
        $isLocalDzd = in_array((string) $deposit['payment_method'], ['baridimob', 'ccp'], true);
        $minimumLocalDzd = $isLocalDzd ? wallet_local_exchange_rate() : 0;
        if ((int) ($deposit['acknowledged'] ?? 0) !== 1 || trim((string) ($deposit['proof_file_id'] ?? '')) === ''
            || ($isLocalDzd ? (int) ($deposit['actual_amount_dzd'] ?? 0) < $minimumLocalDzd : (int) ($deposit['actual_amount_cents'] ?? 0) < 100)) {
            throw new DomainException('طلب الإيداع لا يحتوي على إقرار أو مبلغ أو إثبات صالح.');
        }

        // Binance Pay can transition to a refund state after its initial PAY_SUCCESS
        // notification. Re-query the provider while the deposit is locked and fail
        // closed unless the exact linked order is still PAID for the same USDT amount
        // and transaction. Other payment methods keep their existing approval path.
        if ((string) $deposit['payment_method'] === 'binance_pay') {
            $orderStmt = $db->prepare('SELECT merchant_trade_no,user_id,amount_cents,currency,status,transaction_id FROM binance_pay_orders WHERE deposit_id=? FOR UPDATE');
            if (!$orderStmt) throw new RuntimeException('تعذر التحقق من طلب Binance Pay المرتبط.');
            $orderStmt->bind_param('i', $depositId);
            if (!$orderStmt->execute()) throw new RuntimeException('تعذر التحقق من طلب Binance Pay المرتبط.');
            $providerOrder = $orderStmt->get_result()->fetch_assoc();
            $orderStmt->close();
            if (!$providerOrder
                || (int) $providerOrder['user_id'] !== (int) $deposit['user_id']
                || (int) $providerOrder['amount_cents'] !== (int) $deposit['amount_cents']
                || (string) $providerOrder['currency'] !== 'USDT'
                || (string) $providerOrder['status'] !== 'payment_received'
                || trim((string) $providerOrder['transaction_id']) === '') {
                throw new DomainException('طلب Binance Pay غير مطابق أو يحتاج إلى مراجعة يدوية؛ لم تتم إضافة الرصيد.');
            }

            if ($binanceStatusVerifier === null) {
                if (!defined('BINANCE_PAY_API_KEY') || !defined('BINANCE_PAY_SECRET_KEY')
                    || trim((string) BINANCE_PAY_API_KEY) === '' || trim((string) BINANCE_PAY_SECRET_KEY) === '') {
                    throw new DomainException('تعذر إعادة التحقق من Binance Pay؛ لم تتم إضافة الرصيد.');
                }
                $binanceStatusVerifier = static function (string $tradeNo): array {
                    return binance_pay_query_order(
                        (string) BINANCE_PAY_API_KEY,
                        (string) BINANCE_PAY_SECRET_KEY,
                        $tradeNo
                    );
                };
            }

            try {
                $liveOrder = $binanceStatusVerifier((string) $providerOrder['merchant_trade_no']);
            } catch (Throwable $e) {
                throw new DomainException('تعذر التأكد من حالة Binance Pay الحالية؛ أوقفنا الاعتماد دون إضافة الرصيد.');
            }
            if (!is_array($liveOrder)
                || (string) ($liveOrder['merchant_trade_no'] ?? '') !== (string) $providerOrder['merchant_trade_no']
                || (string) ($liveOrder['status'] ?? '') !== 'PAID'
                || (string) ($liveOrder['currency'] ?? '') !== 'USDT'
                || (int) ($liveOrder['amount_cents'] ?? 0) !== (int) $providerOrder['amount_cents']
                || trim((string) ($liveOrder['transaction_id'] ?? '')) === ''
                || !hash_equals((string) $providerOrder['transaction_id'], (string) $liveOrder['transaction_id'])) {
                throw new DomainException('حالة Binance Pay ليست PAID أو تغيّر المبلغ/مرجع المعاملة؛ لم تتم إضافة الرصيد.');
            }
        }

        if ((string) $deposit['payment_method'] === 'chargily_cib') {
            $cs=$db->prepare("SELECT user_id,credit_amount_cents,checkout_id,status FROM wallet_chargily_checkouts WHERE deposit_id=? LIMIT 1 FOR UPDATE");
            if(!$cs)throw new RuntimeException('تعذر التحقق من فاتورة CIB / SATIM.');
            $cs->bind_param('i',$depositId);
            if(!$cs->execute()){$cs->close();throw new RuntimeException('تعذر قراءة فاتورة CIB / SATIM.');}
            $co=$cs->get_result()->fetch_assoc();$cs->close();
            if(!$co||(int)$co['user_id']!==(int)$deposit['user_id']||(int)$co['credit_amount_cents']!==(int)$deposit['actual_amount_cents']
                ||$co['status']!=='payment_received'||!hash_equals('CHARGILY:'.(string)$co['checkout_id'],(string)$deposit['payment_reference']))
                throw new DomainException('فاتورة CIB / SATIM غير متحققة أو غير مطابقة؛ لم تتم إضافة الرصيد.');
        }

        if ((string) $deposit['payment_method'] === 'usdt_trc20') {
            try {
                $txid = tron_usdt_normalize_transaction_id((string) $deposit['payment_reference']);
            } catch (InvalidArgumentException $e) {
                throw new DomainException('طلب TRC20 لا يحتوي على TXID صالح؛ لم تتم إضافة الرصيد.');
            }
            if (trim((string) USDT_TRC20_ADDRESS) === '') {
                throw new DomainException('عنوان استقبال TRC20 غير مضبوط؛ لم تتم إضافة الرصيد.');
            }
            $expectedRecipient = tron_usdt_address_hex20((string) USDT_TRC20_ADDRESS);
            $tronStmt = $db->prepare("SELECT amount_cents,recipient_address FROM tron_usdt_events
                WHERE transaction_id=? AND matched_deposit_id=? AND status='pending_review'
                    AND match_status='matched' LIMIT 1 FOR UPDATE");
            if (!$tronStmt) throw new RuntimeException('تعذر التحقق من تحويل TRC20 قبل الاعتماد.');
            $depositIdForTron = (string) $depositId;
            $tronStmt->bind_param('ss', $txid, $depositIdForTron);
            if (!$tronStmt->execute()) throw new RuntimeException('تعذر قراءة تحويل TRC20 قبل الاعتماد.');
            $tronEvent = $tronStmt->get_result()->fetch_assoc();
            $tronStmt->close();
            if (!$tronEvent
                || (int) $tronEvent['amount_cents'] !== (int) $deposit['actual_amount_cents']
                || !hash_equals($expectedRecipient, strtolower((string) $tronEvent['recipient_address']))) {
                throw new DomainException('لم يتم العثور على تحويل TRC20 مؤكد ومطابق لرقم المعاملة والمبلغ وعنوان الاستقبال؛ لم تتم إضافة الرصيد.');
            }
        }

        $creditedAmountCents = ((int) ($deposit['actual_amount_cents'] ?? 0) > 0
            ? (int) $deposit['actual_amount_cents'] : (int) $deposit['amount_cents']);
        if ($isLocalDzd) {
            // Snapshot the configured exchange rate at approval, then use only that immutable rate.
            $lockedRate = wallet_local_exchange_rate();
            $creditedAmountCents = wallet_dzd_to_usd_cents((int) $deposit['actual_amount_dzd'], $lockedRate);
            $fx = $db->prepare("UPDATE wallet_deposits SET exchange_rate_dzd_per_usd=?, credited_amount_cents=? WHERE id=? AND status='pending'");
            if (!$fx) throw new RuntimeException('تعذر حفظ سعر الصرف المعتمد.');
            $rateString = (string) $lockedRate;
            $creditString = (string) $creditedAmountCents;
            $depositIdString = (string) $depositId;
            $fx->bind_param('sss', $rateString, $creditString, $depositIdString);
            if (!$fx->execute() || $fx->affected_rows !== 1) {
                $fx->close();
                throw new RuntimeException('تعذر تثبيت سعر الصرف لهذا الطلب.');
            }
            $fx->close();
        }
        $credit = wallet_apply_in_transaction(
            $db,
            (int) $deposit['user_id'],
            $creditedAmountCents,
            'credit',
            'deposit:' . $depositId,
            'deposit',
            (string) $depositId,
            'اعتماد إيداع #' . $depositId,
            $adminId
        );
        $update = $db->prepare("UPDATE wallet_deposits SET status='approved', reviewed_by=?, reviewed_at=NOW() WHERE id=? AND status='pending'");
        $adminString = (string) $adminId;
        $depositIdString = (string) $depositId;
        $update->bind_param('ss', $adminString, $depositIdString);
        if (!$update->execute() || $update->affected_rows !== 1) throw new RuntimeException('تعذر اعتماد طلب الإيداع.');
        $update->close();
        if ((string)$deposit['payment_method']==='chargily_cib') {
            $cu=$db->prepare("UPDATE wallet_chargily_checkouts SET status='approved',credited_at=CURRENT_TIMESTAMP WHERE deposit_id=? AND status='payment_received'");
            if(!$cu)throw new RuntimeException('تعذر تثبيت اعتماد فاتورة CIB / SATIM.');
            $cu->bind_param('i',$depositId);
            if(!$cu->execute()||$cu->affected_rows!==1){$cu->close();throw new RuntimeException('تعذر تثبيت اعتماد فاتورة CIB / SATIM.');}
            $cu->close();
        }
        $db->commit();
        return $credit;
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

function wallet_recent_deposits(mysqli $db, string $status = 'pending', int $limit = 20): array
{
    if (!in_array($status, ['pending', 'approved', 'rejected', 'all'], true)) {
        throw new InvalidArgumentException('حالة طلبات الإيداع غير صالحة.');
    }
    $limit = max(1, min(100, $limit));
    if ($status === 'all') {
        $result = $db->query("SELECT id, user_id, amount_cents, actual_amount_cents, actual_amount_dzd, exchange_rate_dzd_per_usd, credited_amount_cents, payment_method, payment_reference, proof_file_id, status, created_at FROM wallet_deposits ORDER BY id DESC LIMIT " . $limit);
    } else {
        $stmt = $db->prepare("SELECT id, user_id, amount_cents, actual_amount_cents, actual_amount_dzd, exchange_rate_dzd_per_usd, credited_amount_cents, payment_method, payment_reference, proof_file_id, status, created_at FROM wallet_deposits WHERE status=? ORDER BY id DESC LIMIT " . $limit);
        $stmt->bind_param('s', $status);
        $stmt->execute();
        $result = $stmt->get_result();
    }
    if (!$result) throw new RuntimeException('تعذر جلب طلبات الإيداع.');
    $rows = [];
    while ($row = $result->fetch_assoc()) $rows[] = $row;
    if (isset($stmt)) $stmt->close();
    return $rows;
}

/**
 * Return Binance Pay provider orders that were frozen for manual review.
 * This is an administrative visibility queue only; it never changes balances.
 */
function wallet_binance_review_orders(mysqli $db, int $limit = 20): array
{
    // Binance tables are initialized lazily on the first checkout. The admin
    // panel must remain usable before any customer has created a Binance order.
    $table = $db->query("SHOW TABLES LIKE 'binance_pay_orders'");
    if (!$table || $table->num_rows === 0) return [];

    $limit = max(1, min(100, $limit));
    $sql = "SELECT b.merchant_trade_no,b.user_id,b.amount_cents,b.currency,b.transaction_id,
                b.deposit_id,b.updated_at,d.status AS deposit_status
            FROM binance_pay_orders b
            LEFT JOIN wallet_deposits d ON d.id=b.deposit_id
            WHERE b.status='review_required'
            ORDER BY b.updated_at DESC
            LIMIT " . $limit;
    $result = $db->query($sql);
    if (!$result) throw new RuntimeException('تعذر جلب طلبات Binance Pay التي تحتاج إلى مراجعة.');
    $rows = [];
    while ($row = $result->fetch_assoc()) $rows[] = $row;
    return $rows;
}

function wallet_get_deposit(mysqli $db, int $depositId): ?array
{
    if ($depositId <= 0) return null;
    $stmt = $db->prepare("SELECT * FROM wallet_deposits WHERE id=? LIMIT 1");
    if (!$stmt) throw new RuntimeException('تعذر جلب طلب الإيداع.');
    $stmt->bind_param('i', $depositId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

function wallet_user_deposits(mysqli $db, int $userId, int $limit = 20): array
{
    if ($userId <= 0) return [];
    $limit = max(1, min(100, $limit));
    $stmt = $db->prepare("SELECT id,user_id,amount_cents,actual_amount_cents,actual_amount_dzd,exchange_rate_dzd_per_usd,credited_amount_cents,payment_method,payment_reference,status,created_at FROM wallet_deposits WHERE user_id=? ORDER BY id DESC LIMIT " . $limit);
    if (!$stmt) throw new RuntimeException('تعذر جلب طلبات الشحن.');
    $id = (string) $userId;
    $stmt->bind_param('s', $id);
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = [];
    while ($row = $result->fetch_assoc()) $rows[] = $row;
    $stmt->close();
    return $rows;
}

/** Return a stable customer-facing deposit status in the selected language. */
function wallet_deposit_status_label(string $status, ?string $language = null): string
{
    $language = strtolower((string) ($language ?? ($GLOBALS['ACTIVE_USER_LANG'] ?? (defined('USER_LANG') ? USER_LANG : 'ar'))));
    $labels = [
        'ar' => [
            'pending' => 'قيد المراجعة',
            'approved' => 'تمت الموافقة',
            'rejected' => 'مرفوض',
        ],
        'en' => [
            'pending' => 'Pending review',
            'approved' => 'Approved',
            'rejected' => 'Rejected',
        ],
    ];
    $language = $language === 'en' ? 'en' : 'ar';
    return $labels[$language][strtolower(trim($status))] ?? ($language === 'en' ? 'Unknown status' : 'حالة غير معروفة');
}

function wallet_recent_ledger(mysqli $db, int $userId, int $limit = 20): array
{
    if ($userId <= 0) return [];
    $limit = max(1, min(100, $limit));
    $stmt = $db->prepare("SELECT entry_type, amount_cents, balance_after_cents, source_type, source_ref, note, created_at FROM wallet_ledger WHERE user_id=? ORDER BY id DESC LIMIT " . $limit);
    if (!$stmt) throw new RuntimeException('تعذر جلب سجل المحفظة.');
    $userIdString = (string) $userId;
    $stmt->bind_param('s', $userIdString);
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = [];
    while ($row = $result->fetch_assoc()) $rows[] = $row;
    $stmt->close();
    return $rows;
}

/**
 * Atomically refund a USD-funded store order exactly once.
 * The order status lock and wallet ledger credit share one DB transaction.
 */
function wallet_refund_store_order(mysqli $db, int $orderId, int $actorId = 0, string $reason = ''): array
{
    if ($orderId <= 0) throw new InvalidArgumentException('رقم الطلب غير صالح.');
    $db->begin_transaction();
    try {
        $stmt = $db->prepare("SELECT id, user_id, amount_usd_cents, wallet_ledger_key, status FROM store_orders WHERE id=? FOR UPDATE");
        if (!$stmt) throw new RuntimeException('تعذر قفل الطلب للاسترجاع.');
        $stmt->bind_param('i', $orderId);
        if (!$stmt->execute()) throw new RuntimeException('تعذر قراءة الطلب للاسترجاع.');
        $order = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$order) throw new RuntimeException('الطلب غير موجود.');
        if (in_array((string) $order['status'], ['refunded', 'completed'], true)) {
            $db->commit();
            return ['duplicate' => true, 'balance_cents' => wallet_balance($db, (int) $order['user_id'])];
        }
        $amount = (int) $order['amount_usd_cents'];
        $ledgerKey = (string) ($order['wallet_ledger_key'] ?? '');
        if ($amount <= 0 || $ledgerKey === '') {
            throw new DomainException('لا يمكن استرجاع طلب لا يملك خصمًا موثقًا من محفظة الدولار.');
        }
        $debitStmt = $db->prepare("SELECT user_id, entry_type, amount_cents FROM wallet_ledger WHERE idempotency_key=? FOR UPDATE");
        if (!$debitStmt) throw new RuntimeException('تعذر التحقق من حركة خصم الطلب.');
        $debitStmt->bind_param('s', $ledgerKey);
        if (!$debitStmt->execute()) throw new RuntimeException('تعذر قراءة حركة خصم الطلب.');
        $debit = $debitStmt->get_result()->fetch_assoc();
        $debitStmt->close();
        if (!$debit
            || (int) $debit['user_id'] !== (int) $order['user_id']
            || (string) $debit['entry_type'] !== 'debit'
            || (int) $debit['amount_cents'] !== $amount) {
            throw new DomainException('حركة خصم الطلب غير مطابقة؛ أوقفنا الاسترجاع للمراجعة اليدوية.');
        }
        $credit = wallet_apply_in_transaction(
            $db,
            (int) $order['user_id'],
            $amount,
            'refund',
            'store-order-refund:' . $orderId,
            'store_order_refund',
            (string) $orderId,
            mb_substr($reason, 0, 200),
            $actorId > 0 ? $actorId : null
        );
        $update = $db->prepare("UPDATE store_orders SET status='refunded', note=? WHERE id=? AND status NOT IN ('refunded','completed')");
        if (!$update) throw new RuntimeException('تعذر تحديث حالة الطلب بعد الاسترجاع.');
        $reason = mb_substr($reason, 0, 250);
        $update->bind_param('si', $reason, $orderId);
        if (!$update->execute() || $update->affected_rows !== 1) {
            $update->close();
            throw new RuntimeException('تعذر تثبيت استرجاع الطلب.');
        }
        $update->close();
        $db->commit();
        return $credit;
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

function wallet_reject_deposit(mysqli $db, int $depositId, int $adminId): void
{
    if ($depositId <= 0 || $adminId <= 0) throw new InvalidArgumentException('بيانات رفض الإيداع غير صالحة.');
    $db->begin_transaction();
    try {
        $stmt = $db->prepare("UPDATE wallet_deposits SET status='rejected', reviewed_by=?, reviewed_at=NOW() WHERE id=? AND status='pending'");
        if (!$stmt) throw new RuntimeException('تعذر تجهيز رفض طلب الإيداع.');
        $adminString = (string) $adminId;
        $depositIdString = (string) $depositId;
        $stmt->bind_param('ss', $adminString, $depositIdString);
        if (!$stmt->execute() || $stmt->affected_rows !== 1) throw new DomainException('طلب الإيداع غير موجود أو تمت مراجعته مسبقاً.');
        $stmt->close();
        $cu=$db->prepare("UPDATE wallet_chargily_checkouts c JOIN wallet_deposits d ON d.id=c.deposit_id
            SET c.status='rejected' WHERE d.id=? AND d.payment_method='chargily_cib' AND c.status='payment_received'");
        if(!$cu)throw new RuntimeException('تعذر تحديث حالة فاتورة CIB / SATIM.');
        $cu->bind_param('i',$depositId);
        if(!$cu->execute()){$cu->close();throw new RuntimeException('تعذر تحديث حالة فاتورة CIB / SATIM.');}
        $cu->close();
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}


function wallet_payment_methods(mysqli $db, bool $enabledOnly = true): array
{
    $sql = "SELECT method_key,label,account_info,instructions,enabled FROM wallet_payment_methods"
        . ($enabledOnly ? " WHERE enabled=1 AND account_info<>''" : "")
        . " ORDER BY label";
    $result = $db->query($sql);
    if (!$result) throw new RuntimeException('تعذر جلب وسائل الدفع.');
    $rows = [];
    while ($row = $result->fetch_assoc()) {
        if ($enabledOnly && $row['method_key'] === 'binance_pay' && !wallet_binance_is_configured()) {
            continue;
        }
        $rows[] = $row;
    }
    return $rows;
}

function wallet_is_admin(mysqli $db, int $userId): bool
{
    if ($userId <= 0) return false;
    if (defined('OWNER_ID') && (string) OWNER_ID === (string) $userId) return true;
    if (function_exists('store_is_admin')) {
        try { return store_is_admin($db, $userId); } catch (Throwable $e) { /* fallback */ }
    }
    $stmt = $db->prepare("SELECT user_id FROM admins WHERE user_id=? LIMIT 1");
    if (!$stmt) return false;
    $id = (string) $userId;
    $stmt->bind_param('s', $id);
    $stmt->execute();
    $found = (bool) $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $found;
}

function wallet_admin_ids(mysqli $db): array
{
    $ids = [];
    if (defined('OWNER_ID') && (int) OWNER_ID > 0) $ids[] = (int) OWNER_ID;
    $owner = $GLOBALS['joo'] ?? null;
    if (is_scalar($owner) && (int) $owner > 0) $ids[] = (int) $owner;
    try {
        $result = $db->query("SELECT user_id FROM admins");
        if ($result) while ($row = $result->fetch_assoc()) {
            $id = (int) $row['user_id'];
            if ($id > 0 && !in_array($id, $ids, true)) $ids[] = $id;
        }
    } catch (Throwable $e) { /* the owner remains a notification target */ }
    return array_values(array_unique($ids));
}

function wallet_ui_language(): string
{
    $language = strtolower((string) ($GLOBALS['ACTIVE_USER_LANG'] ?? (defined('USER_LANG') ? USER_LANG : 'ar')));
    return $language === 'en' ? 'en' : 'ar';
}

/** Resolve the saved language of the wallet owner, not the reviewing admin. */
function wallet_ui_language_for_user(int $userId): string
{
    $language = 'ar';
    if ($userId > 0 && isset($GLOBALS['rshq']) && is_array($GLOBALS['rshq'])
        && function_exists('getUserLanguage')) {
        $language = (string) getUserLanguage($GLOBALS['rshq'], $userId);
    } elseif ($userId > 0 && isset($GLOBALS['rshq']['user_languages'][$userId])) {
        $language = (string) $GLOBALS['rshq']['user_languages'][$userId];
    }
    return strtolower($language) === 'en' ? 'en' : 'ar';
}

function wallet_ui_text(string $key, ?string $language = null): string
{
    $language = $language ?? wallet_ui_language();
    $translations = [
        'ar' => [
            'main_menu' => '🔙 القائمة الرئيسية',
            'choose_payment' => '💳 <b>المحفظة</b>\n\n💰 الرصيد: <b>{balance}</b>\nحدود الشحن: <b>$0.1 — $100</b>\n\nاختر طريقة ⬇️',
            'custom_amount' => '👛 مبلغ مخصص',
            'cancel' => '❌ إلغاء',
            'ccp_title' => '🫥 <b>الشحن بـ CCP / BaridiMob</b>\n<blockquote>بالدينار · مع الدعم مباشرة</blockquote>\n1️⃣ ابعث المبلغ للإدارة\n2️⃣ تستلم بيانات الحساب وتحوّل\n3️⃣ تستلم كود الشحن وتكتبه هنا لإضافة الرصيد\n\n🛡 الشحن يتمّ عبر الإدارة فقط.',
            'ccp_admin' => '💬 الدفع عبر الإدارة',
            'back' => '⬅️ رجوع',
            'payment_details' => 'وسيلة الدفع: <b>{method}</b>',
            'payment_amount_dzd' => '\\n<blockquote>أرسل مبلغ الشحن بالدينار الجزائري (دج)، مثال: <code>1000</code>.</blockquote>',
            'payment_amount_usd' => '\\n\\nأرسل المبلغ المطلوب بالدولار، مثال: <code>10.00</code>.',
            'payment_amount_local' => '\\nسعر الصرف: <b>{rate} دج = 1 USD</b>. أرسل المبلغ الذي حوّلته بالدينار (مضاعفات 5 دج، والحد الأدنى {rate} دج).',
            'custom_dzd_prompt' => '👛 <b>مبلغ مخصص</b>\\n\\n<blockquote>أرسل المبلغ بالدينار الجزائري (دج).</blockquote>',
            'start_again' => 'ابدأ اختيار وسيلة الدفع من جديد.',
            'method_unavailable' => 'وسيلة الدفع هذه غير متاحة حاليًا. اختر وسيلة أخرى.',
            'binance_unconfigured' => 'خدمة Binance Pay غير مهيأة بالكامل حاليًا.',
            'binance_config_required' => 'Binance Pay غير مهيأ: يلزم ضبط إعدادات التاجر ورابط webhook الآمن في Railway.',
            'card_unavailable' => 'تعذر تفعيل الدفع الإلكتروني حاليًا. يرجى التواصل مع الإدارة.',
            'local_unavailable' => 'وسائل الدفع المحلية غير متاحة مؤقتًا بسبب عدم ضبط سعر الصرف في إعدادات النظام.',
            'amount_invalid_usd' => 'أرسل مبلغًا صالحًا بالدولار، مثال: 10.00 (الحد الأقصى 1,000,000 دولار).',
            'amount_invalid_local' => 'أرسل مبلغًا صحيحًا بالدينار دون كسور، مثال: 2500.',
            'amount_local_min' => 'المبلغ غير صالح. الحد الأدنى {rate} دج، ويجب أن يكون من مضاعفات 5 دج.',
            'amount_invalid_dzd' => 'المبلغ غير صالح للشحن بالدولار. الحد الأدنى هو {rate}، ويجب أن يقبل التحويل الدقيق إلى سنتيمات الدولار. لم يتم إنشاء أي فاتورة.',
            'amount_over_limit' => 'المبلغ يتجاوز الحد المسموح. لم يتم إنشاء أي فاتورة.',
            'actual_amount_prompt' => 'أرسل المبلغ الذي حوّلته فعليًا بالدولار (مثال: 10.00).',
            'actual_amount_exceeds' => 'المبلغ المحوّل لا يمكن أن يتجاوز المبلغ المطلوب. أرسل المبلغ الصحيح أو ألغِ الطلب وابدأ من جديد.',
            'reference_prompt' => 'أرسل رقم العملية أو TXID الخاص بالتحويل.',
            'txid_prompt' => 'أرسل TXID معاملة TRON (64 خانة hex). يمكنك إرسال المعرّف مع أو دون 0x.',
            'baridi_reference_prompt' => 'أرسل رقم عملية BaridiMob الرقمي كما هو، مع الحفاظ على الأصفار في بدايته.',
            'ccp_proof_prompt' => 'أرسل صورة إيصال CCP. لا نطلب رقم عملية لـ CCP.',
            'baridi_reference_invalid' => 'مرجع BaridiMob يجب أن يحتوي على أرقام فقط، مع الحفاظ على الأصفار الأولى.',
            'ccp_no_reference' => 'CCP لا يحتاج إلى رقم عملية. أرسل صورة الإيصال مباشرة.',
            'reference_invalid' => 'أرسل مرجع تحويل صالحًا لا يتجاوز 160 حرفًا.',
            'txid_invalid' => 'TXID غير صالح. أرسل معرّف معاملة TRON المكوّن من 64 خانة hex، ويمكنك نسخه مع أو دون 0x.',
            'proof_prompt' => 'أرسل صورة واضحة لإثبات التحويل.',
            'proof_as_photo' => 'أرسل صورة الإيصال كصورة، أو اكتب /cancel للإلغاء.',
            'proof_image_error' => 'تعذر قراءة الصورة. أعد إرسالها.',
            'review_title' => 'راجع بيانات طلب الشحن:',
            'review_transferred' => 'المبلغ المحوّل:',
            'review_expected' => 'الرصيد المتوقع:',
            'review_reference' => 'المرجع:',
            'review_ccp_not_required' => 'غير مطلوب لـ CCP',
            'acknowledge' => '☑️ أقر بصحة البيانات وأوافق على المراجعة',
            'deposit_registered' => '✅ تم تسجيل طلب الشحن #{id}.',
            'deposit_requested' => 'المبلغ المطلوب:',
            'deposit_admin_review' => 'سيتم تثبيت سعر الصرف وإضافة الرصيد بعد مراجعة الإدارة.',
            'deposit_customer_approved' => '✅ تمت الموافقة على طلب الشحن #{id}. تمت إضافة {amount} إلى محفظتك. رصيدك الحالي: {balance}',
            'deposit_customer_rejected' => '❌ تم رفض طلب الشحن #{id}. إذا كنت تعتقد أن هناك خطأ، تواصل مع الدعم: @T4J_3R.',
            'admin_approved_notified' => '✅ تم اعتماد طلب الشحن #{id} وإضافة الرصيد مرة واحدة، وتم إشعار العميل.',
            'admin_approved_notify_failed' => '✅ تم اعتماد طلب الشحن #{id} وإضافة الرصيد مرة واحدة، لكن تعذر إرسال إشعار Telegram للعميل. يرجى إبلاغه يدويًا.',
            'admin_approved_duplicate' => 'هذا الطلب معتمد سابقًا. لم تتم إضافة أي رصيد جديد.',
            'admin_rejected_notified' => 'تم رفض طلب الشحن #{id} وتم إشعار العميل.',
            'admin_rejected_notify_failed' => 'تم رفض طلب الشحن #{id}، لكن تعذر إرسال إشعار Telegram للعميل. يرجى إبلاغه يدويًا.',
            'admin_callback_approved' => 'تمت مراجعة طلب الشحن واعتماده.',
            'admin_callback_rejected' => 'تم رفض طلب الشحن.',
            'admin_final_approved' => 'تم اعتماد هذا الطلب بالفعل؛ لم تتم إضافة رصيد جديد من هذه المحاولة.',
            'admin_final_rejected' => 'تم رفض هذا الطلب بالفعل؛ لا يمكن تغيير حالته.',
            'admin_action_failed' => 'تعذر تنفيذ الإجراء. تحقق من حالة الطلب قبل إعادة المحاولة.',
            'admin_new_deposit_title' => '💵 <b>طلب شحن جديد #{id}</b>',
            'admin_user' => 'المستخدم:',
            'admin_method' => 'وسيلة الدفع:',
            'admin_requested_amount' => 'المبلغ المطلوب:',
            'admin_local_amount' => 'المبلغ بالدينار:',
            'admin_fx_rate' => 'سعر الصرف المتوقع عند الاعتماد:',
            'admin_estimated_balance' => 'الرصيد التقديري:',
            'admin_fx_unavailable' => 'غير قابل للتحويل بدقة بالسعر الحالي',
            'admin_transferred_amount' => 'المبلغ المحوّل:',
            'admin_reference' => 'المرجع:',
            'admin_ccp_reference' => 'غير مطلوب (CCP)',
            'admin_acknowledged' => 'تم',
            'admin_ack_missing' => 'غير موجود',
            'admin_approve_button' => '✅ اعتماد وإضافة المبلغ المحوّل',
            'admin_reject_button' => '❌ رفض الطلب',
            'admin_proof_caption' => 'إثبات تحويل طلب الشحن #{id}',
            'admin_settings_title' => '⚙️ <b>إدارة محفظة الدولار</b>',
            'admin_settings_description' => 'فعّل أو عطّل وسيلة الدفع. بيانات الاستلام للقراءة فقط وتُدار من متغيرات Railway.',
            'admin_enabled' => '🟢 مفعّلة',
            'admin_disabled' => '⚪ معطّلة',
            'admin_refresh_pending' => '🔄 تحديث طلبات الشحن المعلّقة',
            'admin_wallet_home' => '🔙 المحفظة',
            'admin_binance_review_title' => '⚠️ <b>طلبات Binance Pay تحتاج إلى مراجعة يدوية</b>',
            'admin_binance_review_description' => 'لم يتم تنفيذ أي خصم أو إضافة تلقائية. راجع حالة الاسترداد والدفتر المالي قبل التسوية.',
            'admin_provider_order' => 'طلب المزود:',
            'admin_original_amount' => 'المبلغ الأصلي:',
            'admin_transaction_id' => 'رقم المعاملة:',
            'admin_deposit_id' => 'طلب الشحن:',
            'admin_deposit_status' => 'حالة الإيداع:',
            'admin_unlinked' => 'غير مرتبط',
            'admin_tron_review_title' => '🔎 <b>تحويلات USDT TRC-20 المطابقة للإيصال أو المعزولة للمراجعة</b>',
            'admin_tron_review_description' => 'لا يوجد اعتماد أو إضافة رصيد من هذه القائمة؛ طابق التحويل مع طلب العميل وراجع المعاملة يدوياً.',
            'admin_tron_pending' => 'إيصال موثّق — بانتظار المراجعة',
            'admin_tron_quarantined' => 'تعارض في الإيصال — معزول للمراجعة',
            'admin_match_matched' => 'مرتبط بطلب شحن محدد',
            'admin_match_unmatched' => 'لم يُربط بطلب شحن بعد',
            'admin_match_amount_mismatch' => 'اختلاف في المبلغ',
            'admin_match_ambiguous' => 'معاملة ملتبسة — أكثر من حدث',
            'admin_match_deposit_closed' => 'طلب الشحن مغلق أو مرفوض',
            'admin_match_receipt_mismatch' => 'الإيصال لا يطابق الحدث',
            'admin_txid' => 'TXID:',
            'admin_contract' => 'عقد USDT:',
            'admin_event_index' => 'فهرس الحدث:',
            'admin_sender' => 'المرسل:',
            'admin_recipient' => 'المستلم:',
            'admin_amount' => 'المبلغ:',
            'admin_match_status' => 'حالة المطابقة:',
            'admin_linked_deposit' => 'طلب الإيداع المرتبط:',
            'admin_date' => 'التاريخ:',
            'admin_no_pending' => 'لا توجد طلبات شحن معلّقة حاليًا.',
            'admin_pending_title' => 'طلب الشحن #{id} · المستخدم {user}',
            'admin_amount_transferred' => 'المحوّل:',
            'admin_payment_method' => 'الوسيلة:',
            'admin_receipt_caption' => 'إثبات طلب الشحن #{id}',
            'admin_access_only' => '⛔ هذا القسم للإدارة فقط.',
            'admin_action_only' => '⛔ هذا الإجراء مخصص للإدارة فقط.',
            'admin_deposit_not_found' => 'طلب الشحن غير موجود.',
            'admin_already_approved' => 'تم اعتماد هذا الطلب مسبقًا؛ لم تتم إضافة رصيد جديد.',
            'admin_already_rejected' => 'هذا الطلب مرفوض مسبقًا ولا يمكن اعتماده أو رفضه مرة أخرى.',
            'admin_not_pending' => 'حالة هذا الطلب لم تعد معلّقة.',
            'admin_method_account_missing' => 'لا يمكن تفعيل الوسيلة قبل ضبط بيانات الاستلام في Railway Variables.',
            'admin_binance_config_missing' => 'لا يمكن تفعيل Binance Pay قبل ضبط مفاتيح API ورابط HTTPS للـ webhook في Railway Variables.',
            'admin_method_update_failed' => 'تعذر تحديث وسيلة الدفع. حاول مجددًا.',
            'deposit_created_failed' => '⚠️ تعذر تسجيل طلب الشحن. لم تتم إضافة أي رصيد؛ أعد المحاولة من زر الإقرار.',
            'deposit_session_expired' => 'انتهت جلسة طلب الشحن. ابدأ من جديد.',
            'deposit_cancelled' => 'تم إلغاء طلب الشحن.',
            'binance_open_button' => '💳 فتح الدفع الآمن عبر Binance Pay',
            'binance_status_button' => '🔄 تحقّق من حالة الدفع',
            'binance_ready' => 'تم تجهيز طلب الدفع بالدولار عبر Binance Pay.\\nرقم الطلب: <code>{trade}</code>\\nبعد إتمام الدفع، اضغط «تحقّق من حالة الدفع». لا تنشئ طلبًا جديدًا إذا تأخر الرد.',
            'binance_pending' => 'لم تؤكد Binance Pay اكتمال الدفع بعد. الحالة الحالية: {status}',
            'binance_closed' => 'تم إغلاق طلب Binance Pay دون دفع. يمكنك بدء طلب شحن جديد.',
            'binance_review' => 'وصلت نتيجة دفع تحتاج إلى مراجعة يدوية بسبب عدم تطابق بيانات الطلب. لم يتم إنشاء رصيد.',
            'binance_link_mismatch' => 'تعذر مطابقة الدفع مع الطلب المحلي. تم إيقاف الإضافة للمراجعة اليدوية.',
            'binance_deposit_pending' => '✅ تم التحقق من الدفع بنجاح وتسجيل طلب شحن معلّق للإدارة (#{id}).\\nالمبلغ: {amount}\\nسيُضاف الرصيد بعد اعتماد الإدارة فقط.',
            'binance_deposit_duplicate' => 'تم تسجيل الدفع سابقًا وربطه بطلب الشحن #{id}. لا يلزم إنشاء طلب آخر؛ الرصيد ينتظر اعتماد الإدارة.',
            'binance_check_failed' => 'تعذر التحقق من الدفع الآن. لم تتم إضافة أي رصيد. أعد المحاولة من زر التحقق في الطلب نفسه.',
            'binance_conflict' => 'توجد نتيجة متعارضة بين حالة الطلب وإشعار الدفع. أوقفنا الإجراء وأحلنا الطلب للمراجعة اليدوية.',
            'binance_not_found' => 'طلب الدفع غير موجود أو لا يخص حسابك.',
            'binance_create_failed' => 'تعذر إنشاء طلب Binance Pay لأن إعدادات التاجر أو رابط HTTPS للـ webhook غير مكتملة. لم ننشئ طلبًا جديدًا.',
            'binance_disabled' => 'تم إيقاف Binance Pay من الإدارة قبل إنشاء الطلب. اختر وسيلة دفع متاحة.',
            'binance_keep_order' => 'تعذر تأكيد إنشاء رابط الدفع. احتفظنا برقم الطلب نفسه لتجنب التكرار؛ استخدم زر التحقق أو تواصل مع الإدارة إذا لم يظهر رابط الدفع.',
            'binance_existing' => 'لديك طلب Binance Pay قائم. استخدم أزرار فتح الدفع أو التحقق في الرسالة السابقة.',
            'binance_cancel_blocked' => 'لديك طلب Binance Pay قائم. تحقّق من حالته أولاً؛ لا تنشئ طلبًا جديدًا لنفس عملية الدفع.',
            'cib_invoice_created' => '✅ <b>تم إنشاء طلب الدفع بنجاح</b>\\nالمبلغ: <b>{dzd}</b> (الرصيد المتوقع: {usd} USD)\\nطريقة الدفع: <b>{method}</b>\\nالمرجع: <code>{order}</code>\\n\\nاضغط زر الدفع لإكمال العملية. بعد تأكيد الدفع سيُرسل طلبك إلى الإدارة للمراجعة، ولن يضاف الرصيد إلا بعد الموافقة.',
            'cib_pay_button' => '💳 إتمام الدفع',
            'cib_cancel' => '❌ إلغاء',
            'cib_invoice_failed' => 'تعذر إنشاء رابط الدفع حاليًا. جرب لاحقًا أو تواصل مع الإدارة.',
            'cib_invoice_link_error' => 'تم تجهيز الفاتورة لكن تعذر ربطها بطلب محفظتك بأمان. لا تكمل الدفع؛ تواصل مع الإدارة.',
            'cib_pending' => '⏳ طلب الدفع ما زال قيد الانتظار. افتح زر الدفع لإكمال العملية. بعد التأكيد ستتم مراجعة الإيداع من الإدارة قبل إضافة الرصيد.',
            'cib_deposit_pending' => '✅ تم التحقق من الدفع وتسجيل طلب الشحن #{id} للمراجعة الإدارية.\\nالمبلغ: {amount}\\nسيُضاف الرصيد بعد موافقة الإدارة فقط.',
            'cib_proof_review' => 'راجع بيانات طلب الدفع:\\nالوسيلة: <b>{method}</b>\\nالمبلغ: <b>{dzd}</b> (تقريباً {usd} USD)\\nرقم الفاتورة: <code>{invoice}</code>\\n\\nاضغط الإقرار لإرسال الطلب للمراجعة. لن يضاف الرصيد قبل اعتماد الإدارة.',
            'generic_review' => 'اضغط زر الإقرار في رسالة مراجعة البيانات لإرسال طلبك.',
            'cancel_blocked_binance' => 'طلب Binance Pay تم إنشاؤه أو قد يكون قيد الإنشاء. استخدم زر التحقق أولاً ولا تبدأ طلبًا جديدًا.',
            'binance_not_paid_yet' => 'لم تؤكد Binance Pay اكتمال الدفع بعد. الحالة الحالية: {status}',
            'profile_phone_step' => '<b>أنشئ دفعك</b>\\n\\n<b>الخطوة 1 من 3 · رقم الهاتف</b>\\nاضغط على زر مشاركة رقم الهاتف أدناه لاستخدام الرقم المرتبط بحسابك على Telegram.',
            'profile_email_step' => '<b>أنشئ دفعك</b>\\n\\n<b>الخطوة 2 من 3 · البريد الإلكتروني</b>\\nأرسل عنوان بريدك الإلكتروني، مثل you@example.com.',
            'profile_name_step' => '<b>أنشئ دفعك</b>\\n\\n<b>الخطوة 3 من 3 · الاسم الكامل</b>\\nأرسل الاسم الذي سيظهر في الفاتورة. يمكنك استخدام لغتك.',
            'profile_phone_invalid' => 'رقم الهاتف المشارك غير صالح. حاول مشاركة الرقم مجددًا.',
            'profile_phone_wrong_user' => 'يجب مشاركة رقم هاتف حسابك أنت، وليس جهة اتصال أخرى.',
            'profile_phone_share' => 'اضغط زر «مشاركة رقم الهاتف» لإرسال الرقم المرتبط بحساب Telegram.',
            'profile_email_invalid' => 'البريد الإلكتروني غير صالح. أعد إرساله بصيغة صحيحة مثل you@example.com.',
            'profile_name_invalid' => 'الاسم غير صالح. أرسل اسمًا من حرفين إلى 120 حرفًا.',
            'profile_save_failed' => 'تعذر حفظ بيانات الدفع الآن. لم يتم إنشاء أي فاتورة. حاول لاحقًا.',
            'profile_saved' => '<b>✅ تم حفظ بيانات الفوترة بنجاح</b>\\nلن نطلب منك إدخالها مرة أخرى.\\n\\n💳 <b>اختر مبلغ الشحن بالدينار الجزائري (دج)</b>',
            'profile_cancelled' => 'تم إلغاء تسجيل بيانات الدفع.',
            'profile_back' => 'تم الرجوع. اختر وسيلة الدفع من المحفظة مجددًا.',
            'cib_exchange_unavailable' => 'تعذر التحقق من سعر الصرف حاليًا. لم يتم إنشاء أي فاتورة؛ حاول لاحقًا أو تواصل مع الإدارة.',
            'cib_customer_unavailable' => 'تعذر تجهيز بيانات الدفع حاليًا. لم يتم إنشاء فاتورة؛ حاول لاحقًا أو تواصل مع الإدارة.',
            'cib_intent_failed' => 'تعذر حفظ طلب الشحن بأمان. لم يتم إنشاء فاتورة. حاول لاحقًا.',
        ],
        'en' => [
            'main_menu' => '🔙 Main menu',
            'choose_payment' => '💳 <b>Wallet</b>\n\n💰 Balance: <b>{balance}</b>\nTop-up limits: <b>$0.1 — $100</b>\n\nChoose a method ⬇️',
            'custom_amount' => '👛 Custom amount',
            'cancel' => '❌ Cancel',
            'ccp_title' => '🫥 <b>Top up via CCP / BaridiMob</b>\n<blockquote>In DZD · handled directly by support</blockquote>\n1️⃣ Send the amount to the admin\n2️⃣ Receive the account details and make the transfer\n3️⃣ Receive a recharge code and enter it here to add the balance\n\n🛡 This top-up method is handled by the admin only.',
            'ccp_admin' => '💬 Pay via admin',
            'back' => '⬅️ Back',
            'payment_details' => 'Payment method: <b>{method}</b>',
            'payment_amount_dzd' => '\\n<blockquote>Enter the top-up amount in Algerian dinars (DZD), e.g. <code>1000</code>.</blockquote>',
            'payment_amount_usd' => '\\n\\nSend the requested amount in USD, e.g. <code>10.00</code>.',
            'payment_amount_local' => '\\nExchange rate: <b>{rate} DZD = 1 USD</b>. Send the amount you transferred in DZD (multiples of 5 DZD; minimum {rate} DZD).',
            'custom_dzd_prompt' => '👛 <b>Custom amount</b>\\n\\n<blockquote>Send the amount in Algerian dinars (DZD).</blockquote>',
            'start_again' => 'Please choose a payment method again from your wallet.',
            'method_unavailable' => 'This payment method is currently unavailable. Choose another method.',
            'binance_unconfigured' => 'Binance Pay is not fully configured at the moment.',
            'binance_config_required' => 'Binance Pay is not configured. The merchant settings and secure webhook URL must be configured in Railway.',
            'card_unavailable' => 'Electronic payment is temporarily unavailable. Please contact support.',
            'local_unavailable' => 'Local payment methods are temporarily unavailable because the system exchange rate is not configured.',
            'amount_invalid_usd' => 'Send a valid USD amount, e.g. 10.00 (maximum: $1,000,000).',
            'amount_invalid_local' => 'Send a valid whole amount in DZD, e.g. 2500.',
            'amount_local_min' => 'Invalid amount. Minimum: {rate} DZD, in multiples of 5 DZD.',
            'amount_invalid_dzd' => 'This DZD amount cannot be converted precisely to USD cents. Minimum: {rate}. No invoice was created.',
            'amount_over_limit' => 'The amount exceeds the allowed limit. No invoice was created.',
            'actual_amount_prompt' => 'Send the amount you actually transferred in USD (e.g. 10.00).',
            'actual_amount_exceeds' => 'The transferred amount cannot exceed the requested amount. Send the correct amount or cancel and start again.',
            'reference_prompt' => 'Send the transfer reference or TXID.',
            'txid_prompt' => 'Send the TRON transaction TXID (64 hexadecimal characters). You may include or omit the 0x prefix.',
            'baridi_reference_prompt' => 'Send the BaridiMob transaction number exactly as shown, preserving any leading zeros.',
            'ccp_proof_prompt' => 'Send a photo of your CCP receipt. A transaction number is not required for CCP.',
            'baridi_reference_invalid' => 'The BaridiMob reference must contain digits only. Preserve any leading zeros.',
            'ccp_no_reference' => 'CCP does not require a transaction number. Send the receipt photo directly.',
            'reference_invalid' => 'Send a valid transfer reference of no more than 160 characters.',
            'txid_invalid' => 'Invalid TXID. Send the 64-character hexadecimal TRON transaction ID, with or without 0x.',
            'proof_prompt' => 'Send a clear photo of your transfer receipt.',
            'proof_as_photo' => 'Send the receipt as a photo, or type /cancel to cancel.',
            'proof_image_error' => 'We could not read the image. Please send it again.',
            'review_title' => 'Review your top-up details:',
            'review_transferred' => 'Amount transferred:',
            'review_expected' => 'Expected balance:',
            'review_reference' => 'Reference:',
            'review_ccp_not_required' => 'Not required for CCP',
            'acknowledge' => '☑️ I confirm these details and agree to the review',
            'deposit_registered' => '✅ Top-up request #{id} has been submitted.',
            'deposit_requested' => 'Requested amount:',
            'deposit_admin_review' => 'The exchange rate will be finalized and the balance added after admin review.',
            'deposit_customer_approved' => '✅ Your top-up request #{id} was approved. {amount} has been added to your wallet. Current balance: {balance}',
            'deposit_customer_rejected' => '❌ Your top-up request #{id} was rejected. If you believe this is a mistake, contact support: @T4J_3R.',
            'admin_approved_notified' => '✅ Top-up request #{id} was approved and credited once. The customer was notified.',
            'admin_approved_notify_failed' => '✅ Top-up request #{id} was approved and credited once, but Telegram could not notify the customer. Please inform them manually.',
            'admin_approved_duplicate' => 'This request was already approved. No additional balance was added.',
            'admin_rejected_notified' => 'Top-up request #{id} was rejected. The customer was notified.',
            'admin_rejected_notify_failed' => 'Top-up request #{id} was rejected, but Telegram could not notify the customer. Please inform them manually.',
            'admin_callback_approved' => 'Top-up request review completed and approved.',
            'admin_callback_rejected' => 'Top-up request rejected.',
            'admin_final_approved' => 'This request was already approved. No additional balance was added by this attempt.',
            'admin_final_rejected' => 'This request was already rejected and cannot be changed.',
            'admin_action_failed' => 'Could not complete the action. Check the request status before trying again.',
            'admin_new_deposit_title' => '💵 <b>New top-up request #{id}</b>',
            'admin_user' => 'User:',
            'admin_method' => 'Payment method:',
            'admin_requested_amount' => 'Requested amount:',
            'admin_local_amount' => 'Amount in DZD:',
            'admin_fx_rate' => 'Exchange rate at approval:',
            'admin_estimated_balance' => 'Estimated balance:',
            'admin_fx_unavailable' => 'Cannot be converted precisely at the current rate',
            'admin_transferred_amount' => 'Amount transferred:',
            'admin_reference' => 'Reference:',
            'admin_ccp_reference' => 'Not required (CCP)',
            'admin_acknowledged' => 'Confirmed',
            'admin_ack_missing' => 'Missing',
            'admin_approve_button' => '✅ Approve and credit transferred amount',
            'admin_reject_button' => '❌ Reject request',
            'admin_proof_caption' => 'Transfer proof for top-up request #{id}',
            'admin_settings_title' => '⚙️ <b>Wallet administration</b>',
            'admin_settings_description' => 'Enable or disable payment methods. Receiving details are read-only and managed through Railway variables.',
            'admin_enabled' => '🟢 Enabled',
            'admin_disabled' => '⚪ Disabled',
            'admin_refresh_pending' => '🔄 Refresh pending top-up requests',
            'admin_wallet_home' => '🔙 Wallet',
            'admin_binance_review_title' => '⚠️ <b>Binance Pay requests requiring manual review</b>',
            'admin_binance_review_description' => 'No automatic debit or credit was performed. Review the refund state and ledger before reconciliation.',
            'admin_provider_order' => 'Provider order:',
            'admin_original_amount' => 'Original amount:',
            'admin_transaction_id' => 'Transaction ID:',
            'admin_deposit_id' => 'Top-up request:',
            'admin_deposit_status' => 'Deposit status:',
            'admin_unlinked' => 'Not linked',
            'admin_tron_review_title' => '🔎 <b>USDT TRC-20 transfers matched to receipts or quarantined for review</b>',
            'admin_tron_review_description' => 'This list cannot approve or credit funds. Match each transfer to the customer request and review it manually.',
            'admin_tron_pending' => 'Verified receipt — awaiting review',
            'admin_tron_quarantined' => 'Receipt conflict — quarantined for review',
            'admin_match_matched' => 'Linked to a specific top-up request',
            'admin_match_unmatched' => 'Not linked to a top-up request',
            'admin_match_amount_mismatch' => 'Amount mismatch',
            'admin_match_ambiguous' => 'Ambiguous transaction — multiple events',
            'admin_match_deposit_closed' => 'Top-up request is closed or rejected',
            'admin_match_receipt_mismatch' => 'Receipt does not match the event',
            'admin_txid' => 'TXID:',
            'admin_contract' => 'USDT contract:',
            'admin_event_index' => 'Event index:',
            'admin_sender' => 'Sender:',
            'admin_recipient' => 'Recipient:',
            'admin_amount' => 'Amount:',
            'admin_match_status' => 'Match status:',
            'admin_linked_deposit' => 'Linked deposit:',
            'admin_date' => 'Date:',
            'admin_no_pending' => 'There are no pending top-up requests.',
            'admin_pending_title' => 'Top-up request #{id} · user {user}',
            'admin_amount_transferred' => 'Transferred:',
            'admin_payment_method' => 'Method:',
            'admin_receipt_caption' => 'Receipt for request #{id}',
            'admin_access_only' => '⛔ This section is for administrators only.',
            'admin_action_only' => '⛔ This action is restricted to administrators.',
            'admin_deposit_not_found' => 'Top-up request not found.',
            'admin_already_approved' => 'This request was already approved. No additional balance was added.',
            'admin_already_rejected' => 'This request was already rejected and cannot be approved or rejected again.',
            'admin_not_pending' => 'This request is no longer pending.',
            'admin_method_account_missing' => 'Set the receiving details in Railway Variables before enabling this method.',
            'admin_binance_config_missing' => 'Configure the Binance Pay API keys and HTTPS webhook URL in Railway Variables before enabling this method.',
            'admin_method_update_failed' => 'Could not update the payment method. Please try again.',
            'deposit_created_failed' => '⚠️ Could not submit the top-up request. No balance was added. Please retry using the confirmation button.',
            'deposit_session_expired' => 'Your top-up session has expired. Please start again.',
            'deposit_cancelled' => 'Top-up request cancelled.',
            'binance_open_button' => '💳 Pay securely with Binance Pay',
            'binance_status_button' => '🔄 Check payment status',
            'binance_ready' => 'Your Binance Pay USD payment request is ready.\\nOrder: <code>{trade}</code>\\nAfter paying, tap “Check payment status”. Do not create another request if the response is delayed.',
            'binance_pending' => 'Binance Pay has not confirmed the payment yet. Current status: {status}',
            'binance_closed' => 'The Binance Pay request was closed without payment. You can start a new top-up.',
            'binance_review' => 'The payment result requires manual review because the order details do not match. No wallet balance was created.',
            'binance_link_mismatch' => 'We could not match the payment to the local order. Credit has been stopped for manual review.',
            'binance_deposit_pending' => '✅ Payment verified. Top-up request #{id} is awaiting admin review.\\nAmount: {amount}\\nFunds will be added only after admin approval.',
            'binance_deposit_duplicate' => 'This payment was already recorded and linked to top-up request #{id}. Do not create another request; the balance is awaiting admin approval.',
            'binance_check_failed' => 'Could not verify the payment right now. No balance was added. Retry using the verification button on the same request.',
            'binance_conflict' => 'The order status conflicts with the payment notification. We stopped processing and sent the request for manual review.',
            'binance_not_found' => 'Payment request not found, or it does not belong to your account.',
            'binance_create_failed' => 'Could not create a Binance Pay request because the merchant settings or HTTPS webhook URL are incomplete. No new request was created.',
            'binance_disabled' => 'Binance Pay was disabled by the administrator before the request was created. Choose an available payment method.',
            'binance_keep_order' => 'We could not confirm that the payment link was created. The same order number has been retained to prevent duplicates. Use the status button or contact support if no link appears.',
            'binance_existing' => 'You already have a Binance Pay request. Use the payment or status buttons in the previous message.',
            'binance_cancel_blocked' => 'You already have a Binance Pay request. Check its status first; do not create another request for the same payment.',
            'cib_invoice_created' => '✅ <b>Your payment request has been created</b>\\nAmount: <b>{dzd}</b> (expected balance: {usd} USD)\\nPayment method: <b>{method}</b>\\nReference: <code>{order}</code>\\n\\nTap Pay to complete the transaction. After payment is confirmed, your request goes to admin review; funds are added only after approval.',
            'cib_pay_button' => '💳 Complete payment',
            'cib_cancel' => '❌ Cancel',
            'cib_invoice_failed' => 'Could not create the payment link right now. Please try later or contact support.',
            'cib_invoice_link_error' => 'The invoice was created, but we could not securely link it to your wallet request. Do not pay; contact support.',
            'cib_pending' => '⏳ Your payment request is still pending. Open the payment button to complete it. After confirmation, an administrator will review the deposit before funds are added.',
            'cib_deposit_pending' => '✅ Payment verified. Top-up request #{id} is awaiting admin review.\\nAmount: {amount}\\nFunds will be added only after admin approval.',
            'cib_proof_review' => 'Review your payment details:\\nMethod: <b>{method}</b>\\nAmount: <b>{dzd}</b> (approximately {usd} USD)\\nInvoice: <code>{invoice}</code>\\n\\nTap confirm to submit the request for review. Funds will not be added before admin approval.',
            'generic_review' => 'Tap the confirmation button in the details review message to submit your request.',
            'cancel_blocked_binance' => 'Your Binance Pay request has been created or may still be processing. Check its status first; do not start another request.',
            'binance_not_paid_yet' => 'Binance Pay has not confirmed the payment yet. Current status: {status}',
            'profile_phone_step' => '<b>Set up your payment</b>\\n\\n<b>Step 1 of 3 · Phone number</b>\\nTap the button below to share the phone number linked to your Telegram account.',
            'profile_email_step' => '<b>Set up your payment</b>\\n\\n<b>Step 2 of 3 · Email address</b>\\nSend your email address, e.g. you@example.com.',
            'profile_name_step' => '<b>Set up your payment</b>\\n\\n<b>Step 3 of 3 · Full name</b>\\nSend the name that should appear on the invoice.',
            'profile_phone_invalid' => 'The shared phone number is invalid. Please share it again.',
            'profile_phone_wrong_user' => 'Please share your own Telegram account phone number, not another contact’s number.',
            'profile_phone_share' => 'Tap “Share phone number” to send the number linked to your Telegram account.',
            'profile_email_invalid' => 'Invalid email address. Send a valid address, e.g. you@example.com.',
            'profile_name_invalid' => 'Invalid name. Send a name between 2 and 120 characters.',
            'profile_save_failed' => 'Could not save your payment details. No invoice was created. Please try later.',
            'profile_saved' => '<b>✅ Billing details saved</b>\\nYou will not need to enter them again.\\n\\n💳 <b>Choose your top-up amount in DZD</b>',
            'profile_cancelled' => 'Payment details registration cancelled.',
            'profile_back' => 'Back. Please choose a payment method from your wallet again.',
            'cib_exchange_unavailable' => 'Could not verify the exchange rate. No invoice was created. Please try later or contact support.',
            'cib_customer_unavailable' => 'Could not prepare your payment details. No invoice was created. Please try later or contact support.',
            'cib_intent_failed' => 'Could not securely save your top-up request. No invoice was created. Please try later.',
        ],
    ];
    $language = $language === 'en' ? 'en' : 'ar';
    $value = $translations[$language][$key] ?? $key;
    $value = str_replace('\\\\n', "\n", $value);
    return str_replace('\\n', "\n", $value);
}

function wallet_show_home(mysqli $db, int $chatId, int $userId): void
{
    $balance = wallet_balance($db, $userId);
    $lang = defined('USER_LANG') ? USER_LANG : 'ar';
    bot('sendMessage', [
        'chat_id' => $chatId,
        'text' => t('wallet_title', ['balance' => wallet_format_display_currency($balance)], $lang),
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => [
            [['text' => t('btn_deposit', [], $lang), 'callback_data' => 'w|deposit']],
            [['text' => '🔙 القائمة الرئيسية', 'callback_data' => 'tobot']],
        ]]),
    ]);
}

function wallet_public_payment_text(string $text): string
{
    $text = preg_replace('/chargily(?:\\s*pay)?/iu', '', $text) ?? $text;
    $text = preg_replace('/شارجيلي(?:\\s*Pay)?/iu', '', $text) ?? $text;
    $text = preg_replace('/[ \\t]{2,}/u', ' ', $text) ?? $text;
    return trim($text);
}

function wallet_amount_keyboard(): array
{
    $lang = wallet_ui_language();
    return ['inline_keyboard' => [
        [
            ['text' => $lang === 'en' ? '250 DZD' : '250 دج', 'callback_data' => 'w|quick|250'],
            ['text' => $lang === 'en' ? '500 DZD' : '500 دج', 'callback_data' => 'w|quick|500'],
            ['text' => $lang === 'en' ? '1000 DZD' : '1000 دج', 'callback_data' => 'w|quick|1000'],
        ],
        [
            ['text' => $lang === 'en' ? '1500 DZD' : '1500 دج', 'callback_data' => 'w|quick|1500'],
            ['text' => $lang === 'en' ? '2000 DZD' : '2000 دج', 'callback_data' => 'w|quick|2000'],
        ],
        [['text' => wallet_ui_text('custom_amount', $lang), 'callback_data' => 'w|custom']],
        [['text' => wallet_ui_text('cancel', $lang), 'callback_data' => 'w|cancel']],
    ]];
}

function wallet_show_ccp_support(int $chatId): void
{
    $lang = wallet_ui_language();
    bot('sendMessage', [
        'chat_id' => $chatId,
        'text' => wallet_ui_text('ccp_title', $lang),
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => [
            [['text' => wallet_ui_text('ccp_admin', $lang), 'url' => 'https://t.me/T4J_3R']],
            [['text' => wallet_ui_text('back', $lang), 'callback_data' => 'w|deposit']],
        ]]),
    ]);
}

function wallet_show_methods(mysqli $db, int $chatId, int $userId): void
{
    $lang = wallet_ui_language();
    $methods = wallet_payment_methods($db, true);
    $enabled = [];
    foreach ($methods as $method) {
        $enabled[(string) $method['method_key']] = true;
    }

    $rows = [];
    if (!empty($enabled['bybit'])) {
        $rows[] = [['text' => '🔶 Bybit', 'callback_data' => 'w|method|bybit']];
    }
    if (!empty($enabled['binance_pay'])) {
        $rows[] = [['text' => '🟡 Binance Pay', 'callback_data' => 'w|method|binance_pay']];
    }
    if (!empty($enabled['usdt_trc20'])) {
        $rows[] = [['text' => '💵 USDT TRC20', 'callback_data' => 'w|method|usdt_trc20']];
    }
    if (!empty($enabled['chargily_cib']) && chargily_is_configured()) {
        $rows[] = [['text' => '💳 CIB / SATIM', 'callback_data' => 'w|method|chargily_cib']];
    }
    $rows[] = [['text' => '📮 CCP / BaridiMob', 'callback_data' => 'w|support_ccp']];
    $rows[] = [['text' => $lang === 'en' ? '⭐ Top up via Telegram Stars' : '⭐ شحن عبر نجوم Telegram', 'callback_data' => 'w|stars']];
    $rows[] = [['text' => wallet_ui_text('main_menu', $lang), 'callback_data' => 'tobot']];

    $walletText = str_replace(
        '{balance}',
        '$' . wallet_format_display_currency(wallet_balance($db, $userId)),
        wallet_ui_text('choose_payment', $lang)
    );
    bot('sendMessage', [
        'chat_id' => $chatId,
        'text' => $walletText,
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => $rows]),
    ]);
}

function wallet_notify_admins(mysqli $db, array $deposit): void
{
    $methodLabel = (string) $deposit['payment_method'];
    foreach (wallet_payment_methods($db, false) as $method) {
        if ($method['method_key'] === $deposit['payment_method']) $methodLabel = wallet_public_payment_text((string) $method['label']);
    }
    foreach (wallet_admin_ids($db) as $adminId) {
        $lang = wallet_ui_language_for_user((int) $adminId);
        $local = in_array((string) $deposit['payment_method'], ['baridimob', 'ccp'], true);
        $estimated = $local ? wallet_local_preview_usd_cents((int) $deposit['actual_amount_dzd']) : null;
        $text = str_replace('{id}', (string) (int) $deposit['id'], wallet_ui_text('admin_new_deposit_title', $lang)) . "\n"
            . wallet_ui_text('admin_user', $lang) . ' <code>' . (int) $deposit['user_id'] . "</code>\n"
            . wallet_ui_text('admin_method', $lang) . ' ' . htmlspecialchars($methodLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n"
            . wallet_ui_text('admin_requested_amount', $lang) . ' <b>' . wallet_format_display_currency((int) $deposit['amount_cents']) . "</b>\n"
            . ($local
                ? wallet_ui_text('admin_local_amount', $lang) . ' <b>' . wallet_format_dzd((int) $deposit['actual_amount_dzd']) . "</b>\n"
                    . wallet_ui_text('admin_fx_rate', $lang) . ' ' . wallet_local_rate_display() . "\n"
                    . wallet_ui_text('admin_estimated_balance', $lang) . ' <b>' . ($estimated === null
                        ? wallet_ui_text('admin_fx_unavailable', $lang) : wallet_format_display_currency($estimated)) . "</b>\n"
                : wallet_ui_text('admin_transferred_amount', $lang) . ' <b>' . wallet_format_display_currency((int) $deposit['actual_amount_cents']) . "</b>\n")
            . wallet_ui_text('admin_reference', $lang) . ' <code>' . htmlspecialchars((string) $deposit['payment_method'] === 'ccp'
                ? wallet_ui_text('admin_ccp_reference', $lang) : (string) $deposit['payment_reference'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>\n"
            . (!empty($deposit['acknowledged']) ? wallet_ui_text('admin_acknowledged', $lang) : wallet_ui_text('admin_ack_missing', $lang));
        bot('sendMessage', [
            'chat_id' => $adminId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => wallet_ui_text('admin_approve_button', $lang), 'callback_data' => 'w|approve|' . (int) $deposit['id']]],
                [['text' => wallet_ui_text('admin_reject_button', $lang), 'callback_data' => 'w|reject|' . (int) $deposit['id']]],
            ]]),
        ]);
        $proofId = (string) ($deposit['proof_file_id'] ?? '');
        if ($proofId !== '' && !str_starts_with($proofId, 'binancepay:') && !str_starts_with($proofId, 'telegram-stars:') && !str_starts_with($proofId, 'chargilypay:')) {
            bot('sendPhoto', [
                'chat_id' => $adminId,
                'photo' => $proofId,
                'caption' => str_replace('{id}', (string) (int) $deposit['id'], wallet_ui_text('admin_proof_caption', $lang)),
            ]);
        }
    }
}

function wallet_show_admin(mysqli $db, int $chatId): void
{
    $lang = wallet_ui_language_for_user($chatId);
    $methods = wallet_payment_methods($db, false);
    $rows = [];
    foreach ($methods as $method) {
        if ((string) $method['method_key'] === 'telegram_stars') continue;
        $state = ((int) $method['enabled'] === 1 && $method['account_info'] !== '')
            ? wallet_ui_text('admin_enabled', $lang) : wallet_ui_text('admin_disabled', $lang);
        $rows[] = [[
            'text' => $state . ' · ' . wallet_public_payment_text((string) $method['label']),
            'callback_data' => 'w|toggle|' . $method['method_key'],
        ]];
    }
    $rows[] = [['text' => wallet_ui_text('admin_refresh_pending', $lang), 'callback_data' => 'w|admin']];
    $rows[] = [['text' => wallet_ui_text('admin_wallet_home', $lang), 'callback_data' => 'w|home']];
    bot('sendMessage', [
        'chat_id' => $chatId,
        'text' => wallet_ui_text('admin_settings_title', $lang) . "\n" . wallet_ui_text('admin_settings_description', $lang),
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => $rows]),
    ]);
    $reviewOrders = wallet_binance_review_orders($db, 20);
    if ($reviewOrders) {
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => wallet_ui_text('admin_binance_review_title', $lang) . "\n" . wallet_ui_text('admin_binance_review_description', $lang),
            'parse_mode' => 'HTML',
        ]);
        foreach ($reviewOrders as $reviewOrder) {
            $depositStatus = (string) ($reviewOrder['deposit_status'] ?? '');
            $depositLabel = $depositStatus === '' ? wallet_ui_text('admin_unlinked', $lang) : $depositStatus;
            bot('sendMessage', [
                'chat_id' => $chatId,
                'text' => wallet_ui_text('admin_provider_order', $lang) . ' ' . (string) $reviewOrder['merchant_trade_no']
                    . "\n" . wallet_ui_text('admin_user', $lang) . ' ' . (int) $reviewOrder['user_id']
                    . "\n" . wallet_ui_text('admin_original_amount', $lang) . ' ' . wallet_format_display_currency((int) $reviewOrder['amount_cents'])
                    . "\n" . wallet_ui_text('admin_transaction_id', $lang) . ' ' . (string) ($reviewOrder['transaction_id'] ?? '')
                    . "\n" . wallet_ui_text('admin_deposit_id', $lang) . ' ' . (int) ($reviewOrder['deposit_id'] ?? 0)
                    . "\n" . wallet_ui_text('admin_deposit_status', $lang) . ' ' . $depositLabel,
            ]);
        }
    }

    // TRC-20 events are evidence-only. Show verified receipt matches and
    // quarantined mismatches for visibility; never offer a wallet-credit button here.
    $tronEvents = $db->query("SELECT transaction_id,event_index,contract_address,sender_address,recipient_address,
        amount_cents,status,matched_deposit_id,match_status,created_at FROM tron_usdt_events
        WHERE status IN ('pending_review','review_required')
        ORDER BY created_at DESC,id DESC LIMIT 20");
    if ($tronEvents && $tronEvents->num_rows > 0) {
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => wallet_ui_text('admin_tron_review_title', $lang) . "\n" . wallet_ui_text('admin_tron_review_description', $lang),
            'parse_mode' => 'HTML',
        ]);
        while ($event = $tronEvents->fetch_assoc()) {
            $statusLabel = $event['status'] === 'pending_review'
                ? wallet_ui_text('admin_tron_pending', $lang) : wallet_ui_text('admin_tron_quarantined', $lang);
            $matchKey = 'admin_match_' . (string) $event['match_status'];
            $matchStatusLabel = wallet_ui_text($matchKey, $lang);
            if ($matchStatusLabel === $matchKey) $matchStatusLabel = wallet_ui_text('admin_match_unmatched', $lang);
            bot('sendMessage', [
                'chat_id' => $chatId,
                'text' => $statusLabel
                    . "\n" . wallet_ui_text('admin_txid', $lang) . ' ' . (string) $event['transaction_id']
                    . "\n" . wallet_ui_text('admin_contract', $lang) . ' ' . (string) $event['contract_address']
                    . "\n" . wallet_ui_text('admin_event_index', $lang) . ' ' . (int) $event['event_index']
                    . "\n" . wallet_ui_text('admin_sender', $lang) . ' ' . (string) $event['sender_address']
                    . "\n" . wallet_ui_text('admin_recipient', $lang) . ' ' . (string) $event['recipient_address']
                    . "\n" . wallet_ui_text('admin_amount', $lang) . ' ' . wallet_format_display_currency((int) $event['amount_cents'])
                    . "\n" . wallet_ui_text('admin_match_status', $lang) . ' ' . $matchStatusLabel
                    . "\n" . wallet_ui_text('admin_linked_deposit', $lang) . ' ' . (int) ($event['matched_deposit_id'] ?? 0)
                    . "\n" . wallet_ui_text('admin_date', $lang) . ' ' . (string) $event['created_at'],
            ]);
        }
    }

    $pending = wallet_recent_deposits($db, 'pending', 30);
    if (!$pending) {
        bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('admin_no_pending', $lang)]);
        return;
    }
    foreach ($pending as $deposit) {
        $methodLabel = $deposit['payment_method'];
        foreach ($methods as $method) {
            if ($method['method_key'] === $deposit['payment_method']) $methodLabel = wallet_public_payment_text((string) $method['label']);
        }
        $local = in_array((string) $deposit['payment_method'], ['baridimob', 'ccp'], true);
        $estimated = $local ? wallet_local_preview_usd_cents((int) $deposit['actual_amount_dzd']) : null;
        $pendingTitle = str_replace(
            ['{id}', '{user}'],
            [(string) (int) $deposit['id'], (string) (int) $deposit['user_id']],
            wallet_ui_text('admin_pending_title', $lang)
        );
        $pendingText = $pendingTitle . "\n"
            . wallet_ui_text('admin_requested_amount', $lang) . ' ' . wallet_format_display_currency((int) $deposit['amount_cents']) . "\n"
            . ($local
                ? wallet_ui_text('admin_amount_transferred', $lang) . ' ' . wallet_format_dzd((int) $deposit['actual_amount_dzd']) . "\n"
                    . wallet_ui_text('admin_fx_rate', $lang) . ' ' . wallet_local_rate_display() . "\n"
                    . wallet_ui_text('admin_estimated_balance', $lang) . ' ' . ($estimated === null
                        ? wallet_ui_text('admin_fx_unavailable', $lang) : wallet_format_display_currency($estimated)) . "\n"
                : wallet_ui_text('admin_amount_transferred', $lang) . ' ' . wallet_format_display_currency((int) $deposit['actual_amount_cents']) . "\n")
            . wallet_ui_text('admin_payment_method', $lang) . ' ' . $methodLabel . "\n"
            . wallet_ui_text('admin_reference', $lang) . ' ' . ((string) $deposit['payment_method'] === 'ccp'
                ? wallet_ui_text('admin_ccp_reference', $lang) : (string) $deposit['payment_reference']);
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => $pendingText,
            'reply_markup' => json_encode(['inline_keyboard' => [[
                ['text' => wallet_ui_text('admin_approve_button', $lang), 'callback_data' => 'w|approve|' . (int) $deposit['id']],
                ['text' => wallet_ui_text('admin_reject_button', $lang), 'callback_data' => 'w|reject|' . (int) $deposit['id']],
            ]]]),
        ]);
        $proofId = (string) ($deposit['proof_file_id'] ?? '');
        if ($proofId !== '' && !str_starts_with($proofId, 'binancepay:') && !str_starts_with($proofId, 'telegram-stars:') && !str_starts_with($proofId, 'chargilypay:')) {
            bot('sendPhoto', [
                'chat_id' => $chatId,
                'photo' => $proofId,
                'caption' => str_replace('{id}', (string) (int) $deposit['id'], wallet_ui_text('admin_receipt_caption', $lang)),
            ]);
        }
    }
}

function wallet_stars_parse_payload(string $payload): ?array
{
    if (!preg_match('/^stars_payment\\|([1-9][0-9]{0,8})\\|([1-9][0-9]{0,19})\\|([a-f0-9]{32})$/D', $payload, $matches)) {
        return null;
    }
    $stars = (int) $matches[1];
    $userId = (int) $matches[2];
    if ($stars < WALLET_STARS_PER_USD || $stars > WALLET_STARS_MAX || $userId <= 0) return null;
    return ['stars' => $stars, 'user_id' => $userId, 'nonce' => $matches[3]];
}

function wallet_stars_validate_precheckout($query): bool
{
    if (!is_object($query)) return false;
    $invoice = wallet_stars_parse_payload((string) ($query->invoice_payload ?? ''));
    return $invoice !== null
        && strtoupper((string) ($query->currency ?? '')) === 'XTR'
        && (int) ($query->total_amount ?? 0) === (int) $invoice['stars']
        && (int) ($query->from->id ?? 0) === (int) $invoice['user_id'];
}

function wallet_stars_validate_successful_payment($payment, int $payerUserId): ?array
{
    if (!is_object($payment) || $payerUserId <= 0) return null;
    $invoice = wallet_stars_parse_payload((string) ($payment->invoice_payload ?? ''));
    $chargeId = trim((string) ($payment->telegram_payment_charge_id ?? ''));
    if ($invoice === null
        || strtoupper((string) ($payment->currency ?? '')) !== 'XTR'
        || (int) ($payment->total_amount ?? 0) !== (int) $invoice['stars']
        || (int) $invoice['user_id'] !== $payerUserId
        || $chargeId === ''
        || strlen($chargeId) > 160) {
        return null;
    }
    $invoice['charge_id'] = $chargeId;
    return $invoice;
}

/**
 * Credit a verified Telegram Stars payment exactly once via the USD ledger.
 * The Telegram payment charge ID makes retries idempotent.
 */
function wallet_credit_telegram_stars_payment(mysqli $db, $payment, int $payerUserId, int $ownerId = 0): array
{
    $verified = wallet_stars_validate_successful_payment($payment, $payerUserId);
    if ($verified === null) {
        throw new InvalidArgumentException('بيانات دفع Telegram Stars غير صالحة أو غير مطابقة.');
    }
    $stars = (int) $verified['stars'];
    $targetUserId = (int) $verified['user_id'];
    $chargeId = (string) $verified['charge_id'];
    $amountCents = wallet_stars_to_usd_cents($stars);
    $actorId = $ownerId > 0 ? $ownerId : $targetUserId;
    $nonce = substr(hash('sha256', 'telegram-stars-charge:' . $chargeId), 0, 32);
    $depositId = wallet_create_deposit(
        $db,
        $targetUserId,
        $amountCents,
        'telegram_stars',
        $chargeId,
        'telegram-stars:' . $chargeId,
        'wallet-deposit:' . $targetUserId . ':' . $nonce,
        $amountCents,
        true,
        true
    );
    // Telegram's successful_payment is authoritative; approve exactly once.
    $credit = wallet_approve_deposit($db, $depositId, $actorId);
    return [
        'ok' => true,
        'duplicate' => (bool) ($credit['duplicate'] ?? false),
        'deposit_id' => $depositId,
        'target_user_id' => $targetUserId,
        'stars' => $stars,
        'usd_cents' => $amountCents,
        'balance_cents' => (int) ($credit['balance_cents'] ?? 0),
    ];
}

function wallet_binance_is_configured(): bool
{
    if (!defined('BINANCE_PAY_API_KEY') || !defined('BINANCE_PAY_SECRET_KEY') || !defined('BINANCE_PAY_WEBHOOK_URL')) {
        return false;
    }
    $url = parse_url((string) BINANCE_PAY_WEBHOOK_URL);
    return trim((string) BINANCE_PAY_API_KEY) !== ''
        && trim((string) BINANCE_PAY_SECRET_KEY) !== ''
        && is_array($url)
        && strtolower((string) ($url['scheme'] ?? '')) === 'https'
        && trim((string) ($url['host'] ?? '')) !== '';
}

/** Send a secure checkout link for an order that is already persisted locally. */
function wallet_send_binance_checkout(int $chatId, string $tradeNo, string $checkoutUrl): void
{
    $keyboard = [];
    if ($checkoutUrl !== '') {
        $keyboard[] = [['text' => wallet_ui_text('binance_open_button'), 'url' => $checkoutUrl]];
    }
    $keyboard[] = [['text' => wallet_ui_text('binance_status_button'), 'callback_data' => 'w|binance_status|' . $tradeNo]];
    bot('sendMessage', [
        'chat_id' => $chatId,
        'text' => str_replace('{trade}', htmlspecialchars($tradeNo, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), wallet_ui_text('binance_ready')),
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => $keyboard]),
    ]);
}

/** Query Binance, reconcile the exact order, and create a pending admin-review deposit. */
function wallet_binance_check_payment(mysqli $db, array &$rshq, int $chatId, int $userId, string $tradeNo): void
{
    if (!wallet_binance_is_configured()) {
        bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('binance_unconfigured')]);
        return;
    }
    try {
        $order = binance_pay_get_local_order($db, $tradeNo);
        if (!$order || (int) $order['user_id'] !== $userId) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('binance_not_found')]);
            return;
        }
        $query = binance_pay_query_order(
            (string) BINANCE_PAY_API_KEY,
            (string) BINANCE_PAY_SECRET_KEY,
            $tradeNo
        );
        if (in_array($query['status'], ['CANCELED', 'ERROR', 'EXPIRED'], true)) {
            $closeResult = binance_pay_reconcile_order_event(
                $db,
                $tradeNo,
                sprintf('%d.%02d', intdiv((int) $query['amount_cents'], 100), (int) $query['amount_cents'] % 100),
                (string) $query['currency'],
                'PAY_CLOSED',
                ''
            );
            if ($closeResult !== 'closed') {
                bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('binance_conflict')]);
                return;
            }
            $activeFlow = $rshq['wallet_flow'][$userId] ?? null;
            if (is_array($activeFlow) && hash_equals((string) ($activeFlow['merchant_trade_no'] ?? ''), $tradeNo)) {
                unset($rshq['wallet_flow'][$userId]);
                SETJSON($rshq);
            }
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('binance_closed')]);
            return;
        }
        if ($query['status'] !== 'PAID') {
            $checkoutUrl = (string) ($order['checkout_url'] ?? '');
            $keyboard = [];
            if ($checkoutUrl !== '') {
                $keyboard[] = [['text' => wallet_ui_text('binance_open_button'), 'url' => $checkoutUrl]];
            }
            $keyboard[] = [['text' => wallet_ui_text('binance_status_button'), 'callback_data' => 'w|binance_status|' . $tradeNo]];
            bot('sendMessage', [
                'chat_id' => $chatId,
                'text' => str_replace('{status}', htmlspecialchars((string) $query['status'], ENT_QUOTES, 'UTF-8'), wallet_ui_text('binance_pending')),
                'reply_markup' => json_encode(['inline_keyboard' => $keyboard]),
            ]);
            return;
        }

        $amountText = sprintf('%d.%02d', intdiv((int) $query['amount_cents'], 100), (int) $query['amount_cents'] % 100);
        $reconciliation = binance_pay_reconcile_order_event(
            $db,
            $tradeNo,
            $amountText,
            (string) $query['currency'],
            'PAY_SUCCESS',
            (string) $query['transaction_id']
        );
        if (!in_array($reconciliation, ['matched', 'duplicate'], true)) {
            bot('sendMessage', [
                'chat_id' => $chatId,
                'text' => wallet_ui_text('binance_review'),
            ]);
            return;
        }
        $order = binance_pay_get_local_order($db, $tradeNo);
        if (!$order || $order['status'] !== 'payment_received'
            || (int) $order['amount_cents'] !== (int) $query['amount_cents']) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('binance_link_mismatch')]);
            return;
        }

        $reference = 'BINANCEPAY:' . (string) $query['transaction_id'];
        $proofMarker = 'binancepay:' . $tradeNo;
        $nonce = substr(hash('sha256', 'binancepay:' . $tradeNo), 0, 32);
        $depositId = wallet_create_deposit(
            $db,
            $userId,
            (int) $order['amount_cents'],
            'binance_pay',
            $reference,
            $proofMarker,
            'wallet-deposit:' . $userId . ':' . $nonce,
            (int) $query['amount_cents'],
            true,
            true
        );
        $linkStatus = binance_pay_link_wallet_deposit($db, $tradeNo, $userId, $depositId);
        $activeFlow = $rshq['wallet_flow'][$userId] ?? null;
        if (is_array($activeFlow) && hash_equals((string) ($activeFlow['merchant_trade_no'] ?? ''), $tradeNo)) {
            unset($rshq['wallet_flow'][$userId]);
            SETJSON($rshq);
        }
        if ($linkStatus === 'linked') {
            $deposit = wallet_get_deposit($db, $depositId);
            if ($deposit) wallet_notify_admins($db, $deposit);
            bot('sendMessage', [
                'chat_id' => $chatId,
                'text' => str_replace(['{id}', '{amount}'], [(string) $depositId, wallet_format_display_currency((int) $query['amount_cents'])], wallet_ui_text('binance_deposit_pending')),
            ]);
        } else {
            bot('sendMessage', [
                'chat_id' => $chatId,
                'text' => str_replace('{id}', (string) $depositId, wallet_ui_text('binance_deposit_duplicate')),
            ]);
        }
    } catch (Throwable $e) {
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => wallet_ui_text('binance_check_failed'),
        ]);
    }
}

function wallet_callback(mysqli $db, array &$rshq, int $chatId, int $userId, string $data): void
{
    if (!wallet_is_private_chat($chatId, $userId)) {
        // Do not post wallet or payment guidance into group chats.
        $callbackId = (string) ($GLOBALS['store_cq_id'] ?? '');
        if ($callbackId !== '') {
            bot('answerCallbackQuery', [
                'callback_query_id' => $callbackId,
                'text' => '🔒 استخدم محفظة الدولار في المحادثة الخاصة مع البوت.',
                'show_alert' => true
            ]);
        }
        return;
    }
    $parts = explode('|', $data);
    $action = $parts[1] ?? 'home';
    $callbackId = (string) ($GLOBALS['store_cq_id'] ?? '');
    $adminLanguage = wallet_ui_language_for_user($userId);
    // Keep approve/reject callbacks unanswered until their atomic outcome is known.
    // This lets stale/racing admin buttons show the actual final state in an alert.
    if ($callbackId !== '' && !in_array($action, ['approve', 'reject'], true)) {
        bot('answerCallbackQuery', ['callback_query_id' => $callbackId]);
    }

    if ($action === 'home') {
        wallet_show_home($db, $chatId, $userId);
        return;
    }
    if ($action === 'deposit') {
        wallet_show_methods($db, $chatId, $userId);
        return;
    }
    if ($action === 'stars') {
        $lang = defined('USER_LANG') ? USER_LANG : 'ar';
        $nonce = bin2hex(random_bytes(16));
        $rshq['wallet_flow'][$userId] = [
            'step' => 'stars_amount',
            'method' => 'telegram_stars',
            'nonce' => $nonce,
            'stars' => 0,
        ];
        SETJSON($rshq);
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => t('stars_title', [], $lang),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [[['text' => t('btn_cancel', [], $lang), 'callback_data' => 'w|cancel']]]]),
        ]);
        return;
    }
    if ($action === 'binance_status') {
        wallet_binance_check_payment($db, $rshq, $chatId, $userId, (string) ($parts[2] ?? ''));
        return;
    }
    if ($action === 'support_ccp') {
        wallet_show_ccp_support($chatId);
        return;
    }
    if ($action === 'quick' || $action === 'custom') {
        $flow = $rshq['wallet_flow'][$userId] ?? null;
        if (!is_array($flow) || ($flow['step'] ?? '') !== 'chargily_dzd_amount') {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('start_again')]);
            return;
        }
        if ($action === 'custom') {
            bot('sendMessage', [
                'chat_id' => $chatId,
                'text' => wallet_ui_text('custom_dzd_prompt'),
                'parse_mode' => 'HTML',
                'reply_markup' => json_encode(['inline_keyboard' => [[['text' => wallet_ui_text('cancel'), 'callback_data' => 'w|cancel']]]]),
            ]);
            return;
        }
        $quickAmount = (int) ($parts[2] ?? 0);
        if (!in_array($quickAmount, [250, 500, 1000, 1500, 2000], true)) return;
        wallet_message($db, $rshq, (object) ['text' => (string) $quickAmount], $chatId, $userId);
        return;
    }
    if ($action === 'method') {
        $key = (string) ($parts[2] ?? '');
        // Edahabia is handled through the same CIB / SATIM electronic payment option.
        if ($key === 'chargily_edahabia') $key = 'chargily_cib';
        if (in_array($key, ['ccp', 'baridimob'], true)) {
            wallet_show_ccp_support($chatId);
            return;
        }
        $method = null;
        foreach (wallet_payment_methods($db, true) as $candidate) {
            if ($candidate['method_key'] === $key) { $method = $candidate; break; }
        }
        if (!$method) {
                $lang = defined('USER_LANG') ? USER_LANG : 'ar';
                bot('sendMessage', ['chat_id' => $chatId, 'text' => t('error_payment_method', [], $lang)]);
                return;
            }
        if ($key === 'binance_pay' && !wallet_binance_is_configured()) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('binance_config_required')]);
            return;
        }
        $isChargily = in_array($key, ['chargily_edahabia', 'chargily_cib'], true);
        $isLocalDzd = in_array($key, ['baridimob', 'ccp'], true);
        $useChargily = $isChargily && chargily_is_configured();
        if ($isChargily && !$useChargily) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('card_unavailable')]);
            return;
        }
        if ($isLocalDzd && !$useChargily) {
            try {
                wallet_local_exchange_rate();
            } catch (Throwable $e) {
                bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('local_unavailable')]);
                return;
            }
        }
        $nonce = bin2hex(random_bytes(16));
        $rshq['wallet_flow'][$userId] = [
            'step' => 'requested_amount',
            'method' => $key,
            'nonce' => $nonce,
            'requested_cents' => 0,
            'actual_cents' => 0,
            'reference' => '',
            'proof_file_id' => '',
        ];
        SETJSON($rshq);
        $cardLabel = match ($key) {
            'bybit' => 'Bybit',
            'binance_pay' => 'Binance Pay',
            'usdt_trc20' => 'USDT TRC20',
            'chargily_cib', 'chargily_edahabia' => 'CIB / SATIM',
            default => wallet_public_payment_text((string) ($method['label'] ?? $key)),
        };
        // Provider implementation names are never exposed in customer-facing copy.
        $details = str_replace('{method}', htmlspecialchars($cardLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), wallet_ui_text('payment_details'));
        if ($useChargily) {
            $chargilyMethod = 'cib';
            $savedCustomer = wallet_chargily_customer_profile($db, (int) $userId);
            $rshq['wallet_flow'][$userId] = [
                'step' => $savedCustomer ? 'chargily_dzd_amount' : 'chargily_customer_phone',
                'method' => $key,
                'chargily_payment_method' => $chargilyMethod,
                'payment_flow_version' => 2,
                'nonce' => $nonce,
                'requested_cents' => 0,
                'actual_cents' => 0,
                'actual_dzd' => 0,
                'reference' => '',
                'proof_file_id' => '',
                'chargily_checkout_id' => '',
                'chargily_payment_url' => '',
            ];
            SETJSON($rshq);
            if ($savedCustomer) {
                $prompt = wallet_ui_text('payment_amount_dzd');
            } else {
                $prompt = "\n" . wallet_ui_text('profile_phone_step');
            }
        } else {
            $rshq['wallet_flow'][$userId] = [
                'step' => $isLocalDzd ? 'local_dzd_amount' : 'requested_amount',
                'method' => $key,
                'nonce' => $nonce,
                'requested_cents' => 0,
                'actual_cents' => 0,
                'actual_dzd' => 0,
                'reference' => '',
                'proof_file_id' => '',
            ];
            SETJSON($rshq);
            $prompt = $isLocalDzd
                ? str_replace('{rate}', (string) wallet_local_exchange_rate(), wallet_ui_text('payment_amount_local'))
                : wallet_ui_text('payment_amount_usd');
        }
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => $details . $prompt,
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode($useChargily && empty($savedCustomer) ? wallet_chargily_profile_keyboard('chargily_customer_phone') : ($useChargily ? wallet_amount_keyboard() : ['inline_keyboard' => [[['text' => wallet_ui_text('cancel'), 'callback_data' => 'w|cancel']]]])),
        ]);
        return;
    }
    if ($action === 'cancel') {
        $activeFlow = $rshq['wallet_flow'][$userId] ?? null;
        if (is_array($activeFlow) && ($activeFlow['step'] ?? '') === 'binance_pending') {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('binance_cancel_blocked')]);
            return;
        }
        unset($rshq['wallet_flow'][$userId]);
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('deposit_cancelled')]);
        return;
    }
    if ($action === 'ack') {
        $flow = $rshq['wallet_flow'][$userId] ?? null;
        if (!is_array($flow) || ($flow['step'] ?? '') !== 'acknowledge' || empty($flow['proof_file_id'])) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('deposit_session_expired')]);
            return;
        }
        unset($rshq['wallet_flow'][$userId]);
        SETJSON($rshq);
        try {
            $depositId = wallet_create_deposit(
                $db,
                $userId,
                (int) $flow['requested_cents'],
                (string) $flow['method'],
                (string) $flow['reference'],
                (string) $flow['proof_file_id'],
                'wallet-deposit:' . $userId . ':' . (string) $flow['nonce'],
                (int) $flow['actual_cents'],
                true,
                false,
                (int) ($flow['actual_dzd'] ?? 0)
            );
            $deposit = [
                'id' => $depositId,
                'user_id' => $userId,
                'amount_cents' => (int) $flow['requested_cents'],
                'actual_amount_cents' => (int) $flow['actual_cents'],
                'actual_amount_dzd' => (int) ($flow['actual_dzd'] ?? 0),
                'payment_method' => (string) $flow['method'],
                'payment_reference' => (string) $flow['reference'],
                'proof_file_id' => (string) $flow['proof_file_id'],
                'acknowledged' => 1,
            ];
            wallet_notify_admins($db, $deposit);
            bot('sendMessage', [
                'chat_id' => $chatId,
                'text' => str_replace('{id}', (string) $depositId, wallet_ui_text('deposit_registered')) . "\n"
                    . (in_array((string) $flow['method'], ['baridimob', 'ccp'], true)
                        ? wallet_ui_text('review_transferred') . ' ' . wallet_format_dzd((int) $flow['actual_dzd']) . "\n"
                            . wallet_ui_text('review_expected') . ' ' . wallet_format_display_currency((int) $flow['actual_cents']) . "\n"
                        : wallet_ui_text('deposit_requested') . ' ' . wallet_format_display_currency((int) $flow['requested_cents']) . "\n"
                            . wallet_ui_text('review_transferred') . ' ' . wallet_format_display_currency((int) $flow['actual_cents']) . "\n")
                    . wallet_ui_text('deposit_admin_review'),
            ]);
        } catch (Throwable $e) {
            $rshq['wallet_flow'][$userId] = $flow;
            SETJSON($rshq);
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('deposit_created_failed')]);
        }
        return;
    }
    if ($action === 'history') {
        $ledger = wallet_recent_ledger($db, $userId, 15);
        $deposits = wallet_user_deposits($db, $userId, 15);
        $historyLanguage = strtolower((string) ($GLOBALS['ACTIVE_USER_LANG'] ?? (defined('USER_LANG') ? USER_LANG : 'ar'))) === 'en' ? 'en' : 'ar';
        $lines = $historyLanguage === 'en'
            ? ['📒 <b>Wallet History</b>', 'Balance: <b>' . wallet_format_display_currency(wallet_balance($db, $userId)) . '</b>', '']
            : ['📒 <b>سجل محفظتك</b>', 'الرصيد: <b>' . wallet_format_display_currency(wallet_balance($db, $userId)) . '</b>', ''];
        foreach ($deposits as $d) {
            $depositValue = in_array((string) $d['payment_method'], ['baridimob', 'ccp'], true)
                ? wallet_format_dzd((int) $d['actual_amount_dzd']) . ' · ' . wallet_format_display_currency((int) ($d['credited_amount_cents'] ?: $d['actual_amount_cents']))
                : wallet_format_display_currency((int) ($d['actual_amount_cents'] ?: $d['amount_cents']));
            $statusLabel = wallet_deposit_status_label((string) $d['status'], $historyLanguage);
            $lines[] = '#' . (int) $d['id'] . ' · ' . $depositValue . ' · ' . $statusLabel;
        }
        foreach ($ledger as $entry) {
            $lines[] = htmlspecialchars((string) $entry['note'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . ' · ' . wallet_format_display_currency((int) $entry['amount_cents'])
                . ' · ' . wallet_format_display_currency((int) $entry['balance_after_cents']);
        }
        if (count($lines) === 3) $lines[] = $historyLanguage === 'en' ? 'No wallet activity yet.' : 'لا توجد حركات بعد.';
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => implode("\n", $lines),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [[['text' => $historyLanguage === 'en' ? '🔙 Wallet' : '🔙 المحفظة', 'callback_data' => 'w|home']]]]),
        ]);
        return;
    }
    if ($action === 'admin') {
        if (!wallet_is_admin($db, $userId)) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('admin_access_only', $adminLanguage)]);
            return;
        }
        wallet_show_admin($db, $chatId);
        return;
    }
    if ($action === 'toggle') {
        if (!wallet_is_admin($db, $userId)) {
            if ($callbackId !== '') {
                bot('answerCallbackQuery', [
                    'callback_query_id' => $callbackId,
                    'text' => wallet_ui_text('admin_action_only', $adminLanguage),
                    'show_alert' => true,
                ]);
            }
            return;
        }
        $key = (string) ($parts[2] ?? '');
        $stmt = $db->prepare("SELECT enabled,account_info FROM wallet_payment_methods WHERE method_key=? LIMIT 1");
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $method = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$method) return;
        $enabled = (int) $method['enabled'] === 1 ? 0 : 1;
        if ($enabled === 1 && trim((string) $method['account_info']) === '') {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('admin_method_account_missing', $adminLanguage)]);
            return;
        }
        if ($enabled === 1 && $key === 'binance_pay' && !wallet_binance_is_configured()) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('admin_binance_config_missing', $adminLanguage)]);
            return;
        }
        $update = $db->prepare("UPDATE wallet_payment_methods SET enabled=? WHERE method_key=?");
        $update->bind_param('is', $enabled, $key);
        if (!$update->execute()) {
            $update->close();
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('admin_method_update_failed', $adminLanguage)]);
            return;
        }
        $update->close();
        // This single-row settings update runs in autocommit mode. Do not
        // leave a transaction open while rendering the admin deposit queue.
        wallet_show_admin($db, $chatId);
        return;
    }
    if ($action === 'approve' || $action === 'reject') {
        if (!wallet_is_admin($db, $userId)) {
            if ($callbackId !== '') {
                bot('answerCallbackQuery', [
                    'callback_query_id' => $callbackId,
                    'text' => wallet_ui_text('admin_action_only', $adminLanguage),
                    'show_alert' => true,
                ]);
            }
            return;
        }
        $depositId = (int) ($parts[2] ?? 0);
        $depositBeforeAction = wallet_get_deposit($db, $depositId);
        if (!$depositBeforeAction) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => wallet_ui_text('admin_deposit_not_found', $adminLanguage), 'show_alert' => true]);
            return;
        }
        if ((string) $depositBeforeAction['status'] !== 'pending') {
            $statusLabels = [
                'approved' => wallet_ui_text('admin_already_approved', $adminLanguage),
                'rejected' => wallet_ui_text('admin_already_rejected', $adminLanguage),
            ];
            $currentStatusMessage = $statusLabels[(string) $depositBeforeAction['status']] ?? wallet_ui_text('admin_not_pending', $adminLanguage);
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => $currentStatusMessage, 'show_alert' => true]);
            $staleMessageId = (int) ($GLOBALS['wallet_callback_message_id'] ?? 0);
            $staleChatId = (int) ($GLOBALS['wallet_callback_chat_id'] ?? 0);
            if ($staleMessageId > 0 && $staleChatId > 0) {
                bot('editMessageReplyMarkup', ['chat_id' => $staleChatId, 'message_id' => $staleMessageId, 'reply_markup' => json_encode(['inline_keyboard' => []])]);
            }
            return;
        }
        try {
            if ($action === 'approve') {
                $result = wallet_approve_deposit($db, $depositId, $userId);
                $deposit = wallet_get_deposit($db, $depositId);
                if ($deposit && empty($result['duplicate'])) {
                    $customerLanguage = wallet_ui_language_for_user((int) $deposit['user_id']);
                    $customerNoticeText = str_replace(
                        ['{id}', '{amount}', '{balance}'],
                        [
                            (string) $depositId,
                            wallet_format_display_currency((int) ($deposit['credited_amount_cents'] ?: ($deposit['actual_amount_cents'] ?: $deposit['amount_cents']))),
                            wallet_format_display_currency((int) $result['balance_cents']),
                        ],
                        wallet_ui_text('deposit_customer_approved', $customerLanguage)
                    );
                    $customerNotice = bot('sendMessage', [
                        'chat_id' => (int) $deposit['user_id'],
                        'text' => $customerNoticeText,
                    ]);
                    $customerNotified = is_object($customerNotice) && !empty($customerNotice->ok);
                    bot('sendMessage', [
                        'chat_id' => $chatId,
                        'text' => str_replace('{id}', (string) $depositId, wallet_ui_text(
                            $customerNotified ? 'admin_approved_notified' : 'admin_approved_notify_failed', $adminLanguage
                        )),
                    ]);
                } else {
                    bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('admin_approved_duplicate', $adminLanguage)]);
                }
            } else {
                wallet_reject_deposit($db, $depositId, $userId);
                $deposit = wallet_get_deposit($db, $depositId);
                $customerNotified = false;
                if ($deposit) {
                    $customerLanguage = wallet_ui_language_for_user((int) $deposit['user_id']);
                    $customerNotice = bot('sendMessage', [
                        'chat_id' => (int) $deposit['user_id'],
                        'text' => str_replace('{id}', (string) $depositId, wallet_ui_text('deposit_customer_rejected', $customerLanguage)),
                    ]);
                    $customerNotified = is_object($customerNotice) && !empty($customerNotice->ok);
                }
                bot('sendMessage', [
                    'chat_id' => $chatId,
                    'text' => str_replace('{id}', (string) $depositId, wallet_ui_text(
                        $customerNotified ? 'admin_rejected_notified' : 'admin_rejected_notify_failed', $adminLanguage
                    )),
                ]);
            }
            if ($callbackId !== '') {
                bot('answerCallbackQuery', [
                    'callback_query_id' => $callbackId,
                    'text' => wallet_ui_text($action === 'approve' ? 'admin_callback_approved' : 'admin_callback_rejected', $adminLanguage),
                ]);
            }
            $actionMessageId = (int) ($GLOBALS['wallet_callback_message_id'] ?? 0);
            $actionChatId = (int) ($GLOBALS['wallet_callback_chat_id'] ?? 0);
            if ($actionMessageId > 0 && $actionChatId > 0) {
                bot('editMessageReplyMarkup', ['chat_id' => $actionChatId, 'message_id' => $actionMessageId, 'reply_markup' => json_encode(['inline_keyboard' => []])]);
            }
        } catch (Throwable $e) {
            // Another administrator may have completed the opposite action after
            // our initial read. Report the committed state, not a misleading error.
            $latestDeposit = null;
            try {
                $latestDeposit = wallet_get_deposit($db, $depositId);
            } catch (Throwable $readError) {
                error_log('[wallet] Could not reload deposit after admin action conflict: ' . get_class($readError));
            }
            $latestStatus = (string) ($latestDeposit['status'] ?? '');
            $finalMessages = [
                'approved' => wallet_ui_text('admin_final_approved', $adminLanguage),
                'rejected' => wallet_ui_text('admin_final_rejected', $adminLanguage),
            ];
            $callbackMessage = $finalMessages[$latestStatus] ?? wallet_ui_text('admin_action_failed', $adminLanguage);
            if ($callbackId !== '') {
                bot('answerCallbackQuery', [
                    'callback_query_id' => $callbackId,
                    'text' => $callbackMessage,
                    'show_alert' => true,
                ]);
            }
            if ($latestStatus !== 'pending') {
                $actionMessageId = (int) ($GLOBALS['wallet_callback_message_id'] ?? 0);
                $actionChatId = (int) ($GLOBALS['wallet_callback_chat_id'] ?? 0);
                if ($actionMessageId > 0 && $actionChatId > 0) {
                    bot('editMessageReplyMarkup', ['chat_id' => $actionChatId, 'message_id' => $actionMessageId, 'reply_markup' => json_encode(['inline_keyboard' => []])]);
                }
            }
        }
        return;
    }
}

function wallet_is_private_chat(int $chatId, int $userId): bool
{
    return $chatId === $userId;
}

function wallet_message(mysqli $db, array &$rshq, $message, int $chatId, int $userId): bool
{
    // This dispatcher is called for every Telegram message. Ignore group and
    // supergroup traffic so wallet handling cannot swallow unrelated bot flows.
    if (!wallet_is_private_chat($chatId, $userId)) {
        return false;
    }
    $text = trim((string) ($message->text ?? ''));
    if ($text === '/walletadmin' && wallet_is_admin($db, $userId)) {
        wallet_show_admin($db, $chatId);
        return true;
    }
    $flow = $rshq['wallet_flow'][$userId] ?? null;
    if (!is_array($flow)) return false;
    if ($text === '/cancel') {
        if (($flow['step'] ?? '') === 'binance_pending') {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => 'طلب Binance Pay تم إنشاؤه أو قد يكون قيد الإنشاء. استخدم زر التحقق أولاً ولا تبدأ طلبًا جديدًا.']);
            return true;
        }
        unset($rshq['wallet_flow'][$userId]);
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chatId, 'text' => 'تم إلغاء طلب الشحن.']);
        return true;
    }
    $step = (string) ($flow['step'] ?? '');
    if (in_array((string) ($flow['method'] ?? ''), ['ccp', 'baridimob'], true)) {
        unset($rshq['wallet_flow'][$userId]);
        SETJSON($rshq);
        wallet_show_ccp_support($chatId);
        return true;
    }
    if (str_starts_with($step, 'chargily_') && (int) ($flow['payment_flow_version'] ?? 0) !== 2) {
        unset($rshq['wallet_flow'][$userId]);
        SETJSON($rshq);
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => "🔄 تم تحديث طرق الدفع. أعد اختيار وسيلة الدفع من المحفظة.\n\n💳 CIB / SATIM (تشمل البطاقة الذهبية): دفع إلكتروني.\n🏦 بريدي موب / CCP: عبر الإدارة فقط.",
            'parse_mode' => 'HTML',
        ]);
        return true;
    }
    if ($step === 'binance_pending') {
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => 'لديك طلب Binance Pay قائم. استخدم أزرار فتح الدفع أو التحقق في الرسالة السابقة.',
        ]);
        return true;
    }
    if (in_array($text, ['إلغاء التسجيل', 'رجوع'], true)) {
        if ($text === 'إلغاء التسجيل') {
            unset($rshq['wallet_flow'][$userId]);
            SETJSON($rshq);
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_cancelled'), 'reply_markup' => json_encode(wallet_chargily_remove_keyboard())]);
            return true;
        }
        if ($step === 'chargily_customer_email') {
            $flow['step'] = 'chargily_customer_phone';
            unset($flow['customer_email']);
            $rshq['wallet_flow'][$userId] = $flow;
            SETJSON($rshq);
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_phone_step'), 'parse_mode' => 'HTML', 'reply_markup' => json_encode(wallet_chargily_profile_keyboard('chargily_customer_phone'))]);
            return true;
        }
        if ($step === 'chargily_customer_name') {
            $flow['step'] = 'chargily_customer_email';
            unset($flow['customer_name']);
            $rshq['wallet_flow'][$userId] = $flow;
            SETJSON($rshq);
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_email_step'), 'parse_mode' => 'HTML', 'reply_markup' => json_encode(wallet_chargily_profile_keyboard('chargily_customer_email'))]);
            return true;
        }
        unset($rshq['wallet_flow'][$userId]);
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_back'), 'reply_markup' => json_encode(wallet_chargily_remove_keyboard())]);
        wallet_show_methods($db, $chatId, $userId);
        return true;
    }
    if ($step === 'chargily_customer_phone') {
        $contact = $message->contact ?? null;
        if (!$contact || !isset($contact->phone_number)) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_phone_share'), 'reply_markup' => json_encode(wallet_chargily_profile_keyboard('chargily_customer_phone'))]);
            return true;
        }
        if (isset($contact->user_id) && (int) $contact->user_id !== $userId) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_phone_wrong_user'), 'reply_markup' => json_encode(wallet_chargily_profile_keyboard('chargily_customer_phone'))]);
            return true;
        }
        $phoneInput = preg_replace('/[\\s().-]+/u', '', (string) $contact->phone_number) ?? '';
        if (preg_match('/^0[5-7][0-9]{8}$/', $phoneInput)) {
            $phone = '+213' . substr($phoneInput, 1);
        } elseif (preg_match('/^213[5-7][0-9]{8}$/', $phoneInput)) {
            $phone = '+' . $phoneInput;
        } elseif (preg_match('/^\\+?[1-9][0-9]{7,14}$/', $phoneInput)) {
            $phone = str_starts_with($phoneInput, '+') ? $phoneInput : '+' . $phoneInput;
        } else {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_phone_invalid'), 'reply_markup' => json_encode(wallet_chargily_profile_keyboard('chargily_customer_phone'))]);
            return true;
        }
        $flow['customer_phone'] = $phone;
        $flow['step'] = 'chargily_customer_email';
        $rshq['wallet_flow'][$userId] = $flow;
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_email_step'), 'parse_mode' => 'HTML', 'reply_markup' => json_encode(wallet_chargily_profile_keyboard('chargily_customer_email'))]);
        return true;
    }
    if ($step === 'chargily_customer_email') {
        $email = trim($text);
        if (strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_email_invalid'), 'reply_markup' => json_encode(wallet_chargily_profile_keyboard('chargily_customer_email'))]);
            return true;
        }
        $flow['customer_email'] = $email;
        $flow['step'] = 'chargily_customer_name';
        $rshq['wallet_flow'][$userId] = $flow;
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_name_step'), 'parse_mode' => 'HTML', 'reply_markup' => json_encode(wallet_chargily_profile_keyboard('chargily_customer_name'))]);
        return true;
    }
    if ($step === 'chargily_customer_name') {
        $name = trim(preg_replace('/[\\x00-\\x1F\\x7F]+/u', ' ', $text) ?? '');
        if (mb_strlen($name, 'UTF-8') < 2 || mb_strlen($name, 'UTF-8') > 120) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_name_invalid'), 'reply_markup' => json_encode(wallet_chargily_profile_keyboard('chargily_customer_name'))]);
            return true;
        }
        try {
            wallet_chargily_customer_profile_save($db, (int) $userId, $name, (string) ($flow['customer_email'] ?? ''), (string) ($flow['customer_phone'] ?? ''));
        } catch (Throwable $e) {
            error_log('[wallet] Chargily customer profile save failed: ' . get_class($e));
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_save_failed'), 'reply_markup' => json_encode(wallet_chargily_profile_keyboard('chargily_customer_name'))]);
            return true;
        }
        unset($flow['customer_name'], $flow['customer_email'], $flow['customer_phone']);
        $flow['step'] = 'chargily_dzd_amount';
        $rshq['wallet_flow'][$userId] = $flow;
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('profile_saved'), 'parse_mode' => 'HTML', 'reply_markup' => json_encode(wallet_amount_keyboard())]);
        return true;
    }
    if ($step === 'stars_amount') {
        $lang = defined('USER_LANG') ? USER_LANG : 'ar';
        $digits = preg_replace('/[ ,٬]/u', '', $text);
        if (!is_string($digits) || !preg_match('/^[0-9]{1,9}$/', $digits)) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => t('stars_invalid', [], $lang)]);
            return true;
        }
        $stars = (int) $digits;
        if ($stars < WALLET_STARS_PER_USD || $stars > WALLET_STARS_MAX) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => t('stars_invalid', [], $lang)]);
            return true;
        }
        $usdCents = wallet_stars_to_usd_cents($stars); // 150 stars = 100 cents = $1
        $flow = $rshq['wallet_flow'][$userId] ?? [];
        $nonce = strtolower((string) ($flow['nonce'] ?? ''));
        if (!preg_match('/^[a-f0-9]{32}$/D', $nonce)) {
            $nonce = bin2hex(random_bytes(16));
        }
        $flow['nonce'] = $nonce;
        $flow['stars'] = $stars;
        $flow['actual_cents'] = $usdCents;
        $flow['requested_cents'] = $usdCents;
        $flow['step'] = 'stars_invoice';
        $rshq['wallet_flow'][$userId] = $flow;
        SETJSON($rshq);
        $usdDisplay = sprintf('%.2f', $usdCents / 100);
        $invoicePayload = 'stars_payment|' . $stars . '|' . (int) $userId . '|' . $nonce;
        // Telegram verifies the XTR invoice before the wallet is credited.
        try {
            $invoiceTitle = t('stars_invoice_title', [], $lang);
            $invoiceDescription = t('stars_invoice_desc', ['stars' => $stars, 'usd' => $usdDisplay], $lang);
            $invoiceLabel = t('stars_invoice_label', ['stars' => $stars], $lang);
            $result = bot('sendInvoice', [
                'chat_id' => $chatId,
                'title' => $invoiceTitle,
                'description' => $invoiceDescription,
                'payload' => $invoicePayload,
                'provider_token' => '',
                'currency' => 'XTR',
                'prices' => json_encode(
                    [['label' => $invoiceLabel, 'amount' => $stars]],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                ),
                // Telegram requires the Pay button first; the cancel action can
                // safely sit directly beneath it on the same invoice message.
                'reply_markup' => json_encode(['inline_keyboard' => [
                    [[
                        'text' => t('stars_pay_button', ['stars' => $stars], $lang),
                        'pay' => true,
                    ]],
                    [[
                        'text' => t('btn_cancel', [], $lang),
                        'callback_data' => 'w|cancel',
                    ]],
                ]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            $invoiceAccepted = (is_object($result) && ($result->ok ?? false) === true) || $result === true;
            if (!$invoiceAccepted) {
                bot('sendMessage', ['chat_id' => $chatId, 'text' => t('stars_error', [], $lang)]);
            }
        } catch (Throwable $e) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => t('stars_error', [], $lang)]);
        }
        return true;
    }
    if ($step === 'chargily_dzd_amount') {
        $digits = preg_replace('/[ ,٬]/u', '', $text);
        if (!is_string($digits) || !preg_match('/^[0-9]{1,9}$/', $digits)) {
            $lang = defined('USER_LANG') ? USER_LANG : 'ar';
            bot('sendMessage', ['chat_id' => $chatId, 'text' => t('amount_invalid_dzd', [], $lang)]);
            return true;
        }
        $dzd = (int) $digits;

        // Validate and convert before creating a remote checkout. Otherwise an
        // invalid DZD amount can leave an orphaned Chargily invoice and throw
        // after the provider has already accepted the request.
        try {
            $usdCents = wallet_dzd_to_usd_cents($dzd);
        } catch (InvalidArgumentException $e) {
            bot('sendMessage', [
                'chat_id' => $chatId,
                'text' => str_replace('{rate}', wallet_local_rate_display(), wallet_ui_text('amount_invalid_dzd')),
            ]);
            return true;
        } catch (Throwable $e) {
            error_log('[wallet] Chargily DZD conversion unavailable: ' . get_class($e));
            bot('sendMessage', [
                'chat_id' => $chatId,
                'text' => wallet_ui_text('cib_exchange_unavailable'),
            ]);
            return true;
        }
        if ($usdCents > 100000000) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('amount_over_limit')]);
            return true;
        }

        $orderId = 'KILWA-' . (int) $userId . '-' . substr(hash('sha256', microtime(true)), 0, 12);
        $pm = (string) ($flow['chargily_payment_method'] ?? 'edahabia');
        $pmLabel = 'CIB / SATIM';
        $customer = wallet_chargily_ensure_customer($db, (int) $userId);
        if (!$customer['ok']) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('cib_customer_unavailable')]);
            return true;
        }
        try {
            wallet_chargily_checkout_intent_create($db, (int) $userId, $orderId, $dzd, $usdCents, $pm);
        } catch (Throwable $e) {
            error_log('[wallet] Chargily checkout intent creation failed: ' . get_class($e));
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('cib_intent_failed')]);
            return true;
        }

        $result = chargily_create_checkout($dzd, $orderId, 'شحن محفظة الدولار (' . $pmLabel . ')', $pm, (string) $customer['customer_id']);
        if (!$result['ok']) {
            try { wallet_chargily_checkout_mark_failed($db, $orderId); }
            catch (Throwable $e) { error_log('[wallet] Chargily failed-intent update failed: ' . get_class($e)); }
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('cib_invoice_failed')]);
            return true;
        }
        try {
            wallet_chargily_checkout_attach($db, $orderId, (string) $result['checkout_id']);
        } catch (Throwable $e) {
            error_log('[wallet] Chargily checkout link persistence failed: ' . get_class($e));
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('cib_invoice_link_error')]);
            return true;
        }
        $flow['actual_dzd'] = $dzd;
        $flow['requested_cents'] = $usdCents;
        $flow['actual_cents'] = $usdCents;
        $flow['chargily_checkout_id'] = (string) $result['checkout_id'];
        $flow['chargily_payment_url'] = (string) $result['payment_url'];
        $flow['step'] = 'chargily_pending_payment';
        $rshq['wallet_flow'][$userId] = $flow;
        SETJSON($rshq);
        $kb = [
            [['text' => wallet_ui_text('cib_pay_button'), 'url' => (string) $result['payment_url']]],
            [['text' => wallet_ui_text('cib_cancel'), 'callback_data' => 'w|cancel']],
        ];
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => str_replace(['{dzd}', '{usd}', '{method}', '{order}'], [wallet_format_dzd($dzd), wallet_format_display_currency($flow['requested_cents']), htmlspecialchars($pmLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), htmlspecialchars($orderId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')], wallet_ui_text('cib_invoice_created')),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => $kb]),
        ]);
        return true;
    }
    if ($step === 'local_dzd_amount') {
        $digits = preg_replace('/[ ,٬]/u', '', $text);
        if (!is_string($digits) || !preg_match('/^[0-9]{1,9}$/', $digits)) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('amount_invalid_local')]);
            return true;
        }
        $dzd = (int) $digits;
        try { $usdCents = wallet_dzd_to_usd_cents($dzd); }
        catch (Throwable $e) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => str_replace('{rate}', (string) wallet_local_exchange_rate(), wallet_ui_text('amount_local_min'))]);
            return true;
        }
        if ($usdCents > 100000000) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('amount_over_limit')]);
            return true;
        }
        $flow['actual_dzd'] = $dzd;
        $flow['requested_cents'] = $usdCents;
        $flow['actual_cents'] = $usdCents;
        $flow['step'] = (string) ($flow['method'] ?? '') === 'baridimob' ? 'reference' : 'proof';
        $rshq['wallet_flow'][$userId] = $flow;
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chatId, 'text' => (string) $flow['method'] === 'baridimob'
            ? wallet_ui_text('baridi_reference_prompt')
            : wallet_ui_text('ccp_proof_prompt')]);
        return true;
    }
    if ($step === 'requested_amount' || $step === 'actual_amount') {
        try {
            $amount = wallet_parse_cents($text);
            if ($amount < 100) throw new InvalidArgumentException('الحد الأدنى دولار واحد.');
            if ($amount > 100000000) throw new InvalidArgumentException('المبلغ أكبر من الحد.');
        } catch (Throwable $e) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('amount_invalid_usd')]);
            return true;
        }
        if ($step === 'requested_amount') {
            $flow['requested_cents'] = $amount;
            if (($flow['method'] ?? '') === 'binance_pay') {
                if (!wallet_binance_is_configured()) {
                    bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('binance_create_failed')]);
                    return true;
                }
                $binanceEnabled = false;
                foreach (wallet_payment_methods($db, true) as $activeMethod) {
                    if ($activeMethod['method_key'] === 'binance_pay') {
                        $binanceEnabled = true;
                        break;
                    }
                }
                if (!$binanceEnabled) {
                    bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('binance_disabled')]);
                    return true;
                }
                $tradeNo = (string) ($flow['merchant_trade_no'] ?? '');
                if ($tradeNo === '') {
                    $tradeNo = binance_pay_generate_trade_no();
                    $flow['merchant_trade_no'] = $tradeNo;
                }
                $flow['step'] = 'binance_pending';
                $rshq['wallet_flow'][$userId] = $flow;
                SETJSON($rshq);
                try {
                    $localOrder = binance_pay_create_order_intent($db, $userId, $amount, $tradeNo);
                    $checkoutUrl = (string) ($localOrder['checkout_url'] ?? '');
                    if ($checkoutUrl === '') {
                        $checkout = binance_pay_create_usdt_order(
                            (string) BINANCE_PAY_API_KEY,
                            (string) BINANCE_PAY_SECRET_KEY,
                            $tradeNo,
                            $amount,
                            (string) BINANCE_PAY_WEBHOOK_URL
                        );
                        binance_pay_attach_checkout($db, $checkout);
                        $checkoutUrl = (string) $checkout['checkout_url'];
                    }
                    wallet_send_binance_checkout($chatId, $tradeNo, $checkoutUrl);
                } catch (Throwable $e) {
                    wallet_send_binance_checkout($chatId, $tradeNo, '');
                    bot('sendMessage', [
                        'chat_id' => $chatId,
                        'text' => wallet_ui_text('binance_keep_order'),
                    ]);
                }
                return true;
            }
            $flow['step'] = 'actual_amount';
            $rshq['wallet_flow'][$userId] = $flow;
            SETJSON($rshq);
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('actual_amount_prompt')]);
        } else {
            if ($amount > (int) ($flow['requested_cents'] ?? 0)) {
                bot('sendMessage', [
                    'chat_id' => $chatId,
                    'text' => wallet_ui_text('actual_amount_exceeds'),
                ]);
                return true;
            }
            $flow['actual_cents'] = $amount;
            $flow['step'] = 'reference';
            $rshq['wallet_flow'][$userId] = $flow;
            SETJSON($rshq);
            $referencePrompt = (string) ($flow['method'] ?? '') === 'usdt_trc20'
                ? wallet_ui_text('txid_prompt')
                : wallet_ui_text('reference_prompt');
            bot('sendMessage', ['chat_id' => $chatId, 'text' => $referencePrompt]);
        }
        return true;
    }
    if ($step === 'chargily_pending_payment') {
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => wallet_ui_text('cib_pending'),
        ]);
        return true;
    }
    if ($step === 'chargily_await_proof') {
        $photos = $message->photo ?? null;
        if (!is_array($photos) || count($photos) === 0) {
            $lang = defined('USER_LANG') ? USER_LANG : 'ar';
            bot('sendMessage', ['chat_id' => $chatId, 'text' => t('review_data', [], $lang)]);
            return true;
        }
        $lastPhoto = $photos[count($photos) - 1] ?? null;
        $fileId = is_object($lastPhoto) ? (string) ($lastPhoto->file_id ?? '') : (string) ($lastPhoto['file_id'] ?? '');
        if ($fileId === '') {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('proof_image_error')]);
            return true;
        }
        $flow['proof_file_id'] = $fileId;
        $flow['step'] = 'acknowledge';
        $rshq['wallet_flow'][$userId] = $flow;
        SETJSON($rshq);
        $method = (string) ($flow['method'] ?? '');
        $pmLabel = 'CIB / SATIM';
        $invId = (string) ($flow['chargily_checkout_id'] ?? '');
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => str_replace(['{method}', '{dzd}', '{usd}', '{invoice}'], [htmlspecialchars($pmLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), wallet_format_dzd((int) $flow['actual_dzd']), wallet_format_display_currency((int) $flow['actual_cents']), htmlspecialchars($invId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')], wallet_ui_text('cib_proof_review')),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => wallet_ui_text('acknowledge'), 'callback_data' => 'w|ack']],
                [['text' => wallet_ui_text('cancel'), 'callback_data' => 'w|cancel']],
            ]]),
        ]);
        return true;
    }
    if ($step === 'reference') {
        if ((string) ($flow['method'] ?? '') === 'baridimob') {
            if (!preg_match('/^[0-9]{6,32}$/', $text)) {
                bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('baridi_reference_invalid')]);
                return true;
            }
        } elseif ((string) ($flow['method'] ?? '') === 'ccp') {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('ccp_no_reference')]);
            return true;
        } elseif ($text === '' || mb_strlen($text) > 160) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('reference_invalid')]);
            return true;
        }
        if ((string) ($flow['method'] ?? '') === 'usdt_trc20') {
            try {
                $text = tron_usdt_normalize_transaction_id($text);
            } catch (InvalidArgumentException $e) {
                bot('sendMessage', [
                    'chat_id' => $chatId,
                    'text' => wallet_ui_text('txid_invalid'),
                ]);
                return true;
            }
        }
        $flow['reference'] = $text;
        $flow['step'] = 'proof';
        $rshq['wallet_flow'][$userId] = $flow;
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('proof_prompt')]);
        return true;
    }
    if ($step === 'proof') {
        $photos = $message->photo ?? [];
        if (!is_array($photos) || !$photos) {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('proof_as_photo')]);
            return true;
        }
        $lastPhoto = $photos[count($photos) - 1] ?? null;
        $fileId = is_object($lastPhoto) ? (string) ($lastPhoto->file_id ?? '') : (string) ($lastPhoto['file_id'] ?? '');
        if ($fileId === '') {
            bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('proof_image_error')]);
            return true;
        }
        $flow['proof_file_id'] = $fileId;
        $flow['step'] = 'acknowledge';
        $rshq['wallet_flow'][$userId] = $flow;
        SETJSON($rshq);
        bot('sendMessage', [
            'chat_id' => $chatId,
            'text' => wallet_ui_text('review_title') . "\n" . wallet_ui_text('review_transferred') . ' ' . (in_array((string) $flow['method'], ['baridimob', 'ccp'], true)
                ? wallet_format_dzd((int) $flow['actual_dzd']) . "\n" . wallet_ui_text('review_expected') . ' ' . wallet_format_display_currency((int) $flow['actual_cents'])
                : wallet_format_display_currency((int) $flow['actual_cents']))
                . "\n" . wallet_ui_text('review_reference') . ' ' . ($flow['reference'] !== '' ? htmlspecialchars((string) $flow['reference'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : wallet_ui_text('review_ccp_not_required'))
                . "\n\n" . wallet_ui_text('deposit_admin_review'),
            'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => wallet_ui_text('acknowledge'), 'callback_data' => 'w|ack']],
                [['text' => wallet_ui_text('cancel'), 'callback_data' => 'w|cancel']],
            ]]),
        ]);
        return true;
    }
    if ($step === 'acknowledge') {
        bot('sendMessage', ['chat_id' => $chatId, 'text' => wallet_ui_text('generic_review')]);
        return true;
    }
    return false;
}
