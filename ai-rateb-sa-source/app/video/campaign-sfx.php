<?php
declare(strict_types=1);

/**
 * Campaign production wiring for Runware SFX (mirelo:1@1).
 *
 * - Effects are generated only from explicit storyboard scene cues.
 * - Every effect is bound to campaign_id + scene.
 * - Audio is generated only through rateb_runware_customer_sfx().
 * - Uncertain tasks recover with documented getResponse; they are never redispatched.
 * - Flags stay default-off. This file does not enable generation or spend.
 * - Provider cost is recorded separately from customer points.
 */

require_once __DIR__ . '/../ai/runware/customer.php';
require_once __DIR__ . '/../ai/runware/sfx.php';
require_once __DIR__ . '/../media/library.php';

function rateb_campaign_sfx_enabled(): bool
{
    return function_exists('rateb_runware_gateway_modality_enabled')
        && rateb_runware_gateway_modality_enabled('sfx');
}

function rateb_campaign_sfx_dir(int $campaignId): string
{
    $root = defined('MEDIA_ROOT') ? (string) MEDIA_ROOT : '';
    return rtrim($root, "/\\") . DIRECTORY_SEPARATOR . $campaignId;
}

function rateb_campaign_sfx_sidecar_path(int $campaignId): string
{
    return rateb_campaign_sfx_dir($campaignId) . DIRECTORY_SEPARATOR . 'runware-sfx.json';
}

function rateb_campaign_sfx_audio_cache_path(int $campaignId, int $scene): string
{
    return rateb_campaign_sfx_dir($campaignId) . DIRECTORY_SEPARATOR . 'runware-sfx-' . $scene . '.audio';
}

function rateb_campaign_sfx_ensure_dir(int $campaignId): bool
{
    $dir = rateb_campaign_sfx_dir($campaignId);
    if ($dir === '' || $campaignId < 1) {
        return false;
    }
    return is_dir($dir) || (@mkdir($dir, 0700, true) || is_dir($dir));
}

function rateb_campaign_sfx_lock_path(int $campaignId): string
{
    return rateb_campaign_sfx_dir($campaignId) . DIRECTORY_SEPARATOR . 'runware-sfx.lock';
}

/**
 * @return mixed
 */
function rateb_campaign_sfx_with_lock(int $campaignId, callable $fn)
{
    if ($campaignId < 1 || !rateb_campaign_sfx_ensure_dir($campaignId)) {
        return ['ok' => false, 'code' => 'storage', 'scenes' => []];
    }
    $fh = @fopen(rateb_campaign_sfx_lock_path($campaignId), 'c');
    if ($fh === false) {
        return ['ok' => false, 'code' => 'storage', 'scenes' => []];
    }
    if (!flock($fh, LOCK_EX)) {
        fclose($fh);
        return ['ok' => false, 'code' => 'storage', 'scenes' => []];
    }
    try {
        return $fn();
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/** @return array<string,mixed> */
function rateb_campaign_sfx_load_sidecar(int $campaignId): array
{
    $path = rateb_campaign_sfx_sidecar_path($campaignId);
    if (!is_file($path)) {
        return [];
    }
    $raw = file_get_contents($path);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($decoded) ? $decoded : [];
}

/** @param array<string,mixed> $meta */
function rateb_campaign_sfx_save_sidecar(int $campaignId, array $meta): bool
{
    if (!rateb_campaign_sfx_ensure_dir($campaignId)) {
        return false;
    }
    $meta['campaign_id'] = $campaignId;
    $meta['updated_at'] = gmdate('c');
    $json = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        return false;
    }
    return file_put_contents(rateb_campaign_sfx_sidecar_path($campaignId), $json, LOCK_EX) !== false;
}

/**
 * Sanitize an optional scene cue. Empty is valid. Non-empty must match Mirelo prompt limits.
 *
 * @return array{ok:bool,code:string,cue:string}
 */
function rateb_campaign_sfx_sanitize_cue(mixed $raw): array
{
    if ($raw === null) {
        return ['ok' => true, 'code' => '', 'cue' => ''];
    }
    if (!is_string($raw) && !is_numeric($raw)) {
        return ['ok' => false, 'code' => 'invalid_sfx_cue', 'cue' => ''];
    }
    $cue = trim((string) $raw);
    $cue = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $cue) ?? '';
    $cue = trim($cue);
    if ($cue === '') {
        return ['ok' => true, 'code' => '', 'cue' => ''];
    }
    $len = mb_strlen($cue);
    if ($len < RATEB_RUNWARE_SFX_PROMPT_MIN || $len > RATEB_RUNWARE_SFX_PROMPT_MAX) {
        return ['ok' => false, 'code' => 'invalid_sfx_cue', 'cue' => ''];
    }
    return ['ok' => true, 'code' => '', 'cue' => $cue];
}

/**
 * Parse optional per-scene cues from the campaign produce request.
 *
 * @return array{ok:bool,code:string,cues:array<int,string>}
 */
function rateb_campaign_sfx_parse_request_cues(mixed $raw, int $maxScenes = 3): array
{
    if ($raw === null || $raw === '' || $raw === []) {
        return ['ok' => true, 'code' => '', 'cues' => []];
    }
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        $raw = is_array($decoded) ? $decoded : null;
    }
    if (!is_array($raw)) {
        return ['ok' => false, 'code' => 'invalid_sfx_cue', 'cues' => []];
    }
    $cues = [];
    $maxScenes = max(1, $maxScenes);
    foreach ($raw as $sceneKey => $value) {
        $sceneNo = (int) $sceneKey;
        $sanitized = rateb_campaign_sfx_sanitize_cue($value);
        if (empty($sanitized['ok'])) {
            return ['ok' => false, 'code' => 'invalid_sfx_cue', 'cues' => []];
        }
        if ($sceneNo < 1) {
            return ['ok' => false, 'code' => 'invalid_sfx_cue', 'cues' => []];
        }
        // Hidden duration fields may still POST empty extra scenes. Ignore those.
        // A filled cue beyond the storyboard scene count is rejected.
        if ($sceneNo > $maxScenes) {
            if ($sanitized['cue'] === '') {
                continue;
            }
            return ['ok' => false, 'code' => 'invalid_sfx_cue', 'cues' => []];
        }
        if ($sanitized['cue'] !== '') {
            $cues[$sceneNo] = $sanitized['cue'];
        }
    }
    return ['ok' => true, 'code' => '', 'cues' => $cues];
}

function rateb_campaign_sfx_cue_hash(int $campaignId, int $sceneNo, string $cue, float $duration): string
{
    return hash('sha256', $campaignId . "\n" . $sceneNo . "\n" . $cue . "\n" . $duration);
}

function rateb_campaign_sfx_new_uuid(): string
{
    if (function_exists('rateb_runware_ledger_new_task_uuid')) {
        return rateb_runware_ledger_new_task_uuid();
    }
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
        . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
}

/**
 * Attach explicit campaign/brief cues onto scenes. Never invents cues from visuals.
 *
 * @param list<array<string,mixed>> $scenes
 * @param array<string,mixed> $campaign
 * @return list<array<string,mixed>>
 */
function rateb_campaign_sfx_apply_explicit_cues(array $scenes, array $campaign, array $brief = []): array
{
    $cues = [];
    foreach ([$campaign['sfx_cues'] ?? null, $brief['sfx_cues'] ?? null] as $source) {
        if (is_string($source) && $source !== '') {
            $decoded = json_decode($source, true);
            $source = is_array($decoded) ? $decoded : null;
        }
        if (is_array($source)) {
            $cues = $source;
            break;
        }
    }
    foreach ($scenes as $i => $scene) {
        if (!is_array($scene)) {
            continue;
        }
        if (array_key_exists('sfx_cue', $scene)) {
            $existing = rateb_campaign_sfx_sanitize_cue($scene['sfx_cue']);
            if (!empty($existing['ok']) && $existing['cue'] !== '') {
                $scenes[$i]['sfx_cue'] = $existing['cue'];
                continue;
            }
            unset($scenes[$i]['sfx_cue']);
        }
        $sceneNo = (int) ($scene['scene'] ?? ($i + 1));
        $cue = '';
        if (isset($cues[$sceneNo]) && (is_string($cues[$sceneNo]) || is_numeric($cues[$sceneNo]))) {
            $cue = $cues[$sceneNo];
        } elseif (isset($cues[(string) $sceneNo]) && (is_string($cues[(string) $sceneNo]) || is_numeric($cues[(string) $sceneNo]))) {
            $cue = $cues[(string) $sceneNo];
        }
        $sanitized = rateb_campaign_sfx_sanitize_cue($cue);
        if (!empty($sanitized['ok']) && $sanitized['cue'] !== '') {
            $scenes[$i]['sfx_cue'] = $sanitized['cue'];
        }
    }
    return $scenes;
}

/**
 * @param list<array<string,mixed>> $scenes
 * @return list<array{scene:int,cue:string,duration:float,start_seconds:float}>
 */
function rateb_campaign_sfx_cues_from_scenes(array $scenes): array
{
    $out = [];
    $start = 0.0;
    foreach ($scenes as $i => $scene) {
        if (!is_array($scene)) {
            continue;
        }
        $duration = max(1.0, (float) ($scene['duration'] ?? 1));
        $sanitized = rateb_campaign_sfx_sanitize_cue($scene['sfx_cue'] ?? '');
        $cue = (!empty($sanitized['ok'])) ? (string) $sanitized['cue'] : '';
        if ($cue !== '') {
            $sfxDuration = min(RATEB_RUNWARE_SFX_DURATION_MAX, max(RATEB_RUNWARE_SFX_DURATION_MIN, min($duration, 3.0)));
            $out[] = [
                'scene' => (int) ($scene['scene'] ?? ($i + 1)),
                'cue' => $cue,
                'duration' => $sfxDuration,
                'start_seconds' => $start,
            ];
        }
        $start += $duration;
    }
    return $out;
}

function rateb_campaign_sfx_probe_duration(string $path): ?float
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_SFX_PROBE']) && is_callable($GLOBALS['RATEB_CAMPAIGN_SFX_PROBE'])) {
        $value = ($GLOBALS['RATEB_CAMPAIGN_SFX_PROBE'])($path);
        return is_numeric($value) && (float) $value > 0 ? (float) $value : null;
    }
    if (function_exists('rateb_video_probe_seconds')) {
        return rateb_video_probe_seconds($path);
    }
    if (!is_file($path)) {
        return null;
    }
    $ffprobe = is_file('/home/admin/bin/ffprobe') ? '/home/admin/bin/ffprobe' : 'ffprobe';
    $probe = [];
    exec(escapeshellarg($ffprobe) . ' -v error -show_entries format=duration -of csv=p=0 ' . escapeshellarg($path), $probe);
    if (!isset($probe[0]) || !is_numeric(trim((string) $probe[0]))) {
        return null;
    }
    $seconds = (float) trim((string) $probe[0]);
    return $seconds > 0 ? $seconds : null;
}

/**
 * @return array{ok:bool,code:string,media_id:int,row?:array<string,mixed>}
 */
function rateb_campaign_sfx_store_media(array $campaign, string $originalName, string $mime, string $bytes): array
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_SFX_STORE']) && is_callable($GLOBALS['RATEB_CAMPAIGN_SFX_STORE'])) {
        $stored = ($GLOBALS['RATEB_CAMPAIGN_SFX_STORE'])($campaign, $originalName, $mime, $bytes);
        return is_array($stored) ? $stored : ['ok' => false, 'code' => 'storage', 'media_id' => 0];
    }
    try {
        $mediaId = media_store_bytes($campaign, 'audio', 'ai', $originalName, $mime, $bytes);
    } catch (Throwable $e) {
        return ['ok' => false, 'code' => 'storage', 'media_id' => 0];
    }
    if ($mediaId < 1) {
        return ['ok' => false, 'code' => 'storage', 'media_id' => 0];
    }
    return [
        'ok' => true,
        'code' => '',
        'media_id' => $mediaId,
        'row' => [
            'id' => $mediaId,
            'campaign_id' => (int) ($campaign['id'] ?? 0),
            'user_id' => (int) ($campaign['user_id'] ?? 0),
            'kind' => 'audio',
            'mime' => $mime,
            'bytes' => strlen($bytes),
        ],
    ];
}

/** @return array<string,mixed>|null */
function rateb_campaign_sfx_load_media(?PDO $pdo, array $campaign, int $mediaId): ?array
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_SFX_LOAD_MEDIA']) && is_callable($GLOBALS['RATEB_CAMPAIGN_SFX_LOAD_MEDIA'])) {
        $row = ($GLOBALS['RATEB_CAMPAIGN_SFX_LOAD_MEDIA'])($campaign, $mediaId);
        return is_array($row) ? $row : null;
    }
    if (!$pdo instanceof PDO || $mediaId < 1) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT * FROM campaign_media WHERE id = ? AND campaign_id = ? AND user_id = ? AND kind = \'audio\' LIMIT 1');
    $stmt->execute([$mediaId, (int) ($campaign['id'] ?? 0), (int) ($campaign['user_id'] ?? 0)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

function rateb_campaign_sfx_media_file(array $row): string
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_SFX_MEDIA_PATH']) && is_callable($GLOBALS['RATEB_CAMPAIGN_SFX_MEDIA_PATH'])) {
        return (string) ($GLOBALS['RATEB_CAMPAIGN_SFX_MEDIA_PATH'])($row);
    }
    if (function_exists('media_absolute_path') && isset($row['stored_name'])) {
        try {
            return media_absolute_path($row);
        } catch (Throwable $e) {
            return '';
        }
    }
    $campaignId = (int) ($row['campaign_id'] ?? 0);
    $name = (string) ($row['stored_name'] ?? '');
    if ($campaignId < 1 || $name === '') {
        return '';
    }
    $path = rateb_campaign_sfx_dir($campaignId) . DIRECTORY_SEPARATOR . $name;
    return is_file($path) ? $path : '';
}

function rateb_campaign_sfx_record_preview(?PDO $pdo, array $campaign, array $entry): void
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_SFX_RECORD_EXPENSE']) && is_callable($GLOBALS['RATEB_CAMPAIGN_SFX_RECORD_EXPENSE'])) {
        ($GLOBALS['RATEB_CAMPAIGN_SFX_RECORD_EXPENSE'])($campaign, $entry);
        return;
    }
    if (!$pdo instanceof PDO || !function_exists('rateb_record_preview_expense')) {
        return;
    }
    rateb_record_preview_expense($pdo, $entry);
}

/**
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function rateb_campaign_sfx_call(array $params): array
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_SFX_CALL']) && is_callable($GLOBALS['RATEB_CAMPAIGN_SFX_CALL'])) {
        $mocked = ($GLOBALS['RATEB_CAMPAIGN_SFX_CALL'])($params);
        return is_array($mocked) ? $mocked : ['ok' => false, 'code' => 'provider', 'provider' => 'runware'];
    }
    return rateb_runware_customer_sfx($params);
}

/**
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function rateb_campaign_sfx_recover(array $params): array
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_SFX_RECOVER']) && is_callable($GLOBALS['RATEB_CAMPAIGN_SFX_RECOVER'])) {
        $mocked = ($GLOBALS['RATEB_CAMPAIGN_SFX_RECOVER'])($params);
        return is_array($mocked) ? $mocked : ['ok' => false, 'code' => 'provider_uncertain', 'status' => 'processing'];
    }
    return rateb_runware_customer_sfx_recover($params);
}

/**
 * @return array{ok:bool,code:string,bytes?:string,mime?:string,format?:string,cost_usd?:mixed,task_uuid?:string}
 */
function rateb_campaign_sfx_accept_audio_result(array $resp, string $fallbackUuid): array
{
    $ok = !empty($resp['ok']);
    $code = (string) ($resp['code'] ?? ($ok ? '' : 'provider'));
    if (!$ok) {
        return ['ok' => false, 'code' => $code !== '' ? $code : 'sfx_failed', 'task_uuid' => $fallbackUuid];
    }
    $result = is_array($resp['result'] ?? null) ? $resp['result'] : [];
    $bytes = (string) ($result['bytes'] ?? '');
    $format = strtoupper((string) ($result['format'] ?? RATEB_RUNWARE_SFX_DEFAULT_FORMAT));
    $valid = rateb_runware_sfx_validate_audio_bytes($bytes, $format);
    if (empty($valid['ok'])) {
        return ['ok' => false, 'code' => 'invalid_audio', 'task_uuid' => $fallbackUuid];
    }
    $cost = $result['cost_usd'] ?? null;
    if (is_numeric($cost) && (float) $cost > RATEB_RUNWARE_SFX_HARD_CEILING_USD + 1e-9) {
        return ['ok' => false, 'code' => 'over_ceiling', 'task_uuid' => $fallbackUuid];
    }
    return [
        'ok' => true,
        'code' => '',
        'bytes' => $bytes,
        'mime' => (string) ($valid['mime'] ?? 'audio/mpeg'),
        'format' => (string) ($valid['format'] ?? $format),
        'cost_usd' => $cost,
        'task_uuid' => (string) ($result['task_uuid'] ?? $fallbackUuid),
    ];
}

/**
 * @param list<array<string,mixed>> $scenes
 * @return array{ok:bool,code:string,scenes:list<array<string,mixed>>,skipped?:bool,cost_usd?:float}
 */
function rateb_campaign_sfx_ensure(?PDO $pdo, array $campaign, array $scenes, array $brief = []): array
{
    $scenes = rateb_campaign_sfx_apply_explicit_cues($scenes, $campaign, $brief);
    if (!rateb_campaign_sfx_enabled() && empty($GLOBALS['RATEB_CAMPAIGN_SFX_FORCE'])) {
        return ['ok' => true, 'code' => '', 'scenes' => $scenes, 'skipped' => true];
    }
    $campaignId = (int) ($campaign['id'] ?? 0);
    $userId = (int) ($campaign['user_id'] ?? 0);
    if ($campaignId < 1 || $userId < 1) {
        return ['ok' => false, 'code' => 'tenant_required', 'scenes' => $scenes];
    }
    $cues = rateb_campaign_sfx_cues_from_scenes($scenes);
    if ($cues === []) {
        return ['ok' => true, 'code' => '', 'scenes' => $scenes, 'skipped' => true];
    }
    $locked = rateb_campaign_sfx_with_lock($campaignId, static function () use ($pdo, $campaign, $scenes, $cues): array {
        return rateb_campaign_sfx_ensure_locked($pdo, $campaign, $scenes, $cues);
    });
    return is_array($locked) ? $locked : ['ok' => false, 'code' => 'storage', 'scenes' => $scenes];
}

/**
 * @param list<array<string,mixed>> $scenes
 * @param list<array{scene:int,cue:string,duration:float,start_seconds:float}> $cues
 * @return array{ok:bool,code:string,scenes:list<array<string,mixed>>,cost_usd?:float}
 */
function rateb_campaign_sfx_ensure_locked(?PDO $pdo, array $campaign, array $scenes, array $cues): array
{
    $campaignId = (int) ($campaign['id'] ?? 0);
    $userId = (int) ($campaign['user_id'] ?? 0);
    $sidecar = rateb_campaign_sfx_load_sidecar($campaignId);
    $sceneMeta = is_array($sidecar['scenes'] ?? null) ? $sidecar['scenes'] : [];
    $totalCost = 0.0;
    $campaignCeiling = RATEB_RUNWARE_SFX_CAMPAIGN_CEILING_USD;

    $estimateTotal = 0.0;
    foreach ($cues as $cue) {
        $estimateTotal += rateb_runware_sfx_estimate_usd((float) $cue['duration']);
    }
    if ($estimateTotal > $campaignCeiling + 1e-9) {
        return ['ok' => false, 'code' => 'over_ceiling', 'scenes' => $scenes];
    }

    foreach ($cues as $cue) {
        $sceneNo = (int) $cue['scene'];
        $result = rateb_campaign_sfx_ensure_scene($pdo, $campaign, $cue, is_array($sceneMeta[(string) $sceneNo] ?? null) ? $sceneMeta[(string) $sceneNo] : []);
        if (empty($result['ok'])) {
            $sidecar = rateb_campaign_sfx_load_sidecar($campaignId);
            return [
                'ok' => false,
                'code' => (string) ($result['code'] ?? 'sfx_failed'),
                'scenes' => $scenes,
                'task_uuid' => (string) ($result['task_uuid'] ?? ''),
            ];
        }
        $sceneMeta[(string) $sceneNo] = $result['scene_meta'];
        if (is_numeric($result['scene_meta']['cost_usd'] ?? null)) {
            $totalCost += (float) $result['scene_meta']['cost_usd'];
        }
        foreach ($scenes as $i => $scene) {
            if ((int) ($scene['scene'] ?? ($i + 1)) === $sceneNo) {
                $scenes[$i]['sfx_media_id'] = (int) ($result['scene_meta']['media_id'] ?? 0);
                $scenes[$i]['sfx_task_uuid'] = (string) ($result['scene_meta']['task_uuid'] ?? '');
                $scenes[$i]['sfx_start_seconds'] = (float) $cue['start_seconds'];
            }
        }
        if ($totalCost > $campaignCeiling + 1e-9) {
            return ['ok' => false, 'code' => 'over_ceiling', 'scenes' => $scenes];
        }
    }

    rateb_campaign_sfx_save_sidecar($campaignId, [
        'user_id' => $userId,
        'campaign_id' => $campaignId,
        'status' => 'ready',
        'provider' => 'runware',
        'model' => RATEB_RUNWARE_SFX_AIR,
        'audio_kind' => 'sfx',
        'scenes' => $sceneMeta,
        'cost_usd' => $totalCost,
        'job_id' => (int) ($sidecar['job_id'] ?? 0),
    ]);

    return ['ok' => true, 'code' => '', 'scenes' => $scenes, 'cost_usd' => $totalCost];
}

/**
 * @param array{scene:int,cue:string,duration:float,start_seconds:float} $cue
 * @param array<string,mixed> $existing
 * @return array{ok:bool,code:string,scene_meta?:array<string,mixed>,task_uuid?:string}
 */
function rateb_campaign_sfx_ensure_scene(?PDO $pdo, array $campaign, array $cue, array $existing): array
{
    $campaignId = (int) ($campaign['id'] ?? 0);
    $userId = (int) ($campaign['user_id'] ?? 0);
    $sceneNo = (int) $cue['scene'];
    $normalized = rateb_runware_sfx_normalize_request([
        'prompt' => (string) $cue['cue'],
        'duration' => (float) $cue['duration'],
        'campaign_id' => $campaignId,
        'scene' => $sceneNo,
        'require_association' => true,
    ]);
    if (empty($normalized['ok'])) {
        return ['ok' => false, 'code' => (string) ($normalized['code'] ?? 'sfx_failed')];
    }

    $hash = rateb_campaign_sfx_cue_hash($campaignId, $sceneNo, (string) $normalized['prompt'], (float) $normalized['duration']);
    $sameTake = ((string) ($existing['cue_hash'] ?? '') === $hash)
        && ((int) ($existing['scene'] ?? 0) === $sceneNo)
        && ((int) ($existing['campaign_id'] ?? $campaignId) === $campaignId);

    if ($sameTake && (string) ($existing['status'] ?? '') === 'ready' && (float) ($existing['duration_seconds'] ?? 0) > 0) {
        $mediaId = (int) ($existing['media_id'] ?? 0);
        $row = rateb_campaign_sfx_load_media($pdo, $campaign, $mediaId);
        if (is_array($row) && (int) ($row['campaign_id'] ?? 0) === $campaignId) {
            return ['ok' => true, 'code' => '', 'scene_meta' => $existing, 'task_uuid' => (string) ($existing['task_uuid'] ?? '')];
        }
    }

    $cachePath = rateb_campaign_sfx_audio_cache_path($campaignId, $sceneNo);
    $status = (string) ($existing['status'] ?? '');
    $bytes = '';
    if ($sameTake && is_file($cachePath) && in_array($status, ['validated', 'ready', 'duration_unverified'], true)) {
        $cached = file_get_contents($cachePath);
        if (is_string($cached) && $cached !== '') {
            $bytes = $cached;
        }
    }

    $taskUuid = $sameTake ? trim((string) ($existing['task_uuid'] ?? '')) : '';
    if ($taskUuid === '' || preg_match('/^[0-9a-fA-F-]{36}$/', $taskUuid) !== 1) {
        $taskUuid = rateb_campaign_sfx_new_uuid();
    }
    $requestId = 'campaign_sfx_' . $campaignId . '_' . $sceneNo . '_' . substr($hash, 0, 16);
    $mime = (string) ($existing['mime'] ?? 'audio/mpeg');
    $format = (string) ($existing['format'] ?? 'MP3');
    $costUsd = $existing['cost_usd'] ?? null;
    $uncertainStates = ['submitting', 'uncertain'];

    $persistScene = static function (array $meta) use ($campaignId, $sceneNo): void {
        $sidecar = rateb_campaign_sfx_load_sidecar($campaignId);
        $scenes = is_array($sidecar['scenes'] ?? null) ? $sidecar['scenes'] : [];
        $scenes[(string) $sceneNo] = $meta;
        $sidecar['scenes'] = $scenes;
        $sidecar['user_id'] = (int) ($meta['user_id'] ?? 0);
        $sidecar['provider'] = 'runware';
        $sidecar['model'] = RATEB_RUNWARE_SFX_AIR;
        $sidecar['audio_kind'] = 'sfx';
        rateb_campaign_sfx_save_sidecar($campaignId, $sidecar);
    };

    if ($bytes === '' && $sameTake && in_array($status, $uncertainStates, true) && $taskUuid !== '') {
        $recovered = rateb_campaign_sfx_recover([
            'user_id' => $userId,
            'task_uuid' => $taskUuid,
            'campaign_id' => $campaignId,
            'scene' => $sceneNo,
        ]);
        $accepted = rateb_campaign_sfx_accept_audio_result($recovered, $taskUuid);
        if (empty($accepted['ok'])) {
            $recoverCode = (string) ($accepted['code'] ?? 'provider_uncertain');
            $stillUncertain = in_array($recoverCode, ['provider_uncertain', 'timeout', 'connection_lost', 'customer_live_dispatch_disarmed'], true)
                || (string) ($recovered['status'] ?? '') === 'processing';
            $persistScene(array_merge($existing, [
                'user_id' => $userId,
                'campaign_id' => $campaignId,
                'scene' => $sceneNo,
                'status' => $stillUncertain ? 'uncertain' : 'failed',
                'cue' => (string) $normalized['prompt'],
                'cue_hash' => $hash,
                'task_uuid' => $taskUuid,
                'request_id' => $requestId,
                'error_code' => $stillUncertain ? 'provider_uncertain' : ($recoverCode !== '' ? $recoverCode : 'sfx_failed'),
                'provider' => 'runware',
                'model' => RATEB_RUNWARE_SFX_AIR,
            ]));
            return [
                'ok' => false,
                'code' => $stillUncertain ? 'provider_uncertain' : ($recoverCode !== '' ? $recoverCode : 'sfx_failed'),
                'task_uuid' => $taskUuid,
            ];
        }
        $bytes = (string) $accepted['bytes'];
        $mime = (string) $accepted['mime'];
        $format = (string) $accepted['format'];
        $costUsd = $accepted['cost_usd'] ?? $costUsd;
        $taskUuid = (string) ($accepted['task_uuid'] ?? $taskUuid);
        if (file_put_contents($cachePath, $bytes, LOCK_EX) === false) {
            return ['ok' => false, 'code' => 'storage', 'task_uuid' => $taskUuid];
        }
    }

    if ($bytes === '' && $sameTake && $status === 'failed') {
        return [
            'ok' => false,
            'code' => (string) ($existing['error_code'] ?? 'sfx_failed'),
            'task_uuid' => $taskUuid,
        ];
    }

    if ($bytes === '') {
        if ($sameTake && in_array($status, $uncertainStates, true)) {
            return ['ok' => false, 'code' => 'provider_uncertain', 'task_uuid' => $taskUuid];
        }
        $persistScene([
            'user_id' => $userId,
            'campaign_id' => $campaignId,
            'scene' => $sceneNo,
            'status' => 'submitting',
            'cue' => (string) $normalized['prompt'],
            'cue_hash' => $hash,
            'task_uuid' => $taskUuid,
            'request_id' => $requestId,
            'provider' => 'runware',
            'model' => RATEB_RUNWARE_SFX_AIR,
            'audio_kind' => 'sfx',
        ]);
        $resp = rateb_campaign_sfx_call([
            'user_id' => $userId,
            'prompt' => (string) $normalized['prompt'],
            'duration' => (float) $normalized['duration'],
            'output_format' => RATEB_RUNWARE_SFX_DEFAULT_FORMAT,
            'task_uuid' => $taskUuid,
            'request_id' => $requestId,
            'campaign_id' => $campaignId,
            'scene' => $sceneNo,
            'require_association' => true,
            'estimated_usd' => (float) $normalized['estimate_usd'],
        ]);
        $accepted = rateb_campaign_sfx_accept_audio_result($resp, $taskUuid);
        if (empty($accepted['ok'])) {
            $code = (string) ($accepted['code'] ?? 'sfx_failed');
            $uncertain = in_array($code, [
                'provider_uncertain',
                'timeout',
                'connection_lost',
                'duplicate_attempt',
                'already_dispatched',
                'retry_blocked',
                'already_settled',
            ], true);
            $persistScene([
                'user_id' => $userId,
                'campaign_id' => $campaignId,
                'scene' => $sceneNo,
                'status' => $uncertain ? 'uncertain' : 'failed',
                'cue' => (string) $normalized['prompt'],
                'cue_hash' => $hash,
                'task_uuid' => $taskUuid,
                'request_id' => $requestId,
                'error_code' => $uncertain ? 'provider_uncertain' : ($code !== '' ? $code : 'sfx_failed'),
                'provider' => 'runware',
                'model' => RATEB_RUNWARE_SFX_AIR,
                'audio_kind' => 'sfx',
            ]);
            rateb_campaign_sfx_record_preview($pdo, $campaign, [
                'user_id' => $userId,
                'campaign_id' => $campaignId,
                'stage' => 'sfx',
                'provider' => 'runware',
                'model' => RATEB_RUNWARE_SFX_AIR,
                'units' => 1,
                'seconds' => (int) max(1, (int) round((float) $normalized['duration'])),
                'attempt_status' => 'failed',
                'cost_basis' => 'estimated',
                'cost_usd' => (float) $normalized['estimate_usd'],
                'idempotency_key' => 'preview_sfx:runware_sfx:' . $campaignId . ':' . $sceneNo . ':' . substr($hash, 0, 12),
            ]);
            return [
                'ok' => false,
                'code' => $uncertain ? 'provider_uncertain' : ($code !== '' ? $code : 'sfx_failed'),
                'task_uuid' => $taskUuid,
            ];
        }
        $bytes = (string) $accepted['bytes'];
        $mime = (string) $accepted['mime'];
        $format = (string) $accepted['format'];
        $costUsd = $accepted['cost_usd'] ?? null;
        $taskUuid = (string) ($accepted['task_uuid'] ?? $taskUuid);
        if (file_put_contents($cachePath, $bytes, LOCK_EX) === false) {
            return ['ok' => false, 'code' => 'storage', 'task_uuid' => $taskUuid];
        }
    }

    $ext = match ($mime) {
        'audio/wav', 'audio/x-wav' => 'wav',
        'audio/ogg' => 'ogg',
        'audio/flac' => 'flac',
        default => 'mp3',
    };
    $existingMediaId = $sameTake ? (int) ($existing['media_id'] ?? 0) : 0;
    $row = $existingMediaId > 0 ? (rateb_campaign_sfx_load_media($pdo, $campaign, $existingMediaId) ?? []) : [];
    $mediaId = $existingMediaId;
    if ($mediaId < 1 || $row === []) {
        $stored = rateb_campaign_sfx_store_media($campaign, 'sfx-runware-scene-' . $sceneNo . '.' . $ext, $mime, $bytes);
        if (empty($stored['ok']) || (int) ($stored['media_id'] ?? 0) < 1) {
            return ['ok' => false, 'code' => 'storage', 'task_uuid' => $taskUuid];
        }
        $mediaId = (int) $stored['media_id'];
        $row = is_array($stored['row'] ?? null) ? $stored['row'] : (rateb_campaign_sfx_load_media($pdo, $campaign, $mediaId) ?? []);
    }
    $path = $row !== [] ? rateb_campaign_sfx_media_file($row) : '';
    if ($path === '' && is_file($cachePath)) {
        $path = $cachePath;
    }
    $duration = $path !== '' ? rateb_campaign_sfx_probe_duration($path) : null;
    $meta = [
        'user_id' => $userId,
        'campaign_id' => $campaignId,
        'scene' => $sceneNo,
        'status' => $duration === null ? 'duration_unverified' : 'ready',
        'cue' => (string) $normalized['prompt'],
        'cue_hash' => $hash,
        'start_seconds' => (float) $cue['start_seconds'],
        'requested_duration' => (float) $normalized['duration'],
        'model' => RATEB_RUNWARE_SFX_AIR,
        'provider' => 'runware',
        'audio_kind' => 'sfx',
        'task_uuid' => $taskUuid,
        'request_id' => $requestId,
        'media_id' => $mediaId,
        'mime' => $mime,
        'format' => $format,
        'duration_seconds' => $duration ?? 0,
        'bytes' => strlen($bytes),
        'cost_usd' => $costUsd,
        'stored_name' => (string) ($row['stored_name'] ?? ''),
        'error_code' => $duration === null ? 'duration_unverified' : '',
    ];
    $persistScene($meta);
    if ($duration === null) {
        return ['ok' => false, 'code' => 'duration_unverified', 'task_uuid' => $taskUuid, 'scene_meta' => $meta];
    }

    rateb_campaign_sfx_record_preview($pdo, $campaign, [
        'user_id' => $userId,
        'campaign_id' => $campaignId,
        'stage' => 'sfx',
        'provider' => 'runware',
        'model' => RATEB_RUNWARE_SFX_AIR,
        'units' => 1,
        'seconds' => (int) max(1, (int) round($duration)),
        'attempt_status' => 'succeeded',
        'cost_basis' => is_numeric($costUsd) ? 'provider_reported' : 'estimated',
        'cost_usd' => is_numeric($costUsd) ? (float) $costUsd : (float) $normalized['estimate_usd'],
        'idempotency_key' => 'preview_sfx:runware_sfx:' . $campaignId . ':' . $sceneNo . ':' . substr($hash, 0, 12),
    ]);

    return ['ok' => true, 'code' => '', 'scene_meta' => $meta, 'task_uuid' => $taskUuid];
}

function rateb_campaign_sfx_bind_job(int $campaignId, int $jobId): void
{
    if ($campaignId < 1 || $jobId < 1) {
        return;
    }
    rateb_campaign_sfx_with_lock($campaignId, static function () use ($campaignId, $jobId): array {
        $sidecar = rateb_campaign_sfx_load_sidecar($campaignId);
        if ($sidecar === []) {
            return ['ok' => true, 'code' => '', 'scenes' => []];
        }
        $sidecar['job_id'] = $jobId;
        rateb_campaign_sfx_save_sidecar($campaignId, $sidecar);
        return ['ok' => true, 'code' => '', 'scenes' => []];
    });
}

/**
 * Verified scene SFX files for composition.
 *
 * @param list<array<string,mixed>> $scenes
 * @return list<array<string,mixed>>|null
 */
function rateb_campaign_sfx_audio_for_compose(?PDO $pdo, array $campaign, array $scenes): ?array
{
    $cues = rateb_campaign_sfx_cues_from_scenes($scenes);
    if ($cues === []) {
        return [];
    }
    $campaignId = (int) ($campaign['id'] ?? 0);
    $sidecar = rateb_campaign_sfx_load_sidecar($campaignId);
    $sceneMeta = is_array($sidecar['scenes'] ?? null) ? $sidecar['scenes'] : [];
    $out = [];
    foreach ($cues as $cue) {
        $sceneNo = (int) $cue['scene'];
        $meta = is_array($sceneMeta[(string) $sceneNo] ?? null) ? $sceneMeta[(string) $sceneNo] : [];
        if ((string) ($meta['status'] ?? '') !== 'ready' || (int) ($meta['campaign_id'] ?? 0) !== $campaignId || (int) ($meta['scene'] ?? 0) !== $sceneNo) {
            return null;
        }
        if ((string) ($meta['provider'] ?? '') !== 'runware' || (string) ($meta['audio_kind'] ?? '') !== 'sfx') {
            return null;
        }
        if ((string) ($meta['model'] ?? '') !== RATEB_RUNWARE_SFX_AIR) {
            return null;
        }
        $expectedHash = rateb_campaign_sfx_cue_hash($campaignId, $sceneNo, (string) $cue['cue'], (float) $cue['duration']);
        if ((string) ($meta['cue_hash'] ?? '') !== $expectedHash || (string) ($meta['cue'] ?? '') !== (string) $cue['cue']) {
            return null;
        }
        $row = rateb_campaign_sfx_load_media($pdo, $campaign, (int) ($meta['media_id'] ?? 0));
        if (!is_array($row) || (int) ($row['campaign_id'] ?? 0) !== $campaignId) {
            return null;
        }
        $path = rateb_campaign_sfx_media_file($row);
        $probed = $path !== '' ? rateb_campaign_sfx_probe_duration($path) : null;
        if ($probed === null) {
            return null;
        }
        $out[] = [
            'scene' => $sceneNo,
            'campaign_id' => $campaignId,
            'path' => $path,
            'start_seconds' => (float) $cue['start_seconds'],
            'duration_seconds' => $probed,
            'task_uuid' => (string) ($meta['task_uuid'] ?? ''),
            'media_id' => (int) ($meta['media_id'] ?? 0),
            'mime' => (string) ($meta['mime'] ?? ''),
            'cost_usd' => $meta['cost_usd'] ?? null,
        ];
    }
    return $out;
}
