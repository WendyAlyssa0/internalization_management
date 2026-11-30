<?php
require_once __DIR__ . '/../config/program_info.php';

if (!isset($pdo, $userId, $user) || !($pdo instanceof PDO)) {
    header('Location: dashboard.php?page=available_programs');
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
$stmt = $pdo->prepare("SELECT id, status FROM applications WHERE applicant_id = ? AND program_id = ? LIMIT 1");
$stmt->execute([$userId, $programId]);
$existingApplication = $stmt->fetch(PDO::FETCH_ASSOC);

$slotsFull = $info['slots'] !== null && $info['slots']['left'] <= 0;
$fmt = static fn($d) => $d ? date('M d, Y', strtotime((string)$d)) : 'TBA';
?>
<style>
    .pd-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 24px; }
    .pd-item { background: var(--bg-main, #f4f7fb); padding: 14px 16px; border-radius: 10px; border: 1px solid var(--border-light, #e2e8f0); }
    .pd-item small { display: block; font-size: .7rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--text-light, #64748b); margin-bottom: 4px; }
    .pd-item strong { color: var(--psu-navy, #00094f); }
    .pd-section h3 { font-size: 1rem; color: var(--psu-navy, #00094f); margin: 0 0 12px; }
    .pd-req { list-style: none; padding: 0; margin: 0 0 24px; display: flex; flex-direction: column; gap: 10px; }
    .pd-req li { display: flex; gap: 10px; font-size: .9rem; background: var(--bg-main, #f4f7fb); padding: 12px; border-radius: 10px; }
    .pd-tag { display: inline-block; margin-left: 6px; padding: 1px 8px; border-radius: 999px; font-size: .66rem; font-weight: 700; text-transform: uppercase; background: #fff; border: 1px solid #e2e8f0; color: #64748b; }
    .pd-tag.now { background: #fffbeb; border-color: #fde68a; color: #92400e; }
    @media (max-width: 640px) { .pd-grid { grid-template-columns: 1fr; } }
</style>

<div class="content-card" style="max-width: 900px; margin: 0 auto;">
    <div class="page-header">
        <div>
            <a href="?page=available_programs" style="display: inline-flex; align-items: center; gap: 6px; font-size: 0.85rem; font-weight: 600; margin-bottom: 12px;">
                <i class="fa-solid fa-arrow-left"></i> Back to Programs
            </a>
            <h2><?= h($info['program_name']) ?></h2>
            <p><i class="fa-solid fa-location-dot"></i> <?= h($info['country_name'] ?? 'Location TBA') ?></p>
        </div>
    </div>

    <div class="pd-section" style="margin-bottom: 24px;">
        <h3>Description</h3>
        <p style="line-height: 1.6;"><?= nl2br(h($info['description'] !== '' ? $info['description'] : 'No description provided.')) ?></p>
    </div>

    <div class="pd-grid">
        <div class="pd-item"><small>Eligible Participants</small><strong><?= h($info['participant_groups'] ? implode(', ', $info['participant_groups']) : 'All participants') ?></strong></div>
        <div class="pd-item"><small>Program Type</small><strong><?= h($info['types'] ? implode(', ', $info['types']) : 'Not specified') ?></strong></div>
        <div class="pd-item"><small>Nature of Partnership</small><strong><?= h($info['nature'] ?? 'Not specified') ?></strong></div>
        <div class="pd-item"><small>Partner Institution</small><strong><?= h($info['partner_institution'] ?? 'Not specified') ?></strong></div>
        <div class="pd-item"><small>Program Dates</small><strong><?= h($fmt($info['start_date'])) ?> – <?= h($fmt($info['end_date'])) ?></strong></div>
        <div class="pd-item"><small>Duration</small><strong><?= h($info['duration'] ?? 'TBA') ?></strong></div>
        <div class="pd-item"><small>Application Period</small><strong><?= ($info['application_start'] || $info['application_end']) ? h($fmt($info['application_start']) . ' – ' . $fmt($info['application_end'])) : 'Open now' ?></strong></div>
        <div class="pd-item"><small>Available Slots</small><strong><?= $info['slots'] ? (int)$info['slots']['left'] . ' of ' . (int)$info['slots']['total'] . ' remaining' : 'Not limited' ?></strong></div>
        <?php if ($info['eligible_campuses'] || $info['eligible_degrees']): ?>
            <div class="pd-item" style="grid-column: 1 / -1;"><small>Open To</small><strong>
                <?= h(implode(' · ', array_filter([
                    $info['eligible_campuses'] ? 'Campuses: ' . implode(', ', $info['eligible_campuses']) : '',
                    $info['eligible_degrees'] ? 'Programs: ' . implode(', ', $info['eligible_degrees']) : '',
                ]))) ?>
            </strong></div>
        <?php endif; ?>
    </div>

    <div class="pd-section">
        <h3>Requirements</h3>
        <?php if ($info['requirements']): ?>
            <ul class="pd-req">
                <?php foreach ($info['requirements'] as $req): ?>
                    <li>
                        <i class="fa-solid <?= $req['submit_with_application'] ? 'fa-paper-plane' : 'fa-check-circle' ?>" style="margin-top: 2px;"></i>
                        <div>
                            <strong><?= h($req['requirement_name']) ?></strong>
                            <span class="pd-tag<?= $req['submit_with_application'] ? ' now' : '' ?>"><?= $req['submit_with_application'] ? 'Submit with application' : 'After approval' ?></span>
                            <?php if (!$req['is_required']): ?><span class="pd-tag">Optional</span><?php endif; ?>
                            <?php if ($req['description'] !== ''): ?>
                                <p style="font-size: 0.85rem; margin: 4px 0 0;"><?= h($req['description']) ?></p>
                            <?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p style="font-style: italic;">No specific requirements listed.</p>
        <?php endif; ?>
    </div>

    <div style="padding-top: 24px; border-top: 1px solid var(--border-light, #e2e8f0); display: flex; justify-content: flex-end; gap: 12px; flex-wrap: wrap;">
        <?php if ($existingApplication): ?>
            <a href="?page=my_application_detail&id=<?= (int)$existingApplication['id'] ?>" class="btn-primary">View My Application <i class="fa-solid fa-arrow-right" style="margin-left: 8px;"></i></a>
        <?php elseif ($slotsFull): ?>
            <span style="padding: 10px 16px; background: #fef2f2; color: #b91c1c; border-radius: 10px; font-weight: 700; font-size: 0.85rem;">All slots have been filled</span>
        <?php else: ?>
            <a href="?page=apply&program_id=<?= (int)$info['id'] ?>" class="btn-primary">
                Apply Now <i class="fa-solid fa-arrow-right" style="margin-left: 8px;"></i>
            </a>
        <?php endif; ?>
    </div>
</div>
