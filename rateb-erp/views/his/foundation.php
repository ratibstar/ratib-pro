<?php
declare(strict_types=1);

$screens = is_array($screens ?? null) ? $screens : [];
$platform = !empty($platform);
$clinicalOpen = !empty($clinicalOpen);
$esc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
?>
<div class="rateb-his-page">
    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <p class="mb-2"><a href="<?php echo $esc(rateb_app_url('his')); ?>"><?php echo $esc(__('his_nav')); ?></a></p>
            <h1 class="h5 mb-2"><?php echo $esc(__('his_nav_foundation')); ?></h1>
            <p class="text-muted mb-0"><?php echo $esc(__('his_foundation_intro')); ?></p>
        </div>
    </div>

    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <h2 class="h6 mb-2"><?php echo $esc(__('his_foundation_permissions')); ?></h2>
            <p class="mb-2"><?php echo $esc(__('his_foundation_permission_note')); ?></p>
            <p class="mb-0"><?php echo $esc(__('his_foundation_clinical_note')); ?></p>
            <?php if ($platform) { ?>
                <p class="mt-2 mb-0"><?php echo $esc(__('his_foundation_platform_note')); ?></p>
            <?php } ?>
            <?php if ($clinicalOpen) { ?>
                <p class="text-warning mt-2 mb-0"><?php echo $esc(__('his_clinical_closed')); ?></p>
            <?php } ?>
        </div>
    </div>

    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <h2 class="h6 mb-2"><?php echo $esc(__('his_foundation_screens')); ?></h2>
            <?php if ($screens === []) { ?>
                <p class="text-muted mb-0"><?php echo $esc(__('his_foundation_no_screens')); ?></p>
            <?php } else { ?>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead>
                            <tr>
                                <th><?php echo $esc(__('his_foundation_screen')); ?></th>
                                <th><?php echo $esc(__('his_foundation_permission')); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($screens as $screen) { ?>
                            <tr>
                                <td><a href="<?php echo $esc(rateb_app_url((string) ($screen['href'] ?? 'his'))); ?>"><?php echo $esc(__((string) ($screen['label'] ?? ''))); ?></a></td>
                                <td><?php echo $esc((string) ($screen['permission'] ?? '')); ?></td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
            <?php } ?>
        </div>
    </div>
</div>
