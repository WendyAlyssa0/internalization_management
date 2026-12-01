<?php
/**
 * admin/staff_guard.php: user portal boundary for every admin file.
 *
 * Applicants (and inbound participants) share the PHP session with the admin portal, so
 * a logged-in applicant could otherwise open admin/*.php URLs directly. This guard lets
 * only admin-portal roles (config/roles.php) through:
 *   - not logged in          -> admin login page (or 401 JSON for API calls)
 *   - logged in, not staff   -> back to the applicant portal (or 403 JSON for API calls)
 *
 * Applicants therefore cannot approve applications or documents, create programs,
 * manage users or open administrative reports. What each staff role may do is still
 * decided inside each admin file (admin/role_helpers.php).
 *
 * Required at the top of every admin endpoint. Not used by admin/user_forgot_pass.php,
 * which is a public password-reset page.
 */
if (!defined('ADMIN_STAFF_GUARD')) {
    define('ADMIN_STAFF_GUARD', true);

    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    require_once __DIR__ . '/../config/roles.php';

    $guardRole = str_replace('_', ' ', strtolower(trim((string)($_SESSION['user_role'] ?? ''))));
    $guardAliases = ['ad' => 'admin', 'sa' => 'super admin'];
    $guardRole = $guardAliases[$guardRole] ?? $guardRole;

    if (empty($_SESSION['user_id']) || !is_admin_portal_role($guardRole)) {
        $loggedIn = !empty($_SESSION['user_id']);

        /* A page the browser navigates to gets a redirect; API / AJAX calls get JSON. */
        $accept = (string)($_SERVER['HTTP_ACCEPT'] ?? '');
        $isPageRequest = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
            && str_contains($accept, 'text/html')
            && empty($_SERVER['HTTP_X_REQUESTED_WITH']);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if ($isPageRequest) {
            header('Location: ' . ($loggedIn ? '../user/dashboard.php' : '../public/login.php'));
        } else {
            http_response_code($loggedIn ? 403 : 401);
            header('Content-Type: application/json');
            echo json_encode([
                'success' => false,
                'ok'      => false,
                'message' => $loggedIn ? 'This action is only available to Internationalization Office staff.' : 'Please log in.',
            ]);
        }
        exit;
    }
    unset($guardRole, $guardAliases);
}
