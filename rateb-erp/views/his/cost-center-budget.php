<?php
declare(strict_types=1);

use Rateb\App\Foundation\HisCostCenterReportExport as R;

$platform = !empty($platform);
$companies = $companies ?? [];
$companyId = (int) ($selectedCompanyId ?? 0);
$canManage = !empty($canManage);
$canApprove = !empty($canApprove);
$csrf = (string) ($csrf ?? '');
$error = $error ?? null;
$basePath = (string) ($basePath ?? 'accounting/his-cost-center-budget');
$periodId = (int) ($periodId ?? 0);
$periods = $periods ?? [];
$facilityId = (int) ($facilityId ?? 0);
$facilities = $facilities ?? [];
$centers = $centers ?? [];
$accounts = $accounts ?? [];
$rows = $rows ?? [];
$document = is_array($document ?? null) ? $document : ['status' => 'draft', 'editable' => true];
$compare = is_array($compare ?? null) ? $compare : ['facilities' => [], 'units' => [], 'centers' => []];
$status = (string) ($document['status'] ?? 'draft');
$editable = !empty($document['editable']);
$esc = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$path = static fn (string $p): string => (string) strtok(rateb_app_url($p), '?');
$url = static function (array $q = []) use ($path, $basePath, $platform, $companyId): string {
    if ($platform && $companyId > 0) {
        $q = ['company_id' => $companyId] + $q;
    }

    return $path($basePath) . ($q !== [] ? '?' . http_build_query($q) : '');
};
$hidden = static function (array $fields = []) use ($esc, $csrf, $platform, $companyId): string {
    $fields = ['_csrf' => $csrf] + ($platform ? ['company_id' => $companyId] : []) + $fields;
    $out = '';
    foreach ($fields as $k => $v) {
        $out .= '<input type="hidden" name="' . $esc($k) . '" value="' . $esc($v) . '">';
    }

    return $out;
};
$money = static fn (int $cents): string => '<span dir="ltr">' . R::money($cents) . '</span>';
$ar = function_exists('rateb_locale') && rateb_locale() === 'ar';
$label = static function (array $row) use ($ar): string {
    $name = $ar && trim((string) ($row['name_ar'] ?? '')) !== '' ? (string) $row['name_ar'] : (string) ($row['name'] ?? $row['code'] ?? '');

    return trim((string) ($row['code'] ?? '') . ' ' . $name);
};
$budgetRows = array_values(array_filter($rows, static fn (array $row): bool => (int) ($row['draft'] ?? 0) > 0));
?>
<style>
#his-ccb-page .rateb-matrix-table { width: 100%; }
#his-ccb-page .rateb-matrix-table td span[dir="ltr"] { white-space: nowrap; }
@media (max-width: 991px) { #his-ccb-page .rateb-matrix-table { width: max-content; } }
</style>
<div class="rateb-his-page" id="his-ccb-page">
    <div class="rateb-card mb-3"><div class="rateb-card-body">
        <p class="mb-2">
            <a href="<?php echo $esc($path('accounting/cost-center-mapping')); ?>"><?php echo $esc(__('his_nav_cost_center_mapping')); ?></a>
            <a class="ms-3" href="<?php echo $esc($path('accounting/his-cost-center-report')); ?>"><?php echo $esc(__('his_ccr_title')); ?></a>
            <a class="ms-3" href="<?php echo $esc($path('accounting/budget-report')); ?>"><?php echo $esc(__('budget_report')); ?></a>
        </p>
        <h1 class="h5 mb-2"><?php echo $esc(__('his_ccb_title')); ?></h1>
        <p class="text-muted mb-0"><?php echo $esc(__('his_ccb_intro')); ?></p>
    </div></div>

    <?php if (!empty($saved)) { ?><div class="alert alert-success"><?php echo $esc(__('his_ccb_saved')); ?></div><?php } ?>
    <?php if ($error !== null) { ?><div class="alert alert-warning" id="his-ccb-error"><?php echo $esc(__('his_ccb_error_' . $error)); ?></div><?php } ?>

    <?php if ($platform) { ?>
    <div class="rateb-card mb-3"><div class="rateb-card-body">
        <form method="get" action="<?php echo $esc($path($basePath)); ?>" class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label" for="his-ccb-company"><?php echo $esc(__('his_cc_map_company')); ?></label>
                <select class="form-select" id="his-ccb-company" name="company_id" required>
                    <option value=""></option>
                    <?php foreach ($companies as $c) { ?>
                        <option value="<?php echo (int) $c['id']; ?>"<?php echo (int) $c['id'] === $companyId ? ' selected' : ''; ?>><?php echo $esc($c['name']); ?></option>
                    <?php } ?>
                </select>
            </div>
            <div class="col-md-2"><button class="btn btn-outline-primary" type="submit"><?php echo $esc(__('his_cc_map_open_company')); ?></button></div>
        </form>
    </div></div>
    <?php } ?>

    <?php if ($companyId < 1) { ?>
        <div class="alert alert-info"><?php echo $esc(__('his_ccb_choose_company')); ?></div>
    <?php } elseif (empty($ready)) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_ccb_error_unavailable')); ?></div>
    <?php } else { ?>
        <div class="rateb-card mb-3"><div class="rateb-card-body">
            <form method="get" action="<?php echo $esc($path($basePath)); ?>" class="row g-2 align-items-end">
                <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $companyId; ?>"><?php } ?>
                <div class="col-md-4">
                    <label class="form-label" for="his-ccb-facility"><?php echo $esc(__('his_ccb_facility')); ?></label>
                    <select class="form-select" id="his-ccb-facility" name="facility_id">
                        <option value=""></option>
                        <?php foreach ($facilities as $facility) { ?>
                            <option value="<?php echo (int) $facility['id']; ?>"<?php echo (int) $facility['id'] === $facilityId ? ' selected' : ''; ?>><?php echo $esc($facility['name']); ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="his-ccb-period"><?php echo $esc(__('his_ccb_period')); ?></label>
                    <select class="form-select" id="his-ccb-period" name="period_id">
                        <?php foreach ($periods as $period) { ?>
                            <option value="<?php echo (int) $period['id']; ?>"<?php echo (int) $period['id'] === $periodId ? ' selected' : ''; ?>><?php echo $esc($period['name']); ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="col-md-2"><button class="btn btn-outline-primary" type="submit"><?php echo $esc(__('his_ccb_show')); ?></button></div>
            </form>
        </div></div>

        <?php if ($periodId > 0) { ?>
        <div class="rateb-card mb-3" id="his-ccb-compare"><div class="rateb-card-body table-responsive">
            <h2 class="h6"><?php echo $esc(__('his_ccb_compare_facility')); ?></h2>
            <table class="rateb-matrix-table">
                <thead><tr><th><?php echo $esc(__('his_ccb_facility')); ?></th><th><?php echo $esc(__('his_ccb_budget')); ?></th><th><?php echo $esc(__('his_ccb_actual')); ?></th><th><?php echo $esc(__('his_ccb_variance')); ?></th></tr></thead>
                <tbody>
                <?php foreach ($compare['facilities'] as $row) { ?>
                    <tr><td><?php echo $esc($row['name']); ?></td><td><?php echo $money((int) $row['budget']); ?></td><td><?php echo $money((int) $row['actual']); ?></td><td><?php echo $money((int) $row['variance']); ?></td></tr>
                <?php } ?>
                </tbody>
            </table>
            <h2 class="h6 mt-3"><?php echo $esc(__('his_ccb_compare_center')); ?></h2>
            <table class="rateb-matrix-table">
                <thead><tr><th><?php echo $esc(__('his_ccb_facility')); ?></th><th><?php echo $esc(__('his_ccb_center')); ?></th><th><?php echo $esc(__('his_ccb_budget')); ?></th><th><?php echo $esc(__('his_ccb_actual')); ?></th><th><?php echo $esc(__('his_ccb_variance')); ?></th></tr></thead>
                <tbody>
                <?php foreach ($compare['centers'] as $row) { ?>
                    <tr><td><?php echo $esc($row['facility']); ?></td><td><?php echo $esc($label($row)); ?></td><td><?php echo $money((int) $row['budget']); ?></td><td><?php echo $money((int) $row['actual']); ?></td><td><?php echo $money((int) $row['variance']); ?></td></tr>
                <?php } ?>
                </tbody>
            </table>
            <h2 class="h6 mt-3"><?php echo $esc(__('his_ccb_compare_unit')); ?></h2>
            <table class="rateb-matrix-table">
                <thead><tr><th><?php echo $esc(__('his_ccb_facility')); ?></th><th><?php echo $esc(__('his_ccb_unit')); ?></th><th><?php echo $esc(__('his_ccb_center')); ?></th><th><?php echo $esc(__('his_ccb_budget')); ?></th><th><?php echo $esc(__('his_ccb_actual')); ?></th><th><?php echo $esc(__('his_ccb_variance')); ?></th></tr></thead>
                <tbody>
                <?php foreach ($compare['units'] as $row) { ?>
                    <tr><td><?php echo $esc($row['facility']); ?></td><td><?php echo $esc($row['unit'] . (!empty($row['shared']) ? ' — ' . __('his_ccb_shared') : '')); ?></td><td><?php echo (int) $row['cost_center_id']; ?></td><td><?php echo $money((int) $row['budget']); ?></td><td><?php echo $money((int) $row['actual']); ?></td><td><?php echo $money((int) $row['variance']); ?></td></tr>
                <?php } ?>
                </tbody>
            </table>
        </div></div>
        <?php } ?>

        <?php if ($facilityId > 0 && $periodId > 0) { ?>
            <p id="his-ccb-status"><?php echo $esc(__('his_ccb_status_' . $status)); ?></p>
        <?php } ?>

        <?php if ($facilityId > 0 && $periodId > 0 && $canManage && $editable) { ?>
        <div class="rateb-card mb-3" id="his-ccb-form"><div class="rateb-card-body">
            <h2 class="h6"><?php echo $esc(__('his_ccb_set')); ?></h2>
            <p class="text-muted small"><?php echo $esc(__('his_ccb_hint')); ?></p>
            <form method="post" action="<?php echo $esc($path($basePath . '/save')); ?>">
                <?php echo $hidden(['facility_id' => $facilityId, 'period_id' => $periodId]); ?>
                <?php
                $formRows = $budgetRows;
                for ($i = 0; $i < 3; $i++) {
                    $formRows[] = ['cost_center_id' => 0, 'account_id' => 0, 'budget' => 0];
                }
                foreach ($formRows as $formRow) {
                    $amount = (int) ($formRow['draft'] ?? 0) > 0 ? R::money((int) $formRow['draft']) : '';
                    ?>
                <div class="row g-2 mb-2">
                    <div class="col-md-4">
                        <select name="budget_center_id[]" class="form-select">
                            <option value=""><?php echo $esc(__('his_ccb_center')); ?></option>
                            <?php foreach ($centers as $center) { ?>
                                <option value="<?php echo (int) $center['id']; ?>"<?php echo (int) $center['id'] === (int) $formRow['cost_center_id'] ? ' selected' : ''; ?>><?php echo $esc($label($center)); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <select name="budget_account_id[]" class="form-select">
                            <option value=""><?php echo $esc(__('his_ccb_account')); ?></option>
                            <?php foreach ($accounts as $account) { ?>
                                <option value="<?php echo (int) $account['id']; ?>"<?php echo (int) $account['id'] === (int) $formRow['account_id'] ? ' selected' : ''; ?>><?php echo $esc($label($account)); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <input type="text" inputmode="decimal" name="budget_amount[]" class="form-control" value="<?php echo $esc($amount); ?>" placeholder="<?php echo $esc(__('his_ccb_amount')); ?>">
                    </div>
                </div>
                <?php } ?>
                <button class="btn btn-primary" type="submit"><?php echo $esc(__('his_ccb_save')); ?></button>
            </form>
            <?php if ($canManage && in_array($status, ['draft', 'rejected'], true)) { ?>
            <form method="post" action="<?php echo $esc($path($basePath . '/submit')); ?>" class="mt-2">
                <?php echo $hidden(['facility_id' => $facilityId, 'period_id' => $periodId]); ?>
                <button class="btn btn-outline-primary" type="submit" id="his-ccb-submit"><?php echo $esc(__('his_ccb_submit')); ?></button>
            </form>
            <?php } ?>
        </div></div>
        <?php } ?>

        <?php if ($facilityId > 0 && $periodId > 0 && $canApprove && $status === 'submitted') { ?>
        <div class="rateb-card mb-3" id="his-ccb-approve"><div class="rateb-card-body">
            <form method="post" action="<?php echo $esc($path($basePath . '/approve')); ?>" class="d-inline">
                <?php echo $hidden(['facility_id' => $facilityId, 'period_id' => $periodId]); ?>
                <button class="btn btn-primary" type="submit"><?php echo $esc(__('his_ccb_approve')); ?></button>
            </form>
            <form method="post" action="<?php echo $esc($path($basePath . '/reject')); ?>" class="d-inline">
                <?php echo $hidden(['facility_id' => $facilityId, 'period_id' => $periodId]); ?>
                <button class="btn btn-outline-danger" type="submit"><?php echo $esc(__('his_ccb_reject')); ?></button>
            </form>
        </div></div>
        <?php } ?>
        <?php if ($facilityId > 0 && $periodId > 0 && $canApprove && $status === 'approved') { ?>
        <form method="post" action="<?php echo $esc($path($basePath . '/reopen')); ?>" class="mb-3">
            <?php echo $hidden(['facility_id' => $facilityId, 'period_id' => $periodId]); ?>
            <button class="btn btn-outline-secondary" type="submit" id="his-ccb-reopen"><?php echo $esc(__('his_ccb_reopen')); ?></button>
        </form>
        <?php } ?>

        <?php if ($facilityId > 0 && $periodId > 0) { ?>
        <div class="rateb-card mb-3" id="his-ccb-report"><div class="rateb-card-body table-responsive">
            <h2 class="h6"><?php echo $esc(__('his_ccb_report')); ?></h2>
            <table class="rateb-matrix-table">
                <thead><tr>
                    <th><?php echo $esc(__('his_ccb_center')); ?></th>
                    <th><?php echo $esc(__('his_ccb_account')); ?></th>
                    <th><?php echo $esc(__('his_ccb_budget')); ?></th>
                    <th><?php echo $esc(__('his_ccb_actual')); ?></th>
                    <th><?php echo $esc(__('his_ccb_variance')); ?></th>
                </tr></thead>
                <tbody>
                <?php if ($rows === []) { ?>
                    <tr><td colspan="5"><?php echo $esc(__('his_ccb_empty')); ?></td></tr>
                <?php } ?>
                <?php foreach ($rows as $row) {
                    $center = $centers[(int) $row['cost_center_id']] ?? ['code' => (string) $row['cost_center_id']];
                    $account = $accounts[(int) $row['account_id']] ?? ['code' => (string) $row['account_id']];
                    ?>
                    <tr>
                        <td><?php echo $esc($label($center)); ?></td>
                        <td><?php echo $esc($label($account)); ?></td>
                        <td><?php echo $money((int) $row['budget']); ?></td>
                        <td><?php echo $money((int) $row['actual']); ?></td>
                        <td><?php echo $money((int) $row['variance']); ?></td>
                    </tr>
                <?php } ?>
                </tbody>
            </table>
        </div></div>
        <?php } ?>
    <?php } ?>
</div>
