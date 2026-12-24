/* Script for admin/notifications.php */
(function () {
    const CSRF = window.NOTIFICATIONS_DATA.CSRF;
    const $ = id => document.getElementById(id);
    const list = $('ntList');
    let filter = 'all', query = '', sortDir = 'desc';

    const rows      = () => [...list.querySelectorAll('.nt-item')];
    const visible   = () => rows().filter(r => !r.hidden);
    const selected  = () => rows().filter(r => !r.hidden && r.querySelector('.nt-check').checked);

    async function post(url, payload, asForm) {
        let opts;
        if (asForm) {
            const fd = new FormData();
            Object.entries(payload).forEach(([k, v]) => fd.append(k, v));
            opts = { method: 'POST', body: fd };
        } else {
            opts = { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) };
        }
        const res = await fetch(url, opts);
        const text = await res.text();
        try { return JSON.parse(text); } catch { throw new Error('Server did not return JSON'); }
    }

    function toast(type, message) {
        document.querySelectorAll('.nt-toast').forEach(t => t.remove());
        const t = document.createElement('div');
        t.className = 'nt-toast ' + type;
        t.setAttribute('role', 'status');
        t.innerHTML = `<i class="fa-solid fa-${type === 'success' ? 'circle-check' : 'circle-exclamation'}"></i><span></span>`;
        t.querySelector('span').textContent = message;
        document.body.appendChild(t);
        requestAnimationFrame(() => t.classList.add('show'));
        setTimeout(() => { t.classList.remove('show'); setTimeout(() => t.remove(), 250); }, 3000);
    }

    /* ---------- show / hide by tab + search ---------- */
    function apply() {
        rows().forEach(r => {
            const byTab = filter === 'all' || (filter === 'unread' ? r.dataset.read === 'unread' : r.dataset.type === filter);
            const bySearch = !query || r.dataset.search.includes(query);
            r.hidden = !(byTab && bySearch);
            if (r.hidden) r.querySelector('.nt-check').checked = false;
        });
        refresh();
        checkMore();
    }

    /* ---------- counts, badges, empty state, bulk bar ---------- */
    function refresh() {
        const all = rows(), unread = all.filter(r => r.dataset.read === 'unread').length;
        $('statAll').textContent = all.length;
        $('statUnread').textContent = unread;
        $('statRead').textContent = all.length - unread;
        document.querySelectorAll('[data-count]').forEach(el => {
            const k = el.dataset.count;
            el.textContent = k === 'all' ? all.length : k === 'unread' ? unread : all.filter(r => r.dataset.type === k).length;
        });
        $('ntMarkAll').disabled = unread === 0;
        $('ntClearAll').disabled = all.length === 0;

        const shown = visible().length;
        $('ntFootCount').textContent = shown === all.length
            ? `${all.length} notification${all.length === 1 ? '' : 's'}`
            : `${shown} of ${all.length} notifications shown`;

        const empty = $('ntEmpty');
        empty.hidden = shown > 0;
        if (!all.length) { $('ntEmptyTitle').textContent = 'No notifications yet'; $('ntEmptyText').textContent = "You're all caught up. New alerts will appear here."; }
        else if (filter === 'unread' && !query) { $('ntEmptyTitle').textContent = 'No unread notifications'; $('ntEmptyText').textContent = "You're all caught up."; }
        else { $('ntEmptyTitle').textContent = 'Nothing matches'; $('ntEmptyText').textContent = 'Try another filter or search word.'; }

        const sel = selected().length;
        $('ntBulk').classList.toggle('show', sel > 0);
        $('ntBulkCount').textContent = sel + ' selected';
        const vis = visible();
        $('ntSelectAll').checked = vis.length > 0 && sel === vis.length;
        $('ntSelectAll').indeterminate = sel > 0 && sel < vis.length;
        rows().forEach(r => r.classList.toggle('is-selected', r.querySelector('.nt-check').checked));
    }

    function setRead(row) {
        row.classList.remove('is-unread');
        row.dataset.read = 'read';
    }
    function removeRows(list) { list.forEach(r => r.remove()); }

    /* ---------- tabs, search, sort ---------- */
    document.querySelectorAll('.nt-tab').forEach(tab => tab.addEventListener('click', () => {
        document.querySelectorAll('.nt-tab').forEach(t => { t.classList.remove('active'); t.setAttribute('aria-selected', 'false'); });
        tab.classList.add('active'); tab.setAttribute('aria-selected', 'true');
        filter = tab.dataset.filter;
        apply();
    }));
    let timer;
    $('ntSearch').addEventListener('input', e => {
        clearTimeout(timer);
        timer = setTimeout(() => { query = e.target.value.trim().toLowerCase(); apply(); }, 120);
    });
    $('ntSort').addEventListener('click', () => {
        sortDir = sortDir === 'desc' ? 'asc' : 'desc';
        rows().sort((a, b) => (a.dataset.date - b.dataset.date) * (sortDir === 'asc' ? 1 : -1)).forEach(r => list.appendChild(r));
        $('ntSort').querySelector('i').className = 'fa-solid fa-arrow-' + (sortDir === 'asc' ? 'up-wide-short' : 'down-wide-short');
        $('ntSort').querySelector('span').textContent = sortDir === 'asc' ? 'Oldest first' : 'Newest first';
    });

    /* ---------- selection ---------- */
    list.addEventListener('change', e => { if (e.target.classList.contains('nt-check')) refresh(); });
    $('ntSelectAll').addEventListener('change', e => {
        visible().forEach(r => r.querySelector('.nt-check').checked = e.target.checked);
        refresh();
    });

    /* ---------- single actions ---------- */
    list.addEventListener('click', async e => {
        const more = e.target.closest('.nt-more');
        if (more) {
            const row = more.closest('.nt-item');
            const open = row.classList.toggle('is-open');
            more.textContent = open ? 'Show less' : 'Show more';
            return;
        }
        const btn = e.target.closest('[data-act]');
        if (!btn) return;
        const row = btn.closest('.nt-item');
        btn.disabled = true;
        try {
            if (btn.dataset.act === 'read') {
                const res = await post('markread.php', { id: row.dataset.id, csrf_token: CSRF });
                if (res.success) { setRead(row); apply(); }
                else toast('error', res.message || 'Could not mark the notification as read.');
            } else {
                if (!confirm('Delete this notification?')) return;
                const res = await post('delete_notification.php', { id: row.dataset.id, csrf_token: CSRF });
                if (res.success) { row.remove(); refresh(); toast('success', 'Notification deleted.'); }
                else toast('error', res.message || 'Could not delete the notification.');
            }
        } catch { toast('error', 'Could not reach the server. Please try again.'); }
        finally { if (btn.isConnected) btn.disabled = false; }
    });

    /* ---------- bulk actions ---------- */
    async function bulk(action, targets, okText) {
        const ids = targets.map(r => r.dataset.id);
        if (!ids.length) return;
        try {
            const res = await post('bulk_action.php', { ids, action, csrf_token: CSRF });
            if (!res || !res.success) return toast('error', (res && res.message) || 'The action failed.');
            if (action === 'delete') removeRows(targets); else targets.forEach(setRead);
            targets.forEach(r => { const c = r.querySelector('.nt-check'); if (c) c.checked = false; });
            apply();
            toast('success', okText(ids.length));
        } catch { toast('error', 'Could not reach the server. Please try again.'); }
    }
    $('ntBulkRead').addEventListener('click', () =>
        bulk('read', selected(), n => `${n} notification${n === 1 ? '' : 's'} marked as read.`));
    $('ntBulkDelete').addEventListener('click', () => {
        const sel = selected();
        if (!sel.length || !confirm(`Delete ${sel.length} selected notification${sel.length === 1 ? '' : 's'}?`)) return;
        bulk('delete', sel, n => `${n} notification${n === 1 ? '' : 's'} deleted.`);
    });
    $('ntClearAll').addEventListener('click', () => {
        if (!rows().length || !confirm('Delete all notifications? This cannot be undone.')) return;
        bulk('delete', rows(), () => 'All notifications cleared.');
    });
    $('ntMarkAll').addEventListener('click', async () => {
        const btn = $('ntMarkAll');
        btn.disabled = true;
        try {
            const res = await post('markallread.php', { csrf_token: CSRF }, true);
            if (res.success) { rows().forEach(setRead); apply(); toast('success', 'All notifications marked as read.'); }
            else { toast('error', res.message || 'Could not mark all notifications as read.'); refresh(); }
        } catch { toast('error', 'Could not reach the server. Please try again.'); refresh(); }
    });

    // "Show more" only where the message is actually cut off
    function checkMore() {
        document.querySelectorAll('.nt-more').forEach(b => {
            const row = b.closest('.nt-item');
            if (row.classList.contains('is-open')) return;
            const msg = row.querySelector('.nt-msg');
            b.hidden = msg.scrollHeight <= msg.clientHeight + 1;
        });
    }
    window.addEventListener('resize', checkMore);

    apply();
    checkMore();
})();
