<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/voice-catalog.php';
rateb_feature_require('feature_ai_voice');

$arabic = ui_language() === 'ar';
$sourceFilter = rateb_voice_catalog_normalize_source($_GET['source'] ?? '');
$genderFilter = rateb_voice_catalog_normalize_gender($_GET['gender'] ?? '');
$providerFilter = preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) ($_GET['provider'] ?? ''))) ?? '';

$all = rateb_voice_catalog_all(true);
if ($arabic) {
    $all = array_values(array_filter($all, static function ($voice): bool {
        if (!is_array($voice)) {
            return false;
        }
        $dialect = strtolower((string) ($voice['dialect'] ?? ''));
        $name = (string) ($voice['name'] ?? '');
        if (str_starts_with($dialect, 'en') || str_contains($dialect, 'english')) {
            return false;
        }
        if (preg_match('/\bEnglish\b/i', $name) === 1) {
            return false;
        }

        return true;
    }));
}

$voices = [];
$providers = [];
foreach ($all as $voice) {
    if (!(bool) ($voice['customer_visible'] ?? true) || !(bool) ($voice['enabled'] ?? true)) {
        continue;
    }
    $provider = (string) ($voice['provider'] ?? '');
    if ($provider !== '') {
        $providers[$provider] = [
            'id' => $provider,
            'source' => (string) ($voice['source'] ?? rateb_voice_catalog_source_for_provider($provider)),
            'configured' => (bool) ($voice['configured'] ?? false),
            'available' => (bool) ($voice['available'] ?? false),
        ];
    }
    if ($sourceFilter !== '' && (string) ($voice['source'] ?? '') !== $sourceFilter) {
        continue;
    }
    if ($genderFilter !== '' && rateb_voice_catalog_normalize_gender($voice['gender'] ?? '') !== $genderFilter) {
        continue;
    }
    if ($providerFilter !== '' && $provider !== $providerFilter) {
        continue;
    }
    // Customer catalog: only enabled + ready voices are selectable (no قيد التجهيز chips).
    if (!(bool) ($voice['available'] ?? false) || (string) ($voice['status'] ?? '') !== 'ready') {
        continue;
    }
    $voices[] = [
        'id' => (string) ($voice['id'] ?? ''),
        'name' => (string) ($voice['name'] ?? ''),
        'description' => (string) ($voice['description'] ?? ''),
        'gender' => rateb_voice_catalog_normalize_gender($voice['gender'] ?? ''),
        'source' => (string) ($voice['source'] ?? ''),
        'provider' => $provider,
        'status' => (string) ($voice['status'] ?? ''),
        'available' => true,
        'configured' => (bool) ($voice['configured'] ?? false),
        'dialect' => (string) ($voice['dialect'] ?? ''),
        'preview_url' => $voice['preview_url'] ?? null,
    ];
}

$activePaths = [];
foreach (['namaa', 'hamsa', 'easyvoice', 'sawtak'] as $path) {
    $configured = match ($path) {
        'namaa' => rateb_namaa_configured(),
        'hamsa' => rateb_hamsa_configured(),
        'easyvoice' => rateb_easyvoice_configured(),
        'sawtak' => rateb_sawtak_configured(),
        default => false,
    };
    if ($configured) {
        $activePaths[] = $path;
    }
}

$unavailable = [];
if (!rateb_namaa_configured()) {
    $unavailable['namaa'] = [
        'reason' => 'missing_NAMAA_INFERENCE_URL',
        'needed' => ['NAMAA_INFERENCE_URL', 'NAMAA_INFERENCE_SECRET'],
        'source' => 'rateb',
    ];
}
if (!rateb_hamsa_configured()) {
    $unavailable['hamsa'] = [
        'reason' => 'missing_HAMSA_API_KEY',
        'needed' => ['HAMSA_API_KEY'],
        'source' => 'external',
    ];
}
if (!rateb_easyvoice_configured()) {
    $unavailable['easyvoice'] = [
        'reason' => 'missing_EASYVOICE_API_KEY',
        'needed' => ['EASYVOICE_API_KEY'],
        'source' => 'external',
    ];
}
if (!rateb_sawtak_configured()) {
    $unavailable['sawtak'] = [
        'reason' => 'missing_SAWTAK_API_KEY',
        'needed' => ['SAWTAK_API_KEY'],
        'source' => 'external',
    ];
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'ok' => true,
    'error' => '',
    'sources' => rateb_voice_catalog_sources($arabic),
    'providers' => array_values($providers),
    'voices' => $voices,
    'active_paths' => $activePaths,
    'unavailable' => $unavailable,
    'default_voice' => rateb_voice_auto_default_id($genderFilter !== '' ? $genderFilter : null),
    'language_field' => false,
    'region_field' => false,
    'gender_field' => true,
    'source_field' => true,
], JSON_UNESCAPED_UNICODE);
