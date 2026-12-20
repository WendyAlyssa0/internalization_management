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

<style>
    /* =====================================================
       NOTIFICATIONS PAGE: clean style (same as Home and Documents)
       Scoped under .np-page: the top bar's bell menu (dashboard.php) uses the same class
       names (.notif-list, .notif-item, .notif-icon), so nothing here is unscoped.
       ===================================================== */
    html body .np-page, html body .np-page * { box-sizing: border-box; }
    html body section.content-card.np-page, html body div.content-card.np-page {
        --np-navy: #0c1f4a; --np-blue: #1d3f93; --np-blue2: #2f62c9; --np-line: #e3e9f3; --np-tint: #eef3fb; --np-muted: #64748b;
        padding: 0 !important; overflow: hidden; background: #fff !important;
        border: 1px solid var(--np-line) !important; border-radius: 16px !important;
        box-shadow: 0 1px 2px rgba(12, 31, 74, .04), 0 8px 24px -18px rgba(12, 31, 74, .25) !important;
    }

    /* Header (white) */
    html body .np-page .np-header { display: flex; align-items: center; justify-content: space-between; gap: 18px; flex-wrap: wrap; padding: 22px 26px; border-bottom: 1px solid #edf1f7; background: #fff; }
    html body .np-page .np-header-left { display: flex; align-items: center; gap: 16px; min-width: 0; }
    html body .np-page .np-header-icon { position: relative; width: 48px; height: 48px; flex: 0 0 48px; display: grid; place-items: center; border-radius: 14px; background: var(--np-tint); color: var(--np-blue); font-size: 1.15rem; }
    html body .np-page .np-header-icon b { position: absolute; top: -6px; right: -8px; min-width: 22px; height: 22px; padding: 0 6px; display: grid; place-items: center; border-radius: 999px; background: #dc2626; color: #fff; font: 800 .7rem var(--font-heading); border: 2px solid #fff; }
    html body .np-page .np-header-icon b[hidden] { display: none; }
    html body .np-page .np-header h2 { margin: 0 0 4px; color: var(--np-navy); font-family: var(--font-heading); font-size: clamp(1.3rem, 2.2vw, 1.6rem); font-weight: 800; }
    html body .np-page .np-header p { margin: 0; color: var(--np-muted); font-size: .9rem; }
    html body .np-page .np-header p strong { color: var(--np-blue); }
    html body .np-page .btn-mark-all { display: inline-flex; align-items: center; gap: 8px; padding: 10px 18px; border-radius: 10px; cursor: pointer; background: var(--np-blue); border: 0; color: #fff; font: 700 .86rem var(--font-heading); transition: background .2s; }
    html body .np-page .btn-mark-all i { color: #f6cf6b; }
    html body .np-page .btn-mark-all:hover:not(:disabled) { background: var(--np-blue2); }
    html body .np-page .btn-mark-all:disabled { background: #e7edf7; color: #94a3b8; cursor: not-allowed; }
    html body .np-page .btn-mark-all:disabled i { color: #94a3b8; }

    html body .np-page .np-body { padding: 20px 26px 24px; }

    /* Filters */
    html body .np-page .np-filters { scroll-margin-top: calc(var(--topbar-h, 72px) + 16px); display: flex; gap: 8px; margin-bottom: 20px; overflow-x: auto; padding: 2px 2px 6px; scrollbar-width: none; }
    html body .np-page .np-filters::-webkit-scrollbar { height: 0; }
    html body .np-page .np-filter-btn { display: inline-flex; align-items: center; gap: 7px; padding: 7px 13px; border-radius: 999px; cursor: pointer; white-space: nowrap; background: #fff; border: 1px solid var(--np-line); color: var(--np-navy); font: 600 .83rem var(--font-body, inherit); transition: background .2s, border-color .2s, color .2s; }
    html body .np-page .np-filter-btn i { color: var(--np-blue); }
    html body .np-page .np-filter-btn:hover { background: var(--np-tint); border-color: #c4d2ec; }
    html body .np-page .np-filter-btn.active { background: var(--np-blue); border-color: var(--np-blue); color: #fff; }
    html body .np-page .np-filter-btn.active i { color: #f6cf6b; }
    html body .np-page .filter-count { min-width: 22px; padding: 1px 7px; border-radius: 999px; background: var(--np-tint); color: var(--np-navy); font-size: .72rem; font-weight: 800; text-align: center; }
    html body .np-page .np-filter-btn.active .filter-count { background: rgba(255, 255, 255, .18); color: #fff; }

    /* Day groups */
    html body .np-page .np-group[hidden] { display: none; }
    html body .np-page .np-group + .np-group { margin-top: 20px; }
    html body .np-page .np-group-title { display: flex; align-items: center; gap: 10px; margin: 0 0 10px; font-size: .72rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--np-muted); }
    html body .np-page .np-group-title::after { content: ""; flex: 1; height: 1px; background: #edf1f7; }

    /* List items */
    html body .np-page .notif-list { display: flex; flex-direction: column; gap: 8px; max-height: none; overflow: visible; padding: 0; }
    html body .np-page .notif-item { position: relative; display: flex; gap: 14px; padding: 14px 16px; border-radius: 12px; cursor: pointer; background: #fff; border: 1px solid #edf1f7; transition: border-color .2s, background .2s; }
    html body .np-page .notif-item:hover { border-color: #d3ddef; background: #fbfcfe; }
    html body .np-page .notif-item:focus-visible { outline: 3px solid #f6cf6b; outline-offset: 2px; }
    html body .np-page .notif-item.unread { background: #f6f9ff; border-color: #d3ddef; }

    html body .np-page .notif-icon { width: 40px; height: 40px; flex: 0 0 40px; display: grid; place-items: center; border-radius: 10px; font-size: 1rem; background: var(--np-tint); color: var(--np-blue); }
    html body .np-page .notif-icon.icon-approval { background: #ecfdf5; color: #047857; }
    html body .np-page .notif-icon.icon-rejected { background: #fef2f2; color: #b91c1c; }
    html body .np-page .notif-icon.icon-announcement, html body .np-page .notif-icon.icon-mobility { background: var(--np-tint); color: var(--np-blue); }
    html body .np-page .notif-icon.icon-reminder { background: #fffbeb; color: #b45309; }

    html body .np-page .notif-content { flex: 1; min-width: 0; }
    html body .np-page .notif-title { margin-bottom: 3px; font-family: var(--font-heading); font-weight: 700; font-size: .95rem; color: var(--np-navy); }
    html body .np-page .notif-item.unread .notif-title { font-weight: 800; }
    html body .np-page .notif-message { margin-bottom: 8px; font-size: .87rem; line-height: 1.55; color: var(--np-muted); overflow-wrap: anywhere; }
    html body .np-page .notif-foot { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    html body .np-page .notif-tag { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px; background: #f8fafd; border: 1px solid #edf1f7; color: var(--np-navy); font-size: .72rem; font-weight: 700; text-transform: none; letter-spacing: 0; }
    html body .np-page .notif-tag i { color: var(--np-blue); font-size: .9em; }
    html body .np-page .notif-open { display: inline-flex; align-items: center; gap: 6px; padding: 4px 12px; border-radius: 8px; text-decoration: none; background: var(--np-blue); color: #fff; font-size: .76rem; font-weight: 700; transition: background .2s; }
    html body .np-page .notif-open i { color: #f6cf6b; }
    html body .np-page .notif-open:hover { background: var(--np-blue2); color: #fff; text-decoration: none; }
    html body .np-page .notif-open:focus-visible { outline: 3px solid #f6cf6b; outline-offset: 2px; }

    html body .np-page .notif-meta { display: flex; flex-direction: column; align-items: flex-end; justify-content: space-between; gap: 10px; flex-shrink: 0; }
    html body .np-page .notif-time { font-size: .74rem; font-weight: 600; color: var(--np-muted); white-space: nowrap; }
    html body .np-page .notif-status-dot { width: 9px; height: 9px; border-radius: 50%; background: transparent; }
    html body .np-page .notif-item.unread .notif-status-dot { background: var(--np-blue2); }

    /* Paging bar (same as User Management) */
    html body .np-page .np-pager { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px; margin-top: 18px; padding-top: 14px; border-top: 1px solid #edf1f7; }
    html body .np-page .np-pager[hidden] { display: none; }
    html body .np-page .np-pager-info { font-size: .8rem; color: var(--np-muted); }
    html body .np-page .np-pager-pages { display: flex; align-items: center; gap: 4px; flex-wrap: wrap; }
    html body .np-page .np-pager-pages button, html body .np-page .np-pager-pages span {
        min-width: 32px; height: 32px; padding: 0 8px; border-radius: 8px; border: 1px solid transparent;
        background: transparent; color: #475569; font: inherit; font-size: .82rem; font-weight: 600;
        display: inline-flex; align-items: center; justify-content: center;
    }
    html body .np-page .np-pager-pages button { cursor: pointer; transition: background .15s, color .15s; }
    html body .np-page .np-pager-pages button:hover:not(:disabled):not(.active) { background: var(--np-tint); color: var(--np-blue); }
    html body .np-page .np-pager-pages button.active { background: var(--np-blue); color: #fff; }
    html body .np-page .np-pager-pages button.arrow { border-color: var(--np-line); background: #fff; }
    html body .np-page .np-pager-pages button:disabled { opacity: .35; cursor: not-allowed; }
    html body .np-page .np-pager-pages button:focus-visible { outline: 3px solid #f6cf6b; outline-offset: 1px; }

    /* Empty states */
    html body .np-page .notif-empty { text-align: center; padding: 40px 20px; border-radius: 14px; background: #f8fafd; border: 1px dashed #cbd5e1; }
    html body .np-page .notif-empty .np-empty-icon { width: 60px; height: 60px; margin: 0 auto 12px; display: grid; place-items: center; border-radius: 14px; font-size: 1.4rem; background: var(--np-tint); color: var(--np-blue); }
    html body .np-page .notif-empty h3 { margin: 0 0 6px; font: 800 1.1rem var(--font-heading); color: var(--np-navy); }
    html body .np-page .notif-empty p { margin: 0; color: var(--np-muted); font-size: .92rem; }
    html body .np-page .notif-empty[hidden] { display: none; }

    @media (max-width: 640px) {
        html body .np-page .np-header { padding: 18px 16px; }
        html body .np-page .btn-mark-all { width: 100%; justify-content: center; }
        html body .np-page .np-body { padding: 16px 14px 20px; }
        html body .np-page .notif-item { padding: 12px; gap: 12px; flex-wrap: wrap; }
        html body .np-page .notif-content { flex-basis: calc(100% - 52px); }
        html body .np-page .notif-meta { flex-direction: row; align-items: center; width: 100%; padding-left: 52px; }
        html body .np-page .np-pager { justify-content: center; }
    }
</style>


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
    const CSRF_TOKEN = <?= json_encode($_SESSION['csrf_token'] ?? '') ?>;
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

        /* Header badge and summary on this page */
        const badge = document.getElementById('npHeaderBadge');
        if (badge) { badge.textContent = counts.unread > 99 ? '99+' : counts.unread; badge.hidden = counts.unread === 0; }
        const summary = document.getElementById('npSummary');
        const strong = summary ? summary.querySelector('strong') : null;
        if (summary && counts.unread === 0) {
            summary.textContent = "You're all caught up.";
        } else if (strong) {
            strong.textContent = counts.unread + ' unread';
        }

        /* Bell in the top bar (dashboard.php) so both stay in step */
        const bellBadge = document.querySelector('.notification-bell .badge');
        if (bellBadge) {
            if (counts.unread === 0) bellBadge.remove();
            else bellBadge.textContent = counts.unread > 9 ? '9+' : counts.unread;
        }
        if (counts.unread === 0) document.querySelector('.notification-bell')?.classList.remove('has-unread');

        /* Unread badge on "Notifications" in the sidebar (sidebar.php) */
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
</script>