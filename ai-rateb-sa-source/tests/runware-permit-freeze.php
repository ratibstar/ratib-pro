<?php
declare(strict_types=1);

/**
 * Phase 2: unresolved Runware attempt freezes owner paid-proof permit issuance.
 * No provider HTTP. Live dispatch remains disarmed.
 */

$testMediaRoot = sys_get_temp_dir() . '/rateb-runware-freeze-' . bin2hex(random_bytes(5));
mkdir($testMediaRoot, 0700, true);
define('MEDIA_ROOT', $testMediaRoot);

require_once __DIR__ . '/../app/video/provider.php';
require_once __DIR__ . '/../app/video/free-quota.php';
require_once __DIR__ . '/../app/video/free-adapters.php';
require_once __DIR__ . '/../app/video/owner-free-proof.php';
require_once __DIR__ . '/../app/video/commercial-use-verification.php';
require_once __DIR__ . '/../app/ai/runware/ledger.php';
require_once __DIR__ . '/../app/ai/runware/owner-video-adapter.php';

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
    'RUNWARE_API_KEY', 'RATEB_RUNWARE_PAID_APPROVED', 'RATEB_RUNWARE_FREE_ENTITLEMENT',
    'RATEB_RUNWARE_VIDEO_MODEL', 'RATEB_VIDEO_PAID_APPROVED',
    'RATEB_RUNWARE_GATEWAY_ENABLED', 'RATEB_RUNWARE_VIDEO_ENABLED',
    'RATEB_RUNWARE_OWNER_LIVE_DISPATCH',
] as $env) {
    putenv($env);
    unset($_ENV[$env], $_SERVER[$env]);
}
putenv('RATEB_RUNWARE_PAID_APPROVED=1');
putenv('RATEB_RUNWARE_FREE_ENTITLEMENT=0');
putenv('RATEB_RUNWARE_VIDEO_MODEL=pixverse:1@7');
putenv('RUNWARE_API_KEY=runware-test-key-not-real');

$owner = ['type' => 'owner', 'user_id' => 7, 'email' => 'owner-freeze@example.test', 'name' => 'Owner'];

try {
    rateb_video_commercial_use_verify(
        'runware',
        'https://runware.ai/terms',
        'RATEB lab paid proof account',
        gmdate('Y-m-d', time() + 30 * 86400),
        $owner
    );
} catch (Throwable) {
    // continue; gates checked below
}
check(rateb_video_commercial_use_verified('runware') === true, 'commercial-use verified for freeze tests');

/**
 * @param list<array<string,mixed>> $events
 */
function freeze_seed_trail(int $userId, string $requestId, array $events): void
{
    foreach ($events as $ev) {
        $ev['request_id'] = $requestId;
        $event = (string) ($ev['event'] ?? 'attempt');
        if ($event === 'attempt') {
            rateb_runware_ledger_record_attempt($userId, $requestId, $ev);
        } elseif ($event === 'dispatch') {
            rateb_runware_ledger_record_dispatch($userId, $requestId, $ev);
        } elseif ($event === 'provider_response') {
            rateb_runware_ledger_record_provider_response($userId, $requestId, $ev);
        } elseif ($event === 'settlement') {
            rateb_runware_ledger_record_settlement($userId, $requestId, $ev);
        } else {
            rateb_runware_ledger_append($userId, $ev);
        }
    }
}

function freeze_clear_ledger(int $userId): void
{
    $pathInfo = rateb_runware_ledger_path_for_user($userId);
    if (!empty($pathInfo['ok']) && is_file((string) $pathInfo['path'])) {
        @unlink((string) $pathInfo['path']);
    }
}

// ---------------------------------------------------------------------------
// Baseline: clear ledger allows issue
// ---------------------------------------------------------------------------
freeze_clear_ledger(7);
$okIssue = rateb_video_owner_paid_proof_issue('runware', $owner, 300);
check(!empty($okIssue['ok']), 'settled/clear ledger allows permit issue');
check(rateb_video_owner_free_proof_may_create('runware') === true, 'permit active after clear issue');

// ---------------------------------------------------------------------------
// unknown_cost (provider_response, no settlement) blocks
// ---------------------------------------------------------------------------
freeze_clear_ledger(7);
freeze_seed_trail(7, 'frz-unk-1', [
    ['event' => 'attempt', 'status' => 'planned', 'estimated_usd' => 0.22, 'modality' => 'video'],
    ['event' => 'dispatch', 'status' => 'submitted', 'estimated_usd' => 0.22],
    ['event' => 'provider_response', 'status' => 'unknown_cost', 'estimated_usd' => 0.22],
]);
$scanUnk = rateb_runware_owner_lab_unresolved_scan();
check(!empty($scanUnk['unresolved']) && ($scanUnk['reason'] ?? '') === 'unknown_cost', 'scan detects unknown_cost');
$blockUnk = rateb_video_owner_paid_proof_issue('runware', $owner, 300);
check(($blockUnk['ok'] ?? true) === false && ($blockUnk['code'] ?? '') === 'unresolved_runware_attempt', 'unknown_cost blocks permit issuance');
check(str_contains((string) ($blockUnk['message_ar'] ?? ''), 'غير محسومة'), 'unknown_cost returns Arabic admin message');

// ---------------------------------------------------------------------------
// failed_unknown_cost settlement blocks
// ---------------------------------------------------------------------------
freeze_clear_ledger(7);
freeze_seed_trail(7, 'frz-fail-unk', [
    ['event' => 'attempt', 'status' => 'planned', 'estimated_usd' => 0.22, 'modality' => 'video'],
    ['event' => 'provider_response', 'status' => 'unknown_cost', 'estimated_usd' => 0.22],
    ['event' => 'settlement', 'status' => 'failed_unknown_cost', 'estimated_usd' => 0.22],
]);
$blockFailUnk = rateb_video_owner_paid_proof_issue('runware', $owner, 300);
check(($blockFailUnk['code'] ?? '') === 'unresolved_runware_attempt', 'failed_unknown_cost blocks permit issuance');
check(
    ($blockFailUnk['reason'] ?? '') === 'failed_unknown_cost'
    || str_contains((string) ($blockFailUnk['detail'] ?? ''), 'failed_unknown_cost'),
    'failed_unknown_cost reason exposed'
);

// ---------------------------------------------------------------------------
// Submitted / unsettled (dispatch only) blocks
// ---------------------------------------------------------------------------
freeze_clear_ledger(7);
freeze_seed_trail(7, 'frz-sub-1', [
    ['event' => 'attempt', 'status' => 'planned', 'estimated_usd' => 0.22, 'modality' => 'video'],
    ['event' => 'dispatch', 'status' => 'submitted', 'estimated_usd' => 0.22],
]);
$scanSub = rateb_runware_owner_lab_unresolved_scan();
check(!empty($scanSub['unresolved']) && ($scanSub['reason'] ?? '') === 'submitted_unsettled', 'scan detects submitted/unsettled');
$blockSub = rateb_video_owner_paid_proof_issue('runware', $owner, 300);
check(($blockSub['code'] ?? '') === 'unresolved_runware_attempt', 'submitted/unsettled blocks permit issuance');

// Provider response with known cost but no settlement also blocks
freeze_clear_ledger(7);
freeze_seed_trail(7, 'frz-prov-open', [
    ['event' => 'attempt', 'status' => 'planned', 'estimated_usd' => 0.22, 'modality' => 'video'],
    ['event' => 'provider_response', 'status' => 'provider_received', 'actual_usd' => 0.22, 'estimated_usd' => 0.22],
]);
$blockProv = rateb_video_owner_paid_proof_issue('runware', $owner, 300);
check(($blockProv['code'] ?? '') === 'unresolved_runware_attempt', 'provider_response without settlement blocks');

// ---------------------------------------------------------------------------
// Settled attempts do not block
// ---------------------------------------------------------------------------
freeze_clear_ledger(7);
freeze_seed_trail(7, 'frz-settled', [
    ['event' => 'attempt', 'status' => 'planned', 'estimated_usd' => 0.22, 'modality' => 'video'],
    ['event' => 'dispatch', 'status' => 'submitted', 'estimated_usd' => 0.22],
    ['event' => 'provider_response', 'status' => 'provider_received', 'actual_usd' => 0.22, 'estimated_usd' => 0.22],
    ['event' => 'settlement', 'status' => 'settled', 'actual_usd' => 0.22, 'estimated_usd' => 0.22],
]);
$okSettled = rateb_video_owner_paid_proof_issue('runware', $owner, 300);
check(!empty($okSettled['ok']), 'settled attempts do not block permit issuance');

freeze_clear_ledger(7);
freeze_seed_trail(7, 'frz-failed-known', [
    ['event' => 'attempt', 'status' => 'planned', 'estimated_usd' => 0.22, 'modality' => 'video'],
    ['event' => 'provider_response', 'status' => 'provider_received', 'actual_usd' => 0.11, 'estimated_usd' => 0.22],
    ['event' => 'settlement', 'status' => 'failed', 'actual_usd' => 0.11, 'estimated_usd' => 0.22],
]);
$okFailedKnown = rateb_video_owner_paid_proof_issue('runware', $owner, 300);
check(!empty($okFailedKnown['ok']), 'failed-with-known-cost settlement does not block');

// ---------------------------------------------------------------------------
// live_dispatch_disabled does not block
// ---------------------------------------------------------------------------
freeze_clear_ledger(7);
freeze_seed_trail(7, 'frz-disarm', [
    ['event' => 'attempt', 'status' => 'live_dispatch_disabled', 'estimated_usd' => 0.22, 'modality' => 'video'],
]);
check(empty(rateb_runware_owner_lab_unresolved_scan()['unresolved']), 'live_dispatch_disabled scan clear');
$okDisarm = rateb_video_owner_paid_proof_issue('runware', $owner, 300);
check(!empty($okDisarm['ok']), 'live_dispatch_disabled does not block permit issuance');

// ---------------------------------------------------------------------------
// Failed preflight before provider submission does not block
// ---------------------------------------------------------------------------
freeze_clear_ledger(7);
putenv('RATEB_RUNWARE_PAID_APPROVED=0');
$preFail = rateb_runware_owner_video_preflight($owner, ['dry_run' => false]);
check(($preFail['ok'] ?? true) === false, 'preflight fails closed when paid approval off');
check(empty(rateb_runware_owner_lab_unresolved_scan()['unresolved']), 'failed preflight leaves no unresolved trail');
putenv('RATEB_RUNWARE_PAID_APPROVED=1');
$okAfterPre = rateb_video_owner_paid_proof_issue('runware', $owner, 300);
check(!empty($okAfterPre['ok']), 'failed preflight before provider does not block permit issuance');

// Dry-run attempt also excluded
freeze_clear_ledger(7);
freeze_seed_trail(7, 'frz-dry', [
    ['event' => 'attempt', 'status' => 'dry_run', 'estimated_usd' => 0.22, 'modality' => 'video'],
]);
$okDry = rateb_video_owner_paid_proof_issue('runware', $owner, 300);
check(!empty($okDry['ok']), 'dry_run attempt does not block permit issuance');

// ---------------------------------------------------------------------------
// Repeated permit requests cannot bypass the freeze
// ---------------------------------------------------------------------------
freeze_clear_ledger(7);
freeze_seed_trail(7, 'frz-repeat', [
    ['event' => 'attempt', 'status' => 'planned', 'estimated_usd' => 0.22, 'modality' => 'video'],
    ['event' => 'dispatch', 'status' => 'submitted', 'estimated_usd' => 0.22],
]);
$r1 = rateb_video_owner_paid_proof_issue('runware', $owner, 300);
$r2 = rateb_video_owner_paid_proof_issue('runware', $owner, 300);
$r3 = rateb_video_owner_paid_proof_issue('runware', $owner, 300);
check(($r1['code'] ?? '') === 'unresolved_runware_attempt', 'repeat issue #1 still frozen');
check(($r2['code'] ?? '') === 'unresolved_runware_attempt', 'repeat issue #2 still frozen');
check(($r3['code'] ?? '') === 'unresolved_runware_attempt', 'repeat issue #3 still frozen');
check(($r1['ok'] ?? true) === false && ($r2['ok'] ?? true) === false && ($r3['ok'] ?? true) === false, 'repeated requests cannot bypass the freeze');

// ---------------------------------------------------------------------------
// Concurrent issuance cannot bypass the atomic freeze lock
// ---------------------------------------------------------------------------
freeze_clear_ledger(7);
$appRoot = dirname(__DIR__);
$childPath = $testMediaRoot . '/freeze-holder.php';
$childCode = "<?php\ndeclare(strict_types=1);\ndefine('MEDIA_ROOT', " . var_export($testMediaRoot, true) . ");\n"
    . "require_once " . var_export($appRoot . '/app/ai/runware/ledger.php', true) . ";\n"
    . "\$hold = rateb_runware_owner_lab_with_freeze_lock(static function (): bool {\n"
    . "    rateb_runware_ledger_record_attempt(7, 'frz-race', [\n"
    . "        'modality' => 'video', 'status' => 'planned', 'estimated_usd' => 0.22,\n"
    . "    ]);\n"
    . "    rateb_runware_ledger_record_dispatch(7, 'frz-race', [\n"
    . "        'status' => 'submitted', 'estimated_usd' => 0.22,\n"
    . "    ]);\n"
    . "    usleep(800000);\n"
    . "    return true;\n"
    . "});\n"
    . "fwrite(STDOUT, !empty(\$hold['ok']) ? \"HELD_OK\\n\" : \"HELD_FAIL\\n\");\n";
file_put_contents($childPath, $childCode);

$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
];
$proc = proc_open([PHP_BINARY, $childPath], $descriptors, $pipes, null, null);
$raceIssue = ['ok' => true, 'code' => 'not_run'];
if (is_resource($proc)) {
    fclose($pipes[0]);
    usleep(150000); // let child acquire freeze lock and seed unresolved
    $t0 = microtime(true);
    $raceIssue = rateb_video_owner_paid_proof_issue('runware', $owner, 300);
    $elapsed = microtime(true) - $t0;
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    check(str_contains((string) $out, 'HELD_OK'), 'concurrent holder acquired freeze lock');
    check($elapsed >= 0.5, 'issue waited on freeze lock (serialized)');
    check(($raceIssue['ok'] ?? true) === false && ($raceIssue['code'] ?? '') === 'unresolved_runware_attempt', 'concurrent issuance cannot bypass atomic lock');
} else {
    check(false, 'concurrent holder process started');
    check(false, 'issue waited on freeze lock (serialized)');
    check(false, 'concurrent issuance cannot bypass atomic lock');
}

// ---------------------------------------------------------------------------
// Existing idempotency / ledger behavior intact
// ---------------------------------------------------------------------------
freeze_clear_ledger(7);
$a1 = rateb_runware_ledger_record_attempt(7, 'frz-idem', ['status' => 'planned', 'modality' => 'video', 'estimated_usd' => 0.1]);
$a2 = rateb_runware_ledger_record_attempt(7, 'frz-idem', ['status' => 'planned', 'modality' => 'video', 'estimated_usd' => 0.1]);
check(!empty($a1['ok']) && ($a2['code'] ?? '') === 'duplicate_attempt', 'ledger duplicate attempt still rejected');
rateb_runware_ledger_record_dispatch(7, 'frz-idem', ['status' => 'submitted']);
rateb_runware_ledger_record_provider_response(7, 'frz-idem', ['status' => 'provider_received', 'actual_usd' => 0.1]);
$s1 = rateb_runware_ledger_record_settlement(7, 'frz-idem', ['status' => 'settled', 'actual_usd' => 0.1]);
$s2 = rateb_runware_ledger_record_settlement(7, 'frz-idem', ['status' => 'settled', 'actual_usd' => 0.1]);
check(!empty($s1['ok']) && ($s2['code'] ?? '') === 'duplicate_settlement', 'ledger duplicate settlement still rejected');
$okAfterIdem = rateb_video_owner_paid_proof_issue('runware', $owner, 300);
check(!empty($okAfterIdem['ok']), 'after conclusive settlement permit issue works again');

// Admin UI surfaces freeze controls (static)
$adminSrc = (string) file_get_contents($appRoot . '/admin/production-capacity.php');
check(str_contains($adminSrc, 'rateb_runware_owner_lab_permit_freeze_status'), 'admin loads permit freeze status');
check(str_contains($adminSrc, 'disabled'), 'admin disables issue button when frozen');
check(str_contains($adminSrc, 'غير محسومة'), 'admin Arabic freeze message present');

check(rateb_runware_owner_video_live_dispatch_armed() === false, 'live dispatch remains disarmed');
check(getenv('RATEB_RUNWARE_OWNER_LIVE_DISPATCH') === false || getenv('RATEB_RUNWARE_OWNER_LIVE_DISPATCH') === '', 'LIVE_DISPATCH env unset');
check(getenv('RATEB_RUNWARE_PAID_APPROVED') === '1', 'tests used local paid flag only (not production)');

echo "\n{$passed} passed, {$failures} failed\n";
echo $failures === 0 ? "ALL_PASS\n" : "ALL_FAIL\n";
exit($failures === 0 ? 0 : 1);
