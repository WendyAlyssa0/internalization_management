<?php
if (!isset($pdo, $userId) || !($pdo instanceof PDO)) {
    header('Location: dashboard.php?page=my_applications');
    exit;
}

/* Safely get the page variable to prevent undefined errors */
$currentPage = $page ?? 'my_applications';
require_once __DIR__ . '/../config/application_documents.php';
/* Requirements apply per participant type (student / faculty / non-teaching) */
$docTypeKey = applicantTypeKey($user ?? []);
$docTypePr  = appDocTypeSql('pr', $docTypeKey);
$docTypePr2 = appDocTypeSql('pr2', $docTypeKey);

/* Schema-safe query */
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
    ORDER BY a.created_at DESC
");
$stmt->execute([$userId]);
$applications = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* Header counts */
$appsTotal  = count($applications);
$appsActive = count(array_filter($applications, static fn($a) =>
    in_array(strtolower((string)($a['status'] ?? '')), ['approved', 'traveling'], true)));
$appsWaiting = count(array_filter($applications, static fn($a) =>
    in_array(strtolower((string)($a['status'] ?? 'submitted')), ['submitted', 'pending', 'under_review', ''], true)));
?>

<style>
    /* =====================================================
       MY APPLICATIONS
       Colours follow the sign-in page, sidebar and home dashboard:
       navy #0c1f4a to PSU blue #1d3f93, gold #f0b429.
       Everything is scoped under .apps-page so other pages are not affected.
       ===================================================== */
    .content-card.apps-page {
        --ma-navy: #0c1f4a; --ma-mid: #12296b; --ma-blue: #1d3f93;
        --ma-gold: #f0b429; --ma-gold-light: #f6cf6b; --ma-gold-deep: #b98512;
        --ma-tint: #f3f6fc; --ma-line: var(--border-light, #e2e8f0); --ma-muted: var(--text-muted, #475569);
        --ma-shadow: 0 1px 2px rgba(12, 31, 74, .05), 0 14px 32px -20px rgba(12, 31, 74, .28);
        padding: 0; overflow: hidden; border-top: 0;
    }

    /* ---------- Header banner ---------- */
    .apps-page .apps-header {
        position: relative; overflow: hidden;
        display: flex; align-items: center; justify-content: space-between; gap: 24px; flex-wrap: wrap;
        margin: 0; padding: 32px 32px 36px; color: #fff;
        background:
            radial-gradient(520px 300px at 100% 0%, rgba(240, 180, 41, .18), transparent 60%),
            radial-gradient(480px 380px at 0% 100%, rgba(29, 63, 147, .6), transparent 70%),
            linear-gradient(160deg, var(--ma-navy) 0%, var(--ma-mid) 55%, var(--ma-blue) 120%);
    }
    .apps-page .apps-header::after { content: ""; position: absolute; left: 0; right: 0; bottom: 0; height: 5px; background: linear-gradient(90deg, var(--ma-gold), var(--ma-gold-deep)); }
    .apps-page .apps-eyebrow {
        display: inline-flex; align-items: center; gap: 8px; margin-bottom: 14px; padding: 6px 14px; border-radius: 999px;
        background: var(--ma-gold); color: var(--ma-navy);
        font-size: .74rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase;
        box-shadow: 0 8px 20px -8px rgba(240, 180, 41, .7);
    }
    .apps-page .apps-header h2 { margin: 0 0 8px; color: #fff; font-family: var(--font-heading); font-size: clamp(1.6rem, 2.6vw, 2.1rem); font-weight: 800; letter-spacing: -.02em; }
    .apps-page .apps-header p { margin: 0; max-width: 62ch; color: rgba(255, 255, 255, .82); line-height: 1.6; }
    .apps-page .apps-stats { display: flex; gap: 12px; flex-wrap: wrap; }
    .apps-page .apps-stat {
        display: flex; flex-direction: column; align-items: center; min-width: 104px; padding: 14px 18px; border-radius: 16px; text-align: center;
        background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .18); backdrop-filter: blur(8px);
    }
    .apps-page .apps-stat strong { font: 800 2rem/1 var(--font-heading); color: var(--ma-gold); font-variant-numeric: tabular-nums; }
    .apps-page .apps-stat span { margin-top: 6px; font-size: .72rem; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: rgba(255, 255, 255, .8); }

    .apps-page .apps-body { padding: 24px 28px 28px; }
    .apps-page .apps-body > .wf-panel { margin-bottom: 20px; }

    /* ---------- Application cards ---------- */
    .apps-page .app-list { display: flex; flex-direction: column; gap: 18px; margin-top: 0; }
    .apps-page .app-card {
        --edge: var(--ma-gold);
        position: relative; overflow: hidden;
        display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 18px 24px;
        padding: 22px 26px 22px 30px; border-radius: 16px;
        background: #fff; border: 1px solid var(--ma-line); box-shadow: var(--ma-shadow);
        transition: transform .25s, box-shadow .25s, border-color .25s;
    }
    /* Coloured edge shows the status at a glance (always visible, not only on hover) */
    .apps-page .app-card::before { content: ''; position: absolute; top: 0; left: 0; width: 5px; height: 100%; background: var(--edge); opacity: 1; }
    .apps-page .app-card.is-approved  { --edge: #16a34a; }
    .apps-page .app-card.is-review    { --edge: var(--ma-blue); }
    .apps-page .app-card.is-traveling { --edge: var(--ma-blue); }
    .apps-page .app-card.is-completed { --edge: var(--ma-navy); }
    .apps-page .app-card.is-rejected  { --edge: #dc2626; }
    .apps-page .app-card:hover { transform: translateY(-3px); border-color: #d5def0; box-shadow: 0 22px 44px -22px rgba(12, 31, 74, .4); }

    .apps-page .app-info { display: flex; flex-direction: column; gap: 10px; min-width: 0; flex: 1 1 360px; }
    .apps-page .app-title { font-family: var(--font-heading); font-size: 1.2rem; font-weight: 800; color: var(--ma-navy); letter-spacing: -.01em; }
    .apps-page .app-meta { display: flex; flex-wrap: wrap; gap: 8px; font-size: .82rem; font-weight: 600; color: var(--ma-navy); }
    .apps-page .app-meta span {
        display: inline-flex; align-items: center; gap: 7px; padding: 5px 11px; border-radius: 999px;
        background: var(--ma-tint); border: 1px solid #e3e9f5;
    }
    .apps-page .app-meta i { color: var(--ma-gold-deep); opacity: 1; font-size: .9em; }
    .apps-page .app-applied { font-size: .8rem; color: var(--ma-muted); }

    .apps-page .app-status { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; flex-shrink: 0; }

    /* Status badges: sentence case with an icon, easier to read than all caps */
    .apps-page .status-badge {
        display: inline-flex; align-items: center; gap: 7px; padding: 7px 14px; border-radius: 999px;
        font-size: .8rem; font-weight: 700; letter-spacing: 0; text-transform: none; border: 1px solid transparent;
    }
    .apps-page .badge-pending   { background: #fffbeb; color: #92400e; border-color: #fde68a; }
    .apps-page .badge-review    { background: #eef2fb; color: var(--ma-blue); border-color: #c9d6f2; }
    .apps-page .badge-approved  { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
    .apps-page .badge-traveling { background: #eef2fb; color: var(--ma-blue); border-color: #c9d6f2; }
    .apps-page .badge-completed { background: var(--ma-navy); color: #fff; }
    .apps-page .badge-rejected  { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }

    /* Buttons */
    .apps-page .btn-view {
        display: inline-flex; align-items: center; gap: 8px; padding: 10px 18px; border-radius: 10px;
        background: linear-gradient(135deg, var(--ma-navy), var(--ma-blue)); color: #fff;
        font-family: var(--font-heading); font-weight: 700; font-size: .86rem; text-decoration: none;
        box-shadow: 0 10px 22px -12px rgba(12, 31, 74, .8);
        transition: transform .2s, box-shadow .2s;
    }
    .apps-page .btn-view i { color: var(--ma-gold); font-size: .75rem; transition: transform .2s; }
    .apps-page .btn-view:hover { color: #fff; background: linear-gradient(135deg, var(--ma-navy), var(--ma-blue)); transform: translateY(-1px); box-shadow: 0 14px 26px -12px rgba(12, 31, 74, .85); }
    .apps-page .btn-view:hover i { transform: translateX(3px); }
    .apps-page .app-status .wf-btn-gold {
        display: inline-flex; align-items: center; gap: 8px; padding: 10px 18px; border-radius: 10px;
        background: var(--ma-gold); color: var(--ma-navy); border: 0;
        font-family: var(--font-heading); font-weight: 700; font-size: .86rem; text-decoration: none;
        box-shadow: 0 10px 22px -10px rgba(240, 180, 41, .8);
        transition: background .2s, transform .2s;
    }
    .apps-page .app-status .wf-btn-gold:hover { background: var(--ma-gold-light); transform: translateY(-1px); }

    /* Stepper and next step */
    .apps-page .app-card .wf-stepper { flex: 1 1 100%; margin: 4px 0 0; padding-top: 18px; border-top: 1px dashed var(--ma-line); }
    .apps-page .app-next {
        flex: 1 1 100%; display: flex; align-items: flex-start; gap: 10px; margin: 0;
        padding: 10px 14px; border-radius: 10px; background: var(--ma-tint); border-left: 3px solid var(--edge);
        font-size: .86rem; color: var(--ma-navy); line-height: 1.5;
    }
    .apps-page .app-next i { margin-top: 3px; color: var(--ma-blue); }
    .apps-page .app-next strong { font-weight: 700; }

    /* ---------- Empty state ---------- */
    .apps-page .empty-state { text-align: center; padding: 52px 24px; background: var(--ma-tint); border-radius: 16px; border: 2px dashed #cbd5e1; }
    .apps-page .empty-icon {
        width: 72px; height: 72px; margin: 0 auto 18px; display: grid; place-items: center; border-radius: 50%;
        background: linear-gradient(135deg, var(--ma-navy), var(--ma-blue)); color: var(--ma-gold); font-size: 1.6rem;
        box-shadow: 0 0 0 8px rgba(240, 180, 41, .14);
    }
    .apps-page .empty-state h4 { font-family: var(--font-heading); font-size: 1.2rem; color: var(--ma-navy); margin: 0 0 8px; }
    .apps-page .empty-state p { color: var(--ma-muted); font-size: .95rem; max-width: 420px; margin: 0 auto 22px; }
    .apps-page .btn-gold {
        display: inline-flex; align-items: center; gap: 8px; padding: 12px 24px; border-radius: 10px;
        background: var(--ma-gold); color: var(--ma-navy); font-family: var(--font-heading); font-weight: 700; text-decoration: none;
        box-shadow: 0 10px 24px -8px rgba(240, 180, 41, .7); transition: background .2s, transform .2s;
    }
    .apps-page .btn-gold:hover { background: var(--ma-gold-light); transform: translateY(-1px); }

    /* Keyboard focus */
    .apps-page a:focus-visible { outline: 3px solid var(--ma-gold); outline-offset: 2px; }

    /* ---------- Responsive ---------- */
    @media (max-width: 768px) {
        .apps-page .apps-header { padding: 24px 20px 28px; }
        .apps-page .apps-stat { min-width: 0; flex: 1; padding: 10px 12px; }
        .apps-page .apps-stat strong { font-size: 1.5rem; }
        .apps-page .apps-body { padding: 18px 16px 20px; }
        .apps-page .app-card { flex-direction: column; align-items: stretch; gap: 16px; padding: 20px 18px 20px 22px; }
        .apps-page .app-status { width: 100%; padding-top: 14px; border-top: 1px solid var(--ma-line); }
        .apps-page .app-status .status-badge { margin-right: auto; }
    }
    @media (prefers-reduced-motion: reduce) {
        .apps-page .app-card, .apps-page .btn-view, .apps-page .btn-gold, .apps-page .wf-btn-gold { transition: none; }
        .apps-page .app-card:hover, .apps-page .btn-view:hover, .apps-page .btn-gold:hover { transform: none; }
    }
</style>

<?php /* Same blue as the public website and sign-in pages: #2f62c9 → #1d3f93, gold #f0b429. Scoped to .apps-page. */ ?>
<style>
    .content-card.apps-page { --ma-grad: linear-gradient(160deg, #2f62c9, #1d3f93); --ma-tint: #eef3fb; border-radius: 18px; border: 1px solid #d3ddef; }
    .apps-page .apps-header {
        background:
            radial-gradient(420px 260px at 100% 0%, rgba(240, 180, 41, .26), transparent 62%),
            radial-gradient(rgba(255, 255, 255, .10) 1px, transparent 1px) 0 0 / 20px 20px,
            linear-gradient(160deg, #2f62c9 0%, #1d3f93 70%, #17306b 100%);
    }
    .apps-page .apps-header > * { position: relative; z-index: 1; }
    .apps-page .apps-header::before { content: ""; position: absolute; right: -70px; top: -80px; width: 240px; height: 240px; border-radius: 50%; border: 2px dashed rgba(240, 180, 41, .45); animation: maSpin 40s linear infinite; pointer-events: none; }
    .apps-page .apps-header::after { height: 4px; background: linear-gradient(90deg, #f0b429, #f6cf6b, #f0b429); background-size: 200% 100%; animation: maFlow 6s linear infinite; }
    .apps-page .apps-stat { animation: maFloat 5s ease-in-out infinite; }
    .apps-page .apps-stat:nth-child(2) { animation-delay: .6s; }
    .apps-page .apps-stat:nth-child(3) { animation-delay: 1.2s; }
    .apps-page .app-card { animation: maIn .45s ease both; }
    .apps-page .app-card:nth-child(2) { animation-delay: .06s; }
    .apps-page .app-card:nth-child(n+3) { animation-delay: .12s; }
    .apps-page .app-card.is-review, .apps-page .app-card.is-traveling { --edge: #2f62c9; }
    .apps-page .app-card:hover { border-color: #b9c9ea; }
    .apps-page .app-meta span { background: var(--ma-tint); border-color: #d3ddef; }
    .apps-page .badge-review, .apps-page .badge-traveling { background: var(--ma-tint); color: #1d3f93; border-color: #c4d2ec; }
    .apps-page .btn-view, .apps-page .btn-view:hover, .apps-page .empty-icon { background: var(--ma-grad); }
    .apps-page .btn-view, .apps-page .app-status .wf-btn-gold, .apps-page .btn-reqs { border-radius: 999px; position: relative; overflow: hidden; }
    .apps-page .btn-view::after, .apps-page .app-status .wf-btn-gold::after { content: ""; position: absolute; top: 0; left: -60%; width: 40%; height: 100%; background: linear-gradient(100deg, transparent, rgba(255,255,255,.35), transparent); transform: skewX(-18deg); transition: left .6s; }
    .apps-page .btn-view:hover::after, .apps-page .app-status .wf-btn-gold:hover::after { left: 120%; }
    .apps-page .btn-reqs {
        display: inline-flex; align-items: center; gap: 8px; padding: 9px 16px; text-decoration: none;
        background: #fff; color: #1d3f93; border: 1.5px solid #c4d2ec; font-family: var(--font-heading); font-weight: 700; font-size: .86rem;
        transition: background .2s, border-color .2s;
    }
    .apps-page .btn-reqs i { color: #b98512; }
    .apps-page .btn-reqs:hover { background: var(--ma-tint); border-color: #2f62c9; }
    .apps-page .app-next { background: var(--ma-tint); }
    .apps-page .app-next i { color: #2f62c9; }

    @keyframes maSpin  { to { transform: rotate(360deg); } }
    @keyframes maFlow  { to { background-position: -200% 0; } }
    @keyframes maFloat { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-4px); } }
    @keyframes maIn    { from { opacity: 0; translate: 0 10px; } to { opacity: 1; translate: 0 0; } }

    @media (prefers-reduced-motion: reduce) {
        .apps-page .apps-header::before, .apps-page .apps-header::after, .apps-page .apps-stat, .apps-page .app-card { animation: none; }
    }
</style>

<section class="content-card apps-page" aria-labelledby="applications-title">
    <div class="apps-header">
        <div>
            <span class="apps-eyebrow"><i class="fa-regular fa-file-lines" aria-hidden="true"></i> My application</span>
            <h2 id="applications-title"><?= $currentPage === 'application_status' ? 'Application Status' : 'My Applications' ?></h2>
            <p><?= h(site_text('portal_intro_applications')) ?></p>
        </div>
        <?php if ($applications): ?>
        <div class="apps-stats">
            <div class="apps-stat"><strong><?= $appsTotal ?></strong><span>Total</span></div>
            <div class="apps-stat"><strong><?= $appsWaiting ?></strong><span>In review</span></div>
            <div class="apps-stat"><strong><?= $appsActive ?></strong><span>Approved</span></div>
        </div>
        <?php endif; ?>
    </div>

    <div class="apps-body">

    <?php
    $listFlash = $_SESSION['apply_flash'] ?? null;
    unset($_SESSION['apply_flash']);
    if ($listFlash): ?>
        <div class="wf-panel wf-<?= ($listFlash['type'] ?? '') === 'success' ? 'success' : 'danger' ?>" role="status">
            <i class="fa-solid <?= ($listFlash['type'] ?? '') === 'success' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>" aria-hidden="true"></i>
            <div><p><?= h($listFlash['msg'] ?? '') ?></p></div>
        </div>
    <?php endif; ?>

    <?php if (!$applications): ?>
        <div class="empty-state">
            <div class="empty-icon">
                <i class="fa-regular fa-file-lines"></i>
            </div>
            <h4>No applications yet</h4>
            <p>You haven't applied for any programs yet. Browse our available programs to get started!</p>
            <a href="?page=available_programs" class="btn-gold">
                Browse Programs <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
            </a>
        </div>
    <?php else: ?>
        <div class="app-list">
            <?php foreach ($applications as $application):
                $status = strtolower((string)($application['status'] ?? 'submitted'));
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
            ?>
                <div class="app-card <?= $cardClass ?>">
                    <div class="app-info">
                        <div class="app-title"><?= h($application['program_name'] ?? 'Program unavailable') ?></div>
                        
                        <div class="app-meta">
                            <?php if ($partnerInst): ?>
                                <span><i class="fa-solid fa-building-columns"></i> <?= h($partnerInst) ?></span>
                            <?php endif; ?>
                            
                            <?php if ($countryName): ?>
                                <span><i class="fa-solid fa-location-dot"></i> <?= h($countryName) ?></span>
                            <?php endif; ?>
                            
                            <?php if (!empty($application['start_date']) && !empty($application['end_date'])): ?>
                                <span>
                                    <i class="fa-regular fa-calendar"></i>
                                    <?= h(date('M j, Y', strtotime($application['start_date']))) ?> – <?= h(date('M j, Y', strtotime($application['end_date']))) ?>
                                </span>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($application['created_at'])): ?>
                            <span class="app-applied">Applied <?= h(date('M j, Y', strtotime((string)$application['created_at']))) ?></span>
                        <?php endif; ?>
                    </div>
                    
                    <div class="app-status">
                        <span class="status-badge <?= $badgeClass ?>">
                            <i class="fa-solid <?= $badgeIcon ?>" aria-hidden="true"></i>
                            <?= h(ucfirst(str_replace('_', ' ', $status))) ?>
                        </span>
                        
                        <a class="btn-view" href="?page=my_application_detail&id=<?= (int)$application['id'] ?>">
                            View Details <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
                        </a>
                        <?php if (wfDocumentsUnlocked($status)): ?>
                            <a class="wf-btn wf-btn-gold" href="?page=documents&application=<?= (int)$application['id'] ?>">
                                <i class="fa-solid fa-file-arrow-up"></i> Upload documents
                            </a>
                        <?php elseif ($status !== 'rejected' && (int)$application['req_total'] > 0): ?>
                            <?php /* Sir Kim: requirements and their templates are visible before approval */ ?>
                            <a class="btn-reqs" href="?page=documents&application=<?= (int)$application['id'] ?>">
                                <i class="fa-solid fa-list-check" aria-hidden="true"></i> Requirements (<?= (int)$application['req_total'] ?>)
                            </a>
                        <?php endif; ?>
                    </div>

                    <?= wfRenderStepper($status, ['done' => (int)$application['req_done'], 'total' => (int)$application['req_total']]) ?>
                    <p class="app-next"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><span><strong>Next:</strong> <?= h(wfBanner($status)[2]) ?>.</span></p>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    </div>
</section>