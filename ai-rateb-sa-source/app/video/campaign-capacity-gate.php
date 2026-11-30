<?php
declare(strict_types=1);

/**
 * Block new campaign creation when production video capacity is not create-verified.
 */

function rateb_campaign_creation_capacity_gate(): array
{
    if (!function_exists('rateb_video_production_campaign_open_allowed')) {
        require_once __DIR__ . '/provider.php';
        require_once __DIR__ . '/free-adapters.php';
        require_once __DIR__ . '/production-capacity.php';
    }
    return rateb_video_production_campaign_open_allowed(false);
}

function rateb_campaign_creation_deny_response(bool $json = false): void
{
    $arabic = function_exists('ui_language') && ui_language() === 'ar';
    $msg = $arabic
        ? 'لا يمكن فتح حملة جديدة الآن: سعة الفيديو الموثّقة (أساسي + احتياطي ممول) غير متوفرة.'
        : 'New campaigns cannot open right now: verified video capacity (primary + funded backup) is unavailable.';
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
