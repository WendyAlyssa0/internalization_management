<?php
require_once __DIR__ . '/../config/program_info.php';

if (!isset($pdo, $userId, $user) || !($pdo instanceof PDO)) {
    header('Location: user_dashboard.php?page=available_programs');
    exit;
}

$programId = (int)($_GET['id'] ?? 0);
$program = $programId > 0 ? loadEligibleProgram($pdo, $programId, $userId) : null;
if (!$program) {
    header('Location: ?page=available_programs');
    exit;
}

$info = programInfo($pdo, $program, applicantTypeKey($user));

/* Already applied? */
$stmt = $pdo->prepare("SELECT id, status FROM applications WHERE applicant_id = ? AND program_id = ? ORDER BY created_at DESC, id DESC LIMIT 1");
$stmt->execute([$userId, $programId]);
$existingApplication = $stmt->fetch(PDO::FETCH_ASSOC);

$slotsFull = $info['slots'] !== null && $info['slots']['left'] <= 0;
$fmt = static fn($d) => (!empty($d) && ($t = strtotime((string)$d)) > 0) ? date('M d, Y', $t) : 'TBA';

/* Header status chip */
[$pdState, $pdStateLabel, $pdStateIcon] = $existingApplication
    ? ['applied', 'You applied · ' . ucfirst(str_replace('_', ' ', strtolower((string)$existingApplication['status']))), 'fa-check']
    : ($slotsFull ? ['full', 'Full', 'fa-ban'] : ['open', 'Open for applications', 'fa-door-open']);

$reqNow   = array_values(array_filter($info['requirements'], static fn($r) => $r['submit_with_application']));
$reqLater = array_values(array_filter($info['requirements'], static fn($r) => !$r['submit_with_application']));
?>
<link rel="stylesheet" href="../asset/css/user/user_program_detail.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/user_program_detail.css') ?>">


<div class="content-card pd-page">
    <div class="pd-header">
        <a href="?page=available_programs" class="pd-back"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to Programs</a>
        <h2><?= h($info['program_name']) ?></h2>
        <div class="pd-chips">
            <span class="pd-chip"><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= h($info['country_name'] ?? 'Location TBA') ?></span>
            <?php if (!empty($info['partner_institution'])): ?>
                <span class="pd-chip"><i class="fa-solid fa-building-columns" aria-hidden="true"></i> <?= h($info['partner_institution']) ?></span>
            <?php endif; ?>
            <?php foreach ($info['types'] as $type): ?>
                <span class="pd-chip"><i class="fa-solid fa-tag" aria-hidden="true"></i> <?= h($type) ?></span>
            <?php endforeach; ?>
            <span class="pd-chip is-<?= h($pdState) ?>"><i class="fa-solid <?= h($pdStateIcon) ?>" aria-hidden="true"></i> <?= h($pdStateLabel) ?></span>
        </div>
    </div>

    <div class="pd-body">
        <!-- id matches the sidebar's "On this page" link (user/user_sidebar.php) -->
        <section class="pd-section" id="program-description">
            <h3><i class="fa-solid fa-align-left" aria-hidden="true"></i> Description</h3>
            <?php if ($info['description'] !== ''): ?>
                <p class="pd-desc"><?= nl2br(h($info['description'])) ?></p>
            <?php else: ?>
                <p class="pd-desc is-empty">No description provided.</p>
            <?php endif; ?>
        </section>

        <section class="pd-section">
            <h3><i class="fa-solid fa-circle-info" aria-hidden="true"></i> Program Details</h3>
            <div class="pd-grid">
                <div class="pd-item"><i class="fa-solid fa-users" aria-hidden="true"></i><div><small>Eligible Participants</small><strong><?= h($info['participant_groups'] ? implode(', ', $info['participant_groups']) : 'All participants') ?></strong></div></div>
                <div class="pd-item"><i class="fa-solid fa-tag" aria-hidden="true"></i><div><small>Program Type</small><strong><?= h($info['types'] ? implode(', ', $info['types']) : 'Not specified') ?></strong></div></div>
                <div class="pd-item"><i class="fa-solid fa-handshake" aria-hidden="true"></i><div><small>Nature of Partnership</small><strong><?= h($info['nature'] ?? 'Not specified') ?></strong></div></div>
                <div class="pd-item"><i class="fa-solid fa-building-columns" aria-hidden="true"></i><div><small>Partner Institution</small><strong><?= h($info['partner_institution'] ?? 'Not specified') ?></strong></div></div>
                <div class="pd-item"><i class="fa-regular fa-calendar" aria-hidden="true"></i><div><small>Program Dates</small><strong><?= h($fmt($info['start_date'])) ?> – <?= h($fmt($info['end_date'])) ?></strong></div></div>
                <div class="pd-item"><i class="fa-regular fa-hourglass-half" aria-hidden="true"></i><div><small>Duration</small><strong><?= h($info['duration'] ?? 'TBA') ?></strong></div></div>
                <div class="pd-item"><i class="fa-regular fa-calendar-check" aria-hidden="true"></i><div><small>Application Period</small><strong><?= ($info['application_start'] || $info['application_end']) ? h($fmt($info['application_start']) . ' – ' . $fmt($info['application_end'])) : 'Open now' ?></strong></div></div>
                <div class="pd-item <?= $slotsFull ? 'is-full' : '' ?>"><i class="fa-solid fa-chair" aria-hidden="true"></i><div><small>Available Slots</small><strong><?= $info['slots'] ? (int)$info['slots']['left'] . ' of ' . (int)$info['slots']['total'] . ' remaining' : 'Not limited' ?></strong></div></div>
                <?php if ($info['eligible_campuses'] || $info['eligible_degrees']): ?>
                    <div class="pd-item is-wide"><i class="fa-solid fa-school" aria-hidden="true"></i><div><small>Open To</small><strong>
                        <?= h(implode(' · ', array_filter([
                            $info['eligible_campuses'] ? 'Campuses: ' . implode(', ', $info['eligible_campuses']) : '',
                            $info['eligible_degrees'] ? 'Programs: ' . implode(', ', $info['eligible_degrees']) : '',
                        ]))) ?>
                    </strong></div></div>
                <?php endif; ?>
            </div>
        </section>

        <!-- id matches the sidebar's "On this page" link (user/user_sidebar.php) -->
        <section class="pd-section" id="program-requirements">
            <h3><i class="fa-solid fa-clipboard-list" aria-hidden="true"></i> Requirements
                <?php if ($info['requirements']): ?><span class="pd-count"><?= count($info['requirements']) ?></span><?php endif; ?>
            </h3>
            <?php if ($info['requirements']): ?>
                <?php foreach ([['With your application', $reqNow, true], ['After approval', $reqLater, false]] as [$groupLabel, $group, $isNow]):
                    if (!$group) continue; ?>
                    <div class="pd-sub"><?= h($groupLabel) ?></div>
                    <ul class="pd-req">
                        <?php foreach ($group as $req): ?>
                            <li class="<?= $isNow ? 'is-now' : '' ?>">
                                <i class="fa-solid <?= $isNow ? 'fa-paper-plane' : 'fa-file-circle-check' ?>" aria-hidden="true"></i>
                                <div>
                                    <strong><?= h($req['requirement_name']) ?></strong>
                                    <span class="pd-tag<?= $isNow ? ' now' : '' ?>"><?= $isNow ? 'Submit with application' : 'After approval' ?></span>
                                    <?php if (!$req['is_required']): ?><span class="pd-tag">Optional</span><?php endif; ?>
                                    <?php if ($req['description'] !== ''): ?>
                                        <p><?= h($req['description']) ?></p>
                                    <?php endif; ?>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endforeach; ?>
            <?php else: ?>
                <p class="pd-none">No specific requirements listed.</p>
            <?php endif; ?>
        </section>
    </div>

    <div class="pd-actions">
        <?php if ($existingApplication): ?>
            <span class="pd-actions-note">You already applied to this program.</span>
            <a href="?page=my_application_detail&id=<?= (int)$existingApplication['id'] ?>" class="pd-btn is-soft">View My Application <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
        <?php elseif ($slotsFull): ?>
            <span class="pd-actions-note">New applications are closed for this program.</span>
            <span class="pd-full"><i class="fa-solid fa-ban" aria-hidden="true"></i> All slots have been filled</span>
        <?php else: ?>
            <span class="pd-actions-note">
                <?php if ($info['slots']): ?><strong><?= (int)$info['slots']['left'] ?> slot<?= (int)$info['slots']['left'] === 1 ? '' : 's' ?></strong> left.<?php endif; ?>
                <?php if ($reqNow): ?> Have your <?= h(strtolower(implode(', ', array_map(static fn($r) => $r['requirement_name'], $reqNow)))) ?> ready.<?php endif; ?>
            </span>
            <a href="?page=apply&program_id=<?= (int)$info['id'] ?>" class="pd-btn is-primary">
                Apply Now <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
            </a>
        <?php endif; ?>
    </div>
</div>