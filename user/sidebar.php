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
    'home'                  => [['action-needed', 'Needs attention'], ['my-progress', 'My progress']],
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
?>
<link rel="stylesheet" href="../asset/css/sidebar-theme.css">
<aside class="sidebar" id="mainSidebar" aria-label="Applicant navigation">
    <a class="brand" href="?page=home">
        <span class="brand-logo"><img src="../asset/img/psu_logo.png" alt="" onerror="this.parentNode.classList.add('nologo')"><b>PSU</b></span>
        <span class="brand-text">
            <b>Internationalization</b>
            <small><?= !empty($isInbound) ? 'Inbound participant portal' : 'Applicant portal' ?></small>
        </span>
    </a>

    <nav class="sidebar-nav" aria-label="Main">
        <div class="nav-section">Main</div>
        <a href="?page=home" class="nav-link <?= $currentPage === 'home' ? 'active' : '' ?>"<?= $ariaCurrent($gHome) ?>>
            <i class="fa-solid fa-house" aria-hidden="true"></i> <span>Dashboard</span>
        </a>
        <?php $renderSubnav($gHome); ?>
        <?php if (!empty($isInbound)): ?>
        <!-- Inbound participant: no pre-registration; the office assigned the PSU program -->
        <div class="nav-section">My PSU stay</div>
        <a href="?page=post_program" class="nav-link <?= $currentPage === 'post_program' ? 'active' : '' ?>"<?= $ariaCurrent(['post_program']) ?>>
            <i class="fa-solid fa-flag-checkered" aria-hidden="true"></i> <span>Post-program</span>
        </a>
        <?php else: ?>
        <a href="?page=available_programs" class="nav-link <?= in_array($currentPage, $gPrograms) ? 'active' : '' ?>"<?= $ariaCurrent($gPrograms) ?>>
            <i class="fa-solid fa-globe" aria-hidden="true"></i> <span>Available programs</span>
        </a>
        
        <?php $renderSubnav($gPrograms); ?>
        <div class="nav-section">My application</div>
        <a href="?page=my_applications" class="nav-link <?= in_array($currentPage, $gApps) ? 'active' : '' ?>"<?= $ariaCurrent($gApps) ?>>
            <i class="fa-regular fa-file-lines" aria-hidden="true"></i> <span>My applications</span>
        </a>
        <?php $renderSubnav($gApps); ?>
        <a href="?page=documents" class="nav-link <?= in_array($currentPage, $gDocs) ? 'active' : '' ?>"<?= $ariaCurrent($gDocs) ?>>
            <i class="fa-solid fa-folder-open" aria-hidden="true"></i> <span>Documents</span>
        </a>
        <?php $renderSubnav($gDocs); ?>
        <a href="?page=forms_requirements" class="nav-link <?= in_array($currentPage, $gForms) ? 'active' : '' ?>"<?= $ariaCurrent($gForms) ?>>
            <i class="fa-solid fa-file-signature" aria-hidden="true"></i> <span>Forms &amp; templates</span>
        </a>
        <?php $renderSubnav($gForms); ?>
        <a href="?page=mobility_schedule" class="nav-link <?= $currentPage === 'mobility_schedule' ? 'active' : '' ?>"<?= $ariaCurrent(['mobility_schedule']) ?>>
            <i class="fa-regular fa-calendar-days" aria-hidden="true"></i> <span>Mobility schedule</span>
        </a>
        <a href="?page=travel_information" class="nav-link <?= $currentPage === 'travel_information' ? 'active' : '' ?>"<?= $ariaCurrent($gTravel) ?>>
            <i class="fa-solid fa-plane-departure" aria-hidden="true"></i> <span>Mobility &amp; travel</span>
        </a>
        <?php $renderSubnav($gTravel); ?>
        <a href="?page=post_program" class="nav-link <?= $currentPage === 'post_program' ? 'active' : '' ?>"<?= $ariaCurrent(['post_program']) ?>>
            <i class="fa-solid fa-flag-checkered" aria-hidden="true"></i> <span>Post-program</span>
        </a>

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