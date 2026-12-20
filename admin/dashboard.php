<?php ob_start();
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only

require_once __DIR__ . '/../config/auth_middleware.php';
require_once __DIR__ . '/role_helpers.php';
require_once __DIR__ . '/module_map.php';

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
    'home',

    // Master Data
    'countries', 'countries_addresses', 'partners', 'agreement_types', 'program_category', 'degree_programs',

    // Program Management
    'programs', 'requirements', 'forms', 'program_requirements', 'travel_requirements',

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
    && is_file(__DIR__ . '/' . $page . '.php')) {
    require __DIR__ . '/' . $page . '.php';
    exit;
}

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
    'admin'       => 'Administrator',
    'administrator' => 'Administrator',
    'coordinator' => 'Coordinator',
    'ovplia staff' => 'OVPLIA Staff',
    'approver'    => 'Approver',
];
$roleLabel = $roleLabels[$role] ?? ucwords($role);

/* Top bar: the current page's name and icon */
$adminPageMeta = [
    'home' => ['Dashboard', 'fa-chart-pie'],
    'countries' => ['Countries', 'fa-earth-asia'], 'countries_addresses' => ['Countries & Addresses', 'fa-location-dot'],
    'partners' => ['Partner Institutions', 'fa-handshake'], 'agreement_types' => ['Agreement Types', 'fa-file-contract'],
    'program_category' => ['Program Categories', 'fa-tags'], 'degree_programs' => ['Degree Programs', 'fa-graduation-cap'],
    'programs' => ['Programs', 'fa-globe'], 'requirements' => ['Requirements', 'fa-list-check'], 'forms' => ['Forms', 'fa-file-signature'],
    'program_requirements' => ['Program Requirements', 'fa-clipboard-list'], 'travel_requirements' => ['Travel Requirements', 'fa-suitcase-rolling'],
    'applications' => ['Applications', 'fa-file-lines'], 'documents' => ['Documents', 'fa-folder-open'],
    'inbound_students' => ['Inbound Participants', 'fa-plane-arrival'], 'outbound_students' => ['Outbound Participants', 'fa-plane-departure'],
    'student_management' => ['Participant Management', 'fa-users'], 'approved_students' => ['Approved Participants', 'fa-user-check'],
    'travel_information' => ['Travel Information', 'fa-plane'], 'activity_reports' => ['Activity Reports', 'fa-flag-checkered'],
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
    <link rel="stylesheet" href="../asset/css/dashboard.css">
    <link rel="stylesheet" href="../asset/css/sidebar_theme.css">
    <link rel="stylesheet" href="../asset/css/report.css">
    <link rel="stylesheet" href="../asset/css/admin_fonts.css">
    <link href="https://fonts.googleapis.com/css2?family=Oswald:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined">
    <link rel="stylesheet" href="../asset/css/responsive.css">
    <style>
        /* Same blue as the public website, sign-in pages and applicant portal:
           #2f62c9 → #1d3f93, gold #f0b429. Loaded last; scoped to body.admin-portal. */
        body.admin-portal { background-color: #eef3fb; background-image: radial-gradient(rgba(29, 63, 147, .08) 1px, transparent 1px); background-size: 22px 22px; }
        body.admin-portal ::selection { background: #f0b429; color: #0c1f4a; }

        /* Sidebar */
        html body.admin-portal .sidebar {
            background:
                radial-gradient(320px 260px at 100% 0%, rgba(240, 180, 41, .22), transparent 62%),
                radial-gradient(rgba(255, 255, 255, .10) 1px, transparent 1px) 0 0 / 20px 20px,
                linear-gradient(180deg, #2f62c9 0%, #1d3f93 55%, #17306b 100%) !important;
            box-shadow: 6px 0 24px -12px rgba(12, 31, 74, .55);
        }

        /* Top bar: full height, page title with icon, blue-gold line */
        html body.admin-portal > .topbar {
            min-height: 72px !important; height: 72px !important; position: sticky; top: 0; z-index: 30;
            background: rgba(255, 255, 255, .94) !important; backdrop-filter: blur(12px);
            box-shadow: 0 10px 28px -18px rgba(12, 31, 74, .55) !important; border-bottom: 0 !important;
            display: flex; align-items: center; justify-content: space-between; gap: 16px; padding-top: 0; padding-bottom: 0;
        }
        body.admin-portal .topbar .user-info { display: flex; flex-direction: column; line-height: 1.2; }
        html body.admin-portal > .topbar::after {
            content: ""; position: absolute; left: 0; right: 0; bottom: -2px; height: 4px;
            background: linear-gradient(90deg, #1d3f93, #2f62c9 55%, #f0b429);
        }
        body.admin-portal .topbar-left { display: flex; align-items: center; gap: 14px; min-width: 0; }
        body.admin-portal .topbar-page { display: flex; align-items: center; gap: 12px; min-width: 0; }
        body.admin-portal .topbar-page-icon {
            width: 44px; height: 44px; flex: 0 0 44px; display: inline-grid; place-items: center; border-radius: 12px;
            background: linear-gradient(160deg, #2f62c9, #1d3f93); color: #f0b429; font-size: 1.05rem;
            box-shadow: 0 10px 20px -10px rgba(29, 63, 147, .8);
        }
        body.admin-portal .topbar-page-text { display: flex; flex-direction: column; min-width: 0; line-height: 1.15; }
        body.admin-portal .topbar-page-text small { font-size: .68rem; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; color: #b98512; }
        html body.admin-portal .topbar-title { font-size: 1.25rem !important; font-weight: 800; color: #0c1f4a !important; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

        body.admin-portal .topbar .user { display: flex; align-items: center; gap: 12px; padding: 6px 18px 6px 6px; border-radius: 999px; background: #fff; border: 1px solid #d3ddef; transition: border-color .2s, box-shadow .2s; }
        body.admin-portal .topbar .user:hover { border-color: #2f62c9; box-shadow: 0 8px 18px -12px rgba(29, 63, 147, .6); }
        html body.admin-portal .topbar .user-avatar {
            position: relative; width: 40px; height: 40px; border-radius: 50%; display: grid; place-items: center;
            background: linear-gradient(160deg, #2f62c9, #1d3f93) !important; color: #f0b429 !important; font-weight: 800;
            box-shadow: 0 0 0 2px #fff, 0 0 0 3px #f0b429;
        }
        body.admin-portal .topbar .user-name { font-weight: 700; color: #0c1f4a; }
        body.admin-portal .topbar .user-role { font-size: .74rem; color: #475569; }
        body.admin-portal .topbar .status-dot { animation: admDot 2.4s ease-out infinite; }

        /* "Where this appears" strip and flash message */
        body.admin-portal .page-where { background: #fff; border: 1px solid #d3ddef; border-left: 4px solid #2f62c9; border-radius: 12px; }
        body.admin-portal .page-where-title i { color: #2f62c9; }
        body.admin-portal .alert.info { background: #eef3fb; border: 1px solid #c4d2ec; border-left: 4px solid #2f62c9; color: #1d3f93; border-radius: 12px; }

        @keyframes admDot { 0% { box-shadow: 0 0 0 0 rgba(34, 197, 94, .55); } 80%, 100% { box-shadow: 0 0 0 6px rgba(34, 197, 94, 0); } }
        @media (max-width: 860px) {
            html body.admin-portal > .topbar { height: 64px !important; min-height: 64px !important; }
            body.admin-portal .topbar-page-text small { display: none; }
            html body.admin-portal .topbar-title { font-size: 1.05rem !important; }
        }
        @media (max-width: 520px) { body.admin-portal .topbar-page-icon, body.admin-portal .topbar .user-info { display: none; } body.admin-portal .topbar .user { padding: 6px; } }
        @media (prefers-reduced-motion: reduce) { body.admin-portal .topbar .status-dot { animation: none; } }
    </style>
</head>
<body class="admin-portal">

<?php require_once 'sidebar.php'; ?>

<div class="topbar">
    <div class="topbar-left">
        <button class="sidebar-toggle" id="sidebarToggle" aria-label="Open menu">
            <span class="material-symbols-outlined">menu</span>
        </button>
        <span class="topbar-page">
            <span class="topbar-page-icon" aria-hidden="true"><i class="fa-solid <?= htmlspecialchars($adminPageIcon, ENT_QUOTES, 'UTF-8') ?>"></i></span>
            <span class="topbar-page-text">
                <small>PSU Internationalization</small>
                <span class="topbar-title"><?= htmlspecialchars($adminPageTitle, ENT_QUOTES, 'UTF-8') ?></span>
            </span>
        </span>
    </div>
<div class="user" title="<?= htmlspecialchars($fullName . ($roleLabel !== '' ? ' · ' . $roleLabel : ''), ENT_QUOTES, 'UTF-8') ?>">
    <div class="user-avatar">
        <?= htmlspecialchars($initials, ENT_QUOTES, 'UTF-8') ?>
        <span class="status-dot"></span>
    </div>
    <div class="user-info">
        <span class="user-name"><?= htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8') ?></span>
        <?php if ($roleLabel !== ''): ?>
            <span class="user-role"><?= htmlspecialchars($roleLabel, ENT_QUOTES, 'UTF-8') ?></span>
        <?php endif; ?>
    </div>
</div>
</div>

<div class="container">

<?php
/* =========================
   FLASH MESSAGES
========================= */
if (!empty($_SESSION['flash'])): ?>
    <div class="alert info">
        <?= htmlspecialchars((string)$_SESSION['flash'], ENT_QUOTES, 'UTF-8') ?>
    </div>
    <?php unset($_SESSION['flash']);
endif;

/* =========================
   WHERE THIS APPEARS
   Tells the staff member who will see the result of this page
   (admin/module_map.php).
========================= */
$appearsIn = adminPageAppearsIn()[$page] ?? [];
if ($appearsIn): ?>
    <div class="page-where" role="note">
        <span class="page-where-title"><i class="fa-solid fa-eye"></i> Where this appears:</span>
        <?php foreach ($appearsIn as [$aud, $place]):
            [$audLabel, , $audIcon] = adminAudiences()[$aud]; ?>
            <span class="page-where-chip aud-<?= htmlspecialchars($aud, ENT_QUOTES, 'UTF-8') ?>">
                <i class="<?= htmlspecialchars($audIcon, ENT_QUOTES, 'UTF-8') ?>"></i>
                <span><b><?= htmlspecialchars($audLabel, ENT_QUOTES, 'UTF-8') ?></b> › <?= htmlspecialchars($place, ENT_QUOTES, 'UTF-8') ?></span>
            </span>
        <?php endforeach; ?>
    </div>
<?php endif;

/* =========================
   PAGE ROUTER
========================= */
switch ($page) {
    case 'home':                 require __DIR__ . '/reports.php'; break;
    case 'countries':            require __DIR__ . '/countries.php'; break;
    case 'countries_addresses':  require __DIR__ . '/countries_addresses.php'; break;
    case 'partners':             require __DIR__ . '/partners.php'; break;
    case 'agreement_types':      require __DIR__ . '/agreement_types.php'; break;
    case 'program_category':     require __DIR__ . '/program_category.php'; break;
    case 'degree_programs':      require __DIR__ . '/degree_programs.php'; break;
    case 'programs':             require __DIR__ . '/programs.php'; break;
    case 'requirements':         require __DIR__ . '/requirements.php'; break;
    case 'forms':                require __DIR__ . '/forms.php'; break;
    case 'program_requirements': require __DIR__ . '/program_requirements.php'; break;
    case 'travel_requirements':  require __DIR__ . '/travel_requirements.php'; break;
    case 'applications':         require __DIR__ . '/applications.php'; break;
    case 'documents':            require __DIR__ . '/documents.php'; break;
    case 'inbound_students':     require __DIR__ . '/inbound_students.php'; break;
    case 'outbound_students':    require __DIR__ . '/outbound_students.php'; break;
    case 'student_management':   require __DIR__ . '/student_management.php'; break;
    /* Was in the whitelist without a route, so it silently showed the Home reports */
    case 'approved_students':    require __DIR__ . (is_file(__DIR__ . '/approved_students.php') ? '/approved_students.php' : '/student_management.php'); break;
    case 'travel_information':   require __DIR__ . '/travel_information.php'; break;
    case 'activity_reports':     require __DIR__ . '/activity_reports.php'; break;
    case 'notifications':        require __DIR__ . '/notifications.php'; break;
    case 'announcements':        require __DIR__ . '/announcements.php'; break;
    case 'office_role':          require __DIR__ . '/office_role.php'; break;
    case 'users':                require __DIR__ . '/users.php'; break;
    case 'audit_trail':          require __DIR__ . '/audit_trail.php'; break;
    case 'settings':             require __DIR__ . '/general_settings.php'; break;
    case 'website_content':      require __DIR__ . '/website_content.php'; break;
    case 'site_content':         require __DIR__ . '/site_content.php'; break;
    default:                     require __DIR__ . '/reports.php'; break;
}
?>
</div>

<script src="../asset/js/dashboard.js"></script>
</body>
</html>