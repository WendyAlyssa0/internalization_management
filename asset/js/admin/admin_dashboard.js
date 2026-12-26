/* Script for admin/admin_dashboard.php */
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
        show(panel.hasAttribute('data-open') || window.matchMedia('(min-width:901px)').matches);   // computers: always open
        button.addEventListener('click', function () { show(panel.hidden); });
    });
})();

/* A choice where every option is a page: status, direction and country above the tables */
document.querySelectorAll('select[data-go]').forEach(function (box) {
    box.addEventListener('change', function () { location.href = box.value; });
});

/* A choice that opens the page again as soon as it changes (campus on the Dashboard, boxes on Reports) */
document.querySelectorAll('select[data-send]').forEach(function (box) {
    box.addEventListener('change', function () { box.form.submit(); });
});

/* Dashboard: click a number of the Overview to see what is behind it. Arrow keys work too. */
(function () {
    var tabs = Array.prototype.slice.call(document.querySelectorAll('.k-fig [role=tab]'));
    function open(tab) {
        tabs.forEach(function (t) {
            var on = t === tab;
            t.setAttribute('aria-selected', String(on));
            t.tabIndex = on ? 0 : -1;
            document.getElementById(t.getAttribute('aria-controls')).hidden = !on;
        });
    }
    tabs.forEach(function (tab, i) {
        if (tab.getAttribute('aria-selected') !== 'true') tab.tabIndex = -1;
        tab.addEventListener('click', function () { open(tab); });
        tab.addEventListener('keydown', function (e) {
            var step = e.key === 'ArrowRight' ? 1 : (e.key === 'ArrowLeft' ? -1 : 0);
            if (!step) return;
            e.preventDefault();
            var next = tabs[(i + step + tabs.length) % tabs.length];
            open(next);
            next.focus();
        });
    });
})();

/* Programs and Partners: the "Add" button stands beside the search */
(function () {
    var add = document.querySelector('.tp.mk .k-head > button.u-btn'), row = document.querySelector('.tp.mk .k-tools');
    if (add && row) { add.classList.add('k-add'); row.appendChild(add); }
})();
