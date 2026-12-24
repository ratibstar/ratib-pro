<?php
declare(strict_types=1);

/**
 * Apply the approved HIS role templates to one tenant in the ERP RBAC tables.
 * Requires migration 299_his_rbac_permissions.sql on the ERP database.
 *
 * Usage:
 *   php bin/his-role-templates.php --company=ID
 *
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
use Rateb\App\Foundation\HisRoleTemplateService;

$options = getopt('', ['company:']);
$companyId = (int) ($options['company'] ?? 0);
if ($companyId < 1) {
    fwrite(STDERR, "Usage: php bin/his-role-templates.php --company=ID\n");
    exit(2);
}

$env = strtolower(trim((string) (getenv('RATEB_ENV') ?: getenv('APP_ENV') ?: '')));
if ($env === 'production' && getenv('RATEB_HIS_MIGRATE_ALLOW_PRODUCTION') !== '1') {
    fwrite(STDERR, "Refusing: production environment. Set RATEB_HIS_MIGRATE_ALLOW_PRODUCTION=1 for an approved run.\n");
    exit(2);
}

try {
    foreach ((new HisRoleTemplateService(Database::connection()))->ensureForCompany($companyId) as $key => $role) {
        echo sprintf(
            "%s role_id=%d %s permissions=%s\n",
            $key,
            $role['role_id'],
            $role['created'] ? 'created' : 'updated',
            implode(',', $role['permissions'])
        );
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'HIS role templates failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
