/* Script for admin/notifications_all.php */
let currentFilter = 'all';
let currentSort = 'desc';
let searchQuery = '';

function applyFilters() {
    let visible = 0;
    document.querySelectorAll('.notification-item').forEach(el => {
        const matchType = currentFilter === 'all' || (currentFilter === 'unread' ? el.dataset.read === 'unread' : el.dataset.type === currentFilter);
        const matchSearch = !searchQuery || el.dataset.search.includes(searchQuery);

        if (matchType && matchSearch) {
            el.style.display = '';
            visible++;
        } else {
            el.style.display = 'none';
        }
    });
    document.getElementById('visibleCount').textContent = visible;
    document.getElementById('noSearchResults').style.display = visible === 0 ? 'block' : 'none';
}

function filterNotifications(type, btn) {
    currentFilter = type;
    document.querySelectorAll('.notification-filters button').forEach(b => b.classList.remove('active'));
    btn.classList.add('active');
    applyFilters();
}

function searchNotifications() {
    searchQuery = document.getElementById('notificationSearch').value.toLowerCase().trim();
    applyFilters();
}

function toggleSort() {
    currentSort = currentSort === 'desc' ? 'asc' : 'desc';
    document.getElementById('sortLabel').textContent = currentSort === 'desc' ? 'Latest first' : 'Oldest first';

    const list = document.getElementById('notificationList');
    const items = Array.from(list.querySelectorAll('.notification-item'));

    items.sort((a, b) => {
        const timeA = parseInt(a.dataset.time);
        const timeB = parseInt(b.dataset.time);
        return currentSort === 'desc' ? timeB - timeA : timeA - timeB;
    });

    items.forEach(item => list.appendChild(item));
}

function markRead(el) {
    if (el.dataset.read === 'read') return;

    fetch('../admin/markread.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: el.dataset.id, csrf_token: window.ADMIN_NOTIF_CSRF })
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            el.classList.remove('unread');
            el.dataset.read = 'read';
            const dot = el.querySelector('.notification-status-dot');
            if (dot) dot.style.display = 'none';
            updateUnreadCount();
        }
    });
}

function markAllRead() {
    fetch('../admin/markallread.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'csrf_token=' + encodeURIComponent(window.ADMIN_NOTIF_CSRF)
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            document.querySelectorAll('.notification-item').forEach(el => {
                el.classList.remove('unread');
                el.dataset.read = 'read';
                const dot = el.querySelector('.notification-status-dot');
                if (dot) dot.style.display = 'none';
            });
            document.getElementById('markAllBtn').disabled = true;
            updateUnreadCount();
        }
    });
}

function updateUnreadCount() {
    const count = document.querySelectorAll('.notification-item.unread').length;
    document.querySelector('[data-filter="unread"] .filter-count').textContent = count;
    if (count === 0) document.getElementById('markAllBtn').disabled = true;
}
