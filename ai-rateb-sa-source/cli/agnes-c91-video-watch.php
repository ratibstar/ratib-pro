<?php
declare(strict_types=1);

/**
 * Campaign 91 helper: health probe + single enqueue into the multi-customer queue.
 * Never advances jobs in a long loop — render-videos.php owns processing.
 * Never duplicates an active/completed campaign video job.
 *
 *   php cli/agnes-c91-video-watch.php
 *   php cli/agnes-c91-video-watch.php --once-generate
 */

require '/home/admin/.secrets/rateb-ai-env.php';
require dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/plans.php';
require_once dirname(__DIR__) . '/app/media/library.php';
require_once dirname(__DIR__) . '/app/video/engine.php';

const C91_WATCH_CAMPAIGN = 91;
const C91_WATCH_USER = 66;
const C91_WATCH_IMAGE = 278;
const C91_WATCH_VOICE = 277;
const C91_WATCH_SECONDS = 10;

$onceGenerate = in_array('--once-generate', $argv, true);
$pdo = db();
$statePath = rtrim((string) (defined('MEDIA_ROOT') ? MEDIA_ROOT : (dirname(__DIR__) . '/storage')), '/\\')
    . '/_agnes_c91_watch_state.json';

$state = is_readable($statePath)
    ? (json_decode((string) file_get_contents($statePath), true) ?: [])
    : [];
if (!is_array($state)) {
    $state = [];
}

$agnes = new AgnesVideoProvider();
$health = $agnes->configured()
    ? $agnes->probeHealth()
    : ['ok' => false, 'queue' => 'unknown', 'auth_ok' => false, 'validation_ok' => false, 'error' => 'not_configured'];

if (($health['queue'] ?? '') === 'full') {
    rateb_video_registry_mark_cooldown('agnes', 'health_probe_queue_full', 900);
}

$balBefore = (int) $pdo->query('SELECT credits_balance FROM users WHERE id=' . C91_WATCH_USER)->fetchColumn();
$active = rateb_video_queue_active_for_campaign($pdo, C91_WATCH_CAMPAIGN, C91_WATCH_USER);
$completed = rateb_video_queue_completed_for_campaign($pdo, C91_WATCH_CAMPAIGN, C91_WATCH_USER);
$videoMedia = (int) $pdo->query(
    "SELECT COUNT(*) FROM campaign_media WHERE campaign_id=" . C91_WATCH_CAMPAIGN
    . " AND user_id=" . C91_WATCH_USER . " AND kind='video'"
)->fetchColumn();

$out = [
    'ts' => gmdate('c'),
    'balance_before' => $balBefore,
    'health' => $health,
    'registry_eligible' => rateb_video_registry_has_eligible(),
    'configured_free' => rateb_video_registry_has_configured_free(),
    'agnes_cooling' => rateb_video_registry_in_cooldown('agnes'),
    'active_job' => $active ? ['id' => (int) $active['id'], 'status' => $active['status'], 'error_code' => $active['error_code']] : null,
    'completed_job' => $completed ? ['id' => (int) $completed['id'], 'media_id' => (int) $completed['output_media_id']] : null,
    'campaign_has_video_media' => $videoMedia > 0,
    'action' => 'probe_only',
];

$canEnqueue = $onceGenerate
    && $videoMedia === 0
    && $completed === null
    && $active === null
    && rateb_video_registry_has_configured_free()
    && (bool) ($health['ok'] ?? false)
    && (($health['queue'] ?? '') === 'accepting')
    && !rateb_video_registry_in_cooldown('agnes');

if ($canEnqueue) {
    $out['action'] = 'enqueue_once';
    $camp = $pdo->prepare('SELECT * FROM campaigns WHERE id=? AND user_id=?');
    $camp->execute([C91_WATCH_CAMPAIGN, C91_WATCH_USER]);
    $campaign = $camp->fetch(PDO::FETCH_ASSOC);
    $img = $pdo->prepare("SELECT * FROM campaign_media WHERE id=? AND campaign_id=? AND user_id=? AND kind='image'");
    $img->execute([C91_WATCH_IMAGE, C91_WATCH_CAMPAIGN, C91_WATCH_USER]);
    $image = $img->fetch(PDO::FETCH_ASSOC);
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
    if (!$campaign || !$image || !$strategy) {
        $out['enqueue'] = ['ok' => false, 'error' => 'missing_assets'];
    } else {
        $start = rateb_video_start($pdo, $campaign, $strategy, $copy, [$image], C91_WATCH_SECONDS);
        $out['enqueue'] = $start;
        $out['voice_277'] = (bool) $pdo->query(
            'SELECT 1 FROM campaign_media WHERE id=' . C91_WATCH_VOICE . ' AND campaign_id=' . C91_WATCH_CAMPAIGN . " AND kind='audio'"
        )->fetchColumn();
        $state['last_enqueue_job_id'] = (int) ($start['job_id'] ?? 0);
        $state['last_enqueue_at'] = gmdate('c');
    }
} elseif ($onceGenerate) {
    $out['action'] = 'enqueue_skipped';
    $out['skip_reason'] = $videoMedia > 0 || $completed ? 'video_exists'
        : ($active ? 'job_active'
        : (!rateb_video_registry_has_configured_free() ? 'no_configured_free'
        : (rateb_video_registry_in_cooldown('agnes') ? 'agnes_cooldown'
        : (!(bool) ($health['ok'] ?? false) ? 'health_not_ok'
        : (($health['queue'] ?? '') !== 'accepting' ? 'queue_not_accepting' : 'blocked')))));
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
];
@file_put_contents($statePath, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n", LOCK_EX);
rateb_video_free_audit_write([
    'event' => 'agnes_c91_watch',
    'provider' => 'agnes',
    'action' => $out['action'],
    'queue' => (string) ($health['queue'] ?? 'unknown'),
    'balance_delta' => $balAfter - $balBefore,
]);

echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
