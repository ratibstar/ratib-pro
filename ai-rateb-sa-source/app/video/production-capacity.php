<?php
declare(strict_types=1);

/**
 * Production capacity gateway for RATEB AI video generation.
 *
 * Health probes that report "accepting" are NOT proof of create capacity
 * (Agnes has returned HTTP 429 on create while probeHealth said accepting).
 * Create readiness is tracked from real create outcomes + verified funding.
 *
 * Company provider balances stay separate from customer wallet points.
 * No automatic top-ups. No soft customer waiting queue.
 */

require_once __DIR__ . '/registry.php';
require_once __DIR__ . '/free-quota.php';

function rateb_video_production_capacity_path(): string
{
    $root = defined('MEDIA_ROOT') ? (string) MEDIA_ROOT : (dirname(__DIR__, 2) . '/storage');
    return rtrim($root, '/\\') . '/_video_production_capacity.json';
}

/** @return array{providers:array<string,array<string,mixed>>,updated_at:string,alerts:list<array<string,mixed>>} */
function rateb_video_production_capacity_load(): array
{
    $path = rateb_video_production_capacity_path();
    $empty = ['providers' => [], 'updated_at' => gmdate('c'), 'alerts' => []];
    if (!is_readable($path)) {
        return $empty;
    }
    $decoded = json_decode((string) file_get_contents($path), true);
    if (!is_array($decoded)) {
        return $empty;
    }
    $decoded['providers'] = is_array($decoded['providers'] ?? null) ? $decoded['providers'] : [];
    $decoded['alerts'] = is_array($decoded['alerts'] ?? null) ? array_values($decoded['alerts']) : [];
    return $decoded;
}

/** @param array{providers:array<string,array<string,mixed>>,alerts?:list<array<string,mixed>>,updated_at?:string} $state */
function rateb_video_production_capacity_save(array $state): void
{
    $state['updated_at'] = gmdate('c');
    $state['alerts'] = array_values(array_slice(is_array($state['alerts'] ?? null) ? $state['alerts'] : [], -50));
    $path = rateb_video_production_capacity_path();
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if (!is_string($json)) {
        return;
    }
    @file_put_contents($path, $json . "\n", LOCK_EX);
}

/**
 * Record a real create outcome. Health-only probes must never call this with success.
 */
function rateb_video_production_mark_create(string $provider, bool $ok, string $reason = ''): void
{
    $provider = strtolower(trim($provider));
    if ($provider === '') {
        return;
    }
    $state = rateb_video_production_capacity_load();
    $row = is_array($state['providers'][$provider] ?? null) ? $state['providers'][$provider] : [];
    $failStreak = $ok ? 0 : ((int) ($row['create_fail_streak'] ?? 0) + 1);
    $blockedUntil = '';
    if (!$ok && in_array($reason, ['http_429', 'provider_busy', '429', '503'], true)) {
        $ttl = function_exists('rateb_video_registry_cooldown_seconds')
            ? rateb_video_registry_cooldown_seconds($provider, max(1, $failStreak))
            : 900;
        $blockedUntil = gmdate('c', time() + $ttl);
    }
    $state['providers'][$provider] = [
        'create_ready' => $ok,
        'last_create_ok' => $ok,
        'last_create_reason' => $reason,
        'last_create_at' => gmdate('c'),
        'create_fail_streak' => $failStreak,
        'create_blocked_until' => $blockedUntil,
        'updated_at' => gmdate('c'),
    ];
    if (!$ok) {
        $state['alerts'][] = [
            'at' => gmdate('c'),
            'level' => 'critical',
            'provider' => $provider,
            'code' => $reason !== '' ? $reason : 'create_failed',
            'message' => 'Video create unavailable; do not trust health-only accepting signals.',
        ];
    }
    rateb_video_production_capacity_save($state);
}

function rateb_video_production_create_blocked(string $provider): bool
{
    $provider = strtolower(trim($provider));
    $state = rateb_video_production_capacity_load();
    $row = is_array($state['providers'][$provider] ?? null) ? $state['providers'][$provider] : [];
    $until = (string) ($row['create_blocked_until'] ?? '');
    if ($until === '') {
        return false;
    }
    $ts = strtotime($until);
    if ($ts === false || $ts <= time()) {
        $row['create_blocked_until'] = '';
        $state['providers'][$provider] = $row;
        rateb_video_production_capacity_save($state);
        return false;
    }
    return true;
}

/**
 * True when another eligible free provider exists besides $exclude.
 */
function rateb_video_production_has_other_eligible(string $exclude): bool
{
    $exclude = strtolower(trim($exclude));
    foreach (rateb_video_free_provider_order() as $name) {
        if ($name === $exclude) {
            continue;
        }
        $status = rateb_video_free_provider_status($name, false);
        if (!empty($status['eligible']) && !rateb_video_production_create_blocked($name) && !rateb_video_registry_in_cooldown($name)) {
            return true;
        }
    }
    return false;
}

/**
 * Preflight before customer charge / dispatch.
 *
 * @return array{ok:bool,code:string,ready:list<string>,snapshot:array<string,mixed>}
 */
function rateb_video_production_preflight(bool $probe = false): array
{
    $ready = [];
    $rows = [];
    foreach (rateb_video_free_provider_order() as $name) {
        $status = rateb_video_free_provider_status($name, $probe);
        $blocked = rateb_video_production_create_blocked($name);
        $cooling = rateb_video_registry_in_cooldown($name);
        $row = [
            'provider' => $name,
            'eligible' => !empty($status['eligible']),
            'configured' => !empty($status['configured']),
            'quota_status' => (string) ($status['quota_status'] ?? 'UNKNOWN'),
            'create_blocked' => $blocked,
            'cooldown' => $cooling,
            'dispatch_ready' => !empty($status['eligible']) && !$blocked && !$cooling,
            'notes' => (string) ($status['notes'] ?? ''),
        ];
        // Health "accepting" alone never flips dispatch_ready to true after a create block.
        if ($row['dispatch_ready']) {
            $ready[] = $name;
        }
        $rows[] = $row;
    }

    $fundedUsd = rateb_video_production_funded_usd_estimate();
    $ok = $ready !== [];
    return [
        'ok' => $ok,
        'code' => $ok ? '' : 'no_verified_video_capacity',
        'ready' => $ready,
        'snapshot' => [
            'providers' => $rows,
            'ready_count' => count($ready),
            'funded_usd_estimate' => $fundedUsd,
            // Free promotional quota alone never counts as commercial readiness.
            'commercially_ready' => $ok && $fundedUsd >= 1.0 && count($ready) >= 2,
            'alerts' => rateb_video_production_capacity_load()['alerts'],
            'policy' => [
                'no_customer_queue' => true,
                'no_fake_complete' => true,
                'no_auto_topup' => true,
                'health_probe_not_create_proof' => true,
            ],
        ],
    ];
}

/**
 * Best-effort funded USD estimate for paid video providers (redacted usage only).
 * Does not invent free entitlements.
 */
function rateb_video_production_funded_usd_estimate(): float
{
    $total = 0.0;
    if (!class_exists('RunwareVideoProvider', false)) {
        $adapterFile = __DIR__ . '/free-adapters.php';
        if (is_file($adapterFile)) {
            require_once $adapterFile;
        }
    }
    try {
        if (class_exists('RunwareVideoProvider')) {
            $rw = new RunwareVideoProvider();
            if ($rw->configured()) {
                $probe = $rw->probeAccount();
                if (!empty($probe['ok'])) {
                    $total += max(0.0, (float) ($probe['balance'] ?? 0));
                }
            }
        }
    } catch (Throwable) {
        // ignore probe failures
    }
    return round($total, 4);
}

/**
 * Campaign completion gate: never mark video-complete without a real playable MP4.
 *
 * @return array{ok:bool,code:string,checks:array<string,bool>,media_id:int}
 */
function rateb_video_campaign_deliverable_verify(PDO $pdo, int $campaignId, int $userId, bool $requireAudio = false): array
{
    $checks = [
        'campaign_owned' => false,
        'has_image' => false,
        'has_completed_job' => false,
        'has_output_media' => false,
        'mp4_file_exists' => false,
        'mp4_header_valid' => false,
        'audio_present' => false,
    ];
    $camp = $pdo->prepare('SELECT id FROM campaigns WHERE id = ? AND user_id = ?');
    $camp->execute([$campaignId, $userId]);
    $checks['campaign_owned'] = (bool) $camp->fetchColumn();
    if (!$checks['campaign_owned']) {
        return ['ok' => false, 'code' => 'campaign_not_found', 'checks' => $checks, 'media_id' => 0];
    }

    $img = $pdo->prepare("SELECT id FROM campaign_media WHERE campaign_id = ? AND user_id = ? AND kind = 'image' AND source = 'ai' LIMIT 1");
    $img->execute([$campaignId, $userId]);
    $checks['has_image'] = (bool) $img->fetchColumn();

    $audio = $pdo->prepare("SELECT id FROM campaign_media WHERE campaign_id = ? AND user_id = ? AND kind = 'audio' LIMIT 1");
    $audio->execute([$campaignId, $userId]);
    $checks['audio_present'] = (bool) $audio->fetchColumn();

    $job = $pdo->prepare("SELECT id, output_media_id FROM video_jobs WHERE campaign_id = ? AND user_id = ? AND status = 'completed' AND output_media_id IS NOT NULL ORDER BY id DESC LIMIT 1");
    $job->execute([$campaignId, $userId]);
    $row = $job->fetch(PDO::FETCH_ASSOC) ?: null;
    $mediaId = 0;
    if (is_array($row)) {
        $checks['has_completed_job'] = true;
        $mediaId = (int) ($row['output_media_id'] ?? 0);
        $checks['has_output_media'] = $mediaId > 0;
        if ($mediaId > 0) {
            $media = $pdo->prepare("SELECT * FROM campaign_media WHERE id = ? AND campaign_id = ? AND user_id = ? AND kind = 'video'");
            $media->execute([$mediaId, $campaignId, $userId]);
            $m = $media->fetch(PDO::FETCH_ASSOC);
            if (is_array($m) && function_exists('media_absolute_path')) {
                $path = media_absolute_path($m);
                $checks['mp4_file_exists'] = is_file($path);
                if ($checks['mp4_file_exists']) {
                    $fh = fopen($path, 'rb');
                    $hdr = is_resource($fh) ? (string) fread($fh, 32) : '';
                    if (is_resource($fh)) {
                        fclose($fh);
                    }
                    $checks['mp4_header_valid'] = str_contains($hdr, 'ftyp');
                }
            }
        }
    }

    $ok = $checks['has_image']
        && $checks['has_completed_job']
        && $checks['has_output_media']
        && $checks['mp4_file_exists']
        && $checks['mp4_header_valid']
        && (!$requireAudio || $checks['audio_present']);

    return [
        'ok' => $ok,
        'code' => $ok ? '' : 'deliverable_incomplete',
        'checks' => $checks,
        'media_id' => $mediaId,
    ];
}
