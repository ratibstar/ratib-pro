<?php
declare(strict_types=1);

/**
 * Admin-only readiness evaluator.
 *
 * It never calls provider APIs and never treats accepted/queued work as a
 * rendered video.
 */

require_once dirname(__DIR__) . '/app/video/commercial-use-verification.php';
require_once dirname(__DIR__) . '/app/video/free-quota.php';

/** @return list<string> */
function rateb_admin_video_readiness_provider_names(): array
{
    return rateb_video_free_provider_order();
}

/** @return list<string> */
function rateb_admin_video_ready_scene_providers(mixed $storyboard): array
{
    return rateb_video_ready_scene_providers($storyboard);
}

function rateb_admin_video_playable_mp4(string $path): bool
{
    return rateb_video_playable_mp4($path);
}

/** @param array<string,mixed> $job @return list<string> */
function rateb_admin_video_completed_job_providers(array $job): array
{
    return rateb_video_completed_job_providers($job);
}

/**
 * @return array<string,array{submitted:bool,create_verified:bool,terminal:bool,mp4:bool}>
 */
function rateb_admin_video_render_evidence(PDO $pdo): array
{
    $providers = [];
    foreach (rateb_video_render_evidence($pdo) as $name => $row) {
        $providers[$name] = [
            'submitted' => !empty($row['submitted']),
            'create_verified' => !empty($row['create_verified']),
            'terminal' => !empty($row['terminal']),
            'mp4' => !empty($row['mp4']),
        ];
    }
    return $providers;
}

/**
 * @param list<array<string,mixed>> $providerRows
 * @return array{ready_count:int,rows:list<array<string,mixed>>}
 */
function rateb_admin_video_readiness_evaluate(
    PDO $pdo,
    array $providerRows,
    float $fundedUsd,
    float $minimumFundingUsd = 1.0
): array {
    $renderEvidence = rateb_admin_video_render_evidence($pdo);
    $rows = [];
    foreach ($providerRows as $row) {
        $name = strtolower((string) ($row['provider'] ?? ''));
        $evidence = $renderEvidence[$name] ?? ['submitted' => false, 'create_verified' => false, 'terminal' => false, 'mp4' => false];
        $fundingUsable = !empty($row['funding_usable']);
        $verificationEligible = !empty($row['eligible_for_verification']);
        $commercial = rateb_video_commercial_use_verified($name);
        $reasons = [];
        if (empty($row['configured'])) {
            $reasons[] = 'configuration_or_credentials_missing';
        }
        if (empty($row['authenticated'])) {
            $reasons[] = 'authentication_not_verified';
        }
        if (!$fundingUsable || $fundedUsd < $minimumFundingUsd) {
            $reasons[] = 'funding_or_credits_below_verified_threshold';
        }
        if (!$verificationEligible) {
            $reasons[] = 'not_eligible_for_controlled_verification';
        }
        if (empty($evidence['create_verified'])) {
            $reasons[] = 'provider_create_not_verified';
        }
        if (empty($evidence['terminal'])) {
            $reasons[] = 'terminal_success_missing';
        }
        if (empty($evidence['mp4'])) {
            $reasons[] = 'playable_mp4_not_validated';
        }
        if (!$commercial) {
            $reasons[] = 'commercial_use_not_confirmed';
        }
        if (!empty($row['create_blocked']) || !empty($row['cooldown'])) {
            $reasons[] = 'provider_blocked_or_cooling';
        }
        $row['admin_submission_documented'] = !empty($evidence['submitted']);
        $row['admin_create_documented'] = !empty($evidence['create_verified']);
        $row['admin_create_verified'] = !empty($evidence['create_verified']);
        $row['admin_terminal_success'] = !empty($evidence['terminal']);
        $row['admin_mp4_validated'] = !empty($evidence['mp4']);
        $row['admin_commercial_verified'] = $commercial;
        $row['admin_ready'] = $reasons === [];
        $row['admin_readiness_reason'] = $reasons === [] ? 'ready' : implode(', ', $reasons);
        $rows[] = $row;
    }
    return [
        'ready_count' => count(array_filter($rows, static fn (array $row): bool => !empty($row['admin_ready']))),
        'rows' => $rows,
    ];
}
