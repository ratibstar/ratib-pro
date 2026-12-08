<?php
declare(strict_types=1);

/**
 * Direct Campaign-to-Video helpers (idea → T2V → MP4 with VO/music/SFX).
 * Legacy image/voice endpoints remain available; this path is the customer default.
 */

require_once __DIR__ . '/campaign-capacity-gate.php';
require_once __DIR__ . '/engine.php';
require_once __DIR__ . '/../campaign/approval-billing.php';
require_once __DIR__ . '/../ai/voice-catalog.php';
require_once __DIR__ . '/../ai/hamsa.php';
require_once __DIR__ . '/../ai/easyvoice.php';
require_once __DIR__ . '/../ai/namaa.php';
require_once __DIR__ . '/../ai/sawtak.php';
require_once __DIR__ . '/../ai/tts-pronunciation.php';
require_once __DIR__ . '/../media/library.php';

/**
 * Ensure approved strategy + Arabic ad copy exist so video_start gates pass.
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
    $arLine = 'اكتشف ' . $product . ' — فخامة تُحسّ، وحضور لا يُنسى.';
    $strategyJson = json_encode([
        'core_message' => $arLine,
        'creative_direction' => 'cinematic luxury commercial, premium lighting, real moving product scenes',
        'audience' => (string) ($campaign['target_customer'] ?? ''),
        'objective' => (string) ($campaign['objective'] ?? ''),
        'source' => 'direct_campaign',
        'idea' => mb_substr($idea, 0, 500),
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

    if ($strategy === null || (string) ($strategy['approval_status'] ?? '') !== 'approved') {
        if ($strategy === null) {
            $pdo->prepare("INSERT INTO campaign_outputs (campaign_id, output_type, content, approval_status) VALUES (?, 'strategy', ?, 'approved')")
                ->execute([$id, $strategyJson]);
        } else {
            $pdo->prepare("UPDATE campaign_outputs SET content = ?, approval_status = 'approved' WHERE id = ? AND campaign_id = ?")
                ->execute([$strategyJson, (int) $strategy['id'], $id]);
        }
        $strategy = [
            'output_type' => 'strategy',
            'content' => $strategyJson,
            'approval_status' => 'approved',
        ];
    }

    $approvedCopy = null;
    foreach ($copy as $row) {
        if ((string) ($row['approval_status'] ?? '') === 'approved') {
            $approvedCopy = $row;
            break;
        }
    }
    if ($approvedCopy === null) {
        $copyType = function_exists('rateb_copy_types') ? (rateb_copy_types()[0] ?? 'ad_copy') : 'ad_copy';
        $pdo->prepare("INSERT INTO campaign_outputs (campaign_id, output_type, content, approval_status) VALUES (?, ?, ?, 'approved')")
            ->execute([$id, $copyType, $arLine]);
        $approvedCopy = [
            'output_type' => $copyType,
            'content' => $arLine,
            'approval_status' => 'approved',
        ];
        $copy[] = $approvedCopy;
    }

    return ['strategy' => $strategy, 'copy' => $copy];
}

/**
 * Resolve customer voice selection from POST/brief/saved selection. Never invent a substitute.
 *
 * @return array{ok:bool,code:string,source:string,gender:string,voice_id:string,error:string}
 */
function rateb_direct_resolve_voice_request(PDO $pdo, array $campaign, string $source, string $gender, string $voiceId): array
{
    $source = rateb_voice_catalog_normalize_source($source);
    $gender = rateb_voice_catalog_normalize_gender($gender);
    $voiceId = preg_replace('/[^a-zA-Z0-9_\-.]/', '', $voiceId) ?? '';
    if ($source === '' || $gender === '' || $voiceId === '') {
        $brief = $pdo->prepare('SELECT voice_source, voice_gender, voice_id FROM campaign_briefs WHERE campaign_id = ? AND user_id = ? LIMIT 1');
        $brief->execute([(int) $campaign['id'], (int) $campaign['user_id']]);
        $row = $brief->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            if ($source === '') {
                $source = rateb_voice_catalog_normalize_source($row['voice_source'] ?? '');
            }
            if ($gender === '') {
                $gender = rateb_voice_catalog_normalize_gender($row['voice_gender'] ?? '');
            }
            if ($voiceId === '') {
                $voiceId = preg_replace('/[^a-zA-Z0-9_\-.]/', '', (string) ($row['voice_id'] ?? '')) ?? '';
            }
        }
    }
    if ($source === '' || $gender === '' || $voiceId === '') {
        $stored = rateb_load_voice_selection((int) $campaign['id']);
        if (is_array($stored)) {
            if ($source === '') {
                $source = rateb_voice_catalog_normalize_source($stored['source'] ?? '');
            }
            if ($gender === '') {
                $gender = rateb_voice_catalog_normalize_gender($stored['gender'] ?? '');
            }
            if ($voiceId === '') {
                $voiceId = preg_replace('/[^a-zA-Z0-9_\-.]/', '', (string) ($stored['id'] ?? '')) ?? '';
            }
        }
    }
    $validated = rateb_voice_catalog_validate_selection($source, $gender, $voiceId, true);
    if (!$validated['ok']) {
        return [
            'ok' => false,
            'code' => (string) ($validated['code'] ?? 'voice_required'),
            'source' => $source,
            'gender' => $gender,
            'voice_id' => $voiceId,
            'error' => (string) ($validated['error'] ?? ''),
        ];
    }

    return [
        'ok' => true,
        'code' => '',
        'source' => $source,
        'gender' => $gender,
        'voice_id' => $voiceId,
        'error' => '',
        'voice' => $validated['voice'],
    ];
}

/**
 * Generate VO for the exact customer-selected voice. No silent substitute. Preview path: no customer wallet debit.
 *
 * @param array<string,mixed> $voice
 * @return array{ok:bool,code:string,media_id:int}
 */
function rateb_direct_ensure_customer_voice(PDO $pdo, array $campaign, string $script, array $voice): array
{
    $voiceId = (string) ($voice['id'] ?? '');
    $provider = strtolower((string) ($voice['provider'] ?? ''));
    $source = rateb_voice_catalog_normalize_source($voice['source'] ?? '');
    $gender = rateb_voice_catalog_normalize_gender($voice['gender'] ?? '');
    $stored = rateb_load_voice_selection((int) $campaign['id']);
    if (is_array($stored)) {
        $lockedId = (string) ($stored['id'] ?? '');
        if ($lockedId !== '' && $lockedId !== $voiceId) {
            return ['ok' => false, 'code' => 'voice_locked_selection', 'media_id' => 0];
        }
    }
    $existing = $pdo->prepare("SELECT id FROM campaign_media WHERE campaign_id = ? AND user_id = ? AND kind = 'audio' ORDER BY id DESC LIMIT 1");
    $existing->execute([(int) $campaign['id'], (int) $campaign['user_id']]);
    $row = $existing->fetch(PDO::FETCH_ASSOC);
    if ($row && is_array($stored) && (string) ($stored['id'] ?? '') === $voiceId) {
        return ['ok' => true, 'code' => '', 'media_id' => (int) $row['id']];
    }
    $script = trim(mb_substr($script, 0, 600));
    if ($script === '') {
        return ['ok' => false, 'code' => 'voice_locked', 'media_id' => 0];
    }
    $ttsInput = rateb_tts_normalize_pronunciation($script);
    $providerVoiceId = (string) ($voice['provider_voice_id'] ?? $voiceId);
    $attemptId = rateb_new_provider_attempt_id('direct_' . ($provider !== '' ? $provider : 'voice'));
    $speech = ['ok' => false, 'bytes' => '', 'mime' => '', 'error' => 'provider'];

    if ($provider === 'hamsa') {
        $speech = rateb_hamsa_speech($ttsInput, $providerVoiceId, [
            'emotion' => rateb_hamsa_emotion_for_tone('corporate'),
            'dialect' => (string) ($voice['dialect_code'] ?? 'ksa'),
            'speaker' => (string) ($voice['speaker'] ?? $providerVoiceId),
            'casual' => false,
        ]);
    } elseif ($provider === 'namaa') {
        $speech = rateb_namaa_speech($ttsInput);
    } elseif ($provider === 'easyvoice') {
        $ad = rateb_easyvoice_ad_delivery_defaults();
        $speech = rateb_easyvoice_speech($ttsInput, $voiceId, 'mp3', (float) $ad['speed'], [
            'ev_tone' => (string) $ad['ev_tone'],
            'ev_volume_db' => (float) $ad['ev_volume_db'],
            'prepare_delivery' => false,
        ]);
    } elseif ($provider === 'sawtak') {
        $key = rateb_sawtak_api_key();
        if ($key === '') {
            return ['ok' => false, 'code' => 'sawtak_not_configured', 'media_id' => 0];
        }
        $payload = json_encode([
            'model' => 'arabic-tts-1',
            'input' => $ttsInput,
            'voice' => $voiceId,
            'response_format' => 'wav',
        ], JSON_UNESCAPED_UNICODE);
        $ch = curl_init('https://api.sawtakarabi.ai/v1/audio/speech');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $key],
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_TIMEOUT => 55,
            CURLOPT_CONNECTTIMEOUT => 8,
        ]);
        $audio = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($audio !== false && $http >= 200 && $http < 300 && substr((string) $audio, 0, 4) === 'RIFF') {
            $speech = ['ok' => true, 'bytes' => (string) $audio, 'mime' => 'audio/wav', 'error' => ''];
        } else {
            $speech = ['ok' => false, 'bytes' => '', 'mime' => '', 'error' => 'provider'];
        }
    } else {
        return ['ok' => false, 'code' => 'voice_unavailable', 'media_id' => 0];
    }

    $speechOk = !empty($speech['ok']) && (string) ($speech['bytes'] ?? '') !== '';
    if ((string) ($speech['error'] ?? '') !== 'not_configured') {
        rateb_record_preview_expense($pdo, [
            'user_id' => (int) $campaign['user_id'],
            'campaign_id' => (int) $campaign['id'],
            'stage' => 'voice',
            'provider' => $provider,
            'model' => $voiceId,
            'units' => 1,
            'seconds' => 10,
            'attempt_status' => $speechOk ? 'succeeded' : 'failed',
            'cost_basis' => 'estimated',
            'idempotency_key' => 'preview_voice:direct:' . (int) $campaign['id'] . ':' . $attemptId,
        ]);
    }
    if (!$speechOk) {
        $err = (string) ($speech['error'] ?? 'provider');
        if ($err === 'not_configured') {
            return ['ok' => false, 'code' => $provider . '_not_configured', 'media_id' => 0];
        }

        return ['ok' => false, 'code' => $err !== '' ? $err : 'voice_provider', 'media_id' => 0];
    }
    $mime = (string) ($speech['mime'] ?? 'audio/mpeg');
    $ext = (str_contains($mime, 'wav') || substr((string) $speech['bytes'], 0, 4) === 'RIFF') ? 'wav' : 'mp3';
    $mediaId = media_store_bytes($campaign, 'audio', 'ai', 'voice-' . $voiceId . '.' . $ext, $mime, (string) $speech['bytes']);
    if ($mediaId < 1) {
        return ['ok' => false, 'code' => 'storage', 'media_id' => 0];
    }
    rateb_store_voice_script((int) $campaign['id'], $script);
    rateb_store_voice_selection((int) $campaign['id'], [
        'id' => $voiceId,
        'provider' => $provider,
        'provider_voice_id' => $providerVoiceId,
        'name' => (string) ($voice['name'] ?? $voiceId),
        'gender' => $gender,
        'source' => $source,
        'dialect' => (string) ($voice['dialect'] ?? ''),
    ]);
    $pdo->prepare('UPDATE campaign_briefs SET voice_gender = ?, voice_id = ?, voice_source = ?, updated_at = NOW() WHERE campaign_id = ? AND user_id = ?')
        ->execute([$gender, $voiceId, $source, (int) $campaign['id'], (int) $campaign['user_id']]);

    return ['ok' => true, 'code' => '', 'media_id' => $mediaId];
}

/**
 * @param list<array<string,mixed>> $images
 * @return array{ok:bool,code:string,job_id:int,status:string,dispatch_ms?:int,error?:string}
 */
function rateb_direct_produce_start(
    PDO $pdo,
    array $campaign,
    array $images,
    int $seconds = 10,
    string $voiceSource = '',
    string $voiceGender = '',
    string $voiceId = ''
): array {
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
    $prefer = (string) (rateb_output_language($pdo, $campaign)['speech'] ?? 'ar') === 'en' ? 'en' : 'ar';
    $parts = rateb_video_copy_parts($brief['copy'], $prefer);
    $script = rateb_video_copy_text((string) ($parts[0] ?? ''), $prefer, rateb_video_voiceover_limit());
    if ($script === '') {
        $script = 'اكتشف ' . trim((string) ($campaign['product_name'] ?? 'المنتج')) . ' — فخامة تُحسّ.';
    }
    $voice = rateb_direct_ensure_customer_voice($pdo, $campaign, $script, $resolved['voice']);
    if (empty($voice['ok'])) {
        return ['ok' => false, 'code' => (string) $voice['code'], 'job_id' => 0, 'status' => 'failed'];
    }
    $seconds = max(4, min(12, $seconds > 0 ? $seconds : 10));
    return rateb_video_start($pdo, $campaign, $brief['strategy'], $brief['copy'], $images, $seconds);
}
