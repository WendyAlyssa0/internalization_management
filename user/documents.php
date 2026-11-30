<?php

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

$user_id = (int)($userId ?? ($_SESSION['user_id'] ?? 0));
$page    = $page ?? 'documents';
$message = '';
$msgType = '';

$csrfToken = $_SESSION['csrf_token'] ?? '';

$allowedMimes = [
    'application/pdf' => 'pdf',
    'image/jpeg'      => 'jpg',
    'image/png'       => 'png',
];
const MAX_FILE_SIZE = 5 * 1024 * 1024;

require_once __DIR__ . '/../config/application_workflow.php';

/* ---------- Load ALL of the applicant's applications; one is "selected" ---------- */
$stmt = $pdo->prepare("
    SELECT a.id, a.program_id, a.status, a.documents_status, a.created_at, p.program_name,
           (SELECT COUNT(*) FROM program_requirements pr
             WHERE pr.program_id = a.program_id AND pr.is_required = 1) AS req_total,
           (SELECT COUNT(DISTINCT ud.requirement_id) FROM user_documents ud
             INNER JOIN program_requirements pr2 ON pr2.id = ud.requirement_id
             WHERE ud.user_id = a.applicant_id AND pr2.program_id = a.program_id AND pr2.is_required = 1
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
/* Step 4 of the workflow: documents open ONLY after the admin approves this application. */
$canUpload = $selectedApp && wfDocumentsUnlocked($applicationStatus);

/* ---------- Handle Upload ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // File larger than post_max_size: PHP drops $_POST and $_FILES entirely
    if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $message = 'File exceeds the server upload limit.';
        $msgType = 'error';

    } elseif (isset($_FILES['document'])) {

        if (!checkCsrf()) {
            $message = 'Your session expired. Please refresh and try again.';
            $msgType = 'error';
        } elseif (!$selectedApp || $requestedAppId !== $selectedAppId) {
            $message = 'Please choose which application these documents belong to.';
            $msgType = 'error';
        } elseif (!$canUpload) {
            $message = 'Documents can only be uploaded after your application has been approved.';
            $msgType = 'error';
        } else {
            $req_id = (int)($_POST['requirement_id'] ?? 0);
            $file   = $_FILES['document'];

            // The requirement must belong to THIS application's program
            $check = $pdo->prepare("SELECT id FROM program_requirements WHERE id = ? AND program_id = ?");
            $check->execute([$req_id, $userProgramId]);
            $validReq = (bool)$check->fetchColumn();

            if (!$validReq) {
                $message = 'That requirement does not belong to this application.';
                $msgType = 'error';
            } elseif ($file['error'] !== UPLOAD_ERR_OK) {
                $message = match ($file['error']) {
                    UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'File exceeds the upload limit.',
                    UPLOAD_ERR_NO_FILE => 'Please select a file.',
                    default => 'Upload failed. Please try again.',
                };
                $msgType = 'error';
            } elseif ($file['size'] <= 0 || $file['size'] > MAX_FILE_SIZE) {
                $message = 'File must be between 1 byte and 5 MB.';
                $msgType = 'error';
            } elseif (!is_uploaded_file($file['tmp_name'])) {
                $message = 'Invalid upload.';
                $msgType = 'error';
            } else {
                $finfo    = new finfo(FILEINFO_MIME_TYPE);
                $mimeType = $finfo->file($file['tmp_name']);

                if (!isset($allowedMimes[$mimeType])) {
                    $message = 'Only PDF, JPG, and PNG are allowed.';
                    $msgType = 'error';
                } else {
                    $uploadDir = __DIR__ . '/../uploads/user_docs/';
                    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
                        error_log('Cannot create upload dir: ' . $uploadDir);
                        $message = 'Upload location unavailable.';
                        $msgType = 'error';
                    } elseif (!is_writable($uploadDir)) {
                        error_log('Upload dir not writable: ' . $uploadDir);
                        $message = 'Upload location is not writable. Please contact the administrator.';
                        $msgType = 'error';
                    } else {
                        $filename     = bin2hex(random_bytes(16)) . '.' . $allowedMimes[$mimeType];
                        $destination  = $uploadDir . $filename;
                        $relativePath = 'uploads/user_docs/' . $filename;

                        if (!move_uploaded_file($file['tmp_name'], $destination)) {
                            $message = 'Could not save the file. Please try again.';
                            $msgType = 'error';
                        } else {
                            try {
                                /* Match this application's own row first; adopt an old row that
                                   was saved before uploads were tied to an application. */
                                $existing = $pdo->prepare("
                                    SELECT id, file_path FROM user_documents
                                    WHERE user_id = ? AND requirement_id = ?
                                      AND (application_id = ? OR application_id IS NULL)
                                    ORDER BY (application_id IS NULL) ASC
                                    LIMIT 1
                                ");
                                $existing->execute([$user_id, $req_id, $selectedAppId]);
                                $existingRow = $existing->fetch(PDO::FETCH_ASSOC);

                                if ($existingRow) {
                                    // A replaced file goes back to "pending" for the admin to re-check
                                    $stmt = $pdo->prepare("UPDATE user_documents SET file_path = ?, application_id = ?, status = 'pending', uploaded_at = NOW() WHERE id = ?");
                                    $stmt->execute([$relativePath, $selectedAppId, $existingRow['id']]);
                                } else {
                                    $stmt = $pdo->prepare("INSERT INTO user_documents (user_id, application_id, requirement_id, file_path, status, uploaded_at) VALUES (?, ?, ?, ?, 'pending', NOW())");
                                    $stmt->execute([$user_id, $selectedAppId, $req_id, $relativePath]);
                                }

                                // Remove the old file after the DB change succeeded
                                $oldPath = $existingRow['file_path'] ?? null;
                                if (is_string($oldPath) && str_starts_with($oldPath, 'uploads/user_docs/') && basename($oldPath) !== $filename) {
                                    $oldFile = __DIR__ . '/../' . $oldPath;
                                    if (is_file($oldFile) && !unlink($oldFile)) {
                                        error_log('Could not delete old doc: ' . $oldFile);
                                    }
                                }

                                $requiredCountStmt = $pdo->prepare("SELECT COUNT(*) FROM program_requirements WHERE program_id = ? AND is_required = 1");
                                $requiredCountStmt->execute([$userProgramId]);
                                $requiredCount = (int)$requiredCountStmt->fetchColumn();

                                $submittedCountStmt = $pdo->prepare("
                                    SELECT COUNT(DISTINCT ud.requirement_id)
                                    FROM user_documents ud
                                    INNER JOIN program_requirements pr ON pr.id = ud.requirement_id
                                    WHERE ud.user_id = ? AND pr.program_id = ? AND pr.is_required = 1
                                      AND (ud.application_id = ? OR ud.application_id IS NULL)
                                      AND COALESCE(ud.status, 'pending') <> 'rejected'
                                ");
                                $submittedCountStmt->execute([$user_id, $userProgramId, $selectedAppId]);
                                $submittedCount = (int)$submittedCountStmt->fetchColumn();

                                // Update THIS application only (not every application to the same program)
                                $documentsStatus = $requiredCount > 0 && $submittedCount >= $requiredCount ? 'complete' : 'incomplete';
                                $statusStmt = $pdo->prepare("UPDATE applications SET documents_status = ? WHERE id = ? AND applicant_id = ?");
                                $statusStmt->execute([$documentsStatus, $selectedAppId, $user_id]);

                                $message = 'Document uploaded successfully!';
                                $msgType = 'success';
                            } catch (PDOException $e) {
                                @unlink($destination);
                                error_log('user_documents upload error: ' . $e->getMessage());
                                $message = 'Database error. Please try again.';
                                $msgType = 'error';
                            }
                        }
                    }
                }
            }
        }
    }
}

/* ---------- Fetch the checklist for the selected application's program ---------- */
$requirements           = [];
$programHasRequirements = false;

/* The checklist is only loaded once the application is approved (or already past approval). */
if ($selectedApp && wfPassedApproval($applicationStatus)) {
    $stmt = $pdo->prepare("
        SELECT
            pr.id,
            pr.is_required,
            pr.requirement_file       AS template_file,
            r.requirement_name,
            r.description,
            ud.file_path              AS uploaded_file,
            ud.uploaded_at,
            COALESCE(ud.status, 'pending') AS review_status
        FROM program_requirements pr
        INNER JOIN requirements r   ON pr.requirement_id = r.id
        LEFT JOIN user_documents ud ON ud.id = (
            SELECT ud2.id FROM user_documents ud2
            WHERE ud2.user_id = ? AND ud2.requirement_id = pr.id
              AND (ud2.application_id = ? OR ud2.application_id IS NULL)
            ORDER BY (ud2.application_id IS NULL) ASC, ud2.uploaded_at DESC
            LIMIT 1
        )
        WHERE pr.program_id = ?
        ORDER BY pr.is_required DESC, r.requirement_name ASC
    ");
    $stmt->execute([$user_id, $selectedAppId, $userProgramId]);
    $requirements           = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $programHasRequirements = count($requirements) > 0;
}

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

/* Progress: required docs that are uploaded and not rejected */
$requiredReqs = array_filter($requirements, static fn(array $r): bool => !empty($r['is_required']));
$totalReqs    = count($requiredReqs);
$uploadedReqs = 0;
foreach ($requiredReqs as $r) {
    if (!empty($r['uploaded_file']) && $r['review_status'] !== 'rejected') $uploadedReqs++;
}
$progressPercent = $totalReqs > 0 ? round(($uploadedReqs / $totalReqs) * 100) : 0;
$stepperDocs     = $selectedApp ? ['done' => $uploadedReqs, 'total' => $totalReqs] : null;
?>
<!-- UI CHANGE: the ~45 lines of inline CSS that lived here moved to asset/css/workflow_ui.css
     (colors, spacing and status palette are all editable from :root there). -->
<link rel="stylesheet" href="../asset/css/approval_stepper.css">
<link rel="stylesheet" href="../asset/css/workflow_ui.css">
<div class="content-card">
    <div class="page-header">
        <div>
            <h2><?= $page === 'forms_requirements' ? 'Forms & Requirements' : 'Upload Documents' ?></h2>
            <p>Documents open after the administrator approves your application.</p>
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
        <!-- UI CHANGE: inline styles removed; uses .empty-state from workflow_ui.css -->
        <div class="empty-state">
            <div class="empty-icon"><i class="fa-solid fa-folder-open" aria-hidden="true"></i></div>
            <h4>No application on file</h4>
            <p>Submit a pre-registration for a program first. Once the administrator approves it, that program's document checklist will appear here.</p>
            <a href="?page=available_programs" class="btn-gold"><i class="fa-solid fa-globe" aria-hidden="true"></i> Browse Programs</a>
        </div>
    <?php else: ?>

        <?php if (count($myApps) > 1): ?>
            <div class="wf-label">Upload documents for</div>
            <nav class="wf-apps" aria-label="Choose application">
                <?php foreach ($myApps as $ma):
                    $maOpen = wfDocumentsUnlocked($ma['status']);
                ?>
                    <a class="wf-app-tab <?= (int)$ma['id'] === $selectedAppId ? 'is-active' : '' ?>"
                       href="?page=<?= h($page) ?>&application=<?= (int)$ma['id'] ?>"
                       <?= (int)$ma['id'] === $selectedAppId ? 'aria-current="true"' : '' ?>>
                        <strong><?= h($ma['program_name'] ?? 'Program') ?></strong>
                        <small>
                            <?= h(wfStatusLabel($ma['status'])) ?>
                            <?php if ($maOpen): ?> · <?= (int)$ma['req_done'] ?>/<?= (int)$ma['req_total'] ?> required<?php endif; ?>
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
                    <?php if ($applicationStatus === 'rejected'): ?>
                        <a class="wf-btn wf-btn-gold" href="?page=available_programs"><i class="fa-solid fa-globe"></i> Browse other programs</a>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php if (wfPassedApproval($applicationStatus) && !$programHasRequirements): ?>
            <!-- Approved, but the program has no requirements configured -->
            <div class="empty-state">
                <div class="empty-icon"><i class="fa-solid fa-list-check" aria-hidden="true"></i></div>
                <h4>No requirements configured</h4>
                <p><?= h($selectedApp['program_name'] ?? 'This program') ?> has no document requirements yet. Please check back later or contact the program coordinator.</p>
            </div>
        <?php elseif (wfPassedApproval($applicationStatus)): ?>

            <div class="requirements-summary">
                <div class="progress-header">
                    <div class="progress-title">Checklist: <?= h($selectedApp['program_name'] ?? 'Your program') ?></div>
                    <div class="progress-text"><?= $uploadedReqs ?> of <?= $totalReqs ?> required uploaded</div>
                </div>
                <div class="progress-bar-bg">
                    <div class="progress-bar-fill" style="width: <?= $progressPercent ?>%;"></div>
                </div>
                <div class="req-pill-grid">
                    <?php foreach ($requirements as $req):
                        $pillDone = !empty($req['uploaded_file']) && $req['review_status'] !== 'rejected';
                    ?>
                        <div class="req-pill <?= $pillDone ? 'completed' : '' ?>">
                            <i class="fa-solid <?= $pillDone ? 'fa-check-circle' : 'fa-circle-notch' ?>"></i>
                            <?= h($req['requirement_name']) ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- UI CHANGE: heading + helper text use shared classes -->
            <h3 id="required-documents" class="section-title">Required Documents for <?= h($selectedApp['program_name'] ?? 'Your Program') ?></h3>
            <p class="section-sub">Upload clear copies (PDF, JPG, or PNG, max 5 MB each). Each file is saved against this application only.</p>

            <div class="checklist-grid">
                <?php foreach ($requirements as $req):
                    $isUploaded = !empty($req['uploaded_file']);
                    $review     = $isUploaded ? (string)$req['review_status'] : 'missing';
                    $itemDone   = $isUploaded && $review !== 'rejected';
                    $chipLabel  = match ($review) {
                        'approved' => 'Verified by admin',
                        'rejected' => 'Rejected. Please upload again',
                        'pending'  => 'Uploaded. Awaiting review',
                        default    => 'Not uploaded',
                    };
                    $chipIcon = match ($review) {
                        'approved' => 'fa-circle-check',
                        'rejected' => 'fa-circle-xmark',
                        'pending'  => 'fa-clock',
                        default    => 'fa-circle',
                    };
                ?>
                    <!-- UI CHANGE: card now shows title + Required/Optional tag + status chip on one row,
                         then description, then file links. State classes: completed / needs-action / is-rejected -->
                    <div class="checklist-item <?= $itemDone ? 'completed' : ($review === 'rejected' ? 'is-rejected' : 'needs-action') ?>">
                        <div class="checklist-icon">
                            <i class="fa-solid <?= $itemDone ? 'fa-check' : ($review === 'rejected' ? 'fa-triangle-exclamation' : 'fa-file-arrow-up') ?>" aria-hidden="true"></i>
                        </div>
                        <div class="checklist-info">
                            <div class="checklist-head">
                                <strong><?= h($req['requirement_name']) ?></strong>
                                <span class="req-tag <?= !empty($req['is_required']) ? 'req-tag--required' : 'req-tag--optional' ?>"><?= !empty($req['is_required']) ? 'Required' : 'Optional' ?></span>
                                <span class="wf-chip <?= h($review) ?>"><i class="fa-solid <?= h($chipIcon) ?>" aria-hidden="true"></i> <?= h($chipLabel) ?></span>
                            </div>
                            <p class="checklist-desc"><?= h($req['description'] ?? 'No description provided.') ?></p>

                            <div class="checklist-meta">
                                <?php if (!empty($req['template_file'])): ?>
                                    <a href="dashboard.php?page=<?= h($page) ?>&download_type=template&id=<?= (int)$req['id'] ?>&application=<?= $selectedAppId ?>" class="view-file">
                                        <i class="fa-solid fa-download" aria-hidden="true"></i> Download template
                                    </a>
                                <?php endif; ?>

                                <?php if ($isUploaded): ?>
                                    <a href="dashboard.php?page=<?= h($page) ?>&download_type=user_doc&req=<?= (int)$req['id'] ?>&application=<?= $selectedAppId ?>" class="view-file" target="_blank" rel="noopener">
                                        <i class="fa-solid fa-eye" aria-hidden="true"></i> View uploaded file
                                    </a>
                                    <?php if (!empty($req['uploaded_at'])): ?>
                                        <span class="uploaded-date"><i class="fa-regular fa-clock" aria-hidden="true"></i> Uploaded <?= h(date('M d, Y g:i A', strtotime($req['uploaded_at']))) ?></span>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="checklist-action">
                            <?php if ($canUpload && $review !== 'approved'): ?>
                                <form method="POST" action="?page=<?= h($page) ?>&application=<?= $selectedAppId ?>" enctype="multipart/form-data" class="upload-form">
                                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                    <input type="hidden" name="application_id" value="<?= $selectedAppId ?>">
                                    <input type="hidden" name="requirement_id" value="<?= (int)$req['id'] ?>">
                                    <label class="upload-btn">
                                        <i class="fa-solid fa-upload upload-icon" aria-hidden="true"></i>
                                        <span class="upload-label"><?= $isUploaded ? 'Replace' : 'Upload' ?></span>
                                        <input type="file" name="document" accept=".pdf,.jpg,.jpeg,.png" onchange="submitUpload(this)" required>
                                    </label>
                                </form>
                                <!-- UI CHANGE: static file-rule hint under the button (text only) -->
                                <span class="upload-hint">PDF, JPG or PNG · max 5 MB</span>
                            <?php elseif ($review === 'approved'): ?>
                                <span class="wf-chip approved"><i class="fa-solid fa-lock" aria-hidden="true"></i> Locked: verified</span>
                            <?php else: ?>
                                <span class="wf-lock-note"><i class="fa-solid fa-lock" aria-hidden="true"></i> Uploads closed</span>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <!-- Submitted / under review / rejected: the checklist is intentionally NOT shown yet -->
            <!-- UI CHANGE: locked state now explains the next steps (static text, no logic) -->
            <div class="empty-state <?= $applicationStatus === 'rejected' ? 'is-danger' : '' ?>" id="required-documents">
                <div class="empty-icon"><i class="fa-solid <?= $applicationStatus === 'rejected' ? 'fa-ban' : 'fa-lock' ?>" aria-hidden="true"></i></div>
                <h4><?= $applicationStatus === 'rejected' ? 'No documents needed' : 'Document checklist is locked' ?></h4>
                <p>
                    <?= $applicationStatus === 'rejected'
                        ? 'This application was not approved, so there is nothing to upload for it.'
                        : 'The checklist for ' . h($selectedApp['program_name'] ?? 'your program') . ' unlocks as soon as the administrator approves your application.' ?>
                </p>
                <?php if ($applicationStatus !== 'rejected'): ?>
                    <ol class="next-steps">
                        <li class="is-now">Administrator reviews your pre-registration</li>
                        <li>You receive the decision in your notifications</li>
                        <li>This program's checklist opens and you upload each file</li>
                    </ol>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<script>
function submitUpload(input) {
    const form = input.closest('form');
    if (!input.files.length) return;

    if (input.files[0].size > 5 * 1024 * 1024) {
        alert('File is larger than 5 MB. Please choose a smaller file.');
        input.value = '';
        return;
    }

    // IMPORTANT: do NOT overwrite btn.innerHTML. The <input type="file"> lives
    // inside the label, so replacing the label's HTML deletes the chosen file
    // and the form is submitted empty. Only change the icon and the text span.
    const btn   = form.querySelector('.upload-btn');
    const icon  = btn.querySelector('.upload-icon');
    const label = btn.querySelector('.upload-label');
    if (icon)  icon.className = 'fa-solid fa-spinner fa-spin upload-icon';
    if (label) label.textContent = 'Uploading…';
    btn.style.pointerEvents = 'none';

    form.submit();
}
</script>