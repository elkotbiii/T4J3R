<?php
// Local-only fake Chargily API used by the automatic-credit integration test.
header('Content-Type: application/json; charset=utf-8');
$path = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
$id = basename($path);
$amount = $id === 'ci-checkout-mismatch' ? 501 : 500;
$orderId = $id === 'ci-checkout-mismatch'
    ? 'KILWA-910052-abcdef123456'
    : 'KILWA-910051-abcdef123456';
echo json_encode([
    'id' => $id,
    'status' => 'paid',
    'amount' => $amount,
    'currency' => 'DZD',
    'paid_at' => '2026-12-28T12:00:00Z',
    'metadata' => ['order_id' => $orderId],
], JSON_UNESCAPED_SLASHES);
