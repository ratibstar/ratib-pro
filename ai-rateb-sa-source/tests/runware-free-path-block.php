<?php
declare(strict_types=1);

/**
 * Fix 1 — Customer/free path must never reach Runware videoInference transport.
 * No HTTP: exception before request(); combinations of entitlements/flags covered.
 */

$testMediaRoot = sys_get_temp_dir() . '/rateb-rw-freeblock-' . bin2hex(random_bytes(4));
mkdir($testMediaRoot, 0700, true);
define('MEDIA_ROOT', $testMediaRoot);

require_once __DIR__ . '/../app/video/provider.php';
require_once __DIR__ . '/../app/video/free-quota.php';
require_once __DIR__ . '/../app/video/free-adapters.php';
require_once __DIR__ . '/../app/video/owner-free-proof.php';

register_shutdown_function(static function () use ($testMediaRoot): void {
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($testMediaRoot, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $file) {
        $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
    }
    @rmdir($testMediaRoot);
});

$failures = 0;
$passed = 0;
function check(bool $ok, string $name): void
{
    global $failures, $passed;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    if ($ok) {
        $passed++;
    } else {
        $failures++;
    }
}

$envKeys = [
    'RUNWARE_API_KEY', 'RATEB_RUNWARE_PAID_APPROVED', 'RATEB_RUNWARE_FREE_ENTITLEMENT',
    'RATEB_RUNWARE_VIDEO_MODEL', 'RATEB_VIDEO_PAID_APPROVED', 'RATEB_RUNWARE_OWNER_LIVE_DISPATCH',
    'RATEB_RUNWARE_GATEWAY_ENABLED', 'RATEB_RUNWARE_VIDEO_ENABLED',
];
foreach ($envKeys as $env) {
    putenv($env);
    unset($_ENV[$env], $_SERVER[$env]);
}
putenv('RUNWARE_API_KEY=runware-test-key-not-real');
putenv('RATEB_RUNWARE_VIDEO_MODEL=pixverse:1@7');
unset($GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT']);

$png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
$uuid = '11111111-2222-4333-8444-555555555555';

/**
 * @param array<string,string> $flags
 */
function assert_generate_blocked(array $flags, string $label, string $png, string $uuid): void
{
    foreach ([
        'RATEB_RUNWARE_PAID_APPROVED', 'RATEB_RUNWARE_FREE_ENTITLEMENT',
        'RATEB_VIDEO_PAID_APPROVED', 'RATEB_RUNWARE_GATEWAY_ENABLED', 'RATEB_RUNWARE_VIDEO_ENABLED',
    ] as $k) {
        putenv($k);
        unset($_ENV[$k], $_SERVER[$k]);
    }
    foreach ($flags as $k => $v) {
        putenv($k . '=' . $v);
        $_ENV[$k] = $v;
    }
    unset($GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT']);

    $rw = new RunwareVideoProvider();
    $blocked = false;
    $code = '';
    try {
        $rw->generateFromImage($png, 'free', 10, '16:9');
    } catch (RuntimeException $e) {
        $blocked = true;
        $code = $e->getMessage();
    }
    check($blocked && $code === 'owner_paid_proof_only', $label . ' generateFromImage blocked');

    $blocked2 = false;
    $code2 = '';
    try {
        $rw->generateFromImageWithDurableUuid($png, 'free', 10, $uuid);
    } catch (RuntimeException $e) {
        $blocked2 = true;
        $code2 = $e->getMessage();
    }
    check($blocked2 && $code2 === 'owner_paid_proof_only', $label . ' durable UUID entry blocked without inflight');
}

assert_generate_blocked([], 'default flags off', $png, $uuid);
assert_generate_blocked(['RATEB_RUNWARE_FREE_ENTITLEMENT' => '1'], 'free entitlement on', $png, $uuid);
assert_generate_blocked(['RATEB_RUNWARE_PAID_APPROVED' => '1'], 'paid approved without inflight', $png, $uuid);
assert_generate_blocked([
    'RATEB_RUNWARE_PAID_APPROVED' => '1',
    'RATEB_RUNWARE_FREE_ENTITLEMENT' => '1',
], 'paid+free entitlements without inflight', $png, $uuid);
assert_generate_blocked([
    'RATEB_RUNWARE_PAID_APPROVED' => '1',
    'RATEB_VIDEO_PAID_APPROVED' => '1',
    'RATEB_RUNWARE_GATEWAY_ENABLED' => '1',
    'RATEB_RUNWARE_VIDEO_ENABLED' => '1',
], 'gateway+video flags without inflight', $png, $uuid);

foreach (['RATEB_RUNWARE_PAID_APPROVED', 'RATEB_VIDEO_PAID_APPROVED', 'RATEB_RUNWARE_FREE_ENTITLEMENT', 'RATEB_RUNWARE_GATEWAY_ENABLED', 'RATEB_RUNWARE_VIDEO_ENABLED'] as $k) {
    putenv($k);
    unset($_ENV[$k], $_SERVER[$k]);
}
$GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT'] = true;
check(rateb_video_runware_paid_dispatch_allowed() === false, 'inflight without paid approval still disallows dispatch');
$blockedInfl = false;
$codeInfl = '';
try {
    (new RunwareVideoProvider())->generateFromImageWithDurableUuid($png, 'x', 10, $uuid);
} catch (RuntimeException $e) {
    $blockedInfl = true;
    $codeInfl = $e->getMessage();
}
check($blockedInfl && $codeInfl === 'owner_paid_proof_only', 'durable UUID blocked when paid approval off even with inflight');
unset($GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT']);

$src = (string) file_get_contents(__DIR__ . '/../app/video/runware-video-adapter.php');
$runwareClass = strpos($src, 'final class RunwareVideoProvider');
$genPos = strpos($src, 'function generateFromImage(string $imageDataUri', $runwareClass !== false ? $runwareClass : 0);
check($runwareClass !== false && $genPos !== false, 'Runware generateFromImage located');
$slice = substr($src, (int) $genPos, 500);
check(str_contains($slice, 'owner_paid_proof_only'), 'generateFromImage throws owner_paid_proof_only');
check(!str_contains($slice, 'videoInferenceSubmit'), 'generateFromImage does not call videoInferenceSubmit');
check(str_contains($src, 'never POST videoInference outside owner paid-proof inflight'), 'videoInferenceSubmit has paid-dispatch gate');

$shim = (string) file_get_contents(__DIR__ . '/../app/video/free-adapters.php');
check(!str_contains($shim, 'class Zhipu') && !str_contains($shim, 'ZhipuVideoProvider'), 'Zhipu provider removed from free-adapters shim');
check(rateb_video_owner_free_proof_allowed_providers() === [], 'legacy free-proof providers removed');
check(getenv('RATEB_RUNWARE_OWNER_LIVE_DISPATCH') === false || getenv('RATEB_RUNWARE_OWNER_LIVE_DISPATCH') === '', 'live dispatch unset');

echo $passed . ' passed, ' . $failures . ' failed' . PHP_EOL;
echo $failures === 0 ? "ALL_PASS\n" : "FAILED\n";
exit($failures === 0 ? 0 : 1);
