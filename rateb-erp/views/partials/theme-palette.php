<?php
declare(strict_types=1);

$themePaletteId = isset($themePaletteId) ? (string) $themePaletteId : 'rateb-theme-palette';
$themePalettes = [
    ['id' => 'ocean-light', 'name' => __('theme_ocean_light'), 'mode' => 'light', 'from' => '#1e3a8a', 'to' => '#06b6d4'],
    ['id' => 'emerald-light', 'name' => __('theme_emerald_light'), 'mode' => 'light', 'from' => '#065f46', 'to' => '#2dd4bf'],
    ['id' => 'royal-light', 'name' => __('theme_royal_light'), 'mode' => 'light', 'from' => '#4338ca', 'to' => '#8b5cf6'],
    ['id' => 'sunset-light', 'name' => __('theme_sunset_light'), 'mode' => 'light', 'from' => '#d97706', 'to' => '#fb7185'],
    ['id' => 'ocean-dark', 'name' => __('theme_ocean_dark'), 'mode' => 'dark', 'from' => '#1e3a8a', 'to' => '#22d3ee'],
    ['id' => 'emerald-dark', 'name' => __('theme_emerald_dark'), 'mode' => 'dark', 'from' => '#064e3b', 'to' => '#2dd4bf'],
    ['id' => 'royal-dark', 'name' => __('theme_royal_dark'), 'mode' => 'dark', 'from' => '#312e81', 'to' => '#a78bfa'],
    ['id' => 'sunset-dark', 'name' => __('theme_sunset_dark'), 'mode' => 'dark', 'from' => '#292524', 'to' => '#f59e0b'],
];
?>
<div class="rateb-theme-palette" data-rateb-theme-palette>
    <button type="button"
            class="rateb-theme-palette__toggle"
            id="<?php echo Rateb\App\Core\View::escape($themePaletteId); ?>"
            aria-haspopup="listbox"
            aria-expanded="false"
            aria-label="<?php echo Rateb\App\Core\View::escape(__('theme_palette')); ?>">
        <span class="rateb-theme-swatch" data-rateb-theme-swatch aria-hidden="true"></span>
        <span class="rateb-theme-palette__current" data-rateb-theme-current><?php echo Rateb\App\Core\View::escape(__('theme_ocean_dark')); ?></span>
        <i class="fas fa-chevron-down" aria-hidden="true"></i>
    </button>
    <div class="rateb-theme-palette__menu" role="listbox" hidden aria-labelledby="<?php echo Rateb\App\Core\View::escape($themePaletteId); ?>">
        <?php foreach ($themePalettes as $palette) { ?>
            <button type="button"
                    class="rateb-theme-palette__option"
                    role="option"
                    data-theme-choice="<?php echo Rateb\App\Core\View::escape($palette['id']); ?>"
                    data-theme-mode="<?php echo Rateb\App\Core\View::escape($palette['mode']); ?>"
                    aria-selected="false">
                <span class="rateb-theme-swatch" style="--swatch-from: <?php echo Rateb\App\Core\View::escape($palette['from']); ?>; --swatch-to: <?php echo Rateb\App\Core\View::escape($palette['to']); ?>;" aria-hidden="true"></span>
                <span class="rateb-theme-palette__name"><?php echo Rateb\App\Core\View::escape($palette['name']); ?></span>
                <span class="rateb-theme-palette__mode"><?php echo Rateb\App\Core\View::escape($palette['mode'] === 'light' ? __('theme_light') : __('theme_dark')); ?></span>
            </button>
        <?php } ?>
    </div>
</div>
