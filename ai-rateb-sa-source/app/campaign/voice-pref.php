<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../plans.php';
require_once __DIR__ . '/approval-billing.php';
require_once __DIR__ . '/../ai/voice-catalog.php';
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

$source = rateb_voice_catalog_normalize_source($_POST['voice_source'] ?? $_POST['source'] ?? '');
$gender = rateb_voice_catalog_normalize_gender($_POST['gender'] ?? '');
$voiceId = preg_replace('/[^a-zA-Z0-9_\-.]/', '', (string) ($_POST['voice_id'] ?? '')) ?? '';

// Preference save may keep an unavailable voice as a draft choice, but never remaps it.
$voice = $voiceId !== '' ? rateb_voice_catalog_find($voiceId, true) : null;
if ($source === '' || $gender === '' || $voiceId === '' || $voice === null) {
    http_response_code(422);
    echo json_encode([
        'ok' => false,
        'error' => 'selection',
        'detail' => ui_language() === 'ar'
            ? 'اختر المصدر والجنس والصوت. لن نبدّل اختيارك تلقائياً.'
            : 'Choose source, gender, and voice. Selection will not be changed automatically.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
if ((string) ($voice['source'] ?? '') !== $source) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'source_mismatch'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (rateb_voice_catalog_normalize_gender($voice['gender'] ?? '') !== $gender) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'gender_mismatch'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (!(bool) ($voice['enabled'] ?? true) || !(bool) ($voice['customer_visible'] ?? true)) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'voice_disabled'], JSON_UNESCAPED_UNICODE);
    exit;
}

$brief = db()->prepare('SELECT id FROM campaign_briefs WHERE campaign_id = ? AND user_id = ? LIMIT 1');
$brief->execute([$campaignId, $userId]);
$row = $brief->fetch();
if (!$row) {
    db()->prepare('INSERT INTO campaign_briefs (campaign_id, user_id, product, description, audience, objective, campaign_language, resolved_language, voice_gender, voice_id, voice_source) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$campaignId, $userId, '', '', '', '', 'ar', 'ar', $gender, $voiceId, $source]);
    $briefId = (int) db()->lastInsertId();
} else {
    $briefId = (int) $row['id'];
    db()->prepare('UPDATE campaign_briefs SET voice_gender = ?, voice_id = ?, voice_source = ?, updated_at = NOW() WHERE id = ? AND user_id = ?')
        ->execute([$gender, $voiceId, $source, $briefId, $userId]);
}
rateb_campaign_touch_activity(db(), $campaignId, $userId);

echo json_encode([
    'ok' => true,
    'gender' => $gender,
    'voice_id' => $voiceId,
    'voice_source' => $source,
    'provider' => (string) ($voice['provider'] ?? ''),
], JSON_UNESCAPED_UNICODE);
