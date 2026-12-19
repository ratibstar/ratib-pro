<?php
declare(strict_types=1);

/**
 * Phase 3 Runware Music & SFX offline tests.
 * No live HTTP, no real media generation, no spend.
 */

$root = dirname(__DIR__);
$tmpMedia = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rateb_music_sfx_p3_' . getmypid();
if (!is_dir($tmpMedia)) {
    mkdir($tmpMedia, 0755, true);
}
if (!defined('MEDIA_ROOT')) {
    define('MEDIA_ROOT', $tmpMedia);
}

putenv('RATEB_RUNWARE_CUSTOMER_CUTOVER=1');
putenv('RATEB_RUNWARE_GATEWAY_ENABLED');
putenv('RATEB_RUNWARE_MUSIC_ENABLED');
putenv('RATEB_RUNWARE_SFX_ENABLED');
putenv('RATEB_RUNWARE_TTS_ENABLED');
putenv('RATEB_RUNWARE_CUSTOMER_PAID_APPROVED');
putenv('RATEB_RUNWARE_CUSTOMER_LIVE_DISPATCH');
putenv('RUNWARE_API_KEY');

require_once $root . '/app/ai/runware/registry.php';
require_once $root . '/app/ai/runware/gateway.php';
require_once $root . '/app/ai/runware/transport.php';
require_once $root . '/app/ai/runware/customer.php';
require_once $root . '/app/ai/runware/music.php';
require_once $root . '/app/ai/runware/sfx.php';
require_once $root . '/app/video/campaign-audio.php';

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

$mp3 = 'ID3' . str_repeat("\x00", 64);
$userA = 95031;
$campaign = [
    'id' => 66031,
    'user_id' => $userA,
    'product_name' => 'عطر فاخر',
    'title' => 'عطر',
    'description' => 'إعلان سينمائي سعودي',
];

assert_eq(rateb_runware_registry_resolve('music')['model']['air_id'] ?? '', 'minimax:music@2.6', 'registry music AIR');
assert_eq(rateb_runware_registry_resolve('sfx')['model']['air_id'] ?? '', 'mirelo:1@1', 'registry sfx AIR');
assert_true(!rateb_runware_gateway_modality_enabled('music'), 'music flag default OFF');
assert_true(!rateb_runware_gateway_modality_enabled('sfx'), 'sfx flag default OFF');

$musicNorm = rateb_runware_music_normalize_request(['prompt' => 'soft instrumental bed']);
assert_eq($musicNorm['ok'], true, 'valid music request');
assert_eq($musicNorm['estimate_usd'], 0.15, 'music estimate is official clip price');
assert_eq(rateb_runware_music_normalize_request([])['code'], 'missing_prompt', 'music rejects empty prompt');
assert_eq(rateb_runware_music_normalize_request(['prompt' => 'x', 'instrumental' => true, 'lyrics' => '[Verse] hi'])['code'], 'invalid_music_settings', 'instrumental cannot include lyrics');
assert_eq(rateb_runware_music_normalize_request(['prompt' => 'song', 'instrumental' => false])['code'], 'missing_lyrics', 'vocal music requires lyrics or optimizer');
assert_eq(rateb_runware_music_normalize_request(['prompt' => 'bed', 'campaign_ceiling_usd' => 0.10])['code'], 'over_ceiling', 'music campaign ceiling enforced');

$sfxNorm = rateb_runware_sfx_normalize_request(['prompt' => 'soft whoosh', 'duration' => 2, 'campaign_id' => 1, 'scene' => 1, 'require_association' => true]);
assert_eq($sfxNorm['ok'], true, 'valid sfx request');
assert_eq($sfxNorm['estimate_usd'], 0.02, 'sfx estimate is $0.01 per second');
assert_eq(rateb_runware_sfx_normalize_request(['prompt' => 'x'])['code'], 'invalid_prompt', 'sfx prompt min length 2');
assert_eq(rateb_runware_sfx_normalize_request(['prompt' => 'whoosh', 'duration' => 11])['code'], 'invalid_duration', 'sfx duration max 10');
assert_eq(rateb_runware_sfx_normalize_request(['prompt' => 'whoosh', 'duration' => 2, 'require_association' => true])['code'], 'missing_scene', 'sfx requires campaign and scene');
assert_eq(rateb_runware_sfx_normalize_request(['prompt' => 'whoosh', 'duration' => 10, 'task_ceiling_usd' => 0.05])['code'], 'over_ceiling', 'sfx task ceiling enforced');

$musicBuilt = rateb_runware_transport_build_music(['prompt' => 'soft instrumental', 'task_uuid' => '11111111-1111-4111-8111-111111111111'], ['air_id' => 'minimax:music@2.6']);
assert_eq($musicBuilt['ok'], true, 'music payload builds');
assert_eq($musicBuilt['payload'][0]['taskType'], 'audioInference', 'music taskType');
assert_eq($musicBuilt['payload'][0]['model'], 'minimax:music@2.6', 'music model id');
assert_eq($musicBuilt['payload'][0]['settings']['instrumental'], true, 'campaign music is instrumental');
assert_true(!isset($musicBuilt['payload'][0]['duration']), 'music schema has no duration field');
assert_true(!isset($musicBuilt['payload'][0]['settings']['lyrics']), 'instrumental music omits lyrics');

$sfxBuilt = rateb_runware_transport_build_sfx(['prompt' => 'glass clink', 'duration' => 2, 'task_uuid' => '22222222-2222-4222-8222-222222222222'], ['air_id' => 'mirelo:1@1']);
assert_eq($sfxBuilt['ok'], true, 'sfx payload builds');
assert_eq($sfxBuilt['payload'][0]['model'], 'mirelo:1@1', 'sfx model id');
assert_eq($sfxBuilt['payload'][0]['duration'], 2.0, 'sfx duration preserved');
assert_true(!isset($sfxBuilt['payload'][0]['inputs']), 'text-to-audio sfx omits video input');

$b64 = base64_encode($mp3);
$parsedMusic = rateb_runware_transport_parse_result('music', [
    'data' => [[
        'taskUUID' => '11111111-1111-4111-8111-111111111111',
        'audioUUID' => '33333333-3333-4333-8333-333333333333',
        'audioBase64Data' => $b64,
        'cost' => 0.15,
        'outputFormat' => 'MP3',
    ]],
], '11111111-1111-4111-8111-111111111111', 0.20);
assert_eq($parsedMusic['ok'], true, 'valid music provider response accepted');
assert_eq($parsedMusic['result']['bytes'], $mp3, 'music bytes decoded');

$parsedBad = rateb_runware_transport_parse_result('music', [
    'data' => [[
        'taskUUID' => '11111111-1111-4111-8111-111111111111',
        'audioBase64Data' => base64_encode('not-audio-bytes!!!!'),
        'cost' => 0.15,
    ]],
], '11111111-1111-4111-8111-111111111111', 0.20);
assert_eq($parsedBad['ok'], false, 'invalid music audio rejected');
assert_eq($parsedBad['code'], 'invalid_audio', 'invalid music audio code');

$parsedTimeout = rateb_runware_transport_parse_result('sfx', [
    'data' => [[
        'taskUUID' => '22222222-2222-4222-8222-222222222222',
        'status' => 'processing',
        'cost' => 0.02,
    ]],
], '22222222-2222-4222-8222-222222222222', 0.15);
assert_eq($parsedTimeout['code'], 'provider_uncertain', 'processing without audio is uncertain');

$parsedCost = rateb_runware_transport_parse_result('music', [
    'data' => [[
        'taskUUID' => '11111111-1111-4111-8111-111111111111',
        'audioBase64Data' => $b64,
        'cost' => 0.99,
    ]],
], '11111111-1111-4111-8111-111111111111', 0.20);
assert_eq($parsedCost['code'], 'cost_ceiling', 'provider cost above ceiling rejected');

$GLOBALS['RATEB_RUNWARE_TRANSPORT_DOWNLOAD'] = static function (string $url) use ($mp3): string {
    return str_contains($url, 'am.runware.ai') ? $mp3 : '';
};
$parsedUrl = rateb_runware_transport_parse_result('sfx', [
    'data' => [[
        'taskUUID' => '22222222-2222-4222-8222-222222222222',
        'audioURL' => 'https://am.runware.ai/audio/os/a05d22/ws/5/ai/db88d5c4-c4da-4816-8d04-6035c3fb2a8a.mp3',
        'cost' => 0.02,
        'outputFormat' => 'MP3',
    ]],
], '22222222-2222-4222-8222-222222222222', 0.15);
assert_eq($parsedUrl['ok'], true, 'sfx audio URL download accepted');
assert_eq($parsedUrl['result']['mime'], 'audio/mpeg', 'downloaded sfx mime');

$pollOk = rateb_runware_transport_parse_audio_poll('music', [
    'data' => [[
        'taskUUID' => '11111111-1111-4111-8111-111111111111',
        'audioBase64Data' => $b64,
        'cost' => 0.15,
        'status' => 'success',
    ]],
], '11111111-1111-4111-8111-111111111111', 0.20);
assert_eq($pollOk['status'], 'completed', 'music getResponse recovery completes');

$offMusic = rateb_campaign_music_ensure(null, $campaign);
assert_eq($offMusic['ok'], true, 'music skipped when flag OFF');
assert_eq($offMusic['skipped'] ?? false, true, 'music skip marker when flag OFF');
$offSfx = rateb_campaign_sfx_ensure(null, $campaign, [['scene' => 1, 'duration' => 5, 'sfx_cue' => 'whoosh']]);
assert_eq($offSfx['skipped'] ?? false, true, 'sfx skipped when flag OFF');

$mediaRows = [];
$nextMediaId = 8101;
$musicCalls = 0;
$sfxCalls = 0;
$recoverCalls = 0;
$expenseCalls = [];

$store = static function (array $campaign, string $originalName, string $mime, string $bytes) use (&$mediaRows, &$nextMediaId): array {
    $id = $nextMediaId++;
    $stored = bin2hex(random_bytes(8)) . '.mp3';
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
        'stored_name' => $stored,
        'mime' => $mime,
        'bytes' => strlen($bytes),
    ];
    $mediaRows[$id] = $row;
    return ['ok' => true, 'code' => '', 'media_id' => $id, 'row' => $row];
};
$load = static function (array $campaign, int $mediaId) use (&$mediaRows): ?array {
    $row = $mediaRows[$mediaId] ?? null;
    return is_array($row) ? $row : null;
};
$pathFn = static function (array $row): string {
    $path = MEDIA_ROOT . '/' . (int) $row['campaign_id'] . '/' . (string) $row['stored_name'];
    return is_file($path) ? $path : '';
};

$GLOBALS['RATEB_CAMPAIGN_MUSIC_FORCE'] = true;
$GLOBALS['RATEB_CAMPAIGN_MUSIC_STORE'] = $store;
$GLOBALS['RATEB_CAMPAIGN_MUSIC_LOAD_MEDIA'] = $load;
$GLOBALS['RATEB_CAMPAIGN_MUSIC_MEDIA_PATH'] = $pathFn;
$GLOBALS['RATEB_CAMPAIGN_MUSIC_PROBE'] = static fn() => 12.0;
$GLOBALS['RATEB_CAMPAIGN_MUSIC_BRIEF'] = static fn() => [
    'product' => 'عطر فاخر',
    'description' => 'إعلان سينمائي',
    'objective' => 'awareness',
    'audience' => 'السعودية',
];
$GLOBALS['RATEB_CAMPAIGN_MUSIC_RECORD_EXPENSE'] = static function (array $campaign, array $entry) use (&$expenseCalls): void {
    $expenseCalls[] = $entry;
};
$GLOBALS['RATEB_CAMPAIGN_MUSIC_CALL'] = static function (array $params) use (&$musicCalls, $mp3): array {
    $musicCalls++;
    return [
        'ok' => true,
        'code' => '',
        'result' => [
            'bytes' => $mp3,
            'mime' => 'audio/mpeg',
            'format' => 'MP3',
            'cost_usd' => 0.15,
            'task_uuid' => (string) ($params['task_uuid'] ?? ''),
        ],
    ];
};

$musicReady = rateb_campaign_music_ensure(null, $campaign);
assert_eq($musicReady['ok'], true, 'campaign music generated from brief');
assert_eq($musicCalls, 1, 'music submitted once');
assert_true(($musicReady['duration_seconds'] ?? 0) > 0, 'music duration persisted');
$musicSidecar = rateb_campaign_music_load_sidecar(66031);
assert_eq($musicSidecar['model'] ?? '', 'minimax:music@2.6', 'music sidecar model');
assert_eq($musicSidecar['status'] ?? '', 'ready', 'music sidecar ready');
assert_eq($musicSidecar['mime'] ?? '', 'audio/mpeg', 'music sidecar mime');
assert_true(isset($musicSidecar['cost_usd']), 'music provider cost stored separately');
assert_true(str_contains((string) ($musicSidecar['prompt'] ?? ''), 'عطر فاخر'), 'music prompt uses campaign brief');
$musicReuse = rateb_campaign_music_ensure(null, $campaign);
assert_eq($musicReuse['reused'] ?? false, true, 'ready music reused');
assert_eq($musicCalls, 1, 'duplicate music submission prevented');
assert_eq(($expenseCalls[0]['cost_basis'] ?? ''), 'provider_reported', 'music preview records provider cost');
assert_true(!isset($expenseCalls[0]['points']), 'music preview does not settle customer points');

$timeoutCampaign = $campaign;
$timeoutCampaign['id'] = 66032;
$GLOBALS['RATEB_CAMPAIGN_MUSIC_CALL'] = static function (array $params) use (&$musicCalls): array {
    $musicCalls++;
    return ['ok' => false, 'code' => 'provider_uncertain', 'provider' => 'runware'];
};
$uncertain = rateb_campaign_music_ensure(null, $timeoutCampaign);
assert_eq($uncertain['code'], 'provider_uncertain', 'music timeout stays uncertain');
$uncertainSidecar = rateb_campaign_music_load_sidecar(66032);
assert_eq($uncertainSidecar['status'] ?? '', 'uncertain', 'music uncertain sidecar');
$callsBeforeRetry = $musicCalls;
$GLOBALS['RATEB_CAMPAIGN_MUSIC_RECOVER'] = static function (array $params) use (&$recoverCalls, $mp3): array {
    $recoverCalls++;
    return [
        'ok' => true,
        'status' => 'completed',
        'result' => [
            'bytes' => $mp3,
            'mime' => 'audio/mpeg',
            'format' => 'MP3',
            'cost_usd' => 0.15,
            'task_uuid' => (string) ($params['task_uuid'] ?? ''),
        ],
    ];
};
$recovered = rateb_campaign_music_ensure(null, $timeoutCampaign);
assert_eq($recovered['ok'], true, 'uncertain music recovered via getResponse path');
assert_eq($musicCalls, $callsBeforeRetry, 'uncertain music is not redispatched');
assert_eq($recoverCalls, 1, 'music recovery polled existing UUID');

$failCampaign = $campaign;
$failCampaign['id'] = 66033;
$GLOBALS['RATEB_CAMPAIGN_MUSIC_CALL'] = static function () use (&$musicCalls): array {
    $musicCalls++;
    return ['ok' => false, 'code' => 'provider', 'provider' => 'runware'];
};
$failedMusic = rateb_campaign_music_ensure(null, $failCampaign);
assert_eq($failedMusic['ok'], false, 'music provider failure fails closed');
$failRetry = rateb_campaign_music_ensure(null, $failCampaign);
assert_eq($failRetry['ok'], false, 'failed music is not unsafely retried');

$GLOBALS['RATEB_CAMPAIGN_SFX_FORCE'] = true;
$GLOBALS['RATEB_CAMPAIGN_SFX_STORE'] = $store;
$GLOBALS['RATEB_CAMPAIGN_SFX_LOAD_MEDIA'] = $load;
$GLOBALS['RATEB_CAMPAIGN_SFX_MEDIA_PATH'] = $pathFn;
$GLOBALS['RATEB_CAMPAIGN_SFX_PROBE'] = static fn() => 2.0;
$GLOBALS['RATEB_CAMPAIGN_SFX_RECORD_EXPENSE'] = static function (array $campaign, array $entry) use (&$expenseCalls): void {
    $expenseCalls[] = $entry;
};
$GLOBALS['RATEB_CAMPAIGN_SFX_CALL'] = static function (array $params) use (&$sfxCalls, $mp3): array {
    $sfxCalls++;
    if ((int) ($params['campaign_id'] ?? 0) < 1 || (int) ($params['scene'] ?? 0) < 1) {
        return ['ok' => false, 'code' => 'missing_scene'];
    }
    return [
        'ok' => true,
        'result' => [
            'bytes' => $mp3,
            'mime' => 'audio/mpeg',
            'format' => 'MP3',
            'cost_usd' => 0.02,
            'task_uuid' => (string) ($params['task_uuid'] ?? ''),
        ],
    ];
};

$scenes = [
    ['scene' => 1, 'duration' => 5, 'sfx_cue' => 'soft glass clink, no speech'],
    ['scene' => 2, 'duration' => 5, 'visual' => 'product shot without an explicit cue'],
];
assert_eq(rateb_runware_sfx_explicit_cue($scenes[1]), '', 'visual text is not treated as an SFX cue');
$sfxReady = rateb_campaign_sfx_ensure(null, $campaign, $scenes);
assert_eq($sfxReady['ok'], true, 'sfx generated from explicit cue');
assert_eq($sfxCalls, 1, 'only explicit cues submit sfx');
$sfxSidecar = rateb_campaign_sfx_load_sidecar(66031);
assert_eq((int) ($sfxSidecar['scenes']['1']['campaign_id'] ?? 0), 66031, 'sfx bound to campaign');
assert_eq((int) ($sfxSidecar['scenes']['1']['scene'] ?? 0), 1, 'sfx bound to scene');
assert_eq($sfxSidecar['scenes']['1']['status'] ?? '', 'ready', 'sfx scene ready');
assert_true(!isset($sfxSidecar['scenes']['2']), 'scene without cue has no sfx row');
$sfxReuse = rateb_campaign_sfx_ensure(null, $campaign, $scenes);
assert_eq($sfxCalls, 1, 'duplicate sfx submission prevented');

$sfxTimeoutCampaign = $campaign;
$sfxTimeoutCampaign['id'] = 66034;
$GLOBALS['RATEB_CAMPAIGN_SFX_CALL'] = static function () use (&$sfxCalls): array {
    $sfxCalls++;
    return ['ok' => false, 'code' => 'timeout'];
};
$sfxUncertain = rateb_campaign_sfx_ensure(null, $sfxTimeoutCampaign, [['scene' => 1, 'duration' => 5, 'sfx_cue' => 'door latch click']]);
assert_eq($sfxUncertain['code'], 'provider_uncertain', 'sfx timeout is uncertain');
$sfxCallsBefore = $sfxCalls;
$GLOBALS['RATEB_CAMPAIGN_SFX_RECOVER'] = static function (array $params) use ($mp3): array {
    return [
        'ok' => true,
        'status' => 'completed',
        'result' => [
            'bytes' => $mp3,
            'mime' => 'audio/mpeg',
            'format' => 'MP3',
            'cost_usd' => 0.03,
            'task_uuid' => (string) ($params['task_uuid'] ?? ''),
        ],
    ];
};
$sfxRecovered = rateb_campaign_sfx_ensure(null, $sfxTimeoutCampaign, [['scene' => 1, 'duration' => 5, 'sfx_cue' => 'door latch click']]);
assert_eq($sfxRecovered['ok'], true, 'uncertain sfx recovered');
assert_eq($sfxCalls, $sfxCallsBefore, 'uncertain sfx is not redispatched');

$composedScenes = [
    ['scene' => 1, 'duration' => 5, 'sfx_cue' => 'soft glass clink, no speech'],
    ['scene' => 2, 'duration' => 5],
];
$tracks = rateb_campaign_audio_tracks_for_compose(null, $campaign, $composedScenes);
assert_eq($tracks['ok'], true, 'compose tracks resolve generated music and sfx');
assert_true(($tracks['music_path'] ?? '') !== '' && is_file((string) $tracks['music_path']), 'generated music file present');
assert_eq(count($tracks['sfx_tracks'] ?? []), 1, 'sfx tracks only for cued scenes');
assert_eq((float) ($tracks['sfx_tracks'][0]['start_seconds'] ?? -1), 0.0, 'scene 1 sfx starts at cue');
$splitScenes = [
    ['scene' => 1, 'duration' => 10],
    ['scene' => 2, 'duration' => 5, 'sfx_cue' => 'door latch click'],
];
$splitCampaign = $campaign;
$splitCampaign['id'] = 66038;
$GLOBALS['RATEB_CAMPAIGN_MUSIC_CALL'] = static function (array $params) use (&$musicCalls, $mp3): array {
    $musicCalls++;
    return [
        'ok' => true,
        'code' => '',
        'result' => [
            'bytes' => $mp3,
            'mime' => 'audio/mpeg',
            'format' => 'MP3',
            'cost_usd' => 0.15,
            'task_uuid' => (string) ($params['task_uuid'] ?? ''),
        ],
    ];
};
$GLOBALS['RATEB_CAMPAIGN_SFX_CALL'] = static function (array $params) use (&$sfxCalls, $mp3): array {
    $sfxCalls++;
    if ((int) ($params['campaign_id'] ?? 0) < 1 || (int) ($params['scene'] ?? 0) < 1) {
        return ['ok' => false, 'code' => 'missing_scene'];
    }
    return [
        'ok' => true,
        'result' => [
            'bytes' => $mp3,
            'mime' => 'audio/mpeg',
            'format' => 'MP3',
            'cost_usd' => 0.02,
            'task_uuid' => (string) ($params['task_uuid'] ?? ''),
        ],
    ];
};
$splitMusic = rateb_campaign_music_ensure(null, $splitCampaign);
assert_eq($splitMusic['ok'], true, '15s split generates campaign music');
$splitReady = rateb_campaign_sfx_ensure(null, $splitCampaign, $splitScenes);
assert_eq($splitReady['ok'], true, '15s split generates sfx for the cued second scene');
$staleSidecar = rateb_campaign_sfx_load_sidecar(66038);
$staleSidecar['scenes']['2']['start_seconds'] = 0.0;
rateb_campaign_sfx_save_sidecar(66038, $staleSidecar);
$splitTracks = rateb_campaign_audio_tracks_for_compose(null, $splitCampaign, $splitScenes);
assert_eq($splitTracks['ok'], true, 'compose resolves the 15s second-scene cue');
assert_eq((float) ($splitTracks['sfx_tracks'][0]['start_seconds'] ?? -1), 10.0, 'compose uses the current scene-split offset, not a stale sidecar start');
$mismatchScenes = [
    ['scene' => 1, 'duration' => 10],
    ['scene' => 2, 'duration' => 5, 'sfx_cue' => 'different cue text'],
];
$mismatchTracks = rateb_campaign_audio_tracks_for_compose(null, $splitCampaign, $mismatchScenes);
assert_eq($mismatchTracks['ok'], false, 'compose fails closed when the stored cue no longer matches the scene');
assert_eq($mismatchTracks['code'] ?? '', 'missing_sfx', 'mismatched scene cue is reported as missing sfx');
$staleMusicSidecar = rateb_campaign_music_load_sidecar(66031);
$staleMusicSidecar['prompt_hash'] = 'stale-brief-hash';
rateb_campaign_music_save_sidecar(66031, $staleMusicSidecar);
$staleMusicTracks = rateb_campaign_audio_tracks_for_compose(null, $campaign, $composedScenes);
assert_eq($staleMusicTracks['ok'], false, 'compose fails closed when stored music no longer matches the brief');
assert_eq($staleMusicTracks['code'] ?? '', 'missing_music', 'stale campaign music is reported as missing music');
$restoredPrompt = rateb_runware_music_prompt_from_brief([
    'product' => 'عطر فاخر',
    'description' => 'إعلان سينمائي',
    'objective' => 'awareness',
    'audience' => 'السعودية',
], $campaign);
$staleMusicSidecar['prompt_hash'] = rateb_campaign_music_prompt_hash($restoredPrompt);
rateb_campaign_music_save_sidecar(66031, $staleMusicSidecar);
$restoredMusicTracks = rateb_campaign_audio_tracks_for_compose(null, $campaign, $composedScenes);
assert_eq($restoredMusicTracks['ok'], true, 'compose accepts music that still matches the brief');
$GLOBALS['RATEB_CAMPAIGN_MUSIC_CALL'] = static function (array $params) use (&$musicCalls, $mp3): array {
    $musicCalls++;
    return [
        'ok' => true,
        'code' => '',
        'result' => [
            'bytes' => $mp3,
            'mime' => 'audio/mpeg',
            'format' => 'MP3',
            'cost_usd' => 0.15,
            'task_uuid' => (string) ($params['task_uuid'] ?? ''),
        ],
    ];
};
$GLOBALS['RATEB_CAMPAIGN_SFX_CALL'] = static function (array $params) use (&$sfxCalls, $mp3): array {
    $sfxCalls++;
    if ((int) ($params['campaign_id'] ?? 0) < 1 || (int) ($params['scene'] ?? 0) < 1) {
        return ['ok' => false, 'code' => 'missing_scene'];
    }
    return [
        'ok' => true,
        'result' => [
            'bytes' => $mp3,
            'mime' => 'audio/mpeg',
            'format' => 'MP3',
            'cost_usd' => 0.02,
            'task_uuid' => (string) ($params['task_uuid'] ?? ''),
        ],
    ];
};
foreach ([20 => [10, 10], 30 => [10, 10, 10]] as $splitSeconds => $splitDurations) {
    $timedScenes = [];
    foreach ($splitDurations as $index => $sceneDuration) {
        $timedScenes[] = [
            'scene' => $index + 1,
            'duration' => $sceneDuration,
            'sfx_cue' => 'scene ' . ($index + 1) . ' cue ' . $splitSeconds . 's',
        ];
    }
    $timedCampaign = $campaign;
    $timedCampaign['id'] = 66100 + (int) $splitSeconds;
    $timedMusic = rateb_campaign_music_ensure(null, $timedCampaign);
    assert_eq($timedMusic['ok'], true, $splitSeconds . 's split generates campaign music');
    $timedSfx = rateb_campaign_sfx_ensure(null, $timedCampaign, $timedScenes);
    assert_eq($timedSfx['ok'], true, $splitSeconds . 's split generates one sfx per cued scene');
    $timedTracks = rateb_campaign_audio_tracks_for_compose(null, $timedCampaign, $timedScenes);
    assert_eq($timedTracks['ok'], true, $splitSeconds . 's compose resolves generated audio');
    $elapsed = 0.0;
    foreach ($timedTracks['sfx_tracks'] as $index => $track) {
        assert_eq((float) ($track['start_seconds'] ?? -1), $elapsed, $splitSeconds . 's scene ' . ($index + 1) . ' sfx starts at the split offset');
        $elapsed += (float) $splitDurations[$index];
    }
}

$mix = rateb_campaign_audio_build_mix_filter([
    'vo_path' => (string) $tracks['music_path'],
    'music_path' => (string) $tracks['music_path'],
    'sfx_tracks' => $tracks['sfx_tracks'],
    'total_seconds' => 10,
    'pad_vo' => false,
    'music_required' => true,
    'sfx_required' => true,
    'required_sfx_count' => 1,
]);
assert_eq($mix['ok'], true, 'mix filter builds');
assert_true(str_contains($mix['filter'], 'volume=1.0'), 'voice-over stays full level');
assert_true(str_contains($mix['filter'], 'sidechaincompress'), 'music is ducked under voice-over');
assert_true(str_contains($mix['filter'], 'alimiter=limit=0.89'), 'mix limiter prevents clipping');
assert_true(str_contains($mix['filter'], 'amix=inputs='), 'final mix includes required inputs');
assert_true(!empty($mix['ducking']), 'ducking flagged');

$delayed = rateb_campaign_audio_build_mix_filter([
    'vo_path' => (string) $tracks['music_path'],
    'music_path' => (string) $tracks['music_path'],
    'sfx_tracks' => [[
        'path' => (string) $tracks['sfx_tracks'][0]['path'],
        'start_seconds' => 5.0,
    ]],
    'total_seconds' => 10,
    'music_required' => true,
    'sfx_required' => true,
    'required_sfx_count' => 1,
]);
assert_true(str_contains($delayed['filter'], 'adelay=5000|5000'), 'sfx delayed to assigned storyboard cue');

$missingMusic = rateb_campaign_audio_build_mix_filter([
    'vo_path' => (string) $tracks['music_path'],
    'music_path' => '',
    'total_seconds' => 10,
    'music_required' => true,
]);
assert_eq($missingMusic['code'], 'missing_music', 'required music cannot be omitted');

$missingSfx = rateb_campaign_audio_build_mix_filter([
    'vo_path' => (string) $tracks['music_path'],
    'music_path' => (string) $tracks['music_path'],
    'sfx_tracks' => [],
    'total_seconds' => 10,
    'music_required' => true,
    'sfx_required' => true,
    'required_sfx_count' => 1,
]);
assert_eq($missingSfx['code'], 'missing_sfx', 'required sfx cannot be omitted');

$missingCampaign = $campaign;
$missingCampaign['id'] = 66035;
$missingTracks = rateb_campaign_audio_tracks_for_compose(null, $missingCampaign, $composedScenes);
assert_eq($missingTracks['ok'], false, 'compose fails closed without required generated tracks');
assert_eq($missingTracks['code'], 'missing_music', 'missing generated music fails closed');

$GLOBALS['RATEB_VIDEO_COMPOSED_AUDIO_PROBE'] = static function () {
    return ['has_audio' => true, 'duration_seconds' => 10.0];
};
require_once $root . '/app/video/engine.php';
$finalOk = rateb_campaign_audio_verify_final($tmpMedia . '/missing.mp4', 8.0, 10.0);
assert_eq($finalOk['ok'], true, 'final audio verification accepts mixed audio');
$GLOBALS['RATEB_VIDEO_COMPOSED_AUDIO_PROBE'] = static function () {
    return ['has_audio' => false, 'duration_seconds' => 10.0];
};
$finalMissing = rateb_campaign_audio_verify_final($tmpMedia . '/silent.mp4', 8.0, 10.0);
assert_eq($finalMissing['ok'], false, 'silent final video rejected');

$engineSrc = (string) file_get_contents($root . '/app/video/engine.php');
assert_true(str_contains($engineSrc, 'rateb_campaign_tts_audio_for_compose'), 'TTS compose protection remains');
assert_true(str_contains($engineSrc, "throw new RuntimeException('missing_tts')"), 'compose still fails closed without TTS');
assert_true(str_contains($engineSrc, 'rateb_campaign_audio_tracks_for_compose'), 'compose uses Phase 3 track resolver');

$overScenes = [];
for ($i = 1; $i <= 18; $i++) {
    $overScenes[] = ['scene' => $i, 'duration' => 10, 'sfx_cue' => 'impact hit number ' . $i];
}
$overCampaign = $campaign;
$overCampaign['id'] = 66036;
$over = rateb_campaign_sfx_ensure(null, $overCampaign, $overScenes);
assert_eq($over['code'], 'over_ceiling', 'sfx campaign ceiling enforced');

$emptyCue = rateb_campaign_sfx_sanitize_cue('   ');
assert_eq($emptyCue['ok'], true, 'blank cue is optional');
assert_eq($emptyCue['cue'], '', 'blank cue sanitizes to empty');
assert_eq(rateb_campaign_sfx_sanitize_cue('x')['ok'], false, 'one-character cue rejected');
assert_eq(rateb_campaign_sfx_sanitize_cue(['whoosh'])['ok'], false, 'non-scalar cue rejected');
$controlCue = rateb_campaign_sfx_sanitize_cue("soft\x00 glass clink");
assert_eq($controlCue['ok'], true, 'control characters stripped from cue');
assert_eq($controlCue['cue'], 'soft glass clink', 'sanitized cue keeps readable text');

$parsedEmpty = rateb_campaign_sfx_parse_request_cues([1 => '', 2 => '  ', 3 => ''], 1);
assert_eq($parsedEmpty['ok'], true, 'empty extra scene fields accepted for short videos');
assert_eq($parsedEmpty['cues'], [], 'empty request produces no cues');
$parsedOne = rateb_campaign_sfx_parse_request_cues([1 => 'soft glass clink, no speech', 2 => ''], 2);
assert_eq($parsedOne['cues'][1] ?? '', 'soft glass clink, no speech', 'explicit scene cue parsed');
assert_true(!isset($parsedOne['cues'][2]), 'blank second scene stays uncued');
$parsedOverflow = rateb_campaign_sfx_parse_request_cues([1 => '', 2 => 'door latch click'], 1);
assert_eq($parsedOverflow['ok'], false, 'cue beyond scene count rejected');
$parsedShort = rateb_campaign_sfx_parse_request_cues([1 => 'x'], 1);
assert_eq($parsedShort['ok'], false, 'invalid cue rejected at parse');

$applied = rateb_campaign_sfx_apply_explicit_cues(
    [
        ['scene' => 1, 'duration' => 10, 'visual' => 'product on marble'],
        ['scene' => 2, 'duration' => 5, 'visual' => 'logo sting'],
    ],
    ['sfx_cues' => [1 => 'soft glass clink, no speech']]
);
assert_eq($applied[0]['sfx_cue'] ?? '', 'soft glass clink, no speech', 'explicit cue persisted onto scene 1');
assert_true(!isset($applied[1]['sfx_cue']), 'scene without cue is not given an sfx_cue');
$cueList = rateb_campaign_sfx_cues_from_scenes($applied);
assert_eq(count($cueList), 1, 'only explicit cues become sfx jobs');
assert_eq($cueList[0]['scene'] ?? 0, 1, 'sfx job bound to cued scene');

$invented = rateb_campaign_sfx_apply_explicit_cues(
    [['scene' => 1, 'duration' => 5, 'visual' => 'whoosh across glass']],
    []
);
assert_true(!isset($invented[0]['sfx_cue']), 'visual description does not invent a cue');
assert_eq(rateb_campaign_sfx_cues_from_scenes($invented), [], 'uncued storyboard generates no sfx cues');

$noCueCampaign = $campaign;
$noCueCampaign['id'] = 66037;
$sfxBefore = $sfxCalls;
$skippedNoCue = rateb_campaign_sfx_ensure(null, $noCueCampaign, [
    ['scene' => 1, 'duration' => 5, 'visual' => 'silent product hold'],
]);
assert_eq($skippedNoCue['skipped'] ?? false, true, 'scenes without cues skip sfx generation');
assert_eq($sfxCalls, $sfxBefore, 'no sfx provider call without an explicit cue');

$workflow = (string) file_get_contents(dirname($root) . '/.github/workflows/ai-rateb-sa.yml');
assert_true(str_contains($workflow, '"app/video/campaign-music.php"'), 'deploy allowlist includes campaign-music.php');
assert_true(str_contains($workflow, '"app/video/campaign-sfx.php"'), 'deploy allowlist includes campaign-sfx.php');
assert_true(str_contains($workflow, '"app/video/campaign-audio.php"'), 'deploy allowlist includes campaign-audio.php');
assert_true(str_contains($workflow, '"app/ai/runware/music.php"'), 'deploy allowlist includes runware music helpers');
assert_true(str_contains($workflow, '"app/ai/runware/sfx.php"'), 'deploy allowlist includes runware sfx helpers');
assert_true(is_file($root . '/app/ai/runware/music.php'), 'runware music helper exists');
assert_true(is_file($root . '/app/ai/runware/sfx.php'), 'runware sfx helper exists');
assert_true(is_file($root . '/app/video/campaign-music.php'), 'campaign music runtime exists');
assert_true(is_file($root . '/app/video/campaign-sfx.php'), 'campaign sfx runtime exists');
assert_true(is_file($root . '/app/video/campaign-audio.php'), 'campaign audio runtime exists');
assert_true(str_contains($engineSrc, 'rateb_campaign_audio_bind_job'), 'video start binds music and sfx sidecars to the job');

$campaignUi = (string) file_get_contents($root . '/campaign.php');
$settingsUi = (string) file_get_contents($root . '/app/video/campaign-settings-ui.php');
$produceSrc = (string) file_get_contents($root . '/app/ai/direct-produce.php');
$videoSrc = (string) file_get_contents($root . '/app/ai/video.php');
$jsSrc = (string) file_get_contents($root . '/public/assets/js/app.js');
assert_true(str_contains($campaignUi, 'rateb_campaign_sfx_cues_fields'), 'campaign UI reuses shared SFX cue fields');
assert_true(str_contains($settingsUi, 'name="sfx_cue['), 'campaign UI exposes optional per-scene sfx_cue');
assert_true(str_contains($campaignUi, 'app.css?v=phase3-audio1'), 'campaign UI cache-busts Phase 3 CSS');
assert_true(str_contains($campaignUi, 'app.js?v=phase3-audio1'), 'campaign UI cache-busts Phase 3 JS');
assert_true(str_contains($jsSrc, "videoSeconds.value = initialDuration.value"), 'campaign UI copies the selected duration into the posted seconds field');
assert_true(str_contains($produceSrc, "\$_POST['sfx_cue']"), 'direct-produce reads sfx_cue');
assert_true(str_contains($videoSrc, "\$_POST['sfx_cue']"), 'video start reads sfx_cue');
assert_true(str_contains($engineSrc, 'rateb_campaign_sfx_apply_explicit_cues'), 'video start persists explicit cues onto storyboard');
assert_true(str_contains($jsSrc, 'data-sfx-scene'), 'produce UI toggles cue fields by duration');

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
