<?php
require_once __DIR__ . '/../webhook_security.php';

$passed = 0;
$check = static function (bool $condition, string $label) use (&$passed): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $passed++;
};

$validSecret = str_repeat('A9_z-', 7);
$check(webhook_secret_is_valid($validSecret), 'accept strong URL-safe webhook secret');
$check(!webhook_secret_is_valid(''), 'reject empty webhook secret');
$check(!webhook_secret_is_valid(str_repeat('a', 31)), 'reject webhook secret shorter than 32 chars');
$check(!webhook_secret_is_valid(str_repeat('a', 257)), 'reject webhook secret longer than 256 chars');
$check(!webhook_secret_is_valid(str_repeat('a', 31) . '!'), 'reject unsupported webhook secret characters');
$check(webhook_secret_matches($validSecret, $validSecret), 'accept exact Telegram webhook secret');
$check(!webhook_secret_matches($validSecret, $validSecret . 'x'), 'reject mismatched Telegram webhook secret');
$check(!webhook_secret_matches('', $validSecret), 'reject comparison with invalid configured secret');
$check(webhook_decode_update('{"update_id":123,"message":{"text":"hi"}}') instanceof stdClass,
    'decode a valid Telegram update object');
$check(webhook_decode_update('') === null, 'reject empty update body');
$check(webhook_decode_update('{broken') === null, 'reject malformed JSON update');
$check(webhook_decode_update('[]') === null, 'reject JSON arrays as Telegram updates');
$check(webhook_decode_update('null') === null, 'reject JSON null as Telegram update');
$check(webhook_decode_update('"text"') === null, 'reject JSON scalar as Telegram update');

foreach (['confirm_buy|1|2', 'buy_product|1|2', 'YESS|abc', 'getv|channel', 'joins|1', 'skip_channel|channel', 'hdiaa', 'coins'] as $callback) {
    $check(legacy_point_callback_is_blocked($callback), 'block retired points callback: ' . $callback);
}
foreach (['service', 'w|home', 'st|categories'] as $callback) {
    $check(!legacy_point_callback_is_blocked($callback), 'keep active USD callback: ' . $callback);
}
foreach (['coins', 'coins2', 'hdia', 'hdiMk', 'transer', 'PROG'] as $mode) {
    $check(legacy_point_mode_is_blocked($mode), 'block retired points text mode: ' . $mode);
}
$check(!legacy_point_mode_is_blocked('wallet_deposit_amount'), 'do not block USD wallet text mode');

echo "Webhook security tests passed: {$passed}\n";
