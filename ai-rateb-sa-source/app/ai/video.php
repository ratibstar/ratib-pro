<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../plans.php';
require_once __DIR__ . '/../media/library.php';
require_once __DIR__ . '/../video/engine.php';
require_login();
rateb_feature_require('feature_ai_video');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed');
}
check_csrf();
session_write_close();

$campaign = media_owned_campaign((int) ($_POST['campaign_id'] ?? 0));
$arabic = ui_language() === 'ar';
$outputs = db()->prepare('SELECT output_type, content, approval_status FROM campaign_outputs WHERE campaign_id = ?');
$outputs->execute([(int) $campaign['id']]);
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
// Prefer newest AI images first (e.g. branded 278 over older plates).
$images = db()->prepare("SELECT * FROM campaign_media WHERE campaign_id = ? AND user_id = ? AND kind = 'image' ORDER BY id DESC");
$images->execute([(int) $campaign['id'], (int) $campaign['user_id']]);
$seconds = (int) ($_POST['seconds'] ?? 5);
$result = rateb_video_start(db(), $campaign, $strategy ?: [], $copy, $images->fetchAll(), $seconds);
$busy = rateb_video_registry_all_cooling_or_unavailable();
$payload = [
    'ok' => $result['ok'],
    'job_id' => $result['job_id'],
    'status' => $result['ok'] ? 'queued' : 'failed',
    'can_leave' => $result['ok'],
    'providers_busy' => $busy,
    'error' => $result['ok'] ? '' : rateb_video_message($result['code'], $arabic),
    'message' => $result['ok']
        ? ($busy
            ? rateb_video_message('provider_busy', $arabic)
            : ($arabic
                ? 'تم وضع الفيديو في قائمة الانتظار. يمكنك مغادرة الصفحة وسنُكمل في الخلفية.'
                : 'Your video job is queued. You can leave this page — we will continue in the background.'))
        : '',
];
header('Content-Type: application/json; charset=utf-8');
echo json_encode($payload, JSON_UNESCAPED_UNICODE);
