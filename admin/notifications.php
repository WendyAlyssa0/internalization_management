<?php
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/../config/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id'])) {
    header('Location: ../public/login.php');
    exit();
}

/* CSRF TOKEN */
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$pdo = db();

/* FETCH NOTIFICATIONS */
$stmt = $pdo->prepare("
    SELECT id, type, title, message, is_read, created_at
    FROM notifications
    WHERE user_id = ?
    ORDER BY created_at DESC
    LIMIT 50
");
$stmt->execute([$_SESSION['user_id']]);
$notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

$unreadCount = 0;
foreach ($notifications as $n) {
    if (!$n['is_read']) $unreadCount++;
}

/* ICON MAP */
$typeMap = [
    'application'  => ['ti-clipboard-check', 'Application Update'],
    'approval'     => ['ti-check', 'Approval Update'],
    'document'     => ['ti-file-alert', 'Document Requirement'],
    'reminder'     => ['ti-alarm', 'Travel Reminder'],
    'announcement' => ['ti-speakerphone', 'System Announcement'],
    'default'      => ['ti-bell', 'Notification']
];
?>

<link rel="stylesheet" href="../asset/css/notifications.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@latest/tabler-icons.min.css">

<div class="content">
<div class="notification-card">

    <!-- HEADER -->
    <div class="notification-header">
        <div>
            <h3><i class="ti ti-bell"></i> Notifications</h3>
            <p>System-wide alerts and updates</p>
        </div>

        <span class="notification-badge" id="badge"
              <?= $unreadCount === 0 ? 'style="display:none;"' : '' ?>>
            <?= $unreadCount ?> unread
        </span>
    </div>

    <!-- FILTERS -->
    <div class="notification-filters">
        <button class="active" onclick="filter('all', this)">All</button>
        <button onclick="filter('unread', this)">Unread</button>
        <button onclick="filter('application', this)">Applications</button>
        <button onclick="filter('approval', this)">Approvals</button>
        <button onclick="filter('reminder', this)">Reminders</button>
        <button onclick="filter('announcement', this)">Announcements</button>
    </div>

    <!-- BULK ACTIONS BAR -->
    <div class="notification-actions-bar">
        <label class="notif-checkbox">
            <input type="checkbox" id="selectAll" onchange="toggleSelectAll(this)">
            <span>Select all</span>
        </label>
        <div class="bulk-actions" id="bulkActions" style="display:none;">
            <span class="bulk-count" id="bulkCount"></span>
            <button onclick="bulkMarkRead()">
                <i class="ti ti-checks"></i> Mark as read
            </button>
            <button onclick="bulkDelete()" class="danger">
                <i class="ti ti-trash"></i> Delete
            </button>
        </div>
    </div>

    <?php if (!empty($notifications)): ?>
    <!-- TABLE (desktop) / CARDS (mobile via CSS) -->
    <div class="notif-table-wrap">
        <table class="notif-table">
            <thead>
                <tr>
                    <th class="col-check"></th>
                    <th class="col-type">Type</th>
                    <th class="col-title">Title</th>
                    <th class="col-message">Message</th>
                    <th class="col-date sortable" onclick="sortByDate(this)">
                        Date <i class="ti ti-arrows-sort"></i>
                    </th>
                    <th class="col-status">Status</th>
                    <th class="col-actions"></th>
                </tr>
            </thead>
            <tbody id="notifBody">
            <?php foreach ($notifications as $n):
                $map      = $typeMap[$n['type']] ?? $typeMap['default'];
                $icon     = $map[0];
                $label    = $map[1];
                $isUnread = !$n['is_read'];
            ?>
                <tr class="notif-row <?= $isUnread ? 'is-unread' : '' ?>"
                    data-id="<?= (int)$n['id'] ?>"
                    data-type="<?= h($n['type']) ?>"
                    data-read="<?= $isUnread ? 'unread' : 'read' ?>"
                    data-date="<?= strtotime($n['created_at']) ?>">

                    <td class="col-check">
                        <input type="checkbox" class="notif-item-check" onchange="updateBulkBar()">
                    </td>

                    <td class="col-type" data-label="Type">
                        <span class="type-pill">
                            <i class="ti <?= h($icon) ?>"></i>
                            <?= h($label) ?>
                        </span>
                    </td>

                    <td class="col-title" data-label="Title">
                        <span class="row-unread-dot"></span>
                        <?= h($n['title']) ?>
                    </td>

                    <td class="col-message" data-label="Message" title="<?= h($n['message']) ?>">
                        <?= h($n['message']) ?>
                    </td>

                    <td class="col-date" data-label="Date">
                        <?= date('M d, Y g:i A', strtotime($n['created_at'])) ?>
                    </td>

                    <td class="col-status" data-label="Status">
                        <span class="status-pill <?= $isUnread ? 'unread' : 'read' ?>">
                            <?= $isUnread ? 'Unread' : 'Read' ?>
                        </span>
                    </td>

                    <td class="col-actions">
                        <button class="icon-btn icon-btn--read" title="Mark as read"
                                onclick="markRead(this)">
                            <i class="ti ti-check"></i>
                        </button>
                        <button class="icon-btn icon-btn--danger" title="Delete"
                                onclick="deleteNotif(this)">
                            <i class="ti ti-trash"></i>
                        </button>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php else: ?>
        <!-- EMPTY STATE -->
        <div class="notification-empty">
            <div class="notification-empty-icon"><i class="ti ti-bell-off"></i></div>
            <h3>No notifications yet</h3>
            <p>You're all caught up. New alerts will appear here.</p>
        </div>
    <?php endif; ?>

    <!-- FOOTER -->
    <div class="notification-footer">
        <span id="footerCount">
            Showing <?= count($notifications) ?> notification<?= count($notifications) === 1 ? '' : 's' ?>
        </span>
        <div class="footer-buttons">
            <button onclick="markAllRead()">
                <i class="ti ti-checks"></i> Mark all as read
            </button>
            <button onclick="clearAll()" class="danger">
                <i class="ti ti-trash"></i> Clear all
            </button>
        </div>
    </div>
</div>
</div>

<script>
window.NOTIF_CSRF = <?= json_encode($csrfToken) ?>;

/* ─────────────────────────────────────────────
   HELPERS
───────────────────────────────────────────── */
function getRows() {
    return [...document.querySelectorAll('.notif-row')];
}

function getSelectedIds() {
    return [...document.querySelectorAll('.notif-item-check:checked')]
        .map(cb => cb.closest('.notif-row').dataset.id);
}

async function postJSON(url, payload) {
    const res = await fetch(url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    });
    const text = await res.text();
    try { return JSON.parse(text); }
    catch { throw new Error('Server did not return JSON'); }
}

/* ─────────────────────────────────────────────
   BULK SELECTION
───────────────────────────────────────────── */
function updateBulkBar() {
    const ids   = getSelectedIds();
    const bar   = document.getElementById('bulkActions');
    const count = document.getElementById('bulkCount');
    bar.style.display = ids.length ? 'flex' : 'none';
    if (count) count.textContent = ids.length + ' selected';

    // sync "select all" state
    const all = document.querySelectorAll('.notif-item-check');
    const selAll = document.getElementById('selectAll');
    if (selAll) selAll.checked = all.length > 0 && ids.length === all.length;
}

function toggleSelectAll(cb) {
    document.querySelectorAll('.notif-item-check').forEach(c => c.checked = cb.checked);
    updateBulkBar();
}

/* ─────────────────────────────────────────────
   FILTER
───────────────────────────────────────────── */
function filter(type, btn) {
    document.querySelectorAll('.notif-row').forEach(el => {
        const matchType = type === 'all' || el.dataset.type === type;
        const matchRead = type !== 'unread' ? true : el.dataset.read === 'unread';
        el.style.display = (matchType && matchRead) ? '' : 'none';
    });
    document.querySelectorAll('.notification-filters button')
            .forEach(b => b.classList.remove('active'));
    btn.classList.add('active');

    // reset selection when filtering
    document.querySelectorAll('.notif-item-check').forEach(c => c.checked = false);
    const selAll = document.getElementById('selectAll');
    if (selAll) selAll.checked = false;
    updateBulkBar();

    // update footer count based on visible rows
    const visible = getRows().filter(r => r.style.display !== 'none').length;
    const footer  = document.getElementById('footerCount');
    if (footer) footer.textContent =
        `Showing ${visible} notification${visible === 1 ? '' : 's'}`;
}

/* ─────────────────────────────────────────────
   SORT
───────────────────────────────────────────── */
let sortDir = 'desc';
function sortByDate(th) {
    sortDir = sortDir === 'asc' ? 'desc' : 'asc';
    const tbody = document.getElementById('notifBody');
    if (!tbody) return;

    const rows = [...tbody.querySelectorAll('.notif-row')];
    rows.sort((a, b) => {
        const diff = Number(a.dataset.date) - Number(b.dataset.date);
        return sortDir === 'asc' ? diff : -diff;
    });
    rows.forEach(r => tbody.appendChild(r));

    th.querySelector('i').className =
        `ti ti-arrow-${sortDir === 'asc' ? 'up' : 'down'}`;
}

/* ─────────────────────────────────────────────
   MARK SINGLE AS READ
───────────────────────────────────────────── */
function markRead(btn) {
    const row = btn.closest('.notif-row');
    if (!row || row.dataset.read === 'read') return;

    postJSON('markread.php', {
        id: row.dataset.id,
        csrf_token: window.NOTIF_CSRF
    })
    .then(res => {
        if (res.success) {
            applyReadState(row);
            updateBadge();
        } else {
            showToast('error', res.message || 'Could not mark notification.');
        }
    })
    .catch(() => showToast('error', 'Could not reach the server.'));
}

/* ─────────────────────────────────────────────
   MARK ALL AS READ
───────────────────────────────────────────── */
function markAllRead() {
    const fd = new FormData();
    fd.append('csrf_token', window.NOTIF_CSRF);

    fetch('markallread.php', { method: 'POST', body: fd })
        .then(async res => {
            const text = await res.text();
            try { return JSON.parse(text); }
            catch { throw new Error('Server did not return JSON'); }
        })
        .then(res => {
            if (res.success) {
                getRows().forEach(applyReadState);
                updateBadge();
                showToast('success', 'All notifications marked as read.');
            } else {
                showToast('error', res.message || 'Could not mark all notifications.');
            }
        })
        .catch(() => showToast('error', 'Could not reach the server.'));
}

/* ─────────────────────────────────────────────
   BULK ACTIONS
───────────────────────────────────────────── */
async function bulkAction(action) {
    const ids = getSelectedIds();
    if (!ids.length) return;

    try {
        const res = await postJSON('bulk_action.php', {
            ids, action, csrf_token: window.NOTIF_CSRF
        });
        if (!res?.success) {
            return showToast('error', res?.message || 'Action failed.');
        }

        ids.forEach(id => {
            const row = document.querySelector(`.notif-row[data-id="${id}"]`);
            if (!row) return;
            if (action === 'delete') row.remove();
            else applyReadState(row);
        });

        updateBadge();
        updateBulkBar();
        showToast('success', action === 'delete'
            ? `${ids.length} notification(s) deleted.`
            : `${ids.length} notification(s) marked as read.`);
    } catch {
        showToast('error', 'Could not reach the server.');
    }
}

function bulkMarkRead() { bulkAction('read'); }
function bulkDelete()   { bulkAction('delete'); }

/* ─────────────────────────────────────────────
   DELETE SINGLE
───────────────────────────────────────────── */
async function deleteNotif(btn) {
    const row = btn.closest('.notif-row');
    if (!row) return;
    if (!confirm('Delete this notification?')) return;

    try {
        const res = await postJSON('delete_notification.php', {
            id: row.dataset.id,
            csrf_token: window.NOTIF_CSRF
        });
        if (res.success) {
            row.remove();
            updateBadge();
            showToast('success', 'Notification deleted.');
        } else {
            showToast('error', res.message || 'Delete failed.');
        }
    } catch {
        showToast('error', 'Could not reach the server.');
    }
}

/* ─────────────────────────────────────────────
   CLEAR ALL
───────────────────────────────────────────── */
async function clearAll() {
    const ids = getRows().map(r => r.dataset.id);
    if (!ids.length) return;
    if (!confirm('Delete all notifications? This cannot be undone.')) return;

    try {
        const res = await postJSON('bulk_action.php', {
            ids, action: 'delete', csrf_token: window.NOTIF_CSRF
        });
        if (res.success) {
            getRows().forEach(r => r.remove());
            updateBadge();
            updateBulkBar();
            showToast('success', 'All notifications cleared.');
        } else {
            showToast('error', res.message || 'Could not clear notifications.');
        }
    } catch {
        showToast('error', 'Could not reach the server.');
    }
}

/* ─────────────────────────────────────────────
   SHARED: apply read state to a row
───────────────────────────────────────────── */
function applyReadState(row) {
    row.classList.remove('is-unread');
    row.dataset.read = 'read';
    const pill = row.querySelector('.status-pill');
    if (pill) {
        pill.classList.remove('unread');
        pill.classList.add('read');
        pill.textContent = 'Read';
    }
}

/* ─────────────────────────────────────────────
   BADGE
───────────────────────────────────────────── */
function updateBadge() {
    const unread = document.querySelectorAll('.notif-row.is-unread').length;
    const badge  = document.getElementById('badge');
    if (!badge) return;

    if (unread > 0) {
        badge.textContent = unread + ' unread';
        badge.style.display = '';
    } else {
        badge.style.display = 'none';
    }
}

/* ─────────────────────────────────────────────
   TOAST
───────────────────────────────────────────── */
function showToast(type, message) {
    const existing = document.querySelector('.toast');
    if (existing) existing.remove();

    const toast = document.createElement('div');
    toast.className = `toast toast--${type}`;
    toast.setAttribute('role', 'status');
    toast.setAttribute('aria-live', 'polite');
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

/* initial state */
document.addEventListener('DOMContentLoaded', updateBulkBar);
</script>