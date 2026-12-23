<?php
$currentPage = $page ?? 'home';

/* In-page sections shown as sub-items under the active menu entry.
   asset/js/user_scrollspy.js highlights the one in view and hides any
   item whose target id is not present on the page. */
$sectionsDocs  = [['required-documents', 'Checklist'], ['passport', 'Passport']];
$sectionsForms = [['program-forms', 'Program forms'], ['other-forms', 'Other forms']];
$pageSections = [
    'documents'             => $sectionsDocs,
    'forms_requirements'    => $sectionsForms,
    'program_detail'        => [['program-description', 'Description'], ['program-requirements', 'Requirements']],
    'my_application_detail' => [['application-details', 'Details'], ['application-requirements', 'Requirements']],
    'travel_information'    => [['mobility-progress', 'Progress'], ['mobility-info', 'Mobility Info'], ['travel-info', 'Travel'], ['passport', 'Passport'], ['travel-documents', 'Documents']],
    'home'                  => [['travel-info', 'My flight'], ['action-needed', 'Needs attention'], ['my-progress', 'My progress']],
];

/* aria-current: "page" on the exact page, "true" when a related sub-page is open. */
$ariaCurrent = static function (array $group) use ($currentPage): string {
    if (!in_array($currentPage, $group, true)) {
        return '';
    }
    return $currentPage === $group[0] ? ' aria-current="page"' : ' aria-current="true"';
};

$renderSubnav = static function (array $group) use ($currentPage, $pageSections): void {
    if (!in_array($currentPage, $group, true) || empty($pageSections[$currentPage])) {
        return;
    }
    echo '<ul class="nav-subnav" aria-label="On this page">';
    foreach ($pageSections[$currentPage] as [$id, $label]) {
        $safeId = htmlspecialchars($id, ENT_QUOTES, 'UTF-8');
        echo '<li><a class="nav-sublink" href="#' . $safeId . '" data-target="' . $safeId . '">'
           . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a></li>';
    }
    echo '</ul>';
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
<link rel="stylesheet" href="../asset/css/sidebar_theme.css">
<?php /* Sidebar look, loaded after sidebar_theme.css and scoped to #mainSidebar so it wins.
         Colours follow the public website and sign-in pages: blue #2f62c9 blending to
         PSU blue #1d3f93, gold #f0b429, glass icon tiles.
         These rules can move into sidebar_theme.css later to avoid a flash of unstyled content. */ ?>
<style>
#mainSidebar{
  --sb-navy:var(--psu-navy,#0c1f4a);--sb-mid:#12296b;--sb-blue:var(--psu-blue,#1d3f93);
  --sb-gold:var(--psu-gold,#f0b429);--sb-gold-light:var(--psu-gold-light,#f6cf6b);
  --sb-text:rgba(255,255,255,.86);--sb-muted:rgba(255,255,255,.66);--sb-line:rgba(255,255,255,.12);
  --sb-glass:rgba(255,255,255,.08);--sb-glass-line:rgba(255,255,255,.16);
  background:
    radial-gradient(320px 260px at 100% 0%,rgba(240,180,41,.22),transparent 62%),
    radial-gradient(rgba(255,255,255,.10) 1px,transparent 1px) 0 0/20px 20px,
    linear-gradient(180deg,#2f62c9 0%,#1d3f93 55%,#17306b 100%) !important;
  color:var(--sb-text);
  border-right:0 !important;
  box-shadow:6px 0 24px -12px rgba(12,31,74,.55);
  scrollbar-width:thin;scrollbar-color:rgba(255,255,255,.22) transparent;
}
#mainSidebar::-webkit-scrollbar{width:6px}
#mainSidebar::-webkit-scrollbar-thumb{background:rgba(255,255,255,.22);border-radius:999px}

/* ---------- Brand ---------- */
#mainSidebar .brand{display:flex;align-items:center;gap:12px;padding:4px 6px 20px;margin-bottom:14px;color:#fff;border-bottom:1px solid var(--sb-line);text-decoration:none}
#mainSidebar .brand-logo{width:46px;height:46px;flex-shrink:0;border-radius:50%;background:#fff;
  box-shadow:0 0 0 3px rgba(255,255,255,.14),0 0 0 4px var(--sb-gold),0 10px 22px -10px rgba(0,0,0,.6);transition:transform .25s}
#mainSidebar .brand:hover .brand-logo{transform:rotate(-6deg) scale(1.04)}
#mainSidebar .brand-text{min-width:0}
#mainSidebar .brand-text b{display:block;color:#fff;font:800 1rem/1.2 var(--font-heading,'Plus Jakarta Sans',sans-serif);letter-spacing:-.01em;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
#mainSidebar .brand-text small{display:block;margin-top:4px;color:var(--sb-gold);font-size:.68rem;font-weight:700;letter-spacing:.12em;text-transform:uppercase}

/* ---------- Section labels: gold, with a fading rule ---------- */
#mainSidebar .nav-section{display:flex;align-items:center;gap:10px;margin:18px 10px 6px;color:var(--sb-gold);
  font-size:.66rem;font-weight:800;letter-spacing:.14em;text-transform:uppercase}
#mainSidebar .nav-section::after{content:"";flex:1;height:1px;background:linear-gradient(90deg,var(--sb-line),transparent)}
#mainSidebar .nav-section:first-child{margin-top:4px}

/* ---------- Links ---------- */
#mainSidebar .sidebar-nav{gap:3px}
#mainSidebar .nav-link{position:relative;display:flex;align-items:center;gap:12px;padding:7px 10px;border:1px solid transparent;border-radius:12px;
  color:var(--sb-text);font-size:.9rem;font-weight:500;line-height:1.3;text-decoration:none;transition:background .2s,border-color .2s,color .2s,transform .2s}
#mainSidebar .nav-link > span{flex:1;min-width:0}
/* Icon tiles: same size everywhere, glass like the sign-in step cards */
#mainSidebar .nav-link > i:first-child{width:34px;height:34px;flex:0 0 34px;display:inline-grid;place-items:center;border-radius:10px;
  font-size:.9rem;color:#fff;background-color:var(--sb-glass);box-shadow:inset 0 0 0 1px var(--sb-glass-line);transition:background .2s,color .2s,transform .2s}
#mainSidebar .nav-link:hover{background:var(--sb-glass);border-color:var(--sb-glass-line);color:#fff}
#mainSidebar .nav-link:hover > i:first-child{color:var(--sb-gold);transform:translateX(2px)}
/* Active: brighter glass card, gold bar on the edge, gold tile with a navy icon */
#mainSidebar .nav-link.active{background:#fff;border-color:transparent;color:var(--sb-blue);font-weight:700;box-shadow:0 12px 26px -14px rgba(5,15,45,.7)}
#mainSidebar .nav-link.active:hover{background:#fff;color:var(--sb-blue)}
#mainSidebar .nav-link:not(.active):not(.is-locked):hover{transform:translateX(3px)}
#mainSidebar .nav-link.active::before{content:"";position:absolute;left:-16px;top:50%;width:4px;height:60%;transform:translateY(-50%);background:var(--sb-gold);border-radius:0 4px 4px 0}
#mainSidebar .nav-link.active > i:first-child{background:linear-gradient(160deg,#2f62c9,#1d3f93);color:var(--sb-gold);box-shadow:0 8px 18px -8px rgba(29,63,147,.8);transform:none}
#mainSidebar .nav-link.active em{background:var(--sb-blue);color:#fff;box-shadow:none}
#mainSidebar .nav-link.active em.nav-countdown{background:#eef3fb;color:var(--sb-blue);box-shadow:inset 0 0 0 1px #d3ddef}

/* Badges: unread count and flight countdown */
#mainSidebar .nav-link em{display:inline-grid;place-items:center;min-width:22px;height:22px;padding:0 8px;border-radius:999px;
  background:var(--sb-gold);color:var(--sb-navy);font:800 .7rem var(--font-heading,'Plus Jakarta Sans',sans-serif);font-style:normal;white-space:nowrap;
  box-shadow:0 4px 12px -4px rgba(240,180,41,.7)}
#mainSidebar .nav-link em.nav-countdown{background:rgba(240,180,41,.16);color:var(--sb-gold-light);box-shadow:inset 0 0 0 1px rgba(240,180,41,.45)}

/* ---------- "On this page" sub-links ---------- */
#mainSidebar .nav-subnav{display:none !important;flex-direction:column;gap:2px;list-style:none;margin:4px 0 8px 27px;padding:0 0 0 14px;border-left:1px dashed rgba(255,255,255,.22)}
#mainSidebar .nav-subnav[hidden],#mainSidebar .nav-subnav li[hidden]{display:none}
#mainSidebar .nav-sublink{position:relative;display:block;padding:6px 10px;border-radius:8px;color:var(--sb-muted);font-size:.8rem;font-weight:500;text-decoration:none;transition:background .2s,color .2s}
#mainSidebar .nav-sublink::before{content:"";position:absolute;left:-18px;top:50%;width:7px;height:7px;transform:translateY(-50%);border-radius:50%;
  background:var(--sb-navy);box-shadow:inset 0 0 0 1.5px rgba(255,255,255,.35)}
#mainSidebar .nav-sublink:hover{color:#fff;background:var(--sb-glass)}
#mainSidebar .nav-sublink.is-current{color:var(--sb-gold);background:rgba(240,180,41,.12);font-weight:700}
#mainSidebar .nav-sublink.is-current::before{background:var(--sb-gold);box-shadow:0 0 0 3px rgba(240,180,41,.25)}

/* ---------- Locked items until approval ---------- */
#mainSidebar .nav-link.is-locked{opacity:.6;cursor:not-allowed}
#mainSidebar .nav-link.is-locked:hover{background:transparent;border-color:transparent;color:var(--sb-text)}
#mainSidebar .nav-link.is-locked:hover > i:first-child{color:#fff;transform:none}
#mainSidebar .nav-link .nav-lock{margin-left:auto;width:auto;height:auto;font-size:11px;color:var(--sb-gold-light);background:none;box-shadow:none}
#mainSidebar .nav-locked-note{display:flex;gap:8px;align-items:flex-start;margin:6px 4px 4px;padding:10px 12px;border-radius:10px;
  background:rgba(240,180,41,.12);border:1px solid rgba(240,180,41,.28);color:#fff;font-size:.74rem;line-height:1.45}
#mainSidebar .nav-locked-note i{margin-top:2px;color:var(--sb-gold);background:none;box-shadow:none}

/* ---------- Footer and bottom strip ---------- */
#mainSidebar .sidebar-foot{margin-top:18px;padding:14px 8px 4px;border-top:1px solid var(--sb-line);color:var(--sb-muted);font-size:.7rem;line-height:1.55}
#mainSidebar::after{background:linear-gradient(90deg,var(--sb-gold),var(--sb-gold-light),var(--sb-gold))}
/* Unread badge pulses softly; the brand logo ring turns slowly */
#mainSidebar .nav-link em:not(.nav-countdown){animation:sbBadge 2.4s ease-out infinite}
#mainSidebar .brand-logo{position:relative}
#mainSidebar .brand-logo::after{content:"";position:absolute;inset:-7px;border-radius:50%;border:1.5px dashed rgba(240,180,41,.6);animation:sbSpin 24s linear infinite;pointer-events:none}
@keyframes sbBadge{0%{box-shadow:0 0 0 0 rgba(240,180,41,.55)}80%,100%{box-shadow:0 0 0 7px rgba(240,180,41,0)}}
@keyframes sbSpin{to{transform:rotate(360deg)}}

/* ---------- Keyboard focus ---------- */
#mainSidebar a:focus-visible,#mainSidebar .nav-link.is-locked:focus-visible{outline:3px solid var(--sb-gold);outline-offset:2px}
#mainSidebar .sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);border:0}

@media (prefers-reduced-motion:reduce){
  #mainSidebar .nav-link,#mainSidebar .nav-link > i:first-child,#mainSidebar .brand-logo,#mainSidebar .nav-sublink{transition:none}
  #mainSidebar .nav-link:hover > i:first-child,#mainSidebar .brand:hover .brand-logo,#mainSidebar .nav-link:not(.active):not(.is-locked):hover{transform:none}
  #mainSidebar .nav-link em,#mainSidebar .brand-logo::after{animation:none}
}
</style>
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
        <?php $renderSubnav($gHome); ?>
        <?php if ($sbIsInbound): ?>
        <!-- Inbound participant: no pre-registration; the office assigned the PSU program -->
        <div class="nav-section">My PSU stay</div>
        <a href="?page=post_program" class="nav-link <?= $currentPage === 'post_program' ? 'active' : '' ?>"<?= $ariaCurrent(['post_program']) ?>>
            <i class="fa-solid fa-flag-checkered" aria-hidden="true"></i> <span>Post-program</span>
        </a>
        <?php else: ?>
        <a href="?page=available_programs" class="nav-link <?= in_array($currentPage, $gPrograms, true) ? 'active' : '' ?>"<?= $ariaCurrent($gPrograms) ?>>
            <i class="fa-solid fa-globe" aria-hidden="true"></i> <span>Available programs</span>
        </a>
        <?php $renderSubnav($gPrograms); ?>

        <div class="nav-section">My application</div>
        <a href="?page=my_applications" class="nav-link <?= in_array($currentPage, $gApps, true) ? 'active' : '' ?>"<?= $ariaCurrent($gApps) ?>>
            <i class="fa-regular fa-file-lines" aria-hidden="true"></i> <span>My applications</span>
        </a>
        <?php $renderSubnav($gApps); ?>
        <a href="?page=documents" class="nav-link <?= in_array($currentPage, $gDocs, true) ? 'active' : '' ?>"<?= $ariaCurrent($gDocs) ?>>
            <i class="fa-solid fa-folder-open" aria-hidden="true"></i> <span>Documents</span>
        </a>
        <?php $renderSubnav($gDocs); ?>
        <a href="?page=forms_requirements" class="nav-link <?= in_array($currentPage, $gForms, true) ? 'active' : '' ?>"<?= $ariaCurrent($gForms) ?>>
            <i class="fa-solid fa-file-signature" aria-hidden="true"></i> <span>Forms &amp; templates</span>
        </a>
        <?php $renderSubnav($gForms); ?>

        <div class="nav-section">My mobility</div>
        <?php if ($hasApprovedApplication): ?>
        <a href="?page=travel_information" class="nav-link <?= $currentPage === 'travel_information' ? 'active' : '' ?>"<?= $ariaCurrent($gTravel) ?>>
            <i class="fa-solid fa-plane-departure" aria-hidden="true"></i> <span>Mobility &amp; travel</span>
            <?php if ($sbFlightLabel !== ''): $sbFlightText = $sbNextFlight === 0 ? 'today' : 'in ' . $sbFlightLabel; ?>
                <em class="nav-countdown" title="Your flight departs <?= htmlspecialchars($sbFlightText, ENT_QUOTES, 'UTF-8') ?>" aria-label="Flight <?= htmlspecialchars($sbFlightText, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($sbFlightLabel, ENT_QUOTES, 'UTF-8') ?></em>
            <?php endif; ?>
        </a>
        <?php $renderSubnav($gTravel); ?>
        <a href="?page=post_program" class="nav-link <?= $currentPage === 'post_program' ? 'active' : '' ?>"<?= $ariaCurrent(['post_program']) ?>>
            <i class="fa-solid fa-flag-checkered" aria-hidden="true"></i> <span>Post-program</span>
        </a>
        <?php else: ?>
        <?php $lockedLink('fa-solid fa-plane-departure', 'Mobility & travel'); ?>
        <?php $lockedLink('fa-solid fa-flag-checkered', 'Post-program'); ?>
        <p class="nav-locked-note"><i class="fa-solid fa-lock" aria-hidden="true"></i> These open once your application is approved.</p>
        <?php endif; ?>
        <?php endif; ?>

        <div class="nav-section">Updates</div>
        <a href="?page=notifications" class="nav-link <?= $currentPage === 'notifications' ? 'active' : '' ?>"<?= $ariaCurrent(['notifications']) ?>>
            <i class="fa-regular fa-bell" aria-hidden="true"></i> <span>Notifications</span>
            <?php if (!empty($unreadCount)): ?><em aria-label="<?= (int)$unreadCount ?> unread"><?= (int)$unreadCount ?></em><?php endif; ?>
        </a>

        <div class="nav-section">Account</div>
        <a href="?page=profile" class="nav-link <?= $currentPage === 'profile' ? 'active' : '' ?>"<?= $ariaCurrent(['profile']) ?>>
            <i class="fa-regular fa-user" aria-hidden="true"></i> <span>My profile</span>
        </a>
    </nav>

    <div class="sidebar-foot">&copy; <?= date('Y') ?> Pangasinan State University<br>Internationalization Office</div>
</aside>