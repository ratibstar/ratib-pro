<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../plans.php';
require_once __DIR__ . '/../media/library.php';
require_once __DIR__ . '/../video/engine.php';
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
$durationPack = rateb_video_parse_campaign_seconds($_POST['seconds'] ?? null);
if (empty($durationPack['ok'])) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(422);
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
$sceneCount = count(rateb_video_provider_scene_seconds($seconds));
$cuePack = rateb_campaign_sfx_parse_request_cues($_POST['sfx_cue'] ?? [], max(1, $sceneCount));
if (empty($cuePack['ok'])) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(422);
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
$result = rateb_video_start(db(), $campaign, $strategy ?: [], $copy, $images->fetchAll(), $seconds, $cuePack['cues']);
$status = (string) ($result['status'] ?? ($result['ok'] ? 'processing' : 'failed'));
$payload = [
    'ok' => $result['ok'],
    'job_id' => $result['job_id'],
    'status' => $status,
    'can_leave' => $result['ok'] && $status === 'processing',
    'providers_busy' => !$result['ok'] && in_array((string) ($result['code'] ?? ''), ['provider_busy', 'http_429', 'no_free_video_provider', 'no_verified_video_capacity'], true),
    'dispatch_ms' => (int) ($result['dispatch_ms'] ?? 0),
    'error' => $result['ok'] ? '' : rateb_video_message($result['code'], $arabic),
    'message' => $result['ok']
        ? (
            $status === 'completed'
                ? ($arabic ? 'تم تجهيز الفيديو وهو جاهز للمعاينة.' : 'Your video is ready to preview.')
                : ($arabic ? 'جارٍ تجهيز الفيديو الآن…' : 'Preparing your video now…')
        )
        : '',
];
header('Content-Type: application/json; charset=utf-8');
echo json_encode($payload, JSON_UNESCAPED_UNICODE);
