<?php
declare(strict_types=1);

/**
 * Rollback level R2: remove a tenant's HIS role links (optionally one user), audited, and
 * restore them later. Nothing in admin_his is deleted; ERP users and roles are kept.
 *
 * Usage:
 *   php bin/his-revoke-roles.php --company=ID [--user=ID] --operator="Name / ticket" > links.json
 *   php bin/his-revoke-roles.php --company=ID --restore-from=links.json --operator="Name / ticket"
 *
 * Every revoke and re-grant is written to the tenant's HIS audit chain; if that write fails,
 * nothing changes. Restores pass the normal HIS role assignment policy.
 * Production hosts are refused unless RATEB_HIS_MIGRATE_ALLOW_PRODUCTION=1 is set for that run.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

define('RATEB_ROOT', dirname(__DIR__));
require_once RATEB_ROOT . '/app/Core/Bootstrap.php';
Rateb\App\Core\Bootstrap::init(RATEB_ROOT);

use Rateb\App\Core\Database;
use Rateb\App\Foundation\HisRoleRevocationService;

$options = getopt('', ['company:', 'user:', 'operator:', 'restore-from:']);
$companyId = (int) ($options['company'] ?? 0);
$userId = isset($options['user']) ? (int) $options['user'] : null;
$operator = (string) ($options['operator'] ?? '');
$restoreFrom = (string) ($options['restore-from'] ?? '');
if ($companyId < 1 || trim($operator) === '') {
    fwrite(STDERR, "Usage: php bin/his-revoke-roles.php --company=ID [--user=ID | --restore-from=FILE] --operator=\"Name / ticket\"\n");
    exit(2);
}

$env = strtolower(trim((string) (getenv('RATEB_ENV') ?: getenv('APP_ENV') ?: '')));
if ($env === 'production' && getenv('RATEB_HIS_MIGRATE_ALLOW_PRODUCTION') !== '1') {
    fwrite(STDERR, "Refusing: production environment. Set RATEB_HIS_MIGRATE_ALLOW_PRODUCTION=1 for an approved run.\n");
    exit(2);
}

try {
    $service = new HisRoleRevocationService(Database::connection());
    if ($restoreFrom !== '') {
        $links = json_decode((string) file_get_contents($restoreFrom), true);
        if (!is_array($links)) {
            throw new RuntimeException('his_restore_file_invalid');
        }
        $restored = $service->restore($companyId, $links, $operator);
        fwrite(STDERR, sprintf("HIS role links restored: company=%d restored=%d of %d\n", $companyId, $restored, count($links)));
    } else {
        $links = $service->revoke($companyId, $userId, $operator);
        echo json_encode($links, JSON_PRETTY_PRINT) . PHP_EOL;
        fwrite(STDERR, sprintf("HIS role links revoked: company=%d count=%d\n", $companyId, count($links)));
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'HIS role revoke/restore refused: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
