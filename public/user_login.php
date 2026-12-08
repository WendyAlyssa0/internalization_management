<?php
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/registration.php'; // Allow Applicant Registration toggle
require_once __DIR__ . '/../config/email_verification.php'; // Require Email Verification toggle

$pdo = db();

/* ------------------------------------------------------------------
 * ROUTING
 * ------------------------------------------------------------------ */
$allowedPages = ['login', 'browse'];
$page = $_GET['page'] ?? 'login';
if (!in_array($page, $allowedPages, true)) {
    $page = 'login';
}

function e($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/* ==================================================================
 * STATE VARIABLES
 * ================================================================== */
$login_error    = '';
$login_notice   = '';
$login_unverified = '';   // email of an account that still has to confirm its address
$login_username = $_COOKIE['remember_user'] ?? '';
$login_remember = !empty($_COOKIE['remember_user']);

/* ==================================================================
 * POST HANDLING (LOGIN ONLY) — USER PORTAL ONLY
 * ================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $page === 'login' && ($_POST['action'] ?? '') === 'resend_verification') {
    /* "Send a new link" for an account that has not confirmed its email yet.
       The answer is the same whether or not the address has such an account. */
    $resendEmail = trim((string)($_POST['email'] ?? ''));
    if (filter_var($resendEmail, FILTER_VALIDATE_EMAIL)) {
        ev_resend($pdo, $resendEmail);
    }
    $login_username = $resendEmail;
    $login_notice = 'If that account is waiting for confirmation, a new link is on its way. Check your inbox and spam folder; the link works for ' . EV_LINK_HOURS . ' hours.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $page === 'login') {

    $login_username = trim($_POST['username'] ?? '');
    $password       = $_POST['password'] ?? '';
    $login_remember = isset($_POST['remember']);

    if ($login_username === '' || $password === '') {
        $login_error = 'Please enter your email and password.';
    } else {
        // Applicants may sign in with their login email or the other email on their account
        // (PSU institutional or personal); the login email wins if both match different accounts.
        $stmt = $pdo->prepare("
            SELECT id, first_name, email, user_role, password_hash
            FROM users
            WHERE email = :username OR alternate_email = :username2
            ORDER BY (email = :username3) DESC
            LIMIT 1
        ");
        $stmt->execute([':username' => $login_username, ':username2' => $login_username, ':username3' => $login_username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user || !password_verify($password, $user['password_hash'])) {
            $login_error = 'Invalid email or password. Please try again.';
        } else {
            $role = strtolower(trim($user['user_role'] ?? ''));

            if (in_array($role, [
                'admin', 'super admin', 'campus coordinator', 'ovplia staff', 'approving official', 'bor secretary'
            ], true)) {
                $login_error = 'Invalid email or password. Please try again.';
            } elseif (in_array($role, ['applicant', 'student', 'faculty', 'user', 'ap'], true) && ev_login_blocked($pdo, $user)) {
                // Admin > General Settings > Require Email Verification
                $login_error = 'Please confirm your email address first. Open the link we sent to ' . $user['email'] . ' when you registered.';
                $login_unverified = (string)$user['email'];
            } elseif (in_array($role, ['applicant', 'student', 'faculty', 'user', 'ap'], true)) {

                session_regenerate_id(true);
                $_SESSION['user_id']    = $user['id'];
                $_SESSION['username']   = $user['email'];
                $_SESSION['first_name'] = $user['first_name'];
                $_SESSION['user_role']  = $user['user_role'];

                $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

                if ($login_remember) {
                    setcookie('remember_user', $login_username, [
                        'expires'  => time() + 60 * 60 * 24 * 30,
                        'path'     => '/',
                        'secure'   => $isHttps,
                        'httponly' => true,
                        'samesite' => 'Lax',
                    ]);
                } else {
                    setcookie('remember_user', '', [
                        'expires'  => time() - 3600,
                        'path'     => '/',
                    ]);
                }

                header('Location: ../user/home.php');
                exit();
            } else {
                $login_error = 'Your account does not have access to this portal.';
            }
        }
    }
}

/* ==================================================================
 * BROWSE DATA
 * ================================================================== */
$programs = [];
$loadError = null;
$typeCounts = ['exchange' => 0, 'internship' => 0, 'research' => 0, 'training' => 0];
$countrySet = [];
$totalPrograms = 0;
$totalCountries = 0;

if ($page === 'browse') {
    try {
        $stmt = $pdo->prepare("
            SELECT p.id, p.program_name, p.program_type, p.program_types, p.description, p.start_date, p.end_date,
                   p.application_start_date, p.application_end_date, p.eligible_participant_types,
                   p.eligible_account_type, p.status, p.partner_id, p.country_id, c.country_name, pr.institution_name
            FROM programs p
            LEFT JOIN countries c ON p.country_id = c.id
            LEFT JOIN partners pr ON p.partner_id = pr.id
            WHERE p.status = 'Active'
              AND COALESCE(p.mobility_direction, 'outbound') = 'outbound'
              AND (p.application_start_date IS NULL OR p.application_start_date <= CURDATE())
              AND (p.application_end_date IS NULL OR p.application_end_date >= CURDATE())
              AND (
                    (JSON_VALID(p.eligible_participant_types) = 1 AND JSON_CONTAINS(p.eligible_participant_types, '\"student\"'))
                    OR (JSON_VALID(p.eligible_participant_types) = 0 AND LOWER(p.eligible_account_type) IN ('student', 'both'))
                    OR p.eligible_participant_types IS NULL
              )
            ORDER BY p.id DESC
        ");
        $stmt->execute();
        $programs = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $ex) {
        error_log('index.php (browse) query failed: ' . $ex->getMessage());
        $loadError = 'We ran into a problem loading programs. Please try again shortly.';
    }

    foreach ($programs as $p) {
        $t = strtolower($p['program_type'] ?? '');
        if (isset($typeCounts[$t])) $typeCounts[$t]++;
        if (!empty($p['country_name'])) $countrySet[$p['country_name']] = true;
    }
    $totalPrograms = count($programs);
    $totalCountries = count($countrySet);
}

$pageTitles = [
    'login'    => 'Sign In — PSU Internationalization',
    'browse'   => 'PSU Internationalization — Student Programs Portal',
];
$pageTitle = $pageTitles[$page];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle) ?></title>

    <?php if ($page === 'login'): ?>
        <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@500;600;700;800&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
    /* ===== DESIGN TOKENS (colors sampled from the PSU logo, same as website.css) ===== */
    :root {
        --psu-navy: #0c1f4a;
        --psu-navy-light: #17306b;
        --psu-blue: #1d3f93;
        --psu-gold: #f0b429;
        --psu-gold-light: #f6cf6b;
        --psu-gold-deep: #b98512;

        --bg-main: #f4f7fb;
        --white: #ffffff;
        --text-main: #0f172a;
        --text-muted: #475569;
        --text-light: #64748b;

        --border-light: #e2e8f0;
        --radius-sm: 8px;
        --radius: 12px;
        --radius-lg: 20px;
        --radius-full: 9999px;

        --shadow-sm: 0 1px 2px rgba(0,0,0,0.05);
        --shadow-card: 0 20px 40px -10px rgba(12, 31, 74, 0.14), 0 0 0 1px rgba(12, 31, 74, 0.04);

        --font-heading: 'Plus Jakarta Sans', sans-serif;
        --font-body: 'Inter', sans-serif;
        --transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
    }

    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    html, body { min-height: 100%; }

    body {
        font-family: var(--font-body);
        background-color: var(--bg-main);
        color: var(--text-main);
        -webkit-font-smoothing: antialiased;
        line-height: 1.5;
        position: relative;
        overflow-x: hidden;
    }

    /* Background Map Pattern */
    body::before {
        content: '';
        position: absolute;
        inset: 0;
        background-image: url('data:image/svg+xml;utf8,<svg width="100" height="100" viewBox="0 0 100 100" xmlns="http://www.w3.org/2000/svg"><path d="M10 10h80v80H10z" fill="none" stroke="%23cbd5e1" stroke-width="0.5" opacity="0.3"/></svg>');
        background-size: 800px;
        background-position: center;
        opacity: 0.8;
        z-index: -1;
    }

    /* Decorative Bottom Waves (navy + logo yellow) */
    body::after {
        content: '';
        position: absolute;
        bottom: 0;
        left: 0;
        width: 100%;
        height: 25vh;
        background-image: url('data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1440 320"><path fill="%230c1f4a" fill-opacity="1" d="M0,224L48,213.3C96,203,192,181,288,181.3C384,181,480,203,576,224C672,245,768,267,864,250.7C960,235,1056,181,1152,165.3C1248,149,1344,171,1392,181.3L1440,192L1440,320L1392,320C1344,320,1248,320,1152,320C1056,320,960,320,864,320C768,320,672,320,576,320C480,320,384,320,288,320C192,320,96,320,48,320L0,320Z"></path><path fill="%23f0b429" fill-opacity="1" d="M0,288L48,272C96,256,192,224,288,213.3C384,203,480,213,576,229.3C672,245,768,267,864,261.3C960,256,1056,224,1152,208C1248,192,1344,192,1392,192L1440,192L1440,320L1392,320C1344,320,1248,320,1152,320C1056,320,960,320,864,320C768,320,672,320,576,320C480,320,384,320,288,320C192,320,96,320,48,320L0,320Z"></path></svg>');
        background-size: cover;
        background-repeat: no-repeat;
        background-position: bottom center;
        z-index: -1;
    }

    .page {
        display: flex;
        width: 100%;
        min-height: 100vh;
    }

    /* ===== LEFT SIDE: HERO ===== */
    .hero {
        flex: 1;
        padding: 60px 80px;
        display: flex;
        flex-direction: column;
        justify-content: center;
        position: relative;
        z-index: 1;
    }

    .hero-top {
        position: absolute;
        top: 60px;
        left: 80px;
    }

    .brand {
        display: inline-flex;
        align-items: center;
        gap: 16px;
        text-decoration: none;
        font-family: var(--font-heading);
        font-size: 1.4rem;
        font-weight: 700;
        color: var(--psu-navy);
    }

    .brand .badge {
        background: linear-gradient(135deg, var(--psu-navy), var(--psu-blue));
        color: var(--white);
        font-size: 0.95rem;
        font-weight: 800;
        padding: 8px 14px;
        border-radius: var(--radius-sm);
        letter-spacing: 0.5px;
    }

    .brand .divider-line {
        width: 2px;
        height: 24px;
        background: var(--psu-gold);
        box-shadow: 0 0 0 1px rgba(185, 133, 18, 0.35);
        border-radius: 2px;
    }

    .hero-body {
        max-width: 600px;
        margin-top: 40px;
    }

    .eyebrow {
        display: inline-flex;
        align-items: center;
        gap: 12px;
        background: var(--white);
        border: 1px solid rgba(185, 133, 18, 0.55);
        padding: 8px 24px;
        border-radius: var(--radius-full);
        font-size: 0.9rem;
        font-weight: 600;
        color: var(--psu-navy);
        box-shadow: var(--shadow-sm);
        margin-bottom: 32px;
    }

    .eyebrow i {
        width: 20px;
        height: 20px;
        background: url('data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="%231d3f93" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15 15 0 0 1 0 20M12 2a15 15 0 0 0 0 20"/></svg>') no-repeat center;
        display: inline-block;
    }

    .hero h2 {
        font-family: var(--font-heading);
        font-size: clamp(2.5rem, 4vw, 3.8rem);
        line-height: 1.1;
        font-weight: 800;
        color: var(--psu-navy);
        letter-spacing: -1px;
        margin-bottom: 24px;
    }

    .hero h2 em {
        color: var(--psu-blue);
        font-style: normal;
    }

    .hero .lead {
        font-size: 1.15rem;
        color: var(--text-muted);
        line-height: 1.7;
        margin-bottom: 56px;
        max-width: 500px;
    }

    .features {
        list-style: none;
        display: flex;
        gap: 32px;
        padding-top: 32px;
        border-top: 1px solid rgba(12, 31, 74, 0.1);
    }

    .features li {
        display: flex;
        flex-direction: column;
        align-items: center;
        text-align: center;
        gap: 12px;
        flex: 1;
        position: relative;
    }

    .features li:not(:last-child)::after {
        content: '';
        position: absolute;
        right: -16px;
        top: 20%;
        height: 60%;
        width: 1px;
        background: rgba(12, 31, 74, 0.1);
    }

    .features .ico {
        width: 48px;
        height: 48px;
        display: flex;
        align-items: center;
        justify-content: center;
        color: var(--psu-blue);
    }

    .features strong {
        font-family: var(--font-heading);
        font-size: 0.95rem;
        color: var(--psu-navy);
        font-weight: 700;
        line-height: 1.3;
    }

    .hero-foot {
        position: absolute;
        bottom: 40px;
        left: 80px;
        font-size: 0.85rem;
        color: var(--text-muted);
    }

    /* ===== RIGHT SIDE: FORM CARD ===== */
    .form-side {
        flex: 1;
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 40px 80px 40px 20px;
        position: relative;
        z-index: 2;
    }

    .login-card {
        background: var(--white);
        width: 100%;
        max-width: 460px;
        border-radius: var(--radius-lg);
        padding: 48px;
        box-shadow: var(--shadow-card);
        border: 1px solid rgba(255, 255, 255, 0.5);
        border-top: 4px solid var(--psu-gold);
        position: relative;
        margin-top: 40px;
        margin-bottom: 40px;
    }

    .login-header {
        text-align: center;
        margin-bottom: 32px;
    }

    .user-plus-icon {
        width: 64px;
        height: 64px;
        background: #eef2ff;
        border-radius: 50%;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        margin-bottom: 20px;
        position: relative;
    }

    .user-plus-icon svg { color: var(--psu-blue); }

    .user-plus-icon::after {
        content: '+';
        position: absolute;
        right: 0px;
        bottom: 0px;
        background: var(--psu-gold);
        color: var(--psu-navy);
        width: 24px;
        height: 24px;
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 18px;
        font-weight: 700;
        border: 3px solid var(--white);
    }

    .login-header h1 {
        font-family: var(--font-heading);
        font-size: 2.2rem;
        color: var(--psu-navy);
        font-weight: 800;
        margin-bottom: 8px;
    }

    .login-header p {
        color: var(--text-muted);
        font-size: 0.95rem;
    }

    /* Alerts */
    .alert-error {
        background: #fef2f2;
        border: 1px solid #fecaca;
        color: #b91c1c;
        padding: 16px;
        border-radius: var(--radius-sm);
        margin-bottom: 24px;
        font-size: 0.9rem;
        display: flex;
        align-items: center;
        gap: 12px;
        animation: shake 0.4s ease-in-out;
    }

    @keyframes shake {
        0%, 100% { transform: translateX(0); }
        25% { transform: translateX(-5px); }
        75% { transform: translateX(5px); }
    }

    /* Input Fields */
    .form-group { margin-bottom: 20px; }
    .form-label {
        display: block;
        font-size: 0.85rem;
        font-weight: 700;
        color: var(--psu-navy);
        margin-bottom: 8px;
    }

    .input-wrap { position: relative; }
    .input-wrap > svg.lead-ic {
        position: absolute; left: 16px; top: 50%; transform: translateY(-50%);
        width: 20px; height: 20px; color: var(--text-light); pointer-events: none; transition: color 0.2s;
    }

    .form-input {
        width: 100%; padding: 14px 16px 14px 48px;
        border: 1px solid var(--border-light); border-radius: var(--radius-sm);
        font-family: var(--font-body); font-size: 0.95rem; color: var(--text-main);
        background: var(--white); transition: var(--transition);
    }

    .form-input:focus {
        outline: none;
        border-color: var(--psu-blue);
        box-shadow: 0 0 0 3px rgba(29, 63, 147, 0.12);
    }

    .input-wrap:focus-within > svg.lead-ic { color: var(--psu-blue); }
    .form-input::placeholder { color: var(--text-light); opacity: .75; }

    .toggle-pw {
        position: absolute; right: 16px; top: 50%; transform: translateY(-50%);
        background: none; border: none; cursor: pointer; padding: 4px; color: var(--text-light);
        display: grid; place-items: center; transition: var(--transition);
    }

    .toggle-pw:hover { color: var(--psu-blue); }

    /* Options */
    .form-options {
        display: flex; justify-content: space-between; align-items: center;
        font-size: 0.85rem; margin-bottom: 24px; margin-top: 4px;
    }

    .form-options label {
        display: flex; align-items: center; gap: 8px; cursor: pointer;
        color: var(--text-main); font-weight: 500;
    }

    .form-options input[type="checkbox"] {
        width: 16px; height: 16px; accent-color: var(--psu-blue); cursor: pointer;
        border-radius: 4px;
    }

    .form-options a {
        color: var(--psu-blue); text-decoration: none; font-weight: 700; transition: var(--transition);
    }

    .form-options a:hover { text-decoration: underline; }

    /* Buttons */
    .btn-submit {
        width: 100%;
        background: linear-gradient(135deg, var(--psu-navy), var(--psu-blue));
        color: var(--white);
        border: none; border-radius: var(--radius-full);
        font-family: var(--font-heading); font-size: 1rem; font-weight: 700;
        padding: 16px; cursor: pointer; transition: var(--transition);
        display: flex; align-items: center; justify-content: center; gap: 8px;
        position: relative;
        box-shadow: 0 6px 18px -6px rgba(29, 63, 147, 0.45);
    }

    .btn-submit:hover {
        background: linear-gradient(135deg, var(--psu-navy-light), var(--psu-blue));
        transform: translateY(-1px);
        box-shadow: 0 10px 24px -6px rgba(29, 63, 147, 0.55);
    }

    .btn-submit.loading {
        pointer-events: none;
        color: transparent;
    }
    .btn-submit.loading svg {
        display: none;
    }

    /* Divider */
    .divider {
        display: flex; align-items: center; text-align: center; margin: 24px 0;
        color: var(--text-light); font-size: 0.75rem; font-weight: 600;
        text-transform: uppercase; letter-spacing: 0.5px;
    }

    .divider::before, .divider::after { content: ''; flex: 1; border-bottom: 1px solid var(--border-light); }
    .divider::before { margin-right: 16px; }
    .divider::after { margin-left: 16px; }

    /* Register Button */
    .btn-register {
        width: 100%;
        background: var(--white);
        color: var(--psu-blue);
        border: 1px solid var(--border-light);
        border-radius: var(--radius-full);
        font-family: var(--font-heading); font-size: 0.95rem; font-weight: 700;
        padding: 14px; cursor: pointer; transition: var(--transition);
        text-decoration: none; display: flex; align-items: center; justify-content: center; gap: 8px;
    }

    .btn-register:hover {
        background: #eef2ff;
        border-color: var(--psu-blue);
    }

    /* Footer */
    .login-footer {
        text-align: center;
        margin-top: 32px;
        font-size: 0.8rem;
        color: var(--text-light);
        line-height: 1.6;
    }

    .login-footer a {
        color: var(--psu-blue);
        text-decoration: none;
        font-weight: 600;
    }

    .login-footer a:hover { text-decoration: underline; }

    /* ===== FULL SCREEN AIRPLANE LOADING OVERLAY ===== */
    .loading-overlay {
        position: fixed;
        inset: 0;
        background: var(--psu-navy);
        z-index: 9999;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        opacity: 0;
        visibility: hidden;
        transition: opacity 0.4s ease, visibility 0.4s ease;
    }
    .loading-overlay.active {
        opacity: 1;
        visibility: visible;
    }

    .flight-container {
        position: relative;
        width: 100%;
        max-width: 800px;
        height: 200px;
        margin-bottom: 40px;
        display: flex;
        align-items: center;
        justify-content: center;
    }

    .flight-path {
        position: absolute;
        top: 50%;
        left: 10%;
        width: 80%;
        height: 100px;
        border-top: 2px dashed rgba(240, 180, 41, 0.25);
        border-radius: 50% / 100% 100% 0 0;
        transform: translateY(-50%) rotate(-5deg);
    }

    .airplane {
        position: absolute;
        top: 40%;
        left: -10%;
        width: 80px;
        height: 80px;
        color: #ffffff;
        transform: translateY(-50%) rotate(15deg);
        animation: flyAcross 20s cubic-bezier(0.4, 0, 0.2, 1) forwards;
        filter: drop-shadow(0 0 15px rgba(240, 180, 41, 0.7)) drop-shadow(0 0 30px rgba(240, 180, 41, 0.35));
        z-index: 2;
    }

    .light-trail {
        position: absolute;
        top: 50%;
        left: 0;
        width: 100%;
        height: 4px;
        background: linear-gradient(90deg, transparent, var(--psu-gold), #ffffff);
        transform: translateY(-50%);
        opacity: 0;
        animation: trailGlow 20s ease-out forwards;
        border-radius: 4px;
        filter: blur(2px);
        z-index: 1;
    }

    @keyframes flyAcross {
        0% {
            left: -10%;
            opacity: 0;
            transform: translateY(10px) rotate(15deg) scale(0.8);
        }
        10% {
            opacity: 1;
        }
        50% {
            transform: translateY(-20px) rotate(5deg) scale(1);
        }
        90% {
            opacity: 1;
            left: 110%;
            transform: translateY(-30px) rotate(0deg) scale(1);
        }
        100% {
            left: 110%;
            opacity: 0;
        }
    }

    @keyframes trailGlow {
        0% { opacity: 0; width: 0%; left: 0; }
        20% { opacity: 1; }
        80% { opacity: 1; width: 100%; }
        100% { opacity: 0; width: 100%; }
    }

    .loading-text {
        font-family: 'Inter', sans-serif;
        font-size: 2.5rem;
        color: #ffffff;
        font-weight: 700;
        letter-spacing: -0.5px;
        margin-bottom: 12px;
    }
    .loading-subtext {
        font-family: 'Inter', sans-serif;
        font-size: 1.1rem;
        color: #c7d2fe;
        margin-bottom: 40px;
    }

    /* Progress Bar */
    .progress-bar-container {
        width: 100%;
        max-width: 450px;
        height: 8px;
        background: rgba(255, 255, 255, 0.12);
        border-radius: 999px;
        overflow: hidden;
        position: relative;
    }
    .progress-bar-fill {
        height: 100%;
        background: linear-gradient(90deg, var(--psu-blue), var(--psu-gold));
        border-radius: 999px;
        width: 0%;
        box-shadow: 0 0 15px rgba(240, 180, 41, 0.45);
        transition: width 0.1s linear;
    }

    /* ===== RESPONSIVE ===== */
    @media (max-width: 1024px) {
        .hero { padding: 40px; }
        .hero-top { top: 40px; left: 40px; }
        .hero h2 { font-size: 2.8rem; }
        .form-side { padding: 40px; }
    }

    @media (max-width: 860px) {
        .page { flex-direction: column; }
        .hero {
            padding: 100px 24px 40px;
            align-items: center;
            text-align: center;
        }
        .hero-top { top: 30px; left: 50%; transform: translateX(-50%); width: 100%; display: flex; justify-content: center; }
        .hero .lead { margin: 0 auto 40px; }
        .features { display: none; }
        .hero-foot { position: relative; bottom: 0; left: 0; margin-top: 40px; }
        .form-side { padding: 0 24px 40px; }
        .login-card { margin-top: 0; }
    }

    @media (max-width: 480px) {
        .login-card { padding: 32px 24px; }
        .login-header h1 { font-size: 1.8rem; }
        .flight-container { height: 120px; }
        .airplane { width: 60px; height: 60px; }
        .loading-text { font-size: 1.8rem; }
        .loading-subtext { font-size: 0.95rem; }
        .progress-bar-container { max-width: 280px; }
    }

    /* ===================== RICHER LAYER (matches website.php) ===================== */
    body{background:linear-gradient(180deg,#f6f8fc,#eaeff8)}
    body::after{display:none}
    :focus-visible{outline:3px solid var(--psu-blue);outline-offset:3px;border-radius:6px}
    .skip-link{position:fixed;top:-60px;left:16px;z-index:10000;background:var(--psu-navy);color:#fff;padding:12px 20px;border-radius:var(--radius-full);font-weight:600;text-decoration:none;transition:top .2s}
    .skip-link:focus{top:12px}

    /* Hero panel: deep navy with gold glow */
    .hero{
        flex:1.08;color:#fff;overflow:hidden;
        background:
            radial-gradient(700px 380px at 90% 0%,rgba(240,180,41,.22),transparent 60%),
            radial-gradient(600px 460px at 0% 100%,rgba(29,63,147,.6),transparent 65%),
            linear-gradient(160deg,var(--psu-navy) 0%,#12296b 60%,var(--psu-blue) 140%);
        border-bottom-right-radius:48px;
    }
    .hero::before{content:'';position:absolute;right:-20px;bottom:70px;width:min(380px,60%);aspect-ratio:942/701;
        background:url('../asset/img/psu-lion.png') no-repeat center/contain;filter:brightness(0) invert(1);opacity:.07;pointer-events:none}
    .hero::after{content:'';position:absolute;left:0;right:0;bottom:0;height:5px;background:linear-gradient(90deg,var(--psu-gold),var(--psu-gold-deep))}
    .brand{color:#fff}
    .brand-logo{position:relative;width:52px;height:52px;border-radius:50%;background:#fff;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;box-shadow:0 0 0 4px rgba(255,255,255,.15)}
    .brand-logo img{width:44px;height:44px;object-fit:contain}
    .brand-logo b{display:none;font:800 .85rem var(--font-heading);color:var(--psu-navy)}
    .brand-logo.nologo img{display:none}.brand-logo.nologo b{display:block}
    .brand .divider-line{background:var(--psu-gold);box-shadow:none}
    .eyebrow{background:var(--psu-gold);border:none;color:var(--psu-navy);font-weight:800;letter-spacing:.04em;box-shadow:0 8px 22px -8px rgba(240,180,41,.7)}
    .eyebrow i{filter:none;background-image:url('data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="%230c1f4a" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15 15 0 0 1 0 20M12 2a15 15 0 0 0 0 20"/></svg>')}
    .hero h2{color:#fff;text-wrap:balance}
    .hero h2 em{color:var(--psu-gold)}
    .hero .lead{color:rgba(255,255,255,.82)}
    .features{border-top:none;padding-top:0;gap:16px}
    .features li{background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.18);border-radius:var(--radius-lg);padding:20px 12px;backdrop-filter:blur(8px);transition:var(--transition)}
    .features li:hover{background:rgba(255,255,255,.15);transform:translateY(-4px)}
    .features li:not(:last-child)::after{display:none}
    .features .ico{color:var(--psu-gold);width:52px;height:52px;border-radius:50%;background:rgba(240,180,41,.14)}
    .features strong{color:#fff}
    .hero-foot{color:rgba(255,255,255,.6)}

    /* Form side */
    .form-side{background:transparent}
    .login-card{border-top:5px solid var(--psu-gold);box-shadow:0 30px 60px -15px rgba(12,31,74,.28),0 0 0 1px rgba(12,31,74,.05);padding:44px 44px 36px}
    .user-plus-icon{background:linear-gradient(135deg,var(--psu-navy),var(--psu-blue));width:68px;height:68px;box-shadow:0 12px 26px -10px rgba(12,31,74,.6)}
    .user-plus-icon svg{color:var(--psu-gold)}
    .user-plus-icon::after{background:var(--psu-gold);color:var(--psu-navy)}
    .login-header h1{font-size:2rem}
    .form-input{background:#f8fafd;border-color:#dbe3ef}
    .form-input:hover{border-color:#b8c6dc}
    .form-input:focus{background:#fff}
    .field-hint{display:block;margin-top:6px;font-size:.78rem;color:var(--text-light)}
    .caps-hint{display:flex;align-items:center;gap:6px;margin-top:8px;font-size:.8rem;font-weight:600;color:#92400e;background:#fffbeb;border:1px solid #fde68a;border-radius:var(--radius-sm);padding:6px 10px}
    .caps-hint[hidden]{display:none}
    .btn-submit{box-shadow:0 10px 24px -8px rgba(12,31,74,.55)}
    .btn-submit:hover{box-shadow:0 14px 28px -8px rgba(12,31,74,.6)}
    .btn-register{border-color:var(--psu-blue)}
    .btn-register:hover{background:var(--psu-blue);color:#fff}
    .back-link{display:inline-flex;align-items:center;gap:6px;margin-top:18px;font-size:.85rem;font-weight:600;color:var(--text-muted);text-decoration:none;transition:var(--transition)}
    .back-link:hover{color:var(--psu-blue)}
    .login-footer{margin-top:22px;padding-top:20px;border-top:1px solid var(--border-light)}
    .card-links{text-align:center}

    /* ===================== WEBSITE HERO LOOK =====================
       Same navy panel and stripe as the homepage hero, with a line-drawn
       globe, gold flight paths and a dot pattern (no lion picture). */
    .hero::before{display:none}
    .hero-dots{position:absolute;inset:0;z-index:0;pointer-events:none;opacity:.14;
        background-image:radial-gradient(#fff 1px,transparent 1px);background-size:22px 22px;
        -webkit-mask-image:linear-gradient(to bottom,#000 0%,transparent 70%);mask-image:linear-gradient(to bottom,#000 0%,transparent 70%)}
    .hero-art{position:absolute;z-index:0;pointer-events:none;
        right:-230px;top:-40px;width:min(680px,86%);height:auto;opacity:.95}
    .hero{background:
        radial-gradient(520px 360px at 12% 18%,rgba(29,63,147,.55),transparent 65%),
        radial-gradient(700px 420px at 95% 0%,rgba(240,180,41,.20),transparent 60%),
        radial-gradient(600px 460px at 0% 100%,rgba(29,63,147,.6),transparent 65%),
        linear-gradient(160deg,var(--psu-navy) 0%,#12296b 60%,var(--psu-blue) 140%)}
    .hero::after{height:4px;background:linear-gradient(90deg,var(--psu-navy),var(--psu-blue) 55%,var(--psu-gold));z-index:1}
    .hero-top,.hero-foot{z-index:2}
    .hero-body{position:relative;z-index:2}
    .hero h2,.hero .lead,.brand{text-shadow:0 2px 18px rgba(4,12,34,.8)}
    .features li{background:rgba(12,31,74,.45);border-color:rgba(255,255,255,.20)}
    .features li:hover{background:rgba(12,31,74,.62)}
    body{background:linear-gradient(180deg,#f6f8fc 0%,#eef2f9 100%)}

    @media (max-width:860px){
        .hero{border-bottom-right-radius:0;border-bottom-left-radius:32px;border-bottom-right-radius:32px;padding-bottom:56px}
        .form-side{margin-top:-24px}
        .hero-art{right:-150px;top:-60px;width:420px;opacity:.6}
    }
    @media (max-width:480px){.login-card{padding:32px 22px 28px}}
    @media (prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}}
        /* Shown instead of "Create an Account" while registration is closed (config/registration.php) */
        .login-reg-closed{margin:0 0 18px;padding:12px 14px;border-radius:12px;background:#fffbea;border:1px solid #f3d36b;color:#5b4a0b;font-size:.88rem;line-height:1.5;text-align:center}
        /* Email verification (config/email_verification.php) */
        .verify-resend{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px 12px;margin:-12px 0 22px;padding:12px 14px;border-radius:var(--radius-sm,10px);background:#f8fafc;border:1px solid #e2e8f0;font-size:.85rem;color:#475569}
        .verify-resend button{border:0;background:var(--psu-navy,#0c1f4a);color:#fff;font-weight:600;font-size:.85rem;padding:8px 14px;border-radius:999px;cursor:pointer}
        .alert-notice{margin-bottom:24px;padding:14px 16px;border-radius:var(--radius-sm,10px);background:#ecfdf5;border:1px solid #a7f3d0;color:#047857;font-size:.9rem;line-height:1.5}
</style>
    <?php else: ?>
        <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@500;600;700;800&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
        <link rel="stylesheet" href="../asset/css/website.css">
    <?php endif; ?>
    <link rel="stylesheet" href="../asset/css/responsive.css">
</head>

<body>

<?php if ($page === 'login'): ?>

    <!-- Cinematic Airplane Loading Overlay -->
    <div class="loading-overlay" id="loadingOverlay">
        <div class="flight-container">
            <div class="flight-path"></div>
            <div class="light-trail"></div>
            <svg class="airplane" viewBox="0 0 24 24" fill="currentColor" xmlns="http://www.w3.org/2000/svg">
                <path d="M21.989 2.011C21.989 2.011 17.959 1.441 14.109 1.611C10.259 1.781 3.12 6.44 2.989 7.33C2.859 8.22 8.239 8.33 8.239 8.33C8.239 8.33 8.869 11.86 10.349 13.85C11.829 15.84 15.369 16.42 15.369 16.42C15.369 16.42 15.499 21.69 16.369 21.55C17.239 21.41 21.839 14.29 22.009 10.49C22.179 6.69 21.989 2.011 21.989 2.011Z" />
            </svg>
        </div>
        <div class="loading-text">Welcome back!</div>
        <div class="loading-subtext">Loading your dashboard...</div>

        <div class="progress-bar-container">
            <div class="progress-bar-fill" id="progressBarFill"></div>
        </div>
    </div>

    <a class="skip-link" href="#username">Skip to sign in</a>
    <div class="page">
        <!-- HERO PANEL -->
        <aside class="hero">
            <svg class="hero-art" viewBox="0 0 660 660" aria-hidden="true" focusable="false"><defs><radialGradient id="lgGlow" cx="50%" cy="45%" r="55%"><stop offset="0" stop-color="#f0b429" stop-opacity=".18"/><stop offset="1" stop-color="#f0b429" stop-opacity="0"/></radialGradient><linearGradient id="lgArc" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#f0b429" stop-opacity=".15"/><stop offset=".5" stop-color="#f6cf6b" stop-opacity=".95"/><stop offset="1" stop-color="#f0b429" stop-opacity=".25"/></linearGradient></defs><circle cx="330" cy="330" r="310" fill="url(#lgGlow)"/><g fill="none" stroke="#ffffff" stroke-opacity=".14" stroke-width="1.2"><circle cx="330" cy="330" r="240" stroke-opacity=".22" stroke-width="1.6"/><ellipse cx="330" cy="330" rx="60.0" ry="240"/><ellipse cx="330" cy="330" rx="120.0" ry="240"/><ellipse cx="330" cy="330" rx="180.0" ry="240"/><ellipse cx="330" cy="330" rx="240.0" ry="240"/><ellipse cx="330" cy="122.2" rx="120.0" ry="19.2"/><ellipse cx="330" cy="210.0" rx="207.8" ry="33.3"/><ellipse cx="330" cy="330.0" rx="240.0" ry="38.4"/><ellipse cx="330" cy="450.0" rx="207.8" ry="33.3"/><ellipse cx="330" cy="537.8" rx="120.0" ry="19.2"/></g><ellipse cx="330" cy="330" rx="288" ry="92.2" fill="none" stroke="#f0b429" stroke-opacity=".22" stroke-width="1.2" transform="rotate(-18 330 330)" stroke-dasharray="2 7" stroke-linecap="round"/><path d="M205,250 Q312.5,110.0 420,190" fill="none" stroke="url(#lgArc)" stroke-width="1.8" stroke-dasharray="5 6" stroke-linecap="round"/><path d="M420,190 Q445.0,215.0 470,380" fill="none" stroke="url(#lgArc)" stroke-width="1.8" stroke-dasharray="5 6" stroke-linecap="round"/><path d="M205,250 Q245.0,387.5 285,445" fill="none" stroke="url(#lgArc)" stroke-width="1.8" stroke-dasharray="5 6" stroke-linecap="round"/><path d="M360,300 Q415.0,280.0 470,380" fill="none" stroke="url(#lgArc)" stroke-width="1.8" stroke-dasharray="5 6" stroke-linecap="round"/><path d="M285,445 Q322.5,302.5 360,300" fill="none" stroke="url(#lgArc)" stroke-width="1.8" stroke-dasharray="5 6" stroke-linecap="round"/><circle cx="205" cy="250" r="11" fill="#f0b429" fill-opacity=".14"/><circle cx="205" cy="250" r="4.2" fill="#f6cf6b"/><circle cx="420" cy="190" r="11" fill="#f0b429" fill-opacity=".14"/><circle cx="420" cy="190" r="4.2" fill="#f6cf6b"/><circle cx="470" cy="380" r="11" fill="#f0b429" fill-opacity=".14"/><circle cx="470" cy="380" r="4.2" fill="#f6cf6b"/><circle cx="285" cy="445" r="11" fill="#f0b429" fill-opacity=".14"/><circle cx="285" cy="445" r="4.2" fill="#f6cf6b"/><circle cx="360" cy="300" r="11" fill="#f0b429" fill-opacity=".14"/><circle cx="360" cy="300" r="4.2" fill="#f6cf6b"/><g transform="translate(318 168) rotate(12) scale(1.05)" fill="#ffffff" fill-opacity=".9"><path d="M-14 0 L6 -2 L13 -9 L16 -9 L12 -1 L18 0 L12 1 L16 9 L13 9 L6 2 L-14 0 Z"/><path d="M-14 0 L-18 -5 L-16 -5 L-10 -1 Z M-14 0 L-18 5 L-16 5 L-10 1 Z"/></g></svg>
            <span class="hero-dots" aria-hidden="true"></span>
            <div class="hero-top">
                <a href="website.php" class="brand">
                    <span class="brand-logo"><img src="../asset/img/psu_logo.png" alt="PSU logo" onerror="this.parentNode.classList.add('nologo')"><b>PSU</b></span>
                    <div class="divider-line"></div>
                    PSU Internationalization
                </a>
            </div>

            <div class="hero-body">
                <div class="eyebrow"><i></i> Student Mobility &amp; Internship Portal</div>
                <h2>Welcome back to your <em>global</em> journey.</h2>
                <p class="lead">Sign in to continue your applications, track your status, and discover new international programs from Pangasinan State University.</p>

                <ul class="features">
                    <li>
                        <div class="ico"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 2L11 13M22 2l-7 20-4-9-9-4 20-7z"/></svg></div>
                        <div><strong>Explore<br>Programs</strong></div>
                    </li>
                    <li>
                        <div class="ico"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg></div>
                        <div><strong>Build<br>Global Connections</strong></div>
                    </li>
                    <li>
                        <div class="ico"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15 15 0 0 1 0 20M12 2a15 15 0 0 0 0 20"/></svg></div>
                        <div><strong>Broaden<br>Your Horizons</strong></div>
                    </li>
                </ul>
            </div>

            <div class="hero-foot">&copy; <?= date('Y') ?> Pangasinan State University &middot; Internationalization Office</div>
        </aside>

        <!-- FORM SIDE -->
        <main class="form-side">
            <div class="login-card">
                <div class="login-header">
                    <div class="user-plus-icon">
                        <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg>
                    </div>
                    <h1>Welcome Back</h1>
                    <p>Sign in to your PSU Internationalization account</p>
                </div>

                <?php if ($login_error): ?>
                    <div class="alert-error" role="alert">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                        <div><?= e($login_error) ?></div>
                    </div>
                    <?php if ($login_unverified !== ''): ?>
                    <form method="POST" action="?page=login" class="verify-resend">
                        <input type="hidden" name="action" value="resend_verification">
                        <input type="hidden" name="email" value="<?= e($login_unverified) ?>">
                        <span>Didn't get the email, or the link expired?</span>
                        <button type="submit">Send a new link</button>
                    </form>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($login_notice !== ''): ?>
                    <div class="alert-notice" role="status"><?= e($login_notice) ?></div>
                <?php endif; ?>

                <form method="POST" action="?page=login" id="loginForm">
                    <div class="form-group">
                        <label class="form-label" for="username">Email Address</label>
                        <div class="input-wrap">
                            <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M22 7l-10 6L2 7"/></svg>
                            <input class="form-input" type="email" name="username" id="username"
                                placeholder="Your PSU or personal email"
                                value="<?= e($login_username) ?>"
                                required autocomplete="username" autofocus autocapitalize="off" spellcheck="false" inputmode="email">
                        </div>
                        <small class="field-hint">Use the email address you registered with.</small>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="password">Password</label>
                        <div class="input-wrap">
                            <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                            <input class="form-input" type="password" name="password" id="password"
                                placeholder="Enter your password"
                                required autocomplete="current-password" style="padding-right:48px;">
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
                            <input type="checkbox" name="remember" <?= $login_remember ? 'checked' : '' ?>>
                            Remember me
                        </label>
                        <a href="user_forgot_pass.php">Forgot password?</a>
                    </div>

                    <button type="submit" class="btn-submit" id="submitBtn">
                        <span>Sign In</span>
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                    </button>
                </form>

                <div class="divider">OR</div>

                <?php if (!registration_open()): ?>
                <p class="login-reg-closed" role="status"><?= htmlspecialchars(registration_closed_message(), ENT_QUOTES, 'UTF-8') ?></p>
                <?php else: ?>
                <a href="register.php" class="btn-register">
                    Create an Account
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </a>
                <?php endif; ?>

                <div class="login-footer">
                    By signing in, you agree to our <a href="#">Terms of Service</a> and<br><a href="#">Privacy Policy</a>.
                    <div class="card-links"><a class="back-link" href="website.php">&larr; Back to programs</a></div>
                </div>
            </div>
        </main>
    </div>

<script>
    function togglePw() {
        const pw = document.getElementById('password');
        const icon = document.getElementById('eye-icon');
        if (pw.type === 'password') {
            pw.type = 'text';
            document.querySelector('.toggle-pw').setAttribute('aria-pressed','true');
            icon.innerHTML = '<path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line>';
        } else {
            pw.type = 'password';
            document.querySelector('.toggle-pw').setAttribute('aria-pressed','false');
            icon.innerHTML = '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>';
        }
    }

    // Handle login loading state
    document.getElementById('loginForm').addEventListener('submit', function(e) {
        // Show full screen overlay
        document.getElementById('loadingOverlay').classList.add('active');

        // Add loading state to button (hides text and icon)
        const btn = document.getElementById('submitBtn');
        btn.classList.add('loading');

        // Eased progress: moves fast, then slows near the end so it never looks "stuck at 100%"
        let progress = 0;
        const progressBar = document.getElementById('progressBarFill');

        window.__loginProgress = setInterval(() => {
            progress += (92 - progress) * 0.04;
            progressBar.style.width = progress.toFixed(1) + '%';
        }, 100);
    });

    // Caps Lock warning on the password field
    (function () {
        const pw = document.getElementById('password');
        const hint = document.getElementById('capsHint');
        const check = e => { hint.hidden = !(e.getModifierState && e.getModifierState('CapsLock')); };
        pw.addEventListener('keydown', check);
        pw.addEventListener('keyup', check);
        pw.addEventListener('blur', () => { hint.hidden = true; });
    })();

    // Browser Back button: reset the loading overlay if the page is restored from cache
    window.addEventListener('pageshow', function (e) {
        if (!e.persisted) return;
        clearInterval(window.__loginProgress);
        document.getElementById('loadingOverlay').classList.remove('active');
        document.getElementById('submitBtn').classList.remove('loading');
        document.getElementById('progressBarFill').style.width = '0%';
    });

    // After a failed attempt, put the cursor in the password field
    <?php if ($login_error): ?>
    document.getElementById('password').focus();
    <?php endif; ?>
</script>

<?php elseif ($page === 'browse'): ?>

    <!-- ============================== BROWSE PROGRAMS ============================== -->
    <nav>
      <div class="nav-logo">PSU <span>Internationalization</span></div>
      <ul class="nav-links">
        <li><a href="?page=browse">Browse Programs</a></li>
        <li><a href="partner_ins.php">Partner Institutions</a></li>
        <li><a href="how_it_works.php">How It Works</a></li>
        <?php if (registration_open()): ?><li><a href="register.php" class="nav-cta">Register Now</a></li><?php endif; ?>
      </ul>
    </nav>

    <section class="hero">
      <div class="hero-inner">
        <div class="hero-eyebrow">Student Mobility &amp; Internship Portal</div>
        <h1>Find your next program, <em>abroad</em>.</h1>
        <p>Discover internships, exchange programs, and research opportunities from partner institutions around the world — open to PSU students.</p>
        <div class="search-bar">
          <input type="text" placeholder="Search by program name, country, or field…" id="searchInput"/>
          <select id="typeFilter">
            <option value="">All Types</option>
            <option value="exchange">Exchange</option>
            <option value="internship">Internship</option>
            <option value="research">Research</option>
            <option value="training">Training</option>
          </select>
          <button onclick="applySearch()">Search Programs</button>
        </div>
        <div class="stats-strip">
          <div class="stat"><strong><?= $totalPrograms ?></strong> Active Programs</div>
          <div class="stat"><strong><?= $totalCountries ?></strong> Partner Countries</div>
          <div class="stat"><strong>130+</strong> Students Placed</div>
        </div>
      </div>
    </section>

    <div class="page-body">
      <aside class="sidebar">
        <div class="filter-card">
          <h3>Program Type</h3>
          <div class="filter-group">
            <label><input type="checkbox" data-filter="type" value="exchange" onchange="filterCards()"> Student Exchange <span class="badge-count"><?= $typeCounts['exchange'] ?></span></label>
            <label><input type="checkbox" data-filter="type" value="internship" onchange="filterCards()"> Internship <span class="badge-count"><?= $typeCounts['internship'] ?></span></label>
            <label><input type="checkbox" data-filter="type" value="research" onchange="filterCards()"> Research <span class="badge-count"><?= $typeCounts['research'] ?></span></label>
            <label><input type="checkbox" data-filter="type" value="training" onchange="filterCards()"> Training <span class="badge-count"><?= $typeCounts['training'] ?></span></label>
          </div>
        </div>

        <div class="filter-card">
          <h3>Country / Region</h3>
          <select id="countryFilter" onchange="filterCards()">
            <option value="">All Countries</option>
            <?php foreach (array_keys($countrySet) as $countryName): ?>
              <option><?= e($countryName) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="filter-card">
          <h3>Duration</h3>
          <div class="filter-group">
            <label><input type="checkbox" onchange="filterCards()"> 1 – 3 months</label>
            <label><input type="checkbox" onchange="filterCards()"> 4 – 6 months</label>
            <label><input type="checkbox" onchange="filterCards()"> 1 semester</label>
            <label><input type="checkbox" onchange="filterCards()"> 1 academic year</label>
          </div>
        </div>

        <div class="filter-card">
          <h3>Funding</h3>
          <div class="filter-group">
            <label><input type="checkbox" data-filter="funding" value="full scholarship" onchange="filterCards()"> With Scholarship</label>
            <label><input type="checkbox" data-filter="funding" value="partial" onchange="filterCards()"> Partially Funded</label>
            <label><input type="checkbox" data-filter="funding" value="self-funded" onchange="filterCards()"> Self-funded</label>
          </div>
        </div>

        <button class="clear-btn" onclick="clearFilters()">Clear all filters</button>
      </aside>

      <main>
        <div class="listings-header">
          <div>
            <h2>Available Programs</h2>
            <span id="resultCount">Showing <?= $totalPrograms ?> of <?= $totalPrograms ?> programs</span>
          </div>
          <select class="sort-select" id="sortSelect">
            <option value="deadline">Sort: Deadline (Soonest)</option>
            <option value="slots">Sort: Most Slots</option>
            <option value="az">Sort: A → Z</option>
          </select>
        </div>

        <?php if ($loadError): ?>
          <div class="programs-empty"><p><?= e($loadError) ?></p></div>
        <?php elseif ($totalPrograms === 0): ?>
          <div class="programs-empty"><p>No programs are available right now. Please check back soon.</p></div>
        <?php else: ?>
          <div id="programList"></div>
          <div class="pagination" id="paginationBar"></div>
        <?php endif; ?>
      </main>
    </div>

    <div class="modal-overlay" id="modalOverlay" onclick="closeModal(event)">
      <div class="modal" id="modalBox">
        <div class="modal-header">
          <div class="modal-logo" id="modalLogo"></div>
          <div>
            <div class="modal-title" id="modalTitle"></div>
            <div class="modal-institution" id="modalInstitution"></div>
            <div class="card-tags" id="modalTags"></div>
          </div>
          <button class="modal-close" onclick="closeModalDirect()" aria-label="Close">✕</button>
        </div>
        <div class="modal-body">
          <div class="modal-section">
            <h4>About this Program</h4>
            <p id="modalDesc"></p>
          </div>
          <div class="modal-section">
            <h4>Program Details</h4>
            <div class="modal-meta" id="modalMeta"></div>
          </div>
          <div class="modal-section">
            <h4>Requirements</h4>
            <ul class="requirements-list" id="modalReqs"></ul>
          </div>
          <a href="#" id="applyLink" class="apply-btn">Apply for this Program</a>
        </div>
      </div>
    </div>

    <footer>
      <strong>PSU Internationalization Management System</strong><br/>
      Pangasinan State University · Office of International Affairs · <a href="#" style="color:rgba(255,255,255,.55)">Contact Us</a>
    </footer>

    <?php if (!$loadError && $totalPrograms > 0): ?>
    <script>
      const rawPrograms = <?= json_encode($programs, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      // Line icons (no emoji), same set as the homepage
      const ICONS = {"exchange": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"m17 1 4 4-4 4\"/><path d=\"M3 11V9a4 4 0 0 1 4-4h14\"/><path d=\"m7 23-4-4 4-4\"/><path d=\"M21 13v2a4 4 0 0 1-4 4H3\"/></svg>", "internship": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><rect x=\"2\" y=\"7\" width=\"20\" height=\"14\" rx=\"2\"/><path d=\"M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2\"/></svg>", "research": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M9 3h6\"/><path d=\"M10 3v6L4 19a2 2 0 0 0 2 3h12a2 2 0 0 0 2-3l-6-10V3\"/><path d=\"M7 15h10\"/></svg>", "training": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M4 19.5A2.5 2.5 0 0 1 6.5 17H20\"/><path d=\"M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z\"/></svg>", "cap": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M22 10 12 5 2 10l10 5 10-5z\"/><path d=\"M6 12v5c3 2 9 2 12 0v-5\"/></svg>", "clock": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><circle cx=\"12\" cy=\"13\" r=\"8\"/><path d=\"M12 9v4l2.5 2\"/><path d=\"M9 2h6\"/></svg>"};
      const TYPE_ICON = { exchange: ICONS.exchange, internship: ICONS.internship, research: ICONS.research, training: ICONS.training };
      const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

      function formatDate(dateStr) {
        if (!dateStr) return 'TBA';
        const d = new Date(dateStr);
        if (isNaN(d)) return 'TBA';
        return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
      }

      function computeDuration(start, end) {
        if (!start || !end) return 'Flexible';
        const s = new Date(start), e = new Date(end);
        if (isNaN(s) || isNaN(e)) return 'Flexible';
        const months = Math.max(1, Math.round((e - s) / (1000 * 60 * 60 * 24 * 30)));
        if (months >= 10) return '1 academic year';
        if (months >= 5) return '1 semester';
        if (months >= 4) return '4 – 6 months';
        return '1 – 3 months';
      }

      function isUrgent(endDate) {
        if (!endDate) return false;
        const days = (new Date(endDate) - new Date()) / (1000 * 60 * 60 * 24);
        return days >= 0 && days <= 14;
      }

      const programs = rawPrograms.map(p => {
        const type = (p.program_type || '').toLowerCase();
        return {
            id: p.id, title: p.program_name, type: type,
            desc: p.description || 'No description available.',
            institution: p.institution_name || 'Partner Institution',
            country: p.country_name || 'Unknown',
            startDate: p.start_date, endDate: p.end_date,
            deadline: formatDate(p.end_date),
            duration: computeDuration(p.start_date, p.end_date),
            emoji: TYPE_ICON[type] || ICONS.cap,
            featured: false, urgent: isUrgent(p.end_date)
        };
      });

      const PER_PAGE = 8;
      let currentPage = 1;
      let filteredPrograms = [...programs];

      function renderPrograms(list, page) {
        currentPage = page || 1;
        filteredPrograms = list;
        const total = list.length;
        const totalPages = Math.max(1, Math.ceil(total / PER_PAGE));
        const start = (currentPage - 1) * PER_PAGE;
        const pageItems = list.slice(start, start + PER_PAGE);
        const container = document.getElementById('programList');
        container.innerHTML = '';

        if (total === 0) {
          container.innerHTML = '<div style="text-align:center;padding:60px 0;color:var(--gray-500);">No programs match your filters. Try adjusting your search.</div>';
          renderPagination(0, 1);
          document.getElementById('resultCount').textContent = 'No programs found';
          return;
        }

        pageItems.forEach(p => {
            const desc = p.desc.length > 120 ? p.desc.substring(0, 120) + "..." : p.desc;
            const card = document.createElement('div');
            card.className = 'program-card' + (p.featured ? ' featured' : '');
            card.onclick = () => openModal(p);

            card.innerHTML = `
                <div class="card-logo">${p.emoji}</div>
                <div class="card-body">
                    <div class="card-top">
                        <div>
                            <div class="card-title">${esc(p.title)}</div>
                            <div class="card-institution">${esc(p.institution)} · ${esc(p.country)}</div>
                        </div>
                        <div style="display:flex;flex-direction:column;align-items:flex-end;gap:6px;flex-shrink:0;">
                            ${p.featured ? '<span class="featured-badge">FEATURED</span>' : ''}
                            <span class="card-deadline${p.urgent ? ' urgent' : ''}">Deadline: ${p.deadline}</span>
                        </div>
                    </div>
                    <div class="card-desc">${esc(desc)}</div>
                    <div class="card-tags">
                        <span class="tag type-${esc(p.type)}">${esc(capitalize(p.type))}</span>
                        <span class="tag">${ICONS.clock} ${esc(p.duration)}</span>
                    </div>
                </div>
            `;
            container.appendChild(card);
        });

        document.getElementById('resultCount').textContent =
          `Showing ${start + 1}–${Math.min(start + PER_PAGE, total)} of ${total} programs`;
        renderPagination(totalPages, currentPage);
        window.scrollTo({ top: 0, behavior: 'smooth' });
      }

      function renderPagination(totalPages, active) {
        const pg = document.getElementById('paginationBar');
        pg.innerHTML = '';
        if (totalPages <= 1) return;

        const btn = (label, page, disabled, isActive) => {
          const b = document.createElement('button');
          b.className = 'page-btn' + (isActive ? ' active' : '');
          b.textContent = label;
          b.disabled = disabled;
          if (!disabled && !isActive) b.onclick = () => renderPrograms(filteredPrograms, page);
          return b;
        };

        pg.appendChild(btn('‹', active - 1, active === 1, false));
        let pages = [];
        if (totalPages <= 7) {
          pages = Array.from({length: totalPages}, (_, i) => i + 1);
        } else {
          pages = [1];
          if (active > 3) pages.push('…');
          for (let i = Math.max(2, active - 1); i <= Math.min(totalPages - 1, active + 1); i++) pages.push(i);
          if (active < totalPages - 2) pages.push('…');
          pages.push(totalPages);
        }
        pages.forEach(p => {
          if (p === '…') {
            const s = document.createElement('span');
            s.textContent = '…';
            s.style.cssText = 'padding:0 6px;color:var(--gray-500);line-height:36px;';
            pg.appendChild(s);
          } else {
            pg.appendChild(btn(p, p, false, p === active));
          }
        });
        pg.appendChild(btn('›', active + 1, active === totalPages, false));
      }

      function openModal(p) {
        document.getElementById('modalLogo').innerHTML = p.emoji;
        document.getElementById('modalTitle').textContent = p.title;
        document.getElementById('modalInstitution').textContent = p.institution + ' · ' + p.country;
        document.getElementById('modalTags').innerHTML = `
          <span class="tag type-${esc(p.type)}">${esc(capitalize(p.type))}</span>
          <span class="tag">${ICONS.clock} ${esc(p.duration)}</span>`;
        document.getElementById('modalDesc').textContent = p.desc;
        document.getElementById('modalMeta').innerHTML = `
          <div class="meta-item"><div class="label">Duration</div><div class="value">${esc(p.duration)}</div></div>
          <div class="meta-item"><div class="label">Application Deadline</div><div class="value">${esc(p.deadline)}</div></div>
          <div class="meta-item"><div class="label">Country</div><div class="value">${esc(p.country)}</div></div>`;
        document.getElementById('applyLink').href = '?page=apply_program&program_id=' + p.id;
        document.getElementById('modalOverlay').classList.add('open');
      }

      function closeModal(e) {
        if (e.target === document.getElementById('modalOverlay')) closeModalDirect();
      }
      function closeModalDirect() {
        document.getElementById('modalOverlay').classList.remove('open');
      }

      function applySearch() {
        const q = document.getElementById('searchInput').value.toLowerCase();
        const type = document.getElementById('typeFilter').value;
        const checkedTypes = [...document.querySelectorAll('.filter-group input[type=checkbox][data-filter=type]:checked')].map(c => c.value);
        const countryVal = document.getElementById('countryFilter').value;

        const filtered = programs.filter(p => {
          const matchQ = !q || p.title.toLowerCase().includes(q) || p.country.toLowerCase().includes(q) || p.institution.toLowerCase().includes(q);
          const matchType = (!type || p.type === type) && (checkedTypes.length === 0 || checkedTypes.includes(p.type));
          const matchCountry = !countryVal || p.country === countryVal;
          return matchQ && matchType && matchCountry;
        });
        renderPrograms(filtered, 1);
      }

      function filterCards() { applySearch(); }

      function clearFilters() {
        document.querySelectorAll('.filter-group input[type=checkbox]').forEach(cb => cb.checked = false);
        document.getElementById('searchInput').value = '';
        document.getElementById('typeFilter').value = '';
        document.getElementById('countryFilter').value = '';
        renderPrograms(programs, 1);
      }

      function capitalize(s) { return s ? s.charAt(0).toUpperCase() + s.slice(1) : ''; }

      document.getElementById('searchInput').addEventListener('keydown', e => {
        if (e.key === 'Enter') applySearch();
      });

      document.getElementById('sortSelect').addEventListener('change', function() {
        const val = this.value;
        const sorted = [...filteredPrograms];
        sorted.sort((a, b) => {
          const da = a.endDate ? new Date(a.endDate) : new Date(8640000000000000);
          const db = b.endDate ? new Date(b.endDate) : new Date(8640000000000000);
          return da - db;
        });
        if (val === 'az') sorted.sort((a, b) => a.title.localeCompare(b.title));
        renderPrograms(sorted, 1);
      });

      renderPrograms(programs, 1);
    </script>
    <?php endif; ?>

<?php endif; ?>

</body>
</html>