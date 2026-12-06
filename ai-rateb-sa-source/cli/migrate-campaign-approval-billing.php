<?php
declare(strict_types=1);

/**
 * Dedicated CLI migration for RATEB AI Campaign Approval-Based Billing.
 * Do not run from web requests. Safe to re-run (idempotent).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

if (is_file('/home/admin/.secrets/rateb-ai-env.php')) {
    require_once '/home/admin/.secrets/rateb-ai-env.php';
}
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/migrations/campaign_approval_billing_schema.php';

$storageDir = dirname(__DIR__) . '/storage';
if (!is_dir($storageDir)) {
    @mkdir($storageDir, 0755, true);
}
$lockHandle = fopen($storageDir . '/migrate-approval-billing.lock', 'c');
if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Migration lock busy.\n");
    exit(1);
}

try {
    $summary = run_campaign_approval_billing_migration(db());
    echo json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
} finally {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
}
