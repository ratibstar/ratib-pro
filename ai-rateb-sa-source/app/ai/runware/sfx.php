<?php
declare(strict_types=1);

/**
 * Runware SFX helpers for mirelo:1@1.
 *
 * Docs:
 * - https://runware.ai/docs/models/mirelo-sfx-1-5
 * - https://runware.ai/docs/models/mirelo-sfx-1-5/schema.json
 *
 * Official AIR: mirelo:1@1
 * Status: live
 * Pricing: $0.01 per second
 * Text-to-audio duration: 1–10 seconds. Campaign production uses explicit storyboard cues only.
 * This file never calls another SFX vendor.
 */

const RATEB_RUNWARE_SFX_AIR = 'mirelo:1@1';
const RATEB_RUNWARE_SFX_USD_PER_SECOND = 0.01;
const RATEB_RUNWARE_SFX_HARD_CEILING_USD = 0.15;
const RATEB_RUNWARE_SFX_CAMPAIGN_CEILING_USD = 0.50;
const RATEB_RUNWARE_SFX_DEFAULT_FORMAT = 'MP3';
const RATEB_RUNWARE_SFX_PROMPT_MIN = 2;
const RATEB_RUNWARE_SFX_PROMPT_MAX = 3000;
const RATEB_RUNWARE_SFX_DURATION_MIN = 1.0;
const RATEB_RUNWARE_SFX_DURATION_MAX = 10.0;

/** @return list<string> */
function rateb_runware_sfx_output_formats(): array
{
    return ['MP3', 'WAV', 'FLAC', 'OGG'];
}

function rateb_runware_sfx_estimate_usd(float $durationSeconds): float
{
    return round(max(0.0, $durationSeconds) * RATEB_RUNWARE_SFX_USD_PER_SECOND, 6);
}

function rateb_runware_sfx_mime_for_format(string $format): string
{
    return match (strtoupper($format)) {
        'WAV' => 'audio/wav',
        'FLAC' => 'audio/flac',
        'OGG' => 'audio/ogg',
        default => 'audio/mpeg',
    };
}

/**
 * @return array{ok:bool,code:string,format?:string,mime?:string}
 */
function rateb_runware_sfx_validate_audio_bytes(string $bytes, string $format = 'MP3'): array
{
    $format = strtoupper(trim($format));
    if (!in_array($format, rateb_runware_sfx_output_formats(), true)) {
        return ['ok' => false, 'code' => 'invalid_audio'];
    }
    if (strlen($bytes) < 16) {
        return ['ok' => false, 'code' => 'invalid_audio'];
    }

    $ok = match ($format) {
        'MP3' => str_starts_with($bytes, 'ID3')
            || (ord($bytes[0]) === 0xFF && (ord($bytes[1]) & 0xE0) === 0xE0),
        'WAV' => str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WAVE',
        'FLAC' => str_starts_with($bytes, 'fLaC'),
        'OGG' => str_starts_with($bytes, 'OggS'),
        default => false,
    };
    if (!$ok) {
        return ['ok' => false, 'code' => 'invalid_audio'];
    }
    return [
        'ok' => true,
        'code' => '',
        'format' => $format,
        'mime' => rateb_runware_sfx_mime_for_format($format),
    ];
}

function rateb_runware_sfx_explicit_cue(array $scene): string
{
    $value = $scene['sfx_cue'] ?? null;
    if (!is_string($value)) {
        return '';
    }
    return trim($value);
}

/**
 * @param array<string,mixed> $params
 * @return array{ok:bool,code:string,prompt?:string,duration?:float,format?:string,estimate_usd?:float,campaign_id?:int,scene?:int}
 */
function rateb_runware_sfx_normalize_request(array $params): array
{
    if (!empty($params['video']) || !empty($params['inputs']['video'])) {
        return ['ok' => false, 'code' => 'invalid_sfx_input'];
    }

    $prompt = trim((string) ($params['prompt'] ?? $params['positivePrompt'] ?? $params['sfx_cue'] ?? ''));
    if ($prompt === '') {
        return ['ok' => false, 'code' => 'missing_prompt'];
    }
    $len = mb_strlen($prompt);
    if ($len < RATEB_RUNWARE_SFX_PROMPT_MIN || $len > RATEB_RUNWARE_SFX_PROMPT_MAX) {
        return ['ok' => false, 'code' => 'invalid_prompt'];
    }

    if (!array_key_exists('duration', $params) && !array_key_exists('seconds', $params)) {
        $duration = 10.0;
    } else {
        $duration = (float) ($params['duration'] ?? $params['seconds'] ?? 0);
    }
    if ($duration < RATEB_RUNWARE_SFX_DURATION_MIN - 1e-9 || $duration > RATEB_RUNWARE_SFX_DURATION_MAX + 1e-9) {
        return ['ok' => false, 'code' => 'invalid_duration'];
    }

    $campaignId = (int) ($params['campaign_id'] ?? 0);
    $scene = (int) ($params['scene'] ?? $params['scene_index'] ?? 0);
    if (!empty($params['require_association']) && ($campaignId < 1 || $scene < 1)) {
        return ['ok' => false, 'code' => 'missing_scene'];
    }

    $format = strtoupper(trim((string) ($params['output_format'] ?? $params['outputFormat'] ?? RATEB_RUNWARE_SFX_DEFAULT_FORMAT)));
    if ($format === '') {
        $format = RATEB_RUNWARE_SFX_DEFAULT_FORMAT;
    }
    if (!in_array($format, rateb_runware_sfx_output_formats(), true)) {
        return ['ok' => false, 'code' => 'invalid_audio'];
    }

    $estimate = rateb_runware_sfx_estimate_usd($duration);
    $taskCeiling = isset($params['task_ceiling_usd'])
        ? (float) $params['task_ceiling_usd']
        : RATEB_RUNWARE_SFX_HARD_CEILING_USD;
    if ($estimate > $taskCeiling + 1e-9) {
        return ['ok' => false, 'code' => 'over_ceiling'];
    }

    return [
        'ok' => true,
        'code' => '',
        'prompt' => $prompt,
        'duration' => $duration,
        'format' => $format,
        'estimate_usd' => $estimate,
        'campaign_id' => $campaignId,
        'scene' => $scene,
    ];
}

/**
 * @param array<string,mixed> $error
 */
function rateb_runware_sfx_map_provider_error(array $error): string
{
    $code = strtolower((string) ($error['code'] ?? ''));
    $message = strtolower((string) ($error['message'] ?? ''));
    $parameter = strtolower((string) ($error['parameter'] ?? ''));
    $blob = $code . ' ' . $message . ' ' . $parameter;

    if (str_contains($blob, 'timeout')) {
        return 'timeout';
    }
    if (str_contains($blob, 'duration') || $parameter === 'duration') {
        return 'invalid_duration';
    }
    if (str_contains($blob, 'prompt') || $parameter === 'positiveprompt') {
        return 'invalid_prompt';
    }
    if (str_contains($code, 'auth') || str_contains($blob, 'unauthorized')) {
        return 'auth';
    }
    return 'provider';
}
