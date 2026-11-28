<?php
declare(strict_types=1);

/**
 * Concurrent multi-customer claim simulation against live DB (no provider calls).
 * Inserts temporary queued jobs for synthetic users, claims a batch, asserts fairness, deletes rows.
 */

require '/home/admin/.secrets/rateb-ai-env.php';
require dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/video/engine.php';

$pdo = db();
$marker = 'fairness-test-' . bin2hex(random_bytes(4));
$userA = 910001;
$userB = 910002;
$campA = 910001;
$campB = 910002;

$pdo->prepare(
    "INSERT INTO video_jobs (campaign_id, user_id, status, provider, storyboard, usage_id, watermark, approval_status, attempts)
     VALUES (?, ?, 'queued', 'free_chain', ?, 0, 0, 'draft', 0)"
)->execute([$campA, $userA, json_encode([['scene' => 1, 'marker' => $marker, 'status' => 'queued']], JSON_UNESCAPED_UNICODE)]);
$idA1 = (int) $pdo->lastInsertId();
$pdo->prepare(
    "INSERT INTO video_jobs (campaign_id, user_id, status, provider, storyboard, usage_id, watermark, approval_status, attempts)
     VALUES (?, ?, 'queued', 'free_chain', ?, 0, 0, 'draft', 0)"
)->execute([$campA, $userA, json_encode([['scene' => 1, 'marker' => $marker, 'status' => 'queued']], JSON_UNESCAPED_UNICODE)]);
$idA2 = (int) $pdo->lastInsertId();
$pdo->prepare(
    "INSERT INTO video_jobs (campaign_id, user_id, status, provider, storyboard, usage_id, watermark, approval_status, attempts)
     VALUES (?, ?, 'queued', 'free_chain', ?, 0, 0, 'draft', 0)"
)->execute([$campB, $userB, json_encode([['scene' => 1, 'marker' => $marker, 'status' => 'queued']], JSON_UNESCAPED_UNICODE)]);
$idB1 = (int) $pdo->lastInsertId();

$claimed = rateb_video_queue_claim($pdo, 5);
$users = [];
foreach ($claimed as $job) {
    $uid = (int) $job['user_id'];
    $users[$uid] = ($users[$uid] ?? 0) + 1;
}

$pdo->exec('DELETE FROM video_jobs WHERE id IN (' . implode(',', [$idA1, $idA2, $idB1]) . ')');

$ok = isset($users[$userA], $users[$userB])
    && (int) $users[$userA] <= 1
    && (int) $users[$userB] <= 1
    && count($claimed) >= 2;

echo json_encode([
    'ok' => $ok,
    'claimed' => array_map(static fn ($j) => ['id' => (int) $j['id'], 'user_id' => (int) $j['user_id']], $claimed),
    'per_user' => $users,
    'marker' => $marker,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
exit($ok ? 0 : 2);
