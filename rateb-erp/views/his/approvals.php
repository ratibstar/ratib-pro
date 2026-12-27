<?php
declare(strict_types=1);

$platform = !empty($platform);
$needsCompany = !empty($needsCompany);
$selectedCompanyId = (int) ($selectedCompanyId ?? 0);
$filters = is_array($filters ?? null) ? $filters : [];
$list = is_array($list ?? null) ? $list : ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
$rows = is_array($list['rows'] ?? null) ? $list['rows'] : [];
$detail = is_array($detail ?? null) ? $detail : null;
$facilities = is_array($facilities ?? null) ? $facilities : [];
$units = is_array($units ?? null) ? $units : [];
$unitNames = is_array($unitNames ?? null) ? $unitNames : [];
$facilityNames = [];
foreach ($facilities as $facility) {
    $facilityNames[(int) ($facility['id'] ?? 0)] = (string) ($facility['name'] ?? '');
}
$blocked = isset($blocked) && is_string($blocked) ? $blocked : null;
$error = isset($error) && is_string($error) ? $error : null;
$saved = !empty($saved);
$csrf = (string) ($csrf ?? '');
$userId = (int) ($userId ?? 0);
$esc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$base = rateb_app_url('his/approvals');
$companyQuery = ($platform && $selectedCompanyId > 0) ? ['company_id' => $selectedCompanyId] : [];
$join = static function (string $url, array $query) use ($companyQuery): string {
    $query = $companyQuery + $query;

    return $query === [] ? $url : $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
};
$statuses = ['', 'draft', 'submitted', 'pending', 'approved', 'rejected', 'cancelled', 'archived'];
$unitLabel = static function (array $unit) use ($facilityNames): string {
    $name = trim((string) ($unit['display_name'] ?? $unit['code'] ?? $unit['id'] ?? ''));
    $facility = trim((string) ($unit['facility_name'] ?? $facilityNames[(int) ($unit['branch_id'] ?? 0)] ?? ''));

    return $facility !== '' ? $facility . ' — ' . $name : $name;
};
$queryBase = [];
if ((string) ($filters['status'] ?? '') !== '') {
    $queryBase['status'] = (string) $filters['status'];
}
if ((int) ($filters['branch_id'] ?? 0) > 0) {
    $queryBase['branch_id'] = (int) $filters['branch_id'];
}
if ((int) ($filters['org_unit_id'] ?? 0) > 0) {
    $queryBase['org_unit_id'] = (int) $filters['org_unit_id'];
}
?>
<div class="rateb-his-page">
    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <p class="mb-2"><a href="<?php echo $esc(rateb_app_url('his')); ?>"><?php echo $esc(__('his_nav')); ?></a></p>
            <h1 class="h5 mb-2"><?php echo $esc(__('his_nav_approvals')); ?></h1>
            <p class="text-muted mb-0"><?php echo $esc(__('his_approvals_intro')); ?></p>
        </div>
    </div>

    <?php if ($saved) { ?>
        <div class="alert alert-success"><?php echo $esc(__('his_approvals_saved')); ?></div>
    <?php } ?>
    <?php if ($error !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_approvals_error_' . $error)); ?></div>
    <?php } ?>
    <?php if ($blocked !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_approvals_unavailable')); ?></div>
    <?php } ?>

    <?php
    $platformAction = $base;
    $platformTitle = __('his_approvals_platform_title');
    $platformNote = __('his_approvals_platform_note');
    require __DIR__ . '/platform-company.php';
    ?>
    <?php if (!$needsCompany) { ?>
        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_approvals_submit')); ?></h2>
                <form method="post" action="<?php echo $esc(rateb_app_url('his/approvals/act')); ?>" class="row g-2 align-items-end">
                    <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                    <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                    <input type="hidden" name="action" value="submit">
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_approvals_facility')); ?></label>
                        <select class="form-select" name="branch_id" required>
                            <option value=""><?php echo $esc(__('his_approvals_choose')); ?></option>
                            <?php foreach ($facilities as $facility) { ?>
                                <option value="<?php echo (int) $facility['id']; ?>"><?php echo $esc((string) ($facility['name'] ?? $facility['id'])); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_approvals_department')); ?></label>
                        <select class="form-select" name="org_unit_id" required>
                            <option value=""><?php echo $esc(__('his_approvals_choose')); ?></option>
                            <?php foreach ($units as $unit) { ?>
                                <option value="<?php echo (int) $unit['id']; ?>"><?php echo $esc($unitLabel($unit)); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_approvals_title')); ?></label>
                        <input class="form-control" name="title" maxlength="190" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_approvals_notes')); ?></label>
                        <input class="form-control" name="notes" maxlength="500">
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-primary" type="submit"><?php echo $esc(__('his_approvals_submit')); ?></button>
                    </div>
                </form>
                <p class="text-muted small mt-2 mb-0"><?php echo $esc(__('his_approvals_department_hint')); ?></p>
            </div>
        </div>

        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <form method="get" action="<?php echo $esc($base); ?>" class="row g-2 align-items-end">
                    <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_approvals_status')); ?></label>
                        <select class="form-select" name="status">
                            <?php foreach ($statuses as $status) { ?>
                                <option value="<?php echo $esc($status); ?>"<?php echo ((string) ($filters['status'] ?? '')) === $status ? ' selected' : ''; ?>><?php echo $esc($status === '' ? __('his_approvals_all') : __('his_approvals_status_' . $status)); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_approvals_facility')); ?></label>
                        <select class="form-select" name="branch_id">
                            <option value="0"><?php echo $esc(__('his_approvals_all')); ?></option>
                            <?php foreach ($facilities as $facility) { ?>
                                <option value="<?php echo (int) $facility['id']; ?>"<?php echo (int) ($filters['branch_id'] ?? 0) === (int) $facility['id'] ? ' selected' : ''; ?>><?php echo $esc((string) ($facility['name'] ?? $facility['id'])); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_approvals_department')); ?></label>
                        <select class="form-select" name="org_unit_id">
                            <option value="0"><?php echo $esc(__('his_approvals_all')); ?></option>
                            <?php foreach ($units as $unit) { ?>
                                <option value="<?php echo (int) $unit['id']; ?>"<?php echo (int) ($filters['org_unit_id'] ?? 0) === (int) $unit['id'] ? ' selected' : ''; ?>><?php echo $esc($unitLabel($unit)); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <button class="btn btn-outline-primary" type="submit"><?php echo $esc(__('his_approvals_filter')); ?></button>
                    </div>
                </form>
            </div>
        </div>

        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_approvals_list')); ?></h2>
                <p class="text-muted"><?php echo $esc(__('his_approvals_total')); ?>: <?php echo (int) ($list['total'] ?? 0); ?></p>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead>
                            <tr>
                                <th><?php echo $esc(__('his_approvals_number')); ?></th>
                                <th><?php echo $esc(__('his_approvals_title')); ?></th>
                                <th><?php echo $esc(__('his_approvals_facility')); ?></th>
                                <th><?php echo $esc(__('his_approvals_department')); ?></th>
                                <th><?php echo $esc(__('his_approvals_status')); ?></th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if ($rows === []) { ?>
                            <tr><td colspan="6" class="text-muted"><?php echo $esc(__('his_approvals_empty')); ?></td></tr>
                        <?php } ?>
                        <?php foreach ($rows as $row) { ?>
                            <tr>
                                <td><?php echo $esc((string) ($row['request_no'] ?? '')); ?></td>
                                <td><?php echo !empty($row['withheld']) ? $esc(__('his_approvals_withheld')) : $esc((string) ($row['title'] ?? '')); ?></td>
                                <td><?php
                                    if ($row['branch_id'] === null) {
                                        echo '—';
                                    } else {
                                        $facilityLabel = trim((string) ($facilityNames[(int) $row['branch_id']] ?? ''));
                                        echo $esc($facilityLabel !== '' ? $facilityLabel : __('his_facility_unknown_facility'));
                                    }
                                ?></td>
                                <td><?php
                                    if ($row['org_unit_id'] === null) {
                                        echo '—';
                                    } else {
                                        $unitLabel = trim((string) ($unitNames[(int) $row['org_unit_id']] ?? ''));
                                        echo $esc($unitLabel !== '' ? $unitLabel : __('his_facility_unknown_unit'));
                                    }
                                ?></td>
                                <td><?php echo $esc(__('his_approvals_status_' . (string) ($row['workflow_status'] ?? 'draft'))); ?></td>
                                <td><a href="<?php echo $esc($join($base, ['id' => (int) $row['id']])); ?>"><?php echo $esc(__('his_approvals_details')); ?></a></td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
                <?php if ((int) ($list['pages'] ?? 1) > 1) { ?>
                    <nav class="mt-3" aria-label="<?php echo $esc(__('his_approvals_pages')); ?>">
                        <?php for ($page = 1; $page <= (int) $list['pages']; $page++) {
                            $pageQuery = $queryBase;
                            $pageQuery['page'] = $page;
                            ?>
                            <a class="btn btn-sm <?php echo $page === (int) $list['page'] ? 'btn-primary' : 'btn-outline-secondary'; ?>" href="<?php echo $esc($join($base, $pageQuery)); ?>"><?php echo $page; ?></a>
                        <?php } ?>
                    </nav>
                <?php } ?>
            </div>
        </div>

        <?php if ($detail !== null) { ?>
            <div class="rateb-card mb-3">
                <div class="rateb-card-body">
                    <h2 class="h6 mb-2"><?php echo $esc(__('his_approvals_details')); ?></h2>
                    <p class="mb-1"><?php echo $esc(__('his_approvals_number')); ?>: <?php echo $esc((string) ($detail['request_no'] ?? '')); ?></p>
                    <p class="mb-1"><?php echo $esc(__('his_approvals_status')); ?>: <?php echo $esc(__('his_approvals_status_' . (string) ($detail['workflow_status'] ?? 'draft'))); ?></p>
                    <p class="mb-1"><?php echo $esc(__('his_approvals_requester')); ?>: <?php echo $detail['requester_user_id'] !== null ? (int) $detail['requester_user_id'] : '—'; ?></p>
                    <?php if (!empty($detail['withheld'])) { ?>
                        <p class="text-warning"><?php echo $esc(__('his_approvals_withheld')); ?></p>
                    <?php } else { ?>
                        <p class="mb-1"><?php echo $esc(__('his_approvals_title')); ?>: <?php echo $esc((string) ($detail['title'] ?? '')); ?></p>
                        <p class="mb-1"><?php echo $esc(__('his_approvals_notes')); ?>: <?php echo $esc((string) ($detail['notes'] ?? '')); ?></p>
                    <?php } ?>
                    <?php
                    $status = (string) ($detail['workflow_status'] ?? '');
                    $requester = (int) ($detail['requester_user_id'] ?? 0);
                    $actions = [];
                    if ($status === 'pending' && $requester !== $userId) {
                        $actions = ['approve', 'reject'];
                    } elseif ($status === 'rejected') {
                        $actions = ['return'];
                    } elseif ($status === 'draft' && $requester === $userId) {
                        $actions = ['resubmit'];
                    }
                    foreach ($actions as $action) {
                        ?>
                        <form method="post" action="<?php echo $esc(rateb_app_url('his/approvals/act')); ?>" class="d-inline-block me-2 mt-2">
                            <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                            <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                            <input type="hidden" name="action" value="<?php echo $esc($action); ?>">
                            <input type="hidden" name="id" value="<?php echo (int) $detail['id']; ?>">
                            <input class="form-control form-control-sm d-inline-block w-auto" name="reason" maxlength="240" placeholder="<?php echo $esc(__('his_approvals_reason')); ?>">
                            <button class="btn btn-outline-primary btn-sm" type="submit"><?php echo $esc(__('his_approvals_action_' . $action)); ?></button>
                        </form>
                    <?php } ?>
                </div>
            </div>
        <?php } ?>
    <?php } ?>
</div>
