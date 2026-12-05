<?php
declare(strict_types=1);

/**
 * Campaign creation must stay open even when video providers are temporarily
 * create-blocked (e.g. Agnes HTTP 429). Customers still need strategy, copy,
 * images, and voice. Video production enforces capacity at generate time.
 */

function rateb_campaign_creation_capacity_gate(): array
{
    $signal = [
        'ok' => false,
        'ready' => [],
        'funded_usd' => 0.0,
        'commercially_ready' => false,
    ];
    try {
        if (!function_exists('rateb_video_production_campaign_open_allowed')) {
            require_once __DIR__ . '/provider.php';
            require_once __DIR__ . '/free-adapters.php';
            require_once __DIR__ . '/production-capacity.php';
        }
        $signal = rateb_video_production_campaign_open_allowed(false);
    } catch (Throwable) {
        // Soft signal only — never block campaign insert/open from idea confirm.
    }
    return [
        'ok' => true,
        'code' => '',
        'ready' => array_values($signal['ready'] ?? []),
        'funded_usd' => (float) ($signal['funded_usd'] ?? 0),
        'commercially_ready' => !empty($signal['commercially_ready']),
        'video_ready' => !empty($signal['ok']),
    ];
}

function rateb_campaign_creation_deny_response(bool $json = false): void
{
    // Kept for callers; creation gate no longer denies. Video stage still can.
    $arabic = function_exists('ui_language') && ui_language() === 'ar';
    $msg = $arabic
        ? 'لا يمكن فتح حملة جديدة الآن: لا يوجد مزوّد فيديو جاهز للتوليد حالياً.'
        : 'New campaigns cannot open right now: no video provider is ready to generate.';
    if ($json) {
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'code' => 'video_capacity_gate', 'error' => $msg], JSON_UNESCAPED_UNICODE);
        exit;
    }
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo $msg;
    exit;
}
