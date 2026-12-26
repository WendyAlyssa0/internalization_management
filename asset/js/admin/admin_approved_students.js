/* Script for admin/admin_approved_students.php */
(function () {
    const searchInput    = document.getElementById('searchInput');
    const typeFilter     = document.getElementById('typeFilter');
    const mobilityFilter = document.getElementById('mobilityFilter');
    const countryFilter  = document.getElementById('countryFilter');
    const docsFilter     = document.getElementById('docsFilter');
    const tabs           = Array.from(document.querySelectorAll('#travelTabs button'));
    const resetBtn       = document.getElementById('resetFilters');
    const exportBtn      = document.getElementById('exportCsv');
    const rows           = Array.from(document.querySelectorAll('#tableBody tr[data-search]'));
    const noMatchRow     = document.getElementById('noMatchRow');
    const pageInfo       = document.getElementById('pageInfo');
    const pageButtons    = document.getElementById('pageButtons');
    const PAGE_SIZE      = window.APPROVED_STUDENTS_DATA.PAGE_SIZE;
    let travel           = '';
    let currentPage      = 1;
    let currentMatches   = rows.slice();

    function renderPage(matches) {
        const totalPages = Math.max(1, Math.ceil(matches.length / PAGE_SIZE));
        if (currentPage > totalPages) currentPage = totalPages;
        const first  = (currentPage - 1) * PAGE_SIZE;
        const onPage = matches.slice(first, first + PAGE_SIZE);
        rows.forEach(function (row) { row.style.display = onPage.indexOf(row) !== -1 ? '' : 'none'; });
        pageInfo.textContent = 'Showing ' + onPage.length + ' of ' + matches.length + ' participant' + (matches.length === 1 ? '' : 's');
        pageButtons.innerHTML = '';
        function addButton(html, page, opts) {
            let el;
            if (opts.disabled) { el = document.createElement('button'); el.disabled = true; }
            else {
                el = document.createElement('a'); el.href = '#';
                el.addEventListener('click', function (e) { e.preventDefault(); currentPage = page; renderPage(matches); });
            }
            el.innerHTML = html;
            if (opts.arrow) el.classList.add('page-arrow');
            if (opts.active) el.classList.add('active');
            if (opts.label) el.setAttribute('aria-label', opts.label);
            pageButtons.appendChild(el);
        }
        addButton('<i class="fa fa-angle-left"></i>', currentPage - 1, { arrow: true, label: 'Previous page', disabled: currentPage <= 1 });
        for (let i = 1; i <= totalPages; i++) addButton(String(i), i, { active: i === currentPage, label: 'Page ' + i });
        addButton('<i class="fa fa-angle-right"></i>', currentPage + 1, { arrow: true, label: 'Next page', disabled: currentPage >= totalPages });
    }

    function applyFilters() {
        const keyword  = searchInput.value.toLowerCase().trim();
        const type     = typeFilter.value, mobility = mobilityFilter.value, country = countryFilter.value, docs = docsFilter.value;
        const perMobility = {};
        let arrived = 0;
        const matches = rows.filter(function (row) {
            const show = (row.dataset.search || '').includes(keyword)
                && (!type     || row.dataset.type === type)
                && (!mobility || row.dataset.mobility === mobility)
                && (!country  || row.dataset.country === country)
                && (!travel   || row.dataset.travel === travel)
                && (!docs || (docs === 'complete' ? row.dataset.docs === 'complete' : row.dataset.docs !== 'complete'));
            if (show) {
                perMobility[row.dataset.mobility] = (perMobility[row.dataset.mobility] || 0) + 1;
                if (row.dataset.travel === 'arrived' || row.dataset.travel === 'completed') arrived++;
            }
            return show;
        });
        document.getElementById('count-total').textContent = matches.length;
        document.getElementById('count-arrived').textContent = arrived;
        document.querySelectorAll('[data-count-mobility]').forEach(function (el) { el.textContent = perMobility[el.dataset.countMobility] || 0; });
        if (noMatchRow) noMatchRow.style.display = (matches.length === 0 && rows.length > 0) ? '' : 'none';
        currentMatches = matches;
        renderPage(matches);
    }

    function refilter() { currentPage = 1; applyFilters(); }
    function setTab(key) {
        travel = key;
        tabs.forEach(function (t) { const on = t.dataset.travel === key; t.classList.toggle('active', on); t.setAttribute('aria-selected', on ? 'true' : 'false'); });
        refilter();
    }
    tabs.forEach(function (t) { t.addEventListener('click', function () { setTab(t.dataset.travel); }); });
    searchInput.addEventListener('input', refilter);
    [typeFilter, mobilityFilter, countryFilter, docsFilter].forEach(function (s) { s.addEventListener('change', refilter); });
    resetBtn.addEventListener('click', function () {
        searchInput.value = '';
        [typeFilter, mobilityFilter, countryFilter, docsFilter].forEach(function (s) { s.value = ''; });
        setTab('');
    });

    /* Export CSV: every row that matches the search, tab and filters (all pages) */
    exportBtn.addEventListener('click', function () {
        const head = Array.from(document.querySelectorAll('.table-card thead th')).map(function (th) { return th.textContent.trim(); });
        const text = function (cell) { return cell.dataset.csv !== undefined ? cell.dataset.csv : cell.textContent.replace(/\s+/g, ' ').trim(); };
        const esc = function (v) { return '"' + String(v).replace(/"/g, '""') + '"'; };
        const lines = [head.map(esc).join(',')];
        currentMatches.forEach(function (row) { lines.push(Array.from(row.cells).map(function (c) { return esc(text(c)); }).join(',')); });
        const blob = new Blob(['\ufeff' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' });
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = 'approved-participants-' + new Date().toISOString().slice(0, 10) + '.csv';
        document.body.appendChild(a); a.click();
        setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 500);
    });

    applyFilters();
})();
