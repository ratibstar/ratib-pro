<?php
declare(strict_types=1);

/**
 * Read-only verification of the HIS sensitive audit chain (admin_his).
 *
 * Usage:
 *   php bin/his-audit-verify.php --company=ID
 *   php bin/his-audit-verify.php --all
 *
 * Exit code 0 when every checked chain verifies, 1 otherwise. Writes nothing.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

define('RATEB_ROOT', dirname(__DIR__));
require_once RATEB_ROOT . '/app/Core/Bootstrap.php';
Rateb\App\Core\Bootstrap::init(RATEB_ROOT);

use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\HisDatabase;

$options = getopt('', ['company:', 'all']);
$companyId = (int) ($options['company'] ?? 0);
$all = array_key_exists('all', $options);
if ($companyId < 1 && !$all) {
    fwrite(STDERR, "Usage: php bin/his-audit-verify.php --company=ID | --all\n");
    exit(2);
}

try {
    $his = HisDatabase::connection();
    $companies = $all
        ? array_map('intval', $his->query('SELECT company_id FROM his_audit_chain_heads ORDER BY company_id')->fetchAll(PDO::FETCH_COLUMN))
        : [$companyId];
    $audit = new SensitiveAuditService($his);
    $ok = true;
    foreach ($companies as $cid) {
        $result = $audit->verifyChain($cid);
        $ok = $ok && $result['ok'];
        echo sprintf("company=%d ok=%s entries=%d%s\n", $cid, $result['ok'] ? 'yes' : 'NO', $result['entries'], $result['reason'] !== null ? ' reason=' . $result['reason'] : '');
    }
    exit($ok ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, 'HIS audit verification failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
