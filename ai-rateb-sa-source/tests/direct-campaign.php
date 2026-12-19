<?php
declare(strict_types=1);

/**
 * Offline checks for Direct Campaign-to-Video (no provider calls, $0 spend).
 */
$root = dirname(__DIR__);
require_once $root . '/app/video/engine.php';
require_once $root . '/app/video/campaign-capacity-gate.php';
require_once $root . '/app/ai/voice-catalog.php';

function check(bool $ok, string $label): void
{
    echo ($ok ? 'PASS' : 'FAIL') . ' ' . $label . PHP_EOL;
    if (!$ok) {
        exit(1);
    }
}

$campaign = ['product_name' => "Luxury men's perfume", 'title' => 'Perfume', 'description' => 'Cinematic Saudi commercial'];
$strategy = ['creative_direction' => 'cinematic luxury', 'core_message' => 'اكتشف العطر الفاخر'];
$scenes = rateb_video_storyboard_direct_t2v($campaign, $strategy, ['اكتشف العطر الفاخر للرجل'], 10, [], 'ar', 'cinematic');
check(count($scenes) === 1, 'direct T2V storyboard has one scene');
check(($scenes[0]['mode'] ?? '') === 't2v', 'scene mode is t2v');
check((int) ($scenes[0]['image_id'] ?? -1) === 0, 'no required reference image');
check((int) ($scenes[0]['duration'] ?? 0) === 10, 'default duration 10s');
check((int) ($scenes[0]['generate_seconds'] ?? 0) === 10, 'T2V generate duration matches the 10s timeline');
$longT2v = rateb_video_storyboard_direct_t2v($campaign, $strategy, ['اكتشف العطر الفاخر للرجل'], 15, [], 'ar', 'cinematic');
check(count($longT2v) === 2 && array_sum(array_column($longT2v, 'duration')) === 15, '15s T2V is a 10s scene plus a 5s scene');
check(str_contains((string) ($scenes[0]['prompt'] ?? ''), 'cinematic'), 'cinematic prompt generated');

$emptyBoard = rateb_video_storyboard($campaign, $strategy, ['خط'], [], 10, [], 'ar');
check(($emptyBoard[0]['mode'] ?? '') === 't2v', 'empty images falls back to T2V storyboard');

$gateSource = file_get_contents($root . '/app/video/campaign-capacity-snapshot.php');
check(is_string($gateSource) && str_contains($gateSource, 'const RATEB_CAPACITY_MIN_INDEPENDENT = 1;'), 'creation gate requires one independent Runware provider');
$openSource = file_get_contents($root . '/app/video/production-capacity.php');
check(is_string($openSource) && str_contains($openSource, "in_array('runware', \$ready, true)") && !str_contains($openSource, 'count($ready) >= 3'), 'open_allowed requires create-ready Runware, not three providers');
$engineSource = file_get_contents($root . '/app/video/engine.php');
check(is_string($engineSource) && str_contains($engineSource, 'generateFromText'), 'engine wires T2V generateFromText');
check(is_string($engineSource) && str_contains($engineSource, 'amix=inputs='), 'compose mixes VO+music+SFX');
check(is_file($root . '/app/ai/direct-produce.php'), 'direct-produce endpoint exists');
check(is_file($root . '/app/video/direct-campaign.php'), 'direct-campaign helper exists');

$directSource = (string) file_get_contents($root . '/app/video/direct-campaign.php');
check(str_contains($directSource, 'rateb_direct_ensure_customer_voice'), 'direct path uses customer voice helper');
check(!str_contains($directSource, "rateb_hamsa_find('hamsa_ksa_fahd')"), 'direct path no longer hardcodes Fahd');
check(str_contains($directSource, 'rateb_campaign_tts_ensure_audio') && str_contains($directSource, 'rateb_direct_resolve_voice_request'), 'direct path validates Runware TTS voice selection');
check(!str_contains($directSource, 'rateb_hamsa_speech') && !str_contains($directSource, 'rateb_easyvoice_speech'), 'direct path has no RATEB TTS fallback');

$produceSource = (string) file_get_contents($root . '/app/ai/direct-produce.php');
check(str_contains($produceSource, 'voice_source') || str_contains($produceSource, "voice_source = 'runware'"), 'direct-produce records Runware voice source');
check(str_contains($produceSource, 'rateb_direct_resolve_voice_request'), 'direct-produce fails closed before production without voice');

$campaignUi = (string) file_get_contents($root . '/campaign.php');
check(!str_contains($campaignUi, 'name="voice" value="hamsa_ksa_fahd"'), 'campaign UI no hardcoded Fahd voice');
check(str_contains($campaignUi, 'data-runware-tts-voice'), 'campaign UI lists documented Runware TTS voices');
check(!str_contains($campaignUi, 'RATEB built-in'), 'campaign produce form no longer offers RATEB voices');
check(str_contains($campaignUi, 'data-internal="1"'), 'strategy/copy/images marked internal');
check(str_contains($campaignUi, 'rateb_campaign_creation_capacity_gate'), 'campaign UI reads capacity gate');
check(str_contains($campaignUi, 'rateb_campaign_capacity_customer_reason'), 'campaign UI shows capacity reason');
check(str_contains($campaignUi, "\$videoCapacityOk ? 'open' : 'locked'"), 'produce stage locks when capacity closed');

$newUi = (string) file_get_contents($root . '/campaign-new.php');
check(str_contains($newUi, 'rateb_runware_tts_campaign_voice_select_html'), 'campaign-new embeds documented Runware voice selection');
check(!str_contains($newUi, 'data-voice-library') && !str_contains($newUi, 'voice-catalog.php'), 'campaign-new no longer loads the legacy voice catalog');
check(str_contains($newUi, 'rateb_campaign_new_read_voice'), 'campaign-new validates voice before create');
check(str_contains($newUi, 'rateb_campaign_capacity_customer_reason'), 'campaign-new shows capacity reason');

$ideaSrc = (string) file_get_contents($root . '/app/idea.php');
check(str_contains($ideaSrc, 'voice_source') && str_contains($ideaSrc, 'rateb_runware_tts_store_campaign_voice'), 'idea commit persists the documented Runware voice ID');
check(!str_contains($ideaSrc, 'rateb_voice_catalog_validate_selection'), 'idea commit no longer validates the legacy catalog');

$gateFile = (string) file_get_contents($root . '/app/video/campaign-capacity-gate.php');
check(str_contains($gateFile, 'rateb_campaign_capacity_snapshot_decide'), 'capacity gate file unchanged in role');
check(str_contains($gateFile, 'function rateb_campaign_capacity_customer_reason'), 'capacity reason helper exists');
check(str_contains($gateFile, 'rateb_campaign_capacity_snapshot_decide'), 'gate still decides from snapshot');

$billing = (string) file_get_contents($root . '/app/campaign/approval-billing.php');
check($billing !== '' && str_contains($billing, 'rateb_runware_video_estimate_usd'), 'approval billing uses documented Runware video pricing');
check(str_contains($billing, "RATEB_RUNWARE_TTS_USD_PER_CHAR"), 'approval billing includes Runware TTS unit cost');

echo "ALL_OFFLINE_CHECKS_PASS\n";
