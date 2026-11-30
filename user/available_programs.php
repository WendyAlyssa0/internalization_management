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
    foreach ($programs as &$prog) {
        $prog['types']  = programTypeList($prog);
        $prog['groups'] = programParticipantGroups($prog);
        $prog['slots_info'] = programSlots($pdo, $prog);
    }
    unset($prog);

} catch (PDOException $e) {
    error_log('Error loading programs: ' . $e->getMessage());
    $programs = [];
    $message = 'Unable to load programs right now. Please try again later.';
    $msgType = 'error';
}
?>

<!-- UI: stylesheet for this page (path is relative to user/dashboard.php) -->
<link rel="stylesheet" href="../asset/css/available_programs_ui.css">

<div class="content-card ap-page">
    <div class="ap-header">
        <div class="ap-header-text">
            <span class="ap-eyebrow"><i class="fa-solid fa-earth-asia"></i> Internationalization</span>
            <h2>Available Programs</h2>
            <p>Browse programs you can apply to. Open a program to see its requirements and apply.</p>
        </div>
        <?php if (!empty($programs)): ?>
        <div class="ap-header-stat" aria-label="Programs open for you">
            <strong><?= count($programs) ?></strong>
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

    <?php if (empty($programs)): ?>
        <div class="ap-empty">
            <div class="ap-empty-icon"><i class="fa-solid fa-suitcase-rolling"></i></div>
            <h3>No programs available</h3>
            <p>No programs are open for application right now. Please check back later.</p>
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