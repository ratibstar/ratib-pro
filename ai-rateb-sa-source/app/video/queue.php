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
 * Claim due jobs fairly across users.
 *
 * @return list<array<string,mixed>>
 */
function rateb_video_queue_claim(PDO $pdo, int $limit = 5): array
{
    $limit = max(1, min(20, $limit));
    $token = bin2hex(random_bytes(16));
    $candidates = $pdo->query(
        "SELECT id, user_id, campaign_id, status, attempts, locked_until, created_at, error_code
         FROM video_jobs
         WHERE status IN ('queued', 'processing')
           AND (locked_until IS NULL OR locked_until <= NOW())
         ORDER BY created_at ASC, id ASC
         LIMIT 40"
    )->fetchAll(PDO::FETCH_ASSOC);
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
        // Never claim legacy soft-wait rows (queued + provider_busy, no provider task).
        // Those are preserved for investigation and are not customer-facing retries.
        $err = (string) ($row['error_code'] ?? '');
        if ((string) ($row['status'] ?? '') === 'queued' && in_array($err, ['provider_busy', 'http_429'], true)) {
            continue;
        }
        if ((int) ($perUser[$userId] ?? 0) >= rateb_video_queue_per_user_cap()) {
            continue;
        }
        if ((int) ($row['attempts'] ?? 0) >= rateb_video_queue_max_attempts()) {
            continue;
        }
        $claim = $pdo->prepare(
            "UPDATE video_jobs
             SET lock_token = ?, locked_until = DATE_ADD(NOW(), INTERVAL 3 MINUTE)
             WHERE id = ?
               AND status IN ('queued', 'processing')
               AND (locked_until IS NULL OR locked_until <= NOW())"
        );
        $claim->execute([$token, (int) $row['id']]);
        if ($claim->rowCount() !== 1) {
            continue;
        }
        $full = $pdo->prepare('SELECT * FROM video_jobs WHERE id = ?');
        $full->execute([(int) $row['id']]);
        $job = $full->fetch(PDO::FETCH_ASSOC);
        if (is_array($job)) {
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
