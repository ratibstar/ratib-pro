<?php
$locale = rateb_locale();
$dir = rateb_is_rtl() ? 'rtl' : 'ltr';
?>
<!DOCTYPE html>
<html lang="<?php echo Rateb\App\Core\View::escape($locale); ?>" dir="<?php echo $dir; ?>" data-theme-scope="erp" data-theme="dark" data-bs-theme="dark" data-rateb-palette="ocean-dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="rateb-csrf" content="<?php echo Rateb\App\Core\View::escape(\Rateb\App\Core\Csrf::token()); ?>">
    <script>
    (function () {
        try {
            var raw = localStorage.getItem('rateb_erp_theme') || localStorage.getItem('rateb_theme') || 'ocean-dark';
            var palettes = {'ocean-light':1,'emerald-light':1,'royal-light':1,'sunset-light':1,'ocean-dark':1,'emerald-dark':1,'royal-dark':1,'sunset-dark':1};
            var prefersDark = !(window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches);
            var palette = palettes[raw] ? raw : (raw === 'light' ? 'ocean-light' : (raw === 'auto' ? (prefersDark ? 'ocean-dark' : 'ocean-light') : 'ocean-dark'));
            var bs = palette.indexOf('-light') !== -1 ? 'light' : 'dark';
            var root = document.documentElement;
            root.setAttribute('data-rateb-palette', palette);
            root.setAttribute('data-theme', bs);
            root.setAttribute('data-bs-theme', bs);
            window.__RATEB_ERP_THEME_BS__ = bs;
        } catch (e) {}
    })();
    </script>
    <title><?php echo Rateb\App\Core\View::escape($title ?? __('login')); ?> | <?php echo Rateb\App\Core\View::escape(function_exists('rateb_erp_brand_display_name') ? rateb_erp_brand_display_name() : __('rateb_erp')); ?></title>
    <link rel="icon" href="<?php echo Rateb\App\Core\View::escape(function_exists('rateb_erp_brand_favicon_url') ? rateb_erp_brand_favicon_url() : rateb_public_url('favicon.ico')); ?>" type="<?php echo function_exists('rateb_erp_brand_logo_url') && rateb_erp_brand_logo_url() !== '' ? 'image/png' : 'image/svg+xml'; ?>">
    <link href="<?php echo rateb_tajawal_font_css(); ?>" rel="stylesheet">
    <?php if ($dir === 'rtl') { ?>
    <link href="<?php echo rateb_bootstrap_css(); ?>" rel="stylesheet">
    <?php } else { ?>
    <link href="<?php echo rateb_bootstrap_css(); ?>" rel="stylesheet">
    <?php } ?>
    <link href="<?php echo rateb_fontawesome_css(); ?>" rel="stylesheet">
    <link href="<?php echo rateb_asset('css/variables.css'); ?>" rel="stylesheet">
    <link href="<?php echo rateb_asset('css/main.css'); ?>" rel="stylesheet">
    <link id="rateb-theme-css"
          href="<?php echo rateb_asset('css/dark.css'); ?>"
          data-dark-href="<?php echo rateb_asset('css/dark.css'); ?>"
          data-light-href="<?php echo rateb_asset('css/light.css'); ?>"
          rel="stylesheet">
    <script>
    (function () {
        try {
            var link = document.getElementById('rateb-theme-css');
            if (!link) return;
            var bs = window.__RATEB_ERP_THEME_BS__ || 'dark';
            var next = bs === 'light' ? link.getAttribute('data-light-href') : link.getAttribute('data-dark-href');
            if (next) link.setAttribute('href', next);
        } catch (eTheme) {}
    })();
    </script>
    <link href="<?php echo rateb_asset('css/rtl.css'); ?>" rel="stylesheet">
    <link href="<?php echo rateb_asset('css/login-barcode.css'); ?>" rel="stylesheet">
    <meta name="theme-color" content="#0b1120">
    <?php
    $ratebBrandCss = function_exists('rateb_erp_brand_css') ? rateb_erp_brand_css() : '';
    if ($ratebBrandCss !== '') {
        echo '<style id="rateb-brand-tokens">' . $ratebBrandCss . '</style>';
    }
    ?>
</head>
<body class="rateb-auth-page">
    <?php /* Decorative only: single-locale taglines, transform-driven drift, hidden from AT. */ ?>
    <div class="rateb-auth-bg" aria-hidden="true">
        <?php foreach ([9, 1, 2, 3, 4, 5, 6, 7, 8, 10] as $i) { ?>
        <?php /* Outer node drifts (parallax), inner node floats and fades — two transforms, no conflict. */ ?>
        <span class="rateb-auth-tag"><b><?php echo Rateb\App\Core\View::escape(__('auth_tagline_' . $i)); ?></b></span>
        <?php } ?>
    </div>
    <div class="rateb-auth-card">
        <div class="rateb-auth-head">
            <?php Rateb\App\Core\View::partial('tenant-brand-mark', ['variant' => 'auth']); ?>
            <div class="btn-group btn-group-sm rateb-auth-locale">
                <a href="<?php echo htmlspecialchars(function_exists('rateb_locale_switch_url') ? rateb_locale_switch_url('en') : rateb_erp_locale_base_url('en'), ENT_QUOTES, 'UTF-8'); ?>"
                   class="btn btn-outline-secondary<?php echo $locale === 'en' ? ' active' : ''; ?>"
                   data-rateb-full-nav="1">EN</a>
                <a href="<?php echo htmlspecialchars(function_exists('rateb_locale_switch_url') ? rateb_locale_switch_url('ar') : rateb_erp_locale_base_url('ar'), ENT_QUOTES, 'UTF-8'); ?>"
                   class="btn btn-outline-secondary<?php echo $locale === 'ar' ? ' active' : ''; ?>"
                   data-rateb-full-nav="1">عربي</a>
            </div>
            <div class="rateb-auth-theme">
                <?php Rateb\App\Core\View::partial('theme-palette', ['themePaletteId' => 'rateb-auth-theme-palette']); ?>
            </div>
        </div>
        <?php Rateb\App\Core\View::partial('flash'); ?>
        <?php echo $pageContent; ?>
    </div>
    <script src="<?php echo rateb_bootstrap_js(); ?>"></script>
    <script src="<?php echo rateb_asset('js/theme.js'); ?>"></script>
    <script src="<?php echo rateb_asset('js/auth-promo-bg.js'); ?>" defer></script>
    <script>
    (function () {
        try {
            if (!('serviceWorker' in navigator)) return;
            // Only ask SW to drop cached auth HTML — never force navigation to login?err=session
            // (that path previously purged cookies and logged users out on every icon / F5).
            var purge = function () {
                if (navigator.serviceWorker.controller) {
                    navigator.serviceWorker.controller.postMessage({ type: 'PURGE_ERP_AUTH_CACHE' });
                }
            };
            purge();
            navigator.serviceWorker.ready.then(function (reg) {
                if (reg.active) {
                    reg.active.postMessage({ type: 'PURGE_ERP_AUTH_CACHE' });
                }
            }).catch(function () {});
        } catch (e) {}
    })();
    </script>
</body>
</html>
