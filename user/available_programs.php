<?php
require_once __DIR__ . '/../config/program_info.php';

if (!isset($pdo, $userId, $user) || !($pdo instanceof PDO)) {
    header('Location: dashboard.php?page=available_programs');
    exit;
}

$message = '';
$msgType = '';

/* Fetch available programs for the grid */
try {
    $stmt = $pdo->prepare("
        SELECT
            p.*,
            country.country_name,
            EXISTS(
                SELECT 1
                FROM applications a
                WHERE a.applicant_id = ? AND a.program_id = p.id
            ) AS already_applied
        FROM programs p
        INNER JOIN users applicant ON applicant.id = ?
        LEFT JOIN degree_programs degree
            ON degree.campus_id = applicant.campus_id
           AND degree.program_name = applicant.program
        LEFT JOIN countries country ON country.id = p.country_id
        WHERE p.status IN ('Active', 'Upcoming')
        AND " . programApplicationWindowSql() . "
        AND " . programEligibilitySql() . "
        ORDER BY p.start_date, p.program_name
    ");

    $stmt->execute([$userId, $userId]);
    $programs = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Card facts: type, eligible groups, slots.
    $today = date('Y-m-d');
    $apDay = static function ($v): string {
        $v = trim((string)$v);
        if ($v === '' || strpos($v, '0000-00-00') === 0) return '';
        $ts = strtotime($v);
        return $ts ? date('Y-m-d', $ts) : '';
    };
    foreach ($programs as &$prog) {
        $prog['types']  = programTypeList($prog);
        $prog['groups'] = programParticipantGroups($prog);
        $prog['slots_info'] = programSlots($pdo, $prog);

        /* Application dates: same rules as the Apply page and the application form */
        $pStart = $apDay($prog['start_date'] ?? '');
        $pEnd   = $apDay($prog['end_date'] ?? '');
        $aStart = $apDay($prog['application_start_date'] ?? '');
        $aEnd   = $apDay($prog['application_end_date'] ?? '');
        $nice   = static fn(string $d): string => date('M d, Y', strtotime($d));
        $closed = '';
        if ($pEnd !== '' && $today > $pEnd)                  $closed = 'Ended ' . $nice($pEnd);
        elseif ($aStart !== '' && $today < $aStart)          $closed = 'Opens ' . $nice($aStart);
        elseif ($aEnd !== '' && $today > $aEnd)              $closed = 'Closed ' . $nice($aEnd);
        elseif ($aEnd === '' && $pStart !== '' && $today >= $pStart) $closed = 'Already started';
        $prog['closed_reason'] = $closed;
        $prog['apply_end']     = $aEnd;
        $prog['days_left']     = $aEnd !== '' ? (int)floor((strtotime($aEnd) - strtotime($today)) / 86400) : null;
    }
    unset($prog);

    /* Open programs first (soonest deadline first), then applied, full and closed */
    $rank = static function (array $p): int {
        if (!empty($p['already_applied'])) return 1;
        if ($p['closed_reason'] !== '')     return 3;
        if ($p['slots_info'] !== null && $p['slots_info']['left'] <= 0) return 2;
        return 0;
    };
    usort($programs, static fn($a, $b) => [$rank($a), $a['apply_end'] === '' ? 1 : 0, $a['apply_end'], (string)$a['start_date'], (string)$a['program_name']]
                                        <=> [$rank($b), $b['apply_end'] === '' ? 1 : 0, $b['apply_end'], (string)$b['start_date'], (string)$b['program_name']]);
    $openForYou = count(array_filter($programs, static fn($p) => $rank($p) === 0));

} catch (PDOException $e) {
    error_log('Error loading programs: ' . $e->getMessage());
    $programs = [];
    $message = 'Unable to load programs right now. Please try again later.';
    $msgType = 'error';
}
$openForYou = $openForYou ?? 0;

/* Programs are matched to the profile (campus, degree program, participant type). Without these,
   the list comes back empty and "No programs available" was misleading. */
$apType = strtolower(trim((string)($user['account_type'] ?? '')));
$apNonTeaching = in_array($apType, ['non-teaching', 'non_teaching', 'nonteaching', 'staff'], true);
$profileGaps = [];
if ((int)($user['campus_id'] ?? 0) <= 0)                            $profileGaps[] = 'PSU campus';
if (!$apNonTeaching && trim((string)($user['program'] ?? '')) === '') $profileGaps[] = 'degree program';
if ($apType === '')                                                  $profileGaps[] = 'participant type';
?>

<!-- UI: stylesheet for this page (path is relative to user/dashboard.php) -->
<link rel="stylesheet" href="../asset/css/available_programs_ui.css">
<?php /* Look for this page, loaded after available_programs_ui.css and scoped to .ap-page and
         #programModal so it wins over that file and touches nothing else.
         Colours follow the sign-in page, sidebar and home dashboard:
         navy #0c1f4a to PSU blue #1d3f93, gold #f0b429. */ ?>
<link rel="stylesheet" href="../asset/css/user/available_programs.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/available_programs.css') ?>">

<div class="content-card ap-page">
    <div class="ap-header">
        <div class="ap-header-text">
            <h2>Available Programs</h2>
            <p><?= h(site_text('portal_intro_programs')) ?></p>
        </div>
        <?php if (!empty($programs)): ?>
        <div class="ap-header-stat" aria-label="Programs open for you">
            <strong><?= (int)$openForYou ?></strong>
            <span>open for you</span>
        </div>
        <?php endif; ?>
    </div>

    <?php if (!empty($message)): ?>
        <div class="ap-alert ap-alert-<?= h($msgType) ?>" role="<?= $msgType === 'success' ? 'status' : 'alert' ?>">
            <i class="fa-solid <?= $msgType === 'success' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"></i>
            <span><?= h($message) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($profileGaps): ?>
        <div class="ap-alert ap-alert-warn" role="status">
            <i class="fa-solid fa-user-pen"></i>
            <span>Programs are matched to your profile. Add your <strong><?= h(implode(', ', $profileGaps)) ?></strong> in
            <a href="?page=profile&tab=profile">My Profile</a> to see every program you can apply for.</span>
        </div>
    <?php endif; ?>

    <?php if (empty($programs)): ?>
        <div class="ap-empty">
            <div class="ap-empty-icon"><i class="fa-solid fa-suitcase-rolling"></i></div>
            <h3><?= $profileGaps ? 'Complete your profile to see programs' : 'No programs open right now' ?></h3>
            <p><?= $profileGaps ? 'Programs appear here once your campus and program are in your profile.' : 'There are no programs open to you at the moment. New calls are announced in Notifications, so check back soon.' ?></p>
        </div>
    <?php else: ?>
    <div class="ap-toolbar">
        <div class="ap-search">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input type="search" id="apSearch" placeholder="Search by program or country" aria-label="Search programs" autocomplete="off">
        </div>
        <div class="ap-filter" role="group" aria-label="Filter programs">
            <button type="button" class="ap-filter-btn is-active" data-filter="all">All</button>
            <button type="button" class="ap-filter-btn" data-filter="open">Not applied</button>
            <button type="button" class="ap-filter-btn" data-filter="applied">Applied</button>
        </div>
    </div>
    <div class="ap-count" id="apCount" aria-live="polite"></div>

    <div class="ap-grid" id="apGrid">
        <?php foreach ($programs as $p): ?>
        <article class="ap-card<?= $p['already_applied'] ? ' is-applied' : '' ?>"
                 data-applied="<?= $p['already_applied'] ? '1' : '0' ?>"
                 data-search="<?= h(strtolower($p['program_name'] . ' ' . ($p['country_name'] ?? ''))) ?>"
                 data-start="<?= h($p['start_date'] ?? '') ?>"
                 data-end="<?= h($p['end_date'] ?? '') ?>">
            <div class="ap-card-top">
                <?php if (!empty($p['country_name'])): ?>
                    <span class="ap-chip"><i class="fa-solid fa-location-dot"></i> <?= h($p['country_name']) ?></span>
                <?php else: ?>
                    <span class="ap-chip"><i class="fa-solid fa-location-dot"></i> Location TBA</span>
                <?php endif; ?>
                <?php $isFull = $p['slots_info'] !== null && $p['slots_info']['left'] <= 0; ?>
                <?php if ($p['already_applied']): ?>
                    <span class="ap-badge ap-badge-success"><i class="fa-solid fa-check"></i> Applied</span>
                <?php elseif ($p['closed_reason'] !== ''): ?>
                    <span class="ap-badge ap-badge-full"><i class="fa-solid fa-lock"></i> Closed</span>
                <?php elseif ($isFull): ?>
                    <span class="ap-badge ap-badge-full"><i class="fa-solid fa-ban"></i> Full</span>
                <?php else: ?>
                    <span class="ap-badge ap-badge-open"><i class="fa-solid fa-door-open"></i> Open</span>
                <?php endif; ?>
            </div>

            <h3 class="ap-card-title"><?= h($p['program_name']) ?></h3>
            <?php if ($p['types'] || $p['groups']): ?>
                <div class="ap-card-tags">
                    <?php foreach ($p['types'] as $type): ?>
                        <span class="ap-chip"><i class="fa-solid fa-tag"></i> <?= h($type) ?></span>
                    <?php endforeach; ?>
                    <?php if ($p['groups']): ?>
                        <span class="ap-chip"><i class="fa-solid fa-users"></i> <?= h(implode(', ', $p['groups'])) ?></span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <p class="ap-card-desc"><?= h(mb_strimwidth((string)$p['description'], 0, 140, '…')) ?></p>

            <div class="ap-facts">
                <div class="ap-fact">
                    <i class="fa-regular fa-calendar"></i>
                    <div>
                        <small>Program dates</small>
                        <?php if (!empty($p['start_date']) && !empty($p['end_date'])): ?>
                            <strong>
                                <?= h(date('M d, Y', strtotime($p['start_date']))) ?>
                                – <?= h(date('M d, Y', strtotime($p['end_date']))) ?>
                            </strong>
                        <?php else: ?>
                            <strong>Dates TBA</strong>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="ap-fact">
                    <i class="fa-regular fa-hourglass-half"></i>
                    <div>
                        <small>Duration</small>
                        <strong class="ap-duration">TBA</strong>
                    </div>
                </div>
                <?php if ($p['apply_end'] !== ''): $urgent = $p['days_left'] !== null && $p['days_left'] <= 7 && $p['closed_reason'] === ''; ?>
                <div class="ap-fact ap-fact-deadline<?= $urgent ? ' is-urgent' : '' ?>">
                    <i class="fa-regular fa-clock"></i>
                    <div>
                        <small>Apply by</small>
                        <strong><?= h(date('M d, Y', strtotime($p['apply_end']))) ?><?php if ($p['closed_reason'] === '' && $p['days_left'] !== null): ?> · <?= $p['days_left'] === 0 ? 'last day' : (int)$p['days_left'] . ' day' . ($p['days_left'] === 1 ? '' : 's') . ' left' ?><?php endif; ?></strong>
                    </div>
                </div>
                <?php endif; ?>
                <?php if ($p['slots_info'] !== null): ?>
                <div class="ap-fact">
                    <i class="fa-solid fa-chair"></i>
                    <div>
                        <small>Available slots</small>
                        <strong><?= (int)$p['slots_info']['left'] ?> of <?= (int)$p['slots_info']['total'] ?> remaining</strong>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <div class="ap-card-actions">
                <?php if ($p['already_applied']): ?>
                    <a class="ap-btn ap-btn-soft" href="?page=my_applications"><i class="fa-solid fa-list-check"></i> View Status</a>
                <?php elseif ($p['closed_reason'] !== ''): ?>
                    <button type="button" class="ap-btn ap-btn-closed" disabled><i class="fa-solid fa-lock"></i> <?= h($p['closed_reason']) ?></button>
                <?php elseif ($isFull): ?>
                    <button type="button" class="ap-btn ap-btn-closed" disabled><i class="fa-solid fa-ban"></i> Slots full</button>
                <?php else: ?>
                    <button type="button" class="ap-btn ap-btn-primary" onclick="openProgramModal(<?= (int)$p['id'] ?>)">
                        View Details &amp; Apply <i class="fa-solid fa-arrow-right"></i>
                    </button>
                <?php endif; ?>
            </div>
        </article>
        <?php endforeach; ?>
    </div>

    <div class="ap-empty ap-empty-filter" id="apNoMatch" hidden>
        <div class="ap-empty-icon"><i class="fa-solid fa-magnifying-glass"></i></div>
        <h3>No matching programs</h3>
        <p>Try a different search or filter.</p>
    </div>
    <?php endif; ?>
</div>

<!-- The Modal -->
<div class="ap-modal-overlay" id="programModal" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
    <div class="ap-modal">
        <div class="ap-modal-header">
            <div>
                <h3 id="modalTitle">Program Title</h3>
                <p id="modalLocation"><i class="fa-solid fa-location-dot"></i> Loading...</p>
            </div>
            <button type="button" class="ap-modal-close" aria-label="Close program details" onclick="closeProgramModal()"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <div class="ap-modal-body" id="modalBody">
            <!-- Dynamic Content Loaded Here -->
        </div>

        <div class="ap-modal-footer" id="modalFooter" style="display: none;">
            <button type="button" class="ap-btn ap-btn-ghost" onclick="closeProgramModal()">Cancel</button>
            <a class="ap-btn ap-btn-primary" id="applyLink" href="#">
                Apply Now <i class="fa-solid fa-arrow-right"></i>
            </a>
        </div>
    </div>
</div>

<!-- UI: script for this page -->
<script src="../asset/js/available_programs_ui.js"></script>