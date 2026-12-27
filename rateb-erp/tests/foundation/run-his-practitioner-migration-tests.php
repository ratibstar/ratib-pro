<?php
declare(strict_types=1);

/**
 * Disposable-database checks for HIS practitioner migration 0003.
 * Uses HisMigrationRunner only. Refuses production and non-test database names.
 * The runner has no down migration; repeat execution must be a no-op.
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
$erpDb = 'rateb_test_pract_mig_erp';
$hisDb = 'rateb_test_pract_mig_his';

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

$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$admin = new PDO('mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4', $user, $password, $options);
foreach ([$erpDb, $hisDb] as $name) {
    $admin->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    $admin->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}
$his = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $hisDb . ';charset=utf8mb4', $user, $password, $options);

$runner = new HisMigrationRunner($his, $hisDb, $erpDb, $root . '/migrations-his');
$check('fresh disposable HIS database has no tables', (int) $his->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchColumn() === 0);
$dry = $runner->run(true);
$check('dry run lists practitioner migration 0003 and creates nothing', in_array('Pending: 0003_his_practitioners.php', $dry, true)
    && (int) $his->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchColumn() === 0);

$applied = $runner->run();
$check('supported runner applies 0001, 0002, and 0003 on a fresh database', in_array('Applied: 0001_his_foundation_schema.php', $applied, true)
    && in_array('Applied: 0002_his_master_data.php', $applied, true)
    && in_array('Applied: 0003_his_practitioners.php', $applied, true));
$tables = $his->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) ?: [];
$check('0003 creates practitioner profiles and facility assignments', in_array('his_practitioners', $tables, true) && in_array('his_practitioner_facilities', $tables, true));
$ledger = $his->query("SELECT version FROM his_schema_migrations WHERE version = '0003_his_practitioners.php'")->fetchColumn();
$check('0003 is recorded once in the HIS migration ledger', $ledger === '0003_his_practitioners.php');

$repeat = $runner->run();
$check('repeat execution of the supported runner is a no-op', in_array('Nothing to apply.', $repeat, true) && $runner->pending() === []);
$check('repeat execution does not duplicate the 0003 ledger row', (int) $his->query("SELECT COUNT(*) FROM his_schema_migrations WHERE version = '0003_his_practitioners.php'")->fetchColumn() === 1);

$check('HIS migration runner does not expose a rollback or down command', !method_exists($runner, 'rollback') && !method_exists($runner, 'down'));
$source = (string) file_get_contents($root . '/migrations-his/0003_his_practitioners.php');
$check('0003 stores no national id, salary, password, or token', !preg_match('/national_id|salary|password|token/i', $source));

$refused = '';
try {
    (new HisMigrationRunner($his, 'admin_rateb-erp', $erpDb, $root . '/migrations-his'))->run(true);
} catch (Throwable $e) {
    $refused = $e->getMessage();
}
$check('runner refuses the ERP database name', $refused === 'his_migration_target_forbidden');

$migrate = (string) file_get_contents($root . '/bin/his-migrate.php');
$check('supported CLI runner refuses production unless separately approved', str_contains($migrate, 'RATEB_HIS_MIGRATE_ALLOW_PRODUCTION') && str_contains($migrate, 'production environment'));

if (getenv('HIS_TEST_KEEP_DB') !== '1') {
    $admin->exec('DROP DATABASE IF EXISTS `' . $erpDb . '`');
    $admin->exec('DROP DATABASE IF EXISTS `' . $hisDb . '`');
}
echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
