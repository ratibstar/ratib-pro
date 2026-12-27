<?php
declare(strict_types=1);

$platform = !empty($platform);
$needsCompany = !empty($needsCompany);
$selectedCompanyId = (int) ($selectedCompanyId ?? 0);
$userNames = is_array($userNames ?? null) ? $userNames : [];
$filters = is_array($filters ?? null) ? $filters : [];
$list = is_array($list ?? null) ? $list : ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
$rows = is_array($list['rows'] ?? null) ? $list['rows'] : [];
$chain = is_array($chain ?? null) ? $chain : ['ok' => false, 'entries' => 0, 'reason' => null];
$actions = is_array($actions ?? null) ? $actions : [];
$facilities = is_array($facilities ?? null) ? $facilities : [];
$units = is_array($units ?? null) ? $units : [];
$unitNames = is_array($unitNames ?? null) ? $unitNames : [];
$facilityNames = [];
foreach ($facilities as $facility) {
    $facilityNames[(int) ($facility['id'] ?? 0)] = (string) ($facility['name'] ?? '');
}
$detail = is_array($detail ?? null) ? $detail : null;
$blocked = isset($blocked) && is_string($blocked) ? $blocked : null;
$error = isset($error) && is_string($error) ? $error : null;
$verified = !empty($verified);
$csrf = (string) ($csrf ?? '');
$esc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$base = rateb_app_url('his/audit');
$companyQuery = ($platform && $selectedCompanyId > 0) ? ['company_id' => $selectedCompanyId] : [];
$join = static function (string $url, array $query) use ($companyQuery): string {
    $query = $companyQuery + $query;

    return $query === [] ? $url : $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
};
$userLabel = static function (?int $userId) use ($userNames): string {
    if ($userId === null || $userId < 1) {
        return '—';
    }
    $name = trim((string) ($userNames[$userId] ?? ''));

    return $name !== '' ? $name : __('his_audit_user_unavailable');
};
$queryBase = array_filter([
    'date_from' => (string) ($filters['date_from'] ?? ''),
    'date_to' => (string) ($filters['date_to'] ?? ''),
    'user_id' => (int) ($filters['user_id'] ?? 0) ?: null,
    'action' => (string) ($filters['action'] ?? ''),
    'branch_id' => (int) ($filters['branch_id'] ?? 0) ?: null,
    'org_unit_id' => (int) ($filters['org_unit_id'] ?? 0) ?: null,
    'result' => (string) ($filters['result'] ?? ''),
], static fn ($value): bool => $value !== null && $value !== '');
$results = ['', 'recorded', 'sensitive', 'denied'];
?>
<div class="rateb-his-page">
    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <p class="mb-2"><a href="<?php echo $esc(rateb_app_url('his')); ?>"><?php echo $esc(__('his_nav')); ?></a></p>
            <h1 class="h5 mb-2"><?php echo $esc(__('his_nav_audit')); ?></h1>
            <p class="text-muted mb-0"><?php echo $esc(__('his_audit_intro')); ?></p>
        </div>
    </div>

    <?php if ($verified) { ?>
        <div class="alert alert-success"><?php echo $esc(__('his_audit_verified')); ?></div>
    <?php } ?>
    <?php if ($error !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_audit_error_' . $error)); ?></div>
    <?php } ?>
    <?php if ($blocked !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_audit_unavailable')); ?></div>
    <?php } ?>

    <?php
    $platformAction = $base;
    $platformTitle = __('his_audit_platform_title');
    $platformNote = __('his_audit_platform_note');
    require __DIR__ . '/platform-company.php';
    ?>
    <?php if (!$needsCompany) { ?>
        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_audit_chain_title')); ?></h2>
                <?php if (!empty($chain['ok'])) { ?>
                    <p class="text-success mb-2"><?php echo $esc(__('his_audit_chain_ok')); ?></p>
                <?php } else { ?>
                    <p class="text-warning mb-2"><?php echo $esc(__('his_audit_chain_bad')); ?></p>
                <?php } ?>
                <p class="text-muted mb-2"><?php echo $esc(__('his_audit_chain_entries')); ?>: <?php echo (int) ($chain['entries'] ?? 0); ?></p>
                <?php if (!empty($chain['reason'])) { ?>
                    <p class="text-muted mb-2"><?php echo $esc((string) $chain['reason']); ?></p>
                <?php } ?>
                <form method="post" action="<?php echo $esc(rateb_app_url('his/audit/verify')); ?>">
                    <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                    <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                    <button class="btn btn-outline-primary btn-sm" type="submit"><?php echo $esc(__('his_audit_verify')); ?></button>
                </form>
                <p class="text-muted small mt-2 mb-0"><?php echo $esc(__('his_audit_export_unavailable')); ?></p>
            </div>
        </div>

        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <form method="get" action="<?php echo $esc($base); ?>" class="row g-2 align-items-end">
                    <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_audit_date_from')); ?></label>
                        <input class="form-control" type="date" name="date_from" value="<?php echo $esc((string) ($filters['date_from'] ?? '')); ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_audit_date_to')); ?></label>
                        <input class="form-control" type="date" name="date_to" value="<?php echo $esc((string) ($filters['date_to'] ?? '')); ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_audit_user')); ?></label>
                        <input class="form-control" type="number" min="1" name="user_id" value="<?php echo (int) ($filters['user_id'] ?? 0) ?: ''; ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_audit_action')); ?></label>
                        <select class="form-select" name="action">
                            <option value=""><?php echo $esc(__('his_audit_all')); ?></option>
                            <?php foreach ($actions as $action) { ?>
                                <option value="<?php echo $esc($action); ?>"<?php echo ((string) ($filters['action'] ?? '')) === (string) $action ? ' selected' : ''; ?>><?php echo $esc($action); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_audit_facility')); ?></label>
                        <select class="form-select" name="branch_id">
                            <option value="0"><?php echo $esc(__('his_audit_all')); ?></option>
                            <?php foreach ($facilities as $facility) { ?>
                                <option value="<?php echo (int) $facility['id']; ?>"<?php echo (int) ($filters['branch_id'] ?? 0) === (int) $facility['id'] ? ' selected' : ''; ?>><?php echo $esc((string) ($facility['name'] ?? $facility['code'] ?? $facility['id'])); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_audit_department')); ?></label>
                        <select class="form-select" name="org_unit_id">
                            <option value="0"><?php echo $esc(__('his_audit_all')); ?></option>
                            <?php foreach ($units as $unit) { ?>
                                <option value="<?php echo (int) $unit['id']; ?>"<?php echo (int) ($filters['org_unit_id'] ?? 0) === (int) $unit['id'] ? ' selected' : ''; ?>><?php echo $esc((string) ($unit['display_name'] ?? $unit['name'] ?? $unit['code'] ?? __('his_facility_unknown_unit'))); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_audit_result')); ?></label>
                        <select class="form-select" name="result">
                            <?php foreach ($results as $result) { ?>
                                <option value="<?php echo $esc($result); ?>"<?php echo ((string) ($filters['result'] ?? '')) === $result ? ' selected' : ''; ?>><?php echo $esc($result === '' ? __('his_audit_all') : __('his_audit_result_' . $result)); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-outline-primary" type="submit"><?php echo $esc(__('his_audit_filter')); ?></button>
                    </div>
                </form>
            </div>
        </div>

        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_audit_list')); ?></h2>
                <p class="text-muted"><?php echo $esc(__('his_audit_total')); ?>: <?php echo (int) ($list['total'] ?? 0); ?></p>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead>
                            <tr>
                                <th><?php echo $esc(__('his_audit_seq')); ?></th>
                                <th><?php echo $esc(__('his_audit_when')); ?></th>
                                <th><?php echo $esc(__('his_audit_user')); ?></th>
                                <th><?php echo $esc(__('his_audit_action')); ?></th>
                                <th><?php echo $esc(__('his_audit_facility')); ?></th>
                                <th><?php echo $esc(__('his_audit_result')); ?></th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if ($rows === []) { ?>
                            <tr><td colspan="7" class="text-muted"><?php echo $esc(__('his_audit_empty')); ?></td></tr>
                        <?php } ?>
                        <?php foreach ($rows as $row) {
                            $result = (string) ($row['result'] ?? 'recorded');
                            $detailQuery = $queryBase;
                            $detailQuery['id'] = (int) ($row['id'] ?? 0);
                            $detailQuery['page'] = (int) ($list['page'] ?? 1);
                            ?>
                            <tr class="<?php echo $result === 'denied' ? 'table-warning' : ($result === 'sensitive' ? 'table-info' : ''); ?>">
                                <td><?php echo (int) ($row['chain_seq'] ?? 0); ?></td>
                                <td><?php echo $esc((string) ($row['created_at'] ?? '')); ?></td>
                                <td><?php echo $esc($userLabel($row['user_id'] !== null ? (int) $row['user_id'] : null)); ?></td>
                                <td><?php echo $esc((string) ($row['action'] ?? '')); ?></td>
                                <td><?php
                                    if ($row['branch_id'] === null) {
                                        echo '—';
                                    } else {
                                        $facilityLabel = trim((string) ($facilityNames[(int) $row['branch_id']] ?? ''));
                                        echo $esc($facilityLabel !== '' ? $facilityLabel : __('his_facility_unknown_facility'));
                                    }
                                ?></td>
                                <td><?php echo $esc(__('his_audit_result_' . $result)); ?></td>
                                <td><a href="<?php echo $esc($join($base, $detailQuery)); ?>"><?php echo $esc(__('his_audit_details')); ?></a></td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
                <?php if ((int) ($list['pages'] ?? 1) > 1) { ?>
                    <nav class="mt-3" aria-label="<?php echo $esc(__('his_audit_pages')); ?>">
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
                    <h2 class="h6 mb-2"><?php echo $esc(__('his_audit_detail')); ?></h2>
                    <p class="mb-1"><?php echo $esc(__('his_audit_user')); ?>: <?php echo $esc($userLabel($detail['user_id'] !== null ? (int) $detail['user_id'] : null)); ?></p>
                    <p class="mb-1"><?php echo $esc(__('his_audit_action')); ?>: <?php echo $esc((string) ($detail['action'] ?? '')); ?></p>
                    <p class="mb-1"><?php echo $esc(__('his_audit_resource')); ?>: <?php echo $esc((string) ($detail['resource_type'] ?? '')); ?> <?php echo $esc((string) ($detail['resource_id'] ?? '')); ?></p>
                    <p class="mb-1"><?php echo $esc(__('his_audit_sensitivity')); ?>: <?php echo $esc((string) ($detail['sensitivity'] ?? '')); ?></p>
                    <p class="mb-1"><?php echo $esc(__('his_audit_result')); ?>: <?php echo $esc(__('his_audit_result_' . (string) ($detail['result'] ?? 'recorded'))); ?></p>
                    <p class="mb-1"><?php echo $esc(__('his_audit_ip')); ?>: <?php echo $esc((string) ($detail['ip_address'] ?? '—')); ?></p>
                    <p class="mb-1"><?php echo $esc(__('his_audit_agent')); ?>: <?php echo $esc((string) ($detail['user_agent'] ?? '—')); ?></p>
                    <p class="mb-1"><?php echo $esc(__('his_audit_prev_hash')); ?>: <span class="text-break"><?php echo $esc((string) ($detail['prev_hash'] ?? '')); ?></span></p>
                    <p class="mb-1"><?php echo $esc(__('his_audit_entry_hash')); ?>: <span class="text-break"><?php echo $esc((string) ($detail['entry_hash'] ?? '')); ?></span></p>
                    <?php if (!empty($detail['payload_withheld'])) { ?>
                        <p class="text-warning"><?php echo $esc(__('his_audit_payload_withheld')); ?></p>
                    <?php } ?>
                    <?php if (!empty($detail['payload']) && is_array($detail['payload'])) { ?>
                        <div class="table-responsive">
                            <table class="table table-sm mb-0">
                                <tbody>
                                <?php foreach ($detail['payload'] as $key => $value) { ?>
                                    <tr>
                                        <th><?php echo $esc((string) $key); ?></th>
                                        <td><?php echo $esc((string) $value); ?></td>
                                    </tr>
                                <?php } ?>
                                </tbody>
                            </table>
                        </div>
                    <?php } ?>
                </div>
            </div>
        <?php } ?>
    <?php } ?>
</div>
