<?php
declare(strict_types=1);

$platform = !empty($platform);
$needsCompany = !empty($needsCompany);
$selectedCompanyId = (int) ($selectedCompanyId ?? 0);
$filters = is_array($filters ?? null) ? $filters : [];
$rows = is_array($rows ?? null) ? $rows : [];
$detail = is_array($detail ?? null) ? $detail : null;
$duplicates = is_array($duplicates ?? null) ? $duplicates : [];
$canManage = !empty($canManage);
$blocked = isset($blocked) && is_string($blocked) ? $blocked : null;
$error = isset($error) && is_string($error) ? $error : null;
$saved = !empty($saved);
$csrf = (string) ($csrf ?? '');
$esc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$locale = function_exists('rateb_locale') ? (string) rateb_locale() : 'ar';
$isAr = str_starts_with(strtolower($locale), 'ar');
$base = rateb_app_url('his/patients');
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
?>
<div class="rateb-his-page">
    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <p class="mb-2"><a href="<?php echo $esc(rateb_app_url('his')); ?>"><?php echo $esc(__('his_nav')); ?></a></p>
            <h1 class="h5 mb-2"><?php echo $esc(__('his_nav_patients')); ?></h1>
            <p class="text-muted mb-0"><?php echo $esc(__('his_patient_intro')); ?></p>
        </div>
    </div>

    <?php if ($saved) { ?>
        <div class="alert alert-success"><?php echo $esc(__('his_patient_saved')); ?></div>
    <?php } ?>
    <?php if ($error !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_patient_error_' . $error)); ?></div>
    <?php } ?>
    <?php if ($blocked !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_patient_unavailable')); ?></div>
    <?php } ?>

    <?php
    $platformAction = $base;
    $platformTitle = __('his_patient_platform_title');
    $platformNote = __('his_patient_platform_note');
    require __DIR__ . '/platform-company.php';
    ?>
    <?php if (!$needsCompany) { ?>
        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <form method="get" action="<?php echo $esc($base); ?>" class="row g-2 align-items-end">
                    <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                    <div class="col-md-4">
                        <label class="form-label"><?php echo $esc(__('his_patient_search')); ?></label>
                        <input class="form-control" name="q" value="<?php echo $esc($filters['q'] ?? ''); ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_patient_status')); ?></label>
                        <select class="form-select" name="status">
                            <option value=""><?php echo $esc(__('his_patient_status_all')); ?></option>
                            <option value="active"<?php echo (($filters['status'] ?? '') === 'active') ? ' selected' : ''; ?>><?php echo $esc(__('his_patient_status_active')); ?></option>
                            <option value="inactive"<?php echo (($filters['status'] ?? '') === 'inactive') ? ' selected' : ''; ?>><?php echo $esc(__('his_patient_status_inactive')); ?></option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-outline-primary" type="submit"><?php echo $esc(__('his_patient_search_btn')); ?></button>
                    </div>
                </form>
            </div>
        </div>

        <?php if ($duplicates !== []) { ?>
            <div class="alert alert-warning">
                <p class="mb-2"><?php echo $esc(__('his_patient_duplicate_found')); ?></p>
                <ul class="mb-0">
                    <?php foreach ($duplicates as $match) { ?>
                        <li><?php echo $esc(($match['mrn'] ?? '') . ' — ' . $label($match)); ?></li>
                    <?php } ?>
                </ul>
            </div>
        <?php } ?>

        <?php if ($canManage) { ?>
        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc($detail ? __('his_patient_edit') : __('his_patient_add')); ?></h2>
                <form method="post" action="<?php echo $esc(rateb_app_url('his/patients/save')); ?>" class="row g-2">
                    <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                    <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                    <?php if ($detail) { ?><input type="hidden" name="id" value="<?php echo (int) $detail['id']; ?>"><?php } ?>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_patient_name_en')); ?></label>
                        <input class="form-control" name="name_en" maxlength="150" required value="<?php echo $esc($detail['name_en'] ?? ''); ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_patient_name_ar')); ?></label>
                        <input class="form-control" name="name_ar" maxlength="150" value="<?php echo $esc($detail['name_ar'] ?? ''); ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_patient_sex')); ?></label>
                        <select class="form-select" name="sex" required>
                            <?php foreach (['male', 'female', 'unknown'] as $sex) { ?>
                                <option value="<?php echo $esc($sex); ?>"<?php echo (($detail['sex'] ?? '') === $sex) ? ' selected' : ''; ?>><?php echo $esc(__('his_patient_sex_' . $sex)); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_patient_dob')); ?></label>
                        <input class="form-control" type="date" name="date_of_birth" required value="<?php echo $esc($detail['date_of_birth'] ?? ''); ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_patient_mobile')); ?></label>
                        <input class="form-control" name="mobile" maxlength="30" required value="<?php echo $esc($detail['mobile'] ?? ''); ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_patient_national_id')); ?></label>
                        <input class="form-control" name="national_id" maxlength="20" value="<?php echo $esc($detail['national_id'] ?? ''); ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_patient_iqama')); ?></label>
                        <input class="form-control" name="iqama" maxlength="20" value="<?php echo $esc($detail['iqama'] ?? ''); ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_patient_passport')); ?></label>
                        <input class="form-control" name="passport" maxlength="40" value="<?php echo $esc($detail['passport'] ?? ''); ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_patient_nationality')); ?></label>
                        <input class="form-control" name="nationality" maxlength="80" value="<?php echo $esc($detail['nationality'] ?? ''); ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_patient_language')); ?></label>
                        <select class="form-select" name="preferred_language">
                            <option value="ar"<?php echo (($detail['preferred_language'] ?? 'ar') === 'ar') ? ' selected' : ''; ?>><?php echo $esc(__('his_patient_language_ar')); ?></option>
                            <option value="en"<?php echo (($detail['preferred_language'] ?? '') === 'en') ? ' selected' : ''; ?>><?php echo $esc(__('his_patient_language_en')); ?></option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label"><?php echo $esc(__('his_patient_address')); ?></label>
                        <input class="form-control" name="address" maxlength="255" value="<?php echo $esc($detail['address'] ?? ''); ?>">
                    </div>
                    <div class="col-md-2 d-flex align-items-end">
                        <button class="btn btn-primary" type="submit"><?php echo $esc(__('his_patient_save')); ?></button>
                    </div>
                </form>
                <?php if ($detail) { ?>
                    <p class="text-muted mt-2 mb-0"><?php echo $esc(__('his_patient_mrn_locked')); ?>: <?php echo $esc($detail['mrn'] ?? ''); ?></p>
                    <form method="post" action="<?php echo $esc(rateb_app_url('his/patients/status')); ?>" class="mt-2">
                        <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                        <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                        <input type="hidden" name="id" value="<?php echo (int) $detail['id']; ?>">
                        <input type="hidden" name="status" value="<?php echo (($detail['status'] ?? '') === 'active') ? 'inactive' : 'active'; ?>">
                        <button class="btn btn-outline-secondary btn-sm" type="submit"><?php echo $esc((($detail['status'] ?? '') === 'active') ? __('his_patient_deactivate') : __('his_patient_activate')); ?></button>
                    </form>
                <?php } ?>
            </div>
        </div>
        <?php } ?>

        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_patient_list')); ?></h2>
                <?php if ($rows === []) { ?>
                    <p class="text-muted mb-0"><?php echo $esc(__('his_patient_empty')); ?></p>
                <?php } else { ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th><?php echo $esc(__('his_patient_mrn')); ?></th>
                                    <th><?php echo $esc(__('his_patient_name_en')); ?></th>
                                    <th><?php echo $esc(__('his_patient_mobile')); ?></th>
                                    <th><?php echo $esc(__('his_patient_status')); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $row) { ?>
                                    <tr>
                                        <td><a href="<?php echo $esc($join($base, ['id' => (int) $row['id']])); ?>"><?php echo $esc($row['mrn'] ?? ''); ?></a></td>
                                        <td><?php echo $esc($label($row)); ?></td>
                                        <td><?php echo $esc($row['mobile'] ?? ''); ?></td>
                                        <td><?php echo $esc(__('his_patient_status_' . (string) ($row['status'] ?? 'active'))); ?></td>
                                    </tr>
                                <?php } ?>
                            </tbody>
                        </table>
                    </div>
                <?php } ?>
            </div>
        </div>
        <p class="text-muted"><?php echo $esc(__('his_patient_chart_closed')); ?></p>
    <?php } ?>
</div>
