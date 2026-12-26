/* Script for admin/admin_outbound_students.php */
(function () {
    var searchInput    = document.getElementById('searchInput');
    var typeFilter     = document.getElementById('typeFilter');
    var statusFilter   = document.getElementById('statusFilter');
    var travelFilter   = document.getElementById('travelFilter');
    var mobilityFilter = document.getElementById('mobilityFilter');
    var rows           = Array.prototype.slice.call(document.querySelectorAll('#tableBody tr[data-name]'));
    var noMatchRow     = document.getElementById('noMatchRow');
    var pageInfo       = document.getElementById('pageInfo');
    var pageButtons    = document.getElementById('pageButtons');
    var PAGE_SIZE      = window.OUTBOUND_STUDENTS_DATA.PAGE_SIZE;
    var currentPage    = 1;

    function render() {
        var search   = searchInput.value.toLowerCase().trim();
        var type     = typeFilter.value;
        var status   = statusFilter.value;
        var travel   = travelFilter.value;
        var mobility = mobilityFilter ? mobilityFilter.value : '';
        var matches = rows.filter(function (row) {
            return (!search   || (row.dataset.name || '').includes(search))
                && (!type     || row.dataset.type === type)
                && (!status   || row.dataset.status === status)
                && (!travel   || row.dataset.travel === travel)
                && (!mobility || row.dataset.mobility === mobility);
        });
        var totalPages = Math.max(1, Math.ceil(matches.length / PAGE_SIZE));
        if (currentPage > totalPages) currentPage = totalPages;
        var first = (currentPage - 1) * PAGE_SIZE;
        var onPage = matches.slice(first, first + PAGE_SIZE);
        rows.forEach(function (row) { row.style.display = onPage.indexOf(row) !== -1 ? '' : 'none'; });
        if (noMatchRow) noMatchRow.style.display = rows.length && !matches.length ? '' : 'none';
        pageInfo.textContent = 'Showing ' + onPage.length + ' of ' + matches.length + ' application' + (matches.length === 1 ? '' : 's');

        pageButtons.innerHTML = '';
        function addButton(html, page, opts) {
            var el;
            if (opts.disabled) { el = document.createElement('button'); el.disabled = true; }
            else {
                el = document.createElement('a'); el.href = '#';
                el.addEventListener('click', function (e) { e.preventDefault(); currentPage = page; render(); });
            }
            el.innerHTML = html;
            if (opts.arrow) el.classList.add('page-arrow');
            if (opts.active) el.classList.add('active');
            if (opts.label) el.setAttribute('aria-label', opts.label);
            pageButtons.appendChild(el);
        }
        addButton('<i class="fa fa-angle-left"></i>', currentPage - 1, { arrow: true, label: 'Previous page', disabled: currentPage <= 1 });
        for (var i = 1; i <= totalPages; i++) addButton(String(i), i, { active: i === currentPage, label: 'Page ' + i });
        addButton('<i class="fa fa-angle-right"></i>', currentPage + 1, { arrow: true, label: 'Next page', disabled: currentPage >= totalPages });
    }
    function refilter() { currentPage = 1; render(); }

    searchInput.addEventListener('input', refilter);
    [typeFilter, statusFilter, travelFilter, mobilityFilter].forEach(function (s) { if (s) s.addEventListener('change', refilter); });

    /* Server-side search too: Enter reloads with ?search= (finds rows past the first 1000) */
    searchInput.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter') return;
        e.preventDefault();
        var url = new URL(window.location.href);
        url.searchParams.set('page', 'outbound_students');
        if (searchInput.value.trim() === '') url.searchParams.delete('search');
        else url.searchParams.set('search', searchInput.value.trim());
        window.location.href = url.toString();
    });

    /* After an arrival change: open the page with that row, then fade the highlight */
    var savedRow = document.getElementById('obSavedRow');
    if (savedRow) {
        var idx = rows.indexOf(savedRow);
        if (idx >= 0) currentPage = Math.floor(idx / PAGE_SIZE) + 1;
        setTimeout(function () { savedRow.classList.add('is-faded'); }, 2500);
    }
    render();

    var saved = document.getElementById('obSaved');
    if (saved) setTimeout(function () { saved.classList.add('is-gone'); setTimeout(function () { saved.remove(); }, 700); }, 3500);
})();
