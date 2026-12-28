<?php
declare(strict_types=1);

use Rateb\App\Foundation\HisCostCenterReportExport as R;

$platform = !empty($platform);
$multi = !empty($multi);
$companies = is_array($companies ?? null) ? $companies : [];
$selectedCompanyId = (int) ($selectedCompanyId ?? 0);
$report = is_array($report ?? null) ? $report : null;
$filters = is_array($filters ?? null) ? $filters : [];
$error = isset($error) && is_string($error) ? $error : null;
$canExport = !empty($canExport);
$basePath = (string) ($basePath ?? 'accounting/his-cost-center-report');
$esc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$base = (string) strtok(rateb_app_url($basePath), '?');
$exportBase = (string) strtok(rateb_app_url($basePath . '/export'), '?');
$query = $filters;
if ($platform) {
    $query = ['company_id' => $selectedCompanyId] + $query;
}
$url = static function (array $params, ?string $path = null) use ($base): string {
    $params = array_filter($params, static fn (mixed $v): bool => $v !== null && $v !== '');

    return ($path ?? $base) . ($params !== [] ? '?' . http_build_query($params) : '');
};
$money = static fn (int $cents): string => '<span dir="ltr">' . R::money($cents) . '</span>';
$option = static function (array $item, string $label) use ($multi): string {
    return $multi ? $label . ' - ' . (string) ($item['company_name'] ?? '') : $label;
};
$select = static function (string $name, string $label, array $items, callable $text) use ($esc, $filters): void {
    $current = (int) ($filters[$name] ?? 0);
    echo '<div class="col-md-3"><label class="form-label" for="his-ccr-' . $name . '">' . $esc($label) . '</label>';
    echo '<select class="form-select" id="his-ccr-' . $name . '" name="' . $name . '"><option value="">' . $esc(__('his_cc_map_all')) . '</option>';
    foreach ($items as $id => $item) {
        echo '<option value="' . (int) $id . '"' . ((int) $id === $current ? ' selected' : '') . '>' . $esc($text($item)) . '</option>';
    }
    echo '</select></div>';
};
$mappingUrl = (string) strtok(rateb_app_url('accounting/cost-center-mapping'), '?') . ($platform && $selectedCompanyId > 0 ? '?company_id=' . $selectedCompanyId : '');
if (!empty($showNav)) {
    Rateb\App\Core\View::partial('accounting-nav', ['accountingActive' => 'company']);
    Rateb\App\Core\View::partial('accounting-reports-back');
}
?>
<style>
#his-ccr-page .rateb-matrix-table { width: 100%; }
#his-ccr-page .rateb-matrix-table th, #his-ccr-page .rateb-matrix-table td { padding: 0.5rem 0.45rem; }
#his-ccr-page .rateb-matrix-table td.text-end { white-space: nowrap; }
@media (max-width: 991px) { #his-ccr-page .rateb-matrix-table { width: max-content; } }
</style>
<div class="rateb-his-page" id="his-ccr-page">
    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <p class="mb-2"><a href="<?php echo $esc($mappingUrl); ?>"><?php echo $esc(__('his_nav_cost_center_mapping')); ?></a>
                <?php if (!empty($allocationReady)) { ?><a class="ms-3" id="his-ccr-allocation" href="<?php echo $esc((string) strtok(rateb_app_url('accounting/his-cost-allocation'), '?') . ($platform && $selectedCompanyId > 0 ? '?company_id=' . $selectedCompanyId : '')); ?>"><?php echo $esc(__('his_cca_title')); ?></a><?php } ?></p>
            <h1 class="h5 mb-2"><?php echo $esc(__('his_ccr_title')); ?></h1>
            <p class="text-muted mb-0"><?php echo $esc(__('his_ccr_intro')); ?></p>
        </div>
    </div>

    <?php if ($error !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__($error === 'unavailable' ? 'his_ccr_unavailable' : 'his_ccr_error_filter')); ?></div>
    <?php } ?>

    <?php if ($platform) { ?>
    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <form method="get" action="<?php echo $esc($base); ?>" class="row g-2 align-items-end">
                <div class="col-md-4">
                    <label class="form-label" for="his-ccr-company"><?php echo $esc(__('his_cc_map_company')); ?></label>
                    <select class="form-select" id="his-ccr-company" name="company_id">
                        <option value="0"><?php echo $esc(__('his_ccr_all_companies')); ?></option>
                        <?php foreach ($companies as $company) { ?>
                            <option value="<?php echo (int) $company['id']; ?>"<?php echo (int) $company['id'] === $selectedCompanyId ? ' selected' : ''; ?>><?php echo $esc($company['name']); ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="col-md-2"><button class="btn btn-outline-primary" type="submit"><?php echo $esc(__('his_cc_map_open_company')); ?></button></div>
            </form>
        </div>
    </div>
    <?php } ?>

    <?php if ($report !== null) {
        $options = $report['options'];
        $totals = $report['totals'];
        $previous = $report['previous'];
        $detail = $report['detail']; ?>
    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <form method="get" action="<?php echo $esc($base); ?>" class="row g-2 align-items-end" id="his-ccr-filters">
                <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                <?php
                $select('period_id', __('his_ccr_period'), $options['periods'], static fn (array $p): string => $option($p, $p['name'] . ' (' . $p['start_date'] . ' - ' . $p['end_date'] . ')'));
                $select('facility_id', __('his_cc_map_facility'), $options['facilities'], static fn (array $f): string => $option($f, $f['name']));
                $select('department_id', __('his_ccr_department'), $options['departments'], static fn (array $d): string => $option($d, $d['name']));
                $select('cost_center_id', __('cost_center'), $options['cost_centers'], static fn (array $c): string => $option($c, R::localized($c, 'name', 'name_ar') . ' (' . $c['code'] . ')'));
                ?>
                <div class="col-md-3">
                    <label class="form-label" for="his-ccr-from"><?php echo $esc(__('date_from')); ?></label>
                    <input class="form-control" type="date" id="his-ccr-from" name="from" value="<?php echo $esc($filters['from'] ?? ''); ?>">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="his-ccr-to"><?php echo $esc(__('date_to')); ?></label>
                    <input class="form-control" type="date" id="his-ccr-to" name="to" value="<?php echo $esc($filters['to'] ?? ''); ?>">
                </div>
                <div class="col-md-3"><button class="btn btn-primary" type="submit"><?php echo $esc(__('his_cc_map_filter')); ?></button></div>
            </form>
            <p class="text-muted small mt-2 mb-0"><?php echo $esc(__('his_ccr_period_hint')); ?> <span dir="ltr"><?php echo $esc(R::rangeLabel($report['range'])); ?></span></p>
            <?php if ($canExport) { ?>
            <div class="mt-2 d-flex gap-2">
                <a class="btn btn-sm btn-outline-success" id="his-ccr-xlsx" download data-rateb-full-nav="1" href="<?php echo $esc($url($query + ['format' => 'xlsx'], $exportBase)); ?>"><?php echo $esc(__('his_ccr_export_excel')); ?></a>
                <a class="btn btn-sm btn-outline-danger" id="his-ccr-pdf" download data-rateb-full-nav="1" href="<?php echo $esc($url($query + ['format' => 'pdf'], $exportBase)); ?>"><?php echo $esc(__('his_ccr_export_pdf')); ?></a>
            </div>
            <?php } ?>
        </div>
    </div>

    <div class="row g-2 mb-3" id="his-ccr-totals">
        <?php foreach (['revenue', 'expense', 'net'] as $metric) { ?>
        <div class="col-md-4">
            <div class="rateb-card"><div class="rateb-card-body">
                <div class="text-muted small"><?php echo $esc(__('his_ccr_' . $metric)); ?></div>
                <div class="h5 mb-0" data-total="<?php echo $metric; ?>"><?php echo $money($totals[$metric]); ?></div>
                <?php if ($previous !== null) { ?>
                    <div class="text-muted small"><?php echo $esc(__('his_ccr_previous')); ?>: <?php echo $money($previous[$metric]); ?>
                        (<?php echo $money($totals[$metric] - $previous[$metric]); ?>)</div>
                <?php } ?>
            </div></div>
        </div>
        <?php } ?>
    </div>

    <?php if ($detail !== null) { $row = $detail['row']; ?>
    <div class="rateb-card mb-3" id="his-ccr-detail">
        <div class="rateb-card-header"><?php echo $esc(__('his_ccr_details') . ': ' . R::centerLabel($row) . ' / ' . R::facilityLabel($row)); ?></div>
        <div class="rateb-card-body">
            <p class="mb-2"><?php echo $esc(R::departmentLabel($row) . ' / ' . R::unitLabel($row)); ?>
                <a href="<?php echo $esc($url(array_diff_key($query, ['detail' => 1]))); ?>"><?php echo $esc(__('his_ccr_close_details')); ?></a></p>
            <?php if ($detail['truncated']) { ?><div class="alert alert-info"><?php echo $esc(__('his_ccr_truncated')); ?></div><?php } ?>
            <div class="table-responsive">
            <table class="table rateb-table rateb-matrix-table mb-0">
                <thead><tr>
                    <th><?php echo $esc(__('date')); ?></th><th><?php echo $esc(__('his_ccr_entry')); ?></th>
                    <th><?php echo $esc(__('account')); ?></th><th><?php echo $esc(__('description')); ?></th>
                    <th class="text-end"><?php echo $esc(__('his_ccr_revenue')); ?></th><th class="text-end"><?php echo $esc(__('his_ccr_expense')); ?></th>
                </tr></thead>
                <tbody>
                <?php if ($detail['lines'] === []) { ?><tr><td colspan="6" class="text-center text-muted"><?php echo $esc(__('no_records')); ?></td></tr><?php } ?>
                <?php foreach ($detail['lines'] as $line) { ?>
                <tr>
                    <td><?php echo $esc($line['entry_date']); ?></td>
                    <td><?php echo $esc($line['entry_no']); ?></td>
                    <td><?php echo $esc(R::localized($line, 'account_name', 'account_name_ar') . ' (' . $line['account_code'] . ')'); ?></td>
                    <td><?php echo $esc(trim((string) ($line['memo'] ?? '')) !== '' ? $line['memo'] : R::localized($line, 'description', 'description_ar')); ?></td>
                    <td class="text-end"><?php echo $money($line['revenue']); ?></td>
                    <td class="text-end"><?php echo $money($line['expense']); ?></td>
                </tr>
                <?php } ?>
                </tbody>
            </table>
            </div>
        </div>
    </div>
    <?php } ?>

    <div class="rateb-card mb-3">
        <div class="rateb-card-header"><?php echo $esc(__('his_ccr_results')); ?></div>
        <div class="rateb-card-body p-0 table-responsive">
            <table class="table rateb-table rateb-matrix-table mb-0" id="his-ccr-rows">
                <thead><tr>
                    <th><?php echo $esc(__('his_cc_map_company')); ?></th>
                    <th><?php echo $esc(__('his_cc_map_facility')); ?></th>
                    <th><?php echo $esc(__('his_ccr_branch')); ?></th>
                    <th><?php echo $esc(__('his_ccr_department')); ?></th>
                    <th><?php echo $esc(__('his_cc_map_unit')); ?></th>
                    <th><?php echo $esc(__('cost_center')); ?></th>
                    <th class="text-end"><?php echo $esc(__('his_ccr_revenue')); ?></th>
                    <th class="text-end"><?php echo $esc(__('his_ccr_expense')); ?></th>
                    <th class="text-end"><?php echo $esc(__('his_ccr_net')); ?></th>
                    <?php if ($previous !== null) { ?><th class="text-end"><?php echo $esc(__('his_ccr_previous_net')); ?></th><?php } ?>
                    <th></th>
                </tr></thead>
                <tbody>
                <?php if ($report['rows'] === []) { ?>
                    <tr><td colspan="<?php echo $previous !== null ? 11 : 10; ?>" class="text-center text-muted py-4"><?php echo $esc(__('no_records')); ?></td></tr>
                <?php } ?>
                <?php foreach ($report['rows'] as $row) { ?>
                <tr>
                    <td><?php echo $esc($row['company_name']); ?></td>
                    <td><?php echo $esc(R::facilityLabel($row)); ?></td>
                    <td><?php echo $esc($row['branch_code']); ?></td>
                    <td><?php echo $esc(R::departmentLabel($row)); ?></td>
                    <td><?php echo $esc(R::unitLabel($row)); ?></td>
                    <td><?php echo $esc(R::centerLabel($row)); ?></td>
                    <td class="text-end"><?php echo $money($row['revenue']); ?></td>
                    <td class="text-end"><?php echo $money($row['expense']); ?></td>
                    <td class="text-end"><?php echo $money($row['net']); ?></td>
                    <?php if ($previous !== null) { ?><td class="text-end"><?php echo $money((int) ($row['previous_net'] ?? 0)); ?></td><?php } ?>
                    <td><a href="<?php echo $esc($url(['detail' => $row['key']] + $query)); ?>"><?php echo $esc(__('his_ccr_details')); ?></a></td>
                </tr>
                <?php } ?>
                </tbody>
                <tfoot><tr class="fw-bold">
                    <td colspan="6"><?php echo $esc(__('his_ccr_total')); ?></td>
                    <td class="text-end"><?php echo $money($totals['revenue']); ?></td>
                    <td class="text-end"><?php echo $money($totals['expense']); ?></td>
                    <td class="text-end"><?php echo $money($totals['net']); ?></td>
                    <?php if ($previous !== null) { ?><td class="text-end"><?php echo $money($previous['net']); ?></td><?php } ?>
                    <td></td>
                </tr></tfoot>
            </table>
        </div>
    </div>

    <?php
    $comparisons = ['facility' => 'by_facility', 'department' => 'by_department'];
    if ($multi) {
        $comparisons = ['company' => 'by_company'] + $comparisons;
    }
    foreach ($comparisons as $kind => $key) { ?>
    <div class="rateb-card mb-3">
        <div class="rateb-card-header"><?php echo $esc(__('his_ccr_compare_' . $kind)); ?></div>
        <div class="rateb-card-body p-0 table-responsive">
            <table class="table rateb-table rateb-matrix-table mb-0" id="his-ccr-compare-<?php echo $kind; ?>">
                <thead><tr>
                    <th><?php echo $esc(__('name')); ?></th>
                    <th class="text-end"><?php echo $esc(__('his_ccr_revenue')); ?></th>
                    <th class="text-end"><?php echo $esc(__('his_ccr_expense')); ?></th>
                    <th class="text-end"><?php echo $esc(__('his_ccr_net')); ?></th>
                    <th class="text-end"><?php echo $esc(__('his_ccr_revenue_share')); ?></th>
                    <th class="text-end"><?php echo $esc(__('his_ccr_expense_share')); ?></th>
                    <th class="text-end"><?php echo $esc(__('his_ccr_margin')); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($report[$key] as $group) { ?>
                <tr>
                    <td><?php echo $esc(R::groupLabel($group, $kind, $multi)); ?></td>
                    <td class="text-end"><?php echo $money($group['revenue']); ?></td>
                    <td class="text-end"><?php echo $money($group['expense']); ?></td>
                    <td class="text-end"><?php echo $money($group['net']); ?></td>
                    <td class="text-end" dir="ltr"><?php echo $esc($group['revenue_share']); ?>%</td>
                    <td class="text-end" dir="ltr"><?php echo $esc($group['expense_share']); ?>%</td>
                    <td class="text-end" dir="ltr"><?php echo $group['margin'] === null ? '-' : $esc($group['margin']) . '%'; ?></td>
                </tr>
                <?php } ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php } ?>
    <?php } ?>
</div>
