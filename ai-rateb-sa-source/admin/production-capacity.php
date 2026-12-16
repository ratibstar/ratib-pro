<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__) . '/app/video/provider.php';
require_once dirname(__DIR__) . '/app/video/free-adapters.php';
require_once dirname(__DIR__) . '/app/video/production-capacity.php';
require_once dirname(__DIR__) . '/app/video/owner-free-proof.php';
require_once dirname(__DIR__) . '/app/ai/runware/owner-video-adapter.php';
require_once dirname(__DIR__) . '/app/ai/runware/recovery.php';
require_once dirname(__DIR__) . '/app/ai/runware/reconcile.php';
require_once __DIR__ . '/video-provider-readiness.php';

admin_require_permission('operations.view');

$proofNotice = '';
$proofDetail = '';
$runwareProofNotice = '';
$runwareProofDetail = '';
$runwareRecoveryNotice = '';
$runwareRecoveryDetail = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['zhipu_owner_free_proof'])) {
    verify_csrf();
    if (!admin_actor_is_owner($adminActor)) {
        $proofNotice = 'owner_only';
    } else {
        $action = (string) ($_POST['zhipu_owner_free_proof'] ?? '');
        if ($action === 'issue_permit') {
            $issued = rateb_video_owner_free_proof_issue('zhipu', $adminActor, 900);
            if (!empty($issued['ok'])) {
                $proofNotice = 'permit_issued';
                $proofDetail = (string) ($issued['expires_at'] ?? '');
                admin_audit($pdo, $adminActor, 'zhipu_owner_free_proof_issue', 'video_provider', 0, 'owner', 'expires=' . $proofDetail);
            } else {
                $proofNotice = (string) ($issued['code'] ?? 'issue_failed');
                $proofDetail = (string) ($issued['detail'] ?? '');
            }
        } elseif ($action === 'run_create_proof') {
            // Explicit owner POST only — never automatic. Requires confirm checkbox + active permit.
            if (empty($_POST['confirm_zero_cost_create'])) {
                $proofNotice = 'confirm_required';
            } else {
                $ran = rateb_video_owner_free_proof_execute_zhipu($adminActor, '');
                if (!empty($ran['ok'])) {
                    $proofNotice = 'proof_recorded';
                    $proofDetail = (string) ($ran['task_id'] ?? '');
                    admin_audit($pdo, $adminActor, 'zhipu_owner_free_proof_run', 'video_provider', 0, 'owner', 'task=' . $proofDetail . ';entitlement=unchanged');
                } else {
                    $proofNotice = (string) ($ran['code'] ?? 'run_failed');
                    $proofDetail = (string) ($ran['detail'] ?? '');
                }
            }
        } else {
            $proofNotice = 'invalid';
        }
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['runware_owner_paid_proof'])) {
    verify_csrf();
    if (!admin_actor_is_owner($adminActor)) {
        $runwareProofNotice = 'owner_only';
    } else {
        $action = (string) ($_POST['runware_owner_paid_proof'] ?? '');
        if ($action === 'issue_permit') {
            $issued = rateb_video_owner_paid_proof_issue('runware', $adminActor, 900);
            if (!empty($issued['ok'])) {
                $runwareProofNotice = 'permit_issued';
                $runwareProofDetail = (string) ($issued['expires_at'] ?? '');
                admin_audit($pdo, $adminActor, 'runware_owner_paid_proof_issue', 'video_provider', 0, 'owner', 'expires=' . $runwareProofDetail);
            } else {
                $runwareProofNotice = (string) ($issued['code'] ?? 'issue_failed');
                $runwareProofDetail = (string) ($issued['detail'] ?? '');
                if ($runwareProofNotice === 'unresolved_runware_attempt' && (string) ($issued['message_ar'] ?? '') !== '') {
                    $runwareProofDetail = (string) $issued['message_ar']
                        . ($runwareProofDetail !== '' ? ' — ' . $runwareProofDetail : '');
                }
            }
        } elseif ($action === 'run_paid_proof') {
            if (empty($_POST['confirm_runware_paid_create'])) {
                $runwareProofNotice = 'confirm_required';
            } else {
                // Sole owner Runware spend entry: adapter only (never legacy HTTP).
                // Reuse open attempt request_id so repeated clicks cannot create a second task.
                require_once dirname(__DIR__) . '/app/ai/runware/ledger.php';
                $openAttempt = rateb_runware_owner_lab_open_attempt_summary();
                $runRequestId = trim((string) ($_POST['runware_request_id'] ?? ''));
                if ($runRequestId === '' && !empty($openAttempt['open']) && (string) ($openAttempt['request_id'] ?? '') !== '') {
                    $runRequestId = (string) $openAttempt['request_id'];
                }
                if ($runRequestId === '') {
                    $runRequestId = 'admin_' . bin2hex(random_bytes(8));
                }
                $ran = rateb_runware_owner_video_execute($adminActor, [
                    'dry_run' => false,
                    'prompt' => '',
                    'request_id' => $runRequestId,
                ], null);
                if (!empty($ran['ok'])) {
                    $runwareProofNotice = 'lab_proof_recorded';
                    $runwareProofDetail = 'task=' . (string) ($ran['task_id'] ?? '')
                        . ';cost=' . (string) ($ran['cost'] ?? '')
                        . ';path=' . (string) ($ran['path'] ?? '')
                        . ';request_id=' . (string) ($ran['request_id'] ?? '')
                        . ';customer_dispatch=false';
                    admin_audit($pdo, $adminActor, 'runware_owner_paid_proof_run', 'video_provider', 0, 'owner', $runwareProofDetail);
                } else {
                    $runwareProofNotice = (string) ($ran['code'] ?? 'run_failed');
                    $detail = $ran['detail'] ?? '';
                    if (is_array($detail) && (string) ($detail['message_ar'] ?? '') !== '') {
                        $runwareProofDetail = (string) $detail['message_ar']
                            . ';request_id=' . (string) ($ran['request_id'] ?? '')
                            . ';task_uuid=' . (string) ($detail['task_uuid'] ?? ($ran['task_id'] ?? ''))
                            . ';submission_state=' . (string) ($detail['submission_state'] ?? '');
                    } else {
                        $runwareProofDetail = is_array($detail)
                            ? (string) json_encode($detail, JSON_UNESCAPED_SLASHES)
                            : (string) $detail;
                    }
                }
            }
        } else {
            $runwareProofNotice = 'invalid';
        }
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['runware_owner_recovery'])) {
    verify_csrf();
    if (!admin_actor_is_owner($adminActor)) {
        $runwareRecoveryNotice = 'owner_only';
    } else {
        $action = (string) ($_POST['runware_owner_recovery'] ?? '');
        $reqId = trim((string) ($_POST['runware_request_id'] ?? ''));
        if ($action === 'recover_task') {
            // Phase 4: transport stays disarmed (null) — records intent, no provider HTTP.
            $rec = rateb_runware_recovery_run($adminActor, $reqId, null);
            $runwareRecoveryNotice = (string) ($rec['code'] ?? (!empty($rec['ok']) ? 'recovery_ok' : 'recovery_failed'));
            $runwareRecoveryDetail = (string) ($rec['message_ar'] ?? '')
                . ';request_id=' . (string) ($rec['request_id'] ?? $reqId)
                . ';task_uuid=' . (string) ($rec['task_uuid'] ?? '')
                . ';class=' . (string) ($rec['recovery_class'] ?? '')
                . ';auto_settled=0';
            admin_audit($pdo, $adminActor, 'runware_owner_recovery', 'video_provider', 0, 'owner', $runwareRecoveryDetail);
        } elseif ($action === 'reconcile_usage') {
            $rec = rateb_runware_reconcile_run($adminActor, [
                'start' => (string) ($_POST['reconcile_start'] ?? ''),
                'end' => (string) ($_POST['reconcile_end'] ?? ''),
                'model' => (string) ($_POST['reconcile_model'] ?? 'pixverse:1@7'),
            ], null);
            $runwareRecoveryNotice = (string) ($rec['code'] ?? (!empty($rec['ok']) ? 'reconcile_ok' : 'reconcile_failed'));
            $runwareRecoveryDetail = (string) ($rec['message_ar'] ?? '')
                . ';window=' . (string) ($rec['query_start'] ?? '') . '..' . (string) ($rec['query_end'] ?? '')
                . ';api_key_id=' . (string) ($rec['api_key_id'] ?? '')
                . ';released=0'
                . ';unmatched=' . (string) count($rec['unmatched_usage'] ?? []);
            admin_audit($pdo, $adminActor, 'runware_owner_reconcile', 'video_provider', 0, 'owner', $runwareRecoveryDetail);
        } elseif ($action === 'manual_resolve') {
            $rec = rateb_runware_owner_lab_manual_resolve($adminActor, $reqId, [
                'evidence_type' => (string) ($_POST['evidence_type'] ?? ''),
                'reason' => (string) ($_POST['resolve_reason'] ?? ''),
                'actual_usd' => $_POST['actual_usd'] ?? null,
            ]);
            $runwareRecoveryNotice = (string) ($rec['code'] ?? (!empty($rec['ok']) ? 'resolved' : 'resolve_failed'));
            $runwareRecoveryDetail = (string) ($rec['message_ar'] ?? '')
                . ';request_id=' . (string) ($rec['request_id'] ?? $reqId)
                . ';settlement=' . (string) ($rec['settlement_status'] ?? '');
            admin_audit($pdo, $adminActor, 'runware_owner_manual_resolve', 'video_provider', 0, 'owner', $runwareRecoveryDetail);
        } else {
            $runwareRecoveryNotice = 'invalid';
        }
    }
}

$dash = rateb_production_capacity_dashboard();
$adminReadiness = rateb_admin_video_readiness_evaluate(
    $pdo,
    is_array($dash['video']['snapshot']['providers'] ?? null) ? $dash['video']['snapshot']['providers'] : [],
    (float) ($dash['funding']['funded_usd_estimate'] ?? 0)
);
$zhipuPermit = rateb_video_owner_free_proof_active('zhipu');
$zhipuGate = rateb_video_owner_free_proof_zero_cost_gate('zhipu');
$runwarePermit = rateb_video_owner_free_proof_active('runware');
// Static gates only on page render — never probe Runware balance on GET.
$runwarePreflight = rateb_video_owner_paid_proof_static_gates_runware();
require_once dirname(__DIR__) . '/app/ai/runware/ledger.php';
require_once dirname(__DIR__) . '/app/ai/runware/recovery.php';
require_once dirname(__DIR__) . '/app/ai/runware/reconcile.php';
$runwarePermitFreeze = rateb_runware_owner_lab_permit_freeze_status();
$runwareOpenAttempt = rateb_runware_owner_lab_open_attempt_summary();
$runwareRecoveryDash = rateb_runware_owner_lab_recovery_dashboard();
admin_start(admin_t('Production capacity', 'سعة الإنتاج'));
admin_operations_nav_toolbar($adminActor, admin_actor_is_owner($adminActor) ? [[
    'href' => '/admin/video-commercial-use.php',
    'label' => admin_t('Commercial-use verification', 'توثيق الاستخدام التجاري'),
    'class' => 'quiet',
]] : []);

$ready = (int) ($adminReadiness['ready_count'] ?? 0);
$funded = (float) ($dash['funding']['funded_usd_estimate'] ?? 0);
$need = (float) ($dash['funding']['additional_funding_required_usd'] ?? 0);
$commercial = $ready >= 3;

echo '<section class="stats">';
foreach ([
    [admin_t('Video ready', 'فيديو جاهز'), $ready],
    [admin_t('Voice paths', 'مسارات الصوت'), (int) ($dash['voice_paths_active'] ?? 0)],
    [admin_t('Funded USD', 'رصيد ممول'), number_format($funded, 2)],
    [admin_t('Funding needed', 'تمويل مطلوب'), number_format($need, 2)],
] as [$label, $value]) {
    echo '<article class="stat"><b>' . admin_h((string) $value) . '</b><span>' . admin_h($label) . '</span></article>';
}
echo '</section>';

echo '<p class="note"><span class="pill ' . ($commercial ? 'ok' : 'bad') . '">'
    . admin_h($commercial ? admin_t('Commercially ready', 'جاهز تجارياً') : admin_t('Not commercially ready', 'غير جاهز تجارياً'))
    . '</span> '
    . admin_h(admin_t(
        'Configured / auth / entitlement are not create proof. Production ready requires recorded create success. Automatic purchases are disabled.',
        'الإعداد أو المصادقة أو الصلاحية ليست إثبات إنشاء. الجاهزية الإنتاجية تتطلب إنشاءً مسجلاً ناجحاً. الشراء التلقائي معطّل.'
    ))
    . '</p>';

admin_panel_open(admin_t('Video providers', 'مزوّدو الفيديو'));
admin_table_open();
echo '<tr>'
    . '<th>' . admin_h(admin_t('Provider', 'المزوّد')) . '</th>'
    . '<th>' . admin_h(admin_t('Role', 'الدور')) . '</th>'
    . '<th>' . admin_h(admin_t('Configured', 'مُعد')) . '</th>'
    . '<th>' . admin_h(admin_t('Authenticated', 'مصادق')) . '</th>'
    . '<th>' . admin_h(admin_t('Free quota verified', 'حصة مجانية موثّقة')) . '</th>'
    . '<th>' . admin_h(admin_t('Create verified', 'إنشاء موثّق')) . '</th>'
    . '<th>' . admin_h(admin_t('Production ready', 'جاهز للإنتاج')) . '</th>'
    . '<th>' . admin_h(admin_t('Commercial use', 'الاستخدام التجاري')) . '</th>'
    . '<th>' . admin_h(admin_t('Evidence ready', 'جاهزية الدليل')) . '</th>'
    . '<th>' . admin_h(admin_t('Create blocked', 'إنشاء محظور')) . '</th>'
    . '<th>' . admin_h(admin_t('Quota', 'الحصة')) . '</th>'
    . '<th>' . admin_h(admin_t('Readiness reason', 'سبب عدم الجاهزية')) . '</th>'
    . '<th>' . admin_h(admin_t('Provider notes', 'ملاحظات المزوّد')) . '</th>'
    . '</tr>';
$roles = ['zhipu' => 'primary_candidate', 'agnes' => 'primary', 'magic_hour' => 'free_backup', 'fal' => 'paid_backup', 'runware' => 'paid_backup', 'replicate' => 'backup'];
$pill = static function (bool $ok): string {
    return '<span class="pill ' . ($ok ? 'ok' : 'warn') . '">' . admin_h($ok ? 'yes' : 'no') . '</span>';
};
foreach (($adminReadiness['rows'] ?? []) as $row) {
    $name = (string) ($row['provider'] ?? '');
    echo '<tr><td>' . admin_h($name) . '</td><td>' . admin_h($roles[$name] ?? '') . '</td>';
    echo '<td>' . $pill(!empty($row['configured'])) . '</td>';
    echo '<td>' . $pill(!empty($row['authenticated'])) . '</td>';
    echo '<td>' . $pill(!empty($row['free_quota_verified'])) . '</td>';
    echo '<td>' . $pill(!empty($row['create_verified'])) . '</td>';
    echo '<td>' . $pill(!empty($row['production_ready']) || !empty($row['dispatch_ready'])) . '</td>';
    echo '<td>' . $pill(!empty($row['admin_commercial_verified'])) . '</td>';
    echo '<td>' . $pill(!empty($row['admin_ready'])) . '</td>';
    echo '<td>' . admin_h(!empty($row['create_blocked']) ? 'yes' : 'no') . '</td>';
    echo '<td>' . admin_h((string) ($row['quota_status'] ?? '')) . '</td>';
    echo '<td>' . admin_h((string) ($row['admin_readiness_reason'] ?? '')) . '</td>';
    echo '<td>' . admin_h((string) ($row['notes'] ?? '')) . '</td></tr>';
}
admin_table_close();
admin_panel_close();

admin_panel_open(admin_t('Zhipu owner $0 create-proof (one-shot)', 'إثبات إنشاء Zhipu بـ $0 (مرة واحدة للمالك)'));
echo '<p class="note">' . admin_h(admin_t(
    'Owner one-shot path only. Create POST is blocked unless account-level exact $0 can be guaranteed (model name/docs are not enough). Success requires polled SUCCESS + validated MP4. Does not set entitlement, customer access, or production-ready. Never automatic.',
    'مسار المالك لمرة واحدة فقط. إنشاء POST محظور ما لم تُضمن تكلفة $0 على مستوى الحساب (اسم النموذج/التوثيق لا يكفيان). النجاح يتطلب SUCCESS مع MP4 موثّق. لا يفعّل الصلاحية أو وصول العملاء أو الجاهزية. غير تلقائي.'
)) . '</p>';
if ($proofNotice !== '') {
    $okNotice = in_array($proofNotice, ['permit_issued', 'proof_recorded'], true);
    echo '<p class="flash ' . ($okNotice ? 'ok' : 'bad') . '">' . admin_h($proofNotice . ($proofDetail !== '' ? ' — ' . $proofDetail : '')) . '</p>';
}
echo '<ul class="note">';
echo '<li>' . admin_h(admin_t('Zero-cost gate', 'بوابة التكلفة الصفرية') . ': ' . (!empty($zhipuGate['ok']) ? 'ok' : ('blocked:' . (string) ($zhipuGate['code'] ?? '')))) . '</li>';
echo '<li>' . admin_h(admin_t('Active permit', 'تصريح نشط') . ': ' . ($zhipuPermit ? ('yes until ' . (string) ($zhipuPermit['expires_at'] ?? '')) : 'no')) . '</li>';
echo '<li>' . admin_h(admin_t('Permanent entitlement', 'صلاحية دائمة') . ': unchanged by this panel') . '</li>';
echo '</ul>';
if (admin_actor_is_owner($adminActor)) {
    echo '<form method="post" class="stack" style="margin-bottom:12px">';
    echo '<input type="hidden" name="csrf_token" value="' . admin_h(csrf_token()) . '">';
    echo '<input type="hidden" name="zhipu_owner_free_proof" value="issue_permit">';
    echo '<button type="submit" class="btn">' . admin_h(admin_t('Issue one-shot permit (15 min, no create)', 'إصدار تصريح لمرة واحدة (١٥ د، بلا إنشاء)')) . '</button>';
    echo '</form>';
    echo '<form method="post" class="stack">';
    echo '<input type="hidden" name="csrf_token" value="' . admin_h(csrf_token()) . '">';
    echo '<input type="hidden" name="zhipu_owner_free_proof" value="run_create_proof">';
    echo '<label><input type="checkbox" name="confirm_zero_cost_create" value="1"> '
        . admin_h(admin_t('I confirm this is an owner-only cogvideox-flash $0 create-proof with no paid fallback.', 'أؤكد أن هذا إثبات إنشاء $0 للمالك فقط على cogvideox-flash دون مسار مدفوع.'))
        . '</label>';
    echo '<button type="submit" class="btn primary">' . admin_h(admin_t('Run one create-proof now', 'تشغيل إثبات إنشاء واحد الآن')) . '</button>';
    echo '</form>';
} else {
    echo '<p class="note">' . admin_h(admin_t('Owner only.', 'للمالك فقط.')) . '</p>';
}
admin_panel_close();

admin_panel_open(admin_t('Runware owner paid lab proof (one-shot)', 'إثبات Runware المدفوع للمالك (مرة واحدة)'));
echo '<p class="note">' . admin_h(admin_t(
    'Owner paid lab only (pixverse:1@7, 10s, 720p). Requires RATEB_RUNWARE_PAID_APPROVED, commercial-use verification, balance ≥ $5, and a one-shot permit. Billable generate requires paid flag AND inflight permit — free-chain cannot spend. RATEB policy estimate ≈ $0.265 (estimate only — not a guaranteed charge). Local post-response acceptance ceiling $0.50 (RATEB check after provider reports cost — not a provider-enforced maximum). No documented provider pre-submit hard cost cap. Success writes lab audit only (not owner_free_proof_accepted). Never automatic.',
    'مسار مختبر مدفوع للمالك فقط (pixverse:1@7، ١٠ث، 720p). يتطلب RATEB_RUNWARE_PAID_APPROVED وتوثيق الاستخدام التجاري ورصيداً ≥ $5 وتصريح مرة واحدة. التوليد المدفوع يتطلب العلم والتصريح معاً — السلسلة المجانية لا تصرف. تقدير سياسة راتب ≈ $0.265 (تقدير فقط وليس ضماناً). سقف قبول محلي بعد الاستجابة $0.50 (فحص راتب بعد إبلاغ المزود بالتكلفة — وليس حداً مفروضاً من المزود قبل الإرسال). لا يوجد سقف تكلفة صارم موثّق من المزود قبل الإرسال. النجاح يسجّل تدقيق المختبر فقط. غير تلقائي.'
)) . '</p>';
if ($runwareProofNotice !== '') {
    $okRw = in_array($runwareProofNotice, ['permit_issued', 'lab_proof_recorded'], true);
    if (in_array($runwareProofNotice, ['unresolved_runware_attempt', 'submission_unknown'], true)) {
        $flashRw = $runwareProofDetail !== ''
            ? $runwareProofDetail
            : ((string) ($runwarePermitFreeze['message_ar'] ?? '') !== ''
                ? (string) $runwarePermitFreeze['message_ar']
                : 'يوجد محاولة Runware سابقة غير محسومة مالياً. أوقف إصدار التصاريح حتى تتم تسوية المحاولة أو استرداد حالتها.');
    } else {
        $flashRw = $runwareProofNotice . ($runwareProofDetail !== '' ? ' — ' . $runwareProofDetail : '');
    }
    echo '<p class="flash ' . ($okRw ? 'ok' : 'bad') . '">' . admin_h($flashRw) . '</p>';
}
echo '<ul class="note">';
echo '<li>' . admin_h(admin_t('Paid preflight', 'فحص مدفوع مسبق') . ': ' . (!empty($runwarePreflight['ok']) ? 'ok' : ('blocked:' . (string) ($runwarePreflight['code'] ?? '')))) . '</li>';
echo '<li>' . admin_h(admin_t('Active paid permit', 'تصريح مدفوع نشط') . ': ' . ($runwarePermit ? ('yes until ' . (string) ($runwarePermit['expires_at'] ?? '')) : 'no')) . '</li>';
echo '<li>' . admin_h(admin_t('Customer dispatch', 'إرسال العملاء') . ': never enabled by this lab proof') . '</li>';
if (!empty($runwareOpenAttempt['open'])) {
    echo '<li>' . admin_h(admin_t('Attempt ID', 'معرّف المحاولة') . ': ' . (string) ($runwareOpenAttempt['request_id'] ?? '')) . '</li>';
    echo '<li>' . admin_h(admin_t('Task UUID', 'معرّف المهمة') . ': ' . ((string) ($runwareOpenAttempt['task_uuid'] ?? '') !== '' ? (string) $runwareOpenAttempt['task_uuid'] : '—')) . '</li>';
    echo '<li>' . admin_h(admin_t('Submission state', 'حالة الإرسال') . ': ' . ((string) ($runwareOpenAttempt['submission_state'] ?? '') !== '' ? (string) $runwareOpenAttempt['submission_state'] : (string) ($runwarePermitFreeze['submission_state'] ?? 'unresolved'))) . '</li>';
    echo '<li class="flash bad">' . admin_h(admin_t('Unresolved', 'غير محسوم') . ': yes — ' . (string) ($runwareOpenAttempt['message_ar'] ?? '')) . '</li>';
} else {
    echo '<li>' . admin_h(admin_t('Open attempt', 'محاولة مفتوحة') . ': none') . '</li>';
}
if (!empty($runwarePermitFreeze['frozen'])) {
    echo '<li class="flash bad">' . admin_h(admin_t('Permit freeze', 'تجميد التصاريح') . ': '
        . (string) ($runwarePermitFreeze['message_ar'] ?? '')
        . ' [' . (string) ($runwarePermitFreeze['reason'] ?? $runwarePermitFreeze['code'] ?? '') . ']'
        . ((string) ($runwarePermitFreeze['detail'] ?? '') !== '' ? ' — ' . (string) $runwarePermitFreeze['detail'] : '')) . '</li>';
} else {
    echo '<li>' . admin_h(admin_t('Permit freeze', 'تجميد التصاريح') . ': clear') . '</li>';
}
echo '</ul>';
if (admin_actor_is_owner($adminActor)) {
    echo '<form method="post" class="stack" style="margin-bottom:12px">';
    echo '<input type="hidden" name="csrf_token" value="' . admin_h(csrf_token()) . '">';
    echo '<input type="hidden" name="runware_owner_paid_proof" value="issue_permit">';
    if (!empty($runwarePermitFreeze['frozen'])) {
        echo '<button type="submit" class="btn" disabled title="' . admin_h((string) ($runwarePermitFreeze['message_ar'] ?? '')) . '">'
            . admin_h(admin_t('Issue one-shot paid permit (15 min, no create)', 'إصدار تصريح مدفوع لمرة واحدة (١٥ د، بلا إنشاء)'))
            . '</button>';
        echo '<p class="note flash bad">' . admin_h((string) ($runwarePermitFreeze['message_ar'] ?? '')) . '</p>';
    } else {
        echo '<button type="submit" class="btn">' . admin_h(admin_t('Issue one-shot paid permit (15 min, no create)', 'إصدار تصريح مدفوع لمرة واحدة (١٥ د، بلا إنشاء)')) . '</button>';
    }
    echo '</form>';
    echo '<form method="post" class="stack">';
    echo '<input type="hidden" name="csrf_token" value="' . admin_h(csrf_token()) . '">';
    echo '<input type="hidden" name="runware_owner_paid_proof" value="run_paid_proof">';
    if (!empty($runwareOpenAttempt['open']) && (string) ($runwareOpenAttempt['request_id'] ?? '') !== '') {
        echo '<input type="hidden" name="runware_request_id" value="' . admin_h((string) $runwareOpenAttempt['request_id']) . '">';
    }
    echo '<label><input type="checkbox" name="confirm_runware_paid_create" value="1"> '
        . admin_h(admin_t(
            'I confirm this is an owner-only Runware paid lab proof (policy estimate ≈ $0.265; local acceptance ceiling $0.50 is not a provider guarantee; no customer dispatch).',
            'أؤكد أن هذا إثبات مختبر Runware مدفوع للمالك فقط (تقدير السياسة ≈ $0.265؛ سقف القبول المحلي $0.50 ليس ضماناً من المزود؛ بلا إرسال للعملاء).'
        ))
        . '</label>';
    $runDisabled = !empty($runwareOpenAttempt['open']);
    echo '<button type="submit" class="btn primary"' . ($runDisabled ? ' disabled title="' . admin_h((string) ($runwareOpenAttempt['message_ar'] ?? '')) . '"' : '') . '>'
        . admin_h(admin_t('Run one paid lab proof now', 'تشغيل إثبات مختبر مدفوع واحد الآن'))
        . '</button>';
    if ($runDisabled) {
        echo '<p class="note flash bad">' . admin_h((string) ($runwareOpenAttempt['message_ar'] ?? '')) . '</p>';
    }
    echo '</form>';
} else {
    echo '<p class="note">' . admin_h(admin_t('Owner only.', 'للمالك فقط.')) . '</p>';
}
admin_panel_close();

admin_panel_open(admin_t('Runware recovery & reconciliation', 'استرداد Runware والمصالحة'));
echo '<p class="note">' . admin_h(admin_t(
    'Phase 4 owner tools only. Recovery uses getResponse/getTaskDetails for the durable task UUID and never submits videoInference. Reconciliation uses getUsageActivity/getDetails. Live provider transport is disarmed — actions record intent and fixtures only. Aggregate usage is never per-task cost proof. Unknown-cost attempts stay frozen until conclusive manual evidence.',
    'أدوات المرحلة ٤ للمالك فقط. الاسترداد يستخدم getResponse/getTaskDetails لمعرّف المهمة الثابت ولا يرسل videoInference. المصالحة تستخدم getUsageActivity/getDetails. النقل الحي معطّل — الإجراءات تسجّل النية فقط. الاستخدام الإجمالي ليس إثبات تكلفة لمهمة. تبقى التكاليف المجهولة مجمّدة حتى دليل قاطع يدوي.'
)) . '</p>';
if ($runwareRecoveryNotice !== '') {
    $okRec = in_array($runwareRecoveryNotice, ['recovery_ok', 'reconcile_ok', 'resolved', ''], true);
    echo '<p class="flash ' . ($okRec ? 'ok' : 'bad') . '">' . admin_h($runwareRecoveryNotice . ($runwareRecoveryDetail !== '' ? ' — ' . $runwareRecoveryDetail : '')) . '</p>';
}
$recOpen = $runwareRecoveryDash['open'] ?? [];
$recRec = $runwareRecoveryDash['recovery'] ?? [];
$recFreeze = $runwareRecoveryDash['freeze'] ?? [];
echo '<ul class="note">';
echo '<li>' . admin_h(admin_t('Attempt ID', 'معرّف المحاولة') . ': ' . ((string) ($recOpen['request_id'] ?? '') !== '' ? (string) $recOpen['request_id'] : '—')) . '</li>';
echo '<li>' . admin_h(admin_t('Task UUID', 'معرّف المهمة') . ': ' . ((string) ($recOpen['task_uuid'] ?? '') !== '' ? (string) $recOpen['task_uuid'] : '—')) . '</li>';
echo '<li>' . admin_h(admin_t('Submission state', 'حالة الإرسال') . ': ' . ((string) ($recOpen['submission_state'] ?? '') !== '' ? (string) $recOpen['submission_state'] : '—')) . '</li>';
echo '<li>' . admin_h(admin_t('Recovery state', 'حالة الاسترداد') . ': ' . ((string) ($recRec['recovery_class'] ?? '') !== '' ? (string) $recRec['recovery_class'] : 'none')
    . ' / ' . ((string) ($recRec['status'] ?? '') !== '' ? (string) $recRec['status'] : '—')
    . ' (attempts=' . (int) ($recRec['attempts'] ?? 0) . ')') . '</li>';
echo '<li>' . admin_h(admin_t('Last recovery method', 'آخر طريقة استرداد') . ': ' . ((string) ($recRec['recovery_method'] ?? '') !== '' ? (string) $recRec['recovery_method'] : '—')) . '</li>';
echo '<li>' . admin_h(admin_t('Provider task status', 'حالة المهمة لدى المزود') . ': ' . ((string) ($recRec['recovery_class'] ?? '') !== '' ? (string) $recRec['recovery_class'] : 'unavailable')) . '</li>';
echo '<li>' . admin_h(admin_t('Usage reconciliation', 'مصالحة الاستخدام') . ': owner-triggered; max window '
    . (int) ($runwareRecoveryDash['max_window_days'] ?? 7) . 'd; transport '
    . (!empty($runwareRecoveryDash['transport_armed']) ? 'armed' : 'disarmed')) . '</li>';
echo '<li>' . admin_h(admin_t('Unresolved / freeze reason', 'سبب التجميد') . ': '
    . (!empty($recFreeze['frozen'])
        ? ((string) ($recFreeze['reason'] ?? '') . ' — ' . (string) ($recFreeze['message_ar'] ?? ''))
        : 'clear')) . '</li>';
echo '</ul>';
if (admin_actor_is_owner($adminActor)) {
    $openReq = (string) ($recOpen['request_id'] ?? '');
    echo '<form method="post" class="stack" style="margin-bottom:12px">';
    echo '<input type="hidden" name="csrf_token" value="' . admin_h(csrf_token()) . '">';
    echo '<input type="hidden" name="runware_owner_recovery" value="recover_task">';
    echo '<input type="hidden" name="runware_request_id" value="' . admin_h($openReq) . '">';
    echo '<button type="submit" class="btn"' . ($openReq === '' ? ' disabled' : '') . '>'
        . admin_h(admin_t('Recover task status (no new submit)', 'استرداد حالة المهمة (بلا إرسال جديد)'))
        . '</button>';
    echo '</form>';
    echo '<form method="post" class="stack" style="margin-bottom:12px">';
    echo '<input type="hidden" name="csrf_token" value="' . admin_h(csrf_token()) . '">';
    echo '<input type="hidden" name="runware_owner_recovery" value="reconcile_usage">';
    echo '<label>' . admin_h(admin_t('Start (UTC date)', 'البداية')) . ' <input type="date" name="reconcile_start" value="' . admin_h(gmdate('Y-m-d', time() - 86400)) . '"></label>';
    echo '<label>' . admin_h(admin_t('End (UTC date)', 'النهاية')) . ' <input type="date" name="reconcile_end" value="' . admin_h(gmdate('Y-m-d')) . '"></label>';
    echo '<input type="hidden" name="reconcile_model" value="pixverse:1@7">';
    echo '<button type="submit" class="btn">' . admin_h(admin_t('Reconcile usage window (disarmed)', 'مصالحة نافذة الاستخدام (معطّل)')) . '</button>';
    echo '</form>';
    echo '<form method="post" class="stack">';
    echo '<input type="hidden" name="csrf_token" value="' . admin_h(csrf_token()) . '">';
    echo '<input type="hidden" name="runware_owner_recovery" value="manual_resolve">';
    echo '<input type="hidden" name="runware_request_id" value="' . admin_h($openReq) . '">';
    echo '<label>' . admin_h(admin_t('Evidence type', 'نوع الدليل')) . ' <select name="evidence_type">'
        . '<option value="provider_task_cost">provider_task_cost</option>'
        . '<option value="provider_task_failed_known_cost">provider_task_failed_known_cost</option>'
        . '<option value="never_accepted">never_accepted</option>'
        . '<option value="aggregate_usage">aggregate_usage (rejected)</option>'
        . '<option value="estimate_only">estimate_only (rejected)</option>'
        . '</select></label>';
    echo '<label>' . admin_h(admin_t('Actual USD (if known)', 'التكلفة الفعلية')) . ' <input type="text" name="actual_usd" inputmode="decimal"></label>';
    echo '<label>' . admin_h(admin_t('Reason', 'السبب')) . ' <input type="text" name="resolve_reason" required maxlength="500"></label>';
    echo '<button type="submit" class="btn"' . ($openReq === '' ? ' disabled' : '') . '>'
        . admin_h(admin_t('Manual resolve with evidence', 'تسوية يدوية بالدليل'))
        . '</button>';
    echo '</form>';
} else {
    echo '<p class="note">' . admin_h(admin_t('Owner only.', 'للمالك فقط.')) . '</p>';
}
admin_panel_close();

admin_panel_open(admin_t('Voice paths', 'مسارات الصوت'));
admin_table_open();
echo '<tr><th>' . admin_h(admin_t('Provider', 'المزوّد')) . '</th><th>' . admin_h(admin_t('Role', 'الدور')) . '</th><th>' . admin_h(admin_t('Voices', 'الأصوات')) . '</th></tr>';
foreach (($dash['voice_paths'] ?? []) as $vp) {
    echo '<tr><td>' . admin_h((string) ($vp['provider'] ?? '')) . '</td><td>' . admin_h((string) ($vp['role'] ?? '')) . '</td><td>' . admin_h(implode(', ', $vp['voices'] ?? [])) . '</td></tr>';
}
admin_table_close();
admin_panel_close();

admin_panel_open(admin_t('Image providers', 'مزوّدو الصور'));
admin_table_open();
echo '<tr><th>' . admin_h(admin_t('Provider', 'المزوّد')) . '</th><th>' . admin_h(admin_t('Role', 'الدور')) . '</th><th>' . admin_h(admin_t('Configured', 'مُعد')) . '</th><th>' . admin_h(admin_t('Cost/image USD', 'تكلفة الصورة')) . '</th></tr>';
foreach (($dash['image_providers'] ?? []) as $ip) {
    echo '<tr><td>' . admin_h((string) ($ip['provider'] ?? '')) . '</td><td>' . admin_h((string) ($ip['role'] ?? '')) . '</td>';
    echo '<td><span class="pill ' . (!empty($ip['configured']) ? 'ok' : 'warn') . '">' . admin_h(!empty($ip['configured']) ? 'yes' : 'no') . '</span></td>';
    echo '<td>' . admin_h((string) ($ip['cost_per_image_usd'] ?? '0')) . '</td></tr>';
}
admin_table_close();
admin_panel_close();

admin_panel_open(admin_t('Funding requirement (approval gate)', 'متطلب التمويل (بانتظار الموافقة)'));
$f = $dash['funding'] ?? [];
echo '<ul class="note">';
echo '<li>' . admin_h(admin_t('Target campaigns', 'حملات مستهدفة') . ': ' . (int) ($f['target_campaigns'] ?? 0)) . '</li>';
echo '<li>' . admin_h(admin_t('Primary reserve USD', 'احتياطي أساسي') . ': ' . number_format((float) ($f['primary_reserve_usd'] ?? 0), 2)) . '</li>';
echo '<li>' . admin_h(admin_t('Backup reserve USD', 'احتياطي احتياطي') . ': ' . number_format((float) ($f['backup_reserve_usd'] ?? 0), 2)) . '</li>';
echo '<li>' . admin_h(admin_t('Additional funding required USD', 'تمويل إضافي مطلوب') . ': ' . number_format((float) ($f['additional_funding_required_usd'] ?? 0), 2)) . '</li>';
echo '<li>' . admin_h((string) ($f['note'] ?? '')) . '</li>';
echo '</ul>';
admin_panel_close();

if (($dash['alerts'] ?? []) !== []) {
    admin_panel_open(admin_t('Alerts', 'تنبيهات'));
    admin_table_open();
    echo '<tr><th>' . admin_h(admin_t('Level', 'المستوى')) . '</th><th>' . admin_h(admin_t('Code', 'الرمز')) . '</th><th>' . admin_h(admin_t('Message', 'الرسالة')) . '</th></tr>';
    foreach (array_slice($dash['alerts'], -20) as $alert) {
        echo '<tr><td>' . admin_h((string) ($alert['level'] ?? '')) . '</td><td>' . admin_h((string) ($alert['code'] ?? '')) . '</td><td>' . admin_h((string) ($alert['message'] ?? '')) . '</td></tr>';
    }
    admin_table_close();
    admin_panel_close();
}

admin_end();
