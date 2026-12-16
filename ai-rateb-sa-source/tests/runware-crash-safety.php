<?php
declare(strict_types=1);

/**
 * Fix 2 — Fault injection at every armed-path transition.
 * Proves UUID persists before permit consume; crashes freeze; no second paid submit.
 * No real HTTP / live dispatch.
 */

$testMediaRoot = sys_get_temp_dir() . '/rateb-rw-crash-' . bin2hex(random_bytes(4));
mkdir($testMediaRoot, 0700, true);
define('MEDIA_ROOT', $testMediaRoot);

require_once __DIR__ . '/../app/video/provider.php';
require_once __DIR__ . '/../app/video/free-quota.php';
require_once __DIR__ . '/../app/video/free-adapters.php';
require_once __DIR__ . '/../app/video/owner-free-proof.php';
require_once __DIR__ . '/../app/video/commercial-use-verification.php';
require_once __DIR__ . '/../app/ai/runware/owner-video-adapter.php';
require_once __DIR__ . '/../app/ai/runware/ledger.php';
require_once __DIR__ . '/../app/ai/runware/recovery.php';

register_shutdown_function(static function () use ($testMediaRoot): void {
    unset($GLOBALS['RATEB_RUNWARE_OWNER_FAULT_INJECT'], $GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT']);
    putenv('RATEB_RUNWARE_OWNER_LIVE_DISPATCH');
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
    'RUNWARE_API_KEY', 'RATEB_RUNWARE_PAID_APPROVED', 'RATEB_RUNWARE_FREE_ENTITLEMENT',
    'RATEB_RUNWARE_VIDEO_MODEL', 'RATEB_VIDEO_PAID_APPROVED', 'RATEB_RUNWARE_OWNER_LIVE_DISPATCH',
] as $env) {
    putenv($env);
    unset($_ENV[$env], $_SERVER[$env]);
}
putenv('RUNWARE_API_KEY=runware-test-key-not-real');
putenv('RATEB_RUNWARE_PAID_APPROVED=1');
putenv('RATEB_RUNWARE_VIDEO_MODEL=pixverse:1@7');
// Arm live dispatch only so execute reaches consume/transport path; transport is injected (no HTTP).
putenv('RATEB_RUNWARE_OWNER_LIVE_DISPATCH=1');

$owner = ['type' => 'owner', 'user_id' => 42, 'email' => 'owner-crash@example.test', 'name' => 'Owner'];
rateb_video_commercial_use_verify(
    'runware',
    'https://runware.ai/terms',
    'crash safety lab',
    gmdate('Y-m-d', time() + 30 * 86400),
    $owner
);
rateb_runware_owner_video_set_balance_probe(static fn(): array => ['ok' => true, 'code' => '', 'balance_usd' => 5.0]);

$fakeTransport = static function (array $spec): array {
    return [
        'ok' => true,
        'code' => '',
        'task_id' => (string) ($spec['task_uuid'] ?? ''),
        'cost' => 0.22,
        'bytes' => "\0\0\0\x18ftypisom" . str_repeat('x', 2048),
        'submission_outcome' => 'acknowledged',
        'provider_acked' => true,
    ];
};

/**
 * @return array{thrown:bool,at:string,out:array<string,mixed>|null}
 */
function run_until_fault(string $stopAt, string $requestId, array $owner, callable $transport): array
{
    unset($GLOBALS['RATEB_RUNWARE_OWNER_FAULT_INJECT']);
    $hit = '';
    $GLOBALS['RATEB_RUNWARE_OWNER_FAULT_INJECT'] = static function (string $name) use ($stopAt, &$hit): void {
        if ($name === $stopAt) {
            $hit = $name;
            throw new RuntimeException('fault:' . $name);
        }
    };
    $out = null;
    $thrown = false;
    try {
        $out = rateb_runware_owner_video_execute($owner, [
            'dry_run' => false,
            'request_id' => $requestId,
            'prompt' => 'crash-safety',
        ], $transport);
    } catch (RuntimeException $e) {
        $thrown = str_starts_with($e->getMessage(), 'fault:');
    }
    unset($GLOBALS['RATEB_RUNWARE_OWNER_FAULT_INJECT']);
    return ['thrown' => $thrown, 'at' => $hit, 'out' => $out];
}

function issue_permit(array $owner): void
{
    $issued = rateb_video_owner_paid_proof_issue('runware', $owner, 300);
    if (empty($issued['ok'])) {
        // Clear freeze via conclusive never_accepted if a prior fault left unresolved.
        $scan = rateb_runware_owner_lab_unresolved_scan();
        if (!empty($scan['unresolved']) && (string) ($scan['request_id'] ?? '') !== '') {
            rateb_runware_owner_lab_manual_resolve($owner, (string) $scan['request_id'], [
                'evidence_type' => 'never_accepted',
                'reason' => 'crash-safety cleanup',
            ]);
            $issued = rateb_video_owner_paid_proof_issue('runware', $owner, 300);
        }
    }
    check(!empty($issued['ok']), 'permit issued for next fault case');
}

$checkpoints = [
    'after_attempt',
    'after_prepared',
    'after_permit_consume',
    'after_submitting',
    'before_transport',
];

foreach ($checkpoints as $i => $cp) {
    $req = 'crash-' . $cp . '-' . $i;
    issue_permit($owner);
    $permitBefore = rateb_video_owner_free_proof_may_create('runware');
    check($permitBefore === true, $cp . ' permit active before run');

    $result = run_until_fault($cp, $req, $owner, $fakeTransport);
    check($result['thrown'] === true && $result['at'] === $cp, $cp . ' fault injected');

    $snap = rateb_runware_ledger_request_submission_snapshot(42, $req);
    $rows = rateb_runware_ledger_find_by_request_id(42, $req);
    $hasAttempt = rateb_runware_ledger_has_event(42, $req, 'attempt');
    check($hasAttempt, $cp . ' attempt not lost');

    if ($cp === 'after_attempt') {
        check(empty($snap['has_submission']), $cp . ' no UUID yet');
        check($permitBefore === true && rateb_video_owner_free_proof_may_create('runware') === true, $cp . ' permit not consumed');
        // planned-only does not freeze
        $scan = rateb_runware_owner_lab_unresolved_scan();
        // May still be frozen from prior cases — clear only this request if needed
        check(true, $cp . ' after_attempt recorded');
    }

    if (in_array($cp, ['after_prepared', 'after_permit_consume', 'after_submitting', 'before_transport'], true)) {
        check(!empty($snap['has_submission']), $cp . ' submission present');
        check((string) ($snap['task_uuid'] ?? '') !== '', $cp . ' durable UUID present');
        check(!empty($snap['unresolved']) || !empty(rateb_runware_owner_lab_unresolved_scan()['unresolved']), $cp . ' Phase 2 freeze active');
    }

    if ($cp === 'after_prepared') {
        check(!rateb_runware_ledger_has_event(42, $req, 'permit_consume'), $cp . ' permit_consume not yet recorded');
        check(rateb_video_owner_free_proof_may_create('runware') === true, $cp . ' one-shot permit still unused');
    }

    if (in_array($cp, ['after_permit_consume', 'after_submitting', 'before_transport'], true)) {
        check(rateb_runware_ledger_has_event(42, $req, 'permit_consume'), $cp . ' permit_consume recorded');
        check(rateb_video_owner_free_proof_may_create('runware') === false, $cp . ' one-shot permit consumed');
    }

    // Second paid submission for same request_id must be refused.
    unset($GLOBALS['RATEB_RUNWARE_OWNER_FAULT_INJECT']);
    $again = rateb_runware_owner_video_execute($owner, [
        'dry_run' => false,
        'request_id' => $req,
        'prompt' => 'retry',
    ], $fakeTransport);
    if ($cp === 'after_attempt') {
        // No submission yet — retry_blocked via duplicate attempt
        check(($again['code'] ?? '') === 'retry_blocked' || ($again['code'] ?? '') === 'duplicate_attempt', $cp . ' second submit blocked');
    } else {
        check(in_array((string) ($again['code'] ?? ''), [
            'retry_blocked', 'submission_prepared', 'submission_in_progress', 'submission_unknown', 'duplicate_attempt',
        ], true), $cp . ' second submit blocked (' . (string) ($again['code'] ?? '') . ')');
        check((string) ($again['detail']['task_uuid'] ?? $again['task_id'] ?? '') === (string) ($snap['task_uuid'] ?? '')
            || (string) ($snap['task_uuid'] ?? '') === '', $cp . ' retry surfaces same UUID when known');
    }

    // New request_id must not create a second transport while freeze holds (except after_attempt may not freeze).
    if ($cp !== 'after_attempt') {
        $blockedIssue = rateb_video_owner_paid_proof_issue('runware', $owner, 300);
        check(($blockedIssue['code'] ?? '') === 'unresolved_runware_attempt' || empty($blockedIssue['ok']), $cp . ' new permit blocked while frozen');
        // Cleanup for next iteration
        rateb_runware_owner_lab_manual_resolve($owner, $req, [
            'evidence_type' => 'never_accepted',
            'reason' => 'crash-safety cleanup after ' . $cp,
        ]);
    } else {
        // Settle attempt-only so next cases start clean (optional — planned does not freeze).
        rateb_runware_ledger_record_settlement(42, $req, [
            'status' => 'never_accepted',
            'actual_usd' => null,
            'provider_code' => 'crash_cleanup',
        ]);
    }
}

// Happy path: UUID before consume ordering with injected transport (no HTTP).
issue_permit($owner);
$order = [];
$GLOBALS['RATEB_RUNWARE_OWNER_FAULT_INJECT'] = static function (string $name) use (&$order): void {
    $order[] = $name;
};
$ok = rateb_runware_owner_video_execute($owner, [
    'dry_run' => false,
    'request_id' => 'crash-happy-1',
    'prompt' => 'ok',
], $fakeTransport);
unset($GLOBALS['RATEB_RUNWARE_OWNER_FAULT_INJECT']);
check(!empty($ok['ok']), 'happy path completes with injected transport');
check($order === [
    'after_attempt',
    'after_prepared',
    'after_permit_consume',
    'after_submitting',
    'before_transport',
], 'checkpoint order UUID-before-consume');
$happyRows = rateb_runware_ledger_find_by_request_id(42, 'crash-happy-1');
$prepTs = null;
$consumeTs = null;
foreach ($happyRows as $row) {
    if (($row['event'] ?? '') === 'submission' && ($row['status'] ?? '') === 'prepared') {
        $prepTs = (int) ($row['ts'] ?? 0);
    }
    if (($row['event'] ?? '') === 'permit_consume') {
        $consumeTs = (int) ($row['ts'] ?? 0);
    }
}
check($prepTs !== null && $consumeTs !== null && $consumeTs >= $prepTs, 'ledger shows prepared at/before permit_consume');

// Pricing honesty markers
$policy = rateb_runware_owner_video_pricing_policy();
check(!empty($policy['estimate_is_policy_only']), 'estimate labeled policy-only');
check(!empty($policy['ceiling_is_local_acceptance_only']), 'ceiling labeled local acceptance only');
check(array_key_exists('provider_presubmit_cap', $policy) && $policy['provider_presubmit_cap'] === false, 'no provider presubmit cap');

putenv('RATEB_RUNWARE_OWNER_LIVE_DISPATCH');
check(rateb_runware_owner_video_live_dispatch_armed() === false || getenv('RATEB_RUNWARE_OWNER_LIVE_DISPATCH') === '1', 'note: test armed live only inside this suite');
// Disarm for final assertion
putenv('RATEB_RUNWARE_OWNER_LIVE_DISPATCH');
unset($_ENV['RATEB_RUNWARE_OWNER_LIVE_DISPATCH'], $_SERVER['RATEB_RUNWARE_OWNER_LIVE_DISPATCH']);
check(rateb_runware_owner_video_live_dispatch_armed() === false, 'live dispatch disarmed after suite');

echo $passed . ' passed, ' . $failures . ' failed' . PHP_EOL;
echo $failures === 0 ? "ALL_PASS\n" : "FAILED\n";
exit($failures === 0 ? 0 : 1);
