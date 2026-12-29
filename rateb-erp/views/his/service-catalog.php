<?php
declare(strict_types=1);

$platform = !empty($platform);
$needsCompany = !empty($needsCompany);
$selectedCompanyId = (int) ($selectedCompanyId ?? 0);
$filters = is_array($filters ?? null) ? $filters : [];
$rows = is_array($rows ?? null) ? $rows : [];
$categories = is_array($categories ?? null) ? $categories : [];
$detail = is_array($detail ?? null) ? $detail : null;
$canManage = !empty($canManage);
$blocked = isset($blocked) && is_string($blocked) ? $blocked : null;
$error = isset($error) && is_string($error) ? $error : null;
$saved = !empty($saved);
$csrf = (string) ($csrf ?? '');
$esc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$locale = function_exists('rateb_locale') ? (string) rateb_locale() : 'ar';
$isAr = str_starts_with(strtolower($locale), 'ar');
$base = rateb_app_url('his/service-catalog');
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

    return (string) ($row['name'] ?? '');
};
?>
<div class="rateb-his-page">
    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <p class="mb-2"><a href="<?php echo $esc(rateb_app_url('his')); ?>"><?php echo $esc(__('his_nav')); ?></a></p>
            <h1 class="h5 mb-2"><?php echo $esc(__('his_nav_service_catalog')); ?></h1>
            <p class="text-muted mb-0"><?php echo $esc(__('his_catalog_intro')); ?></p>
        </div>
    </div>

    <?php if ($saved) { ?>
        <div class="alert alert-success"><?php echo $esc(__('his_catalog_saved')); ?></div>
    <?php } ?>
    <?php if ($error !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_catalog_error_' . $error)); ?></div>
    <?php } ?>
    <?php if ($blocked !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_catalog_unavailable')); ?></div>
    <?php } ?>

    <?php
    $platformAction = $base;
    $platformTitle = __('his_catalog_platform_title');
    $platformNote = __('his_catalog_platform_note');
    require __DIR__ . '/platform-company.php';
    ?>
    <?php if (!$needsCompany) { ?>
        <?php if ($canManage) { ?>
        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_catalog_add')); ?></h2>
                <form method="post" action="<?php echo $esc(rateb_app_url('his/service-catalog/save')); ?>" class="row g-2 align-items-end">
                    <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                    <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_catalog_code')); ?></label>
                        <input class="form-control" name="code" maxlength="40" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_catalog_name')); ?></label>
                        <input class="form-control" name="name" maxlength="150" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_catalog_name_ar')); ?></label>
                        <input class="form-control" name="name_ar" maxlength="150">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?php echo $esc(__('his_catalog_category')); ?></label>
                        <select class="form-select" name="category_code">
                            <option value=""><?php echo $esc(__('his_catalog_none')); ?></option>
                            <?php foreach ($categories as $category) { ?>
                                <option value="<?php echo $esc((string) ($category['code'] ?? '')); ?>"><?php echo $esc($label($category)); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-primary" type="submit"><?php echo $esc(__('his_catalog_add')); ?></button>
                    </div>
                </form>
            </div>
        </div>
        <?php } ?>

        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <form method="get" action="<?php echo $esc($base); ?>" class="row g-2 align-items-end mb-3">
                    <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                    <div class="col-md-3">
                        <label class="form-label"><?php echo $esc(__('his_catalog_status')); ?></label>
                        <select class="form-select" name="status">
                            <option value=""><?php echo $esc(__('his_catalog_all')); ?></option>
                            <option value="active"<?php echo (($filters['status'] ?? '') === 'active') ? ' selected' : ''; ?>><?php echo $esc(__('his_catalog_status_active')); ?></option>
                            <option value="inactive"<?php echo (($filters['status'] ?? '') === 'inactive') ? ' selected' : ''; ?>><?php echo $esc(__('his_catalog_status_inactive')); ?></option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-outline-primary" type="submit"><?php echo $esc(__('his_catalog_filter')); ?></button>
                    </div>
                </form>
                <h2 class="h6 mb-2"><?php echo $esc(__('his_catalog_list')); ?></h2>
                <?php if ($rows === []) { ?>
                    <p class="text-muted mb-0"><?php echo $esc(__('his_catalog_empty')); ?></p>
                <?php } else { ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle">
                            <thead>
                                <tr>
                                    <th><?php echo $esc(__('his_catalog_code')); ?></th>
                                    <th><?php echo $esc(__('his_catalog_name')); ?></th>
                                    <th><?php echo $esc(__('his_catalog_category')); ?></th>
                                    <th><?php echo $esc(__('his_catalog_status')); ?></th>
                                    <?php if ($canManage) { ?><th></th><?php } ?>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($rows as $row) { ?>
                                <tr>
                                    <td><?php echo $esc((string) ($row['code'] ?? '')); ?></td>
                                    <td><?php echo $esc($label($row)); ?></td>
                                    <td><?php echo $esc((string) ($row['category_code'] ?? '')); ?></td>
                                    <td><?php echo $esc(__('his_catalog_status_' . (string) ($row['status'] ?? 'active'))); ?></td>
                                    <?php if ($canManage) { ?>
                                    <td>
                                        <a href="<?php echo $esc($join($base, ['id' => (int) ($row['id'] ?? 0)])); ?>"><?php echo $esc(__('his_catalog_edit')); ?></a>
                                        <form method="post" action="<?php echo $esc(rateb_app_url('his/service-catalog/status')); ?>" class="d-inline">
                                            <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                                            <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                                            <input type="hidden" name="id" value="<?php echo (int) ($row['id'] ?? 0); ?>">
                                            <?php $next = ((string) ($row['status'] ?? '') === 'active') ? 'inactive' : 'active'; ?>
                                            <input type="hidden" name="status" value="<?php echo $esc($next); ?>">
                                            <button class="btn btn-sm btn-outline-secondary" type="submit"><?php echo $esc($next === 'inactive' ? __('his_catalog_deactivate') : __('his_catalog_activate')); ?></button>
                                        </form>
                                    </td>
                                    <?php } ?>
                                </tr>
                            <?php } ?>
                            </tbody>
                        </table>
                    </div>
                <?php } ?>
                <p class="mt-3 mb-0"><a href="<?php echo $esc($join(rateb_app_url('his/price-list'), [])); ?>"><?php echo $esc(__('his_nav_price_list')); ?></a></p>
            </div>
        </div>
        <?php if ($canManage && $detail !== null) { ?>
            <div class="rateb-card mb-3">
                <div class="rateb-card-body">
                    <h2 class="h6 mb-2"><?php echo $esc(__('his_catalog_edit')); ?></h2>
                    <p class="mb-2"><?php echo $esc(__('his_catalog_code')); ?>: <?php echo $esc((string) ($detail['code'] ?? '')); ?></p>
                    <form method="post" action="<?php echo $esc(rateb_app_url('his/service-catalog/save')); ?>" class="row g-2 align-items-end">
                        <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                        <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                        <input type="hidden" name="id" value="<?php echo (int) ($detail['id'] ?? 0); ?>">
                        <div class="col-md-3">
                            <label class="form-label"><?php echo $esc(__('his_catalog_name')); ?></label>
                            <input class="form-control" name="name" maxlength="150" required value="<?php echo $esc((string) ($detail['name'] ?? '')); ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label"><?php echo $esc(__('his_catalog_name_ar')); ?></label>
                            <input class="form-control" name="name_ar" maxlength="150" value="<?php echo $esc((string) ($detail['name_ar'] ?? '')); ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label"><?php echo $esc(__('his_catalog_category')); ?></label>
                            <select class="form-select" name="category_code">
                                <option value=""><?php echo $esc(__('his_catalog_none')); ?></option>
                                <?php foreach ($categories as $category) { ?>
                                    <option value="<?php echo $esc((string) ($category['code'] ?? '')); ?>"<?php echo ((string) ($detail['category_code'] ?? '') === (string) ($category['code'] ?? '')) ? ' selected' : ''; ?>><?php echo $esc($label($category)); ?></option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <button class="btn btn-primary" type="submit"><?php echo $esc(__('his_catalog_save')); ?></button>
                        </div>
                    </form>
                    <p class="text-muted mt-2 mb-0"><?php echo $esc(__('his_catalog_code_locked')); ?></p>
                </div>
            </div>
        <?php } ?>
    <?php } ?>
</div>
