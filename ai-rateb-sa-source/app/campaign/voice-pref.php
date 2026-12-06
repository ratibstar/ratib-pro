<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../plans.php';
require_once __DIR__ . '/approval-billing.php';
require_login();

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method'], JSON_UNESCAPED_UNICODE);
    exit;
}

$csrf = (string) ($_POST['csrf'] ?? $_POST['csrf_token'] ?? '');
$expected = (string) ($_SESSION['csrf_token'] ?? $_SESSION['csrf'] ?? '');
if ($expected === '' || !hash_equals($expected, $csrf)) {
    http_response_code(419);
    echo json_encode(['ok' => false, 'error' => 'csrf'], JSON_UNESCAPED_UNICODE);
    exit;
}

$campaignId = (int) ($_POST['campaign_id'] ?? 0);
$userId = (int) $_SESSION['user_id'];
$owned = db()->prepare('SELECT * FROM campaigns WHERE id = ? AND user_id = ?');
$owned->execute([$campaignId, $userId]);
$campaign = $owned->fetch();
if (!$campaign) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'missing'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (rateb_campaign_is_closed_for_preview($campaign)) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => 'campaign_closed'], JSON_UNESCAPED_UNICODE);
    exit;
}

$gender = strtolower(trim((string) ($_POST['gender'] ?? '')));
if ($gender === 'f') {
    $gender = 'female';
}
if ($gender === 'm') {
    $gender = 'male';
}
if ($gender !== 'female' && $gender !== 'male') {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'gender'], JSON_UNESCAPED_UNICODE);
    exit;
}

$voiceId = preg_replace('/[^a-zA-Z0-9_\-.]/', '', (string) ($_POST['voice_id'] ?? '')) ?? '';
if ($voiceId === '') {
    $voiceId = $gender === 'female' ? 'hamsa_ksa_hiba' : 'hamsa_ksa_fahd';
}
if ($gender === 'female' && (stripos($voiceId, 'seraj') !== false || stripos($voiceId, 'fahd') !== false)) {
    $voiceId = 'hamsa_ksa_hiba';
}
if ($gender === 'male' && (stripos($voiceId, 'nouf') !== false || stripos($voiceId, 'hiba') !== false)) {
    $voiceId = 'hamsa_ksa_fahd';
}

$brief = db()->prepare('SELECT id FROM campaign_briefs WHERE campaign_id = ? AND user_id = ? LIMIT 1');
$brief->execute([$campaignId, $userId]);
$row = $brief->fetch();
if (!$row) {
    // Ensure prefs can save even if the brief row was never created yet.
    db()->prepare('INSERT INTO campaign_briefs (campaign_id, user_id, product, description, audience, objective, campaign_language, resolved_language, voice_gender, voice_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$campaignId, $userId, '', '', '', '', 'ar', 'ar', $gender, $voiceId]);
    $briefId = (int) db()->lastInsertId();
} else {
    $briefId = (int) $row['id'];
    db()->prepare('UPDATE campaign_briefs SET voice_gender = ?, voice_id = ?, updated_at = NOW() WHERE id = ? AND user_id = ?')
        ->execute([$gender, $voiceId, $briefId, $userId]);
}
rateb_campaign_touch_activity(db(), $campaignId, $userId);

echo json_encode([
    'ok' => true,
    'gender' => $gender,
    'voice_id' => $voiceId,
], JSON_UNESCAPED_UNICODE);
