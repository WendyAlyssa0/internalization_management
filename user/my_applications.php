<?php
if (!isset($pdo, $userId) || !($pdo instanceof PDO)) {
    header('Location: dashboard.php?page=my_applications');
    exit;
}

/* Safely get the page variable to prevent undefined errors */
$currentPage = $page ?? 'my_applications';
require_once __DIR__ . '/../config/application_documents.php';
if (!function_exists('wfDocumentsUnlocked') && is_file(__DIR__ . '/../config/application_workflow.php')) {
    require_once __DIR__ . '/../config/application_workflow.php';
}
/* Requirements apply per participant type (student / faculty / non-teaching) */
$docTypeKey = applicantTypeKey($user ?? []);
$docTypePr  = appDocTypeSql('pr', $docTypeKey);
$docTypePr2 = appDocTypeSql('pr2', $docTypeKey);

$applications = [];
$loadError    = false;
try {
    $stmt = $pdo->prepare("
        SELECT
            a.id,
            a.program_id,
            a.status,
            a.created_at,
            (SELECT COUNT(*) FROM program_requirements pr
              WHERE pr.program_id = a.program_id AND pr.is_required = 1 AND $docTypePr) AS req_total,
            (SELECT COUNT(DISTINCT ud.requirement_id) FROM user_documents ud
              INNER JOIN program_requirements pr2 ON pr2.id = ud.requirement_id
              WHERE ud.user_id = a.applicant_id AND pr2.program_id = a.program_id AND pr2.is_required = 1 AND $docTypePr2
                AND (ud.application_id = a.id OR ud.application_id IS NULL)
                AND COALESCE(ud.status, 'pending') <> 'rejected') AS req_done,
            p.program_name,
            p.start_date,
            p.end_date,
            p.partner_id,
            p.country_id,
            partner.institution_name AS partner_institution,
            country.country_name AS country_name
        FROM applications a
        LEFT JOIN programs p ON p.id = a.program_id
        LEFT JOIN partners partner ON partner.id = p.partner_id
        LEFT JOIN countries country ON country.id = p.country_id
        WHERE a.applicant_id = ?
        ORDER BY a.created_at DESC, a.id DESC
    ");
    $stmt->execute([$userId]);
    $applications = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('My applications: ' . $e->getMessage());
    $loadError = true;
}

/* Status -> filter group */
$appGroup = static function (string $s): string {
    return match ($s) {
        'approved', 'traveling' => 'active',
        'completed'             => 'done',
        'rejected'              => 'rejected',
        default                 => 'waiting',
    };
};
$groupCounts = ['waiting' => 0, 'active' => 0, 'done' => 0, 'rejected' => 0];
foreach ($applications as $a) {
    $groupCounts[$appGroup(strtolower((string)($a['status'] ?? '')))]++;
}
$appsTotal = count($applications);
$fmtDay = static fn($d) => (!empty($d) && ($t = strtotime((string)$d)) > 0) ? date('M j, Y', $t) : '';
?>

<style>
    /* =====================================================
       MY APPLICATIONS: clean style (same as Home and Documents)
       White cards with a 1px border, soft icon tiles, solid blue buttons.
       Scoped under .apps-page.
       ===================================================== */
    html body section.content-card.apps-page {
        --ma-navy: #0c1f4a; --ma-blue: #1d3f93; --ma-blue2: #2f62c9; --ma-line: #e3e9f3; --ma-tint: #eef3fb; --ma-muted: #64748b;
        --ma-shadow: 0 1px 2px rgba(12, 31, 74, .04), 0 8px 24px -18px rgba(12, 31, 74, .25);
        background: transparent !important; border: 0 !important; box-shadow: none !important; padding: 0 !important; overflow: visible;
    }
    html body .apps-page, html body .apps-page * { box-sizing: border-box; }
    html body .apps-page .ma-card { background: #fff; border: 1px solid var(--ma-line); border-radius: 16px; box-shadow: var(--ma-shadow); }

    /* Header */
    html body .apps-page .apps-header { display: flex; align-items: center; justify-content: space-between; gap: 20px; flex-wrap: wrap; padding: 22px 24px; margin-bottom: 16px; }
    html body .apps-page .apps-head-copy { display: flex; align-items: center; gap: 16px; min-width: 0; flex: 1 1 340px; }
    html body .apps-page .ma-tile { flex-shrink: 0; width: 48px; height: 48px; border-radius: 14px; display: grid; place-items: center; background: var(--ma-tint); color: var(--ma-blue); font-size: 1.15rem; }
    html body .apps-page .apps-header h2 { margin: 0 0 4px; color: var(--ma-navy); font-family: var(--font-heading); font-size: clamp(1.3rem, 2.2vw, 1.6rem); font-weight: 800; }
    html body .apps-page .apps-header p { margin: 0; color: var(--ma-muted); font-size: .9rem; line-height: 1.55; max-width: 62ch; }
    html body .apps-page .apps-stats { display: flex; gap: 10px; flex-wrap: wrap; }
    html body .apps-page .apps-stat { min-width: 96px; padding: 10px 14px; border-radius: 12px; background: #f8fafd; border: 1px solid #edf1f7; text-align: center; }
    html body .apps-page .apps-stat strong { display: block; font: 800 1.45rem/1.1 var(--font-heading); color: var(--ma-navy); font-variant-numeric: tabular-nums; }
    html body .apps-page .apps-stat span { font-size: .72rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--ma-muted); }

    /* Filter */
    html body .apps-page .ma-filter { display: flex; gap: 8px; flex-wrap: wrap; margin: 0 0 16px; }
    html body .apps-page .ma-filter button {
        display: inline-flex; align-items: center; gap: 7px; padding: 7px 14px; border-radius: 999px; cursor: pointer;
        background: #fff; border: 1px solid var(--ma-line); color: var(--ma-navy); font: inherit; font-size: .84rem; font-weight: 600;
        transition: background .2s, border-color .2s, color .2s;
    }
    html body .apps-page .ma-filter button b { font-weight: 700; color: var(--ma-muted); }
    html body .apps-page .ma-filter button:hover { border-color: #c4d2ec; background: var(--ma-tint); }
    html body .apps-page .ma-filter button.active { background: var(--ma-blue); border-color: var(--ma-blue); color: #fff; }
    html body .apps-page .ma-filter button.active b { color: #f6cf6b; }
    html body .apps-page .ma-none { display: none; padding: 26px; text-align: center; color: var(--ma-muted); font-size: .9rem; }

    /* Flash panel */
    html body .apps-page > .wf-panel { margin-bottom: 16px; }

    /* Application cards */
    html body .apps-page .app-list { display: flex; flex-direction: column; gap: 14px; }
    html body .apps-page .app-card {
        --edge: #f0b429;
        display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 16px 22px;
        padding: 20px 22px; border-left: 4px solid var(--edge); transition: border-color .2s, box-shadow .2s;
    }
    html body .apps-page .app-card.is-approved  { --edge: #16a34a; }
    html body .apps-page .app-card.is-review,
    html body .apps-page .app-card.is-traveling { --edge: var(--ma-blue2); }
    html body .apps-page .app-card.is-completed { --edge: var(--ma-navy); }
    html body .apps-page .app-card.is-rejected  { --edge: #dc2626; }
    html body .apps-page .app-card:hover { box-shadow: 0 1px 2px rgba(12, 31, 74, .05), 0 14px 30px -20px rgba(12, 31, 74, .35); }

    html body .apps-page .app-info { display: flex; flex-direction: column; gap: 9px; min-width: 0; flex: 1 1 360px; }
    html body .apps-page .app-title { font-family: var(--font-heading); font-size: 1.1rem; font-weight: 800; color: var(--ma-navy); }
    html body .apps-page .app-meta { display: flex; flex-wrap: wrap; gap: 6px; font-size: .8rem; font-weight: 600; color: var(--ma-navy); }
    html body .apps-page .app-meta span { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 999px; background: #f8fafd; border: 1px solid #edf1f7; }
    html body .apps-page .app-meta i { color: var(--ma-blue); font-size: .9em; }
    html body .apps-page .app-applied { font-size: .8rem; color: var(--ma-muted); }

    html body .apps-page .app-status { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; flex-shrink: 0; }

    /* Status badges */
    html body .apps-page .status-badge { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 999px; font-size: .78rem; font-weight: 700; text-transform: none; letter-spacing: 0; border: 1px solid transparent; }
    html body .apps-page .badge-pending   { background: #fffbeb; color: #92400e; border-color: #fde68a; }
    html body .apps-page .badge-review,
    html body .apps-page .badge-traveling { background: var(--ma-tint); color: var(--ma-blue); border-color: #c4d2ec; }
    html body .apps-page .badge-approved  { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
    html body .apps-page .badge-completed { background: var(--ma-navy); color: #fff; }
    html body .apps-page .badge-rejected  { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }

    /* Buttons: solid blue (primary), white outline (secondary) */
    html body .apps-page .ma-btn {
        display: inline-flex; align-items: center; gap: 8px; padding: 9px 16px; border-radius: 10px; text-decoration: none;
        font-family: var(--font-heading); font-weight: 700; font-size: .85rem; border: 1px solid transparent; transition: background .2s, border-color .2s, color .2s;
    }
    html body .apps-page .ma-btn.primary { background: var(--ma-blue); color: #fff; }
    html body .apps-page .ma-btn.primary i { color: #f6cf6b; }
    html body .apps-page .ma-btn.primary:hover { background: var(--ma-blue2); color: #fff; }
    html body .apps-page .ma-btn.ghost { background: #fff; color: var(--ma-blue); border-color: #c4d2ec; }
    html body .apps-page .ma-btn.ghost i { color: var(--ma-blue); }
    html body .apps-page .ma-btn.ghost:hover { background: var(--ma-tint); border-color: var(--ma-blue2); }
    html body .apps-page a:focus-visible, html body .apps-page button:focus-visible { outline: 3px solid #f6cf6b; outline-offset: 2px; }

    /* Stepper and next step */
    html body .apps-page .app-card .wf-stepper { flex: 1 1 100%; margin: 2px 0 0; padding-top: 16px; border-top: 1px solid #edf1f7; }
    html body .apps-page .app-next { flex: 1 1 100%; display: flex; align-items: flex-start; gap: 10px; margin: 0; padding: 10px 14px; border-radius: 10px; background: var(--ma-tint); font-size: .86rem; color: var(--ma-navy); line-height: 1.5; }
    html body .apps-page .app-next i { margin-top: 3px; color: var(--ma-blue); }

    /* Empty state */
    html body .apps-page .empty-state { text-align: center; padding: 46px 24px; }
    html body .apps-page .empty-state .ma-tile { margin: 0 auto 14px; width: 60px; height: 60px; font-size: 1.4rem; }
    html body .apps-page .empty-state h4 { font-family: var(--font-heading); font-size: 1.15rem; color: var(--ma-navy); margin: 0 0 6px; }
    html body .apps-page .empty-state p { color: var(--ma-muted); font-size: .93rem; max-width: 420px; margin: 0 auto 18px; }

    @media (max-width: 768px) {
        html body .apps-page .apps-header { padding: 18px 16px; }
        html body .apps-page .apps-stat { flex: 1; min-width: 0; }
        html body .apps-page .app-card { flex-direction: column; align-items: stretch; padding: 18px 16px; }
        html body .apps-page .app-status { padding-top: 12px; border-top: 1px solid #edf1f7; }
        html body .apps-page .app-status .status-badge { margin-right: auto; }
    }
</style>

<section class="content-card apps-page" aria-labelledby="applications-title">
    <header class="apps-header ma-card">
        <div class="apps-head-copy">
            <div class="ma-tile" aria-hidden="true"><i class="fa-regular fa-file-lines"></i></div>
            <div>
                <h2 id="applications-title"><?= $currentPage === 'application_status' ? 'Application Status' : 'My Applications' ?></h2>
                <p><?= h(site_text('portal_intro_applications')) ?></p>
            </div>
        </div>
        <?php if ($applications): ?>
            <div class="apps-stats">
                <div class="apps-stat"><strong><?= $appsTotal ?></strong><span>Total</span></div>
                <div class="apps-stat"><strong><?= $groupCounts['waiting'] ?></strong><span>In review</span></div>
                <div class="apps-stat"><strong><?= $groupCounts['active'] ?></strong><span>Approved</span></div>
            </div>
        <?php endif; ?>
    </header>

    <?php
    $listFlash = $_SESSION['apply_flash'] ?? null;
    unset($_SESSION['apply_flash']);
    if ($listFlash): ?>
        <div class="wf-panel wf-<?= ($listFlash['type'] ?? '') === 'success' ? 'success' : 'danger' ?>" role="status">
            <i class="fa-solid <?= ($listFlash['type'] ?? '') === 'success' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>" aria-hidden="true"></i>
            <div><p><?= h($listFlash['msg'] ?? '') ?></p></div>
        </div>
    <?php endif; ?>

    <?php if ($loadError): ?>
        <div class="wf-panel wf-danger" role="alert">
            <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
            <div><p>Your applications could not be loaded right now. Please refresh the page or try again later.</p></div>
        </div>
    <?php elseif (!$applications): ?>
        <div class="empty-state ma-card">
            <div class="ma-tile" aria-hidden="true"><i class="fa-regular fa-file-lines"></i></div>
            <h4>No applications yet</h4>
            <p>You haven't applied for any programs yet. Browse the programs that are open for you to get started.</p>
            <a href="?page=available_programs" class="ma-btn primary">
                Browse programs <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
            </a>
        </div>
    <?php else: ?>
        <?php if ($appsTotal > 1): ?>
            <div class="ma-filter" role="group" aria-label="Filter applications">
                <button type="button" class="active" data-filter="all" aria-pressed="true">All <b><?= $appsTotal ?></b></button>
                <?php foreach (['waiting' => 'In review', 'active' => 'Approved', 'done' => 'Completed', 'rejected' => 'Not approved'] as $gKey => $gLabel):
                    if (!$groupCounts[$gKey]) continue; ?>
                    <button type="button" data-filter="<?= $gKey ?>" aria-pressed="false"><?= h($gLabel) ?> <b><?= $groupCounts[$gKey] ?></b></button>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="app-list">
            <?php foreach ($applications as $application):
                $status = strtolower((string)($application['status'] ?? '')) ?: 'submitted';
                /* Status -> [badge class, card class, icon] */
                [$badgeClass, $cardClass, $badgeIcon] = match ($status) {
                    'approved'     => ['badge-approved',  'is-approved',  'fa-circle-check'],
                    'traveling'    => ['badge-traveling', 'is-traveling', 'fa-plane-departure'],
                    'completed'    => ['badge-completed', 'is-completed', 'fa-flag-checkered'],
                    'rejected'     => ['badge-rejected',  'is-rejected',  'fa-circle-xmark'],
                    'under_review' => ['badge-review',    'is-review',    'fa-magnifying-glass'],
                    default        => ['badge-pending',   'is-pending',   'fa-clock'],
                };
                $partnerInst = $application['partner_institution'] ?? null;
                $countryName = $application['country_name'] ?? null;
                $startDay    = $fmtDay($application['start_date'] ?? null);
                $endDay      = $fmtDay($application['end_date'] ?? null);
                $appliedDay  = $fmtDay($application['created_at'] ?? null);
            ?>
                <article class="app-card ma-card <?= $cardClass ?>" data-group="<?= h($appGroup($status)) ?>">
                    <div class="app-info">
                        <div class="app-title"><?= h($application['program_name'] ?? 'Program unavailable') ?></div>
                        <div class="app-meta">
                            <?php if ($partnerInst): ?>
                                <span><i class="fa-solid fa-building-columns" aria-hidden="true"></i> <?= h($partnerInst) ?></span>
                            <?php endif; ?>
                            <?php if ($countryName): ?>
                                <span><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= h($countryName) ?></span>
                            <?php endif; ?>
                            <?php if ($startDay && $endDay): ?>
                                <span><i class="fa-regular fa-calendar" aria-hidden="true"></i> <?= h($startDay) ?> – <?= h($endDay) ?></span>
                            <?php endif; ?>
                        </div>
                        <?php if ($appliedDay): ?>
                            <span class="app-applied">Applied <?= h($appliedDay) ?></span>
                        <?php endif; ?>
                    </div>

                    <div class="app-status">
                        <span class="status-badge <?= $badgeClass ?>">
                            <i class="fa-solid <?= $badgeIcon ?>" aria-hidden="true"></i>
                            <?= h(ucfirst(str_replace('_', ' ', $status))) ?>
                        </span>
                        <?php if (wfDocumentsUnlocked($status)): ?>
                            <a class="ma-btn primary" href="?page=documents&application=<?= (int)$application['id'] ?>">
                                <i class="fa-solid fa-file-arrow-up" aria-hidden="true"></i> Upload documents
                            </a>
                        <?php elseif ($status !== 'rejected' && (int)$application['req_total'] > 0): ?>
                            <?php /* Sir Kim: requirements and their templates are visible before approval */ ?>
                            <a class="ma-btn ghost" href="?page=documents&application=<?= (int)$application['id'] ?>">
                                <i class="fa-solid fa-list-check" aria-hidden="true"></i> Requirements (<?= (int)$application['req_total'] ?>)
                            </a>
                        <?php endif; ?>
                        <a class="ma-btn <?= wfDocumentsUnlocked($status) ? 'ghost' : 'primary' ?>" href="?page=my_application_detail&id=<?= (int)$application['id'] ?>">
                            View details <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
                        </a>
                    </div>

                    <?= wfRenderStepper($status, ['done' => (int)$application['req_done'], 'total' => (int)$application['req_total']]) ?>
                    <p class="app-next"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><span><strong>Next:</strong> <?= h(wfBanner($status)[2]) ?>.</span></p>
                </article>
            <?php endforeach; ?>
            <div class="ma-card ma-none" id="maNone">No applications in this group.</div>
        </div>
    <?php endif; ?>
</section>

<script>
/* Filter applications by status group */
(function () {
    var bar = document.querySelector('.apps-page .ma-filter');
    if (!bar) return;
    var cards = document.querySelectorAll('.apps-page .app-card');
    var none  = document.getElementById('maNone');
    bar.addEventListener('click', function (e) {
        var btn = e.target.closest('button[data-filter]');
        if (!btn) return;
        bar.querySelectorAll('button').forEach(function (b) {
            b.classList.toggle('active', b === btn);
            b.setAttribute('aria-pressed', b === btn ? 'true' : 'false');
        });
        var f = btn.dataset.filter, shown = 0;
        cards.forEach(function (c) {
            var on = f === 'all' || c.dataset.group === f;
            c.style.display = on ? '' : 'none';
            if (on) shown++;
        });
        if (none) none.style.display = shown ? 'none' : 'block';
    });
})();
</script>