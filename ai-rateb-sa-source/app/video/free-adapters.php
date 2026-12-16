<?php
declare(strict_types=1);

/**
 * Online free-candidate video adapters.
 * Generation methods must only be called after FREE_AVAILABLE verification.
 */

/**
 * Public site origin used when staging images for providers that cannot accept data URIs.
 */
function rateb_video_public_origin(): string
{
    $env = trim((string) getenv('RATEB_PUBLIC_BASE'));
    if ($env !== '') {
        return rtrim($env, '/');
    }
    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($host !== '' && preg_match('/^[a-z0-9.-]+$/i', $host) === 1) {
        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        return ($https ? 'https://' : 'http://') . $host;
    }
    return 'https://ai.rateb.sa';
}

/**
 * Agnes Flash reference mode only accepts https:// image URLs.
 * data:image URIs from the RATEB engine are staged under public/assets/video-refs/.
 */
function rateb_video_agnes_https_image(string $src): string
{
    $src = trim($src);
    if (str_starts_with($src, 'https://')) {
        return $src;
    }
    if (!preg_match('#^data:image/(jpeg|jpg|png|webp);base64,#i', $src, $match)) {
        throw new RuntimeException('rejected_image');
    }
    $comma = strpos($src, ',');
    if ($comma === false) {
        throw new RuntimeException('rejected_image');
    }
    $bin = base64_decode(substr($src, $comma + 1), true);
    if ($bin === false || strlen($bin) < 64 || strlen($bin) > 8_000_000) {
        throw new RuntimeException('rejected_image');
    }
    $ext = strtolower($match[1]);
    if ($ext === 'jpg') {
        $ext = 'jpeg';
    }
    if ($ext === 'jpeg') {
        $ext = 'jpg';
    }
    $dir = dirname(__DIR__, 2) . '/public/assets/video-refs';
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('storage');
    }
    // Drop staged refs older than 48h (best-effort; ignore failures).
    $cutoff = time() - 172800;
    foreach (glob($dir . '/*.{jpg,png,webp}', GLOB_BRACE) ?: [] as $old) {
        $mtime = @filemtime($old);
        if (is_int($mtime) && $mtime < $cutoff) {
            @unlink($old);
        }
    }
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    $path = $dir . '/' . $name;
    if (file_put_contents($path, $bin, LOCK_EX) === false) {
        throw new RuntimeException('storage');
    }
    @chmod($path, 0644);
    return rateb_video_public_origin() . '/public/assets/video-refs/' . $name;
}

final class AgnesVideoProvider implements RatebVideoProvider
{
    public function name(): string
    {
        return 'agnes';
    }

    public function configured(): bool
    {
        return $this->apiKey() !== '';
    }

    public function modelId(): string
    {
        // agnes-video-v2.0 retired 2026-09-25; Flash is the documented Angel $0 candidate.
        $model = trim((string) rateb_video_env('RATEB_AGNES_VIDEO_MODEL'));
        return $model !== '' ? $model : 'agnes-video-2.5-flash';
    }

    /** @return array{ok:bool,error?:string,http?:int} */
    public function probeAccount(): array
    {
        // Non-generation auth probe: invalid create payload should fail validation before billing.
        // Prefer a GET-style check; Agnes documents no balance endpoint, so auth with a safe models-less HEAD/GET on base.
        $key = $this->apiKey();
        if ($key === '') {
            return ['ok' => false, 'error' => 'not_configured'];
        }
        $handle = curl_init('https://apihub.agnes-ai.com/v1/models');
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($handle);
        $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if ($code === 401 || $code === 403) {
            return ['ok' => false, 'error' => 'auth', 'http' => $code];
        }
        // 200 OK or 404 (no public models list) still proves transport/auth path without creating video.
        if ($code === 200 || $code === 404 || $code === 405) {
            return ['ok' => true, 'http' => $code];
        }
        if (!is_string($body)) {
            return ['ok' => false, 'error' => 'provider', 'http' => $code];
        }
        // Some gateways return 400 on /models; treat non-auth failures as connectivity ok if not 401/402/403.
        if ($code === 400 || $code === 422) {
            return ['ok' => true, 'http' => $code];
        }
        if ($code === 402) {
            return ['ok' => false, 'error' => 'rejected_credit', 'http' => $code];
        }
        return ['ok' => false, 'error' => 'provider', 'http' => $code];
    }

    /**
     * Non-generation health / queue signal for Agnes Flash.
     * Uses Flash validation that official docs say runs before task creation, queueing, and billing
     * (invalid size → HTTP 400, no video task). A 503 video_queue_full / HTTP 429 on this path
     * means the edge is still rejecting capacity without creating a job.
     *
     * @return array{
     *   ok:bool,
     *   queue:string,
     *   auth_ok:bool,
     *   validation_ok:bool,
     *   http?:int,
     *   error?:string,
     *   detail?:string
     * }
     */
    public function probeHealth(): array
    {
        $auth = $this->probeAccount();
        if (!$auth['ok']) {
            return [
                'ok' => false,
                'queue' => 'unknown',
                'auth_ok' => false,
                'validation_ok' => false,
                'http' => (int) ($auth['http'] ?? 0),
                'error' => (string) ($auth['error'] ?? 'auth'),
            ];
        }

        $key = $this->apiKey();
        $payload = [
            'model' => $this->modelId(),
            'prompt' => 'rateb-health-probe-do-not-generate',
            'mode' => 'text',
            // Intentionally invalid for Flash: docs guarantee 400 before queue/billing/task create.
            'size' => '1080P',
            'seconds' => '5',
            'aspect_ratio' => '9:16',
            'n' => 1,
        ];
        $handle = curl_init('https://apihub.agnes-ai.com/v1/videos');
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $key,
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($handle);
        $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        $blob = is_string($body) ? strtolower($body) : '';

        if ($code === 401 || $code === 403) {
            return [
                'ok' => false,
                'queue' => 'unknown',
                'auth_ok' => false,
                'validation_ok' => false,
                'http' => $code,
                'error' => 'auth',
            ];
        }
        if ($code === 402) {
            return [
                'ok' => false,
                'queue' => 'unknown',
                'auth_ok' => true,
                'validation_ok' => false,
                'http' => $code,
                'error' => 'rejected_credit',
            ];
        }
        if ($code === 429 || ($code === 503 && (str_contains($blob, 'video_queue_full') || str_contains($blob, 'queue is full')))) {
            return [
                'ok' => false,
                'queue' => 'full',
                'auth_ok' => true,
                'validation_ok' => false,
                'http' => $code,
                'error' => 'http_429',
                'detail' => 'queue_or_rate_limit_without_task',
            ];
        }
        // Expected: Flash rejects non-720P before creating a task.
        if ($code === 400 || $code === 422) {
            $validationOk = str_contains($blob, '720p') || str_contains($blob, 'size must');
            return [
                'ok' => $validationOk,
                'queue' => $validationOk ? 'accepting' : 'unknown',
                'auth_ok' => true,
                'validation_ok' => $validationOk,
                'http' => $code,
                'error' => $validationOk ? '' : 'rejected',
                'detail' => is_string($body) ? mb_substr($body, 0, 180) : '',
            ];
        }
        // A 2xx here would imply an unexpected task create — treat as unsafe/unknown.
        if ($code >= 200 && $code < 300) {
            return [
                'ok' => false,
                'queue' => 'unknown',
                'auth_ok' => true,
                'validation_ok' => false,
                'http' => $code,
                'error' => 'unexpected_accept',
                'detail' => 'health probe must not create tasks',
            ];
        }
        return [
            'ok' => false,
            'queue' => 'unknown',
            'auth_ok' => true,
            'validation_ok' => false,
            'http' => $code,
            'error' => 'provider',
            'detail' => is_string($body) ? mb_substr($body, 0, 180) : '',
        ];
    }

    public function generateFromImage(string $imageDataUri, string $prompt, int $seconds, string $ratio): array
    {
        // Test-only: simulate capacity rejection without creating a provider task.
        $force = strtolower(trim((string) getenv('RATEB_VIDEO_TEST_FORCE_429')));
        if (in_array($force, ['1', 'on', 'true', 'yes', 'agnes'], true)) {
            throw new RuntimeException('http_429');
        }
        // Agnes reference mode requires fetchable HTTPS URLs (not data: URIs).
        return $this->generateFromReferences([rateb_video_agnes_https_image($imageDataUri)], $prompt, $seconds, $ratio);
    }

    /**
     * Reference-mode generation with one or more publicly reachable HTTPS image URLs.
     * Flash allows at most 5 reference images; data URIs are staged to a public HTTPS path.
     *
     * @param list<string> $httpsImageUrls
     * @return array{task_id:string}
     */
    public function generateFromReferences(array $httpsImageUrls, string $prompt, int $seconds, string $ratio): array
    {
        $seconds = max(4, min(12, $seconds));
        $images = [];
        foreach ($httpsImageUrls as $url) {
            $url = rateb_video_agnes_https_image(trim((string) $url));
            $images[] = $url;
            if (count($images) >= 5) {
                break;
            }
        }
        if ($images === []) {
            throw new RuntimeException('rejected_image');
        }
        return $this->create([
            'model' => $this->modelId(),
            'prompt' => mb_substr($prompt, 0, 1500),
            'mode' => 'reference',
            'seconds' => (string) $seconds,
            'size' => '720P',
            'aspect_ratio' => $this->aspect($ratio),
            'images' => $images,
            'n' => 1,
        ]);
    }

    public function generateFromText(string $prompt, int $seconds, string $ratio): array
    {
        $seconds = max(4, min(12, $seconds));
        return $this->create([
            'model' => $this->modelId(),
            'prompt' => mb_substr($prompt, 0, 1500),
            'mode' => 'text',
            'seconds' => (string) $seconds,
            'size' => '720P',
            'aspect_ratio' => $this->aspect($ratio),
            'n' => 1,
        ]);
    }

    public function generateFromVideo(string $videoUri, string $prompt, int $seconds, string $ratio): array
    {
        throw new RuntimeException('rejected_model');
    }

    public function getTaskStatus(string $taskId): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{6,120}$/', $taskId) !== 1) {
            return ['status' => 'failed', 'url' => '', 'error' => 'rejected'];
        }
        $url = 'https://apihub.agnes-ai.com/agnesapi?video_id=' . rawurlencode($taskId)
            . '&model_name=' . rawurlencode($this->modelId());
        $response = $this->request('GET', $url, null, true);
        $status = strtolower((string) ($response['status'] ?? ''));
        if (in_array($status, ['queued', 'pending', 'processing', 'in_progress'], true)) {
            return ['status' => $status === 'queued' || $status === 'pending' ? 'queued' : 'processing', 'url' => '', 'error' => ''];
        }
        if ($status === 'completed') {
            $out = (string) ($response['url'] ?? '');
            if ($out === '' || !str_starts_with($out, 'https://')) {
                return ['status' => 'failed', 'url' => '', 'error' => 'provider'];
            }
            return ['status' => 'completed', 'url' => $out, 'error' => ''];
        }
        return ['status' => 'failed', 'url' => '', 'error' => 'provider'];
    }

    public function downloadResult(string $url): string
    {
        return rateb_video_free_download($url, ['agnes-ai.com', 'agnes.ai']);
    }

    /** @param array<string,mixed> $payload @return array{task_id:string} */
    private function create(array $payload): array
    {
        $response = $this->request('POST', 'https://apihub.agnes-ai.com/v1/videos', $payload, false);
        $id = (string) ($response['video_id'] ?? $response['id'] ?? $response['task_id'] ?? '');
        if ($id === '') {
            throw new RuntimeException('provider');
        }
        return ['task_id' => $id];
    }

    /** @param array<string,mixed>|null $payload @return array<string,mixed> */
    private function request(string $method, string $url, ?array $payload, bool $absoluteUrl): array
    {
        $key = $this->apiKey();
        if ($key === '') {
            throw new RuntimeException('not_configured');
        }
        $handle = curl_init($absoluteUrl ? $url : $url);
        $headers = ['Authorization: Bearer ' . $key];
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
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
        if ($code === 402 || $code === 429) {
            throw new RuntimeException($code === 429 ? 'http_429' : 'rejected_credit');
        }
        if ($code === 400 || $code === 422) {
            $blob = is_string($body) ? strtolower($body) : '';
            if (rateb_video_free_error_is_quota('rejected', $blob)) {
                throw new RuntimeException('rejected_credit');
            }
            throw new RuntimeException(str_contains($blob, 'image') ? 'rejected_image' : 'rejected');
        }
        if ($code === 503) {
            $blob = is_string($body) ? strtolower($body) : '';
            // Official Agnes capacity signal — not a RATEB billing failure.
            if (str_contains($blob, 'video_queue_full') || str_contains($blob, 'queue is full')) {
                throw new RuntimeException('http_429');
            }
        }
        if (!is_string($body) || $code < 200 || $code >= 300) {
            throw new RuntimeException('provider');
        }
        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function apiKey(): string
    {
        return trim((string) rateb_video_env('AGNES_API_KEY'));
    }

    private function aspect(string $ratio): string
    {
        $ratio = trim($ratio);
        return match ($ratio) {
            '9:16', '720:1280' => '9:16',
            '1:1', '720:720' => '1:1',
            default => '16:9',
        };
    }
}

final class ReplicateVideoProvider implements RatebVideoProvider
{
    public function name(): string
    {
        return 'replicate';
    }

    public function configured(): bool
    {
        return $this->apiToken() !== '';
    }

    public function modelId(): string
    {
        $model = trim((string) rateb_video_env('RATEB_REPLICATE_VIDEO_MODEL'));
        return $model !== '' ? $model : 'minimax/video-01';
    }

    /** @return array{ok:bool,error?:string,http?:int,username?:string} */
    public function probeAccount(): array
    {
        $token = $this->apiToken();
        if ($token === '') {
            return ['ok' => false, 'error' => 'not_configured'];
        }
        $handle = curl_init('https://api.replicate.com/v1/account');
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($handle);
        $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if ($code === 401 || $code === 403) {
            return ['ok' => false, 'error' => 'auth', 'http' => $code];
        }
        if (!is_string($body) || $code < 200 || $code >= 300) {
            return ['ok' => false, 'error' => 'provider', 'http' => $code];
        }
        $decoded = json_decode($body, true);
        return [
            'ok' => true,
            'http' => $code,
            'username' => is_array($decoded) ? (string) ($decoded['username'] ?? '') : '',
        ];
    }

    public function generateFromImage(string $imageDataUri, string $prompt, int $seconds, string $ratio): array
    {
        // minimax/video-01 produces ~6s clips; Free plan allows 5 — request default model behavior.
        $input = [
            'prompt' => mb_substr($prompt, 0, 1500),
        ];
        if (str_starts_with($imageDataUri, 'data:image/') || str_starts_with($imageDataUri, 'https://')) {
            $input['first_frame_image'] = $imageDataUri;
        } else {
            throw new RuntimeException('rejected_image');
        }
        return $this->create($input);
    }

    public function generateFromText(string $prompt, int $seconds, string $ratio): array
    {
        return $this->create(['prompt' => mb_substr($prompt, 0, 1500)]);
    }

    public function generateFromVideo(string $videoUri, string $prompt, int $seconds, string $ratio): array
    {
        throw new RuntimeException('rejected_model');
    }

    public function getTaskStatus(string $taskId): array
    {
        if (preg_match('/^[A-Za-z0-9_\/.-]{6,200}$/', $taskId) !== 1) {
            return ['status' => 'failed', 'url' => '', 'error' => 'rejected'];
        }
        $response = $this->request('GET', 'https://api.replicate.com/v1/predictions/' . rawurlencode($taskId), null);
        $status = strtolower((string) ($response['status'] ?? ''));
        if (in_array($status, ['starting', 'processing'], true)) {
            return ['status' => $status === 'starting' ? 'queued' : 'processing', 'url' => '', 'error' => ''];
        }
        if ($status === 'succeeded') {
            $output = $response['output'] ?? null;
            $url = '';
            if (is_string($output) && str_starts_with($output, 'https://')) {
                $url = $output;
            } elseif (is_array($output)) {
                $first = $output[0] ?? '';
                $url = is_string($first) ? $first : '';
            }
            if ($url === '' || !str_starts_with($url, 'https://')) {
                return ['status' => 'failed', 'url' => '', 'error' => 'provider'];
            }
            return ['status' => 'completed', 'url' => $url, 'error' => ''];
        }
        $err = strtolower((string) json_encode($response['error'] ?? ''));
        if (rateb_video_free_error_is_quota('provider', $err)) {
            return ['status' => 'failed', 'url' => '', 'error' => 'rejected_credit'];
        }
        return ['status' => 'failed', 'url' => '', 'error' => 'provider'];
    }

    public function downloadResult(string $url): string
    {
        return rateb_video_free_download($url, ['replicate.delivery', 'replicate.com', 'replicate.media']);
    }

    /** @param array<string,mixed> $input @return array{task_id:string} */
    private function create(array $input): array
    {
        $response = $this->request('POST', 'https://api.replicate.com/v1/models/' . $this->modelId() . '/predictions', [
            'input' => $input,
        ]);
        // Prefer versions API shape if model path create fails — handled by caller errors.
        $id = (string) ($response['id'] ?? '');
        if ($id === '') {
            throw new RuntimeException('provider');
        }
        return ['task_id' => $id];
    }

    /** @param array<string,mixed>|null $payload @return array<string,mixed> */
    private function request(string $method, string $url, ?array $payload): array
    {
        $token = $this->apiToken();
        if ($token === '') {
            throw new RuntimeException('not_configured');
        }
        $handle = curl_init($url);
        $headers = [
            'Authorization: Bearer ' . $token,
            'Prefer: wait=0',
        ];
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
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
        if ($code === 402 || $code === 429) {
            throw new RuntimeException($code === 429 ? 'http_429' : 'rejected_credit');
        }
        if (!is_string($body) || $code < 200 || $code >= 300) {
            $blob = is_string($body) ? strtolower($body) : '';
            if (rateb_video_free_error_is_quota('provider', $blob)) {
                throw new RuntimeException('rejected_credit');
            }
            throw new RuntimeException('provider');
        }
        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function apiToken(): string
    {
        $token = trim((string) rateb_video_env('REPLICATE_API_TOKEN'));
        if ($token !== '') {
            return $token;
        }
        return trim((string) rateb_video_env('REPLICATE_API_KEY'));
    }
}

/** Minimum usable Runware balance (USD) before a paid owner-proof dispatch. */
const RATEB_RUNWARE_PAID_MIN_BALANCE_USD = 5.0;

/** Hard acceptance ceiling (USD) for one controlled paid owner-proof render. */
const RATEB_RUNWARE_PAID_MAX_COST_USD = 0.50;

/**
 * Owner-only paid Runware dispatch requires paid approval AND one-shot inflight permit.
 * Paid approval alone must never authorize free-chain / customer generation.
 */
function rateb_video_runware_paid_dispatch_allowed(): bool
{
    if (!function_exists('rateb_video_paid_backup_approved') || !rateb_video_paid_backup_approved('runware')) {
        return false;
    }
    return function_exists('rateb_video_owner_runware_paid_inflight')
        && rateb_video_owner_runware_paid_inflight();
}

function rateb_video_runware_balance_meets_floor(float $balance): bool
{
    return $balance >= RATEB_RUNWARE_PAID_MIN_BALANCE_USD;
}

/**
 * @return array{ok:bool,code:string,cost?:float}
 */
function rateb_video_runware_evaluate_reported_cost(mixed $cost): array
{
    if (!is_numeric($cost)) {
        return ['ok' => false, 'code' => 'missing_cost'];
    }
    $value = round((float) $cost, 6);
    if ($value < 0) {
        return ['ok' => false, 'code' => 'missing_cost'];
    }
    if ($value > RATEB_RUNWARE_PAID_MAX_COST_USD) {
        return ['ok' => false, 'code' => 'cost_ceiling', 'cost' => $value];
    }
    return ['ok' => true, 'code' => '', 'cost' => $value];
}

/**
 * Free / non-inflight paths must reject any positive provider cost.
 * Paid owner-inflight paths use rateb_video_runware_evaluate_reported_cost() instead.
 */
function rateb_video_runware_free_path_rejects_billable(mixed $cost): bool
{
    return is_numeric($cost) && (float) $cost > 0;
}

final class RunwareVideoProvider implements RatebVideoProvider
{
    /** @var array<string,float> */
    private static array $observedCosts = [];

    public function name(): string
    {
        return 'runware';
    }

    public function configured(): bool
    {
        return $this->apiKey() !== '';
    }

    public function modelId(): string
    {
        $model = trim((string) rateb_video_env('RATEB_RUNWARE_VIDEO_MODEL'));
        return $model !== '' ? $model : 'pixverse:1@7';
    }

    /** @return array{ok:bool,error?:string,http?:int,balance?:float} */
    public function probeAccount(): array
    {
        $key = $this->apiKey();
        if ($key === '') {
            return ['ok' => false, 'error' => 'not_configured'];
        }
        $payload = json_encode([[
            'taskType' => 'accountManagement',
            'taskUUID' => $this->uuid(),
            'operation' => 'getDetails',
        ]], JSON_UNESCAPED_UNICODE);
        $handle = curl_init('https://api.runware.ai/v1');
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $key,
            ],
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($handle);
        $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if ($code === 401 || $code === 403) {
            return ['ok' => false, 'error' => 'auth', 'http' => $code];
        }
        if (!is_string($body) || $code < 200 || $code >= 300) {
            return ['ok' => false, 'error' => 'provider', 'http' => $code];
        }
        $decoded = json_decode($body, true);
        $row = is_array($decoded['data'][0] ?? null) ? $decoded['data'][0] : null;
        if (!is_array($row) || !isset($row['balance'])) {
            return ['ok' => false, 'error' => 'missing_balance', 'http' => $code];
        }
        return ['ok' => true, 'http' => $code, 'balance' => (float) $row['balance']];
    }

    public function generateFromImage(string $imageDataUri, string $prompt, int $seconds, string $ratio): array
    {
        $paidDispatch = rateb_video_runware_paid_dispatch_allowed();
        $paidApproved = function_exists('rateb_video_paid_backup_approved')
            && rateb_video_paid_backup_approved('runware');
        // Paid flag without owner inflight must never POST a billable job (blocks free-chain).
        if ($paidApproved && !$paidDispatch) {
            throw new RuntimeException('rejected_credit');
        }
        if ($paidDispatch) {
            $probe = $this->probeAccount();
            if (empty($probe['ok'])) {
                throw new RuntimeException((string) ($probe['error'] ?? 'provider'));
            }
            if (!rateb_video_runware_balance_meets_floor((float) ($probe['balance'] ?? 0))) {
                throw new RuntimeException('insufficient_balance');
            }
        }

        $seconds = max(5, min(10, $seconds > 0 ? $seconds : 5));
        return $this->videoInferenceSubmit($imageDataUri, $prompt, $seconds, $this->uuid(), $paidDispatch);
    }

    /**
     * Owner lab async submit: durable client taskUUID (immutable for the attempt).
     * Uses the same videoInference + getResponse async path already documented in this adapter.
     * Does not invent deliveryMethod parameters beyond project-known fields.
     *
     * @return array{task_id:string,cost?:float,duplicate_uuid?:bool}
     */
    public function generateFromImageWithDurableUuid(string $imageDataUri, string $prompt, int $seconds, string $taskUUID): array
    {
        $paidDispatch = rateb_video_runware_paid_dispatch_allowed();
        $paidApproved = function_exists('rateb_video_paid_backup_approved')
            && rateb_video_paid_backup_approved('runware');
        if ($paidApproved && !$paidDispatch) {
            throw new RuntimeException('rejected_credit');
        }
        if ($paidDispatch) {
            $probe = $this->probeAccount();
            if (empty($probe['ok'])) {
                throw new RuntimeException((string) ($probe['error'] ?? 'provider'));
            }
            if (!rateb_video_runware_balance_meets_floor((float) ($probe['balance'] ?? 0))) {
                throw new RuntimeException('insufficient_balance');
            }
        }
        $taskUUID = trim($taskUUID);
        if ($taskUUID === '' || preg_match('/^[0-9a-fA-F-]{36}$/', $taskUUID) !== 1) {
            throw new RuntimeException('task_uuid_required');
        }
        $seconds = max(5, min(10, $seconds > 0 ? $seconds : 5));
        return $this->videoInferenceSubmit($imageDataUri, $prompt, $seconds, $taskUUID, $paidDispatch);
    }

    /**
     * @return array{task_id:string,cost?:float,duplicate_uuid?:bool}
     */
    private function videoInferenceSubmit(
        string $imageDataUri,
        string $prompt,
        int $seconds,
        string $taskUUID,
        bool $paidDispatch
    ): array {
        $payload = [[
            'taskType' => 'videoInference',
            'taskUUID' => $taskUUID,
            'model' => $this->modelId(),
            'positivePrompt' => mb_substr($prompt, 0, 1500),
            'duration' => $seconds,
            'resolution' => '720p',
            'includeCost' => true,
            'inputs' => [
                'frameImages' => [
                    ['image' => $imageDataUri, 'frame' => 'first'],
                ],
            ],
        ]];
        try {
            $response = $this->request($payload);
        } catch (RuntimeException $e) {
            $msg = $e->getMessage();
            if ($msg === 'duplicate_uuid') {
                return ['task_id' => $taskUUID, 'duplicate_uuid' => true];
            }
            throw $e;
        }
        $row = is_array($response['data'][0] ?? null) ? $response['data'][0] : null;
        if (!is_array($row)) {
            // Some providers echo errors in errors[] for UUID conflicts.
            $errBlob = strtolower((string) json_encode($response['errors'] ?? $response['error'] ?? ''));
            if (str_contains($errBlob, 'uuid') && (str_contains($errBlob, 'exist') || str_contains($errBlob, 'duplicate') || str_contains($errBlob, 'conflict'))) {
                return ['task_id' => $taskUUID, 'duplicate_uuid' => true];
            }
            throw new RuntimeException('provider');
        }
        $costRaw = $row['cost'] ?? null;
        if ($paidDispatch) {
            $costCheck = rateb_video_runware_evaluate_reported_cost($costRaw);
            if (empty($costCheck['ok'])) {
                throw new RuntimeException((string) ($costCheck['code'] ?? 'missing_cost'));
            }
            $cost = (float) $costCheck['cost'];
        } else {
            // Free path: never accept a billable Runware video.
            if (rateb_video_runware_free_path_rejects_billable($costRaw)) {
                throw new RuntimeException('rejected_credit');
            }
            $cost = is_numeric($costRaw) ? (float) $costRaw : null;
        }
        $videoUrl = (string) ($row['videoURL'] ?? $row['videoUrl'] ?? '');
        if ($videoUrl !== '' && str_starts_with($videoUrl, 'https://')) {
            $taskId = 'done:' . rawurlencode($videoUrl);
            if ($cost !== null) {
                self::$observedCosts[$taskId] = $cost;
                self::$observedCosts[$taskUUID] = $cost;
            }
            $out = ['task_id' => $taskId];
            if ($cost !== null) {
                $out['cost'] = $cost;
            }
            return $out;
        }
        if ($cost !== null) {
            self::$observedCosts[$taskUUID] = $cost;
        }
        $out = ['task_id' => $taskUUID];
        if ($cost !== null) {
            $out['cost'] = $cost;
        }
        return $out;
    }

    public function generateFromText(string $prompt, int $seconds, string $ratio): array
    {
        throw new RuntimeException('rejected_model');
    }

    public function generateFromVideo(string $videoUri, string $prompt, int $seconds, string $ratio): array
    {
        throw new RuntimeException('rejected_model');
    }

    public function getTaskStatus(string $taskId): array
    {
        $paidDispatch = rateb_video_runware_paid_dispatch_allowed();
        if (str_starts_with($taskId, 'done:')) {
            $url = rawurldecode(substr($taskId, 5));
            if (!str_starts_with($url, 'https://')) {
                return ['status' => 'failed', 'url' => '', 'error' => 'provider'];
            }
            $cost = self::$observedCosts[$taskId] ?? null;
            $out = ['status' => 'completed', 'url' => $url, 'error' => ''];
            if ($cost !== null) {
                $out['cost'] = $cost;
            }
            return $out;
        }
        if (preg_match('/^[A-Za-z0-9-]{8,80}$/', $taskId) !== 1) {
            return ['status' => 'failed', 'url' => '', 'error' => 'rejected'];
        }
        $payload = [[
            'taskType' => 'getResponse',
            'taskUUID' => $taskId,
        ]];
        try {
            $response = $this->request($payload);
        } catch (RuntimeException $e) {
            return ['status' => 'failed', 'url' => '', 'error' => $e->getMessage()];
        }
        $row = is_array($response['data'][0] ?? null) ? $response['data'][0] : null;
        if (!is_array($row)) {
            return ['status' => 'processing', 'url' => '', 'error' => ''];
        }
        $status = strtolower((string) ($row['status'] ?? ''));
        $videoUrl = (string) ($row['videoURL'] ?? $row['videoUrl'] ?? '');
        if ($videoUrl !== '' && str_starts_with($videoUrl, 'https://')) {
            $costRaw = $row['cost'] ?? (self::$observedCosts[$taskId] ?? null);
            if ($paidDispatch) {
                $costCheck = rateb_video_runware_evaluate_reported_cost($costRaw);
                if (empty($costCheck['ok'])) {
                    return [
                        'status' => 'failed',
                        'url' => '',
                        'error' => (string) ($costCheck['code'] ?? 'missing_cost'),
                        'cost' => isset($costCheck['cost']) ? (float) $costCheck['cost'] : null,
                    ];
                }
                $cost = (float) $costCheck['cost'];
                self::$observedCosts[$taskId] = $cost;
                return ['status' => 'completed', 'url' => $videoUrl, 'error' => '', 'cost' => $cost];
            }
            if (rateb_video_runware_free_path_rejects_billable($costRaw)) {
                return ['status' => 'failed', 'url' => '', 'error' => 'rejected_credit'];
            }
            if (is_numeric($costRaw)) {
                self::$observedCosts[$taskId] = (float) $costRaw;
            }
            $out = ['status' => 'completed', 'url' => $videoUrl, 'error' => ''];
            if (is_numeric($costRaw)) {
                $out['cost'] = (float) $costRaw;
            }
            return $out;
        }
        if (in_array($status, ['error', 'failed'], true)) {
            return ['status' => 'failed', 'url' => '', 'error' => 'provider'];
        }
        return ['status' => 'processing', 'url' => '', 'error' => ''];
    }

    public function downloadResult(string $url): string
    {
        return rateb_video_free_download($url, ['runware.ai']);
    }

    /** @param list<array<string,mixed>> $payload @return array<string,mixed> */
    private function request(array $payload): array
    {
        $key = $this->apiKey();
        if ($key === '') {
            throw new RuntimeException('not_configured');
        }
        $handle = curl_init('https://api.runware.ai/v1');
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $key,
            ],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_TIMEOUT => 120,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($handle);
        $errno = curl_errno($handle);
        $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if ($errno === 28) {
            throw new RuntimeException('timeout');
        }
        if ($errno !== 0) {
            throw new RuntimeException('connection_lost');
        }
        if ($code === 401 || $code === 403) {
            throw new RuntimeException('auth');
        }
        if ($code === 402 || $code === 429) {
            throw new RuntimeException($code === 429 ? 'http_429' : 'rejected_credit');
        }
        if (!is_string($body) || $code < 200 || $code >= 300) {
            $blob = is_string($body) ? strtolower($body) : '';
            if (str_contains($blob, 'uuid') && (str_contains($blob, 'exist') || str_contains($blob, 'duplicate') || str_contains($blob, 'conflict'))) {
                throw new RuntimeException('duplicate_uuid');
            }
            if (rateb_video_free_error_is_quota('provider', $blob)) {
                throw new RuntimeException('rejected_credit');
            }
            throw new RuntimeException('provider');
        }
        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function apiKey(): string
    {
        return trim((string) rateb_video_env('RUNWARE_API_KEY'));
    }

    private function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}

/**
 * fal.ai MiniMax H3 Turbo image-to-video (paid backup).
 * Requires FAL_KEY + RATEB_FAL_PAID_APPROVED. Never auto-tops-up.
 */
final class FalVideoProvider implements RatebVideoProvider
{
    public function name(): string
    {
        return 'fal';
    }

    public function configured(): bool
    {
        return $this->apiKey() !== '';
    }

    public function modelId(): string
    {
        $model = trim((string) rateb_video_env('RATEB_FAL_VIDEO_MODEL'));
        return $model !== '' ? $model : 'fal-ai/minimax/video-01-live/image-to-video';
    }

    /** @return array{ok:bool,balance?:float,error?:string,http?:int} */
    public function probeAccount(): array
    {
        $key = $this->apiKey();
        if ($key === '') {
            return ['ok' => false, 'error' => 'not_configured'];
        }
        // Non-create auth probe: user endpoint (no generation).
        $ch = curl_init('https://api.fal.ai/v1/models?limit=1');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Key ' . $key, 'Accept: application/json'],
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($http === 401 || $http === 403) {
            return ['ok' => false, 'error' => 'auth', 'http' => $http];
        }
        if ($http === 429 || $http === 503) {
            return ['ok' => false, 'error' => 'http_' . $http, 'http' => $http];
        }
        // Balance is not always exposed; treat 2xx/404 as credential-ok without inventing funds.
        $ok = $http >= 200 && $http < 500 && $http !== 401 && $http !== 403;
        return ['ok' => $ok, 'balance' => null, 'http' => $http, 'error' => $ok ? '' : 'provider'];
    }

    public function generateFromImage(string $imageDataUri, string $prompt, int $seconds, string $ratio): array
    {
        if (!$this->configured()) {
            throw new RuntimeException('not_configured');
        }
        if (!rateb_video_paid_backup_approved('fal')) {
            throw new RuntimeException('rejected_credit');
        }
        $seconds = max(5, min(10, $seconds));
        $imageUrl = rateb_video_agnes_https_image($imageDataUri);
        $payload = json_encode([
            'prompt' => mb_substr($prompt, 0, 1500),
            'image_url' => $imageUrl,
            'duration' => $seconds <= 5 ? 5 : 10,
            'prompt_optimizer' => true,
        ], JSON_UNESCAPED_UNICODE);
        if ($payload === false) {
            throw new RuntimeException('invalid');
        }
        $model = $this->modelId();
        $ch = curl_init('https://queue.fal.run/' . ltrim($model, '/'));
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Key ' . $this->apiKey(),
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($http === 429) {
            throw new RuntimeException('http_429');
        }
        if ($http === 503) {
            throw new RuntimeException('provider_busy');
        }
        if ($http === 401 || $http === 403) {
            throw new RuntimeException('auth');
        }
        if ($http === 402) {
            throw new RuntimeException('rejected_credit');
        }
        $decoded = is_string($body) ? json_decode($body, true) : null;
        $requestId = is_array($decoded) ? (string) ($decoded['request_id'] ?? $decoded['requestId'] ?? '') : '';
        if ($requestId === '' || $http < 200 || $http >= 300) {
            throw new RuntimeException('provider');
        }
        return ['task_id' => $requestId];
    }

    public function generateFromText(string $prompt, int $seconds, string $ratio): array
    {
        throw new RuntimeException('rejected_model');
    }

    public function generateFromVideo(string $videoUri, string $prompt, int $seconds, string $ratio): array
    {
        throw new RuntimeException('rejected_model');
    }

    /** @return array{status:string,url:string,error:string} */
    public function getTaskStatus(string $taskId): array
    {
        $model = $this->modelId();
        $ch = curl_init('https://queue.fal.run/' . ltrim($model, '/') . '/requests/' . rawurlencode($taskId) . '/status');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Key ' . $this->apiKey(), 'Accept: application/json'],
            CURLOPT_TIMEOUT => 30,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($http === 429) {
            return ['status' => 'failed', 'url' => '', 'error' => 'http_429'];
        }
        $decoded = is_string($body) ? json_decode($body, true) : null;
        $status = strtolower((string) (is_array($decoded) ? ($decoded['status'] ?? '') : ''));
        if (in_array($status, ['in_queue', 'in_progress', 'processing'], true)) {
            return ['status' => 'processing', 'url' => '', 'error' => ''];
        }
        if ($status === 'completed' || $status === 'ok') {
            $res = curl_init('https://queue.fal.run/' . ltrim($model, '/') . '/requests/' . rawurlencode($taskId));
            curl_setopt_array($res, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['Authorization: Key ' . $this->apiKey(), 'Accept: application/json'],
                CURLOPT_TIMEOUT => 45,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            ]);
            $resBody = curl_exec($res);
            curl_close($res);
            $out = is_string($resBody) ? json_decode($resBody, true) : null;
            $url = '';
            if (is_array($out)) {
                $url = (string) ($out['video']['url'] ?? $out['video_url'] ?? '');
                if ($url === '' && isset($out['video']) && is_string($out['video'])) {
                    $url = $out['video'];
                }
            }
            if ($url === '') {
                return ['status' => 'failed', 'url' => '', 'error' => 'provider'];
            }
            return ['status' => 'completed', 'url' => $url, 'error' => ''];
        }
        return ['status' => 'failed', 'url' => '', 'error' => 'provider'];
    }

    public function downloadResult(string $url): string
    {
        return rateb_video_free_download($url, ['fal.media', 'fal.ai', 'amazonaws.com', 'cloudfront.net']);
    }

    private function apiKey(): string
    {
        $key = trim((string) rateb_video_env('FAL_KEY'));
        if ($key === '') {
            $key = trim((string) rateb_video_env('FAL_API_KEY'));
        }
        return $key;
    }
}

/**
 * Magic Hour LTX image-to-video — free-tier promotional credits (company account).
 * Uses upload-urls + image-to-video; never enables auto-reload spend.
 */
final class MagicHourVideoProvider implements RatebVideoProvider
{
    public function name(): string
    {
        return 'magic_hour';
    }

    public function configured(): bool
    {
        return $this->apiKey() !== '';
    }

    public function modelId(): string
    {
        $model = trim((string) rateb_video_env('RATEB_MAGIC_HOUR_VIDEO_MODEL'));
        return $model !== '' ? $model : 'ltx-2.5';
    }

    /**
     * @return array{ok:bool,error?:string,http?:int,credits?:int,tier?:string,auto_reload?:string}
     */
    public function probeAccount(): array
    {
        $key = $this->apiKey();
        if ($key === '') {
            return ['ok' => false, 'error' => 'not_configured'];
        }
        $res = $this->request('GET', 'https://api.magichour.ai/v1/account', null);
        if (($res['_http'] ?? 0) === 401 || ($res['_http'] ?? 0) === 403) {
            return ['ok' => false, 'error' => 'auth', 'http' => (int) $res['_http']];
        }
        if (($res['_http'] ?? 0) < 200 || ($res['_http'] ?? 0) >= 300) {
            return ['ok' => false, 'error' => 'provider', 'http' => (int) ($res['_http'] ?? 0)];
        }
        $auto = $res['auto_reload']['status'] ?? ($res['auto_reload'] ?? 'unknown');
        if (is_array($auto)) {
            $auto = (string) ($auto['status'] ?? 'unknown');
        }
        return [
            'ok' => true,
            'http' => (int) $res['_http'],
            'credits' => (int) ($res['credits'] ?? 0),
            'tier' => (string) ($res['tier'] ?? ''),
            'auto_reload' => (string) $auto,
        ];
    }

    public function generateFromImage(string $imageDataUri, string $prompt, int $seconds, string $ratio): array
    {
        if (!$this->configured()) {
            throw new RuntimeException('not_configured');
        }
        $acct = $this->probeAccount();
        if (!$acct['ok']) {
            throw new RuntimeException((string) ($acct['error'] ?? 'auth'));
        }
        $tier = strtolower(trim((string) ($acct['tier'] ?? '')));
        $auto = strtolower(trim((string) ($acct['auto_reload'] ?? '')));
        // Guard paid spend: only free tier with auto-reload off.
        if ($tier !== '' && $tier !== 'free') {
            throw new RuntimeException('rejected_credit');
        }
        if ($auto !== '' && !in_array($auto, ['disabled', 'off', 'false', '0', 'none'], true)) {
            throw new RuntimeException('rejected_credit');
        }
        $seconds = 5; // free LTX path locked to 5s / 480p
        [$bytes, $ext, $mime] = $this->decodeImage($imageDataUri);
        $credits = (int) ($acct['credits'] ?? 0);
        $estimate = $this->estimateCredits($seconds);
        if ($credits <= 0 || ($estimate > 0 && $credits < $estimate)) {
            throw new RuntimeException('rejected_credit');
        }

        $upload = $this->request('POST', 'https://api.magichour.ai/v1/files/upload-urls', [
            'items' => [['type' => 'image', 'extension' => $ext]],
        ]);
        $uploadUrl = (string) ($upload['items'][0]['upload_url'] ?? '');
        $filePath = (string) ($upload['items'][0]['file_path'] ?? '');
        if ($uploadUrl === '' || $filePath === '') {
            throw new RuntimeException('provider');
        }
        $this->putBytes($uploadUrl, $bytes, $mime);

        $create = $this->request('POST', 'https://api.magichour.ai/v1/image-to-video', [
            'name' => 'RATEB AI free ' . gmdate('YmdHis'),
            'end_seconds' => $seconds,
            'model' => $this->modelId(),
            'resolution' => '480p',
            'audio' => false,
            'style' => [
                'prompt' => mb_substr($prompt, 0, 1500),
            ],
            'assets' => [
                'image_file_path' => $filePath,
            ],
        ]);
        $id = (string) ($create['id'] ?? '');
        if ($id === '') {
            $code = strtolower((string) ($create['code'] ?? ''));
            if (in_array($code, ['insufficient_credits', 'subscription_required', 'plan_upgrade_required'], true)
                || (int) ($create['_http'] ?? 0) === 402) {
                throw new RuntimeException('rejected_credit');
            }
            if ((int) ($create['_http'] ?? 0) === 429) {
                throw new RuntimeException('http_429');
            }
            throw new RuntimeException('provider');
        }
        return ['task_id' => $id];
    }

    public function generateFromText(string $prompt, int $seconds, string $ratio): array
    {
        throw new RuntimeException('rejected_model');
    }

    public function generateFromVideo(string $videoUri, string $prompt, int $seconds, string $ratio): array
    {
        throw new RuntimeException('rejected_model');
    }

    public function getTaskStatus(string $taskId): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{6,120}$/', $taskId) !== 1) {
            return ['status' => 'failed', 'url' => '', 'error' => 'rejected'];
        }
        try {
            $res = $this->request('GET', 'https://api.magichour.ai/v1/video-projects/' . rawurlencode($taskId), null);
        } catch (RuntimeException $e) {
            $code = $e->getMessage();
            return ['status' => 'failed', 'url' => '', 'error' => $code === 'http_429' ? 'http_429' : 'provider'];
        }
        $status = strtolower((string) ($res['status'] ?? ''));
        if (in_array($status, ['queued', 'pending', 'rendering', 'processing', 'draft'], true)) {
            return ['status' => in_array($status, ['queued', 'pending', 'draft'], true) ? 'queued' : 'processing', 'url' => '', 'error' => ''];
        }
        if ($status === 'complete' || $status === 'completed') {
            $downloads = $res['downloads'] ?? [];
            $url = is_array($downloads) && isset($downloads[0]['url']) ? (string) $downloads[0]['url'] : '';
            if ($url === '' || !str_starts_with($url, 'https://')) {
                return ['status' => 'failed', 'url' => '', 'error' => 'provider'];
            }
            return ['status' => 'completed', 'url' => $url, 'error' => ''];
        }
        if (in_array($status, ['error', 'failed', 'canceled', 'cancelled'], true)) {
            return ['status' => 'failed', 'url' => '', 'error' => 'provider'];
        }
        return ['status' => 'processing', 'url' => '', 'error' => ''];
    }

    public function downloadResult(string $url): string
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (($parts['scheme'] ?? '') !== 'https' || $host === '') {
            throw new RuntimeException('rejected');
        }
        $allowed = ['magichour.ai', 'magic-hour.ai', 'amazonaws.com', 'cloudfront.net'];
        $okHost = false;
        foreach ($allowed as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                $okHost = true;
                break;
            }
        }
        if (!$okHost) {
            throw new RuntimeException('rejected');
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (!is_string($body) || $code < 200 || $code >= 300 || !str_contains(substr($body, 0, 32), 'ftyp')) {
            throw new RuntimeException('provider');
        }
        if (strlen($body) < 1024 || strlen($body) > 80 * 1024 * 1024) {
            throw new RuntimeException('provider');
        }
        return $body;
    }

    private function estimateCredits(int $seconds): int
    {
        $url = 'https://api.magichour.ai/v1/estimate/video?tool=image-to-video'
            . '&end_seconds=' . rawurlencode((string) $seconds)
            . '&model=' . rawurlencode($this->modelId())
            . '&resolution=480p&audio=false';
        try {
            $res = $this->request('GET', $url, null);
            return max(0, (int) ($res['estimated_credits'] ?? 0));
        } catch (RuntimeException) {
            return 0;
        }
    }

    /** @return array{0:string,1:string,2:string} bytes, extension, mime */
    private function decodeImage(string $src): array
    {
        $src = trim($src);
        if (preg_match('#^data:image/(jpeg|jpg|png|webp);base64,#i', $src, $match) === 1) {
            $comma = strpos($src, ',');
            if ($comma === false) {
                throw new RuntimeException('rejected_image');
            }
            $bin = base64_decode(substr($src, $comma + 1), true);
            if ($bin === false || strlen($bin) < 64 || strlen($bin) > 8_000_000) {
                throw new RuntimeException('rejected_image');
            }
            $ext = strtolower($match[1]);
            if ($ext === 'jpeg') {
                $ext = 'jpg';
            }
            $mime = 'image/' . ($ext === 'jpg' ? 'jpeg' : $ext);
            return [$bin, $ext === 'jpg' ? 'jpg' : $ext, $mime];
        }
        if (str_starts_with($src, 'https://')) {
            $ch = curl_init($src);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 45,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            ]);
            $bin = curl_exec($ch);
            $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $ctype = strtolower((string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
            curl_close($ch);
            if (!is_string($bin) || $http < 200 || $http >= 300 || strlen($bin) < 64) {
                throw new RuntimeException('rejected_image');
            }
            $ext = str_contains($ctype, 'png') ? 'png' : (str_contains($ctype, 'webp') ? 'webp' : 'jpg');
            $mime = str_contains($ctype, 'image/') ? explode(';', $ctype)[0] : ('image/' . ($ext === 'jpg' ? 'jpeg' : $ext));
            return [$bin, $ext, $mime];
        }
        throw new RuntimeException('rejected_image');
    }

    private function putBytes(string $url, string $bytes, string $mime): void
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: ' . $mime],
            CURLOPT_POSTFIELDS => $bytes,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($http < 200 || $http >= 300) {
            throw new RuntimeException('provider');
        }
    }

    /** @param array<string,mixed>|null $payload @return array<string,mixed> */
    private function request(string $method, string $url, ?array $payload): array
    {
        $key = $this->apiKey();
        if ($key === '') {
            throw new RuntimeException('not_configured');
        }
        $headers = [
            'Authorization: Bearer ' . $key,
            'Accept: application/json',
        ];
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ];
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_HTTPHEADER] = $headers;
            $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_UNICODE);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($http === 401 || $http === 403) {
            throw new RuntimeException('auth');
        }
        if ($http === 429) {
            throw new RuntimeException('http_429');
        }
        if ($http === 402) {
            throw new RuntimeException('rejected_credit');
        }
        $decoded = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($decoded)) {
            $decoded = [];
        }
        $decoded['_http'] = $http;
        if ($http < 200 || $http >= 300) {
            $code = strtolower((string) ($decoded['code'] ?? ''));
            if (in_array($code, ['insufficient_credits', 'subscription_required', 'plan_upgrade_required'], true)) {
                throw new RuntimeException('rejected_credit');
            }
            // Still return for probeAccount callers that inspect _http; create paths throw.
            if ($method !== 'GET') {
                throw new RuntimeException('provider');
            }
        }
        return $decoded;
    }

    private function apiKey(): string
    {
        $key = trim((string) rateb_video_env('MAGIC_HOUR_API_KEY'));
        if ($key === '') {
            $key = trim((string) rateb_video_env('RATEB_MAGIC_HOUR_API_KEY'));
        }
        // Ignore unit-test placeholders so status()/preflight never curl in offline tests.
        if ($key === '' || str_starts_with($key, '__') || str_contains($key, 'not_real') || str_contains($key, 'test_key')) {
            return '';
        }
        return $key;
    }
}

/**
 * Zhipu BigModel CogVideoX-Flash (cogvideox-flash).
 * Base: https://open.bigmodel.cn/api/paas/v4
 * Create: POST /videos/generations — Poll: GET /async-result/{id}
 * FREE_AVAILABLE requires ZHIPU_API_KEY + RATEB_ZHIPU_FREE_ENTITLEMENT=1 after owner verification.
 * Generation methods must not run until that gate is intentionally opened.
 */
final class ZhipuCogVideoXFlashProvider implements RatebVideoProvider
{
    private const BASE = 'https://open.bigmodel.cn/api/paas/v4';

    public function name(): string
    {
        return 'zhipu';
    }

    public function configured(): bool
    {
        return $this->apiKey() !== '';
    }

    public function modelId(): string
    {
        $model = trim((string) rateb_video_env('RATEB_ZHIPU_VIDEO_MODEL'));
        return $model !== '' ? $model : 'cogvideox-flash';
    }

    /**
     * Non-generation auth probe only (no videos/generations POST).
     * GET async-result for a synthetic id: 401/403 = auth fail; other codes prove transport/auth path.
     *
     * @return array{ok:bool,error?:string,http?:int}
     */
    public function probeAccount(): array
    {
        $key = $this->apiKey();
        if ($key === '') {
            return ['ok' => false, 'error' => 'not_configured'];
        }
        $handle = curl_init(self::BASE . '/async-result/rateb-zhipu-probe-nonexistent');
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $key,
                'Accept: application/json',
            ],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($handle);
        $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if ($code === 401 || $code === 403) {
            return ['ok' => false, 'error' => 'auth', 'http' => $code];
        }
        if ($code === 402) {
            return ['ok' => false, 'error' => 'rejected_credit', 'http' => $code];
        }
        if ($code === 429 || $code === 503) {
            return ['ok' => false, 'error' => 'http_' . $code, 'http' => $code];
        }
        // 200/404/400/422 all indicate the key reached the API without creating a video task.
        if (in_array($code, [200, 400, 404, 405, 422], true)) {
            return ['ok' => true, 'http' => $code];
        }
        if (!is_string($body)) {
            return ['ok' => false, 'error' => 'provider', 'http' => $code];
        }
        $ok = $code >= 200 && $code < 500 && $code !== 401 && $code !== 403;
        return ['ok' => $ok, 'http' => $code, 'error' => $ok ? '' : 'provider'];
    }

    public function generateFromImage(string $imageDataUri, string $prompt, int $seconds, string $ratio): array
    {
        $image = trim($imageDataUri);
        if ($image === '') {
            throw new RuntimeException('rejected_image');
        }
        // Prefer public HTTPS; stage data URIs. BigModel also accepts data:image base64.
        if (str_starts_with($image, 'data:image/')) {
            $image = rateb_video_agnes_https_image($image);
        } elseif (!str_starts_with($image, 'https://')) {
            throw new RuntimeException('rejected_image');
        }
        return $this->create([
            'model' => $this->modelId(),
            'prompt' => mb_substr($prompt, 0, 512),
            'image_url' => $image,
            'size' => $this->size($ratio),
            'fps' => 30,
            'with_audio' => false,
            'watermark_enabled' => true,
        ]);
    }

    public function generateFromText(string $prompt, int $seconds, string $ratio): array
    {
        return $this->create([
            'model' => $this->modelId(),
            'prompt' => mb_substr($prompt, 0, 512),
            'size' => $this->size($ratio),
            'fps' => 30,
            'with_audio' => false,
            'watermark_enabled' => true,
        ]);
    }

    public function generateFromVideo(string $videoUri, string $prompt, int $seconds, string $ratio): array
    {
        throw new RuntimeException('rejected_model');
    }

    /** @return array{status:string,url:string,error:string} */
    public function getTaskStatus(string $taskId): array
    {
        if (preg_match('/^[A-Za-z0-9_.:-]{6,128}$/', $taskId) !== 1) {
            return ['status' => 'failed', 'url' => '', 'error' => 'rejected'];
        }
        try {
            $res = $this->request('GET', self::BASE . '/async-result/' . rawurlencode($taskId), null);
        } catch (RuntimeException $e) {
            $code = $e->getMessage();
            return ['status' => 'failed', 'url' => '', 'error' => $code === 'http_429' ? 'http_429' : 'provider'];
        }
        $status = strtoupper(trim((string) ($res['task_status'] ?? '')));
        if ($status === 'PROCESSING' || $status === 'PENDING' || $status === '') {
            return ['status' => $status === 'PENDING' || $status === '' ? 'queued' : 'processing', 'url' => '', 'error' => ''];
        }
        if ($status === 'SUCCESS') {
            $videos = $res['video_result'] ?? [];
            $url = '';
            if (is_array($videos) && isset($videos[0]) && is_array($videos[0])) {
                $url = (string) ($videos[0]['url'] ?? '');
            }
            if ($url === '' || !str_starts_with($url, 'https://')) {
                return ['status' => 'failed', 'url' => '', 'error' => 'provider'];
            }
            return ['status' => 'completed', 'url' => $url, 'error' => ''];
        }
        if ($status === 'FAIL' || $status === 'FAILED') {
            return ['status' => 'failed', 'url' => '', 'error' => 'provider'];
        }
        return ['status' => 'processing', 'url' => '', 'error' => ''];
    }

    public function downloadResult(string $url): string
    {
        return rateb_video_free_download($url, [
            'bigmodel.cn',
            'zhipuai.cn',
            'aliyuncs.com',
            'volces.com',
            'amazonaws.com',
            'cloudfront.net',
        ]);
    }

    /** @param array<string,mixed> $payload @return array{task_id:string} */
    private function create(array $payload): array
    {
        if (!$this->configured()) {
            throw new RuntimeException('not_configured');
        }
        if (!function_exists('rateb_video_owner_free_proof_may_create')) {
            require_once __DIR__ . '/owner-free-proof.php';
        }
        $permanent = function_exists('rateb_video_free_entitlement_flag') && rateb_video_free_entitlement_flag('zhipu');
        $oneshot = rateb_video_owner_free_proof_may_create('zhipu')
            || (function_exists('rateb_video_owner_free_proof_inflight') && rateb_video_owner_free_proof_inflight());
        // Permanent entitlement OR owner one-shot permit (first $0 proof). Never open otherwise.
        if (!$permanent && !$oneshot) {
            throw new RuntimeException('rejected_credit');
        }
        // One-shot and permanent paths both refuse non-flash models when zero-cost cannot be guaranteed.
        if ($oneshot || !$permanent) {
            $gate = rateb_video_owner_free_proof_zero_cost_gate('zhipu');
            if (empty($gate['ok'])) {
                throw new RuntimeException('rejected_credit');
            }
            $payload['model'] = 'cogvideox-flash';
        } elseif (strtolower((string) ($payload['model'] ?? '')) !== 'cogvideox-flash') {
            // Permanent free path still locked to flash — never silently switch to a paid Zhipu model.
            throw new RuntimeException('rejected_credit');
        }
        $res = $this->request('POST', self::BASE . '/videos/generations', $payload);
        $id = (string) ($res['id'] ?? '');
        if ($id === '') {
            $http = (int) ($res['_http'] ?? 0);
            if ($http === 429) {
                throw new RuntimeException('http_429');
            }
            if ($http === 402) {
                throw new RuntimeException('rejected_credit');
            }
            throw new RuntimeException('provider');
        }
        return ['task_id' => $id];
    }

    /** @param array<string,mixed>|null $payload @return array<string,mixed> */
    private function request(string $method, string $url, ?array $payload): array
    {
        $key = $this->apiKey();
        if ($key === '') {
            throw new RuntimeException('not_configured');
        }
        $headers = [
            'Authorization: Bearer ' . $key,
            'Accept: application/json',
        ];
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ];
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_HTTPHEADER] = $headers;
            $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_UNICODE);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($http === 401 || $http === 403) {
            throw new RuntimeException('auth');
        }
        if ($http === 429) {
            throw new RuntimeException('http_429');
        }
        if ($http === 402) {
            throw new RuntimeException('rejected_credit');
        }
        $decoded = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($decoded)) {
            $decoded = [];
        }
        $decoded['_http'] = $http;
        if ($http < 200 || $http >= 300) {
            $blob = is_string($body) ? strtolower($body) : '';
            if (rateb_video_free_error_is_quota('provider', $blob)) {
                throw new RuntimeException('rejected_credit');
            }
            if ($method !== 'GET') {
                throw new RuntimeException('provider');
            }
        }
        return $decoded;
    }

    private function size(string $ratio): string
    {
        $ratio = trim($ratio);
        return match ($ratio) {
            '9:16', '720:1280', '1080:1920' => '1080x1920',
            '1:1', '720:720', '1024:1024' => '1024x1024',
            default => '1920x1080',
        };
    }

    private function apiKey(): string
    {
        $key = trim((string) rateb_video_env('ZHIPU_API_KEY'));
        if ($key === '') {
            $key = trim((string) rateb_video_env('BIGMODEL_API_KEY'));
        }
        // Ignore unit-test placeholders so status()/preflight never curl in offline tests.
        if ($key === '' || str_starts_with($key, '__') || str_contains($key, 'not_real') || str_contains($key, 'test_key')) {
            return '';
        }
        return $key;
    }
}

/**
 * @param list<string> $allowedSuffixes
 */
function rateb_video_free_download(string $url, array $allowedSuffixes): string
{
    $parts = parse_url($url);
    $host = strtolower((string) ($parts['host'] ?? ''));
    if (($parts['scheme'] ?? '') !== 'https' || $host === '' || filter_var($host, FILTER_VALIDATE_IP)) {
        throw new RuntimeException('rejected');
    }
    $okHost = false;
    foreach ($allowedSuffixes as $suffix) {
        $suffix = strtolower($suffix);
        if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
            $okHost = true;
            break;
        }
    }
    if (!$okHost) {
        throw new RuntimeException('rejected');
    }
    $handle = curl_init($url);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 90,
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
