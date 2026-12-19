<?php
declare(strict_types=1);

/**
 * First-generation readiness regressions for voice, billing, genuine video, and dashboard UI.
 * Offline only. No Runware HTTP, generation, spend, DB writes, env, or feature-flag changes.
 */

$root = dirname(__DIR__);
$failed = 0;
$passed = 0;

function assert_true(bool $cond, string $msg): void
{
    global $failed, $passed;
    if ($cond) {
        $passed++;
        echo "PASS  {$msg}\n";
        return;
    }
    $failed++;
    echo "FAIL  {$msg}\n";
}

function assert_eq($got, $expect, string $msg): void
{
    assert_true($got === $expect, $msg . ' (got=' . var_export($got, true) . ' expect=' . var_export($expect, true) . ')');
}

require_once $root . '/app/ai/runware/tts.php';
require_once $root . '/app/ai/runware/transport.php';
require_once $root . '/app/video/campaign-tts.php';
require_once $root . '/app/campaign/approval-billing.php';

$src = static function (string $rel) use ($root): string {
    return (string) file_get_contents($root . '/' . $rel);
};

$campaignNew = $src('campaign-new.php');
$idea = $src('app/idea.php');
$nav = $src('app/nav.php');
$campaignUi = $src('campaign.php');
$engine = $src('app/video/engine.php');
$billing = $src('app/campaign/approval-billing.php');
$ttsCampaign = $src('app/video/campaign-tts.php');
$provider = $src('app/video/customer-runware-provider.php');
$directProduce = $src('app/ai/direct-produce.php');
$directCampaign = $src('app/video/direct-campaign.php');

// ---------------------------------------------------------------------------
// Priority 1 — documented Runware voice IDs only, same identifier, no fallback
// ---------------------------------------------------------------------------
foreach (['hamsa', 'sawtak', 'easyvoice', 'namaa', 'voice-catalog.php', 'data-voice-library'] as $needle) {
    assert_true(!str_contains(strtolower($campaignNew), strtolower($needle)), "campaign-new has no {$needle}");
    assert_true(!str_contains(strtolower($idea), strtolower($needle)), "idea commit has no {$needle}");
    assert_true(!str_contains(strtolower($nav), strtolower($needle)), "dashboard modal has no {$needle}");
}
assert_true(!str_contains($campaignUi, 'Hamsa voice is free') && !str_contains($campaignUi, 'صوت همسة'), 'produce estimate no longer advertises Hamsa');
assert_true(str_contains($campaignNew, 'rateb_runware_tts_campaign_voice_select_html'), 'campaign-new uses the shared Runware voice selector');
assert_true(str_contains($nav, 'rateb_runware_tts_campaign_voice_select_html'), 'dashboard modal uses the shared Runware voice selector');
assert_true(str_contains($campaignUi, 'rateb_runware_tts_campaign_voice_select_html'), 'produce UI uses the shared Runware voice selector');
assert_true(str_contains($campaignNew, "\$from['voice']") || str_contains($campaignNew, "\$from['voice'] ??"), 'campaign-new reads the voice field');
assert_true(str_contains($directProduce, "\$_POST['voice']"), 'produce endpoint reads the same voice identifier');

$okVoice = rateb_runware_tts_validate_campaign_voice('orion');
assert_eq($okVoice['ok'], true, 'documented Runware ID accepted');
assert_eq($okVoice['voice'], 'orion', 'UI and backend keep the same voice identifier');
assert_eq(rateb_runware_tts_validate_campaign_voice('')['code'], 'voice_required', 'empty voice fails closed');
assert_eq(rateb_runware_tts_validate_campaign_voice('hamsa_ksa_fahd')['code'], 'invalid_voice', 'Hamsa ID rejected');
assert_eq(rateb_runware_tts_validate_campaign_voice('sawtak')['code'], 'invalid_voice', 'Sawtak ID rejected');
assert_eq(rateb_runware_tts_validate_campaign_voice('easyvoice')['code'], 'invalid_voice', 'EasyVoice ID rejected');
assert_eq(rateb_runware_tts_validate_campaign_voice('namaa')['code'], 'invalid_voice', 'Namaa ID rejected');
$html = rateb_runware_tts_campaign_voice_select_html('', false);
assert_true(str_contains($html, 'name="voice"') && str_contains($html, 'value="orion"'), 'shared selector posts documented IDs in field voice');
assert_true(!str_contains($html, 'selected'), 'shared selector does not preselect eve or any other voice');
$htmlSaved = rateb_runware_tts_campaign_voice_select_html('luna', true);
assert_true(str_contains($htmlSaved, 'value="luna" selected'), 'saved documented ID is the only preselected identifier');

putenv('RATEB_RUNWARE_TTS_VOICE=luna');
$resolved = rateb_campaign_tts_resolve_voice(null, ['id' => 0, 'user_id' => 0], '');
assert_eq($resolved['ok'], false, 'configured env voice is not used as a silent fallback');
putenv('RATEB_RUNWARE_TTS_VOICE');
assert_true(!str_contains($ttsCampaign, "'configured' => rateb_runware_tts_configured_voice()"), 'campaign TTS resolve no longer considers env configured voice');
assert_eq(rateb_runware_tts_normalize_request(['text' => 'مرحبا'])['code'], 'voice_required', 'TTS normalize requires an explicit voice');

// ---------------------------------------------------------------------------
// Priority 2 — estimates, reservations, ceilings, settlement stay aligned
// ---------------------------------------------------------------------------
assert_eq(RATEB_RUNWARE_VIDEO_USD_PER_SECOND, 0.0265, 'documented Runware video rate is 0.0265/s');
assert_eq(RATEB_RUNWARE_VIDEO_HARD_CEILING_USD, 0.50, 'video hard ceiling remains 0.50');
assert_eq(rateb_runware_video_estimate_usd(5), 0.1325, '5s video estimate uses 0.0265/s');
assert_eq(rateb_runware_video_estimate_usd(10), 0.265, '10s video estimate uses 0.0265/s');
assert_eq(rateb_provider_unit_cost_usd('video', 'runware', 5, 1), 0.1325, 'settlement video unit cost matches documented rate');
assert_eq(rateb_provider_unit_cost_usd('video', 'runware', 10, 1), 0.265, '10s settlement video unit cost matches estimate');
assert_true(rateb_runware_video_estimate_usd(5) <= RATEB_RUNWARE_VIDEO_HARD_CEILING_USD, '5s scene estimate stays within the video ceiling');
assert_true(rateb_runware_video_estimate_usd(10) <= RATEB_RUNWARE_VIDEO_HARD_CEILING_USD, '10s scene estimate stays within the video ceiling');
assert_true(rateb_runware_video_estimate_usd(20) > RATEB_RUNWARE_VIDEO_HARD_CEILING_USD, 'a single 20s request would exceed the ceiling, so campaigns keep 5s/10s scene estimates');
assert_eq(rateb_runware_tts_estimate_usd('abcd'), round(4 * 0.000015, 6), 'TTS estimate uses official per-character rate');
assert_eq(rateb_provider_unit_cost_usd('voice', 'runware', 4, 100), round(100 * 0.000015, 6), 'settlement TTS unit cost uses character count');
assert_true(str_contains($billing, 'rateb_runware_video_estimate_usd'), 'approval billing calls the shared video estimate');
assert_true(str_contains($provider, 'rateb_runware_video_estimate_usd'), 'customer video submit reserves the documented estimate');
assert_true(str_contains($engine, "cost_usd' => rateb_runware_video_estimate_usd"), 'video preview expenses store the documented estimate');
assert_true(str_contains($ttsCampaign, 'rateb_runware_tts_estimate_usd($script)'), 'TTS preview expenses store the character estimate');
$capacity = $src('app/video/production-capacity.php');
assert_true(str_contains($capacity, '0.0265'), 'production-capacity still uses the documented video rate');

// ---------------------------------------------------------------------------
// Priority 3 — genuine completed Runware video; keep same-UUID recovery
// ---------------------------------------------------------------------------
assert_true(str_contains($engine, "throw new RuntimeException('genuine_video_unavailable')"), 'engine fails clearly when a genuine Runware video is unavailable');
assert_true(!str_contains($engine, "\$jobProvider === 'local' || !\$provider->configured()"), 'online I2V no longer uses local-clip fallback');
assert_true(str_contains($engine, 'Never open a second paid job'), 'uncertain submit still polls the same provider task UUID');
assert_true(str_contains($engine, 'genuine_video_unavailable'), 'customer message catalog includes genuine video failure');
assert_true(str_contains($engine, "\$jobProvider === 'local' && rateb_video_free_only_mode()"), 'Ken Burns remains limited to the explicit free-only path');

// ---------------------------------------------------------------------------
// Priority 4 — dashboard capacity gate and matching availability
// ---------------------------------------------------------------------------
assert_true(str_contains($nav, 'rateb_campaign_creation_capacity_gate()'), 'dashboard create flow reads the backend capacity gate');
assert_true(str_contains($nav, 'rateb_campaign_capacity_customer_reason'), 'dashboard create flow shows the backend capacity reason');
assert_true(str_contains($nav, 'data-campaign-capacity-gate'), 'dashboard create flow renders capacity availability');
assert_true(str_contains($nav, "(\$videoCapacityOk ? '' : ' disabled')"), 'dashboard submit is disabled when capacity is closed');
assert_true(str_contains($campaignNew, 'rateb_campaign_creation_capacity_gate()'), 'campaign-new still enforces the same capacity gate');
assert_true(str_contains($directCampaign, 'rateb_campaign_tts_resolve_voice'), 'produce still resolves the documented Runware voice');

echo "\n{$passed} passed, {$failed} failed\n";
if ($failed > 0) {
    echo "ALL_FAIL\n";
    exit(1);
}
echo "ALL_PASS\n";
exit(0);
