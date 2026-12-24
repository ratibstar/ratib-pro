<?php
declare(strict_types=1);

$probe = is_array($probe ?? null) ? $probe : [];
$phases = is_array($phases ?? null) ? $phases : [];
$modules = is_array($modules ?? null) ? $modules : [];
$reuse = is_array($reuse ?? null) ? $reuse : [];
$locale = function_exists('rateb_locale') ? (string) rateb_locale() : 'ar';
$isAr = str_starts_with(strtolower($locale), 'ar');
$connected = !empty($probe['connected']);
?>
<div class="rateb-card mb-3">
    <div class="rateb-card-body">
        <h1 class="h4 mb-2"><?php echo htmlspecialchars(__('his_nav'), ENT_QUOTES, 'UTF-8'); ?></h1>
        <p class="text-muted mb-0"><?php echo htmlspecialchars(__('his_home_intro'), ENT_QUOTES, 'UTF-8'); ?></p>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-md-6">
        <div class="rateb-card h-100">
            <div class="rateb-card-body">
                <h2 class="h6"><?php echo htmlspecialchars(__('his_erp_database'), ENT_QUOTES, 'UTF-8'); ?></h2>
                <p class="mb-1"><strong><?php echo htmlspecialchars((string) ($probe['erp_database'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></strong></p>
                <p class="text-muted mb-0"><?php echo htmlspecialchars(__('his_erp_database_note'), ENT_QUOTES, 'UTF-8'); ?></p>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="rateb-card h-100">
            <div class="rateb-card-body">
                <h2 class="h6"><?php echo htmlspecialchars(__('his_database'), ENT_QUOTES, 'UTF-8'); ?></h2>
                <p class="mb-1"><strong><?php echo htmlspecialchars((string) ($probe['configured_name'] ?? 'admin_his'), ENT_QUOTES, 'UTF-8'); ?></strong></p>
                <?php if ($connected) { ?>
                    <p class="mb-1 text-success"><?php echo htmlspecialchars(__('his_db_connected'), ENT_QUOTES, 'UTF-8'); ?></p>
                    <p class="text-muted mb-0"><?php echo htmlspecialchars(__('his_db_table_count'), ENT_QUOTES, 'UTF-8'); ?>: <?php echo (int) ($probe['table_count'] ?? 0); ?></p>
                <?php } else { ?>
                    <p class="mb-0 text-warning"><?php echo htmlspecialchars(__('his_db_blocked'), ENT_QUOTES, 'UTF-8'); ?></p>
                <?php } ?>
            </div>
        </div>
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
                <?php foreach ($reuse as $row) { ?>
                    <tr>
                        <td><?php echo htmlspecialchars((string) ($row['erp'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars((string) ($row['his_use'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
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
        <div class="row g-2">
            <?php foreach ($modules as $module) {
                $slug = (string) ($module['slug'] ?? '');
                $label = $isAr ? (string) ($module['title_ar'] ?? $slug) : (string) ($module['title_en'] ?? $slug);
                $href = rateb_app_url('his/' . $slug);
                ?>
                <div class="col-md-4">
                    <a class="rateb-nav-link" href="<?php echo htmlspecialchars($href, ENT_QUOTES, 'UTF-8'); ?>" data-rateb-href="<?php echo htmlspecialchars($href, ENT_QUOTES, 'UTF-8'); ?>">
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
        <ol class="mb-0">
            <?php foreach ($phases as $phase) {
                $label = $isAr ? (string) ($phase['title_ar'] ?? '') : (string) ($phase['title_en'] ?? '');
                ?>
                <li><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?> — <?php echo htmlspecialchars((string) ($phase['status'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></li>
            <?php } ?>
        </ol>
    </div>
</div>
