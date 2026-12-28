<?php
declare(strict_types=1);

/**
 * Healthcare cost center mapping stays in the ERP database.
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
$erpDb = (string) (getenv('HIS_MAP_ERP_DB') ?: 'rateb_test_ccmap_erp');
$hisDb = (string) (getenv('HIS_MAP_HIS_DB') ?: 'rateb_test_ccmap_his');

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
use Rateb\App\Core\Auth;
use Rateb\App\Core\Database;
use Rateb\App\Foundation\HisCostCenterMappingAccess;
use Rateb\App\Foundation\HisCostCenterMappingService;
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
CREATE TABLE rateb_cost_centers (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NULL,
    code VARCHAR(20) NOT NULL,
    name VARCHAR(200) NOT NULL,
    name_ar VARCHAR(200) NULL,
    parent_id INT UNSIGNED NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    deleted_at DATETIME NULL
) ENGINE=InnoDB;
INSERT INTO rateb_companies VALUES (1,'Synthetic Hospital A','syn-a','active'),(2,'Synthetic Clinic B','syn-b','active');
INSERT INTO rateb_branches VALUES (10,1,'A Main','A-MAIN','active'),(11,1,'A North','A-NORTH','active'),(20,2,'B Main','B-MAIN','active');
INSERT INTO rateb_users VALUES
 (1,1,'Physician A','phys@test.invalid',0,'active'),
 (4,NULL,'Platform Admin','platform@test.invalid',1,'active'),
 (7,1,'Accountant A','acct@test.invalid',0,'active'),
 (8,1,'Viewer A','view@test.invalid',0,'active'),
 (9,1,'Restricted A','rest@test.invalid',0,'active'),
 (11,2,'Accountant B','acctb@test.invalid',0,'active');
INSERT INTO rateb_user_branches VALUES (9,10);
INSERT INTO rateb_hr_departments VALUES (1,1,'Internal Medicine','IM','active'),(2,1,'Surgery','SUR','active'),(3,2,'General Practice','GP','active');
INSERT INTO rateb_cost_centers (id, company_id, branch_id, code, name, name_ar, is_active) VALUES
 (100,1,10,'CC-A','Main clinic cost','تكلفة العيادة',1),
 (101,1,11,'CC-N','North cost','تكلفة الشمال',1),
 (102,1,NULL,'CC-ALL','Company cost','تكلفة الشركة',1),
 (200,2,20,'CC-B','Clinic B cost','تكلفة ب',1);
SQL);
$erp->exec((string) file_get_contents($root . '/migrations/299_his_rbac_permissions.sql'));
$erp->exec((string) file_get_contents($root . '/migrations/300_his_cost_center_mapping.sql'));
$erp->exec("INSERT INTO rateb_permissions (name, slug, module, description) VALUES
 ('View Accounting','accounting.view','accounting','View accounting'),
 ('Manage Accounting','accounting.manage','accounting','Manage accounting')");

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
$assign(7, $roleId(1, 'accountant'));
$assign(8, $roleId(1, 'accountant'));
$assign(9, $roleId(1, 'accountant'));
$assign(11, $roleId(2, 'accountant'));

$grant = static function (int $userId, int $companyId, array $slugs) use ($erp): void {
    $erp->prepare('INSERT INTO rateb_roles (company_id, name, slug) VALUES (:c, :n, :s)')
        ->execute(['c' => $companyId, 'n' => 'acct-' . $userId, 's' => 'acct-' . $userId]);
    $role = (int) $erp->lastInsertId();
    $erp->prepare('INSERT INTO rateb_user_roles VALUES (:u, :r)')->execute(['u' => $userId, 'r' => $role]);
    foreach ($slugs as $slug) {
        $pid = (int) $erp->query("SELECT id FROM rateb_permissions WHERE slug = " . $erp->quote($slug))->fetchColumn();
        $erp->prepare('INSERT INTO rateb_role_permissions VALUES (:r, :p)')->execute(['r' => $role, 'p' => $pid]);
    }
};
$grant(7, 1, ['accounting.view', 'accounting.manage']);
$grant(8, 1, ['accounting.view']);
$grant(9, 1, ['accounting.view', 'accounting.manage']);
$grant(11, 2, ['accounting.view', 'accounting.manage']);

$his->exec(
    "INSERT INTO his_org_units (company_id, branch_id, unit_type, hr_department_id, code)
     VALUES (1, 10, 'department', 1, 'DEP-A'), (1, 11, 'department', 2, 'DEP-B'), (2, 20, 'department', 3, 'DEP-C')"
);
$deptA = (int) $his->query("SELECT id FROM his_org_units WHERE code = 'DEP-A'")->fetchColumn();
$deptB = (int) $his->query("SELECT id FROM his_org_units WHERE code = 'DEP-B'")->fetchColumn();
$his->exec(
    "INSERT INTO his_org_units (company_id, branch_id, parent_id, unit_type, code, name, name_ar)
     VALUES (1, 10, {$deptA}, 'clinic', 'CL-A', 'Main clinic', 'العيادة الرئيسية'),
            (1, 10, {$deptA}, 'ward', 'WD-A', 'Ward A', 'جناح أ')"
);
$clinicA = (int) $his->query("SELECT id FROM his_org_units WHERE code = 'CL-A'")->fetchColumn();
$wardA = (int) $his->query("SELECT id FROM his_org_units WHERE code = 'WD-A'")->fetchColumn();

$service = new HisCostCenterMappingService($erp, $his);
$audit = new SensitiveAuditService($his);
$controller = (string) file_get_contents($root . '/app/controllers/Company/HisCostCenterMappingController.php');
$routes = (string) file_get_contents($root . '/routes/modules/his.php');
$ops = (string) file_get_contents($root . '/routes/modules/ops.php');
$view = (string) file_get_contents($root . '/views/his/cost-center-mapping.php');
$migration = (string) file_get_contents($root . '/migrations/300_his_cost_center_mapping.sql');

$check('mapping table is created in the ERP migration only', str_contains($migration, 'rateb_his_cost_center_maps') && !str_contains($migration, 'CREATE TABLE IF NOT EXISTS his_'));
$check('mapping migration has no cross-database foreign key', !str_contains($migration, 'REFERENCES his_') && !preg_match('/FOREIGN KEY\s*\([^)]*org_unit_id/i', $migration));
$check('HIS database has no financial mapping table', $his->query("SHOW TABLES LIKE 'rateb_his_cost_center_maps'")->fetchColumn() === false);
$check('mapping module reuses the existing billing finalize permission', HisModuleCatalog::permissionFor('cost-center-mapping') === 'his.billing.finalize');
$check('catalog stays at 14 HIS permissions', count(HisPermissionCatalog::slugs()) === 14);
$authz = new HisAuthorizationService(
    new ErpRbacHisPermissionSource($erp),
    new DatabaseHisScopeSource($erp, static fn () => $his)
);
$hasPerm = static function (int $userId, string $slug) use ($erp): bool {
    $stmt = $erp->prepare(
        'SELECT 1 FROM rateb_user_roles ur
         JOIN rateb_role_permissions rp ON rp.role_id = ur.role_id
         JOIN rateb_permissions p ON p.id = rp.permission_id
         WHERE ur.user_id = :u AND p.slug = :s LIMIT 1'
    );
    $stmt->execute(['u' => $userId, 's' => $slug]);

    return (bool) $stmt->fetchColumn();
};
$check('physician cannot finalize billing or manage mappings', $authz->can(1, 1, 'his.billing.finalize') === false && !$hasPerm(1, 'accounting.manage'));
$check('tenant accountant can view and manage accounting', $hasPerm(7, 'accounting.view') && $hasPerm(7, 'accounting.manage') && $authz->can(7, 1, 'his.billing.finalize') === true);
$check('viewer can read accounting and cannot manage it', $hasPerm(8, 'accounting.view') && !$hasPerm(8, 'accounting.manage'));
$check('other tenant accountant cannot manage this company', $authz->can(11, 1, 'his.billing.finalize') === false);
$check('restricted accountant can access only the assigned facility', $authz->canAccessFacility(9, 1, 10) && !$authz->canAccessFacility(9, 1, 11));
HisAccess::configure(null, static fn (): ?array => null, static fn (): bool => false);
$check('guest cannot open cost center mapping', HisAccess::canOpenModule('cost-center-mapping') === false);
HisAccess::configure(null, null, null);
$check('mapping writes validate CSRF', str_contains($controller, 'validateCsrf()'));
$accessSource = (string) file_get_contents($root . '/app/Foundation/HisCostCenterMappingAccess.php');
$check('mapping controller requires existing accounting permissions', str_contains($accessSource, "rateb_can('accounting.view')") && str_contains($accessSource, "rateb_can('accounting.manage')"));
$check('platform Super Admin uses an explicit cross-tenant mapping path', str_contains($controller, 'HisCostCenterMappingAccess') && str_contains($view, 'name="company_id"') && str_contains($view, 'his_cc_map_select_company'));
$check('mapping page no longer hides tenant records from Platform Super Admin', !str_contains($view, 'does not list tenant mapping records') && str_contains((string) file_get_contents($root . '/config/lang/en.php'), 'Platform Super Admin selects a company'));
$check('mapping changes are audited on the existing chain', str_contains($controller, 'his_cost_center_mapping_created') && str_contains($controller, 'his_cost_center_mapping_updated') && str_contains($controller, 'his_cost_center_mapping_deactivated'));
$check('mapping routes expose no delete handler', !str_contains($routes, 'cost-center-mapping/delete') && !str_contains($ops, 'cost-center-mapping/delete'));
$check('clinical charts stay closed', HisAccess::clinicalOpen() === false);
$check('Arabic and English mapping strings exist', str_contains((string) file_get_contents($root . '/config/lang/ar.php'), 'his_cc_map_intro') && str_contains((string) file_get_contents($root . '/config/lang/en.php'), 'his_cc_map_intro'));
$check('mapping page uses the shared HIS shell', str_contains($view, 'rateb-his-page') && !str_contains($view, 'dir="ltr"'));
$check('accounting and HIS routes both open the mapping screen', str_contains($ops, 'accounting/cost-center-mapping') && str_contains($routes, 'cost-center-mapping/save'));
$check('mapping unit loader is registered on HIS and accounting routes', str_contains($routes, 'cost-center-mapping/units') && str_contains($ops, 'accounting/cost-center-mapping/units'));
$check('mapping page refreshes units for the selected facility', str_contains($view, 'his-cc-map-facility') && str_contains($view, 'data-units-url') && str_contains($controller, 'unitsForFacility'));
$check('mapping page explains an empty cost-center list and links to cost centers', str_contains($view, 'his-cc-map-cost-center-empty') && str_contains($view, "rateb_app_url('cost-centers')") && str_contains($view, 'his_cc_map_no_cost_centers'));
$check('mapping unit request keeps an existing company query string', str_contains($view, "url.indexOf('?') >= 0 ? '&' : '?'") && !str_contains($view, "data-units-url') + '?branch_id='"));
$check('mapping unit loader validates company and facility ownership', str_contains($controller, 'branchBelongsToCompany') && str_contains($controller, 'function units'));

$deptMap = $service->create(1, 7, [
    'branch_id' => 10,
    'facility_id' => 10,
    'org_unit_id' => $deptA,
    'cost_center_id' => 100,
], [10, 11]);
$audit->append(1, 7, 'his_cost_center_mapping_created', 'rateb_his_cost_center_maps', (string) $deptMap['id'], 10, 'sensitive', ['org_unit_id' => $deptA]);
$clinicMap = $service->create(1, 7, [
    'branch_id' => 10,
    'org_unit_id' => $clinicA,
    'cost_center_id' => 102,
], [10, 11]);
$wardMap = $service->create(1, 7, [
    'branch_id' => 10,
    'org_unit_id' => $wardA,
    'cost_center_id' => 100,
], [10, 11]);
$check('department, clinic, and ward can map to existing cost centers', (int) $deptMap['org_unit_id'] === $deptA && (int) $clinicMap['cost_center_id'] === 102 && (int) $wardMap['facility_id'] === 10);
$check('department name is resolved from the ERP HR department', $deptMap['unit_name'] === 'Internal Medicine');

$updated = $service->update(1, 7, (int) $clinicMap['id'], ['cost_center_id' => 100, 'org_unit_id' => $clinicA], [10, 11]);
$audit->append(1, 7, 'his_cost_center_mapping_updated', 'rateb_his_cost_center_maps', (string) $clinicMap['id'], 10, 'sensitive', ['cost_center_id' => 100]);
$check('edit changes the mapped cost center', (int) $updated['cost_center_id'] === 100);
$inactive = $service->setStatus(1, 7, (int) $wardMap['id'], 'inactive', [10, 11]);
$audit->append(1, 7, 'his_cost_center_mapping_deactivated', 'rateb_his_cost_center_maps', (string) $wardMap['id'], 10, 'sensitive', ['status' => 'inactive']);
$active = $service->setStatus(1, 7, (int) $wardMap['id'], 'active', [10, 11]);
$audit->append(1, 7, 'his_cost_center_mapping_activated', 'rateb_his_cost_center_maps', (string) $wardMap['id'], 10, 'sensitive', ['status' => 'active']);
$check('deactivate and activate stay on the same mapping', $inactive['status'] === 'inactive' && $active['status'] === 'active');

$duplicate = false;
try {
    $service->create(1, 7, ['branch_id' => 10, 'org_unit_id' => $deptA, 'cost_center_id' => 102], [10, 11]);
} catch (Throwable $e) {
    $duplicate = $e->getMessage() === 'duplicate_mapping';
}
$check('duplicate active mapping for the same organizational unit is rejected', $duplicate);

$foreignCenter = false;
try {
    $service->create(1, 7, ['branch_id' => 10, 'org_unit_id' => $clinicA, 'cost_center_id' => 200], [10, 11]);
} catch (Throwable $e) {
    $foreignCenter = $e->getMessage() === 'cost_center_denied';
}
$check('cost center from another company is rejected', $foreignCenter);
$wrongBranch = false;
try {
    $service->create(1, 7, ['branch_id' => 11, 'org_unit_id' => $deptB, 'cost_center_id' => 100], [10, 11]);
} catch (Throwable $e) {
    $wrongBranch = $e->getMessage() === 'cost_center_branch_denied';
}
$check('branch cost center cannot map to another facility', $wrongBranch);
$foreignFacility = false;
try {
    $service->create(1, 7, ['branch_id' => 20, 'org_unit_id' => $deptA, 'cost_center_id' => 200], [10, 11]);
} catch (Throwable $e) {
    $foreignFacility = $e->getMessage() === 'facility_denied';
}
$check('other company facility is rejected', $foreignFacility);
$wrongUnit = false;
try {
    $service->create(1, 7, ['branch_id' => 10, 'org_unit_id' => $deptB, 'cost_center_id' => 100], [10, 11]);
} catch (Throwable $e) {
    $wrongUnit = $e->getMessage() === 'unit_denied';
}
$check('organizational unit must belong to the selected facility', $wrongUnit);
$mismatch = false;
try {
    $service->create(1, 7, ['branch_id' => 10, 'facility_id' => 11, 'org_unit_id' => $clinicA, 'cost_center_id' => 100], [10, 11]);
} catch (Throwable $e) {
    $mismatch = $e->getMessage() === 'facility_mismatch';
}
$check('HIS facility id must match the ERP branch', $mismatch);

$check('other facility cannot read the main facility mapping', $service->find(1, (int) $deptMap['id'], [11]) === null);
$check('restricted facility list hides the other facility', count($service->list(1, [], [10])) === 3);
$check('other company cannot read the mapping', $service->find(2, (int) $deptMap['id'], [20]) === null);
$check('other company list stays isolated', $service->list(2, [], [20]) === []);

$north = $service->create(1, 7, ['branch_id' => 11, 'org_unit_id' => $deptB, 'cost_center_id' => 101], [10, 11]);
$check('same company can map a second facility independently', (int) $north['branch_id'] === 11);
$check('restricted facility list still hides the north mapping', count($service->list(1, [], [10])) === 3);

$check('mapping changes are recorded on the HIS hash chain', $audit->verifyChain(1)['ok'] === true && $audit->verifyChain(1)['entries'] === 4);
$check('existing cost center rows stay unchanged', (int) $erp->query('SELECT COUNT(*) FROM rateb_cost_centers')->fetchColumn() === 4);

Database::useConnectionOverride(['host' => $host, 'port' => $port, 'user' => $user, 'pass' => $password, 'db' => $erpDb]);
$access = new HisCostCenterMappingAccess($erp);
$signIn = static function (?int $userId, bool $super, int $companyId) use (&$context): void {
    $_SESSION = [];
    Auth::clearUserCache();
    if (function_exists('rateb_ops_company_request_state_reset')) {
        rateb_ops_company_request_state_reset();
    }
    if ($userId === null) {
        $context = null;
        return;
    }
    $_SESSION['rateb_user_id'] = $userId;
    $_SESSION['rateb_is_super_admin'] = $super ? 1 : 0;
    $_SESSION['rateb_company_id'] = $companyId;
    $context = $companyId > 0 ? ['user_id' => $userId, 'company_id' => $companyId, 'branch_id' => null] : null;
};
$context = null;
HisAccess::configure($authz, static function () use (&$context): ?array {
    return $context;
}, static fn (): bool => false);

$signIn(4, true, 0);
$platformCompanies = $access->companies();
$check('platform Super Admin can list every company', count($platformCompanies) === 2);
$platformA = $access->authorize(true, 1);
$platformB = $access->authorize(true, 2);
$check('platform Super Admin can manage mappings for company A', $platformA['ok'] && $platformA['platform'] && $platformA['company_id'] === 1 && $platformA['can_manage']);
$check('platform Super Admin can manage mappings for company B', $platformB['ok'] && $platformB['company_id'] === 2);
$check('platform Super Admin must select a company before records load', $access->authorize(false, null)['needs_company'] === true);
$check('platform Super Admin write without a company is rejected', $access->authorize(true, null)['ok'] === false);
$check('platform Super Admin cannot select a missing company', $access->authorize(false, 999)['ok'] === false);
$mapB = $service->create(2, 4, ['branch_id' => 20, 'org_unit_id' => (int) $his->query("SELECT id FROM his_org_units WHERE code = 'DEP-C'")->fetchColumn(), 'cost_center_id' => 200], [20]);
$check('platform Super Admin can create a mapping in another company', (int) $mapB['company_id'] === 2);
$check('company A list does not include company B mapping', $service->find(1, (int) $mapB['id'], [10, 11]) === null);
$check('selected company B list returns that company mapping', count($service->list(2, [], [20])) === 1);

$signIn(7, false, 1);
$tenantOwn = $access->authorize(true, 1);
$check('tenant accountant can manage only the authorized company', $tenantOwn['ok'] && !$tenantOwn['platform'] && $tenantOwn['company_id'] === 1);
$check('tenant accountant cannot list platform companies', $access->companies() === []);
$check('tenant accountant cross-tenant company selection is rejected', $access->authorize(false, 2)['ok'] === false && $access->authorize(true, 2)['ok'] === false);
$check('tenant accountant cannot read another company mapping', $service->find(1, (int) $mapB['id'], [10, 11]) === null);

$signIn(8, false, 1);
$check('tenant viewer can read own company and cannot manage', $access->authorize(false, null)['ok'] === true && $access->authorize(true, null)['ok'] === false);

$signIn(1, false, 1);
$check('physician without accounting permission cannot open mappings', $access->authorize(false, null)['ok'] === false);

$signIn(null, false, 0);
$check('guest mapping authorization is rejected', $access->authorize(false, 1)['ok'] === false);
$check('clinical charts stay closed for platform mapping administration', HisAccess::clinicalOpen() === false);
HisAccess::configure(null, null, null);
Database::clearConnectionOverride();

$unitTypes = ['department', 'clinic', 'unit', 'ward', 'laboratory', 'radiology', 'pharmacy', 'theatre', 'emergency'];
$check(
    'mapping accepts exactly the nine organization unit types',
    HisCostCenterMappingService::UNIT_TYPES === OrganizationStructureService::UNIT_TYPES
        && HisCostCenterMappingService::UNIT_TYPES === $unitTypes
);
$erp->exec("INSERT INTO rateb_hr_departments VALUES (4,1,'Diagnostics','DX','active')");
$his->exec("INSERT INTO his_org_units (company_id, branch_id, unit_type, hr_department_id, code) VALUES (1, 10, 'department', 4, 'TYPE-department')");
$typeDept = (int) $his->lastInsertId();
$typeUnits = ['department' => $typeDept];
$insertType = $his->prepare(
    'INSERT INTO his_org_units (company_id, branch_id, parent_id, unit_type, code, name) VALUES (1, 10, :p, :t, :c, :n)'
);
foreach (array_slice($unitTypes, 1) as $type) {
    $insertType->execute(['p' => $typeDept, 't' => $type, 'c' => 'TYPE-' . $type, 'n' => 'Type ' . $type]);
    $typeUnits[$type] = (int) $his->lastInsertId();
}
$mappingError = static function (callable $work): string {
    try {
        $work();
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    return '';
};
foreach ($typeUnits as $type => $unitId) {
    $input = ['branch_id' => 10, 'org_unit_id' => $unitId, 'cost_center_id' => 100];
    $check(
        "{$type} mapping keeps company and facility authorization",
        $mappingError(static fn () => $service->create(1, 9, $input, [11])) === 'facility_denied'
            && $mappingError(static fn () => $service->create(1, 7, ['branch_id' => 11, 'org_unit_id' => $unitId, 'cost_center_id' => 101], [10, 11])) === 'unit_denied'
            && $mappingError(static fn () => $service->create(2, 11, ['branch_id' => 20, 'org_unit_id' => $unitId, 'cost_center_id' => 200], [20])) === 'unit_denied'
            && $mappingError(static fn () => $service->create(2, 11, $input, [10])) === 'facility_denied'
    );
    $typeMap = null;
    $error = $mappingError(static function () use ($service, $input, &$typeMap): void {
        $typeMap = $service->create(1, 7, $input, [10]);
    });
    $check("{$type} can be mapped to a cost center", $error === '' && ($typeMap['unit_type'] ?? null) === $type && (int) ($typeMap['org_unit_id'] ?? 0) === $unitId);
    if ($typeMap === null) {
        continue;
    }
    $typeMapId = (int) $typeMap['id'];
    $typeUpdated = $service->update(1, 7, $typeMapId, ['cost_center_id' => 102], [10]);
    $service->setStatus(1, 7, $typeMapId, 'inactive', [10]);
    $typeActive = $service->setStatus(1, 7, $typeMapId, 'active', [10]);
    $check("{$type} mapping can be edited and reactivated", (int) $typeUpdated['cost_center_id'] === 102 && $typeActive['status'] === 'active');
}
$his->exec("UPDATE his_org_units SET status = 'inactive' WHERE id = " . $typeUnits['laboratory']);
$check(
    'inactive specialized unit is still rejected',
    $mappingError(static fn () => $service->create(1, 7, ['branch_id' => 10, 'org_unit_id' => $typeUnits['laboratory'], 'cost_center_id' => 100], [10])) === 'unit_denied'
);

$http = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tests/foundation/run-his-cost-center-mapping-http-tests.php');
passthru($http, $httpCode);
$check('direct HTTP mapping authorization suite', $httpCode === 0);

HisRoleChangeAudit::useAuditFactory(null);
if (getenv('HIS_TEST_KEEP_DB') !== '1') {
    foreach ([$erpDb, $hisDb, $roleAuditDb] as $name) {
        $admin->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    }
}

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
