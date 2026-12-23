/* Script for admin/users.php */
(function () {
    var searchInput = document.getElementById('searchInput');
    var roleFilter  = document.getElementById('roleFilter');

    var statusFilter = document.getElementById('statusFilter');
    var campusFilter = document.getElementById('campusFilter');
    var rows         = Array.prototype.slice.call(document.querySelectorAll('#tableBody tr[data-name]'));
    var noMatch      = document.getElementById('umNoMatch');
    var pageInfo     = document.getElementById('pageInfo');
    var pageButtons  = document.getElementById('pageButtons');
    var PAGE_SIZE    = window.USERS_DATA.PAGE_SIZE;
    var currentPage  = 1;

    /* Search and filters look through every user; then 10 per page */
    function filterTable() {
        var search = (searchInput.value || '').toLowerCase().trim();
        var role   = (roleFilter.value || '').toLowerCase();
        var status = statusFilter ? statusFilter.value : '';
        var campus = campusFilter ? campusFilter.value : '';
        var matches = rows.filter(function (row) {
            var userRole = row.dataset.role || '';
            var roleOk = !role || (role === 'inbound' ? row.dataset.inbound === '1'
                                                      : (userRole === role && (role !== 'applicant' || row.dataset.inbound !== '1')));
            return (!search || (row.dataset.name || '').includes(search)) && roleOk
                && (!status || row.dataset.status === status)
                && (!campus || row.dataset.campus === campus);
        });
        var totalPages = Math.max(1, Math.ceil(matches.length / PAGE_SIZE));
        if (currentPage > totalPages) currentPage = totalPages;
        var first = (currentPage - 1) * PAGE_SIZE;
        var onPage = matches.slice(first, first + PAGE_SIZE);
        rows.forEach(function (row) { row.style.display = onPage.indexOf(row) !== -1 ? '' : 'none'; });
        if (noMatch) noMatch.style.display = rows.length && !matches.length ? '' : 'none';
        if (pageInfo) pageInfo.textContent = 'Showing ' + onPage.length + ' of ' + matches.length + ' user' + (matches.length === 1 ? '' : 's');
        if (!pageButtons) return;
        pageButtons.innerHTML = '';
        function addButton(html, page, opts) {
            var el;
            if (opts.disabled) { el = document.createElement('button'); el.disabled = true; }
            else {
                el = document.createElement('a'); el.href = '#';
                el.addEventListener('click', function (e) { e.preventDefault(); currentPage = page; filterTable(); });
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
    function refilter() { currentPage = 1; filterTable(); }

    if (searchInput)  searchInput.addEventListener('input',  refilter);
    if (roleFilter)   roleFilter.addEventListener('change', refilter);
    if (statusFilter) statusFilter.addEventListener('change', refilter);
    if (campusFilter) campusFilter.addEventListener('change', refilter);
    filterTable();

    /* Quiet saved line fades away */
    var umSaved = document.getElementById('umSaved');
    if (umSaved) setTimeout(function () { umSaved.classList.add('is-gone'); setTimeout(function () { umSaved.remove(); }, 700); }, 5000);

    /* Generate a strong initial password (shown so it can be copied) */
    var genBtn = document.getElementById('genPassword');
    if (genBtn) genBtn.addEventListener('click', function () {
        var chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
        var arr = new Uint32Array(12), out = '';
        (window.crypto || window.msCrypto).getRandomValues(arr);
        for (var i = 0; i < arr.length; i++) out += chars[arr[i] % chars.length];
        var pw = document.getElementById('createPassword');
        pw.type = 'text';
        pw.value = out;
        pw.select();
    });

    /* ---------- Toast ---------- */
    var toast        = document.getElementById('toast');
    var toastMessage = document.getElementById('toastMessage');
    var toastTimer   = null;
    function showToast(message, isError) {
        toastMessage.textContent = message;
        toast.classList.toggle('toast--error',   !!isError);
        toast.classList.toggle('toast--success', !isError);
        toast.classList.add('toast--show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { toast.classList.remove('toast--show'); }, 3200);
    }

    /* ---------- Modal helpers ---------- */
    var lastFocused = null;

    function openModal(modal) {
        lastFocused = document.activeElement;
        modal.classList.add('open');
        document.body.style.overflow = 'hidden';
        var focusable = modal.querySelector('input:not([type="hidden"]), select, textarea, button');
        if (focusable) focusable.focus();
    }

    function closeModal(modal) {
        modal.classList.remove('open');
        document.body.style.overflow = '';
        if (lastFocused && typeof lastFocused.focus === 'function') lastFocused.focus();
    }

    function trapFocus(modal, event) {
        if (event.key !== 'Tab') return;
        var focusables = modal.querySelectorAll(
            'a[href], button:not([disabled]), input:not([type="hidden"]), select, textarea, [tabindex]:not([tabindex="-1"])'
        );
        if (!focusables.length) return;
        var first = focusables[0];
        var last  = focusables[focusables.length - 1];
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
        else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    }

    /* ---------- Bind modals ---------- */
    var createModal = document.getElementById('createModal');
    var editModal   = document.getElementById('editModal');
    var deleteModal = document.getElementById('deleteModal');

    function bindModal(modal, openBtnId, closeBtnId, cancelBtnId) {
        var openBtn   = openBtnId   ? document.getElementById(openBtnId)   : null;
        var closeBtn  = closeBtnId  ? document.getElementById(closeBtnId)  : null;
        var cancelBtn = cancelBtnId ? document.getElementById(cancelBtnId) : null;

        if (openBtn)   openBtn.addEventListener('click',  function () { openModal(modal); });
        if (closeBtn)  closeBtn.addEventListener('click', function () { closeModal(modal); });
        if (cancelBtn) cancelBtn.addEventListener('click',function () { closeModal(modal); });

        modal.addEventListener('click', function (e) {
            if (e.target === modal) closeModal(modal);
        });
        modal.addEventListener('keydown', function (e) { trapFocus(modal, e); });
    }

    bindModal(createModal, 'openModalBtn', 'closeCreateModalBtn', 'cancelCreateModalBtn');
    bindModal(editModal,   null,           'closeEditModalBtn',   'cancelEditModalBtn');
    bindModal(deleteModal, null,           'closeDeleteModalBtn', 'cancelDeleteBtn');

    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        [createModal, editModal, deleteModal].forEach(function (m) {
            if (m && m.classList.contains('open')) closeModal(m);
        });
    });

    /* ---------- Reopen after failed POST ---------- */
    if (window.USERS_DATA.reopenCreateModal) openModal(createModal);
    if (window.USERS_DATA.reopenEditModal) openModal(editModal);

    /* ---------- Email preview ---------- */
    function generateEmailPreview() {
        var fEl = document.querySelector('#createUserForm [name="first_name"]');
        var lEl = document.querySelector('#createUserForm [name="last_name"]');
        var rEl = document.getElementById('roleSelect');
        var preview = document.getElementById('emailPreview');
        if (!fEl || !lEl || !rEl || !preview) return;

        var f = fEl.value.trim();
        var l = lEl.value.trim();
        var r = rEl.value;
        if (!f || !l || !r) { preview.value = ''; return; }

        var prefix = {
            'super admin': 'SA', 'admin': 'AD', 'applicant': 'AP',
            'campus coordinator': 'CC', 'ovplia staff': 'OS',
            'approving official': 'AO', 'bor secretary': 'BS'
        }[r] || 'US';
        preview.value = prefix + f[0].toLowerCase() + l.toLowerCase().replace(/[^a-z]/g, '') + '@psuxizn.com';
    }

    /* ---------- Degree filter helper ---------- */
    function filterDegrees(campusSelect, programSelect) {
        if (!campusSelect || !programSelect) return;
        var selectedValue = programSelect.value;
        var selectedHidden = false;
        Array.from(programSelect.options).forEach(function (option) {
            if (!option.value) return;
            var match = !!campusSelect.value && option.dataset.campus === campusSelect.value;
            option.hidden   = !match;
            option.disabled = !match;
            if (!match && option.value === selectedValue) selectedHidden = true;
        });
        if (selectedHidden) programSelect.value = '';
    }

    /* ---------- Create modal: program/campus visibility ---------- */
    function toggleProgram() {
        var roleEl = document.getElementById('roleSelect');
        var field  = document.getElementById('programField');
        var select = document.getElementById('programSelect');
        var campusField      = document.getElementById('campusField');
        var campusSelect     = document.getElementById('campusSelect');
        var accountTypeField = document.getElementById('accountTypeField');
        var accountTypeSelect= document.getElementById('accountTypeSelect');
        if (!roleEl || !field || !select) return;

        var applicant   = roleEl.value === 'applicant';
        var needsCampus = applicant || roleEl.value === 'campus coordinator';

        field.style.display           = applicant ? 'flex' : 'none';
        campusField.style.display     = needsCampus ? 'flex' : 'none';
        accountTypeField.style.display= applicant ? 'flex' : 'none';

        if (applicant) {
            select.setAttribute('required', 'required');
            accountTypeSelect.setAttribute('required', 'required');
        } else {
            select.removeAttribute('required');
            accountTypeSelect.removeAttribute('required');
        }

        if (needsCampus) {
            campusSelect.setAttribute('required', 'required');
        } else {
            campusSelect.removeAttribute('required');
            if (campusSelect) campusSelect.value = '';
        }

        var idField = document.getElementById('idNumberField');
        var idInput = document.getElementById('idNumberInput');
        if (idField && idInput) {
            idField.style.display = applicant ? 'flex' : 'none';
            if (applicant) idInput.setAttribute('required', 'required'); else idInput.removeAttribute('required');
        }
        updateIdLabel('accountTypeSelect', 'idNumberLabel');

        filterDegrees(campusSelect, select);
    }

    /* Student Number for students, Employee Number for faculty / non-teaching */
    function updateIdLabel(typeId, labelId) {
        var type = document.getElementById(typeId), label = document.getElementById(labelId);
        if (type && label) label.textContent = type.value === 'student' || type.value === '' ? 'Student Number' : 'Employee Number';
    }
    var accountTypeEl = document.getElementById('accountTypeSelect');
    if (accountTypeEl) accountTypeEl.addEventListener('change', function () { updateIdLabel('accountTypeSelect', 'idNumberLabel'); });
    var editTypeEl = document.getElementById('editAccountTypeSelect');
    if (editTypeEl) editTypeEl.addEventListener('change', function () { updateIdLabel('editAccountTypeSelect', 'editIdNumberLabel'); });

    /* ---------- Edit modal: applicant fields visibility ---------- */
    function toggleEditApplicantFields() {
        var role = document.querySelector('#editUserForm [name="edit_role"]');
        if (!role) return;
        var inbound     = document.getElementById('editUserForm').dataset.inbound === '1';
        var applicant   = role.value === 'applicant' && !inbound;   // inbound: no campus / program / type / ID
        var needsCampus = applicant || role.value === 'campus coordinator';

        var idField = document.getElementById('editIdNumberField');
        if (idField) idField.style.display = applicant ? 'flex' : 'none';
        document.getElementById('editProgramField').style.display     = applicant ? 'flex' : 'none';
        document.getElementById('editAccountTypeField').style.display = applicant ? 'flex' : 'none';
        document.getElementById('editCampusField').style.display      = needsCampus ? 'flex' : 'none';

        var campus  = document.getElementById('editCampusSelect');
        var program = document.getElementById('editProgramSelect');

        if (applicant) {
            document.getElementById('editAccountTypeSelect').setAttribute('required', 'required');
            program.setAttribute('required', 'required');
            campus.setAttribute('required', 'required');
        } else {
            document.getElementById('editAccountTypeSelect').removeAttribute('required');
            program.removeAttribute('required');
            campus.removeAttribute('required');
        }

        filterDegrees(campus, program);
    }

    /* ---------- Wire events ---------- */
    var createFirstName = document.querySelector('#createUserForm [name="first_name"]');
    var createLastName  = document.querySelector('#createUserForm [name="last_name"]');
    var roleSelectEl    = document.getElementById('roleSelect');

    if (createFirstName) createFirstName.addEventListener('input', generateEmailPreview);
    if (createLastName)  createLastName.addEventListener('input',  generateEmailPreview);
    if (roleSelectEl)    roleSelectEl.addEventListener('change',   function () {
        generateEmailPreview();
        toggleProgram();
    });

    var campusSelectEl = document.getElementById('campusSelect');
    if (campusSelectEl) campusSelectEl.addEventListener('change', function () {
        filterDegrees(campusSelectEl, document.getElementById('programSelect'));
    });

    var editRoleSelect = document.querySelector('#editUserForm [name="edit_role"]');
    if (editRoleSelect) editRoleSelect.addEventListener('change', toggleEditApplicantFields);

    var editCampusSelect = document.getElementById('editCampusSelect');
    if (editCampusSelect) editCampusSelect.addEventListener('change', function () {
        filterDegrees(editCampusSelect, document.getElementById('editProgramSelect'));
    });

    /* Contact number: digits only, at most 11, with a live counter.
       A pasted +63 / 63 number is turned into 09... */
    document.querySelectorAll('.contact-field').forEach(function (input) {
        var counter = document.querySelector('.contact-count[data-for="' + input.id + '"]');
        function update() {
            var digits = input.value.replace(/\D/g, '');
            if (digits.length === 12 && digits.indexOf('63') === 0) digits = '0' + digits.slice(2);
            digits = digits.slice(0, 11);
            if (digits !== input.value) input.value = digits;
            if (counter) {
                counter.textContent = digits.length + '/11';
                counter.classList.toggle('is-done', digits.length === 11);
            }
        }
        input.addEventListener('input', update);
        update();
    });

    generateEmailPreview();
    toggleProgram();
    toggleEditApplicantFields();

    /* ---------- Delete confirmation ---------- */
    var deleteTargetForm = null;
    var deleteTargetName = document.getElementById('deleteTargetName');

    document.querySelectorAll('.delete-user-form').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            deleteTargetForm = form;
            var btn = form.querySelector('button[type="submit"]');
            deleteTargetName.textContent = (btn ? (btn.dataset.name || 'this account') : 'this account')
                + (btn && btn.dataset.inbound === '1' ? ' (inbound portal account; their inbound record is kept)' : '');
            openModal(deleteModal);
        });
    });

    document.getElementById('confirmDeleteBtn').addEventListener('click', function () {
        if (deleteTargetForm) deleteTargetForm.submit();
    });
})();
