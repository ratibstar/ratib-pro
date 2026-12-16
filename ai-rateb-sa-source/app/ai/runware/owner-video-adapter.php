<?php
declare(strict_types=1);

/**
 * Owner-only Runware video lab adapter — SOLE authorized spend orchestrator.
 *
 * All owner Runware video execution must enter through
 * rateb_runware_owner_video_execute(). Legacy execute is a compatibility
 * wrapper that delegates here and cannot perform independent provider HTTP.
 *
 * Trusted preflight:
 * - Never trusts caller balance_usd / estimated_usd (including HTTP params).
 * - Balance from server-side probe (injectable in tests).
 * - Estimate from fixed server pricing policy.
 *
 * Live sealed transport exists but only runs when RATEB_RUNWARE_OWNER_LIVE_DISPATCH
 * is armed. Default is disarmed — no provider HTTP.
 *
 * Customer modality flags stay off. Voice / points / billing untouched.
 */

require_once __DIR__ . '/registry.php';
require_once __DIR__ . '/ledger.php';
require_once __DIR__ . '/gateway.php';

const RATEB_RUNWARE_OWNER_VIDEO_AIR = 'pixverse:1@7';
const RATEB_RUNWARE_OWNER_VIDEO_DURATION_SEC = 10;
const RATEB_RUNWARE_OWNER_VIDEO_RESOLUTION = '720p';
const RATEB_RUNWARE_OWNER_VIDEO_AUDIO = false;
/**
 * Fixed RATEB policy *estimate* (USD) for the locked lab profile — not caller-supplied.
 * This is a preflight planning estimate only. It is NOT a provider-enforced charge cap.
 * There is no documented provider pre-submit hard cost guarantee for this profile.
 */
const RATEB_RUNWARE_OWNER_VIDEO_POLICY_ESTIMATE_USD = 0.265;
const RATEB_RUNWARE_OWNER_VIDEO_PRICING_VERSION = 'pixverse-1@7-10s-720p-noaudio-v1';

/**
 * @return list<string>
 */
function rateb_runware_owner_video_allowed_callers(): array
{
    return [
        'admin/production-capacity.php',
        'app/video/owner-free-proof.php', // legacy wrapper only
        'tests/runware-owner-video-adapter.php',
        'tests/runware-paid-proof.php',
        'tests/runware-permit-freeze.php',
        'tests/runware-async-uuid.php',
        'tests/runware-free-path-block.php',
        'tests/runware-crash-safety.php',
    ];
}

/**
 * Test/fault-injection checkpoint. Production callables must not be installed.
 * Injectable via $GLOBALS['RATEB_RUNWARE_OWNER_FAULT_INJECT'] = function(string $name): void.
 */
function rateb_runware_owner_video_fault_checkpoint(string $name): void
{
    if (!isset($GLOBALS['RATEB_RUNWARE_OWNER_FAULT_INJECT'])
        || !is_callable($GLOBALS['RATEB_RUNWARE_OWNER_FAULT_INJECT'])) {
        return;
    }
    /** @var callable(string):void $fn */
    $fn = $GLOBALS['RATEB_RUNWARE_OWNER_FAULT_INJECT'];
    $fn($name);
}

/** Arabic admin copy for ambiguous submission (no secrets). */
function rateb_runware_owner_video_submission_unknown_message_ar(): string
{
    return 'تعذر تأكيد إرسال المهمة إلى Runware. الحالة غير محسومة — لا تُعد الإرسال. احتفظ بمعرّف المحاولة ومعرّف المهمة للاسترداد لاحقاً.';
}

function rateb_runware_owner_video_customer_flags_disabled(): bool
{
    return !rateb_runware_gateway_enabled()
        && !rateb_runware_gateway_modality_enabled('video')
        && !rateb_runware_gateway_customer_dispatch_allowed('video');
}

function rateb_runware_owner_video_live_dispatch_armed(): bool
{
    $raw = getenv('RATEB_RUNWARE_OWNER_LIVE_DISPATCH');
    return rateb_runware_gateway_env_truthy($raw !== false ? (string) $raw : null);
}

/**
 * @param array{type?:string,user_id?:int,email?:string} $actor
 * @return array{ok:bool,code:string,user_id?:int}
 */
function rateb_runware_owner_video_authorize(array $actor): array
{
    if (($actor['type'] ?? '') !== 'owner') {
        return ['ok' => false, 'code' => 'owner_only'];
    }
    $userId = (int) ($actor['user_id'] ?? 0);
    if ($userId < 1) {
        return ['ok' => false, 'code' => 'tenant_required'];
    }
    return ['ok' => true, 'code' => '', 'user_id' => $userId];
}

function rateb_runware_owner_video_bootstrap_video_helpers(): void
{
    if (!function_exists('rateb_video_env')) {
        require_once dirname(__DIR__, 2) . '/video/provider.php';
    }
    if (!function_exists('rateb_video_paid_backup_approved')) {
        require_once dirname(__DIR__, 2) . '/video/free-quota.php';
    }
    if (!function_exists('rateb_video_runware_evaluate_reported_cost')) {
        require_once dirname(__DIR__, 2) . '/video/free-adapters.php';
    }
    if (!function_exists('rateb_video_owner_paid_proof_static_gates_runware')) {
        require_once dirname(__DIR__, 2) . '/video/owner-free-proof.php';
    }
    if (!function_exists('rateb_video_commercial_use_verified')) {
        require_once dirname(__DIR__, 2) . '/video/commercial-use-verification.php';
    }
}

/**
 * Strip untrusted cost/balance overrides (including HTTP-derived params).
 *
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function rateb_runware_owner_video_strip_untrusted_cost_params(array $params): array
{
    unset(
        $params['balance_usd'],
        $params['estimated_usd'],
        $params['cost'],
        $params['cost_usd'],
        $params['balance'],
        $params['override_balance'],
        $params['override_estimate']
    );
    // Profile is server-fixed — ignore caller attempts to change it.
    unset($params['duration_sec'], $params['resolution'], $params['audio'], $params['air_id'], $params['model']);
    return $params;
}

/**
 * Fixed server-controlled pricing for the locked lab profile.
 * Injectable via $GLOBALS['RATEB_RUNWARE_OWNER_PRICING_POLICY'] for fail-closed tests.
 *
 * estimated_usd = RATEB policy estimate only (not a guaranteed charge).
 * ceiling_usd = local post-response acceptance ceiling only (not a provider guarantee).
 * provider_presubmit_cap = false — no documented provider-enforced pre-submit hard cap.
 *
 * @return array{
 *   ok:bool,
 *   code:string,
 *   estimated_usd?:float,
 *   ceiling_usd?:float,
 *   estimate_is_policy_only?:bool,
 *   ceiling_is_local_acceptance_only?:bool,
 *   provider_presubmit_cap?:bool,
 *   air_id?:string,
 *   pricing_version?:string
 * }
 */
function rateb_runware_owner_video_pricing_policy(): array
{
    if (isset($GLOBALS['RATEB_RUNWARE_OWNER_PRICING_POLICY'])
        && is_callable($GLOBALS['RATEB_RUNWARE_OWNER_PRICING_POLICY'])) {
        /** @var callable():array $fn */
        $fn = $GLOBALS['RATEB_RUNWARE_OWNER_PRICING_POLICY'];
        $out = $fn();
        return is_array($out) ? $out : ['ok' => false, 'code' => 'pricing_unavailable'];
    }

    $estimate = (float) RATEB_RUNWARE_OWNER_VIDEO_POLICY_ESTIMATE_USD;
    $ceiling = defined('RATEB_RUNWARE_PAID_MAX_COST_USD')
        ? (float) RATEB_RUNWARE_PAID_MAX_COST_USD
        : 0.50;

    if ($estimate <= 0 || !is_finite($estimate)) {
        return ['ok' => false, 'code' => 'pricing_unavailable'];
    }
    if ($ceiling !== 0.50) {
        return ['ok' => false, 'code' => 'ceiling_misconfigured'];
    }
    if ($estimate > $ceiling + 1e-9) {
        return ['ok' => false, 'code' => 'cost_ceiling', 'estimated_usd' => $estimate, 'ceiling_usd' => $ceiling];
    }

    return [
        'ok' => true,
        'code' => '',
        'estimated_usd' => $estimate,
        'ceiling_usd' => $ceiling,
        // Honest financial controls — never claim a provider hard max charge.
        'estimate_is_policy_only' => true,
        'ceiling_is_local_acceptance_only' => true,
        'provider_presubmit_cap' => false,
        'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
        'duration_sec' => RATEB_RUNWARE_OWNER_VIDEO_DURATION_SEC,
        'resolution' => RATEB_RUNWARE_OWNER_VIDEO_RESOLUTION,
        'audio' => false,
        'pricing_version' => RATEB_RUNWARE_OWNER_VIDEO_PRICING_VERSION,
    ];
}

/**
 * Live balance probe (real provider). Not called from tests — tests inject.
 *
 * @return array{ok:bool,code:string,balance_usd?:float}
 */
function rateb_runware_owner_video_probe_balance_live(): array
{
    rateb_runware_owner_video_bootstrap_video_helpers();
    if (!class_exists('RunwareVideoProvider', false)) {
        require_once dirname(__DIR__, 2) . '/video/free-adapters.php';
    }
    $adapter = new RunwareVideoProvider();
    if (!$adapter->configured()) {
        return ['ok' => false, 'code' => 'api_key_missing'];
    }
    $probe = $adapter->probeAccount();
    if (empty($probe['ok'])) {
        return ['ok' => false, 'code' => (string) ($probe['error'] ?? 'balance_probe_failed')];
    }
    if (!isset($probe['balance']) || !is_numeric($probe['balance'])) {
        return ['ok' => false, 'code' => 'balance_unavailable'];
    }
    return ['ok' => true, 'code' => '', 'balance_usd' => (float) $probe['balance']];
}

/**
 * Server-side balance probe. Prefer injectable fake for tests.
 *
 * @return array{ok:bool,code:string,balance_usd?:float}
 */
function rateb_runware_owner_video_probe_balance(): array
{
    if (isset($GLOBALS['RATEB_RUNWARE_OWNER_BALANCE_PROBE'])
        && is_callable($GLOBALS['RATEB_RUNWARE_OWNER_BALANCE_PROBE'])) {
        /** @var callable():array $fn */
        $fn = $GLOBALS['RATEB_RUNWARE_OWNER_BALANCE_PROBE'];
        $out = $fn();
        return is_array($out) ? $out : ['ok' => false, 'code' => 'balance_probe_failed'];
    }
    return rateb_runware_owner_video_probe_balance_live();
}

/**
 * @param callable|null $fn
 */
function rateb_runware_owner_video_set_balance_probe(?callable $fn): void
{
    if ($fn === null) {
        unset($GLOBALS['RATEB_RUNWARE_OWNER_BALANCE_PROBE']);
        return;
    }
    $GLOBALS['RATEB_RUNWARE_OWNER_BALANCE_PROBE'] = $fn;
}

/**
 * @param callable|null $fn
 */
function rateb_runware_owner_video_set_pricing_policy(?callable $fn): void
{
    if ($fn === null) {
        unset($GLOBALS['RATEB_RUNWARE_OWNER_PRICING_POLICY']);
        return;
    }
    $GLOBALS['RATEB_RUNWARE_OWNER_PRICING_POLICY'] = $fn;
}

/**
 * Trusted owner preflight — ignores caller cost/balance overrides.
 *
 * @param array{type?:string,user_id?:int,email?:string} $actor
 * @param array<string,mixed> $params
 * @return array{ok:bool,code:string,detail?:array<string,mixed>}
 */
function rateb_runware_owner_video_preflight(array $actor, array $params = []): array
{
    $params = rateb_runware_owner_video_strip_untrusted_cost_params($params);

    $auth = rateb_runware_owner_video_authorize($actor);
    if (!$auth['ok']) {
        return ['ok' => false, 'code' => (string) $auth['code']];
    }
    $userId = (int) $auth['user_id'];

    $modality = strtolower(trim((string) ($params['modality'] ?? 'video')));
    if (rateb_runware_registry_is_voice_modality($modality)) {
        return ['ok' => false, 'code' => 'voice_reserved'];
    }
    if ($modality !== 'video') {
        return ['ok' => false, 'code' => 'modality_not_allowed'];
    }

    if (!rateb_runware_owner_video_customer_flags_disabled()) {
        return ['ok' => false, 'code' => 'customer_flags_must_stay_disabled'];
    }

    rateb_runware_owner_video_bootstrap_video_helpers();

    if (!rateb_video_paid_backup_approved('runware')) {
        return ['ok' => false, 'code' => 'paid_not_approved'];
    }

    $gates = rateb_video_owner_paid_proof_static_gates_runware();
    if (empty($gates['ok'])) {
        return [
            'ok' => false,
            'code' => (string) ($gates['code'] ?? 'static_gates_failed'),
            'detail' => ['gate_detail' => (string) ($gates['detail'] ?? '')],
        ];
    }

    if (!rateb_video_owner_free_proof_may_create('runware')) {
        return ['ok' => false, 'code' => 'permit_required'];
    }

    $resolved = rateb_runware_registry_resolve('video', 'default');
    if (!$resolved['ok']) {
        return ['ok' => false, 'code' => (string) ($resolved['code'] ?? 'unknown_model')];
    }
    /** @var array{air_id:string,hard_ceiling_usd:float} $model */
    $model = $resolved['model'];
    if ($model['air_id'] !== RATEB_RUNWARE_OWNER_VIDEO_AIR) {
        return ['ok' => false, 'code' => 'model_not_allowed'];
    }

    $pricing = rateb_runware_owner_video_pricing_policy();
    if (empty($pricing['ok'])) {
        return [
            'ok' => false,
            'code' => (string) ($pricing['code'] ?? 'pricing_unavailable'),
            'detail' => [
                'estimated_usd' => $pricing['estimated_usd'] ?? null,
                'ceiling_usd' => $pricing['ceiling_usd'] ?? null,
            ],
        ];
    }
    if (!isset($pricing['estimated_usd']) || !is_numeric($pricing['estimated_usd'])) {
        return ['ok' => false, 'code' => 'pricing_unavailable'];
    }
    $estimate = (float) $pricing['estimated_usd'];
    $ceiling = defined('RATEB_RUNWARE_PAID_MAX_COST_USD')
        ? (float) RATEB_RUNWARE_PAID_MAX_COST_USD
        : 0.50;
    if ($ceiling !== 0.50) {
        return ['ok' => false, 'code' => 'ceiling_misconfigured'];
    }
    // Enforce ceiling even if an injectable policy returns ok with a high estimate.
    if ($estimate <= 0 || !is_finite($estimate)) {
        return ['ok' => false, 'code' => 'pricing_unavailable'];
    }
    if ($estimate > $ceiling + 1e-9) {
        return [
            'ok' => false,
            'code' => 'cost_ceiling',
            'detail' => ['estimated_usd' => $estimate, 'ceiling_usd' => $ceiling],
        ];
    }

    $probe = rateb_runware_owner_video_probe_balance();
    if (empty($probe['ok'])) {
        return [
            'ok' => false,
            'code' => (string) ($probe['code'] ?? 'balance_probe_failed'),
        ];
    }
    $balance = (float) ($probe['balance_usd'] ?? -1);
    if (!rateb_video_runware_balance_meets_floor($balance)) {
        return [
            'ok' => false,
            'code' => 'insufficient_balance',
            'detail' => [
                'balance_usd' => $balance,
                'floor_usd' => RATEB_RUNWARE_PAID_MIN_BALANCE_USD,
            ],
        ];
    }
    if ($estimate > $balance + 1e-9) {
        return [
            'ok' => false,
            'code' => 'insufficient_balance_for_estimate',
            'detail' => ['balance_usd' => $balance, 'estimated_usd' => $estimate],
        ];
    }

    $daily = rateb_runware_ledger_check_daily_cap(
        $userId,
        $estimate,
        rateb_runware_ledger_default_daily_cap_usd()
    );
    if (!$daily['ok']) {
        return [
            'ok' => false,
            'code' => (string) $daily['code'],
            'detail' => [
                'used_usd' => $daily['used_usd'] ?? null,
                'cap_usd' => $daily['cap_usd'] ?? null,
            ],
        ];
    }

    if (!rateb_runware_gateway_api_key_configured()) {
        return ['ok' => false, 'code' => 'api_key_missing'];
    }

    return [
        'ok' => true,
        'code' => '',
        'detail' => [
            'user_id' => $userId,
            'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
            'estimated_usd' => $estimate,
            'ceiling_usd' => $ceiling,
            'balance_usd' => $balance,
            'pricing_version' => (string) ($pricing['pricing_version'] ?? ''),
            'duration_sec' => RATEB_RUNWARE_OWNER_VIDEO_DURATION_SEC,
            'resolution' => RATEB_RUNWARE_OWNER_VIDEO_RESOLUTION,
            'audio' => false,
            'customer_dispatch' => false,
            'points_touched' => false,
            'billing_touched' => false,
            'trusted_preflight' => true,
        ],
    ];
}

/**
 * @return array{ok:bool,code:string,path?:string,sha256?:string}
 */
function rateb_runware_owner_video_persist_mp4(string $bytes): array
{
    rateb_runware_owner_video_bootstrap_video_helpers();
    return rateb_video_owner_paid_proof_persist_mp4('runware', $bytes);
}

/**
 * Classify transport envelope for Phase 3 submission lifecycle.
 * Timeout / connection loss are NEVER treated as proof of non-submission.
 *
 * @param array<string,mixed> $provider
 */
function rateb_runware_owner_video_classify_submission_outcome(array $provider): string
{
    $explicit = trim((string) ($provider['submission_outcome'] ?? ''));
    if (in_array($explicit, ['acknowledged', 'duplicate_uuid', 'timeout', 'connection_lost', 'ambiguous', 'rejected'], true)) {
        return $explicit;
    }
    $code = trim((string) ($provider['code'] ?? ''));
    if ($code === 'duplicate_uuid' || !empty($provider['duplicate_uuid'])) {
        return 'duplicate_uuid';
    }
    // A structured provider envelope (ok true/false) means the submit was acknowledged —
    // including clear generation failures with a known cost. Do not treat as ambiguous.
    if (array_key_exists('ok', $provider) || !empty($provider['provider_acked'])) {
        return 'acknowledged';
    }
    // No envelope: timeout/connection loss are NOT proof the provider never received the task.
    if (in_array($code, ['timeout', 'connection_lost', 'curl_timeout'], true)) {
        return 'timeout';
    }
    return 'ambiguous';
}

/**
 * Sealed server-side transport. Uses fixed profile + durable client taskUUID.
 * Async delivery = documented taskUUID submit + getResponse poll (project Runware path).
 * Must not be invoked unless live dispatch is armed (execute enforces this).
 *
 * @param array<string,mixed> $spec
 * @return array{ok:bool,code:string,task_id?:string,cost?:float|null,bytes?:string,submission_outcome?:string}
 */
function rateb_runware_owner_video_sealed_transport(array $spec): array
{
    // Refuse arbitrary caller overrides even if smuggled into $spec.
    $air = RATEB_RUNWARE_OWNER_VIDEO_AIR;
    $duration = RATEB_RUNWARE_OWNER_VIDEO_DURATION_SEC;
    $resolution = RATEB_RUNWARE_OWNER_VIDEO_RESOLUTION;
    if ((string) ($spec['air_id'] ?? $air) !== $air
        || (int) ($spec['duration_sec'] ?? $duration) !== $duration
        || (string) ($spec['resolution'] ?? $resolution) !== $resolution
        || !empty($spec['audio'])) {
        return ['ok' => false, 'code' => 'profile_tamper', 'submission_outcome' => 'rejected'];
    }
    if (!empty($spec['endpoint']) || !empty($spec['url']) || !empty($spec['model'])) {
        return ['ok' => false, 'code' => 'endpoint_not_allowed', 'submission_outcome' => 'rejected'];
    }
    $taskUuid = trim((string) ($spec['task_uuid'] ?? ''));
    if ($taskUuid === '' || preg_match('/^[0-9a-fA-F-]{36}$/', $taskUuid) !== 1) {
        return ['ok' => false, 'code' => 'task_uuid_required', 'submission_outcome' => 'rejected'];
    }

    rateb_runware_owner_video_bootstrap_video_helpers();
    if (!class_exists('RunwareVideoProvider', false)) {
        require_once dirname(__DIR__, 2) . '/video/free-adapters.php';
    }
    $adapter = new RunwareVideoProvider();
    if ($adapter->modelId() !== RATEB_RUNWARE_OWNER_VIDEO_AIR) {
        return ['ok' => false, 'code' => 'model_not_allowed', 'submission_outcome' => 'rejected'];
    }

    $prompt = mb_substr(trim((string) ($spec['prompt'] ?? '')), 0, 512);
    if ($prompt === '') {
        $prompt = 'RATEB owner paid-proof only. Static product shot, no text overlay.';
    }
    $imageDataUri = (string) ($spec['image_data_uri'] ?? '');
    if ($imageDataUri === '') {
        $imageDataUri = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
    }

    try {
        if (!method_exists($adapter, 'generateFromImageWithDurableUuid')) {
            return ['ok' => false, 'code' => 'async_submit_unavailable', 'submission_outcome' => 'rejected'];
        }
        /** @var array<string,mixed> $created */
        $created = $adapter->generateFromImageWithDurableUuid($imageDataUri, $prompt, $duration, $taskUuid);
        $taskId = (string) ($created['task_id'] ?? $taskUuid);
        $cost = array_key_exists('cost', $created) && is_numeric($created['cost'])
            ? (float) $created['cost']
            : null;
        if (!empty($created['duplicate_uuid'])) {
            return [
                'ok' => false,
                'code' => 'duplicate_uuid',
                'task_id' => $taskUuid,
                'submission_outcome' => 'duplicate_uuid',
                'provider_acked' => true,
            ];
        }
        if ($taskId === '') {
            return [
                'ok' => false,
                'code' => 'provider',
                'cost' => $cost,
                'task_id' => $taskUuid,
                'submission_outcome' => 'acknowledged',
                'provider_acked' => true,
            ];
        }
        if (function_exists('rateb_video_owner_free_proof_consume_finalize')) {
            rateb_video_owner_free_proof_consume_finalize('runware', $taskId);
        }
        $await = rateb_video_owner_paid_proof_await_runware($adapter, $taskId);
        if (array_key_exists('cost', $await) && is_numeric($await['cost'])) {
            $cost = (float) $await['cost'];
        }
        if (empty($await['ok'])) {
            return [
                'ok' => false,
                'code' => (string) ($await['code'] ?? 'incomplete_output'),
                'task_id' => $taskId,
                'cost' => $cost,
                'submission_outcome' => 'acknowledged',
                'provider_acked' => true,
            ];
        }
        $costCheck = rateb_video_runware_evaluate_reported_cost($cost);
        if (empty($costCheck['ok'])) {
            return [
                'ok' => false,
                'code' => (string) ($costCheck['code'] ?? 'missing_cost'),
                'task_id' => $taskId,
                'cost' => isset($costCheck['cost']) ? (float) $costCheck['cost'] : $cost,
                'submission_outcome' => 'acknowledged',
                'provider_acked' => true,
            ];
        }
        return [
            'ok' => true,
            'code' => 'ok',
            'task_id' => $taskId,
            'cost' => (float) $costCheck['cost'],
            'bytes' => (string) ($await['bytes'] ?? ''),
            'submission_outcome' => 'acknowledged',
            'provider_acked' => true,
        ];
    } catch (Throwable $e) {
        $code = $e instanceof RuntimeException ? $e->getMessage() : 'exception';
        $code = $code !== '' ? $code : 'exception';
        if (in_array($code, ['timeout', 'connection_lost', 'curl_timeout'], true)) {
            return [
                'ok' => false,
                'code' => $code,
                'task_id' => $taskUuid,
                'submission_outcome' => 'timeout',
            ];
        }
        if ($code === 'duplicate_uuid') {
            return [
                'ok' => false,
                'code' => 'duplicate_uuid',
                'task_id' => $taskUuid,
                'submission_outcome' => 'duplicate_uuid',
                'provider_acked' => true,
            ];
        }
        // Unknown exception after wire may still have reached the provider — ambiguous.
        return [
            'ok' => false,
            'code' => $code,
            'task_id' => $taskUuid,
            'submission_outcome' => 'ambiguous',
        ];
    }
}

/**
 * @param array{type?:string,user_id?:int,email?:string} $actor
 * @param array<string,mixed> $params
 * @param null|callable(array<string,mixed>):array<string,mixed> $transport  Test inject only
 * @return array{ok:bool,code:string,request_id?:string,detail?:array<string,mixed>,path?:string,cost?:float|null,task_id?:string}
 */
function rateb_runware_owner_video_execute(array $actor, array $params = [], ?callable $transport = null): array
{
    $params = rateb_runware_owner_video_strip_untrusted_cost_params($params);
    $dryRun = !array_key_exists('dry_run', $params) || (bool) $params['dry_run'];

    $auth = rateb_runware_owner_video_authorize($actor);
    if (!$auth['ok']) {
        return ['ok' => false, 'code' => (string) $auth['code']];
    }
    $userId = (int) $auth['user_id'];

    $requestId = trim((string) ($params['request_id'] ?? ''));
    if ($requestId === '') {
        $requestId = 'ownervid_' . bin2hex(random_bytes(12));
    }

    // Phase 3: never resubmit an existing submission lifecycle for this attempt.
    $existingSub = rateb_runware_ledger_request_submission_snapshot($userId, $requestId);
    if (!empty($existingSub['has_submission'])) {
        $state = (string) ($existingSub['state'] ?? '');
        $code = match ($state) {
            'submission_unknown' => 'submission_unknown',
            'submitting' => 'submission_in_progress',
            'prepared' => 'submission_prepared',
            default => 'retry_blocked',
        };
        return [
            'ok' => false,
            'code' => $code,
            'request_id' => $requestId,
            'task_id' => (string) ($existingSub['task_uuid'] ?? ''),
            'detail' => [
                'task_uuid' => (string) ($existingSub['task_uuid'] ?? ''),
                'submission_state' => $state,
                'unresolved' => !empty($existingSub['unresolved']),
                'resubmit' => false,
                'message_ar' => $state === 'submission_unknown'
                    ? rateb_runware_owner_video_submission_unknown_message_ar()
                    : 'هذه المحاولة مسجّلة مسبقاً. لا يُسمح بإرسال مهمة Runware ثانية لنفس المحاولة.',
            ],
        ];
    }

    // Shared idempotency: block before permit so legacy+new share ledger protection.
    if (rateb_runware_ledger_has_event($userId, $requestId, 'provider_response')
        || rateb_runware_ledger_has_event($userId, $requestId, 'settlement')
        || rateb_runware_ledger_has_event($userId, $requestId, 'dispatch')) {
        return [
            'ok' => false,
            'code' => 'retry_blocked',
            'request_id' => $requestId,
        ];
    }

    $pre = rateb_runware_owner_video_preflight($actor, $params);
    if (!$pre['ok']) {
        return $pre;
    }
    /** @var array<string,mixed> $detail */
    $detail = $pre['detail'] ?? [];
    $estimate = (float) $detail['estimated_usd'];

    $useInjected = $transport !== null;
    $useSealed = !$dryRun && !$useInjected && rateb_runware_owner_video_live_dispatch_armed();
    if ($dryRun) {
        $attemptStatus = 'dry_run';
    } elseif (!$useInjected && !$useSealed) {
        // Disarmed: never reached provider — must not freeze future permits.
        $attemptStatus = 'live_dispatch_disabled';
    } else {
        $attemptStatus = 'planned';
    }

    $attempt = rateb_runware_ledger_record_attempt($userId, $requestId, [
        'modality' => 'video',
        'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
        'estimated_usd' => $estimate,
        'status' => $attemptStatus,
        'provider_code' => '',
    ]);
    if (!$attempt['ok']) {
        // Duplicate attempt with prior trail — surface durable UUID if any.
        $snap = rateb_runware_ledger_request_submission_snapshot($userId, $requestId);
        return [
            'ok' => false,
            'code' => (string) $attempt['code'],
            'request_id' => $requestId,
            'task_id' => (string) ($snap['task_uuid'] ?? ''),
            'detail' => [
                'task_uuid' => (string) ($snap['task_uuid'] ?? ''),
                'submission_state' => (string) ($snap['state'] ?? ''),
                'resubmit' => false,
            ],
        ];
    }
    rateb_runware_owner_video_fault_checkpoint('after_attempt');

    if ($dryRun || (!$useInjected && !$useSealed)) {
        return [
            'ok' => false,
            'code' => $dryRun ? 'dispatch_not_implemented' : 'live_dispatch_disabled',
            'request_id' => $requestId,
            'detail' => array_merge($detail, [
                'dry_run' => $dryRun,
                'permit_consumed' => false,
                'http' => false,
                'live_armed' => rateb_runware_owner_video_live_dispatch_armed(),
            ]),
        ];
    }

    $dispatch = $useInjected ? $transport : 'rateb_runware_owner_video_sealed_transport';

    // Crash-safe order: durable UUID + prepared submission BEFORE permit consume.
    // A crash after prepared freezes new permits (Phase 2) and blocks second submit.
    rateb_runware_owner_video_bootstrap_video_helpers();
    $taskUuid = rateb_runware_ledger_new_task_uuid();
    $createdAt = gmdate('c');
    $prepared = rateb_runware_ledger_record_submission($userId, $requestId, 'prepared', [
        'task_uuid' => $taskUuid,
        'estimated_usd' => $estimate,
        'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
        'duration_sec' => RATEB_RUNWARE_OWNER_VIDEO_DURATION_SEC,
        'resolution' => RATEB_RUNWARE_OWNER_VIDEO_RESOLUTION,
        'pricing_version' => RATEB_RUNWARE_OWNER_VIDEO_PRICING_VERSION,
        'created_at' => $createdAt,
        'profile' => 'owner_paid_proof',
        'provider_code' => 'uuid_persisted',
    ]);
    if (!$prepared['ok']) {
        return [
            'ok' => false,
            'code' => (string) $prepared['code'],
            'request_id' => $requestId,
            'task_id' => $taskUuid,
        ];
    }
    rateb_runware_owner_video_fault_checkpoint('after_prepared');

    // Permit consume under platform freeze lock (serialized with issue + scan).
    // One-shot: consume fails closed if already used; UUID already durable.
    $consumeGate = rateb_runware_owner_lab_with_freeze_lock(static function () use ($userId, $requestId, $taskUuid, $estimate): array {
        if (!rateb_video_owner_free_proof_consume('runware', 'pending:' . $requestId)) {
            return ['ok' => false, 'code' => 'permit_consume_failed'];
        }
        $marked = rateb_runware_ledger_record_permit_consume($userId, $requestId, [
            'task_uuid' => $taskUuid,
            'estimated_usd' => $estimate,
            'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
            'status' => 'consumed',
            'provider_code' => 'permit_consumed',
        ]);
        if (!$marked['ok']) {
            return ['ok' => false, 'code' => (string) ($marked['code'] ?? 'permit_consume_ledger_failed')];
        }
        return ['ok' => true, 'code' => ''];
    });
    if (!$consumeGate['ok']) {
        return [
            'ok' => false,
            'code' => (string) ($consumeGate['code'] ?? 'freeze_lock_failed'),
            'request_id' => $requestId,
            'task_id' => $taskUuid,
            'detail' => [
                'task_uuid' => $taskUuid,
                'submission_state' => 'prepared',
                'unresolved' => true,
                'resubmit' => false,
                'permit_consumed' => false,
            ],
        ];
    }
    /** @var array{ok:bool,code:string} $consumeResult */
    $consumeResult = $consumeGate['result'];
    if (empty($consumeResult['ok'])) {
        return [
            'ok' => false,
            'code' => (string) ($consumeResult['code'] ?? 'permit_consume_failed'),
            'request_id' => $requestId,
            'task_id' => $taskUuid,
            'detail' => [
                'task_uuid' => $taskUuid,
                'submission_state' => 'prepared',
                'unresolved' => true,
                'resubmit' => false,
                'permit_consumed' => false,
            ],
        ];
    }
    rateb_runware_owner_video_fault_checkpoint('after_permit_consume');

    $submitting = rateb_runware_ledger_record_submission($userId, $requestId, 'submitting', [
        'task_uuid' => $taskUuid,
        'estimated_usd' => $estimate,
        'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
        'provider_code' => 'submitting',
    ]);
    if (!$submitting['ok']) {
        return [
            'ok' => false,
            'code' => (string) $submitting['code'],
            'request_id' => $requestId,
            'task_id' => $taskUuid,
        ];
    }
    rateb_runware_owner_video_fault_checkpoint('after_submitting');

    $GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT'] = true;
    rateb_runware_owner_video_fault_checkpoint('before_transport');
    try {
        $spec = [
            'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
            'duration_sec' => RATEB_RUNWARE_OWNER_VIDEO_DURATION_SEC,
            'resolution' => RATEB_RUNWARE_OWNER_VIDEO_RESOLUTION,
            'audio' => false,
            'estimated_usd' => $estimate,
            'request_id' => $requestId,
            'task_uuid' => $taskUuid,
            'prompt' => mb_substr(trim((string) ($params['prompt'] ?? '')), 0, 512),
            'image_data_uri' => (string) ($params['image_data_uri'] ?? ''),
        ];

        /** @var array<string,mixed> $provider */
        $provider = is_string($dispatch)
            ? rateb_runware_owner_video_sealed_transport($spec)
            : $dispatch($spec);

        if (!is_array($provider)) {
            unset($GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT']);
            // Non-array return is ambiguous after submitting — do not claim failure.
            rateb_runware_ledger_record_submission($userId, $requestId, 'submission_unknown', [
                'task_uuid' => $taskUuid,
                'estimated_usd' => $estimate,
                'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
                'provider_code' => 'provider_invalid_envelope',
            ]);
            return [
                'ok' => false,
                'code' => 'submission_unknown',
                'request_id' => $requestId,
                'task_id' => $taskUuid,
                'detail' => [
                    'task_uuid' => $taskUuid,
                    'submission_state' => 'submission_unknown',
                    'unresolved' => true,
                    'resubmit' => false,
                    'message_ar' => rateb_runware_owner_video_submission_unknown_message_ar(),
                ],
            ];
        }

        $outcome = rateb_runware_owner_video_classify_submission_outcome($provider);
        if (in_array($outcome, ['timeout', 'connection_lost', 'ambiguous'], true)) {
            unset($GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT']);
            rateb_runware_ledger_record_submission($userId, $requestId, 'submission_unknown', [
                'task_uuid' => $taskUuid,
                'estimated_usd' => $estimate,
                'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
                'provider_code' => (string) ($provider['code'] ?? $outcome),
            ]);
            return [
                'ok' => false,
                'code' => 'submission_unknown',
                'request_id' => $requestId,
                'task_id' => $taskUuid,
                'detail' => [
                    'task_uuid' => $taskUuid,
                    'submission_state' => 'submission_unknown',
                    'submission_outcome' => $outcome,
                    'unresolved' => true,
                    'resubmit' => false,
                    'message_ar' => rateb_runware_owner_video_submission_unknown_message_ar(),
                ],
            ];
        }

        if ($outcome === 'duplicate_uuid') {
            unset($GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT']);
            rateb_runware_ledger_record_submission($userId, $requestId, 'submitted', [
                'task_uuid' => $taskUuid,
                'estimated_usd' => $estimate,
                'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
                'provider_code' => 'duplicate_uuid',
            ]);
            // Phase 2-compatible freeze marker without a second provider submit.
            if (!rateb_runware_ledger_has_event($userId, $requestId, 'dispatch')) {
                rateb_runware_ledger_record_dispatch($userId, $requestId, [
                    'estimated_usd' => $estimate,
                    'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
                    'task_uuid' => $taskUuid,
                    'status' => 'submitted',
                    'provider_code' => 'duplicate_uuid',
                ]);
            }
            return [
                'ok' => false,
                'code' => 'duplicate_uuid_existing',
                'request_id' => $requestId,
                'task_id' => $taskUuid,
                'detail' => [
                    'task_uuid' => $taskUuid,
                    'submission_state' => 'submitted',
                    'unresolved' => true,
                    'resubmit' => false,
                    'message_ar' => 'معرّف المهمة موجود مسبقاً لدى المزود. لم يُنشأ إرسال ثانٍ.',
                ],
            ];
        }

        // Acknowledged: persist submitted, then continue settlement path.
        rateb_runware_ledger_record_submission($userId, $requestId, 'submitted', [
            'task_uuid' => $taskUuid,
            'estimated_usd' => $estimate,
            'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
            'provider_code' => (string) ($provider['code'] ?? 'ok'),
        ]);
        if (!rateb_runware_ledger_has_event($userId, $requestId, 'dispatch')) {
            rateb_runware_ledger_record_dispatch($userId, $requestId, [
                'estimated_usd' => $estimate,
                'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
                'task_uuid' => $taskUuid,
                'status' => 'submitted',
                'provider_code' => 'provider_acked',
            ]);
        }

        $taskId = trim((string) ($provider['task_id'] ?? $taskUuid));
        if ($taskId === '') {
            $taskId = $taskUuid;
        }
        $costRaw = $provider['cost'] ?? null;
        $bytes = (string) ($provider['bytes'] ?? '');
        $providerCode = (string) ($provider['code'] ?? '');
        $hasNumericCost = is_numeric($costRaw);
        $costStatus = $hasNumericCost ? 'provider_received' : 'unknown_cost';

        rateb_runware_ledger_record_provider_response($userId, $requestId, [
            'estimated_usd' => $estimate,
            'actual_usd' => $hasNumericCost ? (float) $costRaw : null,
            'task_uuid' => $taskUuid,
            'status' => $costStatus,
            'provider_code' => $providerCode !== '' ? $providerCode : 'ok',
            'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
        ]);

        if (array_key_exists('ok', $provider) && $provider['ok'] === false) {
            unset($GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT']);
            $failCode = $providerCode !== '' ? $providerCode : 'provider';
            rateb_runware_ledger_record_settlement($userId, $requestId, [
                'estimated_usd' => $estimate,
                'actual_usd' => $hasNumericCost ? (float) $costRaw : null,
                'task_uuid' => $taskUuid,
                'status' => $hasNumericCost ? 'failed' : 'failed_unknown_cost',
                'provider_code' => $failCode,
                'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
            ]);
            return [
                'ok' => false,
                'code' => $failCode,
                'request_id' => $requestId,
                'task_id' => $taskUuid,
                'cost' => $hasNumericCost ? (float) $costRaw : null,
            ];
        }

        $costCheck = rateb_video_runware_evaluate_reported_cost($costRaw);
        if (empty($costCheck['ok'])) {
            unset($GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT']);
            $rej = (string) ($costCheck['code'] ?? 'missing_cost');
            rateb_runware_ledger_record_settlement($userId, $requestId, [
                'estimated_usd' => $estimate,
                'actual_usd' => isset($costCheck['cost']) ? (float) $costCheck['cost'] : ($hasNumericCost ? (float) $costRaw : null),
                'task_uuid' => $taskUuid,
                'status' => $rej === 'missing_cost' ? 'failed_unknown_cost' : 'cost_rejected',
                'provider_code' => $rej,
                'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
            ]);
            return [
                'ok' => false,
                'code' => $rej,
                'request_id' => $requestId,
                'task_id' => $taskUuid,
            ];
        }
        $costValue = (float) $costCheck['cost'];

        $persisted = rateb_runware_owner_video_persist_mp4($bytes);
        if (empty($persisted['ok'])) {
            unset($GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT']);
            rateb_runware_ledger_record_settlement($userId, $requestId, [
                'estimated_usd' => $estimate,
                'actual_usd' => $costValue,
                'task_uuid' => $taskUuid,
                'status' => 'persist_failed',
                'provider_code' => (string) ($persisted['code'] ?? 'invalid_mp4'),
                'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
            ]);
            return [
                'ok' => false,
                'code' => (string) ($persisted['code'] ?? 'invalid_mp4'),
                'request_id' => $requestId,
                'cost' => $costValue,
                'task_id' => $taskUuid,
            ];
        }

        if (function_exists('rateb_video_owner_free_proof_consume_finalize') && $taskUuid !== '') {
            rateb_video_owner_free_proof_consume_finalize('runware', $taskUuid);
        }

        // Lab evidence without promoting customer create_verified.
        if (function_exists('rateb_video_free_audit_write')) {
            rateb_video_free_audit_write([
                'event' => defined('RATEB_RUNWARE_PAID_PROOF_LAB_EVENT')
                    ? RATEB_RUNWARE_PAID_PROOF_LAB_EVENT
                    : 'owner_paid_proof_lab_accepted',
                'provider' => 'runware',
                'task_id' => mb_substr($taskUuid, 0, 120),
                'request_id' => $requestId,
                'mp4_validated' => true,
                'mp4_path' => (string) ($persisted['path'] ?? ''),
                'mp4_sha256' => (string) ($persisted['sha256'] ?? ''),
                'cost_usd' => $costValue,
                'model' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
                'customer_access' => false,
                'customer_dispatch' => false,
                'create_verified_promoted' => false,
            ]);
        }

        $settle = rateb_runware_ledger_record_settlement($userId, $requestId, [
            'estimated_usd' => $estimate,
            'actual_usd' => $costValue,
            'task_uuid' => $taskUuid,
            'status' => 'settled',
            'provider_code' => 'ok',
            'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
        ]);
        unset($GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT']);

        if (!$settle['ok']) {
            return [
                'ok' => false,
                'code' => (string) $settle['code'],
                'request_id' => $requestId,
                'path' => (string) ($persisted['path'] ?? ''),
                'cost' => $costValue,
                'task_id' => $taskUuid,
            ];
        }

        return [
            'ok' => true,
            'code' => '',
            'request_id' => $requestId,
            'path' => (string) ($persisted['path'] ?? ''),
            'cost' => $costValue,
            'task_id' => $taskUuid,
            'detail' => [
                'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
                'task_uuid' => $taskUuid,
                'submission_state' => 'submitted',
                'customer_dispatch' => false,
                'points_touched' => false,
                'billing_touched' => false,
                'sha256' => (string) ($persisted['sha256'] ?? ''),
            ],
        ];
    } catch (Throwable $e) {
        unset($GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT']);
        // Exception after submitting is financially ambiguous — never auto-resubmit.
        if (isset($taskUuid) && is_string($taskUuid) && $taskUuid !== ''
            && !rateb_runware_ledger_has_event($userId, $requestId, 'settlement')) {
            $snap = rateb_runware_ledger_request_submission_snapshot($userId, $requestId);
            if (($snap['state'] ?? '') === 'submitting') {
                rateb_runware_ledger_record_submission($userId, $requestId, 'submission_unknown', [
                    'task_uuid' => $taskUuid,
                    'estimated_usd' => $estimate,
                    'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
                    'provider_code' => 'exception',
                ]);
                return [
                    'ok' => false,
                    'code' => 'submission_unknown',
                    'request_id' => $requestId,
                    'task_id' => $taskUuid,
                    'detail' => [
                        'task_uuid' => $taskUuid,
                        'submission_state' => 'submission_unknown',
                        'unresolved' => true,
                        'resubmit' => false,
                        'message_ar' => rateb_runware_owner_video_submission_unknown_message_ar(),
                    ],
                ];
            }
        }
        rateb_runware_ledger_record_settlement($userId, $requestId, [
            'estimated_usd' => $estimate,
            'task_uuid' => isset($taskUuid) ? (string) $taskUuid : '',
            'status' => 'failed_unknown_cost',
            'provider_code' => 'exception',
            'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
        ]);
        return [
            'ok' => false,
            'code' => 'exception',
            'request_id' => $requestId,
            'detail' => ['message' => 'owner_video_exception'],
        ];
    }
}
