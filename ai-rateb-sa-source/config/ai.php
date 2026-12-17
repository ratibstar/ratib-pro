<?php
declare(strict_types=1);

$local = [];
$localFile = __DIR__ . '/ai.local.php';
if (is_file($localFile)) {
    $loaded = require $localFile;
    if (is_array($loaded)) {
        $local = $loaded;
    }
}

return [
    // Legacy DeepSeek/Groq LLM keys removed — customer text uses Runware gateway.
    'provider' => 'runware',
    'base_url' => '',
    'model' => '',
    'api_key' => '',
    // RATEB voice (preserve)
    'sawtak_api_key' => trim((string) (getenv('SAWTAK_API_KEY') ?: ($local['sawtak_api_key'] ?? ''))),
    'easyvoice_api_key' => trim((string) (getenv('EASYVOICE_API_KEY') ?: '')),
    // Moyasar (preserve)
    'moyasar_secret_key' => trim((string) (getenv('MOYASAR_SECRET_KEY') ?: ($local['moyasar_secret_key'] ?? ''))),
    'moyasar_webhook_secret' => trim((string) (getenv('MOYASAR_WEBHOOK_SECRET') ?: ($local['moyasar_webhook_secret'] ?? ''))),
    // Runware (sole external AI)
    'runware_api_key' => trim((string) (getenv('RUNWARE_API_KEY') ?: '')),
    'runware_image_model' => trim((string) (getenv('RATEB_RUNWARE_IMAGE_MODEL') ?: 'bfl:flux@3-image-klein')),
    'image_providers' => 'runware',
];
