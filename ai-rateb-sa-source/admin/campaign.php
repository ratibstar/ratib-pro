<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__) . '/app/media/library.php';

admin_require_permission('campaigns.view');

$id = (int) ($_GET['id'] ?? 0);
$stmt = $pdo->prepare('SELECT c.*, u.email, u.name AS owner_name FROM campaigns c INNER JOIN users u ON u.id = c.user_id WHERE c.id = ?');
$stmt->execute([$id]);
$campaign = $stmt->fetch();
admin_start(admin_t('Campaign', 'حملة'));
admin_customers_nav_toolbar($adminActor);
if (!$campaign) {
    echo '<p class="note">' . admin_h(admin_t('Campaign not found.', 'الحملة غير موجودة.')) . '</p>';
    admin_end();
    exit;
}
admin_toolbar([
    ['href' => '/admin/campaigns.php', 'label' => admin_t('All campaigns', 'كل الحملات'), 'class' => 'quiet'],
    ['href' => '/admin/user.php?id=' . (int) $campaign['user_id'], 'label' => admin_t('Owner account', 'حساب المالك'), 'class' => 'quiet'],
]);
echo '<article class="card"><h2>' . admin_h((string) $campaign['title']) . '</h2>';
echo '<p>' . admin_h(admin_t('Owner', 'المالك')) . ': ' . admin_h((string) $campaign['owner_name']) . ' · ' . admin_h((string) $campaign['email']) . '</p>';
echo '<p>' . admin_h(admin_t('Status', 'الحالة')) . ': <span class="' . admin_h(trim(admin_pill_for_status((string) $campaign['status']))) . '">' . admin_h(admin_campaign_status_label((string) $campaign['status'])) . '</span>'
    . ' · ' . admin_h(admin_t('Approval', 'الاعتماد')) . ': <span class="' . admin_h(trim(admin_pill_for_status((string) ($campaign['approval_status'] ?? 'preview')))) . '">' . admin_h((string) ($campaign['approval_status'] ?? 'preview')) . '</span>'
    . ' · ' . admin_h(admin_t('Financial', 'التسوية المالية')) . ': <span class="' . admin_h(trim(admin_pill_for_status((string) ($campaign['financial_status'] ?? 'unsettled')))) . '">' . admin_h((string) ($campaign['financial_status'] ?? 'unsettled')) . '</span></p>';
echo '<p>' . admin_h(admin_t('Created', 'التاريخ')) . ': ' . admin_h((string) $campaign['created_at']) . '</p>';
echo '<p>' . admin_h((string) ($campaign['product_name'] ?? '')) . '</p>';
echo '<p>' . admin_h((string) ($campaign['description'] ?? '')) . '</p></article>';

if (admin_table_has($pdo, 'campaign_financial_settlements', 'campaign_id')) {
    $settleStmt = $pdo->prepare('SELECT * FROM campaign_financial_settlements WHERE campaign_id = ? LIMIT 1');
    $settleStmt->execute([$id]);
    $settleRow = $settleStmt->fetch();
    echo '<h2>' . admin_h(admin_t('Financial settlement (approval ledger)', 'التسوية المالية (دفتر الاعتماد)')) . '</h2>';
    if ($settleRow) {
        $settleBasis = (string) ($settleRow['cost_basis'] ?? 'estimated');
        $confirmedSar = array_key_exists('confirmed_provider_cost_sar', $settleRow)
            ? (string) $settleRow['confirmed_provider_cost_sar']
            : ($settleBasis === 'provider_reported' ? (string) $settleRow['provider_cost_sar'] : '0.0000');
        $estimatedSar = array_key_exists('estimated_provider_cost_sar', $settleRow)
            ? (string) $settleRow['estimated_provider_cost_sar']
            : ($settleBasis === 'provider_reported' ? '0.0000' : (string) $settleRow['provider_cost_sar']);
        $basisLabel = $settleBasis === 'provider_reported'
            ? admin_t('Confirmed (provider-reported)', 'مؤكدة (مُبلّغة من المزوّد)')
            : admin_t('Estimated (rate-card, not provider invoice)', 'تقديرية (وفق جدول التسعير، ليست فاتورة مزوّد)');
        echo '<article class="card"><p>'
            . '<strong>' . admin_h(admin_t('Agreed points deducted', 'النقاط المتفق عليها والمخصومة')) . ':</strong> ' . (int) $settleRow['agreed_points']
            . ' · <strong>' . admin_h(admin_t('Revenue (SAR)', 'الإيراد (ر.س)')) . ':</strong> ' . admin_h((string) $settleRow['revenue_sar'])
            . ' · <strong>' . admin_h(admin_t('Confirmed provider cost (SAR)', 'تكلفة المزودين المؤكدة (ر.س)')) . ':</strong> ' . admin_h($confirmedSar)
            . ' · <strong>' . admin_h(admin_t('Estimated provider cost (SAR)', 'تكلفة المزودين التقديرية (ر.س)')) . ':</strong> ' . admin_h($estimatedSar)
            . ' · <strong>' . admin_h(admin_t('Cost basis', 'أساس التكلفة')) . ':</strong> <span class="pill ' . ($settleBasis === 'provider_reported' ? 'ok' : 'warn') . '">' . admin_h($basisLabel) . '</span>'
            . ' · <strong>' . admin_h(admin_t('Operational charge (SAR)', 'التكلفة التشغيلية (ر.س)')) . ':</strong> ' . admin_h((string) $settleRow['operational_cost_sar'])
            . ' · <strong>' . admin_h(admin_t('Estimated profit (SAR)', 'الربح التقديري (ر.س)')) . ':</strong> ' . admin_h((string) $settleRow['profit_sar'])
            . ' · <strong>' . admin_h(admin_t('Usage ID', 'معرّف الاستخدام')) . ':</strong> #' . (int) $settleRow['usage_id']
            . '</p></article>';
    } else {
        echo '<p class="note">' . admin_h(admin_t('Not approved/settled — 0 customer points charged and 0 operational campaign charges posted.', 'غير معتمدة — لم يتم خصم نقاط من العميل ولم تُرحّل تكلفة حملة نهائية.')) . '</p>';
    }
}

if (admin_table_has($pdo, 'campaign_preview_expenses', 'campaign_id')) {
    $hasBasisCol = admin_table_has($pdo, 'campaign_preview_expenses', 'cost_basis');
    $hasAttemptCol = admin_table_has($pdo, 'campaign_preview_expenses', 'attempt_status');
    $cols = 'stage, provider, model, units, seconds, cost_usd, cost_sar, created_at'
        . ($hasBasisCol ? ', cost_basis' : '')
        . ($hasAttemptCol ? ', attempt_status' : '');
    $expStmt = $pdo->prepare('SELECT ' . $cols . ' FROM campaign_preview_expenses WHERE campaign_id = ? ORDER BY id ASC');
    $expStmt->execute([$id]);
    $expRows = $expStmt->fetchAll();
    echo '<h2>' . admin_h(admin_t('Preview / marketing provider expenses (non-reversible)', 'مصروفات المعاينة الفعلية للمزودين (غير قابلة للعكس)')) . '</h2>';
    echo '<p class="note">' . admin_h(admin_t(
        'Estimated rows use internal rate-card unit estimates and are never written as confirmed usage_events.cost_sar.',
        'الصفوف التقديرية تعتمد على جدول تسعير داخلي ولا تُسجّل أبداً كتكلفة مؤكدة في usage_events.cost_sar.'
    )) . '</p>';
    admin_table_open();
    echo '<tr><th>' . admin_h(admin_t('Stage', 'المرحلة')) . '</th><th>' . admin_h(admin_t('Provider', 'المزوّد')) . '</th><th>' . admin_h(admin_t('Attempt', 'المحاولة')) . '</th><th>' . admin_h(admin_t('Units / Sec', 'الوحدات / الثواني')) . '</th><th>' . admin_h(admin_t('Basis', 'أساس التكلفة')) . '</th><th>USD</th><th>SAR</th><th>' . admin_h(admin_t('Time', 'الوقت')) . '</th></tr>';
    if (!$expRows) {
        admin_table_empty_row(8, admin_t('No preview provider expenses recorded.', 'لا توجد مصروفات معاينة مسجّلة.'));
    } else {
        foreach ($expRows as $er) {
            $rowBasis = (string) ($er['cost_basis'] ?? 'estimated');
            $rowBasisText = $rowBasis === 'provider_reported'
                ? admin_t('Confirmed', 'مؤكدة')
                : admin_t('Estimated', 'تقديرية');
            $rowAttempt = (string) ($er['attempt_status'] ?? 'succeeded');
            echo '<tr><td>' . admin_h((string) $er['stage']) . '</td><td>' . admin_h((string) $er['provider']) . '</td><td>'
                . admin_h($rowAttempt) . '</td><td>'
                . (int) $er['units'] . ($er['seconds'] !== null ? (' / ' . (int) $er['seconds'] . 's') : '')
                . '</td><td><span class="pill ' . ($rowBasis === 'provider_reported' ? 'ok' : 'warn') . '">' . admin_h($rowBasisText) . '</span>'
                . '</td><td>' . admin_h((string) $er['cost_usd']) . '</td><td>' . admin_h((string) $er['cost_sar']) . '</td><td>' . admin_h((string) $er['created_at']) . '</td></tr>';
        }
    }
    admin_table_close();
}

$brief = $pdo->prepare('SELECT * FROM campaign_briefs WHERE campaign_id = ?');
$brief->execute([$id]);
$briefRow = $brief->fetch();
echo '<h2>' . admin_h(admin_t('Brief', 'الملخص')) . '</h2>';
if ($briefRow) {
    echo '<article class="card">';
    foreach (['product', 'audience', 'objective', 'location', 'campaign_language', 'resolved_language', 'brand_tone', 'core_message', 'channels'] as $field) {
        echo '<p><strong>' . admin_h($field) . '</strong> ' . admin_h((string) ($briefRow[$field] ?? '')) . '</p>';
    }
    echo '</article>';
} else {
    echo '<p class="note">' . admin_h(admin_t('No brief.', 'لا يوجد ملخص.')) . '</p>';
}

$outputs = $pdo->prepare('SELECT output_type, approval_status, content, created_at FROM campaign_outputs WHERE campaign_id = ? ORDER BY id DESC');
$outputs->execute([$id]);
echo '<h2>' . admin_h(admin_t('Generated text', 'النص المولّد')) . '</h2>';
foreach ($outputs as $row) {
    echo '<article class="card"><p><span class="pill">' . admin_h((string) $row['output_type']) . '</span> <span class="pill">' . admin_h((string) $row['approval_status']) . '</span></p><pre>' . admin_h((string) $row['content']) . '</pre></article>';
}

$media = $pdo->prepare('SELECT id, kind, source, mime, bytes, original_name, created_at FROM campaign_media WHERE campaign_id = ? ORDER BY id DESC');
$media->execute([$id]);
echo '<h2>' . admin_h(admin_t('Media', 'الوسائط')) . '</h2><div class="media-grid">';
foreach ($media as $row) {
    $src = '/admin/media.php?id=' . (int) $row['id'];
    echo '<article class="card"><p>' . admin_h((string) $row['kind']) . ' · ' . admin_h((string) $row['source']) . '</p>';
    if ((string) $row['kind'] === 'image') {
        echo '<img src="' . admin_h($src) . '" alt="">';
    } elseif ((string) $row['kind'] === 'video') {
        echo '<video controls src="' . admin_h($src) . '"></video>';
    } elseif ((string) $row['kind'] === 'audio') {
        echo '<audio controls src="' . admin_h($src) . '"></audio>';
    }
    echo '<p><a href="' . admin_h($src) . '&amp;download=1">' . admin_h((string) $row['original_name']) . '</a></p></article>';
}
echo '</div>';

$jobs = $pdo->prepare('SELECT id, status, provider, error_code, approval_status, output_media_id, created_at, updated_at FROM video_jobs WHERE campaign_id = ? ORDER BY id DESC');
$jobs->execute([$id]);
echo '<h2>' . admin_h(admin_t('Video jobs', 'مهام الفيديو')) . '</h2><table><tr><th>ID</th><th>' . admin_h(admin_t('Provider', 'المزوّد')) . '</th><th>' . admin_h(admin_t('Status', 'الحالة')) . '</th><th>' . admin_h(admin_t('Error', 'الخطأ')) . '</th><th>' . admin_h(admin_t('Approval', 'الاعتماد')) . '</th></tr>';
foreach ($jobs as $row) {
    $pill = (string) $row['status'] === 'failed' ? 'bad' : ((string) $row['status'] === 'completed' ? 'ok' : 'warn');
    echo '<tr><td>' . (int) $row['id'] . '</td><td>' . admin_h((string) $row['provider']) . '</td><td><span class="pill ' . $pill . '">' . admin_h((string) $row['status']) . '</span></td><td>' . admin_h((string) $row['error_code']) . '</td><td>' . admin_h((string) $row['approval_status']) . '</td></tr>';
}
admin_table_close();
admin_end();
