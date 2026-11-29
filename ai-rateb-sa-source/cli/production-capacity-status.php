<?php
declare(strict_types=1);

/**
 * CLI: RATEB AI production capacity status (read-only; no spend).
 * Usage: php cli/production-capacity-status.php
 */

require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/video/engine.php';
require_once __DIR__ . '/../app/video/production-capacity.php';
require_once __DIR__ . '/../app/ai/image-providers.php';
require_once __DIR__ . '/../app/ai/easyvoice.php';
require_once __DIR__ . '/../app/ai/namaa.php';

$video = rateb_video_production_preflight(true);
$imageOrder = rateb_image_provider_order();
$imageConfigured = [];
foreach ($imageOrder as $name) {
    if ($name === 'cloudflare' && rateb_image_cf_configured()) {
        $imageConfigured[] = $name;
    } elseif ($name === 'pollinations') {
        $imageConfigured[] = $name;
    } elseif ($name === 'horde' && rateb_image_horde_configured()) {
        $imageConfigured[] = $name;
    } elseif ($name === 'openai' && rateb_image_openai_configured()) {
        $imageConfigured[] = $name;
    }
}

$voice = [];
if (function_exists('rateb_easyvoice_configured') && rateb_easyvoice_configured()) {
    $voice[] = 'easyvoice';
}
if (function_exists('rateb_namaa_configured') && rateb_namaa_configured()) {
    $voice[] = 'namaa';
}
$ai = function_exists('ai_config') ? ai_config() : [];
if (trim((string) ($ai['sawtak_api_key'] ?? '')) !== '') {
    $voice[] = 'sawtak';
}

$out = [
    'image_providers_configured' => count($imageConfigured),
    'image_providers' => $imageConfigured,
    'voice_providers_configured' => count($voice),
    'voice_providers' => $voice,
    'video_providers_in_chain' => count($video['snapshot']['providers'] ?? []),
    'video_dispatch_ready' => (int) ($video['snapshot']['ready_count'] ?? 0),
    'video_ready_providers' => $video['ready'],
    'funded_usd_estimate' => (float) ($video['snapshot']['funded_usd_estimate'] ?? 0),
    'commercially_ready' => !empty($video['snapshot']['commercially_ready']),
    'preflight_ok' => !empty($video['ok']),
    'policy' => $video['snapshot']['policy'] ?? [],
    'providers' => $video['snapshot']['providers'] ?? [],
    'alerts_tail' => array_slice($video['snapshot']['alerts'] ?? [], -5),
];

echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
