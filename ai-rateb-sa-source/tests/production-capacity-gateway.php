<?php
declare(strict_types=1);

/**
 * Production capacity gateway unit checks (no live provider spend).
 */

require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/video/engine.php';
require_once __DIR__ . '/../app/video/production-capacity.php';

$failures = 0;
function check(bool $ok, string $name): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    if (!$ok) {
        $failures++;
    }
}

$msg = rateb_video_message('no_verified_video_capacity', false);
check(str_contains($msg, 'No verified video capacity'), 'capacity message exists');
check(str_contains($msg, 'No credits were charged'), 'capacity message is zero-charge');

$statePath = rateb_video_production_capacity_path();
$backup = is_readable($statePath) ? (string) file_get_contents($statePath) : null;

rateb_video_production_mark_create('test_provider_x', false, 'http_429');
check(rateb_video_production_create_blocked('test_provider_x') === true, 'create 429 blocks provider');
rateb_video_production_mark_create('test_provider_x', true, 'accepted');
check(rateb_video_production_create_blocked('test_provider_x') === false, 'accepted clears create block');

$preflight = rateb_video_production_preflight(false);
check(is_array($preflight['snapshot']['providers'] ?? null), 'preflight returns provider snapshot');
check(array_key_exists('funded_usd_estimate', $preflight['snapshot']), 'preflight reports funded estimate');
check(array_key_exists('commercially_ready', $preflight['snapshot']), 'preflight reports commercial readiness');
check(!empty($preflight['snapshot']['policy']['no_auto_topup']), 'policy forbids auto top-up');
check(!empty($preflight['snapshot']['policy']['health_probe_not_create_proof']), 'policy rejects health-as-create-proof');
check(!empty($preflight['snapshot']['policy']['no_fake_complete']), 'policy forbids fake complete');

$capacitySource = (string) file_get_contents(__DIR__ . '/../app/video/production-capacity.php');
check(!str_contains($capacitySource, 'count($ready) >= 3'), 'commercial readiness no longer requires three providers');
check(str_contains($capacitySource, "in_array('runware', \$ready, true)"), 'open gate requires the sole Runware provider');

// commercially_ready must not be true on free promotional quota alone.
$snap = $preflight['snapshot'];
$funded = (float) ($snap['funded_usd_estimate'] ?? 0);
if ($funded < 1.0) {
    check($snap['commercially_ready'] === false, 'not commercially ready without funded USD >= 1');
} else {
    check(is_bool($snap['commercially_ready']), 'commercial readiness is boolean when funded');
}
$open = rateb_video_production_campaign_open_allowed(false);
check(is_bool($open['commercially_ready'] ?? null), 'open_allowed reports commercial readiness');
if ($funded < 1.0 || empty($preflight['ready'])) {
    check(($open['ok'] ?? true) === false, 'open_allowed stays closed without Runware readiness and $1 funding');
}

if ($backup === null) {
    @unlink($statePath);
} else {
    @file_put_contents($statePath, $backup, LOCK_EX);
}

echo $failures === 0 ? "OK production-capacity-gateway\n" : "FAILED production-capacity-gateway ({$failures})\n";
exit($failures === 0 ? 0 : 1);
