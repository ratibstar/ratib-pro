<?php
declare(strict_types=1);

$platform = !empty($platform);
$needsCompany = !empty($needsCompany);
$companies = is_array($companies ?? null) ? $companies : [];
$selectedCompanyId = (int) ($selectedCompanyId ?? 0);
$overview = is_array($overview ?? null) ? $overview : [];
$employees = is_array($overview['employees'] ?? null) ? $overview['employees'] : [];
$practitioners = is_array($overview['practitioners'] ?? null) ? $overview['practitioners'] : [];
$assignments = is_array($overview['assignments'] ?? null) ? $overview['assignments'] : [];
$counts = is_array($overview['counts'] ?? null) ? $overview['counts'] : ['employees' => 0, 'practitioners' => 0, 'assignments' => 0];
$blocked = isset($blocked) && is_string($blocked) ? $blocked : null;
$esc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$locale = function_exists('rateb_locale') ? (string) rateb_locale() : 'ar';
$isAr = str_starts_with(strtolower($locale), 'ar');
$base = rateb_app_url('his/workforce');
$statusLabel = static function (string $status): string {
    $key = 'his_workforce_status_' . $status;
    $label = __($key);

    return $label === $key ? $status : $label;
};
$specialtyLabel = static function (array $row) use ($isAr): string {
    $ar = trim((string) ($row['specialty_ar'] ?? ''));
    if ($isAr && $ar !== '') {
        return $ar;
    }

    return (string) ($row['specialty'] ?? '');
};
$facilityNames = [];
foreach ($assignments as $assignment) {
    $facilityNames[(int) ($assignment['branch_id'] ?? 0)] = (string) ($assignment['branch_name'] ?? '');
}
foreach ($employees as $employee) {
    $branchId = (int) ($employee['branch_id'] ?? 0);
    if ($branchId > 0 && (string) ($employee['branch_name'] ?? '') !== '') {
        $facilityNames[$branchId] = (string) $employee['branch_name'];
    }
}
?>
<div class="rateb-his-page" dir="<?php echo $isAr ? 'rtl' : 'ltr'; ?>">
    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <p class="mb-2"><a href="<?php echo $esc(rateb_app_url('his')); ?>"><?php echo $esc(__('his_nav')); ?></a></p>
            <h1 class="h5 mb-2"><?php echo $esc(__('his_nav_workforce')); ?></h1>
            <p class="text-muted mb-0"><?php echo $esc(__('his_workforce_intro')); ?></p>
        </div>
    </div>

    <?php if ($blocked !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_workforce_unavailable')); ?></div>
    <?php } ?>

    <?php if ($needsCompany) { ?>
        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_workforce_choose_company')); ?></h2>
                <form method="get" action="<?php echo $esc($base); ?>" class="row g-2 align-items-end">
                    <div class="col-md-6">
                        <label class="form-label" for="his-workforce-company"><?php echo $esc(__('his_workforce_company')); ?></label>
                        <select class="form-select" id="his-workforce-company" name="company_id" required>
                            <option value=""><?php echo $esc(__('his_workforce_choose_company')); ?></option>
                            <?php foreach ($companies as $company) { ?>
                                <option value="<?php echo (int) $company['id']; ?>"><?php echo $esc((string) ($company['name'] ?? '')); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <button class="btn btn-primary" type="submit"><?php echo $esc(__('his_workforce_open_company')); ?></button>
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
                            <label class="form-label" for="his-workforce-company"><?php echo $esc(__('his_workforce_company')); ?></label>
                            <select class="form-select" id="his-workforce-company" name="company_id" required>
                                <?php foreach ($companies as $company) { ?>
                                    <option value="<?php echo (int) $company['id']; ?>"<?php echo (int) $company['id'] === $selectedCompanyId ? ' selected' : ''; ?>><?php echo $esc((string) ($company['name'] ?? '')); ?></option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <button class="btn btn-outline-primary" type="submit"><?php echo $esc(__('his_workforce_open_company')); ?></button>
                        </div>
                    </form>
                </div>
            </div>
        <?php } ?>

        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_workforce_summary')); ?></h2>
                <p class="mb-1"><?php echo $esc(__('his_workforce_count_employees')); ?>: <strong id="his-workforce-count-employees"><?php echo (int) ($counts['employees'] ?? 0); ?></strong></p>
                <p class="mb-1"><?php echo $esc(__('his_workforce_count_practitioners')); ?>: <strong id="his-workforce-count-practitioners"><?php echo (int) ($counts['practitioners'] ?? 0); ?></strong></p>
                <p class="mb-0"><?php echo $esc(__('his_workforce_count_assignments')); ?>: <strong id="his-workforce-count-assignments"><?php echo (int) ($counts['assignments'] ?? 0); ?></strong></p>
            </div>
        </div>

        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_workforce_employees')); ?></h2>
                <?php if ($employees === []) { ?>
                    <p class="text-muted mb-0" id="his-workforce-empty"><?php echo $esc(__('his_workforce_empty')); ?></p>
                <?php } else { ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th><?php echo $esc(__('his_workforce_employee_code')); ?></th>
                                    <th><?php echo $esc(__('his_workforce_employee_name')); ?></th>
                                    <th><?php echo $esc(__('his_workforce_kind')); ?></th>
                                    <th><?php echo $esc(__('his_workforce_job_title')); ?></th>
                                    <th><?php echo $esc(__('his_workforce_department')); ?></th>
                                    <th><?php echo $esc(__('his_workforce_home_facility')); ?></th>
                                    <th><?php echo $esc(__('his_workforce_linked_user')); ?></th>
                                    <th><?php echo $esc(__('his_workforce_status')); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($employees as $employee) { ?>
                                <tr>
                                    <td><?php echo $esc((string) ($employee['employee_code'] ?? '')); ?></td>
                                    <td><?php echo $esc((string) ($employee['name'] ?? '')); ?></td>
                                    <td><?php echo $esc((string) ($employee['kind'] ?? '') === 'practitioner' ? __('his_workforce_kind_practitioner') : __('his_workforce_kind_employee')); ?></td>
                                    <td><?php echo $esc((string) ($employee['job_title'] ?? '')); ?></td>
                                    <td><?php echo $esc((string) ($employee['department_name'] ?? '')); ?></td>
                                    <td><?php echo $esc((string) ($employee['branch_name'] ?? '')); ?></td>
                                    <td><?php echo $esc(!empty($employee['linked_user']) ? __('his_workforce_yes') : __('his_workforce_no')); ?></td>
                                    <td><?php echo $esc($statusLabel((string) ($employee['status'] ?? ''))); ?></td>
                                </tr>
                            <?php } ?>
                            </tbody>
                        </table>
                    </div>
                <?php } ?>
            </div>
        </div>

        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_workforce_practitioners')); ?></h2>
                <?php if ($practitioners === []) { ?>
                    <p class="text-muted mb-0" id="his-workforce-practitioner-empty"><?php echo $esc(__('his_workforce_practitioner_empty')); ?></p>
                <?php } else { ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th><?php echo $esc(__('his_workforce_employee_name')); ?></th>
                                    <th><?php echo $esc(__('his_workforce_employee_code')); ?></th>
                                    <th><?php echo $esc(__('his_workforce_license')); ?></th>
                                    <th><?php echo $esc(__('his_workforce_specialty')); ?></th>
                                    <th><?php echo $esc(__('his_workforce_facilities')); ?></th>
                                    <th><?php echo $esc(__('his_workforce_status')); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($practitioners as $practitioner) { ?>
                                <tr>
                                    <td><?php echo $esc((string) ($practitioner['employee_name'] ?? '')); ?></td>
                                    <td><?php echo $esc((string) ($practitioner['employee_code'] ?? '')); ?></td>
                                    <td><?php echo $esc((string) ($practitioner['license_no'] ?? '')); ?></td>
                                    <td><?php echo $esc($specialtyLabel($practitioner)); ?></td>
                                    <td><?php
                                        $names = [];
                                        foreach (array_map('intval', (array) ($practitioner['branch_ids'] ?? [])) as $branchId) {
                                            $names[] = (string) ($facilityNames[$branchId] ?? $branchId);
                                        }
                                        echo $esc(implode(', ', $names));
                                    ?></td>
                                    <td><?php echo $esc($statusLabel((string) ($practitioner['status'] ?? ''))); ?></td>
                                </tr>
                            <?php } ?>
                            </tbody>
                        </table>
                    </div>
                <?php } ?>
            </div>
        </div>

        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_workforce_assignments')); ?></h2>
                <?php if ($assignments === []) { ?>
                    <p class="text-muted mb-0" id="his-workforce-assignment-empty"><?php echo $esc(__('his_workforce_assignment_empty')); ?></p>
                <?php } else { ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th><?php echo $esc(__('his_workforce_employee_name')); ?></th>
                                    <th><?php echo $esc(__('his_workforce_license')); ?></th>
                                    <th><?php echo $esc(__('his_workforce_home_facility')); ?></th>
                                    <th><?php echo $esc(__('his_workforce_status')); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($assignments as $assignment) { ?>
                                <tr>
                                    <td><?php echo $esc((string) ($assignment['employee_name'] ?? '')); ?></td>
                                    <td><?php echo $esc((string) ($assignment['license_no'] ?? '')); ?></td>
                                    <td><?php echo $esc((string) ($assignment['branch_name'] ?? '')); ?></td>
                                    <td><?php echo $esc($statusLabel((string) ($assignment['practitioner_status'] ?? ''))); ?></td>
                                </tr>
                            <?php } ?>
                            </tbody>
                        </table>
                    </div>
                <?php } ?>
            </div>
        </div>

        <p class="text-muted"><?php echo $esc(__('his_workforce_separate')); ?></p>
        <p class="mb-0">
            <a href="<?php echo $esc(rateb_app_url('his/practitioners') . ($platform && $selectedCompanyId > 0 ? '?company_id=' . $selectedCompanyId : '')); ?>"><?php echo $esc(__('his_nav_practitioners')); ?></a>
            ·
            <a href="<?php echo $esc(rateb_app_url('hr/employees')); ?>"><?php echo $esc(__('his_nav_employees')); ?></a>
        </p>
    <?php } ?>
</div>
