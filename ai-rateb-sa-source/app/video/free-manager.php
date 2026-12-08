<?php
declare(strict_types=1);

require_once __DIR__ . '/registry.php';

/**
 * Automatic video failover: Zhipu Flash → Agnes → Magic Hour → fal → Runware → Replicate.
 * Never selects Runway. Never falls back to local rendering.
 * Respects temporary provider cooldowns from the central registry.
 */
final class FreeOnlineVideoManager implements RatebVideoProvider
{
    /** @var array<string,RatebVideoProvider> */
    private array $adapters;

    /** @var list<array{attempt_id:string,provider:string,ok:bool,task_id?:string,error?:string,seconds:int}> */
    private array $lastAttempts = [];

    public function __construct()
    {
        $this->adapters = [
            'zhipu' => new ZhipuCogVideoXFlashProvider(),
            'agnes' => new AgnesVideoProvider(),
            'magic_hour' => new MagicHourVideoProvider(),
            'fal' => new FalVideoProvider(),
            'runware' => new RunwareVideoProvider(),
            'replicate' => new ReplicateVideoProvider(),
        ];
    }

    public function name(): string
    {
        return 'free_chain';
    }

    public function configured(): bool
    {
        return $this->firstEligible() !== null;
    }

    public function hasFreeAvailable(): bool
    {
        return $this->configured();
    }

    /** @return list<array<string,mixed>> */
    public function statuses(bool $probe = false): array
    {
        return rateb_video_free_provider_statuses($probe);
    }

    /**
     * Drain recorded provider create attempts from the last generateWithFailover() call.
     *
     * @return list<array{attempt_id:string,provider:string,ok:bool,task_id?:string,error?:string,seconds:int}>
     */
    public function drainAttempts(): array
    {
        $out = $this->lastAttempts;
        $this->lastAttempts = [];
        return $out;
    }

    public function generateFromImage(string $imageDataUri, string $prompt, int $seconds, string $ratio, bool $ignoreCooldown = false): array
    {
        return $this->generateWithFailover('image', $imageDataUri, $prompt, $seconds, $ratio, $ignoreCooldown);
    }

    public function generateFromText(string $prompt, int $seconds, string $ratio, bool $ignoreCooldown = false): array
    {
        return $this->generateWithFailover('text', '', $prompt, $seconds, $ratio, $ignoreCooldown);
    }

    public function generateFromVideo(string $videoUri, string $prompt, int $seconds, string $ratio): array
    {
        throw new RuntimeException('rejected_model');
    }

    public function getTaskStatus(string $taskId): array
    {
        [$provider, $raw] = $this->splitTaskId($taskId);
        $adapter = $this->adapters[$provider] ?? null;
        if (!$adapter instanceof RatebVideoProvider) {
            return ['status' => 'failed', 'url' => '', 'error' => 'provider'];
        }
        return $adapter->getTaskStatus($raw);
    }

    public function downloadResult(string $url): string
    {
        // Try each adapter allowlist by attempting download; first success wins.
        $errors = [];
        foreach ($this->adapters as $name => $adapter) {
            try {
                return $adapter->downloadResult($url);
            } catch (RuntimeException $e) {
                $errors[$name] = $e->getMessage();
            }
        }
        throw new RuntimeException('rejected');
    }

    /**
     * Immediate free-chain create with same-request failover.
     * On 429/busy: try the next verified-free provider in this call (no waiting queue).
     *
     * @return array{task_id:string}
     */
    private function generateWithFailover(
        string $mode,
        string $imageDataUri,
        string $prompt,
        int $seconds,
        string $ratio,
        bool $ignoreCooldown = false
    ): array {
        $this->lastAttempts = [];
        $tried = [];
        $sawCapacityBlock = false;
        $started = hrtime(true);
        if (!function_exists('rateb_video_production_create_blocked')) {
            require_once __DIR__ . '/production-capacity.php';
        }
        foreach (rateb_video_free_provider_order() as $name) {
            $status = rateb_video_free_provider_status($name, false);
            $cooling = rateb_video_registry_in_cooldown($name);
            $createBlocked = rateb_video_production_create_blocked($name);
            // Ignore cooldown only when a verified alternate can accept the request now.
            // Never hammer the sole provider after a real create 429 while health still says accepting.
            $mayIgnoreCooldown = $ignoreCooldown && rateb_video_production_has_other_eligible($name);
            if (($cooling && !$mayIgnoreCooldown) || $createBlocked) {
                rateb_video_free_audit_write([
                    'event' => 'skip',
                    'provider' => $name,
                    'reason' => $createBlocked ? 'create_blocked' : 'cooldown',
                    'quota_status' => $status['quota_status'],
                ]);
                $sawCapacityBlock = true;
                continue;
            }
            if (!$status['eligible']) {
                rateb_video_free_audit_write([
                    'event' => 'skip',
                    'provider' => $name,
                    'reason' => $status['exhausted'] ? 'exhausted' : ($status['configured'] ? 'not_free_verified' : 'not_configured'),
                    'quota_status' => $status['quota_status'],
                ]);
                continue;
            }
            $adapter = $this->adapters[$name] ?? null;
            if (!$adapter instanceof RatebVideoProvider) {
                continue;
            }
            $tried[] = $name;
            $attemptId = 'vid_' . $name . '_' . bin2hex(random_bytes(8));
            try {
                $created = $mode === 'text'
                    ? $adapter->generateFromText($prompt, $seconds, $ratio)
                    : $adapter->generateFromImage($imageDataUri, $prompt, $seconds, $ratio);
                $rawId = (string) ($created['task_id'] ?? '');
                if ($rawId === '') {
                    throw new RuntimeException('provider');
                }
                $this->lastAttempts[] = [
                    'attempt_id' => $attemptId,
                    'provider' => $name,
                    'ok' => true,
                    'task_id' => $name . ':' . $rawId,
                    'seconds' => $seconds,
                ];
                rateb_video_registry_clear_cooldown($name, 'accepted');
                // Submission evidence only. Completion/MP4 validation is recorded
                // separately and is the only path to create_verified.
                rateb_video_free_audit_write([
                    'event' => 'accepted',
                    'attempt_id' => $attemptId,
                    'provider' => $name,
                    'mode' => $mode,
                    'seconds' => $seconds,
                    'prompt' => $prompt,
                    'task_prefix' => $name,
                    'dispatch_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
                    'immediate' => $ignoreCooldown,
                ]);
                return ['task_id' => $name . ':' . $rawId];
            } catch (RuntimeException $e) {
                $code = $e->getMessage();
                $this->lastAttempts[] = [
                    'attempt_id' => $attemptId,
                    'provider' => $name,
                    'ok' => false,
                    'error' => $code,
                    'seconds' => $seconds,
                ];
                rateb_video_free_audit_write([
                    'event' => 'failure',
                    'attempt_id' => $attemptId,
                    'provider' => $name,
                    'reason' => $code,
                    'mode' => $mode,
                    'dispatch_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
                    'immediate' => $ignoreCooldown,
                ]);
                if (rateb_video_free_error_is_quota($code)) {
                    // Magic Hour: do not latch permanent exhaustion on a single rejected_credit
                    // while the free account still has promotional credits (request/image faults).
                    $latchExhausted = true;
                    if ($name === 'magic_hour' && $code === 'rejected_credit') {
                        try {
                            $mhProbe = (new MagicHourVideoProvider())->probeAccount();
                            $mhCredits = (int) ($mhProbe['credits'] ?? 0);
                            $mhTier = strtolower((string) ($mhProbe['tier'] ?? ''));
                            if (!empty($mhProbe['ok']) && $mhCredits > 0 && ($mhTier === '' || $mhTier === 'free')) {
                                $latchExhausted = false;
                                rateb_video_registry_mark_cooldown($name, 'rejected_credit', 60);
                                rateb_video_production_mark_create($name, false, 'provider');
                                rateb_video_free_audit_write([
                                    'event' => 'soft_reject',
                                    'provider' => $name,
                                    'reason' => $code,
                                    'credits_remaining' => true,
                                ]);
                            }
                        } catch (Throwable) {
                            $latchExhausted = true;
                        }
                    }
                    if ($latchExhausted) {
                        rateb_video_free_audit_mark_exhausted($name, $code);
                        rateb_video_production_mark_create($name, false, $code);
                    }
                } elseif ($code === 'http_429') {
                    $sawCapacityBlock = true;
                    rateb_video_registry_mark_cooldown($name, 'http_429');
                    rateb_video_production_mark_create($name, false, 'http_429');
                    rateb_video_free_audit_write([
                        'event' => 'queue_pressure',
                        'provider' => $name,
                        'reason' => $code,
                    ]);
                } else {
                    rateb_video_production_mark_create($name, false, $code);
                }
                // Immediate failover to next verified-free provider in this same request.
                continue;
            }
        }
        rateb_video_free_audit_write([
            'event' => 'chain_exhausted',
            'tried' => $tried,
            'reason' => $sawCapacityBlock ? 'http_429' : 'no_free_video_provider',
            'dispatch_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            'immediate' => $ignoreCooldown,
        ]);
        throw new RuntimeException($sawCapacityBlock ? 'http_429' : 'no_free_video_provider');
    }

    private function firstEligible(): ?string
    {
        foreach (rateb_video_free_provider_order() as $name) {
            if (rateb_video_registry_in_cooldown($name)) {
                continue;
            }
            $status = rateb_video_free_provider_status($name, false);
            if ($status['eligible']) {
                return $name;
            }
        }
        return null;
    }

    /** @return array{0:string,1:string} */
    private function splitTaskId(string $taskId): array
    {
        $pos = strpos($taskId, ':');
        if ($pos === false) {
            return ['', $taskId];
        }
        return [substr($taskId, 0, $pos), substr($taskId, $pos + 1)];
    }
}
