<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../media/library.php';
require_once __DIR__ . '/../plans.php';
require_once __DIR__ . '/../campaign/approval-billing.php';
require_once __DIR__ . '/voice-env.php';
require_once __DIR__ . '/voice-catalog.php';
require_once __DIR__ . '/sawtak.php';
require_once __DIR__ . '/easyvoice.php';
require_once __DIR__ . '/namaa.php';
require_once __DIR__ . '/hamsa.php';
require_once __DIR__ . '/tts-pronunciation.php';
require_login();
header('Content-Type: application/json; charset=utf-8');
rateb_feature_require('feature_ai_voice');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => ui_language() === 'ar' ? 'الطريقة غير مسموحة.' : 'Method not allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}
$csrf = (string) ($_POST['csrf'] ?? $_POST['csrf_token'] ?? '');
$expected = (string) ($_SESSION['csrf_token'] ?? $_SESSION['csrf'] ?? '');
check_csrf();
session_write_close();

$userId = (int) $_SESSION['user_id'];
$lockCheck = rateb_campaign_lock_for_generation(db(), (int) ($_POST['campaign_id'] ?? 0), $userId);
if (!$lockCheck['ok']) {
    if ($lockCheck['code'] === 'not_found') {
        http_response_code(404);
        exit('Campaign not found.');
    }
    http_response_code(409);
    echo json_encode(['error' => ui_language() === 'ar' ? 'الحملة معتمدة أو مغلقة.' : 'Campaign is approved or closed.', 'code' => 'campaign_closed', 'state' => 'failed'], JSON_UNESCAPED_UNICODE);
    exit;
}
$campaign = $lockCheck['campaign'];
$decision = rateb_output_language(db(), $campaign);
$lang = $decision['speech'] === 'ar' ? 'ar' : 'en';
$script = rateb_voice_script(db(), (int) $campaign['id'], $lang);
if ($script === '') {
    http_response_code(409);
    echo json_encode(['error' => rateb_ui_error('voice_locked'), 'code' => 'voice_locked', 'state' => 'failed'], JSON_UNESCAPED_UNICODE);
    exit;
}
$tone = (string) ($_POST['tone'] ?? 'corporate');
if (!in_array($tone, ['enthusiastic', 'corporate', 'soft'], true)) {
    $tone = 'corporate';
}
$tempo = match ($tone) {
    // Used only by providers that honor native speed (not Hamsa post-stretch).
    'enthusiastic' => 1.12,
    'soft' => 0.96,
    default => 1.0,
};
$spoken = trim(mb_substr($script, 0, 600));
if (!rateb_voice_text_is_arabic($spoken)) {
    http_response_code(422);
    echo json_encode(['error' => rateb_ui_error('voice_english'), 'code' => 'voice_english', 'state' => 'unavailable'], JSON_UNESCAPED_UNICODE);
    exit;
}

$ai = require __DIR__ . '/../../config/ai.php';
$sawtakKey = trim((string) ($ai['sawtak_api_key'] ?? ''));
if ($sawtakKey === '') {
    $sawtakKey = rateb_voice_env('SAWTAK_API_KEY');
}
$wantedGender = rateb_voice_catalog_normalize_gender($_POST['gender'] ?? '');
$wantedSource = rateb_voice_catalog_normalize_source($_POST['voice_source'] ?? $_POST['source'] ?? '');
$wanted = preg_replace('/[^a-zA-Z0-9_\-.]/', '', (string) ($_POST['voice'] ?? '')) ?? '';
$storedSelection = rateb_load_voice_selection((int) $campaign['id']);
// Retries must keep the locked voice/gender/source — never silently switch.
if (is_array($storedSelection)) {
    $lockedId = (string) ($storedSelection['id'] ?? '');
    if ($wanted === '' || $wanted === 'auto' || $wanted === $lockedId) {
        $wanted = $lockedId !== '' ? $lockedId : $wanted;
        if ($wantedGender === '' && isset($storedSelection['gender'])) {
            $wantedGender = rateb_voice_catalog_normalize_gender($storedSelection['gender']);
        }
        if ($wantedSource === '' && isset($storedSelection['source'])) {
            $wantedSource = rateb_voice_catalog_normalize_source($storedSelection['source']);
        }
    }
}
if ($wanted === '' || $wanted === 'auto') {
    http_response_code(422);
    echo json_encode([
        'error' => ui_language() === 'ar' ? 'اختر صوتاً من الكتالوج. لن نختار بديلاً تلقائياً.' : 'Choose a voice from the catalog. No automatic substitute will be chosen.',
        'code' => 'voice_required',
        'state' => 'failed',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($wantedSource === '') {
    $guess = rateb_voice_catalog_find($wanted, true);
    $wantedSource = rateb_voice_catalog_normalize_source($guess['source'] ?? '');
}
$validated = rateb_voice_catalog_validate_selection($wantedSource, $wantedGender, $wanted, true);
if (!$validated['ok'] || !is_array($validated['voice'] ?? null)) {
    $code = (string) ($validated['code'] ?? 'invalid');
    $http = in_array($code, ['voice_unavailable', 'hamsa_not_configured', 'namaa_not_configured'], true) ? 503 : 422;
    http_response_code($http);
    echo json_encode([
        'error' => (string) ($validated['error'] ?? (ui_language() === 'ar' ? 'اختر صوتاً جاهزاً من الكتالوج.' : 'Choose a ready voice from the catalog.')),
        'code' => $code !== '' ? $code : 'invalid',
        'state' => $http === 503 ? 'unavailable' : 'failed',
        'requested_gender' => $wantedGender,
        'requested_source' => $wantedSource,
        'voice_id' => $wanted,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
$selected = $validated['voice'];
$selectedGender = rateb_voice_catalog_normalize_gender($selected['gender'] ?? '');
$provider = strtolower((string) ($selected['provider'] ?? ''));
$useHamsa = $provider === 'hamsa';
$useNamaa = $provider === 'namaa';
$useEasyvoice = $provider === 'easyvoice';
$useSawtak = $provider === 'sawtak';
if (is_array($storedSelection)) {
    $lockedId = (string) ($storedSelection['id'] ?? '');
    $lockedGender = rateb_voice_catalog_normalize_gender($storedSelection['gender'] ?? '');
    if ($lockedId !== '' && (string) ($selected['id'] ?? '') !== $lockedId) {
        http_response_code(409);
        echo json_encode([
            'error' => ui_language() === 'ar'
                ? 'هذه الحملة مقفلة على صوت محفوظ. أعد التوليد بنفس الصوت أو احذف التسجيل أولاً.'
                : 'This campaign is locked to a saved voice. Retry with the same voice or delete the recording first.',
            'code' => 'voice_locked_selection',
            'state' => 'failed',
            'locked_voice_id' => $lockedId,
            'locked_gender' => $lockedGender,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
if ($useSawtak && $sawtakKey === '') {
    http_response_code(503);
    echo json_encode([
        'error' => ui_language() === 'ar' ? 'مزود صوتَك غير مُعد على الخادم. لن نستخدم مزوداً بديلاً تلقائياً.' : 'Sawtak is not configured on the server. No alternate provider will be used automatically.',
        'code' => 'sawtak_not_configured',
        'state' => 'unavailable',
        'provider' => 'sawtak',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
if (!$useHamsa && !$useNamaa && !$useEasyvoice && !$useSawtak) {
    http_response_code(503);
    echo json_encode(['error' => ui_language() === 'ar' ? 'توليد الكلام يحتاج مزود صوت مُعدّ على الخادم.' : 'Speech generation needs a configured voice provider on the server.', 'code' => 'not_configured', 'state' => 'unavailable'], JSON_UNESCAPED_UNICODE);
    exit;
}
$script = $spoken;
$userId = (int) $_SESSION['user_id'];

// Hamsa approved Saudi advertising voices — company API credits only; no customer point debit here.
if ($useHamsa) {
    $providerVoiceId = (string) ($selected['provider_voice_id'] ?? '');
    $ttsInput = rateb_tts_normalize_pronunciation($script);
    // Native Hamsa emotion (excited/happy) — never fake energy with atempo.
    $hamsaEmotion = rateb_hamsa_emotion_for_tone($tone);
    $hamsaAttempt1 = rateb_new_provider_attempt_id('hamsa');
    $speech = rateb_hamsa_speech($ttsInput, $providerVoiceId, [
        'emotion' => $hamsaEmotion,
        'dialect' => (string) ($selected['dialect_code'] ?? 'ksa'),
        'speaker' => (string) ($selected['speaker'] ?? $providerVoiceId),
        'casual' => false,
    ]);
    if ((string) ($speech['error'] ?? '') !== 'not_configured') {
        rateb_record_preview_expense(db(), [
            'user_id' => $userId,
            'campaign_id' => (int) $campaign['id'],
            'stage' => 'voice',
            'provider' => 'hamsa',
            'model' => (string) ($selected['id'] ?? 'hamsa'),
            'units' => 1,
            'seconds' => 30,
            'attempt_status' => (!empty($speech['ok']) && (string) ($speech['bytes'] ?? '') !== '') ? 'succeeded' : 'failed',
            'cost_basis' => 'estimated',
            'idempotency_key' => 'preview_voice:hamsa:' . (int) $campaign['id'] . ':' . $hamsaAttempt1,
        ]);
    }
    // If speaker name 404s, retry once with the voice UUID.
    if (!$speech['ok'] && (string) ($speech['error'] ?? '') === 'voice_not_found' && (string) ($selected['speaker'] ?? '') !== '') {
        $hamsaAttempt2 = rateb_new_provider_attempt_id('hamsa_retry');
        $speech = rateb_hamsa_speech($ttsInput, $providerVoiceId, [
            'emotion' => $hamsaEmotion,
            'dialect' => (string) ($selected['dialect_code'] ?? 'ksa'),
            'speaker' => $providerVoiceId,
            'casual' => false,
        ]);
        if ((string) ($speech['error'] ?? '') !== 'not_configured') {
            rateb_record_preview_expense(db(), [
                'user_id' => $userId,
                'campaign_id' => (int) $campaign['id'],
                'stage' => 'voice',
                'provider' => 'hamsa',
                'model' => (string) ($selected['id'] ?? 'hamsa'),
                'units' => 1,
                'seconds' => 30,
                'attempt_status' => (!empty($speech['ok']) && (string) ($speech['bytes'] ?? '') !== '') ? 'succeeded' : 'failed',
                'cost_basis' => 'estimated',
                'idempotency_key' => 'preview_voice:hamsa:' . (int) $campaign['id'] . ':' . $hamsaAttempt2,
            ]);
        }
    }
    if (!$speech['ok'] || $speech['bytes'] === '') {
        $err = (string) ($speech['error'] ?? 'provider');
        $arabicUi = ui_language() === 'ar';
        $map = [
            'not_configured' => [
                'ar' => 'مفتاح همسة غير مُعد. لن نبدّل إلى صوت أو جنس آخر.',
                'en' => 'Hamsa API key is not configured. No alternate voice or gender will be used.',
                'code' => 'hamsa_not_configured',
                'http' => 503,
            ],
            'unauthorized' => [
                'ar' => 'تعذر التحقق من همسة. لن نبدّل إلى صوت أو جنس آخر.',
                'en' => 'Hamsa authentication failed. No alternate voice or gender will be used.',
                'code' => 'hamsa_unauthorized',
                'http' => 503,
            ],
            'quota' => [
                'ar' => 'رصيد همسة غير كافٍ. لن نبدّل إلى صوت أو جنس آخر.',
                'en' => 'Hamsa credit balance is insufficient. No alternate voice or gender will be used.',
                'code' => 'hamsa_quota',
                'http' => 503,
            ],
            'voice_mismatch' => [
                'ar' => 'همسة أعادت صوتاً مختلفاً عن المطلوب. توقّفنا دون تبديل.',
                'en' => 'Hamsa returned a different voice than requested. Stopped without switching.',
                'code' => 'hamsa_voice_mismatch',
                'http' => 502,
            ],
        ];
        $chosen = $map[$err] ?? [
            'ar' => 'تعذر توليد الصوت عبر همسة بالصوت المختار. لن نبدّل إلى الجنس الآخر.',
            'en' => 'Hamsa speech failed for the selected voice. The opposite gender will not be used.',
            'code' => 'hamsa_provider',
            'http' => 502,
        ];
        http_response_code((int) $chosen['http']);
        echo json_encode([
            'error' => $arabicUi ? $chosen['ar'] : $chosen['en'],
            'code' => $chosen['code'],
            'state' => 'unavailable',
            'provider' => 'hamsa',
            'voice_id' => (string) ($selected['id'] ?? ''),
            'provider_voice_id' => $providerVoiceId,
            'gender' => $selectedGender,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    // Keep Hamsa natural pacing — never time-stretch. “حماسي” is voice character + script, not atempo.
    $ext = stripos($speech['mime'], 'mpeg') !== false || stripos($speech['mime'], 'mp3') !== false ? 'mp3' : 'wav';
    try {
        media_store_bytes(
            $campaign,
            'audio',
            'ai',
            $lang === 'ar' ? ('voiceover-ar.' . $ext) : ('voiceover-en.' . $ext),
            $speech['mime'] !== '' ? $speech['mime'] : 'audio/wav',
            $speech['bytes']
        );
    } catch (Throwable $error) {
        http_response_code(500);
        echo json_encode(['error' => rateb_ui_error('voice_provider'), 'code' => 'voice_provider', 'state' => 'failed'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    rateb_store_voice_script((int) $campaign['id'], $spoken);
    rateb_store_voice_selection((int) $campaign['id'], [
        'id' => (string) ($selected['id'] ?? ''),
        'provider' => 'hamsa',
        'provider_voice_id' => $providerVoiceId,
        'name' => (string) ($selected['name'] ?? ''),
        'gender' => $selectedGender !== '' ? $selectedGender : $wantedGender,
        'source' => 'external',
        'dialect' => (string) ($selected['dialect'] ?? 'saudi-najdi'),
    ]);
    echo json_encode([
        'ok' => true,
        'state' => 'ready',
        'provider' => 'hamsa',
        'voice_id' => (string) ($selected['id'] ?? ''),
        'provider_voice_id' => $providerVoiceId,
        'gender' => $selectedGender !== '' ? $selectedGender : $wantedGender,
        'source' => 'external',
        'redirect' => '/campaign.php?id=' . (int) $campaign['id'] . '&play=1#voice',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// NAMAA dedicated inference — no RATEB debit here; no demo Space; no EasyVoice fallback.
if ($useNamaa) {
    $ttsInput = rateb_tts_normalize_pronunciation($script);
    $namaaAttempt = rateb_new_provider_attempt_id('namaa');
    $speech = rateb_namaa_speech($ttsInput);
    if ((string) ($speech['error'] ?? '') !== 'not_configured') {
        rateb_record_preview_expense(db(), [
            'user_id' => $userId,
            'campaign_id' => (int) $campaign['id'],
            'stage' => 'voice',
            'provider' => 'namaa',
            'model' => 'namaa',
            'units' => 1,
            'seconds' => 30,
            'attempt_status' => (!empty($speech['ok']) && (string) ($speech['bytes'] ?? '') !== '') ? 'succeeded' : 'failed',
            'cost_basis' => 'estimated',
            'idempotency_key' => 'preview_voice:namaa:' . (int) $campaign['id'] . ':' . $namaaAttempt,
        ]);
    }
    if (!$speech['ok'] || $speech['bytes'] === '') {
        $err = (string) ($speech['error'] ?? 'provider');
        $arabic = ui_language() === 'ar';
        $map = [
            'quota' => [
                'ar' => 'حصة ZeroGPU اليومية لناما ممتلئة حالياً. حاول لاحقاً. لم يُستخدم مزود بديل.',
                'en' => 'NAMAA ZeroGPU daily quota is exhausted. Try later. No alternate provider was used.',
                'code' => 'namaa_quota',
                'http' => 503,
            ],
            'queue' => [
                'ar' => 'طابور ناما غير متاح حالياً. حاول لاحقاً. لم يُستخدم مزود بديل.',
                'en' => 'NAMAA queue is unavailable right now. Try later. No alternate provider was used.',
                'code' => 'namaa_queue',
                'http' => 503,
            ],
            'unauthorized' => [
                'ar' => 'تعذر التحقق من خادم ناما. لم يُستخدم مزود بديل.',
                'en' => 'NAMAA authentication failed. No alternate provider was used.',
                'code' => 'namaa_unauthorized',
                'http' => 503,
            ],
        ];
        $chosen = $map[$err] ?? [
            'ar' => 'تعذر توليد الصوت عبر ناما. لم يُستخدم مزود بديل.',
            'en' => 'NAMAA speech failed. No alternate provider was used.',
            'code' => 'namaa_provider',
            'http' => 502,
        ];
        http_response_code((int) $chosen['http']);
        echo json_encode([
            'error' => $arabic ? $chosen['ar'] : $chosen['en'],
            'code' => $chosen['code'],
            'state' => 'unavailable',
            'provider' => 'namaa',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $ext = stripos($speech['mime'], 'mpeg') !== false || stripos($speech['mime'], 'mp3') !== false ? 'mp3' : 'wav';
    try {
        media_store_bytes(
            $campaign,
            'audio',
            'ai',
            $lang === 'ar' ? ('voiceover-ar.' . $ext) : ('voiceover-en.' . $ext),
            $speech['mime'] !== '' ? $speech['mime'] : 'audio/wav',
            $speech['bytes']
        );
    } catch (Throwable $error) {
        http_response_code(500);
        echo json_encode(['error' => rateb_ui_error('voice_provider'), 'code' => 'voice_provider', 'state' => 'failed'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    rateb_store_voice_script((int) $campaign['id'], $spoken);
    rateb_store_voice_selection((int) $campaign['id'], [
        'id' => (string) ($selected['id'] ?? ''),
        'provider' => 'namaa',
        'provider_voice_id' => (string) ($selected['provider_voice_id'] ?? $selected['id'] ?? ''),
        'name' => (string) ($selected['name'] ?? ''),
        'gender' => $selectedGender !== '' ? $selectedGender : $wantedGender,
        'source' => 'rateb',
        'dialect' => (string) ($selected['dialect'] ?? 'saudi-najdi'),
    ]);
    echo json_encode([
        'ok' => true,
        'state' => 'ready',
        'provider' => 'namaa',
        'voice_id' => (string) ($selected['id'] ?? ''),
        'gender' => $selectedGender !== '' ? $selectedGender : $wantedGender,
        'source' => 'rateb',
        'redirect' => '/campaign.php?id=' . (int) $campaign['id'] . '&play=1#voice',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// EasyVoice Free path: only when the user explicitly selected an EasyVoice voice.
if ($useEasyvoice) {
    // Pronunciation + delivery markup apply to EasyVoice input only — approved copy unchanged.
    $ttsInput = rateb_tts_normalize_pronunciation($script);
    $ttsInput = rateb_easyvoice_prepare_delivery_input($ttsInput);
    $usage = rateb_easyvoice_get_usage();
    $need = mb_strlen($ttsInput, 'UTF-8');
    $quotaOk = $usage['ok']
        && (string) ($usage['plan'] ?? '') === 'free'
        && (int) ($usage['limit'] ?? 0) === 5000
        && (int) ($usage['remaining'] ?? 0) >= $need
        && $need <= 5000;
    $voiceId = (string) $selected['id'];
    $speech = ['ok' => false, 'bytes' => '', 'mime' => '', 'error' => 'quota'];
    if ($quotaOk) {
        // Advertising delivery: moderately faster than flat corporate 1.0; keep UI tempo as a floor.
        $ad = rateb_easyvoice_ad_delivery_defaults();
        $deliverySpeed = max((float) $ad['speed'], (float) $tempo);
        $evAttempt1 = rateb_new_provider_attempt_id('easyvoice');
        $speech = rateb_easyvoice_speech($ttsInput, $voiceId, 'mp3', $deliverySpeed, [
            'ev_tone' => (string) $ad['ev_tone'],
            'ev_volume_db' => (float) $ad['ev_volume_db'],
            'prepare_delivery' => false,
        ]);
        rateb_record_preview_expense(db(), [
            'user_id' => $userId,
            'campaign_id' => (int) $campaign['id'],
            'stage' => 'voice',
            'provider' => 'easyvoice',
            'model' => $voiceId,
            'units' => 1,
            'seconds' => 30,
            'attempt_status' => (!empty($speech['ok']) && (string) ($speech['bytes'] ?? '') !== '') ? 'succeeded' : 'failed',
            'cost_basis' => 'estimated',
            'idempotency_key' => 'preview_voice:easyvoice:' . (int) $campaign['id'] . ':' . $evAttempt1,
        ]);
        // One immediate retry of the SAME voice id only — never silently swap ar_m1↔ar_f1.
        if ((!$speech['ok'] || $speech['bytes'] === '') && ($speech['error'] ?? '') !== 'quota') {
            $evAttempt2 = rateb_new_provider_attempt_id('easyvoice_retry');
            $speech = rateb_easyvoice_speech($ttsInput, $voiceId, 'mp3', $deliverySpeed, [
                'ev_tone' => (string) $ad['ev_tone'],
                'ev_volume_db' => (float) $ad['ev_volume_db'],
                'prepare_delivery' => false,
            ]);
            rateb_record_preview_expense(db(), [
                'user_id' => $userId,
                'campaign_id' => (int) $campaign['id'],
                'stage' => 'voice',
                'provider' => 'easyvoice',
                'model' => $voiceId,
                'units' => 1,
                'seconds' => 30,
                'attempt_status' => (!empty($speech['ok']) && (string) ($speech['bytes'] ?? '') !== '') ? 'succeeded' : 'failed',
                'cost_basis' => 'estimated',
                'idempotency_key' => 'preview_voice:easyvoice:' . (int) $campaign['id'] . ':' . $evAttempt2,
            ]);
        }
    }
    // No provider/voice failover: customer selection is binding.
    if (!$speech['ok'] || $speech['bytes'] === '') {
        http_response_code($quotaOk ? 502 : 503);
        echo json_encode([
            'error' => $quotaOk
                ? rateb_ui_error('voice_provider')
                : (ui_language() === 'ar' ? 'حصة EasyVoice المجانية غير متاحة حالياً. لن نبدّل إلى مزود أو صوت آخر.' : 'EasyVoice free quota is not available right now. No alternate provider or voice will be used.'),
            'code' => $quotaOk ? 'voice_provider' : 'easyvoice_quota',
            'state' => 'unavailable',
            'voice_id' => $voiceId,
            'provider' => 'easyvoice',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    } else {
        try {
            media_store_bytes(
                $campaign,
                'audio',
                'ai',
                $lang === 'ar' ? 'voiceover-ar.mp3' : 'voiceover-en.mp3',
                $speech['mime'] !== '' ? $speech['mime'] : 'audio/mpeg',
                $speech['bytes']
            );
        } catch (Throwable $error) {
            http_response_code(500);
            echo json_encode(['error' => rateb_ui_error('voice_provider'), 'code' => 'voice_provider', 'state' => 'failed'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        rateb_store_voice_script((int) $campaign['id'], $spoken);
        rateb_store_voice_selection((int) $campaign['id'], [
            'id' => $voiceId,
            'provider' => 'easyvoice',
            'provider_voice_id' => (string) ($selected['provider_voice_id'] ?? $voiceId),
            'name' => (string) ($selected['name'] ?? $voiceId),
            'gender' => $selectedGender !== '' ? $selectedGender : $wantedGender,
            'source' => 'external',
            'dialect' => (string) ($selected['dialect'] ?? 'msa'),
        ]);
        echo json_encode([
            'ok' => true,
            'state' => 'ready',
            'provider' => 'easyvoice',
            'voice_id' => $voiceId,
            'gender' => $selectedGender !== '' ? $selectedGender : $wantedGender,
            'source' => 'external',
            'redirect' => '/campaign.php?id=' . (int) $campaign['id'] . '&play=1#voice',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

rateb_reservation_sweep(db(), $userId, 'voice', 'saudi_voice', rateb_voice_reservation_max_age());
$gate = rateb_usage_begin(db(), $userId, (int) $campaign['id'], 'voice');
if (!$gate['ok']) {
    rateb_deny((string) $gate['code']);
}
session_write_close();

$payload = json_encode([
    'model' => 'arabic-tts-1',
    'input' => $script,
    'voice' => (string) $selected['id'],
    'response_format' => 'wav',
], JSON_UNESCAPED_UNICODE);
$sawtakAttempt = rateb_new_provider_attempt_id('sawtak');
$ch = curl_init('https://api.sawtakarabi.ai/v1/audio/speech');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $sawtakKey],
    CURLOPT_POSTFIELDS => $payload,
    CURLOPT_TIMEOUT => 55,
    CURLOPT_CONNECTTIMEOUT => 8,
]);
$audio = curl_exec($ch);
$http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
$sawtakValidRiff = $audio !== false && $http >= 200 && $http < 300 && substr((string) $audio, 0, 4) === 'RIFF';
rateb_record_preview_expense(db(), [
    'user_id' => $userId,
    'campaign_id' => (int) $campaign['id'],
    'usage_id' => (int) $gate['id'],
    'stage' => 'voice',
    'provider' => 'sawtak',
    'model' => (string) ($selected['id'] ?? 'sawtak'),
    'units' => 1,
    'seconds' => 30,
    'attempt_status' => $sawtakValidRiff ? 'succeeded' : (($http >= 200 && $http < 300) ? 'rejected' : 'failed'),
    'cost_basis' => 'estimated',
    'idempotency_key' => 'preview_voice:sawtak:' . (int) $campaign['id'] . ':' . $sawtakAttempt,
    'metadata' => ['http' => $http],
]);
if ($sawtakValidRiff) {
    try {
        $faster = rateb_speed_wav((string) $audio, $tempo);
        if ($faster === null) {
            $faster = rateb_wav_faster((string) $audio, $tempo);
        }
        if ($faster !== null) {
            $audio = $faster;
        }
    } catch (Throwable $error) {
        $audio = rateb_wav_faster((string) $audio, $tempo) ?? $audio;
    }
}
if ($audio === false || $http < 200 || $http >= 300 || substr((string) $audio, 0, 4) !== 'RIFF') {
    $decoded = json_decode((string) $audio, true);
    $errorCode = is_array($decoded) ? (string) ($decoded['error']['code'] ?? '') : '';
    rateb_reservation_settle(db(), (int) $gate['id'], $userId, 'failed', 'saudi_voice');
    if ($errorCode === 'model_terms_required') {
        http_response_code(403);
        echo json_encode(['error' => rateb_ui_error('voice_terms'), 'code' => 'voice_terms', 'state' => 'failed'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    http_response_code(502);
    echo json_encode(['error' => rateb_ui_error('voice_provider'), 'code' => 'voice_provider', 'state' => 'failed'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    media_store_bytes(
        $campaign,
        'audio',
        'ai',
        $lang === 'ar' ? 'voiceover-ar.wav' : 'voiceover-en.wav',
        'audio/wav',
        (string) $audio
    );
} catch (Throwable $error) {
    rateb_reservation_settle(db(), (int) $gate['id'], $userId, 'failed', 'saudi_voice');
    http_response_code(500);
    echo json_encode(['error' => rateb_ui_error('voice_provider'), 'code' => 'voice_provider', 'state' => 'failed'], JSON_UNESCAPED_UNICODE);
    exit;
}
rateb_reservation_settle(db(), (int) $gate['id'], $userId, 'completed', 'saudi_voice');
rateb_store_voice_script((int) $campaign['id'], $spoken);
rateb_store_voice_selection((int) $campaign['id'], [
    'id' => (string) ($selected['id'] ?? ''),
    'provider' => 'sawtak',
    'provider_voice_id' => (string) ($selected['provider_voice_id'] ?? $selected['id'] ?? ''),
    'name' => (string) ($selected['name'] ?? ''),
    'gender' => $selectedGender !== '' ? $selectedGender : $wantedGender,
    'source' => 'external',
    'dialect' => (string) ($selected['dialect'] ?? ''),
]);

echo json_encode([
    'ok' => true,
    'state' => 'ready',
    'provider' => 'sawtak',
    'voice_id' => (string) ($selected['id'] ?? ''),
    'gender' => $selectedGender !== '' ? $selectedGender : $wantedGender,
    'source' => 'external',
    'redirect' => '/campaign.php?id=' . (int) $campaign['id'] . '&play=1#voice',
], JSON_UNESCAPED_UNICODE);

function rateb_speed_wav(string $audio, float $tempo): ?string
{
    $ffmpeg = '';
    foreach (['/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg', '/home/admin/bin/ffmpeg'] as $path) {
        if (is_executable($path)) {
            $ffmpeg = $path;
            break;
        }
    }
    if ($ffmpeg === '' || !function_exists('proc_open')) {
        return null;
    }
    $source = tempnam(sys_get_temp_dir(), 'vw');
    $target = tempnam(sys_get_temp_dir(), 'vf');
    if ($source === false || $target === false) {
        return null;
    }
    $wav = $target . '.wav';
    file_put_contents($source, $audio);
    $pipes = [];
    $process = proc_open(
        [$ffmpeg, '-y', '-i', $source, '-filter:a', 'atempo=' . $tempo, '-vn', $wav],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    $faster = null;
    if (is_resource($process)) {
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) === 0 && is_file($wav)) {
            $read = file_get_contents($wav);
            if ($read !== false && substr($read, 0, 4) === 'RIFF') {
                $faster = $read;
            }
        }
    }
    @unlink($source);
    @unlink($target);
    @unlink($wav);
    return $faster;
}

function rateb_wav_faster(string $audio, float $tempo): ?string
{
    if ($tempo <= 1 || substr($audio, 0, 4) !== 'RIFF') {
        return null;
    }
    $offset = 12;
    $length = strlen($audio);
    while ($offset + 24 <= $length) {
        $id = substr($audio, $offset, 4);
        $size = unpack('V', substr($audio, $offset + 4, 4))[1];
        if ($id === 'fmt ' && $size >= 16) {
            $rate = unpack('V', substr($audio, $offset + 12, 4))[1];
            $bytes = unpack('V', substr($audio, $offset + 16, 4))[1];
            if ($rate < 8000 || $rate > 96000) {
                return null;
            }
            $audio = substr_replace($audio, pack('V', (int) round($rate * $tempo)), $offset + 12, 4);
            return substr_replace($audio, pack('V', (int) round($bytes * $tempo)), $offset + 16, 4);
        }
        $step = 8 + $size + ($size % 2);
        if ($step < 8) {
            return null;
        }
        $offset += $step;
    }
    return null;
}
