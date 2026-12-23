/* Script for user/travel_information.php */
(function () {
    /* Show / hide the full passport number */
    var b = document.getElementById('mtReveal'), s = document.getElementById('mtPassNo');
    if (b && s) {
        b.addEventListener('click', function () {
            var show = b.getAttribute('aria-pressed') !== 'true';
            s.textContent = show ? s.dataset.full : s.dataset.masked;
            b.textContent = show ? 'Hide' : 'Show';
            b.setAttribute('aria-pressed', show ? 'true' : 'false');
        });
    }
    /* Confirmation before checking in */
    document.querySelectorAll('.mt-page form[data-confirm]').forEach(function (f) {
        f.addEventListener('submit', function (e) { if (!window.confirm(f.dataset.confirm)) e.preventDefault(); });
    });
    /* Request note counter */
    var n = document.getElementById('mtNote'), c = document.getElementById('mtNoteCount');
    if (n && c) n.addEventListener('input', function () { c.textContent = n.value.length + ' / 300'; });
})();
