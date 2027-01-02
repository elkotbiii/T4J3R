<?php
require_once __DIR__ . '/../wallet.php';
require_once __DIR__ . '/../wallet_codes_referrals.php';

// Telegram Stars conversion must match the agreed 150 XTR = $1 wallet rate.
if (wallet_stars_to_usd_cents(150) !== 100
    || wallet_stars_to_usd_cents(225) !== 150
    || wallet_stars_to_usd_cents(300) !== 200) {
    throw new RuntimeException('Telegram Stars must credit exactly 100 USD cents per 150 XTR.');
}
$starsPayload = 'stars_payment|150|930001|' . str_repeat('a', 32);
if ((wallet_stars_parse_payload($starsPayload)['stars'] ?? 0) !== 150) {
    throw new RuntimeException('A 150-XTR invoice payload was rejected.');
}
$tooSmallStarsRejected = false;
try {
    wallet_stars_to_usd_cents(149);
} catch (InvalidArgumentException $e) {
    $tooSmallStarsRejected = true;
}
if (!$tooSmallStarsRejected) {
    throw new RuntimeException('A Stars payment below the 150-XTR minimum was accepted.');
}

// Validate Telegram's pre-checkout and successful-payment payloads before touching the wallet.
$preCheckout = (object) [
    'invoice_payload' => $starsPayload,
    'currency' => 'XTR',
    'total_amount' => 150,
    'from' => (object) ['id' => 930001],
];
if (!wallet_stars_validate_precheckout($preCheckout)) {
    throw new RuntimeException('A matching 150-XTR pre-checkout query was rejected.');
}
$preCheckout->total_amount = 149;
if (wallet_stars_validate_precheckout($preCheckout)) {
    throw new RuntimeException('A mismatched Stars pre-checkout amount was accepted.');
}
$successfulPayment = (object) [
    'invoice_payload' => $starsPayload,
    'currency' => 'XTR',
    'total_amount' => 150,
    'telegram_payment_charge_id' => 'TEST_STARS_CHARGE_930001',
];
if (wallet_stars_validate_successful_payment($successfulPayment, 930001) === null
    || wallet_stars_validate_successful_payment($successfulPayment, 930002) !== null) {
    throw new RuntimeException('Telegram Stars payer/charge validation failed.');
}

$host = getenv('WALLET_TEST_DB_HOST') ?: '127.0.0.1';
$user = getenv('WALLET_TEST_DB_USER') ?: 'root';
$pass = getenv('WALLET_TEST_DB_PASSWORD') ?: '';
$name = getenv('WALLET_TEST_DB_NAME') ?: 'kilwa_wallet_test';
$port = (int) (getenv('WALLET_TEST_DB_PORT') ?: 3306);
if ($name !== 'kilwa_wallet_test' || !in_array($host, ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('Recharge/referral tests require the disposable local CI database.');
}
$db = new mysqli($host, $user, $pass, $name, $port);
$db->set_charset('utf8mb4');
wallet_bootstrap($db);
wallet_codes_referrals_bootstrap($db);

// Exercise the real ledger path twice with the same Telegram charge ID.
$starsBuyerId = 930003;
$starsChargeId = 'TEST_STARS_CHARGE_930003';
$starsPayment = (object) [
    'invoice_payload' => 'stars_payment|150|' . $starsBuyerId . '|' . str_repeat('b', 32),
    'currency' => 'XTR',
    'total_amount' => 150,
    'telegram_payment_charge_id' => $starsChargeId,
];
$starsFirst = wallet_credit_telegram_stars_payment($db, $starsPayment, $starsBuyerId);
$starsSecond = wallet_credit_telegram_stars_payment($db, $starsPayment, $starsBuyerId);
if (empty($starsFirst['ok']) || !empty($starsFirst['duplicate'])
    || empty($starsSecond['duplicate'])
    || (int) $starsFirst['usd_cents'] !== 100
    || wallet_balance($db, $starsBuyerId) !== 100) {
    throw new RuntimeException('Telegram Stars payment was not credited exactly once.');
}


$adminId = 930000;
$buyerId = 930001;
$referrerId = 930002;
$orderId = 93000001;
$code = '';
try {
    $code = wallet_recharge_code_create($db, 550, $adminId);
    $redeemed = wallet_recharge_code_redeem($db, $buyerId, $code);
    if ((int) $redeemed['amount_cents'] !== 550 || wallet_balance($db, $buyerId) !== 550) {
        throw new RuntimeException('One-time recharge code did not credit the exact USD cents.');
    }
    $secondUseRejected = false;
    try {
        wallet_recharge_code_redeem($db, $referrerId, $code);
    } catch (DomainException $e) {
        $secondUseRejected = true;
    }
    if (!$secondUseRejected || wallet_balance($db, $referrerId) !== 0) {
        throw new RuntimeException('A redeemed recharge code was accepted more than once.');
    }

    $referralCode = wallet_referral_code($db, $referrerId);
    if (wallet_referral_resolve_code($db, $referralCode) !== $referrerId) {
        throw new RuntimeException('Referral deep-link code did not resolve to its owner.');
    }
    if (!wallet_referral_set_attribution($db, $buyerId, $referrerId)
        || wallet_referral_set_attribution($db, $buyerId, $adminId)) {
        throw new RuntimeException('Referral attribution was not limited to the first inviter.');
    }
    $commission = wallet_referral_award_for_order($db, $buyerId, $orderId, 1000);
    $duplicate = wallet_referral_award_for_order($db, $buyerId, $orderId, 1000);
    $stats = wallet_referral_stats($db, $referrerId);
    if (empty($commission['credited']) || empty($duplicate['duplicate'])
        || (int) $commission['commission_cents'] !== 30
        || wallet_balance($db, $referrerId) !== 30
        || (int) $stats['invited'] !== 1 || (int) $stats['earned_cents'] !== 30) {
        throw new RuntimeException('Referral commission was not credited exactly once at 3%.');
    }
    echo "PASS: one-time USD recharge code and idempotent 3% referral commission.\n";
} finally {
    $db->rollback();
    $stmt = $db->prepare('DELETE FROM wallet_recharge_codes WHERE created_by=?');
    $stmt->bind_param('i', $adminId); $stmt->execute(); $stmt->close();
    $stmt = $db->prepare('DELETE FROM wallet_referral_commissions WHERE order_id=?');
    $stmt->bind_param('i', $orderId); $stmt->execute(); $stmt->close();
    $stmt = $db->prepare('DELETE FROM wallet_referrals WHERE user_id=?');
    $stmt->bind_param('i', $buyerId); $stmt->execute(); $stmt->close();
    $stmt = $db->prepare('DELETE FROM wallet_referral_profiles WHERE user_id=?');
    $stmt->bind_param('i', $referrerId); $stmt->execute(); $stmt->close();
    $starsDeposit = $db->prepare("SELECT id FROM wallet_deposits WHERE payment_method='telegram_stars' AND payment_reference=? LIMIT 1");
    $starsDeposit->bind_param('s', $starsChargeId); $starsDeposit->execute();
    $starsDepositId = (int) (($starsDeposit->get_result()->fetch_assoc()['id'] ?? 0)); $starsDeposit->close();
    if ($starsDepositId > 0) {
        $starsLedgerKey = 'deposit:' . $starsDepositId;
        $stmt = $db->prepare('DELETE FROM wallet_ledger WHERE idempotency_key=?');
        $stmt->bind_param('s', $starsLedgerKey); $stmt->execute(); $stmt->close();
        $stmt = $db->prepare('DELETE FROM wallet_deposits WHERE id=?');
        $stmt->bind_param('i', $starsDepositId); $stmt->execute(); $stmt->close();
    }
    $db->query("DELETE FROM wallet_ledger WHERE user_id IN (930000,930001,930002,930003)");
    $db->query("DELETE FROM wallet_accounts WHERE user_id IN (930000,930001,930002,930003)");
    $db->close();
}
