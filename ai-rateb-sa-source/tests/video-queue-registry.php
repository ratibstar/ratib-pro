<?php
declare(strict_types=1);

/**
 * Unit checks for provider registry cooldown + queue defer semantics (no live API calls).
 */

$root = dirname(__DIR__);
require_once $root . '/app/video/provider.php';
require_once $root . '/app/video/registry.php';
require_once $root . '/app/video/queue.php';
require_once $root . '/app/video/free-quota.php';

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

if (!defined('MEDIA_ROOT')) {
    define('MEDIA_ROOT', sys_get_temp_dir() . '/rateb_media_' . bin2hex(random_bytes(3)));
}
@mkdir((string) MEDIA_ROOT, 0700, true);

rateb_video_registry_save(['providers' => []]);
check(rateb_video_registry_in_cooldown('runware') === false, 'runware starts without cooldown');

rateb_video_registry_mark_cooldown('runware', 'http_429', 120);
check(rateb_video_registry_in_cooldown('runware') === true, 'runware enters cooldown after 429');

$routes = rateb_video_registry_eligible_routes();
$runwareRoute = null;
foreach ($routes as $route) {
    if ($route['provider'] === 'runware') {
        $runwareRoute = $route;
        break;
    }
}
check(is_array($runwareRoute), 'eligible routes include runware');
check(rateb_video_free_provider_order() === ['runware'], 'provider order is Runware-only');
check(rateb_video_registry_paid_approved() === false || rateb_video_registry_paid_approved() === true, 'paid approval flag readable');

rateb_video_registry_clear_cooldown('runware', 'test');
check(rateb_video_registry_in_cooldown('runware') === false, 'runware cooldown clears');

check(rateb_video_queue_max_attempts() >= 10, 'max attempts configured');
check(rateb_video_queue_per_user_cap() === 1, 'per-user worker cap is 1');
check(rateb_video_free_error_is_quota('http_429') === false, 'http_429 is not permanent quota exhaustion');
check(rateb_video_free_error_is_quota('rejected_credit') === true, 'rejected_credit remains quota exhaustion');

echo $failed === 0 ? "ALL_PASS\n" : "FAILED={$failed}\n";
exit($failed === 0 ? 0 : 1);
