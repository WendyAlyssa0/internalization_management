/* Script for the table in admin/admin_applications.php. The review page has its own: admin_application_review.js */
(function () {
    'use strict';
    var form = document.getElementById('filterForm');
    if (!form) return;

    /* ---------- Search and filters ---------- */
    var search = document.getElementById('searchInput'), timer;
    search.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(function () { form.submit(); }, 700);
    });
    if (search.value) {                  // keep typing after the list reloads
        search.focus({ preventScroll: true });
        search.setSelectionRange(search.value.length, search.value.length);
    }
    document.getElementById('campusFilter').addEventListener('change', function () {   // each campus has its own degree programs
        form.elements.degree_program.value = '';
        form.submit();
    });

    /* ---------- Press anywhere on a row to open it ---------- */
    var table = document.getElementById('tableBody');
    if (table) table.addEventListener('click', function (e) {
        var row = e.target.closest('tr');
        if (!row || e.target.closest('a, button') || String(window.getSelection())) return;
        row.querySelector('.ap-name').click();
    });

    /* the chosen tab is in view on a phone */
    var tab = document.querySelector('.ap-tabs .is-on');
    if (tab) tab.parentNode.scrollLeft = tab.offsetLeft - 60;
})();
