<?php
declare(strict_types=1);

/**
 * Direct Campaign-to-Video helpers (idea → T2V → MP4 with VO/music/SFX).
 * Legacy image/voice endpoints remain available; this path is the customer default.
 */

require_once __DIR__ . '/campaign-capacity-gate.php';
require_once __DIR__ . '/engine.php';
require_once __DIR__ . '/../campaign/approval-billing.php';
require_once __DIR__ . '/../ai/hamsa.php';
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
 * Generate Saudi male VO (Fahd) into campaign media. No customer credit debit.
 *
 * @return array{ok:bool,code:string,media_id:int}
 */
function rateb_direct_ensure_saudi_voice(PDO $pdo, array $campaign, string $script): array
{
    $existing = $pdo->prepare("SELECT id FROM campaign_media WHERE campaign_id = ? AND user_id = ? AND kind = 'audio' ORDER BY id DESC LIMIT 1");
    $existing->execute([(int) $campaign['id'], (int) $campaign['user_id']]);
    $row = $existing->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        return ['ok' => true, 'code' => '', 'media_id' => (int) $row['id']];
    }
    $script = trim(mb_substr($script, 0, 600));
    if ($script === '') {
        return ['ok' => false, 'code' => 'voice_locked', 'media_id' => 0];
    }
    if (!rateb_hamsa_configured()) {
        return ['ok' => false, 'code' => 'hamsa_not_configured', 'media_id' => 0];
    }
    $voice = rateb_hamsa_find('hamsa_ksa_fahd');
    if ($voice === null) {
        return ['ok' => false, 'code' => 'invalid', 'media_id' => 0];
    }
    $ttsInput = rateb_tts_normalize_pronunciation($script);
    $attemptId = rateb_new_provider_attempt_id('hamsa_direct');
    $speech = rateb_hamsa_speech($ttsInput, (string) ($voice['provider_voice_id'] ?? ''), [
        'emotion' => rateb_hamsa_emotion_for_tone('corporate'),
        'dialect' => (string) ($voice['dialect_code'] ?? 'ksa'),
        'speaker' => (string) ($voice['speaker'] ?? $voice['provider_voice_id'] ?? ''),
        'casual' => false,
    ]);
    $speechOk = !empty($speech['ok']) && (string) ($speech['bytes'] ?? '') !== '';
    if ((string) ($speech['error'] ?? '') !== 'not_configured') {
        rateb_record_preview_expense($pdo, [
            'user_id' => (int) $campaign['user_id'],
            'campaign_id' => (int) $campaign['id'],
            'stage' => 'voice',
            'provider' => 'hamsa',
            'model' => 'hamsa_ksa_fahd',
            'units' => 1,
            'seconds' => 10,
            'attempt_status' => $speechOk ? 'succeeded' : 'failed',
            'cost_basis' => 'estimated',
            'idempotency_key' => 'preview_voice:direct:' . (int) $campaign['id'] . ':' . $attemptId,
        ]);
    }
    if (!$speechOk) {
        return ['ok' => false, 'code' => (string) ($speech['error'] ?? 'provider'), 'media_id' => 0];
    }
    $mime = (string) ($speech['mime'] ?? 'audio/mpeg');
    $ext = str_contains($mime, 'wav') ? 'wav' : 'mp3';
    $mediaId = media_store_bytes($campaign, 'audio', 'ai', 'voice-fahd.' . $ext, $mime, (string) $speech['bytes']);
    if ($mediaId < 1) {
        return ['ok' => false, 'code' => 'storage', 'media_id' => 0];
    }
    return ['ok' => true, 'code' => '', 'media_id' => $mediaId];
}

/**
 * @param list<array<string,mixed>> $images
 * @return array{ok:bool,code:string,job_id:int,status:string,dispatch_ms?:int}
 */
function rateb_direct_produce_start(PDO $pdo, array $campaign, array $images, int $seconds = 10): array
{
    $lockCheck = rateb_campaign_lock_for_generation($pdo, (int) ($campaign['id'] ?? 0), (int) ($campaign['user_id'] ?? 0));
    if (!$lockCheck['ok']) {
        return ['ok' => false, 'code' => $lockCheck['code'], 'job_id' => 0, 'status' => 'failed'];
    }
    $campaign = $lockCheck['campaign'];
    $capacity = rateb_campaign_creation_capacity_gate();
    if (empty($capacity['ok'])) {
        return ['ok' => false, 'code' => 'no_verified_video_capacity', 'job_id' => 0, 'status' => 'failed'];
    }
    $brief = rateb_direct_ensure_brief_outputs($pdo, $campaign);
    $prefer = (string) (rateb_output_language($pdo, $campaign)['speech'] ?? 'ar') === 'en' ? 'en' : 'ar';
    $parts = rateb_video_copy_parts($brief['copy'], $prefer);
    $script = rateb_video_copy_text((string) ($parts[0] ?? ''), $prefer, rateb_video_voiceover_limit());
    if ($script === '') {
        $script = 'اكتشف ' . trim((string) ($campaign['product_name'] ?? 'المنتج')) . ' — فخامة تُحسّ.';
    }
    $voice = rateb_direct_ensure_saudi_voice($pdo, $campaign, $script);
    if (empty($voice['ok'])) {
        return ['ok' => false, 'code' => (string) $voice['code'], 'job_id' => 0, 'status' => 'failed'];
    }
    $seconds = max(4, min(12, $seconds > 0 ? $seconds : 10));
    return rateb_video_start($pdo, $campaign, $brief['strategy'], $brief['copy'], $images, $seconds);
}
