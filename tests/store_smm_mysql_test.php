<?php
require_once __DIR__ . '/../wallet.php';
require_once __DIR__ . '/../store.php';

function rshqApiRequest($site, $key, array $params) {
    if (($params['action'] ?? '') === 'balance') return (object) ['balance' => '100.00', 'currency' => 'USD'];
    return (object) ['error' => 'Unexpected mocked action'];
}
function getServices($site, $key) {
    return [[
        'service' => 'test-smm-precision-001',
        'name' => 'اختبار مزود الرشق',
        'description' => 'Mock SMM product',
        'rate' => '0.50',
        'min' => 100,
        'max' => 10000,
        'category' => 'Instagram',
    ], [
        'service' => 'test-smm-comments-002',
        'name' => 'Custom Comments Test',
        'description' => 'Mock custom comments service',
        'type' => 'Custom Comments',
        'rate' => '1.00',
        'min' => 2,
        'max' => 100,
        'category' => 'Instagram',
    ]];
}

$host = getenv('WALLET_TEST_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('WALLET_TEST_DB_PORT') ?: 3306);
$user = getenv('WALLET_TEST_DB_USER') ?: 'root';
$password = getenv('WALLET_TEST_DB_PASSWORD') ?: 'root';
$name = getenv('WALLET_TEST_DB_NAME') ?: 'kilwa_wallet_test';

// This integration test deletes and rebuilds SMM catalog fixtures. Restrict it
// to the explicitly opted-in disposable local CI database.
if (getenv('WALLET_TEST_ALLOW_SCHEMA_RESET') !== '1'
    || $name !== 'kilwa_wallet_test'
    || !in_array($host, ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('Refusing destructive SMM integration test: explicit opt-in, local host, and kilwa_wallet_test database are required.');
}
$db = new mysqli($host, $user, $password, $name, $port);
if ($db->connect_errno) {
    fwrite(STDERR, "Could not connect to MySQL test database: {$db->connect_error}\n");
    exit(1);
}
$db->set_charset('utf8mb4');
$GLOBALS['smm_test_last_edit'] = null;
if (!function_exists('bot')) {
    function bot($method, $params = []) {
        if ($method === 'EditMessageText') $GLOBALS['smm_test_last_edit'] = $params;
        return (object) ['ok' => true];
    }
}
$passed = 0;
$check = static function (bool $condition, string $label) use (&$passed): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $passed++;
};

wallet_bootstrap($db);
store_bootstrap($db);
$check(store_usd_decimal_to_micros('0.000001') === 1, 'S7SH USD decimal parser preserves micro-dollar precision');
$check(store_usd_decimal_to_micros('1.234567') === 1234567, 'S7SH USD decimal parser preserves six fractional digits');
$check(store_usd_unit_micros_to_cents(5000, 1000) === 500, 'S7SH fractional-cent unit cost is multiplied before final cent rounding');
$check(store_usd_unit_micros_to_cents(5000, 1) === 1, 'S7SH sub-cent total is rounded up once to the minimum cent');
$check(store_usd_decimal_to_micros('1e2') === 0, 'S7SH invalid scientific-notation price is rejected');
$check(!store_service_has_verified_provider_cost(['provider' => 's7sh', 'provider_service_id' => null, 'cost_usd_cents' => 250]),
    'admin-created service without an official supplier identifier cannot be sold');
$check(!store_service_has_verified_provider_cost(['provider' => 'manual', 'provider_service_id' => 'manual-1', 'cost_usd_cents' => 250]),
    'manual price without a verified supplier cost cannot be sold as an official product');
$check(store_service_has_verified_provider_cost(['provider' => 's7sh', 'provider_service_id' => '123', 'cost_usd_cents' => 250]),
    'S7SH product requires and accepts a real supplier identifier and USD cost');
$check(store_service_has_verified_provider_cost(['provider' => 'canboso', 'provider_service_id' => 'cb-1', 'cost_usd_cents' => 250]),
    'Canboso product requires and accepts a real supplier identifier and USD cost');
$check(store_service_has_verified_provider_cost(['provider' => 'smm', 'provider_service_id' => 'smm-1', 'cost_usd_micros' => 1]),
    'SMM product requires an exact positive supplier USD cost');

// Legacy S7SH provider categories must be stored separately and their services
// mapped into the six curated market categories.
store_q($db, "DELETE FROM store_services WHERE provider='s7sh' AND provider_service_id='test-s7sh-category-scope'");
store_q($db, "DELETE FROM store_categories WHERE provider_category_id=990001");
$marketDefault = store_one($db, "SELECT id FROM store_categories WHERE category_scope='market' AND name='التطبيقات' LIMIT 1");
$defaultCount = (int)(store_one($db, "SELECT COUNT(*) AS c FROM store_categories WHERE category_scope='market' AND name IN ('التطبيقات','الألعاب','الجوال والاتصالات','بطاقات الهدايا','الاشتراكات','خدمات حصرية')")['c'] ?? 0);
$check($defaultCount === 6, 'six default market sections are seeded even when the legacy database is partially populated');
$check((bool)$marketDefault, 'default curated market categories exist');
$previousMarketRule = store_pricing_get_rule($db, 's7sh', (int)$marketDefault['id']);
$oldProviderCategory = store_category_id_for_name($db, 'Instagram', 'market');
store_q($db, "UPDATE store_categories SET provider_category_id=990001 WHERE id=?", 'i', [$oldProviderCategory]);
store_q($db, "INSERT INTO store_services (category_id,provider_category_id,name,provider,provider_service_id,cost_usd_cents,price_usd_cents,active) VALUES (?,?,?,'s7sh',?,100,120,1)",
    'iiss', [$oldProviderCategory,990001,'Test provider category service','test-s7sh-category-scope']);
store_pricing_save_rule($db, 's7sh', $oldProviderCategory, 'fixed', 25);
store_q($db, "DELETE FROM store_settings WHERE `key`='s7sh_category_scope_v1'");
store_migrate_s7sh_category_scope($db);
$internalCategory = store_one($db, "SELECT category_scope FROM store_categories WHERE id=?", 'i', [$oldProviderCategory]);
$mappedService = store_one($db, "SELECT category_id FROM store_services WHERE provider='s7sh' AND provider_service_id='test-s7sh-category-scope'");
$check(($internalCategory['category_scope'] ?? '') === 's7sh', 'S7SH provider category metadata is not exposed as a market section');
$check((int)($mappedService['category_id'] ?? 0) === (int)$marketDefault['id'], 'S7SH provider category service is mapped to the curated Apps market section');
$mappedRule = store_pricing_get_rule($db, 's7sh', (int)$marketDefault['id']);
$check(($mappedRule['mode'] ?? '') === 'fixed' && (int)($mappedRule['value'] ?? 0) === 25, 'S7SH category markup is preserved when remapping to a curated market section');
$check(store_category_id_for_provider($db, 990001, 'Instagram', store_categories($db, false, 'market')) === (int)$marketDefault['id'],
    'future S7SH imports reuse the curated market category mapping');
$marketGames = store_one($db, "SELECT id FROM store_categories WHERE category_scope='market' AND name='الألعاب' LIMIT 1");
$marketGift = store_one($db, "SELECT id FROM store_categories WHERE category_scope='market' AND name='بطاقات الهدايا' LIMIT 1");
$marketSubs = store_one($db, "SELECT id FROM store_categories WHERE category_scope='market' AND name='الاشتراكات' LIMIT 1");
$check(store_guess_category($db, 'PUBG Mobile Game', store_categories($db, false, 'market')) === (int)$marketGames['id'],
    'game provider categories map to the Games market section');
$check(store_guess_category($db, 'Google Play Gift Card', store_categories($db, false, 'market')) === (int)$marketGift['id'],
    'gift-card provider categories map to the Gift Cards market section');
$check(store_guess_category($db, 'YouTube Premium', store_categories($db, false, 'market')) === (int)$marketSubs['id'],
    'YouTube Premium maps to digital subscriptions before generic YouTube apps');
$check(store_guess_category($db, 'unrecognized supplier category', store_categories($db, false, 'market')) === 0,
    'unknown provider category never falls back to the first market row');
$youtubeLegacyId = store_category_id_for_name($db, 'YouTube', 'market');
$giftProviderCategoryId = store_category_id_for_name($db, 'Gift Cards', 's7sh');
store_q($db, "UPDATE store_categories SET provider_category_id=990002 WHERE id=?", 'i', [$giftProviderCategoryId]);
store_q($db, "INSERT INTO store_services (category_id,provider_category_id,name,provider,provider_service_id,cost_usd_cents,price_usd_cents,active) VALUES (?,?,?,'s7sh',?,100,120,1)",
    'iiss', [$youtubeLegacyId,990002,'Google Play Voucher','test-s7sh-repair-gift']);
store_q($db, "DELETE FROM store_settings WHERE `key`='s7sh_market_assignments_v1'");
store_migrate_s7sh_market_assignments_v1($db);
$repaired = store_one($db, "SELECT category_id FROM store_services WHERE provider='s7sh' AND provider_service_id='test-s7sh-repair-gift'");
$check((int)($repaired['category_id'] ?? 0) === (int)$marketGift['id'],
    'existing S7SH products are restored from preserved provider category IDs instead of remaining in YouTube');
store_q($db, "DELETE FROM store_services WHERE provider='s7sh' AND provider_service_id='test-s7sh-repair-gift'");
store_q($db, "DELETE FROM store_categories WHERE provider_category_id=990002");

store_q($db, "DELETE FROM store_services WHERE provider='s7sh' AND provider_service_id='test-s7sh-category-scope'");
store_q($db, "DELETE FROM store_categories WHERE id=?", 'i', [$oldProviderCategory]);

$legacyMarketSmmId = store_category_id_for_name($db, 'TikTok', 'market');
store_q($db, "DELETE FROM store_settings WHERE `key`='legacy_smm_market_cleanup_v2'");
store_migrate_legacy_smm_market_categories($db);
$legacySmmRow = store_one($db, "SELECT id FROM store_categories WHERE name='TikTok' AND category_scope='smm' LIMIT 1");
$check((bool)$legacySmmRow, 'legacy TikTok section is available in SMM administration');
$check(!in_array($legacyMarketSmmId, array_map(static fn($row) => (int)$row['id'], store_categories($db, false, 'market')), true),
    'legacy social-network sections do not appear in the market category list');
store_q($db, "DELETE FROM store_categories WHERE id=? AND category_scope='smm'", 'i', [$legacyMarketSmmId]);

if (($previousMarketRule['mode'] ?? '') !== '') {
    store_pricing_save_rule($db, 's7sh', (int)$marketDefault['id'], (string)$previousMarketRule['mode'], (int)$previousMarketRule['value']);
} else {
    store_q($db, "DELETE FROM store_pricing_rules WHERE provider='s7sh' AND category_id=?", 'i', [(int)$marketDefault['id']]);
}

store_q($db, "DELETE o FROM store_offers o INNER JOIN store_services s ON s.id=o.service_id WHERE s.provider='smm' AND s.provider_service_id='test-smm-precision-001'");
store_q($db, "DELETE FROM store_services WHERE provider='smm' AND provider_service_id IN ('test-smm-precision-001','test-smm-comments-002')");
$categoryId = store_category_id_for_name($db, 'الرشق');
$smmCategoryId = store_category_id_for_name($db, 'قسم انستغرام', 'smm');
$marketCategoryId = store_category_id_for_name($db, 'قسم انستغرام', 'market');
$check($marketCategoryId !== $smmCategoryId, 'same category label can exist independently in market and SMM namespaces');
$check((int)(store_one($db, "SELECT COUNT(*) AS c FROM store_categories WHERE category_scope='market' AND name='قسم انستغرام'")['c'] ?? 0) === 1, 'market namespace retains its own category row');
$check((int)(store_one($db, "SELECT COUNT(*) AS c FROM store_categories WHERE category_scope='smm' AND name='قسم انستغرام'")['c'] ?? 0) === 1, 'SMM namespace retains its own category row');
$subscriptionCategoryId = store_category_id_for_name($db, 'الاشتراكات', 'subscriptions');
$check(!in_array($subscriptionCategoryId, array_map(static fn($row) => (int)$row['id'], store_categories($db, true, 'market')), true),
    'digital subscriptions categories are excluded from the S7SH market catalog');
$check(!in_array($subscriptionCategoryId, array_map(static fn($row) => (int)$row['id'], store_categories($db, true, 'smm')), true),
    'digital subscriptions categories are excluded from the SMM catalog');
store_pricing_save_rule($db, 'smm', $smmCategoryId, 'percent', 300);
store_pricing_save_rule($db, 's7sh', $categoryId, 'fixed', 10);
$check(store_pricing_sale_cents($db, 's7sh', $categoryId, 1000) === 1010,
    'S7SH section can independently apply a fixed ten-cent profit');
$check(store_pricing_sale_cents($db, 's7sh', $categoryId, 1000, 999) === 999,
    'S7SH per-product sale override takes priority over section markup');
$check(store_pricing_sale_cents($db, 'smm', $smmCategoryId, 1000) === 1030,
    'SMM percentage rule remains independent from S7SH fixed-profit rule');

[$ok, $message] = store_smm_sync_catalog($db, [
    'sSite' => 'mock.example', 'sToken' => 'mock-key',
    'qsm' => ['قسم انستغرام-old-section'],
    'NAMES' => ['old-section' => 'قسم انستغرام'],
    'IFWORK>' => ['old-section' => 'WORK'],
    'IDSSS' => ['old-section' => ['test-smm-precision-001']],
]);
$check($ok, 'mock SMM catalog sync succeeds with USD-confirmed provider');
$service = store_one($db, "SELECT * FROM store_services WHERE provider='smm' AND provider_service_id='test-smm-precision-001' LIMIT 1");
$check((bool) $service, 'SMM sync inserted its isolated provider fixture');
$offer = store_one($db, "SELECT * FROM store_offers WHERE service_id=? LIMIT 1", 'i', [(int) $service['id']]);
$check((bool) $offer, 'SMM sync created an offer fixture');
// Legacy point prices are retained only as historical compatibility data.
store_q($db, 'UPDATE store_services SET price_points=120 WHERE id=?', 'i', [(int) $service['id']]);
store_q($db, 'UPDATE store_offers SET price_points=60 WHERE id=?', 'i', [(int) $offer['id']]);
$check((bool) $service, 'SMM service imported');
$section = store_one($db, "SELECT name FROM store_categories WHERE id=? LIMIT 1", 'i', [(int) $service['category_id']]);
$check(($section['name'] ?? '') === 'قسم انستغرام', 'legacy SMM section name is restored in the USD catalog');
$scopeRow = store_one($db, "SELECT category_scope FROM store_categories WHERE id=? LIMIT 1", 'i', [(int)$service['category_id']]);
$check(($scopeRow['category_scope'] ?? '') === 'smm', 'imported SMM service is linked only to the SMM category namespace');
$check((int) $service['cost_usd_micros'] === 500000, 'exact provider USD micros persisted');
$commentsService = store_one($db, "SELECT * FROM store_services WHERE provider='smm' AND provider_service_id='test-smm-comments-002' LIMIT 1");
$commentsFields = json_decode((string)($commentsService['requirements'] ?? ''), true);
$check((bool) $commentsService, 'custom comments SMM service imported');
$check(($commentsFields[1]['key'] ?? '') === 'smm_comments' && ($commentsFields[1]['type'] ?? '') === 'textarea', 'custom comments service asks for multiline comments instead of quantity');

$check((int) $service['price_usd_cents'] === 2, 'section percentage applied once to the one-unit catalog display');
$offer = store_one($db, "SELECT * FROM store_offers WHERE service_id=? AND provider='smm' LIMIT 1", 'i', [(int) $service['id']]);
$check((bool) $offer, 'SMM offer imported');
$check(($offer['group_label'] ?? '') === 'Instagram', 'provider category is preserved as an offer group inside الرشق');
store_show_provider_categories($db, [], 1, 1, 'smm');
$smmMenu = json_decode((string) ($GLOBALS['smm_test_last_edit']['reply_markup'] ?? ''), true);
$smmCallbacks = [];
foreach (($smmMenu['inline_keyboard'] ?? []) as $buttonRow) {
    foreach ($buttonRow as $button) $smmCallbacks[] = (string) ($button['callback_data'] ?? '');
}
$check((bool) array_filter($smmCallbacks, static fn($callback) => str_starts_with($callback, 'st|cbc|smm|')),
    'SMM catalog is exposed as a provider-scoped rshq section');
$marketRows = store_categories($db, true, 'market');
$check(!in_array($smmCategoryId, array_map(static fn($row) => (int)$row['id'], $marketRows), true),
    'SMM categories are excluded from the market category list');
store_show_provider_services($db, [], 1, 1, 'smm', (int) $service['category_id'], 0);
$smmServiceMenu = json_decode((string) ($GLOBALS['smm_test_last_edit']['reply_markup'] ?? ''), true);
$smmServiceCallbacks = [];
foreach (($smmServiceMenu['inline_keyboard'] ?? []) as $buttonRow) {
    foreach ($buttonRow as $button) $smmServiceCallbacks[] = (string) ($button['callback_data'] ?? '');
}
$check((bool) array_filter($smmServiceCallbacks, static fn($callback) => str_starts_with($callback, 'st|cs|') && str_ends_with($callback, '|smm')),
    'SMM service selection preserves provider scope for USD checkout');
$check(store_smm_sale_price_cents($db, $service, $offer, 1000) === 52, '3 percent markup is calculated from exact $0.50 supplier cost at 1,000 units');

[$okAgain] = store_smm_sync_catalog($db, [
    'sSite' => 'mock.example', 'sToken' => 'mock-key',
    'qsm' => ['قسم انستغرام-old-section'],
    'NAMES' => ['old-section' => 'قسم انستغرام'],
    'IFWORK>' => ['old-section' => 'WORK'],
    'IDSSS' => ['old-section' => ['test-smm-precision-001']],
]);
$serviceAgain = store_one($db, "SELECT * FROM store_services WHERE id=? LIMIT 1", 'i', [(int) $service['id']]);
$offerAgainLegacy = store_one($db, "SELECT * FROM store_offers WHERE id=? LIMIT 1", 'i', [(int) $offer['id']]);
$check($okAgain && (int) $serviceAgain['price_usd_cents'] === 2, 'repeated sync does not compound the section markup');
$check((int) $serviceAgain['price_points'] === 120 && (int) $offerAgainLegacy['price_points'] === 60,
    'repeated SMM provider sync preserves legacy points columns without using them for USD pricing');

store_q($db, "UPDATE store_offers SET price_override_cents=200 WHERE id=?", 'i', [(int) $offer['id']]);
[$okOverride] = store_smm_sync_catalog($db, [
    'sSite' => 'mock.example', 'sToken' => 'mock-key',
    'qsm' => ['قسم انستغرام-old-section'],
    'NAMES' => ['old-section' => 'قسم انستغرام'],
    'IFWORK>' => ['old-section' => 'WORK'],
    'IDSSS' => ['old-section' => ['test-smm-precision-001']],
]);
$serviceAgain = store_one($db, "SELECT * FROM store_services WHERE id=? LIMIT 1", 'i', [(int) $service['id']]);
$offerAgain = store_one($db, "SELECT * FROM store_offers WHERE id=? LIMIT 1", 'i', [(int) $offer['id']]);
$check($okOverride && (int) $offerAgain['price_override_cents'] === 200, 'per-product SMM override survives repeated sync');
$check(store_smm_sale_price_cents($db, $serviceAgain, $offerAgain, 1000) === 200, 'per-product override takes priority over section percentage and is scaled per thousand');

store_q($db, "DELETE FROM store_offers WHERE service_id=?", 'i', [(int) $service['id']]);
store_q($db, "DELETE o FROM store_offers o INNER JOIN store_services s ON s.id=o.service_id WHERE s.provider='smm' AND s.provider_service_id='test-smm-comments-002'");
store_q($db, "DELETE FROM store_services WHERE provider='smm' AND provider_service_id='test-smm-comments-002'");
store_q($db, "DELETE FROM store_services WHERE id=?", 'i', [(int) $service['id']]);
store_commit($db);
fwrite(STDOUT, "SMM MySQL integration tests passed: {$passed}\n");
