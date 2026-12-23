/* Script for admin/program_requirements.php */
(function () {
    /* ---------- Filters and paging (all in the browser) ---------- */
    var PAGE_COPY      = window.PROGRAM_REQUIREMENTS_DATA.PAGE_COPY;
    var LOCKED         = window.PROGRAM_REQUIREMENTS_DATA.LOCKED;
    var PAGE_SIZE      = window.PROGRAM_REQUIREMENTS_DATA.PAGE_SIZE;

    var searchInput    = document.getElementById('searchInput');
    var typeFilter     = document.getElementById('typeFilter');
    var requiredFilter = document.getElementById('requiredFilter');
    var categoryFilter = document.getElementById('programCategoryFilter');
    var rows           = Array.prototype.slice.call(document.querySelectorAll('#tableBody tr[data-name]'));
    var emptyRow       = document.getElementById('emptyRow');
    var pageInfo       = document.getElementById('pageInfo');
    var pageButtons    = document.getElementById('pageButtons');

    var currentPage = 1;

    function render() {
        var search   = searchInput.value.toLowerCase();
        var type     = typeFilter.value.toLowerCase();
        var required = requiredFilter.value.toLowerCase();
        var progCat  = categoryFilter ? categoryFilter.value : '';

        var matches = rows.filter(function (row) {
            return (!search   || (row.dataset.name || '').includes(search)) &&
                   (!progCat  || row.dataset.programCategory === progCat) &&
                   (!type     || row.dataset.type === type) &&
                   (!required || row.dataset.required === required);
        });

        var totalPages = Math.max(1, Math.ceil(matches.length / PAGE_SIZE));
        if (currentPage > totalPages) currentPage = totalPages;
        var first = (currentPage - 1) * PAGE_SIZE;
        var visible = matches.slice(first, first + PAGE_SIZE);

        rows.forEach(function (row) { row.style.display = visible.indexOf(row) !== -1 ? '' : 'none'; });

        /* Empty state */
        if (matches.length === 0) {
            var title = document.getElementById('emptyTitle');
            var text  = document.getElementById('emptyText');
            if (LOCKED) {
                title.textContent = 'Travel requirements need their database table';
                text.innerHTML = 'Run <code>database/migrations/migration_create_travel_requirements.sql</code>, then reload this page.';
            } else if (rows.length > 0) {
                title.textContent = 'No matches';
                text.textContent = 'Try a different search or filter.';
            } else {
                title.textContent = PAGE_COPY.empty;
                text.textContent = 'Click "Assign Requirement" to attach documents to a program.';
            }
            emptyRow.style.display = '';
        } else {
            emptyRow.style.display = 'none';
        }

        /* Pagination */
        pageInfo.textContent = 'Showing ' + visible.length + ' of ' + matches.length +
            ' requirement' + (matches.length === 1 ? '' : 's');
        pageButtons.innerHTML = '';
        function addButton(label, page, opts) {
            var b = document.createElement('button');
            b.type = 'button';
            b.innerHTML = label;
            if (opts.arrow) b.className = 'page-arrow';
            if (opts.active) b.className = (b.className + ' active').trim();
            if (opts.aria) b.setAttribute('aria-label', opts.aria);
            if (opts.disabled) b.disabled = true;
            else b.addEventListener('click', function () { currentPage = page; render(); });
            pageButtons.appendChild(b);
        }
        addButton('<i class="fa fa-angle-left"></i>', currentPage - 1, { arrow: true, aria: 'Previous page', disabled: currentPage <= 1 });
        for (var i = 1; i <= totalPages; i++) addButton(String(i), i, { active: i === currentPage });
        addButton('<i class="fa fa-angle-right"></i>', currentPage + 1, { arrow: true, aria: 'Next page', disabled: currentPage >= totalPages });
    }

    function refilter() { currentPage = 1; render(); }
    if (searchInput)    searchInput.addEventListener('input',  refilter);
    if (typeFilter)     typeFilter.addEventListener('change', refilter);
    if (requiredFilter) requiredFilter.addEventListener('change', refilter);
    if (categoryFilter) categoryFilter.addEventListener('change', refilter);

    /* ---------- Modal ---------- */
    var modal     = document.getElementById('prAssignModal');
    var openBtn   = document.getElementById('openModalBtn');
    var form      = document.getElementById('addForm');

    function openModal()  { modal.classList.add('open');    document.body.style.overflow = 'hidden'; }
    function closeModal() { modal.classList.remove('open'); document.body.style.overflow = ''; }

    /* Bound directly (no global onclick) so other dashboard scripts that define
       their own closeModal() can't take over these buttons. */
    modal.querySelectorAll('[data-pr-close]').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            closeModal();
        });
    });
    modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });

    if (openBtn) openBtn.addEventListener('click', function () {
        form.reset();
        titleAuto = true;
        if (programSearch) programSearch.value = '';
        filterPrograms();
        openModal();
    });

    /* ---------- Programs checklist: search, select all, count ---------- */
    var programSearch = document.getElementById('programSearch');
    var programAll    = document.getElementById('programAll');
    var programItems  = Array.prototype.slice.call(document.querySelectorAll('#programList .program-item'));
    var programCount  = document.getElementById('programCount');
    function shownPrograms() { return programItems.filter(function (i) { return !i.hidden; }); }
    function updateProgramCount() {
        var n = programItems.filter(function (i) { return i.querySelector('input').checked; }).length;
        if (programCount) programCount.textContent = n ? '(' + n + ' selected)' : '(none selected)';
        var shown = shownPrograms();
        if (programAll) {
            var c = shown.filter(function (i) { return i.querySelector('input').checked; }).length;
            programAll.checked = shown.length > 0 && c === shown.length;
            programAll.indeterminate = c > 0 && c < shown.length;
        }
    }
    function filterPrograms() {
        var q = programSearch ? programSearch.value.trim().toLowerCase() : '';
        programItems.forEach(function (i) { i.hidden = q !== '' && (i.dataset.search || '').indexOf(q) === -1; });
        updateProgramCount();
    }
    if (programSearch) programSearch.addEventListener('input', filterPrograms);
    if (programAll) programAll.addEventListener('change', function () {
        shownPrograms().forEach(function (i) { i.querySelector('input').checked = programAll.checked; });
        updateProgramCount();
    });
    programItems.forEach(function (i) { i.querySelector('input').addEventListener('change', updateProgramCount); });



    /* Title from the picked file: "Letter_of-Intent (final).pdf" -> "Letter of Intent (final)" */
    var tplInput   = document.getElementById('templateFileInput');
    var titleInput = document.getElementById('requirementTitleInput');
    var titleAuto  = true; // stays true until the admin types their own title
    if (titleInput) titleInput.addEventListener('input', function () { titleAuto = titleInput.value.trim() === ''; });
    if (tplInput) tplInput.addEventListener('change', function () {
        var f = tplInput.files && tplInput.files[0];
        if (!f) return;
        if (!/\.pdf$/i.test(f.name) || (f.type && f.type !== 'application/pdf')) {
            showToast('error', 'Only PDF files are allowed.'); tplInput.value = ''; return;
        }
        if (f.size > 10 * 1024 * 1024) {
            showToast('error', 'The file exceeds the 10 MB upload limit.'); tplInput.value = ''; return;
        }
        if (titleAuto || !titleInput.value.trim()) {
            titleInput.value = f.name.replace(/\.pdf$/i, '').replace(/[_-]+/g, ' ').replace(/\s+/g, ' ').trim();
            titleAuto = true;
        }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && modal.classList.contains('open')) closeModal();
    });

    /* ---------- Add Requirement ---------- */
    form.addEventListener('submit', function (e) {
        e.preventDefault();

        if (!form.querySelectorAll('input[name="program_ids[]"]:checked').length) {
            showToast('error', 'Please select at least one Program.');
            return;
        }
        /* Client-side validation for at least one checkbox */
        var checkedTypes = form.querySelectorAll('input[name="applicant_types[]"]:checked');
        if (checkedTypes.length === 0) {
            showToast('error', 'Please select at least one Applicant Type.');
            return;
        }

        var btn = form.querySelector('[type="submit"]');
        var original = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Saving...';

        fetch('', { method: 'POST', body: new FormData(form) })
            .then(async function (res) {
                var text = await res.text();
                try { return JSON.parse(text); }
                catch (e) { throw new Error('Invalid server response'); }
            })
            .then(function (data) {
                showToast(data.ok ? 'success' : 'error', data.message);
                if (data.ok) {
                    closeModal();
                    setTimeout(function () { location.reload(); }, 1200);
                }
            })
            .catch(function (err) {
                console.error(err);
                showToast('error', 'Server error. Please try again.');
            })
            .finally(function () {
                btn.disabled = false;
                btn.innerHTML = original;
            });
    });

    /* ---------- Template Upload ---------- */
    document.querySelectorAll('.requirement-file-form').forEach(function (form) {
        var input = form.querySelector('.requirement-file-input');
        if (input) input.addEventListener('change', function () {
            if (!input.files.length) return;
            var picked = input.files[0];
            if (!/\.pdf$/i.test(picked.name) || (picked.type && picked.type !== 'application/pdf')) {
                showToast('error', 'Only PDF files are allowed.');
                input.value = '';
                return;
            }
            if (picked.size > 10 * 1024 * 1024) {
                showToast('error', 'The file exceeds the 10 MB upload limit.');
                input.value = '';
                return;
            }
            if (form.requestSubmit) form.requestSubmit(); else form.dispatchEvent(new Event('submit', { cancelable: true }));
        });
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            var button = this.querySelector('.upload-trigger');
            var icon = button.querySelector('i');
            var originalIcon = icon.className;
            button.style.pointerEvents = 'none';
            icon.className = 'fa fa-spinner fa-spin';

            fetch('', { method: 'POST', body: new FormData(this) })
                .then(async function (response) {
                    var text = await response.text();
                    try { return JSON.parse(text); }
                    catch (e) { throw new Error('Invalid server response'); }
                })
                .then(function (data) {
                    showToast(data.ok ? 'success' : 'error', data.message);
                    if (data.ok) setTimeout(function () { location.reload(); }, 900);
                })
                .catch(function (error) {
                    console.error(error);
                    showToast('error', 'The file could not be uploaded. Please try again.');
                })
                .finally(function () {
                    button.style.pointerEvents = '';
                    icon.className = originalIcon;
                    if (input) input.value = '';
                });
        });
    });

    /* ---------- With application / after approval ---------- */
    document.querySelectorAll('.stage-toggle').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var fd = new FormData();
            fd.append('action', 'toggle_application_stage');
            fd.append('csrf_token', window.PROGRAM_REQUIREMENTS_DATA.csrfToken);
            fd.append('program_requirement_id', btn.dataset.id);
            fd.append('submit_with_application', btn.dataset.next);
            btn.disabled = true;
            fetch('', { method: 'POST', body: fd })
                .then(async function (res) {
                    var text = await res.text();
                    try { return JSON.parse(text); }
                    catch (e) { throw new Error('Invalid server response'); }
                })
                .then(function (data) {
                    showToast(data.ok ? 'success' : 'error', data.message);
                    if (data.ok) setTimeout(function () { location.reload(); }, 900);
                })
                .catch(function () { showToast('error', 'Server error. Please try again.'); })
                .finally(function () { btn.disabled = false; });
        });
    });

    /* ---------- Link a form from the Forms library ---------- */
    document.querySelectorAll('.form-link-select').forEach(function (sel) {
        sel.addEventListener('change', function () {
            var fd = new FormData();
            fd.append('action', 'set_form');
            fd.append('csrf_token', window.PROGRAM_REQUIREMENTS_DATA.csrfToken);
            fd.append('program_requirement_id', sel.dataset.id);
            fd.append('form_id', sel.value);
            sel.disabled = true;
            fetch('', { method: 'POST', body: fd })
                .then(async function (res) {
                    var text = await res.text();
                    try { return JSON.parse(text); }
                    catch (e) { throw new Error('Invalid server response'); }
                })
                .then(function (data) { showToast(data.ok ? 'success' : 'error', data.message); })
                .catch(function () { showToast('error', 'Server error. Please try again.'); })
                .finally(function () { sel.disabled = false; });
        });
    });

    /* ---------- Remove an assigned requirement ---------- */
    document.querySelectorAll('.remove-req-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (!confirm('Remove "' + btn.dataset.label + '"?\n\nApplicants will no longer be asked for it. Its template file is deleted too.')) return;
            var fd = new FormData();
            fd.append('action', 'remove');
            fd.append('csrf_token', window.PROGRAM_REQUIREMENTS_DATA.csrfToken);
            fd.append('program_requirement_id', btn.dataset.id);
            btn.disabled = true;
            fetch('', { method: 'POST', body: fd })
                .then(async function (res) {
                    var text = await res.text();
                    try { return JSON.parse(text); }
                    catch (e) { throw new Error('Invalid server response'); }
                })
                .then(function (data) {
                    showToast(data.ok ? 'success' : 'error', data.message);
                    if (data.ok) setTimeout(function () { location.reload(); }, 900);
                    else btn.disabled = false;
                })
                .catch(function () { showToast('error', 'Server error. Please try again.'); btn.disabled = false; });
        });
    });

    /* ---------- Toast ---------- */
    window.showToast = function (type, message) {
        var existing = document.querySelector('.toast');
        if (existing) existing.remove();

        var toast = document.createElement('div');
        toast.className = 'toast toast--' + type;
        toast.innerHTML = '<i class="fa fa-' + (type === 'success' ? 'check-circle' : 'exclamation-circle') + '"></i><span></span>';
        toast.querySelector('span').textContent = message;
        document.body.appendChild(toast);

        requestAnimationFrame(function () { toast.classList.add('toast--show'); });
        setTimeout(function () {
            toast.classList.remove('toast--show');
            setTimeout(function () { toast.remove(); }, 300);
        }, 3000);
    };

    render();
})();
