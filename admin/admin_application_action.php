<?php
require_once __DIR__ . '/admin_staff_guard.php'; // user portal boundary: admin portal staff only
/**
 * Shared logic for admin_application_approve.php / admin_application_reject.php / application_delete.php.
 * Every request: POST only, logged in, valid CSRF token, role allowed, campus allowed.
 * Always answers with JSON {success, message}.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/admin_role_helpers.php';
require_once __DIR__ . '/admin_application_files.php';

function applicationActionReply(bool $success, string $message, int $httpCode = 200): void
{
    while (ob_get_level() > 0) { ob_end_clean(); }
    http_response_code($httpCode);
    header('Content-Type: application/json');
    echo json_encode(['success' => $success, 'message' => $message]);
    exit;
}

function handleApplicationAction(string $action): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        applicationActionReply(false, 'Invalid request method.', 405);
    }
    if (!isset($_SESSION['user_id'])) {
        applicationActionReply(false, 'Your session has expired. Please log in again.', 401);
    }
    if (!hash_equals((string)($_SESSION['csrf_token'] ?? ''), (string)($_POST['csrf_token'] ?? ''))) {
        applicationActionReply(false, 'Invalid CSRF token. Please refresh the page and try again.', 403);
    }

    /* Same rules the buttons on admin_applications.php use */
    $allowed = $action === 'delete'
        ? canDeleteApplications()
        : canDecideApplications();
    if (!$allowed) {
        applicationActionReply(false, 'You do not have permission to do that.', 403);
    }

    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        applicationActionReply(false, 'Invalid application.', 400);
    }

    $pdo = db();

    $stmt = $pdo->prepare("
        SELECT a.id, a.status, u.campus_id
        FROM applications a
        LEFT JOIN users u ON u.id = a.applicant_id
        WHERE a.id = ?
    ");
    $stmt->execute([$id]);
    $app = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$app) {
        applicationActionReply(false, 'Application not found.', 404);
    }

    adminCampusStop($pdo, 'applications', $id);   // a campus coordinator: only their own campus

    try {
        if ($action === 'delete') {
            $pdo->prepare("DELETE FROM applications WHERE id = ?")->execute([$id]);
            adminLog($pdo, 'delete_application', 'Application #' . $id . ' deleted');
            applicationActionReply(true, 'Application deleted.');
        }

        /* See the documents first, then approve (admin_application_files.php) */
        if ($action === 'approve') {
            $check = applicationFiles($pdo, $id);
            if ($check['left'] > 0) applicationActionReply(false, 'You cannot approve yet. ' . $check['why'], 409);
        }

        $newStatus = $action === 'approve' ? 'approved' : 'rejected';

        /* "Not approve" needs a reason. It is saved in applications.notes and the applicant sees it. */
        $why = null;
        if ($action === 'reject') {
            $why  = trim((string)($_POST['reason'] ?? ''));
            $note = mb_substr(trim(str_replace("\r", '', (string)($_POST['note'] ?? ''))), 0, 500);
            if (!in_array($why, APPLICATION_REASONS, true)) applicationActionReply(false, 'Choose a reason first.', 422);
            if ($why === 'Other reason') {
                if ($note === '') applicationActionReply(false, 'Write the reason in the note.', 422);
                $why = $note;
            } elseif ($note !== '') $why .= "\n" . $note;
        }

        /* The WHERE guard makes this atomic: two admins clicking at once cannot both succeed. */
        $upd = $pdo->prepare("
            UPDATE applications
            SET status = ?, reviewed_at = NOW(), notes = COALESCE(?, notes)
            WHERE id = ? AND LOWER(TRIM(status)) IN ('submitted', 'under_review', 'pending')
        ");
        $upd->execute([$newStatus, $why, $id]);

        if ($upd->rowCount() === 0) {
            $current = ucwords(str_replace('_', ' ', (string)$app['status']));
            applicationActionReply(false, "This application is already {$current} and can no longer be changed.", 409);
        }

        adminLog($pdo, 'update_application_status', 'Application #' . $id . ' changed to ' . $newStatus);   // shows as "Reviewed by"
        if ($why !== null) {   // put the reason in the message that the database just made for the applicant
            try {
                $pdo->prepare("UPDATE notifications SET message = CONCAT(message, ' Reason: ', ?) WHERE type = 'rejected' AND link = ? AND user_id = (SELECT applicant_id FROM applications WHERE id = ?) ORDER BY id DESC LIMIT 1")
                    ->execute([str_replace("\n", '. ', $why), '?page=my_application_detail&id=' . $id, $id]);
            } catch (Throwable $e) {
                error_log('reject reason in the notification: ' . $e->getMessage());   // the applicant still sees it on the application page
            }
        }
        applicationActionReply(true, $action === 'approve' ? 'Application approved.' : 'Application not approved.');
    } catch (PDOException $e) {
        error_log("application {$action}: " . $e->getMessage());
        $msg = $action === 'delete'
            ? 'Cannot delete this application. It may have uploaded documents or other records linked to it.'
            : 'Database error. Please check the server log.';
        applicationActionReply(false, $msg, 500);
    }
}