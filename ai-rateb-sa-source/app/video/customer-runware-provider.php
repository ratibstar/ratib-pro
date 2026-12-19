<?php
declare(strict_types=1);

/**
 * Customer AI video provider — Runware gateway only.
 *
 * Does not use FreeOnlineVideoManager, Runway, Zhipu, Agnes, fal, Replicate,
 * Magic Hour, or the owner paid-proof adapter.
 * Phase 1: T2V/I2V submit, getResponse poll, MP4 download. Native audio stays
 * explicit and default-off so a later dedicated TTS track can overlay cleanly.
 */

require_once dirname(__DIR__) . '/ai/runware/customer.php';
require_once dirname(__DIR__) . '/ai/runware/transport.php';

final class CustomerRunwareVideoProvider implements RatebVideoProvider
{
    public function name(): string
    {
        return 'runware';
    }

    public function configured(): bool
    {
        // Presence of key ≠ dispatch armed; customer still gets clear unavailable.
        return rateb_runware_gateway_api_key_configured()
            || rateb_runware_customer_cutover_active();
    }

    /**
     * @param array<string,mixed> $extra
     * @return array{task_id:string,error?:string,code?:string,provider?:string}
     */
    private function submit(array $extra): array
    {
        $userId = (int) ($GLOBALS['rateb_video_customer_user_id'] ?? 0);
        if ($userId < 1) {
            $userId = (int) ($GLOBALS['rateb_llm_context']['user_id'] ?? 0);
        }
        $taskUuid = trim((string) ($GLOBALS['rateb_video_customer_task_uuid'] ?? ''));
        $params = $extra + [
            'user_id' => $userId,
            'tier' => 'default',
        ];
        // Native audio cannot be enabled by any caller. Ceiling stays $0.50.
        $params['native_audio'] = false;
        $seconds = (int) ($params['seconds'] ?? 0);
        if ($seconds > 0 && !isset($params['estimated_usd'])) {
            $params['estimated_usd'] = rateb_runware_video_estimate_usd($seconds);
        }
        if ($taskUuid !== '') {
            $params['task_uuid'] = $taskUuid;
        }
        $resp = rateb_runware_customer_generate('video', $params);
        if (!empty($resp['ok'])) {
            $result = is_array($resp['result'] ?? null) ? $resp['result'] : [];
            $taskId = (string) ($result['task_id'] ?? $result['taskUUID'] ?? '');
            if ($taskId !== '') {
                return [
                    'task_id' => $taskId,
                    'provider' => 'runware',
                    'source' => 'runware_customer_gateway',
                ];
            }
        }
        $code = (string) ($resp['code'] ?? 'unavailable');
        throw new RuntimeException('runware_customer:' . $code);
    }

    /**
     * @return array{task_id:string,error?:string,code?:string,provider?:string}
     */
    public function generateFromImage(string $imageDataUri, string $prompt, int $seconds, string $ratio): array
    {
        if (trim($imageDataUri) === '') {
            throw new RuntimeException('runware_customer:image_required');
        }
        return $this->submit([
            'mode' => 'i2v',
            'prompt' => $prompt,
            'image_data_uri' => $imageDataUri,
            'seconds' => $seconds,
            'ratio' => $ratio,
        ]);
    }

    public function generateFromText(string $prompt, int $seconds, string $ratio): array
    {
        return $this->submit([
            'mode' => 't2v',
            'prompt' => $prompt,
            'seconds' => $seconds,
            'ratio' => $ratio,
        ]);
    }

    public function generateFromVideo(string $videoUri, string $prompt, int $seconds, string $ratio): array
    {
        throw new RuntimeException('runware_customer:unsupported_operation');
    }

    public function getTaskStatus(string $taskId): array
    {
        $parsed = rateb_runware_transport_poll_video($taskId);
        $error = (string) ($parsed['error'] ?? '');
        if ($error !== '' && !str_starts_with($error, 'runware_customer:')) {
            $parsed['error'] = 'runware_customer:' . $error;
        }
        return $parsed;
    }

    public function downloadResult(string $url): string
    {
        try {
            return rateb_runware_transport_download_video($url);
        } catch (RuntimeException $e) {
            $code = $e->getMessage();
            throw new RuntimeException(str_starts_with($code, 'runware_customer:') ? $code : 'runware_customer:' . $code);
        }
    }
}
