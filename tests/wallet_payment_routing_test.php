<?php
declare(strict_types=1);

// Customer-facing payment routing regression tests.
$GLOBALS['wallet_test_bot_calls'] = [];
function bot($method, $data = [])
{
    $GLOBALS['wallet_test_bot_calls'][] = [$method, $data];
    return true;
}

require_once dirname(__DIR__) . '/wallet.php';

$checks = 0;
function expect_payment_route(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
    $checks++;
}

expect_payment_route(
    wallet_public_payment_text('الدفع عبر Chargily Pay باستخدام البطاقة') === 'الدفع عبر باستخدام البطاقة',
    'provider brand is stripped from English/custom instructions'
);
expect_payment_route(
    wallet_public_payment_text('الدفع عبر شارجيلي Pay باستخدام البطاقة') === 'الدفع عبر باستخدام البطاقة',
    'provider brand is stripped from Arabic/custom instructions'
);

$walletSource = file_get_contents(dirname(__DIR__) . '/wallet.php');
expect_payment_route(is_string($walletSource), 'wallet source is readable for payment menu regression');
expect_payment_route(!str_contains($walletSource, "['chargily_edahabia', '💳 البطاقة الذهبية'"), 'standalone Edahabia seed option is removed');
$methodsStart = strpos($walletSource, 'function wallet_show_methods');
$methodsEnd = strpos($walletSource, 'function wallet_notify_admins', $methodsStart ?: 0);
$methodsSource = ($methodsStart !== false && $methodsEnd !== false)
    ? substr($walletSource, $methodsStart, $methodsEnd - $methodsStart)
    : '';
expect_payment_route(
    str_contains($methodsSource, '💳 <b>المحفظة</b>')
        && str_contains($methodsSource, 'wallet_balance($db, $userId)')
        && str_contains($methodsSource, 'حدود الشحن: <b>\\$0.1 — \\$100</b>')
        && str_contains($methodsSource, 'اختر طريقة ⬇️'),
    'payment methods screen shows the requested wallet balance and USD top-up limits'
);

wallet_show_ccp_support(123456);
$calls = $GLOBALS['wallet_test_bot_calls'];
expect_payment_route(count($calls) === 1, 'support selection sends one response');
[$method, $payload] = $calls[0];
expect_payment_route($method === 'sendMessage', 'support selection sends a Telegram message');
expect_payment_route(str_contains((string) ($payload['text'] ?? ''), 'الشحن بـ CCP / BaridiMob'), 'support message identifies the manual payment methods');
expect_payment_route(!preg_match('/chargily|شارجيلي/iu', (string) ($payload['text'] ?? '')), 'support message does not expose provider branding');
$keyboard = json_decode((string) ($payload['reply_markup'] ?? ''), true);
expect_payment_route(
    (string) ($keyboard['inline_keyboard'][0][0]['url'] ?? '') === 'https://t.me/T4J_3R',
    'support button opens the specified admin Telegram account'
);
expect_payment_route(
    str_contains((string) ($payload['text'] ?? ''), 'الشحن يتمّ عبر الإدارة فقط'),
    'BaridiMob and CCP are explicitly support-only'
);


$nonce = str_repeat('a', 32);
$payload = 'stars_payment|250|123456|' . $nonce;
$parsedStars = wallet_stars_parse_payload($payload);
expect_payment_route(
    is_array($parsedStars) && $parsedStars['stars'] === 250 && $parsedStars['user_id'] === 123456,
    'Stars invoice payload is parsed with exact amount, user, and nonce'
);
expect_payment_route(
    wallet_stars_parse_payload('stars_payment|250|123456') === null,
    'legacy or incomplete Stars payloads are rejected'
);
expect_payment_route(
    wallet_stars_parse_payload('stars_payment|149|123456|' . $nonce) === null,
    'Stars below 150 are rejected'
);
expect_payment_route(
    wallet_stars_parse_payload('stars_payment|150|123456|' . $nonce) !== null,
    'minimum 150 Stars payload is accepted'
);
expect_payment_route(
    wallet_stars_parse_payload('stars_payment|150000000|123456|' . $nonce) !== null,
    'maximum 150,000,000 Stars payload is accepted'
);
expect_payment_route(
    wallet_stars_parse_payload('stars_payment|150000001|123456|' . $nonce) === null,
    'Stars above 150,000,000 are rejected'
);
expect_payment_route(wallet_stars_to_usd_cents(150) === 100, '150 Stars = 1 USD');
expect_payment_route(wallet_stars_to_usd_cents(300) === 200, '300 Stars = 2 USD');
expect_payment_route(wallet_stars_to_usd_cents(1000) === 666, 'Stars conversion floors partial cents');
$invalidStarsRejected = false;
try {
    wallet_stars_to_usd_cents(149);
} catch (InvalidArgumentException $e) {
    $invalidStarsRejected = true;
}
expect_payment_route($invalidStarsRejected, 'Stars conversion rejects below minimum');

$preCheckout = (object) [
    'id' => 'pre-checkout-1',
    'invoice_payload' => $payload,
    'currency' => 'XTR',
    'total_amount' => 250,
    'from' => (object) ['id' => 123456],
];
expect_payment_route(
    wallet_stars_validate_precheckout($preCheckout),
    'Stars pre-checkout accepts only matching XTR amount and payer'
);
$wrongAmount = clone $preCheckout;
$wrongAmount->total_amount = 249;
expect_payment_route(
    !wallet_stars_validate_precheckout($wrongAmount),
    'Stars pre-checkout rejects amount mismatches'
);
$wrongPayer = clone $preCheckout;
$wrongPayer->from = (object) ['id' => 999];
expect_payment_route(
    !wallet_stars_validate_precheckout($wrongPayer),
    'Stars pre-checkout rejects payer mismatches'
);

$successfulPayment = (object) [
    'invoice_payload' => $payload,
    'currency' => 'XTR',
    'total_amount' => 250,
    'telegram_payment_charge_id' => 'telegram-charge-unique-1',
];
$verifiedPayment = wallet_stars_validate_successful_payment($successfulPayment, 123456);
expect_payment_route(
    is_array($verifiedPayment) && $verifiedPayment['charge_id'] === 'telegram-charge-unique-1',
    'successful Stars payment requires a valid Telegram charge ID'
);
expect_payment_route(
    wallet_stars_validate_successful_payment($successfulPayment, 999) === null,
    'successful Stars payment cannot credit a different user'
);
$wrongCurrencyPayment = clone $successfulPayment;
$wrongCurrencyPayment->currency = 'USD';
expect_payment_route(
    wallet_stars_validate_successful_payment($wrongCurrencyPayment, 123456) === null,
    'successful Stars payment rejects non-XTR currency'
);

expect_payment_route(
    str_contains($walletSource, "'text' => '⭐ شحن عبر نجوم Telegram'"),
    'Telegram Stars is offered inside the dollar recharge methods'
);
expect_payment_route(
    str_contains($walletSource, "'text' => 'Bybit'") && str_contains($walletSource, "'text' => 'Binance Pay'"),
    'Bybit and Binance Pay are available in the dollar recharge methods'
);
$walletHomeStart = strpos($walletSource, 'function wallet_show_home');
$walletHomeEnd = strpos($walletSource, 'function wallet_public_payment_text', $walletHomeStart ?: 0);
$walletHomeSource = ($walletHomeStart !== false && $walletHomeEnd !== false)
    ? substr($walletSource, $walletHomeStart, $walletHomeEnd - $walletHomeStart)
    : '';
expect_payment_route(
    $walletHomeSource !== '' && !str_contains($walletHomeSource, 'stars_payment_btn'),
    'Stars payment is no longer a separate wallet-home action'
);

$botSource = file_get_contents(dirname(__DIR__) . '/Khadamti.php');
expect_payment_route(is_string($botSource), 'bot source is readable for account layout regression');
expect_payment_route(
    str_contains($botSource, "['text'=>\"💰 المحفظة\",'callback_data'=>\"w|history\"]"),
    'account management wallet button opens the wallet ledger'
);
expect_payment_route(
    !str_contains($botSource, '💵 محفظة الدولار'),
    'the duplicate dollar-wallet menu button is removed'
);
expect_payment_route(
    str_contains($botSource, '<blockquote>👤 <b>معلومات الحساب</b>'),
    'welcome account details are displayed as a quote block'
);
expect_payment_route(
    str_contains($botSource, '⏳ معانا من $joinedDate'),
    'account page includes the saved join date'
);
$storeSource = file_get_contents(dirname(__DIR__) . '/store.php');
expect_payment_route(
    is_string($storeSource) && !str_contains($storeSource, 'تُحدَّث حالات الطلبات تلقائيًا من المزود عند فتح هذه الصفحة.'),
    'automatic provider status refresh notice is removed'
);

echo "OK: {$checks} payment routing checks passed.\n";
