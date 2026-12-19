<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/video/engine.php';
require_once __DIR__ . '/../app/vision.php';

$failures = 0;
function check(bool $ok, string $name): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    if (!$ok) {
        $failures++;
    }
}

// Vision analysis was intentionally disabled in the Runware-only cutover.
// Do not restore rateb_video_apply_vision() or invent upload facts.
check(!function_exists('rateb_video_apply_vision'), 'removed vision helper stays absent');
check(rateb_vision_analyze('fake-image-bytes', 'image/jpeg') === null, 'vision analysis stays disabled');

$scenes = rateb_video_storyboard(
    ['id' => 3, 'product_name' => 'Dates'],
    ['creative_direction' => 'Warm light'],
    ['اطلب الخدمة اليوم'],
    [['id' => 9, 'source' => 'upload', 'original_name' => 'counter.jpg', 'vision' => ['summary' => 'A service counter with a green sign']]],
    5,
    ['primary_color' => '#0f766e']
);
check(count($scenes) === 1, 'one upload still plans one scene');
$prompt = (string) ($scenes[0]['prompt'] ?? '');
check(!str_contains($prompt, 'service counter') && !str_contains($prompt, 'green sign'), 'disabled vision does not inject upload analysis into the prompt');
check((string) ($scenes[0]['voiceover'] ?? '') === 'اطلب الخدمة اليوم', 'the voiceover stays the approved narration');
check((int) ($scenes[0]['image_id'] ?? 0) === 9, 'the upload remains the visual reference');

$plain = rateb_video_storyboard(['id' => 1, 'product_name' => 'Dates'], [], ['Approved line'], [['id' => 2, 'source' => 'ai']], 5);
check(!str_contains((string) ($plain[0]['prompt'] ?? ''), 'service counter'), 'a still without upload analysis adds no invented image facts');

exit($failures === 0 ? 0 : 1);
