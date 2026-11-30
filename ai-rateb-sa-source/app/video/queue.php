<?php
declare(strict_types=1);

/**
 * Customer video job queue helpers (separate from provider capacity).
 * Fair scheduling + lock claiming so one user cannot monopolize the worker.
 */

function rateb_video_queue_max_attempts(): int
{
    return 24;
}

function rateb_video_queue_worker_batch(): int
{
    return 5;
}

function rateb_video_queue_per_user_cap(): int
{
    return 1;
}

/**
 * Legacy soft-wait: queued + provider_busy/http_429 + no provider task_id.
 * These must never be claimed or left queued indefinitely.
 */
function rateb_video_queue_row_is_legacy_soft(array $job): bool
{
    $status = (string) ($job['status'] ?? '');
    $error = (string) ($job['error_code'] ?? '');
    if ($status !== 'queued' || !in_array($error, ['provider_busy', 'http_429'], true)) {
        return false;
    }
    if (function_exists('rateb_video_storyboard_has_task')) {
        return !rateb_video_storyboard_has_task($job);
    }
    $scenes = json_decode((string) ($job['storyboard'] ?? ''), true);
    if (!is_array($scenes)) {
        return true;
    }
    foreach ($scenes as $scene) {
        if (is_array($scene) && trim((string) ($scene['task_id'] ?? '')) !== '') {
            return false;
        }
    }
    return true;
}

/**
 * True when this job (or its campaign) has a completed video_storyboard charge
 * that has not already been refunded.
 */
function rateb_video_queue_job_was_charged(PDO $pdo, array $job): bool
{
    $usageId = (int) ($job['usage_id'] ?? 0);
    $userId = (int) ($job['user_id'] ?? 0);
    $campaignId = (int) ($job['campaign_id'] ?? 0);
    if ($userId < 1) {
        return false;
    }
    if ($usageId > 0) {
        $u = $pdo->prepare(
            "SELECT id, credits_deducted FROM usage_events
             WHERE id = ? AND user_id = ? AND operation = 'video_storyboard'
               AND status = 'completed' AND credits_deducted > 0 LIMIT 1"
        );
        $u->execute([$usageId, $userId]);
        $row = $u->fetch(PDO::FETCH_ASSOC);
        if (is_array($row) && (int) ($row['credits_deducted'] ?? 0) > 0) {
            $key = 'video_storyboard_charge:' . (int) $row['id'] . ':refund';
            $taken = $pdo->prepare('SELECT id FROM usage_events WHERE idempotency_key = ? LIMIT 1');
            $taken->execute([$key]);
            return $taken->fetchColumn() === false;
        }
    }
    if ($campaignId < 1) {
        return false;
    }
    $c = $pdo->prepare(
        "SELECT id, credits_deducted FROM usage_events
         WHERE user_id = ? AND campaign_id = ? AND operation = 'video_storyboard'
           AND status = 'completed' AND credits_deducted > 0
         ORDER BY id DESC LIMIT 5"
    );
    $c->execute([$userId, $campaignId]);
    foreach ($c->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = 'video_storyboard_charge:' . (int) $row['id'] . ':refund';
        $taken = $pdo->prepare('SELECT id FROM usage_events WHERE idempotency_key = ? LIMIT 1');
        $taken->execute([$key]);
        if ($taken->fetchColumn() === false && (int) ($row['credits_deducted'] ?? 0) > 0) {
            return true;
        }
    }
    return false;
}

/**
 * Terminalize a legacy soft-wait job. Never creates provider tasks.
 * Refunds exactly once only when a verified unrefunded charge exists.
 *
 * @return array{closed:bool,refunded:bool,code:string,job_id:int}
 */
function rateb_video_queue_close_legacy_soft(PDO $pdo, array $job): array
{
    $jobId = (int) ($job['id'] ?? 0);
    $userId = (int) ($job['user_id'] ?? 0);
    $code = 'legacy_soft_queue';
    $result = ['closed' => false, 'refunded' => false, 'code' => $code, 'job_id' => $jobId];
    if ($jobId < 1 || $userId < 1 || !rateb_video_queue_row_is_legacy_soft($job)) {
        return $result;
    }

    $charged = rateb_video_queue_job_was_charged($pdo, $job);
    $usageId = (int) ($job['usage_id'] ?? 0);

    $update = $pdo->prepare(
        "UPDATE video_jobs
         SET status = 'failed',
             error_code = ?,
             lock_token = NULL,
             locked_until = NULL
         WHERE id = ? AND user_id = ? AND status = 'queued' AND error_code IN ('provider_busy', 'http_429')"
    );
    $update->execute([$code, $jobId, $userId]);
    if ($update->rowCount() !== 1) {
        return $result;
    }
    $result['closed'] = true;

    if ($usageId > 0 && function_exists('rateb_usage_finish')) {
        rateb_usage_finish($pdo, $usageId, 'failed');
    }

    if ($charged && function_exists('rateb_refund_credits')) {
        $result['refunded'] = rateb_refund_credits(
            $userId,
            'video_storyboard',
            (int) ($job['campaign_id'] ?? 0) ?: null
        );
    }

    if (function_exists('rateb_video_free_audit_write')) {
        rateb_video_free_audit_write([
            'event' => 'legacy_soft_queue_closed',
            'job_id' => $jobId,
            'user_id' => $userId,
            'campaign_id' => (int) ($job['campaign_id'] ?? 0),
            'usage_id' => $usageId,
            'charged' => $charged,
            'refunded' => $result['refunded'],
            'error_code' => $code,
            'note' => 'Terminalized soft-wait; no provider retry',
        ]);
    }

    return $result;
}

/**
 * Claim due jobs fairly across users.
 *
 * @return list<array<string,mixed>>
 */
function rateb_video_queue_claim(PDO $pdo, int $limit = 5): array
{
    $limit = max(1, min(20, $limit));
    $token = bin2hex(random_bytes(16));
    $now = gmdate('Y-m-d H:i:s');
    $candidatesStmt = $pdo->prepare(
        "SELECT id, user_id, campaign_id, status, attempts, locked_until, created_at, error_code, usage_id, storyboard
         FROM video_jobs
         WHERE status IN ('queued', 'processing')
           AND (locked_until IS NULL OR locked_until <= ?)
         ORDER BY created_at ASC, id ASC
         LIMIT 40"
    );
    $candidatesStmt->execute([$now]);
    $candidates = $candidatesStmt->fetchAll(PDO::FETCH_ASSOC);
    if ($candidates === []) {
        return [];
    }

    $perUser = [];
    $claimed = [];
    foreach ($candidates as $row) {
        $userId = (int) ($row['user_id'] ?? 0);
        if ($userId < 1) {
            continue;
        }
        // Soft-wait rows: terminalize once (no claim, no provider retry).
        if (rateb_video_queue_row_is_legacy_soft($row)) {
            rateb_video_queue_close_legacy_soft($pdo, $row);
            continue;
        }
        if ((int) ($perUser[$userId] ?? 0) >= rateb_video_queue_per_user_cap()) {
            continue;
        }
        if ((int) ($row['attempts'] ?? 0) >= rateb_video_queue_max_attempts()) {
            continue;
        }
        $lockUntil = gmdate('Y-m-d H:i:s', time() + 180);
        $claim = $pdo->prepare(
            "UPDATE video_jobs
             SET lock_token = ?, locked_until = ?
             WHERE id = ?
               AND status IN ('queued', 'processing')
               AND (locked_until IS NULL OR locked_until <= ?)"
        );
        $now = gmdate('Y-m-d H:i:s');
        $claim->execute([$token, $lockUntil, (int) $row['id'], $now]);
        if ($claim->rowCount() !== 1) {
            continue;
        }
        $full = $pdo->prepare('SELECT * FROM video_jobs WHERE id = ?');
        $full->execute([(int) $row['id']]);
        $job = $full->fetch(PDO::FETCH_ASSOC);
        if (is_array($job)) {
            // Defense: never return a soft-wait as claimed.
            if (rateb_video_queue_row_is_legacy_soft($job)) {
                rateb_video_queue_close_legacy_soft($pdo, $job);
                continue;
            }
            $claimed[] = $job;
            $perUser[$userId] = (int) ($perUser[$userId] ?? 0) + 1;
        }
        if (count($claimed) >= $limit) {
            break;
        }
    }
    return $claimed;
}

function rateb_video_queue_release(PDO $pdo, int $jobId, string $lockToken): void
{
    $pdo->prepare(
        "UPDATE video_jobs SET lock_token = NULL
         WHERE id = ? AND lock_token = ?"
    )->execute([$jobId, $lockToken]);
}

/**
 * Soft-defer a job after transient provider pressure. No refund / no failed status.
 */
function rateb_video_queue_defer(PDO $pdo, array $job, string $code, int $backoffSeconds): void
{
    $attempts = (int) ($job['attempts'] ?? 0) + 1;
    $backoffSeconds = max(30, min(7200, $backoffSeconds));
    $pdo->prepare(
        "UPDATE video_jobs
         SET status = 'queued',
             error_code = ?,
             attempts = ?,
             lock_token = NULL,
             locked_until = DATE_ADD(NOW(), INTERVAL ? SECOND)
         WHERE id = ? AND user_id = ? AND status IN ('queued', 'processing')"
    )->execute([
        $code,
        $attempts,
        $backoffSeconds,
        (int) $job['id'],
        (int) $job['user_id'],
    ]);
}

function rateb_video_queue_active_for_campaign(PDO $pdo, int $campaignId, int $userId): ?array
{
    $stmt = $pdo->prepare(
        "SELECT * FROM video_jobs
         WHERE campaign_id = ? AND user_id = ? AND status IN ('queued', 'processing')
         ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([$campaignId, $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

function rateb_video_queue_completed_for_campaign(PDO $pdo, int $campaignId, int $userId): ?array
{
    $stmt = $pdo->prepare(
        "SELECT * FROM video_jobs
         WHERE campaign_id = ? AND user_id = ? AND status = 'completed' AND output_media_id IS NOT NULL
         ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([$campaignId, $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}
