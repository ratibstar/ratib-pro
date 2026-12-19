<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../plans.php';
require_once __DIR__ . '/../media/library.php';
require_once __DIR__ . '/../video/direct-campaign.php';
require_once __DIR__ . '/../video/campaign-sfx.php';
require_login();
rateb_feature_require('feature_ai_video');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed');
}
check_csrf();
session_write_close();
@set_time_limit(180);

$campaign = media_owned_campaign((int) ($_POST['campaign_id'] ?? 0));
if (rateb_campaign_is_closed_for_preview($campaign)) {
    http_response_code(409);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => false,
        'job_id' => 0,
        'status' => 'failed',
        'code' => 'campaign_closed',
        'error' => ui_language() === 'ar' ? 'الحملة معتمدة أو مغلقة.' : 'Campaign is approved or closed.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
$arabic = ui_language() === 'ar';
$durationPack = rateb_video_parse_campaign_seconds($_POST['seconds'] ?? null);
if (empty($durationPack['ok'])) {
    http_response_code(422);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => false,
        'job_id' => 0,
        'status' => 'failed',
        'code' => 'invalid_duration',
        'error' => rateb_video_message('invalid_duration', $arabic),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
$seconds = (int) $durationPack['seconds'];

$voiceSource = 'runware';
$voiceGender = '';
$voiceId = preg_replace('/[^a-zA-Z0-9_\-.]/', '', (string) ($_POST['voice'] ?? $_POST['voice_id'] ?? '')) ?? '';

// Fail closed on a documented Runware TTS voice before any production work.
$voiceCheck = rateb_direct_resolve_voice_request(db(), $campaign, $voiceSource, $voiceGender, $voiceId);
if (empty($voiceCheck['ok'])) {
    http_response_code(422);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => false,
        'job_id' => 0,
        'status' => 'failed',
        'code' => (string) ($voiceCheck['code'] ?? 'voice_required'),
        'error' => (string) ($voiceCheck['error'] !== '' ? $voiceCheck['error'] : (
            $arabic
                ? 'اختر صوتاً موثّقاً من Runware قبل التوليد. لن نختار بديلاً تلقائياً.'
                : 'Choose a documented Runware TTS voice before generation. No automatic substitute will be chosen.'
        )),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
$voiceSource = (string) $voiceCheck['source'];
$voiceGender = (string) $voiceCheck['gender'];
$voiceId = (string) $voiceCheck['voice_id'];

// Optional reference image only — default is Direct Text-to-Video / auto visuals.
$images = [];
$refId = (int) ($_POST['reference_image_id'] ?? 0);
if ($refId > 0) {
    $stmt = db()->prepare("SELECT * FROM campaign_media WHERE id = ? AND campaign_id = ? AND user_id = ? AND kind = 'image'");
    $stmt->execute([$refId, (int) $campaign['id'], (int) $campaign['user_id']]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (is_array($row)) {
        $images[] = $row;
    }
} elseif (!empty($_FILES['reference_image']['tmp_name']) && is_uploaded_file((string) $_FILES['reference_image']['tmp_name'])) {
    $tmp = (string) $_FILES['reference_image']['tmp_name'];
    $size = (int) ($_FILES['reference_image']['size'] ?? 0);
    $name = (string) ($_FILES['reference_image']['name'] ?? 'reference.jpg');
    $mime = strtolower((string) ($_FILES['reference_image']['type'] ?? ''));
    $allowed = ['image/jpeg' => true, 'image/png' => true, 'image/webp' => true];
    if ($size <= 0 || $size > 8 * 1024 * 1024 || !isset($allowed[$mime])) {
        http_response_code(422);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => false,
            'job_id' => 0,
            'status' => 'failed',
            'code' => 'image_invalid',
            'error' => $arabic
                ? 'صورة غير صالحة. استخدم JPG/PNG/WebP بحد أقصى 8MB.'
                : 'Invalid image. Use JPG/PNG/WebP up to 8MB.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $bytes = file_get_contents($tmp);
    if (is_string($bytes) && $bytes !== '') {
        $mediaId = media_store_bytes($campaign, 'image', 'upload', $name, $mime, $bytes);
        if ($mediaId > 0) {
            $stmt = db()->prepare("SELECT * FROM campaign_media WHERE id = ? AND campaign_id = ? AND user_id = ?");
            $stmt->execute([$mediaId, (int) $campaign['id'], (int) $campaign['user_id']]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $images[] = $row;
            }
        }
    }
}

$sceneCount = count(rateb_video_provider_scene_seconds($seconds));
$cuePack = rateb_campaign_sfx_parse_request_cues($_POST['sfx_cue'] ?? [], max(1, $sceneCount));
if (empty($cuePack['ok'])) {
    http_response_code(422);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => false,
        'job_id' => 0,
        'status' => 'failed',
        'code' => 'invalid_sfx_cue',
        'error' => $arabic
            ? 'مؤثر المشهد غير صالح. اترك الحقل فارغاً أو اكتب وصفاً بين حرفين و3000 حرف.'
            : 'The scene sound-effect cue is invalid. Leave it empty or enter 2 to 3000 characters.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$result = rateb_direct_produce_start(db(), $campaign, $images, $seconds, $voiceSource, $voiceGender, $voiceId, $cuePack['cues']);
$status = (string) ($result['status'] ?? ($result['ok'] ? 'processing' : 'failed'));
$errorText = !empty($result['ok'])
    ? ''
    : (trim((string) ($result['error'] ?? '')) !== ''
        ? (string) $result['error']
        : rateb_video_message((string) ($result['code'] ?? 'provider'), $arabic));
$payload = [
    'ok' => !empty($result['ok']),
    'job_id' => (int) ($result['job_id'] ?? 0),
    'status' => $status,
    'mode' => $images === [] ? 't2v' : 'i2v',
    'voice_id' => $voiceId,
    'voice_source' => $voiceSource,
    'gender' => $voiceGender,
    'can_leave' => !empty($result['ok']) && $status === 'processing',
    'providers_busy' => empty($result['ok']) && in_array((string) ($result['code'] ?? ''), ['provider_busy', 'http_429', 'no_free_video_provider', 'no_verified_video_capacity', 'video_capacity_gate'], true),
    'dispatch_ms' => (int) ($result['dispatch_ms'] ?? 0),
    'error' => $errorText,
    'code' => (string) ($result['code'] ?? ''),
    'message' => !empty($result['ok'])
        ? ($status === 'completed'
            ? ($arabic ? 'تم تجهيز الفيديو النهائي مع الصوت.' : 'Final video with audio is ready.')
            : ($arabic ? 'جارٍ توليد الفيديو مباشرة من فكرتك…' : 'Generating video directly from your idea…'))
        : '',
];
header('Content-Type: application/json; charset=utf-8');
echo json_encode($payload, JSON_UNESCAPED_UNICODE);
