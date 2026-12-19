<?php
declare(strict_types=1);

/**
 * Phase 1 Runware video transport repair — static/mock only.
 * No live HTTP, no generation, no spend.
 */

$root = dirname(__DIR__);
$tmpMedia = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rateb_rw_video_p1_' . getmypid();
if (!is_dir($tmpMedia)) {
    mkdir($tmpMedia, 0755, true);
}
if (!defined('MEDIA_ROOT')) {
    define('MEDIA_ROOT', $tmpMedia);
}

putenv('RATEB_RUNWARE_CUSTOMER_CUTOVER=1');
putenv('RATEB_RUNWARE_GATEWAY_ENABLED');
putenv('RATEB_RUNWARE_VIDEO_ENABLED');
putenv('RATEB_RUNWARE_CUSTOMER_PAID_APPROVED');
putenv('RATEB_RUNWARE_CUSTOMER_LIVE_DISPATCH');
putenv('RUNWARE_API_KEY');

require_once $root . '/app/ai/runware/registry.php';
require_once $root . '/app/ai/runware/gateway.php';
require_once $root . '/app/ai/runware/transport.php';
require_once $root . '/app/video/provider.php';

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

$model = ['air_id' => 'pixverse:1@7'];
$uuid = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';

$i2v = rateb_runware_transport_build_video_i2v([
    'prompt' => 'push in',
    'image_data_uri' => 'data:image/png;base64,xx',
    'seconds' => 10,
    'task_uuid' => $uuid,
], $model);
assert_eq($i2v['ok'], true, 'I2V builds');
assert_eq((string) ($i2v['payload'][0]['taskUUID'] ?? ''), $uuid, 'I2V keeps durable UUID');
assert_eq((string) ($i2v['payload'][0]['deliveryMethod'] ?? ''), 'async', 'I2V async delivery');
assert_true(isset($i2v['payload'][0]['inputs']['frameImages'][0]['image']), 'I2V has first-frame image');
assert_true(!isset($i2v['payload'][0]['width']), 'I2V omits width');
assert_eq(($i2v['payload'][0]['providerSettings']['pixverse']['audio'] ?? null), false, 'I2V audio default false');

$i2vAudio = rateb_runware_transport_build_video_i2v([
    'prompt' => 'push in',
    'image_data_uri' => 'data:image/png;base64,xx',
    'native_audio' => true,
], $model);
assert_eq($i2vAudio['ok'], false, 'native audio request is rejected');
assert_eq((string) ($i2vAudio['code'] ?? ''), 'native_audio_forbidden', 'native audio cannot be enabled');
assert_eq(rateb_runware_video_native_audio_enabled(['native_audio' => true]), false, 'native audio latch stays off');

$t2v = rateb_runware_transport_build_video_t2v([
    'prompt' => 'cinematic ad',
    'ratio' => '720:1280',
    'seconds' => 8,
    'task_uuid' => $uuid,
], $model);
assert_eq($t2v['ok'], true, 'T2V builds');
assert_true(!isset($t2v['payload'][0]['inputs']), 'T2V has no inputs');
assert_eq((int) ($t2v['payload'][0]['width'] ?? 0), 720, 'T2V width 720');
assert_eq((int) ($t2v['payload'][0]['height'] ?? 0), 1280, 'T2V height 1280');
assert_eq((int) ($t2v['payload'][0]['duration'] ?? 0), 8, 'T2V duration 8');
assert_eq(rateb_runware_video_duration_seconds(5), 5, 'duration 5 is valid');
assert_eq(rateb_runware_video_duration_seconds(8), 8, 'duration 8 is valid');
assert_eq(rateb_runware_video_duration_seconds(10), 10, 'duration 10 is valid');
assert_eq(rateb_runware_video_duration_seconds(6), 0, 'duration 6 is rejected, not snapped');
assert_eq(rateb_runware_video_duration_seconds(1), 0, 'duration 1 is rejected, not snapped');
assert_eq(
    rateb_runware_transport_build_video_t2v(['prompt' => 'x', 'seconds' => 2], $model)['code'],
    'invalid_duration',
    'T2V rejects a 2s request instead of rewriting it'
);
$videoModel = rateb_runware_registry_resolve('video', 'default');
assert_eq((float) ($videoModel['model']['hard_ceiling_usd'] ?? 0), 0.50, 'video cost ceiling stays 0.50');
assert_eq(($t2v['payload'][0]['providerSettings']['pixverse']['audio'] ?? null), false, 'T2V audio default false');

assert_eq(
    rateb_runware_transport_build_video_t2v(['prompt' => 'x', 'image_data_uri' => 'data:image/png;base64,xx'], $model)['code'],
    't2v_image_forbidden',
    'T2V rejects a supplied image so modes stay separate'
);

$pending = rateb_runware_transport_parse_video_poll([
    'data' => [['taskUUID' => $uuid, 'status' => 'processing', 'progress' => 12]],
], $uuid);
assert_eq($pending['status'], 'processing', 'poll processing');

$queued = rateb_runware_transport_parse_video_poll([
    'data' => [['taskUUID' => $uuid, 'status' => 'pending']],
], $uuid);
assert_eq($queued['status'], 'processing', 'poll pending maps to processing');

$done = rateb_runware_transport_parse_video_poll([
    'data' => [[
        'taskUUID' => $uuid,
        'status' => 'success',
        'videoURL' => 'https://vm.runware.ai/video/mock.mp4',
        'cost' => 0.265,
    ]],
], $uuid);
assert_eq($done['status'], 'completed', 'poll success completed');
assert_eq($done['url'], 'https://vm.runware.ai/video/mock.mp4', 'poll success url');

$fail = rateb_runware_transport_parse_video_poll([
    'data' => [],
    'errors' => [['taskUUID' => $uuid, 'status' => 'error', 'code' => 'providerError']],
], $uuid);
assert_eq($fail['status'], 'failed', 'poll error failed');
assert_eq($fail['error'], 'provider', 'poll error code');

$timeout = rateb_runware_transport_parse_video_poll([
    'errors' => [['taskUUID' => $uuid, 'code' => 'timeoutProvider', 'status' => 'error']],
], $uuid);
assert_eq($timeout['error'], 'timeout', 'poll timeout explicit');

$expired = rateb_runware_transport_parse_video_poll([
    'errors' => [['taskUUID' => $uuid, 'code' => 'expiredResult', 'status' => 'error']],
], $uuid);
assert_eq($expired['error'], 'expired', 'poll expired explicit');

$conflict = rateb_runware_transport_parse_result('video', [
    'errors' => [['code' => 'conflictTaskUUID', 'taskUUID' => $uuid]],
], $uuid, 0.50);
assert_eq($conflict['ok'], true, 'conflict UUID is not a new job');
assert_eq((string) ($conflict['result']['task_id'] ?? ''), $uuid, 'conflict returns same UUID for poll');
assert_eq(!empty($conflict['result']['duplicate_uuid']), true, 'conflict marked duplicate_uuid');

$mp4 = str_repeat("\0", 4) . 'ftypisom' . str_repeat('A', 1200);
assert_eq(rateb_runware_transport_validate_mp4($mp4), $mp4, 'genuine MP4 accepted');
$bad = false;
try {
    rateb_runware_transport_validate_mp4(str_repeat('B', 2048));
} catch (RuntimeException $e) {
    $bad = $e->getMessage() === 'invalid';
}
assert_true($bad, 'non-MP4 rejected');

$disarmedPoll = rateb_runware_transport_poll_video($uuid);
assert_eq($disarmedPoll['status'], 'failed', 'poll refused while live disarmed');
assert_eq($disarmedPoll['error'], 'customer_live_dispatch_disarmed', 'poll disarmed code');

$provider = rateb_video_provider();
assert_true($provider instanceof CustomerRunwareVideoProvider, 'customer provider');
$st = $provider->getTaskStatus($uuid);
assert_eq($st['status'], 'failed', 'provider poll fail-closed while disarmed');
$dlFailed = false;
try {
    $provider->downloadResult('https://vm.runware.ai/video/mock.mp4');
} catch (RuntimeException $e) {
    $dlFailed = str_contains($e->getMessage(), 'customer_live_dispatch_disarmed');
}
assert_true($dlFailed, 'provider download fail-closed while disarmed');

putenv('RATEB_RUNWARE_GATEWAY_ENABLED=1');
putenv('RATEB_RUNWARE_VIDEO_ENABLED=1');
putenv('RATEB_RUNWARE_CUSTOMER_PAID_APPROVED=1');
putenv('RATEB_RUNWARE_CUSTOMER_LIVE_DISPATCH=1');
putenv('RUNWARE_API_KEY=test-key-not-for-production-use');

$seenSubmit = [];
$GLOBALS['RATEB_RUNWARE_TRANSPORT_HTTP'] = static function (string $url, array $body, int $timeout) use (&$seenSubmit, $uuid) {
    $taskType = (string) ($body[0]['taskType'] ?? '');
    if ($taskType === 'videoInference') {
        $seenSubmit[] = $body[0];
        return [
            'ok' => true,
            'code' => '',
            'http' => 200,
            'json' => ['data' => [[
                'taskType' => 'videoInference',
                'taskUUID' => (string) ($body[0]['taskUUID'] ?? $uuid),
                'status' => 'processing',
            ]]],
        ];
    }
    if ($taskType === 'getResponse') {
        return [
            'ok' => true,
            'code' => '',
            'http' => 200,
            'json' => ['data' => [[
                'taskUUID' => (string) ($body[0]['taskUUID'] ?? ''),
                'status' => 'success',
                'videoURL' => 'https://vm.runware.ai/video/mock.mp4',
                'cost' => 0.21,
            ]]],
        ];
    }
    return ['ok' => false, 'code' => 'unexpected_task'];
};
$GLOBALS['RATEB_RUNWARE_TRANSPORT_DOWNLOAD'] = static function (string $url) use ($mp4): string {
    return $mp4;
};

$GLOBALS['rateb_video_customer_user_id'] = 930001;
$GLOBALS['rateb_video_customer_task_uuid'] = $uuid;
$createdT2v = $provider->generateFromText('motion prompt', 10, '9:16');
assert_eq((string) ($createdT2v['task_id'] ?? ''), $uuid, 'T2V submit returns durable UUID');
assert_eq((string) ($seenSubmit[0]['taskUUID'] ?? ''), $uuid, 'T2V posted durable UUID');
assert_true(!isset($seenSubmit[0]['inputs']), 'mocked T2V request has no image input');
assert_eq((int) ($seenSubmit[0]['width'] ?? 0), 720, 'mocked T2V width');

$createdI2v = $provider->generateFromImage('data:image/png;base64,xx', 'i2v motion', 5, '9:16');
assert_true(($createdI2v['task_id'] ?? '') !== '', 'I2V submit returns task id');
assert_true(isset($seenSubmit[1]['inputs']['frameImages']), 'mocked I2V keeps frameImages');

$pollOk = $provider->getTaskStatus($uuid);
assert_eq($pollOk['status'], 'completed', 'mocked poll completed');
$bytes = $provider->downloadResult((string) $pollOk['url']);
assert_true(str_contains(substr($bytes, 0, 32), 'ftyp'), 'downloaded clip is MP4 for assembly');

$submitCountBefore = count($seenSubmit);
$pollAgain = $provider->getTaskStatus($uuid);
assert_eq($pollAgain['status'], 'completed', 'second poll does not resubmit');
assert_eq(count($seenSubmit), $submitCountBefore, 'poll never creates a second videoInference');

unset($GLOBALS['RATEB_RUNWARE_TRANSPORT_HTTP'], $GLOBALS['RATEB_RUNWARE_TRANSPORT_DOWNLOAD']);
unset($GLOBALS['rateb_video_customer_user_id'], $GLOBALS['rateb_video_customer_task_uuid']);
putenv('RATEB_RUNWARE_CUSTOMER_PAID_APPROVED');
putenv('RATEB_RUNWARE_CUSTOMER_LIVE_DISPATCH');
putenv('RATEB_RUNWARE_GATEWAY_ENABLED');
putenv('RATEB_RUNWARE_VIDEO_ENABLED');
putenv('RUNWARE_API_KEY');

assert_true(!rateb_runware_gateway_enabled(), 'gateway remains disabled after suite');
assert_true(!rateb_runware_gateway_customer_live_dispatch_armed(), 'live dispatch remains disarmed after suite');
assert_true(!rateb_runware_gateway_modality_enabled('video'), 'video modality remains disabled after suite');

$src = (string) file_get_contents($root . '/app/video/customer-runware-provider.php');
assert_true(!str_contains($src, 'status_unwired'), 'status_unwired removed');
assert_true(!str_contains($src, 'download_unwired'), 'download_unwired removed');
assert_true(!str_contains($src, "generateFromImage('',"), 'T2V no longer calls I2V with empty image');

$engine = (string) file_get_contents($root . '/app/video/engine.php');
assert_true(str_contains($engine, 'rateb_video_customer_task_uuid'), 'engine persists durable UUID before submit');
assert_true(str_contains($engine, 'submit_started'), 'engine polls uncertain submits instead of resubmitting');
assert_true(str_contains($engine, 'rateb_video_provider_scene_seconds'), 'engine groups online scenes to provider durations');
assert_true(str_contains($engine, 'rateb_video_normalize_clip_duration'), 'compose trims only after measuring clip duration');
assert_true(str_contains($engine, "throw new RuntimeException('duration_unverified')"), 'unverified duration fails closed');
assert_true(str_contains($engine, "throw new RuntimeException('compose')"), 'compose failure is explicit');
assert_true(!str_contains($engine, 'rateb_video_single_clip('), 'compose does not return a raw clip as success');
assert_true(!str_contains($engine, 'max(4, min(12'), 'direct T2V no longer invents 4-12s scene lengths');

echo "\n{$passed} passed, {$failed} failed\n";
if ($failed > 0) {
    echo "ALL_FAIL\n";
    exit(1);
}
echo "ALL_PASS\n";
exit(0);
