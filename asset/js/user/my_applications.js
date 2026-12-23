/* Script for user/my_applications.php */
/* Filter applications by status group */
(function () {
    var bar = document.querySelector('.apps-page .ma-filter');
    if (!bar) return;
    var cards = document.querySelectorAll('.apps-page .app-card');
    var none  = document.getElementById('maNone');
    bar.addEventListener('click', function (e) {
        var btn = e.target.closest('button[data-filter]');
        if (!btn) return;
        bar.querySelectorAll('button').forEach(function (b) {
            b.classList.toggle('active', b === btn);
            b.setAttribute('aria-pressed', b === btn ? 'true' : 'false');
        });
        var f = btn.dataset.filter, shown = 0;
        cards.forEach(function (c) {
            var on = f === 'all' || c.dataset.group === f;
            c.style.display = on ? '' : 'none';
            if (on) shown++;
        });
        if (none) none.style.display = shown ? 'none' : 'block';
    });
})();
