<?php
declare(strict_types=1);

/**
 * Real provider probes without customer wallet debit and without touching C92/C93.
 * Writes artifacts under storage/_capacity_probes/ only.
 * Does NOT call paid video create (no company spend).
 */

$secrets = '/home/admin/.secrets/rateb-ai-env.php';
if (is_readable($secrets)) {
    require_once $secrets;
}

require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/ai/image-providers.php';
require_once __DIR__ . '/../app/ai/voice-env.php';
require_once __DIR__ . '/../app/ai/easyvoice.php';
require_once __DIR__ . '/../app/ai/sawtak.php';
require_once __DIR__ . '/../app/video/provider.php';
require_once __DIR__ . '/../app/video/free-adapters.php';
require_once __DIR__ . '/../app/video/production-capacity.php';

$outDir = (defined('MEDIA_ROOT') ? rtrim((string) MEDIA_ROOT, '/\\') : (dirname(__DIR__) . '/storage')) . '/_capacity_probes';
if (!is_dir($outDir)) {
    @mkdir($outDir, 0700, true);
}
$stamp = gmdate('Ymd-His');
$report = [
    'at' => gmdate('c'),
    'wallet_67_before' => null,
    'wallet_67_after' => null,
    'image' => [],
    'voice' => [],
    'video' => [],
    'spend_usd' => 0,
];

$pdo = db();
$w = $pdo->query('SELECT credits_balance FROM users WHERE id=67')->fetchColumn();
$report['wallet_67_before'] = $w === false ? null : (int) $w;

$prompt = 'RATEB capacity probe product photo, clean studio, no text, no watermark';
foreach (['cloudflare', 'pollinations'] as $prov) {
    $started = hrtime(true);
    if ($prov === 'cloudflare') {
        $r = rateb_image_cf_generate($prompt, 768, 768);
    } else {
        $r = rateb_image_pollinations_generate($prompt, 768, 768);
    }
    $ms = (int) ((hrtime(true) - $started) / 1_000_000);
    $ok = !empty($r['ok']) && isset($r['bytes']) && strlen((string) $r['bytes']) > 1000;
    $path = '';
    if ($ok) {
        $ext = str_contains((string) ($r['mime'] ?? ''), 'png') ? 'png' : 'jpg';
        $path = $outDir . '/' . $stamp . '-' . $prov . '.' . $ext;
        file_put_contents($path, $r['bytes']);
    }
    $report['image'][] = [
        'provider' => $prov,
        'ok' => $ok,
        'ms' => $ms,
        'error' => $ok ? '' : (string) ($r['error'] ?? 'fail'),
        'bytes' => $ok ? strlen((string) $r['bytes']) : 0,
        'file' => $path !== '' ? basename($path) : '',
        'available' => $ok,
    ];
}

// EasyVoice ar_m1 + ar_f1 (free tier; company EasyVoice quota only — $0)
$sample = 'مرحباً، هذا اختبار سعة رَتِّب للتعليق الصوتي.';
foreach (['ar_m1', 'ar_f1'] as $vid) {
    $started = hrtime(true);
    $speech = rateb_easyvoice_speech($sample, $vid, 'mp3', 1.05, []);
    $ms = (int) ((hrtime(true) - $started) / 1_000_000);
    $ok = !empty($speech['ok']) && strlen((string) ($speech['bytes'] ?? '')) > 500;
    $path = '';
    if ($ok) {
        $path = $outDir . '/' . $stamp . '-' . $vid . '.mp3';
        file_put_contents($path, $speech['bytes']);
        // Playable MP3 header check (ID3 or frame sync)
        $hdr = substr((string) $speech['bytes'], 0, 3);
        $ok = $hdr === 'ID3' || (strlen((string) $speech['bytes']) > 2 && (ord($speech['bytes'][0]) & 0xFF) === 0xFF);
    }
    $report['voice'][] = [
        'provider' => 'easyvoice',
        'voice_id' => $vid,
        'ok' => $ok,
        'ms' => $ms,
        'error' => $ok ? '' : (string) ($speech['error'] ?? 'fail'),
        'bytes' => $ok ? strlen((string) $speech['bytes']) : 0,
        'file' => $path !== '' ? basename($path) : '',
        'playable' => $ok,
    ];
}

// Sawtak: catalog + credential presence only (speech would debit customer or company — skip create)
$report['voice'][] = [
    'provider' => 'sawtak',
    'voice_id' => rateb_voice_sawtak_auto_fallback_id(),
    'ok' => rateb_sawtak_configured(),
    'configured' => rateb_sawtak_configured(),
    'catalog_ok' => !empty(rateb_sawtak_catalog(false)['ok']),
    'speech_tested' => false,
    'reason' => 'Speech skipped to avoid unapproved company/customer spend',
];

$pre = rateb_video_production_preflight(true);
$report['video'] = [
    'dispatch_ready' => (int) ($pre['snapshot']['ready_count'] ?? 0),
    'ready' => $pre['ready'],
    'funded_usd' => $pre['snapshot']['funded_usd_estimate'] ?? 0,
    'providers' => $pre['snapshot']['providers'] ?? [],
    'create_tested' => false,
    'mp4_generated' => 0,
    'reason' => 'Video create skipped: no funded create-verified backup; Agnes create-blocked',
];

$w2 = $pdo->query('SELECT credits_balance FROM users WHERE id=67')->fetchColumn();
$report['wallet_67_after'] = $w2 === false ? null : (int) $w2;
$report['wallet_delta'] = (int) $report['wallet_67_after'] - (int) $report['wallet_67_before'];

file_put_contents($outDir . '/' . $stamp . '-report.json', json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
