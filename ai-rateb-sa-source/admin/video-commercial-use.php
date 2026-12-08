<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__) . '/app/video/commercial-use-verification.php';

admin_require_permission('operations.view');
if (!admin_actor_is_owner($adminActor)) {
    http_response_code(403);
    exit('Owner only.');
}

$notice = '';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['commercial_use_action'])) {
    verify_csrf();
    if (!admin_table_has($pdo, 'admin_audit_log', 'id')) {
        $error = 'audit_unavailable';
    } else {
        $action = (string) $_POST['commercial_use_action'];
        $provider = (string) ($_POST['provider'] ?? '');
        try {
            if ($pdo->inTransaction()) {
                throw new RuntimeException('audit_transaction_active');
            }
            if ($action === 'verify') {
                $cleanProvider = rateb_video_commercial_use_provider($provider);
                $cleanEvidence = rateb_video_commercial_use_evidence_reference((string) ($_POST['evidence_reference'] ?? ''));
                $cleanContext = rateb_video_commercial_use_clean_text((string) ($_POST['account_plan_context'] ?? ''), 500);
                $cleanExpiry = rateb_video_commercial_use_expiry((string) ($_POST['review_expiry_date'] ?? ''));
                if ($cleanProvider === '' || $cleanEvidence === '' || $cleanContext === '' || $cleanExpiry === '') {
                    throw new InvalidArgumentException('commercial_use_invalid');
                }
                $pdo->beginTransaction();
                admin_audit(
                    $pdo,
                    $adminActor,
                    'video_commercial_use_verify_authorized',
                    'video_provider',
                    0,
                    'owner',
                    'provider=' . $cleanProvider
                        . ';expires=' . $cleanExpiry
                        . ';evidence_sha256=' . hash('sha256', $cleanEvidence)
                );
                $pdo->commit();
                $record = rateb_video_commercial_use_verify(
                    $cleanProvider,
                    $cleanEvidence,
                    $cleanContext,
                    (string) ($_POST['review_expiry_date'] ?? ''),
                    $adminActor
                );
                $notice = 'verified';
            } elseif ($action === 'revoke') {
                $cleanProvider = rateb_video_commercial_use_provider($provider);
                if ($cleanProvider === '' || !isset(rateb_video_commercial_use_load()['records'][$cleanProvider])) {
                    throw new RuntimeException('record_missing');
                }
                $pdo->beginTransaction();
                admin_audit(
                    $pdo,
                    $adminActor,
                    'video_commercial_use_revoke_authorized',
                    'video_provider',
                    0,
                    'owner',
                    'provider=' . $cleanProvider
                );
                $pdo->commit();
                if (!rateb_video_commercial_use_revoke($cleanProvider, $adminActor)) {
                    throw new RuntimeException('record_missing');
                }
                $notice = 'revoked';
            } else {
                $error = 'invalid_action';
            }
        } catch (InvalidArgumentException) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'invalid_input';
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $exception->getMessage() === 'record_missing' ? 'record_missing' : 'save_failed';
        }
    }
}

$state = rateb_video_commercial_use_load();
$records = $state['records'];

admin_start(admin_t('Video commercial-use verification', 'توثيق الاستخدام التجاري للفيديو'));
admin_operations_nav_toolbar($adminActor, [
    ['href' => '/admin/production-capacity.php', 'label' => admin_t('Production capacity', 'سعة الإنتاج'), 'class' => 'quiet'],
]);

if ($notice !== '') {
    admin_flash_box($notice, 'ok');
} elseif ($error !== '') {
    admin_flash_box($error, 'bad');
}

admin_panel_open(
    admin_t('Owner verification records', 'سجلات توثيق المالك'),
    admin_t(
        'This record never infers rights from pricing, API access, provider status, or successful rendering. Review the provider terms and account plan before recording verification.',
        'لا يستنتج هذا السجل الحقوق من السعر أو وصول API أو حالة المزوّد أو نجاح التوليد. راجع شروط المزوّد وخطة الحساب قبل تسجيل التوثيق.'
    )
);

admin_table_open();
echo '<tr>'
    . '<th>' . admin_h(admin_t('Provider', 'المزوّد')) . '</th>'
    . '<th>' . admin_h(admin_t('Verified now', 'موثّق الآن')) . '</th>'
    . '<th>' . admin_h(admin_t('Evidence', 'الدليل')) . '</th>'
    . '<th>' . admin_h(admin_t('Account / plan', 'الحساب / الخطة')) . '</th>'
    . '<th>' . admin_h(admin_t('Verifier', 'الموثّق')) . '</th>'
    . '<th>' . admin_h(admin_t('Verified at', 'وقت التوثيق')) . '</th>'
    . '<th>' . admin_h(admin_t('Review expiry', 'انتهاء المراجعة')) . '</th>'
    . '<th>' . admin_h(admin_t('Action', 'الإجراء')) . '</th>'
    . '</tr>';
foreach (rateb_video_commercial_use_allowed_providers() as $provider) {
    $record = is_array($records[$provider] ?? null) ? $records[$provider] : [];
    $valid = rateb_video_commercial_use_record_valid($record);
    $verifier = is_array($record['verifier'] ?? null) ? $record['verifier'] : [];
    echo '<tr>';
    echo '<td><code>' . admin_h($provider) . '</code></td>';
    echo '<td><span class="pill ' . ($valid ? 'ok' : 'warn') . '">' . admin_h($valid ? 'yes' : 'no') . '</span></td>';
    echo '<td>' . admin_h((string) ($record['evidence_reference'] ?? '')) . '</td>';
    echo '<td>' . admin_h((string) ($record['account_plan_context'] ?? '')) . '</td>';
    echo '<td>' . admin_h((string) ($verifier['email'] ?? '')) . '</td>';
    echo '<td>' . admin_h((string) ($record['verified_at'] ?? '')) . '</td>';
    echo '<td>' . admin_h((string) ($record['review_expires_at'] ?? '')) . '</td>';
    echo '<td>';
    if ($record !== []) {
        echo '<form method="post">';
        echo '<input type="hidden" name="csrf_token" value="' . admin_h(csrf_token()) . '">';
        echo '<input type="hidden" name="commercial_use_action" value="revoke">';
        echo '<input type="hidden" name="provider" value="' . admin_h($provider) . '">';
        echo '<button class="btn danger" type="submit">' . admin_h(admin_t('Revoke', 'إلغاء')) . '</button>';
        echo '</form>';
    }
    echo '</td></tr>';
}
admin_table_close();
admin_panel_close();

admin_panel_open(admin_t('Record explicit verification', 'تسجيل توثيق صريح'));
echo '<form method="post" class="form-grid">';
echo '<input type="hidden" name="csrf_token" value="' . admin_h(csrf_token()) . '">';
echo '<input type="hidden" name="commercial_use_action" value="verify">';
echo '<label>' . admin_h(admin_t('Provider', 'المزوّد')) . '<select name="provider" required>';
echo '<option value="">' . admin_h(admin_t('Select provider', 'اختر المزوّد')) . '</option>';
foreach (rateb_video_commercial_use_allowed_providers() as $provider) {
    echo '<option value="' . admin_h($provider) . '">' . admin_h($provider) . '</option>';
}
echo '</select></label>';
echo '<label class="full">' . admin_h(admin_t('Terms URL/version or evidence reference', 'رابط/إصدار الشروط أو مرجع الدليل'))
    . '<input type="text" name="evidence_reference" maxlength="500" required></label>';
echo '<label class="full">' . admin_h(admin_t('Account / plan context', 'سياق الحساب / الخطة'))
    . '<textarea name="account_plan_context" maxlength="500" rows="3" required></textarea></label>';
echo '<label>' . admin_h(admin_t('Review expiry date', 'تاريخ انتهاء المراجعة'))
    . '<input type="date" name="review_expiry_date" required></label>';
echo '<p class="full note">' . admin_h(admin_t(
    'Submitting records an explicit owner assertion. It does not configure a provider or prove rendering capacity.',
    'الإرسال يسجّل إقراراً صريحاً من المالك. لا يقوم بإعداد المزوّد ولا يثبت سعة التوليد.'
)) . '</p>';
echo '<p class="full"><button type="submit" class="btn primary">'
    . admin_h(admin_t('Record verification', 'تسجيل التوثيق')) . '</button></p>';
echo '</form>';
admin_panel_close();
admin_end();
