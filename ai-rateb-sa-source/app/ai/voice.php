<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../media/library.php';
require_once __DIR__ . '/../plans.php';
require_once __DIR__ . '/voice-env.php';
require_once __DIR__ . '/sawtak.php';
require_once __DIR__ . '/easyvoice.php';
require_once __DIR__ . '/namaa.php';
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

$campaign = media_owned_campaign((int) ($_POST['campaign_id'] ?? 0));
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
$wanted = (string) ($_POST['voice'] ?? '');
$autoRequested = ($wanted === '' || $wanted === 'auto');
if ($autoRequested) {
    // Prefer usable EasyVoice when NAMAA host is not configured — never pretend NAMAA works.
    $wanted = rateb_voice_auto_default_id();
}
$namaaVoice = rateb_namaa_find($wanted);
$easyvoiceVoice = $namaaVoice === null ? rateb_easyvoice_find($wanted) : null;
$useNamaa = $namaaVoice !== null;
$useEasyvoice = !$useNamaa && $easyvoiceVoice !== null && rateb_easyvoice_configured();
$selected = $useNamaa ? $namaaVoice : ($useEasyvoice ? $easyvoiceVoice : rateb_sawtak_find($wanted));
$voiceStatus = (string) ($selected['status'] ?? '');
if ($selected === null) {
    http_response_code(422);
    echo json_encode(['error' => ui_language() === 'ar' ? 'اختر صوتاً جاهزاً من الكتالوج.' : 'Choose a ready voice from the catalog.', 'code' => 'invalid', 'state' => 'failed'], JSON_UNESCAPED_UNICODE);
    exit;
}
// NAMAA is the target provider: never silently fall back to EasyVoice/Sawtak.
if ($useNamaa) {
    if (!rateb_namaa_configured()) {
        http_response_code(503);
        echo json_encode([
            'error' => ui_language() === 'ar'
                ? 'صوت ناما السعودي هو المزود المستهدف، ويحتاج خادم استدلال مخصّص. غير مفعّل حالياً، ولن نستخدم مزوداً بديلاً تلقائياً.'
                : 'NAMAA Saudi voice is the target provider and needs a dedicated inference host. It is not enabled, and no alternate provider will be used automatically.',
            'code' => 'namaa_not_configured',
            'state' => 'unavailable',
            'provider' => 'namaa',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
} elseif ($voiceStatus !== '' && $voiceStatus !== 'ready') {
    http_response_code(422);
    echo json_encode(['error' => ui_language() === 'ar' ? 'اختر صوتاً جاهزاً من الكتالوج.' : 'Choose a ready voice from the catalog.', 'code' => 'invalid', 'state' => 'failed'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (!$useNamaa && !$useEasyvoice && $sawtakKey === '') {
    http_response_code(503);
    echo json_encode(['error' => ui_language() === 'ar' ? 'توليد الكلام يحتاج مزود صوت مُعدّ على الخادم.' : 'Speech generation needs a configured voice provider on the server.', 'code' => 'not_configured', 'state' => 'unavailable'], JSON_UNESCAPED_UNICODE);
    exit;
}
$script = $spoken;
$userId = (int) $_SESSION['user_id'];

// NAMAA dedicated inference — no RATEB debit here; no demo Space; no EasyVoice fallback.
if ($useNamaa) {
    $ttsInput = rateb_tts_normalize_pronunciation($script);
    $speech = rateb_namaa_speech($ttsInput);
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
    echo json_encode([
        'ok' => true,
        'state' => 'ready',
        'provider' => 'namaa',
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
        $speech = rateb_easyvoice_speech($ttsInput, $voiceId, 'mp3', $deliverySpeed, [
            'ev_tone' => (string) $ad['ev_tone'],
            'ev_volume_db' => (float) $ad['ev_volume_db'],
            'prepare_delivery' => false,
        ]);
        // One immediate retry of the SAME voice id only — never silently swap ar_m1↔ar_f1.
        if ((!$speech['ok'] || $speech['bytes'] === '') && ($speech['error'] ?? '') !== 'quota') {
            $speech = rateb_easyvoice_speech($ttsInput, $voiceId, 'mp3', $deliverySpeed, [
                'ev_tone' => (string) $ad['ev_tone'],
                'ev_volume_db' => (float) $ad['ev_volume_db'],
                'prepare_delivery' => false,
            ]);
        }
    }
    // Auto mode only: independent Sawtak provider failover (explicit voice id in response).
    if ((!$speech['ok'] || $speech['bytes'] === '') && !empty($autoRequested) && $sawtakKey !== '') {
        $wanted = rateb_voice_sawtak_auto_fallback_id();
        $selected = rateb_sawtak_find($wanted);
        if ($selected === null) {
            http_response_code(502);
            echo json_encode(['error' => rateb_ui_error('voice_provider'), 'code' => 'voice_provider', 'state' => 'failed'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $useEasyvoice = false;
        $GLOBALS['rateb_voice_failover'] = [
            'from' => 'easyvoice:' . $voiceId,
            'to' => 'sawtak:' . $wanted,
            'reason' => $quotaOk ? (string) ($speech['error'] ?? 'provider') : 'easyvoice_quota',
        ];
    } elseif (!$speech['ok'] || $speech['bytes'] === '') {
        http_response_code($quotaOk ? 502 : 503);
        echo json_encode([
            'error' => $quotaOk
                ? rateb_ui_error('voice_provider')
                : (ui_language() === 'ar' ? 'حصة EasyVoice المجانية غير متاحة حالياً.' : 'EasyVoice free quota is not available right now.'),
            'code' => $quotaOk ? 'voice_provider' : 'easyvoice_quota',
            'state' => 'unavailable',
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
        echo json_encode([
            'ok' => true,
            'state' => 'ready',
            'provider' => 'easyvoice',
            'voice_id' => $voiceId,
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
if ($audio !== false && $http >= 200 && $http < 300 && substr((string) $audio, 0, 4) === 'RIFF') {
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

$payloadOut = [
    'ok' => true,
    'state' => 'ready',
    'provider' => 'sawtak',
    'voice_id' => (string) ($selected['id'] ?? ''),
    'redirect' => '/campaign.php?id=' . (int) $campaign['id'] . '&play=1#voice',
];
if (!empty($GLOBALS['rateb_voice_failover']) && is_array($GLOBALS['rateb_voice_failover'])) {
    $payloadOut['failover'] = $GLOBALS['rateb_voice_failover'];
}
echo json_encode($payloadOut, JSON_UNESCAPED_UNICODE);

function rateb_store_voice_script(int $campaignId, string $script): void
{
    $pdo = db();
    $pdo->prepare("DELETE FROM campaign_outputs WHERE campaign_id = ? AND output_type = 'voice_script'")->execute([$campaignId]);
    $pdo->prepare("INSERT INTO campaign_outputs (campaign_id, output_type, content, approval_status) VALUES (?, 'voice_script', ?, 'draft')")->execute([$campaignId, $script]);
}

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
