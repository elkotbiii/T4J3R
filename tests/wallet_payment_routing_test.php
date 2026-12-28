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

wallet_show_ccp_support(123456);
$calls = $GLOBALS['wallet_test_bot_calls'];
expect_payment_route(count($calls) === 1, 'support selection sends one response');
[$method, $payload] = $calls[0];
expect_payment_route($method === 'sendMessage', 'support selection sends a Telegram message');
expect_payment_route(str_contains((string) ($payload['text'] ?? ''), 'CCP / BaridiMob'), 'support message identifies the manual payment methods');
expect_payment_route(!preg_match('/chargily|شارجيلي/iu', (string) ($payload['text'] ?? '')), 'support message does not expose provider branding');
$keyboard = json_decode((string) ($payload['reply_markup'] ?? ''), true);
expect_payment_route(
    (string) ($keyboard['inline_keyboard'][0][0]['url'] ?? '') === 'https://t.me/T4J_3R',
    'support button opens the specified admin Telegram account'
);
expect_payment_route(
    str_contains((string) ($payload['text'] ?? ''), 'لن يتم إنشاء رابط دفع إلكتروني لهذه الطريقة'),
    'CCP and BaridiMob are explicitly support-only'
);

echo "OK: {$checks} payment routing checks passed.\\n";
