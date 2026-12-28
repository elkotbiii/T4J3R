<?php
/**
 * Standard SMM-panel adapter for the existing rshq provider.
 * Catalog import is read-only and accepts prices only when the provider account
 * explicitly reports USD. Real orders require SMM_LIVE=1 and an admin opt-in.
 */

function store_smm_rate_to_micros($rate): int
{
    $raw = trim((string) $rate);
    if (!preg_match('/^(?:0|[1-9][0-9]{0,8})(?:\\.[0-9]{1,6})?$/', $raw)) return 0;
    $parts = explode('.', $raw, 2);
    $whole = (int) $parts[0];
    if ($whole > intdiv(PHP_INT_MAX - 999999, 1000000)) return 0;
    $fraction = isset($parts[1]) ? (int) str_pad($parts[1], 6, '0') : 0;
    return ($whole * 1000000) + $fraction;
}
function store_smm_rate_to_cents($rate): int
{
    $micros = store_smm_rate_to_micros($rate);
    return $micros > 0 ? intdiv($micros + 9999, 10000) : 0;
}
function store_smm_cost_cents_for_quantity(int $rateMicrosPerThousand, int $quantity): int
{
    if ($rateMicrosPerThousand <= 0 || $quantity <= 0) return 0;
    if ($rateMicrosPerThousand > intdiv(PHP_INT_MAX - 9999999, $quantity)) throw new OverflowException('SMM order cost overflow.');
    return intdiv(($rateMicrosPerThousand * $quantity) + 9999999, 10000000);
}
function store_smm_scale_cents(int $perThousandCents, int $quantity): int
{
    if ($perThousandCents <= 0 || $quantity <= 0) return 0;
    if ($perThousandCents > intdiv(PHP_INT_MAX - 999, $quantity)) throw new OverflowException('SMM override overflow.');
    return intdiv(($perThousandCents * $quantity) + 999, 1000);
}
function store_smm_money_per_thousand(int $micros): string
{
    if ($micros <= 0) return 'غير متاح';
    $whole = intdiv($micros, 1000000);
    $fraction = rtrim(str_pad((string) ($micros % 1000000), 6, '0', STR_PAD_LEFT), '0');
    return '$' . $whole . ($fraction !== '' ? '.' . $fraction : '');
}

/** Map the legacy section/service assignments to provider IDs without importing legacy point prices. */
function store_smm_legacy_section_map(array $rshq): array
{
    $map = [];
    foreach ((array) ($rshq['qsm'] ?? []) as $entry) {
        $parts = explode('-', (string) $entry, 2);
        if (count($parts) !== 2) continue;
        $sectionName = trim((string) $parts[0]);
        $sectionId = trim((string) $parts[1]);
        if ($sectionName === '' || $sectionId === '') continue;
        $receiving = (string) ($rshq['IFWORK>'][$sectionId] ?? 'WORK') !== 'NOT';
        foreach ((array) (($rshq['IDSSS'][$sectionId] ?? [])) as $providerId) {
            $providerId = trim((string) $providerId);
            if ($providerId === '' || isset($map[$providerId])) continue;
            $map[$providerId] = ['name' => $sectionName, 'receiving' => $receiving];
        }
    }
    return $map;
}

function store_smm_live_enabled(mysqli $db, array $rshq): bool
{
    $live = defined('SMM_LIVE') ? (string) SMM_LIVE : wallet_env_value('SMM_LIVE');
    return $live === '1'
        && (string) store_setting($db, 'smm_live_orders', '0') === '1'
        && trim((string) ($rshq['sSite'] ?? '')) !== ''
        && trim((string) ($rshq['sToken'] ?? '')) !== '';
}

function store_smm_sale_price_cents(mysqli $db, array $service, array $offer, int $quantity): int
{
    $offerRateMicros = (int) ($offer['cost_usd_micros'] ?? 0);
    $rateMicros = $offerRateMicros > 0 ? $offerRateMicros : (int) ($service['cost_usd_micros'] ?? 0);
    $cost = store_smm_cost_cents_for_quantity($rateMicros, $quantity);
    if ($cost <= 0) return 0;
    $offerOverride = $offer['price_override_cents'] ?? null;
    $override = ($offerOverride !== null && (int) $offerOverride > 0) ? $offerOverride : ($service['price_override_cents'] ?? null);
    if ($override !== null && (int) $override > 0) {
        $override = store_smm_scale_cents((int) $override, $quantity);
    }
    return store_pricing_sale_cents($db, 'smm', (int) $service['category_id'], $cost, $override);
}

function store_smm_sync_catalog(mysqli $db, array $rshq): array
{
    if (!function_exists('rshqApiRequest') || !function_exists('getServices')) return [false, 'واجهة مزود الرشق غير متاحة.'];
    $site = trim((string) ($rshq['sSite'] ?? ''));
    $key = trim((string) ($rshq['sToken'] ?? ''));
    if ($site === '' || $key === '') return [false, 'إعدادات مزود الرشق غير مكتملة.'];
    $balance = rshqApiRequest($site, $key, ['action' => 'balance']);
    if (!is_object($balance) || isset($balance->error)) {
        return [false, 'تعذر التحقق من حساب مزود الرشق؛ لم تتم المزامنة.'];
    }
    $currency = strtoupper(trim((string) ($balance->currency ?? '')));
    if ($currency !== 'USD') {
        return [false, 'لم تتم المزامنة: يجب أن يؤكد حساب مزود الرشق أن عملة الأسعار USD. لم نستخدم أي تحويل عملات.'];
    }
    $services = getServices($site, $key);
    if (!$services) return [false, 'لم يرجع مزود الرشق خدمات؛ لم نغيّر الكتالوج الحالي.'];

    // Isolate the complete catalog refresh so a failed write cannot leave a half-updated catalog.
    $db->commit();
    $db->begin_transaction();
    try {
    $added = $updated = $disabled = 0;
    $seen = [];
    $legacySections = store_smm_legacy_section_map($rshq);
    foreach ($services as $item) {
        if (!is_array($item)) continue;
        $providerId = trim((string) ($item['service'] ?? ''));
        $name = mb_substr(trim((string) ($item['name'] ?? '')), 0, 190);
        $rateMicros = store_smm_rate_to_micros($item['rate'] ?? '');
        if ($providerId === '' || strlen($providerId) > 64 || $name === '') continue;
        $rateCents = $rateMicros > 0 ? intdiv($rateMicros + 9999, 10000) : 0;
        $baseCostCents = store_smm_cost_cents_for_quantity($rateMicros, 1);
        $min = max(1, (int) ($item['min'] ?? 1));
        $max = max($min, (int) ($item['max'] ?? $min));
        $groupLabel = mb_substr(trim((string) ($item['category'] ?? $item['type'] ?? '')), 0, 160);
        $categoryName = isset($legacySections[$providerId]) ? $legacySections[$providerId]['name'] : $groupLabel;
        if ($categoryName === '') $categoryName = 'خدمات متنوعة';
        $categoryId = store_category_id_for_name($db, $categoryName, 'smm');
        if ($categoryId <= 0) throw new RuntimeException('SMM section could not be resolved.');
        $serviceType = strtolower(trim((string) ($item['type'] ?? '')));
        $isCustomComments = str_contains($serviceType, 'comment') || str_contains(strtolower($name), 'تعليقات مخصصة');
        $fields = [
            ['key' => 'smm_link', 'label' => 'رابط الخدمة أو المنشور', 'type' => 'text', 'required' => true, 'min_length' => 4, 'max_length' => 2000],
        ];
        if ($isCustomComments) {
            $fields[] = ['key' => 'smm_comments', 'label' => 'التعليقات (كل تعليق في سطر مستقل)', 'type' => 'textarea', 'required' => true, 'min_length' => 1, 'max_length' => 5000];
        } else {
            $fields[] = ['key' => 'smm_quantity', 'label' => 'الكمية المطلوبة', 'type' => 'number', 'required' => true, 'min' => $min, 'max' => $max];
        }
        $requirements = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $active = ($rateMicros > 0 && (!isset($legacySections[$providerId]) || $legacySections[$providerId]['receiving'])) ? 1 : 0;
        $existing = store_one($db, "SELECT id,active,price_override_cents FROM store_services WHERE provider='smm' AND provider_service_id=? LIMIT 1", 's', [$providerId]);
        if (!$existing && $db->errno !== 0) throw new RuntimeException('SMM service lookup failed.');
        if ($existing) {
            $serviceId = (int) $existing['id'];
            $serviceOverride = $existing['price_override_cents'] ?? null;
            $serviceOverrideOne = ($serviceOverride !== null && (int) $serviceOverride > 0) ? store_smm_scale_cents((int) $serviceOverride, 1) : null;
            $retail = store_pricing_sale_cents($db, 'smm', $categoryId, $baseCostCents, $serviceOverrideOne);
            if (store_q($db,
                "UPDATE store_services SET category_id=?,name=?,description=?,price_usd_cents=?,cost_usd_cents=?,cost_usd_micros=?,min_qty=?,max_qty=?,qty_step=1,requirements=?,active=?,updated_at=NOW() WHERE id=?",
                'issiiiiisii',
                [$categoryId, $name, (string) ($item['description'] ?? ''), $retail, $rateCents, $rateMicros, $min, $max, $requirements, $active, $serviceId]
            ) === false) throw new RuntimeException('SMM service update failed.');
            $updated++;
        } else {
            $retail = store_pricing_sale_cents($db, 'smm', $categoryId, $baseCostCents);
            if (store_q($db,
                "INSERT INTO store_services (category_id,name,description,provider,provider_service_id,price_points,price_usd_cents,cost_usd_cents,cost_usd_micros,min_qty,max_qty,qty_step,requirements,active,sort) VALUES (?,?,?,'smm',?,0,?,?,?,?,?,1,?,?,60)",
                'isssiiiiisi',
                [$categoryId, $name, (string) ($item['description'] ?? ''), $providerId, $retail, $rateCents, $rateMicros, $min, $max, $requirements, $active]
            ) === false) throw new RuntimeException('SMM service insert failed.');
            $serviceId = (int) $db->insert_id;
            $added++;
        }

        $offer = store_one($db, "SELECT id,price_override_cents FROM store_offers WHERE service_id=? AND provider='smm' LIMIT 1", 'i', [$serviceId]);
        if (!$offer && $db->errno !== 0) throw new RuntimeException('SMM offer lookup failed.');
        if ($offer) {
            $offerOverride = $offer['price_override_cents'] ?? null;
            if ($offerOverride === null || (int) $offerOverride <= 0) $offerOverride = $existing['price_override_cents'] ?? null;
            $offerOverrideOne = ($offerOverride !== null && (int) $offerOverride > 0) ? store_smm_scale_cents((int) $offerOverride, 1) : null;
            $offerRetail = store_pricing_sale_cents($db, 'smm', $categoryId, $baseCostCents, $offerOverrideOne);
            if (store_q($db,
                "UPDATE store_offers SET name=?,group_label=?,qty=1,price_usd_cents=?,cost_usd_cents=?,cost_usd_micros=?,requirements=?,active=?,sort=1 WHERE id=?",
                'ssiiisii',
                [$name, $groupLabel, $offerRetail, $rateCents, $rateMicros, $requirements, $active, (int) $offer['id']]
            ) === false) throw new RuntimeException('SMM offer update failed.');
        } else {
            if (store_q($db,
                "INSERT INTO store_offers (service_id,provider,name,group_label,qty,price_points,price_usd_cents,cost_usd_cents,cost_usd_micros,requirements,active,sort) VALUES (?,'smm',?,?,1,0,?,?,?,?,?,1)",
                'issiiisi',
                [$serviceId, $name, $groupLabel, $retail, $rateCents, $rateMicros, $requirements, $active]
            ) === false) throw new RuntimeException('SMM offer insert failed.');
        }
        $seen[] = $providerId;
    }

    if ($seen) {
        $rows = store_q($db, "SELECT id,provider_service_id FROM store_services WHERE provider='smm'");
        if ($rows === false) throw new RuntimeException('SMM stale service lookup failed.');
        foreach ($rows as $row) {
            if (!in_array((string) $row['provider_service_id'], $seen, true)) {
                if (store_q($db, "UPDATE store_services SET active=0 WHERE id=?", 'i', [(int) $row['id']]) === false
                    || store_q($db, "UPDATE store_offers SET active=0 WHERE service_id=? AND provider='smm'", 'i', [(int) $row['id']]) === false) {
                    throw new RuntimeException('SMM stale service deactivation failed.');
                }
                $disabled++;
            }
        }
    }
    $db->commit();
    $db->begin_transaction();
    return [true, "الرشق SMM: {$added} جديدة، {$updated} محدّثة، {$disabled} غير متاحة. الأسعار بالدولار لكل 1000 وحدة."];
    } catch (Throwable $e) {
        $db->rollback();
        $db->begin_transaction();
        return [false, 'تعذر حفظ مزامنة الرشق بالكامل؛ لم نعتمد تحديثًا جزئيًا.'];
    }
}

function store_smm_comments_lines(string $comments): array
{
    $comments = str_replace(["\r\n", "\r"], "\n", trim($comments));
    if ($comments === '') return [];
    $lines = array_values(array_filter(array_map('trim', explode("\n", $comments)), static fn($line) => $line !== ''));
    return $lines;
}

function store_smm_place_order(array $rshq, array $service, array $inputs, int $quantity): array
{
    if (!function_exists('rshqApiRequest')) return ['ok' => false, 'error' => 'واجهة مزود الرشق غير متاحة.'];
    $site = trim((string) ($rshq['sSite'] ?? ''));
    $key = trim((string) ($rshq['sToken'] ?? ''));
    $link = trim((string) ($inputs['smm_link'] ?? ''));
    $providerId = trim((string) ($service['provider_service_id'] ?? ''));
    $comments = store_smm_comments_lines((string) ($inputs['smm_comments'] ?? ''));
    if ($site === '' || $key === '' || $link === '' || $providerId === '' || $quantity <= 0) {
        return ['ok' => false, 'error' => 'بيانات طلب الرشق غير مكتملة.'];
    }
    $payload = ['action' => 'add', 'service' => $providerId, 'link' => $link];
    if ($comments) {
        if (count($comments) !== $quantity) return ['ok' => false, 'error' => 'عدد التعليقات لا يطابق الكمية المطلوبة.'];
        $payload['comments'] = implode("\n", $comments);
    } else {
        $payload['quantity'] = $quantity;
    }
    $response = rshqApiRequest($site, $key, $payload);
    if (!is_object($response) || isset($response->error) || empty($response->order)) {
        return ['ok' => false, 'error' => is_object($response) ? (string) ($response->error ?? 'لم يؤكد المزود رقم الطلب.') : 'استجابة المزود غير صالحة.'];
    }
    return ['ok' => true, 'order_id' => (string) $response->order, 'snapshot' => $response];
}

function store_smm_refill(array $rshq, string $providerOrderId): array
{
    if (!function_exists('rshqApiRequest') || $providerOrderId === '') return ['ok' => false, 'error' => 'رقم طلب المزود غير صالح.'];
    $response = rshqApiRequest((string) ($rshq['sSite'] ?? ''), (string) ($rshq['sToken'] ?? ''), ['action' => 'refill', 'order' => $providerOrderId]);
    if (!is_object($response) || isset($response->error) || empty($response->refill)) {
        return ['ok' => false, 'error' => is_object($response) ? (string) ($response->error ?? 'لم يؤكد المزود رقم طلب التعويض.') : 'استجابة المزود غير صالحة.'];
    }
    return ['ok' => true, 'refill_id' => (string) $response->refill, 'snapshot' => (array) $response];
}

function store_smm_refill_status(array $rshq, string $refillId): ?array
{
    if (!function_exists('rshqApiRequest') || $refillId === '') return null;
    $response = rshqApiRequest((string) ($rshq['sSite'] ?? ''), (string) ($rshq['sToken'] ?? ''), ['action' => 'refill_status', 'refill' => $refillId]);
    if (!is_object($response) || isset($response->error)) return null;
    return (array) $response;
}

function store_smm_cancel(array $rshq, array $providerOrderIds): array
{
    $ids = array_values(array_unique(array_filter(array_map(static fn($id) => trim((string) $id), $providerOrderIds), static fn($id) => $id !== '')));
    if (!function_exists('rshqApiRequest') || !$ids) return ['ok' => false, 'error' => 'لا توجد أرقام طلبات صالحة للإلغاء.'];
    $response = rshqApiRequest((string) ($rshq['sSite'] ?? ''), (string) ($rshq['sToken'] ?? ''), ['action' => 'cancel', 'orders' => implode(',', $ids)]);
    if (is_object($response)) {
        if (isset($response->error) || (!isset($response->cancel) && !isset($response->orders))) {
            return ['ok' => false, 'error' => (string) ($response->error ?? 'لم يؤكد المزود استلام طلب الإلغاء.')];
        }
        return ['ok' => true, 'snapshot' => (array) $response];
    }
    if (is_array($response) && $response) {
        $acknowledged = !empty($response['cancel']) || !empty($response['orders']);
        if (!$acknowledged && array_is_list($response)) {
            foreach ($response as $item) {
                if (is_array($item) && !empty($item['cancel'])) { $acknowledged = true; break; }
                if (is_object($item) && !empty($item->cancel)) { $acknowledged = true; break; }
            }
        }
        if ($acknowledged) return ['ok' => true, 'snapshot' => $response];
    }
    return ['ok' => false, 'error' => 'استجابة الإلغاء غير صالحة أو لم يؤكد المزود استلام الطلب.'];
}

function store_smm_order_status(array $rshq, string $providerOrderId): ?array
{
    if (!function_exists('rshqApiRequest') || $providerOrderId === '') return null;
    $site = trim((string) ($rshq['sSite'] ?? ''));
    $key = trim((string) ($rshq['sToken'] ?? ''));
    if ($site === '' || $key === '') return null;
    $response = rshqApiRequest($site, $key, ['action' => 'status', 'order' => $providerOrderId]);
    if (!is_object($response) || isset($response->error) || !isset($response->status)) return null;
    $status = strtolower(trim((string) $response->status));
    $final = in_array($status, ['completed', 'canceled', 'cancelled', 'partial'], true);
    $local = store_map_provider_status($status, $final);
    $snapshot = (array) $response;
    return ['status' => $status, 'local' => $local, 'final' => $final, 'snapshot' => $snapshot];
}

function store_sync_smm_order(mysqli $db, array &$rshq, array $order): void
{
    $orderId = (int) ($order['id'] ?? 0);
    $providerOrderId = trim((string) ($order['provider_reference'] ?? ''));
    if ($orderId <= 0 || $providerOrderId === '' || in_array((string) ($order['status'] ?? ''), ['completed', 'refunded'], true)) {
        return;
    }
    $service = store_service($db, (int) ($order['service_id'] ?? 0));
    if (!$service || (string) ($service['provider'] ?? '') !== 'smm') return;
    $snapshot = store_smm_order_status($rshq, $providerOrderId);
    store_q($db, "UPDATE store_orders SET last_checked_at=NOW() WHERE id=?", 'i', [$orderId]);
    if (!$snapshot) {
        store_commit($db);
        return;
    }
    $result = json_encode($snapshot['snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $applied = store_apply_provider_snapshot(
        $db,
        $orderId,
        (string) $snapshot['local'],
        (string) $snapshot['status'],
        (bool) $snapshot['final'],
        $providerOrderId,
        (string) $result,
        (int) ($order['provider_total_minor'] ?? 0)
    );
    store_commit($db);
    if (!$applied) return;
    if (store_provider_result_requires_refund((string) $snapshot['status'], (bool) $snapshot['final'])) {
        store_refund_order($db, $rshq, array_merge($order, ['status' => $snapshot['local']]), 'ألغى مزود الرشق الطلب.', true);
    } elseif ($snapshot['local'] === 'completed') {
        store_notify_completion($db, $orderId);
    }
}
