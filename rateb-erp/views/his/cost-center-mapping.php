<?php
declare(strict_types=1);

$platform = !empty($platform);
$needsCompany = !empty($needsCompany);
$companies = is_array($companies ?? null) ? $companies : [];
$selectedCompanyId = (int) ($selectedCompanyId ?? 0);
$filters = is_array($filters ?? null) ? $filters : [];
$rows = is_array($rows ?? null) ? $rows : [];
$detail = is_array($detail ?? null) ? $detail : null;
$facilities = is_array($facilities ?? null) ? $facilities : [];
$units = is_array($units ?? null) ? $units : [];
$costCenters = is_array($costCenters ?? null) ? $costCenters : [];
$canManage = !empty($canManage);
$blocked = isset($blocked) && is_string($blocked) ? $blocked : null;
$error = isset($error) && is_string($error) ? $error : null;
$saved = !empty($saved);
$csrf = (string) ($csrf ?? '');
$basePath = isset($basePath) && is_string($basePath) && $basePath !== '' ? $basePath : 'his/cost-center-mapping';
$esc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$locale = function_exists('rateb_locale') ? (string) rateb_locale() : 'ar';
$isAr = str_starts_with(strtolower($locale), 'ar');
$base = rateb_app_url($basePath);
$companyQuery = $platform && $selectedCompanyId > 0 ? 'company_id=' . $selectedCompanyId : '';
$withCompany = static function (string $url) use ($companyQuery): string {
    if ($companyQuery === '') {
        return $url;
    }

    return $url . (str_contains($url, '?') ? '&' : '?') . $companyQuery;
};
$label = static function (array $row, string $en, string $ar) use ($isAr): string {
    $arabic = trim((string) ($row[$ar] ?? ''));
    if ($isAr && $arabic !== '') {
        return $arabic;
    }

    return (string) ($row[$en] ?? '');
};
?>
<div class="rateb-his-page">
    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <p class="mb-2"><a href="<?php echo $esc(rateb_app_url('his')); ?>"><?php echo $esc(__('his_nav')); ?></a></p>
            <h1 class="h5 mb-2"><?php echo $esc(__('his_nav_cost_center_mapping')); ?></h1>
            <p class="text-muted mb-0"><?php echo $esc(__('his_cc_map_intro')); ?></p>
        </div>
    </div>

    <?php if ($saved) { ?>
        <div class="alert alert-success"><?php echo $esc(__('his_cc_map_saved')); ?></div>
    <?php } ?>
    <?php if ($error !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_cc_map_error_' . $error)); ?></div>
    <?php } ?>
    <?php if ($blocked !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_cc_map_unavailable')); ?></div>
    <?php } ?>

    <?php if ($platform) { ?>
        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_cc_map_platform_title')); ?></h2>
                <p class="text-muted"><?php echo $esc(__('his_cc_map_platform_note')); ?></p>
                <form method="get" action="<?php echo $esc($base); ?>" class="row g-2 align-items-end">
                    <div class="col-md-4">
                        <label class="form-label" for="his-cc-map-company"><?php echo $esc(__('his_cc_map_company')); ?></label>
                        <select class="form-select" id="his-cc-map-company" name="company_id" required>
                            <option value=""><?php echo $esc(__('his_cc_map_select_company')); ?></option>
                            <?php foreach ($companies as $company) { ?>
                                <option value="<?php echo (int) $company['id']; ?>"<?php echo (int) $company['id'] === $selectedCompanyId ? ' selected' : ''; ?>><?php echo $esc((string) ($company['name'] ?? $company['id'])); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-outline-primary" type="submit"><?php echo $esc(__('his_cc_map_open_company')); ?></button>
                    </div>
                </form>
            </div>
        </div>
    <?php } ?>
    <?php if ($needsCompany) { ?>
        <div class="alert alert-info"><?php echo $esc(__('his_cc_map_select_company_hint')); ?></div>
    <?php } else { ?>
        <?php if ($canManage) { ?>
        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_cc_map_add')); ?></h2>
                <form method="post" action="<?php echo $esc(rateb_app_url($basePath . '/save')); ?>" class="row g-2 align-items-end">
                    <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                    <input type="hidden" name="company_id" value="<?php echo (int) $selectedCompanyId; ?>">
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_cc_map_facility')); ?></label>
                        <select class="form-select" name="branch_id" required>
                            <option value=""><?php echo $esc(__('his_cc_map_choose')); ?></option>
                            <?php foreach ($facilities as $facility) { ?>
                                <option value="<?php echo (int) $facility['id']; ?>"><?php echo $esc((string) ($facility['name'] ?? $facility['id'])); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_cc_map_unit')); ?></label>
                        <select class="form-select" name="org_unit_id" required>
                            <option value=""><?php echo $esc(__('his_cc_map_choose')); ?></option>
                            <?php foreach ($units as $unit) { ?>
                                <option value="<?php echo (int) $unit['id']; ?>"><?php echo $esc((string) ($unit['display_name'] ?? $unit['code'] ?? $unit['id'])); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('cost_center')); ?></label>
                        <select class="form-select" name="cost_center_id" required>
                            <option value=""><?php echo $esc(__('his_cc_map_choose')); ?></option>
                            <?php foreach ($costCenters as $center) { ?>
                                <option value="<?php echo (int) $center['id']; ?>"><?php echo $esc($label($center, 'name', 'name_ar') . ' (' . (string) ($center['code'] ?? '') . ')'); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-primary" type="submit"><?php echo $esc(__('his_cc_map_add')); ?></button>
                    </div>
                </form>
                <p class="text-muted small mt-2 mb-0"><?php echo $esc(__('his_cc_map_note')); ?></p>
            </div>
        </div>
        <?php } ?>

        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <form method="get" action="<?php echo $esc($base); ?>" class="row g-2 align-items-end">
                    <?php if ($platform) { ?>
                        <input type="hidden" name="company_id" value="<?php echo (int) $selectedCompanyId; ?>">
                    <?php } ?>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_cc_map_facility')); ?></label>
                        <select class="form-select" name="branch_id">
                            <option value="0"><?php echo $esc(__('his_cc_map_all')); ?></option>
                            <?php foreach ($facilities as $facility) { ?>
                                <option value="<?php echo (int) $facility['id']; ?>"<?php echo (int) ($filters['branch_id'] ?? 0) === (int) $facility['id'] ? ' selected' : ''; ?>><?php echo $esc((string) ($facility['name'] ?? $facility['id'])); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_cc_map_status')); ?></label>
                        <select class="form-select" name="status">
                            <option value=""><?php echo $esc(__('his_cc_map_all')); ?></option>
                            <option value="active"<?php echo ((string) ($filters['status'] ?? '')) === 'active' ? ' selected' : ''; ?>><?php echo $esc(__('his_cc_map_status_active')); ?></option>
                            <option value="inactive"<?php echo ((string) ($filters['status'] ?? '')) === 'inactive' ? ' selected' : ''; ?>><?php echo $esc(__('his_cc_map_status_inactive')); ?></option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-outline-primary" type="submit"><?php echo $esc(__('his_cc_map_filter')); ?></button>
                    </div>
                </form>
            </div>
        </div>

        <div class="rateb-card mb-3">
            <div class="rateb-card-header"><?php echo $esc(__('his_cc_map_list')); ?></div>
            <div class="rateb-card-body p-0">
                <table class="table rateb-table mb-0">
                    <thead>
                    <tr>
                        <th><?php echo $esc(__('his_cc_map_facility')); ?></th>
                        <th><?php echo $esc(__('his_cc_map_unit')); ?></th>
                        <th><?php echo $esc(__('cost_center')); ?></th>
                        <th><?php echo $esc(__('his_cc_map_status')); ?></th>
                        <th></th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if ($rows === []) { ?>
                        <tr><td colspan="5" class="text-center text-muted py-4"><?php echo $esc(__('his_cc_map_empty')); ?></td></tr>
                    <?php } else { foreach ($rows as $row) { ?>
                        <tr>
                            <td><?php echo $esc((string) ($row['facility_name'] ?? $row['branch_id'])); ?></td>
                            <td><?php echo $esc($label($row, 'unit_name', 'unit_name_ar') !== '' ? $label($row, 'unit_name', 'unit_name_ar') : (string) ($row['unit_code'] ?? $row['org_unit_id'])); ?></td>
                            <td><?php echo $esc($label($row, 'cost_center_name', 'cost_center_name_ar') . ' (' . (string) ($row['cost_center_code'] ?? '') . ')'); ?></td>
                            <td><?php echo $esc(__('his_cc_map_status_' . (string) ($row['status'] ?? 'inactive'))); ?></td>
                            <td><a href="<?php echo $esc($withCompany($base . '?id=' . (int) $row['id'])); ?>"><?php echo $esc(__('his_cc_map_edit')); ?></a></td>
                        </tr>
                    <?php } } ?>
                    </tbody>
                </table>
            </div>
        </div>

        <?php if ($detail !== null) { ?>
        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_cc_map_edit')); ?></h2>
                <?php if ($canManage) { ?>
                <form method="post" action="<?php echo $esc(rateb_app_url($basePath . '/save')); ?>" class="row g-2 align-items-end">
                    <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                    <input type="hidden" name="company_id" value="<?php echo (int) $selectedCompanyId; ?>">
                    <input type="hidden" name="id" value="<?php echo (int) $detail['id']; ?>">
                    <input type="hidden" name="branch_id" value="<?php echo (int) $detail['branch_id']; ?>">
                    <input type="hidden" name="facility_id" value="<?php echo (int) $detail['facility_id']; ?>">
                    <div class="col-md-4">
                        <label class="form-label"><?php echo $esc(__('his_cc_map_unit')); ?></label>
                        <select class="form-select" name="org_unit_id" required>
                            <?php foreach ($units as $unit) { ?>
                                <option value="<?php echo (int) $unit['id']; ?>"<?php echo (int) $unit['id'] === (int) $detail['org_unit_id'] ? ' selected' : ''; ?>><?php echo $esc((string) ($unit['display_name'] ?? $unit['code'] ?? $unit['id'])); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label"><?php echo $esc(__('cost_center')); ?></label>
                        <select class="form-select" name="cost_center_id" required>
                            <?php foreach ($costCenters as $center) { ?>
                                <option value="<?php echo (int) $center['id']; ?>"<?php echo (int) $center['id'] === (int) $detail['cost_center_id'] ? ' selected' : ''; ?>><?php echo $esc($label($center, 'name', 'name_ar') . ' (' . (string) ($center['code'] ?? '') . ')'); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-primary" type="submit"><?php echo $esc(__('his_cc_map_save')); ?></button>
                    </div>
                </form>
                <form method="post" action="<?php echo $esc(rateb_app_url($basePath . '/status')); ?>" class="mt-3">
                    <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                    <input type="hidden" name="company_id" value="<?php echo (int) $selectedCompanyId; ?>">
                    <input type="hidden" name="id" value="<?php echo (int) $detail['id']; ?>">
                    <input type="hidden" name="status" value="<?php echo ((string) $detail['status'] === 'active') ? 'inactive' : 'active'; ?>">
                    <button class="btn btn-outline-secondary" type="submit"><?php echo $esc(((string) $detail['status'] === 'active') ? __('his_cc_map_deactivate') : __('his_cc_map_activate')); ?></button>
                </form>
                <?php } else { ?>
                    <p class="mb-0"><?php echo $esc($label($detail, 'cost_center_name', 'cost_center_name_ar')); ?></p>
                <?php } ?>
            </div>
        </div>
        <?php } ?>
    <?php } ?>
</div>
