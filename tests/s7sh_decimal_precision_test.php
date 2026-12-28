<?php
// Pure regression tests for S7SH provider prices with up to 10 decimal places.
require_once __DIR__ . '/../store.php';

$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $checks++;
};

$fourChat = store_usd_decimal_to_units_10dp('0.0002617055');
$fourFun = store_usd_decimal_to_units_10dp('0.0000740485');
$ahlan = store_usd_decimal_to_units_10dp('0.0004358615');

$check($fourChat === 2617055, '4CHAT 10-decimal unit price is parsed exactly');
$check($fourFun === 740485, '4Fun 10-decimal unit price is parsed exactly');
$check($ahlan === 4358615, 'Ahlan 10-decimal unit price is parsed exactly');

$check(store_usd_unit_units_10dp_to_cents($fourChat, 5000) === 131, '4CHAT minimum quantity rounds total cost up to $1.31');
$check(store_usd_unit_units_10dp_to_cents($fourFun, 10000) === 75, '4Fun minimum quantity rounds total cost up to $0.75');
$check(store_usd_unit_units_10dp_to_cents($ahlan, 2500) === 109, 'Ahlan minimum quantity rounds total cost up to $1.09');

$check(store_usd_units_10dp_to_cents(store_usd_decimal_to_units_10dp('1.2500000000')) === 125, 'ordinary package prices retain cent conversion');
$check(store_usd_decimal_to_units_10dp('0') === 0, 'zero price remains zero');
$check(store_usd_decimal_to_units_10dp('0.00000000001') === 0, 'more than 10 fractional digits are rejected');
$check(store_usd_decimal_to_units_10dp('-0.01') === 0, 'negative provider prices are rejected');
$check(store_usd_unit_units_10dp_to_cents(0, 5000) === 0, 'zero unit price cannot create a positive cost');

$supportNames = [
    'AFK Arena', 'TikTok', 'Qodar', 'Art of Conquest', 'Doomsday',
    'Clash of Clans', 'Clash Royale', 'Palmon', 'Rise of Kingdoms',
    'Zooba', 'Warpath',
];
foreach ($supportNames as $name) {
    $check(store_s7sh_support_only($name), "{$name} is routed to manual support");
}
$check(!store_s7sh_support_only('Blood Strike'), 'Blood Strike remains an automatic catalog service');
$check(!store_s7sh_support_only('Arza Live'), 'Arza Live is not classified as support-only');
$check(store_s7sh_is_arza_live('Arza Live'), 'Arza Live is recognized for unavailable-state tracking');
$check(store_service_status_label(['availability_status' => 'unavailable']) === '🔴 غير متاحة', 'unavailable services receive the red status label');
$check(store_service_status_style(['availability_status' => 'unavailable']) === 'danger', 'unavailable services receive the red Telegram button style');
$check(store_service_status_label(['availability_status' => 'available']) === '🟢 متاحة', 'available automatic services receive the green status label');
$check(store_service_status_style(['availability_status' => 'available']) === 'success', 'available services receive the green Telegram button style');
$check(store_service_status_label(['availability_status' => 'available', 'fulfillment_mode' => 'support']) === '📩 عبر الدعم', 'support-only services are visibly distinguished');

echo "OK: {$checks} S7SH decimal and support-mode checks passed.\n";
