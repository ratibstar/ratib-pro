<?php
declare(strict_types=1);

/**
 * Read-only HIS migrator credential preflight.
 *
 * Reports whether the current process can supply migrator credentials.
 * Prints presence only. Never prints usernames, passwords, or connection strings.
 * Does not connect to MySQL, create accounts, or run migrations.
 *
 * Usage:
 *   php bin/his-migrate-preflight.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

define('RATEB_ROOT', dirname(__DIR__));
require_once RATEB_ROOT . '/app/Core/Bootstrap.php';
Rateb\App\Core\Bootstrap::init(RATEB_ROOT);

$report = Rateb\App\His\HisDatabase::migratorPreflight();

$flag = static fn (bool $value): string => $value ? 'yes' : 'no';

echo 'HIS database name is admin_his: ' . $flag((bool) $report['database_name_ok']) . PHP_EOL;
echo 'HIS application username present: ' . $flag((bool) $report['application_user_present']) . PHP_EOL;
echo 'RATEB_HIS_MIGRATOR_USER present in this process: ' . $flag((bool) $report['migrator_user_present']) . PHP_EOL;
echo 'RATEB_HIS_MIGRATOR_PASS present in this process: ' . $flag((bool) $report['migrator_password_present']) . PHP_EOL;
echo 'Migrator username equals application username: ' . $flag((bool) $report['migrator_matches_application_user']) . PHP_EOL;
echo 'Dotenv and deploy supply migrator credentials: no' . PHP_EOL;

if (($report['ready'] ?? false) === true) {
    echo "Migrator credential preflight: ready\n";
    exit(0);
}

$reason = (string) ($report['blocked_reason'] ?? 'his_migrator_user_required');
fwrite(STDERR, 'Migrator credential preflight failed: ' . $reason . PHP_EOL);
exit(1);
