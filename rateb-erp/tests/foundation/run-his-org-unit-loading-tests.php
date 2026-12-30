<?php
declare(strict_types=1);

/**
 * HIS organizational units load from the selected company and ERP facility.
 * Throwaway rateb_test_* databases only. Units are never auto-created.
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
$erpDb = (string) (getenv('HIS_ORG_ERP_DB') ?: 'rateb_test_orgunit_erp');
$hisDb = (string) (getenv('HIS_ORG_HIS_DB') ?: 'rateb_test_orgunit_his');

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

use Rateb\App\Core\Auth;
use Rateb\App\Core\Database;
use Rateb\App\Foundation\DatabaseHisScopeSource;
use Rateb\App\Foundation\ErpRbacHisPermissionSource;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisOrganizationAccess;
use Rateb\App\Foundation\HisPermissionCatalog;
use Rateb\App\Foundation\HisRoleChangeAudit;
use Rateb\App\Foundation\HisRoleTemplateService;
use Rateb\App\Foundation\OrganizationStructureService;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisMigrationRunner;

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
$throws = static function (callable $fn, string $message) use ($check): void {
    try {
        $fn();
        $check('expected ' . $message, false);
    } catch (Throwable $e) {
        $check('rejects ' . $message, $e->getMessage() === $message || str_starts_with($e->getMessage(), $message));
    }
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
INSERT INTO rateb_companies VALUES
 (1,'Synthetic Hospital A','syn-a','active'),
 (2,'Synthetic Clinic B','syn-b','active'),
 (3,'Synthetic New Co','syn-new','active');
INSERT INTO rateb_branches VALUES
 (10,1,'A Main','A-MAIN','active'),
 (11,1,'A North','A-NORTH','active'),
 (20,2,'B Main','B-MAIN','active'),
 (30,3,'New Main','NEW-MAIN','active');
INSERT INTO rateb_users VALUES
 (4,NULL,'Platform Admin','platform@test.invalid',1,'active'),
 (7,1,'Facility Admin A','fada@test.invalid',0,'active'),
 (11,2,'Facility Admin B','fadb@test.invalid',0,'active'),
 (13,3,'Facility Admin New','fadn@test.invalid',0,'active');
INSERT INTO rateb_hr_departments VALUES
 (1,1,'Internal Medicine','IM','active'),
 (2,1,'Surgery','SUR','active'),
 (3,2,'General Practice','GP','active');
SQL);
$erp->exec((string) file_get_contents($root . '/migrations/299_his_rbac_permissions.sql'));

$roleAuditHis = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $roleAuditDb . ';charset=utf8mb4', $user, $password, $options);
(new HisMigrationRunner($roleAuditHis, $roleAuditDb, $erpDb, $root . '/migrations-his'))->run();
HisRoleChangeAudit::useAuditFactory(static fn (): SensitiveAuditService => new SensitiveAuditService($roleAuditHis));
$templates = new HisRoleTemplateService($erp);
$templates->ensureForCompany(1);
$templates->ensureForCompany(2);
$templates->ensureForCompany(3);
$roleId = static function (int $companyId, string $key) use ($erp): int {
    $stmt = $erp->prepare('SELECT id FROM rateb_roles WHERE company_id = :c AND slug = :s');
    $stmt->execute(['c' => $companyId, 's' => HisPermissionCatalog::roleSlug($key)]);

    return (int) $stmt->fetchColumn();
};
$assign = static function (int $userId, int $role) use ($erp): void {
    $erp->prepare('INSERT INTO rateb_user_roles VALUES (:u, :r)')->execute(['u' => $userId, 'r' => $role]);
};
$assign(7, $roleId(1, 'system_administrator'));
$assign(11, $roleId(2, 'system_administrator'));
$assign(13, $roleId(3, 'system_administrator'));

$org = new OrganizationStructureService($erp, $his);
$check('new company facilities come from ERP branches', array_map('intval', array_column($org->facilities(3), 'id')) === [30]);
$check('new company starts with no HIS organizational units', $org->unitsForFacility(3, 30) === []);
$check('company onboarding does not invent HIS units', (int) $his->query('SELECT COUNT(*) FROM his_org_units')->fetchColumn() === 0);
$check('existing HR departments stay available for company A setup', array_map('intval', array_column($org->hrDepartments(1), 'id')) === [1, 2]);
$check('company B HR departments stay isolated', array_map('intval', array_column($org->hrDepartments(2), 'id')) === [3]);
$check('new company with no HR departments has an empty setup list', $org->hrDepartments(3) === []);

$deptA = $org->createDepartment(1, 10, 1, 'DEP-A', 7);
$deptNorth = $org->createDepartment(1, 11, 2, 'DEP-N', 7);
$deptB = $org->createDepartment(2, 20, 3, 'DEP-B', 11);
$check('placing an existing HR department creates one facility unit', $deptA > 0 && count($org->unitsForFacility(1, 10)) === 1);
$check('units stay on the selected facility', (int) $org->unitsForFacility(1, 10)[0]['id'] === $deptA && (int) $org->unitsForFacility(1, 11)[0]['id'] === $deptNorth);
$check('other company units stay isolated', count($org->unitsForFacility(2, 20)) === 1 && (int) $org->unitsForFacility(2, 20)[0]['id'] === $deptB);
$clinicA = $org->createLocation(1, 10, $deptA, 'clinic', 'CL-A', 'North clinic', 'عيادة الشمال', 7);
$org->assignUserToUnit(1, 7, $deptA);
$assigned = $org->assignmentsForFacility(1, 10);
$check('assignment list shows the user, facility, and unit names', count($assigned) === 1 && ($assigned[0]['user_name'] ?? '') === 'Facility Admin A' && ($assigned[0]['facility_name'] ?? '') === 'A Main' && ($assigned[0]['unit_name'] ?? '') === 'Internal Medicine');
$org->reassignUserUnit(1, 7, $deptA, $clinicA);
$moved = $org->assignmentsForFacility(1, 10);
$check('assignment edit moves the user to the other unit in the same facility', count($moved) === 1 && (int) $moved[0]['org_unit_id'] === $clinicA && ($moved[0]['unit_name'] ?? '') === 'North clinic');
$org->revokeUserFromUnit(1, 7, $clinicA);
$check('assignment revoke removes the unit assignment', $org->assignmentsForFacility(1, 10) === []);
$org->updateLocationNames(1, $clinicA, 'Updated clinic', 'عيادة محدثة');
$renamed = array_values(array_filter($org->unitsForFacility(1, 10), static fn (array $unit): bool => (int) $unit['id'] === $clinicA))[0] ?? [];
$check('location edit updates the readable clinic name', ($renamed['name'] ?? '') === 'Updated clinic' && ($renamed['name_ar'] ?? '') === 'عيادة محدثة');
$org->setUnitStatus(1, $clinicA, 'inactive');
$throws(static fn () => $org->assignUserToUnit(1, 7, $clinicA), 'org_unit_inactive');
$org->setUnitStatus(1, $clinicA, 'active');
$throws(static fn () => $org->assignUserToUnit(1, 11, $deptA), 'user_tenant_mismatch');
$throws(static fn () => $org->reassignUserUnit(1, 7, $deptA, $deptB), 'org_unit_tenant_mismatch');
$throws(static fn () => $org->updateLocationNames(1, $deptA, 'Renamed department', null), 'department_name_from_hr');
$throws(static fn () => $org->revokeUserFromUnit(2, 11, $deptA), 'org_unit_tenant_mismatch');
$check('system administrator role stays separate from clinical chart permissions', !in_array('his.chart.view', HisPermissionCatalog::roleHooks()['system_administrator'], true) && !in_array('his.patient.read', HisPermissionCatalog::roleHooks()['system_administrator'], true));
$throws(static fn () => $org->unitsForFacility(1, 20), 'facility_tenant_mismatch');
$throws(static fn () => $org->createDepartment(1, 20, 1, 'X', 7), 'facility_tenant_mismatch');
$throws(static fn () => $org->createDepartment(1, 10, 3, 'Y', 7), 'hr_department_tenant_mismatch');
$throws(static fn () => $org->createDepartment(3, 30, 1, 'Z', 13), 'hr_department_tenant_mismatch');
$check('failed placement does not fabricate units for the new company', $org->unitsForFacility(3, 30) === []);

$controller = (string) file_get_contents($root . '/app/controllers/Company/HisFacilityController.php');
$mapping = (string) file_get_contents($root . '/app/controllers/Company/HisCostCenterMappingController.php');
$view = (string) file_get_contents($root . '/views/his/facility.php');
$mappingView = (string) file_get_contents($root . '/views/his/cost-center-mapping.php');
$onboarding = (string) file_get_contents($root . '/app/services/BranchService.php');
$check('facility setup uses the shared organization access gate', str_contains($controller, 'HisOrganizationAccess') && str_contains($controller, 'branchBelongsToCompany'));
$check('facility setup lists HR departments for the selected company', str_contains($controller, 'hrDepartments($ctx[\'company_id\'])'));
$check('facility setup does not auto-create organizational units', !str_contains($controller, 'ensureMainBranch') && !str_contains($mapping, 'createDepartment'));
$check('company onboarding still creates only the main ERP branch', str_contains($onboarding, 'function ensureMainBranch') && !str_contains($onboarding, 'his_org_units'));
$check('facility page asks Platform Super Admin to select a company', str_contains($view, 'name="company_id"') && str_contains($view, 'his_facility_select_company'));
$check('mapping empty state points to facility setup', str_contains($mappingView, 'his_cc_map_no_units') && str_contains($mappingView, 'his/facility'));
$check('mapping unit loader appends branch_id without dropping company_id', str_contains($mappingView, "url.indexOf('?') >= 0 ? '&' : '?'") && !str_contains($mappingView, "data-units-url') + '?branch_id='"));
$check('sources do not hardcode a company or branch id', !preg_match('/company_id\s*=\s*[1-9]/', $controller) && !str_contains($controller, 'العرفج') && !str_contains($mapping, 'العرفج'));
$check('clinical charts stay closed', HisAccess::clinicalOpen() === false);

Database::useConnectionOverride(['host' => $host, 'port' => $port, 'user' => $user, 'pass' => $password, 'db' => $erpDb]);
$authz = new HisAuthorizationService(
    new ErpRbacHisPermissionSource($erp),
    new DatabaseHisScopeSource($erp, static fn (): PDO => $his)
);
$access = new HisOrganizationAccess($erp);
$context = null;
HisAccess::configure($authz, static function () use (&$context): ?array {
    return $context;
}, static fn (): bool => false);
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

$signIn(4, true, 0);
$check('platform Super Admin lists every company for organization setup', count($access->companies()) === 3);
$check('platform Super Admin must select a company before facility setup', $access->authorize(false, null)['needs_company'] === true);
$check('platform Super Admin can manage company A facilities', $access->authorize(true, 1)['ok'] && $access->authorize(true, 1)['company_id'] === 1);
$check('platform Super Admin can manage the newly registered company', $access->authorize(true, 3)['ok'] && $access->authorize(true, 3)['company_id'] === 3);
$check('platform Super Admin cannot select a missing company', $access->authorize(false, 999)['ok'] === false);
$check('company A branch belongs only to company A', $access->branchBelongsToCompany(1, 10) && !$access->branchBelongsToCompany(1, 20));

$signIn(7, false, 1);
$check('tenant facility admin stays in company A', $access->authorize(true, null)['ok'] && $access->authorize(true, null)['company_id'] === 1 && !$access->authorize(true, null)['platform']);
$check('tenant facility admin cannot select another company', $access->authorize(false, 2)['ok'] === false && $access->authorize(true, 3)['ok'] === false);
$check('tenant facility admin cannot list platform companies', $access->companies() === []);

$signIn(13, false, 3);
$check('new company facility admin can open own organization setup', $access->authorize(true, 3)['ok'] && $access->authorize(true, 3)['company_id'] === 3);
$check('new company facility admin cannot open company A', $access->authorize(false, 1)['ok'] === false);

$signIn(null, false, 0);
$check('guest organization authorization is rejected', $access->authorize(false, 1)['ok'] === false);
$check('clinical charts stay closed for organization administration', HisAccess::clinicalOpen() === false);
HisAccess::configure(null, null, null);
Database::clearConnectionOverride();

$httpErp = (string) (getenv('HIS_ORG_HTTP_ERP_DB') ?: 'rateb_test_orgunit_http_erp');
$httpHis = (string) (getenv('HIS_ORG_HTTP_HIS_DB') ?: 'rateb_test_orgunit_http_his');
foreach ([$httpErp, $httpHis] as $name) {
    if (!preg_match('/^rateb_test_[a-z0-9_]+$/', $name)) {
        fwrite(STDERR, "Refusing to run against non-test database {$name}\n");
        exit(2);
    }
    $admin->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    $admin->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}
$httpErpPdo = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $httpErp . ';charset=utf8mb4', $user, $password, $options);
$httpHisPdo = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $httpHis . ';charset=utf8mb4', $user, $password, $options);
(new HisMigrationRunner($httpHisPdo, $httpHis, $httpErp, $root . '/migrations-his'))->run();
$httpErpPdo->exec(<<<'SQL'
CREATE TABLE rateb_companies (id INT UNSIGNED PRIMARY KEY, name VARCHAR(190) NOT NULL, slug VARCHAR(190) NULL, status ENUM('active','suspended','pending') NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_branches (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, name VARCHAR(190) NOT NULL, code VARCHAR(40) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_users (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NULL, name VARCHAR(190) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE, is_super_admin TINYINT(1) NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_roles (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NULL, name VARCHAR(100) NOT NULL, slug VARCHAR(100) NOT NULL, description TEXT NULL, is_system TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uk_company_slug (company_id, slug)) ENGINE=InnoDB;
CREATE TABLE rateb_permissions (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, slug VARCHAR(100) NOT NULL UNIQUE, module VARCHAR(50) NULL, description TEXT NULL, created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB;
CREATE TABLE rateb_role_permissions (role_id INT UNSIGNED NOT NULL, permission_id INT UNSIGNED NOT NULL, PRIMARY KEY (role_id, permission_id)) ENGINE=InnoDB;
CREATE TABLE rateb_user_roles (user_id INT UNSIGNED NOT NULL, role_id INT UNSIGNED NOT NULL, PRIMARY KEY (user_id, role_id)) ENGINE=InnoDB;
CREATE TABLE rateb_user_branches (user_id INT UNSIGNED NOT NULL, branch_id INT UNSIGNED NOT NULL, PRIMARY KEY (user_id, branch_id)) ENGINE=InnoDB;
CREATE TABLE rateb_hr_departments (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, name VARCHAR(190) NOT NULL, code VARCHAR(40) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
INSERT INTO rateb_companies VALUES (1,'Synthetic Hospital A','syn-a','active'),(2,'Synthetic Clinic B','syn-b','active'),(3,'Synthetic New Co','syn-new','active');
INSERT INTO rateb_branches VALUES (10,1,'A Main','A-MAIN','active'),(11,1,'A North','A-NORTH','active'),(20,2,'B Main','B-MAIN','active'),(30,3,'New Main','NEW-MAIN','active');
INSERT INTO rateb_users VALUES
 (4,NULL,'Platform Admin','platform@test.invalid',1,'active'),
 (7,1,'Facility Admin A','fada@test.invalid',0,'active'),
 (11,2,'Facility Admin B','fadb@test.invalid',0,'active'),
 (13,3,'Facility Admin New','fadn@test.invalid',0,'active');
INSERT INTO rateb_hr_departments VALUES (1,1,'Internal Medicine','IM','active'),(3,2,'General Practice','GP','active');
SQL);
$httpErpPdo->exec('ALTER TABLE rateb_companies ADD COLUMN modules TEXT NULL');
$httpErpPdo->exec('UPDATE rateb_companies SET modules = \'["his"]\'');
$httpErpPdo->exec((string) file_get_contents($root . '/migrations/299_his_rbac_permissions.sql'));
$httpTemplates = new HisRoleTemplateService($httpErpPdo);
$httpTemplates->ensureForCompany(1);
$httpTemplates->ensureForCompany(2);
$httpTemplates->ensureForCompany(3);
$httpRole = static function (int $companyId) use ($httpErpPdo): int {
    $stmt = $httpErpPdo->prepare('SELECT id FROM rateb_roles WHERE company_id = :c AND slug = :s');
    $stmt->execute(['c' => $companyId, 's' => HisPermissionCatalog::roleSlug('system_administrator')]);

    return (int) $stmt->fetchColumn();
};
$httpErpPdo->prepare('INSERT INTO rateb_user_roles VALUES (7, :r)')->execute(['r' => $httpRole(1)]);
$httpErpPdo->prepare('INSERT INTO rateb_user_roles VALUES (11, :r)')->execute(['r' => $httpRole(2)]);
$httpErpPdo->prepare('INSERT INTO rateb_user_roles VALUES (13, :r)')->execute(['r' => $httpRole(3)]);
$httpHisPdo->exec(
    "INSERT INTO his_org_units (company_id, branch_id, unit_type, hr_department_id, code)
     VALUES (1, 10, 'department', 1, 'DEP-A'), (2, 20, 'department', 3, 'DEP-B')"
);

$probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($probe === false) {
    fwrite(STDERR, "Unable to reserve a loopback port\n");
    exit(1);
}
$listen = (string) stream_socket_get_name($probe, false);
fclose($probe);
$router = $root . '/tests/foundation/his-facility-http-router.php';
$configPath = tempnam(sys_get_temp_dir(), 'orgcfg');
file_put_contents($configPath, json_encode([
    'erp_db' => $httpErp,
    'his_db' => $httpHis,
    'host' => $host,
    'port' => $port,
    'user' => $user,
    'pass' => $password,
], JSON_UNESCAPED_SLASHES));
chmod($configPath, 0600);
$cmd = [PHP_BINARY, '-S', $listen, $router];
$descriptor = [1 => ['file', '/tmp/his-org-http-server.log', 'w'], 2 => ['file', '/tmp/his-org-http-server.log', 'a']];
$processEnv = [
    'RATEB_HIS_FACILITY_HTTP_TEST' => '1',
    'RATEB_HIS_FACILITY_HTTP_CONFIG' => $configPath,
    'RATEB_ENV' => 'testing',
    'APP_ENV' => 'testing',
    'PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin'),
];
$process = proc_open($cmd, $descriptor, $pipes, $root, $processEnv);
if (!is_resource($process)) {
    fwrite(STDERR, "Unable to start facility HTTP server\n");
    exit(1);
}
$base = 'http://' . $listen;
$ready = false;
for ($i = 0; $i < 40; $i++) {
    $ch = curl_init($base . '/admin/his/facility');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2]);
    $probeBody = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($probeBody !== false && $code > 0) {
        $ready = true;
        break;
    }
    usleep(100000);
}
$status = proc_get_status($process);
$check('facility HTTP server accepts loopback requests', $ready && !empty($status['running']));

$cookie = tempnam(sys_get_temp_dir(), 'orgck');
$request = static function (string $method, string $path, array $fields = []) use ($base, $cookie): array {
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_TIMEOUT => 10,
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
    }
    $raw = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    return [
        'status' => $status,
        'headers' => substr($raw, 0, $headerSize),
        'body' => substr($raw, $headerSize),
    ];
};
$login = static function (int $userId) use ($request): string {
    $response = $request('POST', '/__facility_test/login', ['user_id' => $userId]);
    $payload = json_decode($response['body'], true);

    return is_array($payload) ? (string) ($payload['csrf'] ?? '') : '';
};
$unitCount = static function () use ($httpHisPdo): int {
    return (int) $httpHisPdo->query('SELECT COUNT(*) FROM his_org_units')->fetchColumn();
};

$guest = $request('GET', '/admin/his/facility?company_id=1');
$check('guest facility HTTP read is rejected', $guest['status'] === 404 && !str_contains($guest['body'], 'A Main'));

$csrf = $login(4);
$selector = $request('GET', '/admin/his/facility');
$check('platform Super Admin facility page lists every company', $selector['status'] === 200 && str_contains($selector['body'], 'Synthetic Hospital A') && str_contains($selector['body'], 'Synthetic New Co') && str_contains($selector['body'], 'name="company_id"'));
$companyA = $request('GET', '/admin/his/facility?company_id=1&branch_id=10');
$check('platform Super Admin opens company A facility setup', $companyA['status'] === 200 && str_contains($companyA['body'], 'A Main') && str_contains($companyA['body'], 'Internal Medicine') && !str_contains($companyA['body'], 'B Main') && !str_contains($companyA['body'], 'General Practice'));
$companyNorth = $request('GET', '/admin/his/facility?company_id=1&branch_id=11');
$check('empty company A facility shows no placed units', $companyNorth['status'] === 200 && str_contains($companyNorth['body'], 'A North') && !str_contains($companyNorth['body'], 'DEP-A'));
$newCompany = $request('GET', '/admin/his/facility?company_id=3');
$check('new company facility setup shows the ERP branch and no HR departments', $newCompany['status'] === 200 && str_contains($newCompany['body'], 'New Main') && str_contains($newCompany['body'], 'hrm/departments'));
$foreignBranch = $request('GET', '/admin/his/facility?company_id=1&branch_id=20');
$check('platform Super Admin cannot open another company branch under the selected company', $foreignBranch['status'] === 404);
$placed = $request('POST', '/admin/his/facility/department', [
    '_csrf' => $csrf,
    'company_id' => 1,
    'branch_id' => 11,
    'hr_department_id' => 1,
    'code' => 'DEP-N',
]);
$check('platform Super Admin can place an existing HR department on company A north', $placed['status'] === 302 && str_contains($placed['headers'], 'company_id=1') && (int) $httpHisPdo->query("SELECT COUNT(*) FROM his_org_units WHERE company_id = 1 AND branch_id = 11 AND code = 'DEP-N'")->fetchColumn() === 1);
$crossPlace = $request('POST', '/admin/his/facility/department', [
    '_csrf' => $csrf,
    'company_id' => 1,
    'branch_id' => 20,
    'hr_department_id' => 1,
    'code' => 'BAD',
]);
$check('platform Super Admin cannot place a unit on another company branch', $crossPlace['status'] === 302 && str_contains($crossPlace['headers'], 'error=') && $unitCount() === 3);
$missingCompany = $request('POST', '/admin/his/facility/department', [
    '_csrf' => $csrf,
    'branch_id' => 11,
    'hr_department_id' => 1,
    'code' => 'NOCO',
]);
$check('platform Super Admin facility write without company_id is rejected', $missingCompany['status'] === 404 && $unitCount() === 3);

$csrfA = $login(7);
$own = $request('GET', '/admin/his/facility');
$check('tenant facility admin sees only own company facilities', $own['status'] === 200 && str_contains($own['body'], 'A Main') && !str_contains($own['body'], 'B Main') && !str_contains($own['body'], 'his-facility-company'));
$foreignGet = $request('GET', '/admin/his/facility?company_id=2');
$check('tenant facility admin cross-tenant read is rejected', $foreignGet['status'] === 404 && !str_contains($foreignGet['body'], 'B Main'));
$foreignWrite = $request('POST', '/admin/his/facility/department', [
    '_csrf' => $csrfA,
    'company_id' => 2,
    'branch_id' => 20,
    'hr_department_id' => 3,
    'code' => 'STEAL',
]);
$check('tenant facility admin cross-tenant write is rejected', $foreignWrite['status'] === 404 && $unitCount() === 3);

$csrfNew = $login(13);
$newOwn = $request('GET', '/admin/his/facility');
$check('new company tenant sees own empty facility setup', $newOwn['status'] === 200 && str_contains($newOwn['body'], 'New Main') && !str_contains($newOwn['body'], 'Internal Medicine'));
$newWrite = $request('POST', '/admin/his/facility/department', [
    '_csrf' => $csrfNew,
    'branch_id' => 30,
    'hr_department_id' => 1,
    'code' => 'NEW',
]);
$check('new company cannot place another company HR department', $newWrite['status'] === 302 && str_contains($newWrite['headers'], 'error=') && (int) $httpHisPdo->query('SELECT COUNT(*) FROM his_org_units WHERE company_id = 3')->fetchColumn() === 0);
$deptUnit = (int) $httpHisPdo->query("SELECT id FROM his_org_units WHERE company_id = 1 AND branch_id = 10 AND code = 'DEP-A'")->fetchColumn();
$csrfA = $login(7);
$assignedHttp = $request('POST', '/admin/his/facility/assign', [
    '_csrf' => $csrfA,
    'branch_id' => 10,
    'unit_id' => $deptUnit,
    'user_id' => 7,
]);
$assignedPage = $request('GET', '/admin/his/facility?branch_id=10');
$check('tenant assignment page shows readable user, facility, and unit names', $assignedHttp['status'] === 302 && $assignedPage['status'] === 200 && str_contains($assignedPage['body'], 'Facility Admin A') && str_contains($assignedPage['body'], 'A Main') && str_contains($assignedPage['body'], 'Internal Medicine') && !str_contains($assignedPage['body'], '— ' . $deptUnit));
$clinicHttp = $request('POST', '/admin/his/facility/location', [
    '_csrf' => $csrfA,
    'branch_id' => 10,
    'parent_id' => $deptUnit,
    'unit_type' => 'clinic',
    'code' => 'CL-HTTP',
    'name' => 'HTTP clinic',
    'name_ar' => 'عيادة الاختبار',
]);
$clinicUnit = (int) $httpHisPdo->query("SELECT id FROM his_org_units WHERE company_id = 1 AND code = 'CL-HTTP'")->fetchColumn();
$renamedHttp = $request('POST', '/admin/his/facility/location/update', [
    '_csrf' => $csrfA,
    'branch_id' => 10,
    'unit_id' => $clinicUnit,
    'name' => 'Renamed HTTP clinic',
    'name_ar' => 'عيادة معدلة',
]);
$movedHttp = $request('POST', '/admin/his/facility/assign/update', [
    '_csrf' => $csrfA,
    'branch_id' => 10,
    'user_id' => 7,
    'from_unit_id' => $deptUnit,
    'unit_id' => $clinicUnit,
]);
$movedPage = $request('GET', '/admin/his/facility?branch_id=10');
$check('tenant can rename a clinic and move the assignment to it', $clinicHttp['status'] === 302 && $renamedHttp['status'] === 302 && $movedHttp['status'] === 302 && $movedPage['status'] === 200 && str_contains($movedPage['body'], 'Renamed HTTP clinic') && (int) $httpHisPdo->query('SELECT org_unit_id FROM his_user_unit_assignments WHERE user_id = 7')->fetchColumn() === $clinicUnit);
$revokedHttp = $request('POST', '/admin/his/facility/assign/revoke', [
    '_csrf' => $csrfA,
    'branch_id' => 10,
    'user_id' => 7,
    'unit_id' => $clinicUnit,
]);
$check('tenant can revoke the unit assignment', $revokedHttp['status'] === 302 && (int) $httpHisPdo->query('SELECT COUNT(*) FROM his_user_unit_assignments WHERE user_id = 7')->fetchColumn() === 0);
$foreignAssign = $request('POST', '/admin/his/facility/assign', [
    '_csrf' => $csrfA,
    'company_id' => 2,
    'branch_id' => 20,
    'unit_id' => (int) $httpHisPdo->query("SELECT id FROM his_org_units WHERE company_id = 2 AND code = 'DEP-B'")->fetchColumn(),
    'user_id' => 11,
]);
$check('company user cannot assign a unit in another company', $foreignAssign['status'] === 404 && (int) $httpHisPdo->query('SELECT COUNT(*) FROM his_user_unit_assignments WHERE company_id = 2')->fetchColumn() === 0);
$csrf = $login(4);
$platformAssign = $request('POST', '/admin/his/facility/assign', [
    '_csrf' => $csrf,
    'company_id' => 1,
    'branch_id' => 10,
    'unit_id' => $deptUnit,
    'user_id' => 7,
]);
$platformPage = $request('GET', '/admin/his/facility?company_id=1&branch_id=10');
$check('platform Super Admin can assign a user in the selected company and sees names', $platformAssign['status'] === 302 && $platformPage['status'] === 200 && str_contains($platformPage['body'], 'Facility Admin A') && str_contains($platformPage['body'], 'Internal Medicine'));
$help = (string) file_get_contents(dirname($root) . '/js/help-center/help-center-builtin-content.js');
$chat = (string) file_get_contents(dirname($root) . '/js/chat-widget.js');
$agent = (string) file_get_contents($root . '/config/agent.php');
$seed = (string) file_get_contents(dirname($root) . '/api/help-center/seed-tutorial-content.php');
$check('Help Center, assistant, and Chat Board document facility assignments', str_contains($help, 'Facilities, units, and user assignments in RATEB ERP') && str_contains($seed, 'healthcare-facility-assignments') && str_contains($chat, "id: 'facilities'") && str_contains($agent, 'assigns a company user to a unit'));
$check('clinical charts stay closed during facility HTTP checks', HisAccess::clinicalOpen() === false);

$status = proc_get_status($process);
if (!empty($status['pid'])) {
    posix_kill((int) $status['pid'], SIGTERM);
}
proc_terminate($process);
proc_close($process);
@unlink($cookie);
@unlink($configPath);

HisRoleChangeAudit::useAuditFactory(null);
if (getenv('HIS_TEST_KEEP_DB') !== '1') {
    foreach ([$erpDb, $hisDb, $roleAuditDb, $httpErp, $httpHis] as $name) {
        $admin->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    }
}

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
