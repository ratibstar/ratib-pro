<?php
declare(strict_types=1);

/**
 * Free-only online video quota helpers.
 * FREE_AVAILABLE requires configured API key + explicit free entitlement verification.
 * Published marketing prices alone never mark a provider FREE_AVAILABLE.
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

/**
 * @return array{
 *   provider:string,
 *   configured:bool,
 *   free_entitlement_flag:bool,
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
    $base = [
        'provider' => $provider,
        'configured' => false,
        'free_entitlement_flag' => rateb_video_free_entitlement_flag($provider),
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

    if ($provider === 'zhipu') {
        $adapter = new ZhipuCogVideoXFlashProvider();
        $base['configured'] = $adapter->configured();
        $base['notes'] = 'Zhipu CogVideoX-Flash (cogvideox-flash) T2V. Official list price is free; FREE_AVAILABLE needs ZHIPU_API_KEY + RATEB_ZHIPU_FREE_ENTITLEMENT=1 after owner verification. Key presence alone is not create proof.';
        if ($probe && $base['configured']) {
            $probeResult = $adapter->probeAccount();
            if (!$probeResult['ok']) {
                $base['last_error'] = (string) ($probeResult['error'] ?? 'probe_failed');
                $base['quota_status'] = 'UNKNOWN';
                return $base;
            }
            $base['quota_status'] = $base['free_entitlement_flag'] ? 'VERIFIED_FREE' : 'UNKNOWN';
        } elseif ($base['free_entitlement_flag'] && $base['configured']) {
            $base['quota_status'] = 'VERIFIED_FREE';
        }
    } elseif ($provider === 'agnes') {
        $adapter = new AgnesVideoProvider();
        $base['configured'] = $adapter->configured();
        $base['notes'] = 'Model forced to agnes-video-2.5-flash (v2.0 retired). Angel $0 is published pricing only; FREE_AVAILABLE needs RATEB_AGNES_FREE_ENTITLEMENT=1 after console verification.';
        if ($probe && $base['configured']) {
            $probeResult = $adapter->probeAccount();
            if (!$probeResult['ok']) {
                $base['last_error'] = (string) ($probeResult['error'] ?? 'probe_failed');
                $base['quota_status'] = 'UNKNOWN';
                return $base;
            }
            $base['quota_status'] = $base['free_entitlement_flag'] ? 'VERIFIED_FREE' : 'UNKNOWN';
        } elseif ($base['free_entitlement_flag'] && $base['configured']) {
            $base['quota_status'] = 'VERIFIED_FREE';
        }
    } elseif ($provider === 'magic_hour') {
        $adapter = new MagicHourVideoProvider();
        $base['configured'] = $adapter->configured();
        $base['notes'] = 'Magic Hour free-tier LTX 2.5 image-to-video. FREE_AVAILABLE needs RATEB_MAGIC_HOUR_FREE_ENTITLEMENT=1 plus free tier, auto_reload disabled, and enough credits for one render.';
        // Always probe account when configured: entitlement alone is not create-capacity
        // (LTX 5s/480p costs ~120 credits; a leftover balance can be below one render).
        if ($base['configured']) {
            $probeResult = $adapter->probeAccount();
            if (!$probeResult['ok']) {
                $base['last_error'] = (string) ($probeResult['error'] ?? 'probe_failed');
                return $base;
            }
            $tier = strtolower((string) ($probeResult['tier'] ?? ''));
            $auto = strtolower((string) ($probeResult['auto_reload'] ?? ''));
            $credits = (int) ($probeResult['credits'] ?? 0);
            $minCredits = 96; // cheapest documented free LTX combo (4s/480p)
            if ($tier !== 'free' || !in_array($auto, ['disabled', 'off', 'false', '0', 'none', ''], true)) {
                $base['quota_status'] = 'UNKNOWN';
                $base['notes'] .= ' Tier/auto_reload not free-safe.';
                return $base;
            }
            if ($credits < $minCredits) {
                $base['quota_status'] = 'EXHAUSTED';
                $base['exhausted'] = true;
                $base['notes'] .= ' Credits below one free render.';
                return $base;
            }
            $base['quota_status'] = $base['free_entitlement_flag'] ? 'VERIFIED_FREE' : 'UNKNOWN';
            $base['notes'] .= ' Free credits observed (value redacted).';
        }
    } elseif ($provider === 'replicate') {
        $adapter = new ReplicateVideoProvider();
        $base['configured'] = $adapter->configured();
        $base['notes'] = 'minimax/video-01 is in Try-for-Free collection; free-run count is not published by account.get. FREE_AVAILABLE needs RATEB_REPLICATE_FREE_ENTITLEMENT=1.';
        if ($probe && $base['configured']) {
            $probeResult = $adapter->probeAccount();
            if (!$probeResult['ok']) {
                $base['last_error'] = (string) ($probeResult['error'] ?? 'probe_failed');
                return $base;
            }
            $base['quota_status'] = $base['free_entitlement_flag'] ? 'VERIFIED_FREE' : 'UNKNOWN';
        } elseif ($base['free_entitlement_flag'] && $base['configured']) {
            $base['quota_status'] = 'VERIFIED_FREE';
        }
    } elseif ($provider === 'runware') {
        $adapter = new RunwareVideoProvider();
        $base['configured'] = $adapter->configured();
        $base['notes'] = 'Balance>0 is not proof of promotional free credit. FREE_AVAILABLE needs RATEB_RUNWARE_FREE_ENTITLEMENT=1 after verifying free/startup credits.';
        $balance = null;
        if ($probe && $base['configured']) {
            $probeResult = $adapter->probeAccount();
            if (!$probeResult['ok']) {
                $base['last_error'] = (string) ($probeResult['error'] ?? 'probe_failed');
                return $base;
            }
            $balance = (float) ($probeResult['balance'] ?? 0);
            if ($balance <= 0) {
                $base['quota_status'] = 'EXHAUSTED';
                $base['exhausted'] = true;
                $base['notes'] .= ' Account balance is 0.';
                return $base;
            }
            $base['quota_status'] = $base['free_entitlement_flag'] ? 'VERIFIED_FREE' : 'UNKNOWN';
            $base['notes'] .= ' Balance observed (value redacted).';
            if (rateb_video_paid_backup_approved('runware') && $balance >= 1.0) {
                $base['quota_status'] = 'FUNDED_PAID';
            }
        } elseif ($base['free_entitlement_flag'] && $base['configured']) {
            $base['quota_status'] = 'VERIFIED_FREE';
        }
        $base['balance_usd'] = $balance;
    } elseif ($provider === 'fal') {
        $adapter = new FalVideoProvider();
        $base['configured'] = $adapter->configured();
        $base['notes'] = 'Paid fal.ai MiniMax I2V backup. Needs FAL_KEY + RATEB_FAL_PAID_APPROVED (or RATEB_VIDEO_PAID_APPROVED) and funded prepaid credits. Min top-up typically $1.';
        if ($probe && $base['configured']) {
            $probeResult = $adapter->probeAccount();
            if (!$probeResult['ok']) {
                $base['last_error'] = (string) ($probeResult['error'] ?? 'probe_failed');
                return $base;
            }
            if (rateb_video_paid_backup_approved('fal')) {
                $base['quota_status'] = 'FUNDED_PAID';
            } else {
                $base['quota_status'] = 'UNKNOWN';
                $base['notes'] .= ' Credentials present but paid approval flag not set.';
            }
        } elseif ($base['configured'] && rateb_video_paid_backup_approved('fal')) {
            $base['quota_status'] = 'FUNDED_PAID';
        }
    } else {
        $base['notes'] = 'Unknown provider.';
        return $base;
    }

    $base['free_available'] = $base['configured']
        && $base['free_entitlement_flag']
        && $base['quota_status'] === 'VERIFIED_FREE'
        && !$base['exhausted'];
    $paidReady = $base['configured']
        && !$base['exhausted']
        && $base['quota_status'] === 'FUNDED_PAID'
        && rateb_video_paid_backup_approved($provider);
    $base['eligible'] = $base['free_available'] || $paidReady;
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
        if (strtolower((string) ($row['provider'] ?? '')) === $provider && (string) ($row['event'] ?? '') === 'success') {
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
