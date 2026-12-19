<?php
declare(strict_types=1);

/**
 * Runware model registry for RATEB.
 *
 * Dedicated TTS uses modality `tts` and AIR `xai:tts@0`.
 * RATEB built-in / legacy voice aliases stay excluded from this registry.
 * Campaign production is not wired to TTS in this phase.
 *
 * Registry presence ≠ production readiness. Models with verified=false or
 * pending AIR IDs must fail closed in gateway preflight.
 */

/** @return list<string> */
function rateb_runware_registry_modalities(): array
{
    return ['image', 'video', 'text', 'music', 'sfx', 'tts'];
}

/** @return list<string> */
function rateb_runware_registry_voice_aliases(): array
{
    return [
        'speech', 'voice', 'audio_speech', 'text_to_speech',
        'narration', 'clone_voice', 'voice_clone', 'voiceover', 'saudi_voice',
    ];
}

function rateb_runware_registry_is_voice_modality(string $modality): bool
{
    $modality = strtolower(trim($modality));
    return in_array($modality, rateb_runware_registry_voice_aliases(), true);
}

/**
 * Strict AIR / model id shape. Rejects empty, pending, and junk.
 */
function rateb_runware_registry_air_id_valid(string $airId): bool
{
    $airId = trim($airId);
    if ($airId === '' || str_starts_with(strtolower($airId), 'pending:')) {
        return false;
    }
    // AIR-like: vendor:name@version or runware:n@n / pixverse:1@7
    return preg_match('/^[A-Za-z0-9][A-Za-z0-9._:@+\-]{2,120}$/', $airId) === 1;
}

/**
 * @return array<string, array<string, array{air_id:string,role:string,hard_ceiling_usd:float,verified:bool,notes:string}>>
 */
function rateb_runware_registry_catalog(): array
{
    // verified=true means official Runware docs confirm AIR + API op + published pricing.
    // It does NOT mean RATEB live customer generation has been proven.
    return [
        'image' => [
            'default' => [
                'air_id' => 'bfl:flux@3-image-klein',
                'role' => 'primary_volume',
                'hard_ceiling_usd' => 0.05,
                'verified' => true,
                'notes' => 'Docs: https://runware.ai/docs/models/bfl-flux-3-image-klein — imageInference; live customer gen NOT proven.',
            ],
            'hero' => [
                'air_id' => 'bfl:flux@3-image',
                'role' => 'hero_quality',
                'hard_ceiling_usd' => 0.10,
                'verified' => false,
                'notes' => 'Candidate hero tier — not selected for customer default.',
            ],
        ],
        'video' => [
            'default' => [
                'air_id' => 'pixverse:1@7',
                'role' => 'primary_i2v',
                'hard_ceiling_usd' => 0.50,
                'verified' => true,
                'notes' => 'Docs: https://runware.ai/docs/models/pixverse-v5-6 — videoInference; customer live NOT proven (owner lab separate).',
            ],
        ],
        'text' => [
            'default' => [
                'air_id' => 'deepseek:v4.1@flash-1214',
                'role' => 'strategy_copy',
                'hard_ceiling_usd' => 0.05,
                'verified' => true,
                'notes' => 'Docs: https://runware.ai/docs/models/deepseek-v4-1-flash-1214 — /v1/chat/completions; live customer gen NOT proven.',
            ],
        ],
        'music' => [
            'default' => [
                'air_id' => 'minimax:music@2.6',
                'role' => 'beds',
                'hard_ceiling_usd' => 0.20,
                'verified' => true,
                'notes' => 'Docs: https://runware.ai/docs/models/minimax-music-2-6/schema.json — live AIR minimax:music@2.6; $0.15/clip; campaign Music flag default OFF.',
            ],
        ],
        'sfx' => [
            'default' => [
                'air_id' => 'mirelo:1@1',
                'role' => 'synced_sfx',
                'hard_ceiling_usd' => 0.15,
                'verified' => true,
                'notes' => 'Docs: https://runware.ai/docs/models/mirelo-sfx-1-5/schema.json — live AIR mirelo:1@1; $0.01/s; duration 1-10s; campaign SFX flag default OFF.',
            ],
        ],
        'tts' => [
            'default' => [
                'air_id' => 'xai:tts@0',
                'role' => 'advertising_voiceover',
                'hard_ceiling_usd' => 0.10,
                'verified' => true,
                'notes' => 'Docs: https://runware.ai/docs/models/xai-tts — audioInference; $0.000015/character; ar-SA is a language code, not a dialect guarantee; live NOT proven.',
            ],
        ],
    ];
}

/**
 * @return array{air_id:string,role:string,hard_ceiling_usd:float,verified:bool,notes:string}|null
 */
function rateb_runware_registry_model(string $modality, string $tier = 'default'): ?array
{
    $modality = strtolower(trim($modality));
    $tier = strtolower(trim($tier));
    if ($tier === '') {
        $tier = 'default';
    }
    if (rateb_runware_registry_is_voice_modality($modality)) {
        return null;
    }

    $catalog = rateb_runware_registry_catalog();
    if (!isset($catalog[$modality]) || !is_array($catalog[$modality])) {
        return null;
    }
    // Unknown tier must NOT silently fall back (fail closed).
    if (!isset($catalog[$modality][$tier])) {
        return null;
    }
    $row = $catalog[$modality][$tier];
    if (!is_array($row)) {
        return null;
    }
    $air = trim((string) ($row['air_id'] ?? ''));
    $ceiling = (float) ($row['hard_ceiling_usd'] ?? 0);
    $verified = !empty($row['verified']);
    if ($air === '' || $ceiling <= 0) {
        return null;
    }
    return [
        'air_id' => $air,
        'role' => (string) ($row['role'] ?? ''),
        'hard_ceiling_usd' => $ceiling,
        'verified' => $verified && rateb_runware_registry_air_id_valid($air),
        'notes' => (string) ($row['notes'] ?? ''),
    ];
}

/**
 * Reject unknown modality/tier/AIR and unverified models.
 *
 * @return array{ok:bool,code:string,model?:array<string,mixed>}
 */
function rateb_runware_registry_resolve(string $modality, string $tier = 'default'): array
{
    $modality = strtolower(trim($modality));
    if (rateb_runware_registry_is_voice_modality($modality)) {
        return ['ok' => false, 'code' => 'voice_reserved'];
    }
    if (!in_array($modality, rateb_runware_registry_modalities(), true)) {
        return ['ok' => false, 'code' => 'unknown_modality'];
    }
    $model = rateb_runware_registry_model($modality, $tier);
    if ($model === null) {
        return ['ok' => false, 'code' => 'unknown_model'];
    }
    if (!rateb_runware_registry_air_id_valid($model['air_id'])) {
        return ['ok' => false, 'code' => 'invalid_air_id'];
    }
    if (empty($model['verified'])) {
        return ['ok' => false, 'code' => 'model_unverified', 'model' => $model];
    }
    if ((float) $model['hard_ceiling_usd'] <= 0) {
        return ['ok' => false, 'code' => 'ceiling_unset', 'model' => $model];
    }
    return ['ok' => true, 'code' => '', 'model' => $model];
}

/** Customer-facing labels — never expose vendor/model brands. */
function rateb_runware_registry_public_label(string $modality): string
{
    if (rateb_runware_registry_is_voice_modality($modality)) {
        return 'voice';
    }
    return match (strtolower(trim($modality))) {
        'image' => 'image',
        'video' => 'video',
        'text' => 'text',
        'music' => 'music',
        'sfx' => 'sound',
        'tts' => 'tts',
        default => 'media',
    };
}

/**
 * Documented integration points (static map for audits/tests).
 *
 * @return array<string, array{customer_entry:list<string>,legacy_provider_code:list<string>,status:string}>
 */
function rateb_runware_registry_integration_points(): array
{
    return [
        'image' => [
            'customer_entry' => [
                'app/ai/image.php',
                'app/ai/image-providers.php',
                'app/ai/runware/customer.php',
            ],
            'legacy_provider_code' => ['app/ai/image-providers.php'],
            'status' => 'docs_verified_transport_implemented_live_unproven_dispatch_disarmed',
        ],
        'video' => [
            'customer_entry' => [
                'app/video/provider.php',
                'app/video/customer-runware-provider.php',
                'app/ai/runware/customer.php',
                'app/ai/runware/transport.php',
                'app/video/engine.php',
            ],
            'legacy_provider_code' => [
                'app/video/free-adapters.php',
                'app/video/free-manager.php',
                'app/video/owner-free-proof.php',
            ],
            'status' => 'docs_verified_transport_implemented_live_unproven_dispatch_disarmed',
            'owner_lab' => ['app/ai/runware/owner-video-adapter.php'],
        ],
        'text' => [
            'customer_entry' => [
                'app/ai/generate.php',
                'app/ai/runware/customer.php',
                'app/ai/runware/transport.php',
            ],
            'legacy_provider_code' => ['app/ai/generate.php', 'config/ai.php'],
            'status' => 'docs_verified_transport_implemented_live_unproven_dispatch_disarmed',
        ],
        'music' => [
            'customer_entry' => [
                'app/ai/runware/customer.php (ai music)',
                'app/ai/runware/transport.php',
                'app/video/engine.php (local_ffmpeg_bed)',
            ],
            'legacy_provider_code' => ['public/assets/audio-beds/', 'app/video/engine.php'],
            'status' => 'docs_verified_transport_implemented_live_unproven_local_beds_default',
        ],
        'sfx' => [
            'customer_entry' => [
                'app/ai/runware/customer.php (ai sfx)',
                'app/ai/runware/transport.php',
                'app/video/engine.php (local_ffmpeg_bed)',
            ],
            'legacy_provider_code' => ['public/assets/audio-beds/', 'app/video/engine.php'],
            'status' => 'docs_verified_transport_implemented_live_unproven_local_beds_default',
        ],

        'tts' => [
            'customer_entry' => [
                'app/ai/runware/customer.php (tts helper)',
                'app/ai/runware/tts.php',
                'app/ai/runware/transport.php',
            ],
            'legacy_provider_code' => [
                'app/ai/voice.php',
                'app/ai/easyvoice.php',
                'app/ai/hamsa.php',
                'app/ai/sawtak.php',
                'app/ai/namaa.php',
            ],
            'status' => 'docs_verified_transport_implemented_live_unproven_campaign_unwired_dispatch_disarmed',
        ],
        'voice' => [
            'customer_entry' => ['app/ai/voice.php', 'app/ai/voice-preview.php', 'app/ai/voices.php'],
            'legacy_provider_code' => [
                'app/ai/easyvoice.php',
                'app/ai/hamsa.php',
                'app/ai/sawtak.php',
                'app/ai/namaa.php',
                'app/ai/voice-catalog.php',
                'app/ai/voice-env.php',
            ],
            'status' => 'excluded_from_runware_tts_phase_no_fallback',
        ],
    ];
}
