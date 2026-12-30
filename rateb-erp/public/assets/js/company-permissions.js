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
        // The button and master checkbox already toggle from inline handlers, so a cached
        // older script cannot swallow the click and a second listener cannot close the panel again.
        if (toggle) {
            toggle.dataset.ratebCpBound = '1';
        }
        if (master) {
            master.dataset.ratebCpBound = '1';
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
                var groupId = el.getAttribute('data-his-group') || '';
                if (groupId) {
                    var groupBox = document.getElementById('cp_his_group_' + groupId);
                    var groupItems = hisSections().filter(function (section) {
                        return section.getAttribute('data-his-group') === groupId;
                    });
                    if (groupBox) {
                        groupBox.checked = groupItems.length > 0 && groupItems.every(function (section) { return section.checked; });
                    }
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
