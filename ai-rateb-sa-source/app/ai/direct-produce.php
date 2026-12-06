<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../plans.php';
require_once __DIR__ . '/../media/library.php';
require_once __DIR__ . '/../video/direct-campaign.php';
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
$seconds = (int) ($_POST['seconds'] ?? 10);
if ($seconds < 4) {
    $seconds = 10;
}

// Optional reference image only — default is Direct Text-to-Video.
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
    $bytes = file_get_contents($tmp);
    $name = (string) ($_FILES['reference_image']['name'] ?? 'reference.jpg');
    $mime = (string) ($_FILES['reference_image']['type'] ?? 'image/jpeg');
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

$result = rateb_direct_produce_start(db(), $campaign, $images, $seconds);
$status = (string) ($result['status'] ?? ($result['ok'] ? 'processing' : 'failed'));
$payload = [
    'ok' => !empty($result['ok']),
    'job_id' => (int) ($result['job_id'] ?? 0),
    'status' => $status,
    'mode' => $images === [] ? 't2v' : 'i2v',
    'can_leave' => !empty($result['ok']) && $status === 'processing',
    'providers_busy' => empty($result['ok']) && in_array((string) ($result['code'] ?? ''), ['provider_busy', 'http_429', 'no_free_video_provider', 'no_verified_video_capacity', 'video_capacity_gate'], true),
    'dispatch_ms' => (int) ($result['dispatch_ms'] ?? 0),
    'error' => !empty($result['ok']) ? '' : rateb_video_message((string) ($result['code'] ?? 'provider'), $arabic),
    'code' => (string) ($result['code'] ?? ''),
    'message' => !empty($result['ok'])
        ? ($status === 'completed'
            ? ($arabic ? 'تم تجهيز الفيديو النهائي مع الصوت.' : 'Final video with audio is ready.')
            : ($arabic ? 'جارٍ توليد الفيديو مباشرة من فكرتك…' : 'Generating video directly from your idea…'))
        : '',
];
header('Content-Type: application/json; charset=utf-8');
echo json_encode($payload, JSON_UNESCAPED_UNICODE);
