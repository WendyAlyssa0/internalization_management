<?php
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only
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
   travel_requirements.php defines PR_PAGE_CATEGORY = 'travel'
   and includes this file.
   - Program page -> table program_requirements
   - Travel page  -> table travel_requirements
     (config/migration_create_travel_requirements.sql)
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
    echo json_encode(['ok' => false, 'message' => 'Run config/migration_create_travel_requirements.sql first.']);
    exit();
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
   Program page needs program_requirements.form_id (config/migration_add_requirement_form_link.sql);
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
        echo json_encode(['ok' => false, 'message' => 'Run config/migration_add_requirement_form_link.sql first.']);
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
        error_log('program_requirements.php upload error: ' . $e->getMessage());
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
        error_log('program_requirements.php remove error: ' . $e->getMessage());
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
        error_log('program_requirements.php create requirement: ' . $e->getMessage());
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
$programs = $pdo->query("SELECT p.id, p.program_name, {$programCategorySel} AS program_category FROM programs p ORDER BY p.program_name")->fetchAll(PDO::FETCH_ASSOC);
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
    WHERE 1 = 1" . ($categoryReady ? " AND COALESCE(pr.requirement_category, 'program') = 'program'" : '') . "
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

<link rel="stylesheet" href="../asset/css/users.css">
<link href="https://fonts.googleapis.com/css2?family=Oswald:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

<style>
/* ============================================================
   Shared admin look (same as Partners): navy / blue / gold.
   Scoped to .pp-page so the page's own stylesheet is untouched.
   ============================================================ */
.pp-page, .pp-modal {
    --brand-900: #0c1f4a; --brand-800: #17306b; --blue-700: #1d3f93;
    --gold: #f0b429; --gold-deep: #b98512;
    --gradient-primary: linear-gradient(135deg, #2f62c9, #1d3f93);
    --gradient-primary-hover: linear-gradient(135deg, #2755b5, #17306b);
    --tint: #eef3fc; --focus-ring: rgba(29, 63, 147, .22);
    --bg: #f7f9fc; --line: #e2e8f0; --muted: #64748b; --soft: #475569; --ink: #0f172a;
    --shadow-sm: 0 1px 2px rgba(12,31,74,.06);
    --shadow-md: 0 4px 6px -1px rgba(12,31,74,.10), 0 2px 4px -1px rgba(12,31,74,.06);
}
/* .container (dashboard.css) already pads the page and offsets the top bar */
.pp-page { margin: 0 !important; padding: 0 !important; min-height: 0 !important; background: transparent !important; border: 0 !important; box-shadow: none !important; max-width: none !important; color: var(--ink); }

/* Header */
.pp-page .pp-head { display: flex; flex-direction: column; align-items: flex-start; gap: 12px; margin: 0 0 22px; }
.pp-page .pp-head-title { font-family: var(--font, 'Oswald', sans-serif); font-size: 26px; font-weight: 600; line-height: 1.15; color: var(--brand-900); margin: 0; }
.pp-page .pp-head-title::after { content: ''; display: block; width: 44px; height: 4px; border-radius: 4px; margin-top: 10px; background: linear-gradient(90deg, var(--gold), var(--gold-deep)); }
.pp-page .pp-head-sub { margin: 0; max-width: 720px; font-size: 13.5px; line-height: 1.5; color: var(--muted); }

/* Toolbar */
.pp-page .toolbar { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 20px; }
.pp-page .search-wrap { flex: 1; min-width: 240px; display: flex; align-items: center; gap: 10px; height: 44px; padding: 0 18px; background: #fff; border: 1px solid var(--line); border-radius: 999px; box-shadow: var(--shadow-sm); transition: border-color .2s, box-shadow .2s; }
.pp-page .search-wrap:focus-within { border-color: var(--blue-700); box-shadow: 0 0 0 3px var(--focus-ring); }
.pp-page .search-wrap i { color: var(--muted); font-size: .9rem; }
.pp-page .search-wrap input { flex: 1; border: none; outline: none; background: transparent; font: inherit; font-size: .9rem; color: var(--ink); }
.pp-page .pp-select {
    height: 44px; min-width: 170px; padding: 0 36px 0 14px; font: inherit; font-size: .875rem; color: var(--ink);
    border: 1px solid var(--line); border-radius: 12px; background-color: #fff; cursor: pointer; box-shadow: var(--shadow-sm);
    appearance: none; -webkit-appearance: none;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%23475569' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E");
    background-repeat: no-repeat; background-position: right 12px center;
}
.pp-page .pp-select:focus { outline: none; border-color: var(--blue-700); box-shadow: 0 0 0 3px var(--focus-ring); }
.pp-page .pp-create { display: inline-flex; align-items: center; gap: 7px; height: 44px; padding: 0 20px; border: none; border-radius: 12px; background: var(--gradient-primary); color: #fff; font: inherit; font-size: .875rem; font-weight: 600; cursor: pointer; white-space: nowrap; box-shadow: 0 6px 14px -6px rgba(29,63,147,.45); transition: background .2s, transform .2s; }
.pp-page .pp-create:hover { background: var(--gradient-primary-hover); transform: translateY(-1px); }

/* Table card */
.pp-page .table-card { background: #fff; border: 1px solid var(--line); border-radius: 16px; overflow: hidden; box-shadow: var(--shadow-md); }
.pp-page .table-card table { width: 100%; border-collapse: collapse; font-size: .875rem; }
.pp-page .table-card thead { background: var(--bg); border-bottom: 2px solid var(--gold); }
.pp-page .table-card thead th { padding: 16px 20px; text-align: left; font-size: .75rem; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; color: var(--brand-800); white-space: nowrap; }
.pp-page .table-card tbody tr { border-bottom: 1px solid var(--line); transition: background .2s; }
.pp-page .table-card tbody tr:last-child { border-bottom: none; }
.pp-page .table-card tbody tr:hover { background: var(--tint); }
.pp-page .table-card tbody td { padding: 16px 20px; color: var(--soft); vertical-align: middle; }

/* Name cell with icon tile */
.pp-page .name-cell { display: flex; align-items: center; gap: 12px; }
.pp-page .name-icon { width: 38px; height: 38px; flex-shrink: 0; border-radius: 8px; display: flex; align-items: center; justify-content: center; background: var(--tint); color: var(--blue-700); font-size: .95rem; }
.pp-page .name-icon.is-online { background: #ecfdf5; color: #047857; }
.pp-page .name-cell strong { display: block; font-size: .875rem; font-weight: 600; color: var(--brand-900); line-height: 1.35; }
.pp-page .name-cell small { display: block; font-size: .75rem; color: var(--muted); margin-top: 2px; }

/* Pills and badges */
.pp-page .pill { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px; font-size: .74rem; font-weight: 600; white-space: nowrap; background: #f1f5f9; color: var(--soft); }
.pp-page .pill.is-blue  { background: var(--tint); color: var(--blue-700); }
.pp-page .pill.is-green { background: #ecfdf5; color: #047857; }
.pp-page .pill.is-gold  { background: #fdf6e3; color: var(--gold-deep); }
.pp-page .status-badge { display: inline-flex; align-items: center; gap: 6px; padding: 4px 12px; border-radius: 999px; font-size: .76rem; font-weight: 600; white-space: nowrap; }
.pp-page .status-badge::before { content: ''; width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
.pp-page .status-badge.is-active   { background: #dcfce7; color: #15803d; }
.pp-page .status-badge.is-inactive { background: #f1f5f9; color: #64748b; }
.pp-page .status-badge.is-required { background: var(--tint); color: var(--blue-700); }
.pp-page .muted { color: #94a3b8; }

/* Actions: 34px bordered buttons, coloured on hover */
.pp-page .actions-cell { width: 1%; white-space: nowrap; }
.pp-page .actions { display: flex; flex-wrap: nowrap; align-items: center; gap: 6px; }
.pp-page .action-btn {
    position: relative; width: 34px; height: 34px; padding: 0; flex-shrink: 0;
    display: inline-flex; align-items: center; justify-content: center;
    border-radius: 8px; border: 1px solid var(--line); background: #fff;
    color: var(--muted); font-size: .85rem; line-height: 1; cursor: pointer; text-decoration: none;
    transition: background .15s, color .15s, border-color .15s;
}
.pp-page .action-btn i { pointer-events: none; }
.pp-page .action-btn:focus-visible, .pp-page .action-btn:focus-within { outline: 3px solid var(--focus-ring); outline-offset: 2px; }
.pp-page .action-btn:disabled { opacity: .5; cursor: wait; }
.pp-page .view-btn:hover     { background: var(--tint); color: var(--blue-700); border-color: #c7d6f3; }
.pp-page .edit-btn:hover     { background: #fdf6e3; color: var(--gold-deep); border-color: #f6dd9f; }
.pp-page .delete-btn:hover   { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
.pp-page .upload-btn         { background: var(--gradient-primary); color: #fff; border-color: transparent; }
.pp-page .upload-btn:hover   { background: var(--gradient-primary-hover); color: #fff; }
.pp-page .upload-btn.is-replace { background: #fff; color: var(--blue-700); border-color: #c7d6f3; }
.pp-page .upload-btn.is-replace:hover { background: var(--tint); }
.pp-page .upload-btn input[type="file"] { position: absolute; width: 1px; height: 1px; opacity: 0; overflow: hidden; clip: rect(0 0 0 0); }
.pp-page .link-btn { display: inline-flex; align-items: center; gap: 6px; height: 34px; padding: 0 12px; border-radius: 8px; background: #fdf6e3; color: var(--gold-deep); border: 1px solid #f6dd9f; font-size: .78rem; font-weight: 600; text-decoration: none; white-space: nowrap; transition: background .15s; }
.pp-page .link-btn:hover { background: #fbe7b0; }

/* Empty state */
.pp-page .empty-state { text-align: center; padding: 56px 24px; }
.pp-page .empty-state-icon { width: 72px; height: 72px; margin: 0 auto 16px; border-radius: 50%; display: flex; align-items: center; justify-content: center; background: var(--tint); color: var(--blue-700); box-shadow: 0 0 0 6px #fdf3d6; }
.pp-page .empty-state-icon svg { width: 34px; height: 34px; }
.pp-page .empty-state h3 { margin: 0 0 6px; font-size: 1.05rem; color: var(--brand-900); }
.pp-page .empty-state p { margin: 0; font-size: .875rem; color: var(--muted); }

/* Pagination */
.pp-page .pagination { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; padding: 16px 20px; background: #fff; border-top: 1px solid var(--line); }
.pp-page .pagination > span { font-size: .85rem; color: var(--muted); }
.pp-page .pages { display: flex; align-items: center; gap: 6px; }
.pp-page .pages a, .pp-page .pages button { min-width: 34px; height: 34px; padding: 0 8px; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; border: 1px solid transparent; background: transparent; color: var(--soft); font: inherit; font-size: .85rem; font-weight: 500; text-decoration: none; cursor: pointer; transition: all .2s; }
.pp-page .pages a:hover:not(.active) { background: var(--tint); border-color: var(--line); color: var(--blue-700); }
.pp-page .pages a.active { background: var(--gradient-primary); color: #fff; border-color: var(--blue-700); }
.pp-page .pages .page-arrow { border-color: var(--line); background: #fff; }
.pp-page .pages button:disabled { opacity: .35; cursor: not-allowed; }

/* Toast */
.toast { position: fixed; bottom: 28px; right: 28px; z-index: 2000; display: flex; align-items: center; gap: 10px; min-width: 260px; max-width: 380px; padding: 14px 20px; border-radius: 12px; border-left: 4px solid #f0b429; font-size: .875rem; font-weight: 500; color: #fff; box-shadow: 0 10px 15px -3px rgba(12,31,74,.12), 0 4px 6px -2px rgba(12,31,74,.06); transform: translateY(12px); opacity: 0; pointer-events: none; transition: opacity .25s ease, transform .25s ease; }
.toast--show { opacity: 1; transform: translateY(0); }
.toast--success { background: #0c1f4a; }
.toast--error   { background: #b91c1c; border-left-color: #fecaca; }

/* Modal touches (brand header + buttons) */
.pp-modal .modal-box { border-radius: 24px; overflow: hidden; }
.pp-modal .modal-header h3 { color: var(--brand-900); }
.pp-modal .modal-icon { background: var(--gradient-primary); color: #fff; box-shadow: 0 0 0 3px #fbe7b0; }
.pp-modal .form-section-title { color: var(--brand-800); border-bottom: 2px solid var(--gold); padding-bottom: 6px; }
.pp-modal .btn-confirm, .pp-modal .btn-submit { background: var(--gradient-primary); border: none; color: #fff; }
.pp-modal .btn-confirm:hover, .pp-modal .btn-submit:hover { background: var(--gradient-primary-hover); }
.pp-modal a { color: var(--blue-700); }

@media (max-width: 900px) {
    .pp-page .table-card { overflow-x: auto; }
    .pp-page .table-card table { min-width: 960px; }
}
@media (max-width: 640px) {
    .pp-page .toolbar { flex-direction: column; align-items: stretch; }
    .pp-page .pp-select, .pp-page .pp-create { width: 100%; justify-content: center; }
    .pp-page .pagination { flex-direction: column; }
}

.pp-page .empty-state code { padding: 2px 6px; border-radius: 6px; background: var(--bg); border: 1px solid var(--line); font-size: .8rem; color: var(--brand-900); }

/* ---------- Program Requirements specifics ---------- */
.pp-page .stage-line { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin-top: 8px; font-size: .75rem; color: var(--soft); }
.pp-page .stage-toggle { display: inline-flex; align-items: center; gap: 5px; padding: 3px 10px; border-radius: 999px; border: 1px dashed #c7d6f3; background: #fff; color: var(--blue-700); font: inherit; font-size: .72rem; font-weight: 600; cursor: pointer; transition: background .15s, border-color .15s; }
.pp-page .stage-toggle:hover { background: var(--tint); border-style: solid; }
.pp-page .stage-toggle:disabled { opacity: .5; cursor: wait; }
.pp-page .tpl-cell { min-width: 260px; }
.pp-page .tpl-row { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.pp-page .tpl-name { font-size: .78rem; font-weight: 600; color: var(--brand-900); }
.pp-page .tpl-name.is-empty { color: #94a3b8; font-weight: 500; }
.pp-page a.tpl-name { display: inline-block; max-width: 200px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; vertical-align: middle; text-decoration: none; }
.pp-page a.tpl-name:hover { color: var(--blue-700); text-decoration: underline; }
.pp-page a.tpl-name i { color: #b91c1c; margin-right: 3px; }
.pp-page .tpl-hint { display: block; font-size: .7rem; color: #94a3b8; margin-top: 6px; }
.pp-page .requirement-file-form { margin: 0; }
.pp-page .form-link { margin-top: 10px; }
.pp-page .form-link label { display: block; font-size: .7rem; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; color: var(--brand-800); margin-bottom: 4px; }
.pp-page .form-link .pp-select { height: 34px; min-width: 0; width: 100%; max-width: 240px; font-size: .8rem; border-radius: 8px; box-shadow: none; padding-left: 10px; }
.pp-modal .checkbox-grid { display: flex; flex-wrap: wrap; gap: 10px; padding: 0; border: 0; background: none; }
.pp-modal .checkbox-label { display: flex; align-items: center; gap: 8px; padding: 8px 14px; border: 1px solid var(--line); border-radius: 999px; background: #fff; font-size: .875rem; color: #334155; cursor: pointer; font-weight: 500; margin: 0; }
.pp-modal .checkbox-label:has(input:checked) { border-color: var(--blue-700); background: var(--tint); color: var(--blue-700); }
.pp-modal .checkbox-label input[type="checkbox"], .pp-modal .check-card input[type="checkbox"] { -webkit-appearance: checkbox !important; appearance: checkbox !important; width: 16px !important; height: 16px !important; margin: 0; cursor: pointer; accent-color: #1d3f93; }
.pp-modal .check-card { display: flex; align-items: center; gap: 10px; padding: 10px 12px; border: 1px solid var(--line); border-radius: 12px; cursor: pointer; background: #fff; transition: border-color .15s, background .15s; }
.pp-modal .check-card:has(input:checked) { border-color: var(--blue-700); background: var(--tint); }
.pp-modal .check-card span { font-size: .875rem; color: var(--soft); }
.pp-modal .program-picker { border: 1px solid var(--line); border-radius: 12px; background: #fff; overflow: hidden; }
.pp-modal .program-picker-head { display: flex; align-items: center; gap: 10px; padding: 8px 10px; border-bottom: 1px solid var(--line); background: var(--bg); }
.pp-modal .program-picker-head input[type="text"] { flex: 1; min-width: 0; height: 34px; padding: 0 10px; border: 1px solid var(--line); border-radius: 8px; font: inherit; font-size: .85rem; background: #fff; }
.pp-modal .program-all { display: flex; align-items: center; gap: 6px; margin: 0; font-size: .8rem; font-weight: 600; color: var(--blue-700); white-space: nowrap; cursor: pointer; }
.pp-modal .program-list { max-height: 220px; overflow-y: auto; padding: 6px; }
.pp-modal .program-item { display: flex; align-items: center; gap: 10px; margin: 0; padding: 8px 10px; border-radius: 8px; cursor: pointer; font-size: .875rem; font-weight: 500; color: #334155; }
.pp-modal .program-item:hover { background: var(--tint); }
.pp-modal .program-item:has(input:checked) { background: var(--tint); color: var(--blue-700); }
.pp-modal .program-item small { margin-left: auto; font-size: .72rem; color: var(--gold-deep); background: #fdf6e3; padding: 2px 8px; border-radius: 999px; }
.pp-modal .program-item[hidden] { display: none; }
.pp-modal .program-empty { margin: 8px; font-size: .85rem; color: var(--muted); }
.pp-modal .program-picker input[type="checkbox"] { -webkit-appearance: checkbox !important; appearance: checkbox !important; width: 16px !important; height: 16px !important; margin: 0; flex-shrink: 0; accent-color: #1d3f93; }
</style>

<div class="content pp-page apps-page">

    <header class="pp-head">
        <h2 class="pp-head-title"><?= h($copy['label']) ?></h2>
        <p class="pp-head-sub"><?= h($copy['sub']) ?></p>
    </header>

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
                    <?php if ($showCategory): ?><th>Mobility Program</th><?php endif; ?>
                    <th>Applicant Type</th>
                    <th>Status</th>
                    <th>Template</th>
                    <th>Created</th>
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
                                <div class="stage-line">
                                    <span><?= $withApp ? '<i class="fa-solid fa-paper-plane"></i> With application' : '<i class="fa-solid fa-lock-open"></i> After approval' ?></span>
                                    <button type="button" class="stage-toggle"
                                            data-id="<?= (int)$row['id'] ?>" data-next="<?= $withApp ? '0' : '1' ?>"
                                            title="<?= $withApp ? 'Collect this after approval instead' : 'Ask for this with the application instead' ?>">
                                        <i class="fa-solid fa-arrow-right-arrow-left"></i> <?= $withApp ? 'After approval' : 'With application' ?>
                                    </button>
                                </div>
                                <?php endif; ?>
                            </td>
                            <td class="tpl-cell">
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
(function () {
    /* ---------- Filters and paging (all in the browser) ---------- */
    var PAGE_COPY      = <?= json_encode($copy, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var LOCKED         = <?= $travelLocked ? 'true' : 'false' ?>;
    var PAGE_SIZE      = <?= (int)$limit ?>;

    var searchInput    = document.getElementById('searchInput');
    var typeFilter     = document.getElementById('typeFilter');
    var requiredFilter = document.getElementById('requiredFilter');
    var categoryFilter = document.getElementById('programCategoryFilter');
    var rows           = Array.prototype.slice.call(document.querySelectorAll('#tableBody tr[data-name]'));
    var emptyRow       = document.getElementById('emptyRow');
    var pageInfo       = document.getElementById('pageInfo');
    var pageButtons    = document.getElementById('pageButtons');

    var currentPage = 1;

    function render() {
        var search   = searchInput.value.toLowerCase();
        var type     = typeFilter.value.toLowerCase();
        var required = requiredFilter.value.toLowerCase();
        var progCat  = categoryFilter ? categoryFilter.value : '';

        var matches = rows.filter(function (row) {
            return (!search   || (row.dataset.name || '').includes(search)) &&
                   (!progCat  || row.dataset.programCategory === progCat) &&
                   (!type     || row.dataset.type === type) &&
                   (!required || row.dataset.required === required);
        });

        var totalPages = Math.max(1, Math.ceil(matches.length / PAGE_SIZE));
        if (currentPage > totalPages) currentPage = totalPages;
        var first = (currentPage - 1) * PAGE_SIZE;
        var visible = matches.slice(first, first + PAGE_SIZE);

        rows.forEach(function (row) { row.style.display = visible.indexOf(row) !== -1 ? '' : 'none'; });

        /* Empty state */
        if (matches.length === 0) {
            var title = document.getElementById('emptyTitle');
            var text  = document.getElementById('emptyText');
            if (LOCKED) {
                title.textContent = 'Travel requirements need their database table';
                text.innerHTML = 'Run <code>config/migration_create_travel_requirements.sql</code>, then reload this page.';
            } else if (rows.length > 0) {
                title.textContent = 'No matches';
                text.textContent = 'Try a different search or filter.';
            } else {
                title.textContent = PAGE_COPY.empty;
                text.textContent = 'Click "Assign Requirement" to attach documents to a program.';
            }
            emptyRow.style.display = '';
        } else {
            emptyRow.style.display = 'none';
        }

        /* Pagination */
        pageInfo.textContent = 'Showing ' + visible.length + ' of ' + matches.length +
            ' requirement' + (matches.length === 1 ? '' : 's');
        pageButtons.innerHTML = '';
        function addButton(label, page, opts) {
            var b = document.createElement('button');
            b.type = 'button';
            b.innerHTML = label;
            if (opts.arrow) b.className = 'page-arrow';
            if (opts.active) b.className = (b.className + ' active').trim();
            if (opts.aria) b.setAttribute('aria-label', opts.aria);
            if (opts.disabled) b.disabled = true;
            else b.addEventListener('click', function () { currentPage = page; render(); });
            pageButtons.appendChild(b);
        }
        addButton('<i class="fa fa-angle-left"></i>', currentPage - 1, { arrow: true, aria: 'Previous page', disabled: currentPage <= 1 });
        for (var i = 1; i <= totalPages; i++) addButton(String(i), i, { active: i === currentPage });
        addButton('<i class="fa fa-angle-right"></i>', currentPage + 1, { arrow: true, aria: 'Next page', disabled: currentPage >= totalPages });
    }

    function refilter() { currentPage = 1; render(); }
    if (searchInput)    searchInput.addEventListener('input',  refilter);
    if (typeFilter)     typeFilter.addEventListener('change', refilter);
    if (requiredFilter) requiredFilter.addEventListener('change', refilter);
    if (categoryFilter) categoryFilter.addEventListener('change', refilter);

    /* ---------- Modal ---------- */
    var modal     = document.getElementById('prAssignModal');
    var openBtn   = document.getElementById('openModalBtn');
    var form      = document.getElementById('addForm');

    function openModal()  { modal.classList.add('open');    document.body.style.overflow = 'hidden'; }
    function closeModal() { modal.classList.remove('open'); document.body.style.overflow = ''; }

    /* Bound directly (no global onclick) so other dashboard scripts that define
       their own closeModal() can't take over these buttons. */
    modal.querySelectorAll('[data-pr-close]').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            closeModal();
        });
    });
    modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });

    if (openBtn) openBtn.addEventListener('click', function () {
        form.reset();
        titleAuto = true;
        if (programSearch) programSearch.value = '';
        filterPrograms();
        openModal();
    });

    /* ---------- Programs checklist: search, select all, count ---------- */
    var programSearch = document.getElementById('programSearch');
    var programAll    = document.getElementById('programAll');
    var programItems  = Array.prototype.slice.call(document.querySelectorAll('#programList .program-item'));
    var programCount  = document.getElementById('programCount');
    function shownPrograms() { return programItems.filter(function (i) { return !i.hidden; }); }
    function updateProgramCount() {
        var n = programItems.filter(function (i) { return i.querySelector('input').checked; }).length;
        if (programCount) programCount.textContent = n ? '(' + n + ' selected)' : '(none selected)';
        var shown = shownPrograms();
        if (programAll) {
            var c = shown.filter(function (i) { return i.querySelector('input').checked; }).length;
            programAll.checked = shown.length > 0 && c === shown.length;
            programAll.indeterminate = c > 0 && c < shown.length;
        }
    }
    function filterPrograms() {
        var q = programSearch ? programSearch.value.trim().toLowerCase() : '';
        programItems.forEach(function (i) { i.hidden = q !== '' && (i.dataset.search || '').indexOf(q) === -1; });
        updateProgramCount();
    }
    if (programSearch) programSearch.addEventListener('input', filterPrograms);
    if (programAll) programAll.addEventListener('change', function () {
        shownPrograms().forEach(function (i) { i.querySelector('input').checked = programAll.checked; });
        updateProgramCount();
    });
    programItems.forEach(function (i) { i.querySelector('input').addEventListener('change', updateProgramCount); });



    /* Title from the picked file: "Letter_of-Intent (final).pdf" -> "Letter of Intent (final)" */
    var tplInput   = document.getElementById('templateFileInput');
    var titleInput = document.getElementById('requirementTitleInput');
    var titleAuto  = true; // stays true until the admin types their own title
    if (titleInput) titleInput.addEventListener('input', function () { titleAuto = titleInput.value.trim() === ''; });
    if (tplInput) tplInput.addEventListener('change', function () {
        var f = tplInput.files && tplInput.files[0];
        if (!f) return;
        if (!/\.pdf$/i.test(f.name) || (f.type && f.type !== 'application/pdf')) {
            showToast('error', 'Only PDF files are allowed.'); tplInput.value = ''; return;
        }
        if (f.size > 10 * 1024 * 1024) {
            showToast('error', 'The file exceeds the 10 MB upload limit.'); tplInput.value = ''; return;
        }
        if (titleAuto || !titleInput.value.trim()) {
            titleInput.value = f.name.replace(/\.pdf$/i, '').replace(/[_-]+/g, ' ').replace(/\s+/g, ' ').trim();
            titleAuto = true;
        }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && modal.classList.contains('open')) closeModal();
    });

    /* ---------- Add Requirement ---------- */
    form.addEventListener('submit', function (e) {
        e.preventDefault();

        if (!form.querySelectorAll('input[name="program_ids[]"]:checked').length) {
            showToast('error', 'Please select at least one Program.');
            return;
        }
        /* Client-side validation for at least one checkbox */
        var checkedTypes = form.querySelectorAll('input[name="applicant_types[]"]:checked');
        if (checkedTypes.length === 0) {
            showToast('error', 'Please select at least one Applicant Type.');
            return;
        }

        var btn = form.querySelector('[type="submit"]');
        var original = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Saving...';

        fetch('', { method: 'POST', body: new FormData(form) })
            .then(async function (res) {
                var text = await res.text();
                try { return JSON.parse(text); }
                catch (e) { throw new Error('Invalid server response'); }
            })
            .then(function (data) {
                showToast(data.ok ? 'success' : 'error', data.message);
                if (data.ok) {
                    closeModal();
                    setTimeout(function () { location.reload(); }, 1200);
                }
            })
            .catch(function (err) {
                console.error(err);
                showToast('error', 'Server error. Please try again.');
            })
            .finally(function () {
                btn.disabled = false;
                btn.innerHTML = original;
            });
    });

    /* ---------- Template Upload ---------- */
    document.querySelectorAll('.requirement-file-form').forEach(function (form) {
        var input = form.querySelector('.requirement-file-input');
        if (input) input.addEventListener('change', function () {
            if (!input.files.length) return;
            var picked = input.files[0];
            if (!/\.pdf$/i.test(picked.name) || (picked.type && picked.type !== 'application/pdf')) {
                showToast('error', 'Only PDF files are allowed.');
                input.value = '';
                return;
            }
            if (picked.size > 10 * 1024 * 1024) {
                showToast('error', 'The file exceeds the 10 MB upload limit.');
                input.value = '';
                return;
            }
            if (form.requestSubmit) form.requestSubmit(); else form.dispatchEvent(new Event('submit', { cancelable: true }));
        });
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            var button = this.querySelector('.upload-trigger');
            var icon = button.querySelector('i');
            var originalIcon = icon.className;
            button.style.pointerEvents = 'none';
            icon.className = 'fa fa-spinner fa-spin';

            fetch('', { method: 'POST', body: new FormData(this) })
                .then(async function (response) {
                    var text = await response.text();
                    try { return JSON.parse(text); }
                    catch (e) { throw new Error('Invalid server response'); }
                })
                .then(function (data) {
                    showToast(data.ok ? 'success' : 'error', data.message);
                    if (data.ok) setTimeout(function () { location.reload(); }, 900);
                })
                .catch(function (error) {
                    console.error(error);
                    showToast('error', 'The file could not be uploaded. Please try again.');
                })
                .finally(function () {
                    button.style.pointerEvents = '';
                    icon.className = originalIcon;
                    if (input) input.value = '';
                });
        });
    });

    /* ---------- With application / after approval ---------- */
    document.querySelectorAll('.stage-toggle').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var fd = new FormData();
            fd.append('action', 'toggle_application_stage');
            fd.append('csrf_token', <?= json_encode($csrfToken) ?>);
            fd.append('program_requirement_id', btn.dataset.id);
            fd.append('submit_with_application', btn.dataset.next);
            btn.disabled = true;
            fetch('', { method: 'POST', body: fd })
                .then(async function (res) {
                    var text = await res.text();
                    try { return JSON.parse(text); }
                    catch (e) { throw new Error('Invalid server response'); }
                })
                .then(function (data) {
                    showToast(data.ok ? 'success' : 'error', data.message);
                    if (data.ok) setTimeout(function () { location.reload(); }, 900);
                })
                .catch(function () { showToast('error', 'Server error. Please try again.'); })
                .finally(function () { btn.disabled = false; });
        });
    });

    /* ---------- Link a form from the Forms library ---------- */
    document.querySelectorAll('.form-link-select').forEach(function (sel) {
        sel.addEventListener('change', function () {
            var fd = new FormData();
            fd.append('action', 'set_form');
            fd.append('csrf_token', <?= json_encode($csrfToken) ?>);
            fd.append('program_requirement_id', sel.dataset.id);
            fd.append('form_id', sel.value);
            sel.disabled = true;
            fetch('', { method: 'POST', body: fd })
                .then(async function (res) {
                    var text = await res.text();
                    try { return JSON.parse(text); }
                    catch (e) { throw new Error('Invalid server response'); }
                })
                .then(function (data) { showToast(data.ok ? 'success' : 'error', data.message); })
                .catch(function () { showToast('error', 'Server error. Please try again.'); })
                .finally(function () { sel.disabled = false; });
        });
    });

    /* ---------- Remove an assigned requirement ---------- */
    document.querySelectorAll('.remove-req-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (!confirm('Remove "' + btn.dataset.label + '"?\n\nApplicants will no longer be asked for it. Its template file is deleted too.')) return;
            var fd = new FormData();
            fd.append('action', 'remove');
            fd.append('csrf_token', <?= json_encode($csrfToken) ?>);
            fd.append('program_requirement_id', btn.dataset.id);
            btn.disabled = true;
            fetch('', { method: 'POST', body: fd })
                .then(async function (res) {
                    var text = await res.text();
                    try { return JSON.parse(text); }
                    catch (e) { throw new Error('Invalid server response'); }
                })
                .then(function (data) {
                    showToast(data.ok ? 'success' : 'error', data.message);
                    if (data.ok) setTimeout(function () { location.reload(); }, 900);
                    else btn.disabled = false;
                })
                .catch(function () { showToast('error', 'Server error. Please try again.'); btn.disabled = false; });
        });
    });

    /* ---------- Toast ---------- */
    window.showToast = function (type, message) {
        var existing = document.querySelector('.toast');
        if (existing) existing.remove();

        var toast = document.createElement('div');
        toast.className = 'toast toast--' + type;
        toast.innerHTML = '<i class="fa fa-' + (type === 'success' ? 'check-circle' : 'exclamation-circle') + '"></i><span></span>';
        toast.querySelector('span').textContent = message;
        document.body.appendChild(toast);

        requestAnimationFrame(function () { toast.classList.add('toast--show'); });
        setTimeout(function () {
            toast.classList.remove('toast--show');
            setTimeout(function () { toast.remove(); }, 300);
        }, 3000);
    };

    render();
})();
</script>