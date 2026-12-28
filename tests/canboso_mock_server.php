<?php
header('Content-Type: application/json; charset=utf-8');
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (str_ends_with($path, '/products') && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    echo json_encode([
        'success' => true,
        'received_key' => (string) ($_GET['key'] ?? ''),
        'products' => [[
            'productId' => 'mock-sub-001',
            'name' => 'Mock Digital Subscription',
            'description' => 'Offline test product',
            'price' => ['amount' => '2.50', 'currency' => 'USD', 'text' => '$2.50'],
            'availability' => ['available' => 5, 'sold' => 0],
            'purchaseRequirements' => [
                'customerEmail' => true,
                'slotMonths' => true,
                'quantityFixed' => 1,
                'allowedMonths' => [1, 3, 6],
            ],
        ]],
    ], JSON_UNESCAPED_UNICODE);
    return;
}
if (str_ends_with($path, '/purchase') && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $body = json_decode((string) file_get_contents('php://input'), true) ?: [];
    echo json_encode([
        'success' => true,
        'data' => [
            'order' => ['orderCode' => 'MOCK-CB-001', 'status' => 'completed'],
            'payment' => ['amount' => 2.50, 'currency' => 'USD'],
            'delivery' => ['accounts' => [[
                'user' => 'demo@example.test',
                'password' => 'test-password-only',
                'expiryText' => '30 days',
            ]]],
            'received' => [
                'key' => (string) ($body['key'] ?? ''),
                'product_id' => (string) ($body['product_id'] ?? ''),
                'quantity' => (int) ($body['quantity'] ?? 1),
                'customer_email' => (string) ($body['customer_email'] ?? ''),
                'slot_months' => (int) ($body['slot_months'] ?? 0),
                'customer_accounts' => is_array($body['customer_accounts'] ?? null) ? $body['customer_accounts'] : [],
                'idempotency' => (string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''),
            ],
        ],
    ], JSON_UNESCAPED_UNICODE);
    return;
}
if (str_ends_with($path, '/balance') && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    echo json_encode(['success' => true, 'balance' => 25.50, 'walletCurrency' => 'USD', 'balanceText' => '$25.50']);
    return;
}
if (str_ends_with($path, '/orders') && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $orderCode = trim((string) ($_GET['orderCode'] ?? ''));
    echo json_encode([
        'success' => true,
        'orders' => $orderCode !== '' ? [['orderCode' => $orderCode, 'status' => 'processing', 'quantity' => 1]] : [],
        'received_order_code' => $orderCode,
    ]);
    return;
}
http_response_code(404);
echo json_encode(['success' => false, 'message' => 'mock endpoint not found']);
