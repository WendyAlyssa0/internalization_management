<?php
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth_middleware.php';
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/role_helpers.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

requireLogin();

$pdo = db();

/* ===================================================
   DOWNLOAD HANDLER — available to any logged-in user
   =================================================== */
if (isset($_GET['download_id'])) {
    $formId = (int)$_GET['download_id'];
    $stmt = $pdo->prepare("SELECT file_path FROM forms WHERE id = ?");
    $stmt->execute([$formId]);
    $relativePath = $stmt->fetchColumn();

    if (!is_string($relativePath) || !str_starts_with($relativePath, 'uploads/forms/')) {
        http_response_code(404);
        exit('Form not found.');
    }

    $uploadsRoot = realpath(__DIR__ . '/../uploads');
    $fullPath    = realpath(__DIR__ . '/../' . $relativePath);

    if (
        $uploadsRoot === false ||
        $fullPath === false ||
        !str_starts_with($fullPath, $uploadsRoot . DIRECTORY_SEPARATOR) ||
        !is_file($fullPath)
    ) {
        http_response_code(404);
        exit('Form not found.');
    }

    $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($fullPath) ?: 'application/octet-stream';
    $filename = str_replace('"', '', basename($fullPath));

    /* dashboard.php has already buffered its HTML (doctype, sidebar, top bar);
       discard it so only the file is sent */
    while (ob_get_level() > 0) { ob_end_clean(); }

    header('Content-Type: ' . $mimeType);
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . filesize($fullPath));
    readfile($fullPath);
    exit;
}

/* ===================================================
   STAFF-ONLY from this point
   =================================================== */
if (!canManagePrograms()) {
    http_response_code(403);
    exit('Forbidden — you do not have permission to manage forms.');
}

/* ===================================================
   PAGINATION
   =================================================== */
$limit  = 10;
$page   = isset($_GET['p']) ? max(1, (int)$_GET['p']) : 1;
$offset = ($page - 1) * $limit;

/* ===================================================
   CSRF TOKEN
   =================================================== */
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

function checkCsrf(): void
{
    $sent = $_POST['csrf_token'] ?? '';
    if (!isset($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)$sent)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Invalid CSRF token']);
        exit();
    }
}

if (!function_exists('h')) {
    function h($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

/* ===================================================
   FILE HELPERS
   =================================================== */
function saveManagedFormFile(array $file): string
{
    $uploadError = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE) {
        throw new RuntimeException('The form file exceeds the 10 MB upload limit.');
    }
    if ($uploadError !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Choose a form file to upload.');
    }
    if (($file['size'] ?? 0) <= 0 || $file['size'] > 10 * 1024 * 1024 || !is_uploaded_file($file['tmp_name'])) {
        throw new RuntimeException('Choose a valid form file no larger than 10 MB.');
    }

    $extensions = [
        'application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    ];
    $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!isset($extensions[$mimeType])) {
        throw new RuntimeException('Only PDF, DOC, or DOCX forms are allowed.');
    }

    $directory = __DIR__ . '/../uploads/forms';
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        error_log('Unable to create the managed forms upload directory.');
        throw new RuntimeException('The upload location is unavailable. Please try again.');
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $extensions[$mimeType];
    if (!move_uploaded_file($file['tmp_name'], $directory . DIRECTORY_SEPARATOR . $filename)) {
        throw new RuntimeException('The form file could not be saved.');
    }

    return 'uploads/forms/' . $filename;
}

function deleteManagedFormFile(?string $path): void
{
    if (!is_string($path) || !str_starts_with($path, 'uploads/forms/')) {
        return;
    }

    $file = __DIR__ . '/../uploads/forms/' . basename($path);
    if (is_file($file) && !unlink($file)) {
        error_log('Unable to delete managed form file: ' . $file);
    }
}

/* ===================================================
   Post-program templates: a downloadable form can be the template applicants
   use for a post-program item (config/migration_add_post_program.sql).
   =================================================== */
$postProgramItems = [
    'narrative_report' => 'Narrative report',
    'evaluation'       => 'Program evaluation',
    'certificate'      => 'Certificate of participation/completion',
    'documentation'    => 'Photos and documentation',
];
$ppColumnReady = false;
try {
    $ppColumnReady = (bool)$pdo->query("SHOW COLUMNS FROM forms LIKE 'post_program_item'")->fetchColumn();
} catch (Throwable $e) {
    $ppColumnReady = false;
}

/* ===================================================
   AJAX ENDPOINT (create or update form)
   =================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save') {
    header('Content-Type: application/json');
    checkCsrf();
    $ppItem = (string)($_POST['post_program_item'] ?? '');
    $ppItem = isset($postProgramItems[$ppItem]) ? $ppItem : null;

    $formId   = (int)($_POST['id'] ?? 0);
    $formName = trim((string)($_POST['form_name'] ?? ''));
    /* Sir Kim: forms are active automatically. A new form is always saved Active (visible to
       applicants); the admin can still hide one later with the switch in the list or in Edit. */
    $status   = ((int)($_POST['id'] ?? 0) > 0 && ($_POST['status'] ?? 'active') === 'inactive') ? 'inactive' : 'active';
    $formType = ($_POST['form_type'] ?? 'downloadable') === 'online' ? 'online' : 'downloadable';
    $formSchema = trim((string)($_POST['form_schema'] ?? ''));

    if ($formName === '') {
        echo json_encode(['ok' => false, 'message' => 'Form name is required.']);
        exit();
    }

    $oldPath = null;
    $oldType = null;
    if ($formId > 0) {
        $existing = $pdo->prepare('SELECT file_path, form_type FROM forms WHERE id = ?');
        $existing->execute([$formId]);
        $existingRow = $existing->fetch(PDO::FETCH_ASSOC);
        if (!$existingRow) {
            echo json_encode(['ok' => false, 'message' => 'Form not found.']);
            exit();
        }
        $oldPath = $existingRow['file_path'];
        $oldType = $existingRow['form_type'];
    }

    $file    = $_FILES['form_file'] ?? ['error' => UPLOAD_ERR_NO_FILE];
    $newPath = null;

    try {
        if ($formType === 'downloadable') {
            if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $newPath = saveManagedFormFile($file);
            } elseif ($formId === 0 || !is_string($oldPath) || !str_starts_with($oldPath, 'uploads/forms/')) {
                echo json_encode(['ok' => false, 'message' => 'Upload a PDF, DOC, or DOCX form file.']);
                exit();
            }
        } elseif ($formSchema === '') {
            echo json_encode(['ok' => false, 'message' => 'Enter the JSON field schema for the online form.']);
            exit();
        } else {
            json_decode($formSchema, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                echo json_encode(['ok' => false, 'message' => 'The online form schema must be valid JSON.']);
                exit();
            }
        }

        $filePath = $newPath ?? $oldPath;

        if ($formId > 0) {
            $stmt = $pdo->prepare("
                UPDATE forms
                SET form_name = ?, form_type = ?, file_path = ?, form_schema = ?, status = ?
                WHERE id = ?
            ");
            $stmt->execute([$formName, $formType, $formType === 'downloadable' ? $filePath : null, $formType === 'online' ? $formSchema : null, $status, $formId]);
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO forms (form_name, form_type, file_path, form_schema, status)
                VALUES (?, ?, ?, ?, ?)
            ");
            $stmt->execute([$formName, $formType, $formType === 'downloadable' ? $filePath : null, $formType === 'online' ? $formSchema : null, $status]);
        }

        /* Post-program template (downloadable forms only) */
        if ($ppColumnReady) {
            $savedId = $formId > 0 ? $formId : (int)$pdo->lastInsertId();
            $pdo->prepare("UPDATE forms SET post_program_item = ? WHERE id = ?")
                ->execute([$formType === 'downloadable' ? $ppItem : null, $savedId]);
        }

        if ($newPath !== null && is_string($oldPath) && $oldPath !== $newPath) {
            deleteManagedFormFile($oldPath);
        }

        echo json_encode(['ok' => true, 'message' => $formId > 0 ? 'Form updated.' : 'Form saved. It is active and visible to applicants.']);
    } catch (RuntimeException $e) {
        if ($newPath !== null) deleteManagedFormFile($newPath);
        echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
    } catch (PDOException $e) {
        if ($newPath !== null) deleteManagedFormFile($newPath);
        error_log('Managed form save failed: ' . $e->getMessage());
        echo json_encode(['ok' => false, 'message' => 'The form could not be saved. Please try again.']);
    }
    exit();
}

/* ===================================================
   AJAX ENDPOINT (switch a form on/off for applicants in one click)
   =================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'toggle') {
    header('Content-Type: application/json');
    checkCsrf();
    $id = (int)($_POST['id'] ?? 0);
    $to = ($_POST['status'] ?? '') === 'inactive' ? 'inactive' : 'active';
    try {
        $st = $pdo->prepare('UPDATE forms SET status = ? WHERE id = ?');
        $st->execute([$to, $id]);
        echo json_encode(['ok' => $st->rowCount() >= 0, 'status' => $to,
            'message' => $to === 'active' ? 'Form is now visible to applicants.' : 'Form hidden from the applicant forms list.']);
    } catch (PDOException $e) {
        error_log('Managed form toggle failed: ' . $e->getMessage());
        echo json_encode(['ok' => false, 'message' => 'Could not change the form status. Please try again.']);
    }
    exit();
}

/* ===================================================
   AJAX ENDPOINT (delete form)
   =================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete') {
    header('Content-Type: application/json');
    checkCsrf();

    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        echo json_encode(['ok' => false, 'message' => 'Invalid form.']);
        exit();
    }

    try {
        $stmt = $pdo->prepare('SELECT file_path FROM forms WHERE id = ?');
        $stmt->execute([$id]);
        $filePath = $stmt->fetchColumn();

        if ($filePath === false) {
            echo json_encode(['ok' => false, 'message' => 'Form not found.']);
            exit();
        }

        $stmt = $pdo->prepare("DELETE FROM forms WHERE id = ?");
        $stmt->execute([$id]);

        deleteManagedFormFile(is_string($filePath) ? $filePath : null);

        echo json_encode(['ok' => true, 'message' => 'Form deleted successfully.']);
    } catch (PDOException $e) {
        error_log('Managed form delete failed: ' . $e->getMessage());
        echo json_encode(['ok' => false, 'message' => 'Database error. Please try again.']);
    }
    exit();
}

/* ===================================================
   FETCH DATA
   =================================================== */
$totalCount = (int)$pdo->query("SELECT COUNT(*) FROM forms")->fetchColumn();
$totalPages = max(1, (int)ceil($totalCount / $limit));

$stmt = $pdo->prepare("SELECT * FROM forms ORDER BY id DESC LIMIT :limit OFFSET :offset");
$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$forms = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* Which program requirements use each form as their template (program_requirements.form_id) */
$formUse = [];
try {
    if ((bool)$pdo->query("SHOW COLUMNS FROM program_requirements LIKE 'form_id'")->fetchColumn() && $forms) {
        $ids = array_map(static fn($f) => (int)$f['id'], $forms);
        $in  = implode(',', array_fill(0, count($ids), '?'));
        $st  = $pdo->prepare("SELECT form_id, COUNT(*) FROM program_requirements WHERE form_id IN ($in) GROUP BY form_id");
        $st->execute($ids);
        $formUse = array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
    }
} catch (Throwable $e) {
    error_log('forms: requirement links: ' . $e->getMessage());
}
?>

<link rel="stylesheet" href="../asset/css/forms.css">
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

/* Active / Hidden switch */
.pp-page .fm-switch { display: inline-flex; align-items: center; gap: 8px; padding: 4px 10px 4px 4px; border-radius: 999px; border: 1px solid var(--line); background: #f1f5f9; color: #64748b; font: inherit; font-size: .76rem; font-weight: 600; cursor: pointer; transition: background .2s, color .2s, border-color .2s; }
.pp-page .fm-knob { position: relative; width: 30px; height: 18px; border-radius: 999px; background: #cbd5e1; transition: background .2s; }
.pp-page .fm-knob::after { content: ""; position: absolute; top: 2px; left: 2px; width: 14px; height: 14px; border-radius: 50%; background: #fff; box-shadow: 0 1px 2px rgba(0,0,0,.25); transition: transform .2s; }
.pp-page .fm-switch.is-on { background: #dcfce7; border-color: #bbf7d0; color: #15803d; }
.pp-page .fm-switch.is-on .fm-knob { background: #16a34a; }
.pp-page .fm-switch.is-on .fm-knob::after { transform: translateX(12px); }
.pp-page .fm-switch:focus-visible { outline: 3px solid var(--focus-ring); outline-offset: 2px; }
.pp-page .fm-switch:disabled { opacity: .6; cursor: wait; }
.pp-modal .fm-auto-note { display: flex; gap: 8px; align-items: center; margin: 4px 0 0; padding: 10px 12px; border-radius: 10px; background: #ecfdf5; color: #047857; font-size: .84rem; font-weight: 600; }
@media (prefers-reduced-motion: reduce) { .pp-page .fm-switch, .pp-page .fm-knob, .pp-page .fm-knob::after { transition: none; } }

@media (max-width: 900px) {
    .pp-page .table-card { overflow-x: auto; }
    .pp-page .table-card table { min-width: 820px; }
}
@media (max-width: 640px) {
    .pp-page .toolbar { flex-direction: column; align-items: stretch; }
    .pp-page .pp-select, .pp-page .pp-create { width: 100%; justify-content: center; }
    .pp-page .pagination { flex-direction: column; }
}
</style>

<div class="content-card pp-page apps-page">

    <header class="pp-head">
        <h2 class="pp-head-title">Application Forms</h2>
        <p class="pp-head-sub">Manage the downloadable and online forms available to applicants.</p>
    </header>

    <div class="toolbar">
        <div class="search-wrap">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input type="text" id="searchInput" placeholder="Search forms on this page..." aria-label="Search forms">
        </div>
        <button type="button" class="pp-create" onclick="openAddModal()">
            <i class="fa fa-plus"></i> Add Form
        </button>
    </div>

    <div class="table-card">
        <table id="formsTable">
            <thead>
                <tr>
                    <th>Form Name</th>
                    <th>Type</th>
                    <th>File</th>
                    <th>Status</th>
                    <th class="actions-cell">Action</th>
                </tr>
            </thead>
            <tbody id="formsBody">
                <?php if (!empty($forms)): ?>
                    <?php foreach ($forms as $f): ?>
                        <?php
                            $isOnline = ($f['form_type'] ?? 'downloadable') === 'online';
                            $fname    = (string)($f['form_name'] ?? '');
                        ?>
                        <tr data-id="<?= (int)$f['id'] ?>"
                            data-search="<?= h(strtolower($fname . ' ' . ($f['form_type'] ?? ''))) ?>">
                            <td>
                                <div class="name-cell">
                                    <div class="name-icon <?= $isOnline ? 'is-online' : '' ?>">
                                        <i class="fa-solid <?= $isOnline ? 'fa-keyboard' : 'fa-file-lines' ?>"></i>
                                    </div>
                                    <div>
                                        <strong><?= h($fname) ?></strong>
                                        <?php if (!empty($formUse[(int)$f['id']])): ?>
                                            <small><i class="fa-solid fa-link"></i> Template for <?= (int)$formUse[(int)$f['id']] ?> program requirement<?= $formUse[(int)$f['id']] === 1 ? '' : 's' ?> (always available there)</small>
                                        <?php endif; ?>
                                        <?php if (!empty($f['post_program_item']) && isset($postProgramItems[$f['post_program_item']])): ?>
                                            <small><i class="fa-solid fa-flag-checkered"></i> Post-program template: <?= h($postProgramItems[$f['post_program_item']]) ?></small>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <?= $isOnline
                                    ? '<span class="pill is-green"><i class="fa-solid fa-keyboard"></i> Fill online</span>'
                                    : '<span class="pill is-blue"><i class="fa-solid fa-download"></i> Downloadable</span>' ?>
                            </td>
                            <td>
                                <?php if (!empty($f['file_path'])): ?>
                                    <a href="dashboard.php?page=forms&amp;download_id=<?= (int)$f['id'] ?>" class="link-btn" aria-label="Download <?= h($fname) ?>">
                                        <i class="fa-solid fa-file-arrow-down"></i> Download
                                    </a>
                                <?php elseif ($isOnline): ?>
                                    <span class="muted">No file (filled online)</span>
                                <?php else: ?>
                                    <span class="muted">No file</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php $isActive = ($f['status'] ?? 'active') !== 'inactive'; ?>
                                <button type="button" class="fm-switch <?= $isActive ? 'is-on' : '' ?>" role="switch"
                                        aria-checked="<?= $isActive ? 'true' : 'false' ?>" data-id="<?= (int)$f['id'] ?>"
                                        aria-label="Visible to applicants: <?= h($fname) ?>">
                                    <span class="fm-knob" aria-hidden="true"></span>
                                    <span class="fm-label"><?= $isActive ? 'Active' : 'Hidden' ?></span>
                                </button>
                            </td>
                            <td class="actions-cell">
                                <div class="actions">
                                    <button type="button"
                                            class="action-btn edit-btn"
                                            title="Edit" aria-label="Edit <?= h($fname) ?>"
                                            data-form="<?= h(json_encode($f, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>">
                                        <i class="fa fa-pen"></i>
                                    </button>
                                    <button type="button"
                                            class="action-btn delete-btn"
                                            title="Delete" aria-label="Delete <?= h($fname) ?>"
                                            data-id="<?= (int)$f['id'] ?>">
                                        <i class="fa fa-trash"></i>
                                    </button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="5">
                            <div class="empty-state">
                                <div class="empty-state-icon">
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                                        <polyline points="14 2 14 8 20 8"/>
                                    </svg>
                                </div>
                                <h3>No forms found</h3>
                                <p>Click "Add Form" to create your first form.</p>
                            </div>
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>

        <div class="pagination">
            <span>Showing <?= count($forms) ?> of <?= $totalCount ?> form<?= $totalCount === 1 ? '' : 's' ?></span>
            <div class="pages">
                <?php $baseQ = $_GET; unset($baseQ['p']); ?>
                <?php if ($page > 1): ?>
                    <a class="page-arrow" href="?<?= h(http_build_query(array_merge($baseQ, ['p' => $page - 1]))) ?>" aria-label="Previous page"><i class="fa fa-angle-left"></i></a>
                <?php else: ?>
                    <button class="page-arrow" disabled aria-label="Previous page"><i class="fa fa-angle-left"></i></button>
                <?php endif; ?>
                <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                    <a href="?<?= h(http_build_query(array_merge($baseQ, ['p' => $i]))) ?>" class="<?= $i === $page ? 'active' : '' ?>"><?= $i ?></a>
                <?php endfor; ?>
                <?php if ($page < $totalPages): ?>
                    <a class="page-arrow" href="?<?= h(http_build_query(array_merge($baseQ, ['p' => $page + 1]))) ?>" aria-label="Next page"><i class="fa fa-angle-right"></i></a>
                <?php else: ?>
                    <button class="page-arrow" disabled aria-label="Next page"><i class="fa fa-angle-right"></i></button>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- ===================== ADD FORM MODAL ===================== -->
<div id="addModal" class="modal-overlay pp-modal" onclick="closeModalOutside(event,'addModal')">
    <div class="modal-box">

        <div class="modal-header">
            <div class="modal-header-left">
                <div class="modal-icon">
                    <i class="fa fa-file-circle-plus"></i>
                </div>
                <div>
                    <h3 id="formModalTitle">Add Application Form</h3>
                    <p class="modal-subtitle">Upload a downloadable application form for students.</p>
                </div>
            </div>
            <button class="modal-close" onclick="closeModal('addModal')">
                <i class="fa fa-times"></i>
            </button>
        </div>

        <form id="addForm" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="">

            <div class="modal-body">

                <div class="form-group">
                    <label class="form-label">
                        <i class="fa fa-file-signature"></i> Form Name *
                    </label>
                    <input type="text" name="form_name" class="form-input"
                           placeholder="Example: Application Form for Exchange Program"
                           required maxlength="150">
                </div>

                <div class="form-group">
                    <label class="form-label">
                        <i class="fa fa-list-check"></i> Form Type *
                    </label>
                    <select name="form_type" class="form-input" onchange="toggleFormFields(this.value)">
                        <option value="downloadable">Downloadable File</option>
                        <option value="online">Fill Online</option>
                    </select>
                </div>

                <div class="form-group" id="formFileGroup">
                    <label class="form-label"><i class="fa fa-upload"></i> Form File *</label>
                    <input type="file" name="form_file" class="form-input" accept=".pdf,.doc,.docx" required>
                    <small>PDF, DOC, or DOCX (max 10 MB).</small>
                </div>

                <div class="form-group" id="formSchemaGroup" style="display:none;">
                    <label class="form-label"><i class="fa fa-code"></i> Online Field Schema (JSON) *</label>
                    <textarea name="form_schema" class="form-input" rows="8" placeholder='[{"name":"passport_number","label":"Passport Number","type":"text","required":true}]'></textarea>
                    <small>Allowed types: text, email, date, textarea, select.</small>
                </div>

                <?php if ($ppColumnReady): ?>
                    <div class="form-group" id="formPostProgramGroup">
                        <label class="form-label"><i class="fa-solid fa-flag-checkered"></i> Post-program template</label>
                        <select name="post_program_item" class="form-input">
                            <option value="">Not a post-program template</option>
                            <?php foreach ($postProgramItems as $ppKey => $ppLabel): ?>
                                <option value="<?= h($ppKey) ?>"><?= h($ppLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <small>Applicants download this form on their Post-program page, complete/sign it, and upload it.</small>
                    </div>
                <?php endif; ?>

                <div class="form-group" id="formStatusGroup" style="display:none;">
                    <label class="form-label">
                        <i class="fa fa-toggle-on"></i> Visible to applicants
                    </label>
                    <select name="status" class="form-input">
                        <option value="active" selected>Active (shown in the applicant forms list)</option>
                        <option value="inactive">Hidden</option>
                    </select>
                    <small>Hidden forms still work as templates for the program requirements that use them.</small>
                </div>
                <p class="fm-auto-note" id="formAutoNote"><i class="fa-solid fa-circle-check"></i> New forms are active automatically, so applicants can use them right away.</p>

            </div>

            <div class="modal-footer">
                <button type="button" class="btn-secondary" onclick="closeModal('addModal')">
                    Cancel
                </button>
                <button type="submit" class="btn-confirm">
                    <i class="fa fa-floppy-disk"></i> Save Form
                </button>
            </div>
        </form>

    </div>
</div>

<script>
window.FORMS_CSRF = <?= json_encode($csrfToken) ?>;

function toggleFormFields(type) {
    const fileGroup = document.getElementById('formFileGroup');
    const schemaGroup = document.getElementById('formSchemaGroup');
    const fileInput = document.querySelector('#addForm [name="form_file"]');
    if (type === 'online') {
        fileGroup.style.display = 'none';
        schemaGroup.style.display = '';
        fileInput.required = false;
    } else {
        fileGroup.style.display = '';
        schemaGroup.style.display = 'none';
        fileInput.required = document.querySelector('#addForm [name="id"]').value === '';
    }
}

/* ── Modal helpers ── */
function openModal(id) {
    document.getElementById(id).classList.add('open');
    document.body.style.overflow = 'hidden';
}

function closeModal(id) {
    document.getElementById(id).classList.remove('open');
    document.body.style.overflow = '';
}

function closeModalOutside(e, id) {
    if (e.target.id === id) closeModal(id);
}

document.addEventListener('keydown', e => {
    if (e.key === 'Escape') closeModal('addModal');
});

function openAddModal() {
    const form = document.getElementById('addForm');
    form.reset();
    form.elements.id.value = '';
    form.elements.action.value = 'save';
    form.elements.form_file.required = true;
    form.elements.form_type.value = 'downloadable';
    form.elements.form_schema.value = '';
    toggleFormFields('downloadable');
    document.getElementById('formStatusGroup').style.display = 'none';
    document.getElementById('formAutoNote').style.display = '';
    document.getElementById('formModalTitle').textContent = 'Add Application Form';
    form.querySelector('[type="submit"]').innerHTML = '<i class="fa fa-floppy-disk"></i> Save Form';
    openModal('addModal');
}

document.getElementById('formsBody').addEventListener('click', function (event) {
    const button = event.target.closest('.edit-btn');
    if (!button) return;

    const formData = JSON.parse(button.dataset.form);
    const form = document.getElementById('addForm');
    form.reset();
    form.elements.id.value = formData.id;
    form.elements.action.value = 'save';
    form.elements.form_name.value = formData.form_name || '';
    form.elements.status.value = formData.status || 'active';
    form.elements.form_type.value = formData.form_type || 'downloadable';
    form.elements.form_schema.value = formData.form_schema || '';
    if (form.elements.post_program_item) form.elements.post_program_item.value = formData.post_program_item || '';
    toggleFormFields(formData.form_type || 'downloadable');
    /* Keep the current file when editing: a new file is only required if none is on file */
    form.elements.form_file.required = (formData.form_type || 'downloadable') === 'downloadable' && !formData.file_path;
    document.getElementById('formStatusGroup').style.display = '';
    document.getElementById('formAutoNote').style.display = 'none';
    document.getElementById('formModalTitle').textContent = 'Edit Application Form';
    form.querySelector('[type="submit"]').innerHTML = '<i class="fa fa-floppy-disk"></i> Update Form';
    openModal('addModal');
});

/* ── Save form (AJAX) ── */
document.getElementById('addForm').addEventListener('submit', function (e) {
    e.preventDefault();
    const form = this;
    const btn  = form.querySelector('[type="submit"]');
    const original = btn.innerHTML;
    btn.disabled  = true;
    btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Saving...';

    fetch('', { method: 'POST', body: new FormData(form) })
        .then(async res => {
            const text = await res.text();
            try { return JSON.parse(text); }
            catch { throw new Error('Server did not return JSON'); }
        })
        .then(data => {
            showToast(data.ok ? 'success' : 'error', data.message);
            if (data.ok) {
                closeModal('addModal');
                setTimeout(() => location.reload(), 1200);
            }
        })
        .catch(() => showToast('error', 'Something went wrong. Please try again.'))
        .finally(() => {
            btn.disabled  = false;
            btn.innerHTML = original;
        });
});

/* ── DELETE (AJAX) ── */
document.querySelectorAll('.delete-btn').forEach(btn => {
    btn.addEventListener('click', function () {
        if (!confirm('Delete this form? This action cannot be undone.')) return;

        const id  = this.dataset.id;
        const row = this.closest('tr');

        const formData = new FormData();
        formData.append('action', 'delete');
        formData.append('id', id);
        formData.append('csrf_token', window.FORMS_CSRF);

        fetch('', { method: 'POST', body: formData })
            .then(async res => {
                const text = await res.text();
                try { return JSON.parse(text); }
                catch { throw new Error('Server did not return JSON'); }
            })
            .then(data => {
                showToast(data.ok ? 'success' : 'error', data.message);
                if (data.ok) {
                    row.style.transition = 'opacity 0.3s ease';
                    row.style.opacity = '0';
                    setTimeout(() => row.remove(), 300);
                }
            })
            .catch(() => showToast('error', 'Something went wrong. Please try again.'));
    });
});

/* ── One-click Active / Hidden switch ── */
document.getElementById('formsBody').addEventListener('click', function (event) {
    const sw = event.target.closest('.fm-switch');
    if (!sw || sw.disabled) return;
    const turnOn = sw.getAttribute('aria-checked') !== 'true';
    const fd = new FormData();
    fd.append('action', 'toggle');
    fd.append('id', sw.dataset.id);
    fd.append('status', turnOn ? 'active' : 'inactive');
    fd.append('csrf_token', window.FORMS_CSRF);
    sw.disabled = true;
    fetch('', { method: 'POST', body: fd })
        .then(async res => { const t = await res.text(); try { return JSON.parse(t); } catch { throw new Error('bad'); } })
        .then(data => {
            if (data.ok) {
                const on = data.status === 'active';
                sw.classList.toggle('is-on', on);
                sw.setAttribute('aria-checked', on ? 'true' : 'false');
                sw.querySelector('.fm-label').textContent = on ? 'Active' : 'Hidden';
                const editBtn = sw.closest('tr').querySelector('.edit-btn');
                if (editBtn) { const d = JSON.parse(editBtn.dataset.form); d.status = data.status; editBtn.dataset.form = JSON.stringify(d); }
            }
            showToast(data.ok ? 'success' : 'error', data.message);
        })
        .catch(() => showToast('error', 'Something went wrong. Please try again.'))
        .finally(() => { sw.disabled = false; });
});

/* ── Toast ── */
function showToast(type, message) {
    const existing = document.querySelector('.toast');
    if (existing) existing.remove();

    const toast = document.createElement('div');
    toast.className = `toast toast--${type}`;
    toast.innerHTML = `
        <i class="fa fa-${type === 'success' ? 'check-circle' : 'exclamation-circle'}"></i>
        <span></span>
    `;
    toast.querySelector('span').textContent = message;

    document.body.appendChild(toast);
    requestAnimationFrame(() => toast.classList.add('toast--show'));

    setTimeout(() => {
        toast.classList.remove('toast--show');
        setTimeout(() => toast.remove(), 300);
    }, 3000);
}

/* Live search (current page only) */
document.getElementById('searchInput')?.addEventListener('input', function () {
    const q = this.value.toLowerCase();
    document.querySelectorAll('#formsBody tr[data-search]').forEach(row => {
        row.style.display = row.dataset.search.includes(q) ? '' : 'none';
    });
});
</script>