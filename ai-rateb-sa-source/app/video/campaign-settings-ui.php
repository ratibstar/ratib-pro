<?php
declare(strict_types=1);

/**
 * Shared campaign video-settings markup.
 * Used by the saved-campaign produce form and the non-persisting modal preview.
 * This file renders HTML only. It does not create campaigns, write storage, or call providers.
 */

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

/**
 * @param array<int,string> $savedSfxCues
 */
function rateb_campaign_sfx_cues_fields(bool $arabic, array $savedSfxCues = [], int $defaultSceneCount = 1): void
{
    $defaultSceneCount = max(1, min(3, $defaultSceneCount));
    echo '<fieldset class="sfx-cues" data-sfx-cues>';
    echo '<legend>' . ($arabic ? 'مؤثرات صوتية اختيارية لكل مشهد' : 'Optional sound-effect cue per scene') . '</legend>';
    echo '<p class="muted">' . ($arabic
        ? 'اترك الحقل فارغاً إذا لم يرد مشهد مؤثراً. لن يُولَّد مؤثر إلا للمشاهد ذات وصف صريح.'
        : 'Leave a scene empty if it should have no sound effect. Effects are generated only for scenes with an explicit cue.') . '</p>';
    for ($sceneNo = 1; $sceneNo <= 3; $sceneNo++) {
        $hidden = $sceneNo > $defaultSceneCount;
        echo '<label class="muted sfx-cue-row" data-sfx-scene="' . $sceneNo . '"' . ($hidden ? ' hidden' : '') . '>';
        echo '<span>' . ($arabic ? ('مشهد ' . $sceneNo) : ('Scene ' . $sceneNo)) . '</span>';
        echo '<input type="text" name="sfx_cue[' . $sceneNo . ']" maxlength="3000" value="' . e((string) ($savedSfxCues[$sceneNo] ?? '')) . '" placeholder="' . e($arabic ? 'مثال: نقرة زجاج خفيفة، بلا كلام' : 'Example: soft glass clink, no speech') . '"' . ($hidden ? ' disabled' : '') . '>';
        echo '</label>';
    }
    echo '</fieldset>';
}

function rateb_campaign_preview_flag_on(string $envName): bool
{
    $raw = getenv($envName);
    if ($raw === false) {
        return false;
    }
    $value = strtolower(trim((string) $raw));
    return in_array($value, ['1', 'true', 'yes', 'on'], true);
}

/**
 * Read-only plan snapshot for preview duration enabled/paid states.
 * Does not lock, insert, downgrade, or otherwise write.
 *
 * @return array{code:string,price_sar:string,video_max_seconds:int}
 */
function rateb_campaign_preview_plan_snapshot(): array
{
    $fallback = ['code' => 'free', 'price_sar' => '0.00', 'video_max_seconds' => 10];
    $userId = (int) ($_SESSION['user_id'] ?? 0);
    $pdo = function_exists('db') ? db() : ($GLOBALS['pdo'] ?? null);
    if ($userId < 1 || !$pdo instanceof PDO) {
        return $fallback;
    }
    try {
        $stmt = $pdo->prepare("SELECT s.period_end, p.code, p.price_sar, p.video_max_seconds, p.is_active
            FROM subscriptions s
            INNER JOIN plans p ON p.id = s.plan_id
            WHERE s.user_id = ? AND s.status = 'active'
            ORDER BY s.id DESC
            LIMIT 1");
        $stmt->execute([$userId]);
        $plan = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($plan)) {
            return $fallback;
        }
        if (function_exists('rateb_subscription_must_downgrade') && rateb_subscription_must_downgrade($plan)) {
            return $fallback;
        }
        return [
            'code' => (string) ($plan['code'] ?? 'free'),
            'price_sar' => (string) ($plan['price_sar'] ?? '0.00'),
            'video_max_seconds' => (int) ($plan['video_max_seconds'] ?? 10),
        ];
    } catch (Throwable) {
        return $fallback;
    }
}

/** @return array<int,array{seconds:int,enabled:bool,paid:bool}> */
function rateb_campaign_preview_duration_options(): array
{
    if (!function_exists('rateb_video_duration_options')) {
        require_once dirname(__DIR__) . '/plans.php';
    }
    return rateb_video_duration_options(rateb_campaign_preview_plan_snapshot());
}
