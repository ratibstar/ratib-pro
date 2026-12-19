<?php
declare(strict_types=1);

/**
 * Campaign production wiring for Runware Music (minimax:music@2.6).
 *
 * - Prompt comes from the approved campaign brief.
 * - Audio is generated only through rateb_runware_customer_music().
 * - No fallback to another music vendor or silent omission when Music is required.
 * - Duration, MIME, task UUID, model, status, and provider cost live in a sidecar.
 * - Campaign lock covers sidecar read, dispatch, storage, and state transitions.
 * - Uncertain tasks recover with documented getResponse; they are never redispatched.
 * - Flags stay default-off. This file does not enable generation or spend.
 * - Provider cost is recorded separately from customer points. Preview does not debit the wallet.
 */

require_once __DIR__ . '/../ai/runware/customer.php';
require_once __DIR__ . '/../ai/runware/music.php';
require_once __DIR__ . '/../media/library.php';

function rateb_campaign_music_enabled(): bool
{
    return function_exists('rateb_runware_gateway_modality_enabled')
        && rateb_runware_gateway_modality_enabled('music');
}

function rateb_campaign_music_dir(int $campaignId): string
{
    $root = defined('MEDIA_ROOT') ? (string) MEDIA_ROOT : '';
    return rtrim($root, "/\\") . DIRECTORY_SEPARATOR . $campaignId;
}

function rateb_campaign_music_sidecar_path(int $campaignId): string
{
    return rateb_campaign_music_dir($campaignId) . DIRECTORY_SEPARATOR . 'runware-music.json';
}

function rateb_campaign_music_audio_cache_path(int $campaignId): string
{
    return rateb_campaign_music_dir($campaignId) . DIRECTORY_SEPARATOR . 'runware-music.audio';
}

function rateb_campaign_music_ensure_dir(int $campaignId): bool
{
    $dir = rateb_campaign_music_dir($campaignId);
    if ($dir === '' || $campaignId < 1) {
        return false;
    }
    return is_dir($dir) || (@mkdir($dir, 0700, true) || is_dir($dir));
}

function rateb_campaign_music_lock_path(int $campaignId): string
{
    return rateb_campaign_music_dir($campaignId) . DIRECTORY_SEPARATOR . 'runware-music.lock';
}

/**
 * @return mixed
 */
function rateb_campaign_music_with_lock(int $campaignId, callable $fn)
{
    if ($campaignId < 1 || !rateb_campaign_music_ensure_dir($campaignId)) {
        return ['ok' => false, 'code' => 'storage', 'media_id' => 0];
    }
    $fh = @fopen(rateb_campaign_music_lock_path($campaignId), 'c');
    if ($fh === false) {
        return ['ok' => false, 'code' => 'storage', 'media_id' => 0];
    }
    if (!flock($fh, LOCK_EX)) {
        fclose($fh);
        return ['ok' => false, 'code' => 'storage', 'media_id' => 0];
    }
    try {
        return $fn();
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/** @return array<string,mixed> */
function rateb_campaign_music_load_sidecar(int $campaignId): array
{
    $path = rateb_campaign_music_sidecar_path($campaignId);
    if (!is_file($path)) {
        return [];
    }
    $raw = file_get_contents($path);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($decoded) ? $decoded : [];
}

/** @param array<string,mixed> $meta */
function rateb_campaign_music_save_sidecar(int $campaignId, array $meta): bool
{
    if (!rateb_campaign_music_ensure_dir($campaignId)) {
        return false;
    }
    $meta['campaign_id'] = $campaignId;
    $meta['updated_at'] = gmdate('c');
    $json = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        return false;
    }
    return file_put_contents(rateb_campaign_music_sidecar_path($campaignId), $json, LOCK_EX) !== false;
}

function rateb_campaign_music_prompt_hash(string $prompt): string
{
    return hash('sha256', $prompt);
}

function rateb_campaign_music_new_uuid(): string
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
 * @return array<string,mixed>
 */
function rateb_campaign_music_load_brief(?PDO $pdo, array $campaign): array
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_MUSIC_BRIEF']) && is_callable($GLOBALS['RATEB_CAMPAIGN_MUSIC_BRIEF'])) {
        $brief = ($GLOBALS['RATEB_CAMPAIGN_MUSIC_BRIEF'])($campaign);
        return is_array($brief) ? $brief : [];
    }
    if (!$pdo instanceof PDO) {
        return [];
    }
    $campaignId = (int) ($campaign['id'] ?? 0);
    $userId = (int) ($campaign['user_id'] ?? 0);
    if ($campaignId < 1 || $userId < 1) {
        return [];
    }
    try {
        $stmt = $pdo->prepare('SELECT * FROM campaign_briefs WHERE campaign_id = ? AND user_id = ? LIMIT 1');
        $stmt->execute([$campaignId, $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : [];
    } catch (Throwable $e) {
        return [];
    }
}

function rateb_campaign_music_probe_duration(string $path): ?float
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_MUSIC_PROBE']) && is_callable($GLOBALS['RATEB_CAMPAIGN_MUSIC_PROBE'])) {
        $value = ($GLOBALS['RATEB_CAMPAIGN_MUSIC_PROBE'])($path);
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
function rateb_campaign_music_store_media(array $campaign, string $originalName, string $mime, string $bytes): array
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_MUSIC_STORE']) && is_callable($GLOBALS['RATEB_CAMPAIGN_MUSIC_STORE'])) {
        $stored = ($GLOBALS['RATEB_CAMPAIGN_MUSIC_STORE'])($campaign, $originalName, $mime, $bytes);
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
function rateb_campaign_music_load_media(?PDO $pdo, array $campaign, int $mediaId): ?array
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_MUSIC_LOAD_MEDIA']) && is_callable($GLOBALS['RATEB_CAMPAIGN_MUSIC_LOAD_MEDIA'])) {
        $row = ($GLOBALS['RATEB_CAMPAIGN_MUSIC_LOAD_MEDIA'])($campaign, $mediaId);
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

function rateb_campaign_music_media_file(array $row): string
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_MUSIC_MEDIA_PATH']) && is_callable($GLOBALS['RATEB_CAMPAIGN_MUSIC_MEDIA_PATH'])) {
        return (string) ($GLOBALS['RATEB_CAMPAIGN_MUSIC_MEDIA_PATH'])($row);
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
    $path = rateb_campaign_music_dir($campaignId) . DIRECTORY_SEPARATOR . $name;
    return is_file($path) ? $path : '';
}

function rateb_campaign_music_record_preview(?PDO $pdo, array $campaign, array $entry): void
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_MUSIC_RECORD_EXPENSE']) && is_callable($GLOBALS['RATEB_CAMPAIGN_MUSIC_RECORD_EXPENSE'])) {
        ($GLOBALS['RATEB_CAMPAIGN_MUSIC_RECORD_EXPENSE'])($campaign, $entry);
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
function rateb_campaign_music_call(array $params): array
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_MUSIC_CALL']) && is_callable($GLOBALS['RATEB_CAMPAIGN_MUSIC_CALL'])) {
        $mocked = ($GLOBALS['RATEB_CAMPAIGN_MUSIC_CALL'])($params);
        return is_array($mocked) ? $mocked : ['ok' => false, 'code' => 'provider', 'provider' => 'runware'];
    }
    return rateb_runware_customer_music($params);
}

/**
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function rateb_campaign_music_recover(array $params): array
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_MUSIC_RECOVER']) && is_callable($GLOBALS['RATEB_CAMPAIGN_MUSIC_RECOVER'])) {
        $mocked = ($GLOBALS['RATEB_CAMPAIGN_MUSIC_RECOVER'])($params);
        return is_array($mocked) ? $mocked : ['ok' => false, 'code' => 'provider_uncertain', 'status' => 'processing'];
    }
    return rateb_runware_customer_music_recover($params);
}

/**
 * @return array{ok:bool,code:string,bytes?:string,mime?:string,format?:string,cost_usd?:mixed,task_uuid?:string}
 */
function rateb_campaign_music_accept_audio_result(array $resp, string $fallbackUuid): array
{
    $ok = !empty($resp['ok']);
    $code = (string) ($resp['code'] ?? ($ok ? '' : 'provider'));
    if (!$ok) {
        return ['ok' => false, 'code' => $code !== '' ? $code : 'music_failed', 'task_uuid' => $fallbackUuid];
    }
    $result = is_array($resp['result'] ?? null) ? $resp['result'] : [];
    $bytes = (string) ($result['bytes'] ?? '');
    $format = strtoupper((string) ($result['format'] ?? RATEB_RUNWARE_MUSIC_DEFAULT_FORMAT));
    $valid = rateb_runware_music_validate_audio_bytes($bytes, $format);
    if (empty($valid['ok'])) {
        return ['ok' => false, 'code' => 'invalid_audio', 'task_uuid' => $fallbackUuid];
    }
    $cost = $result['cost_usd'] ?? null;
    if (is_numeric($cost) && (float) $cost > RATEB_RUNWARE_MUSIC_HARD_CEILING_USD + 1e-9) {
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
 * @return array{ok:bool,code:string,media_id:int,mime?:string,duration_seconds?:float,task_uuid?:string,reused?:bool,skipped?:bool}
 */
function rateb_campaign_music_ensure(?PDO $pdo, array $campaign): array
{
    if (!rateb_campaign_music_enabled() && empty($GLOBALS['RATEB_CAMPAIGN_MUSIC_FORCE'])) {
        return ['ok' => true, 'code' => '', 'media_id' => 0, 'skipped' => true];
    }
    $campaignId = (int) ($campaign['id'] ?? 0);
    $userId = (int) ($campaign['user_id'] ?? 0);
    if ($campaignId < 1 || $userId < 1) {
        return ['ok' => false, 'code' => 'tenant_required', 'media_id' => 0];
    }
    $locked = rateb_campaign_music_with_lock($campaignId, static function () use ($pdo, $campaign): array {
        return rateb_campaign_music_ensure_locked($pdo, $campaign);
    });
    return is_array($locked) ? $locked : ['ok' => false, 'code' => 'storage', 'media_id' => 0];
}

/**
 * @return array{ok:bool,code:string,media_id:int,mime?:string,duration_seconds?:float,task_uuid?:string,reused?:bool}
 */
function rateb_campaign_music_ensure_locked(?PDO $pdo, array $campaign): array
{
    $campaignId = (int) ($campaign['id'] ?? 0);
    $userId = (int) ($campaign['user_id'] ?? 0);
    $brief = rateb_campaign_music_load_brief($pdo, $campaign);
    $prompt = rateb_runware_music_prompt_from_brief($brief, $campaign);
    $normalized = rateb_runware_music_normalize_request([
        'prompt' => $prompt,
        'instrumental' => true,
        'campaign_id' => $campaignId,
    ]);
    if (empty($normalized['ok'])) {
        return ['ok' => false, 'code' => (string) ($normalized['code'] ?? 'music_failed'), 'media_id' => 0];
    }
    $prompt = (string) $normalized['prompt'];
    $hash = rateb_campaign_music_prompt_hash($prompt);
    $sidecar = rateb_campaign_music_load_sidecar($campaignId);
    $sameTake = ((string) ($sidecar['prompt_hash'] ?? '') === $hash);

    if ($sameTake && (string) ($sidecar['status'] ?? '') === 'ready' && (float) ($sidecar['duration_seconds'] ?? 0) > 0) {
        $mediaId = (int) ($sidecar['media_id'] ?? 0);
        $row = rateb_campaign_music_load_media($pdo, $campaign, $mediaId);
        if (is_array($row) && (int) ($row['campaign_id'] ?? 0) === $campaignId) {
            return [
                'ok' => true,
                'code' => '',
                'media_id' => $mediaId,
                'mime' => (string) ($sidecar['mime'] ?? $row['mime'] ?? ''),
                'duration_seconds' => (float) ($sidecar['duration_seconds'] ?? 0),
                'task_uuid' => (string) ($sidecar['task_uuid'] ?? ''),
                'reused' => true,
            ];
        }
    }

    $cachedBytes = '';
    $cachePath = rateb_campaign_music_audio_cache_path($campaignId);
    $status = (string) ($sidecar['status'] ?? '');
    if ($sameTake && is_file($cachePath) && in_array($status, ['validated', 'ready', 'duration_unverified'], true)) {
        $cached = file_get_contents($cachePath);
        if (is_string($cached) && $cached !== '') {
            $cachedBytes = $cached;
        }
    }

    $existingMediaId = $sameTake ? (int) ($sidecar['media_id'] ?? 0) : 0;
    if ($cachedBytes === '' && $existingMediaId > 0 && in_array($status, ['validated', 'ready', 'duration_unverified'], true)) {
        $existingRow = rateb_campaign_music_load_media($pdo, $campaign, $existingMediaId);
        if (is_array($existingRow)) {
            $existingPath = rateb_campaign_music_media_file($existingRow);
            if ($existingPath !== '' && is_file($existingPath)) {
                $fromMedia = file_get_contents($existingPath);
                if (is_string($fromMedia) && $fromMedia !== '') {
                    $cachedBytes = $fromMedia;
                }
            }
        }
    }

    $taskUuid = $sameTake ? trim((string) ($sidecar['task_uuid'] ?? '')) : '';
    if ($taskUuid === '' || preg_match('/^[0-9a-fA-F-]{36}$/', $taskUuid) !== 1) {
        $taskUuid = rateb_campaign_music_new_uuid();
    }
    $requestId = 'campaign_music_' . $campaignId . '_' . substr($hash, 0, 24);

    $mime = (string) ($sidecar['mime'] ?? 'audio/mpeg');
    $format = (string) ($sidecar['format'] ?? 'MP3');
    $bytes = $cachedBytes;
    $costUsd = $sidecar['cost_usd'] ?? null;
    $uncertainStates = ['submitting', 'uncertain'];

    if ($bytes === '' && $sameTake && in_array($status, $uncertainStates, true) && $taskUuid !== '') {
        $recovered = rateb_campaign_music_recover([
            'user_id' => $userId,
            'task_uuid' => $taskUuid,
            'request_id' => (string) ($sidecar['request_id'] ?? $requestId),
            'campaign_id' => $campaignId,
        ]);
        $accepted = rateb_campaign_music_accept_audio_result($recovered, $taskUuid);
        if (empty($accepted['ok'])) {
            $recoverCode = (string) ($accepted['code'] ?? 'provider_uncertain');
            $stillUncertain = in_array($recoverCode, ['provider_uncertain', 'timeout', 'connection_lost', 'customer_live_dispatch_disarmed'], true)
                || (string) ($recovered['status'] ?? '') === 'processing';
            rateb_campaign_music_save_sidecar($campaignId, array_merge($sidecar, [
                'user_id' => $userId,
                'status' => $stillUncertain ? 'uncertain' : 'failed',
                'prompt' => $prompt,
                'prompt_hash' => $hash,
                'task_uuid' => $taskUuid,
                'request_id' => $requestId,
                'error_code' => $stillUncertain ? 'provider_uncertain' : ($recoverCode !== '' ? $recoverCode : 'music_failed'),
                'provider' => 'runware',
                'model' => RATEB_RUNWARE_MUSIC_AIR,
            ]));
            return [
                'ok' => false,
                'code' => $stillUncertain ? 'provider_uncertain' : ($recoverCode !== '' ? $recoverCode : 'music_failed'),
                'media_id' => 0,
                'task_uuid' => $taskUuid,
            ];
        }
        $bytes = (string) $accepted['bytes'];
        $mime = (string) $accepted['mime'];
        $format = (string) $accepted['format'];
        $costUsd = $accepted['cost_usd'] ?? $costUsd;
        $taskUuid = (string) ($accepted['task_uuid'] ?? $taskUuid);
        if (!rateb_campaign_music_ensure_dir($campaignId) || file_put_contents($cachePath, $bytes, LOCK_EX) === false) {
            return ['ok' => false, 'code' => 'storage', 'media_id' => 0, 'task_uuid' => $taskUuid];
        }
        rateb_campaign_music_save_sidecar($campaignId, [
            'user_id' => $userId,
            'status' => 'validated',
            'prompt' => $prompt,
            'prompt_hash' => $hash,
            'model' => RATEB_RUNWARE_MUSIC_AIR,
            'provider' => 'runware',
            'audio_kind' => 'music',
            'task_uuid' => $taskUuid,
            'request_id' => $requestId,
            'mime' => $mime,
            'format' => $format,
            'cost_usd' => $costUsd,
            'job_id' => (int) ($sidecar['job_id'] ?? 0),
            'media_id' => $existingMediaId,
        ]);
        $sidecar = rateb_campaign_music_load_sidecar($campaignId);
    }

    if ($bytes === '' && $sameTake && $status === 'failed') {
        return [
            'ok' => false,
            'code' => (string) ($sidecar['error_code'] ?? 'music_failed'),
            'media_id' => 0,
            'task_uuid' => $taskUuid,
        ];
    }

    if ($bytes === '') {
        if ($sameTake && in_array($status, $uncertainStates, true)) {
            return ['ok' => false, 'code' => 'provider_uncertain', 'media_id' => 0, 'task_uuid' => $taskUuid];
        }
        rateb_campaign_music_save_sidecar($campaignId, [
            'user_id' => $userId,
            'status' => 'submitting',
            'prompt' => $prompt,
            'prompt_hash' => $hash,
            'model' => RATEB_RUNWARE_MUSIC_AIR,
            'provider' => 'runware',
            'audio_kind' => 'music',
            'task_uuid' => $taskUuid,
            'request_id' => $requestId,
            'job_id' => (int) ($sidecar['job_id'] ?? 0),
            'media_id' => 0,
        ]);

        $resp = rateb_campaign_music_call([
            'user_id' => $userId,
            'prompt' => $prompt,
            'instrumental' => true,
            'output_format' => RATEB_RUNWARE_MUSIC_DEFAULT_FORMAT,
            'task_uuid' => $taskUuid,
            'request_id' => $requestId,
            'campaign_id' => $campaignId,
            'estimated_usd' => (float) $normalized['estimate_usd'],
        ]);
        $accepted = rateb_campaign_music_accept_audio_result($resp, $taskUuid);
        if (empty($accepted['ok'])) {
            $code = (string) ($accepted['code'] ?? 'music_failed');
            $uncertain = in_array($code, [
                'provider_uncertain',
                'timeout',
                'connection_lost',
                'duplicate_attempt',
                'already_dispatched',
                'retry_blocked',
                'already_settled',
            ], true);
            rateb_campaign_music_save_sidecar($campaignId, array_merge($sidecar, [
                'user_id' => $userId,
                'status' => $uncertain ? 'uncertain' : 'failed',
                'prompt_hash' => $hash,
                'task_uuid' => $taskUuid,
                'request_id' => $requestId,
                'error_code' => $uncertain ? 'provider_uncertain' : ($code !== '' ? $code : 'music_failed'),
                'provider' => 'runware',
                'model' => RATEB_RUNWARE_MUSIC_AIR,
            ]));
            rateb_campaign_music_record_preview($pdo, $campaign, [
                'user_id' => $userId,
                'campaign_id' => $campaignId,
                'stage' => 'music',
                'provider' => 'runware',
                'model' => RATEB_RUNWARE_MUSIC_AIR,
                'units' => 1,
                'attempt_status' => 'failed',
                'cost_basis' => 'estimated',
                'cost_usd' => (float) $normalized['estimate_usd'],
                'idempotency_key' => 'preview_music:runware_music:' . $campaignId . ':' . substr($hash, 0, 16),
            ]);
            return [
                'ok' => false,
                'code' => $uncertain ? 'provider_uncertain' : ($code !== '' ? $code : 'music_failed'),
                'media_id' => 0,
                'task_uuid' => $taskUuid,
            ];
        }

        $bytes = (string) $accepted['bytes'];
        $mime = (string) $accepted['mime'];
        $format = (string) $accepted['format'];
        $costUsd = $accepted['cost_usd'] ?? null;
        $taskUuid = (string) ($accepted['task_uuid'] ?? $taskUuid);
        if (!rateb_campaign_music_ensure_dir($campaignId) || file_put_contents($cachePath, $bytes, LOCK_EX) === false) {
            return ['ok' => false, 'code' => 'storage', 'media_id' => 0, 'task_uuid' => $taskUuid];
        }
        rateb_campaign_music_save_sidecar($campaignId, [
            'user_id' => $userId,
            'status' => 'validated',
            'prompt' => $prompt,
            'prompt_hash' => $hash,
            'model' => RATEB_RUNWARE_MUSIC_AIR,
            'provider' => 'runware',
            'audio_kind' => 'music',
            'task_uuid' => $taskUuid,
            'request_id' => $requestId,
            'mime' => $mime,
            'format' => $format,
            'cost_usd' => $costUsd,
            'job_id' => (int) ($sidecar['job_id'] ?? 0),
            'media_id' => 0,
        ]);
        $sidecar = rateb_campaign_music_load_sidecar($campaignId);
    }

    $ext = match ($mime) {
        'audio/wav', 'audio/x-wav' => 'wav',
        'audio/ogg' => 'ogg',
        'audio/flac' => 'flac',
        default => 'mp3',
    };
    $mediaId = $existingMediaId;
    $row = $mediaId > 0 ? (rateb_campaign_music_load_media($pdo, $campaign, $mediaId) ?? []) : [];
    $reusedMedia = $mediaId > 0 && $row !== [];
    if (!$reusedMedia) {
        $stored = rateb_campaign_music_store_media($campaign, 'music-runware.' . $ext, $mime, $bytes);
        if (empty($stored['ok']) || (int) ($stored['media_id'] ?? 0) < 1) {
            return ['ok' => false, 'code' => 'storage', 'media_id' => 0, 'task_uuid' => $taskUuid];
        }
        $mediaId = (int) $stored['media_id'];
        $row = is_array($stored['row'] ?? null) ? $stored['row'] : (rateb_campaign_music_load_media($pdo, $campaign, $mediaId) ?? []);
    }
    if ($row === []) {
        $row = [
            'id' => $mediaId,
            'campaign_id' => $campaignId,
            'user_id' => $userId,
            'kind' => 'audio',
            'mime' => $mime,
        ];
    }
    $path = rateb_campaign_music_media_file($row);
    if ($path === '' && is_file($cachePath)) {
        $path = $cachePath;
    }
    $duration = $path !== '' ? rateb_campaign_music_probe_duration($path) : null;
    if ($duration === null) {
        rateb_campaign_music_save_sidecar($campaignId, [
            'user_id' => $userId,
            'campaign_id' => $campaignId,
            'status' => 'duration_unverified',
            'prompt' => $prompt,
            'prompt_hash' => $hash,
            'model' => RATEB_RUNWARE_MUSIC_AIR,
            'provider' => 'runware',
            'audio_kind' => 'music',
            'task_uuid' => $taskUuid,
            'request_id' => $requestId,
            'media_id' => $mediaId,
            'mime' => $mime,
            'format' => $format,
            'bytes' => strlen($bytes),
            'cost_usd' => $costUsd,
            'job_id' => (int) ($sidecar['job_id'] ?? 0),
            'stored_name' => (string) ($row['stored_name'] ?? ''),
            'error_code' => 'duration_unverified',
        ]);
        return ['ok' => false, 'code' => 'duration_unverified', 'media_id' => $mediaId, 'task_uuid' => $taskUuid];
    }

    $meta = [
        'user_id' => $userId,
        'campaign_id' => $campaignId,
        'status' => 'ready',
        'prompt' => $prompt,
        'prompt_hash' => $hash,
        'model' => RATEB_RUNWARE_MUSIC_AIR,
        'provider' => 'runware',
        'audio_kind' => 'music',
        'task_uuid' => $taskUuid,
        'request_id' => $requestId,
        'media_id' => $mediaId,
        'mime' => $mime,
        'format' => $format,
        'duration_seconds' => $duration,
        'bytes' => strlen($bytes),
        'cost_usd' => $costUsd,
        'job_id' => (int) ($sidecar['job_id'] ?? 0),
        'stored_name' => (string) ($row['stored_name'] ?? ''),
    ];
    if (!rateb_campaign_music_save_sidecar($campaignId, $meta)) {
        return ['ok' => false, 'code' => 'storage', 'media_id' => $mediaId, 'task_uuid' => $taskUuid];
    }

    rateb_campaign_music_record_preview($pdo, $campaign, [
        'user_id' => $userId,
        'campaign_id' => $campaignId,
        'stage' => 'music',
        'provider' => 'runware',
        'model' => RATEB_RUNWARE_MUSIC_AIR,
        'units' => 1,
        'seconds' => (int) max(1, (int) round($duration)),
        'attempt_status' => 'succeeded',
        'cost_basis' => is_numeric($costUsd) ? 'provider_reported' : 'estimated',
        'cost_usd' => is_numeric($costUsd) ? (float) $costUsd : (float) $normalized['estimate_usd'],
        'idempotency_key' => 'preview_music:runware_music:' . $campaignId . ':' . substr($hash, 0, 16),
    ]);

    return [
        'ok' => true,
        'code' => '',
        'media_id' => $mediaId,
        'mime' => $mime,
        'duration_seconds' => $duration,
        'task_uuid' => $taskUuid,
        'reused' => $reusedMedia,
    ];
}

function rateb_campaign_music_bind_job(int $campaignId, int $jobId): void
{
    if ($campaignId < 1 || $jobId < 1) {
        return;
    }
    rateb_campaign_music_with_lock($campaignId, static function () use ($campaignId, $jobId): array {
        $sidecar = rateb_campaign_music_load_sidecar($campaignId);
        if ($sidecar === []) {
            return ['ok' => false, 'code' => 'missing', 'media_id' => 0];
        }
        $sidecar['job_id'] = $jobId;
        rateb_campaign_music_save_sidecar($campaignId, $sidecar);
        return ['ok' => true, 'code' => '', 'media_id' => (int) ($sidecar['media_id'] ?? 0)];
    });
}

/**
 * Verified campaign music for composition. Never falls back to another audio row.
 *
 * @return array<string,mixed>|null
 */
function rateb_campaign_music_audio_for_compose(?PDO $pdo, array $campaign): ?array
{
    $campaignId = (int) ($campaign['id'] ?? 0);
    $sidecar = rateb_campaign_music_load_sidecar($campaignId);
    $mediaId = (int) ($sidecar['media_id'] ?? 0);
    $duration = (float) ($sidecar['duration_seconds'] ?? 0);
    if ($mediaId < 1 || (string) ($sidecar['status'] ?? '') !== 'ready' || $duration <= 0) {
        return null;
    }
    if ((string) ($sidecar['provider'] ?? '') !== 'runware' || (string) ($sidecar['audio_kind'] ?? '') !== 'music') {
        return null;
    }
    if ((string) ($sidecar['model'] ?? '') !== RATEB_RUNWARE_MUSIC_AIR) {
        return null;
    }
    $brief = rateb_campaign_music_load_brief($pdo, $campaign);
    $prompt = rateb_runware_music_prompt_from_brief($brief, $campaign);
    $normalized = rateb_runware_music_normalize_request([
        'prompt' => $prompt,
        'instrumental' => true,
        'campaign_id' => $campaignId,
    ]);
    if (empty($normalized['ok'])) {
        return null;
    }
    $expectedHash = rateb_campaign_music_prompt_hash((string) $normalized['prompt']);
    if ((string) ($sidecar['prompt_hash'] ?? '') !== $expectedHash) {
        return null;
    }
    $row = rateb_campaign_music_load_media($pdo, $campaign, $mediaId);
    if (!is_array($row)) {
        return null;
    }
    $path = rateb_campaign_music_media_file($row);
    $probed = $path !== '' ? rateb_campaign_music_probe_duration($path) : null;
    if ($probed === null) {
        return null;
    }
    if (abs($probed - $duration) > 0.35) {
        return null;
    }
    $row['path'] = $path;
    $row['mime'] = (string) ($sidecar['mime'] ?? $row['mime'] ?? '');
    $row['duration_seconds'] = $probed;
    $row['audio_kind'] = 'music';
    $row['provider'] = 'runware';
    $row['task_uuid'] = (string) ($sidecar['task_uuid'] ?? '');
    $row['media_id'] = $mediaId;
    $row['cost_usd'] = $sidecar['cost_usd'] ?? null;
    return $row;
}
