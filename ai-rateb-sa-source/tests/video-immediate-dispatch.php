<?php
declare(strict_types=1);

/**
 * Immediate free-video dispatch semantics (no soft waiting queue).
 */

require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/video/engine.php';

$failures = 0;
function check(bool $ok, string $name): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    if (!$ok) {
        $failures++;
    }
}

$soft = [
    'status' => 'queued',
    'error_code' => 'provider_busy',
    'storyboard' => json_encode([['image_id' => 278, 'task_id' => '', 'status' => 'queued']], JSON_UNESCAPED_UNICODE),
];
$active = [
    'status' => 'processing',
    'error_code' => '',
    'storyboard' => json_encode([['image_id' => 278, 'task_id' => 'agnes:abc', 'status' => 'processing']], JSON_UNESCAPED_UNICODE),
];
check(rateb_video_job_is_legacy_soft_queue($soft) === true, 'legacy soft-queue detected');
check(rateb_video_job_is_active_generation($soft) === false, 'soft-queue is not active generation');
check(rateb_video_job_is_active_generation($active) === true, 'processing with task is active');
check(rateb_video_storyboard_has_task($active) === true, 'task id detected');
check(rateb_video_storyboard_has_task($soft) === false, 'empty task id');

$arBusy = rateb_video_message('provider_busy', true);
$enBusy = rateb_video_message('provider_busy', false);
check(!str_contains($arBusy, 'قائمة') && !str_contains($enBusy, 'queued'), 'busy message no longer promises a waiting queue');
check(str_contains($enBusy, 'No waiting job') || str_contains($enBusy, 'no credits'), 'busy message is immediate + zero charge');

echo $failures === 0 ? "OK video-immediate-dispatch\n" : "FAILED video-immediate-dispatch ({$failures})\n";
exit($failures === 0 ? 0 : 1);
