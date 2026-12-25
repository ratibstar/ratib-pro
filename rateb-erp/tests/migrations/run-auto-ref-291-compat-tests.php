<?php
declare(strict_types=1);

/**
 * Migration 291 compatibility: MariaDB 10.11 and MySQL 8.
 *
 * Replays 291_auto_ref_foundation.sql on a throwaway database through
 * MigrationService, including a second run and a missing-constraint run.
 * Refuses production and non-local hosts.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
$host = (string) (getenv('RATEB_ERP_DB_HOST') ?: getenv('DB_HOST') ?: '127.0.0.1');
$port = (int) (getenv('RATEB_ERP_DB_PORT') ?: getenv('DB_PORT') ?: 3306);
$user = (string) (getenv('RATEB_ERP_DB_USER') ?: getenv('DB_USER') ?: 'rateb');
$pass = getenv('RATEB_ERP_DB_PASS');
if ($pass === false) {
    $pass = getenv('DB_PASS');
}
$pass = $pass === false ? 'rateb' : (string) $pass;
$dbName = 'rateb_erp_test_291';

foreach (['RATEB_ENV', 'APP_ENV'] as $envKey) {
    if (strtolower((string) getenv($envKey)) === 'production') {
        fwrite(STDERR, "Refusing to run: {$envKey}=production\n");
        exit(2);
    }
}
if (!in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
    fwrite(STDERR, "Refusing to run against non-local host {$host}\n");
    exit(2);
}
if (!str_starts_with($dbName, 'rateb_erp_test_')) {
    fwrite(STDERR, "Refusing database {$dbName}\n");
    exit(2);
}

require_once $root . '/app/Core/Bootstrap.php';
\Rateb\App\Core\Bootstrap::init($root);
require_once $root . '/app/services/MigrationService.php';

$passCount = 0;
$failCount = 0;
$check = static function (string $name, bool $ok) use (&$passCount, &$failCount): void {
    $ok ? $passCount++ : $failCount++;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $name . "\n";
};

$sqlFile = $root . '/migrations/291_auto_ref_foundation.sql';
$sql = (string) file_get_contents($sqlFile);
$sqlWithoutComments = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
$check(
    'migration 291 does not use DROP CONSTRAINT IF EXISTS',
    stripos($sqlWithoutComments, 'DROP CONSTRAINT IF EXISTS') === false
);

$catalogSql = (string) file_get_contents($root . '/migrations/292_auto_ref_catalog.sql');
$catalogWithoutComments = preg_replace('/^\s*--.*$/m', '', $catalogSql) ?? $catalogSql;
$check(
    'migration 292 does not use DROP INDEX IF EXISTS',
    stripos($catalogWithoutComments, 'DROP INDEX IF EXISTS') === false
);

$mariaOnly = [];
foreach (glob($root . '/migrations/*.sql') ?: [] as $migrationFile) {
    $base = basename($migrationFile);
    if (!preg_match('/^\d{3}_[A-Za-z0-9_\-]+\.sql$/', $base) || str_starts_with($base, '000_') || str_contains($base, '_diagnose')) {
        continue;
    }
    $body = preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($migrationFile)) ?? '';
    foreach (['DROP CONSTRAINT IF EXISTS', 'DROP INDEX IF EXISTS', 'CREATE INDEX IF NOT EXISTS', 'ADD COLUMN IF NOT EXISTS'] as $needle) {
        if (stripos($body, $needle) !== false) {
            $mariaOnly[] = $base . ' (' . $needle . ')';
        }
    }
}
$check(
    'runnable ERP migrations avoid MariaDB-only IF EXISTS syntax' . ($mariaOnly === [] ? '' : ': ' . implode(', ', $mariaOnly)),
    $mariaOnly === []
);

$admin = new PDO(
    sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $host, $port),
    $user,
    $pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$version = (string) $admin->query('SELECT VERSION()')->fetchColumn();
echo 'SERVER: ' . $version . "\n";
$admin->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
$admin->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

$pdo = new PDO(
    sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $dbName),
    $user,
    $pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$service = new \Rateb\App\Services\MigrationService();
$exec = new ReflectionMethod($service, 'execSqlFile');
$exec->setAccessible(true);

$run291 = static function () use ($exec, $service, $pdo, $sql): void {
    $exec->invoke($service, $pdo, $sql);
};

$constraintExists = static function (PDO $pdo, string $table, string $name): bool {
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
         WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = :t AND CONSTRAINT_NAME = :n AND CONSTRAINT_TYPE = \'CHECK\''
    );
    $stmt->execute(['t' => $table, 'n' => $name]);

    return (int) $stmt->fetchColumn() === 1;
};

$rejects = static function (PDO $pdo, string $statement): bool {
    try {
        $pdo->exec($statement);
    } catch (PDOException) {
        return true;
    }

    return false;
};

try {
    $run291();
    $check('fresh 291 creates org role check', $constraintExists($pdo, 'rateb_auto_ref_orgs', 'chk_auto_ref_org_role'));
    $check('fresh 291 creates authorization date check', $constraintExists($pdo, 'rateb_auto_ref_authorizations', 'chk_auto_ref_auth_dates'));

    $pdo->exec("INSERT INTO rateb_auto_ref_markets (code, name_en, name_ar) VALUES ('SA', 'Saudi Arabia', 'السعودية')");
    $marketId = (int) $pdo->lastInsertId();
    $pdo->exec(
        "INSERT INTO rateb_auto_ref_orgs (org_role, home_market_id, name_en, name_ar, normalized_name)
         VALUES ('vehicle_manufacturer', {$marketId}, 'Maker', 'صانع', 'maker')"
    );
    $orgId = (int) $pdo->lastInsertId();
    $check(
        'invalid org role is rejected',
        $rejects(
            $pdo,
            "INSERT INTO rateb_auto_ref_orgs (org_role, home_market_id, name_en, name_ar, normalized_name)
             VALUES ('unknown_role', {$marketId}, 'Bad', 'سيء', 'bad')"
        )
    );
    $pdo->exec(
        "INSERT INTO rateb_auto_ref_orgs (org_role, home_market_id, name_en, name_ar, normalized_name)
         VALUES ('distributor', {$marketId}, 'Dist', 'موزع', 'dist')"
    );
    $distId = (int) $pdo->lastInsertId();
    $check(
        'authorization dates must increase',
        $rejects(
            $pdo,
            "INSERT INTO rateb_auto_ref_authorizations
             (org_id, territory_market_id, source_note, verified_on, effective_on, expires_on)
             VALUES ({$distId}, {$marketId}, 'note', '2026-01-01', '2026-06-01', '2026-01-01')"
        )
    );

    $run291();
    $kept = (int) $pdo->query('SELECT COUNT(*) FROM rateb_auto_ref_orgs WHERE id = ' . $orgId)->fetchColumn();
    $check('second 291 run keeps the existing organization row', $kept === 1);
    $check('second 291 run keeps org role check', $constraintExists($pdo, 'rateb_auto_ref_orgs', 'chk_auto_ref_org_role'));
    $check('second 291 run keeps authorization date check', $constraintExists($pdo, 'rateb_auto_ref_authorizations', 'chk_auto_ref_auth_dates'));

    $pdo->exec('ALTER TABLE rateb_auto_ref_orgs DROP CONSTRAINT chk_auto_ref_org_role');
    $pdo->exec('ALTER TABLE rateb_auto_ref_authorizations DROP CONSTRAINT chk_auto_ref_auth_dates');
    $check('missing checks can be removed for the replay path', !$constraintExists($pdo, 'rateb_auto_ref_orgs', 'chk_auto_ref_org_role'));
    $run291();
    $check('291 restores a missing org role check', $constraintExists($pdo, 'rateb_auto_ref_orgs', 'chk_auto_ref_org_role'));
    $check('291 restores a missing authorization date check', $constraintExists($pdo, 'rateb_auto_ref_authorizations', 'chk_auto_ref_auth_dates'));
    $keptAfterRestore = (int) $pdo->query('SELECT COUNT(*) FROM rateb_auto_ref_orgs WHERE id = ' . $orgId)->fetchColumn();
    $check('restoring checks leaves existing organization data unchanged', $keptAfterRestore === 1);
} catch (Throwable $e) {
    $check('291 replay completed without error: ' . $e->getMessage(), false);
}

$admin->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');

echo $failCount === 0 ? "ALL PASSED ({$passCount})\n" : "FAILED ({$failCount} of " . ($passCount + $failCount) . ")\n";
exit($failCount === 0 ? 0 : 1);
