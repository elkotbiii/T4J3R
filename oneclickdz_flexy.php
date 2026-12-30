<?php
/**
 * OneClickDZ Flexy integration primitives.
 * No supplier request is made unless an API key is configured.
 */

const ONECLICKDZ_BASE_URL = 'https://api.oneclickdz.com/v3';
const ONECLICKDZ_DZD_PER_USD = 250;

function oneclickdz_mobile_operator(string $phone): ?string
{
    $digits = preg_replace('/\\D+/', '', $phone);
    if (!is_string($digits) || !preg_match('/^0[567][0-9]{8}$/', $digits)) return null;
    return match (substr($digits, 0, 2)) {
        '07' => 'DJEZZY',
        '05' => 'OOREDOO',
        '06' => 'MOBILIS',
        default => null,
    };
}

function oneclickdz_normalize_mobile(string $phone): ?string
{
    $digits = preg_replace('/\\D+/', '', $phone);
    if (!is_string($digits) || !preg_match('/^0[567][0-9]{8}$/', $digits)) return null;
    return $digits;
}

/** Parse a DZD amount with up to two decimal places into integer centimes. */
function oneclickdz_parse_dzd_centimes(string $amount): int
{
    $value = trim($amount);
    if (!preg_match('/^(?:0|[1-9][0-9]*)(?:\\.[0-9]{1,2})?$/', $value)) {
        throw new InvalidArgumentException('مبلغ الدينار غير صالح.');
    }
    [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '0');
    $wholeValue = (int) $whole;
    $fractionValue = (int) str_pad($fraction, 2, '0');
    if ($wholeValue > intdiv(PHP_INT_MAX - $fractionValue, 100)) {
        throw new InvalidArgumentException('مبلغ الدينار أكبر من الحد المسموح.');
    }
    $centimes = ($wholeValue * 100) + $fractionValue;
    if ($centimes <= 0) throw new InvalidArgumentException('المبلغ يجب أن يكون أكبر من صفر.');
    return $centimes;
}

/** Convert DZD centimes to USD cents using the agreed 250 DZD/USD rate. */
function oneclickdz_dzd_centimes_to_usd_cents(int $dzdCentimes): int
{
    if ($dzdCentimes <= 0) throw new InvalidArgumentException('مبلغ الدينار غير صالح.');
    return intdiv($dzdCentimes + ONECLICKDZ_DZD_PER_USD - 1, ONECLICKDZ_DZD_PER_USD);
}

/** Convenience conversion for whole-DZD amounts. */
function oneclickdz_dzd_to_usd_cents(int $dzd): int
{
    if ($dzd <= 0 || $dzd > intdiv(PHP_INT_MAX, 100)) {
        throw new InvalidArgumentException('مبلغ الدينار غير صالح.');
    }
    return oneclickdz_dzd_centimes_to_usd_cents($dzd * 100);
}

function oneclickdz_apply_markup_cents(int $baseCents, string $mode = 'none', int $value = 0): int
{
    if ($baseCents < 0 || $value < 0) throw new InvalidArgumentException('قيمة التسعير غير صالحة.');
    if ($baseCents === 0) return 0;
    if ($mode === 'fixed') {
        if ($baseCents > PHP_INT_MAX - $value) throw new InvalidArgumentException('السعر أكبر من الحد المسموح.');
        return $baseCents + $value;
    }
    if ($mode === 'percent') {
        if ($value > 500 || $baseCents > intdiv(PHP_INT_MAX - 9999, max(1, $value))) {
            throw new InvalidArgumentException('نسبة هامش الربح أو السعر غير صالحة.');
        }
        return $baseCents + intdiv(($baseCents * $value) + 9999, 10000);
    }
    if ($mode === 'none') return $baseCents;
    throw new InvalidArgumentException('نمط هامش الربح غير معروف.');
}

function oneclickdz_api_key(): string
{
    return defined('ONECLICKDZ_API_KEY') ? trim((string) ONECLICKDZ_API_KEY) : '';
}

/** Normalize the documented v3 success/error envelope without losing trace IDs. */
function oneclickdz_normalize_api_response(array $decoded, int $httpStatus): array
{
    $requestId = isset($decoded['requestId']) && is_string($decoded['requestId'])
        ? $decoded['requestId'] : null;
    if ($httpStatus < 200 || $httpStatus >= 300 || ($decoded['success'] ?? false) !== true) {
        $error = is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
        return [
            'ok' => false,
            'http_status' => $httpStatus,
            'error_code' => isset($error['code']) ? (string) $error['code'] : 'SUPPLIER_ERROR',
            'error' => isset($error['message']) ? (string) $error['message'] : 'Supplier request failed',
            'details' => is_array($error['details'] ?? null) ? $error['details'] : [],
            'request_id' => $requestId,
        ];
    }
    return [
        'ok' => true,
        'http_status' => $httpStatus,
        'data' => is_array($decoded['data'] ?? null) ? $decoded['data'] : [],
        'request_id' => $requestId,
    ];
}

/** Return SANDBOX or PRODUCTION only after validating the key with the provider. */
function oneclickdz_api_environment(): ?string
{
    $result = oneclickdz_api_request('GET', '/validate');
    if (empty($result['ok'])) return null;
    $type = strtoupper((string) ($result['data']['apiKey']['type'] ?? ''));
    return in_array($type, ['SANDBOX', 'PRODUCTION'], true) ? $type : null;
}

/** Keep only billers explicitly marked ACTIVE by the supplier. */
function oneclickdz_active_bill_partners(array $partners): array
{
    $active = [];
    foreach ($partners as $name => $details) {
        if (!is_string($name) || !is_array($details)) continue;
        if (strtoupper((string) ($details['status'] ?? '')) === 'ACTIVE') {
            $active[] = $name;
        }
    }
    return $active;
}

/** Read-only catalog helpers. All lists are sourced from the supplier response. */
function oneclickdz_mobile_plans(): array
{
    return oneclickdz_api_request('GET', '/mobile/plans');
}

function oneclickdz_internet_products(string $type): array
{
    $type = strtoupper(trim($type));
    if (!in_array($type, ['ADSL', '4G'], true)) {
        throw new InvalidArgumentException('نوع الإنترنت غير صالح.');
    }
    $result = oneclickdz_api_request('GET', '/internet/products?type=' . $type);
    if (empty($result['ok'])) return $result;
    $products = $result['data']['products'] ?? [];
    if (!is_array($products)) return ['ok' => false, 'configured' => true, 'error' => 'Invalid internet product list'];
    $result['data']['products'] = array_values(array_filter($products, static function ($product): bool {
        return is_array($product) && ($product['available'] ?? false) === true
            && is_numeric($product['value'] ?? null) && is_numeric($product['cost'] ?? null);
    }));
    return $result;
}

function oneclickdz_internet_check_number(string $type, string $number): array
{
    $type = strtoupper(trim($type));
    $number = trim($number);
    if (!in_array($type, ['ADSL', '4G'], true)) throw new InvalidArgumentException('نوع الإنترنت غير صالح.');
    $valid = $type === 'ADSL'
        ? (bool) preg_match('/^0[0-9]{8}$/', $number)
        : (bool) preg_match('/^213[0-9]{9}$/', $number);
    if (!$valid) return ['ok' => false, 'configured' => true, 'error_code' => 'ERR_PHONE', 'error' => 'Invalid internet account number'];
    return oneclickdz_api_request('GET', '/internet/check-number?type=' . $type . '&number=' . rawurlencode($number));
}

function oneclickdz_gift_catalog(): array
{
    return oneclickdz_api_request('GET', '/gift-cards/catalog');
}

function oneclickdz_gift_check_product(string $productId): array
{
    if ($productId === '' || !preg_match('/^[a-zA-Z0-9_-]{1,100}$/', $productId)) {
        throw new InvalidArgumentException('معرّف بطاقة الهدية غير صالح.');
    }
    return oneclickdz_api_request('GET', '/gift-cards/checkProduct/' . rawurlencode($productId));
}

/** Exact account fields documented for each bill partner. */
function oneclickdz_bill_partner_fields(string $partner): array
{
    return match ($partner) {
        'ADE' => ['electronic_payment_key'],
        'SONELGAZ' => ['invoice_number', 'amount_without_stamp', 'ebb_key'],
        'SEAAL' => ['code_client', 'code_contrat'],
        'AADL' => ['codeloc'],
        'SEOR' => ['contrat', 'facture'],
        'SEACO' => ['client', 'facture'],
        'Algérie Télécom' => ['phone_number'],
        default => throw new InvalidArgumentException('شركة الفاتورة غير مدعومة.'),
    };
}

/** Accept the documented partner map whether the API wraps it in data.partners or returns it directly. */
function oneclickdz_bill_partners_from_response(array $data): array
{
    $partners = $data['partners'] ?? $data;
    return is_array($partners) ? $partners : [];
}

/** QR capability is deliberately limited to the providers shown with QR in the supplied app flow. */
function oneclickdz_bill_qr_supported(string $partner): bool
{
    return in_array($partner, ['SONELGAZ', 'SEAAL', 'ADE'], true);
}

/** Customer-facing manual form schema; API account keys remain provider-documented. */
function oneclickdz_bill_input_schema(string $partner): array
{
    return match ($partner) {
        'SONELGAZ' => [
            ['key' => 'invoice_number', 'label' => 'رقم الفاتورة', 'type' => 'text'],
            ['key' => 'amount_without_stamp', 'label' => 'المبلغ بدون طابع', 'type' => 'money'],
            ['key' => 'ebb_key', 'label' => 'مفتاح EBB', 'type' => 'text'],
        ],
        'SEAAL' => [
            ['key' => 'code_client', 'label' => 'رمز الزبون', 'type' => 'text'],
            ['key' => 'code_contrat', 'label' => 'رمز العقد', 'type' => 'text'],
        ],
        'ADE' => [
            ['key' => 'electronic_payment_key', 'label' => 'رمز الدفع الإلكتروني EPK', 'type' => 'epk'],
        ],
        'SEOR' => [
            ['key' => 'contrat', 'label' => 'رقم العقد', 'type' => 'text'],
            ['key' => 'facture', 'label' => 'رقم الفاتورة', 'type' => 'text'],
        ],
        'SEACO' => [
            ['key' => 'client', 'label' => 'رمز الزبون', 'type' => 'text'],
            ['key' => 'facture', 'label' => 'رقم الفاتورة', 'type' => 'text'],
        ],
        'AADL' => [
            ['key' => 'codeloc', 'label' => 'رمز المستأجر / السكن', 'type' => 'text'],
        ],
        'Algérie Télécom' => [
            ['key' => 'phone_number', 'label' => 'رقم الهاتف الثابت', 'type' => 'phone'],
        ],
        default => throw new InvalidArgumentException('شركة الفاتورة غير مدعومة.'),
    };
}

/** Normalize the five ADE EPK groups without changing their alphanumeric content. */
function oneclickdz_ade_epk_normalize(string $epk): ?string
{
    $normalized = strtoupper((string) preg_replace('/[\\s-]+/u', '', trim($epk)));
    return preg_match('/^[A-Z0-9]{25}$/', $normalized) ? $normalized : null;
}

function oneclickdz_bill_account_is_valid(string $partner, array $account): bool
{
    $fields = oneclickdz_bill_partner_fields($partner);
    foreach ($fields as $field) {
        if (!isset($account[$field]) || !is_scalar($account[$field]) || trim((string) $account[$field]) === '') return false;
    }
    if ($partner === 'Algérie Télécom' && !preg_match('/^0[234][0-9]{7}$/', (string) $account['phone_number'])) return false;
    if ($partner === 'ADE' && oneclickdz_ade_epk_normalize((string) $account['electronic_payment_key']) === null) return false;
    if ($partner === 'SEAAL' && (!preg_match('/^[A-Za-z0-9]{2,6}$/', (string) $account['code_client'])
        || !preg_match('/^[0-9]{2,10}$/', (string) $account['code_contrat']))) return false;
    if ($partner === 'AADL' && !preg_match('/^[0-9]{6,20}$/', (string) $account['codeloc'])) return false;
    if ($partner === 'SEOR' && (!preg_match('/^[0-9]{1,6}$/', preg_replace('/\\s+/', '', (string) $account['contrat']))
        || !preg_match('/^[A-Za-z0-9]{18}$/', preg_replace('/\\s+/', '', (string) $account['facture'])))) return false;
    if ($partner === 'SEACO' && (!preg_match('/^[0-9]{7}$/', preg_replace('/\\s+/', '', (string) $account['client']))
        || !preg_match('/^[0-9]{13}$/', preg_replace('/\\s+/', '', (string) $account['facture'])))) return false;
    if ($partner === 'SONELGAZ') {
        $amount = (string) $account['amount_without_stamp'];
        if (!preg_match('/^(?:0|[1-9][0-9]*)(?:\\.[0-9]{1,2})?$/', $amount) || preg_replace('/[.0]/', '', $amount) === '') return false;
    }
    return true;
}

/** Convert a provider DZD amount to integer centimes without binary-float arithmetic. */
function oneclickdz_bill_amount_centimes($amount): int
{
    if (!is_numeric($amount) || (float) $amount < 0) {
        throw new InvalidArgumentException('مبلغ الفاتورة أو الرسوم غير صالح.');
    }
    $decimal = number_format((float) $amount, 2, '.', '');
    return oneclickdz_parse_dzd_centimes($decimal);
}

function oneclickdz_bill_margin_centimes(): int
{
    $raw = defined('ONECLICKDZ_BILL_MARGIN_DZD') ? trim((string) ONECLICKDZ_BILL_MARGIN_DZD) : '50';
    if ($raw === '0' || $raw === '0.0' || $raw === '0.00') return 0;
    return oneclickdz_parse_dzd_centimes($raw);
}

/** Convert flat customer input to the exact nested API account shape. */
function oneclickdz_bill_account_payload(string $partner, array $account): array
{
    if (!oneclickdz_bill_account_is_valid($partner, $account)) {
        throw new InvalidArgumentException('بيانات حساب الفاتورة غير صالحة.');
    }
    return match ($partner) {
        'ADE' => ['electronic_payment_key' => oneclickdz_ade_epk_normalize((string) $account['electronic_payment_key'])],
        'Algérie Télécom' => ['phone_number' => (string) $account['phone_number']],
        'SONELGAZ' => ['sonelgaz' => [
            'invoice_number' => (string) $account['invoice_number'],
            'amount_without_stamp' => (string) $account['amount_without_stamp'],
            'ebb_key' => (string) $account['ebb_key'],
        ]],
        'SEAAL' => ['seaal' => ['code_client' => (string) $account['code_client'], 'code_contrat' => (string) $account['code_contrat']]],
        'AADL' => ['aadl' => ['codeloc' => (string) $account['codeloc']]],
        'SEOR' => ['seor' => ['contrat' => preg_replace('/\\s+/', '', (string) $account['contrat']), 'facture' => preg_replace('/\\s+/', '', (string) $account['facture'])]],
        'SEACO' => ['seaco' => ['client' => preg_replace('/\\s+/', '', (string) $account['client']), 'facture' => preg_replace('/\\s+/', '', (string) $account['facture'])]],
        default => throw new InvalidArgumentException('شركة الفاتورة غير مدعومة.'),
    };
}

function oneclickdz_bill_discover(string $partner, array $account, string $reference): array
{
    if (!preg_match('/^[A-Z0-9-]{8,100}$/', $reference)) throw new InvalidArgumentException('مرجع الاستعلام غير صالح.');
    return oneclickdz_api_request('POST', '/bills/discover', [
        'partner' => $partner,
        'account' => oneclickdz_bill_account_payload($partner, $account),
        'ref' => $reference,
    ]);
}

function oneclickdz_bill_transaction(string $transactionId): array
{
    if (!preg_match('/^[a-f0-9]{24}$/i', $transactionId)) throw new InvalidArgumentException('معرّف معاملة الفاتورة غير صالح.');
    return oneclickdz_api_request('GET', '/bills/transactions/' . strtolower($transactionId));
}

function oneclickdz_bill_pay(string $transactionId, string $billId, string $reference): array
{
    if (!preg_match('/^[a-f0-9]{24}$/i', $transactionId)
        || $billId === '' || strlen($billId) > 100
        || !preg_match('/^[A-Z0-9-]{8,100}$/', $reference)) {
        throw new InvalidArgumentException('بيانات تأكيد الفاتورة غير صالحة.');
    }
    return oneclickdz_api_request('POST', '/bills/pay', [
        'transactionId' => strtolower($transactionId),
        'billId' => $billId,
        'ref' => $reference,
    ]);
}

/** Return a safe, integer-centime quote from one supplier bill. */
function oneclickdz_bill_quote(array $bill): array
{
    $billId = (string) ($bill['billId'] ?? '');
    if ($billId === '' || strlen($billId) > 100 || !is_numeric($bill['amount'] ?? null) || !is_numeric($bill['fee'] ?? null)) {
        throw new InvalidArgumentException('لم يرسل المزوّد تفاصيل فاتورة صالحة.');
    }
    $amount = oneclickdz_bill_amount_centimes($bill['amount']);
    $providerFee = oneclickdz_bill_amount_centimes($bill['fee']);
    if ($amount <= 0) throw new InvalidArgumentException('قيمة الفاتورة يجب أن تكون أكبر من صفر.');
    $margin = oneclickdz_bill_margin_centimes();
    $serviceFee = $providerFee + $margin;
    $total = $amount + $serviceFee;
    return [
        'bill_id' => $billId,
        'label' => mb_substr(trim((string) ($bill['label'] ?? 'الفاتورة')), 0, 100, 'UTF-8'),
        'period' => mb_substr(trim((string) ($bill['period'] ?? '')), 0, 40, 'UTF-8'),
        'amount_centimes' => $amount,
        'provider_fee_centimes' => $providerFee,
        'store_margin_centimes' => $margin,
        'service_fee_centimes' => $serviceFee,
        'total_centimes' => $total,
        'wallet_usd_cents' => oneclickdz_dzd_centimes_to_usd_cents($total),
    ];
}

function oneclickdz_new_reference(string $prefix = 'CR7'): string
{
    if (!preg_match('/^[A-Z0-9]{2,8}$/', $prefix)) throw new InvalidArgumentException('بادئة المرجع غير صالحة.');
    return $prefix . '-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(8));
}

/**
 * Customer-owned order ledger for tracking/history. It intentionally stores
 * no gift-card codes, serials, API keys, or full bill credentials.
 */
function oneclickdz_orders_bootstrap(mysqli $db): void
{
    $sql = "CREATE TABLE IF NOT EXISTS oneclickdz_orders (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        service VARCHAR(16) NOT NULL,
        reference VARCHAR(80) NOT NULL,
        provider_order_id VARCHAR(120) NULL,
        status VARCHAR(24) NOT NULL,
        amount_dzd_centimes BIGINT UNSIGNED NULL,
        amount_usd_cents BIGINT UNSIGNED NULL,
        destination_label VARCHAR(80) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY oneclickdz_reference_unique (reference),
        KEY oneclickdz_user_service_created (user_id, service, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (!$db->query($sql)) throw new RuntimeException('تعذر تجهيز سجل عمليات فليكسي.');
    $billSql = "CREATE TABLE IF NOT EXISTS oneclickdz_bill_quotes (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        partner VARCHAR(40) NOT NULL,
        transaction_id CHAR(24) NOT NULL,
        discovery_ref VARCHAR(100) NOT NULL,
        bill_id VARCHAR(100) NOT NULL,
        amount_dzd_centimes BIGINT UNSIGNED NOT NULL,
        provider_fee_centimes BIGINT UNSIGNED NOT NULL,
        store_margin_centimes BIGINT UNSIGNED NOT NULL,
        service_fee_centimes BIGINT UNSIGNED NOT NULL,
        total_dzd_centimes BIGINT UNSIGNED NOT NULL,
        wallet_usd_cents BIGINT UNSIGNED NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'QUOTED',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        confirmed_at TIMESTAMP NULL DEFAULT NULL,
        UNIQUE KEY oneclickdz_bill_quote_unique (transaction_id, bill_id),
        KEY oneclickdz_bill_quote_user (user_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (!$db->query($billSql)) throw new RuntimeException('تعذر تجهيز سجل تسعير الفواتير.');
}

/** Persist the internal fee split only after the customer confirms the quote. */
function oneclickdz_bill_quote_record(mysqli $db, int $userId, string $partner, string $transactionId, string $discoveryRef, array $quote): void
{
    if ($userId <= 0 || !in_array($partner, ['ADE', 'SONELGAZ', 'SEAAL', 'AADL', 'SEOR', 'SEACO', 'Algérie Télécom'], true)
        || !preg_match('/^[a-f0-9]{24}$/i', $transactionId)
        || !preg_match('/^[A-Z0-9-]{8,100}$/', $discoveryRef)) {
        throw new InvalidArgumentException('بيانات سجل تسعير الفاتورة غير صالحة.');
    }
    foreach (['bill_id', 'amount_centimes', 'provider_fee_centimes', 'store_margin_centimes', 'service_fee_centimes', 'total_centimes', 'wallet_usd_cents'] as $key) {
        if (!array_key_exists($key, $quote) || !is_int($quote[$key]) && !is_string($quote[$key])) {
            throw new InvalidArgumentException('تفاصيل التسعير غير مكتملة.');
        }
    }
    $stmt = $db->prepare("INSERT INTO oneclickdz_bill_quotes
        (user_id, partner, transaction_id, discovery_ref, bill_id, amount_dzd_centimes,
         provider_fee_centimes, store_margin_centimes, service_fee_centimes, total_dzd_centimes, wallet_usd_cents, status)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'CONFIRMED')
        ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)");
    if (!$stmt) throw new RuntimeException('تعذر تسجيل عرض سعر الفاتورة.');
    $amount = (string) $quote['amount_centimes'];
    $providerFee = (string) $quote['provider_fee_centimes'];
    $margin = (string) $quote['store_margin_centimes'];
    $serviceFee = (string) $quote['service_fee_centimes'];
    $total = (string) $quote['total_centimes'];
    $walletUsd = (string) $quote['wallet_usd_cents'];
    $stmt->bind_param('issssssssss', $userId, $partner, $transactionId, $discoveryRef, $quote['bill_id'], $amount, $providerFee, $margin, $serviceFee, $total, $walletUsd);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('تعذر حفظ سجل تسعير الفاتورة.');
    }
    $stmt->close();

    $verify = $db->prepare("SELECT user_id, partner, amount_dzd_centimes, provider_fee_centimes, store_margin_centimes,
        service_fee_centimes, total_dzd_centimes, wallet_usd_cents
        FROM oneclickdz_bill_quotes WHERE transaction_id=? AND bill_id=? LIMIT 1");
    if (!$verify) throw new RuntimeException('تعذر التحقق من سجل التسعير.');
    $verify->bind_param('ss', $transactionId, $quote['bill_id']);
    if (!$verify->execute()) { $verify->close(); throw new RuntimeException('تعذر التحقق من سجل التسعير.'); }
    $saved = $verify->get_result()->fetch_assoc();
    $verify->close();
    $expected = [
        'user_id' => $userId, 'partner' => $partner, 'amount_dzd_centimes' => (int) $quote['amount_centimes'],
        'provider_fee_centimes' => (int) $quote['provider_fee_centimes'], 'store_margin_centimes' => (int) $quote['store_margin_centimes'],
        'service_fee_centimes' => (int) $quote['service_fee_centimes'], 'total_dzd_centimes' => (int) $quote['total_centimes'],
        'wallet_usd_cents' => (int) $quote['wallet_usd_cents'],
    ];
    foreach ($expected as $key => $value) {
        if (!isset($saved[$key]) || (string) $saved[$key] !== (string) $value) {
            throw new RuntimeException('تعارض سجل تسعير فاتورة مكرر.');
        }
    }
    if (!$db->query("UPDATE oneclickdz_bill_quotes SET status='CONFIRMED', confirmed_at=COALESCE(confirmed_at, CURRENT_TIMESTAMP)
        WHERE transaction_id='" . $db->real_escape_string($transactionId) . "' AND bill_id='" . $db->real_escape_string((string) $quote['bill_id']) . "'")) {
        throw new RuntimeException('تعذر تأكيد سجل تسعير الفاتورة.');
    }
}

function oneclickdz_order_record(
    mysqli $db,
    int $userId,
    string $service,
    string $reference,
    ?string $providerOrderId,
    string $status,
    ?int $amountDzdCentimes,
    ?int $amountUsdCents,
    ?string $destinationLabel
): void {
    if ($userId <= 0 || !in_array($service, ['mobile', 'internet', 'gift', 'bill'], true)
        || !preg_match('/^[A-Z0-9-]{8,80}$/', $reference)
        || !in_array($status, ['PENDING', 'PROCESSING', 'READY', 'SUCCESS', 'FULFILLED', 'PARTIALLY_FILLED', 'FAILED', 'REFUNDED', 'UNKNOWN'], true)) {
        throw new InvalidArgumentException('بيانات سجل العملية غير صالحة.');
    }
    $stmt = $db->prepare("INSERT INTO oneclickdz_orders
        (user_id, service, reference, provider_order_id, status, amount_dzd_centimes, amount_usd_cents, destination_label)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    if (!$stmt) throw new RuntimeException('تعذر تسجيل العملية.');
    $stmt->bind_param('issssiis', $userId, $service, $reference, $providerOrderId, $status, $amountDzdCentimes, $amountUsdCents, $destinationLabel);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('تعذر تسجيل العملية أو أن المرجع مستخدم مسبقًا.');
    }
    $stmt->close();
}

function oneclickdz_order_update_status(mysqli $db, int $userId, string $reference, string $status, ?string $providerOrderId = null): bool
{
    if (!in_array($status, ['PENDING', 'PROCESSING', 'READY', 'SUCCESS', 'FULFILLED', 'PARTIALLY_FILLED', 'FAILED', 'REFUNDED', 'UNKNOWN'], true)) {
        throw new InvalidArgumentException('حالة العملية غير صالحة.');
    }
    $stmt = $db->prepare("UPDATE oneclickdz_orders SET status=?, provider_order_id=COALESCE(?, provider_order_id)
        WHERE user_id=? AND reference=?");
    if (!$stmt) throw new RuntimeException('تعذر تحديث حالة العملية.');
    $stmt->bind_param('ssis', $status, $providerOrderId, $userId, $reference);
    $ok = $stmt->execute() && $stmt->affected_rows >= 0;
    $stmt->close();
    return $ok;
}

function oneclickdz_order_find(mysqli $db, int $userId, string $reference): ?array
{
    $stmt = $db->prepare("SELECT service, reference, provider_order_id, status, amount_dzd_centimes,
        amount_usd_cents, destination_label, created_at, updated_at
        FROM oneclickdz_orders WHERE user_id=? AND reference=? LIMIT 1");
    if (!$stmt) throw new RuntimeException('تعذر البحث عن العملية.');
    $stmt->bind_param('is', $userId, $reference);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('تعذر البحث عن العملية.');
    }
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

function oneclickdz_format_dzd_centimes(int $centimes): string
{
    $sign = $centimes < 0 ? '-' : '';
    $absolute = abs($centimes);
    return $sign . number_format(intdiv($absolute, 100), 0, '.', ',')
        . '.' . str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT) . ' دج';
}

function oneclickdz_order_history(mysqli $db, int $userId, string $service, int $limit = 10): array
{
    if ($userId <= 0 || !in_array($service, ['mobile', 'internet', 'gift', 'bill'], true)) {
        throw new InvalidArgumentException('طلب سجل العمليات غير صالح.');
    }
    $limit = max(1, min(20, $limit));
    $stmt = $db->prepare("SELECT service, reference, status, amount_dzd_centimes, amount_usd_cents,
        destination_label, created_at FROM oneclickdz_orders
        WHERE user_id=? AND service=? ORDER BY id DESC LIMIT ?");
    if (!$stmt) throw new RuntimeException('تعذر قراءة سجل العمليات.');
    $stmt->bind_param('isi', $userId, $service, $limit);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('تعذر قراءة سجل العمليات.');
    }
    $result = $stmt->get_result();
    $rows = [];
    while ($row = $result->fetch_assoc()) $rows[] = $row;
    $stmt->close();
    return $rows;
}

/**
 * Make a bounded API request. Missing credentials fail closed and never trigger
 * a network request. The caller must interpret supplier states explicitly.
 */
function oneclickdz_api_request(string $method, string $path, ?array $payload = null): array
{
    $key = oneclickdz_api_key();
    if ($key === '') {
        return ['ok' => false, 'configured' => false, 'error' => 'API key is not configured'];
    }
    $method = strtoupper($method);
    if (!preg_match('#^/[a-zA-Z0-9/_?=&.-]*$#', $path)
        || !in_array($method, ['GET', 'POST'], true)) {
        throw new InvalidArgumentException('OneClickDZ request is invalid.');
    }
    if ($path !== '/validate') {
        $validation = oneclickdz_api_request('GET', '/validate');
        $actualEnvironment = strtoupper((string) ($validation['data']['apiKey']['type'] ?? ''));
        $expectedEnvironment = defined('ONECLICKDZ_EXPECT_ENV')
            ? strtoupper(trim((string) ONECLICKDZ_EXPECT_ENV)) : 'SANDBOX';
        if (empty($validation['ok']) || !in_array($expectedEnvironment, ['SANDBOX', 'PRODUCTION'], true)
            || $actualEnvironment !== $expectedEnvironment) {
            return ['ok' => false, 'configured' => true, 'error' => 'API key environment does not match the configured environment'];
        }
    }
    if ($method === 'POST' && $path !== '/bills/discover' && (!defined('ONECLICKDZ_ORDERS_ENABLED') || (string) ONECLICKDZ_ORDERS_ENABLED !== '1')) {
        return ['ok' => false, 'configured' => true, 'orders_enabled' => false, 'error' => 'Supplier orders are disabled'];
    }
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'configured' => true, 'error' => 'cURL is unavailable'];
    }
    $url = ONECLICKDZ_BASE_URL . $path;
    $ch = curl_init($url);
    if ($ch === false) return ['ok' => false, 'configured' => true, 'error' => 'Transport initialization failed'];
    $headers = ['X-Access-Token: ' . $key, 'Accept: application/json'];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_NOSIGNAL => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
    ];
    if ($payload !== null) {
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            curl_close($ch);
            return ['ok' => false, 'configured' => true, 'error' => 'Invalid JSON payload'];
        }
        $options[CURLOPT_POSTFIELDS] = $encoded;
        $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
    }
    curl_setopt_array($ch, $options);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $transportError = $body === false ? curl_error($ch) : '';
    curl_close($ch);
    if (!is_string($body)) {
        error_log('OneClickDZ transport failure: ' . substr((string) $transportError, 0, 180));
        return ['ok' => false, 'configured' => true, 'error' => 'Supplier connection failed'];
    }
    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        error_log('OneClickDZ returned non-JSON response; HTTP ' . $status);
        return ['ok' => false, 'configured' => true, 'http_status' => $status, 'error' => 'Invalid supplier response'];
    }
    $normalized = oneclickdz_normalize_api_response($decoded, $status);
    if (empty($normalized['ok'])) {
        error_log('OneClickDZ API error ' . (string) ($normalized['error_code'] ?? 'UNKNOWN')
            . ($normalized['request_id'] ? ' request=' . $normalized['request_id'] : ''));
    }
    return ['configured' => true] + $normalized;
}
