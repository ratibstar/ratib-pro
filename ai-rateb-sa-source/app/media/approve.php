<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../plans.php';
require_once __DIR__ . '/../campaign/approval-billing.php';
require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed');
}
check_csrf();

$id = (int) ($_POST['id'] ?? 0);
$userId = (int) $_SESSION['user_id'];
$stmt = db()->prepare("SELECT id, campaign_id, kind, source, approval_status FROM campaign_media WHERE id = ? AND user_id = ? AND kind = 'image'");
$stmt->execute([$id, $userId]);
$media = $stmt->fetch();
if (!$media) {
    http_response_code(404);
    exit(ui_language() === 'ar' ? 'الصورة غير موجودة.' : 'Image not found.');
}
$campaignId = (int) $media['campaign_id'];
$campStmt = db()->prepare('SELECT * FROM campaigns WHERE id = ? AND user_id = ? LIMIT 1');
$campStmt->execute([$campaignId, $userId]);
$campaign = $campStmt->fetch() ?: null;
if (!$campaign) {
    http_response_code(404);
    exit(ui_language() === 'ar' ? 'الحملة غير موجودة.' : 'Campaign not found.');
}
$back = '/campaign.php?id=' . $campaignId . '#images';
if (rateb_campaign_is_closed_for_preview($campaign) || (string) ($media['approval_status'] ?? '') === 'approved') {
    header('Location: ' . $back);
    exit;
}

// Selecting a preview image inside the campaign workspace NEVER deducts customer points.
// Customer points are deducted atomically only upon final campaign approval.
db()->prepare("UPDATE campaign_media SET approval_status = 'approved' WHERE id = ? AND user_id = ?")->execute([$id, $userId]);
rateb_campaign_touch_activity(db(), $campaignId, $userId);
header('Location: ' . $back);
exit;
