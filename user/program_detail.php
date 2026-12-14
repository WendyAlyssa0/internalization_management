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

/* Header status chip */
[$pdState, $pdStateLabel, $pdStateIcon] = $existingApplication
    ? ['applied', 'You applied · ' . ucfirst(str_replace('_', ' ', strtolower((string)$existingApplication['status']))), 'fa-check']
    : ($slotsFull ? ['full', 'Full', 'fa-ban'] : ['open', 'Open for applications', 'fa-door-open']);

$reqNow   = array_values(array_filter($info['requirements'], static fn($r) => $r['submit_with_application']));
$reqLater = array_values(array_filter($info['requirements'], static fn($r) => !$r['submit_with_application']));
?>
<style>
    /* Program details. Colours follow the sign-in page, sidebar and dashboard:
       navy #0c1f4a to PSU blue #1d3f93, gold #f0b429. Scoped under .pd-page. */
    .content-card.pd-page {
        --pd-navy: #0c1f4a; --pd-mid: #12296b; --pd-blue: #1d3f93;
        --pd-gold: #f0b429; --pd-gold-light: #f6cf6b; --pd-gold-deep: #b98512;
        --pd-tint: #f3f6fc; --pd-line: var(--border-light, #e2e8f0); --pd-muted: var(--text-muted, #475569);
        max-width: 960px; margin: 0 auto; padding: 0; overflow: hidden; border-top: 0;
    }

    /* ---------- Header banner ---------- */
    .pd-page .pd-header {
        position: relative; overflow: hidden; padding: 26px 32px 34px; color: #fff;
        background:
            radial-gradient(520px 300px at 100% 0%, rgba(240, 180, 41, .18), transparent 60%),
            radial-gradient(480px 380px at 0% 100%, rgba(29, 63, 147, .6), transparent 70%),
            linear-gradient(160deg, var(--pd-navy) 0%, var(--pd-mid) 55%, var(--pd-blue) 120%);
    }
    .pd-page .pd-header::after { content: ""; position: absolute; left: 0; right: 0; bottom: 0; height: 5px; background: linear-gradient(90deg, var(--pd-gold), var(--pd-gold-deep)); }
    .pd-page .pd-back {
        display: inline-flex; align-items: center; gap: 8px; margin-bottom: 18px; padding: 7px 14px; border-radius: 999px;
        background: rgba(255, 255, 255, .1); border: 1px solid rgba(255, 255, 255, .2); color: #fff; font-size: .82rem; font-weight: 600; text-decoration: none;
        transition: background .2s;
    }
    .pd-page .pd-back:hover { background: rgba(255, 255, 255, .2); color: #fff; }
    .pd-page .pd-back i { transition: transform .2s; }
    .pd-page .pd-back:hover i { transform: translateX(-3px); }
    .pd-page .pd-header h2 { margin: 0 0 12px; color: #fff; font-family: var(--font-heading); font-size: clamp(1.55rem, 2.8vw, 2.15rem); font-weight: 800; letter-spacing: -.02em; line-height: 1.2; }
    .pd-page .pd-chips { display: flex; flex-wrap: wrap; gap: 8px; }
    .pd-page .pd-chip {
        display: inline-flex; align-items: center; gap: 7px; padding: 6px 12px; border-radius: 999px;
        background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .18); color: rgba(255, 255, 255, .92); font-size: .82rem; font-weight: 600;
    }
    .pd-page .pd-chip i { color: var(--pd-gold); }
    .pd-page .pd-chip.is-open    { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
    .pd-page .pd-chip.is-applied { background: #eef2fb; color: var(--pd-blue); border-color: #c9d6f2; }
    .pd-page .pd-chip.is-full    { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
    .pd-page .pd-chip.is-open i, .pd-page .pd-chip.is-applied i, .pd-page .pd-chip.is-full i { color: inherit; }

    .pd-page .pd-body { padding: 26px 30px 8px; }

    /* ---------- Sections ---------- */
    .pd-page .pd-section { margin-bottom: 26px; scroll-margin-top: calc(var(--topbar-h, 72px) + 16px); }
    .pd-page .pd-section h3 { display: flex; align-items: center; gap: 10px; margin: 0 0 12px; font-family: var(--font-heading); font-size: 1.08rem; font-weight: 800; color: var(--pd-navy); }
    .pd-page .pd-section h3 > i {
        width: 34px; height: 34px; flex: 0 0 34px; display: inline-grid; place-items: center; border-radius: 50%; font-size: .85rem;
        background: linear-gradient(135deg, var(--pd-navy), var(--pd-blue)); color: var(--pd-gold); box-shadow: 0 8px 18px -8px rgba(12, 31, 74, .6);
    }
    .pd-page .pd-section h3 .pd-count { margin-left: auto; padding: 3px 11px; border-radius: 999px; background: var(--pd-navy); color: #fff; font-size: .74rem; font-weight: 700; }
    .pd-page .pd-desc { margin: 0; padding: 16px 18px; border-radius: 12px; background: var(--pd-tint); border-left: 3px solid var(--pd-gold); line-height: 1.75; color: #1e293b; }
    .pd-page .pd-desc.is-empty { color: var(--pd-muted); font-style: italic; }

    /* Facts */
    .pd-page .pd-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
    .pd-page .pd-item { display: flex; align-items: flex-start; gap: 12px; padding: 12px 14px; border-radius: 12px; background: var(--pd-tint); border-left: 3px solid var(--pd-gold); min-width: 0; }
    .pd-page .pd-item > i {
        width: 32px; height: 32px; flex: 0 0 32px; display: inline-grid; place-items: center; border-radius: 50%;
        background: #fff; color: var(--pd-blue); font-size: .82rem; box-shadow: inset 0 0 0 1px #dbe3f3;
    }
    .pd-page .pd-item > div { min-width: 0; }
    .pd-page .pd-item small { display: block; margin-bottom: 2px; font-size: .66rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--pd-muted); }
    .pd-page .pd-item strong { display: block; color: var(--pd-navy); font-size: .92rem; overflow-wrap: anywhere; }
    .pd-page .pd-item.is-wide { grid-column: 1 / -1; }
    .pd-page .pd-item.is-full { border-left-color: #dc2626; }
    .pd-page .pd-item.is-full strong { color: #b91c1c; }

    /* Requirements */
    .pd-page .pd-sub { display: flex; align-items: center; gap: 8px; margin: 14px 0 8px; font-size: .7rem; font-weight: 800; letter-spacing: .1em; text-transform: uppercase; color: var(--pd-gold-deep); }
    .pd-page .pd-sub::after { content: ""; flex: 1; height: 1px; background: var(--pd-line); }
    .pd-page .pd-req { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 8px; }
    .pd-page .pd-req li { display: flex; gap: 12px; align-items: flex-start; padding: 12px 14px; border-radius: 12px; background: #fff; border: 1px solid var(--pd-line); font-size: .9rem; }
    .pd-page .pd-req li > i {
        width: 30px; height: 30px; flex: 0 0 30px; display: inline-grid; place-items: center; border-radius: 50%; font-size: .78rem;
        background: #eef2fb; color: var(--pd-blue);
    }
    .pd-page .pd-req li.is-now > i { background: #fffbeb; color: var(--pd-gold-deep); }
    .pd-page .pd-req strong { color: var(--pd-navy); }
    .pd-page .pd-req p { margin: 4px 0 0; font-size: .84rem; color: var(--pd-muted); line-height: 1.5; }
    .pd-page .pd-tag { display: inline-block; margin-left: 6px; padding: 1px 9px; border-radius: 999px; font-size: .68rem; font-weight: 700; background: var(--pd-tint); border: 1px solid var(--pd-line); color: var(--pd-muted); vertical-align: 1px; }
    .pd-page .pd-tag.now { background: #fffbeb; border-color: #fde68a; color: #92400e; }
    .pd-page .pd-none { padding: 14px 16px; border-radius: 12px; background: var(--pd-tint); color: var(--pd-muted); font-style: italic; }

    /* ---------- Action bar ---------- */
    .pd-page .pd-actions {
        position: sticky; bottom: 0; z-index: 2;
        display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap;
        padding: 16px 30px; background: rgba(255, 255, 255, .94); backdrop-filter: blur(8px); border-top: 1px solid var(--pd-line);
    }
    .pd-page .pd-actions-note { color: var(--pd-muted); font-size: .86rem; }
    .pd-page .pd-actions-note strong { color: var(--pd-navy); }
    .pd-page .pd-btn {
        display: inline-flex; align-items: center; gap: 10px; padding: 12px 24px; border-radius: 10px; text-decoration: none;
        font: 700 .92rem var(--font-heading); transition: transform .2s, box-shadow .2s, background .2s;
    }
    .pd-page .pd-btn.is-primary { background: linear-gradient(135deg, var(--pd-navy), var(--pd-blue)); color: #fff; box-shadow: 0 12px 26px -12px rgba(12, 31, 74, .8); }
    .pd-page .pd-btn.is-primary i { color: var(--pd-gold); transition: transform .2s; }
    .pd-page .pd-btn.is-primary:hover { color: #fff; transform: translateY(-1px); }
    .pd-page .pd-btn.is-primary:hover i { transform: translateX(3px); }
    .pd-page .pd-btn.is-soft { background: #eef2fb; color: var(--pd-blue); border: 1px solid #c9d6f2; }
    .pd-page .pd-btn.is-soft:hover { background: var(--pd-blue); color: #fff; }
    .pd-page .pd-full { display: inline-flex; align-items: center; gap: 8px; padding: 11px 18px; border-radius: 10px; background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; font-weight: 700; font-size: .88rem; }
    .pd-page a:focus-visible { outline: 3px solid var(--pd-gold); outline-offset: 2px; }

    @media (max-width: 640px) {
        .pd-page .pd-header { padding: 20px 20px 26px; }
        .pd-page .pd-body { padding: 20px 16px 4px; }
        .pd-page .pd-grid { grid-template-columns: 1fr; }
        .pd-page .pd-actions { padding: 14px 16px; }
        .pd-page .pd-btn, .pd-page .pd-full { width: 100%; justify-content: center; }
    }
    @media (prefers-reduced-motion: reduce) {
        .pd-page .pd-btn, .pd-page .pd-btn i, .pd-page .pd-back i { transition: none; }
        .pd-page .pd-btn:hover, .pd-page .pd-btn:hover i, .pd-page .pd-back:hover i { transform: none; }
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