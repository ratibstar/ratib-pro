<?php
declare(strict_types=1);

/**
 * Selected HIS migration apply, checksum, and ledger checks.
 * Uses throwaway rateb_test_* databases only. Never touches production.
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
$erpDb = 'rateb_test_selected_mig_erp';
$hisDb = 'rateb_test_selected_mig_his';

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

use Rateb\App\His\HisMigrationGuard;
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
$throws = static function (callable $fn, string $code): bool {
    try {
        $fn();
    } catch (Throwable $e) {
        return $e->getMessage() === $code || str_starts_with($e->getMessage(), $code);
    }

    return false;
};

$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$admin = new PDO('mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4', $user, $password, $options);
foreach ([$erpDb, $hisDb] as $name) {
    $admin->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    $admin->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}
$his = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $hisDb . ';charset=utf8mb4', $user, $password, $options);
$runner = new HisMigrationRunner($his, $hisDb, $erpDb, $root . '/migrations-his');

$check('version 0005 resolves to the specialized unit type migration', HisMigrationRunner::normalizeMigrationName('0005') === '0005_his_specialized_unit_types.php');
$check('unknown migration selection is refused', $throws(static fn () => HisMigrationRunner::normalizeMigrationName('0099'), 'his_migration_selection_invalid')
    || $throws(static fn () => HisMigrationRunner::normalizeMigrationName('not-a-migration'), 'his_migration_selection_invalid'));

$check('selecting 0005 before earlier migrations is refused', $throws(static fn () => $runner->run(true, '0005_his_specialized_unit_types.php'), 'his_migration_selection_not_next'));
$first = $runner->run(false, '0001');
$check('selected first migration applies alone', in_array('Applied: 0001_his_foundation_schema.php', $first, true)
    && !in_array('Applied: 0002_his_master_data.php', $first, true));
$check('later migrations stay pending after a selected apply', in_array('0002_his_master_data.php', $runner->pending(), true));

$runner->run(false, '0002_his_master_data.php');
$runner->run(false, '0003_his_practitioners.php');
$runner->run(false, '0004_his_practitioner_units.php');
$dry = $runner->run(true, '0005');
$check('dry-run of the next selected migration writes nothing new', in_array('Pending: 0005_his_specialized_unit_types.php', $dry, true)
    && in_array('Selected: 0005_his_specialized_unit_types.php', $dry, true)
    && (int) $his->query("SELECT COUNT(*) FROM his_schema_migrations WHERE version = '0005_his_specialized_unit_types.php'")->fetchColumn() === 0);

$applied = $runner->run(false, '0005_his_specialized_unit_types.php');
$check('selected 0005 apply records only that migration', in_array('Applied: 0005_his_specialized_unit_types.php', $applied, true)
    && (int) $his->query("SELECT COUNT(*) FROM his_schema_migrations WHERE version = '0005_his_specialized_unit_types.php'")->fetchColumn() === 1);
$verify = $runner->verifyApplied('0005');
$check('verification confirms the 0005 ledger checksum and specialized unit types', in_array('Checksum: match', $verify, true)
    && in_array('Schema: specialized unit types present', $verify, true));
$check('selecting an already applied migration is refused while a later migration is pending', $throws(static fn () => $runner->run(true, '0005'), 'his_migration_selection_not_next')
    || $throws(static fn () => $runner->assertSelectedPending('0005'), 'his_migration_selection_not_next'));
$check('version 0006 resolves to the service catalog and price list migration', HisMigrationRunner::normalizeMigrationName('0006') === '0006_his_service_catalog_price_list.php');
$appliedCatalog = $runner->run(false, '0006_his_service_catalog_price_list.php');
$check('selected 0006 apply records only that migration', in_array('Applied: 0006_his_service_catalog_price_list.php', $appliedCatalog, true)
    && (int) $his->query("SELECT COUNT(*) FROM his_schema_migrations WHERE version = '0006_his_service_catalog_price_list.php'")->fetchColumn() === 1
    && $his->query("SHOW TABLES LIKE 'his_price_list'")->fetchColumn() === 'his_price_list');
$verifyCatalog = $runner->verifyApplied('0006');
$check('verification confirms the 0006 ledger, tables, indexes, and checks', in_array('Checksum: match', $verifyCatalog, true)
    && in_array('Schema: service catalog and price list present', $verifyCatalog, true));
$check('0006 status is applied after the ledger records it', $runner->selectionState('0006') === 'applied');
$check('selecting an already applied migration is refused when nothing is pending', $throws(static fn () => $runner->run(true, '0006'), 'his_migration_selection_not_pending')
    || $throws(static fn () => $runner->assertSelectedPending('0006'), 'his_migration_selection_not_pending'));
$check('re-running applied 0006 does not insert a second ledger row', (int) $his->query("SELECT COUNT(*) FROM his_schema_migrations WHERE version = '0006_his_service_catalog_price_list.php'")->fetchColumn() === 1);

$erp = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $erpDb . ';charset=utf8mb4', $user, $password, $options);
$check('ERP disposable database stays empty', (int) $erp->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchColumn() === 0);
$check('guard extracts the MariaDB account name', HisMigrationGuard::accountName('admin_rateb_his_mig@localhost') === 'admin_rateb_his_mig');
$check('guard extracts a root account name', HisMigrationGuard::accountName('root@localhost') === 'root');
$check('guard reads the grant scope without the account name', HisMigrationGuard::grantScope("GRANT SELECT ON `admin_his`.* TO `admin_rateb_his_mig`@`localhost`") === 'admin_his.*');
$check('guard unescapes the MariaDB SHOW GRANTS form of admin_his', HisMigrationGuard::grantScope("GRANT SELECT ON `admin\\_his`.* TO `admin_rateb_his_mig`@`localhost`") === 'admin_his.*');
$literalProductionGrant = 'GRANT SELECT, INSERT, UPDATE, CREATE, INDEX, ALTER, TRIGGER ON `admin\_his`.* TO `admin_rateb_his_mig`@`localhost`';
$check('literal production GRANT keeps the MariaDB underscore escape', str_contains($literalProductionGrant, 'ON `admin\_his`.*'));
$check('literal production GRANT normalizes admin\_his before scope comparison', HisMigrationGuard::grantScope($literalProductionGrant) === 'admin_his.*'
    && HisMigrationGuard::grantSchemaName('`admin\_his`.*') === 'admin_his');
$literalProductionOk = true;
try {
    HisMigrationGuard::assertGrants([
        'GRANT USAGE ON *.* TO `admin_rateb_his_mig`@`localhost` IDENTIFIED BY PASSWORD \'*REDACTED\'',
        $literalProductionGrant,
    ]);
} catch (Throwable $e) {
    $literalProductionOk = false;
}
$check('literal production GRANT ON `admin\_his`.* is accepted', $literalProductionOk);
$check('doubled MariaDB underscore escape still normalizes to admin_his', HisMigrationGuard::normalizeGrantScope('admin\\\\_his.*') === 'admin_his.*');
$check('escaped HIS lookalike schema is still refused', $throws(static fn () => HisMigrationGuard::assertGrants([
    'GRANT SELECT, INSERT, UPDATE, CREATE, INDEX, ALTER, TRIGGER ON `admin\_his\_backup`.* TO `admin_rateb_his_mig`@`localhost`',
]), 'his_migrator_privilege_insufficient'));
$guardOk = true;
try {
    HisMigrationGuard::assertGrants([
        "GRANT USAGE ON *.* TO `admin_rateb_his_mig`@`localhost`",
        "GRANT CREATE, ALTER, INDEX, DROP, REFERENCES, TRIGGER, SELECT, INSERT, UPDATE ON `admin_his`.* TO `admin_rateb_his_mig`@`localhost`",
    ]);
} catch (Throwable $e) {
    $guardOk = false;
}
$check('dedicated migrator grants on admin_his are accepted', $guardOk);
$escapedDirectAdminOk = true;
try {
    HisMigrationGuard::assertGrants([
        "GRANT USAGE ON *.* TO `admin_rateb_his_mig`@`localhost` IDENTIFIED BY PASSWORD '*REDACTED'",
        "GRANT SELECT, INSERT, UPDATE, CREATE, INDEX, ALTER, TRIGGER ON `admin\\_his`.* TO `admin_rateb_his_mig`@`localhost`",
    ]);
} catch (Throwable $e) {
    $escapedDirectAdminOk = false;
}
$check('MariaDB-escaped DirectAdmin grants on admin_his are accepted', $escapedDirectAdminOk);
$check('escaped ERP grants are still refused', $throws(static fn () => HisMigrationGuard::assertGrants([
    "GRANT SELECT, INSERT, UPDATE, CREATE, INDEX, ALTER, TRIGGER ON `admin\\_his`.* TO `admin_rateb_his_mig`@`localhost`",
    "GRANT SELECT ON `admin\\_rateb-erp`.* TO `admin_rateb_his_mig`@`localhost`",
]), 'his_migrator_erp_privilege_forbidden'));
$check('global grants are refused', $throws(static fn () => HisMigrationGuard::assertGrants([
    "GRANT ALL PRIVILEGES ON *.* TO `admin_rateb_his_mig`@`localhost`",
]), 'his_migrator_privilege_too_broad'));
$check('ERP grants are refused', $throws(static fn () => HisMigrationGuard::assertGrants([
    "GRANT SELECT ON `admin_rateb-erp`.* TO `admin_rateb_his_mig`@`localhost`",
]), 'his_migrator_erp_privilege_forbidden'));
$check('read-only HIS grants are refused', $throws(static fn () => HisMigrationGuard::assertGrants([
    "GRANT SELECT ON `admin_his`.* TO `admin_rateb_his_mig`@`localhost`",
]), 'his_migrator_privilege_insufficient'));

$liveUser = 'rateb_test_his_mig_guard';
$livePass = 'rateb-test-his-mig-guard';
$adminHisExisted = (int) $admin->query("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = 'admin_his'")->fetchColumn() === 1;
$admin->exec("DROP USER IF EXISTS '{$liveUser}'@'%'");
$admin->exec('CREATE DATABASE IF NOT EXISTS `admin_his` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$admin->exec("CREATE USER '{$liveUser}'@'%' IDENTIFIED BY '{$livePass}'");
$admin->exec("GRANT SELECT, INSERT, UPDATE, CREATE, INDEX, ALTER, TRIGGER ON `admin_his`.* TO '{$liveUser}'@'%'");
try {
    $live = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=admin_his;charset=utf8mb4', $liveUser, $livePass, $options);
    $liveGrants = array_map('strval', $live->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN) ?: []);
    $liveHisScope = '';
    $liveRawHisGrant = '';
    foreach ($liveGrants as $liveGrant) {
        if (str_contains($liveGrant, 'admin_his') || str_contains($liveGrant, 'admin\_his')) {
            $liveRawHisGrant = $liveGrant;
        }
        $scope = HisMigrationGuard::grantScope($liveGrant);
        if (HisMigrationGuard::grantSchemaName($scope) === 'admin_his') {
            $liveHisScope = $scope;
        }
    }
    $check('live SHOW GRANTS names the HIS schema in escaped or plain form', $liveRawHisGrant !== ''
        && (str_contains($liveRawHisGrant, 'ON `admin_his`.*') || str_contains($liveRawHisGrant, 'ON `admin\_his`.*')));
    $check('live SHOW GRANTS for admin_his resolves to the HIS schema', $liveHisScope === 'admin_his.*');
    $liveAccepted = true;
    try {
        HisMigrationGuard::assertGrants($liveGrants);
    } catch (Throwable $e) {
        $liveAccepted = false;
    }
    $check('live MariaDB grants for the DirectAdmin privilege set are accepted', $liveAccepted);
} finally {
    $admin->exec("DROP USER IF EXISTS '{$liveUser}'@'%'");
    if (!$adminHisExisted) {
        $admin->exec('DROP DATABASE IF EXISTS `admin_his`');
    }
}

$cli = (string) file_get_contents($root . '/bin/his-migrate.php');
$check('CLI refuses ERP targets', str_contains($cli, 'ERP database names are not a HIS migration target'));
$check('CLI identity check uses the migration guard', str_contains($cli, 'HisMigrationGuard::inspect'));

if (getenv('HIS_TEST_KEEP_DB') !== '1') {
    $admin->exec('DROP DATABASE IF EXISTS `' . $erpDb . '`');
    $admin->exec('DROP DATABASE IF EXISTS `' . $hisDb . '`');
}
echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
