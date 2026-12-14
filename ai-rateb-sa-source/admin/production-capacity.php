<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__) . '/app/video/provider.php';
require_once dirname(__DIR__) . '/app/video/free-adapters.php';
require_once dirname(__DIR__) . '/app/video/production-capacity.php';
require_once dirname(__DIR__) . '/app/video/owner-free-proof.php';
require_once __DIR__ . '/video-provider-readiness.php';

admin_require_permission('operations.view');

$proofNotice = '';
$proofDetail = '';
$runwareProofNotice = '';
$runwareProofDetail = '';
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
            }
        } elseif ($action === 'run_paid_proof') {
            if (empty($_POST['confirm_runware_paid_create'])) {
                $runwareProofNotice = 'confirm_required';
            } else {
                $ran = rateb_video_owner_paid_proof_execute_runware($adminActor, '');
                if (!empty($ran['ok'])) {
                    $runwareProofNotice = 'lab_proof_recorded';
                    $runwareProofDetail = 'task=' . (string) ($ran['task_id'] ?? '')
                        . ';cost=' . (string) ($ran['cost'] ?? '')
                        . ';path=' . (string) ($ran['path'] ?? '')
                        . ';customer_dispatch=false';
                    admin_audit($pdo, $adminActor, 'runware_owner_paid_proof_run', 'video_provider', 0, 'owner', $runwareProofDetail);
                } else {
                    $runwareProofNotice = (string) ($ran['code'] ?? 'run_failed');
                    $runwareProofDetail = (string) ($ran['detail'] ?? '');
                }
            }
        } else {
            $runwareProofNotice = 'invalid';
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
    'Owner paid lab only (pixverse:1@7, 10s, 720p). Requires RATEB_RUNWARE_PAID_APPROVED, commercial-use verification, balance ≥ $5, and a one-shot permit. Billable generate requires paid flag AND inflight permit — free-chain cannot spend. Success writes lab audit only (not owner_free_proof_accepted) so customer create_verified is not promoted. Cost must be reported and ≤ $0.50. Never automatic.',
    'مسار مختبر مدفوع للمالك فقط (pixverse:1@7، ١٠ث، 720p). يتطلب RATEB_RUNWARE_PAID_APPROVED وتوثيق الاستخدام التجاري ورصيداً ≥ $5 وتصريح مرة واحدة. التوليد المدفوع يتطلب العلم والتصريح معاً — السلسلة المجانية لا تصرف. النجاح يسجّل تدقيق المختبر فقط دون ترقية create_verified للعملاء. التكلفة يجب أن تُبلَّغ ولا تتجاوز $0.50. غير تلقائي.'
)) . '</p>';
if ($runwareProofNotice !== '') {
    $okRw = in_array($runwareProofNotice, ['permit_issued', 'lab_proof_recorded'], true);
    echo '<p class="flash ' . ($okRw ? 'ok' : 'bad') . '">' . admin_h($runwareProofNotice . ($runwareProofDetail !== '' ? ' — ' . $runwareProofDetail : '')) . '</p>';
}
echo '<ul class="note">';
echo '<li>' . admin_h(admin_t('Paid preflight', 'فحص مدفوع مسبق') . ': ' . (!empty($runwarePreflight['ok']) ? 'ok' : ('blocked:' . (string) ($runwarePreflight['code'] ?? '')))) . '</li>';
echo '<li>' . admin_h(admin_t('Active paid permit', 'تصريح مدفوع نشط') . ': ' . ($runwarePermit ? ('yes until ' . (string) ($runwarePermit['expires_at'] ?? '')) : 'no')) . '</li>';
echo '<li>' . admin_h(admin_t('Customer dispatch', 'إرسال العملاء') . ': never enabled by this lab proof') . '</li>';
echo '</ul>';
if (admin_actor_is_owner($adminActor)) {
    echo '<form method="post" class="stack" style="margin-bottom:12px">';
    echo '<input type="hidden" name="csrf_token" value="' . admin_h(csrf_token()) . '">';
    echo '<input type="hidden" name="runware_owner_paid_proof" value="issue_permit">';
    echo '<button type="submit" class="btn">' . admin_h(admin_t('Issue one-shot paid permit (15 min, no create)', 'إصدار تصريح مدفوع لمرة واحدة (١٥ د، بلا إنشاء)')) . '</button>';
    echo '</form>';
    echo '<form method="post" class="stack">';
    echo '<input type="hidden" name="csrf_token" value="' . admin_h(csrf_token()) . '">';
    echo '<input type="hidden" name="runware_owner_paid_proof" value="run_paid_proof">';
    echo '<label><input type="checkbox" name="confirm_runware_paid_create" value="1"> '
        . admin_h(admin_t('I confirm this is an owner-only Runware paid lab proof (≤ $0.50, no customer dispatch).', 'أؤكد أن هذا إثبات مختبر Runware مدفوع للمالك فقط (≤ $0.50، بلا إرسال للعملاء).'))
        . '</label>';
    echo '<button type="submit" class="btn primary">' . admin_h(admin_t('Run one paid lab proof now', 'تشغيل إثبات مختبر مدفوع واحد الآن')) . '</button>';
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
