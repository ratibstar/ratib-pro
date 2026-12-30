<?php
declare(strict_types=1);

$platform = !empty($platform);
$needsCompany = !empty($needsCompany);
$companies = is_array($companies ?? null) ? $companies : [];
$selectedCompanyId = (int) ($selectedCompanyId ?? 0);
$overview = is_array($overview ?? null) ? $overview : [];
$items = is_array($overview['items'] ?? null) ? $overview['items'] : [];
$batches = is_array($overview['batches'] ?? null) ? $overview['batches'] : [];
$counts = is_array($overview['counts'] ?? null) ? $overview['counts'] : ['items' => 0, 'batches' => 0, 'expired' => 0, 'near_expiry' => 0];
$blocked = isset($blocked) && is_string($blocked) ? $blocked : null;
$esc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$locale = function_exists('rateb_locale') ? (string) rateb_locale() : 'ar';
$isAr = str_starts_with(strtolower($locale), 'ar');
$base = rateb_app_url('his/inventory');
$stateLabel = static function (string $state): string {
    $key = 'his_inventory_state_' . $state;
    $label = __($key);

    return $label === $key ? $state : $label;
};
$stateClass = static function (string $state): string {
    return match ($state) {
        'expired' => 'text-danger fw-semibold',
        'near_expiry' => 'text-warning fw-semibold',
        default => '',
    };
};
?>
<div class="rateb-his-page" dir="<?php echo $isAr ? 'rtl' : 'ltr'; ?>">
    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <p class="mb-2"><a href="<?php echo $esc(rateb_app_url('his')); ?>"><?php echo $esc(__('his_nav')); ?></a></p>
            <h1 class="h5 mb-2"><?php echo $esc(__('his_nav_inventory')); ?></h1>
            <p class="text-muted mb-2"><?php echo $esc(__('his_inventory_intro')); ?></p>
            <p class="mb-0">
                <a href="<?php echo $esc(rateb_app_url('inventory')); ?>"><?php echo $esc(__('his_inventory_link_items')); ?></a>
                ·
                <a href="<?php echo $esc(rateb_app_url('warehouses')); ?>"><?php echo $esc(__('his_inventory_link_warehouses')); ?></a>
                ·
                <a href="<?php echo $esc(rateb_app_url('inventory-batches')); ?>"><?php echo $esc(__('his_inventory_link_batches')); ?></a>
            </p>
        </div>
    </div>

    <?php if ($blocked !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_inventory_unavailable')); ?></div>
    <?php } ?>

    <?php if ($needsCompany) { ?>
        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_inventory_choose_company')); ?></h2>
                <form method="get" action="<?php echo $esc($base); ?>" class="row g-2 align-items-end">
                    <div class="col-md-6">
                        <label class="form-label" for="his-inventory-company"><?php echo $esc(__('his_inventory_company')); ?></label>
                        <select class="form-select" id="his-inventory-company" name="company_id" required>
                            <option value=""><?php echo $esc(__('his_inventory_choose_company')); ?></option>
                            <?php foreach ($companies as $company) { ?>
                                <option value="<?php echo (int) $company['id']; ?>"><?php echo $esc((string) ($company['name'] ?? '')); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <button class="btn btn-primary" type="submit"><?php echo $esc(__('his_inventory_open_company')); ?></button>
                    </div>
                </form>
            </div>
        </div>
    <?php } elseif ($blocked === null) { ?>
        <?php if ($platform) { ?>
            <div class="rateb-card mb-3">
                <div class="rateb-card-body">
                    <form method="get" action="<?php echo $esc($base); ?>" class="row g-2 align-items-end">
                        <div class="col-md-6">
                            <label class="form-label" for="his-inventory-company"><?php echo $esc(__('his_inventory_company')); ?></label>
                            <select class="form-select" id="his-inventory-company" name="company_id">
                                <?php foreach ($companies as $company) { ?>
                                    <option value="<?php echo (int) $company['id']; ?>" <?php echo (int) $company['id'] === $selectedCompanyId ? 'selected' : ''; ?>><?php echo $esc((string) ($company['name'] ?? '')); ?></option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <button class="btn btn-outline-primary" type="submit"><?php echo $esc(__('his_inventory_open_company')); ?></button>
                        </div>
                    </form>
                </div>
            </div>
        <?php } ?>

        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <p class="mb-0">
                    <?php echo $esc(__('his_inventory_count_items')); ?>: <?php echo (int) ($counts['items'] ?? 0); ?>
                    ·
                    <?php echo $esc(__('his_inventory_count_batches')); ?>: <?php echo (int) ($counts['batches'] ?? 0); ?>
                    ·
                    <span class="text-danger"><?php echo $esc(__('his_inventory_state_expired')); ?>: <?php echo (int) ($counts['expired'] ?? 0); ?></span>
                    ·
                    <span class="text-warning"><?php echo $esc(__('his_inventory_state_near_expiry')); ?>: <?php echo (int) ($counts['near_expiry'] ?? 0); ?></span>
                </p>
            </div>
        </div>

        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_inventory_items')); ?></h2>
                <?php if ($items === []) { ?>
                    <p class="text-muted mb-0" id="his-inventory-empty"><?php echo $esc(__('his_inventory_items_empty')); ?></p>
                <?php } else { ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th><?php echo $esc(__('his_inventory_item')); ?></th>
                                    <th><?php echo $esc(__('his_inventory_code')); ?></th>
                                    <th><?php echo $esc(__('his_inventory_facility')); ?></th>
                                    <th><?php echo $esc(__('his_inventory_warehouse')); ?></th>
                                    <th><?php echo $esc(__('his_inventory_quantity')); ?></th>
                                    <th><?php echo $esc(__('his_inventory_expiry')); ?></th>
                                    <th><?php echo $esc(__('his_inventory_readiness')); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($items as $item) { ?>
                                    <?php $state = (string) ($item['expiry_state'] ?? 'none'); ?>
                                    <tr>
                                        <td><?php echo $esc((string) ($item['item_name'] ?? '')); ?></td>
                                        <td><?php echo $esc((string) ($item['item_code'] ?? '')); ?></td>
                                        <td><?php echo $esc((string) ($item['branch_name'] ?? '')); ?></td>
                                        <td><?php echo $esc((string) ($item['warehouse_name'] ?? '')); ?></td>
                                        <td><?php echo $esc((string) ($item['quantity'] ?? '')); ?> <?php echo $esc((string) ($item['unit'] ?? '')); ?></td>
                                        <td><?php echo $esc((string) ($item['expiry_date'] ?? '')); ?></td>
                                        <td class="<?php echo $esc($stateClass($state)); ?>"><?php echo $esc($stateLabel($state)); ?></td>
                                    </tr>
                                <?php } ?>
                            </tbody>
                        </table>
                    </div>
                <?php } ?>
            </div>
        </div>

        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_inventory_batches')); ?></h2>
                <?php if ($batches === []) { ?>
                    <p class="text-muted mb-0"><?php echo $esc(__('his_inventory_batches_empty')); ?></p>
                <?php } else { ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th><?php echo $esc(__('his_inventory_batch')); ?></th>
                                    <th><?php echo $esc(__('his_inventory_item')); ?></th>
                                    <th><?php echo $esc(__('his_inventory_facility')); ?></th>
                                    <th><?php echo $esc(__('his_inventory_warehouse')); ?></th>
                                    <th><?php echo $esc(__('his_inventory_quantity')); ?></th>
                                    <th><?php echo $esc(__('his_inventory_expiry')); ?></th>
                                    <th><?php echo $esc(__('his_inventory_readiness')); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($batches as $batch) { ?>
                                    <?php $state = (string) ($batch['expiry_state'] ?? 'none'); ?>
                                    <tr>
                                        <td><?php echo $esc((string) ($batch['batch_no'] ?? '')); ?></td>
                                        <td><?php echo $esc((string) ($batch['item_name'] ?? '')); ?></td>
                                        <td><?php echo $esc((string) ($batch['branch_name'] ?? '')); ?></td>
                                        <td><?php echo $esc((string) ($batch['warehouse_name'] ?? '')); ?></td>
                                        <td><?php echo $esc((string) ($batch['quantity'] ?? '')); ?></td>
                                        <td><?php echo $esc((string) ($batch['expiry_date'] ?? '')); ?></td>
                                        <td class="<?php echo $esc($stateClass($state)); ?>"><?php echo $esc($stateLabel($state)); ?></td>
                                    </tr>
                                <?php } ?>
                            </tbody>
                        </table>
                    </div>
                <?php } ?>
            </div>
        </div>

        <p class="text-muted"><?php echo $esc(__('his_inventory_separate')); ?></p>
    <?php } ?>
</div>
