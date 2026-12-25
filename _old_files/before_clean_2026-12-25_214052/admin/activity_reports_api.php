<?php

declare(strict_types=1);
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only

session_start();

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/role_helpers.php';   // campus limit (adminCampusStop)
$pdo = db();

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

/* =========================
   RESPONSE HELPER
========================= */
function respond(int $status, string $message, ?array $data = null): void
{
    http_response_code($status);
    echo json_encode([
        'status'  => $status,
        'success' => $status >= 200 && $status < 300,
        'message' => $message,
        'data'    => $data,
    ], JSON_UNESCAPED_UNICODE);
    exit();
}

/* =========================
   ROLE HELPERS (Based on DFD)
========================= */
function isSuperAdmin(string $role): bool
{
    return $role === 'super_admin' || $role === 'super admin';
}

function isAdmin(string $role): bool
{
    return $role === 'admin';
}

function isCoordinator(string $role): bool
{
    return in_array($role, ['campus_coordinator', 'campus coordinator', 'ovplia_staff', 'ovplia staff'], true);
}

function isApprover(string $role): bool
{
    return in_array($role, ['approving_official', 'approving official', 'bor_secretary', 'bor secretary'], true);
}

function isApplicant(string $role): bool
{
    return in_array($role, ['applicant', 'student', 'faculty'], true);
}

/* =========================
   AUTHENTICATION
========================= */
if (!isset($_SESSION['user_id'])) {
    respond(401, 'Unauthorized. Please log in.');
}

$currentUserId = (int)$_SESSION['user_id'];
$currentRole   = strtolower(trim($_SESSION['user_role'] ?? ''));

/* Ensure the user has a valid role */
$validRoles = [
    'super_admin', 'super admin', 
    'admin', 
    'campus_coordinator', 'campus coordinator', 
    'ovplia_staff', 'ovplia staff',
    'approving_official', 'approving official',
    'bor_secretary', 'bor secretary',
    'applicant', 'student', 'faculty'
];

if (!in_array($currentRole, $validRoles, true)) {
    respond(403, 'You do not have permission to access this system.');
}

/* =========================
   VALIDATION
========================= */
function validate_fields(array $f): array
{
    $errors = [];

    $studentId = (int)($f['student_id'] ?? 0);
    if ($studentId <= 0) {
        $errors[] = 'Please select a student/applicant.';
    }

    $week = trim((string)($f['week_number'] ?? ''));
    if ($week === '') {
        $errors[] = 'Week number is required.';
    } elseif (!ctype_digit($week) || (int)$week < 1 || (int)$week > 52) {
        $errors[] = 'Week number must be between 1 and 52.';
    }

    $report = trim((string)($f['report'] ?? ''));
    if ($report === '') {
        $errors[] = 'Report is required.';
    } elseif (strlen($report) > 2000) {
        $errors[] = 'Report must not exceed 2000 characters.';
    }

    $progress = trim((string)($f['progress'] ?? ''));
    if ($progress === '') {
        $errors[] = 'Progress is required.';
    } elseif (!ctype_digit($progress) || (int)$progress < 0 || (int)$progress > 100) {
        $errors[] = 'Progress must be a number between 0 and 100.';
    }

    $status = trim((string)($f['status'] ?? ''));
    $valid  = ['ongoing', 'completed', 'delayed'];
    if ($status === '' || !in_array($status, $valid, true)) {
        $errors[] = 'Status must be one of: ongoing, completed, delayed.';
    }

    $feedback = trim((string)($f['supervisor_feedback'] ?? ''));
    if (strlen($feedback) > 2000) {
        $errors[] = 'Feedback must not exceed 2000 characters.';
    }

    return $errors;
}

/* =========================
   ROUTER
========================= */
$action = $_POST['action'] ?? ($_GET['action'] ?? '');

/* A Campus Coordinator works only with the reports of their campus */
foreach ([['activity_monitoring', $_POST['id'] ?? ($_GET['id'] ?? 0)], ['users', $_POST['student_id'] ?? 0]] as [$campusKind, $campusRow]) {
    if ((int)$campusRow > 0) adminCampusStop($pdo, $campusKind, (int)$campusRow);
}

try {
    switch ($action) {

        /* ─────────────── CREATE (Admin, Super Admin, Coordinator, Applicant) ─────────────── */
        case 'create':
            // Applicants can create, but only for themselves.
            // Admins/Coordinators can create for anyone.
            if (isApprover($currentRole)) {
                respond(403, 'Approving Officials cannot create records.');
            }

            if (isApplicant($currentRole)) {
                // Force the student_id to be their own ID.
                // Assuming 'students' table has a 'user_id' column linking to the logged-in user.
                $selfCheck = $pdo->prepare("SELECT id FROM students WHERE user_id = ?");
                $selfCheck->execute([$currentUserId]);
                $selfStudentId = (int)$selfCheck->fetchColumn();

                if ($selfStudentId <= 0) {
                    respond(400, 'Applicant profile not found. Contact Admin.');
                }

                $_POST['student_id'] = $selfStudentId;
            }

            $errors = validate_fields($_POST);
            if ($errors) {
                respond(422, 'Validation failed.', ['errors' => $errors]);
            }

            // Prevent duplicate week for the same student
            $dupCheck = $pdo->prepare("
                SELECT COUNT(*) FROM activity_monitoring
                WHERE student_id = ? AND week_number = ?
            ");
            $dupCheck->execute([
                (int)$_POST['student_id'],
                (int)$_POST['week_number'],
            ]);
            if ((int)$dupCheck->fetchColumn() > 0) {
                respond(409, 'A report for this week already exists for this student.');
            }

            $stmt = $pdo->prepare("
                INSERT INTO activity_monitoring
                    (student_id, week_number, report, supervisor_feedback, progress, status, created_at)
                VALUES (?, ?, ?, ?, ?, ?, NOW())
            ");
            $stmt->execute([
                (int)$_POST['student_id'],
                (int)$_POST['week_number'],
                trim($_POST['report']),
                trim($_POST['supervisor_feedback'] ?? ''),
                (int)$_POST['progress'],
                $_POST['status'],
            ]);

            respond(200, 'Activity record created successfully.', ['id' => (int)$pdo->lastInsertId()]);
            break;

        /* ─────────────── UPDATE (Admin, Super Admin, Coordinator, Applicant) ─────────────── */
        case 'update':
            if (isApprover($currentRole)) {
                respond(403, 'Approving Officials cannot update records.');
            }

            $id = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) {
                respond(400, 'Invalid record ID.');
            }

            // Ensure record exists + grab current data
            $exists = $pdo->prepare("SELECT id, student_id, status FROM activity_monitoring WHERE id = ?");
            $exists->execute([$id]);
            $existing = $exists->fetch(PDO::FETCH_ASSOC);
            if (!$existing) {
                respond(404, 'Record not found.');
            }

            // Applicants can only update their OWN records
            if (isApplicant($currentRole)) {
                $selfCheck = $pdo->prepare("SELECT id FROM students WHERE user_id = ?");
                $selfCheck->execute([$currentUserId]);
                $selfStudentId = (int)$selfCheck->fetchColumn();

                if ((int)$existing['student_id'] !== $selfStudentId) {
                    respond(403, 'You can only update your own records.');
                }

                // Applicants cannot change status to 'completed' or 'delayed' (coordinator handles this)
                if (isset($_POST['status']) && in_array($_POST['status'], ['completed', 'delayed'], true)) {
                    respond(403, 'Only coordinators/admins can finalize a status.');
                }
                
                // Force student_id to remain the same
                $_POST['student_id'] = $selfStudentId;
            }

            $errors = validate_fields($_POST);
            if ($errors) {
                respond(422, 'Validation failed.', ['errors' => $errors]);
            }

            $newStudentId = (int)$_POST['student_id'];
            $newStatus    = $_POST['status'];

            /* ---- SUPER ADMIN EXCLUSIVE RULES ---- */
            if (!isSuperAdmin($currentRole) && !isAdmin($currentRole)) {

                // Coordinators cannot reassign a record to a different student
                if ($newStudentId !== (int)$existing['student_id']) {
                    respond(403, 'Only Admins can reassign a record to a different student.');
                }

                // Coordinators cannot reopen a completed report
                if ($existing['status'] === 'completed' && $newStatus !== 'completed') {
                    respond(403, 'Only an Admin/Super Admin can reopen a completed report.');
                }
            }

            $stmt = $pdo->prepare("
                UPDATE activity_monitoring
                SET student_id = ?, week_number = ?, report = ?,
                    supervisor_feedback = ?, progress = ?, status = ?
                WHERE id = ?
            ");
            $stmt->execute([
                $newStudentId,
                (int)$_POST['week_number'],
                trim($_POST['report']),
                trim($_POST['supervisor_feedback'] ?? ''),
                (int)$_POST['progress'],
                $newStatus,
                $id,
            ]);

            respond(200, 'Activity record updated successfully.', ['id' => $id]);
            break;

        /* ─────────────── DELETE (Super Admin ONLY) ─────────────── */
        case 'delete':
            if (!isSuperAdmin($currentRole)) {
                respond(403, 'Only a Super Admin can delete activity records.');
            }

            $id = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) {
                respond(400, 'Invalid record ID.');
            }

            $stmt = $pdo->prepare("DELETE FROM activity_monitoring WHERE id = ?");
            $stmt->execute([$id]);

            if ($stmt->rowCount() === 0) {
                respond(404, 'Record not found or already deleted.');
            }

            respond(200, 'Activity record deleted successfully.', ['id' => $id]);
            break;

        /* ─────────────── FETCH ONE (All Roles Can Read) ─────────────── */
        case 'fetch':
            $id = filter_var($_GET['id'] ?? 0, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) {
                respond(400, 'Invalid record ID.');
            }

            $stmt = $pdo->prepare("
                SELECT am.*, u.first_name, u.last_name
                FROM activity_monitoring am
                LEFT JOIN students s ON am.student_id = s.id
                LEFT JOIN users u ON s.user_id = u.id
                WHERE am.id = ?
            ");
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                respond(404, 'Record not found.');
            }

            // Applicants can only fetch their own records
            if (isApplicant($currentRole)) {
                $selfCheck = $pdo->prepare("SELECT id FROM students WHERE user_id = ?");
                $selfCheck->execute([$currentUserId]);
                $selfStudentId = (int)$selfCheck->fetchColumn();

                if ((int)$row['student_id'] !== $selfStudentId) {
                    respond(403, 'You can only view your own records.');
                }
            }

            respond(200, 'OK', $row);
            break;

        /* ─────────────── DEFAULT ─────────────── */
        default:
            respond(400, 'Unknown action: ' . htmlspecialchars($action, ENT_QUOTES, 'UTF-8'));
    }

} catch (PDOException $e) {
    error_log('activity_reports_api.php: ' . $e->getMessage());
    respond(500, 'A database error occurred. Please try again.');

} catch (Throwable $e) {
    error_log('activity_reports_api.php: ' . $e->getMessage());
    respond(500, 'An unexpected error occurred.');
}