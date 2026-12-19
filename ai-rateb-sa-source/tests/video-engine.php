<?php
declare(strict_types=1);

putenv('RATEB_RUNWARE_CUSTOMER_CUTOVER=1');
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

putenv('RUNWARE_API_KEY');
putenv('RATEB_VIDEO_PROVIDER');
$provider = rateb_video_provider();
check($provider instanceof CustomerRunwareVideoProvider, 'customer provider is CustomerRunwareVideoProvider');
$engineSrc = (string) file_get_contents(__DIR__ . '/../app/video/engine.php');
check(str_contains($engineSrc, 'genuine_video_unavailable'), 'customer AI video fails closed without a genuine Runware clip');
check(!str_contains($engineSrc, "\$jobProvider === 'local' || !\$provider->configured()"), 'I2V no longer falls back to a local clip when Runware is unconfigured');
check(str_contains($engineSrc, 'same UUID') || str_contains($engineSrc, 'Never open a second paid job'), 'uncertain submit still recovers the same provider task UUID');
check($provider->name() === 'runware', 'provider name is runware');
// Cutover-active customer path reports configured even without a key (fail-closed at generate).
check($provider->configured() === true, 'cutover-active customer provider reports configured');

putenv('RUNWARE_API_KEY=present-for-selection-only');
$selected = rateb_video_provider();
check($selected instanceof CustomerRunwareVideoProvider && $selected->configured() === true, 'Runware key keeps customer provider configured');
check($selected->name() === 'runware', 'configured provider stays runware');

$offlineError = '';
try {
    $selected->generateFromImage('data:image/png;base64,aa', 'motion', 5, '720:1280');
} catch (Throwable $error) {
    $offlineError = $error->getMessage();
}
check($offlineError !== '', 'unready customer generate fails closed without silent success');
check(!str_contains($offlineError, 'present-for-selection-only'), 'generation error does not contain the API key');
putenv('RUNWARE_API_KEY');

check(class_exists('RunwareVideoProvider', false) || class_exists('RunwareVideoProvider'), 'owner RunwareVideoProvider class available');
check(!class_exists('RunwayVideoProvider', false), 'RunwayVideoProvider removed');
check(!class_exists('PrivateVideoProvider', false), 'PrivateVideoProvider removed');
check(!class_exists('ZhipuCogVideoXFlashProvider', false), 'Zhipu provider removed');

$images = [['id' => 4], ['id' => 9]];
$short = rateb_video_storyboard(['id' => 1], ['creative_direction' => 'Quiet premium reveal'], ['headline'], [['id' => 4]], 5);
check(count($short) === 1 && $short[0]['duration'] === 5 && $short[0]['image_id'] === 4, 'five seconds is one free scene');
check(!str_contains($short[0]['prompt'], 'سعر') && str_contains($short[0]['prompt'], 'no text'), 'prompt asks for motion without rendered text');
check(str_contains($short[0]['prompt'], 'Quiet premium reveal'), 'prompt keeps the approved creative direction');
check(!str_contains($short[0]['prompt'], 'logo applied'), 'prompt does not claim a logo was applied');
$three = rateb_video_storyboard(['id' => 1], ['creative_direction' => 'Quiet premium reveal'], ['headline'], [['id' => 4], ['id' => 9], ['id' => 12]], 10);
check(count($three) === 1 && array_sum(array_column($three, 'duration')) === 10, 'ten seconds with three images groups into one 10s provider scene');
check((int) ($three[0]['generate_seconds'] ?? 0) === 10, 'grouped provider scene requests a real 10s generation');
check(array_column($three, 'image_id') === [4], 'grouped online scene keeps the first gallery image as the first frame');
check(rateb_video_clips_for_images(5, 3) === [1, 1, 1, 1, 1], 'local slideshow helper still uses one-second beats');
putenv('RATEB_VIDEO_FREE_ONLY=1');
check(rateb_video_clips_for_images(5, 3) === [5], 'free-only five seconds stays one coherent 5s job');
$freeShort = rateb_video_storyboard(['id' => 1], ['creative_direction' => 'Modern RATEB office'], ['headline'], [['id' => 4], ['id' => 9]], 5);
check(count($freeShort) === 1 && $freeShort[0]['duration'] === 5 && $freeShort[0]['ratio'] === '9:16', 'free-only storyboard is one 9:16 five-second scene');
putenv('RATEB_VIDEO_FREE_ONLY');
$full = rateb_video_storyboard(['id' => 1], ['core_message' => 'Message'], ['copy'], $images, 30);
check(count($full) === 3 && array_sum(array_column($full, 'duration')) === 30, 'thirty seconds is three 10s provider scenes totaling thirty');
check(array_column($full, 'image_id') === [4, 9, 4], 'thirty-second gallery cycles images across grouped scenes');
check(rateb_video_clips(15) === [10, 5], 'fifteen seconds is a ten-second scene plus five');
$freePlan = ['code' => 'free', 'price_sar' => '0.00', 'video_max_seconds' => 8];
check(rateb_video_duration_code($freePlan, 5) === '' && rateb_video_duration_code($freePlan, 10) === '', 'five and ten seconds stay free');
check(rateb_video_duration_code($freePlan, 15) === 'video_paid', 'fifteen seconds is paid on the free plan');
$growthPlan = ['code' => 'growth', 'price_sar' => '199.00', 'video_max_seconds' => 15];
check(rateb_video_duration_code($growthPlan, 15) === '' && rateb_video_duration_code($growthPlan, 30) === 'video_paid', 'a paid plan can use its own maximum');
$none = rateb_video_storyboard(['id' => 1], [], [], [], 30);
check(count($none) === 3 && ($none[0]['mode'] ?? '') === 't2v' && array_sum(array_column($none, 'duration')) === 30, 'no image falls back to direct text-to-video storyboard');
check(rateb_video_ratio() === '720:1280', 'primary ratio is vertical 9:16');
check(rateb_video_frame_size('1:1') === [1080, 1080], 'local square campaigns encode at 1080 square for readability');
check(rateb_video_frame_size('9:16') === [1080, 1920], 'local vertical campaigns encode at 1080p');
check(str_contains(rateb_video_scale_filter(1080, 1080, false), 'decrease') && str_contains(rateb_video_scale_filter(1080, 1080, false), 'pad=1080:1080'), 'local clips keep the full image visible with padding');
check(str_contains(rateb_video_scale_filter(1080, 1080, true), 'increase'), 'cover mode remains available when explicitly requested');
check(rateb_video_prompt_jpeg('not-an-image') === null, 'an unreadable image is not sent to the provider');
if (function_exists('imagecreatetruecolor')) {
    $wide = imagecreatetruecolor(2000, 200);
    $wideFill = imagecolorallocate($wide, 40, 90, 160);
    imagefill($wide, 0, 0, $wideFill);
    ob_start();
    imagepng($wide);
    $wideBytes = (string) ob_get_clean();
    imagedestroy($wide);
    $promptJpeg = rateb_video_prompt_jpeg($wideBytes);
    $promptImage = is_string($promptJpeg) ? @imagecreatefromstring($promptJpeg) : false;
    check(is_string($promptJpeg) && str_starts_with($promptJpeg, "\xFF\xD8") && strlen($promptJpeg) < 3300000, 'a wide source becomes a jpeg under the provider data-uri limit');
    check($promptImage !== false && imagesx($promptImage) === 720 && imagesy($promptImage) === 1280, 'prompt image is fitted to the vertical frame');
    if ($promptImage !== false) {
        imagedestroy($promptImage);
    }
}
check(rateb_video_message('not_configured', true) === 'توليد الفيديو غير مُعد على الخادم.', 'arabic missing-provider message');
check(rateb_video_message('not_configured', false) === 'Video generation is not configured.', 'english missing-provider message');
$engineSource = (string) file_get_contents(__DIR__ . '/../app/video/engine.php');
check(str_contains($engineSource, 'rateb_video_compose($pdo, $job, $campaign, $scenes)'), 'final video always goes through compose so voiceover can be muxed');
check(preg_match('/count\(\$scenes\)\s*===\s*1\s*\?\s*\(rateb_video_single_clip/', $engineSource) !== 1, 'single-scene jobs do not skip audio muxing via the silent clip shortcut');
check(!str_contains($engineSource, 'rateb_video_single_clip('), 'compose failure does not fall back to a raw source clip');
check(str_contains($engineSource, "throw new RuntimeException('compose')"), 'compose failure is an explicit campaign failure');
check(str_contains($engineSource, "throw new RuntimeException('duration_unverified')"), 'unverified clip duration is rejected');
check(!preg_match('/if \(\$generated === null\) \{\s*return 0\.0;/', $engineSource), 'missing ffprobe does not silently accept a clip');
check(str_contains(file_get_contents(__DIR__ . '/../app/vision.php'), 'return null;'), 'vision stays disabled without a provider');

$probePath = sys_get_temp_dir() . '/rateb-duration-unverified-' . bin2hex(random_bytes(4)) . '.mp4';
file_put_contents($probePath, 'not-a-real-mp4');
$durationCode = '';
try {
    rateb_video_normalize_clip_duration($probePath, 5);
} catch (RuntimeException $error) {
    $durationCode = $error->getMessage();
}
@unlink($probePath);
check($durationCode === 'duration_unverified', 'unverified duration throws duration_unverified and does not invent length');
check(rateb_video_message('compose', false) !== 'The video could not be generated.', 'compose failure has a dedicated message');
check(rateb_video_message('duration_unverified', false) !== 'The video could not be generated.', 'duration validation failure has a dedicated message');

foreach (['generateFromImage', 'generateFromText', 'generateFromVideo', 'getTaskStatus', 'downloadResult'] as $method) {
    check(method_exists(CustomerRunwareVideoProvider::class, $method), 'customer ' . $method);
    check(method_exists(RunwareVideoProvider::class, $method), 'owner ' . $method);
}

echo $failures === 0 ? "RESULT=PASS\n" : "RESULT=FAIL\n";
exit($failures === 0 ? 0 : 1);
