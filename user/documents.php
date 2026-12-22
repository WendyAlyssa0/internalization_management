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
$withApplication = array_values(array_filter($requirements, static fn($r) => !empty($r['submit_with_application'])));
$afterApproval   = array_values(array_filter($requirements, static fn($r) => empty($r['submit_with_application'])));

$summary         = checklistSummary($requirements);
$totalReqs       = $summary['total'];
$uploadedReqs    = $summary['done'];
$progressPercent = $totalReqs > 0 ? (int)round(($uploadedReqs / $totalReqs) * 100) : 0;
$stepperDocs     = $selectedApp ? ['done' => $uploadedReqs, 'total' => $totalReqs] : null;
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
    [$chipKey, $chipLabel, $chipIcon] = checklistStatus($req, $applicationStatus);
    $canUp     = checklistCanUpload($req, $applicationStatus);
    $withApp   = !empty($req['submit_with_application']);
    /* Sir Kim: templates are visible as soon as the applicant has applied, so they can
       prepare the forms early. Uploading after-approval documents still waits for approval. */
    $templateOpen = $applicationStatus !== 'rejected';
    ?>
    <div class="checklist-item <?= $itemDone ? 'completed' : '' ?> state-<?= h($state) ?>" id="req-<?= (int)$req['id'] ?>">
        <div class="checklist-icon">
            <i class="fa-solid <?= $state === 'approved' ? 'fa-check-double' : ($itemDone ? 'fa-check' : ($state === 'rejected' ? 'fa-rotate' : 'fa-file-arrow-up')) ?>"></i>
        </div>
        <div class="checklist-info">
            <strong><?= h($req['requirement_name']) ?></strong>
            <small><?= !empty($req['is_required']) ? 'Required' : 'Optional' ?> · <?= ($req['source'] ?? '') === 'travel' ? '<i class="fa-solid fa-plane-departure"></i> Travel requirement, before departure' : ($withApp ? 'Submitted with the application' : 'Submitted after approval') ?></small>
            <?php if (trim((string)($req['description'] ?? '')) !== ''): ?>
                <small><?= h($req['description']) ?></small>
            <?php endif; ?>
            <?php if (!empty($req['form_name'])): ?>
                <small><i class="fa-regular fa-file-lines"></i> Form: <?= h($req['form_name']) ?></small>
            <?php endif; ?>
            <span><span class="wf-chip <?= h($chipKey) ?>"><i class="fa-solid <?= h($chipIcon) ?>"></i> <?= h($chipLabel) ?></span></span>
            <?php if ($state === 'rejected'): ?>
                <small class="admin-feedback" role="note"><i class="fa-solid fa-comment-dots"></i> <strong>Feedback from the office:</strong> <?= h(trim((string)($req['remark'] ?? '')) !== '' ? $req['remark'] : 'Incomplete – please comply. Upload a corrected copy.') ?></small>
            <?php endif; ?>

            <div class="doc-links">
                <?php if (!empty($req['template_file']) && $templateOpen): ?>
                    <a href="dashboard.php?page=<?= h($page) ?>&download_type=template&id=<?= (int)$req['id'] ?>&application=<?= $selectedAppId ?>" class="view-file">
                        <i class="fa-solid fa-download"></i> Download template
                    </a>
                <?php endif; ?>
                <?php if ($isUploaded): ?>
                    <a href="dashboard.php?page=<?= h($page) ?>&download_type=user_doc&req=<?= (int)$req['id'] ?>&application=<?= $selectedAppId ?>" class="view-file" target="_blank" rel="noopener">
                        <i class="fa-solid fa-eye"></i> View uploaded file
                    </a>
                <?php endif; ?>
            </div>
            <?php if (!empty($req['template_file']) && $templateOpen && !$isUploaded): ?>
                <?php if ($canUp): ?>
                    <small class="hint-step"><i class="fa-solid fa-circle-info"></i> Download the template, complete and sign it, then upload the completed copy as a PDF.</small>
                <?php else: ?>
                    <small class="hint-step"><i class="fa-solid fa-circle-info"></i> You can download and prepare this template now. Uploading opens once your application is approved.</small>
                <?php endif; ?>
            <?php elseif (empty($req['template_file']) && !$isUploaded): ?>
                <small class="hint-step"><i class="fa-solid fa-circle-info"></i> No template for this one. <?= $canUp ? 'Upload your own document as a PDF.' : 'Prepare your own document; uploading opens once your application is approved.' ?></small>
            <?php endif; ?>
            <?php if ($isUploaded && !empty($req['uploaded_at'])): ?>
                <small class="uploaded-date">Uploaded <?= h(date('M d, Y g:i A', strtotime((string)$req['uploaded_at']))) ?></small>
            <?php endif; ?>
        </div>

        <div class="checklist-action">
            <?php if ($canUp): ?>
                <form method="POST" action="?page=<?= h($page) ?>&application=<?= $selectedAppId ?>#req-<?= (int)$req['id'] ?>" enctype="multipart/form-data" class="upload-form">
                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="application_id" value="<?= $selectedAppId ?>">
                    <input type="hidden" name="requirement_id" value="<?= (int)$req['id'] ?>">
                    <label class="upload-btn">
                        <i class="fa-solid fa-upload upload-icon"></i>
                        <span class="upload-label"><?= $isUploaded ? 'Replace PDF' : 'Upload PDF' ?></span>
                        <input type="file" name="document" accept="application/pdf,.pdf" onchange="submitUpload(this)" required>
                    </label>
                </form>
            <?php elseif ($state === 'approved'): ?>
                <span class="wf-chip approved"><i class="fa-solid fa-lock"></i> Locked: verified</span>
            <?php elseif (!$withApp && !wfPassedApproval($applicationStatus)): ?>
                <span class="wf-lock-note"><i class="fa-solid fa-lock"></i> Opens after approval</span>
            <?php else: ?>
                <span class="wf-lock-note"><i class="fa-solid fa-lock"></i> Uploads closed</span>
            <?php endif; ?>
        </div>
    </div>
    <?php
};
?>
<!-- Shared workflow theme (asset/css/workflow_ui.css) first; the rules below add the checklist groups, missing list and passport section. -->
<link rel="stylesheet" href="../asset/css/workflow_ui.css">
<style>
    .requirements-summary { background: var(--bg-main); border: 1px solid var(--border-light); border-radius: var(--radius); padding: 28px 32px; margin-bottom: 32px; box-shadow: var(--shadow-sm); }
    .progress-header { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 16px; }
    .progress-title { font-family: var(--font-heading); font-size: 1.15rem; font-weight: 800; color: var(--psu-navy); }
    .progress-title small { display: block; font-family: inherit; font-size: .8rem; font-weight: 600; color: var(--text-muted); margin-top: 2px; }
    .progress-text { font-family: var(--font-heading); font-size: 0.95rem; font-weight: 700; color: var(--psu-navy); background: var(--white); padding: 8px 16px; border-radius: var(--radius-sm); box-shadow: var(--shadow-sm); border: 1px solid var(--border-light); }
    .progress-bar-bg { width: 100%; height: 12px; background: var(--border-light); border-radius: 999px; overflow: hidden; margin-bottom: 20px; }
    .progress-bar-fill { height: 100%; background: linear-gradient(90deg, var(--psu-gold) 0%, var(--psu-gold-light) 100%); border-radius: 999px; transition: width 0.8s cubic-bezier(0.4,0,0.2,1); }
    .doc-stats { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin-bottom: 18px; }
    .doc-stat { background: var(--white); border: 1px solid var(--border-light); border-radius: var(--radius-sm); padding: 12px 14px; }
    .doc-stat strong { display: block; font-family: var(--font-heading); font-size: 1.35rem; color: var(--psu-navy); line-height: 1.1; }
    .doc-stat span { font-size: .75rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--text-muted); }
    .doc-stat.ok strong { color: #047857; } .doc-stat.wait strong { color: #92400e; } .doc-stat.bad strong { color: #b91c1c; }
    .missing-box { background: #fffbeb; border: 1px solid #fde68a; border-radius: var(--radius-sm); padding: 14px 18px; font-size: .88rem; color: #78350f; }
    .missing-box.ok { background: #ecfdf5; border-color: #a7f3d0; color: #065f46; }
    .missing-box strong { display: block; margin-bottom: 6px; }
    .missing-box ul { margin: 0; padding-left: 18px; display: grid; gap: 3px; }
    .missing-box li small { color: #92400e; }
    .managed-forms { margin-bottom: 40px; }
    .managed-forms h3 { font-family: var(--font-heading); font-size: 1.25rem; color: var(--psu-navy); margin-bottom: 16px; }
    .form-download-list { list-style: none; padding: 0; display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 16px; }
    .form-download-item { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 16px 20px; background: var(--white); border: 1px solid var(--border-light); border-radius: var(--radius-sm); transition: var(--transition); }
    .form-download-item:hover { border-color: var(--psu-gold); box-shadow: var(--shadow-sm); }
    .form-download-item strong { font-size: 0.9rem; color: var(--psu-navy); }
    .form-download-item a { font-size: 0.8rem; font-weight: 700; color: var(--psu-gold); text-decoration: none; display: inline-flex; align-items: center; gap: 6px; }
    .form-download-item a:hover { text-decoration: underline; }
    .doc-group { margin-bottom: 36px; }
    .doc-group h3 { font-family: var(--font-heading); font-size: 1.2rem; color: var(--psu-navy); margin-bottom: 4px; }
    .doc-group > p { color: var(--text-muted); font-size: .9rem; margin-bottom: 18px; }
    .checklist-grid { display: flex; flex-direction: column; gap: 16px; }
    .checklist-item { display: flex; align-items: flex-start; gap: 20px; padding: 22px 24px; background: var(--white); border: 1px solid var(--border-light); border-radius: var(--radius); transition: var(--transition); position: relative; overflow: hidden; }
    .checklist-item:hover { border-color: var(--psu-gold); box-shadow: var(--shadow-sm); }
    .checklist-item.completed { border-color: #a7f3d0; background: #fcfdfd; }
    .checklist-item.state-rejected { border-color: #fecaca; }
    .admin-feedback { display: block; margin-top: 6px; color: #b91c1c !important; background: #fef2f2; border: 1px solid #fecaca; border-radius: 6px; padding: 6px 10px; }
    .checklist-item::before { content: ''; position: absolute; top: 0; left: 0; width: 4px; height: 100%; background: var(--border-light); }
    .checklist-item.completed::before { background: #047857; }
    .checklist-item.state-pending::before { background: var(--psu-gold); }
    .checklist-item.state-rejected::before { background: #b91c1c; }
    .checklist-icon { width: 48px; height: 48px; border-radius: 50%; background: var(--bg-main); display: flex; align-items: center; justify-content: center; flex-shrink: 0; font-size: 1.2rem; color: var(--text-light); }
    .checklist-item.completed .checklist-icon { background: #ecfdf5; color: #047857; }
    .checklist-item.state-rejected .checklist-icon { background: #fef2f2; color: #b91c1c; }
    .checklist-info { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 4px; }
    .checklist-info strong { font-family: var(--font-heading); font-size: 1.05rem; color: var(--psu-navy); font-weight: 700; }
    .checklist-info small { font-size: 0.85rem; color: var(--text-muted); line-height: 1.5; }
    .checklist-info small.uploaded-date { font-size: 0.75rem; color: #047857; font-weight: 600; }
    .checklist-info small.hint-step { font-size: .78rem; color: var(--text-muted); }
    .doc-links { display: flex; flex-wrap: wrap; gap: 16px; }
    .view-file { display: inline-flex; align-items: center; gap: 6px; font-size: 0.8rem; font-weight: 700; color: var(--psu-navy); text-decoration: none; margin-top: 6px; }
    .view-file:hover { text-decoration: underline; }
    .checklist-action { flex-shrink: 0; margin-left: auto; display: flex; align-items: center; }
    .upload-btn { display: inline-flex; align-items: center; gap: 8px; padding: 12px 22px; background: var(--psu-navy); color: var(--white); border-radius: var(--radius-sm); font-family: var(--font-heading); font-weight: 700; font-size: 0.85rem; cursor: pointer; transition: var(--transition); border: 1px solid var(--psu-navy); }
    .upload-btn:hover { background: var(--psu-blue); border-color: var(--psu-blue); }
    .checklist-item.completed .upload-btn { background: var(--white); color: var(--psu-navy); border-color: var(--border-light); }
    .upload-btn input[type="file"] { display: none; }
    .empty-state { text-align: center; padding: 60px 24px; background: var(--bg-main); border-radius: var(--radius-lg); border: 2px dashed var(--border-light); }
    .empty-icon { width: 72px; height: 72px; background: var(--white); border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 20px; box-shadow: var(--shadow-sm); color: var(--psu-navy); font-size: 1.75rem; }
    /* Passport */
    .passport-card { background: var(--white); border: 1px solid var(--border-light); border-radius: var(--radius); padding: 24px; }
    .passport-head { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 14px; }
    .passport-head h3 { margin: 0; font-family: var(--font-heading); font-size: 1.2rem; color: var(--psu-navy); }
    .wf-chip.none, .wf-chip.no_copy { background: var(--bg-main); color: var(--text-muted); border-color: var(--border-light); }
    .wf-chip.review { background: #fffbeb; color: #92400e; border-color: #fde68a; }
    .passport-facts { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin: 0 0 16px; }
    .passport-facts div { background: var(--bg-main); border-radius: var(--radius-sm); padding: 10px 12px; }
    .passport-facts dt { font-size: .68rem; text-transform: uppercase; letter-spacing: .05em; font-weight: 700; color: var(--text-light); }
    .passport-facts dd { margin: 2px 0 0; font-weight: 700; color: var(--psu-navy); font-size: .9rem; overflow-wrap: anywhere; }
    .passport-form { display: grid; gap: 16px; border-top: 1px solid var(--border-light); padding-top: 16px; }
    .passport-form summary { cursor: pointer; font-weight: 700; color: var(--psu-navy); }
    .pp-choice { display: flex; gap: 12px; flex-wrap: wrap; }
    .pp-choice label { flex: 1 1 240px; display: flex; gap: 10px; align-items: flex-start; border: 1px solid var(--border-light); border-radius: var(--radius-sm); padding: 12px 14px; cursor: pointer; }
    .pp-choice label:has(input:checked) { border-color: var(--psu-navy); background: #f8fafc; }
    .pp-choice small { display: block; color: var(--text-muted); font-size: .8rem; }
    .pp-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
    .pp-field label { display: block; font-weight: 700; font-size: .85rem; color: var(--psu-navy); margin-bottom: 6px; }
    .pp-field input { width: 100%; padding: 10px 12px; border: 1px solid var(--border-light); border-radius: var(--radius-sm); font: inherit; font-size: .9rem; box-sizing: border-box; background: #fff; }
    .pp-field .hint { font-size: .76rem; color: var(--text-muted); margin-top: 4px; }
    .pp-warn { background: #fffbeb; border: 1px solid #fde68a; color: #78350f; border-radius: var(--radius-sm); padding: 10px 14px; font-size: .85rem; margin-bottom: 14px; }
    .pp-save { width: max-content; }
    /* Forms & Templates */
    .wf-chip.submitted { background: #fffbeb; color: #92400e; border-color: #fde68a; }
    .wf-chip.attention { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
    .wf-chip.missing   { background: var(--bg-main); color: var(--text-muted); border-color: var(--border-light); }
    .ft-steps { list-style: none; padding: 0; margin: 8px 0 28px; display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
    .ft-steps li { display: flex; gap: 12px; align-items: flex-start; background: var(--bg-main); border: 1px solid var(--border-light); border-radius: var(--radius-sm); padding: 14px 16px; }
    .ft-steps li > span { flex-shrink: 0; width: 28px; height: 28px; border-radius: 50%; background: var(--psu-navy); color: #fff; font-weight: 800; font-size: .85rem; display: flex; align-items: center; justify-content: center; }
    .ft-steps strong { display: block; color: var(--psu-navy); font-size: .92rem; }
    .ft-steps small { color: var(--text-muted); font-size: .8rem; }
    .ft-head { display: flex; justify-content: space-between; align-items: flex-end; gap: 12px; flex-wrap: wrap; margin-bottom: 16px; }
    .ft-head h3 { margin-bottom: 2px; }
    .ft-head p { color: var(--text-muted); font-size: .88rem; margin: 0; }
    .ft-counts { display: flex; flex-wrap: wrap; gap: 8px; }
    .ft-link { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; background: var(--white); border: 1px solid var(--border-light); border-radius: var(--radius-sm); padding: 14px 18px; margin-bottom: 28px; font-size: .9rem; }
    .ft-link a { font-weight: 700; color: var(--psu-navy); }
    @media (max-width: 760px) { .ft-steps { grid-template-columns: 1fr; } }
    [hidden] { display: none !important; }
    @media (max-width: 760px) {
        .doc-stats, .passport-facts { grid-template-columns: 1fr 1fr; }
        .pp-grid { grid-template-columns: 1fr; }
        .checklist-item { flex-direction: column; gap: 16px; }
        .checklist-action { width: 100%; margin-left: 0; }
        .upload-btn { width: 100%; justify-content: center; }
    }
</style>

<link rel="stylesheet" href="../asset/css/approval_stepper.css">
<?php /* Look for this page, matching the sign-in page, sidebar and dashboard:
         navy #0c1f4a to PSU blue #1d3f93, gold #f0b429.
         Scoped under .docs-page and loaded after the base styles above, so it only changes this page. */ ?>
<style>
    .content-card.docs-page {
        --dc-navy: #0c1f4a; --dc-mid: #12296b; --dc-blue: #1d3f93;
        --dc-gold: #f0b429; --dc-gold-light: #f6cf6b; --dc-gold-deep: #b98512;
        --dc-tint: #f3f6fc; --dc-line: var(--border-light, #e2e8f0); --dc-muted: var(--text-muted, #475569);
        --dc-shadow: 0 1px 2px rgba(12, 31, 74, .05), 0 14px 32px -20px rgba(12, 31, 74, .28);
        padding: 0; overflow: hidden; border-top: 0;
    }

    /* ---------- Header banner ---------- */
    .docs-page .docs-header {
        position: relative; overflow: hidden;
        display: flex; align-items: center; justify-content: space-between; gap: 24px; flex-wrap: wrap;
        padding: 32px 32px 36px; color: #fff;
        background:
            radial-gradient(520px 300px at 100% 0%, rgba(240, 180, 41, .18), transparent 60%),
            radial-gradient(480px 380px at 0% 100%, rgba(29, 63, 147, .6), transparent 70%),
            linear-gradient(160deg, var(--dc-navy) 0%, var(--dc-mid) 55%, var(--dc-blue) 120%);
    }
    .docs-page .docs-header::after { content: ""; position: absolute; left: 0; right: 0; bottom: 0; height: 5px; background: linear-gradient(90deg, var(--dc-gold), var(--dc-gold-deep)); }
    .docs-page .docs-eyebrow {
        display: inline-flex; align-items: center; gap: 8px; margin-bottom: 14px; padding: 6px 14px; border-radius: 999px;
        background: var(--dc-gold); color: var(--dc-navy); font-size: .74rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase;
        box-shadow: 0 8px 20px -8px rgba(240, 180, 41, .7);
    }
    .docs-page .docs-header h2 { margin: 0 0 8px; color: #fff; font-family: var(--font-heading); font-size: clamp(1.6rem, 2.6vw, 2.1rem); font-weight: 800; letter-spacing: -.02em; }
    .docs-page .docs-header p { margin: 0; max-width: 64ch; color: rgba(255, 255, 255, .82); line-height: 1.6; }
    .docs-page .docs-header-stat {
        display: flex; flex-direction: column; align-items: center; min-width: 140px; padding: 14px 20px; border-radius: 16px; text-align: center;
        background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .18); backdrop-filter: blur(8px);
    }
    .docs-page .docs-header-stat strong { font: 800 2rem/1 var(--font-heading); color: var(--dc-gold); font-variant-numeric: tabular-nums; }
    .docs-page .docs-header-stat strong small { font-size: .55em; color: rgba(255, 255, 255, .7); }
    .docs-page .docs-header-stat span { margin-top: 6px; font-size: .72rem; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: rgba(255, 255, 255, .8); }

    .docs-page .docs-body { padding: 24px 28px 30px; }
    .docs-page .docs-body > .wf-panel, .docs-page .docs-body > .wf-stepper { margin-bottom: 20px; }

    /* ---------- Alert after a save ---------- */
    .docs-page .program-alert { display: flex; align-items: center; gap: 10px; margin-bottom: 20px; padding: 14px 16px; border-radius: 12px; font-size: .9rem; font-weight: 600; }
    .docs-page .program-alert.success { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
    .docs-page .program-alert.error   { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }

    /* ---------- Application tabs ---------- */
    .docs-page .wf-label { margin: 0 0 8px; font-size: .7rem; font-weight: 800; letter-spacing: .1em; text-transform: uppercase; color: var(--dc-gold-deep); }
    .docs-page .wf-apps { display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 20px; }
    .docs-page .wf-app-tab {
        display: flex; flex-direction: column; gap: 2px; min-width: 200px; padding: 12px 16px; border-radius: 12px; text-decoration: none;
        background: var(--dc-tint); border: 1px solid var(--dc-line); transition: background .2s, border-color .2s, transform .2s;
    }
    .docs-page .wf-app-tab strong { color: var(--dc-navy); font-size: .92rem; }
    .docs-page .wf-app-tab small { color: var(--dc-muted); font-size: .78rem; }
    .docs-page .wf-app-tab:hover { border-color: var(--dc-gold); transform: translateY(-1px); }
    .docs-page .wf-app-tab.is-active { background: linear-gradient(135deg, var(--dc-navy), var(--dc-blue)); border-color: transparent; box-shadow: 0 12px 24px -14px rgba(12, 31, 74, .8); }
    .docs-page .wf-app-tab.is-active strong { color: #fff; }
    .docs-page .wf-app-tab.is-active small { color: var(--dc-gold-light); }

    /* ---------- Buttons ---------- */
    .docs-page .wf-btn-gold, .docs-page .docs-btn-gold {
        display: inline-flex; align-items: center; gap: 8px; padding: 10px 18px; border-radius: 10px; border: 0; text-decoration: none;
        background: var(--dc-gold); color: var(--dc-navy); font-family: var(--font-heading); font-weight: 700; font-size: .88rem;
        box-shadow: 0 10px 22px -10px rgba(240, 180, 41, .8); transition: background .2s, transform .2s;
    }
    .docs-page .wf-btn-gold:hover, .docs-page .docs-btn-gold:hover { background: var(--dc-gold-light); transform: translateY(-1px); }
    .docs-page .upload-btn {
        background: linear-gradient(135deg, var(--dc-navy), var(--dc-blue)); color: #fff; border: 0; border-radius: 10px;
        box-shadow: 0 10px 22px -12px rgba(12, 31, 74, .8); transition: transform .2s, box-shadow .2s;
    }
    .docs-page .upload-btn i { color: var(--dc-gold); }
    .docs-page .upload-btn:hover { background: linear-gradient(135deg, var(--dc-navy), var(--dc-blue)); transform: translateY(-1px); box-shadow: 0 14px 26px -12px rgba(12, 31, 74, .85); }
    .docs-page .checklist-item.completed .upload-btn { background: #fff; color: var(--dc-navy); border: 1.5px solid var(--dc-line); box-shadow: none; }
    .docs-page .checklist-item.completed .upload-btn i { color: var(--dc-blue); }
    .docs-page .checklist-item.completed .upload-btn:hover { border-color: var(--dc-navy); }
    .docs-page .upload-btn:focus-within { outline: 3px solid var(--dc-gold); outline-offset: 2px; }

    /* ---------- Forms & Templates link strip ---------- */
    .docs-page .ft-link { background: var(--dc-tint); border: 1px solid #dfe6f3; border-left: 4px solid var(--dc-blue); border-radius: 12px; }
    .docs-page .ft-link i { color: var(--dc-blue); margin-right: 6px; }
    .docs-page .ft-link a { color: var(--dc-blue); }
    .docs-page .ft-link a i { color: inherit; margin: 0 0 0 4px; }

    /* ---------- Summary card ---------- */
    .docs-page .requirements-summary {
        background: #fff; border: 1px solid var(--dc-line); border-top: 4px solid var(--dc-gold);
        border-radius: 16px; padding: 24px 26px; margin-bottom: 30px; box-shadow: var(--dc-shadow);
    }
    .docs-page .progress-title { color: var(--dc-navy); }
    .docs-page .progress-text { background: var(--dc-navy); color: #fff; border: 0; border-radius: 999px; padding: 7px 16px; font-size: .86rem; box-shadow: none; }
    .docs-page .progress-bar-bg { height: 12px; background: #e8edf6; }
    .docs-page .progress-bar-fill { background: linear-gradient(90deg, var(--dc-gold-deep), var(--dc-gold)); }
    .docs-page .doc-stat { position: relative; overflow: hidden; padding: 12px 14px 12px 18px; border-radius: 12px; background: var(--dc-tint); border: 1px solid transparent; }
    .docs-page .doc-stat::before { content: ""; position: absolute; left: 0; top: 0; bottom: 0; width: 4px; background: #cbd5e1; }
    .docs-page .doc-stat.ok::before   { background: #16a34a; }
    .docs-page .doc-stat.wait::before { background: var(--dc-gold); }
    .docs-page .doc-stat.bad::before  { background: #dc2626; }
    .docs-page .doc-stat strong { font-size: 1.5rem; font-variant-numeric: tabular-nums; }
    .docs-page .doc-stat span { font-size: .7rem; letter-spacing: .08em; }
    .docs-page .missing-box { border-radius: 12px; border-left: 4px solid #f59e0b; }
    .docs-page .missing-box.ok { border-left-color: #16a34a; }
    .docs-page .missing-box a { color: var(--dc-blue); font-weight: 700; }

    /* ---------- Checklist groups ---------- */
    .docs-page .doc-group h3 { display: flex; align-items: center; gap: 10px; margin-bottom: 6px; font-weight: 800; }
    .docs-page .doc-group h3 > i,
    .docs-page .passport-head h3 > i {
        width: 34px; height: 34px; flex: 0 0 34px; display: inline-grid; place-items: center; border-radius: 50%; font-size: .85rem;
        background: linear-gradient(135deg, var(--dc-navy), var(--dc-blue)); color: var(--dc-gold); box-shadow: 0 8px 18px -8px rgba(12, 31, 74, .6);
    }
    .docs-page .doc-group > p { margin-left: 44px; }

    /* ---------- Checklist items ---------- */
    .docs-page .checklist-grid { gap: 12px; }
    .docs-page .checklist-item { padding: 18px 20px 18px 24px; border-radius: 14px; box-shadow: var(--dc-shadow); }
    .docs-page .checklist-item:hover { border-color: #d5def0; box-shadow: 0 18px 36px -20px rgba(12, 31, 74, .4); }
    .docs-page .checklist-item::before { width: 5px; background: #cbd5e1; }
    .docs-page .checklist-item.state-missing::before { background: var(--dc-blue); }
    .docs-page .checklist-icon { width: 44px; height: 44px; background: linear-gradient(135deg, var(--dc-navy), var(--dc-blue)); color: var(--dc-gold); font-size: 1.05rem; }
    .docs-page .checklist-item.completed { background: #fff; }
    .docs-page .checklist-item.completed .checklist-icon { background: #ecfdf5; color: #16a34a; box-shadow: inset 0 0 0 1px #a7f3d0; }
    .docs-page .checklist-item.state-pending .checklist-icon { background: #fffbeb; color: var(--dc-gold-deep); box-shadow: inset 0 0 0 1px #fde68a; }
    .docs-page .checklist-item.state-rejected { background: #fffafa; }
    .docs-page .checklist-item.state-rejected .checklist-icon { background: #fef2f2; color: #dc2626; box-shadow: inset 0 0 0 1px #fecaca; }
    .docs-page .admin-feedback { border-radius: 8px; border-left: 3px solid #dc2626; }
    .docs-page .checklist-info .admin-feedback strong { display: inline; font: inherit; font-weight: 700; color: inherit; }
    .docs-page .doc-links { gap: 8px; margin-top: 4px; }
    .docs-page .view-file {
        margin-top: 4px; padding: 5px 12px; border-radius: 999px; background: #eef2fb; color: var(--dc-blue); border: 1px solid #d5def0;
        transition: background .2s, color .2s;
    }
    .docs-page .view-file:hover { background: var(--dc-blue); color: #fff; text-decoration: none; }
    .docs-page .checklist-info small.uploaded-date { color: #047857; }
    .docs-page .wf-lock-note { display: inline-flex; align-items: center; gap: 6px; padding: 7px 12px; border-radius: 999px; background: var(--dc-tint); color: var(--dc-muted); font-size: .8rem; font-weight: 600; }
    .docs-page .wf-lock-note i { color: var(--dc-gold-deep); }

    /* ---------- Empty states ---------- */
    .docs-page .empty-state { padding: 52px 24px; border-radius: 16px; background: var(--dc-tint); border: 2px dashed #cbd5e1; }
    .docs-page .empty-icon { background: linear-gradient(135deg, var(--dc-navy), var(--dc-blue)); color: var(--dc-gold); box-shadow: 0 0 0 8px rgba(240, 180, 41, .14); }
    .docs-page .empty-state h4 { font-size: 1.25rem; font-family: var(--font-heading); color: var(--dc-navy); margin: 0 0 8px; }
    .docs-page .empty-state p { color: var(--dc-muted); font-size: .95rem; max-width: 440px; margin: 0 auto 22px; }
    .docs-page .empty-state p:last-child { margin-bottom: 0; }

    /* ---------- Passport ---------- */
    .docs-page .passport-card { border-top: 4px solid var(--dc-gold); border-radius: 16px; padding: 24px 26px; box-shadow: var(--dc-shadow); }
    .docs-page .passport-head h3 { display: flex; align-items: center; gap: 10px; }
    .docs-page .passport-facts div { background: var(--dc-tint); border-left: 3px solid var(--dc-gold); }
    .docs-page .passport-facts dt { color: var(--dc-muted); }
    .docs-page .passport-note { color: var(--dc-muted); margin: 0 0 14px; }
    .docs-page .passport-form summary {
        display: inline-flex; align-items: center; gap: 8px; width: max-content; padding: 8px 14px; border-radius: 999px;
        background: #eef2fb; color: var(--dc-blue); list-style: none;
    }
    .docs-page .passport-form summary::-webkit-details-marker { display: none; }
    .docs-page .passport-form summary::before { content: "+"; font-weight: 800; }
    .docs-page .passport-form[open] summary::before { content: "–"; }
    .docs-page .pp-choice label { border-radius: 12px; transition: border-color .2s, background .2s; }
    .docs-page .pp-choice label:hover { border-color: #c9d6f2; }
    .docs-page .pp-choice label:has(input:checked) { border-color: var(--dc-blue); background: #eef2fb; box-shadow: inset 0 0 0 1px var(--dc-blue); }
    .docs-page .pp-choice input { accent-color: var(--dc-blue); margin-top: 3px; }
    .docs-page .pp-field input { border-radius: 10px; transition: border-color .2s, box-shadow .2s; }
    .docs-page .pp-field input:focus { outline: none; border-color: var(--dc-blue); box-shadow: 0 0 0 4px rgba(29, 63, 147, .12); }
    .docs-page .pp-warn { border-radius: 10px; border-left: 4px solid #f59e0b; }

    /* ---------- Forms & Templates view ---------- */
    .docs-page .ft-steps li { background: var(--dc-tint); border-color: transparent; border-radius: 12px; }
    .docs-page .ft-steps li > span { background: linear-gradient(135deg, var(--dc-navy), var(--dc-blue)); color: var(--dc-gold); }
    .docs-page .form-download-item { border-radius: 12px; }
    .docs-page .form-download-item:hover { border-color: var(--dc-gold); }
    .docs-page .form-download-item a { color: var(--dc-blue); }

    .docs-page a:focus-visible { outline: 3px solid var(--dc-gold); outline-offset: 2px; }

    @media (max-width: 760px) {
        .docs-page .docs-header { padding: 24px 20px 28px; }
        .docs-page .docs-header-stat { flex-direction: row; gap: 10px; min-width: 0; padding: 10px 14px; }
        .docs-page .docs-header-stat strong { font-size: 1.5rem; }
        .docs-page .docs-header-stat span { margin-top: 0; }
        .docs-page .docs-body { padding: 18px 16px 22px; }
        .docs-page .doc-group > p { margin-left: 0; }
        .docs-page .wf-app-tab { flex: 1 1 100%; }
    }
    @media (prefers-reduced-motion: reduce) {
        .docs-page .upload-btn, .docs-page .wf-btn-gold, .docs-page .docs-btn-gold, .docs-page .wf-app-tab { transition: none; }
        .docs-page .upload-btn:hover, .docs-page .wf-btn-gold:hover, .docs-page .docs-btn-gold:hover, .docs-page .wf-app-tab:hover { transform: none; }
    }
</style>

<?php /* Clean look, same as the home page: white header, one card style, soft icon tiles, no animation.
         Loaded after the page styles above, scoped to .docs-page. */ ?>
<style>
    .content-card.docs-page { border: 1px solid #e3e9f3; border-radius: 18px; }
    .docs-page .docs-header { background: #fff !important; color: #0c1f4a; padding: 24px 28px 20px; border-bottom: 1px solid #e3e9f3; }
    .docs-page .docs-header::before, .docs-page .docs-header::after { content: none !important; }
    .docs-page .docs-eyebrow { background: #eef3fb; color: #1d3f93; box-shadow: none; margin-bottom: 10px; }
    .docs-page .docs-header h2 { color: #0c1f4a; font-size: 1.6rem; }
    .docs-page .docs-header p { color: #64748b; }
    .docs-page .docs-header-stat { background: #eef3fb; border: 0; backdrop-filter: none; }
    .docs-page .docs-header-stat strong { color: #1d3f93; }
    .docs-page .docs-header-stat strong small, .docs-page .docs-header-stat span { color: #475569; }

    .docs-page .wf-app-tab.is-active { background: #1d3f93; box-shadow: none; }
    .docs-page .wf-app-tab.is-active small { color: #f6cf6b; }
    .docs-page .wf-app-tab:hover { transform: none; border-color: #c3d0ec; }

    .docs-page .requirements-summary, .docs-page .passport-card {
        border: 1px solid #e3e9f3; border-top: 1px solid #e3e9f3; border-radius: 16px;
        box-shadow: 0 1px 2px rgba(12, 31, 74, .04), 0 8px 24px -20px rgba(12, 31, 74, .25);
    }
    .docs-page .progress-text { background: #eef3fb; color: #1d3f93; }
    .docs-page .progress-bar-bg { height: 8px; background: #edf1f7; }
    .docs-page .progress-bar-fill { background: #f0b429; }
    .docs-page .doc-stat { background: #f5f8fd; }
    .docs-page .doc-stat::before { width: 3px; }
    .docs-page .missing-box { border-left-width: 3px; }

    .docs-page .doc-group h3 > i, .docs-page .passport-head h3 > i { background: #eef3fb; color: #1d3f93; box-shadow: none; border-radius: 10px; }
    .docs-page .checklist-item { border-color: #e3e9f3; box-shadow: 0 1px 2px rgba(12, 31, 74, .04), 0 8px 24px -20px rgba(12, 31, 74, .25); }
    .docs-page .checklist-item:hover { border-color: #c3d0ec; box-shadow: 0 12px 26px -20px rgba(29, 63, 147, .45); }
    .docs-page .checklist-item::before { width: 3px; }
    .docs-page .checklist-item.state-missing::before { background: #2f62c9; }
    .docs-page .checklist-icon { background: #eef3fb; color: #1d3f93; }
    .docs-page .upload-btn { background: #1d3f93; box-shadow: none; border-radius: 10px; }
    .docs-page .upload-btn:hover { background: #2f62c9; transform: none; box-shadow: none; }
    .docs-page .upload-btn i { color: #f6cf6b; }
    .docs-page .checklist-item.completed .upload-btn { background: #fff; color: #1d3f93; border: 1px solid #c3d0ec; }
    .docs-page .checklist-item.completed .upload-btn i { color: #1d3f93; }
    .docs-page .view-file { background: #f5f8fd; color: #1d3f93; border-color: #e3e9f3; border-radius: 10px; }
    .docs-page .view-file:hover { background: #1d3f93; color: #fff; }
    .docs-page .view-file .fa-download { color: #b98512; }
    .docs-page .ft-link { background: #f5f8fd; border-left-color: #2f62c9; }
    .docs-page .ft-steps li > span { background: #eef3fb; color: #1d3f93; }
    .docs-page .empty-state { border: 1px dashed #c3d0ec; background: #f5f8fd; }
    .docs-page .empty-icon { background: #eef3fb; color: #1d3f93; box-shadow: none; }
    .docs-page .docs-btn-gold, .docs-page .wf-btn-gold { box-shadow: none; }
    .docs-page .docs-btn-gold:hover, .docs-page .wf-btn-gold:hover { transform: none; }
    .docs-page .passport-facts div { background: #f5f8fd; border-left: 0; }
    .docs-page .pp-choice label:has(input:checked) { background: #eef3fb; border-color: #2f62c9; box-shadow: inset 0 0 0 1px #2f62c9; }
    .docs-page .pp-field input:focus { border-color: #2f62c9; box-shadow: 0 0 0 4px rgba(47, 98, 201, .15); }
    .docs-page .docs-notice { display: flex; gap: 10px; align-items: flex-start; margin-bottom: 18px; padding: 12px 16px; border-radius: 12px; background: #fffbeb; color: #92400e; border: 1px solid #fde68a; font-size: .88rem; }
</style>

<div class="content-card docs-page">
    <div class="docs-header">
        <div>
            <?php if ($isFormsView): ?>
                <h2>Forms &amp; Templates</h2>
                <p>Forms and templates required for your program. Download, complete and sign them, then upload the signed PDF copy.</p>
            <?php else: ?>
                <h2>Requirements &amp; Documents</h2>
                <p>Your document checklist for each application, based on the program and your participant type (<?= h($typeLabel) ?>). PDF files only.</p>
            <?php endif; ?>
        </div>
        <?php if ($isFormsView && $formsSummary['total'] > 0): ?>
            <div class="docs-header-stat"><strong><?= (int)$formsSummary['approved'] ?><small> / <?= (int)$formsSummary['total'] ?></small></strong><span>Forms verified</span></div>
        <?php elseif (!$isFormsView && $selectedApp && !$isRejectedApp && $totalReqs > 0): ?>
            <div class="docs-header-stat"><strong><?= (int)$uploadedReqs ?><small> / <?= (int)$totalReqs ?></small></strong><span>Required submitted</span></div>
        <?php endif; ?>
    </div>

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
            <div class="wf-label">Documents for</div>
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

        <?= wfRenderStepper($applicationStatus, $stepperDocs) ?>

        <?php [$bTone, $bIcon, $bHead, $bBody] = wfBanner($applicationStatus); ?>
        <div class="wf-panel wf-<?= h($bTone) ?>" role="status">
            <i class="fa-solid <?= h($bIcon) ?>" aria-hidden="true"></i>
            <div>
                <h4><?= h($bHead) ?></h4>
                <p><?= h($bBody) ?></p>
                <div class="wf-actions">
                    <a class="wf-btn wf-btn-ghost" href="?page=my_application_detail&id=<?= $selectedAppId ?>"><i class="fa-regular fa-file-lines"></i> View application</a>
                    <?php if ($isRejectedApp): ?>
                        <a class="wf-btn wf-btn-gold" href="?page=available_programs"><i class="fa-solid fa-globe"></i> Browse other programs</a>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php if ($isRejectedApp): ?>
            <div class="empty-state" id="required-documents">
                <div class="empty-icon"><i class="fa-solid fa-ban"></i></div>
                <h4>No documents needed</h4>
                <p>This application was not approved, so there is nothing to upload for it.</p>
            </div>
        <?php else: ?>

            <?php if ($checklistError): ?>
                <div class="docs-notice" role="alert"><i class="fa-solid fa-triangle-exclamation"></i>
                    <span>Your checklist could not be loaded right now. Please refresh the page. If this keeps happening, contact the Internationalization Office.</span></div>
            <?php endif; ?>

            <?php if ($programForms): ?>
                <div class="ft-link">
                    <span><i class="fa-solid fa-file-signature"></i>
                        <?= count($programForms) ?> form<?= count($programForms) === 1 ? '' : 's' ?> with a template for this program<?= $formsSummary['attention'] ? ' · <strong>' . (int)$formsSummary['attention'] . ' need attention</strong>' : '' ?>.</span>
                    <a href="?page=forms_requirements&application=<?= $selectedAppId ?>">Open Forms &amp; Templates <i class="fa-solid fa-arrow-right"></i></a>
                </div>
            <?php endif; ?>

            <!-- Summary: progress, status counts and missing requirements -->
            <div class="requirements-summary" id="required-documents">
                <div class="progress-header">
                    <div class="progress-title">
                        Checklist: <?= h($selectedApp['program_name'] ?? 'Your program') ?>
                        <small>Requirements for <?= h($typeLabel) ?> applicants · Application #<?= $selectedAppId ?></small>
                    </div>
                    <?php if ($programHasRequirements): ?><div class="progress-text"><?= $uploadedReqs ?> of <?= $totalReqs ?> required submitted</div><?php endif; ?>
                </div>
                <?php if ($programHasRequirements): ?>
                <div class="progress-bar-bg" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $progressPercent ?>">
                    <div class="progress-bar-fill" style="width: <?= $progressPercent ?>%;"></div>
                </div>
                <div class="doc-stats">
                    <div class="doc-stat ok"><strong><?= (int)$summary['approved'] ?></strong><span>Verified</span></div>
                    <div class="doc-stat wait"><strong><?= (int)$summary['pending'] ?></strong><span>Awaiting review</span></div>
                    <div class="doc-stat"><strong><?= count($summary['missing']) ?></strong><span>Not uploaded</span></div>
                    <div class="doc-stat bad"><strong><?= count($summary['rejected']) ?></strong><span>Rejected</span></div>
                </div>
                <?php endif; ?>

                <?php
                $missingItems = [];
                foreach ($requirements as $r) {
                    if (empty($r['is_required']) || !in_array($r['state'], ['missing', 'rejected'], true)) continue;
                    $missingItems[] = [
                        'name' => $r['requirement_name'],
                        'note' => $r['state'] === 'rejected' ? 'incomplete – please comply' . (trim((string)($r['remark'] ?? '')) !== '' ? ': ' . $r['remark'] : '')
                                : (checklistCanUpload($r, $applicationStatus) ? 'please upload this' : 'opens after approval'),
                    ];
                }
                $passportMissing = in_array($passportKey, ['none', 'no_copy', 'rejected'], true);
                ?>
                <?php if (!$programHasRequirements): ?>
                    <div class="missing-box ok"><strong>No document requirements yet</strong>
                        <?= h($selectedApp['program_name'] ?? 'This program') ?> has no documents set for <?= h($typeLabel) ?> applicants. Please check back later or contact the program coordinator.</div>
                <?php elseif ($missingItems || $passportMissing): ?>
                    <div class="missing-box" role="status">
                        <strong><i class="fa-solid fa-triangle-exclamation"></i> Missing requirements</strong>
                        <ul>
                            <?php foreach ($missingItems as $mi): ?>
                                <li><?= h($mi['name']) ?> <small>(<?= h($mi['note']) ?>)</small></li>
                            <?php endforeach; ?>
                            <?php if ($passportMissing): ?>
                                <li><a href="#passport">Passport</a> <small>(<?= h(strtolower($passportLabel)) ?>)</small></li>
                            <?php endif; ?>
                        </ul>
                    </div>
                <?php elseif ($summary['pending'] > 0): ?>
                    <div class="missing-box ok"><strong><i class="fa-solid fa-circle-check"></i> Nothing missing</strong>All required documents are submitted. <?= (int)$summary['pending'] ?> still awaiting review by the office.</div>
                <?php else: ?>
                    <div class="missing-box ok"><strong><i class="fa-solid fa-circle-check"></i> All required documents verified</strong>The office has verified every required document for this application.</div>
                <?php endif; ?>
            </div>

            <?php if ($withApplication): ?>
                <section class="doc-group">
                    <h3><i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Submitted with the application</h3>
                    <p>Initial materials (for example a letter of intent). You can replace a file while your application is being reviewed or if it was rejected.</p>
                    <div class="checklist-grid">
                        <?php foreach ($withApplication as $req) $renderReq($req); ?>
                    </div>
                </section>
            <?php endif; ?>

            <?php if ($afterApproval): ?>
                <section class="doc-group">
                    <h3><i class="fa-solid fa-folder-open" aria-hidden="true"></i> Required documents<?= $docsUnlocked ? '' : ' (after approval)' ?></h3>
                    <p>
                        <?= $docsUnlocked
                            ? 'Download a template where one is provided, complete and sign it, then upload the completed copy. PDF only, up to 5 MB each. Each file is saved against this application only.'
                            : 'Uploads open as soon as the administrator approves your application. You can already download the templates and prepare them now.' ?>
                    </p>
                    <div class="checklist-grid">
                        <?php foreach ($afterApproval as $req) $renderReq($req); ?>
                    </div>
                </section>
            <?php endif; ?>

            <!-- Passport -->
            <section class="doc-group" id="passport">
                <div class="passport-card">
                    <div class="passport-head">
                        <h3><i class="fa-solid fa-passport"></i> Passport</h3>
                        <span class="wf-chip <?= h($passportKey) ?>"><i class="fa-solid <?= match ($passportKey) { 'approved' => 'fa-circle-check', 'rejected' => 'fa-circle-xmark', 'review', 'pending' => 'fa-clock', default => 'fa-circle' } ?>"></i> <?= h($passportLabel) ?></span>
                    </div>

                    <?php if (!$passportReady): ?>
                        <p class="passport-note">Passport submission is not available yet. Please ask the administrator to run <code>config/migration_add_applicant_passports.sql</code>.</p>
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

<script>
function submitUpload(input) {
    const form = input.closest('form');
    if (!input.files.length) return;
    const f = input.files[0];

    if (!/\.pdf$/i.test(f.name) || (f.type && f.type !== 'application/pdf')) {
        alert('Only PDF files are accepted. Please save or scan the document as a PDF.');
        input.value = '';
        return;
    }
    if (f.size > 5 * 1024 * 1024) {
        alert('File is larger than 5 MB. Please choose a smaller file.');
        input.value = '';
        return;
    }

    // Do NOT overwrite btn.innerHTML: the <input type="file"> lives inside the label.
    const btn   = form.querySelector('.upload-btn');
    const icon  = btn.querySelector('.upload-icon');
    const label = btn.querySelector('.upload-label');
    if (icon)  icon.className = 'fa-solid fa-spinner fa-spin upload-icon';
    if (label) label.textContent = 'Uploading…';
    btn.style.pointerEvents = 'none';

    form.submit();
}

/* Passport: show the fields for the chosen availability */
document.querySelectorAll('input[name="availability"]').forEach(function (radio) {
    radio.addEventListener('change', function () {
        document.querySelectorAll('[data-pp]').forEach(function (box) {
            box.hidden = box.dataset.pp !== radio.value;
        });
    });
});
</script>