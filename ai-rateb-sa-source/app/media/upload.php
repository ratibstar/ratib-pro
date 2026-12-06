<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/library.php';
require_once __DIR__ . '/../campaign/approval-billing.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed');
}
$postedCampaign = (int) ($_POST['campaign_id'] ?? $_GET['campaign_id'] ?? 0);
if (($_POST['csrf_token'] ?? $_POST['csrf'] ?? '') === '' && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    media_redirect($postedCampaign, 'size');
}
check_csrf();
session_write_close();

$campaignId = (int) ($_POST['campaign_id'] ?? 0);
$kind = (string) ($_POST['kind'] ?? '');
$panel = (string) ($_POST['panel'] ?? $_GET['panel'] ?? '');
if (!isset(media_kind_mimes()[$kind])) {
    if ($panel === 'video') {
        $kind = 'video';
    } elseif ($panel === 'images') {
        $kind = 'image';
    } elseif ($panel === 'voice') {
        $kind = 'audio';
    }
}
try {
$campaign = media_owned_campaign($campaignId);
if (rateb_campaign_is_closed_for_preview($campaign)) {
    http_response_code(409);
    header('Location: /campaign.php?id=' . $campaignId . '#ready');
    exit;
}
if (!isset(media_kind_mimes()[$kind])) {
    media_redirect($campaignId, 'type');
}

$file = $_FILES['file'] ?? null;
if (!is_array($file) || !isset($file['error'], $file['tmp_name'], $file['size'])) {
    media_redirect($campaignId, 'upload');
}
if ((int) $file['error'] === UPLOAD_ERR_INI_SIZE || (int) $file['error'] === UPLOAD_ERR_FORM_SIZE) {
    media_redirect($campaignId, 'size');
}
if ((int) $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
    media_redirect($campaignId, 'upload');
}

$max = media_max_bytes($kind);
$size = (int) $file['size'];
if ($size < 1 || $size > $max) {
    media_redirect($campaignId, 'size');
}

$bytes = file_get_contents((string) $file['tmp_name']);
if ($bytes === false || strlen($bytes) !== $size) {
    media_redirect($campaignId, 'upload');
}
if (media_reject_active_content($bytes)) {
    media_redirect($campaignId, 'type');
}
$mime = media_detect_mime($bytes, $kind);
if ($kind === 'video') {
    $existing = db()->prepare('SELECT COUNT(*) FROM campaign_media WHERE campaign_id = ? AND user_id = ? AND kind = ?');
    $existing->execute([$campaignId, (int) $campaign['user_id'], 'video']);
    if ((int) $existing->fetchColumn() >= 1) {
        media_redirect($campaignId, 'video_one');
    }
    if ($mime === null && rateb_looks_like_video($bytes)) {
        $mime = str_starts_with($bytes, "\x1A\x45\xDF\xA3") ? 'video/webm' : 'video/mp4';
    }
    if ($mime === null || !isset(media_kind_mimes()['video'][$mime])) {
        media_redirect($campaignId, 'type');
    }
} elseif ($mime === null) {
    media_redirect($campaignId, 'type');
}

try {
    media_store_bytes($campaign, $kind, 'upload', (string) ($file['name'] ?? ''), $mime, $bytes);
    rateb_campaign_touch_activity(db(), $campaignId, (int) $campaign['user_id']);
} catch (Throwable $error) {
    media_redirect($campaignId, 'upload');
}
media_redirect($campaignId);
} catch (Throwable $error) {
    media_redirect($campaignId > 0 ? $campaignId : $postedCampaign, 'upload');
}

function rateb_looks_like_video(string $bytes): bool
{
    if (strlen($bytes) < 12) {
        return false;
    }
    if (substr($bytes, 4, 4) === 'ftyp' || str_starts_with($bytes, "\x1A\x45\xDF\xA3")) {
        return true;
    }
    $mime = strtolower((string) (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes));
    return str_starts_with($mime, 'video/');
}
