<?php
declare(strict_types=1);

/**
 * Multi-customer video worker.
 * Claims due jobs fairly, advances provider tasks, never requires a browser session.
 */

require '/home/admin/.secrets/rateb-ai-env.php';
require dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/plans.php';
require_once dirname(__DIR__) . '/app/media/library.php';
require_once dirname(__DIR__) . '/app/video/engine.php';

$pdo = db();
$renderLock = fopen(dirname(__DIR__) . '/storage/video-render.lock', 'c');
if ($renderLock === false || !flock($renderLock, LOCK_EX | LOCK_NB)) {
    echo "render_videos=locked\n";
    exit(0);
}

// Expire jobs that exceeded max soft-defer attempts.
$stale = $pdo->query(
    "SELECT id, user_id, campaign_id, usage_id, attempts, status
     FROM video_jobs
     WHERE status IN ('queued', 'processing')
       AND attempts >= " . (int) rateb_video_queue_max_attempts() . "
     ORDER BY id ASC LIMIT 20"
)->fetchAll(PDO::FETCH_ASSOC);
foreach ($stale as $row) {
    rateb_video_fail($pdo, $row, 'provider_busy');
    echo 'job=' . (int) $row['id'] . " status=failed error=provider_busy\n";
}

$jobs = rateb_video_queue_claim($pdo, rateb_video_queue_worker_batch());
$count = 0;
foreach ($jobs as $job) {
    $campaign = $pdo->prepare('SELECT * FROM campaigns WHERE id = ? AND user_id = ?');
    $campaign->execute([(int) $job['campaign_id'], (int) $job['user_id']]);
    $row = $campaign->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        rateb_video_fail($pdo, $job, 'invalid');
        echo 'job=' . (int) $job['id'] . " status=failed error=invalid\n";
        continue;
    }
    $done = rateb_video_advance($pdo, $job, $row);
    $count++;
    echo 'job=' . (int) $job['id']
        . ' user=' . (int) $job['user_id']
        . ' status=' . (string) ($done['status'] ?? '')
        . ' error=' . (string) ($done['error_code'] ?? '')
        . PHP_EOL;
}
echo "render_videos={$count}\n";
flock($renderLock, LOCK_UN);
fclose($renderLock);
