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
<style>
    /* Program details: clean style (same as Home and Documents). Scoped under .pd-page. */
    html body .pd-page, html body .pd-page * { box-sizing: border-box; }
    html body div.content-card.pd-page {
        --pd-navy: #0c1f4a; --pd-blue: #1d3f93; --pd-blue2: #2f62c9; --pd-line: #e3e9f3; --pd-tint: #eef3fb; --pd-muted: #64748b;
        max-width: 960px; margin: 0 auto; padding: 0 !important; overflow: visible; background: #fff !important;
        border: 1px solid var(--pd-line) !important; border-radius: 16px !important;
        box-shadow: 0 1px 2px rgba(12, 31, 74, .04), 0 8px 24px -18px rgba(12, 31, 74, .25) !important;
    }

    /* Header (white) */
    html body .pd-page .pd-header { padding: 22px 26px 20px; border-bottom: 1px solid #edf1f7; background: #fff; border-radius: 16px 16px 0 0; }
    html body .pd-page .pd-back { display: inline-flex; align-items: center; gap: 8px; margin-bottom: 14px; color: var(--pd-blue); font-size: .84rem; font-weight: 700; text-decoration: none; }
    html body .pd-page .pd-back:hover { color: var(--pd-blue2); text-decoration: underline; }
    html body .pd-page .pd-header h2 { margin: 0 0 12px; color: var(--pd-navy); font-family: var(--font-heading); font-size: clamp(1.3rem, 2.4vw, 1.75rem); font-weight: 800; line-height: 1.25; }
    html body .pd-page .pd-chips { display: flex; flex-wrap: wrap; gap: 6px; }
    html body .pd-page .pd-chip { display: inline-flex; align-items: center; gap: 6px; padding: 5px 11px; border-radius: 999px; background: #f8fafd; border: 1px solid #edf1f7; color: var(--pd-navy); font-size: .8rem; font-weight: 600; }
    html body .pd-page .pd-chip i { color: var(--pd-blue); }
    html body .pd-page .pd-chip.is-open    { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
    html body .pd-page .pd-chip.is-applied { background: var(--pd-tint); color: var(--pd-blue); border-color: #c4d2ec; }
    html body .pd-page .pd-chip.is-full    { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
    html body .pd-page .pd-chip.is-open i, html body .pd-page .pd-chip.is-applied i, html body .pd-page .pd-chip.is-full i { color: inherit; }

    html body .pd-page .pd-body { padding: 22px 26px 6px; }

    /* Sections */
    html body .pd-page .pd-section { margin-bottom: 24px; scroll-margin-top: calc(var(--topbar-h, 72px) + 16px); }
    html body .pd-page .pd-section h3 { display: flex; align-items: center; gap: 10px; margin: 0 0 12px; font-family: var(--font-heading); font-size: 1.05rem; font-weight: 800; color: var(--pd-navy); }
    html body .pd-page .pd-section h3 > i { width: 34px; height: 34px; flex: 0 0 34px; display: inline-grid; place-items: center; border-radius: 10px; font-size: .85rem; background: var(--pd-tint); color: var(--pd-blue); }
    html body .pd-page .pd-section h3 .pd-count { margin-left: auto; padding: 3px 11px; border-radius: 999px; background: var(--pd-tint); color: var(--pd-blue); font-size: .76rem; font-weight: 700; }
    html body .pd-page .pd-desc { margin: 0; padding: 14px 16px; border-radius: 12px; background: #f8fafd; border: 1px solid #edf1f7; line-height: 1.75; color: #1e293b; }
    html body .pd-page .pd-desc.is-empty { color: var(--pd-muted); font-style: italic; }

    /* Facts */
    html body .pd-page .pd-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
    html body .pd-page .pd-item { display: flex; align-items: flex-start; gap: 12px; padding: 12px 14px; border-radius: 12px; background: #f8fafd; border: 1px solid #edf1f7; min-width: 0; }
    html body .pd-page .pd-item > i { width: 32px; height: 32px; flex: 0 0 32px; display: inline-grid; place-items: center; border-radius: 10px; background: var(--pd-tint); color: var(--pd-blue); font-size: .82rem; }
    html body .pd-page .pd-item > div { min-width: 0; }
    html body .pd-page .pd-item small { display: block; margin-bottom: 2px; font-size: .7rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--pd-muted); }
    html body .pd-page .pd-item strong { display: block; color: var(--pd-navy); font-size: .92rem; overflow-wrap: anywhere; }
    html body .pd-page .pd-item.is-wide { grid-column: 1 / -1; }
    html body .pd-page .pd-item.is-full > i { background: #fef2f2; color: #b91c1c; }
    html body .pd-page .pd-item.is-full strong { color: #b91c1c; }

    /* Requirements */
    html body .pd-page .pd-sub { display: flex; align-items: center; gap: 8px; margin: 14px 0 8px; font-size: .72rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--pd-muted); }
    html body .pd-page .pd-sub::after { content: ""; flex: 1; height: 1px; background: #edf1f7; }
    html body .pd-page .pd-req { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 8px; }
    html body .pd-page .pd-req li { display: flex; gap: 12px; align-items: flex-start; padding: 12px 14px; border-radius: 12px; background: #fff; border: 1px solid #edf1f7; font-size: .9rem; }
    html body .pd-page .pd-req li > i { width: 30px; height: 30px; flex: 0 0 30px; display: inline-grid; place-items: center; border-radius: 9px; font-size: .78rem; background: var(--pd-tint); color: var(--pd-blue); }
    html body .pd-page .pd-req li.is-now > i { background: #fffbeb; color: #b45309; }
    html body .pd-page .pd-req strong { color: var(--pd-navy); }
    html body .pd-page .pd-req p { margin: 4px 0 0; font-size: .84rem; color: var(--pd-muted); line-height: 1.5; }
    html body .pd-page .pd-tag { display: inline-block; margin-left: 6px; padding: 1px 9px; border-radius: 999px; font-size: .7rem; font-weight: 700; background: #fff; border: 1px solid var(--pd-line); color: var(--pd-muted); vertical-align: 1px; }
    html body .pd-page .pd-tag.now { background: #fffbeb; border-color: #fde68a; color: #92400e; }
    html body .pd-page .pd-none { padding: 14px 16px; border-radius: 12px; background: #f8fafd; color: var(--pd-muted); font-style: italic; }

    /* Action bar */
    html body .pd-page .pd-actions { position: sticky; bottom: 0; z-index: 2; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; padding: 14px 26px; background: rgba(255, 255, 255, .96); border-top: 1px solid var(--pd-line); border-radius: 0 0 16px 16px; }
    html body .pd-page .pd-actions-note { color: var(--pd-muted); font-size: .86rem; }
    html body .pd-page .pd-actions-note strong { color: var(--pd-navy); }
    html body .pd-page .pd-btn { display: inline-flex; align-items: center; gap: 10px; padding: 11px 22px; border-radius: 10px; text-decoration: none; font: 700 .9rem var(--font-heading); transition: background .2s, color .2s, border-color .2s; }
    html body .pd-page .pd-btn.is-primary { background: var(--pd-blue); color: #fff; }
    html body .pd-page .pd-btn.is-primary i { color: #f6cf6b; }
    html body .pd-page .pd-btn.is-primary:hover { background: var(--pd-blue2); color: #fff; }
    html body .pd-page .pd-btn.is-soft { background: #fff; color: var(--pd-blue); border: 1px solid #c4d2ec; }
    html body .pd-page .pd-btn.is-soft:hover { background: var(--pd-tint); border-color: var(--pd-blue2); }
    html body .pd-page .pd-full { display: inline-flex; align-items: center; gap: 8px; padding: 10px 16px; border-radius: 10px; background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; font-weight: 700; font-size: .88rem; }
    html body .pd-page a:focus-visible { outline: 3px solid #f6cf6b; outline-offset: 2px; }

    @media (max-width: 640px) {
        html body .pd-page .pd-header { padding: 18px 16px; }
        html body .pd-page .pd-body { padding: 18px 16px 4px; }
        html body .pd-page .pd-grid { grid-template-columns: 1fr; }
        html body .pd-page .pd-actions { padding: 12px 16px; }
        html body .pd-page .pd-btn, html body .pd-page .pd-full { width: 100%; justify-content: center; }
    }
</style>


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
        <!-- id matches the sidebar's "On this page" link (user/sidebar.php) -->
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

        <!-- id matches the sidebar's "On this page" link (user/sidebar.php) -->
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