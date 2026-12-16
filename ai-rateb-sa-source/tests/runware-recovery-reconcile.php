<?php
declare(strict_types=1);

/**
 * Phase 4: recovery + usage reconciliation (mocked transport only).
 */

$testMediaRoot = sys_get_temp_dir() . '/rateb-runware-p4-' . bin2hex(random_bytes(5));
mkdir($testMediaRoot, 0700, true);
define('MEDIA_ROOT', $testMediaRoot);

require_once __DIR__ . '/../app/video/provider.php';
require_once __DIR__ . '/../app/video/free-quota.php';
require_once __DIR__ . '/../app/video/free-adapters.php';
require_once __DIR__ . '/../app/video/owner-free-proof.php';
require_once __DIR__ . '/../app/video/commercial-use-verification.php';
require_once __DIR__ . '/../app/ai/runware/ledger.php';
require_once __DIR__ . '/../app/ai/runware/owner-video-adapter.php';
require_once __DIR__ . '/../app/ai/runware/recovery.php';
require_once __DIR__ . '/../app/ai/runware/reconcile.php';

register_shutdown_function(static function () use ($testMediaRoot): void {
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($testMediaRoot, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $file) {
        $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
    }
    @rmdir($testMediaRoot);
});

$failures = 0;
$passed = 0;
function check(bool $ok, string $name): void
{
    global $failures, $passed;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    if ($ok) {
        $passed++;
    } else {
        $failures++;
    }
}

foreach ([
    'RUNWARE_API_KEY', 'RATEB_RUNWARE_PAID_APPROVED', 'RATEB_RUNWARE_OWNER_LIVE_DISPATCH',
    'RATEB_RUNWARE_VIDEO_MODEL',
] as $env) {
    putenv($env);
    unset($_ENV[$env], $_SERVER[$env]);
}
putenv('RATEB_RUNWARE_PAID_APPROVED=1');
putenv('RATEB_RUNWARE_VIDEO_MODEL=pixverse:1@7');
putenv('RUNWARE_API_KEY=runware-test-key-not-real');

$owner = ['type' => 'owner', 'user_id' => 21, 'email' => 'owner-p4@example.test'];
try {
    rateb_video_commercial_use_verify(
        'runware',
        'https://runware.ai/terms',
        'RATEB lab',
        gmdate('Y-m-d', time() + 30 * 86400),
        $owner
    );
} catch (Throwable) {
}

function p4_seed_unresolved(int $userId, string $requestId, string $uuid): void
{
    rateb_runware_ledger_record_attempt($userId, $requestId, [
        'status' => 'planned',
        'modality' => 'video',
        'estimated_usd' => 0.22,
        'air_id' => 'pixverse:1@7',
    ]);
    rateb_runware_ledger_record_submission($userId, $requestId, 'prepared', [
        'task_uuid' => $uuid,
        'estimated_usd' => 0.22,
        'air_id' => 'pixverse:1@7',
        'duration_sec' => 10,
        'resolution' => '720p',
        'pricing_version' => 'pixverse-1@7-10s-720p-noaudio-v1',
        'created_at' => gmdate('c'),
    ]);
    rateb_runware_ledger_record_submission($userId, $requestId, 'submitting', [
        'task_uuid' => $uuid,
        'estimated_usd' => 0.22,
        'air_id' => 'pixverse:1@7',
    ]);
    rateb_runware_ledger_record_submission($userId, $requestId, 'submission_unknown', [
        'task_uuid' => $uuid,
        'estimated_usd' => 0.22,
        'air_id' => 'pixverse:1@7',
    ]);
}

function p4_clear(int $userId): void
{
    $pathInfo = rateb_runware_ledger_path_for_user($userId);
    if (!empty($pathInfo['ok']) && is_file((string) $pathInfo['path'])) {
        @unlink((string) $pathInfo['path']);
    }
}

$uuid = rateb_runware_ledger_new_task_uuid();
p4_clear(21);
p4_seed_unresolved(21, 'p4-rec-1', $uuid);

// Payloads never include inference
$payloads = rateb_runware_recovery_build_payloads($uuid);
check($payloads !== [], 'recovery payloads built');
check(($payloads[0]['taskUUID'] ?? '') === $uuid, 'recovery always uses the original UUID');
check(($payloads[1]['taskUUID'] ?? '') === $uuid, 'getTaskDetails uses the original UUID');
check(rateb_runware_recovery_payloads_contain_inference($payloads) === false, 'recovery payloads have no inference');
foreach ($payloads as $p) {
    check(($p['taskType'] ?? '') !== 'videoInference', 'recovery never submits a new videoInference request');
}

// Transport disabled path
$disarmed = rateb_runware_recovery_run($owner, 'p4-rec-1', null);
check(($disarmed['code'] ?? '') === 'recovery_transport_disabled', 'live recovery transport disarmed');
check(($disarmed['task_uuid'] ?? '') === $uuid, 'disarmed recovery still binds original UUID');
check(($disarmed['auto_settled'] ?? true) === false, 'disarmed recovery does not settle');

// Injected recovery — pending remains unresolved
$pendingCalls = 0;
$pending = rateb_runware_recovery_run($owner, 'p4-rec-1', static function (array $spec) use (&$pendingCalls, $uuid): array {
    $pendingCalls++;
    check(($spec['task_uuid'] ?? '') === $uuid, 'inject receives original UUID');
    check(rateb_runware_recovery_payloads_contain_inference($spec['payloads'] ?? []) === false, 'inject payloads inference-free');
    return ['status' => 'processing', 'task_uuid' => $uuid];
});
check(($pending['recovery_class'] ?? '') === 'pending', 'pending recovery class');
check(($pending['unresolved'] ?? false) === true, 'pending results remain unresolved');
check(($pending['auto_settled'] ?? true) === false, 'pending not auto-settled');

// Timeout → unknown, still unresolved
$timeout = rateb_runware_recovery_run($owner, 'p4-rec-1', static function (array $spec) use ($uuid): array {
    return ['timeout' => true, 'task_uuid' => $uuid, 'code' => 'timeout'];
});
check(($timeout['recovery_class'] ?? '') === 'unknown', 'timeout results remain unresolved (unknown class)');
check(($timeout['unresolved'] ?? false) === true, 'timeout does not release freeze');
check(!rateb_runware_ledger_has_event(21, 'p4-rec-1', 'settlement'), 'timeout does not settle financially');

// Completed with cost — still NOT auto settled
$completed = rateb_runware_recovery_run($owner, 'p4-rec-1', static function (array $spec) use ($uuid): array {
    return [
        'status' => 'completed',
        'task_uuid' => $uuid,
        'cost' => 0.22,
        'videoURL' => 'https://im.runware.ai/example.mp4',
        'recovery_method' => 'getResponse',
    ];
});
check(($completed['recovery_class'] ?? '') === 'completed', 'completed recovery classified');
check(($completed['auto_settled'] ?? true) === false, 'completed tasks are not automatically financially settled');
check(($completed['unresolved'] ?? false) === true, 'completed without conclusive manual evidence stays unresolved');
check(!empty(rateb_runware_owner_lab_unresolved_scan()['unresolved']), 'Phase 2 freeze remains after completed recovery');

// Duplicate recovery is idempotent (append-only, same UUID, no inference)
$beforeAttempts = rateb_runware_ledger_request_recovery_snapshot(21, 'p4-rec-1')['attempts'];
$dup = rateb_runware_recovery_run($owner, 'p4-rec-1', static function (array $spec) use ($uuid): array {
    return ['status' => 'completed', 'task_uuid' => $uuid, 'cost' => 0.22];
});
$afterAttempts = rateb_runware_ledger_request_recovery_snapshot(21, 'p4-rec-1')['attempts'];
check(($dup['task_uuid'] ?? '') === $uuid, 'duplicate recovery keeps UUID');
check($afterAttempts > $beforeAttempts, 'duplicate recovery appends audit history');
check(($dup['auto_settled'] ?? true) === false, 'duplicate recovery is idempotent for settlement');

// UUID mismatch rejected
$mismatch = rateb_runware_recovery_run($owner, 'p4-rec-1', static function (): array {
    return ['status' => 'completed', 'task_uuid' => rateb_runware_ledger_new_task_uuid(), 'cost' => 0.1];
});
check(($mismatch['code'] ?? '') === 'task_uuid_immutable', 'recovery rejects replacement UUID');

// Inference smuggle blocked
$blocked = rateb_runware_recovery_run($owner, 'p4-rec-1', static function (): array {
    return ['videoInference' => true, 'status' => 'completed'];
});
check(($blocked['code'] ?? '') === 'inference_forbidden', 'recovery never allows videoInference smuggle');

// ---------------------------------------------------------------------------
// Usage reconciliation
// ---------------------------------------------------------------------------
$windowOk = rateb_runware_reconcile_normalize_window(gmdate('Y-m-d', time() - 2 * 86400), gmdate('Y-m-d'));
check(!empty($windowOk['ok']), 'reconcile window within limit');
$windowBig = rateb_runware_reconcile_normalize_window(gmdate('Y-m-d', time() - 40 * 86400), gmdate('Y-m-d'));
check(($windowBig['code'] ?? '') === 'window_too_large', 'provider query-window limit enforced');

$rPayloads = rateb_runware_reconcile_build_payloads($windowOk['start'], $windowOk['end'], 'pixverse:1@7');
check(($rPayloads[0]['operation'] ?? '') === 'getDetails', 'reconcile includes getDetails');
check(($rPayloads[1]['operation'] ?? '') === 'getUsageActivity', 'reconcile includes getUsageActivity');
check(rateb_runware_recovery_payloads_contain_inference($rPayloads) === false, 'reconcile payloads have no inference');

// Aggregate usage never per-task proof
$classifiedAgg = rateb_runware_reconcile_classify_usage(
    [['aggregate' => true, 'total_usd' => 1.5, 'type' => 'aggregate']],
    [['task_uuid' => $uuid, 'request_id' => 'p4-rec-1', 'air_id' => 'pixverse:1@7']]
);
check(!empty($classifiedAgg['aggregate_only']), 'aggregate usage flagged aggregate_only');
check($classifiedAgg['confirmed_matches'] === [], 'aggregate usage is never misrepresented as per-task evidence');

// Confirmed vs unmatched
$classified = rateb_runware_reconcile_classify_usage(
    [
        ['taskUUID' => $uuid, 'cost' => 0.22, 'model' => 'pixverse:1@7'],
        ['taskUUID' => rateb_runware_ledger_new_task_uuid(), 'cost' => 0.10, 'model' => 'pixverse:1@7'],
        ['model' => 'pixverse:1@7', 'cost' => 0.05],
    ],
    [['task_uuid' => $uuid, 'request_id' => 'p4-rec-1', 'air_id' => 'pixverse:1@7']]
);
check(count($classified['confirmed_matches']) === 1, 'confirmed UUID match detected');
check(count($classified['unmatched_usage']) >= 1, 'unmatched usage is flagged');
check(count($classified['possible_matches']) >= 1, 'possible match without UUID is not confirmed');
check(($classified['possible_matches'][0]['per_task_proof'] ?? true) === false, 'possible match denies per-task proof');

$reconDisarmed = rateb_runware_reconcile_run($owner, [
    'start' => $windowOk['start'],
    'end' => $windowOk['end'],
    'model' => 'pixverse:1@7',
], null);
check(($reconDisarmed['code'] ?? '') === 'reconcile_transport_disabled', 'reconcile transport disarmed');
check(($reconDisarmed['released'] ?? true) === false, 'disarmed reconcile does not release');

$recon = rateb_runware_reconcile_run($owner, [
    'start' => $windowOk['start'],
    'end' => $windowOk['end'],
    'model' => 'pixverse:1@7',
], static function (array $spec) use ($uuid): array {
    return [
        'balance' => 4.5,
        'usage' => [
            ['aggregate' => true, 'total_usd' => 0.5],
            ['taskUUID' => $uuid, 'cost' => 0.22, 'model' => 'pixverse:1@7'],
        ],
    ];
});
check(!empty($recon['ok']), 'reconcile with fixture succeeds');
check(($recon['released'] ?? true) === false, 'reconciliation cannot release an unresolved attempt without conclusive evidence');
check(($recon['still_frozen'] ?? false) === true, 'freeze remains after reconcile');
check(($recon['per_task_attribution_from_aggregate'] ?? true) === false, 'reconcile refuses aggregate→task attribution');
check(str_starts_with((string) ($recon['api_key_id'] ?? ''), 'rwk_'), 'api key fingerprint recorded (not secret)');
check(!str_contains((string) json_encode($recon), 'runware-test-key-not-real'), 'reconcile output hides API secret');

// Manual resolve rejects aggregate / estimate
$rejAgg = rateb_runware_owner_lab_manual_resolve($owner, 'p4-rec-1', [
    'evidence_type' => 'aggregate_usage',
    'reason' => 'saw aggregate total',
    'actual_usd' => 0.22,
]);
check(($rejAgg['code'] ?? '') === 'inconclusive_evidence', 'aggregate evidence cannot release');
check(!empty(rateb_runware_owner_lab_unresolved_scan()['unresolved']), 'still frozen after rejected aggregate resolve');

$rejEst = rateb_runware_owner_lab_manual_resolve($owner, 'p4-rec-1', [
    'evidence_type' => 'estimate_only',
    'reason' => 'use estimate',
]);
check(($rejEst['code'] ?? '') === 'inconclusive_evidence', 'estimate-only cannot release');

// Conclusive manual resolve releases
$okResolve = rateb_runware_owner_lab_manual_resolve($owner, 'p4-rec-1', [
    'evidence_type' => 'provider_task_cost',
    'reason' => 'recovery completed with provider cost for this UUID',
    'actual_usd' => 0.22,
]);
check(!empty($okResolve['ok']), 'conclusive manual resolve settles');
check(empty(rateb_runware_owner_lab_unresolved_scan()['unresolved']), 'freeze cleared after conclusive evidence');
$settleRows = rateb_runware_ledger_find_by_request_id(21, 'p4-rec-1');
$manual = false;
foreach ($settleRows as $row) {
    if (($row['event'] ?? '') === 'manual_resolution' && ($row['status'] ?? '') === 'accepted') {
        $manual = ($row['operator_email'] ?? '') === 'owner-p4@example.test'
            && ($row['evidence_type'] ?? '') === 'provider_task_cost'
            && ($row['reason'] ?? '') !== '';
    }
}
check($manual, 'manual resolution records evidence, operator, reason');

// Phase 2 freeze + Phase 3 duplicate protection remain intact
p4_clear(21);
$uuid2 = rateb_runware_ledger_new_task_uuid();
p4_seed_unresolved(21, 'p4-freeze-2', $uuid2);
$issue = rateb_video_owner_paid_proof_issue('runware', $owner, 300);
check(($issue['code'] ?? '') === 'unresolved_runware_attempt', 'Phase 2 freeze remains intact');

rateb_runware_owner_video_set_balance_probe(static fn(): array => ['ok' => true, 'code' => '', 'balance_usd' => 5.0]);
$noDup = rateb_runware_owner_video_execute($owner, ['request_id' => 'p4-freeze-2', 'dry_run' => false], static function (): array {
    throw new RuntimeException('must_not_resubmit');
});
check(($noDup['detail']['resubmit'] ?? true) === false || ($noDup['code'] ?? '') === 'submission_unknown', 'Phase 3 duplicate protection remains intact');
check((string) ($noDup['task_id'] ?? '') === $uuid2, 'Phase 3 keeps original UUID on retry');

// Admin surfaces
$adminSrc = (string) file_get_contents(dirname(__DIR__) . '/admin/production-capacity.php');
check(str_contains($adminSrc, 'rateb_runware_recovery_run'), 'admin wires recovery action');
check(str_contains($adminSrc, 'rateb_runware_reconcile_run'), 'admin wires reconcile action');
check(str_contains($adminSrc, 'rateb_runware_owner_lab_manual_resolve'), 'admin wires manual resolve');
check(str_contains($adminSrc, 'استرداد') || str_contains($adminSrc, 'Recovery'), 'admin recovery panel present');

check(rateb_runware_recovery_transport_armed() === false, 'recovery transport stays disarmed');
check(rateb_runware_reconcile_transport_armed() === false, 'reconcile transport stays disarmed');
check(rateb_runware_owner_video_live_dispatch_armed() === false, 'live dispatch stays disarmed');

echo "\n{$passed} passed, {$failures} failed\n";
echo $failures === 0 ? "ALL_PASS\n" : "ALL_FAIL\n";
exit($failures === 0 ? 0 : 1);
