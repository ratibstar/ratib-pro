<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../campaign/approval-billing.php';
require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed');
}
check_csrf();

$campaignId = (int) ($_POST['campaign_id'] ?? 0);
$userId = (int) $_SESSION['user_id'];
$owned = db()->prepare('SELECT * FROM campaigns WHERE id = ? AND user_id = ?');
$owned->execute([$campaignId, $userId]);
$campaign = $owned->fetch();
if (!$campaign) {
    http_response_code(404);
    exit('Campaign not found.');
}
if (rateb_campaign_is_closed_for_preview($campaign)) {
    header('Location: /campaign.php?id=' . $campaignId . '#ready');
    exit;
}

$itemId = (int) ($_POST['id'] ?? 0);
if ((string) ($_POST['action'] ?? '') === 'delete' && $itemId > 0) {
    $delete = db()->prepare('DELETE FROM campaign_items WHERE id = ? AND campaign_id = ? AND user_id = ?');
    $delete->execute([$itemId, $campaignId, $userId]);
    rateb_campaign_touch_activity(db(), $campaignId, $userId);
    header('Location: /campaign.php?id=' . $campaignId . '#planner');
    exit;
}

$title = mb_substr(trim((string) ($_POST['title'] ?? '')), 0, 255);
$body = mb_substr(trim((string) ($_POST['body'] ?? '')), 0, 20000);
if ($title === '' || $body === '') {
    header('Location: /campaign.php?id=' . $campaignId . '#planner');
    exit;
}
$date = campaign_date_or_null((string) ($_POST['item_date'] ?? ''));
$planner = campaign_one_of((string) ($_POST['planner_status'] ?? 'draft'), planner_status_values(), 'draft');
$approval = campaign_one_of((string) ($_POST['approval_status'] ?? 'draft'), approval_status_values(), 'draft');

if ($itemId > 0) {
    $update = db()->prepare('UPDATE campaign_items SET title=?, body=?, item_date=?, planner_status=?, approval_status=? WHERE id=? AND campaign_id=? AND user_id=?');
    $update->execute([$title, $body, $date, $planner, $approval, $itemId, $campaignId, $userId]);
} else {
    $insert = db()->prepare('INSERT INTO campaign_items (campaign_id, user_id, title, body, item_date, planner_status, approval_status) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $insert->execute([$campaignId, $userId, $title, $body, $date, $planner, $approval]);
}
rateb_campaign_touch_activity(db(), $campaignId, $userId);
header('Location: /campaign.php?id=' . $campaignId . '#planner');
exit;
