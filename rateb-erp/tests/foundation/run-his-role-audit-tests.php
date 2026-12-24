<?php
declare(strict_types=1);

/**
 * HIS role assignment / revocation audit suite.
 *
 * Drives the real ERP AuthorizationService, controller-equivalent delete paths and the HIS
 * template service against throwaway databases, and checks that every HIS role grant, change,
 * revocation and refused grant lands in the tenant's append-only HIS audit chain, atomically
 * with the ERP change, and that nothing changes when the audit cannot be written.
 *
 * Env: HIS_TEST_DB_HOST/PORT/USER/PASS, HIS_ROLEAUDIT_ERP_DB (rateb_test_roleaudit_erp),
 *      HIS_ROLEAUDIT_HIS_DB (rateb_test_roleaudit_his), HIS_TEST_KEEP_DB=1.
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
$erpDbName = (string) (getenv('HIS_ROLEAUDIT_ERP_DB') ?: 'rateb_test_roleaudit_erp');
$hisDbName = (string) (getenv('HIS_ROLEAUDIT_HIS_DB') ?: 'rateb_test_roleaudit_his');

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
use Rateb\App\Foundation\HisAuditFailure;
use Rateb\App\Foundation\HisPermissionCatalog;
use Rateb\App\Foundation\HisRoleChangeAudit;
use Rateb\App\Foundation\HisRoleRevocationService;
use Rateb\App\Foundation\HisRoleTemplateService;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\HisMigrationRunner;
use Rateb\App\Models\User;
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
$dsn = static fn (?string $db): string => 'mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4' . ($db !== null ? ';dbname=' . $db : '');
$connect = static fn (?string $db): PDO => new PDO($dsn($db), $user, $password, $pdoOptions);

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

// Same foreign keys as ERP migration 001, so user and role deletes cascade to role links.
$erp->exec(<<<'SQL'
CREATE TABLE rateb_companies (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(190) NOT NULL, slug VARCHAR(190) NULL, status ENUM('active','suspended','pending') NOT NULL DEFAULT 'active', settings TEXT NULL, created_at DATETIME NULL, updated_at DATETIME NULL) ENGINE=InnoDB;
CREATE TABLE rateb_branches (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NOT NULL, name VARCHAR(190) NOT NULL, code VARCHAR(40) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_users (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NULL, name VARCHAR(190) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE, password VARCHAR(255) NULL, is_super_admin TINYINT(1) NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT 'active', created_at DATETIME NULL, updated_at DATETIME NULL) ENGINE=InnoDB;
CREATE TABLE rateb_roles (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NULL, name VARCHAR(100) NOT NULL, slug VARCHAR(100) NOT NULL, description TEXT NULL, is_system TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uk_company_slug (company_id, slug)) ENGINE=InnoDB;
CREATE TABLE rateb_permissions (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, name_ar VARCHAR(190) NULL, slug VARCHAR(100) NOT NULL UNIQUE, module VARCHAR(50) NULL, description TEXT NULL, description_ar TEXT NULL, created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB;
CREATE TABLE rateb_role_permissions (role_id INT UNSIGNED NOT NULL, permission_id INT UNSIGNED NOT NULL, PRIMARY KEY (role_id, permission_id),
  CONSTRAINT fk_rp_role FOREIGN KEY (role_id) REFERENCES rateb_roles(id) ON DELETE CASCADE,
  CONSTRAINT fk_rp_permission FOREIGN KEY (permission_id) REFERENCES rateb_permissions(id) ON DELETE CASCADE) ENGINE=InnoDB;
CREATE TABLE rateb_user_roles (user_id INT UNSIGNED NOT NULL, role_id INT UNSIGNED NOT NULL, PRIMARY KEY (user_id, role_id),
  CONSTRAINT fk_ur_user FOREIGN KEY (user_id) REFERENCES rateb_users(id) ON DELETE CASCADE,
  CONSTRAINT fk_ur_role FOREIGN KEY (role_id) REFERENCES rateb_roles(id) ON DELETE CASCADE) ENGINE=InnoDB;
CREATE TABLE rateb_user_branches (user_id INT UNSIGNED NOT NULL, branch_id INT UNSIGNED NOT NULL, PRIMARY KEY (user_id, branch_id)) ENGINE=InnoDB;
INSERT INTO rateb_companies (id, name, slug, status) VALUES (1,'Synthetic Hospital A','syn-a','active'),(2,'Synthetic Clinic B','syn-b','active');
INSERT INTO rateb_branches (id, company_id, name, code) VALUES (1,1,'A Main','A1'),(2,2,'B Main','B1');
INSERT INTO rateb_users (id, company_id, name, email, is_super_admin, status) VALUES
 (1,1,'Tenant A access admin','a.admin@test.invalid',0,'active'),
 (2,1,'Tenant A staff','a.staff@test.invalid',0,'active'),
 (3,2,'Tenant B access admin','b.admin@test.invalid',0,'active'),
 (4,NULL,'Super Admin','sa@test.invalid',1,'active'),
 (5,1,'Tenant A nurse','a.nurse@test.invalid',0,'active'),
 (6,2,'Tenant B staff','b.staff@test.invalid',0,'active');
INSERT INTO rateb_permissions (name, slug, module) VALUES
 ('Dashboard','dashboard.view','dashboard'),('Inventory','inventory.view','inventory'),('Access','access.manage','access');
SQL);
$erp->exec((string) file_get_contents($root . '/migrations/299_his_rbac_permissions.sql'));
$permId = static function (string $slug) use ($erp): int {
    $stmt = $erp->prepare('SELECT id FROM rateb_permissions WHERE slug = :s');
    $stmt->execute(['s' => $slug]);

    return (int) $stmt->fetchColumn();
};

$audit = new SensitiveAuditService($his);
$actor = 1;
HisRoleChangeAudit::useAuditFactory(static fn (): SensitiveAuditService => $audit);
HisRoleChangeAudit::useActorResolver(static function () use (&$actor): ?int {
    return $actor;
});
// A separate connection to a database without HIS audit tables: every append fails.
$noAuditTables = $connect($erpDbName);
$useFailingAudit = static fn () => HisRoleChangeAudit::useAuditFactory(static fn (): SensitiveAuditService => new SensitiveAuditService($noAuditTables));
$useUnavailableAudit = static fn () => HisRoleChangeAudit::useAuditFactory(static function (): SensitiveAuditService {
    throw new HisAuditFailure('sensitive_audit_unavailable');
});
$useGoodAudit = static fn () => HisRoleChangeAudit::useAuditFactory(static fn (): SensitiveAuditService => $audit);

$count = static fn (int $cid): int => (int) $his->query('SELECT COUNT(*) FROM his_sensitive_audit_log WHERE company_id = ' . $cid)->fetchColumn();
$since = static function (int $cid, int $afterCount) use ($his): array {
    $rows = $his->query('SELECT * FROM his_sensitive_audit_log WHERE company_id = ' . $cid . ' ORDER BY chain_seq')->fetchAll();
    $rows = array_slice($rows, $afterCount);
    foreach ($rows as &$row) {
        $row['payload'] = json_decode((string) $row['payload_json'], true) ?: [];
    }

    return $rows;
};
$links = static fn (int $uid): array => array_map('intval', $erp->query('SELECT role_id FROM rateb_user_roles WHERE user_id = ' . $uid . ' ORDER BY role_id')->fetchAll(PDO::FETCH_COLUMN));
$sorted = static function (array $a): array {
    sort($a);

    return $a;
};

$authz = new AuthorizationService();
$templates = new HisRoleTemplateService($erp);

// ---------------------------------------------------------------- template initialisation
$templates->ensureForCompany(1);
$rows = $since(1, 0);
$check('template initialisation writes one change record per template role (10)', count($rows) === 10
    && count(array_filter($rows, static fn ($r) => $r['action'] === HisRoleChangeAudit::ACTION_CHANGED
        && $r['payload']['source'] === 'cli:his-role-templates' && $r['payload']['permissions_added'] !== [])) === 10);
$check('template initialisation is recorded only in its own tenant chain', $count(2) === 0);
$before = $count(1);
$templates->ensureForCompany(1);
$check('re-running templates with no change writes nothing', $count(1) === $before);
$templates->ensureForCompany(2);
$check('tenant B templates recorded in tenant B chain', $count(2) === 10 && $count(1) === $before);

$authz->ensureCompanyRoles(1);
$authz->ensureCompanyRoles(2);
$role = static fn (int $cid, string $slug): int => (int) (($authz->findRoleBySlug($slug, $cid))['id'] ?? 0);
$physA = $role(1, 'his-physician');
$nurseA = $role(1, 'his-nurse');
$physB = $role(2, 'his-physician');
$fullA = $role(1, 'company-full-access');
$check('ERP full-access role seeding writes no HIS audit record', $count(1) === $before && $count(2) === 10);
$physPerms = HisPermissionCatalog::roleHooks()['physician'];
sort($physPerms);

// ---------------------------------------------------------------- grant
$actor = 1;
$n = $count(1);
$authz->syncUserRoles(2, [$physA]);
$rows = $since(1, $n);
$g = $rows[0] ?? ['payload' => []];
$check('grant: exactly one record', count($rows) === 1 && $g['action'] === HisRoleChangeAudit::ACTION_GRANTED);
$check('grant: actor, target, tenant and role recorded', (int) $g['user_id'] === 1 && $g['resource_type'] === 'erp_user' && $g['resource_id'] === '2'
    && $g['payload']['actor_user_id'] === 1 && $g['payload']['target_user_id'] === 2 && $g['payload']['company_id'] === 1
    && $g['payload']['target_user_company_id'] === 1 && $g['payload']['role_id'] === $physA && $g['payload']['role_slug'] === 'his-physician');
$check('grant: affected HIS permissions recorded', $g['payload']['permissions'] === $physPerms);
$check('grant: operation, outcome, source, channel and timestamp recorded', $g['payload']['operation'] === 'grant' && $g['payload']['outcome'] === 'success'
    && $g['payload']['source'] === 'erp:user_roles' && $g['payload']['channel'] === 'cli'
    && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) $g['payload']['occurred_at']) === 1 && !empty($g['created_at']));
$check('grant: ERP link stored and chain verifies', $links(2) === [$physA] && $audit->verifyChain(1)['ok'] === true);

// ---------------------------------------------------------------- ERP-only edits stay independent of HIS
$n = $count(1);
$useUnavailableAudit();
$authz->syncUserRoles(2, [$physA, $fullA]);
$useGoodAudit();
$check('ERP-only role edit writes no HIS record and works even when HIS audit is unavailable',
    $count(1) === $n && $links(2) === $sorted([$physA, $fullA]));

// ---------------------------------------------------------------- change (swap) and revoke
$n = $count(1);
$authz->syncUserRoles(2, [$nurseA, $fullA]);
$rows = $since(1, $n);
$actions = array_column($rows, 'action');
sort($actions);
$check('role swap records one revoke and one grant', $actions === [HisRoleChangeAudit::ACTION_GRANTED, HisRoleChangeAudit::ACTION_REVOKED]);
$revoke = array_values(array_filter($rows, static fn ($r) => $r['action'] === HisRoleChangeAudit::ACTION_REVOKED))[0] ?? ['payload' => []];
$check('revoke record names the removed role and its permissions', ($revoke['payload']['role_id'] ?? 0) === $physA
    && ($revoke['payload']['permissions'] ?? []) === $physPerms && ($revoke['payload']['operation'] ?? '') === 'revoke');

$n = $count(1);
$nursePermIds = $authz->getRolePermissionIds($nurseA);
$dropped = $permId(HisPermissionCatalog::roleHooks()['nurse'][0]);
$authz->syncRolePermissions($nurseA, array_values(array_diff($nursePermIds, [$dropped])));
$rows = $since(1, $n);
$c = $rows[0] ?? ['payload' => []];
$check('permission change on a held HIS role: one change record', count($rows) === 1 && $c['action'] === HisRoleChangeAudit::ACTION_CHANGED
    && $c['resource_type'] === 'erp_role' && $c['resource_id'] === (string) $nurseA);
$check('change record lists removed permission and affected holders', ($c['payload']['permissions_removed'] ?? []) === [HisPermissionCatalog::roleHooks()['nurse'][0]]
    && ($c['payload']['target_user_ids'] ?? []) === [2] && ($c['payload']['operation'] ?? '') === 'change' && (int) $c['user_id'] === 1);

// ---------------------------------------------------------------- matrix
$erp->exec("INSERT INTO rateb_roles (company_id, name, slug) VALUES (1, 'Ward lead', 'ward-lead')");
$wardLead = (int) $erp->lastInsertId();
$authz->syncUserRoles(5, [$wardLead]);
$matrix = [];
foreach ($authz->allRoles(1) as $r) {
    $matrix[(int) $r['id']] = $authz->getRolePermissionIds((int) $r['id']);
}
$hisChart = $permId('his.chart.view');
$matrix[$wardLead][] = $hisChart;
$matrix[$fullA][] = $hisChart;
$n = $count(1);
$authz->syncMatrixFromPost($matrix, 1);
$rows = $since(1, $n);
$check('matrix: custom role gaining a HIS permission is recorded as a change with its holders', count($rows) === 1
    && $rows[0]['resource_id'] === (string) $wardLead && $rows[0]['payload']['permissions_added'] === ['his.chart.view']
    && $rows[0]['payload']['target_user_ids'] === [5] && $rows[0]['payload']['source'] === 'erp:access_matrix');
$check('matrix: HIS permission ticked on Company Full Access is dropped', !in_array($hisChart, $authz->getRolePermissionIds($fullA), true));
$matrix[$wardLead] = array_values(array_diff($matrix[$wardLead], [$hisChart]));
$authz->syncMatrixFromPost($matrix, 1);

// ---------------------------------------------------------------- refused grants
$n1 = $count(1);
$n2 = $count(2);
$authz->syncUserRoles(4, [$physA]);
$rows = $since(1, $n1);
$check('super admin grant refused and recorded as denied in the role tenant chain', $links(4) === [] && count($rows) === 1
    && $rows[0]['action'] === HisRoleChangeAudit::ACTION_DENIED && $rows[0]['payload']['outcome'] === 'denied'
    && $rows[0]['payload']['reason'] === 'super_admin' && $rows[0]['payload']['target_user_id'] === 4);
$actor = 3;
$authz->syncUserRoles(3, [$physA]);
$rows = $since(1, $n1 + 1);
$check('cross-tenant grant refused; recorded in the role tenant chain only', !in_array($physA, $links(3), true) && count($rows) === 1
    && $rows[0]['payload']['reason'] === 'not_tenant_member' && $rows[0]['payload']['target_user_company_id'] === 2
    && (int) $rows[0]['user_id'] === 3 && $count(2) === $n2);
$authz->assignRole(4, $physA);
$check('assignRole refusal is recorded too', $links(4) === [] && ($since(1, $n1 + 2)[0]['payload']['reason'] ?? '') === 'super_admin');

// ---------------------------------------------------------------- tenant isolation
$actor = 3;
$n1 = $count(1);
$n2 = $count(2);
$authz->syncUserRoles(6, [$physB]);
$rows = $since(2, $n2);
$check('tenant B grant recorded only in tenant B chain with tenant B actor', count($rows) === 1 && $count(1) === $n1
    && (int) $rows[0]['user_id'] === 3 && (int) $rows[0]['company_id'] === 2 && $rows[0]['payload']['company_id'] === 2
    && $rows[0]['resource_id'] === '6');
$check('both tenant chains verify independently', $audit->verifyChain(1)['ok'] === true && $audit->verifyChain(2)['ok'] === true);

// ---------------------------------------------------------------- assignRole grant
$actor = 1;
$n = $count(1);
$authz->assignRole(5, $physA);
$rows = $since(1, $n);
$check('assignRole grant recorded with its source', count($rows) === 1 && $rows[0]['action'] === HisRoleChangeAudit::ACTION_GRANTED
    && $rows[0]['payload']['source'] === 'erp:assign_role' && $rows[0]['resource_id'] === '5');

// ---------------------------------------------------------------- fail closed
$n = $count(1);
$before5 = $links(5);
$useFailingAudit();
$check('grant refused when the audit write fails', $throws(static fn () => $authz->syncUserRoles(2, [$physA, $nurseA, $fullA]), 'sensitive_audit_write_failed'));
$useGoodAudit();
$check('failed grant leaves the previous role links intact (delete rolled back)', $links(2) === $sorted([$nurseA, $fullA]));
$useFailingAudit();
$check('revoke refused when the audit write fails', $throws(static fn () => $authz->syncUserRoles(5, []), 'sensitive_audit_write_failed'));
$useGoodAudit();
$check('failed revoke keeps the HIS role', $links(5) === $before5);
$useUnavailableAudit();
$check('change refused when the HIS audit database is unavailable', $throws(static fn () => $authz->syncRolePermissions($nurseA, []), 'sensitive_audit_unavailable'));
$useGoodAudit();
$check('failed change keeps the role permissions', $authz->getRolePermissionIds($nurseA) !== []);
$useFailingAudit();
$check('refused-grant record failure also blocks the edit', $throws(static fn () => $authz->syncUserRoles(4, [$physA, $fullA]), 'sensitive_audit_write_failed'));
$useGoodAudit();
$check('blocked edit left the super admin roles unchanged', !in_array($fullA, $links(4), true));
$check('no audit record written by any failed attempt', $count(1) === $n && $audit->verifyChain(1)['ok'] === true);

// Caller-owned transaction: the audit failure propagates and the caller's rollback undoes everything.
$useFailingAudit();
$erp->beginTransaction();
$propagated = false;
try {
    $authz->syncUserRoles(2, [$physA]);
} catch (HisAuditFailure $e) {
    $propagated = true;
}
$erp->rollBack();
$useGoodAudit();
$check('inside a caller transaction the failure propagates and nothing is kept', $propagated && $links(2) === $sorted([$nurseA, $fullA]));

// ---------------------------------------------------------------- role, user and tenant deletes
$actor = 1;
$n = $count(1);
$useFailingAudit();
$check('role delete refused when the audit write fails', $throws(static fn () => $authz->trackHisRoleChange(['roles' => [$nurseA]], 'erp:roles.delete', static function () use ($erp, $nurseA): void {
    $erp->prepare('DELETE FROM rateb_role_permissions WHERE role_id = ?')->execute([$nurseA]);
    $erp->prepare('DELETE FROM rateb_user_roles WHERE role_id = ?')->execute([$nurseA]);
    $erp->prepare('DELETE FROM rateb_roles WHERE id = ?')->execute([$nurseA]);
}), 'sensitive_audit_write_failed'));
$useGoodAudit();
$check('refused role delete keeps the role and its holders', $role(1, 'his-nurse') === $nurseA && in_array($nurseA, $links(2), true));
$authz->trackHisRoleChange(['roles' => [$nurseA]], 'erp:roles.delete', static function () use ($erp, $nurseA): void {
    $erp->prepare('DELETE FROM rateb_role_permissions WHERE role_id = ?')->execute([$nurseA]);
    $erp->prepare('DELETE FROM rateb_user_roles WHERE role_id = ?')->execute([$nurseA]);
    $erp->prepare('DELETE FROM rateb_roles WHERE id = ?')->execute([$nurseA]);
});
$rows = $since(1, $n);
$byAction = array_count_values(array_column($rows, 'action'));
$deleted = array_values(array_filter($rows, static fn ($r) => $r['action'] === HisRoleChangeAudit::ACTION_CHANGED))[0] ?? ['payload' => []];
$check('role delete records a revoke per holder and a role-deleted change', ($byAction[HisRoleChangeAudit::ACTION_REVOKED] ?? 0) === 1
    && ($deleted['payload']['role_deleted'] ?? false) === true && ($deleted['payload']['target_user_ids'] ?? []) === [2]);

$authz->syncUserRoles(2, [$physA]);
$n = $count(1);
$useFailingAudit();
$check('user delete refused when the audit write fails', $throws(static fn () => $authz->trackHisRoleChange(['users' => [2]], 'erp:users.delete', static fn () => (new User())->delete(2)), 'sensitive_audit_write_failed'));
$useGoodAudit();
$check('refused user delete keeps the user and the HIS role', (new User())->find(2) !== null && $links(2) === [$physA]);
$authz->trackHisRoleChange(['users' => [2]], 'erp:users.delete', static fn () => (new User())->delete(2));
$rows = $since(1, $n);
$check('user delete (FK cascade) records the HIS revoke', (new User())->find(2) === null && count($rows) === 1
    && $rows[0]['action'] === HisRoleChangeAudit::ACTION_REVOKED && $rows[0]['resource_id'] === '2' && $rows[0]['payload']['source'] === 'erp:users.delete');

$n2 = $count(2);
$authz->trackHisRoleChange(['companies' => [2]], 'erp:company_tenant_remove', static function () use ($erp): void {
    $erp->exec('DELETE ur FROM rateb_user_roles ur JOIN rateb_users u ON u.id = ur.user_id WHERE u.company_id = 2');
});
$rows = $since(2, $n2);
$check('tenant-wide removal records each HIS revoke in that tenant chain', count($rows) === 1 && $rows[0]['resource_id'] === '6'
    && $rows[0]['action'] === HisRoleChangeAudit::ACTION_REVOKED);

// ---------------------------------------------------------------- global and bulk roles never carry HIS
$erp->exec("INSERT INTO rateb_roles (company_id, name, slug) VALUES (NULL, 'Platform auditor', 'platform-auditor')");
$globalRole = (int) $erp->lastInsertId();
$authz->syncRolePermissions($globalRole, [$hisChart, $permId('dashboard.view')]);
$check('HIS permission sent for a global role is dropped', $authz->getRolePermissionIds($globalRole) === [$permId('dashboard.view')]);
$authz->syncRolePermissions($fullA, array_merge($authz->getRolePermissionIds($fullA), [$hisChart]));
$check('HIS permission sent for Company Full Access is dropped', !in_array($hisChart, $authz->getRolePermissionIds($fullA), true));
$check('raw HIS grant on a global role inside a tracked change is refused and rolled back', $throws(static fn () => $authz->trackHisRoleChange(['roles' => [$globalRole]], 'test', static function () use ($erp, $globalRole, $hisChart): void {
    $erp->prepare('INSERT INTO rateb_role_permissions VALUES (?, ?)')->execute([$globalRole, $hisChart]);
}), 'his_permissions_on_global_role') && !in_array($hisChart, $authz->getRolePermissionIds($globalRole), true));
$check('raw HIS grant on Company Full Access inside a tracked change is refused and rolled back', $throws(static fn () => $authz->trackHisRoleChange(['roles' => [$fullA]], 'test', static function () use ($erp, $fullA, $hisChart): void {
    $erp->prepare('INSERT INTO rateb_role_permissions VALUES (?, ?)')->execute([$fullA, $hisChart]);
}), 'his_permissions_on_bulk_role') && !in_array($hisChart, $authz->getRolePermissionIds($fullA), true));

// ---------------------------------------------------------------- tamper resistance
$roleRow = $his->query("SELECT id FROM his_sensitive_audit_log WHERE company_id = 1 AND action = 'his_role_granted' ORDER BY id LIMIT 1")->fetchColumn();
$tamper = static function (string $sql) use ($his): bool {
    try {
        $his->exec($sql);
    } catch (PDOException $e) {
        return true;
    }

    return false;
};
$check('role audit records cannot be edited', $tamper("UPDATE his_sensitive_audit_log SET payload_json = '{}' WHERE id = " . (int) $roleRow));
$check('role audit records cannot be deleted', $tamper('DELETE FROM his_sensitive_audit_log WHERE id = ' . (int) $roleRow));
$check('tenant chains still verify after tampering attempts', $audit->verifyChain(1)['ok'] === true && $audit->verifyChain(2)['ok'] === true);

// ---------------------------------------------------------------- ERP commit failure is compensated
final class CommitFailingPdo extends PDO
{
    public function commit(): bool
    {
        throw new PDOException('simulated ERP commit failure');
    }
}
$failingErp = new CommitFailingPdo($dsn($erpDbName), $user, $password, $pdoOptions);
$n = $count(1);
$commitFailed = false;
try {
    (new HisRoleChangeAudit($failingErp))->track(['users' => [5]], 'test:commit_failure', static function () use ($failingErp, $nurseA, $physA): void {
        $failingErp->prepare('DELETE FROM rateb_user_roles WHERE user_id = 5 AND role_id = ?')->execute([$physA]);
    });
} catch (PDOException $e) {
    $commitFailed = true;
}
$failingErp->rollBack();
$rows = $since(1, $n);
$check('ERP commit failure: change not applied', $commitFailed && in_array($physA, $links(5), true));
$check('ERP commit failure: audit gets a compensating aborted record that supersedes the revoke', count($rows) === 2
    && $rows[0]['action'] === HisRoleChangeAudit::ACTION_REVOKED && $rows[1]['action'] === HisRoleChangeAudit::ACTION_ABORTED
    && $rows[1]['payload']['superseded_chain_seqs'] === [(int) $rows[0]['chain_seq']] && $audit->verifyChain(1)['ok'] === true);
$failingErp = null;

// ---------------------------------------------------------------- rollback R2: audited revoke and restore
$revoker = new HisRoleRevocationService($erp);
$actor = null;
$authz->syncUserRoles(1, [$physA]);
$held = [$links(1), $links(5)];
$n = $count(1);
$useFailingAudit();
$check('R2 revoke refused when the audit write fails', $throws(static fn () => $revoker->revoke(1, null, 'Ops / CHG-9'), 'sensitive_audit_write_failed'));
$useGoodAudit();
$check('refused R2 revoke changes nothing', [$links(1), $links(5)] === $held && $count(1) === $n);
$check('R2 revoke requires an operator', $throws(static fn () => $revoker->revoke(1, null, ' '), 'his_revoke_invalid_arguments'));
$removed = $revoker->revoke(1, null, 'Ops / CHG-9');
$rows = $since(1, $n);
$check('R2 revoke removes every HIS link of the tenant and returns them', count($removed) === 2 && !in_array($physA, $links(1), true) && !in_array($physA, $links(5), true));
$check('R2 revoke writes one audited revoke per link with the operator in the source', count($rows) === 2
    && array_unique(array_column($rows, 'action')) === [HisRoleChangeAudit::ACTION_REVOKED]
    && str_starts_with((string) $rows[0]['payload']['source'], 'cli:his-revoke-roles operator=Ops / CHG-9')
    && $rows[0]['user_id'] === null);
$check('R2 revoke leaves ERP users, roles and tenant B untouched', (new User())->find(5) !== null && $role(1, 'his-physician') === $physA && $count(2) === $n2 + 1);
$check('R2 restore refuses links of another tenant', $throws(static fn () => $revoker->restore(1, [['user_id' => 6, 'role_id' => $physB]], 'Ops / CHG-9'), 'his_restore_link_outside_company'));
$n = $count(1);
$check('R2 restore re-grants the saved links', $revoker->restore(1, $removed, 'Ops / CHG-9') === 2 && [$links(1), $links(5)] === $held);
$check('R2 restore is audited as grants', count(array_filter($since(1, $n), static fn ($r) => $r['action'] === HisRoleChangeAudit::ACTION_GRANTED)) === 2);
$check('tenant chain verifies after rollback and restore', $audit->verifyChain(1)['ok'] === true);

// ---------------------------------------------------------------- every write path is reviewed and audited
$controllers = (string) file_get_contents($root . '/app/controllers/Admin/AdminControllers.php');
foreach (['erp:roles.update', 'erp:roles.delete', 'erp:roles.bulk_delete', 'erp:users.delete', 'erp:users.bulk_delete', 'erp:companies.delete'] as $source) {
    $check("controller path {$source} is tracked", str_contains($controllers, "'{$source}'"));
}
$check('generic CRUD delete goes through an overridable performDelete hook',
    str_contains((string) file_get_contents($root . '/app/controllers/CrudController.php'), '$this->performDelete($id);'));
$check('access matrix save refuses on audit failure',
    str_contains((string) file_get_contents($root . '/app/controllers/Admin/AccountingControllers.php'), 'HisAuditFailure'));
$check('role delete purges links inside the tracked change only',
    preg_match('/purgeRoleLinks\(\[\$id\]\);\s*\$this->model->delete\(\$id\);/', $controllers) === 1
    && preg_match('/\n\s{8}\$this->purgeRoleLinks\(/', $controllers) === 0);

$reviewed = [
    'app/services/AuthorizationService.php',
    'app/Foundation/HisRoleTemplateService.php',
    'app/Foundation/HisBootstrapService.php',
    'app/Foundation/HisRoleRevocationService.php',
    'app/controllers/Admin/AdminControllers.php',
    'app/services/DedicatedCompanySeedService.php',
    'bin/ProductionResetRunner.php',
    // SQLite branch appliance seed; excludes his.* (checked in the rollout suite).
    'app/Core/BranchSeedService.php',
    // Fixed non-HIS view permission list.
    'app/services/ModuleAddonDemoPreviewService.php',
    // Global super-admin role only; super admins can never hold HIS roles.
    'bin/SuperAdminRestoreRunner.php',
];
$unreviewed = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/app', FilesystemIterator::SKIP_DOTS));
$files = iterator_to_array($it);
foreach (glob($root . '/bin/*.php') ?: [] as $f) {
    $files[] = new SplFileInfo($f);
}
foreach ($files as $file) {
    $path = $file instanceof SplFileInfo ? $file->getPathname() : (string) $file;
    if (!str_ends_with($path, '.php') || str_contains($path, '/Preview/')) {
        continue;
    }
    $rel = ltrim(substr($path, strlen($root)), '/');
    $src = (string) file_get_contents($path);
    if (preg_match('/(INSERT|DELETE|REPLACE|UPDATE)[^;\'"]{0,60}rateb_(user_roles|role_permissions)/i', $src) && !in_array($rel, $reviewed, true)
        && !str_starts_with($rel, 'bin/hybrid-phase-')) {
        $unreviewed[] = $rel;
    }
}
$check('no unreviewed code path writes ERP role links' . ($unreviewed !== [] ? ' (' . implode(', ', $unreviewed) . ')' : ''), $unreviewed === []);

HisRoleChangeAudit::useAuditFactory(null);
HisRoleChangeAudit::useActorResolver(null);
Database::clearConnectionOverride();
if (getenv('HIS_TEST_KEEP_DB') !== '1') {
    $erp = null;
    $his = null;
    foreach ([$erpDbName, $hisDbName] as $name) {
        $server->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    }
}

echo "\nHIS role audit (grant / change / revoke): {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
