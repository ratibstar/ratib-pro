<?php
declare(strict_types=1);

/**
 * Assign the first HIS administrator of one tenant (one time per tenant).
 * Requires ERP migration 299, the admin_his schema, and bin/his-role-templates.php for the tenant.
 *
 * Usage:
 *   php bin/his-bootstrap-admin.php --company=ID --user=ID --confirm-email=EMAIL --operator="Name / ticket"
 *
 * The user must be an active, non-super-admin member of the company. The run is refused once
 * anyone in the tenant holds a HIS grant; later assignments use the ERP users screen.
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
use Rateb\App\Foundation\HisBootstrapService;
use Rateb\App\Foundation\SensitiveAuditService;

$options = getopt('', ['company:', 'user:', 'confirm-email:', 'operator:']);
$companyId = (int) ($options['company'] ?? 0);
$userId = (int) ($options['user'] ?? 0);
$email = (string) ($options['confirm-email'] ?? '');
$operator = (string) ($options['operator'] ?? '');
if ($companyId < 1 || $userId < 1 || $email === '' || trim($operator) === '') {
    fwrite(STDERR, "Usage: php bin/his-bootstrap-admin.php --company=ID --user=ID --confirm-email=EMAIL --operator=\"Name / ticket\"\n");
    exit(2);
}

$env = strtolower(trim((string) (getenv('RATEB_ENV') ?: getenv('APP_ENV') ?: '')));
if ($env === 'production' && getenv('RATEB_HIS_MIGRATE_ALLOW_PRODUCTION') !== '1') {
    fwrite(STDERR, "Refusing: production environment. Set RATEB_HIS_MIGRATE_ALLOW_PRODUCTION=1 for an approved run.\n");
    exit(2);
}

try {
    $result = (new HisBootstrapService(Database::connection(), SensitiveAuditService::forHis()))
        ->bootstrap($companyId, $userId, $email, $operator);
    echo sprintf(
        "HIS bootstrap done: company=%d user=%d role_id=%d audit_seq=%d\n",
        $companyId,
        $result['user_id'],
        $result['role_id'],
        $result['audit_seq']
    );
} catch (Throwable $e) {
    fwrite(STDERR, 'HIS bootstrap refused: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
