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

$createdAt = strtotime((string) ($job['created_at'] ?? '')) ?: time();
$elapsedSec = max(0, time() - $createdAt);
$elapsedMin = (int) floor($elapsedSec / 60);
$labels = [
    'queued' => $arabic ? 'جارٍ الإرسال' : 'Dispatching',
    'processing' => $arabic ? 'جاري تجهيز الفيديو' : 'Preparing your video',
    'completed' => $arabic ? 'مكتمل' : 'Completed',
    'failed' => $arabic ? 'فشل' : 'Failed',
];
$errorCode = (string) ($job['error_code'] ?? '');

$processingMessage = '';
if ($status === 'processing') {
    if ($arabic) {
        $wait = $elapsedMin < 1
            ? 'بدأنا التوليد الآن — عادةً دقيقة إلى ثلاث دقائق.'
            : ('مرّت حوالي ' . $elapsedMin . ' د · غالباً يكتمل خلال دقائق قليلة.');
        $processingMessage = 'فيديوك قيد التجهيز الآن. ' . $wait
            . ' الصفحة تتحدّث تلقائياً، ويمكنك مغادرة الصفحة والعودة لاحقاً. لم يُخصم رصيد إضافي لهذا الانتظار.';
    } else {
        $wait = $elapsedMin < 1
            ? 'Generation just started — usually 1–3 minutes.'
            : ('About ' . $elapsedMin . ' min in · most clips finish within a few minutes.');
        $processingMessage = 'Your video is being prepared now. ' . $wait
            . ' This page updates automatically, and you can leave and come back later. No extra credits are charged while you wait.';
    }
} elseif ($status === 'queued') {
    $processingMessage = $arabic
        ? 'جارٍ إرسال طلبك الآن… ثوانٍ معدودة ثم يبدأ التوليد.'
        : 'Sending your request now… generation starts in a few seconds.';
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'ok' => $status !== 'failed',
    'status' => $status,
    'label' => $labels[$status] ?? $status,
    'approval' => (string) ($job['approval_status'] ?? ''),
    'media_id' => (int) ($job['output_media_id'] ?? 0),
    'job_id' => (int) ($job['id'] ?? 0),
    'attempts' => (int) ($job['attempts'] ?? 0),
    'elapsed_seconds' => $elapsedSec,
    'can_leave' => $status === 'processing' || $status === 'completed' || $status === 'queued',
    'providers_busy' => false,
    'format' => '9:16',
    'error' => ($status === 'failed' && $errorCode !== '' && $errorCode !== 'package')
        ? rateb_video_message($errorCode, $arabic)
        : '',
    'message' => $processingMessage,
], JSON_UNESCAPED_UNICODE);
