<?php
declare(strict_types=1);

/**
 * Customer AI video provider — Runware gateway only.
 *
 * Does not use FreeOnlineVideoManager, Runway, Zhipu, Agnes, fal, Replicate,
 * Magic Hour, or the owner paid-proof adapter.
 */

require_once dirname(__DIR__) . '/ai/runware/customer.php';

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
     * @return array{task_id:string,error?:string,code?:string,provider?:string}
     */
    public function generateFromImage(string $imageDataUri, string $prompt, int $seconds, string $ratio): array
    {
        $userId = (int) ($GLOBALS['rateb_video_customer_user_id'] ?? 0);
        if ($userId < 1) {
            $userId = (int) ($GLOBALS['rateb_llm_context']['user_id'] ?? 0);
        }
        $resp = rateb_runware_customer_generate('video', [
            'user_id' => $userId,
            'prompt' => $prompt,
            'image_data_uri' => $imageDataUri,
            'seconds' => $seconds,
            'ratio' => $ratio,
            'tier' => 'default',
        ]);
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

    public function generateFromText(string $prompt, int $seconds, string $ratio): array
    {
        // Same gateway path; unsupported variants fail closed inside gateway.
        return $this->generateFromImage('', $prompt, $seconds, $ratio);
    }

    public function generateFromVideo(string $videoUri, string $prompt, int $seconds, string $ratio): array
    {
        throw new RuntimeException('runware_customer:unsupported_operation');
    }

    public function getTaskStatus(string $taskId): array
    {
        return [
            'status' => 'failed',
            'url' => '',
            'error' => 'runware_customer:status_unwired',
        ];
    }

    public function downloadResult(string $url): string
    {
        throw new RuntimeException('runware_customer:download_unwired');
    }
}
