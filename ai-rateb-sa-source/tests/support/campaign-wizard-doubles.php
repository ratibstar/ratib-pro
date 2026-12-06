<?php
declare(strict_types=1);

namespace RatebCampaignCreationTest;

/*
 * Wizard doubles for running campaign-new.php offline (loaded only for that target).
 * rateb_idea_accept_files mirrors the real ordering: upload processing, then Vision
 * analysis for posted images, so any provider operation is recorded as a side effect.
 */

function rateb_block_disabled_session(object $pdo): void
{
}

function rateb_valid_language(string $value): string
{
    return in_array($value, ['ar', 'en', 'auto'], true) ? $value : 'auto';
}

function rateb_user_plan(mixed $pdo, int $userId): array
{
    return ['image_limit' => 5, 'video_limit' => 1, 'video_max_seconds' => 30];
}

function rateb_draft_path(int $userId, string $stored): ?string
{
    return null;
}

function rateb_draft_clear(int $userId, array $keep = []): void
{
    Probe::$sideEffects[] = 'draft_clear';
    Probe::$seq[] = 'side';
}

function rateb_idea_accept_files(int $userId, array $plan, array $existing): array
{
    Probe::$sideEffects[] = 'upload_processing';
    Probe::$seq[] = 'side';
    foreach ((array) ($_FILES['files']['name'] ?? []) as $index => $name) {
        rateb_vision_analyze('bytes-' . $index, 'image/png');
    }
    return ['error' => '', 'files' => $existing];
}

function rateb_read_idea(string $idea, string $goal = ''): array
{
    Probe::$sideEffects[] = 'read_idea';
    return ['product' => $idea];
}
