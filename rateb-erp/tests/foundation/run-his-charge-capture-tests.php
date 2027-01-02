<?php
declare(strict_types=1);

/**
 * Cash charge capture against an encounter and the facility cash price.
 * Throwaway rateb_test_* databases only. No ERP invoice and no production host.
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
$erpDb = (string) (getenv('HIS_CHARGE_ERP_DB') ?: 'rateb_test_charge_erp');
$hisDb = (string) (getenv('HIS_CHARGE_HIS_DB') ?: 'rateb_test_charge_his');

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
foreach ([$erpDb, $hisDb] as $name) {
    if (!preg_match('/^rateb_test_[a-z0-9_]+$/', $name)) {
        fwrite(STDERR, "Refusing to run against non-test database {$name}\n");
        exit(2);
    }
}

require_once $root . '/app/Core/Bootstrap.php';
\Rateb\App\Core\Bootstrap::init($root);

use Rateb\App\Foundation\DatabaseHisScopeSource;
use Rateb\App\Foundation\ErpRbacHisPermissionSource;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisChargeCaptureService;
use Rateb\App\Foundation\HisEncounterService;
use Rateb\App\Foundation\HisMasterDataService;
use Rateb\App\Foundation\HisPatientService;
use Rateb\App\Foundation\HisPermissionCatalog;
use Rateb\App\Foundation\HisPriceListService;
use Rateb\App\Foundation\HisRoleChangeAudit;
use Rateb\App\Foundation\HisRoleTemplateService;
use Rateb\App\Foundation\HisServiceCatalogService;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisMigrationRunner;
use Rateb\App\His\HisModuleCatalog;
use Rateb\App\His\HisNavigationCatalog;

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
$throws = static function (callable $work, string $code): bool {
    try {
        $work();
    } catch (Throwable $e) {
        return $e->getMessage() === $code;
    }

    return false;
};

$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
];
$admin = new PDO('mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4', $user, $password, $options);
foreach ([$erpDb, $hisDb] as $name) {
    $admin->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    $admin->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}
$erp = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $erpDb . ';charset=utf8mb4', $user, $password, $options);
$his = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $hisDb . ';charset=utf8mb4', $user, $password, $options);
(new HisMigrationRunner($his, $hisDb, $erpDb, $root . '/migrations-his'))->run();

$erp->exec(<<<'SQL'
CREATE TABLE rateb_companies (id INT UNSIGNED PRIMARY KEY, name VARCHAR(190) NOT NULL, slug VARCHAR(190) NULL, status ENUM('active','suspended','pending') NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_branches (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, name VARCHAR(190) NOT NULL, code VARCHAR(40) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_users (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NULL, name VARCHAR(190) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE, is_super_admin TINYINT(1) NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_roles (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NULL, name VARCHAR(100) NOT NULL, slug VARCHAR(100) NOT NULL, description TEXT NULL, is_system TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uk_company_slug (company_id, slug)) ENGINE=InnoDB;
CREATE TABLE rateb_permissions (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, slug VARCHAR(100) NOT NULL UNIQUE, module VARCHAR(50) NULL, description TEXT NULL, created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB;
CREATE TABLE rateb_role_permissions (role_id INT UNSIGNED NOT NULL, permission_id INT UNSIGNED NOT NULL, PRIMARY KEY (role_id, permission_id)) ENGINE=InnoDB;
CREATE TABLE rateb_user_roles (user_id INT UNSIGNED NOT NULL, role_id INT UNSIGNED NOT NULL, PRIMARY KEY (user_id, role_id)) ENGINE=InnoDB;
CREATE TABLE rateb_user_branches (user_id INT UNSIGNED NOT NULL, branch_id INT UNSIGNED NOT NULL, PRIMARY KEY (user_id, branch_id)) ENGINE=InnoDB;
CREATE TABLE rateb_invoices (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NOT NULL, invoice_no VARCHAR(50) NOT NULL) ENGINE=InnoDB;
INSERT INTO rateb_companies VALUES (1,'Synthetic Hospital A','syn-a','active'),(2,'Synthetic Clinic B','syn-b','active');
INSERT INTO rateb_branches VALUES (10,1,'A Main','A-MAIN','active'),(11,1,'A North','A-NORTH','active'),(20,2,'B Main','B-MAIN','active');
INSERT INTO rateb_users VALUES
 (1,1,'Physician A','phys@test.invalid',0,'active'),
 (7,1,'Sysadmin A','admin@test.invalid',0,'active'),
 (8,1,'Accountant A','acct@test.invalid',0,'active'),
 (9,1,'Accountant North','acctn@test.invalid',0,'active'),
 (11,2,'Accountant B','acctb@test.invalid',0,'active');
INSERT INTO rateb_user_branches VALUES (9,11);
SQL);
$erp->exec((string) file_get_contents($root . '/migrations/299_his_rbac_permissions.sql'));
HisRoleChangeAudit::useAuditFactory(static fn (): SensitiveAuditService => new SensitiveAuditService($his));
$templates = new HisRoleTemplateService($erp);
$templates->ensureForCompany(1);
$templates->ensureForCompany(2);
$roleId = static function (int $companyId, string $key) use ($erp): int {
    $stmt = $erp->prepare('SELECT id FROM rateb_roles WHERE company_id = :c AND slug = :s');
    $stmt->execute(['c' => $companyId, 's' => HisPermissionCatalog::roleSlug($key)]);

    return (int) $stmt->fetchColumn();
};
$assign = static function (int $userId, int $role) use ($erp): void {
    $erp->prepare('INSERT INTO rateb_user_roles VALUES (:u, :r)')->execute(['u' => $userId, 'r' => $role]);
};
$assign(1, $roleId(1, 'physician'));
$assign(7, $roleId(1, 'system_administrator'));
$assign(8, $roleId(1, 'accountant'));
$assign(9, $roleId(1, 'accountant'));
$assign(11, $roleId(2, 'accountant'));

$migration = (string) file_get_contents($root . '/migrations-his/0008_his_charge_capture.php');
$check('charge capture stays in the HIS database', str_contains($migration, 'his_charges') && !str_contains($migration, 'rateb_') && !preg_match('/REFERENCES\s+(?!his_)/', $migration));
$check('HIS migration created the charge table', $his->query("SHOW TABLES LIKE 'his_charges'")->fetchColumn() === 'his_charges');
$check('ERP test database has no charge table', $erp->query("SHOW TABLES LIKE 'his_charges'")->fetchColumn() === false);
$check('charge capture requires billing finalize', HisModuleCatalog::permissionFor('charge-capture') === 'his.billing.finalize');
$check('navigation links charge capture', in_array('his/charge-capture', HisNavigationCatalog::linkedHrefs(), true));
$check('clinical charts stay closed', HisAccess::clinicalOpen() === false);

$authz = new HisAuthorizationService(
    new ErpRbacHisPermissionSource($erp),
    new DatabaseHisScopeSource($erp, static fn () => $his)
);
$check('accountant can finalize billing and cannot read patients', $authz->can(8, 1, 'his.billing.finalize') && !$authz->can(8, 1, 'his.patient.read'));
$check('physician cannot finalize billing', !$authz->can(1, 1, 'his.billing.finalize'));
$check('foundation administrator cannot finalize billing', !$authz->can(7, 1, 'his.billing.finalize'));
HisAccess::configure($authz, static fn (): array => ['user_id' => 8, 'company_id' => 1, 'branch_id' => null], static fn (): bool => false);
$check('accountant can open charge capture', HisAccess::canOpenModule('charge-capture') === true);
HisAccess::configure($authz, static fn (): array => ['user_id' => 1, 'company_id' => 1, 'branch_id' => null], static fn (): bool => false);
$check('physician cannot open charge capture', HisAccess::canOpenModule('charge-capture') === false);
HisAccess::configure(null, null, null);

(new HisMasterDataService($erp, $his))->create(1, 7, [
    'category' => 'service_category',
    'code' => 'CONS',
    'name' => 'Consultation',
    'name_ar' => 'استشارة',
    'branch_id' => 0,
    'org_unit_id' => 0,
], null);
$catalog = new HisServiceCatalogService($erp, $his);
$service = $catalog->create(1, 7, [
    'code' => 'consult',
    'name' => 'Consultation',
    'name_ar' => 'استشارة',
    'category_code' => 'CONS',
]);
$prices = new HisPriceListService($erp, $his);
$prices->save(1, 7, [
    'branch_id' => 10,
    'service_id' => (int) $service['id'],
    'payer_class' => 'cash',
    'amount' => '150.00',
], null);

$patients = new HisPatientService($erp, $his);
$patient = $patients->create(1, 7, [
    'name_en' => 'Amina Saleh',
    'name_ar' => 'أمينة صالح',
    'sex' => 'female',
    'date_of_birth' => '1990-04-12',
    'nationality' => 'SA',
    'national_id' => '1000000001',
    'iqama' => '',
    'passport' => '',
    'mobile' => '0500000001',
    'address' => 'Riyadh',
    'preferred_language' => 'ar',
]);
$encounters = new HisEncounterService($erp, $his);
$visit = $encounters->create(1, 1, [
    'patient_id' => (int) $patient['id'],
    'branch_id' => 10,
    'encounter_type' => 'outpatient',
], null);
$charges = new HisChargeCaptureService($erp, $his);
$check('planned encounter cannot receive a charge', $throws(static fn () => $charges->capture(1, 8, [
    'encounter_id' => (int) $visit['id'],
    'service_id' => (int) $service['id'],
    'quantity' => 1,
], null), 'encounter_not_billable'));
$encounters->transition(1, 1, (int) $visit['id'], 'arrived', null);
$captured = $charges->capture(1, 8, [
    'encounter_id' => (int) $visit['id'],
    'service_id' => (int) $service['id'],
    'quantity' => 2,
], null);
$check('cash charge copies the facility price and quantity', (int) ($captured['unit_amount_cents'] ?? 0) === 15000 && (int) ($captured['amount_cents'] ?? 0) === 30000 && (string) ($captured['status'] ?? '') === 'captured');
$prices->save(1, 7, [
    'branch_id' => 10,
    'service_id' => (int) $service['id'],
    'payer_class' => 'cash',
    'amount' => '180.00',
], null);
$stored = $charges->find(1, (int) $captured['id'], null);
$check('later price change does not rewrite the captured amount', (int) ($stored['amount_cents'] ?? 0) === 30000);
$check('quantity outside 1 to 20 is rejected', $throws(static fn () => $charges->capture(1, 8, [
    'encounter_id' => (int) $visit['id'],
    'service_id' => (int) $service['id'],
    'quantity' => 21,
], null), 'invalid_quantity'));
$check('missing cash price is rejected', $throws(static fn () => $charges->capture(1, 8, [
    'encounter_id' => (int) $visit['id'],
    'service_id' => 999,
    'quantity' => 1,
], null), 'price_missing'));
$check('other company cannot read the charge', $charges->find(2, (int) $captured['id'], null) === null);
$check('facility-limited list hides the main facility charge', $charges->list(1, [11]) === []);
$check('an empty facility scope returns no charges', $charges->list(1, []) === [] && $charges->billableEncounters(1, []) === []);
$check('facility-limited capture cannot use another facility encounter', $throws(static fn () => $charges->capture(1, 9, [
    'encounter_id' => (int) $visit['id'],
    'service_id' => (int) $service['id'],
    'quantity' => 1,
], [11]), 'encounter_denied'));
$check('charge capture does not write an ERP invoice', (int) $erp->query('SELECT COUNT(*) FROM rateb_invoices')->fetchColumn() === 0);
$check('charge list shows identity without a chart', ($charges->list(1, [10])[0]['mrn'] ?? '') === 'MRN-000001');

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
