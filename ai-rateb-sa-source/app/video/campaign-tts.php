<?php
declare(strict_types=1);

/**
 * Campaign production wiring for Runware TTS (xai:tts@0 / ar-SA).
 *
 * - Script comes from customer-approved Arabic copy, otherwise the existing Runware text path.
 * - Generated copy is stored as draft. Production eligibility is not customer approval.
 * - Audio is generated only through rateb_runware_customer_tts().
 * - No RATEB voices or other TTS vendors.
 * - Duration and MIME are preserved in a sidecar file (campaign_media has no duration column).
 * - Campaign lock covers sidecar read, dispatch, storage, and state transitions.
 * - Uncertain tasks recover with documented getResponse; they are never redispatched.
 * - duration_unverified retries reuse stored audio and do not insert a second media row.
 * - Flags stay default-off. This file does not enable generation or spend.
 */

require_once __DIR__ . '/../ai/runware/customer.php';
require_once __DIR__ . '/../ai/runware/tts.php';
require_once __DIR__ . '/../media/library.php';

function rateb_campaign_tts_is_arabic(string $text): bool
{
    if (function_exists('rateb_voice_text_is_arabic')) {
        return rateb_voice_text_is_arabic($text);
    }
    $text = trim($text);
    if ($text === '') {
        return false;
    }
    $arabic = preg_match_all('/\p{Arabic}/u', $text) ?: 0;
    $latin = preg_match_all('/[A-Za-z]/', $text) ?: 0;
    return $arabic > 0 && $arabic >= $latin;
}

function rateb_campaign_tts_dir(int $campaignId): string
{
    $root = defined('MEDIA_ROOT') ? (string) MEDIA_ROOT : '';
    return rtrim($root, "/\\") . DIRECTORY_SEPARATOR . $campaignId;
}

function rateb_campaign_tts_sidecar_path(int $campaignId): string
{
    return rateb_campaign_tts_dir($campaignId) . DIRECTORY_SEPARATOR . 'runware-tts.json';
}

function rateb_campaign_tts_audio_cache_path(int $campaignId): string
{
    return rateb_campaign_tts_dir($campaignId) . DIRECTORY_SEPARATOR . 'runware-tts.audio';
}

function rateb_campaign_tts_ensure_dir(int $campaignId): bool
{
    $dir = rateb_campaign_tts_dir($campaignId);
    if ($dir === '' || $campaignId < 1) {
        return false;
    }
    return is_dir($dir) || (@mkdir($dir, 0700, true) || is_dir($dir));
}

function rateb_campaign_tts_lock_path(int $campaignId): string
{
    return rateb_campaign_tts_dir($campaignId) . DIRECTORY_SEPARATOR . 'runware-tts.lock';
}

/**
 * Exclusive campaign lock around sidecar read, dispatch, storage, and state transitions.
 *
 * @return mixed
 */
function rateb_campaign_tts_with_lock(int $campaignId, callable $fn)
{
    if ($campaignId < 1 || !rateb_campaign_tts_ensure_dir($campaignId)) {
        return ['ok' => false, 'code' => 'storage', 'media_id' => 0];
    }
    $fh = @fopen(rateb_campaign_tts_lock_path($campaignId), 'c');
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
function rateb_campaign_tts_load_sidecar(int $campaignId): array
{
    $path = rateb_campaign_tts_sidecar_path($campaignId);
    if (!is_file($path)) {
        return [];
    }
    $raw = file_get_contents($path);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($decoded) ? $decoded : [];
}

/** @param array<string,mixed> $meta */
function rateb_campaign_tts_save_sidecar(int $campaignId, array $meta): bool
{
    if (!rateb_campaign_tts_ensure_dir($campaignId)) {
        return false;
    }
    $meta['campaign_id'] = $campaignId;
    $meta['updated_at'] = gmdate('c');
    $json = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        return false;
    }
    return file_put_contents(rateb_campaign_tts_sidecar_path($campaignId), $json, LOCK_EX) !== false;
}

function rateb_campaign_tts_script_hash(string $script, string $voice, string $language = 'ar-SA'): string
{
    return hash('sha256', $language . "\n" . $voice . "\n" . $script);
}

function rateb_campaign_tts_new_uuid(): string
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
 * Resolve a documented xai:tts@0 voice. Never invents a substitute and never assumes eve.
 *
 * @return array{ok:bool,code:string,voice:string,source:string,error:string}
 */
function rateb_campaign_tts_resolve_voice(?PDO $pdo, array $campaign, string $requested = ''): array
{
    $requested = strtolower(preg_replace('/[^a-zA-Z0-9_\-.]/', '', $requested) ?? '');
    $saved = '';
    $campaignId = (int) ($campaign['id'] ?? 0);
    $userId = (int) ($campaign['user_id'] ?? 0);

    if ($pdo instanceof PDO && $campaignId > 0 && $userId > 0) {
        try {
            $brief = $pdo->prepare('SELECT voice_id FROM campaign_briefs WHERE campaign_id = ? AND user_id = ? LIMIT 1');
            $brief->execute([$campaignId, $userId]);
            $row = $brief->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $saved = strtolower(preg_replace('/[^a-zA-Z0-9_\-.]/', '', (string) ($row['voice_id'] ?? '')) ?? '');
            }
        } catch (Throwable $e) {
            $saved = '';
        }
    }
    if ($saved === '' && isset($GLOBALS['RATEB_CAMPAIGN_TTS_SAVED_VOICE']) && is_string($GLOBALS['RATEB_CAMPAIGN_TTS_SAVED_VOICE'])) {
        $saved = strtolower(trim($GLOBALS['RATEB_CAMPAIGN_TTS_SAVED_VOICE']));
    }

    // Request is the live UI identifier. Saved is the same identifier previously chosen on the campaign.
    // Environment RATEB_RUNWARE_TTS_VOICE and schema default eve are never silent substitutes.
    $candidates = [
        'request' => $requested,
        'saved' => $saved,
    ];
    foreach ($candidates as $source => $voice) {
        if ($voice === '' || $voice === 'auto') {
            continue;
        }
        if (!rateb_runware_tts_is_documented_voice($voice)) {
            if ($source === 'request') {
                return [
                    'ok' => false,
                    'code' => 'invalid_voice',
                    'voice' => $voice,
                    'source' => $source,
                    'error' => 'Choose a documented Runware TTS voice. RATEB and other vendor voices are not used.',
                ];
            }
            continue;
        }
        return ['ok' => true, 'code' => '', 'voice' => $voice, 'source' => $source, 'error' => ''];
    }

    return [
        'ok' => false,
        'code' => 'voice_required',
        'voice' => '',
        'source' => '',
        'error' => 'Choose a documented Runware TTS voice before production. No automatic voice is selected.',
    ];
}

function rateb_campaign_tts_approved_script_from_pdo(?PDO $pdo, array $campaign): string
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_TTS_APPROVED_SCRIPT']) && is_callable($GLOBALS['RATEB_CAMPAIGN_TTS_APPROVED_SCRIPT'])) {
        $script = (string) ($GLOBALS['RATEB_CAMPAIGN_TTS_APPROVED_SCRIPT'])($campaign);
        return trim($script);
    }
    if (!$pdo instanceof PDO) {
        return '';
    }
    $campaignId = (int) ($campaign['id'] ?? 0);
    if ($campaignId < 1) {
        return '';
    }
    try {
        if (function_exists('rateb_voice_script')) {
            $script = rateb_voice_script($pdo, $campaignId, 'ar');
            if ($script !== '') {
                return $script;
            }
        }
        $stmt = $pdo->prepare('SELECT output_type, content, approval_status FROM campaign_outputs WHERE campaign_id = ? AND approval_status = ? ORDER BY id DESC');
        $stmt->execute([$campaignId, 'approved']);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (function_exists('rateb_voice_script_from_rows')) {
            return rateb_voice_script_from_rows($rows, 'ar');
        }
        foreach ($rows as $row) {
            $type = (string) ($row['output_type'] ?? '');
            if (!in_array($type, ['short_ad', 'ad_copy', 'headline', 'call_to_action'], true)) {
                continue;
            }
            $line = trim(preg_replace('/\s+/u', ' ', (string) ($row['content'] ?? '')) ?? '');
            if ($line !== '') {
                return mb_substr($line, 0, 600);
            }
        }
    } catch (Throwable $e) {
        return '';
    }
    return '';
}

/**
 * @param array<string,mixed> $resp
 */
function rateb_campaign_tts_script_from_text_result(array $resp): string
{
    $result = is_array($resp['result'] ?? null) ? $resp['result'] : [];
    $json = is_array($result['json'] ?? null) ? $result['json'] : [];
    foreach (['short_ad', 'ad_copy', 'headline', 'call_to_action', 'script', 'text'] as $key) {
        $value = $json[$key] ?? null;
        if (is_array($value)) {
            $value = $value['ar'] ?? '';
        }
        if (is_string($value) && trim($value) !== '') {
            return trim(mb_substr($value, 0, 600));
        }
    }
    $text = trim((string) ($result['text'] ?? ''));
    if ($text !== '' && $text[0] !== '{') {
        return trim(mb_substr($text, 0, 600));
    }
    return '';
}

/**
 * Generate the Arabic advertising script through the approved Runware text path.
 *
 * @return array{ok:bool,code:string,script:string,source:string,public?:string}
 */
function rateb_campaign_tts_generate_script(array $campaign): array
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_TTS_TEXT']) && is_callable($GLOBALS['RATEB_CAMPAIGN_TTS_TEXT'])) {
        $mocked = ($GLOBALS['RATEB_CAMPAIGN_TTS_TEXT'])($campaign);
        if (!is_array($mocked)) {
            return ['ok' => false, 'code' => 'ai_failed', 'script' => '', 'source' => 'runware_text'];
        }
        $script = trim((string) ($mocked['script'] ?? rateb_campaign_tts_script_from_text_result($mocked)));
        if (empty($mocked['ok']) || $script === '' || !rateb_campaign_tts_is_arabic($script)) {
            return [
                'ok' => false,
                'code' => (string) ($mocked['code'] ?? 'ai_failed'),
                'script' => '',
                'source' => 'runware_text',
                'public' => (string) ($mocked['public'] ?? ''),
            ];
        }
        return ['ok' => true, 'code' => '', 'script' => $script, 'source' => 'runware_text'];
    }

    $userId = (int) ($campaign['user_id'] ?? 0);
    $product = trim((string) ($campaign['product_name'] ?? $campaign['title'] ?? ''));
    $idea = trim((string) ($campaign['description'] ?? ''));
    $system = 'You are RATEB. Return one JSON object only with keys short_ad, headline, call_to_action. Each value is one or two short Arabic sentences for a spoken advertisement. Do not invent a price, date, city, audience, or channel.';
    $prompt = "Write Arabic advertising copy for this campaign.\nProduct: {$product}\nIdea: {$idea}";
    $requestId = 'campaign_text_' . (int) ($campaign['id'] ?? 0) . '_' . substr(hash('sha256', $product . "\n" . $idea), 0, 16);
    $resp = rateb_runware_customer_generate('text', [
        'user_id' => $userId,
        'system' => $system,
        'prompt' => $prompt,
        'tier' => 'default',
        'request_id' => $requestId,
    ]);
    if (empty($resp['ok'])) {
        return [
            'ok' => false,
            'code' => (string) ($resp['code'] ?? 'ai_failed'),
            'script' => '',
            'source' => 'runware_text',
            'public' => (string) ($resp['public'] ?? ''),
        ];
    }
    $script = rateb_campaign_tts_script_from_text_result($resp);
    if ($script === '' || !rateb_campaign_tts_is_arabic($script)) {
        return ['ok' => false, 'code' => 'invalid_output', 'script' => '', 'source' => 'runware_text'];
    }
    return ['ok' => true, 'code' => '', 'script' => $script, 'source' => 'runware_text'];
}

function rateb_campaign_tts_store_generated_copy(?PDO $pdo, array $campaign, string $script): void
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_TTS_SAVE_COPY']) && is_callable($GLOBALS['RATEB_CAMPAIGN_TTS_SAVE_COPY'])) {
        ($GLOBALS['RATEB_CAMPAIGN_TTS_SAVE_COPY'])($campaign, $script, 'draft');
        return;
    }
    if (!$pdo instanceof PDO) {
        return;
    }
    $campaignId = (int) ($campaign['id'] ?? 0);
    if ($campaignId < 1 || $script === '') {
        return;
    }
    try {
        $pdo->prepare("INSERT INTO campaign_outputs (campaign_id, output_type, content, approval_status) VALUES (?, 'short_ad', ?, 'draft')")
            ->execute([$campaignId, $script]);
    } catch (Throwable $e) {
        // Production continues with the in-memory script marked production_eligible by the caller.
    }
}

/** @deprecated Use rateb_campaign_tts_store_generated_copy(); generated copy is never customer-approved here. */
function rateb_campaign_tts_store_approved_copy(?PDO $pdo, array $campaign, string $script): void
{
    rateb_campaign_tts_store_generated_copy($pdo, $campaign, $script);
}

/**
 * @return array{ok:bool,code:string,script:string,source:string,copy:list<array<string,mixed>>}
 */
function rateb_campaign_tts_ensure_script(?PDO $pdo, array $campaign): array
{
    $approved = rateb_campaign_tts_approved_script_from_pdo($pdo, $campaign);
    if ($approved !== '' && rateb_campaign_tts_is_arabic($approved)) {
        return [
            'ok' => true,
            'code' => '',
            'script' => trim(mb_substr($approved, 0, 600)),
            'source' => 'approved_copy',
            'copy' => [[
                'output_type' => 'short_ad',
                'content' => $approved,
                'approval_status' => 'approved',
            ]],
        ];
    }

    $campaignId = (int) ($campaign['id'] ?? 0);
    if ($campaignId > 0) {
        $sidecar = rateb_campaign_tts_load_sidecar($campaignId);
        $pending = trim((string) ($sidecar['production_script'] ?? ''));
        if ($pending !== '' && rateb_campaign_tts_is_arabic($pending)) {
            return [
                'ok' => true,
                'code' => '',
                'script' => trim(mb_substr($pending, 0, 600)),
                'source' => 'production_draft',
                'copy' => [[
                    'output_type' => 'short_ad',
                    'content' => $pending,
                    'approval_status' => 'draft',
                    'production_eligible' => true,
                ]],
            ];
        }
    }

    $generated = rateb_campaign_tts_generate_script($campaign);
    if (empty($generated['ok'])) {
        return [
            'ok' => false,
            'code' => (string) ($generated['code'] ?? 'ai_failed'),
            'script' => '',
            'source' => 'runware_text',
            'copy' => [],
        ];
    }
    $script = (string) $generated['script'];
    rateb_campaign_tts_store_generated_copy($pdo, $campaign, $script);
    $campaignId = (int) ($campaign['id'] ?? 0);
    if ($campaignId > 0) {
        $sidecar = rateb_campaign_tts_load_sidecar($campaignId);
        $sidecar['production_script'] = $script;
        $sidecar['production_eligible'] = true;
        rateb_campaign_tts_save_sidecar($campaignId, $sidecar);
    }
    return [
        'ok' => true,
        'code' => '',
        'script' => $script,
        'source' => 'runware_text',
        'copy' => [[
            'output_type' => 'short_ad',
            'content' => $script,
            'approval_status' => 'draft',
            'production_eligible' => true,
        ]],
    ];
}

function rateb_campaign_tts_probe_duration(string $path): ?float
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_TTS_PROBE']) && is_callable($GLOBALS['RATEB_CAMPAIGN_TTS_PROBE'])) {
        $value = ($GLOBALS['RATEB_CAMPAIGN_TTS_PROBE'])($path);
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
function rateb_campaign_tts_store_media(array $campaign, string $originalName, string $mime, string $bytes): array
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_TTS_STORE']) && is_callable($GLOBALS['RATEB_CAMPAIGN_TTS_STORE'])) {
        $stored = ($GLOBALS['RATEB_CAMPAIGN_TTS_STORE'])($campaign, $originalName, $mime, $bytes);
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
function rateb_campaign_tts_load_media(?PDO $pdo, array $campaign, int $mediaId): ?array
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_TTS_LOAD_MEDIA']) && is_callable($GLOBALS['RATEB_CAMPAIGN_TTS_LOAD_MEDIA'])) {
        $row = ($GLOBALS['RATEB_CAMPAIGN_TTS_LOAD_MEDIA'])($campaign, $mediaId);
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

function rateb_campaign_tts_media_file(array $row): string
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_TTS_MEDIA_PATH']) && is_callable($GLOBALS['RATEB_CAMPAIGN_TTS_MEDIA_PATH'])) {
        return (string) ($GLOBALS['RATEB_CAMPAIGN_TTS_MEDIA_PATH'])($row);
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
    $path = rateb_campaign_tts_dir($campaignId) . DIRECTORY_SEPARATOR . $name;
    return is_file($path) ? $path : '';
}

function rateb_campaign_tts_record_preview(?PDO $pdo, array $campaign, array $entry): void
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_TTS_RECORD_EXPENSE']) && is_callable($GLOBALS['RATEB_CAMPAIGN_TTS_RECORD_EXPENSE'])) {
        ($GLOBALS['RATEB_CAMPAIGN_TTS_RECORD_EXPENSE'])($campaign, $entry);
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
function rateb_campaign_tts_call(array $params): array
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_TTS_CALL']) && is_callable($GLOBALS['RATEB_CAMPAIGN_TTS_CALL'])) {
        $mocked = ($GLOBALS['RATEB_CAMPAIGN_TTS_CALL'])($params);
        return is_array($mocked) ? $mocked : ['ok' => false, 'code' => 'provider', 'provider' => 'runware'];
    }
    return rateb_runware_customer_tts($params);
}

/**
 * Recover an uncertain TTS task. Never submits a new paid audioInference request.
 *
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function rateb_campaign_tts_recover(array $params): array
{
    if (isset($GLOBALS['RATEB_CAMPAIGN_TTS_RECOVER']) && is_callable($GLOBALS['RATEB_CAMPAIGN_TTS_RECOVER'])) {
        $mocked = ($GLOBALS['RATEB_CAMPAIGN_TTS_RECOVER'])($params);
        return is_array($mocked) ? $mocked : ['ok' => false, 'code' => 'provider_uncertain', 'status' => 'processing'];
    }
    if (!function_exists('rateb_runware_customer_tts_recover')) {
        require_once __DIR__ . '/../ai/runware/customer.php';
    }
    return rateb_runware_customer_tts_recover($params);
}

/**
 * Generate, validate, store, and associate campaign TTS audio.
 *
 * @return array{ok:bool,code:string,media_id:int,mime?:string,duration_seconds?:float,task_uuid?:string,job_id?:int,reused?:bool}
 */
function rateb_campaign_tts_ensure_audio(?PDO $pdo, array $campaign, string $script, string $voice): array
{
    $campaignId = (int) ($campaign['id'] ?? 0);
    $userId = (int) ($campaign['user_id'] ?? 0);
    $script = trim(mb_substr($script, 0, 600));
    $voice = strtolower(trim($voice));

    if ($campaignId < 1 || $userId < 1) {
        return ['ok' => false, 'code' => 'tenant_required', 'media_id' => 0];
    }
    if ($script === '' || !rateb_campaign_tts_is_arabic($script)) {
        return ['ok' => false, 'code' => 'voice_locked', 'media_id' => 0];
    }
    if (!rateb_runware_tts_is_documented_voice($voice)) {
        return ['ok' => false, 'code' => 'invalid_voice', 'media_id' => 0];
    }

    $locked = rateb_campaign_tts_with_lock($campaignId, static function () use ($pdo, $campaign, $script, $voice): array {
        return rateb_campaign_tts_ensure_audio_locked($pdo, $campaign, $script, $voice);
    });
    return is_array($locked) ? $locked : ['ok' => false, 'code' => 'storage', 'media_id' => 0];
}

/**
 * @param array<string,mixed> $sidecar
 * @return array<string,mixed>
 */
function rateb_campaign_tts_preserve_production_meta(array $sidecar, array $meta): array
{
    foreach (['production_script', 'production_eligible', 'job_id'] as $key) {
        if (!array_key_exists($key, $meta) && array_key_exists($key, $sidecar)) {
            $meta[$key] = $sidecar[$key];
        }
    }
    return $meta;
}

/**
 * @return array{ok:bool,code:string,bytes?:string,mime?:string,format?:string,cost_usd?:mixed,task_uuid?:string}
 */
function rateb_campaign_tts_accept_audio_result(array $tts, string $fallbackUuid): array
{
    $ok = !empty($tts['ok']);
    $code = (string) ($tts['code'] ?? ($ok ? '' : 'provider'));
    if (!$ok) {
        return ['ok' => false, 'code' => $code !== '' ? $code : 'tts_failed', 'task_uuid' => $fallbackUuid];
    }
    $result = is_array($tts['result'] ?? null) ? $tts['result'] : [];
    $bytes = (string) ($result['bytes'] ?? '');
    $format = strtoupper((string) ($result['format'] ?? RATEB_RUNWARE_TTS_DEFAULT_FORMAT));
    $mime = (string) ($result['mime'] ?? rateb_runware_tts_mime_for_format($format));
    $valid = rateb_runware_tts_validate_audio_bytes($bytes, $format);
    if (empty($valid['ok'])) {
        return ['ok' => false, 'code' => 'invalid_audio', 'task_uuid' => $fallbackUuid];
    }
    return [
        'ok' => true,
        'code' => '',
        'bytes' => $bytes,
        'mime' => (string) ($valid['mime'] ?? $mime),
        'format' => (string) ($valid['format'] ?? $format),
        'cost_usd' => $result['cost_usd'] ?? null,
        'task_uuid' => (string) ($result['task_uuid'] ?? $fallbackUuid),
    ];
}

/**
 * Generate, validate, store, and associate campaign TTS audio.
 * Caller must hold the campaign lock.
 *
 * @return array{ok:bool,code:string,media_id:int,mime?:string,duration_seconds?:float,task_uuid?:string,job_id?:int,reused?:bool}
 */
function rateb_campaign_tts_ensure_audio_locked(?PDO $pdo, array $campaign, string $script, string $voice): array
{
    $campaignId = (int) ($campaign['id'] ?? 0);
    $userId = (int) ($campaign['user_id'] ?? 0);
    $script = trim(mb_substr($script, 0, 600));
    $voice = strtolower(trim($voice));
    $language = RATEB_RUNWARE_TTS_DEFAULT_LANGUAGE;

    $hash = rateb_campaign_tts_script_hash($script, $voice, $language);
    $sidecar = rateb_campaign_tts_load_sidecar($campaignId);
    $sameTake = ((string) ($sidecar['script_hash'] ?? '') === $hash)
        && ((string) ($sidecar['voice'] ?? '') === $voice)
        && ((string) ($sidecar['language'] ?? '') === $language);

    if ($sameTake && (string) ($sidecar['status'] ?? '') === 'ready' && (float) ($sidecar['duration_seconds'] ?? 0) > 0) {
        $mediaId = (int) ($sidecar['media_id'] ?? 0);
        $row = rateb_campaign_tts_load_media($pdo, $campaign, $mediaId);
        if (is_array($row) && (int) ($row['campaign_id'] ?? 0) === $campaignId) {
            return [
                'ok' => true,
                'code' => '',
                'media_id' => $mediaId,
                'mime' => (string) ($sidecar['mime'] ?? $row['mime'] ?? ''),
                'duration_seconds' => (float) ($sidecar['duration_seconds'] ?? 0),
                'task_uuid' => (string) ($sidecar['task_uuid'] ?? ''),
                'job_id' => (int) ($sidecar['job_id'] ?? 0),
                'reused' => true,
            ];
        }
    }

    $cachedBytes = '';
    $cachePath = rateb_campaign_tts_audio_cache_path($campaignId);
    $status = (string) ($sidecar['status'] ?? '');
    if ($sameTake && is_file($cachePath) && in_array($status, ['validated', 'ready', 'duration_unverified'], true)) {
        $cached = file_get_contents($cachePath);
        if (is_string($cached) && $cached !== '') {
            $cachedBytes = $cached;
        }
    }

    $existingMediaId = $sameTake ? (int) ($sidecar['media_id'] ?? 0) : 0;
    if ($cachedBytes === '' && $existingMediaId > 0 && in_array($status, ['validated', 'ready', 'duration_unverified'], true)) {
        $existingRow = rateb_campaign_tts_load_media($pdo, $campaign, $existingMediaId);
        if (is_array($existingRow)) {
            $existingPath = rateb_campaign_tts_media_file($existingRow);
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
        $taskUuid = rateb_campaign_tts_new_uuid();
    }
    $requestId = 'campaign_tts_' . $campaignId . '_' . substr($hash, 0, 24);

    $mime = (string) ($sidecar['mime'] ?? 'audio/mpeg');
    $format = (string) ($sidecar['format'] ?? 'MP3');
    $bytes = $cachedBytes;
    $costUsd = $sidecar['cost_usd'] ?? null;
    $uncertainStates = ['submitting', 'uncertain'];

    if ($bytes === '' && $sameTake && in_array($status, $uncertainStates, true) && $taskUuid !== '') {
        $recovered = rateb_campaign_tts_recover([
            'user_id' => $userId,
            'task_uuid' => $taskUuid,
            'request_id' => (string) ($sidecar['request_id'] ?? $requestId),
            'campaign_id' => $campaignId,
        ]);
        $accepted = rateb_campaign_tts_accept_audio_result($recovered, $taskUuid);
        if (empty($accepted['ok'])) {
            $recoverCode = (string) ($accepted['code'] ?? 'provider_uncertain');
            $stillUncertain = in_array($recoverCode, ['provider_uncertain', 'timeout', 'connection_lost', 'customer_live_dispatch_disarmed'], true)
                || (string) ($recovered['status'] ?? '') === 'processing';
            rateb_campaign_tts_save_sidecar($campaignId, rateb_campaign_tts_preserve_production_meta($sidecar, array_merge($sidecar, [
                'user_id' => $userId,
                'status' => $stillUncertain ? 'uncertain' : 'failed',
                'script' => $script,
                'script_hash' => $hash,
                'voice' => $voice,
                'language' => $language,
                'task_uuid' => $taskUuid,
                'request_id' => $requestId,
                'error_code' => $stillUncertain ? 'provider_uncertain' : ($recoverCode !== '' ? $recoverCode : 'tts_failed'),
                'provider' => 'runware',
                'model' => RATEB_RUNWARE_TTS_AIR,
            ])));
            return [
                'ok' => false,
                'code' => $stillUncertain ? 'provider_uncertain' : ($recoverCode !== '' ? $recoverCode : 'tts_failed'),
                'media_id' => 0,
                'task_uuid' => $taskUuid,
            ];
        }
        $bytes = (string) $accepted['bytes'];
        $mime = (string) $accepted['mime'];
        $format = (string) $accepted['format'];
        $costUsd = $accepted['cost_usd'] ?? $costUsd;
        $taskUuid = (string) ($accepted['task_uuid'] ?? $taskUuid);
        if (!rateb_campaign_tts_ensure_dir($campaignId) || file_put_contents($cachePath, $bytes, LOCK_EX) === false) {
            return ['ok' => false, 'code' => 'storage', 'media_id' => 0, 'task_uuid' => $taskUuid];
        }
        rateb_campaign_tts_save_sidecar($campaignId, rateb_campaign_tts_preserve_production_meta($sidecar, [
            'user_id' => $userId,
            'status' => 'validated',
            'script' => $script,
            'script_hash' => $hash,
            'voice' => $voice,
            'language' => $language,
            'model' => RATEB_RUNWARE_TTS_AIR,
            'provider' => 'runware',
            'audio_kind' => 'tts',
            'task_uuid' => $taskUuid,
            'request_id' => $requestId,
            'mime' => $mime,
            'format' => $format,
            'cost_usd' => $costUsd,
            'job_id' => (int) ($sidecar['job_id'] ?? 0),
            'media_id' => $existingMediaId,
        ]));
        $sidecar = rateb_campaign_tts_load_sidecar($campaignId);
    }

    if ($bytes === '' && $sameTake && $status === 'failed') {
        return [
            'ok' => false,
            'code' => (string) ($sidecar['error_code'] ?? 'tts_failed'),
            'media_id' => 0,
            'task_uuid' => $taskUuid,
        ];
    }

    if ($bytes === '') {
        if ($sameTake && in_array($status, $uncertainStates, true)) {
            return ['ok' => false, 'code' => 'provider_uncertain', 'media_id' => 0, 'task_uuid' => $taskUuid];
        }
        rateb_campaign_tts_save_sidecar($campaignId, rateb_campaign_tts_preserve_production_meta($sidecar, [
            'user_id' => $userId,
            'status' => 'submitting',
            'script' => $script,
            'script_hash' => $hash,
            'voice' => $voice,
            'language' => $language,
            'model' => RATEB_RUNWARE_TTS_AIR,
            'provider' => 'runware',
            'audio_kind' => 'tts',
            'task_uuid' => $taskUuid,
            'request_id' => $requestId,
            'job_id' => (int) ($sidecar['job_id'] ?? 0),
            'media_id' => 0,
        ]));

        $tts = rateb_campaign_tts_call([
            'user_id' => $userId,
            'text' => $script,
            'voice' => $voice,
            'language' => $language,
            'output_format' => RATEB_RUNWARE_TTS_DEFAULT_FORMAT,
            'task_uuid' => $taskUuid,
            'request_id' => $requestId,
            'campaign_id' => $campaignId,
        ]);
        $accepted = rateb_campaign_tts_accept_audio_result($tts, $taskUuid);
        if (empty($accepted['ok'])) {
            $code = (string) ($accepted['code'] ?? 'tts_failed');
            $uncertain = in_array($code, [
                'provider_uncertain',
                'timeout',
                'connection_lost',
                'duplicate_attempt',
                'already_dispatched',
                'retry_blocked',
                'already_settled',
            ], true);
            rateb_campaign_tts_save_sidecar($campaignId, rateb_campaign_tts_preserve_production_meta($sidecar, array_merge($sidecar, [
                'user_id' => $userId,
                'status' => $uncertain ? 'uncertain' : 'failed',
                'script_hash' => $hash,
                'voice' => $voice,
                'language' => $language,
                'task_uuid' => $taskUuid,
                'request_id' => $requestId,
                'error_code' => $uncertain ? 'provider_uncertain' : ($code !== '' ? $code : 'tts_failed'),
                'provider' => 'runware',
                'model' => RATEB_RUNWARE_TTS_AIR,
            ])));
            $ttsChars = rateb_runware_tts_char_count($script);
            rateb_campaign_tts_record_preview($pdo, $campaign, [
                'user_id' => $userId,
                'campaign_id' => $campaignId,
                'stage' => 'voice',
                'provider' => 'runware',
                'model' => RATEB_RUNWARE_TTS_AIR,
                'units' => $ttsChars,
                'attempt_status' => 'failed',
                'cost_basis' => 'estimated',
                'cost_usd' => rateb_runware_tts_estimate_usd($script),
                'idempotency_key' => 'preview_voice:runware_tts:' . $campaignId . ':' . substr($hash, 0, 16),
            ]);
            return [
                'ok' => false,
                'code' => $uncertain ? 'provider_uncertain' : ($code !== '' ? $code : 'tts_failed'),
                'media_id' => 0,
                'task_uuid' => $taskUuid,
            ];
        }

        $bytes = (string) $accepted['bytes'];
        $mime = (string) $accepted['mime'];
        $format = (string) $accepted['format'];
        $costUsd = $accepted['cost_usd'] ?? null;
        $taskUuid = (string) ($accepted['task_uuid'] ?? $taskUuid);
        if (!rateb_campaign_tts_ensure_dir($campaignId) || file_put_contents($cachePath, $bytes, LOCK_EX) === false) {
            return ['ok' => false, 'code' => 'storage', 'media_id' => 0, 'task_uuid' => $taskUuid];
        }
        rateb_campaign_tts_save_sidecar($campaignId, rateb_campaign_tts_preserve_production_meta($sidecar, [
            'user_id' => $userId,
            'status' => 'validated',
            'script' => $script,
            'script_hash' => $hash,
            'voice' => $voice,
            'language' => $language,
            'model' => RATEB_RUNWARE_TTS_AIR,
            'provider' => 'runware',
            'audio_kind' => 'tts',
            'task_uuid' => $taskUuid,
            'request_id' => $requestId,
            'mime' => $mime,
            'format' => $format,
            'cost_usd' => $costUsd,
            'job_id' => (int) ($sidecar['job_id'] ?? 0),
            'media_id' => 0,
        ]));
        $sidecar = rateb_campaign_tts_load_sidecar($campaignId);
    }

    $ext = match ($mime) {
        'audio/wav', 'audio/x-wav' => 'wav',
        'audio/ogg' => 'ogg',
        'audio/flac' => 'flac',
        default => 'mp3',
    };
    $mediaId = $existingMediaId;
    $row = $mediaId > 0 ? (rateb_campaign_tts_load_media($pdo, $campaign, $mediaId) ?? []) : [];
    $reusedMedia = $mediaId > 0 && $row !== [];
    if (!$reusedMedia) {
        $stored = rateb_campaign_tts_store_media($campaign, 'voice-runware-tts.' . $ext, $mime, $bytes);
        if (empty($stored['ok']) || (int) ($stored['media_id'] ?? 0) < 1) {
            return ['ok' => false, 'code' => 'storage', 'media_id' => 0, 'task_uuid' => $taskUuid];
        }
        $mediaId = (int) $stored['media_id'];
        $row = is_array($stored['row'] ?? null) ? $stored['row'] : (rateb_campaign_tts_load_media($pdo, $campaign, $mediaId) ?? []);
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
    $path = rateb_campaign_tts_media_file($row);
    if ($path === '' && is_file($cachePath)) {
        $path = $cachePath;
    }
    $duration = $path !== '' ? rateb_campaign_tts_probe_duration($path) : null;
    if ($duration === null) {
        rateb_campaign_tts_save_sidecar($campaignId, rateb_campaign_tts_preserve_production_meta($sidecar, [
            'user_id' => $userId,
            'campaign_id' => $campaignId,
            'status' => 'duration_unverified',
            'script' => $script,
            'script_hash' => $hash,
            'voice' => $voice,
            'language' => $language,
            'model' => RATEB_RUNWARE_TTS_AIR,
            'provider' => 'runware',
            'audio_kind' => 'tts',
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
        ]));
        return ['ok' => false, 'code' => 'duration_unverified', 'media_id' => $mediaId, 'task_uuid' => $taskUuid];
    }

    $meta = rateb_campaign_tts_preserve_production_meta($sidecar, [
        'user_id' => $userId,
        'campaign_id' => $campaignId,
        'status' => 'ready',
        'script' => $script,
        'script_hash' => $hash,
        'voice' => $voice,
        'language' => $language,
        'model' => RATEB_RUNWARE_TTS_AIR,
        'provider' => 'runware',
        'audio_kind' => 'tts',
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
    ]);
    if (!rateb_campaign_tts_save_sidecar($campaignId, $meta)) {
        return ['ok' => false, 'code' => 'storage', 'media_id' => $mediaId, 'task_uuid' => $taskUuid];
    }

    $ttsChars = rateb_runware_tts_char_count($script);
    rateb_campaign_tts_record_preview($pdo, $campaign, [
        'user_id' => $userId,
        'campaign_id' => $campaignId,
        'stage' => 'voice',
        'provider' => 'runware',
        'model' => RATEB_RUNWARE_TTS_AIR,
        'units' => $ttsChars,
        'seconds' => (int) max(1, (int) round($duration)),
        'attempt_status' => 'succeeded',
        'cost_basis' => is_numeric($costUsd) ? 'provider_reported' : 'estimated',
        'cost_usd' => is_numeric($costUsd) ? (float) $costUsd : rateb_runware_tts_estimate_usd($script),
        'idempotency_key' => 'preview_voice:runware_tts:' . $campaignId . ':' . substr($hash, 0, 16),
    ]);

    if ($pdo instanceof PDO) {
        try {
            $pdo->prepare('UPDATE campaign_briefs SET voice_id = ?, voice_source = ?, updated_at = NOW() WHERE campaign_id = ? AND user_id = ?')
                ->execute([$voice, 'runware', $campaignId, $userId]);
        } catch (Throwable $e) {
            // Brief update is best-effort; sidecar remains the production source of truth.
        }
    }

    return [
        'ok' => true,
        'code' => '',
        'media_id' => $mediaId,
        'mime' => $mime,
        'duration_seconds' => $duration,
        'task_uuid' => $taskUuid,
        'job_id' => (int) ($meta['job_id'] ?? 0),
        'reused' => $reusedMedia,
    ];
}

function rateb_campaign_tts_bind_job(int $campaignId, int $jobId): void
{
    if ($campaignId < 1 || $jobId < 1) {
        return;
    }
    rateb_campaign_tts_with_lock($campaignId, static function () use ($campaignId, $jobId): array {
        $sidecar = rateb_campaign_tts_load_sidecar($campaignId);
        if ($sidecar === []) {
            return ['ok' => false, 'code' => 'missing', 'media_id' => 0];
        }
        $sidecar['job_id'] = $jobId;
        rateb_campaign_tts_save_sidecar($campaignId, $sidecar);
        return ['ok' => true, 'code' => '', 'media_id' => (int) ($sidecar['media_id'] ?? 0)];
    });
}

/**
 * Verified campaign TTS audio for composition. Never falls back to another audio row.
 *
 * @return array<string,mixed>|null
 */
function rateb_campaign_tts_audio_for_compose(?PDO $pdo, array $campaign): ?array
{
    $campaignId = (int) ($campaign['id'] ?? 0);
    $sidecar = rateb_campaign_tts_load_sidecar($campaignId);
    $mediaId = (int) ($sidecar['media_id'] ?? 0);
    $duration = (float) ($sidecar['duration_seconds'] ?? 0);
    if ($mediaId < 1 || (string) ($sidecar['status'] ?? '') !== 'ready' || $duration <= 0) {
        return null;
    }
    if ((string) ($sidecar['provider'] ?? '') !== 'runware' || (string) ($sidecar['audio_kind'] ?? '') !== 'tts') {
        return null;
    }
    $row = rateb_campaign_tts_load_media($pdo, $campaign, $mediaId);
    if (!is_array($row)) {
        return null;
    }
    $path = rateb_campaign_tts_media_file($row);
    $probed = $path !== '' ? rateb_campaign_tts_probe_duration($path) : null;
    if ($probed === null) {
        return null;
    }
    if (abs($probed - $duration) > 0.35) {
        return null;
    }
    $row['mime'] = (string) ($sidecar['mime'] ?? $row['mime'] ?? '');
    $row['duration_seconds'] = $probed;
    $row['sidecar_duration_seconds'] = $duration;
    $row['job_id'] = (int) ($sidecar['job_id'] ?? 0);
    $row['audio_kind'] = 'tts';
    $row['provider'] = 'runware';
    $row['task_uuid'] = (string) ($sidecar['task_uuid'] ?? '');
    $row['media_id'] = $mediaId;
    return $row;
}
