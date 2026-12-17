<?php
declare(strict_types=1);

/**
 * Video provider status + evidence helpers (Runware-only).
 * Legacy free-chain quota/failover permanently removed.
 * Paid approval helpers live in provider.php.
 */

/** @return list<string> */
function rateb_video_free_provider_order(): array
{
    return ['runware'];
}

/**
 * @return array<string,mixed>
 */
function rateb_video_free_provider_status(string $provider, bool $probe = false): array
{
    unset($probe);
    $provider = strtolower(trim($provider));
    if ($provider !== 'runware') {
        return [
            'provider' => $provider,
            'eligible' => false,
            'free_available' => false,
            'configured' => false,
            'authenticated' => false,
            'funding_usable' => false,
            'eligible_for_verification' => false,
            'free_quota_verified' => false,
            'create_verified' => false,
            'customer_dispatch_ready' => false,
            'quota_status' => 'REMOVED',
            'notes' => 'Legacy provider permanently removed.',
        ];
    }

    if (!function_exists('rateb_video_env')) {
        require_once __DIR__ . '/provider.php';
    }
    $configured = trim((string) rateb_video_env('RUNWARE_API_KEY')) !== '';
    $cap = [];
    if (function_exists('rateb_video_production_capacity_load')) {
        $cap = rateb_video_production_capacity_load();
    } elseif (is_file(__DIR__ . '/production-capacity.php')) {
        require_once __DIR__ . '/production-capacity.php';
        $cap = rateb_video_production_capacity_load();
    }
    $row = is_array($cap['providers']['runware'] ?? null) ? $cap['providers']['runware'] : [];
    $createVerified = !empty($row['create_verified']) || (!empty($row['last_create_ok']));
    $paidOk = function_exists('rateb_video_paid_backup_approved') && rateb_video_paid_backup_approved('runware');
    $dispatch = $configured && $createVerified && $paidOk;

    return [
        'provider' => 'runware',
        'eligible' => $dispatch,
        'free_available' => false,
        'configured' => $configured,
        'authenticated' => $configured,
        'funding_usable' => $configured,
        'eligible_for_verification' => $configured && $paidOk,
        'free_quota_verified' => false,
        'create_verified' => $createVerified,
        'customer_dispatch_ready' => $dispatch,
        'quota_status' => $configured ? ($paidOk ? 'PAID_APPROVED' : 'PAID_NOT_APPROVED') : 'NOT_CONFIGURED',
        'notes' => 'Sole external AI video provider (Runware).',
    ];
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

function rateb_video_free_audit_reset(string $provider, string $reason = 'manual_reset'): void
{
    unset($provider, $reason);
}
