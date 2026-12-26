/* Script for admin/admin_inbound_students.php */
(function () {
    var searchInput   = document.getElementById('searchInput');
    var typeFilter    = document.getElementById('typeFilter');
    var programFilter = document.getElementById('programFilter');
    var stayFilter    = document.getElementById('stayFilter');

    /* ---------- Filters + paging ($limit per page, same bar as User Management) ---------- */
    var PAGE_SIZE   = window.INBOUND_STUDENTS_DATA.PAGE_SIZE;
    var currentPage = 1;
    var rows        = Array.prototype.slice.call(document.querySelectorAll('#tableBody tr[data-name]'));
    var noMatchRow  = document.getElementById('noMatchRow');
    var pageInfo    = document.getElementById('pageInfo');
    var pageButtons = document.getElementById('pageButtons');

    /* Stay on the same page after the reload that follows a save or removal */
    try {
        var saved = parseInt(sessionStorage.getItem('inboundPage') || '1', 10);
        if (saved > 0) currentPage = saved;
    } catch (e) {}

    function render() {
        var search  = searchInput.value.toLowerCase().trim();
        var type    = typeFilter.value.toLowerCase();
        var program = programFilter.value.toLowerCase();
        var stay    = stayFilter ? stayFilter.value : '';

        var matches = rows.filter(function (row) {
            return (!search  || (row.dataset.name || '').includes(search)) &&
                   (!type    || row.dataset.type === type) &&
                   (!program || row.dataset.program === program) &&
                   (!stay    || row.dataset.stay === stay);
        });

        var totalPages = Math.max(1, Math.ceil(matches.length / PAGE_SIZE));
        if (currentPage > totalPages) currentPage = totalPages;
        var first   = (currentPage - 1) * PAGE_SIZE;
        var visible = matches.slice(first, first + PAGE_SIZE);

        rows.forEach(function (row) { row.style.display = visible.indexOf(row) !== -1 ? '' : 'none'; });
        if (noMatchRow) noMatchRow.style.display = (rows.length > 0 && matches.length === 0) ? '' : 'none';

        pageInfo.textContent = 'Showing ' + visible.length + ' of ' + matches.length +
            ' participant' + (matches.length === 1 ? '' : 's');

        pageButtons.innerHTML = '';
        function addButton(html, page, opts) {
            var el;
            if (opts.disabled) {
                el = document.createElement('button');
                el.disabled = true;
            } else {
                el = document.createElement('a');
                el.href = '#';
                el.addEventListener('click', function (e) {
                    e.preventDefault();
                    currentPage = page;
                    try { sessionStorage.setItem('inboundPage', String(page)); } catch (err) {}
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

    function refilter() {
        currentPage = 1;
        try { sessionStorage.setItem('inboundPage', '1'); } catch (e) {}
        render();
    }

    if (searchInput)   searchInput.addEventListener('input',  refilter);
    if (typeFilter)    typeFilter.addEventListener('change',  refilter);
    if (programFilter) programFilter.addEventListener('change', refilter);
    if (stayFilter)    stayFilter.addEventListener('change', refilter);

    /* Copy the new account's sign-in details */
    var copyBtn = document.getElementById('ibCopyBtn');
    if (copyBtn) copyBtn.addEventListener('click', function () {
        var text = 'PSU Internationalization portal\nEmail: ' + document.getElementById('ibCredEmail').textContent
                 + '\nTemporary password: ' + document.getElementById('ibCredPass').textContent
                 + '\nPlease change it after signing in, on the Settings page.';
        var done = function () { copyBtn.innerHTML = '<i class="fa-solid fa-check" aria-hidden="true"></i> Copied'; };
        if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(text).then(done, function () { window.prompt('Copy these details:', text); });
        else window.prompt('Copy these details:', text);
    });
    /* After saving: open the page that holds the saved row */
    var savedRow = document.getElementById('ibSavedRow');
    if (savedRow) {
        var idx = rows.indexOf(savedRow);
        if (idx >= 0) currentPage = Math.floor(idx / PAGE_SIZE) + 1;
    }
    render();

    /* Quiet "saved" line and row highlight fade away */
    var savedNote = document.getElementById('ibSaved');
    if (savedNote) setTimeout(function () { savedNote.classList.add('is-gone'); setTimeout(function () { savedNote.remove(); }, 700); }, 3500);
    if (savedRow) setTimeout(function () { savedRow.classList.add('is-faded'); }, 2500);

    /* Hide the sign-in details card once they are copied */
    var dismiss = document.getElementById('ibDismiss');
    if (dismiss) dismiss.addEventListener('click', async function () {
        if (await AdminWin.ask('Hide the sign-in details? The temporary password cannot be shown again.')) document.getElementById('ibAccountBox').remove();
    });

    var modal         = document.getElementById('participantModal');
    var openBtn       = document.getElementById('openModalBtn');
    var closeBtn      = document.getElementById('closeModalBtn');
    var cancelBtn     = document.getElementById('cancelModalBtn');
    var form          = document.getElementById('inboundParticipantForm');
    var submitBtn     = document.getElementById('inboundSubmitButton');
    var modalTitle    = document.getElementById('participantModalTitle');

    function openModal()  { modal.classList.add('open');    document.body.style.overflow = 'hidden'; }
    function closeModal() { modal.classList.remove('open'); document.body.style.overflow = ''; }

    var linkedEmail = '';
    var linkedNote  = document.getElementById('ibLinkedNote');

    function resetForm() {
        form.reset();
        form.elements.id.value = '';
        linkedEmail = '';
        if (linkedNote) linkedNote.hidden = true;
        submitBtn.disabled = false;
        if (form.elements.departure_date) form.elements.departure_date.min = '';
        submitBtn.innerHTML = '<i class="fa-solid fa-user-plus"></i> Save Participant';
        modalTitle.textContent = 'Add Inbound Participant';
    }

    if (openBtn)   openBtn.addEventListener('click', function () { resetForm(); openModal(); });
    if (closeBtn)  closeBtn.addEventListener('click', closeModal);
    if (cancelBtn) cancelBtn.addEventListener('click', closeModal);
    modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && modal.classList.contains('open')) closeModal();
    });

    function setField(name, value) {
        var el = form.elements[name];
        if (!el || el.type === 'file') return;
        value = value == null ? '' : String(value);
        if (el.type === 'date') value = value.slice(0, 10);           // "2026-05-01 00:00:00" -> "2026-05-01"
        if (el.tagName === 'SELECT' && value !== '') {
            var match = Array.prototype.find.call(el.options, function (o) { return o.value.toLowerCase() === value.toLowerCase(); });
            if (match) value = match.value;
            else el.add(new Option(value + (name === 'program_id' ? ' (inactive program)' : ''), value)); // keep what was saved
        }
        el.value = value;
    }

    /* Departure cannot be before arrival */
    if (form.elements.arrival_date && form.elements.departure_date) {
        form.elements.arrival_date.addEventListener('change', function () {
            form.elements.departure_date.min = form.elements.arrival_date.value;
        });
    }
    /* Warn before unlinking a portal account; one click only */
    form.addEventListener('submit', function (e) {
        var email = form.elements.email ? form.elements.email.value.trim().toLowerCase() : '';
        if (linkedEmail && email === '' && !form.dataset.unlink) {
            e.preventDefault();
            AdminWin.ask('Continue without an email? The participant loses the link to their portal account and cannot send post-program reports.', { danger: true, yes: 'Yes, continue', icon: 'fa-link-slash' }).then(function (yes) {
                if (!yes) return;
                form.dataset.unlink = '1';
                form.requestSubmit();
            });
            return;
        }
        setTimeout(function () { submitBtn.disabled = true; submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Saving…'; }, 0);
    });

    document.getElementById('tableBody').addEventListener('click', function (e) {
        var btn = e.target.closest('.edit-btn[data-participant]');
        if (!btn) return;
        var data;
        try { data = JSON.parse(btn.getAttribute('data-participant') || '{}'); }
        catch (err) { AdminWin.error('This participant record could not be opened.'); return; }
        window.editInboundParticipant(data);
    });

    window.editInboundParticipant = function (participant) {
        resetForm();
        Object.keys(participant || {}).forEach(function (key) {
            if (key !== 'id') setField(key, participant[key]);
        });
        form.elements.id.value = participant.id;
        linkedEmail = participant.user_id && participant.email ? String(participant.email).toLowerCase() : '';
        if (linkedNote) linkedNote.hidden = linkedEmail === '';
        if (form.elements.arrival_date && form.elements.departure_date) form.elements.departure_date.min = form.elements.arrival_date.value;
        submitBtn.innerHTML = '<i class="fa-solid fa-user-check"></i> Update Participant';
        modalTitle.textContent = 'Edit Inbound Participant';
        openModal();
    };
})();
