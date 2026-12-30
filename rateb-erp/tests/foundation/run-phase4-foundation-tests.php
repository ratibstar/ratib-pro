<?php
declare(strict_types=1);

/**
 * Phase 4 Shared Foundation (P0) suite.
 *
 * Runs only against two throwaway databases on a local MySQL/MariaDB server:
 *   HIS_TEST_ERP_DB (default rateb_test_p0_erp) — minimal ERP fixture schema
 *   HIS_TEST_HIS_DB (default rateb_test_p0_his) — HIS schema built by HisMigrationRunner
 * Both are dropped and recreated. Names must start with rateb_test_ and the host must be
 * local; anything else aborts before connecting. Production settings are never read.
 *
 * Env: HIS_TEST_DB_HOST (127.0.0.1), HIS_TEST_DB_PORT (3306), HIS_TEST_DB_USER, HIS_TEST_DB_PASS,
 *      HIS_TEST_KEEP_DB=1 keeps the databases for inspection.
 */

use Rateb\App\Foundation\ApiCredentialVerifier;
use Rateb\App\Foundation\DatabaseHisScopeSource;
use Rateb\App\Foundation\ErpRbacHisPermissionSource;
use Rateb\App\Foundation\FoundationFileService;
use Rateb\App\Foundation\HealthcareMode;
use Rateb\App\Foundation\HisAuditFailure;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisPermissionCatalog;
use Rateb\App\Foundation\HisPermissionSource;
use Rateb\App\Foundation\HisRoleChangeAudit;
use Rateb\App\Foundation\HisRoleTemplateService;
use Rateb\App\Foundation\OrganizationStructureService;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\Foundation\SharedFoundationServices;
use Rateb\App\His\HisDatabase;
use Rateb\App\His\HisMigrationRunner;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$erpRoot = dirname(__DIR__, 2);
spl_autoload_register(static function (string $class) use ($erpRoot): void {
    $prefix = 'Rateb\\App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = $erpRoot . '/app/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
require_once $erpRoot . '/app/Foundation/PostingContracts.php';

$pass = 0;
$fail = 0;
$check = static function (string $name, bool $ok) use (&$pass, &$fail): void {
    if ($ok) {
        $pass++;
        echo "PASS: {$name}\n";
    } else {
        $fail++;
        echo "FAIL: {$name}\n";
    }
};
$throws = static function (callable $fn, string $messagePrefix): bool {
    try {
        $fn();
    } catch (Throwable $e) {
        return str_starts_with($e->getMessage(), $messagePrefix);
    }

    return false;
};
$dbFails = static function (callable $fn): bool {
    try {
        $fn();
    } catch (PDOException) {
        return true;
    }

    return false;
};

// ---------------------------------------------------------------- isolation guard
$host = (string) (getenv('HIS_TEST_DB_HOST') ?: '127.0.0.1');
$port = (int) (getenv('HIS_TEST_DB_PORT') ?: 3306);
$user = (string) (getenv('HIS_TEST_DB_USER') ?: 'rateb');
$password = (string) (getenv('HIS_TEST_DB_PASS') !== false ? getenv('HIS_TEST_DB_PASS') : 'rateb');
$erpDbName = (string) (getenv('HIS_TEST_ERP_DB') ?: 'rateb_test_p0_erp');
$hisDbName = (string) (getenv('HIS_TEST_HIS_DB') ?: 'rateb_test_p0_his');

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
    if (!preg_match('/^rateb_test_[a-z0-9_]+$/', $name) || HisDatabase::isForbiddenName($name)) {
        fwrite(STDERR, "Refusing to run against non-test database {$name}\n");
        exit(2);
    }
}
if ($erpDbName === $hisDbName) {
    fwrite(STDERR, "ERP and HIS test databases must differ\n");
    exit(2);
}

$pdoOptions = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];
$connect = static function (?string $db) use ($host, $port, $user, $password, $pdoOptions): PDO {
    $dsn = 'mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4' . ($db !== null ? ';dbname=' . $db : '');

    return new PDO($dsn, $user, $password, $pdoOptions);
};

// ---------------------------------------------------------------- catalog / static checks
$check('healthcare mode defaults off', HealthcareMode::enabled() === false);
$check('catalog defines exactly 14 HIS permissions', count(HisPermissionCatalog::slugs()) === 14);
$check('every catalog slug is his.*', array_filter(HisPermissionCatalog::slugs(), static fn ($s) => !str_starts_with($s, 'his.')) === []);
$check('10 role templates are defined', count(HisPermissionCatalog::roleHooks()) === 10);
$templateSlugsValid = true;
foreach (HisPermissionCatalog::roleHooks() as $slugs) {
    foreach ($slugs as $slug) {
        $templateSlugsValid = $templateSlugsValid && HisPermissionCatalog::isHisPermission($slug);
    }
}
$check('role templates only use catalog permissions', $templateSlugsValid);
$check('role slug is tenant-neutral his- prefix', HisPermissionCatalog::roleSlug('system_administrator') === 'his-system-administrator');
$check('unknown his.* slug is not a HIS permission', HisPermissionCatalog::isHisPermission('his.unknown') === false);
$check('ERP permission is not a HIS permission', HisPermissionCatalog::isHisPermission('inventory.manage') === false);

$ctor = (new ReflectionClass(HisAuthorizationService::class))->getConstructor();
$ctorTypes = array_map(static fn (ReflectionParameter $p) => (string) $p->getType(), $ctor?->getParameters() ?? []);
$check('authorization service has no in-memory grant parameter', $ctorTypes === [
    'Rateb\\App\\Foundation\\HisPermissionSource',
    'Rateb\\App\\Foundation\\HisScopeSource',
]);
$authSource = (string) file_get_contents($erpRoot . '/app/Foundation/HisAuthorizationService.php');
$check('authorization source has no grantedSlugs bypass', !str_contains($authSource, 'grantedSlugs'));
$check('clinical access blocked while healthcare mode off', $throws(
    static fn () => (new HisAuthorizationService(
        new class implements HisPermissionSource {
            public function slugsFor(int $userId, int $companyId): array
            {
                return [];
            }
        },
        new class implements \Rateb\App\Foundation\HisScopeSource {
            public function tenantMembership(int $userId, int $companyId): bool { return false; }
            public function facilityInTenant(int $companyId, int $branchId): bool { return false; }
            public function userFacilityIds(int $userId, int $companyId): ?array { return []; }
            public function unit(int $companyId, int $unitId): ?array { return null; }
            public function userUnitIds(int $userId, int $companyId): array { return []; }
        }
    ))->assertClinicalAccessAllowed(),
    'clinical_access_blocked_healthcare_mode_off'
));

$hash = password_hash('synthetic-pass', PASSWORD_DEFAULT);
$check('API verifier accepts password column', ApiCredentialVerifier::passwordMatches(['password' => $hash], 'synthetic-pass'));
$check('API verifier accepts password_hash column', ApiCredentialVerifier::passwordMatches(['password' => '', 'password_hash' => $hash], 'synthetic-pass'));
$check('API verifier rejects wrong password', ApiCredentialVerifier::passwordMatches(['password' => $hash], 'nope') === false);
$check('healthcare token gate open when mode off', ApiCredentialVerifier::healthcareTokenAllowed(['two_factor_enabled' => 0]));
putenv('RATEB_HEALTHCARE_MODE=1');
$check('healthcare token requires 2FA when mode on', ApiCredentialVerifier::healthcareTokenAllowed(['two_factor_enabled' => 0]) === false);
$check('healthcare token allows enrolled 2FA', ApiCredentialVerifier::healthcareTokenAllowed(['two_factor_enabled' => 1]) === true);
putenv('RATEB_HEALTHCARE_MODE');

$reuse = (new SharedFoundationServices())->reusedModules();
$check('reuses ERP document service', $reuse['documents'] === 'Rateb\\App\\Services\\DocumentService');
$check('reuses ERP notification service', $reuse['notifications'] === 'Rateb\\App\\Services\\NotificationService');
$check('reuses ERP approval service', $reuse['approvals'] === 'Rateb\\App\\Services\\ApprovalService');
$check('posting contracts exist for later phases', interface_exists('Rateb\\App\\Foundation\\ChargePostingContract'));

// ERP-side migration 299 must be data only.
$erpSeedSql = (string) file_get_contents($erpRoot . '/migrations/299_his_rbac_permissions.sql');
$check('ERP migration 299 creates no tables', preg_match('/\b(CREATE|ALTER|DROP)\s+TABLE\b/i', $erpSeedSql) === 0);
$check('ERP migration 299 touches only rateb_permissions',
    preg_match_all('/\b(?:INTO|FROM|JOIN|TABLE)\s+`?([A-Za-z0-9_]+)/i', $erpSeedSql, $tables) > 0
    && array_unique($tables[1]) === ['rateb_permissions']);
$seedHasAll = true;
foreach (HisPermissionCatalog::slugs() as $slug) {
    $seedHasAll = $seedHasAll && substr_count($erpSeedSql, "'" . $slug . "'") === 1;
}
$check('ERP migration 299 seeds each of the 14 permissions once', $seedHasAll);
$check('old ERP-hosted HIS schema migration is gone', !is_file($erpRoot . '/migrations/299_his_shared_foundation.sql'));
$grantsSql = (string) preg_replace('/^--.*$/m', '', (string) file_get_contents($erpRoot . '/migrations-his/grants/his_app_append_only_grants.example.sql'));
$check('append-only grant template gives the app no UPDATE/DELETE on the audit log',
    preg_match('/GRANT[^;]*\b(UPDATE|DELETE)\b[^;]*his_sensitive_audit_log/i', $grantsSql) === 0
    && preg_match('/GRANT\s+SELECT,\s*INSERT\s+ON[^;]*his_sensitive_audit_log/i', $grantsSql) === 1);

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
$erp = $connect($erpDbName);
$his = $connect($hisDbName);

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
INSERT INTO rateb_companies VALUES (1,'Synthetic Hospital A','syn-a','active'),(2,'Synthetic Clinic B','syn-b','active'),(3,'Suspended Tenant C','syn-c','suspended');
INSERT INTO rateb_branches VALUES (1,1,'A Main','A-MAIN','active'),(2,1,'A North','A-NORTH','active'),(3,2,'B Main','B-MAIN','active'),(4,3,'C Main','C-MAIN','active'),(5,1,'A Closed','A-OLD','inactive');
INSERT INTO rateb_users VALUES
 (1,1,'Physician A','u1@test.invalid',0,'active'),
 (2,1,'No HIS role A','u2@test.invalid',0,'active'),
 (3,2,'Sysadmin B','u3@test.invalid',0,'active'),
 (4,NULL,'Super Admin','u4@test.invalid',1,'active'),
 (5,1,'Inactive A','u5@test.invalid',0,'inactive'),
 (6,3,'Suspended tenant user','u6@test.invalid',0,'active'),
 (7,1,'Branch-restricted A','u7@test.invalid',0,'active'),
 (8,1,'Dept manager A','u8@test.invalid',0,'active');
INSERT INTO rateb_user_branches VALUES (7,2);
INSERT INTO rateb_hr_departments VALUES (1,1,'Internal Medicine','IM','active'),(2,1,'Surgery','SUR','active'),(3,2,'General Practice','GP','active'),(4,1,'Closed Dept','OLD','inactive');
INSERT INTO rateb_permissions (name, slug, module) VALUES ('Inventory Manage','inventory.manage','inventory'),('Settings Manage','settings.manage','settings');
SQL);

// ---------------------------------------------------------------- RBAC seed + role templates (ERP DB)
// Template changes are audited; send them to a separate throwaway HIS database so the chain
// counts asserted below only see this suite's own entries.
$roleAuditDb = $hisDbName . '_ra';
$server->exec('DROP DATABASE IF EXISTS `' . $roleAuditDb . '`');
$server->exec('CREATE DATABASE `' . $roleAuditDb . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$roleAuditHis = $connect($roleAuditDb);
(new HisMigrationRunner($roleAuditHis, $roleAuditDb, $erpDbName, HisMigrationRunner::defaultDirectory()))->run();
HisRoleChangeAudit::useAuditFactory(static fn (): SensitiveAuditService => new SensitiveAuditService($roleAuditHis));
$templates = new HisRoleTemplateService($erp);
$check('role templates refuse to run before permissions are seeded', $throws(static fn () => $templates->ensureForCompany(1), 'his_permissions_not_seeded'));

$erp->exec($erpSeedSql);
$countHis = static fn (): int => (int) $erp->query("SELECT COUNT(*) FROM rateb_permissions WHERE slug LIKE 'his.%'")->fetchColumn();
$check('ERP migration 299 seeds 14 permissions in the ERP RBAC catalog', $countHis() === 14);
$erp->exec($erpSeedSql);
$check('ERP migration 299 is idempotent', $countHis() === 14);
$check('seeded permissions use module his_foundation',
    (int) $erp->query("SELECT COUNT(*) FROM rateb_permissions WHERE slug LIKE 'his.%' AND module = 'his_foundation'")->fetchColumn() === 14);
$check('ERP fixture permissions untouched by seed',
    (int) $erp->query("SELECT COUNT(*) FROM rateb_permissions WHERE slug NOT LIKE 'his.%'")->fetchColumn() === 2);

$first = $templates->ensureForCompany(1);
$check('role templates created for tenant 1', count($first) === 10 && array_filter($first, static fn ($r) => $r['created'] !== true) === []);
$templates->ensureForCompany(2);
$templates->ensureForCompany(3);
$check('templates are tenant-scoped roles (no global HIS roles)',
    (int) $erp->query("SELECT COUNT(*) FROM rateb_roles WHERE slug LIKE 'his-%' AND company_id IS NULL")->fetchColumn() === 0
    && (int) $erp->query("SELECT COUNT(*) FROM rateb_roles WHERE slug LIKE 'his-%'")->fetchColumn() === 30);
$roleId = static function (int $companyId, string $key) use ($erp): int {
    $stmt = $erp->prepare('SELECT id FROM rateb_roles WHERE company_id = :c AND slug = :s');
    $stmt->execute(['c' => $companyId, 's' => HisPermissionCatalog::roleSlug($key)]);

    return (int) $stmt->fetchColumn();
};
$rolePerms = static function (int $roleId) use ($erp): array {
    $stmt = $erp->prepare('SELECT p.slug FROM rateb_role_permissions rp JOIN rateb_permissions p ON p.id = rp.permission_id WHERE rp.role_id = :r ORDER BY p.slug');
    $stmt->execute(['r' => $roleId]);

    return $stmt->fetchAll(PDO::FETCH_COLUMN);
};
$allTemplatesMatch = true;
foreach (HisPermissionCatalog::roleHooks() as $key => $slugs) {
    $expected = $slugs;
    sort($expected);
    $allTemplatesMatch = $allTemplatesMatch && $rolePerms($roleId(1, $key)) === $expected && $rolePerms($roleId(2, $key)) === $expected;
}
$check('each template role holds exactly its catalog permissions', $allTemplatesMatch);

$physicianA = $roleId(1, 'physician');
$permId = static function (string $slug) use ($erp): int {
    $stmt = $erp->prepare('SELECT id FROM rateb_permissions WHERE slug = :s');
    $stmt->execute(['s' => $slug]);

    return (int) $stmt->fetchColumn();
};
$erp->prepare('INSERT INTO rateb_role_permissions VALUES (:r, :p)')->execute(['r' => $physicianA, 'p' => $permId('inventory.manage')]);
$erp->prepare('INSERT INTO rateb_role_permissions VALUES (:r, :p)')->execute(['r' => $physicianA, 'p' => $permId('his.audit.view')]);
$rolesBefore = (int) $erp->query('SELECT COUNT(*) FROM rateb_roles')->fetchColumn();
$second = $templates->ensureForCompany(1);
$check('re-running templates creates no roles', array_filter($second, static fn ($r) => $r['created'] !== false) === []
    && (int) $erp->query('SELECT COUNT(*) FROM rateb_roles')->fetchColumn() === $rolesBefore);
$physicianPerms = $rolePerms($physicianA);
$check('template sync removes extra HIS grants', !in_array('his.audit.view', $physicianPerms, true));
$check('template sync keeps non-HIS grants', in_array('inventory.manage', $physicianPerms, true));
$check('role templates reject unknown tenants', $throws(static fn () => $templates->ensureForCompany(999), 'company_not_found'));

$assign = static function (int $userId, int $roleId) use ($erp): void {
    $erp->prepare('INSERT INTO rateb_user_roles VALUES (:u, :r)')->execute(['u' => $userId, 'r' => $roleId]);
};
$assign(1, $physicianA);
$assign(1, $roleId(2, 'physician'));
$assign(3, $roleId(2, 'system_administrator'));
$assign(5, $physicianA);
$assign(6, $roleId(3, 'physician'));
$assign(7, $physicianA);
$assign(8, $roleId(1, 'department_manager'));
$erp->exec("INSERT INTO rateb_roles (company_id, name, slug, is_system) VALUES (NULL, 'Global HIS', 'global-his', 1)");
$globalRole = (int) $erp->lastInsertId();
$erp->prepare('INSERT INTO rateb_role_permissions VALUES (:r, :p)')->execute(['r' => $globalRole, 'p' => $permId('his.chart.view')]);
$assign(2, $globalRole);

// ---------------------------------------------------------------- HIS migrations (HIS DB only)
$hisDir = HisMigrationRunner::defaultDirectory();
$check('HIS migrations live outside the ERP migrations folder', realpath($hisDir) !== realpath($erpRoot . '/migrations'));
$check('runner refuses the production ERP database name',
    $throws(static fn () => (new HisMigrationRunner($his, 'admin_rateb-erp', $erpDbName, $hisDir))->assertTarget(), 'his_migration_target_forbidden'));
$check('runner refuses a target equal to the ERP database',
    $throws(static fn () => (new HisMigrationRunner($erp, $erpDbName, $erpDbName, $hisDir))->assertTarget(), 'his_migration_target_forbidden'));
$check('runner refuses a connection pointing at another database',
    $throws(static fn () => (new HisMigrationRunner($erp, $hisDbName, $erpDbName, $hisDir))->run(), 'his_migration_target_mismatch'));
$check('ERP database untouched by refused runs',
    (int) $erp->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'his\\_%'")->fetchColumn() === 0);

$his->exec('CREATE TABLE his_sensitive_audit_log (id INT PRIMARY KEY)');
$check('runner refuses a HIS database holding unmanaged tables',
    $throws(static fn () => (new HisMigrationRunner($his, $hisDbName, $erpDbName, $hisDir))->run(true), 'his_migration_target_not_empty'));
$his->exec('DROP TABLE his_sensitive_audit_log');

$runner = new HisMigrationRunner($his, $hisDbName, $erpDbName, $hisDir);
$dry = $runner->run(true);
$check('dry run lists 0001 and creates nothing', in_array('Pending: 0001_his_foundation_schema.php', $dry, true)
    && (int) $his->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchColumn() === 0);
$applied = $runner->run();
$check('runner applies 0001 to the HIS database', in_array('Applied: 0001_his_foundation_schema.php', $applied, true));
$check('runner is idempotent', in_array('Nothing to apply.', $runner->run(), true) && $runner->pending() === []);
$hisTables = $his->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
sort($hisTables);
$expectedHisTables = [
    'his_audit_chain_heads', 'his_charges', 'his_encounters', 'his_foundation_files', 'his_master_data', 'his_mrn_sequences',
    'his_org_units', 'his_patients', 'his_practitioner_facilities', 'his_practitioner_units', 'his_practitioners',
    'his_price_list', 'his_schema_migrations', 'his_sensitive_audit_log', 'his_service_catalog', 'his_user_unit_assignments',
];
sort($expectedHisTables);
$check('HIS database holds only HIS-owned tables', $hisTables === $expectedHisTables);
$check('no ERP entities duplicated in the HIS database', array_filter($hisTables, static fn ($t) => str_starts_with($t, 'rateb_')) === []);
$check('ERP database has no HIS tables after migration',
    (int) $erp->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'his\\_%'")->fetchColumn() === 0);
$crossFk = (int) $his->query(
    'SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE()
     AND REFERENCED_TABLE_NAME IS NOT NULL AND REFERENCED_TABLE_SCHEMA <> DATABASE()'
)->fetchColumn();
$check('no cross-database foreign keys', $crossFk === 0);

$tmpRoot = sys_get_temp_dir() . '/his-mig-' . bin2hex(random_bytes(4));
mkdir($tmpRoot . '/changed', 0700, true);
mkdir($tmpRoot . '/cross', 0700, true);
file_put_contents($tmpRoot . '/changed/0001_his_foundation_schema.php', file_get_contents($hisDir . '/0001_his_foundation_schema.php') . "\n// edited\n");
copy($hisDir . '/0001_his_foundation_schema.php', $tmpRoot . '/cross/0001_his_foundation_schema.php');
file_put_contents($tmpRoot . '/cross/0002_bad_reference.php', "<?php\nreturn ['description' => 'bad', 'statements' => ['CREATE TABLE his_bad (company_id INT UNSIGNED, FOREIGN KEY (company_id) REFERENCES rateb_companies(id))']];\n");
$check('edited applied migration is rejected (checksum)',
    $throws(static fn () => (new HisMigrationRunner($his, $hisDbName, $erpDbName, $tmpRoot . '/changed'))->run(), 'his_migration_checksum_mismatch'));
$check('migration referencing ERP tables is rejected',
    $throws(static fn () => (new HisMigrationRunner($his, $hisDbName, $erpDbName, $tmpRoot . '/cross'))->run(), 'his_migration_cross_database_reference'));
$check('rejected migration created nothing', !in_array('his_bad', $his->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), true));
array_map('unlink', glob($tmpRoot . '/*/*') ?: []);
@rmdir($tmpRoot . '/changed');
@rmdir($tmpRoot . '/cross');
@rmdir($tmpRoot);

$savedHisName = getenv('RATEB_HIS_DB_NAME');
putenv('RATEB_HIS_DB_NAME=admin_rateb-erp');
HisDatabase::disconnect();
$probe = HisDatabase::probe();
$check('HisDatabase refuses the ERP database name', ($probe['blocked_reason'] ?? '') === 'his_db_name_invalid' && $probe['connected'] === false);
$check('HisDatabase connection throws for the ERP name', $dbFails(static fn () => HisDatabase::connection()));
$check('audit over a forbidden HIS connection raises HisAuditFailure', $throws(static fn () => SensitiveAuditService::forHis(), 'sensitive_audit_unavailable'));
$savedHisName === false ? putenv('RATEB_HIS_DB_NAME') : putenv('RATEB_HIS_DB_NAME=' . $savedHisName);
HisDatabase::disconnect();

// ---------------------------------------------------------------- organization structure
$org = new OrganizationStructureService($erp, $his);
$check('organization reads ERP company', ($org->organization(1)['name'] ?? '') === 'Synthetic Hospital A');
$check('facilities are ERP branches of the tenant', array_map('intval', array_column($org->facilities(1), 'id')) === [1, 2, 5]);
$deptIm = $org->createDepartment(1, 1, 1, 'IM', 1);
$check('department links an ERP HR department', $deptIm > 0);
$storedName = $his->query('SELECT name, hr_department_id FROM his_org_units WHERE id = ' . $deptIm)->fetch();
$check('department name is not duplicated in HIS', $storedName['name'] === null && (int) $storedName['hr_department_id'] === 1);
$check('same HR department cannot be placed twice in one facility', $throws(static fn () => $org->createDepartment(1, 1, 1, 'IM2'), 'org_unit_duplicate'));
$check('HR department from another tenant is rejected', $throws(static fn () => $org->createDepartment(1, 1, 3, 'GPX'), 'hr_department_tenant_mismatch'));
$check('inactive HR department is rejected', $throws(static fn () => $org->createDepartment(1, 1, 4, 'OLD'), 'hr_department_tenant_mismatch'));
$check('facility from another tenant is rejected', $throws(static fn () => $org->createDepartment(1, 3, 1, 'IMX'), 'facility_tenant_mismatch'));
$check('inactive facility is rejected', $throws(static fn () => $org->createDepartment(1, 5, 1, 'IMX'), 'facility_tenant_mismatch'));
$clinicIm = $org->createLocation(1, 1, $deptIm, 'clinic', 'IM-CARD', 'Cardiology clinic', 'عيادة القلب', 1);
$check('clinic created under department', $clinicIm > 0);
$check('location parent must be in the same facility', $throws(static fn () => $org->createLocation(1, 2, $deptIm, 'ward', 'W1', 'Ward'), 'parent_unit_mismatch'));
$check('location cannot be typed as department', $throws(static fn () => $org->createLocation(1, 1, $deptIm, 'department', 'X', 'X'), 'invalid_unit_type'));
$deptSurgery = $org->createDepartment(1, 1, 2, 'SUR');
$deptImNorth = $org->createDepartment(1, 2, 1, 'IM-N');
$deptGp = $org->createDepartment(2, 3, 3, 'GP');
$units = $org->unitsForFacility(1, 1);
$imRow = array_values(array_filter($units, static fn ($u) => (int) $u['id'] === $deptIm))[0] ?? [];
$check('department display name resolves from ERP HR', ($imRow['display_name'] ?? '') === 'Internal Medicine');
$check('database CHECK rejects department without HR link', $dbFails(static fn () => $his->exec(
    "INSERT INTO his_org_units (company_id, branch_id, parent_id, unit_type, hr_department_id, code, name) VALUES (1, 1, NULL, 'department', NULL, 'BAD', 'Bad')"
)));
$org->assignUserToUnit(1, 1, $deptIm);
$org->assignUserToUnit(1, 7, $deptImNorth);
$check('cannot assign a user from another tenant', $throws(static fn () => $org->assignUserToUnit(1, 3, $deptIm), 'user_tenant_mismatch'));
$check('cannot assign a unit from another tenant', $throws(static fn () => $org->assignUserToUnit(1, 1, $deptGp), 'org_unit_tenant_mismatch'));
$check('HR department list stays on the tenant', array_map('intval', array_column($org->hrDepartments(1), 'id')) === [1, 2]);
$tenantUserIds = array_map('intval', array_column($org->tenantUsers(1), 'id'));
sort($tenantUserIds);
$check('tenant user list excludes the other tenant and super admin', $tenantUserIds === [1, 2, 7, 8]);
$org->setUnitStatus(1, $clinicIm, 'inactive');
$clinicStatus = $his->query('SELECT status FROM his_org_units WHERE id = ' . $clinicIm)->fetchColumn();
$check('facility manager can deactivate a location', $clinicStatus === 'inactive');
$check('cannot change status of another tenant unit', $throws(static fn () => $org->setUnitStatus(1, $deptGp, 'inactive'), 'org_unit_tenant_mismatch'));
$org->setUnitStatus(1, $clinicIm, 'active');
$assignments = $org->assignmentsForFacility(1, 1);
$check('facility assignments stay inside the tenant facility', $assignments !== [] && (int) $assignments[0]['branch_id'] === 1);
$platformRows = $org->platformFacilities();
$check('platform facility list reads ERP companies only', count($platformRows) >= 2 && isset($platformRows[0]['facility_count']));

// ---------------------------------------------------------------- authorization (real ERP RBAC + HIS scope)
$hisFactory = static fn (): PDO => $his;
$newAuthz = static fn (): HisAuthorizationService => new HisAuthorizationService(
    new ErpRbacHisPermissionSource($erp),
    new DatabaseHisScopeSource($erp, $hisFactory)
);
$authz = $newAuthz();
$check('physician granted chart view in own tenant', $authz->can(1, 1, 'his.chart.view'));
$check('physician lacks audit view', $authz->can(1, 1, 'his.audit.view') === false);
$check('tenant role does not leak to another tenant', $authz->can(1, 2, 'his.chart.view') === false && $authz->hasAnyHisPermission(1, 2) === false);
$check('global role grants no HIS access', $authz->hasAnyHisPermission(2, 1) === false);
$check('super admin without tenant HIS role has no HIS access', $authz->hasAnyHisPermission(4, 1) === false);
$check('inactive user has no HIS access', $authz->hasAnyHisPermission(5, 1) === false);
$check('suspended tenant has no HIS access', $authz->hasAnyHisPermission(6, 3) === false);
$check('tenant B sysadmin has foundation admin in B only', $authz->can(3, 2, 'his.foundation.admin') && $authz->can(3, 1, 'his.foundation.admin') === false);
$check('non-HIS and unknown slugs are denied', $authz->can(1, 1, 'inventory.manage') === false && $authz->can(1, 1, 'his.unknown') === false && $authz->can(1, 1, '') === false);
$check('permissions are intersected with the catalog', array_diff($authz->permissionsFor(1, 1), HisPermissionCatalog::slugs()) === []);

$check('unrestricted user reaches tenant facilities', $authz->canAccessFacility(1, 1, 1) && $authz->canAccessFacility(1, 1, 2));
$check('facility of another tenant denied', $authz->canAccessFacility(1, 1, 3) === false && $authz->canAccessFacility(1, 1, 999) === false);
$check('inactive facility denied', $authz->canAccessFacility(1, 1, 5) === false);
$check('branch-restricted user limited to assigned facility', $authz->canAccessFacility(7, 1, 2) && $authz->canAccessFacility(7, 1, 1) === false);
$check('permission check honours facility scope', $authz->can(7, 1, 'his.chart.view', 2) && $authz->can(7, 1, 'his.chart.view', 1) === false);

$check('assigned department grants unit access', $authz->canAccessUnit(1, 1, $deptIm));
$check('child location inherits department assignment', $authz->canAccessUnit(1, 1, $clinicIm));
$check('sibling department denied', $authz->canAccessUnit(1, 1, $deptSurgery) === false);
$check('same HR department in another facility denied', $authz->canAccessUnit(1, 1, $deptImNorth) === false);
$check('unit of another tenant denied', $authz->canAccessUnit(1, 1, $deptGp) === false && $authz->canAccessUnit(3, 2, $deptIm) === false);
$check('unit outside the requested facility denied', $authz->can(1, 1, 'his.chart.view', 2, $deptIm) === false);
$check('permission + facility + unit all required', $authz->can(1, 1, 'his.chart.view', 1, $clinicIm));
$check('restricted user reaches own unit in own facility', $authz->can(7, 1, 'his.chart.view', 2, $deptImNorth));
$check('role without unit assignment has no unit access', $authz->can(8, 1, 'his.audit.view') && $authz->canAccessUnit(8, 1, $deptIm) === false);

$assign(4, $roleId(1, 'department_manager'));
$authz = $newAuthz();
$check('super admin gets no HIS access even with a tenant HIS role row', $authz->can(4, 1, 'his.audit.view') === false && $authz->hasAnyHisPermission(4, 1) === false);

$brokenHis = new HisAuthorizationService(
    new ErpRbacHisPermissionSource($erp),
    new DatabaseHisScopeSource($erp, static function (): PDO {
        throw new PDOException('his down');
    })
);
$check('HIS database outage fails closed for unit scope', $brokenHis->canAccessUnit(1, 1, $deptIm) === false);
$check('HIS database outage does not grant beyond ERP RBAC', $brokenHis->can(1, 1, 'his.audit.view') === false);
$throwingSource = new HisAuthorizationService(
    new class implements HisPermissionSource {
        public function slugsFor(int $userId, int $companyId): array
        {
            throw new RuntimeException('erp down');
        }
    },
    new DatabaseHisScopeSource($erp, $hisFactory)
);
$check('permission source failure fails closed', $throwingSource->hasAnyHisPermission(1, 1) === false);

// ---------------------------------------------------------------- audit
$audit = new SensitiveAuditService($his);
$audit->append(1, 1, 'his_module_view', 'his_module', 'audit', 1, 'sensitive', ['n' => 1], '192.0.2.10', 'agent/1');
$audit->append(1, 1, 'his_module_view', 'his_module', 'audit', 2, 'internal', ['n' => 2], '2001:db8::1', 'agent/2');
$third = $audit->append(1, 8, 'sensitive_record_access', 'synthetic', 'S-3', 1, 'clinical', null, 'not-an-ip', str_repeat('x', 400));
$audit->append(2, 3, 'his_module_view', 'his_module', 'audit', 3, 'sensitive');
$check('tenant chains are independent', $third['chain_seq'] === 3 && $audit->verifyChain(2)['entries'] === 1);
$check('chain verifies after appends', $audit->verifyChain(1) === ['ok' => true, 'entries' => 3, 'reason' => null]);
$row3 = $his->query('SELECT ip_address, CHAR_LENGTH(user_agent) AS ua_len FROM his_sensitive_audit_log WHERE company_id = 1 AND chain_seq = 3')->fetch();
$check('invalid IP stored as null, user agent truncated', $row3['ip_address'] === null && (int) $row3['ua_len'] === 255);
$check('invalid sensitivity rejected', $throws(static fn () => $audit->append(1, 1, 'x', 'y', null, null, 'secret'), 'invalid_sensitivity'));

$baseEntry = [
    'company_id' => 1, 'chain_seq' => 9, 'branch_id' => 1, 'user_id' => 1, 'action' => 'a', 'resource_type' => 'r',
    'resource_id' => 'id', 'sensitivity' => 'sensitive', 'payload_json' => '{}', 'ip_address' => '192.0.2.1',
    'user_agent' => 'ua', 'prev_hash' => SensitiveAuditService::GENESIS_HASH, 'created_at' => '2026-01-01 00:00:00',
];
$baseHash = SensitiveAuditService::hashEntry($baseEntry);
$variants = [
    'company_id' => 2, 'chain_seq' => 10, 'branch_id' => 2, 'user_id' => 2, 'action' => 'b', 'resource_type' => 's',
    'resource_id' => 'id2', 'sensitivity' => 'clinical', 'payload_json' => '{"a":1}', 'ip_address' => '192.0.2.2',
    'user_agent' => 'ua2', 'prev_hash' => str_repeat('1', 64), 'created_at' => '2026-01-01 00:00:01',
];
$covered = [];
foreach ($variants as $field => $value) {
    if (SensitiveAuditService::hashEntry([$field => $value] + $baseEntry) === $baseHash) {
        $covered[] = $field;
    }
}
$check('entry hash covers every stored field (branch, sensitivity, IP, UA, ...)', $covered === []);
$check('entry hash distinguishes null from empty branch', SensitiveAuditService::hashEntry(['branch_id' => null] + $baseEntry) !== $baseHash);

$check('UPDATE on audit log is blocked by the database', $dbFails(static fn () => $his->exec("UPDATE his_sensitive_audit_log SET action = 'x' WHERE company_id = 1")));
$check('DELETE on audit log is blocked by the database', $dbFails(static fn () => $his->exec('DELETE FROM his_sensitive_audit_log WHERE company_id = 1')));
$check('DELETE on chain head is blocked', $dbFails(static fn () => $his->exec('DELETE FROM his_audit_chain_heads WHERE company_id = 1')));
$check('chain head cannot be rewound', $dbFails(static fn () => $his->exec('UPDATE his_audit_chain_heads SET last_seq = 1 WHERE company_id = 1')));
$check('TRUNCATE-free service API (no update/delete methods)', array_filter(
    get_class_methods(SensitiveAuditService::class),
    static fn ($m) => preg_match('/update|delete|remove|purge|truncate/i', $m) === 1
) === []);
$firstRow = $his->query('SELECT * FROM his_sensitive_audit_log WHERE company_id = 1 AND chain_seq = 1')->fetch();
$check('duplicate chain_seq cannot fork the chain', $dbFails(static fn () => $his->prepare(
    'INSERT INTO his_sensitive_audit_log (company_id, chain_seq, action, resource_type, sensitivity, prev_hash, entry_hash, created_at)
     VALUES (1, 2, \'fork\', \'x\', \'internal\', :p, :h, NOW())'
)->execute(['p' => str_repeat('a', 64), 'h' => str_repeat('b', 64)])));
$check('reused prev_hash cannot fork the chain', $dbFails(static fn () => $his->prepare(
    'INSERT INTO his_sensitive_audit_log (company_id, chain_seq, action, resource_type, sensitivity, prev_hash, entry_hash, created_at)
     VALUES (1, 99, \'fork\', \'x\', \'internal\', :p, :h, NOW())'
)->execute(['p' => $firstRow['prev_hash'], 'h' => str_repeat('c', 64)])));
$check('chain still verifies after rejected tampering', $audit->verifyChain(1)['ok'] === true);

$ran = false;
$failingAudit = new SensitiveAuditService($erp);
$check('audit write failure raises HisAuditFailure', $throws(static function () use ($failingAudit, &$ran): void {
    $failingAudit->guard(['company_id' => 1, 'user_id' => 1, 'action' => 'open', 'resource_type' => 'synthetic'], static function () use (&$ran): void {
        $ran = true;
    });
}, 'sensitive_audit_write_failed'));
$check('guarded operation does not run when audit fails', $ran === false);
$result = $audit->guard(['company_id' => 1, 'user_id' => 1, 'action' => 'open', 'resource_type' => 'synthetic', 'branch_id' => 1], static fn () => 'ran');
$check('guarded operation runs after audit commits', $result === 'ran' && $audit->verifyChain(1)['entries'] === 4);

$workers = 6;
$perWorker = 25;
$procs = [];
$worker = __DIR__ . '/fixtures/his-audit-append-worker.php';
for ($w = 1; $w <= $workers; $w++) {
    $cmd = [PHP_BINARY, $worker, $host, $user, $password, $hisDbName, '1', (string) $perWorker, (string) $w, (string) $port];
    $procs[] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $procPipes[] = $pipes;
}
$workerFailures = 0;
foreach ($procs as $i => $proc) {
    $out = stream_get_contents($procPipes[$i][1]) . stream_get_contents($procPipes[$i][2]);
    fclose($procPipes[$i][1]);
    fclose($procPipes[$i][2]);
    if (proc_close($proc) !== 0) {
        $workerFailures++;
        echo '  worker output: ' . trim($out) . "\n";
    }
}
$expectedEntries = 4 + $workers * $perWorker;
$verify = $audit->verifyChain(1);
$check("{$workers} concurrent writers all succeed", $workerFailures === 0);
$check('concurrent appends produce one contiguous verified chain', $verify['ok'] === true && $verify['entries'] === $expectedEntries);
$stats = $his->query('SELECT COUNT(*) AS n, COUNT(DISTINCT chain_seq) AS seqs, COUNT(DISTINCT prev_hash) AS prevs, MAX(chain_seq) AS max_seq FROM his_sensitive_audit_log WHERE company_id = 1')->fetch();
$check('no duplicate sequence or forked link under concurrency',
    (int) $stats['n'] === $expectedEntries && (int) $stats['seqs'] === $expectedEntries
    && (int) $stats['prevs'] === $expectedEntries && (int) $stats['max_seq'] === $expectedEntries);
$check('other tenant chain unaffected by concurrent load', $audit->verifyChain(2) === ['ok' => true, 'entries' => 1, 'reason' => null]);

// ---------------------------------------------------------------- file metadata (HIS DB)
$storage = sys_get_temp_dir() . '/his-files-' . bin2hex(random_bytes(4));
$files = new FoundationFileService($his, $storage);
$stored = $files->storeSynthetic(1, 'note.txt', 'synthetic', 'text/plain', 'internal', 1, 1);
$check('file metadata stored in HIS database', (int) $his->query('SELECT COUNT(*) FROM his_foundation_files WHERE id = ' . (int) $stored['id'])->fetchColumn() === 1);
$check('clinical file blocked while healthcare mode off', $throws(static fn () => $files->storeSynthetic(1, 'c.txt', 'x', 'text/plain', 'clinical'), 'clinical_file_blocked_healthcare_mode_off'));
$cleanup = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($storage, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($cleanup as $node) {
    $node->isDir() ? rmdir($node->getPathname()) : unlink($node->getPathname());
}
rmdir($storage);

// ---------------------------------------------------------------- append-only accounts from the grant template
// Uses a throwaway database and throwaway accounts with random passwords; both are dropped afterwards.
$grantAdminUser = (string) (getenv('HIS_TEST_GRANT_ADMIN_USER') ?: $user);
$grantAdminPass = (string) (getenv('HIS_TEST_GRANT_ADMIN_PASS') !== false ? getenv('HIS_TEST_GRANT_ADMIN_PASS') : $password);
$requireGrants = getenv('HIS_TEST_REQUIRE_GRANTS') === '1';
$grantDb = $hisDbName . '_grants';
$suffix = bin2hex(random_bytes(3));
$appUser = 'rtest_his_app_' . $suffix;
$migUser = 'rtest_his_mig_' . $suffix;
$appPass = bin2hex(random_bytes(12));
$migPass = bin2hex(random_bytes(12));
$grantor = null;
$restoreTrust = null;
try {
    $grantor = new PDO('mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4', $grantAdminUser, $grantAdminPass, $pdoOptions);
    $grantor->exec('DROP DATABASE IF EXISTS `' . $grantDb . '`');
    $grantor->exec('CREATE DATABASE `' . $grantDb . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $grantor->exec("CREATE USER '{$appUser}'@'%' IDENTIFIED BY '{$appPass}'");
    $grantor->exec("CREATE USER '{$migUser}'@'%' IDENTIFIED BY '{$migPass}'");
    $grantor->exec("GRANT SELECT ON `{$grantDb}`.* TO '{$migUser}'@'%'");
    $grantor->exec("REVOKE SELECT ON `{$grantDb}`.* FROM '{$migUser}'@'%'");
} catch (Throwable $e) {
    if ($grantor !== null) {
        foreach ([$appUser, $migUser] as $account) {
            try {
                $grantor->exec("DROP USER IF EXISTS '{$account}'@'%'");
            } catch (Throwable) {
            }
        }
        $grantor->exec('DROP DATABASE IF EXISTS `' . $grantDb . '`');
    }
    $grantor = null;
    if ($requireGrants) {
        $check('grant template test requires an account with CREATE USER + GRANT OPTION (' . $e->getMessage() . ')', false);
    } else {
        echo 'SKIP: grant template test (set HIS_TEST_GRANT_ADMIN_USER/PASS to a local account with GRANT OPTION): ' . $e->getMessage() . "\n";
    }
}
if ($grantor !== null) {
    $template = (string) file_get_contents($erpRoot . '/migrations-his/grants/his_app_append_only_grants.example.sql');
    $rendered = strtr($template, [
        '{HIS_DB}' => $grantDb, '{HIS_APP_USER}' => $appUser, '{HIS_MIGRATOR}' => $migUser, '{HIS_APP_HOST}' => '%',
    ]);
    $statements = array_values(array_filter(array_map('trim', explode(';', (string) preg_replace('/^--.*$/m', '', $rendered)))));
    $phase1 = array_values(array_filter($statements, static fn ($s) => str_contains($s, $migUser)));
    $phase2 = array_values(array_filter($statements, static fn ($s) => str_contains($s, $appUser)));
    $check('grant template has no credentials and no ERP or global scope',
        preg_match('/IDENTIFIED|PASSWORD|ON\s+\*\.\*|admin_rateb|WITH\s+GRANT\s+OPTION|\bALL\b/i', implode(";\n", $statements)) === 0
        && count($phase1) + count($phase2) === count($statements));

    if ((int) $grantor->query('SELECT @@log_bin')->fetchColumn() === 1
        && (int) $grantor->query('SELECT @@log_bin_trust_function_creators')->fetchColumn() === 0) {
        $grantor->exec('SET GLOBAL log_bin_trust_function_creators = 1');
        $restoreTrust = 0;
    }
    try {
        foreach ($phase1 as $sql) {
            $grantor->exec($sql);
        }
        $mig = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $grantDb . ';charset=utf8mb4', $migUser, $migPass, $pdoOptions);
        $migLog = (new HisMigrationRunner($mig, $grantDb, $erpDbName, $hisDir))->run();
        $check('migrator account applies the HIS schema', in_array('Applied: 0001_his_foundation_schema.php', $migLog, true));
        $mig = null;
        foreach ($phase2 as $sql) {
            $grantor->exec($sql);
        }
        $app = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $grantDb . ';charset=utf8mb4', $appUser, $appPass, $pdoOptions);
        $appAudit = new SensitiveAuditService($app);
        $appAudit->append(1, 1, 'his_module_view', 'his_module', 'audit', 1, 'sensitive', null, '192.0.2.1', 'ua');
        $appAudit->append(1, 1, 'his_module_view', 'his_module', 'audit', 1, 'sensitive', null, '192.0.2.1', 'ua');
        $check('app account appends and verifies the audit chain', $appAudit->verifyChain(1) === ['ok' => true, 'entries' => 2, 'reason' => null]);
        $denied = static function (string $sql) use ($app): bool {
            try {
                $app->exec($sql);
            } catch (PDOException $e) {
                return in_array((int) ($e->errorInfo[1] ?? 0), [1142, 1143, 1044, 1227, 1370], true);
            }

            return false;
        };
        $check('app account: UPDATE on audit log denied by privilege', $denied("UPDATE his_sensitive_audit_log SET action = 'x'"));
        $check('app account: DELETE on audit log denied by privilege', $denied('DELETE FROM his_sensitive_audit_log'));
        $check('app account: TRUNCATE on audit log denied', $denied('TRUNCATE TABLE his_sensitive_audit_log'));
        $check('app account: DELETE on chain head denied', $denied('DELETE FROM his_audit_chain_heads'));
        $check('app account: cannot drop the append-only triggers', $denied('DROP TRIGGER his_sensitive_audit_no_update'));
        $check('app account: cannot alter or drop the audit table', $denied('ALTER TABLE his_sensitive_audit_log ADD COLUMN x INT') && $denied('DROP TABLE his_sensitive_audit_log'));
        $check('app account: cannot create tables', $denied('CREATE TABLE his_x (id INT)'));
        $check('app account: no access to the ERP database', $denied('SELECT 1 FROM `' . $erpDbName . '`.rateb_users'));
        $check('app account: rewinding the chain head is still blocked by trigger', $dbFails(static fn () => $app->exec('UPDATE his_audit_chain_heads SET last_seq = 1 WHERE company_id = 1')));
        $check('app account: chain intact after denied attempts', $appAudit->verifyChain(1)['ok'] === true);
        $app = null;
    } finally {
        if ($restoreTrust !== null) {
            $grantor->exec('SET GLOBAL log_bin_trust_function_creators = ' . $restoreTrust);
        }
        foreach ([$appUser, $migUser] as $account) {
            $grantor->exec("DROP USER IF EXISTS '{$account}'@'%'");
        }
        $grantor->exec('DROP DATABASE IF EXISTS `' . $grantDb . '`');
    }
}

// ---------------------------------------------------------------- tamper detection (drops triggers; keep last)
foreach (['his_sensitive_audit_no_update', 'his_sensitive_audit_no_delete'] as $trigger) {
    $his->exec('DROP TRIGGER IF EXISTS ' . $trigger);
}
$tamperFields = [
    'branch_id' => '99',
    'sensitivity' => "'clinical'",
    'ip_address' => "'198.51.100.7'",
    'user_agent' => "'forged'",
    'payload_json' => "'{\"n\":9}'",
    'user_id' => '42',
];
$detected = [];
foreach ($tamperFields as $field => $sqlValue) {
    $original = $his->query("SELECT {$field} FROM his_sensitive_audit_log WHERE company_id = 1 AND chain_seq = 2")->fetchColumn();
    $his->exec("UPDATE his_sensitive_audit_log SET {$field} = {$sqlValue} WHERE company_id = 1 AND chain_seq = 2");
    $result = $audit->verifyChain(1);
    if ($result['ok'] === false && $result['reason'] === 'hash_mismatch_at_2') {
        $detected[] = $field;
    }
    $restore = $his->prepare("UPDATE his_sensitive_audit_log SET {$field} = :v WHERE company_id = 1 AND chain_seq = 2");
    $restore->execute(['v' => $original]);
}
$check('tampering with branch, sensitivity, IP, UA, payload or user is detected', $detected === array_keys($tamperFields));
$check('chain verifies again once restored', $audit->verifyChain(1)['ok'] === true);
$his->exec('DELETE FROM his_sensitive_audit_log WHERE company_id = 1 AND chain_seq = 5');
$check('deleted entry is detected as a sequence gap', $audit->verifyChain(1)['reason'] === 'sequence_gap_at_5');

if (getenv('HIS_TEST_KEEP_DB') !== '1') {
    $erp = null;
    $his = null;
    $roleAuditHis = null;
    foreach ([$erpDbName, $hisDbName, $roleAuditDb] as $name) {
        $server->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    }
}

echo "\nPhase 4 foundation (P0): {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
