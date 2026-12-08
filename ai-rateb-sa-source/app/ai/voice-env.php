<?php
declare(strict_types=1);

/**
 * Load voice provider secrets the same way video does (CLI + FPM).
 * Never logs secret values.
 */
function rateb_voice_env(string $name): string
{
    $value = trim((string) getenv($name));
    if ($value !== '') {
        return $value;
    }
    static $prepended = false;
    if (!$prepended && PHP_SAPI === 'cli') {
        $prepended = true;
        $ini = dirname(__DIR__, 2) . '/.user.ini';
        if (is_readable($ini) && preg_match('/^\s*auto_prepend_file\s*=\s*"?([^"\r\n]+?)"?\s*$/m', (string) file_get_contents($ini), $match)) {
            $prepend = trim($match[1]);
            if (is_readable($prepend)) {
                require_once $prepend;
                $value = trim((string) getenv($name));
                if ($value !== '') {
                    return $value;
                }
            }
        }
        $secrets = '/home/admin/.secrets/rateb-ai-env.php';
        if (is_readable($secrets)) {
            require_once $secrets;
            $value = trim((string) getenv($name));
            if ($value !== '') {
                return $value;
            }
        }
    }
    static $local = null;
    if ($local === null) {
        $local = [];
        $file = dirname(__DIR__, 2) . '/config/ai.local.php';
        if (is_file($file)) {
            $loaded = require $file;
            if (is_array($loaded)) {
                $local = $loaded;
            }
        }
    }
    $map = [
        'EASYVOICE_API_KEY' => 'easyvoice_api_key',
        'SAWTAK_API_KEY' => 'sawtak_api_key',
        'NAMAA_INFERENCE_URL' => 'namaa_inference_url',
        'NAMAA_INFERENCE_SECRET' => 'namaa_inference_secret',
        'HAMSA_API_KEY' => 'hamsa_api_key',
    ];
    $localKey = $map[$name] ?? '';
    if ($localKey !== '' && isset($local[$localKey])) {
        return trim((string) $local[$localKey]);
    }
    // FPM/web: secrets may only be loaded via auto_prepend; try once if still empty.
    if ($value === '' && PHP_SAPI !== 'cli') {
        $secrets = '/home/admin/.secrets/rateb-ai-env.php';
        if (is_readable($secrets)) {
            require_once $secrets;
            $value = trim((string) getenv($name));
            if ($value !== '') {
                return $value;
            }
        }
    }
    return '';
}

/**
 * Soft default when the customer has not chosen a voice yet.
 * Prefers an available voice matching gender; never remaps a selected ID.
 */
function rateb_voice_auto_default_id(?string $gender = null): string
{
    $gender = $gender !== null ? strtolower(trim($gender)) : '';
    if ($gender === 'f') {
        $gender = 'female';
    } elseif ($gender === 'm') {
        $gender = 'male';
    }
    if (!function_exists('rateb_voice_catalog_all')) {
        require_once __DIR__ . '/voice-catalog.php';
    }
    if (function_exists('rateb_voice_catalog_all')) {
        foreach (rateb_voice_catalog_all(false) as $voice) {
            if (!(bool) ($voice['available'] ?? false)) {
                continue;
            }
            if ($gender !== '' && strtolower((string) ($voice['gender'] ?? '')) !== $gender) {
                continue;
            }
            return (string) ($voice['id'] ?? '');
        }
    }
    if ($gender === 'female' && function_exists('rateb_easyvoice_configured') && rateb_easyvoice_configured()) {
        return 'ar_f1';
    }
    if (function_exists('rateb_namaa_configured') && rateb_namaa_configured()) {
        return 'namaa_saudi_m1';
    }
    if (function_exists('rateb_easyvoice_configured') && rateb_easyvoice_configured()) {
        return 'ar_m1';
    }

    return '';
}

/**
 * Legacy helper retained for CLI probes only — not used for customer voice selection.
 * Customer TTS must never silently failover to this ID.
 */
function rateb_voice_sawtak_auto_fallback_id(): string
{
    return 'b3364a6c-e81d-5214-ae2b-972397ed19ec';
}
