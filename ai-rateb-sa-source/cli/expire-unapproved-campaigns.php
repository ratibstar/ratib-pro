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
    $ttlHours = isset($argv[1]) && is_numeric($argv[1]) ? max(1, (int) $argv[1]) : 72;
    $limit = isset($argv[2]) && is_numeric($argv[2]) ? max(1, (int) $argv[2]) : 100;

    $result = rateb_campaign_expire_due_batch(db(), $ttlHours, $limit);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
} finally {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
}
