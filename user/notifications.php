<?php
require_once __DIR__ . '/../config/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id'])) {
    header('Location: ../public/user_login.php');
    exit();
}

$pdo = db();
$userId = (int)$_SESSION['user_id'];

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

/* =========================
   HANDLE AJAX MARK AS READ
   ========================= */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    $action = $_POST['action'];
    
    // Basic CSRF check
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== ($_SESSION['csrf_token'] ?? '')) {
        echo json_encode(['success' => false, 'message' => 'Invalid session token.']);
        exit;
    }

    try {
        if ($action === 'mark_read' && isset($_POST['id'])) {
            $stmt = $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?");
            $stmt->execute([(int)$_POST['id'], $userId]);
            echo json_encode(['success' => true]);
            exit;
        } 
        
        if ($action === 'mark_all_read') {
            $stmt = $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ?");
            $stmt->execute([$userId]);
            echo json_encode(['success' => true]);
            exit;
        }
    } catch (PDOException $e) {
        echo json_encode(['success' => false, 'message' => 'Database error.']);
        exit;
    }
}

/* =========================
   FETCH NOTIFICATIONS
   ========================= */
/* Applicant notifications only ('system' rows are staff messages). Newest first. */
$stmt = $pdo->prepare("
    SELECT *
    FROM notifications
    WHERE user_id = ?
      AND type IN ('application', 'approval', 'rejected', 'document', 'reminder', 'announcement', 'mobility')
    ORDER BY created_at DESC, id DESC
    LIMIT 100
");
$stmt->execute([$userId]);
$notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);

/*
 * Categories shown as filters:
 *   decisions     application approval or rejection (and review updates)
 *   requirements  missing or incomplete requirements, deadlines and reminders
 *   reviews       document / form review results
 *   announcements program announcements and invitations
 *   mobility      traveling, completed, travel details
 */
$categoryOf = static function (array $n): string {
    return match ($n['type']) {
        'application', 'approval', 'rejected' => 'decisions',
        'document'     => 'reviews',
        'announcement' => 'announcements',
        'mobility'     => 'mobility',
        default        => 'requirements',
    };
};
$tagLabels = [
    'decisions'     => 'Application decisions',
    'requirements'  => 'Requirements & deadlines',
    'reviews'       => 'Document reviews',
    'announcements' => 'Announcements & invitations',
    'mobility'      => 'Mobility updates',
];
$filterIcons = [
    'decisions'     => 'fa-file-circle-check',
    'requirements'  => 'fa-list-check',
    'reviews'       => 'fa-file-shield',
    'announcements' => 'fa-bullhorn',
    'mobility'      => 'fa-plane-departure',
];

/* Counts */
$totalCount  = count($notifications);
$unreadCount = 0;
$typeCounts  = array_fill_keys(array_keys($tagLabels), 0);
foreach ($notifications as $n) {
    if (!$n['is_read']) $unreadCount++;
    $typeCounts[$categoryOf($n)]++;
}

/* Icon per notification: [icon, colour modifier] */
$iconFor = static function (array $n): array {
    $t = (string)$n['title'];
    return match ($n['type']) {
        'approval'     => ['fa-check-circle', 'approval'],
        'rejected'     => ['fa-times-circle', 'rejected'],
        'application'  => ['fa-file-lines', ''],
        'document'     => str_contains($t, 'Approved') ? ['fa-file-circle-check', 'approval'] : ['fa-file-circle-exclamation', 'rejected'],
        'announcement' => str_starts_with($t, 'Invitation') ? ['fa-envelope-open-text', 'announcement'] : ['fa-bullhorn', 'announcement'],
        'mobility'     => ['fa-plane', 'mobility'],
        default        => str_contains($t, 'Deadline') || str_contains($t, 'Soon') ? ['fa-calendar-day', 'reminder'] : ['fa-clock', 'reminder'],
    };
};

/* "Open" target for notifications without a stored link (e.g. older rows) */
$fallbackLink = static function (array $n): ?string {
    return match ($n['type']) {
        'approval', 'rejected', 'application' => '?page=my_applications',
        'document' => '?page=documents',
        'mobility' => '?page=travel_information',
        default    => null,
    };
};
/* Group by day for the list headings: Today, Yesterday, This week, Earlier */
$dayGroup = static function (array $n): string {
    $ts = strtotime((string)$n['created_at']);
    if ($ts === false) return 'Earlier';
    $d = (int)floor((strtotime('today') - strtotime(date('Y-m-d', $ts))) / 86400);
    return match (true) {
        $d <= 0 => 'Today',
        $d === 1 => 'Yesterday',
        $d < 7  => 'This week',
        default => 'Earlier',
    };
};
$grouped = [];
foreach ($notifications as $n) {
    $grouped[$dayGroup($n)][] = $n;
}
?>

<link rel="stylesheet" href="../asset/css/user/notifications.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/notifications.css') ?>">


<div class="content-card np-page">
    <div class="np-header">
        <div class="np-header-left">
            <div class="np-header-icon" aria-hidden="true">
                <i class="fa-solid fa-bell"></i>
                <b id="npHeaderBadge" <?= $unreadCount === 0 ? 'hidden' : '' ?>><?= $unreadCount > 99 ? '99+' : $unreadCount ?></b>
            </div>
            <div>
                <h2>Notifications</h2>
                <p id="npSummary">
                    <?php if ($unreadCount > 0): ?>
                        You have <strong><?= $unreadCount ?> unread</strong> of <?= $totalCount ?>. <?= h(site_text('portal_intro_notifications')) ?>
                    <?php else: ?>
                        You're all caught up. <?= h(site_text('portal_intro_notifications')) ?>
                    <?php endif; ?>
                </p>
            </div>
        </div>
        <button type="button" class="btn-mark-all" id="markAllBtn" onclick="markAllRead()" <?= $unreadCount === 0 ? 'disabled' : '' ?>>
            <i class="fa-solid fa-check-double" aria-hidden="true"></i> Mark all as read
        </button>
    </div>

    <div class="np-body">
        <?php if (!empty($notifications)): ?>
        <div class="np-filters" role="group" aria-label="Filter notifications">
            <button type="button" class="np-filter-btn active" data-filter="all" aria-pressed="true" onclick="filter('all', this)">
                <i class="fa-solid fa-layer-group" aria-hidden="true"></i> All <span class="filter-count"><?= $totalCount ?></span>
            </button>
            <button type="button" class="np-filter-btn" data-filter="unread" aria-pressed="false" onclick="filter('unread', this)">
                <i class="fa-solid fa-envelope" aria-hidden="true"></i> Unread <span class="filter-count"><?= $unreadCount ?></span>
            </button>
            <?php foreach ($tagLabels as $key => $label):
                if ((int)$typeCounts[$key] === 0) continue;   // hide empty categories ?>
                <button type="button" class="np-filter-btn" data-filter="<?= h($key) ?>" aria-pressed="false" onclick="filter('<?= h($key) ?>', this)">
                    <i class="fa-solid <?= h($filterIcons[$key]) ?>" aria-hidden="true"></i> <?= h($label) ?> <span class="filter-count"><?= (int)$typeCounts[$key] ?></span>
                </button>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <div id="notifList">
            <?php if (!empty($notifications)): ?>
                <?php foreach ($grouped as $groupLabel => $items): ?>
                <section class="np-group" aria-label="<?= h($groupLabel) ?>">
                    <h3 class="np-group-title"><?= h($groupLabel) ?></h3>
                    <div class="notif-list">
                    <?php foreach ($items as $n):
                        [$icon, $mod] = $iconFor($n);
                        $cat      = $categoryOf($n);
                        $tagLabel = $tagLabels[$cat];
                        $isUnread = !$n['is_read'];
                        $hasLink  = !empty($n['link']) || $fallbackLink($n) !== null;
                        $openHref = !empty($n['link']) ? '?page=notifications&open=' . (int)$n['id'] : $fallbackLink($n);
                        $when     = strtotime((string)$n['created_at']);
                    ?>
                    <div class="notif-item <?= $isUnread ? 'unread' : '' ?>"
                         data-id="<?= (int)$n['id'] ?>"
                         data-type="<?= h($cat) ?>"
                         data-read="<?= $isUnread ? 'unread' : 'read' ?>"
                         tabindex="0"
                         aria-label="<?= $isUnread ? 'Unread: ' : '' ?><?= h($n['title']) ?>"
                         onclick="markRead(this)"
                         onkeydown="if (event.target === this && (event.key === 'Enter' || event.key === ' ')) { event.preventDefault(); markRead(this); }">

                        <div class="notif-icon <?= $mod ? 'icon-' . h($mod) : '' ?>" aria-hidden="true">
                            <i class="fa-solid <?= h($icon) ?>"></i>
                        </div>

                        <div class="notif-content">
                            <div class="notif-title"><?= h($n['title']) ?></div>
                            <div class="notif-message"><?= h($n['message']) ?></div>
                            <div class="notif-foot">
                                <span class="notif-tag"><i class="fa-solid <?= h($filterIcons[$cat]) ?>" aria-hidden="true"></i> <?= h($tagLabel) ?></span>
                                <?php if ($hasLink): ?>
                                    <a class="notif-open" href="<?= h($openHref) ?>" onclick="event.stopPropagation()">
                                        <?= $cat === 'announcements' && str_starts_with((string)$n['title'], 'Announcement') ? 'Read announcement' : 'Open' ?> <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
                                    </a>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="notif-meta">
                            <time class="notif-time" datetime="<?= $when ? h(date('c', $when)) : '' ?>"><?= $when ? h(date('M d, g:i A', $when)) : '' ?></time>
                            <span class="notif-status-dot" aria-hidden="true"></span>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    </div>
                </section>
                <?php endforeach; ?>

                <!-- Paging (10 per page). Built by the script below; hidden when one page is enough. -->
                <nav class="np-pager" id="npPager" aria-label="Notification pages" hidden></nav>

                <!-- Shown by the filter script when a filter has no matches -->
                <div class="notif-empty" id="npNoMatch" hidden>
                    <div class="np-empty-icon" aria-hidden="true"><i class="fa-regular fa-envelope-open"></i></div>
                    <h3>Nothing here</h3>
                    <p>No notifications match this filter.</p>
                </div>
            <?php else: ?>
                <div class="notif-empty">
                    <div class="np-empty-icon" aria-hidden="true"><i class="fa-regular fa-bell-slash"></i></div>
                    <h3>No notifications yet</h3>
                    <p>You're all caught up. New alerts will appear here.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
window.NOTIFICATIONS_DATA = {
    CSRF_TOKEN: <?= json_encode($_SESSION['csrf_token'] ?? '') ?>,
};
</script>
<script src="../asset/js/user/notifications.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/user/notifications.js') ?>"></script>