<?php
declare(strict_types=1);

/**
 * Runware TTS unit tests. No live HTTP, no audio generation, no spend.
 */

$root = dirname(__DIR__);
$tmpMedia = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rateb_runware_tts_' . getmypid();
if (!is_dir($tmpMedia)) {
    mkdir($tmpMedia, 0755, true);
}
if (!defined('MEDIA_ROOT')) {
    define('MEDIA_ROOT', $tmpMedia);
}

putenv('RATEB_RUNWARE_CUSTOMER_CUTOVER=1');
putenv('RATEB_RUNWARE_GATEWAY_ENABLED');
putenv('RATEB_RUNWARE_TTS_ENABLED');
putenv('RATEB_RUNWARE_CUSTOMER_PAID_APPROVED');
putenv('RATEB_RUNWARE_CUSTOMER_LIVE_DISPATCH');
putenv('RUNWARE_API_KEY');

require_once $root . '/app/ai/runware/registry.php';
require_once $root . '/app/ai/runware/gateway.php';
require_once $root . '/app/ai/runware/transport.php';
require_once $root . '/app/ai/runware/customer.php';
require_once $root . '/app/ai/runware/tts.php';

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

$userA = 930001;
$arabic = 'اكتشف العطر الفاخر واطلبه اليوم.';
$mp3 = "ID3" . str_repeat("\x00", 32);
$mp3b64 = base64_encode($mp3);

// ---------------------------------------------------------------------------
// Registry + disabled by default
// ---------------------------------------------------------------------------
$resolved = rateb_runware_registry_resolve('tts', 'default');
assert_eq($resolved['ok'], true, 'tts registry resolves');
assert_eq((string) ($resolved['model']['air_id'] ?? ''), 'xai:tts@0', 'tts AIR is xai:tts@0');
assert_eq((float) ($resolved['model']['hard_ceiling_usd'] ?? 0), 0.10, 'tts ceiling is 0.10');
assert_true(!rateb_runware_registry_is_voice_modality('tts'), 'tts is not a reserved RATEB voice alias');
assert_true(rateb_runware_registry_is_voice_modality('voice'), 'voice alias stays reserved');
assert_true(!rateb_runware_gateway_modality_enabled('tts'), 'TTS modality disabled by default');
assert_true(!rateb_runware_gateway_enabled(), 'gateway disabled by default');
assert_true(!rateb_runware_gateway_customer_live_dispatch_armed(), 'live dispatch disarmed by default');

$off = rateb_runware_customer_tts(['user_id' => $userA, 'text' => $arabic, 'voice' => 'orion']);
assert_eq($off['ok'], false, 'customer TTS fail-closed while flags off');
assert_eq($off['provider'], 'runware', 'TTS provider is runware');
assert_true(in_array($off['code'], ['gateway_disabled', 'modality_disabled', 'api_key_missing', 'customer_dispatch_disarmed'], true), 'TTS disabled-by-default code');

$voice = rateb_runware_customer_generate('voice', ['user_id' => $userA, 'text' => $arabic]);
assert_eq($voice['code'], 'voice_reserved', 'voice alias does not enter Runware TTS');
$speech = rateb_runware_customer_generate('speech', ['user_id' => $userA, 'text' => $arabic]);
assert_eq($speech['code'], 'voice_reserved', 'speech alias does not enter Runware TTS');

// ---------------------------------------------------------------------------
// Request structure and ar-SA handling
// ---------------------------------------------------------------------------
assert_eq(rateb_runware_transport_build_tts(['text' => $arabic, 'task_uuid' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'], ['air_id' => 'xai:tts@0'])['code'], 'voice_required', 'missing TTS voice fails closed');
$built = rateb_runware_transport_build_tts(
    [
        'text' => $arabic,
        'voice' => 'orion',
        'task_uuid' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
    ],
    ['air_id' => 'xai:tts@0']
);
assert_eq($built['ok'], true, 'tts payload builds');
$task = $built['payload'][0] ?? [];
assert_eq((string) ($task['taskType'] ?? ''), 'audioInference', 'tts taskType audioInference');
assert_eq((string) ($task['model'] ?? ''), 'xai:tts@0', 'tts model AIR');
assert_eq((string) ($task['speech']['text'] ?? ''), $arabic, 'tts speech.text');
assert_eq((string) ($task['speech']['voice'] ?? ''), 'orion', 'explicit documented voice kept');
assert_eq((string) ($task['speech']['language'] ?? ''), 'ar-SA', 'tts default language ar-SA');
assert_eq(!empty($task['includeCost']), true, 'tts includeCost true');
assert_eq((string) ($task['outputType'] ?? ''), 'base64Data', 'tts outputType base64Data');
assert_eq((string) ($task['outputFormat'] ?? ''), 'MP3', 'tts outputFormat MP3');
assert_true(!isset($task['positivePrompt']), 'tts does not send music/SFX prompt fields');
assert_true(!isset($task['duration']), 'tts does not send SFX duration');

$explicit = rateb_runware_transport_build_tts(
    ['text' => $arabic, 'language' => 'ar-SA', 'voice' => 'orion'],
    ['air_id' => 'xai:tts@0']
);
assert_eq((string) ($explicit['payload'][0]['speech']['language'] ?? ''), 'ar-SA', 'explicit ar-SA kept');
assert_eq((string) ($explicit['payload'][0]['speech']['voice'] ?? ''), 'orion', 'allowed voice kept');

assert_eq(rateb_runware_transport_build_tts(['text' => $arabic, 'voice' => 'orion', 'language' => 'ar'], ['air_id' => 'xai:tts@0'])['code'], 'unsupported_language', 'bare ar rejected');
assert_eq(rateb_runware_transport_build_tts(['text' => $arabic, 'voice' => 'orion', 'language' => 'en-US'], ['air_id' => 'xai:tts@0'])['code'], 'unsupported_language', 'unsupported language rejected');
assert_eq(rateb_runware_transport_build_tts(['text' => $arabic, 'voice' => 'fahd'], ['air_id' => 'xai:tts@0'])['code'], 'invalid_voice', 'RATEB voice id rejected');
assert_eq(rateb_runware_transport_build_tts(['text' => ''], ['air_id' => 'xai:tts@0'])['code'], 'missing_text', 'empty text rejected');

$tooLong = str_repeat('ا', 7000);
assert_eq(rateb_runware_transport_build_tts(['text' => $tooLong, 'voice' => 'orion'], ['air_id' => 'xai:tts@0'])['code'], 'over_ceiling', 'character estimate over ceiling rejected');
assert_true(rateb_runware_tts_estimate_usd('abcd') === round(4 * 0.000015, 6), 'estimate uses official per-character rate');

// ---------------------------------------------------------------------------
// Response parsing, MIME/type, cost ceiling
// ---------------------------------------------------------------------------
$okJson = [
    'data' => [[
        'taskType' => 'audioInference',
        'taskUUID' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
        'audioUUID' => '0a3b0434-192e-4745-8ec9-4de77b731c6c',
        'audioBase64Data' => $mp3b64,
        'cost' => 0.00042,
        'outputFormat' => 'MP3',
    ]],
];
$parsed = rateb_runware_transport_parse_result('tts', $okJson, 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 0.10);
assert_eq($parsed['ok'], true, 'valid tts response parses');
assert_eq((string) ($parsed['result']['mime'] ?? ''), 'audio/mpeg', 'parsed mime audio/mpeg');
assert_eq((string) ($parsed['result']['format'] ?? ''), 'MP3', 'parsed format MP3');
assert_eq((string) ($parsed['result']['audio_kind'] ?? ''), 'tts', 'parsed audio_kind tts');
assert_eq(($parsed['result']['native_video_audio'] ?? true), false, 'tts is not native video audio');
assert_true(strlen((string) ($parsed['result']['bytes'] ?? '')) > 16, 'parsed audio bytes present');
assert_eq((float) ($parsed['result']['cost_usd'] ?? 0), 0.00042, 'returned cost recorded');

$wav = 'RIFF' . pack('V', 36) . 'WAVEfmt ' . str_repeat("\x00", 24);
assert_eq(rateb_runware_tts_validate_audio_bytes($wav, 'WAV')['mime'] ?? '', 'audio/wav', 'WAV bytes validate');
assert_eq(rateb_runware_tts_validate_audio_bytes('OggS' . str_repeat('x', 20), 'OGG')['mime'] ?? '', 'audio/ogg', 'OGG bytes validate');
assert_eq(rateb_runware_tts_validate_audio_bytes('fLaC' . str_repeat('x', 20), 'FLAC')['mime'] ?? '', 'audio/flac', 'FLAC bytes validate');
assert_eq(rateb_runware_tts_validate_audio_bytes('not-audio-bytes!!!!', 'MP3')['code'] ?? '', 'invalid_audio', 'non-audio bytes rejected');
assert_eq(rateb_runware_tts_validate_audio_bytes($wav, 'MP3')['code'] ?? '', 'invalid_audio', 'WAV bytes rejected as MP3');

$badAudio = $okJson;
$badAudio['data'][0]['audioBase64Data'] = base64_encode('not-an-mp3-file!!!!');
assert_eq(rateb_runware_transport_parse_result('tts', $badAudio, 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 0.10)['code'], 'invalid_audio', 'invalid audio payload rejected');

$urlOnly = $okJson;
unset($urlOnly['data'][0]['audioBase64Data']);
$urlOnly['data'][0]['audioURL'] = 'https://am.runware.ai/audio/mock.mp3';
assert_eq(rateb_runware_transport_parse_result('tts', $urlOnly, 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 0.10)['code'], 'empty_audio', 'URL-only TTS is not accepted without validated bytes');

$over = $okJson;
$over['data'][0]['cost'] = 0.25;
assert_eq(rateb_runware_transport_parse_result('tts', $over, 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 0.10)['code'], 'cost_ceiling', 'returned cost above ceiling rejected');
$missingCost = $okJson;
unset($missingCost['data'][0]['cost']);
assert_eq(rateb_runware_transport_parse_result('tts', $missingCost, 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 0.10)['code'], 'missing_cost', 'missing cost rejected');

$langErr = ['data' => [], 'errors' => [['code' => 'invalidParameter', 'message' => 'Invalid language', 'parameter' => 'speech.language']]];
assert_eq(rateb_runware_transport_parse_result('tts', $langErr, 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 0.10)['code'], 'unsupported_language', 'provider language error mapped');
$voiceErr = ['data' => [], 'errors' => [['code' => 'invalidParameter', 'message' => 'Invalid voice', 'parameter' => 'speech.voice']]];
assert_eq(rateb_runware_transport_parse_result('tts', $voiceErr, 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 0.10)['code'], 'invalid_voice', 'provider voice error mapped');
$timeoutErr = ['data' => [], 'errors' => [['code' => 'timeoutProvider', 'message' => 'timeout']]];
assert_eq(rateb_runware_transport_parse_result('tts', $timeoutErr, 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 0.10)['code'], 'timeout', 'provider timeout mapped');
$provErr = ['data' => [], 'errors' => [['code' => 'providerError', 'message' => 'upstream failed']]];
assert_eq(rateb_runware_transport_parse_result('tts', $provErr, 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 0.10)['code'], 'provider', 'provider failure mapped');

// ---------------------------------------------------------------------------
// Mocked dispatch path — still no live network
// ---------------------------------------------------------------------------
putenv('RATEB_RUNWARE_GATEWAY_ENABLED=1');
putenv('RATEB_RUNWARE_TTS_ENABLED=1');
putenv('RATEB_RUNWARE_CUSTOMER_PAID_APPROVED=1');
putenv('RATEB_RUNWARE_CUSTOMER_LIVE_DISPATCH=1');
putenv('RUNWARE_API_KEY=test-key-not-for-production-use');

$GLOBALS['RATEB_RUNWARE_TRANSPORT_HTTP'] = static function (string $url, array $body, int $timeout) use ($mp3b64) {
    unset($url, $timeout);
    $task = is_array($body[0] ?? null) ? $body[0] : [];
    if ((string) ($task['model'] ?? '') !== 'xai:tts@0' || (string) ($task['taskType'] ?? '') !== 'audioInference') {
        return ['ok' => false, 'code' => 'unexpected_task'];
    }
    return [
        'ok' => true,
        'code' => '',
        'http' => 200,
        'json' => ['data' => [[
            'taskType' => 'audioInference',
            'taskUUID' => (string) ($task['taskUUID'] ?? ''),
            'audioUUID' => '0a3b0434-192e-4745-8ec9-4de77b731c6c',
            'audioBase64Data' => $mp3b64,
            'cost' => 0.00042,
            'outputFormat' => 'MP3',
        ]]],
    ];
};

$live = rateb_runware_customer_tts([
    'user_id' => $userA,
    'text' => $arabic,
    'voice' => 'orion',
    'language' => 'ar-SA',
]);
assert_eq($live['ok'], true, 'mocked TTS dispatch succeeds');
assert_eq((string) ($live['result']['mime'] ?? ''), 'audio/mpeg', 'mocked TTS mime');
assert_eq((string) ($live['audio_kind'] ?? ''), 'tts', 'helper labels audio_kind tts');

$GLOBALS['RATEB_RUNWARE_TRANSPORT_HTTP'] = static function () {
    return ['ok' => false, 'code' => 'timeout', 'http' => 0];
};
$timed = rateb_runware_customer_transport_dispatch('tts', [
    'user_id' => $userA,
    'text' => $arabic,
    'voice' => 'orion',
    'request_id' => 'tts_timeout_1',
], ['user_id' => $userA, 'air_id' => 'xai:tts@0', 'ceiling_usd' => 0.10, 'estimate_usd' => 0.001]);
assert_eq($timed['code'], 'provider_uncertain', 'TTS timeout maps to provider_uncertain');

// No fallback to RATEB / other providers
$ttsSrc = (string) file_get_contents($root . '/app/ai/runware/tts.php');
$customerSrc = (string) file_get_contents($root . '/app/ai/runware/customer.php');
$voiceSrc = (string) file_get_contents($root . '/app/ai/voice.php');
$directSrc = (string) file_get_contents($root . '/app/video/direct-campaign.php');
foreach (['hamsa', 'sawtak', 'easyvoice', 'namaa', 'rateb_hamsa_speech', 'rateb_easyvoice_speech'] as $needle) {
    assert_true(!str_contains(strtolower($ttsSrc), strtolower($needle)), "tts.php has no {$needle}");
    assert_true(!str_contains($customerSrc, $needle), "customer.php TTS path has no {$needle}");
}
assert_true(!str_contains($voiceSrc, 'rateb_runware_customer_tts'), 'legacy voice.php stays off Runware TTS');
assert_true(str_contains($directSrc, 'rateb_campaign_tts_ensure_audio') || str_contains($directSrc, 'rateb_runware_customer_tts'), 'campaign production wired to Runware TTS');
$campaignTtsSrc = (string) file_get_contents($root . '/app/video/campaign-tts.php');
assert_true(str_contains($campaignTtsSrc, 'rateb_runware_customer_tts'), 'campaign TTS helper calls customer TTS');
assert_true(!str_contains($campaignTtsSrc, 'rateb_hamsa_speech') && !str_contains($campaignTtsSrc, 'rateb_easyvoice_speech'), 'campaign TTS has no RATEB fallback');
assert_true(rateb_runware_tts_configured_voice() === '', 'no campaign TTS voice configured by default');
assert_true(count(rateb_runware_tts_voices()) === 27, 'documented xai:tts@0 voice count');

unset($GLOBALS['RATEB_RUNWARE_TRANSPORT_HTTP']);
putenv('RATEB_RUNWARE_GATEWAY_ENABLED');
putenv('RATEB_RUNWARE_TTS_ENABLED');
putenv('RATEB_RUNWARE_CUSTOMER_PAID_APPROVED');
putenv('RATEB_RUNWARE_CUSTOMER_LIVE_DISPATCH');
putenv('RUNWARE_API_KEY');
assert_true(!rateb_runware_gateway_enabled(), 'gateway remains disabled after suite');
assert_true(!rateb_runware_gateway_modality_enabled('tts'), 'TTS remains disabled after suite');
assert_true(!rateb_runware_gateway_customer_live_dispatch_armed(), 'live dispatch remains disarmed after suite');
assert_true(!rateb_runware_gateway_customer_paid_approved(), 'paid approval remains disarmed after suite');

echo "\n{$passed} passed, {$failed} failed\n";
if ($failed > 0) {
    echo "ALL_FAIL\n";
    exit(1);
}
echo "ALL_PASS\n";
exit(0);
