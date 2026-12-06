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

function rateb_campaign_creation_deny_response(bool $json = false): void
{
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
