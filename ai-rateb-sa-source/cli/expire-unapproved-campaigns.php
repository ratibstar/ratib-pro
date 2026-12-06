<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

if (is_file('/home/admin/.secrets/rateb-ai-env.php')) {
    require_once '/home/admin/.secrets/rateb-ai-env.php';
}
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/campaign/approval-billing.php';

$storageDir = dirname(__DIR__) . '/storage';
if (!is_dir($storageDir)) {
    @mkdir($storageDir, 0755, true);
}
$lockHandle = fopen($storageDir . '/expire-campaigns.lock', 'c');
if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    echo json_encode(['ok' => true, 'skipped' => 'locked']) . PHP_EOL;
    exit(0);
}

try {
    // Usage: php cli/expire-unapproved-campaigns.php [ttl_hours=72] [limit=100] [--dry-run]
    $args = array_slice($argv, 1);
    $dryRun = in_array('--dry-run', $args, true);
    $positional = array_values(array_filter($args, static fn (string $arg): bool => $arg !== '--dry-run'));
    $ttlHours = isset($positional[0]) && is_numeric($positional[0]) ? max(1, (int) $positional[0]) : 72;
    $limit = isset($positional[1]) && is_numeric($positional[1]) ? max(1, (int) $positional[1]) : 100;

    $result = rateb_campaign_expire_due_batch(db(), $ttlHours, $limit, $dryRun);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
} finally {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
}
