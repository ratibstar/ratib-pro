<?php
declare(strict_types=1);

/**
 * Runware video adapter (owner lab + download helper).
 * Sole remaining external video AI adapter besides customer gateway transport.
 */

const RATEB_RUNWARE_PAID_MIN_BALANCE_USD = 5.0;

/**
 * Local post-response acceptance ceiling (USD) for one controlled paid owner-proof render.
 * This is a RATEB acceptance check after the provider reports cost — NOT a provider-enforced
 * pre-submit guarantee or hard maximum charge.
 */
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
 * Local post-response acceptance check against RATEB_RUNWARE_PAID_MAX_COST_USD.
 * Not a provider-enforced pre-submit cap or guaranteed maximum charge.
 *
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

    /**
     * Customer / free-chain entry. Must NEVER call Runware videoInference.
     * Owner paid-proof uses generateFromImageWithDurableUuid via the sealed owner adapter only.
     */
    public function generateFromImage(string $imageDataUri, string $prompt, int $seconds, string $ratio): array
    {
        // Hard stop: free/customer RatebVideoProvider path cannot submit Runware video.
        throw new RuntimeException('owner_paid_proof_only');
    }

    /**
     * Owner lab async submit: durable client taskUUID (immutable for the attempt).
     * Uses the same videoInference + getResponse async path already documented in this adapter.
     * Requires owner paid-proof inflight (RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT) + paid approval.
     * Does not invent deliveryMethod parameters beyond project-known fields.
     *
     * @return array{task_id:string,cost?:float,duplicate_uuid?:bool}
     */
    public function generateFromImageWithDurableUuid(string $imageDataUri, string $prompt, int $seconds, string $taskUUID): array
    {
        // Sole authorized Runware videoInference entry: owner paid-proof inflight only.
        if (!rateb_video_runware_paid_dispatch_allowed()) {
            throw new RuntimeException('owner_paid_proof_only');
        }
        $probe = $this->probeAccount();
        if (empty($probe['ok'])) {
            throw new RuntimeException((string) ($probe['error'] ?? 'provider'));
        }
        if (!rateb_video_runware_balance_meets_floor((float) ($probe['balance'] ?? 0))) {
            throw new RuntimeException('insufficient_balance');
        }
        $taskUUID = trim($taskUUID);
        if ($taskUUID === '' || preg_match('/^[0-9a-fA-F-]{36}$/', $taskUUID) !== 1) {
            throw new RuntimeException('task_uuid_required');
        }
        $seconds = max(5, min(10, $seconds > 0 ? $seconds : 5));
        return $this->videoInferenceSubmit($imageDataUri, $prompt, $seconds, $taskUUID);
    }

    /**
     * @return array{task_id:string,cost?:float,duplicate_uuid?:bool}
     */
    private function videoInferenceSubmit(
        string $imageDataUri,
        string $prompt,
        int $seconds,
        string $taskUUID
    ): array {
        // Defense in depth: never POST videoInference outside owner paid-proof inflight.
        if (!rateb_video_runware_paid_dispatch_allowed()) {
            throw new RuntimeException('owner_paid_proof_only');
        }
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
        $costCheck = rateb_video_runware_evaluate_reported_cost($costRaw);
        if (empty($costCheck['ok'])) {
            throw new RuntimeException((string) ($costCheck['code'] ?? 'missing_cost'));
        }
        $cost = (float) $costCheck['cost'];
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
