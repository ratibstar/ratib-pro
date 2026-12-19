<?php
declare(strict_types=1);

/**
 * Dashboard campaign preview scene visibility.
 * Offline only. No campaign creation, provider calls, generation, or spend.
 */

$root = dirname(__DIR__);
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

$jsSrc = (string) file_get_contents($root . '/public/assets/js/app.js');
$cssSrc = (string) file_get_contents($root . '/public/assets/css/app.css');
$navSrc = (string) file_get_contents($root . '/app/nav.php');
$dashSrc = (string) file_get_contents($root . '/dashboard.php');

assert_true(str_contains($cssSrc, '.campaign-modal .sfx-cue-row[hidden] { display: none !important; }'), 'campaign modal keeps the hidden SFX row CSS rule');
assert_true(str_contains($navSrc, 'data-campaign-video-preview="1"'), 'dashboard campaign modal includes the non-persisting video preview');
assert_true(str_contains($navSrc, 'rateb_campaign_creation_capacity_gate()'), 'dashboard campaign modal reads the same capacity gate as backend enforcement');
assert_true(str_contains($navSrc, 'rateb_runware_tts_campaign_voice_select_html'), 'dashboard campaign modal shows the documented Runware voice selector');
assert_true(str_contains($navSrc, 'data-capacity-ok='), 'dashboard campaign modal exposes capacity availability on the create form');
assert_true(str_contains($navSrc, 'rateb_campaign_sfx_cues_fields($ar, [], 1)'), 'dashboard preview starts with one visible SFX scene');
assert_true(!str_contains($dashSrc, 'data-campaign-points-total'), 'dashboard page has no campaign points-total element');
assert_true(str_contains($jsSrc, 'function ratebRecalcCampaignSfxScenes()'), 'scene visibility has its own recalc function');
assert_true(str_contains($jsSrc, 'function ratebRecalcCampaignPoints()'), 'points calculation remains a separate function');
assert_true((bool) preg_match('/function ratebRecalcCampaignPoints\(\) \{\s*ratebRecalcCampaignSfxScenes\(\);\s*var box = document\.querySelector\(\'\[data-campaign-points-total\]\'\);\s*if \(!box\) return;/s', $jsSrc), 'points recalc updates scenes before returning when the points box is absent');
assert_true(str_contains($jsSrc, 'videoSeconds === 30 ? 3'), 'scene count still maps 30s to three scenes');
assert_true(str_contains($jsSrc, "node.addEventListener('change', ratebRecalcCampaignPoints)"), 'duration change still enters the shared recalc handler');

$node = trim((string) shell_exec('node -v'));
assert_true($node !== '', 'node is available for the dashboard preview event-flow test');

$jsdomPath = getenv('RATEB_JSDOM_PATH') ?: '';
if ($jsdomPath === '') {
    $tempJsdom = rtrim((string) sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'rateb-jsdom-test' . DIRECTORY_SEPARATOR . 'node_modules';
    if (is_dir($tempJsdom . DIRECTORY_SEPARATOR . 'jsdom')) {
        $jsdomPath = $tempJsdom;
    }
}

$cmd = 'node ' . escapeshellarg($root . '/tests/campaign-preview-scene-visibility.js');
$descriptors = [
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
];
if ($jsdomPath !== '') {
    putenv('RATEB_JSDOM_PATH=' . $jsdomPath);
    $existing = (string) getenv('NODE_PATH');
    putenv('NODE_PATH=' . $jsdomPath . ($existing !== '' ? PATH_SEPARATOR . $existing : ''));
}
$proc = proc_open($cmd, $descriptors, $pipes, $root);
assert_true(is_resource($proc), 'dashboard preview event-flow process starts');
$stdout = is_resource($proc) ? (string) stream_get_contents($pipes[1]) : '';
$stderr = is_resource($proc) ? (string) stream_get_contents($pipes[2]) : '';
if (is_resource($proc)) {
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
} else {
    $code = 1;
}
echo $stdout;
if ($stderr !== '') {
    echo $stderr;
}
assert_true($code === 0, 'dashboard preview duration changes update scenes without the points-total element');

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
