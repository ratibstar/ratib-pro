<?php
declare(strict_types=1);

/**
 * Disposable-database checks for HIS practitioner migrations 0003 and 0004.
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
$check('dry run lists practitioner unit migration 0004 and creates nothing', in_array('Pending: 0004_his_practitioner_units.php', $dry, true)
    && (int) $his->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchColumn() === 0);

$applied = $runner->run();
$check('supported runner applies 0001, 0002, and 0003 on a fresh database', in_array('Applied: 0001_his_foundation_schema.php', $applied, true)
    && in_array('Applied: 0002_his_master_data.php', $applied, true)
    && in_array('Applied: 0003_his_practitioners.php', $applied, true));
$applied0003 = array_search('Applied: 0003_his_practitioners.php', $applied, true);
$applied0004 = array_search('Applied: 0004_his_practitioner_units.php', $applied, true);
$check('supported runner applies 0004 after 0003', is_int($applied0003) && is_int($applied0004) && $applied0004 > $applied0003);
$tables = $his->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) ?: [];
$check('0003 creates practitioner profiles and facility assignments', in_array('his_practitioners', $tables, true) && in_array('his_practitioner_facilities', $tables, true));
$check('0004 creates practitioner unit assignments', in_array('his_practitioner_units', $tables, true));
$ledger = $his->query("SELECT version FROM his_schema_migrations WHERE version = '0003_his_practitioners.php'")->fetchColumn();
$check('0003 is recorded once in the HIS migration ledger', $ledger === '0003_his_practitioners.php'
    && (int) $his->query("SELECT COUNT(*) FROM his_schema_migrations WHERE version = '0003_his_practitioners.php'")->fetchColumn() === 1);
$check('0004 is recorded once in the HIS migration ledger', (string) $his->query("SELECT version FROM his_schema_migrations WHERE version = '0004_his_practitioner_units.php'")->fetchColumn() === '0004_his_practitioner_units.php'
    && (int) $his->query("SELECT COUNT(*) FROM his_schema_migrations WHERE version = '0004_his_practitioner_units.php'")->fetchColumn() === 1);

$columns = $his->query(
    "SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
     FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'his_practitioner_units'
     ORDER BY ORDINAL_POSITION"
)->fetchAll(PDO::FETCH_ASSOC) ?: [];
$columnMap = [];
foreach ($columns as $column) {
    $columnMap[(string) $column['COLUMN_NAME']] = $column;
}
$expectedColumns = ['practitioner_id', 'company_id', 'branch_id', 'org_unit_id', 'created_at'];
$check('his_practitioner_units has the expected columns', array_keys($columnMap) === $expectedColumns
    && str_contains(strtolower((string) ($columnMap['practitioner_id']['COLUMN_TYPE'] ?? '')), 'int')
    && str_contains(strtolower((string) ($columnMap['practitioner_id']['COLUMN_TYPE'] ?? '')), 'unsigned')
    && str_contains(strtolower((string) ($columnMap['company_id']['COLUMN_TYPE'] ?? '')), 'unsigned')
    && str_contains(strtolower((string) ($columnMap['branch_id']['COLUMN_TYPE'] ?? '')), 'unsigned')
    && str_contains(strtolower((string) ($columnMap['org_unit_id']['COLUMN_TYPE'] ?? '')), 'unsigned')
    && strtolower((string) ($columnMap['created_at']['COLUMN_TYPE'] ?? '')) === 'datetime'
    && ($columnMap['practitioner_id']['IS_NULLABLE'] ?? '') === 'NO'
    && ($columnMap['company_id']['IS_NULLABLE'] ?? '') === 'NO'
    && ($columnMap['branch_id']['IS_NULLABLE'] ?? '') === 'NO'
    && ($columnMap['org_unit_id']['IS_NULLABLE'] ?? '') === 'NO'
    && ($columnMap['created_at']['IS_NULLABLE'] ?? '') === 'NO'
    && str_contains(strtoupper((string) ($columnMap['created_at']['COLUMN_DEFAULT'] ?? '')), 'CURRENT_TIMESTAMP'));

$indexRows = $his->query(
    "SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME
     FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'his_practitioner_units'
     ORDER BY INDEX_NAME, SEQ_IN_INDEX"
)->fetchAll(PDO::FETCH_ASSOC) ?: [];
$indexes = [];
foreach ($indexRows as $indexRow) {
    $indexes[(string) $indexRow['INDEX_NAME']][] = (string) $indexRow['COLUMN_NAME'];
}
$check('his_practitioner_units primary key is practitioner_id and org_unit_id', ($indexes['PRIMARY'] ?? null) === ['practitioner_id', 'org_unit_id']);
$check('his_practitioner_units has the company, facility, and unit index', ($indexes['idx_his_practitioner_unit'] ?? null) === ['company_id', 'branch_id', 'org_unit_id']);
$indexNames = array_keys($indexes);
sort($indexNames);
$allowedIndexNames = ['PRIMARY', 'fk_his_practitioner_unit_org', 'idx_his_practitioner_unit'];
sort($allowedIndexNames);
$unexpectedIndexes = array_values(array_diff($indexNames, $allowedIndexNames));
$check('his_practitioner_units index set includes the primary key and named index', in_array('PRIMARY', $indexNames, true)
    && in_array('idx_his_practitioner_unit', $indexNames, true)
    && $unexpectedIndexes === []
    && (!isset($indexes['fk_his_practitioner_unit_org']) || $indexes['fk_his_practitioner_unit_org'] === ['org_unit_id']));

$foreignKeys = $his->query(
    "SELECT CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
     FROM information_schema.KEY_COLUMN_USAGE
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'his_practitioner_units' AND REFERENCED_TABLE_NAME IS NOT NULL
     ORDER BY CONSTRAINT_NAME, ORDINAL_POSITION"
)->fetchAll(PDO::FETCH_ASSOC) ?: [];
$fkMap = [];
foreach ($foreignKeys as $foreignKey) {
    $fkMap[(string) $foreignKey['CONSTRAINT_NAME']] = $foreignKey;
}
$deleteRules = $his->query(
    "SELECT CONSTRAINT_NAME, DELETE_RULE
     FROM information_schema.REFERENTIAL_CONSTRAINTS
     WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'his_practitioner_units'"
)->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
$check('his_practitioner_units references the practitioner profile with cascade delete', ($fkMap['fk_his_practitioner_unit_profile']['COLUMN_NAME'] ?? '') === 'practitioner_id'
    && ($fkMap['fk_his_practitioner_unit_profile']['REFERENCED_TABLE_NAME'] ?? '') === 'his_practitioners'
    && ($fkMap['fk_his_practitioner_unit_profile']['REFERENCED_COLUMN_NAME'] ?? '') === 'id'
    && strtoupper((string) ($deleteRules['fk_his_practitioner_unit_profile'] ?? '')) === 'CASCADE');
$check('his_practitioner_units references the facility unit and restricts delete', ($fkMap['fk_his_practitioner_unit_org']['COLUMN_NAME'] ?? '') === 'org_unit_id'
    && ($fkMap['fk_his_practitioner_unit_org']['REFERENCED_TABLE_NAME'] ?? '') === 'his_org_units'
    && ($fkMap['fk_his_practitioner_unit_org']['REFERENCED_COLUMN_NAME'] ?? '') === 'id'
    && strtoupper((string) ($deleteRules['fk_his_practitioner_unit_org'] ?? '')) === 'RESTRICT');
$fkNames = array_keys($fkMap);
sort($fkNames);
$check('his_practitioner_units has only the expected foreign keys', $fkNames === ['fk_his_practitioner_unit_org', 'fk_his_practitioner_unit_profile']);

$repeat = $runner->run();
$check('repeat execution of the supported runner is a no-op', in_array('Nothing to apply.', $repeat, true) && $runner->pending() === []);
$check('repeat execution does not duplicate the 0003 ledger row', (int) $his->query("SELECT COUNT(*) FROM his_schema_migrations WHERE version = '0003_his_practitioners.php'")->fetchColumn() === 1);
$check('repeat execution does not duplicate the 0004 ledger row', (int) $his->query("SELECT COUNT(*) FROM his_schema_migrations WHERE version = '0004_his_practitioner_units.php'")->fetchColumn() === 1);
$check('repeat execution leaves 0003 and 0004 unapplied again', !in_array('Applied: 0003_his_practitioners.php', $repeat, true)
    && !in_array('Applied: 0004_his_practitioner_units.php', $repeat, true));

$check('HIS migration runner does not expose a rollback or down command', !method_exists($runner, 'rollback') && !method_exists($runner, 'down'));
$source = (string) file_get_contents($root . '/migrations-his/0003_his_practitioners.php');
$unitSource = (string) file_get_contents($root . '/migrations-his/0004_his_practitioner_units.php');
$check('0003 stores no national id, salary, password, or token', !preg_match('/national_id|salary|password|token/i', $source));
$check('0004 stores no national id, salary, password, or token', !preg_match('/national_id|salary|password|token/i', $unitSource));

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
