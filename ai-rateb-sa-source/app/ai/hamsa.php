<?php
declare(strict_types=1);

/**
 * Hamsa (tryhamsa.com) Saudi advertising voices for RATEB AI.
 * Prefer v3 realtime TTS with emotion (excited/happy) — never fake energy via atempo.
 */

function rateb_hamsa_configured(): bool
{
    return rateb_hamsa_api_key() !== '';
}

function rateb_hamsa_api_key(): string
{
    if (!function_exists('rateb_voice_env')) {
        require_once __DIR__ . '/voice-env.php';
    }
    foreach (['HAMSA_API_KEY', 'RATEB_HAMSA_API_KEY', 'TRYHAMSA_API_KEY'] as $key) {
        $value = trim((string) rateb_voice_env($key));
        if ($value !== '') {
            return $value;
        }
    }

    return '';
}

/**
 * @return list<array<string,mixed>>
 */
function rateb_hamsa_saudi_ad_voices(): array
{
    $arabic = function_exists('ui_language') && ui_language() === 'ar';
    $ready = rateb_hamsa_configured();

    return [
        [
            'id' => 'hamsa_ksa_nouf',
            'provider_voice_id' => '2b0f0a09-6eb0-4219-862b-f89e664bcf83',
            'speaker' => 'Nouf',
            'name' => $arabic ? 'نوف — إعلان سعودي (همسة)' : 'Nouf — Saudi advertising (Hamsa)',
            'status' => $ready ? 'ready' : 'setup',
            'dialect' => 'saudi-najdi',
            'gender' => 'female',
            'age' => null,
            'use_case' => 'advertising',
            'preview_url' => null,
            'sharing_status' => 'public',
            'liked_by_count' => null,
            'description' => $arabic
                ? 'الصوت النسائي المعتمد للإعلانات السعودية — Hamsa Nouf'
                : 'Approved female Saudi advertising voice — Hamsa Nouf',
            'preview_text' => null,
            'continuation_status' => null,
            'created_at' => null,
            'provider' => 'hamsa',
            'dialect_code' => 'ksa',
        ],
        [
            'id' => 'hamsa_ksa_seraj',
            'provider_voice_id' => 'a650c2b8-ae17-4863-8361-258c44ea2aa1',
            'speaker' => 'Seraj',
            'name' => $arabic ? 'سراج — إعلان سعودي (همسة)' : 'Seraj — Saudi advertising (Hamsa)',
            'status' => $ready ? 'ready' : 'setup',
            'dialect' => 'saudi-najdi',
            'gender' => 'male',
            'age' => null,
            'use_case' => 'advertising',
            'preview_url' => null,
            'sharing_status' => 'public',
            'liked_by_count' => null,
            'description' => $arabic
                ? 'الصوت الرجالي المعتمد للإعلانات السعودية — Hamsa Seraj (حماسي)'
                : 'Approved male Saudi advertising voice — Hamsa Seraj (enthusiastic)',
            'preview_text' => null,
            'continuation_status' => null,
            'created_at' => null,
            'provider' => 'hamsa',
            'dialect_code' => 'ksa',
        ],
    ];
}

function rateb_hamsa_find(string $id): ?array
{
    foreach (rateb_hamsa_saudi_ad_voices() as $voice) {
        if ((string) ($voice['id'] ?? '') === $id) {
            return $voice;
        }
    }

    return null;
}

function rateb_hamsa_approved_for_gender(string $gender): ?array
{
    $gender = strtolower(trim($gender));
    if ($gender === 'm') {
        $gender = 'male';
    } elseif ($gender === 'f') {
        $gender = 'female';
    }
    foreach (rateb_hamsa_saudi_ad_voices() as $voice) {
        if (strtolower((string) ($voice['gender'] ?? '')) === $gender) {
            return $voice;
        }
    }

    return null;
}

/**
 * Map RATEB UI tone → Hamsa v3 emotion (delivery style, not playback speed).
 */
function rateb_hamsa_emotion_for_tone(string $tone): string
{
    return match ($tone) {
        'enthusiastic' => 'excited',
        'soft' => 'calm',
        default => 'happy',
    };
}

/**
 * @param array{emotion?:string,dialect?:string,speaker?:string,casual?:bool} $options
 * @return array{ok:bool,bytes:string,mime:string,error:string,voice_id:string,cost:mixed,api?:string,emotion?:string}
 */
function rateb_hamsa_speech(string $text, string $providerVoiceId, array $options = []): array
{
    $empty = ['ok' => false, 'bytes' => '', 'mime' => '', 'error' => 'provider', 'voice_id' => '', 'cost' => null];
    $key = rateb_hamsa_api_key();
    if ($key === '') {
        return $empty + ['error' => 'not_configured'];
    }
    $providerVoiceId = trim($providerVoiceId);
    if ($providerVoiceId === '' || preg_match('/^[0-9a-f-]{36}$/i', $providerVoiceId) !== 1) {
        return $empty + ['error' => 'invalid_voice'];
    }
    $text = trim($text);
    if ($text === '') {
        return $empty + ['error' => 'empty'];
    }

    $emotion = strtolower(trim((string) ($options['emotion'] ?? 'excited')));
    $allowed = ['neutral', 'happy', 'excited', 'calm', 'sympathetic', 'sad', 'frustrated', 'angry', 'surprised', 'hesitant', 'tired', 'whispering'];
    if (!in_array($emotion, $allowed, true)) {
        $emotion = 'excited';
    }
    $dialect = strtolower(trim((string) ($options['dialect'] ?? 'ksa')));
    if ($dialect === '') {
        $dialect = 'ksa';
    }
    $speaker = trim((string) ($options['speaker'] ?? ''));
    if ($speaker === '') {
        $speaker = $providerVoiceId;
    }

    // v3 realtime: native emotion/style (حماسي = excited) without time-stretching.
    $v3 = rateb_hamsa_speech_v3($key, $text, $speaker, $dialect, $emotion, !empty($options['casual']));
    if ($v3['ok']) {
        return $v3 + ['voice_id' => $providerVoiceId, 'api' => 'v3', 'emotion' => $emotion];
    }

    // Fallback: legacy job API (no emotion field).
    $v1 = rateb_hamsa_speech_v1_job($key, $text, $providerVoiceId);
    if ($v1['ok']) {
        return $v1 + ['api' => 'v1', 'emotion' => ''];
    }

    return $empty + ['error' => (string) ($v3['error'] !== 'provider' ? $v3['error'] : ($v1['error'] ?? 'provider'))];
}

/**
 * @return array{ok:bool,bytes:string,mime:string,error:string,cost:mixed}
 */
function rateb_hamsa_speech_v3(string $key, string $text, string $speaker, string $dialect, string $emotion, bool $casual): array
{
    $empty = ['ok' => false, 'bytes' => '', 'mime' => '', 'error' => 'provider', 'cost' => null];
    $payload = json_encode([
        'text' => $text,
        'speaker' => $speaker,
        'dialect' => $dialect,
        'languageId' => 'ar',
        'emotion' => $emotion,
        'casual' => $casual,
        'autoEmotion' => false,
        'mapFillers' => false,
    ], JSON_UNESCAPED_UNICODE);
    if ($payload === false) {
        return $empty + ['error' => 'encode'];
    }

    $ch = curl_init('https://api.tryhamsa.com/v3/realtime/tts');
    if ($ch === false) {
        return $empty + ['error' => 'curl'];
    }
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Token ' . $key,
            'Content-Type: application/json; charset=utf-8',
            'Accept: audio/wav, application/json',
        ],
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_TIMEOUT => 90,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    $body = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ctype = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    if (!is_string($body) || $http < 200 || $http >= 300) {
        $err = 'provider';
        if ($http === 401 || $http === 403) {
            $err = 'unauthorized';
        } elseif ($http === 402) {
            $err = 'quota';
        } elseif ($http === 404) {
            $err = 'voice_not_found';
        }

        return $empty + ['error' => $err];
    }

    // Direct WAV body.
    if (strncmp($body, 'RIFF', 4) === 0 && strlen($body) > 100) {
        return ['ok' => true, 'bytes' => $body, 'mime' => 'audio/wav', 'error' => '', 'cost' => null];
    }
    // JSON wrapper with media URL / base64.
    $json = json_decode($body, true);
    if (!is_array($json)) {
        return $empty + ['error' => 'bad_audio'];
    }
    if (isset($json['audio']) && is_string($json['audio']) && $json['audio'] !== '') {
        $decoded = base64_decode($json['audio'], true);
        if (is_string($decoded) && strncmp($decoded, 'RIFF', 4) === 0) {
            return ['ok' => true, 'bytes' => $decoded, 'mime' => 'audio/wav', 'error' => '', 'cost' => $json['totalCost'] ?? null];
        }
    }
    $media = (string) ($json['mediaUrl'] ?? $json['url'] ?? '');
    if ($media !== '' && str_starts_with($media, 'https://')) {
        $audioCh = curl_init($media);
        if ($audioCh === false) {
            return $empty + ['error' => 'download'];
        }
        curl_setopt_array($audioCh, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 60,
        ]);
        $bytes = curl_exec($audioCh);
        $audioHttp = (int) curl_getinfo($audioCh, CURLINFO_HTTP_CODE);
        curl_close($audioCh);
        if (is_string($bytes) && $audioHttp >= 200 && $audioHttp < 300 && strncmp($bytes, 'RIFF', 4) === 0) {
            return ['ok' => true, 'bytes' => $bytes, 'mime' => 'audio/wav', 'error' => '', 'cost' => $json['totalCost'] ?? null];
        }
    }

    return $empty + ['error' => 'bad_audio'];
}

/**
 * Legacy job API (v1) — no emotion field.
 *
 * @return array{ok:bool,bytes:string,mime:string,error:string,voice_id:string,cost:mixed}
 */
function rateb_hamsa_speech_v1_job(string $key, string $text, string $providerVoiceId): array
{
    $empty = ['ok' => false, 'bytes' => '', 'mime' => '', 'error' => 'provider', 'voice_id' => '', 'cost' => null];
    $payload = json_encode([
        'voiceId' => $providerVoiceId,
        'text' => $text,
    ], JSON_UNESCAPED_UNICODE);
    if ($payload === false) {
        return $empty + ['error' => 'encode'];
    }

    $ch = curl_init('https://api.tryhamsa.com/v1/jobs/text-to-speech');
    if ($ch === false) {
        return $empty + ['error' => 'curl'];
    }
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Token ' . $key,
            'Content-Type: application/json; charset=utf-8',
            'Accept: application/json',
        ],
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_TIMEOUT => 90,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    $body = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (!is_string($body) || $http < 200 || $http >= 300) {
        $err = 'provider';
        if ($http === 401 || $http === 403) {
            $err = 'unauthorized';
        } elseif ($http === 402) {
            $err = 'quota';
        }

        return $empty + ['error' => $err];
    }

    $json = json_decode($body, true);
    if (!is_array($json) || empty($json['success'])) {
        return $empty + ['error' => 'provider'];
    }
    $data = is_array($json['data'] ?? null) ? $json['data'] : [];
    $returnedVoice = (string) ($data['ttsVoiceId'] ?? '');
    if ($returnedVoice !== '' && strcasecmp($returnedVoice, $providerVoiceId) !== 0) {
        return $empty + ['error' => 'voice_mismatch', 'voice_id' => $returnedVoice];
    }
    $media = (string) ($data['mediaUrl'] ?? '');
    if ($media === '' && is_array($data['jobResponse'] ?? null)) {
        $media = (string) ($data['jobResponse']['ttsMediaFile'] ?? '');
    }
    if ($media === '') {
        return $empty + ['error' => 'no_media'];
    }

    $audioCh = curl_init($media);
    if ($audioCh === false) {
        return $empty + ['error' => 'download'];
    }
    curl_setopt_array($audioCh, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    $bytes = curl_exec($audioCh);
    $audioHttp = (int) curl_getinfo($audioCh, CURLINFO_HTTP_CODE);
    curl_close($audioCh);
    if (!is_string($bytes) || $audioHttp < 200 || $audioHttp >= 300 || strlen($bytes) < 100) {
        return $empty + ['error' => 'download'];
    }

    $mime = 'audio/wav';
    if (strncmp($bytes, 'ID3', 3) === 0 || (strlen($bytes) > 1 && $bytes[0] === "\xFF" && (ord($bytes[1]) & 0xE0) === 0xE0)) {
        $mime = 'audio/mpeg';
    } elseif (strncmp($bytes, 'RIFF', 4) !== 0) {
        return $empty + ['error' => 'bad_audio'];
    }

    return [
        'ok' => true,
        'bytes' => $bytes,
        'mime' => $mime,
        'error' => '',
        'voice_id' => $providerVoiceId,
        'cost' => $data['totalCost'] ?? null,
    ];
}
