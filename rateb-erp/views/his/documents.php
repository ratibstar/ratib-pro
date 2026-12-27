<?php
declare(strict_types=1);

$platform = !empty($platform);
$needsCompany = !empty($needsCompany);
$selectedCompanyId = (int) ($selectedCompanyId ?? 0);
$facilities = is_array($facilities ?? null) ? $facilities : [];
$selected = is_array($selected ?? null) ? $selected : null;
$units = is_array($units ?? null) ? $units : [];
$documents = is_array($documents ?? null) ? $documents : [];
$detail = is_array($detail ?? null) ? $detail : null;
$filters = is_array($filters ?? null) ? $filters : [];
$blocked = isset($blocked) && is_string($blocked) ? $blocked : null;
$error = isset($error) && is_string($error) ? $error : null;
$saved = !empty($saved);
$canWrite = !empty($canWrite);
$csrf = (string) ($csrf ?? '');
$maxBytes = (int) ($maxBytes ?? 10485760);
$locale = function_exists('rateb_locale') ? (string) rateb_locale() : 'ar';
$isAr = str_starts_with(strtolower($locale), 'ar');
$esc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$base = rateb_app_url('his/documents');
$companyQuery = ($platform && $selectedCompanyId > 0) ? ['company_id' => $selectedCompanyId] : [];
$join = static function (string $url, array $query) use ($companyQuery): string {
    $query = $companyQuery + $query;

    return $query === [] ? $url : $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
};
$departments = array_values(array_filter($units, static fn (array $unit): bool => ($unit['unit_type'] ?? '') === 'department'));
$unitLabel = static function (array $unit) use ($isAr): string {
    $name = (string) ($unit['display_name'] ?? $unit['name'] ?? '');
    if ($isAr && trim((string) ($unit['name_ar'] ?? '')) !== '') {
        $name = (string) $unit['name_ar'];
    }

    return $name !== '' ? $name : (string) ($unit['code'] ?? '');
};
$categories = ['administrative', 'policy', 'facility', 'synthetic'];
?>
<div class="rateb-his-page">
    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <p class="mb-2"><a href="<?php echo $esc(rateb_app_url('his')); ?>"><?php echo $esc(__('his_nav')); ?></a></p>
            <h1 class="h5 mb-2"><?php echo $esc(__('his_nav_documents')); ?></h1>
            <p class="text-muted mb-0"><?php echo $esc(__('his_documents_intro')); ?></p>
        </div>
    </div>

    <?php if ($saved) { ?>
        <div class="alert alert-success"><?php echo $esc(__('his_documents_saved')); ?></div>
    <?php } ?>
    <?php if ($error !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_documents_error_' . $error)); ?></div>
    <?php } ?>
    <?php if ($blocked !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_documents_unavailable')); ?></div>
    <?php } ?>

    <?php
    $platformAction = $base;
    $platformTitle = __('his_documents_platform_title');
    $platformNote = __('his_documents_platform_note');
    require __DIR__ . '/platform-company.php';
    ?>
    <?php if (!$needsCompany) { ?>
        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_documents_facilities')); ?></h2>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead>
                            <tr>
                                <th><?php echo $esc(__('his_facility_branch')); ?></th>
                                <th><?php echo $esc(__('his_facility_code')); ?></th>
                                <th><?php echo $esc(__('his_facility_status')); ?></th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if ($facilities === []) { ?>
                            <tr><td colspan="4" class="text-muted"><?php echo $esc(__('his_facility_no_branches')); ?></td></tr>
                        <?php } ?>
                        <?php foreach ($facilities as $facility) { ?>
                            <tr>
                                <td><?php echo $esc($facility['name'] ?? ''); ?></td>
                                <td><?php echo $esc($facility['code'] ?? ''); ?></td>
                                <td><?php echo $esc($facility['status'] ?? ''); ?></td>
                                <td><a href="<?php echo $esc($join($base, ['branch_id' => (int) $facility['id']])); ?>"><?php echo $esc(__('his_facility_open')); ?></a></td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <?php if ($selected !== null) { ?>
            <div class="rateb-card mb-3">
                <div class="rateb-card-body">
                    <h2 class="h6 mb-3"><?php echo $esc(__('his_documents_list')); ?>: <?php echo $esc($selected['name'] ?? ''); ?></h2>
                    <form method="get" action="<?php echo $esc($base); ?>" class="row g-2 mb-3">
                        <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                        <input type="hidden" name="branch_id" value="<?php echo (int) $selected['id']; ?>">
                        <div class="col-md-3">
                            <label class="form-label"><?php echo $esc(__('his_documents_category')); ?></label>
                            <select class="form-select" name="category">
                                <option value=""><?php echo $esc(__('his_documents_all')); ?></option>
                                <?php foreach ($categories as $category) { ?>
                                    <option value="<?php echo $esc($category); ?>" <?php echo (($filters['category'] ?? '') === $category) ? 'selected' : ''; ?>><?php echo $esc(__('his_documents_category_' . $category)); ?></option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label"><?php echo $esc(__('his_documents_department')); ?></label>
                            <select class="form-select" name="org_unit_id">
                                <option value="0"><?php echo $esc(__('his_documents_all')); ?></option>
                                <?php foreach ($departments as $unit) { ?>
                                    <option value="<?php echo (int) $unit['id']; ?>" <?php echo ((int) ($filters['org_unit_id'] ?? 0) === (int) $unit['id']) ? 'selected' : ''; ?>><?php echo $esc($unitLabel($unit)); ?></option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label"><?php echo $esc(__('his_documents_record_ref')); ?></label>
                            <input class="form-control" type="text" name="record_ref" maxlength="64" value="<?php echo $esc($filters['record_ref'] ?? ''); ?>">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label"><?php echo $esc(__('his_facility_status')); ?></label>
                            <select class="form-select" name="status">
                                <option value="active" <?php echo (($filters['status'] ?? 'active') === 'active') ? 'selected' : ''; ?>><?php echo $esc(__('his_documents_status_active')); ?></option>
                                <option value="archived" <?php echo (($filters['status'] ?? '') === 'archived') ? 'selected' : ''; ?>><?php echo $esc(__('his_documents_status_archived')); ?></option>
                                <option value="all" <?php echo (($filters['status'] ?? '') === 'all') ? 'selected' : ''; ?>><?php echo $esc(__('his_documents_all')); ?></option>
                            </select>
                        </div>
                        <div class="col-md-1 d-flex align-items-end">
                            <button class="btn btn-outline-primary w-100" type="submit"><?php echo $esc(__('his_documents_filter')); ?></button>
                        </div>
                    </form>

                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead>
                                <tr>
                                    <th><?php echo $esc(__('his_documents_name')); ?></th>
                                    <th><?php echo $esc(__('his_documents_category')); ?></th>
                                    <th><?php echo $esc(__('his_documents_department')); ?></th>
                                    <th><?php echo $esc(__('his_documents_record_ref')); ?></th>
                                    <th><?php echo $esc(__('his_facility_status')); ?></th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if ($documents === []) { ?>
                                <tr><td colspan="6" class="text-muted"><?php echo $esc(__('his_documents_empty')); ?></td></tr>
                            <?php } ?>
                            <?php foreach ($documents as $document) {
                                $deptName = '';
                                foreach ($units as $unit) {
                                    if ((int) ($unit['id'] ?? 0) === (int) ($document['org_unit_id'] ?? 0)) {
                                        $deptName = $unitLabel($unit);
                                        break;
                                    }
                                }
                                $viewHref = $join($base, ['branch_id' => (int) $selected['id'], 'id' => (int) $document['id']]);
                                $fileHref = $join(rateb_app_url('his/documents/' . (int) $document['id'] . '/file'), []);
                                ?>
                                <tr>
                                    <td><?php echo $esc($document['original_name'] ?? ''); ?></td>
                                    <td><?php echo $esc(__('his_documents_category_' . (string) ($document['category'] ?? 'synthetic'))); ?></td>
                                    <td><?php echo $esc($deptName !== '' ? $deptName : '—'); ?></td>
                                    <td><?php echo $esc(($document['record_ref'] ?? '') !== '' ? $document['record_ref'] : '—'); ?></td>
                                    <td><?php echo $esc(__('his_documents_status_' . (string) ($document['status'] ?? 'active'))); ?></td>
                                    <td class="text-nowrap">
                                        <a href="<?php echo $esc($viewHref); ?>"><?php echo $esc(__('his_documents_open')); ?></a>
                                        <a class="ms-2" href="<?php echo $esc($fileHref . (str_contains($fileHref, '?') ? '&' : '?') . 'mode=view'); ?>"><?php echo $esc(__('his_documents_view')); ?></a>
                                        <a class="ms-2" href="<?php echo $esc($fileHref); ?>"><?php echo $esc(__('his_documents_download')); ?></a>
                                    </td>
                                </tr>
                            <?php } ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <?php if ($detail !== null) { ?>
                <div class="rateb-card mb-3">
                    <div class="rateb-card-body">
                        <h2 class="h6 mb-2"><?php echo $esc(__('his_documents_detail')); ?></h2>
                        <dl class="row mb-3">
                            <dt class="col-sm-3"><?php echo $esc(__('his_documents_name')); ?></dt>
                            <dd class="col-sm-9"><?php echo $esc($detail['original_name'] ?? ''); ?></dd>
                            <dt class="col-sm-3"><?php echo $esc(__('his_documents_category')); ?></dt>
                            <dd class="col-sm-9"><?php echo $esc(__('his_documents_category_' . (string) ($detail['category'] ?? 'synthetic'))); ?></dd>
                            <dt class="col-sm-3"><?php echo $esc(__('his_documents_record_ref')); ?></dt>
                            <dd class="col-sm-9"><?php echo $esc(($detail['record_ref'] ?? '') !== '' ? $detail['record_ref'] : '—'); ?></dd>
                            <dt class="col-sm-3"><?php echo $esc(__('his_documents_size')); ?></dt>
                            <dd class="col-sm-9"><?php echo (int) ($detail['byte_size'] ?? 0); ?></dd>
                            <dt class="col-sm-3">SHA-256</dt>
                            <dd class="col-sm-9"><code><?php echo $esc($detail['sha256'] ?? ''); ?></code></dd>
                        </dl>
                        <?php
                        $detailFile = $join(rateb_app_url('his/documents/' . (int) $detail['id'] . '/file'), []);
                        ?>
                        <p class="mb-3">
                            <a class="btn btn-outline-primary btn-sm" href="<?php echo $esc($detailFile . (str_contains($detailFile, '?') ? '&' : '?') . 'mode=view'); ?>"><?php echo $esc(__('his_documents_view')); ?></a>
                            <a class="btn btn-outline-secondary btn-sm" href="<?php echo $esc($detailFile); ?>"><?php echo $esc(__('his_documents_download')); ?></a>
                        </p>
                        <?php if ($canWrite) { ?>
                            <form method="post" action="<?php echo $esc(rateb_app_url('his/documents/status')); ?>">
                                <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                                <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                                <input type="hidden" name="branch_id" value="<?php echo (int) $selected['id']; ?>">
                                <input type="hidden" name="id" value="<?php echo (int) $detail['id']; ?>">
                                <input type="hidden" name="status" value="<?php echo (($detail['status'] ?? '') === 'archived') ? 'active' : 'archived'; ?>">
                                <button class="btn btn-outline-secondary btn-sm" type="submit"><?php echo $esc((($detail['status'] ?? '') === 'archived') ? __('his_documents_restore') : __('his_documents_archive')); ?></button>
                            </form>
                        <?php } ?>
                    </div>
                </div>
            <?php } ?>

            <?php if ($canWrite) { ?>
                <div class="rateb-card mb-3">
                    <div class="rateb-card-body">
                        <h2 class="h6 mb-2"><?php echo $esc(__('his_documents_upload')); ?></h2>
                        <p class="text-muted"><?php echo $esc(__('his_documents_upload_note')); ?></p>
                        <form method="post" action="<?php echo $esc(rateb_app_url('his/documents/upload')); ?>" enctype="multipart/form-data" class="row g-2">
                            <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                            <?php if ($platform) { ?><input type="hidden" name="company_id" value="<?php echo $selectedCompanyId; ?>"><?php } ?>
                            <input type="hidden" name="branch_id" value="<?php echo (int) $selected['id']; ?>">
                            <div class="col-md-4">
                                <label class="form-label"><?php echo $esc(__('his_documents_file')); ?></label>
                                <input class="form-control" type="file" name="document" required accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.txt">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label"><?php echo $esc(__('his_documents_category')); ?></label>
                                <select class="form-select" name="category">
                                    <?php foreach ($categories as $category) { ?>
                                        <option value="<?php echo $esc($category); ?>"><?php echo $esc(__('his_documents_category_' . $category)); ?></option>
                                    <?php } ?>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label"><?php echo $esc(__('his_documents_department')); ?></label>
                                <select class="form-select" name="org_unit_id">
                                    <option value="0"><?php echo $esc(__('his_documents_no_department')); ?></option>
                                    <?php foreach ($departments as $unit) { ?>
                                        <option value="<?php echo (int) $unit['id']; ?>"><?php echo $esc($unitLabel($unit)); ?></option>
                                    <?php } ?>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label"><?php echo $esc(__('his_documents_record_ref')); ?></label>
                                <input class="form-control" type="text" name="record_ref" maxlength="64" placeholder="facility-policy-1">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label"><?php echo $esc(__('his_documents_classification')); ?></label>
                                <select class="form-select" name="classification">
                                    <option value="internal"><?php echo $esc(__('his_documents_internal')); ?></option>
                                    <option value="sensitive"><?php echo $esc(__('his_documents_sensitive')); ?></option>
                                </select>
                            </div>
                            <div class="col-12">
                                <p class="text-muted small mb-2"><?php echo $esc(__('his_documents_limit')); ?> <?php echo (int) ($maxBytes / 1024 / 1024); ?> MB</p>
                                <button class="btn btn-primary" type="submit"><?php echo $esc(__('his_documents_upload')); ?></button>
                            </div>
                        </form>
                    </div>
                </div>
            <?php } ?>
        <?php } ?>
    <?php } ?>
</div>
