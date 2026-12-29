<?php
declare(strict_types=1);

// Telegram Stars top-up regression tests: invoice flow, 150 Stars = $1,
// exactly-once crediting, idempotent webhook replay, and payload validation.
$GLOBALS['stars_test_bot_calls'] = [];
function bot($method, $data = [])
{
    $GLOBALS['stars_test_bot_calls'][] = [$method, $data];
    return (object) ['ok' => true, 'result' => []];
}
function SETJSON($value = null)
{
    $GLOBALS['stars_test_last_setjson'] = $value;
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../languages.php';
require_once __DIR__ . '/../wallet.php';

$host = getenv('WALLET_TEST_DB_HOST') ?: '127.0.0.1';
$user = getenv('WALLET_TEST_DB_USER') ?: 'root';
$pass = getenv('WALLET_TEST_DB_PASSWORD') ?: '';
$name = getenv('WALLET_TEST_DB_NAME') ?: 'kilwa_wallet_test';
$port = (int) (getenv('WALLET_TEST_DB_PORT') ?: 3306);
if ($name !== 'kilwa_wallet_test' || !in_array($host, ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('Telegram Stars tests require the disposable local CI database.');
}
$db = new mysqli($host, $user, $pass, $name, $port);
$db->set_charset('utf8mb4');
wallet_bootstrap($db);

$checks = 0;
$check = static function (bool $condition, string $label) use (&$checks): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $checks++;
};

$userA = 950001;
$userB = 950002;
$cleanup = static function () use ($db, $userA, $userB): void {
    $ids = (int) $userA . ',' . (int) $userB;
    $db->query("DELETE g FROM wallet_deposit_reference_guard g JOIN wallet_deposits d ON d.id=g.deposit_id WHERE d.user_id IN ({$ids})");
    $db->query("DELETE FROM wallet_ledger WHERE user_id IN ({$ids})");
    $db->query("DELETE FROM wallet_deposits WHERE user_id IN ({$ids})");
    $db->query("DELETE FROM wallet_accounts WHERE user_id IN ({$ids})");
};

$cleanup();
try {
    $seed = $db->query("SELECT enabled,account_info FROM wallet_payment_methods WHERE method_key='telegram_stars'")->fetch_assoc();
    $check((bool) $seed && (int) $seed['enabled'] === 0 && $seed['account_info'] === 'telegram-stars',
        'telegram_stars seed stays hidden from manual deposit methods');

    // 150 Stars invoice flow.
    $nonce = str_repeat('a', 32);
    $rshq = [
        'user_languages' => [$userA => 'ar'],
        'wallet_flow' => [$userA => ['step' => 'stars_amount', 'method' => 'telegram_stars', 'nonce' => $nonce, 'stars' => 0]],
    ];
    $GLOBALS['stars_test_bot_calls'] = [];
    $handled = wallet_message($db, $rshq, (object) ['text' => '150'], $userA, $userA);
    $check($handled === true, 'Stars amount message is handled');
    $calls = $GLOBALS['stars_test_bot_calls'];
    $check(count($calls) === 1 && $calls[0][0] === 'sendInvoice',
        'Stars amount sends a single invoice message without a separate confirmation');
    $invoice = $calls[0][1];
    $invoiceKeyboard = json_decode((string) ($invoice['reply_markup'] ?? ''), true);
    $check(is_array($invoiceKeyboard)
        && ($invoiceKeyboard['inline_keyboard'][0][0]['pay'] ?? false) === true
        && str_contains((string) ($invoiceKeyboard['inline_keyboard'][0][0]['text'] ?? ''), '150')
        && ($invoiceKeyboard['inline_keyboard'][1][0]['callback_data'] ?? '') === 'w|cancel',
        'Stars invoice contains Pay first and Cancel directly beneath it in the same message');
    $check(($invoice['currency'] ?? '') === 'XTR' && ($invoice['provider_token'] ?? null) === '',
        'Stars invoice is XTR with an empty provider token');
    $check(($invoice['title'] ?? '') === 'شحن محفظة الدولار', 'Arabic Stars invoice title is localized');
    $check(str_contains((string) ($invoice['description'] ?? ''), '1.00 USD')
        && str_contains((string) ($invoice['description'] ?? ''), '150'),
        'Arabic invoice description shows $1.00 and the 150-Star rate');
    $prices = json_decode((string) ($invoice['prices'] ?? ''), true);
    $check(is_array($prices) && ($prices[0]['amount'] ?? 0) === 150 && !empty($prices[0]['label']),
        'Telegram prices field is a JSON-encoded string');
    $parsed = wallet_stars_parse_payload((string) ($invoice['payload'] ?? ''));
    $check(is_array($parsed) && $parsed['stars'] === 150 && $parsed['user_id'] === $userA && $parsed['nonce'] === $nonce,
        'Stars invoice payload parses with 150 Stars, payer, and nonce');
    $flow = $rshq['wallet_flow'][$userA] ?? null;
    $check(is_array($flow) && $flow['step'] === 'stars_invoice' && $flow['stars'] === 150 && $flow['actual_cents'] === 100,
        'Stars flow records stars_invoice and $1.00 conversion');
    $check(!isset($calls[1]), 'Stars flow does not send a second payment-created message');

    // Reject below-minimum and above-maximum amounts without sending an invoice.
    foreach (['149', '150000001'] as $badAmount) {
        $GLOBALS['stars_test_bot_calls'] = [];
        $rshq['wallet_flow'][$userA]['step'] = 'stars_amount';
        $rejected = wallet_message($db, $rshq, (object) ['text' => $badAmount], $userA, $userA);
        $check($rejected === true && count($GLOBALS['stars_test_bot_calls']) === 1
            && $GLOBALS['stars_test_bot_calls'][0][0] === 'sendMessage',
            "Stars amount {$badAmount} is rejected without an invoice");
        $check(str_contains((string) ($GLOBALS['stars_test_bot_calls'][0][1]['text'] ?? ''), '150'),
            "Stars rejection message for {$badAmount} mentions the 150-Star rule");
    }

    // Credit a verified 150-Star payment ($1.00) exactly once.
    $payment = (object) [
        'invoice_payload' => 'stars_payment|150|' . $userA . '|' . $nonce,
        'currency' => 'XTR',
        'total_amount' => 150,
        'telegram_payment_charge_id' => 'CI-STARS-CHARGE-150-A',
    ];
    $result = wallet_credit_telegram_stars_payment($db, $payment, $userA, 999999);
    $check($result['ok'] === true && $result['duplicate'] === false, 'fresh Stars payment is credited');
    $check($result['usd_cents'] === 100 && $result['stars'] === 150, '150 Stars are credited as $1.00');
    $check(wallet_balance($db, $userA) === 100, 'wallet balance after Stars payment is 100 cents');
    $deposit = wallet_get_deposit($db, $result['deposit_id']);
    $check($deposit && $deposit['status'] === 'approved' && $deposit['payment_method'] === 'telegram_stars'
        && (int) $deposit['actual_amount_cents'] === 100
        && (int) (($deposit['credited_amount_cents'] ?? 0) ?: $deposit['actual_amount_cents']) === 100,
        'Stars deposit is auto-approved at $1.00');

    $duplicate = wallet_credit_telegram_stars_payment($db, $payment, $userA, 999999);
    $check($duplicate['duplicate'] === true && $duplicate['deposit_id'] === $result['deposit_id'],
        'replayed Stars payment returns the duplicate deposit');
    $check(wallet_balance($db, $userA) === 100, 'replayed Stars payment does not double-credit');
    $depositCount = (int) $db->query("SELECT COUNT(*) AS n FROM wallet_deposits WHERE user_id={$userA}")->fetch_assoc()['n'];
    $check($depositCount === 1, 'replayed Stars payment does not create another deposit');

    // 300 Stars = $2.00 and actor falls back to the payer when no owner is configured.
    $payment2 = (object) [
        'invoice_payload' => 'stars_payment|300|' . $userA . '|' . str_repeat('b', 32),
        'currency' => 'XTR',
        'total_amount' => 300,
        'telegram_payment_charge_id' => 'CI-STARS-CHARGE-300-B',
    ];
    $result2 = wallet_credit_telegram_stars_payment($db, $payment2, $userA, 0);
    $check($result2['usd_cents'] === 200 && wallet_balance($db, $userA) === 300,
        '300 Stars credit $2.00 with payer fallback actor');

    // Invalid or forged payloads must never credit.
    $badCases = [
        [(object) ['invoice_payload' => 'stars_payment|100|' . $userA . '|' . $nonce, 'currency' => 'XTR', 'total_amount' => 100, 'telegram_payment_charge_id' => 'CI-BAD-1'], $userA, 'below minimum'],
        [(object) ['invoice_payload' => 'stars_payment|150|' . $userA . '|' . $nonce, 'currency' => 'USD', 'total_amount' => 150, 'telegram_payment_charge_id' => 'CI-BAD-2'], $userA, 'wrong currency'],
        [(object) ['invoice_payload' => 'stars_payment|150|' . $userA . '|' . $nonce, 'currency' => 'XTR', 'total_amount' => 149, 'telegram_payment_charge_id' => 'CI-BAD-3'], $userA, 'amount mismatch'],
        [(object) ['invoice_payload' => 'stars_payment|150|' . $userA . '|' . $nonce, 'currency' => 'XTR', 'total_amount' => 150, 'telegram_payment_charge_id' => 'CI-BAD-4'], $userB, 'payer mismatch'],
        [(object) ['invoice_payload' => 'stars_payment|150|' . $userA . '|' . $nonce, 'currency' => 'XTR', 'total_amount' => 150, 'telegram_payment_charge_id' => ''], $userA, 'missing charge id'],
        [(object) ['invoice_payload' => 'stars_payment|150|' . $userA, 'currency' => 'XTR', 'total_amount' => 150, 'telegram_payment_charge_id' => 'CI-BAD-5'], $userA, 'legacy payload shape'],
    ];
    foreach ($badCases as [$badPayment, $badPayer, $label]) {
        $threw = false;
        try {
            wallet_credit_telegram_stars_payment($db, $badPayment, $badPayer, 0);
        } catch (InvalidArgumentException $e) {
            $threw = true;
        }
        $check($threw, "invalid Stars payment rejected: {$label}");
    }
    $check(wallet_balance($db, $userA) === 300, 'invalid Stars payments never change balance');

    // English invoice localization.
    if (!defined('USER_LANG')) define('USER_LANG', 'en');
    $rshq['user_languages'][$userB] = 'en';
    $rshq['wallet_flow'][$userB] = ['step' => 'stars_amount', 'method' => 'telegram_stars', 'nonce' => str_repeat('c', 32), 'stars' => 0];
    $GLOBALS['stars_test_bot_calls'] = [];
    wallet_message($db, $rshq, (object) ['text' => '300'], $userB, $userB);
    $invoiceEn = $GLOBALS['stars_test_bot_calls'][0][1] ?? [];
    $check(($invoiceEn['title'] ?? '') === 'USD Wallet Top-up'
        && str_contains((string) ($invoiceEn['description'] ?? ''), '300')
        && str_contains((string) ($invoiceEn['description'] ?? ''), '2.00'),
        'English Stars invoice is localized with 300 Stars = $2.00');

    // The bot webhook must credit Stars before any retired points flow can exit.
    $botSource = file_get_contents(__DIR__ . '/../Khadamti.php');
    $successfulPos = strpos((string) $botSource, 'if (isset($update->message->successful_payment))');
    $legacyPos = strpos((string) $botSource, '// Legacy Stars/AsiaCell top-ups credit points');
    $check($successfulPos !== false && $legacyPos !== false && $successfulPos < $legacyPos
        && str_contains((string) $botSource, 'wallet_credit_telegram_stars_payment($db, $payment, $payerId, $ownerId)'),
        'Stars successful_payment is handled before retired point flows');
} finally {
    $cleanup();
}

echo "OK: {$checks} Telegram Stars checks passed.\n";
