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
        ORDER BY r.requirement_name
    ");
    $matStmt->execute([$userId, $appId]);
    $initialMaterials = $matStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {

    error_log('Application detail error: ' . $e->getMessage());

    echo '<div class="content-card">
            <p>Unable to load application details. Please try again later.</p>
          </div>';

    return;
}

/* =====================================================
   APPLICATION STATUS
===================================================== */

require_once __DIR__ . '/../config/application_workflow.php';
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
$fmtDate = static fn($d) => !empty($d) ? date('M d, Y', strtotime((string)$d)) : 'TBA';
$reqCount = count($requirements);
$reqRequired = count(array_filter($requirements, static fn($r) => (int)($r['is_required'] ?? 0) === 1));
?>

<style>
/* =====================================================
   APPLICATION DETAIL
   Colours follow the sign-in page, sidebar and dashboard:
   navy #0c1f4a to PSU blue #1d3f93, gold #f0b429.
   Scoped under .ad-page so other pages are not affected.
===================================================== */
.ad-page {
    --ad-navy: #0c1f4a; --ad-mid: #12296b; --ad-blue: #1d3f93;
    --ad-gold: #f0b429; --ad-gold-light: #f6cf6b; --ad-gold-deep: #b98512;
    --ad-tint: #f3f6fc; --ad-line: var(--border-light, #e2e8f0); --ad-muted: var(--text-muted, #475569);
    --ad-shadow: 0 1px 2px rgba(12, 31, 74, .05), 0 14px 32px -20px rgba(12, 31, 74, .28);
}
.content-card.ad-page { padding: 0; overflow: hidden; border-top: 0; }

/* ---------- Header banner ---------- */
.ad-page .ad-header {
    position: relative; overflow: hidden; padding: 26px 32px 34px; color: #fff;
    background:
        radial-gradient(520px 300px at 100% 0%, rgba(240, 180, 41, .18), transparent 60%),
        radial-gradient(480px 380px at 0% 100%, rgba(29, 63, 147, .6), transparent 70%),
        linear-gradient(160deg, var(--ad-navy) 0%, var(--ad-mid) 55%, var(--ad-blue) 120%);
}
.ad-page .ad-header::after { content: ""; position: absolute; left: 0; right: 0; bottom: 0; height: 5px; background: linear-gradient(90deg, var(--ad-gold), var(--ad-gold-deep)); }
.ad-page .back-link {
    display: inline-flex; align-items: center; gap: 8px; margin-bottom: 18px; padding: 7px 14px; border-radius: 999px;
    background: rgba(255, 255, 255, .1); border: 1px solid rgba(255, 255, 255, .2);
    color: #fff; font-size: .82rem; font-weight: 600; text-decoration: none; transition: background .2s;
}
.ad-page .back-link i { transition: transform .2s; }
.ad-page .back-link:hover { background: rgba(255, 255, 255, .2); color: #fff; }
.ad-page .back-link:hover i { transform: translateX(-3px); }
.ad-page .ad-title-row { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; flex-wrap: wrap; }
.ad-page .ad-header h2 { margin: 0; color: #fff; font-family: var(--font-heading); font-size: clamp(1.5rem, 2.6vw, 2rem); font-weight: 800; letter-spacing: -.02em; line-height: 1.2; }
.ad-page .ad-chips { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 14px; }
.ad-page .ad-chip {
    display: inline-flex; align-items: center; gap: 7px; padding: 6px 12px; border-radius: 999px;
    background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .18);
    color: rgba(255, 255, 255, .9); font-size: .82rem; font-weight: 600;
}
.ad-page .ad-chip i { color: var(--ad-gold); }

/* Status badges (sentence case, with icon) */
.ad-page .status-badge {
    display: inline-flex; align-items: center; gap: 7px; padding: 8px 16px; border-radius: 999px; border: 1px solid transparent;
    font-size: .84rem; font-weight: 700; letter-spacing: 0; text-transform: none; white-space: nowrap;
}
.ad-page .badge-pending   { background: #fffbeb; color: #92400e; border-color: #fde68a; }
.ad-page .badge-review    { background: #eef2fb; color: var(--ad-blue); border-color: #c9d6f2; }
.ad-page .badge-approved  { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
.ad-page .badge-traveling { background: #eef2fb; color: var(--ad-blue); border-color: #c9d6f2; }
.ad-page .badge-completed { background: var(--ad-gold); color: var(--ad-navy); }
.ad-page .badge-rejected  { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }

/* ---------- Body ---------- */
.ad-page .ad-body { padding: 26px 30px 30px; }
.ad-page .ad-body > .wf-panel { margin-bottom: 18px; }
.ad-page .ad-body > .wf-stepper { margin-bottom: 18px; }
.ad-page .ad-section-title {
    display: flex; align-items: center; gap: 10px; margin: 28px 0 14px;
    font-family: var(--font-heading); font-size: 1.08rem; font-weight: 800; color: var(--ad-navy);
}
.ad-page .ad-section-title i,
.requirements-section .requirements-header h3 i {
    width: 34px; height: 34px; flex: 0 0 34px; display: inline-grid; place-items: center; border-radius: 50%; font-size: .85rem;
    background: linear-gradient(135deg, var(--ad-navy), var(--ad-blue)); color: var(--ad-gold);
    box-shadow: 0 8px 18px -8px rgba(12, 31, 74, .6);
}

/* Detail tiles */
.ad-page .detail-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 12px; margin-top: 0; }
.ad-page .detail-item {
    display: flex; align-items: flex-start; gap: 12px; padding: 14px 16px; border-radius: 12px;
    background: var(--ad-tint); border: 1px solid transparent; border-left: 3px solid var(--ad-gold);
    transition: border-color .2s, background .2s;
}
.ad-page .detail-item:hover { background: #eef2fb; box-shadow: none; }
.ad-page .detail-item > i {
    width: 32px; height: 32px; flex: 0 0 32px; display: inline-grid; place-items: center; border-radius: 50%;
    background: #fff; color: var(--ad-blue); font-size: .85rem; box-shadow: inset 0 0 0 1px #dbe3f3;
}
.ad-page .detail-item > div { min-width: 0; }
.ad-page .detail-item label {
    display: block; margin-bottom: 3px; font-family: var(--font-heading);
    font-size: .68rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--ad-muted);
}
.ad-page .detail-item strong { display: block; font-size: .95rem; font-weight: 700; color: var(--ad-navy); word-break: break-word; }
.ad-page .detail-item.is-wide { grid-column: 1 / -1; }
.ad-page .detail-item .ad-purpose { margin: 4px 0 0; line-height: 1.7; color: #1e293b; font-size: .92rem; }
.ad-page .detail-item.is-decided-approved { border-left-color: #16a34a; }
.ad-page .detail-item.is-decided-rejected { border-left-color: #dc2626; }

/* Initial materials */
.ad-page .ad-materials { list-style: none; margin: 8px 0 0; padding: 0; display: flex; flex-direction: column; gap: 8px; }
.ad-page .ad-materials li {
    display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap;
    padding: 10px 12px; border-radius: 10px; background: #fff; border: 1px solid var(--ad-line);
}
.ad-page .ad-materials a { display: inline-flex; align-items: center; gap: 8px; font-weight: 700; color: var(--ad-blue); text-decoration: none; }
.ad-page .ad-materials a:hover { text-decoration: underline; }
.ad-page .ad-materials a i { color: var(--ad-gold-deep); }
.ad-page .ad-mat-state { padding: 3px 10px; border-radius: 999px; font-size: .76rem; font-weight: 700; border: 1px solid transparent; }
.ad-page .ad-mat-state.approved { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
.ad-page .ad-mat-state.rejected { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
.ad-page .ad-mat-state.pending  { background: #fffbeb; color: #92400e; border-color: #fde68a; }

/* Checklist button inside the workflow panel */
.ad-page .wf-btn-gold {
    display: inline-flex; align-items: center; gap: 8px; padding: 10px 18px; border-radius: 10px; border: 0;
    background: var(--ad-gold); color: var(--ad-navy); font-family: var(--font-heading); font-weight: 700; font-size: .88rem; text-decoration: none;
    box-shadow: 0 10px 22px -10px rgba(240, 180, 41, .8); transition: background .2s, transform .2s;
}
.ad-page .wf-btn-gold:hover { background: var(--ad-gold-light); transform: translateY(-1px); }

/* =====================================================
   PROGRAM REQUIREMENTS
===================================================== */
.requirements-section {
    --ad-navy: #0c1f4a; --ad-blue: #1d3f93; --ad-gold: #f0b429; --ad-gold-deep: #b98512;
    --ad-tint: #f3f6fc; --ad-line: var(--border-light, #e2e8f0); --ad-muted: var(--text-muted, #475569);
    margin-top: 24px; padding: 26px 28px; background: #fff;
    border: 1px solid var(--ad-line); border-top: 4px solid var(--ad-gold); border-radius: 16px;
    box-shadow: 0 1px 2px rgba(12, 31, 74, .05), 0 14px 32px -20px rgba(12, 31, 74, .28);
}
.requirements-section .requirements-header { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; margin-bottom: 20px; }
.requirements-section .requirements-header h3 { display: flex; align-items: center; gap: 10px; margin: 0 0 8px; color: var(--ad-navy); font-size: 1.1rem; font-family: var(--font-heading); font-weight: 800; }
.requirements-section .requirements-header p { margin: 0; max-width: 62ch; color: var(--ad-muted); font-size: .88rem; line-height: 1.6; }
.requirements-section .requirements-header p a { color: var(--ad-blue); font-weight: 700; }
.requirements-section .requirements-count {
    display: inline-flex; align-items: center; gap: 6px; padding: 6px 14px; border-radius: 999px; white-space: nowrap;
    background: var(--ad-navy); color: #fff; font-size: .78rem; font-weight: 700;
}
.requirements-section .requirements-count b { color: var(--ad-gold); }
.requirements-section .requirements-list { display: flex; flex-direction: column; gap: 10px; }
.requirements-section .requirement-item {
    display: flex; justify-content: space-between; align-items: center; gap: 16px; padding: 14px 18px; border-radius: 12px;
    background: var(--ad-tint); border: 1px solid transparent; border-left: 3px solid #cbd5e1;
    transition: background .2s;
}
.requirements-section .requirement-item.is-required { border-left-color: var(--ad-gold); }
.requirements-section .requirement-item:hover { background: #eef2fb; }
.requirements-section .requirement-content { display: flex; align-items: flex-start; gap: 14px; min-width: 0; }
.requirements-section .requirement-icon {
    width: 38px; height: 38px; min-width: 38px; display: grid; place-items: center; border-radius: 10px;
    background: linear-gradient(135deg, var(--ad-navy), var(--ad-blue)); color: var(--ad-gold); font-size: .95rem;
}
.requirements-section .requirement-info { min-width: 0; }
.requirements-section .requirement-info strong { display: block; margin-bottom: 3px; color: var(--ad-navy); font-size: .95rem; font-weight: 700; }
.requirements-section .requirement-info p { margin: 0; color: var(--ad-muted); font-size: .85rem; line-height: 1.5; }
.requirements-section .requirement-type { flex-shrink: 0; padding: 5px 12px; border-radius: 999px; font-size: .74rem; font-weight: 700; border: 1px solid transparent; }
.requirements-section .requirement-type.required { background: #fffbeb; color: #92400e; border-color: #fde68a; }
.requirements-section .requirement-type.optional { background: #eef2fb; color: var(--ad-blue); border-color: #c9d6f2; }
.requirements-section .requirements-empty { padding: 34px 20px; text-align: center; background: var(--ad-tint); border: 2px dashed #cbd5e1; border-radius: 12px; }
.requirements-section .requirements-empty i { display: block; margin-bottom: 10px; font-size: 1.8rem; color: #94a3b8; }
.requirements-section .requirements-empty p { margin: 0; color: var(--ad-muted); font-size: .88rem; }

/* Keyboard focus */
.ad-page a:focus-visible, .requirements-section a:focus-visible { outline: 3px solid var(--ad-gold); outline-offset: 2px; }

/* =====================================================
   RESPONSIVE
===================================================== */
@media (max-width: 600px) {
    .ad-page .ad-header { padding: 20px 20px 26px; }
    .ad-page .ad-body { padding: 18px 16px 22px; }
    .ad-page .detail-grid { grid-template-columns: 1fr; }
    .requirements-section { padding: 20px 16px; }
    .requirements-section .requirement-item { flex-direction: column; align-items: flex-start; }
    .requirements-section .requirement-type { margin-left: 52px; }
}
@media (prefers-reduced-motion: reduce) {
    .ad-page .back-link i, .ad-page .wf-btn-gold { transition: none; }
    .ad-page .back-link:hover i, .ad-page .wf-btn-gold:hover { transform: none; }
}
</style>

<?php /* Same blue as the public website and sign-in pages: #2f62c9 → #1d3f93, gold #f0b429. */ ?>
<style>
.content-card.ad-page { --ad-grad: linear-gradient(160deg, #2f62c9, #1d3f93); --ad-tint: #eef3fb; border-radius: 18px; border: 1px solid #d3ddef; }
.ad-page .ad-header {
    background:
        radial-gradient(420px 260px at 100% 0%, rgba(240, 180, 41, .26), transparent 62%),
        radial-gradient(rgba(255, 255, 255, .10) 1px, transparent 1px) 0 0 / 20px 20px,
        linear-gradient(160deg, #2f62c9 0%, #1d3f93 70%, #17306b 100%);
}
.ad-page .ad-header > * { position: relative; z-index: 1; }
.ad-page .ad-header::before { content: ""; position: absolute; right: -70px; top: -80px; width: 240px; height: 240px; border-radius: 50%; border: 2px dashed rgba(240, 180, 41, .45); animation: maSpin 40s linear infinite; pointer-events: none; }
.ad-page .ad-header::after { height: 4px; background: linear-gradient(90deg, #f0b429, #f6cf6b, #f0b429); background-size: 200% 100%; animation: maFlow 6s linear infinite; }
.ad-page .ad-chip { transition: background .2s, transform .2s; }
.ad-page .ad-chip:hover { background: rgba(255, 255, 255, .16); transform: translateY(-1px); }
.ad-page .ad-section-title i, .requirements-section .requirements-header h3 i, .requirements-section .requirement-icon { background: linear-gradient(160deg, #2f62c9, #1d3f93); }
.ad-page .detail-item { background: var(--ad-tint); transition: transform .2s, box-shadow .2s, background .2s; animation: maIn .45s ease both; }
.ad-page .detail-item:hover { transform: translateY(-2px); background: #e4ecf9; box-shadow: 0 12px 22px -16px rgba(29, 63, 147, .6); }
.ad-page .detail-item > i { color: #2f62c9; }
.ad-page .wf-btn-gold { border-radius: 999px; }
.requirements-section { --ad-tint: #eef3fb; border-top: 0; position: relative; overflow: hidden; border-radius: 18px; border-color: #d3ddef; }
.requirements-section::before { content: ""; position: absolute; left: 0; right: 0; top: 0; height: 4px; background: linear-gradient(90deg, #1d3f93, #2f62c9 55%, #f0b429); }
.requirements-section .requirements-count { background: linear-gradient(160deg, #2f62c9, #1d3f93); }
.requirements-section .requirement-item { background: var(--ad-tint); transition: transform .2s, box-shadow .2s; animation: maIn .45s ease both; }
.requirements-section .requirement-item:hover { background: #e4ecf9; transform: translateX(3px); }
.requirements-section .requirement-item.is-required { border-left-color: #f0b429; }
.requirements-section .requirement-type.optional { background: #fff; color: #1d3f93; border-color: #c4d2ec; }
.requirements-section .requirement-side { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; justify-content: flex-end; flex-shrink: 0; }
.requirements-section .req-state { padding: 5px 12px; border-radius: 999px; font-size: .74rem; font-weight: 700; border: 1px solid transparent; white-space: nowrap; }
.requirements-section .req-state.missing  { background: #fff; color: #475569; border-color: #d3ddef; }
.requirements-section .req-state.pending  { background: #fffbeb; color: #92400e; border-color: #fde68a; }
.requirements-section .req-state.approved { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
.requirements-section .req-state.rejected { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
.requirements-section .req-when { display: inline-block; margin-top: 4px; font-size: .76rem; font-weight: 600; color: #64748b; }
.requirements-section .req-template {
    display: inline-flex; align-items: center; gap: 6px; margin-top: 8px; padding: 5px 12px; border-radius: 999px; text-decoration: none;
    background: #fff; color: #1d3f93; border: 1px solid #c4d2ec; font-size: .78rem; font-weight: 700; transition: background .2s, color .2s;
}
.requirements-section .req-template i { color: #b98512; }
.requirements-section .req-template:hover { background: #1d3f93; color: #fff; }
.requirements-section .req-template:hover i { color: #f6cf6b; }

    @keyframes maSpin  { to { transform: rotate(360deg); } }
    @keyframes maFlow  { to { background-position: -200% 0; } }
    @keyframes maFloat { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-4px); } }
    @keyframes maIn    { from { opacity: 0; translate: 0 10px; } to { opacity: 1; translate: 0 0; } }

@media (max-width: 600px) { .requirements-section .requirement-side { justify-content: flex-start; margin-left: 52px; } }
@media (prefers-reduced-motion: reduce) {
    .ad-page .ad-header::before, .ad-page .ad-header::after, .ad-page .detail-item, .requirements-section .requirement-item { animation: none; }
    .ad-page .detail-item:hover, .requirements-section .requirement-item:hover, .ad-page .ad-chip:hover { transform: none; }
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
            ['fa-regular fa-paper-plane',   'Date Applied',        !empty($app['created_at']) ? date('M d, Y', strtotime($app['created_at'])) : '—'],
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