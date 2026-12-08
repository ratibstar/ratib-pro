<?php
declare(strict_types=1);

/**
 * Customer voice catalog: RATEB built-in vs external providers.
 * No silent voice/gender/provider substitution. Admin overrides are optional metadata only.
 */

require_once __DIR__ . '/voice-env.php';
require_once __DIR__ . '/easyvoice.php';
require_once __DIR__ . '/namaa.php';
require_once __DIR__ . '/hamsa.php';
require_once __DIR__ . '/sawtak.php';

function rateb_voice_catalog_overrides_path(): string
{
    return dirname(__DIR__, 2) . '/storage/voice-catalog-overrides.json';
}

/** @return array{voices:array<string,array<string,mixed>>} */
function rateb_voice_catalog_load_overrides(): array
{
    $path = rateb_voice_catalog_overrides_path();
    if (!is_readable($path)) {
        return ['voices' => []];
    }
    $decoded = json_decode((string) file_get_contents($path), true);
    if (!is_array($decoded)) {
        return ['voices' => []];
    }
    $voices = is_array($decoded['voices'] ?? null) ? $decoded['voices'] : [];
    $clean = [];
    foreach ($voices as $id => $row) {
        $id = preg_replace('/[^a-zA-Z0-9_\-.]/', '', (string) $id) ?? '';
        if ($id === '' || !is_array($row)) {
            continue;
        }
        $clean[$id] = $row;
    }

    return ['voices' => $clean];
}

/** @param array{voices?:array<string,array<string,mixed>>} $data */
function rateb_voice_catalog_save_overrides(array $data): bool
{
    $path = rateb_voice_catalog_overrides_path();
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        return false;
    }
    $voices = is_array($data['voices'] ?? null) ? $data['voices'] : [];
    $payload = json_encode(['voices' => $voices], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($payload === false) {
        return false;
    }
    $tmp = $path . '.tmp';
    if (file_put_contents($tmp, $payload) === false) {
        return false;
    }

    return rename($tmp, $path);
}

/**
 * Normalize gender to male|female|''.
 */
function rateb_voice_catalog_normalize_gender(mixed $gender): string
{
    $g = strtolower(trim((string) $gender));
    if ($g === 'm' || $g === 'male') {
        return 'male';
    }
    if ($g === 'f' || $g === 'female') {
        return 'female';
    }

    return '';
}

/**
 * Normalize source to rateb|external|''.
 */
function rateb_voice_catalog_normalize_source(mixed $source): string
{
    $s = strtolower(trim((string) $source));
    if ($s === 'rateb' || $s === 'builtin' || $s === 'built-in' || $s === 'built_in') {
        return 'rateb';
    }
    if ($s === 'external' || $s === 'provider') {
        return 'external';
    }

    return '';
}

/**
 * Provider → catalog source. RATEB-operated NAMAA is built-in; others are external TTS.
 */
function rateb_voice_catalog_source_for_provider(string $provider): string
{
    return $provider === 'namaa' ? 'rateb' : 'external';
}

/**
 * @param array<string,mixed> $voice
 * @param array<string,array<string,mixed>> $overrides
 * @return array<string,mixed>
 */
function rateb_voice_catalog_apply_override(array $voice, array $overrides): array
{
    $id = (string) ($voice['id'] ?? '');
    $over = is_array($overrides[$id] ?? null) ? $overrides[$id] : [];
    $provider = strtolower(trim((string) ($voice['provider'] ?? '')));
    $source = rateb_voice_catalog_normalize_source($over['source'] ?? '') ?: rateb_voice_catalog_source_for_provider($provider);
    $gender = rateb_voice_catalog_normalize_gender($over['gender'] ?? ($voice['gender'] ?? ''));
    $enabled = array_key_exists('enabled', $over) ? (bool) $over['enabled'] : true;
    $visible = array_key_exists('customer_visible', $over) ? (bool) $over['customer_visible'] : true;
    $status = (string) ($voice['status'] ?? 'ready');
    $configured = match ($provider) {
        'namaa' => rateb_namaa_configured(),
        'hamsa' => rateb_hamsa_configured(),
        'easyvoice' => rateb_easyvoice_configured(),
        'sawtak' => rateb_sawtak_configured(),
        default => $status === 'ready',
    };
    if (!$configured && $status === 'ready') {
        $status = 'setup';
    }
    $available = $enabled && $configured && $status === 'ready';
    $name = trim((string) ($over['display_name'] ?? ''));
    if ($name === '') {
        $name = (string) ($voice['name'] ?? $id);
    }
    $description = trim((string) ($over['description'] ?? ''));
    if ($description === '') {
        $description = (string) ($voice['description'] ?? '');
    }
    $providerVoiceId = trim((string) ($over['provider_voice_id'] ?? ''));
    if ($providerVoiceId === '') {
        $providerVoiceId = (string) ($voice['provider_voice_id'] ?? $id);
    }

    return array_merge($voice, [
        'id' => $id,
        'name' => $name,
        'description' => $description,
        'gender' => $gender,
        'source' => $source,
        'provider' => $provider,
        'provider_voice_id' => $providerVoiceId,
        'status' => $status,
        'enabled' => $enabled,
        'customer_visible' => $visible,
        'available' => $available,
        'configured' => $configured,
    ]);
}

/**
 * Built-in + external base entries (no remote Sawtak fetch).
 *
 * @return list<array<string,mixed>>
 */
function rateb_voice_catalog_static_base(): array
{
    $list = [];
    foreach (rateb_namaa_saudi_voices() as $voice) {
        $list[] = $voice;
    }
    foreach (rateb_hamsa_saudi_ad_voices() as $voice) {
        $list[] = $voice;
    }
    if (rateb_easyvoice_configured()) {
        foreach (rateb_easyvoice_free_arabic_voices() as $voice) {
            $list[] = $voice;
        }
    }

    return $list;
}

/**
 * Optional Sawtak remote catalog entries (external). Failures yield empty list — never invent IDs.
 *
 * @return list<array<string,mixed>>
 */
function rateb_voice_catalog_sawtak_entries(): array
{
    if (!rateb_sawtak_configured()) {
        return [];
    }
    try {
        $catalog = rateb_sawtak_catalog();
    } catch (Throwable) {
        return [];
    }
    $voices = is_array($catalog['voices'] ?? null) ? $catalog['voices'] : [];
    $out = [];
    foreach ($voices as $voice) {
        if (!is_array($voice)) {
            continue;
        }
        $id = trim((string) ($voice['id'] ?? ''));
        if ($id === '') {
            continue;
        }
        $voice['provider'] = 'sawtak';
        $out[] = $voice;
    }

    return $out;
}

/**
 * Full catalog with overrides applied (admin + customer).
 *
 * @return list<array<string,mixed>>
 */
function rateb_voice_catalog_all(bool $includeSawtak = true): array
{
    $overrides = rateb_voice_catalog_load_overrides()['voices'];
    $base = rateb_voice_catalog_static_base();
    if ($includeSawtak) {
        $base = array_merge($base, rateb_voice_catalog_sawtak_entries());
    }
    $seen = [];
    $out = [];
    foreach ($base as $voice) {
        if (!is_array($voice)) {
            continue;
        }
        $id = (string) ($voice['id'] ?? '');
        if ($id === '' || isset($seen[$id])) {
            continue;
        }
        $seen[$id] = true;
        $out[] = rateb_voice_catalog_apply_override($voice, $overrides);
    }

    return $out;
}

/**
 * Voices visible to customers for a source + gender.
 *
 * @return list<array<string,mixed>>
 */
function rateb_voice_catalog_for_customer(string $source, string $gender, bool $includeSawtak = true): array
{
    $source = rateb_voice_catalog_normalize_source($source);
    $gender = rateb_voice_catalog_normalize_gender($gender);
    $out = [];
    foreach (rateb_voice_catalog_all($includeSawtak) as $voice) {
        if (!(bool) ($voice['customer_visible'] ?? true)) {
            continue;
        }
        if (!(bool) ($voice['enabled'] ?? true)) {
            continue;
        }
        // Customers only see genuinely ready voices (e.g. hide Namaa while status is setup / قيد التجهيز).
        if (!(bool) ($voice['available'] ?? false) || (string) ($voice['status'] ?? '') !== 'ready') {
            continue;
        }
        if ($source !== '' && (string) ($voice['source'] ?? '') !== $source) {
            continue;
        }
        if ($gender !== '' && rateb_voice_catalog_normalize_gender($voice['gender'] ?? '') !== $gender) {
            continue;
        }
        $out[] = $voice;
    }

    return $out;
}

/** @return array<string,mixed>|null */
function rateb_voice_catalog_find(string $voiceId, bool $includeSawtak = true): ?array
{
    $voiceId = preg_replace('/[^a-zA-Z0-9_\-.]/', '', $voiceId) ?? '';
    if ($voiceId === '') {
        return null;
    }
    foreach (rateb_voice_catalog_all($includeSawtak) as $voice) {
        if ((string) ($voice['id'] ?? '') === $voiceId) {
            return $voice;
        }
    }

    return null;
}

/**
 * Validate customer selection. Never remaps to another voice/gender/provider.
 *
 * @return array{ok:bool,code:string,voice:?array<string,mixed>,error:string}
 */
function rateb_voice_catalog_validate_selection(string $source, string $gender, string $voiceId, bool $includeSawtak = true): array
{
    $source = rateb_voice_catalog_normalize_source($source);
    $gender = rateb_voice_catalog_normalize_gender($gender);
    $voiceId = preg_replace('/[^a-zA-Z0-9_\-.]/', '', $voiceId) ?? '';
    $arabic = function_exists('ui_language') && ui_language() === 'ar';
    if ($source === '') {
        return ['ok' => false, 'code' => 'source', 'voice' => null, 'error' => $arabic ? 'اختر مصدر الصوت: رَتِّب أو مزود خارجي.' : 'Choose a voice source: RATEB or external provider.'];
    }
    if ($gender === '') {
        return ['ok' => false, 'code' => 'gender', 'voice' => null, 'error' => $arabic ? 'اختر الجنس: ذكر أو أنثى.' : 'Choose a gender: Male or Female.'];
    }
    if ($voiceId === '') {
        return ['ok' => false, 'code' => 'voice', 'voice' => null, 'error' => $arabic ? 'اختر صوتاً من القائمة.' : 'Choose a voice from the list.'];
    }
    $voice = rateb_voice_catalog_find($voiceId, $includeSawtak);
    if ($voice === null) {
        return ['ok' => false, 'code' => 'unknown_voice', 'voice' => null, 'error' => $arabic ? 'الصوت غير موجود في الكتالوج.' : 'Voice is not in the catalog.'];
    }
    if (!(bool) ($voice['enabled'] ?? true) || !(bool) ($voice['customer_visible'] ?? true)) {
        return ['ok' => false, 'code' => 'voice_disabled', 'voice' => $voice, 'error' => $arabic ? 'هذا الصوت غير متاح للعملاء.' : 'This voice is not available to customers.'];
    }
    if ((string) ($voice['source'] ?? '') !== $source) {
        return ['ok' => false, 'code' => 'source_mismatch', 'voice' => $voice, 'error' => $arabic ? 'الصوت لا يطابق المصدر المختار. لن نبدّل المصدر تلقائياً.' : 'Voice does not match the selected source. Source will not be changed automatically.'];
    }
    if (rateb_voice_catalog_normalize_gender($voice['gender'] ?? '') !== $gender) {
        return ['ok' => false, 'code' => 'gender_mismatch', 'voice' => $voice, 'error' => $arabic ? 'الصوت لا يطابق الجنس المختار. لن نبدّل الجنس تلقائياً.' : 'Voice does not match the selected gender. Gender will not be changed automatically.'];
    }
    if (!(bool) ($voice['available'] ?? false)) {
        $provider = (string) ($voice['provider'] ?? '');
        return [
            'ok' => false,
            'code' => 'voice_unavailable',
            'voice' => $voice,
            'error' => $arabic
                ? ('الصوت غير متاح حالياً (المزود: ' . $provider . '). لن نستخدم صوتاً بديلاً تلقائياً.')
                : ('Voice is unavailable right now (provider: ' . $provider . '). No alternate voice will be used automatically.'),
        ];
    }

    return ['ok' => true, 'code' => '', 'voice' => $voice, 'error' => ''];
}

/**
 * @return list<array{id:string,label:string}>
 */
function rateb_voice_catalog_sources(bool $arabic = false): array
{
    return [
        ['id' => 'rateb', 'label' => $arabic ? 'أصوات رَتِّب المدمجة' : 'RATEB built-in voices'],
        ['id' => 'external', 'label' => $arabic ? 'أصوات مزود خارجي' : 'External provider voices'],
    ];
}

function rateb_store_voice_script(int $campaignId, string $script): void
{
    $pdo = db();
    $pdo->prepare("DELETE FROM campaign_outputs WHERE campaign_id = ? AND output_type = 'voice_script'")->execute([$campaignId]);
    $pdo->prepare("INSERT INTO campaign_outputs (campaign_id, output_type, content, approval_status) VALUES (?, 'voice_script', ?, 'draft')")->execute([$campaignId, $script]);
}

/** @param array<string,mixed> $selection */
function rateb_store_voice_selection(int $campaignId, array $selection): void
{
    $pdo = db();
    $payload = json_encode([
        'id' => (string) ($selection['id'] ?? ''),
        'provider' => (string) ($selection['provider'] ?? ''),
        'provider_voice_id' => (string) ($selection['provider_voice_id'] ?? ''),
        'name' => (string) ($selection['name'] ?? ''),
        'gender' => (string) ($selection['gender'] ?? ''),
        'source' => (string) ($selection['source'] ?? ''),
        'dialect' => (string) ($selection['dialect'] ?? ''),
        'saved_at' => gmdate('c'),
    ], JSON_UNESCAPED_UNICODE);
    if ($payload === false) {
        return;
    }
    $pdo->prepare("DELETE FROM campaign_outputs WHERE campaign_id = ? AND output_type = 'voice_selection'")->execute([$campaignId]);
    $pdo->prepare("INSERT INTO campaign_outputs (campaign_id, output_type, content, approval_status) VALUES (?, 'voice_selection', ?, 'draft')")->execute([$campaignId, $payload]);
}

/** @return array<string,mixed>|null */
function rateb_load_voice_selection(int $campaignId): ?array
{
    $stmt = db()->prepare("SELECT content FROM campaign_outputs WHERE campaign_id = ? AND output_type = 'voice_selection' ORDER BY id DESC LIMIT 1");
    $stmt->execute([$campaignId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        return null;
    }
    $decoded = json_decode((string) ($row['content'] ?? ''), true);
    if (!is_array($decoded) || trim((string) ($decoded['id'] ?? '')) === '') {
        return null;
    }

    return $decoded;
}
