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

$outputs = db()->prepare('SELECT output_type, content FROM campaign_outputs WHERE campaign_id = ? ORDER BY id');
$outputs->execute([$campaignId]);
$rows = $outputs->fetchAll();
if ($rows) {
    $label = 'Saved ' . gmdate('Y-m-d H:i');
    $insert = db()->prepare('INSERT INTO campaign_variations (campaign_id, user_id, label, output_type, content) VALUES (?, ?, ?, ?, ?)');
    foreach ($rows as $row) {
        $insert->execute([
            $campaignId,
            $userId,
            $label,
            mb_substr((string) $row['output_type'], 0, 64),
            (string) $row['content'],
        ]);
    }
    rateb_campaign_touch_activity(db(), $campaignId, $userId);
}
header('Location: /campaign.php?id=' . $campaignId . '#variations');
exit;
