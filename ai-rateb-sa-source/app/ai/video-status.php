<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../plans.php';
require_once __DIR__ . '/../media/library.php';
require_once __DIR__ . '/../video/engine.php';
require_login();
rateb_feature_require('feature_ai_video');

$campaign = media_owned_campaign((int) ($_GET['campaign_id'] ?? 0));
session_write_close();
$pdo = db();
$job = rateb_video_latest_job($pdo, (int) $campaign['id'], (int) $campaign['user_id']);
$arabic = ui_language() === 'ar';
if (!$job) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'status' => 'empty', 'label' => '', 'error' => '', 'can_leave' => true], JSON_UNESCAPED_UNICODE);
    exit;
}

$status = (string) ($job['status'] ?? '');
$lockedUntil = (string) ($job['locked_until'] ?? '');
$due = $lockedUntil === '' || (strtotime($lockedUntil) !== false && strtotime($lockedUntil) <= time());

// Browser polls are read-mostly. The cron worker owns advancement so customers
// never need to keep a tab open. Light advance only when the job is due and unlocked.
if (in_array($status, ['queued', 'processing'], true) && $due) {
    $job = rateb_video_advance($pdo, $job, $campaign);
    $status = (string) ($job['status'] ?? $status);
}

$labels = [
    'queued' => $arabic ? 'في الانتظار' : 'Queued',
    'processing' => $arabic ? 'جارٍ المعالجة' : 'Processing',
    'completed' => $arabic ? 'مكتمل' : 'Completed',
    'failed' => $arabic ? 'فشل' : 'Failed',
];
$errorCode = (string) ($job['error_code'] ?? '');
$softBusy = in_array($errorCode, ['provider_busy', 'http_429'], true) && $status === 'queued';

header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'ok' => $status !== 'failed',
    'status' => $status,
    'label' => $labels[$status] ?? $status,
    'approval' => (string) ($job['approval_status'] ?? ''),
    'media_id' => (int) ($job['output_media_id'] ?? 0),
    'job_id' => (int) ($job['id'] ?? 0),
    'attempts' => (int) ($job['attempts'] ?? 0),
    'can_leave' => true,
    'providers_busy' => $softBusy || rateb_video_registry_all_cooling_or_unavailable(),
    'format' => '9:16',
    'error' => ($status === 'failed' && $errorCode !== '' && $errorCode !== 'package')
        ? rateb_video_message($errorCode, $arabic)
        : ($softBusy ? rateb_video_message('provider_busy', $arabic) : ''),
    'message' => $status === 'queued' || $status === 'processing'
        ? ($arabic
            ? 'يمكنك مغادرة الصفحة. سنُكمل الفيديو في الخلفية ونُعلمك عند الجاهزية.'
            : 'You can leave this page. We will finish the video in the background and notify you when it is ready.')
        : '',
], JSON_UNESCAPED_UNICODE);
