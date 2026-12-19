<?php
declare(strict_types=1);

require_once __DIR__ . '/../plans.php';
require_once __DIR__ . '/../ai/runware/tts.php';
require_once __DIR__ . '/../ai/runware/transport.php';

/**
 * True when a campaign has full original-quality deliverable access:
 * - Newly approved & settled via rateb_campaign_approve_settle() ('settled')
 * - Backfilled historical ready/completed campaign ('historically_settled')
 * - Pre-migration legacy ready/completed campaign before migration adds financial_status
 *
 * @param array<string,mixed> $campaign
 */
function rateb_campaign_has_deliverable_access(array $campaign): bool
{
    $status = (string) ($campaign['status'] ?? '');
    $approval = (string) ($campaign['approval_status'] ?? '');
    $financial = array_key_exists('financial_status', $campaign)
        ? (string) ($campaign['financial_status'] ?? '')
        : '';

    if (in_array($status, ['cancelled', 'expired'], true) || in_array($approval, ['cancelled', 'expired'], true)) {
        return false;
    }
    if (in_array($financial, ['settled', 'historically_settled'], true)) {
        return true;
    }
    if (in_array($financial, ['cancelled_unbilled', 'expired_unbilled'], true)) {
        return false;
    }
    // Preserve access for pre-migration historically ready/completed campaigns.
    if (!array_key_exists('financial_status', $campaign) && in_array($status, ['ready', 'completed'], true)) {
        return true;
    }
    if (in_array($status, ['ready', 'completed'], true) && $approval === 'approved') {
        return true;
    }
    return false;
}

/**
 * Download decision for the original-quality campaign package. It depends only on ownership and
 * settlement, never on the current wallet balance: a paid campaign stays downloadable at 0 points.
 *
 * @return array{code:'ok'|'not_found'|'not_settled',campaign?:array<string,mixed>}
 */
function rateb_campaign_package_access(PDO $pdo, int $campaignId, int $viewerId): array
{
    if ($campaignId < 1 || $viewerId < 1) {
        return ['code' => 'not_found'];
    }
    $stmt = $pdo->prepare('SELECT * FROM campaigns WHERE id = ? AND user_id = ?');
    $stmt->execute([$campaignId, $viewerId]);
    $campaign = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($campaign)) {
        return ['code' => 'not_found'];
    }
    if (!rateb_campaign_has_deliverable_access($campaign)) {
        return ['code' => 'not_settled', 'campaign' => $campaign];
    }
    return ['code' => 'ok', 'campaign' => $campaign];
}

/**
 * True when a campaign is settled, historically paid, approved, cancelled, or expired
 * and must NEVER accept new unbilled preview generations or mutations.
 *
 * @param array<string,mixed> $campaign
 */
function rateb_campaign_is_closed_for_preview(array $campaign): bool
{
    if (rateb_campaign_has_deliverable_access($campaign)) {
        return true;
    }
    $status = (string) ($campaign['status'] ?? '');
    $approval = (string) ($campaign['approval_status'] ?? 'preview');
    $financial = (string) ($campaign['financial_status'] ?? 'unsettled');
    if (in_array($status, ['ready', 'completed', 'cancelled', 'expired'], true)) {
        return true;
    }
    if (in_array($approval, ['approved', 'cancelled', 'expired'], true)) {
        return true;
    }
    return in_array($financial, ['settled', 'historically_settled', 'cancelled_unbilled', 'expired_unbilled'], true);
}

/**
 * Generate a unique provider attempt ID BEFORE making an external provider API call.
 * Never derived from output content hashes.
 */
function rateb_new_provider_attempt_id(string $stage, int $campaignId = 0): string
{
    $cleanStage = preg_replace('/[^a-z0-9_-]/i', '', strtolower(trim($stage))) ?: 'gen';
    return substr($cleanStage, 0, 24) . ':' . max(0, $campaignId) . ':' . bin2hex(random_bytes(12));
}

/**
 * Touch reliable campaign activity timestamp on unsettled preview campaigns.
 */
function rateb_campaign_touch_activity(PDO $pdo, int $campaignId, int $userId): void
{
    if ($campaignId < 1 || $userId < 1) {
        return;
    }
    if (class_exists('FakeLedger', false) && $pdo instanceof FakeLedger) {
        return;
    }
    try {
        $pdo->prepare(
            "UPDATE campaigns
             SET last_activity_at = NOW(), updated_at = NOW()
             WHERE id = ? AND user_id = ? AND financial_status = 'unsettled'"
        )->execute([$campaignId, $userId]);
    } catch (PDOException) {
        // Fallback before CLI migration adds last_activity_at.
        try {
            $pdo->prepare('UPDATE campaigns SET updated_at = NOW() WHERE id = ? AND user_id = ?')
                ->execute([$campaignId, $userId]);
        } catch (PDOException) {
        }
    }
}

/**
 * Row-lock the campaign before starting a generation attempt so closed/settled/cancelled
 * campaigns cannot start new provider work concurrently.
 *
 * @return array{ok:bool,code:string,campaign?:array<string,mixed>}
 */
function rateb_campaign_lock_for_generation(PDO $pdo, int $campaignId, int $userId): array
{
    if ($campaignId < 1 || $userId < 1) {
        return ['ok' => false, 'code' => 'not_found'];
    }
    if (class_exists('FakeLedger', false) && $pdo instanceof FakeLedger) {
        return ['ok' => true, 'code' => ''];
    }
    $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $stmt = $pdo->prepare('SELECT * FROM campaigns WHERE id = ? AND user_id = ?' . $lock);
        $stmt->execute([$campaignId, $userId]);
        $campaign = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($campaign)) {
            if ($ownTx) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'code' => 'not_found'];
        }
        if (rateb_campaign_is_closed_for_preview($campaign)) {
            if ($ownTx) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'code' => 'campaign_closed', 'campaign' => $campaign];
        }
        rateb_campaign_touch_activity($pdo, $campaignId, $userId);
        if ($ownTx) {
            $pdo->commit();
        }
        return ['ok' => true, 'code' => '', 'campaign' => $campaign];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Re-verify under row lock that a campaign is still open before finalizing/attaching
 * generated outputs or media from a long-running provider call.
 */
function rateb_campaign_can_commit_generation(PDO $pdo, int $campaignId, int $userId): bool
{
    if ($campaignId < 1 || $userId < 1) {
        return false;
    }
    if (class_exists('FakeLedger', false) && $pdo instanceof FakeLedger) {
        return true;
    }
    $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $stmt = $pdo->prepare('SELECT * FROM campaigns WHERE id = ? AND user_id = ?' . $lock);
        $stmt->execute([$campaignId, $userId]);
        $campaign = $stmt->fetch(PDO::FETCH_ASSOC);
        $allowed = is_array($campaign) && !rateb_campaign_is_closed_for_preview($campaign);
        if ($allowed) {
            rateb_campaign_touch_activity($pdo, $campaignId, $userId);
        }
        if ($ownTx) {
            $pdo->commit();
        }
        return $allowed;
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function rateb_usd_to_sar_rate(): float
{
    $raw = trim((string) (getenv('RATEB_USD_TO_SAR') ?: ''));
    if ($raw !== '' && is_numeric($raw) && (float) $raw > 0) {
        return round((float) $raw, 4);
    }
    return 3.75;
}

/**
 * Rate-card estimate ONLY (cost_basis = 'estimated'). Never labeled as a provider invoice.
 */
function rateb_provider_unit_cost_usd(string $stage, string $provider, ?int $seconds = null, int $units = 1): float
{
    $providerKey = strtolower(trim($provider));
    $stageKey = strtolower(trim($stage));
    $units = max(1, $units);
    $dur = max(1, (int) ($seconds ?? 5));

    $envOverride = trim((string) (getenv('RATEB_PROVIDER_COST_' . strtoupper(preg_replace('/[^a-z0-9]+/i', '_', $providerKey) ?? '') . '_USD') ?: ''));
    if ($envOverride !== '' && is_numeric($envOverride) && (float) $envOverride >= 0) {
        $unitRate = (float) $envOverride;
        return $stageKey === 'video' ? round($unitRate * $dur, 4) : round($unitRate * $units, 4);
    }

    if ($stageKey === 'video') {
        return match ($providerKey) {
            'xai', 'grok', 'grok-imagine-video-1.5-lite' => round(0.0200 * $dur, 4),
            'fal' => round(0.0250 * $dur, 4),
            'runware' => rateb_runware_video_estimate_usd($dur),
            'runway' => round(0.0500 * $dur, 4),
            'private' => round((float) (getenv('RATEB_COST_PRIVATE_VIDEO_PER_SEC_USD') ?: 0.0) * $dur, 4),
            default => 0.0000,
        };
    }

    if ($stageKey === 'image') {
        return match ($providerKey) {
            'openai' => round(0.0400 * $units, 4),
            // Historical expense labels (no live Gemini provider remains).
            'gemini', 'gemini_nano', 'nanobanana21' => round(0.0390 * $units, 4),
            default => 0.0000,
        };
    }

    if ($stageKey === 'voice') {
        $minutes = max(1, (int) ceil(((int) ($seconds ?? 30)) / 60));
        return match ($providerKey) {
            'sawtak' => round(0.0150 * $minutes, 4),
            'hamsa' => round((float) (getenv('RATEB_COST_HAMSA_CALL_USD') ?: 0.0050) * $units, 4),
            'namaa' => round((float) (getenv('RATEB_COST_NAMAA_CALL_USD') ?: 0.0) * $units, 4),
            'runware' => round($units * RATEB_RUNWARE_TTS_USD_PER_CHAR, 6),
            default => 0.0000,
        };
    }

    if (in_array($stageKey, ['strategy', 'copy', 'variation', 'campaign_text', 'edit', 'image_plan', 'image_relevance'], true)) {
        return match ($providerKey) {
            'deepseek', 'groq', 'openai' => round((float) (getenv('RATEB_COST_TEXT_CALL_USD') ?: 0.0020) * $units, 4),
            default => 0.0000,
        };
    }

    return 0.0000;
}

/**
 * Transactional, idempotent preview provider expense recorder.
 *
 * Accounting truth rules:
 * - cost_basis defaults to 'estimated'; 'provider_reported' is allowed ONLY when an upstream
 *   provider response explicitly returned a confirmed billed amount.
 * - usage_events.cost_sar is updated ONLY when cost_basis === 'provider_reported'.
 *   Estimated costs are NEVER written into usage_events.cost_sar.
 * - Never updates financial totals of an already-settled campaign.
 *
 * @param array{
 *   user_id:int,
 *   campaign_id:int,
 *   usage_id?:int|null,
 *   video_job_id?:int|null,
 *   stage:string,
 *   provider:string,
 *   model?:string|null,
 *   units?:int,
 *   seconds?:int|null,
 *   cost_usd?:float|null,
 *   cost_sar?:float|null,
 *   cost_basis?:'estimated'|'provider_reported',
 *   attempt_status?:'succeeded'|'failed'|'rejected',
 *   idempotency_key:string
 * } $entry
 */
function rateb_record_preview_expense(PDO $pdo, array $entry): int
{
    if (class_exists('FakeLedger', false) && $pdo instanceof FakeLedger) {
        return 0;
    }

    $userId = (int) ($entry['user_id'] ?? 0);
    $campaignId = (int) ($entry['campaign_id'] ?? 0);
    $stage = mb_substr(trim((string) ($entry['stage'] ?? '')), 0, 32);
    $provider = mb_substr(strtolower(trim((string) ($entry['provider'] ?? 'unknown'))), 0, 32);
    $key = mb_substr(trim((string) ($entry['idempotency_key'] ?? '')), 0, 96);

    if ($userId < 1 || $campaignId < 1 || $stage === '' || $key === '') {
        return 0;
    }

    $usageId = isset($entry['usage_id']) && (int) $entry['usage_id'] > 0 ? (int) $entry['usage_id'] : null;
    $videoJobId = isset($entry['video_job_id']) && (int) $entry['video_job_id'] > 0 ? (int) $entry['video_job_id'] : null;
    $model = isset($entry['model']) && trim((string) $entry['model']) !== '' ? mb_substr(trim((string) $entry['model']), 0, 64) : null;
    $units = max(1, (int) ($entry['units'] ?? 1));
    $seconds = isset($entry['seconds']) && $entry['seconds'] !== null ? max(0, (int) $entry['seconds']) : null;

    $rawBasis = strtolower(trim((string) ($entry['cost_basis'] ?? 'estimated')));
    $hasExplicitProviderCost = (isset($entry['cost_usd']) && $entry['cost_usd'] !== null)
        || (isset($entry['cost_sar']) && $entry['cost_sar'] !== null);
    $costBasis = ($rawBasis === 'provider_reported' && $hasExplicitProviderCost)
        ? 'provider_reported'
        : 'estimated';

    $rawAttemptStatus = strtolower(trim((string) ($entry['attempt_status'] ?? 'succeeded')));
    $attemptStatus = in_array($rawAttemptStatus, ['succeeded', 'failed', 'rejected'], true)
        ? $rawAttemptStatus
        : 'succeeded';

    $costDecimals = ($stage === 'voice' && $provider === 'runware') ? 6 : 4;
    $costUsd = isset($entry['cost_usd']) && $entry['cost_usd'] !== null
        ? round(max(0.0, (float) $entry['cost_usd']), $costDecimals)
        : rateb_provider_unit_cost_usd($stage, $provider, $seconds, $units);
    $costSar = isset($entry['cost_sar']) && $entry['cost_sar'] !== null
        ? round(max(0.0, (float) $entry['cost_sar']), 4)
        : round($costUsd * rateb_usd_to_sar_rate(), 4);

    $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        // Verify campaign ownership and lock row so late post-close provider responses cannot alter settled financial totals.
        $ownCheck = $pdo->prepare('SELECT * FROM campaigns WHERE id = ? AND user_id = ? LIMIT 1' . $lock);
        $ownCheck->execute([$campaignId, $userId]);
        $campRow = $ownCheck->fetch(PDO::FETCH_ASSOC);
        if (!is_array($campRow)) {
            if ($ownTx) {
                $pdo->rollBack();
            }
            return 0;
        }
        $isClosedCampaign = rateb_campaign_is_closed_for_preview($campRow);
        $expenseCategory = $isClosedCampaign ? 'late_post_close_expense' : 'preview_marketing_expense';

        $existing = $pdo->prepare('SELECT id FROM campaign_preview_expenses WHERE idempotency_key = ? LIMIT 1' . $lock);
        $existing->execute([$key]);
        $found = $existing->fetchColumn();
        if ($found !== false) {
            if ($ownTx) {
                $pdo->commit();
            }
            return (int) $found;
        }

        $ins = $pdo->prepare(
            'INSERT INTO campaign_preview_expenses
            (user_id, campaign_id, usage_id, video_job_id, stage, provider, model, units, seconds, cost_usd, cost_sar, cost_basis, attempt_status, expense_category, idempotency_key)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            $userId,
            $campaignId,
            $usageId,
            $videoJobId,
            $stage,
            $provider !== '' ? $provider : 'unknown',
            $model,
            $units,
            $seconds,
            number_format($costUsd, 4, '.', ''),
            number_format($costSar, 4, '.', ''),
            $costBasis,
            $attemptStatus,
            $expenseCategory,
            $key,
        ]);
        $expenseId = (int) $pdo->lastInsertId();

        // NEVER write rate-card estimates into usage_events.cost_sar (reserved for confirmed provider-reported costs),
        // and NEVER mutate closed/settled campaign usage rows or timestamps on late provider callbacks.
        if (!$isClosedCampaign) {
            if ($costBasis === 'provider_reported' && $usageId !== null && $usageId > 0) {
                $pdo->prepare('UPDATE usage_events SET cost_sar = COALESCE(cost_sar, 0) + ? WHERE id = ? AND user_id = ?')
                    ->execute([number_format($costSar, 4, '.', ''), $usageId, $userId]);
            }
            rateb_campaign_touch_activity($pdo, $campaignId, $userId);
        }

        if ($ownTx) {
            $pdo->commit();
        }
        return $expenseId;
    } catch (PDOException $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $sqlState = (string) $e->getCode();
        if ($sqlState === '23000') {
            $existing = $pdo->prepare('SELECT id FROM campaign_preview_expenses WHERE idempotency_key = ? LIMIT 1');
            $existing->execute([$key]);
            return (int) ($existing->fetchColumn() ?: 0);
        }
        // Unmigrated database without campaign_preview_expenses table: fail safe without crashing preview.
        if ($sqlState === '42S02') {
            return 0;
        }
        throw $e;
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Return separated confirmed (provider_reported) vs estimated preview expenses in SAR.
 *
 * @return array{confirmed_sar:float,estimated_sar:float,total_sar:float,cost_basis:'provider_reported'|'estimated'|'mixed'|'none'}
 */
function rateb_campaign_preview_expense_breakdown(PDO $pdo, int $campaignId, int $userId): array
{
    try {
        $stmt = $pdo->prepare(
            "SELECT cost_basis, COALESCE(SUM(cost_sar), 0) AS sum_sar, COUNT(*) AS cnt
             FROM campaign_preview_expenses
             WHERE campaign_id = ? AND user_id = ? AND expense_category = 'preview_marketing_expense'
             GROUP BY cost_basis"
        );
        $stmt->execute([$campaignId, $userId]);
        $confirmed = 0.0;
        $estimated = 0.0;
        $hasConfirmed = false;
        $hasEstimated = false;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $b = (string) ($row['cost_basis'] ?? 'estimated');
            $s = round((float) ($row['sum_sar'] ?? 0.0), 4);
            if ($b === 'provider_reported') {
                $confirmed += $s;
                if ((int) ($row['cnt'] ?? 0) > 0) {
                    $hasConfirmed = true;
                }
            } else {
                $estimated += $s;
                if ((int) ($row['cnt'] ?? 0) > 0) {
                    $hasEstimated = true;
                }
            }
        }
        $basis = ($hasConfirmed && $hasEstimated)
            ? 'mixed'
            : ($hasConfirmed ? 'provider_reported' : ($hasEstimated ? 'estimated' : 'none'));
        return [
            'confirmed_sar' => round($confirmed, 4),
            'estimated_sar' => round($estimated, 4),
            'total_sar' => round($confirmed + $estimated, 4),
            'cost_basis' => $basis,
        ];
    } catch (PDOException $e) {
        if ((string) $e->getCode() === '42S02') {
            return ['confirmed_sar' => 0.0, 'estimated_sar' => 0.0, 'total_sar' => 0.0, 'cost_basis' => 'none'];
        }
        throw $e;
    }
}

function rateb_campaign_preview_expense_total_sar(PDO $pdo, int $campaignId, int $userId): float
{
    return rateb_campaign_preview_expense_breakdown($pdo, $campaignId, $userId)['total_sar'];
}

/**
 * Compute historical customer points already charged on pre-migration usage_events
 * for this campaign (net of refunds), so legacy campaigns are never double-charged.
 */
function rateb_campaign_legacy_net_points_paid(PDO $pdo, int $campaignId, int $userId): int
{
    $stmt = $pdo->prepare(
        "SELECT operation, credits_deducted
         FROM usage_events
         WHERE user_id = ? AND campaign_id = ? AND status = 'completed'"
    );
    $stmt->execute([$userId, $campaignId]);
    $charged = 0;
    $refunded = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $op = (string) ($row['operation'] ?? '');
        $pts = (int) ($row['credits_deducted'] ?? 0);
        if (in_array($op, ['text_campaign', 'ai_image', 'saudi_voice', 'video_storyboard'], true) && $pts > 0) {
            $charged += $pts;
        } elseif (str_ends_with($op, '_refund')) {
            $base = substr($op, 0, -strlen('_refund'));
            $refunded += $pts > 0 ? $pts : rateb_get_feature_cost($base);
        }
    }
    return max(0, $charged - $refunded);
}

/**
 * Deterministic campaign settlement quote for tenant ($campaignId, $userId).
 *
 * Security & pricing integrity:
 * - Immediately rejects missing or non-owned campaigns before querying any child table.
 * - Counts generated AI deliverables from IMMUTABLE ledger records (campaign_preview_expenses
 *   and completed usage_events), NEVER solely from deletable campaign_media rows.
 * - Historically paid campaigns return agreed_points = 0.
 *
 * @return array<string,mixed>
 */
function rateb_campaign_agreed_quote(PDO $pdo, int $campaignId, int $userId): array
{
    $empty = [
        'ok' => false,
        'code' => 'not_found',
        'agreed_points' => 0,
        'gross_points' => 0,
        'legacy_paid_points' => 0,
        'video_seconds' => 0,
        'approved_video_job_id' => 0,
        'revenue_sar' => 0.0,
        'provider_cost_sar' => 0.0,
        'confirmed_provider_cost_sar' => 0.0,
        'estimated_provider_cost_sar' => 0.0,
        'cost_basis' => 'none',
        'operational_cost_sar' => 0.0,
        'profit_sar' => 0.0,
    ];
    if ($campaignId < 1 || $userId < 1) {
        return $empty;
    }

    $campStmt = $pdo->prepare('SELECT * FROM campaigns WHERE id = ? AND user_id = ? LIMIT 1');
    $campStmt->execute([$campaignId, $userId]);
    $campaign = $campStmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($campaign)) {
        return $empty;
    }

    $expenseBreakdown = rateb_campaign_preview_expense_breakdown($pdo, $campaignId, $userId);
    $providerCostSar = $expenseBreakdown['total_sar'];
    $confirmedCostSar = $expenseBreakdown['confirmed_sar'];
    $estimatedCostSar = $expenseBreakdown['estimated_sar'];
    $costBasis = $expenseBreakdown['cost_basis'] === 'provider_reported' ? 'provider_reported' : 'estimated';

    // Already-settled campaigns return their immutable frozen settlement snapshot so late provider responses can never alter financial totals.
    if ((string) ($campaign['financial_status'] ?? '') === 'settled') {
        try {
            $frozenStmt = $pdo->prepare('SELECT * FROM campaign_financial_settlements WHERE campaign_id = ? AND user_id = ? LIMIT 1');
            $frozenStmt->execute([$campaignId, $userId]);
            $frozen = $frozenStmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($frozen)) {
                return [
                    'ok' => true,
                    'code' => 'settled',
                    'agreed_points' => (int) ($frozen['agreed_points'] ?? 0),
                    'gross_points' => (int) ($frozen['agreed_points'] ?? 0),
                    'legacy_paid_points' => 0,
                    'video_seconds' => 0,
                    'approved_video_job_id' => 0,
                    'revenue_sar' => round((float) ($frozen['revenue_sar'] ?? 0.0), 4),
                    'provider_cost_sar' => round((float) ($frozen['provider_cost_sar'] ?? 0.0), 4),
                    'confirmed_provider_cost_sar' => round((float) ($frozen['confirmed_provider_cost_sar'] ?? 0.0), 4),
                    'estimated_provider_cost_sar' => round((float) ($frozen['estimated_provider_cost_sar'] ?? $frozen['provider_cost_sar'] ?? 0.0), 4),
                    'cost_basis' => (string) ($frozen['cost_basis'] ?? 'estimated'),
                    'operational_cost_sar' => round((float) ($frozen['operational_cost_sar'] ?? 0.0), 4),
                    'profit_sar' => round((float) ($frozen['profit_sar'] ?? 0.0), 4),
                ];
            }
        } catch (PDOException) {
        }
    }

    // Historically settled pre-migration ready/completed campaigns owe 0 additional points.
    if ((string) ($campaign['financial_status'] ?? '') === 'historically_settled'
        || (!array_key_exists('financial_status', $campaign) && in_array((string) ($campaign['status'] ?? ''), ['ready', 'completed'], true))) {
        return [
            'ok' => true,
            'code' => 'historically_settled',
            'agreed_points' => 0,
            'gross_points' => 0,
            'legacy_paid_points' => rateb_campaign_legacy_net_points_paid($pdo, $campaignId, $userId),
            'video_seconds' => 0,
            'approved_video_job_id' => 0,
            'revenue_sar' => 0.0,
            'provider_cost_sar' => $providerCostSar,
            'confirmed_provider_cost_sar' => $confirmedCostSar,
            'estimated_provider_cost_sar' => $estimatedCostSar,
            'cost_basis' => $costBasis,
            'operational_cost_sar' => 0.0,
            'profit_sar' => 0.0,
        ];
    }

    // Immutable generation counts from campaign_preview_expenses & usage_events (immune to media deletion).
    $expImgCount = 0;
    $expHasText = false;
    $expHasVoice = false;
    $expVideoSeconds = 0;
    try {
        // Approved Hamsa voices are advertised to customers as free, so they never add voice points.
        $expCounts = $pdo->prepare(
            "SELECT stage, COALESCE(SUM(units), 0) AS total_units, COALESCE(SUM(COALESCE(seconds, 0)), 0) AS total_seconds
             FROM campaign_preview_expenses
             WHERE campaign_id = ? AND user_id = ? AND attempt_status = 'succeeded' AND expense_category = 'preview_marketing_expense'
               AND NOT (stage = 'voice' AND provider = 'hamsa')
             GROUP BY stage"
        );
        $expCounts->execute([$campaignId, $userId]);
        foreach ($expCounts->fetchAll(PDO::FETCH_ASSOC) as $er) {
            $st = (string) ($er['stage'] ?? '');
            $u = (int) ($er['total_units'] ?? 0);
            $sec = (int) ($er['total_seconds'] ?? 0);
            if ($st === 'image' && $u > 0) {
                $expImgCount += $u;
            } elseif (in_array($st, ['strategy', 'copy', 'campaign_text'], true) && $u > 0) {
                $expHasText = true;
            } elseif ($st === 'voice' && $u > 0) {
                $expHasVoice = true;
            } elseif ($st === 'video' && ($u > 0 || $sec > 0)) {
                $expVideoSeconds = max($expVideoSeconds, $sec > 0 ? $sec : ($u * 10));
            }
        }
    } catch (PDOException $e) {
        if ((string) $e->getCode() !== '42S02') {
            throw $e;
        }
    }

    $usageCounts = $pdo->prepare(
        "SELECT operation, COALESCE(SUM(units), 0) AS total_units
         FROM usage_events
         WHERE campaign_id = ? AND user_id = ? AND status = 'completed'
         GROUP BY operation"
    );
    $usageCounts->execute([$campaignId, $userId]);
    $usageImgCount = 0;
    $usageHasText = false;
    $usageHasVoice = false;
    $usageVideoSeconds = 0;
    foreach ($usageCounts->fetchAll(PDO::FETCH_ASSOC) as $ur) {
        $op = (string) ($ur['operation'] ?? '');
        $u = (int) ($ur['total_units'] ?? 0);
        if ($op === 'image' && $u > 0) {
            $usageImgCount += $u;
        } elseif ($op === 'campaign_text' && $u > 0) {
            $usageHasText = true;
        } elseif ($op === 'voice' && $u > 0) {
            $usageHasVoice = true;
        } elseif ($op === 'video' && $u > 0) {
            $usageVideoSeconds = max($usageVideoSeconds, $u);
        }
    }

    $outStmt = $pdo->prepare(
        'SELECT o.output_type, o.approval_status
         FROM campaign_outputs o
         INNER JOIN campaigns c ON c.id = o.campaign_id
         WHERE o.campaign_id = ? AND c.user_id = ?'
    );
    $outStmt->execute([$campaignId, $userId]);
    $hasOutputText = false;
    foreach ($outStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $type = (string) ($row['output_type'] ?? '');
        if ($type === 'strategy' || in_array($type, rateb_copy_types(), true)) {
            $hasOutputText = true;
            break;
        }
    }

    // Deleting campaign_media rows can NEVER reduce quote below immutable expense/usage/job records.
    $aiImageCount = max($expImgCount, $usageImgCount);
    $hasText = $expHasText || $usageHasText || $hasOutputText;
    $hasAiVoice = $expHasVoice || $usageHasVoice;

    $jobStmt = $pdo->prepare(
        "SELECT id, storyboard
         FROM video_jobs
         WHERE campaign_id = ? AND user_id = ? AND status = 'completed'
         ORDER BY (approval_status = 'approved') DESC, id DESC LIMIT 1"
    );
    $jobStmt->execute([$campaignId, $userId]);
    $videoJob = $jobStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    $videoJobId = is_array($videoJob) ? (int) ($videoJob['id'] ?? 0) : 0;
    $jobVideoSeconds = 0;
    if (is_array($videoJob)) {
        $scenes = json_decode((string) ($videoJob['storyboard'] ?? ''), true);
        if (is_array($scenes)) {
            foreach ($scenes as $sc) {
                $jobVideoSeconds += max(0, (int) ($sc['duration'] ?? 0));
            }
        }
        if ($jobVideoSeconds < 1) {
            $jobVideoSeconds = 10;
        }
    }
    $videoSeconds = max($jobVideoSeconds, $expVideoSeconds, $usageVideoSeconds);
    $hasVideoBillable = $videoJobId > 0 || $videoSeconds > 0;

    if (isset($campaign['agreed_points']) && $campaign['agreed_points'] !== null) {
        $grossPoints = max(0, (int) $campaign['agreed_points']);
    } else {
        $estimate = rateb_campaign_points_estimate([
            'images' => $aiImageCount,
            'voice_seconds' => $videoSeconds > 0 ? $videoSeconds : 30,
            'video_seconds' => $videoSeconds,
            'include_strategy' => $hasText,
            'include_storyboard' => $hasVideoBillable,
            'include_voice' => $hasAiVoice,
            'include_video' => $hasVideoBillable,
        ]);
        $grossPoints = max(0, (int) ($estimate['total'] ?? 0));
    }

    $legacyPaid = rateb_campaign_legacy_net_points_paid($pdo, $campaignId, $userId);
    $agreedPoints = max(0, $grossPoints - $legacyPaid);

    $revenueSar = $agreedPoints > 0
        ? round(rateb_credit_halala($agreedPoints, $pdo) / 100, 4)
        : 0.0000;

    $opRateRaw = trim((string) (getenv('RATEB_OPERATIONAL_COST_PER_POINT_SAR') ?: ''));
    $operationalCostSar = ($opRateRaw !== '' && is_numeric($opRateRaw) && (float) $opRateRaw >= 0)
        ? round($agreedPoints * (float) $opRateRaw, 4)
        : $providerCostSar;

    $profitSar = round($revenueSar - $providerCostSar, 4);

    return [
        'ok' => true,
        'code' => '',
        'agreed_points' => $agreedPoints,
        'gross_points' => $grossPoints,
        'legacy_paid_points' => $legacyPaid,
        'video_seconds' => $videoSeconds,
        'approved_video_job_id' => $videoJobId,
        'revenue_sar' => $revenueSar,
        'provider_cost_sar' => $providerCostSar,
        'confirmed_provider_cost_sar' => $confirmedCostSar,
        'estimated_provider_cost_sar' => $estimatedCostSar,
        'cost_basis' => $costBasis,
        'operational_cost_sar' => $operationalCostSar,
        'profit_sar' => $profitSar,
    ];
}

/**
 * True when any generation job (video_jobs or open usage_events reservation) is still active.
 */
function rateb_campaign_has_active_generation(PDO $pdo, int $campaignId, int $userId, string $lock = ''): bool
{
    $activeVideo = $pdo->prepare(
        "SELECT id FROM video_jobs
         WHERE campaign_id = ? AND user_id = ? AND status IN ('queued', 'processing')
         LIMIT 1" . $lock
    );
    $activeVideo->execute([$campaignId, $userId]);
    if ($activeVideo->fetchColumn() !== false) {
        return true;
    }

    $activeUsage = $pdo->prepare(
        "SELECT id FROM usage_events
         WHERE campaign_id = ? AND user_id = ? AND status = 'reserved'
           AND created_at >= DATE_SUB(NOW(), INTERVAL 30 MINUTE)
         LIMIT 20"
    );
    $activeUsage->execute([$campaignId, $userId]);
    $candidateIds = array_map('intval', $activeUsage->fetchAll(PDO::FETCH_COLUMN));
    if ($candidateIds === [] || $lock === '') {
        return $candidateIds !== [];
    }
    // Primary-key record locks only: a range FOR UPDATE takes gap locks that deadlock with other
    // customers' approval INSERTs. Reservations are created in their own transaction after
    // rateb_campaign_lock_for_generation() commits, so late ones are rejected by
    // rateb_campaign_can_commit_generation() under the campaign row lock.
    $placeholders = implode(',', array_fill(0, count($candidateIds), '?'));
    $recheck = $pdo->prepare(
        "SELECT id FROM usage_events
         WHERE id IN ($placeholders) AND status = 'reserved'
           AND created_at >= DATE_SUB(NOW(), INTERVAL 30 MINUTE)
         LIMIT 1" . $lock
    );
    $recheck->execute($candidateIds);
    return $recheck->fetchColumn() !== false;
}

/**
 * True for an InnoDB deadlock victim (SQLSTATE 40001 / MySQL error 1213). The server has
 * already rolled the whole transaction back, so it is safe to run it again from the start.
 */
function rateb_db_is_deadlock(Throwable $e): bool
{
    if (!$e instanceof PDOException) {
        return false;
    }
    $driverCode = is_array($e->errorInfo ?? null) ? (int) ($e->errorInfo[1] ?? 0) : 0;
    return (string) $e->getCode() === '40001' || $driverCode === 1213;
}

/**
 * True for an InnoDB lock wait timeout (SQLSTATE HY000 / MySQL error 1205). Never retried:
 * the caller rolls back and asks the client to try again.
 */
function rateb_db_is_lock_wait_timeout(Throwable $e): bool
{
    if (!$e instanceof PDOException) {
        return false;
    }
    return is_array($e->errorInfo ?? null) && (int) ($e->errorInfo[1] ?? 0) === 1205;
}

/** Process-wide count of approval transactions re-run after a deadlock (observability only). */
function rateb_campaign_approval_deadlock_retries(int $add = 0): int
{
    static $count = 0;
    $count += max(0, $add);
    return $count;
}

/**
 * Atomic campaign approval & financial settlement.
 *
 * A deadlock victim is retried as a WHOLE new transaction (bounded, short exponential
 * backoff). The transaction contains only database work, so nothing outside it repeats.
 * Exhausted retries rethrow: a deadlock is never reported as success or as low balance.
 *
 * @return array{ok:bool,code:string,duplicate?:bool,settlement?:array<string,mixed>,required_points?:int,balance?:int}
 */
function rateb_campaign_approve_settle(PDO $pdo, int $campaignId, int $userId, string $idempotencyKey = ''): array
{
    $maxAttempts = 4;
    for ($attempt = 1; ; $attempt++) {
        try {
            return rateb_campaign_approve_settle_once($pdo, $campaignId, $userId, $idempotencyKey);
        } catch (PDOException $e) {
            if (!rateb_db_is_deadlock($e) || $attempt >= $maxAttempts || $pdo->inTransaction()) {
                throw $e;
            }
            rateb_campaign_approval_deadlock_retries(1);
            usleep((25000 << ($attempt - 1)) + random_int(0, 15000));
        }
    }
}

/**
 * One approval transaction. Lock order (shared with every path that locks a user's wallet):
 *   1. users row (wallet)  2. campaigns row  3. settlement / video_jobs / usage_events reads.
 * Locking the wallet first serializes approvals of the same customer, so two approvals can
 * no longer hold usage_events gap locks while waiting for each other's wallet row.
 *
 * @return array{ok:bool,code:string,duplicate?:bool,settlement?:array<string,mixed>,required_points?:int,balance?:int}
 */
function rateb_campaign_approve_settle_once(PDO $pdo, int $campaignId, int $userId, string $idempotencyKey = ''): array
{
    if ($campaignId < 1 || $userId < 1) {
        return ['ok' => false, 'code' => 'invalid'];
    }

    $cleanClientKey = preg_replace('/[^a-zA-Z0-9:_-]/', '', trim($idempotencyKey)) ?? '';
    $settlementKey = $cleanClientKey !== ''
        ? mb_substr('camp_approve:' . $campaignId . ':' . $cleanClientKey, 0, 96)
        : ('camp_approve:' . $campaignId);
    $usageIdempKey = 'campaign_settle:' . $campaignId;
    $opEntryKey = 'op_charge:campaign:' . $campaignId;
    $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';

    $pdo->beginTransaction();
    try {
        $userStmt = $pdo->prepare('SELECT id, credits_balance FROM users WHERE id = ?' . $lock);
        $userStmt->execute([$userId]);
        $userRow = $userStmt->fetch(PDO::FETCH_ASSOC);

        $campStmt = $pdo->prepare('SELECT * FROM campaigns WHERE id = ? AND user_id = ?' . $lock);
        $campStmt->execute([$campaignId, $userId]);
        $campaign = $campStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($campaign)) {
            $pdo->rollBack();
            return ['ok' => false, 'code' => 'not_found'];
        }

        $financial = (string) ($campaign['financial_status'] ?? 'unsettled');
        // Plain read: settlements are only written under this campaign's row lock (held above), and
        // uniq_settlement_campaign is the final guard. FOR UPDATE on a missing unique key took a gap
        // lock that blocked other campaigns' settlement INSERTs.
        $priorStmt = $pdo->prepare('SELECT * FROM campaign_financial_settlements WHERE campaign_id = ? AND user_id = ?');
        $priorStmt->execute([$campaignId, $userId]);
        $prior = $priorStmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($prior) || in_array($financial, ['settled', 'historically_settled'], true)) {
            $pdo->commit();
            return [
                'ok' => true,
                'code' => 'already_settled',
                'duplicate' => true,
                'settlement' => is_array($prior) ? $prior : [
                    'campaign_id' => $campaignId,
                    'user_id' => $userId,
                    'usage_id' => (int) ($campaign['settled_usage_id'] ?? 0),
                    'agreed_points' => (int) ($campaign['agreed_points'] ?? 0),
                    'status' => $financial !== '' ? $financial : 'settled',
                ],
            ];
        }

        $status = (string) ($campaign['status'] ?? 'draft');
        $approvalStatus = (string) ($campaign['approval_status'] ?? 'preview');
        if ($status === 'cancelled' || $approvalStatus === 'cancelled' || $financial === 'cancelled_unbilled') {
            $pdo->rollBack();
            return ['ok' => false, 'code' => 'campaign_cancelled'];
        }
        if ($status === 'expired' || $approvalStatus === 'expired' || $financial === 'expired_unbilled') {
            $pdo->rollBack();
            return ['ok' => false, 'code' => 'campaign_expired'];
        }

        // Reject approval while any generation job or reservation remains in progress.
        if (rateb_campaign_has_active_generation($pdo, $campaignId, $userId, $lock)) {
            $pdo->rollBack();
            return ['ok' => false, 'code' => 'generation_in_progress'];
        }

        $outputsStmt = $pdo->prepare(
            'SELECT o.output_type, o.approval_status
             FROM campaign_outputs o
             INNER JOIN campaigns c ON c.id = o.campaign_id
             WHERE o.campaign_id = ? AND c.user_id = ?'
        );
        $outputsStmt->execute([$campaignId, $userId]);
        $hasStrategy = false;
        $hasCopy = false;
        foreach ($outputsStmt->fetchAll(PDO::FETCH_ASSOC) as $outRow) {
            if ((string) ($outRow['output_type'] ?? '') === 'strategy' && (string) ($outRow['approval_status'] ?? '') === 'approved') {
                $hasStrategy = true;
            }
            if (in_array((string) ($outRow['output_type'] ?? ''), rateb_copy_types(), true) && (string) ($outRow['approval_status'] ?? '') === 'approved') {
                $hasCopy = true;
            }
        }

        $mediaStmt = $pdo->prepare('SELECT kind FROM campaign_media WHERE campaign_id = ? AND user_id = ?');
        $mediaStmt->execute([$campaignId, $userId]);
        $kinds = [];
        foreach ($mediaStmt->fetchAll(PDO::FETCH_ASSOC) as $mRow) {
            $kinds[(string) ($mRow['kind'] ?? '')] = true;
        }

        $ideaOk = trim((string) ($campaign['product_name'] ?? '') . (string) ($campaign['description'] ?? '')) !== '';
        $videoStmt = $pdo->prepare(
            "SELECT j.id FROM video_jobs j
             INNER JOIN campaign_media m ON m.id = j.output_media_id AND m.user_id = j.user_id AND m.source = 'ai' AND m.kind = 'video'
             WHERE j.campaign_id = ? AND j.user_id = ? AND j.status = 'completed' AND j.output_media_id IS NOT NULL
             ORDER BY (j.approval_status = 'approved') DESC, j.id DESC LIMIT 1" . $lock
        );
        $videoStmt->execute([$campaignId, $userId]);
        $videoJobRow = $videoStmt->fetch(PDO::FETCH_ASSOC);
        $videoReady = is_array($videoJobRow) && (int) ($videoJobRow['id'] ?? 0) > 0;

        if (!rateb_campaign_requirements_met($ideaOk, $hasStrategy, $hasCopy, !empty($kinds['image']), !empty($kinds['audio']), $videoReady)) {
            $pdo->rollBack();
            return ['ok' => false, 'code' => 'not_ready'];
        }

        $quote = rateb_campaign_agreed_quote($pdo, $campaignId, $userId);
        if (empty($quote['ok'])) {
            $pdo->rollBack();
            return ['ok' => false, 'code' => 'not_found'];
        }
        $agreedPoints = (int) $quote['agreed_points'];
        $videoJobId = (int) ($videoJobRow['id'] ?? 0);

        if (!is_array($userRow)) {
            $pdo->rollBack();
            return ['ok' => false, 'code' => 'user_not_found'];
        }

        $currentBalance = (int) ($userRow['credits_balance'] ?? 0);
        if ($agreedPoints > 0) {
            if ($currentBalance < $agreedPoints) {
                $pdo->rollBack();
                return [
                    'ok' => false,
                    'code' => 'credits',
                    'required_points' => $agreedPoints,
                    'balance' => $currentBalance,
                ];
            }
            $debit = $pdo->prepare('UPDATE users SET credits_balance = credits_balance - ? WHERE id = ? AND credits_balance >= ?');
            $debit->execute([$agreedPoints, $userId, $agreedPoints]);
            if ($debit->rowCount() !== 1) {
                $pdo->rollBack();
                return [
                    'ok' => false,
                    'code' => 'credits',
                    'required_points' => $agreedPoints,
                    'balance' => $currentBalance,
                ];
            }
        }

        $usageIns = $pdo->prepare(
            "INSERT INTO usage_events
             (user_id, campaign_id, operation, units, seconds, status, cost_sar, idempotency_key, event_type, credits_deducted)
             VALUES (?, ?, 'campaign_approval', 1, ?, 'completed', NULL, ?, 'campaign_approval', ?)"
        );
        $usageIns->execute([
            $userId,
            $campaignId,
            $quote['video_seconds'] > 0 ? $quote['video_seconds'] : null,
            $usageIdempKey,
            $agreedPoints,
        ]);
        $usageId = (int) $pdo->lastInsertId();

        $opIns = $pdo->prepare(
            "INSERT INTO operational_accounting_entries
             (user_id, campaign_id, usage_id, entry_type, agreed_points, operational_cost_sar, revenue_sar, provider_preview_cost_sar, confirmed_provider_cost_sar, estimated_provider_cost_sar, cost_basis, profit_sar, idempotency_key)
             VALUES (?, ?, ?, 'campaign_approval_charge', ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $opIns->execute([
            $userId,
            $campaignId,
            $usageId,
            $agreedPoints,
            number_format((float) $quote['operational_cost_sar'], 4, '.', ''),
            number_format((float) $quote['revenue_sar'], 4, '.', ''),
            number_format((float) $quote['provider_cost_sar'], 4, '.', ''),
            number_format((float) $quote['confirmed_provider_cost_sar'], 4, '.', ''),
            number_format((float) $quote['estimated_provider_cost_sar'], 4, '.', ''),
            (string) $quote['cost_basis'],
            number_format((float) $quote['profit_sar'], 4, '.', ''),
            $opEntryKey,
        ]);
        $accountingEntryId = (int) $pdo->lastInsertId();

        $settleIns = $pdo->prepare(
            "INSERT INTO campaign_financial_settlements
             (campaign_id, user_id, usage_id, accounting_entry_id, approved_video_job_id, agreed_points, revenue_sar, provider_cost_sar, confirmed_provider_cost_sar, estimated_provider_cost_sar, cost_basis, operational_cost_sar, profit_sar, status, idempotency_key)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'settled', ?)"
        );
        $settleIns->execute([
            $campaignId,
            $userId,
            $usageId,
            $accountingEntryId,
            $videoJobId > 0 ? $videoJobId : null,
            $agreedPoints,
            number_format((float) $quote['revenue_sar'], 4, '.', ''),
            number_format((float) $quote['provider_cost_sar'], 4, '.', ''),
            number_format((float) $quote['confirmed_provider_cost_sar'], 4, '.', ''),
            number_format((float) $quote['estimated_provider_cost_sar'], 4, '.', ''),
            (string) $quote['cost_basis'],
            number_format((float) $quote['operational_cost_sar'], 4, '.', ''),
            number_format((float) $quote['profit_sar'], 4, '.', ''),
            $settlementKey,
        ]);
        $settlementId = (int) $pdo->lastInsertId();

        if ($videoJobId > 0) {
            $pdo->prepare("UPDATE video_jobs SET approval_status = 'approved' WHERE id = ? AND campaign_id = ? AND user_id = ?")
                ->execute([$videoJobId, $campaignId, $userId]);
        }

        $campUpd = $pdo->prepare(
            "UPDATE campaigns
             SET status = 'ready',
                 approval_status = 'approved',
                 financial_status = 'settled',
                 agreed_points = ?,
                 approved_at = NOW(),
                 settled_usage_id = ?,
                 last_activity_at = NOW(),
                 updated_at = NOW()
             WHERE id = ? AND user_id = ? AND financial_status = 'unsettled'"
        );
        $campUpd->execute([$agreedPoints, $usageId, $campaignId, $userId]);
        if ($campUpd->rowCount() !== 1) {
            $pdo->rollBack();
            return ['ok' => false, 'code' => 'conflict'];
        }

        $pdo->commit();

        return [
            'ok' => true,
            'code' => 'settled',
            'duplicate' => false,
            'settlement' => [
                'id' => $settlementId,
                'campaign_id' => $campaignId,
                'user_id' => $userId,
                'usage_id' => $usageId,
                'accounting_entry_id' => $accountingEntryId,
                'approved_video_job_id' => $videoJobId,
                'agreed_points' => $agreedPoints,
                'revenue_sar' => $quote['revenue_sar'],
                'provider_cost_sar' => $quote['provider_cost_sar'],
                'confirmed_provider_cost_sar' => $quote['confirmed_provider_cost_sar'],
                'estimated_provider_cost_sar' => $quote['estimated_provider_cost_sar'],
                'cost_basis' => $quote['cost_basis'],
                'operational_cost_sar' => $quote['operational_cost_sar'],
                'profit_sar' => $quote['profit_sar'],
                'balance_after' => $currentBalance - $agreedPoints,
                'status' => 'settled',
            ],
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof PDOException && (string) $e->getCode() === '23000') {
            $existing = $pdo->prepare('SELECT * FROM campaign_financial_settlements WHERE campaign_id = ? AND user_id = ? LIMIT 1');
            $existing->execute([$campaignId, $userId]);
            $row = $existing->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return [
                    'ok' => true,
                    'code' => 'already_settled',
                    'duplicate' => true,
                    'settlement' => $row,
                ];
            }
        }
        throw $e;
    }
}

/**
 * Cancel or expire an unapproved preview campaign atomically:
 * - Verifies campaign ownership under row lock BEFORE recording any extra expense.
 * - Deducts 0 customer points and posts 0 operational charges.
 * - Terminalizes pending video_jobs on cancel so workers never dispatch further scenes.
 * - Refuses expiration if a generation job is actively running.
 * - Refuses expiration of campaigns whose customer already paid points under the legacy per-item model.
 * - With $expireIdleHours, re-checks inactivity under the row lock so late customer activity wins.
 *
 * @param 'cancelled'|'expired' $mode
 * @param array<string,mixed>|null $extraPreviewExpense
 * @return array{ok:bool,code:string,duplicate?:bool,status?:string,preview_expense_sar?:float}
 */
function rateb_campaign_cancel_or_expire(PDO $pdo, int $campaignId, int $userId, string $mode = 'cancelled', ?array $extraPreviewExpense = null, ?int $expireIdleHours = null): array
{
    if ($campaignId < 1 || $userId < 1 || !in_array($mode, ['cancelled', 'expired'], true)) {
        return ['ok' => false, 'code' => 'invalid'];
    }

    $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $pdo->beginTransaction();
    try {
        $campStmt = $pdo->prepare('SELECT * FROM campaigns WHERE id = ? AND user_id = ?' . $lock);
        $campStmt->execute([$campaignId, $userId]);
        $campaign = $campStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($campaign)) {
            $pdo->rollBack();
            return ['ok' => false, 'code' => 'not_found'];
        }

        $financial = (string) ($campaign['financial_status'] ?? 'unsettled');
        $approval = (string) ($campaign['approval_status'] ?? 'preview');
        $currentStatus = (string) ($campaign['status'] ?? 'draft');

        if (in_array($financial, ['settled', 'historically_settled'], true)
            || $approval === 'approved'
            || in_array($currentStatus, ['ready', 'completed'], true)) {
            $pdo->rollBack();
            return ['ok' => false, 'code' => 'already_settled'];
        }

        if (is_array($extraPreviewExpense)) {
            $extraPreviewExpense['user_id'] = $userId;
            $extraPreviewExpense['campaign_id'] = $campaignId;
            rateb_record_preview_expense($pdo, $extraPreviewExpense);
        }

        if (in_array($currentStatus, ['cancelled', 'expired'], true) || in_array($approval, ['cancelled', 'expired'], true)) {
            $previewSar = rateb_campaign_preview_expense_total_sar($pdo, $campaignId, $userId);
            $pdo->commit();
            return [
                'ok' => true,
                'code' => 'already_' . $currentStatus,
                'duplicate' => true,
                'status' => $currentStatus,
                'preview_expense_sar' => $previewSar,
            ];
        }

        // Expiration must never interrupt an actively running generation job.
        if ($mode === 'expired' && rateb_campaign_has_active_generation($pdo, $campaignId, $userId, $lock)) {
            $pdo->rollBack();
            return ['ok' => false, 'code' => 'generation_in_progress'];
        }
        if ($mode === 'expired' && rateb_campaign_legacy_net_points_paid($pdo, $campaignId, $userId) > 0) {
            $pdo->rollBack();
            return ['ok' => false, 'code' => 'legacy_paid'];
        }
        if ($mode === 'expired' && $expireIdleHours !== null) {
            $idle = $pdo->prepare('SELECT 1 FROM campaigns WHERE id = ? AND COALESCE(last_activity_at, updated_at, created_at) < DATE_SUB(NOW(), INTERVAL ? HOUR)');
            $idle->execute([$campaignId, max(1, $expireIdleHours)]);
            if ($idle->fetchColumn() === false) {
                $pdo->rollBack();
                return ['ok' => false, 'code' => 'recent_activity'];
            }
        }

        // Terminalize pending/running video jobs so background workers never dispatch subsequent scenes.
        $pdo->prepare(
            "UPDATE video_jobs
             SET status = 'failed',
                 error_code = ?,
                 lock_token = NULL,
                 locked_until = NULL
             WHERE campaign_id = ? AND user_id = ? AND status IN ('queued', 'processing')"
        )->execute([$mode === 'expired' ? 'campaign_expired' : 'campaign_cancelled', $campaignId, $userId]);

        // Close any open uncharged preview usage_events without touching customer credits_balance.
        $pdo->prepare(
            "UPDATE usage_events
             SET status = 'failed'
             WHERE campaign_id = ? AND user_id = ? AND status = 'reserved' AND credits_deducted = 0"
        )->execute([$campaignId, $userId]);

        $financialTarget = $mode === 'expired' ? 'expired_unbilled' : 'cancelled_unbilled';
        $tsCol = $mode === 'expired' ? 'expired_at' : 'cancelled_at';

        $upd = $pdo->prepare(
            "UPDATE campaigns
             SET status = ?,
                 approval_status = ?,
                 financial_status = ?,
                 {$tsCol} = NOW(),
                 last_activity_at = NOW(),
                 updated_at = NOW()
             WHERE id = ? AND user_id = ? AND financial_status = 'unsettled'"
        );
        $upd->execute([$mode, $mode, $financialTarget, $campaignId, $userId]);
        if ($upd->rowCount() !== 1) {
            $pdo->rollBack();
            return ['ok' => false, 'code' => 'conflict'];
        }

        $previewSar = rateb_campaign_preview_expense_total_sar($pdo, $campaignId, $userId);
        $pdo->commit();

        return [
            'ok' => true,
            'code' => $mode,
            'duplicate' => false,
            'status' => $mode,
            'preview_expense_sar' => $previewSar,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Expire stale unapproved preview campaigns using reliable activity timestamps
 * and excluding any campaign with active video or open reservation jobs.
 *
 * $dryRun lists what would expire without writing anything. One failing campaign never stops the batch.
 *
 * @return array{expired:int,campaign_ids:list<int>,skipped_legacy_paid:list<int>,skipped_recent_activity:list<int>,failed_ids:list<int>,dry_run?:bool,would_expire?:list<int>}
 */
function rateb_campaign_expire_due_batch(PDO $pdo, int $ttlHours = 72, int $limit = 100, bool $dryRun = false): array
{
    $ttlHours = max(1, $ttlHours);
    $limit = max(1, min(500, $limit));

    $stmt = $pdo->prepare(
        "SELECT c.id, c.user_id
         FROM campaigns c
         WHERE c.approval_status = 'preview'
           AND c.financial_status = 'unsettled'
           AND c.status IN ('draft', 'in_progress')
           AND COALESCE(c.last_activity_at, c.updated_at, c.created_at) < DATE_SUB(NOW(), INTERVAL ? HOUR)
           AND NOT EXISTS (
               SELECT 1 FROM video_jobs j
               WHERE j.campaign_id = c.id AND j.status IN ('queued', 'processing')
           )
           AND NOT EXISTS (
               SELECT 1 FROM usage_events u
               WHERE u.campaign_id = c.id AND u.status = 'reserved'
                 AND u.created_at >= DATE_SUB(NOW(), INTERVAL 30 MINUTE)
           )
         ORDER BY c.id ASC
         LIMIT " . $limit
    );
    $stmt->execute([$ttlHours]);
    $expiredIds = [];
    $wouldExpire = [];
    $skippedLegacy = [];
    $skippedRecent = [];
    $failedIds = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $campaignId = (int) $row['id'];
        $userId = (int) $row['user_id'];
        if (rateb_campaign_legacy_net_points_paid($pdo, $campaignId, $userId) > 0) {
            $skippedLegacy[] = $campaignId;
            continue;
        }
        if ($dryRun) {
            $wouldExpire[] = $campaignId;
            continue;
        }
        try {
            $res = rateb_campaign_cancel_or_expire($pdo, $campaignId, $userId, 'expired', null, $ttlHours);
        } catch (Throwable) {
            $failedIds[] = $campaignId;
            continue;
        }
        if (!empty($res['ok']) && empty($res['duplicate'])) {
            $expiredIds[] = $campaignId;
        } elseif (($res['code'] ?? '') === 'legacy_paid') {
            $skippedLegacy[] = $campaignId;
        } elseif (($res['code'] ?? '') === 'recent_activity') {
            $skippedRecent[] = $campaignId;
        }
    }

    $result = [
        'expired' => count($expiredIds),
        'campaign_ids' => $expiredIds,
        'skipped_legacy_paid' => $skippedLegacy,
        'skipped_recent_activity' => $skippedRecent,
        'failed_ids' => $failedIds,
    ];
    if ($dryRun) {
        $result['dry_run'] = true;
        $result['would_expire'] = $wouldExpire;
    }
    return $result;
}
