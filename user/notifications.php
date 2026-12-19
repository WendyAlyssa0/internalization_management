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
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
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
       NOTIFICATIONS PAGE
       Everything is scoped under .np-page: the top bar's bell menu (dashboard.php) uses the
       same class names (.notif-list, .notif-item, .notif-icon), and unscoped rules here were
       restyling that menu while its 320px height limit was squeezing this list.
       Colours: navy #0c1f4a, PSU blue #1d3f93, gold #f0b429.
       ===================================================== */
    .content-card.np-page {
        --np-navy: #0c1f4a; --np-mid: #12296b; --np-blue: #1d3f93;
        --np-gold: #f0b429; --np-gold-light: #f6cf6b; --np-gold-deep: #b98512;
        --np-tint: #f3f6fc; --np-line: var(--border-light, #e2e8f0); --np-muted: var(--text-muted, #475569);
        padding: 0; overflow: hidden; border-top: 0;
    }

    /* ---------- Header banner ---------- */
    .np-page .np-header {
        position: relative; overflow: hidden;
        display: flex; align-items: center; justify-content: space-between; gap: 20px; flex-wrap: wrap;
        padding: 30px 32px 34px; color: #fff;
        background:
            radial-gradient(520px 300px at 100% 0%, rgba(240, 180, 41, .18), transparent 60%),
            radial-gradient(480px 380px at 0% 100%, rgba(29, 63, 147, .6), transparent 70%),
            linear-gradient(160deg, var(--np-navy) 0%, var(--np-mid) 55%, var(--np-blue) 120%);
    }
    .np-page .np-header::after { content: ""; position: absolute; left: 0; right: 0; bottom: 0; height: 5px; background: linear-gradient(90deg, var(--np-gold), var(--np-gold-deep)); }
    .np-page .np-header-left { display: flex; align-items: center; gap: 16px; min-width: 0; }
    .np-page .np-header-icon {
        position: relative; width: 58px; height: 58px; flex: 0 0 58px; display: grid; place-items: center; border-radius: 50%;
        background: var(--np-gold); color: var(--np-navy); font-size: 1.4rem;
        box-shadow: 0 0 0 6px rgba(240, 180, 41, .18), 0 10px 22px -8px rgba(240, 180, 41, .7);
    }
    .np-page .np-header-icon b {
        position: absolute; top: -4px; right: -6px; min-width: 22px; height: 22px; padding: 0 6px; display: grid; place-items: center;
        border-radius: 999px; background: #dc2626; color: #fff; font: 800 .7rem var(--font-heading); border: 2px solid #fff;
    }
    .np-page .np-header h2 { margin: 0 0 4px; color: #fff; font-family: var(--font-heading); font-size: clamp(1.5rem, 2.4vw, 1.9rem); font-weight: 800; letter-spacing: -.02em; }
    .np-page .np-header p { margin: 0; color: rgba(255, 255, 255, .82); }
    .np-page .np-header p strong { color: var(--np-gold-light); }
    .np-page .btn-mark-all {
        display: inline-flex; align-items: center; gap: 8px; padding: 11px 20px; border-radius: 10px; cursor: pointer;
        background: rgba(255, 255, 255, .1); border: 1px solid rgba(255, 255, 255, .3); color: #fff;
        font: 700 .86rem var(--font-heading); transition: background .2s, border-color .2s;
    }
    .np-page .btn-mark-all i { color: var(--np-gold); }
    .np-page .btn-mark-all:hover:not(:disabled) { background: rgba(255, 255, 255, .2); border-color: #fff; }
    .np-page .btn-mark-all:disabled { opacity: .5; cursor: not-allowed; }

    .np-page .np-body { padding: 22px 28px 28px; }

    /* ---------- Filters ---------- */
    .np-page .np-filters { display: flex; gap: 8px; margin-bottom: 22px; overflow-x: auto; padding: 2px 2px 8px; scrollbar-width: none; }
    .np-page .np-filters::-webkit-scrollbar { height: 0; }
    .np-page .np-filter-btn {
        display: inline-flex; align-items: center; gap: 8px; padding: 8px 14px; border-radius: 999px; cursor: pointer; white-space: nowrap;
        background: var(--np-tint); border: 1px solid #e3e9f5; color: var(--np-muted); font: 600 .84rem var(--font-body, inherit);
        transition: background .2s, color .2s, border-color .2s;
    }
    .np-page .np-filter-btn i { color: var(--np-gold-deep); }
    .np-page .np-filter-btn:hover { color: var(--np-navy); border-color: #c9d6f2; background: #eef2fb; }
    .np-page .np-filter-btn.active { background: linear-gradient(135deg, var(--np-navy), var(--np-blue)); color: #fff; border-color: transparent; box-shadow: 0 8px 18px -10px rgba(12, 31, 74, .8); }
    .np-page .np-filter-btn.active i { color: var(--np-gold); }
    .np-page .filter-count { min-width: 22px; padding: 1px 8px; border-radius: 999px; background: #fff; color: var(--np-navy); font-size: .72rem; font-weight: 800; text-align: center; }
    .np-page .np-filter-btn.active .filter-count { background: var(--np-gold); color: var(--np-navy); }

    /* ---------- Day groups ---------- */
    .np-page .np-group + .np-group { margin-top: 22px; }
    .np-page .np-group-title {
        display: flex; align-items: center; gap: 10px; margin: 0 0 10px;
        font-size: .7rem; font-weight: 800; letter-spacing: .12em; text-transform: uppercase; color: var(--np-gold-deep);
    }
    .np-page .np-group-title::after { content: ""; flex: 1; height: 1px; background: var(--np-line); }

    /* ---------- List items ---------- */
    .np-page .notif-list { display: flex; flex-direction: column; gap: 10px; max-height: none; overflow: visible; padding: 0; }
    .np-page .notif-item {
        position: relative; display: flex; gap: 16px; padding: 16px 18px 16px 20px; border-radius: 14px; cursor: pointer;
        background: #fff; border: 1px solid var(--np-line); overflow: hidden;
        box-shadow: 0 1px 2px rgba(12, 31, 74, .04), 0 10px 24px -22px rgba(12, 31, 74, .35);
        transition: border-color .2s, box-shadow .2s, transform .2s, background .2s;
    }
    .np-page .notif-item::before { content: ""; position: absolute; left: 0; top: 0; bottom: 0; width: 4px; background: transparent; }
    .np-page .notif-item:hover { border-color: #d5def0; transform: translateY(-1px); box-shadow: 0 16px 32px -20px rgba(12, 31, 74, .4); }
    .np-page .notif-item:focus-visible { outline: 3px solid var(--np-gold); outline-offset: 2px; }
    .np-page .notif-item.unread { background: #fffdf5; border-color: #f6e3a8; border-left: 1px solid #f6e3a8; }
    .np-page .notif-item.unread::before { background: var(--np-gold); }

    .np-page .notif-icon {
        width: 44px; height: 44px; flex: 0 0 44px; display: grid; place-items: center; border-radius: 50%; font-size: 1.05rem;
        background: linear-gradient(135deg, var(--np-navy), var(--np-blue)); color: var(--np-gold);
    }
    .np-page .notif-icon.icon-approval     { background: #ecfdf5; color: #047857; box-shadow: inset 0 0 0 1px #a7f3d0; }
    .np-page .notif-icon.icon-rejected     { background: #fef2f2; color: #b91c1c; box-shadow: inset 0 0 0 1px #fecaca; }
    .np-page .notif-icon.icon-announcement { background: #eef2fb; color: var(--np-blue); box-shadow: inset 0 0 0 1px #c9d6f2; }
    .np-page .notif-icon.icon-reminder     { background: #fffbeb; color: var(--np-gold-deep); box-shadow: inset 0 0 0 1px #fde68a; }
    .np-page .notif-icon.icon-mobility     { background: linear-gradient(135deg, var(--np-navy), var(--np-blue)); color: var(--np-gold); }

    .np-page .notif-content { flex: 1; min-width: 0; }
    .np-page .notif-title { margin-bottom: 4px; font-family: var(--font-heading); font-weight: 700; font-size: .98rem; color: var(--np-navy); }
    .np-page .notif-item.unread .notif-title { font-weight: 800; }
    .np-page .notif-message { margin-bottom: 10px; font-size: .88rem; line-height: 1.55; color: var(--np-muted); overflow-wrap: anywhere; }
    .np-page .notif-foot { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .np-page .notif-tag {
        display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px;
        background: var(--np-tint); border: 1px solid #e3e9f5; color: var(--np-navy);
        font-size: .72rem; font-weight: 700; text-transform: none; letter-spacing: 0;
    }
    .np-page .notif-tag i { color: var(--np-gold-deep); font-size: .9em; }
    .np-page .notif-open {
        display: inline-flex; align-items: center; gap: 6px; padding: 4px 12px; border-radius: 999px; text-decoration: none;
        background: var(--np-navy); color: #fff; font-size: .76rem; font-weight: 700; transition: background .2s;
    }
    .np-page .notif-open i { color: var(--np-gold); transition: transform .2s; }
    .np-page .notif-open:hover { background: var(--np-blue); color: #fff; text-decoration: none; }
    .np-page .notif-open:hover i { transform: translateX(2px); }
    .np-page .notif-open:focus-visible { outline: 3px solid var(--np-gold); outline-offset: 2px; }

    .np-page .notif-meta { display: flex; flex-direction: column; align-items: flex-end; justify-content: space-between; gap: 10px; flex-shrink: 0; }
    .np-page .notif-time { font-size: .74rem; font-weight: 600; color: #64748b; white-space: nowrap; }
    .np-page .notif-status-dot { width: 10px; height: 10px; border-radius: 50%; background: transparent; transition: background .2s; }
    .np-page .notif-item.unread .notif-status-dot { background: var(--np-gold); box-shadow: 0 0 0 4px rgba(240, 180, 41, .2); }

    /* ---------- Empty states ---------- */
    .np-page .notif-empty { text-align: center; padding: 48px 20px; border-radius: 16px; background: var(--np-tint); border: 2px dashed #cbd5e1; }
    .np-page .notif-empty .np-empty-icon {
        width: 68px; height: 68px; margin: 0 auto 14px; display: grid; place-items: center; border-radius: 50%; font-size: 1.6rem;
        background: linear-gradient(135deg, var(--np-navy), var(--np-blue)); color: var(--np-gold); box-shadow: 0 0 0 8px rgba(240, 180, 41, .14);
    }
    .np-page .notif-empty h3 { margin: 0 0 6px; font: 800 1.15rem var(--font-heading); color: var(--np-navy); }
    .np-page .notif-empty p { margin: 0; color: var(--np-muted); font-size: .92rem; }
    .np-page .notif-empty[hidden] { display: none; }

    @media (max-width: 640px) {
        .np-page .np-header { padding: 22px 20px 26px; }
        .np-page .btn-mark-all { width: 100%; justify-content: center; }
        .np-page .np-body { padding: 18px 14px 22px; }
        .np-page .notif-item { padding: 14px; gap: 12px; flex-wrap: wrap; }
        .np-page .notif-icon { width: 38px; height: 38px; flex-basis: 38px; font-size: .95rem; }
        .np-page .notif-content { flex-basis: calc(100% - 50px); }
        .np-page .notif-meta { flex-direction: row; align-items: center; width: 100%; padding-left: 50px; }
    }
    @media (prefers-reduced-motion: reduce) {
        .np-page .notif-item, .np-page .notif-open i { transition: none; }
        .np-page .notif-item:hover { transform: none; }
    }
</style>

<?php /* Same blue as the public website and sign-in pages: #2f62c9 → #1d3f93, gold #f0b429. Scoped to .np-page. */ ?>
<style>
    .content-card.np-page { --np-grad: linear-gradient(160deg, #2f62c9, #1d3f93); --np-tint: #eef3fb; border-radius: 18px; border: 1px solid #d3ddef; }
    .np-page .np-header {
        background:
            radial-gradient(420px 260px at 100% 0%, rgba(240, 180, 41, .26), transparent 62%),
            radial-gradient(rgba(255, 255, 255, .10) 1px, transparent 1px) 0 0 / 20px 20px,
            linear-gradient(160deg, #2f62c9 0%, #1d3f93 70%, #17306b 100%);
    }
    .np-page .np-header::before {
        content: ""; position: absolute; right: -60px; top: -80px; width: 230px; height: 230px; border-radius: 50%;
        border: 2px dashed rgba(240, 180, 41, .45); animation: npSpin 40s linear infinite; pointer-events: none;
    }
    .np-page .np-header > * { position: relative; z-index: 1; }
    .np-page .np-header::after { height: 4px; background: linear-gradient(90deg, #f0b429, #f6cf6b, #f0b429); background-size: 200% 100%; animation: npFlow 6s linear infinite; }
    .np-page .np-header-icon i { animation: npRing 3.2s ease-in-out infinite; transform-origin: 50% 10%; }
    .np-page .np-header-icon::after { content: ""; position: absolute; inset: 0; border-radius: 50%; animation: npWave 2.6s ease-out infinite; }
    .np-page .np-header-icon b { animation: npPop 2.4s ease-in-out infinite; }
    .np-page .btn-mark-all { border-radius: 999px; position: relative; overflow: hidden; }
    .np-page .btn-mark-all::after { content: ""; position: absolute; top: 0; left: -60%; width: 40%; height: 100%; background: linear-gradient(100deg, transparent, rgba(255,255,255,.35), transparent); transform: skewX(-18deg); transition: left .6s; }
    .np-page .btn-mark-all:hover:not(:disabled)::after { left: 120%; }

    .np-page .np-filter-btn { background: var(--np-tint); border-color: #d3ddef; }
    .np-page .np-filter-btn:hover { background: #e4ecf9; color: #1d3f93; }
    .np-page .np-filter-btn.active { background: var(--np-grad); box-shadow: 0 8px 18px -10px rgba(29, 63, 147, .8); }
    .np-page .np-group-title { color: #1d3f93; }
    .np-page .np-group-title::before { content: ""; width: 8px; height: 8px; border-radius: 50%; background: #f0b429; box-shadow: 0 0 0 3px rgba(240, 180, 41, .25); }

    .np-page .notif-icon, .np-page .notif-icon.icon-mobility, .np-page .notif-empty .np-empty-icon { background: var(--np-grad); }
    .np-page .notif-icon.icon-announcement { background: var(--np-tint); color: #1d3f93; box-shadow: inset 0 0 0 1px #d3ddef; }
    .np-page .notif-item { animation: npIn .45s ease both; }
    .np-page .notif-list .notif-item:nth-child(2) { animation-delay: .05s; }
    .np-page .notif-list .notif-item:nth-child(3) { animation-delay: .1s; }
    .np-page .notif-list .notif-item:nth-child(4) { animation-delay: .15s; }
    .np-page .notif-list .notif-item:nth-child(n+5) { animation-delay: .2s; }
    .np-page .notif-item:hover { border-color: #b9c9ea; transform: translateY(-2px); }
    .np-page .notif-item:hover .notif-icon { transform: scale(1.06) rotate(-4deg); }
    .np-page .notif-icon { transition: transform .2s; }
    .np-page .notif-item.unread::before { background: linear-gradient(180deg, #f0b429, #f6cf6b); }
    .np-page .notif-item.unread .notif-status-dot { animation: npDot 2s ease-out infinite; }
    .np-page .notif-tag { background: var(--np-tint); border-color: #d3ddef; color: #1d3f93; }
    .np-page .notif-open { background: var(--np-grad); }
    .np-page .notif-open:hover { background: linear-gradient(160deg, #3a70d8, #1d3f93); }
    .np-page .notif-empty { background: var(--np-tint); border-color: #c4d2ec; }

    @keyframes npSpin { to { transform: rotate(360deg); } }
    @keyframes npFlow { to { background-position: -200% 0; } }
    @keyframes npRing { 0%, 80%, 100% { transform: rotate(0); } 84% { transform: rotate(16deg); } 88% { transform: rotate(-14deg); } 92% { transform: rotate(9deg); } 96% { transform: rotate(-4deg); } }
    @keyframes npWave { 0% { box-shadow: 0 0 0 0 rgba(240, 180, 41, .5); } 80%, 100% { box-shadow: 0 0 0 16px rgba(240, 180, 41, 0); } }
    @keyframes npPop  { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.12); } }
    @keyframes npDot  { 0% { box-shadow: 0 0 0 0 rgba(240, 180, 41, .55); } 80%, 100% { box-shadow: 0 0 0 8px rgba(240, 180, 41, 0); } }
    @keyframes npIn   { from { opacity: 0; translate: 0 8px; } to { opacity: 1; translate: 0 0; } }
    @media (prefers-reduced-motion: reduce) {
        .np-page .np-header::before, .np-page .np-header::after, .np-page .np-header-icon i, .np-page .np-header-icon::after,
        .np-page .np-header-icon b, .np-page .notif-item, .np-page .notif-item.unread .notif-status-dot { animation: none; }
        .np-page .notif-item:hover .notif-icon { transform: none; }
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

        if (currentFilter === 'unread') applyFilter('unread');
    }

    function applyFilter(type) {
        let shown = 0;
        document.querySelectorAll('.np-page .notif-item').forEach(el => {
            let show = type === 'all' || (type === 'unread' ? el.dataset.read === 'unread' : el.dataset.type === type);
            el.style.display = show ? '' : 'none';
            if (show) shown++;
        });
        /* Hide day headings with nothing left under them */
        document.querySelectorAll('.np-page .np-group').forEach(g => {
            const any = Array.from(g.querySelectorAll('.notif-item')).some(el => el.style.display !== 'none');
            g.hidden = !any;
        });
        const empty = document.getElementById('npNoMatch');
        if (empty) empty.hidden = shown > 0;
    }

    function filter(type, btn) {
        currentFilter = type;
        applyFilter(type);
        document.querySelectorAll('.np-filter-btn').forEach(b => { b.classList.remove('active'); b.setAttribute('aria-pressed', 'false'); });
        btn.classList.add('active');
        btn.setAttribute('aria-pressed', 'true');
    }
</script>