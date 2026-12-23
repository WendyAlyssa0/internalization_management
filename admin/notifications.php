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

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

/* FETCH NOTIFICATIONS */
$notifications = [];
$loadError = '';
try {
    $pdo = db();
    $stmt = $pdo->prepare("
        SELECT id, type, title, message, is_read, created_at
        FROM notifications
        WHERE user_id = ?
        ORDER BY created_at DESC
        LIMIT 50
    ");
    $stmt->execute([$_SESSION['user_id']]);
    $notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('notifications load: ' . $e->getMessage());
    $loadError = 'Notifications could not be loaded. Please refresh the page.';
}

/* TYPE MAP: icon, label, colour class */
$typeMap = [
    'application'  => ['ti-clipboard-check', 'Application', 'is-blue'],
    'approval'     => ['ti-circle-check',    'Approval',    'is-green'],
    'document'     => ['ti-file-alert',      'Document',    'is-amber'],
    'reminder'     => ['ti-alarm',           'Reminder',    'is-purple'],
    'announcement' => ['ti-speakerphone',    'Announcement','is-gold'],
    'default'      => ['ti-bell',            'Notification','is-slate'],
];

$counts = ['all' => count($notifications), 'unread' => 0];
foreach ($notifications as $n) {
    if (!$n['is_read']) $counts['unread']++;
    $t = isset($typeMap[$n['type']]) ? $n['type'] : 'default';
    $counts[$t] = ($counts[$t] ?? 0) + 1;
}

/** "5 min ago", "Yesterday", or a date */
function nt_relative(int $ts): string {
    $d = time() - $ts;
    if ($d < 60)        return 'Just now';
    if ($d < 3600)      return floor($d / 60) . ' min ago';
    if ($d < 86400)     return floor($d / 3600) . ' hr' . (floor($d / 3600) == 1 ? '' : 's') . ' ago';
    if ($d < 172800)    return 'Yesterday';
    if ($d < 7 * 86400) return floor($d / 86400) . ' days ago';
    return date('M j, Y', $ts);
}

$filters = [
    'all'          => ['All', 'ti-inbox'],
    'unread'       => ['Unread', 'ti-point-filled'],
    'application'  => ['Applications', 'ti-clipboard-check'],
    'approval'     => ['Approvals', 'ti-circle-check'],
    'document'     => ['Documents', 'ti-file-alert'],
    'reminder'     => ['Reminders', 'ti-alarm'],
    'announcement' => ['Announcements', 'ti-speakerphone'],
];
?>

<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@latest/tabler-icons.min.css">
<link rel="stylesheet" href="../asset/css/admin/notifications.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/notifications.css') ?>">

<div class="content nt-page apps-page">
    <header class="pp-head">
        <h2 class="pp-head-title">Notifications</h2>
        <p class="pp-head-sub">System-wide alerts and updates about applications, approvals, documents and announcements.</p>
    </header>

    <?php if ($loadError): ?>
        <div class="nt-error" role="alert"><i class="ti ti-alert-circle"></i> <?= h($loadError) ?></div>
    <?php endif; ?>

    <div class="review-hint" role="note" aria-label="Notification summary">
        <span class="rh-step"><i class="fa-solid fa-inbox" aria-hidden="true"></i> <b id="statAll"><?= (int)$counts['all'] ?></b> Total</span><i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-bell" aria-hidden="true"></i> <b id="statUnread"><?= (int)$counts['unread'] ?></b> Unread</span><i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-check-double" aria-hidden="true"></i> <b id="statRead"><?= (int)($counts['all'] - $counts['unread']) ?></b> Read</span>
    </div>

    <div class="apps-toolbar">
        <div class="search-wrap">
            <i class="fa fa-search"></i>
            <input type="search" id="ntSearch" placeholder="Search notifications" aria-label="Search notifications">
        </div>
        <div class="apps-tabs" role="tablist" aria-label="Filter notifications">
            <?php foreach ($filters as $key => [$label, $icon]):
                $n = $key === 'all' ? $counts['all'] : ($counts[$key] ?? 0); ?>
                <button type="button" class="nt-tab<?= $key === 'all' ? ' active' : '' ?>" data-filter="<?= h($key) ?>" role="tab" aria-selected="<?= $key === 'all' ? 'true' : 'false' ?>">
                    <?= h($label) ?> <span class="n tab-count" data-count="<?= h($key) ?>"><?= (int)$n ?></span>
                </button>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="apps-filter">
        <span style="flex:1;color:#64748b;font-size:.85rem">Open a notification to go to the page it is about.</span>
        <button type="button" class="apps-btn is-light" id="ntSort" title="Change the order"><i class="ti ti-sort-descending"></i> <span>Newest first</span></button>
        <button type="button" class="apps-btn" id="ntMarkAll" <?= $counts['unread'] ? '' : 'disabled' ?>><i class="fa fa-check-double"></i> Mark all as read</button>
        <button type="button" class="apps-btn is-light" id="ntClearAll" style="color:#b91c1c" <?= $counts['all'] ? '' : 'disabled' ?>><i class="fa fa-trash"></i> Clear all</button>
    </div>

    <div class="nt-card">
        <div class="nt-bulk">
            <label><input type="checkbox" id="ntSelectAll"> Select all shown</label>
            <div class="nt-bulk-actions" id="ntBulk">
                <span class="nt-bulk-count" id="ntBulkCount"></span>
                <button type="button" class="nt-btn" id="ntBulkRead"><i class="ti ti-check"></i> Mark as read</button>
                <button type="button" class="nt-btn is-danger" id="ntBulkDelete"><i class="ti ti-trash"></i> Delete</button>
            </div>
        </div>

        <ul class="nt-list" id="ntList">
            <?php foreach ($notifications as $n):
                $key   = isset($typeMap[$n['type']]) ? $n['type'] : 'default';
                [$icon, $label, $tone] = $typeMap[$key];
                $ts    = strtotime((string)$n['created_at']) ?: time();
                $unread = !$n['is_read'];
                $long  = mb_strlen((string)$n['message']) > 160;
            ?>
            <li class="nt-item<?= $unread ? ' is-unread' : '' ?>"
                data-id="<?= (int)$n['id'] ?>" data-type="<?= h($key) ?>"
                data-read="<?= $unread ? 'unread' : 'read' ?>" data-date="<?= (int)$ts ?>"
                data-search="<?= h(mb_strtolower($n['title'] . ' ' . $n['message'] . ' ' . $label)) ?>">
                <input type="checkbox" class="nt-check" aria-label="Select: <?= h($n['title']) ?>">
                <span class="nt-type <?= h($tone) ?>" title="<?= h($label) ?>"><i class="ti <?= h($icon) ?>"></i></span>
                <div class="nt-body">
                    <div class="nt-top">
                        <span class="nt-dot" aria-hidden="true"></span>
                        <span class="nt-title"><?= h($n['title']) ?></span>
                        <span class="nt-label"><?= h($label) ?></span>
                    </div>
                    <p class="nt-msg"><?= nl2br(h($n['message'])) ?></p>
                    <?php if ($long): ?><button type="button" class="nt-more">Show more</button><?php endif; ?>
                </div>
                <div class="nt-side">
                    <time class="nt-time" datetime="<?= h(date('c', $ts)) ?>" title="<?= h(date('M d, Y g:i A', $ts)) ?>"><?= h(nt_relative($ts)) ?></time>
                    <div class="nt-actions">
                        <button type="button" class="nt-icon read" data-act="read" title="Mark as read" aria-label="Mark as read"><i class="ti ti-check"></i></button>
                        <button type="button" class="nt-icon del" data-act="delete" title="Delete" aria-label="Delete"><i class="ti ti-trash"></i></button>
                    </div>
                </div>
            </li>
            <?php endforeach; ?>
        </ul>

        <div class="nt-empty" id="ntEmpty" <?= $notifications ? 'hidden' : '' ?>>
            <i class="ti ti-bell-off"></i>
            <h3 id="ntEmptyTitle">No notifications yet</h3>
            <p id="ntEmptyText">You're all caught up. New alerts will appear here.</p>
        </div>

        <div class="nt-foot">
            <span id="ntFootCount"></span>
            <span>Showing the 50 most recent notifications</span>
        </div>
    </div>
</div>

<script>
window.NOTIFICATIONS_DATA = {
    CSRF: <?= json_encode($csrfToken) ?>,
};
</script>
<script src="../asset/js/admin/notifications.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/notifications.js') ?>"></script>