/* Script for admin/dashboard.php */
(function () {
    var wrap = document.getElementById('admBellWrap'), btn = document.getElementById('admBell');
    if (!wrap || !btn) return;
    var set = function (open) { wrap.classList.toggle('open', open); btn.setAttribute('aria-expanded', open ? 'true' : 'false'); };
    btn.addEventListener('click', function (e) { e.stopPropagation(); set(!wrap.classList.contains('open')); });
    document.addEventListener('click', function (e) { if (!wrap.contains(e.target)) set(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') set(false); });
})();

/* "Where it shows" closes when you click outside or press Esc */
(function () {
    var box = document.querySelector('.adm-where');
    if (!box) return;
    document.addEventListener('click', function (e) { if (!box.contains(e.target)) box.open = false; });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') box.open = false; });
})();

/* Tables on phones (.u-table): a row shows the name and the status; tap it to see the rest */
(function () {
    document.querySelectorAll('.u-table tbody tr').forEach(function (row) {
        if (row.querySelectorAll('td').length < 3) return;
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'u-more';
        button.setAttribute('aria-expanded', 'false');
        button.setAttribute('aria-label', 'Show more');
        button.innerHTML = '<i class="fa-solid fa-chevron-down" aria-hidden="true"></i>';
        row.cells[0].appendChild(button);
        row.addEventListener('click', function (e) {
            if (!button.offsetParent || (e.target.closest('a, button, input, select') && !button.contains(e.target))) return;
            var open = row.classList.toggle('is-open');
            button.setAttribute('aria-expanded', String(open));
        });
    });
})();

/* "Filters" button: opens the filter boxes */
(function () {
    document.querySelectorAll('[data-filters]').forEach(function (button) {
        var panel = document.getElementById(button.dataset.filters);
        if (!panel) return;
        var show = function (open) { panel.hidden = !open; button.setAttribute('aria-expanded', String(open)); };
        show(panel.hasAttribute('data-open'));
        button.addEventListener('click', function () { show(panel.hidden); });
    });
})();
