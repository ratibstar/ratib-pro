<?php
declare(strict_types=1);

$platform = !empty($platform);
$needsCompany = !empty($needsCompany);
$selectedCompanyId = (int) ($selectedCompanyId ?? 0);
$rows = is_array($rows ?? null) ? $rows : [];
$encounters = is_array($encounters ?? null) ? $encounters : [];
$services = is_array($services ?? null) ? $services : [];
$canManage = !empty($canManage);
$blocked = isset($blocked) && is_string($blocked) ? $blocked : null;
$error = isset($error) && is_string($error) ? $error : null;
$saved = !empty($saved);
$csrf = (string) ($csrf ?? '');
$esc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$locale = function_exists('rateb_locale') ? (string) rateb_locale() : 'ar';
$isAr = str_starts_with(strtolower($locale), 'ar');
$base = rateb_app_url('his/charge-capture');
$companyQuery = ($platform && $selectedCompanyId > 0) ? ['company_id' => $selectedCompanyId] : [];
$join = static function (string $url, array $query) use ($companyQuery): string {
    $query = $companyQuery + $query;

    return $query === [] ? $url : $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
};
$person = static function (array $row) use ($isAr): string {
    $ar = trim((string) ($row['name_ar'] ?? ''));
    if ($isAr && $ar !== '') {
        return $ar;
    }

    return (string) ($row['name_en'] ?? '');
};
$serviceLabel = static function (array $row) use ($isAr): string {
    $ar = trim((string) ($row['service_name_ar'] ?? $row['name_ar'] ?? ''));
    if ($isAr && $ar !== '') {
        return $ar;
    }

    return (string) ($row['service_name'] ?? $row['name'] ?? '');
};
$amount = static function (mixed $cents): string {
    return number_format(((int) $cents) / 100, 2, '.', '');
};
?>
<div class="rateb-his-page">
    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <p class="mb-2"><a href="<?php echo $esc(rateb_app_url('his')); ?>"><?php echo $esc(__('his_nav')); ?></a></p>
            <h1 class="h5 mb-2"><?php echo $esc(__('his_nav_charge_capture')); ?></h1>
            <p class="text-muted mb-0"><?php echo $esc(__('his_charge_intro')); ?></p>
        </div>
    </div>

    <?php if ($saved) { ?>
        <div class="alert alert-success"><?php echo $esc(__('his_charge_saved')); ?></div>
    <?php } ?>
    <?php if ($error !== null) { ?>
        <div class="alert alert-danger"><?php echo $esc(__('his_charge_error_' . $error)); ?></div>
    <?php } ?>
    <?php if ($blocked !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_charge_read_unavailable')); ?></div>
    <?php } ?>

    <?php
    $platformAction = $base;
    $platformTitle = __('his_charge_platform_title');
    $platformNote = __('his_charge_platform_note');
    require __DIR__ . '/platform-company.php';
    ?>
    <?php if (!$needsCompany) { ?>

        <?php if ($canManage) { ?>
            <div class="rateb-card mb-3">
                <div class="rateb-card-body">
                    <form method="post" action="<?php echo $esc($join(rateb_app_url('his/charge-capture/save'), [])); ?>">
                        <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                        <?php if ($platform && $selectedCompanyId > 0) { ?>
                            <input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>">
                        <?php } ?>
                        <div class="mb-3">
                            <label class="form-label" for="encounter_id"><?php echo $esc(__('his_charge_encounter')); ?></label>
                            <select class="form-select" id="encounter_id" name="encounter_id" required>
                                <option value=""><?php echo $esc(__('his_charge_encounter_choose')); ?></option>
                                <?php foreach ($encounters as $encounter) { ?>
                                    <option value="<?php echo (int) ($encounter['id'] ?? 0); ?>">
                                        <?php echo $esc('#' . (int) ($encounter['id'] ?? 0) . ' · ' . (string) ($encounter['mrn'] ?? '') . ' · ' . $person($encounter)); ?>
                                    </option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="service_id"><?php echo $esc(__('his_charge_service')); ?></label>
                            <select class="form-select" id="service_id" name="service_id" required>
                                <option value=""><?php echo $esc(__('his_charge_service_choose')); ?></option>
                                <?php foreach ($services as $service) { ?>
                                    <option value="<?php echo (int) ($service['id'] ?? 0); ?>"><?php echo $esc((string) ($service['code'] ?? '') . ' · ' . $serviceLabel($service)); ?></option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="quantity"><?php echo $esc(__('his_charge_quantity')); ?></label>
                            <input class="form-control" id="quantity" name="quantity" type="number" min="1" max="20" value="1" required>
                        </div>
                        <button class="btn btn-primary" type="submit"><?php echo $esc(__('his_charge_save')); ?></button>
                    </form>
                </div>
            </div>
        <?php } ?>

        <div class="rateb-card">
            <div class="rateb-card-body">
                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th><?php echo $esc(__('his_charge_encounter')); ?></th>
                                <th><?php echo $esc(__('his_charge_patient')); ?></th>
                                <th><?php echo $esc(__('his_charge_service')); ?></th>
                                <th><?php echo $esc(__('his_charge_quantity')); ?></th>
                                <th><?php echo $esc(__('his_charge_amount')); ?></th>
                                <th><?php echo $esc(__('his_charge_status')); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($rows === []) { ?>
                                <tr><td colspan="6"><?php echo $esc(__('his_charge_empty')); ?></td></tr>
                            <?php } ?>
                            <?php foreach ($rows as $row) { ?>
                                <tr>
                                    <td><?php echo $esc('#' . (int) ($row['encounter_id'] ?? 0)); ?></td>
                                    <td><?php echo $esc((string) ($row['mrn'] ?? '') . ' · ' . $person($row)); ?></td>
                                    <td><?php echo $esc((string) ($row['service_code'] ?? '') . ' · ' . $serviceLabel($row)); ?></td>
                                    <td><?php echo (int) ($row['quantity'] ?? 0); ?></td>
                                    <td><?php echo $esc($amount($row['amount_cents'] ?? 0) . ' ' . (string) ($row['currency'] ?? 'SAR')); ?></td>
                                    <td><?php echo $esc(__('his_charge_status_captured')); ?></td>
                                </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    <?php } ?>
</div>
