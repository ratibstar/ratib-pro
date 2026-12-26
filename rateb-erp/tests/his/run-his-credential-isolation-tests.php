<?php
declare(strict_types=1);

/**
 * HIS database credential isolation.
 * Local configuration checks only. Does not create accounts, grants, or migrations.
 */

$root = dirname(__DIR__, 2);
require_once $root . '/app/His/HisDatabase.php';

use Rateb\App\His\HisDatabase;

$failed = 0;
$passed = 0;
$assert = static function (bool $ok, string $label) use (&$failed, &$passed): void {
    if ($ok) {
        $passed++;
        echo "PASS  {$label}\n";
        return;
    }
    $failed++;
    echo "FAIL  {$label}\n";
};

$keys = [
    'RATEB_HIS_DB_NAME',
    'RATEB_HIS_DB_USER',
    'RATEB_HIS_DB_PASS',
    'RATEB_HIS_DB_HOST',
    'RATEB_HIS_DB_PORT',
    'RATEB_HIS_MIGRATOR_USER',
    'RATEB_HIS_MIGRATOR_PASS',
    'RATEB_DB_USER',
    'RATEB_DB_PASS',
    'RATEB_ERP_DB_USER',
    'RATEB_ERP_DB_PASS',
    'DB_USER',
    'DB_PASS',
];
$saved = [];
foreach ($keys as $key) {
    $saved[$key] = getenv($key);
}

$restore = static function () use ($saved): void {
    foreach ($saved as $key => $value) {
        if ($value === false) {
            putenv($key);
        } else {
            putenv($key . '=' . $value);
        }
    }
    HisDatabase::disconnect();
};

$throwsCode = static function (callable $fn, string $code): bool {
    try {
        $fn();
    } catch (Throwable $e) {
        return $e->getMessage() === $code;
    }

    return false;
};

$source = (string) file_get_contents($root . '/app/His/HisDatabase.php');
$assert(!str_contains($source, 'RATEB_DB_USER') && !str_contains($source, 'RATEB_ERP_DB_USER') && !str_contains($source, "envOrDefined('DB_USER')"), 'HIS credential source has no ERP username fallback');
$assert(!str_contains($source, 'RATEB_DB_PASS') && !str_contains($source, 'RATEB_ERP_DB_PASS') && !str_contains($source, "envOrDefined('DB_PASS')"), 'HIS credential source has no ERP password fallback');
$assert(!str_contains($source, 'return self::connection()'), 'migrator connection does not fall back to the HIS application connection');

putenv('RATEB_DB_USER=erp_fallback_user');
putenv('RATEB_DB_PASS=erp_fallback_secret');
putenv('RATEB_ERP_DB_USER=erp_fallback_user');
putenv('RATEB_ERP_DB_PASS=erp_fallback_secret');
putenv('DB_USER=erp_fallback_user');
putenv('DB_PASS=erp_fallback_secret');
putenv('RATEB_HIS_DB_HOST=127.0.0.1');
putenv('RATEB_HIS_DB_PORT=3306');
putenv('RATEB_HIS_DB_NAME=admin_his');
putenv('RATEB_HIS_DB_USER');
putenv('RATEB_HIS_DB_PASS=his_explicit_secret');
HisDatabase::disconnect();
$assert($throwsCode(static fn () => HisDatabase::connection(), 'his_db_user_required'), 'empty HIS username is rejected');
$probe = HisDatabase::probe();
$assert(($probe['blocked_reason'] ?? '') === 'his_db_user_required' && ($probe['connected'] ?? true) === false, 'probe rejects an empty HIS username');

putenv('RATEB_HIS_DB_USER=his_explicit_user');
putenv('RATEB_HIS_DB_PASS');
HisDatabase::disconnect();
$assert($throwsCode(static fn () => HisDatabase::connection(), 'his_db_password_required'), 'empty HIS password is rejected');

putenv('RATEB_HIS_DB_USER');
putenv('RATEB_HIS_DB_PASS');
HisDatabase::disconnect();
$assert($throwsCode(static fn () => HisDatabase::connection(), 'his_db_user_required'), 'ERP credentials are never used as a HIS fallback');

foreach (['admin_rateb-erp', 'admin_rateb', 'rateb_test_p0_his', 'admin_his_backup', ''] as $name) {
    if ($name === '') {
        putenv('RATEB_HIS_DB_NAME');
        $expected = 'his_db_name_required';
    } else {
        putenv('RATEB_HIS_DB_NAME=' . $name);
        $expected = 'his_db_name_invalid';
    }
    putenv('RATEB_HIS_DB_USER=his_explicit_user');
    putenv('RATEB_HIS_DB_PASS=his_explicit_secret');
    HisDatabase::disconnect();
    $assert($throwsCode(static fn () => HisDatabase::connection(), $expected), 'database name ' . ($name === '' ? '(empty)' : $name) . ' is rejected');
}

putenv('RATEB_HIS_DB_NAME=admin_his');
putenv('RATEB_HIS_DB_USER=his_explicit_user');
putenv('RATEB_HIS_DB_PASS=his_explicit_secret');
putenv('RATEB_HIS_MIGRATOR_USER');
putenv('RATEB_HIS_MIGRATOR_PASS=migrator_secret');
$assert($throwsCode(static fn () => HisDatabase::migratorConnection(), 'his_migrator_user_required'), 'missing migrator username does not fall back');

putenv('RATEB_HIS_MIGRATOR_USER=his_migrator_user');
putenv('RATEB_HIS_MIGRATOR_PASS');
$assert($throwsCode(static fn () => HisDatabase::migratorConnection(), 'his_migrator_password_required'), 'missing migrator password does not fall back');

putenv('RATEB_HIS_DB_USER');
putenv('RATEB_HIS_DB_PASS');
putenv('RATEB_HIS_MIGRATOR_USER');
putenv('RATEB_HIS_MIGRATOR_PASS');
$assert($throwsCode(static fn () => HisDatabase::migratorConnection(), 'his_migrator_user_required'), 'missing migrator credentials do not use ERP credentials');

putenv('RATEB_HIS_DB_USER=his_explicit_user');
putenv('RATEB_HIS_DB_PASS=his_explicit_secret');
putenv('RATEB_HIS_MIGRATOR_USER=his_explicit_user');
putenv('RATEB_HIS_MIGRATOR_PASS=migrator_secret');
$assert($throwsCode(static fn () => HisDatabase::migratorConnection(), 'his_migrator_matches_application_user'), 'migrator username cannot be the HIS application username');
$preflight = HisDatabase::migratorPreflight();
$assert(($preflight['ready'] ?? true) === false && ($preflight['blocked_reason'] ?? '') === 'his_migrator_matches_application_user', 'preflight refuses the application username as the migrator');
$assert(!str_contains(json_encode($preflight), 'his_explicit_user') && !str_contains(json_encode($preflight), 'migrator_secret'), 'preflight report contains no credential values');

putenv('RATEB_HIS_MIGRATOR_USER');
putenv('RATEB_HIS_MIGRATOR_PASS=planted_migrator_secret_value');
$missing = HisDatabase::migratorPreflight();
$assert(($missing['migrator_user_present'] ?? true) === false && ($missing['blocked_reason'] ?? '') === 'his_migrator_user_required', 'preflight reports a missing migrator username');
$assert(!str_contains(json_encode($missing), 'planted_migrator_secret_value'), 'preflight does not include a planted migrator password');

$bridge = (string) file_get_contents(dirname($root) . '/config/env/dotenv_bridge.php');
$assert(!preg_match("/'RATEB_HIS_MIGRATOR_(USER|PASS)'/", $bridge), 'dotenv allowlist does not load migrator credentials');
$databaseConfig = (string) file_get_contents($root . '/config/database.php');
$assert(str_contains($databaseConfig, "RATEB_HIS_MIGRATOR_USER") && str_contains($databaseConfig, 'Never import them from .env'), 'ERP dotenv fallback refuses migrator credentials from .env');

$errorText = '';
try {
    HisDatabase::connection();
} catch (Throwable $e) {
    $errorText = $e->getMessage();
}
$assert($errorText !== '' && !str_contains($errorText, 'erp_fallback_secret') && !str_contains(strtolower($errorText), 'dsn') && !str_contains($errorText, 'mysql:'), 'configuration errors do not expose secrets or a DSN');

$cliEnv = [
    'RATEB_HIS_DB_NAME' => 'admin_his',
    'RATEB_HIS_DB_HOST' => '127.0.0.1',
    'RATEB_HIS_DB_PORT' => '3306',
    'RATEB_HIS_DB_USER' => 'his_explicit_user',
    'RATEB_HIS_DB_PASS' => 'his_explicit_secret',
    'RATEB_ENV' => 'production',
    'APP_ENV' => 'production',
    'RATEB_HIS_MIGRATE_ALLOW_PRODUCTION' => '1',
];
$inheritedEnv = static function (array $extra) use ($cliEnv): array {
    $env = [];
    $current = getenv();
    if (is_array($current)) {
        foreach ($current as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $env[$key] = $value;
            }
        }
    }
    foreach (array_merge($cliEnv, $extra) as $key => $value) {
        $env[$key] = (string) $value;
    }
    unset($env['RATEB_HIS_MIGRATOR_USER'], $env['RATEB_HIS_MIGRATOR_PASS']);
    foreach ($extra as $key => $value) {
        $env[$key] = (string) $value;
    }

    return $env;
};
$runCli = static function (string $script, array $extra) use ($root, $inheritedEnv): array {
    $env = $inheritedEnv($extra);
    $proc = proc_open(
        [PHP_BINARY, $root . '/' . $script, '--target=admin_his', '--dry-run'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root,
        $env
    );
    $stdout = is_resource($proc) ? (string) stream_get_contents($pipes[1]) : '';
    $stderr = is_resource($proc) ? (string) stream_get_contents($pipes[2]) : '';
    $code = is_resource($proc) ? proc_close($proc) : 1;
    if (isset($pipes[1]) && is_resource($pipes[1])) {
        fclose($pipes[1]);
    }
    if (isset($pipes[2]) && is_resource($pipes[2])) {
        fclose($pipes[2]);
    }

    return [$code, $stdout . $stderr];
};

[$migrateCode, $migrateOut] = $runCli('bin/his-migrate.php', [
    'RATEB_HIS_MIGRATOR_PASS' => 'planted_migrator_secret_value',
]);
$assert($migrateCode !== 0 && str_contains($migrateOut, 'his_migrator_user_required'), 'dry-run without a migrator username fails closed');
$assert(str_contains($migrateOut, 'project .env do not supply it'), 'dry-run names the shell-only migrator requirement');
$assert(!str_contains($migrateOut, 'planted_migrator_secret_value') && !str_contains($migrateOut, 'his_explicit_secret'), 'dry-run output does not print credential values');

$preflightProc = proc_open(
    [PHP_BINARY, $root . '/bin/his-migrate-preflight.php'],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $preflightPipes,
    $root,
    $inheritedEnv(['RATEB_HIS_MIGRATOR_PASS' => 'planted_migrator_secret_value'])
);
$preflightOut = '';
$preflightCode = 1;
if (is_resource($preflightProc)) {
    $preflightOut = (string) stream_get_contents($preflightPipes[1]) . (string) stream_get_contents($preflightPipes[2]);
    fclose($preflightPipes[1]);
    fclose($preflightPipes[2]);
    $preflightCode = proc_close($preflightProc);
}
$assert($preflightCode !== 0 && str_contains($preflightOut, 'RATEB_HIS_MIGRATOR_USER present in this process: no'), 'preflight CLI reports the missing migrator username');
$assert(!str_contains($preflightOut, 'planted_migrator_secret_value') && !str_contains($preflightOut, 'his_explicit_user'), 'preflight CLI prints no credential values');

$matchScript = tempnam(sys_get_temp_dir(), 'his-match-');
file_put_contents($matchScript, <<<'PHP'
<?php
require $argv[1] . '/app/Core/Bootstrap.php';
Rateb\App\Core\Bootstrap::init($argv[1]);
$app = getenv('RATEB_HIS_DB_USER');
if (!is_string($app) || trim($app) === '') {
    fwrite(STDERR, "application username missing after bootstrap\n");
    exit(2);
}
putenv('RATEB_HIS_MIGRATOR_USER=' . trim($app));
putenv('RATEB_HIS_MIGRATOR_PASS=planted_migrator_secret_value');
try {
    Rateb\App\His\HisDatabase::migratorConnection();
    fwrite(STDERR, "migrator accepted the application username\n");
    exit(1);
} catch (Throwable $e) {
    fwrite(STDOUT, $e->getMessage());
    exit($e->getMessage() === 'his_migrator_matches_application_user' ? 0 : 1);
}
PHP);
$matchProc = proc_open(
    [PHP_BINARY, $matchScript, $root],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $matchPipes,
    $root,
    $inheritedEnv([])
);
$matchOut = '';
$matchErr = '';
$matchCode = 1;
if (is_resource($matchProc)) {
    $matchOut = trim((string) stream_get_contents($matchPipes[1]));
    $matchErr = (string) stream_get_contents($matchPipes[2]);
    fclose($matchPipes[1]);
    fclose($matchPipes[2]);
    $matchCode = proc_close($matchProc);
}
@unlink($matchScript);
$assert($matchCode === 0 && $matchOut === 'his_migrator_matches_application_user', 'runner refuses the loaded application username as the migrator');
$assert(!str_contains($matchOut . $matchErr, 'planted_migrator_secret_value'), 'application-username refusal does not print the migrator password');

$restore();

$host = (string) (getenv('HIS_TEST_DB_HOST') ?: '127.0.0.1');
$port = (string) (getenv('HIS_TEST_DB_PORT') ?: '3306');
$hisUser = (string) (getenv('HIS_TEST_DB_USER') ?: 'rateb');
$hisPass = getenv('HIS_TEST_DB_PASS');
$hisPass = $hisPass !== false ? (string) $hisPass : 'rateb';

$createdHisDb = false;
$erpTestDb = 'rateb_test_his_cred_erp';
if (!in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
    echo "SKIP  local HIS connection success check (non-local host)\n";
} else {
    $server = new PDO(
        'mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4',
        $hisUser,
        $hisPass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $hisExists = (int) $server->query("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = 'admin_his'")->fetchColumn() === 1;
    if (!$hisExists) {
        $server->exec('CREATE DATABASE `admin_his` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $createdHisDb = true;
    }

    putenv('RATEB_HIS_DB_NAME=admin_his');
    putenv('RATEB_HIS_DB_HOST=' . $host);
    putenv('RATEB_HIS_DB_PORT=' . $port);
    putenv('RATEB_HIS_DB_USER=' . $hisUser);
    putenv('RATEB_HIS_DB_PASS=' . $hisPass);
    putenv('RATEB_DB_USER=erp_fallback_user');
    putenv('RATEB_DB_PASS=erp_fallback_secret');
    HisDatabase::disconnect();
    try {
        $pdo = HisDatabase::connection();
        $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        $account = (string) $pdo->query('SELECT CURRENT_USER()')->fetchColumn();
        $assert($database === 'admin_his', 'HIS connection succeeds only against admin_his with explicit HIS credentials');
        $assert(str_starts_with($account, $hisUser . '@'), 'HIS connection uses the explicit HIS username');
    } catch (Throwable $e) {
        $assert(false, 'HIS connection succeeds only against admin_his with explicit HIS credentials');
        $assert(false, 'HIS connection uses the explicit HIS username');
    }
    HisDatabase::disconnect();
    putenv('RATEB_HIS_DB_USER');
    putenv('RATEB_HIS_DB_PASS');

    $databaseSource = (string) file_get_contents($root . '/app/Core/Database.php');
    $assert(!str_contains($databaseSource, 'RATEB_HIS_DB_USER') && !str_contains($databaseSource, 'RATEB_HIS_DB_PASS'), 'ERP database connection does not read HIS credentials');

    $server->exec('DROP DATABASE IF EXISTS `' . $erpTestDb . '`');
    $server->exec('CREATE DATABASE `' . $erpTestDb . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $erpScript = <<<'PHP'
<?php
require $argv[1] . '/app/Core/Bootstrap.php';
Rateb\App\Core\Bootstrap::init($argv[1]);
Rateb\App\Core\Database::useConnectionOverride([
    'host' => $argv[2],
    'port' => (int) $argv[3],
    'user' => $argv[4],
    'pass' => $argv[5],
    'db' => $argv[6],
]);
echo (string) Rateb\App\Core\Database::connection()->query('SELECT DATABASE()')->fetchColumn();
PHP;
    $erpFile = tempnam(sys_get_temp_dir(), 'his-erp-');
    file_put_contents($erpFile, $erpScript);
    $proc = proc_open(
        [PHP_BINARY, $erpFile, $root, $host, $port, $hisUser, $hisPass, $erpTestDb],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    $erpOut = is_resource($proc) ? trim((string) stream_get_contents($pipes[1])) : '';
    if (is_resource($proc)) {
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
    }
    @unlink($erpFile);
    $assert($erpOut === $erpTestDb, 'normal ERP database connection remains unchanged');
    $server->exec('DROP DATABASE IF EXISTS `' . $erpTestDb . '`');
    if ($createdHisDb) {
        $server->exec('DROP DATABASE IF EXISTS `admin_his`');
    }
}

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
