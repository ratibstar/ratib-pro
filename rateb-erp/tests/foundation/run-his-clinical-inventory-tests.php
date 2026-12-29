<?php
declare(strict_types=1);

/**
 * Read-only clinical inventory readiness across companies and facilities.
 * Throwaway rateb_test_* databases only. No production migration.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
$host = (string) (getenv('HIS_TEST_DB_HOST') ?: '127.0.0.1');
$port = (int) (getenv('HIS_TEST_DB_PORT') ?: 3306);
$user = (string) (getenv('HIS_TEST_DB_USER') ?: 'rateb');
$password = (string) (getenv('HIS_TEST_DB_PASS') !== false ? getenv('HIS_TEST_DB_PASS') : 'rateb');
$erpDb = 'rateb_test_inventory_erp';

foreach (['RATEB_ENV', 'APP_ENV'] as $envKey) {
    if (strtolower((string) getenv($envKey)) === 'production') {
        fwrite(STDERR, "Refusing to run: {$envKey}=production\n");
        exit(2);
    }
}
if (!in_array($host, ['127.0.0.1', 'localhost', '::1', 'mysql'], true)) {
    fwrite(STDERR, "Refusing to run against non-local host {$host}\n");
    exit(2);
}

require_once $root . '/app/Core/Bootstrap.php';
\Rateb\App\Core\Bootstrap::init($root);

use Rateb\App\Foundation\HisClinicalInventoryService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisModuleCatalog;
use Rateb\App\His\HisNavigationCatalog;
use Rateb\App\Services\Help\HelpAssistantService;
use Rateb\App\Services\Help\HelpContentBuilder;

$failed = 0;
$passed = 0;
$check = static function (string $label, bool $ok) use (&$failed, &$passed): void {
    if ($ok) {
        $passed++;
        echo "PASS  {$label}\n";
        return;
    }
    $failed++;
    echo "FAIL  {$label}\n";
};

$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$admin = new PDO('mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4', $user, $password, $options);
if (!preg_match('/^rateb_test_[a-z0-9_]+$/', $erpDb)) {
    fwrite(STDERR, "Refusing to run against non-test database {$erpDb}\n");
    exit(2);
}
$admin->exec('DROP DATABASE IF EXISTS `' . $erpDb . '`');
$admin->exec('CREATE DATABASE `' . $erpDb . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$erp = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $erpDb . ';charset=utf8mb4', $user, $password, $options);

$erp->exec(<<<'SQL'
CREATE TABLE rateb_companies (id INT UNSIGNED PRIMARY KEY, name VARCHAR(190) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_branches (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, name VARCHAR(190) NOT NULL, code VARCHAR(40) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_warehouses (
  id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, branch_id INT UNSIGNED NULL, name VARCHAR(150) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'active'
) ENGINE=InnoDB;
CREATE TABLE rateb_inventory (
  id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, warehouse_id INT UNSIGNED NULL, branch_id INT UNSIGNED NULL,
  item_code VARCHAR(20) NULL, item_name VARCHAR(255) NOT NULL, sku VARCHAR(80) NULL, quantity DECIMAL(12,3) NOT NULL DEFAULT 0,
  unit VARCHAR(30) NOT NULL DEFAULT 'unit', expiry_date DATE NULL, status VARCHAR(20) NOT NULL DEFAULT 'active'
) ENGINE=InnoDB;
CREATE TABLE rateb_inventory_batches (
  id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, inventory_id INT UNSIGNED NOT NULL, batch_no VARCHAR(80) NOT NULL,
  quantity DECIMAL(12,3) NOT NULL DEFAULT 0, expiry_date DATE NULL, warehouse_id INT UNSIGNED NULL, branch_id INT UNSIGNED NULL
) ENGINE=InnoDB;
INSERT INTO rateb_companies VALUES (1,'Synthetic Hospital A','active'),(2,'Synthetic Clinic B','active'),(3,'Synthetic New Clinic','active');
INSERT INTO rateb_branches VALUES (10,1,'A Main','A-MAIN','active'),(11,1,'A North','A-NORTH','active'),(20,2,'B Main','B-MAIN','active'),(30,3,'C Main','C-MAIN','active');
INSERT INTO rateb_warehouses VALUES (100,1,10,'A Main Store','active'),(110,1,11,'A North Store','active'),(200,2,20,'B Store','active'),(190,1,NULL,'A Unbranched','active');
INSERT INTO rateb_inventory VALUES
 (1,1,100,10,'MED-A','Saline A','SAL-A',12.000,'box','2026-12-01','active'),
 (2,1,110,11,'MED-N','Gauze North','GAU-N',4.000,'pack','2027-01-10','active'),
 (3,1,190,NULL,'MED-U','Company swab','SWB-U',2.000,'box',NULL,'active'),
 (4,2,200,20,'MED-B','Saline B','SAL-B',8.000,'box','2026-11-01','expired');
INSERT INTO rateb_inventory_batches VALUES
 (11,1,1,'AA1001',6.000,'2026-12-01',100,10),
 (12,1,2,'AA1002',4.000,'2027-01-10',110,11),
 (21,2,4,'BB2001',8.000,'2026-11-01',200,20);
SQL);

$beforeItems = (int) $erp->query('SELECT COUNT(*) FROM rateb_inventory')->fetchColumn();
$beforeBatches = (int) $erp->query('SELECT COUNT(*) FROM rateb_inventory_batches')->fetchColumn();
$service = new HisClinicalInventoryService($erp);
$today = '2026-12-29';
$companyA = $service->overview(1, null, $today);
$companyB = $service->overview(2, null, $today);
$companyC = $service->overview(3, null, $today);
$north = $service->overview(1, [11], $today);

$check('company A lists its items and not company B', in_array('Saline A', array_column($companyA['items'], 'item_name'), true) && !in_array('Saline B', array_column($companyA['items'], 'item_name'), true));
$check('company B stays inside company B', array_column($companyB['items'], 'item_name') === ['Saline B'] && array_column($companyB['batches'], 'batch_no') === ['BB2001']);
$check('new company with no stock starts empty', $companyC['items'] === [] && $companyC['batches'] === [] && $companyC['counts'] === ['items' => 0, 'batches' => 0, 'expired' => 0, 'near_expiry' => 0]);
$check('company A shows batches with quantity and expiry', ($companyA['batches'][0]['batch_no'] ?? '') === 'AA1001' && ($companyA['batches'][0]['quantity'] ?? '') === '6.000' && ($companyA['batches'][0]['expiry_date'] ?? '') === '2026-12-01');
$states = [];
foreach ($companyA['items'] as $row) {
    $states[(string) $row['item_name']] = (string) $row['expiry_state'];
}
$check('expired item is marked expired', ($states['Saline A'] ?? '') === 'expired');
$check('item expiring within 30 days is marked near expiry', ($states['Gauze North'] ?? '') === 'near_expiry');
$check('item without expiry is marked as having no expiry', ($states['Company swab'] ?? '') === 'none');
$check('status expired is treated as expired even without relying on the date alone', HisClinicalInventoryService::expiryState('2027-06-01', 'expired', $today) === 'expired');
$check('facility-limited view keeps north stock and hides main and unbranched stock', array_column($north['items'], 'item_name') === ['Gauze North'] && array_column($north['batches'], 'batch_no') === ['AA1002']);
$check('empty facility scope returns no stock', $service->overview(1, [], $today)['items'] === []);
$check('readiness view does not change item or batch counts', (int) $erp->query('SELECT COUNT(*) FROM rateb_inventory')->fetchColumn() === $beforeItems && (int) $erp->query('SELECT COUNT(*) FROM rateb_inventory_batches')->fetchColumn() === $beforeBatches);
$source = (string) file_get_contents($root . '/app/Foundation/HisClinicalInventoryService.php');
$check('inventory service reads existing ERP tables and does not write', str_contains($source, 'rateb_inventory') && str_contains($source, 'rateb_inventory_batches') && !preg_match('/\b(INSERT|UPDATE|DELETE)\b/', $source));
$check('inventory module is phase 5 and non-clinical', (HisModuleCatalog::module('inventory')['phase'] ?? 0) === 5 && (HisModuleCatalog::module('inventory')['clinical'] ?? true) === false);
$check('inventory requires foundation admin, not a chart permission', HisModuleCatalog::permissionFor('inventory') === 'his.foundation.admin');
$nav = null;
foreach (HisNavigationCatalog::groups() as $group) {
    foreach ($group['items'] as $item) {
        if (($item['id'] ?? '') === 'inventory') {
            $nav = $item;
        }
    }
}
$check('inventory navigation opens the implemented readiness screen', is_array($nav) && ($nav['status'] ?? '') === HisNavigationCatalog::EXISTING && HisNavigationCatalog::hrefFor($nav, false) === 'his/inventory');
$check('clinical charts stay closed', HisAccess::clinicalOpen() === false);

$article = null;
foreach (HelpContentBuilder::articles() as $row) {
    if (($row['slug'] ?? '') === 'his-clinical-inventory') {
        $article = $row;
    }
}
$check('help center article describes clinical inventory readiness', is_array($article) && str_contains((string) ($article['sections']['what']['en'] ?? ''), 'read-only'));
$_SESSION = [];
$assistant = new HelpAssistantService();
$answer = $assistant->ask('How do I review clinical inventory readiness?', ['locale' => 'en', 'route' => 'admin/his/inventory']);
$check('intelligent assistant answers clinical inventory readiness from the help center', ($answer['has_answer'] ?? false) === true && (string) (($answer['article']['slug'] ?? '')) === 'his-clinical-inventory');

if (getenv('HIS_TEST_KEEP_DB') !== '1') {
    $admin->exec('DROP DATABASE IF EXISTS `' . $erpDb . '`');
}
echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
