<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_login();

// Retired legacy per-item charging endpoint. Campaigns are charged only once, by
// rateb_campaign_approve_settle() behind the campaign approval button; this endpoint must never
// debit points, approve outputs, or mark videos approved.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed');
}
check_csrf();

$campaignId = (int) ($_POST['campaign_id'] ?? 0);
header('Location: ' . ($campaignId > 0 ? '/campaign.php?id=' . $campaignId . '#ready' : '/dashboard'));
exit;
