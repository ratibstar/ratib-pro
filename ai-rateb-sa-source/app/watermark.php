<?php
declare(strict_types=1);

function rateb_apply_watermark(string $bytes, string $mime): array
{
    if (!function_exists('imagecreatefromstring')) {
        throw new RuntimeException('watermark');
    }
    $image = @imagecreatefromstring($bytes);
    if ($image === false) {
        throw new RuntimeException('watermark');
    }
    $width = imagesx($image);
    $height = imagesy($image);
    $label = 'RATEB AI';
    $background = imagecolorallocatealpha($image, 24, 16, 48, 45);
    $foreground = imagecolorallocate($image, 255, 255, 255);
    $boxWidth = imagefontwidth(3) * strlen($label) + 18;
    $boxHeight = imagefontheight(3) + 12;
    imagefilledrectangle($image, max(0, $width - $boxWidth - 10), max(0, $height - $boxHeight - 10), $width - 8, $height - 8, $background);
    imagestring($image, 3, max(8, $width - $boxWidth), max(8, $height - $boxHeight), $label, $foreground);
    ob_start();
    $saved = false;
    $outMime = $mime;
    if ($mime === 'image/png') {
        $saved = imagepng($image);
    } elseif ($mime === 'image/webp' && function_exists('imagewebp')) {
        $saved = imagewebp($image, null, 85);
    } elseif ($mime === 'image/gif') {
        $saved = imagegif($image);
    } else {
        $saved = imagejpeg($image, null, 90);
        $outMime = 'image/jpeg';
    }
    $output = ob_get_clean();
    imagedestroy($image);
    if ($saved !== true || !is_string($output) || $output === '') {
        throw new RuntimeException('watermark');
    }
    return ['bytes' => $output, 'mime' => $outMime];
}

/**
 * Downscaled, visibly watermarked preview image for unsettled campaigns.
 *
 * @return array{bytes:string,mime:string}
 */
function rateb_preview_watermarked_image(string $bytes): array
{
    if (!function_exists('imagecreatefromstring')) {
        throw new RuntimeException('watermark');
    }
    $src = @imagecreatefromstring($bytes);
    if ($src === false) {
        throw new RuntimeException('watermark');
    }
    $srcW = imagesx($src);
    $srcH = imagesy($src);
    $scale = min(1.0, 640 / max(1, max($srcW, $srcH)));
    $dstW = max(64, (int) round($srcW * $scale));
    $dstH = max(64, (int) round($srcH * $scale));
    $canvas = imagecreatetruecolor($dstW, $dstH);
    if ($canvas === false) {
        imagedestroy($src);
        throw new RuntimeException('watermark');
    }
    imagecopyresampled($canvas, $src, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);
    imagedestroy($src);

    imagealphablending($canvas, true);
    $bandBg = imagecolorallocatealpha($canvas, 12, 12, 20, 52);
    $fg = imagecolorallocatealpha($canvas, 255, 255, 255, 28);
    $text = 'RATEB AI PREVIEW - UNAPPROVED';
    $font = 4;
    $tw = imagefontwidth($font) * strlen($text);
    $th = imagefontheight($font);

    // Tiled horizontal preview bands across the image so cropping cannot remove the watermark.
    for ($y = (int) round($dstH * 0.22); $y < $dstH - $th; $y += max(90, (int) round($dstH * 0.28))) {
        imagefilledrectangle($canvas, 0, $y - 6, $dstW, $y + $th + 6, $bandBg);
        for ($x = 16; $x < $dstW; $x += $tw + 48) {
            imagestring($canvas, $font, $x, $y, $text, $fg);
        }
    }

    ob_start();
    $saved = imagejpeg($canvas, null, 68);
    $out = ob_get_clean();
    imagedestroy($canvas);
    if ($saved !== true || !is_string($out) || $out === '') {
        throw new RuntimeException('watermark');
    }
    return ['bytes' => $out, 'mime' => 'image/jpeg'];
}

function rateb_find_ffmpeg_binary(): string
{
    foreach (['/home/admin/bin/ffmpeg', '/usr/local/bin/ffmpeg', '/usr/bin/ffmpeg'] as $candidate) {
        if (is_executable($candidate)) {
            return $candidate;
        }
    }
    return 'ffmpeg';
}

/**
 * Generate or reuse cached preview-quality watermarked video/audio for unsettled campaigns.
 * Fails closed (throws RuntimeException) rather than ever exposing original master files.
 *
 * @return array{path:string,mime:string}
 */
function rateb_preview_av_target(string $sourcePath, string $kind, int $campaignId, int $mediaId): string
{
    $extension = $kind === 'video' ? 'mp4' : 'mp3';
    return dirname($sourcePath) . '/preview-wm/preview-' . $campaignId . '-' . $mediaId . '.' . $extension;
}

function rateb_preview_av_is_fresh(string $sourcePath, string $kind, int $campaignId, int $mediaId): bool
{
    $target = rateb_preview_av_target($sourcePath, $kind, $campaignId, $mediaId);
    return is_file($target)
        && filesize($target) > ($kind === 'video' ? 1000 : 256)
        && filemtime($target) >= filemtime($sourcePath);
}

function rateb_preview_watermarked_av_file(string $sourcePath, string $kind, int $campaignId, int $mediaId): array
{
    if (!is_file($sourcePath) || !in_array($kind, ['video', 'audio'], true)) {
        throw new RuntimeException('preview_unavailable');
    }
    $target = rateb_preview_av_target($sourcePath, $kind, $campaignId, $mediaId);
    if (rateb_preview_av_is_fresh($sourcePath, $kind, $campaignId, $mediaId)) {
        return ['path' => $target, 'mime' => $kind === 'video' ? 'video/mp4' : 'audio/mpeg'];
    }
    // PHP-FPM disables proc_open on production; previews are pre-rendered by cli/render-videos.php.
    if (!function_exists('proc_open')) {
        throw new RuntimeException('preview_unavailable');
    }
    $cacheDir = dirname($target);
    if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0700, true) && !is_dir($cacheDir)) {
        throw new RuntimeException('preview_unavailable');
    }
    $ffmpeg = rateb_find_ffmpeg_binary();

    if ($kind === 'video') {
        // Try burned-in RATEB AI PREVIEW text + preview band at 480p low-bitrate; fall back to visible preview grid bars if drawtext font is absent.
        $vfText = "scale=-2:480,drawbox=x=0:y=(ih*0.42):w=iw:h=52:color=black@0.55:t=fill,drawtext=text='RATEB AI PREVIEW':x=(w-text_w)/2:y=(h*0.42)+14:fontsize=24:fontcolor=white@0.85";
        $vfBars = "scale=-2:480,drawbox=x=0:y=(ih*0.25):w=iw:h=28:color=black@0.50:t=fill,drawbox=x=0:y=(ih*0.50):w=iw:h=36:color=white@0.38:t=fill,drawbox=x=0:y=(ih*0.75):w=iw:h=28:color=black@0.50:t=fill";
        foreach ([$vfText, $vfBars] as $vf) {
            $tmp = $target . '.tmp.mp4';
            @unlink($tmp);
            $cmd = [$ffmpeg, '-y', '-i', $sourcePath, '-vf', $vf, '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '31', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-b:a', '64k', '-movflags', '+faststart', $tmp];
            $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (is_resource($proc)) {
                fclose($pipes[0]);
                stream_get_contents($pipes[1]);
                stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                if (proc_close($proc) === 0 && is_file($tmp) && filesize($tmp) > 1000) {
                    @chmod($tmp, 0600);
                    @rename($tmp, $target);
                    return ['path' => $target, 'mime' => 'video/mp4'];
                }
            }
            @unlink($tmp);
        }
        throw new RuntimeException('preview_unavailable');
    }

    if ($kind === 'audio') {
        $tmp = $target . '.tmp.mp3';
        @unlink($tmp);
        // Low-bitrate mono preview mixed with a soft periodic watermark chime every 5 seconds.
        $filter = "[0:a]aresample=22050,pan=mono|c0=0.85*c0[vo];aevalsrc='0.06*sin(2*PI*880*t)*lt(mod(t,5),0.18)':s=22050:d=120[wm];[vo][wm]amix=inputs=2:duration=first:dropout_transition=0";
        $cmd = [$ffmpeg, '-y', '-i', $sourcePath, '-filter_complex', $filter, '-c:a', 'libmp3lame', '-b:a', '48k', $tmp];
        $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (is_resource($proc)) {
            fclose($pipes[0]);
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($proc) === 0 && is_file($tmp) && filesize($tmp) > 256) {
                @chmod($tmp, 0600);
                @rename($tmp, $target);
                return ['path' => $target, 'mime' => 'audio/mpeg'];
            }
        }
        @unlink($tmp);
        throw new RuntimeException('preview_unavailable');
    }

    throw new RuntimeException('preview_unavailable');
}

/**
 * Render missing watermarked AI video/audio previews for campaigns without deliverable access.
 * CLI only: web requests cannot spawn ffmpeg. A source that fails once is skipped until it changes.
 *
 * @return array{built:int,failed:int}
 */
function rateb_prebuild_av_previews(PDO $pdo, int $maxAttempts = 10): array
{
    $result = ['built' => 0, 'failed' => 0];
    if (!function_exists('proc_open') || !defined('MEDIA_ROOT')) {
        return $result;
    }
    $root = realpath(MEDIA_ROOT);
    if ($root === false) {
        return $result;
    }
    $rows = $pdo->query(
        "SELECT m.id, m.campaign_id, m.kind, m.stored_name, c.status, c.approval_status, c.financial_status
         FROM campaign_media m
         JOIN campaigns c ON c.id = m.campaign_id
         WHERE m.source = 'ai' AND m.kind IN ('video', 'audio')
         ORDER BY m.id DESC
         LIMIT 500"
    )->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $row) {
        if ($result['built'] + $result['failed'] >= $maxAttempts) {
            break;
        }
        if (rateb_campaign_has_deliverable_access($row)) {
            continue;
        }
        $name = (string) $row['stored_name'];
        if (preg_match('/^[a-f0-9]{32}\.(mp4|webm|mp3|wav|ogg|m4a)$/', $name) !== 1) {
            continue;
        }
        $source = realpath($root . '/' . (int) $row['campaign_id'] . '/' . $name);
        if ($source === false || !str_starts_with($source, $root . DIRECTORY_SEPARATOR)) {
            continue;
        }
        $kind = (string) $row['kind'];
        $campaignId = (int) $row['campaign_id'];
        $mediaId = (int) $row['id'];
        if (rateb_preview_av_is_fresh($source, $kind, $campaignId, $mediaId)) {
            continue;
        }
        $failedMarker = rateb_preview_av_target($source, $kind, $campaignId, $mediaId) . '.failed';
        if (is_file($failedMarker) && filemtime($failedMarker) >= filemtime($source)) {
            continue;
        }
        try {
            rateb_preview_watermarked_av_file($source, $kind, $campaignId, $mediaId);
            @unlink($failedMarker);
            $result['built']++;
        } catch (Throwable) {
            @touch($failedMarker);
            $result['failed']++;
        }
    }
    return $result;
}
