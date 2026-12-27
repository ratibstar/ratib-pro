<?php
declare(strict_types=1);

$platform = !empty($platform);
$needsCompany = !empty($needsCompany);
$companies = is_array($companies ?? null) ? $companies : [];
$selectedCompanyId = (int) ($selectedCompanyId ?? 0);
$organization = is_array($organization ?? null) ? $organization : null;
$facilities = is_array($facilities ?? null) ? $facilities : [];
$selected = is_array($selected ?? null) ? $selected : null;
$units = is_array($units ?? null) ? $units : [];
$unitTypeFilter = isset($unitTypeFilter) && is_string($unitTypeFilter) ? $unitTypeFilter : '';
$locationTypes = is_array($locationTypes ?? null) ? $locationTypes : ['clinic', 'unit', 'ward'];
$unitTypes = is_array($unitTypes ?? null) ? $unitTypes : ['department', 'clinic', 'unit', 'ward'];
$hrDepartments = is_array($hrDepartments ?? null) ? $hrDepartments : [];
$users = is_array($users ?? null) ? $users : [];
$assignments = is_array($assignments ?? null) ? $assignments : [];
$blocked = isset($blocked) && is_string($blocked) ? $blocked : null;
$error = isset($error) && is_string($error) ? $error : null;
$saved = !empty($saved);
$canWrite = !empty($canWrite);
$csrf = (string) ($csrf ?? '');
$locale = function_exists('rateb_locale') ? (string) rateb_locale() : 'ar';
$isAr = str_starts_with(strtolower($locale), 'ar');
$esc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$departments = array_values(array_filter($units, static fn (array $unit): bool => ($unit['unit_type'] ?? '') === 'department'));
$locations = array_values(array_filter($units, static fn (array $unit): bool => ($unit['unit_type'] ?? '') !== 'department'));
$listedUnits = $unitTypeFilter === ''
    ? $units
    : array_values(array_filter($units, static fn (array $unit): bool => ($unit['unit_type'] ?? '') === $unitTypeFilter));
$unitLabel = static function (array $unit) use ($isAr): string {
    $name = (string) ($unit['display_name'] ?? $unit['name'] ?? '');
    if ($isAr && ($unit['unit_type'] ?? '') !== 'department' && trim((string) ($unit['name_ar'] ?? '')) !== '') {
        $name = (string) $unit['name_ar'];
    }

    return $name !== '' ? $name : (string) ($unit['code'] ?? '');
};
$facilityBase = rateb_app_url('his/facility');
$facilityQuery = static function (array $query) use ($facilityBase, $platform, $selectedCompanyId): string {
    if ($platform && $selectedCompanyId > 0) {
        $query['company_id'] = $selectedCompanyId;
    }

    return $facilityBase . ($query === [] ? '' : ((str_contains($facilityBase, '?') ? '&' : '?') . http_build_query($query)));
};
?>
<div class="rateb-his-page">
    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <p class="mb-2"><a href="<?php echo $esc(rateb_app_url('his')); ?>"><?php echo $esc(__('his_nav')); ?></a></p>
            <h1 class="h5 mb-2"><?php echo $esc(__('his_nav_facility')); ?></h1>
            <p class="text-muted mb-0"><?php echo $esc(__('his_facility_intro')); ?></p>
        </div>
    </div>

    <?php if ($saved) { ?>
        <div class="alert alert-success"><?php echo $esc(__('his_facility_saved')); ?></div>
    <?php } ?>
    <?php if ($error !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_facility_error_' . $error)); ?></div>
    <?php } ?>
    <?php if ($blocked !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_facility_unavailable')); ?></div>
    <?php } ?>

    <?php if ($platform) { ?>
        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_facility_platform_title')); ?></h2>
                <p class="text-muted"><?php echo $esc(__('his_facility_platform_note')); ?></p>
                <form method="get" action="<?php echo $esc($facilityBase); ?>" class="row g-2 align-items-end">
                    <div class="col-md-4">
                        <label class="form-label" for="his-facility-company"><?php echo $esc(__('his_facility_select_company')); ?></label>
                        <select class="form-select" id="his-facility-company" name="company_id" required>
                            <option value=""><?php echo $esc(__('his_facility_select_company')); ?></option>
                            <?php foreach ($companies as $company) { ?>
                                <option value="<?php echo (int) $company['id']; ?>"<?php echo (int) $company['id'] === $selectedCompanyId ? ' selected' : ''; ?>><?php echo $esc((string) ($company['name'] ?? $company['id'])); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-outline-primary" type="submit"><?php echo $esc(__('his_facility_open_company')); ?></button>
                    </div>
                </form>
            </div>
        </div>
    <?php } ?>
    <?php if ($needsCompany) { ?>
        <div class="alert alert-info"><?php echo $esc(__('his_facility_select_company_hint')); ?></div>
    <?php } else { ?>
        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_facility_erp_branches')); ?></h2>
                <p class="text-muted"><?php echo $esc((string) ($organization['name'] ?? '')); ?></p>
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th><?php echo $esc(__('his_facility_branch')); ?></th>
                                <th><?php echo $esc(__('his_facility_code')); ?></th>
                                <th><?php echo $esc(__('his_facility_status')); ?></th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if ($facilities === []) { ?>
                            <tr><td colspan="4" class="text-muted"><?php echo $esc(__('his_facility_no_branches')); ?></td></tr>
                        <?php } ?>
                        <?php foreach ($facilities as $facility) {
                            $href = $facilityQuery(['branch_id' => (int) $facility['id']]);
                            ?>
                            <tr>
                                <td><?php echo $esc($facility['name'] ?? ''); ?></td>
                                <td><?php echo $esc($facility['code'] ?? ''); ?></td>
                                <td><?php echo $esc($facility['status'] ?? ''); ?></td>
                                <td><a href="<?php echo $esc($href); ?>"><?php echo $esc(__('his_facility_open')); ?></a></td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <?php if ($selected !== null) { ?>
            <div class="rateb-card mb-3">
                <div class="rateb-card-body">
                    <h2 class="h6 mb-2"><?php echo $esc(__('his_facility_departments')); ?>: <?php echo $esc($selected['name'] ?? ''); ?></h2>
                    <p class="text-muted"><?php echo $esc(__('his_facility_department_note')); ?></p>
                    <form method="get" action="<?php echo $esc($facilityBase); ?>" class="row g-2 align-items-end mb-3">
                        <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo (int) $selectedCompanyId; ?>"><?php } ?>
                        <input type="hidden" name="branch_id" value="<?php echo (int) $selected['id']; ?>">
                        <div class="col-md-4">
                            <label class="form-label" for="his-facility-unit-type"><?php echo $esc(__('his_facility_filter_type')); ?></label>
                            <select class="form-select" id="his-facility-unit-type" name="unit_type">
                                <option value=""><?php echo $esc(__('his_facility_filter_all')); ?></option>
                                <?php foreach ($unitTypes as $type) { ?>
                                    <option value="<?php echo $esc((string) $type); ?>"<?php echo $unitTypeFilter === (string) $type ? ' selected' : ''; ?>><?php echo $esc(__('his_facility_type_' . (string) $type)); ?></option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <button class="btn btn-outline-primary" type="submit"><?php echo $esc(__('his_facility_filter')); ?></button>
                        </div>
                    </form>
                    <div class="table-responsive mb-3">
                        <table class="table table-sm">
                            <thead>
                                <tr>
                                    <th><?php echo $esc(__('his_facility_name')); ?></th>
                                    <th><?php echo $esc(__('his_facility_code')); ?></th>
                                    <th><?php echo $esc(__('his_facility_type')); ?></th>
                                    <th><?php echo $esc(__('his_facility_status')); ?></th>
                                    <?php if ($canWrite) { ?><th></th><?php } ?>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if ($listedUnits === []) { ?>
                                <tr><td colspan="5" class="text-muted"><?php echo $esc($units === [] ? __('his_facility_no_units') : __('his_facility_no_units_filtered')); ?></td></tr>
                            <?php } ?>
                            <?php foreach ($listedUnits as $unit) { ?>
                                <tr>
                                    <td><?php echo $esc($unitLabel($unit)); ?></td>
                                    <td><?php echo $esc($unit['code'] ?? ''); ?></td>
                                    <td><?php echo $esc(__('his_facility_type_' . (string) ($unit['unit_type'] ?? ''))); ?></td>
                                    <td><?php echo $esc($unit['status'] ?? ''); ?></td>
                                    <?php if ($canWrite) { ?>
                                        <td>
                                            <?php if (($unit['unit_type'] ?? '') !== 'department') { ?>
                                                <form method="post" action="<?php echo $esc(rateb_app_url('his/facility/location/update')); ?>" class="row g-1 mb-1">
                                                    <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                                                    <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo (int) $selectedCompanyId; ?>"><?php } ?>
                                                    <input type="hidden" name="branch_id" value="<?php echo (int) $selected['id']; ?>">
                                                    <input type="hidden" name="unit_id" value="<?php echo (int) $unit['id']; ?>">
                                                    <div class="col-auto">
                                                        <input class="form-control form-control-sm" name="name" maxlength="150" required value="<?php echo $esc((string) ($unit['name'] ?? '')); ?>" aria-label="<?php echo $esc(__('his_facility_name')); ?>">
                                                    </div>
                                                    <div class="col-auto">
                                                        <input class="form-control form-control-sm" name="name_ar" maxlength="150" value="<?php echo $esc((string) ($unit['name_ar'] ?? '')); ?>" aria-label="<?php echo $esc(__('his_facility_name_ar')); ?>">
                                                    </div>
                                                    <div class="col-auto">
                                                        <button class="btn btn-outline-primary btn-sm" type="submit"><?php echo $esc(__('his_facility_save_name')); ?></button>
                                                    </div>
                                                </form>
                                            <?php } ?>
                                            <form method="post" action="<?php echo $esc(rateb_app_url('his/facility/status')); ?>" class="d-inline">
                                                <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                                                <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo (int) $selectedCompanyId; ?>"><?php } ?>
                                                <input type="hidden" name="branch_id" value="<?php echo (int) $selected['id']; ?>">
                                                <input type="hidden" name="unit_id" value="<?php echo (int) $unit['id']; ?>">
                                                <input type="hidden" name="status" value="<?php echo (($unit['status'] ?? '') === 'active') ? 'inactive' : 'active'; ?>">
                                                <button class="btn btn-outline-secondary btn-sm" type="submit"><?php echo $esc((($unit['status'] ?? '') === 'active') ? __('his_facility_deactivate') : __('his_facility_activate')); ?></button>
                                            </form>
                                        </td>
                                    <?php } ?>
                                </tr>
                            <?php } ?>
                            </tbody>
                        </table>
                    </div>

                    <?php if ($canWrite && (string) ($selected['status'] ?? '') === 'active') { ?>
                        <form method="post" action="<?php echo $esc(rateb_app_url('his/facility/department')); ?>" class="row g-2 mb-3">
                            <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                            <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo (int) $selectedCompanyId; ?>"><?php } ?>
                            <input type="hidden" name="branch_id" value="<?php echo (int) $selected['id']; ?>">
                            <div class="col-md-5">
                                <label class="form-label"><?php echo $esc(__('his_facility_hr_department')); ?></label>
                                <select class="form-select" name="hr_department_id" required>
                                    <option value=""><?php echo $esc(__('his_facility_choose_hr')); ?></option>
                                    <?php foreach ($hrDepartments as $department) { ?>
                                        <option value="<?php echo (int) $department['id']; ?>"><?php echo $esc($department['name'] ?? ''); ?></option>
                                    <?php } ?>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label"><?php echo $esc(__('his_facility_code')); ?></label>
                                <input class="form-control" name="code" maxlength="50" required>
                            </div>
                            <div class="col-md-4 d-flex align-items-end">
                                <button class="btn btn-primary" type="submit"><?php echo $esc(__('his_facility_place_department')); ?></button>
                            </div>
                        </form>
                        <?php if ($hrDepartments === []) { ?>
                            <p class="text-muted"><?php echo $esc(__('his_facility_no_hr')); ?>
                                <a href="<?php echo $esc(rateb_app_url('hrm/departments')); ?>"><?php echo $esc(__('his_facility_open_hr')); ?></a>
                            </p>
                        <?php } ?>

                        <form method="post" action="<?php echo $esc(rateb_app_url('his/facility/location')); ?>" class="row g-2 mb-3">
                            <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                            <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo (int) $selectedCompanyId; ?>"><?php } ?>
                            <input type="hidden" name="branch_id" value="<?php echo (int) $selected['id']; ?>">
                            <div class="col-md-3">
                                <label class="form-label"><?php echo $esc(__('his_facility_parent')); ?></label>
                                <select class="form-select" name="parent_id" required>
                                    <?php foreach ($departments as $department) { ?>
                                        <option value="<?php echo (int) $department['id']; ?>"><?php echo $esc($unitLabel($department)); ?></option>
                                    <?php } ?>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label"><?php echo $esc(__('his_facility_type')); ?></label>
                                <select class="form-select" name="unit_type">
                                    <?php foreach ($locationTypes as $type) { ?>
                                        <option value="<?php echo $esc((string) $type); ?>"><?php echo $esc(__('his_facility_type_' . (string) $type)); ?></option>
                                    <?php } ?>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label"><?php echo $esc(__('his_facility_code')); ?></label>
                                <input class="form-control" name="code" maxlength="50" required>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label"><?php echo $esc(__('his_facility_name')); ?></label>
                                <input class="form-control" name="name" maxlength="150" required>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label"><?php echo $esc(__('his_facility_name_ar')); ?></label>
                                <input class="form-control" name="name_ar" maxlength="150">
                            </div>
                            <div class="col-12">
                                <button class="btn btn-primary" type="submit" <?php echo $departments === [] ? 'disabled' : ''; ?>><?php echo $esc(__('his_facility_add_location')); ?></button>
                            </div>
                        </form>
                    <?php } ?>
                </div>
            </div>

            <div class="rateb-card mb-3">
                <div class="rateb-card-body">
                    <h2 class="h6 mb-2"><?php echo $esc(__('his_facility_assignments')); ?></h2>
                    <p class="text-muted"><?php echo $esc(__('his_facility_assignment_note')); ?></p>
                    <div class="table-responsive mb-3">
                        <table class="table table-sm">
                            <thead>
                                <tr>
                                    <th><?php echo $esc(__('his_facility_user')); ?></th>
                                    <th><?php echo $esc(__('his_facility_branch')); ?></th>
                                    <th><?php echo $esc(__('his_facility_unit')); ?></th>
                                    <?php if ($canWrite) { ?><th></th><?php } ?>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if ($assignments === []) { ?>
                                <tr><td colspan="4" class="text-muted"><?php echo $esc(__('his_facility_no_assignments')); ?></td></tr>
                            <?php } ?>
                            <?php foreach ($assignments as $assignment) {
                                $userLabel = ($assignment['user_name'] ?? '') !== '' && $assignment['user_name'] !== null
                                    ? (string) $assignment['user_name']
                                    : __('his_facility_unknown_user');
                                $unitName = trim((string) ($assignment['unit_name'] ?? ''));
                                $facilityName = trim((string) ($assignment['facility_name'] ?? $selected['name'] ?? ''));
                                ?>
                                <tr>
                                    <td><?php echo $esc($userLabel); ?></td>
                                    <td><?php echo $esc($facilityName !== '' ? $facilityName : __('his_facility_unknown_facility')); ?></td>
                                    <td><?php echo $esc($unitName !== '' ? $unitName : __('his_facility_unknown_unit')); ?></td>
                                    <?php if ($canWrite) { ?>
                                        <td>
                                            <form method="post" action="<?php echo $esc(rateb_app_url('his/facility/assign/update')); ?>" class="row g-1 mb-1">
                                                <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                                                <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo (int) $selectedCompanyId; ?>"><?php } ?>
                                                <input type="hidden" name="branch_id" value="<?php echo (int) $selected['id']; ?>">
                                                <input type="hidden" name="user_id" value="<?php echo (int) $assignment['user_id']; ?>">
                                                <input type="hidden" name="from_unit_id" value="<?php echo (int) $assignment['org_unit_id']; ?>">
                                                <div class="col-auto">
                                                    <select class="form-select form-select-sm" name="unit_id" required aria-label="<?php echo $esc(__('his_facility_unit')); ?>">
                                                        <?php foreach ($units as $unit) { ?>
                                                            <option value="<?php echo (int) $unit['id']; ?>"<?php echo (int) $unit['id'] === (int) $assignment['org_unit_id'] ? ' selected' : ''; ?>><?php echo $esc($unitLabel($unit)); ?></option>
                                                        <?php } ?>
                                                    </select>
                                                </div>
                                                <div class="col-auto">
                                                    <button class="btn btn-outline-primary btn-sm" type="submit"><?php echo $esc(__('his_facility_update_assignment')); ?></button>
                                                </div>
                                            </form>
                                            <form method="post" action="<?php echo $esc(rateb_app_url('his/facility/assign/revoke')); ?>" class="d-inline">
                                                <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                                                <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo (int) $selectedCompanyId; ?>"><?php } ?>
                                                <input type="hidden" name="branch_id" value="<?php echo (int) $selected['id']; ?>">
                                                <input type="hidden" name="user_id" value="<?php echo (int) $assignment['user_id']; ?>">
                                                <input type="hidden" name="unit_id" value="<?php echo (int) $assignment['org_unit_id']; ?>">
                                                <button class="btn btn-outline-secondary btn-sm" type="submit"><?php echo $esc(__('his_facility_revoke_assignment')); ?></button>
                                            </form>
                                        </td>
                                    <?php } ?>
                                </tr>
                            <?php } ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($canWrite && $units !== [] && $users !== []) { ?>
                        <form method="post" action="<?php echo $esc(rateb_app_url('his/facility/assign')); ?>" class="row g-2">
                            <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                            <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo (int) $selectedCompanyId; ?>"><?php } ?>
                            <input type="hidden" name="branch_id" value="<?php echo (int) $selected['id']; ?>">
                            <div class="col-md-5">
                                <label class="form-label"><?php echo $esc(__('his_facility_user')); ?></label>
                                <select class="form-select" name="user_id" required>
                                    <?php foreach ($users as $user) { ?>
                                        <option value="<?php echo (int) $user['id']; ?>"><?php echo $esc($user['name'] ?? ''); ?></option>
                                    <?php } ?>
                                </select>
                            </div>
                            <div class="col-md-5">
                                <label class="form-label"><?php echo $esc(__('his_facility_unit')); ?></label>
                                <select class="form-select" name="unit_id" required>
                                    <?php foreach ($units as $unit) { ?>
                                        <option value="<?php echo (int) $unit['id']; ?>"><?php echo $esc($unitLabel($unit)); ?></option>
                                    <?php } ?>
                                </select>
                            </div>
                            <div class="col-md-2 d-flex align-items-end">
                                <button class="btn btn-primary" type="submit"><?php echo $esc(__('his_facility_assign')); ?></button>
                            </div>
                        </form>
                    <?php } ?>
                    <?php if ($locations === [] && $departments !== []) { ?>
                        <p class="text-muted mt-3 mb-0"><?php echo $esc(__('his_facility_locations_hint')); ?></p>
                    <?php } ?>
                </div>
            </div>
        <?php } ?>
    <?php } ?>
</div>
