<?php
declare(strict_types=1);

/**
 * Provider monitoring side of the campaign acceptance gate. Never include from a customer
 * request: refreshing performs provider account verification (funding read). Operator-run
 * only via cli/campaign-capacity-snapshot.php; no cron is installed by this file.
 *
 * Create evidence counts only genuinely completed AI videos:
 *   - video_jobs completed with a stored AI video output (vendor from the scene task id), or
 *   - owner free-proof audit rows written after an MP4 was downloaded and validated.
 * The capacity log's create_verified flag is NOT used: the dispatcher sets it on provider
 * "accepted", which is not a finished video. Env/entitlement flags and keys never count.
 */

require_once __DIR__ . '/campaign-capacity-snapshot.php';

/**
 * @return array<string,array{kind:string,ref:string,at:string}>
 */
function rateb_campaign_capacity_monitor_evidence(PDO $pdo, string $auditPath): array
{
    $groups = rateb_campaign_capacity_independence_groups();
    $evidence = [];
    $keep = static function (string $provider, string $kind, string $ref, int $ts) use (&$evidence, $groups): void {
        if (!isset($groups[$provider]) || $ts <= 0) {
            return;
        }
        $current = isset($evidence[$provider]) ? (int) strtotime($evidence[$provider]['at']) : 0;
        if ($ts > $current) {
            $evidence[$provider] = ['kind' => $kind, 'ref' => $ref, 'at' => gmdate('Y-m-d\TH:i:s\Z', $ts)];
        }
    };

    $jobs = $pdo->query("SELECT j.id, j.provider, j.storyboard, UNIX_TIMESTAMP(j.updated_at) AS updated_ts FROM video_jobs j
        INNER JOIN campaign_media m ON m.id = j.output_media_id AND m.user_id = j.user_id AND m.source = 'ai' AND m.kind = 'video'
        WHERE j.status = 'completed' AND j.output_media_id IS NOT NULL
        ORDER BY j.id DESC LIMIT 1000");
    foreach ($jobs ? $jobs->fetchAll(PDO::FETCH_ASSOC) : [] as $job) {
        $vendors = [];
        $scenes = json_decode((string) ($job['storyboard'] ?? ''), true);
        foreach (is_array($scenes) ? $scenes : [] as $scene) {
            $task = is_array($scene) ? (string) ($scene['task_id'] ?? '') : '';
            if (str_contains($task, ':')) {
                $vendors[strtolower(explode(':', $task, 2)[0])] = true;
            }
        }
        if ($vendors === []) {
            $vendors[strtolower((string) ($job['provider'] ?? ''))] = true;
        }
        $ts = (int) ($job['updated_ts'] ?? 0);
        foreach (array_keys($vendors) as $vendor) {
            $keep($vendor, 'completed_video_job', 'video_job:' . (int) $job['id'], $ts);
        }
    }

    $lines = is_readable($auditPath) ? @file($auditPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;
    foreach (is_array($lines) ? $lines : [] as $line) {
        $row = json_decode((string) $line, true);
        if (!is_array($row) || ($row['event'] ?? '') !== 'owner_free_proof_accepted' || ($row['mp4_validated'] ?? null) !== true) {
            continue;
        }
        $task = trim((string) ($row['task_id'] ?? ''));
        $ts = strtotime((string) ($row['ts'] ?? ''));
        if ($task !== '') {
            $keep(strtolower((string) ($row['provider'] ?? '')), 'owner_free_proof_mp4', 'audit_task:' . mb_substr($task, 0, 120), $ts === false ? 0 : $ts);
        }
    }
    return $evidence;
}

/**
 * Local negative signals: free-quota exhaustion latch and active create blocks / cooldowns.
 *
 * @return array<string,array{exhausted:bool,blocked_until:string}>
 */
function rateb_campaign_capacity_monitor_negatives(string $auditPath, string $capacityPath, string $registryPath, int $now): array
{
    $out = [];
    foreach (array_keys(rateb_campaign_capacity_independence_groups()) as $name) {
        $out[$name] = ['exhausted' => false, 'blocked_until' => 0];
    }
    $lines = is_readable($auditPath) ? @file($auditPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;
    foreach (is_array($lines) ? $lines : [] as $line) {
        $row = json_decode((string) $line, true);
        $name = is_array($row) ? strtolower((string) ($row['provider'] ?? '')) : '';
        if (!isset($out[$name])) {
            continue;
        }
        if (($row['event'] ?? '') === 'quota_exhausted') {
            $out[$name]['exhausted'] = true;
        } elseif (($row['event'] ?? '') === 'quota_reset') {
            $out[$name]['exhausted'] = false;
        }
    }
    foreach ([[$capacityPath, 'create_blocked_until'], [$registryPath, 'cooldown_until']] as [$path, $field]) {
        $decoded = is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;
        $providers = is_array($decoded['providers'] ?? null) ? $decoded['providers'] : [];
        foreach ($providers as $name => $row) {
            $name = strtolower((string) $name);
            $until = is_array($row) ? strtotime((string) ($row[$field] ?? '')) : false;
            if (isset($out[$name]) && $until !== false && $until > $now) {
                $out[$name]['blocked_until'] = max($out[$name]['blocked_until'], $until);
            }
        }
    }
    $result = [];
    foreach ($out as $name => $row) {
        $result[$name] = [
            'exhausted' => $row['exhausted'],
            'blocked_until' => $row['blocked_until'] > 0 ? gmdate('Y-m-d\TH:i:s\Z', $row['blocked_until']) : '',
        ];
    }
    return $result;
}

/**
 * Pure snapshot builder. Providers without genuine create evidence stay create_verified=false.
 *
 * @param array<string,array{kind:string,ref:string,at:string}> $evidence
 * @param array<string,array{exhausted:bool,blocked_until:string}> $negatives
 * @return array<string,mixed>
 */
function rateb_campaign_capacity_monitor_build(array $evidence, array $negatives, ?float $fundedUsd, int $now): array
{
    $providers = [];
    foreach (array_keys(rateb_campaign_capacity_independence_groups()) as $name) {
        $proof = $evidence[$name] ?? null;
        $valid = is_array($proof)
            && in_array($proof['kind'] ?? null, RATEB_CAPACITY_EVIDENCE_KINDS, true)
            && trim((string) ($proof['ref'] ?? '')) !== ''
            && rateb_campaign_capacity_time($proof['at'] ?? null) !== null;
        $providers[$name] = [
            'create_verified' => $valid,
            'evidence' => $valid ? ['kind' => (string) $proof['kind'], 'ref' => (string) $proof['ref'], 'at' => (string) $proof['at']] : null,
            'exhausted' => (bool) ($negatives[$name]['exhausted'] ?? true),
            'blocked_until' => (string) ($negatives[$name]['blocked_until'] ?? ''),
        ];
    }
    $stamp = gmdate('Y-m-d\TH:i:s\Z', $now);
    return [
        'schema' => RATEB_CAPACITY_SNAPSHOT_SCHEMA,
        'generator' => RATEB_CAPACITY_SNAPSHOT_GENERATOR,
        'generated_at' => $stamp,
        'funding' => $fundedUsd === null
            ? ['usd' => null, 'verified_at' => null, 'source' => 'unavailable']
            : ['usd' => round(max(0.0, $fundedUsd), 4), 'verified_at' => $stamp, 'source' => 'runware_account'],
        'providers' => $providers,
    ];
}

/**
 * Operator-run refresh: local evidence + funding read from the provider account, then an
 * atomic signed write. Returns the redacted decision the customer gate will see.
 *
 * @return array<string,mixed>
 */
function rateb_campaign_capacity_monitor_refresh(PDO $pdo): array
{
    $secret = rateb_campaign_capacity_snapshot_secret();
    if ($secret === '') {
        throw new RuntimeException('capacity_snapshot_secret_missing');
    }
    $root = rtrim(defined('MEDIA_ROOT') ? (string) MEDIA_ROOT : (dirname(__DIR__, 2) . '/storage'), '/\\');
    $now = time();
    $evidence = rateb_campaign_capacity_monitor_evidence($pdo, $root . '/_video_free_audit.jsonl');
    $negatives = rateb_campaign_capacity_monitor_negatives(
        $root . '/_video_free_audit.jsonl',
        $root . '/_video_production_capacity.json',
        $root . '/_video_provider_registry.json',
        $now
    );
    $funded = null;
    try {
        if (!function_exists('rateb_video_production_funded_usd_estimate')) {
            require_once __DIR__ . '/production-capacity.php';
        }
        $funded = rateb_video_production_funded_usd_estimate();
    } catch (Throwable) {
        $funded = null;
    }
    $snapshot = rateb_campaign_capacity_snapshot_sign(rateb_campaign_capacity_monitor_build($evidence, $negatives, $funded, $now), $secret);
    $path = rateb_campaign_capacity_snapshot_path();
    $tmp = $path . '.tmp-' . bin2hex(random_bytes(6));
    $json = json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    if (@file_put_contents($tmp, $json . "\n", LOCK_EX) === false) {
        throw new RuntimeException('capacity_snapshot_write_failed');
    }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('capacity_snapshot_write_failed');
    }
    return rateb_campaign_capacity_snapshot_evaluate($snapshot, $secret, $now);
}
