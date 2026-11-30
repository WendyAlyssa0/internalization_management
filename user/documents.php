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
                $relativePath = appDocStorePdf((string)$file['tmp_name']);

                if (!empty($reqRow['doc_id'])) {
                    // A replaced file goes back to "pending" for the admin to re-check
                    $pdo->prepare("UPDATE user_documents SET file_path = ?, application_id = ?, status = 'pending', uploaded_at = NOW() WHERE id = ? AND user_id = ?")
                        ->execute([$relativePath, $selectedAppId, (int)$reqRow['doc_id'], $user_id]);
                } else {
                    $pdo->prepare("INSERT INTO user_documents (user_id, application_id, requirement_id, file_path, status, uploaded_at) VALUES (?, ?, ?, ?, 'pending', NOW())")
                        ->execute([$user_id, $selectedAppId, $req_id, $relativePath]);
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
$requirements = ($selectedApp && !$isRejectedApp)
    ? applicationChecklist($pdo, $user_id, $selectedAppId, $userProgramId, $typeKey)
    : [];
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
$passport = passportLoad($pdo, $user_id);
[$passportKey, $passportLabel] = passportState($passport);
$passportExpSoon = $passport && ($passport['availability'] ?? '') === 'available' && !empty($passport['expiry_date'])
    && strtotime((string)$passport['expiry_date']) < strtotime('+6 months', strtotime((string)($selectedApp['end_date'] ?? 'now')));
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

/* Shared row renderer data */
$stateChip = static function (string $state): array {
    return match ($state) {
        'approved' => ['Verified by admin', 'fa-circle-check'],
        'rejected' => ['Rejected. Please upload again', 'fa-circle-xmark'],
        'pending'  => ['Uploaded. Awaiting review', 'fa-clock'],
        default    => ['Not uploaded', 'fa-circle'],
    };
};

/* Managed forms (downloadable and fill-online) */
$formsStmt = $pdo->query("
    SELECT id, form_name, form_type, file_path, form_schema
    FROM forms
    WHERE status = 'active'
      AND ((form_type = 'downloadable' AND file_path LIKE 'uploads/forms/%')
       OR (form_type = 'online' AND form_schema IS NOT NULL))
    ORDER BY form_name
");
$availableForms = $formsStmt->fetchAll(PDO::FETCH_ASSOC);

/* Handle online form submissions */
$onlineFormId = (int)($_GET['fill_form'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (int)($_POST['online_form_id'] ?? 0) > 0) {
    if (!checkCsrf()) {
        $message = 'Your session expired. Please refresh and try again.';
        $msgType = 'error';
    } else {
        $onlineFormId = (int)$_POST['online_form_id'];
        $formStmt = $pdo->prepare("SELECT id, form_name, form_schema FROM forms WHERE id = ? AND form_type = 'online' AND status = 'active'");
        $formStmt->execute([$onlineFormId]);
        $onlineForm = $formStmt->fetch(PDO::FETCH_ASSOC);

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

/* One checklist row (used for both groups) */
$renderReq = static function (array $req) use ($page, $selectedAppId, $csrfToken, $applicationStatus, $stateChip): void {
    $state     = $req['state'];
    $isUploaded = $state !== 'missing';
    $itemDone  = in_array($state, ['pending', 'approved'], true);
    [$chipLabel, $chipIcon] = $stateChip($state);
    $canUp     = checklistCanUpload($req, $applicationStatus);
    $withApp   = !empty($req['submit_with_application']);
    $templateOpen = $withApp || wfPassedApproval($applicationStatus);
    ?>
    <div class="checklist-item <?= $itemDone ? 'completed' : '' ?> state-<?= h($state) ?>" id="req-<?= (int)$req['id'] ?>">
        <div class="checklist-icon">
            <i class="fa-solid <?= $state === 'approved' ? 'fa-check-double' : ($itemDone ? 'fa-check' : ($state === 'rejected' ? 'fa-rotate' : 'fa-file-arrow-up')) ?>"></i>
        </div>
        <div class="checklist-info">
            <strong><?= h($req['requirement_name']) ?></strong>
            <small><?= !empty($req['is_required']) ? 'Required' : 'Optional' ?> · <?= $withApp ? 'Submitted with the application' : 'Submitted after approval' ?></small>
            <?php if (trim((string)($req['description'] ?? '')) !== ''): ?>
                <small><?= h($req['description']) ?></small>
            <?php endif; ?>
            <span><span class="wf-chip <?= h($state) ?>"><i class="fa-solid <?= h($chipIcon) ?>"></i> <?= h($chipLabel) ?></span></span>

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
                <small class="hint-step"><i class="fa-solid fa-circle-info"></i> Download the template, complete and sign it, then upload the completed copy as a PDF.</small>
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
<div class="content-card">
    <div class="page-header">
        <div>
            <h2><?= $page === 'forms_requirements' ? 'Forms & Requirements' : 'Requirements & Documents' ?></h2>
            <p>Your document checklist for each application, based on the program and your participant type (<?= h($typeLabel) ?>). PDF files only.</p>
        </div>
    </div>

    <?php if ($message): ?>
        <div class="program-alert <?= h($msgType) ?>" role="<?= $msgType === 'success' ? 'status' : 'alert' ?>">
            <i class="fa-solid <?= $msgType === 'success' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"></i>
            <?= h($message) ?>
        </div>
    <?php endif; ?>

    <section class="managed-forms" id="forms">
        <!-- UI CHANGE: clearer section heading + helper line -->
        <h3 class="section-title">Application Forms</h3>
        <p class="section-sub">Download or fill in the forms your program asks for.</p>
        <?php if ($availableForms): ?>
            <ul class="form-download-list">
                <?php foreach ($availableForms as $form): ?>
                    <li class="form-download-item">
                        <strong><?= h($form['form_name']) ?></strong>
                        <?php if (($form['form_type'] ?? 'downloadable') === 'online'): ?>
                            <a href="?page=<?= h($page) ?>&fill_form=<?= (int)$form['id'] ?>">
                                <i class="fa-solid fa-pen-to-square"></i> Fill Online
                            </a>
                        <?php else: ?>
                            <a href="dashboard.php?page=<?= h($page) ?>&download_type=managed_form&id=<?= (int)$form['id'] ?>">
                                <i class="fa-solid fa-download"></i> Download
                            </a>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p class="muted-note"><i class="fa-regular fa-folder-open" aria-hidden="true"></i> No application forms are available right now.</p>
        <?php endif; ?>
    </section>

    <?php if ($onlineFormId > 0): ?>
        <?php
        $onlineStmt = $pdo->prepare("SELECT id, form_name, form_schema FROM forms WHERE id = ? AND form_type = 'online' AND status = 'active'");
        $onlineStmt->execute([$onlineFormId]);
        $selectedOnlineForm = $onlineStmt->fetch(PDO::FETCH_ASSOC);
        $existingAnswers = [];
        if ($selectedOnlineForm) {
            $submissionStmt = $pdo->prepare("SELECT answers FROM form_submissions WHERE form_id = ? AND user_id = ? LIMIT 1");
            $submissionStmt->execute([$onlineFormId, $user_id]);
            $answerJson = $submissionStmt->fetchColumn();
            $decodedAnswers = is_string($answerJson) ? json_decode($answerJson, true) : null;
            $existingAnswers = is_array($decodedAnswers) ? $decodedAnswers : [];
        }
        ?>
        <?php if ($selectedOnlineForm): ?>
            <section class="managed-forms">
                <h3 class="section-title">Fill Online: <?= h($selectedOnlineForm['form_name']) ?></h3>
                <form method="POST" class="wf-form">
                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="online_form_id" value="<?= (int)$selectedOnlineForm['id'] ?>">
                    <?php foreach ((json_decode((string)$selectedOnlineForm['form_schema'], true) ?: []) as $field):
                        $name = trim((string)($field['name'] ?? ''));
                        if ($name === '') continue;
                        $label = h($field['label'] ?? ucwords(str_replace('_', ' ', $name)));
                        $required = !empty($field['required']) ? 'required' : '';
                        $value = h($existingAnswers[$name] ?? '');
                    ?>
                        <div class="wf-field">
                            <label><?= $label ?></label>
                            <?php if (($field['type'] ?? 'text') === 'textarea'): ?>
                                <textarea name="form_<?= h($name) ?>" <?= $required ?>><?= $value ?></textarea>
                            <?php elseif (($field['type'] ?? 'text') === 'select'): ?>
                                <select name="form_<?= h($name) ?>" <?= $required ?>>
                                    <option value="">Select...</option>
                                    <?php foreach ((array)($field['options'] ?? []) as $option): ?>
                                        <option value="<?= h($option) ?>" <?= ($existingAnswers[$name] ?? '') === $option ? 'selected' : '' ?>><?= h($option) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            <?php else: ?>
                                <input type="<?= h(in_array($field['type'] ?? 'text', ['text','email','date'], true) ? $field['type'] : 'text') ?>"
                                       name="form_<?= h($name) ?>" value="<?= $value ?>" <?= $required ?>>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    <button type="submit" class="upload-btn">Submit Form</button>
                </form>
            </section>
        <?php endif; ?>
    <?php endif; ?>

    <?php if (!$selectedApp): ?>
        <!-- No application yet -->
        <div class="empty-state">
            <div class="empty-icon"><i class="fa-solid fa-folder-open"></i></div>
            <h4 style="font-size:1.25rem; font-family:var(--font-heading); color:var(--psu-navy); margin-bottom:8px;">No application on file</h4>
            <p style="color:var(--text-muted); font-size:0.95rem; max-width:420px; margin:0 auto 24px;">
                Apply to a program first. Its document checklist will appear here, and each file you upload is saved against that application.
            </p>
            <a href="?page=available_programs" style="display:inline-flex; padding:12px 24px; background:var(--psu-gold); color:var(--psu-navy); border-radius:var(--radius-sm); font-family:var(--font-heading); font-weight:700; text-decoration:none;">
                <i class="fa-solid fa-globe" style="margin-right:8px;"></i> Browse Programs
            </a>
        </div>
    <?php else: ?>

        <?php if (count($myApps) > 1): ?>
            <div class="wf-label" style="margin-top:8px;">Documents for</div>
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
                <h4 style="font-size:1.25rem; font-family:var(--font-heading); color:var(--psu-navy); margin-bottom:8px;">No documents needed</h4>
                <p style="color:var(--text-muted); font-size:0.95rem; max-width:460px; margin:0 auto;">This application was not approved, so there is nothing to upload for it.</p>
            </div>
        <?php else: ?>

            <!-- Summary: progress, status counts and missing requirements -->
            <div class="requirements-summary" id="required-documents">
                <div class="progress-header">
                    <div class="progress-title">
                        Checklist: <?= h($selectedApp['program_name'] ?? 'Your program') ?>
                        <small>Requirements for <?= h($typeLabel) ?> applicants · Application #<?= $selectedAppId ?></small>
                    </div>
                    <div class="progress-text"><?= $uploadedReqs ?> of <?= $totalReqs ?> required submitted</div>
                </div>
                <div class="progress-bar-bg" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $progressPercent ?>">
                    <div class="progress-bar-fill" style="width: <?= $progressPercent ?>%;"></div>
                </div>
                <div class="doc-stats">
                    <div class="doc-stat ok"><strong><?= (int)$summary['approved'] ?></strong><span>Verified</span></div>
                    <div class="doc-stat wait"><strong><?= (int)$summary['pending'] ?></strong><span>Awaiting review</span></div>
                    <div class="doc-stat"><strong><?= count($summary['missing']) ?></strong><span>Not uploaded</span></div>
                    <div class="doc-stat bad"><strong><?= count($summary['rejected']) ?></strong><span>Rejected</span></div>
                </div>

                <?php
                $missingItems = [];
                foreach ($requirements as $r) {
                    if (empty($r['is_required']) || !in_array($r['state'], ['missing', 'rejected'], true)) continue;
                    $missingItems[] = [
                        'name' => $r['requirement_name'],
                        'note' => $r['state'] === 'rejected' ? 'rejected, upload a new copy'
                                : (checklistCanUpload($r, $applicationStatus) ? 'not uploaded yet' : 'opens after approval'),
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
                    <h3>Submitted with the application</h3>
                    <p>Initial materials (for example a letter of intent). You can replace a file while your application is being reviewed or if it was rejected.</p>
                    <div class="checklist-grid">
                        <?php foreach ($withApplication as $req) $renderReq($req); ?>
                    </div>
                </section>
            <?php endif; ?>

            <?php if ($afterApproval): ?>
                <section class="doc-group">
                    <h3>Required documents<?= $docsUnlocked ? '' : ' (after approval)' ?></h3>
                    <p>
                        <?= $docsUnlocked
                            ? 'Download a template where one is provided, complete and sign it, then upload the completed copy. PDF only, up to 5 MB each. Each file is saved against this application only.'
                            : 'These open as soon as the administrator approves your application. You can prepare them now.' ?>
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
                        <p style="color:var(--text-muted);">Passport submission is not available yet. Please ask the administrator to run <code>config/migration_add_applicant_passports.sql</code>.</p>
                    <?php else: ?>

                        <?php if ($passport && $passport['availability'] === 'available'): ?>
                            <dl class="passport-facts">
                                <div><dt>Passport no.</dt><dd><?= h($passportMasked ?: '—') ?></dd></div>
                                <div><dt>Issuing country</dt><dd><?= h($passport['issuing_country'] ?: '—') ?></dd></div>
                                <div><dt>Issued</dt><dd><?= !empty($passport['issue_date']) ? h(date('M d, Y', strtotime((string)$passport['issue_date']))) : '—' ?></dd></div>
                                <div><dt>Expires</dt><dd><?= !empty($passport['expiry_date']) ? h(date('M d, Y', strtotime((string)$passport['expiry_date']))) : '—' ?></dd></div>
                            </dl>
                            <?php if ($passportExpSoon): ?>
                                <div class="pp-warn"><i class="fa-solid fa-triangle-exclamation"></i> Your passport expires within 6 months of the program end date. Many host countries require at least 6 months of validity, so consider renewing it.</div>
                            <?php endif; ?>
                            <?php if (!empty($passport['file_path'])): ?>
                                <a class="view-file" style="margin:0 0 14px;" href="dashboard.php?page=<?= h($page) ?>&download_type=passport" target="_blank" rel="noopener"><i class="fa-solid fa-eye"></i> View passport copy</a>
                            <?php endif; ?>
                        <?php elseif ($passport): ?>
                            <p style="color:var(--text-muted); margin:0 0 14px;">
                                You told us your passport is still being processed<?= !empty($passport['expected_release_date']) ? ', expected on <strong>' . h(date('M d, Y', strtotime((string)$passport['expected_release_date']))) . '</strong>' : '' ?>.
                                Update this section once you receive it.
                            </p>
                        <?php else: ?>
                            <p style="color:var(--text-muted); margin:0 0 14px;">Let the office know whether you already have a valid passport or are still waiting for one. The same passport record is used for all your applications.</p>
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
