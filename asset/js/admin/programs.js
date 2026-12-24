/* Script for admin/programs.php */
document.addEventListener('DOMContentLoaded', function () {
    const allPartners = window.PROGRAMS_DATA.allPartners;
    const csrfToken   = window.PROGRAMS_DATA.csrfToken;

    /* 1. SEARCH (server-side, debounced) */
    const searchInput = document.getElementById('searchInput');
    let searchTimer = null;
    function runSearch() {
        const url = new URL(window.location.href);
        const q = searchInput.value.trim();
        if (q) url.searchParams.set('q', q); else url.searchParams.delete('q');
        url.searchParams.delete('p');
        window.location.href = url.toString();
    }
    searchInput.addEventListener('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(runSearch, 500);
    });
    searchInput.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); clearTimeout(searchTimer); runSearch(); }
    });
    if (searchInput.value) {
        searchInput.focus();
        searchInput.setSelectionRange(searchInput.value.length, searchInput.value.length);
    }

    /* 2. MODAL HELPERS */
    function openModal(id) {
        document.getElementById(id).classList.add('open');
        document.body.style.overflow = 'hidden';
    }
    function closeModal(id) {
        document.getElementById(id).classList.remove('open');
        document.body.style.overflow = '';
    }
    document.querySelectorAll('[data-close]').forEach(btn => {
        btn.addEventListener('click', function () { closeModal(this.dataset.close); });
    });
    document.querySelectorAll('.modal-overlay').forEach(overlay => {
        overlay.addEventListener('click', function (e) {
            if (e.target === this) closeModal(this.id);
        });
    });
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape') document.querySelectorAll('.modal-overlay.open').forEach(m => closeModal(m.id));
    });

    /* 3. PARTNER DROPDOWN (filtered by country) */
    function populatePartners(countryId, selectId, selectedPartnerId = null) {
        const select = document.getElementById(selectId);
        if (!countryId) {
            select.innerHTML = '<option value="">Select Country First</option>';
            fillNature(selectId.startsWith('edit') ? 'edit' : 'add');
            return;
        }
        const cid = String(countryId).trim();
        const filtered = allPartners.filter(p => String(p.country_id).trim() === cid &&
            (String(p.status || '').toLowerCase() === 'active' ||
             (selectedPartnerId && String(p.id) === String(selectedPartnerId))));
        if (filtered.length === 0) {
            select.innerHTML = '<option value="">No partners in this country</option>';
            fillNature(selectId.startsWith('edit') ? 'edit' : 'add');
            return;
        }
        select.innerHTML = '<option value="">Select Partner</option>';
        filtered.forEach(p => {
            const opt = document.createElement('option');
            opt.value = p.id;
            opt.textContent = p.institution_name;
            if (selectedPartnerId && String(p.id) === String(selectedPartnerId)) opt.selected = true;
            select.appendChild(opt);
        });
        fillNature(selectId.startsWith('edit') ? 'edit' : 'add');
    }

    /* Nature of partnership comes from the chosen partner's MOA */
    function fillNature(prefix) {
        const sel   = document.getElementById(prefix + '_program_partner');
        const input = document.getElementById(prefix + '_nature_of_partnership');
        const hint  = document.getElementById(prefix + '_nature_hint');
        if (!sel || !input) return;
        const partner = allPartners.find(p => String(p.id) === String(sel.value));
        if (!partner) {
            input.value = '';
            input.readOnly = true;
            input.placeholder = 'Select a partner institution first';
            if (hint) hint.textContent = "Filled in automatically from the partner institution's MOA / MOU.";
            return;
        }
        if (partner.nature) {
            input.value = partner.nature;
            input.readOnly = true;
            if (hint) hint.textContent = "From " + partner.institution_name + "'s MOA / MOU. To change it, edit the partner on the Partners page.";
        } else {
            /* partner has no nature of partnership saved yet: let the admin type it */
            input.readOnly = false;
            input.placeholder = 'Not set on the partner yet. Type it, or tick it on the Partners page';
            if (hint) hint.textContent = partner.institution_name + " has no nature of partnership saved yet. Upload its MOA on the Partners page to fill it in automatically.";
        }
    }
    document.getElementById('add_program_partner').addEventListener('change', () => fillNature('add'));
    document.getElementById('edit_program_partner').addEventListener('change', () => fillNature('edit'));

    function parseList(value, fallback) {
        try {
            const parsed = JSON.parse(value || '[]');
            if (Array.isArray(parsed)) return parsed;
        } catch (error) { /* legacy comma-separated value */ }
        return fallback ? String(fallback).split(',').map(s => s.trim()).filter(Boolean) : [];
    }

    function syncDegreeOptions(campusSelect, degreeSelect, selectedIds = []) {
        const selectedCampuses = new Set(Array.from(campusSelect.selectedOptions, o => o.value));
        Array.from(degreeSelect.options).forEach(option => {
            const visible = selectedCampuses.has(option.dataset.campus);
            option.hidden = !visible;
            option.disabled = !visible;
            if (!visible) option.selected = false;
        });
        selectedIds.forEach(id => {
            const option = Array.from(degreeSelect.options).find(o => o.value === String(id));
            if (option && !option.hidden) option.selected = true;
        });
    }

    function selectValues(select, values) {
        const chosen = new Set(values.map(String));
        Array.from(select.options).forEach(o => { o.selected = chosen.has(o.value); });
    }

    function toggleOtherType(selectId, groupId) {
        const select = document.getElementById(selectId);
        const group = document.getElementById(groupId);
        if (!select || !group) return;
        const hasOthers = Array.from(select.selectedOptions).some(o => o.value === 'Others');
        group.classList.toggle('is-hidden', !hasOthers);
    }

    const addCampuses  = document.getElementById('add_eligible_campuses');
    const addDegrees   = document.getElementById('add_eligible_degree_programs');
    const editCampuses = document.getElementById('edit_eligible_campuses');
    const editDegrees  = document.getElementById('edit_eligible_degree_programs');
    addCampuses.addEventListener('change',  () => syncDegreeOptions(addCampuses, addDegrees));
    editCampuses.addEventListener('change', () => syncDegreeOptions(editCampuses, editDegrees));

    const addTypes = document.getElementById('add_program_types');
    const editTypes = document.getElementById('edit_program_types');
    addTypes.addEventListener('change', () => toggleOtherType('add_program_types', 'add_other_type_group'));
    editTypes.addEventListener('change', () => toggleOtherType('edit_program_types', 'edit_other_type_group'));

    /* 4. ADD PROGRAM */
    document.getElementById('btnAddProgram').addEventListener('click', function () {
        document.getElementById('addProgramForm').reset();
        document.getElementById('add_program_partner').innerHTML = '<option value="">Select Country First</option>';
        fillNature('add');
        syncDegreeOptions(addCampuses, addDegrees);
        toggleOtherType('add_program_types', 'add_other_type_group');
        openModal('addProgramModal');
    });
    document.getElementById('add_program_country').addEventListener('change', function () {
        populatePartners(this.value, 'add_program_partner');
    });
    document.getElementById('addProgramForm').addEventListener('submit', function (e) {
        e.preventDefault();
        if (!validateSlots(this) || !validateDates(this)) return;
        submitForm(this, 'addProgramModal');
    });

    /* Arrived from "Save & Add Program" on the Partners page */
    const prefill = window.PROGRAMS_DATA.prefill;
    if (prefill) {
        document.getElementById('addProgramForm').reset();
        syncDegreeOptions(addCampuses, addDegrees);
        toggleOtherType('add_program_types', 'add_other_type_group');
        document.getElementById('add_program_country').value = prefill.country_id;
        populatePartners(prefill.country_id, 'add_program_partner', prefill.partner_id);
        openModal('addProgramModal');
        const clean = new URL(window.location.href);
        clean.searchParams.delete('partner_id');
        history.replaceState(null, '', clean.toString());
    }

    /* 5. EDIT / DUPLICATE / DELETE */
    /* the window with the rest of the program */
    const win = document.getElementById('programWin');
    let openRow = null;
    function closeWin(focusBack) {
        if (!win.classList.contains('open')) return;
        win.classList.remove('open');
        document.body.style.overflow = '';
        if (focusBack && openRow) openRow.querySelector('.open-btn').focus();
    }
    function openWin(row) {
        openRow = row;
        document.getElementById('pw-name').textContent = row.querySelector('td b').textContent;
        document.getElementById('pw-in').replaceChildren(row.querySelector('template').content.cloneNode(true));
        document.getElementById('pw-in').scrollTop = 0;
        document.getElementById('pw-delete').dataset.id = row.dataset.id;
        document.getElementById('pw-copy').dataset.id = row.dataset.id;
        win.classList.add('open');
        document.body.style.overflow = 'hidden';
        win.querySelector('.u-x').focus();
    }
    win.addEventListener('click', e => { if (e.target === win || e.target.closest('[data-win-close]')) closeWin(true); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') closeWin(true); });
    win.addEventListener('keydown', e => {          // the Tab key stays inside the window
        if (e.key !== 'Tab') return;
        const items = win.querySelectorAll('button');
        const first = items[0], last = items[items.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    });
    document.getElementById('pw-edit').addEventListener('click', () => { closeWin(false); openRow.querySelector('.edit-btn').click(); });

    document.querySelector('.progs').addEventListener('click', function (e) {
        const openBtn = e.target.closest('.open-btn');
        if (openBtn) { openWin(openBtn.closest('tr')); return; }
        const editBtn      = e.target.closest('.edit-btn');
        const deleteBtn    = e.target.closest('.delete-btn');
        const duplicateBtn = e.target.closest('.duplicate-btn');

        if (editBtn) {
            const data = JSON.parse(editBtn.dataset.program);

            document.getElementById('edit_id').value = data.id;
            document.getElementById('edit_program_name').value = data.program_name || '';

            const typeSelect = document.getElementById('edit_program_types');
            const types = parseList(data.program_types, data.program_type || '');
            const knownTypes = new Set(Array.from(typeSelect.options, o => o.value));
            const customType = types.find(t => !knownTypes.has(t)) || '';
            const selectedTypes = types.filter(t => knownTypes.has(t));
            if (customType) selectedTypes.push('Others');
            selectValues(typeSelect, selectedTypes);
            document.getElementById('edit_other_program_type').value = customType;
            toggleOtherType('edit_program_types', 'edit_other_type_group');

            const participantValues = new Set(parseList(
                data.eligible_participant_types,
                data.eligible_account_type === 'Both' ? 'student,faculty' : String(data.eligible_account_type || 'student').toLowerCase()
            ));
            document.querySelectorAll('#edit_participant_types input[name="eligible_participant_types[]"]').forEach(input => {
                input.checked = participantValues.has(input.value);
            });

            selectValues(editCampuses, parseList(data.eligible_campuses, ''));
            syncDegreeOptions(editCampuses, editDegrees, parseList(data.eligible_degree_programs, ''));

            document.getElementById('edit_status').value = data.status;
            document.getElementById('edit_mobility_direction').value = data.mobility_direction || 'outbound';
            /* older programs saved with 0 slots: leave it blank so the admin must enter at least 1 */
            const savedSlots = parseInt(data.slots ?? 0, 10);
            document.getElementById('edit_slots').value = savedSlots > 0 ? savedSlots : '';
            document.getElementById('edit_start').value = data.start_date || '';
            document.getElementById('edit_end').value = data.end_date || '';
            const appLocked = parseInt(data.application_count ?? 0, 10) > 0;
            ['start', 'end'].forEach(k => {
                const el = document.getElementById('edit_application_' + k + '_date');
                el.value = data['application_' + k + '_date'] || '';
                el.disabled = appLocked;
                el.required = !appLocked;
            });
            document.getElementById('edit_app_hint').textContent = appLocked
                ? 'Application dates are locked because applications have already been received. Program dates stay editable.'
                : 'No applications yet, so the application window can still be changed. It locks once the first application is received.';
            document.getElementById('edit_nature_of_partnership').value = data.nature_of_partnership || '';
            document.getElementById('edit_description').value = data.description || '';

            document.getElementById('edit_program_country').value = data.country_id;
            populatePartners(data.country_id, 'edit_program_partner', data.partner_id);
            const natureIn = document.getElementById('edit_nature_of_partnership');
            if (!natureIn.readOnly && !natureIn.value) natureIn.value = data.nature_of_partnership || '';

            openModal('editProgramModal');
        }

        if (duplicateBtn) {
            if (!confirm('Create a new batch from this program? Its dates will be reset to today; set the real dates afterwards.')) return;

            const formData = new FormData();
            formData.append('action', 'duplicate');
            formData.append('id', duplicateBtn.dataset.id);
            formData.append('csrf_token', csrfToken);

            fetch(window.location.href, { method: 'POST', body: formData })
                .then(res => res.json())
                .then(data => {
                    showToast(data.success ? 'success' : 'error', data.message);
                    if (data.success) { closeWin(false); setTimeout(() => location.reload(), 900); }
                })
                .catch(() => showToast('error', 'Server error.'));
        }

        if (deleteBtn) {
            if (!confirm('Delete this program? This cannot be undone.')) return;

            const formData = new FormData();
            formData.append('action', 'delete');
            formData.append('id', deleteBtn.dataset.id);
            formData.append('csrf_token', csrfToken);

            fetch(window.location.href, { method: 'POST', body: formData })
                .then(res => res.json())
                .then(data => {
                    showToast(data.success ? 'success' : 'error', data.message);
                    if (data.success) { closeWin(false); setTimeout(() => location.reload(), 900); }
                })
                .catch(() => showToast('error', 'Server error.'));
        }
    });

    document.getElementById('edit_program_country').addEventListener('change', function () {
        populatePartners(this.value, 'edit_program_partner');
    });
    document.getElementById('editProgramForm').addEventListener('submit', function (e) {
        e.preventDefault();
        if (!validateSlots(this) || !validateDates(this)) return;
        submitForm(this, 'editProgramModal');
    });

    /* 6. VALIDATION + SUBMIT */
    function validateSlots(form) {
        const el = form.querySelector('[name="slots"]');
        const v = el ? el.value.trim() : '';
        if (!/^\d+$/.test(v) || parseInt(v, 10) < 1) {
            showToast('error', 'Enter the number of slots. It must be at least 1.');
            if (el) el.focus();
            return false;
        }
        return true;
    }

    function validateDates(form) {
        const start = form.querySelector('[name="start_date"]').value;
        const end   = form.querySelector('[name="end_date"]').value;
        if (start && end && end < start) {
            showToast('error', 'Program end date cannot be before the start date.');
            return false;
        }
        const aStart = form.querySelector('[name="application_start_date"]');
        const aEnd   = form.querySelector('[name="application_end_date"]');
        if (aStart && aEnd && aStart.value && aEnd.value && aEnd.value < aStart.value) {
            showToast('error', 'Application close date cannot be before the open date.');
            return false;
        }
        return true;
    }

    function submitForm(form, modalId) {
        const btn = form.querySelector('[type="submit"]');
        const original = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Saving...';

        fetch(window.location.href, { method: 'POST', body: new FormData(form) })
            .then(async res => {
                const text = await res.text();
                try { return JSON.parse(text); }
                catch (err) {
                    console.error('Non-JSON response from server:', text);
                    throw new Error('Invalid JSON response');
                }
            })
            .then(data => {
                showToast(data.success ? 'success' : 'error', data.message);
                if (data.warning) {
                    setTimeout(() => showToast('error', data.warning), 500);
                }
                if (data.success) {
                    closeModal(modalId);
                    setTimeout(() => location.reload(), 900);
                }
            })
            .catch(err => {
                console.error('Error saving:', err);
                showToast('error', 'Server error. Open the browser console to see the response.');
            })
            .finally(() => {
                btn.disabled = false;
                btn.innerHTML = original;
            });
    }

    /* 7. TOAST */
    function showToast(type, message) {
        const existing = document.querySelector('.toast');
        if (existing) existing.remove();

        const toast = document.createElement('div');
        toast.className = 'toast toast--' + type;
        toast.setAttribute('role', 'status');
        toast.innerHTML = '<i class="fa fa-' + (type === 'success' ? 'check-circle' : 'exclamation-circle') + '"></i><span></span>';
        toast.querySelector('span').textContent = message;

        document.body.appendChild(toast);
        requestAnimationFrame(() => toast.classList.add('toast--show'));
        setTimeout(() => {
            toast.classList.remove('toast--show');
            setTimeout(() => toast.remove(), 300);
        }, 3500);
    }
});
