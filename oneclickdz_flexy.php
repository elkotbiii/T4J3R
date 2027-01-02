<?php
/**
 * OneClickDZ Flexy integration primitives.
 * No supplier request is made unless an API key is configured.
 */

const ONECLICKDZ_BASE_URL = 'https://api.oneclickdz.com/v3';
const ONECLICKDZ_DZD_PER_USD = 250;

/** Decode one QR code from a locally stored image using the zbarimg binary. */
function oneclickdz_qr_decode_file(string $path): ?string
{
    if (!function_exists('proc_open') || !is_file($path) || is_link($path)) return null;
    $size = @filesize($path);
    if ($size === false || $size < 1 || $size > 10 * 1024 * 1024) return null;
    $image = @getimagesize($path);
    if (!is_array($image) || !in_array((int) ($image[2] ?? 0), [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
        || (int) ($image[0] ?? 0) < 1 || (int) ($image[1] ?? 0) < 1
        || (int) $image[0] * (int) $image[1] > 20000000) return null;

    // SONELGAZ documents may use Data Matrix, which zbar does not decode.
    // ZXingReader supports both QR Code and Data Matrix; keep zbar as a QR fallback.
    $decoders = [];
    $zxing = trim((string) @shell_exec('command -v ZXingReader 2>/dev/null'));
    if ($zxing !== '' && is_executable($zxing)) $decoders[] = [$zxing, 'zxing'];
    $zbar = trim((string) @shell_exec('command -v zbarimg 2>/dev/null'));
    if ($zbar !== '' && is_executable($zbar)) $decoders[] = [$zbar, 'zbar'];

    foreach ($decoders as [$binary, $kind]) {
        // -bytes emits decoded symbol bytes only, without a filename/format wrapper.
        $command = $kind === 'zxing'
            ? [$binary, '-single', '-bytes', $path]
            : [$binary, '--quiet', '--raw', $path];
        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) continue;
        fclose($pipes[0]);
        stream_set_timeout($pipes[1], 5);
        stream_set_timeout($pipes[2], 5);
        $output = stream_get_contents($pipes[1], 8192);
        fclose($pipes[1]);
        stream_get_contents($pipes[2], 1024);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0 || !is_string($output)) continue;

        $payload = $kind === 'zxing' ? $output : trim($output);
        if ($payload === '' || strlen($payload) > 4096 || preg_match('/[\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F]/', $payload)) continue;
        return $payload;
    }
    return null;
}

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
        if ($value > 5000 || $baseCents > intdiv(PHP_INT_MAX - 9999, max(1, $value))) {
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

/** Keep only enabled dynamic plans matching the selected Algerian operator and recharge class. */
function oneclickdz_mobile_dynamic_plans(array $data, string $operator, string $kind): array
{
    $operator = strtoupper(trim($operator));
    $kind = strtoupper(trim($kind));
    if (!in_array($operator, ['DJEZZY', 'OOREDOO', 'MOBILIS'], true)
        || !in_array($kind, ['REGULAR', 'INVOICE'], true)) {
        throw new InvalidArgumentException('نوع تعبئة الهاتف غير صالح.');
    }
    $operatorNames = [
        'DJEZZY' => ['DJEZZY'],
        'OOREDOO' => ['OOREDOO'],
        'MOBILIS' => ['MOBILIS'],
    ];
    $prefix = $kind === 'REGULAR' ? 'PREPAID_' : 'FACTURE_';
    $plans = $data['dynamicPlans'] ?? [];
    if (!is_array($plans)) return [];
    $filtered = [];
    foreach ($plans as $plan) {
        if (!is_array($plan)) continue;
        $code = strtoupper(trim((string) ($plan['code'] ?? $plan['plan_code'] ?? '')));
        $planOperator = strtoupper(trim((string) ($plan['operator'] ?? '')));
        $enabled = $plan['isEnabled'] ?? $plan['enabled'] ?? false;
        if (!in_array($enabled, [true, 1, '1', 'true', 'TRUE'], true)
            || !str_starts_with($code, $prefix)
            || !preg_match('/^[A-Z0-9_-]{3,80}$/', $code)
            || !in_array($planOperator, $operatorNames[$operator], true)
            || !is_numeric($plan['cost'] ?? null) || (float) $plan['cost'] <= 0
            || !is_numeric($plan['min_amount'] ?? null) || !is_numeric($plan['max_amount'] ?? null)) {
            continue;
        }
        $minimum = (int) $plan['min_amount'];
        $maximum = (int) $plan['max_amount'];
        if ($minimum < 1 || $maximum < $minimum || $maximum > 1000000) continue;
        $filtered[] = [
            'code' => $code,
            'name' => mb_substr(trim((string) ($plan['name'] ?? $code)), 0, 80, 'UTF-8'),
            'operator' => $operator,
            'cost' => (string) $plan['cost'],
            'min_amount' => $minimum,
            'max_amount' => $maximum,
        ];
    }
    return $filtered;
}

/** Customer pays the advertised face value; supplier discount is the store margin. */
function oneclickdz_mobile_customer_price_dzd(int $amount, $cost): int
{
    $costText = trim((string) $cost);
    if ($amount < 1 || $amount > 1000000
        || !preg_match('/^(?:0|[1-9][0-9]?)(?:\\.[0-9]{1,6})?$/', $costText)) {
        throw new InvalidArgumentException('قيمة تعبئة الهاتف غير صالحة.');
    }
    [$whole, $fraction] = array_pad(explode('.', $costText, 2), 2, '0');
    $costMicros = ((int) $whole * 1000000) + (int) str_pad($fraction, 6, '0');
    if ($costMicros <= 0 || $costMicros > 10000000) {
        throw new InvalidArgumentException('معامل تكلفة شحن الهاتف غير صالح.');
    }
    $supplierCostDzd = intdiv(($amount * $costMicros) + 999999, 1000000);
    if ($supplierCostDzd > $amount) {
        throw new RuntimeException('تكلفة المزود أعلى من قيمة التعبئة المعروضة.');
    }
    return $amount;
}

/** Exact OneClickDZ v3 mobile send payload; amount is in DZD. */
function oneclickdz_mobile_send_payload(string $planCode, string $phone, int $amount, string $reference): array
{
    $phone = oneclickdz_normalize_mobile($phone) ?? '';
    $planCode = strtoupper(trim($planCode));
    if ($phone === '' || !preg_match('/^[A-Z0-9_-]{3,80}$/', $planCode)
        || $amount < 1 || $amount > 1000000
        || !preg_match('/^[A-Z0-9-]{8,100}$/', $reference)) {
        throw new InvalidArgumentException('بيانات شحن الهاتف غير صالحة.');
    }
    return ['plan_code' => $planCode, 'MSSIDN' => $phone, 'amount' => $amount, 'ref' => $reference];
}

function oneclickdz_mobile_send(string $planCode, string $phone, int $amount, string $reference): array
{
    return oneclickdz_api_request('POST', '/mobile/send',
        oneclickdz_mobile_send_payload($planCode, $phone, $amount, $reference));
}

function oneclickdz_mobile_check_by_ref(string $reference): array
{
    if (!preg_match('/^[A-Z0-9-]{8,100}$/', $reference)) {
        throw new InvalidArgumentException('مرجع شحن الهاتف غير صالح.');
    }
    return oneclickdz_api_request('GET', '/mobile/check-ref/' . rawurlencode($reference));
}

function oneclickdz_mobile_check_by_id(string $id): array
{
    if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/', $id)) {
        throw new InvalidArgumentException('معرّف شحن الهاتف غير صالح.');
    }
    return oneclickdz_api_request('GET', '/mobile/check-id/' . rawurlencode($id));
}

function oneclickdz_internet_products(string $type): array
{
    $type = strtoupper(trim($type));
    if (!in_array($type, ['ADSL', '4G'], true)) {
        throw new InvalidArgumentException('نوع الإنترنت غير صالح.');
    }
    $result = oneclickdz_api_request('GET', '/internet/products?type=' . $type);
    if (empty($result['ok'])) {
        error_log('OneClickDZ internet catalog diagnostic: type=' . $type
            . ' ok=0 http=' . (int) ($result['http_status'] ?? 0)
            . ' error_code=' . preg_replace('/[^A-Z0-9_-]/i', '', (string) ($result['error_code'] ?? 'UNKNOWN')));
        return $result;
    }
    $products = $result['data']['products'] ?? [];
    if (!is_array($products)) {
        error_log('OneClickDZ internet catalog diagnostic: type=' . $type . ' invalid_products_container=1');
        return ['ok' => false, 'configured' => true, 'error' => 'Invalid internet product list'];
    }
    $before = count($products);
    $availableTrue = 0;
    $availableTypes = [];
    $availableSamples = [];
    $validValue = 0;
    $validCost = 0;
    foreach ($products as $product) {
        if (!is_array($product)) continue;
        $availability = $product['available'] ?? null;
        if ($availability === true) $availableTrue++;
        $availabilityType = gettype($availability);
        $availableTypes[$availabilityType] = ($availableTypes[$availabilityType] ?? 0) + 1;
        if (count($availableSamples) < 4) {
            $sample = is_scalar($availability) || $availability === null ? (string) var_export($availability, true) : $availabilityType;
            $availableSamples[] = substr(preg_replace('/[^A-Za-z0-9_ -]/', '', $sample), 0, 24);
        }
        if (is_numeric($product['value'] ?? null) && (float) $product['value'] > 0) $validValue++;
        if (is_numeric($product['cost'] ?? null) && (float) $product['cost'] > 0) $validCost++;
    }
    $filtered = array_values(array_filter($products, static function ($product): bool {
        return is_array($product) && ($product['available'] ?? false) === true
            && is_numeric($product['value'] ?? null) && (int) $product['value'] > 0
            && is_numeric($product['cost'] ?? null) && (float) $product['cost'] > 0;
    }));
    error_log('OneClickDZ internet catalog diagnostic: type=' . $type
        . ' raw=' . $before . ' available_true=' . $availableTrue
        . ' available_types=' . json_encode($availableTypes)
        . ' available_samples=' . json_encode($availableSamples)
        . ' positive_value=' . $validValue . ' positive_cost=' . $validCost
        . ' kept=' . count($filtered));
    $result['data']['products'] = $filtered;
    return $result;
}

/** Sell ADSL/4G cards at their exact advertised face value, retaining supplier discount. */
function oneclickdz_internet_customer_price($cost, int $faceValue): int
{
    if (!is_numeric($cost) || (float) $cost <= 0 || (float) $cost > 100000000
        || $faceValue < 1 || $faceValue > 100000000) {
        throw new InvalidArgumentException('سعر بطاقة الإنترنت غير صالح.');
    }
    if ((float) $cost > $faceValue) {
        throw new RuntimeException('تكلفة المزود أعلى من سعر العرض.');
    }
    return $faceValue;
}

/** OneClickDZ v3 Internet send payload: type, number, value and unique ref. */
function oneclickdz_internet_send_payload(string $type, string $number, int $value, string $reference): array
{
    $type = strtoupper(trim($type));
    $number = trim($number);
    if (!in_array($type, ['ADSL', '4G'], true) || $value < 1
        || !preg_match('/^[A-Z0-9-]{8,100}$/', $reference)) {
        throw new InvalidArgumentException('بيانات شحن الإنترنت غير صالحة.');
    }
    $validNumber = $type === 'ADSL'
        ? (bool) preg_match('/^0[0-9]{8}$/', $number)
        : (bool) preg_match('/^213[0-9]{9}$/', $number);
    if (!$validNumber) throw new InvalidArgumentException('رقم خط الإنترنت غير صالح.');
    return ['type' => $type, 'number' => $number, 'value' => $value, 'ref' => $reference];
}

function oneclickdz_internet_send(string $type, string $number, int $value, string $reference): array
{
    return oneclickdz_api_request('POST', '/internet/send',
        oneclickdz_internet_send_payload($type, $number, $value, $reference));
}

function oneclickdz_internet_check_by_id(string $id): array
{
    if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/', $id)) throw new InvalidArgumentException('معرّف عملية الإنترنت غير صالح.');
    return oneclickdz_api_request('GET', '/internet/check-id/' . rawurlencode($id));
}

function oneclickdz_internet_check_by_ref(string $reference): array
{
    if (!preg_match('/^[A-Z0-9-]{8,100}$/', $reference)) throw new InvalidArgumentException('مرجع عملية الإنترنت غير صالح.');
    return oneclickdz_api_request('GET', '/internet/check-ref/' . rawurlencode($reference));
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

/**
 * Customer gift-card price in USD cents.
 * The default is supplier cost only; an admin-selected markup can be applied
 * explicitly later using mode=none|fixed|percent and value in USD cents or
 * basis points (100 = 1%) respectively.
 */
function oneclickdz_gift_customer_price_usd_cents($supplierPriceDzd, string $markupMode = 'none', int $markupValue = 0): int
{
    $supplierCentimes = oneclickdz_bill_amount_centimes($supplierPriceDzd);
    $baseUsdCents = oneclickdz_dzd_centimes_to_usd_cents($supplierCentimes);
    return oneclickdz_apply_markup_cents($baseUsdCents, $markupMode, $markupValue);
}

/** Convert administrator gift-card settings (fixed DZD or whole percent) to wallet cents. */
function oneclickdz_gift_markup_parameters(string $mode, int $value): array
{
    if ($value < 0) throw new InvalidArgumentException('قيمة هامش بطاقات الهدايا غير صالحة.');
    if ($mode === 'none') return ['mode' => 'none', 'value' => 0];
    if ($mode === 'fixed') {
        if ($value > 100000) throw new InvalidArgumentException('الهامش الثابت أكبر من الحد المسموح.');
        return ['mode' => 'fixed', 'value' => $value === 0 ? 0 : oneclickdz_dzd_to_usd_cents($value)];
    }
    if ($mode === 'percent') {
        if ($value < 1 || $value > 50) throw new InvalidArgumentException('النسبة يجب أن تكون بين 1 و50 بالمئة.');
        return ['mode' => 'percent', 'value' => $value * 100];
    }
    throw new InvalidArgumentException('نمط تسعير بطاقات الهدايا غير معروف.');
}

/** Read current gift-card markup settings from the existing settings table. */
function oneclickdz_gift_customer_price_from_db(mysqli $db, $supplierPriceDzd): int
{
    $stmt = $db->prepare("SELECT `key`, `value` FROM settings WHERE `key` IN ('gift_cards_markup_mode', 'gift_cards_markup_value')");
    if (!$stmt || !$stmt->execute()) {
        if ($stmt) $stmt->close();
        throw new RuntimeException('تعذر قراءة إعدادات تسعير بطاقات الهدايا.');
    }
    $settings = [];
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) $settings[(string) $row['key']] = (string) $row['value'];
    $stmt->close();
    $mode = $settings['gift_cards_markup_mode'] ?? 'none';
    $value = isset($settings['gift_cards_markup_value']) && ctype_digit($settings['gift_cards_markup_value'])
        ? (int) $settings['gift_cards_markup_value'] : 0;
    $parameters = oneclickdz_gift_markup_parameters($mode, $value);
    return oneclickdz_gift_customer_price_usd_cents($supplierPriceDzd, $parameters['mode'], $parameters['value']);
}

/** Validate the exact v3 gift-card order payload before any supplier call. */
function oneclickdz_gift_place_order_payload(string $productId, string $typeId, int $quantity): array
{
    if (!preg_match('/^[a-zA-Z0-9_-]{1,100}$/', $productId)
        || !preg_match('/^[a-zA-Z0-9_-]{1,100}$/', $typeId)
        || $quantity < 1 || $quantity > 50) {
        throw new InvalidArgumentException('بيانات طلب بطاقة الهدية غير صالحة.');
    }
    return ['productId' => $productId, 'typeId' => $typeId, 'quantity' => $quantity];
}

function oneclickdz_gift_place_order(string $productId, string $typeId, int $quantity): array
{
    return oneclickdz_api_request('POST', '/gift-cards/placeOrder',
        oneclickdz_gift_place_order_payload($productId, $typeId, $quantity));
}

/** Read the authenticated merchant balance in DZD centimes. */
function oneclickdz_account_balance_centimes(): array
{
    $result = oneclickdz_api_request('GET', '/account/balance');
    if (empty($result['ok'])) return $result;
    $data = $result['data'] ?? [];
    // The documented v3 balance payload may omit currency; when present, it must be DZD.
    $currency = strtoupper(trim((string) ($data['currency'] ?? '')));
    $balance = $data['balance'] ?? null;
    if (($currency !== '' && $currency !== 'DZD')
        || (!is_string($balance) && !is_int($balance) && !is_float($balance))
        || !preg_match('/^(?:0|[1-9][0-9]*)(?:\\.[0-9]{1,2})?$/', (string) $balance)) {
        return ['ok' => false, 'configured' => true, 'error_code' => 'INVALID_BALANCE_RESPONSE', 'error' => 'Invalid merchant balance response'];
    }
    $value = (string) $balance;
    [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '0');
    $wholeValue = (int) $whole;
    $fractionValue = (int) str_pad($fraction, 2, '0');
    if ($wholeValue > intdiv(PHP_INT_MAX - $fractionValue, 100)) {
        return ['ok' => false, 'configured' => true, 'error_code' => 'INVALID_BALANCE_RESPONSE', 'error' => 'Merchant balance is out of range'];
    }
    return ['ok' => true, 'balance_dzd_centimes' => ($wholeValue * 100) + $fractionValue,
        'request_id' => $result['request_id'] ?? null];
}

function oneclickdz_gift_check_order(string $orderId): array
{
    if (!preg_match('/^[a-zA-Z0-9_-]{1,120}$/', $orderId)) {
        throw new InvalidArgumentException('معرّف طلب بطاقة الهدية غير صالح.');
    }
    return oneclickdz_api_request('GET', '/gift-cards/checkOrder/' . rawurlencode($orderId));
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

/** Parse only the documented SEAAL QR URL shape into its two account identifiers. */
function oneclickdz_seaal_qr_parse(string $payload): ?array
{
    $parts = parse_url(trim($payload));
    if (!is_array($parts)
        || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
        || strtolower((string) ($parts['host'] ?? '')) !== 'fatourati.seaal.dz'
        || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) return null;
    $segments = array_values(array_filter(explode('/', trim((string) ($parts['path'] ?? ''), '/')), 'strlen'));
    if (count($segments) !== 2
        || !preg_match('/^[0-9]{2,10}$/', $segments[0])
        || !preg_match('/^[0-9]{2,10}$/', $segments[1])) return null;
    return ['code_client' => $segments[0], 'code_contrat' => $segments[1]];
}

/** Parse the observed SONELGAZ QR payload layout into the three OneClickDZ account fields.
 * Layout: invoice-reference-internal-reference-amount-EBP-EBB.
 * EBP is retained only as a format check; the API schema requires EBB.
 */
function oneclickdz_sonelgaz_qr_parse(string $payload): ?array
{
    $parts = explode('-', trim($payload));
    if (count($parts) !== 6
        || !preg_match('/^[0-9]{12}$/', $parts[0])
        || !preg_match('/^[A-Z0-9]{6,30}$/i', $parts[1])
        || !preg_match('/^[0-9]{6,30}$/', $parts[2])
        || !preg_match('/^(?:0|[1-9][0-9]*)(?:\\.[0-9]{1,2})?$/', $parts[3])
        || !preg_match('/^[0-9]{3}$/', $parts[4])
        || !preg_match('/^[0-9]{3}$/', $parts[5])) return null;
    try { oneclickdz_parse_dzd_centimes($parts[3]); }
    catch (Throwable $e) { return null; }
    return [
        'invoice_number' => $parts[0],
        'amount_without_stamp' => $parts[3],
        'ebb_key' => $parts[5],
        'ebp_key' => $parts[4],
    ];
}

/**
 * Sandbox bill discovery only produces realistic outcomes for documented test identifiers.
 * Any other SONELGAZ invoice is answered with a misleading default 500 DZD bill.
 */
function oneclickdz_sandbox_sonelgaz_invoice_is_test(string $invoiceNumber): bool
{
    static $testInvoices = ['9876543210', '4004004004', '6006006006', '0000000003'];
    return in_array(trim($invoiceNumber), $testInvoices, true);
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
        $invoiceNumber = trim((string) $account['invoice_number']);
        $amount = trim((string) $account['amount_without_stamp']);
        $ebbKey = trim((string) $account['ebb_key']);
        // Sandbox SONELGAZ identifiers use 10-digit invoice numbers and a 6-digit EBB;
        // production QR invoices commonly carry a 12-digit invoice number and 3-digit EBB.
        if (!preg_match('/^[0-9]{10,12}$/', $invoiceNumber)) return false;
        if (!preg_match('/^[0-9]{3,6}$/', $ebbKey)) return false;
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
    return $prefix . '-' . gmdate('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(8)));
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
        status VARCHAR(24) NOT NULL DEFAULT 'QUOTED',
        payment_ref VARCHAR(100) NULL,
        payment_started_at TIMESTAMP NULL DEFAULT NULL,
        settled_at TIMESTAMP NULL DEFAULT NULL,
        receipt_sent_at TIMESTAMP NULL DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        confirmed_at TIMESTAMP NULL DEFAULT NULL,
        UNIQUE KEY oneclickdz_bill_quote_unique (transaction_id, bill_id),
        KEY oneclickdz_bill_quote_user (user_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (!$db->query($billSql)) throw new RuntimeException('تعذر تجهيز سجل تسعير الفواتير.');
    $columnMigrations = [
        'status' => "ALTER TABLE oneclickdz_bill_quotes MODIFY status VARCHAR(24) NOT NULL DEFAULT 'QUOTED'",
        'payment_ref' => "ALTER TABLE oneclickdz_bill_quotes ADD COLUMN payment_ref VARCHAR(100) NULL",
        'payment_started_at' => "ALTER TABLE oneclickdz_bill_quotes ADD COLUMN payment_started_at TIMESTAMP NULL DEFAULT NULL",
        'settled_at' => "ALTER TABLE oneclickdz_bill_quotes ADD COLUMN settled_at TIMESTAMP NULL DEFAULT NULL",
        'receipt_sent_at' => "ALTER TABLE oneclickdz_bill_quotes ADD COLUMN receipt_sent_at TIMESTAMP NULL DEFAULT NULL",
    ];
    foreach ($columnMigrations as $column => $ddl) {
        $safeColumn = $db->real_escape_string($column);
        $exists = $db->query("SHOW COLUMNS FROM oneclickdz_bill_quotes LIKE '{$safeColumn}'");
        if (!$exists) throw new RuntimeException('تعذر فحص ترقية سجل الفواتير.');
        $columnInfo = $exists->fetch_assoc();
        $present = is_array($columnInfo);
        $currentType = strtolower((string) ($columnInfo['Type'] ?? ''));
        $exists->free();
        if (!$present && !$db->query($ddl)) throw new RuntimeException('تعذر ترقية سجل الفواتير.');
        if ($column === 'status' && $present && $currentType !== 'varchar(24)' && !$db->query($ddl)) {
            throw new RuntimeException('تعذر ترقية حالة سجل الفواتير.');
        }
    }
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
        WHERE user_id=" . (int) $userId . " AND transaction_id='" . $db->real_escape_string($transactionId) . "' AND bill_id='" . $db->real_escape_string((string) $quote['bill_id']) . "' AND status IN ('QUOTED','CONFIRMED')")) {
        throw new RuntimeException('تعذر تأكيد سجل تسعير الفاتورة.');
    }
}

/** Reserve the customer's wallet exactly once before the provider payment call. */
function oneclickdz_bill_payment_begin(mysqli $db, int $userId, string $transactionId, string $billId): array
{
    if ($userId <= 0 || !preg_match('/^[a-f0-9]{24}$/i', $transactionId) || $billId === '' || strlen($billId) > 100) {
        throw new InvalidArgumentException('بيانات دفع الفاتورة غير صالحة.');
    }
    $db->begin_transaction();
    try {
        $stmt = $db->prepare("SELECT status, payment_ref, wallet_usd_cents, total_dzd_centimes, partner FROM oneclickdz_bill_quotes
            WHERE user_id=? AND transaction_id=? AND bill_id=? LIMIT 1 FOR UPDATE");
        if (!$stmt) throw new RuntimeException('تعذر قراءة عرض سعر الفاتورة.');
        $stmt->bind_param('iss', $userId, $transactionId, $billId);
        if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر قراءة عرض سعر الفاتورة.'); }
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) throw new RuntimeException('عرض سعر الفاتورة غير موجود.');
        $status = strtoupper((string) $row['status']);
        if ($status !== 'CONFIRMED') {
            $db->commit();
            return ['started' => false, 'status' => $status, 'payment_ref' => (string) ($row['payment_ref'] ?? '')];
        }
        $amount = (int) $row['wallet_usd_cents'];
        if ($amount <= 0) throw new RuntimeException('قيمة خصم المحفظة غير صالحة.');
        $debitKey = 'ocdz-bill-debit:' . strtolower($transactionId) . ':' . substr(hash('sha256', $billId), 0, 20);
        $debit = wallet_apply_in_transaction($db, $userId, $amount, 'debit', $debitKey, 'oneclickdz_bill', $transactionId, 'Bill payment wallet reservation');
        $paymentRef = oneclickdz_new_reference('CR7PAY');
        $update = $db->prepare("UPDATE oneclickdz_bill_quotes SET status='PAYMENT_SUBMITTING', payment_ref=?, payment_started_at=CURRENT_TIMESTAMP
            WHERE user_id=? AND transaction_id=? AND bill_id=? AND status='CONFIRMED'");
        if (!$update) throw new RuntimeException('تعذر بدء عملية الدفع.');
        $update->bind_param('siss', $paymentRef, $userId, $transactionId, $billId);
        if (!$update->execute() || $update->affected_rows !== 1) {
            $update->close();
            throw new RuntimeException('تعذر تثبيت حجز مبلغ الفاتورة.');
        }
        $update->close();
        $service = 'bill';
        $orderStatus = 'PENDING';
        $dzdAmount = (int) $row['total_dzd_centimes'];
        $partner = (string) $row['partner'];
        $destination = $partner;
        $order = $db->prepare("INSERT INTO oneclickdz_orders
            (user_id, service, reference, provider_order_id, status, amount_dzd_centimes, amount_usd_cents, destination_label)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        if (!$order) throw new RuntimeException('تعذر إنشاء سجل عملية الفاتورة.');
        $providerId = $transactionId;
        $order->bind_param('isssssis', $userId, $service, $paymentRef, $providerId, $orderStatus, $dzdAmount, $amount, $destination);
        if (!$order->execute()) { $order->close(); throw new RuntimeException('تعذر حفظ سجل عملية الفاتورة.'); }
        $order->close();
        $db->commit();
        return ['started' => true, 'status' => 'PAYMENT_SUBMITTING', 'payment_ref' => $paymentRef,
            'wallet_balance_cents' => (int) $debit['balance_cents'], 'amount_cents' => $amount];
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

/** Persist provider state and refund only after a definitive FAILED/REFUNDED result. */
/** Normalize payment states conservatively: only explicit FAILED/REFUNDED can release reserved funds. */
function oneclickdz_bill_normalize_payment_status(string $providerStatus): string
{
    $status = strtoupper(trim($providerStatus));
    return in_array($status, ['SUCCESS', 'FAILED', 'REFUNDED', 'PROCESSING', 'PENDING', 'UNKNOWN'], true)
        ? $status
        : 'UNKNOWN';
}

function oneclickdz_bill_payment_settle(mysqli $db, int $userId, string $transactionId, string $billId, string $providerStatus): array
{
    $providerStatus = strtoupper($providerStatus);
    if (!in_array($providerStatus, ['PROCESSING', 'UNKNOWN', 'SUCCESS', 'FAILED', 'REFUNDED', 'READY', 'PENDING'], true)) {
        throw new InvalidArgumentException('حالة دفع الفاتورة غير معروفة.');
    }
    $db->begin_transaction();
    try {
        $stmt = $db->prepare("SELECT status, wallet_usd_cents, payment_ref FROM oneclickdz_bill_quotes
            WHERE user_id=? AND transaction_id=? AND bill_id=? LIMIT 1 FOR UPDATE");
        if (!$stmt) throw new RuntimeException('تعذر قراءة حالة دفع الفاتورة.');
        $stmt->bind_param('iss', $userId, $transactionId, $billId);
        if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر قراءة حالة دفع الفاتورة.'); }
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) throw new RuntimeException('عملية الفاتورة غير موجودة.');
        $current = strtoupper((string) $row['status']);
        if (in_array($current, ['SUCCESS', 'REFUNDED'], true)) {
            $db->commit();
            return ['status' => $current, 'duplicate' => true];
        }
        if (!in_array($current, ['PAYMENT_SUBMITTING', 'PROCESSING', 'UNKNOWN'], true)) {
            throw new RuntimeException('لا يوجد حجز محفظة مؤكد لهذه العملية؛ تم إيقاف التسوية.');
        }
        if (in_array($providerStatus, ['FAILED', 'REFUNDED'], true)) {
            $amount = (int) $row['wallet_usd_cents'];
            $refundKey = 'ocdz-bill-refund:' . strtolower($transactionId) . ':' . substr(hash('sha256', $billId), 0, 20);
            wallet_apply_in_transaction($db, $userId, $amount, 'refund', $refundKey, 'oneclickdz_bill', $transactionId, 'Bill payment provider refund');
            $newStatus = 'REFUNDED';
            $settled = true;
        } elseif ($providerStatus === 'SUCCESS') {
            $newStatus = 'SUCCESS';
            $settled = true;
        } else {
            $newStatus = $providerStatus === 'READY' || $providerStatus === 'PENDING' ? 'UNKNOWN' : $providerStatus;
            $settled = false;
        }
        $update = $db->prepare("UPDATE oneclickdz_bill_quotes SET status=?, settled_at=IF(?=1, COALESCE(settled_at,CURRENT_TIMESTAMP), settled_at)
            WHERE user_id=? AND transaction_id=? AND bill_id=?");
        if (!$update) throw new RuntimeException('تعذر تحديث حالة دفع الفاتورة.');
        $settledFlag = $settled ? 1 : 0;
        $update->bind_param('siiss', $newStatus, $settledFlag, $userId, $transactionId, $billId);
        if (!$update->execute()) { $update->close(); throw new RuntimeException('تعذر تحديث حالة دفع الفاتورة.'); }
        $update->close();
        $paymentRef = (string) ($row['payment_ref'] ?? '');
        if ($paymentRef !== '') {
            $orderStatus = $newStatus === 'SUCCESS' ? 'SUCCESS' : ($newStatus === 'REFUNDED' ? 'REFUNDED' : ($newStatus === 'UNKNOWN' ? 'UNKNOWN' : 'PROCESSING'));
            $orderUpdate = $db->prepare("UPDATE oneclickdz_orders SET status=? WHERE user_id=? AND reference=? AND service='bill'");
            if (!$orderUpdate) throw new RuntimeException('تعذر تحديث سجل عملية الفاتورة.');
            $orderUpdate->bind_param('sis', $orderStatus, $userId, $paymentRef);
            if (!$orderUpdate->execute()) { $orderUpdate->close(); throw new RuntimeException('تعذر تحديث سجل عملية الفاتورة.'); }
            $orderUpdate->close();
        }
        $db->commit();
        return ['status' => $newStatus, 'duplicate' => false];
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

function oneclickdz_bill_payment_get_record(mysqli $db, int $userId, string $transactionId, string $billId): ?array
{
    $stmt = $db->prepare("SELECT status, payment_ref, receipt_sent_at, wallet_usd_cents, total_dzd_centimes, partner
        FROM oneclickdz_bill_quotes WHERE user_id=? AND transaction_id=? AND bill_id=? LIMIT 1");
    if (!$stmt) throw new RuntimeException('تعذر قراءة سجل دفع الفاتورة.');
    $stmt->bind_param('iss', $userId, $transactionId, $billId);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر قراءة سجل دفع الفاتورة.'); }
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

/** Resolve a bill payment reference to its exact quote identifiers for safe status settlement. */
function oneclickdz_bill_payment_find_by_reference(mysqli $db, int $userId, string $paymentRef): ?array
{
    if ($userId <= 0 || !preg_match('/^[A-Z0-9-]{8,80}$/', $paymentRef)) return null;
    $stmt = $db->prepare("SELECT transaction_id, bill_id, status FROM oneclickdz_bill_quotes
        WHERE user_id=? AND payment_ref=? LIMIT 1");
    if (!$stmt) throw new RuntimeException('تعذر البحث عن عملية الفاتورة.');
    $stmt->bind_param('is', $userId, $paymentRef);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر البحث عن عملية الفاتورة.'); }
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

function oneclickdz_bill_payment_mark_receipt_sent(mysqli $db, int $userId, string $transactionId, string $billId): void
{
    $stmt = $db->prepare("UPDATE oneclickdz_bill_quotes SET receipt_sent_at=COALESCE(receipt_sent_at,CURRENT_TIMESTAMP)
        WHERE user_id=? AND transaction_id=? AND bill_id=? AND status='SUCCESS'");
    if (!$stmt) throw new RuntimeException('تعذر حفظ حالة إيصال الفاتورة.');
    $stmt->bind_param('iss', $userId, $transactionId, $billId);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('تعذر حفظ حالة إيصال الفاتورة.'); }
    $stmt->close();
}

function oneclickdz_bill_payment_receipt(string $transactionId): array
{
    $key = oneclickdz_api_key();
    if ($key === '' || !preg_match('/^[a-f0-9]{24}$/i', $transactionId)) {
        return ['ok' => false, 'error' => 'Receipt request is not configured'];
    }
    $environment = oneclickdz_api_environment();
    $expected = defined('ONECLICKDZ_EXPECT_ENV') ? strtoupper(trim((string) ONECLICKDZ_EXPECT_ENV)) : 'SANDBOX';
    if ($environment === null || $environment !== $expected) return ['ok' => false, 'error' => 'Environment mismatch'];
    $ch = curl_init(ONECLICKDZ_BASE_URL . '/bills/transactions/' . strtolower($transactionId) . '/receipt');
    if ($ch === false) return ['ok' => false, 'error' => 'Receipt transport unavailable'];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_NOSIGNAL => true,
        CURLOPT_HTTPHEADER => ['X-Access-Token: ' . $key, 'Accept: application/pdf,image/png,image/jpeg'],
    ]);
    $bytes = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $mime = strtolower(trim((string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE)));
    $error = curl_error($ch);
    curl_close($ch);
    if (!is_string($bytes) || $http !== 200 || strlen($bytes) < 16 || strlen($bytes) > 10 * 1024 * 1024
        || !in_array($mime, ['application/pdf', 'image/png', 'image/jpeg'], true)) {
        if ($error !== '') error_log('OneClickDZ receipt transport failed: ' . substr($error, 0, 160));
        return ['ok' => false, 'error' => 'Receipt unavailable'];
    }
    $extension = match ($mime) { 'application/pdf' => 'pdf', 'image/png' => 'png', default => 'jpg' };
    return ['ok' => true, 'bytes' => $bytes, 'mime' => $mime, 'filename' => 'CR7-bill-' . strtolower($transactionId) . '.' . $extension];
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
    if (!in_array($status, ['PENDING', 'HANDLING', 'QUEUED', 'PROCESSING', 'READY', 'SUCCESS', 'FULFILLED', 'PARTIALLY_FILLED', 'FAILED', 'REFUNDED', 'UNKNOWN', 'UNKNOWN_ERROR'], true)) {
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

/**
 * Apply a provider state and any wallet refund atomically.
 * Locking the order serializes duplicate/concurrent provider callbacks before
 * the wallet idempotency key is checked and the order status is changed.
 */
function oneclickdz_apply_order_provider_status(
    mysqli $db,
    int $userId,
    string $reference,
    string $service,
    string $providerStatus,
    ?string $providerOrderId,
    bool $allowRefundAfterFulfilled,
    bool $manageTransaction
): string {
    if ($userId <= 0 || !in_array($service, ['mobile', 'internet'], true)) {
        throw new InvalidArgumentException('بيانات تحديث عملية المزود غير صالحة.');
    }

    $status = strtoupper(trim($providerStatus));
    $allowed = $service === 'internet'
        ? ['PENDING', 'HANDLING', 'QUEUED', 'FULFILLED', 'REFUNDED', 'UNKNOWN_ERROR']
        : ['PENDING', 'HANDLING', 'FULFILLED', 'REFUNDED', 'UNKNOWN_ERROR'];
    if (!in_array($status, $allowed, true)) $status = 'UNKNOWN';

    // The caller declares transaction ownership explicitly. Webhook paths
    // already inside a transaction pass false; standalone paths own theirs.
    $ownsTransaction = $manageTransaction;
    if ($ownsTransaction) $db->begin_transaction();
    try {
        $stmt = $db->prepare("SELECT service, reference, provider_order_id, status, amount_usd_cents
            FROM oneclickdz_orders WHERE user_id=? AND reference=? LIMIT 1 FOR UPDATE");
        if (!$stmt) throw new RuntimeException('تعذر قفل عملية المزود للمراجعة.');
        $stmt->bind_param('is', $userId, $reference);
        if (!$stmt->execute()) {
            $stmt->close();
            throw new RuntimeException('تعذر قراءة عملية المزود.');
        }
        $order = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();

        if (!$order || (string) ($order['service'] ?? '') !== $service) {
            throw new RuntimeException($service === 'internet'
                ? 'عملية الإنترنت غير موجودة.'
                : 'عملية شحن الهاتف غير موجودة.');
        }

        $current = strtoupper((string) $order['status']);
        if ($current === 'REFUNDED'
            || ($current === 'FULFILLED' && (!$allowRefundAfterFulfilled || $status !== 'REFUNDED'))) {
            if ($ownsTransaction) $db->commit();
            return $current;
        }

        if ($status === 'REFUNDED') {
            $amount = (int) ($order['amount_usd_cents'] ?? 0);
            if ($amount > 0) {
                $prefix = $service === 'internet' ? 'ocdz-internet-refund:' : 'ocdz-mobile-refund:';
                $sourceType = $service === 'internet' ? 'oneclickdz_internet' : 'oneclickdz_mobile';
                $note = $service === 'internet'
                    ? 'Internet top-up provider refund'
                    : 'Mobile top-up provider refund';
                wallet_apply_in_transaction(
                    $db,
                    $userId,
                    $amount,
                    'refund',
                    $prefix . substr(hash('sha256', $reference), 0, 48),
                    $sourceType,
                    $reference,
                    $note
                );
            }
        }

        $update = $db->prepare("UPDATE oneclickdz_orders
            SET status=?, provider_order_id=COALESCE(?, provider_order_id)
            WHERE user_id=? AND reference=?");
        if (!$update) throw new RuntimeException('تعذر تجهيز تحديث حالة عملية المزود.');
        $resolvedProviderId = $providerOrderId ?? (isset($order['provider_order_id'])
            ? (string) $order['provider_order_id'] : null);
        $update->bind_param('ssis', $status, $resolvedProviderId, $userId, $reference);
        if (!$update->execute()) {
            $update->close();
            throw new RuntimeException('تعذر حفظ حالة عملية المزود.');
        }
        $update->close();

        if ($ownsTransaction) $db->commit();
        return $status;
    } catch (Throwable $e) {
        if ($ownsTransaction) $db->rollback();
        throw $e;
    }
}

/** Apply a definitive internet provider state; UNKNOWN_ERROR is not refundable until REFUNDED. */
function oneclickdz_internet_apply_status(mysqli $db, int $userId, string $reference, string $providerStatus, ?string $providerOrderId = null, bool $manageTransaction = true): string
{
    return oneclickdz_apply_order_provider_status(
        $db, $userId, $reference, 'internet', $providerStatus, $providerOrderId, true, $manageTransaction
    );
}

/** Apply a definitive mobile provider state; UNKNOWN_ERROR remains reserved until the provider resolves it. */
function oneclickdz_mobile_apply_status(mysqli $db, int $userId, string $reference, string $providerStatus, ?string $providerOrderId = null, bool $manageTransaction = true): string
{
    return oneclickdz_apply_order_provider_status(
        $db, $userId, $reference, 'mobile', $providerStatus, $providerOrderId, false, $manageTransaction
    );
}


/** Return a bounded supplier-provided Arabic explanation for a confirmed refund. */
function oneclickdz_mobile_refund_message(array $topup): string
{
    $message = $topup['refund_message'] ?? null;
    if (!is_string($message)) return 'لم تكتمل التعبئة وأعاد المزود المبلغ إلى محفظتك.';
    $message = trim(preg_replace('/[\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F\\x7F]/u', '', $message) ?? '');
    if ($message === '') return 'لم تكتمل التعبئة وأعاد المزود المبلغ إلى محفظتك.';
    return mb_substr($message, 0, 400, 'UTF-8');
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
