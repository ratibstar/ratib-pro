<?php
declare(strict_types=1);

/**
 * Runware-only external AI gateway.
 *
 * Hard rules:
 * - Fail closed: gateway/modality/customer-paid/live-dispatch flags default OFF.
 * - RATEB / legacy voice aliases stay rejected (voice_reserved) without loading voice files.
 * - Dedicated TTS modality uses RATEB_RUNWARE_TTS_ENABLED (default OFF).
 * - Shared platform API key ≠ tenant isolation: every call requires RATEB user_id
 *   and is checked against the per-customer usage ledger.
 * - Does not touch customer points or Moyasar billing tables.
 * - Customer paths never invoke owner paid-proof adapters.
 * - Live HTTP requires RATEB_RUNWARE_CUSTOMER_LIVE_DISPATCH (default off).
 */

require_once __DIR__ . '/cutover.php';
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
        'tts' => 'RATEB_RUNWARE_TTS_ENABLED',
    ];
    if (!isset($map[$modality])) {
        return false;
    }
    $raw = getenv($map[$modality]);
    return rateb_runware_gateway_env_truthy($raw !== false ? (string) $raw : null);
}

/**
 * Explicit customer paid-approval latch (independent of owner RATEB_RUNWARE_PAID_APPROVED).
 * Default off — this cutover never enables it.
 */
function rateb_runware_gateway_customer_paid_approved(): bool
{
    return rateb_runware_gateway_env_truthy(
        getenv('RATEB_RUNWARE_CUSTOMER_PAID_APPROVED') !== false
            ? (string) getenv('RATEB_RUNWARE_CUSTOMER_PAID_APPROVED')
            : null
    );
}

/**
 * Live customer HTTP to Runware. Default off. Distinct from owner live dispatch.
 */
function rateb_runware_gateway_customer_live_dispatch_armed(): bool
{
    return rateb_runware_gateway_env_truthy(
        getenv('RATEB_RUNWARE_CUSTOMER_LIVE_DISPATCH') !== false
            ? (string) getenv('RATEB_RUNWARE_CUSTOMER_LIVE_DISPATCH')
            : null
    );
}

/**
 * Customer routes may enter the dispatch gate only when gateway + modality +
 * customer paid approval are all on. Live HTTP still requires live-dispatch arm.
 */
function rateb_runware_gateway_customer_dispatch_allowed(string $modality): bool
{
    if (!rateb_runware_gateway_enabled()) {
        return false;
    }
    if (!rateb_runware_gateway_modality_enabled($modality)) {
        return false;
    }
    if (!rateb_runware_gateway_customer_paid_approved()) {
        return false;
    }
    return true;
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
            'public' => 'This voice alias is not a Runware TTS request.',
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

    // Customer paid dispatch remains blocked while CUSTOMER_PAID_APPROVED is off.
    if (!rateb_runware_gateway_customer_dispatch_allowed($modality)) {
        return [
            'ok' => false,
            'code' => 'customer_dispatch_disarmed',
            'public' => rateb_runware_customer_unavailable_public('customer_dispatch_disarmed'),
            'detail' => [
                'user_id' => $userId,
                'air_id' => $model['air_id'],
                'estimate_usd' => $estimate,
                'ceiling_usd' => $ceiling,
                'label' => rateb_runware_registry_public_label($modality),
                'paid_approved' => rateb_runware_gateway_customer_paid_approved(),
                'live_dispatch' => rateb_runware_gateway_customer_live_dispatch_armed(),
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
 * Execute path: auth + preflight. Live HTTP only when customer live-dispatch is armed
 * and an injectable transport is present (tests) or a sealed modality transport exists.
 * Default: no network, no spend.
 *
 * @param array<string,mixed> $params
 * @return array{ok:bool,code:string,public?:string,detail?:array<string,mixed>,result?:array<string,mixed>}
 */
function rateb_runware_gateway_execute(string $modality, array $params = []): array
{
    $modality = strtolower(trim($modality));
    $pre = rateb_runware_gateway_preflight($modality, $params);
    if (!$pre['ok']) {
        return $pre;
    }

    $detail = is_array($pre['detail'] ?? null) ? $pre['detail'] : [];
    $userId = (int) ($detail['user_id'] ?? $params['user_id'] ?? 0);

    // Owner lab must never enter customer execute success path.
    if (!empty($params['owner_lab']) || !empty($GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT'])) {
        return [
            'ok' => false,
            'code' => 'owner_lab_forbidden',
            'public' => rateb_runware_customer_unavailable_public('owner_lab_forbidden'),
            'detail' => $detail,
        ];
    }

    if (!rateb_runware_gateway_customer_live_dispatch_armed()) {
        if ($userId > 0) {
            rateb_runware_ledger_record_attempt($userId, 'customer_disarmed_' . bin2hex(random_bytes(4)), [
                'event' => 'customer_dispatch_refused',
                'modality' => $modality,
                'air_id' => (string) ($detail['air_id'] ?? ''),
                'estimated_usd' => (float) ($detail['estimate_usd'] ?? 0),
                'status' => 'disarmed',
                'reason' => 'customer_live_dispatch_disarmed',
            ]);
        }
        return [
            'ok' => false,
            'code' => 'customer_live_dispatch_disarmed',
            'public' => rateb_runware_customer_unavailable_public('customer_live_dispatch_disarmed'),
            'detail' => $detail,
        ];
    }

    // Injectable transport for unit tests only — never a silent legacy-provider failover.
    if (isset($GLOBALS['RATEB_RUNWARE_CUSTOMER_TRANSPORT'])
        && is_callable($GLOBALS['RATEB_RUNWARE_CUSTOMER_TRANSPORT'])) {
        /** @var callable $transport */
        $transport = $GLOBALS['RATEB_RUNWARE_CUSTOMER_TRANSPORT'];
        $transported = $transport($modality, $params, $detail);
        if (!is_array($transported)) {
            return [
                'ok' => false,
                'code' => 'transport_invalid',
                'public' => rateb_runware_customer_unavailable_public('transport_invalid'),
                'detail' => $detail,
            ];
        }
        return $transported + ['detail' => $detail];
    }

    require_once __DIR__ . '/transport.php';
    return rateb_runware_customer_transport_dispatch($modality, $params, $detail);
}

/**
 * Static audit helper: sources allowed to call gateway execute in this phase.
 *
 * @return list<string>
 */
function rateb_runware_gateway_allowed_callers_phase(): array
{
    return [
        'tests/runware-gateway-scaffold.php',
        'tests/runware-customer-cutover.php',
        'app/ai/runware/customer.php',
        'app/ai/runware/owner-video-adapter.php',
        'tests/runware-owner-video-adapter.php',
        'admin/production-capacity.php',
        'app/video/owner-free-proof.php', // legacy compatibility wrapper only
        'app/video/customer-runware-provider.php',
        'app/ai/runware/transport.php',
        'tests/runware-customer-transport.php',
        'tests/runware-tts.php',
        'app/ai/runware/tts.php',
    ];
}
