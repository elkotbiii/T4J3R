<?php
/**
 * Canboso Telegram Buyer API adapter.
 *
 * Customer funds remain in the local USD wallet. Canboso's supplier wallet is
 * independent and must be funded separately. Live purchasing is disabled unless
 * CANBOSO_LIVE=1 and a buyer key is configured.
 */

function canboso_env(string $name, string $default = ''): string
{
    if (defined($name)) {
        $value = constant($name);
        if (is_scalar($value) && (string) $value !== '') return (string) $value;
    }
    foreach ([$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)] as $value) {
        if ($value !== false && $value !== null && (string) $value !== '') return (string) $value;
    }
    return $default;
}

function canboso_is_configured(): bool
{
    return trim(canboso_env('CANBOSO_API_KEY')) !== '';
}

function canboso_live_enabled(): bool
{
    return canboso_is_configured() && canboso_env('CANBOSO_LIVE', '0') === '1';
}

function canboso_api_base(): string
{
    $base = rtrim(canboso_env('CANBOSO_API_BASE_URL', 'https://canboso.com/api/v2/telegram-buyer'), '/');
    return $base;
}

function canboso_rate_limit_headers(string $headers): array
{
    $result = [];
    $map = [
        'X-RateLimit-Scope' => 'scope',
        'X-RateLimit-Penalty-Level' => 'penalty_level',
        'X-RateLimit-Limit' => 'limit',
        'X-RateLimit-Remaining' => 'remaining',
        'X-RateLimit-Reset' => 'reset',
    ];
    foreach ($map as $header => $key) {
        if (preg_match_all('/^' . preg_quote($header, '/') . ':\\s*([^\\r\\n]+)/im', $headers, $matches) && !empty($matches[1])) {
            $value = trim((string) end($matches[1]));
            $result[$key] = in_array($key, ['scope'], true) ? $value : (ctype_digit($value) ? (int) $value : null);
        }
    }
    if (preg_match_all('/^Retry-After:\\s*(\\d+)/im', $headers, $retryMatches) && !empty($retryMatches[1])) {
        $result['retry_after'] = (int) end($retryMatches[1]);
    }
    return $result;
}

/**
 * Authentication can be selected to match the buyer-key setting shown in
 * Canboso Swagger. The default preserves the documented legacy buyer-key
 * contract: GET query key and POST JSON key. Never log URLs or request bodies.
 */
function canboso_response_error_message(array $response, string $fallback = 'تعذر الاتصال بـ Canboso.'): string
{
    $message = trim((string) ($response['error'] ?? $fallback));
    if ((int) ($response['status'] ?? 0) === 429) {
        $wait = max(1, (int) ($response['retry_after'] ?? $response['rate_limit']['retry_after'] ?? 12));
        $scope = trim((string) ($response['rate_limit']['scope'] ?? ''));
        $message .= ' انتظر ' . $wait . ' ثانية قبل إعادة الطلب.'
            . ($scope !== '' ? ' نطاق الحد: ' . $scope . '.' : '');
    }
    return mb_substr($message, 0, 400);
}

function canboso_rate_limit_details(string $headers, array $body = []): array
{
    $details = canboso_rate_limit_headers($headers);
    $payload = is_array($body['rateLimit'] ?? null) ? $body['rateLimit'] : [];
    if (!isset($details['retry_after']) && isset($payload['retryAfter']) && is_numeric($payload['retryAfter'])) {
        $details['retry_after'] = max(0, (int) $payload['retryAfter']);
    }
    if (!isset($details['scope']) && isset($payload['scope']) && is_scalar($payload['scope'])) {
        $details['scope'] = (string) $payload['scope'];
    }
    if (!isset($details['penalty_level']) && isset($payload['penaltyLevel']) && is_numeric($payload['penaltyLevel'])) {
        $details['penalty_level'] = (int) $payload['penaltyLevel'];
    }
    return $details;
}

function canboso_request(string $method, string $path, array $params = [], ?array $body = null, string $idempotencyKey = ''): array
{
    $key = trim(canboso_env('CANBOSO_API_KEY'));
    if ($key === '') return ['ok' => false, 'status' => 0, 'code' => 'not_configured', 'error' => 'CANBOSO_API_KEY غير مضبوط.'];

    $mode = strtolower(trim(canboso_env('CANBOSO_API_AUTH_MODE', 'query_body')));
    $headers = ['Accept: application/json'];
    if ($idempotencyKey !== '') {
        if (!preg_match('/^[A-Za-z0-9._:-]{1,120}$/', $idempotencyKey)) {
            return ['ok' => false, 'status' => 0, 'code' => 'invalid_idempotency_key', 'error' => 'مفتاح تكرار Canboso غير صالح.'];
        }
        $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
    }
    $url = canboso_api_base() . '/' . ltrim($path, '/');
    if ($mode === 'bearer') {
        $headers[] = 'Authorization: Bearer ' . $key;
    } elseif ($mode === 'header') {
        $headerName = trim(canboso_env('CANBOSO_API_KEY_HEADER', 'X-API-Key'));
        if (!preg_match('/^[A-Za-z0-9-]{1,64}$/', $headerName)) {
            return ['ok' => false, 'status' => 0, 'code' => 'invalid_auth_header', 'error' => 'اسم ترويسة مصادقة Canboso غير صالح.'];
        }
        $headers[] = $headerName . ': ' . $key;
    } else {
        if (strtoupper($method) === 'GET') $params['key'] = $key;
        elseif (is_array($body)) $body['key'] = $key;
    }

    if (strtoupper($method) === 'GET' && $params) $url .= '?' . http_build_query($params);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HEADER => true,
    ]);
    if (strtoupper($method) !== 'GET') {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    $raw = curl_exec($ch);
    $curlError = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $responseHeaders = is_string($raw) ? substr($raw, 0, $headerSize) : '';
    $responseBody = is_string($raw) ? substr($raw, $headerSize) : '';
    curl_close($ch);

    $rateLimit = canboso_rate_limit_headers($responseHeaders);
    if (!is_string($raw)) {
        return [
            'ok' => false, 'status' => $status, 'code' => 'network_error',
            'error' => 'تعذر الاتصال بـ Canboso.',
            'retry_after' => (int) ($rateLimit['retry_after'] ?? 0),
            'rate_limit' => $rateLimit,
            'ambiguous' => strtoupper($method) !== 'GET',
        ];
    }
    $decoded = json_decode($responseBody, true);
    if (!is_array($decoded)) {
        return [
            'ok' => false, 'status' => $status, 'code' => $status === 429 ? 'RATE_LIMITED' : 'invalid_json',
            'error' => $status === 429 ? 'Canboso طلب إيقاف الطلبات مؤقتًا.' : 'أعاد Canboso استجابة غير مفهومة.',
            'retry_after' => (int) ($rateLimit['retry_after'] ?? 0),
            'rate_limit' => $rateLimit,
            'ambiguous' => strtoupper($method) !== 'GET' && ($status === 0 || $status === 408 || $status === 429 || $status >= 500),
        ];
    }
    $rateLimit = canboso_rate_limit_details($responseHeaders, $decoded);
    $success = $status >= 200 && $status < 300
        && (($decoded['success'] ?? $decoded['ok'] ?? true) !== false)
        && !isset($decoded['error']);
    if (!$success) {
        $retryAfter = (int) ($rateLimit['retry_after'] ?? 0);
        return [
            'ok' => false,
            'status' => $status,
            'code' => (string) ($decoded['code'] ?? $decoded['errorCode'] ?? 'provider_error'),
            'error' => mb_substr(str_replace($key, '[REDACTED]', (string) ($decoded['message'] ?? (is_scalar($decoded['error'] ?? null) ? $decoded['error'] : ('Canboso HTTP ' . $status)))), 0, 300),
            'retry_after' => $retryAfter,
            'rate_limit' => $rateLimit,
            'ambiguous' => strtoupper($method) !== 'GET' && ($status === 0 || $status === 408 || $status === 429 || $status >= 500),
            'data' => $decoded,
        ];
    }
    return ['ok' => true, 'status' => $status, 'data' => $decoded, 'headers' => $responseHeaders, 'rate_limit' => $rateLimit];
}

function canboso_products(): array
{
    $r = canboso_request('GET', 'products');
    if (!$r['ok']) return $r;
    $payload = $r['data']['data'] ?? $r['data'];
    $products = $payload['products'] ?? $payload['items'] ?? [];
    if (!is_array($products)) return ['ok' => false, 'status' => $r['status'], 'code' => 'invalid_products', 'error' => 'قائمة منتجات Canboso غير صالحة.'];
    if (!$products) return ['ok' => false, 'status' => $r['status'], 'code' => 'empty_products', 'error' => 'أعاد Canboso كتالوجًا فارغًا؛ لم نوقف المنتجات المنشورة سابقًا.'];
    return ['ok' => true, 'products' => $products, 'raw' => $r['data']];
}

function canboso_balance(): array
{
    return canboso_request('GET', 'balance');
}

function canboso_orders(?string $orderCode = null): array
{
    $params = [];
    if ($orderCode !== null) {
        $orderCode = trim($orderCode);
        if ($orderCode === '' || mb_strlen($orderCode, 'UTF-8') > 120) {
            return ['ok' => false, 'status' => 0, 'code' => 'invalid_order_code', 'error' => 'مرجع طلب Canboso غير صالح.'];
        }
        $params['orderCode'] = $orderCode;
    }
    return canboso_request('GET', 'orders', $params);
}

function canboso_product_price_cents(array $product): int
{
    $price = is_array($product['price'] ?? null) ? $product['price'] : [];
    $amount = $price['amount'] ?? $product['usdPricing'] ?? $product['usd_pricing'] ?? null;
    $currency = strtoupper(trim((string) ($price['currency'] ?? $product['walletCurrency'] ?? $product['wallet_currency'] ?? '')));
    $walletPrice = $product['walletPricing'] ?? $product['wallet_pricing'] ?? $product['pricing'] ?? null;
    if ($amount === null && in_array($currency, ['USD', 'USDT'], true) && $walletPrice !== null) {
        $amount = $walletPrice;
    }
    if ($amount !== null && is_numeric($amount) && in_array($currency, ['USD', 'USDT'], true) && function_exists('wallet_parse_cents')) {
        try { return wallet_parse_cents((string) $amount); } catch (Throwable $e) { return 0; }
    }
    // Older buyer-key responses may provide explicit USD pricing without a currency field.
    $legacyUsd = $product['usdPricing'] ?? $product['usd_pricing'] ?? null;
    if ($legacyUsd !== null && is_numeric($legacyUsd) && $currency === '' && function_exists('wallet_parse_cents')) {
        try { return wallet_parse_cents((string) $legacyUsd); } catch (Throwable $e) { return 0; }
    }
    // walletPricing without an explicit USD/USDT currency is ambiguous.
    // Do not infer its currency or convert it.
    return 0;
}

function canboso_product_requirements(array $product): array
{
    $fields = [];
    $requirements = is_array($product['purchaseRequirements'] ?? null)
        ? $product['purchaseRequirements']
        : (is_array($product['purchase_requirements'] ?? null) ? $product['purchase_requirements'] : []);
    if (!empty($requirements['customerEmail']) || !empty($product['requiresCustomerEmail']) || !empty($product['requires_customer_email'])) {
        $fields[] = ['label' => 'البريد الإلكتروني', 'key' => 'customer_email', 'type' => 'email', 'required' => true, 'min_length' => 5, 'max_length' => 190];
    }
    if (!empty($requirements['slotMonths']) || !empty($product['requiresSlotMonths']) || !empty($product['requires_slot_months'])) {
        $durations = $requirements['allowedMonths'] ?? $product['slotDurations'] ?? $product['slot_durations'] ?? [];
        $options = [];
        if (is_array($durations)) {
            foreach ($durations as $months) {
                if (is_numeric($months) && (int) $months > 0) $options[] = ['value' => (string) (int) $months, 'label' => (int) $months . ' شهر'];
            }
        }
        $fields[] = [
            'label' => 'مدة الاشتراك بالأشهر',
            'key' => 'slot_months',
            'type' => $options ? 'select' : 'number',
            'required' => true,
            'options' => $options,
            'min_length' => 1,
            'max_length' => 3,
        ];
    }
    if (!empty($requirements['customerAccounts']) || !empty($product['requiresCustomerAccounts']) || !empty($product['requires_customer_accounts'])) {
        $fields[] = [
            'label' => 'بيانات الحسابات (حساب واحد في كل سطر)',
            'key' => 'customer_accounts',
            'type' => 'text',
            'required' => true,
            'min_length' => 1,
            'max_length' => 5000,
        ];
    }
    return $fields;
}

/**
 * The Canboso Buyer API does not expose a product-category field or category
 * endpoint. Build a local, deterministic taxonomy from official product names;
 * unknown products are retained in a visible catch-all instead of being lost.
 */
function canboso_category_definitions(): array
{
    return [
        'إنشاء الصور والفيديو' => ['emoji' => '🖼️', 'sort' => 5, 'needles' => ['image generation', 'ai image', 'image generator', 'text to image', 'text-to-image', 'video generation', 'ai video', 'video generator', 'text to video', 'text-to-video', 'image to video', 'image-to-video', 'veo', 'sora', 'midjourney', 'runway ml', 'runway gen', 'kling ai', 'pika labs', 'leonardo ai', 'hailuo', 'luma dream machine', 'ideogram', 'flux model']],
        'API-GPT' => ['emoji' => '🔑', 'sort' => 10, 'needles' => ['api-gpt', 'gpt api', 'openai api', 'api key gpt', 'gpt-4 api', 'gpt 4 api', 'codex', 'codex api', 'api codex', 'codex token', 'token codex']],
        'ChatGPT' => ['emoji' => '🤖', 'sort' => 20, 'needles' => ['chatgpt', 'chat gpt', 'openai', 'gpt plus', 'gpt team']],
        'Claude' => ['emoji' => '🧠', 'sort' => 30, 'needles' => ['claude', 'anthropic']],
        'Gemini' => ['emoji' => '✨', 'sort' => 40, 'needles' => ['gemini', 'google ai']],
        'Grok' => ['emoji' => '🚀', 'sort' => 50, 'needles' => ['grok', 'xai', 'x.ai']],
        'Veo' => ['emoji' => '🎥', 'sort' => 60, 'needles' => ['veo', 'google flow']],
        'HeyGen' => ['emoji' => '🗣️', 'sort' => 70, 'needles' => ['heygen', 'hey gen']],
        'ElevenLabs' => ['emoji' => '🎙️', 'sort' => 75, 'needles' => ['elevenlabs', 'eleven labs']],
        'Muse AI' => ['emoji' => '🎼', 'sort' => 77, 'needles' => ['muse ai', 'museai']],
        'CapCut' => ['emoji' => '✂️', 'sort' => 80, 'needles' => ['capcut', 'cap cut']],
        'Canva' => ['emoji' => '🎨', 'sort' => 90, 'needles' => ['canva', 'cavan']],
        'Adobe' => ['emoji' => '🖌️', 'sort' => 100, 'needles' => ['adobe', 'photoshop', 'acrobat', 'lightroom', 'premiere pro']],
        'Lovable' => ['emoji' => '💜', 'sort' => 105, 'needles' => ['lovable', 'lovable.dev']],
        'Genspark' => ['emoji' => '✨', 'sort' => 107, 'needles' => ['genspark', 'gen spark']],
        'Pipit Pro' => ['emoji' => '🧩', 'sort' => 108, 'needles' => ['pipit pro', 'pipit']],
        'Gmail' => ['emoji' => '📧', 'sort' => 110, 'needles' => ['gmail', 'google mail']],
        'GPM Login' => ['emoji' => '🔐', 'sort' => 120, 'needles' => ['gpm login', 'google play login', 'play login']],
        'Proton' => ['emoji' => '🛡️', 'sort' => 125, 'needles' => ['proton', 'proton mail', 'protonmail', 'proton vpn', 'proton pass', 'proton drive']],
        'LinkedIn' => ['emoji' => '💼', 'sort' => 128, 'needles' => ['linkedin', 'linked in']],
        'Facebook' => ['emoji' => '📘', 'sort' => 130, 'needles' => ['facebook', 'fb account']],
        'Instagram' => ['emoji' => '📸', 'sort' => 140, 'needles' => ['instagram', 'insta account']],
        'TikTok' => ['emoji' => '🎵', 'sort' => 150, 'needles' => ['tiktok', 'tik tok']],
        'Telegram' => ['emoji' => '✈️', 'sort' => 160, 'needles' => ['telegram']],
        'YouTube' => ['emoji' => '▶️', 'sort' => 170, 'needles' => ['youtube', 'yt premium']],
        'Spotify' => ['emoji' => '🎧', 'sort' => 180, 'needles' => ['spotify']],
        'Suno' => ['emoji' => '🎶', 'sort' => 185, 'needles' => ['suno ai', 'suno']],
        'Netflix' => ['emoji' => '🎬', 'sort' => 190, 'needles' => ['netflix']],
        'Meitu' => ['emoji' => '📷', 'sort' => 195, 'needles' => ['meitu', 'wink app']],
        'Coursera' => ['emoji' => '🎓', 'sort' => 200, 'needles' => ['coursera']],
        'Amazon VIP' => ['emoji' => '📦', 'sort' => 205, 'needles' => ['amazon vip', 'amazon prime', 'amazon 1.2.3', 'amazon version 1', 'amazon account']],
        'MB Bank' => ['emoji' => '🏦', 'sort' => 208, 'needles' => ['mb bank', 'mbbank', 'mb banking']],
        'Google' => ['emoji' => '🌐', 'sort' => 210, 'needles' => ['google one', 'google account', 'google workspace', 'google drive']],
        'Microsoft' => ['emoji' => '🪟', 'sort' => 220, 'needles' => ['microsoft', 'office 365', 'microsoft 365', 'ms365', 'ms 365', 'm365', 'ms-365', 'admin ms365', 'office365', 'office 365', 'outlook']],
        'Apple' => ['emoji' => '🍎', 'sort' => 230, 'needles' => ['apple', 'icloud']],
        'Discord' => ['emoji' => '🎮', 'sort' => 240, 'needles' => ['discord']],
        'Notion' => ['emoji' => '📝', 'sort' => 250, 'needles' => ['notion']],
        'Zoom' => ['emoji' => '📹', 'sort' => 260, 'needles' => ['zoom pro', 'zoom workplace']],
        'Perplexity' => ['emoji' => '🔎', 'sort' => 270, 'needles' => ['perplexity']],
        'Duolingo' => ['emoji' => '🦉', 'sort' => 280, 'needles' => ['duolingo']],
        'منتجات أخرى' => ['emoji' => '📦', 'sort' => 999, 'needles' => []],
    ];
}

function canboso_classify_product(array $product): string
{
    $name = mb_strtolower(trim((string) ($product['name'] ?? $product['product_name'] ?? $product['productName'] ?? $product['product_title'] ?? $product['productTitle'] ?? $product['title'] ?? $product['displayName'] ?? '')), 'UTF-8');
    $description = mb_strtolower(trim((string) ($product['description'] ?? $product['description_raw'] ?? '')), 'UTF-8');
    $type = mb_strtolower(trim((string) ($product['productType'] ?? $product['product_type'] ?? '')), 'UTF-8');

    // The product name has priority; description is only a fallback to avoid
    // classifying a named product by an unrelated brand mentioned in its text.
    foreach ([[$name, true], [$description, false]] as [$haystack, $isName]) {
        if ($haystack === '') continue;
        foreach (canboso_category_definitions() as $category => $definition) {
            if ($category === 'منتجات أخرى') continue;
            foreach ($definition['needles'] as $needle) {
                if (mb_strpos($haystack, mb_strtolower($needle, 'UTF-8')) !== false) return $category;
            }
        }
        if (!$isName) continue;
    }

    if (in_array($type, ['api', 'api_key', 'api-key'], true) && preg_match('/\\b(gpt|openai)\\b/i', $name)) {
        return 'API-GPT';
    }
    return 'منتجات أخرى';
}

function canboso_ensure_category(mysqli $db, string $name): int
{
    $definitions = canboso_category_definitions();
    if (!isset($definitions[$name])) $name = 'منتجات أخرى';
    $definition = $definitions[$name];
    $categoryId = store_category_id_for_name($db, $name, 'subscriptions');
    store_q($db, "UPDATE store_categories SET emoji=?,sort=?,active=1 WHERE id=? AND category_scope='subscriptions'",
        'sii', [$definition['emoji'], $definition['sort'], $categoryId]);

    // Carry the previous single-section Canboso margin into each new section
    // exactly once. Existing per-section rules and per-product overrides win.
    $legacy = store_one($db, "SELECT id FROM store_categories WHERE name='الاشتراكات' AND category_scope='subscriptions' LIMIT 1");
    if ($legacy && (int) $legacy['id'] !== $categoryId) {
        store_q($db, "INSERT IGNORE INTO store_pricing_rules (provider,category_id,markup_mode,markup_value,updated_at)
            SELECT 'canboso',?,markup_mode,markup_value,updated_at FROM store_pricing_rules
            WHERE provider='canboso' AND category_id=?", 'ii', [$categoryId, (int) $legacy['id']]);
    }
    return $categoryId;
}

function canboso_prepare_categories(mysqli $db): void
{
    foreach (canboso_category_definitions() as $name => $definition) {
        canboso_ensure_category($db, $name);
    }
}

function canboso_sync_catalog(mysqli $db): array
{
    if (!canboso_is_configured()) return [false, 'أضف CANBOSO_API_KEY إلى إعدادات Railway أولًا.'];
    if (!function_exists('store_category_id_for_name') || !function_exists('store_q')) return [false, 'وحدة المتجر غير جاهزة لمزامنة Canboso.'];
    $response = canboso_products();
    if (!$response['ok']) return [false, 'تعذر جلب منتجات Canboso: ' . canboso_response_error_message($response)];
    canboso_prepare_categories($db);
    $seen = [];
    $categoryCounts = [];
    $added = 0;
    $updated = 0;
    $disabled = 0;
    foreach ($response['products'] as $product) {
        if (!is_array($product)) continue;
        $id = trim((string) ($product['productId'] ?? $product['_id'] ?? $product['product_id'] ?? $product['id'] ?? ''));
        $name = mb_substr(trim((string) ($product['name'] ?? $product['product_name'] ?? $product['title'] ?? '')), 0, 190);
        if ($id === '' || $name === '' || strlen($id) > 64) continue;
        $categoryName = canboso_classify_product($product);
        $categoryId = canboso_ensure_category($db, $categoryName);
        $categoryCounts[$categoryName] = ($categoryCounts[$categoryName] ?? 0) + 1;
        $cost = canboso_product_price_cents($product);
        $availability = is_array($product['availability'] ?? null) ? $product['availability'] : [];
        $availableRaw = $availability['available'] ?? $product['stats']['available'] ?? $product['available'] ?? $product['stock'] ?? null;
        $available = $availableRaw === null ? 1 : max(0, (int) $availableRaw);
        $active = $cost > 0 && $available > 0 && $available >= max(1, (int) ($product['purchaseRequirements']['quantityFixed'] ?? 1))
            && (($product['is_available'] ?? true) !== false) ? 1 : 0;
        $retail = store_pricing_sale_cents($db, 'canboso', $categoryId, $cost);
        $description = trim((string) ($product['description'] ?? $product['description_raw'] ?? ''));
        $requirements = json_encode(canboso_product_requirements($product), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $requirementsRaw = is_array($product['purchaseRequirements'] ?? null) ? $product['purchaseRequirements'] : [];
        $quantityFixed = isset($requirementsRaw['quantityFixed']) ? max(1, (int) $requirementsRaw['quantityFixed'])
            : (isset($product['quantityFixed']) ? max(1, (int) $product['quantityFixed']) : 1);
        $maxQty = $availableRaw === null ? 1 : max(1, min(100, $available));
        $existing = store_one($db, "SELECT id,active,price_override_cents FROM store_services WHERE provider='canboso' AND provider_service_id=? LIMIT 1", 's', [$id]);
        if ($existing) {
            $serviceId = (int) $existing['id'];
            $retail = store_pricing_sale_cents($db, 'canboso', $categoryId, $cost, $existing['price_override_cents'] ?? null);
            // Update the existing Canboso service in place.
            $stmt = $db->prepare("UPDATE store_services SET category_id=?,name=?,description=?,price_usd_cents=?,cost_usd_cents=?,min_qty=1,max_qty=?,qty_step=1,requirements=?,active=?,updated_at=NOW() WHERE id=?");
            if (!$stmt) continue;
            $stmt->bind_param('issiiisii', $categoryId, $name, $description, $retail, $cost, $maxQty, $requirements, $active, $serviceId);
            if ($stmt->execute()) $updated++;
            $stmt->close();
        } else {
            $stmt = $db->prepare("INSERT INTO store_services (category_id,name,description,provider,provider_service_id,price_points,price_usd_cents,cost_usd_cents,min_qty,max_qty,qty_step,requirements,active,sort) VALUES (?,?,?,'canboso',?,0,?,?,1,?,1,?,?,50)");
            if (!$stmt) continue;
            $stmt->bind_param('isssiiisi', $categoryId, $name, $description, $id, $retail, $cost, $maxQty, $requirements, $active);
            if ($stmt->execute()) { $serviceId = (int) $stmt->insert_id; $added++; } else { $stmt->close(); continue; }
            $stmt->close();
        }
        $seen[] = $id;
        $offer = store_one($db, "SELECT id,price_override_cents FROM store_offers WHERE service_id=? AND provider='canboso' ORDER BY id ASC LIMIT 1", 'i', [$serviceId]);
        if ($offer) {
            $offerRetail = store_pricing_sale_cents($db, 'canboso', $categoryId, $cost, $offer['price_override_cents'] ?? null);
            $stmt = $db->prepare("UPDATE store_offers SET name=?,qty=?,price_usd_cents=?,cost_usd_cents=?,requirements=?,active=?,sort=1 WHERE id=?");
            if ($stmt) { $stmt->bind_param('siiisii', $name, $quantityFixed, $offerRetail, $cost, $requirements, $active, $offer['id']); $stmt->execute(); $stmt->close(); }
        } else {
            $stmt = $db->prepare("INSERT INTO store_offers (service_id,provider,name,qty,price_points,price_usd_cents,cost_usd_cents,requirements,active,sort) VALUES (?,'canboso',?,?,0,?,?,?,?,1)");
            if ($stmt) { $stmt->bind_param('isiiisi', $serviceId, $name, $quantityFixed, $retail, $cost, $requirements, $active); $stmt->execute(); $stmt->close(); }
        }
    }
    $result = $db->query("SELECT id,provider_service_id FROM store_services WHERE provider='canboso'");
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            if (!in_array((string) $row['provider_service_id'], $seen, true)) {
                store_q($db, "UPDATE store_services SET active=0 WHERE id=?", 'i', [(int) $row['id']]);
                store_q($db, "UPDATE store_offers SET active=0 WHERE service_id=? AND provider='canboso'", 'i', [(int) $row['id']]);
                $disabled++;
            }
        }
        $result->free();
    }
    store_commit($db);
    arsort($categoryCounts);
    $categorySummary = [];
    foreach ($categoryCounts as $categoryName => $categoryCount) {
        $categorySummary[] = $categoryName . ': ' . $categoryCount;
    }
    $summary = $categorySummary ? "\\nالأقسام: " . implode(' · ', $categorySummary) : '';
    return [true, "Canboso: {$added} منتجات جديدة، {$updated} محدّثة، {$disabled} غير متاحة. الأسعار بالدولار." . $summary];
}

function canboso_purchase(array $purchase): array
{
    $productId = trim((string) ($purchase['product_id'] ?? ''));
    if ($productId === '') {
        return ['ok' => false, 'status' => 0, 'code' => 'invalid_product_id', 'error' => 'معرّف منتج Canboso مفقود.'];
    }
    $quantity = max(1, (int) ($purchase['quantity'] ?? 1));
    $body = ['product_id' => $productId];
    if ($quantity !== 1) $body['quantity'] = $quantity;
    if (!empty($purchase['customer_email'])) $body['customer_email'] = trim((string) $purchase['customer_email']);
    if (!empty($purchase['slot_months'])) $body['slot_months'] = (int) $purchase['slot_months'];
    if (array_key_exists('customer_accounts', $purchase)) {
        $accounts = $purchase['customer_accounts'];
        if (is_string($accounts)) $accounts = preg_split('/\\r\\n|\\r|\\n/', $accounts);
        if (!is_array($accounts)) {
            return ['ok' => false, 'status' => 0, 'code' => 'invalid_customer_accounts', 'error' => 'بيانات الحسابات المطلوبة غير صالحة.'];
        }
        $accounts = array_values(array_filter(array_map(
            static fn($account): string => is_scalar($account) ? trim((string) $account) : '',
            $accounts
        ), static fn(string $account): bool => $account !== ''));
        if (count($accounts) !== $quantity) {
            return ['ok' => false, 'status' => 0, 'code' => 'customer_accounts_quantity_mismatch', 'error' => 'أدخل بيانات حساب واحد لكل وحدة في الطلب.'];
        }
        $body['customer_accounts'] = $accounts;
    }
    $idempotencyKey = (string) ($purchase['idempotency_key'] ?? '');
    return canboso_request('POST', 'purchase', [], $body, $idempotencyKey);
}

function canboso_retry_delay_seconds(array $response): int
{
    $status = (int) ($response['status'] ?? 0);
    if ($status === 429) return max(1, min(86400, (int) ($response['retry_after'] ?? 12)));
    if ($status === 409) return 30;
    return 60;
}

function canboso_reconciliation_snapshot(array $response, ?int $now = null): string
{
    $now = $now ?? time();
    $delay = canboso_retry_delay_seconds($response);
    $snapshot = [
        '_canboso_reconcile' => [
            'last_attempt_at' => $now,
            'retry_after_until' => $now + $delay,
            'retry_delay_seconds' => $delay,
        ],
    ];
    if (!empty($response['ok']) && is_array($response['data'] ?? null)) {
        $snapshot['provider_response'] = $response['data'];
    } else {
        $snapshot['provider_error'] = [
            'status' => (int) ($response['status'] ?? 0),
            'code' => (string) ($response['code'] ?? 'provider_error'),
            'retry_after' => (int) ($response['retry_after'] ?? 0),
        ];
    }
    return (string) json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function canboso_reconciliation_is_due(array $order, ?int $now = null): bool
{
    $now = $now ?? time();
    $snapshot = json_decode((string) ($order['provider_result'] ?? ''), true);
    $state = is_array($snapshot) && is_array($snapshot['_canboso_reconcile'] ?? null)
        ? $snapshot['_canboso_reconcile']
        : [];
    $retryAfterUntil = (int) ($state['retry_after_until'] ?? 0);
    return $retryAfterUntil > 0 && $now >= $retryAfterUntil;
}

function canboso_purchase_for_order(array $order, array $service): array
{
    $productId = trim((string) ($service['provider_service_id'] ?? ''));
    $ledgerKey = trim((string) ($order['wallet_ledger_key'] ?? ''));
    if ($productId === '' || $ledgerKey === '') {
        return ['ok' => false, 'status' => 0, 'code' => 'missing_reconciliation_identity', 'error' => 'بيانات مطابقة طلب Canboso غير مكتملة.'];
    }
    $inputs = json_decode((string) ($order['inputs'] ?? ''), true);
    if (!is_array($inputs)) $inputs = [];
    $purchase = [
        'product_id' => $productId,
        'quantity' => max(1, (int) ($order['qty'] ?? 1)),
        'idempotency_key' => $ledgerKey,
    ];
    if (isset($inputs['customer_email']) && trim((string) $inputs['customer_email']) !== '') {
        $purchase['customer_email'] = trim((string) $inputs['customer_email']);
    }
    if (isset($inputs['slot_months']) && (int) $inputs['slot_months'] > 0) {
        $purchase['slot_months'] = (int) $inputs['slot_months'];
    }
    if (isset($inputs['customer_accounts']) && trim((string) $inputs['customer_accounts']) !== '') {
        $purchase['customer_accounts'] = (string) $inputs['customer_accounts'];
    }
    return canboso_purchase($purchase);
}

function canboso_order_reference(array $order): string
{
    foreach (['orderCode', 'order_code', 'order_id', 'id'] as $field) {
        if (isset($order[$field]) && is_scalar($order[$field])) {
            $reference = trim((string) $order[$field]);
            if ($reference !== '') return mb_substr($reference, 0, 64);
        }
    }
    return '';
}

function canboso_status_is_completed(string $status): bool
{
    return in_array(strtolower(trim($status)), ['completed', 'complete', 'success', 'fulfilled', 'done'], true);
}

function canboso_lookup_candidates(mysqli $db, int $limit = 20): array
{
    $limit = max(1, min(100, $limit));
    $rows = store_q(
        $db,
        "SELECT o.id,o.provider_reference FROM store_orders o
         JOIN store_services s ON s.id=o.service_id
         WHERE s.provider='canboso' AND o.status IN ('pending','processing','review')
           AND o.provider_final=0 AND o.provider_reference<>''
         ORDER BY o.canboso_lookup_seq ASC,o.id ASC LIMIT {$limit}"
    );
    return is_array($rows) ? $rows : [];
}

function canboso_mark_lookup_attempt(mysqli $db, int $orderId): bool
{
    if ($orderId <= 0) return false;
    $stmt = $db->prepare(
        "UPDATE store_orders
         SET canboso_lookup_seq=CAST(UNIX_TIMESTAMP(NOW(6))*1000000 AS UNSIGNED)+id,
             last_checked_at=NOW()
         WHERE id=? AND provider_final=0 AND status IN ('pending','processing','review')"
    );
    if (!$stmt) return false;
    $stmt->bind_param('i', $orderId);
    $ok = $stmt->execute() && $stmt->affected_rows === 1;
    $stmt->close();
    return $ok;
}

function canboso_sync_orders(mysqli $db, array &$rshq): array
{
    if (!canboso_is_configured()) return [false, 'مفتاح Canboso غير مضبوط.'];
    if (!function_exists('store_one') || !function_exists('store_q') || !function_exists('store_refund_order')) {
        return [false, 'وحدة الطلبات غير جاهزة لمزامنة Canboso.'];
    }
    $response = canboso_orders();
    if (empty($response['ok'])) return [false, 'تعذر جلب طلبات Canboso: ' . canboso_response_error_message($response, 'خطأ غير معروف')];
    $payload = $response['data']['data'] ?? $response['data'];
    $orders = is_array($payload['orders'] ?? null) ? $payload['orders'] : [];
    // The buyer API's unfiltered history is intentionally limited to the 10
    // newest rows. Resolve older still-open local orders by their exact code.
    $recentCodes = [];
    foreach ($orders as $recentOrder) {
        if (is_array($recentOrder)) {
            $recentCode = canboso_order_reference($recentOrder);
            if ($recentCode !== '') $recentCodes[$recentCode] = true;
        }
    }
    $openLocal = canboso_lookup_candidates($db, 20);
    $lookupBlocked = null;
    foreach ($openLocal as $localOrder) {
        $localCode = trim((string) ($localOrder['provider_reference'] ?? ''));
        // Persist a monotonic sequence before lookup so the next sync pass
        // advances to untouched rows even when all timestamps share one second.
        canboso_mark_lookup_attempt($db, (int) ($localOrder['id'] ?? 0));
        if ($localCode === '' || isset($recentCodes[$localCode])) continue;
        $exact = canboso_orders($localCode);
        if (empty($exact['ok'])) {
            // Stop all further calls in this sync pass after a buyer-key/IP
            // rate limit or provider outage; do not switch to purchase POSTs.
            if ((int) ($exact['status'] ?? 0) === 429 || (int) ($exact['status'] ?? 0) >= 500 || (int) ($exact['status'] ?? 0) === 0) {
                $lookupBlocked = $exact;
                break;
            }
            continue;
        }
        $exactPayload = $exact['data']['data'] ?? $exact['data'];
        $exactOrders = is_array($exactPayload['orders'] ?? null) ? $exactPayload['orders'] : [];
        foreach ($exactOrders as $exactOrder) {
            if (is_array($exactOrder)) $orders[] = $exactOrder;
        }
    }
    if (is_array($lookupBlocked)) {
        return [false, 'توقفت المزامنة لحماية حد Canboso: ' . canboso_response_error_message($lookupBlocked, 'المزود غير متاح مؤقتًا.')];
    }
    $completed = 0;
    $refunded = 0;
    $unmatched = 0;
    foreach ($orders as $providerOrder) {
        if (!is_array($providerOrder)) continue;
        $code = canboso_order_reference($providerOrder);
        if ($code === '') continue;
        $local = store_one($db,
            "SELECT o.* FROM store_orders o JOIN store_services s ON s.id=o.service_id
             WHERE s.provider='canboso' AND o.provider_reference=? ORDER BY o.id DESC LIMIT 1",
            's', [$code]
        );
        if (!$local) { $unmatched++; continue; }
        if (in_array((string) $local['status'], ['completed','refunded'], true)) continue;
        $state = strtolower(trim((string) ($providerOrder['status'] ?? '')));
        $snapshot = json_encode($providerOrder, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (canboso_status_is_completed($state)) {
            store_q($db,
                "UPDATE store_orders SET status='completed',provider_status=?,provider_final=1,provider_result=?,note='' WHERE id=? AND status NOT IN ('completed','refunded')",
                'ssi', [$state, $snapshot, (int) $local['id']]
            );
            store_commit($db);
            store_notify_completion($db, (int) $local['id']);
            $completed++;
        } elseif (in_array($state, ['failed','rejected','cancelled','canceled'], true)) {
            store_q($db,
                "UPDATE store_orders SET status='review',provider_status=?,provider_final=1,provider_result=?,note='أكد سجل Canboso فشل التنفيذ.' WHERE id=? AND status NOT IN ('completed','refunded')",
                'ssi', [$state, $snapshot, (int) $local['id']]
            );
            store_commit($db);
            $orderRow = store_one($db, "SELECT * FROM store_orders WHERE id=?", 'i', [(int) $local['id']]);
            if ($orderRow) {
                store_refund_order($db, $rshq, $orderRow, 'أكد سجل Canboso فشل التنفيذ.', true);
                $afterRefund = store_one($db, "SELECT status FROM store_orders WHERE id=?", 'i', [(int) $local['id']]);
                if (($afterRefund['status'] ?? '') === 'refunded') $refunded++;
            }
        }
    }
    // Orders with no provider reference cannot be queried through the history
    // endpoint. The documented Idempotency-Key contract allows replaying the
    // exact same POST to recover its original response without creating a
    // second purchase. Never generate a replacement key or replay before the
    // persisted Retry-After/cooldown deadline.
    $replayRows = store_q($db,
        "SELECT o.*, s.provider_service_id FROM store_orders o
         JOIN store_services s ON s.id=o.service_id
         WHERE s.provider='canboso' AND o.provider_reference=''
           AND o.status IN ('pending','processing','review') AND o.provider_final=0
           AND o.provider_result IS NOT NULL AND o.provider_result<>''
           AND (o.last_checked_at IS NULL OR o.last_checked_at < (NOW() - INTERVAL 1 SECOND))
         ORDER BY o.id ASC LIMIT 50"
    ) ?: [];
    $replayedCount = 0;
    $replayBlockedMessage = '';
    foreach ($replayRows as $replayOrder) {
        if ($replayedCount >= 5) break;
        if (!canboso_reconciliation_is_due($replayOrder)) continue;
        $replayedCount++;
        $replayed = canboso_purchase_for_order($replayOrder, $replayOrder);
        $orderId = (int) $replayOrder['id'];
        if (empty($replayed['ok'])) {
            $http = (int) ($replayed['status'] ?? 0);
            $ambiguous = !empty($replayed['ambiguous']) || in_array($http, [0, 408, 409, 429], true) || $http >= 500;
            $error = mb_substr((string) ($replayed['error'] ?? 'تعذر استعادة نتيجة طلب Canboso.'), 0, 240);
            if ($ambiguous) {
                $retrySnapshot = canboso_reconciliation_snapshot($replayed);
                store_q($db,
                    "UPDATE store_orders SET status='review',provider_status='unknown',provider_final=0,provider_result=?,note=?,last_checked_at=NOW() WHERE id=? AND provider_final=0 AND provider_reference='' AND status IN ('pending','processing','review')",
                    'ssi', [$retrySnapshot, $error, $orderId]
                );
                store_commit($db);
                if ($http === 429 || $http >= 500 || $http === 0) {
                    $replayBlockedMessage = canboso_response_error_message($replayed, 'المزود غير متاح مؤقتًا.');
                    break;
                }
                continue;
            }
            store_q($db,
                "UPDATE store_orders SET status='review',provider_status='failed',provider_final=1,note=?,last_checked_at=NOW() WHERE id=? AND provider_final=0 AND provider_reference='' AND status IN ('pending','processing','review')",
                'si', [$error, $orderId]
            );
            store_commit($db);
            $failedOrder = store_one($db, "SELECT * FROM store_orders WHERE id=?", 'i', [$orderId]);
            if ($failedOrder) {
                store_refund_order($db, $rshq, $failedOrder, 'رفض Canboso إعادة الطلب المطابقة بشكل نهائي: ' . $error, true);
                $afterRefund = store_one($db, "SELECT status FROM store_orders WHERE id=?", 'i', [$orderId]);
                if (($afterRefund['status'] ?? '') === 'refunded') $refunded++;
            }
            continue;
        }

        $replayPayload = $replayed['data']['data'] ?? $replayed['data'];
        $replayProviderOrder = is_array($replayPayload['order'] ?? null) ? $replayPayload['order'] : [];
        $referenceSource = $replayProviderOrder;
        foreach (['orderCode', 'order_code', 'order_id', 'id'] as $referenceField) {
            if (empty($referenceSource[$referenceField]) && !empty($replayPayload[$referenceField])) {
                $referenceSource[$referenceField] = $replayPayload[$referenceField];
            }
        }
        $reference = canboso_order_reference($referenceSource);
        $state = strtolower(trim((string) ($replayProviderOrder['status'] ?? 'unknown')));
        if ($state === '') $state = 'unknown';
        $final = in_array($state, ['completed','complete','success','fulfilled','done','failed','rejected','cancelled','canceled'], true) ? 1 : 0;
        $newStatus = canboso_status_is_completed($state) ? 'completed' : 'review';
        $providerSnapshot = $final || $reference !== ''
            ? (string) json_encode($replayPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : canboso_reconciliation_snapshot($replayed);
        store_q($db,
            "UPDATE store_orders SET status=?,provider_status=?,provider_final=?,provider_reference=?,provider_result=?,note='',last_checked_at=NOW() WHERE id=? AND provider_final=0 AND provider_reference=''",
            'ssissi', [$newStatus, $state, $final, $reference, $providerSnapshot, $orderId]
        );
        store_commit($db);
        if ($newStatus === 'completed') {
            store_notify_completion($db, $orderId);
            $completed++;
        } elseif (in_array($state, ['failed','rejected','cancelled','canceled'], true)) {
            $failedOrder = store_one($db, "SELECT * FROM store_orders WHERE id=?", 'i', [$orderId]);
            if ($failedOrder) {
                store_refund_order($db, $rshq, $failedOrder, 'أكد سجل Canboso فشل التنفيذ بعد استعادة الاستجابة.', true);
                $afterRefund = store_one($db, "SELECT status FROM store_orders WHERE id=?", 'i', [$orderId]);
                if (($afterRefund['status'] ?? '') === 'refunded') $refunded++;
            }
        }
    }
    $summary = "طلبات Canboso: {$completed} مكتملة، {$refunded} مستردة، {$unmatched} غير مرتبطة محليًا.";
    if ($replayBlockedMessage !== '') $summary .= "\n" . $replayBlockedMessage;
    return [true, $summary];
}

function canboso_result_text(array $response): string
{
    $payload = $response['data']['data'] ?? $response['data'] ?? [];
    if (!is_array($payload)) return '';
    $lines = [];
    $order = is_array($payload['order'] ?? null) ? $payload['order'] : [];
    if (!empty($order['orderCode'])) $lines[] = 'رقم طلب المزود: ' . $order['orderCode'];
    if (!empty($order['status'])) $lines[] = 'حالة التنفيذ: ' . $order['status'];
    $delivery = is_array($payload['delivery'] ?? null) ? $payload['delivery'] : [];
    foreach (($delivery['accounts'] ?? []) as $i => $account) {
        if (!is_array($account)) continue;
        $lines[] = 'بيانات الحساب ' . ((int) $i + 1) . ':';
        foreach (['user' => 'المستخدم', 'password' => 'كلمة المرور', 'verifyEmail' => 'بريد التحقق', 'expiryText' => 'الصلاحية', 'otherInfo' => 'معلومات إضافية'] as $key => $label) {
            if (isset($account[$key]) && is_scalar($account[$key]) && (string) $account[$key] !== '') $lines[] = $label . ': ' . (string) $account[$key];
        }
        $lines[] = '';
    }
    if ($lines) return trim(implode("\n", $lines));
    foreach (['result','delivery','details','account','credentials','code','message'] as $key) {
        if (isset($payload[$key]) && is_scalar($payload[$key])) return (string) $payload[$key];
        if (isset($payload[$key]) && is_array($payload[$key])) return json_encode($payload[$key], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
    return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
}
