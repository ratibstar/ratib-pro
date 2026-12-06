<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/library.php';
require_once __DIR__ . '/../watermark.php';
require_once __DIR__ . '/../campaign/approval-billing.php';
require_login();

$id = (int) ($_GET['id'] ?? 0);
$row = media_owned_row($id);
$userId = (int) ($_SESSION['user_id'] ?? 0);
$campaignId = (int) ($row['campaign_id'] ?? 0);

// Enforce strict campaign ownership on every media fetch.
$campStmt = db()->prepare('SELECT * FROM campaigns WHERE id = ? AND user_id = ? LIMIT 1');
$campStmt->execute([$campaignId, $userId]);
$campaign = $campStmt->fetch(PDO::FETCH_ASSOC);
if (!is_array($campaign)) {
    http_response_code(404);
    exit('Not found.');
}

$path = media_absolute_path($row);
$mime = (string) $row['mime'];
$kind = (string) ($row['kind'] ?? '');
$source = (string) ($row['source'] ?? '');
$allowed = [];
foreach (media_kind_mimes() as $map) {
    foreach ($map as $item => $extension) {
        $allowed[$item] = true;
    }
}
if (!isset($allowed[$mime]) || !is_file($path)) {
    http_response_code(404);
    exit('Not found.');
}

$download = (string) ($_GET['download'] ?? '') === '1';
$hasDeliverableAccess = rateb_campaign_has_deliverable_access($campaign);

// AI deliverables on unsettled campaigns: block original downloads and serve ONLY preview-quality watermarked media.
if ($source === 'ai' && !$hasDeliverableAccess) {
    if ($download) {
        http_response_code(403);
        exit(ui_language() === 'ar'
            ? 'اعتمد الحملة أولاً لتنزيل الملفات الأصلية عالية الجودة.'
            : 'Approve the campaign first to download original full-quality deliverables.');
    }

    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header('X-Rateb-Media-Mode: preview-watermarked');

    try {
        if ($kind === 'image') {
            $raw = (string) file_get_contents($path);
            $preview = rateb_preview_watermarked_image($raw);
            header('Content-Type: ' . $preview['mime']);
            header('Content-Length: ' . (string) strlen($preview['bytes']));
            header('Content-Disposition: inline; filename="preview.jpg"');
            echo $preview['bytes'];
            exit;
        }
        $previewAv = rateb_preview_watermarked_av_file($path, $kind, $campaignId, (int) $row['id']);
        header('Content-Type: ' . $previewAv['mime']);
        header('Content-Length: ' . (string) filesize($previewAv['path']));
        header('Content-Disposition: inline; filename="preview.' . ($kind === 'video' ? 'mp4' : 'mp3') . '"');
        readfile($previewAv['path']);
        exit;
    } catch (Throwable) {
        // Fail closed — never expose original unwatermarked master deliverables when preview rendering fails.
        http_response_code(403);
        exit('Preview unavailable.');
    }
}

$name = media_safe_download_name((string) $row['original_name'], pathinfo((string) $row['stored_name'], PATHINFO_EXTENSION));
$ascii = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?? 'media';
if ($ascii === '' || $ascii === '_') {
    $ascii = 'media';
}

header('X-Content-Type-Options: nosniff');
header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($path));
header('Cache-Control: private, no-store');
header(
    'Content-Disposition: ' . ($download ? 'attachment' : 'inline')
    . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name)
);
readfile($path);
exit;
