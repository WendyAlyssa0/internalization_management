<?php
/**
 * config/maintenance.php: Maintenance Mode for the applicant side.
 *
 * Controlled by Admin > General Settings > Maintenance > "Enable Maintenance Mode"
 * (settings.maintenance_mode '1' / '0', off when not saved) and the Maintenance Message
 * (settings.maintenance_message).
 *
 * While it is on:
 *   - the User Portal (user/dashboard.php and the user/ and api/ endpoints) shows the
 *     message instead of the portal, and its AJAX endpoints answer 503
 *   - public/user_login.php shows the message and does not sign applicants in
 *   - registration is closed (config/registration.php), so the sign-up page and the
 *     website's Create Account buttons show the message
 *   - the public website shows a notice bar
 * Staff are not affected: the admin portal and its login keep working.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/roles.php';

if (!function_exists('maintenance_on')) {

    const MAINTENANCE_DEFAULT_MESSAGE = 'The PSU Internationalization portal is undergoing scheduled maintenance. Please check back later.';

    /** settings value for $key, or null. Cached per request. */
    function maintenance_setting(string $key): ?string
    {
        static $cache = null;
        if ($cache === null) {
            $cache = [];
            try {
                $st = db()->query("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('maintenance_mode', 'maintenance_message')");
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) $cache[$row['setting_key']] = (string)$row['setting_value'];
            } catch (Throwable $e) {
                error_log('maintenance: ' . $e->getMessage());
            }
        }
        return $cache[$key] ?? null;
    }

    function maintenance_on(): bool
    {
        return maintenance_setting('maintenance_mode') === '1';
    }

    function maintenance_message(): string
    {
        $msg = trim((string)maintenance_setting('maintenance_message'));
        return $msg !== '' ? $msg : MAINTENANCE_DEFAULT_MESSAGE;
    }

    /** True when the signed-in session belongs to staff (admin portal roles). */
    function maintenance_is_staff_session(): bool
    {
        $role = str_replace('_', ' ', strtolower(trim((string)($_SESSION['user_role'] ?? ''))));
        $role = ['ad' => 'admin', 'sa' => 'super admin'][$role] ?? $role;
        return is_admin_portal_role($role);
    }

    /**
     * Stops an applicant request while maintenance is on. Pages get the maintenance
     * screen, AJAX / JSON endpoints ($json) get a 503 JSON answer. Staff pass through.
     */
    function maintenance_guard(bool $json = false): void
    {
        if (!maintenance_on()) return;
        if (session_status() === PHP_SESSION_NONE) session_start();
        if (maintenance_is_staff_session()) return;

        while (ob_get_level() > 0) ob_end_clean();
        http_response_code(503);
        header('Retry-After: 3600');
        if ($json) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'ok' => false, 'maintenance' => true, 'message' => maintenance_message()]);
            exit;
        }
        maintenance_render_page(!empty($_SESSION['user_id']));
        exit;
    }

    /** The full-screen maintenance notice. $signedIn adds a Log out button. */
    function maintenance_render_page(bool $signedIn = false): void
    {
        $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        // Paths work from user/, api/ and public/ (all one level below the project root).
        ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Under maintenance · PSU Internationalization</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@700;800&family=Inter:wght@400;500;600&display=swap" rel="stylesheet">
    <style>
        *{box-sizing:border-box}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;font-family:Inter,system-ui,sans-serif;color:#1e293b;
             background:radial-gradient(700px 380px at 90% 0%,rgba(240,180,41,.18),transparent 60%),linear-gradient(160deg,#0c1f4a,#12296b 60%,#1d3f93)}
        .card{width:100%;max-width:480px;background:#fff;border-radius:20px;padding:36px 32px;text-align:center;border-top:5px solid #f0b429;box-shadow:0 25px 50px -12px rgba(4,12,34,.55)}
        .logo{width:64px;height:64px;object-fit:contain;margin-bottom:12px}
        .icon{width:58px;height:58px;border-radius:50%;background:#fef3c7;color:#b45309;display:flex;align-items:center;justify-content:center;margin:0 auto 16px}
        h1{font:800 1.5rem/1.25 'Plus Jakarta Sans',sans-serif;color:#0c1f4a;margin:0 0 10px}
        p{margin:0 0 24px;line-height:1.65;color:#475569;white-space:pre-line}
        .btns{display:grid;gap:10px}
        a{display:block;padding:12px 18px;border-radius:999px;text-decoration:none;font-weight:600;font-size:.95rem}
        .primary{background:linear-gradient(135deg,#1d3f93,#0c1f4a);color:#fff}
        .ghost{border:1.5px solid #dbe3ef;color:#0c1f4a}
        small{display:block;margin-top:18px;color:#94a3b8;font-size:.78rem}
    </style>
    <link rel="stylesheet" href="../asset/css/responsive.css">
</head>
<body>
<main class="card">
    <img class="logo" src="../asset/img/psu_logo.png" alt="PSU logo">
    <div class="icon" aria-hidden="true">
        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>
    </div>
    <h1>We'll be back soon</h1>
    <p><?= $e(maintenance_message()) ?></p>
    <div class="btns">
        <a class="primary" href="../public/website.php">Go to the website</a>
        <?php if ($signedIn): ?><a class="ghost" href="../public/user_logout.php">Log out</a><?php endif; ?>
    </div>
    <small>PSU Internationalization · Pangasinan State University</small>
</main>
</body>
</html>
        <?php
    }
}
