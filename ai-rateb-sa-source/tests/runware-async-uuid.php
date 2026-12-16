<?php
declare(strict_types=1);

/**
 * Phase 3: durable task UUID + async submission lifecycle.
 * No provider HTTP. Live dispatch remains disarmed.
 */

$testMediaRoot = sys_get_temp_dir() . '/rateb-runware-async-' . bin2hex(random_bytes(5));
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

$owner = ['type' => 'owner', 'user_id' => 11, 'email' => 'owner-async@example.test', 'name' => 'Owner'];
$fakeMp4 = "\0\0\0\x18ftypisom" . str_repeat('x', 2048);

try {
    rateb_video_commercial_use_verify(
        'runware',
        'https://runware.ai/terms',
        'RATEB lab paid proof account',
        gmdate('Y-m-d', time() + 30 * 86400),
        $owner
    );
} catch (Throwable) {
}
check(rateb_video_commercial_use_verified('runware'), 'commercial-use verified');

rateb_runware_owner_video_set_balance_probe(static function (): array {
    return ['ok' => true, 'code' => '', 'balance_usd' => 5.0];
});

function async_clear_user(int $userId): void
{
    $pathInfo = rateb_runware_ledger_path_for_user($userId);
    if (!empty($pathInfo['ok']) && is_file((string) $pathInfo['path'])) {
        @unlink((string) $pathInfo['path']);
    }
}

function async_issue_permit(array $owner): void
{
    $issued = rateb_video_owner_paid_proof_issue('runware', $owner, 300);
    if (empty($issued['ok'])) {
        // Clear freeze blockers from prior cases when needed by tests that settle first.
    }
}

// ---------------------------------------------------------------------------
// UUID persisted BEFORE transport
// ---------------------------------------------------------------------------
async_clear_user(11);
rateb_video_owner_paid_proof_issue('runware', $owner, 300);
$seenUuid = '';
$order = [];
$transport = static function (array $spec) use (&$seenUuid, &$order, $fakeMp4): array {
    $seenUuid = (string) ($spec['task_uuid'] ?? '');
    $order[] = 'transport';
    return [
        'ok' => true,
        'task_id' => $seenUuid,
        'cost' => 0.22,
        'bytes' => $fakeMp4,
        'submission_outcome' => 'acknowledged',
        'provider_acked' => true,
        'code' => 'ok',
    ];
};

// Intercept by wrapping: verify prepared exists when transport runs.
$transportAssert = static function (array $spec) use ($transport, &$order): array {
    $rows = rateb_runware_ledger_find_by_request_id(11, 'async-uuid-1');
    $preparedBefore = false;
    $uuidBefore = '';
    foreach ($rows as $row) {
        if (($row['event'] ?? '') === 'submission' && ($row['status'] ?? '') === 'prepared') {
            $preparedBefore = true;
            $uuidBefore = (string) ($row['task_uuid'] ?? '');
        }
        if (($row['event'] ?? '') === 'submission' && ($row['status'] ?? '') === 'submitting') {
            $order[] = 'submitting_persisted';
        }
    }
    $order[] = 'prepared_before_transport:' . ($preparedBefore ? 'yes' : 'no');
    $order[] = 'uuid_before:' . $uuidBefore;
    return $transport($spec);
};

$r = rateb_runware_owner_video_execute(
    $owner,
    ['request_id' => 'async-uuid-1', 'dry_run' => false],
    $transportAssert
);
check(!empty($r['ok']), 'async success path with durable UUID');
check($seenUuid !== '' && preg_match('/^[0-9a-fA-F-]{36}$/', $seenUuid) === 1, 'UUID is persisted before transport');
check(in_array('prepared_before_transport:yes', $order, true), 'prepared submission exists before transport call');
check(str_contains(implode('|', $order), 'uuid_before:' . $seenUuid), 'same UUID present in ledger before transport');
check(($r['task_id'] ?? '') === $seenUuid, 'result task_id equals durable UUID');

$snap = rateb_runware_ledger_request_submission_snapshot(11, 'async-uuid-1');
check(($snap['task_uuid'] ?? '') === $seenUuid, 'snapshot UUID matches');
check(($snap['state'] ?? '') === 'submitted', 'settled attempt keeps submitted lifecycle state');
check(($snap['unresolved'] ?? true) === false, 'settled attempt is not unresolved for freeze');

// ---------------------------------------------------------------------------
// Same attempt always uses the same UUID
// ---------------------------------------------------------------------------
$again = rateb_runware_owner_video_execute(
    $owner,
    ['request_id' => 'async-uuid-1', 'dry_run' => false],
    static function (array $spec): array {
        throw new RuntimeException('must_not_resubmit');
    }
);
check(($again['ok'] ?? true) === false, 'same attempt does not resubmit');
check((string) ($again['task_id'] ?? $again['detail']['task_uuid'] ?? '') === $seenUuid, 'same attempt always uses the same UUID');
check(($again['detail']['resubmit'] ?? true) === false, 'resubmit explicitly denied');

// ---------------------------------------------------------------------------
// Timeout after submission → submission_unknown
// ---------------------------------------------------------------------------
async_clear_user(11);
rateb_video_owner_paid_proof_issue('runware', $owner, 300);
$timeoutUuid = '';
$timeout = rateb_runware_owner_video_execute(
    $owner,
    ['request_id' => 'async-timeout-1', 'dry_run' => false],
    static function (array $spec) use (&$timeoutUuid): array {
        $timeoutUuid = (string) ($spec['task_uuid'] ?? '');
        return [
            'ok' => false,
            'code' => 'timeout',
            'task_id' => $timeoutUuid,
            'submission_outcome' => 'timeout',
        ];
    }
);
check(($timeout['code'] ?? '') === 'submission_unknown', 'timeout after submission becomes submission_unknown');
check(($timeout['detail']['submission_state'] ?? '') === 'submission_unknown', 'detail submission_state submission_unknown');
check(str_contains((string) ($timeout['detail']['message_ar'] ?? ''), 'غير محسومة'), 'Arabic ambiguous submission message');
$tSnap = rateb_runware_ledger_request_submission_snapshot(11, 'async-timeout-1');
check(($tSnap['state'] ?? '') === 'submission_unknown', 'ledger state submission_unknown');
check(($tSnap['task_uuid'] ?? '') === $timeoutUuid, 'timeout keeps durable UUID');
check(!rateb_runware_ledger_has_event(11, 'async-timeout-1', 'settlement'), 'timeout does not falsely settle as failed');
check(!empty(rateb_runware_owner_lab_unresolved_scan()['unresolved']), 'submission_unknown freezes permits (Phase 2 intact)');

// ---------------------------------------------------------------------------
// Repeated clicks cannot create another task
// ---------------------------------------------------------------------------
$clicks = 0;
$repeat = rateb_runware_owner_video_execute(
    $owner,
    ['request_id' => 'async-timeout-1', 'dry_run' => false],
    static function (array $spec) use (&$clicks): array {
        $clicks++;
        return ['ok' => true, 'submission_outcome' => 'acknowledged', 'task_id' => $spec['task_uuid'], 'cost' => 0.1, 'bytes' => 'x'];
    }
);
check($clicks === 0, 'repeated clicks cannot create another task');
check(($repeat['code'] ?? '') === 'submission_unknown', 'repeat returns existing submission_unknown');
check((string) ($repeat['task_id'] ?? '') === $timeoutUuid, 'repeat returns same UUID');

// New request_id while freeze active: permit issue blocked; without permit consume fails.
$blockedIssue = rateb_video_owner_paid_proof_issue('runware', $owner, 300);
check(($blockedIssue['code'] ?? '') === 'unresolved_runware_attempt', 'Phase 2 freeze remains effective under submission_unknown');

// ---------------------------------------------------------------------------
// Duplicate UUID conflict does not trigger a second submission
// ---------------------------------------------------------------------------
async_clear_user(11);
rateb_video_owner_paid_proof_issue('runware', $owner, 300);
$dupCalls = 0;
$dup = rateb_runware_owner_video_execute(
    $owner,
    ['request_id' => 'async-dup-1', 'dry_run' => false],
    static function (array $spec) use (&$dupCalls): array {
        $dupCalls++;
        return [
            'ok' => false,
            'code' => 'duplicate_uuid',
            'task_id' => (string) ($spec['task_uuid'] ?? ''),
            'submission_outcome' => 'duplicate_uuid',
            'duplicate_uuid' => true,
            'provider_acked' => true,
        ];
    }
);
check(($dup['code'] ?? '') === 'duplicate_uuid_existing', 'duplicate UUID conflict acknowledged without second task');
check($dupCalls === 1, 'duplicate conflict transport invoked once only');
$dupAgain = rateb_runware_owner_video_execute(
    $owner,
    ['request_id' => 'async-dup-1', 'dry_run' => false],
    static function (array $spec) use (&$dupCalls): array {
        $dupCalls++;
        return ['ok' => true, 'submission_outcome' => 'acknowledged', 'task_id' => $spec['task_uuid'], 'cost' => 0.2, 'bytes' => 'x'];
    }
);
check($dupCalls === 1, 'duplicate UUID conflict does not trigger a second submission');
check(($dupAgain['detail']['resubmit'] ?? true) === false, 'post-conflict retry denied');

// ---------------------------------------------------------------------------
// Process interruption after persistence preserves recoverable state
// ---------------------------------------------------------------------------
async_clear_user(11);
rateb_runware_ledger_record_attempt(11, 'async-interrupt-1', [
    'status' => 'planned',
    'modality' => 'video',
    'estimated_usd' => 0.22,
    'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
]);
$interruptUuid = rateb_runware_ledger_new_task_uuid();
rateb_runware_ledger_record_submission(11, 'async-interrupt-1', 'prepared', [
    'task_uuid' => $interruptUuid,
    'estimated_usd' => 0.22,
    'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
    'duration_sec' => 10,
    'resolution' => '720p',
    'pricing_version' => RATEB_RUNWARE_OWNER_VIDEO_PRICING_VERSION,
    'created_at' => gmdate('c'),
    'profile' => 'owner_paid_proof',
]);
rateb_runware_ledger_record_submission(11, 'async-interrupt-1', 'submitting', [
    'task_uuid' => $interruptUuid,
    'estimated_usd' => 0.22,
    'air_id' => RATEB_RUNWARE_OWNER_VIDEO_AIR,
]);
$recovered = rateb_runware_ledger_request_submission_snapshot(11, 'async-interrupt-1');
check(($recovered['task_uuid'] ?? '') === $interruptUuid, 'interruption after persistence preserves UUID');
check(($recovered['state'] ?? '') === 'submitting', 'interruption preserves submitting state');
check(!empty($recovered['unresolved']), 'interrupted submitting remains unresolved');
$noResub = rateb_runware_owner_video_execute(
    $owner,
    ['request_id' => 'async-interrupt-1', 'dry_run' => false],
    static function (): array {
        throw new RuntimeException('must_not_call');
    }
);
check(($noResub['code'] ?? '') === 'submission_in_progress', 'interrupted attempt is not auto-resubmitted');
check((string) ($noResub['task_id'] ?? '') === $interruptUuid, 'recovery references same UUID');

// Immutable UUID guard
$immut = rateb_runware_ledger_record_submission(11, 'async-interrupt-1', 'submission_unknown', [
    'task_uuid' => rateb_runware_ledger_new_task_uuid(),
]);
check(($immut['code'] ?? '') === 'task_uuid_immutable', 'replacement UUID rejected');

// ---------------------------------------------------------------------------
// Settled and pre-dispatch failed retain correct behavior
// ---------------------------------------------------------------------------
async_clear_user(11);
rateb_video_owner_paid_proof_issue('runware', $owner, 300);
$settled = rateb_runware_owner_video_execute(
    $owner,
    ['request_id' => 'async-settled-1', 'dry_run' => false],
    static function (array $spec) use ($fakeMp4): array {
        return [
            'ok' => true,
            'task_id' => (string) $spec['task_uuid'],
            'cost' => 0.21,
            'bytes' => $fakeMp4,
            'submission_outcome' => 'acknowledged',
            'provider_acked' => true,
            'code' => 'ok',
        ];
    }
);
check(!empty($settled['ok']), 'settled attempt succeeds');
check(empty(rateb_runware_owner_lab_unresolved_scan()['unresolved']), 'settled attempt does not freeze');

$pre = rateb_runware_owner_video_preflight($owner, ['dry_run' => false, 'modality' => 'tts']);
check(($pre['ok'] ?? true) === false, 'pre-dispatch voice failure still fail-closed');
check(empty(rateb_runware_owner_lab_unresolved_scan()['unresolved']), 'pre-dispatch failure does not freeze');

async_clear_user(11);
rateb_video_owner_paid_proof_issue('runware', $owner, 300);
$disarmed = rateb_runware_owner_video_execute($owner, ['request_id' => 'async-disarm-1', 'dry_run' => false], null);
check(($disarmed['code'] ?? '') === 'live_dispatch_disabled', 'disarmed path unchanged');
check(empty(rateb_runware_owner_lab_unresolved_scan()['unresolved']), 'live_dispatch_disabled still excluded from freeze');

// Admin surfaces
$adminSrc = (string) file_get_contents(dirname(__DIR__) . '/admin/production-capacity.php');
check(str_contains($adminSrc, 'rateb_runware_owner_lab_open_attempt_summary'), 'admin shows open attempt summary');
check(str_contains($adminSrc, 'runware_request_id'), 'admin reuses stable request_id');
check(str_contains($adminSrc, 'معرّف المهمة') || str_contains($adminSrc, 'Task UUID'), 'admin shows task UUID label');

check(rateb_runware_owner_video_live_dispatch_armed() === false, 'live dispatch remains disarmed');
check(getenv('RATEB_RUNWARE_OWNER_LIVE_DISPATCH') === false || getenv('RATEB_RUNWARE_OWNER_LIVE_DISPATCH') === '', 'LIVE_DISPATCH unset');

rateb_runware_owner_video_set_balance_probe(null);

echo "\n{$passed} passed, {$failures} failed\n";
echo $failures === 0 ? "ALL_PASS\n" : "ALL_FAIL\n";
exit($failures === 0 ? 0 : 1);
