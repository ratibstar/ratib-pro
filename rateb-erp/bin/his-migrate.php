<?php
declare(strict_types=1);

/**
 * Apply HIS migrations (rateb-erp/migrations-his) to the HIS database only.
 *
 * Usage:
 *   php bin/his-migrate.php --target=admin_his [--dry-run]
 *
 * --target must equal the configured HIS database name. RATEB_HIS_DB_NAME must be admin_his.
 * Connects only as RATEB_HIS_MIGRATOR_USER / RATEB_HIS_MIGRATOR_PASS from the shell environment.
 * Missing migrator credentials fail closed. There is no fallback to the HIS application account
 * or to ERP credentials.
 * ERP databases are refused. Production hosts are refused unless the operator sets
 * RATEB_HIS_MIGRATE_ALLOW_PRODUCTION=1 for that run.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

define('RATEB_ROOT', dirname(__DIR__));
require_once RATEB_ROOT . '/app/Core/Bootstrap.php';
Rateb\App\Core\Bootstrap::init(RATEB_ROOT);

use Rateb\App\His\HisDatabase;
use Rateb\App\His\HisMigrationRunner;

$options = getopt('', ['target:', 'dry-run']);
$target = trim((string) ($options['target'] ?? ''));
$dryRun = array_key_exists('dry-run', $options);

$configured = HisDatabase::databaseName();
if ($configured !== HisDatabase::REQUIRED_NAME || $target === '' || $target !== $configured) {
    fwrite(STDERR, "Refusing: --target and RATEB_HIS_DB_NAME must both be admin_his.\n");
    exit(2);
}

$env = strtolower(trim((string) (getenv('RATEB_ENV') ?: getenv('APP_ENV') ?: '')));
if ($env === 'production' && getenv('RATEB_HIS_MIGRATE_ALLOW_PRODUCTION') !== '1') {
    fwrite(STDERR, "Refusing: production environment. Set RATEB_HIS_MIGRATE_ALLOW_PRODUCTION=1 for an approved run.\n");
    exit(2);
}

try {
    $runner = new HisMigrationRunner(
        HisDatabase::migratorConnection(),
        $configured,
        HisDatabase::erpDatabaseName(),
        HisMigrationRunner::defaultDirectory()
    );
    foreach ($runner->run($dryRun) as $line) {
        echo $line . PHP_EOL;
    }
} catch (Throwable $e) {
    $code = $e->getMessage();
    fwrite(STDERR, 'HIS migration failed: ' . $code . PHP_EOL);
    $hint = match ($code) {
        'his_migrator_user_required' => 'Export RATEB_HIS_MIGRATOR_USER in this shell for the approved run. The login environment, deploy, and project .env do not supply it. Do not use the HIS application database account.',
        'his_migrator_password_required' => 'Export RATEB_HIS_MIGRATOR_PASS in this shell for the approved run. Do not write it to .env, Git, or the command line.',
        'his_migrator_matches_application_user' => 'RATEB_HIS_MIGRATOR_USER must be a separate account from RATEB_HIS_DB_USER. Do not grant migration privileges to the application account.',
        default => '',
    };
    if ($hint !== '') {
        fwrite(STDERR, $hint . PHP_EOL);
    }
    exit(1);
}
