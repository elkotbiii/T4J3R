<?php
/**
 * Central configuration for Railway (or any host).
 * Values come from environment variables when present, otherwise the
 * local/legacy defaults below are used so existing hosting keeps working.
 */

if (!function_exists('cfg_env')) {
    function cfg_env(array $names, string $default = ''): string
    {
        foreach ($names as $name) {
            $value = getenv($name);
            if ($value !== false && $value !== '') {
                return (string) $value;
            }
            if (isset($_ENV[$name]) && $_ENV[$name] !== '') {
                return (string) $_ENV[$name];
            }
            if (isset($_SERVER[$name]) && $_SERVER[$name] !== '') {
                return (string) $_SERVER[$name];
            }
        }
        return $default;
    }
}

// CR7 STORE email verification. Configure all credentials in Railway Variables only.
if (!defined('CR7_SMTP_HOST')) define('CR7_SMTP_HOST', cfg_env(['CR7_SMTP_HOST'], ''));
if (!defined('CR7_SMTP_PORT')) define('CR7_SMTP_PORT', (int) cfg_env(['CR7_SMTP_PORT'], '587'));
if (!defined('CR7_SMTP_SECURE')) define('CR7_SMTP_SECURE', cfg_env(['CR7_SMTP_SECURE'], 'tls'));
if (!defined('CR7_SMTP_USER')) define('CR7_SMTP_USER', cfg_env(['CR7_SMTP_USER'], ''));
if (!defined('CR7_SMTP_PASS')) define('CR7_SMTP_PASS', cfg_env(['CR7_SMTP_PASS'], ''));
if (!defined('CR7_SMTP_FROM_EMAIL')) define('CR7_SMTP_FROM_EMAIL', cfg_env(['CR7_SMTP_FROM_EMAIL'], CR7_SMTP_USER));
if (!defined('CR7_SMTP_FROM_NAME')) define('CR7_SMTP_FROM_NAME', cfg_env(['CR7_SMTP_FROM_NAME'], 'CR7 Store'));

// Telegram
if (!defined('BOT_TOKEN')) {
    define('BOT_TOKEN', cfg_env(['BOT_TOKEN', 'TELEGRAM_BOT_TOKEN'], 'توكنك'));
}

// MySQL (Railway injects MYSQLHOST/MYSQLUSER/... with its MySQL service)
if (!defined('DB_HOST')) {
    define('DB_HOST', cfg_env(['MYSQLHOST', 'DB_HOST'], 'localhost'));
}
if (!defined('DB_USER')) {
    define('DB_USER', cfg_env(['MYSQLUSER', 'DB_USER'], 'kk'));
}
if (!defined('DB_PASS')) {
    define('DB_PASS', cfg_env(['MYSQLPASSWORD', 'DB_PASS'], ''));
}
if (!defined('DB_NAME')) {
    define('DB_NAME', cfg_env(['MYSQLDATABASE', 'MYSQL_DATABASE', 'DB_NAME'], 'kk'));
}
if (!defined('DB_PORT')) {
    define('DB_PORT', (int) cfg_env(['MYSQLPORT', 'DB_PORT'], '3306'));
}

// Owner (main admin) Telegram numeric id
if (!defined('OWNER_ID')) {
    define('OWNER_ID', cfg_env(['OWNER_ID', 'ADMIN_ID', 'TELEGRAM_OWNER_ID'], ''));
}

// Required production webhook secret: 32-256 chars from [A-Za-z0-9_-], also registered as Telegram secret_token.
if (!defined('WEBHOOK_SECRET')) {
    define('WEBHOOK_SECRET', cfg_env(['WEBHOOK_SECRET'], ''));
}

// S7SH Client API v1 (store). Keep the HMAC secret in the environment, never
// in the repository: Railway -> Variables -> S7SH_API_KEY / S7SH_HMAC_SECRET.
if (!defined('S7SH_API_KEY')) {
    define('S7SH_API_KEY', cfg_env(['S7SH_API_KEY'], ''));
}
if (!defined('S7SH_HMAC_SECRET')) {
    define('S7SH_HMAC_SECRET', cfg_env(['S7SH_HMAC_SECRET'], ''));
}
if (!defined('S7SH_BASE_URL')) {
    define('S7SH_BASE_URL', cfg_env(['S7SH_BASE_URL'], 'https://api.s7shapp.com/api/client/v1'));
}
// Enable live mode for real S7SH orders (set S7SH_LIVE=1 on Railway Variables)
if (!defined('S7SH_LIVE')) {
    define('S7SH_LIVE', cfg_env(['S7SH_LIVE'], '0')); // 0=test, 1=live
}

// Binance Pay merchant API credentials. Store only in Railway Variables.
if (!defined('BINANCE_PAY_API_KEY')) {
    define('BINANCE_PAY_API_KEY', cfg_env(['BINANCE_PAY_API_KEY', 'BINANCE_PAY_CERTIFICATE_SN'], ''));
}
if (!defined('BINANCE_PAY_SECRET_KEY')) {
    define('BINANCE_PAY_SECRET_KEY', cfg_env(['BINANCE_PAY_SECRET_KEY'], ''));
}
if (!defined('BINANCE_PAY_WEBHOOK_URL')) {
    define('BINANCE_PAY_WEBHOOK_URL', cfg_env(['BINANCE_PAY_WEBHOOK_URL'], ''));
}

// Customer USD deposit destinations. Configure these as Railway Variables;
// no payment destination is hard-coded in the repository.
if (!defined('BINANCE_PAY_ID')) define('BINANCE_PAY_ID', cfg_env(['BINANCE_PAY_ID'], ''));
if (!defined('BINANCE_PAY_INSTRUCTIONS')) define('BINANCE_PAY_INSTRUCTIONS', cfg_env(['BINANCE_PAY_INSTRUCTIONS'], ''));
if (!defined('BYBIT_PAY_ID')) define('BYBIT_PAY_ID', cfg_env(['BYBIT_PAY_ID'], ''));
if (!defined('BYBIT_PAY_INSTRUCTIONS')) define('BYBIT_PAY_INSTRUCTIONS', cfg_env(['BYBIT_PAY_INSTRUCTIONS'], ''));
if (!defined('USDT_TRC20_ADDRESS')) define('USDT_TRC20_ADDRESS', cfg_env(['USDT_TRC20_ADDRESS'], ''));
if (!defined('USDT_TRC20_INSTRUCTIONS')) define('USDT_TRC20_INSTRUCTIONS', cfg_env(['USDT_TRC20_INSTRUCTIONS'], ''));

// OneClickDZ Algerian Flexy services. Keep both supplier keys private in Railway Variables.
if (!defined('ONECLICKDZ_EXPECT_ENV')) {
    define('ONECLICKDZ_EXPECT_ENV', cfg_env(['ONECLICKDZ_EXPECT_ENV'], 'SANDBOX'));
}
if (!defined('ONECLICKDZ_API_KEY')) {
    $oneClickExpectedEnv = strtoupper(trim((string) ONECLICKDZ_EXPECT_ENV));
    $oneClickSelectedKey = $oneClickExpectedEnv === 'PRODUCTION'
        ? cfg_env(['ONECLICKDZ_PRODUCTION_API_KEY', 'ONECLICKDZ_API_KEY'], '')
        : cfg_env(['ONECLICKDZ_SANDBOX_API_KEY', 'ONECLICKDZ_API_KEY'], '');
    define('ONECLICKDZ_API_KEY', $oneClickSelectedKey);
}
if (!defined('ONECLICKDZ_ORDERS_ENABLED')) define('ONECLICKDZ_ORDERS_ENABLED', cfg_env(['ONECLICKDZ_ORDERS_ENABLED'], '0'));
// Gift-card demo simulation is disabled by default and must be enabled only in SANDBOX.
if (!defined('ONECLICKDZ_GIFT_SIMULATION_ENABLED')) define('ONECLICKDZ_GIFT_SIMULATION_ENABLED', cfg_env(['ONECLICKDZ_GIFT_SIMULATION_ENABLED'], '0'));
if (!defined('ONECLICKDZ_GIFT_SIMULATION_STATUS')) define('ONECLICKDZ_GIFT_SIMULATION_STATUS', strtoupper(trim((string) cfg_env(['ONECLICKDZ_GIFT_SIMULATION_STATUS'], 'FULFILLED'))));
if (!defined('ONECLICKDZ_GIFT_SIMULATION_FULFILLED_QUANTITY')) define('ONECLICKDZ_GIFT_SIMULATION_FULFILLED_QUANTITY', max(0, (int) cfg_env(['ONECLICKDZ_GIFT_SIMULATION_FULFILLED_QUANTITY'], '1')));
if (!defined('ONECLICKDZ_BILL_MARGIN_DZD')) define('ONECLICKDZ_BILL_MARGIN_DZD', cfg_env(['ONECLICKDZ_BILL_MARGIN_DZD'], '50'));

// Canboso Telegram Buyer API. Keep the buyer key in Railway Variables only.
// Live purchases remain disabled unless CANBOSO_LIVE=1 is explicitly configured.
if (!defined('CANBOSO_API_KEY')) define('CANBOSO_API_KEY', cfg_env(['CANBOSO_API_KEY'], ''));
if (!defined('CANBOSO_API_BASE_URL')) define('CANBOSO_API_BASE_URL', cfg_env(['CANBOSO_API_BASE_URL'], 'https://canboso.com/api/v2/telegram-buyer'));
if (!defined('CANBOSO_API_AUTH_MODE')) define('CANBOSO_API_AUTH_MODE', cfg_env(['CANBOSO_API_AUTH_MODE'], 'query_body'));
if (!defined('CANBOSO_API_KEY_HEADER')) define('CANBOSO_API_KEY_HEADER', cfg_env(['CANBOSO_API_KEY_HEADER'], 'X-API-Key'));
if (!defined('CANBOSO_LIVE')) define('CANBOSO_LIVE', cfg_env(['CANBOSO_LIVE'], '0'));

// FOX numbers, WhatsApp activations and Telegram session bundles. Keep the key in Railway Variables.
if (!defined('FOX_API_KEY')) define('FOX_API_KEY', cfg_env(['FOX_API_KEY'], ''));
if (!defined('FOX_BASE_URL')) define('FOX_BASE_URL', cfg_env(['FOX_BASE_URL'], 'https://api.foxsms.store/api'));
if (!defined('FOX_LIVE_ORDERS')) define('FOX_LIVE_ORDERS', cfg_env(['FOX_LIVE_ORDERS'], '0'));

// Legacy AsiaCell provider credential. Keep it in Railway Variables only.
if (!defined('ASIA_API_KEY')) {
    define('ASIA_API_KEY', cfg_env(['ASIA_API_KEY'], ''));
}
if (!defined('ASIA_APP_TOKEN')) {
    define('ASIA_APP_TOKEN', cfg_env(['ASIA_APP_TOKEN'], ''));
}
if (!defined('BACKUP_ENCRYPTION_KEY')) {
    define('BACKUP_ENCRYPTION_KEY', cfg_env(['BACKUP_ENCRYPTION_KEY'], ''));
}
if (!defined('BACKUP_LEGACY_ENCRYPTION_KEY')) {
    define('BACKUP_LEGACY_ENCRYPTION_KEY', cfg_env(['BACKUP_LEGACY_ENCRYPTION_KEY'], ''));
}

// Chargily Pay (دعم CCP و BaridiMob عبر شارجيلي). ضَع المفاتيح في متغيرات Railway فقط.
if (!defined('CHARGLILY_PUBLIC_KEY')) {
    define('CHARGLILY_PUBLIC_KEY', cfg_env(['CHARGLILY_PUBLIC_KEY'], ''));
}
if (!defined('CHARGLILY_SECRET_KEY')) {
    define('CHARGLILY_SECRET_KEY', cfg_env(['CHARGLILY_SECRET_KEY'], ''));
}
if (!defined('CHARGLILY_MODE')) {
    define('CHARGLILY_MODE', cfg_env(['CHARGLILY_MODE'], 'test')); // test | live
}
if (!defined('CHARGLILY_BASE_URL')) {
    $mode = CHARGLILY_MODE;
    // wallet.php chargily_base_url() appends nothing (base already has version),
    // so set base without trailing version segment.
    define('CHARGLILY_BASE_URL', cfg_env(['CHARGLILY_BASE_URL'], $mode === 'live'
        ? 'https://pay.chargily.net/api/v2'
        : 'https://pay.chargily.net/test/api/v2'
    ));
}
if (!defined('CHARGLILY_PAY_SUCCESS_URL')) {
    define('CHARGLILY_PAY_SUCCESS_URL', cfg_env(['CHARGLILY_PAY_SUCCESS_URL'], ''));
}
if (!defined('CHARGLILY_PAY_CANCEL_URL')) {
    define('CHARGLILY_PAY_CANCEL_URL', cfg_env(['CHARGLILY_PAY_CANCEL_URL'], ''));
}
if (!defined('CHARGLILY_WEBHOOK_URL')) {
    define('CHARGLILY_WEBHOOK_URL', cfg_env(['CHARGLILY_WEBHOOK_URL'], ''));
}

if (!defined('S7SH_LIVE')) {
    define('S7SH_LIVE', cfg_env(['S7SH_LIVE'], '0'));
}

// Consistent dates for the daily gift / 24h timers even on UTC servers
date_default_timezone_set(cfg_env(['APP_TIMEZONE', 'TZ'], 'Africa/Algiers'));

/**
 * Legacy key/value state tables the core bot needs ($rshq, $tmoil, ...).
 * They must exist before admin.php reads $rshq, otherwise a fresh database
 * (Railway, a new VPS, a re-created volume) crashes on first webhook.
 */
if (!function_exists('core_kv_tables')) {
    function core_kv_tables(): array
    {
        return ['rshq_data', 'tmoil_data', 'modes_data', 'joo_data', 'timer_data'];
    }
}

if (!function_exists('core_kv_schema')) {
    function core_kv_schema($link): void
    {
        if (!($link instanceof mysqli)) {
            return;
        }
        foreach (core_kv_tables() as $table) {
            if (!$link->query("CREATE TABLE IF NOT EXISTS `{$table}` (`key` VARCHAR(255) PRIMARY KEY, `value` LONGTEXT)")) {
                throw new RuntimeException('تعذر تجهيز جدول بيانات البوت الأساسي: ' . $table);
            }
        }
    }
}
