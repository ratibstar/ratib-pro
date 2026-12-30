<?php
declare(strict_types=1);

$platform = !empty($platform);
$needsCompany = !empty($needsCompany);
$selectedCompanyId = (int) ($selectedCompanyId ?? 0);
$filters = is_array($filters ?? null) ? $filters : [];
$rows = is_array($rows ?? null) ? $rows : [];
$patients = is_array($patients ?? null) ? $patients : [];
$facilities = is_array($facilities ?? null) ? $facilities : [];
$detail = is_array($detail ?? null) ? $detail : null;
$canManage = !empty($canManage);
$blocked = isset($blocked) && is_string($blocked) ? $blocked : null;
$error = isset($error) && is_string($error) ? $error : null;
$saved = !empty($saved);
$csrf = (string) ($csrf ?? '');
$esc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$locale = function_exists('rateb_locale') ? (string) rateb_locale() : 'ar';
$isAr = str_starts_with(strtolower($locale), 'ar');
$base = rateb_app_url('his/encounters');
$companyQuery = ($platform && $selectedCompanyId > 0) ? ['company_id' => $selectedCompanyId] : [];
$join = static function (string $url, array $query) use ($companyQuery): string {
    $query = $companyQuery + $query;

    return $query === [] ? $url : $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
};
$label = static function (array $row) use ($isAr): string {
    $ar = trim((string) ($row['name_ar'] ?? ''));
    if ($isAr && $ar !== '') {
        return $ar;
    }

    return (string) ($row['name_en'] ?? '');
};
$next = [
    'planned' => ['arrived', 'cancelled'],
    'arrived' => ['in_progress', 'cancelled'],
    'in_progress' => ['finished', 'cancelled'],
];
?>
<div class="rateb-his-page">
    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <p class="mb-2"><a href="<?php echo $esc(rateb_app_url('his')); ?>"><?php echo $esc(__('his_nav')); ?></a></p>
            <h1 class="h5 mb-2"><?php echo $esc(__('his_nav_encounters')); ?></h1>
            <p class="text-muted mb-0"><?php echo $esc(__('his_encounter_intro')); ?></p>
        </div>
    </div>

    <?php if ($saved) { ?>
        <div class="alert alert-success"><?php echo $esc(__('his_encounter_saved')); ?></div>
    <?php } ?>
    <?php if ($error !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_encounter_error_' . $error)); ?></div>
    <?php } ?>
    <?php if ($blocked !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_encounter_unavailable')); ?></div>
    <?php } ?>

    <?php
    $platformAction = $base;
    $platformTitle = __('his_encounter_platform_title');
    $platformNote = __('his_encounter_platform_note');
    require __DIR__ . '/platform-company.php';
    ?>
    <?php if (!$needsCompany) { ?>
        <?php if ($canManage) { ?>
        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_encounter_add')); ?></h2>
                <form method="post" action="<?php echo $esc(rateb_app_url('his/encounters/save')); ?>" class="row g-2 align-items-end">
                    <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                    <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                    <div class="col-md-4">
                        <label class="form-label"><?php echo $esc(__('his_encounter_patient')); ?></label>
                        <select class="form-select" name="patient_id" required>
                            <option value=""><?php echo $esc(__('his_encounter_patient')); ?></option>
                            <?php foreach ($patients as $patient) { ?>
                                <option value="<?php echo (int) $patient['id']; ?>"><?php echo $esc(($patient['mrn'] ?? '') . ' — ' . $label($patient)); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_encounter_facility')); ?></label>
                        <select class="form-select" name="branch_id" required>
                            <option value=""><?php echo $esc(__('his_encounter_facility')); ?></option>
                            <?php foreach ($facilities as $facility) { ?>
                                <option value="<?php echo (int) $facility['id']; ?>"><?php echo $esc($facility['name']); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_encounter_type')); ?></label>
                        <select class="form-select" name="encounter_type" required>
                            <?php foreach (['outpatient', 'emergency', 'inpatient', 'diagnostic'] as $type) { ?>
                                <option value="<?php echo $esc($type); ?>"><?php echo $esc(__('his_encounter_type_' . $type)); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-primary" type="submit"><?php echo $esc(__('his_encounter_save')); ?></button>
                    </div>
                </form>
            </div>
        </div>
        <?php } ?>

        <?php if ($detail) { ?>
        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_encounter_detail')); ?></h2>
                <p class="mb-1"><?php echo $esc(__('his_encounter_id')); ?>: <?php echo (int) $detail['id']; ?></p>
                <p class="mb-1"><?php echo $esc(($detail['mrn'] ?? '') . ' — ' . $label($detail)); ?></p>
                <p class="mb-1"><?php echo $esc(__('his_encounter_type_' . (string) ($detail['encounter_type'] ?? 'outpatient'))); ?> · <?php echo $esc(__('his_encounter_status_' . (string) ($detail['status'] ?? 'planned'))); ?></p>
                <p class="text-muted"><?php echo $esc(__('his_encounter_charge_ref')); ?></p>
                <?php if ($canManage) { ?>
                    <?php foreach ($next[(string) ($detail['status'] ?? '')] ?? [] as $status) { ?>
                        <form method="post" action="<?php echo $esc(rateb_app_url('his/encounters/status')); ?>" class="d-inline">
                            <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                            <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                            <input type="hidden" name="id" value="<?php echo (int) $detail['id']; ?>">
                            <input type="hidden" name="status" value="<?php echo $esc($status); ?>">
                            <button class="btn btn-outline-primary btn-sm" type="submit"><?php echo $esc(__('his_encounter_status_' . $status)); ?></button>
                        </form>
                    <?php } ?>
                <?php } ?>
            </div>
        </div>
        <?php } ?>

        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_encounter_list')); ?></h2>
                <?php if ($rows === []) { ?>
                    <p class="text-muted mb-0"><?php echo $esc(__('his_encounter_empty')); ?></p>
                <?php } else { ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th><?php echo $esc(__('his_encounter_id')); ?></th>
                                    <th><?php echo $esc(__('his_patient_mrn')); ?></th>
                                    <th><?php echo $esc(__('his_encounter_type')); ?></th>
                                    <th><?php echo $esc(__('his_patient_status')); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $row) { ?>
                                    <tr>
                                        <td><a href="<?php echo $esc($join($base, ['id' => (int) $row['id']])); ?>"><?php echo (int) $row['id']; ?></a></td>
                                        <td><?php echo $esc(($row['mrn'] ?? '') . ' — ' . $label($row)); ?></td>
                                        <td><?php echo $esc(__('his_encounter_type_' . (string) ($row['encounter_type'] ?? 'outpatient'))); ?></td>
                                        <td><?php echo $esc(__('his_encounter_status_' . (string) ($row['status'] ?? 'planned'))); ?></td>
                                    </tr>
                                <?php } ?>
                            </tbody>
                        </table>
                    </div>
                <?php } ?>
            </div>
        </div>
        <p class="text-muted"><?php echo $esc(__('his_encounter_chart_closed')); ?></p>
    <?php } ?>
</div>
