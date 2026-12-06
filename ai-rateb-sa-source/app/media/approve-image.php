<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/library.php';
require_login();

// Retired legacy per-item charging endpoint. Campaigns are charged only once, by
// rateb_campaign_approve_settle() behind the campaign approval button; this endpoint must never
// debit points or rename held media to paid.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed');
}
check_csrf();

$row = media_owned_row((int) ($_POST['id'] ?? 0));
media_redirect((int) $row['campaign_id']);
