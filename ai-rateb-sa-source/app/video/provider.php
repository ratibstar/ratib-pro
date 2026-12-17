<?php
declare(strict_types=1);

/**
 * Video provider interface + env loader.
 * Customer AI video is Runware-only (CustomerRunwareVideoProvider).
 * Owner lab uses RunwareVideoProvider in runware-video-adapter.php.
 */

interface RatebVideoProvider
{
    public function name(): string;

    public function configured(): bool;

    /** @return array{task_id:string} */
    public function generateFromImage(string $imageDataUri, string $prompt, int $seconds, string $ratio): array;

    /** @return array{task_id:string} */
    public function generateFromText(string $prompt, int $seconds, string $ratio): array;

    /** @return array{task_id:string} */
    public function generateFromVideo(string $videoUri, string $prompt, int $seconds, string $ratio): array;

    /** @return array{status:string,url:string,error:string} */
    public function getTaskStatus(string $taskId): array;

    public function downloadResult(string $url): string;
}

/**
 * Video/env secrets. Environment wins. Values are never logged.
 */
function rateb_video_env(string $name): string
{
    $value = trim((string) getenv($name));
    if ($value !== '') {
        return $value;
    }
    static $prepended = false;
    if (!$prepended && PHP_SAPI === 'cli') {
        $prepended = true;
        $ini = dirname(__DIR__, 2) . '/.user.ini';
        if (is_readable($ini) && preg_match('/^\s*auto_prepend_file\s*=\s*"?([^"\r\n]+?)"?\s*$/m', (string) file_get_contents($ini), $match)) {
            $prepend = trim($match[1]);
            if (is_readable($prepend)) {
                require_once $prepend;
                $value = trim((string) getenv($name));
                if ($value !== '') {
                    return $value;
                }
            }
        }
    }
    static $local = null;
    if ($local === null) {
        $local = [];
        $file = dirname(__DIR__, 2) . '/config/ai.local.php';
        if (is_file($file)) {
            $loaded = require $file;
            if (is_array($loaded)) {
                $local = $loaded;
            }
        }
    }
    $map = [
        'RATEB_VIDEO_PROVIDER' => 'video_provider',
        'RATEB_VIDEO_FREE_ONLY' => 'video_free_only',
        'RUNWARE_API_KEY' => 'runware_api_key',
        'RATEB_RUNWARE_VIDEO_MODEL' => 'runware_video_model',
        'RATEB_RUNWARE_PAID_APPROVED' => 'runware_paid_approved',
        'RATEB_VIDEO_PAID_APPROVED' => 'video_paid_approved',
    ];
    $key = $map[$name] ?? '';
    return $key === '' ? '' : trim((string) ($local[$key] ?? ''));
}

function rateb_video_free_only_mode(): bool
{
    $v = strtolower(trim((string) rateb_video_env('RATEB_VIDEO_FREE_ONLY')));
    return in_array($v, ['1', 'on', 'true', 'yes'], true);
}

function rateb_video_paid_backup_approved(string $provider): bool
{
    $provider = strtolower(trim($provider));
    if ($provider !== 'runware') {
        return false;
    }
    $global = strtolower(trim((string) rateb_video_env('RATEB_VIDEO_PAID_APPROVED')));
    if (in_array($global, ['1', 'on', 'true', 'yes'], true)) {
        return true;
    }
    $value = strtolower(trim((string) rateb_video_env('RATEB_RUNWARE_PAID_APPROVED')));
    return in_array($value, ['1', 'on', 'true', 'yes'], true);
}

function rateb_video_free_error_is_quota(string $code, string $body = ''): bool
{
    $blob = strtolower($code . ' ' . $body);
    if (in_array($code, ['http_429', '429'], true)) {
        return false;
    }
    if (in_array($code, ['rejected_credit', 'quota_exhausted', 'http_402'], true)) {
        return true;
    }
    return (bool) preg_match('/\b(credit|quota|billing|payment required|insufficient|out of credit)\b/', $blob);
}

require_once __DIR__ . '/runware-video-adapter.php';
require_once dirname(__DIR__) . '/ai/runware/cutover.php';
require_once __DIR__ . '/customer-runware-provider.php';

function rateb_video_provider(): RatebVideoProvider
{
    return new CustomerRunwareVideoProvider();
}
