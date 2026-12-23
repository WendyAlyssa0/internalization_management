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
    && is_file(__DIR__ . '/' . $page . '.php')) {
    require __DIR__ . '/' . $page . '.php';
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
        header('Location: dashboard.php' . $target);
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

        /* Notification bell (same look as the applicant portal) */
        body.admin-portal .topbar-right { display: flex; align-items: center; gap: 12px; }
        body.admin-portal .adm-bell-wrap { position: relative; }
        body.admin-portal .adm-bell { position: relative; width: 44px; height: 44px; border-radius: 12px; border: 1px solid #d3ddef; background: #fff; color: #1d3f93; display: grid; place-items: center; font-size: 1.1rem; cursor: pointer; }
        body.admin-portal .adm-bell:hover, body.admin-portal .adm-bell-wrap.open .adm-bell { border-color: #1d3f93; }
        body.admin-portal .adm-bell .adm-bell-count { position: absolute; top: -6px; right: -6px; min-width: 20px; height: 20px; padding: 0 5px; border-radius: 999px; background: #dc2626; color: #fff; font-size: .7rem; font-weight: 700; display: grid; place-items: center; border: 2px solid #fff; }
        body.admin-portal .adm-bell-menu { display: none; position: absolute; right: 0; top: calc(100% + 10px); width: 360px; background: #fff; border: 1px solid #e3e9f3; border-radius: 16px; box-shadow: 0 18px 40px -18px rgba(12, 31, 74, .35); overflow: hidden; z-index: 60; }
        body.admin-portal .adm-bell-wrap.open .adm-bell-menu { display: block; }
        body.admin-portal .adm-bell-head { display: flex; align-items: center; justify-content: space-between; padding: 14px 16px; border-bottom: 1px solid #edf1f7; }
        body.admin-portal .adm-bell-head h4 { margin: 0; font-size: .95rem; color: #0c1f4a; }
        body.admin-portal .adm-bell-head h4 span { margin-left: 6px; padding: 2px 8px; border-radius: 999px; background: #eef3fb; color: #1d3f93; font-size: .72rem; }
        body.admin-portal .adm-bell-head a { color: #1d3f93; font-size: .82rem; font-weight: 600; text-decoration: none; }
        body.admin-portal .adm-bell-list { max-height: 380px; overflow-y: auto; }
        body.admin-portal .adm-bell-item { display: flex; gap: 12px; padding: 12px 16px; border-bottom: 1px solid #f1f4f9; text-decoration: none; color: inherit; }
        body.admin-portal .adm-bell-item:last-child { border-bottom: 0; }
        body.admin-portal .adm-bell-item:hover { background: #f8fafd; }
        body.admin-portal .adm-bell-item.unread { background: #f6f9ff; }
        body.admin-portal .adm-bell-item .ic { width: 34px; height: 34px; flex: none; border-radius: 10px; background: #eef3fb; color: #1d3f93; display: grid; place-items: center; font-size: .85rem; }
        body.admin-portal .adm-bell-item strong { display: block; font-size: .85rem; color: #0c1f4a; }
        body.admin-portal .adm-bell-item p { margin: 2px 0; font-size: .8rem; color: #475569; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        body.admin-portal .adm-bell-item small { font-size: .72rem; color: #8a97ad; }
        body.admin-portal .adm-bell-item.unread strong::after { content: ""; display: inline-block; width: 7px; height: 7px; margin-left: 6px; border-radius: 50%; background: #2f62c9; vertical-align: middle; }
        body.admin-portal .adm-bell-empty { padding: 28px 16px; text-align: center; color: #8a97ad; font-size: .85rem; }
        body.admin-portal .adm-bell-empty i { display: block; font-size: 1.4rem; margin-bottom: 6px; }
        @media (max-width: 520px) { body.admin-portal .adm-bell-menu { position: fixed; top: 64px; left: 12px; right: 12px; width: auto; } body.admin-portal .adm-bell { width: 40px; height: 40px; } }

        /* ============================================================
           Applications design, shared by every list page (.apps-page):
           header with gold underline, summary strip, search + tabs,
           gold-topped filter bar, table with gold header line.
           Pages only add class "apps-page" and use these class names.
           ============================================================ */
        body.admin-portal .apps-page {
            --brand-900: #0c1f4a; --brand-800: #17306b; --blue-700: #1d3f93;
            --gold: #f0b429; --gold-deep: #b98512;
            --gradient-primary: linear-gradient(135deg, #2f62c9, #1d3f93);
            --gradient-primary-hover: linear-gradient(135deg, #2755b5, #17306b);
            --tint: #eef3fc; --focus-ring: rgba(29, 63, 147, .22);
            --line: #e2e8f0; --muted: #64748b; --soft: #475569;
        }
        body.admin-portal .content.apps-page { margin: 0 !important; padding: 0 !important; min-height: 0 !important; }
        body.admin-portal .apps-page .pp-head { display: flex; flex-direction: column; align-items: flex-start; gap: 12px; margin: 0 0 18px; }
        body.admin-portal .apps-page .pp-head-title { font-family: var(--font, 'Oswald', sans-serif); font-size: 26px; font-weight: 600; line-height: 1.15; color: var(--brand-900); margin: 0; }
        body.admin-portal .apps-page .pp-head-title::after { content: ''; display: block; width: 44px; height: 4px; border-radius: 4px; margin-top: 10px; background: linear-gradient(90deg, var(--gold), var(--gold-deep)); }
        body.admin-portal .apps-page .pp-head-sub { margin: 0; max-width: 760px; font-size: 13.5px; line-height: 1.5; color: var(--muted); }
        body.admin-portal .apps-page .review-hint { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 10px; margin: 0 0 18px; padding: 12px 16px; background: #fff; border: 1px solid var(--line); border-left: 4px solid var(--gold); border-radius: 12px; box-shadow: 0 1px 2px rgba(12,31,74,.06); font-size: .82rem; color: var(--soft); }
        body.admin-portal .apps-page .review-hint .rh-step { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 9999px; background: var(--tint); color: var(--blue-700); font-weight: 500; text-decoration: none; }
        body.admin-portal .apps-page .review-hint .rh-step b { font-variant-numeric: tabular-nums; }
        body.admin-portal .apps-page .review-hint a.rh-step:hover, body.admin-portal .apps-page .review-hint .rh-step.active { background: var(--blue-700); color: #fff; }
        body.admin-portal .apps-page .review-hint .rh-sep { font-size: .65rem; color: #cbd5e1; }
        body.admin-portal .apps-page .apps-toolbar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 14px; }
        body.admin-portal .apps-page .apps-toolbar .search-wrap { flex: 1; min-width: 250px; max-width: 460px; margin: 0; display: flex; align-items: center; gap: 10px; height: 44px; padding: 0 18px; background: #fff; border: 1px solid var(--line); border-radius: 9999px; box-shadow: 0 1px 2px rgba(12,31,74,.06); box-sizing: border-box; }
        body.admin-portal .apps-page .apps-toolbar .search-wrap > i { position: static; color: #64748b; font-size: .9rem; flex-shrink: 0; transform: none; }
        body.admin-portal .apps-page .apps-toolbar .search-wrap input { flex: 1; min-width: 0; width: auto; height: auto; border: none; outline: none; padding: 0; margin: 0; font-size: .9rem; font-family: inherit; color: #0f172a; background: transparent; box-shadow: none; }
        body.admin-portal .apps-page .apps-toolbar .search-wrap input::placeholder { color: #94a3b8; }
        body.admin-portal .apps-page .apps-toolbar .search-wrap:focus-within { border-color: var(--blue-700); box-shadow: 0 0 0 3px var(--focus-ring); }
        body.admin-portal .apps-page .apps-toolbar-right { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        body.admin-portal .apps-page .apps-tabs { display: flex; gap: 4px; background: #fff; border: 1px solid var(--line); border-radius: 9999px; padding: 4px; box-shadow: 0 1px 2px rgba(12,31,74,.06); flex-wrap: wrap; }
        body.admin-portal .apps-page .apps-tabs > a, body.admin-portal .apps-page .apps-tabs > button { border: 0; background: transparent; font: inherit; font-size: .875rem; font-weight: 500; color: var(--soft); padding: 6px 16px; border-radius: 9999px; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; transition: background .2s, color .2s; }
        body.admin-portal .apps-page .apps-tabs > a:hover:not(.active), body.admin-portal .apps-page .apps-tabs > button:hover:not(.active) { background: var(--tint); color: var(--blue-700); }
        body.admin-portal .apps-page .apps-tabs > .active { background: var(--gradient-primary); color: #fff; box-shadow: 0 4px 10px -4px rgba(29,63,147,.5); }
        body.admin-portal .apps-page .apps-tabs .tab-count { min-width: 18px; height: 18px; padding: 0 5px; border-radius: 999px; background: #fdf6e3; color: var(--gold-deep); font-size: .7rem; font-weight: 700; display: inline-grid; place-items: center; }
        body.admin-portal .apps-page .apps-tabs > .active .tab-count { background: rgba(255,255,255,.2); color: #fff; }
        body.admin-portal .apps-page .apps-btn { height: 40px; padding: 0 18px; border-radius: 12px; border: none; background: var(--gradient-primary); color: #fff; font: inherit; font-weight: 600; font-size: .875rem; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; gap: 7px; white-space: nowrap; box-shadow: 0 6px 14px -6px rgba(29,63,147,.45); transition: background .2s, transform .2s; text-decoration: none; box-sizing: border-box; }
        body.admin-portal .apps-page .apps-btn:hover { background: var(--gradient-primary-hover); color: #fff; transform: translateY(-1px); }
        body.admin-portal .apps-page .apps-btn.is-light { background: #fff; color: var(--blue-700); border: 1px solid var(--line); box-shadow: none; }
        body.admin-portal .apps-page .apps-btn.is-light:hover { background: var(--tint); }
        body.admin-portal .apps-page .apps-filter { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; margin-bottom: 20px; padding: 14px 16px; background: #fff; border: 1px solid var(--line); border-top: 3px solid var(--gold); border-radius: 16px; box-shadow: 0 1px 2px rgba(12,31,74,.06); }
        body.admin-portal .apps-page .apps-filter select, body.admin-portal .apps-page .apps-filter input[type=date] { flex: 1 1 180px; width: auto; min-width: 0; height: 40px; padding: 0 34px 0 12px; margin: 0; font-size: .875rem; font-family: inherit; color: #0f172a; border: 1px solid var(--line); border-radius: 12px; background-color: #f7f9fc; cursor: pointer; appearance: none; -webkit-appearance: none; box-shadow: none;
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%23475569' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E");
            background-repeat: no-repeat; background-position: right 12px center; }
        body.admin-portal .apps-page .apps-filter input[type=date] { background-image: none; padding-right: 12px; }
        body.admin-portal .apps-page .apps-filter select:focus, body.admin-portal .apps-page .apps-filter input:focus { outline: none; background-color: #fff; border-color: var(--blue-700); box-shadow: 0 0 0 3px var(--focus-ring); }
        body.admin-portal .apps-page .apps-filter .apps-btn { flex: none; }
        body.admin-portal .apps-page .table-card thead { border-bottom: 2px solid var(--gold); }
        body.admin-portal .apps-page .table-card thead th { color: var(--brand-800); }
        body.admin-portal .apps-page .table-card tbody tr:hover { background: var(--tint); }
        body.admin-portal .apps-page .pages a.active { background: var(--gradient-primary); color: #fff; border-color: var(--blue-700); }
        @media (max-width: 640px) {
            body.admin-portal .apps-page .apps-toolbar { flex-direction: column; align-items: stretch; }
            body.admin-portal .apps-page .apps-toolbar .search-wrap { max-width: none; }
            body.admin-portal .apps-page .apps-filter select, body.admin-portal .apps-page .apps-filter .apps-btn { flex: 1 1 100%; }
        }

        /* Popups (users.css modals): the button row placed directly in the box, or in its form,
           gets its own padding instead of touching the edges; dropdowns keep their arrow when focused. */
        body.admin-portal .modal-box { overflow: hidden; }
        body.admin-portal .modal-box > .form-actions,
        body.admin-portal .modal-box > form > .form-actions { margin: 0; padding: 16px 24px; border-top: 1px solid #e2e8f0; background: #fff; flex-shrink: 0; }
        body.admin-portal .modal-box .form-group select,
        body.admin-portal .modal-box .form-group select:focus {
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%23475569' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E");
            background-repeat: no-repeat; background-position: right 12px center; padding-right: 36px; appearance: none; -webkit-appearance: none; }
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
<div class="topbar-right">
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
<div class="user" title=""<?= htmlspecialchars($fullName . ($roleLabel !== '' ? ' · ' . $roleLabel : ''), ENT_QUOTES, 'UTF-8') ?>">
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
    case 'countries_addresses':  require __DIR__ . '/countries_addresses.php'; break;
    case 'partners':             require __DIR__ . '/partners.php'; break;
    case 'agreement_types':      require __DIR__ . '/agreement_types.php'; break;
    case 'program_category':     require __DIR__ . '/program_category.php'; break;
    case 'degree_programs':      require __DIR__ . '/degree_programs.php'; break;
    case 'programs':             require __DIR__ . '/programs.php'; break;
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
<script>
(function () {
    var wrap = document.getElementById('admBellWrap'), btn = document.getElementById('admBell');
    if (!wrap || !btn) return;
    var set = function (open) { wrap.classList.toggle('open', open); btn.setAttribute('aria-expanded', open ? 'true' : 'false'); };
    btn.addEventListener('click', function (e) { e.stopPropagation(); set(!wrap.classList.contains('open')); });
    document.addEventListener('click', function (e) { if (!wrap.contains(e.target)) set(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') set(false); });
})();
</script>
</body>
</html>