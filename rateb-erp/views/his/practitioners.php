<?php
declare(strict_types=1);

$platform = !empty($platform);
$needsCompany = !empty($needsCompany);
$companies = is_array($companies ?? null) ? $companies : [];
$selectedCompanyId = (int) ($selectedCompanyId ?? 0);
$practitioners = is_array($practitioners ?? null) ? $practitioners : [];
$employees = is_array($employees ?? null) ? $employees : [];
$facilities = is_array($facilities ?? null) ? $facilities : [];
$units = is_array($units ?? null) ? $units : [];
$filters = is_array($filters ?? null) ? $filters : ['q' => '', 'status' => '', 'branch_id' => 0, 'org_unit_id' => 0, 'specialty' => ''];
$blocked = isset($blocked) && is_string($blocked) ? $blocked : null;
$error = isset($error) && is_string($error) ? $error : null;
$saved = !empty($saved);
$csrf = (string) ($csrf ?? '');
$esc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$locale = function_exists('rateb_locale') ? (string) rateb_locale() : 'ar';
$isAr = str_starts_with(strtolower($locale), 'ar');
$base = rateb_app_url('his/practitioners');
$facilityName = [];
foreach ($facilities as $facility) {
    $facilityName[(int) ($facility['id'] ?? 0)] = (string) ($facility['name'] ?? $facility['id'] ?? '');
}
$unitName = [];
$unitsByFacility = [];
foreach ($units as $unit) {
    $unitId = (int) ($unit['id'] ?? 0);
    $branchId = (int) ($unit['branch_id'] ?? 0);
    $label = trim((string) ($unit['display_name'] ?? $unit['name'] ?? ''));
    if ($label === '') {
        $label = (string) ($unit['code'] ?? $unitId);
    }
    $unitName[$unitId] = $label;
    $unitsByFacility[$branchId][] = $unit;
}
$filtered = trim((string) ($filters['q'] ?? '')) !== ''
    || trim((string) ($filters['status'] ?? '')) !== ''
    || (int) ($filters['branch_id'] ?? 0) > 0
    || (int) ($filters['org_unit_id'] ?? 0) > 0
    || trim((string) ($filters['specialty'] ?? '')) !== '';
$specialtyLabel = static function (array $row) use ($isAr): string {
    $ar = trim((string) ($row['specialty_ar'] ?? ''));
    if ($isAr && $ar !== '') {
        return $ar;
    }

    return (string) ($row['specialty'] ?? '');
};
?>
<div class="rateb-his-page" dir="<?php echo $isAr ? 'rtl' : 'ltr'; ?>">
    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <p class="mb-2"><a href="<?php echo $esc(rateb_app_url('his')); ?>"><?php echo $esc(__('his_nav')); ?></a></p>
            <h1 class="h5 mb-2"><?php echo $esc(__('his_nav_practitioners')); ?></h1>
            <p class="text-muted mb-0"><?php echo $esc(__('his_practitioner_intro')); ?></p>
        </div>
    </div>

    <?php if ($saved) { ?>
        <div class="alert alert-success"><?php echo $esc(__('his_practitioner_saved')); ?></div>
    <?php } ?>
    <?php if ($error !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_practitioner_error_' . $error)); ?></div>
    <?php } ?>
    <?php if ($blocked !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_practitioner_unavailable')); ?></div>
    <?php } ?>

    <?php if ($needsCompany) { ?>
        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_practitioner_choose_company')); ?></h2>
                <form method="get" action="<?php echo $esc($base); ?>" class="row g-2 align-items-end">
                    <div class="col-md-6">
                        <label class="form-label" for="his-practitioner-company"><?php echo $esc(__('his_practitioner_company')); ?></label>
                        <select class="form-select" id="his-practitioner-company" name="company_id" required>
                            <option value=""><?php echo $esc(__('his_practitioner_choose_company')); ?></option>
                            <?php foreach ($companies as $company) { ?>
                                <option value="<?php echo (int) $company['id']; ?>"><?php echo $esc((string) ($company['name'] ?? '')); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <button class="btn btn-primary" type="submit"><?php echo $esc(__('his_practitioner_open_company')); ?></button>
                    </div>
                </form>
            </div>
        </div>
    <?php } elseif ($blocked === null) { ?>
        <?php if ($platform) { ?>
            <div class="rateb-card mb-3">
                <div class="rateb-card-body">
                    <form method="get" action="<?php echo $esc($base); ?>" class="row g-2 align-items-end">
                        <div class="col-md-6">
                            <label class="form-label" for="his-practitioner-company"><?php echo $esc(__('his_practitioner_company')); ?></label>
                            <select class="form-select" id="his-practitioner-company" name="company_id" required>
                                <?php foreach ($companies as $company) { ?>
                                    <option value="<?php echo (int) $company['id']; ?>"<?php echo (int) $company['id'] === $selectedCompanyId ? ' selected' : ''; ?>><?php echo $esc((string) ($company['name'] ?? '')); ?></option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <button class="btn btn-outline-primary" type="submit"><?php echo $esc(__('his_practitioner_open_company')); ?></button>
                        </div>
                    </form>
                </div>
            </div>
        <?php } ?>

        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_practitioner_add')); ?></h2>
                <?php if ($employees === []) { ?>
                    <p class="text-muted mb-0" id="his-practitioner-employee-empty"><?php echo $esc(__('his_practitioner_no_employees')); ?></p>
                <?php } else { ?>
                <form method="post" action="<?php echo $esc(rateb_app_url('his/practitioners/save')); ?>" class="row g-2">
                    <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                    <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                    <div class="col-md-4">
                        <label class="form-label" for="his-practitioner-employee"><?php echo $esc(__('his_practitioner_employee')); ?></label>
                        <select class="form-select" id="his-practitioner-employee" name="employee_id" required>
                            <option value=""><?php echo $esc(__('his_practitioner_choose_employee')); ?></option>
                            <?php foreach ($employees as $employee) { ?>
                                <option value="<?php echo (int) $employee['id']; ?>"><?php echo $esc((string) $employee['name'] . ' (' . (string) $employee['employee_code'] . ')'); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="his-practitioner-license"><?php echo $esc(__('his_practitioner_license')); ?></label>
                        <input class="form-control" id="his-practitioner-license" name="license_no" maxlength="40" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="his-practitioner-specialty"><?php echo $esc(__('his_practitioner_specialty')); ?></label>
                        <input class="form-control" id="his-practitioner-specialty" name="specialty" maxlength="120" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="his-practitioner-specialty-ar"><?php echo $esc(__('his_practitioner_specialty_ar')); ?></label>
                        <input class="form-control" id="his-practitioner-specialty-ar" name="specialty_ar" maxlength="120">
                    </div>
                    <div class="col-12">
                        <span class="form-label d-block"><?php echo $esc(__('his_practitioner_facilities')); ?></span>
                        <?php foreach ($facilities as $facility) { ?>
                            <label class="form-check form-check-inline">
                                <input class="form-check-input" type="checkbox" name="branch_ids[]" value="<?php echo (int) $facility['id']; ?>">
                                <span class="form-check-label"><?php echo $esc((string) ($facility['name'] ?? '')); ?></span>
                            </label>
                        <?php } ?>
                    </div>
                    <div class="col-12">
                        <span class="form-label d-block"><?php echo $esc(__('his_practitioner_units')); ?></span>
                        <?php if ($units === []) { ?>
                            <p class="text-muted mb-0"><?php echo $esc(__('his_practitioner_no_units')); ?></p>
                        <?php } ?>
                        <?php foreach ($units as $unit) { ?>
                            <?php if ((string) ($unit['status'] ?? '') !== 'active') { continue; } ?>
                            <label class="form-check form-check-inline">
                                <input class="form-check-input" type="checkbox" name="org_unit_ids[]" value="<?php echo (int) $unit['id']; ?>">
                                <span class="form-check-label"><?php echo $esc(($facilityName[(int) ($unit['branch_id'] ?? 0)] ?? '') . ' / ' . ($unitName[(int) ($unit['id'] ?? 0)] ?? '')); ?></span>
                            </label>
                        <?php } ?>
                    </div>
                    <div class="col-12">
                        <button class="btn btn-primary" type="submit"><?php echo $esc(__('his_practitioner_save')); ?></button>
                    </div>
                </form>
                <?php } ?>
            </div>
        </div>

        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_practitioner_search')); ?></h2>
                <form method="get" action="<?php echo $esc($base); ?>" class="row g-2 align-items-end" id="his-practitioner-filters">
                    <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                    <div class="col-md-3">
                        <label class="form-label" for="his-practitioner-q"><?php echo $esc(__('his_practitioner_search_query')); ?></label>
                        <input class="form-control" id="his-practitioner-q" name="q" value="<?php echo $esc((string) ($filters['q'] ?? '')); ?>" maxlength="120">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="his-practitioner-status"><?php echo $esc(__('his_practitioner_status')); ?></label>
                        <select class="form-select" id="his-practitioner-status" name="status">
                            <option value=""><?php echo $esc(__('his_practitioner_status_any')); ?></option>
                            <option value="active"<?php echo ((string) ($filters['status'] ?? '')) === 'active' ? ' selected' : ''; ?>><?php echo $esc(__('his_practitioner_status_active')); ?></option>
                            <option value="inactive"<?php echo ((string) ($filters['status'] ?? '')) === 'inactive' ? ' selected' : ''; ?>><?php echo $esc(__('his_practitioner_status_inactive')); ?></option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="his-practitioner-facility"><?php echo $esc(__('his_practitioner_facilities')); ?></label>
                        <select class="form-select" id="his-practitioner-facility" name="branch_id">
                            <option value=""><?php echo $esc(__('his_practitioner_facility_any')); ?></option>
                            <?php foreach ($facilities as $facility) { ?>
                                <option value="<?php echo (int) $facility['id']; ?>"<?php echo (int) ($filters['branch_id'] ?? 0) === (int) $facility['id'] ? ' selected' : ''; ?>><?php echo $esc((string) ($facility['name'] ?? '')); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="his-practitioner-unit"><?php echo $esc(__('his_practitioner_units')); ?></label>
                        <select class="form-select" id="his-practitioner-unit" name="org_unit_id">
                            <option value=""><?php echo $esc(__('his_practitioner_unit_any')); ?></option>
                            <?php foreach ($units as $unit) { ?>
                                <option value="<?php echo (int) $unit['id']; ?>"<?php echo (int) ($filters['org_unit_id'] ?? 0) === (int) $unit['id'] ? ' selected' : ''; ?>><?php echo $esc($unitName[(int) ($unit['id'] ?? 0)] ?? ''); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="his-practitioner-specialty-filter"><?php echo $esc(__('his_practitioner_specialty')); ?></label>
                        <input class="form-control" id="his-practitioner-specialty-filter" name="specialty" value="<?php echo $esc((string) ($filters['specialty'] ?? '')); ?>" maxlength="120">
                    </div>
                    <div class="col-md-1">
                        <button class="btn btn-outline-primary" type="submit"><?php echo $esc(__('his_practitioner_apply_filters')); ?></button>
                    </div>
                </form>
            </div>
        </div>

        <div class="rateb-card">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_practitioner_list')); ?></h2>
                <?php if ($practitioners === []) { ?>
                    <p class="text-muted mb-0" id="his-practitioner-empty"><?php echo $esc($filtered ? __('his_practitioner_no_matches') : __('his_practitioner_empty')); ?></p>
                <?php } else { ?>
                <div class="table-responsive">
                    <table class="table table-sm align-middle">
                        <thead>
                            <tr>
                                <th><?php echo $esc(__('his_practitioner_employee')); ?></th>
                                <th><?php echo $esc(__('his_practitioner_license')); ?></th>
                                <th><?php echo $esc(__('his_practitioner_specialty')); ?></th>
                                <th><?php echo $esc(__('his_practitioner_facilities')); ?></th>
                                <th><?php echo $esc(__('his_practitioner_units')); ?></th>
                                <th><?php echo $esc(__('his_practitioner_status')); ?></th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($practitioners as $row) { ?>
                            <tr>
                                <td><?php echo $esc((string) ($row['employee_name'] ?? '') . ' (' . (string) ($row['employee_code'] ?? '') . ')'); ?></td>
                                <td><?php echo $esc((string) ($row['license_no'] ?? '')); ?></td>
                                <td><?php echo $esc($specialtyLabel($row)); ?></td>
                                <td>
                                    <?php
                                    $names = [];
                                    foreach ((array) ($row['branch_ids'] ?? []) as $branchId) {
                                        $names[] = $facilityName[(int) $branchId] ?? (string) $branchId;
                                    }
                                    echo $esc(implode(', ', $names));
                                    ?>
                                </td>
                                <td>
                                    <?php
                                    $unitLabels = [];
                                    foreach ((array) ($row['org_unit_ids'] ?? []) as $unitId) {
                                        $unitLabels[] = $unitName[(int) $unitId] ?? (string) $unitId;
                                    }
                                    echo $esc($unitLabels === [] ? __('his_practitioner_no_unit_assignment') : implode(', ', $unitLabels));
                                    ?>
                                </td>
                                <td><?php echo $esc(__('his_practitioner_status_' . (string) ($row['status'] ?? 'inactive'))); ?></td>
                                <td>
                                    <form method="post" action="<?php echo $esc(rateb_app_url('his/practitioners/status')); ?>" class="d-inline">
                                        <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                                        <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                                        <input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>">
                                        <input type="hidden" name="status" value="<?php echo ((string) ($row['status'] ?? '')) === 'active' ? 'inactive' : 'active'; ?>">
                                        <button class="btn btn-outline-secondary btn-sm" type="submit"><?php echo $esc(((string) ($row['status'] ?? '')) === 'active' ? __('his_practitioner_deactivate') : __('his_practitioner_activate')); ?></button>
                                    </form>
                                </td>
                            </tr>
                            <tr>
                                <td colspan="7">
                                    <form method="post" action="<?php echo $esc(rateb_app_url('his/practitioners/save')); ?>" class="row g-2 align-items-end">
                                        <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                                        <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                                        <input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>">
                                        <div class="col-md-2">
                                            <label class="form-label"><?php echo $esc(__('his_practitioner_license')); ?></label>
                                            <input class="form-control" name="license_no" maxlength="40" value="<?php echo $esc((string) ($row['license_no'] ?? '')); ?>" required>
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label"><?php echo $esc(__('his_practitioner_specialty')); ?></label>
                                            <input class="form-control" name="specialty" maxlength="120" value="<?php echo $esc((string) ($row['specialty'] ?? '')); ?>" required>
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label"><?php echo $esc(__('his_practitioner_specialty_ar')); ?></label>
                                            <input class="form-control" name="specialty_ar" maxlength="120" value="<?php echo $esc((string) ($row['specialty_ar'] ?? '')); ?>">
                                        </div>
                                        <div class="col-md-4">
                                            <?php foreach ($facilities as $facility) { ?>
                                                <label class="form-check form-check-inline">
                                                    <input class="form-check-input" type="checkbox" name="branch_ids[]" value="<?php echo (int) $facility['id']; ?>"<?php echo in_array((int) $facility['id'], array_map('intval', (array) ($row['branch_ids'] ?? [])), true) ? ' checked' : ''; ?>>
                                                    <span class="form-check-label"><?php echo $esc((string) ($facility['name'] ?? '')); ?></span>
                                                </label>
                                            <?php } ?>
                                        </div>
                                        <div class="col-12">
                                            <button class="btn btn-outline-primary btn-sm" type="submit"><?php echo $esc(__('his_practitioner_update')); ?></button>
                                        </div>
                                    </form>
                                    <div class="mt-2" id="his-practitioner-assignments-<?php echo (int) $row['id']; ?>">
                                        <p class="mb-1"><?php echo $esc(__('his_practitioner_assignments')); ?></p>
                                        <?php foreach ((array) ($row['branch_ids'] ?? []) as $branchId) { ?>
                                            <form method="post" action="<?php echo $esc(rateb_app_url('his/practitioners/revoke-facility')); ?>" class="d-inline">
                                                <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                                                <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                                                <input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>">
                                                <input type="hidden" name="branch_id" value="<?php echo (int) $branchId; ?>">
                                                <button class="btn btn-outline-secondary btn-sm" type="submit"><?php echo $esc(__('his_practitioner_revoke_facility') . ': ' . ($facilityName[(int) $branchId] ?? (string) $branchId)); ?></button>
                                            </form>
                                        <?php } ?>
                                        <form method="post" action="<?php echo $esc(rateb_app_url('his/practitioners/assign-facility')); ?>" class="row g-2 align-items-end mt-1">
                                            <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                                            <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                                            <input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>">
                                            <div class="col-md-4">
                                                <select class="form-select form-select-sm" name="branch_id" required>
                                                    <option value=""><?php echo $esc(__('his_practitioner_choose_facility')); ?></option>
                                                    <?php foreach ($facilities as $facility) { ?>
                                                        <?php if (in_array((int) $facility['id'], array_map('intval', (array) ($row['branch_ids'] ?? [])), true)) { continue; } ?>
                                                        <option value="<?php echo (int) $facility['id']; ?>"><?php echo $esc((string) ($facility['name'] ?? '')); ?></option>
                                                    <?php } ?>
                                                </select>
                                            </div>
                                            <div class="col-md-3">
                                                <button class="btn btn-outline-primary btn-sm" type="submit"><?php echo $esc(__('his_practitioner_assign_facility')); ?></button>
                                            </div>
                                        </form>
                                        <?php foreach ((array) ($row['org_unit_ids'] ?? []) as $unitId) { ?>
                                            <form method="post" action="<?php echo $esc(rateb_app_url('his/practitioners/revoke-unit')); ?>" class="d-inline">
                                                <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                                                <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                                                <input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>">
                                                <input type="hidden" name="org_unit_id" value="<?php echo (int) $unitId; ?>">
                                                <button class="btn btn-outline-secondary btn-sm" type="submit"><?php echo $esc(__('his_practitioner_revoke_unit') . ': ' . ($unitName[(int) $unitId] ?? (string) $unitId)); ?></button>
                                            </form>
                                        <?php } ?>
                                        <form method="post" action="<?php echo $esc(rateb_app_url('his/practitioners/assign-unit')); ?>" class="row g-2 align-items-end mt-1">
                                            <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                                            <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                                            <input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>">
                                            <div class="col-md-4">
                                                <select class="form-select form-select-sm" name="org_unit_id" required>
                                                    <option value=""><?php echo $esc(__('his_practitioner_choose_unit')); ?></option>
                                                    <?php foreach ($units as $unit) { ?>
                                                        <?php
                                                        if ((string) ($unit['status'] ?? '') !== 'active') {
                                                            continue;
                                                        }
                                                        if (!in_array((int) ($unit['branch_id'] ?? 0), array_map('intval', (array) ($row['branch_ids'] ?? [])), true)) {
                                                            continue;
                                                        }
                                                        if (in_array((int) $unit['id'], array_map('intval', (array) ($row['org_unit_ids'] ?? [])), true)) {
                                                            continue;
                                                        }
                                                        ?>
                                                        <option value="<?php echo (int) $unit['id']; ?>"><?php echo $esc(($facilityName[(int) ($unit['branch_id'] ?? 0)] ?? '') . ' / ' . ($unitName[(int) ($unit['id'] ?? 0)] ?? '')); ?></option>
                                                    <?php } ?>
                                                </select>
                                            </div>
                                            <div class="col-md-3">
                                                <button class="btn btn-outline-primary btn-sm" type="submit"><?php echo $esc(__('his_practitioner_assign_unit')); ?></button>
                                            </div>
                                        </form>
                                    </div>
                                </td>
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
