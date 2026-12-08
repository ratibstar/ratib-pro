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
if (!function_exists('rateb_video_env')) {
    require_once __DIR__ . '/provider.php';
}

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
 * Transient 429/503 failures must not erase prior create-verified evidence.
 */
function rateb_video_production_mark_create(string $provider, bool $ok, string $reason = ''): void
{
    $provider = strtolower(trim($provider));
    if ($provider === '') {
        return;
    }
    $state = rateb_video_production_capacity_load();
    $row = is_array($state['providers'][$provider] ?? null) ? $state['providers'][$provider] : [];
    $priorVerified = !empty($row['create_verified'])
        || (array_key_exists('last_create_ok', $row) && $row['last_create_ok'] === true);
    $authoritativeSuccess = $ok && in_array($reason, ['owner_free_proof', 'completed_video_job'], true);
    $failStreak = $ok ? 0 : ((int) ($row['create_fail_streak'] ?? 0) + 1);
    $blockedUntil = '';
    if (!$ok && in_array($reason, ['http_429', 'provider_busy', '429', '503', 'http_503'], true)) {
        $ttl = function_exists('rateb_video_registry_cooldown_seconds')
            ? rateb_video_registry_cooldown_seconds($provider, max(1, $failStreak))
            : 900;
        $blockedUntil = gmdate('c', time() + $ttl);
    }
    $verified = $authoritativeSuccess || $priorVerified;
    $state['providers'][$provider] = [
        'create_ready' => $authoritativeSuccess,
        // Sticky create proof: failures/cooldowns do not clear historical success.
        'last_create_ok' => $verified,
        'create_verified' => $verified,
        'last_create_reason' => $reason,
        'last_create_at' => gmdate('c'),
        'last_attempt_ok' => $ok,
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
    // Temporary create failures (429/503) block only while create_blocked_until is in the future.
    // A permanent hold until the next success deadlocks free-only sole providers (Agnes).
    // Health "accepting" still never clears an active until timestamp.
    $until = (string) ($row['create_blocked_until'] ?? '');
    if ($until !== '') {
        $ts = strtotime($until);
        if ($ts !== false && $ts > time()) {
            return true;
        }
        $row['create_blocked_until'] = '';
        $state['providers'][$provider] = $row;
        rateb_video_production_capacity_save($state);
        return false;
    }
    $reason = (string) ($row['last_create_reason'] ?? '');
    $lastOk = array_key_exists('last_create_ok', $row) ? (bool) $row['last_create_ok'] : null;
    if ($lastOk === false && in_array($reason, ['http_429', 'provider_busy', '429', '503', 'http_503'], true)) {
        $lastAt = strtotime((string) ($row['last_create_at'] ?? ''));
        // Legacy sticky rows without until: cool down 30 minutes, then allow another create.
        if ($lastAt !== false && (time() - $lastAt) < 1800) {
            return true;
        }
        return false;
    }
    return false;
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
        if (!empty($status['eligible'])
            && !rateb_video_production_create_blocked($name)
            && !rateb_video_registry_in_cooldown($name)) {
            return true;
        }
    }
    return false;
}

/**
 * Preflight before customer charge / dispatch.
 * dispatch_ready requires free-quota/paid readiness that already embeds create proof,
 * plus no active create-block or cooldown. Unproven providers stay not ready.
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
        $configured = !empty($status['configured']);
        $authenticated = !empty($status['authenticated']);
        $fundingUsable = !empty($status['funding_usable']);
        $eligibleForVerification = !empty($status['eligible_for_verification']);
        $freeQuotaVerified = !empty($status['free_quota_verified']);
        $createVerified = !empty($status['create_verified']);
        $eligible = !empty($status['eligible']);
        $customerDispatchReady = !empty($status['customer_dispatch_ready']);
        // Verification eligibility is never customer dispatch eligibility.
        $dispatchReady = $customerDispatchReady && !$blocked && !$cooling;
        $row = [
            'provider' => $name,
            'configured' => $configured,
            'authenticated' => $authenticated,
            'funding_usable' => $fundingUsable,
            'eligible_for_verification' => $eligibleForVerification,
            'free_quota_verified' => $freeQuotaVerified,
            'create_verified' => $createVerified,
            'customer_dispatch_ready' => $customerDispatchReady,
            'eligible' => $eligible,
            'production_ready' => $dispatchReady,
            'quota_status' => (string) ($status['quota_status'] ?? 'UNKNOWN'),
            'create_blocked' => $blocked,
            'cooldown' => $cooling,
            'dispatch_ready' => $dispatchReady,
            'notes' => (string) ($status['notes'] ?? ''),
        ];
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
            // Primary + 2 backups create-verified and funded; free promo alone never qualifies.
            'commercially_ready' => $fundedUsd >= 1.0 && count($ready) >= 3,
            'alerts' => rateb_video_production_capacity_load()['alerts'],
            'policy' => [
                'no_customer_queue' => true,
                'no_fake_complete' => true,
                'no_auto_topup' => true,
                'health_probe_not_create_proof' => true,
                'entitlement_not_create_proof' => true,
            ],
        ],
    ];
}

/**
 * Direct Campaign-to-Video open gate: primary + two independent backups must be
 * create-verified (dispatch_ready). Health probes alone never qualify.
 * Funded USD ≥ $1 required for commercial readiness (no auto top-up).
 *
 * @return array{ok:bool,code:string,ready:list<string>,funded_usd:float,commercially_ready:bool}
 */
function rateb_video_production_campaign_open_allowed(bool $probe = false): array
{
    $pre = rateb_video_production_preflight($probe);
    $ready = array_values($pre['ready'] ?? []);
    $funded = (float) ($pre['snapshot']['funded_usd_estimate'] ?? 0);
    $triple = count($ready) >= 3;
    $commercial = $triple && $funded >= 1.0;
    return [
        'ok' => $commercial,
        'code' => $commercial ? '' : 'video_capacity_gate',
        'ready' => $ready,
        'funded_usd' => $funded,
        'commercially_ready' => $commercial,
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
        require_once __DIR__ . '/provider.php';
        require_once __DIR__ . '/free-adapters.php';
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
 * Central capacity dashboard snapshot (read-only). Never generates media.
 *
 * @return array<string,mixed>
 */
function rateb_production_capacity_dashboard(): array
{
    if (!function_exists('rateb_image_cf_configured')) {
        require_once dirname(__DIR__) . '/ai/image-providers.php';
    }
    if (!function_exists('rateb_easyvoice_configured')) {
        require_once dirname(__DIR__) . '/ai/voice-env.php';
        require_once dirname(__DIR__) . '/ai/easyvoice.php';
        require_once dirname(__DIR__) . '/ai/namaa.php';
        require_once dirname(__DIR__) . '/ai/sawtak.php';
    }
    $video = rateb_video_production_preflight(true);
    $costVideoPerSec = 0.025; // fal MiniMax H3 Turbo list price (approx)
    $costImagePaid = 0.04; // OpenAI Images rough floor
    $costVoiceMin = 0.0; // EasyVoice free path
    $targetCampaigns = 100;
    $secPerCampaign = 5;
    $primaryReserve = round($targetCampaigns * $secPerCampaign * $costVideoPerSec, 2);
    $backupReserve = round($primaryReserve * 1.5, 2);
    $funded = (float) ($video['snapshot']['funded_usd_estimate'] ?? 0);
    $additional = max(0.0, round(($primaryReserve + $backupReserve) - $funded, 2));

    $voicePaths = [];
    if (rateb_easyvoice_configured()) {
        $voicePaths[] = ['provider' => 'easyvoice', 'voices' => ['ar_m1', 'ar_f1'], 'role' => 'primary'];
    }
    $ai = is_file(dirname(__DIR__, 2) . '/config/ai.php') ? require dirname(__DIR__, 2) . '/config/ai.php' : [];
    if (rateb_sawtak_configured() || trim((string) ($ai['sawtak_api_key'] ?? '')) !== '') {
        $voicePaths[] = ['provider' => 'sawtak', 'voices' => ['auto_fallback_najdi'], 'role' => 'backup'];
    }
    if (rateb_namaa_configured()) {
        $voicePaths[] = ['provider' => 'namaa', 'voices' => ['namaa_saudi_m1'], 'role' => 'target'];
    }

    $image = [
        [
            'provider' => 'cloudflare',
            'model' => 'flux-1-schnell',
            'role' => 'free_primary',
            'configured' => rateb_image_cf_configured(),
            'cost_per_image_usd' => 0.0,
        ],
        [
            'provider' => 'pollinations',
            'model' => 'default',
            'role' => 'free_backup',
            'configured' => true,
            'cost_per_image_usd' => 0.0,
        ],
        [
            'provider' => 'horde',
            'model' => 'community',
            'role' => 'free_async',
            'configured' => rateb_image_horde_configured(),
            'cost_per_image_usd' => 0.0,
        ],
        [
            'provider' => 'openai',
            'model' => 'images',
            'role' => 'paid_backup',
            'configured' => rateb_image_openai_configured(),
            'cost_per_image_usd' => $costImagePaid,
            'paid_approved' => in_array(strtolower(trim((string) getenv('RATEB_IMAGE_PAID_BACKUP_APPROVED'))), ['1', 'on', 'true', 'yes'], true),
        ],
    ];

    $alerts = $video['snapshot']['alerts'] ?? [];
    if ((int) ($video['snapshot']['ready_count'] ?? 0) < 1) {
        $alerts[] = [
            'at' => gmdate('c'),
            'level' => 'critical',
            'code' => 'no_video_dispatch_ready',
            'message' => 'No video provider is create-ready. Customer video start is refused before charge.',
        ];
    }
    if ($funded < 1.0) {
        $alerts[] = [
            'at' => gmdate('c'),
            'level' => 'critical',
            'code' => 'funded_reserve_low',
            'message' => 'Funded USD reserve below $1. Paid video backups cannot be create-verified.',
        ];
    }

    return [
        'updated_at' => gmdate('c'),
        'video' => $video,
        'voice_paths_active' => count($voicePaths),
        'voice_paths' => $voicePaths,
        'image_providers' => $image,
        'costs' => [
            'video_usd_per_second' => $costVideoPerSec,
            'image_paid_usd' => $costImagePaid,
            'voice_usd_per_minute' => $costVoiceMin,
        ],
        'funding' => [
            'target_campaigns' => $targetCampaigns,
            'seconds_per_campaign' => $secPerCampaign,
            'primary_reserve_usd' => $primaryReserve,
            'backup_reserve_usd' => $backupReserve,
            'funded_usd_estimate' => $funded,
            'additional_funding_required_usd' => $additional,
            'auto_topup' => false,
            'note' => 'Approval required before any provider purchase. fal min top-up ~$1; Runware often $20 minimum.',
        ],
        'policy' => $video['snapshot']['policy'] ?? [],
        'alerts' => $alerts,
        'commercially_ready' => !empty($video['snapshot']['commercially_ready']),
    ];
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
