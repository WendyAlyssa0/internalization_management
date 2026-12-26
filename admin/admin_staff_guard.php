<?php
/**
 * admin/admin_staff_guard.php: user portal boundary for every admin file.
 *
 * Applicants (and inbound participants) share the PHP session with the admin portal, so
 * a logged-in applicant could otherwise open admin/*.php URLs directly. This guard lets
 * only admin-portal roles (config/roles.php) through:
 *   - not logged in          -> admin login page (or 401 JSON for API calls)
 *   - logged in, not staff   -> admin login page (or 403 JSON for API calls)
 *
 * Applicants therefore cannot approve applications or documents, create programs,
 * manage users or open administrative reports. What each staff role may do is still
 * decided inside each admin file (admin/admin_role_helpers.php).
 *
 * Required at the top of every admin endpoint. It opens the staff login (config/session.php).
 */
if (!defined('ADMIN_STAFF_GUARD')) {
    define('ADMIN_STAFF_GUARD', true);

    require_once __DIR__ . '/../config/session.php';
    portalSession('admin');      // the staff login; an applicant login in the same browser is separate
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
            header('Location: ../public/admin_login.php');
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

    /* A Campus Coordinator is limited to one campus (admin/admin_role_helpers.php, "CAMPUS LIMIT").
       It is read from the database each time, never only from the login. */
    unset($_SESSION['campus_id']);
    if ($guardRole === 'campus coordinator') {
        require_once __DIR__ . '/../config/db.php';
        try {
            $guardCampus = db()->prepare('SELECT campus_id FROM users WHERE id = ?');
            $guardCampus->execute([(int)$_SESSION['user_id']]);
            $guardCampus = (int)$guardCampus->fetchColumn();
        } catch (Throwable $e) {
            error_log('staff_guard campus: ' . $e->getMessage());
            $guardCampus = 0;
        }
        if ($guardCampus <= 0) {
            while (ob_get_level() > 0) ob_end_clean();
            http_response_code(403);
            if (str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html') && empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
                require_once __DIR__ . '/admin_no_campus.php';
            } else {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'ok' => false, 'message' => 'Your account has no campus yet. Ask the Super Admin to set it.']);
            }
            exit;
        }
        $_SESSION['campus_id'] = $guardCampus;
        unset($guardCampus);
    }
    unset($guardRole, $guardAliases);

    /* A page opened by itself (admin/admin_programs.php) has no menu and can stop with an error:
       open it inside the dashboard. Saves and downloads are not changed. */
    $guardPages = ['home', 'reports', 'countries_addresses', 'partners', 'agreement_types', 'program_category', 'degree_programs', 'programs',
        'forms', 'program_requirements', 'travel_requirements', 'applications', 'documents', 'inbound_students', 'outbound_students',
        'student_management', 'approved_students', 'travel_information', 'activity_reports', 'notifications', 'announcements',
        'office_role', 'users', 'audit_trail', 'general_settings', 'website_content', 'site_content'];
    if (preg_match('/^admin_(\w+)\.php$/', basename((string)($_SERVER['SCRIPT_NAME'] ?? '')), $guardFile) && in_array($guardFile[1], $guardPages, true)
        && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && empty($_SERVER['HTTP_X_REQUESTED_WITH'])
        && str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html')) {
        header('Location: admin_dashboard.php?' . http_build_query(['page' => $guardFile[1] === 'general_settings' ? 'settings' : $guardFile[1]] + $_GET));
        exit;
    }
    unset($guardPages, $guardFile);
}
