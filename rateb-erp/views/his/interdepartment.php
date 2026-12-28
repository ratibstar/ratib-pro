<?php
declare(strict_types=1);

use Rateb\App\Foundation\HisCostCenterReportExport as R;
use Rateb\App\Foundation\HisCostCenterReportService as S;

$platform = !empty($platform);
$companies = $companies ?? [];
$companyId = (int) ($selectedCompanyId ?? 0);
$canManage = !empty($canManage);
$csrf = (string) ($csrf ?? '');
$error = $error ?? null;
$basePath = (string) ($basePath ?? 'accounting/his-interdepartment');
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
$money = static fn (mixed $v): string => '<span dir="ltr">' . R::money(S::cents($v)) . '</span>';
$facilities = $facilities ?? [];
$entries = $entries ?? [];
$units = $units ?? [];
$accounts = $accounts ?? [];
$centerNames = $centerNames ?? [];
$unitNames = $unitNames ?? [];
$facilityId = (int) ($facilityId ?? 0);
$entry = $entry ?? null;
$old = is_array($old ?? null) ? $old : [];
$ar = function_exists('rateb_locale') && rateb_locale() === 'ar';
$label = static function (array $row) use ($ar): string {
    $name = $ar && trim((string) ($row['name_ar'] ?? '')) !== '' ? (string) $row['name_ar'] : (string) ($row['name'] ?? $row['code'] ?? '');

    return trim((string) ($row['code'] ?? '') . ' ' . $name);
};
$unitLabel = static function (int $id) use ($unitNames, $label): string {
    return isset($unitNames[$id]) ? $label($unitNames[$id]) : (string) $id;
};
$centerLabel = static function (int $id) use ($centerNames, $label): string {
    return isset($centerNames[$id]) ? $label($centerNames[$id]) : (string) $id;
};
?>
<style>
#his-ide-page .rateb-matrix-table { width: 100%; }
#his-ide-page .rateb-matrix-table td span[dir="ltr"] { white-space: nowrap; }
@media (max-width: 991px) { #his-ide-page .rateb-matrix-table { width: max-content; } }
</style>
<div class="rateb-his-page" id="his-ide-page">
    <div class="rateb-card mb-3"><div class="rateb-card-body">
        <p class="mb-2">
            <a href="<?php echo $esc($url([], 'accounting/cost-center-mapping')); ?>"><?php echo $esc(__('his_nav_cost_center_mapping')); ?></a>
            <a class="ms-3" href="<?php echo $esc($url([], 'accounting/his-cost-center-report')); ?>"><?php echo $esc(__('his_ccr_title')); ?></a>
            <a class="ms-3" href="<?php echo $esc($url([], 'accounting/his-cost-allocation')); ?>"><?php echo $esc(__('his_cca_title')); ?></a>
        </p>
        <h1 class="h5 mb-2"><?php echo $esc(__('his_ide_title')); ?></h1>
        <p class="text-muted mb-0"><?php echo $esc(__('his_ide_intro')); ?></p>
    </div></div>

    <?php if (!empty($saved)) { ?><div class="alert alert-success"><?php echo $esc(__('his_ide_saved')); ?></div><?php } ?>
    <?php if ($error !== null) { ?><div class="alert alert-warning" id="his-ide-error"><?php echo $esc(__('his_ide_error_' . $error)); ?></div><?php } ?>

    <?php if ($platform) { ?>
    <div class="rateb-card mb-3"><div class="rateb-card-body">
        <form method="get" action="<?php echo $esc($path($basePath)); ?>" class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label" for="his-ide-company"><?php echo $esc(__('his_cc_map_company')); ?></label>
                <select class="form-select" id="his-ide-company" name="company_id" required>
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
        <div class="alert alert-info"><?php echo $esc(__('his_ide_choose_company')); ?></div>
    <?php } elseif (empty($ready)) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_ide_error_unavailable')); ?></div>
    <?php } else { ?>
        <div class="rateb-card mb-3"><div class="rateb-card-body">
            <form method="get" action="<?php echo $esc($path($basePath)); ?>" class="row g-2 align-items-end">
                <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $companyId; ?>"><?php } ?>
                <div class="col-md-4">
                    <label class="form-label" for="his-ide-facility"><?php echo $esc(__('his_ide_facility')); ?></label>
                    <select class="form-select" id="his-ide-facility" name="facility_id">
                        <option value=""></option>
                        <?php foreach ($facilities as $facility) { ?>
                            <option value="<?php echo (int) $facility['id']; ?>"<?php echo (int) $facility['id'] === $facilityId ? ' selected' : ''; ?>><?php echo $esc($facility['name']); ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="col-md-2"><button class="btn btn-outline-primary" type="submit"><?php echo $esc(__('his_ide_show')); ?></button></div>
            </form>
        </div></div>

        <?php if ($canManage && $facilityId > 0) { ?>
        <div class="rateb-card mb-3" id="his-ide-form"><div class="rateb-card-body">
            <h2 class="h6"><?php echo $esc(__('his_ide_new')); ?></h2>
            <form method="post" action="<?php echo $esc($path($basePath . '/create')); ?>" class="row g-2">
                <?php echo $hidden(['facility_id' => $facilityId]); ?>
                <div class="col-md-4">
                    <label class="form-label" for="his-ide-from"><?php echo $esc(__('his_ide_from')); ?></label>
                    <select class="form-select" id="his-ide-from" name="from_org_unit_id" required>
                        <option value=""></option>
                        <?php foreach ($units as $unit) { ?>
                            <option value="<?php echo (int) $unit['id']; ?>"<?php echo (int) ($old['from_org_unit_id'] ?? 0) === (int) $unit['id'] ? ' selected' : ''; ?>><?php echo $esc($label($unit) . ' — ' . $centerLabel((int) $unit['cost_center_id'])); ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="his-ide-to"><?php echo $esc(__('his_ide_to')); ?></label>
                    <select class="form-select" id="his-ide-to" name="to_org_unit_id" required>
                        <option value=""></option>
                        <?php foreach ($units as $unit) { ?>
                            <option value="<?php echo (int) $unit['id']; ?>"<?php echo (int) ($old['to_org_unit_id'] ?? 0) === (int) $unit['id'] ? ' selected' : ''; ?>><?php echo $esc($label($unit) . ' — ' . $centerLabel((int) $unit['cost_center_id'])); ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="his-ide-account"><?php echo $esc(__('his_ide_account')); ?></label>
                    <select class="form-select" id="his-ide-account" name="account_id" required>
                        <option value=""></option>
                        <?php foreach ($accounts as $account) { ?>
                            <option value="<?php echo (int) $account['id']; ?>"<?php echo (int) ($old['account_id'] ?? 0) === (int) $account['id'] ? ' selected' : ''; ?>><?php echo $esc($label($account) . ' — ' . __('his_ide_type_' . $account['account_type'])); ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="his-ide-amount"><?php echo $esc(__('his_ide_amount')); ?></label>
                    <input class="form-control" id="his-ide-amount" name="amount" inputmode="decimal" value="<?php echo $esc($old['amount'] ?? ''); ?>" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="his-ide-date"><?php echo $esc(__('his_ide_date')); ?></label>
                    <input class="form-control" id="his-ide-date" type="date" name="entry_date" value="<?php echo $esc($old['entry_date'] ?? ''); ?>" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="his-ide-description"><?php echo $esc(__('his_ide_description')); ?></label>
                    <input class="form-control" id="his-ide-description" name="description" maxlength="200" value="<?php echo $esc($old['description'] ?? ''); ?>" required>
                </div>
                <div class="col-12"><button class="btn btn-primary" type="submit"><?php echo $esc(__('his_ide_create')); ?></button></div>
            </form>
        </div></div>
        <?php } ?>

        <?php if (is_array($entry)) { ?>
        <div class="rateb-card mb-3" id="his-ide-entry"><div class="rateb-card-body">
            <h2 class="h6"><?php echo $esc(__('his_ide_entry')); ?> #<?php echo (int) $entry['id']; ?></h2>
            <p class="mb-1"><?php echo $esc($unitLabel((int) $entry['from_org_unit_id'])); ?> → <?php echo $esc($unitLabel((int) $entry['to_org_unit_id'])); ?></p>
            <p class="mb-1"><?php echo $money($entry['amount']); ?> · <?php echo $esc((string) $entry['entry_date']); ?> · <?php echo $esc((string) $entry['description']); ?></p>
            <p class="mb-2"><?php echo $esc(__('his_ide_status')); ?>: <?php echo $esc(__('his_ide_status_' . $entry['status'])); ?>
                <?php if (!empty($entry['journal'])) { ?>
                    · <?php echo $esc(__('his_ide_journal')); ?> <span dir="ltr"><?php echo $esc((string) $entry['journal']['entry_no']); ?></span>
                    · <?php echo $esc(__('his_ide_journal_' . $entry['journal']['status'])); ?>
                    <?php if (!empty($entry['journal']['submitted_for_approval_at'])) { ?> · <?php echo $esc(__('his_ide_submitted')); ?><?php } ?>
                <?php } ?>
            </p>
            <?php if (empty($entry['matches']) && !empty($entry['journal'])) { ?><div class="alert alert-warning" id="his-ide-mismatch"><?php echo $esc(__('his_ide_mismatch')); ?></div><?php } ?>
            <?php if (!empty($entry['journal_lines'])) { ?>
            <div class="table-responsive"><table class="rateb-matrix-table" id="his-ide-journal-lines">
                <thead><tr><th><?php echo $esc(__('his_ide_account')); ?></th><th><?php echo $esc(__('his_ide_cost_center')); ?></th><th><?php echo $esc(__('his_ide_debit')); ?></th><th><?php echo $esc(__('his_ide_credit')); ?></th></tr></thead>
                <tbody>
                <?php foreach ($entry['journal_lines'] as $line) { ?>
                    <tr>
                        <td><?php echo $esc($label(['code' => $line['account_code'], 'name' => $line['account_name'], 'name_ar' => $line['account_name_ar']])); ?></td>
                        <td><?php echo $esc($centerLabel((int) $line['cost_center_id'])); ?></td>
                        <td><?php echo $money($line['debit']); ?></td>
                        <td><?php echo $money($line['credit']); ?></td>
                    </tr>
                <?php } ?>
                </tbody>
            </table></div>
            <?php } ?>
            <?php if ($canManage) { ?>
            <div class="d-flex flex-wrap gap-2 mt-3">
                <?php if (!empty($entry['submittable'])) { ?>
                <form method="post" action="<?php echo $esc($path($basePath . '/submit')); ?>"><?php echo $hidden(['entry_id' => (int) $entry['id'], 'facility_id' => (int) $entry['branch_id']]); ?><button class="btn btn-primary" id="his-ide-submit" type="submit"><?php echo $esc(__('his_ide_submit')); ?></button></form>
                <?php } ?>
                <?php if (!empty($entry['cancellable'])) { ?>
                <form method="post" action="<?php echo $esc($path($basePath . '/cancel')); ?>"><?php echo $hidden(['entry_id' => (int) $entry['id'], 'facility_id' => (int) $entry['branch_id']]); ?><button class="btn btn-outline-danger" id="his-ide-cancel" type="submit"><?php echo $esc(__('his_ide_cancel')); ?></button></form>
                <?php } ?>
                <?php if (!empty($entry['reversible'])) { ?>
                <form method="post" action="<?php echo $esc($path($basePath . '/reverse')); ?>" class="d-flex gap-2 align-items-end"><?php echo $hidden(['entry_id' => (int) $entry['id'], 'facility_id' => (int) $entry['branch_id']]); ?>
                    <div><label class="form-label" for="his-ide-reverse-date"><?php echo $esc(__('his_ide_reverse_date')); ?></label><input class="form-control" id="his-ide-reverse-date" type="date" name="entry_date" required></div>
                    <button class="btn btn-outline-primary" id="his-ide-reverse" type="submit"><?php echo $esc(__('his_ide_reverse')); ?></button>
                </form>
                <?php } ?>
            </div>
            <?php } ?>
        </div></div>
        <?php } ?>

        <div class="rateb-card"><div class="rateb-card-body">
            <h2 class="h6"><?php echo $esc(__('his_ide_entries')); ?></h2>
            <div class="table-responsive"><table class="rateb-matrix-table" id="his-ide-list">
                <thead><tr><th>#</th><th><?php echo $esc(__('his_ide_facility')); ?></th><th><?php echo $esc(__('his_ide_from')); ?></th><th><?php echo $esc(__('his_ide_to')); ?></th><th><?php echo $esc(__('his_ide_amount')); ?></th><th><?php echo $esc(__('his_ide_date')); ?></th><th><?php echo $esc(__('his_ide_status')); ?></th><th><?php echo $esc(__('his_ide_journal')); ?></th></tr></thead>
                <tbody>
                <?php foreach ($entries as $row) { ?>
                    <tr>
                        <td><a href="<?php echo $esc($url(['entry_id' => (int) $row['id'], 'facility_id' => (int) $row['branch_id']])); ?>"><?php echo (int) $row['id']; ?></a></td>
                        <td><?php echo $esc($facilities[(int) $row['branch_id']]['name'] ?? (string) $row['branch_id']); ?></td>
                        <td><?php echo $esc($centerLabel((int) $row['from_cost_center_id'])); ?></td>
                        <td><?php echo $esc($centerLabel((int) $row['to_cost_center_id'])); ?></td>
                        <td><?php echo $money($row['amount']); ?></td>
                        <td><span dir="ltr"><?php echo $esc((string) $row['entry_date']); ?></span></td>
                        <td><?php echo $esc(__('his_ide_status_' . $row['status'])); ?></td>
                        <td><?php echo $esc((string) ($row['entry_no'] ?? '')); ?> <?php echo $esc((string) ($row['journal_status'] ?? '')); ?></td>
                    </tr>
                <?php } ?>
                </tbody>
            </table></div>
        </div></div>
    <?php } ?>
</div>
