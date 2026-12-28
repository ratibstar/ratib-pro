<?php
declare(strict_types=1);

use Rateb\App\Foundation\HisCostAllocationService as A;
use Rateb\App\Foundation\HisCostCenterReportExport as R;
use Rateb\App\Foundation\HisCostCenterReportService as S;

$platform = !empty($platform);
$companies = $companies ?? [];
$companyId = (int) ($selectedCompanyId ?? 0);
$canManage = !empty($canManage);
$csrf = (string) ($csrf ?? '');
$error = $error ?? null;
$basePath = (string) ($basePath ?? 'accounting/his-cost-allocation');
$esc = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$path = static fn (string $p): string => (string) strtok(rateb_app_url($p), '?');
$url = static function (array $q = [], ?string $p = null) use ($path, $basePath, $platform, $companyId): string {
    if ($platform && $companyId > 0) {
        $q = ['company_id' => $companyId] + $q;
    }

    return $path($p ?? $basePath) . ($q !== [] ? '?' . http_build_query($q) : '');
};
$hidden = static function (array $fields = []) use ($esc, $csrf, $platform, $companyId): string {
    $fields = ['_csrf' => $csrf] + ($platform ? ['company_id' => $companyId] : []) + $fields;
    $out = '';
    foreach ($fields as $k => $v) {
        $out .= '<input type="hidden" name="' . $esc($k) . '" value="' . $esc($v) . '">';
    }

    return $out;
};
$money = static fn (int $c): string => '<span dir="ltr">' . R::money($c) . '</span>';
$dec = static fn (mixed $v): string => $money(S::cents($v));
$num = static fn (mixed $v): string => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
$centerNames = $centerNames ?? [];
$unitNames = $unitNames ?? [];
$facilities = $facilities ?? [];
$periods = $periods ?? [];
$center = static function (mixed $id) use ($centerNames): string {
    $c = $centerNames[(int) $id] ?? null;

    return $c === null ? (string) $id : R::localized($c, 'name', 'name_ar') . ' (' . $c['code'] . ')';
};
$unit = static function (mixed $id) use ($unitNames): string {
    $u = $unitNames[(int) $id] ?? null;

    return $u === null ? (string) $id : R::localized($u, 'name', 'name_ar') . ' - ' . __('his_facility_type_' . $u['unit_type']);
};
$facility = static fn (mixed $id): string => (string) ($facilities[(int) $id]['name'] ?? $id);
$period = static fn (mixed $id): string => (string) ($periods[(int) $id]['name'] ?? $id);
$basis = static function (array $r): string {
    $label = __('his_cca_basis_' . $r['basis']);

    return trim((string) ($r['basis_label'] ?? '')) !== '' ? $label . ': ' . $r['basis_label'] : $label;
};
$table = static function (string $id, array $heads, array $rows) use ($esc): string {
    $out = '<div class="table-responsive"><table class="table rateb-table rateb-matrix-table mb-0" id="' . $id . '"><thead><tr>';
    foreach ($heads as $h) {
        $out .= '<th>' . $esc($h) . '</th>';
    }
    $out .= '</tr></thead><tbody>';
    if ($rows === []) {
        $out .= '<tr><td colspan="' . count($heads) . '" class="text-muted">' . $esc(__('no_records')) . '</td></tr>';
    }
    foreach ($rows as $row) {
        $out .= '<tr><td>' . implode('</td><td>', $row) . '</td></tr>';
    }

    return $out . '</tbody></table></div>';
};
$card = static fn (string $title, string $body, string $id = ''): string => '<div class="rateb-card mb-3"' . ($id !== '' ? ' id="' . $id . '"' : '') . '><div class="rateb-card-header">' . $esc($title) . '</div><div class="rateb-card-body">' . $body . '</div></div>';
if (!empty($showNav)) {
    Rateb\App\Core\View::partial('accounting-nav', ['accountingActive' => 'company']);
}
?>
<style>
#his-cca-page .rateb-matrix-table { width: 100%; }
#his-cca-page .rateb-matrix-table th, #his-cca-page .rateb-matrix-table td { padding: 0.5rem 0.6rem; }
#his-cca-page .rateb-matrix-table td span[dir="ltr"] { white-space: nowrap; }
@media (max-width: 991px) { #his-cca-page .rateb-matrix-table { width: max-content; } }
</style>
<div class="rateb-his-page" id="his-cca-page">
    <div class="rateb-card mb-3"><div class="rateb-card-body">
        <p class="mb-2">
            <a href="<?php echo $esc($url([], 'accounting/cost-center-mapping')); ?>"><?php echo $esc(__('his_nav_cost_center_mapping')); ?></a>
            <a class="ms-3" href="<?php echo $esc($url([], 'accounting/his-cost-center-report')); ?>"><?php echo $esc(__('his_ccr_title')); ?></a>
        </p>
        <h1 class="h5 mb-2"><?php echo $esc(__('his_cca_title')); ?></h1>
        <p class="text-muted mb-0"><?php echo $esc(__('his_cca_intro')); ?></p>
    </div></div>

    <?php if (!empty($saved)) { ?><div class="alert alert-success"><?php echo $esc(__('his_cca_saved')); ?></div><?php } ?>
    <?php if ($error !== null) { ?><div class="alert alert-warning" id="his-cca-error"><?php echo $esc(__('his_cca_error_' . $error)); ?></div><?php } ?>

    <?php if ($platform) { ?>
    <div class="rateb-card mb-3"><div class="rateb-card-body">
        <form method="get" action="<?php echo $esc($path($basePath)); ?>" class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label" for="his-cca-company"><?php echo $esc(__('his_cc_map_company')); ?></label>
                <select class="form-select" id="his-cca-company" name="company_id" required>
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

    <?php if ($companyId > 0 && empty($ready) && $error === null) { ?>
        <div class="alert alert-info"><?php echo $esc(__('his_cca_error_unavailable')); ?></div>
    <?php } ?>

    <?php if (!empty($ready)) {
        $rule = $rule ?? null;
        $preview = $preview ?? null;
        $run = $run ?? null;
        $facilityId = (int) ($facilityId ?? 0);
        $account = static fn (array $l): string => R::localized($l, 'account_name', 'account_name_ar') . ' (' . $l['account_code'] . ')';
        ?>

    <?php if ($run !== null) {
        $journal = $run['journal'];
        $total = 0;
        $lines = [];
        foreach ($run['lines'] as $l) {
            $total += S::cents($l['calculated_amount']);
            $lines[] = [$esc($unit($l['org_unit_id'])), $esc($center($l['cost_center_id'])), $esc($num($l['basis_value'])), '<span dir="ltr">' . $esc($num($l['share_percent'])) . '%</span>', $dec($l['calculated_amount'])];
        }
        $lines[] = ['<strong>' . $esc(__('his_ccr_total')) . '</strong>', '', '', '', $money($total)];
        $body = '<p>' . $esc(__('his_cc_map_facility') . ': ' . $facility($run['branch_id']) . ' | ' . __('his_ccr_period') . ': ' . $period($run['fiscal_period_id'])) . '<br>'
            . $esc(__('his_cca_source') . ': ' . $center($run['source_cost_center_id']) . ' | ' . __('his_cca_method') . ': ' . __('his_cca_method_' . $run['method']) . ' | ' . __('his_cca_basis') . ': ' . $basis($run)) . '<br>'
            . $esc(__('his_cca_status') . ': ' . __('his_cca_status_' . $run['status']) . ' | ' . __('his_cca_created') . ': ' . $run['created_at'] . ' (#' . (int) $run['created_by_user_id'] . ')')
            . ($run['cancelled_at'] !== null ? '<br>' . $esc(__('his_cca_cancelled_at') . ': ' . $run['cancelled_at'] . ' (#' . (int) $run['cancelled_by_user_id'] . ')') : '') . '</p>'
            . $table('his-cca-run-lines', [__('his_cc_map_unit'), __('cost_center'), __('his_cca_basis_value'), __('his_cca_share'), __('his_cca_amount')], $lines);
        echo $card(__('his_cca_run') . ' #' . (int) $run['id'] . ' - ' . $run['rule_name'], $body, 'his-cca-run');

        $jl = [];
        foreach ($run['journal_lines'] as $l) {
            $jl[] = [$esc($account($l)), $esc($center($l['cost_center_id'])), $dec($l['debit']), $dec($l['credit'])];
        }
        if ($journal !== null) {
            $body = '<p><a href="' . $esc($url([], 'journal-entries/' . (int) $journal['id'])) . '">' . $esc($journal['entry_no']) . '</a> | '
                . $esc($journal['entry_date'] . ' | ' . __('his_cca_journal_' . $journal['status'])) . '</p>';
            if (!$run['matches']) {
                $body .= '<div class="alert alert-danger" id="his-cca-mismatch">' . $esc(__('his_cca_mismatch')) . '</div>';
            } elseif ($journal['status'] === 'draft') {
                $body .= '<div class="alert alert-info">' . $esc(__('his_cca_draft_hint')) . '</div>';
            }
            $body .= $table('his-cca-journal-lines', [__('account'), __('cost_center'), __('his_cca_debit'), __('his_cca_credit')], $jl);
        } else {
            $body = '<p class="text-muted mb-0">' . $esc(__('his_cca_no_journal')) . '</p>';
        }
        if ($canManage && $run['cancellable']) {
            $body .= '<form method="post" action="' . $esc($path($basePath . '/cancel')) . '" class="mt-3">' . $hidden(['run_id' => (int) $run['id']])
                . '<button class="btn btn-outline-danger" type="submit" id="his-cca-cancel">' . $esc(__('his_cca_cancel')) . '</button></form>';
        }
        echo $card(__('his_cca_journal'), $body, 'his-cca-journal');

        $src = [];
        foreach ($run['sources'] as $s) {
            $src[] = [$esc($s['entry_date'] ?? ''), $esc($s['entry_no'] ?? '#' . $s['journal_entry_id']), $s['debit'] === null ? '-' : $money(S::cents($s['debit']) - S::cents($s['credit']))];
        }
        echo $card(__('his_cca_sources'), $table('his-cca-run-sources', [__('date'), __('his_ccr_entry'), __('his_cca_amount')], $src));
        ?>
        <p><a href="<?php echo $esc($url()); ?>"><?php echo $esc(__('his_cca_back')); ?></a></p>
    <?php } ?>

    <?php if ($rule !== null) {
        $rid = (int) $rule['id'];
        $lines = [];
        foreach ($rule['targets'] as $t) {
            $lines[] = [$esc($unit($t['org_unit_id'])), $esc($center($t['cost_center_id'])), $esc(in_array($rule['basis'], ['percent', 'driver'], true) ? $num($t['basis_value']) : '-')];
        }
        $body = '<p>' . $esc(__('his_cc_map_facility') . ': ' . $facility($rule['branch_id']) . ' | ' . __('his_cca_source') . ': ' . $center($rule['source_cost_center_id'])) . '<br>'
            . $esc(__('his_cca_method') . ': ' . __('his_cca_method_' . $rule['method']) . ' | ' . __('his_cca_basis') . ': ' . $basis($rule) . ' | ' . __('his_cca_status') . ': ' . __('his_cca_status_' . $rule['status'])) . '</p>'
            . $table('his-cca-rule-targets', [__('his_cc_map_unit'), __('cost_center'), __('his_cca_basis_value')], $lines);
        if ($rule['status'] === 'active') {
            $options = '';
            foreach ($periods as $p) {
                if ($p['status'] === 'closed') {
                    continue;
                }
                $selected = $preview !== null && (int) $preview['period']['id'] === (int) $p['id'];
                $options .= '<option value="' . (int) $p['id'] . '"' . ($selected ? ' selected' : '') . '>' . $esc($p['name'] . ' (' . $p['start_date'] . ' - ' . $p['end_date'] . ')') . '</option>';
            }
            $body .= '<form method="get" action="' . $esc($path($basePath)) . '" class="row g-2 align-items-end mt-2" id="his-cca-preview-form">'
                . ($platform ? '<input type="hidden" name="company_id" value="' . $companyId . '">' : '')
                . '<input type="hidden" name="rule_id" value="' . $rid . '">'
                . '<div class="col-md-5"><label class="form-label" for="his-cca-period">' . $esc(__('his_ccr_period')) . '</label><select class="form-select" id="his-cca-period" name="period_id" required>' . $options . '</select></div>'
                . '<div class="col-md-3"><button class="btn btn-primary" type="submit">' . $esc(__('his_cca_preview')) . '</button></div></form>';
        }
        if ($canManage) {
            $next = $rule['status'] === 'active' ? 'inactive' : 'active';
            $body .= '<form method="post" action="' . $esc($path($basePath . '/rule-status')) . '" class="mt-3">' . $hidden(['rule_id' => $rid, 'status' => $next])
                . '<button class="btn btn-sm btn-outline-secondary" type="submit">' . $esc(__('his_cca_set_' . $next)) . '</button></form>';
        }
        echo $card((string) $rule['name'], $body, 'his-cca-rule');
        ?>
    <?php } ?>

    <?php if ($preview !== null) {
        $lines = [];
        foreach ($preview['targets'] as $cc => $t) {
            $lines[] = [$esc($unit($t['unit']['id'])), $esc($t['unit']['department']), $esc($center($cc)), $esc($num($t['basis_value'])), '<span dir="ltr">' . $esc($num($t['share'])) . '%</span>', $money($t['amount'])];
        }
        $lines[] = ['<strong>' . $esc(__('his_ccr_total')) . '</strong>', '', '', '', '', $money($preview['total'])];
        $accountLabels = [];
        $src = [];
        foreach ($preview['sources'] as $s) {
            $accountLabels[$s['account_id']] = $account($s);
            $src[] = [$esc($s['entry_date']), $esc($s['entry_no']), $esc($account($s)), $money($s['amount'])];
        }
        $jl = [];
        foreach ($preview['journal'] as $l) {
            $jl[] = [$esc($accountLabels[$l['account_id']]), $esc($center($l['cost_center_id'])), $money($l['debit']), $money($l['credit'])];
        }
        $body = '<p>' . $esc(__('his_cca_basis') . ': ' . $basis($preview['rule']) . ' | ' . $preview['period']['start_date'] . ' - ' . $preview['period']['end_date']) . '</p>'
            . $table('his-cca-preview-lines', [__('his_cc_map_unit'), __('his_ccr_department'), __('cost_center'), __('his_cca_basis_value'), __('his_cca_share'), __('his_cca_amount')], $lines)
            . '<h2 class="h6 mt-3">' . $esc(__('his_cca_sources')) . '</h2>'
            . $table('his-cca-preview-sources', [__('date'), __('his_ccr_entry'), __('account'), __('his_cca_amount')], $src)
            . '<h2 class="h6 mt-3">' . $esc(__('his_cca_journal_preview')) . '</h2>'
            . $table('his-cca-preview-journal', [__('account'), __('cost_center'), __('his_cca_debit'), __('his_cca_credit')], $jl);
        if ($canManage) {
            $body .= '<form method="post" action="' . $esc($path($basePath . '/execute')) . '" class="mt-3">'
                . $hidden(['rule_id' => (int) $preview['rule']['id'], 'period_id' => (int) $preview['period']['id'], 'fingerprint' => $preview['fingerprint']])
                . '<button class="btn btn-success" type="submit" id="his-cca-execute">' . $esc(__('his_cca_execute')) . '</button></form>';
        }
        echo $card(__('his_cca_preview'), $body, 'his-cca-preview');
        ?>
    <?php } ?>

    <?php
    $rows = [];
    foreach ($rules ?? [] as $r) {
        $rows[] = ['<a href="' . $esc($url(['rule_id' => (int) $r['id']])) . '">' . $esc($r['name']) . '</a>', $esc($facility($r['branch_id'])), $esc($center($r['source_cost_center_id'])), $esc(__('his_cca_method_' . $r['method'])), $esc($basis($r)), $esc(__('his_cca_status_' . $r['status']))];
    }
    echo $card(__('his_cca_rules'), $table('his-cca-rules', [__('name'), __('his_cc_map_facility'), __('his_cca_source'), __('his_cca_method'), __('his_cca_basis'), __('his_cca_status')], $rows));

    $rows = [];
    foreach ($runs ?? [] as $r) {
        $rows[] = ['<a href="' . $esc($url(['run_id' => (int) $r['id']])) . '">#' . (int) $r['id'] . ' ' . $esc($r['rule_name']) . '</a>', $esc($facility($r['branch_id'])), $esc($period($r['fiscal_period_id'])), $dec($r['total']), $esc(__('his_cca_status_' . $r['status'])),
            $esc($r['entry_no'] !== null ? $r['entry_no'] . ' - ' . __('his_cca_journal_' . $r['journal_status']) : '-')];
    }
    echo $card(__('his_cca_runs'), $table('his-cca-runs', [__('his_cca_run'), __('his_cc_map_facility'), __('his_ccr_period'), __('his_cca_amount'), __('his_cca_status'), __('his_ccr_entry')], $rows));
    ?>

    <?php if ($canManage && $run === null && $preview === null) { ?>
    <div class="rateb-card mb-3" id="his-cca-editor"><div class="rateb-card-header"><?php echo $esc(__($rule !== null ? 'his_cca_edit_rule' : 'his_cca_new_rule')); ?></div><div class="rateb-card-body">
        <?php if ($rule === null) { ?>
        <form method="get" action="<?php echo $esc($path($basePath)); ?>" class="row g-2 align-items-end mb-3">
            <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $companyId; ?>"><?php } ?>
            <div class="col-md-4">
                <label class="form-label" for="his-cca-facility"><?php echo $esc(__('his_cc_map_facility')); ?></label>
                <select class="form-select" id="his-cca-facility" name="facility_id" required>
                    <option value=""></option>
                    <?php foreach ($facilities as $id => $f) { ?><option value="<?php echo (int) $id; ?>"<?php echo (int) $id === $facilityId ? ' selected' : ''; ?>><?php echo $esc($f['name']); ?></option><?php } ?>
                </select>
            </div>
            <div class="col-md-3"><button class="btn btn-outline-primary" type="submit"><?php echo $esc(__('his_cca_choose_facility')); ?></button></div>
        </form>
        <?php } ?>
        <?php if ($facilityId > 0) {
            $current = [];
            $form = $rule ?? [];
            if (is_array($old ?? null)) {
                $form = $old;
                $current = $old['targets'];
            } else {
                foreach ($rule['targets'] ?? [] as $t) {
                    $current[(int) $t['org_unit_id']] = $num($t['basis_value']);
                }
            }
            $method = (string) ($form['method'] ?? 'proportional');
            $selectedBasis = (string) ($form['basis'] ?? 'percent');
            ?>
        <form method="post" action="<?php echo $esc($path($basePath . '/rule')); ?>" id="his-cca-rule-form">
            <?php echo $hidden(['facility_id' => $facilityId] + ($rule !== null ? ['rule_id' => (int) $rule['id']] : [])); ?>
            <div class="row g-2 mb-3">
                <div class="col-md-4"><label class="form-label" for="his-cca-name"><?php echo $esc(__('name')); ?></label>
                    <input class="form-control" id="his-cca-name" name="name" maxlength="160" required value="<?php echo $esc($form['name'] ?? ''); ?>"></div>
                <div class="col-md-4"><label class="form-label" for="his-cca-source"><?php echo $esc(__('his_cca_source')); ?></label>
                    <select class="form-select" id="his-cca-source" name="source_cost_center_id" required>
                        <option value=""></option>
                        <?php foreach ($centers ?? [] as $id => $c) { ?><option value="<?php echo (int) $id; ?>"<?php echo (int) ($form['source_cost_center_id'] ?? 0) === (int) $id ? ' selected' : ''; ?>><?php echo $esc($center($id)); ?></option><?php } ?>
                    </select></div>
                <div class="col-md-4"><label class="form-label" for="his-cca-account"><?php echo $esc(__('his_cca_account')); ?></label>
                    <select class="form-select" id="his-cca-account" name="source_account_id">
                        <option value=""><?php echo $esc(__('his_cca_all_expenses')); ?></option>
                        <?php foreach ($accounts ?? [] as $id => $a) { ?><option value="<?php echo (int) $id; ?>"<?php echo (int) ($form['source_account_id'] ?? 0) === (int) $id ? ' selected' : ''; ?>><?php echo $esc(R::localized($a, 'name', 'name_ar') . ' (' . $a['code'] . ')'); ?></option><?php } ?>
                    </select></div>
                <div class="col-md-4"><label class="form-label" for="his-cca-method"><?php echo $esc(__('his_cca_method')); ?></label>
                    <select class="form-select" id="his-cca-method" name="method">
                        <?php foreach (['direct', 'proportional'] as $m) { ?><option value="<?php echo $m; ?>"<?php echo $method === $m ? ' selected' : ''; ?>><?php echo $esc(__('his_cca_method_' . $m)); ?></option><?php } ?>
                    </select></div>
                <div class="col-md-4" id="his-cca-basis-wrap"><label class="form-label" for="his-cca-basis"><?php echo $esc(__('his_cca_basis')); ?></label>
                    <select class="form-select" id="his-cca-basis" name="basis">
                        <?php foreach (A::BASES as $b) { ?><option value="<?php echo $b; ?>"<?php echo $selectedBasis === $b ? ' selected' : ''; ?>><?php echo $esc(__('his_cca_basis_' . $b)); ?></option><?php } ?>
                    </select></div>
                <div class="col-md-4" id="his-cca-label-wrap"><label class="form-label" for="his-cca-label"><?php echo $esc(__('his_cca_basis_label')); ?></label>
                    <input class="form-control" id="his-cca-label" name="basis_label" maxlength="120" value="<?php echo $esc($form['basis_label'] ?? ''); ?>"></div>
            </div>
            <?php
            $rows = [];
            foreach ($units ?? [] as $id => $u) {
                $rows[] = [
                    '<input class="form-check-input" type="checkbox" name="targets[]" value="' . (int) $id . '" id="his-cca-unit-' . (int) $id . '"' . (isset($current[$id]) ? ' checked' : '') . '>',
                    '<label for="his-cca-unit-' . (int) $id . '">' . $esc(R::localized($u, 'name', 'name_ar') . ' - ' . __('his_facility_type_' . $u['unit_type'])) . '</label>',
                    $esc($u['department']),
                    $esc($center($u['cost_center_id'])),
                    '<input class="form-control form-control-sm his-cca-value" style="min-width:7rem" type="number" min="0.0001" step="0.0001" name="values[' . (int) $id . ']" aria-label="' . $esc(__('his_cca_basis_value')) . '" value="' . $esc(isset($current[$id]) && in_array($selectedBasis, ['percent', 'driver'], true) ? $current[$id] : '') . '">',
                ];
            }
            echo $table('his-cca-targets', ['', __('his_cc_map_unit'), __('his_ccr_department'), __('cost_center'), __('his_cca_basis_value')], $rows);
            ?>
            <p class="text-muted small mt-2"><?php echo $esc(__('his_cca_form_hint')); ?></p>
            <button class="btn btn-primary" type="submit"><?php echo $esc(__('his_cca_save_rule')); ?></button>
        </form>
        <script>
        (function () {
            var method = document.getElementById('his-cca-method');
            var basis = document.getElementById('his-cca-basis');
            function sync() {
                var proportional = method.value === 'proportional';
                document.getElementById('his-cca-basis-wrap').hidden = !proportional;
                document.getElementById('his-cca-label-wrap').hidden = !proportional;
                var valued = proportional && (basis.value === 'percent' || basis.value === 'driver');
                document.querySelectorAll('.his-cca-value').forEach(function (input) { input.disabled = !valued; input.style.display = valued ? '' : 'none'; });
            }
            method.addEventListener('change', sync);
            basis.addEventListener('change', sync);
            sync();
        })();
        </script>
        <?php } ?>
    </div></div>
    <?php } ?>
    <?php } ?>
</div>
