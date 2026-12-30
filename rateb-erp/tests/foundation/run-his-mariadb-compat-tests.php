<?php
declare(strict_types=1);

/**
 * HIS rollout compatibility suite for the production database engine (MariaDB 10.11.18).
 *
 * Replays the runbook order on the target server with throwaway databases and throwaway
 * least-privilege accounts: ERP migration 299 → migrator (phase 1) → HIS migration
 * 0001 → app account (phase 2) → role templates → bootstrap → audited role changes →
 * audit verification → rollback levels R2/R3. Also checks the trigger-definer rules.
 *
 * Env: HIS_TEST_DB_HOST/PORT/USER/PASS, HIS_TEST_GRANT_ADMIN_USER/PASS (CREATE USER + GRANT
 *      OPTION + SUPER on the local test server), HIS_TEST_EXPECT_SERVER_VERSION (e.g. 10.11.18),
 *      HIS_TEST_REQUIRE_GRANTS=1 (fail instead of skip without a grantor), HIS_TEST_KEEP_DB=1.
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
$grantAdminUser = (string) (getenv('HIS_TEST_GRANT_ADMIN_USER') ?: $user);
$grantAdminPass = (string) (getenv('HIS_TEST_GRANT_ADMIN_PASS') !== false ? getenv('HIS_TEST_GRANT_ADMIN_PASS') : $password);
$expectVersion = trim((string) getenv('HIS_TEST_EXPECT_SERVER_VERSION'));
$requireGrants = getenv('HIS_TEST_REQUIRE_GRANTS') === '1';
$erpDbName = 'rateb_test_compat_erp';
$hisDbName = 'rateb_test_compat_his';

foreach (['RATEB_ENV', 'APP_ENV'] as $envKey) {
    if (strtolower((string) getenv($envKey)) === 'production') {
        fwrite(STDERR, "Refusing to run: {$envKey}=production\n");
        exit(2);
    }
}
if (!in_array($host, ['127.0.0.1', 'localhost', '::1', 'mysql', 'mariadb'], true)) {
    fwrite(STDERR, "Refusing to run against non-local host {$host}\n");
    exit(2);
}

require_once $root . '/app/Core/Bootstrap.php';
\Rateb\App\Core\Bootstrap::init($root);

use Rateb\App\Core\Database;
use Rateb\App\Foundation\HisAuditFailure;
use Rateb\App\Foundation\HisBootstrapService;
use Rateb\App\Foundation\HisRoleChangeAudit;
use Rateb\App\Foundation\HisRoleRevocationService;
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
$errorCode = static function (callable $fn): int {
    try {
        $fn();
    } catch (PDOException $e) {
        return (int) ($e->errorInfo[1] ?? 0);
    } catch (Throwable $e) {
        $prev = $e->getPrevious();

        return $prev instanceof PDOException ? (int) ($prev->errorInfo[1] ?? 0) : -1;
    }

    return 0;
};
$pdoOptions = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];
$dsn = static fn (?string $db): string => 'mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4' . ($db !== null ? ';dbname=' . $db : '');

try {
    $server = new PDO($dsn(null), $user, $password, $pdoOptions);
    $grantor = new PDO($dsn(null), $grantAdminUser, $grantAdminPass, $pdoOptions);
} catch (Throwable $e) {
    fwrite(STDERR, 'Cannot reach local test server: ' . $e->getMessage() . "\n");
    exit(1);
}

// ---------------------------------------------------------------- engine
$version = (string) $server->query('SELECT VERSION()')->fetchColumn();
echo "INFO: server version {$version}\n";
if ($expectVersion !== '') {
    $check("server is {$expectVersion}", $version === $expectVersion || str_starts_with($version, $expectVersion . '-'));
}
$isMariaDb = stripos($version, 'mariadb') !== false;
$anonymous = 0;
try {
    $anonymous = (int) $grantor->query("SELECT COUNT(*) FROM mysql.user WHERE user = ''")->fetchColumn();
} catch (Throwable) {
}
if ($anonymous > 0) {
    echo "INFO: {$anonymous} anonymous account(s) present; they shadow '%' accounts for local logins (runbook section 4)\n";
}

$suffix = bin2hex(random_bytes(3));
$appUser = 'rtest_cmp_app_' . $suffix;
$migUser = 'rtest_cmp_mig_' . $suffix;
$appPass = bin2hex(random_bytes(12));
$migPass = bin2hex(random_bytes(12));
$accountHost = '%';
$canGrant = true;
try {
    foreach ([$erpDbName, $hisDbName] as $name) {
        $grantor->exec('DROP DATABASE IF EXISTS `' . $name . '`');
        $grantor->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    }
    $grantor->exec("CREATE USER '{$appUser}'@'{$accountHost}' IDENTIFIED BY '{$appPass}'");
    $grantor->exec("CREATE USER '{$migUser}'@'{$accountHost}' IDENTIFIED BY '{$migPass}'");
} catch (Throwable $e) {
    $canGrant = false;
    $msg = 'compatibility suite needs a local grantor with CREATE USER + GRANT OPTION (' . $e->getMessage() . ')';
    if ($requireGrants) {
        $check($msg, false);
    } else {
        echo "SKIP: {$msg}\n";
    }
}

$restoreTrust = null;
$cleanup = static function () use ($grantor, $appUser, $migUser, $accountHost, $erpDbName, $hisDbName, &$restoreTrust): void {
    if ($restoreTrust !== null) {
        $grantor->exec('SET GLOBAL log_bin_trust_function_creators = ' . (int) $restoreTrust);
    }
    foreach ([$appUser, $migUser] as $account) {
        try {
            $grantor->exec("DROP USER IF EXISTS '{$account}'@'{$accountHost}'");
        } catch (Throwable) {
        }
    }
    if (getenv('HIS_TEST_KEEP_DB') !== '1') {
        foreach ([$erpDbName, $hisDbName] as $name) {
            $grantor->exec('DROP DATABASE IF EXISTS `' . $name . '`');
        }
    }
};

if ($canGrant) {
    try {
        // ------------------------------------------------------------ ERP migration 299
        Database::useConnectionOverride(['host' => $host, 'port' => $port, 'user' => $user, 'pass' => $password, 'db' => $erpDbName]);
        $erp = Database::connection();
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
INSERT INTO rateb_companies (id, name, slug, status) VALUES (1,'مستشفى تجريبي','syn-a','active'),(2,'Synthetic Clinic B','syn-b','active');
INSERT INTO rateb_branches (id, company_id, name, code) VALUES (1,1,'A Main','A1'),(2,2,'B Main','B1');
INSERT INTO rateb_users (id, company_id, name, email, is_super_admin, status) VALUES
 (1,1,'مدير النظام','a.admin@test.invalid',0,'active'),(2,1,'Tenant A staff','a.staff@test.invalid',0,'active'),
 (3,2,'Tenant B admin','b.admin@test.invalid',0,'active'),(4,NULL,'Super Admin','sa@test.invalid',1,'active');
INSERT INTO rateb_permissions (name, slug, module) VALUES ('Dashboard','dashboard.view','dashboard');
SQL);
        $seed299 = (string) file_get_contents($root . '/migrations/299_his_rbac_permissions.sql');
        $erp->exec($seed299);
        $erp->exec($seed299);
        $check('299: seeds the 14 HIS permissions and is idempotent on this engine',
            (int) $erp->query("SELECT COUNT(*) FROM rateb_permissions WHERE slug LIKE 'his.%' AND module = 'his_foundation'")->fetchColumn() === 14);
        $check('299: grants nothing', (int) $erp->query('SELECT COUNT(*) FROM rateb_role_permissions')->fetchColumn() === 0);

        // ------------------------------------------------------------ accounts: phase 1 and HIS migration
        $template = (string) file_get_contents($root . '/migrations-his/grants/his_app_append_only_grants.example.sql');
        $rendered = strtr($template, [
            '{HIS_DB}' => $hisDbName, '{HIS_APP_USER}' => $appUser, '{HIS_MIGRATOR}' => $migUser, '{HIS_APP_HOST}' => $accountHost,
        ]);
        $statements = array_values(array_filter(array_map('trim', explode(';', (string) preg_replace('/^--.*$/m', '', $rendered)))));
        $phase1 = array_values(array_filter($statements, static fn ($s) => str_contains($s, $migUser)));
        $phase2 = array_values(array_filter($statements, static fn ($s) => str_contains($s, $appUser)));
        foreach ($phase1 as $sql) {
            $grantor->exec($sql);
        }
        $check('phase-1 grant template applies on this engine', $phase1 !== []);
        $mig = new PDO($dsn($hisDbName), $migUser, $migPass, $pdoOptions);
        $runner = new HisMigrationRunner($mig, $hisDbName, $erpDbName, HisMigrationRunner::defaultDirectory());

        $logBin = (int) $grantor->query('SELECT @@GLOBAL.log_bin')->fetchColumn();
        $trust = (int) $grantor->query('SELECT @@GLOBAL.log_bin_trust_function_creators')->fetchColumn();
        if ($logBin === 1) {
            $grantor->exec('SET GLOBAL log_bin_trust_function_creators = 0');
            $restoreTrust = $trust;
            $refused = '';
            try {
                $runner->run();
            } catch (Throwable $e) {
                $refused = $e->getMessage();
            }
            $tables = (int) $grantor->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '{$hisDbName}'")->fetchColumn();
            $check('binlog on + trust off: migration refused before any DDL (no half-built schema)',
                str_starts_with($refused, 'his_migration_binlog_trigger_privilege') && $tables === 0);
            $grantor->exec('SET GLOBAL log_bin_trust_function_creators = 1');
        } else {
            echo "INFO: binary logging is off on this server; trigger-privilege preflight not exercised\n";
        }
        $migLog = $runner->run();
        $check('0001 applies as the least-privilege migrator', in_array('Applied: 0001_his_foundation_schema.php', $migLog, true));
        if ($restoreTrust !== null) {
            $grantor->exec('SET GLOBAL log_bin_trust_function_creators = ' . (int) $restoreTrust);
            $restoreTrust = null;
        }
        $check('re-running the HIS migration is a no-op', in_array('Nothing to apply.', $runner->run(), true));
        $mig = null;

        $tables = $grantor->query("SELECT TABLE_NAME, TABLE_COLLATION, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = '{$hisDbName}'")->fetchAll();
        $tableNames = array_column($tables, 'TABLE_NAME');
        sort($tableNames);
        $expectedTableNames = [
            'his_audit_chain_heads', 'his_charges', 'his_encounters', 'his_foundation_files', 'his_master_data', 'his_mrn_sequences', 'his_org_units', 'his_patients', 'his_practitioner_facilities', 'his_practitioner_units', 'his_practitioners', 'his_price_list', 'his_schema_migrations', 'his_sensitive_audit_log', 'his_service_catalog', 'his_user_unit_assignments',
        ];
        sort($expectedTableNames);
        $check('HIS migrations create the foundation tables, all InnoDB', $tableNames === $expectedTableNames
            && array_unique(array_column($tables, 'ENGINE')) === ['InnoDB']);
        $collation = array_column($tables, 'TABLE_COLLATION', 'TABLE_NAME');
        $check('0001: audit log uses binary utf8mb4 collation', ($collation['his_sensitive_audit_log'] ?? '') === 'utf8mb4_bin');
        $triggers = $grantor->query("SELECT TRIGGER_NAME, DEFINER FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = '{$hisDbName}' ORDER BY TRIGGER_NAME")->fetchAll();
        $check('0001: four append-only triggers created', array_column($triggers, 'TRIGGER_NAME') === [
            'his_audit_chain_heads_forward_only', 'his_audit_chain_heads_no_delete', 'his_sensitive_audit_no_delete', 'his_sensitive_audit_no_update',
        ]);
        $check('0001: trigger definer is the migrator account', array_unique(array_column($triggers, 'DEFINER')) === [$migUser . '@' . $accountHost]);

        // ------------------------------------------------------------ phase 2: append-only app account
        foreach ($phase2 as $sql) {
            $grantor->exec($sql);
        }
        $app = new PDO($dsn($hisDbName), $appUser, $appPass, $pdoOptions);
        $appAudit = new SensitiveAuditService($app);
        $appAudit->append(1, 1, 'his_module_view', 'his_module', 'audit', 1, 'sensitive', ['note' => 'سجل تدقيق'], '192.0.2.1', 'ua');
        $check('app account appends; Arabic payload round-trips through the hash chain', $appAudit->verifyChain(1) === ['ok' => true, 'entries' => 1, 'reason' => null]);
        $denied = static fn (string $sql): bool => in_array($errorCode(static fn () => $app->exec($sql)), [1142, 1143, 1044, 1227, 1370], true);
        $check('app account: UPDATE/DELETE/TRUNCATE on the audit log denied', $denied("UPDATE his_sensitive_audit_log SET action = 'x'")
            && $denied('DELETE FROM his_sensitive_audit_log') && $denied('TRUNCATE TABLE his_sensitive_audit_log'));
        $check('app account: cannot alter, drop or create tables', $denied('ALTER TABLE his_sensitive_audit_log ADD COLUMN x INT')
            && $denied('DROP TABLE his_sensitive_audit_log') && $denied('CREATE TABLE his_x (id INT)'));
        // With binary logging on, MariaDB checks log_bin_trust_function_creators (1419) before the
        // TRIGGER privilege (1142), so check the privilege with the setting both ways.
        $dropTrigger = static fn (): int => $errorCode(static fn () => $app->exec('DROP TRIGGER his_sensitive_audit_no_update'));
        $trustNow = (int) $grantor->query('SELECT @@GLOBAL.log_bin_trust_function_creators')->fetchColumn();
        $grantor->exec('SET GLOBAL log_bin_trust_function_creators = 1');
        $withTrust = $dropTrigger();
        $grantor->exec('SET GLOBAL log_bin_trust_function_creators = 0');
        $withoutTrust = $dropTrigger();
        $grantor->exec('SET GLOBAL log_bin_trust_function_creators = ' . $trustNow);
        $check('app account cannot drop the append-only triggers (no TRIGGER privilege)', $withTrust === 1142
            && in_array($withoutTrust, $logBin === 1 ? [1419, 1142] : [1142], true));
        $check('app account: no access to the ERP database', $denied('SELECT 1 FROM `' . $erpDbName . '`.rateb_users'));
        $check('app account: chain head rewind blocked by trigger (SIGNAL 1644)', $errorCode(static fn () => $app->exec('UPDATE his_audit_chain_heads SET last_seq = 0 WHERE company_id = 1')) === 1644);
        $check('0001: CHECK constraint enforced on this engine', $errorCode(static fn () => $app->exec(
            "INSERT INTO his_org_units (company_id, branch_id, unit_type, code) VALUES (1, 1, 'department', 'D1')"
        )) === ($isMariaDb ? 4025 : 3819));

        // ------------------------------------------------------------ templates, bootstrap and audited role changes (runbook 7-8)
        HisRoleChangeAudit::useAuditFactory(static fn (): SensitiveAuditService => $appAudit);
        HisRoleChangeAudit::useActorResolver(static fn (): ?int => 1);
        $before = (int) $app->query('SELECT COUNT(*) FROM his_sensitive_audit_log WHERE company_id = 1')->fetchColumn();
        (new HisRoleTemplateService($erp))->ensureForCompany(1);
        (new HisRoleTemplateService($erp))->ensureForCompany(2);
        $check('templates: initialisation audited through the app account',
            (int) $app->query("SELECT COUNT(*) FROM his_sensitive_audit_log WHERE company_id = 1 AND action = 'his_role_permissions_changed'")->fetchColumn() === 10);
        $bootstrap = new HisBootstrapService($erp, $appAudit);
        $result = $bootstrap->bootstrap(1, 1, 'a.admin@test.invalid', 'Compat run / CHG-0');
        $check('bootstrap works on this engine and is audited', $result['user_id'] === 1
            && (int) $app->query("SELECT COUNT(*) FROM his_sensitive_audit_log WHERE company_id = 1 AND action = 'his_bootstrap_role_assigned'")->fetchColumn() === 1);
        $authz = new AuthorizationService();
        $phys = (int) ($authz->findRoleBySlug('his-physician', 1)['id'] ?? 0);
        $authz->syncUserRoles(2, [$phys]);
        $authz->syncUserRoles(4, [$phys]);
        $check('ERP role grant and refused super-admin grant audited through the app account',
            (int) $app->query("SELECT COUNT(*) FROM his_sensitive_audit_log WHERE company_id = 1 AND action IN ('his_role_granted','his_role_grant_denied')")->fetchColumn() === 2);
        $check('audit chains verify on this engine', $appAudit->verifyChain(1)['ok'] === true && $appAudit->verifyChain(2)['ok'] === true);

        $dotenvPath = dirname($root) . '/.env';
        if (is_file($dotenvPath) && preg_match('/^\s*RATEB_HIS_DB_NAME\s*=/m', (string) file_get_contents($dotenvPath)) === 1) {
            echo "SKIP: audit-verify CLI subprocess (project .env pins RATEB_HIS_DB_NAME)\n";
        } else {
            $adminHisExists = (int) $grantor->query("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = 'admin_his'")->fetchColumn() === 1;
            if ($adminHisExists) {
                fwrite(STDERR, "Refusing audit-verify CLI check: local admin_his already exists\n");
                exit(2);
            }
            $grantor->exec('CREATE DATABASE `admin_his` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            foreach ($grantor->query("SHOW TABLES FROM `{$hisDbName}`")->fetchAll(PDO::FETCH_COLUMN) as $table) {
                $grantor->exec('CREATE TABLE `admin_his`.`' . $table . '` LIKE `' . $hisDbName . '`.`' . $table . '`');
                $grantor->exec('INSERT INTO `admin_his`.`' . $table . '` SELECT * FROM `' . $hisDbName . '`.`' . $table . '`');
            }
            $grantor->exec("GRANT SELECT ON `admin_his`.* TO '{$appUser}'@'{$accountHost}'");
            $env = array_merge(getenv(), [
                'RATEB_HIS_DB_NAME' => 'admin_his', 'RATEB_HIS_DB_HOST' => $host, 'RATEB_HIS_DB_PORT' => (string) $port,
                'RATEB_HIS_DB_USER' => $appUser, 'RATEB_HIS_DB_PASS' => $appPass,
            ]);
            $proc = proc_open([PHP_BINARY, $root . '/bin/his-audit-verify.php', '--all'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
            $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $check('audit-verify CLI runs as the app account on this engine', proc_close($proc) === 0
                && str_contains($out, 'company=1 ok=yes') && str_contains($out, 'company=2 ok=yes'));
            $grantor->exec('DROP DATABASE IF EXISTS `admin_his`');
        }

        // ------------------------------------------------------------ trigger definer rules
        $grantor->exec("ALTER USER '{$migUser}'@'{$accountHost}' ACCOUNT LOCK");
        $check('locked migrator cannot log in', $errorCode(static fn () => new PDO($dsn($hisDbName), $migUser, $migPass, $pdoOptions)) !== 0);
        $appAudit->append(1, 1, 'his_module_view', 'his_module', 'audit', 1, 'sensitive');
        $check('appends keep working with the migrator locked', $appAudit->verifyChain(1)['ok'] === true);
        $grantor->exec("REVOKE TRIGGER ON `{$hisDbName}`.* FROM '{$migUser}'@'{$accountHost}'");
        $grantor->exec('FLUSH PRIVILEGES');
        $appAudit2 = new SensitiveAuditService(new PDO($dsn($hisDbName), $appUser, $appPass, $pdoOptions));
        $failed = false;
        try {
            $appAudit2->append(1, 1, 'his_module_view', 'his_module', 'audit', 1, 'sensitive');
        } catch (HisAuditFailure $e) {
            $failed = true;
        }
        $check('revoking the migrator TRIGGER privilege makes appends fail closed (keep it; lock the account instead)', $failed);
        HisRoleChangeAudit::useAuditFactory(static fn (): SensitiveAuditService => $appAudit2);
        $blocked = false;
        try {
            $authz->syncUserRoles(2, []);
        } catch (HisAuditFailure $e) {
            $blocked = true;
        }
        $check('…and HIS role changes are refused while the audit cannot be written', $blocked
            && (int) $erp->query('SELECT COUNT(*) FROM rateb_user_roles WHERE user_id = 2 AND role_id = ' . $phys)->fetchColumn() === 1);
        $grantor->exec("GRANT TRIGGER ON `{$hisDbName}`.* TO '{$migUser}'@'{$accountHost}'");
        $grantor->exec('FLUSH PRIVILEGES');
        HisRoleChangeAudit::useAuditFactory(static fn (): SensitiveAuditService => $appAudit);

        // ------------------------------------------------------------ rollback R2 and R3 on this engine
        $erpCounts = static fn (): array => [
            (int) $erp->query('SELECT COUNT(*) FROM rateb_users')->fetchColumn(),
            (int) $erp->query('SELECT COUNT(*) FROM rateb_roles')->fetchColumn(),
            (int) $erp->query('SELECT COUNT(*) FROM rateb_role_permissions')->fetchColumn(),
            (int) $erp->query("SELECT COUNT(*) FROM rateb_permissions WHERE slug LIKE 'his.%'")->fetchColumn(),
        ];
        $hisRows = static fn (): int => (int) $app->query('SELECT COUNT(*) FROM his_sensitive_audit_log')->fetchColumn();
        $erpBefore = $erpCounts();
        $rowsBefore = $hisRows();
        $revoker = new HisRoleRevocationService($erp);
        $removed = $revoker->revoke(1, null, 'Compat run / CHG-0');
        $check('R2: HIS links revoked with audit; ERP users, roles, grants and HIS permissions kept; no audit row lost',
            count($removed) === 2 && $erpCounts() === $erpBefore && $hisRows() === $rowsBefore + 2);
        $check('R2: restore re-grants the saved links', $revoker->restore(1, $removed, 'Compat run / CHG-0') === 2);

        $grantor->exec("REVOKE INSERT ON `{$hisDbName}`.`his_sensitive_audit_log` FROM '{$appUser}'@'{$accountHost}'");
        $grantor->exec('FLUSH PRIVILEGES');
        $cut = new SensitiveAuditService(new PDO($dsn($hisDbName), $appUser, $appPass, $pdoOptions));
        HisRoleChangeAudit::useAuditFactory(static fn (): SensitiveAuditService => $cut);
        $refusedR3 = false;
        try {
            $authz->syncUserRoles(2, []);
        } catch (HisAuditFailure $e) {
            $refusedR3 = true;
        }
        $check('R3: with app grants cut, HIS role changes fail closed and audit data stays intact',
            $refusedR3 && $appAudit->verifyChain(1)['ok'] === true && $hisRows() === $rowsBefore + 4);
        $grantor->exec("GRANT INSERT ON `{$hisDbName}`.`his_sensitive_audit_log` TO '{$appUser}'@'{$accountHost}'");
        $app = null;
    } catch (Throwable $e) {
        $check('compatibility run completed without unexpected errors (' . get_class($e) . ': ' . $e->getMessage() . ')', false);
    } finally {
        HisRoleChangeAudit::useAuditFactory(null);
        HisRoleChangeAudit::useActorResolver(null);
        Database::clearConnectionOverride();
        $erp = null;
        $cleanup();
    }
}

echo "\nHIS MariaDB compatibility: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
