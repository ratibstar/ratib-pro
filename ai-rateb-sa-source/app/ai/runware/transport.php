<?php
declare(strict_types=1);

/**
 * Sealed customer Runware transports (text / image / video / music / sfx).
 *
 * Official API shapes (docs only — this file does not enable live spend):
 * - Endpoint: https://api.runware.ai/v1 (task array) and /v1/chat/completions (text)
 * - Image: imageInference + bfl:flux@3-image-klein
 * - Video: videoInference + pixverse:1@7
 * - Text: OpenAI-compatible chat/completions + deepseek:v4.1@flash-1214
 * - Music: audioInference + minimax:music@2.6
 * - SFX: audioInference + mirelo:1@1
 *
 * Live HTTP runs only when RATEB_RUNWARE_CUSTOMER_LIVE_DISPATCH is armed
 * (gateway already gates this). Never uses owner paid-proof adapters.
 */

require_once __DIR__ . '/cutover.php';
require_once __DIR__ . '/registry.php';
require_once __DIR__ . '/ledger.php';
// Do not require gateway.php here (gateway requires transport — avoid cycles).

const RATEB_RUNWARE_API_BASE = 'https://api.runware.ai/v1';
const RATEB_RUNWARE_CHAT_PATH = '/chat/completions';

/**
 * Docs provenance map (static; for audits/tests — not a live readiness claim).
 *
 * @return array<string, array{air_id:string,task_type:string,docs_url:string,pricing_note:string}>
 */
function rateb_runware_transport_docs_provenance(): array
{
    return [
        'text' => [
            'air_id' => 'deepseek:v4.1@flash-1214',
            'task_type' => 'chat.completions',
            'docs_url' => 'https://runware.ai/docs/models/deepseek-v4-1-flash-1214',
            'pricing_note' => '$0.15 / $0.60 per 1M input/output tokens (official model page)',
        ],
        'image' => [
            'air_id' => 'bfl:flux@3-image-klein',
            'task_type' => 'imageInference',
            'docs_url' => 'https://runware.ai/docs/models/bfl-flux-3-image-klein',
            'pricing_note' => 'from ~$0.0012/run compute-time (512² ~$0.0012; 1024² ~$0.0024)',
        ],
        'video' => [
            'air_id' => 'pixverse:1@7',
            'task_type' => 'videoInference',
            'docs_url' => 'https://runware.ai/docs/models/pixverse-v5-6',
            'pricing_note' => '720p no-audio $0.0265/s; 10s ≈ $0.265 (RATEB ceiling $0.50)',
        ],
        'music' => [
            'air_id' => 'minimax:music@2.6',
            'task_type' => 'audioInference',
            'docs_url' => 'https://runware.ai/docs/models/minimax-music-2-6',
            'pricing_note' => '$0.15 per audio clip (official)',
        ],
        'sfx' => [
            'air_id' => 'mirelo:1@1',
            'task_type' => 'audioInference',
            'docs_url' => 'https://runware.ai/docs/models/mirelo-sfx-1-5',
            'pricing_note' => 'SFX only (not music/speech); ~$0.01/s class per official page',
        ],
    ];
}

function rateb_runware_transport_new_uuid(): string
{
    if (function_exists('rateb_runware_ledger_new_task_uuid')) {
        return rateb_runware_ledger_new_task_uuid();
    }
    $data = random_bytes(16);
    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

function rateb_runware_transport_api_key(): string
{
    $key = getenv('RUNWARE_API_KEY');
    return is_string($key) ? trim($key) : '';
}

/**
 * @param array<string,mixed> $body
 * @return array{ok:bool,code:string,http?:int,json?:array<string,mixed>,raw?:string}
 */
function rateb_runware_transport_http_post(string $url, array $body, int $timeoutSec = 120): array
{
    if (isset($GLOBALS['RATEB_RUNWARE_TRANSPORT_HTTP']) && is_callable($GLOBALS['RATEB_RUNWARE_TRANSPORT_HTTP'])) {
        /** @var callable $fn */
        $fn = $GLOBALS['RATEB_RUNWARE_TRANSPORT_HTTP'];
        $out = $fn($url, $body, $timeoutSec);
        return is_array($out) ? $out : ['ok' => false, 'code' => 'transport_invalid'];
    }

    $key = rateb_runware_transport_api_key();
    if ($key === '' || strlen($key) < 8) {
        return ['ok' => false, 'code' => 'api_key_missing'];
    }
    $payload = json_encode($body, JSON_UNESCAPED_UNICODE);
    if ($payload === false) {
        return ['ok' => false, 'code' => 'encode'];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $key,
        ],
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_TIMEOUT => max(5, $timeoutSec),
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    ]);
    $raw = curl_exec($ch);
    $errno = curl_errno($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($errno === 28) {
        return ['ok' => false, 'code' => 'timeout', 'http' => $http];
    }
    if ($errno !== 0 || !is_string($raw)) {
        return ['ok' => false, 'code' => 'connection_lost', 'http' => $http];
    }
    if ($http === 401 || $http === 403) {
        return ['ok' => false, 'code' => 'auth', 'http' => $http];
    }
    if ($http < 200 || $http >= 300) {
        return ['ok' => false, 'code' => 'http_' . $http, 'http' => $http, 'raw' => mb_substr($raw, 0, 400)];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return ['ok' => false, 'code' => 'bad_json', 'http' => $http];
    }
    return ['ok' => true, 'code' => '', 'http' => $http, 'json' => $decoded];
}

/**
 * @param list<array<string,mixed>> $tasks
 * @return array{ok:bool,code:string,http?:int,json?:array<string,mixed>}
 */
function rateb_runware_transport_post_tasks(array $tasks, int $timeoutSec = 120): array
{
    return rateb_runware_transport_http_post(RATEB_RUNWARE_API_BASE, $tasks, $timeoutSec);
}

/**
 * @param array<string,mixed> $chatBody
 * @return array{ok:bool,code:string,http?:int,json?:array<string,mixed>}
 */
function rateb_runware_transport_post_chat(array $chatBody, int $timeoutSec = 90): array
{
    return rateb_runware_transport_http_post(
        RATEB_RUNWARE_API_BASE . RATEB_RUNWARE_CHAT_PATH,
        $chatBody,
        $timeoutSec
    );
}

/**
 * @param array<string,mixed> $params
 * @param array{air_id:string,hard_ceiling_usd?:float} $model
 * @return array{ok:bool,code:string,payload?:array<string,mixed>,task_uuid?:string}
 */
function rateb_runware_transport_build_text(array $params, array $model): array
{
    $system = trim((string) ($params['system'] ?? ''));
    $prompt = trim((string) ($params['prompt'] ?? ''));
    if ($prompt === '') {
        return ['ok' => false, 'code' => 'empty_prompt'];
    }
    $messages = [];
    if ($system !== '') {
        $messages[] = ['role' => 'system', 'content' => $system];
    }
    $messages[] = ['role' => 'user', 'content' => $prompt];
    $body = [
        'model' => $model['air_id'],
        'messages' => $messages,
        'temperature' => 0.4,
        'max_tokens' => 2400,
        'response_format' => ['type' => 'json_object'],
    ];
    return ['ok' => true, 'code' => '', 'payload' => $body];
}

/**
 * @param array<string,mixed> $params
 * @param array{air_id:string} $model
 * @return array{ok:bool,code:string,payload?:list<array<string,mixed>>,task_uuid?:string}
 */
function rateb_runware_transport_build_image(array $params, array $model): array
{
    $prompt = trim((string) ($params['prompt'] ?? $params['positivePrompt'] ?? ''));
    if ($prompt === '') {
        return ['ok' => false, 'code' => 'empty_prompt'];
    }
    $w = max(512, min(1536, (int) ($params['width'] ?? 1024)));
    $h = max(512, min(1536, (int) ($params['height'] ?? 1024)));
    $w = (int) (round($w / 64) * 64);
    $h = (int) (round($h / 64) * 64);
    $taskUUID = trim((string) ($params['task_uuid'] ?? ''));
    if ($taskUUID === '' || preg_match('/^[0-9a-fA-F-]{36}$/', $taskUUID) !== 1) {
        $taskUUID = rateb_runware_transport_new_uuid();
    }
    $task = [
        'taskType' => 'imageInference',
        'taskUUID' => $taskUUID,
        'model' => $model['air_id'],
        'positivePrompt' => mb_substr($prompt, 0, 3000),
        'width' => $w,
        'height' => $h,
        'numberResults' => 1,
        'outputType' => 'base64Data',
        'includeCost' => true,
    ];
    return ['ok' => true, 'code' => '', 'payload' => [$task], 'task_uuid' => $taskUUID];
}

/**
 * @param array<string,mixed> $params
 * @param array{air_id:string} $model
 * @return array{ok:bool,code:string,payload?:list<array<string,mixed>>,task_uuid?:string}
 */
function rateb_runware_transport_build_video(array $params, array $model): array
{
    $prompt = trim((string) ($params['prompt'] ?? ''));
    $image = trim((string) ($params['image_data_uri'] ?? $params['image'] ?? ''));
    if ($prompt === '') {
        return ['ok' => false, 'code' => 'empty_prompt'];
    }
    if ($image === '') {
        return ['ok' => false, 'code' => 'image_required'];
    }
    $seconds = (int) ($params['seconds'] ?? $params['duration'] ?? 10);
    $seconds = max(5, min(10, $seconds > 0 ? $seconds : 10));
    $taskUUID = trim((string) ($params['task_uuid'] ?? ''));
    if ($taskUUID === '' || preg_match('/^[0-9a-fA-F-]{36}$/', $taskUUID) !== 1) {
        $taskUUID = rateb_runware_transport_new_uuid();
    }
    $task = [
        'taskType' => 'videoInference',
        'taskUUID' => $taskUUID,
        'model' => $model['air_id'],
        'positivePrompt' => mb_substr($prompt, 0, 1500),
        'duration' => $seconds,
        'resolution' => '720p',
        'includeCost' => true,
        'inputs' => [
            'frameImages' => [
                ['image' => $image, 'frame' => 'first'],
            ],
        ],
    ];
    return ['ok' => true, 'code' => '', 'payload' => [$task], 'task_uuid' => $taskUUID];
}

/**
 * @param array<string,mixed> $params
 * @param array{air_id:string} $model
 * @return array{ok:bool,code:string,payload?:list<array<string,mixed>>,task_uuid?:string}
 */
function rateb_runware_transport_build_music(array $params, array $model): array
{
    $prompt = trim((string) ($params['prompt'] ?? $params['positivePrompt'] ?? ''));
    if ($prompt === '') {
        $prompt = 'Soft cinematic instrumental bed, no vocals, advertising background music';
    }
    $taskUUID = trim((string) ($params['task_uuid'] ?? ''));
    if ($taskUUID === '' || preg_match('/^[0-9a-fA-F-]{36}$/', $taskUUID) !== 1) {
        $taskUUID = rateb_runware_transport_new_uuid();
    }
    $task = [
        'taskType' => 'audioInference',
        'taskUUID' => $taskUUID,
        'model' => $model['air_id'],
        'positivePrompt' => mb_substr($prompt, 0, 2000),
        'includeCost' => true,
        'settings' => [
            'instrumental' => true,
        ],
    ];
    return ['ok' => true, 'code' => '', 'payload' => [$task], 'task_uuid' => $taskUUID];
}

/**
 * @param array<string,mixed> $params
 * @param array{air_id:string} $model
 * @return array{ok:bool,code:string,payload?:list<array<string,mixed>>,task_uuid?:string}
 */
function rateb_runware_transport_build_sfx(array $params, array $model): array
{
    $prompt = trim((string) ($params['prompt'] ?? $params['positivePrompt'] ?? ''));
    if ($prompt === '') {
        $prompt = 'Subtle whoosh transition sound effect, no speech, no music';
    }
    $duration = (float) ($params['duration'] ?? 3);
    if ($duration < 1) {
        $duration = 1.0;
    }
    if ($duration > 10) {
        $duration = 10.0;
    }
    $taskUUID = trim((string) ($params['task_uuid'] ?? ''));
    if ($taskUUID === '' || preg_match('/^[0-9a-fA-F-]{36}$/', $taskUUID) !== 1) {
        $taskUUID = rateb_runware_transport_new_uuid();
    }
    $task = [
        'taskType' => 'audioInference',
        'taskUUID' => $taskUUID,
        'model' => $model['air_id'],
        'positivePrompt' => mb_substr($prompt, 0, 3000),
        'duration' => $duration,
        'includeCost' => true,
        'outputType' => 'base64Data',
        'outputFormat' => 'MP3',
    ];
    return ['ok' => true, 'code' => '', 'payload' => [$task], 'task_uuid' => $taskUUID];
}

/**
 * @return array{ok:bool,code:string,cost?:float}
 */
function rateb_runware_transport_accept_cost(mixed $cost, float $ceilingUsd): array
{
    if (!is_numeric($cost)) {
        return ['ok' => false, 'code' => 'missing_cost'];
    }
    $value = round((float) $cost, 6);
    if ($value < 0) {
        return ['ok' => false, 'code' => 'missing_cost'];
    }
    if ($value > $ceilingUsd + 1e-9) {
        return ['ok' => false, 'code' => 'cost_ceiling', 'cost' => $value];
    }
    return ['ok' => true, 'code' => '', 'cost' => $value];
}

/**
 * Customer sealed transport entry. Requires live-dispatch arm (defense in depth).
 *
 * @param array<string,mixed> $params
 * @param array<string,mixed> $detail From gateway preflight
 * @return array{ok:bool,code:string,public?:string,detail?:array<string,mixed>,result?:array<string,mixed>}
 */
function rateb_runware_customer_transport_dispatch(string $modality, array $params, array $detail): array
{
    $modality = strtolower(trim($modality));
    $liveArmed = function_exists('rateb_runware_gateway_customer_live_dispatch_armed')
        && rateb_runware_gateway_customer_live_dispatch_armed();
    if (!$liveArmed) {
        return [
            'ok' => false,
            'code' => 'customer_live_dispatch_disarmed',
            'public' => rateb_runware_customer_unavailable_public('customer_live_dispatch_disarmed'),
            'detail' => $detail,
        ];
    }
    if (!empty($params['owner_lab']) || !empty($GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT'])) {
        return [
            'ok' => false,
            'code' => 'owner_lab_forbidden',
            'public' => rateb_runware_customer_unavailable_public('owner_lab_forbidden'),
            'detail' => $detail,
        ];
    }

    $userId = (int) ($detail['user_id'] ?? $params['user_id'] ?? 0);
    $airId = (string) ($detail['air_id'] ?? '');
    $ceiling = (float) ($detail['ceiling_usd'] ?? 0);
    $requestId = trim((string) ($params['request_id'] ?? ''));
    if ($requestId === '') {
        $requestId = 'cust_' . $modality . '_' . bin2hex(random_bytes(6));
    }

    $resolved = rateb_runware_registry_resolve($modality, (string) ($params['tier'] ?? 'default'));
    if (!$resolved['ok'] || !isset($resolved['model']) || !is_array($resolved['model'])) {
        return [
            'ok' => false,
            'code' => (string) ($resolved['code'] ?? 'unknown_model'),
            'public' => rateb_runware_customer_unavailable_public('model_unverified'),
            'detail' => $detail,
        ];
    }
    /** @var array{air_id:string,hard_ceiling_usd:float} $model */
    $model = $resolved['model'];
    if ($airId !== '' && $airId !== $model['air_id']) {
        return [
            'ok' => false,
            'code' => 'model_mismatch',
            'public' => rateb_runware_customer_unavailable_public('model_mismatch'),
            'detail' => $detail,
        ];
    }
    if ($ceiling <= 0) {
        $ceiling = (float) $model['hard_ceiling_usd'];
    }

    $built = match ($modality) {
        'text' => rateb_runware_transport_build_text($params, $model),
        'image' => rateb_runware_transport_build_image($params, $model),
        'video' => rateb_runware_transport_build_video($params, $model),
        'music' => rateb_runware_transport_build_music($params, $model),
        'sfx' => rateb_runware_transport_build_sfx($params, $model),
        default => ['ok' => false, 'code' => 'unknown_modality'],
    };
    if (empty($built['ok'])) {
        return [
            'ok' => false,
            'code' => (string) ($built['code'] ?? 'build_failed'),
            'public' => rateb_runware_customer_unavailable_public((string) ($built['code'] ?? '')),
            'detail' => $detail,
        ];
    }

    $taskUuid = (string) ($built['task_uuid'] ?? '');
    if ($userId > 0) {
        rateb_runware_ledger_record_attempt($userId, $requestId, [
            'event' => 'customer_transport_attempt',
            'modality' => $modality,
            'air_id' => $model['air_id'],
            'task_uuid' => $taskUuid,
            'estimated_usd' => (float) ($detail['estimate_usd'] ?? $ceiling),
            'status' => 'submitting',
            'owner_lab' => false,
        ]);
        if ($taskUuid !== '') {
            rateb_runware_ledger_record_submission($userId, $requestId, 'prepared', [
                'task_uuid' => $taskUuid,
                'modality' => $modality,
                'air_id' => $model['air_id'],
            ]);
        }
    }

    if ($modality === 'text') {
        $http = rateb_runware_transport_post_chat((array) $built['payload'], 90);
    } else {
        $timeout = $modality === 'video' ? 150 : ($modality === 'music' ? 150 : 120);
        $http = rateb_runware_transport_post_tasks((array) $built['payload'], $timeout);
    }

    if (empty($http['ok'])) {
        $code = (string) ($http['code'] ?? 'provider');
        if ($userId > 0) {
            rateb_runware_ledger_record_provider_response($userId, $requestId, [
                'event' => 'customer_transport_failed',
                'modality' => $modality,
                'status' => $code === 'timeout' ? 'uncertain_timeout' : 'failed',
                'code' => $code,
                'task_uuid' => $taskUuid,
            ]);
        }
        // Timeouts / connection loss: uncertain — do not invent success or silent retry to another vendor.
        if (in_array($code, ['timeout', 'connection_lost'], true)) {
            return [
                'ok' => false,
                'code' => 'provider_uncertain',
                'public' => rateb_runware_customer_unavailable_public('provider_uncertain'),
                'detail' => $detail + ['provider_code' => $code, 'task_uuid' => $taskUuid],
            ];
        }
        return [
            'ok' => false,
            'code' => $code,
            'public' => rateb_runware_customer_unavailable_public($code),
            'detail' => $detail + ['task_uuid' => $taskUuid],
        ];
    }

    $json = is_array($http['json'] ?? null) ? $http['json'] : [];
    $parsed = rateb_runware_transport_parse_result($modality, $json, $taskUuid, $ceiling);
    if ($userId > 0) {
        rateb_runware_ledger_record_provider_response($userId, $requestId, [
            'event' => 'customer_transport_response',
            'modality' => $modality,
            'status' => !empty($parsed['ok']) ? 'succeeded' : 'failed',
            'code' => (string) ($parsed['code'] ?? ''),
            'task_uuid' => $taskUuid,
            'cost_usd' => $parsed['result']['cost_usd'] ?? null,
        ]);
    }
    if (empty($parsed['ok'])) {
        return [
            'ok' => false,
            'code' => (string) ($parsed['code'] ?? 'provider'),
            'public' => rateb_runware_customer_unavailable_public((string) ($parsed['code'] ?? '')),
            'detail' => $detail + ['task_uuid' => $taskUuid],
        ];
    }
    return [
        'ok' => true,
        'code' => '',
        'detail' => $detail + ['task_uuid' => $taskUuid, 'air_id' => $model['air_id']],
        'result' => $parsed['result'],
    ];
}

/**
 * @param array<string,mixed> $json
 * @return array{ok:bool,code:string,result?:array<string,mixed>}
 */
function rateb_runware_transport_parse_result(string $modality, array $json, string $taskUuid, float $ceiling): array
{
    if ($modality === 'text') {
        $content = (string) ($json['choices'][0]['message']['content'] ?? '');
        if ($content === '') {
            return ['ok' => false, 'code' => 'empty_text'];
        }
        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            // Soft extract JSON object if model wrapped it.
            if (preg_match('/\{[\s\S]*\}/', $content, $m) === 1) {
                $decoded = json_decode($m[0], true);
            }
        }
        if (!is_array($decoded)) {
            return ['ok' => false, 'code' => 'invalid_json_text'];
        }
        // Chat completions may omit includeCost; treat missing cost as zero for ceiling.
        $usage = is_array($json['usage'] ?? null) ? $json['usage'] : [];
        $cost = $json['cost'] ?? null;
        if ($cost !== null) {
            $costCheck = rateb_runware_transport_accept_cost($cost, $ceiling);
            if (empty($costCheck['ok'])) {
                return ['ok' => false, 'code' => (string) $costCheck['code']];
            }
        }
        return [
            'ok' => true,
            'code' => '',
            'result' => [
                'json' => $decoded,
                'text' => $content,
                'usage' => $usage,
                'cost_usd' => is_numeric($cost) ? (float) $cost : null,
                'model' => (string) ($json['model'] ?? ''),
            ],
        ];
    }

    $row = is_array($json['data'][0] ?? null) ? $json['data'][0] : null;
    if (!is_array($row)) {
        return ['ok' => false, 'code' => 'empty_data'];
    }
    $costRaw = $row['cost'] ?? null;
    $costCheck = rateb_runware_transport_accept_cost($costRaw, $ceiling);
    // Video may return async ack without cost yet — allow processing without cost.
    $asyncOnly = $modality === 'video'
        && empty($row['videoURL'])
        && empty($row['videoUrl'])
        && (string) ($row['taskUUID'] ?? $taskUuid) !== '';

    if (!$asyncOnly && empty($costCheck['ok'])) {
        return ['ok' => false, 'code' => (string) $costCheck['code']];
    }

    if ($modality === 'image') {
        $b64 = (string) ($row['imageBase64Data'] ?? '');
        if ($b64 === '' && is_string($row['imageDataURI'] ?? null)) {
            $uri = (string) $row['imageDataURI'];
            if (preg_match('/^data:image\/[a-zA-Z0-9+.-]+;base64,(.+)$/', $uri, $m) === 1) {
                $b64 = $m[1];
            }
        }
        if ($b64 === '') {
            $url = (string) ($row['imageURL'] ?? '');
            if ($url !== '' && str_starts_with($url, 'https://')) {
                return [
                    'ok' => true,
                    'code' => '',
                    'result' => [
                        'image_url' => $url,
                        'bytes' => '',
                        'mime' => 'image/jpeg',
                        'model' => (string) ($row['model'] ?? ''),
                        'cost_usd' => $costCheck['cost'] ?? null,
                        'task_uuid' => (string) ($row['taskUUID'] ?? $taskUuid),
                    ],
                ];
            }
            return ['ok' => false, 'code' => 'empty_image'];
        }
        $bytes = base64_decode($b64, true);
        if ($bytes === false || strlen($bytes) < 32) {
            return ['ok' => false, 'code' => 'empty_image'];
        }
        return [
            'ok' => true,
            'code' => '',
            'result' => [
                'bytes' => $bytes,
                'mime' => 'image/png',
                'model' => (string) ($row['model'] ?? ''),
                'cost_usd' => $costCheck['cost'] ?? null,
                'task_uuid' => (string) ($row['taskUUID'] ?? $taskUuid),
            ],
        ];
    }

    if ($modality === 'video') {
        $videoUrl = (string) ($row['videoURL'] ?? $row['videoUrl'] ?? '');
        $uuid = (string) ($row['taskUUID'] ?? $taskUuid);
        if ($videoUrl !== '' && str_starts_with($videoUrl, 'https://')) {
            return [
                'ok' => true,
                'code' => '',
                'result' => [
                    'task_id' => 'done:' . rawurlencode($videoUrl),
                    'video_url' => $videoUrl,
                    'cost_usd' => $costCheck['cost'] ?? null,
                    'task_uuid' => $uuid,
                    'status' => 'completed',
                ],
            ];
        }
        if ($uuid === '') {
            return ['ok' => false, 'code' => 'missing_task_uuid'];
        }
        return [
            'ok' => true,
            'code' => '',
            'result' => [
                'task_id' => $uuid,
                'task_uuid' => $uuid,
                'status' => 'processing',
                'cost_usd' => isset($costCheck['cost']) ? (float) $costCheck['cost'] : null,
            ],
        ];
    }

    if ($modality === 'music' || $modality === 'sfx') {
        $url = (string) ($row['audioURL'] ?? '');
        $b64 = (string) ($row['audioBase64Data'] ?? '');
        if ($b64 === '' && is_string($row['audioDataURI'] ?? null)) {
            $uri = (string) $row['audioDataURI'];
            if (preg_match('/^data:audio\/[a-zA-Z0-9+.-]+;base64,(.+)$/', $uri, $m) === 1) {
                $b64 = $m[1];
            }
        }
        if ($url === '' && $b64 === '') {
            return ['ok' => false, 'code' => 'empty_audio'];
        }
        return [
            'ok' => true,
            'code' => '',
            'result' => [
                'audio_url' => $url,
                'audio_base64' => $b64,
                'cost_usd' => $costCheck['cost'] ?? null,
                'task_uuid' => (string) ($row['taskUUID'] ?? $taskUuid),
                'audio_kind' => 'ai',
                'local_ffmpeg_bed' => false,
            ],
        ];
    }

    return ['ok' => false, 'code' => 'unknown_modality'];
}
