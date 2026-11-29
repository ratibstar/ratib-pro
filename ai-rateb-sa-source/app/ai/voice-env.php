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
    ];
    $localKey = $map[$name] ?? '';
    if ($localKey !== '' && isset($local[$localKey])) {
        return trim((string) $local[$localKey]);
    }
    return '';
}

/** Default auto voice when NAMAA target host is unavailable. */
function rateb_voice_auto_default_id(): string
{
    if (function_exists('rateb_namaa_configured') && rateb_namaa_configured()) {
        return 'namaa_saudi_m1';
    }
    if (function_exists('rateb_easyvoice_configured') && rateb_easyvoice_configured()) {
        return 'ar_m1';
    }
    return 'namaa_saudi_m1';
}

/** Canonical Saudi Najdi Sawtak voice for explicit auto-failover (never silent). */
function rateb_voice_sawtak_auto_fallback_id(): string
{
    return 'b3364a6c-e81d-5214-ae2b-972397ed19ec'; // أريج — 🇸🇦 Najdi
}
