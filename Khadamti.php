<?php

include __DIR__ . "/config.php";
require_once __DIR__ . "/webhook_security.php";
require_once __DIR__ . "/languages.php";
require_once __DIR__ . "/cr7_auth.php";
require_once __DIR__ . "/oneclickdz_flexy.php";
require_once __DIR__ . "/oneclickdz_gifts.php";
require_once __DIR__ . "/oneclickdz_free_gifts.php";

/** Display OneClickDZ's DZD-denominated invoice amounts in the user's selected wallet currency. */
if (!function_exists('cr7_format_oneclickdz_customer_amount')) {
    function cr7_format_oneclickdz_customer_amount(int $dzdCentimes): string
    {
        if (($GLOBALS['ACTIVE_USER_CURRENCY'] ?? 'USD') === 'DZD') {
            return oneclickdz_format_dzd_centimes($dzdCentimes);
        }
        return wallet_format_display_currency(oneclickdz_dzd_centimes_to_usd_cents($dzdCentimes), 'USD');
    }
}

// Railway healthcheck / quick reachability probe
if (isset($_GET['ping'])) {
    header('Content-Type: text/plain; charset=utf-8');
    echo 'ok';
    exit;
}

// Chargily Pay browser return pages. These pages are informational only:
// they never mark a checkout as paid or credit a user's wallet.
if (isset($_GET['chargily_success']) || isset($_GET['chargily_cancel'])) {
    $returnedFromSuccess = isset($_GET['chargily_success']);
    http_response_code(200);
    header('Content-Type: text/html; charset=utf-8');
    $pageTitle = $returnedFromSuccess ? 'تمت العودة من بوابة الدفع' : 'لم تكتمل عملية الدفع';
    $pageMessage = $returnedFromSuccess
        ? 'تمت إعادتك من بوابة الدفع. هذه الصفحة لا تؤكد نجاح الدفع ولا تضيف رصيداً إلى محفظتك؛ حالة العملية تحتاج إلى التحقق والمراجعة.'
        : 'لم تكتمل عملية الدفع أو تم إلغاؤها. لم تتم إضافة أي رصيد من خلال هذه الصفحة. يمكنك العودة إلى تيليجرام والمحاولة مجدداً إذا رغبت.';
    $pageIcon = $returnedFromSuccess ? '✓' : '!';
    $pageColor = $returnedFromSuccess ? '#16845b' : '#b45309';
    echo '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'
        . htmlspecialchars($pageTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . '</title><style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#f4f6f8;color:#17212b;font-family:Arial,sans-serif}.card{width:min(92%,440px);box-sizing:border-box;background:#fff;border-radius:18px;padding:30px 24px;text-align:center;box-shadow:0 8px 32px #17212b12}.icon{margin:0 auto 18px;width:54px;height:54px;line-height:54px;border-radius:50%;background:'
        . $pageColor
        . ';color:#fff;font-size:30px;font-weight:bold}h1{font-size:22px;margin:0 0 14px}p{font-size:16px;line-height:1.9;margin:0;color:#52606d}</style></head><body><main class="card"><div class="icon">'
        . htmlspecialchars($pageIcon, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . '</div><h1>'
        . htmlspecialchars($pageTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . '</h1><p>'
        . htmlspecialchars($pageMessage, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . '</p></main></body></html>';
    exit;
}

// Telegram updates require Telegram's secret; Chargily has its own HMAC signature.
if (!isset($_GET['chargily_webhook'])) {
    if (!defined('WEBHOOK_SECRET') || !webhook_secret_is_valid(WEBHOOK_SECRET)) {
        error_log('Kilwa webhook is not configured: WEBHOOK_SECRET must be 32-256 valid characters.');
        http_response_code(503);
        exit('Webhook is not configured');
    }
    $incoming = $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '';
    if (!webhook_secret_matches(WEBHOOK_SECRET, $incoming)) {
        http_response_code(403);
        exit('forbidden');
    }
}

// Never expose PHP warnings, fatal details, or filesystem paths in webhook responses.
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

register_shutdown_function(function() {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        error_log(sprintf(
            'Kilwa webhook fatal error: %s in %s:%d',
            (string) ($err['message'] ?? 'unknown'),
            (string) ($err['file'] ?? 'unknown'),
            (int) ($err['line'] ?? 0)
        ));
    }
});

$API_KEY = BOT_TOKEN; // من متغيرات البيئة أو config.php
$joo = OWNER_ID; // أيدي المالك: من OWNER_ID في متغيرات البيئة
define('API_KEY', $API_KEY);

function bot_apply_button_colors($markup): array
{
    if (is_string($markup)) {
        $decoded = json_decode($markup, true);
        if (!is_array($decoded)) return [];
        $markup = $decoded;
    }
    if (!is_array($markup) || !isset($markup['inline_keyboard']) || !is_array($markup['inline_keyboard'])) {
        return is_array($markup) ? $markup : [];
    }

    foreach ($markup['inline_keyboard'] as &$row) {
        if (!is_array($row)) continue;
        foreach ($row as &$button) {
            if (!is_array($button) || (isset($button['style']) && in_array($button['style'], ['primary', 'success', 'danger'], true))) continue;
            $label = trim((string) ($button['text'] ?? ''));
            if (preg_match('/^(التالي|التالي\\s|➡|⏩|▶|بعدها|next|continue)/iu', $label)) {
                $button['style'] = 'primary';
            } elseif (preg_match('/(السابق|رجوع|عودة|إلغاء|الغاء|حذف|رفض|⬅|◀|⏪|back|return|cancel|delete|reject)/iu', $label)) {
                $button['style'] = 'danger';
            } elseif (preg_match('/(تأكيد|شراء|إضافة|اضافة|مزامنة|تحديث|حفظ|قبول|تفعيل|تشغيل|confirm|purchase|buy|add|sync|refresh|save|approve|enable|activate)/iu', $label)) {
                $button['style'] = 'success';
            } else {
                $button['style'] = 'primary';
            }
        }
        unset($button);
    }
    unset($row);
    return $markup;
}

function bot_enhance_button_emoji(string $label): string
{
    $label = trim($label);
    if ($label === '' || preg_match('/[\\x{1F000}-\\x{1FAFF}\\x{2600}-\\x{27BF}]/u', $label)) {
        return $label;
    }

    $rules = [
        '/(رجوع|عودة|السابق|إلغاء|الغاء|حذف|رفض|back|cancel|previous|delete|reject)/iu' => '🔙',
        '/(التالي|استمرار|next|continue)/iu' => '➡️',
        '/(المحفظة|الرصيد|wallet|balance)/iu' => '👛',
        '/(شحن|إيداع|ايداع|top.?up|deposit|recharge)/iu' => '💳',
        '/(المنتجات|الكتالوج|products|catalog)/iu' => '🛍️',
        '/(شراء|اشتري|buy|purchase|order)/iu' => '🛒',
        '/(الحساب|الملف الشخصي|account|profile)/iu' => '👤',
        '/(الهاتف|تعبئة|flexy|phone)/iu' => '📱',
        '/(الإنترنت|الانترنت|internet|adsl|idoom)/iu' => '📶',
        '/(الفواتير|فاتورة|bills?|invoice)/iu' => '🧾',
        '/(السجل|التاريخ|history|records)/iu' => '📜',
        '/(دعوة|الدعوات|إحالة|احالة|referral|invite)/iu' => '🎁',
        '/(اللغة|language)/iu' => '🌐',
        '/(العملة|currency|dzd|usd)/iu' => '💱',
        '/(مساعدة|الدعم|help|support)/iu' => '🆘',
        '/(تأكيد|حفظ|تفعيل|قبول|confirm|save|activate|approve)/iu' => '✅',
        '/(إعدادات|اعدادات|settings)/iu' => '⚙️',
        '/(إحصائيات|احصائيات|statistics|stats)/iu' => '📊',
        '/(إدارة|لوحة التحكم|admin|manage)/iu' => '🛠️',
    ];

    foreach ($rules as $pattern => $emoji) {
        if (preg_match($pattern, $label)) {
            return $emoji . ' ' . $label;
        }
    }
    return '✨ ' . $label;
}

function bot_normalize_message_text($text): string
{
    $text = (string) $text;
    // Some legacy messages contain escaped separators literally (\n / \\r / \\t).
    // Convert them once at the Telegram transport boundary for every message.
    return str_replace(['\n', '\\r', '\\t'], ["\n", "\r", "\t"], $text);
}

function bot($method, $datas=[]){
    $outgoingLanguage = $GLOBALS['ACTIVE_USER_LANG'] ?? DEFAULT_LANGUAGE;
    $targetChatId = (int) ($datas['chat_id'] ?? 0);
    $currentSenderId = (int) ($GLOBALS['from_id'] ?? 0);
    if ($targetChatId > 0 && $currentSenderId > 0 && $targetChatId !== $currentSenderId
        && isset($GLOBALS['rshq']) && is_array($GLOBALS['rshq'])) {
        $outgoingLanguage = getUserLanguage($GLOBALS['rshq'], $targetChatId);
    }
    foreach (['text', 'caption'] as $textField) {
        if (isset($datas[$textField]) && is_string($datas[$textField])) {
            $datas[$textField] = bot_normalize_message_text($datas[$textField]);
            $datas[$textField] = localizeBotText($datas[$textField], $outgoingLanguage);
            if (($datas['parse_mode'] ?? '') === 'HTML' && function_exists('store_apply_custom_emoji_html')) {
                $datas[$textField] = store_apply_custom_emoji_html($datas[$textField]);
            }
        }
    }
    if (isset($datas['reply_markup'])) {
        $markup = $datas['reply_markup'];
        if (is_string($markup)) {
            $decoded = json_decode($markup, true);
            if (is_array($decoded)) $markup = $decoded;
        }
        if (is_array($markup)) {
            foreach (['inline_keyboard', 'keyboard'] as $keyboardField) {
                if (!isset($markup[$keyboardField]) || !is_array($markup[$keyboardField])) continue;
                foreach ($markup[$keyboardField] as &$row) {
                    if (!is_array($row)) continue;
                    foreach ($row as &$button) {
                        if (is_array($button) && isset($button['text']) && is_string($button['text'])) {
                            $buttonLabel = bot_enhance_button_emoji(localizeBotText($button['text'], $outgoingLanguage));
                            if (function_exists('store_button_custom_emoji_id')) {
                                $customEmojiId = store_button_custom_emoji_id($buttonLabel);
                                if ($customEmojiId !== '') {
                                    if (preg_match('/^\\p{Extended_Pictographic}/u', $buttonLabel)) {
                                        $buttonLabel = preg_replace('/^\\X\\s*/u', '', $buttonLabel, 1) ?? $buttonLabel;
                                    }
                                    $button['icon_custom_emoji_id'] = $customEmojiId;
                                }
                            }
                            $button['text'] = $buttonLabel;
                        }
                    }
                    unset($button);
                }
                unset($row);
            }
            if (isset($markup['inline_keyboard'])) {
                $markup = bot_apply_button_colors($markup);
            }
            $datas['reply_markup'] = json_encode($markup, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
    }
    $url = "https://api.telegram.org/bot".API_KEY."/".$method;
    $ch = curl_init();
    if ($ch === false) {
        error_log('Kilwa Telegram API: cURL initialization failed.');
        return null;
    }
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => $datas,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_NOSIGNAL => true,
    ]);
    $res = curl_exec($ch);
    if ($res === false) {
        error_log('Kilwa Telegram API transport error: ' . curl_error($ch));
        curl_close($ch);
        return null;
    }
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $decoded = json_decode($res);
    if ($status < 200 || $status >= 300) {
        $description = is_object($decoded) ? (string) ($decoded->description ?? '') : '';
        error_log('Kilwa Telegram API returned HTTP ' . $status . ' for method ' . preg_replace('/[^A-Za-z]/', '', (string) $method)
            . ($description !== '' ? ': ' . mb_substr($description, 0, 500, 'UTF-8') : ''));
    }
    if (!is_object($decoded)) {
        error_log('Kilwa Telegram API returned an invalid JSON response.');
        return null;
    }
    return $decoded;
}

function oneclickdz_bill_send_receipt(mysqli $db, int $userId, int $chatId, string $transactionId, string $billId): bool
{
    if (!class_exists('CURLFile')) return false;
    $record = oneclickdz_bill_payment_get_record($db, $userId, $transactionId, $billId);
    if (!$record || strtoupper((string) $record['status']) !== 'SUCCESS') return false;
    if (!empty($record['receipt_sent_at'])) return true;
    $receipt = oneclickdz_bill_payment_receipt($transactionId);
    if (empty($receipt['ok'])) return false;
    $path = tempnam(sys_get_temp_dir(), 'cr7bill_');
    if ($path === false) return false;
    try {
        if (file_put_contents($path, $receipt['bytes'], LOCK_EX) !== strlen($receipt['bytes'])) return false;
        $file = new CURLFile($path, $receipt['mime'], $receipt['filename']);
        $method = $receipt['mime'] === 'application/pdf' ? 'sendDocument' : 'sendPhoto';
        $field = $method === 'sendDocument' ? 'document' : 'photo';
        $sent = bot($method, [
            'chat_id' => $userId,
            $field => $file,
            'caption' => __('flexy_bill_receipt_caption'),
        ]);
        if (!is_object($sent) || empty($sent->ok)) return false;
        oneclickdz_bill_payment_mark_receipt_sent($db, $userId, $transactionId, $billId);
        return true;
    } catch (Throwable $e) {
        error_log('OneClickDZ receipt delivery failed: ' . get_class($e));
        return false;
    } finally {
        if (is_file($path)) @unlink($path);
    }
}

function oneclickdz_bill_apply_provider_state(mysqli $db, int $userId, int $chatId, string $transactionId, string $billId, string $providerState): array
{
    // Provider endpoints may add statuses beyond the documented payment lifecycle.
    // Normalize unknown values conservatively so tracking never crashes or refunds
    // a reservation unless the provider explicitly reports FAILED or REFUNDED.
    $providerState = oneclickdz_bill_normalize_payment_status($providerState);
    if ($providerState === 'PENDING') $providerState = 'UNKNOWN';
    $settled = oneclickdz_bill_payment_settle($db, $userId, $transactionId, $billId, $providerState);
    $status = strtoupper((string) ($settled['status'] ?? 'UNKNOWN'));
    $receiptSent = false;
    if ($status === 'SUCCESS') {
        $receiptSent = oneclickdz_bill_send_receipt($db, $userId, $chatId, $transactionId, $billId);
    }
    return ['status' => $status, 'receipt_sent' => $receiptSent];
}

$bot_info = bot("getme");
$usrbot = $bot_info->result->username ?? "UnknownBot";
$bot_id = $bot_info->result->id ?? 123456789;

include ("admin.php"); 
include ("azrar.php"); 
include ("store.php");
include_once __DIR__ . "/wallet.php";
include_once __DIR__ . "/fox_usd.php";
include_once __DIR__ . "/canboso.php"; 

$NamesBACK = "• رجوع •";
define("IDBot", $bot_id);
define("USR_BOT", $usrbot);

// 3. قاعدة البيانات (MySQL) 
$db_host = DB_HOST;
$db_user = DB_USER;
$db_pass = DB_PASS;
$db_name = DB_NAME;

$db = new mysqli($db_host, $db_user, $db_pass, $db_name, DB_PORT);
if ($db->connect_error) {
    // Keep credentials, host details, and driver diagnostics out of webhook responses.
    error_log('Kilwa database connection failed: ' . $db->connect_error);
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Service temporarily unavailable');
}
$db->set_charset("utf8mb4");

oneclickdz_orders_bootstrap($db);
oneclickdz_gift_bootstrap($db);
cr7_free_gift_bootstrap($db);

$db->begin_transaction();

if (function_exists('core_kv_schema')) {
    core_kv_schema($db);
} else {
    $db->query("CREATE TABLE IF NOT EXISTS rshq_data (`key` VARCHAR(255) PRIMARY KEY, `value` LONGTEXT)");
    $db->query("CREATE TABLE IF NOT EXISTS tmoil_data (`key` VARCHAR(255) PRIMARY KEY, `value` LONGTEXT)");
    $db->query("CREATE TABLE IF NOT EXISTS modes_data (`key` VARCHAR(255) PRIMARY KEY, `value` LONGTEXT)");
    $db->query("CREATE TABLE IF NOT EXISTS joo_data (`key` VARCHAR(255) PRIMARY KEY, `value` LONGTEXT)");
    $db->query("CREATE TABLE IF NOT EXISTS timer_data (`key` VARCHAR(255) PRIMARY KEY, `value` LONGTEXT)");
}

// USD wallet schema is additive; legacy points data remains untouched.
wallet_bootstrap($db);
cr7_auth_bootstrap($db);
require_once __DIR__ . '/wallet_codes_referrals.php';
wallet_codes_referrals_bootstrap($db);
fox_bootstrap($db);

// Chargily's server-to-server webhook is authenticated independently from Telegram.
if (isset($_GET['chargily_webhook'])) {
    header('Content-Type: text/plain; charset=utf-8');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        exit('method not allowed');
    }
    $signature = trim((string) ($_SERVER['HTTP_SIGNATURE'] ?? ''));
    if ($signature === '' && function_exists('getallheaders')) {
        foreach ((array) getallheaders() as $headerName => $headerValue) {
            if (strcasecmp((string) $headerName, 'Signature') === 0) {
                $signature = trim((string) $headerValue);
                break;
            }
        }
    }
    $rawBody = file_get_contents('php://input');
    try {
        $result = wallet_chargily_handle_webhook($db, is_string($rawBody) ? $rawBody : '', $signature);
        if (empty($result['ok'])) {
            http_response_code((int) ($result['http_code'] ?? 500));
            error_log('[chargily] webhook rejected or deferred: ' . (string) ($result['error'] ?? 'unknown'));
            exit('webhook rejected');
        }
        if (!empty($result['deposit_id']) && empty($result['duplicate'])) {
            $deposit = wallet_get_deposit($db, (int) $result['deposit_id']);
            if ($deposit) wallet_notify_admins($db, $deposit);
            bot('sendMessage', [
                'chat_id' => (int) $result['user_id'],
                'text' => str_replace(
                    ['{id}', '{amount}'],
                    [(string) (int) $result['deposit_id'], wallet_format_display_currency((int) $result['amount_cents'])],
                    wallet_ui_text('cib_deposit_pending', wallet_ui_language_for_user((int) $result['user_id']))
                ),
            ]);
        }
        http_response_code(200);
        echo 'ok';
        exit;
    } catch (Throwable $e) {
        error_log('[chargily] webhook processing failed: ' . get_class($e));
        http_response_code(500);
        exit('temporary processing error');
    }
}

$db->begin_transaction();

function getData($db, $table, $key) {
    
    $stmt = $db->prepare("SELECT `value` FROM `$table` WHERE `key` = ? FOR UPDATE");
    if(!$stmt) return null;
    $stmt->bind_param("s", $key);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($row = $result->fetch_assoc()) {
        return json_decode($row['value'], true);
    }
    return null;
}

function setData($db, $table, $key, $value) {
    $json = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    $stmt = $db->prepare("REPLACE INTO `$table` (`key`, `value`) VALUES (?, ?)");
    if($stmt) {
        $stmt->bind_param("ss", $key, $json);
        $stmt->execute();
    }
    
    $db->commit();
    $db->begin_transaction();
}

function SETJSON($INPUT){
    global $db;
    setData($db, 'rshq_data', 'rshq', $INPUT);
}
function SETJSON1($INPUT){
    global $db;
    setData($db, 'tmoil_data', 'tmoil', $INPUT);
}
function SETJSON2($INPUT){
    global $db;
    setData($db, 'modes_data', 'modes', $INPUT);
}

$rshq = getData($db, 'rshq_data', 'rshq') ?: [];
$tmoil = getData($db, 'tmoil_data', 'tmoil') ?: [];
$modes = getData($db, 'modes_data', 'modes') ?: [];
$joo = getData($db, 'joo_data', 'joo') ?: [];
$timer = getData($db, 'timer_data', 'timer') ?: [];

// Migrate legacy inviter attribution once so existing referred users retain
// their 3% reward eligibility after moving from JSON to the USD wallet schema.
if (empty($rshq['wallet_referrals_migrated_v1'])) {
    $legacyInvites = $rshq['invited_users'] ?? [];
    if (is_array($legacyInvites)) {
        foreach ($legacyInvites as $referredUserId => $legacyReferrerId) {
            if (is_numeric($referredUserId) && is_numeric($legacyReferrerId)) {
                wallet_referral_set_attribution($db, (int) $referredUserId, (int) $legacyReferrerId);
            }
        }
    }
    $rshq['wallet_referrals_migrated_v1'] = 1;
    SETJSON($rshq);
}

if(!isset($tmoil['db'])) $tmoil['db'] = [];
if(!isset($tmoil['db']['chs'])) $tmoil['db']['chs'] = [];
if(!isset($tmoil['chanels'])) $tmoil['chanels'] = [];
if(!isset($tmoil['sets'])) $tmoil['sets'] = [];
if(!isset($tmoil['blockers'])) $tmoil['blockers'] = [];
if(!isset($tmoil['blocks'])) $tmoil['blocks'] = [];
if(!isset($tmoil['chids'])) $tmoil['chids'] = [];
if(!isset($tmoil['info'])) $tmoil['info'] = [];
if(!isset($tmoil['funding_terms'])) $tmoil['funding_terms'] = "📋 شروط التمويل:\n1. يجب أن يكون البوت مشرفاً في قناتك\n2. الحد الأدنى للتمويل هو {min_count} عضو\n3. سعر العضو الواحد {price} {currency}\n4. يتم خصم الرصيد فور إنشاء الطلب\n5. لا يمكن استرجاع الرصيد بعد إنشاء الطلب";
if(!isset($modes['mode'])) $modes['mode'] = [];

$rawUpdate = file_get_contents('php://input');
$update = webhook_decode_update($rawUpdate);
if (!$update instanceof stdClass) {
    error_log('Kilwa webhook received an empty, malformed, or non-object Telegram update.');
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Invalid update');
}

$message = $update->message ?? null;
$message_id = $message->message_id ?? null;
$username = $message->from->username ?? null;
$chat_id = $message->chat->id ?? null;
$title = $message->chat->title ?? null;
$text = $message->text ?? null;
$user = $message->from->username ?? null;
$name = $message->from->first_name ?? null;
$from_id = $message->from->id ?? null;


$data = null;
$data_ = []; 

if(isset($update->callback_query)){
    $data = $update->callback_query->data;
    $data_ = explode("|", $data); 
    
    $chat_id = $update->callback_query->message->chat->id ?? null;
    $title = $update->callback_query->message->chat->title ?? null;
    $message_id = $update->callback_query->message->message_id ?? null;
    $name = $update->callback_query->message->chat->first_name ?? null;
    $user = $update->callback_query->message->chat->username ?? null;
    $from_id = $update->callback_query->from->id ?? null;

    if(!isset($timer['TIME'])) $timer['TIME'] = [];
    if(!isset($timer['acount'])) $timer['acount'] = [];

    if( ($timer['TIME'][$from_id] ?? "") >= date("h:s")){
        $timer['TIME'][$from_id] = date("h:s");
        setData($db, 'timer_data', 'timer', $timer);
    }
}

// ===== نظام اللغات المتعددة =====
// تُحدد اللغة بعد قراءة هوية صاحب callback_query أيضاً.
$userLang = getUserLanguage($rshq, (int) $from_id);
$GLOBALS['ACTIVE_USER_LANG'] = $userLang;
$storedCurrency = (string) ($rshq['user_currency'][(int) $from_id] ?? 'USD');
$GLOBALS['ACTIVE_USER_CURRENCY'] = in_array($storedCurrency, ['USD', 'DZD'], true) ? $storedCurrency : 'USD';
define('USER_LANG', $userLang);
define('USER_LANG_RTL', isset($SUPPORTED_LANGUAGES[$userLang]['rtl']) && $SUPPORTED_LANGUAGES[$userLang]['rtl'] === true);
if (!function_exists('__')) {
    function __($key, array $params = []) {
        $activeLanguage = $GLOBALS['ACTIVE_USER_LANG'] ?? USER_LANG;
        return t($key, $params, $activeLanguage);
    }
}

$asia_settings = $rshq['asia_settings'] ?? [];
if(empty($asia_settings)){
$asia_settings = ['receive_number' => '', 'points_per_asia' => 1, 'status' => 'on'];
$rshq['asia_settings'] = $asia_settings;
SETJSON($rshq);
}
$asia_receive_number = $asia_settings['receive_number'] ?? '';
$points_per_asia = $asia_settings['points_per_asia'] ?? 1;
$asia_status = $asia_settings['status'] ?? 'on';
// ASIA_API_KEY is loaded from the environment by config.php.
$stars_settings = $rshq['stars_settings'] ?? [];
if(empty($stars_settings)){
$stars_settings = ['points_per_star' => 10, 'status' => 'on'];
$rshq['stars_settings'] = $stars_settings;
SETJSON($rshq);
}
$points_per_star = $stars_settings['points_per_star'] ?? 10;
$stars_status = $stars_settings['status'] ?? 'on';
/*$e=explode("|", $data);
$invite_num = null;
if(strpos($text, "/start") === 0){
$after_start = trim(substr($text, 6));
if(is_numeric($after_start)){
$invite_num = (int)$after_start;
} elseif(strpos($after_start, " ") !== false){
$parts = explode(" ", $after_start);
if(is_numeric($parts[0])){
$invite_num = (int)$parts[0];
}
}
}
if($invite_num !== null && $invite_num > 0 && !preg_match("/#kilwa#/", $text)) {
$rshq['HACKER'][$from_id] = "I";
$rshq['HACK'][$from_id] = $invite_num;
SETJSON($rshq);
}*/
$chnl = $rshq["sCh"];
// Prepare localized main-menu values before the language callback handler runs.
$chnl_clean = str_replace('@', '', (string) $chnl);
$bot_tlb = (int) ($rshq['bot_tlb'] ?? 0);
$Api_Tok = $rshq["sToken"];
$dqiq = date('i');
$s = date('s');
if($update->callback_query){
if ($timer["acount"][$from_id] < time()) {
if($update->callback_query->message->chat->id != $joo and $update->callback_query->message->chat->id != $joo) {
$data = $update->callback_query->data;
$chat_id = $update->callback_query->message->chat->id;
$title = $update->callback_query->message->chat->title;
$message_id = $update->callback_query->message->message_id;
$name = $update->callback_query->message->chat->first_name;
$user = $update->callback_query->message->chat->username;
$from_id = $update->callback_query->from->id;
} else{
$data = $update->callback_query->data;
$chat_id = $update->callback_query->message->chat->id;
$title = $update->callback_query->message->chat->title;
$message_id = $update->callback_query->message->message_id;
$name = $update->callback_query->message->chat->first_name;
$user = $update->callback_query->message->chat->username;
$from_id = $update->callback_query->from->id;
}
}
}

$url_info = @file_get_contents("https://api.telegram.org/bot".API_KEY."/getMe");
$json_info = json_decode($url_info);
$bot_id = $json_info->result->id ?? IDBot;
$ARM = @json_decode(@file_get_contents("T_/".$bot_id.".json"), 1);
$usrbot = $json_info->result->username ?? USR_BOT;
$rsedi = rshqApiRequest($rshq["sSite"], ($rshq["sToken"] ?? ""), ["action" => "balance"]);
$flos = $rsedi->balance;
$treqa = $rsedi->currency;
if(($rshq['currency'] ?? '') !== 'USD'){
$rshq['currency'] = 'USD';
SETJSON($rshq);
}
$currency_name = 'USD';

/* ================= USD Wallet + S7SH Store ================= */
// Telegram Stars successful_payment is authoritative and must always be
// credited, even if stale legacy point-flow state exists for this user.
if (isset($update->message->successful_payment)) {
    $db->commit();
    $payment = $update->message->successful_payment;
    $payerId = (int) ($from_id ?? 0);
    $replyChatId = (int) ($chat_id ?? $payerId);
    $lang = $payerId > 0 ? getUserLanguage($rshq, $payerId) : (defined('USER_LANG') ? USER_LANG : 'ar');
    $ownerId = defined('OWNER_ID') ? (int) OWNER_ID : 0;
    $verifiedStarsPayment = function_exists('wallet_stars_validate_successful_payment')
        ? wallet_stars_validate_successful_payment($payment, $payerId)
        : null;
    if ($verifiedStarsPayment === null || $replyChatId !== $payerId) {
        error_log('Rejected Telegram Stars successful_payment update: payload validation or chat mismatch.');
        if ($replyChatId > 0) {
            bot('sendMessage', ['chat_id' => $replyChatId, 'text' => t('stars_invalid_payment', [], $lang)]);
        }
        if ($ownerId > 0 && $ownerId !== $replyChatId) {
            bot('sendMessage', [
                'chat_id' => $ownerId,
                'text' => "⚠️ تم رفض إشعار Telegram Stars غير مطابق. المستخدم: {$payerId}",
            ]);
        }
        exit;
    }
    try {
        $starsResult = wallet_credit_telegram_stars_payment($db, $payment, $payerId, $ownerId);
        $targetUserId = (int) $starsResult['target_user_id'];
        if (isset($rshq['wallet_flow'][$targetUserId]) && is_array($rshq['wallet_flow'][$targetUserId])) {
            unset($rshq['wallet_flow'][$targetUserId]);
            SETJSON($rshq);
        }
        $walletAmountDisplay = wallet_format_display_currency((int) $starsResult['usd_cents']);
        $usdDisplay = wallet_format_usd((int) $starsResult['usd_cents']);
        bot('sendMessage', [
            'chat_id' => $replyChatId,
            'text' => t('stars_success', ['stars' => $starsResult['stars'], 'usd' => $walletAmountDisplay], $lang),
            'parse_mode' => 'HTML',
        ]);
        if ($ownerId > 0 && $ownerId !== $targetUserId && empty($starsResult['duplicate'])) {
            bot('sendMessage', [
                'chat_id' => $ownerId,
                'text' => "⭐ دفع Telegram Stars: {$starsResult['stars']} نجمة (≈ {$usdDisplay} USD) — مستخدم {$targetUserId} — طلب شحن #{$starsResult['deposit_id']} (معتمد تلقائياً).",
            ]);
        }
    } catch (Throwable $e) {
        error_log('Stars payment credit failed: ' . $e->getMessage());
        bot('sendMessage', ['chat_id' => $replyChatId, 'text' => t('stars_error', [], $lang)]);
        if ($ownerId > 0 && $ownerId !== $replyChatId) {
            bot('sendMessage', [
                'chat_id' => $ownerId,
                'text' => "⚠️ فشل اعتماد دفع Telegram Stars (مستخدم {$payerId}): " . $e->getMessage(),
            ]);
        }
    }
    exit;
}
// Legacy Stars/AsiaCell top-ups credit points and are disabled during USD migration.
if ($data !== null && in_array((string) $data, ['stars_charge_user', 'asia_charge_user'], true)) {
    $db->commit();
    bot('answerCallbackQuery', [
        'callback_query_id' => $update->callback_query->id ?? '',
        'text' => 'طريقة الشحن القديمة غير متاحة. استخدم المحفظة.',
        'show_alert' => true
    ]);
    wallet_show_home($db, (int) $chat_id, (int) $from_id);
    exit;
}
if ($message !== null && $from_id && (
    ($rshq['stars_step'][$from_id] ?? '') === 'waiting_stars_amount' ||
    (!empty($rshq['asia_step'][$from_id]) || !empty($rshq['asia_temp'][$from_id]))
)) {
    $rshq['stars_step'][$from_id] = null;
    $rshq['asia_step'][$from_id] = null;
    unset($rshq['asia_temp'][$from_id]);
    SETJSON($rshq);
    bot('sendMessage', [
        'chat_id' => $chat_id,
        'text' => 'طريقة الشحن القديمة غير متاحة. افتح المحفظة لإرسال طلب شحن جديد.'
    ]);
    exit;
}
if (isset($update->pre_checkout_query)) {
    $query = $update->pre_checkout_query;
    $invoiceData = function_exists('wallet_stars_parse_payload')
        ? wallet_stars_parse_payload((string) ($query->invoice_payload ?? ''))
        : null;
    $activeStarsFlow = is_array($invoiceData)
        ? ($rshq['wallet_flow'][(int) $invoiceData['user_id']] ?? null)
        : null;
    $validStarsCheckout = function_exists('wallet_stars_validate_precheckout')
        && wallet_stars_validate_precheckout($query)
        && is_array($activeStarsFlow)
        && ($activeStarsFlow['step'] ?? '') === 'stars_invoice'
        && (int) ($activeStarsFlow['stars'] ?? 0) === (int) $invoiceData['stars']
        && hash_equals((string) ($activeStarsFlow['nonce'] ?? ''), (string) $invoiceData['nonce']);
    bot('answerPreCheckoutQuery', [
        'pre_checkout_query_id' => $query->id ?? '',
        'ok' => $validStarsCheckout,
        ...(!$validStarsCheckout ? ['error_message' => t('stars_precheckout_error', [], defined('USER_LANG') ? USER_LANG : 'ar')] : []),
    ]);
    exit;
}
// Keep the existing admin entry points, but route their old points controls
// to the USD wallet administration screen instead of the retired points panel.
if ($data !== null && in_array((string) $data, ['auto_charge_settings', 'member_control'], true)) {
    $db->commit();
    $GLOBALS['store_cq_id'] = $update->callback_query->id ?? '';
    wallet_callback($db, $rshq, (int) $chat_id, (int) $from_id, 'w|admin');
    exit;
}
// "الخدمات" is the SMM/rshq USD catalog; the bot marketplace remains S7SH-only.
if ($data !== null && strpos((string) $data, 'fox|') === 0) {
    $db->commit();
    fox_handle($db, $rshq, (int) $chat_id, (int) $message_id, (int) $from_id, (string) $data, null, (string) ($update->callback_query->id ?? ''));
    exit;
}
// Currency choice is a display preference only; wallet and order accounting stay in USD cents.
if (!function_exists('cr7_send_currency_picker')) {
    function cr7_send_currency_picker(int $chatId, ?int $messageId = null): void
    {
        $lang = $GLOBALS['ACTIVE_USER_LANG'] ?? 'ar';
        $title = $lang === 'en'
            ? "💱 <b>Choose your wallet currency</b>\nYour wallet balance and product prices will use the selected currency."
            : "💱 <b>اختر عملة المحفظة</b>\nسيتم تحويل عرض رصيد محفظتك وأسعار المنتجات إلى العملة المختارة بسعر 250 دج لكل دولار.";
        $rows = [
            [['text' => '🇺🇸 USD — US Dollar', 'callback_data' => 'currency|set|USD']],
            [['text' => '🇩🇿 DZD — الدينار الجزائري', 'callback_data' => 'currency|set|DZD']],
        ];
        $payload = ['chat_id' => $chatId, 'text' => $title, 'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE)];
        if ($messageId !== null) {
            $payload['message_id'] = $messageId;
            bot('editMessageText', $payload);
        } else {
            bot('sendMessage', $payload);
        }
    }
}

// Currency preference selection and one-tap toggle.
// The selected unit is a per-user presentation setting, never a wallet-ledger denomination.
if ($data !== null && strpos((string) $data, 'currency|') === 0) {
    $parts = explode('|', (string) $data);
    $action = $parts[1] ?? '';
    $callbackId = (string) ($update->callback_query->id ?? '');
    $currentCurrency = (string) ($rshq['user_currency'][(int) $from_id] ?? 'USD');
    if ($action === 'toggle') {
        $nextCurrency = $currentCurrency === 'DZD' ? 'USD' : 'DZD';
    } elseif ($action === 'set' && in_array(($parts[2] ?? ''), ['USD', 'DZD'], true)) {
        $nextCurrency = (string) $parts[2];
    } else {
        bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'اختيار عملة غير صالح.', 'show_alert' => true]);
        exit;
    }
    $rshq['user_currency'][(int) $from_id] = $nextCurrency;
    $GLOBALS['ACTIVE_USER_CURRENCY'] = $nextCurrency;
    SETJSON($rshq);
    bot('answerCallbackQuery', ['callback_query_id' => $callbackId,
        'text' => ($GLOBALS['ACTIVE_USER_LANG'] ?? 'ar') === 'en' ? 'Wallet currency changed.' : 'تم تحويل عملة المحفظة.']);
    bot('deleteMessage', ['chat_id' => $chat_id, 'message_id' => $message_id]);
    if (cr7_auth_is_logged_in($db, (int) $from_id)) {
        cr7_auth_send_main_menu((int) $chat_id, (int) $from_id);
    } else {
        cr7_auth_send_welcome((int) $chat_id);
    }
    $pendingInvite = (int) ($rshq['pending_invite_after_language'][$from_id] ?? 0);
    if ($pendingInvite > 0) {
        unset($rshq['pending_invite_after_language'][$from_id]);
        SETJSON($rshq);
        handleInvite($from_id, $pendingInvite, $chat_id, $name, $user, $rshq, $joo, $db);
    }
    exit;
}

// ===== معالج اختيار اللغة (متاح لكل المستخدمين) =====
if ($data !== null && strpos((string) $data, 'lang|') === 0) {
    $langParts = explode('|', (string) $data);
    $langAction = $langParts[1] ?? '';
    $langId = (string) ($update->callback_query->id ?? '');
    $targetLang = $langParts[2] ?? '';

    if ($langAction === 'menu') {
        bot('answerCallbackQuery', ['callback_query_id' => $langId]);
        $rows = [];
        foreach ($SUPPORTED_LANGUAGES as $code => $info) {
            $rows[] = [[
                'text' => $info['flag'] . ' ' . $info['native'],
                'callback_data' => 'lang|set|' . $code,
            ]];
        }
        $rows[] = [['text' => __('lang_back'), 'callback_data' => 'lang|back', 'style' => 'danger']];
        bot('sendMessage', [
            'chat_id' => $chat_id,
            'text' => __('lang_title'),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => $rows]),
        ]);
        exit;
    }
    if ($langAction === 'set' && isset($SUPPORTED_LANGUAGES[$targetLang])) {
        setUserLanguage($rshq, (int) $from_id, $targetLang);
        $GLOBALS['ACTIVE_USER_LANG'] = $targetLang;
        SETJSON($rshq);
        bot('deleteMessage', ['chat_id' => $chat_id, 'message_id' => $message_id]);
        bot('answerCallbackQuery', ['callback_query_id' => $langId, 'text' => __('lang_selected', ['language' => $SUPPORTED_LANGUAGES[$targetLang]['native']])]);
        if (!in_array((string) ($rshq['user_currency'][(int) $from_id] ?? ''), ['USD', 'DZD'], true)) {
            cr7_send_currency_picker((int) $chat_id);
            exit;
        }
        if (cr7_auth_is_logged_in($db, (int) $from_id)) cr7_auth_send_main_menu((int) $chat_id);
        else cr7_auth_send_welcome((int) $chat_id);

        // Deep-link referrals are applied after language selection so the first
        // /start response remains only the language picker.
        $pendingInvite = (int) ($rshq['pending_invite_after_language'][$from_id] ?? 0);
        if ($pendingInvite > 0) {
            unset($rshq['pending_invite_after_language'][$from_id]);
            SETJSON($rshq);
            handleInvite($from_id, $pendingInvite, $chat_id, $name, $user, $rshq, $joo, $db);
        }
        exit;
    }
    if ($langAction === 'back') {
        bot('answerCallbackQuery', ['callback_query_id' => $langId]);
        bot('deleteMessage', ['chat_id' => $chat_id, 'message_id' => $message_id]);
        if (cr7_auth_is_logged_in($db, (int) $from_id)) cr7_auth_send_main_menu((int) $chat_id);
        else cr7_auth_send_welcome((int) $chat_id);
        exit;
    }
}
// ===== CR7 STORE customer registration and login gate =====
if ($data !== null && strpos((string) $data, 'cr7auth|') === 0) {
    $db->commit();
    cr7_auth_handle_callback($db, (int) $chat_id, (int) $from_id, (string) $data);
    exit;
}
if ($data !== null && preg_match('/^cr7fg\\|(fulfill|notify)\\|([a-f0-9]{32})$/', (string)$data, $fulfillMatch)) {
    $adminAction = $fulfillMatch[1];
    $adminToken = $fulfillMatch[2];
    $adminCallbackId = (string)($update->callback_query->id ?? '');
    if (!isAdmin($kznn, $from_id) && !(defined('OWNER_ID') && (int)$from_id === (int)OWNER_ID)) {
        bot('answerCallbackQuery',['callback_query_id'=>$adminCallbackId,'text'=>'هذا الإجراء للإدارة فقط.','show_alert'=>true]);
        exit;
    }
    $db->commit();
    try {
        if ($adminAction === 'fulfill') {
            // Idempotent: if fulfillment committed before a previous worker stopped,
            // return the delivered user so the original admin button can retry notice.
            $completedUser = cr7_free_gift_complete_canva_request($db,$adminToken);
            if (!$completedUser) throw new RuntimeException('CANVA_REQUEST_NOT_READY_OR_ALREADY_COMPLETED');
        }
        $notifyUser = cr7_free_gift_claim_canva_notification($db,$adminToken);
        if (!$notifyUser) {
            bot('answerCallbackQuery',['callback_query_id'=>$adminCallbackId,'text'=>'الإشعار أُرسل سابقاً أو توجد محاولة إرسال قيد التنفيذ.','show_alert'=>true]);
            exit;
        }
        $notice = bot('sendMessage',['chat_id'=>$notifyUser,'text'=>'🎨 تم إرسال دعوة Canva إلى بريدك الإلكتروني. تحقق من صندوق الوارد والبريد غير المرغوب فيه، ثم اقبل الدعوة.']);
        $sent = is_object($notice) && !empty($notice->ok);
        cr7_free_gift_finish_canva_notification($db,$adminToken,$sent);
        if ($sent) {
            bot('answerCallbackQuery',['callback_query_id'=>$adminCallbackId,'text'=>'تم تسجيل التسليم وإرسال إشعار العميل.']);
            bot('editMessageReplyMarkup',['chat_id'=>$chat_id,'message_id'=>$message_id,'reply_markup'=>json_encode(['inline_keyboard'=>[]])]);
        } else {
            bot('answerCallbackQuery',['callback_query_id'=>$adminCallbackId,'text'=>'تم تسجيل التسليم، لكن تعذر إشعار العميل. استخدم زر إعادة الإشعار.','show_alert'=>true]);
            bot('editMessageReplyMarkup',['chat_id'=>$chat_id,'message_id'=>$message_id,'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>'🔔 إعادة إرسال إشعار العميل','callback_data'=>'cr7fg|notify|'.$adminToken]]]],JSON_UNESCAPED_UNICODE)]);
        }
    } catch (Throwable $e) {
        error_log('Canva admin fulfillment callback failed: '.get_class($e));
        bot('answerCallbackQuery',['callback_query_id'=>$adminCallbackId,'text'=>'تعذر إكمال الإجراء أو أنه نُفّذ سابقاً.','show_alert'=>true]);
    }
    exit;
}
if ($data !== null && strpos((string)$data, 'cr7fg|') === 0 && !str_starts_with((string)$data, 'cr7fg|admin')) {
    if (!cr7_auth_is_logged_in($db, (int)$from_id)) {
        bot('answerCallbackQuery', ['callback_query_id'=>$update->callback_query->id ?? '', 'text'=>__('auth_login_required'), 'show_alert'=>true]);
        cr7_auth_send_welcome((int)$chat_id);
        exit;
    }
    // Gift inventory operations own their short, atomic DB transactions.
    $db->commit();
    $parts = explode('|', (string)$data);
    $action = $parts[1] ?? '';
    cr7_free_gift_expire_reservations($db);
    $products = cr7_free_gift_products();
    $progress = cr7_free_gift_invite_progress($db, (int)$from_id);
    $botCallbackId = (string)($update->callback_query->id ?? '');
    if ($action === 'list') {
        $lines = ["🎁 <b>التفعيل المجاني بالدعوات</b>", "🎯 دعواتك المتاحة تظهر لكل منتج بشكل مستقل.", ""];
        $rows = [];
        foreach ($products as $key => $product) {
            $p = $progress[$key];
            $ratio = min((int)$p['available'], (int)$p['required']);
            $filled = min(10, (int)floor(($ratio / max(1,(int)$p['required'])) * 10));
            $bar = str_repeat('🟩', $filled) . str_repeat('⬜', 10-$filled);
            $lines[] = $product['title'] . " — {$p['required']} دعوة";
            $lines[] = $bar . "  {$ratio}/{$p['required']}";
            $lines[] = "المتاح: {$p['available']} دعوة";
            $rows[] = [['text'=>$product['title'],'callback_data'=>'cr7fg|detail|'.$key]];
        }
        $lines[] = ""; $lines[] = "👇 اضغط على أي باقة للتفاصيل:";
        $botUsername = ltrim((string)($GLOBALS['usrbot'] ?? ''), '@');
        if ($botUsername === '') $botUsername = ltrim((string)($GLOBALS['bot_username'] ?? ''), '@');
        if ($botUsername !== '' && strcasecmp($botUsername, 'UnknownBot') !== 0) {
            $rows[] = [['text'=>'🔗 رابط دعوة صديق','url'=>'https://t.me/'.$botUsername.'?start=fgref_'.(int)$from_id]];
        }
        $rows[] = [['text'=>'🔄 تحقق من دعوات الأصدقاء','callback_data'=>'cr7fg|verify']];
        $rows[] = [['text'=>'⬅️ القائمة الرئيسية','callback_data'=>'cr7fg|close']];
        bot('answerCallbackQuery',['callback_query_id'=>$botCallbackId]);
        bot('EditMessageText',['chat_id'=>$chat_id,'message_id'=>$message_id,'text'=>implode("\n",$lines),'parse_mode'=>'HTML','reply_markup'=>json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE)]);
        exit;
    }
    if ($action === 'detail' && isset($products[$parts[2] ?? ''])) {
        $key=$parts[2]; $product=$products[$key]; $p=$progress[$key];
        $descriptions = [
            'muse' => "✨ <b>حساب ميوز 1 مليار جاهز (Muse AI)</b>\n• حساب جاهز للاستخدام على muse.ai.\n• رصيد 1 مليار توكن (1B).\n• تستلم الإيميل ورابط الوصول للبريد.\n\n🔑 <b>طريقة الدخول</b>\n1. أدخل الإيميل في Muse واطلب كود الدخول.\n2. افتح رابط البريد المرفق وخذ كود التسجيل.\n3. أدخل الكود في Muse.\n\n⚠️ يُسلّم الحساب شغالاً عند الاستلام فقط، دون ضمان أو استرجاع.",
            'netflix' => "🍿 <b>Netflix 4K مشترك — 7 أيام</b>\nحساب نتفلكس مشترك لمدة 7 أيام. يدعم أندرويد وآيفون والتلفزيون.\n\n🎬 <b>طريقة التفعيل</b>\n1. افتح https://niceflix.shop/\n2. أدخل الكود المستلم من البوت.\n3. اضغط طلب تسجيل الدخول ثم افتح الرابط والتطبيق.\n4. كل طلب دخول يفتح حساباً مختلفاً.\n\n🛡 ضمان شامل لمدة 7 أيام مع تعويض عند حدوث عطل.",
            'canva' => "🎨 <b>Canva Pro Invite — شهر</b>\nاشتراك Canva Pro الرسمي لمدة شهر بدعوة إلى إيميلك الشخصي.\n\n✨ جميع القوالب والصور والفيديوهات والخطوط الاحترافية، إزالة الخلفية وأدوات Magic Studio، دون مشاركة كلمة المرور، ويعمل دون VPN.\n\n📌 أرسل إيميل Canva، استقبل الدعوة الرسمية، ثم اضغط Join Team.\n🛡 ضمان كامل لمدة 30 يوماً."
        ];
        $giftPriceCents = (int) ($product['price_cents'] ?? 0);
        $giftStars = intdiv(($giftPriceCents * 150) + 99, 100); // 150 Telegram Stars = 1 USD; round up to a whole XTR.
        $text=$descriptions[$key]."\n\n💵 السعر: ".wallet_format_display_currency($giftPriceCents)."\n⭐ النجوم: ".$giftStars." XTR\n🎯 المطلوب: ".$p['required']." دعوة\n✅ دعواتك المتاحة: ".$p['available']."\n💰 الاستبدال المجاني: ".($p['available'] >= $p['required'] ? 'متاح' : 'تحتاج '.($p['required']-$p['available']).' دعوة إضافية');
        $rows=[];
        if ($p['available'] >= $p['required']) $rows[]=[['text'=>'🎁 التفعيل المجاني','callback_data'=>'cr7fg|reserve|'.$key,'style'=>'success']];
        else $rows[]=[['text'=>'🎁 التفعيل المجاني — غير متاح بعد','callback_data'=>'cr7fg|notready|'.$key]];
        $rows[]=[['text'=>'⬅️ رجوع إلى الباقات','callback_data'=>'cr7fg|list']];
        bot('answerCallbackQuery',['callback_query_id'=>$botCallbackId]);
        bot('EditMessageText',['chat_id'=>$chat_id,'message_id'=>$message_id,'text'=>$text,'parse_mode'=>'HTML','reply_markup'=>json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE)]);
        exit;
    }
    if ($action === 'verify') {
        try {
            $result = cr7_free_gift_verify_pending_invites($db, (int)$from_id);
            bot('answerCallbackQuery',['callback_query_id'=>$botCallbackId]);
            bot('sendMessage',['chat_id'=>$chat_id,'text'=>"🔄 <b>نتيجة التحقق</b>\n\n✅ دعوات جديدة مؤكدة: ".$result['verified']."\n↩️ دعوات أُلغيت لمغادرة القنوات: ".$result['revoked']."\n⏳ دعوات لم تكتمل شروطها: ".$result['pending']."\n\nتأكد أن أصدقاءك انضموا إلى جميع قنوات الاشتراك المطلوبة.",'parse_mode'=>'HTML']);
        } catch (Throwable $e) {
            bot('answerCallbackQuery',['callback_query_id'=>$botCallbackId,'text'=>'تعذر التحقق من الدعوات حالياً.','show_alert'=>true]);
        }
        exit;
    }
    if ($action === 'notready') {
        bot('answerCallbackQuery',['callback_query_id'=>$botCallbackId,'text'=>'أكمل عدد الدعوات المطلوب أولاً.','show_alert'=>true]); exit;
    }
    if ($action === 'reserve' && isset($products[$parts[2] ?? ''])) {
        try {
            $reservation=cr7_free_gift_reserve($db,(int)$from_id,$parts[2]);
            $token=$reservation['token']; $p=$reservation['product'];
            bot('answerCallbackQuery',['callback_query_id'=>$botCallbackId]);
            bot('sendMessage',['chat_id'=>$chat_id,'text'=>"🎁 <b>تأكيد الاستبدال المجاني</b>\n\nالمنتج: ".htmlspecialchars($p['title'],ENT_QUOTES,'UTF-8')."\nالدعوات المستخدمة: ".$p['invites']."\nالمبلغ المطلوب: $0.00\nتكلفة الاستبدال: 0 PTS\n\nهل تريد تأكيد الاستبدال؟",'parse_mode'=>'HTML',
                'reply_markup'=>json_encode(['inline_keyboard'=>[
                    [['text'=>'✅ تأكيد الاستبدال','callback_data'=>'cr7fg|confirm|'.$token,'style'=>'success']],
                    [['text'=>'❌ إلغاء','callback_data'=>'cr7fg|cancel|'.$token,'style'=>'danger']]
                ]],JSON_UNESCAPED_UNICODE)]);
        } catch (Throwable $e) {
            $msg = $e->getMessage()==='FREE_GIFT_INVITES_INSUFFICIENT' ? 'دعواتك غير كافية.' : ($e->getMessage()==='FREE_GIFT_OUT_OF_STOCK' ? 'نفد المخزون حالياً.' : 'تعذر إنشاء طلب الاستبدال.');
            bot('answerCallbackQuery',['callback_query_id'=>$botCallbackId,'text'=>$msg,'show_alert'=>true]);
        }
        exit;
    }
    if (($action === 'cancel' || $action === 'confirm') && isset($parts[2])) {
        $token=(string)$parts[2];
        if ($action === 'cancel') {
            $cancelled=cr7_free_gift_cancel_reservation($db,$token,(int)$from_id);
            bot('answerCallbackQuery',['callback_query_id'=>$botCallbackId,'text'=>$cancelled?'تم إلغاء الحجز.':'انتهت صلاحية الحجز.']);
            bot('sendMessage',['chat_id'=>$chat_id,'text'=>'تم إلغاء الاستبدال وإرجاع الدعوات والمخزون إلى المتاح.']);
            exit;
        }
        try {
            $reserved=cr7_free_gift_get_reservation($db,$token,(int)$from_id);
            if (!$reserved) throw new RuntimeException('RESERVATION_EXPIRED');
            if (($reserved['product_key'] ?? '') === 'canva') {
                $rshq['mode'][(int)$from_id] = 'cr7_free_gift_canva_email';
                $rshq['free_gift_canva_email_token'][(int)$from_id] = $token;
                SETJSON($rshq);
                bot('answerCallbackQuery',['callback_query_id'=>$botCallbackId]);
                bot('sendMessage',['chat_id'=>$chat_id,'text'=>"🎨 <b>إرسال بريد Canva</b>\n\nأرسل البريد الإلكتروني المرتبط بحساب Canva فقط.\n\nبعد استلام بريدك، ستقوم الإدارة بإرسال دعوة Canva الرسمية إليك.\n\nأرسل /cancel لإلغاء الطلب.",'parse_mode'=>'HTML']);
                exit;
            }
            if (!cr7_free_gift_begin_delivery($db,$token,(int)$from_id)) throw new RuntimeException('DELIVERY_ALREADY_CLAIMED');
            $payload=$reserved['payload']; $key=$reserved['product_key'];
            $delivery="🎁 <b>تم تفعيل طلبك بنجاح</b>\n\n";
            if ($key==='netflix') $delivery.="🔑 كود التفعيل: <code>".htmlspecialchars($payload['code'],ENT_QUOTES,'UTF-8')."</code>\n\nافتح https://niceflix.shop/ وأدخل الكود.";
            elseif ($key==='muse') $delivery.="📩 البريد: <code>".htmlspecialchars($payload['email'],ENT_QUOTES,'UTF-8')."</code>\n🔗 رابط الوصول للبريد: ".htmlspecialchars($payload['inbox_url'],ENT_QUOTES,'UTF-8');
            elseif (($reserved['delivery_mode']??'')==='personal_link') $delivery.="📩 البريد: <code>".htmlspecialchars($payload['email'],ENT_QUOTES,'UTF-8')."</code>\n🔗 رابط الدعوة: ".htmlspecialchars($payload['invite_url'],ENT_QUOTES,'UTF-8');
            elseif (($reserved['delivery_mode']??'')==='code') $delivery.="🔑 كود Canva: <code>".htmlspecialchars($payload['code'],ENT_QUOTES,'UTF-8')."</code>";
            else $delivery.="🔗 رابط Canva: ".htmlspecialchars($payload['shared_url'],ENT_QUOTES,'UTF-8');
            $sent=bot('sendMessage',['chat_id'=>$chat_id,'text'=>$delivery,'parse_mode'=>'HTML']);
            if (!($sent->ok ?? false)) {
                cr7_free_gift_cancel_reservation($db,$token,(int)$from_id, true);
                bot('answerCallbackQuery',['callback_query_id'=>$botCallbackId,'text'=>'تعذر إرسال المنتج؛ أُعيد الحجز للمخزون.','show_alert'=>true]);
                exit;
            }
            if (!cr7_free_gift_finalize_redemption($db,$token,(int)$from_id)) {
                error_log('Free gift delivery finalization failed after Telegram accepted message.');
                bot('answerCallbackQuery',['callback_query_id'=>$botCallbackId,'text'=>'تم إرسال بيانات المنتج، لكن تعذر تحديث سجل التسليم. تواصل مع الدعم.','show_alert'=>true]);
                exit;
            }
            bot('answerCallbackQuery',['callback_query_id'=>$botCallbackId,'text'=>'تم التسليم بنجاح.']);
        } catch (Throwable $e) {
            bot('answerCallbackQuery',['callback_query_id'=>$botCallbackId,'text'=>'تعذر إكمال التسليم. تواصل مع الدعم.','show_alert'=>true]);
        }
        exit;
    }
    if ($action === 'close') {
        bot('answerCallbackQuery',['callback_query_id'=>$botCallbackId]);
        cr7_auth_send_main_menu((int)$chat_id,(int)$from_id);
        exit;
    }
}

if ($data !== null && !cr7_auth_is_logged_in($db, (int) $from_id)) {
    bot('answerCallbackQuery', ['callback_query_id' => $update->callback_query->id ?? '', 'text' => __('auth_login_required'), 'show_alert' => true]);
    cr7_auth_send_welcome((int) $chat_id);
    exit;
}
if ($message !== null && $from_id) {
    $incomingText = trim((string) ($text ?? ''));
    if (strpos($incomingText, '/start') === 0) {
        cr7_auth_clear_pending($db, (int) $from_id);
        cr7_auth_clear_codes($db, (int) $from_id);
        if (str_starts_with((string) ($rshq['mode'][$from_id] ?? ''), 'oneclickdz_')) {
            $rshq['mode'][$from_id] = null;
            unset($rshq['oneclickdz_flow'][$from_id]);
            SETJSON($rshq);
        }
    } else {
        $pendingAuth = cr7_auth_get_pending($db, (int) $from_id);
        if ($pendingAuth) {
            $db->commit();
            cr7_auth_handle_message($db, $message, (int) $chat_id, (int) $from_id, $pendingAuth);
            exit;
        }
        if (!cr7_auth_is_logged_in($db, (int) $from_id) && !in_array($incomingText, ['/lang', '/language'], true)) {
            cr7_auth_send_welcome((int) $chat_id);
            exit;
        }
    }
}
// ===== CR7 STORE Flexy (OneClickDZ) =====
if ($data !== null && strpos((string) $data, 'flexy|') === 0) {
    $action = explode('|', (string) $data, 2)[1] ?? 'home';
    $callbackId = (string) ($update->callback_query->id ?? '');
    if (!in_array($action, ['mobile_regular', 'mobile_invoice', 'mobile_offers', 'mobile_international', 'mobile_confirm'], true)
        && !str_starts_with($action, 'mobile_poll|')) {
        bot('answerCallbackQuery', ['callback_query_id' => $callbackId]);
    }
    $historyServices = [
        'history_mobile' => 'mobile',
        'history_internet' => 'internet',
        'history_bill' => 'bill',
        'history_gift' => 'gift',
    ];
    if (isset($historyServices[$action])) {
        $serviceKey = $historyServices[$action];
        $historyRows = oneclickdz_order_history($db, (int) $from_id, $serviceKey, 10);
        $historyText = __('flexy_history_title');
        $historyButtons = [];
        if (empty($historyRows)) {
            $historyText .= "\n\n" . __('flexy_history_empty');
        } else {
            foreach ($historyRows as $historyRow) {
                $historyAmount = $serviceKey === 'gift'
                    ? wallet_format_display_currency((int) ($historyRow['amount_usd_cents'] ?? 0))
                    : (($GLOBALS['ACTIVE_USER_CURRENCY'] ?? 'USD') === 'DZD' && !empty($historyRow['amount_dzd_centimes'])
                        ? oneclickdz_format_dzd_centimes((int) $historyRow['amount_dzd_centimes'])
                        : wallet_format_display_currency((int) ($historyRow['amount_usd_cents'] ?? 0)));
                $rawHistoryStatus = strtoupper((string) $historyRow['status']);
                $historyStatus = $serviceKey === 'gift' ? match ($rawHistoryStatus) {
                    'FULFILLED' => __('flexy_gift_status_fulfilled'),
                    'PARTIALLY_FILLED' => __('flexy_gift_status_partial'),
                    'REFUNDED' => __('flexy_gift_status_refunded'),
                    'HANDLING', 'PENDING', 'PROCESSING' => __('flexy_gift_status_handling'),
                    default => __('flexy_gift_status_unknown'),
                } : (string) $historyRow['status'];
                if ($serviceKey === 'mobile' && in_array($rawHistoryStatus, ['PENDING', 'HANDLING', 'UNKNOWN', 'UNKNOWN_ERROR'], true)) {
                    $historyButtons[] = [[
                        'text' => '🔄 متابعة الشحن',
                        'callback_data' => 'flexy|mobile_poll|' . (string) $historyRow['reference'],
                    ]];
                } elseif ($serviceKey === 'internet' && in_array($rawHistoryStatus, ['PENDING', 'HANDLING', 'QUEUED', 'PROCESSING', 'READY', 'UNKNOWN', 'UNKNOWN_ERROR'], true)) {
                    $historyButtons[] = [[
                        'text' => '🔄 متابعة شحن الإنترنت',
                        'callback_data' => 'flexy|internet_poll|' . (string) $historyRow['reference'],
                    ]];
                }
                $historyText .= "\n\n━━━━━━━━━━━━━━\n"
                    . "🔖 <code>" . htmlspecialchars((string) $historyRow['reference'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>\n"
                    . "📌 " . htmlspecialchars((string) ($historyRow['destination_label'] ?? '—'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n"
                    . "💵 " . htmlspecialchars($historyAmount, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n"
                    . "📊 " . htmlspecialchars($historyStatus, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n"
                    . "🗓 " . htmlspecialchars((string) $historyRow['created_at'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
        }
        bot('EditMessageText', [
            'chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => $historyText, 'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => array_merge($historyButtons, [[['text' => __('flexy_back'), 'callback_data' => 'flexy|home', 'style' => 'danger']]])]),
        ]);
        exit;
    }
    if ($action === 'bill_inquiry') {
        $billRows = [];
        if (oneclickdz_api_key() === '') {
            $inquiryText = __('flexy_bills_pending');
        } else {
            $billStatus = oneclickdz_api_request('GET', '/bills/partners');
            if (empty($billStatus['ok'])) {
                $inquiryText = "⚠️ تعذر التحقق من حالة دفع الفواتير حاليًا. يرجى المحاولة لاحقًا.";
            } else {
                $partners = oneclickdz_bill_partners_from_response($billStatus['data']);
                $activeBillers = oneclickdz_active_bill_partners($partners);
                $known = [
                    'ADE' => '💧 الجزائرية للمياه ADE',
                    'AADL' => '🏠 AADL',
                    'SONELGAZ' => '⚡ سونلغاز',
                    'SEAAL' => '💧 SEAAL',
                    'SEOR' => '💧 SEOR',
                    'SEACO' => '💧 SEACO',
                    'Algérie Télécom' => '📞 اتصالات الجزائر',
                ];
                $available = array_values(array_filter(array_keys($known), static fn($name) => in_array($name, $activeBillers, true)));
                foreach ($available as $partnerName) {
                    $billRows[] = [[
                        'text' => $known[$partnerName],
                        'callback_data' => 'flexy|bill_' . strtolower(str_replace([' ', 'é'], ['', 'e'], $partnerName)),
                    ]];
                }
                $inquiryText = empty($available)
                    ? __('flexy_bills_closed')
                    : "🧾 اختر الجهة التي تريد دفع فاتورتها:\n\nتظهر هنا الجهات التي أكد المزوّد أنها متاحة حاليًا فقط.";
            }
        }
        $billRows[] = [['text' => __('flexy_back'), 'callback_data' => 'flexy|bills', 'style' => 'danger']];
        bot('EditMessageText', [
            'chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => $inquiryText,
            'reply_markup' => json_encode(['inline_keyboard' => $billRows]),
        ]);
        exit;
    }
    if (str_starts_with($action, 'bill_poll|')) {
        $transactionId = substr($action, strlen('bill_poll|'));
        $flow = $rshq['oneclickdz_flow'][(int) $from_id] ?? [];
        if (($flow['step'] ?? '') !== 'bill_discovery_wait'
            || !hash_equals((string) ($flow['transaction_id'] ?? ''), $transactionId)) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => __('flexy_bill_session_expired'), 'show_alert' => true]);
            exit;
        }
        $discovery = null;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $discovery = oneclickdz_bill_transaction($transactionId);
            if (empty($discovery['ok'])) break;
            $state = strtoupper((string) ($discovery['data']['status'] ?? ''));
            if ($state !== 'PENDING' && $state !== 'PROCESSING') break;
            if ($attempt < 2) usleep(1500000);
        }
        if (empty($discovery['ok'])) {
            bot('EditMessageText', [
                'chat_id' => $chat_id, 'message_id' => $message_id,
                'text' => __('flexy_bill_lookup_error'),
                'reply_markup' => json_encode(['inline_keyboard' => [
                    [['text' => __('flexy_bill_refresh_later'), 'callback_data' => 'flexy|bill_poll|' . $transactionId]],
                    [['text' => __('flexy_cancel'), 'callback_data' => 'flexy|bills', 'style' => 'danger']],
                ]]),
            ]);
            exit;
        }
        $state = strtoupper((string) ($discovery['data']['status'] ?? ''));
        if (in_array($state, ['PENDING', 'PROCESSING', 'UNKNOWN'], true)) {
            bot('EditMessageText', [
                'chat_id' => $chat_id, 'message_id' => $message_id,
                'text' => __('flexy_bill_lookup_wait'),
                'reply_markup' => json_encode(['inline_keyboard' => [
                    [['text' => '🔄 تحديث نتيجة الاستعلام', 'callback_data' => 'flexy|bill_poll|' . $transactionId]],
                    [['text' => __('flexy_cancel'), 'callback_data' => 'flexy|bills', 'style' => 'danger']],
                ]]),
            ]);
            exit;
        }
        if ($state === 'FAILED') {
            $errorCode = strtoupper((string) ($discovery['data']['error']['code'] ?? ''));
            $errorText = $errorCode === 'INVALID_ACCOUNT'
                ? __('flexy_bill_invalid_account')
                : ($errorCode === 'BILL_ALREADY_PAID'
                    ? '✅ لا توجد فاتورة مستحقة؛ يبدو أن الفاتورة مدفوعة مسبقًا.'
                    : __('flexy_bill_failed'));
            $rshq['oneclickdz_flow'][$from_id] = ['step' => 'home'];
            SETJSON($rshq);
            bot('EditMessageText', [
                'chat_id' => $chat_id, 'message_id' => $message_id, 'text' => $errorText,
                'reply_markup' => json_encode(['inline_keyboard' => [[['text' => __('flexy_back'), 'callback_data' => 'flexy|bills', 'style' => 'danger']]]]),
            ]);
            exit;
        }
        if ($state !== 'READY') {
            bot('EditMessageText', [
                'chat_id' => $chat_id, 'message_id' => $message_id,
                'text' => __('flexy_bill_not_ready'),
                'reply_markup' => json_encode(['inline_keyboard' => [[['text' => '🔄 تحديث', 'callback_data' => 'flexy|bill_poll|' . $transactionId]]]]),
            ]);
            exit;
        }
        $bills = is_array($discovery['data']['bills'] ?? null) ? $discovery['data']['bills'] : [];
        if (!$bills) {
            $rshq['oneclickdz_flow'][$from_id] = ['step' => 'home'];
            SETJSON($rshq);
            bot('EditMessageText', [
                'chat_id' => $chat_id, 'message_id' => $message_id,
                'text' => __('flexy_bill_no_bills'),
                'reply_markup' => json_encode(['inline_keyboard' => [[['text' => __('flexy_back'), 'callback_data' => 'flexy|bills', 'style' => 'danger']]]]),
            ]);
            exit;
        }
        $validBills = [];
        $billRows = [];
        foreach ($bills as $bill) {
            if (!is_array($bill)) continue;
            try { $quote = oneclickdz_bill_quote($bill); }
            catch (Throwable $e) { continue; }
            $validBills[] = $bill;
            $index = count($validBills) - 1;
            $label = $quote['label'] !== '' ? $quote['label'] : 'فاتورة';
            $billRows[] = [[
                'text' => '🧾 ' . mb_substr($label, 0, 24, 'UTF-8') . ' — ' . cr7_format_oneclickdz_customer_amount((int) $quote['amount_centimes']),
                'callback_data' => 'flexy|bill_select|' . $index,
            ]];
        }
        if (!$validBills) {
            bot('EditMessageText', [
                'chat_id' => $chat_id, 'message_id' => $message_id,
                'text' => __('flexy_bill_bad_response'),
                'reply_markup' => json_encode(['inline_keyboard' => [[['text' => __('flexy_back'), 'callback_data' => 'flexy|bills', 'style' => 'danger']]]]),
            ]);
            exit;
        }
        $flow['step'] = 'bill_choose';
        $flow['bills'] = $validBills;
        $rshq['oneclickdz_flow'][$from_id] = $flow;
        SETJSON($rshq);
        $billRows[] = [['text' => __('flexy_cancel'), 'callback_data' => 'flexy|bills', 'style' => 'danger']];
        bot('EditMessageText', [
            'chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => __('flexy_bill_found'),
            'reply_markup' => json_encode(['inline_keyboard' => $billRows]),
        ]);
        exit;
    }
    if ($action === 'bill_choose_again') {
        $flow = $rshq['oneclickdz_flow'][(int) $from_id] ?? [];
        if (!in_array(($flow['step'] ?? ''), ['bill_quote', 'bill_choose'], true) || empty($flow['bills']) || !is_array($flow['bills'])) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'انتهت جلسة الفواتير. أعد الاستعلام.', 'show_alert' => true]);
            exit;
        }
        $rows = [];
        foreach ($flow['bills'] as $i => $bill) {
            try { $q = oneclickdz_bill_quote($bill); } catch (Throwable $e) { continue; }
            $rows[] = [[
                'text' => '🧾 ' . mb_substr($q['label'], 0, 24, 'UTF-8') . ' — ' . cr7_format_oneclickdz_customer_amount((int) $q['amount_centimes']),
                'callback_data' => 'flexy|bill_select|' . (int) $i,
            ]];
        }
        $flow['step'] = 'bill_choose';
        unset($flow['quote'], $flow['selected_index']);
        $rshq['oneclickdz_flow'][$from_id] = $flow;
        SETJSON($rshq);
        $rows[] = [['text' => __('flexy_cancel'), 'callback_data' => 'flexy|bills', 'style' => 'danger']];
        bot('EditMessageText', [
            'chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => __('flexy_bill_choose_prompt'),
            'reply_markup' => json_encode(['inline_keyboard' => $rows]),
        ]);
        exit;
    }
    if (str_starts_with($action, 'bill_select|')) {
        $index = filter_var(substr($action, strlen('bill_select|')), FILTER_VALIDATE_INT);
        $flow = $rshq['oneclickdz_flow'][(int) $from_id] ?? [];
        if (($flow['step'] ?? '') !== 'bill_choose' || $index === false || !isset($flow['bills'][$index])) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'انتهت جلسة الفاتورة. أعد الاستعلام.', 'show_alert' => true]);
            exit;
        }
        try { $quote = oneclickdz_bill_quote($flow['bills'][$index]); }
        catch (Throwable $e) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'تعذر تسعير الفاتورة. أعد الاستعلام.', 'show_alert' => true]);
            exit;
        }
        $flow['step'] = 'bill_quote';
        $flow['selected_index'] = (int) $index;
        $flow['quote'] = $quote;
        $rshq['oneclickdz_flow'][$from_id] = $flow;
        SETJSON($rshq);
        $quoteText = __('flexy_bill_quote_title') . "\n"
            . "━━━━━━━━━━━━━━\n"
            . "📄 " . __('flexy_bill_invoice_label') . ": <b>" . htmlspecialchars($quote['label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</b>\n";
        if ($quote['period'] !== '') $quoteText .= "📅 " . __('flexy_bill_period') . ": " . htmlspecialchars($quote['period'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n";
        $quoteText .= __('flexy_bill_amount') . ": <b>" . cr7_format_oneclickdz_customer_amount((int) $quote['amount_centimes']) . "</b>\n"
            . __('flexy_bill_service_fee') . ": <b>" . cr7_format_oneclickdz_customer_amount((int) $quote['service_fee_centimes']) . "</b>\n"
            . "━━━━━━━━━━━━━━\n"
            . __('flexy_bill_total') . ": <b>" . cr7_format_oneclickdz_customer_amount((int) $quote['total_centimes']) . "</b>\n"
            . __('flexy_bill_wallet_deduction') . ": <b>" . wallet_format_display_currency($quote['wallet_usd_cents']) . "</b>\n\n"
             . __('flexy_bill_confirm_prompt');
        bot('EditMessageText', [
            'chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => $quoteText, 'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => __('flexy_bill_confirm_button'), 'callback_data' => 'flexy|bill_confirm']],
                [['text' => __('flexy_bill_choose_other'), 'callback_data' => 'flexy|bill_choose_again']],
                [['text' => __('flexy_cancel'), 'callback_data' => 'flexy|bills', 'style' => 'danger']],
            ]]),
        ]);
        exit;
    }
    if (str_starts_with($action, 'bill_payment_poll|')) {
        $transactionId = substr($action, strlen('bill_payment_poll|'));
        $flow = $rshq['oneclickdz_flow'][(int) $from_id] ?? [];
        $billId = (string) ($flow['selected_bill_id'] ?? '');
        if (!in_array(($flow['step'] ?? ''), ['bill_payment_wait', 'bill_payment_unknown', 'bill_payment_success'], true)
            || !hash_equals((string) ($flow['transaction_id'] ?? ''), $transactionId)
            || $billId === '') {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => __('flexy_bill_session_expired'), 'show_alert' => true]);
            exit;
        }
        if (($flow['step'] ?? '') === 'bill_payment_success') {
            $receiptSent = oneclickdz_bill_send_receipt($db, (int) $from_id, (int) $chat_id, $transactionId, $billId);
            $messageText = __('flexy_bill_payment_success');
            $rows = $receiptSent ? [] : [[['text' => __('flexy_bill_receipt_button'), 'callback_data' => 'flexy|bill_receipt|' . $transactionId]]];
            $rows[] = [['text' => __('flexy_back'), 'callback_data' => 'flexy|bills', 'style' => 'danger']];
            bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id, 'text' => $messageText,
                'reply_markup' => json_encode(['inline_keyboard' => $rows])]);
            exit;
        }
        $statusResult = oneclickdz_bill_transaction($transactionId);
        if (empty($statusResult['ok'])) {
            bot('EditMessageText', [
                'chat_id' => $chat_id, 'message_id' => $message_id,
                'text' => __('flexy_bill_payment_unknown'),
                'reply_markup' => json_encode(['inline_keyboard' => [
                    [['text' => __('flexy_bill_payment_refresh'), 'callback_data' => 'flexy|bill_payment_poll|' . $transactionId]],
                    [['text' => __('flexy_back'), 'callback_data' => 'flexy|bills', 'style' => 'danger']],
                ]]),
            ]);
            exit;
        }
        $providerState = strtoupper((string) ($statusResult['data']['status'] ?? 'UNKNOWN'));
        $providerState = oneclickdz_bill_normalize_payment_status($providerState);
        if (in_array($providerState, ['PENDING', 'PROCESSING', 'UNKNOWN'], true)) {
            for ($attempt = 0; $attempt < 2; $attempt++) {
                usleep(1500000);
                $statusResult = oneclickdz_bill_transaction($transactionId);
                if (empty($statusResult['ok'])) break;
                $providerState = strtoupper((string) ($statusResult['data']['status'] ?? 'UNKNOWN'));
                if (!in_array($providerState, ['PENDING', 'PROCESSING', 'UNKNOWN'], true)) break;
            }
        }
        $providerState = oneclickdz_bill_normalize_payment_status($providerState);
        try {
            $paymentResult = oneclickdz_bill_apply_provider_state($db, (int) $from_id, (int) $chat_id, $transactionId, $billId, $providerState);
        } catch (Throwable $e) {
            error_log('OneClickDZ bill settlement failed: ' . get_class($e));
            bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id, 'text' => __('flexy_bill_payment_unknown')]);
            exit;
        }
        if ($paymentResult['status'] === 'SUCCESS') {
            $flow['step'] = 'bill_payment_success';
            $messageText = __('flexy_bill_payment_success');
            $rows = $paymentResult['receipt_sent'] ? [] : [[['text' => __('flexy_bill_receipt_button'), 'callback_data' => 'flexy|bill_receipt|' . $transactionId]]];
        } elseif ($paymentResult['status'] === 'REFUNDED') {
            $flow['step'] = 'bill_payment_refunded';
            $messageText = __('flexy_bill_payment_refunded');
            $rows = [];
        } else {
            $flow['step'] = 'bill_payment_unknown';
            $messageText = $providerState === 'PROCESSING' ? __('flexy_bill_payment_processing') : __('flexy_bill_payment_unknown');
            $rows = [[['text' => __('flexy_bill_payment_refresh'), 'callback_data' => 'flexy|bill_payment_poll|' . $transactionId]]];
        }
        $rshq['oneclickdz_flow'][$from_id] = $flow;
        SETJSON($rshq);
        $rows[] = [['text' => __('flexy_back'), 'callback_data' => 'flexy|bills', 'style' => 'danger']];
        bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id, 'text' => $messageText,
            'reply_markup' => json_encode(['inline_keyboard' => $rows])]);
        exit;
    }
    if (str_starts_with($action, 'bill_receipt|')) {
        $transactionId = substr($action, strlen('bill_receipt|'));
        $flow = $rshq['oneclickdz_flow'][(int) $from_id] ?? [];
        $billId = (string) ($flow['selected_bill_id'] ?? '');
        if (!hash_equals((string) ($flow['transaction_id'] ?? ''), $transactionId) || $billId === '') {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => __('flexy_bill_session_expired'), 'show_alert' => true]);
            exit;
        }
        if (!oneclickdz_bill_send_receipt($db, (int) $from_id, (int) $chat_id, $transactionId, $billId)) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => __('flexy_bill_payment_receipt_missing'), 'show_alert' => true]);
            exit;
        }
        bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => __('flexy_bill_payment_success')]);
        exit;
    }
    if ($action === 'bill_confirm') {
        $flow = $rshq['oneclickdz_flow'][(int) $from_id] ?? [];
        if (($flow['step'] ?? '') !== 'bill_quote' || !is_array($flow['quote'] ?? null)) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => __('flexy_bill_quote_expired'), 'show_alert' => true]);
            exit;
        }
        if (!defined('ONECLICKDZ_ORDERS_ENABLED') || (string) ONECLICKDZ_ORDERS_ENABLED !== '1') {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => __('flexy_bill_payment_disabled'), 'show_alert' => true]);
            exit;
        }
        if (oneclickdz_api_environment() !== 'SANDBOX') {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => __('flexy_bill_payment_environment'), 'show_alert' => true]);
            exit;
        }
        try {
            oneclickdz_bill_quote_record(
                $db, (int) $from_id, (string) ($flow['partner'] ?? ''),
                (string) ($flow['transaction_id'] ?? ''), (string) ($flow['discovery_ref'] ?? ''),
                $flow['quote']
            );
            $billId = (string) ($flow['quote']['bill_id'] ?? '');
            $begin = oneclickdz_bill_payment_begin($db, (int) $from_id, (string) $flow['transaction_id'], $billId);
        } catch (DomainException $e) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => __('flexy_bill_payment_balance_low'), 'show_alert' => true]);
            exit;
        } catch (Throwable $e) {
            error_log('OneClickDZ bill payment reservation failed: ' . get_class($e));
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'تعذر بدء الدفع بأمان. لم يتم إرسال طلب إلى المزوّد.', 'show_alert' => true]);
            exit;
        }
        $flow['selected_bill_id'] = $billId;
        $flow['payment_ref'] = (string) ($begin['payment_ref'] ?? '');
        $flow['step'] = 'bill_payment_wait';
        $rshq['oneclickdz_flow'][$from_id] = $flow;
        SETJSON($rshq);
        if (empty($begin['started'])) {
            $existingStatus = strtoupper((string) ($begin['status'] ?? 'UNKNOWN'));
            if ($existingStatus === 'SUCCESS') {
                $flow['step'] = 'bill_payment_success';
                $rshq['oneclickdz_flow'][$from_id] = $flow;
                SETJSON($rshq);
                $receiptSent = oneclickdz_bill_send_receipt($db, (int) $from_id, (int) $chat_id, (string) $flow['transaction_id'], $billId);
                $messageText = __('flexy_bill_payment_success');
                $rows = $receiptSent ? [] : [[['text' => __('flexy_bill_receipt_button'), 'callback_data' => 'flexy|bill_receipt|' . $flow['transaction_id']]]];
            } elseif ($existingStatus === 'REFUNDED') {
                $flow['step'] = 'bill_payment_refunded';
                $rshq['oneclickdz_flow'][$from_id] = $flow;
                SETJSON($rshq);
                $messageText = __('flexy_bill_payment_refunded');
                $rows = [];
            } else {
                $messageText = __('flexy_bill_payment_already_started');
                $rows = [[['text' => __('flexy_bill_payment_refresh'), 'callback_data' => 'flexy|bill_payment_poll|' . $flow['transaction_id']]]];
            }
            $rows[] = [['text' => __('flexy_back'), 'callback_data' => 'flexy|bills', 'style' => 'danger']];
            bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id, 'text' => $messageText,
                'reply_markup' => json_encode(['inline_keyboard' => $rows])]);
            exit;
        }
        bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => __('flexy_bill_payment_start')]);
        $payResponse = oneclickdz_bill_pay((string) $flow['transaction_id'], $billId, (string) $begin['payment_ref']);
        $statusResult = oneclickdz_bill_transaction((string) $flow['transaction_id']);
        $providerState = !empty($statusResult['ok'])
            ? strtoupper((string) ($statusResult['data']['status'] ?? 'UNKNOWN'))
            : (!empty($payResponse['ok']) ? strtoupper((string) ($payResponse['data']['status'] ?? 'PROCESSING')) : 'UNKNOWN');
        for ($attempt = 0; $attempt < 2 && in_array($providerState, ['PENDING', 'PROCESSING', 'UNKNOWN'], true); $attempt++) {
            usleep(1500000);
            $statusResult = oneclickdz_bill_transaction((string) $flow['transaction_id']);
            if (empty($statusResult['ok'])) break;
            $providerState = strtoupper((string) ($statusResult['data']['status'] ?? 'UNKNOWN'));
        }
        // READY is not a definitive payment failure. Keep the reservation until
        // the provider reports an explicit FAILED or REFUNDED state.
        $providerState = oneclickdz_bill_normalize_payment_status($providerState);
        try {
            $paymentResult = oneclickdz_bill_apply_provider_state($db, (int) $from_id, (int) $chat_id,
                (string) $flow['transaction_id'], $billId, $providerState);
        } catch (Throwable $e) {
            error_log('OneClickDZ bill payment result persistence failed: ' . get_class($e));
            $paymentResult = ['status' => 'UNKNOWN', 'receipt_sent' => false];
        }
        if ($paymentResult['status'] === 'SUCCESS') {
            $flow['step'] = 'bill_payment_success';
            $messageText = __('flexy_bill_payment_success');
            $rows = $paymentResult['receipt_sent'] ? [] : [[['text' => __('flexy_bill_receipt_button'), 'callback_data' => 'flexy|bill_receipt|' . $flow['transaction_id']]]];
        } elseif ($paymentResult['status'] === 'REFUNDED') {
            $flow['step'] = 'bill_payment_refunded';
            $messageText = __('flexy_bill_payment_refunded');
            $rows = [];
        } else {
            $flow['step'] = 'bill_payment_unknown';
            $messageText = $providerState === 'PROCESSING' ? __('flexy_bill_payment_processing') : __('flexy_bill_payment_unknown');
            $rows = [[['text' => __('flexy_bill_payment_refresh'), 'callback_data' => 'flexy|bill_payment_poll|' . $flow['transaction_id']]]];
        }
        $rshq['oneclickdz_flow'][$from_id] = $flow;
        SETJSON($rshq);
        $rows[] = [['text' => __('flexy_back'), 'callback_data' => 'flexy|bills', 'style' => 'danger']];
        bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id, 'text' => $messageText,
            'reply_markup' => json_encode(['inline_keyboard' => $rows])]);
        exit;
    }
    $billPartnerActions = [
        'bill_sonelgaz' => 'SONELGAZ',
        'bill_seaal' => 'SEAAL',
        'bill_ade' => 'ADE',
        'bill_seor' => 'SEOR',
        'bill_seaco' => 'SEACO',
        'bill_aadl' => 'AADL',
        'bill_algerietelecom' => 'Algérie Télécom',
    ];
    if (isset($billPartnerActions[$action])) {
        if (oneclickdz_api_key() === '') {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => __('flexy_bills_pending'), 'show_alert' => true]);
            exit;
        }
        $status = oneclickdz_api_request('GET', '/bills/partners');
        $partners = !empty($status['ok']) ? oneclickdz_bill_partners_from_response($status['data']) : [];
        if (!in_array($billPartnerActions[$action], oneclickdz_active_bill_partners($partners), true)) {
            bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id, 'text' => __('flexy_bills_closed')]);
            exit;
        }
        $partner = $billPartnerActions[$action];
        $fields = oneclickdz_bill_input_schema($partner);
        $rshq['oneclickdz_flow'][(int) $from_id] = [
            'step' => 'bill_input', 'partner' => $partner, 'fields' => $fields, 'index' => 0, 'account' => [],
        ];
        $rshq['mode'][(int) $from_id] = 'oneclickdz_bill_input';
        SETJSON($rshq);
        $first = $fields[0];
        bot('EditMessageText', [
            'chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => "🧾 <b>" . htmlspecialchars($partner, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</b>\n\n"
                . (oneclickdz_bill_qr_supported($partner)
                    ? "📷 يمكنك إرسال صورة واضحة لرمز QR الخاص بالفاتورة الآن، أو إدخال البيانات يدويًا أدناه.\n\n"
                    : "⌨️ هذه الجهة تستخدم الإدخال اليدوي.\n\n")
                . __('flexy_bill_enter_field', ['field' => __('flexy_bill_field_' . $first['key'])]),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [[['text' => __('flexy_cancel'), 'callback_data' => 'flexy|bills', 'style' => 'danger']]]]),
        ]);
        exit;
    }
    $trackServices = [
        'track_mobile' => 'mobile',
        'track_internet' => 'internet',
    ];
    if (isset($trackServices[$action])) {
        $serviceKey = $trackServices[$action];
        $rshq['mode'][(int) $from_id] = 'oneclickdz_track_' . $serviceKey;
        $rshq['oneclickdz_flow'][(int) $from_id] = ['step' => 'track_reference', 'service' => $serviceKey];
        SETJSON($rshq);
        bot('EditMessageText', [
            'chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => __('flexy_track_prompt'),
            'reply_markup' => json_encode(['inline_keyboard' => [[['text' => __('flexy_cancel'), 'callback_data' => 'flexy|home', 'style' => 'danger']]]]),
        ]);
        exit;
    }
    if ($action === 'home') {
        $rshq['mode'][(int) $from_id] = null;
        $rshq['oneclickdz_flow'][(int) $from_id] = ['step' => 'home'];
        SETJSON($rshq);
        bot('EditMessageText', [
            'chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => __('flexy_title') . "\n\n" . __('flexy_choose'),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => __('flexy_mobile'), 'callback_data' => 'flexy|mobile']],
                [['text' => __('flexy_internet'), 'callback_data' => 'flexy|internet']],
                [['text' => __('flexy_gifts'), 'callback_data' => 'flexy|gifts']],
                [['text' => __('flexy_bills'), 'callback_data' => 'flexy|bills']],
                [['text' => __('flexy_back'), 'callback_data' => 'tobot', 'style' => 'danger']],
            ]]),
        ]);
        exit;
    }
    if ($action === 'mobile') {
        $rshq['mode'][(int) $from_id] = 'oneclickdz_mobile_phone';
        $rshq['oneclickdz_flow'][(int) $from_id] = ['step' => 'mobile_phone'];
        SETJSON($rshq);
        bot('EditMessageText', [
            'chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => __('flexy_mobile_prompt'),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => __('flexy_cancel'), 'callback_data' => 'flexy|home', 'style' => 'danger']],
                [['text' => __('flexy_track_mobile'), 'callback_data' => 'flexy|track_mobile']],
                [['text' => __('flexy_history_mobile'), 'callback_data' => 'flexy|history_mobile']],
            ]]),
        ]);
        exit;
    }

    if ($action === 'gifts') {
        if (oneclickdz_api_key() === '') {
            bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id,
                'text' => __('flexy_gifts_pending'),
                'reply_markup' => json_encode(['inline_keyboard' => [[['text' => __('flexy_back'), 'callback_data' => 'flexy|home', 'style' => 'danger']]]])]);
            exit;
        }
        $catalog = oneclickdz_gift_catalog();
        $categories = !empty($catalog['ok']) ? oneclickdz_gift_catalog_categories($catalog['data']) : [];
        if (!$categories) {
            bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id,
                'text' => __('flexy_gift_catalog_unavailable'),
                'reply_markup' => json_encode(['inline_keyboard' => [
                    [['text' => __('flexy_history_gift'), 'callback_data' => 'flexy|history_gift']],
                    [['text' => __('flexy_back'), 'callback_data' => 'flexy|home', 'style' => 'danger']],
                ]])]);
            exit;
        }
        $rshq['oneclickdz_flow'][$from_id] = ['step' => 'gift_categories', 'categories' => $categories];
        SETJSON($rshq);
        $rows = [];
        foreach (array_slice($categories, 0, 40, true) as $index => $category) {
            $count = count($category['products']);
            $rows[] = [['text' => mb_substr((string) $category['title'], 0, 55, 'UTF-8') . ' (' . $count . ')',
                'callback_data' => 'flexy|gift_category|' . (int) $index]];
        }
        $rows[] = [['text' => __('flexy_history_gift'), 'callback_data' => 'flexy|history_gift']];
        $rows[] = [['text' => __('flexy_back'), 'callback_data' => 'flexy|home', 'style' => 'danger']];
        bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => __('flexy_gift_choose_category'), 'reply_markup' => json_encode(['inline_keyboard' => $rows])]);
        exit;
    }
    $giftActionParts = explode('|', $action);
    if (($giftActionParts[0] ?? '') === 'gift_category') {
        $index = $giftActionParts[1] ?? '';
        $flow = $rshq['oneclickdz_flow'][$from_id] ?? [];
        if (!ctype_digit((string) $index) || !isset($flow['categories'][(int) $index])) {
            bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id, 'text' => __('flexy_gift_session_expired')]);
            exit;
        }
        $category = $flow['categories'][(int) $index];
        $products = [];
        foreach ($category['products'] as $product) {
            if (!is_array($product) || empty($product['id']) || empty($product['title'])) continue;
            if (array_key_exists('enabled', $product) && !in_array($product['enabled'], [true, 1, '1', 'true', 'TRUE'], true)) continue;
            $products[] = $product;
        }
        $flow['step'] = 'gift_products';
        $flow['category_index'] = (int) $index;
        $flow['category_title'] = (string) $category['title'];
        $flow['products'] = $products;
        $rshq['oneclickdz_flow'][$from_id] = $flow;
        SETJSON($rshq);
        $rows = [];
        foreach (array_slice($products, 0, 50, true) as $productIndex => $product) {
            $label = (string) $product['title'];
            if (!empty($product['region'])) $label .= ' · ' . (string) $product['region'];
            $rows[] = [['text' => mb_substr($label, 0, 60, 'UTF-8'), 'callback_data' => 'flexy|gift_product|' . (int) $productIndex]];
        }
        $rows[] = [['text' => __('flexy_back'), 'callback_data' => 'flexy|gifts', 'style' => 'danger']];
        bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => '🎁 ' . htmlspecialchars((string) $category['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n\n" . __('flexy_gift_choose_product'),
            'parse_mode' => 'HTML', 'reply_markup' => json_encode(['inline_keyboard' => $rows])]);
        exit;
    }
    if (($giftActionParts[0] ?? '') === 'gift_product') {
        $index = $giftActionParts[1] ?? '';
        $flow = $rshq['oneclickdz_flow'][$from_id] ?? [];
        if (!ctype_digit((string) $index) || !isset($flow['products'][(int) $index])) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => __('flexy_gift_session_expired'), 'show_alert' => true]);
            exit;
        }
        $product = $flow['products'][(int) $index];
        $details = oneclickdz_gift_check_product((string) $product['id']);
        $types = !empty($details['ok']) ? oneclickdz_gift_product_types($details['data']) : [];
        if (!$types) {
            bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id, 'text' => __('flexy_gift_unavailable')]);
            exit;
        }
        $flow['step'] = 'gift_types';
        $flow['product_index'] = (int) $index;
        $flow['selected_product'] = $product;
        $flow['types'] = $types;
        $rshq['oneclickdz_flow'][$from_id] = $flow;
        SETJSON($rshq);
        $rows = [];
        foreach (array_slice($types, 0, 30, true) as $typeIndex => $giftType) {
            $price = oneclickdz_gift_customer_price_from_db($db, $giftType['price']);
            $label = (string) ($giftType['name'] ?? $giftType['id']);
            $rows[] = [['text' => mb_substr($label, 0, 35, 'UTF-8') . ' · ' . wallet_format_display_currency($price)
                . ' · ' . __('flexy_gift_stock') . ': ' . (int) $giftType['quantity'],
                'callback_data' => 'flexy|gift_type|' . (int) $typeIndex]];
        }
        $rows[] = [['text' => __('flexy_back'), 'callback_data' => 'flexy|gift_category|' . (int) ($flow['category_index'] ?? 0), 'style' => 'danger']];
        bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => '🎁 ' . htmlspecialchars((string) $product['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n\n" . __('flexy_gift_choose_type'),
            'parse_mode' => 'HTML', 'reply_markup' => json_encode(['inline_keyboard' => $rows])]);
        exit;
    }
    if (($giftActionParts[0] ?? '') === 'gift_type') {
        $index = $giftActionParts[1] ?? '';
        $flow = $rshq['oneclickdz_flow'][$from_id] ?? [];
        if (!ctype_digit((string) $index) || !isset($flow['types'][(int) $index])) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => __('flexy_gift_session_expired'), 'show_alert' => true]);
            exit;
        }
        $flow['selected_type'] = $flow['types'][(int) $index];
        $flow['step'] = 'gift_quantity';
        $rshq['oneclickdz_flow'][$from_id] = $flow;
        SETJSON($rshq);
        $stock = min(10, (int) $flow['selected_type']['quantity']);
        $rows = [];
        foreach ([1, 2, 3, 5, 10] as $quantity) {
            if ($quantity <= $stock) $rows[] = [['text' => (string) $quantity, 'callback_data' => 'flexy|gift_qty|' . $quantity]];
        }
        $rows[] = [['text' => __('flexy_back'), 'callback_data' => 'flexy|gift_product|' . (int) ($flow['product_index'] ?? 0), 'style' => 'danger']];
        bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => __('flexy_gift_choose_quantity'), 'reply_markup' => json_encode(['inline_keyboard' => $rows])]);
        exit;
    }
    if (($giftActionParts[0] ?? '') === 'gift_qty') {
        $quantity = $giftActionParts[1] ?? '';
        $flow = $rshq['oneclickdz_flow'][$from_id] ?? [];
        $type = $flow['selected_type'] ?? [];
        if (!ctype_digit((string) $quantity) || (int) $quantity < 1 || (int) $quantity > 10
            || (int) $quantity > (int) ($type['quantity'] ?? 0)) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => __('flexy_gift_quantity_invalid'), 'show_alert' => true]);
            exit;
        }
        $unitPrice = oneclickdz_gift_customer_price_from_db($db, $type['price']);
        $flow['quantity'] = (int) $quantity;
        $flow['unit_price_usd_cents'] = $unitPrice;
        $flow['step'] = 'gift_confirm';
        $rshq['oneclickdz_flow'][$from_id] = $flow;
        SETJSON($rshq);
        $productTitle = htmlspecialchars((string) ($flow['selected_product']['title'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $typeName = htmlspecialchars((string) ($type['name'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $total = $unitPrice * (int) $quantity;
        $preview = __('flexy_gift_preview', [
            'product' => $productTitle, 'type' => $typeName, 'quantity' => (int) $quantity,
            'price' => wallet_format_display_currency($total), 'balance' => wallet_format_display_currency(wallet_balance($db, (int) $from_id)),
        ]);
        bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => $preview,
            'parse_mode' => 'HTML', 'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => __('flexy_gift_confirm_button'), 'callback_data' => 'flexy|gift_confirm']],
                [['text' => __('flexy_cancel'), 'callback_data' => 'flexy|gifts', 'style' => 'danger']],
            ]])]);
        exit;
    }


    if ($action === 'gift_confirm') {
        // Acknowledge immediately: all provider lookups below may take several seconds.
        bot('answerCallbackQuery', ['callback_query_id' => $callbackId]);
        bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => '⏳ جارٍ التحقق من توفر البطاقة ورصيد المزوّد. لم يتم خصم رصيدك بعد.']);
        $flow = $rshq['oneclickdz_flow'][$from_id] ?? [];
        if (($flow['step'] ?? '') !== 'gift_confirm' || empty($flow['selected_product']) || empty($flow['selected_type'])) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => __('flexy_gift_session_expired'), 'show_alert' => true]);
            exit;
        }
        if (!defined('ONECLICKDZ_ORDERS_ENABLED') || (string) ONECLICKDZ_ORDERS_ENABLED !== '1'
            || oneclickdz_api_environment() !== 'SANDBOX') {
            bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id, 'text' => __('flexy_gift_orders_disabled')]);
            exit;
        }
        // Explicitly isolated demo path: no catalog refresh, balance check, or supplier order call.
        // It is opt-in per environment and can only run after the live key validates as SANDBOX above.
        if (defined('ONECLICKDZ_GIFT_SIMULATION_ENABLED') && (string) ONECLICKDZ_GIFT_SIMULATION_ENABLED === '1'
            && strtoupper(trim((string) ONECLICKDZ_EXPECT_ENV)) === 'SANDBOX') {
            $product = $flow['selected_product'];
            $selectedType = $flow['selected_type'];
            $quantity = (int) ($flow['quantity'] ?? 0);
            $unitPrice = (int) ($flow['unit_price_usd_cents'] ?? 0);
            if ($quantity < 1 || $quantity > 10 || $unitPrice <= 0
                || empty($product['id']) || empty($selectedType['id'])) {
                bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id,
                    'text' => 'تعذر بدء محاكاة الطلب: بيانات البطاقة غير صالحة. لم يتم خصم رصيدك.']);
                exit;
            }
            $reference = oneclickdz_new_reference('CR7GIFT');
            $demoCode = 'DEMO-' . strtoupper(bin2hex(random_bytes(6)));
            try {
                $supplierUnitDzdCentimes = oneclickdz_bill_amount_centimes((string) ($selectedType['price'] ?? '0'));
                oneclickdz_gift_order_begin($db, (int) $from_id, $reference, (string) $product['id'],
                    (string) $selectedType['id'], (string) ($product['title'] ?? 'Gift card'),
                    (string) ($selectedType['name'] ?? ''), $supplierUnitDzdCentimes, $unitPrice, $quantity);
            } catch (Throwable $e) {
                error_log('OneClickDZ gift simulation reservation failed: ' . get_class($e) . ': ' . substr($e->getMessage(), 0, 180) . ' [uid=' . (int) $from_id . ', qty=' . $quantity . ', usd_cents=' . $unitPrice . ', supplier_dzd_cents=' . (int) ($supplierUnitDzdCentimes ?? 0) . ', product_id_len=' . strlen((string) ($product['id'] ?? '')) . ', product_id_valid=' . (int) (bool) preg_match('/^[a-zA-Z0-9_-]{1,100}$/', (string) ($product['id'] ?? '')) . ', type_id_len=' . strlen((string) ($selectedType['id'] ?? '')) . ', type_id_valid=' . (int) (bool) preg_match('/^[a-zA-Z0-9_-]{1,100}$/', (string) ($selectedType['id'] ?? '')) . ']');
                bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id,
                    'text' => __('flexy_gift_wallet_failed')]);
                exit;
            }
            $simulationStatus = (string) ONECLICKDZ_GIFT_SIMULATION_STATUS;
            if (!in_array($simulationStatus, ['FULFILLED', 'PARTIALLY_FILLED', 'REFUNDED'], true)) $simulationStatus = 'FULFILLED';
            $simulationFulfilledQuantity = (int) ONECLICKDZ_GIFT_SIMULATION_FULFILLED_QUANTITY;
            if ($simulationStatus === 'FULFILLED') $simulationFulfilledQuantity = $quantity;
            elseif ($simulationStatus === 'REFUNDED') $simulationFulfilledQuantity = 0;
            else $simulationFulfilledQuantity = max(0, min($quantity - 1, $simulationFulfilledQuantity));
            if ($simulationStatus === 'PARTIALLY_FILLED' && $simulationFulfilledQuantity === 0) {
                $simulationStatus = 'REFUNDED';
            }
            try {
                $settled = oneclickdz_gift_order_settle($db, (int) $from_id, $reference, $simulationStatus, $simulationFulfilledQuantity);
            } catch (Throwable $e) {
                error_log('OneClickDZ gift simulation settlement failed: ' . get_class($e));
                try { oneclickdz_gift_order_mark_unknown($db, (int) $from_id, $reference); } catch (Throwable $ignored) {}
                bot('sendMessage', ['chat_id' => $chat_id,
                    'text' => __('flexy_gift_pending_review') . "\n" . __('flexy_gift_reference') . ': <code>'
                        . htmlspecialchars($reference, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code>', 'parse_mode' => 'HTML']);
                exit;
            }
            $flow['step'] = 'gift_pending';
            $flow['reference'] = $reference;
            $rshq['oneclickdz_flow'][$from_id] = $flow;
            SETJSON($rshq);
            bot('sendMessage', ['chat_id' => $chat_id,
                'text' => "🧪 <b>" . ($simulationStatus === 'REFUNDED' ? 'اكتمل اختبار فشل التسليم واسترجاع المبلغ' : ($simulationStatus === 'PARTIALLY_FILLED' ? 'اكتمل اختبار التسليم الجزئي واسترجاع المتبقي' : 'اكتمل اختبار شراء البطاقة بنجاح')) . "</b>\n\n"
                    . "<b>هذا طلب محاكاة فقط؛ لم يتم الاتصال بمزوّد البطاقات ولم يتم إنشاء بطاقة حقيقية.</b>\n"
                    . 'المنتج: ' . htmlspecialchars((string) ($product['title'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n"
                    . 'الخيار: ' . htmlspecialchars((string) ($selectedType['name'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n"
                    . 'الكمية المطلوبة: ' . $quantity . "\n"
                    . 'الكمية المسلّمة في المحاكاة: ' . (int) ($settled['fulfilled_quantity'] ?? $simulationFulfilledQuantity) . "\n"
                    . 'المبلغ المختبر: ' . wallet_format_display_currency($unitPrice * $quantity) . "\n"
                    . ($simulationStatus === 'FULFILLED' ? 'رمز تجريبي غير صالح للاستخدام: <code>' . $demoCode . '</code>' . "\n" : ($simulationStatus === 'PARTIALLY_FILLED' ? 'الحالة: تمت محاكاة تسليم جزء من الكمية وإرجاع ثمن الكمية غير المسلّمة.' . "\n" : 'الحالة: تم رفض التسليم في المحاكاة وإرجاع المبلغ إلى محفظتك.' . "\n"))
                    . __('flexy_gift_reference') . ': <code>' . htmlspecialchars($reference, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code>'
                    . ((int) ($settled['refund_usd_cents'] ?? 0) > 0 ? "\n" . __('flexy_gift_refund') . ': <b>' . wallet_format_display_currency((int) $settled['refund_usd_cents']) . '</b>' : ''),
                'parse_mode' => 'HTML']);
            exit;
        }

        $product = $flow['selected_product'];
        $selectedType = $flow['selected_type'];
        $quantity = (int) ($flow['quantity'] ?? 0);
        $productCheck = oneclickdz_gift_check_product((string) ($product['id'] ?? ''));
        $currentTypes = !empty($productCheck['ok']) ? oneclickdz_gift_product_types($productCheck['data']) : [];
        $currentType = null;
        foreach ($currentTypes as $candidate) {
            if ((string) ($candidate['id'] ?? '') === (string) ($selectedType['id'] ?? '')) { $currentType = $candidate; break; }
        }
        if (!$currentType || (int) ($currentType['quantity'] ?? 0) < $quantity) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => __('flexy_gift_unavailable'), 'show_alert' => true]);
            exit;
        }
        $currentUnitPrice = oneclickdz_gift_customer_price_from_db($db, $currentType['price']);
        if ((string) $currentType['price'] !== (string) $selectedType['price']
            || $currentUnitPrice !== (int) ($flow['unit_price_usd_cents'] ?? 0)) {
            $flow['selected_type'] = $currentType;
            $flow['unit_price_usd_cents'] = $currentUnitPrice;
            $rshq['oneclickdz_flow'][$from_id] = $flow;
            SETJSON($rshq);
            $newPricePreview = __('flexy_gift_new_price_preview', [
                'product' => htmlspecialchars((string) $product['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                'type' => htmlspecialchars((string) ($currentType['name'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                'quantity' => $quantity, 'price' => wallet_format_display_currency($currentUnitPrice * $quantity),
            ]);
            bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id,
                'text' => $newPricePreview,
                'parse_mode' => 'HTML', 'reply_markup' => json_encode(['inline_keyboard' => [
                    [['text' => __('flexy_gift_confirm_new_price'), 'callback_data' => 'flexy|gift_confirm']],
                    [['text' => __('flexy_cancel'), 'callback_data' => 'flexy|gifts', 'style' => 'danger']],
                ]])]);
            exit;
        }
        // Verify supplier funds before reserving or debiting the customer's wallet.
        $supplierBalance = oneclickdz_account_balance_centimes();
        if (empty($supplierBalance['ok'])) {
            error_log('OneClickDZ gift balance check failed: ' . (string) ($supplierBalance['error_code'] ?? 'BALANCE_CHECK_FAILED')
                . (!empty($supplierBalance['request_id']) ? ' request=' . $supplierBalance['request_id'] : ''));
            bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id, 'text' => 'تعذر التحقق من رصيد المزوّد حالياً. لم يتم خصم رصيدك، حاول لاحقاً.']);
            exit;
        }
        $requiredSupplierCentimes = oneclickdz_bill_amount_centimes((string) $currentType['price']) * $quantity;
        if ((int) $supplierBalance['balance_dzd_centimes'] < $requiredSupplierCentimes) {
            bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id, 'text' => 'رصيد المزوّد غير كافٍ حالياً. لم يتم خصم رصيدك.']);
            exit;
        }
        $reference = oneclickdz_new_reference('CR7GIFT');
        $flow['step'] = 'gift_submitting';
        $flow['reference'] = $reference;
        $rshq['oneclickdz_flow'][$from_id] = $flow;
        SETJSON($rshq);
        try {
            $supplierUnitDzdCentimes = oneclickdz_bill_amount_centimes((string) $currentType['price']);
            oneclickdz_gift_order_begin($db, (int) $from_id, $reference, (string) $product['id'],
                (string) $currentType['id'], (string) $product['title'], (string) ($currentType['name'] ?? ''),
                $supplierUnitDzdCentimes, $currentUnitPrice, $quantity);
        } catch (Throwable $e) {
            $flow['step'] = 'gift_confirm';
            $rshq['oneclickdz_flow'][$from_id] = $flow;
            SETJSON($rshq);
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => __('flexy_gift_wallet_failed')]);
            exit;
        }
        $place = oneclickdz_gift_place_order((string) $product['id'], (string) $currentType['id'], $quantity);
        if (empty($place['ok'])) {
            $httpStatus = (int) ($place['http_status'] ?? 0);
            if (!empty($place['error_code']) && $httpStatus >= 400 && $httpStatus < 500) {
                oneclickdz_gift_order_settle($db, (int) $from_id, $reference, 'REFUNDED', 0);
                $resultText = __('flexy_gift_provider_rejected');
            } else {
                oneclickdz_gift_order_mark_unknown($db, (int) $from_id, $reference);
                $resultText = __('flexy_gift_pending_review');
            }
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => $resultText . "\n" . __('flexy_gift_reference') . ': <code>' . htmlspecialchars($reference, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code>',
                'parse_mode' => 'HTML']);
            exit;
        }
        $providerOrderId = (string) ($place['data']['orderId'] ?? '');
        if ($providerOrderId === '') {
            oneclickdz_gift_order_mark_unknown($db, (int) $from_id, $reference);
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => __('flexy_gift_pending_review') . "\n" . __('flexy_gift_reference') . ': <code>' . htmlspecialchars($reference, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code>', 'parse_mode' => 'HTML']);
            exit;
        }
        oneclickdz_gift_order_set_provider($db, (int) $from_id, $reference, $providerOrderId, 'HANDLING');
        $checkOrder = oneclickdz_gift_check_order($providerOrderId);
        $providerStatus = !empty($checkOrder['ok']) ? strtoupper((string) ($checkOrder['data']['status'] ?? 'HANDLING')) : 'HANDLING';
        if (!in_array($providerStatus, ['HANDLING', 'FULFILLED', 'PARTIALLY_FILLED', 'REFUNDED'], true)) $providerStatus = 'HANDLING';
        $fulfilledQuantity = (int) ($checkOrder['data']['fulfilled_quantity'] ?? ($providerStatus === 'FULFILLED' ? $quantity : 0));
        $settled = oneclickdz_gift_order_settle($db, (int) $from_id, $reference, $providerStatus, $fulfilledQuantity);
        $providerStatus = (string) $settled['status'];
        $cards = $checkOrder['data']['cards'] ?? [];
        if (is_array($cards) && in_array($providerStatus, ['FULFILLED', 'PARTIALLY_FILLED'], true)) {
            foreach ($cards as $card) {
                $value = is_array($card) ? (string) ($card['value'] ?? '') : '';
                $serial = is_array($card) ? oneclickdz_gift_card_dedupe_key($card) : null;
                if ($value === '' || $serial === null || oneclickdz_gift_card_was_delivered($db, (int) $from_id, $reference, $serial)) continue;
                $sent = bot('sendMessage', ['chat_id' => $chat_id,
                    'text' => __('flexy_gift_code_message', ['product' => htmlspecialchars((string) $product['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), 'code' => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')]),
                    'parse_mode' => 'HTML']);
                if (is_object($sent) && !empty($sent->ok)) oneclickdz_gift_card_mark_delivered($db, (int) $from_id, $reference, $serial);
            }
        }
        $flow['step'] = 'gift_pending';
        $rshq['oneclickdz_flow'][$from_id] = $flow;
        SETJSON($rshq);
        $statusText = $providerStatus === 'FULFILLED' ? __('flexy_gift_fulfilled')
            : ($providerStatus === 'PARTIALLY_FILLED' ? __('flexy_gift_partial') : ($providerStatus === 'REFUNDED' ? __('flexy_gift_refunded') : __('flexy_gift_handling')));
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => $statusText . "\n" . __('flexy_gift_reference') . ': <code>' . htmlspecialchars($reference, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code>'
            . ($settled['refund_usd_cents'] > 0 ? "\n" . __('flexy_gift_refund') . ': <b>' . wallet_format_display_currency((int) $settled['refund_usd_cents']) . '</b>' : ''),
            'parse_mode' => 'HTML', 'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => __('flexy_gift_refresh'), 'callback_data' => 'flexy|gift_poll|' . $reference]],
                [['text' => __('flexy_history_gift'), 'callback_data' => 'flexy|history_gift']],
                [['text' => __('flexy_back'), 'callback_data' => 'flexy|gifts', 'style' => 'danger']],
            ]])]);
        exit;
    }
    if (($giftActionParts[0] ?? '') === 'gift_poll') {
        $reference = strtoupper((string) ($giftActionParts[1] ?? ''));
        if (!preg_match('/^CR7GIFT-[A-Z0-9-]{8,80}$/', $reference)) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => __('flexy_gift_session_expired'), 'show_alert' => true]);
            exit;
        }
        $giftOrder = oneclickdz_gift_order_find($db, (int) $from_id, $reference);
        if (!$giftOrder || empty($giftOrder['provider_order_id'])) {
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => __('flexy_gift_pending_review')]);
            exit;
        }
        $checkOrder = oneclickdz_gift_check_order((string) $giftOrder['provider_order_id']);
        if (empty($checkOrder['ok'])) {
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => __('flexy_gift_track_later')]);
            exit;
        }
        $providerStatus = strtoupper((string) ($checkOrder['data']['status'] ?? 'HANDLING'));
        if (!in_array($providerStatus, ['HANDLING', 'FULFILLED', 'PARTIALLY_FILLED', 'REFUNDED'], true)) $providerStatus = 'HANDLING';
        $fulfilledQuantity = (int) ($checkOrder['data']['fulfilled_quantity'] ?? ($providerStatus === 'FULFILLED' ? (int) $giftOrder['quantity'] : 0));
        $settled = oneclickdz_gift_order_settle($db, (int) $from_id, $reference, $providerStatus, $fulfilledQuantity);
        $providerStatus = (string) $settled['status'];
        $cards = $checkOrder['data']['cards'] ?? [];
        if (is_array($cards) && in_array($providerStatus, ['FULFILLED', 'PARTIALLY_FILLED'], true)) {
            foreach ($cards as $card) {
                $value = is_array($card) ? (string) ($card['value'] ?? '') : '';
                $serial = is_array($card) ? oneclickdz_gift_card_dedupe_key($card) : null;
                if ($value === '' || $serial === null || oneclickdz_gift_card_was_delivered($db, (int) $from_id, $reference, $serial)) continue;
                $sent = bot('sendMessage', ['chat_id' => $chat_id,
                    'text' => __('flexy_gift_code_message', ['product' => htmlspecialchars((string) $giftOrder['product_title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), 'code' => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')]),
                    'parse_mode' => 'HTML']);
                if (is_object($sent) && !empty($sent->ok)) oneclickdz_gift_card_mark_delivered($db, (int) $from_id, $reference, $serial);
            }
        }
        $statusText = $providerStatus === 'FULFILLED' ? __('flexy_gift_fulfilled')
            : ($providerStatus === 'PARTIALLY_FILLED' ? __('flexy_gift_partial') : ($providerStatus === 'REFUNDED' ? __('flexy_gift_refunded') : __('flexy_gift_handling')));
        bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => $statusText . "\n" . __('flexy_gift_reference') . ': <code>' . htmlspecialchars($reference, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code>'
                . ($settled['refund_usd_cents'] > 0 ? "\n" . __('flexy_gift_refund') . ': <b>' . wallet_format_display_currency((int) $settled['refund_usd_cents']) . '</b>' : ''),
            'parse_mode' => 'HTML', 'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => __('flexy_gift_refresh'), 'callback_data' => 'flexy|gift_poll|' . $reference]],
                [['text' => __('flexy_history_gift'), 'callback_data' => 'flexy|history_gift']],
                [['text' => __('flexy_back'), 'callback_data' => 'flexy|gifts', 'style' => 'danger']],
            ]])]);
        exit;
    }

    if (in_array($action, ['internet', 'bills'], true)) {
        $rshq['mode'][(int) $from_id] = null;
        $rshq['oneclickdz_flow'][(int) $from_id] = ['step' => $action];
        SETJSON($rshq);
        $activeBillers = [];
        $billStatusError = false;
        if ($action === 'bills' && oneclickdz_api_key() !== '') {
            $billStatus = oneclickdz_api_request('GET', '/bills/partners');
            if (!empty($billStatus['ok'])) {
                $activeBillers = oneclickdz_active_bill_partners(oneclickdz_bill_partners_from_response($billStatus['data']));
            } else {
                $billStatusError = true;
            }
        }
        $messageText = match ($action) {
            'internet' => __('flexy_internet_prompt'),
            'gifts' => __('flexy_gifts_pending'),
            'bills' => oneclickdz_api_key() === '' ? __('flexy_bills_pending')
                : ($billStatusError ? "⚠️ تعذر التحقق من حالة دفع الفواتير حاليًا. يرجى المحاولة لاحقًا."
                    : (empty($activeBillers) ? __('flexy_bills_closed') : "🧾 اختر الجهة التي تريد دفع فاتورتها:")),
        };
        if ($action === 'internet') {
            $rows = [
                [['text' => __('flexy_internet_adsl'), 'callback_data' => 'flexy|internet_adsl']],
                [['text' => __('flexy_internet_4g'), 'callback_data' => 'flexy|internet_4g']],
                [['text' => __('flexy_track_internet'), 'callback_data' => 'flexy|track_internet']],
                [['text' => __('flexy_history_internet'), 'callback_data' => 'flexy|history_internet']],
                [['text' => __('flexy_back'), 'callback_data' => 'flexy|home', 'style' => 'danger']],
            ];
        } elseif ($action === 'bills') {
            $billButtons = [
                'ADE' => ['💧 الجزائرية للمياه ADE', 'bill_ade'],
                'AADL' => ['🏠 AADL', 'bill_aadl'],
                'SONELGAZ' => ['⚡ سونلغاز', 'bill_sonelgaz'],
                'SEAAL' => ['💧 SEAAL', 'bill_seaal'],
                'SEOR' => ['💧 SEOR', 'bill_seor'],
                'SEACO' => ['💧 SEACO', 'bill_seaco'],
                'Algérie Télécom' => ['📞 اتصالات الجزائر', 'bill_algerietelecom'],
            ];
            $rows = [];
            foreach ($billButtons as $providerName => [$buttonLabel, $callbackAction]) {
                if (in_array($providerName, $activeBillers, true)) {
                    $rows[] = [['text' => $buttonLabel, 'callback_data' => 'flexy|' . $callbackAction]];
                }
            }
            $rows[] = [['text' => __('flexy_history_bill'), 'callback_data' => 'flexy|history_bill']];
            $rows[] = [['text' => __('flexy_back'), 'callback_data' => 'flexy|home', 'style' => 'danger']];
        } else {
            $rows = [[['text' => __('flexy_back'), 'callback_data' => 'flexy|home', 'style' => 'danger']]];
        }
        bot('EditMessageText', [
            'chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => $messageText, 'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => $rows]),
        ]);
        exit;
    }
    if (in_array($action, ['internet_adsl', 'internet_4g'], true)) {
        $type = $action === 'internet_adsl' ? 'ADSL' : '4G';
        $rshq['mode'][(int) $from_id] = 'oneclickdz_internet_number';
        $rshq['oneclickdz_flow'][(int) $from_id] = ['step' => 'internet_number', 'type' => $type];
        SETJSON($rshq);
        $prompt = $type === 'ADSL'
            ? "📡 أرسل رقم خط ADSL المكوّن من 9 أرقام ويبدأ بـ 0."
            : "📶 أرسل رقم خط IDOOM 4G بصيغة دولية: 213 متبوعًا بتسعة أرقام.";
        bot('EditMessageText', [
            'chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => $prompt,
            'reply_markup' => json_encode(['inline_keyboard' => [[['text' => __('flexy_cancel'), 'callback_data' => 'flexy|internet', 'style' => 'danger']]]]),
        ]);
        exit;
    }
    if (str_starts_with($action, 'internet_product|')) {
        $index = filter_var(substr($action, strlen('internet_product|')), FILTER_VALIDATE_INT);
        $flow = $rshq['oneclickdz_flow'][(int) $from_id] ?? [];
        if (($flow['step'] ?? '') !== 'internet_choose' || $index === false || !isset($flow['products'][$index])) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'انتهت جلسة الشحن. أعد المحاولة.', 'show_alert' => true]);
            exit;
        }
        $product = $flow['products'][$index];
        try {
            $priceDzd = oneclickdz_internet_customer_price($product['cost'] ?? null, (int) ($product['value'] ?? 0));
            $priceUsd = oneclickdz_dzd_centimes_to_usd_cents($priceDzd * 100);
        } catch (Throwable $e) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'تعذر حساب سعر البطاقة.', 'show_alert' => true]);
            exit;
        }
        $flow['step'] = 'internet_quote';
        $flow['selected_product'] = (int) $index;
        $flow['reference'] = oneclickdz_new_reference('CR7NET');
        $flow['price_dzd'] = $priceDzd;
        $flow['price_usd_cents'] = $priceUsd;
        $rshq['oneclickdz_flow'][$from_id] = $flow;
        SETJSON($rshq);
        $label = ($flow['type'] ?? '') === '4G' ? 'IDOOM 4G LTE' : 'ADSL';
        bot('EditMessageText', [
            'chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => "📦 <b>تأكيد بطاقة الإنترنت</b>\n━━━━━━━━━━━━━━\n🌐 الخدمة: <b>{$label}</b>\n📱 الرقم: <code>" . htmlspecialchars((string) $flow['number'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>\n💳 قيمة البطاقة: <b>" . number_format((int) $product['value']) . " دج</b>\n💰 السعر النهائي: <b>" . wallet_format_display_currency($priceUsd) . "</b>\n👛 الخصم من المحفظة: <b>" . wallet_format_display_currency($priceUsd) . "</b>\n\nهل تريد تأكيد الشحن؟",
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => '✅ تأكيد الشحن', 'callback_data' => 'flexy|internet_confirm']],
                [['text' => '⬅️ اختيار باقة أخرى', 'callback_data' => 'flexy|internet']],
                [['text' => __('flexy_cancel'), 'callback_data' => 'flexy|home', 'style' => 'danger']],
            ]]),
        ]);
        exit;
    }
    if ($action === 'internet_confirm') {
        $flow = $rshq['oneclickdz_flow'][(int) $from_id] ?? [];
        if (($flow['step'] ?? '') !== 'internet_quote' || !isset($flow['selected_product'], $flow['price_dzd'], $flow['price_usd_cents'])) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'انتهت صلاحية عرض السعر. أعد اختيار الباقة.', 'show_alert' => true]);
            exit;
        }
        if (!defined('ONECLICKDZ_ORDERS_ENABLED') || (string) ONECLICKDZ_ORDERS_ENABLED !== '1') {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'الشحن متوقف مؤقتًا.', 'show_alert' => true]);
            exit;
        }
        if (oneclickdz_api_environment() !== 'SANDBOX') {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'تم إيقاف الشحن: مفتاح المزود ليس Sandbox.', 'show_alert' => true]);
            exit;
        }
        $product = $flow['products'][(int) $flow['selected_product']] ?? null;
        if (!is_array($product) || empty($product['available'])) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'هذه الباقة لم تعد متاحة. حدّث قائمة الباقات.', 'show_alert' => true]);
            exit;
        }
        $reference = (string) ($flow['reference'] ?? '');
        if (!preg_match('/^CR7NET-[A-Z0-9-]{8,100}$/', $reference)) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'مرجع طلب الشحن غير صالح. أعد اختيار الباقة.', 'show_alert' => true]);
            exit;
        }
        $amountDzdCentimes = (int) $flow['price_dzd'] * 100;
        $amountUsdCents = (int) $flow['price_usd_cents'];
        try {
            $db->begin_transaction();
            wallet_apply_in_transaction($db, (int) $from_id, $amountUsdCents, 'debit',
                'ocdz-internet-debit:' . substr(hash('sha256', $reference), 0, 48),
                'oneclickdz_internet', $reference, 'Internet recharge wallet reservation');
            oneclickdz_order_record($db, (int) $from_id, 'internet', $reference, null, 'PENDING',
                $amountDzdCentimes, $amountUsdCents, ($flow['type'] === '4G' ? 'IDOOM 4G LTE' : 'ADSL') . ' ' . (string) $flow['number']);
            $db->commit();
        } catch (DomainException $e) {
            $db->rollback();
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'رصيد محفظتك غير كافٍ.', 'show_alert' => true]);
            exit;
        } catch (Throwable $e) {
            $db->rollback();
            error_log('OneClickDZ internet wallet reservation failed: ' . get_class($e));
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'تعذر حجز المبلغ بأمان. لم يُرسل طلب الشحن.', 'show_alert' => true]);
            exit;
        }
        $flow['step'] = 'internet_wait';
        $flow['reference'] = $reference;
        $rshq['oneclickdz_flow'][$from_id] = $flow;
        SETJSON($rshq);
        $send = oneclickdz_internet_send((string) $flow['type'], (string) $flow['number'], (int) $product['value'], $reference);
        $providerData = !empty($send['ok']) ? ($send['data'] ?? []) : [];
        $providerId = (string) ($providerData['topupId'] ?? '');
        $statusResult = $providerId !== ''
            ? oneclickdz_internet_check_by_id($providerId)
            : oneclickdz_internet_check_by_ref($reference);
        if (empty($statusResult['ok']) && empty($send['ok'])) {
            oneclickdz_order_update_status($db, (int) $from_id, $reference, 'UNKNOWN');
            $state = 'UNKNOWN';
            $topup = [];
        } else {
            $topup = !empty($statusResult['ok']) ? ($statusResult['data'] ?? []) : $providerData;
            $providerId = $providerId !== '' ? $providerId : (string) ($topup['_id'] ?? $topup['topupId'] ?? '');
            $state = strtoupper((string) ($topup['status'] ?? 'PENDING'));
            if (!in_array($state, ['PENDING', 'HANDLING', 'QUEUED', 'FULFILLED', 'REFUNDED', 'UNKNOWN_ERROR'], true)) $state = 'UNKNOWN';
            $state = oneclickdz_internet_apply_status($db, (int) $from_id, $reference, $state,
                $providerId !== '' ? $providerId : null);
        }
        // Persist the provider result (or UNKNOWN state) before leaving this Telegram callback.
        if (!$db->commit()) {
            throw new RuntimeException('تعذر حفظ حالة طلب الإنترنت.');
        }
        if ($state === 'FULFILLED' && !empty($topup['card_code']) && is_string($topup['card_code'])) {
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => "✅ <b>تم الشحن بنجاح</b>\n🔐 رمز بطاقة الإنترنت:\n<code>" . htmlspecialchars($topup['card_code'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>", 'parse_mode' => 'HTML']);
            $resultText = 'تم الشحن بنجاح وتسليم رمز البطاقة.';
            $rows = [];
        } elseif ($state === 'REFUNDED') {
            $resultText = '❌ لم تكتمل العملية. تمت إعادة المبلغ إلى محفظتك.';
            $rows = [];
        } else {
            $resultText = $state === 'QUEUED'
                ? '⏳ طلبك مقبول لدى المزود وفي قائمة الانتظار. يمكنك متابعة حالته لاحقًا.'
                : '⏳ تم تسجيل طلبك. انتظر تأكيد المزود ولا تعاود الشراء قبل ظهور النتيجة.';
            $rows = [[['text' => '🔄 متابعة الشحن', 'callback_data' => 'flexy|internet_poll|' . $reference]]];
        }
        $rows[] = [['text' => __('flexy_back'), 'callback_data' => 'flexy|internet', 'style' => 'danger']];
        bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id, 'text' => $resultText,
            'reply_markup' => json_encode(['inline_keyboard' => $rows])]);
        exit;
    }
    if (str_starts_with($action, 'internet_poll|')) {
        $reference = substr($action, strlen('internet_poll|'));
        $order = oneclickdz_order_find($db, (int) $from_id, $reference);
        if (!$order || ($order['service'] ?? '') !== 'internet') {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'لم يتم العثور على طلب الشحن.', 'show_alert' => true]);
            exit;
        }
        $providerId = (string) ($order['provider_order_id'] ?? '');
        $statusResult = $providerId !== ''
            ? oneclickdz_internet_check_by_id($providerId)
            : oneclickdz_internet_check_by_ref($reference);
        if (empty($statusResult['ok'])) {
            $textStatus = 'تعذر جلب الحالة الآن. حاول التحديث لاحقًا.';
            $rows = [[['text' => '🔄 إعادة المحاولة', 'callback_data' => 'flexy|internet_poll|' . $reference]]];
        } else {
            $topup = $statusResult['data'] ?? [];
            $state = strtoupper((string) ($topup['status'] ?? 'UNKNOWN_ERROR'));
            $providerId = $providerId !== '' ? $providerId : (string) ($topup['_id'] ?? '');
            $state = oneclickdz_internet_apply_status($db, (int) $from_id, $reference, $state,
                $providerId !== '' ? $providerId : null, false);
            // Poll callbacks run inside the webhook transaction; persist before replying.
            if (!$db->commit()) {
                error_log('OneClickDZ internet poll status commit failed.');
                $textStatus = 'تعذر حفظ الحالة الآن. حاول التحديث لاحقًا.';
                $rows = [[['text' => '🔄 إعادة المحاولة', 'callback_data' => 'flexy|internet_poll|' . $reference]]];
            } elseif ($state === 'FULFILLED' && !empty($topup['card_code']) && is_string($topup['card_code'])) {
                bot('sendMessage', ['chat_id' => $chat_id, 'text' => "✅ <b>تم الشحن بنجاح</b>\n🔐 رمز بطاقة الإنترنت:\n<code>" . htmlspecialchars($topup['card_code'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>", 'parse_mode' => 'HTML']);
                $textStatus = 'تم الشحن بنجاح وتسليم رمز البطاقة.';
                $rows = [];
            } elseif ($state === 'REFUNDED') {
                $textStatus = '❌ تمت إعادة المبلغ إلى محفظتك.';
                $rows = [];
            } else {
                $textStatus = $state === 'QUEUED' ? '⏳ طلبك في قائمة الانتظار.' : '⏳ حالة الطلب: ' . $state;
                $rows = [[['text' => '🔄 تحديث الحالة', 'callback_data' => 'flexy|internet_poll|' . $reference]]];
            }
        }
        $rows[] = [['text' => __('flexy_back'), 'callback_data' => 'flexy|internet', 'style' => 'danger']];
        bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id, 'text' => $textStatus,
            'reply_markup' => json_encode(['inline_keyboard' => $rows])]);
        exit;
    }
    if (in_array($action, ['mobile_regular', 'mobile_invoice'], true)) {
        $flow = $rshq['oneclickdz_flow'][(int) $from_id] ?? [];
        if (($flow['step'] ?? '') !== 'mobile_type' || empty($flow['phone']) || empty($flow['operator'])) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'انتهت جلسة شحن الهاتف. أعد إدخال الرقم.', 'show_alert' => true]);
            exit;
        }
        if (oneclickdz_api_key() === '') {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => __('flexy_mobile_pending'), 'show_alert' => true]);
            exit;
        }
        $kind = $action === 'mobile_regular' ? 'REGULAR' : 'INVOICE';
        $catalog = oneclickdz_mobile_plans();
        $plans = !empty($catalog['ok'])
            ? oneclickdz_mobile_dynamic_plans($catalog['data'], (string) $flow['operator'], $kind)
            : [];
        if (!$plans) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId,
                'text' => 'لا توجد باقات ديناميكية متاحة لهذا النوع والشبكة حاليًا.', 'show_alert' => true]);
            exit;
        }
        $flow['step'] = 'mobile_choose_plan';
        $flow['kind'] = $kind;
        $flow['plans'] = $plans;
        $rshq['oneclickdz_flow'][(int) $from_id] = $flow;
        SETJSON($rshq);
        $rows = [];
        foreach ($plans as $i => $plan) {
            $rows[] = [['text' => mb_substr((string) $plan['name'], 0, 45, 'UTF-8')
                . ' · ' . (int) $plan['min_amount'] . '–' . (int) $plan['max_amount'] . ' دج',
                'callback_data' => 'flexy|mobile_plan|' . $i]];
        }
        $rows[] = [['text' => __('flexy_back'), 'callback_data' => 'flexy|mobile', 'style' => 'danger']];
        bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => '📱 اختر نوع الخطة المناسبة. ستظهر قيمة التعبئة بعد اختيار الخطة.',
            'reply_markup' => json_encode(['inline_keyboard' => $rows])]);
        exit;
    }
    if (str_starts_with($action, 'mobile_plan|')) {
        $index = filter_var(substr($action, strlen('mobile_plan|')), FILTER_VALIDATE_INT);
        $flow = $rshq['oneclickdz_flow'][(int) $from_id] ?? [];
        if (($flow['step'] ?? '') !== 'mobile_choose_plan' || $index === false || !isset($flow['plans'][$index])) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'انتهت جلسة اختيار الخطة.', 'show_alert' => true]);
            exit;
        }
        $plan = $flow['plans'][$index];
        $flow['selected_plan'] = $plan;
        $flow['selected_plan_index'] = (int) $index;
        $flow['step'] = 'mobile_amount';
        $rshq['oneclickdz_flow'][(int) $from_id] = $flow;
        $rshq['mode'][(int) $from_id] = 'oneclickdz_mobile_amount';
        SETJSON($rshq);
        bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => '💳 أرسل مبلغ التعبئة بالدينار الجزائري كرقم صحيح بين '
                . (int) $plan['min_amount'] . ' و' . (int) $plan['max_amount'] . ' دج.',
            'reply_markup' => json_encode(['inline_keyboard' => [[
                ['text' => __('flexy_cancel'), 'callback_data' => 'flexy|mobile', 'style' => 'danger']
            ]]])]);
        exit;
    }
    if ($action === 'mobile_confirm') {
        $flow = $rshq['oneclickdz_flow'][(int) $from_id] ?? [];
        if (($flow['step'] ?? '') !== 'mobile_quote' || empty($flow['selected_plan'])
            || empty($flow['amount_dzd']) || empty($flow['price_dzd']) || empty($flow['price_usd_cents'])
            || empty($flow['reference'])) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'انتهت صلاحية عرض السعر. أعد المحاولة.', 'show_alert' => true]);
            exit;
        }
        if (!defined('ONECLICKDZ_ORDERS_ENABLED') || (string) ONECLICKDZ_ORDERS_ENABLED !== '1'
            || oneclickdz_api_environment() !== 'SANDBOX') {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'الشحن التجريبي غير مفعّل أو أن مفتاح المزود ليس Sandbox.', 'show_alert' => true]);
            exit;
        }
        $catalog = oneclickdz_mobile_plans();
        $freshPlans = !empty($catalog['ok'])
            ? oneclickdz_mobile_dynamic_plans($catalog['data'], (string) $flow['operator'], (string) $flow['kind'])
            : [];
        $freshPlan = null;
        foreach ($freshPlans as $candidate) {
            if (hash_equals((string) $flow['selected_plan']['code'], (string) $candidate['code'])) {
                $freshPlan = $candidate;
                break;
            }
        }
        $amountDzd = (int) $flow['amount_dzd'];
        if (!$freshPlan || $amountDzd < (int) $freshPlan['min_amount'] || $amountDzd > (int) $freshPlan['max_amount']) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'تغيّرت الخطة أو لم تعد متاحة. أعد اختيارها.', 'show_alert' => true]);
            exit;
        }
        try {
            $priceDzd = oneclickdz_mobile_customer_price_dzd($amountDzd, $freshPlan['cost']);
            $priceUsdCents = oneclickdz_dzd_to_usd_cents($priceDzd);
        } catch (Throwable $e) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'تعذر حساب سعر التعبئة.', 'show_alert' => true]);
            exit;
        }
        if ($priceDzd !== (int) $flow['price_dzd']) {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'تغيّر سعر التعبئة. أعد طلب عرض السعر قبل التأكيد.', 'show_alert' => true]);
            exit;
        }
        $reference = (string) $flow['reference'];
        try {
            $db->begin_transaction();
            wallet_apply_in_transaction($db, (int) $from_id, $priceUsdCents, 'debit',
                'ocdz-mobile-debit:' . substr(hash('sha256', $reference), 0, 48),
                'oneclickdz_mobile', $reference, 'Mobile top-up wallet reservation');
            oneclickdz_order_record($db, (int) $from_id, 'mobile', $reference, null, 'PENDING',
                $priceDzd * 100, $priceUsdCents, (string) $flow['phone'] . ' · ' . $flow['operator'] . ' · ' . $amountDzd . ' DZD');
            $db->commit();
        } catch (DomainException $e) {
            $db->rollback();
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'رصيد محفظتك غير كافٍ.', 'show_alert' => true]);
            exit;
        } catch (Throwable $e) {
            $db->rollback();
            error_log('OneClickDZ mobile wallet reservation failed: ' . get_class($e));
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'تعذر حجز المبلغ بأمان. لم يُرسل طلب الشحن.', 'show_alert' => true]);
            exit;
        }
        bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'جارٍ إرسال طلب التعبئة التجريبي...']);
        $flow['step'] = 'mobile_wait';
        $flow['price_dzd'] = $priceDzd;
        $flow['price_usd_cents'] = $priceUsdCents;
        $rshq['oneclickdz_flow'][(int) $from_id] = $flow;
        SETJSON($rshq);
        $send = oneclickdz_mobile_send((string) $freshPlan['code'], (string) $flow['phone'], $amountDzd, $reference);
        $providerData = !empty($send['ok']) ? ($send['data'] ?? []) : [];
        $providerId = (string) ($providerData['topupId'] ?? '');
        $statusResult = null;
        $topup = [];
        $state = 'UNKNOWN';
        // The provider documents 5–10 second polling. Retry briefly while the
        // order is unresolved; never resend the top-up from this loop.
        for ($pollAttempt = 0; $pollAttempt < 3; $pollAttempt++) {
            $statusResult = $providerId !== ''
                ? oneclickdz_mobile_check_by_id($providerId)
                : oneclickdz_mobile_check_by_ref($reference);
            if (!empty($statusResult['ok'])) {
                $topup = $statusResult['data'] ?? [];
                $providerId = $providerId !== '' ? $providerId : (string) ($topup['topupId'] ?? $topup['_id'] ?? '');
                $providerStatus = strtoupper((string) ($topup['status'] ?? 'UNKNOWN_ERROR'));
                $state = oneclickdz_mobile_apply_status($db, (int) $from_id, $reference,
                    $providerStatus, $providerId !== '' ? $providerId : null);
                if (in_array($state, ['FULFILLED', 'REFUNDED', 'UNKNOWN_ERROR', 'UNKNOWN'], true)) {
                    break;
                }
            } else {
                $state = 'UNKNOWN';
            }
            if ($pollAttempt < 2) usleep(5000000);
        }
        if ($state === 'UNKNOWN') {
            oneclickdz_order_update_status($db, (int) $from_id, $reference, 'UNKNOWN',
                $providerId !== '' ? $providerId : null);
        }
        if ($state === 'FULFILLED') {
            $resultText = '✅ تمت تعبئة الهاتف بنجاح.';
            $rows = [];
        } elseif ($state === 'REFUNDED') {
            $resultText = '❌ ' . htmlspecialchars(oneclickdz_mobile_refund_message($topup), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $rows = [];
        } else {
            $resultText = '⏳ تم تسجيل طلب التعبئة، لكن النتيجة لم تُحسم بعد. لا تعاود الشراء؛ يمكنك متابعة المرجع أدناه.';
            $rows = [[['text' => '🔄 متابعة الشحن', 'callback_data' => 'flexy|mobile_poll|' . $reference]]];
        }
        $rows[] = [['text' => __('flexy_history_mobile'), 'callback_data' => 'flexy|history_mobile']];
        $rows[] = [['text' => __('flexy_back'), 'callback_data' => 'flexy|mobile', 'style' => 'danger']];
        bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => $resultText . "\n🔖 المرجع: <code>" . htmlspecialchars($reference, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>",
            'parse_mode' => 'HTML', 'reply_markup' => json_encode(['inline_keyboard' => $rows])]);
        exit;
    }
    if (str_starts_with($action, 'mobile_poll|')) {
        $reference = substr($action, strlen('mobile_poll|'));
        $order = oneclickdz_order_find($db, (int) $from_id, $reference);
        if (!$order || ($order['service'] ?? '') !== 'mobile') {
            bot('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => 'لم يتم العثور على طلب الشحن.', 'show_alert' => true]);
            exit;
        }
        bot('answerCallbackQuery', ['callback_query_id' => $callbackId]);
        $providerId = (string) ($order['provider_order_id'] ?? '');
        $statusResult = $providerId !== '' ? oneclickdz_mobile_check_by_id($providerId) : oneclickdz_mobile_check_by_ref($reference);
        if (empty($statusResult['ok'])) {
            $resultText = 'تعذر جلب الحالة الآن. حاول التحديث لاحقًا.';
            $rows = [[['text' => '🔄 إعادة المحاولة', 'callback_data' => 'flexy|mobile_poll|' . $reference]]];
        } else {
            $topup = $statusResult['data'] ?? [];
            $providerId = $providerId !== '' ? $providerId : (string) ($topup['topupId'] ?? $topup['_id'] ?? '');
            $state = oneclickdz_mobile_apply_status($db, (int) $from_id, $reference,
                (string) ($topup['status'] ?? 'UNKNOWN_ERROR'), $providerId !== '' ? $providerId : null, false);
            // Callback updates run inside the webhook's long-lived transaction.
            // Commit the provider state before exiting so the history view can read it.
            $db->commit();
            if ($state === 'FULFILLED') {
                $resultText = '✅ تمت تعبئة الهاتف بنجاح.';
                $rows = [];
            } elseif ($state === 'REFUNDED') {
                $resultText = '❌ ' . htmlspecialchars(oneclickdz_mobile_refund_message($topup), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $rows = [];
            } else {
                $resultText = '⏳ حالة طلبك: ' . $state . '. لا تعاود الشراء قبل حسم النتيجة.';
                $rows = [[['text' => '🔄 تحديث الحالة', 'callback_data' => 'flexy|mobile_poll|' . $reference]]];
            }
        }
        $rows[] = [['text' => __('flexy_history_mobile'), 'callback_data' => 'flexy|history_mobile']];
        $rows[] = [['text' => __('flexy_back'), 'callback_data' => 'flexy|mobile', 'style' => 'danger']];
        bot('EditMessageText', ['chat_id' => $chat_id, 'message_id' => $message_id,
            'text' => $resultText . "\n🔖 المرجع: <code>" . htmlspecialchars($reference, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>",
            'parse_mode' => 'HTML', 'reply_markup' => json_encode(['inline_keyboard' => $rows])]);
        exit;
    }
    if (in_array($action, ['mobile_offers', 'mobile_international'], true)) {
        bot('answerCallbackQuery', ['callback_query_id' => $callbackId,
            'text' => 'هذا النوع يحتاج واجهة مستقلة موثقة من المزود، ولم يتم تفعيله حتى لا يتم إرسال طلب غير صحيح.', 'show_alert' => true]);
        exit;
    }
}
if ($message !== null && $from_id && str_starts_with((string) ($rshq['mode'][$from_id] ?? ''), 'oneclickdz_track_')) {
    $serviceKey = substr((string) $rshq['mode'][$from_id], strlen('oneclickdz_track_'));
    $reference = strtoupper(trim((string) $text));
    if (!preg_match('/^[A-Z0-9-]{8,80}$/', $reference)) {
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => __('flexy_track_not_found')]);
        exit;
    }
    $trackedOrder = oneclickdz_order_find($db, (int) $from_id, $reference);
    $rshq['mode'][$from_id] = null;
    SETJSON($rshq);
    if (!$trackedOrder) {
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => __('flexy_track_not_found')]);
        exit;
    }
    if (oneclickdz_api_key() === '') {
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => __('flexy_track_pending')]);
        exit;
    }
    $providerId = (string) ($trackedOrder['provider_order_id'] ?? '');
    if ($serviceKey === 'mobile') {
        $statusResult = $providerId !== ''
            ? oneclickdz_mobile_check_by_id($providerId)
            : oneclickdz_mobile_check_by_ref($reference);
    } else {
        $statusPath = match ($serviceKey) {
            'internet' => $providerId !== ''
                ? '/internet/check-id/' . rawurlencode($providerId)
                : '/internet/check-ref/' . rawurlencode($reference),
            'bill' => $providerId !== '' ? '/bills/transactions/' . rawurlencode($providerId) : '',
            default => '',
        };
        $statusResult = $statusPath !== '' ? oneclickdz_api_request('GET', $statusPath) : ['ok' => false];
    }
    if (!empty($statusResult['ok'])) {
        $supplierStatus = strtoupper((string) ($statusResult['data']['status'] ?? ''));
        $allowedStatuses = ['PENDING', 'HANDLING', 'QUEUED', 'PROCESSING', 'READY', 'SUCCESS', 'FULFILLED', 'PARTIALLY_FILLED', 'FAILED', 'REFUNDED', 'UNKNOWN', 'UNKNOWN_ERROR'];
        if (in_array($supplierStatus, $allowedStatuses, true)) {
            if ($serviceKey === 'mobile') {
                $providerId = $providerId !== '' ? $providerId : (string) ($statusResult['data']['topupId'] ?? $statusResult['data']['_id'] ?? '');
                $trackedOrder['status'] = oneclickdz_mobile_apply_status($db, (int) $from_id, $reference,
                    $supplierStatus, $providerId !== '' ? $providerId : null);
            } elseif ($serviceKey === 'bill') {
                // Bill tracking must settle the reserved wallet through the quote record;
                // updating only the order row would leave refunds/receipts inconsistent.
                $billPayment = oneclickdz_bill_payment_find_by_reference($db, (int) $from_id, $reference);
                if ($billPayment && preg_match('/^[a-f0-9]{24}$/i', (string) ($billPayment['transaction_id'] ?? ''))
                    && (string) ($billPayment['bill_id'] ?? '') !== '') {
                    try {
                        $applied = oneclickdz_bill_apply_provider_state(
                            $db, (int) $from_id, (int) $chat_id,
                            (string) $billPayment['transaction_id'], (string) $billPayment['bill_id'],
                            $supplierStatus
                        );
                        $trackedOrder['status'] = (string) ($applied['status'] ?? 'UNKNOWN');
                    } catch (Throwable $e) {
                        // Tracking is read-only from the user's perspective: a transient
                        // settlement/database error must not crash the webhook or invent a result.
                        error_log('OneClickDZ bill tracking settlement failed: ' . get_class($e));
                        $trackedOrder['status'] = 'UNKNOWN';
                    }
                } else {
                    // Fail closed: don't alter order/wallet state without the matching quote.
                    error_log('OneClickDZ bill tracking could not resolve payment reference to quote.');
                }
            } else {
                oneclickdz_order_update_status($db, (int) $from_id, $reference, $supplierStatus, $providerId !== '' ? $providerId : null);
                $trackedOrder['status'] = $supplierStatus;
            }
        }
    }
    bot('sendMessage', [
        'chat_id' => $chat_id,
        'text' => "🔎 <b>" . htmlspecialchars($reference, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</b>\n📊 " . htmlspecialchars((string) $trackedOrder['status'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        'parse_mode' => 'HTML',
    ]);
    exit;
}

if ($message !== null && $from_id && (string) ($rshq['mode'][$from_id] ?? '') === 'oneclickdz_mobile_amount') {
    $flow = $rshq['oneclickdz_flow'][$from_id] ?? [];
    $plan = $flow['selected_plan'] ?? [];
    $rawAmount = trim((string) $text);
    if (($flow['step'] ?? '') !== 'mobile_amount' || !is_array($plan)
        || !preg_match('/^[0-9]{1,7}$/', $rawAmount)) {
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '❌ أرسل مبلغًا صحيحًا بالأرقام فقط.']);
        exit;
    }
    $amount = (int) $rawAmount;
    if ($amount < (int) ($plan['min_amount'] ?? 1) || $amount > (int) ($plan['max_amount'] ?? 0)) {
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '❌ المبلغ خارج حدود هذه الخطة. أرسل مبلغًا بين '
            . (int) $plan['min_amount'] . ' و' . (int) $plan['max_amount'] . ' دج.']);
        exit;
    }
    try {
        $priceDzd = oneclickdz_mobile_customer_price_dzd($amount, $plan['cost'] ?? null);
        $priceUsdCents = oneclickdz_dzd_to_usd_cents($priceDzd);
    } catch (Throwable $e) {
        $rshq['mode'][$from_id] = null;
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⚠️ تعذر حساب سعر التعبئة. حاول لاحقًا.']);
        exit;
    }
    $flow['step'] = 'mobile_quote';
    $flow['amount_dzd'] = $amount;
    $flow['price_dzd'] = $priceDzd;
    $flow['price_usd_cents'] = $priceUsdCents;
    $flow['reference'] = oneclickdz_new_reference('CR7MOB');
    $rshq['mode'][$from_id] = null;
    $rshq['oneclickdz_flow'][$from_id] = $flow;
    SETJSON($rshq);
    $kindLabel = ($flow['kind'] ?? '') === 'INVOICE' ? 'فاتورة' : 'تعبئة عادية';
    bot('sendMessage', [
        'chat_id' => $chat_id,
        'text' => "📱 <b>تأكيد تعبئة الهاتف</b>\n━━━━━━━━━━━━━━\n"
            . "📡 الشبكة: <b>" . htmlspecialchars((string) $flow['operator'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</b>\n"
            . "📞 الرقم: <code>" . htmlspecialchars((string) $flow['phone'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>\n"
            . "🧾 النوع: <b>{$kindLabel}</b>\n"
            . "💳 مبلغ التعبئة: <b>" . number_format($amount) . " دج</b>\n"
            . "💰 السعر النهائي: <b>" . wallet_format_display_currency($priceUsdCents) . "</b>\n"
            . "👛 الخصم من المحفظة: <b>" . wallet_format_display_currency($priceUsdCents) . "</b>\n\nهل تؤكد العملية؟",
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => [
            [['text' => '✅ تأكيد التعبئة', 'callback_data' => 'flexy|mobile_confirm']],
            [['text' => '⬅️ العودة إلى شحن الهاتف', 'callback_data' => 'flexy|mobile']],
            [['text' => __('flexy_cancel'), 'callback_data' => 'flexy|mobile', 'style' => 'danger']],
        ]]),
    ]);
    exit;
}

if ($message !== null && $from_id && (string) ($rshq['mode'][$from_id] ?? '') === 'oneclickdz_internet_number') {
    $flow = $rshq['oneclickdz_flow'][$from_id] ?? [];
    $type = strtoupper((string) ($flow['type'] ?? ''));
    $number = trim((string) $text);
    $check = in_array($type, ['ADSL', '4G'], true)
        ? oneclickdz_internet_check_number($type, $number)
        : ['ok' => false];
    if (empty($check['ok'])) {
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => $type === '4G'
            ? '❌ رقم IDOOM 4G غير صالح أو لم يتم التعرف عليه. أرسله بصيغة 213XXXXXXXXX.'
            : '❌ رقم ADSL غير صالح أو لم يتم التعرف عليه. أرسل 9 أرقام تبدأ بصفر.']);
        exit;
    }
    $catalog = oneclickdz_internet_products($type);
    if (empty($catalog['ok'])) {
        $rshq['mode'][$from_id] = null;
        $rshq['oneclickdz_flow'][$from_id] = ['step' => 'home'];
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⚠️ تعذر تحميل باقات الإنترنت حاليًا. حاول لاحقًا.']);
        exit;
    }
    $products = $catalog['data']['products'] ?? [];
    if (!is_array($products) || !$products) {
        $rshq['mode'][$from_id] = null;
        $rshq['oneclickdz_flow'][$from_id] = ['step' => 'home'];
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => 'لا توجد باقات متاحة حاليًا لهذه الخدمة.']);
        exit;
    }
    $rshq['mode'][$from_id] = null;
    $rshq['oneclickdz_flow'][$from_id] = [
        'step' => 'internet_choose', 'type' => $type, 'number' => $number,
        'products' => array_values($products),
    ];
    SETJSON($rshq);
    $rows = [];
    foreach (array_values($products) as $i => $product) {
        try { $price = oneclickdz_internet_customer_price($product['cost'] ?? null, (int) ($product['value'] ?? 0)); }
        catch (Throwable $e) { continue; }
        $priceUsdCents = oneclickdz_dzd_to_usd_cents($price);
        $priceLabel = wallet_format_display_currency($priceUsdCents);
        $rows[] = [[
            'text' => number_format((int) $product['value']) . ' دج — السعر ' . $priceLabel,
            'callback_data' => 'flexy|internet_product|' . $i,
        ]];
    }
    $rows[] = [['text' => __('flexy_cancel'), 'callback_data' => 'flexy|internet', 'style' => 'danger']];
    bot('sendMessage', [
        'chat_id' => $chat_id,
        'text' => ($type === '4G' ? '📶 باقات IDOOM 4G LTE' : '📡 باقات ADSL') . "\n📱 الرقم: <code>" . htmlspecialchars($number, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>\n\nاختر قيمة البطاقة. السعر المعروض هو سعر البيع النهائي.",
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => $rows]),
    ]);
    exit;
}

if ($message !== null && $from_id && (string) ($rshq['mode'][$from_id] ?? '') === 'oneclickdz_bill_input'
    && isset($message->photo) && is_array($message->photo)) {
    $flow = $rshq['oneclickdz_flow'][$from_id] ?? [];
    $partner = (string) ($flow['partner'] ?? '');
    if (!in_array($partner, ['SONELGAZ', 'SEAAL', 'ADE'], true)) {
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '📷 مسح QR متاح لفواتير سونلغاز وSEAAL وADE فقط. أرسل البيانات يدويًا.']);
        exit;
    }
    $photos = $message->photo;
    $photo = is_array($photos) ? end($photos) : null;
    $fileId = is_object($photo) ? (string) ($photo->file_id ?? '') : '';
    $fileSize = is_object($photo) ? (int) ($photo->file_size ?? 0) : 0;
    if ($fileId === '' || $fileSize < 1 || $fileSize > 10 * 1024 * 1024) {
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '❌ صورة QR غير صالحة أو يتجاوز حجمها 10 MB. أرسل صورة واضحة أو أدخل البيانات يدويًا.']);
        exit;
    }
    $fileInfo = bot('getFile', ['file_id' => $fileId]);
    $remotePath = is_object($fileInfo) && !empty($fileInfo->ok) ? (string) ($fileInfo->result->file_path ?? '') : '';
    if ($remotePath === '' || str_contains($remotePath, '..') || preg_match('/[^A-Za-z0-9_\\/.\\-]/', $remotePath)) {
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⚠️ تعذر الوصول إلى صورة QR. حاول إرسالها كصورة واضحة أو أدخل البيانات يدويًا.']);
        exit;
    }
    $downloadUrl = 'https://api.telegram.org/file/bot' . API_KEY . '/' . $remotePath;
    $curl = curl_init($downloadUrl);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
    $bytes = curl_exec($curl);
    $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $downloadedSize = is_string($bytes) ? strlen($bytes) : 0;
    curl_close($curl);
    if (!is_string($bytes) || $httpCode !== 200 || $downloadedSize < 1 || $downloadedSize > 10 * 1024 * 1024) {
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⚠️ تعذر تحميل صورة QR. أعد إرسالها أو أدخل البيانات يدويًا.']);
        exit;
    }
    $tempPath = tempnam(sys_get_temp_dir(), 'cr7qr_');
    $payload = null;
    try {
        if ($tempPath !== false && file_put_contents($tempPath, $bytes, LOCK_EX) === $downloadedSize) {
            @chmod($tempPath, 0600);
            $payload = oneclickdz_qr_decode_file($tempPath);
        }
    } finally {
        if (is_string($tempPath) && is_file($tempPath)) @unlink($tempPath);
    }
    if ($payload === null) {
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '❌ لم أتمكن من قراءة QR. تأكد أن الرمز كامل وواضح وغير مقصوص، أو أدخل بيانات الفاتورة يدويًا.']);
        exit;
    }
    $flow['qr_payload'] = $payload;
    $rshq['oneclickdz_flow'][$from_id] = $flow;
    SETJSON($rshq);
    if ($partner === 'ADE') {
        $epk = oneclickdz_ade_epk_normalize($payload);
        if ($epk === null) {
            bot('sendMessage', ['chat_id' => $chat_id,
                'text' => "⚠️ تم فك QR لكن محتواه لا يطابق مفتاح ADE ذي 25 خانة.\\n<code>" . htmlspecialchars($payload, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>\\nأدخل المفتاح المطبوع يدويًا.",
                'parse_mode' => 'HTML']);
            exit;
        }
        // ADE QR payload is the printed electronic payment key; reuse manual validation and discovery.
        $text = $epk;
    } elseif ($partner === 'SEAAL') {
        $seaalAccount = oneclickdz_seaal_qr_parse($payload);
        if ($seaalAccount === null) {
            bot('sendMessage', ['chat_id' => $chat_id,
                'text' => "⚠️ تم فك QR لكن الرابط لا يطابق صيغة SEAAL المعروفة. أدخل رمز الزبون ورمز العقد يدويًا.",
                'parse_mode' => 'HTML']);
            exit;
        }
        // SEAAL QR path is /<client-code>/<contract-code>; reuse the existing input validator and discovery flow.
        $flow['account']['code_client'] = $seaalAccount['code_client'];
        $flow['index'] = 1;
        $rshq['oneclickdz_flow'][$from_id] = $flow;
        SETJSON($rshq);
        $text = $seaalAccount['code_contrat'];
    } elseif ($partner === 'SONELGAZ') {
        $sonelgazAccount = oneclickdz_sonelgaz_qr_parse($payload);
        if ($sonelgazAccount === null) {
            bot('sendMessage', ['chat_id' => $chat_id,
                'text' => "⚠️ تم فك QR لكن بنيته لا تطابق الصيغة المعروفة لفاتورة سونلغاز. أدخل رقم الفاتورة والمبلغ بدون طابع ومفتاح EBB يدويًا.",
                'parse_mode' => 'HTML']);
            exit;
        }
        $flow['account']['invoice_number'] = $sonelgazAccount['invoice_number'];
        $flow['account']['amount_without_stamp'] = $sonelgazAccount['amount_without_stamp'];
        $flow['account']['ebb_key'] = $sonelgazAccount['ebb_key'];
        $flow['index'] = count($flow['fields'] ?? []);
        $rshq['oneclickdz_flow'][$from_id] = $flow;
        SETJSON($rshq);
        $account = $flow['account'];
        if (!oneclickdz_bill_account_is_valid('SONELGAZ', $account)) {
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⚠️ استخرجت بيانات QR لكن تعذر التحقق من حقول الفاتورة. أدخلها يدويًا.']);
            exit;
        }
        $rshq['mode'][$from_id] = null;
        $rshq['oneclickdz_flow'][$from_id] = ['step' => 'bill_lookup_pending', 'partner' => 'SONELGAZ'];
        SETJSON($rshq);
        if (oneclickdz_api_environment() === 'SANDBOX'
            && !oneclickdz_sandbox_sonelgaz_invoice_is_test((string) $account['invoice_number'])) {
            $rshq['oneclickdz_flow'][$from_id] = ['step' => 'home'];
            SETJSON($rshq);
            bot('sendMessage', [
                'chat_id' => $chat_id,
                'text' => "ℹ️ تم استخراج بيانات فاتورتك بنجاح، لكن بيئة الاختبار لا تتحقق من الفواتير الحقيقية.\n\nأعاد المزوّد فاتورة افتراضية بقيمة 500 دج لأي رقم غير مخصص للاختبار؛ لذلك أوقفنا الاستعلام قبل إرسال طلب جديد حتى لا نعرض مبلغًا مضللًا.\n\nلم يتم خصم أي مبلغ. يمكنك استخدام بيانات SONELGAZ التجريبية أو إعادة المحاولة بعد تفعيل الإنتاج والتحقق من المفتاح.",
                'reply_markup' => json_encode(['inline_keyboard' => [[['text' => __('flexy_back'), 'callback_data' => 'flexy|bills', 'style' => 'danger']]]]),
            ]);
            exit;
        }
        $discoveryRef = oneclickdz_new_reference('CR7DISC');
        $discovery = oneclickdz_bill_discover('SONELGAZ', $account, $discoveryRef);
        if (empty($discovery['ok'])) {
            error_log('OneClickDZ SONELGAZ QR discovery rejected: ' . (string) ($discovery['error_code'] ?? 'UNKNOWN'));
            $rshq['oneclickdz_flow'][$from_id] = ['step' => 'home'];
            SETJSON($rshq);
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => __('flexy_bill_lookup_failed'),
                'reply_markup' => json_encode(['inline_keyboard' => [[['text' => __('flexy_back'), 'callback_data' => 'flexy|bills', 'style' => 'danger']]]])]);
            exit;
        }
        $transactionId = (string) ($discovery['data']['transactionId'] ?? '');
        if (!preg_match('/^[a-f0-9]{24}$/i', $transactionId)) {
            $rshq['oneclickdz_flow'][$from_id] = ['step' => 'home'];
            SETJSON($rshq);
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⚠️ لم يصل معرّف صالح للاستعلام من المزوّد. لم يتم خصم أي مبلغ.']);
            exit;
        }
        $rshq['oneclickdz_flow'][$from_id] = [
            'step' => 'bill_discovery_wait', 'partner' => 'SONELGAZ',
            'transaction_id' => $transactionId, 'discovery_ref' => $discoveryRef,
        ];
        SETJSON($rshq);
        bot('sendMessage', [
            'chat_id' => $chat_id,
            'text' => __('flexy_bill_lookup_sent', ['partner' => 'SONELGAZ']),
            'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => __('flexy_bill_refresh'), 'callback_data' => 'flexy|bill_poll|' . $transactionId]],
                [['text' => __('flexy_cancel'), 'callback_data' => 'flexy|bills', 'style' => 'danger']],
            ]]),
        ]);
        exit;
    } else {
        bot('sendMessage', ['chat_id' => $chat_id,
            'text' => "⚠️ تعذر مطابقة صيغة QR. أدخل بيانات الفاتورة يدويًا لإكمال الاستعلام.",
            'parse_mode' => 'HTML']);
        exit;
    }
}

if ($message !== null && $from_id && (string) ($rshq['mode'][$from_id] ?? '') === 'oneclickdz_bill_input') {
    $flow = $rshq['oneclickdz_flow'][$from_id] ?? [];
    $partner = (string) ($flow['partner'] ?? '');
    $fields = is_array($flow['fields'] ?? null) ? $flow['fields'] : [];
    $index = (int) ($flow['index'] ?? 0);
    if ($partner === '' || !isset($fields[$index]) || !is_array($flow['account'] ?? null)) {
        $rshq['mode'][$from_id] = null;
        $rshq['oneclickdz_flow'][$from_id] = ['step' => 'home'];
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⚠️ انتهت جلسة إدخال الفاتورة. ابدأ الاستعلام من جديد.']);
        exit;
    }
    $field = $fields[$index];
    $value = trim((string) $text);
    if ($value === '' || mb_strlen($value, 'UTF-8') > 100) {
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '❌ البيانات غير صالحة. أعد إدخال ' . __('flexy_bill_field_' . $field['key']) . '.']);
        exit;
    }
    if ($partner === 'ADE' && $field['key'] === 'electronic_payment_key') {
        $normalized = oneclickdz_ade_epk_normalize($value);
        if ($normalized === null) {
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => __('flexy_bill_invalid_epk')]);
            exit;
        }
        $value = $normalized;
    }
    if ($partner === 'SONELGAZ' && $field['key'] === 'amount_without_stamp') {
        try { oneclickdz_parse_dzd_centimes($value); }
        catch (Throwable $e) {
            bot('sendMessage', ['chat_id' => $chat_id, 'text' => __('flexy_bill_invalid_amount')]);
            exit;
        }
    }
    $flow['account'][$field['key']] = $value;
    $index++;
    if (isset($fields[$index])) {
        $flow['index'] = $index;
        $rshq['oneclickdz_flow'][$from_id] = $flow;
        SETJSON($rshq);
        bot('sendMessage', [
            'chat_id' => $chat_id,
            'text' => __('flexy_bill_enter_field', ['field' => __('flexy_bill_field_' . $fields[$index]['key'])]),
            'reply_markup' => json_encode(['inline_keyboard' => [[['text' => __('flexy_cancel'), 'callback_data' => 'flexy|bills', 'style' => 'danger']]]]),
        ]);
        exit;
    }
    $account = $flow['account'];
    $rshq['mode'][$from_id] = null;
    $rshq['oneclickdz_flow'][$from_id] = ['step' => 'bill_lookup_pending', 'partner' => $partner];
    SETJSON($rshq);
    if (!oneclickdz_bill_account_is_valid($partner, $account)) {
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => __('flexy_bill_invalid_data')]);
        exit;
    }
    if ($partner === 'SONELGAZ' && oneclickdz_api_environment() === 'SANDBOX'
        && !oneclickdz_sandbox_sonelgaz_invoice_is_test((string) ($account['invoice_number'] ?? ''))) {
        $rshq['oneclickdz_flow'][$from_id] = ['step' => 'home'];
        SETJSON($rshq);
        bot('sendMessage', [
            'chat_id' => $chat_id,
            'text' => "ℹ️ بيئة الاختبار لا تتحقق من فواتير سونلغاز الحقيقية. أي رقم غير مخصص للاختبار يعيد فاتورة افتراضية بقيمة 500 دج؛ أوقفنا الاستعلام قبل إرساله حتى لا نعرض نتيجة مضللة.\n\nلم يتم خصم أي مبلغ. استخدم رقم اختبار موثقًا أو أعد المحاولة بعد تفعيل الإنتاج والتحقق من المفتاح.",
            'reply_markup' => json_encode(['inline_keyboard' => [[['text' => __('flexy_back'), 'callback_data' => 'flexy|bills', 'style' => 'danger']]]]),
        ]);
        exit;
    }
    $discoveryRef = oneclickdz_new_reference('CR7DISC');
    $discovery = oneclickdz_bill_discover($partner, $account, $discoveryRef);
    if (empty($discovery['ok'])) {
        error_log('OneClickDZ bill discovery rejected: ' . (string) ($discovery['error_code'] ?? 'UNKNOWN'));
        $rshq['oneclickdz_flow'][$from_id] = ['step' => 'home'];
        SETJSON($rshq);
        bot('sendMessage', [
            'chat_id' => $chat_id,
            'text' => __('flexy_bill_lookup_failed'),
            'reply_markup' => json_encode(['inline_keyboard' => [[['text' => __('flexy_back'), 'callback_data' => 'flexy|bills', 'style' => 'danger']]]]),
        ]);
        exit;
    }
    $transactionId = (string) ($discovery['data']['transactionId'] ?? '');
    if (!preg_match('/^[a-f0-9]{24}$/i', $transactionId)) {
        $rshq['oneclickdz_flow'][$from_id] = ['step' => 'home'];
        SETJSON($rshq);
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⚠️ لم يصل معرّف صالح للاستعلام من المزوّد. لم يتم خصم أي مبلغ.']);
        exit;
    }
    $rshq['oneclickdz_flow'][$from_id] = [
        'step' => 'bill_discovery_wait', 'partner' => $partner,
        'transaction_id' => $transactionId, 'discovery_ref' => $discoveryRef,
    ];
    SETJSON($rshq);
    bot('sendMessage', [
        'chat_id' => $chat_id,
        'text' => __('flexy_bill_lookup_sent', ['partner' => $partner]),
        'reply_markup' => json_encode(['inline_keyboard' => [
            [['text' => __('flexy_bill_refresh'), 'callback_data' => 'flexy|bill_poll|' . $transactionId]],
            [['text' => __('flexy_cancel'), 'callback_data' => 'flexy|bills', 'style' => 'danger']],
        ]]),
    ]);
    exit;
}

if ($message !== null && $from_id && (string) ($rshq['mode'][$from_id] ?? '') === 'oneclickdz_mobile_phone') {
    $phone = oneclickdz_normalize_mobile((string) $text);
    if ($phone === null) {
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => __('flexy_phone_invalid')]);
        exit;
    }
    $operator = oneclickdz_mobile_operator($phone);
    $rshq['mode'][$from_id] = null;
    $rshq['oneclickdz_flow'][$from_id] = ['step' => 'mobile_type', 'phone' => $phone, 'operator' => $operator];
    SETJSON($rshq);
    // Only expose the regular and invoice plan types backed by documented v3 dynamicPlans.
    // GetMenu offers and international top-ups stay hidden until their exact supplier contracts are verified.
    $rows = [
        [['text' => __('flexy_mobile_regular'), 'callback_data' => 'flexy|mobile_regular']],
        [['text' => __('flexy_mobile_invoice'), 'callback_data' => 'flexy|mobile_invoice']],
    ];
    $rows[] = [['text' => __('flexy_back'), 'callback_data' => 'flexy|home', 'style' => 'danger']];
    bot('sendMessage', [
        'chat_id' => $chat_id,
        'text' => __('flexy_mobile_type_prompt', ['phone' => $phone, 'operator' => $operator]),
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => $rows]),
    ]);
    exit;
}

if ($data === 'service') {
    bot('answerCallbackQuery', ['callback_query_id' => $update->callback_query->id ?? '']);
    store_bootstrap($db);
    store_show_provider_categories($db, $rshq, $chat_id, $message_id, 'smm');
    exit;
}
if ($data === 'user_market') {
    store_bootstrap($db);
    store_callback($db, $rshq, $chat_id, $message_id, $from_id, 'st|home');
    exit;
}
if ($data !== null && in_array((string) $data, ['myrders', 'infotlb'], true)) {
    store_callback($db, $rshq, $chat_id, $message_id, $from_id, 'st|ord|0');
    exit;
}
// One-time USD recharge codes and referral links are restored independently
// from the retired points-only handlers below.
if ($data === 'hdia') {
    $rshq['mode'][$from_id] = 'wallet_recharge_code';
    SETJSON($rshq);
    bot('EditMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => "🎟 <b>كود الشحن</b>\n\n<blockquote>اكتب الكود وأرسله.</blockquote>",
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => [
            [['text' => '⬅️ رجوع', 'callback_data' => 'tobot']],
        ]]),
    ]);
    exit;
}
if ($data === 'hdiamk') {
    if (!isAdmin($kznn, $from_id) && (string) $chat_id !== (string) $joo) {
        bot('answerCallbackQuery', ['callback_query_id' => $update->callback_query->id ?? '', 'text' => 'هذا الخيار للإدارة فقط.', 'show_alert' => true]);
        exit;
    }
    $rshq['mode'][$from_id] = 'wallet_recharge_admin_amount';
    SETJSON($rshq);
    bot('EditMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => "🎟 <b>إنشاء كود شحن</b>\n\n" . ((($GLOBALS['ACTIVE_USER_CURRENCY'] ?? 'USD') === 'DZD') ? "أرسل قيمة الكود بالدينار. مثال: <code>1250</code>." : "أرسل قيمة الكود بالدولار. مثال: <code>5.00</code>.") . "\n\nسيُنشأ كود صالح لاستخدام واحد فقط.",
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => [
            [['text' => '⬅️ رجوع', 'callback_data' => 'gift_settings']],
        ]]),
    ]);
    exit;
}
$earlyMode = (string) ($rshq['mode'][$from_id] ?? '');
if ($message !== null && $from_id && $earlyMode === 'wallet_recharge_code') {
    $rshq['mode'][$from_id] = null;
    SETJSON($rshq);
    $db->commit();
    try {
        $redeemed = wallet_recharge_code_redeem($db, (int) $from_id, (string) $text);
        bot('sendMessage', [
            'chat_id' => $chat_id,
            'text' => "✅ <b>تم استخدام كود الشحن بنجاح!</b>\n\n💰 الرصيد المضاف: <b>" . wallet_format_display_currency((int) $redeemed['amount_cents']) . "</b>\n👛 رصيدك الحالي: <b>" . wallet_format_display_currency((int) $redeemed['balance_cents']) . "</b>",
            'parse_mode' => 'HTML',
        ]);
    } catch (DomainException $e) {
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '❌ الكود غير صحيح أو سبق استخدامه.']);
    } catch (Throwable $e) {
        error_log('Recharge code redemption failed: ' . $e->getMessage());
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '⚠️ تعذر استخدام الكود الآن. حاول لاحقًا أو تواصل مع الإدارة.']);
    }
    exit;
}
if ($message !== null && $from_id && $earlyMode === 'wallet_recharge_admin_amount') {
    $rshq['mode'][$from_id] = null;
    SETJSON($rshq);
    $db->commit();
    try {
        $amountCents = wallet_parse_display_amount_to_usd_cents((string) $text);
        $code = wallet_recharge_code_create($db, $amountCents, (int) $from_id);
        bot('sendMessage', [
            'chat_id' => $chat_id,
            'text' => "✅ <b>تم إنشاء كود شحن جديد</b>\n━━━━━━━━━━━━━━\n🏷 الكود: <code>" . htmlspecialchars($code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>\n💰 القيمة: <b>" . wallet_format_display_currency($amountCents) . "</b>\n🔒 الاستخدام: مرة واحدة فقط",
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => '📋 نسخ الكود', 'copy_text' => ['text' => $code]]],
                [['text' => '⬅️ رجوع للإدارة', 'callback_data' => 'gift_settings']],
            ]]),
        ]);
    } catch (Throwable $e) {
        bot('sendMessage', ['chat_id' => $chat_id, 'text' => '❌ قيمة غير صالحة. أرسل مبلغًا صحيحًا بعملة المحفظة الحالية.']);
    }
    exit;
}

// Current USD recharge-code administration must be handled before the legacy
// points callback guard below; old keyboards may reuse the gift_settings token.
if ($data === 'gift_settings') {
    $isRechargeAdmin = isAdmin($kznn, (int) $from_id)
        || (defined('OWNER_ID') && (int) OWNER_ID > 0 && (int) $from_id === (int) OWNER_ID);
    if (!$isRechargeAdmin) {
        bot('answerCallbackQuery', [
            'callback_query_id' => $update->callback_query->id ?? '',
            'text' => 'هذا القسم مخصص للإدارة فقط.',
            'show_alert' => true,
        ]);
        exit;
    }
    $rshq['mode'][$from_id] = null;
    SETJSON($rshq);
    bot('EditMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => "🎟 <b>إدارة أكواد شحن المحفظة</b>\n\nأنشئ كودًا بقيمة بعملة المحفظة الحالية، ويمكن للعميل استخدامه مرة واحدة لإضافة المبلغ إلى محفظته.",
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => [
            [['text' => '🎟 إنشاء كود شحن', 'callback_data' => 'hdiamk', 'style' => 'success']],
            [['text' => '⬅️ رجوع للإدارة', 'callback_data' => 'rshqG']],
        ]]),
    ]);
    exit;
}

// Retired points-only features: reject stale callbacks and pending text states.
$legacyPointCallback = $data !== null ? explode('|', (string) $data)[0] : '';
if ($data !== null && legacy_point_callback_is_blocked((string) $data)) {
    bot('answerCallbackQuery', [
        'callback_query_id' => $update->callback_query->id ?? '',
        'text' => 'هذا المسار المالي القديم غير متاح. استخدم المحفظة.',
        'show_alert' => true
    ]);
    if (in_array($legacyPointCallback, ['service', 'jooENT', 'type', 'YESS'], true)) {
        bot('sendMessage', [
            'chat_id' => $chat_id,
            'text' => 'هذه الخدمة القديمة غير متاحة. استخدم كتالوج المتجر الحالي من القائمة.'
        ]);
    }
    exit;
}
$legacyMode = (string) ($rshq['mode'][$from_id] ?? '');
if ($message !== null && $from_id && legacy_point_mode_is_blocked($legacyMode)) {
    $rshq['mode'][$from_id] = null;
    SETJSON($rshq);
    bot('sendMessage', [
        'chat_id' => $chat_id,
        'text' => 'هذه العملية القديمة غير متاحة. افتح المحفظة أو كتالوج المتجر.'
    ]);
    exit;
}
if ($message !== null && $from_id && (($modes['mode'][$from_id] ?? '') === 'tmoil-kilwa' || ($tmoil['sets'][$from_id]['to'] ?? '') === 'P1')) {
    $modes['mode'][$from_id] = null;
    unset($tmoil['sets'][$from_id]);
    SETJSON1($tmoil);
    SETJSON2($modes);
    bot('sendMessage', [
        'chat_id' => $chat_id,
        'text' => 'طلبات تمويل القنوات القديمة غير متاحة حاليًا.'
    ]);
    exit;
}
if ($data === 'canboso_shop') {
    bot('answerCallbackQuery', ['callback_query_id' => $update->callback_query->id ?? '']);
    store_bootstrap($db);
    store_show_provider_categories($db, $rshq, $chat_id, $message_id, 'canboso');
    exit;
}
if ($data !== null && in_array((string) $data, ['plus', 'transer', 'buy'], true)) {
    // Redirect stale Telegram keyboards away from legacy points collection,
    // transfers and top-ups; never execute those old balance mutations.
    $db->commit();
    $GLOBALS['store_cq_id'] = $update->callback_query->id ?? '';
    $legacyWalletAction = (string) $data === 'transer' ? 'history' : ((string) $data === 'buy' ? 'deposit' : 'home');
    wallet_callback($db, $rshq, (int) $chat_id, (int) $from_id, 'w|' . $legacyWalletAction);
    exit;
}
if ($data !== null && strpos((string) $data, 'w|') === 0) {
    // The main webhook transaction has locked legacy JSON rows. Release it
    // before wallet handlers start their own atomic ledger transactions.
    $db->commit();
    $GLOBALS['store_cq_id'] = $update->callback_query->id ?? '';
    $GLOBALS['wallet_callback_message_id'] = (int) ($update->callback_query->message->message_id ?? 0);
    $GLOBALS['wallet_callback_chat_id'] = (int) ($update->callback_query->message->chat->id ?? 0);
    wallet_callback($db, $rshq, (int) $chat_id, (int) $from_id, (string) $data);
    exit;
}
if ($message !== null && $from_id) {
    $giftAdminSession = cr7_free_gift_get_admin_session($db, (int)$from_id);
    if ($giftAdminSession !== null && !isAdmin($kznn, $from_id)) {
        cr7_free_gift_clear_admin_session($db, (int)$from_id);
        $giftAdminSession = null;
    }
    if ($giftAdminSession !== null) {
        // Stock entry writes must not remain inside the webhook's long transaction.
        $db->commit();
        $incomingStock = trim((string)($text ?? ''));
        if ($incomingStock === '/cancel') {
            cr7_free_gift_clear_admin_session($db, (int)$from_id);
            bot('sendMessage', ['chat_id'=>$chat_id,'text'=>'تم إلغاء إضافة المخزون.']);
            exit;
        }
        if ($incomingStock !== '') {
            $productKey = (string)$giftAdminSession['product_key'];
            $mode = (string)$giftAdminSession['delivery_mode'];
            $payload = [];
            $uses = 1;
            if ($productKey === 'netflix' && $mode === 'code') {
                $payload = ['code'=>$incomingStock];
            } elseif ($productKey === 'muse' && $mode === 'single') {
                $parts = array_map('trim', explode('|', $incomingStock, 2));
                if (count($parts) !== 2 || !filter_var($parts[0], FILTER_VALIDATE_EMAIL)) {
                    bot('sendMessage',['chat_id'=>$chat_id,'text'=>'صيغة غير صحيحة. أرسل: email | رابط الوصول للبريد']);
                    exit;
                }
                $payload = ['email'=>$parts[0], 'inbox_url'=>$parts[1]];
            } elseif ($productKey === 'canva' && $mode === 'personal_link') {
                $parts = array_map('trim', explode('|', $incomingStock, 2));
                if (count($parts) !== 2 || !filter_var($parts[0], FILTER_VALIDATE_EMAIL)) {
                    bot('sendMessage',['chat_id'=>$chat_id,'text'=>'صيغة غير صحيحة. أرسل: email | رابط الدعوة']);
                    exit;
                }
                $payload = ['email'=>$parts[0], 'invite_url'=>$parts[1]];
            } elseif ($productKey === 'canva' && $mode === 'code') {
                $payload = ['code'=>$incomingStock];
            } elseif ($productKey === 'canva' && $mode === 'shared_link') {
                $parts = array_map('trim', explode('|', $incomingStock, 2));
                if (count($parts) !== 2 || !ctype_digit($parts[0]) || (int)$parts[0] < 1 || (int)$parts[0] > 10000) {
                    bot('sendMessage',['chat_id'=>$chat_id,'text'=>'صيغة غير صحيحة. أرسل عدد الاستخدامات | الرابط']);
                    exit;
                }
                $uses = (int)$parts[0];
                $payload = ['shared_url'=>$parts[1]];
            }
            if (!$payload || in_array('', array_map('trim', $payload), true)) {
                bot('sendMessage',['chat_id'=>$chat_id,'text'=>'بيانات غير مكتملة. أعد إرسال البيانات بالصيغة المطلوبة.']);
                exit;
            }
            try {
                cr7_free_gift_add_stock($db, $productKey, $mode, $payload, (int)$from_id, $uses);
                cr7_free_gift_clear_admin_session($db, (int)$from_id);
                bot('sendMessage',['chat_id'=>$chat_id,'text'=>"✅ تمت إضافة المخزون بنجاح.\nالمنتج: ".cr7_free_gift_products()[$productKey]['title']."\nالكمية: ".$uses]);
            } catch (Throwable $e) {
                error_log('Free gift stock add failed: '.get_class($e));
                bot('sendMessage',['chat_id'=>$chat_id,'text'=>'تعذرت إضافة العنصر. تحقق من إعداد مفتاح التشفير وصحة البيانات ثم حاول مجدداً.']);
            }
            exit;
        }
    }
}
if ($message !== null && $from_id && (string)($rshq['mode'][$from_id] ?? '') === 'cr7_free_gift_canva_email') {
    $db->commit();
    $token = (string)($rshq['free_gift_canva_email_token'][$from_id] ?? '');
    $email = trim((string)($text ?? ''));
    if ($email === '/cancel') {
        if ($token !== '') cr7_free_gift_cancel_reservation($db,$token,(int)$from_id);
        $rshq['mode'][$from_id] = null;
        unset($rshq['free_gift_canva_email_token'][$from_id]);
        SETJSON($rshq);
        bot('sendMessage',['chat_id'=>$chat_id,'text'=>'تم إلغاء طلب Canva وإرجاع الدعوات إلى رصيدك.']);
        exit;
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        bot('sendMessage',['chat_id'=>$chat_id,'text'=>'البريد غير صالح. أرسل بريد Canva الصحيح فقط، مثل name@example.com، أو /cancel للإلغاء.']);
        exit;
    }
    try {
        if ($token === '' || !cr7_free_gift_submit_canva_email($db,$token,(int)$from_id,$email)) {
            throw new RuntimeException('CANVA_EMAIL_SUBMISSION_FAILED');
        }
        $rshq['mode'][$from_id] = null;
        unset($rshq['free_gift_canva_email_token'][$from_id]);
        SETJSON($rshq);
        $safeEmail = htmlspecialchars($email,ENT_QUOTES,'UTF-8');
        $adminText = "🎨 <b>طلب دعوة Canva جديد</b>\n\n👤 العميل: <a href=\"tg://user?id=".(int)$from_id."\">".htmlspecialchars((string)($name ?? 'عميل'),ENT_QUOTES,'UTF-8')."</a>\n🆔 ID: <code>".(int)$from_id."</code>\n📩 البريد: <code>".$safeEmail."</code>\n\nأرسل الدعوة يدوياً إلى هذا البريد من Canva، ثم اضغط تم إرسال الدعوة.";
        $adminMarkup = json_encode(['inline_keyboard'=>[[['text'=>'✅ تم إرسال الدعوة للعميل','callback_data'=>'cr7fg|fulfill|'.$token]]]],JSON_UNESCAPED_UNICODE);
        $adminIds = [];
        $adminsResult = $kznn->query("SELECT user_id FROM admins");
        if ($adminsResult) {
            while ($adminRow = $adminsResult->fetch_assoc()) $adminIds[] = (int)$adminRow['user_id'];
            $adminsResult->free();
        }
        if (defined('OWNER_ID')) $adminIds[] = (int)OWNER_ID;
        $adminNoticeCount = 0;
        foreach (array_unique(array_filter($adminIds)) as $adminId) {
            $adminNotice = bot('sendMessage',['chat_id'=>$adminId,'text'=>$adminText,'parse_mode'=>'HTML','reply_markup'=>$adminMarkup]);
            if ($adminNotice->ok ?? false) $adminNoticeCount++;
        }
        if ($adminNoticeCount > 0) {
            bot('sendMessage',['chat_id'=>$chat_id,'text'=>"✅ تم استلام بريدك بنجاح.\n\n📩 البريد: <code>".$safeEmail."</code>\n\nسترسل لك الإدارة دعوة Canva يدوياً إلى هذا البريد. سنخبرك هنا بعد تأكيد إرسال الدعوة.",'parse_mode'=>'HTML']);
        } else {
            bot('sendMessage',['chat_id'=>$chat_id,'text'=>'⚠️ تم حفظ بريدك، لكن تعذر إيصال إشعار الطلب إلى الإدارة الآن. تواصل مع الدعم حتى لا يتأخر إرسال الدعوة.']);
        }
    } catch (Throwable $e) {
        error_log('Canva manual invitation request failed: '.get_class($e));
        bot('sendMessage',['chat_id'=>$chat_id,'text'=>'تعذر تسجيل طلبك حالياً. حاول مرة أخرى أو أرسل /cancel.']);
    }
    exit;
}
if ($message !== null && $from_id) {
    $db->commit();
    if (fox_handle($db, $rshq, (int) $chat_id, (int) $message_id, (int) $from_id, null, is_string($text) ? $text : null)) exit;
    $db->begin_transaction();
}
if ($message !== null && $from_id) {
    // Start message: /start bypasses wallet flow to always show main menu
    if ($text !== null && strpos($text, "/start") === 0) {
        // Fall through - /start handler below will process it
    } else {
        // Wallet flows may open their own transactions; do not nest them inside
        // the long-lived webhook transaction started during bootstrap.
        $db->commit();
        if (wallet_message($db, $rshq, $message, (int) $chat_id, (int) $from_id)) {
            exit;
        }
        $db->begin_transaction();
    }
}
store_bootstrap($db);
store_tick($db, $rshq);
if ($data !== null && (string)$data === 'cr7level|home') {
    if (!cr7_auth_is_logged_in($db, (int)$from_id)) {
        bot('answerCallbackQuery',['callback_query_id'=>$update->callback_query->id ?? '','text'=>__('auth_login_required'),'show_alert'=>true]);
        cr7_auth_send_welcome((int)$chat_id);
        exit;
    }
    $db->commit();
    try {
        $levelStats = cr7_levels_get_summary($db, (int)$from_id);
    } catch (Throwable $e) {
        error_log('[cr7-levels] summary failed: ' . get_class($e));
        bot('answerCallbackQuery',['callback_query_id'=>$update->callback_query->id ?? '','text'=>($GLOBALS['ACTIVE_USER_LANG'] ?? 'ar') === 'en' ? 'Levels are temporarily unavailable.' : 'نظام المستويات غير متاح مؤقتاً.','show_alert'=>true]);
        cr7_auth_send_main_menu((int)$chat_id,(int)$from_id);
        exit;
    }
    $currentLevel = $levelStats['level'];
    $baseLevel = $levelStats['base_level'];
    $spentText = wallet_format_display_currency((int)$levelStats['spend_cents']);
    $points = number_format((int)$levelStats['total_points']);
    $purchasePoints = number_format((int)$levelStats['purchase_points']);
    $bonusPoints = number_format((int)$levelStats['bonus_points']);
    $levelNames = '⚪ Default  →  🥉 Bronze  →  🥈 Silver  →  🥇 Gold  →  💎 Platinum';
    $threshold20 = wallet_format_display_currency(2000);
    $threshold100 = wallet_format_display_currency(10000);
    $threshold250 = wallet_format_display_currency(25000);
    $threshold500 = wallet_format_display_currency(50000);
    $thresholdsAr = "Default: أقل من {$threshold20}\nBronze: {$threshold20}\nSilver: {$threshold100}\nGold: {$threshold250}\nPlatinum: {$threshold500}";
    $thresholdsEn = "Default: under {$threshold20}\nBronze: {$threshold20}\nSilver: {$threshold100}\nGold: {$threshold250}\nPlatinum: {$threshold500}";
    $inactiveDays = (int)$levelStats['inactive_days'];
    $hasPurchase = (string)$levelStats['last_purchase'] !== '';
    $downgradeAr = !$hasPurchase
        ? "لم تسجل مشتريات مكتملة بعد."
        : ($inactiveDays >= 30
            ? "مرّ {$inactiveDays} يوماً منذ آخر شراء مكتمل؛ تم خفض المستوى درجة واحدة عن كل 30 يوماً من دون شراء."
            : "آخر شراء مكتمل منذ {$inactiveDays} يوماً. يبدأ خفض المستوى بعد 30 يوماً دون شراء، ثم درجة واحدة كل 30 يوماً.");
    $downgradeEn = !$hasPurchase
        ? "No completed purchases have been recorded yet."
        : ($inactiveDays >= 30
            ? "{$inactiveDays} days have passed since your last completed purchase. Your rank drops by one tier for every 30 days without a purchase."
            : "Your last completed purchase was {$inactiveDays} days ago. Downgrades start after 30 days without a purchase, then one tier every 30 days.");
    $levelText = "🏆 <b>نظام مستويات CR7 STORE</b>\n\n"
        . "🎖 مستواك الحالي: <b>".$currentLevel['emoji']." ".$currentLevel['name']."</b>\n"
        . (($currentLevel['key'] !== $baseLevel['key']) ? "📊 مستواك حسب إجمالي الإنفاق قبل احتساب الخمول: <b>".$baseLevel['name']."</b>\n" : '')
        . "💳 إجمالي المشتريات الناجحة: <b>".$spentText."</b>\n"
        . "⭐ نقاط المشتريات: <b>".$purchasePoints." PTS</b>\n"
        . "🎁 مكافآت الترقيات: <b>".$bonusPoints." PTS</b>\n"
        . "✨ مجموع نقاطك: <b>".$points." PTS</b>\n\n"
        . "<b>حدود المستويات حسب إجمالي المشتريات</b>\n".$thresholdsAr."\n\n"
        . "<b>مكافأة الترقية لمرة واحدة لكل مستوى</b>\n🥉 Bronze: 100 PTS\n🥈 Silver: 250 PTS\n🥇 Gold: 500 PTS\n💎 Platinum: 1,000 PTS\n\n"
        . $downgradeAr."\n"
        . "النقاط دائمة ولا تنتهي صلاحيتها. تُحتسب نقطة واحدة عن كل دولار كامل متراكم من المشتريات المكتملة فقط؛ لا نقاط على شحن المحفظة أو الطلبات الفاشلة. مكافأة كل مستوى لا تتكرر بعد إعادة الوصول إليه.";
    if (($GLOBALS['ACTIVE_USER_LANG'] ?? 'ar') === 'en') {
        $levelText = "🏆 <b>CR7 STORE Levels</b>\n\n"
            . "🎖 Current level: <b>".$currentLevel['emoji']." ".$currentLevel['name']."</b>\n"
            . (($currentLevel['key'] !== $baseLevel['key']) ? "📊 Lifetime-spend level before inactivity: <b>".$baseLevel['name']."</b>\n" : '')
            . "💳 Total successful purchases: <b>".$spentText."</b>\n"
            . "⭐ Purchase points: <b>".$purchasePoints." PTS</b>\n"
            . "🎁 Promotion rewards: <b>".$bonusPoints." PTS</b>\n"
            . "✨ Total points: <b>".$points." PTS</b>\n\n"
            . "<b>Level thresholds (lifetime successful spend)</b>\n".$thresholdsEn."\n\n"
            . "<b>One-time promotion rewards per level</b>\n🥉 Bronze: 100 PTS\n🥈 Silver: 250 PTS\n🥇 Gold: 500 PTS\n💎 Platinum: 1,000 PTS\n\n"
            . $downgradeEn."\n"
            . "PTS never expire. Earn 1 PTS for each fully accumulated USD spent on completed purchases only; wallet top-ups and failed orders earn no points. Each level reward is granted only once, even if you reach that level again.";
    }
    bot('answerCallbackQuery',['callback_query_id'=>$update->callback_query->id ?? '']);
    bot('EditMessageText',['chat_id'=>$chat_id,'message_id'=>$message_id,'text'=>$levelText,'parse_mode'=>'HTML',
        'reply_markup'=>json_encode(['inline_keyboard'=>[
            [['text'=>($GLOBALS['ACTIVE_USER_LANG'] ?? 'ar') === 'en' ? '⬅️ Main menu' : '⬅️ القائمة الرئيسية','callback_data'=>'cr7level|back']]
        ]],JSON_UNESCAPED_UNICODE)]);
    exit;
}
if ($data !== null && (string)$data === 'cr7level|back') {
    bot('answerCallbackQuery',['callback_query_id'=>$update->callback_query->id ?? '']);
    cr7_auth_send_main_menu((int)$chat_id,(int)$from_id);
    exit;
}

if ($data !== null && strpos((string) $data, "st|") === 0) {
    $GLOBALS['store_cq_id'] = $update->callback_query->id ?? '';
    store_callback($db, $rshq, $chat_id, $message_id, $from_id, (string) $data);
    exit;
}
if ($text !== null && $from_id) {
    if (store_message($db, $rshq, $text, $chat_id, $from_id)) {
        exit;
    }
}
/* ======================================================== */


define('BACKUP_ADMIN', OWNER_ID);
define('BACKUP_DIR', __DIR__ . '/kilwa/backups/');
// Backup encryption keys are supplied only through the host environment.
if (is_link(BACKUP_DIR)) {
    error_log('Backup directory must not be a symbolic link.');
} else {
    if (!is_dir(BACKUP_DIR) && !mkdir(BACKUP_DIR, 0700, true) && !is_dir(BACKUP_DIR)) {
        error_log('Unable to create backup directory.');
    }
    if (is_dir(BACKUP_DIR)) {
        @chmod(BACKUP_DIR, 0700);
    }
}

require_once __DIR__ . '/backup_crypto.php';

require_once __DIR__ . '/backup_security.php';

function backup_directory_is_safe(): bool {
    if (!is_dir(BACKUP_DIR) || is_link(BACKUP_DIR) || !is_writable(BACKUP_DIR)) { return false; }
    @chmod(BACKUP_DIR, 0700);
    $permissions = @fileperms(BACKUP_DIR);
    return $permissions !== false && (($permissions & 0777) === 0700);
}


function create_backup() {
global $db, $rshq, $tmoil, $modes, $joo, $timer;
if (!backup_directory_is_safe()) {
    throw new RuntimeException('مجلد النسخ الاحتياطية غير متاح أو غير آمن.');
}
if (!is_string(BACKUP_ENCRYPTION_KEY) || strlen(BACKUP_ENCRYPTION_KEY) < 32) {
    throw new RuntimeException('مفتاح تشفير النسخ الاحتياطية غير مضبوط بشكل صحيح.');
}

$backup_data = [];
$tables = ['rshq_data', 'tmoil_data', 'modes_data', 'joo_data', 'timer_data'];

foreach ($tables as $table) {
$result = $db->query("SELECT * FROM `$table`");
if (!$result) {
    throw new RuntimeException('تعذر قراءة جدول النسخ الاحتياطية: ' . $table);
}
$table_data = [];
while ($row = $result->fetch_assoc()) {
$table_data[] = $row;
}
$backup_data[$table] = $table_data;
}

$backup_data['metadata'] = [
'backup_time' => date('Y-m-d H:i:s'),
'bot_id' => IDBot,
'bot_username' => USR_BOT,
'db_version' => '1.0'
];
$json_data = json_encode($backup_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
$encrypted = encrypt_backup_data($json_data, BACKUP_ENCRYPTION_KEY);
$backup_filename = BACKUP_DIR . 'backup_' . date('Y-m-d_H-i-s') . '_' . bin2hex(random_bytes(6)) . '_' . IDBot . '.enc';
$written = file_put_contents($backup_filename, $encrypted, LOCK_EX);
if ($written === false || $written !== strlen($encrypted)) {
    if (file_exists($backup_filename)) { unlink($backup_filename); }
    throw new RuntimeException('تعذر حفظ ملف النسخة الاحتياطية.');
}
if (!@chmod($backup_filename, 0600) || ((@fileperms($backup_filename) ?: 0) & 0777) !== 0600) {
    @unlink($backup_filename);
    throw new RuntimeException('تعذر تأمين صلاحيات ملف النسخة الاحتياطية.');
}
clean_old_backups();

return [
'file' => $backup_filename,
'size' => $written,
'time' => date('Y-m-d H:i:s')
];
}
function send_backup_to_admin($admin_id, $backup_info) {
global $usrbot;
if (!is_numeric($admin_id) || (int) $admin_id <= 0 || !is_file($backup_info['file'] ?? '')) {
    throw new RuntimeException('وجهة إرسال النسخة الاحتياطية أو الملف غير صالح.');
}
$backup_file = $backup_info['file'];
$file_size = round($backup_info['size'] / 1024, 2);

$caption = "🔐 *نسخة احتياطية جديدة*\n\n"
 . "📅 التاريخ: " . $backup_info['time'] . "\n"
 . "📦 حجم الملف: {$file_size} KB\n"
 . "🤖 البوت: @{$usrbot}\n"
 . "🔒 الملف مشفر ومُتحقق من سلامته (AES-256-GCM)\n\n"
 . "⚠️ *تنبيه:* لا تشارك هذا الملف مع أي شخص!";

$send = bot('sendDocument', [
'chat_id' => $admin_id,
'document' => new CURLFile($backup_file),
'caption' => $caption,
  //  'parse_mode' => 'markdown'
]);
if (is_object($send) && ($send->ok ?? false) === true && is_file($backup_file)) {
    unlink($backup_file);
}
}
function restore_backup_from_file($file_path, $admin_id) {
global $db, $API_KEY;
if (!backup_directory_is_safe()) {
    return ['success' => false, 'message' => 'مجلد الاستعادة غير متاح أو غير آمن.'];
}
if (!is_string($file_path) || !is_file($file_path) || is_link($file_path)) {
    return ['success' => false, 'message' => 'ملف النسخة الاحتياطية غير موجود.'];
}
$fileSize = filesize($file_path);
if ($fileSize === false || $fileSize < 1 || $fileSize > 20 * 1024 * 1024) {
    return ['success' => false, 'message' => 'حجم النسخة الاحتياطية غير صالح أو يتجاوز الحد المسموح (20 MB).'];
}
$encrypted_data = file_get_contents($file_path);
if (!is_string($encrypted_data) || $encrypted_data === '') {
    return ['success' => false, 'message' => 'فشل قراءة الملف'];
}
$restoreKeys = array_values(array_unique(array_filter([
    (string) BACKUP_ENCRYPTION_KEY,
    (string) BACKUP_LEGACY_ENCRYPTION_KEY,
], static fn($key) => $key !== '')));
$backup_data = null;
foreach ($restoreKeys as $restoreKey) {
    $candidate = decrypt_backup_data($encrypted_data, $restoreKey);
    if (!is_string($candidate) || $candidate === '') { continue; }
    try {
        $candidateData = json_decode($candidate, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        continue;
    }
    if (!is_array($candidateData) || !isset($candidateData['metadata']['bot_id'])) { continue; }
    $backup_data = $candidateData;
    break;
}
if (!is_array($backup_data)) {
    return ['success' => false, 'message' => 'تعذر فك النسخة الاحتياطية أو التحقق من سلامتها.'];
}
if ((string) $backup_data['metadata']['bot_id'] !== (string) IDBot) {
    return ['success' => false, 'message' => 'هذه النسخة الاحتياطية لبوت آخر!'];
}
if (!backup_validate_payload($backup_data, (string) IDBot)) {
    return ['success' => false, 'message' => 'محتوى النسخة الاحتياطية غير مكتمل أو غير صالح أو لا يخص هذا البوت.'];
}
$renamed = false;
try {
    require_once __DIR__ . '/backup_restore.php';
    backup_restore_tables($db, $backup_data, ['rshq_data', 'tmoil_data', 'modes_data', 'joo_data', 'timer_data']);
    $renamed = true;
    global $rshq, $tmoil, $modes, $joo, $timer;
    $rshq = getData($db, 'rshq_data', 'rshq') ?: [];
    $tmoil = getData($db, 'tmoil_data', 'tmoil') ?: [];
    $modes = getData($db, 'modes_data', 'modes') ?: [];
    $joo = getData($db, 'joo_data', 'joo') ?: [];
    $timer = getData($db, 'timer_data', 'timer') ?: [];
    return ['success' => true, 'message' => 'تم استعادة النسخة الاحتياطية بنجاح!'];
} catch (Throwable $e) {
    error_log('Backup restore failed: ' . $e->getMessage());
    return ['success' => false, 'message' => $renamed
        ? 'تم تبديل الجداول، لكن تعذر تحديث ذاكرة التطبيق؛ راجع سجل الخادم وأعد تحميل الخدمة.'
        : 'فشلت الاستعادة قبل تبديل الجداول الحالية؛ راجع سجل الخادم.'];
}
}


function clean_old_backups() {
if (!backup_directory_is_safe()) { return 0; }
$backups = glob(BACKUP_DIR . 'backup_*.enc') ?: [];
$backups = array_values(array_filter($backups, static fn($file) => is_file($file) && !is_link($file)));
if (count($backups) > 20) {
usort($backups, function($a, $b) {
return filemtime($a) - filemtime($b);
});
$to_delete = array_slice($backups, 0, count($backups) - 20);
foreach ($to_delete as $file) {
    if (is_file($file) && !is_link($file)) { @unlink($file); }
}
}
return count(glob(BACKUP_DIR . 'backup_*.enc') ?: []);
}





if (isset($update->message->document)
    && backup_is_private_admin($kznn, $from_id, $chat_id, $update->message->chat->type ?? '')) {
$document = $update->message->document;
$file_name = $document->file_name;
$file_id = $document->file_id;

if (pathinfo($file_name, PATHINFO_EXTENSION) == 'enc') {
$file_info = bot('getFile', ['file_id' => $file_id]);
if ($file_info && ($file_info->ok ?? false) === true && isset($file_info->result->file_path)
    && (int) ($document->file_size ?? 0) > 0 && (int) $document->file_size <= 20 * 1024 * 1024
    && backup_directory_is_safe()) {
$file_url = "https://api.telegram.org/file/bot" . API_KEY . "/" . $file_info->result->file_path;
$temp_file = BACKUP_DIR . 'temp_restore_' . bin2hex(random_bytes(12)) . '.enc';
$file_content = false;
if (is_string($file_url) && str_starts_with($file_url, 'https://api.telegram.org/file/bot')) {
    $ch = curl_init($file_url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_MAXREDIRS => 0,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    ]);
    $downloaded = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $downloadSize = is_string($downloaded) ? strlen($downloaded) : 0;
    curl_close($ch);
    if (is_string($downloaded) && $httpCode === 200 && $downloadSize > 0 && $downloadSize <= 20 * 1024 * 1024) {
        $file_content = $downloaded;
    }
}
if (is_string($file_content) && file_put_contents($temp_file, $file_content, LOCK_EX) === strlen($file_content)
    && @chmod($temp_file, 0600) && (((@fileperms($temp_file) ?: 0) & 0777) === 0600)) {
    $restore_result = restore_backup_from_file($temp_file, OWNER_ID);
if ($restore_result['success']) {
bot('sendMessage', [
'chat_id' => $chat_id,
'text' => "✅ *{$restore_result['message']}*\n\nتمت استعادة قاعدة البيانات بنجاح!",
'parse_mode' => 'markdown'
]);
bot('sendMessage', [
'chat_id' => OWNER_ID,
'text' => "⚠️ *تنبيه: تم استعادة نسخة احتياطية*\n\n📅 التاريخ: " . date('Y-m-d H:i:s') . "\n👤 بواسطة: [$name](tg://user?id=$from_id)\n📁 الملف: $file_name",
'parse_mode' => 'markdown'
]);
} else {
bot('sendMessage', [
'chat_id' => $chat_id,
'text' => "❌ *فشل الاستعادة*\n\n{$restore_result['message']}",
'parse_mode' => 'markdown'
]);
}
unlink($temp_file);
} else {
    if (is_file($temp_file)) { @unlink($temp_file); }
    bot('sendMessage', [
        'chat_id' => $chat_id,
        'text' => "❌ فشل تحميل ملف النسخة الاحتياطية أو تأمين الملف المؤقت"
    ]);
}
}
} else {
}
}

if ($data == "backup_panel" && backup_is_private_admin($kznn, $from_id, $chat_id, $update->callback_query->message->chat->type ?? '')) {
$backup_buttons = [
'inline_keyboard' => [
[['text' => "📦 إنشاء نسخة احتياطية فورية", 'callback_data' => "create_backup_now"]],
[['text' => "📊 معلومات النسخ الاحتياطية", 'callback_data' => "backup_info"]],
[['text' => "🗑️ تنظيف النسخ القديمة", 'callback_data' => "clean_backups_now"]],
[['text' => "⬅️ رجوع", 'callback_data' => "rshqG"]]
]
];

$backups_list = glob(BACKUP_DIR . 'backup_*.enc') ?: [];
$backups_list = array_values(array_filter($backups_list, static fn($file) => is_file($file) && !is_link($file)));
$backups_count = count($backups_list);
$total_size = 0;
foreach ($backups_list as $file) {
$total_size += filesize($file);
}
$total_size_mb = round($total_size / 1048576, 2);

bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*🔐 إدارة النسخ الاحتياطية*\n\n"
. "📦 عدد النسخ المحفوظة: {$backups_count}\n"
. "💾 الحجم الإجمالي: {$total_size_mb} MB\n"
. "⏰ آخر نسخة: " . (!empty($backups_list) ? date('Y-m-d H:i:s', (int) max(array_map('filemtime', $backups_list))) : 'لا يوجد') . "\n\n"
. "🔒 *ملاحظة:* النسخ الجديدة مشفرة بنظام AES-256-GCM\n"
. "📌 لإستعادة نسخة: أرسل ملف النسخة (.enc) للبوت",
'parse_mode' => 'markdown',
'reply_markup' => json_encode($backup_buttons)
]);
}

if ($data == "create_backup_now" && backup_is_authorized_admin($kznn, $from_id) && (int) $chat_id === (int) $from_id) {
try {
    $backup_info = create_backup();
    send_backup_to_admin(OWNER_ID, $backup_info);
} catch (Throwable $backupError) {
    error_log('Backup creation failed: ' . $backupError->getMessage());
    bot('EditMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => "❌ تعذر إنشاء النسخة الاحتياطية. تحقق من إعدادات الخادم ومفتاح التشفير.",
        'reply_markup' => json_encode(['inline_keyboard' => [[['text' => "⬅️ رجوع", 'callback_data' => "backup_panel"]]]])
    ]);
    exit;
}

bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "✅ *تم إنشاء نسخة احتياطية جديدة*\n\n📅 التاريخ: " . $backup_info['time'] . "\n📦 الحجم: " . round($backup_info['size'] / 1024, 2) . " KB\n\nتم إرسال النسخة إلى الأدمن",
'parse_mode' => 'markdown',
'reply_markup' => json_encode(['inline_keyboard' => [[['text' => "⬅️ رجوع", 'callback_data' => "backup_panel"]]]])
]);
}

if ($data == "clean_backups_now" && backup_is_authorized_admin($kznn, $from_id) && (int) $chat_id === (int) $from_id) {
clean_old_backups();
$remaining = count(glob(BACKUP_DIR . 'backup_*.enc'));

bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "✅ *تم تنظيف النسخ القديمة*\n\n📦 عدد النسخ المتبقية: {$remaining}\n🗑️ تم حذف النسخ التي تزيد عن 20",
'parse_mode' => 'markdown',
'reply_markup' => json_encode(['inline_keyboard' => [[['text' => "⬅️ رجوع", 'callback_data' => "backup_panel"]]]])
]);
}

if ($data == "backup_info" && backup_is_authorized_admin($kznn, $from_id) && (int) $chat_id === (int) $from_id) {
$backups = glob(BACKUP_DIR . 'backup_*.enc') ?: [];
$backups = array_values(array_filter($backups, static fn($file) => is_file($file) && !is_link($file)));
$backup_list = "";
$count = 0;
rsort($backups);

foreach ($backups as $backup) {
$count++;
$backup_time = date('Y-m-d H:i:s', filemtime($backup));
$size = round(filesize($backup) / 1024, 2);
$backup_list .= "📁 `" . basename($backup) . "`\n   📅 $backup_time | 📦 {$size} KB\n\n";
if ($count >= 10) break; 
}

if (empty($backup_list)) {
$backup_list = "لا توجد نسخ احتياطية";
}

bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*📊 معلومات النسخ الاحتياطية*\n\n"
. "📦 آخر 10 نسخ:\n\n{$backup_list}\n"
. "🔒 *طريقة الاستعادة:*\n"
. "1️⃣ أرسل ملف النسخة الاحتياطية (.enc) للبوت\n"
. "2️⃣ انتظر تأكيد الاستعادة\n"
. "3️⃣ سيتم إعادة تشغيل البيانات تلقائياً",
'parse_mode' => 'markdown',
'reply_markup' => json_encode(['inline_keyboard' => [[['text' => "⬅️ رجوع", 'callback_data' => "backup_panel"]]]])
]);
}


$adm = [
'inline_keyboard'=>[
[['text'=>"الاعدادات العامة ️",'callback_data'=>"general_settings"]],
[['text'=>"قسم الشحن التلقائي 💳",'callback_data'=>"auto_charge_settings"]],
[['text'=>"قسم الرشق",'callback_data'=>"qsmsa"]],
[['text'=>"إدارة متجر Canboso",'callback_data'=>"st|a|canboso"]],

[['text'=>"إدارة مزود الرشق SMM",'callback_data'=>"smm_panel"]],
[['text'=>"إدارة المحفظة",'callback_data'=>"member_control"]],
[['text'=>"🎟 أكواد الشحن",'callback_data'=>"gift_settings",'style'=>'success']],
[['text'=>"قنوات البوت ",'callback_data'=>"admin_bot_channels"]],
[['text'=>"🛒 إدارة المتجر",'callback_data'=>"st|a"],['text'=>"النسخ الاحطياطي",'callback_data'=>"backup_panel"]],
[['text'=>'رجوع' ,'callback_data'=>"setting"]],
]
];
$general_settings = [
'inline_keyboard'=>[
[['text'=>"العملة المعتمدة: USD",'callback_data'=>"auto_charge_settings"],['text'=>"التحويلات القديمة (متوقفة)",'callback_data'=>"sAKTHAR"]],
[['text'=>"قناة الإثباتات القديمة (متوقفة)",'callback_data'=>"sCh"]],
[['text'=>"تعيين اسم البوت 🏷️",'callback_data'=>"setname"]],
[['text'=>"تعيين كليشه الشروط ",'callback_data'=>"settext"],['text'=>"تعيين كليشه الشراء ",'callback_data'=>"setbuy"]],
[['text'=>"كليشه الاثبات في القنوات ",'callback_data'=>"set_channel_proof"]],
[['text'=>'رجوع' ,'callback_data'=>"rshqG"]],
]
];
$funding_settings = [
'inline_keyboard'=>[
[['text'=>"فتح التمويل 🔓",'callback_data'=>"funding_toggle_on"], ['text'=>"قفل التمويل 🔒",'callback_data'=>"funding_toggle_off"]],
[['text'=>"تعيين شروط التمويل 📜",'callback_data'=>"set_funding_terms"]],
[['text'=>"تعيين ادنى حد للتمويل 🔻",'callback_data'=>"set_min_funding"]],
[['text'=>"تعيين سعر العضو 💰",'callback_data'=>"set_funding_price"]],
[['text'=>"ادارة قنوات التمويل ",'callback_data'=>"admin_funding_panel"]],
[['text'=>"الاستعلام عن قناة ",'callback_data'=>"query_funding_channel"]],
[['text'=>'رجوع' ,'callback_data'=>"rshqG"]],
]
];
$gift_settings = [
'inline_keyboard'=>[
[['text'=>'🎟 إنشاء كود شحن','callback_data'=>"hdiamk",'style'=>'success']],
[['text'=>'رجوع' ,'callback_data'=>"rshqG"]],
]
];
$member_control = [
'inline_keyboard'=>[
[['text'=>"اضافه او خصم رصيد ➕➖",'callback_data'=>"coins"]],

[['text'=>"معلومات العضو 📋",'callback_data'=>"member_info"]],
[['text'=>"اخر 5 طلبات للعضو 📝",'callback_data'=>"member_orders"]],
[['text'=>'رجوع' ,'callback_data'=>"rshqG"]],
]
];




if(!isset($rshq['asia_stats'])) $rshq['asia_stats'] = ['attempts'=>0, 'users_attempted'=>[], 'completed'=>0, 'users_completed'=>[], 'total_iqd'=>0, 'total_points'=>0];
if(!isset($rshq['stars_stats'])) $rshq['stars_stats'] = ['attempts'=>0, 'users_attempted'=>[], 'completed'=>0, 'users_completed'=>[], 'total_stars'=>0];

if($data == "auto_charge_settings"){
    $keys = [
        'inline_keyboard' => [
            [['text' => "إعدادات الشحن اسياسيل 🔴", 'callback_data' => "asia_charge_settings"]],
            [['text' => "إعدادات الشحن نجوم ⭐", 'callback_data' => "stars_charge_settings"]],
            [['text' => "رجوع ⬅️", 'callback_data' => "general_settings"]]
        ]
    ];
    bot('EditMessageText',[
        'chat_id'=>$chat_id,
        'message_id'=>$message_id,
        'text'=>"💳 *مرحباً بك في قسم الشحن التلقائي*\n\nاختر وسيلة الدفع التي تريد إدارتها من الأسفل:",
        'parse_mode'=>"markdown",
        'reply_markup'=>json_encode($keys)
    ]);
}

if($data == "toggle_asia_status"){ $rshq['asia_settings']['status'] = ($rshq['asia_settings']['status'] ?? 'on') == 'on' ? 'off' : 'on'; SETJSON($rshq); $data = "asia_charge_settings"; }
if($data == "toggle_asia_success"){ $rshq['asia_settings']['success_notif'] = ($rshq['asia_settings']['success_notif'] ?? 'on') == 'on' ? 'off' : 'on'; SETJSON($rshq); $data = "asia_charge_settings"; }
if($data == "toggle_asia_fail"){ $rshq['asia_settings']['fail_notif'] = ($rshq['asia_settings']['fail_notif'] ?? 'on') == 'on' ? 'off' : 'on'; SETJSON($rshq); $data = "asia_charge_settings"; }

if($data == "asia_charge_settings"){
    $status = ($rshq['asia_settings']['status'] ?? 'on') == "on" ? "✅ مفعل" : "❌ معطل";
    $fail_notif = ($rshq['asia_settings']['fail_notif'] ?? 'on') == "on" ? "✅" : "❌";
    $success_notif = ($rshq['asia_settings']['success_notif'] ?? 'on') == "on" ? "✅" : "❌";
    
    $keys = [
        'inline_keyboard' => [
            [['text' => "حالة الشحن: $status", 'callback_data' => "toggle_asia_status"]],
            [['text' => "رقم المستلم 📱", 'callback_data' => "set_asia_number"], ['text' => "سعر النقاط 💰", 'callback_data' => "set_asia_points"]],
            [['text' => "الحد الأدنى 🔽", 'callback_data' => "set_asia_min"], ['text' => "الحد الأقصى 🔼", 'callback_data' => "set_asia_max"]],
            [['text' => "إشعار الدفع: $success_notif", 'callback_data' => "toggle_asia_success"], ['text' => "إشعار الفشل: $fail_notif", 'callback_data' => "toggle_asia_fail"]],
            [['text' => "📊 إحصائيات الدفع", 'callback_data' => "asia_charge_stats"]],
            [['text' => "رجوع ⬅️", 'callback_data' => "auto_charge_settings"]]
        ]
    ];
    bot('EditMessageText',[
        'chat_id'=>$chat_id,
        'message_id'=>$message_id,
        'text'=>"🔴 *إعدادات الشحن التلقائي عبر آسياسيل*\n\nالرقم: `".($rshq['asia_settings']['receive_number'] ?? "غير محدد")."`\nسعر النقاط: `".($rshq['asia_settings']['points_per_asia'] ?? 1)."` نقطة لكل دينار\nالحد الأدنى: `".($rshq['asia_settings']['min'] ?? 1)."`\nالحد الأقصى: `".($rshq['asia_settings']['max'] ?? 60)."`",
        'parse_mode'=>"markdown",
        'reply_markup'=>json_encode($keys)
    ]);
}

$asia_inputs = ['set_asia_number'=>'رقم الاستلام', 'set_asia_points'=>'سعر النقاط', 'set_asia_min'=>'الحد الأدنى', 'set_asia_max'=>'الحد الأقصى'];
if(isset($asia_inputs[$data])){
    bot('EditMessageText',['chat_id'=>$chat_id,'message_id'=>$message_id,'text'=>"📌 أرسل ".$asia_inputs[$data]." الجديد الآن (بالأرقام فقط):",'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>"رجوع ⬅️",'callback_data'=>"asia_charge_settings"]]]])]);
    $rshq['mode'][$from_id] = $data;
    SETJSON($rshq);
}
if($text && in_array($rshq['mode'][$from_id] ?? '', array_keys($asia_inputs))){
    $mode = $rshq['mode'][$from_id];
    if($mode == 'set_asia_number') $rshq['asia_settings']['receive_number'] = $text;
    elseif($mode == 'set_asia_points' && is_numeric($text)) $rshq['asia_settings']['points_per_asia'] = $text;
    elseif($mode == 'set_asia_min' && is_numeric($text)) $rshq['asia_settings']['min'] = $text;
    elseif($mode == 'set_asia_max' && is_numeric($text)) $rshq['asia_settings']['max'] = $text;
    
    $rshq['mode'][$from_id] = null;
    SETJSON($rshq);
    bot('sendMessage',['chat_id'=>$chat_id,'text'=>"✅ تم الحفظ بنجاح!",'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>"رجوع ⬅️",'callback_data'=>"asia_charge_settings"]]]])]);
    exit;
}

if($data == "asia_charge_stats"){
    $stats = $rshq['asia_stats'];
    $u_att = count($stats['users_attempted']);
    $u_com = count($stats['users_completed']);
    $success_rate = $stats['attempts'] > 0 ? round(($stats['completed'] / $stats['attempts']) * 100) : 0;
    
    $msg = "📊 *إحصائيات الدفع عبر اسياسيل*\n- الفترة: جميع الأوقات\n\n";
    $msg .= "🔍 *المحاولات:* {$stats['attempts']}\n👥 مستخدمين فريدين: {$u_att}\n\n";
    $msg .= "✅ *المكتملة:* {$stats['completed']}\n👥 مستخدمين أتمّوا الدفع: {$u_com}\n\n";
    $msg .= "💰 إجمالي الدنانير: {$stats['total_iqd']} IQD\n⭐ إجمالي النقاط: {$stats['total_points']} نقطة\n\n";
    $msg .= "📈 نسبة النجاح: {$success_rate}%\n";
    
    bot('EditMessageText',['chat_id'=>$chat_id,'message_id'=>$message_id,'text'=>$msg,'parse_mode'=>'markdown','reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>"رجوع ⬅️",'callback_data'=>"asia_charge_settings"]]]])]);
}


if($data == "toggle_stars_status"){ $rshq['stars_settings']['status'] = ($rshq['stars_settings']['status'] ?? 'on') == 'on' ? 'off' : 'on'; SETJSON($rshq); $data = "stars_charge_settings"; }

if($data == "stars_charge_settings"){
    $status = ($rshq['stars_settings']['status'] ?? 'on') == "on" ? "✅ مفعل" : "❌ معطل";
    $keys = [
        'inline_keyboard' => [
            [['text' => "حالة الشحن: $status", 'callback_data' => "toggle_stars_status"]],
            [['text' => "سعر النجمة ⭐", 'callback_data' => "set_stars_points"]],
            [['text' => "الحد الأدنى 🔽", 'callback_data' => "set_stars_min"], ['text' => "الحد الأقصى 🔼", 'callback_data' => "set_stars_max"]],
            [['text' => "🪙 إحصائيات المدفوعات", 'callback_data' => "stars_charge_stats"]],
            [['text' => "رجوع ⬅️", 'callback_data' => "auto_charge_settings"]]
        ]
    ];
    bot('EditMessageText',[
        'chat_id'=>$chat_id,
        'message_id'=>$message_id,
        'text'=>"⭐ *إعدادات الشحن التلقائي عبر النجوم*\n\nسعر النجمة: `".($rshq['stars_settings']['points_per_star'] ?? 10)."` نقطة\nالحد الأدنى: `".($rshq['stars_settings']['min'] ?? 1)."`\nالحد الأقصى: `".($rshq['stars_settings']['max'] ?? 1000)."`",
        'parse_mode'=>"markdown",
        'reply_markup'=>json_encode($keys)
    ]);
}

$stars_inputs = ['set_stars_points'=>'سعر النجمة', 'set_stars_min'=>'الحد الأدنى', 'set_stars_max'=>'الحد الأقصى'];
if(isset($stars_inputs[$data])){
    bot('EditMessageText',['chat_id'=>$chat_id,'message_id'=>$message_id,'text'=>"📌 أرسل ".$stars_inputs[$data]." الجديد الآن (بالأرقام فقط):",'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>"رجوع ⬅️",'callback_data'=>"stars_charge_settings"]]]])]);
    $rshq['mode'][$from_id] = $data;
    SETJSON($rshq);
}
if($text && in_array($rshq['mode'][$from_id] ?? '', array_keys($stars_inputs)) && is_numeric($text)){
    $mode = $rshq['mode'][$from_id];
    if($mode == 'set_stars_points') $rshq['stars_settings']['points_per_star'] = $text;
    elseif($mode == 'set_stars_min') $rshq['stars_settings']['min'] = $text;
    elseif($mode == 'set_stars_max') $rshq['stars_settings']['max'] = $text;
    
    $rshq['mode'][$from_id] = null;
    SETJSON($rshq);
    bot('sendMessage',['chat_id'=>$chat_id,'text'=>"✅ تم الحفظ بنجاح!",'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>"رجوع ⬅️",'callback_data'=>"stars_charge_settings"]]]])]);
    exit;
}

if($data == "stars_charge_stats"){
    $stats = $rshq['stars_stats'];
    $u_att = count($stats['users_attempted']);
    $u_com = count($stats['users_completed']);
    $success_rate = $stats['attempts'] > 0 ? round(($stats['completed'] / $stats['attempts']) * 100) : 0;
    
    $msg = "🪙 *إحصائيات المدفوعات 📊*\n- الفترة: جميع الأوقات\n\n";
    $msg .= "🔍 *المحاولات:*\n- عدد مرات الدخول على رابط الدفع: {$stats['attempts']}\n- عدد المستخدمين الذين حاولوا الدفع: {$u_att}\n\n";
    $msg .= "✅ *المكتملة:*\n- عدد الدفعات المكتملة بنجاح: {$stats['completed']}\n- عدد المستخدمين الذين أتمّوا الدفع بنجاح: {$u_com}\n\n";
    $msg .= "🌟 *إجمالي النجوم المستلمة:*\n- {$stats['total_stars']} نجمة\n\n";
    $msg .= "📈 *نسبة النجاح:*\n- نسبة الفواتير المدفوعة إلى الفواتير المنشأة: {$success_rate}%\n";
    
    bot('EditMessageText',['chat_id'=>$chat_id,'message_id'=>$message_id,'text'=>$msg,'parse_mode'=>'markdown','reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>"رجوع ⬅️",'callback_data'=>"stars_charge_settings"]]]])]);
}
if($data == "admin_bot_channels"){
$key = ['inline_keyboard' => []];
if(isset($rshq['bot_channels']) && is_array($rshq['bot_channels'])){
foreach($rshq['bot_channels'] as $channel_id => $channel){
$key['inline_keyboard'][] = [['text' => $channel['name'], 'callback_data' => "edit_bot_channel|$channel_id"], ['text' => "🗑", 'callback_data' => "delete_bot_channel|$channel_id"]];
}
}

$key['inline_keyboard'][] = [['text' => "+ اضافه قناة جديده", 'callback_data' => "add_bot_channel"]];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "general_settings"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*قنوات البوت 📢
يمكنك اضافة قنوات البوت التي تظهر للمستخدمين
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
}
if($data == "add_bot_channel"){
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*ارسل اسم القناة (العنوان الذي سيظهر للمستخدم)
مثال: قناة البوت الرسمية
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => "$NamesBACK", 'callback_data' => "admin_bot_channels"]],
]
])
]);
$rshq['mode'][$from_id] = "add_bot_channel_name";
SETJSON($rshq);
}
if($text and $rshq['mode'][$from_id] == "add_bot_channel_name"){
$rshq['temp_channel_name'] = $text;
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*الان ارسل رابط القناة (مع https://t.me/ https://t.me/kilwaBots)
مثال: 
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"$NamesBACK",'callback_data'=>"admin_bot_channels"]],
]
])
]);
$rshq['mode'][$from_id] = "add_bot_channel_link";
SETJSON($rshq);
exit; 
}
if($text and $rshq['mode'][$from_id] == "add_bot_channel_link"){
$channel_name = $rshq['temp_channel_name'];
$channel_link = $text;
if(!isset($rshq['bot_channels'])) $rshq['bot_channels'] = [];
$channel_id = "channel_".rand(100000,999999);
$rshq['bot_channels'][$channel_id] = [
'name' => $channel_name,
'link' => $channel_link
];
SETJSON($rshq);
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم اضافه قناة $channel_name بنجاح ✅
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"$NamesBACK",'callback_data'=>"admin_bot_channels"]],
]
])
]);
$rshq['mode'][$from_id] = null;
$rshq['temp_channel_name'] = null;
SETJSON($rshq);
}
if(explode("|",$data)[0] == "edit_bot_channel"){
$channel_id = explode("|",$data)[1];
$channel = $rshq['bot_channels'][$channel_id];
$key = ['inline_keyboard' => []];
$key['inline_keyboard'][] = [['text' => "تعديل الاسم", 'callback_data' => "edit_channel_name|$channel_id"]];
$key['inline_keyboard'][] = [['text' => "تعديل الرابط", 'callback_data' => "edit_channel_link|$channel_id"]];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "admin_bot_channels"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*القناة: ".$channel['name']."
الرابط: ".$channel['link']."*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
}
if(explode("|",$data)[0] == "edit_channel_name"){
$channel_id = explode("|",$data)[1];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*ارسل الاسم الجديد للقناة
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => "$NamesBACK", 'callback_data' => "edit_bot_channel|$channel_id"]],
]
])
]);
$rshq['mode'][$from_id] = "edit_channel_name_$channel_id";
SETJSON($rshq);
}
if($text and strpos($rshq['mode'][$from_id], "edit_channel_name_") === 0){
$channel_id = str_replace("edit_channel_name_", "", $rshq['mode'][$from_id]);
$rshq['bot_channels'][$channel_id]['name'] = $text;
SETJSON($rshq);
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم تعديل اسم القناة بنجاح ✅
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"$NamesBACK",'callback_data'=>"admin_bot_channels"]],
]
])
]);
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}
if(explode("|",$data)[0] == "edit_channel_link"){
$channel_id = explode("|",$data)[1];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*ارسل الرابط الجديد للقناة
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => "$NamesBACK", 'callback_data' => "edit_bot_channel|$channel_id"]],
]
])
]);
$rshq['mode'][$from_id] = "edit_channel_link_$channel_id";
SETJSON($rshq);
}
if($text and strpos($rshq['mode'][$from_id], "edit_channel_link_") === 0){
$channel_id = str_replace("edit_channel_link_", "", $rshq['mode'][$from_id]);
$rshq['bot_channels'][$channel_id]['link'] = $text;
SETJSON($rshq);
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم تعديل رابط القناة بنجاح ✅
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"$NamesBACK",'callback_data'=>"admin_bot_channels"]],
]
])
]);
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}
if(explode("|",$data)[0] == "delete_bot_channel"){
$channel_id = explode("|",$data)[1];
unset($rshq['bot_channels'][$channel_id]);
SETJSON($rshq);
$key = ['inline_keyboard' => []];
if(isset($rshq['bot_channels']) && is_array($rshq['bot_channels'])){
foreach($rshq['bot_channels'] as $cid => $channel){
$key['inline_keyboard'][] = [['text' => $channel['name'], 'callback_data' => "edit_bot_channel|$cid"], ['text' => "🗑", 'callback_data' => "delete_bot_channel|$cid"]];
}
}
$key['inline_keyboard'][] = [['text' => "+ اضافه قناة جديده", 'callback_data' => "add_bot_channel"]];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "general_settings"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*تم حذف القناة بنجاح ✅
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
}
if($data == "admin_funding_settings"){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*اعدادات نظام التمويل 💰
يمكنك التحكم في جميع اعدادات التمويل من هنا
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($funding_settings)
]);
}
if($data == "query_funding_channel"){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل يوزر القناة (مع @ او بدون)*\nمثال: [@channel_username]",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>$NamesBACK,'callback_data'=>"admin_funding_settings"]],
]
])
]);
$rshq['mode'][$from_id] = "query_funding_channel";
SETJSON($rshq);
}

if($text && $rshq['mode'][$from_id] == "query_funding_channel"){

$channel_user = str_replace("@", "", $text);
$found = false;
$funding_status = $rshq['funding_status'] ?? "on";

if(!empty($tmoil['db']['chs'])){
foreach($tmoil['db']['chs'] as $chs){

if($chs == $channel_user){

$idM = $tmoil['chanels']["id_$chs"];
$ci = $tmoil['db'][$idM]['count'];
$startc = $tmoil['db'][$idM]['startc'];

$vx = max(0, $ci - $startc);

$status_text = $funding_status == "on" ? "✅ مفعل" : "❌ معطل";

$owner = $tmoil['db'][$idM]['owner'];

if(is_numeric($owner)){
$owner_text = "[$owner](tg://user?id=$owner)";
}else{
$owner_text = $owner;
}

$details = "🔍 تفاصيل القناة [@$channel_user] 📡\n";
$details .= "📌 العدد المطلوب: $ci\n";
$details .= "📈 العدد المتبقي: $vx\n";
$details .= "👤 المالك: $owner_text\n";
$details .= "⚙️ حالة النظام: $status_text";

bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>$details,
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"ازاله القناة من التمويل 🗑",'callback_data'=>"delete_fund_channel_admin|$channel_user"]],
[['text'=>$NamesBACK,'callback_data'=>"admin_funding_settings"]],
]
])
]);

$found = true;
break;

}
}
}

if(!$found){
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"❌ لم يتم العثور على قناة [@$channel_user] في قائمة التمويل",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>$NamesBACK,'callback_data'=>"admin_funding_settings"]],
]
])
]);
}

$rshq['mode'][$from_id] = null;
SETJSON($rshq);

}
if($data_[0] == "delete_fund_channel_admin"){
$channel_user = $data_[1];
$st = array_search($channel_user, $tmoil['db']["chs"]);
if($st !== false){
unset($tmoil['db']["chs"][$st]);
$tmoil['db']["chs"] = array_values($tmoil['db']["chs"]);
$idM = $tmoil['chanels']["id_$channel_user"];
unset($tmoil['db'][$idM]);
unset($tmoil['chanels']["id_$channel_user"]);
SETJSON1($tmoil);
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"✅ تم ازاله قناة @$channel_user من التمويل بنجاح",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>$NamesBACK,'callback_data'=>"admin_funding_settings"]],
]
])
]);
}else{
bot('answerCallbackQuery',[
'callback_query_id'=>$update->callback_query->id,
'text'=>"❌ القناة غير موجودة",
'show_alert'=>true
]);
}
}
if($data == "set_funding_terms"){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل شروط التمويل الجديدة
يمكنك استخدام:
{min_count} - الحد الأدنى للتمويل
{price} - سعر العضو
{currency} - اسم العملة
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($admnb)
]);
$rshq['mode'][$from_id] = "set_funding_terms";
SETJSON($rshq);
}
if($text and $rshq['mode'][$from_id] == "set_funding_terms"){
$tmoil['funding_terms'] = $text;
SETJSON1($tmoil);
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم تعيين شروط التمويل بنجاح ✅
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($admnb)
]);
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}
if($data == "funding_toggle_on"){
$rshq['funding_status'] = "on";
SETJSON($rshq);
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*تم فتح نظام التمويل بنجاح ✅
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>$NamesBACK,'callback_data'=>"admin_funding_settings"]],
]
])
]);
}
if($data == "funding_toggle_off"){
$rshq['funding_status'] = "off";
SETJSON($rshq);
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*تم قفل نظام التمويل بنجاح ❌
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>$NamesBACK,'callback_data'=>"admin_funding_settings"]],
]
])
]);
}
if($data == "set_min_funding"){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل ادنى حد للتمويل (عدد الاعضاء) بالارقام فقط
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($admnb)
]);
$rshq['mode'][$from_id] = "set_min_funding";
SETJSON($rshq);
}
if(is_numeric($text) and $rshq['mode'][$from_id] == "set_min_funding"){
$tmoil["tmoils"] = $text;
SETJSON1($tmoil);
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم تعيين ادنى حد للتمويل: $text عضو
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($admnb)
]);
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}
if($data == "set_funding_price"){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل سعر العضو الواحد بالارقام فقط
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($admnb)
]);
$rshq['mode'][$from_id] = "set_funding_price";
SETJSON($rshq);
}
if(is_numeric($text) and $rshq['mode'][$from_id] == "set_funding_price"){
$rshq["s3rtmoil"] = $text;
SETJSON($rshq);
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم تعيين سعر العضو: $text $currency_name
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($admnb)
]);
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}
if($data == "set_join_points"){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل عدد نقاط الاشتراك في القنوات بالارقام فقط
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($admnb)
]);
$rshq['mode'][$from_id] = "set_join_points";
SETJSON($rshq);
}
if(is_numeric($text) and $rshq['mode'][$from_id] == "set_join_points"){
$rshq["coinNmero"] = $text;
SETJSON($rshq);
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم تعيين نقاط الاشتراك في القنوات: $text $currency_name
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($admnb)
]);
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}

if($data == "set_leave_penalty"){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل عدد نقاط خصم المغادرة من القنوات بالارقام فقط
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($admnb)
]);
$rshq['mode'][$from_id] = "set_leave_penalty";
SETJSON($rshq);
}
if(is_numeric($text) and $rshq['mode'][$from_id] == "set_leave_penalty"){
$rshq["leave_penalty"] = $text;
SETJSON($rshq);
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم تعيين نقاط خصم المغادرة: $text $currency_name
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($admnb)
]);
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}
if($data == "admin_funding_panel"){

$buttons = [];

if(!empty($tmoil['db']['chs'])){
foreach($tmoil['db']['chs'] as $chs){

$idM = $tmoil['chanels']["id_$chs"] ?? null;

if(!$idM || !isset($tmoil['db'][$idM])) continue;

$ci = $tmoil['db'][$idM]["count"];
$startc = $tmoil['db'][$idM]["startc"];

$vx = max(0, $ci - $startc);

$buttons[] = [[
'text'=>"[@$chs] 📡 (✅ $vx / $ci)",
'callback_data'=>"show_fund_admin|$chs"
]];

}
}

$buttons[] = [['text'=>"رجوع ⬅️", 'callback_data'=>"admin_funding_settings"]];

bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"- لوحة إدارة تمويل القنوات 👮‍♂️",
'reply_markup'=>json_encode(['inline_keyboard'=>$buttons])
]);

}


if($data_[0] == "show_fund_admin"){

$chs = $data_[1];
$idM = $tmoil['chanels']["id_$chs"] ?? null;

if(!$idM || !isset($tmoil['db'][$idM])){
bot('answerCallbackQuery', [
'callback_query_id'=>$update->callback_query->id,
'text'=>"القناة غير موجودة"
]);
return;
}

$ci = $tmoil['db'][$idM]["count"];
$startc = $tmoil['db'][$idM]["startc"];

$vx = max(0, $ci - $startc);

$owner = $tmoil['db'][$idM]["owner"];

if(is_numeric($owner)){
$owner_text = "[$owner](tg://user?id=$owner)";
}else{
$owner_text = $owner;
}

$create = $tmoil['db'][$idM]["create"] ?? "غير محدد";

$buttons = [
[['text'=>"❌ حذف القناة", 'callback_data'=>"delete_fund_channel|$chs"]],
[['text'=>"⬅️ رجوع", 'callback_data'=>"admin_funding_panel"]]
];

$text = "تفاصيل القناة [@$chs] 📡\n";
$text .= "📌 العدد المطلوب: $ci\n";
$text .= "📈 المتبقي: $vx\n";
$text .= "👤 المالك: $owner_text\n";
$text .= "📅 تاريخ الإنشاء: $create";

bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>$text,
'parse_mode'=>"markdown",
'reply_markup'=>json_encode(['inline_keyboard'=>$buttons])
]);

}

if($data_[0] == "delete_fund_channel"){
$chs = $data_[1];
$idM = $tmoil['chanels']["id_$chs"];
if($idM){
unset($tmoil['db'][$idM]);
unset($tmoil['chanels']["id_$chs"]);
$index = array_search($chs, $tmoil['db']['chs']);
if($index !== false) unset($tmoil['db']['chs'][$index]);
$tmoil['db']['chs'] = array_values($tmoil['db']['chs']);
SETJSON1($tmoil);
}
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"✅ تم حذف قناة @$chs من التمويل بنجاح.",
'reply_markup'=>json_encode(['inline_keyboard'=>[
[['text'=>"رجوع ⬅️", 'callback_data'=>"admin_funding_panel"]]
]])
]);
}/*
if($data == "set_start_message"){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل رساله الستارت الجديده
يمكنك استخدام الهاشتاجات التاليه:
#username - اسم المستخدم
#user_id - ايدي المستخدم
#first_name - الاسم الاول
#balance - الرصيد
#invites - عدد الدعوات
#orders_count - عدد الطلبات
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($admnb)
]);
$rshq['mode'][$from_id] = "set_start_message";
SETJSON($rshq);
}
if($text and $rshq['mode'][$from_id] == "set_start_message"){
$rshq['start_message'] = $text;
SETJSON($rshq);
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم تعيين رساله الستارت بنجاح
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($admnb)
]);
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}*/
if($data == "set_channel_proof"){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل كليشه الاثبات في القنوات\n\nيمكنك استخدام الهاشتاجات التاليه:\n#username - اسم المستخدم\n#user_id - ايدي المستخدم\n#first_name - الاسم الاول\n#order_id - ايدي الطلب\n#service_name - اسم الخدمه\n#quantity - الكميه\n#link - الرابط\n*",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"⬅️ رجوع",'callback_data'=>"general_settings"]],
]
])
]);
$rshq['mode'][$from_id] = "set_channel_proof";
SETJSON($rshq);
}
if($text and $rshq['mode'][$from_id] == "set_channel_proof"){
$rshq['channel_proof_text'] = $text;
SETJSON($rshq);
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم تعيين كليشه الاثبات في القنوات بنجاح\n*",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"⬅️ رجوع",'callback_data'=>"general_settings"]],
]
])
]);
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}
if($data == "open_transfer"){
$rshq['transfer_status'] = "on";
SETJSON($rshq);
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*تم فتح التحويلات بنجاح ✅
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>$NamesBACK,'callback_data'=>"gift_settings"]],
]
])
]);
}
if($data == "close_transfer"){
$rshq['transfer_status'] = "off";
SETJSON($rshq);
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*تم قفل التحويلات بنجاح ❌
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>$NamesBACK,'callback_data'=>"gift_settings"]],
]
])
]);
}
if($data == "set_min_transfer"){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل اقل حد للتحويل بالارقام فقط
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($admnb)
]);
$rshq['mode'][$from_id] = "set_min_transfer";
SETJSON($rshq);
}
if(is_numeric($text) and $rshq['mode'][$from_id] == "set_min_transfer"){
$rshq['min_transfer'] = $text;
SETJSON($rshq);
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم تعيين اقل حد للتحويل: $text $currency_name
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($admnb)
]);
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}
if($data == "rshq_toggle"){
$key = ['inline_keyboard' => []];
$status = ($rshq['rshqG'] == "on") ? "✅ مفتوح" : "❌ مقفل";
$key['inline_keyboard'][] = [['text' => "فتح استقبال الرشق", 'callback_data' => "onrshq"]];
$key['inline_keyboard'][] = [['text' => "قفل استقبال الرشق", 'callback_data' => "ofrshq"]];
$key['inline_keyboard'][] = [['text' => "الحاله الحاليه: $status", 'callback_data' => "noop"]];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "general_settings"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*التحكم في استقبال الرشق
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
}
if($data == "free_toggle"){
$key = ['inline_keyboard' => []];
$status = ($rshq['FREE'] == "TR") ? "✅ مفتوح" : "❌ مقفل";
$key['inline_keyboard'][] = [['text' => "فتح القسم المجاني", 'callback_data' => "onfr"]];
$key['inline_keyboard'][] = [['text' => "قفل القسم المجاني", 'callback_data' => "offr"]];
$key['inline_keyboard'][] = [['text' => "الحاله الحاليه: $status", 'callback_data' => "noop"]];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "general_settings"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*التحكم في القسم المجاني
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
}
if($data == "general_settings"){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*الاعدادات العامة للبوت
يمكنك التحكم في جميع الاعدادات من هنا
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($general_settings)
]);
}
if($data == "gift_settings"){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*إدارة أكواد الشحن
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($gift_settings)
]);
}
if($data == "member_control"){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*التحكم بالاعضاء
يمكنك ادارة الاعضاء من هنا
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($member_control)
]);
}
if($data == "member_info"){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل ايدي العضو للحصول على معلوماته
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($admnb)
]);
$rshq['mode'][$from_id] = "get_member_info";
SETJSON($rshq);
}
if($data == "member_orders"){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل ايدي العضو لعرض اخر 5 طلبات له
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($admnb)
]);
$rshq['mode'][$from_id] = "get_member_orders";
SETJSON($rshq);
}
if(is_numeric($text) and $rshq['mode'][$from_id] == "get_member_info"){
$member_id = $text;
$member_coin = $rshq["coin"][$member_id] ?? 0;
$member_share = $rshq["mshark"][$member_id] ?? 0;
$member_tlby = $rshq["tlby"][$member_id] ?? 0;
$member_cointlb = $rshq["cointlb"][$member_id] ?? 0;
$member_info_text = "*معلومات العضو*:\n\n";
$member_info_text .= "🆔 الايدي: `$member_id`\n";
$member_info_text .= "👤 اليوزر: ";
$member_info = bot("getchat",['chat_id'=>$member_id]);
if($member_info->result->username){
$member_info_text .= "@".$member_info->result->username."\n";
}else{
$member_info_text .= "لا يوجد\n";
}
$member_info_text .= "📛 الاسم: ".($member_info->result->first_name ?? "غير معروف")."\n";
$member_info_text .= "💰 الرصيد: $member_coin $currency_name\n";
$member_info_text .= "📊 الرصيد المستخدم: $member_cointlb $currency_name\n";
$member_info_text .= "👥 عدد الدعوات: $member_share\n";
$member_info_text .= "📦 عدد الطلبات: $member_tlby\n";
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>$member_info_text,
'reply_markup'=>json_encode($admnb)
]);
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}
if(is_numeric($text) and $rshq['mode'][$from_id] == "get_member_orders"){
$member_id = $text;
$orders_text = "*اخر 5 طلبات للعضو `$member_id`*:\n\n";
$orders_list = $rshq["orders"][$member_id] ?? [];
$orders_count = count($orders_list);
$start_index = max(0, $orders_count - 5);
$counter = 1;
for($i = $start_index; $i < $orders_count; $i++){
$orders_text .= "$counter- ".$orders_list[$i]."\n";
$counter++;
}
if($orders_count == 0){
$orders_text .= "لا توجد طلبات لهذا العضو";
}
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>$orders_text,
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($admnb)
]);
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}
if($data == "set_currency"){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل اسم العمله الجديده للبوت\nمثال: نقاط, كريدت, رصيد\n*",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"⬅️ رجوع",'callback_data'=>"general_settings"]],
]
])
]);
$rshq['mode'][$from_id] = "set_currency";
SETJSON($rshq);
}if($text and $rshq['mode'][$from_id] == "set_currency"){
$rshq['currency'] = $text;
SETJSON($rshq);
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم تعيين عمله البوت الى: $text بنجاح\n*",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"⬅️ رجوع",'callback_data'=>"general_settings"]],
]
])
]);
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}
if($rshq['AKTHAR']==null){
$AKTHAR=20;
}else{
$AKTHAR = $rshq['AKTHAR'];
}
if($rshq['min_transfer']==null){
$min_transfer=10;
}else{
$min_transfer = $rshq['min_transfer'];
}
if($rshq["HDIA"] == null or $rshq["HDIA"] == "on"){
$HDIAS = "الهديه اليوميه";
$mj = "✅";
}else{
$HDIAS = null;
$mj = "❌";
}
if($data == "rshqG") {
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*- اهلا لك عزيزي الادمن في لوحه المطور 📝
----------------------------*
• عمله البوت : *$currency_name*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($adm)
]);
$rshq['mode'][$from_id]= null;
SETJSON($rshq);
}
}
if($text == "/sدtart") {
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
$rsedi = rshqApiRequest($rshq["sSite"], ($rshq["sToken"] ?? ""), ["action" => "balance"]);
$flos = $rsedi->balance;
$treqa = $rsedi->currency;
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*- اهلا لك عزيزي الادمن في لوحه المطور 📝
----------------------------*
• عمله البوت : *$currency_name*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($adm)
]);
$rshq['mode'][$from_id]= null;
SETJSON($rshq);
}
}
if($data == "VIPME") {
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"* قسم الكلايش يمكنك التحكم في الكليشات
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($admnvip)
]);
$rshq['mode'][$from_id]= null;
SETJSON($rshq);
}
}
if($data == "settext"){
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل كليشه الشروط الان\n*",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"⬅️ رجوع",'callback_data'=>"general_settings"]],
]
])
]);
$rshq['mode'][$from_id]= $data;
SETJSON($rshq);
}
}
if($data == "msfrn"){
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل ايدي الشخص لتصفير نقاطه
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($admnb)
]);
$rshq['mode'][$from_id]= $data;
SETJSON($rshq);
}
}
if($text and $rshq['mode'][$from_id]== "msfrn"){
if(true){
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم تصفير نقاط $text
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($admnb)
]);
$rshq["coin"][$text] = 0;
$rshq['mode'][$from_id]= null;
SETJSON($rshq);
}
}
if($data == "setname"){
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل اسم البوت الان .\n*",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"⬅️ رجوع",'callback_data'=>"general_settings"]],
]
])
]);
$rshq['mode'][$from_id]= $data;
SETJSON($rshq);
}
}
if($data == "setcha"){
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل يوزر القناة الان مع @
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($admnb)
]);
$rshq['mode'][$from_id]= $data;
SETJSON($rshq);
}
}
if($data == "setbuy"){
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل كليشه شراء رصيد الان\n*",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"⬅️ رجوع",'callback_data'=>"general_settings"]],
]
])
]);
$rshq['mode'][$from_id]= $data;
SETJSON($rshq);
}
}
if($data == "setshare"){
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل عدد النقاط الان\nنقاط مشاركه رابط لدعوه،\n*",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"⬅️ رجوع",'callback_data'=>"general_settings"]],
]
])
]);
$rshq['mode'][$from_id]= $data;
SETJSON($rshq);
}
}if(is_numeric($text) and $rshq['mode'][$from_id]== "setshare"){
if(true){
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم تعيين عدد النقاط بنجاح\n*",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"⬅️ رجوع",'callback_data'=>"general_settings"]],
]
])
]);
$rshq["coinshare"] = $text;
$rshq['mode'][$from_id]= null;
SETJSON($rshq);
}
}
if($text and $rshq['mode'][$from_id]== "setbuy"){
if(true){
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم تعيين الكليشه بنجاح\n*",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"⬅️ رجوع",'callback_data'=>"general_settings"]],
]
])
]);
$rshq['buy']= $text;
$rshq['mode'][$from_id]= null;
SETJSON($rshq);
}
}
$chabot = $rshq['cha']; if ($chabot == null){$chabot = "sero_bots";}
if($text and $rshq['mode'][$from_id]== "setname"){
if(true){
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم تعيين اسم البوت بنجاح\n*",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"⬅️ رجوع",'callback_data'=>"general_settings"]],
]
])
]);
$rshq['namebot']= $text;
$rshq['mode'][$from_id]= null;
SETJSON($rshq);
}
}
$nambot = $rshq['namebot']; if($nambot == null){$nambot = "خدماتي - Khadamti";}
if($text and $rshq['mode'][$from_id]== "settext"){
if(true){
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم تعيين الكليشه بنجاح\n*",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"⬅️ رجوع",'callback_data'=>"general_settings"]],
]
])
]);
$rshq['KLISHA']= $text;
$rshq['mode'][$from_id]= null;
SETJSON($rshq);
}
}
if($text and $rshq['mode'][$from_id]== "setcha"){
if(true){
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم تعيين القناة بنجاح
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($admnb)
]);
$rshq['cha']= str_replace("@","",$text);
$rshq['mode'][$from_id]= null;
SETJSON($rshq);
}
}
if ($data == "offr") {
if (isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "* تم القفل
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => 'رجوع', 'callback_data' => "general_settings"]],
]
])
]);
$rshq['mode'][$from_id] = null;
$rshq['FREE'] = null;
SETJSON($rshq);
}
}
if ($data == "onfr") {
if (isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "* تم الفتح
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => 'رجوع', 'callback_data' => "general_settings"]],
]
])
]);
$rshq['mode'][$from_id] = null;
$rshq['FREE'] = "TR";
SETJSON($rshq);
}
}


if($data == "market_sections"){
$key = ['inline_keyboard' => []];
if(isset($rshq['market_sections'])){
foreach($rshq['market_sections'] as $code => $section){
$key['inline_keyboard'][] = [['text' => $section['name'], 'callback_data' => "market_edit|$code"]];
}
}
$key['inline_keyboard'][] = [['text' => "+ اضافه قسم جديد", 'callback_data' => "add_market_section"]];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "rshqG"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*اقسام ماركت البوت
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
}
if($data == "add_market_section"){
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*ارسل اسم القسم الجديد
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => "$NamesBACK", 'callback_data' => "market_sections"]],
]
])
]);
$rshq['mode'][$from_id] = "add_market_section";
SETJSON($rshq);
}

if($text and $rshq['mode'][$from_id] == "add_market_section"){

$emoji_id = null;

if(isset($update->message->entities)){
foreach($update->message->entities as $ent){
if($ent->type == "custom_emoji"){
$emoji_id = $ent->custom_emoji_id;

$offset = $ent->offset;
$length = $ent->length;

$text = mb_substr($text, 0, $offset) . mb_substr($text, $offset + $length);
}
}
}

if($emoji_id){
$text = preg_replace('/[\x{1F300}-\x{1FAFF}]/u', '', $text);
}

$text = trim($text);

$code = "market_".rand(100000,999999);

$rshq['market_sections'][$code] = [
'name' => $text,
'products' => []
];

if($emoji_id){
$rshq['market_sections'][$code]['emoji'] = $emoji_id;
}

SETJSON($rshq);

bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم اضافه قسم $text بنجاح
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"$NamesBACK",'callback_data'=>"market_sections"]],
]
])
]);

$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}
if(explode("|",$data)[0] == "market_edit"){
$code = explode("|",$data)[1];
$key = ['inline_keyboard' => []];
if(isset($rshq['market_sections'][$code]['products'])){
foreach($rshq['market_sections'][$code]['products'] as $pcode => $product){
$key['inline_keyboard'][] = [['text' => $product['name'], 'callback_data' => "product_edit|$code|$pcode"]];
}
}
$key['inline_keyboard'][] = [['text' => "+ اضافه منتج جديد", 'callback_data' => "add_product|$code"]];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "market_sections"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*قسم: ".$rshq['market_sections'][$code]['name']."*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
}
if(explode("|",$data)[0] == "add_product"){
$code = explode("|",$data)[1];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*ارسل اسم المنتج
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => "$NamesBACK", 'callback_data' => "market_edit|$code"]],
]
])
]);
$rshq['mode'][$from_id] = "add_product_name";
$rshq['temp_market_code'] = $code;
SETJSON($rshq);
}
if($text and $rshq['mode'][$from_id] == "add_product_name"){
$code = $rshq['temp_market_code'];
$pcode = "product_".rand(100000,999999);
$rshq['market_sections'][$code]['products'][$pcode] = [
'name' => $text,
'price' => 0,
'description' => ""];
SETJSON($rshq);
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم اضافه المنتج $text
الان قم بتعيين سعر المنتج
ارسل السعر بالارقام فقط
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"$NamesBACK",'callback_data'=>"market_edit|$code"]],
]
])
]);
$rshq['mode'][$from_id] = "set_product_price";
$rshq['temp_product_code'] = $pcode;
$rshq['temp_market_code'] = $code;
SETJSON($rshq);
}
if(is_numeric($text) and $rshq['mode'][$from_id] == "set_product_price"){
$code = $rshq['temp_market_code'];
$pcode = $rshq['temp_product_code'];
$rshq['market_sections'][$code]['products'][$pcode]['price'] = $text;
SETJSON($rshq);
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم تعيين السعر: $text
الان قم بتعيين وصف المنتج
ارسل الوصف
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"$NamesBACK",'callback_data'=>"market_edit|$code"]],
]
])
]);
$rshq['mode'][$from_id] = "set_product_desc";
SETJSON($rshq);
}
if($text and $rshq['mode'][$from_id] == "set_product_desc"){
$code = $rshq['temp_market_code'];
$pcode = $rshq['temp_product_code'];
$rshq['market_sections'][$code]['products'][$pcode]['description'] = $text;
SETJSON($rshq);
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم تعيين الوصف بنجاح
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"$NamesBACK",'callback_data'=>"market_edit|$code"]],
]
])
]);
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}
if(explode("|",$data)[0] == "product_edit"){
$code = explode("|",$data)[1];
$pcode = explode("|",$data)[2];
$product = $rshq['market_sections'][$code]['products'][$pcode];
$key = ['inline_keyboard' => []];
$key['inline_keyboard'][] = [['text' => "تعيين السعر", 'callback_data' => "edit_product_price|$code|$pcode"]];
$key['inline_keyboard'][] = [['text' => "تعيين الوصف", 'callback_data' => "edit_product_desc|$code|$pcode"]];
$key['inline_keyboard'][] = [['text' => "حذف المنتج", 'callback_data' => "delete_product|$code|$pcode"]];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "market_edit|$code"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*المنتج: ".$product['name']."
السعر: ".$product['price']." $currency_name
الوصف: ".$product['description']."*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
}
if(explode("|",$data)[0] == "edit_product_price"){
$code = explode("|",$data)[1];
$pcode = explode("|",$data)[2];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*ارسل السعر الجديد بالارقام فقط
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => "$NamesBACK", 'callback_data' => "product_edit|$code|$pcode"]],
]
])
]);
$rshq['mode'][$from_id] = "edit_product_price";
$rshq['temp_market_code'] = $code;
$rshq['temp_product_code'] = $pcode;
SETJSON($rshq);
}
if(is_numeric($text) and $rshq['mode'][$from_id] == "edit_product_price"){
$code = $rshq['temp_market_code'];
$pcode = $rshq['temp_product_code'];
$rshq['market_sections'][$code]['products'][$pcode]['price'] = $text;
SETJSON($rshq);
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم تعيين السعر الجديد: $text $currency_name
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"$NamesBACK",'callback_data'=>"product_edit|$code|$pcode"]],
]
])
]);
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}
if(explode("|",$data)[0] == "edit_product_desc"){
$code = explode("|",$data)[1];
$pcode = explode("|",$data)[2];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*ارسل الوصف الجديد
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => "$NamesBACK", 'callback_data' => "product_edit|$code|$pcode"]],
]
])
]);
$rshq['mode'][$from_id] = "edit_product_desc";
$rshq['temp_market_code'] = $code;
$rshq['temp_product_code'] = $pcode;
SETJSON($rshq);
}
if($text and $rshq['mode'][$from_id] == "edit_product_desc"){
$code = $rshq['temp_market_code'];
$pcode = $rshq['temp_product_code'];
$rshq['market_sections'][$code]['products'][$pcode]['description'] = $text;
SETJSON($rshq);
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"*تم تعيين الوصف الجديد
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"$NamesBACK",'callback_data'=>"product_edit|$code|$pcode"]],
]
])
]);
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}
if(explode("|",$data)[0] == "delete_product"){
$code = explode("|",$data)[1];
$pcode = explode("|",$data)[2];
unset($rshq['market_sections'][$code]['products'][$pcode]);
SETJSON($rshq);
$key = ['inline_keyboard' => []];
if(isset($rshq['market_sections'][$code]['products'])){
foreach($rshq['market_sections'][$code]['products'] as $pcode => $product){
$key['inline_keyboard'][] = [['text' => $product['name'], 'callback_data' => "product_edit|$code|$pcode"]];
}
}
$key['inline_keyboard'][] = [['text' => "+ اضافه منتج جديد", 'callback_data' => "add_product|$code"]];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "market_sections"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*قسم: ".$rshq['market_sections'][$code]['name']."
تم حذف المنتج
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
}
function rshq_section_admin_keyboard(array $rshq, string $back): array
{
    $keyboard = ['inline_keyboard' => []];
    foreach ((array) ($rshq['qsm'] ?? []) as $entry) {
        $parts = explode('-', (string) $entry, 2);
        if (count($parts) !== 2) continue;
        $name = trim((string) $parts[0]);
        $id = trim((string) $parts[1]);
        if ($name === '' || $id === '') continue;
        $receiving = (string) ($rshq['IFWORK>'][$id] ?? 'WORK') !== 'NOT';
        $timer = (string) ($rshq['section_timer'][$id] ?? 'off') === 'on' ? '⏰✅' : '⏰❌';
        $status = $receiving ? '🟢 استقبال' : '🔴 مغلق';
        $keyboard['inline_keyboard'][] = [
            ['text' => $name, 'callback_data' => 'edits|' . $id],
            ['text' => $timer, 'callback_data' => 'section_timer|' . $id],
            ['text' => $status, 'callback_data' => 'section_receive|' . $id],
            ['text' => '🗑', 'callback_data' => 'delets|' . $id]
        ];
    }
    $keyboard['inline_keyboard'][] = [['text' => '+ اضافه قسم جديد', 'callback_data' => 'addqsm']];
    $keyboard['inline_keyboard'][] = [['text' => $back, 'callback_data' => 'rshqG']];
    return $keyboard;
}

function rshq_set_smm_section_receiving(mysqli $db, string $sectionName, bool $enabled): void
{
    $sectionName = trim($sectionName);
    if ($sectionName === '') return;
    $category = store_one($db, "SELECT id FROM store_categories WHERE name=? AND category_scope='smm' LIMIT 1", 's', [$sectionName]);
    if (!$category) return;
    $categoryId = (int) $category['id'];
    $active = $enabled ? 1 : 0;
    store_q($db, "UPDATE store_services SET active=? WHERE provider='smm' AND category_id=? AND provider_service_id<>'' AND cost_usd_micros>0", 'ii', [$active, $categoryId]);
    store_q($db, "UPDATE store_offers SET active=? WHERE provider='smm' AND service_id IN (SELECT id FROM store_services WHERE provider='smm' AND category_id=?) AND cost_usd_micros>0", 'ii', [$active, $categoryId]);
}

if($data == "qsmsa"){
$key = rshq_section_admin_keyboard($rshq, (string) $NamesBACK);
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*الاقسام الموجوده في البوت
🟢 استقبال: القسم يستقبل طلبات جديدة
🔴 مغلق: القسم لا يستقبل طلبات
⏰✅ تفعيل نظام 24 ساعة يحد من تكرار الطلبات
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}
if(explode("|",$data)[0] == "section_timer"){
$section_id = explode("|",$data)[1];
if($rshq['section_timer'][$section_id] == "on"){
$rshq['section_timer'][$section_id] = "off";
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*تم تعطيل نظام ال 24 ساعه لهذا القسم ❌
يمكن للاعضاء طلب الخدمات من هذا القسم بدون انتظار
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => "$NamesBACK", 'callback_data' => "qsmsa"]],
]
])
]);
}else{
$rshq['section_timer'][$section_id] = "on";
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*تم تفعيل نظام ال 24 ساعه لهذا القسم ✅
لا يمكن للعضو طلب اي خدمه من هذا القسم الا بعد 24 ساعه من اخر طلب
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => "$NamesBACK", 'callback_data' => "qsmsa"]],
]
])
]);
}
SETJSON($rshq);
}
if (explode("|", (string) $data)[0] === "section_receive"
    && (isAdmin($kznn, $from_id) || (string) $from_id === (string) $joo)) {
    $section_id = trim((string) (explode("|", (string) $data)[1] ?? ''));
    $section_name = (string) ($rshq['NAMES'][$section_id] ?? '');
    if ($section_id !== '' && $section_name !== '') {
        $isOpen = (string) ($rshq['IFWORK>'][$section_id] ?? 'WORK') !== 'NOT';
        $nextOpen = !$isOpen;
        $rshq['IFWORK>'][$section_id] = $nextOpen ? 'WORK' : 'NOT';
        rshq_set_smm_section_receiving($db, $section_name, $nextOpen);
        SETJSON($rshq);
        bot('answerCallbackQuery', [
            'callback_query_id' => $update->callback_query->id ?? '',
            'text' => $nextOpen ? 'تم فتح استقبال الرشق لهذا القسم.' : 'تم إيقاف استقبال الرشق لهذا القسم.'
        ]);
    }
    bot('EditMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => "*الاقسام الموجوده في البوت\n🟢 استقبال: القسم يستقبل طلبات جديدة\n🔴 مغلق: القسم لا يستقبل طلبات\n⏰✅ تفعيل نظام 24 ساعة يحد من تكرار الطلبات*",
        'parse_mode' => 'markdown',
        'reply_markup' => json_encode(rshq_section_admin_keyboard($rshq, (string) $NamesBACK))
    ]);
}
if(explode("|",$data)[0] == "delets"){
$section_id = trim((string) (explode("|",$data)[1] ?? ''));
$rshq['IFWORK>'][$section_id] = "NOT";
$section_name = (string) ($rshq['NAMES'][$section_id] ?? '');
if ($section_name !== '') rshq_set_smm_section_receiving($db, $section_name, false);
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*الاقسام الموجوده في البوت
🟢 استقبال: القسم يستقبل طلبات جديدة
🔴 مغلق: القسم لا يستقبل طلبات
⏰✅ تفعيل نظام 24 ساعة يحد من تكرار الطلبات
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode(rshq_section_admin_keyboard($rshq, (string) $NamesBACK)),
]);
}
/**
 * Standard SMM-panel API transport. This provider explicitly requires POST
 * for every action; keep credentials out of query strings and logs.
 */
function rshqApiRequest($site, $key, array $params)
{
    $site = trim((string) $site);
    $host = parse_url((strpos($site, '://') === false ? 'https://' . $site : $site), PHP_URL_HOST);
    if (!$host || !preg_match('/^[a-z0-9.-]+$/i', $host) || trim((string) $key) === '') {
        return (object) ['error' => 'إعدادات مزود الرشق غير مكتملة'];
    }

    $url = 'https://' . $host . '/api/v2';
    $params['key'] = (string) $key;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($params, '', '&', PHP_QUERY_RFC3986),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
    ]);
    $body = curl_exec($ch);
    $error = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($body === false || $error !== '') {
        return (object) ['error' => 'تعذر الاتصال بمزود الرشق'];
    }
    $decoded = json_decode($body);
    if (!is_object($decoded) && !is_array($decoded)) {
        return (object) ['error' => 'استجابة مزود الرشق ليست JSON صالحاً', 'http_code' => $status];
    }
    if ($status < 200 || $status >= 300) {
        if (is_object($decoded) && !isset($decoded->error)) {
            $decoded->error = 'HTTP ' . $status;
        }
    }
    return $decoded;
}

function getServices($site, $key){
    $response = rshqApiRequest($site, $key, ['action' => 'services']);
    $items = [];
    if (is_array($response) && array_is_list($response)) {
        $items = $response;
    } elseif (is_object($response)) {
        foreach (['services', 'data'] as $field) {
            if (isset($response->$field) && is_array($response->$field)) {
                $items = $response->$field;
                break;
            }
        }
    }
    $normalized = [];
    foreach ($items as $item) {
        if (is_object($item)) $item = (array) $item;
        if (!is_array($item) || !isset($item['service'])) continue;
        $normalized[] = $item;
    }
    return $normalized;
}

/** Normalize provider categories while preserving the original category label. */
function smmCategoryName(array $service): string
{
    $category = trim((string) ($service['category'] ?? $service['type'] ?? ''));
    if ($category === '') $category = 'خدمات متنوعة';
    return mb_substr($category, 0, 55, 'UTF-8');
}

function smmEnsureSection(array &$state, string $category): string
{
    if (!isset($state['smm_sections']) || !is_array($state['smm_sections'])) $state['smm_sections'] = [];
    if (!empty($state['smm_sections'][$category]) && isset($state['NAMES'][$state['smm_sections'][$category]])) {
        return (string) $state['smm_sections'][$category];
    }
    $sectionId = 'smm' . bin2hex(random_bytes(8));
    if (!isset($state['qsm']) || !is_array($state['qsm'])) $state['qsm'] = [];
    $state['qsm'][] = $category . '-' . $sectionId;
    $state['NAMES'][$sectionId] = $category;
    $state['IFWORK>'][$sectionId] = 'WORK';
    $state['section_timer'][$sectionId] = 'off';
    $state['smm_sections'][$category] = $sectionId;
    return $sectionId;
}

/** Add all provider services idempotently; existing custom pricing/settings are never overwritten. */
function smmImportAllServices(array &$state, array $services, string $site, string $apiKey): array
{
    $added = 0;
    $existing = [];
    foreach (($state['IDSSS'] ?? []) as $sectionId => $ids) {
        foreach ((array) $ids as $id) $existing[(string) $id] = true;
    }
    $categories = [];
    foreach ($services as $service) {
        if (!is_array($service)) continue;
        $id = trim((string) ($service['service'] ?? ''));
        if ($id === '' || isset($existing[$id])) continue;
        $category = smmCategoryName($service);
        $sectionId = smmEnsureSection($state, $category);
        $name = trim((string) ($service['name'] ?? ('Service ' . $id)));
        $state['xdmaxs'][$sectionId][] = $name;
        $state['IDSSS'][$sectionId][] = $id;
        $state['min'][$sectionId][] = (string) ($service['min'] ?? '1');
        $state['mix'][$sectionId][] = (string) ($service['max'] ?? '1000000');
        $state['S3RS'][$sectionId][] = (string) ($service['rate'] ?? '0');
        $state['Web'][$sectionId][] = $site;
        $state['key'][$sectionId][] = $apiKey;
        $state['WSF'][$sectionId][] = (string) ($service['description'] ?? '');
        $existing[$id] = true;
        $categories[$category] = true;
        $added++;
    }
    return ['added' => $added, 'categories' => count($categories), 'total' => count($services)];
}

// SMM provider management. Catalog import is USD-only; live ordering is separately gated.
if ($data === "smm_panel" && (isAdmin($kznn, $from_id) || (defined('OWNER_ID') && (string)$from_id === (string)OWNER_ID))) {
    bot('answerCallbackQuery', ['callback_query_id' => $update->callback_query->id ?? '']);
    $domain = trim((string) ($rshq['sSite'] ?? ''));
    $configured = ($domain !== '' && trim((string) ($rshq['sToken'] ?? '')) !== '');
    $adminLive = (string) store_setting($db, 'smm_live_orders', '0') === '1';
    $envLive = (defined('SMM_LIVE') ? (string) SMM_LIVE : wallet_env_value('SMM_LIVE')) === '1';
    $keyboard = ['inline_keyboard' => [
        [['text' => "🔌 اختبار اتصال المزود", 'callback_data' => "smm_test"]],
        [['text' => "💰 رصيد حساب المزود", 'callback_data' => "smm_balance"]],
        [['text' => "📥 مزامنة الخدمات إلى قسم الرشق ومتجر الدولار", 'callback_data' => "smm_sync"]],
        [['text' => "🔄 تحديث الطلبات المفتوحة", 'callback_data' => "smm_orders"]],
        [['text' => "📂 أقسام الرشق المستوردة", 'callback_data' => "smm_sections"]],
        [['text' => "🗂 إدارة أقسام الرشق", 'callback_data' => "st|a|cats|smm"]],
        [['text' => $adminLive ? "⏸️ إيقاف شراء الرشق" : "▶️ السماح بشراء الرشق", 'callback_data' => "smm_live_toggle"]],
        [['text' => "⚙️ إعدادات الدومين والتوكن", 'callback_data' => "infoRshq"]],
        [['text' => "$NamesBACK", 'callback_data' => "setting"]]
    ]];
    bot('EditMessageText', ['chat_id'=>$chat_id, 'message_id'=>$message_id,
        'text'=>"🧩 إدارة مزود الرشق SMM\n\nالحالة: ".($configured ? "الإعدادات محفوظة" : "يجب تعيين الدومين والتوكن أولاً")
            ."\nعملة الحساب المطلوبة: USD فقط"
            ."\nمفتاح البيئة SMM_LIVE: ".($envLive ? "مسموح" : "مغلق")
            ."\nموافقة الإدارة: ".($adminLive ? "مفعّلة" : "متوقفة")
            ."\nالشراء الفعلي: ".(store_smm_live_enabled($db, $rshq) ? "مفعّل" : "موقوف")
            ."\nالدومين: ".($domain !== '' ? $domain : "غير محدد")
            ."\n\nالمزامنة تقرأ الأسعار فقط ولا تنشئ طلبات.", 'reply_markup'=>json_encode($keyboard)]);
    exit;
}
if ($data === "smm_live_toggle" && (isAdmin($kznn, $from_id) || (defined('OWNER_ID') && (string)$from_id === (string)OWNER_ID))) {
    $current = (string) store_setting($db, 'smm_live_orders', '0');
    $envLive = (defined('SMM_LIVE') ? (string) SMM_LIVE : wallet_env_value('SMM_LIVE')) === '1';
    if ($current !== '1' && !$envLive) {
        bot('answerCallbackQuery', ['callback_query_id'=>$update->callback_query->id ?? '', 'text'=>'الشراء الحقيقي معطل من إعدادات Railway؛ لم يتم تفعيله.', 'show_alert'=>true]);
    } else {
        store_save_setting($db, 'smm_live_orders', $current === '1' ? '0' : '1');
        store_commit($db);
        bot('answerCallbackQuery', ['callback_query_id'=>$update->callback_query->id ?? '', 'text'=>'تم تحديث موافقة الإدارة على شراء الرشق.']);
    }
    $domain = trim((string) ($rshq['sSite'] ?? ''));
    $configured = ($domain !== '' && trim((string) ($rshq['sToken'] ?? '')) !== '');
    $adminLive = (string) store_setting($db, 'smm_live_orders', '0') === '1';
    $envLive = (defined('SMM_LIVE') ? (string) SMM_LIVE : wallet_env_value('SMM_LIVE')) === '1';
    $keyboard = ['inline_keyboard'=>[
        [['text'=>"🔌 اختبار الاتصال",'callback_data'=>"smm_test"]],
        [['text'=>"💰 رصيد المزود",'callback_data'=>"smm_balance"]],
        [['text'=>"📥 مزامنة الخدمات",'callback_data'=>"smm_sync"]],
        [['text'=>"🔄 تحديث الطلبات",'callback_data'=>"smm_orders"]],
        [['text'=>$adminLive ? "⏸️ إيقاف الشراء" : "▶️ السماح بالشراء",'callback_data'=>"smm_live_toggle"]],
        [['text'=>"⚙️ إعدادات الدومين والتوكن",'callback_data'=>"infoRshq"]],
        [['text'=>"$NamesBACK",'callback_data'=>"setting"]]
    ]];
    bot('EditMessageText',['chat_id'=>$chat_id,'message_id'=>$message_id,
        'text'=>"🧩 إدارة مزود الرشق SMM\nالحالة: ".($configured ? "الإعدادات محفوظة" : "غير مضبوط")
            ."\nعملة الحساب المطلوبة: USD فقط\nSMM_LIVE: ".($envLive ? "مسموح" : "مغلق")
            ."\nموافقة الإدارة: ".($adminLive ? "مفعّلة" : "متوقفة")
            ."\nالشراء الفعلي: ".(store_smm_live_enabled($db, $rshq) ? "مفعّل" : "موقوف"),'reply_markup'=>json_encode($keyboard)]);
    exit;
}
if (($data === "smm_test" || $data === "smm_sync") && (isAdmin($kznn, $from_id) || (defined('OWNER_ID') && (string)$from_id === (string)OWNER_ID))) {
    $site = (string) ($rshq['sSite'] ?? '');
    $apiKey = (string) ($rshq['sToken'] ?? '');
    if (trim($site) === '' || trim($apiKey) === '') {
        bot('EditMessageText', ['chat_id'=>$chat_id, 'message_id'=>$message_id,
            'text'=>"❌ لم يتم إعداد دومين المزود والتوكن. افتح إعدادات المزود واحفظهما أولاً.",
            'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>"⚙️ الإعدادات",'callback_data'=>"infoRshq"]],[['text'=>"رجوع",'callback_data'=>"smm_panel"]]]])]);
    } elseif ($data === "smm_test") {
        $balance = rshqApiRequest($site, $apiKey, ['action'=>'balance']);
        $services = getServices($site, $apiKey);
        $balanceOk = is_object($balance) && isset($balance->balance) && !isset($balance->error);
        $currency = strtoupper(trim((string) ($balance->currency ?? '')));
        $ok = count($services) > 0 && $balanceOk && $currency === 'USD';
        bot('EditMessageText', ['chat_id'=>$chat_id, 'message_id'=>$message_id,
            'text'=>($ok ? "✅ *الاتصال صالح للمزامنة بالدولار*" : "⚠️ *لم يكتمل اختبار العملة أو الاتصال*")
                ."\n\nالخدمات المقروءة: ".count($services)
                ."\nعملة الحساب: ".($currency !== '' ? $currency : "غير معروفة")
                ."\nالرصيد: ".($balanceOk ? (string)$balance->balance : "تعذر قراءته")
                ."\n\nلن تتم مزامنة أو بيع الأسعار إذا لم يؤكد المزود أن العملة USD. لم يتم إنشاء أي طلب.",
            'parse_mode'=>"markdown", 'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>"🔄 إعادة الاختبار",'callback_data'=>"smm_test"]],[['text'=>"رجوع",'callback_data'=>"smm_panel"]]]])]);
    } else {
        $balance = rshqApiRequest($site, $apiKey, ['action' => 'balance']);
        $currency = is_object($balance) ? strtoupper(trim((string) ($balance->currency ?? ''))) : '';
        if (!is_object($balance) || isset($balance->error) || $currency !== 'USD') {
            $syncOk = false;
            $syncMessage = 'لم تتم المزامنة: تعذر تأكيد أن عملة حساب مزود الرشق USD.';
        } else {
            $providerServices = getServices($site, $apiKey);
            if (!$providerServices) {
                $syncOk = false;
                $syncMessage = 'لم يرجع المزود خدمات؛ لم يتم تغيير أقسام الرشق.';
            } else {
                [$syncOk, $syncMessage] = store_smm_sync_catalog($db, $rshq);
                if ($syncOk) {
                    $syncMessage .= "\nتمت مزامنة الخدمات إلى كتالوج SMM بالدولار، وتظهر من داخل قسم الرشق.";
                }
            }
        }
        bot('EditMessageText', ['chat_id'=>$chat_id, 'message_id'=>$message_id,
            'text'=>($syncOk ? "✅ " : "⚠️ ").$syncMessage. "\n\nلم يتم إنشاء أي طلب شراء.",
            'parse_mode'=>"markdown", 'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>"📂 عرض الأقسام",'callback_data'=>"smm_sections"]],[['text'=>"رجوع",'callback_data'=>"smm_panel"]]]])]);
    }
}

if (($data === "smm_balance" || $data === "smm_orders") && (isAdmin($kznn, $from_id) || (defined('OWNER_ID') && (string)$from_id === (string)OWNER_ID))) {
    $site = trim((string) ($rshq['sSite'] ?? ''));
    $apiKey = trim((string) ($rshq['sToken'] ?? ''));
    if ($site === '' || $apiKey === '') {
        bot('EditMessageText', ['chat_id'=>$chat_id,'message_id'=>$message_id,'text'=>"❌ إعدادات مزود الرشق غير مكتملة.",'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>"رجوع",'callback_data'=>"smm_panel"]]]])]);
        exit;
    }
    if ($data === "smm_balance") {
        $balance = rshqApiRequest($site, $apiKey, ['action' => 'balance']);
        if (is_object($balance) && !isset($balance->error) && isset($balance->balance)) {
            $currency = strtoupper(trim((string) ($balance->currency ?? 'غير معروفة')));
            $body = "💰 <b>رصيد مزود الرشق</b>\nالرصيد: <b>" . htmlspecialchars((string)$balance->balance, ENT_QUOTES, 'UTF-8') . "</b>\nالعملة: <b>" . htmlspecialchars($currency, ENT_QUOTES, 'UTF-8') . "</b>";
        } else $body = "❌ تعذر قراءة رصيد مزود الرشق.";
        bot('EditMessageText', ['chat_id'=>$chat_id,'message_id'=>$message_id,'text'=>$body,'parse_mode'=>'HTML','reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>"رجوع",'callback_data'=>"smm_panel"]]]])]);
        exit;
    }
    $checked = store_sync_open_orders($db, $rshq, null, 50, 15);
    $rows = store_q($db, "SELECT o.id,o.offer_name,o.service_name,o.status FROM store_orders o INNER JOIN store_services s ON s.id=o.service_id WHERE s.provider='smm' ORDER BY o.id DESC LIMIT 15") ?: [];
    $keyboardRows = [];
    foreach ($rows as $row) {
        $label = '#' . (int)$row['id'] . ' · ' . mb_substr((string)($row['offer_name'] ?: $row['service_name']), 0, 24) . ' · ' . strtoupper((string)$row['status']);
        $keyboardRows[] = [['text'=>$label, 'callback_data'=>'smm_order|' . (int)$row['id']]];
    }
    $keyboardRows[] = [['text'=>"🔄 تحديث القائمة",'callback_data'=>"smm_orders"]];
    $keyboardRows[] = [['text'=>"🔙 إدارة مزود الرشق",'callback_data'=>"smm_panel"]];
    $body = "🔄 <b>طلبات الرشق</b>\nتم فحص {$checked} طلبًا.\nاختر طلبًا لعرض حالته وإجراءات المزود.";
    bot('EditMessageText', ['chat_id'=>$chat_id,'message_id'=>$message_id,'text'=>$body,'parse_mode'=>'HTML','reply_markup'=>json_encode(['inline_keyboard'=>$keyboardRows])]);
    exit;
}
if (strpos((string)$data, 'smm_order|') === 0 && (isAdmin($kznn, $from_id) || (defined('OWNER_ID') && (string)$from_id === (string)OWNER_ID))) {
    $orderId = (int) substr((string)$data, strlen('smm_order|'));
    $order = store_one($db, "SELECT o.*,s.provider FROM store_orders o INNER JOIN store_services s ON s.id=o.service_id WHERE o.id=? AND s.provider='smm' LIMIT 1", 'i', [$orderId]);
    if (!$order) { bot('answerCallbackQuery',['callback_query_id'=>$update->callback_query->id ?? '','text'=>'الطلب غير موجود.','show_alert'=>true]); exit; }
    $meta = json_decode((string)($order['provider_result'] ?? ''), true); if (!is_array($meta)) $meta=[];
    $refillId = (string)($meta['_smm_refill_id'] ?? '');
    $body = "🧾 <b>طلب رشق #{$orderId}</b>\nالحالة: <b>" . htmlspecialchars((string)$order['status'],ENT_QUOTES,'UTF-8') . "</b>\nرقم المزود: <code>" . htmlspecialchars((string)$order['provider_reference'],ENT_QUOTES,'UTF-8') . "</code>\nالمبلغ: <b>" . store_usd_money((int)$order['amount_usd_cents']) . "</b>";
    if ($refillId !== '') $body .= "\nرقم التعويض: <code>" . htmlspecialchars($refillId,ENT_QUOTES,'UTF-8') . "</code>";
    $buttons=[];
    if ((string)$order['status']==='completed') $buttons[]=[['text'=>"♻️ طلب تعويض",'callback_data'=>"smm_refill|{$orderId}"]];
    if (in_array((string)$order['status'],['pending','processing','review'],true) && (int)$order['provider_final']===0) $buttons[]=[['text'=>"❌ طلب إلغاء لدى المزود",'callback_data'=>"smm_cancel|{$orderId}"]];
    if ($refillId!=='') $buttons[]=[['text'=>"🔎 حالة التعويض",'callback_data'=>"smm_refill_status|{$orderId}"]];
    $buttons[]=[['text'=>"🔄 تحديث حالة الطلب",'callback_data'=>"smm_order_refresh|{$orderId}"]];
    $buttons[]=[['text'=>"🔙 قائمة طلبات الرشق",'callback_data'=>"smm_orders"]];
    bot('EditMessageText',['chat_id'=>$chat_id,'message_id'=>$message_id,'text'=>$body,'parse_mode'=>'HTML','reply_markup'=>json_encode(['inline_keyboard'=>$buttons])]);
    exit;
}
if (preg_match('/^smm_(refill|refill_status|cancel|order_refresh)\|(\\d+)$/', (string)$data, $match)
    && (isAdmin($kznn, $from_id) || (defined('OWNER_ID') && (string)$from_id === (string)OWNER_ID))) {
    $action=$match[1]; $orderId=(int)$match[2];
    $order=store_one($db,"SELECT o.*,s.provider FROM store_orders o INNER JOIN store_services s ON s.id=o.service_id WHERE o.id=? AND s.provider='smm' LIMIT 1",'i',[$orderId]);
    if (!$order) { bot('answerCallbackQuery',['callback_query_id'=>$update->callback_query->id ?? '','text'=>'الطلب غير موجود.','show_alert'=>true]); exit; }
    $meta=json_decode((string)($order['provider_result'] ?? ''),true); if(!is_array($meta)) $meta=[];
    $providerId=trim((string)$order['provider_reference']); $message='';
    if ($action==='refill') {
        if ((string)$order['status']!=='completed') $message='التعويض متاح فقط بعد اكتمال الطلب.';
        elseif (!empty($meta['_smm_refill_id'])) $message='يوجد طلب تعويض مسجل بالفعل لهذا الطلب؛ افحص حالته بدل إرسال طلب مكرر.';
        else {
            $result=store_smm_refill($rshq,$providerId);
            if(!empty($result['ok'])) {
                $meta['_smm_refill_id']=(string)$result['refill_id'];
                store_q($db,"UPDATE store_orders SET provider_result=? WHERE id=?",'si',[json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$orderId]); store_commit($db);
                $message='تم إرسال طلب التعويض. الرقم: '.$result['refill_id'];
            } else $message='تعذر طلب التعويض: '.(string)($result['error'] ?? 'خطأ غير معروف');
        }
    } elseif ($action==='refill_status') {
        $refillId=(string)($meta['_smm_refill_id'] ?? '');
        $result=$refillId!=='' ? store_smm_refill_status($rshq,$refillId) : null;
        $message=$result ? 'حالة التعويض: '.json_encode($result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) : 'تعذر قراءة حالة التعويض.';
    } elseif ($action==='cancel') {
        if(!in_array((string)$order['status'],['pending','processing','review'],true) || (int)$order['provider_final']===1) $message='لا يمكن إلغاء الطلب في حالته الحالية.';
        elseif (!empty($meta['_smm_cancel_requested_at'])) $message='سبق إرسال طلب إلغاء لهذا الطلب؛ حدّث الحالة ولا تعاود الإرسال.';
        else {
            $result=store_smm_cancel($rshq,[$providerId]);
            if (!empty($result['ok'])) {
                $meta['_smm_cancel_requested_at'] = date('c');
                $meta['_smm_cancel_response'] = $result['snapshot'] ?? [];
                store_q($db,"UPDATE store_orders SET provider_result=? WHERE id=?",'si',[json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$orderId]); store_commit($db);
                $message='أُرسل طلب الإلغاء للمزود. لن يُعاد الرصيد قبل تأكيد الإلغاء النهائي.';
            } else $message='تعذر تأكيد الإلغاء: '.(string)($result['error'] ?? 'خطأ غير معروف');
        }
    } else {
        store_sync_open_orders($db,$rshq,(int)$order['user_id'],10,15);
        $message='تم طلب تحديث حالة الطلب.';
    }
    bot('answerCallbackQuery',['callback_query_id'=>$update->callback_query->id ?? '','text'=>mb_substr($message,0,190),'show_alert'=>true]);
    $fresh=store_one($db,"SELECT o.*,s.provider FROM store_orders o INNER JOIN store_services s ON s.id=o.service_id WHERE o.id=? AND s.provider='smm' LIMIT 1",'i',[$orderId]);
    $meta=json_decode((string)($fresh['provider_result'] ?? ''),true); if(!is_array($meta)) $meta=[];
    $refillId=(string)($meta['_smm_refill_id'] ?? '');
    $body="🧾 <b>طلب رشق #{$orderId}</b>\nالحالة: <b>".htmlspecialchars((string)$fresh['status'],ENT_QUOTES,'UTF-8')."</b>\nرقم المزود: <code>".htmlspecialchars((string)$fresh['provider_reference'],ENT_QUOTES,'UTF-8')."</code>";
    if($refillId!=='') $body.="\nرقم التعويض: <code>".htmlspecialchars($refillId,ENT_QUOTES,'UTF-8')."</code>";
    $buttons=[];
    if((string)$fresh['status']==='completed') $buttons[]=[['text'=>"♻️ طلب تعويض",'callback_data'=>"smm_refill|{$orderId}"]];
    if(in_array((string)$fresh['status'],['pending','processing','review'],true) && (int)$fresh['provider_final']===0) $buttons[]=[['text'=>"❌ طلب إلغاء",'callback_data'=>"smm_cancel|{$orderId}"]];
    if($refillId!=='') $buttons[]=[['text'=>"🔎 حالة التعويض",'callback_data'=>"smm_refill_status|{$orderId}"]];
    $buttons[]=[['text'=>"🔄 تحديث الحالة",'callback_data'=>"smm_order_refresh|{$orderId}"]];
    $buttons[]=[['text'=>"🔙 طلبات الرشق",'callback_data'=>"smm_orders"]];
    bot('EditMessageText',['chat_id'=>$chat_id,'message_id'=>$message_id,'text'=>$body,'parse_mode'=>'HTML','reply_markup'=>json_encode(['inline_keyboard'=>$buttons])]);
    exit;
}
if ($data === "smm_sections" && (isAdmin($kznn, $from_id) || (defined('OWNER_ID') && (string)$from_id === (string)OWNER_ID))) {
    $rows = store_q($db, "SELECT c.name,COUNT(s.id) AS total FROM store_categories c INNER JOIN store_services s ON s.category_id=c.id AND s.provider='smm' WHERE c.category_scope='smm' GROUP BY c.id,c.name ORDER BY c.sort,c.id") ?: [];
    $body = [];
    foreach ($rows as $row) $body[] = "• ".(string)$row['name']." — ".(int)$row['total']." خدمة";
    $text = empty($body) ? "لا توجد خدمات SMM مستوردة بعد." : implode("\n", $body);
    bot('EditMessageText', ['chat_id'=>$chat_id, 'message_id'=>$message_id,
        'text'=>"📂 *أقسام الرشق المستوردة إلى متجر الدولار*\n\n".$text,
        'parse_mode'=>"markdown", 'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>"رجوع",'callback_data'=>"smm_panel"]]]])]);
}

if(explode("|",$data)[0]=="edits"){
$key = ['inline_keyboard' => []];
$vv = rand(100,900);
foreach ( $rshq['xdmaxs'][explode("|",$data)[1]] as $hjjj => $i) {
$key['inline_keyboard'][] = [['text' => "$i", 'callback_data' => "editss|".explode("|",$data)[1]."|$hjjj"], ['text' => "", 'callback_data' => "delets|".explode("|",$data)[1]."|$hjjj"]];
}
$kilwaBots = explode("|",$data)[1];
$key['inline_keyboard'][] = [['text' => "+ اضافه خدمات الي هذا القسم", 'callback_data' => "add|$kilwaBots"]];
$key['inline_keyboard'][] = [['text' => "📥 سحب خدمات من الموقع", 'callback_data' => "getapi|$kilwaBots|0"]];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "qsmsa"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*الخدمات الموجوده في قسم *".$rshq['NAMES'][explode("|",$data)[1]]."*
نظام 24 ساعه: ".($rshq['section_timer'][explode("|",$data)[1]] == "on" ? "✅ مفعل" : "❌ معطل")."*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
$rshq['mode'][$from_id] = null;
$rshq['idTIMER'][$vv] = $rshq['NAMES'][explode("|",$data)[1]];
SETJSON($rshq);
}
if(explode("|",$data)[0] == "getapi"){

$section_id = explode("|",$data)[1];
$page = explode("|",$data)[2];

$services = getServices($rshq["sSite"], $rshq["sToken"]);

$per_page = 20;
$start = $page * $per_page;
$slice = array_slice($services, $start, $per_page);

$key = ['inline_keyboard'=>[]];

foreach($slice as $i => $srv){
$id = $srv['service'];
$name = $srv['name'];

$selected = isset($rshq['import'][$from_id][$id]) ? "✅" : "❌";

$key['inline_keyboard'][] = [[
'text' => "$selected $name",
'callback_data' => "selectsrv|$section_id|$id|$page"
]];
}

 
$nav = [];

if($page > 0){
$prev = $page - 1;
$nav[] = ['text'=>"⬅️",'callback_data'=>"getapi|$section_id|$prev"];
}

if(count($services) > $start + $per_page){
$next = $page + 1;
$nav[] = ['text'=>"➡️",'callback_data'=>"getapi|$section_id|$next"];
}

if(!empty($nav)){
$key['inline_keyboard'][] = $nav;
}


$key['inline_keyboard'][] = [[
'text'=>"✅ اضافه المحدد",
'callback_data'=>"import|$section_id"
]];

$key['inline_keyboard'][] = [[
'text'=>"$NamesBACK",
'callback_data'=>"CHANGE|$section_id"
]];

bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*اختار الخدمات اللي عايز تضيفها*",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($key)
]);
}
if(explode("|",$data)[0] == "selectsrv"){

$section_id = explode("|",$data)[1];
$srv_id = explode("|",$data)[2];
$page = explode("|",$data)[3];

if(isset($rshq['import'][$from_id][$srv_id])){
unset($rshq['import'][$from_id][$srv_id]);
} else {
$rshq['import'][$from_id][$srv_id] = true;
}

SETJSON($rshq);
$services = getServices($rshq["sSite"], $rshq["sToken"]);
$per_page = 20;
$start = $page * $per_page;
$slice = array_slice($services, $start, $per_page);

$key = ['inline_keyboard'=>[]];

foreach($slice as $i => $srv){
$id = $srv['service'];
$name = $srv['name'];
$selected = isset($rshq['import'][$from_id][$id]) ? "✅" : "❌";
$key['inline_keyboard'][] = [[
'text' => "$selected $name",
'callback_data' => "selectsrv|$section_id|$id|$page"
]];
}
$nav = [];
if($page > 0){
$prev = $page - 1;
$nav[] = ['text'=>"⬅️",'callback_data'=>"getapi|$section_id|$prev"];
}
if(count($services) > $start + $per_page){
$next = $page + 1;
$nav[] = ['text'=>"➡️",'callback_data'=>"getapi|$section_id|$next"];
}
if(!empty($nav)){
$key['inline_keyboard'][] = $nav;
}

$key['inline_keyboard'][] = [['text'=>"✅ اضافه المحدد",'callback_data'=>"import|$section_id"]];
$key['inline_keyboard'][] = [['text'=>"$NamesBACK",'callback_data'=>"CHANGE|$section_id"]];
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*اختار الخدمات اللي عايز تضيفها*",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($key)
]);
bot('answerCallbackQuery',[
'callback_query_id'=>$update->callback_query->id,
'text'=>"",
'show_alert'=>false
]);
}
if(explode("|",$data)[0] == "import"){

$section_id = explode("|",$data)[1];

$services = getServices($rshq["sSite"], $rshq["sToken"]);

foreach($services as $srv){
$id = $srv['service'];

if(isset($rshq['import'][$from_id][$id])){

$rshq['xdmaxs'][$section_id][] = $srv['name'];
$rshq['IDSSS'][$section_id][] = $id;
$rshq['min'][$section_id][] = $srv['min'];
$rshq['mix'][$section_id][] = $srv['max'];
$rshq['S3RS'][$section_id][] = $srv['rate'];

$rshq['Web'][$section_id][] = $rshq["sSite"];
$rshq['key'][$section_id][] = $rshq["sToken"];
}
}

unset($rshq['import'][$from_id]);

SETJSON($rshq);

bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"✅ تم اضافه الخدمات بنجاح",
'parse_mode'=>"markdown"
]);
}
// Removed legacy diagnostic command that exposed the Telegram bot token to chat.

if(explode("|",$data)[0]=="editss"){
$section_id = explode("|",$data)[1];
$service_index = explode("|",$data)[2];
$service_name = $rshq['xdmaxs'][$section_id][$service_index];
$service_price = ($rshq['S3RS'][$section_id][$service_index] ?? "1") * 1000;
$service_min = $rshq['min'][$section_id][$service_index] ?? "100";
$service_max = $rshq['mix'][$section_id][$service_index] ?? "1000";
$service_desc = $rshq['WSF'][$section_id][$service_index] ?? "لا يوجد وصف";
$service_id = $rshq['IDSSS'][$section_id][$service_index] ?? "غير محدد";
$service_web = $rshq['Web'][$section_id][$service_index] ?? $rshq["sSite"] ?? "غير محدد";
$service_key = $rshq['key'][$section_id][$service_index] ?? $rshq["sToken"] ?? "غير محدد";
$key = ['inline_keyboard' => []];
$key['inline_keyboard'][] = [['text' => "ربط الخدمه علي الموقع الاساسي", 'callback_data' => "setauto|$section_id|$service_index"]];
$key['inline_keyboard'][] = [['text' => "تعيين سعر الخدمه", 'callback_data' => "setprice|$section_id|$service_index"]];
$key['inline_keyboard'][] = [['text' => "تعيين ايدي الخدمه", 'callback_data' =>"setid|$section_id|$service_index"]];
$key['inline_keyboard'][] = [['text' => "تعيين ادني حد للخدمه", 'callback_data' =>"setmin|$section_id|$service_index"]];
$key['inline_keyboard'][] = [['text' => "تعيين اقصي حد للخدمه", 'callback_data' =>"setmix|$section_id|$service_index"]];
$key['inline_keyboard'][] = [['text' => "تعيين وصف الخدمه", 'callback_data' =>"setdes|$section_id|$service_index"]];
$key['inline_keyboard'][] = [['text' => "تعيين ربط الموقع", 'callback_data' =>"setWeb|$section_id|$service_index"]];
$key['inline_keyboard'][] = [['text' => "تعيين API KEY الموقع", 'callback_data' =>"setkey|$section_id|$service_index"]];
$key['inline_keyboard'][] = [['text' => "امسح الخدمه", 'callback_data' =>"delt|$section_id|$service_index"]];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "edits|$section_id"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*📋 معلومات الخدمه\n\n🔹 اسم الخدمه: $service_name\n🔸 السعر: $service_price $currency_name لكل 1000\n🔹 ايدي الخدمه: $service_id\n🔸 ادني حد: $service_min\n🔹 اقصي حد: $service_max\n🔸 وصف الخدمه: $service_desc\n🔹 ربط الموقع: $service_web\n🔸 API KEY: $service_key\n\nيمكنك التحكم في الخدمه من الازرار ادناه\n*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
$rshq['mode'][$from_id] = null;
$rshq['current_edit_section'] = $section_id;
$rshq['current_edit_service'] = $service_index;
SETJSON($rshq);
}
if(explode("|",$data)[0]=="delt"){
$section_id = explode("|",$data)[1];
$service_index = explode("|",$data)[2];
unset($rshq['xdmaxs'][$section_id][$service_index]);
$rshq['xdmaxs'][$section_id] = array_values($rshq['xdmaxs'][$section_id]);
SETJSON($rshq);
$key = ['inline_keyboard' => []];
foreach ( $rshq['xdmaxs'][$section_id] as $hjjj => $i) {
$key['inline_keyboard'][] = [['text' => "$i", 'callback_data' => "editss|$section_id|$hjjj"], ['text' => "", 'callback_data' => "delets|$section_id|$hjjj"]];
}
$key['inline_keyboard'][] = [['text' => "+ اضافه خدمات الي هذا القسم", 'callback_data' => "add|$section_id"]];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "edits|$section_id"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*الخدمات الموجوده في قسم *".$rshq['NAMES'][$section_id]."*
نظام 24 ساعه: ".($rshq['section_timer'][$section_id] == "on" ? "✅ مفعل" : "❌ معطل")."*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}
if(explode("|",$data)[0]=="setprice"){
$section_id = explode("|",$data)[1];
$service_index = explode("|",$data)[2];
$key = ['inline_keyboard' => []];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "editss|$section_id|$service_index"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*هنا خدمه ".$rshq['xdmaxs'][$section_id][$service_index]." في قسم ".$rshq['NAMES'][$section_id]."ارسل سعر الخدمه الان (سعر 1000)؟
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
$rshq['mode'][$from_id] = "setprice";
$rshq['MGS'][$from_id] = "MGS|$section_id|$service_index";
SETJSON($rshq);
}
if(explode("|",$data)[0]=="setauto"){
$section_id = explode("|",$data)[1];
$service_index = explode("|",$data)[2];
$rshq['Web'][$section_id][$service_index] = $rshq["sSite"];
$rshq['key'][$section_id][$service_index] = $rshq["sToken"];
SETJSON($rshq);
$key = ['inline_keyboard' => []];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "editss|$section_id|$service_index"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*تم ربط الخدمه ".$rshq['xdmaxs'][$section_id][$service_index]." علي الموقع الاساسي 
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}
if(explode("|",$data)[0]=="setmin"){
$section_id = explode("|",$data)[1];
$service_index = explode("|",$data)[2];
$key = ['inline_keyboard' => []];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "editss|$section_id|$service_index"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*هنا خدمه ".$rshq['xdmaxs'][$section_id][$service_index]." في قسم ".$rshq['NAMES'][$section_id]."ارسل ادني عدد للخدمه الان؟
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
$rshq['mode'][$from_id] = "setmin";
$rshq['MGS'][$from_id] = "MGS|$section_id|$service_index";
SETJSON($rshq);
}

if(is_numeric($text) and $rshq['mode'][$from_id] == "setmin"){
if (isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
$mgs = explode("|",$rshq['MGS'][$from_id]);
$section_id = $mgs[1];
$service_index = $mgs[2];
$rshq['min'][$section_id][$service_index] = $text;
SETJSON($rshq);
$key = ['inline_keyboard' => []];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "editss|$section_id|$service_index"]];
bot("sendmessage",[
"chat_id" => $chat_id,
"text" => "تم تعيين ادني حد *". $rshq['xdmaxs'][$section_id][$service_index]."* في قسم *".$rshq['NAMES'][$section_id]."* الى $text",
"parse_mode"=>"markdown",
'reply_markup' => json_encode($key),
]);
$rshq['mode'][$from_id] = null;
$rshq['MGS'][$from_id] = null;
SETJSON($rshq);
}
}
if(explode("|",$data)[0]=="setkey"){
$section_id = explode("|",$data)[1];
$service_index = explode("|",$data)[2];
$key = ['inline_keyboard' => []];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "editss|$section_id|$service_index"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*هنا خدمه ".$rshq['xdmaxs'][$section_id][$service_index]." في قسم ".$rshq['NAMES'][$section_id]."ارسل API KEY الموقع الان؟
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
$rshq['mode'][$from_id] = "setkey";
$rshq['MGS'][$from_id] = "MGS|$section_id|$service_index";
SETJSON($rshq);
}
if($text and $rshq['mode'][$from_id] == "setkey"){
if (isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
$mgs = explode("|",$rshq['MGS'][$from_id]);
$section_id = $mgs[1];
$service_index = $mgs[2];
$rshq['key'][$section_id][$service_index] = $text;
SETJSON($rshq);
$key = ['inline_keyboard' => []];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "editss|$section_id|$service_index"]];
bot("sendmessage",[
"chat_id" => $chat_id,
"text" => "تم تعيين API KEY *". $rshq['xdmaxs'][$section_id][$service_index]."* في قسم *".$rshq['NAMES'][$section_id]."*",
"parse_mode"=>"markdown",
'reply_markup' => json_encode($key),
]);
$rshq['mode'][$from_id] = null;
$rshq['MGS'][$from_id] = null;
SETJSON($rshq);
}
}
if(explode("|",$data)[0]=="setmix"){
$section_id = explode("|",$data)[1];
$service_index = explode("|",$data)[2];
$key = ['inline_keyboard' => []];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "editss|$section_id|$service_index"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*هنا خدمه ".$rshq['xdmaxs'][$section_id][$service_index]." في قسم ".$rshq['NAMES'][$section_id]."ارسل اقصي حد للخدمه الان؟
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
$rshq['mode'][$from_id] = "setmix";
$rshq['MGS'][$from_id] = "MGS|$section_id|$service_index";
SETJSON($rshq);
}
if(is_numeric($text) and $rshq['mode'][$from_id] == "setmix"){
if (isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
$mgs = explode("|",$rshq['MGS'][$from_id]);
$section_id = $mgs[1];
$service_index = $mgs[2];
$rshq['mix'][$section_id][$service_index] = $text;
SETJSON($rshq);
$key = ['inline_keyboard' => []];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "editss|$section_id|$service_index"]];
bot("sendmessage",[
"chat_id" => $chat_id,
"text" => "تم تعيين اقصي حد *". $rshq['xdmaxs'][$section_id][$service_index]."* في قسم *".$rshq['NAMES'][$section_id]."* الى $text",
"parse_mode"=>"markdown",
'reply_markup' => json_encode($key),
]);
$rshq['mode'][$from_id] = null;
$rshq['MGS'][$from_id] = null;
SETJSON($rshq);
}
}
if(is_numeric($text) and $rshq['mode'][$from_id] == "setprice"){
if (isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
$mgs = explode("|",$rshq['MGS'][$from_id]);
$section_id = $mgs[1];
$service_index = $mgs[2];
$bA = $text / 1000;
$rshq['S3RS'][$section_id][$service_index] = $bA;
SETJSON($rshq);
$key = ['inline_keyboard' => []];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "editss|$section_id|$service_index"]];
bot("sendmessage",[
"chat_id" => $chat_id,
"text" => "تم تعيين سعر *". $rshq['xdmaxs'][$section_id][$service_index]."* في قسم *".$rshq['NAMES'][$section_id]."* الى $text $currency_name لكل 1000",
"parse_mode"=>"markdown",
'reply_markup' => json_encode($key),
]);
$rshq['mode'][$from_id] = null;
$rshq['MGS'][$from_id] = null;
SETJSON($rshq);
}
}
if(explode("|",$data)[0]=="setWeb"){
$section_id = explode("|",$data)[1];
$service_index = explode("|",$data)[2];
$key = ['inline_keyboard' => []];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "editss|$section_id|$service_index"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*هنا خدمه ".$rshq['xdmaxs'][$section_id][$service_index]." في قسم ".$rshq['NAMES'][$section_id]."ارسل رابط الموقع؟
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
$rshq['mode'][$from_id] = "setWeb";
$rshq['MGS'][$from_id] = "MGS|$section_id|$service_index";
SETJSON($rshq);
}
if($text and $rshq['mode'][$from_id] == "setWeb"){
if (isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
$IMjoo = parse_url($text);
$INjoo = $IMjoo['host'];
$mgs = explode("|",$rshq['MGS'][$from_id]);
$section_id = $mgs[1];
$service_index = $mgs[2];
$rshq['Web'][$section_id][$service_index] = $INjoo;
SETJSON($rshq);
$key = ['inline_keyboard' => []];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "editss|$section_id|$service_index"]];
bot("sendmessage",[
"chat_id" => $chat_id,
"text" => "تم تعيين ربط موقع *". $rshq['xdmaxs'][$section_id][$service_index]."* في قسم *".$rshq['NAMES'][$section_id]."*",
"parse_mode"=>"markdown",
'reply_markup' => json_encode($key),
]);
$rshq['mode'][$from_id] = null;
$rshq['MGS'][$from_id] = null;
SETJSON($rshq);
}
}
if(explode("|",$data)[0]=="setdes"){
$section_id = explode("|",$data)[1];
$service_index = explode("|",$data)[2];
$key = ['inline_keyboard' => []];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "editss|$section_id|$service_index"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*هنا خدمه ".$rshq['xdmaxs'][$section_id][$service_index]." في قسم ".$rshq['NAMES'][$section_id]."ارسل وصف الخدمه الان؟
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
$rshq['mode'][$from_id] = "setdes";
$rshq['MGS'][$from_id] = "MGS|$section_id|$service_index";
SETJSON($rshq);
}
if($text and $rshq['mode'][$from_id] == "setdes"){
if (isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
$mgs = explode("|",$rshq['MGS'][$from_id]);
$section_id = $mgs[1];
$service_index = $mgs[2];
$rshq['WSF'][$section_id][$service_index] = $text;
SETJSON($rshq);
$key = ['inline_keyboard' => []];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "editss|$section_id|$service_index"]];
bot("sendmessage",[
"chat_id" => $chat_id,
"text" => "تم تعيين وصف *". $rshq['xdmaxs'][$section_id][$service_index]."* في قسم *".$rshq['NAMES'][$section_id]."*",
"parse_mode"=>"markdown",
'reply_markup' => json_encode($key),
]);
$rshq['mode'][$from_id] = null;
$rshq['MGS'][$from_id] = null;
SETJSON($rshq);
}
}
if(explode("|",$data)[0]=="setid"){
$section_id = explode("|",$data)[1];
$service_index = explode("|",$data)[2];
$key = ['inline_keyboard' => []];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "editss|$section_id|$service_index"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*هنا خدمه ".$rshq['xdmaxs'][$section_id][$service_index]." في قسم ".$rshq['NAMES'][$section_id]."ارسل ايدي الخدمه الان ؟
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
$rshq['mode'][$from_id] = "setid";
$rshq['MGS'][$from_id] = "MGS|$section_id|$service_index";
SETJSON($rshq);
}
if(is_numeric($text) and $rshq['mode'][$from_id] == "setid"){
if (isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
$mgs = explode("|",$rshq['MGS'][$from_id]);
$section_id = $mgs[1];
$service_index = $mgs[2];
$rshq['IDSSS'][$section_id][$service_index] = $text;
SETJSON($rshq);
$key = ['inline_keyboard' => []];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "editss|$section_id|$service_index"]];
bot("sendmessage",[
"chat_id" => $chat_id,
"text" => "تم تعيين ايدي خدمه *". $rshq['xdmaxs'][$section_id][$service_index]."* في قسم *".$rshq['NAMES'][$section_id]."* الى $text",
"parse_mode"=>"markdown",
'reply_markup' => json_encode($key),
]);
$rshq['mode'][$from_id] = null;
$rshq['MGS'][$from_id] = null;
SETJSON($rshq);
}
}
if ($data == "addqsm") {
if (isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*ارسل اسم القسم الان *",
'parse_mode' => "markdown",
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => 'رجوع', 'callback_data' => "qsmsa"]],
]
])
]);
$rshq['mode'][$from_id] = $data;
SETJSON($rshq);
}
}

if ($text and $rshq["mode"][$from_id] == "addqsm") {
if (isAdmin($kznn, $chat_id) || $chat_id == $joo ) {

$emoji_id = null;

if(isset($update->message->entities)){
foreach($update->message->entities as $ent){
if($ent->type == "custom_emoji"){
$emoji_id = $ent->custom_emoji_id;

$offset = $ent->offset;
$length = $ent->length;

$text = mb_substr($text, 0, $offset) . mb_substr($text, $offset + $length);
}
}
}

if($emoji_id){
$text = preg_replace('/[\x{1F300}-\x{1FAFF}]/u', '', $text);
}

$text = trim($text);

$kilwaBots = "joo" . rand(0, 999999999999999);

$rshq['qsm'][] = $text . '-' . $kilwaBots;
$rshq['NAMES'][$kilwaBots] = $text;

if($emoji_id){
$rshq['EMOJI'][$kilwaBots] = $emoji_id;
}

bot("sendmessage", [
"chat_id" => $chat_id,
"text" => "تم اضافه هذا القسم بنجاح .

اسم القسم : $text

كود القسم ( $kilwaBots )",
"parse_mode" => "markdown",
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => 'للدخول لهذا القسم', 'callback_data' => "CHANGE|$kilwaBots"]],
[['text' => "$NamesBACK", 'callback_data' => "qsmsa"]],
]
])
]);

$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}
}
$UUS = explode("|", $data);
if ($UUS[0] == "CHANGE") {
if (isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
$kilwaBots = $UUS[1];
if ($rshq['NAMES'][$kilwaBots] != null) {
$key = ['inline_keyboard' => []];
foreach ($rshq['xdmaxs'][$kilwaBots] as $hjjj => $i) {
if($i != null){
$key['inline_keyboard'][] = [['text' => "$i", 'callback_data' => "editss|".$kilwaBots."|$hjjj"], ['text' => "🗑", 'callback_data' => "delets|".$kilwaBots."|$hjjj"]];
}
}
$key['inline_keyboard'][] = [['text' => "+ اضافه خدمه", 'callback_data' => "add|$kilwaBots"]];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "qsmsa"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*مرحبا بك في هذا القسم " . $rshq['NAMES'][$kilwaBots] . "*\nنظام 24 ساعه: ".($rshq['section_timer'][$kilwaBots] == "on" ? "✅ مفعل" : "❌ معطل")."",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
}
}
}
if($UUS[0]=="add"){
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
$section_id = $UUS[1];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*ارسل اسم الخدمه لاضافاتها الي قسم ".$rshq['NAMES'][$section_id]."*",
'parse_mode' => "markdown",
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => 'رجوع', 'callback_data' => "CHANGE|$section_id"]],
]
])
]);
$rshq['mode'][$from_id] = "adders";
$rshq['idxs'][$from_id] = $section_id;
SETJSON($rshq);
}
}
if($text and $rshq['mode'][$from_id] == "adders"){
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
$section_id = $rshq['idxs'][$from_id];
$j = count($rshq['xdmaxs'][$section_id]);
$rshq['xdmaxs'][$section_id][] = $text;
SETJSON($rshq);
$key = ['inline_keyboard' => []];
foreach ($rshq['xdmaxs'][$section_id] as $hjjj => $i) {
if($i != null){
$key['inline_keyboard'][] = [['text' => "$i", 'callback_data' => "editss|$section_id|$hjjj"], ['text' => "", 'callback_data' => "delets|$section_id|$hjjj"]];
}
}
$key['inline_keyboard'][] = [['text' => "+ اضافه خدمه", 'callback_data' => "add|$section_id"]];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "qsmsa"]];
bot("sendmessage",[
"chat_id" => $chat_id,
"text" => "تم اضافه الخدمه *$text* الي قسم *".$rshq['NAMES'][$section_id]."*",
"parse_mode" => "markdown",
'reply_markup' => json_encode($key),
]);
$rshq['mode'][$from_id] = null;
$rshq['idxs'][$from_id] = null;
SETJSON($rshq);
}
}
if($data == "onhdia"){
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
bot("deletemessage",[
'chat_id' => $chat_id,
'message_id' => $message_id,
]);
bot('sendmessage',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"* تم تفعيل الهديه اليوميه .
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
 [['text'=>'رجوع' ,'callback_data'=>"gift_settings"]],
]
])
]);
$rshq['HDIA']= "on";
SETJSON($rshq);
}
}
if($data == "ofhdia"){
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
bot("deletemessage",[
'chat_id' => $chat_id,
'message_id' => $message_id,
]);
bot('sendmessage',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"* تم تعطيل الهديه اليوميه .
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
 [['text'=>'رجوع' ,'callback_data'=>"gift_settings"]],
]
])
]);
$rshq['HDIA']= "of";
SETJSON($rshq);
}
}
if($data == "sAKTHAR"){
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"* ارسل الان العدد ( ادني حد لتحويل الرصيد (
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
 [['text'=>'رجوع' ,'callback_data'=>"general_settings"]],
]
])
]);
$rshq['mode'][$from_id]= $data;
SETJSON($rshq);
}
}
if($text and $rshq['mode'][$from_id] == "sAKTHAR"){
if(is_numeric($text)){
bot("sendmessage",[
'chat_id'=>$chat_id,
'text'=>"تم التعيين بنجاح ادني حد للتحويل هو *$text* $currency_name",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
 [['text'=>'رجوع' ,'callback_data'=>"general_settings"]],
]
])
]);
$rshq['AKTHAR']= $text;
$rshq['mode'][$from_id]= null;
SETJSON($rshq);
}else{
bot("sendmessage",[
'chat_id'=>$chat_id,
'text'=>"ارسل *الارقام* فقط عزيزي",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
 [['text'=>'رجوع' ,'callback_data'=>"general_settings"]],
]
])
]);
}
}
if($data == "sethdia"){
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"* ارسل الان عدد الهدیه الیومیه .
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
 [['text'=>'رجوع' ,'callback_data'=>"gift_settings"]],
]
])
]);
$rshq['mode'][$from_id]= $data;
SETJSON($rshq);
}
}
if($text and $rshq['mode'][$from_id] == "sethdia"){
if(is_numeric($text)){
bot("sendmessage",[
'chat_id'=>$chat_id,
'text'=>"تم التعيين بنجاح عدد الهديه اليوميه هو *$text* $currency_name",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
 [['text'=>'رجوع' ,'callback_data'=>"gift_settings"]],
]
])
]);
$rshq['hdias']= $text;
$rshq['mode'][$from_id]= null;
SETJSON($rshq);
}else{
bot("sendmessage",[
'chat_id'=>$chat_id,
'text'=>"ارسل *الارقام* فقط عزيزي",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
 [['text'=>'رجوع' ,'callback_data'=>"gift_settings"]],
]
])
]);
}
}
if($data == "infoRshq") {
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ) {
if($rshq["sToken"] == null){
$sTok="لم يتم تعيين توكن";
}else{
$tokenValue = (string) $rshq["sToken"];
$sTok = strlen($tokenValue) > 8 ? (substr($tokenValue, 0, 3) . str_repeat("•", 8) . substr($tokenValue, -3)) : "محفوظ (مخفي)";
}
if($rshq["sSite"] == null){
$Sdom="لم يتم تعيين دومين";
}else{
$Sdom=$rshq["sSite"];
}
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*- معلومات حول اعدادات موقع الرشق*
----------------------------
- توكن الموقع : `$sTok`
- دومين موقع الرشق : `$Sdom`

",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
 [['text'=>'تعيين التوكن' ,'callback_data'=>"token"]],
  [['text'=>'تعيين دومين الموقع ' ,'callback_data'=>"SiteDomen"]],
 [['text'=>'رجوع' ,'callback_data'=>"smm_panel"]],
]
])
]);
$rshq['mode'][$from_id]= null;
SETJSON($rshq);
}
}
if($data == "token") {
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل الان توكن الموقع *
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"smm_panel" ]],
]
])
]);
$rshq['mode'][$from_id]= "sToken";
SETJSON($rshq);
}
}
$rnd=rand(999,99999);
if($text and $rshq['mode'][$from_id] == "sToken") {
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ){
bot('sendMessage',[
 'chat_id'=>$chat_id,
 'text'=>"تم حفظ توكن موقع الرشق بنجاح. لن نعرض قيمة المفتاح لأسباب أمنية.
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"smm_panel" ]],
]
])
]);
$rshq['mode'][$from_id]= null;
$rshq["sToken"]= $text;
SETJSON($rshq);
}
}
if($data == "SiteDomen") {
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل الان رابط الموقع *",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"smm_panel" ]],
]
])
]);
$rshq['mode'][$from_id]= "SiteDomen";
SETJSON($rshq);
}
}
$rnd=rand(999,99999);
if($text and $rshq['mode'][$from_id] == "SiteDomen") {
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ){
$rawSite = trim((string) $text);
$normalizedSite = (strpos($rawSite, '://') === false) ? 'https://' . $rawSite : $rawSite;
$siteParts = parse_url($normalizedSite);
$INjoo = strtolower(rtrim((string) ($siteParts['host'] ?? ''), '.'));
if ($INjoo === '' || !preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/i', $INjoo)
    || isset($siteParts['user']) || isset($siteParts['pass']) || isset($siteParts['query']) || isset($siteParts['fragment'])
    || !in_array((string) ($siteParts['path'] ?? ''), ['', '/'], true)) {
    bot('sendMessage', [
        'chat_id' => $chat_id,
        'text' => "❌ رابط الدومين غير صالح. أرسل مثل: bot.tota.click",
        'reply_markup' => json_encode(['inline_keyboard' => [[['text' => 'رجوع', 'callback_data' => 'smm_panel']]]])
    ]);
} else {
    $rshq['mode'][$from_id] = null;
    $rshq["sSite"] = $INjoo;
    SETJSON($rshq);
    bot('sendMessage', [
        'chat_id' => $chat_id,
        'text' => "✅ تم تعيين موقع الرشق: " . $INjoo . "\nمسار API المستخدم: https://" . $INjoo . "/api/v2",
        'reply_markup' => json_encode(['inline_keyboard' => [[['text' => 'العودة إلى إدارة SMM', 'callback_data' => 'smm_panel']]]])
    ]);
}
}
}
if($data == "sCh") {
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل الان معرف القناة مع @ او بدون 
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"general_settings"]],
]
])
]);
$rshq['mode'][$from_id]= "sCh";
SETJSON($rshq);
}
}
if($text and $rshq['mode'][$from_id] == "sCh") {
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ){
$text = str_replace("@",null,$text);
bot('sendMessage',[
 'chat_id'=>$chat_id,
 'text'=>"تم تعيين قناة الاثباتات [@$text] تأكد من ان البوت مشرف بالقناة 
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"general_settings"]],
]
])
]);
$rshq['mode'][$from_id]= null;
$rshq["sCh"]= "@".$text;
SETJSON($rshq);
}
}
if($data == "hdiamk" ) {
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل عدد الرصيد داخل الهديه

*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"gift_settings"]],
]
])
]);
$rshq['mode'][$from_id]= "hdiMk0";
SETJSON($rshq);
}
}
if($text and $rshq['mode'][$from_id] == "hdiMk0") {
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ){
bot('sendMessage',[
 'chat_id'=>$chat_id,
 'text'=>"• ارسل الان عدد الاشخاص لاستخدام هذا الهديه وتحته اسم الاكود
مثلا

100
joo
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"gift_settings"]],
]
])
]);
$rshq['mode'][$from_id]= "hdiMk";
$rshq['_HD'][$from_id]= $text;
$rshq["kilwa".$rnd]= "on|$text";
SETJSON($rshq);
}
}
$rnd=rand(999,99999);
if($text and $rshq['mode'][$from_id] == "hdiMk") {
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ){
if($text){
$text1 = $rshq['_HD'][$from_id];
$mts = explode("\n",$text)[1];
$text = explode("\n",$text)[0];
if($mts and $text){
bot('sendMessage',[
 'chat_id'=>$chat_id,
 'text'=>"• تم صنع كود نقاط جديد ✨
----------------------------
🏷- الكود : `". $mts."`
📦- عدد الرصيد : $text1 $currency_name
👤- عدد الاشخاص : $text

🤖- بوت الرشق : [@".bot('getme','bot')->result->username. "]
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"gift_settings"]],
]
])
]);
$rshq['mode'][$from_id]= null;
$rshq[$mts]= "on|$text1|$text";
$rshq["A#D".$mts]= "$text";
SETJSON($rshq);
 }
} else {
bot('sendMessage',[
'chat_id'=>$chat_id,
'text'=>"ارسل *الارقام* فقط!!
 ",
 'parse_mode'=>"markdown",
 'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"$NamesBACK",'callback_data'=>"gift_settings"]],
]
 ])
]);
}
}
}
if($data == "onrshq") {
if(isAdmin($kznn, $chat_id) || $chat_id == $joo) {
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*تم فتح قسم الرشق
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"general_settings"]],
]
])
]);
$rshq['rshqG']= "on";
SETJSON($rshq);
} 
}

if($data == "ofrshq") {
if(isAdmin($kznn, $chat_id) || $chat_id == $joo) {
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*تم قفل قسم الرشق
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"general_settings"]],
]
])
]);
$rshq['rshqG']= "of";
SETJSON($rshq);
}
}
if($data == "coins" ) {
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*ارسل ايدي الشخص الان

*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"member_control"]],
]
])
]);
$rshq['mode'][$from_id]= "coins";
SETJSON($rshq);
}
}
if($text and $rshq['mode'][$from_id] == "coins") {
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ){
bot('sendMessage',[
 'chat_id'=>$chat_id,
 'text'=>" ارسل عدد الرصيد لاضافته للشخص

اذا تريد تخصم كتب  -
مثال للخصم:  -500
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"member_control"]],
]
])
]);
$rshq['mode'][$from_id]= "coins2";
$rshq['id'][$from_id]= "$text";
SETJSON($rshq);
}
}
if($text and $rshq['mode'][$from_id] == "coins2") {
if(isAdmin($kznn, $chat_id) || $chat_id == $joo ){
if($text != $rshq['id'][$from_id] ){
bot('sendMessage',[
 'chat_id'=>$chat_id,
 'text'=>"تم اضافه $text $currency_name ل". $rshq['id'][$from_id]. "",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"member_control"]],
]
])
]);
$rshq['mode'][$from_id]= null;
$rshq["coin"][$rshq['id'][$from_id]] += $text;
SETJSON($rshq);
}
}
}


// Legacy JSON coin balances are not USD and must never enter active pricing logic.
$coin = 0;
$bot_tlb = $rshq['bot_tlb'] ?? 0;

$share = $rshq["mshark"][$from_id] ?? 0;
$tlby = $rshq["tlby"][$from_id] ?? 0;
$start_message = $rshq['start_message'] ?? "🛒 <b>أهلاً بك في CR7 STORE</b>

<blockquote>بوابتك إلى المنتجات الرقمية — تسليم فوري على مدار الساعة</blockquote>

<blockquote>👤 <b>معلومات الحساب</b>
🔤 المعرّف: <code>{user_id}</code>
👤 الاسم: {first_name}
📩 اليوزر: {username}
💰 الرصيد: <b>{balance}</b></blockquote>

اختر من القائمة بالأسفل ⬇️";
$chnl_clean = str_replace('@', '', $chnl);
$Rjoo = [
'inline_keyboard'=>[
[['text'=>"📦 كل المنتجات",'callback_data'=>"user_market","style"=>"success","icon_custom_emoji_id"=>"5895407084131848348"]],
[['text'=>__('btn_subscriptions'),'callback_data'=>"canboso_shop","style"=>"success"]],
[['text'=>"الخدمات",'callback_data'=>"service","style"=>"success","icon_custom_emoji_id"=>"5278436402156031854"]],
[['text'=>__('btn_account'),'callback_data'=>"acc","style"=>"primary","icon_custom_emoji_id"=>"5231200819986047254"],['text'=>__('btn_referral'),'callback_data'=>"referral","style"=>"primary"]],
[['text'=>"⚙️ الإعدادات",'callback_data'=>"settings","style"=>"primary"],['text'=>__('btn_deposit_usd'),'callback_data'=>"w|deposit","style"=>"success"]],
[['text'=>__('btn_recharge_code'),'callback_data'=>"hdia","style"=>"success"]],
[['text'=>__('btn_track_order'),'callback_data'=>"infotlb","style"=>"primary","icon_custom_emoji_id"=>"5231012545799666522"],['text'=>__('btn_orders'),'callback_data'=>"myrders","style"=>"primary","icon_custom_emoji_id"=>"5197269100878907942"]],
[['text'=>__('btn_proofs'),'url'=>"https://t.me/$chnl_clean","style" => "primary","icon_custom_emoji_id" => "5854722989240619332"]],
[['text'=>__('btn_terms'),'callback_data'=>"termss","style" => "danger","icon_custom_emoji_id" => "5334544901428229844"]],

[['text'=>__('btn_order_count', ['count' => $bot_tlb]),'callback_data'=>"نن","style" => "success","icon_custom_emoji_id" => "6296577138615125756"]],
]
];
if($data == "user_bot_channels"){
$key = ['inline_keyboard' => []];
if(isset($rshq['bot_channels']) && is_array($rshq['bot_channels'])){
foreach($rshq['bot_channels'] as $channel){
$key['inline_keyboard'][] = [['text' => $channel['name'], 'url' => $channel['link'],"style" => "danger","icon_custom_emoji_id" => "5895407084131848348"]];
}
}
$key['inline_keyboard'][] = [['text'=>"$NamesBACK",'callback_data'=>"tobot","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*• اهلا بك في قسم قنوات البوت ![📭](tg://emoji?id=5251203410396458957) 
*• اختر القناة التي تريد الاشتراك فيها* ![🌀](tg://emoji?id=5461151367559141950) 
*
",
'parse_mode' => "markdownV2",
'reply_markup' => json_encode($key),
]);
}
if($data == "user_funding_main"){
$funding_status = $rshq['funding_status'] ?? "on";
if($funding_status == "off"){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*نظام التمويل مغلق حاليا ❌
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>$NamesBACK,'callback_data'=>"tobot"]],
]
])
]);
return;
}
$s3rtmoil = $rshq["s3rtmoil"]?? "12";
$idna = $tmoil["tmoils"]?? "10";
$terms = $tmoil['funding_terms'] ?? "📋 شروط التمويل:\n1. يجب أن يكون البوت مشرفاً في قناتك\n2. الحد الأدنى للتمويل هو {min_count} عضو\n3. سعر العضو الواحد {price} {currency}\n4. يتم خصم الرصيد فور إنشاء الطلب\n5. لا يمكن استرجاع الرصيد بعد إنشاء الطلب";
$terms = str_replace("{min_count}", $idna, $terms);
$terms = str_replace("{price}", $s3rtmoil, $terms);
$terms = str_replace("{currency}", $currency_name, $terms);
$key = ['inline_keyboard' => []];
$key['inline_keyboard'][] = [['text' => " تمويل قناتك", 'callback_data' => "tmoil-kilwa","style" => "primary","icon_custom_emoji_id" => "5895407084131848348"]];
$key['inline_keyboard'][] = [['text' => " الاشتراك في القنوات", 'callback_data' => "joins|1","style" => "primary","icon_custom_emoji_id" => "6008220984346152956"]];
$key['inline_keyboard'][] = [['text' => " قنوات تحت التمويل", 'callback_data' => "user_active_fundings","style" => "primary","icon_custom_emoji_id" => "5251203410396458957"]];
$key['inline_keyboard'][] = [['text'=>"$NamesBACK",'callback_data'=>"tobot","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*💥 اهلا بك في قسم التمويل

$terms

📊 رصيدك الحالي: $coin $currency_name
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
}
if($data == "user_active_fundings"){
$buttons = [];
if(empty($tmoil['db']['chs'])){
$buttons[] = [['text' => "لا توجد قنوات تحت التمويل حالياً", 'callback_data' => "noop"]];
} else {
foreach($tmoil['db']['chs'] as $chs){
$idM = $tmoil['chanels']["id_$chs"];
$ci = $tmoil['db'][$idM]["count"];
$vx = $ci - $tmoil['db'][$idM]["startc"];
$buttons[] = [['text' => "@$chs 📡 ($vx / $ci)", 'callback_data' => "view_funding_channel|$chs"]];
}
}
$buttons[] = [['text' => "$NamesBACK", 'callback_data' => "user_funding_main"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*📡 القنوات التي تحت التمويل حالياً:
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode(['inline_keyboard' => $buttons]),
]);
}
if($data_[0] == "view_funding_channel"){
$chs = $data_[1];
$idM = $tmoil['chanels']["id_$chs"];
if(!$idM || !isset($tmoil['db'][$idM])){
bot('answerCallbackQuery', ['callback_query_id'=>$update->callback_query->id, 'text'=>"القناة غير موجودة"]);
return;
}
$ci = $tmoil['db'][$idM]["count"];
$vx = $ci - $tmoil['db'][$idM]["startc"];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*📡 تفاصيل القناة\n\nقناة: @$chs\nالعدد المطلوب: $ci\nالعدد المتبقي: $vx\n\nيمكنك الاشتراك فيها لكسب نقاط*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => "✅ الاشتراك", 'callback_data' => "joins|1"]],
[['text' => "$NamesBACK", 'callback_data' => "user_active_fundings"]],
]
]),
]);
}
if($data == "user_market"){
// Route the main-menu marketplace button to the integrated S7SH catalog.
// The old market_sections array is empty on this deployment, so its legacy
// handler displayed only a Back button and no categories.
store_show_categories($db, $rshq, $chat_id, $message_id);
}
if(explode("|",$data)[0] == "user_market_products"){
$code = explode("|",$data)[1];
$key = ['inline_keyboard' => []];
if(isset($rshq['market_sections'][$code]['products'])){
foreach($rshq['market_sections'][$code]['products'] as $pcode => $product){
$key['inline_keyboard'][] = [['text' => $product['name']." - السعر: ".$product['price'], 'callback_data' => "buy_product|$code|$pcode"]];
}
}
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "user_market"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*قسم: ".$rshq['market_sections'][$code]['name']."*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
}
if(explode("|",$data)[0] == "buy_product"){
$code = explode("|",$data)[1];
$pcode = explode("|",$data)[2];
$product = $rshq['market_sections'][$code]['products'][$pcode];
$key = ['inline_keyboard' => []];
$key['inline_keyboard'][] = [['text' => "تأكيد الشراء ✅", 'callback_data' => "confirm_buy|$code|$pcode"]];
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "user_market_products|$code"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*المنتج: ".$product['name']."
الوصف: ".$product['description']."
السعر: ".$product['price']." $currency_name
رصيدك: $coin $currency_name
هل تريد شراء هذا المنتج؟
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode($key),
]);
}
if(explode("|",$data)[0] == "confirm_buy"){
$code = explode("|",$data)[1];
$pcode = explode("|",$data)[2];
$product = $rshq['market_sections'][$code]['products'][$pcode];
if($coin >= $product['price']){
$rshq["coin"][$from_id] -= $product['price'];
$rshq["market_purchases"][$from_id][] = [
'product' => $product['name'],
'price' => $product['price'],
'time' => date('Y-m-d H:i:s'),
'section' => $rshq['market_sections'][$code]['name']
];
SETJSON($rshq);
$proof_text = $rshq['channel_proof_text'] ?? "✅ تم شراء المنتج بنجاح\nالمنتج: {product_name}\nالسعر: {price} {currency}\nالمستخدم: {user_name}\nالايدي: {user_id}";
$proof_text = str_replace("{product_name}", $product['name'], $proof_text);
$proof_text = str_replace("{price}", $product['price'], $proof_text);
$proof_text = str_replace("{currency}", $currency_name, $proof_text);
$proof_text = str_replace("{user_name}", $name, $proof_text);
$proof_text = str_replace("{user_id}", $from_id, $proof_text);
$proof_text = str_replace("{username}", $user, $proof_text);
if($chnl){
bot('sendMessage',[
'chat_id'=>$chnl,
'text'=>$proof_text,
'parse_mode'=>"markdown",
]);
}
bot('sendMessage',[
'chat_id'=>$joo,
'text'=>"🛍️ شراء جديد من الماركت\n- المنتج: ".$product['name']."\n- السعر: ".$product['price']." $currency_name\n- المشتري: [$name](tg://user?id=$from_id)\n- ايدي المشتري: `$from_id`\n- يوزر: [@$user]\n- القسم: ".$rshq['market_sections'][$code]['name'],
'parse_mode'=>"markdown",
]);
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*تم شراء المنتج بنجاح ✅
المنتج: ".$product['name']."
السعر: ".$product['price']." $currency_name
رصيدك المتبقي: ".($coin - $product['price'])." $currency_name
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => "$NamesBACK", 'callback_data' => "user_market"]],
]
])
]);
}else{
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "*رصيدك غير كافي للشراء ❌
رصيدك: $coin $currency_name
سعر المنتج: ".$product['price']." $currency_name
*
",
'parse_mode' => "markdown",
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => "$NamesBACK", 'callback_data' => "user_market_products|$code"]],
]
])
]);
}
}
if($data == "myrders"){
$orders_text = "";
if(isset($rshq["orders"][$from_id])){
foreach($rshq["orders"][$from_id] as $m){
$orders_text .= $m."\n";
}
}
if($orders_text == ""){
$orders_text = "لا توجد طلبات";
}
bot('editmessagetext',[
'chat_id'=>$chat_id,
'message_id' => $message_id,
'text'=>"• اهلا بك في قسم طلباتي ! 🛍
----------------------------
`$orders_text`
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"tobot","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
]
])
]);
}
$JAWA = $rshq['JAWA'];
if($data == "termss"){
if($rshq['KLISHA'] == null){
bot('editmessagetext',[
'chat_id'=>$chat_id,
'message_id' => $message_id,
'text'=>"• لم تتم التعين",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"tobot","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
]
])
]);
}else{
$k=$rshq['KLISHA'];
bot('editmessagetext',[
'chat_id'=>$chat_id,
'message_id' => $message_id,
'text'=>" $k
",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"tobot","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
]
])
]);
}
}
if($data == "JAWA"){
if($rshq['JAWA'] == null) {
bot('editmessagetext',[
'chat_id'=>$chat_id,
'message_id' => $message_id,
'text'=>"لم يتم تعيين كليشه
",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"linkme" ]],
]
])
]);
} else {
bot('editmessagetext',[
'chat_id'=>$chat_id,
'message_id' => $message_id,
'text'=>$rshq['JAWA'],
'reply_markup'=>json_encode([
'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"linkme" ]],
]
])
]);
}
}

function cr7_localized_main_keyboard(string $channel, int $orderCount): array
{
    // Keep this keyboard identical to the regular /start menu so switching
    // languages never hides FOX or the language-settings entry.
    return [
        [['text' => __('btn_services'), 'callback_data' => 'service', 'style' => 'success', 'icon_custom_emoji_id' => '5278436402156031854']],
        [['text' => __('btn_subscriptions'), 'callback_data' => 'canboso_shop', 'style' => 'success']],
        [['text' => __('btn_flexy'), 'callback_data' => 'flexy|home', 'style' => 'success']],
        [
            ['text' => __('btn_market'), 'callback_data' => 'user_market', 'style' => 'success', 'icon_custom_emoji_id' => '5895407084131848348'],
            ['text' => __('btn_fox'), 'callback_data' => 'fox|home', 'style' => 'success']
        ],
        [
            ['text' => __('btn_account'), 'callback_data' => 'acc', 'style' => 'primary', 'icon_custom_emoji_id' => '5231200819986047254'],
            ['text' => __('btn_lang'), 'callback_data' => 'lang|menu']
        ],
        [
            ['text' => __('btn_referral'), 'callback_data' => 'referral', 'style' => 'primary'],
            ['text' => __('btn_recharge_code'), 'callback_data' => 'hdia', 'style' => 'success']
        ],
        [
            ['text' => __('btn_track_order'), 'callback_data' => 'infotlb', 'style' => 'primary', 'icon_custom_emoji_id' => '5231012545799666522'],
            ['text' => __('btn_orders'), 'callback_data' => 'myrders', 'style' => 'primary', 'icon_custom_emoji_id' => '5197269100878907942']
        ],
        [['text' => __('btn_proofs'), 'url' => 'https://t.me/' . $channel, 'style' => 'primary', 'icon_custom_emoji_id' => '5854722989240619332']],
        [
            ['text' => __('btn_deposit_usd'), 'callback_data' => 'w|deposit', 'style' => 'success', 'icon_custom_emoji_id' => '5359437015752401733'],
            ['text' => __('btn_terms'), 'callback_data' => 'termss', 'style' => 'danger', 'icon_custom_emoji_id' => '5334544901428229844']
        ],
        [['text' => (($GLOBALS['ACTIVE_USER_LANG'] ?? 'ar') === 'en' ? '💱 Switch to ' : '💱 تبديل العملة إلى ') . ((($GLOBALS['ACTIVE_USER_CURRENCY'] ?? 'USD') === 'DZD') ? 'USD' : 'DZD'), 'callback_data' => 'currency|toggle', 'style' => 'primary']],
        [['text' => __('btn_order_count', ['count' => $orderCount]), 'callback_data' => 'نن', 'style' => 'success', 'icon_custom_emoji_id' => '6296577138615125756']]
    ];
}

function parse_start_message($message, $coin, $currency_name, $share, $tlby, $from_id, $name, $user){

$walletBalanceText = function_exists('wallet_balance') && isset($GLOBALS['db'])
    ? wallet_format_display_currency(wallet_balance($GLOBALS['db'], (int) $from_id))
    : '$0.00';
if (($GLOBALS['ACTIVE_USER_LANG'] ?? (defined('USER_LANG') ? USER_LANG : 'ar')) === 'en') {
    $message = "🛒 <b>Welcome to CR7 STORE</b>\n\n"
        . "<blockquote>Your gateway to digital products — instant delivery, 24/7</blockquote>\n\n"
        . "<blockquote>👤 <b>Account Information</b>\n"
        . "🔤 User ID: <code>{user_id}</code>\n"
        . "👤 Name: {first_name}\n"
        . "📩 Username: {username}\n"
        . "💰 Balance: <b>{balance}</b></blockquote>\n\n"
        . "Choose an option below ⬇️";
}
$message = str_replace("{balance}", $walletBalanceText, $message);
$message = str_replace("{currency}", (($GLOBALS['ACTIVE_USER_CURRENCY'] ?? 'USD') === 'DZD' ? 'DZD' : 'USD'), $message);
$message = str_replace("{invites}", $share, $message);
$message = str_replace("{orders_count}", $tlby, $message);
$message = str_replace("{user_id}", $from_id, $message);
$message = str_replace("{first_name}", $name, $message);
$usernameText = trim((string) $user);
if ($usernameText === '') {
    $usernameText = (($GLOBALS['ACTIVE_USER_LANG'] ?? (defined('USER_LANG') ? USER_LANG : 'ar')) === 'en')
        ? 'Not set'
        : 'غير محدد';
}
$message = str_replace("{username}", $usernameText, $message);

// Migrate a previously saved CR7 welcome template to the quoted account block.
if (strpos($message, '<blockquote>👤 <b>معلومات الحساب</b>') === false) {
    $message = preg_replace(
        '/(👤 <b>معلومات الحساب<\/b>)(.*?)(?=\n\nاختر من القائمة)/s',
        '<blockquote>$1$2</blockquote>',
        $message,
        1
    );
}

$message = preg_replace('/\*\*(.*?)\*\*/s', '<b>$1</b>', $message);
$message = preg_replace('/!!(.*?)!!/s', '<b>$1</b>', $message);

return $message;
}

$start_message = $rshq['start_message'] ?? "🛒 <b>أهلاً بك في CR7 STORE</b>\n\n<blockquote>بوابتك إلى المنتجات الرقمية — تسليم فوري على مدار الساعة</blockquote>\n\n<blockquote>👤 <b>معلومات الحساب</b>\n🔤 المعرّف: <code>{user_id}</code>\n👤 الاسم: {first_name}\n📩 اليوزر: {username}\n💰 الرصيد: <b>{balance}</b></blockquote>\n\nاختر من القائمة بالأسفل ⬇️";



function handleInvite($from_id, $inviter_id, $chat_id, $name, $user, &$rshq, &$joo, $db) {
global $currency_name, $usrbot;
$coinshare_value = $rshq["coinshare"] ?? 25;
$inviter_id_clean = (int)str_replace(" ", "", $inviter_id);
$from_id_clean = (int)$from_id;
if($inviter_id_clean == $from_id_clean) {
bot('sendMessage', [
'chat_id' => $chat_id,
'text' => "⚠️ لا يمكنك استخدام رابط الدعوة الخاص بك ✅"
]);
return false;
}
if(isset($rshq["invited_users"][$from_id_clean])) {
bot('sendMessage', [
'chat_id' => $chat_id,
'text' => "ℹ️ لقد استخدمت رابط دعوة من قبل ولا يمكنك استخدام آخر"
]);
return false;
}
wallet_referral_set_attribution($db, $from_id_clean, $inviter_id_clean);
// Legacy point rewards are paused during the USD migration. Keep referral
// attribution and invite statistics, but never convert old point settings to USD.
if(!isset($rshq["mshark"][$inviter_id_clean])) $rshq["mshark"][$inviter_id_clean] = 0;
$rshq["mshark"][$inviter_id_clean] += 1;
$rshq["invited_users"][$from_id_clean] = $inviter_id_clean;
if(!isset($joo['joo']['send']['uname'])) $joo['joo']['send']['uname'] = [];
if(!isset($joo['joo']['send']['add'])) $joo['joo']['send']['add'] = [];
if(!in_array($inviter_id_clean, $joo['joo']['send']['uname'])){
$joo['joo']['send']['uname'][] = $inviter_id_clean;
$joo['joo']['send']['add'][] = 1;
} else {
$yes = array_search($inviter_id_clean, $joo['joo']['send']['uname']);
$joo['joo']['send']['add'][$yes] += 1;
}
setData($db, 'joo_data', 'joo', $joo);
SETJSON($rshq);
bot('sendMessage',[
'chat_id'=>$chat_id,
'text'=>"✅ تم تسجيل الدعوة بنجاح!\n📊 تمت إضافة الدعوة إلى إحصاءات صاحب الرابط.\n💵 مكافآت الدولار ستُفعّل بعد اعتماد قيمتها وقواعدها.",
'parse_mode'=>"Markdown",
]);
$inviter_name = bot('getChat',['chat_id'=>$inviter_id_clean])->result->first_name ?? "المستخدم";
bot('sendMessage',[
'chat_id'=>$inviter_id_clean,
'text'=>"🎉 قام صديقك [$name](tg://user?id=$from_id_clean) بالدخول عبر رابط دعوتك!\n📊 تمت إضافة الدعوة إلى إحصاءاتك.\n💵 مكافآت الدولار غير مفعّلة حاليًا إلى حين اعتماد قيمتها وقواعدها.",
'parse_mode'=>"Markdown",
]);
return true;
}

$invite_code = null;
$freeGiftInviterId = null;
$text_clean = trim($text);
if (strpos($text_clean, "/start") === 0) {
    $parts = preg_split('/\\s+/', $text_clean);
    $payload = (string) ($parts[1] ?? '');
    if (preg_match('/^fgref_([0-9]{1,20})$/', $payload, $match)) {
        $freeGiftInviterId = (int)$match[1];
    } elseif (preg_match('/^ref_([A-Z0-9]{8})$/i', $payload, $match)) {
        $invite_code = wallet_referral_resolve_code($db, $match[1]);
    } elseif (preg_match('/^[0-9]+$/', $payload)) {
        $invite_code = (int) $payload;
    }
}
if ($invite_code === null && isset($update->message->entities)) {
    foreach ($update->message->entities as $entity) {
        if ($entity->type === "url" || $entity->type === "text_link") {
            $url = $entity->url ?? substr($text_clean, $entity->offset, $entity->length);
            if (preg_match('/[?&]start=ref_([A-Z0-9]{8})/i', $url, $match)) {
                $invite_code = wallet_referral_resolve_code($db, $match[1]);
                break;
            }
            if (preg_match('/[?&]start=([0-9]+)/', $url, $match)) {
                $invite_code = (int) $match[1];
                break;
            }
        }
    }
}
$isInviteLink = ($invite_code !== null && $invite_code > 0);
$isFreeGiftInviteLink = ($freeGiftInviterId !== null && $freeGiftInviterId > 0);
$isNormalStart = ($text_clean == "/start" || $text_clean == "/start " || $isFreeGiftInviteLink);
$isUserStart = ($text_clean == "/stat");

if($isInviteLink || $isNormalStart) {
 // Only a Telegram user with no earlier bot registration can qualify as a new invite.
 $isFirstBotVisit = empty($rshq['registered_at'][$from_id]) && empty($rshq['invited_users'][$from_id]);
 // Existing store accounts are never eligible as newly invited users.
 if ($isFirstBotVisit) {
     $existingAccount = $db->prepare('SELECT telegram_id FROM cr7_accounts WHERE telegram_id=? LIMIT 1');
     if ($existingAccount) {
         $existingAccount->bind_param('i', $from_id);
         if ($existingAccount->execute() && $existingAccount->get_result()->fetch_assoc()) $isFirstBotVisit = false;
         $existingAccount->close();
     }
 }
 // Persist the first date this account was seen by the current bot version.
 if ($isFirstBotVisit) {
     $rshq['registered_at'][$from_id] = time();
 }
 if ($isFreeGiftInviteLink && $isFirstBotVisit && $freeGiftInviterId !== (int)$from_id) {
     try {
         cr7_free_gift_record_pending_invite($db, (int)$freeGiftInviterId, (int)$from_id);
         // Commit attribution before onboarding can exit, then restore the webhook transaction.
         $db->commit();
         $db->begin_transaction();
     } catch (Throwable $e) {
         error_log('Free gift referral attribution failed: '.get_class($e));
     }
 }
// Reset wallet flow to ensure /start always returns to main menu
$rshq['wallet_flow'][$from_id] = null;
SETJSON($rshq);
$inviter_id = $isInviteLink ? $invite_code : (($isNormalStart && !$isFreeGiftInviteLink && isset($rshq['HACK'][$from_id])) ? $rshq['HACK'][$from_id] : null);
$existingLang = $rshq['user_languages'][$from_id] ?? null;
// Preserve referral attribution without sending any extra message before the
// first-time language picker has been completed.
if ($inviter_id && (int) $inviter_id !== (int) $from_id && !isset($rshq['invited_users'][$from_id])) {
    if (!$existingLang) {
        $rshq['pending_invite_after_language'][$from_id] = (int) $inviter_id;
        SETJSON($rshq);
    } else {
        handleInvite($from_id, $inviter_id, $chat_id, $name, $user, $rshq, $joo, $db);
    }
}
$start_msg = parse_start_message($start_message, $coin, $currency_name, $share, $tlby, $from_id, $name, $user);

// If user hasn't selected language yet, show language selection
if (!$existingLang) {
    $rows = [];
    foreach ($SUPPORTED_LANGUAGES as $code => $info) {
        $rows[] = [[
            'text' => $info['flag'] . ' ' . $info['native'],
            'callback_data' => 'lang|set|' . $code,
        ]];
    }
    bot('sendMessage', [
        'chat_id' => $chat_id,
        'text' => __('lang_title'),
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => $rows]),
    ]);
    exit;
}
if (!in_array((string) ($rshq['user_currency'][(int) $from_id] ?? ''), ['USD', 'DZD'], true)) {
    cr7_send_currency_picker((int) $chat_id);
    exit;
}

if (!cr7_auth_is_logged_in($db, (int) $from_id)) {
    cr7_auth_send_welcome((int) $chat_id);
    exit;
}

// A normal /start is answered once, below, with the dynamic main menu.
// Only deep-link starts (with an invite code) need this welcome right here.
if($isInviteLink) {
    bot('sendMessage',[
    'chat_id'=>$chat_id,
    'text'=>$start_msg,
    'parse_mode'=>"HTML",
    'reply_markup'=>json_encode($Rjoo)
    ]);
}
$rshq['HACKER'][$from_id] = null;
$rshq['HACK'][$from_id] = null;
SETJSON($rshq);
}
if($isUserStart) {
$start_msg = parse_start_message($start_message, $coin, $currency_name, $share, $tlby, $from_id, $name, $user);
bot('sendMessage',[
'chat_id'=>$chat_id,
'text'=>$start_msg,
'parse_mode'=>"HTML",
'reply_to_message_id'=>$message_id,
'reply_markup'=>json_encode($Rjoo)
]);
}
$start_msg = parse_start_message($start_message, $coin, $currency_name, $share, $tlby, $from_id, $name, $user);
$reply_markup = [];

// ===== أمر تغيير اللغة =====
if ($text_clean === '/lang' || $text_clean === '/language') {
    $rows = [];
    foreach ($SUPPORTED_LANGUAGES as $code => $info) {
        $rows[] = [[
            'text' => $info['flag'] . ' ' . $info['native'],
            'callback_data' => 'lang|set|' . $code,
        ]];
    }
    $rows[] = [['text' => __('lang_back'), 'callback_data' => 'lang|back']];
    bot('sendMessage', [
        'chat_id' => $chat_id,
        'text' => __('lang_title'),
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode(['inline_keyboard' => $rows]),
    ]);
    exit;
}

if (($joo['main_buttons_status'] ?? "✅") == "✅") {
$reply_markup[] = [['text'=>__("btn_services"),'callback_data'=>"service","style"=>"success","icon_custom_emoji_id"=>"5278436402156031854"]];
$reply_markup[] = [['text'=>__('btn_subscriptions'),'callback_data'=>"canboso_shop","style"=>"success"]];
$reply_markup[] = [['text'=>__('btn_flexy'),'callback_data'=>"flexy|home","style"=>"success"]];
$reply_markup[] = [['text'=>__('btn_market'),'callback_data'=>"user_market","style"=>"success","icon_custom_emoji_id"=>"5895407084131848348"], ['text'=>__('btn_fox'),'callback_data'=>"fox|home","style"=>"success"]];
$reply_markup[] = [['text'=>__('btn_account'),'callback_data'=>"acc","style"=>"primary","icon_custom_emoji_id"=>"5231200819986047254"], ['text' => __('btn_lang'), 'callback_data' => 'lang|menu']];
$reply_markup[] = [['text'=>__('btn_referral'),'callback_data'=>"referral","style"=>"primary"], ['text'=>__('btn_recharge_code'),'callback_data'=>"hdia","style"=>"success"]];
$reply_markup[] = [['text'=>__('btn_track_order'),'callback_data'=>"infotlb","style"=>"primary","icon_custom_emoji_id"=>"5231012545799666522"],['text'=>__('btn_orders'),'callback_data'=>"myrders","style"=>"primary","icon_custom_emoji_id"=>"5197269100878907942"]];
$reply_markup[] = [['text'=>__('btn_proofs'),'url'=>"https://t.me/$chnl_clean","style" => "primary","icon_custom_emoji_id" => "5854722989240619332"]];
$reply_markup[] = [['text'=>__('btn_deposit_usd'),'callback_data'=>"w|deposit","style" => "success","icon_custom_emoji_id" => "5359437015752401733"],['text'=>__('btn_terms'),'callback_data'=>"termss","style" => "danger","icon_custom_emoji_id" => "5334544901428229844"]];
$reply_markup[] = [['text' => (($GLOBALS['ACTIVE_USER_LANG'] ?? 'ar') === 'en' ? '💱 Switch to ' : '💱 تبديل العملة إلى ') . ((($GLOBALS['ACTIVE_USER_CURRENCY'] ?? 'USD') === 'DZD') ? 'USD' : 'DZD'), 'callback_data' => 'currency|toggle', 'style' => 'primary']];

$reply_markup[] = [['text'=>__('btn_order_count', ['count' => $bot_tlb]),'callback_data'=>"نن","style" => "success","icon_custom_emoji_id" => "6296577138615125756"]];

}
if($isNormalStart){

$rows = $joo['rows'] ?? [];
foreach ($rows as $row) {
$currentRow = [];
foreach ($row as $btn_id) {
if (isset($joo['joos'][$btn_id])) {
$btn = $joo['joos'][$btn_id];
if (preg_match('/نقاط|نقطة|تجميع الرصيد|رصيد مجاني/u', (string) ($btn['name'] ?? ''))) {
    continue;
}
$customCallback = ($btn['Type'] ?? '') === 'callback' ? (string) ($btn['mo'] ?? '') : (string) $btn_id;
$customParts = explode('|', $customCallback);
$customAction = $customParts[0];
$customWalletAction = $customParts[1] ?? '';
$customButtonName = (string) ($btn['name'] ?? '');
if (($customAction === 'w' && in_array($customWalletAction, ['home', 'history'], true))
    || str_contains($customButtonName, 'محفظة الدولار')
    || str_contains($customButtonName, 'سجل المحفظة')) {
    continue;
}
if (legacy_point_callback_is_blocked($customCallback)
    && !in_array($customAction, ['user_market', 'myrders', 'infotlb'], true)) {
    continue;
}
$color = $btn['color'] ?? "default";
if($color == "default"){$color = "";}
$emoji = $btn['emoji'] ?? null;
if ($btn['Type'] == "callback") {
if($emoji){
$currentRow[] = ['text' => $btn['name'], 'callback_data' => $btn['mo'], 'style' => $color, 'icon_custom_emoji_id' => $emoji];
} else {
$currentRow[] = ['text' => $btn['name'], 'callback_data' => $btn['mo'], 'style' => $color];
}
} else {
if($emoji){
$currentRow[] = ['text' => $btn['name'], 'callback_data' => $btn_id, 'style' => $color, 'icon_custom_emoji_id' => $emoji];
} else {
$currentRow[] = ['text' => $btn['name'], 'callback_data' => $btn_id, 'style' => $color];
}
}
} elseif (isset($joo['links'][$btn_id])) {
$link = $joo['links'][$btn_id];
if (preg_match('/نقاط|نقطة|تجميع الرصيد|رصيد مجاني/u', (string) ($link['name'] ?? ''))
    || str_contains((string) ($link['name'] ?? ''), 'محفظة الدولار')
    || str_contains((string) ($link['name'] ?? ''), 'سجل المحفظة')) {
    continue;
}
$color = $link['color'] ?? "default";
if($color == "default"){$color = "primary";}
$emoji = $link['emoji'] ?? null;
if($emoji){
$currentRow[] = ['text' => $link['name'], 'url' => $link['url'], 'style' => $color, 'icon_custom_emoji_id' => $emoji];
} else {
$currentRow[] = ['text' => $link['name'], 'url' => $link['url'], 'style' => $color];
}
}
}
if (!empty($currentRow)) {
$reply_markup[] = $currentRow;
}
}
// These CR7 STORE features must also appear in the actual legacy /start keyboard.
$reply_markup[] = [['text' => ($GLOBALS['ACTIVE_USER_LANG'] ?? 'ar') === 'en' ? '🎁 Free Gift Activation' : '🎁 التفعيل المجاني بالدعوات', 'callback_data' => 'cr7fg|list', 'style' => 'success']];
$reply_markup[] = [['text' => ($GLOBALS['ACTIVE_USER_LANG'] ?? 'ar') === 'en' ? '🏆 Levels & Points' : '🏆 نظام المستويات والنقاط', 'callback_data' => 'cr7level|home', 'style' => 'primary']];
$reply_markup = json_encode(['inline_keyboard' => $reply_markup]);
bot('sendMessage',[
'chat_id' => $chat_id,
'text' => $start_msg,
'parse_mode'=>"HTML",
'reply_markup' => $reply_markup,
]);
exit;
}
if($data == "tobot"){
$rows = $joo['rows'] ?? [];
foreach ($rows as $row) {
$currentRow = [];
foreach ($row as $btn_id) {
if (isset($joo['joos'][$btn_id])) {
$btn = $joo['joos'][$btn_id];
if (preg_match('/نقاط|نقطة|تجميع الرصيد|رصيد مجاني/u', (string) ($btn['name'] ?? ''))) {
    continue;
}
$customCallback = ($btn['Type'] ?? '') === 'callback' ? (string) ($btn['mo'] ?? '') : (string) $btn_id;
$customParts = explode('|', $customCallback);
$customAction = $customParts[0];
$customWalletAction = $customParts[1] ?? '';
$customButtonName = (string) ($btn['name'] ?? '');
if (($customAction === 'w' && in_array($customWalletAction, ['home', 'history'], true))
    || str_contains($customButtonName, 'محفظة الدولار')
    || str_contains($customButtonName, 'سجل المحفظة')) {
    continue;
}
if (legacy_point_callback_is_blocked($customCallback)
    && !in_array($customAction, ['user_market', 'myrders', 'infotlb'], true)) {
    continue;
}
$color = $btn['color'] ?? "default";
if($color == "default"){$color = "";}
$emoji = $btn['emoji'] ?? null;
if ($btn['Type'] == "callback") {
if($emoji){
$currentRow[] = ['text' => $btn['name'], 'callback_data' => $btn['mo'], 'style' => $color, 'icon_custom_emoji_id' => $emoji];
} else {
$currentRow[] = ['text' => $btn['name'], 'callback_data' => $btn['mo'], 'style' => $color];
}
} else {
if($emoji){
$currentRow[] = ['text' => $btn['name'], 'callback_data' => $btn_id, 'style' => $color, 'icon_custom_emoji_id' => $emoji];
} else {
$currentRow[] = ['text' => $btn['name'], 'callback_data' => $btn_id, 'style' => $color];
}
}
} elseif (isset($joo['links'][$btn_id])) {
$link = $joo['links'][$btn_id];
if (preg_match('/نقاط|نقطة|تجميع الرصيد|رصيد مجاني/u', (string) ($link['name'] ?? ''))
    || str_contains((string) ($link['name'] ?? ''), 'محفظة الدولار')
    || str_contains((string) ($link['name'] ?? ''), 'سجل المحفظة')) {
    continue;
}
$color = $link['color'] ?? "default";
if($color == "default"){$color = "primary";}
$emoji = $link['emoji'] ?? null;
if($emoji){
$currentRow[] = ['text' => $link['name'], 'url' => $link['url'], 'style' => $color, 'icon_custom_emoji_id' => $emoji];
} else {
$currentRow[] = ['text' => $link['name'], 'url' => $link['url'], 'style' => $color];
}
}
}
if (!empty($currentRow)) {
$reply_markup[] = $currentRow;
}
}
$reply_markup = json_encode(['inline_keyboard' => $reply_markup]);
bot('EditMessageText',[
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => $start_msg,
'parse_mode'=>"HTML",
'disable_web_page_preview' => true,
'reply_markup' => $reply_markup,
]);
exit;
}
$price = $joo['joos'][$data]['mo'] ?? null;
if($price){
$price = str_replace('#name', $name, $price);
$price = str_replace('#username', "[@$username]", $price);
$price = str_replace('#id', $from_id, $price);
$price = str_replace('#coin', wallet_format_display_currency(wallet_balance($db, (int) $from_id)), $price);
$price = str_replace('#coin_used', wallet_format_display_currency(wallet_total_debits_cents($db, (int) $from_id)), $price);
$ordersCountRow = store_one($db, "SELECT COUNT(*) AS total FROM store_orders WHERE user_id=?", 'i', [(int) $from_id]);
$price = str_replace('#orders_count', (int) ($ordersCountRow['total'] ?? 0), $price);
$price = str_replace('#bot_orders', $rshq['bot_tlb'] ?? 0, $price);
$price = str_replace('#invites', $rshq["mshark"][$from_id] ?? 0, $price);
$price = str_replace('#invite_points', '', $price);
$invite_link = "[https://t.me/".$usrbot."?start=$from_id]";
$price = str_replace('#invite_link', $invite_link, $price);
$top_invites = "";
$joo_DATA = getData($db, 'joo_data', 'joo');
if($joo_DATA && isset($joo_DATA['joo']['send']['uname'])){
$send_uname = $joo_DATA['joo']['send']['uname'];
$send_add = $joo_DATA['joo']['send']['add'];
$top_data = [];
for($i=0;$i<count($send_uname);$i++){
$top_data[] = ['user_id' => $send_uname[$i], 'count' => $send_add[$i]];
}
usort($top_data, function($a, $b){return $b['count'] - $a['count'];});
$top_list = "";
for($i=0;$i<min(5,count($top_data));$i++){
$rank = $i+1;
$rank_emoji = $rank == 1 ? "🥇" : ($rank == 2 ? "🥈" : ($rank == 3 ? "🥉" : ($rank == 4 ? "🏅" : "🏅")));
$user_info = bot('getChat',['chat_id'=>$top_data[$i]['user_id']]);
$user_name = $user_info->result->first_name ?? $top_data[$i]['user_id'];
$top_list .= "$rank_emoji $user_name - {$top_data[$i]['count']} دعوة\n";
}
$price = str_replace('#top_invites', $top_list, $price);
} else {
$price = str_replace('#top_invites', "لا توجد بيانات", $price);
}
$price = str_replace('#funding_count', count($tmoil['db']['chs'] ?? []), $price);
$funding_channels_list = "";
if(isset($tmoil['db']['chs']) && !empty($tmoil['db']['chs'])){
foreach($tmoil['db']['chs'] as $chs){
$funding_channels_list .= "- @$chs\n";
}
} else {
$funding_channels_list = "لا توجد قنوات تحت التمويل";
}
$price = str_replace('#funding_channels', $funding_channels_list, $price);
$currency_name = 'USD';
$price = str_replace('#currency', 'USD', $price);
$Type = $joo['joos'][$data]['Type'] ?? "EditMessageText";
$color = $joo['joos'][$data]['color'] ?? "default";
if($color == "default"){$color = "primary";}
$emoji = $joo['joos'][$data]['emoji'] ?? null;
if($Type == "EditMessageText"){
if($emoji){
$reply_p = json_encode(['inline_keyboard' => [[['text'=>"رجوع",'callback_data'=>"tobot",'style'=>$color,'icon_custom_emoji_id'=>$emoji]]]]);
} else {
$reply_p = json_encode(['inline_keyboard' => [[['text'=>"رجوع",'callback_data'=>"tobot",'style'=>$color]]]]);
}
} else {
$reply_p = null;
}
bot($Type,[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>$price,
'reply_to_message_id'=>$message->message_id,
'parse_mode'=>"MarkDown",
'reply_markup'=>$reply_p,
]);
exit;
}

/*if($data == "tobot") {
$start_msg = parse_start_message($start_message, $coin, $currency_name, $share, $tlby, $from_id, $name, $user);
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>$start_msg,
'parse_mode'=>"HTML",
'reply_markup'=>json_encode($Rjoo)
]);
}*/
if($data == "buy") {
    $rshq['stars_step'][$from_id] = null;
    $rshq['asia_step'][$from_id] = null;
    unset($rshq['asia_temp'][$from_id], $rshq['asia_session'][$from_id]);
    SETJSON($rshq);
    bot('EditMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => '💳 الشحن متاح الآن عبر المحفظة. أرسل طلب الشحن وأرفق إثبات التحويل، ثم تنتظر العملية مراجعة الإدارة.',
        'parse_mode' => 'markdown',
        'reply_markup' => json_encode([
            'inline_keyboard' => [
                [['text' => '💳 فتح المحفظة', 'callback_data' => 'w|home', 'style' => 'success']],
                [['text' => $NamesBACK, 'callback_data' => 'tobot', 'style' => 'danger']],
            ]
        ])
    ]);
}

// Retire the legacy AsiaCell-to-points payment flow during USD migration.
// This guard also cancels users who were midway through an old OTP/payment session.
if (($data ?? '') === 'asia_charge_user'
    || !empty($rshq['asia_step'][$from_id])
    || !empty($rshq['asia_temp'][$from_id]['step'])) {
    unset($rshq['asia_step'][$from_id], $rshq['asia_temp'][$from_id], $rshq['asia_session'][$from_id]);
    SETJSON($rshq);
    bot('sendMessage', [
        'chat_id' => $chat_id,
        'text' => '⛔ طريقة الشحن القديمة عبر آسياسيل غير متاحة. لم يتم تنفيذ تحويل أو إضافة رصيد. استخدم المحفظة.'
    ]);
    exit;
}

if($data == "asia_charge_user"){
    $status = $rshq['asia_settings']['status'] ?? 'on';
    if($status == "off"){
        bot('EditMessageText',['chat_id'=>$chat_id,'message_id'=>$message_id,'text'=>"❌ *نظام الشحن عبر آسياسيل مغلق حالياً من قبل الإدارة.*",'parse_mode'=>'markdown','reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>"رجوع ⬅️",'callback_data'=>"buy"]]]])]);
        exit;
    }
    $points_per_asia = $rshq['asia_settings']['points_per_asia'] ?? 1;
    $min = $rshq['asia_settings']['min'] ?? 1;
    $max = $rshq['asia_settings']['max'] ?? 60;
    
    bot('EditMessageText',[
        'chat_id'=>$chat_id,
        'message_id'=>$message_id,
        'text'=>"🔴 *الشحن عبر آسياسيل*\n\n💰 سعر النقاط: `$points_per_asia` $currency_name لكل دينار\n🔽 الحد الأدنى للشحن: `$min`\n🔼 الحد الأقصى للشحن: `$max`\n\n📱 *أرسل رقم هاتفك للبدء (يجب أن يبدأ بـ 077):*",
        'parse_mode'=>'markdown',
        'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>"رجوع ⬅️",'callback_data'=>"buy"]]]])
    ]);
    $rshq['asia_step'][$from_id] = "waiting_phone";
    SETJSON($rshq);
    exit;
}

if($text && ($rshq['asia_step'][$from_id] ?? '') == "waiting_phone" && is_numeric($text) && strlen($text) >= 10){
    $deviceInfo = ['DeviceID' => 'afa89b0b-23d5-40d5-8494-a0e297afd291'];
    $result = LoginDB($text, $deviceInfo);
    if($result['success']){
        $rshq['asia_temp'][$from_id] = ['step' => 'waiting_code', 'phone' => $text, 'PID' => $result['PID'], 'deviceInfo' => $deviceInfo];
        SETJSON($rshq);
        bot('sendMessage',[
            'chat_id'=>$chat_id,
            'text'=>"📩 تم إرسال كود التحقق إلى رقمك ($text).\n📌 أرسل الكود الآن:",
            'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>"🔙 إلغاء ورجوع",'callback_data'=>"buy"]]]])
        ]);
    } else {
        bot('sendMessage',[
            'chat_id'=>$chat_id,
            'text'=>"❌ فشل إرسال كود التحقق، تأكد من الرقم وأعد المحاولة.",
            'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>"🔙 إلغاء ورجوع",'callback_data'=>"buy"]]]])
        ]);
    }
    exit;
}

if($text && isset($rshq['asia_temp'][$from_id]['step']) && $rshq['asia_temp'][$from_id]['step'] == 'waiting_code' && is_numeric($text)){
    $temp = $rshq['asia_temp'][$from_id];
    $result = pass($text, $temp['PID'], $temp['deviceInfo']);
    if($result['success']){
        $rshq['asia_session'][$from_id] = ['phone' => $temp['phone'], 'access_token' => $result['access_token'], 'fullname' => $result['fullname']];
        unset($rshq['asia_temp'][$from_id]);
        $rshq['asia_step'][$from_id] = "waiting_amount";
        SETJSON($rshq);
        bot('sendMessage',[
            'chat_id'=>$chat_id,
            'text'=>"✅ تم تسجيل الدخول بنجاح.\n\n💰 أرسل المبلغ الذي تريد تحويله الآن بالآسياسيل:",
            'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>"🔙 إلغاء ورجوع",'callback_data'=>"buy"]]]])
        ]);
    } else {
        bot('sendMessage',[
            'chat_id'=>$chat_id,
            'text'=>"❌ كود غير صحيح!",
            'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>"🔙 إلغاء ورجوع",'callback_data'=>"buy"]]]])
        ]);
    }
    exit;
}

if($text && ($rshq['asia_step'][$from_id] ?? '') == "waiting_amount" && is_numeric($text)){
    $min = $rshq['asia_settings']['min'] ?? 1;
    $max = $rshq['asia_settings']['max'] ?? 60;
    
    if($text < $min || $text > $max){
        bot('sendMessage',['chat_id'=>$chat_id,'text'=>"⚠️ عذراً، المبلغ يجب أن يكون بين `$min` و `$max` آسياسيل.",'parse_mode'=>'markdown']);
        exit;
    }
    
    if(!isset($rshq['asia_session'][$from_id])){
        bot('sendMessage',['chat_id'=>$chat_id,'text'=>"❌ انتهت الجلسة، يرجى إعادة المحاولة من البداية."]);
        $rshq['asia_step'][$from_id] = null;
        SETJSON($rshq);
        exit;
    }
    
    $session = $rshq['asia_session'][$from_id];
    $points = $text * ($rshq['asia_settings']['points_per_asia'] ?? 1);
    $receive_number = $rshq['asia_settings']['receive_number'] ?? '';
    
    if(!isset($rshq['asia_stats'])) $rshq['asia_stats'] = ['attempts'=>0, 'users_attempted'=>[], 'completed'=>0, 'users_completed'=>[], 'total_iqd'=>0, 'total_points'=>0];
    $rshq['asia_stats']['attempts']++;
    if(!in_array($from_id, $rshq['asia_stats']['users_attempted'])) $rshq['asia_stats']['users_attempted'][] = $from_id;
    SETJSON($rshq);

    $result = Tran($session['access_token'], $text, $receive_number, ['DeviceID' => 'afa89b0b-23d5-40d5-8494-a0e297afd291']);
    if($result['success']){
        $rshq['asia_temp'][$from_id] = ['step' => 'waiting_transfer_code', 'amount' => $text, 'points' => $points, 'PID' => $result['PID']];
        $rshq['asia_step'][$from_id] = null;
        SETJSON($rshq);
        bot('sendMessage',['chat_id'=>$chat_id,'text'=>"✅ تم إرسال كود تأكيد التحويل لخطك.\n✉️ أرسل الكود الآن لإتمام العملية بنجاح:"]);
    } else {
        $fail_msg = "❌ فشل إرسال طلب التحويل، يرجى التأكد من رصيدك أو المحاولة لاحقاً.";
        if(($rshq['asia_settings']['fail_notif'] ?? 'on') == 'on'){
            bot('sendMessage',['chat_id'=>$chat_id,'text'=>"⚠️ *إشعار فشل العملية*\n\n$fail_msg", 'parse_mode'=>'markdown']);
        } else {
            bot('sendMessage',['chat_id'=>$chat_id,'text'=>$fail_msg]);
        }
    }
    exit;
}

if($text && isset($rshq['asia_temp'][$from_id]['step']) && $rshq['asia_temp'][$from_id]['step'] == 'waiting_transfer_code'){
    $temp = $rshq['asia_temp'][$from_id];
    $session = $rshq['asia_session'][$from_id];
    $result = Check($session['access_token'], $temp['PID'], $text, ['DeviceID' => 'afa89b0b-23d5-40d5-8494-a0e297afd291']);
    
    if($result['success']){
        $rshq["coin"][$from_id] = ($rshq["coin"][$from_id] ?? 0) + $temp['points'];
        
        $rshq['asia_stats']['completed']++;
        $rshq['asia_stats']['total_iqd'] += $temp['amount'];
        $rshq['asia_stats']['total_points'] += $temp['points'];
        if(!in_array($from_id, $rshq['asia_stats']['users_completed'])) $rshq['asia_stats']['users_completed'][] = $from_id;
        
        if(($rshq['asia_settings']['success_notif'] ?? 'on') == 'on'){
            bot('sendMessage',['chat_id'=>$chat_id,'text'=>"🎉 *إشعار نجاح الدفع*\n\n✅ تمت العملية بنجاح.\n💰 المبلغ المخصوم: `{$temp['amount']}` آسياسيل\n⭐ النقاط المضافة: `{$temp['points']}` $currency_name\n\nرصيدك الحالي: `{$rshq['coin'][$from_id]}` $currency_name", 'parse_mode'=>'markdown']);
        } else {
            bot('sendMessage',['chat_id'=>$chat_id,'text'=>"✅ تم إضافة {$temp['points']} $currency_name إلى حسابك بنجاح!"]);
        }
        
        bot('sendMessage',['chat_id'=>$joo,'text'=>"📢 *عملية شحن آسياسيل ناجحة!*\n\n👤 المستخدم: [$name](tg://user?id=$from_id)\n🆔 الايدي: `$from_id`\n💵 المبلغ: `{$temp['amount']}` آسياسيل\n⭐ النقاط المضافة: `{$temp['points']}`\n💰 رصيده الحالي: `{$rshq['coin'][$from_id]}` $currency_name", 'parse_mode'=>'markdown']);
    } else {
        $fail_msg = "❌ الكود غير صحيح أو انتهت صلاحيته.";
        if(($rshq['asia_settings']['fail_notif'] ?? 'on') == 'on'){
            bot('sendMessage',['chat_id'=>$chat_id,'text'=>"⚠️ *إشعار فشل العملية*\n\n$fail_msg", 'parse_mode'=>'markdown']);
        } else {
            bot('sendMessage',['chat_id'=>$chat_id,'text'=>$fail_msg]);
        }
    }
    unset($rshq['asia_temp'][$from_id]);
    unset($rshq['asia_session'][$from_id]);
    $rshq['asia_step'][$from_id] = null;
    SETJSON($rshq);
    exit;
}

if($data == "hdia") {
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"![🏷](tg://emoji?id=5445353829304387411) ارسل الكود :
",
'parse_mode'=>"markdownV2",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"tobot","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
]
])
]);
$rshq['mode'][$from_id]= "hdia";
SETJSON($rshq);
}
if($data == "transer") {
if($rshq['transfer_status'] == "off"){
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*تحويل النقاط مغلق حاليا ❌
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"tobot","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
]
])
]);
}else{
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"ارسل عدد الرصيد لتحويله ![🌀](tg://emoji?id=5854722989240619332) 
",
'parse_mode'=>"markdownV2",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"tobot","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
]
])
]);
$rshq['mode'][$from_id]= $data;
SETJSON($rshq);
}
}
$MakLink = substr(str_shuffle('AbCdEfGhIjKlMnOpQrStU12345689807'),1,13);
if(is_numeric($text) and $rshq['mode'][$from_id] == "transer") {
if($rshq["coin"][$from_id] >= $text) {
if(!preg_match('/+/',$text) or !preg_match('/-/',$text) ){
$min_transfer_amount = $rshq['min_transfer'] ?? 10;
if($text >= $min_transfer_amount) {
bot('sendMessage',[
 'chat_id'=>$chat_id,
 'text'=>"🛍- تم صنع رابط تحويل بقيمه $text $currency_name 
 
♻️- وتم استقطاع *$text* $currency_name من رصيدك 

📦- الرابط : https://t.me/". bot('getme','bot')->result->username. "?start=kilwa$MakLink

📋- ايدي وصل التحويل : `$MakLink`

💰- عدد رصيدك : *". $rshq["coin"][$from_id]. "* $currency_name
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"tobot","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
]
])
]);
$rshq["coin"][$from_id] -= $text;
$rshq['mode'][$from_id]= null;
$rshq['thoiler'][$MakLink]["coin"] = $text;
$rshq['thoiler'][$MakLink]["to"] = $from_id;
SETJSON($rshq);
}
else
{
bot('sendMessage',[
 'chat_id'=>$chat_id,
 'text'=>"يمكنك تحويل رصيد اكثر من $min_transfer_amount $currency_name فقط
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"tobot","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
]
])
]);
}
}
} else {
bot('sendMessage',[
 'chat_id'=>$chat_id,
 'text'=>"رصيدك غير كافيه ❌
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"tobot","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
]
])
]);
}
}
if($text and $rshq['mode'][$from_id] == "hdia") {
if(explode("|", $rshq[$text])[0] == "on") {
if($rshq['mehdia'][$from_id][$text] !="on" ) {
if(explode("|", $rshq[$text])[2] >= $rshq["TASY_$text"]){
bot('sendMessage',[
 'chat_id'=>$chat_id,
 'text'=>"🌀- تم اضافة ". explode("|", $rshq[$text])[1]." $currency_name الى حسابك 🎁
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"tobot","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
]
])
]);
bot('sendMessage',[
 'chat_id'=>$joo,
 'text'=>"شخص اخذ كود الرصيد: 
 
- القيمه: ".explode("|", $rshq[$text])[1]." $currency_name
- الشخص: [$name](tg://user?id=$chat_id)
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"tobot","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
]
])
]);
$rshq["TASY_$text"] +=1;
$rshq['mode'][$from_id] = null;
$rshq['mehdia'][$from_id][$text] = "on" ;
$rshq["coin"][$from_id] += explode("|", $rshq[$text])[1];
SETJSON($rshq);
} else {
bot('sendMessage',[
'chat_id'=>$chat_id,
'text'=>"الكود خطأ او تم استخدامه ❌
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"$NamesBACK",'callback_data'=>"tobot","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
]
])
]);
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}
} else {
bot('sendMessage',[
 'chat_id'=>$chat_id,
 'text'=>"الكود خطأ او تم استخدامه ❌
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"tobot","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
]
])
]);
}
} else {
bot('sendMessage',[
 'chat_id'=>$chat_id,
 'text'=>"الكود خطأ او تم استخدامه ❌
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"tobot","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
]
])
]);
$rshq['mode'][$from_id]= null;
SETJSON($rshq);
}
}
if($data == "plus") {
if($HDIAS) {
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*• اهلا بك عزيزي المستخدم في قسم تجميع الرصيد مجاني:* ![🛒](tg://emoji?id=4965219701572503640)

*• يمكنك جميع الرصيد بدون شراء وبدون تعب عن طريق الخدمات التاليه:*  ![🎉](tg://emoji?id=5461151367559141950)
*• اختر ما تريد من الاسفل ![📭](tg://emoji?id=5231012545799666522):* ",
'parse_mode'=>"markdownV2",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
[['text'=>"رابط الدعوه ",'callback_data'=>"linkme","style" => "primary","icon_custom_emoji_id" => "5447410659077661506"],['text'=>"$HDIAS",'callback_data'=>"hdiaa","style" => "primary","icon_custom_emoji_id" => "5850323366476519158"]],
[['text' => " الاشتراك في القنوات", 'callback_data' => "joins|1","style" => "primary","icon_custom_emoji_id" => "6008220984346152956"]], 
 [['text'=>"$NamesBACK",'callback_data'=>"tobot","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
]
])
]);
} else {
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*• اهلا بك عزيزي المستخدم في قسم تجميع الرصيد مجاني:* ![🛒](tg://emoji?id=4965219701572503640)

*• يمكنك جميع الرصيد بدون شراء وبدون تعب عن طريق الخدمات التاليه:*  ![🎉](tg://emoji?id=5461151367559141950)
*• اختر ما تريد من الاسفل ![📭](tg://emoji?id=5231012545799666522):* ",
'parse_mode'=>"markdownV2",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
[['text'=>"رابط الدعوه ",'callback_data'=>"linkme","style" => "primary","icon_custom_emoji_id" => "5447410659077661506"],['text'=>"",'callback_data'=>"hdiaa","style" => "primary","icon_custom_emoji_id" => "5850323366476519158"]],
[['text' => " الاشتراك في القنوات", 'callback_data' => "joins|1","style" => "primary","icon_custom_emoji_id" => "6008220984346152956"]], 
 [['text'=>"$NamesBACK",'callback_data'=>"tobot","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
]
])
]);
}
}
$joo = getData($db, 'joo_data', 'joo');
if(!$joo) $joo = [];
$f = $joo['joo']['send']['add'] ?? [];
if (!is_array($f)) $f = [];
rsort($f);
$ok = "";
for($i=0;$i<5;$i++){
if(isset($f[$i]) && $f[$i] != null){
$V = array_search($f[$i],$joo['joo']['send']['add']);
$uS = $joo['joo']['send']['uname'][$V] ?? '';
$u=$i+1;
$Numbers = array('1','2','3','4','5');
$NumbersBe = array('🥇','🥈','🥉','🏅','🏅');
$u = str_replace($Numbers,$NumbersBe,$u);
$dh=bot("getchat",['chat_id'=>$uS])->result->title;
if($dh != null) {
$fk = $dh;
}
if($dh == null) {
$fk = $uS;
}
$ok = $ok .= " $u ) ❲<b>$f[$i]</b>❳ -> <a href='tg://user?id=$uS'>$fk</a>\n";
}
}
$bot_username = bot("getMe")->result->username;
$link = "https://t.me/$bot_username?start=$from_id";

$b="<tg-emoji emoji-id=\"5375338737028841420\">📬</tg-emoji>- الاعلى في الدعوات : \n$ok" ;
if($data == "linkme") {
$sx = ($rshq["coinshare"]?? "25");
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"<b>• اهلا بك في قسم رابط الدعوه الخالص بك <tg-emoji emoji-id=\"5447410659077661506\">🌐</tg-emoji>
----------------------------
- شارك رابط الدعوة؛ سنحتفظ بإحصاءات الدعوات أثناء تحديث نظام المكافآت. <tg-emoji emoji-id=\"5278495204553282572\">🎁</tg-emoji>

• عدد الدعوات المسجلة: $share <tg-emoji emoji-id=\"5895407084131848348\">👤</tg-emoji>
• مكافآت الدعوة بالدولار: غير مفعّلة حاليًا <tg-emoji emoji-id=\"5280943438991214029\">🛍</tg-emoji>

- الرابط الخاص بك <tg-emoji emoji-id=\"5854722989240619332\">🌀</tg-emoji> :
https://t.me/".bot("getme")->result->username."?start=$from_id

----------------------------</b>
$b
",
'parse_mode'=>"HTML",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
[[ 'text' => " نسخ الرابط", 'copy_text' => ['text' =>$link], 'icon_custom_emoji_id' => "5397916757333654639"]], 
 [['text'=>"$NamesBACK",'callback_data'=>"tobot","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
]
])
]);
}
$d = date('D');
$day = explode("\n", (string) @file_get_contents($d."_".USR_BOT.".txt"));
if($d == "Sat"){
unlink("Fri_$usrbot.txt");
}
if($d == "Sun"){
unlink("Sat_".USR_BOT.".txt");
}
if($d == "Mon"){
unlink("Sun_".USR_BOT.".txt");
}
if($d == "Tue"){
unlink("Mon_".USR_BOT.".txt");
}
if($d == "Wed"){
unlink("The_".USR_BOT.".txt");
}
if($d == "Thu"){
unlink("Wedtxt");
}
if($d == "Fri"){
unlink("Thu_".USR_BOT.".txt");
}
if($data == "hdiaa"){
if(!in_array($from_id, $day)){
$HDIASs = ($rshq['hdias'] ?? "20");
bot('answercallbackquery',[
'callback_query_id'=>$update->callback_query->id,
'text'=>"🎁 لقد حصلت علي $HDIASs $currency_name 🎁",
 'show_alert'=>true,
]);
$coin = $coin + $HDIASs;
$hour = explode (".",(strtotime('tomorrow') - time()) / (60 * 60))[0];
 file_put_contents($d."_".USR_BOT.".txt",$from_id."\n",FILE_APPEND);
 $rshq["coin"][$from_id] += $HDIASs;
 SETJSON($rshq);
}else{
$hour = explode (".",(strtotime('tomorrow') - time()) / (60 * 60))[0];
bot('answercallbackquery',[
'callback_query_id'=>$update->callback_query->id,
 'text' =>"- اليوميه بعد $hour ساعه 🌀
 ",
'show_alert'=>true,
]);
}
}
if($data == "acc") {
$usdBalanceText = wallet_format_display_currency(wallet_balance($db, (int) $from_id));
$usdSpentText = wallet_format_display_currency(wallet_total_debits_cents($db, (int) $from_id));
$referralStats = wallet_referral_stats($db, (int) $from_id);
$referralCommissionText = wallet_format_display_currency((int) $referralStats['earned_cents']);
$levelLabel = 'غير متاح مؤقتاً';
$levelPoints = 0;
try {
    $levelSummary = cr7_levels_get_summary($db, (int) $from_id);
    $level = is_array($levelSummary['level'] ?? null) ? $levelSummary['level'] : [];
    $levelLabel = trim((string) ($level['emoji'] ?? '⚪') . ' ' . (string) ($level['name'] ?? 'Default'));
    $levelPoints = (int) ($levelSummary['total_points'] ?? 0);
} catch (Throwable $e) {
    error_log('[cr7-levels] account summary failed: ' . get_class($e));
}
$levelLine = (($GLOBALS['ACTIVE_USER_LANG'] ?? 'ar') === 'en')
    ? '🏆 Level: ' . $levelLabel . "\n⭐ Points: " . number_format($levelPoints) . ' PTS'
    : '🏆 المستوى: ' . $levelLabel . "\n⭐ مجموع النقاط: " . number_format($levelPoints) . ' PTS';
$referrals = max((int) $referralStats['invited'], (int) ($rshq['mshark'][$from_id] ?? 0));
$joinedTimestamp = (int) ($rshq['registered_at'][$from_id] ?? 0);
$joinedDate = $joinedTimestamp > 0 ? date('Y-m-d', $joinedTimestamp) : date('Y-m-d');
$usernameText = !empty($user) ? '@' . htmlspecialchars((string) $user, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : 'غير محدد';
$nameText = htmlspecialchars((string) $name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"👤 <b>حسابي</b>\n\n💰 الرصيد\n<blockquote><b>$usdBalanceText</b></blockquote>\n<blockquote>📦 المصروف: $usdSpentText\n🎁 عمولة الإحالة: $referralCommissionText\n$levelLine</blockquote>\n\n<blockquote>👤 $nameText\n🔤 $from_id\n⏳ معانا من $joinedDate</blockquote>\n⏳ عدد الدعوات: $referrals\n📩 اليوزر: $usernameText",
'parse_mode'=>"HTML",
'reply_markup'=>json_encode(['inline_keyboard'=>[
[['text'=>"📦 طلباتي",'callback_data'=>"myrders"],['text'=>"💰 المحفظة",'callback_data'=>"w|history"]],
[['text'=>__('btn_referral'),'callback_data'=>"referral"]],
[['text'=>(($GLOBALS['ACTIVE_USER_LANG'] ?? 'ar') === 'en' ? '🏆 Levels & Points' : '🏆 نظام المستويات والنقاط'),'callback_data'=>"cr7level|home"]],
[['text'=>"⚙️ الإعدادات",'callback_data'=>"settings"]],
[['text'=>"$NamesBACK",'callback_data'=>"tobot"]],
]])
]);
}
if($data == "settings") {
$languageCode = $rshq['user_languages'][$from_id] ?? 'ar';
$languageName = $SUPPORTED_LANGUAGES[$languageCode]['native'] ?? 'العربية';
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"⚙️ <b>الإعدادات</b>\n\n🌐 اللغة: <b>".htmlspecialchars($languageName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')."</b>",
'parse_mode'=>"HTML",
'reply_markup'=>json_encode(['inline_keyboard'=>[
[['text'=>"🌐 تغيير اللغة",'callback_data'=>"lang|menu"]],
[['text'=>"$NamesBACK",'callback_data'=>"tobot"]],
]])
]);
}
if($data == "referral") {
$refStats = wallet_referral_stats($db, (int) $from_id);
$refCode = wallet_referral_code($db, (int) $from_id);
$invited = max((int) $refStats['invited'], (int) ($rshq['mshark'][$from_id] ?? 0));
$earnedText = wallet_format_display_currency((int) $refStats['earned_cents']);
$paidText = wallet_format_display_currency((int) $refStats['paid_cents']);
$referralLink = "https://t.me/" . $usrbot . "?start=ref_" . $refCode;
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"🎁 <b>الإحالة</b>\n\n👤 دعوت: <b>$invited</b>\n💰 إجمالي الأرباح: <b>$earnedText</b>\n✅ صُرفت: <b>$paidText</b>\n\n<blockquote>⚡ تحصل على 3% من كل عملية شراء مكتملة يقوم بها المدعوون.</blockquote>\n🔗 <b>رابطك</b>\n<code>$referralLink</code>\n\nالكود: <code>$refCode</code>",
'parse_mode'=>"HTML",
'reply_markup'=>json_encode(['inline_keyboard'=>[
[['text'=>"🔗 مشاركة الرابط",'url'=>"https://t.me/share/url?url=".urlencode($referralLink)]],
[['text'=>"$NamesBACK",'callback_data'=>"tobot"]],
]])
]);
}

if($data == "service") {
if($rshq['rshqG'] == "on" ) {

$key = ['inline_keyboard' => []];
$row = [];

foreach ($rshq['qsm'] as $i) {

$nameq = explode("-",$i)[0];
$id = explode("-",$i)[1];

if($rshq['IFWORK>'][$id] != "NOT"){

$btn = [
'text' => "$nameq",
'callback_data' => "jooENT|$id",
"style" => "primary"
];

if(isset($rshq['EMOJI'][$id])){
$btn["icon_custom_emoji_id"] = $rshq['EMOJI'][$id];
}

$row[] = $btn;

if(count($row) == 2){
$key['inline_keyboard'][] = $row;
$row = [];
}

}
}

if(!empty($row)){
$key['inline_keyboard'][] = $row;
}

$key['inline_keyboard'][] = [[
'text'=>"$NamesBACK",
'callback_data'=>"tobot",
"style" => "danger",
"icon_custom_emoji_id" => "5449683594425410231"
]];

bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*• اهلا بك عزيزي في قسم الرشق* ![📭](tg://emoji?id=5278436402156031854) 
• اختار ما اريد من الاسفل ![🛒](tg://emoji?id=5814479721202716975) 
",
'parse_mode'=>"markdownV2",
'reply_markup'=>json_encode($key),
]);

} else {

bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"• قسم الرشق تحت الصيانه ![⁉️](tg://emoji?id=5420323339723881652) ",
'parse_mode'=>"markdownV2",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[[
'text'=>"$NamesBACK",
'callback_data'=>"tobot",
"style" => "danger",
"icon_custom_emoji_id" => "5449683594425410231"
]]
]])
]);

}
}

if(explode("|",$data)[0]=="jooENT"){
$section_id = explode("|",$data)[1];
$key = ['inline_keyboard' => []];
foreach ( $rshq['xdmaxs'][$section_id] as $hjjj => $i) {
if($i != null){
$key['inline_keyboard'][] = [['text' => "$i", 'callback_data' => "type|".$section_id."|$hjjj","style" => "primary","icon_custom_emoji_id" => "5337080053119336309"]];
}
}
$key['inline_keyboard'][] = [['text' => "$NamesBACK", 'callback_data' => "service","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]];
bot('EditMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "![🛒](tg://emoji?id=5280943438991214029) * اهلا بك في قسم الخدمات:*
![📥](tg://emoji?id=5337080053119336309) اختر الخدمات التي تريدها :",
'parse_mode' => "markdownV2",
'reply_markup' => json_encode($key),
]);
$rshq['current_section'][$from_id] = $section_id;
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
}
if($data == "infotlb") {
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"![🆔](tg://emoji?id=5278510335723066039) *ارسل ايدي الطلب :*
",
'parse_mode'=>"markdownV2",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"$NamesBACK",'callback_data'=>"tobot","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
]])
]);
$rshq['mode'][$from_id]= $data;
SETJSON($rshq);
}
$rshq["sSite"] = ($rshq["sites"][$text]??$rshq["sSite"]) ;
$Api_Tok = ($rshq["keys"][$text]?? $rshq["sToken"]) ;
if(is_numeric($text) and $rshq['mode'][$from_id] == "infotlb"){
if($text != null){
$req = rshqApiRequest($rshq["sSite"], $Api_Tok, ["action" => "status", "order" => $text]);

$api_status = $req->status ?? '';
$status_remains = $req->remains ?? 0;
$s = "قيد المعالجة أو المراجعة ⏳";
$refund_notification = "";


$saved_order = $rshq["auto_refund_data"][$text] ?? null;

if($api_status == "Completed" || $status_remains == "0"){
$s = "طلب مكتمل 🟢";
$order_id = $text;
$service_name = $rshq["ordn"][$text] ?? "غير معروف";
$user_info = bot("getchat",['chat_id'=>$from_id]);
$user_name = $user_info->result->first_name ?? $name;
$user_username = $user_info->result->username ?? $user;
$proof_text = $rshq['channel_proof_text'] ?? "✅ تم اكتمال طلبك بنجاح\nالخدمة: {service_name}\nايدي الطلب: {order_id}\nالمستخدم: {user_name}";
$proof_text = str_replace("{service_name}", $service_name, $proof_text);
$proof_text = str_replace("{order_id}", $order_id, $proof_text);
$proof_text = str_replace("{user_name}", $user_name, $proof_text);
$proof_text = str_replace("{user_id}", $from_id, $proof_text);
$proof_text = str_replace("{username}", $user_username, $proof_text);

if($saved_order && $saved_order['status'] == "Pending") {
    $rshq["auto_refund_data"][$text]["status"] = "Completed";
    bot('sendMessage',[
    'chat_id'=>$from_id,
    'text'=>"✅ تم اكتمال طلبك بنجاح لخدمة: " . $service_name,
    'parse_mode'=>"markdown",
    ]);
    if($chnl){
    bot('sendMessage',[
    'chat_id'=>$chnl,
    'text'=>$proof_text,
    'parse_mode'=>"markdown",
    ]);
    }
}
} 

elseif(($api_status == "Canceled" || $api_status == "Cancelled") && $saved_order && $saved_order['status'] == "Pending") {
    // Legacy order prices are denominated in points, not USD. Never convert
    // or auto-credit them into the new wallet; leave the case for reconciliation.
    $s = "ملغي — يحتاج مراجعة مالية 🔴";
    $rshq["auto_refund_data"][$text]["status"] = "Refund_Review";
    $buyer_id = $saved_order['user_id'];
    $refund_notification = "\n\n⚠️ أُلغي الطلب القديم. لم يُضف رصيد نقاط أو دولار تلقائيًا؛ راجع الإدارة لتسوية العملية.";
    bot('sendMessage', [
        'chat_id' => $buyer_id,
        'text' => "⚠️ تم إلغاء طلبك القديم (`$text`). قيمة الطلب مسجلة بنظام النقاط السابق، لذلك لم يتم تحويلها إلى دولارات تلقائيًا. أُحيلت العملية للمراجعة.",
        'parse_mode' => 'markdown'
    ]);
} 

elseif($api_status == "Partial" && $saved_order && $saved_order['status'] == "Pending") {
    // Partial legacy refunds cannot be denominated in USD safely.
    $s = "مكتمل جزئياً — يحتاج مراجعة مالية 🟡";
    $rshq["auto_refund_data"][$text]["status"] = "Partial_Refund_Review";
    $buyer_id = $saved_order['user_id'];
    $refund_notification = "\n\n⚠️ الطلب مكتمل جزئياً. لم يتم تحويل قيمة الجزء غير المنفذ من نقاط قديمة إلى الدولار؛ أُحيلت العملية للمراجعة.";
    bot('sendMessage', [
        'chat_id' => $buyer_id,
        'text' => "⚠️ طلبك القديم (`$text`) اكتمل جزئياً. لأن قيمته محفوظة بنظام النقاط السابق، لم نُجرِ استردادًا تلقائيًا بالدولار. أُحيلت العملية للمراجعة.",
        'parse_mode' => 'markdown'
    ]);
}
elseif($saved_order && ($saved_order['status'] == "Refunded" || $saved_order['status'] == "Partial_Refunded")) {
    $s = ($saved_order['status'] == "Refunded") ? "ملغي ومسترجع سابقاً 🔴" : "مكتمل جزئياً ومسترجع سابقاً 🟡";
}

if($req) {
bot('sendMessage',[
 'chat_id'=>$chat_id,
 'text'=>"- معلومات عن الطلب 📋: \n----------------------------\n-⁉️ اسم الخدمة : ".$rshq["ordn"][$text]."\n-🆔 ايدي الطلب : `$text`\n-📊 حالة الطلب : $s\n-📥 المتبقي : $status_remains" . $refund_notification,
 'parse_mode'=>"markdown",
 'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"tobot","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
]
])
]);
$rshq['mode'][$from_id]= null;
SETJSON($rshq);
} else {
bot('sendMessage',[
 'chat_id'=>$chat_id,
 'text'=>"️هذا الطلب ليس موجود في طلباتك ❌\n",
 'parse_mode'=>"markdown",
]);
}
}
}

$e = explode("|", $data);
if($e[0] == "type"){
$section_id = explode("|",$data)[1];
$service_index = explode("|",$data)[2];
$s3r = $rshq['S3RS'][$section_id][$service_index];
$web = ($rshq['Web'][$section_id][$service_index]??$rshq["sSite"]) ;
$s3r = ($s3r ?? "1");
$key = ($rshq['key'][$section_id][$service_index] ?? $rshq["sToken"]);
$mix = ($rshq['mix'][$section_id][$service_index] ?? "1000");
$min = ($rshq['min'][$section_id][$service_index] ?? "100");
$g= $s3r * 1000;
$last_request_time = $rshq['last_request_time'][$from_id][$section_id] ?? 0;
$section_timer_status = $rshq['section_timer'][$section_id] ?? "off";
if($section_timer_status == "on" && $last_request_time > 0){
$time_diff = time() - $last_request_time;
if($time_diff < 86400){
$remaining_hours = floor((86400 - $time_diff) / 3600);
$remaining_minutes = floor(((86400 - $time_diff) % 3600) / 60);
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*⚠️ نظام ال 24 ساعه مفعل في هذا القسم
لا يمكنك طلب خدمه من هذا القسم الا بعد $remaining_hours ساعه و $remaining_minutes دقيقه
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>'رجوع' ,'callback_data'=>"jooENT|$section_id"]],
]
])
]);
$rshq['mode'][$from_id] = null;
SETJSON($rshq);
return;
}
}
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"<b> <tg-emoji emoji-id=\"5312361253610475399\">🛒</tg-emoji>- اهلا بك في خدمه : ".$rshq['xdmaxs'][$section_id][$service_index]."
----------------------------
<tg-emoji emoji-id=\"5193065010795911968\">🛍</tg-emoji>- السعر : ". $g ." $currency_name لكل 1000
<tg-emoji emoji-id=\"5406683434124859552\">📊</tg-emoji>- الحد الادني للرشق : $min الحد الاقصي للرشق : $mix

<tg-emoji emoji-id=\"5449683594425410231\">🌀</tg-emoji>- ارسل الكمية التي تريد طلبها :</b>
",
'parse_mode'=>"HTML",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>'رجوع' ,'callback_data'=>"jooENT|$section_id","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
]])
]);
$rshq['IDX'][$from_id]=$rshq['IDSSS'][$section_id][$service_index];
$rshq['WSFV'][$from_id]=$rshq['WSF'][$section_id][$service_index];
$rshq['S3RS'][$from_id]=$s3r;
$rshq['web'][$from_id]=$web;
$rshq['key'][$from_id]=$key;
$rshq['min_mix'][$from_id]= "$min|$mix" ;
$rshq['SB1'][$from_id]=$section_id;
$rshq['mode'][$from_id]="SETd";
$rshq['SB2'][$from_id]=$service_index;
$rshq["="][$from_id] = $rshq['xdmaxs'][$section_id][$service_index];
$rshq['current_service_section'][$from_id] = $section_id;
SETJSON($rshq);
}
if($data== "tobon"){
bot("deletemessage",["message_id" => $message_id,"chat_id" => $chat_id,]);
$start_msg = parse_start_message($start_message, $coin, $currency_name, $share, $tlby, $from_id, $name, $user);
bot('sendMessage',[
'chat_id'=>$chat_id,
'text'=>"• تم الالغاء ارسل /start 🚫",
'parse_mode'=>"markdown",
]);
$rshq['3dd'][$from_id][$from_id]= null;
$rshq['mode'][$from_id]= null;
$rshq["tlbia"][$from_id] = null;
$rshq["cointlb"][$from_id] += null;
$rshq["s3rltlb"][$from_id] = null;
$rshq['tp'][$from_id] = null;
$rshq['coinn'] = null;
SETJSON($rshq);
}
if(is_numeric($text) and $rshq['mode'][$from_id]=="SETd") {
$s3r = $rshq['S3RS'][$from_id];
$e[1] = $text;
$s3r = $s3r * $text;
$min = explode("|", $rshq['min_mix'][$from_id])[0];
$mix = explode("|", $rshq['min_mix'][$from_id])[1];
if($coin >= $s3r){
if($rshq['rshqG'] == "on" ) {
if($text >= $min){
if($text <= $mix){
bot('sendmessage',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"".$rshq['WSFV'][$from_id]."• ارسل الرابط الخاص بك 🌐 :
",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>'الغاء الطلب' ,'callback_data'=>"tobon"]],
]])
]);
$rshq['3dd'][$from_id][$from_id]= $e[1];
$rshq['mode'][$from_id]= "MJK";
$rshq["tlbia"][$from_id] = $tlbia;
$rshq["s3rltlb"][$from_id] = $s3r;
$rshq['tp'][$from_id] = $e[2];
$rshq['coinn'] = $s3r;
SETJSON($rshq);
} else {
bot('sendmessage',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*• ارسل عدد اصغر او يساوي $mix 🗳*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>'الغاء الطلب' ,'callback_data'=>"tobon"]],
]])
]);
}
} else {
bot('sendmessage',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*• ارسل عدد اكبر من او يساوي $min 🎉
*
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>'الغاء الطلب' ,'callback_data'=>"tobon"]],
]])
]);
}
} else {
bot('sendmessage',[
'chat_id'=>$chat_id,
'text'=>"• قسم الرشق تحت الصيانه ![⁉️](tg://emoji?id=5420323339723881652) ",
'parse_mode'=>"markdownV2",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"$NamesBACK",'callback_data'=>"tobot","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
]])
]);
}
} else {
$s3r = $rshq['S3RS'][$from_id];
$s3r = ($s3r ?? "1");
$g= $s3r * $text ;
bot('sendmessage',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*رصيدك لايكفي لطلب $text 🚫*
----------------------------
🛒- سعر طلبك :". $g. " $currency_name
🛍- عدد طلبك : $text",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>'الغاء الطلب' ,'callback_data'=>"tobon"]],
]
])
]);
}
exit; 
}
if($text and $rshq['mode'][$from_id]== "MJK") {
if(preg_match("/http|https/",$text) ){
$s3r = $rshq['S3RS'][$from_id];
$s3r = ($s3r ?? "1");
$g= $s3r * $rshq['3dd'][$from_id][$from_id];
bot('sendmessage',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"• لتاكيد الطلب التالي 📥
----------------------------
🛍- سعر طلبك :". $g. " $currency_name
🆔- ايدي الخدمة : ".rand(999999,9999999999999)."
🌐- الرابط: [$text]
🛒- الكمية : ".$rshq['3dd'][$from_id][$from_id]."",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"تأكيد ♻️",'callback_data'=>"YESS|$from_id" ],['text'=>"الغاء ❌",'callback_data'=>"tobot" ]],
]
])
]);
$rshq['LINKS_$from_id'] = $text;
$rshq['mode'][$from_id] = "PROG";
SETJSON($rshq);
}else{
 bot('sendmessage',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"ارسل رابط صحيح!
",
'parse_mode'=>"markdown",
]);
}
}
$rshq["sSite"] = ($rshq['web'][$from_id]?? $rshq["sSite"]) ;
$Api_Tok = ($rshq['key'][$from_id]?? $rshq["sToken"]) ;
$rshqaft =$rshq['bot_tlb']+1;
$rnd = rand(9999999,9999999999);
if(explode("|",$data)[0] == "YESS" and $rshq['mode'][$from_id]== "PROG") {
$rshq = getData($db, 'rshq_data', 'rshq');
$rshq['S3RS'][$from_id] =$rshq["s3rltlb"][$from_id];
$inid = $rshq['IDX'][$from_id];
$text = $rshq['LINKS_$from_id'];
$requst = rshqApiRequest($rshq["sSite"], $Api_Tok, ["action" => "add", "service" => $inid, "link" => $text, "quantity" => $rshq['3dd'][$from_id][$from_id]]);
$idreq = $requst->order;

if($idreq){
    $rshq["auto_refund_data"][$idreq] = [
        "user_id" => $from_id,
        "price" => $rshq["s3rltlb"][$from_id],
        "quantity" => $rshq['3dd'][$from_id][$from_id],
        "status" => "Pending"
    ];
}

$current_section = $rshq['current_service_section'][$from_id];
if($current_section && $rshq['section_timer'][$current_section] == "on"){
$rshq['last_request_time'][$from_id][$current_section] = time();
}
bot('editmessagetext',[
 'chat_id'=>$chat_id,
 "message_id" => $message_id,
 'text'=>"*📥 تم انشاء طلب بنجاح 📥:*
----------------------------
🆔- ايدي الطلب : `". $idreq."`
🌐- تم الطلب الى : [$text]
",
 'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
]
])
]);
bot('sendMessage',[
 'chat_id'=>$joo,
 'text'=>"• تم انشاء طلب جديد من البوت 📊
----------------------------
• معلومات العضو 🆔: 

- ايديه : `$from_id`
- يوزره : [@$user]
- اسمه : [$name](tg://user?id=$chat_id)

• معلومات الطلب 🛍: 

- ايدي الطلب : `". $rnd. "`
- الرابط: [$text]
- العدد". $rshq['3dd'][$from_id][$from_id] . " $tp

- رصيده المتبقي: ". $rshq["coin"][$from_id]. " 🎉
",
 'parse_mode'=>"markdown",
 'reply_markup'=>json_encode([
 'inline_keyboard'=>[
]
])
]);
$service_name = $rshq["="][$from_id];
//$service_name = $rshq["="][$from_id];
$proof_text = $rshq['channel_proof_text'] ?? "✅ طلب جديد\nالخدمة: #service_name\nالكمية: #quantity\nالرابط: #link\nالمستخدم: #first_name\nايدي المستخدم: #user_id\nايدي الطلب: #order_id";

$proof_text = str_replace(
[
"#service_name",
"#quantity",
"#link",
"#first_name",
"#user_name",
"#user_id",
"#username",
"#order_id"
],
[
$service_name,
$rshq['3dd'][$from_id][$from_id],
$text,
$name,
$name,
$from_id,
$user ? "@$user" : "لا يوجد",
$rnd
],
$proof_text
);
if($chnl){
bot('sendMessage',[
 'chat_id'=>$chnl,
 'text'=>"*$proof_text*]",
 'parse_mode'=>"markdown",
]);
}
$rnn = "- الطلب: ".$rshq["="][$from_id]."- ايدي: $rnd
";
$rshq["coin"][$from_id] -=$rshq["s3rltlb"][$from_id];
$rshq['S3RS'][$from_id] = 0;
$rshq["orders"][$from_id][]= "$rnn";
$rshq["order"][$rnd]= $idreq;
$rshq["ordn"][$idreq]= $rshq["="][$from_id];
$rshq["sites"][$idreq]= $web;
$rshq["keys"][$idreq]= $Api_Tok;
$rshq["tlby"][$from_id] += 1;
$rshq["cointlb"][$from_id] +=$rshq["s3rltlb"][$from_id];
$rshq['3dd'][$from_id][$from_id]= null;
$rshq['mode'][$from_id]= null;
$rshq['current_service_section'][$from_id] = null;
$rshq['bot_tlb']+= 1;
SETJSON($rshq);
}
if($data == "tmoil-kilwa") {
 bot('EditMessageText',[
  'chat_id'=>$chat_id,
  'message_id'=>$message_id,
  'text'=>"⚠️ ميزة تمويل القنوات غير متاحة حاليًا. استخدم متجر الدولار للخدمات المتاحة.",
  'reply_markup'=>json_encode(['inline_keyboard'=>[
   [['text'=>"$NamesBACK",'callback_data'=>"user_funding_main","style"=>"danger"]]
  ]])
 ]);
 exit;
 $funding_status = $rshq['funding_status'] ?? "on";
 if($funding_status == "off") {
 bot('EditMessageText',[
 'chat_id'=>$chat_id,
 'message_id'=>$message_id,
 'text'=>"*نظام التمويل مغلق حاليا ❌
*
",
 'parse_mode'=>"markdown",
 'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"user_funding_main","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
 ]
 ])
 ]);
 die();
}
 $s3rtmoil = $rshq["s3rtmoil"]?? "12";
 $idna = $tmoil["tmoils"]??"10";
 bot('EditMessageText',[
 'chat_id'=>$chat_id,
 'message_id'=>$message_id,
 'text'=>"*💥- اهلا بك في تمويل قناتك
 
🛍 سعر العضو : $s3rtmoil نقطة
♻️- الحد الأدنى للتمويل:". $idna." عضو
📣 ارسل عدد الاعضاء المراد تمويلهم*",
 'parse_mode'=>"markdown",
 'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"user_funding_main","style" => "danger","icon_custom_emoji_id" => "5449683594425410231"]],
 ]
 ])
 ]);
 $modes['mode'][$from_id]= $data ;
 SETJSON2($modes);
}
$data_ = explode("|", $data) ;
$helper = USR_BOT ;
$idna = $tmoil["tmoils"]??"10";
if(is_numeric($text) and $modes['mode'][$from_id] == "tmoil-kilwa" ){
$data_[1] = $text ;
if($data_[1] < $idna){
bot('sendmessage',[
'chat_id' => $chat_id, 
'text'=>"
اقل حد للطلب هو $idna ❌
",
]);
exit ;
}
$s3rtmoil = $rshq["s3rtmoil"]?? "12";
$PrIce = $data_[1] * $s3rtmoil;
if($coin >= $PrIce) {
bot('sendmessage',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"
- الان اضف هذه البوت @". $helper."مشرف في قناتك او مجموعتك مع اعطاء البوت الصلاحيات

- ثم ارسل يوزر القناة او المجموعة 
بهذا الشكل (@اليوزر) 

~ اقرأ الخطوات جيدا ❤
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"$NamesBACK",'callback_data'=>"user_funding_main"]],
 ]
 ])
]);
$tmoil['sets'][$from_id]["count"] = $data_[1];
$tmoil["sets"][$from_id]["price"] = $PrIce;
$tmoil["sets"][$from_id]["to"] = "P1";
$modes['mode'][$from_id]= null ;
SETJSON1($tmoil);
SETJSON2($modes);
} else {
$g = $PrIce - $coin;
bot('sendmessage',[
'chat_id' => $chat_id, 
'text'=>"
رصيدك لايكفي ❌
تحتاج $g نقطه فوق رصيدك لتتمكن من تمويل العدد المطلوب 
",
]);
} 
}
if(preg_match("/@/",$text) and $tmoil["sets"][$from_id]["to"] == "P1") {
$text = str_replace("@", "", $text);
if (in_array($text, $tmoil['db']["chs"])) {
bot('sendMessage', [
'chat_id' => $chat_id,
'text' => "⚠️ عذرًا، هذا المعرف قيد التمويل حاليًا
لا يمكن تنفيذ طلب تمويل جديد في الوقت الحالي

📣 @$text

🕓 يرجى الانتظار حتى انتهاء التمويل الحالي، ثم يمكنك إعادة التقديم مرة أخرى",
'parse_mode' => "markdown"
]);
unset($tmoil["sets"][$from_id]);
SETJSON1($tmoil);
return;
}
$text = str_replace ("@",null, $text) ;
if(in_array($text, $tmoil["blocks"])) {
bot('sendMessage',[
 'chat_id'=>$chat_id ,
 'text'=>"
⚠️ عذرا ولكن القناة تم حظرها من التمويل
🎟️] معرفها : [@$text]
", 
'parse_mode'=>"markdown",
]);
unset($tmoil["sets"][$from_id]);
SETJSON1($tmoil);
return false ;
} 
$getChatMemberReq = json_encode(bot('getChatMember', ['chat_id' => "@$text" , 'user_id' => IDBot]));
$getChatMemberRes = json_decode($getChatMemberReq, true);
if ($getChatMemberRes['result']['status'] == "administrator") {
$kmia=$tmoil['sets'][$from_id]["count"];
$coi=$tmoil["sets"][$from_id]["price"];
$idM = rand(999999,9999999999);
bot('sendMessage',[
 'chat_id'=>$chat_id ,
 'text'=>"
- معلومات الطلب : 📝

- اليوزر : [@$text]✅
- الكمية : $kmia 🔢
- السعر : $coi 💰
", 
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"تأكيد الطلب ✅",'callback_data'=>"ADDMOL|$idM" ]], 
 [['text'=>"$NamesBACK",'callback_data'=>"user_funding_main"]], 
 ]
 ])
]);
$tmoil['info']["$idM"] = "$text|$kmia|$coi" ;
$tmoil['chanels']["id_$text"] = $idM;
$tmoil["sets"][$from_id]["to"] = "P2";
SETJSON1($tmoil);
} else {
bot('sendMessage',[
 'chat_id'=>$chat_id ,
 'text'=>"
البوت ليس مشرف ❌
- تاكد من ان يكون البوت مشرف مع اعطاء الصلاحيات للبوت ثم اعد ارسال اليوزر ", 
'parse_mode'=>"markdown",
]);
} 
}
if($data_[0] == "ADDMOL") {
bot('answerCallbackQuery',[
 'callback_query_id'=>$update->callback_query->id,
 'text'=>"تم إيقاف إنشاء طلبات التمويل القديمة. لم يتم خصم أي نقاط.",
 'show_alert'=>true
]);
exit;
$h= $data_[1];
$vZ = explode("|", $tmoil['info']["$h"]);
$text = str_replace ("@",null, $vZ[0]) ;
if(in_array($text,$tmoil['db']["chs"])) {
bot('answerCallbackQuery',[
'callback_query_id'=>$update->callback_query->id,
'text'=>"
🔶 هذا القناة قيد التمويل بالفعل
",
'show_alert'=>true
]);
bot('editMessagetext',[
 'chat_id'=>$chat_id,
 'message_id' => $message_id, 
 'text'=>$start_msg, 
 'parse_mode'=>"HTML",
 'reply_markup'=>json_encode($Rjoo)
]);
exit ;
} 
$getChatMemberReq = json_encode(bot('getChatMember', ['chat_id' => "@$text" , 'user_id' => IDBot]));
$getChatMemberRes = json_decode($getChatMemberReq, true);
if ($getChatMemberRes['result']['status'] == "administrator") {
$kmia=$vZ[1];
$coi=$vZ[2];
$idM = $data_[1];
if($coin >= $coi) {
$rshq["coin"][$from_id] -= $coi;
SETJSON($rshq);
$date = date("d|m|y:H:i:s");
bot('editMessagetext',[
 'chat_id'=>$chat_id ,
 'message_id' => $message_id, 
 'text'=>"
- تم انشاء الطلب بنجاح : 🗳️

- اليوزر : [@$text] ✅
- الكمية : $kmia 🔢
- السعر : $coi 💰
- التاريخ : $date 🗓️

⚠️) لا تقم بتنزيل البوت [@". bot("getme")->result->username. "] 
من الادمنية حتى لا يتم الغاء طلبك 🤍
", 
'parse_mode'=>"markdown",
]);
@mkdir("edid");
@mkdir("edid/@$text");
$tmoil['coin'][$from_id] -= $coi;
$tmoil['chanels']["id_$text"] = $idM;
$tmoil['db']["$idM"]["count"] = $kmia;
$tmoil['db']["chs"][] = $text ;
$tmoil['db']["chsme"][$from_id][] = $text ;
$tmoil['db']["$idM"]["price"] = $coi;
$tmoil['db']["$idM"]["owner"] = $from_id ;
$tmoil['db']["$idM"]["create"] = $date ;
$tmoil['db']["$idM"]["startc"] = 0;
$tmoil['db']["$idM"]["joined_users"] = []; 
$tmoil["sets"][$from_id]["to"] =null ;
SETJSON1($tmoil);
$start_msg = parse_start_message($start_message, $coin, $currency_name, $share, $tlby, $from_id, $name, $user);
bot('sendMessage',[
 'chat_id'=>$chat_id,
 'text'=>$start_msg,
 'parse_mode'=>"HTML",
 'reply_markup'=>json_encode($Rjoo)
]);
} else {
bot('sendmessage',[
 'chat_id'=>$chat_id ,
 'message_id' => $message_id, 
 'text'=>"
⁉️] رصيدك لايكفي، 
", 
'parse_mode'=>"markdown",
]);
$start_msg = parse_start_message($start_message, $coin, $currency_name, $share, $tlby, $from_id, $name, $user);
bot('sendMessage',[
 'chat_id'=>$chat_id,
 'text'=>$start_msg,
 'parse_mode'=>"HTML",
 'reply_markup'=>json_encode($Rjoo)
]);
} 
} else {
bot('sendMessage',[
 'chat_id'=>$chat_id ,
 'text'=>"
- الان اضف هذه البوت @". $helper."مشرف في قناتك او مجموعتك مع اعطاء البوت الصلاحيات

- ثم ارسل يوزر القناة او المجموعة 
بهذا الشكل (@اليوزر) 

~ اقرأ الخطوات جيدا ❤
", 
'parse_mode'=>"markdown",
]);
}
}
if($data_[0] == "getv") {
$chs = $data_[1];
$bv = $chs;
$mt = json_encode(bot('getChatMember', ['chat_id' => "@".$chs , 'user_id' => IDBot]));
$nt = json_decode($mt, true);
$bv = $chs;
if ($nt['result']['status'] == "administrator") {
$getChatMemberReq = file_get_contents("https://api.telegram.org/bot". API_KEY. "/getChatMember?chat_id=@" . $bv . "&user_id=" . $from_id);
$getChatMemberRes = json_decode($getChatMemberReq, true);
if ($getChatMemberRes['result']['status'] != "left" && $getChatMemberRes['result']['status'] == "member" || $getChatMemberRes['result']['status'] == "creator" || $getChatMemberRes['result']['status'] == "administrator") {
$j = @file_get_contents("edid/@$bv/from_id.txt");
$arr = explode("\n", $j);
if(in_array($from_id, $arr)){
bot('answerCallbackQuery',[
'callback_query_id'=>$update->callback_query->id,
'text' =>"تم التحقق من اعاده الاشتراك في القناة ✅", 
'show_alert' =>true
]); 
bot("deleteMessage", [
"chat_id" => $chat_id,
"message_id" => $message_id,
]);
bot('editMessagetext',[
'chat_id'=>$chat_id,
'message_id' => $message_id, 
'text'=>"* لإكمال الاشتراك في القنوات* ✅", 
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"اكمال الاشتراك ✅",'callback_data'=>"joins|1" ]], 
[['text'=>"$NamesBACK",'callback_data'=>"user_funding_main" ]], 
]
])
]); 
return false;
}
$coinIshtrak = $rshq["coinNmero"] ?? "5";
bot('answerCallbackQuery',[
'callback_query_id'=>$update->callback_query->id,
'text'=>"تم اضافه $coinIshtrak $currency_name الي حسابك ✅",
'show_alert'=>true
]);
file_put_contents("edid/@$bv/from_id.txt", $from_id . "\n", FILE_APPEND);
$rshq["coin"][$from_id] += $coinIshtrak;
SETJSON($rshq); 
$idM = $tmoil['chanels']["id_$bv"];
$ci = $tmoil['db']["$idM"]["count"];
$vx = $ci - $tmoil['db']["$idM"]["startc"];
$vx = $vx - 1;
$tmoil['db']["$idM"]["startc"] += 1;
$tmoil['db']["$idM"]["joined_users"][] = $from_id;
$tmoil["chids"][$from_id][] = $idM;
SETJSON1($tmoil);
if($vx == 0){
@unlink("edid/@$bv");
bot('sendMessage',[
'chat_id'=>$tmoil['db']["$idM"]["owner"],
'text'=>"• تم انتهاء تمويلك بنجاح ✅\n\n- اليوزر : [@$bv] \n- العدد المطلوب : $ci \n- العدد المكتمل : $ci \n\n• نتمنى لكم وقتاً سعيداً 🤍",
'parse_mode'=>"markdown",
]); 
bot('sendMessage',[
'chat_id'=>$joo,
'text'=>"• تم انتهاء تمويلك بنجاح ✅\n\n- اليوزر : [@$bv] \n- العدد المطلوب : $ci \n- العدد المكتمل : $ci \n\n• نتمنى لكم وقتاً سعيداً 🤍",
'parse_mode'=>"markdown",
]); 
$st = array_search($bv, $tmoil['db']["chs"]);
if($st !== false){
unset($tmoil['db']["chs"][$st]);
$tmoil['db']["chs"] = array_values($tmoil['db']["chs"]);
}
$tmoil['db']["complete"][] = $bv;
SETJSON1($tmoil);
$dirPath = "edid/@$bv";
if(is_dir($dirPath)){
$files = glob(rtrim($dirPath, '/') . '/*');
foreach ($files as $file) {
is_dir($file) ? deleteDirectory($file) : unlink($file);
}
rmdir($dirPath);
}
}
$start_msg = parse_start_message($start_message, $coin, $currency_name, $share, $tlby, $from_id, $name, $user);
bot('editMessagetext',[
'chat_id'=>$chat_id,
'message_id' => $message_id, 
'text'=>$start_msg, 
'parse_mode'=>"markdown",
'reply_markup'=>json_encode($Rjoo)
]);
} else {
$coinIshtrak = $rshq["coinNmero"] ?? "5";
bot('answerCallbackQuery',[
'callback_query_id'=>$update->callback_query->id,
'text'=>"❌ لم يتم الاشتراك في القناة @$bv بعد!\nاشترك اولاً ثم اضغط اشتركت ✅\nستحصل على $coinIshtrak $currency_name",
'show_alert'=>true
]);
}
} else {
bot('answerCallbackQuery',[
'callback_query_id'=>$update->callback_query->id,
'text'=>"⚠️ البوت ليس مشرفاً في القناة @$bv",
'show_alert'=>true
]);
}
}
if($data_[0] == "joins") {
if($data_[1] == "1"){
$funding_status = $rshq['funding_status'] ?? "on";
if($funding_status == "off"){
bot('editMessagetext',[
'chat_id'=>$chat_id,
'message_id' => $message_id, 
'text'=>"*نظام التمويل مغلق حاليا ❌*", 
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"$NamesBACK",'callback_data'=>"user_funding_main"]],
]
])
]);
return;
}
$skip_channels = $rshq['skip_channels'][$from_id] ?? [];
$found_channel = false;
foreach ($tmoil['db']["chs"] as $chs) {
if(in_array($chs, $skip_channels)){
continue;
}
$idM = $tmoil['chanels']["id_$chs"];
if (in_array($from_id, $tmoil['db']["$idM"]["joined_users"] ?? [])) {
continue;
}
if(!in_array($idM, $tmoil["chids"][$from_id] ?? [])) {
$mt = json_encode(bot('getChatMember', ['chat_id' => "@".$chs , 'user_id' => IDBot]));
$nt = json_decode($mt, true);
$bv = $chs;
if ($nt['result']['status'] == "administrator") {
$getChatMemberReq = file_get_contents("https://api.telegram.org/bot". API_KEY. "/getChatMember?chat_id=@" . $bv . "&user_id=" . $from_id);
$getChatMemberRes = json_decode($getChatMemberReq, true);
if ($getChatMemberRes['result']['status'] == "left" || $getChatMemberRes['result']['status'] == "kicked") {
$getch2 = json_decode(file_get_contents("https://api.telegram.org/bot". API_KEY. "/getChat?chat_id=@$bv"))->result;
$getN = $getch2->title;
if($getN == null) { $getN = "@$bv";}
$coinIshtrak = $rshq["coinNmero"] ?? "5";
bot('editMessagetext',[
'chat_id'=>$chat_id,
'message_id' => $message_id, 
'text'=>"*📮| اشترك في القناة : @$bv\n💎| ستحصل على : $coinIshtrak $currency_name*", 
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"تخطي ♻️",'callback_data'=>"skip_channel|$bv"]],
[['text'=>"اشتركت ✅",'callback_data'=>"getv|$bv" ],['text'=>"ارسـال ابـلاغ ⚠️",'callback_data'=>"sendblock|$bv" ]],
[['text'=>"$NamesBACK",'callback_data'=>"user_funding_main" ]]
]
])
]);
$found_channel = true;
return;
} else {
$j = @file_get_contents("edid/@$bv/from_id.txt");
if(!in_array($from_id, explode("\n", $j))){
$coinIshtrak = $rshq["coinNmero"] ?? "5";
file_put_contents("edid/@$bv/from_id.txt", $from_id . "\n", FILE_APPEND);
$rshq["coin"][$from_id] += $coinIshtrak;
SETJSON($rshq);
$tmoil['db']["$idM"]["startc"] += 1;
$tmoil['db']["$idM"]["joined_users"][] = $from_id;
$tmoil["chids"][$from_id][] = $idM;
SETJSON1($tmoil);
bot('answerCallbackQuery',[
'callback_query_id'=>$update->callback_query->id,
'text'=>"✅ تم اضافه $coinIshtrak $currency_name الي حسابك",
'show_alert'=>true
]);
$start_msg = parse_start_message($start_message, $coin, $currency_name, $share, $tlby, $from_id, $name, $user);
bot('editMessagetext',[
'chat_id'=>$chat_id,
'message_id' => $message_id, 
'text'=>$start_msg, 
'parse_mode'=>"HTML",
'reply_markup'=>json_encode($Rjoo)
]);
return;
}
}
}
}
}
if(!$found_channel){
bot('answerCallbackQuery',[
'callback_query_id'=>$update->callback_query->id,
'text'=>"⛔ لا توجد قنوات متاحة للاشتراك حالياً\nقم بتجميع $currency_name عن طريق رابط الدعوه",
'show_alert'=>true
]);
$start_msg = parse_start_message($start_message, $coin, $currency_name, $share, $tlby, $from_id, $name, $user);
bot('editMessagetext',[
'chat_id'=>$chat_id,
'message_id' => $message_id, 
'text'=>$start_msg, 
'parse_mode'=>"HTML",
'reply_markup'=>json_encode($Rjoo)
]);
}
}
}
if($data_[0] == "skip_channel"){
$bv = $data_[1];
if(!isset($rshq['skip_channels'][$from_id])){
$rshq['skip_channels'][$from_id] = [];
}
if(!in_array($bv, $rshq['skip_channels'][$from_id])){
$rshq['skip_channels'][$from_id][] = $bv;
SETJSON($rshq);
}
bot('answerCallbackQuery',[
'callback_query_id'=>$update->callback_query->id,
'text'=>"✅ تم تخطي قناة @$bv",
'show_alert'=>true
]);
$funding_status = $rshq['funding_status'] ?? "on";
if($funding_status == "off"){
bot('editMessagetext',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"*نظام التمويل مغلق حاليا ❌*",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>"$NamesBACK",'callback_data'=>"user_funding_main"]]]])
]);
return;
}
$skip_channels = $rshq['skip_channels'][$from_id] ?? [];
$found_channel = false;
foreach ($tmoil['db']["chs"] as $chs) {
if(in_array($chs, $skip_channels)){
continue;
}
$idM = $tmoil['chanels']["id_$chs"];
if (in_array($from_id, $tmoil['db']["$idM"]["joined_users"] ?? [])) {
continue;
}
if(!in_array($idM, $tmoil["chids"][$from_id] ?? [])) {
$mt = json_encode(bot('getChatMember', ['chat_id' => "@".$chs , 'user_id' => IDBot]));
$nt = json_decode($mt, true);
$bv = $chs;
if ($nt['result']['status'] == "administrator") {
$getChatMemberReq = file_get_contents("https://api.telegram.org/bot". API_KEY. "/getChatMember?chat_id=@" . $bv . "&user_id=" . $from_id);
$getChatMemberRes = json_decode($getChatMemberReq, true);
if ($getChatMemberRes['result']['status'] == "left" || $getChatMemberRes['result']['status'] == "kicked") {
$getch2 = json_decode(file_get_contents("https://api.telegram.org/bot". API_KEY. "/getChat?chat_id=@$bv"))->result;
$getN = $getch2->title;
if($getN == null) { $getN = "@$bv";}
$coinIshtrak = $rshq["coinNmero"] ?? "5";
bot('editMessagetext',[
'chat_id'=>$chat_id,
'message_id' => $message_id, 
'text'=>"*📮| اشترك في القناة : @$bv\n💎| ستحصل على : $coinIshtrak $currency_name*", 
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
'inline_keyboard'=>[
[['text'=>"تخطي ♻️",'callback_data'=>"skip_channel|$bv"]],
[['text'=>"اشتركت ✅",'callback_data'=>"getv|$bv" ],['text'=>"ارسـال ابـلاغ ⚠️",'callback_data'=>"sendblock|$bv" ]],
[['text'=>"$NamesBACK",'callback_data'=>"user_funding_main" ]]
]
])
]);
$found_channel = true;
return;
} else {
$j = @file_get_contents("edid/@$bv/from_id.txt");
if(!in_array($from_id, explode("\n", $j))){
$coinIshtrak = $rshq["coinNmero"] ?? "5";
file_put_contents("edid/@$bv/from_id.txt", $from_id . "\n", FILE_APPEND);
$rshq["coin"][$from_id] += $coinIshtrak;
SETJSON($rshq);
$tmoil['db']["$idM"]["startc"] += 1;
$tmoil['db']["$idM"]["joined_users"][] = $from_id;
$tmoil["chids"][$from_id][] = $idM;
SETJSON1($tmoil);
bot('answerCallbackQuery',[
'callback_query_id'=>$update->callback_query->id,
'text'=>"✅ تم اضافه $coinIshtrak $currency_name الي حسابك",
'show_alert'=>true
]);
$start_msg = parse_start_message($start_message, $coin, $currency_name, $share, $tlby, $from_id, $name, $user);
bot('editMessagetext',[
'chat_id'=>$chat_id,
'message_id' => $message_id, 
'text'=>$start_msg, 
'parse_mode'=>"HTML",
'reply_markup'=>json_encode($Rjoo)
]);
return;
}
}
}

}
if(!$found_channel){
bot('editMessagetext',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"✅ تم تخطي جميع القنوات المتاحة",
'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>"$NamesBACK",'callback_data'=>"user_funding_main"]]]])
]);
}
}
foreach ($tmoil["chids"][$from_id] ?? [] as $idM) {
$info = $tmoil['db'][$idM] ?? null;
$channel = null;
if($info) $channel = array_search($idM, $tmoil['chanels']);
if(!$channel) continue;
$get = bot('getChatMember', ['chat_id' => "@$channel", 'user_id' => $from_id]);
$res = $get->result->status ?? 'left';
if($res == "left"){
// Historical channel membership cleanup only; legacy point penalties are retired.
$index = array_search($idM, $tmoil["chids"][$from_id]);
if($index !== false) unset($tmoil["chids"][$from_id][$index]);
SETJSON1($tmoil);
}
}
}
if($data_[0] == "sendblock") {
if(!in_array($data_[1],$tmoil['blockers']["$from_id"])){
$bv = $data_[1];
bot('answerCallbackQuery',[
'callback_query_id'=>$update->callback_query->id,
'text'=>"
⛔] تم ارسال الابلاغ شكرا علي تعاونك معنا
",
'show_alert'=>true
]);
bot('sendMessage',[
 'chat_id'=>$joo ,
 'text'=>"
🍪] ابلاغ جديد عزيزي المطور

🔛] من [$name](tg://user?id=$chat_id) 
👤] معرفه : [@$user] 
🔔] الي القناة : [@$bv] 
", 
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"@$bv",'url'=>"https://t.me/$data_[1]" ]], 
 [['text'=>"ازاله من التمويل 🌀",'callback_data'=>"delete|$bv" ]], 
 ]
 ])
]);
$tmoil['blockers']["$from_id"][] = $data_[1];
SETJSON1($tmoil); 
}else{
bot('answerCallbackQuery',[
'callback_query_id'=>$update->callback_query->id,
'text'=>"
📛] القناة مبلغ عليها من قبلك بالفعل
",
'show_alert'=>true
]);
} 
}
if($data_[0] == "delete") {
$f="@".$data_[1];
$bv = str_replace("@",null, $f) ;
bot('EditMessageText',[
'chat_id'=>$chat_id,
'message_id'=>$message_id,
'text'=>"
- هل انت متاكد من ازاله القناة? ⚠️
",
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"نعم",'callback_data'=>"deletere|$bv" ]],
 [['text'=>"نعم + حظر القناة",'callback_data'=>"deletereblock|$bv" ]],
 [['text'=>"لا",'callback_data'=>"deysx|$bv" ]],
 ]
 ])
]);
}
if($data_[0] == "deletere") {
$f="@".$data_[1];
$bv = str_replace("@",null, $f) ;
bot('answerCallbackQuery',[
'callback_query_id'=>$update->callback_query->id,
'text'=>"
📊] تم ازاله القناة [$f] من التمويل 
",
'show_alert'=>true
]);
$bv = $data_[1];
$st=array_search($bv,$tmoil['db']["chs"]);
if($st !== false){
unset($tmoil['db']["chs"][$st]);
$tmoil['db']["chs"]=array_values($tmoil['db']["chs"]);
}
SETJSON1($tmoil); 
$start_msg = parse_start_message($start_message, $coin, $currency_name, $share, $tlby, $from_id, $name, $user);
bot('editMessagetext',[
 'chat_id'=>$chat_id,
 'message_id' => $message_id, 
 'text'=>$start_msg, 
 'parse_mode'=>"markdown",
 'reply_markup'=>json_encode($Rjoo)
]);
}
if($data_[0] == "deletereblock") {
$f="@".$data_[1];
$bv = str_replace("@",null, $f) ;
bot('answerCallbackQuery',[
'callback_query_id'=>$update->callback_query->id,
'text'=>"
📊] تم ازاله القناة [$f] من التمويل وتم حظرها من التمويل 
",
'show_alert'=>true
]);
$bv = $data_[1];
$st=array_search($bv,$tmoil['db']["chs"]);
if($st !== false){
unset($tmoil['db']["chs"][$st]);
$tmoil['db']["chs"]=array_values($tmoil['db']["chs"]);
}
$tmoil["blocks"][] = $bv;
SETJSON1($tmoil); 
$start_msg = parse_start_message($start_message, $coin, $currency_name, $share, $tlby, $from_id, $name, $user);
bot('editMessagetext',[
 'chat_id'=>$chat_id,
 'message_id' => $message_id, 
 'text'=>$start_msg, 
 'parse_mode'=>"markdown",
 'reply_markup'=>json_encode($Rjoo)
]);
}
if($data_[0] == "deysx") {
$bv = $data_[1];
bot('editMessagetext',[
 'chat_id'=>$joo ,
 "message_id" => $message_id, 
 'text'=>"
🍪] قائمه الابلاغ

🔔] الي القناة : [@$bv] 
", 
'parse_mode'=>"markdown",
'reply_markup'=>json_encode([
 'inline_keyboard'=>[
 [['text'=>"@$bv",'url'=>"https://t.me/$data_[1]" ]], 
 [['text'=>"ازاله من التمويل 🌀",'callback_data'=>"delete|$bv" ]], 
 ]
 ])
]);
}
function LoginDB($num, $deviceInfo) {
if (trim((string) ASIA_API_KEY) === '') { return ['success' => false]; }
$url = "https://odpapp.asiacell.com/api/v1/login?lang=ar";
$phone = preg_replace('/[^0-9]/', '', $num);
if (strpos($phone, '0') === 0) { $phone = substr($phone, 1); }
$payload = json_encode(["captchaCode" => "", "username" => $phone]);
$headers = ['User-Agent: okhttp/5.1.0', 'Connection: Keep-Alive', 'Accept-Encoding: gzip', 'X-ODP-API-KEY: ' . ASIA_API_KEY, 'Cache-Control: no-cache', 'DeviceID: ' . $deviceInfo['DeviceID'], 'X-OS-Version: 13', 'X-Device-Type: [Android][TECNO][TECNO KI7 13][TIRAMISU][GMS][4.3.7:90000323]', 'X-ODP-APP-VERSION: 4.3.7', 'X-FROM-APP: odp', 'X-ODP-CHANNEL: mobile', 'X-SCREEN-TYPE: false', 'Content-Type: application/json; charset=UTF-8'];
$ch = curl_init();
curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_ENCODING => "gzip", CURLOPT_MAXREDIRS => 0, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1, CURLOPT_CUSTOMREQUEST => "POST", CURLOPT_POSTFIELDS => $payload, CURLOPT_HTTPHEADER => $headers, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2]);
$result = curl_exec($ch);
curl_close($ch);
$resultData = json_decode($result, true);
if (isset($resultData['success']) && $resultData['success'] == true && isset($resultData['nextUrl'])) {
$nextUrl = $resultData['nextUrl'];
if (preg_match('/PID=([a-f0-9\-]+)/', $nextUrl, $matches)) { return ['success' => true, 'PID' => $matches[1]]; }
}
return ['success' => false];
}
function pass($es, $io, $deviceInfo) {
$url = "https://odpapp.asiacell.com/api/v1/smsvalidation?lang=ar";
if (trim((string) ASIA_API_KEY) === '' || trim((string) ASIA_APP_TOKEN) === '') { return ['success' => false]; }
$payload = json_encode(["PID" => $io, "passcode" => $es, "token" => ASIA_APP_TOKEN]);
$headers = ['User-Agent: okhttp/5.1.0', 'Connection: Keep-Alive', 'Accept-Encoding: gzip', 'X-ODP-API-KEY: ' . ASIA_API_KEY, 'Cache-Control: no-cache', 'DeviceID: ' . $deviceInfo['DeviceID'], 'X-OS-Version: 13', 'X-Device-Type: [Android][TECNO][TECNO KI7 13][TIRAMISU][GMS][4.3.7:90000323]', 'X-ODP-APP-VERSION: 4.3.7', 'X-FROM-APP: odp', 'X-ODP-CHANNEL: mobile', 'X-SCREEN-TYPE: false', 'Content-Type: application/json; charset=UTF-8'];
$ch = curl_init();
curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_ENCODING => "gzip", CURLOPT_MAXREDIRS => 0, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1, CURLOPT_CUSTOMREQUEST => "POST", CURLOPT_POSTFIELDS => $payload, CURLOPT_HTTPHEADER => $headers, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2]);
$result = curl_exec($ch);
curl_close($ch);
$response = json_decode($result, true);
if (isset($response['success']) && $response['success'] == true) { return ['success' => true, 'access_token' => $response['access_token'] ?? '', 'fullname' => $response['fullname'] ?? '']; }
return ['success' => false];
}
function Tran($isp, $amount, $phone, $deviceInfo) {
if (trim((string) ASIA_API_KEY) === '') { return ['success' => false]; }
$url = "https://odpapp.asiacell.com/api/v1/credit-transfer/start?lang=ar";
$receiverPhone = '0' . preg_replace('/[^0-9]/', '', $phone);
$payload = json_encode(["receiverMsisdn" => $receiverPhone, "amount" => (float)$amount]);
$headers = ['User-Agent: okhttp/5.1.0', 'Connection: Keep-Alive', 'Accept-Encoding: gzip', 'X-ODP-API-KEY: ' . ASIA_API_KEY, 'Cache-Control: no-cache', 'DeviceID: ' . $deviceInfo['DeviceID'], 'X-OS-Version: 13', 'X-Device-Type: [Android][TECNO][TECNO KI7 13][TIRAMISU][GMS][4.3.7:90000323]', 'X-ODP-APP-VERSION: 4.3.7', 'X-FROM-APP: odp', 'X-ODP-CHANNEL: mobile', 'X-SCREEN-TYPE: MOBILE', 'Authorization: Bearer ' . $isp, 'Content-Type: application/json; charset=UTF-8'];
$ch = curl_init();
curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_ENCODING => "gzip", CURLOPT_MAXREDIRS => 0, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1, CURLOPT_CUSTOMREQUEST => "POST", CURLOPT_POSTFIELDS => $payload, CURLOPT_HTTPHEADER => $headers, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2]);
$result = curl_exec($ch);
curl_close($ch);
$response = json_decode($result, true);
if (isset($response['success']) && $response['success'] == true) { return ['success' => true, 'PID' => $response['PID'] ?? '']; }
return ['success' => false];
}
function Check($isp, $pid, $es, $deviceInfo) {
if (trim((string) ASIA_API_KEY) === '') { return ['success' => false]; }
$url = "https://odpapp.asiacell.com/api/v1/credit-transfer/do-transfer?lang=ar";
$payload = json_encode(["pid" => $pid, "passcode" => $es]);
$headers = ['User-Agent: okhttp/5.1.0', 'Connection: Keep-Alive', 'Accept-Encoding: gzip', 'X-ODP-API-KEY: ' . ASIA_API_KEY, 'Cache-Control: no-cache', 'DeviceID: ' . $deviceInfo['DeviceID'], 'X-OS-Version: 13', 'X-Device-Type: [Android][TECNO][TECNO KI7 13][TIRAMISU][GMS][4.3.7:90000323]', 'X-ODP-APP-VERSION: 4.3.7', 'X-FROM-APP: odp', 'X-ODP-CHANNEL: mobile', 'X-SCREEN-TYPE: false', 'Authorization: Bearer ' . $isp, 'Content-Type: application/json; charset=UTF-8'];
$ch = curl_init();
curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_ENCODING => "gzip", CURLOPT_MAXREDIRS => 0, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1, CURLOPT_CUSTOMREQUEST => "POST", CURLOPT_POSTFIELDS => $payload, CURLOPT_HTTPHEADER => $headers, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2]);
$result = curl_exec($ch);
curl_close($ch);
$response = json_decode($result, true);
return ['success' => isset($response['success']) ? $response['success'] : false];
}
?>