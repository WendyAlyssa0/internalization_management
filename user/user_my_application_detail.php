<?php

if (!isset($pdo, $userId, $user) || !($pdo instanceof PDO)) {
    header('Location: user_dashboard.php?page=my_applications');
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
            a.mobility_type,
            a.reason,
            a.reviewed_at,
            a.approval_date,
            a.notes,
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


$statusLabel = ucfirst(str_replace('_', ' ', $status ?: 'submitted'));
$reqCount = count($requirements);
/* Upload progress across all listed requirements (from the checklist states) */
$reqUploaded = count(array_filter($requirements, static fn($r) => in_array((string)($r['state'] ?? ''), ['pending', 'approved'], true)));
$reqPct      = $reqCount ? (int)round($reqUploaded / $reqCount * 100) : 0;
$showReqProgress = $hasChecklist && $reqCount > 0 && $status !== 'rejected';

/* ---------- what the page says ---------- */
require_once __DIR__ . '/../config/trip_ui.php';
$place    = trim((string)($app['country_name'] ?? ''));
$program  = (string)($app['program_name'] ?? 'your program');
$docsLink = '?page=documents&application=' . $appId;
$decisionDate = $app['approval_date'] ?: $app['reviewed_at'];
$docsLeft = max(0, (int)$docProgress['total'] - (int)$docProgress['done']);
$niceDate = static fn($d) => (!empty($d) && ($t = strtotime((string)$d)) > 0) ? date('M j, Y', $t) : '';
$goodName = $place !== '' ? $place : $program;

$banner = match ($status) {
    'approved'  => ['title' => [$place !== '' ? 'You are going to' : 'You are approved for', $goodName, '!']]
                 + ($docsLeft > 0
                    ? ['text' => 'Next: upload ' . $docsLeft . ($docsLeft === 1 ? ' document.' : ' documents.'), 'button' => [$docsLink, 'Upload documents']]
                    : ['text' => 'Next: check your travel details.', 'button' => ['?page=travel_information&id=' . $appId, 'Travel details']]),
    'traveling' => ['title' => ['Your program in', $goodName, ''], 'text' => 'Have a safe stay. Send your reports from the Post-program page.', 'button' => ['?page=post_program&application=' . $appId, 'Open my reports']],
    'completed' => ['title' => ['You finished', $program, '!'], 'text' => 'Welcome back! Check that all your reports are in.', 'button' => ['?page=post_program&application=' . $appId, 'Open my reports']],
    'rejected'  => ['title' => ['Not approved for', $program, ''], 'text' => trim((string)($app['notes'] ?? '')) !== '' ? 'Reason: ' . str_replace("\n", '. ', trim((string)$app['notes'])) : 'Check your notifications for details from the office.', 'button' => ['?page=available_programs', 'See other programs']],
    default     => ['title' => ['Your application for', $program, ''], 'text' => $status === 'under_review' ? 'The office is checking it now. We will notify you.' : 'Next: wait for the office to check it. We will notify you.'],
} + ['tag' => $status === 'rejected' ? 'Not approved' : $statusLabel, 'to' => $place];

/* Steps: same states as config/application_workflow.php, with the dates */
$line = [];
foreach (wfStages($status, ['done' => (int)$docProgress['done'], 'total' => (int)$docProgress['total']]) as [$sKey, , $caption, $sState, $sIcon]) {
    [$name, $small] = match ($sKey) {
        'submit'   => ['Sent', $niceDate($app['created_at']) ?: $caption],
        'review'   => [$sState === 'done' ? 'Checked by the office' : 'Office review', $caption . '.'],
        'decision' => [$sState === 'done' ? 'Approved' : ($sState === 'error' ? 'Not approved' : 'Decision'), $sState === 'locked' ? 'You will be notified.' : ($niceDate($decisionDate) ?: $caption . '.')],
        default    => ['Documents', $sState === 'current' && (int)$docProgress['total'] === 0 ? 'No documents are needed yet.' : $caption . '.'],
    };
    $line[] = [$name, $small, ['done' => 'is-done', 'current' => 'is-now', 'error' => 'is-fail'][$sState] ?? '', $sState === 'done' ? 'fa-check' : ($sState === 'error' ? 'fa-xmark' : $sIcon)];
}
?>
<?= tripAssets() ?>

<link rel="stylesheet" href="../asset/css/user/user_my_application_detail.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/user_my_application_detail.css') ?>">

<section class="tp ad-page" id="application-details" aria-label="Application details">
    <a href="?page=my_applications" class="ad-back"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to applications</a>

    <?php if (isset($_GET['submitted'])): ?>
        <div class="u-note is-ok" role="status"><i class="fa-solid fa-circle-check" aria-hidden="true"></i><span><strong>Application sent.</strong> We will notify you when there is a decision.</span></div>
    <?php endif; ?>
    <?= tripBanner($banner) ?>

    <div class="u-two">
        <!-- Progress -->
        <section class="u-card" aria-labelledby="ad-line">
            <h3 id="ad-line">Your <em>application</em></h3>
            <ol class="u-line">
                <?php foreach ($line as [$name, $small, $cls, $icon]): ?>
                    <li class="<?= $cls ?>"<?= $cls === 'is-now' ? ' aria-current="step"' : '' ?>><b aria-hidden="true"><i class="fa-solid <?= h($icon) ?>"></i></b><strong><?= h($name) ?></strong><span class="u-s"><?= h($small) ?></span></li>
                <?php endforeach; ?>
            </ol>
        </section>

        <!-- Program -->
        <section class="u-pass" aria-label="Your program">
            <?= tripTicketTop($program, (string)($app['mobility_type'] ?? ''), $place !== '' ? $place : 'Host') ?>
            <dl class="u-facts">
                <div><dt>Starts</dt><dd><?= h($niceDate($app['start_date']) ?: 'Not set yet') ?></dd></div>
                <div><dt>Ends</dt><dd><?= h($niceDate($app['end_date']) ?: 'Not set yet') ?></dd></div>
                <div class="is-wide"><dt>Host institution</dt><dd><?= h($app['partner_institution'] ?? 'Not set yet') ?></dd></div>
            </dl>
            <div class="u-cut"></div>
            <div class="u-pass-end"><a class="u-btn is-line is-full" href="?page=program_detail&id=<?= (int)$app['program_id'] ?>">View program</a></div>
        </section>
    </div>

    <?php if ($requirements): ?>
    <!-- Requirements -->
    <section class="u-card ad-wide" id="application-requirements" aria-labelledby="ad-req">
        <div class="u-head" style="margin-bottom:4px">
            <div><h3 id="ad-req">Program <em>requirements</em></h3>
                <p class="u-s"><?= $status === 'rejected' ? 'Uploads are closed because this application was not approved.'
                    : (wfDocumentsUnlocked($status) ? 'Upload each one on the Documents page.'
                    : (array_filter($requirements, static fn($r) => !empty($r['submit_with_application'])) ? 'Send the ones for the application now. The office opens them before approving. The others open after approval.' : 'You can prepare these now. Uploading opens after approval.')) ?></p></div>
            <?php if ($status !== 'rejected'): ?><a class="u-btn is-line is-small" href="<?= h($docsLink) ?>">Open documents</a><?php endif; ?>
        </div>
        <?php if ($showReqProgress): ?>
            <div class="ad-bar" role="progressbar" aria-valuenow="<?= $reqPct ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Requirements uploaded"><span style="width:<?= $reqPct ?>%"></span></div>
            <p class="u-s"><?= $reqUploaded ?> of <?= $reqCount ?> uploaded</p>
        <?php endif; ?>
        <ul class="e-list ad-docs">
            <?php foreach ($requirements as $requirement):
                $isReq   = (int)($requirement['is_required'] ?? 0) === 1;
                $rState  = (string)($requirement['state'] ?? '');
                $hasTpl  = !empty($requirement['template_file']) && $status !== 'rejected';
                $bits    = array_filter([
                    !empty($requirement['submit_with_application']) ? 'Send with the application' : 'Send after approval',
                    !empty($requirement['form_name']) ? 'Form: ' . $requirement['form_name'] : '',
                    !empty($requirement['uploaded_at']) && $rState !== 'missing' ? 'Uploaded ' . $niceDate($requirement['uploaded_at']) : '',
                ]);
                [$rText, $rTone] = ['missing' => ['Not sent yet', ''], 'pending' => ['In review', 'is-wait'], 'approved' => ['Approved', 'is-ok'], 'rejected' => ['Please fix', 'is-bad']][$rState] ?? ['', ''];
            ?>
                <li>
                    <div>
                        <b><?= h($requirement['requirement_name']) ?><?= $isReq ? ' <i class="u-req">*</i>' : ' <em>(optional)</em>' ?></b>
                        <?php if (!empty($requirement['description'])): ?><small><?= h($requirement['description']) ?></small><?php endif; ?>
                        <small><?= h(implode('. ', $bits)) ?>.</small>
                        <?php if ($rState === 'rejected' && trim((string)($requirement['remark'] ?? '')) !== ''): ?><small class="e-why"><?= h($requirement['remark']) ?></small><?php endif; ?>
                        <?php if ($hasTpl): ?><small><a href="user_dashboard.php?page=documents&download_type=template&id=<?= (int)$requirement['id'] ?>&application=<?= $appId ?>">Download the form</a></small><?php endif; ?>
                    </div>
                    <?php if ($rText !== '' && $status !== 'rejected'): ?><span class="u-tag <?= $rTone ?>"><?= $rText ?></span><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <p class="u-s"><i class="u-req">*</i> Required</p>
    </section>
    <?php endif; ?>

    <!-- What the applicant sent -->
    <section class="u-card ad-wide" aria-labelledby="ad-sent">
        <h3 id="ad-sent">What <em>you sent</em></h3>
        <div class="ad-sent">
            <?= tripRows([
                'Applicant' => trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')),
                'Email'     => $user['email'] ?? '',
                'Term'      => trim(($app['semester'] ?? '') . ' ' . ($app['school_year'] ?? '')),
            ]) ?>
            <?php if ($app['reason']): ?>
                <div class="ad-purpose"><p class="u-s">Statement of purpose</p><?= nl2br(h($app['reason'])) ?></div>
            <?php endif; ?>
        </div>
        <?php if ($initialMaterials): ?>
            <ul class="e-list ad-docs">
                <?php foreach ($initialMaterials as $mat): $mStatus = (string)($mat['status'] ?? 'pending'); ?>
                    <li><div><b><a href="?page=documents&download_type=user_doc&id=<?= (int)$mat['program_requirement_id'] ?>&application=<?= $appId ?>" target="_blank" rel="noopener"><?= h($mat['requirement_name']) ?></a></b></div>
                        <span class="u-tag <?= ['approved' => 'is-ok', 'rejected' => 'is-bad'][$mStatus] ?? 'is-wait' ?>"><?= ['approved' => 'Accepted', 'rejected' => 'Not accepted'][$mStatus] ?? 'In review' ?></span></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</section>
<?= tripScripts() ?>
