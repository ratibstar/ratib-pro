<?php
declare(strict_types=1);

$probe = is_array($probe ?? null) ? $probe : [];
$unread = (int) ($unread ?? 0);
$phases = is_array($phases ?? null) ? $phases : [];
$modules = is_array($modules ?? null) ? $modules : [];
$reuse = is_array($reuse ?? null) ? $reuse : [];
$locale = function_exists('rateb_locale') ? (string) rateb_locale() : 'ar';
$isAr = str_starts_with(strtolower($locale), 'ar');
$connected = !empty($probe['connected']);
$canSeeTechnical = !empty($canSeeTechnical);
$workspace = is_array($workspace ?? null) ? $workspace : [];
$workspaceLayouts = is_array($workspaceLayouts ?? null) ? $workspaceLayouts : [];
$workspaceTitle = $isAr ? (string) ($workspace['title_ar'] ?? __('his_workspace_title')) : (string) ($workspace['title_en'] ?? __('his_workspace_title'));
$workspaceIntro = $isAr ? (string) ($workspace['intro_ar'] ?? '') : (string) ($workspace['intro_en'] ?? '');
$workspaceCards = is_array($workspace['cards'] ?? null) ? $workspace['cards'] : [];
$statusLabel = static function (string $status) use ($isAr): string {
    return match ($status) {
        'complete' => $isAr ? 'مكتملة' : 'Complete',
        'in_progress' => $isAr ? 'قيد التنفيذ' : 'In progress',
        default => $isAr ? 'مخططة' : 'Planned',
    };
};
?>
<div class="rateb-his-page">
    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <p class="text-muted mb-2"><?php echo htmlspecialchars(__('his_home_intro'), ENT_QUOTES, 'UTF-8'); ?></p>
            <p class="mb-0">
                <a href="<?php echo htmlspecialchars(rateb_app_url('his/notifications'), ENT_QUOTES, 'UTF-8'); ?>" data-his-unread-link>
                    <?php echo htmlspecialchars(__('his_nav_notifications'), ENT_QUOTES, 'UTF-8'); ?>
                    <span class="badge text-bg-primary" data-his-unread="<?php echo $unread; ?>"><?php echo $unread; ?></span>
                </a>
            </p>
        </div>
    </div>

    <div class="rateb-card mb-3 rateb-his-workspace">
        <div class="rateb-card-body">
            <h2 class="h6 mb-2"><?php echo htmlspecialchars($workspaceTitle, ENT_QUOTES, 'UTF-8'); ?></h2>
            <?php if ($workspaceIntro !== '') { ?>
                <p class="text-muted"><?php echo htmlspecialchars($workspaceIntro, ENT_QUOTES, 'UTF-8'); ?></p>
            <?php } ?>
            <?php if (($workspace['type'] ?? '') === 'platform') { ?>
                <p class="text-muted"><?php echo htmlspecialchars(__('his_platform_no_chart'), ENT_QUOTES, 'UTF-8'); ?></p>
            <?php } ?>
            <div class="rateb-his-workspace-grid">
                <?php foreach ($workspaceCards as $card) {
                    $cardLabel = $isAr ? (string) ($card['title_ar'] ?? '') : (string) ($card['title_en'] ?? '');
                    $hrefPath = (string) ($card['href'] ?? '');
                    $href = str_starts_with($hrefPath, 'his')
                        ? rateb_app_url($hrefPath)
                        : rateb_url($hrefPath);
                    ?>
                    <a class="rateb-his-workspace-card" href="<?php echo htmlspecialchars($href, ENT_QUOTES, 'UTF-8'); ?>" data-rateb-href="<?php echo htmlspecialchars($href, ENT_QUOTES, 'UTF-8'); ?>">
                        <i class="fas <?php echo htmlspecialchars((string) ($card['icon'] ?? 'fa-hospital'), ENT_QUOTES, 'UTF-8'); ?>"></i>
                        <span><?php echo htmlspecialchars($cardLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                    </a>
                <?php } ?>
            </div>
            <p class="text-muted mt-3 mb-2"><?php echo htmlspecialchars(__('his_workspace_layouts'), ENT_QUOTES, 'UTF-8'); ?></p>
            <div class="rateb-his-layout-index">
                <?php foreach ($workspaceLayouts as $layout) {
                    $layoutType = (string) ($layout['type'] ?? '');
                    $layoutLabel = $isAr ? (string) ($layout['title_ar'] ?? '') : (string) ($layout['title_en'] ?? '');
                    $layoutBase = rateb_app_url('his');
                    $layoutHref = $layoutBase . (str_contains($layoutBase, '?') ? '&' : '?') . http_build_query(['workspace' => $layoutType]);
                    $layoutActive = ($workspace['type'] ?? '') === $layoutType;
                    ?>
                    <a class="rateb-his-layout-chip<?php echo $layoutActive ? ' is-active' : ''; ?>" href="<?php echo htmlspecialchars($layoutHref, ENT_QUOTES, 'UTF-8'); ?>" data-rateb-href="<?php echo htmlspecialchars($layoutHref, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($layoutLabel, ENT_QUOTES, 'UTF-8'); ?></a>
                <?php } ?>
            </div>
            <p class="text-muted mt-3 mb-0"><?php echo htmlspecialchars(__('his_workspace_closed'), ENT_QUOTES, 'UTF-8'); ?></p>
        </div>
    </div>

    <div class="rateb-card mb-3 rateb-his-status">
        <div class="rateb-card-body">
            <h2 class="h6 mb-2"><?php echo htmlspecialchars(__('his_connection_status'), ENT_QUOTES, 'UTF-8'); ?></h2>
            <?php if ($connected) { ?>
                <p class="mb-1 text-success"><?php echo htmlspecialchars(__('his_db_connected'), ENT_QUOTES, 'UTF-8'); ?></p>
            <?php } else { ?>
                <p class="mb-1 text-warning"><?php echo htmlspecialchars(__('his_db_blocked'), ENT_QUOTES, 'UTF-8'); ?></p>
            <?php } ?>
            <?php if ($canSeeTechnical) { ?>
                <p class="text-muted mb-1"><?php echo htmlspecialchars(__('his_erp_database'), ENT_QUOTES, 'UTF-8'); ?>: <?php echo htmlspecialchars((string) ($probe['erp_database'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></p>
                <p class="text-muted mb-1"><?php echo htmlspecialchars(__('his_database'), ENT_QUOTES, 'UTF-8'); ?>: <?php echo htmlspecialchars((string) ($probe['configured_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></p>
                <?php if ($connected) { ?>
                    <p class="text-muted mb-0"><?php echo htmlspecialchars(__('his_db_table_count'), ENT_QUOTES, 'UTF-8'); ?>: <?php echo (int) ($probe['table_count'] ?? 0); ?>/<?php echo (int) ($probe['operational_table_target'] ?? 5); ?></p>
                <?php } ?>
            <?php } ?>
        </div>
    </div>

    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <h2 class="h6"><?php echo htmlspecialchars(__('his_reuse_title'), ENT_QUOTES, 'UTF-8'); ?></h2>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead>
                        <tr>
                            <th><?php echo htmlspecialchars(__('his_reuse_erp'), ENT_QUOTES, 'UTF-8'); ?></th>
                            <th><?php echo htmlspecialchars(__('his_reuse_use'), ENT_QUOTES, 'UTF-8'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($reuse as $row) {
                        $erpLabel = $isAr ? (string) ($row['erp_ar'] ?? $row['erp'] ?? '') : (string) ($row['erp_en'] ?? $row['erp'] ?? '');
                        $useLabel = $isAr ? (string) ($row['use_ar'] ?? $row['his_use'] ?? '') : (string) ($row['use_en'] ?? $row['his_use'] ?? '');
                        ?>
                        <tr>
                            <td><?php echo htmlspecialchars($erpLabel, ENT_QUOTES, 'UTF-8'); ?></td>
                            <td><?php echo htmlspecialchars($useLabel, ENT_QUOTES, 'UTF-8'); ?></td>
                        </tr>
                    <?php } ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <h2 class="h6"><?php echo htmlspecialchars(__('his_modules_title'), ENT_QUOTES, 'UTF-8'); ?></h2>
            <div class="row g-3">
                <?php foreach ($modules as $module) {
                    $slug = (string) ($module['slug'] ?? '');
                    $label = $isAr ? (string) ($module['title_ar'] ?? $slug) : (string) ($module['title_en'] ?? $slug);
                    $href = rateb_app_url('his/' . $slug);
                    ?>
                    <div class="col-md-4">
                        <a class="rateb-his-module-card" href="<?php echo htmlspecialchars($href, ENT_QUOTES, 'UTF-8'); ?>" data-rateb-href="<?php echo htmlspecialchars($href, ENT_QUOTES, 'UTF-8'); ?>">
                            <i class="fas <?php echo htmlspecialchars((string) ($module['icon'] ?? 'fa-hospital'), ENT_QUOTES, 'UTF-8'); ?>"></i>
                            <span><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></span>
                        </a>
                    </div>
                <?php } ?>
            </div>
            <p class="text-muted mt-3 mb-0"><?php echo htmlspecialchars(__('his_clinical_closed'), ENT_QUOTES, 'UTF-8'); ?></p>
        </div>
    </div>

    <div class="rateb-card">
        <div class="rateb-card-body">
            <h2 class="h6"><?php echo htmlspecialchars(__('his_phases_title'), ENT_QUOTES, 'UTF-8'); ?></h2>
            <ol class="rateb-his-phases mb-0">
                <?php foreach ($phases as $phase) {
                    $label = $isAr ? (string) ($phase['title_ar'] ?? '') : (string) ($phase['title_en'] ?? '');
                    $status = (string) ($phase['status'] ?? 'planned');
                    ?>
                    <li>
                        <span><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></span>
                        <span class="rateb-his-phase-status rateb-his-phase-status--<?php echo htmlspecialchars($status, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($statusLabel($status), ENT_QUOTES, 'UTF-8'); ?></span>
                    </li>
                <?php } ?>
            </ol>
        </div>
    </div>
</div>
