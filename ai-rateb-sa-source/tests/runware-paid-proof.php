<?php
declare(strict_types=1);

$testMediaRoot = sys_get_temp_dir() . '/rateb-runware-paid-' . bin2hex(random_bytes(5));
mkdir($testMediaRoot, 0700, true);
define('MEDIA_ROOT', $testMediaRoot);

require_once __DIR__ . '/../app/video/provider.php';
require_once __DIR__ . '/../app/video/free-quota.php';
require_once __DIR__ . '/../app/video/free-adapters.php';
require_once __DIR__ . '/../app/video/owner-free-proof.php';
require_once __DIR__ . '/../app/video/commercial-use-verification.php';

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
function check(bool $ok, string $name): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    if (!$ok) {
        $failures++;
    }
}

foreach ([
    'RUNWARE_API_KEY', 'RATEB_RUNWARE_PAID_APPROVED', 'RATEB_RUNWARE_FREE_ENTITLEMENT',
    'RATEB_RUNWARE_VIDEO_MODEL', 'RATEB_VIDEO_PAID_APPROVED',
] as $env) {
    putenv($env);
    unset($_ENV[$env], $_SERVER[$env]);
}
putenv('RATEB_RUNWARE_PAID_APPROVED=0');
putenv('RATEB_RUNWARE_FREE_ENTITLEMENT=0');
putenv('RATEB_RUNWARE_VIDEO_MODEL=pixverse:1@7');
putenv('RUNWARE_API_KEY=runware-test-key-not-real');

// --- Cost policy ---
check(rateb_video_runware_free_path_rejects_billable(0.265) === true, 'free Runware rejects billable cost');
check(rateb_video_runware_free_path_rejects_billable(0) === false, 'free Runware allows zero cost');
check(rateb_video_runware_free_path_rejects_billable(null) === false, 'free Runware allows missing zero-ish cost for free path');

$missing = rateb_video_runware_evaluate_reported_cost(null);
check($missing['ok'] === false && ($missing['code'] ?? '') === 'missing_cost', 'paid path rejects missing cost');
$high = rateb_video_runware_evaluate_reported_cost(0.51);
check($high['ok'] === false && ($high['code'] ?? '') === 'cost_ceiling', 'paid path rejects cost above $0.50');
$okCost = rateb_video_runware_evaluate_reported_cost(0.265);
check($okCost['ok'] === true && abs((float) ($okCost['cost'] ?? 0) - 0.265) < 0.0001, 'paid path accepts cost ≤ $0.50');

// --- Dispatch gate: paid flag alone is never enough ---
check(rateb_video_runware_paid_dispatch_allowed() === false, 'dispatch blocked without paid approval');
putenv('RATEB_RUNWARE_PAID_APPROVED=1');
check(rateb_video_runware_paid_dispatch_allowed() === false, 'paid approval without owner permit rejects dispatch');
check(rateb_video_owner_runware_paid_inflight() === false, 'inflight false by default');

$rw = new RunwareVideoProvider();
$blocked = false;
try {
    $rw->generateFromImage(
        'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
        'test',
        10,
        '16:9'
    );
} catch (RuntimeException $e) {
    $blocked = in_array($e->getMessage(), ['owner_paid_proof_only', 'rejected_credit'], true);
}
check($blocked, 'paid approval without owner permit rejects before provider POST');

// --- Zhipu path unchanged ---
check(rateb_video_owner_free_proof_allowed_providers() === ['zhipu'], 'Zhipu remains sole free-proof provider');
check(rateb_video_owner_free_proof_zero_cost_gate('zhipu')['ok'] === false, 'Zhipu zero-cost gate still fail-closed');
check(rateb_video_owner_free_proof_zero_cost_gate('runware')['code'] === 'provider_not_allowed', 'Runware not on Zhipu zero-cost gate');

// --- Commercial-use fixture ---
$actor = ['type' => 'owner', 'user_id' => 9, 'email' => 'owner@example.test', 'name' => 'Owner'];
$commercialOk = false;
try {
    rateb_video_commercial_use_verify(
        'runware',
        'https://runware.ai/terms',
        'RATEB lab paid proof account',
        gmdate('Y-m-d', time() + 30 * 86400),
        $actor
    );
    $commercialOk = rateb_video_commercial_use_verified('runware');
} catch (Throwable) {
    $commercialOk = false;
}
check($commercialOk, 'commercial-use record can be stored for runware');

// --- Permit issue / consume / replay (no HTTP) ---
$staticBlocked = rateb_video_owner_paid_proof_static_gates_runware();
check(!empty($staticBlocked['ok']), 'static gates pass with paid+commercial+model');
$issued = rateb_video_owner_paid_proof_issue('runware', $actor, 300);
check(!empty($issued['ok']), 'paid permit can be issued for runware when commercial+paid+model ok');
check(rateb_video_owner_free_proof_may_create('runware') === true, 'active runware paid permit present');

$consumed = rateb_video_owner_free_proof_consume('runware', 'pending');
check($consumed === true, 'first permit consume succeeds');
$replay = rateb_video_owner_free_proof_consume('runware', 'pending');
check($replay === false, 'permit replay rejects');
check(rateb_video_owner_free_proof_may_create('runware') === false, 'consumed permit no longer active');

// Re-issue for finalize tests
rateb_video_owner_paid_proof_issue('runware', $actor, 300);

// --- Finalize: missing cost / ceiling / invalid mp4 never create success evidence ---
$beforeEvidence = rateb_video_render_evidence();
$failMissing = rateb_video_owner_paid_proof_finalize_runware_lab('task-missing', null, str_repeat('x', 2048));
check(($failMissing['ok'] ?? true) === false && ($failMissing['code'] ?? '') === 'missing_cost', 'missing cost never creates success evidence');

$fakeMp4 = "\0\0\0\x18ftypisom" . str_repeat('x', 2048);
$failHigh = rateb_video_owner_paid_proof_finalize_runware_lab('task-high', 0.75, $fakeMp4);
check(($failHigh['ok'] ?? true) === false && ($failHigh['code'] ?? '') === 'cost_ceiling', 'cost above $0.50 never creates success evidence');

$failBad = rateb_video_owner_paid_proof_finalize_runware_lab('task-bad', 0.20, 'not-an-mp4');
check(($failBad['ok'] ?? true) === false && ($failBad['code'] ?? '') === 'invalid_mp4', 'invalid MP4 never creates success evidence');

$midEvidence = rateb_video_render_evidence();
check(
    ($midEvidence['runware']['create_verified'] ?? true) === false
    && ($beforeEvidence['runware']['create_verified'] ?? false) === false,
    'failed finalize does not promote runware create_verified'
);

// --- Success lab evidence does NOT promote customer create_verified ---
$okFinal = rateb_video_owner_paid_proof_finalize_runware_lab('task-ok-lab', 0.265, $fakeMp4);
check(($okFinal['ok'] ?? false) === true, 'valid lab finalize succeeds');
check(is_file((string) ($okFinal['path'] ?? '')), 'lab MP4 persisted under MEDIA_ROOT');
check(rateb_video_playable_mp4((string) ($okFinal['path'] ?? '')), 'persisted path passes playable-MP4 validator');

$afterEvidence = rateb_video_render_evidence();
check(($afterEvidence['runware']['create_verified'] ?? true) === false, 'lab success does not set create_verified via unified evaluator');
check(rateb_video_create_success_proven('runware') === false, 'owner lab proof cannot enable create_success_proven');

$auditPath = rateb_video_free_audit_path();
$auditBlob = is_readable($auditPath) ? (string) file_get_contents($auditPath) : '';
check(str_contains($auditBlob, 'owner_paid_proof_lab_accepted'), 'lab success writes owner_paid_proof_lab_accepted');
$labWroteFreeAccepted = false;
foreach (preg_split("/\n/", $auditBlob) ?: [] as $line) {
    $row = json_decode((string) $line, true);
    if (is_array($row)
        && ($row['event'] ?? '') === 'owner_free_proof_accepted'
        && ($row['provider'] ?? '') === 'runware') {
        $labWroteFreeAccepted = true;
        break;
    }
}
check($labWroteFreeAccepted === false, 'lab success does not write owner_free_proof_accepted for runware');

// Ensure a forged owner_free_proof_accepted WOULD promote — proving why we must not write it.
rateb_video_free_audit_write([
    'event' => 'owner_free_proof_accepted',
    'provider' => 'agnes',
    'task_id' => 'agnes-demo',
    'mp4_validated' => true,
    'ts' => gmdate('c'),
]);
$agnesEv = rateb_video_render_evidence();
check(($agnesEv['agnes']['create_verified'] ?? false) === true, 'owner_free_proof_accepted still promotes other providers unchanged');

// Customer dispatch policy still requires create_verified — runware stays false.
$policy = rateb_video_eligibility_policy(true, true, true, rateb_video_create_success_proven('runware'));
check(($policy['customer_dispatch_ready'] ?? true) === false, 'owner proof cannot accidentally enable customer dispatch');

// Inflight enables dispatch flag only while set.
$GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT'] = true;
check(rateb_video_runware_paid_dispatch_allowed() === true, 'paid+inflight allows dispatch flag');
unset($GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT']);
check(rateb_video_runware_paid_dispatch_allowed() === false, 'clearing inflight revokes dispatch flag');

// Balance floor constant wired (no live probe).
check(RATEB_RUNWARE_PAID_MIN_BALANCE_USD === 5.0, 'balance floor is $5');
check(RATEB_RUNWARE_PAID_MAX_COST_USD === 0.50, 'local post-response acceptance ceiling is $0.50');
$pricingSrc = (string) file_get_contents(__DIR__ . '/../app/video/free-adapters.php');
check(str_contains($pricingSrc, 'NOT a provider-enforced'), 'ceiling comment denies provider guarantee');
$adapterSrc = (string) file_get_contents(__DIR__ . '/../app/ai/runware/owner-video-adapter.php');
check(str_contains($adapterSrc, 'estimate only') || str_contains($adapterSrc, 'policy *estimate*') || str_contains($adapterSrc, 'Estimate'), 'estimate labeled as estimate');
check(str_contains($adapterSrc, 'provider_presubmit_cap'), 'pricing policy exposes no provider presubmit cap');
$adminSrc = (string) file_get_contents(__DIR__ . '/../admin/production-capacity.php');
check(!str_contains($adminSrc, 'guaranteed maximum'), 'admin UI does not claim guaranteed maximum charge');
check(str_contains($adminSrc, 'not a provider') || str_contains($adminSrc, 'not a provider-enforced'), 'admin UI states ceiling is not provider guarantee');
check(rateb_video_runware_balance_meets_floor(4.99) === false, 'balance below $5 rejects before dispatch');
check(rateb_video_runware_balance_meets_floor(5.0) === true, 'balance at $5 meets floor');

// Commercial revoke → finalize fails closed.
rateb_video_commercial_use_revoke('runware', $actor);
$noCommercial = rateb_video_owner_paid_proof_finalize_runware_lab('task-nocomm', 0.20, $fakeMp4);
check(($noCommercial['ok'] ?? true) === false && ($noCommercial['code'] ?? '') === 'commercial_use_unverified', 'missing commercial verification blocks success evidence');

echo $failures === 0 ? "RESULT=PASS\n" : "RESULT=FAIL\n";
exit($failures === 0 ? 0 : 1);
