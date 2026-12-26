/* Script for user/user_post_program.php */
/* Choose a card: its part opens below. The file checks are in user_upload_box.js. */
(function () {
    var parts = Array.from(document.querySelectorAll('.pp-page [data-part]'));
    if (!parts.length) return;
    function choose(id, move) {
        var part = document.getElementById(id);
        if (parts.indexOf(part) === -1) return false;
        parts.forEach(function (p) { p.hidden = p !== part; p.classList.toggle('is-new', move && p === part); });
        document.querySelectorAll('.pp-page [data-card]').forEach(function (c) {
            var on = c.dataset.card === id;
            c.classList.toggle('is-on', on);
            c.querySelector('.pp-pick').setAttribute('aria-expanded', String(on));
        });
        if (move) part.scrollIntoView({ block: 'nearest', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
        return true;
    }
    document.querySelectorAll('.pp-page .pp-pick').forEach(function (a) {
        a.setAttribute('aria-controls', a.hash.slice(1));
        a.addEventListener('click', function (e) {
            var part = document.getElementById(a.hash.slice(1));
            if (part && !part.hidden) {   // the open one: close it
                part.hidden = true; a.closest('[data-card]').classList.remove('is-on'); a.setAttribute('aria-expanded', 'false');
                e.preventDefault(); return;
            }
            if (!choose(a.hash.slice(1), true)) return;
            e.preventDefault();
            history.replaceState(null, '', a.hash);
        });
    });
    var open = parts.filter(function (p) { return !p.hidden; })[0] || parts[0];
    if (!choose(location.hash.slice(1), false)) choose(open.id, false);
})();

/* Confirmations. The narrative report's prompt used to be written with \x27 inside an
   onclick attribute, which is invalid JavaScript there, so it never showed. */
document.querySelectorAll('.pp-page form[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (e) {
        if (!window.confirm(form.dataset.confirm)) e.preventDefault();
    });
});

/* One click only: disable the Submit button while the upload is sending */
document.querySelectorAll('.pp-page form:is(.pp-upload, .pp-weekly)').forEach(function (form) {
    form.addEventListener('submit', function (e) {
        if (e.defaultPrevented) return;
        var btn = form.querySelector('.pp-btn');
        if (btn) setTimeout(function () { btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> Sending…'; }, 0);
    });
});

/* Narrative report: live character count (300 minimum, 20,000 maximum) */
document.querySelectorAll('.pp-page textarea[data-count]').forEach(function (ta) {
    var out = document.getElementById(ta.dataset.count);
    if (!out) return;
    var min = parseInt(ta.dataset.min || '300', 10), max = parseInt(ta.dataset.max || '20000', 10);
    var update = function () {
        var n = ta.value.trim().length;
        out.textContent = n.toLocaleString() + ' / ' + max.toLocaleString();
        out.classList.toggle('is-short', n > 0 && n < min);
        out.classList.toggle('is-ok', n >= min);
    };
    ta.addEventListener('input', update);
    update();
});
