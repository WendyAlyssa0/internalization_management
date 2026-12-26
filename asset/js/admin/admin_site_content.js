/* Script for admin/admin_site_content.php */
(function () {
    document.querySelectorAll('.sc-reset').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var el = document.getElementById(btn.dataset.target);
            if (el) { el.value = el.dataset.default || ''; el.focus(); }
        });
    });
    // Come back to the section that was being edited after saving
    var form = document.getElementById('scForm'), anchor = document.getElementById('scAnchor');
    var dirty = window.SITE_CONTENT_DATA.dirty, submitting = false;
    form.addEventListener('input', function () { dirty = true; });
    document.querySelectorAll('.sc-reset').forEach(function (btn) { btn.addEventListener('click', function () { dirty = true; }); });
    form.addEventListener('submit', function () { submitting = true; });
    window.addEventListener('beforeunload', function (e) {
        if (dirty && !submitting) { e.preventDefault(); e.returnValue = ''; }
    });
    form.addEventListener('focusin', function (e) {
        var card = e.target.closest('.sc-card');
        if (card) anchor.value = card.id;
    });
})();
