<?php
declare(strict_types=1);

$platform = !empty($platform);
$needsCompany = !empty($needsCompany);
$selectedCompanyId = (int) ($selectedCompanyId ?? 0);
$filters = is_array($filters ?? null) ? $filters : [];
$rows = is_array($rows ?? null) ? $rows : [];
$detail = is_array($detail ?? null) ? $detail : null;
$facilities = is_array($facilities ?? null) ? $facilities : [];
$units = is_array($units ?? null) ? $units : [];
$unitNames = is_array($unitNames ?? null) ? $unitNames : [];
$facilityNames = [];
foreach ($facilities as $facility) {
    $facilityNames[(int) ($facility['id'] ?? 0)] = (string) ($facility['name'] ?? '');
}
$categories = is_array($categories ?? null) ? $categories : [];
$blocked = isset($blocked) && is_string($blocked) ? $blocked : null;
$error = isset($error) && is_string($error) ? $error : null;
$saved = !empty($saved);
$csrf = (string) ($csrf ?? '');
$esc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$locale = function_exists('rateb_locale') ? (string) rateb_locale() : 'ar';
$isAr = str_starts_with(strtolower($locale), 'ar');
$base = rateb_app_url('his/master-data');
$companyQuery = ($platform && $selectedCompanyId > 0) ? ['company_id' => $selectedCompanyId] : [];
$join = static function (string $url, array $query) use ($companyQuery): string {
    $query = $companyQuery + $query;

    return $query === [] ? $url : $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
};
$unitLabel = static function (array $unit) use ($facilityNames): string {
    $name = trim((string) ($unit['display_name'] ?? $unit['code'] ?? $unit['id'] ?? ''));
    $facility = trim((string) ($unit['facility_name'] ?? $facilityNames[(int) ($unit['branch_id'] ?? 0)] ?? ''));

    return $facility !== '' ? $facility . ' — ' . $name : $name;
};
$label = static function (array $row) use ($isAr): string {
    $ar = trim((string) ($row['name_ar'] ?? ''));
    if ($isAr && $ar !== '') {
        return $ar;
    }

    return (string) ($row['name'] ?? '');
};
?>
<div class="rateb-his-page">
    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <p class="mb-2"><a href="<?php echo $esc(rateb_app_url('his')); ?>"><?php echo $esc(__('his_nav')); ?></a></p>
            <h1 class="h5 mb-2"><?php echo $esc(__('his_nav_master_data')); ?></h1>
            <p class="text-muted mb-0"><?php echo $esc(__('his_master_intro')); ?></p>
        </div>
    </div>

    <?php if ($saved) { ?>
        <div class="alert alert-success"><?php echo $esc(__('his_master_saved')); ?></div>
    <?php } ?>
    <?php if ($error !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_master_error_' . $error)); ?></div>
    <?php } ?>
    <?php if ($blocked !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_master_unavailable')); ?></div>
    <?php } ?>

    <?php
    $platformAction = $base;
    $platformTitle = __('his_master_platform_title');
    $platformNote = __('his_master_platform_note');
    require __DIR__ . '/platform-company.php';
    ?>
    <?php if (!$needsCompany) { ?>
        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_master_add')); ?></h2>
                <form method="post" action="<?php echo $esc(rateb_app_url('his/master-data/save')); ?>" class="row g-2 align-items-end">
                    <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                    <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_master_category')); ?></label>
                        <select class="form-select" name="category" required>
                            <?php foreach ($categories as $category) { ?>
                                <option value="<?php echo $esc($category); ?>"><?php echo $esc(__('his_master_category_' . $category)); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_master_code')); ?></label>
                        <input class="form-control" name="code" maxlength="40" required>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_master_name')); ?></label>
                        <input class="form-control" name="name" maxlength="150" required>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_master_name_ar')); ?></label>
                        <input class="form-control" name="name_ar" maxlength="150">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_master_facility')); ?></label>
                        <select class="form-select" name="branch_id">
                            <option value="0"><?php echo $esc(__('his_master_tenant_wide')); ?></option>
                            <?php foreach ($facilities as $facility) { ?>
                                <option value="<?php echo (int) $facility['id']; ?>"><?php echo $esc((string) ($facility['name'] ?? $facility['id'])); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_master_department')); ?></label>
                        <select class="form-select" name="org_unit_id">
                            <option value="0"><?php echo $esc(__('his_master_none')); ?></option>
                            <?php foreach ($units as $unit) { ?>
                                <option value="<?php echo (int) $unit['id']; ?>"><?php echo $esc($unitLabel($unit)); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-primary" type="submit"><?php echo $esc(__('his_master_add')); ?></button>
                    </div>
                </form>
                <p class="text-muted small mt-2 mb-0"><?php echo $esc(__('his_master_erp_note')); ?></p>
            </div>
        </div>

        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <form method="get" action="<?php echo $esc($base); ?>" class="row g-2 align-items-end">
                    <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_master_category')); ?></label>
                        <select class="form-select" name="category">
                            <option value=""><?php echo $esc(__('his_master_all')); ?></option>
                            <?php foreach ($categories as $category) { ?>
                                <option value="<?php echo $esc($category); ?>"<?php echo ((string) ($filters['category'] ?? '')) === $category ? ' selected' : ''; ?>><?php echo $esc(__('his_master_category_' . $category)); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_master_facility')); ?></label>
                        <select class="form-select" name="branch_id">
                            <option value="0"><?php echo $esc(__('his_master_all')); ?></option>
                            <?php foreach ($facilities as $facility) { ?>
                                <option value="<?php echo (int) $facility['id']; ?>"<?php echo (int) ($filters['branch_id'] ?? 0) === (int) $facility['id'] ? ' selected' : ''; ?>><?php echo $esc((string) ($facility['name'] ?? $facility['id'])); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_master_status')); ?></label>
                        <select class="form-select" name="status">
                            <option value=""><?php echo $esc(__('his_master_all')); ?></option>
                            <option value="active"<?php echo ((string) ($filters['status'] ?? '')) === 'active' ? ' selected' : ''; ?>><?php echo $esc(__('his_master_status_active')); ?></option>
                            <option value="inactive"<?php echo ((string) ($filters['status'] ?? '')) === 'inactive' ? ' selected' : ''; ?>><?php echo $esc(__('his_master_status_inactive')); ?></option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-outline-primary" type="submit"><?php echo $esc(__('his_master_filter')); ?></button>
                    </div>
                </form>
            </div>
        </div>

        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_master_list')); ?></h2>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead>
                            <tr>
                                <th><?php echo $esc(__('his_master_category')); ?></th>
                                <th><?php echo $esc(__('his_master_code')); ?></th>
                                <th><?php echo $esc(__('his_master_name')); ?></th>
                                <th><?php echo $esc(__('his_master_facility')); ?></th>
                                <th><?php echo $esc(__('his_master_status')); ?></th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if ($rows === []) { ?>
                            <tr><td colspan="6" class="text-muted"><?php echo $esc(__('his_master_empty')); ?></td></tr>
                        <?php } ?>
                        <?php foreach ($rows as $row) { ?>
                            <tr>
                                <td><?php echo $esc(__('his_master_category_' . (string) ($row['category'] ?? ''))); ?></td>
                                <td><?php echo $esc((string) ($row['code'] ?? '')); ?></td>
                                <td><?php echo $esc($label($row)); ?></td>
                                <td><?php
                                    if ($row['branch_id'] === null) {
                                        echo $esc(__('his_master_tenant_wide'));
                                    } else {
                                        $facilityLabel = trim((string) ($facilityNames[(int) $row['branch_id']] ?? ''));
                                        echo $esc($facilityLabel !== '' ? $facilityLabel : __('his_facility_unknown_facility'));
                                    }
                                ?></td>
                                <td><?php echo $esc(__('his_master_status_' . (string) ($row['status'] ?? 'active'))); ?></td>
                                <td><a href="<?php echo $esc($join($base, ['id' => (int) $row['id']])); ?>"><?php echo $esc(__('his_master_edit')); ?></a></td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <?php if ($detail !== null) { ?>
            <div class="rateb-card mb-3">
                <div class="rateb-card-body">
                    <h2 class="h6 mb-2"><?php echo $esc(__('his_master_edit')); ?></h2>
                    <p class="mb-2"><?php echo $esc(__('his_master_code')); ?>: <?php echo $esc((string) ($detail['code'] ?? '')); ?></p>
                    <form method="post" action="<?php echo $esc(rateb_app_url('his/master-data/save')); ?>" class="row g-2 align-items-end">
                        <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                        <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                        <input type="hidden" name="id" value="<?php echo (int) $detail['id']; ?>">
                        <div class="col-md-3">
                            <label class="form-label"><?php echo $esc(__('his_master_name')); ?></label>
                            <input class="form-control" name="name" maxlength="150" required value="<?php echo $esc((string) ($detail['name'] ?? '')); ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label"><?php echo $esc(__('his_master_name_ar')); ?></label>
                            <input class="form-control" name="name_ar" maxlength="150" value="<?php echo $esc((string) ($detail['name_ar'] ?? '')); ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label"><?php echo $esc(__('his_master_department')); ?></label>
                            <select class="form-select" name="org_unit_id">
                                <option value="0"><?php echo $esc(__('his_master_none')); ?></option>
                                <?php foreach ($units as $unit) { ?>
                                    <option value="<?php echo (int) $unit['id']; ?>"<?php echo (int) ($detail['org_unit_id'] ?? 0) === (int) $unit['id'] ? ' selected' : ''; ?>><?php echo $esc((string) ($unit['display_name'] ?? $unit['code'] ?? $unit['id'])); ?></option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <button class="btn btn-primary" type="submit"><?php echo $esc(__('his_master_save')); ?></button>
                        </div>
                    </form>
                    <form method="post" action="<?php echo $esc(rateb_app_url('his/master-data/status')); ?>" class="mt-3">
                        <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                        <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                        <input type="hidden" name="id" value="<?php echo (int) $detail['id']; ?>">
                        <input type="hidden" name="status" value="<?php echo ($detail['status'] ?? '') === 'active' ? 'inactive' : 'active'; ?>">
                        <button class="btn btn-outline-primary btn-sm" type="submit"><?php echo $esc(($detail['status'] ?? '') === 'active' ? __('his_master_deactivate') : __('his_master_activate')); ?></button>
                    </form>
                </div>
            </div>
        <?php } ?>
    <?php } ?>
</div>
