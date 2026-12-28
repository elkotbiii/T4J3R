<?php
// Deterministic integration coverage for the real S7SH catalog-import path.
require_once __DIR__ . '/../wallet.php';
require_once __DIR__ . '/../store.php';

$host = getenv('WALLET_TEST_DB_HOST') ?: '127.0.0.1';
$user = getenv('WALLET_TEST_DB_USER') ?: 'root';
$pass = getenv('WALLET_TEST_DB_PASSWORD') ?: '';
$name = getenv('WALLET_TEST_DB_NAME') ?: 'kilwa_wallet_test';
$port = (int) (getenv('WALLET_TEST_DB_PORT') ?: 3306);

if (getenv('WALLET_TEST_ALLOW_SCHEMA_RESET') !== '1'
    || $name !== 'kilwa_wallet_test'
    || !in_array($host, ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('Refusing S7SH integration test outside the explicitly enabled local disposable kilwa_wallet_test database.');
}

final class StoreS7SHCatalogMock extends StoreS7SH
{
    public ?float $packagePrice = 1.25;

    public function __construct()
    {
        parent::__construct('https://example.invalid/api/client/v1', 'test-key', 'test-secret');
    }

    public function categories(): array
    {
        return [
            'ok' => true,
            'data' => ['data' => [['id' => $GLOBALS['ciProviderCategoryId'], 'name' => 'CI S7SH Regression']]],
            'error' => null,
            'status' => 200,
            'code' => '',
        ];
    }

    public function list_all_services(): array
    {
        return [[[
            'id' => $GLOBALS['ciProviderServiceId'],
            'name' => 'CI S7SH Regression Service',
            'description' => 'Mocked provider catalog regression',
            'category_id' => $GLOBALS['ciProviderCategoryId'],
            'is_available' => true,
            'api_orderable' => true,
            'pricing' => [
                'mode' => 'packages',
                'packages' => [[
                    'id' => $GLOBALS['ciProviderPackageId'],
                    'name' => 'CI S7SH Regression Package',
                    ...($this->packagePrice !== null ? ['price' => number_format($this->packagePrice, 2, '.', '')] : []),
                    'is_available' => true,
                ]],
            ],
        ]], null];
    }
}

$db = new mysqli($host, $user, $pass, $name, $port);
$db->set_charset('utf8mb4');
wallet_bootstrap($db);
store_bootstrap($db);

$token = bin2hex(random_bytes(6));
$ciProviderCategoryId = random_int(700000000, 799999999);
$ciProviderPackageId = random_int(700000000, 799999999);
$ciProviderServiceId = 'ci-s7sh-' . $token;
$categoryName = 'CI S7SH Regression ' . $token;
$categoryId = 0;
$serviceId = 0;
$offerId = 0;
$passed = 0;
$check = static function (bool $condition, string $message) use (&$passed): void {
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
    $passed++;
};

try {
    $category = $db->prepare("INSERT INTO store_categories (name,emoji,sort,active,provider_category_id,category_scope) VALUES (?,'',900,1,?,'s7sh')");
    $category->bind_param('si', $categoryName, $ciProviderCategoryId);
    $category->execute();
    $categoryId = (int) $category->insert_id;
    $category->close();

    $service = $db->prepare("INSERT INTO store_services (category_id,name,provider,provider_service_id,price_points,price_usd_cents,cost_usd_cents,active) VALUES (?, 'CI S7SH Regression Service','s7sh',?,120,200,100,1)");
    $service->bind_param('is', $categoryId, $ciProviderServiceId);
    $service->execute();
    $serviceId = (int) $service->insert_id;
    $service->close();

    $offer = $db->prepare("INSERT INTO store_offers (service_id,provider,provider_package_id,provider_section_id,provider_option_id,name,qty,price_points,price_usd_cents,cost_usd_cents,active) VALUES (?,'s7sh',?,'','','CI S7SH Regression Package',1,60,150,100,1)");
    $offer->bind_param('ii', $serviceId, $ciProviderPackageId);
    $offer->execute();
    $offerId = (int) $offer->insert_id;
    $offer->close();

    $mock = new StoreS7SHCatalogMock();
    [$okFirst, $messageFirst] = store_import_catalog($db, null, $mock);
    $check($okFirst, 'first mocked S7SH catalog import succeeds: ' . $messageFirst);

    $mock->packagePrice = 1.75;
    [$okSecond, $messageSecond] = store_import_catalog($db, null, $mock);
    $check($okSecond, 'second mocked S7SH catalog import succeeds: ' . $messageSecond);

    $stmt = $db->prepare("SELECT s.price_points AS service_points,s.price_usd_cents AS service_usd,s.cost_usd_cents AS service_cost,s.name AS service_name,o.price_points AS offer_points,o.price_usd_cents AS offer_usd,o.cost_usd_cents AS offer_cost,o.name AS offer_name,o.provider_package_id FROM store_services s JOIN store_offers o ON o.service_id=s.id WHERE s.id=? AND o.id=?");
    $stmt->bind_param('ii', $serviceId, $offerId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $check($row !== null, 'existing S7SH service and package remain present after re-import');
    $check((int) $row['service_points'] === 120, 'service legacy price_points remains unchanged after real import path');
    $check((int) $row['offer_points'] === 60, 'offer legacy price_points remains unchanged after real import path');
    $check((int) $row['service_cost'] === 175 && (int) $row['offer_cost'] === 175, 'provider USD cost updates to the second catalog price');
    $check((int) $row['service_usd'] > 0 && (int) $row['offer_usd'] > 0, 'service and offer USD retail prices remain populated');
    $check((int) $row['provider_package_id'] === $ciProviderPackageId, 'provider package identity remains correctly linked');
    $check($row['service_name'] === 'CI S7SH Regression Service' && $row['offer_name'] === 'CI S7SH Regression Package', 'provider names are refreshed through the real importer');

    // Missing provider price must preserve the previous valid USD service and offer.
    $mock->packagePrice = null;
    [$okMissingPrice, $messageMissingPrice] = store_import_catalog($db, null, $mock);
    $check($okMissingPrice, 'catalog import safely skips active package with missing price: ' . $messageMissingPrice);
    $check(str_contains($messageMissingPrice, 'سعر نشط صفر/مفقود 1'), 'sync summary reports the active zero-price skip reason');

    $stmt = $db->prepare("SELECT s.cost_usd_cents AS service_cost,s.price_usd_cents AS service_usd,s.active AS service_active,o.cost_usd_cents AS offer_cost,o.price_usd_cents AS offer_usd,o.active AS offer_active FROM store_services s JOIN store_offers o ON o.service_id=s.id WHERE s.id=? AND o.id=?");
    $stmt->bind_param('ii', $serviceId, $offerId);
    $stmt->execute();
    $preserved = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $check($preserved !== null, 'service and offer remain present after missing-price import');
    $check((int) $preserved['service_cost'] === 175 && (int) $preserved['offer_cost'] === 175, 'missing provider price does not overwrite known USD costs');
    $check((int) $preserved['service_usd'] > 0 && (int) $preserved['offer_usd'] > 0, 'missing provider price does not erase USD retail prices');
    $check((int) $preserved['service_active'] === 1 && (int) $preserved['offer_active'] === 1, 'missing provider price does not deactivate existing service or offer');

    echo "S7SH catalog integration tests passed: {$passed}\n";
} finally {
    if ($offerId > 0) {
        $stmt = $db->prepare('DELETE FROM store_offers WHERE id=?');
        $stmt->bind_param('i', $offerId);
        $stmt->execute();
        $stmt->close();
    }
    if ($serviceId > 0) {
        $stmt = $db->prepare('DELETE FROM store_services WHERE id=?');
        $stmt->bind_param('i', $serviceId);
        $stmt->execute();
        $stmt->close();
    }
    if ($categoryId > 0) {
        $stmt = $db->prepare('DELETE FROM store_categories WHERE id=?');
        $stmt->bind_param('i', $categoryId);
        $stmt->execute();
        $stmt->close();
    }
    $db->commit();
    $db->close();
}
