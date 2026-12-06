<?php
declare(strict_types=1);

/**
 * Offline checks for Direct Campaign-to-Video (no provider calls, $0 spend).
 */
$root = dirname(__DIR__);
require_once $root . '/app/video/engine.php';
require_once $root . '/app/video/campaign-capacity-gate.php';

function check(bool $ok, string $label): void
{
    echo ($ok ? 'PASS' : 'FAIL') . ' ' . $label . PHP_EOL;
    if (!$ok) {
        exit(1);
    }
}

$campaign = ['product_name' => "Luxury men's perfume", 'title' => 'Perfume', 'description' => 'Cinematic Saudi commercial'];
$strategy = ['creative_direction' => 'cinematic luxury', 'core_message' => 'اكتشف العطر الفاخر'];
$scenes = rateb_video_storyboard_direct_t2v($campaign, $strategy, ['اكتشف العطر الفاخر للرجل'], 10, [], 'ar', 'cinematic');
check(count($scenes) === 1, 'direct T2V storyboard has one scene');
check(($scenes[0]['mode'] ?? '') === 't2v', 'scene mode is t2v');
check((int) ($scenes[0]['image_id'] ?? -1) === 0, 'no required reference image');
check((int) ($scenes[0]['duration'] ?? 0) === 10, 'default duration 10s');
check(str_contains((string) ($scenes[0]['prompt'] ?? ''), 'cinematic'), 'cinematic prompt generated');

$emptyBoard = rateb_video_storyboard($campaign, $strategy, ['خط'], [], 10, [], 'ar');
check(($emptyBoard[0]['mode'] ?? '') === 't2v', 'empty images falls back to T2V storyboard');

$gateSource = file_get_contents($root . '/app/video/campaign-capacity-snapshot.php');
check(is_string($gateSource) && str_contains($gateSource, 'const RATEB_CAPACITY_MIN_INDEPENDENT = 3;'), 'creation gate requires primary+2 backups');
$openSource = file_get_contents($root . '/app/video/production-capacity.php');
check(is_string($openSource) && str_contains($openSource, 'count($ready) >= 3'), 'open_allowed requires 3 create-ready providers');
$engineSource = file_get_contents($root . '/app/video/engine.php');
check(is_string($engineSource) && str_contains($engineSource, 'generateFromText'), 'engine wires T2V generateFromText');
check(is_string($engineSource) && str_contains($engineSource, 'amix=inputs='), 'compose mixes VO+music+SFX');
check(is_file($root . '/app/ai/direct-produce.php'), 'direct-produce endpoint exists');
check(is_file($root . '/app/video/direct-campaign.php'), 'direct-campaign helper exists');

echo "ALL_OFFLINE_CHECKS_PASS\n";
