<?php
/* Opened by itself: go to the dashboard, which connects the database and shows this page */
if (!isset($pdo, $userId) || !($pdo instanceof PDO)) {
    header('Location: user_dashboard.php?page=home');
    exit;
}
/** @var PDO $pdo */
$currentPage = $page ?? 'home';

/* aria-current: "page" on the exact page, "true" when a related sub-page is open. */
$ariaCurrent = static function (array $group) use ($currentPage): string {
    if (!in_array($currentPage, $group, true)) {
        return '';
    }
    return $currentPage === $group[0] ? ' aria-current="page"' : ' aria-current="true"';
};

$gHome      = ['home'];
$gPrograms  = ['available_programs', 'program_detail'];
$gApps      = ['my_applications', 'application_status', 'my_application_detail'];
$gDocs      = ['documents'];
$gForms     = ['forms_requirements'];
$gTravel    = ['travel_information'];

/* Same approval rule as the dashboard (config/journey.php): approved, traveling and
   completed applications all count as "past approval". The fallback list is used only
   if journey.php could not be loaded. */
if (!function_exists('wfPassedApproval') && is_file(__DIR__ . '/../config/journey.php')) {
    require_once __DIR__ . '/../config/journey.php';
}
$sbPassedApproval = static function (string $status): bool {
    if (function_exists('wfPassedApproval')) {
        return (bool)wfPassedApproval($status);
    }
    return in_array(strtolower(trim($status)), ['approved', 'traveling', 'completed'], true);
};

$sbUserId    = (int)($_SESSION['user_id'] ?? 0);
$sbIsInbound = !empty($isInbound);
$sbHasDb     = $sbUserId > 0 && function_exists('db');
$sbNextFlight = null;   // days until the next departure in travel_information

/* Mobility pages open only after an application is approved.
   A page that already knows this can set $hasApprovedApplication before including the sidebar.
   NOTE: this only decides how the menu looks. Each mobility page must check approval itself. */
if (!isset($hasApprovedApplication)) {
    $hasApprovedApplication = false;
    if ($sbHasDb && !$sbIsInbound) {
        try {
            $sbStmt = db()->prepare("SELECT status FROM applications WHERE applicant_id = ?");
            $sbStmt->execute([$sbUserId]);
            foreach ($sbStmt->fetchAll(PDO::FETCH_COLUMN) as $sbStatus) {
                if ($sbPassedApproval((string)$sbStatus)) {
                    $hasApprovedApplication = true;
                    break;
                }
            }
        } catch (Throwable $e) {
            error_log('sidebar approved check: ' . $e->getMessage());
            $hasApprovedApplication = true;   // never lock people out of the menu because of a query problem
        }
    }
}

/* Next departure, shown as a countdown on "Mobility & travel" (outbound only).
   Cancelled ('rejected') and completed trips are skipped. If travel_status has not been
   added yet (travel_information_columns.sql), every upcoming trip counts. */
if (!$sbIsInbound && $hasApprovedApplication && $sbHasDb) {
    $sbFlightSql = "SELECT MIN(departure_date) FROM travel_information
                    WHERE user_id = ? AND departure_date >= ?";
    $sbFlightArgs = [$sbUserId, date('Y-m-d')];
    try {
        try {
            $sbStmt = db()->prepare($sbFlightSql . " AND LOWER(COALESCE(travel_status, '')) NOT IN ('rejected', 'completed')");
            if (!$sbStmt || !$sbStmt->execute($sbFlightArgs)) {
                throw new RuntimeException('travel_status filter unavailable');
            }
        } catch (Throwable $e) {
            $sbStmt = db()->prepare($sbFlightSql);   // older table without travel_status
            $sbStmt->execute($sbFlightArgs);
        }
        $sbDate = $sbStmt->fetchColumn();
        if ($sbDate) {
            $sbNextFlight = (int)round((strtotime((string)$sbDate) - strtotime(date('Y-m-d'))) / 86400);
        }
    } catch (Throwable $e) {
        error_log('sidebar next flight: ' . $e->getMessage());
    }
}
$sbFlightLabel = $sbNextFlight === null ? '' : ($sbNextFlight === 0 ? 'Today' : ($sbNextFlight === 1 ? '1 day' : $sbNextFlight . ' days'));

/* Unread notifications badge: works whether or not the page counted them before including the sidebar */
if (!isset($unreadCount) && $sbHasDb) {
    try {
        $sbStmt = db()->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
        $sbStmt->execute([$sbUserId]);
        $unreadCount = (int)$sbStmt->fetchColumn();
    } catch (Throwable $e) {
        error_log('sidebar unread count: ' . $e->getMessage());
        $unreadCount = 0;
    }
}

/* A locked menu item: visible, but it explains why it can't be opened yet */
$lockedLink = static function (string $icon, string $label): void {
    echo '<span class="nav-link is-locked" role="link" aria-disabled="true" tabindex="0" '
       . 'title="Opens after your application is approved">'
       . '<i class="' . htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') . '" aria-hidden="true"></i> '
       . '<span>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>'
       . '<i class="fa-solid fa-lock nav-lock" aria-hidden="true"></i>'
       . '<span class="sr-only"> (opens after your application is approved)</span></span>';
};
?>
<link rel="stylesheet" href="../asset/css/user/user_sidebar.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/user_sidebar.css') ?>">
<aside class="sidebar" id="mainSidebar" aria-label="Applicant navigation">
    <a class="brand" href="?page=home">
        <span class="brand-logo"><img src="../asset/img/psu_logo.png" alt="" onerror="this.parentNode.classList.add('nologo')"><b>PSU</b></span>
        <span class="brand-text">
            <b>Internationalization</b>
            <small><?= $sbIsInbound ? 'Inbound participant portal' : 'Applicant portal' ?></small>
        </span>
    </a>

    <nav class="sidebar-nav" aria-label="Main">
        <div class="nav-section">Main</div>
        <a href="?page=home" class="nav-link <?= $currentPage === 'home' ? 'active' : '' ?>"<?= $ariaCurrent($gHome) ?>>
            <i class="fa-solid fa-house" aria-hidden="true"></i> <span>Home</span>
        </a>
        <?php if ($sbIsInbound): ?>
        <!-- Inbound participant: no pre-registration; the office assigned the PSU program -->
        <a href="?page=post_program" class="nav-link <?= $currentPage === 'post_program' ? 'active' : '' ?>"<?= $ariaCurrent(['post_program']) ?>>
            <i class="fa-solid fa-flag-checkered" aria-hidden="true"></i> <span>Post-program</span>
        </a>
        <?php else: ?>
        <a href="?page=available_programs" class="nav-link <?= in_array($currentPage, $gPrograms, true) ? 'active' : '' ?>"<?= $ariaCurrent($gPrograms) ?>>
            <i class="fa-solid fa-globe" aria-hidden="true"></i> <span>Available programs</span>
        </a>

        <div class="nav-section">My application</div>
        <a href="?page=my_applications" class="nav-link <?= in_array($currentPage, $gApps, true) ? 'active' : '' ?>"<?= $ariaCurrent($gApps) ?>>
            <i class="fa-regular fa-file-lines" aria-hidden="true"></i> <span>My applications</span>
        </a>
        <a href="?page=documents" class="nav-link <?= in_array($currentPage, $gDocs, true) ? 'active' : '' ?>"<?= $ariaCurrent($gDocs) ?>>
            <i class="fa-solid fa-folder-open" aria-hidden="true"></i> <span>Documents</span>
        </a>
        <a href="?page=forms_requirements" class="nav-link <?= in_array($currentPage, $gForms, true) ? 'active' : '' ?>"<?= $ariaCurrent($gForms) ?>>
            <i class="fa-solid fa-file-signature" aria-hidden="true"></i> <span>Forms &amp; templates</span>
        </a>

        <div class="nav-section">My trip</div>
        <?php if ($hasApprovedApplication): ?>
        <a href="?page=travel_information" class="nav-link <?= $currentPage === 'travel_information' ? 'active' : '' ?>"<?= $ariaCurrent($gTravel) ?>>
            <i class="fa-solid fa-plane-departure" aria-hidden="true"></i> <span>Mobility &amp; travel</span>
            <?php if ($sbFlightLabel !== ''): $sbFlightText = $sbNextFlight === 0 ? 'today' : 'in ' . $sbFlightLabel; ?>
                <em class="nav-countdown" title="Your flight departs <?= htmlspecialchars($sbFlightText, ENT_QUOTES, 'UTF-8') ?>" aria-label="Flight <?= htmlspecialchars($sbFlightText, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($sbFlightLabel, ENT_QUOTES, 'UTF-8') ?></em>
            <?php endif; ?>
        </a>
        <a href="?page=post_program" class="nav-link <?= $currentPage === 'post_program' ? 'active' : '' ?>"<?= $ariaCurrent(['post_program']) ?>>
            <i class="fa-solid fa-flag-checkered" aria-hidden="true"></i> <span>Post-program</span>
        </a>
        <?php else: /* before approval: both show with a lock */ ?>
        <?php $lockedLink('fa-solid fa-plane-departure', 'Mobility & travel'); ?>
        <?php $lockedLink('fa-solid fa-flag-checkered', 'Post-program'); ?>
        <?php endif; ?>
        <?php endif; ?>

        <div class="nav-section">Account</div>
        <a href="?page=notifications" class="nav-link <?= $currentPage === 'notifications' ? 'active' : '' ?>"<?= $ariaCurrent(['notifications']) ?>>
            <i class="fa-regular fa-bell" aria-hidden="true"></i> <span>Notifications</span>
            <?php if (!empty($unreadCount)): ?><em aria-label="<?= (int)$unreadCount ?> unread"><?= (int)$unreadCount ?></em><?php endif; ?>
        </a>
        <a href="?page=profile" class="nav-link <?= $currentPage === 'profile' ? 'active' : '' ?>"<?= $ariaCurrent(['profile']) ?>>
            <i class="fa-regular fa-user" aria-hidden="true"></i> <span>My profile</span>
        </a>
    </nav>

    <div class="sidebar-foot">&copy; <?= date('Y') ?> Pangasinan State University<br>Internationalization Office</div>
</aside>