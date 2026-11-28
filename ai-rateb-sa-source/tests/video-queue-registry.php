<?php
declare(strict_types=1);

/**
 * Unit checks for provider registry cooldown + queue defer semantics (no live API calls).
 */

$root = dirname(__DIR__);
require_once $root . '/app/video/provider.php';
require_once $root . '/app/video/registry.php';
require_once $root . '/app/video/queue.php';

$failed = 0;
function check(bool $cond, string $label): void
{
    global $failed;
    if ($cond) {
        echo "OK  {$label}\n";
        return;
    }
    echo "FAIL {$label}\n";
    $failed++;
}

$path = sys_get_temp_dir() . '/rateb_video_registry_test_' . bin2hex(random_bytes(4)) . '.json';
// Shadow registry path via MEDIA_ROOT if defined; otherwise write through temporary monkey by copying functions' path.
// Direct file write using registry save after defining MEDIA_ROOT.
if (!defined('MEDIA_ROOT')) {
    define('MEDIA_ROOT', sys_get_temp_dir() . '/rateb_media_' . bin2hex(random_bytes(3)));
}
@mkdir((string) MEDIA_ROOT, 0700, true);

rateb_video_registry_save(['providers' => []]);
check(rateb_video_registry_in_cooldown('agnes') === false, 'agnes starts without cooldown');

rateb_video_registry_mark_cooldown('agnes', 'http_429', 120);
check(rateb_video_registry_in_cooldown('agnes') === true, 'agnes enters cooldown after 429');

$routes = rateb_video_registry_eligible_routes();
$agnesRoute = null;
foreach ($routes as $route) {
    if ($route['provider'] === 'agnes') {
        $agnesRoute = $route;
        break;
    }
}
check(is_array($agnesRoute) && $agnesRoute['reason'] === 'cooldown', 'eligible routes mark agnes cooldown');
check(rateb_video_registry_paid_approved() === false || rateb_video_registry_paid_approved() === true, 'paid approval flag readable');

rateb_video_registry_clear_cooldown('agnes', 'test');
check(rateb_video_registry_in_cooldown('agnes') === false, 'agnes cooldown clears');

check(rateb_video_queue_max_attempts() >= 10, 'max attempts configured');
check(rateb_video_queue_per_user_cap() === 1, 'per-user worker cap is 1');
check(rateb_video_free_error_is_quota('http_429') === false, 'http_429 is not permanent quota exhaustion');
check(rateb_video_free_error_is_quota('rejected_credit') === true, 'rejected_credit remains quota exhaustion');

echo $failed === 0 ? "ALL_PASS\n" : "FAILED={$failed}\n";
exit($failed === 0 ? 0 : 1);
