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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($page, $ajaxPages, true)) {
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
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PSU Internationalization Management System</title>
    <link rel="stylesheet" href="../asset/css/dashboard.css">
    <link rel="stylesheet" href="../asset/css/sidebar_theme.css">
    <link rel="stylesheet" href="../asset/css/report.css">
    <link rel="stylesheet" href="../asset/css/admin_fonts.css">
    <link href="https://fonts.googleapis.com/css2?family=Oswald:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined">
    <link rel="stylesheet" href="../asset/css/responsive.css">
</head>
<body class="admin-portal">

<?php require_once 'sidebar.php'; ?>

<div class="topbar">
    <div class="topbar-left">
        <button class="sidebar-toggle" id="sidebarToggle" aria-label="Open menu">
            <span class="material-symbols-outlined">menu</span>
        </button>
        <span class="topbar-title">PSU Internationalization</span>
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