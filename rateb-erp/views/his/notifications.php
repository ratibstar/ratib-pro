<?php
declare(strict_types=1);

$platform = !empty($platform);
$items = is_array($items ?? null) ? $items : [];
$unread = (int) ($unread ?? 0);
$category = isset($category) && is_string($category) ? $category : 'all';
$read = isset($read) && is_string($read) ? $read : 'all';
$blocked = isset($blocked) && is_string($blocked) ? $blocked : null;
$error = isset($error) && is_string($error) ? $error : null;
$saved = !empty($saved);
$canWrite = !empty($canWrite);
$csrf = (string) ($csrf ?? '');
$esc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$base = rateb_app_url('his/notifications');
$categories = ['all', 'facility', 'documents'];
$reads = ['all', 'unread', 'read'];
?>
<div class="rateb-his-page">
    <div class="rateb-card mb-3">
        <div class="rateb-card-body">
            <p class="mb-2"><a href="<?php echo $esc(rateb_app_url('his')); ?>"><?php echo $esc(__('his_nav')); ?></a></p>
            <h1 class="h5 mb-2">
                <?php echo $esc(__('his_nav_notifications')); ?>
                <span class="badge text-bg-primary" data-his-unread="<?php echo $unread; ?>"><?php echo $unread; ?></span>
            </h1>
            <p class="text-muted mb-0"><?php echo $esc(__('his_notifications_intro')); ?></p>
        </div>
    </div>

    <?php if ($saved) { ?>
        <div class="alert alert-success"><?php echo $esc(__('his_notifications_saved')); ?></div>
    <?php } ?>
    <?php if ($error !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_notifications_error_' . $error)); ?></div>
    <?php } ?>
    <?php if ($blocked !== null) { ?>
        <div class="alert alert-warning"><?php echo $esc(__('his_notifications_unavailable')); ?></div>
    <?php } ?>

    <?php if ($platform) { ?>
        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_notifications_platform_title')); ?></h2>
                <p class="text-muted"><?php echo $esc(__('his_notifications_platform_note')); ?></p>
                <p class="mb-0">
                    <a class="btn btn-outline-primary btn-sm" href="<?php echo $esc(rateb_app_url('his/facility')); ?>"><?php echo $esc(__('his_nav_facility')); ?></a>
                </p>
            </div>
        </div>
    <?php } else { ?>
        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <form method="get" action="<?php echo $esc($base); ?>" class="row g-2 align-items-end">
                    <div class="col-md-4">
                        <label class="form-label"><?php echo $esc(__('his_notifications_category')); ?></label>
                        <select class="form-select" name="category">
                            <?php foreach ($categories as $option) { ?>
                                <option value="<?php echo $esc($option); ?>"<?php echo $category === $option ? ' selected' : ''; ?>><?php echo $esc(__('his_notifications_category_' . $option)); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label"><?php echo $esc(__('his_notifications_read_state')); ?></label>
                        <select class="form-select" name="read">
                            <?php foreach ($reads as $option) { ?>
                                <option value="<?php echo $esc($option); ?>"<?php echo $read === $option ? ' selected' : ''; ?>><?php echo $esc(__('his_notifications_read_' . $option)); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <button class="btn btn-outline-primary" type="submit"><?php echo $esc(__('his_notifications_filter')); ?></button>
                    </div>
                </form>
                <?php if ($canWrite && $unread > 0) { ?>
                    <form method="post" action="<?php echo $esc(rateb_app_url('his/notifications/read-all')); ?>" class="mt-3">
                        <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                        <button class="btn btn-primary btn-sm" type="submit"><?php echo $esc(__('his_notifications_mark_all')); ?></button>
                    </form>
                <?php } ?>
            </div>
        </div>

        <div class="rateb-card mb-3">
            <div class="rateb-card-body">
                <h2 class="h6 mb-2"><?php echo $esc(__('his_notifications_list')); ?></h2>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead>
                            <tr>
                                <th><?php echo $esc(__('his_notifications_when')); ?></th>
                                <th><?php echo $esc(__('his_notifications_category')); ?></th>
                                <th><?php echo $esc(__('his_notifications_title')); ?></th>
                                <th><?php echo $esc(__('his_notifications_status')); ?></th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if ($items === []) { ?>
                            <tr><td colspan="5" class="text-muted"><?php echo $esc(__('his_notifications_empty')); ?></td></tr>
                        <?php } ?>
                        <?php foreach ($items as $item) {
                            $href = isset($item['href']) && is_string($item['href']) && $item['href'] !== '' ? $item['href'] : null;
                            $isRead = !empty($item['is_read']);
                            $message = !empty($item['withheld'])
                                ? __('his_notifications_withheld')
                                : (string) ($item['message'] ?? '');
                            ?>
                            <tr class="<?php echo $isRead ? '' : 'fw-semibold'; ?>">
                                <td><?php echo $esc((string) ($item['created_at'] ?? '')); ?></td>
                                <td><?php echo $esc(__('his_notifications_category_' . (string) ($item['category'] ?? 'facility'))); ?></td>
                                <td>
                                    <div><?php echo $esc((string) ($item['title'] ?? '')); ?></div>
                                    <div class="text-muted small"><?php echo $esc($message); ?></div>
                                    <?php if ($href !== null) { ?>
                                        <a href="<?php echo $esc($href); ?>"><?php echo $esc(__('his_notifications_open')); ?></a>
                                    <?php } ?>
                                </td>
                                <td><?php echo $esc($isRead ? __('his_notifications_read') : __('his_notifications_unread')); ?></td>
                                <td>
                                    <?php if ($canWrite && !$isRead) { ?>
                                        <form method="post" action="<?php echo $esc(rateb_app_url('his/notifications/read')); ?>">
                                            <input type="hidden" name="_csrf" value="<?php echo $esc($csrf); ?>">
                                            <input type="hidden" name="id" value="<?php echo (int) ($item['id'] ?? 0); ?>">
                                            <button class="btn btn-outline-secondary btn-sm" type="submit"><?php echo $esc(__('his_notifications_mark_one')); ?></button>
                                        </form>
                                    <?php } ?>
                                </td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    <?php } ?>
</div>
