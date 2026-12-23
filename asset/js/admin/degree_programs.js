/* Script for admin/degree_programs.php */
(function () {
    var CSRF = window.DEGREE_PROGRAMS_DATA.CSRF;
    /* campus id -> [[degree program id, lower-case name, applicants], ...] for the live checks in the form */
    var EXISTING = window.DEGREE_PROGRAMS_DATA.EXISTING;
    var searchInput  = document.getElementById('searchInput');
    var campusFilter = document.getElementById('campusFilter');
    var tabs         = Array.prototype.slice.call(document.querySelectorAll('#statusTabs button'));
    var status       = '';

    /* ---------- Toast (a message saved before a reload shows after it) ---------- */
    function showToast(type, message) {
        var old = document.querySelector('.toast'); if (old) old.remove();
        var t = document.createElement('div');
        t.className = 'toast toast--' + type;
        t.innerHTML = '<i class="fa fa-' + (type === 'success' ? 'check-circle' : 'exclamation-circle') + '"></i><span></span>';
        t.querySelector('span').textContent = message;
        document.body.appendChild(t);
        requestAnimationFrame(function () { t.classList.add('toast--show'); });
        setTimeout(function () { t.classList.remove('toast--show'); setTimeout(function () { t.remove(); }, 300); }, 3200);
    }
    function reloadWith(message) {
        try { sessionStorage.setItem('degreeProgramsToast', message); } catch (e) {}
        location.reload();
    }
    try {
        var pending = sessionStorage.getItem('degreeProgramsToast');
        if (pending) { sessionStorage.removeItem('degreeProgramsToast'); showToast('success', pending); }
    } catch (e) {}

    /* ---------- Filters + paging (10 per page) ---------- */
    var PAGE_SIZE = 10, currentPage = 1;
    var rows = Array.prototype.slice.call(document.querySelectorAll('#tableBody tr[data-name]'));
    var noMatchRow = document.getElementById('noMatchRow'), pageInfo = document.getElementById('pageInfo'), pageButtons = document.getElementById('pageButtons');
    try { var saved = parseInt(sessionStorage.getItem('degreeProgramsPage') || '1', 10); if (saved > 0) currentPage = saved; } catch (e) {}

    function render() {
        var q = searchInput.value.toLowerCase().trim(), campus = campusFilter.value;
        var matches = rows.filter(function (row) {
            return (!q || row.dataset.name.indexOf(q) !== -1 || row.dataset.campus.indexOf(q) !== -1)
                && (!campus || row.dataset.campus === campus)
                && (!status || row.dataset.status === status);
        });
        var totalPages = Math.max(1, Math.ceil(matches.length / PAGE_SIZE));
        if (currentPage > totalPages) currentPage = totalPages;
        var first = (currentPage - 1) * PAGE_SIZE, visible = matches.slice(first, first + PAGE_SIZE);
        rows.forEach(function (row) { row.style.display = visible.indexOf(row) !== -1 ? '' : 'none'; });
        if (noMatchRow) noMatchRow.style.display = (rows.length > 0 && matches.length === 0) ? '' : 'none';
        pageInfo.textContent = 'Showing ' + visible.length + ' of ' + matches.length + ' degree program' + (matches.length === 1 ? '' : 's');
        pageButtons.innerHTML = '';
        function addButton(html, page, opts) {
            var el;
            if (opts.disabled) { el = document.createElement('button'); el.disabled = true; }
            else {
                el = document.createElement('a'); el.href = '#';
                el.addEventListener('click', function (e) {
                    e.preventDefault(); currentPage = page;
                    try { sessionStorage.setItem('degreeProgramsPage', String(page)); } catch (err) {}
                    render();
                });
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
    function refilter() { currentPage = 1; try { sessionStorage.setItem('degreeProgramsPage', '1'); } catch (e) {} render(); }
    function setTab(key) {
        status = key;
        tabs.forEach(function (t) { var on = t.dataset.status === key; t.classList.toggle('active', on); t.setAttribute('aria-selected', on ? 'true' : 'false'); });
        refilter();
    }
    tabs.forEach(function (t) { t.addEventListener('click', function () { setTab(t.dataset.status); }); });
    searchInput.addEventListener('input', refilter);
    campusFilter.addEventListener('change', refilter);
    document.getElementById('resetFilters').addEventListener('click', function () { searchInput.value = ''; campusFilter.value = ''; setTab(''); });
    render();

    /* ---------- Modals ---------- */
    var createModal = document.getElementById('createModal'), confirmModal = document.getElementById('dpConfirm');
    function openModal(m) { m.classList.add('open'); document.body.style.overflow = 'hidden'; }
    function closeModal(m) { m.classList.remove('open'); if (!document.querySelector('.modal-backdrop.open')) document.body.style.overflow = ''; }
    [createModal, confirmModal].forEach(function (m) {
        m.addEventListener('click', function (e) { if (e.target === m || e.target.closest('[data-close]')) closeModal(m); });
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        if (confirmModal.classList.contains('open')) closeModal(confirmModal); else if (createModal.classList.contains('open')) closeModal(createModal);
    });

    function post(fd) {
        return fetch(window.location.href, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (res) { return res.text().then(function (t) { try { return JSON.parse(t); } catch (e) { throw new Error('Invalid server response'); } }); });
    }

    /* ---------- Add / Edit ---------- */
    var form = document.getElementById('createProgramForm'), formError = document.getElementById('formError'), submit = document.getElementById('createSubmit');
    function showFormError(msg) { formError.textContent = msg; formError.classList.toggle('show', !!msg); }
    var nameInput = document.getElementById('dpName'), nameHint = document.getElementById('dpNameHint'),
        countEl = document.getElementById('dpCount'), renameNote = document.getElementById('dpRenameNote'),
        nameHintText = nameHint.textContent, editing = null;

    /* Live checks: character count, duplicate on the chosen campus, and what a rename changes */
    function checkName() {
        var name = nameInput.value.trim(), lower = name.toLowerCase(), campus = form.elements.campus_id.value;
        countEl.textContent = nameInput.value.length + ' / 255';
        var dup = campus && lower && (EXISTING[campus] || []).some(function (r) { return r[1] === lower && String(r[0]) !== String(editing ? editing.id : ''); });
        nameHint.textContent = dup ? 'This campus already has a degree program with this name.' : nameHintText;
        nameHint.classList.toggle('is-warn', !!dup);
        nameInput.classList.toggle('is-warn', !!dup);
        var note = '';
        if (editing && editing.applicants > 0 && lower && lower !== editing.programName.toLowerCase()) {
            note = String(campus) === String(editing.campusId)
                ? 'The ' + editing.applicants + ' applicant' + (editing.applicants === 1 ? '' : 's') + ' who chose "' + editing.programName + '" will show the new name.'
                : 'Moving it to another campus keeps the ' + editing.applicants + ' applicant' + (editing.applicants === 1 ? '' : 's') + ' on the old name; change them on User Management if needed.';
        }
        renameNote.hidden = !note;
        renameNote.querySelector('span').textContent = note;
    }
    nameInput.addEventListener('input', checkName);
    form.elements.campus_id.addEventListener('change', checkName);

    function openForm(data) {
        form.reset(); showFormError('');
        editing = data;
        form.elements.id.value = data ? data.id : '';
        if (data) { form.elements.campus_id.value = data.campusId; form.elements.program_name.value = data.programName; }
        document.getElementById('createModalTitle').textContent = data ? 'Edit Degree Program' : 'Add Degree Program';
        document.getElementById('createModalIcon').className = 'fa-solid ' + (data ? 'fa-pen' : 'fa-graduation-cap');
        document.getElementById('createModalSub').textContent = data
            ? (data.applicants ? data.applicants + ' applicant' + (data.applicants === 1 ? '' : 's') + ' chose this program.' : 'No applicant has chosen this program yet.')
            : 'Applicants of the campus can choose it when they sign up and on My Profile.';
        submit.innerHTML = data ? '<i class="fa-solid fa-floppy-disk"></i> Save Changes' : '<i class="fa-solid fa-plus"></i> Add Degree Program';
        checkName();
        openModal(createModal);
        setTimeout(function () { form.elements[data ? 'program_name' : 'campus_id'].focus(); }, 60);
    }
    document.getElementById('openModalBtn').addEventListener('click', function () { openForm(null); });
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (!form.elements.campus_id.value) { showFormError('Choose a campus.'); form.elements.campus_id.focus(); return; }
        if (!form.elements.program_name.value.trim()) { showFormError('Enter the degree program name.'); form.elements.program_name.focus(); return; }
        if (nameInput.classList.contains('is-warn')) { showFormError('This campus already has a degree program with this name.'); nameInput.focus(); return; }
        showFormError(''); submit.disabled = true;
        post(new FormData(form))
            .then(function (r) { if (!r.success) throw new Error(r.message || 'Unable to save the degree program.'); reloadWith(r.message); })
            .catch(function (err) { showFormError(err.message); submit.disabled = false; });
    });

    /* ---------- Row buttons: edit, deactivate / reactivate ---------- */
    var pendingId = null;
    document.getElementById('tableBody').addEventListener('click', function (e) {
        var edit = e.target.closest('.edit-degree-btn');
        if (edit) {
            var tr = edit.closest('tr'), tog2 = tr ? tr.querySelector('.toggle-degree-btn') : null;
            openForm({ id: edit.dataset.id, campusId: edit.dataset.campusId, programName: edit.dataset.programName,
                       applicants: tog2 ? parseInt(tog2.dataset.applicants || '0', 10) : 0 });
            return;
        }
        var tog = e.target.closest('.toggle-degree-btn');
        if (!tog) return;
        var active = tog.dataset.active === '1', n = parseInt(tog.dataset.applicants || '0', 10);
        pendingId = tog.dataset.id;
        document.getElementById('dpc-title').textContent = active ? 'Deactivate Degree Program' : 'Reactivate Degree Program';
        document.getElementById('dpc-message').textContent = active
            ? 'Deactivate ' + tog.dataset.label + '? New applicants will no longer see it.' + (n ? ' The ' + n + ' applicant' + (n === 1 ? '' : 's') + ' who already chose it keep it.' : '')
            : 'Reactivate ' + tog.dataset.label + '? Applicants of that campus can choose it again.';
        document.getElementById('dpc-icon').innerHTML = active
            ? '<i class="fa fa-ban" style="color:#b91c1c;font-size:2.2rem;"></i>'
            : '<i class="fa fa-check-circle" style="color:#15803d;font-size:2.2rem;"></i>';
        var btn = document.getElementById('dpc-btn');
        btn.textContent = active ? 'Yes, Deactivate' : 'Yes, Reactivate';
        btn.className = 'btn-submit ' + (active ? 'is-danger' : 'is-success');
        btn.disabled = false;
        openModal(confirmModal);
    });
    document.getElementById('dpc-btn').addEventListener('click', function () {
        if (!pendingId) return;
        var btn = this; btn.disabled = true; btn.textContent = 'Processing...';
        var fd = new FormData(); fd.append('csrf_token', CSRF); fd.append('action', 'toggle'); fd.append('id', pendingId);
        post(fd)
            .then(function (r) { if (!r.success) throw new Error(r.message || 'Unable to update the status.'); reloadWith(r.message); })
            .catch(function (err) { closeModal(confirmModal); showToast('error', err.message); });
    });
})();
