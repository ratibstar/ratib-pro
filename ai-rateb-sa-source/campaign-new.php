<?php
require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/plans.php';
require_once __DIR__ . '/app/media/library.php';
require_once __DIR__ . '/app/vision.php';
require_once __DIR__ . '/app/idea.php';
require_once __DIR__ . '/app/video/campaign-capacity-gate.php';
require_once __DIR__ . '/app/ai/voice-catalog.php';
require_once __DIR__ . '/app/nav.php';
require_once __DIR__ . '/app/auth/account-state.php';
rateb_block_disabled_session(db());
$userId = (int) ($_SESSION['user_id'] ?? 0);

/** @return array{ok:bool,error:string,voice_source:string,voice_gender:string,voice_id:string} */
function rateb_campaign_new_read_voice(array $from): array
{
    $source = rateb_voice_catalog_normalize_source($from['voice_source'] ?? '');
    $gender = rateb_voice_catalog_normalize_gender($from['gender'] ?? ($from['voice_gender'] ?? ''));
    $voiceId = preg_replace('/[^a-zA-Z0-9_\-.]/', '', (string) ($from['voice'] ?? ($from['voice_id'] ?? ''))) ?? '';
    $check = rateb_voice_catalog_validate_selection($source, $gender, $voiceId, true);
    if (empty($check['ok'])) {
        return ['ok' => false, 'error' => 'voice_required', 'voice_source' => $source, 'voice_gender' => $gender, 'voice_id' => $voiceId];
    }

    return ['ok' => true, 'error' => '', 'voice_source' => $source, 'voice_gender' => $gender, 'voice_id' => $voiceId];
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['draft'])) {
    $path = rateb_draft_path($userId, (string) $_GET['draft']);
    if ($path === null) {
        http_response_code(404);
        exit('Not found.');
    }
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'mp4' => 'video/mp4', 'webm' => 'video/webm'];
    if (!isset($types[$ext])) {
        http_response_code(404);
        exit('Not found.');
    }
    header('Content-Type: ' . $types[$ext]);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
}

$draft = is_array($_SESSION['campaign_draft'] ?? null) ? $_SESSION['campaign_draft'] : [];

if (
    $userId > 0
    && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && !isset($_GET['view'])
    && !isset($_GET['draft'])
    && !isset($_GET['auth'])
    && trim((string) ($draft['idea'] ?? '')) === ''
    && !is_array($draft['extract'] ?? null)
) {
    header('Location: /dashboard?campaign=1');
    exit;
}

if ($userId < 1 && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $pendingIdea = trim((string) ($_POST['idea'] ?? ''));
    if ($pendingIdea !== '') {
        $draft['idea'] = mb_substr($pendingIdea, 0, 2000);
        $_SESSION['campaign_draft'] = $draft;
    }
    header('Location: /campaign-new.php?auth=register');
    exit;
}

if ($userId > 0 && $_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $step = (string) ($_POST['step'] ?? '');
    if ($step === 'understand') {
        // Local snapshot gate before upload processing, Vision analysis, or any provider work.
        $capacity = rateb_campaign_creation_capacity_gate();
        if (empty($capacity['ok'])) {
            if (rateb_campaign_creation_wants_json()) {
                rateb_campaign_creation_deny_response(true);
            }
            $draft['idea'] = mb_substr(trim((string) ($_POST['idea'] ?? '')), 0, 2000);
            $draft['ready'] = false;
            $draft['error'] = 'video_capacity_gate';
            $_SESSION['campaign_draft'] = $draft;
            header('Location: /campaign-new.php');
            exit;
        }
        $idea = trim((string) ($_POST['idea'] ?? ''));
        $draft['language'] = rateb_valid_language((string) ($_POST['campaign_language'] ?? 'auto'));
        $draft['error'] = '';
        $keep = [];
        foreach ((array) ($_POST['keep'] ?? []) as $name) {
            if (rateb_draft_path($userId, (string) $name) !== null) {
                $keep[] = (string) $name;
            }
        }
        $kept = [];
        foreach ((array) ($draft['files'] ?? []) as $file) {
            if (in_array((string) ($file['stored'] ?? ''), $keep, true)) {
                $kept[] = $file;
            }
        }
        rateb_draft_clear($userId, $keep);
        if ($idea === '') {
            $draft['idea'] = '';
            $draft['files'] = $kept;
            $draft['ready'] = false;
            $draft['error'] = 'idea_required';
            $_SESSION['campaign_draft'] = $draft;
            header('Location: /campaign-new.php');
            exit;
        }
        if (mb_strlen($idea) > 2000) {
            $draft['idea'] = mb_substr($idea, 0, 2000);
            $draft['files'] = $kept;
            $draft['ready'] = false;
            $draft['error'] = 'idea_long';
            $_SESSION['campaign_draft'] = $draft;
            header('Location: /campaign-new.php');
            exit;
        }
        $draft['idea'] = $idea;
        $voice = rateb_campaign_new_read_voice($_POST);
        $draft['voice_source'] = $voice['voice_source'];
        $draft['voice_gender'] = $voice['voice_gender'];
        $draft['voice_id'] = $voice['voice_id'];
        if (empty($voice['ok'])) {
            $draft['files'] = $kept;
            $draft['ready'] = false;
            $draft['error'] = $voice['error'];
            $_SESSION['campaign_draft'] = $draft;
            header('Location: /campaign-new.php');
            exit;
        }
        $accepted = rateb_idea_accept_files($userId, rateb_user_plan(db(), $userId), $kept);
        $draft['files'] = $accepted['files'];
        if ($accepted['error'] !== '') {
            $draft['ready'] = false;
            $draft['error'] = $accepted['error'];
            $_SESSION['campaign_draft'] = $draft;
            header('Location: /campaign-new.php');
            exit;
        }
        $draft['extract'] = rateb_read_idea($idea, (string) ($_POST['objective'] ?? ''));
        $draft['answered'] = [];
        $draft['question'] = null;
        $draft['ready'] = false;
        $_SESSION['campaign_draft'] = $draft;
        header('Location: /campaign-new.php?view=reading');
        exit;
    }
    if ($step === 'continue') {
        if (!is_array($draft['extract'] ?? null)) {
            $draft['extract'] = rateb_read_idea((string) ($draft['idea'] ?? ''));
        }
        $gap = rateb_next_gap($draft['extract'], (array) ($draft['answered'] ?? []));
        $draft['question'] = $gap;
        $draft['ready'] = $gap === null && trim((string) ($draft['extract']['product'] ?? '')) !== '';
        $draft['error'] = '';
        $_SESSION['campaign_draft'] = $draft;
        header('Location: /campaign-new.php?view=' . ($draft['ready'] ? 'confirm' : 'ask'));
        exit;
    }
    if ($step === 'answer') {
        if (!is_array($draft['extract'] ?? null)) {
            $draft['extract'] = rateb_read_idea((string) ($draft['idea'] ?? ''));
        }
        $question = (string) ($draft['question'] ?? 'product');
        if (!in_array($question, ['product', 'objective', 'audience'], true)) {
            $question = 'product';
        }
        $value = rateb_idea_clean((string) ($_POST['answer'] ?? ''));
        if ($question === 'product' && ($value === '' || trim((string) ($draft['idea'] ?? '')) === '')) {
            $draft['error'] = 'ask_required';
            $draft['question'] = 'product';
            $_SESSION['campaign_draft'] = $draft;
            header('Location: /campaign-new.php?view=ask');
            exit;
        }
        if (!isset($draft['answered']) || !is_array($draft['answered'])) {
            $draft['answered'] = [];
        }
        $draft['answered'][$question] = true;
        if ($value !== '') {
            $draft['extract'][$question] = $value;
        }
        $gap = rateb_next_gap($draft['extract'], $draft['answered']);
        $draft['question'] = $gap;
        $draft['ready'] = $gap === null && trim((string) ($draft['extract']['product'] ?? '')) !== '';
        $draft['error'] = '';
        $_SESSION['campaign_draft'] = $draft;
        header('Location: /campaign-new.php?view=' . ($draft['ready'] ? 'confirm' : 'ask'));
        exit;
    }
    if ($step === 'drop') {
        $stored = (string) ($_POST['stored'] ?? '');
        $files = [];
        foreach ((array) ($draft['files'] ?? []) as $file) {
            if ((string) ($file['stored'] ?? '') === $stored) {
                $path = rateb_draft_path($userId, $stored);
                if ($path !== null) {
                    @unlink($path);
                }
                continue;
            }
            $files[] = $file;
        }
        $draft['files'] = $files;
        $_SESSION['campaign_draft'] = $draft;
        header('Location: ' . (!empty($draft['ready']) ? '/campaign-new.php?view=confirm' : '/campaign-new.php'));
        exit;
    }
    if ($step === 'revise') {
        $draft['ready'] = false;
        $draft['error'] = '';
        $_SESSION['campaign_draft'] = $draft;
        header('Location: /campaign-new.php');
        exit;
    }
    if ($step === 'confirm') {
        $voice = rateb_campaign_new_read_voice([
            'voice_source' => $draft['voice_source'] ?? '',
            'voice_gender' => $draft['voice_gender'] ?? '',
            'voice_id' => $draft['voice_id'] ?? '',
        ]);
        if (empty($voice['ok'])) {
            $draft['error'] = 'voice_required';
            $_SESSION['campaign_draft'] = $draft;
            header('Location: /campaign-new.php');
            exit;
        }
        try {
            $campaignId = rateb_idea_commit($userId, $draft);
            header('Location: /campaign.php?id=' . $campaignId);
            exit;
        } catch (Throwable $error) {
            $code = $error->getMessage();
            error_log('rateb_idea_commit failed user=' . $userId . ' code=' . $code);
            if ($code === 'voice_required') {
                $draft['error'] = 'voice_required';
            } else {
                $draft['error'] = $code === 'video_capacity_gate' ? 'video_capacity_gate' : 'save_failed';
            }
            $_SESSION['campaign_draft'] = $draft;
            header('Location: /campaign-new.php?view=confirm');
            exit;
        }
    }
    header('Location: /campaign-new.php');
    exit;
}

$view = (string) ($_GET['view'] ?? 'idea');
$answered = is_array($draft['answered'] ?? null) ? $draft['answered'] : [];
$extractPreview = is_array($draft['extract'] ?? null) ? $draft['extract'] : [];
$gap = rateb_next_gap($extractPreview, $answered);
// After a prior save_failed (e.g. temporary video capacity gate), retry commit on
// confirm GET so a refresh recovers without forcing another button click.
if (
    $userId > 0
    && $view === 'confirm'
    && $gap === null
    && !empty($draft['ready'])
    && in_array((string) ($draft['error'] ?? ''), ['save_failed', 'video_capacity_gate'], true)
    && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
) {
    try {
        $campaignId = rateb_idea_commit($userId, $draft);
        header('Location: /campaign.php?id=' . $campaignId);
        exit;
    } catch (Throwable $error) {
        $code = $error->getMessage();
        error_log('rateb_idea_commit retry failed user=' . $userId . ' code=' . $code);
        if ($code === 'voice_required') {
            $draft['error'] = 'voice_required';
        } else {
            $draft['error'] = $code === 'video_capacity_gate' ? 'video_capacity_gate' : 'save_failed';
        }
        $_SESSION['campaign_draft'] = $draft;
    }
}
if ($view === 'confirm' && $gap !== null) {
    $draft['question'] = $gap;
    $view = 'ask';
}
if ($view === 'ask' && $gap === null && !empty($draft['ready'])) {
    $view = 'confirm';
}
if ($view === 'reading' && trim((string) ($draft['idea'] ?? '')) === '') {
    $view = 'idea';
}
if (!in_array($view, ['idea', 'reading', 'ask', 'confirm'], true)) {
    $view = 'idea';
}
$question = (string) ($draft['question'] ?? $gap ?? 'product');
if (!in_array($question, ['product', 'objective', 'audience'], true)) {
    $question = 'product';
}
$error = (string) ($draft['error'] ?? '');
if ($error !== '') {
    unset($_SESSION['campaign_draft']['error']);
}
$arabic = ui_language() === 'ar';
$language = rateb_valid_language((string) ($draft['language'] ?? 'auto'));
$extract = is_array($draft['extract'] ?? null) ? $draft['extract'] : [];
$files = is_array($draft['files'] ?? null) ? $draft['files'] : [];
$imageCount = 0;
$videoCount = 0;
$hasVideo = false;
foreach ($files as $file) {
    if (($file['kind'] ?? '') === 'video') {
        $videoCount++;
        $hasVideo = true;
    } else {
        $imageCount++;
    }
}
$capacityGate = rateb_campaign_creation_capacity_gate();
$videoCapacityOk = !empty($capacityGate['ok']);
$capacityReason = rateb_campaign_capacity_customer_reason($capacityGate, $arabic);
$savedVoiceSource = rateb_voice_catalog_normalize_source($draft['voice_source'] ?? '');
$savedVoiceGender = rateb_voice_catalog_normalize_gender($draft['voice_gender'] ?? '');
$savedVoiceId = preg_replace('/[^a-zA-Z0-9_\-.]/', '', (string) ($draft['voice_id'] ?? '')) ?? '';
$voiceLabel = '';
if ($savedVoiceId !== '') {
    $voiceRow = rateb_voice_catalog_find($savedVoiceId, true);
    if (is_array($voiceRow)) {
        $voiceLabel = (string) ($voiceRow['name'] ?? $savedVoiceId);
    }
}
$langKey = ['ar' => 'lang_ar', 'en' => 'lang_en', 'bilingual' => 'lang_bilingual', 'auto' => 'lang_auto'][$language];
$errorKeys = ['idea_required', 'idea_long', 'file_type', 'file_size', 'video_one', 'video_long', 'video_unknown', 'plan_images', 'plan_videos', 'ask_required', 'save_failed', 'voice_required', 'video_capacity_gate'];
$journeySteps = $arabic
    ? ['idea' => 'الفكرة والصوت', 'video' => 'معاينة الفيديو']
    : ['idea' => 'Idea & voice', 'video' => 'Video preview'];
$journeyOrder = array_keys($journeySteps);
?>
<!doctype html>
<html lang="<?= $arabic ? 'ar' : 'en' ?>" dir="<?= $arabic ? 'rtl' : 'ltr' ?>" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>RATEB AI</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Manrope:wght@500;700;800&family=Tajawal:wght@400;500;700;800&display=swap">
<link rel="stylesheet" href="/public/assets/css/theme.css">
<link rel="stylesheet" href="/public/assets/css/app.css?v=nav85">
<style>.goal-pick{display:grid;gap:6px;margin:10px 0}.goal-pick select{width:100%;border-radius:12px;padding:10px;font:inherit}</style>
</head>
<body class="studio page-new campaign-wizard">
<?php rateb_site_header('/campaign-new.php', $userId > 0); ?>
<div class="campaign-wizard-backdrop" aria-hidden="true"></div>
<div class="campaign-wizard-stack" role="dialog" aria-modal="true" aria-label="<?= $arabic ? 'إنشاء حملة' : 'Create campaign' ?>">
  <ol class="campaign-wizard-steps campaign-journey-steps" aria-label="<?= $arabic ? 'خطوات الحملة حتى الفيديو' : 'Campaign steps through video' ?>">
<?php foreach ($journeyOrder as $i => $stepKey):
    $state = $i === 0 ? 'is-current' : 'is-todo';
?>
    <li class="<?= e($state) ?>"><span class="step-num"><?= $i + 1 ?></span><span class="step-label"><?= e($journeySteps[$stepKey]) ?></span></li>
<?php endforeach; ?>
  </ol>
  <div class="campaign-wizard-panel">
  <a class="auth-x campaign-wizard-close" href="/dashboard" aria-label="<?= $arabic ? 'إغلاق' : 'Close' ?>">×</a>
  <div class="campaign-wizard-body">
<?php if ($view === 'reading'): ?>
  <section class="card idea-card" id="reading-flow">
    <h1 data-i18n="reading_title"><?= $arabic ? 'RATEB يفهم فكرتك...' : 'RATEB is understanding your idea...' ?></h1>
    <ol class="read-steps">
      <li data-state="<?= trim((string) ($extract['product'] ?? '')) !== '' ? 'done' : 'wait' ?>">
        <span data-i18n="read_product"><?= $arabic ? 'فهم المنتج' : 'Understanding the product' ?></span>
        <?php if (trim((string) ($extract['product'] ?? '')) !== ''): ?><b><?= e((string) $extract['product']) ?></b><?php endif; ?>
      </li>
      <li data-state="<?= trim((string) ($extract['objective'] ?? '')) !== '' ? 'done' : 'wait' ?>">
        <span data-i18n="read_objective"><?= $arabic ? 'فهم الهدف' : 'Understanding the objective' ?></span>
        <?php if (trim((string) ($extract['objective'] ?? '')) !== ''): ?><b><?= e((string) $extract['objective']) ?></b><?php endif; ?>
      </li>
      <li data-state="<?= trim((string) ($extract['audience'] ?? '')) !== '' ? 'done' : 'wait' ?>">
        <span data-i18n="read_audience"><?= $arabic ? 'فهم الجمهور' : 'Understanding the audience' ?></span>
        <?php if (trim((string) ($extract['audience'] ?? '')) !== ''): ?><b><?= e((string) $extract['audience']) ?></b><?php endif; ?>
      </li>
      <li data-state="<?= $files !== [] ? 'ready' : 'none' ?>">
        <span data-i18n="read_media"><?= $arabic ? 'تجهيز المواد المرفقة' : 'Processing attached materials' ?></span>
        <?php if ($files !== []): ?>
          <b data-i18n="materials_ready"><?= $arabic ? 'موادك جاهزة للاستخدام.' : 'Your uploaded materials are ready to use.' ?></b>
          <?php if ($imageCount > 0): ?><small data-i18n="images_not_analyzed"><?= $arabic ? 'ما تم تحليل الصور.' : 'The photos were not analyzed.' ?></small><?php endif; ?>
          <?php if ($videoCount > 0): ?><small data-i18n="video_not_analyzed"><?= $arabic ? 'ما تم تحليل الفيديو.' : 'The video was not analyzed.' ?></small><?php endif; ?>
        <?php else: ?>
          <b data-i18n="no_attachments"><?= $arabic ? 'ما فيه مرفقات.' : 'No files were attached.' ?></b>
        <?php endif; ?>
      </li>
      <li data-state="open">
        <span data-i18n="read_direction"><?= $arabic ? 'تجهيز اتجاه الحملة' : 'Preparing the campaign direction' ?></span>
        <b data-i18n="direction_next"><?= $arabic ? 'الخطوة التالية: فيديو نهائي بمعاينة ثم اعتماد.' : 'Next: final video preview, then approval.' ?></b>
      </li>
    </ol>
    <form method="post" action="/campaign-new.php">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="step" value="continue">
      <button class="primary idea-go" id="reading-continue" type="submit" data-i18n="ask_continue"><?= $arabic ? 'متابعة' : 'Continue' ?></button>
    </form>
  </section>
<?php elseif ($view === 'ask'): ?>
  <?php
    $productName = trim((string) ($extract['product'] ?? ''));
    if ($question === 'audience') {
        $askKey = 'ask_audience';
        $askTitle = $arabic
            ? ('مين تبي يوصل له ' . ($productName !== '' ? $productName : 'هذا المنتج') . '؟')
            : ('Who do you want to reach' . ($productName !== '' ? ' with ' . $productName : '') . '?');
    } elseif ($question === 'objective') {
        $askKey = 'ask_objective';
        $askTitle = $arabic ? 'وش تبي تحقق من هالحملة؟' : 'What should this campaign achieve?';
    } else {
        $askKey = 'ask_product';
        $askTitle = $arabic ? 'وش المنتج أو الخدمة؟' : 'What is the product or service?';
    }
  ?>
  <section class="card idea-card">
    <p class="muted" data-i18n="ask_intro"><?= $arabic ? 'فهمت فكرتك. باقي سؤال واحد.' : 'I understood your idea. One question is still open.' ?></p>
    <h1<?php if ($question === 'audience'): ?> data-ask="audience" data-product="<?= e($productName) ?>"<?php else: ?> data-i18n="<?= e($askKey) ?>"<?php endif; ?>><?= e($askTitle) ?></h1>
    <?php if (in_array($error, $errorKeys, true)): ?><p class="idea-error" data-i18n="<?= e($error) ?>"><?= e(rateb_idea_message($error)) ?></p><?php endif; ?>
    <form method="post" action="/campaign-new.php">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="step" value="answer">
      <textarea name="answer" <?= $question === 'product' ? 'required' : '' ?> maxlength="160"></textarea>
      <button class="primary idea-go" type="submit" data-i18n="ask_continue"><?= $arabic ? 'متابعة' : 'Continue' ?></button>
    </form>
  </section>
<?php elseif ($view === 'confirm'): ?>
  <section class="card idea-card brief-card">
    <h1 data-i18n="understood_title"><?= $arabic ? 'فهمت فكرتك 👌' : 'I understood your idea' ?></h1>
    <?php if (in_array($error, $errorKeys, true)): ?><p class="idea-error" data-i18n="<?= e($error) ?>"><?= e(rateb_idea_message($error)) ?></p><?php endif; ?>
    <dl class="brief-list">
      <div><dt data-i18n="brief_product"><?= $arabic ? 'المنتج' : 'Product' ?></dt><dd><?= e((string) ($extract['product'] ?? '')) ?></dd></div>
      <?php if (trim((string) ($extract['location'] ?? '')) !== ''): ?>
        <div><dt data-i18n="brief_location"><?= $arabic ? 'الموقع' : 'Location' ?></dt><dd><?= e((string) $extract['location']) ?></dd></div>
      <?php endif; ?>
      <?php if (trim((string) ($extract['objective'] ?? '')) !== ''): ?>
        <div><dt data-i18n="brief_objective"><?= $arabic ? 'الهدف' : 'Goal' ?></dt><dd><?= e((string) $extract['objective']) ?></dd></div>
      <?php endif; ?>
      <?php if (!empty($extract['channels'])): ?>
        <div><dt data-i18n="<?= count((array) $extract['channels']) > 1 ? 'brief_channels' : 'brief_channel' ?>"><?= $arabic ? (count((array) $extract['channels']) > 1 ? 'القنوات' : 'القناة') : (count((array) $extract['channels']) > 1 ? 'Channels' : 'Channel') ?></dt><dd><?= e(implode(' · ', (array) $extract['channels'])) ?></dd></div>
      <?php endif; ?>
      <div><dt data-i18n="brief_audience"><?= $arabic ? 'الجمهور' : 'Audience' ?></dt><dd><?php if (trim((string) ($extract['audience'] ?? '')) !== ''): ?><?= e((string) $extract['audience']) ?><?php else: ?><span data-i18n="audience_unknown"><?= $arabic ? 'غير محدد' : 'Not specified' ?></span><?php endif; ?></dd></div>
      <?php if (trim((string) ($extract['brand_tone'] ?? '')) !== ''): ?>
        <div><dt data-i18n="brief_tone"><?= $arabic ? 'نبرة العلامة' : 'Brand tone' ?></dt><dd><?= e((string) $extract['brand_tone']) ?></dd></div>
      <?php endif; ?>
      <div><dt data-i18n="brief_language"><?= $arabic ? 'اللغة' : 'Language' ?></dt><dd><span data-i18n="<?= e($langKey) ?>"><?= $arabic ? ['ar' => 'العربية', 'en' => 'الإنجليزية', 'bilingual' => 'العربية والإنجليزية', 'auto' => 'خل RATEB يختار'][$language] : ['ar' => 'Arabic', 'en' => 'English', 'bilingual' => 'Arabic and English', 'auto' => 'Let RATEB choose'][$language] ?></span></dd></div>
      <?php if ($savedVoiceId !== ''): ?>
        <div><dt><?= $arabic ? 'الصوت' : 'Voice' ?></dt><dd><?= e($voiceLabel !== '' ? $voiceLabel : $savedVoiceId) ?> · <?= e($savedVoiceSource === 'rateb' ? ($arabic ? 'رَتِّب' : 'RATEB') : ($arabic ? 'مزود خارجي' : 'External')) ?> · <?= e($savedVoiceGender === 'female' ? ($arabic ? 'أنثى' : 'Female') : ($arabic ? 'ذكر' : 'Male')) ?></dd></div>
      <?php endif; ?>
      <?php if ($imageCount > 0 || $videoCount > 0): ?>
        <div><dt data-i18n="brief_files"><?= $arabic ? 'المواد المرفقة' : 'Attached files' ?></dt><dd><?php if ($imageCount > 0): ?><?= $imageCount ?> <span data-i18n="files_photos"><?= $arabic ? 'صور' : 'photos' ?></span><?php endif; ?><?php if ($imageCount > 0 && $videoCount > 0): ?> <span data-i18n="files_and"><?= $arabic ? 'و' : 'and' ?></span> <?php endif; ?><?php if ($videoCount > 0): ?><span data-i18n="files_video"><?= $arabic ? 'فيديو' : 'a video' ?></span><?php endif; ?></dd></div>
      <?php endif; ?>
    </dl>
    <?php foreach ($files as $file): ?>
      <?php if (($file['analysis'] ?? '') === 'ready' && trim((string) ($file['summary'] ?? '')) !== ''): ?>
        <p><?= e((string) $file['summary']) ?></p>
      <?php endif; ?>
    <?php endforeach; ?>
    <?php
      $imagesPending = false;
      foreach ($files as $file) {
          if (($file['kind'] ?? '') !== 'video' && ($file['analysis'] ?? '') !== 'ready') {
              $imagesPending = true;
          }
      }
    ?>
    <?php if ($imagesPending): ?><p class="muted" data-i18n="images_not_analyzed"><?= $arabic ? 'ما تم تحليل الصور.' : 'The photos were not analyzed.' ?></p><?php endif; ?>
    <?php if ($videoCount > 0): ?><p class="muted" data-i18n="video_not_analyzed"><?= $arabic ? 'ما تم تحليل الفيديو.' : 'The video was not analyzed.' ?></p><?php endif; ?>
    <div class="pick-grid">
      <?php foreach ($files as $file): ?>
        <figure class="pick">
          <?php if (($file['kind'] ?? '') === 'video'): ?>
            <video src="/campaign-new.php?draft=<?= e((string) $file['stored']) ?>" controls></video>
          <?php else: ?>
            <img src="/campaign-new.php?draft=<?= e((string) $file['stored']) ?>" alt="">
          <?php endif; ?>
          <figcaption><?= e((string) ($file['name'] ?? '')) ?> · <?= e(rateb_size_label((int) ($file['bytes'] ?? 0), $arabic)) ?></figcaption>
          <form method="post" action="/campaign-new.php">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="step" value="drop">
            <input type="hidden" name="stored" value="<?= e((string) $file['stored']) ?>">
            <button type="submit" class="quiet" data-i18n="remove_file"><?= $arabic ? 'حذف' : 'Remove' ?></button>
          </form>
        </figure>
      <?php endforeach; ?>
    </div>
    <div class="idea-actions">
      <form method="post" action="/campaign-new.php">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="step" value="confirm">
        <button class="primary idea-go" type="submit" data-i18n="confirm_start"><?= $arabic ? '🚀 اعتمد وابدأ' : '🚀 Approve and start' ?></button>
      </form>
      <form method="post" action="/campaign-new.php">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="step" value="revise">
        <button type="submit" class="quiet" data-i18n="revise_idea"><?= $arabic ? 'تعديل' : 'Edit' ?></button>
      </form>
    </div>
  </section>
<?php else: ?>
  <section class="card idea-card">
    <h1 data-i18n="idea_title"><?= $arabic ? 'وش تبي تسوّق اليوم؟' : 'What do you want to market today?' ?></h1>
    <p class="muted" data-i18n="idea_lead"><?= $arabic ? 'اكتب فكرتك، اختر الصوت، والصورة اختيارية — ثم معاينة الفيديو والاعتماد.' : 'Write your idea, choose a voice, optionally add an image — then video preview and approval.' ?></p>
    <?php if (!$videoCapacityOk): ?>
      <p class="idea-error" role="alert"><?= e($capacityReason) ?></p>
    <?php elseif ($error === 'video_capacity_gate'): ?>
      <p class="idea-error" role="alert" data-i18n="video_capacity_gate"><?= e($capacityReason !== '' ? $capacityReason : rateb_idea_message('video_capacity_gate')) ?></p>
    <?php elseif (in_array($error, $errorKeys, true)): ?>
      <p class="idea-error" data-i18n="<?= e($error) ?>"><?= e(rateb_idea_message($error)) ?></p>
    <?php endif; ?>
    <form id="idea-form" method="post" action="/campaign-new.php" enctype="multipart/form-data" data-voice-library data-voice-choose="1"
      data-saved-gender="<?= e($savedVoiceGender) ?>"
      data-saved-voice="<?= e($savedVoiceId) ?>"
      data-saved-source="<?= e($savedVoiceSource) ?>"
      data-csrf="<?= e(csrf_token()) ?>"
      <?= $hasVideo ? ' data-has-video="1"' : '' ?><?= $userId < 1 ? ' data-guest="1"' : '' ?>>
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="step" value="understand">
      <textarea class="idea-box" name="idea" required maxlength="2000" data-i18n-placeholder="idea_placeholder" placeholder="<?= $arabic ? 'مثال: عندي عطر جديد وأبغى أطلقه في الرياض وأزيد مبيعات الواتساب.' : 'Example: I have a new fragrance and I want to launch it in Riyadh and increase WhatsApp sales.' ?>"><?= e((string) ($draft['idea'] ?? '')) ?></textarea>
      <label class="goal-pick">
        <span><?= $arabic ? 'هدف الحملة' : 'Campaign goal' ?></span>
        <select name="objective">
          <?php
            $goal = (string) ($_POST['objective'] ?? ($draft['extract']['objective'] ?? ''));
            $goals = [
                '' => $arabic ? 'خل RATEB يفهم الهدف من النص' : 'Let RATEB read the goal from the text',
                'conversion' => $arabic ? 'زيادة مبيعات / تحويلات' : 'Sales / conversions',
                'awareness' => $arabic ? 'زيادة وعي / انتشار' : 'Awareness / reach',
                'traffic' => $arabic ? 'جلب زوار للموقع' : 'Website traffic',
                'leads' => $arabic ? 'جمع بيانات عملاء محتملين' : 'Leads',
            ];
            foreach ($goals as $value => $label):
          ?>
            <option value="<?= e($value) ?>"<?= $goal === $value ? ' selected' : '' ?>><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <div class="pick-grid" id="idea-server-files">
        <?php foreach ($files as $file): ?>
          <figure class="pick">
            <?php if (($file['kind'] ?? '') === 'video'): ?>
              <video src="/campaign-new.php?draft=<?= e((string) $file['stored']) ?>" muted playsinline></video>
            <?php else: ?>
              <img src="/campaign-new.php?draft=<?= e((string) $file['stored']) ?>" alt="">
            <?php endif; ?>
            <figcaption><?= e((string) ($file['name'] ?? '')) ?> · <?= e(rateb_size_label((int) ($file['bytes'] ?? 0), $arabic)) ?></figcaption>
            <input type="hidden" name="keep[]" value="<?= e((string) $file['stored']) ?>">
          </figure>
        <?php endforeach; ?>
      </div>
      <div class="pick-grid" id="idea-picks"></div>
      <div class="progress" id="upload-progress" hidden><span id="upload-bar"></span></div>
      <div class="idea-tools">
        <label class="attach">
          <input id="idea-files" type="file" name="files[]" accept="image/jpeg,image/png,image/webp,image/gif,video/mp4,video/webm" multiple>
          <span data-i18n="idea_attach"><?= $arabic ? '＋ أضف صورًا أو فيديو' : '＋ Add photos or a video' ?></span>
        </label>
        <p class="muted" data-i18n="idea_optional"><?= $arabic ? 'المرفقات اختيارية. تقدر تكمل بدون ملفات.' : 'Attachments are optional. You can continue without files.' ?></p>
      </div>
      <div class="lang-block">
        <p class="lang-title" data-i18n="campaign_language"><?= $arabic ? 'لغة الحملة' : 'Campaign language' ?></p>
        <p class="muted" data-i18n="language_note"><?= $arabic ? 'لغة الحملة مستقلة عن لغة الصفحة.' : 'Campaign language is separate from the page language.' ?></p>
        <div class="lang-choices">
          <?php foreach (['ar' => 'lang_ar', 'en' => 'lang_en', 'bilingual' => 'lang_bilingual', 'auto' => 'lang_auto'] as $value => $key): ?>
            <label class="lang-choice">
              <input type="radio" name="campaign_language" value="<?= e($value) ?>"<?= $language === $value ? ' checked' : '' ?>>
              <span data-i18n="<?= e($key) ?>"><?php
                $labels = $arabic
                    ? ['lang_ar' => 'العربية', 'lang_en' => 'الإنجليزية', 'lang_bilingual' => 'العربية والإنجليزية', 'lang_auto' => 'خل RATEB يختار']
                    : ['lang_ar' => 'Arabic', 'lang_en' => 'English', 'lang_bilingual' => 'Arabic and English', 'lang_auto' => 'Let RATEB choose'];
                echo e($labels[$key]);
              ?></span>
            </label>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="voice-filters">
        <fieldset class="voice-source" data-voice-source-group>
          <legend><?= $arabic ? 'مصدر الصوت' : 'Voice source' ?></legend>
          <label><input type="radio" name="voice_source" value="rateb" data-voice-source autocomplete="off"<?= $savedVoiceSource === 'rateb' ? ' checked' : '' ?>> <?= $arabic ? 'أصوات رَتِّب المدمجة' : 'RATEB built-in' ?></label>
          <label><input type="radio" name="voice_source" value="external" data-voice-source autocomplete="off"<?= $savedVoiceSource === 'external' ? ' checked' : '' ?>> <?= $arabic ? 'مزود خارجي' : 'External provider' ?></label>
        </fieldset>
        <fieldset class="voice-gender" data-voice-gender-group>
          <legend><?= $arabic ? 'الجنس' : 'Gender' ?></legend>
          <label><input type="radio" name="gender" value="female" data-voice-gender autocomplete="off"<?= $savedVoiceGender === 'female' ? ' checked' : '' ?>> <?= $arabic ? 'أنثى' : 'Female' ?></label>
          <label><input type="radio" name="gender" value="male" data-voice-gender autocomplete="off"<?= $savedVoiceGender === 'male' ? ' checked' : '' ?>> <?= $arabic ? 'ذكر' : 'Male' ?></label>
        </fieldset>
        <select data-voice-provider hidden><option value=""><?= $arabic ? 'كل المزودين' : 'All providers' ?></option></select>
        <input type="search" data-voice-search placeholder="<?= $arabic ? 'ابحث بالاسم' : 'Search by name' ?>">
      </div>
      <p class="muted" data-voice-note><?= $arabic ? 'اختر المصدر ثم الجنس، ثم صوتاً جاهزاً فقط. لن نبدّل الصوت أو الجنس تلقائياً.' : 'Choose source, then gender, then a ready voice only. Voice and gender are never changed automatically.' ?></p>
      <div class="voice-picks" data-voice-picks></div>
      <button class="primary idea-go" type="submit" data-i18n="idea_submit"<?= $videoCapacityOk ? '' : ' disabled' ?>><?= $arabic ? '✨ ابنِ حملتي' : '✨ Build my campaign' ?></button>
    </form>
    <?php if ($files !== []): ?>
      <div class="server-removes">
        <?php foreach ($files as $file): ?>
          <form method="post" action="/campaign-new.php">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="step" value="drop">
            <input type="hidden" name="stored" value="<?= e((string) $file['stored']) ?>">
            <button type="submit" class="quiet"><span data-i18n="remove_file"><?= $arabic ? 'حذف' : 'Remove' ?></span> <?= e((string) ($file['name'] ?? '')) ?></button>
          </form>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
<?php endif; ?>
  </div>
  </div>
</div>
<?php rateb_auth_dialog('/campaign-new.php'); ?>
<script src="/public/assets/js/app.js?v=flow-voice1"></script>
</body>
</html>
