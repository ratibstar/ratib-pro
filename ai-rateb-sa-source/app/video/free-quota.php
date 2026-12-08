<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/media/root.php';

/**
 * Free-only online video quota helpers.
 * Funding/entitlement eligibility permits only a controlled verification attempt.
 * Customer dispatch additionally requires authoritative completed-render evidence.
 */

/** @return list<string> */
function rateb_video_free_provider_order(): array
{
    // Free CogVideoX-Flash (Zhipu) first when entitled, then Agnes → Magic Hour → paid backups → Replicate.
    return ['zhipu', 'agnes', 'magic_hour', 'fal', 'runware', 'replicate'];
}

/**
 * Explicit company approval for a paid video backup (never auto-purchase).
 */
function rateb_video_paid_backup_approved(string $provider): bool
{
    $provider = strtolower(trim($provider));
    $global = strtolower(trim((string) rateb_video_env('RATEB_VIDEO_PAID_APPROVED')));
    if (in_array($global, ['1', 'on', 'true', 'yes'], true)) {
        return true;
    }
    $map = [
        'fal' => 'RATEB_FAL_PAID_APPROVED',
        'runware' => 'RATEB_RUNWARE_PAID_APPROVED',
    ];
    $env = $map[$provider] ?? '';
    if ($env === '') {
        return false;
    }
    $value = strtolower(trim((string) rateb_video_env($env)));
    return in_array($value, ['1', 'on', 'true', 'yes'], true);
}

function rateb_video_free_only_mode(): bool
{
    $flag = strtolower(trim((string) rateb_video_env('RATEB_VIDEO_FREE_ONLY')));
    if (in_array($flag, ['1', 'on', 'true', 'yes'], true)) {
        return true;
    }
    if (in_array($flag, ['0', 'off', 'false', 'no'], true)) {
        return false;
    }
    $choice = strtolower(trim((string) rateb_video_env('RATEB_VIDEO_PROVIDER')));
    return in_array($choice, ['free', 'free_chain'], true);
}

function rateb_video_free_entitlement_flag(string $provider): bool
{
    $map = [
        'zhipu' => 'RATEB_ZHIPU_FREE_ENTITLEMENT',
        'agnes' => 'RATEB_AGNES_FREE_ENTITLEMENT',
        'magic_hour' => 'RATEB_MAGIC_HOUR_FREE_ENTITLEMENT',
        'replicate' => 'RATEB_REPLICATE_FREE_ENTITLEMENT',
        'runware' => 'RATEB_RUNWARE_FREE_ENTITLEMENT',
    ];
    $env = $map[$provider] ?? '';
    if ($env === '') {
        return false;
    }
    $value = strtolower(trim((string) rateb_video_env($env)));
    return in_array($value, ['1', 'on', 'true', 'yes'], true);
}

/**
 * True for free-only free_chain when at least one FREE_AVAILABLE provider is eligible
 * and no paid-approved backup is eligible. Skips RATEB point reserve/charge.
 * Never applies to Runway/private/local.
 */
function rateb_video_free_agnes_no_credit(): bool
{
    if (!rateb_video_free_only_mode()) {
        return false;
    }
    $anyFree = false;
    foreach (rateb_video_free_provider_order() as $name) {
        $status = rateb_video_free_provider_status($name, false);
        if (empty($status['eligible'])) {
            continue;
        }
        if (!empty($status['free_available'])) {
            $anyFree = true;
            continue;
        }
        // Paid-eligible provider in the chain → keep normal customer billing.
        return false;
    }
    return $anyFree;
}

/** @return list<string> */
function rateb_video_ready_scene_providers(mixed $storyboard): array
{
    $scenes = is_string($storyboard) ? json_decode($storyboard, true) : $storyboard;
    if (!is_array($scenes)) {
        return [];
    }
    $allowed = array_fill_keys(rateb_video_free_provider_order(), true);
    $providers = [];
    foreach ($scenes as $scene) {
        if (!is_array($scene) || ($scene['status'] ?? null) !== 'ready') {
            continue;
        }
        $taskId = trim((string) ($scene['task_id'] ?? ''));
        if (!str_contains($taskId, ':')) {
            continue;
        }
        [$name, $task] = explode(':', $taskId, 2);
        $name = strtolower(trim($name));
        if (trim($task) !== '' && isset($allowed[$name])) {
            $providers[$name] = true;
        }
    }
    return array_keys($providers);
}

function rateb_video_playable_mp4(string $path): bool
{
    if (!is_file($path) || !is_readable($path) || (int) @filesize($path) < 12) {
        return false;
    }
    $handle = @fopen($path, 'rb');
    if (!is_resource($handle)) {
        return false;
    }
    $header = (string) fread($handle, 64);
    fclose($handle);
    return str_contains($header, 'ftyp');
}

/** @param array<string,mixed> $job @return list<string> */
function rateb_video_completed_job_providers(array $job): array
{
    if (($job['status'] ?? null) !== 'completed'
        || (int) ($job['output_media_id'] ?? 0) < 1
        || (int) ($job['campaign_id'] ?? 0) < 1
        || (int) ($job['user_id'] ?? 0) < 1
        || (int) ($job['media_user_id'] ?? 0) !== (int) ($job['user_id'] ?? 0)
        || ($job['media_source'] ?? null) !== 'ai'
        || ($job['media_kind'] ?? null) !== 'video') {
        return [];
    }
    $storedName = (string) ($job['stored_name'] ?? '');
    if (preg_match('/^[a-f0-9]{32}\.mp4$/', $storedName) !== 1) {
        return [];
    }
    $path = rtrim((string) MEDIA_ROOT, '/\\') . '/' . (int) $job['campaign_id'] . '/' . $storedName;
    return rateb_video_playable_mp4($path)
        ? rateb_video_ready_scene_providers($job['storyboard'] ?? null)
        : [];
}

/**
 * Accepted requests are submission evidence only. Render verification comes
 * exclusively from completed owned AI-video jobs with validated MP4 output, or
 * owner-proof records written only after a validated MP4.
 *
 * @return array<string,array{submitted:bool,create_verified:bool,terminal:bool,mp4:bool}>
 */
function rateb_video_render_evidence(?PDO $pdo = null): array
{
    $evidence = array_fill_keys(rateb_video_free_provider_order(), [
        'submitted' => false,
        'create_verified' => false,
        'terminal' => false,
        'mp4' => false,
    ]);
    $lines = is_readable(rateb_video_free_audit_path())
        ? @file(rateb_video_free_audit_path(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
        : false;
    foreach (is_array($lines) ? $lines : [] as $line) {
        $row = json_decode((string) $line, true);
        $name = is_array($row) ? strtolower((string) ($row['provider'] ?? '')) : '';
        if (!isset($evidence[$name])) {
            continue;
        }
        $event = (string) ($row['event'] ?? '');
        if ($event === 'accepted') {
            $evidence[$name]['submitted'] = true;
        } elseif ($event === 'owner_free_proof_accepted' && ($row['mp4_validated'] ?? null) === true) {
            $evidence[$name] = [
                'submitted' => true,
                'create_verified' => true,
                'terminal' => true,
                'mp4' => true,
            ];
        }
    }

    $pdo ??= ($GLOBALS['pdo'] ?? null) instanceof PDO ? $GLOBALS['pdo'] : null;
    if (!$pdo instanceof PDO) {
        return $evidence;
    }
    try {
        $jobs = $pdo->query("SELECT j.id, j.storyboard, j.status, j.output_media_id, j.user_id,
                m.campaign_id, m.user_id AS media_user_id, m.source AS media_source,
                m.kind AS media_kind, m.stored_name
            FROM video_jobs j
            INNER JOIN campaign_media m ON m.id = j.output_media_id
                AND m.user_id = j.user_id AND m.source = 'ai' AND m.kind = 'video'
            WHERE j.status = 'completed' AND j.output_media_id IS NOT NULL
            ORDER BY j.id DESC LIMIT 1000");
        foreach ($jobs ? $jobs->fetchAll(PDO::FETCH_ASSOC) : [] as $job) {
            foreach (rateb_video_completed_job_providers($job) as $name) {
                $evidence[$name] = [
                    'submitted' => true,
                    'create_verified' => true,
                    'terminal' => true,
                    'mp4' => true,
                ];
            }
        }
    } catch (Throwable) {
        // Missing or unreadable evidence fails closed.
    }
    return $evidence;
}

function rateb_video_create_success_proven(string $provider, ?PDO $pdo = null): bool
{
    $provider = strtolower(trim($provider));
    return $provider !== ''
        && !empty(rateb_video_render_evidence($pdo)[$provider]['create_verified']);
}

/** @return array{eligible_for_verification:bool,customer_dispatch_ready:bool} */
function rateb_video_eligibility_policy(
    bool $configured,
    bool $authenticated,
    bool $fundingUsable,
    bool $createVerified
): array {
    $verification = $configured && $authenticated && $fundingUsable;
    return [
        'eligible_for_verification' => $verification,
        'customer_dispatch_ready' => $verification && $createVerified,
    ];
}

/**
 * @return array{
 *   provider:string,
 *   configured:bool,
 *   authenticated:bool,
 *   free_entitlement_flag:bool,
 *   funding_usable:bool,
 *   eligible_for_verification:bool,
 *   create_verified:bool,
 *   customer_dispatch_ready:bool,
 *   free_quota_verified:bool,
 *   quota_status:string,
 *   free_available:bool,
 *   eligible:bool,
 *   last_error:string,
 *   last_success_at:string,
 *   exhausted:bool,
 *   notes:string
 * }
 */
function rateb_video_free_provider_status(string $provider, bool $probe = false): array
{
    $provider = strtolower(trim($provider));
    $createVerified = rateb_video_create_success_proven($provider);
    $base = [
        'provider' => $provider,
        'configured' => false,
        'authenticated' => false,
        'free_entitlement_flag' => rateb_video_free_entitlement_flag($provider),
        'funding_usable' => false,
        'eligible_for_verification' => false,
        'create_verified' => $createVerified,
        'customer_dispatch_ready' => false,
        'free_quota_verified' => false,
        'quota_status' => 'UNKNOWN',
        'free_available' => false,
        'eligible' => false,
        'last_error' => '',
        'last_success_at' => rateb_video_free_audit_last_success($provider),
        'exhausted' => rateb_video_free_audit_exhausted($provider),
        'notes' => '',
    ];
    if ($base['exhausted']) {
        $base['quota_status'] = 'EXHAUSTED';
        $base['notes'] = 'Previous free-quota exhaustion recorded in audit log.';
        return $base;
    }

    $fundedPaid = false;
    $freeFunding = false;

    if ($provider === 'zhipu') {
        $adapter = new ZhipuCogVideoXFlashProvider();
        $base['configured'] = $adapter->configured();
        $freeFunding = $base['free_entitlement_flag'];
        $base['notes'] = 'Zhipu CogVideoX-Flash. Key/entitlement may permit controlled verification only. First $0 proof uses owner one-shot permit; customer dispatch requires a completed validated render.';
        if ($probe && $base['configured']) {
            $probeResult = $adapter->probeAccount();
            if (!$probeResult['ok']) {
                $base['last_error'] = (string) ($probeResult['error'] ?? 'probe_failed');
            } else {
                $base['authenticated'] = true;
            }
        }
    } elseif ($provider === 'agnes') {
        $adapter = new AgnesVideoProvider();
        $base['configured'] = $adapter->configured();
        $freeFunding = $base['free_entitlement_flag'];
        $base['notes'] = 'Agnes Flash. Angel $0 docs and entitlement flags are not render proof. Customer dispatch requires a completed validated render.';
        if ($probe && $base['configured']) {
            $probeResult = $adapter->probeAccount();
            if (!$probeResult['ok']) {
                $base['last_error'] = (string) ($probeResult['error'] ?? 'probe_failed');
            } else {
                $base['authenticated'] = true;
            }
        }
    } elseif ($provider === 'magic_hour') {
        $adapter = new MagicHourVideoProvider();
        $base['configured'] = $adapter->configured();
        $base['notes'] = 'Magic Hour LTX. Account credits/auth permit verification only; customer dispatch requires a completed validated render.';
        if ($probe && $base['configured']) {
            $probeResult = $adapter->probeAccount();
            if (!$probeResult['ok']) {
                $base['last_error'] = (string) ($probeResult['error'] ?? 'probe_failed');
            } else {
                $base['authenticated'] = true;
                $tier = strtolower((string) ($probeResult['tier'] ?? ''));
                $auto = strtolower((string) ($probeResult['auto_reload'] ?? ''));
                $credits = (int) ($probeResult['credits'] ?? 0);
                $minCredits = 96;
                if ($tier !== 'free' || !in_array($auto, ['disabled', 'off', 'false', '0', 'none', ''], true)) {
                    $base['notes'] .= ' Tier/auto_reload not free-safe (informational only).';
                } elseif ($credits < $minCredits) {
                    $base['notes'] .= ' Credits below one free render (informational only; not EXHAUSTED without create proof latch).';
                } else {
                    $freeFunding = $base['free_entitlement_flag'];
                    $base['notes'] .= ' Free credits observed (value redacted; not create proof).';
                }
            }
        }
    } elseif ($provider === 'replicate') {
        $adapter = new ReplicateVideoProvider();
        $base['configured'] = $adapter->configured();
        $freeFunding = $base['free_entitlement_flag'];
        $base['notes'] = 'Replicate minimax/video-01. Try-for-Free docs and entitlement are not render proof. Customer dispatch requires a completed validated render.';
        if ($probe && $base['configured']) {
            $probeResult = $adapter->probeAccount();
            if (!$probeResult['ok']) {
                $base['last_error'] = (string) ($probeResult['error'] ?? 'probe_failed');
            } else {
                $base['authenticated'] = true;
            }
        }
    } elseif ($provider === 'runware') {
        $adapter = new RunwareVideoProvider();
        $base['configured'] = $adapter->configured();
        $base['notes'] = 'Runware. Usable funded balance permits verification only; customer dispatch requires a completed validated render.';
        $balance = null;
        if ($probe && $base['configured']) {
            $probeResult = $adapter->probeAccount();
            if (!$probeResult['ok']) {
                $base['last_error'] = (string) ($probeResult['error'] ?? 'probe_failed');
            } else {
                $base['authenticated'] = true;
                $balance = (float) ($probeResult['balance'] ?? 0);
                if ($balance <= 0) {
                    $base['notes'] .= ' Account balance is 0 (informational).';
                } else {
                    $base['notes'] .= ' Balance observed (value redacted; not create proof).';
                    if (rateb_video_paid_backup_approved('runware') && $balance >= 1.0) {
                        $fundedPaid = true;
                    }
                }
            }
        }
        $base['balance_usd'] = $balance;
    } elseif ($provider === 'fal') {
        $adapter = new FalVideoProvider();
        $base['configured'] = $adapter->configured();
        $base['notes'] = 'Paid fal.ai MiniMax I2V. Paid approval permits verification only; customer dispatch requires a completed validated render.';
        if ($probe && $base['configured']) {
            $probeResult = $adapter->probeAccount();
            if (!$probeResult['ok']) {
                $base['last_error'] = (string) ($probeResult['error'] ?? 'probe_failed');
            } else {
                $base['authenticated'] = true;
                if (rateb_video_paid_backup_approved('fal')) {
                    $fundedPaid = true;
                } else {
                    $base['notes'] .= ' Credentials present but paid approval flag not set.';
                }
            }
        } elseif ($base['configured'] && rateb_video_paid_backup_approved('fal')) {
            $fundedPaid = true;
        }
    } else {
        $base['notes'] = 'Unknown provider.';
        return $base;
    }

    // A validated completed render proves historical authentication. A live probe,
    // when explicitly requested by an operator page, proves current authentication.
    if (!$probe && $createVerified && $base['configured']) {
        $base['authenticated'] = true;
    }

    $base['funding_usable'] = ($freeFunding || $fundedPaid) && !$base['exhausted'];
    $policy = rateb_video_eligibility_policy(
        $base['configured'],
        $base['authenticated'],
        $base['funding_usable'],
        $createVerified
    );
    $base['eligible_for_verification'] = $policy['eligible_for_verification'];
    $base['customer_dispatch_ready'] = $policy['customer_dispatch_ready'];

    // Funding/auth eligibility permits an explicit controlled verification attempt.
    // It never establishes completed-render evidence or customer dispatch readiness.
    if ($freeFunding && $base['configured'] && !$base['exhausted']) {
        $base['quota_status'] = 'VERIFIED_FREE';
        $base['free_quota_verified'] = true;
    } elseif ($fundedPaid && $base['configured'] && !$base['exhausted']) {
        $base['quota_status'] = 'FUNDED_PAID';
    } else {
        $base['quota_status'] = 'UNKNOWN';
    }

    $base['free_available'] = $base['free_quota_verified'];
    // Legacy key consumed by customer dispatch code: now explicitly aliases the
    // stricter customer state, never verification-attempt eligibility.
    $base['eligible'] = $base['customer_dispatch_ready'];
    return $base;
}

/** @return list<array<string,mixed>> */
function rateb_video_free_provider_statuses(bool $probe = false): array
{
    $rows = [];
    foreach (rateb_video_free_provider_order() as $name) {
        $rows[] = rateb_video_free_provider_status($name, $probe);
    }
    return $rows;
}

function rateb_video_free_audit_path(): string
{
    $root = defined('MEDIA_ROOT') ? (string) MEDIA_ROOT : (dirname(__DIR__, 2) . '/storage');
    return rtrim($root, '/\\') . '/_video_free_audit.jsonl';
}

/** @param array<string,mixed> $row */
function rateb_video_free_audit_write(array $row): void
{
    $row['ts'] = gmdate('c');
    unset($row['api_key'], $row['token'], $row['authorization'], $row['prompt_image'], $row['image']);
    if (isset($row['prompt']) && is_string($row['prompt'])) {
        $row['prompt'] = mb_substr($row['prompt'], 0, 180);
    }
    $line = json_encode($row, JSON_UNESCAPED_UNICODE);
    if (!is_string($line) || $line === '') {
        return;
    }
    $path = rateb_video_free_audit_path();
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    @file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX);
}

function rateb_video_free_audit_mark_exhausted(string $provider, string $reason): void
{
    rateb_video_free_audit_write([
        'event' => 'quota_exhausted',
        'provider' => $provider,
        'reason' => $reason,
    ]);
}

function rateb_video_free_audit_exhausted(string $provider): bool
{
    $path = rateb_video_free_audit_path();
    if (!is_readable($path)) {
        return false;
    }
    $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return false;
    }
    $provider = strtolower($provider);
    foreach (array_reverse($lines) as $line) {
        $row = json_decode((string) $line, true);
        if (!is_array($row) || strtolower((string) ($row['provider'] ?? '')) !== $provider) {
            continue;
        }
        $event = (string) ($row['event'] ?? '');
        if ($event === 'quota_reset') {
            return false;
        }
        if ($event === 'quota_exhausted') {
            return true;
        }
    }
    return false;
}

function rateb_video_free_audit_last_success(string $provider): string
{
    $path = rateb_video_free_audit_path();
    if (!is_readable($path)) {
        return '';
    }
    $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return '';
    }
    $provider = strtolower($provider);
    foreach (array_reverse($lines) as $line) {
        $row = json_decode((string) $line, true);
        if (!is_array($row)) {
            continue;
        }
        if (strtolower((string) ($row['provider'] ?? '')) === $provider
            && ($row['event'] ?? null) === 'owner_free_proof_accepted'
            && ($row['mp4_validated'] ?? null) === true) {
            return (string) ($row['ts'] ?? '');
        }
    }
    return '';
}

function rateb_video_free_error_is_quota(string $code, string $body = ''): bool
{
    $blob = strtolower($code . ' ' . $body);
    // http_429 / video_queue_full is capacity, not permanent free-entitlement exhaustion.
    // Do not latch providers offline forever on transient queue pressure.
    if (in_array($code, ['http_429', '429'], true) || str_contains($blob, 'video_queue_full') || str_contains($blob, 'queue is full')) {
        return false;
    }
    if (in_array($code, ['rejected_credit', 'quota_exhausted', 'http_402'], true)) {
        return true;
    }
    return (bool) preg_match('/\b(credit|quota|billing|payment required|insufficient|out of credit|free.?run)\b/', $blob);
}

/** Clear a mistaken or expired free-quota exhaustion latch. */
function rateb_video_free_audit_reset(string $provider, string $reason = 'manual_reset'): void
{
    rateb_video_free_audit_write([
        'event' => 'quota_reset',
        'provider' => $provider,
        'reason' => $reason,
    ]);
}
