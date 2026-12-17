<?php
declare(strict_types=1);

/**
 * Image generation helpers — Runware-only via customer gateway.
 * Legacy Cloudflare / Pollinations / Horde / OpenAI / Stability removed.
 */

require_once __DIR__ . '/runware/cutover.php';
require_once __DIR__ . '/runware/customer.php';

/** @return list<string> */
function rateb_image_provider_order(): array
{
    return ['runware'];
}

/** @return list<string> */
function rateb_image_sync_provider_order(): array
{
    return ['runware'];
}

function rateb_image_free_no_credit(): bool
{
    return false;
}

function rateb_image_provider_classify_failure(string $error, string $detail = ''): string
{
    $blob = strtolower($error . ' ' . $detail);
    if (in_array($error, ['not_configured', 'encode', 'config'], true)) {
        return 'config';
    }
    if (str_contains($blob, 'invalid') || str_contains($blob, 'nsfw') || str_contains($blob, 'moderation')) {
        return 'fatal';
    }
    if (str_contains($blob, 'unavailable') || str_contains($blob, 'disarmed') || str_contains($blob, 'unverified')) {
        return 'unavailable';
    }
    return 'retryable';
}

function rateb_image_provider_sanitize_detail(string $detail): string
{
    $detail = preg_replace('/\bsk-[a-zA-Z0-9]{10,}\b/', '[redacted]', $detail) ?? $detail;
    $detail = preg_replace('/\bBearer\s+[A-Za-z0-9._\-]{8,}\b/i', 'Bearer [redacted]', $detail) ?? $detail;
    return mb_substr($detail, 0, 400);
}

function rateb_image_provider_mime(string $bytes): ?string
{
    if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
        return 'image/jpeg';
    }
    if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
        return 'image/png';
    }
    if (str_starts_with($bytes, 'RIFF') && str_contains(substr($bytes, 0, 16), 'WEBP')) {
        return 'image/webp';
    }
    return null;
}

function rateb_image_is_censor_placeholder(string $bytes): bool
{
    if (strlen($bytes) < 200) {
        return false;
    }
    $sample = strtoupper(substr($bytes, 0, 4096));
    return str_contains($sample, 'CENSORED') && str_contains($sample, 'NSFW');
}

/**
 * @return array{
 *   ok:bool,
 *   error?:string,
 *   error_class?:string,
 *   provider?:string,
 *   attempts:list<array<string,mixed>>,
 *   public?:string,
 *   code?:string,
 *   bytes?:string,
 *   mime?:string,
 *   model?:string
 * }
 */
function rateb_image_generate_sync(string $prompt, int $width, int $height, ?array $mocks = null): array
{
    if (is_array($mocks) && isset($mocks['runware']) && is_callable($mocks['runware'])) {
        $r = (array) $mocks['runware']($prompt, $width, $height);
        $ok = !empty($r['ok']);
        return [
            'ok' => $ok,
            'bytes' => (string) ($r['bytes'] ?? ''),
            'mime' => (string) ($r['mime'] ?? 'image/png'),
            'model' => (string) ($r['model'] ?? ''),
            'provider' => 'runware',
            'error' => $ok ? '' : (string) ($r['error'] ?? 'failed'),
            'error_class' => $ok ? 'ok' : 'unavailable',
            'attempts' => [[
                'attempt_id' => 'mock_runware',
                'called_provider' => true,
                'provider' => 'runware',
                'ok' => $ok,
                'error' => (string) ($r['error'] ?? ''),
                'error_class' => $ok ? 'ok' : 'unavailable',
            ]],
        ];
    }

    $userId = (int) ($GLOBALS['rateb_image_llm_ctx']['user_id'] ?? 0);
    return rateb_runware_customer_image_sync($prompt, $width, $height, $userId);
}
