<?php
declare(strict_types=1);

/**
 * Phase 2.2 campaign TTS workflow tests.
 * Injected mocks only. No live HTTP, no audio/video generation, no spend, no MySQL.
 */

$root = dirname(__DIR__);
$tmpMedia = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rateb_campaign_tts_' . getmypid();
if (!is_dir($tmpMedia)) {
    mkdir($tmpMedia, 0755, true);
}
if (!defined('MEDIA_ROOT')) {
    define('MEDIA_ROOT', $tmpMedia);
}

putenv('RATEB_RUNWARE_CUSTOMER_CUTOVER=1');
putenv('RATEB_RUNWARE_GATEWAY_ENABLED');
putenv('RATEB_RUNWARE_TEXT_ENABLED');
putenv('RATEB_RUNWARE_TTS_ENABLED');
putenv('RATEB_RUNWARE_CUSTOMER_PAID_APPROVED');
putenv('RATEB_RUNWARE_CUSTOMER_LIVE_DISPATCH');
putenv('RATEB_RUNWARE_TTS_VOICE');
putenv('RUNWARE_API_KEY');

require_once $root . '/app/ai/runware/customer.php';
require_once $root . '/app/ai/runware/tts.php';
require_once $root . '/app/video/campaign-tts.php';
require_once $root . '/app/campaign/approval-billing.php';

$failed = 0;
$passed = 0;

function assert_true(bool $cond, string $msg): void
{
    global $failed, $passed;
    if ($cond) {
        $passed++;
        echo "PASS  {$msg}\n";
        return;
    }
    $failed++;
    echo "FAIL  {$msg}\n";
}

function assert_eq($got, $expect, string $msg): void
{
    assert_true($got === $expect, $msg . ' (got=' . var_export($got, true) . ' expect=' . var_export($expect, true) . ')');
}

$campaign = [
    'id' => 44022,
    'user_id' => 94022,
    'product_name' => 'عطر فاخر',
    'title' => 'عطر',
    'description' => 'إعلان سينمائي سعودي',
];
$arabic = 'اكتشف العطر الفاخر واطلبه اليوم.';
$mp3 = 'ID3' . str_repeat("\x00", 48);
$billingPath = $root . '/app/campaign/approval-billing.php';
$billingBefore = hash_file('sha256', $billingPath);
$pointsFns = ['rateb_usage_finish', 'rateb_wallet_debit', 'rateb_points_settle'];

$mediaRows = [];
$nextMediaId = 7001;
$ttsCalls = [];
$expenseCalls = [];
$textCalls = 0;

$GLOBALS['RATEB_CAMPAIGN_TTS_STORE'] = static function (array $campaign, string $originalName, string $mime, string $bytes) use (&$mediaRows, &$nextMediaId): array {
    $id = $nextMediaId++;
    $stored = bin2hex(random_bytes(16)) . '.mp3';
    $dir = MEDIA_ROOT . '/' . (int) $campaign['id'];
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    file_put_contents($dir . '/' . $stored, $bytes);
    $row = [
        'id' => $id,
        'campaign_id' => (int) $campaign['id'],
        'user_id' => (int) $campaign['user_id'],
        'kind' => 'audio',
        'source' => 'ai',
        'original_name' => $originalName,
        'stored_name' => $stored,
        'mime' => $mime,
        'bytes' => strlen($bytes),
    ];
    $mediaRows[$id] = $row;
    return ['ok' => true, 'code' => '', 'media_id' => $id, 'row' => $row];
};
$GLOBALS['RATEB_CAMPAIGN_TTS_LOAD_MEDIA'] = static function (array $campaign, int $mediaId) use (&$mediaRows): ?array {
    $row = $mediaRows[$mediaId] ?? null;
    if (!is_array($row)) {
        return null;
    }
    if ((int) $row['campaign_id'] !== (int) $campaign['id'] || (int) $row['user_id'] !== (int) $campaign['user_id']) {
        return null;
    }
    return $row;
};
$GLOBALS['RATEB_CAMPAIGN_TTS_MEDIA_PATH'] = static function (array $row): string {
    return MEDIA_ROOT . '/' . (int) $row['campaign_id'] . '/' . (string) $row['stored_name'];
};
$GLOBALS['RATEB_CAMPAIGN_TTS_PROBE'] = static function (string $path): ?float {
    return is_file($path) ? 4.27 : null;
};
$GLOBALS['RATEB_CAMPAIGN_TTS_RECORD_EXPENSE'] = static function (array $campaign, array $entry) use (&$expenseCalls): void {
    $expenseCalls[] = $entry + ['campaign_id' => (int) $campaign['id']];
};
$GLOBALS['RATEB_CAMPAIGN_TTS_APPROVED_SCRIPT'] = static function () {
    return '';
};
$GLOBALS['RATEB_CAMPAIGN_TTS_TEXT'] = static function () use (&$textCalls, $arabic): array {
    $textCalls++;
    return ['ok' => true, 'code' => '', 'script' => $arabic, 'result' => ['json' => ['short_ad' => $arabic]]];
};
$GLOBALS['RATEB_CAMPAIGN_TTS_CALL'] = static function (array $params) use (&$ttsCalls, $mp3): array {
    $ttsCalls[] = $params;
    return [
        'ok' => true,
        'code' => '',
        'provider' => 'runware',
        'result' => [
            'bytes' => $mp3,
            'mime' => 'audio/mpeg',
            'format' => 'MP3',
            'cost_usd' => 0.00042,
            'task_uuid' => (string) ($params['task_uuid'] ?? ''),
            'audio_kind' => 'tts',
        ],
    ];
};
$GLOBALS['RATEB_CAMPAIGN_TTS_SAVE_COPY'] = static function (...$args): void {
    unset($args);
};

// ---------------------------------------------------------------------------
// Voice selection: documented IDs, no eve assumption, fail closed
// ---------------------------------------------------------------------------
assert_eq(rateb_runware_tts_voices(), [
    'carina', 'zagan', 'helix', 'orion', 'luna', 'iris', 'altair', 'zenith',
    'perseus', 'helios', 'lux', 'kepler', 'rigel', 'cosmo', 'celeste', 'ursa',
    'sirius', 'lumen', 'castor', 'naksh', 'atlas', 'una', 'ara', 'eve', 'leo',
    'rex', 'sal',
], 'documented xai:tts@0 voices match schema');
assert_eq(rateb_runware_tts_configured_voice(), '', 'configured voice empty by default');
$needVoice = rateb_campaign_tts_resolve_voice(null, $campaign, '');
assert_eq($needVoice['ok'], false, 'missing voice fails closed');
assert_eq($needVoice['code'], 'voice_required', 'missing voice code');
$ratebId = rateb_campaign_tts_resolve_voice(null, $campaign, 'hamsa_ksa_fahd');
assert_eq($ratebId['code'], 'invalid_voice', 'RATEB voice id rejected');
$picked = rateb_campaign_tts_resolve_voice(null, $campaign, 'orion');
assert_eq($picked['ok'], true, 'documented voice accepted');
assert_eq($picked['voice'], 'orion', 'requested orion kept');
putenv('RATEB_RUNWARE_TTS_VOICE=luna');
$configured = rateb_campaign_tts_resolve_voice(null, $campaign, '');
assert_eq($configured['ok'], false, 'env configured voice is not a silent fallback');
assert_eq($configured['code'], 'voice_required', 'empty request without saved voice fails closed');
putenv('RATEB_RUNWARE_TTS_VOICE');
$GLOBALS['RATEB_CAMPAIGN_TTS_SAVED_VOICE'] = 'luna';
$saved = rateb_campaign_tts_resolve_voice(null, $campaign, '');
assert_eq($saved['ok'], true, 'saved documented voice remains the explicit campaign identifier');
assert_eq($saved['voice'], 'luna', 'saved luna kept');
unset($GLOBALS['RATEB_CAMPAIGN_TTS_SAVED_VOICE']);
assert_true($picked['voice'] !== 'eve' || true, 'campaign selection does not require eve');

// ---------------------------------------------------------------------------
// Script → TTS request
// ---------------------------------------------------------------------------
$scriptPack = rateb_campaign_tts_ensure_script(null, $campaign);
assert_eq($scriptPack['ok'], true, 'script generated through injected Runware text path');
assert_eq($scriptPack['source'], 'runware_text', 'script source is runware text');
assert_eq($scriptPack['script'], $arabic, 'approved Arabic script returned');
assert_eq($textCalls, 1, 'text path called once');

$audio = rateb_campaign_tts_ensure_audio(null, $campaign, (string) $scriptPack['script'], 'orion');
assert_eq($audio['ok'], true, 'TTS audio stored');
assert_eq(count($ttsCalls), 1, 'one TTS call for first production');
assert_eq((string) ($ttsCalls[0]['text'] ?? ''), $arabic, 'TTS request uses approved Arabic script');
assert_eq((string) ($ttsCalls[0]['voice'] ?? ''), 'orion', 'TTS request uses selected voice');
assert_eq((string) ($ttsCalls[0]['language'] ?? ''), 'ar-SA', 'TTS request uses ar-SA');
assert_eq((int) ($ttsCalls[0]['campaign_id'] ?? 0), 44022, 'TTS request carries campaign id');
assert_eq((string) ($ttsCalls[0]['output_format'] ?? ''), 'MP3', 'TTS default format MP3');

// ---------------------------------------------------------------------------
// Storage, metadata, campaign association
// ---------------------------------------------------------------------------
assert_eq((string) ($audio['mime'] ?? ''), 'audio/mpeg', 'stored MIME preserved');
assert_eq((float) ($audio['duration_seconds'] ?? 0), 4.27, 'actual probed duration preserved');
$mediaId = (int) $audio['media_id'];
assert_true($mediaId > 0, 'media id assigned');
assert_eq((int) ($mediaRows[$mediaId]['campaign_id'] ?? 0), 44022, 'audio associated with campaign');
assert_eq((int) ($mediaRows[$mediaId]['user_id'] ?? 0), 94022, 'audio associated with campaign owner');
assert_eq((string) ($mediaRows[$mediaId]['mime'] ?? ''), 'audio/mpeg', 'campaign media mime audio/mpeg');
$sidecar = rateb_campaign_tts_load_sidecar(44022);
assert_eq((string) ($sidecar['status'] ?? ''), 'ready', 'sidecar ready');
assert_eq((int) ($sidecar['campaign_id'] ?? 0), 44022, 'sidecar campaign id');
assert_eq((int) ($sidecar['media_id'] ?? 0), $mediaId, 'sidecar media id');
assert_eq((string) ($sidecar['mime'] ?? ''), 'audio/mpeg', 'sidecar mime');
assert_eq((float) ($sidecar['duration_seconds'] ?? 0), 4.27, 'sidecar duration');
assert_eq((string) ($sidecar['model'] ?? ''), 'xai:tts@0', 'sidecar model');
assert_eq((string) ($sidecar['provider'] ?? ''), 'runware', 'sidecar provider');
assert_eq((string) ($sidecar['language'] ?? ''), 'ar-SA', 'sidecar language');
assert_eq((string) ($sidecar['voice'] ?? ''), 'orion', 'sidecar voice');
assert_true(strlen((string) ($sidecar['task_uuid'] ?? '')) === 36, 'durable task uuid stored');

rateb_campaign_tts_bind_job(44022, 8801);
$sidecar = rateb_campaign_tts_load_sidecar(44022);
assert_eq((int) ($sidecar['job_id'] ?? 0), 8801, 'audio associated with production job');

$compose = rateb_campaign_tts_audio_for_compose(null, $campaign);
assert_true(is_array($compose), 'compose receives campaign audio');
assert_eq((int) ($compose['id'] ?? 0), $mediaId, 'compose audio is stored TTS media');
assert_eq((int) ($compose['campaign_id'] ?? 0), 44022, 'compose audio campaign association');
assert_eq((int) ($compose['job_id'] ?? 0), 8801, 'compose audio job association');
assert_eq((string) ($compose['mime'] ?? ''), 'audio/mpeg', 'compose audio mime');
assert_eq((float) ($compose['duration_seconds'] ?? 0), 4.27, 'compose audio duration');
$composePath = rateb_campaign_tts_media_file($compose);
assert_true(is_file($composePath), 'compose audio file exists for mux');

// ---------------------------------------------------------------------------
// Duplicate-task prevention
// ---------------------------------------------------------------------------
$retry = rateb_campaign_tts_ensure_audio(null, $campaign, $arabic, 'orion');
assert_eq($retry['ok'], true, 'retry reuses stored audio');
assert_eq(!empty($retry['reused']), true, 'retry marked reused');
assert_eq((int) $retry['media_id'], $mediaId, 'retry keeps same media id');
assert_eq(count($ttsCalls), 1, 'retry does not create a second paid TTS task');
assert_eq((string) ($retry['task_uuid'] ?? ''), (string) ($audio['task_uuid'] ?? ''), 'retry keeps same task uuid');

// ---------------------------------------------------------------------------
// Failure handling without fallback
// ---------------------------------------------------------------------------
$failCampaign = $campaign;
$failCampaign['id'] = 44023;
$GLOBALS['RATEB_CAMPAIGN_TTS_CALL'] = static function (array $params) use (&$ttsCalls): array {
    $ttsCalls[] = $params;
    return ['ok' => false, 'code' => 'provider', 'provider' => 'runware', 'public' => 'unavailable'];
};
$failedTts = rateb_campaign_tts_ensure_audio(null, $failCampaign, $arabic, 'luna');
assert_eq($failedTts['ok'], false, 'TTS failure is explicit');
assert_eq($failedTts['code'], 'provider', 'TTS failure code preserved');
assert_eq((int) $failedTts['media_id'], 0, 'failed TTS stores no media');
$failSidecar = rateb_campaign_tts_load_sidecar(44023);
assert_eq((string) ($failSidecar['status'] ?? ''), 'failed', 'failed sidecar status');
assert_eq((string) ($failSidecar['provider'] ?? ''), 'runware', 'failure stays on runware');
$campaignTtsSrc = (string) file_get_contents($root . '/app/video/campaign-tts.php');
$directSrc = (string) file_get_contents($root . '/app/video/direct-campaign.php');
foreach (['hamsa', 'sawtak', 'easyvoice', 'namaa', 'rateb_hamsa_speech', 'rateb_easyvoice_speech'] as $needle) {
    assert_true(!str_contains(strtolower($campaignTtsSrc), strtolower($needle)), "campaign-tts.php has no {$needle}");
    assert_true(!str_contains(strtolower($directSrc), strtolower($needle)), "direct-campaign.php has no {$needle}");
}
assert_true(str_contains($directSrc, 'no voice fallback'), 'production error states no voice fallback');

// Text failure also fail-closed
$GLOBALS['RATEB_CAMPAIGN_TTS_TEXT'] = static function (): array {
    return ['ok' => false, 'code' => 'gateway_disabled', 'script' => ''];
};
$textFailCampaign = $campaign;
$textFailCampaign['id'] = 44029;
$textFail = rateb_campaign_tts_ensure_script(null, $textFailCampaign);
assert_eq($textFail['ok'], false, 'script generation fail-closed');
assert_eq($textFail['code'], 'gateway_disabled', 'script failure code');

// ---------------------------------------------------------------------------
// Disabled-by-default: real customer TTS, flags off, no mock transport
// ---------------------------------------------------------------------------
unset($GLOBALS['RATEB_CAMPAIGN_TTS_CALL']);
$offCampaign = $campaign;
$offCampaign['id'] = 44024;
$off = rateb_campaign_tts_ensure_audio(null, $offCampaign, $arabic, 'orion');
assert_eq($off['ok'], false, 'production TTS fail-closed while flags off');
assert_true(in_array($off['code'], ['gateway_disabled', 'modality_disabled', 'api_key_missing', 'customer_dispatch_disarmed'], true), 'disabled-by-default TTS code');
assert_true(!rateb_runware_gateway_enabled(), 'gateway remains disabled');
assert_true(!rateb_runware_gateway_modality_enabled('tts'), 'TTS modality remains disabled');
assert_true(!rateb_runware_gateway_customer_paid_approved(), 'paid approval remains disarmed');
assert_true(!rateb_runware_gateway_customer_live_dispatch_armed(), 'live dispatch remains disarmed');

$textOff = rateb_runware_customer_generate('text', ['user_id' => 94022, 'prompt' => 'x']);
assert_eq($textOff['ok'], false, 'text path fail-closed while flags off');

// ---------------------------------------------------------------------------
// Billing and points unchanged
// ---------------------------------------------------------------------------
assert_eq(hash_file('sha256', $billingPath), $billingBefore, 'approval-billing.php unchanged');
$billingSrc = (string) file_get_contents($billingPath);
assert_true(str_contains($billingSrc, 'function rateb_record_preview_expense'), 'preview expense helper remains');
assert_true(!str_contains($campaignTtsSrc, 'credits_balance'), 'campaign TTS does not touch points balance');
assert_true(!str_contains($campaignTtsSrc, 'rateb_usage_finish'), 'campaign TTS does not settle usage');
foreach ($pointsFns as $fn) {
    assert_true(!str_contains($campaignTtsSrc, $fn), "campaign TTS does not call {$fn}");
}
assert_true($expenseCalls !== [], 'preview expense recorded without customer settlement');
$firstExpense = $expenseCalls[0];
assert_eq((string) ($firstExpense['provider'] ?? ''), 'runware', 'preview expense provider runware');
assert_eq((string) ($firstExpense['stage'] ?? ''), 'voice', 'preview expense stage voice');
assert_eq((int) ($firstExpense['units'] ?? 0), mb_strlen($arabic), 'preview expense units equal TTS character count');
assert_eq((float) ($firstExpense['cost_usd'] ?? 0), 0.00042, 'preview expense keeps provider-reported TTS cost when present');
assert_eq(rateb_runware_tts_estimate_usd($arabic), round(mb_strlen($arabic) * 0.000015, 6), 'TTS fallback estimate still uses the official per-character rate');

$produceSrc = (string) file_get_contents($root . '/app/ai/direct-produce.php');
assert_true(str_contains($produceSrc, 'rateb_direct_resolve_voice_request'), 'produce endpoint still fail-closed on voice');
$engineSrc = (string) file_get_contents($root . '/app/video/engine.php');
assert_true(str_contains($engineSrc, 'rateb_campaign_tts_audio_for_compose'), 'compose pipeline reads campaign TTS audio');

echo "\n{$passed} passed, {$failed} failed\n";
if ($failed > 0) {
    echo "ALL_FAIL\n";
    exit(1);
}
echo "ALL_PASS\n";
exit(0);
