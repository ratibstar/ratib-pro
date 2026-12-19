<?php
declare(strict_types=1);

/**
 * Campaign duration contract: exactly 5, 10, 15, 20, or 30 seconds.
 * Offline only. No DB, provider calls, generation, or spend.
 * Phase 3 SFX association is checked only when the local Phase 3 files exist.
 */

$root = dirname(__DIR__);
require_once $root . '/app/video/engine.php';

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

$campaign = ['product_name' => 'عطر فاخر', 'title' => 'عطر', 'description' => 'إعلان'];
$strategy = ['creative_direction' => 'cinematic luxury', 'core_message' => 'اكتشف العطر'];
$copy = ['اكتشف العطر الفاخر'];
$images = [['id' => 4], ['id' => 9]];

$expectedSplit = [
    5 => [5],
    10 => [10],
    15 => [10, 5],
    20 => [10, 10],
    30 => [10, 10, 10],
];

assert_eq(rateb_video_allowed_campaign_seconds(), [5, 10, 15, 20, 30], 'allowed campaign durations are exactly 5/10/15/20/30');

foreach ($expectedSplit as $seconds => $clips) {
    $parsed = rateb_video_parse_campaign_seconds($seconds);
    assert_eq($parsed['ok'], true, $seconds . 's integer is accepted');
    assert_eq($parsed['seconds'], $seconds, $seconds . 's is not substituted');
    $parsedString = rateb_video_parse_campaign_seconds((string) $seconds);
    assert_eq($parsedString['ok'], true, $seconds . 's numeric string is accepted');
    assert_eq(rateb_video_clips($seconds), $clips, $seconds . 's keeps the existing scene split');
    assert_eq(rateb_video_provider_scene_seconds($seconds), $clips, $seconds . 's provider scenes match the split policy');

    $t2v = rateb_video_storyboard_direct_t2v($campaign, $strategy, $copy, $seconds, [], 'ar', 'cinematic');
    assert_eq(array_column($t2v, 'duration'), $clips, $seconds . 's T2V storyboard uses the split durations');
    assert_eq(array_sum(array_column($t2v, 'duration')), $seconds, $seconds . 's T2V storyboard totals the requested length');
    assert_eq(array_column($t2v, 'scene'), range(1, count($clips)), $seconds . 's T2V scenes stay numbered in order');

    $board = rateb_video_storyboard($campaign, $strategy, $copy, $images, $seconds, [], 'ar', true);
    assert_eq(array_column($board, 'duration'), $clips, $seconds . 's image storyboard uses the split durations');
    assert_eq(count($board), count($clips), $seconds . 's image storyboard scene count matches the split');
}

$invalid = [null, '', ' ', '15.0', '15.9', '015', '05', 'ten', '15s', 0, 4, 8, 12, 14, 16, 25, 40, -5, 5.0, true, false, [15]];
foreach ($invalid as $raw) {
    $parsed = rateb_video_parse_campaign_seconds($raw);
    assert_eq($parsed['ok'], false, 'invalid duration rejected: ' . var_export($raw, true));
    assert_eq($parsed['code'], 'invalid_duration', 'invalid duration code: ' . var_export($raw, true));
}

foreach ([0, 4, 8, 12, 25, 40] as $bad) {
    assert_eq(rateb_video_clips($bad), [], $bad . 's produces no scene split');
    assert_eq(rateb_video_storyboard_direct_t2v($campaign, $strategy, $copy, $bad, [], 'ar'), [], $bad . 's T2V storyboard is empty');
    assert_eq(rateb_video_duration_code(['code' => 'growth', 'price_sar' => '199.00', 'video_max_seconds' => 30], $bad), 'invalid_duration', $bad . 's is rejected by plan duration validation');
}

assert_eq(rateb_video_storyboard_direct_t2v($campaign, $strategy, $copy, 0, [], 'ar'), [], 'zero duration is not replaced with 10s');
assert_true(rateb_video_message('invalid_duration', false) !== 'The video could not be generated.', 'invalid duration has a dedicated English message');
assert_true(str_contains(rateb_video_message('invalid_duration', false), '5, 10, 15, 20, or 30'), 'English duration message lists the supported lengths');
assert_true(str_contains(rateb_video_message('invalid_duration', true), '5 أو 10 أو 15 أو 20 أو 30'), 'Arabic duration message lists the supported lengths');

$phase3 = $root . '/app/video/campaign-sfx.php';
if (is_file($phase3)) {
    require_once $phase3;
    foreach ($expectedSplit as $seconds => $clips) {
        $split = rateb_video_storyboard_direct_t2v($campaign, $strategy, $copy, $seconds, [], 'ar', 'cinematic');
        $cueMap = [];
        foreach ($clips as $index => $clipSeconds) {
            $cueMap[$index + 1] = 'scene ' . ($index + 1) . ' cue ' . $seconds . 's';
        }
        $attached = rateb_campaign_sfx_apply_explicit_cues($split, ['sfx_cues' => $cueMap]);
        $reapplied = rateb_campaign_sfx_apply_explicit_cues($attached, ['sfx_cues' => $cueMap]);
        $jobs = rateb_campaign_sfx_cues_from_scenes($reapplied);
        assert_eq(count($jobs), count($clips), $seconds . 's keeps exactly one cue job per scene');
        $seen = [];
        $elapsed = 0.0;
        foreach ($reapplied as $index => $scene) {
            $sceneNo = $index + 1;
            $expectedCue = $cueMap[$sceneNo];
            assert_eq($scene['scene'] ?? 0, $sceneNo, $seconds . 's scene number stays ' . $sceneNo);
            assert_eq($scene['sfx_cue'] ?? '', $expectedCue, $seconds . 's cue stays on original scene ' . $sceneNo);
            assert_true(!isset($seen[$scene['sfx_cue'] ?? '']), $seconds . 's cue is not duplicated onto another scene');
            $seen[$scene['sfx_cue'] ?? ''] = true;
            assert_eq($jobs[$index]['scene'] ?? 0, $sceneNo, $seconds . 's sfx job stays bound to scene ' . $sceneNo);
            assert_eq($jobs[$index]['start_seconds'] ?? -1, $elapsed, $seconds . 's scene ' . $sceneNo . ' cue starts at the split offset');
            $elapsed += (float) $clips[$index];
        }
    }
}

$produceSrc = (string) file_get_contents($root . '/app/ai/direct-produce.php');
$directSrc = (string) file_get_contents($root . '/app/video/direct-campaign.php');
$videoSrc = (string) file_get_contents($root . '/app/ai/video.php');
$engineSrc = (string) file_get_contents($root . '/app/video/engine.php');
$plansSrc = (string) file_get_contents($root . '/app/plans.php');
assert_true(!str_contains($directSrc, 'max(4, min(12'), 'direct produce no longer clamps to 4-12s');
assert_true(!str_contains($produceSrc, '$seconds < 4'), 'direct-produce no longer substitutes durations under 4s');
assert_true(!str_contains($produceSrc, "?? 10"), 'direct-produce no longer defaults missing duration to 10s');
assert_true(!str_contains($videoSrc, "?? 5"), 'video start no longer defaults missing duration to 5s');
assert_true(!str_contains($engineSrc, '$planSeconds > 0 ? $planSeconds : 10'), 'T2V storyboard no longer substitutes 10s');
assert_true(str_contains($produceSrc, 'rateb_video_parse_campaign_seconds'), 'direct-produce uses the shared duration parser');
assert_true(str_contains($videoSrc, 'rateb_video_parse_campaign_seconds'), 'video.php uses the shared duration parser');
assert_true(str_contains($directSrc, 'rateb_video_parse_campaign_seconds'), 'direct produce start uses the shared duration parser');
assert_true(str_contains($engineSrc, 'rateb_video_parse_campaign_seconds'), 'video engine uses the shared duration parser');
assert_true(str_contains($plansSrc, "preg_match('/^(5|10|15|20|30)$/'"), 'duration parser accepts only canonical supported values');
foreach ([$produceSrc, $directSrc, $videoSrc, $engineSrc, $plansSrc] as $src) {
    assert_true(!str_contains($src, 'campaign-sfx.php'), 'duration release file does not include campaign-sfx.php');
    assert_true(!str_contains($src, 'campaign-audio.php'), 'duration release file does not include campaign-audio.php');
    assert_true(!str_contains($src, 'campaign-music.php'), 'duration release file does not include campaign-music.php');
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
