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
 * Local slideshow output size. Keep Runway prompts at 720x1280, but encode local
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
 * Build a fast looping slideshow timeline: short beats that cycle every attached
 * image at least twice when the selected duration allows it.
 *
 * @return array<int,int>
 */
function rateb_video_clips_for_images(int $seconds, int $imageCount): array
{
    $base = rateb_video_clips($seconds);
    if ($base === []) {
        return [];
    }
    // Free online providers (Agnes etc.): one coherent provider job per duration.
    // Never slice a 5s free clip into five 1-second API creates.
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
        if ((string) ($row['approval_status'] ?? '') !== 'approved') {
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
    $seconds = max(4, min(12, $planSeconds > 0 ? $planSeconds : 10));
    $spokenCopy = rateb_video_copy_text((string) ($copyParts[0] ?? ''), $prefer, rateb_video_voiceover_limit());
    $copyLine = mb_substr($spokenCopy, 0, 180);
    $prompt = rateb_video_cinematic_prompt($campaign, $strategy, $copyLine, $style, $prefer);
    $purpose = mb_substr($copyLine !== '' ? $copyLine : (string) ($campaign['product_name'] ?? ''), 0, 180);
    return [[
        'scene' => 1,
        'visual' => $prompt,
        'voiceover' => $spokenCopy !== '' ? $spokenCopy : $purpose,
        'purpose' => $purpose,
        'image_id' => 0,
        'duration' => $seconds,
        'ratio' => '9:16',
        'motion' => 'cinematic camera push-in, real moving scenes',
        'prompt' => $prompt,
        'mode' => 't2v',
        'task_id' => '',
        'status' => 'queued',
        'url' => '',
    ]];
}

function rateb_video_storyboard(array $campaign, array $strategy, array $copyParts, array $images, int $planSeconds, array $brand = [], string $prefer = 'ar'): array
{
    $images = array_values(array_filter($images, 'is_array'));
    if ($images === []) {
        return rateb_video_storyboard_direct_t2v($campaign, $strategy, $copyParts, $planSeconds, $brand, $prefer);
    }
    $clips = rateb_video_clips_for_images($planSeconds, count($images));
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
function rateb_video_start(PDO $pdo, array $campaign, array $strategyRow, array $copyRows, array $images, int $seconds = 5): array
{
    $lockCheck = rateb_campaign_lock_for_generation($pdo, (int) ($campaign['id'] ?? 0), (int) ($campaign['user_id'] ?? 0));
    if (!$lockCheck['ok']) {
        return ['ok' => false, 'code' => $lockCheck['code'], 'job_id' => 0, 'status' => 'failed'];
    }
    $campaign = $lockCheck['campaign'];
    $provider = rateb_video_provider();
    // Free-only product path: render locally in seconds (Ken Burns + voiceover).
    // Online free providers (Agnes/Replicate/Magic Hour) are queue-bound and feel broken to customers.
    if (rateb_video_free_only_mode()) {
        $providerName = 'local';
    } elseif ($provider instanceof FreeOnlineVideoManager) {
        // Immediate dispatch only — never accept a soft waiting-queue job while cooling.
        if (!rateb_video_registry_has_configured_free()) {
            return ['ok' => false, 'code' => 'no_free_video_provider', 'job_id' => 0, 'status' => 'failed'];
        }
        // Capacity preflight: health "accepting" is not create proof. Refuse before any charge.
        if (!function_exists('rateb_video_production_preflight')) {
            require_once __DIR__ . '/production-capacity.php';
        }
        $preflight = rateb_video_production_preflight(false);
        $open = rateb_video_production_campaign_open_allowed(false);
        // Direct path: refuse before charge unless primary + 2 backups are create-verified.
        if (!$preflight['ok'] || empty($open['ok']) || count($open['ready'] ?? []) < 3) {
            return [
                'ok' => false,
                'code' => 'no_verified_video_capacity',
                'job_id' => 0,
                'status' => 'failed',
                'capacity' => $preflight['snapshot'],
            ];
        }
        $providerName = 'free_chain';
    } else {
        if (!rateb_video_registry_paid_approved() && $provider->name() !== 'private') {
            return ['ok' => false, 'code' => 'no_free_video_provider', 'job_id' => 0, 'status' => 'failed'];
        }
        $providerName = $provider->configured() ? $provider->name() : 'local';
    }
    if ((string) ($strategyRow['approval_status'] ?? '') !== 'approved') {
        return ['ok' => false, 'code' => 'missing_copy', 'job_id' => 0, 'status' => 'failed'];
    }
    $approvedCopy = false;
    foreach ($copyRows as $row) {
        if ((string) ($row['approval_status'] ?? '') === 'approved') {
            $approvedCopy = true;
            break;
        }
    }
    if (!$approvedCopy) {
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
        : rateb_video_storyboard($campaign, $strategy, $parts, $images, $seconds, rateb_video_brand($pdo, (int) $campaign['user_id']), $prefer);
    if ($scenes === []) {
        return ['ok' => false, 'code' => 'invalid', 'job_id' => 0, 'status' => 'failed'];
    }
    // Local Ken Burns is not Direct T2V — refuse free-only local for text-only jobs.
    if ($directT2v && $providerName === 'local') {
        return ['ok' => false, 'code' => 'no_verified_video_capacity', 'job_id' => 0, 'status' => 'failed'];
    }
    $seconds = 0;
    foreach ($scenes as $scene) {
        $seconds += (int) $scene['duration'];
    }
    // Free-only (local instant) and verified free online jobs skip RATEB reserve/charge.
    if (($providerName === 'local' && rateb_video_free_only_mode())
        || ($providerName === 'free_chain' && rateb_video_free_agnes_no_credit())) {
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

    // Free chain: dispatch provider create NOW. Record EVERY provider attempt (failed failover & accepted) BEFORE inserting video_jobs.
    if ($providerName === 'free_chain' && $provider instanceof FreeOnlineVideoManager) {
        $dispatch = rateb_video_dispatch_free_immediate($pdo, $campaign, $provider, $scenes);
        $drained = $provider->drainAttempts();
        $acceptedExpenseId = 0;
        foreach ($drained as $vAtt) {
            $expId = rateb_record_preview_expense($pdo, [
                'user_id' => (int) $campaign['user_id'],
                'campaign_id' => (int) $campaign['id'],
                'usage_id' => (int) ($gate['id'] ?? 0) > 0 ? (int) $gate['id'] : null,
                'stage' => 'video',
                'provider' => (string) ($vAtt['provider'] ?? $providerName),
                'model' => $providerName,
                'units' => 1,
                'seconds' => (int) ($vAtt['seconds'] ?? $seconds),
                'attempt_status' => !empty($vAtt['ok']) ? 'succeeded' : 'failed',
                'cost_basis' => 'estimated',
                'idempotency_key' => 'preview_video:' . (int) $campaign['id'] . ':' . (string) $vAtt['attempt_id'],
            ]);
            if (!empty($vAtt['ok']) && $expId > 0) {
                $acceptedExpenseId = $expId;
            }
        }
        if (!$dispatch['ok']) {
            $usageId = (int) ($gate['id'] ?? 0);
            if ($usageId > 0) {
                rateb_reservation_settle($pdo, $usageId, (int) $campaign['user_id'], 'failed', 'video_storyboard');
            }
            return [
                'ok' => false,
                'code' => (string) $dispatch['code'],
                'job_id' => 0,
                'status' => 'failed',
                'dispatch_ms' => (int) ($dispatch['dispatch_ms'] ?? 0),
            ];
        }
        $scenes = $dispatch['scenes'];
        $insert = $pdo->prepare(
            "INSERT INTO video_jobs (campaign_id, user_id, status, provider, storyboard, usage_id, watermark, approval_status, error_code)
             VALUES (?, ?, 'processing', ?, ?, ?, ?, 'draft', '')"
        );
        $insert->execute([
            (int) $campaign['id'],
            (int) $campaign['user_id'],
            $providerName,
            json_encode($scenes, JSON_UNESCAPED_UNICODE),
            (int) $gate['id'],
            !empty($gate['watermark']) ? 1 : 0,
        ]);
        $newJobId = (int) $pdo->lastInsertId();
        if ($acceptedExpenseId > 0 && $newJobId > 0) {
            try {
                $pdo->prepare('UPDATE campaign_preview_expenses SET video_job_id = ? WHERE id = ?')->execute([$newJobId, $acceptedExpenseId]);
            } catch (Throwable) {
            }
        } elseif ($drained === []) {
            $firstTask = (string) ($scenes[0]['task_id'] ?? '');
            $taskProvider = str_contains($firstTask, ':') ? strtolower(explode(':', $firstTask, 2)[0]) : $providerName;
            rateb_record_preview_expense($pdo, [
                'user_id' => (int) $campaign['user_id'],
                'campaign_id' => (int) $campaign['id'],
                'usage_id' => (int) $gate['id'] > 0 ? (int) $gate['id'] : null,
                'video_job_id' => $newJobId,
                'stage' => 'video',
                'provider' => $taskProvider,
                'model' => $providerName,
                'units' => 1,
                'seconds' => $seconds,
                'attempt_status' => 'succeeded',
                'cost_basis' => 'estimated',
                'idempotency_key' => 'preview_video:' . (int) $campaign['id'] . ':' . $newJobId . ':' . ($firstTask !== '' ? $firstTask : 'scene0'),
            ]);
        }
        return [
            'ok' => true,
            'code' => '',
            'job_id' => $newJobId,
            'status' => 'processing',
            'dispatch_ms' => (int) ($dispatch['dispatch_ms'] ?? 0),
        ];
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

/**
 * Call verified-free providers immediately (same request failover on 429).
 *
 * @param array<int,array<string,mixed>> $scenes
 * @return array{ok:bool,code:string,scenes:array<int,array<string,mixed>>,dispatch_ms:int}
 */
function rateb_video_dispatch_free_immediate(PDO $pdo, array $campaign, FreeOnlineVideoManager $provider, array $scenes): array
{
    $started = hrtime(true);
    if ($scenes === [] || !is_array($scenes[0] ?? null)) {
        return ['ok' => false, 'code' => 'invalid', 'scenes' => $scenes, 'dispatch_ms' => 0];
    }
    $scene = $scenes[0];
    $t2v = ((string) ($scene['mode'] ?? '') === 't2v') || (int) ($scene['image_id'] ?? 0) < 1;
    try {
        if ($t2v) {
            $created = $provider->generateFromText(
                (string) ($scene['prompt'] ?? ''),
                (int) ($scene['duration'] ?? 10),
                (string) ($scene['ratio'] ?? rateb_video_ratio()),
                true
            );
        } else {
            $image = $pdo->prepare('SELECT * FROM campaign_media WHERE id = ? AND campaign_id = ? AND user_id = ? AND kind = \'image\'');
            $image->execute([(int) ($scene['image_id'] ?? 0), (int) $campaign['id'], (int) $campaign['user_id']]);
            $row = $image->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return ['ok' => false, 'code' => 'missing_image', 'scenes' => $scenes, 'dispatch_ms' => 0];
            }
            $created = $provider->generateFromImage(
                rateb_video_image_data_uri($row),
                (string) ($scene['prompt'] ?? ''),
                (int) ($scene['duration'] ?? 5),
                rateb_video_ratio(),
                true
            );
        }
        $taskId = (string) ($created['task_id'] ?? '');
        if ($taskId === '') {
            throw new RuntimeException('provider');
        }
        $scenes[0]['task_id'] = $taskId;
        $scenes[0]['status'] = 'processing';
        if ($t2v) {
            $scenes[0]['mode'] = 't2v';
        }
        return [
            'ok' => true,
            'code' => '',
            'scenes' => $scenes,
            'dispatch_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
        ];
    } catch (RuntimeException $error) {
        $code = $error->getMessage();
        if ($code === 'http_429' || $code === 'provider_busy') {
            $code = 'provider_busy';
        } elseif (!in_array($code, ['not_configured', 'auth', 'rejected', 'rejected_image', 'rejected_model', 'rejected_credit', 'timeout', 'provider', 'invalid', 'missing_image', 'no_free_video_provider'], true)) {
            $code = 'provider';
        }
        return [
            'ok' => false,
            'code' => $code,
            'scenes' => $scenes,
            'dispatch_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
        ];
    }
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
    $backoff = rateb_video_registry_cooldown_seconds('agnes', $attempts + 1);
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
                if ($t2v && ($jobProvider === 'local' || $jobProvider === '')) {
                    throw new RuntimeException('no_verified_video_capacity');
                }
                if ($jobProvider === 'free_chain') {
                    if (!$provider instanceof FreeOnlineVideoManager || !$provider->configured()) {
                        throw new RuntimeException(
                            rateb_video_registry_all_cooling_or_unavailable()
                                ? 'http_429'
                                : 'no_free_video_provider'
                        );
                    }
                }
                $singleAttemptId = rateb_new_provider_attempt_id('video_scene' . $index);
                $recordManagerAttempts = static function () use ($provider, $pdo, $campaign, $job, $jobProvider, $scene): bool {
                    if (!$provider instanceof FreeOnlineVideoManager) {
                        return false;
                    }
                    $drained = $provider->drainAttempts();
                    if ($drained === []) {
                        return false;
                    }
                    foreach ($drained as $vAtt) {
                        rateb_record_preview_expense($pdo, [
                            'user_id' => (int) $campaign['user_id'],
                            'campaign_id' => (int) $campaign['id'],
                            'usage_id' => (int) ($job['usage_id'] ?? 0) > 0 ? (int) $job['usage_id'] : null,
                            'video_job_id' => (int) $job['id'],
                            'stage' => 'video',
                            'provider' => (string) ($vAtt['provider'] ?? $jobProvider),
                            'model' => $jobProvider,
                            'units' => 1,
                            'seconds' => (int) ($vAtt['seconds'] ?? ($scene['duration'] ?? 5)),
                            'attempt_status' => !empty($vAtt['ok']) ? 'succeeded' : 'failed',
                            'cost_basis' => 'estimated',
                            'idempotency_key' => 'preview_video:' . (int) $campaign['id'] . ':' . (string) $vAtt['attempt_id'],
                        ]);
                    }
                    return true;
                };
                if ($t2v) {
                    try {
                        $created = $provider->generateFromText(
                            (string) $scene['prompt'],
                            (int) $scene['duration'],
                            rateb_video_ratio()
                        );
                        $recordedViaManager = $recordManagerAttempts();
                    } catch (RuntimeException $t2vErr) {
                        if (!$recordManagerAttempts()) {
                            rateb_record_preview_expense($pdo, [
                                'user_id' => (int) $campaign['user_id'],
                                'campaign_id' => (int) $campaign['id'],
                                'usage_id' => (int) ($job['usage_id'] ?? 0) > 0 ? (int) $job['usage_id'] : null,
                                'video_job_id' => (int) $job['id'],
                                'stage' => 'video',
                                'provider' => $jobProvider !== '' ? $jobProvider : $provider->name(),
                                'model' => $jobProvider,
                                'units' => 1,
                                'seconds' => (int) ($scene['duration'] ?? 5),
                                'attempt_status' => 'failed',
                                'cost_basis' => 'estimated',
                                'idempotency_key' => 'preview_video:' . (int) $campaign['id'] . ':' . $singleAttemptId,
                            ]);
                        }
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
                    // Local jobs (free-only instant path) always Ken Burns. Online free_chain stays online-only.
                    if ($jobProvider === 'local' || (!$provider->configured() && $jobProvider !== 'free_chain')) {
                        $localFrame = rateb_video_local_clip($campaign, $job, $index, $row, (int) $scene['duration'], $sceneRatio, $localFrame);
                        $scenes[$index]['status'] = 'ready';
                        $scenes[$index]['local'] = true;
                        $pdo->prepare("UPDATE video_jobs SET status = 'processing', storyboard = ? WHERE id = ?")->execute([
                            json_encode($scenes, JSON_UNESCAPED_UNICODE),
                            (int) $job['id'],
                        ]);
                        continue;
                    }
                    try {
                        $created = $provider->generateFromImage(
                            rateb_video_image_data_uri($row),
                            (string) $scene['prompt'],
                            (int) $scene['duration'],
                            rateb_video_ratio()
                        );
                        $recordedViaManager = $recordManagerAttempts();
                    } catch (RuntimeException $providerError) {
                        if (!$recordManagerAttempts()) {
                            rateb_record_preview_expense($pdo, [
                                'user_id' => (int) $campaign['user_id'],
                                'campaign_id' => (int) $campaign['id'],
                                'usage_id' => (int) ($job['usage_id'] ?? 0) > 0 ? (int) $job['usage_id'] : null,
                                'video_job_id' => (int) $job['id'],
                                'stage' => 'video',
                                'provider' => $jobProvider !== '' ? $jobProvider : $provider->name(),
                                'model' => $jobProvider,
                                'units' => 1,
                                'seconds' => (int) ($scene['duration'] ?? 5),
                                'attempt_status' => 'failed',
                                'cost_basis' => 'estimated',
                                'idempotency_key' => 'preview_video:' . (int) $campaign['id'] . ':' . $singleAttemptId,
                            ]);
                        }
                        // Direct / free_chain: never silent local fallback.
                        if ($jobProvider === 'free_chain' || $providerError->getMessage() !== 'rejected_credit') {
                            throw $providerError;
                        }
                        $localFrame = rateb_video_local_clip($campaign, $job, $index, $row, (int) $scene['duration'], $sceneRatio, $localFrame);
                        $scenes[$index]['status'] = 'ready';
                        $scenes[$index]['local'] = true;
                        $pdo->prepare("UPDATE video_jobs SET status = 'processing', storyboard = ? WHERE id = ?")->execute([
                            json_encode($scenes, JSON_UNESCAPED_UNICODE),
                            (int) $job['id'],
                        ]);
                        continue;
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
                        'seconds' => (int) ($scene['duration'] ?? 5),
                        'attempt_status' => 'succeeded',
                        'cost_basis' => 'estimated',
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
            $scenes[$index]['status'] = 'ready';
            $scenes[$index]['url'] = '';
            $pdo->prepare('UPDATE video_jobs SET storyboard = ? WHERE id = ?')->execute([
                json_encode($scenes, JSON_UNESCAPED_UNICODE),
                (int) $job['id'],
            ]);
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
        $audioWanted = $pdo->prepare("SELECT id FROM campaign_media WHERE campaign_id = ? AND user_id = ? AND kind = 'audio' LIMIT 1");
        $audioWanted->execute([(int) $campaign['id'], (int) $campaign['user_id']]);
        $verify = rateb_video_campaign_deliverable_verify(
            $pdo,
            (int) $campaign['id'],
            (int) $campaign['user_id'],
            (bool) $audioWanted->fetchColumn()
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
        $code = in_array($error->getMessage(), ['not_configured', 'auth', 'rejected', 'rejected_image', 'rejected_model', 'rejected_credit', 'timeout', 'provider', 'invalid', 'missing_image', 'storage', 'watermark', 'no_free_video_provider', 'http_429', 'provider_busy'], true)
            ? $error->getMessage()
            : 'provider';
        if ($error->getMessage() === 'deferred') {
            $job['status'] = 'processing';
            $job['error_code'] = '';
            return $job;
        }
        // Free-chain: never soft-queue for later retries. Fail immediately (zero waiting queue).
        if ((string) ($job['provider'] ?? '') === 'free_chain'
            && ($code === 'http_429' || $code === 'provider_busy' || $code === 'no_free_video_provider')) {
            rateb_video_fail($pdo, $job, $code === 'http_429' ? 'provider_busy' : $code);
            $job['status'] = 'failed';
            $job['error_code'] = $code === 'http_429' ? 'provider_busy' : $code;
            return $job;
        }
        // Non-free providers may still soft-defer (legacy paid path only).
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
    // here — that helper shrinks to 720x1280 for Runway and ruins local sharpness.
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
 *
 * @return array{music:string,sfx:string}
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
    ];
}

/** @param array<int,array<string,mixed>> $scenes */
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
        $lines .= "file " . escapeshellarg($clip) . "\n";
    }
    file_put_contents($list, $lines);
    $out = $dir . '/final-' . (int) $job['id'] . '.mp4';
    $voice = $pdo->prepare('SELECT * FROM campaign_media WHERE campaign_id = ? AND user_id = ? AND kind = \'audio\' ORDER BY id DESC LIMIT 1');
    $voice->execute([(int) $campaign['id'], (int) $campaign['user_id']]);
    $audio = $voice->fetch();
    $audioPath = $audio ? media_absolute_path($audio) : '';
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
    $beds = rateb_video_audio_bed_paths();
    $musicPath = (string) ($beds['music'] ?? '');
    $sfxPath = (string) ($beds['sfx'] ?? '');
    $cmd = escapeshellarg($ffmpeg) . ' -y -f concat -safe 0 -i ' . escapeshellarg($list);
    $inputs = 1;
    if ($audioPath !== '' && is_file($audioPath)) {
        $cmd .= ' -i ' . escapeshellarg($audioPath);
        $inputs++;
    }
    $hasMusic = $musicPath !== '' && is_file($musicPath);
    $hasSfx = $sfxPath !== '' && is_file($sfxPath);
    if ($hasMusic) {
        $cmd .= ' -stream_loop -1 -i ' . escapeshellarg($musicPath);
        $inputs++;
    }
    if ($hasSfx) {
        $cmd .= ' -stream_loop -1 -i ' . escapeshellarg($sfxPath);
        $inputs++;
    }
    if ($audioPath !== '' && is_file($audioPath)) {
        $mixParts = [];
        $mixParts[] = '[1:a]apad=whole_dur=' . $totalSeconds . ',volume=1.0[vo]';
        $labels = ['[vo]'];
        $next = 2;
        if ($hasMusic) {
            $mixParts[] = '[' . $next . ':a]volume=0.22,afade=t=in:st=0:d=0.4,afade=t=out:st=' . max(0.5, $totalSeconds - 0.6) . ':d=0.5[m]';
            $labels[] = '[m]';
            $next++;
        }
        if ($hasSfx) {
            $mixParts[] = '[' . $next . ':a]volume=0.14,afade=t=in:st=0:d=0.15[s]';
            $labels[] = '[s]';
        }
        $n = count($labels);
        $mixParts[] = implode('', $labels) . 'amix=inputs=' . $n . ':duration=first:dropout_transition=0[a]';
        $cmd .= ' -filter_complex ' . escapeshellarg('[0:v]' . $filter . '[v];' . implode(';', $mixParts));
        $cmd .= ' -map [v] -map [a] -t ' . $totalSeconds;
    } else {
        $cmd .= ' -vf ' . escapeshellarg($filter) . ' -an -t ' . $totalSeconds;
    }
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
        return $bytes;
    }
    $fallback = rateb_video_single_clip($dir, $job, $scenes);
    if ($fallback !== null) {
        return $fallback;
    }
    if ((int) $job['watermark'] === 1) {
        throw new RuntimeException('watermark');
    }
    throw new RuntimeException('storage');
}

/** @param array<int,array<string,mixed>> $scenes */
function rateb_video_single_clip(string $dir, array $job, array $scenes): ?string
{
    $found = null;
    foreach ($scenes as $index => $scene) {
        $clip = $dir . '/' . (int) $job['id'] . '-' . $index . '.mp4';
        $bytes = is_file($clip) ? file_get_contents($clip) : false;
        if (!is_string($bytes) || !str_contains(substr($bytes, 0, 32), 'ftyp')) {
            continue;
        }
        if ($found !== null) {
            return null;
        }
        $found = $bytes;
    }
    return $found;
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
        'credits' => 'رصيد النقاط غير كافٍ، اضغط هنا لترقية الباقة',
        'package' => 'هذه الميزة غير متاحة في الباقة المجانية، اضغط هنا لترقية الباقة',
        'storage' => 'تعذر حفظ الفيديو.',
        'watermark' => 'تعذر إضافة علامة RATEB AI على الفيديو.',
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
        'credits' => 'Not enough credits. Click here to upgrade.',
        'package' => 'This feature is not in the free package. Click here to upgrade.',
        'storage' => 'The video could not be saved.',
        'watermark' => 'The RATEB AI mark could not be applied to the video.',
    ];
    $map = $arabic ? $ar : $en;
    return $map[$code] ?? ($arabic ? 'تعذر إنشاء الفيديو.' : 'The video could not be generated.');
}
