<?php
declare(strict_types=1);

/**
 * Runware-only external AI gateway (scaffold).
 *
 * Hard rules for this phase:
 * - Fail closed: disabled by default; no HTTP; no credits spent.
 * - Voice / speech / TTS always rejected (voice_reserved) without loading voice files.
 * - Shared platform API key ≠ tenant isolation: every call requires RATEB user_id
 *   and is checked against the per-customer usage ledger.
 * - Does not touch customer points or billing tables.
 * - Customer-facing paid dispatch remains blocked while flags are off.
 */

require_once __DIR__ . '/registry.php';
require_once __DIR__ . '/ledger.php';

function rateb_runware_gateway_env_truthy(?string $raw): bool
{
    if ($raw === null) {
        return false;
    }
    $v = strtolower(trim($raw));
    return in_array($v, ['1', 'true', 'yes', 'on'], true);
}

function rateb_runware_gateway_enabled(): bool
{
    return rateb_runware_gateway_env_truthy(
        getenv('RATEB_RUNWARE_GATEWAY_ENABLED') !== false
            ? (string) getenv('RATEB_RUNWARE_GATEWAY_ENABLED')
            : null
    );
}

function rateb_runware_gateway_modality_enabled(string $modality): bool
{
    $modality = strtolower(trim($modality));
    if (rateb_runware_registry_is_voice_modality($modality)) {
        return false;
    }
    $map = [
        'image' => 'RATEB_RUNWARE_IMAGE_ENABLED',
        'video' => 'RATEB_RUNWARE_VIDEO_ENABLED',
        'text' => 'RATEB_RUNWARE_TEXT_ENABLED',
        'music' => 'RATEB_RUNWARE_MUSIC_ENABLED',
        'sfx' => 'RATEB_RUNWARE_SFX_ENABLED',
    ];
    if (!isset($map[$modality])) {
        return false;
    }
    $raw = getenv($map[$modality]);
    return rateb_runware_gateway_env_truthy($raw !== false ? (string) $raw : null);
}

/**
 * Customer routes must not dispatch paid Runware jobs while gateway/modality
 * flags are disabled. This phase never issues permits and never enables flags.
 */
function rateb_runware_gateway_customer_dispatch_allowed(string $modality): bool
{
    if (!rateb_runware_gateway_enabled()) {
        return false;
    }
    if (!rateb_runware_gateway_modality_enabled($modality)) {
        return false;
    }
    // Scaffold: even if flags were on, paid HTTP dispatch is not implemented.
    return false;
}

/**
 * Presence-only key check. Never returns or logs the secret.
 */
function rateb_runware_gateway_api_key_configured(): bool
{
    $key = getenv('RUNWARE_API_KEY');
    if (!is_string($key)) {
        return false;
    }
    $key = trim($key);
    return $key !== '' && strlen($key) >= 8;
}

/**
 * @param array<string,mixed> $params
 * @return array{ok:bool,code:string,public?:string,detail?:array<string,mixed>}
 */
function rateb_runware_gateway_preflight(string $modality, array $params = []): array
{
    $modality = strtolower(trim($modality));
    $tier = strtolower(trim((string) ($params['tier'] ?? 'default')));
    if ($tier === '') {
        $tier = 'default';
    }

    if (rateb_runware_registry_is_voice_modality($modality)) {
        return [
            'ok' => false,
            'code' => 'voice_reserved',
            'public' => 'Voice generation uses RATEB voice services.',
        ];
    }

    if (!in_array($modality, rateb_runware_registry_modalities(), true)) {
        return [
            'ok' => false,
            'code' => 'unknown_modality',
            'public' => 'Unsupported media type.',
        ];
    }

    // Tenant isolation: shared Runware key does not isolate customers.
    $userId = (int) ($params['user_id'] ?? 0);
    if ($userId < 1) {
        return [
            'ok' => false,
            'code' => 'tenant_required',
            'public' => 'Authenticated user required.',
        ];
    }

    if (!rateb_runware_gateway_enabled()) {
        return [
            'ok' => false,
            'code' => 'gateway_disabled',
            'public' => 'Service temporarily unavailable.',
        ];
    }

    if (!rateb_runware_gateway_modality_enabled($modality)) {
        return [
            'ok' => false,
            'code' => 'modality_disabled',
            'public' => 'Service temporarily unavailable.',
        ];
    }

    if (!rateb_runware_gateway_api_key_configured()) {
        return [
            'ok' => false,
            'code' => 'api_key_missing',
            'public' => 'Service temporarily unavailable.',
        ];
    }

    $resolved = rateb_runware_registry_resolve($modality, $tier);
    if (!$resolved['ok']) {
        $code = (string) ($resolved['code'] ?? 'unknown_model');
        return [
            'ok' => false,
            'code' => $code,
            'public' => 'Service temporarily unavailable.',
            'detail' => ['modality' => $modality, 'tier' => $tier],
        ];
    }

    /** @var array{air_id:string,hard_ceiling_usd:float,verified:bool} $model */
    $model = $resolved['model'];
    $estimate = isset($params['estimated_usd'])
        ? (float) $params['estimated_usd']
        : (float) $model['hard_ceiling_usd'];
    if ($estimate <= 0) {
        return [
            'ok' => false,
            'code' => 'invalid_estimate',
            'public' => 'Service temporarily unavailable.',
        ];
    }
    $ceiling = (float) $model['hard_ceiling_usd'];
    if ($estimate > $ceiling + 1e-9) {
        return [
            'ok' => false,
            'code' => 'over_ceiling',
            'public' => 'Request exceeds safety limits.',
            'detail' => [
                'estimate_usd' => $estimate,
                'ceiling_usd' => $ceiling,
            ],
        ];
    }

    $dailyCap = rateb_runware_ledger_default_daily_cap_usd();
    $capCheck = rateb_runware_ledger_check_daily_cap($userId, $estimate, $dailyCap);
    if (!$capCheck['ok']) {
        return [
            'ok' => false,
            'code' => (string) $capCheck['code'],
            'public' => 'Daily usage limit reached.',
            'detail' => [
                'used_usd' => $capCheck['used_usd'] ?? null,
                'cap_usd' => $capCheck['cap_usd'] ?? null,
            ],
        ];
    }

    // Customer paid dispatch remains blocked in this scaffold phase.
    if (!rateb_runware_gateway_customer_dispatch_allowed($modality)) {
        return [
            'ok' => false,
            'code' => 'dispatch_not_implemented',
            'public' => 'Service temporarily unavailable.',
            'detail' => [
                'user_id' => $userId,
                'air_id' => $model['air_id'],
                'estimate_usd' => $estimate,
                'ceiling_usd' => $ceiling,
                'label' => rateb_runware_registry_public_label($modality),
            ],
        ];
    }

    return [
        'ok' => true,
        'code' => '',
        'detail' => [
            'user_id' => $userId,
            'air_id' => $model['air_id'],
            'estimate_usd' => $estimate,
            'ceiling_usd' => $ceiling,
            'label' => rateb_runware_registry_public_label($modality),
        ],
    ];
}

/**
 * Execute path: auth + preflight, then refuse HTTP until a later phase.
 *
 * @param array<string,mixed> $params
 * @return array{ok:bool,code:string,public?:string,detail?:array<string,mixed>}
 */
function rateb_runware_gateway_execute(string $modality, array $params = []): array
{
    $pre = rateb_runware_gateway_preflight($modality, $params);
    if (!$pre['ok']) {
        return $pre;
    }

    // Defense in depth: never call provider from scaffold.
    return [
        'ok' => false,
        'code' => 'dispatch_not_implemented',
        'public' => 'Service temporarily unavailable.',
        'detail' => $pre['detail'] ?? [],
    ];
}

/**
 * Static audit helper: whether a source file is allowed to call execute.
 * Customer entrypoints must remain unwired until a later phase.
 *
 * @return list<string>
 */
function rateb_runware_gateway_allowed_callers_phase(): array
{
    return [
        'tests/runware-gateway-scaffold.php',
        'app/ai/runware/owner-video-adapter.php',
        'tests/runware-owner-video-adapter.php',
        'admin/production-capacity.php',
        'app/video/owner-free-proof.php', // legacy compatibility wrapper only
    ];
}
