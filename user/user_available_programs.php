<?php
require_once __DIR__ . '/../config/program_info.php';

if (!isset($pdo, $userId, $user) || !($pdo instanceof PDO)) {
    header('Location: user_dashboard.php?page=available_programs');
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

<link rel="stylesheet" href="../asset/css/user/user_available_programs.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/user_available_programs.css') ?>">

<div class="content-card ap-page">
    <div class="e-title">
        <div>
            <h2>Available programs</h2>
            <p><?php if (!empty($programs)): ?><strong><?= (int)$openForYou ?></strong> <?= (int)$openForYou === 1 ? 'program is' : 'programs are' ?> open for you now. <?php endif; ?><?= h(site_text('portal_intro_programs')) ?></p>
        </div>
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
    <div class="pg-bar">
        <div class="pg-search">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input type="search" id="apSearch" placeholder="Search by program or country" aria-label="Search programs" autocomplete="off">
        </div>
        <div class="e-seg" role="group" aria-label="Filter programs">
            <button type="button" class="ap-filter-btn is-active" data-filter="all">All</button>
            <button type="button" class="ap-filter-btn" data-filter="open">Not applied</button>
            <button type="button" class="ap-filter-btn" data-filter="applied">Applied</button>
        </div>
    </div>
    <div class="ap-count" id="apCount" aria-live="polite"></div>

    <div class="pg-grid" id="apGrid">
        <?php foreach ($programs as $p):
            $isFull   = $p['slots_info'] !== null && $p['slots_info']['left'] <= 0;
            $isClosed = $p['closed_reason'] !== '';
            $applied  = !empty($p['already_applied']);
            /* Card state: [class, label] */
            [$cState, $cLabel] = $applied ? ['is-applied', 'You applied'] : ($isClosed ? ['is-closed', 'Closed'] : ($isFull ? ['is-closed', 'Full'] : ['is-open', 'Open']));
            $forWho = $p['groups'] ? 'For ' . strtolower(implode(' and ', $p['groups'])) : '';
            $hasDates = !empty($p['start_date']) && !empty($p['end_date']);
            $dueText = $p['apply_end'] !== '' ? 'Apply by ' . date('M j, Y', strtotime($p['apply_end'])) : '';
        ?>
        <article class="pcard <?= $cState ?>"
                 data-applied="<?= $applied ? '1' : '0' ?>"
                 data-search="<?= h(strtolower($p['program_name'] . ' ' . ($p['country_name'] ?? ''))) ?>"
                 data-start="<?= h($p['start_date'] ?? '') ?>"
                 data-end="<?= h($p['end_date'] ?? '') ?>">
            <div class="pcard-body">
                <div class="pcard-line"><span class="c-place"><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= h(($p['country_name'] ?? '') ?: 'Country to be announced') ?></span><span class="e-tag <?= ['is-open' => 'is-ok', 'is-applied' => 'is-blue'][$cState] ?? '' ?>"><?= $cLabel ?></span></div>
                <h3><?= h($p['program_name']) ?></h3>
                <?php if ($forWho !== '' || $p['types']): ?><p class="pcard-who"><?= h(implode('. ', array_filter([$forWho, implode(', ', $p['types'])]))) ?></p><?php endif; ?>
                <?php if (trim((string)$p['description']) !== ''): ?><p class="pcard-desc"><?= h(mb_strimwidth((string)$p['description'], 0, 140, '…')) ?></p><?php endif; ?>
                <dl>
                    <div><dt><i class="fa-solid fa-calendar" aria-hidden="true"></i> Dates</dt><dd><?= $hasDates ? h(date('M j, Y', strtotime($p['start_date']))) . ' to ' . h(date('M j, Y', strtotime($p['end_date']))) : 'To be announced' ?></dd></div>
                    <div><dt><i class="fa-solid fa-hourglass-half" aria-hidden="true"></i> Length</dt><dd class="ap-duration">To be announced</dd></div>
                    <?php if ($p['slots_info'] !== null): ?><div><dt><i class="fa-solid fa-users" aria-hidden="true"></i> Slots left</dt><dd><?= (int)$p['slots_info']['left'] ?> of <?= (int)$p['slots_info']['total'] ?></dd></div><?php endif; ?>
                </dl>
            </div>
            <div class="pcard-foot">
                <?php if ($applied): ?>
                    <p><b>You applied</b>See where it is now</p>
                    <a class="e-btn is-line" href="?page=my_applications">View application</a>
                <?php elseif ($isClosed): ?>
                    <p><b><?= h($p['closed_reason']) ?></b>Not open for applications</p>
                <?php elseif ($isFull): ?>
                    <p><b>Slots are full</b>Try another program</p>
                <?php else: ?>
                    <p<?= $p['days_left'] !== null && $p['days_left'] <= 7 ? ' class="is-soon"' : '' ?>><b><?= $p['days_left'] === null ? 'Open now' : ($p['days_left'] === 0 ? 'Last day today' : (int)$p['days_left'] . ' day' . ($p['days_left'] === 1 ? '' : 's') . ' left') ?></b><?= h($dueText) ?></p>
                    <button type="button" class="e-btn" onclick="openProgramModal(<?= (int)$p['id'] ?>)" aria-label="View and apply: <?= h($p['program_name']) ?>">View and apply</button>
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
<script src="../asset/js/user/user_available_programs.js"></script>