<?php
declare(strict_types=1);

/**
 * Customer Runware transport tests — payload shapes, ceilings, no live HTTP.
 */

$root = dirname(__DIR__);
$tmpMedia = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rateb_rw_transport_' . getmypid();
if (!is_dir($tmpMedia)) {
    mkdir($tmpMedia, 0755, true);
}
if (!defined('MEDIA_ROOT')) {
    define('MEDIA_ROOT', $tmpMedia);
}

putenv('RATEB_RUNWARE_CUSTOMER_CUTOVER=1');
putenv('RATEB_RUNWARE_GATEWAY_ENABLED');
putenv('RATEB_RUNWARE_CUSTOMER_PAID_APPROVED');
putenv('RATEB_RUNWARE_CUSTOMER_LIVE_DISPATCH');
putenv('RUNWARE_API_KEY');

require_once $root . '/app/ai/runware/registry.php';
require_once $root . '/app/ai/runware/gateway.php';
require_once $root . '/app/ai/runware/transport.php';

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

$userA = 920001;

// ---------------------------------------------------------------------------
// Docs provenance matches registry AIRs
// ---------------------------------------------------------------------------
$prov = rateb_runware_transport_docs_provenance();
foreach (['text', 'image', 'video', 'music', 'sfx', 'tts'] as $m) {
    $reg = rateb_runware_registry_resolve($m, 'default');
    assert_eq($reg['ok'], true, "{$m} registry resolves");
    assert_eq(
        (string) ($reg['model']['air_id'] ?? ''),
        (string) ($prov[$m]['air_id'] ?? ''),
        "{$m} AIR matches docs provenance"
    );
}

// ---------------------------------------------------------------------------
// Payload builders (no HTTP)
// ---------------------------------------------------------------------------
$textBuilt = rateb_runware_transport_build_text(
    ['system' => 'Return JSON', 'prompt' => '{"ok":true}'],
    ['air_id' => 'deepseek:v4.1@flash-1214']
);
assert_eq($textBuilt['ok'], true, 'text payload builds');
assert_eq((string) ($textBuilt['payload']['model'] ?? ''), 'deepseek:v4.1@flash-1214', 'text model AIR');
assert_eq((string) ($textBuilt['payload']['response_format']['type'] ?? ''), 'json_object', 'text forces json_object');

$imgBuilt = rateb_runware_transport_build_image(
    ['prompt' => 'a product photo', 'width' => 512, 'height' => 512],
    ['air_id' => 'bfl:flux@3-image-klein']
);
assert_eq($imgBuilt['ok'], true, 'image payload builds');
assert_eq((string) ($imgBuilt['payload'][0]['taskType'] ?? ''), 'imageInference', 'image taskType');
assert_eq((string) ($imgBuilt['payload'][0]['model'] ?? ''), 'bfl:flux@3-image-klein', 'image model');
assert_eq(!empty($imgBuilt['payload'][0]['includeCost']), true, 'image includeCost');

$vidBuilt = rateb_runware_transport_build_video(
    [
        'prompt' => 'subtle camera push',
        'image_data_uri' => 'data:image/png;base64,xx',
        'seconds' => 10,
        'task_uuid' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
    ],
    ['air_id' => 'pixverse:1@7']
);
assert_eq($vidBuilt['ok'], true, 'video payload builds');
assert_eq((string) ($vidBuilt['payload'][0]['taskType'] ?? ''), 'videoInference', 'video taskType');
assert_eq((string) ($vidBuilt['payload'][0]['model'] ?? ''), 'pixverse:1@7', 'video model');
assert_eq((int) ($vidBuilt['payload'][0]['duration'] ?? 0), 10, 'video duration 10');
assert_eq((string) ($vidBuilt['payload'][0]['resolution'] ?? ''), '720p', 'video 720p');

$musicBuilt = rateb_runware_transport_build_music(
    ['prompt' => 'soft instrumental'],
    ['air_id' => 'minimax:music@2.6']
);
assert_eq($musicBuilt['ok'], true, 'music payload builds');
assert_eq((string) ($musicBuilt['payload'][0]['taskType'] ?? ''), 'audioInference', 'music taskType');
assert_eq(!empty($musicBuilt['payload'][0]['settings']['instrumental']), true, 'music instrumental');

$sfxBuilt = rateb_runware_transport_build_sfx(
    ['prompt' => 'whoosh', 'duration' => 2],
    ['air_id' => 'mirelo:1@1']
);
assert_eq($sfxBuilt['ok'], true, 'sfx payload builds');
assert_eq((string) ($sfxBuilt['payload'][0]['model'] ?? ''), 'mirelo:1@1', 'sfx model');

$t2vBuilt = rateb_runware_transport_build_video(
    ['prompt' => 'cinematic product reveal', 'ratio' => '9:16', 'seconds' => 10],
    ['air_id' => 'pixverse:1@7']
);
assert_eq($t2vBuilt['ok'], true, 'T2V payload builds without an image');
assert_true(!isset($t2vBuilt['payload'][0]['inputs']), 'T2V omits frameImages');
assert_eq((int) ($t2vBuilt['payload'][0]['width'] ?? 0), 720, 'T2V 9:16 width');
assert_eq((int) ($t2vBuilt['payload'][0]['height'] ?? 0), 1280, 'T2V 9:16 height');
assert_true(!isset($t2vBuilt['payload'][0]['resolution']), 'T2V does not send resolution');
assert_eq(($t2vBuilt['payload'][0]['providerSettings']['pixverse']['audio'] ?? null), false, 'T2V native audio explicit false');
assert_eq(
    rateb_runware_transport_build_video_i2v(['prompt' => 'x'], ['air_id' => 'pixverse:1@7'])['code'],
    'image_required',
    'I2V without image fails closed'
);
assert_eq(($vidBuilt['payload'][0]['providerSettings']['pixverse']['audio'] ?? null), false, 'I2V native audio explicit false');
assert_true(isset($vidBuilt['payload'][0]['inputs']['frameImages']), 'I2V keeps frameImages');

// ---------------------------------------------------------------------------
// Cost ceiling
// ---------------------------------------------------------------------------
$okCost = rateb_runware_transport_accept_cost(0.25, 0.50);
assert_eq($okCost['ok'], true, 'cost under ceiling accepted');
$badCost = rateb_runware_transport_accept_cost(0.75, 0.50);
assert_eq($badCost['code'], 'cost_ceiling', 'cost over ceiling rejected');
$miss = rateb_runware_transport_accept_cost(null, 0.50);
assert_eq($miss['code'], 'missing_cost', 'missing cost rejected');

// ---------------------------------------------------------------------------
// Live transport refused while disarmed (no HTTP)
// ---------------------------------------------------------------------------
$disarmed = rateb_runware_customer_transport_dispatch('image', [
    'user_id' => $userA,
    'prompt' => 'test',
], ['user_id' => $userA, 'air_id' => 'bfl:flux@3-image-klein', 'ceiling_usd' => 0.05, 'estimate_usd' => 0.01]);
assert_eq($disarmed['code'], 'customer_live_dispatch_disarmed', 'transport refuses while live disarmed');

// ---------------------------------------------------------------------------
// Mock HTTP path — proves sealed transport parses without real network
// ---------------------------------------------------------------------------
putenv('RATEB_RUNWARE_GATEWAY_ENABLED=1');
putenv('RATEB_RUNWARE_IMAGE_ENABLED=1');
putenv('RATEB_RUNWARE_TEXT_ENABLED=1');
putenv('RATEB_RUNWARE_VIDEO_ENABLED=1');
putenv('RATEB_RUNWARE_MUSIC_ENABLED=1');
putenv('RATEB_RUNWARE_SFX_ENABLED=1');
putenv('RATEB_RUNWARE_CUSTOMER_PAID_APPROVED=1');
putenv('RATEB_RUNWARE_CUSTOMER_LIVE_DISPATCH=1');
putenv('RUNWARE_API_KEY=test-key-not-for-production-use');

$GLOBALS['RATEB_RUNWARE_TRANSPORT_HTTP'] = static function (string $url, array $body, int $timeout) {
    if (str_contains($url, 'chat/completions')) {
        return [
            'ok' => true,
            'code' => '',
            'http' => 200,
            'json' => [
                'model' => 'deepseek:v4.1@flash-1214',
                'choices' => [[
                    'message' => ['content' => '{"headline":"مرحبا","ok":true}'],
                ]],
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
            ],
        ];
    }
    $taskType = (string) ($body[0]['taskType'] ?? '');
    if ($taskType === 'imageInference') {
        $png = base64_encode("\x89PNG\r\n\x1a\n" . str_repeat('x', 64));
        return [
            'ok' => true,
            'code' => '',
            'http' => 200,
            'json' => ['data' => [[
                'taskType' => 'imageInference',
                'taskUUID' => (string) ($body[0]['taskUUID'] ?? ''),
                'imageBase64Data' => $png,
                'cost' => 0.0024,
                'model' => 'bfl:flux@3-image-klein',
            ]]],
        ];
    }
    if ($taskType === 'videoInference') {
        return [
            'ok' => true,
            'code' => '',
            'http' => 200,
            'json' => ['data' => [[
                'taskType' => 'videoInference',
                'taskUUID' => (string) ($body[0]['taskUUID'] ?? ''),
                'status' => 'processing',
            ]]],
        ];
    }
    if ($taskType === 'audioInference') {
        return [
            'ok' => true,
            'code' => '',
            'http' => 200,
            'json' => ['data' => [[
                'taskType' => 'audioInference',
                'taskUUID' => (string) ($body[0]['taskUUID'] ?? ''),
                'audioURL' => 'https://am.runware.ai/audio/mock.mp3',
                'cost' => 0.01,
            ]]],
        ];
    }
    return ['ok' => false, 'code' => 'unexpected_task'];
};

$text = rateb_runware_gateway_execute('text', [
    'user_id' => $userA,
    'system' => 'JSON only',
    'prompt' => 'Write campaign JSON',
    'estimated_usd' => 0.01,
]);
assert_eq($text['ok'], true, 'mock text transport ok via gateway');
assert_true(is_array($text['result']['json'] ?? null), 'text result has json');

$image = rateb_runware_gateway_execute('image', [
    'user_id' => $userA,
    'prompt' => 'product',
    'width' => 512,
    'height' => 512,
    'estimated_usd' => 0.01,
]);
assert_eq($image['ok'], true, 'mock image transport ok');
assert_true(strlen((string) ($image['result']['bytes'] ?? '')) > 32, 'image bytes present');

$video = rateb_runware_gateway_execute('video', [
    'user_id' => $userA,
    'prompt' => 'motion',
    'image_data_uri' => 'data:image/png;base64,xx',
    'seconds' => 10,
    'estimated_usd' => 0.265,
]);
assert_eq($video['ok'], true, 'mock video async ack ok');
assert_eq((string) ($video['result']['status'] ?? ''), 'processing', 'video processing status');

$music = rateb_runware_gateway_execute('music', [
    'user_id' => $userA,
    'prompt' => 'bed',
    'estimated_usd' => 0.15,
]);
assert_eq($music['ok'], true, 'mock music transport ok');
assert_eq(($music['result']['local_ffmpeg_bed'] ?? true), false, 'AI music not local bed');

$sfx = rateb_runware_gateway_execute('sfx', [
    'user_id' => $userA,
    'prompt' => 'whoosh',
    'estimated_usd' => 0.05,
]);
assert_eq($sfx['ok'], true, 'mock sfx transport ok');

// Owner inflight blocked even with live armed
$GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT'] = true;
$blocked = rateb_runware_gateway_execute('image', [
    'user_id' => $userA,
    'prompt' => 'x',
    'estimated_usd' => 0.01,
]);
assert_eq($blocked['code'], 'owner_lab_forbidden', 'owner inflight blocked on customer gateway');
unset($GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT']);

// Timeout → provider_uncertain (no vendor failover)
$GLOBALS['RATEB_RUNWARE_TRANSPORT_HTTP'] = static function () {
    return ['ok' => false, 'code' => 'timeout', 'http' => 0];
};
$timeout = rateb_runware_customer_transport_dispatch('image', [
    'user_id' => $userA,
    'prompt' => 'x',
    'request_id' => 'req_timeout_1',
], ['user_id' => $userA, 'air_id' => 'bfl:flux@3-image-klein', 'ceiling_usd' => 0.05, 'estimate_usd' => 0.01]);
assert_eq($timeout['code'], 'provider_uncertain', 'timeout maps to provider_uncertain');

// Cleanup arms
unset($GLOBALS['RATEB_RUNWARE_TRANSPORT_HTTP']);
putenv('RATEB_RUNWARE_CUSTOMER_PAID_APPROVED');
putenv('RATEB_RUNWARE_CUSTOMER_LIVE_DISPATCH');
putenv('RATEB_RUNWARE_GATEWAY_ENABLED');
putenv('RATEB_RUNWARE_IMAGE_ENABLED');
putenv('RATEB_RUNWARE_TEXT_ENABLED');
putenv('RATEB_RUNWARE_VIDEO_ENABLED');
putenv('RATEB_RUNWARE_MUSIC_ENABLED');
putenv('RATEB_RUNWARE_SFX_ENABLED');
putenv('RUNWARE_API_KEY');
assert_true(!rateb_runware_gateway_customer_live_dispatch_armed(), 'live disarmed after suite');
assert_true(!rateb_runware_gateway_customer_paid_approved(), 'paid disarmed after suite');

// Gateway.php still has no curl (transport owns HTTP)
$gatewayPhp = (string) file_get_contents($root . '/app/ai/runware/gateway.php');
assert_true(!str_contains($gatewayPhp, 'curl_'), 'gateway.php still has no curl_');

$p = rateb_runware_ledger_path_for_user($userA);
if (!empty($p['ok']) && is_file((string) $p['path'])) {
    @unlink((string) $p['path']);
}
@rmdir($tmpMedia . DIRECTORY_SEPARATOR . '_runware_usage');
@rmdir($tmpMedia);

echo "\n{$passed} passed, {$failed} failed\n";
if ($failed > 0) {
    echo "ALL_FAIL\n";
    exit(1);
}
echo "ALL_PASS\n";
exit(0);
