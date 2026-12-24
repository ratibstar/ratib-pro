<?php
declare(strict_types=1);

$module = is_array($module ?? null) ? $module : [];
$probe = is_array($probe ?? null) ? $probe : [];
$locale = function_exists('rateb_locale') ? (string) rateb_locale() : 'ar';
$isAr = str_starts_with(strtolower($locale), 'ar');
$clinical = !empty($module['clinical']);
$reuses = $isAr ? (string) ($module['reuses_ar'] ?? $module['reuses'] ?? '') : (string) ($module['reuses'] ?? '');
$canSeeTechnical = !empty($canSeeTechnical);
?>
<div class="rateb-his-page">
    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <p class="mb-2"><a href="<?php echo htmlspecialchars(rateb_app_url('his'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(__('his_nav'), ENT_QUOTES, 'UTF-8'); ?></a></p>
            <p class="text-muted"><?php echo htmlspecialchars(__('his_module_phase'), ENT_QUOTES, 'UTF-8'); ?>: <?php echo (int) ($module['phase'] ?? 0); ?></p>
            <p><?php echo htmlspecialchars(__('his_module_reuses'), ENT_QUOTES, 'UTF-8'); ?>: <?php echo htmlspecialchars($reuses, ENT_QUOTES, 'UTF-8'); ?></p>
            <?php if ($clinical) { ?>
                <p class="text-warning mb-0"><?php echo htmlspecialchars(__('his_clinical_closed'), ENT_QUOTES, 'UTF-8'); ?></p>
            <?php } else { ?>
                <p class="mb-0"><?php echo htmlspecialchars(__('his_module_shell_ready'), ENT_QUOTES, 'UTF-8'); ?></p>
            <?php } ?>
            <?php if (empty($probe['connected'])) { ?>
                <p class="text-warning mt-3 mb-0"><?php echo htmlspecialchars(__('his_db_blocked'), ENT_QUOTES, 'UTF-8'); ?></p>
            <?php } elseif ($canSeeTechnical) { ?>
                <p class="text-muted mt-3 mb-0"><?php echo htmlspecialchars(__('his_db_connected'), ENT_QUOTES, 'UTF-8'); ?></p>
            <?php } ?>
        </div>
    </div>
</div>
