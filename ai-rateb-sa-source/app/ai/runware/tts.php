<?php
declare(strict_types=1);

/**
 * Runware TTS helpers for xai:tts@0.
 *
 * Docs:
 * - https://runware.ai/docs/models/xai-tts
 * - https://runware.ai/docs/models/xai-tts/schema.json
 *
 * Pricing: $0.000015 per character.
 * ar-SA is a supported language code. It does not guarantee Saudi dialect quality.
 * This file never calls RATEB voices or other TTS vendors.
 */

const RATEB_RUNWARE_TTS_AIR = 'xai:tts@0';
const RATEB_RUNWARE_TTS_USD_PER_CHAR = 0.000015;
const RATEB_RUNWARE_TTS_HARD_CEILING_USD = 0.10;
const RATEB_RUNWARE_TTS_DEFAULT_LANGUAGE = 'ar-SA';
/** Schema default from Runware docs. Campaign production must not treat this as a ranked advertising choice. */
const RATEB_RUNWARE_TTS_DEFAULT_VOICE = 'eve';
const RATEB_RUNWARE_TTS_DEFAULT_FORMAT = 'MP3';

/** @return list<string> */
function rateb_runware_tts_voices(): array
{
    return [
        'carina', 'zagan', 'helix', 'orion', 'luna', 'iris', 'altair', 'zenith',
        'perseus', 'helios', 'lux', 'kepler', 'rigel', 'cosmo', 'celeste', 'ursa',
        'sirius', 'lumen', 'castor', 'naksh', 'atlas', 'una', 'ara', 'eve', 'leo',
        'rex', 'sal',
    ];
}

/**
 * Documented xai:tts@0 voice IDs in schema order. No quality ranking and no gender claims.
 *
 * @return list<array{id:string,label:string}>
 */
function rateb_runware_tts_voice_catalog(): array
{
    $out = [];
    foreach (rateb_runware_tts_voices() as $id) {
        $out[] = ['id' => $id, 'label' => $id];
    }
    return $out;
}

function rateb_runware_tts_is_documented_voice(string $voice): bool
{
    return in_array(strtolower(trim($voice)), rateb_runware_tts_voices(), true);
}

/**
 * Optional campaign default from environment. Empty when unset or not a documented ID.
 * Does not fall back to the schema default `eve`.
 */
function rateb_runware_tts_configured_voice(): string
{
    $raw = getenv('RATEB_RUNWARE_TTS_VOICE');
    if (!is_string($raw)) {
        return '';
    }
    $voice = strtolower(trim($raw));
    return rateb_runware_tts_is_documented_voice($voice) ? $voice : '';
}

/** @return list<string> */
function rateb_runware_tts_languages(): array
{
    return [
        'en', 'ar-EG', 'ar-SA', 'ar-AE', 'bn', 'zh', 'fr', 'de', 'hi', 'id',
        'it', 'ja', 'ko', 'pt-BR', 'pt-PT', 'ru', 'es-MX', 'es-ES', 'tr', 'vi',
    ];
}

/** @return list<string> */
function rateb_runware_tts_output_formats(): array
{
    return ['MP3', 'WAV', 'FLAC', 'OGG'];
}

function rateb_runware_tts_char_count(string $text): int
{
    return mb_strlen($text);
}

function rateb_runware_tts_estimate_usd(string $text): float
{
    return round(rateb_runware_tts_char_count($text) * RATEB_RUNWARE_TTS_USD_PER_CHAR, 6);
}

function rateb_runware_tts_mime_for_format(string $format): string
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
function rateb_runware_tts_validate_audio_bytes(string $bytes, string $format = 'MP3'): array
{
    $format = strtoupper(trim($format));
    if (!in_array($format, rateb_runware_tts_output_formats(), true)) {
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
        'mime' => rateb_runware_tts_mime_for_format($format),
    ];
}

/**
 * @param array<string,mixed> $params
 * @return array{ok:bool,code:string,text?:string,voice?:string,language?:string,format?:string}
 */
function rateb_runware_tts_normalize_request(array $params): array
{
    $text = trim((string) ($params['text'] ?? $params['speech_text'] ?? ''));
    if ($text === '') {
        return ['ok' => false, 'code' => 'missing_text'];
    }

    $language = trim((string) ($params['language'] ?? RATEB_RUNWARE_TTS_DEFAULT_LANGUAGE));
    if ($language === '') {
        $language = RATEB_RUNWARE_TTS_DEFAULT_LANGUAGE;
    }
    if (!in_array($language, rateb_runware_tts_languages(), true)) {
        return ['ok' => false, 'code' => 'unsupported_language'];
    }

    $voice = strtolower(trim((string) ($params['voice'] ?? RATEB_RUNWARE_TTS_DEFAULT_VOICE)));
    if ($voice === '') {
        $voice = RATEB_RUNWARE_TTS_DEFAULT_VOICE;
    }
    if (!in_array($voice, rateb_runware_tts_voices(), true)) {
        return ['ok' => false, 'code' => 'invalid_voice'];
    }

    $format = strtoupper(trim((string) ($params['output_format'] ?? $params['outputFormat'] ?? RATEB_RUNWARE_TTS_DEFAULT_FORMAT)));
    if ($format === '') {
        $format = RATEB_RUNWARE_TTS_DEFAULT_FORMAT;
    }
    if (!in_array($format, rateb_runware_tts_output_formats(), true)) {
        return ['ok' => false, 'code' => 'invalid_audio'];
    }

    $estimate = rateb_runware_tts_estimate_usd($text);
    if ($estimate > RATEB_RUNWARE_TTS_HARD_CEILING_USD + 1e-9) {
        return ['ok' => false, 'code' => 'over_ceiling'];
    }

    return [
        'ok' => true,
        'code' => '',
        'text' => $text,
        'voice' => $voice,
        'language' => $language,
        'format' => $format,
        'estimate_usd' => $estimate,
    ];
}

/**
 * @param array<string,mixed> $error
 */
function rateb_runware_tts_map_provider_error(array $error): string
{
    $code = strtolower((string) ($error['code'] ?? ''));
    $message = strtolower((string) ($error['message'] ?? ''));
    $parameter = strtolower((string) ($error['parameter'] ?? ''));
    $blob = $code . ' ' . $message . ' ' . $parameter;

    if (str_contains($blob, 'timeout')) {
        return 'timeout';
    }
    if (str_contains($blob, 'language') || $parameter === 'speech.language') {
        return 'unsupported_language';
    }
    if (str_contains($blob, 'voice') || $parameter === 'speech.voice') {
        return 'invalid_voice';
    }
    if (str_contains($code, 'auth') || str_contains($blob, 'unauthorized')) {
        return 'auth';
    }
    return 'provider';
}
