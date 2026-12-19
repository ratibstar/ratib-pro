<?php
declare(strict_types=1);

/**
 * Direct Campaign-to-Video helpers (idea → T2V → MP4 with Runware TTS).
 * Campaign production uses Runware text + xai:tts@0 only. No RATEB or other TTS fallback.
 */

require_once __DIR__ . '/campaign-capacity-gate.php';
require_once __DIR__ . '/engine.php';
require_once __DIR__ . '/campaign-tts.php';
require_once __DIR__ . '/campaign-audio.php';
require_once __DIR__ . '/../campaign/approval-billing.php';

/**
 * Ensure a strategy row exists for direct production.
 * Generated strategy stays draft. Production eligibility is an in-memory marker
 * and is never written as customer approval.
 *
 * @return array{strategy:array,copy:list<array>}
 */
function rateb_direct_ensure_brief_outputs(PDO $pdo, array $campaign): array
{
    $id = (int) $campaign['id'];
    $product = trim((string) ($campaign['product_name'] ?? ''));
    $idea = trim((string) ($campaign['description'] ?? ''));
    if ($product === '') {
        $product = trim((string) ($campaign['title'] ?? 'Product'));
    }
    $strategyJson = json_encode([
        'core_message' => 'Runware campaign script pending',
        'creative_direction' => 'cinematic luxury commercial, premium lighting, real moving product scenes',
        'audience' => (string) ($campaign['target_customer'] ?? ''),
        'objective' => (string) ($campaign['objective'] ?? ''),
        'source' => 'direct_campaign',
        'idea' => mb_substr($idea, 0, 500),
        'product' => $product,
    ], JSON_UNESCAPED_UNICODE);

    $strategy = null;
    $copy = [];
    $rows = $pdo->prepare('SELECT id, output_type, content, approval_status FROM campaign_outputs WHERE campaign_id = ? ORDER BY id DESC');
    $rows->execute([$id]);
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $type = (string) ($row['output_type'] ?? '');
        if ($type === 'strategy' && $strategy === null) {
            $strategy = $row;
        }
        if (function_exists('rateb_copy_types') && in_array($type, rateb_copy_types(), true)) {
            $copy[] = $row;
        }
    }

    if ($strategy === null) {
        $pdo->prepare("INSERT INTO campaign_outputs (campaign_id, output_type, content, approval_status) VALUES (?, 'strategy', ?, 'draft')")
            ->execute([$id, $strategyJson]);
        $strategy = [
            'output_type' => 'strategy',
            'content' => $strategyJson,
            'approval_status' => 'draft',
        ];
    }

    $strategy['production_eligible'] = true;
    return ['strategy' => $strategy, 'copy' => $copy];
}

/**
 * Resolve a documented Runware TTS voice. Never invent a RATEB substitute.
 *
 * @return array{ok:bool,code:string,source:string,gender:string,voice_id:string,error:string,voice?:array<string,mixed>}
 */
function rateb_direct_resolve_voice_request(PDO $pdo, array $campaign, string $source, string $gender, string $voiceId): array
{
    unset($source, $gender);
    $resolved = rateb_campaign_tts_resolve_voice($pdo, $campaign, $voiceId);
    if (empty($resolved['ok'])) {
        return [
            'ok' => false,
            'code' => (string) ($resolved['code'] ?? 'voice_required'),
            'source' => 'runware',
            'gender' => '',
            'voice_id' => (string) ($resolved['voice'] ?? $voiceId),
            'error' => (string) ($resolved['error'] ?? ''),
        ];
    }

    $id = (string) $resolved['voice'];
    return [
        'ok' => true,
        'code' => '',
        'source' => 'runware',
        'gender' => '',
        'voice_id' => $id,
        'error' => '',
        'voice' => [
            'id' => $id,
            'provider' => 'runware',
            'provider_voice_id' => $id,
            'name' => $id,
            'source' => 'runware',
            'model' => RATEB_RUNWARE_TTS_AIR,
            'language' => RATEB_RUNWARE_TTS_DEFAULT_LANGUAGE,
        ],
    ];
}

/**
 * Generate VO through Runware TTS only. Preview path: no customer wallet debit.
 *
 * @param array<string,mixed> $voice
 * @return array{ok:bool,code:string,media_id:int,mime?:string,duration_seconds?:float,task_uuid?:string}
 */
function rateb_direct_ensure_customer_voice(PDO $pdo, array $campaign, string $script, array $voice): array
{
    $voiceId = (string) ($voice['id'] ?? $voice['voice'] ?? '');
    $result = rateb_campaign_tts_ensure_audio($pdo, $campaign, $script, $voiceId);
    return [
        'ok' => !empty($result['ok']),
        'code' => (string) ($result['code'] ?? ($result['ok'] ? '' : 'tts_failed')),
        'media_id' => (int) ($result['media_id'] ?? 0),
        'mime' => (string) ($result['mime'] ?? ''),
        'duration_seconds' => (float) ($result['duration_seconds'] ?? 0),
        'task_uuid' => (string) ($result['task_uuid'] ?? ''),
    ];
}

/**
 * @param list<array<string,mixed>> $images
 * @return array{ok:bool,code:string,job_id:int,status:string,dispatch_ms?:int,error?:string}
 */
function rateb_direct_produce_start(
    PDO $pdo,
    array $campaign,
    array $images,
    int $seconds = 0,
    string $voiceSource = '',
    string $voiceGender = '',
    string $voiceId = '',
    array $sfxCues = []
): array {
    $durationPack = rateb_video_parse_campaign_seconds($seconds);
    if (empty($durationPack['ok'])) {
        return ['ok' => false, 'code' => 'invalid_duration', 'job_id' => 0, 'status' => 'failed'];
    }
    $seconds = (int) $durationPack['seconds'];
    $lockCheck = rateb_campaign_lock_for_generation($pdo, (int) ($campaign['id'] ?? 0), (int) ($campaign['user_id'] ?? 0));
    if (!$lockCheck['ok']) {
        return ['ok' => false, 'code' => $lockCheck['code'], 'job_id' => 0, 'status' => 'failed'];
    }
    $campaign = $lockCheck['campaign'];
    $capacity = rateb_campaign_creation_capacity_gate();
    if (empty($capacity['ok'])) {
        return ['ok' => false, 'code' => 'no_verified_video_capacity', 'job_id' => 0, 'status' => 'failed'];
    }
    $resolved = rateb_direct_resolve_voice_request($pdo, $campaign, $voiceSource, $voiceGender, $voiceId);
    if (empty($resolved['ok']) || !is_array($resolved['voice'] ?? null)) {
        return [
            'ok' => false,
            'code' => (string) ($resolved['code'] ?? 'voice_required'),
            'job_id' => 0,
            'status' => 'failed',
            'error' => (string) ($resolved['error'] ?? ''),
        ];
    }
    $brief = rateb_direct_ensure_brief_outputs($pdo, $campaign);
    $scriptPack = rateb_campaign_tts_ensure_script($pdo, $campaign);
    if (empty($scriptPack['ok'])) {
        return [
            'ok' => false,
            'code' => (string) ($scriptPack['code'] ?? 'ai_failed'),
            'job_id' => 0,
            'status' => 'failed',
            'error' => 'Advertising script generation failed.',
        ];
    }
    $script = (string) $scriptPack['script'];
    if ($scriptPack['copy'] !== []) {
        $brief['copy'] = array_merge($brief['copy'], $scriptPack['copy']);
    }
    foreach ($brief['copy'] as $idx => $copyRow) {
        if (!is_array($copyRow)) {
            continue;
        }
        $brief['copy'][$idx]['production_eligible'] = true;
    }
    $voice = rateb_direct_ensure_customer_voice($pdo, $campaign, $script, $resolved['voice']);
    if (empty($voice['ok'])) {
        return [
            'ok' => false,
            'code' => (string) ($voice['code'] !== '' ? $voice['code'] : 'tts_failed'),
            'job_id' => 0,
            'status' => 'failed',
            'error' => 'Runware TTS failed. Campaign production stopped with no voice fallback.',
        ];
    }
    $started = rateb_video_start($pdo, $campaign, $brief['strategy'], $brief['copy'], $images, $seconds, $sfxCues);
    $jobId = (int) ($started['job_id'] ?? 0);
    if ($jobId > 0) {
        rateb_campaign_tts_bind_job((int) $campaign['id'], $jobId);
        if (function_exists('rateb_campaign_audio_bind_job')) {
            rateb_campaign_audio_bind_job((int) $campaign['id'], $jobId);
        }
    }
    return $started;
}
