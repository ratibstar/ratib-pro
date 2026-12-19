<?php
declare(strict_types=1);

require_once __DIR__ . '/provider.php';
require_once __DIR__ . '/registry.php';
require_once __DIR__ . '/queue.php';
require_once __DIR__ . '/../plans.php';
require_once __DIR__ . '/../campaign/approval-billing.php';

function rateb_video_ratio(): string
{
    return '720:1280';
}

/**
 * Local slideshow output size. Keep provider prompts at 720x1280, but encode local
 * videos sharper and in the campaign aspect so square creatives stay readable.
 *
 * @return array{0:int,1:int}
 */
function rateb_video_frame_size(string $ratio = '9:16'): array
{
    return $ratio === '1:1' ? [1080, 1080] : [1080, 1920];
}

function rateb_video_scale_filter(int $width, int $height, bool $fill = false): string
{
    // Default is contain (decrease+pad): keep the full creative visible.
    // Cover/crop (increase) cuts text and UI off the edges of landscape uploads.
    $mode = $fill ? 'increase' : 'decrease';
    $padOrCrop = $fill
        ? "crop={$width}:{$height}"
        : "pad={$width}:{$height}:(ow-iw)/2:(oh-ih)/2:color=0x0C0C10";
    return "scale={$width}:{$height}:force_original_aspect_ratio={$mode}:flags=lanczos,{$padOrCrop},setsar=1,format=yuv420p";
}

/**
 * Pick an output frame that matches the dominant attached image aspect so
 * landscape creatives are not forced into a square crop.
 *
 * @param array<int,array<string,mixed>> $scenes
 * @return array{0:int,1:int,2:string}
 */
function rateb_video_frame_for_scenes(array $scenes): array
{
    $ratio = '9:16';
    foreach ($scenes as $scene) {
        if ((string) ($scene['ratio'] ?? '') === '1:1') {
            $ratio = '1:1';
            break;
        }
    }
    // Landscape sources marked 1:1 in the campaign UI still need a wide frame
    // when the files themselves are wider than tall — checked at encode time via path.
    [$w, $h] = rateb_video_frame_size($ratio);
    return [$w, $h, $ratio];
}

function rateb_video_clip_seconds(): int
{
    return 5;
}

/** @return array<int,int> */
function rateb_video_clips(int $seconds): array
{
    return match ($seconds) {
        5 => [5],
        10 => [10],
        15 => [10, 5],
        20 => [10, 10],
        30 => [10, 10, 10],
        default => [],
    };
}

/**
 * Provider-valid scene lengths for a campaign. PixVerse accepts 5/8/10 only,
 * and RATEB plans use 5/10/15/20/30, so every online scene is 5 or 10 seconds.
 *
 * @return array<int,int>
 */
function rateb_video_provider_scene_seconds(int $planSeconds): array
{
    return rateb_video_clips($planSeconds);
}

/**
 * True when the online Runware path must emit provider-valid scenes.
 * Local Ken Burns may still use 1–2s slideshow beats.
 */
function rateb_video_online_provider_timeline(): bool
{
    return !(function_exists('rateb_video_free_only_mode') && rateb_video_free_only_mode());
}

/**
 * Build a fast looping slideshow timeline: short beats that cycle every attached
 * image at least twice when the selected duration allows it.
 *
 * Local path only. Online Runware groups these beats into 5/10s generated scenes
 * instead of opening one paid job per beat.
 *
 * @return array<int,int>
 */
function rateb_video_clips_for_images(int $seconds, int $imageCount): array
{
    $base = rateb_video_clips($seconds);
    if ($base === []) {
        return [];
    }
    // Free-only local path: one coherent job per duration (no multi-beat API creates).
    if (function_exists('rateb_video_free_only_mode') && rateb_video_free_only_mode()) {
        return $base;
    }
    $imageCount = max(1, $imageCount);
    $total = array_sum($base);
    if ($imageCount === 1) {
        return $base;
    }
    // Local/slideshow path only: ~1–2s beats that cycle the gallery.
    $beat = $total <= 5 ? 1 : 2;
    $target = $imageCount * 2;
    if ($total >= $imageCount * $beat * 2) {
        $target = $imageCount * max(2, intdiv($total, $imageCount * $beat));
    }
    $scenes = max(1, min($total, max($imageCount, $target), 12));
    $each = intdiv($total, $scenes);
    $rem = $total % $scenes;
    $out = [];
    for ($i = 0; $i < $scenes; $i++) {
        $out[] = $each + ($i < $rem ? 1 : 0);
    }
    return $out;
}

function rateb_video_copy_text(string $content, string $prefer = 'ar', int $limit = 180): string
{
    $content = trim($content);
    if ($content !== '' && ($content[0] === '{' || $content[0] === '[')) {
        json_decode($content, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return '';
        }
    }
    $decoded = json_decode($content, true);
    if (is_array($decoded)) {
        $picked = (string) ($decoded['instagram'] ?? $decoded['snapchat'] ?? $decoded['x'] ?? '');
        if ($picked !== '') {
            $content = $picked;
        }
    }
    $plain = trim(preg_replace('/\s+/u', ' ', rateb_prompt_plain($content, $prefer)) ?? '');
    if ($plain === '' || $plain[0] === '{' || $plain[0] === '[') {
        return '';
    }
    return mb_substr($plain, 0, max(1, $limit));
}

function rateb_video_voiceover_limit(): int
{
    return 600;
}

function rateb_video_split_lines(string $text, int $count): array
{
    $text = trim($text);
    if ($count < 1) {
        return [];
    }
    $bits = preg_split('/(?<=[.!?؟])\s+/u', $text) ?: [];
    $bits = array_values(array_filter(array_map('trim', $bits), static fn (string $bit): bool => $bit !== ''));
    if ($bits === []) {
        $bits = [$text !== '' ? $text : ''];
    }
    $lines = [];
    for ($i = 0; $i < $count; $i++) {
        $lines[] = $bits[$i] ?? $bits[count($bits) - 1];
    }
    return $lines;
}

/**
 * Customer approval and internal production eligibility are distinct.
 * production_eligible never writes or implies approval_status=approved.
 *
 * @param array<string,mixed> $row
 */
function rateb_video_row_allows_production(array $row): bool
{
    if ((string) ($row['approval_status'] ?? '') === 'approved') {
        return true;
    }
    return !empty($row['production_eligible']);
}

/** @param array<int,array<string,mixed>> $rows */
function rateb_video_copy_parts(array $rows, string $prefer = 'ar'): array
{
    $order = array_flip(['short_ad', 'headline', 'call_to_action', 'ad_copy', 'social_posts']);
    $rows = array_values(array_filter($rows, 'is_array'));
    usort($rows, static function (array $a, array $b) use ($order): int {
        $rank = static fn (array $row): int => $order[(string) ($row['output_type'] ?? '')] ?? count($order);
        return $rank($a) <=> $rank($b);
    });
    $parts = [];
    foreach ($rows as $row) {
        if (!rateb_video_row_allows_production($row)) {
            continue;
        }
        $line = rateb_video_copy_text((string) ($row['content'] ?? ''), $prefer, rateb_video_voiceover_limit());
        if ($line !== '') {
            $parts[] = $line;
        }
    }
    return $parts;
}

/** @param array<int,array<string,mixed>> $images @param array<string,mixed> $brand */
/**
 * Cinematic T2V prompt from campaign brief (Direct Campaign-to-Video).
 */
function rateb_video_cinematic_prompt(array $campaign, array $strategy, string $copyLine, string $style = 'cinematic', string $prefer = 'ar'): string
{
    $product = trim((string) ($campaign['product_name'] ?? ''));
    if ($product === '') {
        $product = trim((string) ($campaign['title'] ?? 'premium product'));
    }
    $purpose = rateb_prompt_plain($strategy['creative_direction'] ?? '', $prefer);
    if ($purpose === '') {
        $purpose = rateb_prompt_plain($strategy['core_message'] ?? '', $prefer);
    }
    if ($purpose === '') {
        $purpose = $copyLine;
    }
    $purpose = mb_substr($purpose !== '' ? $purpose : $product, 0, 180);
    $style = strtolower(trim($style)) !== '' ? strtolower(trim($style)) : 'cinematic';
    return mb_substr(
        $style . ' luxury commercial, photoreal moving scenes, slow camera push-in, '
        . 'premium lighting, shallow depth of field, real product motion, no text, no logos, no cartoon. '
        . 'Product: ' . $product . '. Story: ' . $purpose,
        0,
        1500
    );
}

/**
 * Direct T2V storyboard (no reference image required).
 *
 * @return list<array<string,mixed>>
 */
function rateb_video_storyboard_direct_t2v(array $campaign, array $strategy, array $copyParts, int $planSeconds, array $brand = [], string $prefer = 'ar', string $style = 'cinematic'): array
{
    unset($brand);
    $prefer = $prefer === 'en' ? 'en' : 'ar';
    $clips = rateb_video_provider_scene_seconds($planSeconds);
    if ($clips === []) {
        return [];
    }
    $spokenCopy = rateb_video_copy_text((string) ($copyParts[0] ?? ''), $prefer, rateb_video_voiceover_limit());
    $copyLine = mb_substr($spokenCopy, 0, 180);
    $prompt = rateb_video_cinematic_prompt($campaign, $strategy, $copyLine, $style, $prefer);
    $purpose = mb_substr($copyLine !== '' ? $copyLine : (string) ($campaign['product_name'] ?? ''), 0, 180);
    $voiceLines = rateb_video_split_lines($spokenCopy !== '' ? $spokenCopy : $purpose, count($clips));
    $scenes = [];
    foreach ($clips as $i => $seconds) {
        $scenes[] = [
            'scene' => $i + 1,
            'visual' => $prompt,
            'voiceover' => $voiceLines[$i] ?? ($spokenCopy !== '' ? $spokenCopy : $purpose),
            'purpose' => $purpose,
            'image_id' => 0,
            'duration' => $seconds,
            'generate_seconds' => $seconds,
            'ratio' => '9:16',
            'motion' => 'cinematic camera push-in, real moving scenes',
            'prompt' => $prompt,
            'mode' => 't2v',
            'task_id' => '',
            'status' => 'queued',
            'url' => '',
        ];
    }
    return $scenes;
}

function rateb_video_storyboard(array $campaign, array $strategy, array $copyParts, array $images, int $planSeconds, array $brand = [], string $prefer = 'ar', ?bool $onlineProvider = null): array
{
    $images = array_values(array_filter($images, 'is_array'));
    if ($images === []) {
        return rateb_video_storyboard_direct_t2v($campaign, $strategy, $copyParts, $planSeconds, $brand, $prefer);
    }
    $onlineProvider ??= rateb_video_online_provider_timeline();
    // Online Runware: group gallery beats into 5/10s generated scenes. Never submit 1–2s beats.
    $clips = $onlineProvider
        ? rateb_video_provider_scene_seconds($planSeconds)
        : rateb_video_clips_for_images($planSeconds, count($images));
    if ($clips === []) {
        return [];
    }
    $motions = [
        'subtle camera push-in, premium commercial lighting, product identity unchanged, no text',
        'slow lateral camera movement, gentle parallax, product identity unchanged, no text',
        'controlled product reveal, cinematic light movement, product identity unchanged, no text',
        'realistic environmental motion, steady premium camera, product identity unchanged, no logos changing, no text',
    ];
    $prefer = $prefer === 'en' ? 'en' : 'ar';
    $spokenCopy = rateb_video_copy_text((string) ($copyParts[0] ?? ''), $prefer, rateb_video_voiceover_limit());
    $copyLine = mb_substr($spokenCopy, 0, 180);
    $purpose = rateb_prompt_plain($strategy['creative_direction'] ?? '', $prefer);
    if ($purpose === '') {
        $purpose = rateb_prompt_plain($strategy['core_message'] ?? '', $prefer);
    }
    if ($purpose === '') {
        $purpose = $copyLine;
    }
    $purpose = mb_substr($purpose, 0, 180);
    $voiceLines = rateb_video_split_lines($spokenCopy !== '' ? $spokenCopy : $purpose, count($clips));
    $freeOnly = function_exists('rateb_video_free_only_mode') && rateb_video_free_only_mode();
    $ratio = $freeOnly ? '9:16' : '1:1';
    if (!$freeOnly) {
        foreach ($images as $imageRow) {
            if (str_contains((string) ($imageRow['original_name'] ?? ''), '9x16')) {
                $ratio = '9:16';
                break;
            }
        }
    }
    $scenes = [];
    foreach ($clips as $i => $clip) {
        $image = $images[$i % count($images)];
        $motion = $freeOnly
            ? 'gentle cinematic camera push-in, natural speaking gesture, premium modern office lighting, realistic humans, no text'
            : $motions[$i % count($motions)];
        $visual = rateb_visual_prompt(
            array_merge([$motion], rateb_visual_lines($campaign, $strategy, $copyLine, $brand, $prefer)),
            'No written text and no logo. No cartoon. No food.',
            400
        );
        $scenes[] = [
            'scene' => $i + 1,
            'visual' => $visual,
            'voiceover' => $voiceLines[$i] ?? $purpose,
            'purpose' => $purpose,
            'image_id' => (int) $image['id'],
            'duration' => $clip,
            'generate_seconds' => $clip,
            'ratio' => $ratio,
            'motion' => $motion,
            'prompt' => $visual,
            'task_id' => '',
            'status' => 'queued',
            'url' => '',
        ];
    }
    return $scenes;
}

function rateb_video_image_data_uri(array $row): string
{
    $path = media_absolute_path($row);
    $bytes = file_get_contents($path);
    if (!is_string($bytes) || $bytes === '') {
        throw new RuntimeException('missing_image');
    }
    $jpeg = rateb_video_prompt_jpeg($bytes);
    if (is_string($jpeg)) {
        return 'data:image/jpeg;base64,' . base64_encode($jpeg);
    }
    $mime = match (true) {
        str_starts_with($bytes, "\xFF\xD8") => 'image/jpeg',
        str_starts_with($bytes, "\x89PNG") => 'image/png',
        str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'image/webp',
        default => '',
    };
    $uri = $mime === '' ? '' : 'data:' . $mime . ';base64,' . base64_encode($bytes);
    if ($uri === '' || strlen($uri) > 5000000) {
        throw new RuntimeException('rejected_image');
    }
    return $uri;
}

function rateb_video_prompt_jpeg(string $bytes): ?string
{
    if (!function_exists('imagecreatefromstring')) {
        return null;
    }
    $image = @imagecreatefromstring($bytes);
    if ($image === false) {
        return null;
    }
    $width = imagesx($image);
    $height = imagesy($image);
    if ($width < 1 || $height < 1) {
        imagedestroy($image);
        return null;
    }
    $canvasW = 720;
    $canvasH = 1280;
    $scale = min($canvasW / $width, $canvasH / $height);
    $nw = max(1, (int) round($width * $scale));
    $nh = max(1, (int) round($height * $scale));
    $canvas = imagecreatetruecolor($canvasW, $canvasH);
    $fill = imagecolorallocate($canvas, 12, 12, 16);
    imagefill($canvas, 0, 0, $fill);
    imagecopyresampled(
        $canvas,
        $image,
        (int) (($canvasW - $nw) / 2),
        (int) (($canvasH - $nh) / 2),
        0,
        0,
        $nw,
        $nh,
        $width,
        $height
    );
    imagedestroy($image);
    $quality = 85;
    $jpeg = '';
    do {
        ob_start();
        imagejpeg($canvas, null, $quality);
        $jpeg = (string) ob_get_clean();
        $quality -= 10;
    } while (strlen($jpeg) > 3000000 && $quality >= 45);
    imagedestroy($canvas);
    if ($jpeg === '' || !str_starts_with($jpeg, "\xFF\xD8") || strlen($jpeg) > 3300000) {
        return null;
    }
    return $jpeg;
}

/** @return array<string,mixed> */
function rateb_video_brand(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare('SELECT brand_name, tone, primary_color, secondary_color, forbidden, offer_line FROM brand_kits WHERE user_id = ?');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ?: [];
}

/**
 * @param array<int,array<string,mixed>> $images
 * @return array<int,array<string,mixed>>
 */
function rateb_video_images_product_first(array $images): array
{
    usort($images, static fn (array $a, array $b): int => ((string) ($a['source'] ?? '') === 'ai') <=> ((string) ($b['source'] ?? '') === 'ai'));
    return $images;
}

function rateb_video_latest_job(PDO $pdo, int $campaignId, int $userId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM video_jobs WHERE campaign_id = ? AND user_id = ? ORDER BY id DESC LIMIT 1');
    $stmt->execute([$campaignId, $userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** True when storyboard already has a provider task id (provider accepted create). */
function rateb_video_storyboard_has_task(array $job): bool
{
    $scenes = json_decode((string) ($job['storyboard'] ?? ''), true);
    if (!is_array($scenes)) {
        return false;
    }
    foreach ($scenes as $scene) {
        if (is_array($scene) && trim((string) ($scene['task_id'] ?? '')) !== '') {
            return true;
        }
    }
    return false;
}

/**
 * Active generation the customer is waiting on provider for.
 * Soft "queued + provider_busy" waiting-queue rows are NOT active.
 */
function rateb_video_job_is_active_generation(array $job): bool
{
    $status = (string) ($job['status'] ?? '');
    if ($status === 'processing') {
        return true;
    }
    return $status === 'queued' && rateb_video_storyboard_has_task($job);
}

/**
 * Legacy soft-wait rows left by the old multi-customer queue.
 * Preserved for investigation; never auto-retried or claimed.
 */
function rateb_video_job_is_legacy_soft_queue(array $job): bool
{
    $status = (string) ($job['status'] ?? '');
    $error = (string) ($job['error_code'] ?? '');
    return $status === 'queued'
        && in_array($error, ['provider_busy', 'http_429'], true)
        && !rateb_video_storyboard_has_task($job);
}

function rateb_video_approved(PDO $pdo, int $campaignId, int $userId): ?array
{
    $stmt = $pdo->prepare("SELECT j.*, m.stored_name, m.bytes, m.mime FROM video_jobs j
        INNER JOIN campaign_media m ON m.id = j.output_media_id AND m.user_id = j.user_id AND m.source = 'ai' AND m.kind = 'video'
        WHERE j.campaign_id = ? AND j.user_id = ? AND j.approval_status = 'approved' AND j.status = 'completed'
        ORDER BY j.id DESC LIMIT 1");
    $stmt->execute([$campaignId, $userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * When the customer skips stage 02, attach a free default plate so video can still run.
 *
 * @param list<array<string,mixed>> $images
 * @return list<array<string,mixed>>
 */
function rateb_video_ensure_default_image(PDO $pdo, array $campaign, array $images = []): array
{
    if ($images !== []) {
        return $images;
    }
    $existing = $pdo->prepare("SELECT * FROM campaign_media WHERE campaign_id = ? AND user_id = ? AND kind = 'image' ORDER BY id DESC LIMIT 1");
    $existing->execute([(int) $campaign['id'], (int) $campaign['user_id']]);
    $row = $existing->fetch(PDO::FETCH_ASSOC);
    if (is_array($row)) {
        return [$row];
    }
    if (!function_exists('media_store_bytes')) {
        require_once __DIR__ . '/../media/library.php';
    }
    $roots = [
        dirname(__DIR__, 2) . '/public/assets/image-seeds/branding-desk.jpg',
        dirname(__DIR__, 2) . '/public/assets/image-seeds/marketing-flatlay-clean.jpg',
        '/home/admin/domains/ai.rateb.sa/public/assets/image-seeds/branding-desk.jpg',
        '/home/admin/domains/ai.rateb.sa/public/assets/image-seeds/marketing-flatlay-clean.jpg',
    ];
    $path = '';
    foreach ($roots as $candidate) {
        if (is_readable($candidate)) {
            $path = $candidate;
            break;
        }
    }
    if ($path === '') {
        return [];
    }
    $bytes = (string) file_get_contents($path);
    if ($bytes === '') {
        return [];
    }
    try {
        $id = media_store_bytes($campaign, 'image', 'ai', 'default-campaign-plate.jpg', 'image/jpeg', $bytes);
    } catch (Throwable) {
        return [];
    }
    $stored = $pdo->prepare('SELECT * FROM campaign_media WHERE id = ? AND campaign_id = ? LIMIT 1');
    $stored->execute([(int) $id, (int) $campaign['id']]);
    $fresh = $stored->fetch(PDO::FETCH_ASSOC);
    return is_array($fresh) ? [$fresh] : [];
}

/**
 * @return array{ok:bool,code:string,job_id:int,status?:string,dispatch_ms?:int}
 */
function rateb_video_start(PDO $pdo, array $campaign, array $strategyRow, array $copyRows, array $images, int $seconds = 0, array $sfxCues = []): array
{
    $durationPack = rateb_video_parse_campaign_seconds($seconds);
    if (empty($durationPack['ok'])) {
        return ['ok' => false, 'code' => 'invalid_duration', 'job_id' => 0, 'status' => 'failed'];
    }
    $seconds = (int) $durationPack['seconds'];
    $lockCheck = rateb_campaign_lock_for_generation($pdo, (int) ($campaign['id'] ?? 0), (int) ($campaign['user_id'] ?? 0));
    if (!$lockCheck['ok']) {
        return ['ok' => false, 'code' => $lockCheck['code'], 'job_id' => 0, 'status' => 'failed'];
    }
    $campaign = $lockCheck['campaign'];
    $provider = rateb_video_provider();
    // Free-only product path: render locally in seconds (Ken Burns + voiceover).
    // Online AI video is Runware-only (CustomerRunwareVideoProvider). No local-clip fallback.
    if (rateb_video_free_only_mode()) {
        $providerName = 'local';
    } else {
        if ($provider->name() !== 'runware' || !$provider->configured()) {
            return ['ok' => false, 'code' => 'genuine_video_unavailable', 'job_id' => 0, 'status' => 'failed'];
        }
        $providerName = 'runware';
    }
    if (!rateb_video_row_allows_production($strategyRow)) {
        return ['ok' => false, 'code' => 'missing_copy', 'job_id' => 0, 'status' => 'failed'];
    }
    $productionCopy = false;
    foreach ($copyRows as $row) {
        if (is_array($row) && rateb_video_row_allows_production($row)) {
            $productionCopy = true;
            break;
        }
    }
    if (!$productionCopy) {
        return ['ok' => false, 'code' => 'missing_copy', 'job_id' => 0, 'status' => 'failed'];
    }
    // Optional reference image: empty → Direct Text-to-Video (no default plate).
    $directT2v = $images === [];
    $active = rateb_video_latest_job($pdo, (int) $campaign['id'], (int) $campaign['user_id']);
    // Resume a stuck local free render left as queued after a short web timeout.
    if ($active
        && (string) ($active['provider'] ?? '') === 'local'
        && (string) ($active['status'] ?? '') === 'queued'
        && rateb_video_free_only_mode()) {
        $started = hrtime(true);
        $active = rateb_video_advance($pdo, $active, $campaign);
        $status = (string) ($active['status'] ?? 'failed');
        return [
            'ok' => $status === 'completed',
            'code' => $status === 'completed' ? '' : (string) ($active['error_code'] ?? 'provider'),
            'job_id' => (int) ($active['id'] ?? 0),
            'status' => $status === '' ? 'failed' : $status,
            'dispatch_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
        ];
    }
    // Duplicate guard: only block when a provider task is already running.
    // Legacy soft-queue rows (queued/provider_busy, no task) do not block a new click.
    if ($active && rateb_video_job_is_active_generation($active)) {
        return [
            'ok' => true,
            'code' => '',
            'job_id' => (int) $active['id'],
            'status' => (string) ($active['status'] ?? 'processing'),
        ];
    }
    $plan = rateb_user_plan($pdo, (int) $campaign['user_id']);
    $durationCode = rateb_video_duration_code($plan, $seconds);
    if ($durationCode !== '') {
        return ['ok' => false, 'code' => $durationCode, 'job_id' => 0, 'status' => 'failed'];
    }
    $strategy = rateb_strategy_document((string) $strategyRow['content']) ?? [];
    $prefer = (string) (rateb_output_language($pdo, $campaign)['speech'] ?? 'ar') === 'en' ? 'en' : 'ar';
    $parts = rateb_video_copy_parts($copyRows, $prefer);
    $scenes = $directT2v
        ? rateb_video_storyboard_direct_t2v($campaign, $strategy, $parts, $seconds, rateb_video_brand($pdo, (int) $campaign['user_id']), $prefer)
        : rateb_video_storyboard($campaign, $strategy, $parts, $images, $seconds, rateb_video_brand($pdo, (int) $campaign['user_id']), $prefer, $providerName !== 'local');
    if ($scenes === []) {
        return ['ok' => false, 'code' => 'invalid', 'job_id' => 0, 'status' => 'failed'];
    }
    if (!function_exists('rateb_campaign_sfx_apply_explicit_cues')) {
        require_once __DIR__ . '/campaign-sfx.php';
    }
    $cuePack = rateb_campaign_sfx_parse_request_cues($sfxCues, max(1, count($scenes)));
    if (empty($cuePack['ok'])) {
        return ['ok' => false, 'code' => 'invalid_sfx_cue', 'job_id' => 0, 'status' => 'failed'];
    }
    $sfxCues = is_array($cuePack['cues'] ?? null) ? $cuePack['cues'] : [];
    if ($sfxCues !== []) {
        $campaignWithCues = $campaign;
        $campaignWithCues['sfx_cues'] = $sfxCues;
        $scenes = rateb_campaign_sfx_apply_explicit_cues($scenes, $campaignWithCues);
    } else {
        $scenes = rateb_campaign_sfx_apply_explicit_cues($scenes, $campaign);
    }
    if (!function_exists('rateb_campaign_audio_prepare_production')) {
        require_once __DIR__ . '/campaign-audio.php';
    }
    $audioPrep = rateb_campaign_audio_prepare_production($pdo, $campaign, $scenes);
    if (empty($audioPrep['ok'])) {
        return [
            'ok' => false,
            'code' => (string) ($audioPrep['code'] ?? 'provider'),
            'job_id' => 0,
            'status' => 'failed',
        ];
    }
    $scenes = is_array($audioPrep['scenes'] ?? null) ? $audioPrep['scenes'] : $scenes;
    // Local Ken Burns is not Direct T2V — refuse free-only local for text-only jobs.
    if ($directT2v && $providerName === 'local') {
        return ['ok' => false, 'code' => 'no_verified_video_capacity', 'job_id' => 0, 'status' => 'failed'];
    }
    $seconds = 0;
    foreach ($scenes as $scene) {
        $seconds += (int) $scene['duration'];
    }
    // Free-only local Ken Burns skips RATEB reserve/charge.
    if ($providerName === 'local' && rateb_video_free_only_mode()) {
        $gate = [
            'ok' => true,
            'code' => '',
            'id' => 0,
            'watermark' => (int) ($plan['watermark'] ?? 0) === 1,
        ];
    } else {
        $gate = rateb_usage_begin($pdo, (int) $campaign['user_id'], (int) $campaign['id'], 'video', $seconds);
        if (!$gate['ok']) {
            return ['ok' => false, 'code' => (string) $gate['code'], 'job_id' => 0, 'status' => 'failed'];
        }
    }

    $initialStatus = ($providerName === 'local' && rateb_video_free_only_mode()) ? 'processing' : 'queued';
    $insert = $pdo->prepare('INSERT INTO video_jobs (campaign_id, user_id, status, provider, storyboard, usage_id, watermark, approval_status) VALUES (?, ?, ?, ?, ?, ?, ?, \'draft\')');
    $insert->execute([
        (int) $campaign['id'],
        (int) $campaign['user_id'],
        $initialStatus,
        $providerName,
        json_encode($scenes, JSON_UNESCAPED_UNICODE),
        (int) $gate['id'],
        !empty($gate['watermark']) ? 1 : 0,
    ]);
    $jobId = (int) $pdo->lastInsertId();
    if ($jobId > 0 && function_exists('rateb_campaign_audio_bind_job')) {
        rateb_campaign_audio_bind_job((int) $campaign['id'], $jobId);
    }
    // Instant local path: finish in this request so the customer never waits on a queue.
    if ($providerName === 'local' && rateb_video_free_only_mode()) {
        @set_time_limit(180);
        $job = $pdo->prepare('SELECT * FROM video_jobs WHERE id = ? AND user_id = ?');
        $job->execute([$jobId, (int) $campaign['user_id']]);
        $row = $job->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $started = hrtime(true);
            $row = rateb_video_advance($pdo, $row, $campaign);
            $status = (string) ($row['status'] ?? 'failed');
            return [
                'ok' => $status === 'completed',
                'code' => $status === 'completed' ? '' : (string) ($row['error_code'] ?? 'provider'),
                'job_id' => $jobId,
                'status' => $status === 'completed' ? 'completed' : ($status !== '' ? $status : 'failed'),
                'dispatch_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            ];
        }
    }
    return ['ok' => true, 'code' => '', 'job_id' => $jobId, 'status' => $initialStatus];
}

function rateb_video_fail(PDO $pdo, array $job, string $code): void
{
    $update = $pdo->prepare("UPDATE video_jobs SET status = 'failed', error_code = ?, lock_token = NULL WHERE id = ? AND user_id = ? AND status <> 'failed'");
    $update->execute([
        $code,
        (int) $job['id'],
        (int) $job['user_id'],
    ]);
    $usageId = (int) ($job['usage_id'] ?? 0);
    if ($usageId > 0) {
        rateb_reservation_settle($pdo, $usageId, (int) $job['user_id'], 'failed', 'video_storyboard');
    }
}

/**
 * Keep the customer job alive while providers are temporarily unavailable.
 * Does not deduct or refund — reservation stays open until success or hard fail.
 */
function rateb_video_defer_busy(PDO $pdo, array $job, string $code = 'provider_busy'): array
{
    $attempts = (int) ($job['attempts'] ?? 0);
    if ($attempts + 1 >= rateb_video_queue_max_attempts()) {
        rateb_video_fail($pdo, $job, $code === 'http_429' ? 'provider_busy' : $code);
        $job['status'] = 'failed';
        $job['error_code'] = $code === 'http_429' ? 'provider_busy' : $code;
        return $job;
    }
    $backoff = rateb_video_registry_cooldown_seconds('runware', $attempts + 1);
    rateb_video_queue_defer($pdo, $job, $code === 'http_429' ? 'provider_busy' : $code, $backoff);
    $job['status'] = 'queued';
    $job['error_code'] = $code === 'http_429' ? 'provider_busy' : $code;
    $job['attempts'] = $attempts + 1;
    return $job;
}

function rateb_video_advance(PDO $pdo, array $job, array $campaign): array
{
    if ((string) $job['status'] === 'completed' || (string) $job['status'] === 'failed') {
        return $job;
    }
    // Always re-verify live campaign state before advancing or polling any job.
    $campCheck = $pdo->prepare('SELECT * FROM campaigns WHERE id = ? AND user_id = ? LIMIT 1');
    $campCheck->execute([(int) ($campaign['id'] ?? $job['campaign_id'] ?? 0), (int) ($campaign['user_id'] ?? $job['user_id'] ?? 0)]);
    $liveCampaign = $campCheck->fetch(PDO::FETCH_ASSOC);
    if (!is_array($liveCampaign) || rateb_campaign_is_closed_for_preview($liveCampaign)) {
        rateb_video_fail($pdo, $job, 'campaign_cancelled');
        $job['status'] = 'failed';
        $job['error_code'] = 'campaign_cancelled';
        return $job;
    }
    $campaign = $liveCampaign;
    $updated = strtotime((string) ($job['updated_at'] ?? 'now')) ?: time();
    if ($updated < time() - 1200 && (string) $job['status'] !== 'queued') {
        rateb_video_fail($pdo, $job, 'timeout');
        $job['status'] = 'failed';
        $job['error_code'] = 'timeout';
        return $job;
    }
    $scenes = json_decode((string) $job['storyboard'], true);
    if (!is_array($scenes) || $scenes === []) {
        rateb_video_fail($pdo, $job, 'invalid');
        $job['status'] = 'failed';
        $job['error_code'] = 'invalid';
        return $job;
    }
    $provider = rateb_video_provider();
    $jobProviderEarly = strtolower(trim((string) ($job['provider'] ?? '')));
    // Obsolete experimental provider jobs: fail closed (no legacy adapters remain).
    if (in_array($jobProviderEarly, ['free_chain', 'free', 'agnes', 'zhipu', 'magic_hour', 'fal', 'replicate', 'runway', 'private', 'wan'], true)) {
        rateb_video_fail($pdo, $job, 'provider_removed');
        $job['status'] = 'failed';
        $job['error_code'] = 'provider_removed';
        return $job;
    }
    $localFrame = null;
    try {
        foreach ($scenes as $index => $scene) {
            if (!is_array($scene)) {
                throw new RuntimeException('invalid');
            }
            if ((string) ($scene['status'] ?? '') === 'ready') {
                continue;
            }
            $taskId = (string) ($scene['task_id'] ?? '');
            $durableUuid = trim((string) ($scene['task_uuid'] ?? ''));
            // Uncertain prior submit: poll the same UUID. Never open a second paid job.
            if ($taskId === '' && $durableUuid !== '' && !empty($scene['submit_started'])) {
                $taskId = $durableUuid;
                $scenes[$index]['task_id'] = $taskId;
            }
            if ($taskId === '') {
                // Re-lock and verify campaign is still open BEFORE every provider scene dispatch.
                $sceneLock = rateb_campaign_lock_for_generation($pdo, (int) $campaign['id'], (int) $campaign['user_id']);
                if (!$sceneLock['ok']) {
                    throw new RuntimeException('campaign_cancelled');
                }
                $campaign = $sceneLock['campaign'];
                $sceneRatio = (string) ($scene['ratio'] ?? '9:16');
                $jobProvider = (string) ($job['provider'] ?? '');
                $t2v = ((string) ($scene['mode'] ?? '') === 't2v') || (int) ($scene['image_id'] ?? 0) < 1;
                $GLOBALS['rateb_video_customer_user_id'] = (int) ($campaign['user_id'] ?? $job['user_id'] ?? 0);
                if ($durableUuid === '' || preg_match('/^[0-9a-fA-F-]{36}$/', $durableUuid) !== 1) {
                    if (!function_exists('rateb_runware_transport_new_uuid')) {
                        require_once dirname(__DIR__) . '/ai/runware/transport.php';
                    }
                    $durableUuid = rateb_runware_transport_new_uuid();
                }
                $scenes[$index]['task_uuid'] = $durableUuid;
                $scenes[$index]['submit_started'] = true;
                $pdo->prepare('UPDATE video_jobs SET storyboard = ? WHERE id = ?')->execute([
                    json_encode($scenes, JSON_UNESCAPED_UNICODE),
                    (int) $job['id'],
                ]);
                $GLOBALS['rateb_video_customer_task_uuid'] = $durableUuid;
                if ($t2v && ($jobProvider === 'local' || $jobProvider === '')) {
                    throw new RuntimeException('no_verified_video_capacity');
                }
                $singleAttemptId = rateb_new_provider_attempt_id('video_scene' . $index);
                $recordedViaManager = false;
                if ($t2v) {
                    try {
                        $created = $provider->generateFromText(
                            (string) $scene['prompt'],
                            (int) ($scene['generate_seconds'] ?? $scene['duration']),
                            rateb_video_ratio()
                        );
                    } catch (RuntimeException $t2vErr) {
                        $t2vMsg = $t2vErr->getMessage();
                        if (str_contains($t2vMsg, 'provider_uncertain') || str_contains($t2vMsg, 'timeout')) {
                            $pdo->prepare("UPDATE video_jobs SET status = 'processing', storyboard = ? WHERE id = ?")->execute([
                                json_encode($scenes, JSON_UNESCAPED_UNICODE),
                                (int) $job['id'],
                            ]);
                            $job['status'] = 'processing';
                            $job['storyboard'] = json_encode($scenes, JSON_UNESCAPED_UNICODE);
                            return $job;
                        }
                        rateb_record_preview_expense($pdo, [
                            'user_id' => (int) $campaign['user_id'],
                            'campaign_id' => (int) $campaign['id'],
                            'usage_id' => (int) ($job['usage_id'] ?? 0) > 0 ? (int) $job['usage_id'] : null,
                            'video_job_id' => (int) $job['id'],
                            'stage' => 'video',
                            'provider' => $jobProvider !== '' ? $jobProvider : $provider->name(),
                            'model' => $jobProvider,
                            'units' => 1,
                            'seconds' => (int) ($scene['generate_seconds'] ?? $scene['duration'] ?? 5),
                            'attempt_status' => 'failed',
                            'cost_basis' => 'estimated',
                            'cost_usd' => rateb_runware_video_estimate_usd((int) ($scene['generate_seconds'] ?? $scene['duration'] ?? 5)),
                            'idempotency_key' => 'preview_video:' . (int) $campaign['id'] . ':' . $singleAttemptId,
                        ]);
                        throw $t2vErr;
                    }
                    $scenes[$index]['mode'] = 't2v';
                } else {
                    $image = db()->prepare('SELECT * FROM campaign_media WHERE id = ? AND campaign_id = ? AND user_id = ? AND kind = \'image\'');
                    $image->execute([(int) $scene['image_id'], (int) $campaign['id'], (int) $campaign['user_id']]);
                    $row = $image->fetch();
                    if (!$row) {
                        throw new RuntimeException('missing_image');
                    }
                    // Ken Burns is allowed only for the explicit free-only local product path.
                    if ($jobProvider === 'local' && rateb_video_free_only_mode()) {
                        $localFrame = rateb_video_local_clip($campaign, $job, $index, $row, (int) $scene['duration'], $sceneRatio, $localFrame);
                        $scenes[$index]['status'] = 'ready';
                        $scenes[$index]['local'] = true;
                        $pdo->prepare("UPDATE video_jobs SET status = 'processing', storyboard = ? WHERE id = ?")->execute([
                            json_encode($scenes, JSON_UNESCAPED_UNICODE),
                            (int) $job['id'],
                        ]);
                        continue;
                    }
                    if ($jobProvider === 'local' || $jobProvider === '' || !$provider->configured() || $provider->name() !== 'runware') {
                        throw new RuntimeException('genuine_video_unavailable');
                    }
                    try {
                        $created = $provider->generateFromImage(
                            rateb_video_image_data_uri($row),
                            (string) $scene['prompt'],
                            (int) ($scene['generate_seconds'] ?? $scene['duration']),
                            rateb_video_ratio()
                        );
                    } catch (RuntimeException $providerError) {
                        $i2vMsg = $providerError->getMessage();
                        if (str_contains($i2vMsg, 'provider_uncertain') || str_contains($i2vMsg, 'timeout')) {
                            $pdo->prepare("UPDATE video_jobs SET status = 'processing', storyboard = ? WHERE id = ?")->execute([
                                json_encode($scenes, JSON_UNESCAPED_UNICODE),
                                (int) $job['id'],
                            ]);
                            $job['status'] = 'processing';
                            $job['storyboard'] = json_encode($scenes, JSON_UNESCAPED_UNICODE);
                            return $job;
                        }
                        rateb_record_preview_expense($pdo, [
                            'user_id' => (int) $campaign['user_id'],
                            'campaign_id' => (int) $campaign['id'],
                            'usage_id' => (int) ($job['usage_id'] ?? 0) > 0 ? (int) $job['usage_id'] : null,
                            'video_job_id' => (int) $job['id'],
                            'stage' => 'video',
                            'provider' => $jobProvider !== '' ? $jobProvider : $provider->name(),
                            'model' => $jobProvider,
                            'units' => 1,
                            'seconds' => (int) ($scene['generate_seconds'] ?? $scene['duration'] ?? 5),
                            'attempt_status' => 'failed',
                            'cost_basis' => 'estimated',
                            'cost_usd' => rateb_runware_video_estimate_usd((int) ($scene['generate_seconds'] ?? $scene['duration'] ?? 5)),
                            'idempotency_key' => 'preview_video:' . (int) $campaign['id'] . ':' . $singleAttemptId,
                        ]);
                        // Never silent local fallback for online Runware failures.
                        throw $providerError;
                    }
                }
                $scenes[$index]['task_id'] = $created['task_id'];
                $scenes[$index]['status'] = 'processing';
                if (empty($recordedViaManager)) {
                    $createdTask = (string) ($created['task_id'] ?? '');
                    $sceneProvider = str_contains($createdTask, ':') ? strtolower(explode(':', $createdTask, 2)[0]) : ($jobProvider !== '' ? $jobProvider : $provider->name());
                    rateb_record_preview_expense($pdo, [
                        'user_id' => (int) $campaign['user_id'],
                        'campaign_id' => (int) $campaign['id'],
                        'usage_id' => (int) ($job['usage_id'] ?? 0) > 0 ? (int) $job['usage_id'] : null,
                        'video_job_id' => (int) $job['id'],
                        'stage' => 'video',
                        'provider' => $sceneProvider,
                        'model' => $jobProvider,
                        'units' => 1,
                        'seconds' => (int) ($scene['generate_seconds'] ?? $scene['duration'] ?? 5),
                        'attempt_status' => 'succeeded',
                        'cost_basis' => 'estimated',
                        'cost_usd' => rateb_runware_video_estimate_usd((int) ($scene['generate_seconds'] ?? $scene['duration'] ?? 5)),
                        'idempotency_key' => 'preview_video:' . (int) $campaign['id'] . ':' . $singleAttemptId,
                    ]);
                }
                $pdo->prepare("UPDATE video_jobs SET status = 'processing', storyboard = ? WHERE id = ?")->execute([
                    json_encode($scenes, JSON_UNESCAPED_UNICODE),
                    (int) $job['id'],
                ]);
                $job['status'] = 'processing';
                $job['storyboard'] = json_encode($scenes, JSON_UNESCAPED_UNICODE);
                return $job;
            }
            $remote = $provider->getTaskStatus($taskId);
            if ($remote['status'] === 'queued' || $remote['status'] === 'processing') {
                $job['status'] = 'processing';
                return $job;
            }
            if ($remote['status'] !== 'completed') {
                throw new RuntimeException($remote['error'] !== '' ? $remote['error'] : 'provider');
            }
            $clip = $provider->downloadResult($remote['url']);
            $dir = MEDIA_ROOT . '/' . (int) $campaign['id'] . '/clips';
            if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
                throw new RuntimeException('storage');
            }
            $clipPath = $dir . '/' . (int) $job['id'] . '-' . $index . '.mp4';
            if (file_put_contents($clipPath, $clip, LOCK_EX) === false) {
                throw new RuntimeException('storage');
            }
            chmod($clipPath, 0600);
            $timelineSeconds = max(1, (int) ($scene['duration'] ?? 0));
            $generatedSeconds = rateb_video_normalize_clip_duration($clipPath, $timelineSeconds);
            $scenes[$index]['generated_seconds'] = $generatedSeconds;
            $scenes[$index]['duration'] = $timelineSeconds;
            $scenes[$index]['status'] = 'ready';
            $scenes[$index]['url'] = '';
            $pdo->prepare('UPDATE video_jobs SET storyboard = ? WHERE id = ?')->execute([
                json_encode($scenes, JSON_UNESCAPED_UNICODE),
                (int) $job['id'],
            ]);
        }
        if (!rateb_video_free_only_mode()) {
            foreach ($scenes as $scene) {
                if (!is_array($scene) || !empty($scene['local'])) {
                    throw new RuntimeException('genuine_video_unavailable');
                }
            }
        }
        // Always compose the final file so campaign voiceover audio is muxed in.
        // A single silent clip shortcut used to skip audio entirely for one-scene jobs.
        $final = rateb_video_compose($pdo, $job, $campaign, $scenes);
        if (!is_string($final) || strlen($final) < 64 || !str_contains(substr($final, 0, 64), 'ftyp')) {
            throw new RuntimeException('invalid');
        }
        $mediaId = media_store_bytes($campaign, 'video', 'ai', 'campaign.mp4', 'video/mp4', $final);
        if ($mediaId < 1) {
            throw new RuntimeException('storage');
        }
        // Never mark complete without a verified playable MP4 on disk.
        if (!function_exists('rateb_video_campaign_deliverable_verify')) {
            require_once __DIR__ . '/production-capacity.php';
        }
        $pdo->prepare("UPDATE video_jobs SET status = 'completed', output_media_id = ?, error_code = '' WHERE id = ?")->execute([
            $mediaId,
            (int) $job['id'],
        ]);
        if (!function_exists('rateb_campaign_tts_audio_for_compose')) {
            require_once __DIR__ . '/campaign-tts.php';
        }
        $ttsReady = function_exists('rateb_campaign_tts_audio_for_compose')
            ? rateb_campaign_tts_audio_for_compose($pdo, $campaign)
            : null;
        if (!is_array($ttsReady)) {
            $pdo->prepare("UPDATE video_jobs SET status = 'processing', error_code = 'missing_tts', output_media_id = NULL WHERE id = ?")->execute([(int) $job['id']]);
            throw new RuntimeException('missing_tts');
        }
        $verify = rateb_video_campaign_deliverable_verify(
            $pdo,
            (int) $campaign['id'],
            (int) $campaign['user_id'],
            true
        );
        if (!$verify['ok']) {
            // Roll back completion before fail/refund path (status <> failed gate in rateb_video_fail).
            $pdo->prepare("UPDATE video_jobs SET status = 'processing', error_code = 'invalid', output_media_id = NULL WHERE id = ?")->execute([(int) $job['id']]);
            throw new RuntimeException('invalid');
        }
        // Preview video stays in 'draft' approval_status until explicit customer approval / campaign settlement.
        // Preview usage_events row is closed without deducting customer points; points settle on campaign approval.
        rateb_usage_finish($pdo, (int) $job['usage_id'], 'completed');
        $pdo->prepare('UPDATE video_jobs SET lock_token = NULL, locked_until = NULL, error_code = \'\' WHERE id = ?')->execute([(int) $job['id']]);
        $job['status'] = 'completed';
        $job['output_media_id'] = $mediaId;
        $job['error_code'] = '';
        rateb_video_notify_ready($pdo, $job, $campaign);
        return $job;
    } catch (RuntimeException $error) {
        if ($error->getMessage() === 'campaign_closed' || $error->getMessage() === 'campaign_cancelled') {
            rateb_video_fail($pdo, $job, 'campaign_cancelled');
            $job['status'] = 'failed';
            $job['error_code'] = 'campaign_cancelled';
            return $job;
        }
        $rawError = $error->getMessage();
        if (str_starts_with($rawError, 'runware_customer:')) {
            $rawError = substr($rawError, strlen('runware_customer:'));
        }
        $code = in_array($rawError, ['not_configured', 'auth', 'rejected', 'rejected_image', 'rejected_model', 'rejected_credit', 'timeout', 'expired', 'provider', 'invalid', 'missing_image', 'storage', 'watermark', 'compose', 'duration_unverified', 'no_free_video_provider', 'http_429', 'provider_busy', 'customer_live_dispatch_disarmed', 'genuine_video_unavailable', 'no_verified_video_capacity'], true)
            ? $rawError
            : 'provider';
        if ($error->getMessage() === 'deferred') {
            $job['status'] = 'processing';
            $job['error_code'] = '';
            return $job;
        }
        // Soft-defer only for transient Runware busy responses.
        if ($code === 'http_429' || $code === 'provider_busy') {
            return rateb_video_defer_busy($pdo, $job, $code);
        }
        if ($code === 'no_free_video_provider' && rateb_video_registry_all_cooling_or_unavailable()) {
            return rateb_video_defer_busy($pdo, $job, 'provider_busy');
        }
        rateb_video_fail($pdo, $job, $code);
        $job['status'] = 'failed';
        $job['error_code'] = $code;
        return $job;
    }
}

function rateb_video_notify_ready(PDO $pdo, array $job, array $campaign): void
{
    static $notified = [];
    $jobId = (int) ($job['id'] ?? 0);
    if ($jobId < 1 || isset($notified[$jobId])) {
        return;
    }
    $notified[$jobId] = true;
    $notifyFile = dirname(__DIR__) . '/notify/events.php';
    if (!is_file($notifyFile)) {
        return;
    }
    require_once $notifyFile;
    if (!function_exists('rateb_notify_video_ready')) {
        return;
    }
    try {
        rateb_notify_video_ready(
            $pdo,
            (int) ($job['user_id'] ?? 0),
            (int) ($campaign['id'] ?? 0),
            (string) ($campaign['title'] ?? ''),
            $jobId,
            (int) ($job['output_media_id'] ?? 0)
        );
    } catch (Throwable $e) {
        // Notification must never roll back a completed video.
    }
}

/**
 * @param array{0:int,1:int}|null $forcedFrame Keep every scene identical for ffmpeg concat.
 * @return array{0:int,1:int}
 */
function rateb_video_local_clip(array $campaign, array $job, int $index, array $imageRow, int $seconds, string $ratio = '9:16', ?array $forcedFrame = null): array
{
    // Encode from the original campaign file. Do not reuse rateb_video_prompt_jpeg()
    // here — that helper shrinks to 720x1280 for provider prompts and ruins local sharpness.
    $source = media_absolute_path($imageRow);
    if (!is_file($source)) {
        throw new RuntimeException('rejected_image');
    }
    $dir = MEDIA_ROOT . '/' . (int) $campaign['id'] . '/clips';
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('storage');
    }
    $clip = $dir . '/' . (int) $job['id'] . '-' . $index . '.mp4';
    if (is_array($forcedFrame) && count($forcedFrame) >= 2 && (int) $forcedFrame[0] > 1 && (int) $forcedFrame[1] > 1) {
        $width = (int) $forcedFrame[0];
        $height = (int) $forcedFrame[1];
    } else {
        // Match the first source aspect (even dimensions) so the full creative fills
        // the frame with contain-scale — no crop, minimal padding.
        $info = @getimagesize($source);
        $srcW = is_array($info) ? (int) $info[0] : 0;
        $srcH = is_array($info) ? (int) $info[1] : 0;
        if ($srcW > 0 && $srcH > 0) {
            if ($srcW >= $srcH) {
                $width = 1920;
                $height = max(2, (int) (round($width * $srcH / $srcW / 2) * 2));
            } else {
                $height = 1920;
                $width = max(2, (int) (round($height * $srcW / $srcH / 2) * 2));
            }
        } else {
            [$width, $height] = rateb_video_frame_size($ratio);
        }
    }
    $frames = max(1, $seconds) * 30;
    $ffmpeg = is_file('/home/admin/bin/ffmpeg') ? '/home/admin/bin/ffmpeg' : 'ffmpeg';
    $vf = rateb_video_scale_filter($width, $height, false);
    $cmd = escapeshellarg($ffmpeg) . ' -y -loop 1 -i ' . escapeshellarg($source)
        . ' -frames:v ' . $frames . ' -r 30 -vf ' . escapeshellarg($vf)
        . ' -c:v libx264 -preset medium -crf 18 -pix_fmt yuv420p -an ' . escapeshellarg($clip);
    if (!function_exists('proc_open')) {
        throw new RuntimeException('deferred');
    }
    $process = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('storage');
    }
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    if ($code !== 0 || !is_file($clip) || filesize($clip) < 1000) {
        throw new RuntimeException('storage');
    }
    chmod($clip, 0600);
    return [$width, $height];
}

/**
 * Local royalty-free beds (ffmpeg-synthesized). No paid purchase.
 * NOT AI music/SFX — distinct from Runware AI audio (unverified → unavailable).
 *
 * @return array{music:string,sfx:string,audio_kind:string,local_ffmpeg_bed:bool,ai_generation:bool,provider:string}
 */
function rateb_video_audio_bed_paths(): array
{
    $root = dirname(__DIR__, 2) . '/public/assets/audio-beds';
    if (!is_dir($root)) {
        @mkdir($root, 0755, true);
    }
    $music = $root . '/cinematic-bed.aac';
    $sfx = $root . '/whoosh-sfx.aac';
    $ffmpeg = is_file('/home/admin/bin/ffmpeg') ? '/home/admin/bin/ffmpeg' : 'ffmpeg';
    if (!is_file($music) && function_exists('proc_open')) {
        $cmd = escapeshellarg($ffmpeg) . ' -y -f lavfi -i "sine=frequency=110:duration=12,afade=t=in:st=0:d=0.5,afade=t=out:st=11:d=0.8,volume=0.35" -c:a aac -b:a 128k ' . escapeshellarg($music);
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (is_resource($p)) {
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($p);
        }
    }
    if (!is_file($sfx) && function_exists('proc_open')) {
        $cmd = escapeshellarg($ffmpeg) . ' -y -f lavfi -i "sine=frequency=420:duration=0.35,afade=t=in:st=0:d=0.05,afade=t=out:st=0.2:d=0.15,volume=0.5" -c:a aac -b:a 96k ' . escapeshellarg($sfx);
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (is_resource($p)) {
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($p);
        }
    }
    return [
        'music' => is_file($music) ? $music : '',
        'sfx' => is_file($sfx) ? $sfx : '',
        'audio_kind' => 'local_ffmpeg_bed',
        'local_ffmpeg_bed' => true,
        'ai_generation' => false,
        'provider' => 'local_ffmpeg',
    ];
}

function rateb_video_probe_seconds(string $path): ?float
{
    if (!is_file($path)) {
        return null;
    }
    $ffprobe = is_file('/home/admin/bin/ffprobe') ? '/home/admin/bin/ffprobe' : 'ffprobe';
    $probe = [];
    exec(escapeshellarg($ffprobe) . ' -v error -show_entries format=duration -of csv=p=0 ' . escapeshellarg($path), $probe);
    if (!isset($probe[0]) || !is_numeric(trim((string) $probe[0]))) {
        return null;
    }
    $seconds = (float) trim((string) $probe[0]);
    return $seconds > 0 ? $seconds : null;
}

/**
 * Align a generated clip to the storyboard timeline.
 * Trim only when the file is longer than the scene. Never stretch, loop, or duplicate.
 *
 * @return float actual generated seconds before any trim
 */
function rateb_video_normalize_clip_duration(string $clipPath, int $timelineSeconds): float
{
    $timelineSeconds = max(1, $timelineSeconds);
    $generated = rateb_video_probe_seconds($clipPath);
    if ($generated === null) {
        // ffprobe missing or failed: never accept an unverified clip for assembly.
        throw new RuntimeException('duration_unverified');
    }
    if ($generated + 0.35 < $timelineSeconds) {
        // Short clip: stretching or duplicating would fake duration.
        throw new RuntimeException('invalid');
    }
    if ($generated <= $timelineSeconds + 0.35) {
        return $generated;
    }
    $ffmpeg = is_file('/home/admin/bin/ffmpeg') ? '/home/admin/bin/ffmpeg' : 'ffmpeg';
    $trimmed = $clipPath . '.trim.mp4';
    $cmd = escapeshellarg($ffmpeg) . ' -y -i ' . escapeshellarg($clipPath)
        . ' -t ' . $timelineSeconds
        . ' -c:v libx264 -preset medium -crf 18 -an -movflags +faststart '
        . escapeshellarg($trimmed);
    if (!function_exists('proc_open')) {
        throw new RuntimeException('deferred');
    }
    $process = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('storage');
    }
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    $bytes = is_file($trimmed) ? file_get_contents($trimmed) : false;
    if ($code !== 0 || !is_string($bytes) || !str_contains(substr($bytes, 0, 32), 'ftyp')) {
        @unlink($trimmed);
        throw new RuntimeException('invalid');
    }
    if (!rename($trimmed, $clipPath) && !(copy($trimmed, $clipPath) && unlink($trimmed))) {
        @unlink($trimmed);
        throw new RuntimeException('storage');
    }
    chmod($clipPath, 0600);
    return $generated;
}

/** @param array<int,array<string,mixed>> $scenes */
const RATEB_VIDEO_VO_DURATION_TOLERANCE = 0.35;

/**
 * Explicit VO vs video policy.
 * shorter: pad silence to the video timeline (speech duration stays measured).
 * equal: mux as-is within tolerance.
 * longer: fail closed; meaningful speech is not truncated.
 *
 * @return array{ok:bool,code:string,relation:string,vo_seconds:float,video_seconds:float,pad:bool}
 */
function rateb_video_vo_duration_policy(float $voSeconds, float $videoSeconds): array
{
    $base = [
        'ok' => false,
        'code' => 'duration_unverified',
        'relation' => '',
        'vo_seconds' => $voSeconds,
        'video_seconds' => $videoSeconds,
        'pad' => false,
    ];
    if ($voSeconds <= 0 || $videoSeconds <= 0) {
        return $base;
    }
    $delta = $voSeconds - $videoSeconds;
    if ($delta > RATEB_VIDEO_VO_DURATION_TOLERANCE) {
        $base['code'] = 'vo_longer_than_video';
        $base['relation'] = 'longer';
        return $base;
    }
    if ($delta < -RATEB_VIDEO_VO_DURATION_TOLERANCE) {
        return [
            'ok' => true,
            'code' => '',
            'relation' => 'shorter',
            'vo_seconds' => $voSeconds,
            'video_seconds' => $videoSeconds,
            'pad' => true,
        ];
    }
    return [
        'ok' => true,
        'code' => '',
        'relation' => 'equal',
        'vo_seconds' => $voSeconds,
        'video_seconds' => $videoSeconds,
        'pad' => false,
    ];
}

/**
 * Probe composed campaign video for the expected TTS audio stream.
 *
 * @return array{ok:bool,code:string,has_audio:bool,duration_seconds:float}
 */
function rateb_video_verify_composed_tts_audio(string $path, float $expectedVoSeconds, float $videoSeconds): array
{
    if (isset($GLOBALS['RATEB_VIDEO_COMPOSED_AUDIO_PROBE']) && is_callable($GLOBALS['RATEB_VIDEO_COMPOSED_AUDIO_PROBE'])) {
        $probed = ($GLOBALS['RATEB_VIDEO_COMPOSED_AUDIO_PROBE'])($path, $expectedVoSeconds, $videoSeconds);
        if (!is_array($probed)) {
            return ['ok' => false, 'code' => 'duration_unverified', 'has_audio' => false, 'duration_seconds' => 0.0];
        }
        $hasAudio = !empty($probed['has_audio']);
        $duration = (float) ($probed['duration_seconds'] ?? 0);
        if (!$hasAudio || $duration <= 0) {
            return ['ok' => false, 'code' => 'missing_tts', 'has_audio' => $hasAudio, 'duration_seconds' => $duration];
        }
        return ['ok' => true, 'code' => '', 'has_audio' => true, 'duration_seconds' => $duration];
    }
    if (!is_file($path)) {
        return ['ok' => false, 'code' => 'missing_tts', 'has_audio' => false, 'duration_seconds' => 0.0];
    }
    $ffprobe = is_file('/home/admin/bin/ffprobe') ? '/home/admin/bin/ffprobe' : 'ffprobe';
    $stream = [];
    exec(escapeshellarg($ffprobe) . ' -v error -select_streams a:0 -show_entries stream=codec_type -of csv=p=0 ' . escapeshellarg($path), $stream);
    $hasAudio = isset($stream[0]) && strtolower(trim((string) $stream[0])) === 'audio';
    if (!$hasAudio) {
        return ['ok' => false, 'code' => 'missing_tts', 'has_audio' => false, 'duration_seconds' => 0.0];
    }
    $duration = rateb_video_probe_seconds($path);
    if ($duration === null) {
        return ['ok' => false, 'code' => 'duration_unverified', 'has_audio' => true, 'duration_seconds' => 0.0];
    }
    unset($expectedVoSeconds);
    if (abs($duration - $videoSeconds) > 1.0) {
        return ['ok' => false, 'code' => 'duration_unverified', 'has_audio' => true, 'duration_seconds' => $duration];
    }
    return ['ok' => true, 'code' => '', 'has_audio' => true, 'duration_seconds' => $duration];
}

function rateb_video_compose(PDO $pdo, array $job, array $campaign, array $scenes): string
{
    $ffmpeg = is_file('/home/admin/bin/ffmpeg') ? '/home/admin/bin/ffmpeg' : 'ffmpeg';
    $dir = MEDIA_ROOT . '/' . (int) $campaign['id'] . '/clips';
    $list = $dir . '/list-' . (int) $job['id'] . '.txt';
    $lines = '';
    foreach ($scenes as $index => $scene) {
        $clip = $dir . '/' . (int) $job['id'] . '-' . $index . '.mp4';
        if (!is_file($clip)) {
            throw new RuntimeException('provider');
        }
        $timelineSeconds = max(1, (int) ($scene['duration'] ?? 0));
        rateb_video_normalize_clip_duration($clip, $timelineSeconds);
        $lines .= "file " . escapeshellarg($clip) . "\n";
    }
    file_put_contents($list, $lines);
    $out = $dir . '/final-' . (int) $job['id'] . '.mp4';
    if (!function_exists('rateb_campaign_tts_audio_for_compose')) {
        require_once __DIR__ . '/campaign-tts.php';
    }
    $audio = function_exists('rateb_campaign_tts_audio_for_compose')
        ? rateb_campaign_tts_audio_for_compose($pdo, $campaign)
        : null;
    if (!is_array($audio)) {
        throw new RuntimeException('missing_tts');
    }
    $audioPath = '';
    if (function_exists('rateb_campaign_tts_media_file')) {
        $audioPath = rateb_campaign_tts_media_file($audio);
    }
    if ($audioPath === '' && function_exists('media_absolute_path')) {
        try {
            $audioPath = media_absolute_path($audio);
        } catch (Throwable $e) {
            $audioPath = '';
        }
    }
    if ($audioPath === '' || !is_file($audioPath)) {
        throw new RuntimeException('missing_tts');
    }
    $voSeconds = (float) ($audio['duration_seconds'] ?? 0);
    if ($voSeconds <= 0) {
        throw new RuntimeException('duration_unverified');
    }
    $GLOBALS['RATEB_VIDEO_COMPOSE_VO_SECONDS'] = $voSeconds;
    // Compose into the largest clip frame already produced so mixed scenes stay sharp
    // without a second crop. Fall back to storyboard ratio when clips are missing sizes.
    $width = 0;
    $height = 0;
    foreach ($scenes as $index => $scene) {
        $clipPath = $dir . '/' . (int) $job['id'] . '-' . $index . '.mp4';
        if (!is_file($clipPath)) {
            continue;
        }
        $ffprobe = is_file('/home/admin/bin/ffprobe') ? '/home/admin/bin/ffprobe' : 'ffprobe';
        $probe = [];
        exec(escapeshellarg($ffprobe) . ' -v error -select_streams v:0 -show_entries stream=width,height -of csv=p=0 ' . escapeshellarg($clipPath), $probe);
        if (isset($probe[0]) && preg_match('/^(\d+),(\d+)$/', trim($probe[0]), $m) === 1) {
            $width = max($width, (int) $m[1]);
            $height = max($height, (int) $m[2]);
        }
    }
    if ($width < 2 || $height < 2) {
        [$width, $height] = rateb_video_frame_for_scenes($scenes);
    }
    // Contain again at compose time — never crop away creative content.
    $filter = rateb_video_scale_filter($width, $height, false);
    if ((int) $job['watermark'] === 1) {
        $filter .= ",drawtext=text='RATEB AI':fontsize=36:fontcolor=white:box=1:boxcolor=black@0.45:x=w-tw-24:y=h-th-24";
    }
    $totalSeconds = 0;
    foreach ($scenes as $scene) {
        $totalSeconds += max(1, (int) ($scene['duration'] ?? 0));
    }
    $voPolicy = rateb_video_vo_duration_policy($voSeconds, (float) $totalSeconds);
    if (empty($voPolicy['ok'])) {
        throw new RuntimeException((string) ($voPolicy['code'] !== '' ? $voPolicy['code'] : 'duration_unverified'));
    }
    if (!function_exists('rateb_campaign_audio_tracks_for_compose')) {
        require_once __DIR__ . '/campaign-audio.php';
    }
    $tracks = rateb_campaign_audio_tracks_for_compose($pdo, $campaign, $scenes);
    if (empty($tracks['ok'])) {
        throw new RuntimeException((string) ($tracks['code'] !== '' ? $tracks['code'] : 'missing_audio'));
    }
    $musicPath = (string) ($tracks['music_path'] ?? '');
    $sfxTracks = is_array($tracks['sfx_tracks'] ?? null) ? $tracks['sfx_tracks'] : [];
    $requiredSfx = 0;
    if (!empty($tracks['sfx_required']) && function_exists('rateb_campaign_sfx_cues_from_scenes')) {
        $requiredSfx = count(rateb_campaign_sfx_cues_from_scenes($scenes));
    }
    $mix = rateb_campaign_audio_build_mix_filter([
        'vo_path' => $audioPath,
        'music_path' => $musicPath,
        'sfx_tracks' => $sfxTracks,
        'total_seconds' => $totalSeconds,
        'pad_vo' => !empty($voPolicy['pad']),
        'music_required' => !empty($tracks['music_required']),
        'sfx_required' => !empty($tracks['sfx_required']),
        'required_sfx_count' => $requiredSfx,
    ]);
    if (empty($mix['ok'])) {
        throw new RuntimeException((string) ($mix['code'] !== '' ? $mix['code'] : 'missing_audio'));
    }
    $cmd = escapeshellarg($ffmpeg) . ' -y -f concat -safe 0 -i ' . escapeshellarg($list);
    foreach ($mix['inputs'] as $idx => $inputPath) {
        $shouldLoop = $idx === 1 && $musicPath !== '' && $inputPath === $musicPath;
        if ($idx >= 2) {
            foreach ($sfxTracks as $track) {
                if (!empty($track['loop']) && (string) ($track['path'] ?? '') === $inputPath) {
                    $shouldLoop = true;
                    break;
                }
            }
        }
        if ($shouldLoop) {
            $cmd .= ' -stream_loop -1';
        }
        $cmd .= ' -i ' . escapeshellarg($inputPath);
    }
    $cmd .= ' -filter_complex ' . escapeshellarg('[0:v]' . $filter . '[v];' . $mix['filter']);
    $cmd .= ' -map [v] -map ' . $mix['map'] . ' -t ' . $totalSeconds;
    $cmd .= ' -c:v libx264 -preset medium -crf 18 -c:a aac -b:a 192k -movflags +faststart ' . escapeshellarg($out);
    if (!function_exists('proc_open')) {
        throw new RuntimeException('deferred');
    }
    $process = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('storage');
    }
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    $bytes = is_file($out) ? file_get_contents($out) : false;
    if ($code === 0 && is_string($bytes) && str_contains(substr($bytes, 0, 32), 'ftyp')) {
        $composed = function_exists('rateb_campaign_audio_verify_final')
            ? rateb_campaign_audio_verify_final($out, $voSeconds, (float) $totalSeconds)
            : rateb_video_verify_composed_tts_audio($out, $voSeconds, (float) $totalSeconds);
        if (empty($composed['ok'])) {
            throw new RuntimeException((string) ($composed['code'] !== '' ? $composed['code'] : 'missing_tts'));
        }
        return $bytes;
    }
    // Composition failed: keep source clips on disk for recovery and do not
    // deliver a raw scene clip as a completed campaign.
    if ((int) $job['watermark'] === 1) {
        throw new RuntimeException('watermark');
    }
    throw new RuntimeException('compose');
}

function rateb_video_message(string $code, bool $arabic): string
{
    $ar = [
        'not_configured' => 'توليد الفيديو غير مُعد على الخادم.',
        'auth' => 'تعذر التحقق من مزوّد الفيديو.',
        'rejected' => 'رفض المزوّد إنشاء الفيديو.',
        'rejected_image' => 'المزوّد رفض الصورة. استخدم صورة JPEG أو PNG أوضح.',
        'rejected_model' => 'موديل الفيديو غير متاح عند المزوّد.',
        'rejected_credit' => 'رصيد مزوّد الفيديو غير كافٍ.',
        'timeout' => 'انتهت مهلة إنشاء الفيديو.',
        'provider' => 'تعذر إنشاء الفيديو.',
        'invalid' => 'مدخلات الفيديو غير صالحة.',
        'invalid_duration' => 'مدة الفيديو غير مدعومة. اختر 5 أو 10 أو 15 أو 20 أو 30 ثانية.',
        'missing_image' => 'يلزم صورة حملة قبل إنشاء الفيديو.',
        'missing_copy' => 'اعتمد الاستراتيجية والنص أولاً.',
        'plan_limit' => 'استنفدت حد الفيديو في خطتك.',
        'plan_inactive' => 'الخطة غير متاحة.',
        'video_too_long' => 'مدة خطتك لا تكفي لمشهد الفيديو.',
        'video_paid' => '١٥ و٢٠ و٣٠ ثانية متاحة في الباقات المدفوعة.',
        'video_free_used' => 'استخدمت الفيديوين المجانيين لهذا الشهر.',
        'no_free_video_provider' => 'لا يوجد مزوّد فيديو أونلاين مجاني متاح حاليًا (أو انتهت الحصص المجانية). لم يُخصم أي رصيد.',
        'http_429' => 'مزوّدو الفيديو المجانيون مشغولون الآن. لم يُحفظ طلب انتظار ولم يُخصم أي رصيد — حاول مرة أخرى بعد قليل.',
        'provider_busy' => 'مزوّدو الفيديو المجانيون مشغولون الآن. لم يُحفظ طلب انتظار ولم يُخصم أي رصيد — حاول مرة أخرى بعد قليل.',
        'no_verified_video_capacity' => 'لا تتوفر سعة فيديو موثّقة حالياً. لم يُخصم أي رصيد ولم تُعلَّم الحملة مكتملة.',
        'genuine_video_unavailable' => 'تعذر الحصول على فيديو Runware مكتمل. لم يُستخدم مقطع محلي بديل.',
        'credits' => 'رصيد النقاط غير كافٍ، اضغط هنا لترقية الباقة',
        'package' => 'هذه الميزة غير متاحة في الباقة المجانية، اضغط هنا لترقية الباقة',
        'storage' => 'تعذر حفظ الفيديو.',
        'watermark' => 'تعذر إضافة علامة RATEB AI على الفيديو.',
        'compose' => 'تعذر تركيب الفيديو النهائي. المقاطع المصدرية محفوظة ولم تُعلَّم الحملة مكتملة.',
        'duration_unverified' => 'تعذر التحقق من مدة المقطع. لم يُقبل الفيديو للتجميع النهائي.',
        'tts_failed' => 'تعذر توليد التعليق الصوتي عبر Runware. توقف الإنتاج دون استخدام صوت بديل.',
        'invalid_voice' => 'اختر صوتاً موثّقاً من Runware. لن يُستخدم صوت بديل.',
        'voice_required' => 'اختر صوتاً موثّقاً من Runware قبل الإنتاج.',
        'gateway_disabled' => 'توليد الصوت عبر Runware غير مفعّل حالياً.',
        'modality_disabled' => 'توليد الصوت عبر Runware غير مفعّل حالياً.',
        'customer_dispatch_disarmed' => 'توليد الصوت عبر Runware غير مسلّح حالياً.',
        'provider_uncertain' => 'نتيجة توليد الصوت غير مؤكدة. لم يُنشأ طلب مدفوع مكرر.',
        'invalid_audio' => 'ملف الصوت الناتج غير صالح.',
        'over_ceiling' => 'تجاوز طلب الصوت حد التكلفة المسموح.',
        'missing_tts' => 'التعليق الصوتي المعتمد للإنتاج غير جاهز. لم يُسلَّم فيديو بدون صوت.',
        'missing_music' => 'موسيقى الحملة المطلوبة غير جاهزة. لم يُسلَّم فيديو بدون المسار الصوتي المطلوب.',
        'missing_sfx' => 'المؤثرات الصوتية المطلوبة للمشهد غير جاهزة. لم يُسلَّم فيديو بدون المسار الصوتي المطلوب.',
        'missing_audio' => 'المسار الصوتي النهائي غير مكتمل. لم يُسلَّم فيديو بدون صوت.',
        'invalid_sfx_cue' => 'مؤثر المشهد غير صالح. اترك الحقل فارغاً أو أدخل وصفاً صالحاً.',
        'music_failed' => 'تعذر توليد موسيقى الحملة عبر Runware. توقف الإنتاج دون بديل.',
        'sfx_failed' => 'تعذر توليد المؤثرات الصوتية عبر Runware. توقف الإنتاج دون بديل.',
        'vo_longer_than_video' => 'مدة التعليق الصوتي أطول من الفيديو. لم يُقطع الكلام.',
    ];
    $en = [
        'not_configured' => 'Video generation is not configured.',
        'auth' => 'The video provider could not be authenticated.',
        'rejected' => 'The provider rejected the video.',
        'rejected_image' => 'The provider rejected the image. Use a clearer JPEG or PNG.',
        'rejected_model' => 'The video model is not available from the provider.',
        'rejected_credit' => 'The video provider has no remaining credit.',
        'timeout' => 'Video generation timed out.',
        'provider' => 'The video could not be generated.',
        'invalid' => 'The video input is invalid.',
        'invalid_duration' => 'That video duration is not supported. Choose 5, 10, 15, 20, or 30 seconds.',
        'missing_image' => 'A campaign image is required before video generation.',
        'missing_copy' => 'Approve the strategy and copy first.',
        'plan_limit' => 'The video limit for your plan has been reached.',
        'plan_inactive' => 'The plan is not available.',
        'video_too_long' => 'Your plan duration is too short for a video scene.',
        'video_paid' => '15, 20, and 30 seconds are available on paid plans.',
        'video_free_used' => 'The two free videos for this month have been used.',
        'no_free_video_provider' => 'No free online video provider is available right now (or free quotas are exhausted). No credits were charged.',
        'http_429' => 'Free video providers are busy right now. No waiting job was saved and no credits were charged — try again shortly.',
        'provider_busy' => 'Free video providers are busy right now. No waiting job was saved and no credits were charged — try again shortly.',
        'no_verified_video_capacity' => 'No verified video capacity is available right now. No credits were charged and the campaign was not marked complete.',
        'genuine_video_unavailable' => 'A completed Runware video was not available. No local clip was substituted.',
        'credits' => 'Not enough credits. Click here to upgrade.',
        'package' => 'This feature is not in the free package. Click here to upgrade.',
        'storage' => 'The video could not be saved.',
        'watermark' => 'The RATEB AI mark could not be applied to the video.',
        'compose' => 'The final video could not be composed. Source clips were kept and the campaign was not marked complete.',
        'duration_unverified' => 'The clip duration could not be verified. The video was not accepted for final assembly.',
        'tts_failed' => 'Runware TTS failed. Production stopped with no voice fallback.',
        'invalid_voice' => 'Choose a documented Runware TTS voice. No substitute voice will be used.',
        'voice_required' => 'Choose a documented Runware TTS voice before production.',
        'gateway_disabled' => 'Runware speech generation is currently disabled.',
        'modality_disabled' => 'Runware speech generation is currently disabled.',
        'customer_dispatch_disarmed' => 'Runware speech generation is currently disarmed.',
        'provider_uncertain' => 'Speech generation result is uncertain. No duplicate paid task was created.',
        'invalid_audio' => 'The generated audio file is invalid.',
        'over_ceiling' => 'The speech request exceeds the allowed cost ceiling.',
        'missing_tts' => 'Verified campaign speech is not ready. A video without voice-over was not delivered.',
        'missing_music' => 'Required campaign music is not ready. A video without the required audio track was not delivered.',
        'missing_sfx' => 'Required scene sound effects are not ready. A video without the required audio track was not delivered.',
        'missing_audio' => 'The final audio mix is incomplete. A video without audio was not delivered.',
        'invalid_sfx_cue' => 'The scene sound-effect cue is invalid. Leave it empty or enter a valid description.',
        'music_failed' => 'Runware music generation failed. Production stopped with no substitute.',
        'sfx_failed' => 'Runware sound-effect generation failed. Production stopped with no substitute.',
        'vo_longer_than_video' => 'The voice-over is longer than the video. Speech was not truncated.',
    ];
    $map = $arabic ? $ar : $en;
    return $map[$code] ?? ($arabic ? 'تعذر إنشاء الفيديو.' : 'The video could not be generated.');
}
