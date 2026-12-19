<?php
declare(strict_types=1);

/**
 * Runware Music helpers for minimax:music@2.6.
 *
 * Docs:
 * - https://runware.ai/docs/models/minimax-music-2-6
 * - https://runware.ai/docs/models/minimax-music-2-6/schema.json
 *
 * Official AIR: minimax:music@2.6
 * Status: live
 * Pricing: $0.15 per audio clip
 * Schema has no duration field. Campaign beds are instrumental under voice-over.
 * This file never calls another music vendor.
 */

const RATEB_RUNWARE_MUSIC_AIR = 'minimax:music@2.6';
const RATEB_RUNWARE_MUSIC_USD_PER_CLIP = 0.15;
const RATEB_RUNWARE_MUSIC_HARD_CEILING_USD = 0.20;
const RATEB_RUNWARE_MUSIC_CAMPAIGN_CEILING_USD = 0.20;
const RATEB_RUNWARE_MUSIC_DEFAULT_FORMAT = 'MP3';
const RATEB_RUNWARE_MUSIC_PROMPT_MAX = 2000;
const RATEB_RUNWARE_MUSIC_PROMPT_MIN = 1;

/** @return list<string> */
function rateb_runware_music_output_formats(): array
{
    return ['MP3', 'WAV', 'FLAC', 'OGG'];
}

function rateb_runware_music_estimate_usd(): float
{
    return RATEB_RUNWARE_MUSIC_USD_PER_CLIP;
}

function rateb_runware_music_mime_for_format(string $format): string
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
function rateb_runware_music_validate_audio_bytes(string $bytes, string $format = 'MP3'): array
{
    $format = strtoupper(trim($format));
    if (!in_array($format, rateb_runware_music_output_formats(), true)) {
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
        'mime' => rateb_runware_music_mime_for_format($format),
    ];
}

/**
 * Build an instrumental campaign-bed prompt from an approved campaign brief.
 *
 * @param array<string,mixed> $brief
 * @param array<string,mixed> $campaign
 */
function rateb_runware_music_prompt_from_brief(array $brief, array $campaign = []): string
{
    $product = trim((string) ($brief['product'] ?? $campaign['product_name'] ?? $campaign['title'] ?? ''));
    $description = trim((string) ($brief['description'] ?? $campaign['description'] ?? ''));
    $audience = trim((string) ($brief['audience'] ?? ''));
    $objective = trim((string) ($brief['objective'] ?? ''));
    $parts = [
        'Instrumental advertising background music bed, no vocals, no lyrics, no speech.',
        'Soft cinematic underscore suitable under a clear Arabic voice-over.',
    ];
    if ($product !== '') {
        $parts[] = 'Product: ' . $product . '.';
    }
    if ($objective !== '') {
        $parts[] = 'Campaign objective: ' . $objective . '.';
    }
    if ($audience !== '') {
        $parts[] = 'Audience: ' . $audience . '.';
    }
    if ($description !== '') {
        $parts[] = 'Brief: ' . $description . '.';
    }
    $prompt = trim(preg_replace('/\s+/u', ' ', implode(' ', $parts)) ?? '');
    return mb_substr($prompt, 0, RATEB_RUNWARE_MUSIC_PROMPT_MAX);
}

/**
 * @param array<string,mixed> $params
 * @return array{ok:bool,code:string,prompt?:string,format?:string,estimate_usd?:float,instrumental?:bool,lyrics?:string,lyrics_optimizer?:bool}
 */
function rateb_runware_music_normalize_request(array $params): array
{
    $prompt = trim((string) ($params['prompt'] ?? $params['positivePrompt'] ?? ''));
    if ($prompt === '') {
        return ['ok' => false, 'code' => 'missing_prompt'];
    }
    $len = mb_strlen($prompt);
    if ($len < RATEB_RUNWARE_MUSIC_PROMPT_MIN || $len > RATEB_RUNWARE_MUSIC_PROMPT_MAX) {
        return ['ok' => false, 'code' => 'invalid_prompt'];
    }

    $format = strtoupper(trim((string) ($params['output_format'] ?? $params['outputFormat'] ?? RATEB_RUNWARE_MUSIC_DEFAULT_FORMAT)));
    if ($format === '') {
        $format = RATEB_RUNWARE_MUSIC_DEFAULT_FORMAT;
    }
    if (!in_array($format, rateb_runware_music_output_formats(), true)) {
        return ['ok' => false, 'code' => 'invalid_audio'];
    }

    $instrumental = array_key_exists('instrumental', $params)
        ? (bool) $params['instrumental']
        : true;
    $lyrics = trim((string) ($params['lyrics'] ?? ''));
    $lyricsOptimizer = !empty($params['lyricsOptimizer']) || !empty($params['lyrics_optimizer']);
    if ($instrumental && $lyrics !== '') {
        return ['ok' => false, 'code' => 'invalid_music_settings'];
    }
    if ($instrumental && $lyricsOptimizer) {
        return ['ok' => false, 'code' => 'invalid_music_settings'];
    }
    if (!$instrumental && $lyrics === '' && !$lyricsOptimizer) {
        return ['ok' => false, 'code' => 'missing_lyrics'];
    }
    if ($lyrics !== '' && (mb_strlen($lyrics) < 1 || mb_strlen($lyrics) > 3500)) {
        return ['ok' => false, 'code' => 'invalid_lyrics'];
    }

    $estimate = rateb_runware_music_estimate_usd();
    $taskCeiling = isset($params['task_ceiling_usd'])
        ? (float) $params['task_ceiling_usd']
        : RATEB_RUNWARE_MUSIC_HARD_CEILING_USD;
    $campaignCeiling = isset($params['campaign_ceiling_usd'])
        ? (float) $params['campaign_ceiling_usd']
        : RATEB_RUNWARE_MUSIC_CAMPAIGN_CEILING_USD;
    if ($estimate > $taskCeiling + 1e-9 || $estimate > $campaignCeiling + 1e-9) {
        return ['ok' => false, 'code' => 'over_ceiling'];
    }

    return [
        'ok' => true,
        'code' => '',
        'prompt' => $prompt,
        'format' => $format,
        'estimate_usd' => $estimate,
        'instrumental' => $instrumental,
        'lyrics' => $lyrics,
        'lyrics_optimizer' => $lyricsOptimizer,
    ];
}

/**
 * @param array<string,mixed> $error
 */
function rateb_runware_music_map_provider_error(array $error): string
{
    $code = strtolower((string) ($error['code'] ?? ''));
    $message = strtolower((string) ($error['message'] ?? ''));
    $parameter = strtolower((string) ($error['parameter'] ?? ''));
    $blob = $code . ' ' . $message . ' ' . $parameter;

    if (str_contains($blob, 'timeout')) {
        return 'timeout';
    }
    if (str_contains($blob, 'prompt') || $parameter === 'positiveprompt') {
        return 'invalid_prompt';
    }
    if (str_contains($code, 'auth') || str_contains($blob, 'unauthorized')) {
        return 'auth';
    }
    return 'provider';
}
