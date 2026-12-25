<?php
declare(strict_types=1);

/**
 * HIS rollout suite: ERP role matrix / user-role assignment integration and the
 * first-user bootstrap. Exercises the real ERP AuthorizationService through the ERP
 * runtime, pointed at throwaway databases only (same guards as the foundation suite).
 *
 * Env: HIS_TEST_DB_HOST/PORT/USER/PASS, HIS_ROLLOUT_ERP_DB (rateb_test_rollout_erp),
 *      HIS_ROLLOUT_HIS_DB (rateb_test_rollout_his), HIS_TEST_KEEP_DB=1.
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
$erpDbName = (string) (getenv('HIS_ROLLOUT_ERP_DB') ?: 'rateb_test_rollout_erp');
$hisDbName = (string) (getenv('HIS_ROLLOUT_HIS_DB') ?: 'rateb_test_rollout_his');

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
foreach ([$erpDbName, $hisDbName] as $name) {
    if (!preg_match('/^rateb_test_[a-z0-9_]+$/', $name)) {
        fwrite(STDERR, "Refusing to run against non-test database {$name}\n");
        exit(2);
    }
}
if ($erpDbName === $hisDbName) {
    fwrite(STDERR, "ERP and HIS test databases must differ\n");
    exit(2);
}

require_once $root . '/app/Core/Bootstrap.php';
\Rateb\App\Core\Bootstrap::init($root);

use Rateb\App\Core\Database;
use Rateb\App\Foundation\DatabaseHisScopeSource;
use Rateb\App\Foundation\ErpRbacHisPermissionSource;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisBootstrapService;
use Rateb\App\Foundation\HisPermissionCatalog;
use Rateb\App\Foundation\HisRoleChangeAudit;
use Rateb\App\Foundation\HisRoleAssignmentPolicy;
use Rateb\App\Foundation\HisRoleTemplateService;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\HisMigrationRunner;
use Rateb\App\Services\AuthorizationService;

$pass = 0;
$fail = 0;
$check = static function (string $name, bool $ok) use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $name . "\n";
};
$throws = static function (callable $fn, string $prefix): bool {
    try {
        $fn();
    } catch (Throwable $e) {
        return str_starts_with($e->getMessage(), $prefix);
    }

    return false;
};

$pdoOptions = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];
$connect = static function (?string $db) use ($host, $port, $user, $password, $pdoOptions): PDO {
    return new PDO(
        'mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4' . ($db !== null ? ';dbname=' . $db : ''),
        $user,
        $password,
        $pdoOptions
    );
};

// ---------------------------------------------------------------- pure policy
$check('policy: tenant user may hold own tenant HIS role', HisRoleAssignmentPolicy::userMayHold(['company_id' => 1, 'is_super_admin' => 0], ['company_id' => 1]));
$check('policy: other tenant user may not', !HisRoleAssignmentPolicy::userMayHold(['company_id' => 2, 'is_super_admin' => 0], ['company_id' => 1]));
$check('policy: super admin may not, even inside the tenant', !HisRoleAssignmentPolicy::userMayHold(['company_id' => 1, 'is_super_admin' => 1], ['company_id' => 1]));
$check('policy: platform staff may not', !HisRoleAssignmentPolicy::userMayHold(['company_id' => null, 'is_super_admin' => 0], ['company_id' => 1]));
$check('policy: global role never carries HIS', !HisRoleAssignmentPolicy::userMayHold(['company_id' => 1, 'is_super_admin' => 0], ['company_id' => null]));
$check('policy: template slugs recognised', HisRoleAssignmentPolicy::isHisTemplateSlug('his-physician') && !HisRoleAssignmentPolicy::isHisTemplateSlug('company-full-access'));

// ---------------------------------------------------------------- isolated databases
try {
    $server = $connect(null);
} catch (Throwable $e) {
    fwrite(STDERR, 'Cannot reach local test MySQL: ' . $e->getMessage() . "\n");
    exit(1);
}
foreach ([$erpDbName, $hisDbName] as $name) {
    $server->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    $server->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}
$his = $connect($hisDbName);
(new HisMigrationRunner($his, $hisDbName, $erpDbName, HisMigrationRunner::defaultDirectory()))->run();

Database::useConnectionOverride(['host' => $host, 'port' => $port, 'user' => $user, 'pass' => $password, 'db' => $erpDbName]);
$erp = Database::connection();
$check('ERP runtime connection points at the isolated test database',
    (string) $erp->query('SELECT DATABASE()')->fetchColumn() === $erpDbName);

$erp->exec(<<<'SQL'
CREATE TABLE rateb_companies (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(190) NOT NULL, slug VARCHAR(190) NULL, status ENUM('active','suspended','pending') NOT NULL DEFAULT 'active', settings TEXT NULL, created_at DATETIME NULL, updated_at DATETIME NULL) ENGINE=InnoDB;
CREATE TABLE rateb_branches (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NOT NULL, name VARCHAR(190) NOT NULL, code VARCHAR(40) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_users (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NULL, name VARCHAR(190) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE, password VARCHAR(255) NULL, is_super_admin TINYINT(1) NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT 'active', created_at DATETIME NULL, updated_at DATETIME NULL) ENGINE=InnoDB;
CREATE TABLE rateb_roles (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NULL, name VARCHAR(100) NOT NULL, slug VARCHAR(100) NOT NULL, description TEXT NULL, is_system TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uk_company_slug (company_id, slug)) ENGINE=InnoDB;
CREATE TABLE rateb_permissions (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, name_ar VARCHAR(190) NULL, slug VARCHAR(100) NOT NULL UNIQUE, module VARCHAR(50) NULL, description TEXT NULL, description_ar TEXT NULL, created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB;
CREATE TABLE rateb_role_permissions (role_id INT UNSIGNED NOT NULL, permission_id INT UNSIGNED NOT NULL, PRIMARY KEY (role_id, permission_id)) ENGINE=InnoDB;
CREATE TABLE rateb_user_roles (user_id INT UNSIGNED NOT NULL, role_id INT UNSIGNED NOT NULL, PRIMARY KEY (user_id, role_id)) ENGINE=InnoDB;
CREATE TABLE rateb_user_branches (user_id INT UNSIGNED NOT NULL, branch_id INT UNSIGNED NOT NULL, PRIMARY KEY (user_id, branch_id)) ENGINE=InnoDB;
INSERT INTO rateb_companies (id, name, slug, status) VALUES (1,'Synthetic Hospital A','syn-a','active'),(2,'Synthetic Clinic B','syn-b','active'),(3,'Suspended C','syn-c','suspended');
INSERT INTO rateb_branches (id, company_id, name, code) VALUES (1,1,'A Main','A1'),(2,2,'B Main','B1'),(3,3,'C Main','C1');
INSERT INTO rateb_users (id, company_id, name, email, is_super_admin, status) VALUES
 (1,1,'Tenant A admin','a.admin@test.invalid',0,'active'),
 (2,1,'Tenant A staff','a.staff@test.invalid',0,'active'),
 (3,2,'Tenant B admin','b.admin@test.invalid',0,'active'),
 (4,NULL,'Super Admin','sa@test.invalid',1,'active'),
 (5,NULL,'Platform staff','staff@test.invalid',0,'active'),
 (6,1,'Tenant A inactive','a.off@test.invalid',0,'inactive'),
 (7,3,'Suspended tenant admin','c.admin@test.invalid',0,'active'),
 (8,1,'Tenant A super admin row','a.sa@test.invalid',1,'active');
INSERT INTO rateb_permissions (name, slug, module) VALUES
 ('Dashboard','dashboard.view','dashboard'),('Inventory','inventory.view','inventory'),
 ('Access','access.manage','access'),('Companies','companies.manage','companies');
SQL);

$authz = new AuthorizationService();
$templates = new HisRoleTemplateService($erp);
$auditHis = new SensitiveAuditService($his);
HisRoleChangeAudit::useAuditFactory(static fn (): SensitiveAuditService => $auditHis);
$bootstrap = new HisBootstrapService($erp, $auditHis);
$check('bootstrap refused before permissions and templates exist',
    $throws(static fn () => $bootstrap->bootstrap(1, 1, 'a.admin@test.invalid', 'ops'), 'his_bootstrap_templates_missing'));

$erp->exec((string) file_get_contents($root . '/migrations/299_his_rbac_permissions.sql'));
$hisPermIds = array_map('intval', $erp->query("SELECT id FROM rateb_permissions WHERE slug LIKE 'his.%'")->fetchAll(PDO::FETCH_COLUMN));
$check('14 HIS permissions seeded', count($hisPermIds) === 14);

// ---------------------------------------------------------------- matrix: can administrators assign them?
$tenantAssignable = $authz->assignablePermissionIdSet(1);
$check('tenant role matrix accepts all 14 HIS permissions', array_diff($hisPermIds, array_keys($tenantAssignable)) === []);
$check('global role matrix accepts no HIS permission', array_intersect($hisPermIds, array_keys($authz->assignablePermissionIdSet(0))) === []);
$check('crafted POST of HIS permissions on a global role is dropped', $authz->filterAssignablePermissionIds($hisPermIds, 0) === []);
$grouped = $authz->allPermissionsGrouped();
$check('matrix lists HIS permissions under their own module', count($grouped['his_foundation'] ?? []) === 14);
$check('HIS module and permissions have Arabic labels', (static function (): bool {
    $labels = require RATEB_ROOT . '/config/permission-labels-ar.php';
    foreach (HisPermissionCatalog::slugs() as $slug) {
        if (empty($labels[$slug][0])) {
            return false;
        }
    }
    $ar = require RATEB_ROOT . '/config/lang/ar.php';

    return !empty($ar['perm_module_his_foundation']);
})());

// ---------------------------------------------------------------- bulk grant paths never include HIS
$authz->ensureCompanyRoles(1);
$fullAccess = $authz->findRoleBySlug('company-full-access', 1);
$fullAccessSlugs = $erp->query(
    'SELECT p.slug FROM rateb_role_permissions rp JOIN rateb_permissions p ON p.id = rp.permission_id WHERE rp.role_id = ' . (int) ($fullAccess['id'] ?? 0)
)->fetchAll(PDO::FETCH_COLUMN);
$check('company-full-access is seeded with ERP permissions', in_array('inventory.view', $fullAccessSlugs, true));
$check('company-full-access seeding grants no HIS permission', array_filter($fullAccessSlugs, static fn ($s) => str_starts_with((string) $s, 'his.')) === []);
$check('no ERP role outside the HIS templates carries HIS grants after ERP role seeding',
    (int) $erp->query(
        "SELECT COUNT(*) FROM rateb_role_permissions rp JOIN rateb_permissions p ON p.id = rp.permission_id
         JOIN rateb_roles r ON r.id = rp.role_id WHERE p.slug LIKE 'his.%' AND r.slug NOT LIKE 'his-%'"
    )->fetchColumn() === 0);
$branchSeed = (string) file_get_contents($root . '/app/Core/BranchSeedService.php');
$check('branch appliance full-access seed excludes HIS permissions', str_contains($branchSeed, "WHERE slug NOT LIKE \\'his.%\\'"));

// ---------------------------------------------------------------- templates visible to the users screen
$templates->ensureForCompany(1);
$templates->ensureForCompany(2);
$templates->ensureForCompany(3);
$tenantRoleSlugs = array_column($authz->allRoles(1), 'slug');
$templateSlugs = array_map([HisPermissionCatalog::class, 'roleSlug'], array_keys(HisPermissionCatalog::roleHooks()));
$check('all 10 HIS templates appear in the tenant role list', array_diff($templateSlugs, $tenantRoleSlugs) === []);
$check('HIS templates do not appear in the platform role list', array_intersect($templateSlugs, array_column($authz->allRoles(0), 'slug')) === []);

$roleOf = static function (int $companyId, string $slug) use ($authz): int {
    return (int) (($authz->findRoleBySlug($slug, $companyId))['id'] ?? 0);
};
$physA = $roleOf(1, 'his-physician');
$physB = $roleOf(2, 'his-physician');
$adminA = $roleOf(1, 'his-system-administrator');
$fullA = (int) ($fullAccess['id'] ?? 0);

// ---------------------------------------------------------------- assignment rules
$check('tenant user may receive own tenant HIS role', $authz->roleAssignableToUser(2, $physA));
$check('tenant user may not receive another tenant HIS role', !$authz->roleAssignableToUser(2, $physB));
$check('super admin may not receive a HIS role', !$authz->roleAssignableToUser(4, $physA));
$check('super admin flagged inside a tenant may not receive a HIS role', !$authz->roleAssignableToUser(8, $physA));
$check('platform staff may not receive a HIS role', !$authz->roleAssignableToUser(5, $physA));
$check('ERP regression: super admin may still receive ERP tenant roles', $authz->roleAssignableToUser(4, $fullA));
$check('ERP regression: tenant user may receive own ERP role', $authz->roleAssignableToUser(2, $fullA));

$erp->exec("INSERT INTO rateb_roles (company_id, name, slug, is_system) VALUES (1, 'Custom ward lead', 'custom-ward-lead', 0)");
$customRole = (int) $erp->lastInsertId();
$authz->syncRolePermissions($customRole, $authz->filterAssignablePermissionIds([$hisPermIds[0]], 1));
$check('custom tenant role given a HIS permission in the matrix becomes a HIS role', !$authz->roleAssignableToUser(4, $customRole) && $authz->roleAssignableToUser(2, $customRole));

$authz->syncUserRoles(4, [$physA, $fullA]);
$saRoles = $authz->getUserRoleIds(4);
$check('user form: HIS role silently dropped for super admin, ERP role kept', !in_array($physA, $saRoles, true) && in_array($fullA, $saRoles, true));
$authz->syncUserRoles(2, [$physA, $physB, $fullA]);
$staffRoles = array_map('intval', $erp->query('SELECT role_id FROM rateb_user_roles WHERE user_id = 2')->fetchAll(PDO::FETCH_COLUMN));
sort($staffRoles);
$expectedStaff = [$physA, $fullA];
sort($expectedStaff);
$check('user form: only own-tenant HIS role is stored', $staffRoles === $expectedStaff);

$runtime = new HisAuthorizationService(new ErpRbacHisPermissionSource($erp), new DatabaseHisScopeSource($erp, static fn (): PDO => $his));
$check('assigned tenant user gains exactly the template grants', $runtime->can(2, 1, 'his.chart.view') && !$runtime->can(2, 1, 'his.audit.view'));
$check('company-full-access alone grants no HIS access', !$runtime->hasAnyHisPermission(4, 1));
$erp->prepare('INSERT IGNORE INTO rateb_user_roles VALUES (8, :r)')->execute(['r' => $physA]);
$check('runtime denies a super admin even if a HIS role row is forced in SQL', !$runtime->hasAnyHisPermission(8, 1));
$erp->exec('DELETE FROM rateb_user_roles WHERE user_id = 8');
$authz->syncUserRoles(2, [$fullA]);
$erp->exec('DELETE FROM rateb_role_permissions WHERE role_id = ' . $customRole);

// ---------------------------------------------------------------- first-user bootstrap
$check('bootstrap rejects super admin', $throws(static fn () => $bootstrap->bootstrap(1, 4, 'sa@test.invalid', 'ops'), 'his_bootstrap_user_not_tenant_member'));
$check('bootstrap rejects tenant-flagged super admin', $throws(static fn () => $bootstrap->bootstrap(1, 8, 'a.sa@test.invalid', 'ops'), 'his_bootstrap_user_not_tenant_member'));
$check('bootstrap rejects platform staff', $throws(static fn () => $bootstrap->bootstrap(1, 5, 'staff@test.invalid', 'ops'), 'his_bootstrap_user_not_tenant_member'));
$check('bootstrap rejects user of another tenant', $throws(static fn () => $bootstrap->bootstrap(1, 3, 'b.admin@test.invalid', 'ops'), 'his_bootstrap_user_not_tenant_member'));
$check('bootstrap rejects inactive user', $throws(static fn () => $bootstrap->bootstrap(1, 6, 'a.off@test.invalid', 'ops'), 'his_bootstrap_user_not_tenant_member'));
$check('bootstrap rejects suspended tenant', $throws(static fn () => $bootstrap->bootstrap(3, 7, 'c.admin@test.invalid', 'ops'), 'his_bootstrap_company_inactive'));
$check('bootstrap requires the operator to confirm the e-mail', $throws(static fn () => $bootstrap->bootstrap(1, 1, 'someone@test.invalid', 'ops'), 'his_bootstrap_email_mismatch'));
$check('bootstrap requires an operator identity', $throws(static fn () => $bootstrap->bootstrap(1, 1, 'a.admin@test.invalid', '  '), 'his_bootstrap_invalid_arguments'));

$failingBootstrap = new HisBootstrapService($erp, new SensitiveAuditService($erp));
$check('bootstrap aborts when the HIS audit write fails', $throws(static fn () => $failingBootstrap->bootstrap(1, 1, 'a.admin@test.invalid', 'ops'), 'sensitive_audit_write_failed'));
$check('failed bootstrap leaves no role assignment', !$bootstrap->tenantHasHisHolder(1) && !in_array($adminA, $authz->getUserRoleIds(1), true));

$result = $bootstrap->bootstrap(1, 1, ' A.Admin@test.invalid ', 'Ops engineer / CHG-1');
$check('bootstrap assigns the tenant system administrator template', $result['role_id'] === $adminA && in_array($adminA, $authz->getUserRoleIds(1), true));
$auditRow = $his->query("SELECT * FROM his_sensitive_audit_log WHERE company_id = 1 AND action = 'his_bootstrap_role_assigned'")->fetch();
$payload = json_decode((string) ($auditRow['payload_json'] ?? ''), true);
$check('bootstrap is recorded in the HIS audit chain', is_array($auditRow) && $auditRow['resource_id'] === '1'
    && $auditRow['user_id'] === null && ($payload['operator'] ?? '') === 'Ops engineer / CHG-1'
    && ($payload['role_slug'] ?? '') === 'his-system-administrator' && $auditHis->verifyChain(1)['ok'] === true);
$runtime = new HisAuthorizationService(
    new ErpRbacHisPermissionSource($erp),
    new DatabaseHisScopeSource($erp, static fn (): PDO => $his)
);
$check('bootstrapped admin gets foundation admin and audit view only',
    $runtime->can(1, 1, 'his.foundation.admin') && $runtime->can(1, 1, 'his.audit.view') && !$runtime->can(1, 1, 'his.chart.view'));
$check('bootstrap does not grant access in another tenant', !$runtime->hasAnyHisPermission(1, 2));
$check('second bootstrap in the same tenant is refused', $throws(static fn () => $bootstrap->bootstrap(1, 2, 'a.staff@test.invalid', 'ops'), 'his_bootstrap_already_completed'));
$check('tenant B bootstraps independently', $bootstrap->bootstrap(2, 3, 'b.admin@test.invalid', 'ops')['user_id'] === 3);

$erp->prepare('INSERT INTO rateb_role_permissions VALUES (:r, :p)')->execute(['r' => $roleOf(3, 'his-system-administrator'), 'p' => $hisPermIds[2]]);
$erp->exec("UPDATE rateb_companies SET status = 'active' WHERE id = 3");
$check('bootstrap refuses a tampered administrator template', $throws(static fn () => $bootstrap->bootstrap(3, 7, 'c.admin@test.invalid', 'ops'), 'his_bootstrap_templates_missing'));

// After bootstrap, the tenant HIS admin assigns further roles through the ERP users screen.
$authz->syncUserRoles(2, [$fullA, $physA]);
$check('after bootstrap, ERP users screen assigns further HIS roles', (new HisAuthorizationService(
    new ErpRbacHisPermissionSource($erp),
    new DatabaseHisScopeSource($erp, static fn (): PDO => $his)
))->can(2, 1, 'his.chart.view'));

$cli = (string) file_get_contents($root . '/bin/his-bootstrap-admin.php');
$check('bootstrap CLI is command-line only and requires an operator', str_contains($cli, "PHP_SAPI !== 'cli'") && str_contains($cli, "trim(\$operator) === ''"));
$service = (string) file_get_contents($root . '/app/Foundation/HisBootstrapService.php');
$check('bootstrap has no hardcoded account', preg_match('/@[a-z0-9.-]+\.[a-z]{2,}/i', $service) === 0 && !str_contains($service, 'is_super_admin = 1'));

$dotenvPath = dirname($root) . '/.env';
$dotenvPinsHis = is_file($dotenvPath) && preg_match('/^\s*RATEB_HIS_DB_NAME\s*=/m', (string) file_get_contents($dotenvPath)) === 1;
if ($dotenvPinsHis) {
    echo "SKIP: audit-verify CLI subprocess (project .env pins RATEB_HIS_DB_NAME and overrides process env)\n";
} else {
    $auditRows = static fn (): int => (int) $his->query('SELECT COUNT(*) FROM his_sensitive_audit_log')->fetchColumn();
    $rowsBefore = $auditRows();
    $adminHisExists = (int) $server->query("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = 'admin_his'")->fetchColumn() === 1;
    if ($adminHisExists) {
        fwrite(STDERR, "Refusing audit-verify CLI check: local admin_his already exists\n");
        exit(2);
    }
    $server->exec('CREATE DATABASE `admin_his` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    foreach ($his->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $server->exec('CREATE TABLE `admin_his`.`' . $table . '` LIKE `' . $hisDbName . '`.`' . $table . '`');
        $server->exec('INSERT INTO `admin_his`.`' . $table . '` SELECT * FROM `' . $hisDbName . '`.`' . $table . '`');
    }
    $verifyEnv = array_merge(getenv(), [
        'RATEB_HIS_DB_NAME' => 'admin_his',
        'RATEB_HIS_DB_HOST' => $host,
        'RATEB_HIS_DB_PORT' => (string) $port,
        'RATEB_HIS_DB_USER' => $user,
        'RATEB_HIS_DB_PASS' => $password,
    ]);
    $proc = proc_open([PHP_BINARY, $root . '/bin/his-audit-verify.php', '--all'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $verifyEnv);
    $verifyOut = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $verifyCode = proc_close($proc);
    $check('audit-verify CLI reports every tenant chain intact (exit 0)', $verifyCode === 0
        && str_contains($verifyOut, 'company=1 ok=yes') && str_contains($verifyOut, 'company=2 ok=yes'));
    $check('audit-verify CLI writes nothing', $auditRows() === $rowsBefore);
    $server->exec('DROP DATABASE IF EXISTS `admin_his`');
}
$verifySrc = (string) file_get_contents($root . '/bin/his-audit-verify.php');
$check('audit-verify CLI is command-line only and read-only', str_contains($verifySrc, "PHP_SAPI !== 'cli'")
    && preg_match('/\b(INSERT|UPDATE|DELETE|append)\b/i', $verifySrc) === 0);

Database::clearConnectionOverride();
if (getenv('HIS_TEST_KEEP_DB') !== '1') {
    $erp = null;
    $his = null;
    foreach ([$erpDbName, $hisDbName] as $name) {
        $server->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    }
}

echo "\nHIS rollout (role assignment + bootstrap): {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
