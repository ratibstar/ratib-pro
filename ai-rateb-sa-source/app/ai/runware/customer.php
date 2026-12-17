<?php
declare(strict_types=1);

/**
 * Customer-facing Runware generation facade.
 *
 * Rules:
 * - Sole customer external-AI entry for text/image/video/music/sfx.
 * - Always goes through rateb_runware_gateway_* (tenant + ledger + registry).
 * - Never calls owner paid-proof / owner-video-adapter.
 * - Never falls back to DeepSeek, Groq, Cloudflare, Horde, Runway, Zhipu, etc.
 * - Live HTTP remains flag-gated inside the gateway (default disarmed).
 * - Unsupported / unverified modalities return a clear unavailable response.
 */

require_once __DIR__ . '/cutover.php';
require_once __DIR__ . '/gateway.php';

/**
 * Modalities customers may request via this facade.
 *
 * @return list<string>
 */
function rateb_runware_customer_modalities(): array
{
    return ['text', 'image', 'video', 'music', 'sfx'];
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
 * Explicit AI music/SFX request (not local FFmpeg beds).
 * Verified models only; otherwise clear unavailable — no fallback to other vendors.
 *
 * @param array<string,mixed> $params
 * @return array{ok:bool,code:string,public:string,provider:string,audio_kind:string}
 */
function rateb_runware_customer_ai_audio(string $modality, array $params = []): array
{
    $modality = strtolower(trim($modality));
    if (!in_array($modality, ['music', 'sfx'], true)) {
        return [
            'ok' => false,
            'code' => 'unknown_modality',
            'public' => rateb_runware_customer_unavailable_public('unknown_modality'),
            'provider' => 'runware',
            'audio_kind' => 'ai',
        ];
    }
    $resp = rateb_runware_customer_generate($modality, $params);
    $resp['audio_kind'] = 'ai';
    $resp['local_ffmpeg_bed'] = false;
    return $resp;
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
