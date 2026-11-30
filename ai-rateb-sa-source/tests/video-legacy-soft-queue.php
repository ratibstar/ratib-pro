<?php
declare(strict_types=1);

/**
 * Regression: legacy soft-queue jobs cannot stay queued or be claimed repeatedly.
 * Uses an isolated SQLite schema — no live DB / no customer wallets.
 */

require_once __DIR__ . '/../app/video/queue.php';

$failed = 0;
function check(bool $cond, string $label): void
{
    global $failed;
    echo ($cond ? 'PASS ' : 'FAIL ') . $label . PHP_EOL;
    if (!$cond) {
        $failed++;
    }
}

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "SKIP video-legacy-soft-queue (pdo_sqlite unavailable)\n";
    exit(0);
}
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec(
    "CREATE TABLE video_jobs (
        id INTEGER PRIMARY KEY,
        user_id INTEGER NOT NULL,
        campaign_id INTEGER NOT NULL,
        status TEXT NOT NULL,
        provider TEXT,
        storyboard TEXT,
        usage_id INTEGER DEFAULT 0,
        error_code TEXT DEFAULT '',
        attempts INTEGER DEFAULT 0,
        lock_token TEXT,
        locked_until TEXT,
        created_at TEXT,
        updated_at TEXT
    );
    CREATE TABLE usage_events (
        id INTEGER PRIMARY KEY,
        user_id INTEGER,
        campaign_id INTEGER,
        operation TEXT,
        units INTEGER,
        status TEXT,
        event_type TEXT,
        credits_deducted INTEGER DEFAULT 0,
        idempotency_key TEXT
    );"
);

$softBoard = json_encode([[
    'image_id' => 1,
    'task_id' => '',
    'status' => 'queued',
]], JSON_UNESCAPED_UNICODE);

$pdo->prepare(
    "INSERT INTO video_jobs (id, user_id, campaign_id, status, provider, storyboard, usage_id, error_code, attempts, lock_token, locked_until, created_at)
     VALUES (57, 66, 91, 'queued', 'free_chain', ?, 0, 'provider_busy', 10, NULL, NULL, datetime('now'))"
)->execute([$softBoard]);

$job = $pdo->query('SELECT * FROM video_jobs WHERE id=57')->fetch(PDO::FETCH_ASSOC);
check(rateb_video_queue_row_is_legacy_soft($job) === true, 'job 57 shape is legacy soft');
check(rateb_video_queue_job_was_charged($pdo, $job) === false, 'usage_id=0 is not charged');

$closed = rateb_video_queue_close_legacy_soft($pdo, $job);
check($closed['closed'] === true, 'soft job terminalizes');
check($closed['refunded'] === false, 'no refund when never charged');
check($closed['code'] === 'legacy_soft_queue', 'terminal reason recorded');

$after = $pdo->query('SELECT status, error_code FROM video_jobs WHERE id=57')->fetch(PDO::FETCH_ASSOC);
check(($after['status'] ?? '') === 'failed', 'status is failed not queued');
check(($after['error_code'] ?? '') === 'legacy_soft_queue', 'error_code is legacy_soft_queue');

// Second close is a no-op (cannot remain queued / cannot re-claim).
$job2 = $pdo->query('SELECT * FROM video_jobs WHERE id=57')->fetch(PDO::FETCH_ASSOC);
check(rateb_video_queue_row_is_legacy_soft($job2) === false, 'failed job is no longer soft-wait');
$closed2 = rateb_video_queue_close_legacy_soft($pdo, $job2);
check($closed2['closed'] === false, 'second terminalize does not re-touch');

// Claim must not return soft-wait jobs; closes them instead.
$pdo->prepare(
    "INSERT INTO video_jobs (id, user_id, campaign_id, status, provider, storyboard, usage_id, error_code, attempts, created_at)
     VALUES (58, 66, 91, 'queued', 'free_chain', ?, 0, 'provider_busy', 1, datetime('now'))"
)->execute([$softBoard]);
$claimed = rateb_video_queue_claim($pdo, 5);
check($claimed === [], 'claim returns no soft-wait jobs');
$j58 = $pdo->query('SELECT status, error_code FROM video_jobs WHERE id=58')->fetch(PDO::FETCH_ASSOC);
check(($j58['status'] ?? '') === 'failed' && ($j58['error_code'] ?? '') === 'legacy_soft_queue', 'claim path terminalizes soft job 58');

// Active job with task_id must still be claimable (not treated as soft).
$activeBoard = json_encode([['image_id' => 1, 'task_id' => 'agnes:abc', 'status' => 'processing']], JSON_UNESCAPED_UNICODE);
$pdo->prepare(
    "INSERT INTO video_jobs (id, user_id, campaign_id, status, provider, storyboard, usage_id, error_code, attempts, created_at)
     VALUES (59, 70, 100, 'processing', 'free_chain', ?, 0, '', 0, datetime('now'))"
)->execute([$activeBoard]);
check(rateb_video_queue_row_is_legacy_soft($pdo->query('SELECT * FROM video_jobs WHERE id=59')->fetch(PDO::FETCH_ASSOC)) === false, 'processing+task is not soft');
$claimed2 = rateb_video_queue_claim($pdo, 5);
check(count($claimed2) === 1 && (int) $claimed2[0]['id'] === 59, 'claim returns real processing job once');

// Charged soft job refunds once (idempotent key path via rateb_refund stubs).
if (!function_exists('rateb_refund_credits')) {
    function rateb_refund_credits(int $userId, string $featureType, ?int $campaignId = null): bool
    {
        $pdo = $GLOBALS['rateb_test_pdo'] ?? null;
        if (!$pdo instanceof PDO) {
            return false;
        }
        $charges = $pdo->prepare("SELECT id FROM usage_events WHERE user_id=? AND operation=? AND status='completed' AND credits_deducted>0 AND campaign_id=? ORDER BY id DESC");
        $charges->execute([$userId, $featureType, $campaignId]);
        $chargeId = (int) $charges->fetchColumn();
        if ($chargeId < 1) {
            return false;
        }
        $key = $featureType . '_charge:' . $chargeId . ':refund';
        $taken = $pdo->prepare('SELECT id FROM usage_events WHERE idempotency_key=?');
        $taken->execute([$key]);
        if ($taken->fetchColumn() !== false) {
            return false;
        }
        $pdo->prepare("INSERT INTO usage_events (user_id, campaign_id, operation, units, status, event_type, credits_deducted, idempotency_key) VALUES (?,?,?,1,'completed',?,0,?)")
            ->execute([$userId, $campaignId, $featureType . '_refund', $featureType . '_refund', $key]);
        return true;
    }
}
if (!function_exists('rateb_usage_finish')) {
    function rateb_usage_finish(PDO $pdo, int $usageId, string $status): void
    {
        if ($usageId < 1 || !in_array($status, ['completed', 'failed'], true)) {
            return;
        }
        // Mirror production: only reserved rows flip; completed charges stay refundable.
        $pdo->prepare("UPDATE usage_events SET status=? WHERE id=? AND status='reserved'")->execute([$status, $usageId]);
    }
}
$GLOBALS['rateb_test_pdo'] = $pdo;
$pdo->prepare("INSERT INTO usage_events (id, user_id, campaign_id, operation, units, status, event_type, credits_deducted) VALUES (900, 80, 200, 'video_storyboard', 1, 'completed', 'video_storyboard', 20)")->execute();
$pdo->prepare(
    "INSERT INTO video_jobs (id, user_id, campaign_id, status, provider, storyboard, usage_id, error_code, attempts, created_at)
     VALUES (60, 80, 200, 'queued', 'free_chain', ?, 900, 'provider_busy', 2, datetime('now'))"
)->execute([$softBoard]);
$j60 = $pdo->query('SELECT * FROM video_jobs WHERE id=60')->fetch(PDO::FETCH_ASSOC);
check(rateb_video_queue_job_was_charged($pdo, $j60) === true, 'charged soft job detected');
$c60 = rateb_video_queue_close_legacy_soft($pdo, $j60);
check($c60['closed'] === true && $c60['refunded'] === true, 'charged soft job refunds once on close');
$c60b = rateb_video_queue_close_legacy_soft($pdo, $pdo->query('SELECT * FROM video_jobs WHERE id=60')->fetch(PDO::FETCH_ASSOC));
check($c60b['closed'] === false, 'already-failed charged job not closed again');
$refundCount = (int) $pdo->query("SELECT COUNT(*) FROM usage_events WHERE operation='video_storyboard_refund' AND user_id=80")->fetchColumn();
check($refundCount === 1, 'exactly one refund row');

echo $failed === 0 ? "OK video-legacy-soft-queue\n" : "FAILED video-legacy-soft-queue ({$failed})\n";
exit($failed === 0 ? 0 : 1);
