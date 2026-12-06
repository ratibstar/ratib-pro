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
check_csrf();

$id = (int) ($_POST['id'] ?? 0);
$userId = (int) $_SESSION['user_id'];
$row = media_owned_row($id);
$campaignId = (int) $row['campaign_id'];
$campaign = media_owned_campaign($campaignId);

// Never mutate media on approved, settled, historically paid, cancelled, or expired campaigns.
if (rateb_campaign_is_closed_for_preview($campaign)) {
    http_response_code(409);
    header('Location: /campaign.php?id=' . $campaignId . '#ready');
    exit;
}

$path = media_absolute_path($row);
$kind = (string) ($row['kind'] ?? '');
db()->prepare('DELETE FROM campaign_media WHERE id = ? AND user_id = ?')->execute([$id, $userId]);
if (is_file($path)) {
    unlink($path);
}
// Clearing the last AI voice recording unlocks gender/voice selection for a clean retry.
if ($kind === 'audio') {
    $left = db()->prepare("SELECT COUNT(*) FROM campaign_media WHERE campaign_id = ? AND kind = 'audio'");
    $left->execute([$campaignId]);
    if ((int) $left->fetchColumn() === 0) {
        db()->prepare("DELETE FROM campaign_outputs WHERE campaign_id = ? AND output_type = 'voice_selection'")->execute([$campaignId]);
    }
}
rateb_campaign_touch_activity(db(), $campaignId, $userId);
media_redirect($campaignId);
