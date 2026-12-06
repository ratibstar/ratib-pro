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
$idempotencyKey = trim((string) ($_POST['idempotency_key'] ?? ($_SERVER['HTTP_X_IDEMPOTENCY_KEY'] ?? '')));
$wantsJson = ((string) ($_POST['format'] ?? '') === 'json')
    || str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');

try {
    $result = rateb_campaign_approve_settle(db(), $campaignId, $userId, $idempotencyKey);
} catch (PDOException $e) {
    if (!rateb_db_is_deadlock($e) && !rateb_db_is_lock_wait_timeout($e)) {
        throw $e;
    }
    if (db()->inTransaction()) {
        db()->rollBack();
    }
    // Nothing was charged or settled; resending the same approval is safe (idempotent).
    $busyMessage = 'النظام مشغول مؤقتاً، أعد المحاولة.';
    http_response_code(503);
    header('Retry-After: 2');
    if ($wantsJson) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'busy_retry', 'message' => $busyMessage], JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><title>busy_retry</title></head><body><p>'
        . e($busyMessage) . '</p><p><a href="/campaign.php?id=' . $campaignId . '#ready">'
        . e(ui_language() === 'ar' ? 'العودة إلى الحملة' : 'Back to campaign') . '</a></p></body></html>';
    exit;
}

if (!empty($result['ok']) && empty($result['duplicate'])) {
    $campStmt = db()->prepare('SELECT title, product_name FROM campaigns WHERE id = ? AND user_id = ? LIMIT 1');
    $campStmt->execute([$campaignId, $userId]);
    $camp = $campStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    require_once __DIR__ . '/../notify/events.php';
    if (function_exists('rateb_notify_campaign_ready')) {
        try {
            rateb_notify_campaign_ready(
                db(),
                $userId,
                $campaignId,
                (string) ($camp['title'] ?? $camp['product_name'] ?? 'Campaign')
            );
        } catch (Throwable $e) {
            // Notifications never undo an already committed financial settlement.
        }
    }
}

if ($wantsJson) {
    header('Content-Type: application/json; charset=utf-8');
    if (empty($result['ok'])) {
        $http = match ((string) ($result['code'] ?? 'invalid')) {
            'not_found' => 404,
            'credits' => 402,
            'not_ready', 'generation_in_progress', 'campaign_cancelled', 'campaign_expired', 'conflict' => 409,
            default => 422,
        };
        http_response_code($http);
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!empty($result['ok'])) {
    header('Location: /campaign.php?id=' . $campaignId . '&approved=1#ready');
    exit;
}

$code = (string) ($result['code'] ?? 'invalid');
if ($code === 'not_found') {
    http_response_code(404);
    exit(ui_language() === 'ar' ? 'الحملة غير موجودة.' : 'Campaign not found.');
}
if ($code === 'credits') {
    header('Location: /campaign.php?id=' . $campaignId . '&approve_error=credits#ready');
    exit;
}
if (in_array($code, ['campaign_cancelled', 'campaign_expired', 'generation_in_progress'], true)) {
    header('Location: /campaign.php?id=' . $campaignId . '&approve_error=' . rawurlencode($code) . '#ready');
    exit;
}
header('Location: /campaign.php?id=' . $campaignId . '&ready_error=1#ready');
exit;
