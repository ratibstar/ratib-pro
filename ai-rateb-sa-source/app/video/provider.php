<?php
declare(strict_types=1);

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
 * Video secrets follow the same local file as the other AI keys.
 * FPM gets RUNWAY_API_KEY from the .user.ini auto_prepend_file; CLI/cron loads the same file here.
 * ai.local.php is the last fallback.
 * Environment wins when it is set. The value is never logged.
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
        'RUNWAY_API_KEY' => 'runway_api_key',
        'RATEB_VIDEO_PROVIDER' => 'video_provider',
        'RATEB_PRIVATE_VIDEO_URL' => 'private_video_url',
        'RATEB_PRIVATE_VIDEO_TOKEN' => 'private_video_token',
        'RATEB_VIDEO_FREE_ONLY' => 'video_free_only',
        'AGNES_API_KEY' => 'agnes_api_key',
        'RATEB_AGNES_VIDEO_MODEL' => 'agnes_video_model',
        'RATEB_AGNES_FREE_ENTITLEMENT' => 'agnes_free_entitlement',
        'MAGIC_HOUR_API_KEY' => 'magic_hour_api_key',
        'RATEB_MAGIC_HOUR_API_KEY' => 'magic_hour_api_key',
        'RATEB_MAGIC_HOUR_VIDEO_MODEL' => 'magic_hour_video_model',
        'RATEB_MAGIC_HOUR_FREE_ENTITLEMENT' => 'magic_hour_free_entitlement',
        'REPLICATE_API_TOKEN' => 'replicate_api_token',
        'REPLICATE_API_KEY' => 'replicate_api_key',
        'RATEB_REPLICATE_VIDEO_MODEL' => 'replicate_video_model',
        'RATEB_REPLICATE_FREE_ENTITLEMENT' => 'replicate_free_entitlement',
        'RUNWARE_API_KEY' => 'runware_api_key',
        'RATEB_RUNWARE_VIDEO_MODEL' => 'runware_video_model',
        'RATEB_RUNWARE_FREE_ENTITLEMENT' => 'runware_free_entitlement',
        'FAL_KEY' => 'fal_key',
        'FAL_API_KEY' => 'fal_api_key',
        'RATEB_FAL_VIDEO_MODEL' => 'fal_video_model',
        'RATEB_FAL_PAID_APPROVED' => 'fal_paid_approved',
        'RATEB_RUNWARE_PAID_APPROVED' => 'runware_paid_approved',
        'RATEB_VIDEO_PAID_APPROVED' => 'video_paid_approved',
        'ZHIPU_API_KEY' => 'zhipu_api_key',
        'BIGMODEL_API_KEY' => 'zhipu_api_key',
        'RATEB_ZHIPU_VIDEO_MODEL' => 'zhipu_video_model',
        'RATEB_ZHIPU_FREE_ENTITLEMENT' => 'zhipu_free_entitlement',
    ];
    $key = $map[$name] ?? '';
    return $key === '' ? '' : trim((string) ($local[$key] ?? ''));
}

require_once __DIR__ . '/free-quota.php';
require_once __DIR__ . '/free-adapters.php';
require_once __DIR__ . '/free-manager.php';

function rateb_video_provider(): RatebVideoProvider
{
    $choice = strtolower(trim((string) rateb_video_env('RATEB_VIDEO_PROVIDER')));
    if ($choice === 'private') {
        return new PrivateVideoProvider();
    }
    // Free-only online chain (Zhipu → Agnes → MH → fal → Runware → Replicate). Runway stays disabled here.
    if ($choice === 'free' || $choice === 'free_chain' || rateb_video_free_only_mode()) {
        return new FreeOnlineVideoManager();
    }
    return new RunwayVideoProvider();
}

final class PrivateVideoProvider implements RatebVideoProvider
{
    public function name(): string
    {
        return 'private';
    }

    public function configured(): bool
    {
        return $this->baseUrl() !== '' && $this->token() !== '';
    }

    public function generateFromImage(string $imageDataUri, string $prompt, int $seconds, string $ratio): array
    {
        return $this->create('/v1/image_to_video', [
            'prompt_image' => $imageDataUri,
            'prompt' => $prompt,
            'seconds' => $seconds,
            'ratio' => $ratio,
        ]);
    }

    public function generateFromText(string $prompt, int $seconds, string $ratio): array
    {
        return $this->create('/v1/text_to_video', [
            'prompt' => $prompt,
            'seconds' => $seconds,
            'ratio' => $ratio,
        ]);
    }

    public function generateFromVideo(string $videoUri, string $prompt, int $seconds, string $ratio): array
    {
        return $this->create('/v1/video_to_video', [
            'video_uri' => $videoUri,
            'prompt' => $prompt,
            'seconds' => $seconds,
            'ratio' => $ratio,
        ]);
    }

    public function getTaskStatus(string $taskId): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{8,80}$/', $taskId) !== 1) {
            return ['status' => 'failed', 'url' => '', 'error' => 'rejected'];
        }
        $response = $this->request('GET', '/v1/tasks/' . rawurlencode($taskId), null);
        $status = strtolower((string) ($response['status'] ?? ''));
        if (in_array($status, ['queued', 'processing', 'completed'], true)) {
            $url = (string) ($response['url'] ?? '');
            if ($status === 'completed' && !$this->urlAllowed($url)) {
                return ['status' => 'failed', 'url' => '', 'error' => 'provider'];
            }
            return ['status' => $status, 'url' => $status === 'completed' ? $url : '', 'error' => ''];
        }
        return ['status' => 'failed', 'url' => '', 'error' => 'provider'];
    }

    public function downloadResult(string $url): string
    {
        if (!$this->configured() || !$this->urlAllowed($url)) {
            throw new RuntimeException($this->configured() ? 'rejected' : 'not_configured');
        }
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->token()],
        ]);
        $body = curl_exec($handle);
        $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if (!is_string($body) || $code < 200 || $code >= 300 || !str_contains(substr($body, 0, 32), 'ftyp')) {
            throw new RuntimeException('provider');
        }
        if (strlen($body) < 1024 || strlen($body) > 80 * 1024 * 1024) {
            throw new RuntimeException('provider');
        }
        return $body;
    }

    /** @param array<string,mixed> $payload @return array{task_id:string} */
    private function create(string $path, array $payload): array
    {
        $response = $this->request('POST', $path, $payload);
        $id = (string) ($response['task_id'] ?? '');
        if ($id === '') {
            throw new RuntimeException('provider');
        }
        return ['task_id' => $id];
    }

    /** @param array<string,mixed>|null $payload @return array<string,mixed> */
    private function request(string $method, string $path, ?array $payload): array
    {
        if (!$this->configured()) {
            throw new RuntimeException('not_configured');
        }
        $handle = curl_init($this->baseUrl() . $path);
        $headers = ['Authorization: Bearer ' . $this->token()];
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_HTTPHEADER] = $headers;
            $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_UNICODE);
        }
        curl_setopt_array($handle, $options);
        $body = curl_exec($handle);
        $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if ($code === 401 || $code === 403) {
            throw new RuntimeException('auth');
        }
        if (!is_string($body) || $code < 200 || $code >= 300) {
            throw new RuntimeException('provider');
        }
        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function baseUrl(): string
    {
        $url = rtrim(trim((string) rateb_video_env('RATEB_PRIVATE_VIDEO_URL')), '/');
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if (!in_array($scheme, ['https', 'http'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }
        return $url;
    }

    private function token(): string
    {
        return trim((string) rateb_video_env('RATEB_PRIVATE_VIDEO_TOKEN'));
    }

    private function urlAllowed(string $url): bool
    {
        $base = parse_url($this->baseUrl());
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== ($base['scheme'] ?? '') || strtolower((string) ($parts['host'] ?? '')) !== strtolower((string) ($base['host'] ?? ''))) {
            return false;
        }
        $basePort = (int) ($base['port'] ?? ($base['scheme'] === 'https' ? 443 : 80));
        $port = (int) ($parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80));
        return $basePort === $port;
    }
}

final class RunwayVideoProvider implements RatebVideoProvider
{
    public function name(): string
    {
        return 'runway';
    }

    public function configured(): bool
    {
        return trim((string) rateb_video_env('RUNWAY_API_KEY')) !== '';
    }

    public function generateFromImage(string $imageDataUri, string $prompt, int $seconds, string $ratio): array
    {
        return $this->create('/v1/image_to_video', [
            'model' => 'gen4.5',
            'promptImage' => $imageDataUri,
            'promptText' => $prompt,
            'ratio' => $ratio,
            'duration' => $seconds,
        ]);
    }

    public function generateFromText(string $prompt, int $seconds, string $ratio): array
    {
        return $this->create('/v1/text_to_video', [
            'model' => 'gen4.5',
            'promptText' => $prompt,
            'ratio' => $ratio,
            'duration' => $seconds,
        ]);
    }

    public function generateFromVideo(string $videoUri, string $prompt, int $seconds, string $ratio): array
    {
        return $this->create('/v1/video_to_video', [
            'model' => 'gen4_aleph',
            'videoUri' => $videoUri,
            'promptText' => $prompt,
        ]);
    }

    public function getTaskStatus(string $taskId): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{8,80}$/', $taskId) !== 1) {
            return ['status' => 'failed', 'url' => '', 'error' => 'rejected'];
        }
        $response = $this->request('GET', '/v1/tasks/' . rawurlencode($taskId), null);
        $status = strtoupper((string) ($response['status'] ?? ''));
        if (in_array($status, ['PENDING', 'THROTTLED'], true)) {
            return ['status' => 'queued', 'url' => '', 'error' => ''];
        }
        if ($status === 'RUNNING') {
            return ['status' => 'processing', 'url' => '', 'error' => ''];
        }
        if ($status === 'SUCCEEDED') {
            $output = $response['output'] ?? [];
            $url = is_array($output) ? (string) ($output[0] ?? '') : '';
            if ($url === '' || !str_starts_with($url, 'https://')) {
                return ['status' => 'failed', 'url' => '', 'error' => 'provider'];
            }
            return ['status' => 'completed', 'url' => $url, 'error' => ''];
        }
        return ['status' => 'failed', 'url' => '', 'error' => 'provider'];
    }

    public function downloadResult(string $url): string
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (($parts['scheme'] ?? '') !== 'https' || $host === '' || filter_var($host, FILTER_VALIDATE_IP)) {
            throw new RuntimeException('rejected');
        }
        if (preg_match('/(^|\.)(runwayml\.com|runway\.com|cloudfront\.net)$/', $host) !== 1) {
            throw new RuntimeException('rejected');
        }
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($handle);
        $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if (!is_string($body) || $code < 200 || $code >= 300 || !str_contains(substr($body, 0, 32), 'ftyp')) {
            throw new RuntimeException('provider');
        }
        if (strlen($body) < 1024 || strlen($body) > 80 * 1024 * 1024) {
            throw new RuntimeException('provider');
        }
        return $body;
    }

    /** @param array<string,mixed> $payload @return array{task_id:string} */
    private function create(string $path, array $payload): array
    {
        $response = $this->request('POST', $path, $payload);
        $id = (string) ($response['id'] ?? '');
        if ($id === '') {
            throw new RuntimeException('provider');
        }
        return ['task_id' => $id];
    }

    /** @param array<string,mixed>|null $payload @return array<string,mixed> */
    private function request(string $method, string $path, ?array $payload): array
    {
        $key = trim((string) rateb_video_env('RUNWAY_API_KEY'));
        if ($key === '') {
            throw new RuntimeException('not_configured');
        }
        $handle = curl_init('https://api.dev.runwayml.com' . $path);
        $headers = [
            'Authorization: Bearer ' . $key,
            'X-Runway-Version: 2024-11-06',
        ];
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_HTTPHEADER] = $headers;
            $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_UNICODE);
        }
        curl_setopt_array($handle, $options);
        $body = curl_exec($handle);
        $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if ($code === 401 || $code === 403) {
            throw new RuntimeException('auth');
        }
        if ($code === 400 || $code === 422) {
            throw new RuntimeException($this->rejectionCode(is_string($body) ? $body : ''));
        }
        if (!is_string($body) || $code < 200 || $code >= 300) {
            throw new RuntimeException('provider');
        }
        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function rejectionCode(string $body): string
    {
        $decoded = json_decode($body, true);
        $text = '';
        if (is_array($decoded)) {
            $text = strtolower((string) ($decoded['error'] ?? ''));
            $issues = $decoded['issues'] ?? [];
            if (is_array($issues)) {
                foreach ($issues as $issue) {
                    if (is_array($issue)) {
                        $text .= ' ' . strtolower((string) ($issue['message'] ?? ''));
                    }
                }
            }
        }
        if (str_contains($text, 'credit') || str_contains($text, 'quota')) {
            return 'rejected_credit';
        }
        if (str_contains($text, 'model')) {
            return 'rejected_model';
        }
        if (str_contains($text, 'image') || str_contains($text, 'ratio') || str_contains($text, 'uri') || str_contains($text, 'size')) {
            return 'rejected_image';
        }
        return 'rejected';
    }
}
