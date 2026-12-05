<?php
declare(strict_types=1);

/**
 * Direct Campaign-to-Video: block campaign creation unless primary + 2 backups
 * are create-verified and commercially ready. No charge before this gate.
 */

function rateb_campaign_creation_capacity_gate(): array
{
    $signal = [
        'ok' => false,
        'code' => 'video_capacity_gate',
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
        $signal['ok'] = false;
        $signal['code'] = 'video_capacity_gate';
    }
    $ready = array_values($signal['ready'] ?? []);
    $ok = !empty($signal['ok']) && !empty($signal['commercially_ready']) && count($ready) >= 3;
    return [
        'ok' => $ok,
        'code' => $ok ? '' : (string) ($signal['code'] ?? 'video_capacity_gate'),
        'ready' => $ready,
        'funded_usd' => (float) ($signal['funded_usd'] ?? 0),
        'commercially_ready' => !empty($signal['commercially_ready']),
        'video_ready' => $ok,
    ];
}

function rateb_campaign_creation_deny_response(bool $json = false): void
{
    $arabic = function_exists('ui_language') && ui_language() === 'ar';
    $msg = $arabic
        ? 'لا يمكن فتح حملة جديدة الآن: يلزم مزوّد فيديو أساسي ونسخ احتياطية مستقلة جاهزة ومموّلة قبل إنشاء الحملة.'
        : 'New campaigns cannot open right now: primary video provider plus two independent funded create-verified backups are required before creation.';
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
