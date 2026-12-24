<?php
declare(strict_types=1);

/**
 * Concurrency worker for the Phase 4 foundation suite. Appends N audit entries to one
 * tenant chain in the isolated HIS test database passed on the command line.
 * Usage: php his-audit-append-worker.php <host> <user> <pass> <db> <company_id> <count> <worker_id> [<port>]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 3);
require_once $root . '/app/Foundation/HisAuditFailure.php';
require_once $root . '/app/Foundation/SensitiveAuditService.php';

use Rateb\App\Foundation\SensitiveAuditService;

[, $host, $user, $pass, $db, $companyId, $count, $workerId, $port] = $argv + array_fill(0, 9, '');
if (!preg_match('/^rateb_test_[a-z0-9_]+$/', (string) $db)) {
    fwrite(STDERR, "refusing non-test database\n");
    exit(2);
}

$pdo = new PDO('mysql:host=' . $host . ';port=' . ((int) $port > 0 ? (int) $port : 3306) . ';dbname=' . $db . ';charset=utf8mb4', $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$audit = new SensitiveAuditService($pdo);

try {
    for ($i = 1; $i <= (int) $count; $i++) {
        $audit->append(
            (int) $companyId,
            (int) $workerId,
            'concurrency_probe',
            'synthetic',
            'w' . $workerId . '-' . $i,
            1,
            'internal',
            ['worker' => (int) $workerId, 'n' => $i],
            '10.0.0.' . (int) $workerId,
            'worker/' . $workerId
        );
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'worker ' . $workerId . ' failed: ' . $e->getMessage() . ' ' . ($e->getPrevious()?->getMessage() ?? '') . "\n");
    exit(1);
}
exit(0);
