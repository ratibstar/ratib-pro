<?php
declare(strict_types=1);

/**
 * Local-only campaign acceptance snapshot.
 *
 * Customer requests decide campaign acceptance from this signed file only: no provider
 * code, no HTTP, no account checks, no writes. The snapshot is produced out of band by
 * app/video/campaign-capacity-monitor.php. Anything missing, unsigned, stale, malformed,
 * underfunded, or short of three independent create-verified providers denies.
 *
 * Create-verified means a recorded, genuinely completed AI video (stored completed job or
 * an MP4-validated owner proof). Env flags, API keys, entitlement flags, health probes,
 * HTTP connectivity, and provider "accepted" responses never qualify.
 */

require_once __DIR__ . '/../media/root.php';

const RATEB_CAPACITY_SNAPSHOT_SCHEMA = 'rateb.campaign_capacity_snapshot.v1';
const RATEB_CAPACITY_SNAPSHOT_GENERATOR = 'provider_monitor';
const RATEB_CAPACITY_SNAPSHOT_MAX_AGE = 900;
const RATEB_CAPACITY_SNAPSHOT_MAX_SKEW = 120;
const RATEB_CAPACITY_SNAPSHOT_MAX_BYTES = 65536;
const RATEB_CAPACITY_EVIDENCE_MAX_AGE = 2592000;
const RATEB_CAPACITY_MIN_FUNDED_USD = 1.0;
const RATEB_CAPACITY_MIN_INDEPENDENT = 3;
const RATEB_CAPACITY_EVIDENCE_KINDS = ['completed_video_job', 'owner_free_proof_mp4'];

/**
 * Independence groups for the AI video chain. fal and Replicate both default to the
 * upstream MiniMax video-01 model, so together they count as one independent provider.
 *
 * @return array<string,string>
 */
function rateb_campaign_capacity_independence_groups(): array
{
    return [
        'zhipu' => 'zhipu_cogvideox',
        'agnes' => 'agnes',
        'magic_hour' => 'magic_hour_ltx',
        'runware' => 'runware_pixverse',
        'fal' => 'minimax',
        'replicate' => 'minimax',
    ];
}

/** One canonical location for every entry point: MEDIA_ROOT from app/media/root.php, never storage/. */
function rateb_campaign_capacity_snapshot_path(): string
{
    $root = rtrim((string) MEDIA_ROOT, '/\\');
    if ($root === '') {
        throw new RuntimeException('media_root_unset');
    }
    return $root . '/_campaign_capacity_snapshot.json';
}

/** Signing secret: RATEB_CAPACITY_SNAPSHOT_SECRET, or the file in RATEB_CAPACITY_SNAPSHOT_SECRET_FILE. */
function rateb_campaign_capacity_snapshot_secret(): string
{
    $secret = getenv('RATEB_CAPACITY_SNAPSHOT_SECRET');
    if (!is_string($secret) || trim($secret) === '') {
        $path = getenv('RATEB_CAPACITY_SNAPSHOT_SECRET_FILE');
        if (!is_string($path) || $path === '') {
            $path = '/home/admin/.secrets/rateb_capacity_snapshot_hmac';
        }
        $secret = is_file($path) && is_readable($path) ? (string) file_get_contents($path) : '';
    }
    $secret = trim($secret);
    return strlen($secret) >= 32 ? $secret : '';
}

function rateb_campaign_capacity_snapshot_canonical(mixed $value): mixed
{
    if (!is_array($value)) {
        return $value;
    }
    if (!array_is_list($value)) {
        ksort($value, SORT_STRING);
    }
    foreach ($value as $key => $item) {
        $value[$key] = rateb_campaign_capacity_snapshot_canonical($item);
    }
    return $value;
}

/** @param array<string,mixed> $snapshot */
function rateb_campaign_capacity_snapshot_signature(array $snapshot, string $secret): string
{
    unset($snapshot['sig']);
    $json = json_encode(
        rateb_campaign_capacity_snapshot_canonical($snapshot),
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR
    );
    return hash_hmac('sha256', RATEB_CAPACITY_SNAPSHOT_SCHEMA . "\n" . $json, $secret);
}

/**
 * @param array<string,mixed> $snapshot
 * @return array<string,mixed>
 */
function rateb_campaign_capacity_snapshot_sign(array $snapshot, string $secret): array
{
    if (strlen($secret) < 32) {
        throw new RuntimeException('capacity_snapshot_secret_missing');
    }
    unset($snapshot['sig']);
    $snapshot['sig'] = rateb_campaign_capacity_snapshot_signature($snapshot, $secret);
    return $snapshot;
}

function rateb_campaign_capacity_time(mixed $value): ?int
{
    if (!is_string($value) || $value === '' || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $value) !== 1) {
        return null;
    }
    $ts = strtotime($value);
    return $ts === false ? null : $ts;
}

/**
 * Pure decision over decoded snapshot data. No I/O.
 *
 * @return array{ok:bool,code:string,ready:list<string>,groups:list<string>,funded_usd:float,age:?int}
 */
function rateb_campaign_capacity_snapshot_evaluate(mixed $snapshot, string $secret, int $now): array
{
    $deny = static fn (string $code, array $extra = []): array => array_merge(
        ['ok' => false, 'code' => $code, 'ready' => [], 'groups' => [], 'funded_usd' => 0.0, 'age' => null],
        $extra
    );
    if ($snapshot === null) {
        return $deny('snapshot_missing');
    }
    if (!is_array($snapshot) || array_is_list($snapshot)) {
        return $deny('snapshot_malformed');
    }
    if ($secret === '') {
        return $deny('snapshot_untrusted');
    }
    $sig = $snapshot['sig'] ?? null;
    if (!is_string($sig) || preg_match('/^[a-f0-9]{64}$/', $sig) !== 1) {
        return $deny('snapshot_untrusted');
    }
    try {
        $expected = rateb_campaign_capacity_snapshot_signature($snapshot, $secret);
    } catch (Throwable) {
        return $deny('snapshot_malformed');
    }
    if (!hash_equals($expected, $sig)) {
        return $deny('snapshot_untrusted');
    }
    if (($snapshot['schema'] ?? null) !== RATEB_CAPACITY_SNAPSHOT_SCHEMA
        || ($snapshot['generator'] ?? null) !== RATEB_CAPACITY_SNAPSHOT_GENERATOR
        || !is_array($snapshot['providers'] ?? null)
        || !is_array($snapshot['funding'] ?? null)) {
        return $deny('snapshot_malformed');
    }
    $generated = rateb_campaign_capacity_time($snapshot['generated_at'] ?? null);
    if ($generated === null || $generated > $now + RATEB_CAPACITY_SNAPSHOT_MAX_SKEW) {
        return $deny('snapshot_malformed');
    }
    $age = max(0, $now - $generated);
    if ($age > RATEB_CAPACITY_SNAPSHOT_MAX_AGE) {
        return $deny('snapshot_stale', ['age' => $age]);
    }

    $funding = $snapshot['funding'];
    $usd = $funding['usd'] ?? null;
    $fundedAt = rateb_campaign_capacity_time($funding['verified_at'] ?? null);
    if ((!is_float($usd) && !is_int($usd)) || !is_finite((float) $usd)
        || $fundedAt === null
        || $fundedAt > $now + RATEB_CAPACITY_SNAPSHOT_MAX_SKEW
        || $now - $fundedAt > RATEB_CAPACITY_SNAPSHOT_MAX_AGE) {
        return $deny('funding_unverified', ['age' => $age]);
    }
    $usd = (float) $usd;
    if ($usd < RATEB_CAPACITY_MIN_FUNDED_USD) {
        return $deny('funding_below_threshold', ['age' => $age, 'funded_usd' => $usd]);
    }

    $groupsMap = rateb_campaign_capacity_independence_groups();
    $ready = [];
    $groups = [];
    foreach ($snapshot['providers'] as $name => $row) {
        if (!is_string($name) || !isset($groupsMap[$name]) || !is_array($row)) {
            continue;
        }
        if (($row['create_verified'] ?? null) !== true || ($row['exhausted'] ?? null) !== false) {
            continue;
        }
        $evidence = $row['evidence'] ?? null;
        if (!is_array($evidence)
            || !in_array($evidence['kind'] ?? null, RATEB_CAPACITY_EVIDENCE_KINDS, true)
            || !is_string($evidence['ref'] ?? null)
            || trim((string) $evidence['ref']) === '') {
            continue;
        }
        $evidenceAt = rateb_campaign_capacity_time($evidence['at'] ?? null);
        if ($evidenceAt === null || $evidenceAt > $now + RATEB_CAPACITY_SNAPSHOT_MAX_SKEW || $now - $evidenceAt > RATEB_CAPACITY_EVIDENCE_MAX_AGE) {
            continue;
        }
        $blocked = $row['blocked_until'] ?? null;
        if (!is_string($blocked)) {
            continue;
        }
        if ($blocked !== '') {
            $until = rateb_campaign_capacity_time($blocked);
            if ($until === null || $until > $now) {
                continue;
            }
        }
        $ready[] = $name;
        $groups[$groupsMap[$name]] = true;
    }
    $groups = array_keys($groups);
    if (count($groups) < RATEB_CAPACITY_MIN_INDEPENDENT) {
        return $deny('insufficient_verified_providers', ['age' => $age, 'funded_usd' => $usd, 'ready' => $ready, 'groups' => $groups]);
    }
    return ['ok' => true, 'code' => '', 'ready' => $ready, 'groups' => $groups, 'funded_usd' => $usd, 'age' => $age];
}

/**
 * Customer-request decision: reads the local snapshot file and secret only.
 *
 * @return array{ok:bool,code:string,ready:list<string>,groups:list<string>,funded_usd:float,age:?int}
 */
function rateb_campaign_capacity_snapshot_decide(?int $now = null): array
{
    $now ??= time();
    $path = rateb_campaign_capacity_snapshot_path();
    $snapshot = null;
    if (is_file($path) && is_readable($path)) {
        $size = filesize($path);
        $raw = ($size !== false && $size > 0 && $size <= RATEB_CAPACITY_SNAPSHOT_MAX_BYTES) ? file_get_contents($path) : false;
        if (!is_string($raw)) {
            $snapshot = false;
        } else {
            try {
                $snapshot = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $snapshot = false;
            }
        }
    }
    return rateb_campaign_capacity_snapshot_evaluate($snapshot, rateb_campaign_capacity_snapshot_secret(), $now);
}
