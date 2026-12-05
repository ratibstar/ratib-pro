<?php
declare(strict_types=1);

/**
 * Central video provider availability / eligibility registry.
 * Free entitlement flags remain the only path to $0 routing.
 * Positive balance / trial credits never imply free access.
 * HTTP 429 / queue-full create a temporary cooldown — not permanent exhaustion.
 */

function rateb_video_registry_path(): string
{
    $root = defined('MEDIA_ROOT') ? (string) MEDIA_ROOT : (dirname(__DIR__, 2) . '/storage');
    return rtrim($root, '/\\') . '/_video_provider_registry.json';
}

/** @return array{providers:array<string,array<string,mixed>>,updated_at:string} */
function rateb_video_registry_load(): array
{
    $path = rateb_video_registry_path();
    $empty = ['providers' => [], 'updated_at' => gmdate('c')];
    if (!is_readable($path)) {
        return $empty;
    }
    $decoded = json_decode((string) file_get_contents($path), true);
    if (!is_array($decoded)) {
        return $empty;
    }
    $decoded['providers'] = is_array($decoded['providers'] ?? null) ? $decoded['providers'] : [];
    return $decoded;
}

/** @param array{providers:array<string,array<string,mixed>>,updated_at?:string} $registry */
function rateb_video_registry_save(array $registry): void
{
    $registry['updated_at'] = gmdate('c');
    $path = rateb_video_registry_path();
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $json = json_encode($registry, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if (!is_string($json)) {
        return;
    }
    @file_put_contents($path, $json . "\n", LOCK_EX);
}

function rateb_video_registry_cooldown_seconds(string $provider, int $streak = 1): int
{
    $base = match (strtolower($provider)) {
        'zhipu' => 300,
        'agnes' => 900,
        'magic_hour' => 300,
        'replicate' => 600,
        'runware' => 600,
        'runway' => 300,
        default => 600,
    };
    return min(7200, $base * (2 ** max(0, min($streak, 4) - 1)));
}

function rateb_video_registry_mark_cooldown(string $provider, string $reason, ?int $seconds = null): void
{
    $provider = strtolower(trim($provider));
    if ($provider === '') {
        return;
    }
    $registry = rateb_video_registry_load();
    $row = is_array($registry['providers'][$provider] ?? null) ? $registry['providers'][$provider] : [];
    $streak = (int) ($row['cooldown_streak'] ?? 0) + 1;
    $ttl = $seconds ?? rateb_video_registry_cooldown_seconds($provider, $streak);
    $registry['providers'][$provider] = [
        'available' => false,
        'reason' => $reason,
        'cooldown_until' => gmdate('c', time() + $ttl),
        'cooldown_streak' => $streak,
        'updated_at' => gmdate('c'),
    ];
    rateb_video_registry_save($registry);
    if (function_exists('rateb_video_free_audit_write')) {
        rateb_video_free_audit_write([
            'event' => 'provider_cooldown',
            'provider' => $provider,
            'reason' => $reason,
            'ttl' => $ttl,
            'streak' => $streak,
        ]);
    }
}

function rateb_video_registry_clear_cooldown(string $provider, string $reason = 'recovered'): void
{
    $provider = strtolower(trim($provider));
    $registry = rateb_video_registry_load();
    if (!isset($registry['providers'][$provider])) {
        return;
    }
    $registry['providers'][$provider] = [
        'available' => true,
        'reason' => $reason,
        'cooldown_until' => '',
        'cooldown_streak' => 0,
        'updated_at' => gmdate('c'),
    ];
    rateb_video_registry_save($registry);
}

function rateb_video_registry_in_cooldown(string $provider): bool
{
    $provider = strtolower(trim($provider));
    $registry = rateb_video_registry_load();
    $row = is_array($registry['providers'][$provider] ?? null) ? $registry['providers'][$provider] : [];
    $until = (string) ($row['cooldown_until'] ?? '');
    if ($until === '') {
        return false;
    }
    $ts = strtotime($until);
    if ($ts === false || $ts <= time()) {
        rateb_video_registry_clear_cooldown($provider, 'cooldown_expired');
        return false;
    }
    return true;
}

function rateb_video_registry_paid_approved(): bool
{
    $flag = strtolower(trim((string) rateb_video_env('RATEB_VIDEO_PAID_APPROVED')));
    return in_array($flag, ['1', 'on', 'true', 'yes'], true);
}

/**
 * Providers that may receive new work right now.
 *
 * @return list<array{provider:string,mode:string,free:bool,eligible:bool,reason:string}>
 */
function rateb_video_registry_eligible_routes(): array
{
    $routes = [];
    foreach (rateb_video_free_provider_order() as $name) {
        $status = rateb_video_free_provider_status($name, false);
        $cooling = rateb_video_registry_in_cooldown($name);
        $eligible = !empty($status['eligible']) && !$cooling;
        $routes[] = [
            'provider' => $name,
            'mode' => 'free',
            'free' => true,
            'eligible' => $eligible,
            'reason' => $cooling
                ? 'cooldown'
                : (empty($status['configured'])
                    ? 'not_configured'
                    : (empty($status['free_entitlement_flag'])
                        ? 'no_free_entitlement'
                        : (empty($status['eligible']) ? 'not_eligible' : 'ok'))),
        ];
    }
    // Paid Runway only with explicit platform approval — never auto from balance.
    if (rateb_video_registry_paid_approved() && !rateb_video_free_only_mode()) {
        $cooling = rateb_video_registry_in_cooldown('runway');
        $routes[] = [
            'provider' => 'runway',
            'mode' => 'paid',
            'free' => false,
            'eligible' => !$cooling,
            'reason' => $cooling ? 'cooldown' : 'paid_approved',
        ];
    }
    return $routes;
}

function rateb_video_registry_has_eligible(): bool
{
    foreach (rateb_video_registry_eligible_routes() as $route) {
        if (!empty($route['eligible'])) {
            return true;
        }
    }
    return false;
}

/**
 * True when at least one free provider is configured + entitled (cooldown ignored).
 * Used to accept customer jobs while capacity is temporarily busy.
 */
function rateb_video_registry_has_configured_free(): bool
{
    foreach (rateb_video_free_provider_order() as $name) {
        if (!rateb_video_free_entitlement_flag($name) || rateb_video_free_audit_exhausted($name)) {
            continue;
        }
        $adapter = match ($name) {
            'zhipu' => new ZhipuCogVideoXFlashProvider(),
            'agnes' => new AgnesVideoProvider(),
            'replicate' => new ReplicateVideoProvider(),
            'runware' => new RunwareVideoProvider(),
            'magic_hour' => new MagicHourVideoProvider(),
            default => null,
        };
        if ($adapter instanceof RatebVideoProvider && $adapter->configured()) {
            return true;
        }
    }
    return false;
}

function rateb_video_registry_all_cooling_or_unavailable(): bool
{
    $configured = false;
    $eligibleNow = false;
    $cooling = false;
    foreach (rateb_video_registry_eligible_routes() as $route) {
        if (($route['mode'] ?? '') !== 'free') {
            continue;
        }
        if (($route['reason'] ?? '') === 'not_configured' || ($route['reason'] ?? '') === 'no_free_entitlement') {
            continue;
        }
        $configured = true;
        if (!empty($route['eligible'])) {
            $eligibleNow = true;
        }
        if (($route['reason'] ?? '') === 'cooldown') {
            $cooling = true;
        }
    }
    return $configured && !$eligibleNow && $cooling;
}
