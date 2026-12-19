<?php
declare(strict_types=1);

/**
 * Customer Runware-only cutover tests.
 * No network, no provider spend, no paid flags armed for live HTTP.
 */

$root = dirname(__DIR__);
$tmpMedia = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rateb_runware_cutover_' . getmypid();
if (!is_dir($tmpMedia)) {
    mkdir($tmpMedia, 0755, true);
}
if (!defined('MEDIA_ROOT')) {
    define('MEDIA_ROOT', $tmpMedia);
}

// Ensure cutover ON (permanent default) and all spend flags OFF.
putenv('RATEB_RUNWARE_CUSTOMER_CUTOVER=1');
putenv('RATEB_RUNWARE_GATEWAY_ENABLED');
putenv('RATEB_RUNWARE_IMAGE_ENABLED');
putenv('RATEB_RUNWARE_VIDEO_ENABLED');
putenv('RATEB_RUNWARE_TEXT_ENABLED');
putenv('RATEB_RUNWARE_MUSIC_ENABLED');
putenv('RATEB_RUNWARE_SFX_ENABLED');
putenv('RATEB_RUNWARE_TTS_ENABLED');
putenv('RATEB_RUNWARE_CUSTOMER_PAID_APPROVED');
putenv('RATEB_RUNWARE_CUSTOMER_LIVE_DISPATCH');
putenv('RATEB_RUNWARE_OWNER_LIVE_DISPATCH');
putenv('RATEB_RUNWARE_PAID_APPROVED');
putenv('RUNWARE_API_KEY');

require_once $root . '/app/ai/runware/cutover.php';
require_once $root . '/app/ai/runware/customer.php';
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

$userA = 910001;
$userB = 910002;

// ---------------------------------------------------------------------------
// 1. Cutover active by default
// ---------------------------------------------------------------------------
assert_true(rateb_runware_customer_cutover_active(), 'cutover active');

putenv('RATEB_RUNWARE_CUSTOMER_CUTOVER=0');
assert_true(!rateb_runware_customer_cutover_active(), 'cutover can be explicitly disabled');
putenv('RATEB_RUNWARE_CUSTOMER_CUTOVER=1');
assert_true(rateb_runware_customer_cutover_active(), 'cutover restored');

// ---------------------------------------------------------------------------
// 2. Customer text/image/video → Runware only (fail closed, no legacy)
// ---------------------------------------------------------------------------
$text = rateb_runware_customer_generate('text', ['user_id' => $userA]);
assert_eq($text['ok'], false, 'text unavailable without verified model/flags');
assert_eq($text['provider'], 'runware', 'text provider runware');
assert_eq($text['owner_lab'], false, 'text not owner lab');
assert_true(in_array($text['code'], ['gateway_disabled', 'modality_disabled', 'api_key_missing', 'customer_dispatch_disarmed', 'customer_live_dispatch_disarmed'], true), 'text fail-closed code');

$image = rateb_runware_customer_generate('image', ['user_id' => $userA, 'estimated_usd' => 0.01]);
assert_eq($image['ok'], false, 'image unavailable');
assert_eq($image['provider'], 'runware', 'image provider runware');
assert_true(in_array($image['code'], ['gateway_disabled', 'modality_disabled', 'api_key_missing', 'customer_dispatch_disarmed', 'customer_live_dispatch_disarmed'], true), 'image fail-closed');

$video = rateb_runware_customer_generate('video', ['user_id' => $userA, 'estimated_usd' => 0.1]);
assert_eq($video['ok'], false, 'video unavailable while disarmed');
assert_eq($video['provider'], 'runware', 'video provider runware');
assert_eq($video['code'], 'gateway_disabled', 'video gateway_disabled by default');

// ---------------------------------------------------------------------------
// 3. No customer route invokes owner lab
// ---------------------------------------------------------------------------
$ownerBlocked = rateb_runware_customer_generate('video', [
    'user_id' => $userA,
    'owner_lab' => true,
    'estimated_usd' => 0.1,
]);
assert_eq($ownerBlocked['code'], 'owner_lab_forbidden', 'owner_lab param forbidden on customer facade');

$GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT'] = true;
$inflightBlocked = rateb_runware_customer_generate('video', ['user_id' => $userA, 'estimated_usd' => 0.1]);
assert_eq($inflightBlocked['code'], 'owner_lab_forbidden', 'owner inflight blocks customer facade');
unset($GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT']);

// ---------------------------------------------------------------------------
// 4. Tenant isolation required
// ---------------------------------------------------------------------------
$noTenant = rateb_runware_customer_generate('video', []);
assert_eq($noTenant['code'], 'tenant_required', 'tenant required');

// ---------------------------------------------------------------------------
// 5. Video provider is CustomerRunware under cutover
// ---------------------------------------------------------------------------
$provider = rateb_video_provider();
assert_true($provider instanceof CustomerRunwareVideoProvider, 'video provider is CustomerRunwareVideoProvider');
assert_eq($provider->name(), 'runware', 'video provider name runware');
assert_true(!($provider instanceof FreeOnlineVideoManager), 'not free-chain manager');
assert_true(!($provider instanceof RunwayVideoProvider), 'not Runway');

try {
    $provider->generateFromImage('data:image/png;base64,xx', 'test', 5, '16:9');
    assert_true(false, 'customer video generate should throw while disarmed');
} catch (RuntimeException $e) {
    assert_true(str_starts_with($e->getMessage(), 'runware_customer:'), 'throws runware_customer error');
    assert_true(!str_contains($e->getMessage(), 'zhipu'), 'no zhipu in error');
    assert_true(!str_contains($e->getMessage(), 'runway'), 'no runway in error');
}

// ---------------------------------------------------------------------------
// 6. Image sync cutover — only runware attempt, no CF/pollinations
// ---------------------------------------------------------------------------
$GLOBALS['rateb_image_llm_ctx'] = ['user_id' => $userA];
require_once $root . '/app/ai/image-providers.php';
$sync = rateb_image_generate_sync('a product photo', 512, 512);
assert_eq($sync['ok'], false, 'image sync fail-closed under cutover');
assert_eq((string) ($sync['provider'] ?? ''), 'runware', 'image sync provider runware');
$attempts = $sync['attempts'] ?? [];
assert_true(is_array($attempts) && count($attempts) === 1, 'exactly one attempt');
assert_eq((string) ($attempts[0]['provider'] ?? ''), 'runware', 'attempt provider runware');
foreach ($attempts as $att) {
    assert_true(!in_array((string) ($att['provider'] ?? ''), ['cloudflare', 'pollinations', 'horde', 'openai', 'stability'], true), 'no legacy image provider in attempts');
}

// ---------------------------------------------------------------------------
// 7. Music/SFX AI unavailable; local beds labeled non-AI
// ---------------------------------------------------------------------------
$music = rateb_runware_customer_ai_audio('music', ['user_id' => $userA]);
assert_eq($music['ok'], false, 'AI music unavailable while dispatch disarmed');
assert_eq($music['audio_kind'], 'ai', 'music request marked ai');
assert_true(($music['local_ffmpeg_bed'] ?? true) === false, 'AI music not local bed');
assert_eq(rateb_runware_registry_resolve('music')['ok'], true, 'music model docs-verified in registry');

$sfx = rateb_runware_customer_ai_audio('sfx', ['user_id' => $userA]);
assert_eq($sfx['ok'], false, 'AI sfx unavailable while dispatch disarmed');
assert_eq(rateb_runware_registry_resolve('sfx')['ok'], true, 'sfx model docs-verified in registry');

require_once $root . '/app/video/engine.php';
$beds = rateb_video_audio_bed_paths();
assert_eq($beds['audio_kind'] ?? '', 'local_ffmpeg_bed', 'beds labeled local_ffmpeg_bed');
assert_eq($beds['ai_generation'] ?? true, false, 'beds not AI generation');
assert_eq($beds['provider'] ?? '', 'local_ffmpeg', 'beds provider local_ffmpeg');

// ---------------------------------------------------------------------------
// 8. Voice reserved — never Runware
// ---------------------------------------------------------------------------
foreach (['voice', 'speech'] as $alias) {
    $v = rateb_runware_customer_generate($alias, ['user_id' => $userA]);
    assert_eq($v['code'], 'voice_reserved', "voice reserved for {$alias}");
}
$tts = rateb_runware_customer_generate('tts', ['user_id' => $userA, 'text' => 'مرحبا']);
assert_eq($tts['ok'], false, 'tts unavailable while flags off');
assert_eq($tts['provider'], 'runware', 'tts provider runware');
assert_true(in_array($tts['code'], ['gateway_disabled', 'modality_disabled', 'api_key_missing', 'customer_dispatch_disarmed'], true), 'tts fail-closed while disabled');
$voiceSrc = (string) file_get_contents($root . '/app/ai/voice.php');
assert_true(!str_contains($voiceSrc, 'rateb_runware_customer_generate'), 'voice.php not routed to Runware customer');
assert_true(!str_contains($voiceSrc, 'rateb_runware_gateway_execute'), 'voice.php not routed to gateway');

// ---------------------------------------------------------------------------
// 9. Moyasar payment files untouched by cutover wiring
// ---------------------------------------------------------------------------
$payDir = $root . '/app/payment';
if (is_dir($payDir)) {
    foreach (glob($payDir . '/*.php') ?: [] as $pf) {
        $src = (string) file_get_contents($pf);
        assert_true(
            !str_contains($src, 'rateb_runware_customer_')
            && !str_contains($src, 'rateb_runware_gateway_'),
            'payment file free of runware cutover: ' . basename($pf)
        );
    }
} else {
    echo "SKIP  app/payment missing\n";
}

// ---------------------------------------------------------------------------
// 10. Tenant ledger isolation still holds under customer attempts
// ---------------------------------------------------------------------------
putenv('RATEB_RUNWARE_GATEWAY_ENABLED=1');
putenv('RATEB_RUNWARE_VIDEO_ENABLED=1');
putenv('RATEB_RUNWARE_CUSTOMER_PAID_APPROVED=1');
putenv('RUNWARE_API_KEY=test-key-not-for-production-use');
// Live still disarmed → refuse after preflight success path
$rA = rateb_runware_gateway_execute('video', ['user_id' => $userA, 'estimated_usd' => 0.05]);
assert_eq($rA['code'], 'customer_live_dispatch_disarmed', 'live dispatch disarmed blocks HTTP');
$rB = rateb_runware_gateway_execute('video', ['user_id' => $userB, 'estimated_usd' => 0.05]);
assert_eq($rB['code'], 'customer_live_dispatch_disarmed', 'user B also disarmed');
$pathA = rateb_runware_ledger_path_for_user($userA);
$pathB = rateb_runware_ledger_path_for_user($userB);
assert_true(!empty($pathA['ok']) && !empty($pathB['ok']), 'ledger paths ok');
assert_true($pathA['path'] !== $pathB['path'], 'per-tenant ledger paths');

// ---------------------------------------------------------------------------
// 11. Safety flags remain off after suite (no paid arming)
// ---------------------------------------------------------------------------
putenv('RATEB_RUNWARE_CUSTOMER_PAID_APPROVED');
putenv('RATEB_RUNWARE_CUSTOMER_LIVE_DISPATCH');
putenv('RATEB_RUNWARE_GATEWAY_ENABLED');
putenv('RATEB_RUNWARE_VIDEO_ENABLED');
putenv('RUNWARE_API_KEY');
assert_true(!rateb_runware_gateway_customer_paid_approved(), 'customer paid remains off');
assert_true(!rateb_runware_gateway_customer_live_dispatch_armed(), 'customer live remains off');
assert_true(!rateb_runware_gateway_customer_dispatch_allowed('video'), 'dispatch not allowed');

// ---------------------------------------------------------------------------
// 12. Unsupported modality fails without fallback
// ---------------------------------------------------------------------------
$bogus = rateb_runware_customer_generate('cloudflare', ['user_id' => $userA]);
assert_eq($bogus['ok'], false, 'bogus modality rejected');
assert_true(in_array($bogus['code'], ['unknown_modality', 'voice_reserved'], true) || $bogus['provider'] === 'runware', 'no legacy fallback for bogus');

// Cleanup
foreach ([$userA, $userB] as $uid) {
    $p = rateb_runware_ledger_path_for_user($uid);
    if (!empty($p['ok']) && is_file((string) $p['path'])) {
        @unlink((string) $p['path']);
    }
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
