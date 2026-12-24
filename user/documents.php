<?php
/**
 * user/documents.php: Requirements and document uploads (?page=documents)
 *
 *  - Checklist for the SELECTED application: its program's requirements for the
 *    applicant's participant type (student / faculty / non-teaching).
 *  - Download the administrator's template, complete/sign it, upload the completed copy.
 *  - Every file is saved against that one application. PDF only, up to 5 MB.
 *  - Each document shows its status (not uploaded / awaiting review / verified / rejected)
 *    and missing requirements are listed at the top.
 *  - Passport: available (details + PDF copy) or still pending (expected release date).
 */

/* ---------- Safety fallbacks (only used if your project doesn't define them) ---------- */
if (!function_exists('h')) {
    function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('checkCsrf')) {
    function checkCsrf(): bool {
        $token = $_POST['csrf_token'] ?? '';
        $sess  = $_SESSION['csrf_token'] ?? '';
        return is_string($token) && $sess !== '' && hash_equals($sess, $token);
    }
}

require_once __DIR__ . '/../config/application_documents.php';
/* The stepper / banner / approval helpers live in these files. Other pages load them themselves;
   this page did not, so it could stop with "Call to undefined function wfRenderStepper()". */
foreach (['application_workflow.php', 'journey.php'] as $wfFile) {
    if (is_file(__DIR__ . '/../config/' . $wfFile)) require_once __DIR__ . '/../config/' . $wfFile;
}

$user_id = (int)($userId ?? ($_SESSION['user_id'] ?? 0));
$page    = $page ?? 'documents';
$message = '';
$msgType = '';

$csrfToken = $_SESSION['csrf_token'] ?? '';

/* Participant type decides which requirements apply */
$typeKey   = applicantTypeKey($user ?? []);
$typeLabel = ['student' => 'Student', 'faculty' => 'Faculty', 'non-teaching' => 'Non-teaching Staff'][$typeKey] ?? 'Student';
$typeSql   = appDocTypeSql('pr', $typeKey);

/* ---------- Load ALL of the applicant's applications; one is "selected" ---------- */
$stmt = $pdo->prepare("
    SELECT a.id, a.program_id, a.status, a.documents_status, a.created_at,
           p.program_name, p.start_date, p.end_date,
           (SELECT COUNT(*) FROM program_requirements pr
             WHERE pr.program_id = a.program_id AND pr.is_required = 1 AND $typeSql) AS req_total,
           (SELECT COUNT(DISTINCT ud.requirement_id) FROM user_documents ud
             INNER JOIN program_requirements pr ON pr.id = ud.requirement_id
             WHERE ud.user_id = a.applicant_id AND pr.program_id = a.program_id AND pr.is_required = 1 AND $typeSql
               AND (ud.application_id = a.id OR ud.application_id IS NULL)
               AND COALESCE(ud.status, 'pending') <> 'rejected') AS req_done
    FROM applications a
    LEFT JOIN programs p ON p.id = a.program_id
    WHERE a.applicant_id = ? AND a.program_id IS NOT NULL
    ORDER BY (LOWER(TRIM(a.status)) = 'approved') DESC, a.created_at DESC
");
$stmt->execute([$user_id]);
$myApps = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* Selected application: ?application=ID (or POST application_id). Must belong to this user. */
$requestedAppId = (int)($_POST['application_id'] ?? $_GET['application'] ?? 0);
$selectedApp = null;
foreach ($myApps as $candidate) {
    if ((int)$candidate['id'] === $requestedAppId) { $selectedApp = $candidate; break; }
}
$selectedApp ??= $myApps[0] ?? null;

$selectedAppId     = (int)($selectedApp['id'] ?? 0);
$userProgramId     = (int)($selectedApp['program_id'] ?? 0);
$applicationStatus = wfNormalize($selectedApp['status'] ?? '');
$isRejectedApp     = $applicationStatus === 'rejected';

$passportReady = passportTableReady($pdo);

/* ---------- Handle a requirement upload ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // File larger than post_max_size: PHP drops $_POST and $_FILES entirely
    if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $message = 'The file is larger than the server upload limit (5 MB).';
        $msgType = 'error';

    } elseif (isset($_POST['requirement_id'])) {

        $req_id = (int)$_POST['requirement_id'];
        $file   = $_FILES['document'] ?? ['error' => UPLOAD_ERR_NO_FILE, 'tmp_name' => '', 'size' => 0];

        /* The requirement must belong to THIS application's program and participant type */
        $reqRow = null;
        if ($selectedApp && $requestedAppId === $selectedAppId) {
            foreach (applicationChecklist($pdo, $user_id, $selectedAppId, $userProgramId, $typeKey) as $r) {
                if ((int)$r['id'] === $req_id) { $reqRow = $r; break; }
            }
        }

        if (!checkCsrf()) {
            $message = 'Your session expired. Please refresh and try again.';
            $msgType = 'error';
        } elseif (!$selectedApp || $requestedAppId !== $selectedAppId) {
            $message = 'Please choose which application this document belongs to.';
            $msgType = 'error';
        } elseif (!$reqRow) {
            $message = 'That requirement is not part of this application\'s checklist.';
            $msgType = 'error';
        } elseif (!checklistCanUpload($reqRow, $applicationStatus)) {
            $message = $reqRow['state'] === 'approved'
                ? 'This document is already verified and can no longer be replaced.'
                : 'This document can be uploaded only after your application is approved.';
            $msgType = 'error';
        } elseif ($err = appDocPdfError((int)$file['error'], (string)$file['tmp_name'], (int)$file['size'])) {
            $message = $reqRow['requirement_name'] . ': ' . $err;
            $msgType = 'error';
        } else {
            $relativePath = null;
            try {
                $udHasRemark = (bool)$pdo->query("SHOW COLUMNS FROM user_documents LIKE 'remark'")->fetchColumn();
                $relativePath = appDocStorePdf((string)$file['tmp_name']);

                if (!empty($reqRow['doc_id'])) {
                    // A replaced file goes back to "pending" for the admin to re-check
                    $pdo->prepare("UPDATE user_documents SET file_path = ?, application_id = ?, status = 'pending', uploaded_at = NOW()" . ($udHasRemark ? ', remark = NULL' : '') . " WHERE id = ? AND user_id = ?")
                        ->execute([$relativePath, $selectedAppId, (int)$reqRow['doc_id'], $user_id]);
                } else {
                    /* Negative checklist id = travel requirement (config/application_documents.php) */
                    if (appDocUdSourceReady($pdo)) {
                        $pdo->prepare("INSERT INTO user_documents (user_id, application_id, requirement_id, requirement_source, file_path, status, uploaded_at) VALUES (?, ?, ?, ?, ?, 'pending', NOW())")
                            ->execute([$user_id, $selectedAppId, abs($req_id), $req_id < 0 ? 'travel' : 'program', $relativePath]);
                    } else {
                        $pdo->prepare("INSERT INTO user_documents (user_id, application_id, requirement_id, file_path, status, uploaded_at) VALUES (?, ?, ?, ?, 'pending', NOW())")
                            ->execute([$user_id, $selectedAppId, $req_id, $relativePath]);
                    }
                }
                appDocDeleteFile($reqRow['uploaded_file'] ?? null);
                refreshApplicationDocumentsStatus($pdo, $selectedAppId, $user_id, $userProgramId, $typeKey);

                $message = $reqRow['requirement_name'] . ' uploaded. It is now awaiting review.';
                $msgType = 'success';
            } catch (Throwable $e) {
                if ($relativePath) appDocDeleteFile($relativePath);
                error_log('user_documents upload error: ' . $e->getMessage());
                $message = 'The document could not be saved. Please try again.';
                $msgType = 'error';
            }
        }

    /* ---------- Handle passport information ---------- */
    } elseif (isset($_POST['passport_save'])) {

        $existing = passportLoad($pdo, $user_id);
        $str  = static fn(string $k): string => is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '';
        $date = static function (string $v): ?string {
            if ($v === '') return null;
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
            return $d && $d->format('Y-m-d') === $v ? $v : 'invalid';
        };

        $availability = $str('availability') === 'available' ? 'available' : ($str('availability') === 'pending' ? 'pending' : '');
        $number   = strtoupper(preg_replace('/\s+/', '', $str('passport_number')));
        $country  = $str('issuing_country');
        $issue    = $date($str('issue_date'));
        $expiry   = $date($str('expiry_date'));
        $expected = $date($str('expected_release_date'));
        $pFile    = $_FILES['passport_file'] ?? ['error' => UPLOAD_ERR_NO_FILE, 'tmp_name' => '', 'size' => 0];
        $hasNewFile = (int)$pFile['error'] !== UPLOAD_ERR_NO_FILE;
        $today    = date('Y-m-d');
        $errors   = [];

        if (!checkCsrf())             $errors[] = 'Your session expired. Please refresh and try again.';
        elseif (!$passportReady)      $errors[] = 'Passport submission is not set up yet. Please contact the office.';
        elseif ($availability === '') $errors[] = 'Tell us whether your passport is available or still pending.';
        elseif ($availability === 'available') {
            if (!preg_match('/^[A-Z0-9]{6,20}$/', $number)) $errors[] = 'Enter your passport number (6 to 20 letters and digits).';
            if (mb_strlen($country) < 2 || mb_strlen($country) > 100) $errors[] = 'Enter the issuing country.';
            if ($issue === 'invalid' || ($issue !== null && $issue > $today)) $errors[] = 'Enter a valid issue date (not in the future).';
            if ($expiry === null || $expiry === 'invalid') $errors[] = 'Enter the passport expiry date.';
            elseif ($expiry <= $today) $errors[] = 'Your passport has expired. Choose "Still pending" while you renew it.';
            elseif ($issue !== null && $issue !== 'invalid' && $issue >= $expiry) $errors[] = 'The issue date must be before the expiry date.';

            $needsFile = empty($existing['file_path']) || strtolower((string)($existing['status'] ?? '')) === 'rejected';
            if ($hasNewFile) {
                if ($e = appDocPdfError((int)$pFile['error'], (string)$pFile['tmp_name'], (int)$pFile['size'])) $errors[] = 'Passport copy: ' . $e;
            } elseif ($needsFile) {
                $errors[] = 'Upload a PDF copy of your passport (the page with your photo and details).';
            }
        } else {
            if ($expected === 'invalid' || ($expected !== null && $expected < $today)) $errors[] = 'Enter a valid expected release date (today or later), or leave it blank.';
        }

        if ($errors) {
            $message = implode(' ', $errors);
            $msgType = 'error';
        } else {
            $newPath = null;
            try {
                if ($availability === 'available') {
                    if ($hasNewFile) $newPath = appDocStorePdf((string)$pFile['tmp_name']);
                    $filePath = $newPath ?? $existing['file_path'];
                    $changed  = $newPath !== null || !$existing
                        || ($existing['availability'] ?? '') !== 'available'
                        || (string)$existing['passport_number'] !== $number
                        || (string)$existing['issuing_country'] !== $country
                        || (string)$existing['issue_date'] !== (string)$issue
                        || (string)$existing['expiry_date'] !== (string)$expiry;
                    $status = $changed ? 'pending' : (string)$existing['status'];
                    $values = [$selectedAppId ?: null, 'available', $number, $country, $issue, $expiry, null, $filePath, $status];
                } else {
                    $filePath = null;
                    $values = [$selectedAppId ?: null, 'pending', null, null, null, null, $expected, null, 'pending'];
                }

                $pdo->prepare("
                    INSERT INTO applicant_passports
                        (user_id, application_id, availability, passport_number, issuing_country,
                         issue_date, expiry_date, expected_release_date, file_path, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE
                        application_id = VALUES(application_id), availability = VALUES(availability),
                        passport_number = VALUES(passport_number), issuing_country = VALUES(issuing_country),
                        issue_date = VALUES(issue_date), expiry_date = VALUES(expiry_date),
                        expected_release_date = VALUES(expected_release_date),
                        file_path = VALUES(file_path), status = VALUES(status)
                ")->execute(array_merge([$user_id], $values));

                if (!empty($existing['file_path']) && $existing['file_path'] !== $filePath) {
                    appDocDeleteFile($existing['file_path']);
                }
                $message = $availability === 'available'
                    ? 'Passport details saved. Your passport copy is awaiting review.'
                    : 'Saved. Your passport is marked as pending. Update it here once it is released.';
                if ($availability === 'available' && isset($status) && $status === 'approved') $message = 'Passport details saved.';
                $msgType = 'success';
            } catch (Throwable $e) {
                if ($newPath) appDocDeleteFile($newPath);
                error_log('applicant_passports save error: ' . $e->getMessage());
                $message = 'Your passport information could not be saved. Please try again.';
                $msgType = 'error';
            }
        }
    }
}

/* ---------- Checklist for the selected application ---------- */
$requirements = [];
$checklistError = false;
if ($selectedApp && !$isRejectedApp) {
    try {
        $requirements = applicationChecklist($pdo, $user_id, $selectedAppId, $userProgramId, $typeKey);
    } catch (Throwable $e) {
        error_log('documents: checklist: ' . $e->getMessage());
        $checklistError = true;
    }
}
$programHasRequirements = count($requirements) > 0;

$summary         = checklistSummary($requirements);
$totalReqs       = $summary['total'];
$uploadedReqs    = $summary['done'];
$progressPercent = $totalReqs > 0 ? (int)round(($uploadedReqs / $totalReqs) * 100) : 0;
$docsUnlocked    = wfPassedApproval($applicationStatus);

/* Passport */
try {
    $passport = $passportReady ? passportLoad($pdo, $user_id) : null;
} catch (Throwable $e) {
    error_log('documents: passport: ' . $e->getMessage());
    $passport = null;
}
[$passportKey, $passportLabel] = passportState($passport);
$passportExpSoon = $passport && ($passport['availability'] ?? '') === 'available' && !empty($passport['expiry_date'])
    && strtotime((string)$passport['expiry_date']) < strtotime('+' . site_number('portal_passport_months') . ' months', strtotime((string)($selectedApp['end_date'] ?? 'now')));
$passportMasked = '';
if (!empty($passport['passport_number'])) {
    $pn = (string)$passport['passport_number'];
    $passportMasked = str_repeat('•', max(0, mb_strlen($pn) - 4)) . mb_substr($pn, -4);
}
/* After a failed passport save, keep what the applicant typed */
$pf = static function (string $k, $fallback = '') {
    return isset($_POST['passport_save']) && is_string($_POST[$k] ?? null) ? $_POST[$k] : (string)($fallback ?? '');
};
$pfAvailability = $pf('availability', $passport['availability'] ?? '');

/* Forms & Templates view (?page=forms_requirements) */
$isFormsView = $page === 'forms_requirements';

/* The program's forms: checklist items with a template (own file or a linked library form) */
$programForms = array_values(array_filter($requirements, static fn($r) => !empty($r['template_file'])));
$formsSummary = ['total' => count($programForms), 'approved' => 0, 'submitted' => 0, 'attention' => 0, 'missing' => 0];
foreach ($programForms as $pfRow) {
    $formsSummary[checklistStatus($pfRow, $applicationStatus)[0]]++;
}

/* Other forms from the office: active library forms not already linked to this program's checklist */
$linkedFormIds = array_filter(array_map(static fn($r) => (int)($r['form_id'] ?? 0), $requirements));
/* Guarded: a forms table without form_type / form_schema used to stop the WHOLE page
   (checklist included) with a SQLSTATE error. Now only the "other forms" list is left empty. */
$availableForms = [];
try {
    $formsStmt = $pdo->query("
        SELECT *
        FROM forms
        WHERE status = 'active'
          AND ((form_type = 'downloadable' AND file_path LIKE 'uploads/forms/%')
           OR (form_type = 'online' AND form_schema IS NOT NULL))
        ORDER BY form_name
    ");
    $availableForms = array_values(array_filter(
        $formsStmt->fetchAll(PDO::FETCH_ASSOC),
        static fn($f) => !in_array((int)$f['id'], $linkedFormIds, true) && empty($f['post_program_item']) // post-program templates live on the Post-program page
    ));
} catch (PDOException $e) {
    error_log('documents: forms library: ' . $e->getMessage());
    try {   // older forms table: downloadable files only
        $formsStmt = $pdo->query("SELECT * FROM forms WHERE status = 'active' AND file_path LIKE 'uploads/forms/%' ORDER BY form_name");
        $availableForms = array_values(array_filter($formsStmt->fetchAll(PDO::FETCH_ASSOC),
            static fn($f) => !in_array((int)$f['id'], $linkedFormIds, true) && empty($f['post_program_item'])));
    } catch (PDOException $e2) {
        error_log('documents: forms library (fallback): ' . $e2->getMessage());
    }
}

/* Handle online form submissions */
$onlineFormId = (int)($_GET['fill_form'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (int)($_POST['online_form_id'] ?? 0) > 0) {
    if (!checkCsrf()) {
        $message = 'Your session expired. Please refresh and try again.';
        $msgType = 'error';
    } else {
        $onlineFormId = (int)$_POST['online_form_id'];
        try {
            $formStmt = $pdo->prepare("SELECT id, form_name, form_schema FROM forms WHERE id = ? AND form_type = 'online' AND status = 'active'");
            $formStmt->execute([$onlineFormId]);
            $onlineForm = $formStmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('documents: online form: ' . $e->getMessage());
            $onlineForm = false;
        }

        if (!$onlineForm) {
            $message = 'The requested online form is unavailable.';
            $msgType = 'error';
        } else {
            $schema = json_decode((string)$onlineForm['form_schema'], true);
            $schema = is_array($schema) ? $schema : [];
            $answers = [];
            $validationError = null;

            foreach ($schema as $field) {
                $name = trim((string)($field['name'] ?? ''));
                if ($name === '') continue;
                $value = trim((string)($_POST['form_' . $name] ?? ''));
                if (!empty($field['required']) && $value === '') {
                    $validationError = 'Please complete: ' . ($field['label'] ?: $name);
                    break;
                }
                $answers[$name] = $value;
            }

            if ($validationError) {
                $message = $validationError;
                $msgType = 'error';
            } else {
                try {
                    $existingSubmission = $pdo->prepare("SELECT id FROM form_submissions WHERE form_id = ? AND user_id = ? LIMIT 1");
                    $existingSubmission->execute([$onlineFormId, $user_id]);
                    $submissionId = $existingSubmission->fetchColumn();

                    if ($submissionId !== false) {
                        $saveSubmission = $pdo->prepare("UPDATE form_submissions SET answers = ?, status = 'submitted', created_at = NOW() WHERE id = ?");
                        $saveSubmission->execute([json_encode($answers, JSON_UNESCAPED_UNICODE), (int)$submissionId]);
                    } else {
                        $saveSubmission = $pdo->prepare("INSERT INTO form_submissions (form_id, user_id, answers, status, created_at) VALUES (?, ?, ?, 'submitted', NOW())");
                        $saveSubmission->execute([$onlineFormId, $user_id, json_encode($answers, JSON_UNESCAPED_UNICODE)]);
                    }
                    $message = 'Online form submitted successfully.';
                    $msgType = 'success';
                } catch (PDOException $e) {
                    error_log('Online form submission error: ' . $e->getMessage());
                    $message = 'The online form could not be submitted.';
                    $msgType = 'error';
                }
            }
        }
    }
}

/* The applicant's online-form submissions: form id => status (after any submission above) */
$formSubmissionStatus = [];
try {   // the form_submissions table may not exist yet
    $subStmt = $pdo->prepare("SELECT form_id, status FROM form_submissions WHERE user_id = ?");
    $subStmt->execute([$user_id]);
    foreach ($subStmt->fetchAll(PDO::FETCH_ASSOC) as $sub) {
        $formSubmissionStatus[(int)$sub['form_id']] = (string)$sub['status'];
    }
} catch (PDOException $e) {
    error_log('documents: form submissions: ' . $e->getMessage());
}

/* One checklist row (used for both groups) */
$renderReq = static function (array $req) use ($page, $selectedAppId, $csrfToken, $applicationStatus): void {
    $state     = $req['state'];
    $isUploaded = $state !== 'missing';
    $itemDone  = in_array($state, ['pending', 'approved'], true);
    $canUp     = checklistCanUpload($req, $applicationStatus);
    $withApp   = !empty($req['submit_with_application']);
    /* Sir Kim: templates are visible as soon as the applicant has applied, so they can
       prepare the forms early. Uploading after-approval documents still waits for approval. */
    $templateOpen = $applicationStatus !== 'rejected';
    ?>
    <li class="<?= $state === 'rejected' ? 'is-fix' : ($state === 'approved' ? 'is-ok' : ($state === 'missing' && $canUp ? 'is-now' : '')) ?>" id="req-<?= (int)$req['id'] ?>">
        <span class="e-ico" aria-hidden="true"><i class="fa-solid <?= match (true) { $state === 'approved' => 'fa-check', $state === 'rejected' => 'fa-rotate-right', $itemDone => 'fa-hourglass-half', $canUp => 'fa-arrow-up-from-bracket', default => 'fa-lock' } ?>"></i></span>
        <div>
            <b><?= h($req['requirement_name']) ?><?php if (empty($req['is_required'])): ?> <em>optional</em><?php endif; ?></b>
            <?php if ($state === 'rejected'): ?>
                <small class="e-why" role="note">The office says: <?= h(trim((string)($req['remark'] ?? '')) !== '' ? $req['remark'] : 'incomplete, please upload a corrected copy.') ?></small>
            <?php elseif ($state === 'approved'): ?>
                <small>Approved<?= !empty($req['uploaded_at']) ? '. Sent ' . h(date('M j, Y', strtotime((string)$req['uploaded_at']))) : '' ?></small>
            <?php elseif ($itemDone): ?>
                <small>Sent <?= !empty($req['uploaded_at']) ? h(date('M j, Y', strtotime((string)$req['uploaded_at']))) : '' ?>. The office is checking it.</small>
            <?php elseif (!$canUp): ?>
                <small><?= !$withApp && !wfPassedApproval($applicationStatus) ? 'You can upload this after your application is approved.' : 'Uploads are closed.' ?></small>
            <?php else: ?>
                <small><?= !empty($req['template_file']) ? 'Download the template, sign it, then upload it as a PDF.' : 'Upload your own document as a PDF.' ?></small>
            <?php endif; ?>
            <?php if (!$itemDone && trim((string)($req['description'] ?? '')) !== ''): ?><small><?= h($req['description']) ?></small><?php endif; ?>
            <?php if (!$itemDone && ($req['source'] ?? '') === 'travel'): ?><small>Travel requirement. Send it before you leave.</small><?php endif; ?>
        </div>
        <div class="e-acts">
            <?php if (!empty($req['template_file']) && $templateOpen && !$itemDone): ?>
                <a class="e-link" href="dashboard.php?page=<?= h($page) ?>&download_type=template&id=<?= (int)$req['id'] ?>&application=<?= $selectedAppId ?>"><i class="fa-solid fa-download" aria-hidden="true"></i> Template</a>
            <?php endif; ?>
            <?php if ($isUploaded): ?>
                <a class="<?= $state === 'rejected' ? 'e-link' : 'e-btn is-line' ?>" href="dashboard.php?page=<?= h($page) ?>&download_type=user_doc&req=<?= (int)$req['id'] ?>&application=<?= $selectedAppId ?>" target="_blank" rel="noopener">View file</a>
            <?php endif; ?>
            <?php if ($canUp): ?>
                <form method="POST" action="?page=<?= h($page) ?>&application=<?= $selectedAppId ?>#req-<?= (int)$req['id'] ?>" enctype="multipart/form-data" class="upload-form">
                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="application_id" value="<?= $selectedAppId ?>">
                    <input type="hidden" name="requirement_id" value="<?= (int)$req['id'] ?>">
                    <label class="e-btn e-file <?= $itemDone ? 'is-line' : '' ?>">
                        <span class="upload-label"><?= $state === 'rejected' ? 'Upload again' : ($isUploaded ? 'Replace' : 'Upload') ?></span>
                        <input type="file" name="document" accept="application/pdf,.pdf" onchange="submitUpload(this)" aria-label="<?= h(($isUploaded ? 'Replace ' : 'Upload ') . $req['requirement_name']) ?> (PDF)" required>
                    </label>
                </form>
            <?php endif; ?>
        </div>
    </li>
    <?php
};
?>
<?php /* Shared workflow parts first, then everything for this page */ ?>
<link rel="stylesheet" href="../asset/css/workflow_ui.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/workflow_ui.css') ?>">
<link rel="stylesheet" href="../asset/css/user/documents.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/documents.css') ?>">

<div class="content-card docs-page">
    <?php if ($isFormsView): ?>
    <div class="docs-header">
        <div>
                <h2>Forms &amp; Templates</h2>
                <p>Forms and templates required for your program. Download, complete and sign them, then upload the signed PDF copy.</p>
        </div>
        <?php if ($isFormsView && $formsSummary['total'] > 0): ?>
            <div class="docs-header-stat"><strong><?= (int)$formsSummary['approved'] ?><small> / <?= (int)$formsSummary['total'] ?></small></strong><span>Forms verified</span></div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="docs-body">

    <?php if ($message): ?>
        <div class="program-alert <?= h($msgType) ?>" role="<?= $msgType === 'success' ? 'status' : 'alert' ?>">
            <i class="fa-solid <?= $msgType === 'success' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"></i>
            <?= h($message) ?>
        </div>
    <?php endif; ?>

    <?php if ($isFormsView): ?>
        <?php if (is_file(__DIR__ . '/forms_templates_view.php')): ?>
            <?php require __DIR__ . '/forms_templates_view.php'; ?>
        <?php else: ?>
            <div class="empty-state"><div class="empty-icon"><i class="fa-solid fa-file-signature"></i></div>
                <h4>Forms &amp; Templates is not available</h4>
                <p>Your program's templates are listed on the <a href="?page=documents">Requirements &amp; Documents</a> page.</p></div>
        <?php endif; ?>
    <?php else: ?>


    <?php if (!$selectedApp): ?>
        <!-- No application yet -->
        <div class="empty-state">
            <div class="empty-icon"><i class="fa-solid fa-folder-open"></i></div>
            <h4>No application on file</h4>
            <p>
                Apply to a program first. Its document checklist will appear here, and each file you upload is saved against that application.
            </p>
            <a href="?page=available_programs" class="docs-btn-gold">
                <i class="fa-solid fa-globe" aria-hidden="true"></i> Browse Programs
            </a>
        </div>
    <?php else: ?>

        <?php if (count($myApps) > 1): ?>
            <nav class="wf-apps" aria-label="Choose application">
                <?php foreach ($myApps as $ma): ?>
                    <a class="wf-app-tab <?= (int)$ma['id'] === $selectedAppId ? 'is-active' : '' ?>"
                       href="?page=<?= h($page) ?>&application=<?= (int)$ma['id'] ?>"
                       <?= (int)$ma['id'] === $selectedAppId ? 'aria-current="true"' : '' ?>>
                        <strong><?= h($ma['program_name'] ?? 'Program') ?></strong>
                        <small>
                            <?= h(wfStatusLabel($ma['status'])) ?>
                            <?php if (wfNormalize($ma['status']) !== 'rejected' && (int)$ma['req_total'] > 0): ?> · <?= (int)$ma['req_done'] ?>/<?= (int)$ma['req_total'] ?> required<?php endif; ?>
                        </small>
                    </a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>

        <?php
        /* Three groups: to fix or upload, waiting for approval, already sent */
        $docTodo = $docLocked = $docSent = [];
        foreach ($requirements as $r) {
            if (in_array($r['state'], ['pending', 'approved'], true)) $docSent[] = $r;
            elseif (checklistCanUpload($r, $applicationStatus))       $docTodo[] = $r;
            else                                                      $docLocked[] = $r;
        }
        usort($docTodo, static fn($x, $y) => [$y['state'] === 'rejected', !empty($y['is_required'])] <=> [$x['state'] === 'rejected', !empty($x['is_required'])]);
        $heroPlace = trim((string)($selectedApp['program_name'] ?? 'Your program'));
        $heroHead = match (true) {
            $isRejectedApp            => 'This application was not approved',
            $totalReqs === 0          => 'No documents needed yet',
            $summary['approved'] >= $totalReqs => 'All documents are approved',
            !$docsUnlocked && !$docTodo => 'You can upload after approval',
            default                   => $uploadedReqs . ' of ' . $totalReqs . ' documents sent',
        };
        ?>
        <section class="dc-hero" id="required-documents" aria-label="Document progress">
            <?php if ($totalReqs > 0 && !$isRejectedApp): ?>
            <div class="dc-ring" role="progressbar" aria-label="Required documents sent" aria-valuemin="0" aria-valuemax="<?= $totalReqs ?>" aria-valuenow="<?= $uploadedReqs ?>">
                <svg viewBox="0 0 100 100" aria-hidden="true"><circle cx="50" cy="50" r="42"/><?php if ($uploadedReqs): ?><circle class="on" cx="50" cy="50" r="42" pathLength="100" stroke-dasharray="<?= $progressPercent ?> 100"/><?php endif; ?></svg>
                <b><?= $uploadedReqs ?> of <?= $totalReqs ?></b>
            </div>
            <?php endif; ?>
            <div>
                <h2><?= h($heroHead) ?></h2>
                <p><?= h($heroPlace) ?>, for <?= h(strtolower($typeLabel)) ?> applicants. <?= !$isRejectedApp && $totalReqs > 0 && !$docsUnlocked ? 'You can prepare the templates now.' : ($docTodo ? 'PDF files only, up to 5 MB each.' : '') ?></p>
            </div>
            <a class="e-btn is-dark" href="?page=my_application_detail&id=<?= $selectedAppId ?>">View application</a>
        </section>

        <?php if ($isRejectedApp): ?>
            <div class="empty-state">
                <div class="empty-icon"><i class="fa-solid fa-ban"></i></div>
                <h4>No documents needed</h4>
                <p>There is nothing to upload for this application. You can apply to another program.</p>
                <a class="e-btn" href="?page=available_programs">See programs</a>
            </div>
        <?php else: ?>

            <?php if ($checklistError): ?>
                <div class="docs-notice" role="alert"><i class="fa-solid fa-triangle-exclamation"></i>
                    <span>Your checklist could not be loaded right now. Please refresh the page. If this keeps happening, contact the Internationalization Office.</span></div>
            <?php endif; ?>

            <?php if (!$programHasRequirements && !$checklistError): ?>
                <section class="e-card"><p class="e-none"><?= h($selectedApp['program_name'] ?? 'This program') ?> has no documents set for <?= h(strtolower($typeLabel)) ?> applicants yet. Please check back later or contact the office.</p></section>
            <?php endif; ?>
            <?php foreach ([
                ['Fix or upload these', $docTodo, 'left'],
                [$docsUnlocked ? 'Not sent, uploads are closed' : 'After your application is approved', $docLocked, count($docLocked) === 1 ? 'file' : 'files'],
                ['Already sent', $docSent, count($docSent) === 1 ? 'file' : 'files'],
            ] as [$gHead, $gItems, $gUnit]): if (!$gItems) continue; ?>
                <section class="e-card dc-group">
                    <div class="e-head"><h3><?= h($gHead) ?></h3><span><?= count($gItems) ?> <?= $gUnit ?></span></div>
                    <ul class="e-list"><?php foreach ($gItems as $req) $renderReq($req); ?></ul>
                </section>
            <?php endforeach; ?>
            <?php if ($programForms): ?>
                <p class="dc-forms"><a href="?page=forms_requirements&application=<?= $selectedAppId ?>">See all forms and templates for this program</a></p>
            <?php endif; ?>

            <!-- Passport -->
            <section class="doc-group" id="passport">
                <div class="passport-card">
                    <div class="passport-head">
                        <h3>Passport</h3>
                        <span class="wf-chip <?= h($passportKey) ?>"><i class="fa-solid <?= match ($passportKey) { 'approved' => 'fa-circle-check', 'rejected' => 'fa-circle-xmark', 'review', 'pending' => 'fa-clock', default => 'fa-circle' } ?>"></i> <?= h($passportLabel) ?></span>
                    </div>

                    <?php if (!$passportReady): ?>
                        <p class="passport-note">Passport submission is not available yet. Please ask the administrator to run <code>database/migrations/migration_add_applicant_passports.sql</code>.</p>
                    <?php else: ?>

                        <?php if ($passport && $passport['availability'] === 'available'): ?>
                            <dl class="passport-facts">
                                <div><dt>Passport no.</dt><dd><?= h($passportMasked ?: '—') ?></dd></div>
                                <div><dt>Issuing country</dt><dd><?= h($passport['issuing_country'] ?: '—') ?></dd></div>
                                <div><dt>Issued</dt><dd><?= !empty($passport['issue_date']) && strtotime((string)$passport['issue_date']) ? h(date('M d, Y', strtotime((string)$passport['issue_date']))) : '—' ?></dd></div>
                                <div><dt>Expires</dt><dd><?= !empty($passport['expiry_date']) ? h(date('M d, Y', strtotime((string)$passport['expiry_date']))) : '—' ?></dd></div>
                            </dl>
                            <?php if ($passportExpSoon): ?>
                                <div class="pp-warn"><i class="fa-solid fa-triangle-exclamation"></i> Your passport expires within <?= (int)site_number('portal_passport_months') ?> months of the program end date. Many host countries require at least <?= (int)site_number('portal_passport_months') ?> months of validity, so consider renewing it.</div>
                            <?php endif; ?>
                            <?php if (!empty($passport['file_path'])): ?>
                                <a class="view-file" style="margin:0 0 14px;" href="dashboard.php?page=<?= h($page) ?>&download_type=passport" target="_blank" rel="noopener"><i class="fa-solid fa-eye"></i> View passport copy</a>
                            <?php endif; ?>
                        <?php elseif ($passport): ?>
                            <p class="passport-note">
                                You told us your passport is still being processed<?= !empty($passport['expected_release_date']) ? ', expected on <strong>' . h(date('M d, Y', strtotime((string)$passport['expected_release_date']))) . '</strong>' : '' ?>.
                                Update this section once you receive it.
                            </p>
                        <?php else: ?>
                            <p class="passport-note">Let the office know whether you already have a valid passport or are still waiting for one. The same passport record is used for all your applications.</p>
                        <?php endif; ?>

                        <?php
                        $ppLocked = $passportKey === 'approved';
                        $ppOpen   = !$passport || in_array($passportKey, ['no_copy', 'rejected'], true) || isset($_POST['passport_save']);
                        ?>
                        <details class="passport-form" <?= $ppOpen ? 'open' : '' ?>>
                            <summary><?= $passport ? ($ppLocked ? 'Update passport (needs review again)' : 'Update passport information') : 'Add passport information' ?></summary>
                            <form method="POST" action="?page=<?= h($page) ?>&application=<?= $selectedAppId ?>#passport" enctype="multipart/form-data" style="display:grid; gap:16px;">
                                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                <input type="hidden" name="application_id" value="<?= $selectedAppId ?>">
                                <input type="hidden" name="passport_save" value="1">

                                <div class="pp-choice" role="radiogroup" aria-label="Passport availability">
                                    <label><input type="radio" name="availability" value="available" <?= $pfAvailability === 'available' ? 'checked' : '' ?> required>
                                        <span><strong>I have a valid passport</strong><small>Enter the details and upload a PDF copy.</small></span></label>
                                    <label><input type="radio" name="availability" value="pending" <?= $pfAvailability === 'pending' ? 'checked' : '' ?>>
                                        <span><strong>Still pending</strong><small>Applying for or renewing a passport.</small></span></label>
                                </div>

                                <div class="pp-grid" data-pp="available" <?= $pfAvailability === 'available' ? '' : 'hidden' ?>>
                                    <div class="pp-field"><label for="pp-number">Passport number *</label>
                                        <input id="pp-number" name="passport_number" maxlength="20" autocomplete="off" value="<?= h($pf('passport_number', $passport['passport_number'] ?? '')) ?>"></div>
                                    <div class="pp-field"><label for="pp-country">Issuing country *</label>
                                        <input id="pp-country" name="issuing_country" maxlength="100" value="<?= h($pf('issuing_country', ($passport['issuing_country'] ?? '') ?: 'Philippines')) ?>"></div>
                                    <div class="pp-field"><label for="pp-issue">Date of issue</label>
                                        <input id="pp-issue" type="date" name="issue_date" max="<?= date('Y-m-d') ?>" value="<?= h($pf('issue_date', $passport['issue_date'] ?? '')) ?>"></div>
                                    <div class="pp-field"><label for="pp-expiry">Expiry date *</label>
                                        <input id="pp-expiry" type="date" name="expiry_date" min="<?= date('Y-m-d', strtotime('+1 day')) ?>" value="<?= h($pf('expiry_date', $passport['expiry_date'] ?? '')) ?>"></div>
                                    <div class="pp-field" style="grid-column:1/-1;"><label for="pp-file">Passport copy (PDF) <?= empty($passport['file_path']) || $passportKey === 'rejected' ? '*' : '' ?></label>
                                        <input id="pp-file" type="file" name="passport_file" accept="application/pdf,.pdf">
                                        <div class="hint">The page with your photo and details, as one PDF up to 5 MB.<?= !empty($passport['file_path']) && $passportKey !== 'rejected' ? ' Leave empty to keep the copy already on file.' : '' ?></div></div>
                                </div>

                                <div class="pp-grid" data-pp="pending" <?= $pfAvailability === 'pending' ? '' : 'hidden' ?>>
                                    <div class="pp-field"><label for="pp-expected">Expected release date</label>
                                        <input id="pp-expected" type="date" name="expected_release_date" min="<?= date('Y-m-d') ?>" value="<?= h($pf('expected_release_date', $passport['expected_release_date'] ?? '')) ?>">
                                        <div class="hint">Optional. From your DFA appointment or receipt.</div></div>
                                </div>

                                <button type="submit" class="upload-btn pp-save"><i class="fa-solid fa-floppy-disk"></i> Save passport information</button>
                            </form>
                        </details>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>
    <?php endif; ?>
    <?php endif; /* checklist view */ ?>
    </div>
</div>

<script src="../asset/js/user/documents.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/user/documents.js') ?>"></script>