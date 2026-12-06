<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/approval-billing.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed');
}
check_csrf();

$campaignId = (int) ($_POST['campaign_id'] ?? 0);
$userId = (int) $_SESSION['user_id'];
$wantsJson = ((string) ($_POST['format'] ?? '') === 'json')
    || str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');

$result = rateb_campaign_cancel_or_expire(db(), $campaignId, $userId, 'cancelled');

if ($wantsJson) {
    header('Content-Type: application/json; charset=utf-8');
    if (empty($result['ok'])) {
        $http = match ((string) ($result['code'] ?? 'invalid')) {
            'not_found' => 404,
            'already_settled', 'conflict' => 409,
            default => 422,
        };
        http_response_code($http);
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE);
    exit;
}

if (empty($result['ok']) && (string) ($result['code'] ?? '') === 'not_found') {
    http_response_code(404);
    exit(ui_language() === 'ar' ? 'الحملة غير موجودة.' : 'Campaign not found.');
}

if (empty($result['ok']) && (string) ($result['code'] ?? '') === 'already_settled') {
    header('Location: /campaign.php?id=' . $campaignId . '&cancel_error=settled#ready');
    exit;
}

header('Location: /campaign.php?id=' . $campaignId . '&cancelled=1#ready');
exit;
