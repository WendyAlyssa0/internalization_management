/* =====================================================================
   PSUxIZN Applicant Portal: mobile sidebar drawer (UI only)
   ---------------------------------------------------------------------
   asset/js/shared/sidebar.js (shared with the admin portal) opens the drawer by
   adding .open to #mainSidebar, but has no way to close it again on the
   applicant portal. This script adds closing and keeps the page in sync:
     - the menu button toggles the drawer (open -> close)
     - tapping outside the drawer, or pressing Escape, closes it
     - body.sidebar-open shows the backdrop (asset/css/applicant_portal.css)
     - aria-expanded on the menu button reflects the state
   No data, requests or navigation are involved.
   ===================================================================== */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var sidebar = document.getElementById('mainSidebar');
        var toggle  = document.getElementById('sidebarToggle');
        if (!sidebar || !toggle) return;

        function isOpen() {
            return sidebar.classList.contains('open') || sidebar.classList.contains('is-open');
        }

        function sync() {
            var open = isOpen();
            document.body.classList.toggle('sidebar-open', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            toggle.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
        }

        function close() {
            sidebar.classList.remove('open', 'is-open');
            document.body.style.overflow = '';
            sync();
        }

        /* Capture phase: when the drawer is already open, the button closes it
           (and sidebar.js, which only ever opens, does not run). */
        toggle.addEventListener('click', function (e) {
            if (isOpen()) {
                e.stopImmediatePropagation();
                close();
            }
        }, true);

        document.addEventListener('click', function (e) {
            if (isOpen() && !sidebar.contains(e.target) && !toggle.contains(e.target)) close();
        });

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && isOpen()) {
                close();
                toggle.focus();
            }
        });

        /* Follow class changes made by sidebar.js */
        new MutationObserver(sync).observe(sidebar, { attributes: true, attributeFilter: ['class'] });
        sync();
    });
})();
