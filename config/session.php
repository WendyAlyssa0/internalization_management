<?php
/**
 * config/session.php: two separate logins in one browser.
 *
 * The admin portal and the applicant portal each keep their own login (their own cookie), so staff and an
 * applicant can be open in two tabs of the same browser. Logging in or out of one does not touch the other.
 *
 *   portalSession('admin')  admin/ (admin_staff_guard.php), public/admin_login.php, public/admin_logout.php
 *   portalSession('user')   user/ and the public pages for applicants
 *   portalLogout('admin')   closes that login only
 *
 * Call it before anything else that starts a session.
 */
if (!function_exists('portalSession')) {

    function portalSession(string $portal): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        session_name($portal === 'admin' ? 'PSU_ADMIN' : 'PSU_USER');
        ini_set('session.use_strict_mode', '1');       // a login code that this server did not make is refused
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
        session_start();
    }

    function portalLogout(string $portal): void
    {
        portalSession($portal);
        $_SESSION = [];
        $p = session_get_cookie_params();
        setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax']);
        session_destroy();
    }
}
