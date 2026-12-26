<?php
declare(strict_types=1);

require_once __DIR__ . '/admin_staff_guard.php'; // staff only

// Ensure roles helper is loaded
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/admin_role_helpers.php';
require_once __DIR__ . '/admin_module_map.php'; // where each page shows up (badges below)

$currentRole = strtolower(trim((string)($_SESSION['user_role'] ?? '')));
$currentRole = str_replace('_', ' ', $currentRole);
$isSuperAdmin = ($currentRole === 'super admin');

$page = (string)($_GET['page'] ?? 'home');

/* HELPERS */
function e(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}
function activePage(string $current, string $page): string {
    return $current === $page ? 'active' : '';
}
function openMenu(array $items, string $page): string {
    return array_key_exists($page, $items) ? 'open' : '';
}

/* =========================================
   MENU ORDER: to rearrange the menu, move a line up or down, or move a page
   name into another group. Every page keeps its own permission (see $pages below).
   One group is open at a time; the group of the current page opens by itself.
   A group with only one page for this user shows as a plain link.
========================================= */
$menuOrder = [
    // group             icon                            pages, in order
    'Programs & Partners' => ['fa-solid fa-handshake',       ['programs', 'program_category', 'degree_programs', 'partners', 'agreement_types', 'countries_addresses']],
    'Applications'        => ['fa-solid fa-file-lines',      ['applications', 'documents', 'program_requirements', 'travel_requirements']],
    'Mobility'            => ['fa-solid fa-plane-departure', ['student_management', 'outbound_students', 'inbound_students', 'travel_information', 'activity_reports']],
    'Communication'       => ['fa-solid fa-bullhorn',        ['announcements', 'notifications']],
    'Website & Portal'    => ['fa-solid fa-globe',           ['office_role', 'website_content', 'site_content']],
    'Administration'      => ['fa-solid fa-gear',            ['users', 'settings', 'audit_trail']],
];

/* Work waiting, for the count badges (a missing table shows no badge) */
require_once __DIR__ . '/../config/db.php';
$sbCount = static function (string $sql, array $args = []): int {
    try {
        $st = db()->prepare($sql);
        $st->execute($args);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
};
$sbCanReview = canManageActivities() || isApprover() || isAdmin();
// Limited to one campus, the lists show only that campus (admin_applications.php, admin_documents.php), so the numbers do too
$sbOwnCampus = static fn(string $column): string => adminCampusSql($column);
$waiting = [
    'applications'     => $sbCanReview ? $sbCount("SELECT COUNT(*) FROM applications WHERE LOWER(TRIM(status)) IN ('submitted', 'under_review', 'pending', '')" . $sbOwnCampus('applicant_id')) : 0,
    'documents'        => $sbCanReview ? $sbCount("SELECT COUNT(*) FROM user_documents WHERE LOWER(TRIM(status)) IN ('pending', 'submitted', '')" . $sbOwnCampus('user_id')) : 0,
    'activity_reports' => (canManageActivities() || isAdmin())
        ? $sbCount("SELECT COUNT(*) FROM post_program_submissions WHERE LOWER(TRIM(status)) IN ('pending', 'submitted', '')" . (adminCampusId() > 0 ? " AND ((1 = 1" . $sbOwnCampus('user_id') . ") OR inbound_id IN (SELECT i.id FROM inbound_participants i WHERE 1 = 1" . adminInboundSql('i') . "))" : ''))
          + $sbCount("SELECT COUNT(*) FROM activity_monitoring WHERE (supervisor_feedback IS NULL OR TRIM(supervisor_feedback) = '')" . $sbOwnCampus('student_id'))
        : 0,
    'notifications'    => $sbCount("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0", [(int)($_SESSION['user_id'] ?? 0)]),
];

/* PAGES: icon, label (same as the page title), who may see it */
$seeMobility = canManageActivities() || isAdmin();
$pages = [
    'applications'         => ['icon' => 'fa-solid fa-file-lines', 'label' => 'Applications', 'show' => $sbCanReview],
    'documents'            => ['icon' => 'fa-solid fa-folder-open', 'label' => 'Documents', 'show' => $sbCanReview],
    'program_requirements' => ['icon' => 'fa-solid fa-list-check', 'label' => 'Program Requirements', 'show' => $sbCanReview],
    'travel_requirements'  => ['icon' => 'fa-solid fa-suitcase-rolling', 'label' => 'Travel Requirements', 'show' => $sbCanReview],

    'student_management'   => ['icon' => 'fa-solid fa-users', 'label' => 'Applicant Directory', 'show' => $seeMobility],
    'outbound_students'    => ['icon' => 'fa-solid fa-plane-departure', 'label' => 'Outbound Participants', 'show' => $seeMobility],
    'inbound_students'     => ['icon' => 'fa-solid fa-plane-arrival', 'label' => 'Inbound Participants', 'show' => $seeMobility],
    'travel_information'   => ['icon' => 'fa-solid fa-passport', 'label' => 'Travel Information', 'show' => $seeMobility],
    'activity_reports'     => ['icon' => 'fa-solid fa-flag-checkered', 'label' => 'Post-program', 'show' => $seeMobility],

    'programs'             => ['icon' => 'fa-solid fa-book', 'label' => 'Programs', 'show' => canManagePrograms()],
    'program_category'     => ['icon' => 'fa-solid fa-tags', 'label' => 'Program Categories', 'show' => canManagePrograms()],
    'degree_programs'      => ['icon' => 'fa-solid fa-graduation-cap', 'label' => 'Degree Programs', 'show' => canManageSystem()],
    'partners'             => ['icon' => 'fa-solid fa-building-columns', 'label' => 'Partner Institutions', 'show' => canManagePartners()],
    'agreement_types'      => ['icon' => 'fa-solid fa-file-contract', 'label' => 'Agreement Types', 'show' => canManagePrograms()],
    'countries_addresses'  => ['icon' => 'fa-solid fa-earth-asia', 'label' => 'Countries & Addresses', 'show' => canManagePartners()],

    'announcements'        => ['icon' => 'fa-solid fa-bullhorn', 'label' => 'Announcements', 'show' => true],
    'notifications'        => ['icon' => 'fa-solid fa-bell', 'label' => 'Notifications', 'show' => true],

    'office_role'          => ['icon' => 'fa-solid fa-sitemap', 'label' => 'Office & Roles', 'title' => 'Role of the Internationalization Office, contact details and staff', 'show' => canManageSystem()],
    'website_content'      => ['icon' => 'fa-solid fa-images', 'label' => 'Photos & History', 'title' => 'Photos and history on the public website', 'show' => canManageSystem()],
    'site_content'         => ['icon' => 'fa-solid fa-pen-to-square', 'label' => 'Texts & Options', 'title' => 'Website and portal texts and option lists', 'show' => canManageSystem()],

    'users'                => ['icon' => 'fa-solid fa-user-gear', 'label' => 'User Accounts', 'show' => canManageSystem() || adminCurrentRole() === 'campus coordinator'],
    'settings'             => ['icon' => 'fa-solid fa-sliders', 'label' => 'Settings', 'show' => canManageSettings()],
    'audit_trail'          => ['icon' => 'fa-solid fa-clock-rotate-left', 'label' => 'Audit Trail', 'show' => canViewAuditTrail()],
];
$sections = $groupIcons = [];
foreach ($menuOrder as $label => [$icon, $keys]) {
    $groupIcons[$label] = $icon;
    $sections[$label] = [];
    foreach ($keys as $key) {
        if (!empty($pages[$key]['show'])) $sections[$label][$key] = $pages[$key];
    }
}

/* The gold number */
$sbNumber = static fn(int $n): string => $n > 0
    ? '<span class="nav-count" title="' . $n . ' waiting" aria-label="' . $n . ' waiting">' . ($n > 99 ? '99+' : $n) . '</span>' : '';

/* One link: icon, label, waiting count; the tooltip says where the page's work shows up */
$sbLink = static function (string $key, array $item, string $page, array $waiting, string $class = '') use ($sbNumber): string {
    $aud = adminPageAudienceKeys($key);
    $shows = implode(', ', array_map(static fn($a) => adminAudiences()[$a][0], $aud));
    $title = ($item['title'] ?? $item['label']) . ($shows !== '' ? ' · shows in: ' . $shows : '');
    $n = (int)($waiting[$key] ?? 0);
    $active = $page === $key;
    return '<a href="admin_dashboard.php?page=' . urlencode($key) . '" class="' . trim($class . ($active ? ' active' : '')) . '"'
         . ($active ? ' aria-current="page"' : '') . ' title="' . e($title) . '" data-group="' . e($item['group'] ?? '') . '">'
         . '<i class="' . e($item['icon']) . '" aria-hidden="true"></i> <span class="nav-item-label">' . e($item['label']) . '</span>'
         . $sbNumber($n)
         . '</a>';
};
?>
<link rel="stylesheet" href="../asset/css/admin/admin_sidebar.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/admin_sidebar.css') ?>">
<div class="sidebar-overlay" id="sidebarOverlay"></div>
<nav class="main-sidebar" id="mainSidebar" aria-label="Admin menu">
    <div class="sidebar-header">
        <div class="brand">
            <img src="../asset/img/psu_logo.png" alt="PSU logo" class="brand-logo">
            <div class="brand-text">
                <h4 title="PSU Internationalization">Internationalization</h4>
                <small><?= $isSuperAdmin ? 'Super Admin' : (isAdmin() ? 'Admin' : (adminCampusId() > 0 ? 'Campus Coordinator' : 'Admin Portal')) ?></small>
            </div>
        </div>
        <button class="sidebar-close" id="sidebarClose" aria-label="Close menu">
            <i class="fa-solid fa-xmark"></i>
        </button>
    </div>

    <div class="menu-find">
        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
        <input type="search" id="menuFind" placeholder="Find a page" aria-label="Find a page in the menu" autocomplete="off">
    </div>

    <div class="sidebar-scroll">
    <ul class="sidebar-menu">
        <li class="nav-section">Main</li>
        <li>
            <?= $sbLink('home', ['icon' => 'fa-solid fa-house', 'label' => 'Dashboard', 'title' => 'Dashboard: what needs your attention'], $page, $waiting, 'top-link') ?>
        </li>
        <?php if (canDownloadReports()): ?>
        <li>
            <?= $sbLink('reports', ['icon' => 'fa-solid fa-chart-column', 'label' => 'Reports', 'title' => 'Reports to download'], $page, $waiting, 'top-link') ?>
        </li>
        <?php endif; ?>

        <li class="nav-section">Manage</li>
        <?php $g = 0; foreach ($sections as $label => $items):
            if (!$items) continue;
            $g++;
            if (count($items) === 1): $key = array_key_first($items); ?>
        <li><?= $sbLink($key, $items[$key] + ['group' => $label], $page, $waiting, 'top-link') ?></li>
            <?php continue; endif;
            $open  = array_key_exists($page, $items);
            $total = array_sum(array_intersect_key($waiting, $items)); ?>
        <li class="sidebar-dropdown<?= $open ? ' open' : '' ?>">
            <button type="button" class="dropdown-toggle" aria-expanded="<?= $open ? 'true' : 'false' ?>" aria-controls="menuGroup<?= $g ?>">
                <span class="toggle-label">
                    <i class="<?= e($groupIcons[$label] ?? 'fa-solid fa-folder') ?>" aria-hidden="true"></i>
                    <span><?= e($label) ?></span>
                </span>
                <?= $sbNumber((int)$total) ?>
                <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
            </button>
            <div class="dropdown-menu" id="menuGroup<?= $g ?>">
                <?php foreach ($items as $key => $item): ?>
                <?= $sbLink($key, $item + ['group' => $label], $page, $waiting) ?>
                <?php endforeach; ?>
            </div>
        </li>
        <?php endforeach; ?>
    </ul>
    <p class="menu-none" id="menuNone" role="status" hidden>No page with that name.</p>

    </div>

    <div class="sidebar-footer">
        <a href="../public/admin_logout.php" class="logout-btn">
            <i class="fa-solid fa-right-from-bracket"></i>
            <span class="logout-copy">
                <span class="logout-title">Logout</span>
                <span class="logout-sub">End your session</span>
            </span>
        </a>
    </div>
</nav>

<script src="../asset/js/shared/sidebar.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/shared/sidebar.js') ?>"></script>