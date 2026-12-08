<?php
declare(strict_types=1);

/**
 * Direct Campaign-to-Video: block campaign creation unless primary + 2 independent backups
 * are create-verified and funded. No charge before this gate.
 *
 * Customer requests decide from the signed local snapshot only (campaign-capacity-snapshot.php):
 * no provider code, HTTP, or account checks run here. Provider verification belongs to
 * campaign-capacity-monitor.php and never runs on a customer request.
 */

require_once __DIR__ . '/campaign-capacity-snapshot.php';

function rateb_campaign_creation_capacity_gate(): array
{
    try {
        $decision = rateb_campaign_capacity_snapshot_decide();
    } catch (Throwable) {
        $decision = ['ok' => false, 'code' => 'snapshot_error', 'ready' => [], 'funded_usd' => 0.0];
    }
    $ok = ($decision['ok'] ?? false) === true;
    return [
        'ok' => $ok,
        'code' => $ok ? '' : 'video_capacity_gate',
        'reason' => $ok ? '' : (string) ($decision['code'] ?? 'snapshot_error'),
        'ready' => $ok ? array_values($decision['ready'] ?? []) : [],
        'funded_usd' => (float) ($decision['funded_usd'] ?? 0),
        'commercially_ready' => $ok,
        'video_ready' => $ok,
    ];
}

/**
 * Customer-facing explanation for a closed capacity gate. Decision still comes only from
 * rateb_campaign_creation_capacity_gate(); this maps the gate reason code to UI copy.
 *
 * @param array<string,mixed>|null $capacity
 */
function rateb_campaign_capacity_customer_reason(?array $capacity = null, ?bool $arabic = null): string
{
    $arabic ??= function_exists('ui_language') && ui_language() === 'ar';
    $capacity ??= rateb_campaign_creation_capacity_gate();
    if (!empty($capacity['ok'])) {
        return '';
    }
    $reason = (string) ($capacity['reason'] ?? 'snapshot_error');
    $ar = [
        'snapshot_missing' => 'توليد الفيديو غير متاح الآن: لا توجد لقطة سعة موثّقة للإنتاج.',
        'snapshot_malformed' => 'توليد الفيديو غير متاح الآن: لقطة سعة الإنتاج غير صالحة.',
        'snapshot_untrusted' => 'توليد الفيديو غير متاح الآن: تعذر التحقق من لقطة سعة الإنتاج.',
        'snapshot_stale' => 'توليد الفيديو غير متاح الآن: لقطة سعة الإنتاج منتهية الصلاحية وتحتاج تحديثاً.',
        'snapshot_error' => 'توليد الفيديو غير متاح الآن: تعذر قراءة حالة سعة الإنتاج.',
        'funding_unverified' => 'توليد الفيديو غير متاح الآن: تمويل مزوّدات الفيديو غير موثّق.',
        'funding_below_threshold' => 'توليد الفيديو غير متاح الآن: تمويل مزوّدات الفيديو أقل من الحد المطلوب.',
        'insufficient_verified_providers' => 'توليد الفيديو غير متاح الآن: يلزم مزوّد أساسي ونسختان احتياطيتان مستقلتان موثّقتان ومموّلتان قبل التوليد.',
    ];
    $en = [
        'snapshot_missing' => 'Video generation is unavailable: no verified production-capacity snapshot exists.',
        'snapshot_malformed' => 'Video generation is unavailable: the production-capacity snapshot is invalid.',
        'snapshot_untrusted' => 'Video generation is unavailable: the production-capacity snapshot could not be verified.',
        'snapshot_stale' => 'Video generation is unavailable: the production-capacity snapshot is stale and must be refreshed.',
        'snapshot_error' => 'Video generation is unavailable: production capacity status could not be read.',
        'funding_unverified' => 'Video generation is unavailable: video-provider funding is not verified.',
        'funding_below_threshold' => 'Video generation is unavailable: video-provider funding is below the required threshold.',
        'insufficient_verified_providers' => 'Video generation is unavailable: a primary provider plus two independent funded create-verified backups are required before generation.',
    ];
    $map = $arabic ? $ar : $en;
    if (isset($map[$reason])) {
        return $map[$reason];
    }

    return $arabic
        ? 'لا يمكن فتح حملة جديدة الآن: يلزم مزوّد فيديو أساسي ونسخ احتياطية مستقلة جاهزة ومموّلة قبل إنشاء الحملة.'
        : 'New campaigns cannot open right now: primary video provider plus two independent funded create-verified backups are required before creation.';
}

function rateb_campaign_creation_deny_response(bool $json = false): void
{
    // Stable deny payload for create endpoints (unchanged contract). Campaign UI uses
    // rateb_campaign_capacity_customer_reason() for the exact blocking reason.
    $arabic = function_exists('ui_language') && ui_language() === 'ar';
    $msg = $arabic
        ? 'لا يمكن فتح حملة جديدة الآن: يلزم مزوّد فيديو أساسي ونسخ احتياطية مستقلة جاهزة ومموّلة قبل إنشاء الحملة.'
        : 'New campaigns cannot open right now: primary video provider plus two independent funded create-verified backups are required before creation.';
    if ($json) {
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'code' => 'video_capacity_gate', 'error' => $msg], JSON_UNESCAPED_UNICODE);
        exit;
    }
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo $msg;
    exit;
}

function rateb_campaign_creation_wants_json(): bool
{
    return ((string) ($_POST['format'] ?? '') === 'json')
        || str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')
        || strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
}

/**
 * Server-side creation guard for campaign-creating endpoints. Must run after auth/CSRF and
 * before any campaign, reservation, billing, or provider write; exits with 503 on denial.
 */
function rateb_campaign_creation_require_capacity(): void
{
    $capacity = rateb_campaign_creation_capacity_gate();
    if (empty($capacity['ok'])) {
        rateb_campaign_creation_deny_response(rateb_campaign_creation_wants_json());
    }
}
