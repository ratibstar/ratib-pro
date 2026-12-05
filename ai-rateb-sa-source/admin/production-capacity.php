<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__) . '/app/video/provider.php';
require_once dirname(__DIR__) . '/app/video/free-adapters.php';
require_once dirname(__DIR__) . '/app/video/production-capacity.php';

admin_require_permission('operations.view');

$dash = rateb_production_capacity_dashboard();
admin_start(admin_t('Production capacity', 'سعة الإنتاج'));
admin_operations_nav_toolbar($adminActor);

$ready = (int) ($dash['video']['snapshot']['ready_count'] ?? 0);
$funded = (float) ($dash['funding']['funded_usd_estimate'] ?? 0);
$need = (float) ($dash['funding']['additional_funding_required_usd'] ?? 0);
$commercial = !empty($dash['commercially_ready']);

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
        'Health probes alone are not create proof. Automatic purchases are disabled.',
        'فحص الصحة وحده ليس إثبات إنشاء. الشراء التلقائي معطّل.'
    ))
    . '</p>';

admin_panel_open(admin_t('Video providers', 'مزوّدو الفيديو'));
admin_table_open();
echo '<tr><th>' . admin_h(admin_t('Provider', 'المزوّد')) . '</th><th>' . admin_h(admin_t('Role', 'الدور')) . '</th><th>' . admin_h(admin_t('Eligible', 'مؤهل')) . '</th><th>' . admin_h(admin_t('Create blocked', 'إنشاء محظور')) . '</th><th>' . admin_h(admin_t('Quota', 'الحصة')) . '</th><th>' . admin_h(admin_t('Notes', 'ملاحظات')) . '</th></tr>';
$roles = ['zhipu' => 'primary_candidate', 'agnes' => 'primary', 'magic_hour' => 'free_backup', 'fal' => 'paid_backup', 'runware' => 'paid_backup', 'replicate' => 'backup'];
foreach (($dash['video']['snapshot']['providers'] ?? []) as $row) {
    $name = (string) ($row['provider'] ?? '');
    echo '<tr><td>' . admin_h($name) . '</td><td>' . admin_h($roles[$name] ?? '') . '</td>';
    echo '<td><span class="pill ' . (!empty($row['dispatch_ready']) ? 'ok' : 'warn') . '">' . admin_h(!empty($row['dispatch_ready']) ? 'yes' : 'no') . '</span></td>';
    echo '<td>' . admin_h(!empty($row['create_blocked']) ? 'yes' : 'no') . '</td>';
    echo '<td>' . admin_h((string) ($row['quota_status'] ?? '')) . '</td>';
    echo '<td>' . admin_h((string) ($row['notes'] ?? '')) . '</td></tr>';
}
admin_table_close();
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
