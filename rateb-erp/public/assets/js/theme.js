(function () {
    'use strict';

    if (window.__RATEB_THEME_BOUND__) {
        try {
            if (typeof window.ratebApplyTheme === 'function') {
                window.ratebApplyTheme();
            }
        } catch (eRe) { /* ignore */ }
        return;
    }
    window.__RATEB_THEME_BOUND__ = true;

    var LEGACY_KEY = 'rateb_theme';
    var SCOPE_KEYS = { erp: 'rateb_erp_theme', pos: 'rateb_pos_theme' };
    var PALETTES = {
        'ocean-light': { bs: 'light', color: '#d7e8f8', from: '#1e3a8a', to: '#06b6d4' },
        'emerald-light': { bs: 'light', color: '#d7efe6', from: '#065f46', to: '#2dd4bf' },
        'royal-light': { bs: 'light', color: '#e4e0f8', from: '#4338ca', to: '#8b5cf6' },
        'sunset-light': { bs: 'light', color: '#f8e6d8', from: '#d97706', to: '#fb7185' },
        'ocean-dark': { bs: 'dark', color: '#0b1120', from: '#1e3a8a', to: '#22d3ee' },
        'emerald-dark': { bs: 'dark', color: '#071410', from: '#064e3b', to: '#2dd4bf' },
        'royal-dark': { bs: 'dark', color: '#0d0b1a', from: '#312e81', to: '#a78bfa' },
        'sunset-dark': { bs: 'dark', color: '#14110e', from: '#292524', to: '#f59e0b' }
    };
    var root = document.documentElement;

    function detectScope() {
        var scoped = root.getAttribute('data-theme-scope');
        if (scoped === 'pos' || scoped === 'erp') {
            return scoped;
        }
        var body = document.body;
        if (body && (body.classList.contains('rateb-pos-shell') || body.classList.contains('pos-v2-body'))) {
            return 'pos';
        }
        return 'erp';
    }

    function storageKey(scope) {
        return SCOPE_KEYS[scope || detectScope()] || SCOPE_KEYS.erp;
    }

    function prefersDark() {
        try {
            return !!(window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
        } catch (eMq) {
            return true;
        }
    }

    function normalizeErpTheme(mode) {
        var raw = String(mode || '').toLowerCase();
        if (PALETTES[raw]) {
            return raw;
        }
        if (raw === 'light') {
            return 'ocean-light';
        }
        if (raw === 'auto') {
            return prefersDark() ? 'ocean-dark' : 'ocean-light';
        }
        return 'ocean-dark';
    }

    function readSaved(scope) {
        var resolved = scope || detectScope();
        var saved = null;
        try {
            saved = localStorage.getItem(storageKey(resolved));
        } catch (eLs) { /* ignore */ }
        if (saved) {
            return saved;
        }
        if (resolved === 'erp') {
            try {
                return localStorage.getItem(LEGACY_KEY) || 'ocean-dark';
            } catch (eLeg) {
                return 'ocean-dark';
            }
        }
        return 'dark';
    }

    function resolveBsTheme(mode) {
        if (detectScope() === 'erp') {
            return PALETTES[normalizeErpTheme(mode)].bs;
        }
        if (mode === 'auto') {
            return prefersDark() ? 'dark' : 'light';
        }
        return mode === 'light' ? 'light' : 'dark';
    }

    function closePalettes(except) {
        document.querySelectorAll('[data-rateb-theme-palette]').forEach(function (wrap) {
            if (except && wrap === except) {
                return;
            }
            var toggle = wrap.querySelector('.rateb-theme-palette__toggle');
            var menu = wrap.querySelector('.rateb-theme-palette__menu');
            wrap.classList.remove('is-open');
            if (toggle) {
                toggle.setAttribute('aria-expanded', 'false');
            }
            if (menu) {
                menu.hidden = true;
            }
        });
    }

    function syncThemeButtons(mode) {
        var chosen = detectScope() === 'erp' ? normalizeErpTheme(mode) : mode;
        document.querySelectorAll('[data-theme-choice]').forEach(function (btn) {
            var pick = btn.getAttribute('data-theme-choice');
            var on = pick === chosen || (detectScope() === 'erp' && pick === mode);
            btn.classList.toggle('active', on);
            btn.classList.toggle('is-active', on);
            btn.setAttribute('aria-pressed', on ? 'true' : 'false');
            if (btn.getAttribute('role') === 'option') {
                btn.setAttribute('aria-selected', on ? 'true' : 'false');
            }
        });
        document.querySelectorAll('[data-rateb-theme-palette]').forEach(function (wrap) {
            var current = wrap.querySelector('[data-rateb-theme-current]');
            var swatch = wrap.querySelector('[data-rateb-theme-swatch]');
            var selected = wrap.querySelector('[data-theme-choice="' + chosen + '"]');
            if (current && selected) {
                var name = selected.querySelector('.rateb-theme-palette__name');
                current.textContent = name ? name.textContent : chosen;
            }
            if (swatch && PALETTES[chosen]) {
                swatch.style.setProperty('--swatch-from', PALETTES[chosen].from);
                swatch.style.setProperty('--swatch-to', PALETTES[chosen].to);
            }
        });
    }

    function applyTheme(mode) {
        var scope = detectScope();
        var chosen = mode || readSaved() || (scope === 'erp' ? 'ocean-dark' : 'dark');
        var palette = '';
        var bs = 'dark';
        if (scope === 'erp') {
            palette = normalizeErpTheme(chosen);
            chosen = palette;
            bs = PALETTES[palette].bs;
            root.setAttribute('data-rateb-palette', palette);
            root.setAttribute('data-theme', bs);
        } else {
            if (chosen !== 'light' && chosen !== 'dark' && chosen !== 'auto') {
                chosen = 'dark';
            }
            bs = resolveBsTheme(chosen);
            root.setAttribute('data-theme', chosen);
        }
        root.setAttribute('data-bs-theme', bs);
        try {
            localStorage.setItem(storageKey(), chosen);
            if (scope === 'erp') {
                localStorage.setItem(LEGACY_KEY, chosen);
            }
        } catch (eSet) { /* ignore */ }
        try {
            var link = document.getElementById('rateb-theme-css');
            if (link) {
                var next = bs === 'light'
                    ? (link.getAttribute('data-light-href') || '')
                    : (link.getAttribute('data-dark-href') || '');
                if (next && link.getAttribute('href') !== next) {
                    link.setAttribute('href', next);
                }
            }
        } catch (eThemeCss) { /* ignore */ }
        try {
            window.__RATEB_ERP_THEME_BS__ = bs;
        } catch (eWin) { /* ignore */ }
        try {
            var themeColor = document.querySelector('meta[name="theme-color"]');
            if (themeColor) {
                themeColor.setAttribute('content', palette && PALETTES[palette] ? PALETTES[palette].color : (bs === 'light' ? '#cce0f5' : '#0b1120'));
            }
        } catch (eMeta) { /* ignore */ }
        syncThemeButtons(chosen);
        try {
            document.dispatchEvent(new CustomEvent('rateb:themechange', {
                detail: { mode: chosen, bs: bs, palette: palette }
            }));
        } catch (eEv) { /* ignore */ }
    }

    window.ratebApplyTheme = applyTheme;
    window.ratebNormalizeErpTheme = normalizeErpTheme;

    document.addEventListener('click', function (ev) {
        var toggle = ev.target && ev.target.closest
            ? ev.target.closest('.rateb-theme-palette__toggle')
            : null;
        if (toggle) {
            ev.preventDefault();
            var wrap = toggle.closest('[data-rateb-theme-palette]');
            var menu = wrap ? wrap.querySelector('.rateb-theme-palette__menu') : null;
            var open = wrap && !wrap.classList.contains('is-open');
            closePalettes(open ? wrap : null);
            if (wrap && menu) {
                wrap.classList.toggle('is-open', open);
                toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
                menu.hidden = !open;
            }
            return;
        }
        var btn = ev.target && ev.target.closest
            ? ev.target.closest('[data-theme-choice]')
            : null;
        if (!btn) {
            if (!ev.target.closest || !ev.target.closest('[data-rateb-theme-palette]')) {
                closePalettes();
            }
            return;
        }
        ev.preventDefault();
        applyTheme(btn.getAttribute('data-theme-choice') || 'ocean-dark');
        closePalettes();
    }, true);

    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape') {
            closePalettes();
        }
    });

    function boot() {
        applyTheme(readSaved());
        if (window.matchMedia) {
            try {
                window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', function () {
                    if (readSaved() === 'auto') {
                        applyTheme('auto');
                    }
                });
            } catch (eMq) { /* ignore */ }
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot, { once: true });
    } else {
        boot();
    }
    document.addEventListener('rateb:nav:afterEnter', function () {
        syncThemeButtons(readSaved());
        closePalettes();
    });
})();
