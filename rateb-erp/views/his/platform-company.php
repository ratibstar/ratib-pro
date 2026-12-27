<?php
declare(strict_types=1);

$platform = !empty($platform);
$needsCompany = !empty($needsCompany);
$companies = is_array($companies ?? null) ? $companies : [];
$selectedCompanyId = (int) ($selectedCompanyId ?? 0);
$platformAction = (string) ($platformAction ?? '');
$platformTitle = (string) ($platformTitle ?? '');
$platformNote = (string) ($platformNote ?? '');
$escPlatform = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
if (!$platform) {
    return;
}
?>
<div class="rateb-card mb-3">
    <div class="rateb-card-body">
        <h2 class="h6 mb-2"><?php echo $escPlatform($platformTitle); ?></h2>
        <p class="text-muted"><?php echo $escPlatform($platformNote); ?></p>
        <form method="get" action="<?php echo $escPlatform($platformAction); ?>" class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label" for="his-platform-company"><?php echo $escPlatform(__('his_facility_select_company')); ?></label>
                <select class="form-select" id="his-platform-company" name="company_id" required>
                    <option value=""><?php echo $escPlatform(__('his_facility_select_company')); ?></option>
                    <?php foreach ($companies as $company) { ?>
                        <option value="<?php echo (int) $company['id']; ?>"<?php echo (int) $company['id'] === $selectedCompanyId ? ' selected' : ''; ?>><?php echo $escPlatform((string) ($company['name'] ?? $company['id'])); ?></option>
                    <?php } ?>
                </select>
            </div>
            <div class="col-md-2">
                <button class="btn btn-outline-primary" type="submit"><?php echo $escPlatform(__('his_facility_open_company')); ?></button>
            </div>
        </form>
    </div>
</div>
<?php if ($needsCompany) { ?>
    <div class="alert alert-info"><?php echo $escPlatform(__('his_platform_select_company_hint')); ?></div>
<?php } ?>
