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

    /* ===================== SAME LOOK AS THE WEBSITE (Dec 2026) =====================
       Login-page palette (blue #2f62c9 → #1d3f93, navy #0c1f4a, gold #f0b429),
       dotted world map, gold accents and gentle motion. Styles only. */
    :root{--psu-navy:#0c1f4a;--psu-navy-light:#17306b;--psu-blue:#1d3f93;--psu-blue-2:#2f62c9;--psu-gold:#f0b429;--psu-gold-light:#f6cf6b;--psu-gold-deep:#b98512;
      --world-dots:url("data:image/png;base64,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")}
    body{background:#eef3fb}
    body::before{background:radial-gradient(rgba(29,63,147,.10) 1px,transparent 1px) 0 0/22px 22px;opacity:1}

    /* Left panel: website banner gradient + world map */
    .hero{background:
        radial-gradient(600px 360px at 88% 10%,rgba(240,180,41,.24),transparent 62%),
        radial-gradient(520px 420px at 0% 100%,rgba(90,140,230,.38),transparent 66%),
        linear-gradient(160deg,var(--psu-blue-2) 0%,var(--psu-blue) 100%)}
    .hero-dots{opacity:.16;background:var(--world-dots) center 62%/120% auto no-repeat;-webkit-mask-image:none;mask-image:none}
    .hero::after{height:5px;background:linear-gradient(90deg,var(--psu-gold),var(--psu-gold-light))}
    .hero h2,.hero .lead,.brand{text-shadow:0 2px 16px rgba(5,15,45,.45)}
    .hero h2 em{color:var(--psu-gold);background:linear-gradient(transparent 70%,rgba(240,180,41,.30) 70%,rgba(240,180,41,.30) 92%,transparent 92%);padding:0 4px}
    .hero .lead{color:rgba(255,255,255,.9)}
    .brand-logo{box-shadow:0 0 0 3px #fff,0 0 0 6px var(--psu-gold)}
    /* globe drawing turns slowly; flight paths flow */
    .hero-art{animation:lgSpin 90s linear infinite;transform-origin:50% 50%}
    .hero-art path{animation:lgDash 3s linear infinite}
    @keyframes lgSpin{to{transform:rotate(360deg)}}
    @keyframes lgDash{to{stroke-dashoffset:-22}}
    /* label with a live dot */
    .eyebrow{gap:10px}
    .eyebrow::before{content:'';width:8px;height:8px;border-radius:50%;background:var(--psu-navy);animation:lgPulse 2.2s ease-out infinite}
    @keyframes lgPulse{0%{box-shadow:0 0 0 0 rgba(12,31,74,.45)}80%,100%{box-shadow:0 0 0 8px rgba(12,31,74,0)}}
    /* feature cards float one after another */
    .features li{background:rgba(255,255,255,.10);border:1px solid rgba(255,255,255,.24);animation:lgFloat 5s ease-in-out infinite}
    .features li:nth-child(2){animation-delay:-1.6s}.features li:nth-child(3){animation-delay:-3.2s}
    .features li:hover{background:rgba(255,255,255,.18)}
    .features .ico{background:var(--psu-gold);color:var(--psu-navy);box-shadow:0 10px 20px -10px rgba(240,180,41,.9)}
    @keyframes lgFloat{0%,100%{translate:0 0}50%{translate:0 -8px}}

    /* Sign-in card */
    .login-card{border-top:none;overflow:hidden;box-shadow:0 30px 60px -18px rgba(12,31,74,.35),0 0 0 1px rgba(29,63,147,.08)}
    .login-card::before{content:'';position:absolute;left:0;right:0;top:0;height:5px;background:linear-gradient(90deg,var(--psu-blue),var(--psu-blue-2) 55%,var(--psu-gold))}
    .user-plus-icon{background:linear-gradient(160deg,var(--psu-blue-2),var(--psu-blue));box-shadow:0 0 0 6px #eef3fb,0 14px 28px -12px rgba(29,63,147,.8);animation:lgFloat 4.5s ease-in-out infinite}
    .login-header h1{color:var(--psu-navy)}
    .form-label{color:var(--psu-navy)}
    .form-input{background:#f7f9fc;border-color:#d3ddef;border-radius:12px}
    .form-input:hover{border-color:#b9c6df}
    .form-input:focus{border-color:var(--psu-blue);box-shadow:0 0 0 4px rgba(29,63,147,.14);background:#fff}
    .btn-submit{background:linear-gradient(180deg,var(--psu-blue-2),var(--psu-blue));border-bottom:3px solid var(--psu-gold);overflow:hidden;box-shadow:0 12px 26px -10px rgba(29,63,147,.6)}
    .btn-submit:hover{background:linear-gradient(180deg,#2755b5,#17306b)}
    .btn-submit::after{content:'';position:absolute;top:0;bottom:0;left:-60%;width:40%;transform:skewX(-20deg);
      background:linear-gradient(90deg,transparent,rgba(255,255,255,.45),transparent);transition:left .6s ease;pointer-events:none}
    .btn-submit:hover::after{left:120%}
    .btn-submit svg{transition:transform .25s}.btn-submit:hover svg{transform:translateX(4px)}
    .btn-register{border:1.5px dashed #b9c6df;color:var(--psu-blue)}
    .btn-register:hover{background:var(--psu-blue);border-style:solid;border-color:var(--psu-blue);color:#fff}
    .divider{color:#8a97b4}
    .form-options a,.login-footer a{color:var(--psu-blue)}
    .back-link:hover{color:var(--psu-blue)}
    ::selection{background:var(--psu-gold);color:var(--psu-navy)}

    /* Loading screen in the same blue */
    .loading-overlay{background:radial-gradient(600px 360px at 85% 10%,rgba(240,180,41,.2),transparent 62%),linear-gradient(160deg,var(--psu-blue-2),var(--psu-blue))}
    .loading-overlay::before{content:'';position:absolute;inset:0;background:var(--world-dots) center/min(1100px,95vw) auto no-repeat;opacity:.14;pointer-events:none}
    .airplane{color:var(--psu-gold)}
    .progress-bar-fill{background:linear-gradient(90deg,var(--psu-gold),var(--psu-gold-light))}
    .loading-subtext{color:rgba(255,255,255,.85)}

    @media (max-width:480px){.eyebrow::before{display:none}.eyebrow{padding:8px 18px;font-size:.82rem}}
    @media (prefers-reduced-motion:reduce){.hero-art,.hero-art path,.features li,.user-plus-icon,.eyebrow::before{animation:none}}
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