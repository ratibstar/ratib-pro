<?php
declare(strict_types=1);

/**
 * Apply HIS migrations (rateb-erp/migrations-his) to the HIS database only.
 *
 * Usage:
 *   php bin/his-migrate.php --target=admin_his [--dry-run] [--only=0005_his_specialized_unit_types.php]
 *   php bin/his-migrate.php --target=admin_his --identity
 *   php bin/his-migrate.php --target=admin_his --verify --only=0005_his_specialized_unit_types.php
 *   php bin/his-migrate.php --target=admin_his --status --only=0006_his_service_catalog_price_list.php
 *   php bin/his-migrate.php --target=admin_his --status --only=0007_his_mpi_encounters.php
 *
 * --target must equal the configured HIS database name. RATEB_HIS_DB_NAME must be admin_his.
 * Connects only as RATEB_HIS_MIGRATOR_USER / RATEB_HIS_MIGRATOR_PASS from the shell environment.
 * Missing migrator credentials fail closed. There is no fallback to the HIS application account
 * or to ERP credentials.
 * ERP databases are refused. Production apply is refused unless the operator sets
 * RATEB_HIS_MIGRATE_ALLOW_PRODUCTION=1 for that run. Dry-run, identity, and verify stay read-only.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

define('RATEB_ROOT', dirname(__DIR__));
require_once RATEB_ROOT . '/app/Core/Bootstrap.php';
Rateb\App\Core\Bootstrap::init(RATEB_ROOT);

use Rateb\App\His\HisDatabase;
use Rateb\App\His\HisMigrationGuard;
use Rateb\App\His\HisMigrationRunner;

$options = getopt('', ['target:', 'dry-run', 'only:', 'identity', 'verify', 'status']);
$target = trim((string) ($options['target'] ?? ''));
$dryRun = array_key_exists('dry-run', $options);
$identityOnly = array_key_exists('identity', $options);
$verifyOnly = array_key_exists('verify', $options);
$statusOnly = array_key_exists('status', $options);
$only = trim((string) ($options['only'] ?? ''));

$configured = HisDatabase::databaseName();
if ($configured !== HisDatabase::REQUIRED_NAME || $target === '' || $target !== $configured) {
    fwrite(STDERR, "Refusing: --target and RATEB_HIS_DB_NAME must both be admin_his.\n");
    exit(2);
}
if (HisDatabase::isForbiddenName($target) || HisDatabase::isForbiddenName($configured)) {
    fwrite(STDERR, "Refusing: ERP database names are not a HIS migration target.\n");
    exit(2);
}

$readOnly = $dryRun || $identityOnly || $verifyOnly || $statusOnly;
$env = strtolower(trim((string) (getenv('RATEB_ENV') ?: getenv('APP_ENV') ?: '')));
if (!$readOnly && $env === 'production' && getenv('RATEB_HIS_MIGRATE_ALLOW_PRODUCTION') !== '1') {
    fwrite(STDERR, "Refusing: production environment. Set RATEB_HIS_MIGRATE_ALLOW_PRODUCTION=1 for an approved run.\n");
    exit(2);
}
if ($verifyOnly && $only === '') {
    fwrite(STDERR, "Refusing: --verify requires --only with the selected HIS migration.\n");
    exit(2);
}
if ($statusOnly && $only === '') {
    fwrite(STDERR, "Refusing: --status requires --only with the selected HIS migration.\n");
    exit(2);
}

try {
    $pdo = HisDatabase::migratorConnection();
    foreach (HisMigrationGuard::inspect($pdo) as $line) {
        echo $line . PHP_EOL;
    }
    if ($identityOnly) {
        echo "HIS migrator identity check: ready\n";
        exit(0);
    }

    $runner = new HisMigrationRunner(
        $pdo,
        $configured,
        HisDatabase::erpDatabaseName(),
        HisMigrationRunner::defaultDirectory()
    );
    if ($verifyOnly) {
        foreach ($runner->verifyApplied($only) as $line) {
            echo $line . PHP_EOL;
        }
        echo "HIS migration verification: ready\n";
        exit(0);
    }
    if ($statusOnly) {
        $state = $runner->selectionState($only);
        echo 'HIS migration status: ' . $state . PHP_EOL;
        exit(0);
    }
    foreach ($runner->run($dryRun, $only !== '' ? $only : null) as $line) {
        echo $line . PHP_EOL;
    }
} catch (Throwable $e) {
    $code = $e->getMessage();
    fwrite(STDERR, 'HIS migration failed: ' . $code . PHP_EOL);
    $hint = match ($code) {
        'his_migrator_user_required' => 'Export RATEB_HIS_MIGRATOR_USER in this shell for the approved run. The login environment, deploy, and project .env do not supply it. Do not use the HIS application database account.',
        'his_migrator_password_required' => 'Export RATEB_HIS_MIGRATOR_PASS in this shell for the approved run. Do not write it to .env, Git, or the command line.',
        'his_migrator_matches_application_user' => 'RATEB_HIS_MIGRATOR_USER must be a separate account from RATEB_HIS_DB_USER. Do not grant migration privileges to the application account.',
        'his_migrator_identity_mismatch', 'his_migrator_identity_rejected' => 'Connect only as admin_rateb_his_mig. Do not use root, a DBA account, or the HIS application account.',
        default => '',
    };
    if ($hint !== '') {
        fwrite(STDERR, $hint . PHP_EOL);
    }
    exit(1);
}
