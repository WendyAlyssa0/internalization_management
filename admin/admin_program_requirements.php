<?php
require_once __DIR__ . '/admin_staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth_middleware.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
requireAdmin();

$pdo = db();

$limit  = 6; //ows per page (paging runs in the browser)

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

/* CSRF TOKEN */
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

function checkCsrf(): void {
    $sent = $_POST['csrf_token'] ?? '';
    if (!isset($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $sent)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Invalid CSRF token']);
        exit();
    }
}

/* ===================================================
   Page category: this file serves Program Requirements.
   admin_travel_requirements.php defines PR_PAGE_CATEGORY = 'travel'
   and includes this file.
   - Program page -> table program_requirements
   - Travel page  -> table travel_requirements
     (database/migrations/migration_create_travel_requirements.sql)
   Until that migration is run, the Travel page is locked.
   =================================================== */
$pageCategory = (defined('PR_PAGE_CATEGORY') && PR_PAGE_CATEGORY === 'travel') ? 'travel' : 'program';
$isTravel     = $pageCategory === 'travel';
$table        = $isTravel ? 'travel_requirements' : 'program_requirements';

$travelTableReady = false;
try {
    $travelTableReady = (bool)$pdo->query("SHOW TABLES LIKE 'travel_requirements'")->fetchColumn();
} catch (Throwable $e) {
    $travelTableReady = false;
}
$travelLocked = $isTravel && !$travelTableReady;

/* Older installs tagged travel rows inside program_requirements with
   requirement_category = 'travel'. Keep those off the Program page. */
$categoryReady = false;
if (!$isTravel) {
    try {
        $categoryReady = (bool)$pdo->query("SHOW COLUMNS FROM program_requirements LIKE 'requirement_category'")->fetchColumn();
    } catch (Throwable $e) {
        $categoryReady = false;
    }
}
$scopeSql  = $categoryReady ? " AND COALESCE(requirement_category, 'program') = 'program'" : '';
$scopeArgs = [];

/* Program category column on the programs table (e.g. Outbound, Inbound,
   Exchange). Uses the first of these columns that exists; if none does,
   the Category column and filter are hidden. */
$programCategoryCol = null;
foreach (['category', 'program_category', 'program_type', 'type'] as $candidate) {
    try {
        if ($pdo->query("SHOW COLUMNS FROM programs LIKE " . $pdo->quote($candidate))->fetchColumn()) {
            $programCategoryCol = $candidate;
            break;
        }
    } catch (Throwable $e) {
        break;
    }
}
$programCategorySel = $programCategoryCol ? "p.`{$programCategoryCol}`" : "NULL";

/* Every write on the Travel page needs the migration */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $travelLocked) {
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'message' => 'Run database/migrations/migration_create_travel_requirements.sql first.']);
    exit();
}

/* A Campus Coordinator changes only the requirements of their own campus's programs */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && adminCampusId() > 0) {
    $campusPrograms = array_map('intval', (array)($_POST['program_ids'] ?? ($_POST['program_id'] ?? [])));
    foreach (['program_requirement_id', 'id'] as $campusKey) {
        if ((int)($_POST[$campusKey] ?? 0) <= 0) continue;
        $campusRow = $pdo->prepare("SELECT program_id FROM {$table} WHERE id = ?");
        $campusRow->execute([(int)$_POST[$campusKey]]);
        $campusPrograms[] = (int)$campusRow->fetchColumn();
    }
    foreach ($campusPrograms as $campusProgram) adminCampusStop($pdo, 'program', $campusProgram);
}

/* ===================================================
   AJAX ENDPOINT (switch when a requirement is submitted)
   submit_with_application = 1: uploaded with the application (e.g. letter of intent)
   submit_with_application = 0: uploaded on the Documents page after approval
   =================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_application_stage') {
    header('Content-Type: application/json');
    checkCsrf();

    $programRequirementId = (int)($_POST['program_requirement_id'] ?? 0);
    $withApplication = ($_POST['submit_with_application'] ?? '') === '1' ? 1 : 0;
    if ($programRequirementId <= 0) {
        echo json_encode(['ok' => false, 'message' => 'Requirement not found.']);
        exit();
    }
    /* Travel requirements are for approved applicants only: never collected with the application */
    if ($isTravel) {
        echo json_encode(['ok' => false, 'message' => 'Travel requirements are only collected from approved applicants.']);
        exit();
    }
    try {
        $stmt = $pdo->prepare("UPDATE {$table} SET submit_with_application = ? WHERE id = ?" . $scopeSql);
        $stmt->execute(array_merge([$withApplication, $programRequirementId], $scopeArgs));
        if ($stmt->rowCount() === 0) {
            $exists = $pdo->prepare("SELECT 1 FROM {$table} WHERE id = ?" . $scopeSql);
            $exists->execute(array_merge([$programRequirementId], $scopeArgs));
            if (!$exists->fetchColumn()) {
                echo json_encode(['ok' => false, 'message' => 'Requirement not found on this page.']);
                exit();
            }
        }
        echo json_encode(['ok' => true, 'message' => $withApplication
            ? 'Applicants will now submit this with their application.'
            : 'Applicants will now submit this after approval.']);
    } catch (PDOException $e) {
        error_log($e->getMessage());
        echo json_encode(['ok' => false, 'message' => 'Database error. Please try again.']);
    }
    exit();
}

/* ===================================================
   Forms library: active downloadable forms that can be linked to a requirement.
   Applicants download the linked form, complete/sign it and upload the signed PDF.
   Program page needs program_requirements.form_id (database/migrations/migration_add_requirement_form_link.sql);
   travel_requirements is created with form_id.
   =================================================== */
$formLinkReady = false;
try {
    $formLinkReady = !$travelLocked && (bool)$pdo->query("SHOW COLUMNS FROM {$table} LIKE 'form_id'")->fetchColumn();
} catch (Throwable $e) {
    $formLinkReady = false;
}
$libraryForms = [];
if ($formLinkReady) {
    $libraryForms = $pdo->query("
        SELECT id, form_name FROM forms
        WHERE status = 'active' AND form_type = 'downloadable' AND file_path LIKE 'uploads/forms/%'
        ORDER BY form_name
    ")->fetchAll(PDO::FETCH_KEY_PAIR);
}

/* ===================================================
   AJAX ENDPOINT (link / unlink a form from the Forms library)
   =================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'set_form') {
    header('Content-Type: application/json');
    checkCsrf();

    $programRequirementId = (int)($_POST['program_requirement_id'] ?? 0);
    $formId = (int)($_POST['form_id'] ?? 0);
    if (!$formLinkReady) {
        echo json_encode(['ok' => false, 'message' => 'Run database/migrations/migration_add_requirement_form_link.sql first.']);
        exit();
    }
    if ($programRequirementId <= 0 || ($formId > 0 && !isset($libraryForms[$formId]))) {
        echo json_encode(['ok' => false, 'message' => 'Choose a valid requirement and form.']);
        exit();
    }
    try {
        $exists = $pdo->prepare("SELECT 1 FROM {$table} WHERE id = ?" . $scopeSql);
        $exists->execute(array_merge([$programRequirementId], $scopeArgs));
        if (!$exists->fetchColumn()) {
            echo json_encode(['ok' => false, 'message' => 'Requirement not found on this page.']);
            exit();
        }
        $stmt = $pdo->prepare("UPDATE {$table} SET form_id = ? WHERE id = ?" . $scopeSql);
        $stmt->execute(array_merge([$formId ?: null, $programRequirementId], $scopeArgs));
        echo json_encode(['ok' => true, 'message' => $formId
            ? 'Applicants will download "' . $libraryForms[$formId] . '" for this requirement.'
            : 'Form unlinked from this requirement.']);
    } catch (PDOException $e) {
        error_log($e->getMessage());
        echo json_encode(['ok' => false, 'message' => 'Database error. Please try again.']);
    }
    exit();
}

/* ===================================================
   Template file helpers (used by Upload and by Assign)
   =================================================== */
/* Validates and stores an uploaded PDF template. Returns ['ok'=>true,'path'=>..,'file'=>..] or ['ok'=>false,'message'=>..] */
function saveTemplateUpload(array $file): array {
    if (!isset($file['error'], $file['tmp_name'], $file['size'])) {
        return ['ok' => false, 'message' => 'Choose a file to upload.'];
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'message' => ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE)
            ? 'The file exceeds the 10 MB upload limit.' : 'The file could not be uploaded. Please try again.'];
    }
    if ($file['size'] <= 0 || $file['size'] > 10 * 1024 * 1024 || !is_uploaded_file($file['tmp_name'])) {
        return ['ok' => false, 'message' => 'Choose a valid file no larger than 10 MB.'];
    }
    $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if ($mimeType !== 'application/pdf') {
        return ['ok' => false, 'message' => 'Only PDF files are allowed.'];
    }
    $dir = __DIR__ . '/../uploads/requirement_templates';
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        error_log('Unable to create the requirement template upload directory.');
        return ['ok' => false, 'message' => 'The upload location is unavailable. Please try again.'];
    }
    $base = pathinfo((string)($file['name'] ?? ''), PATHINFO_FILENAME);
    $base = preg_replace('/[^A-Za-z0-9 ._-]+/', '', $base);
    $base = trim((string)preg_replace('/[\s_]+/', '_', (string)$base), '._-');
    $base = substr($base, 0, 60) ?: 'template';
    $filename = $base . '_' . bin2hex(random_bytes(4)) . '.pdf';
    $destination = $dir . DIRECTORY_SEPARATOR . $filename;
    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        return ['ok' => false, 'message' => 'The file could not be saved. Please try again.'];
    }
    return ['ok' => true, 'path' => 'uploads/requirement_templates/' . $filename, 'file' => $destination];
}

/* Deletes a template file only when no other assignment still uses it
   (one upload can be shared by Student / Faculty / Non-teaching rows). */
function deleteTemplateIfUnused(PDO $pdo, string $table, $path): void {
    if (!is_string($path) || strpos($path, 'uploads/requirement_templates/') !== 0) return;
    $still = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE template_path = ?");
    $still->execute([$path]);
    if ((int)$still->fetchColumn() > 0) return;
    $f = __DIR__ . '/../uploads/requirement_templates/' . basename($path);
    if (is_file($f) && !@unlink($f)) error_log('Unable to remove an unused requirement template: ' . $f);
}

/* ===================================================
   AJAX ENDPOINT (upload requirement file)
   =================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload_file') {
    header('Content-Type: application/json');
    checkCsrf();

    $programRequirementId = (int)($_POST['program_requirement_id'] ?? 0);
    $file = $_FILES['requirement_file'] ?? null;

    if ($programRequirementId <= 0 || !$file || !isset($file['error'], $file['tmp_name'], $file['size'])) {
        echo json_encode(['ok' => false, 'message' => 'Choose a requirement and a file to upload.']);
        exit();
    }

    $requirementStmt = $pdo->prepare("SELECT template_path FROM {$table} WHERE id = ?" . $scopeSql);
    $requirementStmt->execute(array_merge([$programRequirementId], $scopeArgs));
    $oldFilePath = $requirementStmt->fetchColumn();
    if ($oldFilePath === false) {
        echo json_encode(['ok' => false, 'message' => 'The selected program requirement was not found.']);
        exit();
    }

    $saved = saveTemplateUpload($file);
    if (!$saved['ok']) {
        echo json_encode(['ok' => false, 'message' => $saved['message']]);
        exit();
    }

    try {
        $updateStmt = $pdo->prepare("UPDATE {$table} SET template_path = ? WHERE id = ?" . $scopeSql);
        $updateStmt->execute(array_merge([$saved['path'], $programRequirementId], $scopeArgs));
    } catch (PDOException $e) {
        @unlink($saved['file']);
        error_log('admin_program_requirements.php upload error: ' . $e->getMessage());
        echo json_encode(['ok' => false, 'message' => 'The requirement file could not be saved. Please try again.']);
        exit();
    }

    deleteTemplateIfUnused($pdo, $table, $oldFilePath);

    echo json_encode(['ok' => true, 'message' => 'Requirement file uploaded successfully.']);
    exit();
}

/* ===================================================
   AJAX ENDPOINT (remove an assigned requirement)
   Refused when applicants have already uploaded it, so their files and
   checklists are never left pointing at a requirement that no longer exists.
   =================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'remove') {
    header('Content-Type: application/json');
    checkCsrf();

    $programRequirementId = (int)($_POST['program_requirement_id'] ?? 0);
    if ($programRequirementId <= 0) {
        echo json_encode(['ok' => false, 'message' => 'Requirement not found.']);
        exit();
    }
    try {
        $find = $pdo->prepare("SELECT template_path FROM {$table} WHERE id = ?" . $scopeSql);
        $find->execute(array_merge([$programRequirementId], $scopeArgs));
        $templatePath = $find->fetchColumn();
        if ($templatePath === false) {
            echo json_encode(['ok' => false, 'message' => 'Requirement not found on this page.']);
            exit();
        }

        /* Uploads that point at this assignment */
        $hasSourceCol = (bool)$pdo->query("SHOW COLUMNS FROM user_documents LIKE 'requirement_source'")->fetchColumn();
        if ($hasSourceCol) {
            $uploads = $pdo->prepare("SELECT COUNT(*) FROM user_documents WHERE requirement_id = ? AND COALESCE(requirement_source, 'program') = ?");
            $uploads->execute([$programRequirementId, $isTravel ? 'travel' : 'program']);
        } else {
            $uploads = $pdo->prepare("SELECT COUNT(*) FROM user_documents WHERE requirement_id = ?");
            $uploads->execute([$programRequirementId]);
        }
        $uploadCount = (int)$uploads->fetchColumn();
        if ($uploadCount > 0) {
            echo json_encode(['ok' => false, 'message' => $uploadCount . ' applicant upload(s) already use this requirement, so it cannot be removed. Mark it optional instead, or remove those uploads first.']);
            exit();
        }

        $del = $pdo->prepare("DELETE FROM {$table} WHERE id = ?" . $scopeSql);
        $del->execute(array_merge([$programRequirementId], $scopeArgs));

        /* Remove its template file too, unless another applicant type still uses it */
        deleteTemplateIfUnused($pdo, $table, $templatePath);
        echo json_encode(['ok' => true, 'message' => 'Requirement removed from this program.']);
    } catch (PDOException $e) {
        error_log('admin_program_requirements.php remove error: ' . $e->getMessage());
        echo json_encode(['ok' => false, 'message' => $e->getCode() === '23000'
            ? 'Other records still use this requirement, so it cannot be removed.'
            : 'Database error. Please try again.']);
    }
    exit();
}

/* ===================================================
   AJAX ENDPOINT (add requirement)
   =================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add') {
    header('Content-Type: application/json');
    checkCsrf();

    /* One or many programs: program_ids[] (also accepts the old single program_id) */
    $programIds = $_POST['program_ids'] ?? ($_POST['program_id'] ?? []);
    $programIds = array_values(array_unique(array_filter(array_map('intval', (array)$programIds), static fn($v) => $v > 0)));
    if ($programIds) {
        $inP = implode(',', array_fill(0, count($programIds), '?'));
        $validP = $pdo->prepare("SELECT id FROM programs WHERE id IN ($inP)");
        $validP->execute($programIds);
        $programIds = array_map('intval', $validP->fetchAll(PDO::FETCH_COLUMN));
    }
    $pickedRequirement = (string)($_POST['requirement_id'] ?? '');   // an id, or "new"
    $requirementTitle  = trim((string)preg_replace('/\s+/', ' ', (string)($_POST['requirement_title'] ?? '')));
    if ($pickedRequirement !== 'new' && (int)$pickedRequirement > 0) {
        $titleStmt = $pdo->prepare("SELECT requirement_name FROM requirements WHERE id = ?");
        $titleStmt->execute([(int)$pickedRequirement]);
        $requirementTitle = trim((string)($titleStmt->fetchColumn() ?: ''));
    }
    $applicantTypes    = $_POST['applicant_types'] ?? []; 
    $is_required       = isset($_POST['is_required']) ? 1 : 0;
    $withApplication   = isset($_POST['submit_with_application']) ? 1 : 0;
    $formId            = (int)($_POST['form_id'] ?? 0);
    $category          = $pageCategory; // fixed by the page, never taken from the request

    /* Travel requirements are for approved applicants only */
    if ($category === 'travel') {
        $withApplication = 0;
    }
    if (!$programIds || $requirementTitle === '' || empty($applicantTypes) || !is_array($applicantTypes)) {
        echo json_encode(['ok' => false, 'message' => 'Choose at least one program, a requirement title, and at least one applicant type.']);
        exit();
    }
    if (mb_strlen($requirementTitle) > 150) {
        echo json_encode(['ok' => false, 'message' => 'Keep the requirement title under 150 characters.']);
        exit();
    }
    $templateFile = $_FILES['template_file'] ?? null;
    $hasTemplateFile = $templateFile && ($templateFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    if ($formId > 0 && !isset($libraryForms[$formId])) {
        echo json_encode(['ok' => false, 'message' => 'The selected form is not available.']);
        exit();
    }

    $validTypes = ['student', 'faculty', 'non-teaching'];
    $insertedCount = 0;
    $skippedCount = 0;

    /* Reuse the master-list entry with the same title, or create it */
    try {
        $findReq = $pdo->prepare("SELECT id FROM requirements WHERE LOWER(TRIM(requirement_name)) = LOWER(?) LIMIT 1");
        $findReq->execute([$requirementTitle]);
        $requirement_id = (int)($findReq->fetchColumn() ?: 0);
        if ($requirement_id <= 0) {
            $pdo->prepare("INSERT INTO requirements (requirement_name) VALUES (?)")->execute([$requirementTitle]);
            $requirement_id = (int)$pdo->lastInsertId();
        }
    } catch (PDOException $e) {
        error_log('admin_program_requirements.php create requirement: ' . $e->getMessage());
        echo json_encode(['ok' => false, 'message' => 'Could not save the requirement title. Please try again.']);
        exit();
    }

    /* Optional template uploaded in the same window: stored once, shared by every applicant type */
    $templatePathNew = null;
    $templateSaved = null;
    if ($hasTemplateFile) {
        $templateSaved = saveTemplateUpload($templateFile);
        if (!$templateSaved['ok']) {
            echo json_encode(['ok' => false, 'message' => $templateSaved['message']]);
            exit();
        }
        $templatePathNew = $templateSaved['path'];
    }

    try {
        /* Each page checks duplicates in its own table, so the same document
           can be both a program requirement and a travel requirement. */
        $check = $pdo->prepare("SELECT id FROM {$table} WHERE program_id = ? AND requirement_id = ? AND applicant_type = ?" . $scopeSql);
        $columns = ['program_id', 'requirement_id', 'applicant_type', 'is_required'];
        if (!$isTravel) $columns[] = 'submit_with_application';
        if ($formLinkReady) $columns[] = 'form_id';
        if ($categoryReady) $columns[] = 'requirement_category';
        if ($templatePathNew !== null) $columns[] = 'template_path';
        $insert = $pdo->prepare(
            "INSERT INTO {$table} (" . implode(', ', $columns) . ") VALUES ("
            . implode(', ', array_fill(0, count($columns), '?')) . ")"
        );

        foreach ($programIds as $program_id) {
            foreach ($applicantTypes as $type) {
                $type = strtolower(trim((string)$type));
                if (!in_array($type, $validTypes, true)) continue;

                $check->execute(array_merge([$program_id, $requirement_id, $type], $scopeArgs));
                if ($check->fetch()) {
                    $skippedCount++;
                } else {
                    $values = [$program_id, $requirement_id, $type, $is_required];
                    if (!$isTravel) $values[] = $withApplication;
                    if ($formLinkReady) $values[] = $formId ?: null;
                    if ($categoryReady) $values[] = 'program';
                    if ($templatePathNew !== null) $values[] = $templatePathNew;
                    $insert->execute($values);
                    $insertedCount++;
                }
            }
        }

        if ($insertedCount === 0 && $templateSaved) @unlink($templateSaved['file']); // nothing used it
        if ($insertedCount === 0) {
            echo json_encode(['ok' => false, 'message' => 'This requirement is already assigned to the chosen program(s) and applicant type(s).']);
        } else {
            $msg = '"' . $requirementTitle . '" assigned to ' . count($programIds) . ' program(s): ' . $insertedCount . ' new assignment(s).';
            if ($skippedCount > 0) $msg .= " $skippedCount skipped (already assigned).";
            echo json_encode(['ok' => true, 'message' => $msg]);
        }
    } catch (PDOException $e) {
        error_log($e->getMessage());
        if ($templateSaved && $insertedCount === 0) @unlink($templateSaved['file']);
        $msg = $e->getCode() === '23000'
            ? 'This requirement is already assigned to this program for that applicant type.'
            : 'Database error. Please try again.';
        echo json_encode(['ok' => false, 'message' => $msg]);
    }
    exit();
}

/* Readable template name from its stored path.
   New uploads: "Letter_of_Intent_1a2b3c4d.pdf" -> "Letter of Intent.pdf".
   Older uploads were saved as random hex, so they show "<requirement> template.pdf". */
function templateDisplayName(string $path, string $requirementName): string {
    $base = basename(str_replace('\\', '/', $path));
    if (preg_match('/^(.+)_[a-f0-9]{8}\.(pdf)$/i', $base, $m)) {
        return str_replace('_', ' ', $m[1]) . '.' . strtolower($m[2]);
    }
    if (preg_match('/^[a-f0-9]{32}\.(pdf)$/i', $base, $m)) {
        return trim($requirementName) . ' template.' . strtolower($m[1]);
    }
    return $base;
}

/* Fetch Programs & Requirements */
$programs = $pdo->query("SELECT p.id, p.program_name, {$programCategorySel} AS program_category FROM programs p WHERE 1 = 1" . adminProgramSql('p') . " ORDER BY p.program_name")->fetchAll(PDO::FETCH_ASSOC);
$masterRequirements = $pdo->query("SELECT id, requirement_name FROM requirements ORDER BY requirement_name")->fetchAll(PDO::FETCH_ASSOC);

/* Assignments for this page only. Filters and paging run in the browser,
   so they work however the dashboard router builds the page URL. */
$requirements = [];
if (!$travelLocked) {
$stmt = $pdo->prepare("
    SELECT pr.id, p.program_name, {$programCategorySel} AS program_category, r.requirement_name, pr.applicant_type, pr.is_required,
           " . ($isTravel ? '0 AS submit_with_application' : 'pr.submit_with_application') . ",
           pr.template_path, pr.created_at,
           " . ($formLinkReady ? 'pr.form_id' : 'NULL AS form_id') . "
    FROM {$table} pr
    INNER JOIN programs p ON pr.program_id = p.id
    INNER JOIN requirements r ON pr.requirement_id = r.id
    WHERE 1 = 1" . ($categoryReady ? " AND COALESCE(pr.requirement_category, 'program') = 'program'" : '') . adminProgramSql('p') . "
    ORDER BY pr.created_at DESC
");
$stmt->execute();
$requirements = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/* Categories for the filter: every category a program has, sorted */
$programCategories = [];
if ($programCategoryCol) {
    foreach ($programs as $program) {
        $c = trim((string)($program['program_category'] ?? ''));
        if ($c !== '') $programCategories[strtolower($c)] = ucwords($c);
    }
    ksort($programCategories);
}
$showCategory = $programCategoryCol !== null;

/* Page copy */
$pageCopy = [
    'program' => [
        'label' => 'Program Requirements',
        'icon'  => 'fa-file-lines',
        'sub'   => 'Assign documents from your master list to individual programs, choose who submits them and when, and attach the template applicants download.',
        'modal' => 'Assign Program Requirement',
        'empty' => 'No program requirements assigned yet',
        'when'  => 'With the application (e.g. letter of intent). Leave unchecked to collect it after approval.',
    ],
    'travel' => [
        'label' => 'Travel Requirements',
        'icon'  => 'fa-plane-departure',
        'sub'   => 'Documents approved applicants need before they travel, such as a passport, visa, travel insurance or medical clearance. Only approved applicants see these. Assign them per program and applicant type, and attach any template applicants download.',
        'modal' => 'Assign Travel Requirement',
        'empty' => 'No travel requirements assigned yet',
        'when'  => 'With the application (e.g. a passport copy). Leave unchecked to collect it after approval, before departure.',
    ],
];
$copy = $pageCopy[$pageCategory];
?>

<link rel="stylesheet" href="../asset/css/admin/admin_users_base.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

<link rel="stylesheet" href="../asset/css/admin/admin_program_requirements.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/admin_program_requirements.css') ?>">

<div class="content pp-page apps-page">

    <?= adminBanner(adminCount(count($requirements ?? []), 'requirement'), $isTravel ? ['Travel', 'requirements'] : ['Program', 'requirements'], $isTravel ? 'What approved participants send before they travel.' : 'What applicants need to send for each program.') ?>

    <div class="apps-toolbar">
        <div class="search-wrap">
            <i class="fa fa-search"></i>
            <input type="text" id="searchInput" placeholder="Search by program / mobility program / requirement" aria-label="Search requirements">
        </div>
        <?php if (!$travelLocked): ?>
        <button class="apps-btn" id="openModalBtn" type="button">
            <i class="fa fa-plus"></i> <?= $isTravel ? 'Assign Travel Requirement' : 'Assign Requirement' ?>
        </button>
        <?php endif; ?>
    </div>

    <div class="apps-filter">
        <?php if ($showCategory): ?>
        <select class="pp-select" id="programCategoryFilter" aria-label="Mobility program">
            <option value="">All Mobility Programs</option>
            <?php foreach ($programCategories as $catKey => $catLabel): ?>
                <option value="<?= h($catKey) ?>"><?= h($catLabel) ?></option>
            <?php endforeach; ?>
            <option value="__none">No category</option>
        </select>
        <?php endif; ?>
        <select class="pp-select" id="typeFilter" aria-label="Applicant type">
            <option value="">All Applicant Types</option>
            <option value="student">Student</option>
            <option value="faculty">Faculty</option>
            <option value="non-teaching">Non-teaching</option>
        </select>
        <select class="pp-select" id="requiredFilter" aria-label="Required or optional">
            <option value="">All Statuses</option>
            <option value="required">Required</option>
            <option value="optional">Optional</option>
        </select>
    </div>

    <div class="table-card">
        <table>
            <thead>
                <tr>
                    <th>Requirement</th>
                    <th>Program</th>
                    <?php if ($showCategory): ?><th class="is-more">Mobility Program</th><?php endif; ?>
                    <th>Applicant Type</th>
                    <th>Status</th>
                    <th class="is-more">Template</th>
                    <th class="is-more">Created</th>
                    <th class="actions-cell">Actions</th>
                </tr>
            </thead>
            <tbody id="tableBody">
                <?php if (!empty($requirements)): ?>
                    <?php foreach ($requirements as $row): ?>
                        <?php
                            $typeKey     = strtolower($row['applicant_type']);
                            $requiredKey = $row['is_required'] ? 'required' : 'optional';
                            $withApp     = !empty($row['submit_with_application']);
                            $hasTpl      = !empty($row['template_path']);
                            $reqName     = (string)$row['requirement_name'];
                            $progCat     = trim((string)($row['program_category'] ?? ''));
                        ?>
                        <tr data-name="<?= h(strtolower($row['program_name'] . ' ' . $reqName . ' ' . $progCat)) ?>"
                            data-type="<?= h($typeKey) ?>"
                            data-required="<?= h($requiredKey) ?>"
                            data-program-category="<?= h($progCat !== '' ? strtolower($progCat) : '__none') ?>">
                            <td>
                                <div class="name-cell">
                                    <div class="name-icon"><i class="fa-solid <?= h($copy['icon']) ?>"></i></div>
                                    <div><strong><?= h($reqName) ?></strong></div>
                                </div>
                            </td>
                            <td><span style="font-weight:600; color:var(--brand-900);"><?= h($row['program_name']) ?></span></td>
                            <?php if ($showCategory): ?>
                            <td>
                                <?= $progCat !== ''
                                    ? '<span class="pill is-gold"><i class="fa-solid fa-tag"></i> ' . h(ucwords($progCat)) . '</span>'
                                    : '<span class="muted">None</span>' ?>
                            </td>
                            <?php endif; ?>
                            <td><span class="pill is-blue"><?= h(ucwords($row['applicant_type'])) ?></span></td>
                            <td>
                                <?= $row['is_required']
                                    ? '<span class="status-badge is-required">Required</span>'
                                    : '<span class="status-badge is-inactive">Optional</span>' ?>
                                <?php if ($isTravel): ?>
                                <div class="stage-line">
                                    <span class="pill is-green"><i class="fa-solid fa-user-check"></i> Approved applicants only</span>
                                </div>
                                <?php else: ?>
                                <div class="stage-line"><?= $withApp ? 'With application' : 'After approval' ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="tpl-cell">
                                <?php if (!$isTravel): ?>
                                <button type="button" class="stage-toggle" data-id="<?= (int)$row['id'] ?>" data-next="<?= $withApp ? '0' : '1' ?>">
                                    <i class="fa-solid fa-arrow-right-arrow-left" aria-hidden="true"></i> <?= $withApp ? 'Ask for it after approval' : 'Ask for it with the application' ?>
                                </button>
                                <?php endif; ?>
                                <form class="requirement-file-form" enctype="multipart/form-data">
                                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                    <input type="hidden" name="action" value="upload_file">
                                    <input type="hidden" name="program_requirement_id" value="<?= (int)$row['id'] ?>">
                                    <div class="tpl-row">
                                        <?php if ($hasTpl): ?>
                                            <a class="action-btn view-btn" href="../<?= h($row['template_path']) ?>" target="_blank" rel="noopener"
                                               title="View current template" aria-label="View template for <?= h($reqName) ?>"><i class="fa fa-eye"></i></a>
                                        <?php endif; ?>
                                        <label class="action-btn upload-btn upload-trigger <?= $hasTpl ? 'is-replace' : '' ?>"
                                               title="<?= $hasTpl ? 'Replace template' : 'Upload template' ?>">
                                            <i class="fa-solid <?= $hasTpl ? 'fa-arrow-rotate-right' : 'fa-upload' ?>"></i>
                                            <input class="requirement-file-input" type="file" name="requirement_file" accept=".pdf,application/pdf" required
                                                   aria-label="<?= $hasTpl ? 'Replace' : 'Upload' ?> template for <?= h($reqName) ?>">
                                        </label>
                                        <?php if ($hasTpl): ?>
                                            <?php $tplName = templateDisplayName((string)$row['template_path'], $reqName); ?>
                                            <a class="tpl-name" href="../<?= h($row['template_path']) ?>" target="_blank" rel="noopener"
                                               title="<?= h($tplName) ?>"><i class="fa-regular fa-file-pdf"></i> <?= h($tplName) ?></a>
                                        <?php else: ?>
                                            <span class="tpl-name is-empty">No template</span>
                                        <?php endif; ?>
                                    </div>
                                    <span class="tpl-hint">PDF only (max 10 MB). Choosing a file uploads it.</span>
                                </form>
                                <?php if ($formLinkReady): ?>
                                    <div class="form-link">
                                        <label for="form-link-<?= (int)$row['id'] ?>">Or use a library form</label>
                                        <select class="form-link-select pp-select" id="form-link-<?= (int)$row['id'] ?>" data-id="<?= (int)$row['id'] ?>">
                                            <option value="0">No linked form</option>
                                            <?php foreach ($libraryForms as $fid => $fname): ?>
                                                <option value="<?= (int)$fid ?>" <?= (int)$row['form_id'] === (int)$fid ? 'selected' : '' ?>><?= h($fname) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <?php if ($hasTpl && !empty($row['form_id'])): ?>
                                            <span class="tpl-hint">The uploaded template is used first.</span>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td style="white-space:nowrap;"><?= date('M d, Y', strtotime($row['created_at'])) ?></td>
                            <td class="actions-cell">
                                <div class="actions">
                                    <button type="button" class="action-btn delete-btn remove-req-btn"
                                            data-id="<?= (int)$row['id'] ?>"
                                            data-label="<?= h($reqName . ' (' . $row['program_name'] . ', ' . ucwords($row['applicant_type']) . ')') ?>"
                                            title="Remove requirement" aria-label="Remove <?= h($reqName) ?> from <?= h($row['program_name']) ?>">
                                        <i class="fa fa-trash"></i>
                                    </button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                <tr id="emptyRow" style="display:none;">
                    <td colspan="<?= $showCategory ? 8 : 7 ?>">
                        <div class="empty-state">
                            <div class="empty-state-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                                    <path d="M14 2v6h6"/><path d="M9 15h6"/><path d="M9 11h6"/>
                                </svg>
                            </div>
                            <h3 id="emptyTitle"></h3>
                            <p id="emptyText"></p>
                        </div>
                    </td>
                </tr>
            </tbody>
        </table>

        <div class="pagination">
            <span id="pageInfo"></span>
            <div class="pages" id="pageButtons"></div>
        </div>
    </div>
</div>

<!-- ASSIGN REQUIREMENT MODAL -->
<div id="prAssignModal" class="modal-backdrop pp-modal" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
    <div class="modal-box">
        <div class="modal-header">
            <div>
                <h3 id="modalTitle"><?= h($copy['modal']) ?></h3>
                <p>Choose a program, name the requirement and attach its template.</p>
            </div>
            <button type="button" class="modal-close" data-pr-close aria-label="Close"><i class="fa fa-times"></i></button>
        </div>

        <div class="modal-body">
            <form id="addForm" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                <input type="hidden" name="action" value="add">

                <div class="form-section-title">Assignment Details</div>
                <div class="form-grid">
                    <div class="form-group col-12">
                        <label for="requirementTitleInput">Requirement title <span class="required">*</span></label>
                        <input type="text" name="requirement_title" id="requirementTitleInput" maxlength="150" required
                               autocomplete="off" placeholder="Type the requirement, e.g. Letter of Intent">
                        <p class="form-instructions">If a requirement with this name already exists it is reused; otherwise it is added to the master list. Picking a template below fills this in from the file name.</p>
                    </div>

                    <div class="form-group col-12">
                        <label>Programs <span class="required">*</span> <small id="programCount" style="font-weight:500;color:#64748b;">(none selected)</small></label>
                        <div class="program-picker">
                            <div class="program-picker-head">
                                <input type="text" id="programSearch" placeholder="Search programs…" autocomplete="off" aria-label="Search programs">
                                <label class="program-all"><input type="checkbox" id="programAll"> Select all shown</label>
                            </div>
                            <div class="program-list" id="programList">
                                <?php foreach ($programs as $program): ?>
                                    <?php $optCat = trim((string)($program['program_category'] ?? '')); ?>
                                    <label class="program-item" data-search="<?= h(strtolower($program['program_name'] . ' ' . $optCat)) ?>">
                                        <input type="checkbox" name="program_ids[]" value="<?= (int)$program['id'] ?>">
                                        <span><?= h($program['program_name']) ?></span>
                                        <?php if ($optCat !== ''): ?><small><?= h(ucwords($optCat)) ?></small><?php endif; ?>
                                    </label>
                                <?php endforeach; ?>
                                <?php if (!$programs): ?><p class="program-empty">No programs yet.</p><?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <div class="form-group col-12">
                        <label for="templateFileInput">Template file (PDF, optional)</label>
                        <input type="file" name="template_file" id="templateFileInput" accept=".pdf,application/pdf">
                        <p class="form-instructions">The form applicants download, fill in and upload back. Max 10 MB.</p>
                    </div>

                    <div class="form-group col-12">
                        <label>Applicant Types <span class="required">*</span></label>
                        <div class="checkbox-grid">
                            <label class="checkbox-label">
                                <input type="checkbox" name="applicant_types[]" value="student" checked>
                                Student
                            </label>
                            <label class="checkbox-label">
                                <input type="checkbox" name="applicant_types[]" value="faculty">
                                Faculty
                            </label>
                            <label class="checkbox-label">
                                <input type="checkbox" name="applicant_types[]" value="non-teaching">
                                Non-teaching
                            </label>
                        </div>
                    </div>

                    <div class="form-group col-12">
                        <label>Mandatory?</label>
                        <label class="check-card">
                            <input type="checkbox" name="is_required" checked>
                            <span>Yes, this requirement is mandatory</span>
                        </label>
                    </div>

                    <div class="form-group col-12">
                        <label>When is it submitted?</label>
                        <?php if ($isTravel): ?>
                        <p class="form-instructions">
                            <i class="fa-solid fa-user-check"></i>
                            Only approved applicants see travel requirements. They upload them on the Documents page after approval.
                        </p>
                        <?php else: ?>
                        <label class="check-card">
                            <input type="checkbox" name="submit_with_application">
                            <span><?= h($copy['when']) ?></span>
                        </label>
                        <?php endif; ?>
                    </div>

                    <?php if ($formLinkReady): ?>
                        <div class="form-group col-12">
                            <label>Form / template (optional)</label>
                            <select name="form_id">
                                <option value="0">None (upload a template later, or none needed)</option>
                                <?php foreach ($libraryForms as $fid => $fname): ?>
                                    <option value="<?= (int)$fid ?>"><?= h($fname) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="form-instructions">
                                Applicants download this form, complete and sign it, then upload the signed PDF.
                                <a href="?page=forms">Manage Forms library</a>
                            </p>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="form-actions">
                    <button type="button" class="btn-cancel" data-pr-close>Cancel</button>
                    <button type="submit" class="btn-submit">
                        <i class="fa fa-floppy-disk"></i> Save Assignment
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
window.PROGRAM_REQUIREMENTS_DATA = {
    PAGE_COPY: <?= json_encode($copy, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    LOCKED: <?= $travelLocked ? 'true' : 'false' ?>,
    PAGE_SIZE: <?= (int)$limit ?>,
    csrfToken: <?= json_encode($csrfToken) ?>,
};
</script>
<script src="../asset/js/admin/admin_program_requirements.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/admin_program_requirements.js') ?>"></script>