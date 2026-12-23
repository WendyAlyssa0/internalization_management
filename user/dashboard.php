<?php
declare(strict_types=1);
ob_start();

/* The university is in the Philippines. XAMPP often runs PHP on UTC, which made greetings,
   countdowns, "2 hours ago" and report dates 8 hours off from the database's local times. */
date_default_timezone_set('Asia/Manila');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/site_content.php';

if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['user_id'])) {
    header('Location: ../public/user_login.php');
    exit;
}

require __DIR__ . '/download_handler.php';


$pdo    = db();
$userId = (int)$_SESSION['user_id'];

/* Load full user row */
$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$userId]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$user) {
    session_destroy();
    header('Location: ../public/user_login.php');
    exit;
}

/* Whitelist of pages */
$routes = [
    'home'                  => 'home.php',
    'available_programs'    => 'available_programs.php',
    'program_detail'        => 'program_detail.php',
    'apply'                 => 'apply.php',
    'my_applications'       => 'my_applications.php',
    'application_status'    => 'my_applications.php',
    'my_application_detail' => 'my_application_detail.php',
    'documents'             => 'documents.php',
    'forms_requirements'    => 'documents.php',
    'travel_information'    => 'travel_information.php',
    'post_program'          => 'post_program.php',
    'notifications'         => 'notifications.php',
    'profile'               => 'profile.php',
    'settings'              => 'profile.php',
];

$page  = is_string($_GET['page'] ?? null) ? $_GET['page'] : 'home';
if (!isset($routes[$page])) {
    $page = 'home';
}

/* Inbound participants do not pre-register: the admin added them and assigned the PSU program.
   They get their own home page and only the pages that apply to them (config/inbound.php). */
require_once __DIR__ . '/../config/inbound.php';
$isInbound = isInboundUser($user);
if ($isInbound && !in_array($page, inboundAllowedPages(), true)) {
    $page = 'home';
}
$route = ($isInbound && $page === 'home') ? 'inbound_home.php' : $routes[$page];

/* CSRF token */
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/* Shared helpers */
function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function checkCsrf(): bool {
    return isset($_POST['csrf_token'], $_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token']);
}

/* Stream authorized document downloads */
$downloadType = is_string($_GET['download_type'] ?? null) ? $_GET['download_type'] : '';
if (in_array($page, ['documents', 'forms_requirements', 'apply', 'post_program'], true) && $downloadType !== '') {
    $itemId = (int)($_GET['id'] ?? $_GET['req'] ?? 0);
    $storedPath = false;
    $disposition = 'inline';

    if ($downloadType === 'user_doc') {
        require_once __DIR__ . '/../config/application_documents.php';
        $appId = (int)($_GET['application'] ?? 0);
        [$reqId, $srcSql] = appDocUploadKey($pdo, $itemId);   // negative id = travel requirement
        $stmt = $pdo->prepare('SELECT file_path FROM user_documents WHERE user_id = ? AND requirement_id = ?' . $srcSql . ' AND (? = 0 OR application_id = ? OR application_id IS NULL) ORDER BY (application_id IS NULL) ASC, uploaded_at DESC LIMIT 1');
        $stmt->execute([$userId, $reqId, $appId, $appId]);
        $storedPath = $stmt->fetchColumn();
    } elseif ($downloadType === 'template' && $itemId < 0) {
        /* Template of a travel requirement */
        require_once __DIR__ . '/../config/application_documents.php';
        $storedPath = (appDocTravelTemplate($pdo, -$itemId, $userId, (int)($_GET['application'] ?? 0)) ?? [false])[0];
        $disposition = 'attachment';
    } elseif ($downloadType === 'template') {
        /* Template of one of the applicant's own applications. Every template is open while
           the application is active (not rejected/cancelled), so applicants can prepare early. */
        require_once __DIR__ . '/../config/application_documents.php';
        [$tplCols, $tplJoin] = appDocTemplateSql($pdo, 'pr');
        $stmt = $pdo->prepare("
            SELECT $tplCols
            FROM program_requirements pr
            INNER JOIN applications a ON a.program_id = pr.program_id
            $tplJoin
            WHERE pr.id = ? AND a.applicant_id = ?
              AND LOWER(TRIM(COALESCE(a.status, ''))) NOT IN ('rejected', 'cancelled', 'canceled', 'withdrawn')
              AND (? = 0 OR a.id = ?)
            LIMIT 1
        ");
        $appId = (int)($_GET['application'] ?? 0);
        $stmt->execute([$itemId, $userId, $appId, $appId]);
        $storedPath = $stmt->fetchColumn();
        $disposition = 'attachment';
    } elseif ($downloadType === 'passport') {
        /* The applicant's own passport copy */
        try {
            $stmt = $pdo->prepare('SELECT file_path FROM applicant_passports WHERE user_id = ? LIMIT 1');
            $stmt->execute([$userId]);
            $storedPath = $stmt->fetchColumn();
        } catch (PDOException $e) {
            $storedPath = false;
        }
    } elseif ($downloadType === 'managed_form') {
        $stmt = $pdo->prepare("
            SELECT file_path
            FROM forms
            WHERE id = ? AND status = 'active' AND file_path LIKE 'uploads/forms/%'
            LIMIT 1
        ");
        $stmt->execute([$itemId]);
        $storedPath = $stmt->fetchColumn();
        $disposition = 'attachment';
    } elseif ($downloadType === 'application_template' && $page === 'apply') {
        /* Template for an initial application material (e.g. a letter of intent):
           available before applying, only for a program the applicant may apply to. */
        require_once __DIR__ . '/../config/program_info.php';
        require_once __DIR__ . '/../config/application_documents.php';
        $programId = (int)($_GET['program_id'] ?? 0);
        if (loadEligibleProgram($pdo, $programId, $userId)) {
            [$tplCols, $tplJoin] = appDocTemplateSql($pdo, 'pr');
            $stmt = $pdo->prepare("
                SELECT $tplCols
                FROM program_requirements pr
                $tplJoin
                WHERE pr.id = ? AND pr.program_id = ? AND " . prCol('pr', 'submit_with_application', '0') . " = 1
                LIMIT 1
            ");
            $stmt->execute([$itemId, $programId]);
            $storedPath = $stmt->fetchColumn();
        }
        $disposition = 'attachment';
    } elseif ($downloadType === 'pp_file' && $page === 'post_program') {
        /* One of the applicant's own post-program files */
        try {
            $stmt = $pdo->prepare('SELECT file_path FROM post_program_submissions WHERE id = ? AND user_id = ? LIMIT 1');
            $stmt->execute([$itemId, $userId]);
            $storedPath = $stmt->fetchColumn();
        } catch (PDOException $e) {
            $storedPath = false;
        }
    } elseif ($downloadType === 'travel_doc' && $page === 'travel_information') {
        /* The applicant's own travel document (e-ticket / itinerary / travel authority) */
        try {
            $stmt = $pdo->prepare('SELECT itinerary_path FROM travel_information WHERE id = ? AND user_id = ? LIMIT 1');
            $stmt->execute([$itemId, $userId]);
            $storedPath = $stmt->fetchColumn();
        } catch (PDOException $e) {
            $storedPath = false;
        }
    } elseif ($downloadType === 'pp_template' && $page === 'post_program') {
        /* Template from the Forms library for a post-program item */
        require_once __DIR__ . '/../config/post_program.php';
        $item = is_string($_GET['item'] ?? null) ? $_GET['item'] : '';
        $tpl  = ppTemplates($pdo)[$item] ?? null;
        if ($tpl) {
            $stmt = $pdo->prepare("SELECT file_path FROM forms WHERE id = ? AND status = 'active' AND file_path LIKE 'uploads/forms/%' LIMIT 1");
            $stmt->execute([$tpl['id']]);
            $storedPath = $stmt->fetchColumn();
        }
        $disposition = 'attachment';
    } else {
        http_response_code(400);
        exit('Invalid download request.');
    }

    $relativePath = is_string($storedPath) ? str_replace('\\', '/', $storedPath) : '';
    if ($relativePath === '' || str_starts_with($relativePath, '/') || preg_match('~(^|/)\.\.(/|$)~', $relativePath)) {
        http_response_code(404);
        exit('File not found.');
    }

    $uploadsRoot = realpath(__DIR__ . '/../uploads');
    $fullPath = realpath(__DIR__ . '/../' . $relativePath);
    if ($uploadsRoot === false || $fullPath === false || !str_starts_with($fullPath, $uploadsRoot . DIRECTORY_SEPARATOR) || !is_file($fullPath)) {
        http_response_code(404);
        exit('File not found.');
    }

    $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($fullPath) ?: 'application/octet-stream';
    ob_clean();
    header('Content-Type: ' . $mimeType);
    header('Content-Disposition: ' . $disposition . '; filename="' . basename($fullPath) . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($fullPath);
    exit;
}

$userName = trim((string)($user['first_name'] ?? 'Applicant'));

/* Automatic reminders: missing requirements, deadlines, announcements, ... (config/notify.php) */
require_once __DIR__ . '/../config/notify.php';
syncApplicantNotifications($pdo, $user);

/* Notifications page AJAX (mark one / all as read): answer with JSON before any page output */
if ($page === 'notifications' && $_SERVER['REQUEST_METHOD'] === 'POST'
    && in_array($_POST['action'] ?? '', ['mark_read', 'mark_all_read'], true)) {
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/json');
    if (!checkCsrf()) {
        echo json_encode(['success' => false, 'message' => 'Invalid session token.']);
        exit;
    }
    if ($_POST['action'] === 'mark_read') {
        $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?")->execute([(int)($_POST['id'] ?? 0), $userId]);
    } else {
        $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ?")->execute([$userId]);
    }
    echo json_encode(['success' => true]);
    exit;
}

/* Open a notification: mark it read, then go to the page it points to (portal links only) */
if ($page === 'notifications' && isset($_GET['open'])) {
    $openId = (int)$_GET['open'];
    $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?")->execute([$openId, $userId]);
    $target = '?page=notifications';
    if (notifySchema($pdo)['link']) {
        $st = $pdo->prepare("SELECT link FROM notifications WHERE id = ? AND user_id = ?");
        $st->execute([$openId, $userId]);
        $link = (string)$st->fetchColumn();
        if (preg_match('~^(\?page=[a-z_]+[A-Za-z0-9_=&%.\-]*(#[A-Za-z0-9_\-]+)?|\.\./public/website\.php(#[A-Za-z0-9_\-]+)?)$~', $link)) {
            $target = $link;
        }
    }
    header('Location: ' . (str_starts_with($target, '?') ? 'dashboard.php' . $target : $target));
    exit;
}

/* Fetch recent notifications + unread count */
$stmt = $pdo->prepare("SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 5");
$stmt->execute([$userId]);
$recentNotifs = $stmt->fetchAll(PDO::FETCH_ASSOC);

$stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
$stmt->execute([$userId]);
$unreadCount = (int)$stmt->fetchColumn();

/* Top bar title and icon for each page (falls back to the page key in words) */
$pageMeta = [
    'home'                  => ['Home', 'fa-house'],
    'available_programs'    => ['Available Programs', 'fa-globe'],
    'program_detail'        => ['Program Details', 'fa-globe'],
    'apply'                 => ['Apply', 'fa-pen-to-square'],
    'my_applications'       => ['My Applications', 'fa-file-lines'],
    'application_status'    => ['Application Status', 'fa-file-lines'],
    'my_application_detail' => ['Application Details', 'fa-file-lines'],
    'documents'             => ['Documents', 'fa-folder-open'],
    'forms_requirements'    => ['Forms & Templates', 'fa-file-signature'],
    'partner_directory'     => ['Partner Directory', 'fa-building-columns'],
    'mobility_schedule'     => ['Mobility Schedule', 'fa-calendar-days'],
    'travel_information'    => ['Mobility & Travel', 'fa-plane-departure'],
    'post_program'          => ['Post-program', 'fa-flag-checkered'],
    'notifications'         => ['Notifications', 'fa-bell'],
    'profile'               => ['My Profile', 'fa-user'],
    'settings'              => ['Account Settings', 'fa-gear'],
];
[$pageTitle, $pageIcon] = $pageMeta[$page] ?? [ucwords(str_replace('_', ' ', $page)), 'fa-circle'];
$userRole = $isInbound ? 'Inbound participant' : 'Applicant';

/* Notification type -> [icon tone, icon] (same mapping as the home page) */
$notifStyle = static function (string $type): array {
    return match ($type) {
        'approval'     => ['green', 'fa-circle-check'],
        'rejected'     => ['red',   'fa-circle-xmark'],
        'document'     => ['gold',  'fa-file-circle-exclamation'],
        'reminder'     => ['gold',  'fa-bell'],
        'announcement' => ['blue',  'fa-bullhorn'],
        default        => ['navy',  'fa-circle-info'],
    };
};

$pageStyles = [
    'available_programs' => ['available_programs.css'],
    'program_detail' => ['apply.css'],
    'apply' => ['apply.css'],
    'my_applications' => ['my_applications.css', 'approval_stepper.css'],
    'application_status' => ['my_applications.css', 'approval_stepper.css'],
    'my_application_detail' => ['my_applications.css', 'approval_stepper.css'],
    'profile' => ['profile.css'],
    'settings' => ['apply.css'],
    'post_program' => ['approval_stepper.css'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= h($pageTitle) ?> · PSU Internationalization</title>
    
    <!-- Fonts & Icons -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@500;600;700;800&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
    
    <!-- External CSS -->
    <link rel="stylesheet" href="../asset/css/user_accessibility.css">
    <link rel="stylesheet" href="../asset/css/upload_docs.css">
    <link rel="stylesheet" href="../asset/css/notifications.css">
    <link rel="stylesheet" href="../asset/css/user_dashboard.css">
    <?php foreach ($pageStyles[$page] ?? [] as $stylesheet): ?>
        <link rel="stylesheet" href="../asset/css/<?= h($stylesheet) ?>">
    <?php endforeach; ?>
    <!-- Applicant portal visual refresh (presentation only; loaded last so it styles the shell and home page) -->
    <link rel="stylesheet" href="../asset/css/applicant_portal.css">
    <!-- Design pass matching the reviewed mockup (presentation only; must stay last) -->
    <link rel="stylesheet" href="../asset/css/applicant_redesign.css">

    <!-- Chart.js -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

    <link rel="stylesheet" href="../asset/css/user/dashboard.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/dashboard.css') ?>">
    <link rel="stylesheet" href="../asset/css/responsive.css">
    <!-- Shared look of the portal: website colours, next step, quick menu for phones -->
    <link rel="stylesheet" href="../asset/css/user/portal_ui.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/portal_ui.css') ?>">
    <link rel="stylesheet" href="../asset/css/user/portal_mobile.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/portal_mobile.css') ?>" media="(max-width: 860px)">
    <!-- Safety: the phone menu stays hidden on a computer even if a CSS file is missing -->
    <style>@media (min-width: 861px) { .quick-nav { display: none !important; } }</style>
</head>
<body class="applicant-portal">

<a class="skip-link" href="#mainContent">Skip to main content</a>
<?php include __DIR__ . '/sidebar.php'; ?>

<main class="container" id="mainContent">
    <header class="topbar">
        <div class="topbar-left">
            <button class="sidebar-toggle" id="sidebarToggle" type="button" aria-label="Open menu" aria-controls="mainSidebar" aria-expanded="false">
                <i class="fa-solid fa-bars"></i>
            </button>
            <h1 class="topbar-title">
                <span class="topbar-title-icon" aria-hidden="true"><i class="fa-solid <?= h($pageIcon) ?>"></i></span>
                <span class="topbar-title-text"><?= h($pageTitle) ?></span>
            </h1>
        </div>
        
        <div class="topbar-actions">
            <!-- New-user help: reopens the welcome window (config/portal_guide.php) -->
            <button type="button" class="pg-help-link" data-open-welcome title="How the portal works"><i class="fa-regular fa-circle-question" aria-hidden="true"></i><span>How it works</span></button>
            <!-- Notification Bell -->
            <div class="notif-wrapper" id="notifWrapper">
                <button class="notification-bell<?= $unreadCount > 0 ? ' has-unread' : '' ?>" id="notifToggle" type="button"
                        aria-label="View notifications<?= $unreadCount > 0 ? ' (' . $unreadCount . ' unread)' : '' ?>" aria-expanded="false" aria-controls="notifDropdown">
                    <i class="fa-regular fa-bell"></i>
                    <?php if ($unreadCount > 0): ?>
                        <span class="badge"><?= $unreadCount > 9 ? '9+' : $unreadCount ?></span>
                    <?php endif; ?>
                </button>
                
                <div class="notif-dropdown" id="notifDropdown">
                    <div class="notif-header">
                        <h4>Notifications<?php if ($unreadCount > 0): ?> <span><?= $unreadCount ?> new</span><?php endif; ?></h4>
                        <a href="?page=notifications">View all</a>
                    </div>
                    <div class="notif-list">
                        <?php if (!empty($recentNotifs)): ?>
                            <?php foreach ($recentNotifs as $n): [$nTone, $nIcon] = $notifStyle((string)($n['type'] ?? '')); ?>
                                <a href="?page=notifications<?= !empty($n['link']) ? '&open=' . (int)$n['id'] : '' ?>" class="notif-item <?= empty($n['is_read']) ? 'unread' : '' ?>">
                                    <div class="notif-icon <?= h($nTone) ?>" aria-hidden="true">
                                        <i class="fa-solid <?= h($nIcon) ?>"></i>
                                    </div>
                                    <div class="notif-body">
                                        <strong><?= h($n['title']) ?></strong>
                                        <p><?= h($n['message'] ?? '') ?></p>
                                        <small><?= date('M d, g:i A', strtotime($n['created_at'])) ?></small>
                                    </div>
                                </a>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="notif-empty">
                                <i class="fa-regular fa-bell-slash"></i>
                                <p>No notifications yet.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- User Profile Dropdown -->
            <div class="user-dropdown-wrapper" id="userDropdownWrapper">
                <button class="user" id="userDropdownToggle" type="button" aria-expanded="false" aria-controls="userDropdownMenu" aria-label="Account menu for <?= h($userName) ?>">
                    <span class="user-avatar" aria-hidden="true"><?= h(strtoupper(substr($userName, 0, 1))) ?></span>
                    <span class="user-info">
                        <span class="user-name"><?= h($userName) ?></span>
                        <span class="user-role"><?= h($userRole) ?></span>
                    </span>
                    <i class="fa-solid fa-chevron-down dropdown-chevron"></i>
                </button>

                <div class="user-dropdown-menu" id="userDropdownMenu">
                    <div class="dropdown-header">
                        <strong><?= h($userName) ?></strong>
                        <small><?= h($user['email'] ?? $userRole) ?></small>
                    </div>
                    
                    <a href="?page=profile&tab=profile" class="dropdown-item">
                        <i class="fa-regular fa-user"></i> My Profile
                    </a>
                    <a href="?page=profile&tab=security" class="dropdown-item">
                        <i class="fa-solid fa-gear"></i> Account Settings
                    </a>
                    
                    <div class="dropdown-divider"></div>
                    
                    <a href="?page=profile&tab=danger" class="dropdown-item text-danger">
                        <i class="fa-solid fa-triangle-exclamation"></i> Danger Zone
                    </a>
                    
                    <div class="dropdown-divider"></div>
                    
                    <a href="../public/user_logout.php" class="dropdown-item text-danger">
                        <i class="fa-solid fa-arrow-right-from-bracket"></i> Logout
                    </a>
                </div>
            </div>
        </div>
    </header>

    <div class="page-body">
        <?php $guidePage = (string)$page; $guideFirstName = (string)($user['first_name'] ?? ''); /* pages may reuse $page / $user */ ?>
        <?php include __DIR__ . '/' . $route; ?>
        <?php
        /* New-user help: welcome window + "How this page works" (moved under the page title by its script) */
        require_once __DIR__ . '/../config/portal_guide.php';
        portalGuideRender($guidePage, (bool)$isInbound, (int)$userId, $guideFirstName, portalGuideContact($pdo));
        ?>
    </div>
</main>

<?php
/* Quick menu at the bottom of the screen, for phones and tablets (asset/css/user/portal_ui.css) */
$quickNav = $isInbound
    ? [['home', 'fa-house', 'Home', []], ['post_program', 'fa-flag-checkered', 'Reports', []],
       ['notifications', 'fa-bell', 'Updates', []], ['profile', 'fa-user', 'Profile', []]]
    : [['home', 'fa-house', 'Home', []], ['available_programs', 'fa-globe', 'Programs', ['program_detail', 'apply']],
       ['my_applications', 'fa-file-lines', 'Applications', ['application_status', 'my_application_detail']],
       ['documents', 'fa-folder-open', 'Documents', []]];
?>
<nav class="quick-nav" aria-label="Quick menu">
    <?php foreach ($quickNav as [$qPage, $qIcon, $qLabel, $qAlso]): $qOn = $guidePage === $qPage || in_array($guidePage, $qAlso, true); ?>
    <a href="?page=<?= h($qPage) ?>"<?= $qOn ? ' class="is-on" aria-current="page"' : '' ?>><i class="fa-solid <?= h($qIcon) ?>" aria-hidden="true"></i><?= h($qLabel) ?></a>
    <?php endforeach; ?>
    <button type="button" onclick="event.stopPropagation(); document.getElementById('sidebarToggle').click()" aria-controls="mainSidebar"><i class="fa-solid fa-bars" aria-hidden="true"></i>Menu</button>
</nav>

<script src="../asset/js/sidebar.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/sidebar.js') ?>"></script>
<script src="../asset/js/applicant_portal.js"></script>
<script src="../asset/js/user_scrollspy.js"></script>
<script src="../asset/js/user/dashboard.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/user/dashboard.js') ?>"></script>
</body>
</html>