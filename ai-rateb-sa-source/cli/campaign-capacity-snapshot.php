<?php
declare(strict_types=1);

/**
 * Operator-run refresh of the signed campaign acceptance snapshot.
 * Reads local completed-video evidence and the Runware account balance (read-only account
 * check). Never creates media, never debits wallets, never marks a provider verified
 * without a recorded completed AI video. Not scheduled by default; the snapshot expires
 * after RATEB_CAPACITY_SNAPSHOT_MAX_AGE seconds, so campaign acceptance denies without it.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$secrets = '/home/admin/.secrets/rateb-ai-env.php';
if (is_readable($secrets)) {
    require_once $secrets;
}

require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/media/library.php';
require_once __DIR__ . '/../app/video/provider.php';
require_once __DIR__ . '/../app/video/free-adapters.php';
require_once __DIR__ . '/../app/video/campaign-capacity-monitor.php';

try {
    $decision = rateb_campaign_capacity_monitor_refresh(db());
} catch (Throwable $e) {
    fwrite(STDERR, 'capacity snapshot refresh failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

echo json_encode([
    'accepting' => $decision['ok'],
    'reason' => $decision['code'],
    'ready' => $decision['ready'],
    'independent_groups' => $decision['groups'],
    'funded_at_least_threshold' => $decision['funded_usd'] >= RATEB_CAPACITY_MIN_FUNDED_USD,
], JSON_UNESCAPED_SLASHES) . PHP_EOL;
