<?php
/**
 * Integer-only USD pricing rules shared by every official provider section.
 * Percentage values are basis points (3% = 300); fixed values are USD cents.
 */

function store_pricing_calculate_cents(int $providerCostCents, string $mode, int $value): int
{
    if ($providerCostCents <= 0) {
        return 0;
    }
    if ($value < 0) {
        throw new InvalidArgumentException('Invalid USD markup value.');
    }
    if ($mode === 'fixed') {
        if ($value > 100000000 || $providerCostCents > PHP_INT_MAX - $value) {
            throw new OverflowException('USD fixed markup overflow.');
        }
        return $providerCostCents + $value;
    }
    if ($mode !== 'percent' || $value > 100000) {
        throw new InvalidArgumentException('Invalid USD markup rule.');
    }
    $factor = 10000 + $value;
    if ($providerCostCents > intdiv(PHP_INT_MAX - 9999, $factor)) {
        throw new OverflowException('USD percentage markup overflow.');
    }
    $numerator = $providerCostCents * $factor;
    return max(1, intdiv($numerator + 9999, 10000));
}

function store_pricing_default_rule(mysqli $db): array
{
    // No inherited/global markup: each provider section gets its own admin rule.
    return ['mode' => 'percent', 'value' => 0];
}

function store_pricing_get_rule(mysqli $db, string $provider, int $categoryId): array
{
    $provider = strtolower(trim($provider));
    if (!preg_match('/^[a-z0-9_-]{1,20}$/', $provider) || $categoryId <= 0) {
        throw new InvalidArgumentException('Invalid provider pricing section.');
    }
    $row = store_one(
        $db,
        "SELECT markup_mode,markup_value FROM store_pricing_rules WHERE provider=? AND category_id=? LIMIT 1",
        'si',
        [$provider, $categoryId]
    );
    if (!$row) {
        return store_pricing_default_rule($db);
    }
    return ['mode' => (string) $row['markup_mode'], 'value' => (int) $row['markup_value']];
}

function store_pricing_save_rule(mysqli $db, string $provider, int $categoryId, string $mode, int $value): void
{
    $provider = strtolower(trim($provider));
    if (!preg_match('/^[a-z0-9_-]{1,20}$/', $provider) || $categoryId <= 0
        || !in_array($mode, ['percent', 'fixed'], true) || $value < 0
        || ($mode === 'percent' && $value > 100000)
        || ($mode === 'fixed' && $value > 100000000)) {
        throw new InvalidArgumentException('Invalid section pricing rule.');
    }
    store_q(
        $db,
        "INSERT INTO store_pricing_rules (provider,category_id,markup_mode,markup_value) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE markup_mode=VALUES(markup_mode),markup_value=VALUES(markup_value)",
        'sisi',
        [$provider, $categoryId, $mode, $value]
    );
}

function store_pricing_sale_cents(mysqli $db, string $provider, int $categoryId, int $providerCostCents, $overrideCents = null): int
{
    if ($overrideCents !== null && (int) $overrideCents > 0) {
        return (int) $overrideCents;
    }
    $rule = store_pricing_get_rule($db, $provider, $categoryId);
    return store_pricing_calculate_cents($providerCostCents, $rule['mode'], (int) $rule['value']);
}
