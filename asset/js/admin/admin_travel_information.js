/* Script for admin/admin_travel_information.php */
(function () {
    const $ = id => document.getElementById(id);
    const CSRF = window.TRAVEL_INFORMATION_DATA.CSRF;
    const STATUS = {
        traveling: { title: 'Mark as traveling?', btn: 'Mark traveling', icon: 'fa-plane-departure c-traveling', text: n => n + ' will be shown as currently traveling.' },
        completed: { title: 'Mark trip as completed?', btn: 'Mark completed', icon: 'fa-circle-check c-completed', text: n => 'The trip of ' + n + ' will be marked as completed.' },
        rejected:  { title: 'Cancel this trip?', btn: 'Cancel trip', icon: 'fa-circle-xmark c-rejected', text: n => 'The trip of ' + n + ' will be marked as cancelled. You can move it back to pending later.', danger: true },
        pending:   { title: 'Move back to pending?', btn: 'Move to pending', icon: 'fa-rotate-left c-pending', text: n => 'The trip of ' + n + ' will be set to pending again.' }
    };
    const stack = [];
    let pending = null, current = null;

    const open = (win, focusEl) => {
        stack.push({ win, back: document.activeElement });
        win.classList.add('open');
        document.body.style.overflow = 'hidden';
        (focusEl || win.querySelector('.is-primary') || win.querySelector('[data-close]')).focus();
    };
    const close = win => {
        win.classList.remove('open');
        const i = stack.findIndex(s => s.win === win);
        const item = i >= 0 ? stack.splice(i, 1)[0] : null;
        if (!stack.length) document.body.style.overflow = '';
        if (item && item.back && document.contains(item.back)) item.back.focus();
    };
    document.querySelectorAll('.tv-overlay').forEach(win => {
        win.addEventListener('click', e => { if (e.target === win || e.target.closest('[data-close]')) close(win); });
        document.body.appendChild(win);
    });
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && stack.length) close(stack[stack.length - 1].win);
    });

    let toastTimer;
    const toast = (msg, isError) => { return AdminWin.say(isError ? 'error' : 'success', msg); }   // admin_windows.js;
    const post = async fd => {
        fd.append('csrf_token', CSRF);
        try {
            const res = await fetch(location.href, { method: 'POST', body: fd, credentials: 'same-origin' });
            return await res.json();
        } catch (e) {
            return { success: false, message: 'Server error. Please try again.' };
        }
    };

    /* ---------- details ---------- */
    window.tvView = d => {
        current = d;
        $('tvvAvatar').textContent = d.name.split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase() || '?';
        $('tvvName').textContent = d.name;
        $('tvvEmail').textContent = d.email;
        $('tvvFrom').textContent = d.from || '—';
        $('tvvDep').textContent = d.dep || 'Date not set';
        $('tvvTo').textContent = d.to || '—';
        $('tvvArr').textContent = d.arr || 'Date not set';
        const dest = [d.place, d.host].filter(Boolean).join(' · ');
        $('tvvDest').hidden = !dest;
        $('tvvDest').querySelector('span').textContent = dest;
        const facts = [];
        if (d.program) facts.push(['Program', d.program, true]);
        if (d.progDates) facts.push(['Program dates', d.progDates, true]);
        if (d.mobility) facts.push(['Mobility type', d.mobility]);
        if (d.term) facts.push(['Term', d.term]);
        facts.push(['Travel details', d.source]);
        if (d.review) facts.push(['Requirements review', d.review + (d.reviewNote ? ' – ' + d.reviewNote : '')]);
        facts.push(['Status', d.label]);
        facts.push(['Arrival', d.arrivedAt ? 'Arrived ' + d.arrivedAt + (d.arrivalNote ? '\n' + d.arrivalNote : '') : 'Not confirmed yet']);
        facts.push(['Flight number', d.flight || 'Not set']);
        if (d.airline) facts.push(['Airline', d.airline]);
        if (d.booking) facts.push(['Booking reference', d.booking]);
        if (d.ret) facts.push(['Return flight', d.ret + (d.retFlight ? ' · ' + d.retFlight : '')]);
        if (d.added) facts.push(['Record added', d.added]);
        if (d.notes) facts.push(['Notes', d.notes, true]);
        const box = $('tvvFacts');
        box.textContent = '';
        facts.forEach(([k, v, wide]) => {
            const div = document.createElement('div'); div.className = 'tv-fact' + (wide ? ' is-wide' : '');
            const s = document.createElement('small'); s.textContent = k;
            const b = document.createElement('b'); b.textContent = v;
            div.append(s, b); box.append(div);
        });
        if (d.doc) {
            const div = document.createElement('div'); div.className = 'tv-fact is-wide';
            const s = document.createElement('small'); s.textContent = 'Travel document';
            const a = document.createElement('a'); a.className = 'tv-doc'; a.href = d.doc; a.target = '_blank'; a.rel = 'noopener';
            a.textContent = 'Open the uploaded e-ticket / itinerary';
            div.append(s, a); box.append(div);
        }
        open($('tvViewWin'));
    };
    $('tvvEdit').addEventListener('click', () => { const d = current; close($('tvViewWin')); tvForm(d); });

    /* ---------- add / edit ---------- */
    const form = $('tvFormEl');
    const depDate = form.elements.departure_date;
    const clearErrors = () => form.querySelectorAll('.tv-f.has-error').forEach(f => { f.classList.remove('has-error'); f.querySelector('.err').textContent = ''; });
    const showErrors = errors => {
        let first = null;
        Object.entries(errors).forEach(([name, msg]) => {
            const f = form.querySelector('.tv-f[data-f="' + name + '"]');
            if (!f) return;
            f.classList.add('has-error');
            f.querySelector('.err').textContent = msg;
            first = first || f.querySelector('input,select,textarea');
        });
        if (first) first.focus();
    };
    const syncMins = () => ['arrival_date', 'return_date'].forEach(n => { if (form.elements[n]) form.elements[n].min = depDate.value; });
    window.tvForm = d => {
        form.reset();
        clearErrors();
        const sel = $('tvf_user');
        form.elements.id.value = d ? d.id : 0;
        $('tvfTitle').textContent = d ? 'Edit travel info · ' + d.name : 'Add travel info';
        if (d) {
            Object.entries(d.raw).forEach(([k, v]) => { if (form.elements[k] && form.elements[k] !== sel) form.elements[k].value = v; });
            const key = sel.name === 'application_id' ? d.raw.application_id : d.raw.user_id;
            sel.value = key || '';
            if (sel.value !== String(key || '')) sel.value = '';   // no longer approved → choose again
        }
        syncMins();
        showPicked();
        open($('tvFormWin'), sel);
    };
    // show the program of the chosen applicant and fill in its country / host if empty
    const showPicked = () => {
        const opt = $('tvf_user').selectedOptions[0];
        const prog = opt && opt.value ? opt.dataset.program : '';
        const dates = opt && opt.value ? (opt.dataset.dates || '') : '';
        $('tvfPicked').hidden = !prog;
        $('tvfPicked').querySelector('span').textContent = prog ? 'Program: ' + prog + (dates ? ' · ' + dates : '') : '';
    };
    $('tvf_user').addEventListener('change', () => {
        const opt = $('tvf_user').selectedOptions[0];
        showPicked();
        if (!opt || !opt.value) return;
        if (form.elements.destination_country && !form.elements.destination_country.value && opt.dataset.country) form.elements.destination_country.value = opt.dataset.country;
        if (form.elements.host_institution && !form.elements.host_institution.value && opt.dataset.host) form.elements.host_institution.value = opt.dataset.host;
    });
    depDate.addEventListener('change', () => {
        syncMins();
        if (form.elements.arrival_date && !form.elements.arrival_date.value) form.elements.arrival_date.value = depDate.value;
    });
    form.addEventListener('input', e => { const f = e.target.closest('.tv-f'); if (f) f.classList.remove('has-error'); });
    form.addEventListener('submit', async e => {
        e.preventDefault();
        clearErrors();
        const local = {};
        if (!$('tvf_user').value) local.application_id = 'Choose an approved applicant.';
        if (form.elements.destination_country && !form.elements.destination_country.value.trim()) local.destination_country = 'Enter the destination country.';
        if (!depDate.value) local.departure_date = 'Enter the departure date.';
        if (Object.keys(local).length) { showErrors(local); return; }
        const btn = $('tvfSave');
        btn.disabled = true;
        const fd = new FormData(form);
        fd.append('action', 'save_travel');
        const data = await post(fd);
        btn.disabled = false;
        if (!data.success) {
            if (data.errors) showErrors(data.errors);
            toast(data.message || 'Could not save.', true);
            return;
        }
        close($('tvFormWin'));
        toast('Travel info saved.');
        setTimeout(() => location.reload(), 700);
    });

    /* ---------- status ---------- */
    window.tvAsk = (d, status) => {
        const s = STATUS[status];
        pending = { id: d.id, status };
        $('tvaTitle').textContent = s.title;
        $('tvaText').textContent = s.text(d.name) + (d.flight ? ' (Flight ' + d.flight + ')' : '');
        $('tvaIcon').className = 'fa-solid ' + s.icon;
        const go = $('tvaGo');
        go.textContent = s.btn;
        go.className = 'tv-btn ' + (s.danger ? 'is-danger' : 'is-primary');
        go.disabled = false;
        open($('tvAskWin'), go);
    };
    $('tvaGo').addEventListener('click', async () => {
        if (!pending) return;
        const go = $('tvaGo');
        go.disabled = true;
        const fd = new FormData();
        fd.append('id', pending.id);
        if ('arrival' in pending) {
            fd.append('action', pending.arrival ? 'arrived' : 'not_arrived');
        } else {
            fd.append('action', 'update_status');
            fd.append('status', pending.status);
        }
        const data = await post(fd);
        if (!data.success) { go.disabled = false; toast(data.message || 'Failed to update.', true); return; }
        close($('tvAskWin'));
        toast(data.message || ('Status changed to ' + data.label + '.'));
        setTimeout(() => location.reload(), 700);
    });

    /* ---------- arrival ---------- */
    window.tvArrive = (d, arrived) => {
        pending = { id: d.id, arrival: arrived };
        $('tvaTitle').textContent = arrived ? 'Mark as arrived?' : 'Remove the arrival?';
        $('tvaText').textContent = arrived
            ? 'Record that ' + d.name + ' has arrived' + (d.place ? ' in ' + d.place : '') + '. A pending trip becomes Traveling, and the participant is notified.'
            : 'The recorded arrival of ' + d.name + ' will be removed.';
        $('tvaIcon').className = 'fa-solid ' + (arrived ? 'fa-location-dot c-arrived' : 'fa-rotate-left c-pending');
        const go = $('tvaGo');
        go.textContent = arrived ? 'Mark arrived' : 'Remove arrival';
        go.className = 'tv-btn is-primary';
        go.disabled = false;
        open($('tvAskWin'), go);
    };

    /* ---------- review of the participant's travel requirements ---------- */
    window.tvReview = async (id, decision) => {
        let remark = '';
        if (decision === 'incomplete') {
            const note = document.createElement('textarea');
            note.className = 'aw-note';
            note.maxLength = 500;
            note.placeholder = 'What should they fix or send?';
            note.setAttribute('aria-label', 'Note for the participant');
            const yes = await AdminWin.open({ kind: 'ask', icon: 'fa-rotate-left', title: 'Send back to the participant?', small: 'They will see your note.', body: note, focus: note,
                buttons: [{ text: 'Go back', value: false, line: true }, { text: 'Send back', value: true }] });
            if (yes !== true) return;
            remark = note.value.trim() || 'Incomplete, please check your travel requirements.';
        } else if (!await AdminWin.ask('Approve these travel requirements?')) {
            return;
        }
        const fd = new FormData();
        fd.append('action', 'review');
        fd.append('id', id);
        fd.append('decision', decision);
        fd.append('remark', remark);
        const data = await post(fd);
        if (!data.success) { toast(data.message || 'Could not save the review.', true); return; }
        toast(decision === 'approved' ? 'Travel requirements approved.' : 'Marked incomplete. The participant was notified.');
        setTimeout(() => location.reload(), 700);
    };
})();
