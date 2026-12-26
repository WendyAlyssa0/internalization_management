<?php ob_start();
require_once __DIR__ . '/admin_staff_guard.php'; // user portal boundary: admin portal staff only

require_once __DIR__ . '/../config/auth_middleware.php';
require_once __DIR__ . '/admin_role_helpers.php';
require_once __DIR__ . '/admin_module_map.php';

/*
 * Use requireLogin() instead of requireAdmin() so that
 * Coordinators, OVPLIA Staff, Approvers, and Admins can all
 * reach the dashboard shell. Each individual page enforces
 * its own RBAC (e.g. canManagePartners(), isApprover(), etc.).
 */
requireLogin();

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$page = (string)($_GET['page'] ?? 'home');

/* =========================
   VALID PAGES (whitelist)
========================= */
$validPages = [
    'home', 'reports',

    // Master Data
    'countries_addresses', 'partners', 'agreement_types', 'program_category', 'degree_programs',

    // Program Management
    'programs', 'forms', 'program_requirements', 'travel_requirements',

    // Applications
    'applications', 'documents',

    // Student Mobility
    'inbound_students', 'outbound_students', 'student_management', 'approved_students', 'travel_information', 'activity_reports',

    // Communication
    'notifications', 'announcements',

    // Website & Portal Content
    'site_content', 'office_role', 'website_content',

    // Administration
    'users', 'audit_trail', 'settings',
];

// Enforce whitelist ONCE, before any require.
if (!in_array($page, $validPages, true)) {
    http_response_code(404);
    $page = 'home';
}

/* =========================
   POST HANDLERS (AJAX)
========================= */
$ajaxPages = [
    'countries_addresses', 'program_category', 'agreement_types', 'degree_programs',
    'partners', 'programs', 'requirements', 'forms', 'users',
    'program_requirements', 'site_content',
];

/* A background (fetch / XHR) save from ANY valid page also gets only that page's reply.
   travel_requirements was missing from the list above, so its saves got the whole
   dashboard HTML back, which the page's script shows as an error. */
$isAjaxPost = $_SERVER['REQUEST_METHOD'] === 'POST' && (
    strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
    || str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')
    || str_contains(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json')
    || isset($_GET['ajax'])
);
$ajaxPages[] = 'travel_requirements';

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && (in_array($page, $ajaxPages, true) || ($isAjaxPost && $page !== 'home'))
    && is_file(__DIR__ . '/admin_' . $page . '.php')) {
    require __DIR__ . '/admin_' . $page . '.php';
    exit;
}

/* =========================
   NOTIFICATION BELL
   The staff member's own notifications (same table as the Notifications page).
   ?page=notifications&open=ID marks one read and goes to the admin page it points to.
========================= */
require_once __DIR__ . '/../config/db.php';
$bellUser = (int)($_SESSION['user_id'] ?? 0);
$bellItems = [];
$bellUnread = 0;
try {
    $bellPdo = db();
    $bellHasLink = (bool)$bellPdo->query("SHOW COLUMNS FROM notifications LIKE 'link'")->fetchColumn();
    if ($page === 'notifications' && isset($_GET['open'])) {
        $openId = (int)$_GET['open'];
        $bellPdo->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?")->execute([$openId, $bellUser]);
        $target = '?page=notifications';
        if ($bellHasLink) {
            $st = $bellPdo->prepare("SELECT link FROM notifications WHERE id = ? AND user_id = ?");
            $st->execute([$openId, $bellUser]);
            $link = (string)$st->fetchColumn();
            // only admin pages from the whitelist
            if (preg_match('~^\?page=([a-z_]+)[A-Za-z0-9_=&%.\-]*(#[A-Za-z0-9_\-]+)?$~', $link, $m) && in_array($m[1], $validPages, true)) {
                $target = $link;
            }
        }
        header('Location: admin_dashboard.php' . $target);
        exit;
    }
    $st = $bellPdo->prepare("SELECT id, type, title, message, is_read, created_at FROM notifications WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 5");
    $st->execute([$bellUser]);
    $bellItems = $st->fetchAll(PDO::FETCH_ASSOC);
    $st = $bellPdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
    $st->execute([$bellUser]);
    $bellUnread = (int)$st->fetchColumn();
} catch (Throwable $e) {
    error_log('admin bell: ' . $e->getMessage());
}
$bellIcon = static fn(string $t): string => match ($t) {
    'approval' => 'fa-circle-check', 'rejected' => 'fa-circle-xmark', 'document' => 'fa-file-circle-exclamation',
    'reminder' => 'fa-bell', 'announcement' => 'fa-bullhorn', default => 'fa-circle-info',
};

/* =========================
   USER CONTEXT
========================= */
$firstName = $_SESSION['first_name'] ?? 'Administrator';
$lastName  = $_SESSION['last_name']  ?? '';
$role      = strtolower(trim((string)($_SESSION['user_role'] ?? '')));
$role      = str_replace('_', ' ', $role);
$fullName  = trim("$firstName $lastName");

// Avatar initials (first + last name) and a readable role label
$initials = strtoupper(mb_substr($firstName, 0, 1) . mb_substr($lastName, 0, 1));
if ($initials === '') $initials = 'U';
$roleLabels = [
    'admin'       => 'Admin',
    'super admin' => 'Super Admin',
    'administrator' => 'Administrator',
    'coordinator' => 'Coordinator',
    'campus coordinator' => 'Campus Coordinator',
    'ovplia staff' => 'OVPLIA Staff',
    'approver'    => 'Approver',
];
$roleLabel = $roleLabels[$role] ?? ucwords($role);

/* Top bar: the current page's name and icon */
$adminPageMeta = [
    'home' => ['Dashboard', 'fa-house'], 'reports' => ['Reports', 'fa-chart-column'],
    'countries' => ['Countries', 'fa-earth-asia'], 'countries_addresses' => ['Countries & Addresses', 'fa-location-dot'],
    'partners' => ['Partner Institutions', 'fa-handshake'], 'agreement_types' => ['Agreement Types', 'fa-file-contract'],
    'program_category' => ['Program Categories', 'fa-tags'], 'degree_programs' => ['Degree Programs', 'fa-graduation-cap'],
    'programs' => ['Programs', 'fa-globe'], 'requirements' => ['Requirements', 'fa-list-check'], 'forms' => ['Forms', 'fa-file-signature'],
    'program_requirements' => ['Program Requirements', 'fa-clipboard-list'], 'travel_requirements' => ['Travel Requirements', 'fa-suitcase-rolling'],
    'applications' => ['Applications', 'fa-file-lines'], 'documents' => ['Documents', 'fa-folder-open'],
    'inbound_students' => ['Inbound Participants', 'fa-plane-arrival'], 'outbound_students' => ['Outbound Participants', 'fa-plane-departure'],
    'student_management' => ['Applicant Directory', 'fa-users'], 'approved_students' => ['Approved Participants', 'fa-user-check'],
    'travel_information' => ['Travel Information', 'fa-plane'], 'activity_reports' => ['Post-program', 'fa-flag-checkered'],
    'notifications' => ['Notifications', 'fa-bell'], 'announcements' => ['Announcements', 'fa-bullhorn'],
    'site_content' => ['Portal Content', 'fa-pen-to-square'], 'office_role' => ['Office & Roles', 'fa-sitemap'], 'website_content' => ['Website Content', 'fa-window-maximize'],
    'users' => ['User Management', 'fa-user-gear'], 'audit_trail' => ['Audit Trail', 'fa-clock-rotate-left'], 'settings' => ['Settings', 'fa-gear'],
];
[$adminPageTitle, $adminPageIcon] = $adminPageMeta[$page] ?? [ucwords(str_replace('_', ' ', $page)), 'fa-circle'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($adminPageTitle, ENT_QUOTES, 'UTF-8') ?> · PSU Internationalization Management System</title>
    <link rel="stylesheet" href="../asset/css/admin/admin_dashboard_base.css">
    <link rel="stylesheet" href="../asset/css/admin/admin_sidebar_theme.css">
    <link rel="stylesheet" href="../asset/css/admin/admin_home.css">
    <link rel="stylesheet" href="../asset/css/admin/admin_fonts.css">
    <link rel="stylesheet" href="../asset/css/shared/font.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/shared/font.css') ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined">
    <link rel="stylesheet" href="../asset/css/shared/responsive.css">
    <link rel="stylesheet" href="../asset/css/admin/admin_dashboard.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/admin_dashboard.css') ?>">
    <!-- The new look: colours, menu, top bar and tables of every admin page -->
    <link rel="stylesheet" href="../asset/css/user/user_trip.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/user_trip.css') ?>">
    <link rel="stylesheet" href="../asset/css/admin/admin_theme.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/admin_theme.css') ?>">
    <link rel="stylesheet" href="../asset/css/admin/admin_parts.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/admin_parts.css') ?>">
    <link rel="stylesheet" href="../asset/css/admin/admin_cards.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/admin_cards.css') ?>">
    <link rel="stylesheet" href="../asset/css/admin/admin_windows.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/admin_windows.css') ?>">
    <link rel="stylesheet" href="../asset/css/admin/admin_classic.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/admin_classic.css') ?>">
    <script src="../asset/js/admin/admin_windows.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/admin_windows.js') ?>"></script>
</head>
<body class="admin-portal">

<?php require_once 'admin_sidebar.php'; ?>

<div class="topbar">
    <div class="topbar-left">
        <button class="sidebar-toggle" id="sidebarToggle" aria-label="Open menu">
            <i class="fa-solid fa-bars" aria-hidden="true"></i>
        </button>
        <span class="topbar-page">
            <span class="topbar-page-icon" aria-hidden="true"><i class="fa-solid <?= htmlspecialchars($adminPageIcon, ENT_QUOTES, 'UTF-8') ?>"></i></span>
            <span class="topbar-page-text">
                <?php $group = ''; foreach ($menuOrder ?? [] as $groupName => [, $groupPages]) if (in_array($page, $groupPages, true)) $group = $groupName;
                if ($group === '') $group = in_array($page, ['home', 'reports'], true) ? 'Overview' : '';
                if ($group !== '' && $group !== $adminPageTitle): ?><span class="topbar-group"><?= htmlspecialchars($group, ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
                <span class="topbar-title"><?= htmlspecialchars($adminPageTitle, ENT_QUOTES, 'UTF-8') ?></span>
            </span>
        </span>
    </div>
<div class="topbar-right">
<?php
/* WHERE IT SHOWS: who sees the result of this page (admin/admin_module_map.php) */
$superOnly = superAdminPages()[$page] ?? '';   // page name when this user may not open it
$appearsIn = $superOnly !== '' ? [] : (adminPageAppearsIn()[$page] ?? []);
if ($appearsIn): ?>
<details class="adm-where">
    <summary aria-label="Where this page shows"><i class="fa-regular fa-eye" aria-hidden="true"></i><span>Where it shows</span></summary>
    <div class="adm-where-box">
        <?php foreach ($appearsIn as [$aud, $place]): [$audLabel, , $audIcon] = adminAudiences()[$aud]; ?>
        <p><i class="<?= htmlspecialchars($audIcon, ENT_QUOTES, 'UTF-8') ?>" aria-hidden="true"></i><span><b><?= htmlspecialchars($audLabel, ENT_QUOTES, 'UTF-8') ?></b><?= htmlspecialchars($place, ENT_QUOTES, 'UTF-8') ?></span></p>
        <?php endforeach; ?>
    </div>
</details>
<?php endif; ?>
<div class="adm-bell-wrap" id="admBellWrap">
    <button class="adm-bell" id="admBell" type="button" aria-expanded="false" aria-controls="admBellMenu"
            aria-label="Notifications<?= $bellUnread ? ' (' . $bellUnread . ' unread)' : '' ?>">
        <i class="fa-regular fa-bell" aria-hidden="true"></i>
        <?php if ($bellUnread): ?><span class="adm-bell-count"><?= $bellUnread > 9 ? '9+' : $bellUnread ?></span><?php endif; ?>
    </button>
    <div class="adm-bell-menu" id="admBellMenu">
        <div class="adm-bell-head">
            <h4>Notifications<?php if ($bellUnread): ?><span><?= $bellUnread ?> new</span><?php endif; ?></h4>
            <a href="?page=notifications">View all</a>
        </div>
        <div class="adm-bell-list">
            <?php if ($bellItems): foreach ($bellItems as $n): ?>
                <a class="adm-bell-item<?= empty($n['is_read']) ? ' unread' : '' ?>" href="?page=notifications&amp;open=<?= (int)$n['id'] ?>">
                    <span class="ic" aria-hidden="true"><i class="fa-solid <?= htmlspecialchars($bellIcon((string)$n['type']), ENT_QUOTES, 'UTF-8') ?>"></i></span>
                    <span>
                        <strong><?= htmlspecialchars((string)$n['title'], ENT_QUOTES, 'UTF-8') ?></strong>
                        <p><?= htmlspecialchars((string)$n['message'], ENT_QUOTES, 'UTF-8') ?></p>
                        <small><?= htmlspecialchars(date('M d, g:i A', strtotime((string)$n['created_at'])), ENT_QUOTES, 'UTF-8') ?></small>
                    </span>
                </a>
            <?php endforeach; else: ?>
                <div class="adm-bell-empty"><i class="fa-regular fa-bell-slash" aria-hidden="true"></i>No notifications yet.</div>
            <?php endif; ?>
        </div>
    </div>
</div>
<div class="user" title="<?= htmlspecialchars($fullName . ($roleLabel !== '' ? ' · ' . $roleLabel : ''), ENT_QUOTES, 'UTF-8') ?>">
    <div class="user-avatar">
        <?= htmlspecialchars($initials, ENT_QUOTES, 'UTF-8') ?>
    </div>
    <div class="user-info">
        <span class="user-name"><?= htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8') ?></span>
        <?php if ($roleLabel !== ''): ?>
            <span class="user-role<?= isSuperAdmin() ? ' is-super' : '' ?>"><?= htmlspecialchars($roleLabel, ENT_QUOTES, 'UTF-8') ?></span>
        <?php endif; ?>
    </div>
</div>
</div>
</div>

<div class="container">

<?php
/* =========================
   FLASH MESSAGES
========================= */
if (!empty($_SESSION['flash'])): ?>
    <div class="alert info" data-flash="success">
        <?= htmlspecialchars((string)$_SESSION['flash'], ENT_QUOTES, 'UTF-8') ?>
    </div>
    <?php unset($_SESSION['flash']);
endif;

/* =========================
   PAGE ROUTER
========================= */
if ($superOnly !== ''): ?>
    <section class="super-only">
        <i class="fa-solid fa-lock" aria-hidden="true"></i>
        <h2><?= htmlspecialchars($superOnly, ENT_QUOTES, 'UTF-8') ?> is for the Super Admin</h2>
        <p>Your account can't open this page. Ask a Super Admin if something here needs to change.</p>
        <a href="admin_dashboard.php?page=home">Back to Dashboard</a>
    </section>
<?php else:
switch ($page) {
    case 'home':                 require __DIR__ . '/admin_home.php'; break;
    case 'reports':              require __DIR__ . '/admin_reports.php'; break;
    case 'countries_addresses':  require __DIR__ . '/admin_countries_addresses.php'; break;
    case 'partners':             require __DIR__ . '/admin_partners.php'; break;
    case 'agreement_types':      require __DIR__ . '/admin_agreement_types.php'; break;
    case 'program_category':     require __DIR__ . '/admin_program_category.php'; break;
    case 'degree_programs':      require __DIR__ . '/admin_degree_programs.php'; break;
    case 'programs':             require __DIR__ . '/admin_programs.php'; break;
    case 'forms':                require __DIR__ . '/admin_forms.php'; break;
    case 'program_requirements': require __DIR__ . '/admin_program_requirements.php'; break;
    case 'travel_requirements':  require __DIR__ . '/admin_travel_requirements.php'; break;
    case 'applications':         require __DIR__ . '/admin_applications.php'; break;
    case 'documents':            require __DIR__ . '/admin_documents.php'; break;
    case 'inbound_students':     require __DIR__ . '/admin_inbound_students.php'; break;
    case 'outbound_students':    require __DIR__ . '/admin_outbound_students.php'; break;
    case 'student_management':   require __DIR__ . '/admin_student_management.php'; break;
    /* Was in the whitelist without a route, so it silently showed the Home reports */
    case 'approved_students':    require __DIR__ . (is_file(__DIR__ . '/admin_approved_students.php') ? '/admin_approved_students.php' : '/admin_student_management.php'); break;
    case 'travel_information':   require __DIR__ . '/admin_travel_information.php'; break;
    case 'activity_reports':     require __DIR__ . '/admin_activity_reports.php'; break;
    case 'notifications':        require __DIR__ . '/admin_notifications.php'; break;
    case 'announcements':        require __DIR__ . '/admin_announcements.php'; break;
    case 'office_role':          require __DIR__ . '/admin_office_role.php'; break;
    case 'users':                require __DIR__ . '/admin_users.php'; break;
    case 'audit_trail':          require __DIR__ . '/admin_audit_trail.php'; break;
    case 'settings':             require __DIR__ . '/admin_general_settings.php'; break;
    case 'website_content':      require __DIR__ . '/admin_website_content.php'; break;
    case 'site_content':         require __DIR__ . '/admin_site_content.php'; break;
    default:                     require __DIR__ . '/admin_home.php'; break;
}
endif;
?>
</div>

<script src="../asset/js/admin/admin_dashboard_base.js"></script>
<script src="../asset/js/admin/admin_parts.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/admin_parts.js') ?>"></script>
<script src="../asset/js/admin/admin_dashboard.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/admin_dashboard.js') ?>"></script>
</body>
</html>