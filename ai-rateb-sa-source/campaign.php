<?php
require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/plans.php';
require_once __DIR__ . '/app/video/engine.php';
require_once __DIR__ . '/app/campaign/approval-billing.php';
require_once __DIR__ . '/app/nav.php';
require_login();

$id = (int) ($_GET['id'] ?? 0);
$userId = (int) $_SESSION['user_id'];
$s = db()->prepare('SELECT * FROM campaigns WHERE id=? AND user_id=?');
$s->execute([$id, $userId]);
$campaign = $s->fetch();
if (!$campaign) {
    http_response_code(404);
    exit(ui_language() === 'ar' ? 'الحملة غير موجودة.' : 'Campaign not found.');
}
$briefStmt = db()->prepare('SELECT * FROM campaign_briefs WHERE campaign_id = ? AND user_id = ? LIMIT 1');
$briefStmt->execute([$id, $userId]);
$brief = $briefStmt->fetch() ?: [];
$o = db()->prepare('SELECT * FROM campaign_outputs WHERE campaign_id=? ORDER BY id');
$o->execute([$id]);
$outputs = $o->fetchAll();
$m = db()->prepare('SELECT * FROM campaign_media WHERE campaign_id=? AND user_id=? ORDER BY id DESC');
$m->execute([$id, $userId]);
$media = $m->fetchAll();
$arabic = ui_language() === 'ar';
$campaignLanguage = (string) ($brief['campaign_language'] ?? 'auto');
$status = campaign_one_of((string) ($campaign['status'] ?? 'draft'), campaign_status_values(), 'draft');
$statusLabels = $arabic
    ? ['draft' => 'مسودة', 'in_progress' => 'قيد التنفيذ', 'ready' => 'جاهزة ومعتمدة', 'completed' => 'مكتملة', 'cancelled' => 'ملغاة', 'expired' => 'منتهية']
    : ['draft' => 'Draft', 'in_progress' => 'In progress', 'ready' => 'Approved & ready', 'completed' => 'Completed', 'cancelled' => 'Cancelled', 'expired' => 'Expired'];
$langLabels = $arabic
    ? ['ar' => 'العربية', 'en' => 'الإنجليزية', 'bilingual' => 'العربية والإنجليزية', 'auto' => 'خل RATEB يختار']
    : ['ar' => 'Arabic', 'en' => 'English', 'bilingual' => 'Arabic and English', 'auto' => 'Let RATEB choose'];
$copyLabels = $arabic
    ? [
        'headline' => 'العنوان',
        'ad_copy' => 'الإعلان الرئيسي',
        'short_ad' => 'الإعلان القصير',
        'social_posts' => 'منشور التواصل',
        'whatsapp' => 'رسالة واتساب',
        'call_to_action' => 'الدعوة إلى الإجراء',
        'product_description' => 'وصف المنتج',
    ]
    : [
        'headline' => 'Headline',
        'ad_copy' => 'Main advertisement',
        'short_ad' => 'Short advertisement',
        'social_posts' => 'Social post',
        'whatsapp' => 'WhatsApp message',
        'call_to_action' => 'Call to action',
        'product_description' => 'Product description',
    ];
$strategyLabels = $arabic
    ? [
        'positioning' => 'الفكرة الرئيسية',
        'core_message' => 'الرسالة الأساسية',
        'audience' => 'الجمهور',
        'channels' => 'القنوات المقترحة',
        'tone' => 'النبرة',
        'creative_direction' => 'الاتجاه الإبداعي',
        'call_to_action' => 'الدعوة إلى الإجراء',
    ]
    : [
        'positioning' => 'Positioning',
        'core_message' => 'Core message',
        'audience' => 'Audience',
        'channels' => 'Suggested channels',
        'tone' => 'Tone',
        'creative_direction' => 'Creative direction',
        'call_to_action' => 'Call to action',
    ];
$strategyRow = null;
$copyRows = [];
$storedVoiceScript = '';
foreach ($outputs as $row) {
    $type = (string) $row['output_type'];
    if ($type === 'strategy' && $strategyRow === null) {
        $strategyRow = $row;
    } elseif ($type === 'voice_script' && $storedVoiceScript === '') {
        $storedVoiceScript = trim((string) $row['content']);
    } elseif (in_array($type, rateb_copy_types(), true)) {
        $copyRows[$type] = $row;
    }
}
$strategyDoc = $strategyRow ? rateb_strategy_document((string) $strategyRow['content']) : null;
$strategyApproved = $strategyDoc !== null && (string) ($strategyRow['approval_status'] ?? '') === 'approved';
$copyApproved = false;
$copyStarted = $copyRows !== [];
foreach ($copyRows as $row) {
    if ((string) ($row['approval_status'] ?? '') === 'approved') {
        $copyApproved = true;
    }
}
$imageCount = 0;
$videoCount = 0;
$uploadMedia = [];
$campaignImages = [];
$campaignVoices = [];
$campaignVideos = [];
$uploadedVideos = [];
foreach ($media as $mediaItem) {
    $kind = (string) $mediaItem['kind'];
    if ($kind === 'image') {
        $campaignImages[] = $mediaItem;
        if ((string) $mediaItem['source'] !== 'ai') {
            $imageCount++;
        }
    } elseif ($kind === 'audio') {
        $campaignVoices[] = $mediaItem;
    } elseif ($kind === 'video') {
        $videoCount++;
        $campaignVideos[] = $mediaItem;
        if ((string) $mediaItem['source'] !== 'ai') {
            $uploadedVideos[] = $mediaItem;
        }
    } else {
        $uploadMedia[] = $mediaItem;
    }
}
$product = trim((string) ($brief['product'] ?? $campaign['product_name'] ?? ''));
$imageHeadline = '';
foreach ($outputs as $outputRow) {
    if ((string) ($outputRow['output_type'] ?? '') !== 'headline' || (string) ($outputRow['approval_status'] ?? '') !== 'approved') {
        continue;
    }
    $line = rateb_prompt_plain((string) ($outputRow['content'] ?? ''), 'ar');
    if ($line !== '') {
        $imageHeadline = $line;
    }
}
if ($imageHeadline === '') {
    $imageHeadline = $product !== '' ? $product : trim((string) ($campaign['title'] ?? ''));
}
$idea = trim((string) ($brief['description'] ?? $campaign['description'] ?? ''));
$objective = trim((string) ($brief['objective'] ?? $campaign['objective'] ?? ''));
$audience = trim((string) ($brief['audience'] ?? $campaign['target_customer'] ?? ''));
$location = trim((string) ($brief['location'] ?? ''));
$channels = trim((string) ($brief['channels'] ?? ''));
$tone = trim((string) ($brief['brand_tone'] ?? ''));
$ideaDone = $product !== '' || $idea !== '';
$videoMax = 40;
$videoPlan = rateb_user_plan(db(), $userId);
$videoDurations = rateb_video_duration_options($videoPlan);
$videoJob = rateb_video_latest_job(db(), $id, $userId);
$videoRunning = is_array($videoJob) && rateb_video_job_is_active_generation($videoJob);
$approvedVideo = rateb_video_approved(db(), $id, $userId);
$previewCompletedVideo = $approvedVideo ?: ((is_array($videoJob) && (string) ($videoJob['status'] ?? '') === 'completed' && (int) ($videoJob['output_media_id'] ?? 0) > 0) ? $videoJob : null);
$videoConfigured = rateb_video_provider()->configured();
$videoDone = rateb_video_stage_complete((bool) $previewCompletedVideo, false);
$voiceDecision = rateb_output_language(db(), $campaign);
$approvedVoiceScript = rateb_voice_script(db(), $id, (string) ($voiceDecision['speech'] ?? 'ar') === 'en' ? 'en' : 'ar');
$voiceEnglishBlocked = $approvedVoiceScript !== '' && !rateb_voice_text_is_arabic($approvedVoiceScript);
$shownVoiceScript = $storedVoiceScript !== '' ? $storedVoiceScript : $approvedVoiceScript;
$isSettled = rateb_campaign_has_deliverable_access($campaign);
$isCancelledOrExpired = in_array($status, ['cancelled', 'expired'], true)
    || in_array((string) ($campaign['approval_status'] ?? 'preview'), ['cancelled', 'expired'], true);
$readyDone = $isSettled || in_array((string) ($campaign['status'] ?? ''), ['ready', 'completed'], true);
$settlementQuote = rateb_campaign_agreed_quote(db(), $id, $userId);
$features = rateb_features(db());
$featStrategy = !empty($features['feature_ai_strategy']);
$featCopy = !empty($features['feature_ai_copy']);
$featAiImage = !empty($features['feature_ai_image']);
$featVoice = !empty($features['feature_ai_voice']);
$featVideo = !empty($features['feature_ai_video']);
$strategyGate = $featStrategy ? $strategyApproved : true;
$copyGate = $featCopy ? $copyApproved : $strategyGate;
$priorDone = ($ideaDone ? 1 : 0);
if ($featStrategy) {
    $priorDone += $strategyApproved ? 1 : 0;
}
if ($featCopy) {
    $priorDone += $copyApproved ? 1 : 0;
}
// Images are optional: never block progress, voice, or ready.
if ($featVoice) {
    $priorDone += $campaignVoices !== [] ? 1 : 0;
}
$priorDone += $videoDone ? 1 : 0;
$requiredPrior = 1 + ($featStrategy ? 1 : 0) + ($featCopy ? 1 : 0) + ($featVoice ? 1 : 0) + 1;
$contentDone = $ideaDone;
$produceProgress = ($featVideo && $videoRunning)
    || ($featVideo && is_array($videoJob) && (string) ($videoJob['status'] ?? '') === 'completed')
    || $videoDone
    || ($featVoice && $campaignVoices !== []);
$produceDone = $videoDone;
$imagesDone = true; // optional reference image — not a customer stage
// Direct Campaign-to-Video: idea → final video → ready.
$totalUnits = 3;
$doneUnits = ($contentDone ? 1 : 0)
    + ($produceDone ? 1 : 0)
    + (($readyDone && $videoDone) ? 1 : 0);
$progress = (int) round($doneUnits * 100 / max(1, $totalUnits));
$stages = [
    'content' => [
        'no' => '01',
        'state' => $contentDone ? 'done' : ($ideaDone ? 'progress' : 'open'),
        'panels' => ['idea'],
    ],
    'produce' => [
        'no' => '02',
        'state' => $produceDone ? 'done' : ($produceProgress ? 'progress' : ($ideaDone ? 'open' : 'next')),
        'panels' => ['video'],
    ],
    'ready' => [
        'no' => '03',
        'state' => ($readyDone && $videoDone) ? 'done' : ($videoDone ? 'open' : 'next'),
        'panels' => ['ready'],
    ],
];
$stageNames = $arabic
    ? [
        'content' => 'الفكرة',
        'produce' => 'الفيديو النهائي',
        'ready' => 'إعلانك جاهز',
        'idea' => 'الفكرة',
        'strategy' => 'الاستراتيجية',
        'copy' => 'النص',
        'images' => 'صورة مرجعية',
        'voice' => 'الصوت',
        'video' => 'الفيديو',
    ]
    : [
        'content' => 'Campaign idea',
        'produce' => 'Final video',
        'ready' => 'Your ad is ready',
        'idea' => 'Idea',
        'strategy' => 'Strategy',
        'copy' => 'Copy',
        'images' => 'Reference image',
        'voice' => 'Voice',
        'video' => 'Video',
    ];
$stateNames = $arabic
    ? ['done' => 'مكتملة', 'progress' => 'قيد الإعداد', 'open' => 'جاهزة للبدء', 'next' => 'الخطوة التالية', 'locked' => 'غير متاحة']
    : ['done' => 'Done', 'progress' => 'In progress', 'open' => 'Ready to start', 'next' => 'Next step', 'locked' => 'Not available'];
$stateKeys = ['done' => 'state_done', 'progress' => 'state_progress', 'open' => 'state_open', 'next' => 'state_next', 'locked' => 'state_locked'];
$defaultFlowStage = 'content';
foreach (['content', 'produce', 'ready'] as $flowKey) {
    if (($stages[$flowKey]['state'] ?? '') !== 'done') {
        $defaultFlowStage = $flowKey;
        break;
    }
}
$briefRows = [];
if ($product !== '') {
    $briefRows[] = ['brief_product', $arabic ? 'المنتج' : 'Product', $product];
}
if ($idea !== '') {
    $briefRows[] = ['brief_idea', $arabic ? 'الفكرة' : 'Idea', $idea];
}
if ($objective !== '') {
    $briefRows[] = ['brief_objective', $arabic ? 'الهدف' : 'Objective', $objective];
}
if ($audience !== '') {
    $briefRows[] = ['brief_audience', $arabic ? 'الجمهور' : 'Audience', $audience];
}
if ($location !== '') {
    $briefRows[] = ['brief_location', $arabic ? 'الموقع' : 'Location', $location];
}
if ($channels !== '') {
    $briefRows[] = ['brief_channel', $arabic ? 'القنوات' : 'Channels', $channels];
}
$briefRows[] = ['brief_language', $arabic ? 'لغة الحملة' : 'Campaign language', $langLabels[$campaignLanguage] ?? $langLabels['auto']];
if ($tone !== '') {
    $briefRows[] = ['brief_tone', $arabic ? 'النبرة' : 'Tone', $tone];
}
$mediaLabel = '';
if ($imageCount > 0 || $videoCount > 0) {
    $bits = [];
    if ($imageCount > 0) {
        $bits[] = $imageCount . ' ' . ($arabic ? ($imageCount === 1 ? 'صورة' : 'صور') : ($imageCount === 1 ? 'image' : 'images'));
    }
    if ($videoCount > 0) {
        $bits[] = $videoCount . ' ' . ($arabic ? ($videoCount === 1 ? 'فيديو' : 'فيديوهات') : ($videoCount === 1 ? 'video' : 'videos'));
    }
    $mediaLabel = implode($arabic ? ' و' : ' and ', $bits);
    if (!$arabic) {
        $mediaLabel = implode(' and ', $bits);
    }
}
$csrf = e(csrf_token());
$wallet = rateb_account_credits(db(), $userId);
$freeTier = $wallet['package_type'] === 'free';
function rateb_campaign_duration_select(array $options, bool $arabic): void
{
    echo '<label class="video-length"><span>' . ($arabic ? 'مدة الفيديو' : 'Video length') . '</span><select data-video-seconds>';
    foreach ($options as $option) {
        $seconds = (int) $option['seconds'];
        $label = $seconds . ($arabic ? ' ثانية' : ' seconds') . (!empty($option['paid']) ? ($arabic ? ' · مدفوعة' : ' · Paid') : ($arabic ? ' · مجانية' : ' · Free'));
        echo '<option value="' . $seconds . '"' . (empty($option['enabled']) ? ' disabled' : '') . ($seconds === 10 ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    echo '</select></label>';
}
?>
<!doctype html>
<html lang="<?= $arabic ? 'ar' : 'en' ?>" dir="<?= $arabic ? 'rtl' : 'ltr' ?>" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $arabic ? 'رَتِّب إيه آي — الحملة' : 'RATEB AI — Campaign' ?></title>
<link rel="icon" href="/favicon.ico">
<link rel="stylesheet" href="/public/assets/css/theme.css">
<link rel="stylesheet" href="/public/assets/css/app.css?v=flow4-6">
<style>.social-tabs{display:grid;gap:12px}.social-card{padding:12px;border:1px solid var(--border);border-radius:16px}.goal-pick{display:grid;gap:6px;margin:12px 0}.goal-pick select{border-radius:12px;padding:10px}</style>
</head>
<body class="studio page-campaign">
<?php rateb_site_header('/campaign.php', true); ?>
<main class="wrap workspace">
  <section class="workspace-top">
    <p class="eyebrow" data-i18n="campaign_workspace"><?= $arabic ? 'مساحة الحملة' : 'Campaign workspace' ?></p>
    <div class="workspace-head">
      <div>
        <h1><?= e((string) $campaign['title']) ?></h1>
        <span class="badge status-<?= e($status) ?>" data-i18n="status_<?= e($status) ?>"><?= e($statusLabels[$status] ?? $status) ?></span>
      </div>
    </div>
    <div class="progress" role="progressbar" aria-valuenow="<?= $progress ?>" aria-valuemin="0" aria-valuemax="100" data-progress="<?= $progress ?>"><span style="width:<?= $progress ?>%"></span></div>
    <p class="muted"><span data-i18n="progress"><?= $arabic ? 'التقدم' : 'Progress' ?></span> <span id="progress-value"><?= $progress ?>%</span> · <?= $doneUnits ?> / <?= (int) $totalUnits ?></p>
    <?php
      $spend = rateb_credits_spend_summary((int) $wallet['credits_balance']);
      $videoSecondsSelected = 30;
      if (is_array($videoJob) && !empty($videoJob['storyboard'])) {
          $sb = json_decode((string) $videoJob['storyboard'], true);
          if (is_array($sb)) {
              $sum = 0;
              foreach ($sb as $scene) {
                  $sum += (int) ($scene['duration'] ?? 0);
              }
              if ($sum > 0) {
                  $videoSecondsSelected = $sum;
              }
          }
      }
      $pointsEstimate = rateb_campaign_points_estimate([
          'images' => 1,
          'voice_seconds' => $videoSecondsSelected,
          'video_seconds' => $videoSecondsSelected,
          'include_strategy' => $featStrategy || $featCopy,
          'include_storyboard' => $featVideo,
          'include_voice' => $featVoice,
          'include_video' => $featVideo,
      ]);
      $pp = $pointsEstimate['pricing'];
      $approvalPoints = (int) ($settlementQuote['agreed_points'] ?? 0);
    ?>
    <p class="campaign-points-total" data-campaign-points-total
       data-price-strategy="<?= (int) $pp['strategy_copy'] ?>"
       data-price-copy="<?= (int) $pp['strategy_copy'] ?>"
       data-price-image="<?= (int) $pp['image'] ?>"
       data-price-storyboard="<?= (int) $pp['storyboard'] ?>"
       data-price-voice-min="<?= (int) $pp['voice_per_minute'] ?>"
       data-price-video-5s="<?= (int) $pp['video_per_5s'] ?>"
       data-images="<?= $campaignImages !== [] ? max(1, count($campaignImages)) : 1 ?>"
       data-video-seconds="<?= (int) $videoSecondsSelected ?>"
       data-default-flow="<?= e($defaultFlowStage) ?>">
      <?php if ($isCancelledOrExpired): ?>
        <?= $arabic ? 'لم تُخصم أي نقاط لهذه الحملة.' : 'No points were deducted for this campaign.' ?>
      <?php elseif ((string) ($campaign['financial_status'] ?? '') === 'historically_settled'): ?>
        <?= $arabic ? 'حملة مسوّاة سابقاً — لا تُخصم نقاط إضافية.' : 'Previously settled campaign — no additional points.' ?>
      <?php elseif ($isSettled): ?>
        <?= $arabic ? ('تمت تسوية الحملة: <strong data-points-final>' . (int) ($campaign['agreed_points'] ?? $approvalPoints) . '</strong> نقطة.')
                    : ('Campaign settled: <strong data-points-final>' . (int) ($campaign['agreed_points'] ?? $approvalPoints) . '</strong> pts.') ?>
      <?php else: ?>
        <?= $arabic ? ('المستحق عند الاعتماد حتى الآن: <strong data-points-final>' . $approvalPoints . '</strong> نقطة — المعاينة مجانية وتُخصم النقاط مرة واحدة عند اعتماد الحملة فقط.')
                    : ('Due on approval so far: <strong data-points-final>' . $approvalPoints . '</strong> pts — preview is free; points are deducted once, only when you approve the campaign.') ?>
      <?php endif; ?>
    </p>
  </section>
  <ol class="build-stages flow-stages" data-flow-stages="4">
    <?php foreach ($stages as $key => $stage): ?>
      <?php
        $panelList = implode(',', $stage['panels'] ?? [$key]);
        $isDefault = $key === $defaultFlowStage;
      ?>
      <li class="is-<?= e($stage['state']) ?>" data-stage="<?= e($key) ?>" data-state="<?= e($stage['state']) ?>" data-panels="<?= e($panelList) ?>">
        <button type="button" class="stage-tab<?= $isDefault ? ' is-active' : '' ?> has-credit" data-tab="<?= e($key) ?>" aria-selected="<?= $isDefault ? 'true' : 'false' ?>">
          <span><?= e($stage['no']) ?></span>
          <b data-i18n="stage_<?= e($key) ?>"><?= e($stageNames[$key]) ?></b>
          <?php if (!empty($stage['optional'])): ?>
            <em class="optional-tag" data-i18n="optional_label"><?= $arabic ? 'اختياري' : 'Optional' ?></em>
          <?php endif; ?>
          <small data-i18n="<?= e($stateKeys[$stage['state']]) ?>"><?= e($stateNames[$stage['state']]) ?></small>
          <?php if ($key === 'content'): ?>
            <em class="stage-credit" data-stage-credit="content" data-cost="<?= (int) $pp['strategy_copy'] ?>">
              <strong><?= $arabic ? 'الفكرة مجانية' : 'Idea free' ?></strong>
              <span><?= $arabic
                ? ('استراتيجية ' . (int) $pp['strategy_copy'] . ' · نص ' . (int) $pp['strategy_copy'])
                : ('Strategy ' . (int) $pp['strategy_copy'] . ' · Copy ' . (int) $pp['strategy_copy']) ?></span>
            </em>
          <?php elseif ($key === 'images'): ?>
            <em class="stage-credit" data-stage-credit="images" data-cost="<?= (int) $pp['image'] ?>">
              <strong><?= (int) $pp['image'] ?> <?= $arabic ? 'نقطة / صورة' : 'pts / image' ?></strong>
            </em>
          <?php elseif ($key === 'produce'): ?>
            <em class="stage-credit" data-stage-credit="produce" data-cost="<?= (int) $pp['video_per_5s'] ?>">
              <strong><?= (int) $pp['voice_per_minute'] ?> <?= $arabic ? 'صوت/د' : 'voice/min' ?></strong>
              <span><?= (int) $pp['storyboard'] ?> <?= $arabic ? 'ستوري' : 'board' ?> + <?= (int) $pp['video_per_5s'] ?>/5s</span>
            </em>
          <?php elseif ($key === 'ready'): ?>
            <em class="stage-credit" data-stage-credit="ready" data-settled="<?= $isSettled ? '1' : '0' ?>"><strong><?= $isSettled ? ($arabic ? 'معاينة وتنزيل' : 'Preview & download') : ($arabic ? 'معاينة — التنزيل بعد الاعتماد' : 'Preview — download after approval') ?></strong></em>
          <?php endif; ?>
        </button>
        <?php if ($key === 'content' && $featStrategy && $ideaDone && $strategyDoc === null): ?>
          <form class="stage-action" data-ai="1" data-status="stage-status" data-busy="generating_strategy">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="campaign_id" value="<?= $id ?>">
            <input type="hidden" name="stage" value="strategy">
            <input type="hidden" name="confirm" value="0">
            <button class="primary stage-go" type="submit" data-i18n="start_strategy"><?= $arabic ? 'ابدأ الاستراتيجية' : 'Start Strategy' ?></button>
          </form>
        <?php elseif ($key === 'content' && $featStrategy && $strategyDoc !== null && !$strategyApproved): ?>
          <form class="stage-action" method="post" action="/app/content/approve.php">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="campaign_id" value="<?= $id ?>">
            <input type="hidden" name="kind" value="strategy">
            <button class="primary stage-go" type="submit" data-i18n="approve_strategy"><?= $arabic ? 'اعتماد الاستراتيجية' : 'Approve Strategy' ?></button>
          </form>
        <?php elseif ($key === 'content' && $featCopy && $strategyGate && !$copyStarted): ?>
          <form class="stage-action" data-ai="1" data-status="stage-status" data-busy="generating_copy">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="campaign_id" value="<?= $id ?>">
            <input type="hidden" name="stage" value="copy">
            <input type="hidden" name="confirm" value="0">
            <button class="primary stage-go" type="submit" data-i18n="start_copy"><?= $arabic ? 'ولّد النصوص' : 'Generate Copy' ?></button>
          </form>
        <?php elseif ($key === 'content' && $contentDone): ?>
          <button type="button" class="primary stage-go" data-open="images"><?= $arabic ? 'التالي: الهوية البصرية' : 'Next: Visual identity' ?></button>
        <?php elseif ($featAiImage && $key === 'images' && $copyGate): ?>
          <form id="imageForm" class="stage-action" data-status="stage-status" data-job-ttl="<?= (int) rateb_image_job_ttl() ?>">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="campaign_id" value="<?= $id ?>">
            <input type="hidden" name="headline" value="<?= e($imageHeadline) ?>">
            <input type="hidden" name="product" value="<?= e($product) ?>">
            <label class="stage-field">
              <span><?= $arabic ? 'مزود الصورة' : 'Image provider' ?></span>
              <select name="image_provider" aria-label="<?= $arabic ? 'مزود الصورة' : 'Image provider' ?>">
                <option value="auto"><?= $arabic ? 'تلقائي (المزودون الحاليون)' : 'Automatic (existing providers)' ?></option>
                <option value="nanobanana21">Nano Banana 2.1 · نانو بانانا 2.1 (Google Gemini)</option>
              </select>
            </label>
            <select name="ratio">
              <option value="1:1"><?= $arabic ? '1:1 مربع للمنشورات' : '1:1 square post' ?></option>
              <option value="4:5"><?= $arabic ? '4:5 عمودي لإنستغرام' : '4:5 Instagram portrait' ?></option>
              <option value="9:16"><?= $arabic ? '9:16 ستوري وسناب' : '9:16 story' ?></option>
            </select>
            <button class="<?= $campaignImages !== [] ? 'quiet' : 'primary' ?> stage-go" type="submit" data-i18n="<?= $campaignImages !== [] ? 'another_image' : 'start_images' ?>"><?= $campaignImages !== [] ? ($arabic ? 'صورة أخرى' : 'Another image') : ($arabic ? 'توليد صورة (اختياري)' : 'Generate image (optional)') ?></button>
          </form>
          <button type="button" class="quiet stage-go" data-open="produce" data-i18n="skip_images"><?= $arabic ? 'تخطَّ إلى إنتاج الإعلان' : 'Skip to ad production' ?></button>
        <?php elseif ($key === 'images' && $copyGate): ?>
          <button type="button" class="primary stage-go" data-open="produce" data-i18n="skip_images"><?= $arabic ? 'تخطَّ إلى إنتاج الإعلان' : 'Skip to ad production' ?></button>
        <?php elseif ($key === 'produce' && $ideaDone && $featVideo && !$approvedVideo): ?>
          <button class="primary stage-go" type="submit" form="videoGenerate"<?= ($videoConfigured && !$videoRunning) ? '' : ' disabled' ?>><?= $videoRunning ? ($arabic ? 'جاري تجهيز الفيديو…' : 'Preparing your video…') : ($arabic ? 'توليد الفيديو النهائي' : 'Generate final video') ?></button>
        <?php elseif ($key === 'produce' && $produceDone): ?>
          <button type="button" class="primary stage-go" data-open="ready"><?= $arabic ? 'عرض إعلانك الجاهز' : 'View your ready ad' ?></button>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ol>
  <p id="stage-status" class="stage-status"></p>

  <section class="panel is-active" id="idea" data-panel="idea" data-flow="content">
    <p class="flow-kicker" data-i18n="stage_content"><?= $arabic ? '01 — الفكرة' : '01 — Campaign idea' ?></p>
    <h2 data-i18n="brief_title"><?= $arabic ? 'ملخص الحملة' : 'Campaign brief' ?></h2>
    <p class="muted stage-credit-line" data-stage-credit="idea"><?= $arabic ? 'توليد الفكرة مجاني. يمكنك التعديل قبل المتابعة.' : 'Idea generation is free. Edit before continuing.' ?></p>
    <dl class="brief-list workspace-brief">
      <?php foreach ($briefRows as $row): ?>
        <div><dt data-i18n="<?= e($row[0]) ?>"><?= e($row[1]) ?></dt><dd><?php if ($row[0] === 'brief_language'): ?><span data-i18n="<?= e(['ar' => 'lang_ar', 'en' => 'lang_en', 'bilingual' => 'lang_bilingual', 'auto' => 'lang_auto'][$campaignLanguage] ?? 'lang_auto') ?>"><?= e($row[2]) ?></span><?php else: ?><?= e($row[2]) ?><?php endif; ?></dd></div>
      <?php endforeach; ?>
      <?php if ($mediaLabel !== ''): ?>
        <div><dt data-i18n="brief_files"><?= $arabic ? 'المواد' : 'Media' ?></dt><dd><?= e($mediaLabel) ?></dd></div>
      <?php endif; ?>
    </dl>
    <form id="idea-edit" class="idea-edit" data-ai="1" data-status="edit-status" data-busy="updating_idea">
      <input type="hidden" name="csrf" value="<?= $csrf ?>">
      <input type="hidden" name="campaign_id" value="<?= $id ?>">
      <input type="hidden" name="stage" value="edit">
        <label>
          <span data-i18n="edit_lead"><?= $arabic ? 'اكتب الوصف الجديد أو التغيير الذي تبيه' : 'Write the new description or the change you want' ?></span>
          <textarea name="note" rows="3" data-i18n-placeholder="edit_placeholder" placeholder="<?= $arabic ? 'اكتب وصف الحملة مباشرة، أو مثال: غيّر الموقع إلى جدة' : 'Write the campaign description directly, or for example: change the location to Jeddah' ?>"></textarea>
        </label>
        <p class="muted" data-i18n="edit_example"><?= $arabic ? 'اكتب الوصف الجديد مباشرة، أو اطلب تغييراً محدداً مثل: غيّر الموقع إلى جدة.' : 'Write the new description directly, or request a specific change such as: change the location to Jeddah.' ?></p>
      <button class="primary" type="submit" data-i18n="update_idea"><?= $arabic ? 'حدّث الفكرة' : 'Update the idea' ?></button>
    </form>
    <p id="edit-status" class="muted"></p>
    <?php if ($uploadMedia): ?>
      <div class="media-grid compact-media">
        <?php foreach ($uploadMedia as $item): ?>
          <?php $kind = (string) $item['kind']; ?>
          <article class="media-card">
            <p><?= e((string) $item['original_name']) ?></p>
            <p class="muted"><?= e($arabic ? ($kind === 'video' ? 'فيديو' : ($kind === 'audio' ? 'صوت' : 'صورة')) : ucfirst($kind)) ?></p>
            <form method="post" action="/app/media/delete.php">
              <input type="hidden" name="csrf" value="<?= $csrf ?>">
              <input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
              <button type="submit" class="quiet" data-i18n="delete"><?= $arabic ? 'حذف' : 'Delete' ?></button>
            </form>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?php if (($_GET['delete_error'] ?? '') === '1'): ?>
      <p class="alert" data-i18n="delete_failed"><?= $arabic ? 'تعذر حذف الحملة.' : 'The campaign could not be deleted.' ?></p>
    <?php endif; ?>
    <details class="delete-campaign">
      <summary data-i18n="delete_campaign"><?= $arabic ? 'حذف الحملة' : 'Delete campaign' ?></summary>
      <p data-i18n="delete_warning"><?= $arabic ? 'هذا يحذف الحملة ونصها وملفاتها نهائياً.' : 'This permanently removes the campaign, its text, and its files.' ?></p>
      <form method="post" action="/campaign-delete.php">
        <input type="hidden" name="csrf" value="<?= $csrf ?>">
        <input type="hidden" name="campaign_id" value="<?= $id ?>">
        <button class="danger" type="submit" data-i18n="delete_confirm_button"><?= $arabic ? 'احذف نهائياً' : 'Delete permanently' ?></button>
      </form>
    </details>
  </section>

  <?php if ($featStrategy): ?>
  <section class="panel" id="strategy" data-panel="strategy" data-flow="content">
    <h2 data-i18n="strategy_title"><?= $arabic ? 'استراتيجية الحملة' : 'Campaign strategy' ?></h2>
    <p class="muted stage-credit-line" data-stage-credit="strategy" data-cost="<?= (int) $pp['strategy_copy'] ?>"><?= $arabic
      ? ('تكلفة الاستراتيجية: ' . (int) $pp['strategy_copy'] . ' نقاط — تُخصم بعد نجاح التوليد فقط.')
      : ('Strategy cost: ' . (int) $pp['strategy_copy'] . ' points — charged only after successful generation.') ?></p>
    <?php if ($strategyDoc === null): ?>
      <p class="empty" data-i18n="no_strategy"><?= $arabic ? 'ما فيه استراتيجية بعد. ابنِها من ملخص الحملة.' : 'No strategy yet. Build it from the campaign brief.' ?></p>
      <p class="muted notice" data-stage-dep="strategy"><?= $arabic
        ? 'توليد الاستراتيجية والنص يعتمد على مزود النص المدفوع (DeepSeek أو Groq عبر /app/ai/generate.php) ويخصم 5 نقاط بعد نجاح التوليد. التعديل والاعتماد يظهران فقط بعد وجود مخرجات محفوظة.'
        : 'Strategy and copy generation require the paid text provider (DeepSeek or Groq via /app/ai/generate.php) and deduct 5 points after a successful run. Edit and approve appear only after saved outputs exist.' ?></p>
    <?php else: ?>
      <article class="strategy-card">
        <?php if ($strategyApproved): ?><p class="badge" data-i18n="strategy_approved"><?= $arabic ? 'معتمدة' : 'Approved' ?></p><?php endif; ?>
        <?php foreach (rateb_strategy_keys() as $key): ?>
          <?php $parts = rateb_field_parts($strategyDoc[$key] ?? null); if ($parts === []) { continue; } ?>
          <h3 data-i18n="strategy_<?= e($key) ?>"><?= e($strategyLabels[$key]) ?></h3>
          <?php foreach ($parts as $part): ?>
            <?php if ($part['code'] !== ''): ?>
              <span class="eyebrow" data-i18n="<?= $part['code'] === 'ar' ? 'lang_ar' : 'lang_en' ?>"><?= e($part['code'] === 'ar' ? ($arabic ? 'العربية' : 'Arabic') : ($arabic ? 'الإنجليزية' : 'English')) ?></span>
            <?php endif; ?>
            <p><?= nl2br(e($part['text'])) ?></p>
          <?php endforeach; ?>
        <?php endforeach; ?>
      </article>
      <details class="text-edit">
        <summary><?= $arabic ? 'تعديل الاستراتيجية' : 'Edit strategy' ?></summary>
        <form method="post" action="/app/content/text-save.php">
          <input type="hidden" name="csrf" value="<?= $csrf ?>">
          <input type="hidden" name="campaign_id" value="<?= $id ?>">
          <input type="hidden" name="kind" value="strategy">
          <?php foreach (rateb_strategy_keys() as $key): ?>
            <?php $parts = rateb_field_parts($strategyDoc[$key] ?? null); $current = $parts[0]['text'] ?? ''; ?>
            <label>
              <span><?= e($strategyLabels[$key]) ?></span>
              <textarea name="field[<?= e($key) ?>]" rows="2"><?= e($current) ?></textarea>
            </label>
          <?php endforeach; ?>
          <button class="primary" type="submit"><?= $arabic ? 'حفظ التعديل' : 'Save edit' ?></button>
        </form>
      </details>
    <?php endif; ?>
    <div class="action-row">
      <?php if ($strategyDoc !== null && !$strategyApproved): ?>
        <form method="post" action="/app/content/approve.php">
          <input type="hidden" name="csrf" value="<?= $csrf ?>">
          <input type="hidden" name="campaign_id" value="<?= $id ?>">
          <input type="hidden" name="kind" value="strategy">
          <button class="primary" type="submit" data-i18n="approve_strategy"><?= $arabic ? 'اعتماد الاستراتيجية' : 'Approve Strategy' ?></button>
        </form>
      <?php endif; ?>
      <form id="strategy-form" data-ai="1" data-status="strategy-status" data-busy="generating_strategy" data-locked="<?= $strategyApproved ? '1' : '0' ?>">
        <input type="hidden" name="csrf" value="<?= $csrf ?>">
        <input type="hidden" name="campaign_id" value="<?= $id ?>">
        <input type="hidden" name="stage" value="strategy">
        <input type="hidden" name="confirm" value="0">
        <button class="<?= $strategyDoc ? 'quiet' : 'primary' ?>" type="submit" data-i18n="<?= $strategyDoc ? 'regenerate' : 'start_strategy' ?>"><?= $strategyDoc ? ($arabic ? 'إعادة توليد' : 'Regenerate') : ($arabic ? 'ابدأ الاستراتيجية' : 'Start Strategy') ?></button>
      </form>
    </div>
    <p id="strategy-status" class="muted"></p>
  </section>
  <?php endif; ?>

  <?php if ($featCopy): ?>
  <section class="panel" id="copy" data-panel="copy" data-flow="content">
    <h2 data-i18n="copy_title"><?= $arabic ? 'نصوص الحملة' : 'Campaign copy' ?></h2>
    <p class="muted stage-credit-line" data-stage-credit="copy" data-cost="<?= (int) $pp['strategy_copy'] ?>"><?= $arabic
      ? ('تكلفة النص الإعلاني: ' . (int) $pp['strategy_copy'] . ' نقاط — تُخصم بعد نجاح التوليد فقط.')
      : ('Ad copy cost: ' . (int) $pp['strategy_copy'] . ' points — charged only after successful generation.') ?></p>
    <?php if (!$strategyGate): ?>
      <p class="empty" data-i18n="copy_locked"><?= $arabic ? 'اعتمد الاستراتيجية أولًا، ثم يكتب رَتِّب النصوص.' : 'Approve the strategy first, then RATEB writes the copy.' ?></p>
    <?php else: ?>
      <?php if ($copyRows === []): ?>
        <p class="empty" data-i18n="no_copy"><?= $arabic ? 'النصوص جاهزة للكتابة من الاستراتيجية المعتمدة.' : 'Copy is ready to write from the approved strategy.' ?></p>
      <?php endif; ?>
      <?php foreach (rateb_copy_types() as $type): ?>
        <?php if (!isset($copyRows[$type])) { continue; } ?>
        <?php $row = $copyRows[$type]; $approved = (string) $row['approval_status'] === 'approved'; $copyId = 'copy-' . (int) $row['id']; ?>
        <article class="copy-card" data-output-id="<?= (int) $row['id'] ?>" data-output-type="<?= e($type) ?>" data-approved="<?= $approved ? '1' : '0' ?>">
          <h3 data-i18n="type_<?= e($type) ?>"><?= e($copyLabels[$type] ?? $type) ?></h3>
          <div id="<?= e($copyId) ?>" class="copy-body">
            <?php $socialPack = $type === 'social_posts' ? json_decode((string) $row['content'], true) : null; ?>
            <?php if (is_array($socialPack) && (isset($socialPack['snapchat']) || isset($socialPack['instagram']) || isset($socialPack['x']) || isset($socialPack['google_ads']))): ?>
              <div class="social-tabs">
                <?php
                  $nets = ['snapchat' => 'Snapchat', 'instagram' => 'Instagram', 'x' => 'X', 'google_ads' => 'Google Ads'];
                  foreach ($nets as $net => $netLabel):
                    if (!isset($socialPack[$net])) { continue; }
                    $netId = $copyId . '-' . $net;
                    $blob = $socialPack[$net];
                    $text = is_string($blob) ? $blob : '';
                    if (is_array($blob)) {
                        $lines = [];
                        foreach ((array) ($blob['headlines'] ?? []) as $line) { $lines[] = (string) $line; }
                        foreach ((array) ($blob['descriptions'] ?? []) as $line) { $lines[] = (string) $line; }
                        $text = implode("\n", $lines);
                    }
                ?>
                  <article class="social-card">
                    <span class="badge"><?= e($netLabel) ?></span>
                    <div id="<?= e($netId) ?>">
                      <?php if (is_array($blob)): ?>
                        <?php foreach ((array) ($blob['headlines'] ?? []) as $line): ?><p><?= e((string) $line) ?></p><?php endforeach; ?>
                        <?php foreach ((array) ($blob['descriptions'] ?? []) as $line): ?><p><?= e((string) $line) ?></p><?php endforeach; ?>
                      <?php else: ?>
                        <p><?= nl2br(e((string) $blob)) ?></p>
                      <?php endif; ?>
                    </div>
                    <div class="action-row">
                      <button type="button" class="quiet" data-copy="<?= e($netId) ?>"><?= $arabic ? 'نسخ' : 'Copy' ?></button>
                      <form data-ai="1" data-status="copy-status" data-busy="generating_copy" data-locked="<?= $approved ? '1' : '0' ?>">
                        <input type="hidden" name="csrf" value="<?= $csrf ?>">
                        <input type="hidden" name="campaign_id" value="<?= $id ?>">
                        <input type="hidden" name="stage" value="copy">
                        <input type="hidden" name="output_type" value="<?= e($net) ?>">
                        <input type="hidden" name="confirm" value="0">
                        <button class="quiet" type="submit"><?= $arabic ? 'إعادة هذه المنصة' : 'Regenerate this network' ?></button>
                      </form>
                    </div>
                  </article>
                <?php endforeach; ?>
              </div>
            <?php else: ?>
              <?php foreach (rateb_field_parts((string) $row['content']) as $part): ?>
                <?php if ($part['code'] !== ''): ?><span class="eyebrow" data-i18n="<?= $part['code'] === 'ar' ? 'lang_ar' : 'lang_en' ?>"><?= e($part['code'] === 'ar' ? ($arabic ? 'العربية' : 'Arabic') : ($arabic ? 'الإنجليزية' : 'English')) ?></span><?php endif; ?>
                <p><?= nl2br(e($part['text'])) ?></p>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
          <?php $copyState = (string) ($row['approval_status'] ?? 'draft'); if (!in_array($copyState, ['draft', 'review', 'approved'], true)) { $copyState = 'draft'; } $stateLabel = ['draft' => $arabic ? 'مسودة' : 'Draft', 'review' => $arabic ? 'مراجعة' : 'Review', 'approved' => $arabic ? 'معتمد' : 'Approved'][$copyState]; ?>
          <p class="badge"><?= e($stateLabel) ?><?php if (!empty($row['publish_on'])): ?> · <?= e((string) $row['publish_on']) ?><?php endif; ?></p>
          <div class="action-row">
            <button type="button" class="quiet" data-copy="<?= e($copyId) ?>" data-i18n="copy_button"><?= $arabic ? 'نسخ' : 'Copy' ?></button>
            <form data-ai="1" data-status="copy-status" data-busy="generating_copy" data-locked="<?= $approved ? '1' : '0' ?>">
              <input type="hidden" name="csrf" value="<?= $csrf ?>">
              <input type="hidden" name="campaign_id" value="<?= $id ?>">
              <input type="hidden" name="stage" value="copy">
              <input type="hidden" name="output_type" value="<?= e($type) ?>">
              <input type="hidden" name="confirm" value="0">
              <button class="quiet" type="submit" data-i18n="regenerate"><?= $arabic ? 'إعادة توليد' : 'Regenerate' ?></button>
            </form>
              <form method="post" action="/app/content/approve.php">
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="campaign_id" value="<?= $id ?>">
                <input type="hidden" name="output_id" value="<?= (int) $row['id'] ?>">
                <select name="approval_status">
                  <option value="draft" <?= $copyState === 'draft' ? 'selected' : '' ?>><?= $arabic ? 'مسودة' : 'Draft' ?></option>
                  <option value="review" <?= $copyState === 'review' ? 'selected' : '' ?>><?= $arabic ? 'مراجعة' : 'Review' ?></option>
                  <option value="approved" <?= $copyState === 'approved' ? 'selected' : '' ?>><?= $arabic ? 'اعتماد' : 'Approved' ?></option>
                </select>
                <input type="date" name="publish_on" value="<?= e((string) ($row['publish_on'] ?? '')) ?>">
                <button class="primary" type="submit"><?= $arabic ? 'حفظ الحالة' : 'Save status' ?></button>
              </form>
            <details class="text-edit">
              <summary><?= $arabic ? 'تعديل' : 'Edit' ?></summary>
              <form method="post" action="/app/content/text-save.php">
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="campaign_id" value="<?= $id ?>">
                <input type="hidden" name="kind" value="copy">
                <input type="hidden" name="output_id" value="<?= (int) $row['id'] ?>">
                <textarea name="text" rows="4"><?php
                  $editText = '';
                  foreach (rateb_field_parts((string) $row['content']) as $part) {
                      if ($part['text'] !== '') { $editText = $part['text']; break; }
                  }
                  echo e($editText);
                ?></textarea>
                <button class="primary" type="submit"><?= $arabic ? 'حفظ التعديل' : 'Save edit' ?></button>
              </form>
            </details>
          </div>
        </article>
      <?php endforeach; ?>
      <form id="copy-form" data-ai="1" data-status="copy-status" data-busy="generating_copy" data-locked="<?= $copyApproved ? '1' : '0' ?>">
        <input type="hidden" name="csrf" value="<?= $csrf ?>">
        <input type="hidden" name="campaign_id" value="<?= $id ?>">
        <input type="hidden" name="stage" value="copy">
        <input type="hidden" name="confirm" value="0">
        <button class="primary" type="submit" data-i18n="<?= $copyRows ? 'regenerate_copy' : 'start_copy' ?>"><?= $copyRows ? ($arabic ? 'إعادة توليد' : 'Regenerate') : ($arabic ? 'ابدأ كتابة الإعلان' : 'Generate Copy') ?></button>
      </form>
      <p id="copy-status" class="muted"></p>
      <?php if ($copyApproved || (!$featCopy && $strategyGate)): ?>
        <div class="action-row flow-continue">
          <button type="button" class="primary" data-open="images"><?= $arabic ? 'متابعة إلى الهوية البصرية' : 'Continue to visual identity' ?></button>
          <button type="button" class="quiet" data-open="produce"><?= $arabic ? 'تخطَّ الصور إلى الإنتاج' : 'Skip images to production' ?></button>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <section class="panel" id="images" data-panel="images" data-flow="images">
    <p class="flow-kicker" data-i18n="stage_images"><?= $arabic ? '02 — الهوية البصرية' : '02 — Visual identity' ?></p>
    <h2>
      <span data-i18n="stage_images"><?= $arabic ? 'الصور' : 'Images' ?></span>
      <em class="optional-tag" data-i18n="optional_label"><?= $arabic ? 'اختياري' : 'Optional' ?></em>
    </h2>
    <p class="muted" data-i18n="images_optional_lead"><?= $arabic
      ? 'مرحلة اختيارية: ولّد صورة بالذكاء أو ارفع من جهازك، أو تخطَّ إلى الإنتاج — إن تخطّيت سنستخدم صورة افتراضية لفيديو الإعلان.'
      : 'Optional stage: generate an AI image, upload from your device, or skip to production — if you skip, a default plate is used for the ad video.' ?></p>
    <p class="muted stage-credit-line" data-stage-credit="images" data-cost="<?= (int) $pp['image'] ?>"><?= $arabic
      ? ('تكلفة هذه المرحلة: ' . (int) $pp['image'] . ' نقطة لكل صورة مولَّدة.')
      : ('Stage cost: ' . (int) $pp['image'] . ' points per generated image.') ?></p>
    <?php if ($featAiImage): ?>
    <p id="image-loader" class="notice stage-status" hidden><span class="loader" aria-hidden="true"></span><?= $arabic ? 'جاري تجهيز الصورة' : 'Preparing the image' ?></p>
    <?php endif; ?>
    <?php if ($copyGate || $campaignImages !== []): ?>
      <form class="attach-image" method="post" action="/app/media/upload.php" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= $csrf ?>">
        <input type="hidden" name="campaign_id" value="<?= $id ?>">
        <input type="hidden" name="kind" value="image">
        <input type="hidden" name="panel" value="images">
        <label>
          <span data-i18n="attach_images"><?= $arabic ? 'أرفق صورًا من جهازك (اختياري)' : 'Attach images from your device (optional)' ?></span>
          <input type="file" name="file" accept="image/jpeg,image/png,image/webp,image/gif" required>
        </label>
        <button class="primary" type="submit" data-i18n="attach_images_button"><?= $arabic ? 'أرفق الصورة' : 'Attach image' ?></button>
      </form>
    <?php endif; ?>
    <?php if (($_GET['credits'] ?? '') === '1'): ?>
      <p class="notice is-error"><?= $arabic ? 'الرصيد لا يكفي لاعتماد الصورة.' : 'Not enough credits to approve this image.' ?></p>
    <?php endif; ?>
    <?php if (($_GET['media_error'] ?? '') !== ''): ?>
      <p class="notice is-error" data-i18n="attach_failed"><?= $arabic ? 'تعذر إرفاق الصورة. استخدم JPG أو PNG أو WEBP بحجم مناسب.' : 'The image could not be attached. Use a JPG, PNG, or WEBP file within the size limit.' ?></p>
    <?php endif; ?>
    <?php if ($campaignImages): ?>
      <div class="media-grid generated-images">
        <?php foreach ($campaignImages as $item): ?>
          <article class="media-card">
            <button type="button" class="image-preview" data-kind="image" data-src="/app/media/file.php?id=<?= (int) $item['id'] ?>">
              <img src="/app/media/file.php?id=<?= (int) $item['id'] ?>" alt="">
            </button>
            <?php
              $origName = (string) ($item['original_name'] ?? '');
              if (preg_match('/ratio-(1x1|4x5|9x16)/', $origName, $ratioMatch)): ?>
              <p class="badge"><?= e(str_replace('x', ':', $ratioMatch[1])) ?></p>
            <?php endif;
              if (str_contains($origName, 'nanobanana21')): ?>
              <p class="badge">Nano Banana 2.1</p>
            <?php endif; ?>
            <form method="post" action="/app/media/delete.php">
              <input type="hidden" name="csrf" value="<?= $csrf ?>">
              <input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
              <input type="hidden" name="panel" value="images">
              <button type="submit" class="quiet" data-i18n="delete"><?= $arabic ? 'حذف' : 'Delete' ?></button>
            </form>
            <?php if ($featAiImage && (string) ($item['source'] ?? '') === 'ai' && (string) ($item['approval_status'] ?? 'draft') !== 'approved'): ?>
            <form method="post" action="/app/media/approve.php">
              <input type="hidden" name="csrf" value="<?= $csrf ?>">
              <input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
              <button type="submit" class="primary"><?= $arabic ? 'اعتماد الصورة' : 'Approve image' ?></button>
            </form>
            <?php elseif ((string) ($item['approval_status'] ?? '') === 'approved'): ?>
            <p class="badge"><?= $arabic ? 'معتمدة' : 'Approved' ?></p>
            <?php endif; ?>
          </article>
        <?php endforeach; ?>
      </div>
    <?php elseif (!$copyGate): ?>
      <p class="empty" data-i18n="images_need_copy"><?= $arabic ? 'اعتمد النص أولًا، ثم ابدأ الصور.' : 'Approve the copy first, then start the images.' ?></p>
    <?php else: ?>
      <p class="empty" data-i18n="images_empty"><?= $featAiImage
        ? ($arabic ? 'اختياري — لم تُولَّد صورة بعد. ابدأ التوليد أو أرفق صورة، أو تخطَّ للإنتاج.' : 'Optional — no image yet. Generate or attach one, or skip to production.')
        : ($arabic ? 'اختياري — أرفق صورة من جهازك، أو تخطَّ للإنتاج.' : 'Optional — attach an image from your device, or skip to production.') ?></p>
    <?php endif; ?>
    <?php if ($copyGate): ?>
      <div class="action-row flow-continue">
        <button type="button" class="primary" data-open="produce"><?= $arabic ? ($campaignImages !== [] ? 'متابعة إلى إنتاج الإعلان' : 'تخطَّ إلى إنتاج الإعلان') : ($campaignImages !== [] ? 'Continue to ad production' : 'Skip to ad production') ?></button>
      </div>
    <?php endif; ?>
  </section>
  <?php if ($featVoice): ?>
  <section class="panel" id="voice" data-panel="voice" data-flow="produce">
    <p class="flow-kicker" data-i18n="stage_produce"><?= $arabic ? '03 — إنتاج الإعلان' : '03 — Ad production' ?></p>
    <h2 data-i18n="stage_voice"><?= $arabic ? 'الصوت' : 'Voice' ?></h2>
    <p class="muted stage-credit-line" data-stage-credit="voice" data-cost="0"><?= $arabic
      ? 'أصوات همسة المعتمدة (هبة/فهد): بدون خصم من رصيد العميل. مزودات أخرى قد تُحسب بالنقطة.'
      : 'Approved Hamsa voices (Hiba/Fahd): no customer-wallet charge. Other providers may use points.' ?></p>
    <?php
      $savedVoiceGender = strtolower(trim((string) ($brief['voice_gender'] ?? '')));
      if ($savedVoiceGender === 'f') {
          $savedVoiceGender = 'female';
      }
      if ($savedVoiceGender === 'm') {
          $savedVoiceGender = 'male';
      }
      if ($savedVoiceGender !== 'female' && $savedVoiceGender !== 'male') {
          $savedVoiceGender = '';
      }
      $savedVoiceId = preg_replace('/[^a-zA-Z0-9_\-.]/', '', (string) ($brief['voice_id'] ?? '')) ?? '';
      if ($savedVoiceGender === '' && $savedVoiceId !== '') {
          if (stripos($savedVoiceId, 'nouf') !== false || stripos($savedVoiceId, 'hiba') !== false) {
              $savedVoiceGender = 'female';
          } elseif (stripos($savedVoiceId, 'seraj') !== false || stripos($savedVoiceId, 'fahd') !== false) {
              $savedVoiceGender = 'male';
          }
      }
      if ($savedVoiceGender === 'female' && ($savedVoiceId === '' || stripos($savedVoiceId, 'seraj') !== false || stripos($savedVoiceId, 'fahd') !== false)) {
          $savedVoiceId = 'hamsa_ksa_hiba';
      }
      if ($savedVoiceGender === 'male' && ($savedVoiceId === '' || stripos($savedVoiceId, 'nouf') !== false || stripos($savedVoiceId, 'hiba') !== false)) {
          $savedVoiceId = 'hamsa_ksa_fahd';
      }
      $femaleVoiceChecked = $savedVoiceGender === 'female';
      $maleVoiceChecked = $savedVoiceGender !== 'female';
    ?>
    <form id="voiceForm" data-status="stage-status" data-voice-library data-voice-choose="1" autocomplete="off"
      data-campaign-id="<?= (int) $id ?>"
      data-saved-gender="<?= e($savedVoiceGender) ?>"
      data-saved-voice="<?= e($savedVoiceId) ?>"
      data-csrf="<?= e($csrf) ?>">
        <input type="hidden" name="csrf" value="<?= $csrf ?>">
        <input type="hidden" name="campaign_id" value="<?= $id ?>">
        <div class="voice-filters">
          <fieldset class="voice-gender" data-voice-gender-group>
            <legend><?= $arabic ? 'الجنس' : 'Gender' ?></legend>
            <label><input type="radio" name="gender" value="female" data-voice-gender autocomplete="off"<?= $femaleVoiceChecked ? ' checked' : '' ?>> <?= $arabic ? 'أنثى' : 'Female' ?></label>
            <label><input type="radio" name="gender" value="male" data-voice-gender autocomplete="off"<?= $maleVoiceChecked ? ' checked' : '' ?>> <?= $arabic ? 'ذكر' : 'Male' ?></label>
          </fieldset>
          <input type="search" data-voice-search placeholder="<?= $arabic ? 'ابحث بالاسم' : 'Search by name' ?>">
          <select data-voice-country><option value=""><?= $arabic ? 'اختر الدولة' : 'Choose a country' ?></option></select>
          <select data-voice-dialect disabled><option value=""><?= $arabic ? 'اختر اللهجة' : 'Choose a dialect' ?></option></select>
        </div>
        <p class="muted" data-voice-note><?= $arabic ? 'اختر الجنس أولاً، ثم الصوت المعتمد (هبة / فهد).' : 'Choose gender first, then the approved voice (Hiba / Fahd).' ?></p>
        <div class="voice-picks" data-voice-picks></div>
        <label class="goal-pick">
          <span><?= $arabic ? 'نبرة الصوت' : 'Voice tone' ?></span>
          <select name="tone">
            <option value="enthusiastic" selected><?= $arabic ? 'حماسي للإعلانات' : 'Enthusiastic' ?></option>
            <option value="corporate"><?= $arabic ? 'رسمي للشركات' : 'Corporate' ?></option>
            <option value="soft"><?= $arabic ? 'هادئ ولطيف' : 'Soft' ?></option>
          </select>
        </label>
        <p class="muted"><?= $arabic ? '١) اختر ذكر أو أنثى. ٢) الصوت المعتمد للإعلان السعودي: هبة (أنثى) أو فهد (ذكر) عبر همسة. لن يُستبدل بجنس آخر تلقائياً.' : '1) Choose Male or Female. 2) Approved Saudi ad voices: Hiba (female) or Fahd (male) via Hamsa. The opposite gender is never substituted automatically.' ?></p>
        <?php if ($voiceEnglishBlocked): ?>
          <p class="notice is-error"><?= e(rateb_ui_error('voice_english')) ?></p>
        <?php endif; ?>
        <?php if ($approvedVoiceScript !== ''): ?>
          <p class="notice"><?= $arabic ? 'الكلام المعتمد الذي سيُقرأ:' : 'The approved words that will be spoken:' ?> <?= e($approvedVoiceScript) ?></p>
        <?php endif; ?>
        <?php if ($storedVoiceScript !== '' && $storedVoiceScript !== $approvedVoiceScript): ?>
          <p class="muted"><?= $arabic ? 'آخر تسجيل محفوظ:' : 'Last saved recording:' ?> <?= e($storedVoiceScript) ?></p>
        <?php endif; ?>
        <button class="primary" type="submit"<?= $voiceEnglishBlocked ? ' disabled' : '' ?>><?= $arabic ? 'ولّد الصوت المختار' : 'Generate the selected voice' ?></button>
        <audio data-voice-player class="voice-preview" controls preload="none" hidden></audio>
      </form>
    <?php if ($storedVoiceScript !== '' && $approvedVoiceScript === ''): ?>
      <p class="notice"><?= $arabic ? 'آخر تسجيل محفوظ:' : 'Last saved recording:' ?> <?= e($storedVoiceScript) ?></p>
    <?php endif; ?>
    <?php if ($campaignVoices): ?>
      <?php foreach ($campaignVoices as $item): ?>
        <article class="media-card">
          <audio class="<?= $item === $campaignVoices[0] ? 'card-voice' : '' ?>" controls preload="metadata" src="/app/media/file.php?id=<?= (int) $item['id'] ?>"<?= $item === $campaignVoices[0] && (string) ($_GET['play'] ?? '') === '1' ? ' autoplay' : '' ?>></audio>
          <form method="post" action="/app/media/delete.php">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
            <input type="hidden" name="panel" value="voice">
            <button type="submit" class="quiet" data-i18n="delete"><?= $arabic ? 'حذف' : 'Delete' ?></button>
          </form>
        </article>
      <?php endforeach; ?>
    <?php elseif (!$copyGate): ?>
      <p class="empty" data-i18n="voice_need_copy"><?= $arabic ? 'اعتمد النص أولًا، ثم ابدأ الصوت.' : 'Approve the copy first, then start the voice.' ?></p>
    <?php else: ?>
      <p class="empty" data-i18n="voice_empty"><?= $arabic ? 'الصوت يُقرأ من النص المعتمد. ابدأ من بطاقة الصوت.' : 'The voice reads the approved copy. Start from the Voice card.' ?></p>
    <?php endif; ?>
  </section>
  <?php endif; ?>
  <section class="panel" id="video" data-panel="video" data-flow="produce">
    <?php if (!$featVoice): ?>
      <p class="flow-kicker" data-i18n="stage_produce"><?= $arabic ? '03 — إنتاج الإعلان' : '03 — Ad production' ?></p>
    <?php endif; ?>
    <h2 data-i18n="stage_video"><?= $arabic ? 'الفيديو' : 'Video' ?></h2>
    <div class="produce-estimate" data-produce-estimate>
      <p class="muted stage-credit-line" data-stage-credit="video" data-cost="<?= (int) $pp['video_per_5s'] ?>"><?= $arabic
        ? ('تكلفة الفيديو: ' . (int) $pp['storyboard'] . ' نقطة للستوري بورد + ' . (int) $pp['video_per_5s'] . ' نقطة لكل 5 ثوانٍ.')
        : ('Video cost: ' . (int) $pp['storyboard'] . ' pts storyboard + ' . (int) $pp['video_per_5s'] . ' pts per 5 seconds.') ?></p>
      <?php if (!$previewCompletedVideo && !$isSettled && !$isCancelledOrExpired): ?>
      <p class="campaign-produce-total" data-produce-total-line>
        <?= $arabic
          ? ('تقدير قبل التنفيذ: ستوري بورد + فيديو ≈ <strong data-produce-total-value>—</strong> نقطة (صوت همسة بدون نقاط) — يُضاف إلى المستحق عند الاعتماد بعد إنتاج الفيديو.')
          : ('Estimate before run: storyboard + video ≈ <strong data-produce-total-value>—</strong> pts (Hamsa voice is free) — added to the amount due on approval once the video is produced.') ?>
      </p>
      <?php endif; ?>
    </div>
    <?php if ($featVideo): ?>
    <?php if ($approvedVideo): ?>
      <p class="badge"><?= $arabic ? 'الفيديو معتمد' : 'Video approved' ?></p>
    <?php endif; ?>
    <?php
      $board = [];
      if ($videoJob && trim((string) ($videoJob['storyboard'] ?? '')) !== '') {
          $decodedBoard = json_decode((string) $videoJob['storyboard'], true);
          if (is_array($decodedBoard)) {
              $board = $decodedBoard;
          }
      }
      if ($board === [] && $campaignImages !== []) {
          $boardLines = [];
          foreach (['social_posts', 'ad_copy'] as $copyType) {
              if (isset($copyRows[$copyType])) {
                  $boardLines[] = (string) $copyRows[$copyType]['content'];
              }
          }
          $board = rateb_video_storyboard($campaign, is_array($strategyDoc) ? $strategyDoc : [], $boardLines, $campaignImages, 10, [], $arabic ? 'ar' : 'en');
      }
    ?>
    <?php if ($board !== []): ?>
      <div class="social-tabs">
        <?php foreach ($board as $scene): ?>
          <article class="social-card">
            <span class="badge"><?= $arabic ? 'مشهد' : 'Scene' ?> <?= (int) ($scene['scene'] ?? 0) ?> · <?= (int) ($scene['duration'] ?? 0) ?>s<?= isset($scene['ratio']) ? ' · ' . e((string) $scene['ratio']) : '' ?></span>
            <p><strong><?= $arabic ? 'الصورة' : 'Visual' ?></strong> <?= e((string) ($scene['visual'] ?? $scene['prompt'] ?? '')) ?></p>
            <p><strong><?= $arabic ? 'التعليق' : 'Voiceover' ?></strong> <?= e((string) ($scene['voiceover'] ?? '')) ?></p>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?php if (!$videoConfigured): ?>
      <p class="notice is-error"><?= e(rateb_video_message('not_configured', $arabic)) ?></p>
    <?php elseif (!$videoJob || (string) $videoJob['status'] !== 'failed'): ?>
      <p class="muted"><?= $arabic ? 'توليد مباشر من الفكرة إلى فيديو سينمائي متحرك مع تعليق عربي وموسيقى ومؤثرات — بدون خطوات صور/صوت منفصلة وبدون طابور.' : 'Direct idea → cinematic moving video with Arabic voice-over, music and SFX — no separate image/voice steps, no customer queue.' ?></p>
    <?php endif; ?>
    <form id="videoGenerate" method="post" action="/app/ai/direct-produce.php" enctype="multipart/form-data" data-video-generate="1" data-direct="1" data-campaign="<?= $id ?>"<?= $videoRunning ? ' data-running="1"' : '' ?>>
      <input type="hidden" name="csrf" value="<?= $csrf ?>">
      <input type="hidden" name="campaign_id" value="<?= $id ?>">
      <input type="hidden" name="seconds" id="video-seconds" value="10">
      <input type="hidden" name="style" value="cinematic">
      <input type="hidden" name="voice" value="hamsa_ksa_fahd">
      <?php rateb_campaign_duration_select($videoDurations, $arabic); ?>
      <label class="muted">
        <span><?= $arabic ? 'صورة مرجعية (اختياري) — الافتراضي نص إلى فيديو' : 'Reference image (optional) — default is Text-to-Video' ?></span>
        <input type="file" name="reference_image" accept="image/jpeg,image/png,image/webp">
      </label>
      <p class="muted"><?= $arabic ? 'الافتراضي للاختبار: عطر رجالي فاخر · ١٠ ثوانٍ · سينمائي · صوت سعودي رجالي.' : 'Default test: luxury men’s perfume · 10s · cinematic · Saudi male voice.' ?></p>
      <button class="primary" type="submit"<?= ($videoConfigured && !$videoRunning) ? '' : ' disabled' ?>><?php
        if ($videoRunning) {
            echo e($arabic ? 'جاري تجهيز الفيديو…' : 'Preparing your video…');
        } elseif ($videoJob && (string) $videoJob['status'] === 'completed') {
            echo e($arabic ? 'إعادة التوليد' : 'Regenerate');
        } else {
            echo e($arabic ? 'توليد الفيديو النهائي' : 'Generate final video');
        }
      ?></button>
    </form>
    <p class="notice stage-status" id="video-gen-status"<?= $videoRunning ? '' : ' hidden' ?>><?php
      if ($videoRunning) {
          echo e($arabic
              ? 'فيديوك قيد التجهيز الآن. عادةً دقيقة إلى ثلاث دقائق — الصفحة تتحدّث تلقائياً، ويمكنك العودة لاحقاً. لم يُخصم رصيد إضافي لهذا الانتظار.'
              : 'Your video is being prepared now. Usually 1–3 minutes — this page updates automatically, and you can come back later. No extra credits are charged while you wait.');
      }
    ?></p>
    <?php if ($videoJob && (string) $videoJob['status'] === 'failed'): ?>
      <?php if ((string) $videoJob['error_code'] === 'package'): ?><?php elseif ((string) $videoJob['error_code'] === 'credits'): ?><p class="notice is-error"><a href="/?pricing=1#pricing"><?= e(rateb_video_message((string) $videoJob['error_code'], $arabic)) ?></a></p><?php else: ?><p class="notice is-error"><?= e(rateb_video_message((string) $videoJob['error_code'], $arabic)) ?></p><?php endif; ?>
    <?php endif; ?>
    <?php if ($videoJob && (string) $videoJob['status'] === 'completed' && (int) $videoJob['output_media_id'] > 0): ?>
      <article class="media-card">
        <p><?= $arabic ? 'معاينة الفيديو' : 'Preview Video' ?></p>
        <?php $sceneSeconds = 0; $localVideo = false; foreach (json_decode((string) $videoJob['storyboard'], true) ?: [] as $scene) { $sceneSeconds += (int) ($scene['duration'] ?? 0); $localVideo = $localVideo || !empty($scene['local']); } ?>
        <p class="muted"><?= e((string) $sceneSeconds) ?>s · 9:16 · <?= (string) $videoJob['approval_status'] === 'approved' ? ($arabic ? 'معتمد' : 'Approved') : ($arabic ? 'بانتظار الاعتماد' : 'Waiting for approval') ?></p>
        <?php if ($localVideo): ?><p class="badge"><?= $arabic ? 'فيديو سريع من صور حملتك مع حركة كاميرا وتعليق صوتي' : 'Fast video from your campaign images with camera motion and voiceover' ?></p><?php endif; ?>
        <video controls playsinline src="/app/media/file.php?id=<?= (int) $videoJob['output_media_id'] ?>"></video>
        <?php if ((string) $videoJob['approval_status'] !== 'approved'): ?>
          <form method="post" action="/app/ai/video-approve.php">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="campaign_id" value="<?= $id ?>">
            <input type="hidden" name="job_id" value="<?= (int) $videoJob['id'] ?>">
            <button class="primary" type="submit"><?= $arabic ? 'اعتماد الفيديو' : 'Approve Video' ?></button>
          </form>
        <?php endif; ?>
      </article>
    <?php endif; ?>
    <?php else: ?>
      <p class="muted"><?= $arabic ? 'إنشاء فيديو رَتِّب غير متاح حاليًا. ارفع فيديو من جهازك.' : 'RATEB video creation is unavailable. Upload a video from your device.' ?></p>
    <?php endif; ?>
    <h3><?= $arabic ? 'فيديو مرفوع' : 'Uploaded video' ?></h3>
    <p class="muted"><?= $arabic ? 'الرفع اختياري للمرجع فقط — لا يُحتسب فيديو رَتِّب مكتملًا حتى يُنشأ ويُعتمد من الحملة.' : 'Upload is optional reference only — it does not count as a completed RATEB video until one is generated and approved for this campaign.' ?></p>
    <form class="attach-image" method="post" action="/app/media/upload.php?campaign_id=<?= $id ?>&panel=video" enctype="multipart/form-data" data-video-upload="1" data-max-seconds="<?= $videoMax ?>" data-status="stage-status">
      <input type="hidden" name="csrf" value="<?= $csrf ?>">
      <input type="hidden" name="campaign_id" value="<?= $id ?>">
      <input type="hidden" name="kind" value="video">
      <input type="hidden" name="panel" value="video">
      <label>
        <span data-i18n="attach_video"><?= $arabic ? 'اختر ملف فيديو' : 'Choose a video file' ?></span>
        <input type="file" name="file" accept="video/*" required>
      </label>
      <button class="primary" type="submit" data-i18n="attach_video_button"><?= $uploadedVideos === [] ? ($arabic ? 'رفع فيديو' : 'Upload video') : ($arabic ? 'استبدال الفيديو المرفوع' : 'Replace uploaded video') ?></button>
    </form>
    <?php $mediaError = (string) ($_GET['media_error'] ?? ''); ?>
    <?php if ($mediaError === 'video_trim'): ?>
      <p class="notice is-error"><?= $arabic ? 'تعذر قراءة الفيديو واختصاره. جرّب ملفاً آخر.' : 'The video could not be read and shortened. Try another file.' ?></p>
    <?php elseif ($mediaError === 'type'): ?>
      <p class="notice is-error"><?= $arabic ? 'هذا الملف ليس فيديو.' : 'This file is not a video.' ?></p>
    <?php elseif ($mediaError !== ''): ?>
      <p class="notice is-error"><?= e($arabic ? 'تعذر إرفاق الفيديو.' : 'The video could not be attached.') ?></p>
    <?php endif; ?>
    <?php foreach ($uploadedVideos as $item): ?>
      <article class="media-card">
        <video controls playsinline src="/app/media/file.php?id=<?= (int) $item['id'] ?>"></video>
        <form method="post" action="/app/media/delete.php">
          <input type="hidden" name="csrf" value="<?= $csrf ?>">
          <input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
          <input type="hidden" name="panel" value="video">
          <button type="submit" class="quiet" data-i18n="delete"><?= $arabic ? 'حذف' : 'Delete' ?></button>
        </form>
      </article>
    <?php endforeach; ?>
  </section>
  <section class="panel ready-review" id="ready" data-panel="ready" data-flow="ready">
    <p class="flow-kicker" data-i18n="stage_ready"><?= $arabic ? '03 — إعلانك جاهز' : '03 — Your ad is ready' ?></p>
    <h2 data-i18n="stage_ready"><?= $arabic ? 'إعلانك جاهز' : 'Your ad is ready' ?></h2>
    <ul class="ready-checklist">
      <li class="<?= $contentDone ? 'is-done' : 'is-missing' ?>"><?= $arabic ? 'الفكرة' : 'Idea' ?> — <?= $contentDone ? ($arabic ? 'مكتمل' : 'done') : ($arabic ? 'غير مكتمل' : 'incomplete') ?></li>
      <li class="<?= $videoDone ? 'is-done' : 'is-missing' ?>"><?= $arabic ? 'الفيديو النهائي مع الصوت' : 'Final video with audio' ?> — <?= $videoDone ? ($arabic ? 'معتمد' : 'approved') : ($arabic ? 'غير مكتمل' : 'incomplete') ?></li>
    </ul>
    <?php if (!$videoDone): ?>
      <p class="empty studio-empty" data-i18n="stage_ready_next"><?= $arabic ? 'أكمل توليد الفيديو النهائي أولاً.' : 'Finish generating the final video first.' ?></p>
    <?php else: ?>
      <div class="studio-board">
        <div class="studio-screen">
          <p class="badge"><?php
            if ($isSettled) {
                echo $arabic ? 'معتمدة ومسددة مالياً' : 'Approved & settled';
            } elseif ($isCancelledOrExpired) {
                echo $status === 'expired'
                    ? ($arabic ? 'منتهية — لم تُخصم أي نقاط' : 'Expired — 0 points charged')
                    : ($arabic ? 'ملغاة — لم تُخصم أي نقاط' : 'Cancelled — 0 points charged');
            } else {
                echo $arabic ? 'معاينة مجانية — بانتظار الاعتماد' : 'Preview — awaiting approval';
            }
          ?></p>
          <?php $readyVideoId = ($featVideo && $previewCompletedVideo) ? (int) $previewCompletedVideo['output_media_id'] : 0; ?>
          <?php if ($readyVideoId > 0): ?>
            <article class="ready-video">
              <p class="eyebrow"><?= $arabic ? 'فيديو RATEB' : 'RATEB video' ?></p>
              <video controls<?= $isSettled ? '' : ' controlslist="nodownload"' ?> playsinline preload="metadata" src="/app/media/file.php?id=<?= $readyVideoId ?>"></video>
              <p class="ready-actions">
                <?php if ($isSettled): ?>
                  <a class="quiet" href="/app/media/file.php?id=<?= $readyVideoId ?>" download><?= $arabic ? 'تنزيل' : 'Download' ?></a>
                <?php endif; ?>
                <?php if ($featVideo && !$isSettled && !$isCancelledOrExpired): ?><button type="button" class="quiet" data-open="video"><?= $arabic ? 'إعادة التوليد' : 'Regenerate' ?></button><?php endif; ?>
              </p>
            </article>
          <?php elseif ($uploadedVideos !== []): ?>
            <article class="ready-video is-upload">
              <p class="eyebrow"><?= $arabic ? 'فيديو مرفوع' : 'Uploaded video' ?></p>
              <?php if ($featVideo): ?>
              <p class="muted"><?= $arabic ? 'هذا ملفك كما رفعته. إنشاء فيديو رَتِّب يركّب الصورة والصوت المعتمد في ملف جديد.' : 'This is the file you uploaded. Creating the RATEB video builds a new file from the approved image and voice.' ?></p>
              <?php rateb_campaign_duration_select($videoDurations, $arabic); ?>
              <p class="muted"><?= $arabic ? '٥ و١٠ ثوانٍ مجاناً لفيديوين في الشهر. ١٥ و٢٠ و٣٠ ثانية في الباقات المدفوعة.' : '5 and 10 seconds are free for two videos a month. 15, 20, and 30 seconds are on paid plans.' ?></p>
              <?php endif; ?>
              <?php foreach ($uploadedVideos as $item): ?>
                <video controls playsinline preload="metadata" src="/app/media/file.php?id=<?= (int) $item['id'] ?>"></video>
                <p class="ready-actions">
                  <?php if ($featVideo): ?><button class="primary" type="submit" form="videoGenerate"<?= ($videoConfigured && !$videoRunning) ? '' : ' disabled' ?>><?= $videoRunning ? ($arabic ? 'جاري تجهيز الفيديو…' : 'Preparing your video…') : ($arabic ? 'إنشاء فيديو رَتِّب' : 'Create the RATEB video') ?></button><?php endif; ?>
                  <a class="quiet" href="/app/media/file.php?id=<?= (int) $item['id'] ?>" download><?= $arabic ? 'تنزيل الملف المرفوع' : 'Download the uploaded file' ?></a>
                </p>
              <?php endforeach; ?>
              <?php if ($featVideo && $videoJob && (string) $videoJob['status'] === 'failed'): ?>
                <?php if ((string) $videoJob['error_code'] === 'package'): ?><?php elseif ((string) $videoJob['error_code'] === 'credits'): ?><p class="notice is-error"><a href="/?pricing=1#pricing"><?= e(rateb_video_message((string) $videoJob['error_code'], $arabic)) ?></a></p><?php else: ?><p class="notice is-error"><?= e(rateb_video_message((string) $videoJob['error_code'], $arabic)) ?></p><?php endif; ?>
              <?php endif; ?>
              <?php if ($featVideo): ?><p class="notice stage-status" data-video-status hidden></p><?php endif; ?>
            </article>
          <?php else: ?>
            <p class="empty studio-empty"><?= $arabic ? 'لا يوجد فيديو لهذه الحملة.' : 'This campaign has no video.' ?></p>
          <?php endif; ?>
        </div>
        <aside class="studio-notes">
          <article class="strategy-card ready-copy">
            <h3><?= e((string) $campaign['title']) ?></h3>
            <?php if ($shownVoiceScript !== ''): ?><p><?= e($shownVoiceScript) ?></p><?php endif; ?>
            <?php foreach (rateb_copy_types() as $type): ?>
              <?php if (!isset($copyRows[$type]) || (string) $copyRows[$type]['approval_status'] !== 'approved') continue; ?>
              <h3><?= e($copyLabels[$type] ?? $type) ?></h3>
              <?php foreach (rateb_field_parts((string) $copyRows[$type]['content']) as $part): ?>
                <p><?= nl2br(e($part['text'])) ?></p>
              <?php endforeach; ?>
            <?php endforeach; ?>
          </article>
          <?php if ($campaignImages): ?>
            <div class="studio-stills">
              <?php foreach ($campaignImages as $item): ?>
                <img src="/app/media/file.php?id=<?= (int) $item['id'] ?>" alt="">
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
          <?php if ($campaignVoices): ?>
            <div class="ready-audio">
              <?php foreach ($campaignVoices as $item): ?>
                <audio controls preload="metadata" src="/app/media/file.php?id=<?= (int) $item['id'] ?>"></audio>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
          <?php if (!$isSettled && !$isCancelledOrExpired): ?>
            <p class="muted">
              <?= $arabic
                  ? ('لم يتم خصم أي نقاط للمعاينة. عند اعتماد الحملة سيتم خصم <strong>' . (int) $settlementQuote['agreed_points'] . '</strong> نقطة دفعة واحدة.')
                  : ('0 points charged for preview. Approving this campaign deducts <strong>' . (int) $settlementQuote['agreed_points'] . '</strong> points once.') ?>
            </p>
            <form method="post" action="/app/campaign/approve.php">
              <input type="hidden" name="csrf" value="<?= $csrf ?>">
              <input type="hidden" name="campaign_id" value="<?= $id ?>">
              <input type="hidden" name="idempotency_key" value="ui_approve_<?= $id ?>_<?= (int) ($previewCompletedVideo['id'] ?? 0) ?>">
              <button class="primary" type="submit"><?= $arabic ? ('اعتماد الحملة (' . (int) $settlementQuote['agreed_points'] . ' نقطة)') : ('Approve campaign (' . (int) $settlementQuote['agreed_points'] . ' pts)') ?></button>
            </form>
            <form method="post" action="/app/campaign/cancel.php" style="margin-top:8px">
              <input type="hidden" name="csrf" value="<?= $csrf ?>">
              <input type="hidden" name="campaign_id" value="<?= $id ?>">
              <button class="quiet" type="submit"><?= $arabic ? 'إلغاء الحملة دون خصم نقاط' : 'Cancel campaign (0 points charged)' ?></button>
            </form>
          <?php elseif ($isSettled): ?>
            <p class="notice"><?= $arabic
                ? ('تم اعتماد الحملة وتسويتها مالياً (' . (int) ($campaign['agreed_points'] ?? $settlementQuote['agreed_points']) . ' نقطة). يمكنك الآن تنزيل مخرجاتك.')
                : ('Campaign approved and settled (' . (int) ($campaign['agreed_points'] ?? $settlementQuote['agreed_points']) . ' pts). Your assets are unlocked for download.') ?></p>
          <?php elseif ($isCancelledOrExpired): ?>
            <p class="notice"><?= $arabic
                ? 'هذه الحملة ملغاة/منتهية ولم يتم خصم أي نقاط من محفظتك.'
                : 'This campaign was cancelled/expired with 0 points deducted from your wallet.' ?></p>
          <?php endif; ?>
          <?php if (($_GET['approve_error'] ?? '') === 'credits'): ?>
            <p class="notice is-error"><a href="/?pricing=1#pricing"><?= $arabic
                ? ('رصيد النقاط غير كافٍ لاعتماد الحملة (المطلوب ' . (int) $settlementQuote['agreed_points'] . ' نقطة). لم يُخصم أي رصيد.')
                : ('Insufficient wallet balance to approve this campaign (' . (int) $settlementQuote['agreed_points'] . ' pts required). 0 points were deducted.') ?></a></p>
          <?php elseif (($_GET['approve_error'] ?? '') === 'generation_in_progress'): ?>
            <p class="notice is-error"><?= $arabic ? 'لا يمكن اعتماد الحملة أثناء وجود عملية توليد نشطة. انتظر اكتمال التوليد أولاً.' : 'Cannot approve the campaign while a generation job is still in progress. Wait for generation to finish first.' ?></p>
          <?php elseif (in_array(($_GET['approve_error'] ?? ''), ['campaign_cancelled', 'campaign_expired'], true)): ?>
            <p class="notice is-error"><?= $arabic ? 'لا يمكن اعتماد حملة ملغاة أو منتهية الصلاحية.' : 'A cancelled or expired campaign cannot be approved.' ?></p>
          <?php endif; ?>
          <?php if (($_GET['ready_error'] ?? '') === '1'): ?>
            <p class="notice is-error"><?= $arabic ? 'أكمل الاستراتيجية والنص والصوت وفيديو رتب أولاً. الصور اختيارية.' : 'Finish strategy, copy, voice, and a completed RATEB video first. Images are optional.' ?></p>
          <?php endif; ?>
        </aside>
      </div>
    <?php endif; ?>
  </section>
</main>
<dialog class="demo-viewer" id="demo-viewer">
  <form method="dialog" class="demo-bar">
    <p data-i18n="preview_image"><?= $arabic ? 'معاينة الصورة' : 'Image preview' ?></p>
    <button type="submit" class="icon" data-i18n="demo_close"><?= $arabic ? 'إغلاق' : 'Close' ?></button>
  </form>
  <div id="demo-stage"></div>
</dialog>
<script src="/public/assets/js/app.js?v=flow4-12"></script>
</body>
</html>
