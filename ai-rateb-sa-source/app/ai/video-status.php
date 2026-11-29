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

// Legacy soft-wait rows are not customer progress — surface as idle so Generate can retry.
if (rateb_video_job_is_legacy_soft_queue($job)) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => true,
        'status' => 'empty',
        'label' => '',
        'approval' => '',
        'media_id' => 0,
        'job_id' => (int) ($job['id'] ?? 0),
        'attempts' => (int) ($job['attempts'] ?? 0),
        'can_leave' => true,
        'providers_busy' => false,
        'legacy_soft_queue' => true,
        'format' => '9:16',
        'error' => '',
        'message' => '',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$status = (string) ($job['status'] ?? '');
$lockedUntil = (string) ($job['locked_until'] ?? '');
$due = $lockedUntil === '' || (strtotime($lockedUntil) !== false && strtotime($lockedUntil) <= time());

// Poll active provider tasks only (task already accepted). Never soft-queue new creates here.
if (rateb_video_job_is_active_generation($job) && $due) {
    $job = rateb_video_advance($pdo, $job, $campaign);
    $status = (string) ($job['status'] ?? $status);
}

$labels = [
    'queued' => $arabic ? 'جارٍ الإرسال' : 'Dispatching',
    'processing' => $arabic ? 'جارٍ إنشاء الفيديو عند المزوّد' : 'Provider is creating the video',
    'completed' => $arabic ? 'مكتمل' : 'Completed',
    'failed' => $arabic ? 'فشل' : 'Failed',
];
$errorCode = (string) ($job['error_code'] ?? '');

header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'ok' => $status !== 'failed',
    'status' => $status,
    'label' => $labels[$status] ?? $status,
    'approval' => (string) ($job['approval_status'] ?? ''),
    'media_id' => (int) ($job['output_media_id'] ?? 0),
    'job_id' => (int) ($job['id'] ?? 0),
    'attempts' => (int) ($job['attempts'] ?? 0),
    'can_leave' => $status === 'processing' || $status === 'completed',
    'providers_busy' => false,
    'format' => '9:16',
    'error' => ($status === 'failed' && $errorCode !== '' && $errorCode !== 'package')
        ? rateb_video_message($errorCode, $arabic)
        : '',
    'message' => $status === 'processing'
        ? ($arabic
            ? 'المزوّد يعمل على الفيديو الآن. يمكنك متابعة الحالة هنا.'
            : 'The provider is creating your video now. You can watch progress here.')
        : '',
], JSON_UNESCAPED_UNICODE);
