/* Script for user/user_notifications.php */
const CSRF_TOKEN = window.NOTIFICATIONS_DATA.CSRF_TOKEN;
let currentFilter = 'all';

function postAction(data) {
    const formData = new FormData();
    Object.keys(data).forEach(k => formData.append(k, data[k]));
    formData.append('csrf_token', CSRF_TOKEN);
    return fetch('', { method: 'POST', body: formData, credentials: 'same-origin' }).then(res => res.json());
}

function markRead(el) {
    if (el.dataset.read === 'read') return;
    postAction({ action: 'mark_read', id: el.dataset.id })
        .then(res => {
            if (res.success) {
                setRead(el);
                updateCounts();
            }
        })
        .catch(() => alert('Error marking notification as read.'));
}

function markAllRead() {
    const btn = document.getElementById('markAllBtn');
    if (btn) btn.disabled = true;
    postAction({ action: 'mark_all_read' })
        .then(res => {
            if (res.success) {
                document.querySelectorAll('.np-page .notif-item').forEach(setRead);
                updateCounts();
            } else if (btn) {
                btn.disabled = false;
            }
        })
        .catch(() => { if (btn) btn.disabled = false; alert('Error marking all as read.'); });
}

function setRead(el) {
    el.classList.remove('unread');
    el.dataset.read = 'read';
    el.setAttribute('aria-label', el.querySelector('.notif-title').textContent.trim());
}

function updateCounts() {
    const items = document.querySelectorAll('.np-page .notif-item');
    const counts = { all: items.length, unread: 0 };
    items.forEach(el => {
        if (el.dataset.read === 'unread') counts.unread++;
        counts[el.dataset.type] = (counts[el.dataset.type] || 0) + 1;
    });

    document.querySelectorAll('.np-filter-btn').forEach(btn => {
        const span = btn.querySelector('.filter-count');
        if (span && counts[btn.dataset.filter] !== undefined) span.textContent = counts[btn.dataset.filter];
    });

    const markAllBtn = document.getElementById('markAllBtn');
    if (markAllBtn) markAllBtn.disabled = counts.unread === 0;

    /* Title of this page, and the yellow box when its own update is read */
    const summary = document.getElementById('npSummary');
    if (summary) {
        const strong = summary.querySelector('strong');
        if (counts.unread === 0) summary.textContent = 'You are all caught up';
        else if (strong) { strong.textContent = counts.unread; summary.querySelector('span').textContent = counts.unread === 1 ? 'update' : 'updates'; }
    }
    const urgent = document.getElementById('npUrgent');
    if (urgent) {
        const row = document.querySelector('.np-page .notif-item[data-id="' + urgent.dataset.for + '"]');
        if (row && row.dataset.read === 'read') urgent.remove();
    }

    /* Bell in the top bar (user_dashboard.php) so both stay in step */
    const bellBadge = document.querySelector('.notification-bell .badge');
    if (bellBadge) {
        if (counts.unread === 0) bellBadge.remove();
        else bellBadge.textContent = counts.unread > 9 ? '9+' : counts.unread;
    }
    if (counts.unread === 0) document.querySelector('.notification-bell')?.classList.remove('has-unread');

    /* Unread badge on "Notifications" in the sidebar (user_sidebar.php) */
    const sideBadge = document.querySelector('#mainSidebar a[href="?page=notifications"] em');
    if (sideBadge) {
        if (counts.unread === 0) sideBadge.remove();
        else { sideBadge.textContent = counts.unread; sideBadge.setAttribute('aria-label', counts.unread + ' unread'); }
    }

    applyFilter(currentFilter);
}

/* Paging: 10 notifications per page, counted after the filter is applied */
const PAGE_SIZE = 10;
let currentPage = 1;

function applyFilter(type) {
    const items = Array.from(document.querySelectorAll('.np-page .notif-item'));
    const matches = items.filter(el => type === 'all' || (type === 'unread' ? el.dataset.read === 'unread' : el.dataset.type === type));
    const pages = Math.max(1, Math.ceil(matches.length / PAGE_SIZE));
    if (currentPage > pages) currentPage = pages;
    const first = (currentPage - 1) * PAGE_SIZE;
    const onPage = new Set(matches.slice(first, first + PAGE_SIZE));

    items.forEach(el => { el.style.display = onPage.has(el) ? '' : 'none'; });
    /* Hide day headings with nothing left under them on this page */
    document.querySelectorAll('.np-page .np-group').forEach(g => {
        g.hidden = !Array.from(g.querySelectorAll('.notif-item')).some(el => el.style.display !== 'none');
    });
    const empty = document.getElementById('npNoMatch');
    if (empty) empty.hidden = matches.length > 0;
    renderPager(matches.length, pages, first);
}

function renderPager(total, pages, first) {
    const bar = document.getElementById('npPager');
    if (!bar) return;
    bar.hidden = pages <= 1;
    if (pages <= 1) { bar.innerHTML = ''; return; }
    const last = Math.min(first + PAGE_SIZE, total);
    bar.innerHTML = '<span class="np-pager-info">Showing ' + (first + 1) + '–' + last + ' of ' + total + '</span><div class="np-pager-pages"></div>';
    const wrap = bar.querySelector('.np-pager-pages');
    const add = (html, target, opts = {}) => {
        const b = document.createElement('button');
        b.type = 'button';
        b.innerHTML = html;
        if (opts.arrow) b.classList.add('arrow');
        if (opts.label) b.setAttribute('aria-label', opts.label);
        if (target === currentPage && !opts.arrow) { b.classList.add('active'); b.setAttribute('aria-current', 'page'); }
        if (opts.disabled) b.disabled = true;
        else b.addEventListener('click', () => goToPage(target));
        wrap.appendChild(b);
    };
    const gap = () => { const s = document.createElement('span'); s.textContent = '…'; s.setAttribute('aria-hidden', 'true'); wrap.appendChild(s); };

    add('<i class="fa-solid fa-angle-left" aria-hidden="true"></i>', currentPage - 1, { arrow: true, label: 'Previous page', disabled: currentPage <= 1 });
    /* First, last, and the pages next to the current one; "…" in between */
    let prev = 0;
    for (let i = 1; i <= pages; i++) {
        if (i === 1 || i === pages || Math.abs(i - currentPage) <= 1) {
            if (i - prev > 1) gap();
            add(String(i), i, { label: 'Page ' + i });
            prev = i;
        }
    }
    add('<i class="fa-solid fa-angle-right" aria-hidden="true"></i>', currentPage + 1, { arrow: true, label: 'Next page', disabled: currentPage >= pages });
}

function goToPage(n) {
    currentPage = n;
    applyFilter(currentFilter);
    const top = document.querySelector('.np-page .np-filters') || document.querySelector('.np-page');
    if (top) top.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

function filter(type, btn) {
    currentFilter = type;
    currentPage = 1;
    applyFilter(type);
    document.querySelectorAll('.np-filter-btn').forEach(b => { b.classList.remove('active'); b.setAttribute('aria-pressed', 'false'); });
    btn.classList.add('active');
    btn.setAttribute('aria-pressed', 'true');
}

/* First page on load */
applyFilter('all');
