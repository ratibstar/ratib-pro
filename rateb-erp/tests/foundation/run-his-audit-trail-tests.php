<?php
declare(strict_types=1);

/**
 * HIS audit trail reads the existing hash chain.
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
$hisDb = (string) (getenv('HIS_AUDIT_HIS_DB') ?: 'rateb_test_audit_his');
$erpDb = (string) (getenv('HIS_AUDIT_ERP_DB') ?: 'rateb_test_audit_erp');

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
foreach ([$hisDb, $erpDb] as $name) {
    if (!preg_match('/^rateb_test_[a-z0-9_]+$/', $name)) {
        fwrite(STDERR, "Refusing to run against non-test database {$name}\n");
        exit(2);
    }
}

require_once $root . '/app/Core/Bootstrap.php';
\Rateb\App\Core\Bootstrap::init($root);

use Rateb\App\Foundation\DatabaseHisScopeSource;
use Rateb\App\Foundation\ErpRbacHisPermissionSource;
use Rateb\App\Foundation\HisAuditTrailService;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisPermissionCatalog;
use Rateb\App\Foundation\HisRoleChangeAudit;
use Rateb\App\Foundation\HisRoleTemplateService;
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
foreach ([$hisDb, $erpDb, $roleAuditDb] as $name) {
    if (!preg_match('/^rateb_test_[a-z0-9_]+$/', $name)) {
        fwrite(STDERR, "Refusing to run against non-test database {$name}\n");
        exit(2);
    }
    $admin->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    $admin->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}
$erp = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $erpDb . ';charset=utf8mb4', $user, $password, $options);
$his = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $hisDb . ';charset=utf8mb4', $user, $password, $options);
$runner = new HisMigrationRunner($his, $hisDb, $erpDb, $root . '/migrations-his');
$runner->run();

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
 (8,1,'Dept manager A','mgr@test.invalid',0,'active'),
 (9,1,'Restricted A','rest@test.invalid',0,'active'),
 (11,2,'Sysadmin B','adminb@test.invalid',0,'active'),
 (4,NULL,'Super Admin','super@test.invalid',1,'active');
INSERT INTO rateb_user_branches VALUES (9,10);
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
$assign(8, $roleId(1, 'department_manager'));
$assign(9, $roleId(1, 'department_manager'));
$assign(11, $roleId(2, 'system_administrator'));
$assign(4, $roleId(1, 'system_administrator'));

$his->exec(
    "INSERT INTO his_org_units (company_id, branch_id, unit_type, hr_department_id, code)
     VALUES (1, 10, 'department', 1, 'DEP-A'), (1, 11, 'department', 2, 'DEP-B')"
);
$unitA = (int) $his->query("SELECT id FROM his_org_units WHERE code = 'DEP-A'")->fetchColumn();
$unitB = (int) $his->query("SELECT id FROM his_org_units WHERE code = 'DEP-B'")->fetchColumn();

$audit = new SensitiveAuditService($his);
$trail = new HisAuditTrailService($his, $audit);

$controller = (string) file_get_contents($root . '/app/controllers/Company/HisAuditController.php');
$routes = (string) file_get_contents($root . '/routes/modules/his.php');
$view = (string) file_get_contents($root . '/views/his/audit.php');
$serviceSrc = (string) file_get_contents($root . '/app/Foundation/HisAuditTrailService.php');
$chainSrc = (string) file_get_contents($root . '/app/Foundation/SensitiveAuditService.php');

$check('audit module still requires his.audit.view', HisModuleCatalog::permissionFor('audit') === 'his.audit.view');
$check('catalog stays at 14 HIS permissions', count(HisPermissionCatalog::slugs()) === 14);
HisAccess::configure(null, static fn (): ?array => null, static fn (): bool => false);
$check('guest cannot open the audit trail', HisAccess::canOpenModule('audit') === false);
HisAccess::configure(null, null, null);
$authz = new HisAuthorizationService(
    new ErpRbacHisPermissionSource($erp),
    new DatabaseHisScopeSource($erp, static fn () => $his)
);
$check('physician cannot view the audit trail', $authz->can(1, 1, 'his.audit.view') === false);
$check('tenant system administrator can view the audit trail', $authz->can(7, 1, 'his.audit.view') === true);
$check('department manager can view the audit trail', $authz->can(8, 1, 'his.audit.view') === true);
$check('other tenant administrator cannot view this company trail', $authz->can(11, 1, 'his.audit.view') === false);
$check('platform Super Admin has no silent tenant audit grant', $authz->can(4, 1, 'his.audit.view') === false);
$check('restricted auditor can access only the assigned facility', $authz->canAccessFacility(9, 1, 10) && !$authz->canAccessFacility(9, 1, 11));
$check('trail reuses the existing chain verifier', str_contains($serviceSrc, 'verifyChain') && str_contains($chainSrc, 'function verifyChain'));
$check('trail service has no update or delete method', !preg_match('/function\s+(update|delete|remove)/', $serviceSrc));
$check('audit routes expose no update or delete handler', !str_contains($routes, 'audit/delete') && !str_contains($routes, 'audit/update'));
$check('verification validates CSRF', str_contains($controller, 'validateCsrf()'));
$check('platform audit asks for a company and stays company-scoped', str_contains($controller, 'HisPlatformCompanyScope') && str_contains($view, 'platform-company.php') && str_contains($view, 'his_audit_platform_note'));
$check('audit display resolves user names without rewriting stored user ids', str_contains($controller, 'userNames') && str_contains($view, 'his_audit_user_unavailable') && str_contains($view, '$userLabel'));
$check('view and verification are audited before display', str_contains($controller, 'his_audit_listed') && str_contains($controller, 'his_audit_chain_verified') && str_contains($controller, 'his_audit_event_viewed'));
$check('export stays unavailable without an authorized mechanism', str_contains($view, 'his_audit_export_unavailable') && !str_contains($routes, 'audit/export'));
$check('the audit page has no edit or delete form', !preg_match('/audit\/(update|delete|edit)/', $view) && !str_contains($view, 'name="delete"'));
$check('Arabic and English audit strings exist', str_contains((string) file_get_contents($root . '/config/lang/ar.php'), 'his_audit_intro') && str_contains((string) file_get_contents($root . '/config/lang/en.php'), 'his_audit_intro'));
$check('audit page uses the shared HIS shell for locale and theme', str_contains($view, 'rateb-his-page') && !str_contains($view, 'dir="ltr"') && !str_contains($view, 'dir="rtl"'));
$check('clinical charts stay closed', HisAccess::clinicalOpen() === false);

$audit->append(1, 7, 'his_org_department_placed', 'his_org_unit', (string) $unitA, 10, 'internal', ['code' => 'DEP-A', 'hr_department_id' => 1]);
$audit->append(1, 7, 'his_document_uploaded', 'his_foundation_file', '41', 10, 'internal', ['category' => 'synthetic', 'sha256' => str_repeat('a', 64), 'org_unit_id' => $unitA]);
$audit->append(1, 8, 'his_org_location_created', 'his_org_unit', (string) $unitB, 11, 'internal', ['name' => 'Room B']);
$audit->append(1, 9, 'his_role_grant_denied', 'his_role', '3', null, 'sensitive', ['reason' => 'tenant_mismatch', 'password' => 'secret-value']);
$audit->append(1, 7, 'sensitive_record_access', 'synthetic', 'S-1', 10, 'clinical', ['patient' => 'hidden', 'diagnosis' => 'hidden']);
$audit->append(2, 11, 'his_org_department_placed', 'his_org_unit', '99', 20, 'internal', ['code' => 'DEP-C']);
for ($i = 0; $i < 28; $i++) {
    $audit->append(1, 7, 'his_module_view', 'his_module', 'audit', 10, 'sensitive', ['n' => $i]);
}

$company = $trail->list(1, [], [10, 11], 1, 25);
$check('company list is newest first', $company['rows'] !== [] && (int) $company['rows'][0]['chain_seq'] > (int) $company['rows'][count($company['rows']) - 1]['chain_seq']);
$check('page size stays bounded', count($company['rows']) === 25 && $company['total'] > 25 && $company['pages'] >= 2);
$page2 = $trail->list(1, [], [10, 11], 2, 25);
$check('second page returns the remaining company events', $page2['rows'] !== [] && (int) $page2['rows'][0]['chain_seq'] < (int) $company['rows'][count($company['rows']) - 1]['chain_seq']);

$facility = $trail->list(1, ['branch_id' => 10], [10], 1, 50);
$facilityBranches = array_unique(array_map(static fn (array $row): ?int => $row['branch_id'], $facility['rows']));
$check('facility filter hides the other facility', $facility['rows'] !== [] && $facilityBranches === [10]);
$check('other facility cannot read a foreign event', $trail->detail(1, (int) $facility['rows'][0]['id'], [11]) === null);
$check('other company cannot read the event', $trail->detail(2, (int) $facility['rows'][0]['id'], [20]) === null);
$check('other company list stays isolated', $trail->list(2, [], [20], 1, 25)['total'] === 1);

$userFilter = $trail->list(1, ['user_id' => 8], [10, 11], 1, 25);
$check('user filter returns only that user', $userFilter['total'] === 1 && (int) $userFilter['rows'][0]['user_id'] === 8);
$actionFilter = $trail->list(1, ['action' => 'his_document_uploaded'], [10, 11], 1, 25);
$check('event filter returns the document upload', $actionFilter['total'] === 1);
$dept = $trail->list(1, ['org_unit_id' => $unitA, 'branch_id' => 10], [10], 1, 25);
$check('department filter returns the department and its document', $dept['total'] === 2);
$denied = $trail->list(1, ['result' => 'denied'], [10, 11], 1, 25);
$check('denied attempts are listed separately', $denied['total'] === 1 && $denied['rows'][0]['result'] === 'denied');
$sensitive = $trail->list(1, ['result' => 'sensitive'], [10, 11], 1, 50);
$check('sensitive events are classified', $sensitive['total'] >= 1 && $sensitive['rows'][0]['result'] === 'sensitive');
$today = date('Y-m-d');
$dated = $trail->list(1, ['date_from' => $today, 'date_to' => $today], [10, 11], 1, 50);
$check('date filter keeps today company events', $dated['total'] === 33);
$emptyDate = $trail->list(1, ['date_from' => '2000-01-01', 'date_to' => '2000-01-02'], [10, 11], 1, 25);
$check('date filter excludes events outside the range', $emptyDate['total'] === 0);
$restricted = $trail->list(1, [], [10], 1, 50);
$restrictedBranches = array_unique(array_filter(array_map(static fn (array $row): ?int => $row['branch_id'], $restricted['rows']), static fn (?int $id): bool => $id !== null));
$check('facility-scoped list hides the other facility', $restrictedBranches === [10]);
$check('other tenant administrator cannot read a company event', $trail->detail(1, (int) $facility['rows'][0]['id'], [20]) === null);

$deniedId = (int) $denied['rows'][0]['id'];
$deniedDetail = $trail->detail(1, $deniedId, [10, 11]);
$check('denied detail withholds credential fields', is_array($deniedDetail) && !empty($deniedDetail['payload_withheld']) && !isset($deniedDetail['payload']['password']) && !str_contains(json_encode($deniedDetail), 'secret-value'));
$clinical = $trail->list(1, ['action' => 'sensitive_record_access'], [10], 1, 5);
$clinicalDetail = $trail->detail(1, (int) $clinical['rows'][0]['id'], [10]);
$check('clinical payload is withheld from the detail view', is_array($clinicalDetail) && $clinicalDetail['payload'] === [] && !empty($clinicalDetail['payload_withheld']) && !str_contains(json_encode($clinicalDetail), 'hidden'));

$check('existing verifier accepts the intact chain', $trail->verify(1) === ['ok' => true, 'entries' => 33, 'reason' => null]);
$updateBlocked = false;
try {
    $his->exec("UPDATE his_sensitive_audit_log SET action = 'forged' WHERE company_id = 1 AND chain_seq = 1");
} catch (Throwable) {
    $updateBlocked = true;
}
$deleteBlocked = false;
try {
    $his->exec('DELETE FROM his_sensitive_audit_log WHERE company_id = 1 AND chain_seq = 1');
} catch (Throwable) {
    $deleteBlocked = true;
}
$check('database triggers still block audit updates', $updateBlocked);
$check('database triggers still block audit deletes', $deleteBlocked);
$check('chain remains intact after blocked changes', $trail->verify(1)['ok'] === true);

foreach (['his_sensitive_audit_no_update', 'his_sensitive_audit_no_delete'] as $trigger) {
    $his->exec('DROP TRIGGER IF EXISTS ' . $trigger);
}
$original = $his->query('SELECT payload_json FROM his_sensitive_audit_log WHERE company_id = 1 AND chain_seq = 2')->fetchColumn();
$his->exec("UPDATE his_sensitive_audit_log SET payload_json = '{\"n\":9}' WHERE company_id = 1 AND chain_seq = 2");
$tampered = $trail->verify(1);
$check('existing verifier detects a tampered payload', $tampered['ok'] === false && $tampered['reason'] === 'hash_mismatch_at_2');
$restore = $his->prepare('UPDATE his_sensitive_audit_log SET payload_json = :v WHERE company_id = 1 AND chain_seq = 2');
$restore->execute(['v' => $original]);
$check('chain verifies again after the original payload is restored', $trail->verify(1)['ok'] === true);

HisRoleChangeAudit::useAuditFactory(null);
if (getenv('HIS_TEST_KEEP_DB') !== '1') {
    foreach ([$hisDb, $erpDb, $roleAuditDb] as $name) {
        $admin->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    }
}

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
