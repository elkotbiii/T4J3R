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

echo "OK: {$checks} S7SH decimal precision checks passed.\n";
