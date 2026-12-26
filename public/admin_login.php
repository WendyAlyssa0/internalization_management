<?php
require_once __DIR__ . '/../config/session.php';
portalSession('admin');   // staff and applicants have separate logins in the same browser
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/account_help.php'; // "Need help?" line

// --- CSRF token setup -------------------------------------------------
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// --- Basic brute-force throttling (per-session) ------------------------
const MAX_ATTEMPTS   = 5;
const LOCKOUT_SECONDS = 60;

if (!isset($_SESSION['login_attempts'])) {
    $_SESSION['login_attempts'] = 0;
    $_SESSION['login_locked_until'] = 0;
}

$error    = '';
$username = $_COOKIE['remember_email'] ?? '';
$remember = false;

function json_response(array $data): void
{
    header('Content-Type: application/json');
    echo json_encode($data);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // CSRF check
    $csrf = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'], $csrf)) {
        json_response([
            'success' => false,
            'error'   => 'Your session has expired. Please refresh the page and try again.'
        ]);
    }

    // Lockout check
    if ($_SESSION['login_locked_until'] > time()) {
        $wait = $_SESSION['login_locked_until'] - time();
        json_response([
            'success' => false,
            'error'   => "Too many failed attempts. Try again in {$wait}s."
        ]);
    }

    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $remember = isset($_POST['remember']);

    if ($username === '' || $password === '') {

        json_response([
            'success' => false,
            'error'   => 'All fields are required.'
        ]);

    } elseif (!filter_var($username, FILTER_VALIDATE_EMAIL) || strlen($username) > 254) {

        json_response([
            'success' => false,
            'error'   => 'Enter a valid email address.'
        ]);

    } elseif (strlen($password) > 256) {

        json_response([
            'success' => false,
            'error'   => 'Invalid email or password.'
        ]);

    } else {

        $pdo = db();

        $stmt = $pdo->prepare("
            SELECT
                id,
                first_name,
                email,
                user_role,
                password_hash
            FROM users
            WHERE email = :email
            LIMIT 1
        ");

        $stmt->execute([':email' => $username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

if ($user && password_verify($password, $user['password_hash'])) {

    $role = strtolower(trim($user['user_role'] ?? ''));

    // -------- ONLY ADMINISTRATIVE STAFF MAY USE THIS PORTAL --------
    if (!in_array($role, [
        'admin',
        'ad',
        'super admin',
        'sa',
        'campus coordinator',
        'ovplia staff',
        'approving official',
        'bor secretary',
    ], true)) {
        // Do NOT create a session. Do NOT set remember cookie.
        // Reuse the failed-attempt counter so credential guessing
        // against this page is still throttled.
        $_SESSION['login_attempts']++;
        if ($_SESSION['login_attempts'] >= MAX_ATTEMPTS) {
            $_SESSION['login_locked_until'] = time() + LOCKOUT_SECONDS;
            $_SESSION['login_attempts'] = 0;
        }

        // Generic error — do not reveal that the account exists
        // or that it belongs to a non-admin user.
        json_response([
            'success' => false,
            'error'   => 'Invalid email or password.'
        ]);
    }

    // -------- SUCCESS: admin authenticated --------
    $_SESSION['login_attempts']     = 0;
    $_SESSION['login_locked_until'] = 0;

    session_regenerate_id(true);

    $_SESSION['user_id']        = $user['id'];
    $_SESSION['username']       = $user['email'];
    $_SESSION['first_name']     = $user['first_name'];
    $_SESSION['user_role']      = $user['user_role'];
    $_SESSION['_admin_portal']  = true;   // marker used by dashboard guard

    // Re-issue CSRF token after privilege change
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

    if ($remember) {
        setcookie('remember_email', $username, [
            'expires'  => time() + (60 * 60 * 24 * 30),
            'path'     => '/',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    } else {
        setcookie('remember_email', '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    json_response([
        'success'  => true,
        'name'     => (string)$user['first_name'],
        'redirect' => '../admin/admin_dashboard.php'
    ]);

} else {
    // Failed login — count toward lockout
    $_SESSION['login_attempts']++;
    if ($_SESSION['login_attempts'] >= MAX_ATTEMPTS) {
        $_SESSION['login_locked_until'] = time() + LOCKOUT_SECONDS;
        $_SESSION['login_attempts'] = 0;
    }

    json_response([
        'success' => false,
        'error'   => 'Invalid email or password.'
    ]);
}
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff login · PSU Internationalization</title>
    <link rel="stylesheet" href="../asset/css/shared/font.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/shared/font.css') ?>">
    <!-- Same files as the applicant login (user_login.php), so both always look the same -->
    <link rel="stylesheet" href="../asset/css/public/user_login.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/public/user_login.css') ?>">
    <link rel="stylesheet" href="../asset/css/shared/responsive.css">
    <link rel="stylesheet" href="../asset/css/public/account.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/public/account.css') ?>">
    <link rel="stylesheet" href="../asset/css/public/account_globe.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/public/account_globe.css') ?>">
    <script src="../asset/js/public/account_start.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/public/account_start.js') ?>"></script>
</head>
<body class="account has-globe">

    <?= account_loading_html() ?>

    <canvas id="globeBg" aria-hidden="true"></canvas>

    <a class="skip-link" href="#username">Skip to login</a>
    <a class="page-back" href="website.php"><svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6"/></svg><span>Back to website</span></a>
    <div class="page">
        <!-- LOGO -->
        <header class="hero">
            <div class="hero-top">
                <a href="website.php" class="brand">
                    <span class="brand-logo"><img src="../asset/img/psu_logo.png" alt="PSU logo" onerror="this.parentNode.classList.add('nologo')"><b>PSU</b></span>
                    <div class="divider-line"></div>
                    PSU Internationalization
                </a>
            </div>
        </header>

        <main class="form-side">
            <div class="login-card">
                <!-- Who is logging in? Applicants use user_login.php, office staff use this page -->
                <nav class="switch is-second" aria-label="Choose how to log in">
                    <a href="user_login.php">User</a>
                    <a href="admin_login.php" class="on" aria-current="page">Admin</a>
                </nav>
                <div class="login-header">
                    <h1>Welcome back</h1>
                    <p>For office staff. Log in with your staff email.</p>
                </div>

                <div class="alert-error" id="loginError" role="alert" hidden>
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    <div id="loginErrorText"></div>
                </div>

                <form method="POST" id="loginForm">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                    <div class="form-group">
                        <label class="form-label" for="username">Email <span class="req" aria-hidden="true">*</span></label>
                        <div class="input-wrap">
                            <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M22 7l-10 6L2 7"/></svg>
                            <input class="form-input" type="email" name="username" id="username"
                                placeholder="Your staff email"
                                value="<?= htmlspecialchars($username) ?>"
                                maxlength="254" required autocomplete="username" autocapitalize="off" spellcheck="false" inputmode="email">
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="password">Password <span class="req" aria-hidden="true">*</span></label>
                        <div class="input-wrap">
                            <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                            <input class="form-input" type="password" name="password" id="password"
                                placeholder="Enter your password"
                                maxlength="256" required autocomplete="current-password" style="padding-right:48px;">
                            <button type="button" class="toggle-pw" onclick="togglePw()" aria-label="Show or hide password" aria-pressed="false">
                                <svg id="eye-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                            </button>
                        </div>
                        <div class="caps-hint" id="capsHint" hidden>
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M12 19V5M5 12l7-7 7 7"/></svg>
                            Caps Lock is on
                        </div>
                    </div>

                    <div class="form-options">
                        <label>
                            <input type="checkbox" name="remember" <?= $remember ? 'checked' : '' ?>>
                            Remember me
                        </label>
                    </div>

                    <button type="submit" class="btn-submit" id="submitBtn">
                        <span>Log in</span>
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                    </button>
                </form>

                <?= account_help_html() ?>
            </div>
            <p class="account-foot">&copy; <?= date('Y') ?> Pangasinan State University &middot; Internationalization Office</p>
        </main>
    </div>

<script src="../asset/js/public/account.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/public/account.js') ?>"></script>
<script src="../asset/js/public/admin_login.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/public/admin_login.js') ?>"></script>
<script src="../asset/js/public/globe.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/public/globe.js') ?>"></script>
</body>
</html>
