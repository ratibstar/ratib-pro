<?php
declare(strict_types=1);

/**
 * Apply HIS migrations (rateb-erp/migrations-his) to the HIS database only.
 *
 * Usage:
 *   php bin/his-migrate.php --target=admin_his [--dry-run]
 *
 * --target must equal the configured HIS database name (RATEB_HIS_DB_NAME, default admin_his).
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
if ($target === '' || $target !== $configured) {
    fwrite(STDERR, "Refusing: --target must equal the configured HIS database ({$configured}).\n");
    exit(2);
}

$env = strtolower(trim((string) (getenv('RATEB_ENV') ?: getenv('APP_ENV') ?: '')));
if ($env === 'production' && getenv('RATEB_HIS_MIGRATE_ALLOW_PRODUCTION') !== '1') {
    fwrite(STDERR, "Refusing: production environment. Set RATEB_HIS_MIGRATE_ALLOW_PRODUCTION=1 for an approved run.\n");
    exit(2);
}

try {
    $runner = new HisMigrationRunner(
        HisDatabase::connection(),
        $configured,
        HisDatabase::erpDatabaseName(),
        HisMigrationRunner::defaultDirectory()
    );
    foreach ($runner->run($dryRun) as $line) {
        echo $line . PHP_EOL;
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'HIS migration failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
