<?php
require_once __DIR__ . '/admin_staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/../config/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id'])) {
    header('Location: ../public/admin_login.php');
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
    'application'  => ['fa-clipboard-check', 'Application', 'is-blue'],
    'approval'     => ['fa-circle-check',    'Approval',    'is-green'],
    'document'     => ['fa-file-circle-exclamation',      'Document',    'is-amber'],
    'reminder'     => ['fa-clock',           'Reminder',    'is-purple'],
    'announcement' => ['fa-bullhorn',    'Announcement','is-gold'],
    'default'      => ['fa-bell',            'Notification','is-slate'],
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
    'all'          => ['All', 'fa-inbox'],
    'unread'       => ['Unread', 'fa-circle'],
    'application'  => ['Applications', 'fa-clipboard-check'],
    'approval'     => ['Approvals', 'fa-circle-check'],
    'document'     => ['Documents', 'fa-file-circle-exclamation'],
    'reminder'     => ['Reminders', 'fa-clock'],
    'announcement' => ['Announcements', 'fa-bullhorn'],
];
?>

<link rel="stylesheet" href="../asset/css/admin/admin_notifications.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/admin_notifications.css') ?>">

<div class="content nt-page apps-page">
    <?= adminBanner((int)($counts['unread'] ?? 0) . ' unread', ['Your', 'notifications'], 'Open one to go to the page it is about.') ?>

    <?php if ($loadError): ?>
        <div class="nt-error" role="alert"><i class="fa-solid fa-circle-exclamation"></i> <?= h($loadError) ?></div>
    <?php endif; ?>

    <div class="review-hint" hidden role="note" aria-label="Notification summary">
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
        <button type="button" class="apps-btn is-light" id="ntSort" title="Change the order"><i class="fa-solid fa-arrow-down-wide-short"></i> <span>Newest first</span></button>
        <button type="button" class="apps-btn" id="ntMarkAll" <?= $counts['unread'] ? '' : 'disabled' ?>><i class="fa fa-check-double"></i> Mark all as read</button>
        <button type="button" class="apps-btn is-light" id="ntClearAll" style="color:#b91c1c" <?= $counts['all'] ? '' : 'disabled' ?>><i class="fa fa-trash"></i> Clear all</button>
    </div>

    <div class="nt-card">
        <div class="nt-bulk">
            <label><input type="checkbox" id="ntSelectAll"> Select all shown</label>
            <div class="nt-bulk-actions" id="ntBulk">
                <span class="nt-bulk-count" id="ntBulkCount"></span>
                <button type="button" class="nt-btn" id="ntBulkRead"><i class="fa-solid fa-check"></i> Mark as read</button>
                <button type="button" class="nt-btn is-danger" id="ntBulkDelete"><i class="fa-solid fa-trash"></i> Delete</button>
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
                <span class="nt-type <?= h($tone) ?>" title="<?= h($label) ?>"><i class="fa-solid <?= h($icon) ?>"></i></span>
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
                        <button type="button" class="nt-icon read" data-act="read" title="Mark as read" aria-label="Mark as read"><i class="fa-solid fa-check"></i></button>
                        <button type="button" class="nt-icon del" data-act="delete" title="Delete" aria-label="Delete"><i class="fa-solid fa-trash"></i></button>
                    </div>
                </div>
            </li>
            <?php endforeach; ?>
        </ul>

        <div class="nt-empty" id="ntEmpty" <?= $notifications ? 'hidden' : '' ?>>
            <i class="fa-solid fa-bell-slash"></i>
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
<script src="../asset/js/admin/admin_notifications.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/admin_notifications.js') ?>"></script>