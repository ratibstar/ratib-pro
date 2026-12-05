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

// Poll active provider tasks, and resume stuck free local renders left as queued.
$shouldAdvance = (rateb_video_job_is_active_generation($job) && $due)
    || (
        (string) ($job['provider'] ?? '') === 'local'
        && in_array((string) ($job['status'] ?? ''), ['queued', 'processing'], true)
        && (int) ($job['output_media_id'] ?? 0) < 1
    );
if ($shouldAdvance) {
    @set_time_limit(180);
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
        if ($elapsedMin < 1) {
            $wait = 'بدأ التوليد عند المزوّد المجاني الآن.';
        } elseif ($elapsedMin < 4) {
            $wait = 'مرّت حوالي ' . $elapsedMin . ' د — المزوّد ما زال يرسم المقطع (فيديو ١٠ ثوانٍ قد يحتاج ٥–١٠ دقائق).';
        } else {
            $wait = 'مرّت حوالي ' . $elapsedMin . ' د والمزوّد ما زال يعمل على ملفّك فعلياً (مو عالق عندنا). الفيديو المجاني أحياناً يتأخر حتى ١٠ دقائق.';
        }
        $processingMessage = $wait
            . ' الصفحة تتحدّث وحدها عند الجاهزية، وتقدر تترك الصفحة وترجع. ما فيه خصم إضافي أثناء الانتظار.';
    } else {
        if ($elapsedMin < 1) {
            $wait = 'The free provider just started rendering.';
        } elseif ($elapsedMin < 4) {
            $wait = 'About ' . $elapsedMin . ' min in — the provider is still rendering (a 10s clip can take 5–10 minutes).';
        } else {
            $wait = 'About ' . $elapsedMin . ' min in and the provider is still actively rendering your file (not stuck on our side). Free video can take up to ~10 minutes.';
        }
        $processingMessage = $wait
            . ' This page refreshes when it is ready, and you can leave and come back. No extra credits are charged while you wait.';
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
