<?php
declare(strict_types=1);

/**
 * Campaign Music/SFX production prepare + FFmpeg mix plan.
 *
 * Audio hierarchy:
 * 1. Arabic voice-over stays clear and dominant.
 * 2. Background music sits underneath with automatic ducking.
 * 3. SFX appear only at assigned storyboard cues.
 * 4. Mix is limited to prevent clipping and excessive loudness.
 *
 * Flags default OFF. When OFF, compose keeps the local FFmpeg beds.
 * When ON, required generated tracks must be present or composition fails closed.
 * Phase 2.2 TTS protections are not modified here.
 */

require_once __DIR__ . '/campaign-music.php';
require_once __DIR__ . '/campaign-sfx.php';

const RATEB_CAMPAIGN_AUDIO_CEILING_USD = 0.70;

function rateb_campaign_audio_music_required(): bool
{
    return rateb_campaign_music_enabled() || !empty($GLOBALS['RATEB_CAMPAIGN_MUSIC_FORCE']);
}

function rateb_campaign_audio_sfx_required(): bool
{
    return rateb_campaign_sfx_enabled() || !empty($GLOBALS['RATEB_CAMPAIGN_SFX_FORCE']);
}

/**
 * @param list<array<string,mixed>> $scenes
 * @return array{ok:bool,code:string,scenes:list<array<string,mixed>>,music?:array<string,mixed>,sfx?:array<string,mixed>}
 */
function rateb_campaign_audio_prepare_production(?PDO $pdo, array $campaign, array $scenes): array
{
    $brief = [];
    if (function_exists('rateb_campaign_music_load_brief')) {
        $brief = rateb_campaign_music_load_brief($pdo, $campaign);
    }
    $scenes = rateb_campaign_sfx_apply_explicit_cues($scenes, $campaign, $brief);

    $estimate = 0.0;
    if (rateb_campaign_audio_music_required()) {
        $estimate += rateb_runware_music_estimate_usd();
    }
    if (rateb_campaign_audio_sfx_required()) {
        foreach (rateb_campaign_sfx_cues_from_scenes($scenes) as $cue) {
            $estimate += rateb_runware_sfx_estimate_usd((float) $cue['duration']);
        }
    }
    if ($estimate > RATEB_CAMPAIGN_AUDIO_CEILING_USD + 1e-9) {
        return ['ok' => false, 'code' => 'over_ceiling', 'scenes' => $scenes];
    }

    $music = ['ok' => true, 'code' => '', 'media_id' => 0, 'skipped' => true];
    if (rateb_campaign_audio_music_required()) {
        $music = rateb_campaign_music_ensure($pdo, $campaign);
        if (empty($music['ok'])) {
            return [
                'ok' => false,
                'code' => (string) ($music['code'] ?? 'music_failed'),
                'scenes' => $scenes,
                'music' => $music,
            ];
        }
    }

    $sfx = ['ok' => true, 'code' => '', 'scenes' => $scenes, 'skipped' => true];
    if (rateb_campaign_audio_sfx_required()) {
        $sfx = rateb_campaign_sfx_ensure($pdo, $campaign, $scenes, $brief);
        if (empty($sfx['ok'])) {
            return [
                'ok' => false,
                'code' => (string) ($sfx['code'] ?? 'sfx_failed'),
                'scenes' => $scenes,
                'music' => $music,
                'sfx' => $sfx,
            ];
        }
        $scenes = is_array($sfx['scenes'] ?? null) ? $sfx['scenes'] : $scenes;
    }

    return [
        'ok' => true,
        'code' => '',
        'scenes' => $scenes,
        'music' => $music,
        'sfx' => $sfx,
    ];
}

function rateb_campaign_audio_bind_job(int $campaignId, int $jobId): void
{
    if (rateb_campaign_audio_music_required()) {
        rateb_campaign_music_bind_job($campaignId, $jobId);
    }
    if (rateb_campaign_audio_sfx_required()) {
        rateb_campaign_sfx_bind_job($campaignId, $jobId);
    }
}

/**
 * Resolve compose tracks. Never silently drops a required generated track.
 *
 * @param list<array<string,mixed>> $scenes
 * @return array{ok:bool,code:string,music_path:string,sfx_tracks:list<array<string,mixed>>,music_required:bool,sfx_required:bool,local_beds:bool}
 */
function rateb_campaign_audio_tracks_for_compose(?PDO $pdo, array $campaign, array $scenes): array
{
    $musicRequired = rateb_campaign_audio_music_required();
    $sfxRequired = rateb_campaign_audio_sfx_required();
    $musicPath = '';
    $sfxTracks = [];

    if ($musicRequired) {
        $music = rateb_campaign_music_audio_for_compose($pdo, $campaign);
        if (!is_array($music)) {
            return [
                'ok' => false,
                'code' => 'missing_music',
                'music_path' => '',
                'sfx_tracks' => [],
                'music_required' => true,
                'sfx_required' => $sfxRequired,
                'local_beds' => false,
            ];
        }
        $musicPath = (string) ($music['path'] ?? '');
        if ($musicPath === '' || !is_file($musicPath)) {
            return [
                'ok' => false,
                'code' => 'missing_music',
                'music_path' => '',
                'sfx_tracks' => [],
                'music_required' => true,
                'sfx_required' => $sfxRequired,
                'local_beds' => false,
            ];
        }
    }

    if ($sfxRequired) {
        $resolved = rateb_campaign_sfx_audio_for_compose($pdo, $campaign, $scenes);
        if ($resolved === null) {
            return [
                'ok' => false,
                'code' => 'missing_sfx',
                'music_path' => $musicPath,
                'sfx_tracks' => [],
                'music_required' => $musicRequired,
                'sfx_required' => true,
                'local_beds' => false,
            ];
        }
        $sfxTracks = $resolved;
        foreach ($sfxTracks as $track) {
            $path = (string) ($track['path'] ?? '');
            if ($path === '' || !is_file($path)) {
                return [
                    'ok' => false,
                    'code' => 'missing_sfx',
                    'music_path' => $musicPath,
                    'sfx_tracks' => [],
                    'music_required' => $musicRequired,
                    'sfx_required' => true,
                    'local_beds' => false,
                ];
            }
        }
    }

    $useLocal = !$musicRequired || !$sfxRequired;
    if ($useLocal && function_exists('rateb_video_audio_bed_paths')) {
        $beds = rateb_video_audio_bed_paths();
        if (!$musicRequired) {
            $musicPath = (string) ($beds['music'] ?? '');
        }
        if (!$sfxRequired) {
            $localSfx = (string) ($beds['sfx'] ?? '');
            if ($localSfx !== '' && is_file($localSfx)) {
                $sfxTracks[] = [
                    'scene' => 0,
                    'path' => $localSfx,
                    'start_seconds' => 0.0,
                    'loop' => true,
                    'local_ffmpeg_bed' => true,
                ];
            }
        }
    }

    return [
        'ok' => true,
        'code' => '',
        'music_path' => $musicPath !== '' && is_file($musicPath) ? $musicPath : '',
        'sfx_tracks' => $sfxTracks,
        'music_required' => $musicRequired,
        'sfx_required' => $sfxRequired,
        'local_beds' => $useLocal,
    ];
}

/**
 * Build the FFmpeg audio mix graph.
 *
 * @param array<string,mixed> $plan
 * @return array{ok:bool,code:string,inputs:list<string>,filter:string,map:string}
 */
function rateb_campaign_audio_build_mix_filter(array $plan): array
{
    $voPath = (string) ($plan['vo_path'] ?? '');
    $totalSeconds = (float) ($plan['total_seconds'] ?? 0);
    if ($voPath === '' || $totalSeconds <= 0) {
        return ['ok' => false, 'code' => 'missing_tts', 'inputs' => [], 'filter' => '', 'map' => ''];
    }
    if (!empty($plan['music_required']) && ((string) ($plan['music_path'] ?? '') === '')) {
        return ['ok' => false, 'code' => 'missing_music', 'inputs' => [], 'filter' => '', 'map' => ''];
    }
    if (!empty($plan['sfx_required'])) {
        $requiredCues = (int) ($plan['required_sfx_count'] ?? 0);
        $have = 0;
        foreach (is_array($plan['sfx_tracks'] ?? null) ? $plan['sfx_tracks'] : [] as $track) {
            if (empty($track['local_ffmpeg_bed'])) {
                $have++;
            }
        }
        if ($requiredCues > 0 && $have < $requiredCues) {
            return ['ok' => false, 'code' => 'missing_sfx', 'inputs' => [], 'filter' => '', 'map' => ''];
        }
    }

    $inputs = [$voPath];
    $next = 2;
    $mixParts = [];
    $pad = !empty($plan['pad_vo']);
    $musicPath = (string) ($plan['music_path'] ?? '');
    $hasMusic = $musicPath !== '';
    if ($hasMusic) {
        $voChain = $pad
            ? '[1:a]apad=whole_dur=' . $totalSeconds . ',volume=1.0,asplit=2[vo][sc]'
            : '[1:a]volume=1.0,asplit=2[vo][sc]';
    } else {
        $voChain = $pad
            ? '[1:a]apad=whole_dur=' . $totalSeconds . ',volume=1.0[vo]'
            : '[1:a]volume=1.0[vo]';
    }
    $mixParts[] = $voChain;
    $labels = ['[vo]'];
    if ($hasMusic) {
        $inputs[] = $musicPath;
        $fadeOutAt = max(0.5, $totalSeconds - 0.6);
        $mixParts[] = '[' . $next . ':a]atrim=0:' . $totalSeconds . ',asetpts=PTS-STARTPTS,volume=0.22,afade=t=in:st=0:d=0.4,afade=t=out:st=' . $fadeOutAt . ':d=0.5[mraw]';
        $mixParts[] = '[mraw][sc]sidechaincompress=threshold=0.05:ratio=8:attack=20:release=280:makeup=1[m]';
        $labels[] = '[m]';
        $next++;
    }

    $sfxTracks = is_array($plan['sfx_tracks'] ?? null) ? $plan['sfx_tracks'] : [];
    $sfxIndex = 0;
    foreach ($sfxTracks as $track) {
        if (!is_array($track)) {
            continue;
        }
        $path = (string) ($track['path'] ?? '');
        if ($path === '') {
            continue;
        }
        $inputs[] = $path;
        $delayMs = (int) max(0, round(((float) ($track['start_seconds'] ?? 0)) * 1000));
        $label = 's' . $sfxIndex;
        $chain = '[' . $next . ':a]volume=0.16,afade=t=in:st=0:d=0.05';
        if ($delayMs > 0) {
            $chain .= ',adelay=' . $delayMs . '|' . $delayMs;
        }
        $chain .= '[' . $label . ']';
        $mixParts[] = $chain;
        $labels[] = '[' . $label . ']';
        $next++;
        $sfxIndex++;
    }

    $n = count($labels);
    $mixParts[] = implode('', $labels) . 'amix=inputs=' . $n . ':duration=first:dropout_transition=0:normalize=0,alimiter=limit=0.89:level=disabled[a]';

    return [
        'ok' => true,
        'code' => '',
        'inputs' => $inputs,
        'filter' => implode(';', $mixParts),
        'map' => '[a]',
        'has_music' => $hasMusic,
        'sfx_count' => $sfxIndex,
        'ducking' => $hasMusic,
    ];
}

/**
 * Verify the composed MP4 still contains audio after Music/SFX mixing.
 *
 * @return array{ok:bool,code:string,has_audio:bool,duration_seconds:float}
 */
function rateb_campaign_audio_verify_final(string $path, float $expectedVoSeconds, float $videoSeconds): array
{
    if (!function_exists('rateb_video_verify_composed_tts_audio')) {
        return ['ok' => false, 'code' => 'missing_tts', 'has_audio' => false, 'duration_seconds' => 0.0];
    }
    $verified = rateb_video_verify_composed_tts_audio($path, $expectedVoSeconds, $videoSeconds);
    if (empty($verified['ok'])) {
        return $verified;
    }
    if (empty($verified['has_audio'])) {
        return ['ok' => false, 'code' => 'missing_audio', 'has_audio' => false, 'duration_seconds' => (float) ($verified['duration_seconds'] ?? 0)];
    }
    return $verified;
}
