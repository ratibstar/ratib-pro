<?php
declare(strict_types=1);

/**
 * Static / simulated tests for sole owner Runware video entry.
 * No real provider HTTP. Injectable balance probe + transport only.
 */

$testMediaRoot = sys_get_temp_dir() . '/rateb-owner-video-' . bin2hex(random_bytes(5));
mkdir($testMediaRoot, 0700, true);
define('MEDIA_ROOT', $testMediaRoot);

require_once __DIR__ . '/../app/video/provider.php';
require_once __DIR__ . '/../app/video/free-quota.php';
require_once __DIR__ . '/../app/video/free-adapters.php';
require_once __DIR__ . '/../app/video/owner-free-proof.php';
require_once __DIR__ . '/../app/video/commercial-use-verification.php';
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
    'RATEB_RUNWARE_IMAGE_ENABLED', 'RATEB_RUNWARE_TEXT_ENABLED',
    'RATEB_RUNWARE_MUSIC_ENABLED', 'RATEB_RUNWARE_SFX_ENABLED',
    'RATEB_RUNWARE_USER_DAILY_CAP_USD', 'RATEB_RUNWARE_OWNER_LIVE_DISPATCH',
] as $env) {
    putenv($env);
    unset($_ENV[$env], $_SERVER[$env]);
}

putenv('RATEB_RUNWARE_PAID_APPROVED=0');
putenv('RATEB_RUNWARE_FREE_ENTITLEMENT=0');
putenv('RATEB_RUNWARE_VIDEO_MODEL=pixverse:1@7');
putenv('RUNWARE_API_KEY=runware-test-key-not-real');

$owner = ['type' => 'owner', 'user_id' => 42, 'email' => 'owner@example.test', 'name' => 'Owner'];
$customer = ['type' => 'customer', 'user_id' => 99, 'email' => 'cust@example.test'];
$fakeMp4 = "\0\0\0\x18ftypisom" . str_repeat('x', 2048);

$probeCalls = 0;
rateb_runware_owner_video_set_balance_probe(static function () use (&$probeCalls): array {
    $probeCalls++;
    return ['ok' => true, 'code' => '', 'balance_usd' => 5.0];
});

// ---------------------------------------------------------------------------
// Caller-supplied balance/estimate ignored; probe required
// ---------------------------------------------------------------------------
check(rateb_runware_owner_video_customer_flags_disabled() === true, 'customer Runware flags disabled');
check(rateb_runware_owner_video_live_dispatch_armed() === false, 'live dispatch disarmed by default');

$r = rateb_runware_owner_video_preflight($customer, [
    'balance_usd' => 999,
    'estimated_usd' => 0.01,
]);
check(($r['code'] ?? '') === 'owner_only', 'customer rejected even with fake balance/estimate');

putenv('RATEB_RUNWARE_PAID_APPROVED=1');
rateb_video_commercial_use_verify(
    'runware',
    'https://runware.ai/terms',
    'RATEB lab paid proof account',
    gmdate('Y-m-d', time() + 30 * 86400),
    $owner
);
rateb_video_owner_paid_proof_issue('runware', $owner, 300);

$beforeProbe = $probeCalls;
$r = rateb_runware_owner_video_preflight($owner, [
    'balance_usd' => 0.01,      // spoof — must be ignored
    'estimated_usd' => 9.99,    // spoof — must be ignored
]);
check(($r['ok'] ?? false) === true, 'preflight succeeds using server probe+policy, not caller spoof');
check($probeCalls === $beforeProbe + 1, 'server-side balance probe invoked');
check(abs((float) ($r['detail']['estimated_usd'] ?? 0) - RATEB_RUNWARE_OWNER_VIDEO_POLICY_ESTIMATE_USD) < 1e-9, 'estimate from fixed policy');
check(abs((float) ($r['detail']['balance_usd'] ?? 0) - 5.0) < 1e-9, 'balance from probe not caller');
check(($r['detail']['trusted_preflight'] ?? false) === true, 'trusted_preflight marker set');

// Strip helper removes untrusted keys
$stripped = rateb_runware_owner_video_strip_untrusted_cost_params([
    'balance_usd' => 1,
    'estimated_usd' => 2,
    'duration_sec' => 15,
    'prompt' => 'keep',
]);
check(!isset($stripped['balance_usd']) && !isset($stripped['estimated_usd']) && !isset($stripped['duration_sec']), 'untrusted cost/profile keys stripped');
check(($stripped['prompt'] ?? '') === 'keep', 'prompt retained after strip');

// Unknown / unavailable pricing fails closed
rateb_runware_owner_video_set_pricing_policy(static function (): array {
    return ['ok' => false, 'code' => 'pricing_unavailable'];
});
$r = rateb_runware_owner_video_preflight($owner, ['balance_usd' => 999, 'estimated_usd' => 0.01]);
check(($r['code'] ?? '') === 'pricing_unavailable', 'unknown pricing fails closed');
rateb_runware_owner_video_set_pricing_policy(static function (): array {
    return [
        'ok' => true,
        'code' => '',
        'estimated_usd' => 0.75,
        'ceiling_usd' => 0.50,
        'pricing_version' => 'bad',
    ];
});
$r = rateb_runware_owner_video_preflight($owner, []);
check(($r['code'] ?? '') === 'cost_ceiling', 'policy estimate above $0.50 rejected');
rateb_runware_owner_video_set_pricing_policy(null);

// Balance below $5
rateb_runware_owner_video_set_balance_probe(static function (): array {
    return ['ok' => true, 'code' => '', 'balance_usd' => 4.99];
});
$r = rateb_runware_owner_video_preflight($owner, ['balance_usd' => 999]);
check(($r['code'] ?? '') === 'insufficient_balance', 'balance below $5 rejected despite caller spoof');

rateb_runware_owner_video_set_balance_probe(static function (): array {
    return ['ok' => false, 'code' => 'balance_probe_failed'];
});
$r = rateb_runware_owner_video_preflight($owner, ['balance_usd' => 999]);
check(($r['code'] ?? '') === 'balance_probe_failed', 'failed probe rejects; caller balance ignored');

rateb_runware_owner_video_set_balance_probe(static function (): array {
    return ['ok' => true, 'code' => '', 'balance_usd' => 5.0];
});

// Profile overrides from caller cannot change locked profile (stripped)
$r = rateb_runware_owner_video_preflight($owner, [
    'duration_sec' => 15,
    'resolution' => '1080p',
    'audio' => true,
]);
check(($r['ok'] ?? false) === true, 'caller profile overrides ignored (server-fixed)');
check(($r['detail']['duration_sec'] ?? 0) === 10, 'duration fixed 10s');
check(($r['detail']['resolution'] ?? '') === '720p', 'resolution fixed 720p');
check(($r['detail']['audio'] ?? true) === false, 'audio fixed false');

$r = rateb_runware_owner_video_preflight($owner, ['modality' => 'tts']);
check(($r['code'] ?? '') === 'modality_not_allowed', 'owner video adapter rejects tts');

// ---------------------------------------------------------------------------
// Dry-run / live disarmed — no permit consume, no HTTP
// ---------------------------------------------------------------------------
$beforePermit = rateb_video_owner_free_proof_may_create('runware');
$dry = rateb_runware_owner_video_execute($owner, ['request_id' => 'req-dry-1', 'dry_run' => true]);
check(($dry['code'] ?? '') === 'dispatch_not_implemented', 'dry-run dispatch_not_implemented');
check(($dry['detail']['permit_consumed'] ?? true) === false, 'dry-run does not consume permit');
check(rateb_video_owner_free_proof_may_create('runware') === $beforePermit, 'permit still active after dry-run');

$disarmed = rateb_runware_owner_video_execute($owner, [
    'request_id' => 'req-disarm-1',
    'dry_run' => false,
    'balance_usd' => 999,
    'estimated_usd' => 0.01,
], null);
check(($disarmed['code'] ?? '') === 'live_dispatch_disabled', 'unarmed live path does not dispatch');
check(rateb_video_owner_free_proof_may_create('runware') === true, 'permit not consumed when live disarmed');
check(rateb_runware_ledger_has_event(42, 'req-disarm-1', 'attempt') === true, 'attempt recorded before refused dispatch');
$disarmRows = rateb_runware_ledger_find_by_request_id(42, 'req-disarm-1');
$disarmAttemptStatus = '';
foreach ($disarmRows as $row) {
    if (($row['event'] ?? '') === 'attempt') {
        $disarmAttemptStatus = (string) ($row['status'] ?? '');
    }
}
check($disarmAttemptStatus === 'live_dispatch_disabled', 'disarmed attempt status is live_dispatch_disabled');
check(empty(rateb_runware_owner_lab_unresolved_scan()['unresolved']), 'live_dispatch_disabled does not freeze permits');

// ---------------------------------------------------------------------------
// Simulated transport success + permit once + ledger
// ---------------------------------------------------------------------------
$transportCalls = 0;
$transport = static function (array $spec) use (&$transportCalls, $fakeMp4): array {
    $transportCalls++;
    check(($spec['air_id'] ?? '') === 'pixverse:1@7', 'transport profile air locked');
    check(($spec['duration_sec'] ?? 0) === 10, 'transport duration locked');
    check(($spec['resolution'] ?? '') === '720p', 'transport resolution locked');
    check(($spec['audio'] ?? true) === false, 'transport audio locked');
    check(preg_match('/^[0-9a-fA-F-]{36}$/', (string) ($spec['task_uuid'] ?? '')) === 1, 'transport receives durable task UUID');
    return [
        'ok' => true,
        'task_id' => (string) $spec['task_uuid'],
        'cost' => 0.22,
        'bytes' => $fakeMp4,
        'code' => 'ok',
        'submission_outcome' => 'acknowledged',
        'provider_acked' => true,
    ];
};

$sim = rateb_runware_owner_video_execute(
    $owner,
    ['request_id' => 'req-sim-1', 'dry_run' => false],
    $transport
);
check(($sim['ok'] ?? false) === true, 'injected transport execute succeeds');
check($transportCalls === 1, 'transport invoked once');
check(rateb_video_owner_free_proof_may_create('runware') === false, 'permit consumed exactly once');
check(rateb_runware_ledger_has_event(42, 'req-sim-1', 'attempt') === true, 'sim attempt ledger');
check(rateb_runware_ledger_has_event(42, 'req-sim-1', 'submission') === true, 'sim submission lifecycle ledger');
check(rateb_runware_ledger_has_event(42, 'req-sim-1', 'dispatch') === true, 'sim dispatch ledger after provider ack');
check(rateb_runware_ledger_has_event(42, 'req-sim-1', 'provider_response') === true, 'sim provider_response ledger');
check(rateb_runware_ledger_has_event(42, 'req-sim-1', 'settlement') === true, 'sim settlement ledger');
$simSnap = rateb_runware_ledger_request_submission_snapshot(42, 'req-sim-1');
check(($simSnap['task_uuid'] ?? '') === (string) ($sim['task_id'] ?? ''), 'settled attempt keeps durable UUID');
check(rateb_video_playable_mp4((string) ($sim['path'] ?? '')), 'MP4 validated and persisted');

$replay = rateb_runware_owner_video_execute(
    $owner,
    ['request_id' => 'req-sim-1', 'dry_run' => false],
    $transport
);
check(($replay['code'] ?? '') === 'retry_blocked', 'duplicate request_id cannot dispatch twice');
check(($replay['detail']['resubmit'] ?? true) === false, 'replay explicitly denies resubmit');
check($transportCalls === 1, 'replay does not invoke transport');
check((string) ($replay['task_id'] ?? $replay['detail']['task_uuid'] ?? '') === (string) ($simSnap['task_uuid'] ?? ''), 'replay returns same durable UUID');

// ---------------------------------------------------------------------------
// Legacy wrapper cannot bypass ledger / cannot spend independently
// ---------------------------------------------------------------------------
$legacySrc = (string) file_get_contents(dirname(__DIR__) . '/app/video/owner-free-proof.php');
$legacyFnPos = strpos($legacySrc, 'function rateb_video_owner_paid_proof_execute_runware');
$legacySlice = $legacyFnPos === false ? '' : substr($legacySrc, $legacyFnPos, 1200);
check($legacyFnPos !== false, 'legacy function still exists as wrapper');
check(str_contains($legacySlice, 'rateb_runware_owner_video_execute'), 'legacy delegates to owner adapter');
check(!str_contains($legacySlice, 'generateFromImage'), 'legacy wrapper has no generateFromImage');
check(!str_contains($legacySlice, 'new RunwareVideoProvider'), 'legacy wrapper has no RunwareVideoProvider');
check(!str_contains($legacySlice, 'curl_'), 'legacy execute region has no curl_');

rateb_video_owner_paid_proof_issue('runware', $owner, 300);
$legacyOut = rateb_video_owner_paid_proof_execute_runware($owner, 'legacy-call');
check(($legacyOut['code'] ?? '') === 'live_dispatch_disabled', 'legacy wrapper cannot spend while disarmed');
$legacyReq = (string) ($legacyOut['request_id'] ?? '');
check($legacyReq !== '' && rateb_runware_ledger_has_event(42, $legacyReq, 'attempt') === true, 'legacy path writes ledger attempt (no bypass)');
check(rateb_video_owner_free_proof_may_create('runware') === true, 'legacy disarmed path does not consume permit');

// ---------------------------------------------------------------------------
// Failure / timeout ledger with known and unknown cost
// ---------------------------------------------------------------------------
$failTransport = static function (array $spec): array {
    return ['ok' => false, 'code' => 'timeout', 'task_id' => 't-timeout', 'cost' => 0.11];
};
$fail = rateb_runware_owner_video_execute(
    $owner,
    ['request_id' => 'req-timeout', 'dry_run' => false],
    $failTransport
);
check(($fail['code'] ?? '') === 'timeout', 'timeout failure returned');
check(rateb_runware_ledger_has_event(42, 'req-timeout', 'settlement') === true, 'timeout settlement preserved');
$rows = rateb_runware_ledger_find_by_request_id(42, 'req-timeout');
$settleRow = null;
foreach ($rows as $row) {
    if (($row['event'] ?? '') === 'settlement') {
        $settleRow = $row;
    }
}
check(is_array($settleRow) && abs((float) ($settleRow['actual_usd'] ?? 0) - 0.11) < 1e-9, 'timeout records best-known cost');
check(rateb_video_owner_free_proof_may_create('runware') === false, 'failed dispatch still consumed permit once');

rateb_video_owner_paid_proof_issue('runware', $owner, 300);
$unkTransport = static function (array $spec): array {
    return ['ok' => false, 'code' => 'timeout', 'task_id' => 't-unk', 'cost' => null];
};
$unk = rateb_runware_owner_video_execute(
    $owner,
    ['request_id' => 'req-unk-cost', 'dry_run' => false],
    $unkTransport
);
check(($unk['code'] ?? '') === 'timeout', 'unknown-cost timeout returned');
$unkRows = rateb_runware_ledger_find_by_request_id(42, 'req-unk-cost');
$unkSettle = null;
foreach ($unkRows as $row) {
    if (($row['event'] ?? '') === 'settlement') {
        $unkSettle = $row;
    }
}
check(is_array($unkSettle) && ($unkSettle['status'] ?? '') === 'failed_unknown_cost', 'explicit unknown-cost settlement status');

// Duplicate settlement guard
$dup = rateb_runware_ledger_record_settlement(42, 'req-unk-cost', ['actual_usd' => 0.01]);
check(($dup['code'] ?? '') === 'duplicate_settlement', 'duplicate settlement rejected');

// ---------------------------------------------------------------------------
// Admin source uses adapter; customer/voice isolation
// ---------------------------------------------------------------------------
$adminSrc = (string) file_get_contents(dirname(__DIR__) . '/admin/production-capacity.php');
check(str_contains($adminSrc, 'rateb_runware_owner_video_execute'), 'admin calls owner adapter');
check(!preg_match('/rateb_video_owner_paid_proof_execute_runware\s*\(/', $adminSrc), 'admin no longer calls legacy execute');

$root = dirname(__DIR__);
foreach ([
    $root . '/app/ai/image.php',
    $root . '/app/ai/image-providers.php',
    $root . '/app/ai/generate.php',
    $root . '/app/ai/video.php',
    $root . '/app/video/engine.php',
    $root . '/app/video/queue.php',
] as $cf) {
    if (!is_file($cf)) {
        continue;
    }
    $src = (string) file_get_contents($cf);
    check(
        !str_contains($src, 'rateb_runware_owner_video_execute')
        && !str_contains($src, 'rateb_video_owner_paid_proof_execute_runware')
        && !str_contains($src, 'owner-video-adapter.php'),
        'customer route cannot invoke owner execution: ' . basename($cf)
    );
}

foreach ([
    'voice.php', 'easyvoice.php', 'hamsa.php', 'sawtak.php', 'namaa.php',
    'voice-catalog.php', 'voice-env.php', 'voice-preview.php', 'voices.php',
] as $vf) {
    $path = $root . '/app/ai/' . $vf;
    if (!is_file($path)) {
        continue;
    }
    $src = (string) file_get_contents($path);
    check(
        !str_contains($src, 'rateb_runware_owner_video_')
        && !str_contains($src, 'owner-video-adapter.php'),
        'voice untouched: ' . $vf
    );
}

$adapterSrc = (string) file_get_contents($root . '/app/ai/runware/owner-video-adapter.php');
// Sealed transport contains provider calls by design; execute must not arm by default.
check(str_contains($adapterSrc, 'function rateb_runware_owner_video_sealed_transport'), 'sealed transport implemented');
check(str_contains($adapterSrc, 'live_dispatch_disabled'), 'live_dispatch_disabled gate present');
check(rateb_runware_owner_video_live_dispatch_armed() === false, 'tests never arm live dispatch');
check(getenv('RATEB_RUNWARE_OWNER_LIVE_DISPATCH') === false || getenv('RATEB_RUNWARE_OWNER_LIVE_DISPATCH') === '', 'live arm env unset');

// No real HTTP from test process: ensure we never set LIVE_DISPATCH and probe was injected
check($probeCalls > 0, 'tests used injectable probe (not asserting live HTTP)');
check(rateb_video_create_success_proven('runware') === false, 'no customer create_success_proven');

rateb_runware_owner_video_set_balance_probe(null);
rateb_runware_owner_video_set_pricing_policy(null);

echo "\n{$passed} passed, {$failures} failed\n";
echo $failures === 0 ? "ALL_PASS\n" : "ALL_FAIL\n";
exit($failures === 0 ? 0 : 1);
