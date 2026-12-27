<?php
declare(strict_types=1);

/**
 * HIS master data manages reference lists ERP does not own.
 * Throwaway rateb_test_* databases only.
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
$erpDb = (string) (getenv('HIS_MASTER_ERP_DB') ?: 'rateb_test_master_erp');
$hisDb = (string) (getenv('HIS_MASTER_HIS_DB') ?: 'rateb_test_master_his');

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
use Rateb\App\Foundation\HisMasterDataService;
use Rateb\App\Foundation\HisPermissionCatalog;
use Rateb\App\Foundation\HisRoleChangeAudit;
use Rateb\App\Foundation\HisRoleTemplateService;
use Rateb\App\Foundation\OrganizationStructureService;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisMigrationRunner;
use Rateb\App\His\HisModuleCatalog;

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

$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
];
$admin = new PDO('mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4', $user, $password, $options);
$roleAuditDb = $hisDb . '_ra';
foreach ([$erpDb, $hisDb, $roleAuditDb] as $name) {
    if (!preg_match('/^rateb_test_[a-z0-9_]+$/', $name)) {
        fwrite(STDERR, "Refusing to run against non-test database {$name}\n");
        exit(2);
    }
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
CREATE TABLE rateb_hr_departments (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, name VARCHAR(190) NOT NULL, code VARCHAR(40) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
INSERT INTO rateb_companies VALUES (1,'Synthetic Hospital A','syn-a','active'),(2,'Synthetic Clinic B','syn-b','active');
INSERT INTO rateb_branches VALUES (10,1,'A Main','A-MAIN','active'),(11,1,'A North','A-NORTH','active'),(20,2,'B Main','B-MAIN','active');
INSERT INTO rateb_users VALUES
 (1,1,'Physician A','phys@test.invalid',0,'active'),
 (7,1,'Sysadmin A','admin@test.invalid',0,'active'),
 (9,1,'Restricted A','rest@test.invalid',0,'active'),
 (11,2,'Sysadmin B','adminb@test.invalid',0,'active');
INSERT INTO rateb_user_branches VALUES (9,10);
INSERT INTO rateb_hr_departments VALUES (1,1,'Internal Medicine','IM','active'),(2,1,'Surgery','SUR','active'),(3,2,'General Practice','GP','active');
SQL);
$erp->exec((string) file_get_contents($root . '/migrations/299_his_rbac_permissions.sql'));
$roleAuditHis = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $roleAuditDb . ';charset=utf8mb4', $user, $password, $options);
(new HisMigrationRunner($roleAuditHis, $roleAuditDb, $erpDb, $root . '/migrations-his'))->run();
HisRoleChangeAudit::useAuditFactory(static fn (): SensitiveAuditService => new SensitiveAuditService($roleAuditHis));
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
$assign(9, $roleId(1, 'system_administrator'));
$assign(11, $roleId(2, 'system_administrator'));

$his->exec(
    "INSERT INTO his_org_units (company_id, branch_id, unit_type, hr_department_id, code)
     VALUES (1, 10, 'department', 1, 'DEP-A'), (1, 11, 'department', 2, 'DEP-B'), (2, 20, 'department', 3, 'DEP-C')"
);
$unitA = (int) $his->query("SELECT id FROM his_org_units WHERE code = 'DEP-A'")->fetchColumn();
$unitB = (int) $his->query("SELECT id FROM his_org_units WHERE code = 'DEP-B'")->fetchColumn();

$service = new HisMasterDataService($erp, $his);
$audit = new SensitiveAuditService($his);
$controller = (string) file_get_contents($root . '/app/controllers/Company/HisMasterDataController.php');
$routes = (string) file_get_contents($root . '/routes/modules/his.php');
$view = (string) file_get_contents($root . '/views/his/master-data.php');
$migration = (string) file_get_contents($root . '/migrations-his/0002_his_master_data.php');

$check('master data module requires his.foundation.admin', HisModuleCatalog::permissionFor('master-data') === 'his.foundation.admin');
$check('catalog stays at 14 HIS permissions', count(HisPermissionCatalog::slugs()) === 14);
$check('HIS master data does not copy ERP company or branch tables', !str_contains($migration, 'rateb_') && str_contains($migration, 'his_master_data'));
$authz = new HisAuthorizationService(
    new ErpRbacHisPermissionSource($erp),
    new DatabaseHisScopeSource($erp, static fn () => $his)
);
$check('physician cannot manage HIS master data', $authz->can(1, 1, 'his.foundation.admin') === false);
$check('tenant system administrator can manage HIS master data', $authz->can(7, 1, 'his.foundation.admin') === true);
$check('other tenant administrator cannot manage this company', $authz->can(11, 1, 'his.foundation.admin') === false);
$check('restricted administrator can access only the assigned facility', $authz->canAccessFacility(9, 1, 10) && !$authz->canAccessFacility(9, 1, 11));
HisAccess::configure(null, static fn (): ?array => null, static fn (): bool => false);
$check('guest cannot open HIS master data', HisAccess::canOpenModule('master-data') === false);
HisAccess::configure(null, null, null);
$check('master data writes validate CSRF', str_contains($controller, 'validateCsrf()'));
$check('platform master data asks for a company and stays company-scoped', str_contains($controller, 'HisPlatformCompanyScope') && str_contains($view, 'platform-company.php') && str_contains($view, 'his_master_platform_note'));
$check('master data changes are audited on the existing chain', str_contains($controller, 'his_master_data_created') && str_contains($controller, 'his_master_data_updated') && str_contains($controller, 'his_master_data_deactivated'));
$check('master data routes expose no delete handler', !str_contains($routes, 'master-data/delete'));
$check('clinical charts stay closed', HisAccess::clinicalOpen() === false);
$check('Arabic and English master data strings exist', str_contains((string) file_get_contents($root . '/config/lang/ar.php'), 'his_master_intro') && str_contains((string) file_get_contents($root . '/config/lang/en.php'), 'his_master_intro'));
$check('master data page uses the shared HIS shell', str_contains($view, 'rateb-his-page') && !str_contains($view, 'dir="ltr"'));
$check('master data form lists units from every allowed facility', str_contains($controller, 'unitsForFacilities') && str_contains($view, 'facility_name'));

$org = new OrganizationStructureService($erp, $his);
$check('facility list still comes from ERP branches', count($org->facilities(1)) === 2 && $org->facilities(1)[0]['name'] === 'A Main');
$erpCompaniesBefore = (int) $erp->query('SELECT COUNT(*) FROM rateb_companies')->fetchColumn();
$erpBranchesBefore = (int) $erp->query('SELECT COUNT(*) FROM rateb_branches')->fetchColumn();

$tenantRow = $service->create(1, 7, [
    'category' => 'priority_level',
    'code' => 'URGENT',
    'name' => 'Urgent',
    'name_ar' => 'عاجل',
], [10, 11]);
$audit->append(1, 7, 'his_master_data_created', 'his_master_data', (string) $tenantRow['id'], null, 'sensitive', ['code' => 'URGENT']);
$facilityRow = $service->create(1, 7, [
    'category' => 'service_category',
    'code' => 'LAB-REF',
    'name' => 'Laboratory referral list',
    'branch_id' => 10,
    'org_unit_id' => $unitA,
], [10, 11]);
$check('create stores tenant and facility reference rows', $tenantRow['branch_id'] === null && (int) $facilityRow['branch_id'] === 10 && (int) $facilityRow['org_unit_id'] === $unitA);
$check('ERP company and branch counts stay unchanged', (int) $erp->query('SELECT COUNT(*) FROM rateb_companies')->fetchColumn() === $erpCompaniesBefore && (int) $erp->query('SELECT COUNT(*) FROM rateb_branches')->fetchColumn() === $erpBranchesBefore);

$updated = $service->update(1, 7, (int) $tenantRow['id'], ['name' => 'Urgent priority', 'name_ar' => 'أولوية عاجلة'], [10, 11]);
$audit->append(1, 7, 'his_master_data_updated', 'his_master_data', (string) $tenantRow['id'], null, 'sensitive', ['code' => 'URGENT']);
$check('update changes the reference name', $updated['name'] === 'Urgent priority' && $updated['code'] === 'URGENT');
$inactive = $service->setStatus(1, 7, (int) $facilityRow['id'], 'inactive', [10, 11]);
$audit->append(1, 7, 'his_master_data_deactivated', 'his_master_data', (string) $facilityRow['id'], 10, 'sensitive', ['status' => 'inactive']);
$active = $service->setStatus(1, 7, (int) $facilityRow['id'], 'active', [10, 11]);
$audit->append(1, 7, 'his_master_data_activated', 'his_master_data', (string) $facilityRow['id'], 10, 'sensitive', ['status' => 'active']);
$check('deactivate and activate stay on the same row', $inactive['status'] === 'inactive' && $active['status'] === 'active');

$duplicate = false;
try {
    $service->create(1, 7, ['category' => 'priority_level', 'code' => 'URGENT', 'name' => 'Again'], [10, 11]);
} catch (Throwable $e) {
    $duplicate = $e->getMessage() === 'duplicate_code';
}
$check('duplicate code in the same tenant scope is rejected', $duplicate);
$sameCodeOtherFacility = $service->create(1, 7, [
    'category' => 'priority_level',
    'code' => 'URGENT',
    'name' => 'Facility urgent',
    'branch_id' => 11,
], [10, 11]);
$check('same code is allowed on a different facility scope', (int) $sameCodeOtherFacility['branch_id'] === 11);

$foreignFacility = false;
try {
    $service->create(1, 7, ['category' => 'visit_class', 'code' => 'NEW', 'name' => 'New visit', 'branch_id' => 20], [10, 11]);
} catch (Throwable $e) {
    $foreignFacility = $e->getMessage() === 'facility_denied';
}
$check('other company facility is rejected', $foreignFacility);
$wrongUnit = false;
try {
    $service->create(1, 7, ['category' => 'visit_class', 'code' => 'FU', 'name' => 'Follow up', 'branch_id' => 10, 'org_unit_id' => $unitB], [10, 11]);
} catch (Throwable $e) {
    $wrongUnit = $e->getMessage() === 'unit_denied';
}
$check('department must belong to the selected facility', $wrongUnit);
$unitWithoutFacility = false;
try {
    $service->create(1, 7, ['category' => 'visit_class', 'code' => 'OPD', 'name' => 'Outpatient', 'org_unit_id' => $unitA], [10, 11]);
} catch (Throwable $e) {
    $unitWithoutFacility = $e->getMessage() === 'unit_requires_facility';
}
$check('department link requires a facility', $unitWithoutFacility);

$check('other facility cannot read the facility row', $service->find(1, (int) $facilityRow['id'], [11]) === null);
$check('restricted facility list keeps tenant-wide rows and hides the other facility', count($service->list(1, [], [10])) === 2);
$check('other company cannot read the row', $service->find(2, (int) $tenantRow['id'], [20]) === null);
$check('other company list stays isolated', $service->list(2, [], [20]) === []);

$sensitive = false;
try {
    $service->create(1, 7, ['category' => 'allergy_category', 'code' => 'NOTE', 'name' => 'Patient diagnosis note'], [10, 11]);
} catch (Throwable $e) {
    $sensitive = $e->getMessage() === 'sensitive_text';
}
$check('clinical record text is rejected', $sensitive);
$badCode = false;
try {
    $service->create(1, 7, ['category' => 'blood_group', 'code' => 'a+', 'name' => 'A positive'], [10, 11]);
} catch (Throwable $e) {
    $badCode = $e->getMessage() === 'invalid_code';
}
$check('invalid code is rejected', $badCode);

$check('master data changes are recorded on the HIS hash chain', $audit->verifyChain(1)['ok'] === true && $audit->verifyChain(1)['entries'] === 4);

HisRoleChangeAudit::useAuditFactory(null);
if (getenv('HIS_TEST_KEEP_DB') !== '1') {
    foreach ([$erpDb, $hisDb, $roleAuditDb] as $name) {
        $admin->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    }
}

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
