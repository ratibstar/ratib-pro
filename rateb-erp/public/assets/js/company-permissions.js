/**
 * Company permissions edit — select / clear optional modules.
 * Works with soft-nav and without relying on a single inline IIFE.
 */
(function () {
    'use strict';

    function boxes() {
        return Array.prototype.slice.call(
            document.querySelectorAll('#rateb-company-permissions-form .rateb-cp-module:not([disabled])')
        );
    }

    function hisMaster() {
        return document.getElementById('cp_mod_his');
    }

    function hisSections() {
        return Array.prototype.slice.call(document.querySelectorAll('#rateb-company-permissions-form .rateb-cp-his-section'));
    }

    function hisPanel() {
        return document.getElementById('rateb-cp-his-sections');
    }

    function syncHisPanel(open) {
        var panel = hisPanel();
        var toggle = document.getElementById('rateb-cp-his-toggle');
        if (panel) {
            panel.classList.toggle('d-none', !open);
        }
        if (toggle) {
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
    }

    function selectAll() {
        boxes().forEach(function (el) {
            el.checked = true;
        });
        syncHisPanel(true);
    }

    function clearOptional() {
        boxes().forEach(function (el) {
            el.checked = false;
        });
        syncHisPanel(false);
    }

    function bind() {
        var selectBtn = document.getElementById('rateb-cp-select-all');
        var clearBtn = document.getElementById('rateb-cp-clear-all');
        if (selectBtn && !selectBtn.dataset.ratebCpBound) {
            selectBtn.dataset.ratebCpBound = '1';
            selectBtn.addEventListener('click', function (ev) {
                ev.preventDefault();
                selectAll();
            });
        }
        if (clearBtn && !clearBtn.dataset.ratebCpBound) {
            clearBtn.dataset.ratebCpBound = '1';
            clearBtn.addEventListener('click', function (ev) {
                ev.preventDefault();
                clearOptional();
            });
        }
        var master = hisMaster();
        var toggle = document.getElementById('rateb-cp-his-toggle');
        if (toggle && !toggle.dataset.ratebCpBound) {
            toggle.dataset.ratebCpBound = '1';
            toggle.addEventListener('click', function (ev) {
                ev.preventDefault();
                var panel = hisPanel();
                var open = panel ? panel.classList.contains('d-none') : true;
                syncHisPanel(open);
            });
        }
        if (master && !master.dataset.ratebCpBound) {
            master.dataset.ratebCpBound = '1';
            master.addEventListener('change', function () {
                hisSections().forEach(function (el) {
                    el.checked = master.checked;
                });
                syncHisPanel(master.checked);
            });
        }
        hisSections().forEach(function (el) {
            if (el.dataset.ratebCpBound) {
                return;
            }
            el.dataset.ratebCpBound = '1';
            el.addEventListener('change', function () {
                var any = hisSections().some(function (section) { return section.checked; });
                if (master) {
                    master.checked = any;
                }
                if (any) {
                    syncHisPanel(true);
                }
            });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bind);
    } else {
        bind();
    }
    document.addEventListener('rateb:soft-nav-ready', bind);
    document.addEventListener('rateb:page-ready', bind);
    window.RatebCompanyPermissions = { selectAll: selectAll, clearOptional: clearOptional, bind: bind };
})();
