/* Same tables and filters on every admin list page (.apps-page). Look: asset/css/admin/admin_parts.css
   1. Filters: the boxes hide behind one "Filters" button, and the main button moves to the search row
   2. Tables: on phones a row shows the name and status; tap it to see the rest
   3. Columns marked class="is-more" are hidden on computers; click the name to see them in a window */
(function () {
    var page = document.querySelector('.apps-page');
    if (!page) return;
    var el = function (tag, cls, text) { var n = document.createElement(tag); if (cls) n.className = cls; if (text) n.textContent = text; return n; };
    var icon = function (name) { var i = el('i', 'fa-solid ' + name); i.setAttribute('aria-hidden', 'true'); return i; };

    /* ---------- 1. Filters ---------- */
    var bar = page.querySelector('.apps-filter, .filter-bar');
    var tools = page.querySelector('.apps-toolbar, .toolbar');
    if (bar && tools) {
        var selects = Array.prototype.slice.call(bar.querySelectorAll('select'));
        var mains = Array.prototype.filter.call(bar.querySelectorAll('button, a'), function (b) {
            return !selects.length || b.type !== 'submit' && !/reset|clear/i.test(b.textContent + b.id) || /exportCsv/.test(b.id);
        });
        if (selects.length) {
            bar.classList.add('a-panel');
            bar.id = bar.id || 'adminFilters';
            selects.forEach(function (s) {
                if (s.closest('.filter-item')) return;
                var box = el('label', 'a-fbox');
                box.appendChild(el('span', '', s.getAttribute('aria-label') || s.options[0].text.replace(/^All /, '')));
                s.before(box);
                box.appendChild(s);
            });
            var button = el('button', 'apps-btn is-light a-filters-btn', ' Filters');
            var dot = el('span', 'a-dot');
            button.type = 'button';
            button.prepend(icon('fa-sliders'));
            button.appendChild(dot);
            button.setAttribute('aria-controls', bar.id);
            var open = function (yes) { bar.hidden = !yes; button.setAttribute('aria-expanded', String(yes)); };
            var count = function () {
                var n = selects.filter(function (s) { return s.selectedIndex > 0; }).length;
                dot.textContent = n;
                dot.hidden = n === 0;
                return n;
            };
            open(count() > 0);
            button.addEventListener('click', function () { open(bar.hidden); });
            bar.addEventListener('change', count);
            bar.addEventListener('click', function () { setTimeout(count, 0); });    // Reset
            tools.insertBefore(button, tools.querySelector('.create-btn, .apps-btn'));
        }
        if (selects.length || mains.length < 3) {
            mains.forEach(function (b) {
                if (!b.matches('.apps-btn, .an-icon')) b.classList.add('apps-btn', 'is-light');
                tools.appendChild(b);
            });
            if (!selects.length) bar.remove();
        }
    }

    /* ---------- 2. Tables ---------- */
    var win = null, moved = [], back = null;
    page.querySelectorAll('table').forEach(function (table) {
        if (!table.tHead || !table.tBodies[0]) return;
        var heads = Array.prototype.slice.call(table.tHead.rows[0].cells);
        var labels = heads.map(function (th) { return th.textContent.trim(); });
        var last = heads.length - 1;
        var status = labels.findIndex(function (t) { return /^(status|application)$/i.test(t); });
        var kind = heads.map(function (th, i) {
            if (i === 0) return 'is-name';
            if (i === last && /^actions?$/i.test(labels[i])) return 'is-acts';
            return i === status ? 'is-status' : (th.classList.contains('is-more') ? 'is-more' : 'is-cell');
        });
        table.classList.add('a-table');
        table.parentNode.classList.add('a-box');
        heads.forEach(function (th, i) { th.classList.add(kind[i]); });

        Array.prototype.forEach.call(table.tBodies[0].rows, function (row) {
            if (row.cells.length !== heads.length) { row.classList.add('is-full'); return; }
            Array.prototype.forEach.call(row.cells, function (td, i) { td.classList.add(kind[i]); if (kind[i] !== 'is-acts') td.dataset.l = labels[i]; });

            var arrow = el('button', 'a-more');
            arrow.type = 'button';
            arrow.setAttribute('aria-label', 'Show more');
            arrow.setAttribute('aria-expanded', 'false');
            arrow.appendChild(icon('fa-chevron-down'));
            row.cells[0].appendChild(arrow);
            row.addEventListener('click', function (e) {
                if (!arrow.offsetParent || (e.target.closest('a, button, input, select, label, form') && !arrow.contains(e.target))) return;
                arrow.setAttribute('aria-expanded', String(row.classList.toggle('is-open')));
            });

            /* the name opens the details */
            var view = row.querySelector('.a-view');
            if (!view && kind.indexOf('is-more') < 0) return;
            var name = row.cells[0].querySelector('.um-cell-text > span, strong, b, .cell-person, .user-name-cell span[style]:not(:has(span)), .cell-name') || row.cells[0].firstElementChild;
            if (!name) return;
            name.classList.add('a-name');
            name.setAttribute('role', 'button');
            name.tabIndex = 0;
            name.title = 'View details';
            var show = function () { if (view) view.click(); else openRow(row, name); };
            name.addEventListener('click', function () { if (!arrow.offsetParent) show(); });
            name.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); show(); } });
        });
    });

    /* The search and the filters stand inside the card of their table, as on Applications */
    if (tools) {
        var next = Array.prototype.find.call(page.querySelectorAll('.a-box, .tv-card, .an-card, .table-card'), function (x) { return tools.compareDocumentPosition(x) & Node.DOCUMENT_POSITION_FOLLOWING; });
        var card = next && (next.closest('.table-card, .an-card, .tv-card') || next);
        if (card && !card.contains(tools)) {
            var inside = el('div', 'a-inside');
            var tabs = tools.parentNode.querySelector(':scope > nav, :scope > .tv-tabs, :scope > [class*="tabs"]');
            inside.appendChild(tools);
            if (tabs && !tabs.contains(card) && (tabs.compareDocumentPosition(card) & Node.DOCUMENT_POSITION_FOLLOWING)) inside.appendChild(tabs);
            if (bar && bar.isConnected && bar.matches('.a-panel') && !tools.contains(bar)) inside.appendChild(bar);
            card.prepend(inside);
        }
    }

    /* ---------- 3. The window with the hidden columns ---------- */
    function build() {
        win = el('div', 'a-win');
        win.innerHTML = '<div class="a-win-box" role="dialog" aria-modal="true" aria-labelledby="aWinName"><div class="a-win-top"><h3 id="aWinName"></h3>'
            + '<button type="button" class="a-x" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></div><dl class="a-win-in"></dl></div>';
        document.body.appendChild(win);
        win.addEventListener('click', function (e) { if (e.target === win || e.target.closest('.a-x, .tv-icon')) closeRow(); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeRow(); });
    }
    function openRow(row, name) {
        if (!win) build();
        back = name;
        win.querySelector('h3').textContent = name.textContent.trim();
        var list = win.querySelector('dl');
        list.textContent = '';
        Array.prototype.forEach.call(row.cells, function (td) {
            if (td.matches('.is-name, .is-acts')) return;
            var line = el('div'), value = el('dd');
            line.append(el('dt', '', td.dataset.l), value);
            if (td.matches('.is-more')) {                       // move the real buttons and boxes, so they still work
                moved.push([td, value]);
                value.append.apply(value, Array.prototype.slice.call(td.childNodes));
            } else {
                value.append.apply(value, Array.prototype.slice.call(td.cloneNode(true).childNodes));
                value.querySelectorAll('form, button').forEach(function (x) {
                    if (x.matches('.status-badge')) { var label = el('span', x.className, x.textContent.trim()); label.classList.remove('status-toggle'); x.replaceWith(label); }
                    else x.remove();
                });
            }
            if (!value.textContent.trim() && !value.querySelector('input, select, button, a')) value.textContent = 'Not set';
            list.appendChild(line);
        });
        win.classList.add('open');
        document.body.style.overflow = 'hidden';
        win.querySelector('.a-x').focus();
    }
    function closeRow() {
        if (!win || !win.classList.contains('open')) return;
        moved.forEach(function (pair) { pair[0].append.apply(pair[0], Array.prototype.slice.call(pair[1].childNodes)); });
        moved = [];
        win.classList.remove('open');
        document.body.style.overflow = '';
        if (back) back.focus();
    }
})();

/* 4. The "Add ..." button of a list page stands in the blue banner, the same on every page */
(function () {
    var banner = document.querySelector('.container .u-ban.is-small');
    var tools = document.querySelector('.container :is(.a-tools, .apps-toolbar, .toolbar)');
    if (!banner || !tools) return;
    var plus = tools.querySelector('.fa-plus');
    var button = plus && plus.closest('button, a');
    if (!button || button.type === 'submit') return;
    var words = document.createElement('span');
    words.textContent = button.textContent.trim();
    plus.className = 'fa-solid fa-plus';
    button.replaceChildren(plus, words);
    button.className = 'u-btn is-white k-add';
    banner.classList.add('has-add');
    banner.appendChild(button);
    if (!Array.prototype.some.call(tools.children, function (x) { return x.offsetParent; })) tools.hidden = true;
})();
