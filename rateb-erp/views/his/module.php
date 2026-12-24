<?php
declare(strict_types=1);

$module = is_array($module ?? null) ? $module : [];
$probe = is_array($probe ?? null) ? $probe : [];
$locale = function_exists('rateb_locale') ? (string) rateb_locale() : 'ar';
$isAr = str_starts_with(strtolower($locale), 'ar');
$label = $isAr ? (string) ($module['title_ar'] ?? '') : (string) ($module['title_en'] ?? '');
$clinical = !empty($module['clinical']);
?>
<div class="rateb-card mb-3">
    <div class="rateb-card-body">
        <p class="mb-2"><a href="<?php echo htmlspecialchars(rateb_app_url('his'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(__('his_nav'), ENT_QUOTES, 'UTF-8'); ?></a></p>
        <h1 class="h4 mb-2">
            <i class="fas <?php echo htmlspecialchars((string) ($module['icon'] ?? 'fa-hospital'), ENT_QUOTES, 'UTF-8'); ?>"></i>
            <?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?>
        </h1>
        <p class="text-muted"><?php echo htmlspecialchars(__('his_module_phase'), ENT_QUOTES, 'UTF-8'); ?>: <?php echo (int) ($module['phase'] ?? 0); ?></p>
        <p><?php echo htmlspecialchars(__('his_module_reuses'), ENT_QUOTES, 'UTF-8'); ?>: <?php echo htmlspecialchars((string) ($module['reuses'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></p>
        <?php if ($clinical) { ?>
            <p class="text-warning mb-0"><?php echo htmlspecialchars(__('his_clinical_closed'), ENT_QUOTES, 'UTF-8'); ?></p>
        <?php } else { ?>
            <p class="mb-0"><?php echo htmlspecialchars(__('his_module_shell_ready'), ENT_QUOTES, 'UTF-8'); ?></p>
        <?php } ?>
        <?php if (empty($probe['connected'])) { ?>
            <p class="text-warning mt-3 mb-0"><?php echo htmlspecialchars(__('his_db_blocked'), ENT_QUOTES, 'UTF-8'); ?></p>
        <?php } ?>
    </div>
</div>
