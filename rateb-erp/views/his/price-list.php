<?php
declare(strict_types=1);

$platform = !empty($platform);
$needsCompany = !empty($needsCompany);
$selectedCompanyId = (int) ($selectedCompanyId ?? 0);
$filters = is_array($filters ?? null) ? $filters : [];
$rows = is_array($rows ?? null) ? $rows : [];
$services = is_array($services ?? null) ? $services : [];
$facilities = is_array($facilities ?? null) ? $facilities : [];
$payerClasses = is_array($payerClasses ?? null) ? $payerClasses : [];
$canManage = !empty($canManage);
$blocked = isset($blocked) && is_string($blocked) ? $blocked : null;
$error = isset($error) && is_string($error) ? $error : null;
$saved = !empty($saved);
$csrf = (string) ($csrf ?? '');
$esc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$locale = function_exists('rateb_locale') ? (string) rateb_locale() : 'ar';
$isAr = str_starts_with(strtolower($locale), 'ar');
$base = rateb_app_url('his/price-list');
$facilityNames = [];
foreach ($facilities as $facility) {
    $facilityNames[(int) ($facility['id'] ?? 0)] = (string) ($facility['name'] ?? '');
}
$serviceLabel = static function (array $row) use ($isAr): string {
    $ar = trim((string) ($row['service_name_ar'] ?? $row['name_ar'] ?? ''));
    if ($isAr && $ar !== '') {
        return $ar;
    }

    return (string) ($row['service_name'] ?? $row['name'] ?? '');
};
$amount = static function (mixed $cents): string {
    return number_format(((int) $cents) / 100, 2, '.', '');
};
?>
<div class="rateb-his-page">
    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <p class="mb-2"><a href="<?php echo $esc(rateb_app_url('his')); ?>"><?php echo $esc(__('his_nav')); ?></a></p>
            <h1 class="h5 mb-2"><?php echo $esc(__('his_nav_price_list')); ?></h1>
            <p class="text-muted mb-0"><?php echo $esc(__('his_price_intro')); ?></p>
        </div>
    </div>

    <?php if ($saved) { ?>
        <div class="alert alert-success"><?php echo $esc(__('his_price_saved')); ?></div>
    <?php } ?>
    <?php if ($error !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_price_error_' . $error)); ?></div>
    <?php } ?>
    <?php if ($blocked !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_price_unavailable')); ?></div>
    <?php } ?>

    <?php
    $platformAction = $base;
    $platformTitle = __('his_price_platform_title');
    $platformNote = __('his_price_platform_note');
    require __DIR__ . '/platform-company.php';
    ?>
    <?php if (!$needsCompany) { ?>
        <?php if ($canManage) { ?>
        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_price_add')); ?></h2>
                <form method="post" action="<?php echo $esc(rateb_app_url('his/price-list/save')); ?>" class="row g-2 align-items-end">
                    <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                    <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_price_facility')); ?></label>
                        <select class="form-select" name="branch_id" required>
                            <option value=""><?php echo $esc(__('his_price_facility')); ?></option>
                            <?php foreach ($facilities as $facility) { ?>
                                <option value="<?php echo (int) $facility['id']; ?>"><?php echo $esc((string) ($facility['name'] ?? $facility['id'])); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_price_service')); ?></label>
                        <select class="form-select" name="service_id" required>
                            <option value=""><?php echo $esc(__('his_price_service')); ?></option>
                            <?php foreach ($services as $service) { ?>
                                <option value="<?php echo (int) $service['id']; ?>"><?php echo $esc((string) ($service['code'] ?? '') . ' — ' . $serviceLabel($service)); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_price_payer')); ?></label>
                        <select class="form-select" name="payer_class" required>
                            <?php foreach ($payerClasses as $payer) { ?>
                                <option value="<?php echo $esc($payer); ?>"><?php echo $esc(__('his_price_payer_' . $payer)); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_price_amount')); ?></label>
                        <input class="form-control" name="amount" inputmode="decimal" required>
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-primary" type="submit"><?php echo $esc(__('his_price_save')); ?></button>
                    </div>
                </form>
                <p class="text-muted mt-2 mb-0"><?php echo $esc(__('his_price_tax_note')); ?></p>
            </div>
        </div>
        <?php } ?>

        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <form method="get" action="<?php echo $esc($base); ?>" class="row g-2 align-items-end mb-3">
                    <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_price_facility')); ?></label>
                        <select class="form-select" name="branch_id">
                            <option value="0"><?php echo $esc(__('his_price_all')); ?></option>
                            <?php foreach ($facilities as $facility) { ?>
                                <option value="<?php echo (int) $facility['id']; ?>"<?php echo ((int) ($filters['branch_id'] ?? 0) === (int) $facility['id']) ? ' selected' : ''; ?>><?php echo $esc((string) ($facility['name'] ?? $facility['id'])); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_price_payer')); ?></label>
                        <select class="form-select" name="payer_class">
                            <option value=""><?php echo $esc(__('his_price_all')); ?></option>
                            <?php foreach ($payerClasses as $payer) { ?>
                                <option value="<?php echo $esc($payer); ?>"<?php echo (($filters['payer_class'] ?? '') === $payer) ? ' selected' : ''; ?>><?php echo $esc(__('his_price_payer_' . $payer)); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-outline-primary" type="submit"><?php echo $esc(__('his_price_filter')); ?></button>
                    </div>
                </form>
                <h2 class="h6 mb-2"><?php echo $esc(__('his_price_list')); ?></h2>
                <?php if ($rows === []) { ?>
                    <p class="text-muted mb-0"><?php echo $esc(__('his_price_empty')); ?></p>
                <?php } else { ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle">
                            <thead>
                                <tr>
                                    <th><?php echo $esc(__('his_price_facility')); ?></th>
                                    <th><?php echo $esc(__('his_price_service')); ?></th>
                                    <th><?php echo $esc(__('his_price_payer')); ?></th>
                                    <th><?php echo $esc(__('his_price_amount')); ?></th>
                                    <th><?php echo $esc(__('his_price_status')); ?></th>
                                    <?php if ($canManage) { ?><th></th><?php } ?>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($rows as $row) { ?>
                                <tr>
                                    <td><?php echo $esc($facilityNames[(int) ($row['branch_id'] ?? 0)] ?? (string) ($row['branch_id'] ?? '')); ?></td>
                                    <td><?php echo $esc((string) ($row['service_code'] ?? '') . ' — ' . $serviceLabel($row)); ?></td>
                                    <td><?php echo $esc(__('his_price_payer_' . (string) ($row['payer_class'] ?? ''))); ?></td>
                                    <td><?php echo $esc($amount($row['amount_cents'] ?? 0) . ' ' . (string) ($row['currency'] ?? 'SAR')); ?></td>
                                    <td><?php echo $esc(__('his_price_status_' . (string) ($row['status'] ?? 'active'))); ?></td>
                                    <?php if ($canManage) { ?>
                                    <td>
                                        <form method="post" action="<?php echo $esc(rateb_app_url('his/price-list/status')); ?>" class="d-inline">
                                            <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                                            <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                                            <input type="hidden" name="id" value="<?php echo (int) ($row['id'] ?? 0); ?>">
                                            <?php $next = ((string) ($row['status'] ?? '') === 'active') ? 'inactive' : 'active'; ?>
                                            <input type="hidden" name="status" value="<?php echo $esc($next); ?>">
                                            <button class="btn btn-sm btn-outline-secondary" type="submit"><?php echo $esc($next === 'inactive' ? __('his_price_deactivate') : __('his_price_activate')); ?></button>
                                        </form>
                                    </td>
                                    <?php } ?>
                                </tr>
                            <?php } ?>
                            </tbody>
                        </table>
                    </div>
                <?php } ?>
            </div>
        </div>
    <?php } ?>
</div>
