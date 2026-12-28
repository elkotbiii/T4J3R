<?php
require_once __DIR__ . '/../store_pricing.php';

$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $checks++;
};

$check(store_pricing_calculate_cents(1000, 'percent', 300) === 1030, '3 percent markup on $10.00');
$check(store_pricing_calculate_cents(250, 'fixed', 10) === 260, '$0.10 fixed markup on $2.50');
$check(store_pricing_calculate_cents(101, 'percent', 300) === 105, 'percentage markup rounds up to a cent');
$check(store_pricing_calculate_cents(0, 'fixed', 10) === 0, 'unknown provider cost never creates a sale price');
$check(store_pricing_calculate_cents(250, 'percent', 0) === 250, 'zero markup preserves provider cost');
$check(store_pricing_calculate_cents(1000, 'fixed', 10) === 1010, 'fixed markup applies once to provider cost');

$failed = false;
try {
    store_pricing_calculate_cents(100, 'unknown', 10);
} catch (InvalidArgumentException $e) {
    $failed = true;
}
$check($failed, 'unknown markup mode is rejected');

echo "OK: {$checks} USD pricing checks passed.\n";
