<?php
declare(strict_types=1);

/**
 * Customer-facing Runware generation facade.
 *
 * Rules:
 * - Sole customer external-AI entry for text/image/video/music/sfx/tts.
 * - Campaign production calls rateb_runware_customer_tts() and never falls back to RATEB voices.
 * - Always goes through rateb_runware_gateway_* (tenant + ledger + registry).
 * - Never calls owner paid-proof / owner-video-adapter.
 * - Never falls back to DeepSeek, Groq, Cloudflare, Horde, Runway, Zhipu, etc.
 * - Live HTTP remains flag-gated inside the gateway (default disarmed).
 * - Unsupported / unverified modalities return a clear unavailable response.
 */

require_once __DIR__ . '/cutover.php';
require_once __DIR__ . '/gateway.php';
require_once __DIR__ . '/tts.php';
require_once __DIR__ . '/music.php';
require_once __DIR__ . '/sfx.php';

/**
 * Modalities customers may request via this facade.
 *
 * @return list<string>
 */
function rateb_runware_customer_modalities(): array
{
    return ['text', 'image', 'video', 'music', 'sfx', 'tts'];
}

/**
 * Map gateway failure to a stable customer payload.
 *
 * @param array<string,mixed> $gateway
 * @return array{ok:bool,code:string,public:string,provider:string,detail?:array<string,mixed>}
 */
function rateb_runware_customer_normalize_result(array $gateway, string $modality): array
{
    $code = (string) ($gateway['code'] ?? ($gateway['ok'] ? '' : 'unavailable'));
    $out = [
        'ok' => !empty($gateway['ok']),
        'code' => $code !== '' ? $code : 'ok',
        'public' => (string) ($gateway['public'] ?? rateb_runware_customer_unavailable_public($code)),
        'provider' => 'runware',
        'modality' => strtolower(trim($modality)),
        'source' => 'runware_customer_gateway',
        'owner_lab' => false,
    ];
    if (isset($gateway['detail']) && is_array($gateway['detail'])) {
        $out['detail'] = $gateway['detail'];
    }
    if (!empty($gateway['ok']) && isset($gateway['result']) && is_array($gateway['result'])) {
        $out['result'] = $gateway['result'];
    }
    return $out;
}

/**
 * Customer generate — gateway only. No legacy provider chain.
 *
 * @param array<string,mixed> $params Must include user_id (>=1).
 * @return array{ok:bool,code:string,public:string,provider:string,modality:string,source:string,owner_lab:bool,detail?:array<string,mixed>,result?:array<string,mixed>}
 */
function rateb_runware_customer_generate(string $modality, array $params = []): array
{
    $modality = strtolower(trim($modality));

    if (rateb_runware_registry_is_voice_modality($modality)) {
        return rateb_runware_customer_normalize_result([
            'ok' => false,
            'code' => 'voice_reserved',
            'public' => rateb_runware_customer_unavailable_public('voice_reserved'),
        ], $modality);
    }

    if (!in_array($modality, rateb_runware_customer_modalities(), true)) {
        return rateb_runware_customer_normalize_result([
            'ok' => false,
            'code' => 'unknown_modality',
            'public' => rateb_runware_customer_unavailable_public('unknown_modality'),
        ], $modality);
    }

    // Defense: customer facade refuses owner-lab context.
    if (!empty($params['owner_lab']) || !empty($params['owner_paid_proof'])
        || !empty($GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT'])) {
        return rateb_runware_customer_normalize_result([
            'ok' => false,
            'code' => 'owner_lab_forbidden',
            'public' => rateb_runware_customer_unavailable_public('owner_lab_forbidden'),
        ], $modality);
    }

    $userId = (int) ($params['user_id'] ?? 0);
    if ($userId < 1) {
        return rateb_runware_customer_normalize_result([
            'ok' => false,
            'code' => 'tenant_required',
            'public' => rateb_runware_customer_unavailable_public('tenant_required'),
        ], $modality);
    }

    $params['user_id'] = $userId;
    $params['caller'] = 'customer';
    unset($params['owner_lab'], $params['owner_paid_proof'], $params['permit_token']);

    if ($modality === 'video' && !isset($params['estimated_usd'])) {
        $seconds = (int) ($params['seconds'] ?? $params['duration'] ?? 0);
        if ($seconds > 0) {
            if (!function_exists('rateb_runware_video_estimate_usd')) {
                require_once __DIR__ . '/transport.php';
            }
            $params['estimated_usd'] = rateb_runware_video_estimate_usd($seconds);
        }
    }

    $gateway = rateb_runware_gateway_execute($modality, $params);
    return rateb_runware_customer_normalize_result($gateway, $modality);
}

/**
 * Image helper shaped like rateb_image_generate_sync for cutover callers.
 *
 * @return array{
 *   ok:bool,
 *   error?:string,
 *   error_class?:string,
 *   provider?:string,
 *   attempts:list<array<string,mixed>>,
 *   public?:string,
 *   code?:string
 * }
 */
function rateb_runware_customer_image_sync(string $prompt, int $width, int $height, int $userId): array
{
    $started = microtime(true);
    $attemptId = 'runware_customer_' . bin2hex(random_bytes(6));
    $resp = rateb_runware_customer_generate('image', [
        'user_id' => $userId,
        'prompt' => $prompt,
        'width' => $width,
        'height' => $height,
        'tier' => 'default',
    ]);
    $durationMs = (int) max(0, round((microtime(true) - $started) * 1000));
    $ok = !empty($resp['ok']);
    $code = (string) ($resp['code'] ?? 'unavailable');
    $attempt = [
        'attempt_id' => $attemptId,
        'called_provider' => true,
        'provider' => 'runware',
        'model' => (string) (($resp['detail']['air_id'] ?? '') ?: ''),
        'ok' => $ok,
        'http' => null,
        'error' => $ok ? '' : $code,
        'error_class' => $ok ? 'ok' : 'unavailable',
        'detail' => $code,
        'duration_ms' => $durationMs,
        'source' => 'runware_customer_gateway',
    ];
    if ($ok) {
        $result = is_array($resp['result'] ?? null) ? $resp['result'] : [];
        return [
            'ok' => true,
            'attempt_id' => $attemptId,
            'bytes' => (string) ($result['bytes'] ?? ''),
            'mime' => (string) ($result['mime'] ?? 'image/png'),
            'model' => (string) ($result['model'] ?? ($resp['detail']['air_id'] ?? '')),
            'provider' => 'runware',
            'http' => 200,
            'attempts' => [$attempt],
            'code' => 'ok',
        ];
    }
    return [
        'ok' => false,
        'error' => $code,
        'error_class' => 'unavailable',
        'detail' => $code,
        'provider' => 'runware',
        'public' => (string) ($resp['public'] ?? rateb_runware_customer_unavailable_public($code)),
        'code' => $code,
        'attempts' => [$attempt],
    ];
}

/**
 * Dedicated Runware TTS helper used by campaign production.
 * Never falls back to RATEB voices or other vendors.
 *
 * @param array<string,mixed> $params
 * @return array{ok:bool,code:string,public:string,provider:string,modality:string,source:string,owner_lab:bool,audio_kind:string,detail?:array<string,mixed>,result?:array<string,mixed>}
 */
function rateb_runware_customer_tts(array $params = []): array
{
    $normalized = rateb_runware_tts_normalize_request($params);
    if (empty($normalized['ok'])) {
        $code = (string) ($normalized['code'] ?? 'provider');
        return rateb_runware_customer_normalize_result([
            'ok' => false,
            'code' => $code,
            'public' => rateb_runware_customer_unavailable_public($code),
        ], 'tts') + ['audio_kind' => 'tts'];
    }

    $params['text'] = (string) $normalized['text'];
    $params['voice'] = (string) $normalized['voice'];
    $params['language'] = (string) $normalized['language'];
    $params['output_format'] = (string) $normalized['format'];
    if (!isset($params['estimated_usd'])) {
        $params['estimated_usd'] = (float) $normalized['estimate_usd'];
    }

    $resp = rateb_runware_customer_generate('tts', $params);
    $resp['audio_kind'] = 'tts';
    $resp['local_ffmpeg_bed'] = false;
    $resp['native_video_audio'] = false;
    return $resp;
}

/**
 * Recover an already-submitted TTS task with documented getResponse.
 * Never creates a new paid audioInference task.
 *
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function rateb_runware_customer_tts_recover(array $params = []): array
{
    $taskUuid = trim((string) ($params['task_uuid'] ?? ''));
    if (!function_exists('rateb_runware_transport_poll_tts')) {
        require_once __DIR__ . '/transport.php';
    }
    $polled = rateb_runware_transport_poll_tts($taskUuid, RATEB_RUNWARE_TTS_HARD_CEILING_USD);
    $status = (string) ($polled['status'] ?? 'processing');
    if ($status === 'completed' && is_array($polled['result'] ?? null)) {
        return [
            'ok' => true,
            'code' => '',
            'public' => '',
            'provider' => 'runware',
            'modality' => 'tts',
            'source' => 'runware_customer_tts_recover',
            'owner_lab' => false,
            'audio_kind' => 'tts',
            'status' => 'completed',
            'result' => $polled['result'],
        ];
    }
    if ($status === 'failed') {
        $code = (string) ($polled['code'] ?? 'provider');
        return rateb_runware_customer_normalize_result([
            'ok' => false,
            'code' => $code !== '' ? $code : 'provider',
            'public' => rateb_runware_customer_unavailable_public($code),
        ], 'tts') + ['audio_kind' => 'tts', 'status' => 'failed'];
    }
    return rateb_runware_customer_normalize_result([
        'ok' => false,
        'code' => 'provider_uncertain',
        'public' => rateb_runware_customer_unavailable_public('provider_uncertain'),
    ], 'tts') + ['audio_kind' => 'tts', 'status' => 'processing'];
}

/**
 * Dedicated Runware Music helper. Never falls back to another vendor.
 *
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function rateb_runware_customer_music(array $params = []): array
{
    $normalized = rateb_runware_music_normalize_request($params);
    if (empty($normalized['ok'])) {
        $code = (string) ($normalized['code'] ?? 'provider');
        return rateb_runware_customer_normalize_result([
            'ok' => false,
            'code' => $code,
            'public' => rateb_runware_customer_unavailable_public($code),
        ], 'music') + ['audio_kind' => 'music', 'local_ffmpeg_bed' => false];
    }
    $params['prompt'] = (string) $normalized['prompt'];
    $params['instrumental'] = !empty($normalized['instrumental']);
    $params['output_format'] = (string) $normalized['format'];
    if (!isset($params['estimated_usd'])) {
        $params['estimated_usd'] = (float) $normalized['estimate_usd'];
    }
    $resp = rateb_runware_customer_generate('music', $params);
    $resp['audio_kind'] = 'music';
    $resp['local_ffmpeg_bed'] = false;
    return $resp;
}

/**
 * Recover an already-submitted Music task with documented getResponse.
 *
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function rateb_runware_customer_music_recover(array $params = []): array
{
    $taskUuid = trim((string) ($params['task_uuid'] ?? ''));
    if (!function_exists('rateb_runware_transport_poll_audio')) {
        require_once __DIR__ . '/transport.php';
    }
    $polled = rateb_runware_transport_poll_audio('music', $taskUuid, RATEB_RUNWARE_MUSIC_HARD_CEILING_USD);
    $status = (string) ($polled['status'] ?? 'processing');
    if ($status === 'completed' && is_array($polled['result'] ?? null)) {
        return [
            'ok' => true,
            'code' => '',
            'public' => '',
            'provider' => 'runware',
            'modality' => 'music',
            'source' => 'runware_customer_music_recover',
            'owner_lab' => false,
            'audio_kind' => 'music',
            'status' => 'completed',
            'result' => $polled['result'],
        ];
    }
    if ($status === 'failed') {
        $code = (string) ($polled['code'] ?? 'provider');
        return rateb_runware_customer_normalize_result([
            'ok' => false,
            'code' => $code !== '' ? $code : 'provider',
            'public' => rateb_runware_customer_unavailable_public($code),
        ], 'music') + ['audio_kind' => 'music', 'status' => 'failed'];
    }
    return rateb_runware_customer_normalize_result([
        'ok' => false,
        'code' => 'provider_uncertain',
        'public' => rateb_runware_customer_unavailable_public('provider_uncertain'),
    ], 'music') + ['audio_kind' => 'music', 'status' => 'processing'];
}

/**
 * Dedicated Runware SFX helper. Never falls back to another vendor.
 *
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function rateb_runware_customer_sfx(array $params = []): array
{
    $normalized = rateb_runware_sfx_normalize_request($params);
    if (empty($normalized['ok'])) {
        $code = (string) ($normalized['code'] ?? 'provider');
        return rateb_runware_customer_normalize_result([
            'ok' => false,
            'code' => $code,
            'public' => rateb_runware_customer_unavailable_public($code),
        ], 'sfx') + ['audio_kind' => 'sfx', 'local_ffmpeg_bed' => false];
    }
    $params['prompt'] = (string) $normalized['prompt'];
    $params['duration'] = (float) $normalized['duration'];
    $params['output_format'] = (string) $normalized['format'];
    if (!isset($params['estimated_usd'])) {
        $params['estimated_usd'] = (float) $normalized['estimate_usd'];
    }
    $resp = rateb_runware_customer_generate('sfx', $params);
    $resp['audio_kind'] = 'sfx';
    $resp['local_ffmpeg_bed'] = false;
    return $resp;
}

/**
 * Recover an already-submitted SFX task with documented getResponse.
 *
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function rateb_runware_customer_sfx_recover(array $params = []): array
{
    $taskUuid = trim((string) ($params['task_uuid'] ?? ''));
    if (!function_exists('rateb_runware_transport_poll_audio')) {
        require_once __DIR__ . '/transport.php';
    }
    $polled = rateb_runware_transport_poll_audio('sfx', $taskUuid, RATEB_RUNWARE_SFX_HARD_CEILING_USD);
    $status = (string) ($polled['status'] ?? 'processing');
    if ($status === 'completed' && is_array($polled['result'] ?? null)) {
        return [
            'ok' => true,
            'code' => '',
            'public' => '',
            'provider' => 'runware',
            'modality' => 'sfx',
            'source' => 'runware_customer_sfx_recover',
            'owner_lab' => false,
            'audio_kind' => 'sfx',
            'status' => 'completed',
            'result' => $polled['result'],
        ];
    }
    if ($status === 'failed') {
        $code = (string) ($polled['code'] ?? 'provider');
        return rateb_runware_customer_normalize_result([
            'ok' => false,
            'code' => $code !== '' ? $code : 'provider',
            'public' => rateb_runware_customer_unavailable_public($code),
        ], 'sfx') + ['audio_kind' => 'sfx', 'status' => 'failed'];
    }
    return rateb_runware_customer_normalize_result([
        'ok' => false,
        'code' => 'provider_uncertain',
        'public' => rateb_runware_customer_unavailable_public('provider_uncertain'),
    ], 'sfx') + ['audio_kind' => 'sfx', 'status' => 'processing'];
}

/**
 * Explicit AI music/SFX request (not local FFmpeg beds).
 * Verified models only; otherwise clear unavailable — no fallback to other vendors.
 *
 * @param array<string,mixed> $params
 * @return array{ok:bool,code:string,public:string,provider:string,audio_kind:string}
 */
function rateb_runware_customer_ai_audio(string $modality, array $params = []): array
{
    $modality = strtolower(trim($modality));
    if ($modality === 'music') {
        return rateb_runware_customer_music($params);
    }
    if ($modality === 'sfx') {
        return rateb_runware_customer_sfx($params);
    }
    return [
        'ok' => false,
        'code' => 'unknown_modality',
        'public' => rateb_runware_customer_unavailable_public('unknown_modality'),
        'provider' => 'runware',
        'audio_kind' => 'ai',
    ];
}

/**
 * Label for local FFmpeg beds — never misrepresented as AI generation.
 *
 * @return array{music:string,sfx:string,audio_kind:string,local_ffmpeg_bed:bool,provider:string}
 */
function rateb_runware_local_audio_bed_meta(array $paths): array
{
    return [
        'music' => (string) ($paths['music'] ?? ''),
        'sfx' => (string) ($paths['sfx'] ?? ''),
        'audio_kind' => 'local_ffmpeg_bed',
        'local_ffmpeg_bed' => true,
        'provider' => 'local_ffmpeg',
        'ai_generation' => false,
    ];
}
