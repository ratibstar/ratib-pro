<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../plans.php';
require_once __DIR__ . '/../campaign/approval-billing.php';
require_once __DIR__ . '/runware/customer.php';
require_login();
header('Content-Type: application/json; charset=utf-8');
rateb_feature_require('feature_ai_copy');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}
$csrf = (string) ($_POST['csrf'] ?? $_POST['csrf_token'] ?? '');
$expected = (string) ($_SESSION['csrf_token'] ?? $_SESSION['csrf'] ?? '');
if ($expected === '' || !hash_equals($expected, $csrf)) {
    http_response_code(419);
    echo json_encode(['error' => 'Invalid request']);
    exit;
}

$id = (int) ($_POST['campaign_id'] ?? 0);
$userId = (int) $_SESSION['user_id'];
$lockCheck = rateb_campaign_lock_for_generation(db(), $id, $userId);
if (!$lockCheck['ok']) {
    http_response_code($lockCheck['code'] === 'not_found' ? 404 : 409);
    echo json_encode([
        'error' => $lockCheck['code'] === 'not_found' ? 'Campaign not found' : 'Campaign is approved or closed.',
        'code' => $lockCheck['code'],
    ]);
    exit;
}
$campaign = $lockCheck['campaign'];

$gate = rateb_usage_begin(db(), $userId, $id, 'variation');
if (!$gate['ok']) {
    rateb_deny((string) $gate['code']);
}
$decision = rateb_output_language(db(), $campaign);
$languageInstruction = $decision['instruction'];
$prompt = "Create another marketing variation. Return valid JSON with English keys only: strategy, ad_copy, social_posts, whatsapp, product_description, video_ideas, voiceover, content_plan_7_days. {$languageInstruction} Campaign title: {$campaign['title']}. Product/service: {$campaign['product_name']}. Description: {$campaign['description']}. Price: {$campaign['price']}. Target customer: {$campaign['target_customer']}." . campaign_brand_context(db(), $userId, $campaign) . ' Write a distinct variation. Do not include markdown fences.';

$attemptId = rateb_new_provider_attempt_id('variation');
$resp = rateb_runware_customer_generate('text', [
    'user_id' => $userId,
    'system' => 'You are RATEB AI, a professional marketing campaign generator. Return JSON only.',
    'prompt' => $prompt,
    'tier' => 'default',
]);
$httpOk = !empty($resp['ok']);

rateb_record_preview_expense(db(), [
    'user_id' => $userId,
    'campaign_id' => $id,
    'usage_id' => (int) $gate['id'],
    'stage' => 'variation',
    'provider' => 'runware',
    'model' => (string) (($resp['detail']['air_id'] ?? '') ?: 'runware'),
    'units' => 1,
    'attempt_status' => $httpOk ? 'succeeded' : 'failed',
    'cost_basis' => 'estimated',
    'idempotency_key' => 'preview_variation:' . $id . ':' . $attemptId,
]);

if (!$httpOk) {
    rateb_usage_finish(db(), (int) $gate['id'], 'failed');
    http_response_code(502);
    echo json_encode(['error' => 'AI provider request failed.']);
    exit;
}

$resultBag = is_array($resp['result'] ?? null) ? $resp['result'] : [];
$result = is_array($resultBag['json'] ?? null) ? $resultBag['json'] : null;
$content = is_string($resultBag['text'] ?? null) ? (string) $resultBag['text'] : '';
if (!is_array($result) && $content !== '') {
    $result = json_decode($content, true);
    if (!is_array($result) && preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $content, $fenced) === 1) {
        $result = json_decode($fenced[1], true);
    }
    if (!is_array($result) && preg_match('/(\{.*\})/s', $content, $braced) === 1) {
        $result = json_decode($braced[1], true);
    }
}
if (is_array($result) && count($result) === 1) {
    $only = reset($result);
    if (is_array($only) && isset($only['strategy'])) {
        $result = $only;
    }
}
if (!is_array($result)) {
    $result = ['strategy' => $content !== '' ? $content : 'unavailable'];
}

$pdo = db();
$pdo->beginTransaction();
try {
    if (!rateb_campaign_can_commit_generation($pdo, $id, $userId)) {
        $pdo->rollBack();
        rateb_usage_finish($pdo, (int) $gate['id'], 'failed');
        http_response_code(409);
        echo json_encode(['error' => 'Campaign is approved or closed.', 'code' => 'campaign_closed']);
        exit;
    }
    $label = 'AI ' . gmdate('Y-m-d H:i:s');
    $insert = $pdo->prepare('INSERT INTO campaign_variations (campaign_id, user_id, label, output_type, content) VALUES (?, ?, ?, ?, ?)');
    foreach ($result as $type => $value) {
        $insert->execute([
            $id,
            $userId,
            $label,
            mb_substr((string) $type, 0, 64),
            is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE),
        ]);
    }
    rateb_campaign_touch_activity($pdo, $id, $userId);
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    rateb_usage_finish($pdo, (int) $gate['id'], 'failed');
    http_response_code(500);
    echo json_encode(['error' => 'Could not store variation.']);
    exit;
}

rateb_usage_finish($pdo, (int) $gate['id'], 'completed');
echo json_encode(['ok' => true, 'redirect' => '/campaign.php?id=' . $id . '#variations'], JSON_UNESCAPED_UNICODE);
