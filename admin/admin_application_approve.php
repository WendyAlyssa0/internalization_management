<?php
require_once __DIR__ . '/admin_staff_guard.php'; // user portal boundary: admin portal staff only
/**
 * Admin decision: approve a pre-registration.
 * All checks (POST, session, CSRF, role, campus scope, status guard) live in admin_application_action.php.
 * The applicant notification is written by the notify_user_status_change DB trigger.
 */
require_once __DIR__ . '/admin_application_action.php';
handleApplicationAction('approve');
