<?php
declare(strict_types=1);

$platform = !empty($platform);
$needsCompany = !empty($needsCompany);
$companies = is_array($companies ?? null) ? $companies : [];
$selectedCompanyId = (int) ($selectedCompanyId ?? 0);
$selectedBranchId = (int) ($selectedBranchId ?? 0);
$setupPath = isset($setupPath) && is_string($setupPath) && $setupPath !== '' ? $setupPath : 'his/facility';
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
$unitsUrl = rateb_app_url($basePath . '/units');
$setupQuery = [];
$setupUrl = rateb_app_url($setupPath);
if ($platform && $selectedCompanyId > 0 && !str_contains($setupUrl, 'company_id=')) {
    $setupQuery['company_id'] = $selectedCompanyId;
}
if ($selectedBranchId > 0) {
    $setupQuery['branch_id'] = $selectedBranchId;
}
if ($setupQuery !== []) {
    $setupUrl .= (str_contains($setupUrl, '?') ? '&' : '?') . http_build_query($setupQuery);
}
$centerFits = static function (array $center, int $branchId): bool {
    $centerBranch = (int) ($center['branch_id'] ?? 0);

    return $branchId < 1 || $centerBranch < 1 || $centerBranch === $branchId;
};
$fittingCenters = static fn (int $branchId): array => array_values(array_filter(
    $costCenters,
    static fn (array $center): bool => $centerFits($center, $branchId)
));
$costCenterSetupUrl = rateb_app_url('cost-centers');
if ($platform && $selectedCompanyId > 0 && !str_contains($costCenterSetupUrl, 'company_id=')) {
    $costCenterSetupUrl .= (str_contains($costCenterSetupUrl, '?') ? '&' : '?') . http_build_query(['company_id' => $selectedCompanyId]);
}
$unitLabel = static function (array $unit): string {
    $label = trim((string) ($unit['display_name'] ?? ''));
    if ($label === '') {
        $label = trim((string) ($unit['code'] ?? ''));
    }

    return $label !== '' ? $label : (string) (int) ($unit['id'] ?? 0);
};
$editUrl = static function (int $id) use ($base, $platform, $selectedCompanyId): string {
    $path = (string) strtok($base, '?');
    $query = [];
    parse_str((string) parse_url($base, PHP_URL_QUERY), $query);
    $query['id'] = $id;
    if ($platform && $selectedCompanyId > 0) {
        $query['company_id'] = $selectedCompanyId;
    }

    return $path . '?' . http_build_query($query);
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
            <p class="mb-2"><a href="<?php echo $esc(rateb_app_url('his')); ?>"><?php echo $esc(__('his_nav')); ?></a>
                <a class="ms-3" id="his-cc-map-report" href="<?php echo $esc((string) strtok(rateb_app_url('accounting/his-cost-center-report'), '?') . ($platform && $selectedCompanyId > 0 ? '?company_id=' . $selectedCompanyId : '')); ?>"><?php echo $esc(__('his_ccr_title')); ?></a></p>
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
                        <select class="form-select" id="his-cc-map-facility" name="branch_id" required
                                data-units-url="<?php echo $esc($unitsUrl); ?>"
                                data-company-id="<?php echo (int) $selectedCompanyId; ?>">
                            <option value=""><?php echo $esc(__('his_cc_map_choose')); ?></option>
                            <?php foreach ($facilities as $facility) { ?>
                                <option value="<?php echo (int) $facility['id']; ?>"<?php echo (int) $facility['id'] === $selectedBranchId ? ' selected' : ''; ?>><?php echo $esc((string) ($facility['name'] ?? $facility['id'])); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_cc_map_unit')); ?></label>
                        <select class="form-select" id="his-cc-map-unit" name="org_unit_id" required>
                            <option value=""><?php echo $esc(__('his_cc_map_choose')); ?></option>
                            <?php foreach ($units as $unit) { ?>
                                <option value="<?php echo (int) $unit['id']; ?>"><?php echo $esc($unitLabel($unit)); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('cost_center')); ?></label>
                        <select class="form-select" id="his-cc-map-cost-center" name="cost_center_id" required>
                            <option value=""><?php echo $esc(__('his_cc_map_choose')); ?></option>
                            <?php foreach ($costCenters as $center) { ?>
                                <option value="<?php echo (int) $center['id']; ?>" data-branch-id="<?php echo (int) ($center['branch_id'] ?? 0); ?>"<?php echo $centerFits($center, $selectedBranchId) ? '' : ' hidden disabled'; ?>><?php echo $esc($label($center, 'name', 'name_ar') . ' (' . (string) ($center['code'] ?? '') . ')'); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-primary" type="submit"><?php echo $esc(__('his_cc_map_add')); ?></button>
                    </div>
                </form>
                <p class="text-muted small mt-2 mb-0"><?php echo $esc(__('his_cc_map_note')); ?></p>
                <?php if ($blocked === null) { ?>
                <div class="alert alert-info mt-3 mb-0" id="his-cc-map-cost-center-empty"<?php echo $fittingCenters($selectedBranchId) === [] ? '' : ' hidden'; ?>>
                    <?php echo $esc(__('his_cc_map_no_cost_centers')); ?>
                    <a class="alert-link" id="his-cc-map-cost-center-setup-link" href="<?php echo $esc($costCenterSetupUrl); ?>"><?php echo $esc(__('his_cc_map_open_cost_centers')); ?></a>
                </div>
                <?php } ?>
                <div class="alert alert-info mt-3 mb-0" id="his-cc-map-unit-empty"<?php echo ($selectedBranchId > 0 && $units === []) ? '' : ' hidden'; ?>>
                    <?php echo $esc(__('his_cc_map_no_units')); ?>
                    <a class="alert-link" id="his-cc-map-setup-link" href="<?php echo $esc($setupUrl); ?>" data-setup-base="<?php echo $esc(rateb_app_url($setupPath)); ?>"><?php echo $esc(__('his_cc_map_open_setup')); ?></a>
                </div>
                <p class="text-muted small mt-2 mb-0" id="his-cc-map-select-facility"<?php echo $selectedBranchId > 0 ? ' hidden' : ''; ?>><?php echo $esc(__('his_cc_map_select_facility_hint')); ?></p>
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
                            <td><?php if ($canManage) { ?><a href="<?php echo $esc($editUrl((int) $row['id'])); ?>"><?php echo $esc(__('his_cc_map_edit')); ?></a><?php } ?></td>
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
                        <select class="form-select" id="his-cc-map-edit-unit" name="org_unit_id" required>
                            <option value=""><?php echo $esc(__('his_cc_map_choose')); ?></option>
                            <?php foreach ($units as $unit) { ?>
                                <option value="<?php echo (int) $unit['id']; ?>"<?php echo (int) $unit['id'] === (int) $detail['org_unit_id'] ? ' selected' : ''; ?>><?php echo $esc($unitLabel($unit)); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label"><?php echo $esc(__('cost_center')); ?></label>
                        <select class="form-select" id="his-cc-map-edit-cost-center" name="cost_center_id" required>
                            <option value=""><?php echo $esc(__('his_cc_map_choose')); ?></option>
                            <?php foreach ($fittingCenters((int) $detail['branch_id']) as $center) { ?>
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
<?php if ($canManage && !$needsCompany) { ?>
<script>
(function () {
    var facility = document.getElementById('his-cc-map-facility');
    var unit = document.getElementById('his-cc-map-unit');
    var empty = document.getElementById('his-cc-map-unit-empty');
    var hint = document.getElementById('his-cc-map-select-facility');
    var setup = document.getElementById('his-cc-map-setup-link');
    var center = document.getElementById('his-cc-map-cost-center');
    var centerEmpty = document.getElementById('his-cc-map-cost-center-empty');
    if (!facility || !unit) {
        return;
    }
    var choose = unit.options.length ? unit.options[0].textContent : '';
    function filterCenters(branchId) {
        if (!center) {
            return;
        }
        var visible = 0;
        Array.prototype.forEach.call(center.options, function (option) {
            if (option.value === '') {
                return;
            }
            var owner = option.getAttribute('data-branch-id') || '0';
            var fits = !branchId || owner === '0' || owner === String(branchId);
            option.hidden = !fits;
            option.disabled = !fits;
            if (!fits && option.selected) {
                center.value = '';
            }
            if (fits) {
                visible++;
            }
        });
        if (centerEmpty) {
            centerEmpty.hidden = visible > 0;
        }
    }
    function setEmpty(show) {
        if (empty) {
            empty.hidden = !show;
        }
        if (hint) {
            hint.hidden = facility.value !== '';
        }
        if (setup && facility.value) {
            var setupUrl = setup.getAttribute('data-setup-base') || setup.getAttribute('href');
            var params = [];
            var companyId = facility.getAttribute('data-company-id');
            if (companyId && companyId !== '0' && setupUrl.indexOf('company_id=') < 0) {
                params.push('company_id=' + encodeURIComponent(companyId));
            }
            params.push('branch_id=' + encodeURIComponent(facility.value));
            setup.setAttribute('href', setupUrl + (setupUrl.indexOf('?') >= 0 ? '&' : '?') + params.join('&'));
        }
    }
    function fill(units) {
        var current = unit.value;
        unit.innerHTML = '';
        var placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = choose;
        unit.appendChild(placeholder);
        (units || []).forEach(function (row) {
            var option = document.createElement('option');
            option.value = String(row.id);
            option.textContent = row.label || String(row.id);
            if (String(row.id) === current) {
                option.selected = true;
            }
            unit.appendChild(option);
        });
        setEmpty(facility.value !== '' && (!units || units.length === 0));
    }
    var requestId = 0;
    facility.addEventListener('change', function () {
        var branchId = facility.value;
        var current = ++requestId;
        filterCenters(branchId);
        fill([]);
        if (!branchId) {
            return;
        }
        setEmpty(false);
        var url = facility.getAttribute('data-units-url') || '';
        var companyId = facility.getAttribute('data-company-id');
        url += (url.indexOf('?') >= 0 ? '&' : '?') + 'branch_id=' + encodeURIComponent(branchId);
        if (companyId && companyId !== '0' && url.indexOf('company_id=') < 0) {
            url += '&company_id=' + encodeURIComponent(companyId);
        }
        fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('units');
                }
                return response.json();
            })
            .then(function (payload) {
                if (current !== requestId) {
                    return;
                }
                if (!payload || payload.ok !== true || String(payload.branch_id) !== String(branchId)) {
                    throw new Error('units');
                }
                if (companyId && companyId !== '0' && String(payload.company_id) !== String(companyId)) {
                    throw new Error('company');
                }
                fill(payload.units || []);
            })
            .catch(function () {
                if (current !== requestId) {
                    return;
                }
                fill([]);
            });
    });
})();
</script>
<?php } ?>
