<?php
declare(strict_types=1);

/**
 * Static scaffold tests for Runware gateway / registry / ledger.
 * No network, no provider calls, no spend, no voice-file modification.
 */

$root = dirname(__DIR__);
require_once $root . '/app/ai/runware/registry.php';
require_once $root . '/app/ai/runware/ledger.php';
require_once $root . '/app/ai/runware/gateway.php';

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

// ---------------------------------------------------------------------------
// Isolate env for fail-closed defaults
// ---------------------------------------------------------------------------
putenv('RATEB_RUNWARE_GATEWAY_ENABLED');
putenv('RATEB_RUNWARE_IMAGE_ENABLED');
putenv('RATEB_RUNWARE_VIDEO_ENABLED');
putenv('RATEB_RUNWARE_TEXT_ENABLED');
putenv('RATEB_RUNWARE_MUSIC_ENABLED');
putenv('RATEB_RUNWARE_SFX_ENABLED');
putenv('RATEB_RUNWARE_TTS_ENABLED');
putenv('RATEB_RUNWARE_USER_DAILY_CAP_USD');
// Do not set RUNWARE_API_KEY from production; tests use a fake presence-only value when needed.

$tmpMedia = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rateb_runware_ledger_test_' . getmypid();
if (!is_dir($tmpMedia)) {
    mkdir($tmpMedia, 0755, true);
}
if (!defined('MEDIA_ROOT')) {
    define('MEDIA_ROOT', $tmpMedia);
}

$userA = 900001;
$userB = 900002;

// ---------------------------------------------------------------------------
// 1. Fail-closed defaults
// ---------------------------------------------------------------------------
assert_true(!rateb_runware_gateway_enabled(), 'gateway disabled by default');
assert_true(!rateb_runware_gateway_modality_enabled('image'), 'image modality disabled by default');
assert_true(!rateb_runware_gateway_modality_enabled('video'), 'video modality disabled by default');
assert_true(!rateb_runware_gateway_modality_enabled('text'), 'text modality disabled by default');
assert_true(!rateb_runware_gateway_modality_enabled('music'), 'music modality disabled by default');
assert_true(!rateb_runware_gateway_modality_enabled('sfx'), 'sfx modality disabled by default');
assert_true(!rateb_runware_gateway_modality_enabled('tts'), 'tts modality disabled by default');
assert_true(!rateb_runware_gateway_customer_dispatch_allowed('video'), 'customer dispatch blocked by default');

$r = rateb_runware_gateway_preflight('video', ['user_id' => $userA]);
assert_eq($r['ok'], false, 'preflight fails when gateway disabled');
assert_eq($r['code'], 'gateway_disabled', 'preflight code gateway_disabled');

$r = rateb_runware_gateway_execute('image', ['user_id' => $userA]);
assert_eq($r['ok'], false, 'execute fails when gateway disabled');
assert_eq($r['code'], 'gateway_disabled', 'execute code gateway_disabled');

// ---------------------------------------------------------------------------
// 2. Auth / tenant required (shared key ≠ isolation)
// ---------------------------------------------------------------------------
$r = rateb_runware_gateway_preflight('video', []);
assert_eq($r['code'], 'tenant_required', 'missing user_id → tenant_required');

$r = rateb_runware_gateway_preflight('video', ['user_id' => 0]);
assert_eq($r['code'], 'tenant_required', 'user_id 0 → tenant_required');

$r = rateb_runware_gateway_execute('sfx', ['user_id' => -1]);
assert_eq($r['code'], 'tenant_required', 'negative user_id → tenant_required');

$pathBad = rateb_runware_ledger_path_for_user(0);
assert_eq($pathBad['ok'], false, 'ledger path rejects user 0');
assert_eq($pathBad['code'], 'tenant_required', 'ledger path code tenant_required');

$appendBad = rateb_runware_ledger_append(0, ['event' => 'test']);
assert_eq($appendBad['ok'], false, 'ledger append rejects user 0');

// ---------------------------------------------------------------------------
// 3. Voice reserved — every speech/TTS alias (no voice files loaded)
// ---------------------------------------------------------------------------
$voiceAliases = rateb_runware_registry_voice_aliases();
assert_true(count($voiceAliases) >= 8, 'voice alias list populated');
foreach ($voiceAliases as $alias) {
    assert_true(rateb_runware_registry_is_voice_modality($alias), "is_voice {$alias}");
    assert_true(!rateb_runware_gateway_modality_enabled($alias), "modality_enabled false for {$alias}");
    $pr = rateb_runware_gateway_preflight($alias, ['user_id' => $userA]);
    assert_eq($pr['code'], 'voice_reserved', "preflight voice_reserved for {$alias}");
    $ex = rateb_runware_gateway_execute($alias, ['user_id' => $userA]);
    assert_eq($ex['code'], 'voice_reserved', "execute voice_reserved for {$alias}");
    $res = rateb_runware_registry_resolve($alias, 'default');
    assert_eq($res['code'], 'voice_reserved', "resolve voice_reserved for {$alias}");
}

// ---------------------------------------------------------------------------
// 4. Registry: unknown modality / unknown tier / unverified / pending AIR
// ---------------------------------------------------------------------------
assert_eq(rateb_runware_registry_resolve('bogus', 'default')['code'], 'unknown_modality', 'unknown modality');
assert_eq(rateb_runware_registry_model('video', 'nonexistent_tier'), null, 'unknown tier returns null (no silent fallback)');
assert_eq(rateb_runware_registry_resolve('video', 'nonexistent_tier')['code'], 'unknown_model', 'unknown tier → unknown_model');

$textRes = rateb_runware_registry_resolve('text', 'default');
assert_eq($textRes['ok'], true, 'text docs-verified model resolves');
assert_eq((string) ($textRes['model']['air_id'] ?? ''), 'deepseek:v4.1@flash-1214', 'text AIR deepseek flash-1214');

$imgRes = rateb_runware_registry_resolve('image', 'default');
assert_eq($imgRes['ok'], true, 'image docs-verified model resolves');
assert_eq((string) ($imgRes['model']['air_id'] ?? ''), 'bfl:flux@3-image-klein', 'image AIR flux klein');

assert_true(!rateb_runware_registry_air_id_valid(''), 'empty AIR invalid');
assert_true(!rateb_runware_registry_air_id_valid('pending:foo'), 'pending AIR invalid');
assert_true(rateb_runware_registry_air_id_valid('pixverse:1@7'), 'pixverse AIR valid shape');
assert_true(!rateb_runware_registry_air_id_valid('!!'), 'junk AIR invalid');

$vid = rateb_runware_registry_resolve('video', 'default');
assert_eq($vid['ok'], true, 'verified video model resolves');
assert_true(isset($vid['model']['hard_ceiling_usd']) && (float) $vid['model']['hard_ceiling_usd'] > 0, 'video ceiling > 0');

// ---------------------------------------------------------------------------
// 5. Per-customer ledger isolation (no points/billing)
// ---------------------------------------------------------------------------
$a1 = rateb_runware_ledger_append($userA, [
    'event' => 'scaffold_test',
    'modality' => 'video',
    'air_id' => 'pixverse:1@7',
    'estimated_usd' => 0.25,
    'status' => 'test_only',
]);
assert_eq($a1['ok'], true, 'ledger append user A');

$a2 = rateb_runware_ledger_append($userA, [
    'event' => 'scaffold_test',
    'modality' => 'video',
    'estimated_usd' => 0.10,
]);
assert_eq($a2['ok'], true, 'ledger append user A second');

$b1 = rateb_runware_ledger_append($userB, [
    'event' => 'scaffold_test',
    'modality' => 'video',
    'estimated_usd' => 0.40,
]);
assert_eq($b1['ok'], true, 'ledger append user B');

$sumA = rateb_runware_ledger_sum_usd($userA);
$sumB = rateb_runware_ledger_sum_usd($userB);
assert_true(abs($sumA - 0.35) < 1e-6, "user A sum isolated (got {$sumA})");
assert_true(abs($sumB - 0.40) < 1e-6, "user B sum isolated (got {$sumB})");

$pathA = rateb_runware_ledger_path_for_user($userA);
$pathB = rateb_runware_ledger_path_for_user($userB);
assert_true($pathA['ok'] && $pathB['ok'], 'ledger paths ok');
assert_true($pathA['path'] !== $pathB['path'], 'ledger files are per-user');

$line = file_get_contents((string) $pathA['path']);
assert_true(is_string($line) && str_contains($line, '"points_touched":false'), 'ledger never marks points touched');
assert_true(is_string($line) && str_contains($line, '"billing_touched":false'), 'ledger never marks billing touched');

putenv('RATEB_RUNWARE_USER_DAILY_CAP_USD=0.30');
$cap = rateb_runware_ledger_check_daily_cap($userA, 0.01, rateb_runware_ledger_default_daily_cap_usd());
assert_eq($cap['ok'], false, 'daily cap blocks when used+add exceeds');
assert_eq($cap['code'], 'daily_cap_exceeded', 'daily_cap_exceeded code');
putenv('RATEB_RUNWARE_USER_DAILY_CAP_USD');

// ---------------------------------------------------------------------------
// 6. Flags off → customer cannot dispatch (even with key present)
// ---------------------------------------------------------------------------
putenv('RUNWARE_API_KEY=test-key-not-for-production-use');
assert_true(rateb_runware_gateway_api_key_configured(), 'test key presence detected');
assert_true(!rateb_runware_gateway_customer_dispatch_allowed('video'), 'dispatch still blocked with key but flags off');
$r = rateb_runware_gateway_execute('video', ['user_id' => $userA, 'estimated_usd' => 0.1]);
assert_eq($r['code'], 'gateway_disabled', 'execute still gateway_disabled with key present');

// ---------------------------------------------------------------------------
// 7. Flags on + verified model → still no HTTP (customer_dispatch_disarmed)
// ---------------------------------------------------------------------------
putenv('RATEB_RUNWARE_GATEWAY_ENABLED=1');
putenv('RATEB_RUNWARE_VIDEO_ENABLED=1');
putenv('RATEB_RUNWARE_CUSTOMER_PAID_APPROVED');
putenv('RATEB_RUNWARE_CUSTOMER_LIVE_DISPATCH');
assert_true(rateb_runware_gateway_enabled(), 'gateway flag on for test');
assert_true(rateb_runware_gateway_modality_enabled('video'), 'video flag on for test');
assert_true(!rateb_runware_gateway_customer_dispatch_allowed('video'), 'customer_dispatch_allowed false without paid approval');

$r = rateb_runware_gateway_preflight('video', [
    'user_id' => $userA,
    'estimated_usd' => 0.05,
]);
assert_eq($r['ok'], false, 'preflight still fails with flags on but paid disarmed');
assert_eq($r['code'], 'customer_dispatch_disarmed', 'flags on → customer_dispatch_disarmed (no HTTP)');

$r = rateb_runware_gateway_execute('video', [
    'user_id' => $userA,
    'estimated_usd' => 0.05,
]);
assert_eq($r['code'], 'customer_dispatch_disarmed', 'execute never reaches provider without paid approval');

// Over ceiling
$r = rateb_runware_gateway_preflight('video', [
    'user_id' => $userA,
    'estimated_usd' => 9.99,
]);
assert_eq($r['code'], 'over_ceiling', 'over_ceiling enforced');

// Image docs-verified but customer paid still disarmed
putenv('RATEB_RUNWARE_IMAGE_ENABLED=1');
$r = rateb_runware_gateway_preflight('image', ['user_id' => $userA, 'estimated_usd' => 0.01]);
assert_eq($r['code'], 'customer_dispatch_disarmed', 'image docs-verified still disarmed without paid approval');

// Unknown model with flags on
$r = rateb_runware_gateway_preflight('video', ['user_id' => $userA, 'tier' => 'nope', 'estimated_usd' => 0.01]);
assert_eq($r['code'], 'unknown_model', 'unknown tier blocked with flags on');

// Missing key with flags on
putenv('RUNWARE_API_KEY');
$r = rateb_runware_gateway_preflight('video', ['user_id' => $userA, 'estimated_usd' => 0.01]);
assert_eq($r['code'], 'api_key_missing', 'api_key_missing when unset');

// Restore presence key then disable flags again
putenv('RUNWARE_API_KEY=test-key-not-for-production-use');
putenv('RATEB_RUNWARE_GATEWAY_ENABLED');
putenv('RATEB_RUNWARE_VIDEO_ENABLED');
putenv('RATEB_RUNWARE_IMAGE_ENABLED');
putenv('RUNWARE_API_KEY');

// ---------------------------------------------------------------------------
// 8. Integration points map + customer cutover wiring (via facade, not raw curl)
// ---------------------------------------------------------------------------
$points = rateb_runware_registry_integration_points();
foreach (['image', 'video', 'text', 'music', 'sfx', 'tts', 'voice'] as $m) {
    assert_true(isset($points[$m]), "integration point documented for {$m}");
    assert_true(isset($points[$m]['customer_entry']), "customer_entry for {$m}");
    assert_true(isset($points[$m]['status']), "status for {$m}");
}
assert_eq($points['voice']['status'], 'excluded_from_runware_tts_phase_no_fallback', 'legacy voice aliases stay excluded');
assert_true(str_contains((string) $points['tts']['status'], 'docs_verified_transport'), 'tts transport status');
assert_true(str_contains((string) $points['text']['status'], 'docs_verified_transport'), 'text transport status');
assert_true(str_contains((string) $points['image']['status'], 'docs_verified_transport'), 'image transport status');
assert_true(str_contains((string) $points['video']['status'], 'docs_verified_transport'), 'video transport status');

$gatewayPhp = file_get_contents($root . '/app/ai/runware/gateway.php');
assert_true(is_string($gatewayPhp) && !str_contains($gatewayPhp, 'curl_'), 'gateway has no curl_');
assert_true(is_string($gatewayPhp) && !preg_match('/file_get_contents\s*\(\s*[\'"]https?:/', $gatewayPhp), 'gateway has no HTTP file_get_contents');

$wiredFacades = [
    $root . '/app/ai/generate.php' => 'rateb_runware_customer_generate',
    $root . '/app/ai/image-providers.php' => 'rateb_runware_customer_image_sync',
    $root . '/app/ai/image.php' => 'rateb_runware_customer_cutover_active',
    $root . '/app/video/provider.php' => 'CustomerRunwareVideoProvider',
];
foreach ($wiredFacades as $cf => $needle) {
    assert_true(is_file($cf), 'wired file exists: ' . basename($cf));
    $src = (string) file_get_contents($cf);
    assert_true(str_contains($src, $needle), 'cutover wire present: ' . basename($cf) . " → {$needle}");
}

$voiceFiles = [
    $root . '/app/ai/voice.php',
    $root . '/app/ai/easyvoice.php',
    $root . '/app/ai/hamsa.php',
    $root . '/app/ai/sawtak.php',
    $root . '/app/ai/namaa.php',
];
foreach ($voiceFiles as $vf) {
    if (!is_file($vf)) {
        continue;
    }
    $src = (string) file_get_contents($vf);
    assert_true(
        !str_contains($src, 'rateb_runware_gateway_')
        && !str_contains($src, 'runware/gateway.php'),
        'voice file untouched by gateway: ' . basename($vf)
    );
}

$callers = rateb_runware_gateway_allowed_callers_phase();
assert_true(in_array('tests/runware-gateway-scaffold.php', $callers, true), 'scaffold test listed as allowed caller');

// Public labels never expose vendor brands
assert_eq(rateb_runware_registry_public_label('video'), 'video', 'public label video');
assert_eq(rateb_runware_registry_public_label('tts'), 'tts', 'public label tts');
assert_eq(rateb_runware_registry_resolve('tts', 'default')['model']['air_id'] ?? '', 'xai:tts@0', 'tts AIR registered');
assert_true(!str_contains(rateb_runware_registry_public_label('image'), 'flux'), 'no flux in public label');
assert_true(!str_contains(rateb_runware_registry_public_label('video'), 'pixverse'), 'no pixverse in public label');

// Cleanup test ledger files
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
