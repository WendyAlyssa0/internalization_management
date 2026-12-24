/* Script for admin/office_role.php */
(function () {
    const STAFF   = window.OFFICE_ROLE_DATA.STAFF;
    const MAX     = window.OFFICE_ROLE_DATA.MAX;
    const MAX_STAFF = window.OFFICE_ROLE_DATA.MAX_STAFF;
    const PHOTO_MAX = window.OFFICE_ROLE_DATA.PHOTO_MAX;
    const STARTS_DIRTY = window.OFFICE_ROLE_DATA.STARTS_DIRTY;
    const PENDING = 'To be posted soon by the Office of International Affairs.';

    const $ = id => document.getElementById(id);
    const form = $('orForm'), text = $('orText'), count = $('orCount'), status = $('orStatus');
    const save = $('orSave'), discard = $('orDiscard'), list = $('orStaff');
    const isLive = status.dataset.live === '1';
    let dirty = STARTS_DIRTY, submitting = false;

    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const initials = n => (n || '').trim().split(/\s+/).filter(w => /[A-Za-z]/.test(w[0] || '')).slice(0, 2).map(w => w[0]).join('').toUpperCase() || '?';
    const newKey = () => 'p' + Math.random().toString(36).slice(2, 10);

    /* ---------- Functional organization rows ---------- */
    function photoHtml(src, name) {
        return src ? `<img src="${esc(src)}" alt="">` : `<span class="or-initials">${esc(initials(name))}</span>`;
    }
    function addPerson(p, focus) {
        if (list.querySelectorAll('.or-person').length >= MAX_STAFF) { alert('You can list up to ' + MAX_STAFF + ' people.'); return; }
        const key = newKey();
        const row = document.createElement('div');
        row.className = 'or-person';
        row.dataset.src = p.photo ? '../' + p.photo : '';
        row.innerHTML = `
            <label class="or-photo" title="Upload a photo">
                <span class="or-photo-face">${photoHtml(row.dataset.src, p.name)}</span>
                <span class="or-photo-edit"><i class="fa-solid fa-camera"></i></span>
                <input type="file" name="staff_photo[${key}]" accept="image/jpeg,image/png,image/webp" aria-label="Photo">
            </label>
            <div class="or-person-fields">
                <input class="or-input is-name" type="text" name="staff[${key}][name]" maxlength="120" placeholder="Full name, e.g. Dr. Juan Dela Cruz" value="${esc(p.name || '')}" aria-label="Full name">
                <input class="or-input" type="text" name="staff[${key}][position]" maxlength="150" placeholder="Position, e.g. Director, International Affairs" value="${esc(p.position || '')}" aria-label="Position">
                <details class="or-more"${(p.email || p.details) ? ' open' : ''}>
                    <summary><i class="fa-solid fa-id-card"></i> More details <span>shown when someone clicks the photo on the website</span></summary>
                    <input class="or-input" type="email" name="staff[${key}][email]" maxlength="150" placeholder="Email (optional), e.g. name@psu.edu.ph" value="${esc(p.email || '')}" aria-label="Email">
                    <textarea class="or-textarea" name="staff[${key}][details]" rows="4" maxlength="2000" placeholder="Profile (optional): background, education, responsibilities in the office, areas of expertise..." aria-label="Profile">${esc(p.details || '')}</textarea>
                </details>
            </div>
            <input type="hidden" name="staff[${key}][photo]" value="${esc(p.photo || '')}">
            <input type="hidden" name="staff[${key}][remove_photo]" value="0">
            <div class="or-person-actions">
                <button type="button" class="or-icon-btn" data-act="up" title="Move up" aria-label="Move up"><i class="fa-solid fa-arrow-up"></i></button>
                <button type="button" class="or-icon-btn" data-act="down" title="Move down" aria-label="Move down"><i class="fa-solid fa-arrow-down"></i></button>
                <button type="button" class="or-icon-btn" data-act="nophoto" title="Remove photo" aria-label="Remove photo"><i class="fa-solid fa-image"></i></button>
                <button type="button" class="or-icon-btn is-danger" data-act="delete" title="Remove person" aria-label="Remove person"><i class="fa-solid fa-trash"></i></button>
            </div>`;
        list.appendChild(row);
        if (focus) row.querySelector('.is-name').focus();
        syncRows();
    }
    function setFace(row) {
        const name = row.querySelector('.is-name').value;
        row.querySelector('.or-photo-face').innerHTML = photoHtml(row.dataset.src, name);
        row.querySelector('[data-act="nophoto"]').disabled = !row.dataset.src;
    }
    function syncRows() {
        const rows = [...list.querySelectorAll('.or-person')];
        rows.forEach((r, i) => {
            r.querySelector('[data-act="up"]').disabled = i === 0;
            r.querySelector('[data-act="down"]').disabled = i === rows.length - 1;
            setFace(r);
        });
        let empty = list.querySelector('.or-staff-empty');
        if (!rows.length && !empty) {
            list.insertAdjacentHTML('beforeend', '<div class="or-staff-empty"><i class="fa-solid fa-users"></i>&nbsp; No one listed yet. Add the people of the office below.</div>');
        } else if (rows.length && empty) empty.remove();
    }

    list.addEventListener('click', e => {
        const btn = e.target.closest('[data-act]');
        if (!btn) return;
        const row = btn.closest('.or-person');
        const act = btn.dataset.act;
        if (act === 'up' && row.previousElementSibling) row.parentNode.insertBefore(row, row.previousElementSibling);
        if (act === 'down' && row.nextElementSibling) row.parentNode.insertBefore(row.nextElementSibling, row);
        if (act === 'nophoto') {
            row.querySelector('input[type=file]').value = '';
            row.querySelector('input[name$="[remove_photo]"]').value = '1';
            row.dataset.src = '';
        }
        if (act === 'delete') {
            const name = row.querySelector('.is-name').value.trim();
            if ((name || row.dataset.src) && !confirm('Remove ' + (name || 'this person') + ' from the functional organization?')) return;
            row.remove();
        }
        syncRows(); changed();
        if (act === 'up' || act === 'down') btn.focus();
    });
    list.addEventListener('change', e => {
        if (e.target.type !== 'file') return;
        const row = e.target.closest('.or-person');
        const file = e.target.files[0];
        if (!file) return;
        if (!/^image\/(jpeg|png|webp)$/.test(file.type)) { alert('Please choose a JPG, PNG or WebP image.'); e.target.value = ''; return; }
        if (file.size > PHOTO_MAX) { alert('That photo is larger than 2 MB. Please choose a smaller one.'); e.target.value = ''; return; }
        row.querySelector('input[name$="[remove_photo]"]').value = '0';
        row.dataset.src = URL.createObjectURL(file);
        syncRows(); changed();
    });
    list.addEventListener('input', e => { if (e.target.classList.contains('is-name')) setFace(e.target.closest('.or-person')); });
    $('orAdd').addEventListener('click', () => { addPerson({}, true); changed(); });

    /* ---------- Live preview ---------- */
    const CONTACT = [
        ['c_address', 'Address', 'fa-location-dot'],
        ['c_email', 'Email', 'fa-envelope'],
        ['c_hours', 'Office Hours', 'fa-clock'],
        ['c_phone', 'Phone Number/s', 'fa-phone'],
        ['c_facebook', 'Facebook', 'fa-brands fa-facebook-f'],
    ];
    function preview() {
        const role = text.value.trim();
        $('pvRole').textContent = role || PENDING;
        $('pvRole').classList.toggle('is-pending', !role);

        const items = CONTACT.map(([id, label, icon]) => [id, label, icon, $(id).value.trim()]).filter(x => x[3]);
        $('pvContact').innerHTML = items.map(([id, label, icon, v]) => {
            let shown = esc(v).replace(/\n/g, '<br>');
            if (id === 'c_facebook') shown = '<a href="#" onclick="return false">Visit our Facebook page ↗</a>';
            if (id === 'c_email') shown = v.split(/[\s,;]+/).filter(Boolean).map(em => `<a href="#" onclick="return false">${esc(em)}</a>`).join('<br>');
            return `<li><i class="${icon.includes('fa-brands') ? icon : 'fa-solid ' + icon}"></i><span><b>${esc(label)}</b>${shown}</span></li>`;
        }).join('');
        $('pvContactCard').hidden = !items.length;

        const people = [...list.querySelectorAll('.or-person')].map(r => ({
            name: r.querySelector('.is-name').value.trim(),
            pos: r.querySelector('input[name$="[position]"]').value.trim(),
            src: r.dataset.src,
        })).filter(p => p.name || p.pos || p.src);
        $('pvOrg').innerHTML = people.map(p => `
            <div class="pv-person" title="On the website, clicking this card shows the person's details">
                <div class="pv-avatar">${p.src ? `<img src="${esc(p.src)}" alt="">` : esc(initials(p.name))}</div>
                <div class="pv-name">${esc(p.name || 'Name')}</div>
                ${p.pos ? `<div class="pv-pos">${esc(p.pos)}</div>` : ''}
            </div>`).join('');
        $('pvOrgWrap').hidden = !people.length;

        const n = [...text.value].length;
        count.innerHTML = '<b>' + n.toLocaleString() + '</b> / ' + MAX.toLocaleString();
        count.classList.toggle('is-near', n > MAX * 0.9);
    }

    /* ---------- Dirty state, save, discard ---------- */
    function changed() {
        dirty = true;
        save.disabled = discard.disabled = false;
        status.className = 'or-status is-dirty';
        status.textContent = 'Unsaved changes';
        preview();
    }
    form.addEventListener('input', changed);

    discard.addEventListener('click', () => {
        if (!confirm('Discard your unsaved changes?')) return;
        dirty = false;
        location.href = 'dashboard.php?page=office_role';
    });

    form.addEventListener('submit', e => {
        if (!dirty) { e.preventDefault(); return; }
        const email = $('c_email').value.trim();
        const bad = email && email.split(/[\s,;]+/).filter(Boolean).find(x => !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(x));
        if (bad) { e.preventDefault(); alert('Please check the email address: ' + bad); $('c_email').focus(); return; }
        const noName = [...list.querySelectorAll('.or-person')].find(r => !r.querySelector('.is-name').value.trim()
            && (r.querySelector('input[name$="[position]"]').value.trim() || r.dataset.src));
        if (noName) { e.preventDefault(); alert('Every person needs a name.'); noName.querySelector('.is-name').focus(); return; }
        const badMail = [...list.querySelectorAll('input[name$="[email]"]')].find(i => i.value.trim() && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(i.value.trim()));
        if (badMail) { e.preventDefault(); badMail.closest('details').open = true; alert('Please check this email: ' + badMail.value); badMail.focus(); return; }
        submitting = true;
        save.disabled = true;
        save.querySelector('span').textContent = 'Saving…';
    });

    document.addEventListener('keydown', e => {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
            e.preventDefault();
            if (dirty) form.requestSubmit ? form.requestSubmit(save) : form.submit();
        }
    });
    window.addEventListener('beforeunload', e => {
        if (!submitting && dirty) { e.preventDefault(); e.returnValue = ''; }
    });

    STAFF.forEach(p => addPerson(p, false));
    syncRows();
    preview();
    if (STARTS_DIRTY) changed();
})();

/* Photo upload UI for Functional Organization. Load AFTER office_role.js */
(function () {
    const list = document.getElementById('orStaff');
    if (!list) return;
    const MAX = window.OFFICE_ROLE_DATA.PHOTO_MAX;
    const kept = new WeakMap(); // file input -> last valid File

    const setFile = (input, file) => {
        const dt = new DataTransfer();
        if (file) dt.items.add(file);
        input.files = dt.files;
    };
    const problem = f => !/^image\/(jpeg|png|webp)$/.test(f.type) ? 'Please choose a JPG, PNG or WebP image.'
        : f.size > MAX ? 'That photo is larger than 2 MB. Please choose a smaller one.' : '';

    function enhance(row) {
        if (row.querySelector('.or-photo-col')) return;
        const photo = row.querySelector('.or-photo');
        const col = document.createElement('div');
        col.className = 'or-photo-col';
        row.prepend(col);
        col.append(photo);
        col.insertAdjacentHTML('beforeend',
            '<button type="button" class="or-upload"></button>' +
            '<button type="button" class="or-unphoto">Remove photo</button>' +
            '<small class="or-photo-note" aria-live="polite"></small>');
        const input = photo.querySelector('input');
        input.tabIndex = -1;
        col.querySelector('.or-upload').onclick = () => input.click();
        col.querySelector('.or-unphoto').onclick = () => row.querySelector('[data-act="nophoto"]').click();
    }
    const put = (el, t) => { if (el.textContent !== t) el.textContent = t; };
    function refresh() {
        list.querySelectorAll('.or-person').forEach(row => {
            enhance(row);
            const has = !!row.dataset.src;
            put(row.querySelector('.or-upload'), has ? 'Change photo' : 'Upload photo');
            row.querySelector('.or-unphoto').hidden = !has;
            put(row.querySelector('.or-photo-note'),
                has && row.querySelector('input[type=file]').files.length ? 'Save changes to upload' : '');
        });
    }

    // Runs before office_role.js: a bad or cancelled pick keeps the previous photo
    list.addEventListener('change', e => {
        if (e.target.type !== 'file') return;
        const file = e.target.files[0];
        const error = file ? problem(file) : '';
        if (file && !error) { kept.set(e.target, file); return; }
        e.stopPropagation();
        setFile(e.target, kept.get(e.target));
        if (error) alert(error);
        refresh();
    }, true);
    list.addEventListener('click', e => {
        const btn = e.target.closest('[data-act="nophoto"]');
        if (btn) kept.delete(btn.closest('.or-person').querySelector('input[type=file]'));
    }, true);

    // Drag a picture onto a person's card
    const rowOf = e => e.dataTransfer.types.includes('Files') && e.target.closest('.or-person');
    list.addEventListener('dragover', e => {
        const row = rowOf(e);
        if (row) { e.preventDefault(); row.classList.add('is-drop'); }
    });
    list.addEventListener('dragleave', e => {
        const row = e.target.closest('.or-person');
        if (row && !row.contains(e.relatedTarget)) row.classList.remove('is-drop');
    });
    list.addEventListener('drop', e => {
        const row = rowOf(e);
        if (!row) return;
        e.preventDefault();
        row.classList.remove('is-drop');
        const input = row.querySelector('input[type=file]');
        setFile(input, e.dataTransfer.files[0]);
        input.dispatchEvent(new Event('change', { bubbles: true }));
    });

    new MutationObserver(refresh).observe(list, { childList: true, subtree: true });
    refresh();
})();
