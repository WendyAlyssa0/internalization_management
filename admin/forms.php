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
   use for a post-program item (database/migrations/migration_add_post_program.sql).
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
<link rel="stylesheet" href="../asset/css/admin/forms.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/forms.css') ?>">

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
window.FORMS_DATA = {
    FORMS_CSRF: <?= json_encode($csrfToken) ?>,
};
</script>
<script src="../asset/js/admin/forms.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/forms.js') ?>"></script>