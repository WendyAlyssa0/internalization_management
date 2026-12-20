<?php

if (!isset($pdo, $userId, $user) || !($pdo instanceof PDO)) {
    header('Location: dashboard.php?page=my_applications');
    exit;
}

require_once __DIR__ . '/../config/application_documents.php';
/* Requirements apply per participant type (student / faculty / non-teaching) */
$docTypeKey = applicantTypeKey($user ?? []);
$docTypePr  = appDocTypeSql('pr', $docTypeKey);

$appId = (int) ($_GET['id'] ?? 0);

if ($appId <= 0) {
    header('Location: ?page=my_applications');
    exit;
}

try {

    /* =====================================================
       FETCH APPLICATION DETAILS
    ===================================================== */

    $stmt = $pdo->prepare("
        SELECT
            a.id,
            a.program_id,
            a.status,
            a.created_at,
            a.semester,
            a.school_year,
            a.reason,
            a.reviewed_at,
            a.approval_date,
            p.program_name,
            p.start_date,
            p.end_date,
            partner.institution_name AS partner_institution,
            country.country_name AS country_name
        FROM applications a
        LEFT JOIN programs p
            ON p.id = a.program_id
        LEFT JOIN partners partner
            ON partner.id = p.partner_id
        LEFT JOIN countries country
            ON country.id = p.country_id
        WHERE a.id = ?
          AND a.applicant_id = ?
        LIMIT 1
    ");

    $stmt->execute([$appId, $userId]);
    $app = $stmt->fetch(PDO::FETCH_ASSOC);

    /* =====================================================
       CHECK IF APPLICATION EXISTS
    ===================================================== */

    if (!$app) {
        echo '<div class="content-card"><p>Application not found.</p></div>';
        return;
    }

    /* =====================================================
       FETCH PROGRAM REQUIREMENTS
       Requirements assigned by the Admin
    ===================================================== */

    /* Sir Kim: requirements must be visible. Use the same checklist as the Documents page
       (name typed by the admin or from the library, template, upload status), so both pages match.
       The fallback query keeps requirements even without a row in the requirements library. */
    $requirements = [];
    $hasChecklist = false;
    if (function_exists('applicationChecklist')) {
        try {
            $requirements = applicationChecklist($pdo, $userId, $appId, (int)$app['program_id'], $docTypeKey);
            $hasChecklist = true;
        } catch (Throwable $e) {
            error_log('Application detail checklist: ' . $e->getMessage());
        }
    }
    if (!$hasChecklist) {
        $reqStmt = $pdo->prepare("
            SELECT
                pr.id,
                COALESCE(NULLIF(" . prCol('pr', 'requirement_name') . ", ''), r.requirement_name, 'Requirement') AS requirement_name,
                COALESCE(NULLIF(" . prCol('pr', 'description') . ", ''), r.description) AS description,
                pr.is_required,
                " . prCol('pr', 'submit_with_application', '0') . " AS submit_with_application
            FROM program_requirements pr
            LEFT JOIN requirements r ON r.id = pr.requirement_id
            WHERE pr.program_id = ? AND $docTypePr
            ORDER BY pr.is_required DESC, requirement_name ASC
        ");
        $reqStmt->execute([$app['program_id']]);
        $requirements = $reqStmt->fetchAll(PDO::FETCH_ASSOC);
    }
    /* Required first, then by name */
    usort($requirements, static fn($a, $b) => [(int)empty($a['is_required']), (string)$a['requirement_name']] <=> [(int)empty($b['is_required']), (string)$b['requirement_name']]);

    /* Required-document progress for the workflow stepper (this application only) */
    $progStmt = $pdo->prepare("
        SELECT COUNT(DISTINCT pr.id) AS total,
               COUNT(DISTINCT CASE WHEN ud.id IS NOT NULL AND COALESCE(ud.status, 'pending') <> 'rejected' THEN pr.id END) AS done
        FROM program_requirements pr
        LEFT JOIN user_documents ud
               ON ud.requirement_id = pr.id AND ud.user_id = ?
              AND (ud.application_id = ? OR ud.application_id IS NULL)
        WHERE pr.program_id = ? AND pr.is_required = 1 AND $docTypePr
    ");
    $progStmt->execute([$userId, $appId, $app['program_id']]);
    $docProgress = $progStmt->fetch(PDO::FETCH_ASSOC) ?: ['total' => 0, 'done' => 0];

    /* Initial application materials submitted with this application (e.g. letter of intent) */
    $matStmt = $pdo->prepare("
        SELECT pr.id AS program_requirement_id,
               COALESCE(NULLIF(" . prCol('pr', 'requirement_name') . ", ''), r.requirement_name, 'Document') AS requirement_name,
               ud.status, ud.uploaded_at
        FROM user_documents ud
        INNER JOIN program_requirements pr ON pr.id = ud.requirement_id
        LEFT JOIN requirements r ON r.id = pr.requirement_id
        WHERE ud.user_id = ? AND ud.application_id = ? AND " . prCol('pr', 'submit_with_application', '0') . " = 1
        ORDER BY requirement_name
    ");
    $matStmt->execute([$userId, $appId]);
    $initialMaterials = $matStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {

    error_log('Application detail error: ' . $e->getMessage());

    echo '<div class="content-card">
            <p>Unable to load application details. Please try again later.</p>
          </div>';

    return;
}

/* =====================================================
   APPLICATION STATUS
===================================================== */

if (!function_exists('wfRenderStepper')) {
    require_once __DIR__ . '/../config/application_workflow.php';
}
$status = strtolower((string) $app['status']);


/* Status -> [badge class, label icon] (sentence case label is built below) */
[$badgeClass, $badgeIcon] = match ($status) {
    'approved'     => ['badge-approved',  'fa-circle-check'],
    'traveling'    => ['badge-traveling', 'fa-plane-departure'],
    'completed'    => ['badge-completed', 'fa-flag-checkered'],
    'rejected'     => ['badge-rejected',  'fa-circle-xmark'],
    'under_review' => ['badge-review',    'fa-magnifying-glass'],
    default        => ['badge-pending',   'fa-clock'],
};
$statusLabel = ucfirst(str_replace('_', ' ', $status ?: 'submitted'));
$fmtDate = static fn($d) => (!empty($d) && ($t = strtotime((string)$d)) > 0) ? date('M d, Y', $t) : 'TBA';
$reqCount = count($requirements);
$reqRequired = count(array_filter($requirements, static fn($r) => (int)($r['is_required'] ?? 0) === 1));
/* Upload progress across all listed requirements (from the checklist states) */
$reqUploaded = count(array_filter($requirements, static fn($r) => in_array((string)($r['state'] ?? ''), ['pending', 'approved'], true)));
$reqPct      = $reqCount ? (int)round($reqUploaded / $reqCount * 100) : 0;
$showReqProgress = $hasChecklist && $reqCount > 0 && $status !== 'rejected';
?>

<style>
/* =====================================================
   APPLICATION DETAIL: clean style (same as Home and Documents)
   White cards with a 1px border, soft icon tiles, solid blue buttons.
   Scoped under .ad-page and .requirements-section.
===================================================== */
html body .ad-page, html body .requirements-section {
    --ad-navy: #0c1f4a; --ad-blue: #1d3f93; --ad-blue2: #2f62c9; --ad-line: #e3e9f3; --ad-tint: #eef3fb; --ad-muted: #64748b;
    --ad-shadow: 0 1px 2px rgba(12, 31, 74, .04), 0 8px 24px -18px rgba(12, 31, 74, .25);
}
html body .ad-page *, html body .requirements-section * { box-sizing: border-box; }
html body .ad-page .visually-hidden { position: absolute !important; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
html body section.content-card.ad-page {
    padding: 0 !important; overflow: hidden; background: #fff !important;
    border: 1px solid var(--ad-line) !important; border-radius: 16px !important; box-shadow: var(--ad-shadow) !important;
}

/* Header (white) */
html body .ad-page .ad-header { padding: 22px 26px 20px; background: #fff; border-bottom: 1px solid #edf1f7; color: var(--ad-navy); }
html body .ad-page .back-link {
    display: inline-flex; align-items: center; gap: 8px; margin-bottom: 14px;
    color: var(--ad-blue); font-size: .84rem; font-weight: 700; text-decoration: none;
}
html body .ad-page .back-link:hover { color: var(--ad-blue2); text-decoration: underline; }
html body .ad-page .ad-title-row { display: flex; align-items: flex-start; justify-content: space-between; gap: 14px; flex-wrap: wrap; }
html body .ad-page .ad-header h2 { margin: 0; color: var(--ad-navy); font-family: var(--font-heading); font-size: clamp(1.3rem, 2.3vw, 1.7rem); font-weight: 800; line-height: 1.25; }
html body .ad-page .ad-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 12px; }
html body .ad-page .ad-chip {
    display: inline-flex; align-items: center; gap: 6px; padding: 5px 11px; border-radius: 999px;
    background: #f8fafd; border: 1px solid #edf1f7; color: var(--ad-navy); font-size: .8rem; font-weight: 600;
}
html body .ad-page .ad-chip i { color: var(--ad-blue); }

/* Status badges */
html body .ad-page .status-badge { display: inline-flex; align-items: center; gap: 6px; padding: 7px 14px; border-radius: 999px; border: 1px solid transparent; font-size: .82rem; font-weight: 700; text-transform: none; letter-spacing: 0; white-space: nowrap; }
html body .ad-page .badge-pending   { background: #fffbeb; color: #92400e; border-color: #fde68a; }
html body .ad-page .badge-review,
html body .ad-page .badge-traveling { background: var(--ad-tint); color: var(--ad-blue); border-color: #c4d2ec; }
html body .ad-page .badge-approved  { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
html body .ad-page .badge-completed { background: var(--ad-navy); color: #fff; }
html body .ad-page .badge-rejected  { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }

/* Body */
html body .ad-page .ad-body { padding: 22px 26px 26px; }
html body .ad-page .ad-body > .wf-panel, html body .ad-page .ad-body > .wf-stepper { margin-bottom: 16px; }
html body .ad-page .ad-section-title { display: flex; align-items: center; gap: 10px; margin: 26px 0 12px; font-family: var(--font-heading); font-size: 1.05rem; font-weight: 800; color: var(--ad-navy); }
html body .ad-page .ad-section-title i,
html body .requirements-section .requirements-header h3 i {
    width: 34px; height: 34px; flex: 0 0 34px; display: inline-grid; place-items: center; border-radius: 10px; font-size: .85rem;
    background: var(--ad-tint); color: var(--ad-blue);
}

/* Detail tiles */
html body .ad-page .detail-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 10px; }
html body .ad-page .detail-item { display: flex; align-items: flex-start; gap: 12px; padding: 13px 14px; border-radius: 12px; background: #f8fafd; border: 1px solid #edf1f7; }
html body .ad-page .detail-item > i { width: 32px; height: 32px; flex: 0 0 32px; display: inline-grid; place-items: center; border-radius: 10px; background: var(--ad-tint); color: var(--ad-blue); font-size: .82rem; }
html body .ad-page .detail-item > div { min-width: 0; }
html body .ad-page .detail-item label { display: block; margin-bottom: 2px; font-size: .7rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--ad-muted); }
html body .ad-page .detail-item strong { display: block; font-size: .93rem; font-weight: 700; color: var(--ad-navy); word-break: break-word; }
html body .ad-page .detail-item.is-wide { grid-column: 1 / -1; }
html body .ad-page .detail-item .ad-purpose { margin: 4px 0 0; line-height: 1.7; color: #1e293b; font-size: .92rem; }
html body .ad-page .detail-item.is-decided-approved > i { background: #ecfdf5; color: #047857; }
html body .ad-page .detail-item.is-decided-rejected > i { background: #fef2f2; color: #b91c1c; }

/* Initial materials */
html body .ad-page .ad-materials { list-style: none; margin: 8px 0 0; padding: 0; display: flex; flex-direction: column; gap: 6px; }
html body .ad-page .ad-materials li { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; padding: 9px 12px; border-radius: 10px; background: #fff; border: 1px solid var(--ad-line); }
html body .ad-page .ad-materials a { display: inline-flex; align-items: center; gap: 8px; font-weight: 700; color: var(--ad-blue); text-decoration: none; }
html body .ad-page .ad-materials a:hover { text-decoration: underline; }
html body .ad-page .ad-mat-state { padding: 3px 10px; border-radius: 999px; font-size: .76rem; font-weight: 700; border: 1px solid transparent; }
html body .ad-page .ad-mat-state.approved { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
html body .ad-page .ad-mat-state.rejected { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
html body .ad-page .ad-mat-state.pending  { background: #fffbeb; color: #92400e; border-color: #fde68a; }

/* Button inside the workflow panel: solid blue */
html body .ad-page .wf-btn-gold {
    display: inline-flex; align-items: center; gap: 8px; padding: 10px 18px; border-radius: 10px; border: 0;
    background: var(--ad-blue); color: #fff; font-family: var(--font-heading); font-weight: 700; font-size: .88rem; text-decoration: none;
    box-shadow: none; transition: background .2s;
}
html body .ad-page .wf-btn-gold i { color: #f6cf6b; }
html body .ad-page .wf-btn-gold:hover { background: var(--ad-blue2); color: #fff; transform: none; }

/* =====================================================
   PROGRAM REQUIREMENTS
===================================================== */
html body .requirements-section {
    margin-top: 20px; padding: 22px 24px; background: #fff;
    border: 1px solid var(--ad-line); border-radius: 16px; box-shadow: var(--ad-shadow);
}
html body .requirements-section .requirements-header { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; margin-bottom: 18px; }
html body .requirements-section .requirements-header h3 { display: flex; align-items: center; gap: 10px; margin: 0 0 8px; color: var(--ad-navy); font-size: 1.05rem; font-family: var(--font-heading); font-weight: 800; }
html body .requirements-section .requirements-header p { margin: 0; max-width: 62ch; color: var(--ad-muted); font-size: .88rem; line-height: 1.6; }
html body .requirements-section .requirements-header p a { color: var(--ad-blue); font-weight: 700; }
html body .requirements-section .requirements-count { display: inline-flex; align-items: center; gap: 6px; padding: 6px 13px; border-radius: 999px; white-space: nowrap; background: var(--ad-tint); color: var(--ad-blue); font-size: .78rem; font-weight: 700; }
html body .requirements-section .requirements-count b { color: var(--ad-navy); }
html body .requirements-section .req-progress { flex: 1 1 100%; display: flex; align-items: center; gap: 12px; font-size: .82rem; font-weight: 600; color: var(--ad-muted); }
html body .requirements-section .req-progress .bar { flex: 1; height: 8px; border-radius: 999px; background: #e7edf7; overflow: hidden; }
html body .requirements-section .req-progress .bar span { display: block; height: 100%; border-radius: 999px; background: var(--ad-blue); }
html body .requirements-section .req-progress.is-done .bar span { background: #16a34a; }

html body .requirements-section .requirements-list { display: flex; flex-direction: column; gap: 8px; }
html body .requirements-section .requirement-item { display: flex; justify-content: space-between; align-items: center; gap: 16px; padding: 14px 16px; border-radius: 12px; background: #f8fafd; border: 1px solid #edf1f7; transition: border-color .2s; }
html body .requirements-section .requirement-item:hover { border-color: #d3ddef; }
html body .requirements-section .requirement-content { display: flex; align-items: flex-start; gap: 14px; min-width: 0; }
html body .requirements-section .requirement-icon { width: 38px; height: 38px; min-width: 38px; display: grid; place-items: center; border-radius: 10px; background: var(--ad-tint); color: var(--ad-blue); font-size: .95rem; }
html body .requirements-section .requirement-info { min-width: 0; }
html body .requirements-section .requirement-info strong { display: block; margin-bottom: 3px; color: var(--ad-navy); font-size: .94rem; font-weight: 700; }
html body .requirements-section .requirement-info p { margin: 0; color: var(--ad-muted); font-size: .84rem; line-height: 1.5; }
html body .requirements-section .requirement-side { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; justify-content: flex-end; flex-shrink: 0; }
html body .requirements-section .requirement-type, html body .requirements-section .req-state { padding: 4px 11px; border-radius: 999px; font-size: .74rem; font-weight: 700; border: 1px solid transparent; white-space: nowrap; }
html body .requirements-section .requirement-type.required { background: #fffbeb; color: #92400e; border-color: #fde68a; }
html body .requirements-section .requirement-type.optional { background: #fff; color: var(--ad-blue); border-color: #c4d2ec; }
html body .requirements-section .req-state.missing  { background: #fff; color: #475569; border-color: var(--ad-line); }
html body .requirements-section .req-state.pending  { background: #fffbeb; color: #92400e; border-color: #fde68a; }
html body .requirements-section .req-state.approved { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
html body .requirements-section .req-state.rejected { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
html body .requirements-section .req-when { display: inline-block; margin-top: 4px; font-size: .76rem; font-weight: 600; color: var(--ad-muted); }
html body .requirements-section .req-template {
    display: inline-flex; align-items: center; gap: 6px; margin-top: 8px; padding: 6px 12px; border-radius: 8px; text-decoration: none;
    background: #fff; color: var(--ad-blue); border: 1px solid #c4d2ec; font-size: .78rem; font-weight: 700; transition: background .2s, color .2s;
}
html body .requirements-section .req-template:hover { background: var(--ad-blue); border-color: var(--ad-blue); color: #fff; }
html body .requirements-section .req-template:hover i { color: #f6cf6b; }
html body .requirements-section .requirements-empty { padding: 30px 20px; text-align: center; background: #f8fafd; border: 1px dashed #cbd5e1; border-radius: 12px; }
html body .requirements-section .requirements-empty i { display: block; margin-bottom: 8px; font-size: 1.6rem; color: #94a3b8; }
html body .requirements-section .requirements-empty p { margin: 0; color: var(--ad-muted); font-size: .88rem; }

html body .ad-page a:focus-visible, html body .requirements-section a:focus-visible { outline: 3px solid #f6cf6b; outline-offset: 2px; }

@media (max-width: 600px) {
    html body .ad-page .ad-header { padding: 18px 16px; }
    html body .ad-page .ad-body { padding: 16px; }
    html body .ad-page .detail-grid { grid-template-columns: 1fr; }
    html body .requirements-section { padding: 18px 16px; }
    html body .requirements-section .requirement-item { flex-direction: column; align-items: flex-start; }
    html body .requirements-section .requirement-side { justify-content: flex-start; margin-left: 52px; }
}
</style>


<!-- =====================================================
     APPLICATION DETAILS
===================================================== -->

<section class="content-card ad-page" id="application-details" aria-labelledby="application-title">

    <div class="ad-header">
        <a href="?page=my_applications" class="back-link">
            <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to Applications
        </a>

        <div class="ad-title-row">
            <h2 id="application-title"><?= h($app['program_name'] ?? 'Application details') ?></h2>
            <span class="status-badge <?= h($badgeClass) ?>">
                <i class="fa-solid <?= h($badgeIcon) ?>" aria-hidden="true"></i>
                <span class="visually-hidden">Status:</span> <?= h($statusLabel) ?>
            </span>
        </div>

        <div class="ad-chips">
            <?php if (!empty($app['partner_institution'])): ?>
                <span class="ad-chip"><i class="fa-solid fa-building-columns" aria-hidden="true"></i> <?= h($app['partner_institution']) ?></span>
            <?php endif; ?>
            <?php if (!empty($app['country_name'])): ?>
                <span class="ad-chip"><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= h($app['country_name']) ?></span>
            <?php endif; ?>
            <?php if (!empty($app['start_date']) && !empty($app['end_date'])): ?>
                <span class="ad-chip"><i class="fa-regular fa-calendar" aria-hidden="true"></i> <?= h($fmtDate($app['start_date'])) ?> – <?= h($fmtDate($app['end_date'])) ?></span>
            <?php endif; ?>
        </div>
    </div>

    <div class="ad-body">

        <?php if (isset($_GET['submitted'])): ?>
            <div class="wf-panel wf-success" role="status">
                <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                <div>
                    <h4>Application submitted</h4>
                    <p>Your pre-registration was received. You will be notified here and in Notifications once a decision is made.</p>
                </div>
            </div>
        <?php endif; ?>

        <!-- WORKFLOW PROGRESS -->
        <?= wfRenderStepper($status, ['done' => (int)$docProgress['done'], 'total' => (int)$docProgress['total']]) ?>
        <?php [$bTone, $bIcon, $bHead, $bBody] = wfBanner($status); ?>
        <div class="wf-panel wf-<?= h($bTone) ?>" role="status">
            <i class="fa-solid <?= h($bIcon) ?>" aria-hidden="true"></i>
            <div>
                <h4><?= h($bHead) ?></h4>
                <p><?= h($bBody) ?></p>
                <?php if (wfDocumentsUnlocked($status)): ?>
                    <div class="wf-actions">
                        <a class="wf-btn wf-btn-gold" href="?page=documents&application=<?= (int)$app['id'] ?>">
                            <i class="fa-solid fa-file-arrow-up"></i> Go to document checklist
                        </a>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- APPLICATION INFORMATION -->
        <h3 class="ad-section-title"><i class="fa-solid fa-circle-info" aria-hidden="true"></i> Application Details</h3>

        <?php
        $decisionDate = $app['approval_date'] ?: $app['reviewed_at'];
        $decided = in_array($status, ['approved', 'rejected', 'traveling', 'completed'], true);
        $details = [
            ['fa-regular fa-user',          'Applicant Name',      trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: '—'],
            ['fa-regular fa-envelope',      'Email Address',       $user['email'] ?? '—'],
            ['fa-solid fa-building-columns','Partner Institution', $app['partner_institution'] ?? 'Not specified'],
            ['fa-solid fa-location-dot',    'Host Country',        $app['country_name'] ?? 'Not specified'],
            ['fa-regular fa-calendar',      'Program Start',       $fmtDate($app['start_date'] ?? null)],
            ['fa-regular fa-calendar-check','Program End',         $fmtDate($app['end_date'] ?? null)],
            ['fa-regular fa-paper-plane',   'Date Applied',        !empty($app['created_at']) ? $fmtDate($app['created_at']) : '—'],
        ];
        ?>
        <div class="detail-grid">
            <?php foreach ($details as [$dIcon, $dLabel, $dValue]): ?>
                <div class="detail-item">
                    <i class="<?= h($dIcon) ?>" aria-hidden="true"></i>
                    <div>
                        <label><?= h($dLabel) ?></label>
                        <strong><?= h($dValue) ?></strong>
                    </div>
                </div>
            <?php endforeach; ?>

            <div class="detail-item <?= $decided ? ($status === 'rejected' ? 'is-decided-rejected' : 'is-decided-approved') : '' ?>">
                <i class="fa-solid fa-gavel" aria-hidden="true"></i>
                <div>
                    <label>Decision</label>
                    <strong>
                        <?php if ($decided): ?>
                            <?= h($status === 'rejected' ? 'Not approved' : 'Approved') ?><?= $decisionDate ? ' · ' . h(date('M d, Y', strtotime($decisionDate))) : '' ?>
                        <?php else: ?>
                            Awaiting decision
                        <?php endif; ?>
                    </strong>
                </div>
            </div>
        </div>

        <!-- WHAT THE APPLICANT SUBMITTED -->
        <?php if ($app['semester'] || $app['school_year'] || $app['reason'] || $initialMaterials): ?>
            <h3 class="ad-section-title"><i class="fa-solid fa-file-signature" aria-hidden="true"></i> Your Pre-registration</h3>
            <div class="detail-grid">
                <div class="detail-item">
                    <i class="fa-solid fa-calendar-week" aria-hidden="true"></i>
                    <div><label>Term</label><strong><?= h($app['semester'] ?: '—') ?></strong></div>
                </div>
                <div class="detail-item">
                    <i class="fa-solid fa-graduation-cap" aria-hidden="true"></i>
                    <div><label>School Year</label><strong><?= h($app['school_year'] ?: '—') ?></strong></div>
                </div>
                <?php if ($app['reason']): ?>
                    <div class="detail-item is-wide">
                        <i class="fa-solid fa-quote-left" aria-hidden="true"></i>
                        <div>
                            <label>Statement of Purpose</label>
                            <p class="ad-purpose"><?= nl2br(h($app['reason'])) ?></p>
                        </div>
                    </div>
                <?php endif; ?>
                <?php if ($initialMaterials): ?>
                    <div class="detail-item is-wide">
                        <i class="fa-solid fa-paperclip" aria-hidden="true"></i>
                        <div style="flex:1">
                            <label>Initial Application Materials</label>
                            <ul class="ad-materials">
                                <?php foreach ($initialMaterials as $mat):
                                    $mStatus = (string)($mat['status'] ?? 'pending');
                                    $mLabel = ['approved' => 'Accepted', 'rejected' => 'Not accepted'][$mStatus] ?? 'Submitted, for review';
                                    $mTone  = in_array($mStatus, ['approved', 'rejected'], true) ? $mStatus : 'pending'; ?>
                                    <li>
                                        <a href="?page=documents&download_type=user_doc&id=<?= (int)$mat['program_requirement_id'] ?>&application=<?= (int)$app['id'] ?>" target="_blank" rel="noopener">
                                            <i class="fa-solid fa-file-arrow-down" aria-hidden="true"></i> <?= h($mat['requirement_name']) ?>
                                        </a>
                                        <span class="ad-mat-state <?= h($mTone) ?>"><?= h($mLabel) ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

    </div>
</section>


<!-- =====================================================
     PROGRAM REQUIREMENTS
===================================================== -->

<section class="requirements-section" id="application-requirements">

    <div class="requirements-header">
        <div>
            <h3><i class="fa-solid fa-clipboard-list" aria-hidden="true"></i> Program Requirements</h3>
            <p>
                <?php if (wfDocumentsUnlocked($status)): ?>
                    Your application is approved. Upload each document from the
                    <a href="?page=documents&application=<?= (int)$app['id'] ?>">document checklist</a>.
                <?php elseif ($status === 'rejected'): ?>
                    These are the program's requirements. Uploads are not available because this application was not approved.
                <?php else: ?>
                    You can download the templates and prepare these now. Uploading documents needed after approval opens once the administrator approves your application
                    (<a href="?page=documents&application=<?= (int)$app['id'] ?>">open the checklist</a>).
                <?php endif; ?>
            </p>
        </div>

        <span class="requirements-count">
            <b><?= $reqCount ?></b> <?= $reqCount === 1 ? 'Requirement' : 'Requirements' ?>
            <?php if ($reqRequired && $reqRequired < $reqCount): ?> · <?= $reqRequired ?> required<?php endif; ?>
        </span>

        <?php if ($showReqProgress): ?>
            <div class="req-progress<?= $reqUploaded >= $reqCount ? ' is-done' : '' ?>">
                <div class="bar" role="progressbar" aria-valuenow="<?= $reqPct ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Requirements uploaded"><span style="width: <?= $reqPct ?>%"></span></div>
                <?= $reqUploaded ?> of <?= $reqCount ?> uploaded
            </div>
        <?php endif; ?>
    </div>

    <?php if (empty($requirements)): ?>
        <div class="requirements-empty">
            <i class="fa-regular fa-folder-open" aria-hidden="true"></i>
            <p>No requirements have been assigned to this program yet.</p>
        </div>
    <?php else: ?>
        <div class="requirements-list">
            <?php
            $reqStateLabels = ['missing' => 'Not uploaded', 'pending' => 'Awaiting review', 'approved' => 'Verified', 'rejected' => 'Needs correction'];
            foreach ($requirements as $requirement):
                $isReq   = (int)($requirement['is_required'] ?? 0) === 1;
                $rState  = (string)($requirement['state'] ?? '');
                $hasTpl  = !empty($requirement['template_file']) && $status !== 'rejected';
                $withApp = !empty($requirement['submit_with_application']); ?>
                <div class="requirement-item <?= $isReq ? 'is-required' : '' ?>">
                    <div class="requirement-content">
                        <div class="requirement-icon"><i class="fa-regular fa-file-lines" aria-hidden="true"></i></div>
                        <div class="requirement-info">
                            <strong><?= h($requirement['requirement_name']) ?></strong>
                            <?php if (!empty($requirement['description'])): ?>
                                <p><?= h($requirement['description']) ?></p>
                            <?php endif; ?>
                            <p><?= $withApp ? 'Submitted with the application' : 'Submitted after approval' ?><?= !empty($requirement['form_name']) ? ' · Form: ' . h($requirement['form_name']) : '' ?></p>
                            <?php if ($rState === 'rejected' && trim((string)($requirement['remark'] ?? '')) !== ''): ?>
                                <p style="color:#b91c1c"><i class="fa-solid fa-comment-dots" aria-hidden="true"></i> <?= h($requirement['remark']) ?></p>
                            <?php endif; ?>
                            <?php if (!empty($requirement['uploaded_at']) && $rState !== 'missing'): ?>
                                <span class="req-when">Uploaded <?= h(date('M d, Y', strtotime((string)$requirement['uploaded_at']))) ?></span>
                            <?php endif; ?>
                            <?php if ($hasTpl): ?>
                                <div><a class="req-template" href="dashboard.php?page=documents&download_type=template&id=<?= (int)$requirement['id'] ?>&application=<?= (int)$app['id'] ?>">
                                    <i class="fa-solid fa-download" aria-hidden="true"></i> Download template</a></div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="requirement-side">
                        <?php if ($rState !== '' && $status !== 'rejected'): ?>
                            <span class="req-state <?= h($rState) ?>"><?= h($reqStateLabels[$rState] ?? ucfirst($rState)) ?></span>
                        <?php endif; ?>
                        <span class="requirement-type <?= $isReq ? 'required' : 'optional' ?>"><?= $isReq ? 'Required' : 'Optional' ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

</section>