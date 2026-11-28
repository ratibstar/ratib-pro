<?php
declare(strict_types=1);

/**
 * Lightweight Agnes availability watcher for Campaign 91.
 *
 * Default: health/queue probe only (no generation).
 * Optional: --once-generate submits exactly one free 10s job when:
 *   - Agnes health probe reports queue=accepting
 *   - free Agnes entitlement is verified
 *   - no prior success / in-flight latch for campaign 91
 *   - no active queue-block latch from a recent http_429
 *
 * Usage:
 *   php cli/agnes-c91-video-watch.php
 *   php cli/agnes-c91-video-watch.php --once-generate
 */

require '/home/admin/.secrets/rateb-ai-env.php';
require dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/plans.php';
require_once dirname(__DIR__) . '/app/media/library.php';
require_once dirname(__DIR__) . '/app/video/provider.php';
require_once dirname(__DIR__) . '/app/video/free-adapters.php';
require_once dirname(__DIR__) . '/app/video/free-quota.php';
require_once dirname(__DIR__) . '/app/video/free-manager.php';
require_once dirname(__DIR__) . '/app/video/engine.php';

const C91_WATCH_CAMPAIGN = 91;
const C91_WATCH_USER = 66;
const C91_WATCH_IMAGE = 278;
const C91_WATCH_VOICE = 277;
const C91_WATCH_SECONDS = 10;
/** After http_429, do not attempt generation again for this many seconds. */
const C91_WATCH_BLOCK_TTL = 1800;

$onceGenerate = in_array('--once-generate', $argv, true);
$pdo = db();
$statePath = rtrim((string) (defined('MEDIA_ROOT') ? MEDIA_ROOT : (dirname(__DIR__) . '/storage')), '/\\')
    . '/_agnes_c91_watch_state.json';

$state = [
    'campaign_id' => C91_WATCH_CAMPAIGN,
    'updated_at' => gmdate('c'),
    'queue_blocked_until' => '',
    'generate_attempted_at' => '',
    'generate_job_id' => 0,
    'generate_media_id' => 0,
    'last_error' => '',
];
if (is_readable($statePath)) {
    $prev = json_decode((string) file_get_contents($statePath), true);
    if (is_array($prev)) {
        $state = array_merge($state, $prev);
    }
}

$agnes = new AgnesVideoProvider();
$health = $agnes->configured()
    ? $agnes->probeHealth()
    : ['ok' => false, 'queue' => 'unknown', 'auth_ok' => false, 'validation_ok' => false, 'error' => 'not_configured'];

$balBefore = (int) $pdo->query('SELECT credits_balance FROM users WHERE id=' . C91_WATCH_USER)->fetchColumn();
$videoExists = (int) $pdo->query(
    'SELECT COUNT(*) FROM campaign_media WHERE campaign_id=' . C91_WATCH_CAMPAIGN
    . " AND user_id=" . C91_WATCH_USER . " AND kind='video'"
)->fetchColumn();
$activeJob = $pdo->prepare(
    "SELECT id, status, error_code, output_media_id FROM video_jobs
     WHERE campaign_id=? AND user_id=? AND status IN ('queued','processing','completed')
     ORDER BY id DESC LIMIT 1"
);
$activeJob->execute([C91_WATCH_CAMPAIGN, C91_WATCH_USER]);
$jobRow = $activeJob->fetch(PDO::FETCH_ASSOC) ?: null;

$blockedUntil = (string) ($state['queue_blocked_until'] ?? '');
$stillBlocked = $blockedUntil !== '' && strtotime($blockedUntil) > time();
if (($health['queue'] ?? '') === 'full') {
    $state['queue_blocked_until'] = gmdate('c', time() + C91_WATCH_BLOCK_TTL);
    $state['last_error'] = 'http_429';
    $stillBlocked = true;
}

$out = [
    'ts' => gmdate('c'),
    'balance_before' => $balBefore,
    'health' => $health,
    'free_agnes' => rateb_video_free_agnes_no_credit(),
    'free_available' => (rateb_video_provider() instanceof FreeOnlineVideoManager)
        && rateb_video_provider()->hasFreeAvailable(),
    'queue_blocked' => $stillBlocked,
    'queue_blocked_until' => (string) ($state['queue_blocked_until'] ?? ''),
    'campaign_has_video' => $videoExists > 0,
    'active_job' => $jobRow,
    'action' => 'probe_only',
];

$canGenerate = $onceGenerate
    && $videoExists === 0
    && !$stillBlocked
    && (bool) ($health['ok'] ?? false)
    && (($health['queue'] ?? '') === 'accepting')
    && rateb_video_free_agnes_no_credit()
    && (int) ($state['generate_job_id'] ?? 0) === 0
    && (string) ($state['generate_attempted_at'] ?? '') === '';

if ($canGenerate) {
    $out['action'] = 'generate_once';
    $campaign = $pdo->prepare('SELECT * FROM campaigns WHERE id=? AND user_id=?');
    $campaign->execute([C91_WATCH_CAMPAIGN, C91_WATCH_USER]);
    $camp = $campaign->fetch(PDO::FETCH_ASSOC);
    $img = $pdo->prepare("SELECT * FROM campaign_media WHERE id=? AND campaign_id=? AND user_id=? AND kind='image'");
    $img->execute([C91_WATCH_IMAGE, C91_WATCH_CAMPAIGN, C91_WATCH_USER]);
    $image = $img->fetch(PDO::FETCH_ASSOC);
    $voice = $pdo->prepare("SELECT id FROM campaign_media WHERE id=? AND campaign_id=? AND kind='audio'");
    $voice->execute([C91_WATCH_VOICE, C91_WATCH_CAMPAIGN]);
    $hasVoice = (bool) $voice->fetchColumn();

    $outputs = $pdo->prepare('SELECT output_type, content, approval_status FROM campaign_outputs WHERE campaign_id=?');
    $outputs->execute([C91_WATCH_CAMPAIGN]);
    $strategy = null;
    $copy = [];
    foreach ($outputs as $row) {
        if ((string) $row['output_type'] === 'strategy' && $strategy === null) {
            $strategy = $row;
        }
        if (in_array((string) $row['output_type'], rateb_copy_types(), true)) {
            $copy[] = $row;
        }
    }

    if (!$camp || !$image || !$strategy) {
        $out['generate'] = ['ok' => false, 'error' => 'missing_assets', 'voice_277' => $hasVoice];
        $state['last_error'] = 'missing_assets';
    } else {
        // Latch before start so cron overlap cannot double-submit.
        $state['generate_attempted_at'] = gmdate('c');
        $state['updated_at'] = gmdate('c');
        @file_put_contents($statePath, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n", LOCK_EX);

        $start = rateb_video_start($pdo, $camp, $strategy, $copy, [$image], C91_WATCH_SECONDS);
        $out['generate'] = $start;
        $out['voice_277_present'] = $hasVoice;
        $jobId = (int) ($start['job_id'] ?? 0);
        $state['generate_job_id'] = $jobId;

        if (!$start['ok']) {
            $code = (string) ($start['code'] ?? 'provider');
            $state['last_error'] = $code;
            if ($code === 'http_429') {
                $state['queue_blocked_until'] = gmdate('c', time() + C91_WATCH_BLOCK_TTL);
                // Allow a later single retry only after block TTL + fresh probe.
                $state['generate_attempted_at'] = '';
                $state['generate_job_id'] = 0;
            }
        } else {
            // Advance until completed/failed (cap ~8 min).
            $job = $pdo->prepare('SELECT * FROM video_jobs WHERE id=? AND user_id=?');
            $deadline = time() + 480;
            $final = null;
            while (time() < $deadline) {
                $job->execute([$jobId, C91_WATCH_USER]);
                $row = $job->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    break;
                }
                $final = rateb_video_advance($pdo, $row, $camp);
                $status = (string) ($final['status'] ?? '');
                if ($status === 'completed' || $status === 'failed') {
                    break;
                }
                sleep(8);
            }
            $errCode = (string) ($final['error_code'] ?? '');
            // free_chain maps capacity failures to no_free_video_provider after Agnes http_429.
            $capacityBlocked = $errCode === 'http_429' || $errCode === 'no_free_video_provider';
            $out['job_final'] = [
                'id' => $jobId,
                'status' => (string) ($final['status'] ?? ''),
                'error_code' => $errCode,
                'output_media_id' => (int) ($final['output_media_id'] ?? 0),
            ];
            $state['generate_media_id'] = (int) ($final['output_media_id'] ?? 0);
            $state['last_error'] = $errCode;
            if ($capacityBlocked && (string) ($final['status'] ?? '') === 'failed') {
                $state['queue_blocked_until'] = gmdate('c', time() + C91_WATCH_BLOCK_TTL);
                $state['last_error'] = 'http_429';
                // Allow exactly one later retry after TTL + fresh accepting probe.
                $state['generate_attempted_at'] = '';
                $state['generate_job_id'] = 0;
                $state['generate_media_id'] = 0;
            }
            if ((string) ($final['status'] ?? '') === 'completed' && (int) ($final['output_media_id'] ?? 0) > 0) {
                $pdo->prepare("UPDATE campaign_media SET approval_status='approved' WHERE id=? AND campaign_id=?")
                    ->execute([(int) $final['output_media_id'], C91_WATCH_CAMPAIGN]);
            }
        }
    }
} elseif ($onceGenerate) {
    $out['action'] = 'generate_skipped';
    $out['skip_reason'] = $videoExists > 0 ? 'video_exists'
        : ($stillBlocked ? 'queue_blocked'
        : (!(bool) ($health['ok'] ?? false) ? 'health_not_ok'
        : (($health['queue'] ?? '') !== 'accepting' ? 'queue_not_accepting'
        : (!rateb_video_free_agnes_no_credit() ? 'no_free_agnes'
        : ((int) ($state['generate_job_id'] ?? 0) > 0 || (string) ($state['generate_attempted_at'] ?? '') !== '' ? 'already_attempted'
        : 'blocked')))));
}

$balAfter = (int) $pdo->query('SELECT credits_balance FROM users WHERE id=' . C91_WATCH_USER)->fetchColumn();
$out['balance_after'] = $balAfter;
$out['preserved_media'] = $pdo->query(
    'SELECT id, kind, bytes FROM campaign_media WHERE campaign_id=' . C91_WATCH_CAMPAIGN
    . ' AND id IN (276,277,278) ORDER BY id'
)->fetchAll(PDO::FETCH_ASSOC);

$state['updated_at'] = gmdate('c');
$state['last_health'] = [
    'ok' => (bool) ($health['ok'] ?? false),
    'queue' => (string) ($health['queue'] ?? 'unknown'),
    'http' => (int) ($health['http'] ?? 0),
];
@file_put_contents($statePath, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n", LOCK_EX);

rateb_video_free_audit_write([
    'event' => 'agnes_c91_watch',
    'provider' => 'agnes',
    'action' => $out['action'],
    'queue' => (string) ($health['queue'] ?? 'unknown'),
    'ok' => (bool) ($health['ok'] ?? false),
    'balance_delta' => $balAfter - $balBefore,
]);

echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
exit((($out['action'] === 'generate_once' && empty($out['generate']['ok']) && ($out['job_final']['status'] ?? '') !== 'completed') ? 2 : 0));
