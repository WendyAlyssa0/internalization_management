/* Script for admin/forms.php */
window.FORMS_CSRF = window.FORMS_DATA.FORMS_CSRF;

function toggleFormFields(type) {
    const fileGroup = document.getElementById('formFileGroup');
    const schemaGroup = document.getElementById('formSchemaGroup');
    const fileInput = document.querySelector('#addForm [name="form_file"]');
    if (type === 'online') {
        fileGroup.style.display = 'none';
        schemaGroup.style.display = '';
        fileInput.required = false;
    } else {
        fileGroup.style.display = '';
        schemaGroup.style.display = 'none';
        fileInput.required = document.querySelector('#addForm [name="id"]').value === '';
    }
}

/* ── Modal helpers ── */
function openModal(id) {
    document.getElementById(id).classList.add('open');
    document.body.style.overflow = 'hidden';
}

function closeModal(id) {
    document.getElementById(id).classList.remove('open');
    document.body.style.overflow = '';
}

function closeModalOutside(e, id) {
    if (e.target.id === id) closeModal(id);
}

document.addEventListener('keydown', e => {
    if (e.key === 'Escape') closeModal('addModal');
});

function openAddModal() {
    const form = document.getElementById('addForm');
    form.reset();
    form.elements.id.value = '';
    form.elements.action.value = 'save';
    form.elements.form_file.required = true;
    form.elements.form_type.value = 'downloadable';
    form.elements.form_schema.value = '';
    toggleFormFields('downloadable');
    document.getElementById('formStatusGroup').style.display = 'none';
    document.getElementById('formAutoNote').style.display = '';
    document.getElementById('formModalTitle').textContent = 'Add Application Form';
    form.querySelector('[type="submit"]').innerHTML = '<i class="fa fa-floppy-disk"></i> Save Form';
    openModal('addModal');
}

document.getElementById('formsBody').addEventListener('click', function (event) {
    const button = event.target.closest('.edit-btn');
    if (!button) return;

    const formData = JSON.parse(button.dataset.form);
    const form = document.getElementById('addForm');
    form.reset();
    form.elements.id.value = formData.id;
    form.elements.action.value = 'save';
    form.elements.form_name.value = formData.form_name || '';
    form.elements.status.value = formData.status || 'active';
    form.elements.form_type.value = formData.form_type || 'downloadable';
    form.elements.form_schema.value = formData.form_schema || '';
    if (form.elements.post_program_item) form.elements.post_program_item.value = formData.post_program_item || '';
    toggleFormFields(formData.form_type || 'downloadable');
    /* Keep the current file when editing: a new file is only required if none is on file */
    form.elements.form_file.required = (formData.form_type || 'downloadable') === 'downloadable' && !formData.file_path;
    document.getElementById('formStatusGroup').style.display = '';
    document.getElementById('formAutoNote').style.display = 'none';
    document.getElementById('formModalTitle').textContent = 'Edit Application Form';
    form.querySelector('[type="submit"]').innerHTML = '<i class="fa fa-floppy-disk"></i> Update Form';
    openModal('addModal');
});

/* ── Save form (AJAX) ── */
document.getElementById('addForm').addEventListener('submit', function (e) {
    e.preventDefault();
    const form = this;
    const btn  = form.querySelector('[type="submit"]');
    const original = btn.innerHTML;
    btn.disabled  = true;
    btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Saving...';

    fetch('', { method: 'POST', body: new FormData(form) })
        .then(async res => {
            const text = await res.text();
            try { return JSON.parse(text); }
            catch { throw new Error('Server did not return JSON'); }
        })
        .then(data => {
            showToast(data.ok ? 'success' : 'error', data.message);
            if (data.ok) {
                closeModal('addModal');
                setTimeout(() => location.reload(), 1200);
            }
        })
        .catch(() => showToast('error', 'Something went wrong. Please try again.'))
        .finally(() => {
            btn.disabled  = false;
            btn.innerHTML = original;
        });
});

/* ── DELETE (AJAX) ── */
document.querySelectorAll('.delete-btn').forEach(btn => {
    btn.addEventListener('click', function () {
        if (!confirm('Delete this form? This action cannot be undone.')) return;

        const id  = this.dataset.id;
        const row = this.closest('tr');

        const formData = new FormData();
        formData.append('action', 'delete');
        formData.append('id', id);
        formData.append('csrf_token', window.FORMS_CSRF);

        fetch('', { method: 'POST', body: formData })
            .then(async res => {
                const text = await res.text();
                try { return JSON.parse(text); }
                catch { throw new Error('Server did not return JSON'); }
            })
            .then(data => {
                showToast(data.ok ? 'success' : 'error', data.message);
                if (data.ok) {
                    row.style.transition = 'opacity 0.3s ease';
                    row.style.opacity = '0';
                    setTimeout(() => row.remove(), 300);
                }
            })
            .catch(() => showToast('error', 'Something went wrong. Please try again.'));
    });
});

/* ── One-click Active / Hidden switch ── */
document.getElementById('formsBody').addEventListener('click', function (event) {
    const sw = event.target.closest('.fm-switch');
    if (!sw || sw.disabled) return;
    const turnOn = sw.getAttribute('aria-checked') !== 'true';
    const fd = new FormData();
    fd.append('action', 'toggle');
    fd.append('id', sw.dataset.id);
    fd.append('status', turnOn ? 'active' : 'inactive');
    fd.append('csrf_token', window.FORMS_CSRF);
    sw.disabled = true;
    fetch('', { method: 'POST', body: fd })
        .then(async res => { const t = await res.text(); try { return JSON.parse(t); } catch { throw new Error('bad'); } })
        .then(data => {
            if (data.ok) {
                const on = data.status === 'active';
                sw.classList.toggle('is-on', on);
                sw.setAttribute('aria-checked', on ? 'true' : 'false');
                sw.querySelector('.fm-label').textContent = on ? 'Active' : 'Hidden';
                const editBtn = sw.closest('tr').querySelector('.edit-btn');
                if (editBtn) { const d = JSON.parse(editBtn.dataset.form); d.status = data.status; editBtn.dataset.form = JSON.stringify(d); }
            }
            showToast(data.ok ? 'success' : 'error', data.message);
        })
        .catch(() => showToast('error', 'Something went wrong. Please try again.'))
        .finally(() => { sw.disabled = false; });
});

/* ── Toast ── */
function showToast(type, message) {
    const existing = document.querySelector('.toast');
    if (existing) existing.remove();

    const toast = document.createElement('div');
    toast.className = `toast toast--${type}`;
    toast.innerHTML = `
        <i class="fa fa-${type === 'success' ? 'check-circle' : 'exclamation-circle'}"></i>
        <span></span>
    `;
    toast.querySelector('span').textContent = message;

    document.body.appendChild(toast);
    requestAnimationFrame(() => toast.classList.add('toast--show'));

    setTimeout(() => {
        toast.classList.remove('toast--show');
        setTimeout(() => toast.remove(), 300);
    }, 3000);
}

/* Live search (current page only) */
document.getElementById('searchInput')?.addEventListener('input', function () {
    const q = this.value.toLowerCase();
    document.querySelectorAll('#formsBody tr[data-search]').forEach(row => {
        row.style.display = row.dataset.search.includes(q) ? '' : 'none';
    });
});
