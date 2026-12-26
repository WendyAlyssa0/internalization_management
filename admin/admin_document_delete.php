<?php
declare(strict_types=1);
require_once __DIR__ . '/admin_staff_guard.php'; // user portal boundary: admin portal staff only

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/admin_role_helpers.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json');

/* AUTH */
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

/* ROLE — only admins/super admins can delete */
if (!canManageSystem() && !isAdmin() && !isSuperAdmin()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Forbidden']);
    exit;
}

/* CSRF */
$sent = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', (string)$sent)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Invalid CSRF token']);
    exit;
}

/* INPUT */
$id = (int)($_POST['id'] ?? 0);
$source = (string)($_POST['source'] ?? 'document');
$table = ['applicant' => 'user_documents', 'document' => 'documents', 'passport' => 'applicant_passports', 'postprogram' => 'post_program_submissions'][$source] ?? '';
if ($id <= 0 || $table === '') {
    echo json_encode(['success' => false, 'message' => 'Missing ID']);
    exit;
}

$pdo = db();
adminCampusStop($pdo, $table, $id);   // only the campus of the coordinator

/* FETCH FILE PATH */
$row = $pdo->prepare("SELECT file_path, status FROM $table WHERE id = ?");
$row->execute([$id]);
$found = $row->fetch(PDO::FETCH_ASSOC);
$file  = $found ? (string)$found['file_path'] : false;

if ($file === false) {
    echo json_encode(['success' => false, 'message' => 'Document not found']);
    exit;
}

/* Panel: an approved document can no longer be deleted (the page hides the button; this stops a direct request) */
if (in_array(strtolower(trim((string)$found['status'])), ['approved', 'verified'], true)) {
    http_response_code(409);
    echo json_encode(['success' => false, 'message' => 'This document is approved, so it cannot be deleted.']);
    exit;
}

/* DELETE */
try {
    if ($source === 'passport') {
        /* Keep the applicant's passport details; remove only the uploaded copy */
        $pdo->prepare("UPDATE applicant_passports SET file_path = NULL, status = 'pending' WHERE id = ?")->execute([$id]);
    } else {
        $pdo->prepare("DELETE FROM $table WHERE id = ?")->execute([$id]);
    }

    /* Unlink safely — only inside /uploads */
    if (!empty($file)) {
        $abs = realpath(__DIR__ . '/../' . $file);
        $uploadsRoot = realpath(__DIR__ . '/../uploads');

        if ($abs && $uploadsRoot && str_starts_with($abs, $uploadsRoot . DIRECTORY_SEPARATOR) && is_file($abs) && !unlink($abs)) {
            error_log('Unable to remove reviewed document file: ' . $abs);
        }
    }

    adminLog($pdo, 'delete_document', 'Document #' . $id . ' (' . $source . ') deleted');
    echo json_encode(['success' => true, 'message' => 'Document deleted']);
} catch (Throwable $e) {
    error_log('document_delete: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Server error']);
}