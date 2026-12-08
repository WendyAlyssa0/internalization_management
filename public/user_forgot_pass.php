<?php

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* LOAD CONFIGURATION */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/registration.php'; // Allow Applicant Registration toggle
require_once __DIR__ . '/../config/mailer.php';

/* SETTINGS */
const OTP_TTL_MINUTES    = 10;    // how long a code stays valid
const OTP_RESEND_SECONDS = 60;    // minimum gap between codes
const OTP_MAX_TRIES      = 5;     // wrong guesses allowed per code
const OTP_SESSION_TTL    = 900;   // how long the "enter code" screen stays available (seconds)

if (!function_exists('e')) {
    function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}

/** Does password_resets have an `attempts` column? (falls back to a session counter if not) */
function pw_has_attempts_column(PDO $pdo): bool {
    static $has = null;
    if ($has === null) {
        try { $has = (bool)$pdo->query("SHOW COLUMNS FROM password_resets LIKE 'attempts'")->fetch(); }
        catch (Throwable $e) { $has = false; }
    }
    return $has;
}

/** True when a code for this email was created less than OTP_RESEND_SECONDS ago. */
function pw_is_throttled(PDO $pdo, string $email): bool {
    $stmt = $pdo->prepare("SELECT 1 FROM password_resets WHERE email = ? AND created_at > (NOW() - INTERVAL " . OTP_RESEND_SECONDS . " SECOND) LIMIT 1");
    $stmt->execute([$email]);
    return (bool)$stmt->fetchColumn();
}

/** Creates a code and emails it. Does nothing (silently) for unknown emails so accounts cannot be enumerated. */
function pw_issue_otp(PDO $pdo, string $email): void {
    $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
    $stmt->execute([$email]);
    $userId = $stmt->fetchColumn();
    if (!$userId) return;

    // Invalidate earlier unused codes
    $pdo->prepare("UPDATE password_resets SET used_at = NOW() WHERE email = ? AND used_at IS NULL")->execute([$email]);

    $otp  = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $hash = hash('sha256', $email . '|' . $otp);   // only the hash is stored

    $pdo->prepare("
        INSERT INTO password_resets (user_id, email, token_hash, expires_at)
        VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL " . OTP_TTL_MINUTES . " MINUTE))
    ")->execute([$userId, $email, $hash]);

    if (!sendPasswordResetOTP($email, $otp)) {
        error_log('[forgot_password] Failed to send OTP email to: ' . $email);
    }
}

function pw_mask_email(string $email): string {
    [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
    if ($domain === '') return $email;
    $keep = mb_substr($local, 0, min(2, max(1, mb_strlen($local) - 1)));
    return $keep . str_repeat('•', max(2, mb_strlen($local) - mb_strlen($keep))) . '@' . $domain;
}

/* STATE */
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf'];

$error = '';
$step  = 'email';          // email | otp | done
$prefillEmail = '';

$flow = $_SESSION['pw_reset'] ?? null;
if ($flow && (time() - (int)($flow['sent_at'] ?? 0)) > OTP_SESSION_TTL) {
    unset($_SESSION['pw_reset']);
    $flow = null;
}

/* PROCESS REQUESTS */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        $error = 'Your session expired. Please try again.';
    } else {
        $action = (string)($_POST['action'] ?? '');

        try {
            $pdo = db();

            /* ---- 1. Request a code ---- */
            if ($action === 'send') {
                $email = strtolower(trim((string)($_POST['email'] ?? '')));
                $prefillEmail = $email;

                if ($email === '') {
                    $error = 'Please enter your email address.';
                } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $error = 'Invalid email format.';
                } else {
                    if (!pw_is_throttled($pdo, $email)) {
                        pw_issue_otp($pdo, $email);
                    }
                    // Same response whether or not the account exists (and whether or not we just sent one)
                    $_SESSION['pw_reset'] = ['email' => $email, 'sent_at' => time(), 'tries' => 0];
                    $flow = $_SESSION['pw_reset'];
                }

            /* ---- Resend ---- */
            } elseif ($action === 'resend' && $flow) {
                $wait = OTP_RESEND_SECONDS - (time() - (int)$flow['sent_at']);
                if ($wait > 0) {
                    $error = 'Please wait ' . $wait . ' seconds before requesting another code.';
                } else {
                    if (!pw_is_throttled($pdo, $flow['email'])) {
                        pw_issue_otp($pdo, $flow['email']);
                    }
                    $_SESSION['pw_reset']['sent_at'] = time();
                    $_SESSION['pw_reset']['tries']   = 0;
                    $flow = $_SESSION['pw_reset'];
                }

            /* ---- Use a different email ---- */
            } elseif ($action === 'change_email') {
                unset($_SESSION['pw_reset']);
                $flow = null;

            /* ---- 2. Verify the code and set the new password ---- */
            } elseif ($action === 'reset' && $flow) {
                $otp = preg_replace('/\D/', '', (string)($_POST['otp'] ?? ''));
                $pw  = (string)($_POST['password'] ?? '');
                $pw2 = (string)($_POST['confirm_password'] ?? '');

                if (strlen($otp) !== 6) {
                    $error = 'Please enter the 6-digit code.';
                } elseif (strlen($pw) < 8) {
                    $error = 'Password must be at least 8 characters long.';
                } elseif ($pw !== $pw2) {
                    $error = 'Passwords do not match.';
                } else {
                    $email  = $flow['email'];
                    $hasCol = pw_has_attempts_column($pdo);

                    $stmt = $pdo->prepare("
                        SELECT id, user_id, token_hash" . ($hasCol ? ", attempts" : "") . "
                        FROM password_resets
                        WHERE email = ? AND used_at IS NULL AND expires_at > NOW()
                        ORDER BY id DESC LIMIT 1
                    ");
                    $stmt->execute([$email]);
                    $row = $stmt->fetch(PDO::FETCH_ASSOC);

                    $tries = $row ? ($hasCol ? (int)($row['attempts'] ?? 0) : (int)($flow['tries'] ?? 0)) : 0;

                    if (!$row) {
                        $error = 'That code has expired or is no longer valid. Please request a new one.';
                    } elseif ($tries >= OTP_MAX_TRIES) {
                        $pdo->prepare("UPDATE password_resets SET used_at = NOW() WHERE id = ?")->execute([$row['id']]);
                        $error = 'Too many incorrect attempts. Please request a new code.';
                    } elseif (!hash_equals((string)$row['token_hash'], hash('sha256', $email . '|' . $otp))) {
                        $tries++;
                        if ($hasCol) {
                            $pdo->prepare("UPDATE password_resets SET attempts = attempts + 1 WHERE id = ?")->execute([$row['id']]);
                        } else {
                            $_SESSION['pw_reset']['tries'] = $tries;
                        }
                        $left = OTP_MAX_TRIES - $tries;
                        if ($left <= 0) {
                            $pdo->prepare("UPDATE password_resets SET used_at = NOW() WHERE id = ?")->execute([$row['id']]);
                            $error = 'Too many incorrect attempts. Please request a new code.';
                        } else {
                            $error = 'Incorrect code. You have ' . $left . ' attempt' . ($left === 1 ? '' : 's') . ' left.';
                        }
                    } else {
                        $pdo->beginTransaction();
                        $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?")
                            ->execute([password_hash($pw, PASSWORD_DEFAULT), $row['user_id']]);
                        $pdo->prepare("UPDATE password_resets SET used_at = NOW() WHERE id = ?")->execute([$row['id']]);
                        $pdo->commit();

                        unset($_SESSION['pw_reset']);
                        $flow = null;
                        $step = 'done';
                        $_SESSION['csrf'] = bin2hex(random_bytes(32));
                    }
                }
            }

        } catch (Throwable $ex) {
            if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[forgot_password] ' . $ex->getMessage());
            $error = 'Something went wrong. Please try again.';
        }
    }
}

if ($step !== 'done') {
    $step = $flow ? 'otp' : 'email';
}
$resendWait = $flow ? max(0, OTP_RESEND_SECONDS - (time() - (int)$flow['sent_at'])) : 0;

$titles = [
    'email' => ['Reset Password', "Enter your registered email and we'll send you a 6-digit verification code."],
    'otp'   => ['Enter Your Code', 'Type the 6-digit code from your email, then choose a new password.'],
    'done'  => ['Password Updated', 'Your password has been changed successfully.'],
];
$stepNo = ['email' => 1, 'otp' => 2, 'done' => 3][$step];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot Password — PSU Internationalization</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@500;600;700;800&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        /* ===== CSS DESIGN TOKENS ===== */
        :root {
            --psu-navy: #0c1f4a;
            --psu-navy-light: #17306b;
            --psu-gold-deep: #b98512;
            --psu-blue: #1d3f93;
            --psu-gold: #f0b429;
            --psu-gold-light: #f6cf6b;
            
            --bg-main: #eef2f7;
            --white: #ffffff;
            --text-main: #0f172a;
            --text-muted: #475569;
            --text-light: #94a3b8;
            
            --border-light: #e2e8f0;
            --radius-sm: 8px;
            --radius: 12px;
            --radius-lg: 20px;
            --radius-full: 9999px;
            
            --shadow-sm: 0 1px 2px rgba(0,0,0,0.05);
            --shadow-card: 0 20px 40px -10px rgba(12, 31, 74, 0.1), 0 0 0 1px rgba(12, 31, 74, 0.02);
            
            --font-heading: 'Plus Jakarta Sans', sans-serif;
            --font-body: 'Inter', sans-serif;
            --transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
        }

        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        body {
            font-family: var(--font-body);
            background-color: var(--bg-main);
            color: var(--text-main);
            min-height: 100vh;
            display: flex;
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

        /* Decorative Bottom Waves */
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
            font-size: 1.5rem;
            font-weight: 700;
            color: var(--psu-navy);
        }

        .brand .badge {
            background: var(--psu-navy);
            color: var(--white);
            font-size: 1rem;
            font-weight: 800;
            padding: 10px 14px;
            border-radius: var(--radius-sm);
            letter-spacing: 0.5px;
        }

        .brand .divider-line { 
            width: 2px; 
            height: 24px; 
            background: var(--psu-gold); 
            border-radius: 2px;
        }

        .hero-body {
            max-width: 600px;
        }

        .eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 12px;
            background: var(--white);
            border: 1px solid rgba(240, 180, 41, 0.4);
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
            background: url('data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="%23f0b429" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15 15 0 0 1 0 20M12 2a15 15 0 0 0 0 20"/></svg>') no-repeat center;
            display: inline-block;
        }

        .hero h2 {
            font-family: var(--font-heading);
            font-size: 4rem;
            line-height: 1.1;
            font-weight: 800;
            color: var(--psu-navy);
            letter-spacing: -1.5px;
            margin-bottom: 24px;
        }

        .hero h2 em {
            color: var(--psu-gold);
            font-style: normal;
        }

        .hero .lead {
            font-size: 1.15rem;
            color: var(--text-muted);
            line-height: 1.7;
            margin-bottom: 64px;
            max-width: 500px;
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

        .register-card {
            background: var(--white);
            width: 100%;
            max-width: 480px; /* Adjusted for narrower form */
            border-radius: var(--radius-lg);
            padding: 48px;
            box-shadow: var(--shadow-card);
            border: 1px solid rgba(255, 255, 255, 0.5);
            position: relative;
            margin-top: 40px;
            margin-bottom: 40px;
        }

        .register-header {
            text-align: center;
            margin-bottom: 32px;
        }

        .user-plus-icon {
            width: 64px;
            height: 64px;
            background: var(--bg-main);
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 20px;
            position: relative;
        }
        
        .user-plus-icon svg { color: var(--psu-navy); }

        .user-plus-icon::after {
            content: '?';
            position: absolute;
            right: -2px;
            bottom: -2px;
            background: var(--psu-gold);
            color: var(--white);
            width: 22px;
            height: 22px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 14px;
            font-weight: 800;
            border: 2px solid var(--white);
        }

        .register-header h1 {
            font-family: var(--font-heading);
            font-size: 2rem;
            color: var(--psu-navy);
            font-weight: 800;
            margin-bottom: 8px;
        }

        .register-header p {
            color: var(--text-muted);
            font-size: 0.95rem;
            line-height: 1.5;
        }

        /* Alerts */
        .alert-error, .alert-success {
            padding: 16px 20px;
            border-radius: var(--radius-sm);
            font-size: 0.9rem;
            margin-bottom: 24px;
            display: flex;
            align-items: flex-start;
            gap: 12px;
            line-height: 1.4;
        }

        .alert-error {
            background: #fef2f2;
            color: #b91c1c;
            border: 1px solid #fecaca;
        }

        .alert-success {
            background: #ecfdf5;
            color: #047857;
            border: 1px solid #a7f3d0;
        }

        .alert-success svg, .alert-error svg {
            flex-shrink: 0;
            margin-top: 2px;
        }

        /* Forms */
        .form-group {
            display: flex;
            flex-direction: column;
            gap: 8px;
            margin-bottom: 24px;
        }

        .form-label {
            font-size: 0.85rem;
            font-weight: 600;
            color: var(--psu-navy);
        }

        .input-wrap {
            position: relative;
            display: flex;
            align-items: center;
        }

        .lead-ic {
            position: absolute;
            left: 16px;
            width: 20px;
            height: 20px;
            color: var(--text-light);
            pointer-events: none;
            z-index: 1;
        }

        .form-input {
            width: 100%;
            padding: 14px 16px 14px 48px;
            border: 1px solid var(--border-light);
            border-radius: var(--radius-sm);
            font-family: var(--font-body);
            font-size: 0.95rem;
            color: var(--psu-navy);
            background: var(--white);
            transition: var(--transition);
            outline: none;
        }

        .form-input::placeholder { color: var(--text-light); }

        .form-input:focus {
            border-color: var(--psu-navy);
            box-shadow: 0 0 0 3px rgba(12, 31, 74, 0.08);
        }

        /* Actions */
        .btn-primary {
            width: 100%;
            padding: 16px;
            border-radius: var(--radius-sm);
            font-family: var(--font-body);
            font-size: 1rem;
            font-weight: 600;
            cursor: pointer;
            transition: var(--transition);
            border: none;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            background: var(--psu-navy);
            color: var(--white);
            margin-bottom: 16px;
        }

        .btn-primary:hover {
            background: var(--psu-blue);
            transform: translateY(-1px);
        }

        .btn-secondary {
            display: block;
            width: 100%;
            padding: 14px;
            border-radius: var(--radius-sm);
            font-family: var(--font-body);
            font-size: 0.95rem;
            font-weight: 600;
            text-align: center;
            text-decoration: none;
            color: var(--text-muted);
            background: var(--white);
            border: 1px solid var(--border-light);
            transition: var(--transition);
        }

        .btn-secondary:hover {
            background: var(--bg-main);
            color: var(--psu-navy);
            border-color: var(--psu-navy);
        }

        .login-link {
            text-align: center;
            margin-top: 32px;
            font-size: 0.9rem;
            color: var(--text-muted);
        }

        .login-link a {
            color: var(--psu-gold);
            font-weight: 700;
            text-decoration: none;
            margin-left: 4px;
        }

        .login-link a:hover { text-decoration: underline; }

        /* Responsive */
        @media (max-width: 900px) {
            .page { flex-direction: column; }
            .hero { padding: 100px 24px 40px; align-items: center; text-align: center; }
            .hero-top { top: 30px; left: 50%; transform: translateX(-50%); width: 100%; display: flex; justify-content: center; }
            .hero .lead { margin: 0 auto 40px; }
            .hero-foot { position: relative; bottom: 0; left: 0; margin-top: 40px; }
            .form-side { padding: 0 24px 40px; }
            .register-card { margin-top: 0; padding: 32px 24px; }
            .hero h2 { font-size: 2.5rem; }
        }

        /* ===================== RICHER LAYER (matches website.php) ===================== */
        body{background:linear-gradient(180deg,#f6f8fc,#eaeff8)}
        body::after{display:none}
        :focus-visible{outline:3px solid var(--psu-blue);outline-offset:3px;border-radius:6px}
        .skip-link{position:fixed;top:-60px;left:16px;z-index:10000;background:var(--psu-navy);color:#fff;padding:12px 20px;border-radius:var(--radius-full);font-weight:600;text-decoration:none;transition:top .2s}
        .skip-link:focus{top:12px}

        .hero{
            color:#fff;overflow:hidden;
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
        .eyebrow{background:var(--psu-gold);border:none;color:var(--psu-navy);font-weight:800;letter-spacing:.04em;box-shadow:0 8px 22px -8px rgba(240,180,41,.7)}
        .eyebrow i{background-image:url('data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="%230c1f4a" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15 15 0 0 1 0 20M12 2a15 15 0 0 0 0 20"/></svg>')}
        .hero h2{color:#fff;text-wrap:balance}
        .hero h2 em{color:var(--psu-gold)}
        .hero .lead{color:rgba(255,255,255,.82);margin-bottom:48px}
        .hero-foot{color:rgba(255,255,255,.6)}
        .features{list-style:none;display:flex;gap:16px}
        .features li{flex:1;display:flex;flex-direction:column;align-items:center;text-align:center;gap:10px;background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.18);border-radius:var(--radius-lg);padding:20px 12px;backdrop-filter:blur(8px);transition:var(--transition)}
        .features li:hover{background:rgba(255,255,255,.15);transform:translateY(-4px)}
        .features .ico{width:52px;height:52px;border-radius:50%;background:rgba(240,180,41,.14);color:var(--psu-gold);display:flex;align-items:center;justify-content:center;position:relative}
        .features .num{position:absolute;top:-6px;right:-6px;width:22px;height:22px;border-radius:50%;background:var(--psu-gold);color:var(--psu-navy);font:800 .72rem var(--font-heading);display:flex;align-items:center;justify-content:center}
        .features strong{font:700 .95rem var(--font-heading);color:#fff;line-height:1.3}

        .register-card{border-top:5px solid var(--psu-gold);box-shadow:0 30px 60px -15px rgba(12,31,74,.28),0 0 0 1px rgba(12,31,74,.05)}
        .user-plus-icon{background:linear-gradient(135deg,var(--psu-navy),var(--psu-blue));box-shadow:0 12px 26px -10px rgba(12,31,74,.6)}
        .user-plus-icon svg{color:var(--psu-gold)}
        .user-plus-icon::after{content:'?';color:var(--psu-navy)}
        .form-input{background:#f8fafd;border-color:#dbe3ef}
        .form-input:hover{border-color:#b8c6dc}
        .form-input:focus{border-color:var(--psu-blue);background:#fff;box-shadow:0 0 0 3px rgba(29,63,147,.14)}
        .lead-ic{transition:color .2s}
        .input-wrap:focus-within .lead-ic{color:var(--psu-blue)}
        .btn-primary{background:linear-gradient(135deg,var(--psu-navy),var(--psu-blue));box-shadow:0 10px 24px -8px rgba(12,31,74,.55)}
        .btn-primary:hover{background:linear-gradient(135deg,var(--psu-navy-light),var(--psu-blue))}
        .btn-primary:disabled{opacity:.65;cursor:not-allowed;transform:none}
        .btn-secondary:hover{background:var(--psu-blue);color:#fff;border-color:var(--psu-blue)}
        .login-link a{color:var(--psu-blue)}
        .login-link{padding-top:20px;border-top:1px solid var(--border-light)}
        .alert-success{flex-direction:column;gap:6px}
        .alert-success .row{display:flex;gap:12px;align-items:flex-start}
        .alert-success .tip{font-size:.82rem;color:#065f46;padding-left:32px}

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

        @media (max-width:900px){
            .hero{border-radius:0 0 32px 32px;padding-bottom:56px}
            .features{display:none}
            .form-side{margin-top:-24px}
            .hero-art{right:-150px;top:-60px;width:420px;opacity:.6}
        }

        /* ===================== OTP FLOW ===================== */
        .otp-stepper{display:flex;align-items:center;justify-content:center;gap:10px;margin-bottom:26px}
        .otp-stepper .st{display:flex;align-items:center;gap:8px;font-size:.78rem;font-weight:600;color:var(--text-light)}
        .otp-stepper .dot{width:26px;height:26px;border-radius:50%;border:2px solid var(--border-light);background:#fff;display:flex;align-items:center;justify-content:center;font:700 .75rem var(--font-heading);transition:var(--transition)}
        .otp-stepper .st.active{color:var(--psu-blue)}
        .otp-stepper .st.active .dot{background:linear-gradient(135deg,var(--psu-navy),var(--psu-blue));border-color:var(--psu-blue);color:#fff}
        .otp-stepper .st.done .dot{background:var(--psu-gold);border-color:var(--psu-gold-deep);color:var(--psu-navy)}
        .otp-stepper .bar{width:28px;height:2px;background:var(--border-light);border-radius:2px}
        .otp-stepper .bar.fill{background:var(--psu-gold)}
        .sent-to{font-size:.9rem;color:var(--text-muted);text-align:center;margin-bottom:18px;line-height:1.55}
        .sent-to strong{color:var(--psu-navy)}
        .otp-row{display:flex;gap:10px;justify-content:center}
        .otp-box{width:52px;height:60px;text-align:center;font:700 1.6rem var(--font-heading);color:var(--psu-navy);border:1.5px solid #dbe3ef;border-radius:var(--radius);background:#f8fafd;outline:none;transition:var(--transition);padding:0}
        .otp-box:focus{border-color:var(--psu-blue);background:#fff;box-shadow:0 0 0 3px rgba(29,63,147,.14)}
        .otp-box.filled{border-color:var(--psu-blue);background:#fff}
        .otp-error{display:none;text-align:center;font-size:.8rem;color:#b91c1c;font-weight:600;margin-top:10px}
        .otp-error.show{display:block}
        .pw-wrap .form-input{padding-right:48px}
        .toggle-pw{position:absolute;right:14px;background:none;border:none;cursor:pointer;color:var(--text-light);display:flex;padding:4px}
        .toggle-pw:hover{color:var(--psu-blue)}
        .match-text{font-size:.75rem;font-weight:600;min-height:1.1em}
        .match-text.ok{color:#047857}.match-text.bad{color:#b91c1c}
        .field-hint{font-size:.78rem;color:var(--text-light)}
        .otp-actions{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-top:6px;flex-wrap:wrap}
        .link-btn{background:none;border:none;font:600 .85rem var(--font-body);color:var(--psu-blue);cursor:pointer;padding:6px 2px;text-decoration:none}
        .link-btn:hover:not(:disabled){text-decoration:underline}
        .link-btn:disabled{color:var(--text-light);cursor:not-allowed}
        .done-state{text-align:center;padding:6px 0 4px}
        .done-ic{width:84px;height:84px;margin:0 auto 18px;border-radius:50%;background:linear-gradient(135deg,var(--psu-navy),var(--psu-blue));color:var(--psu-gold);display:flex;align-items:center;justify-content:center;box-shadow:0 16px 30px -12px rgba(12,31,74,.6)}
        .done-state p{color:var(--text-muted);margin-bottom:24px;line-height:1.6}
        .btn-primary{text-decoration:none}
        @keyframes shake{0%,100%{transform:translateX(0)}25%{transform:translateX(-6px)}75%{transform:translateX(6px)}}
        .shake{animation:shake .35s ease}
        @media (max-width:480px){.otp-box{width:44px;height:54px;font-size:1.4rem}.otp-row{gap:7px}.otp-stepper .lbl{display:none}}
        @media (prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}}
    </style>
    <link rel="stylesheet" href="../asset/css/responsive.css">
</head>
<body>

<a class="skip-link" href="#main-card">Skip to form</a>

<div class="page">
    <!-- LEFT HERO SECTION -->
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
            <div class="eyebrow"><i></i> Account Recovery</div>
            <h2>We've got you <em>covered</em>.</h2>
            <p class="lead">Don't worry if you've forgotten your password. Enter your registered email address and we'll send you a 6-digit code to verify it's you.</p>
            <ul class="features">
                <li><div class="ico"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M22 7l-10 6L2 7"/></svg><span class="num">1</span></div><strong>Enter your<br>email</strong></li>
                <li><div class="ico"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="M9 12l2 2 4-4"/></svg><span class="num">2</span></div><strong>Enter the<br>6-digit code</strong></li>
                <li><div class="ico"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg><span class="num">3</span></div><strong>Set a new<br>password</strong></li>
            </ul>
        </div>

        <div class="hero-foot">&copy; <?= date('Y') ?> Pangasinan State University &middot; Internationalization Office</div>
    </aside>

    <!-- RIGHT FORM CARD -->
    <main class="form-side">
        <div class="register-card" id="main-card">

            <div class="otp-stepper" aria-label="Progress">
                <div class="st <?= $stepNo === 1 ? 'active' : 'done' ?>"><div class="dot"><?= $stepNo > 1 ? '✓' : '1' ?></div><span class="lbl">Email</span></div>
                <div class="bar <?= $stepNo > 1 ? 'fill' : '' ?>"></div>
                <div class="st <?= $stepNo === 2 ? 'active' : ($stepNo > 2 ? 'done' : '') ?>"><div class="dot"><?= $stepNo > 2 ? '✓' : '2' ?></div><span class="lbl">Verify</span></div>
                <div class="bar <?= $stepNo > 2 ? 'fill' : '' ?>"></div>
                <div class="st <?= $stepNo === 3 ? 'active' : '' ?>"><div class="dot">3</div><span class="lbl">Done</span></div>
            </div>

            <div class="register-header">
                <div class="user-plus-icon">
                    <?php if ($step === 'done'): ?>
                        <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                    <?php elseif ($step === 'otp'): ?>
                        <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="M9 12l2 2 4-4"/></svg>
                    <?php else: ?>
                        <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                    <?php endif; ?>
                </div>
                <h1><?= e($titles[$step][0]) ?></h1>
                <p><?= e($titles[$step][1]) ?></p>
            </div>

            <?php if ($error): ?>
                <div class="alert-error" role="alert" id="serverError">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    <div><?= e($error) ?></div>
                </div>
            <?php endif; ?>

            <?php if ($step === 'email'): ?>

                <form method="POST" id="emailForm">
                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="send">
                    <div class="form-group">
                        <label class="form-label" for="email">Email Address</label>
                        <div class="input-wrap">
                            <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M22 7l-10 6L2 7"/></svg>
                            <input class="form-input" type="email" name="email" id="email" placeholder="e.g. juan.delacruz@psu.edu.ph" required autofocus autocomplete="email" autocapitalize="off" spellcheck="false" value="<?= e($prefillEmail) ?>">
                        </div>
                    </div>
                    <button type="submit" class="btn-primary" id="sendBtn">
                        <span>Send Verification Code</span>
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                    </button>
                    <a href="user_login.php" class="btn-secondary">Back to Login</a>
                </form>

            <?php elseif ($step === 'otp'): ?>

                <p class="sent-to">If <strong><?= e(pw_mask_email($flow['email'])) ?></strong> is registered, we've sent a 6-digit code. It expires in <?= OTP_TTL_MINUTES ?> minutes. Can&rsquo;t find it? Check your spam folder.</p>

                <form method="POST" id="resetForm" novalidate>
                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="reset">
                    <input type="hidden" name="otp" id="otpValue">

                    <div class="form-group">
                        <label class="form-label" id="otpLabel">Verification code</label>
                        <div class="otp-row" role="group" aria-labelledby="otpLabel">
                            <?php for ($i = 0; $i < 6; $i++): ?>
                                <input class="otp-box" type="text" inputmode="numeric" pattern="[0-9]*" maxlength="6" aria-label="Digit <?= $i + 1 ?>" <?= $i === 0 ? 'autocomplete="one-time-code" autofocus' : 'autocomplete="off"' ?>>
                            <?php endfor; ?>
                        </div>
                        <div class="otp-error" id="otpError" role="alert">Please enter all 6 digits.</div>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="pw">New password</label>
                        <div class="input-wrap pw-wrap">
                            <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                            <input class="form-input" type="password" name="password" id="pw" minlength="8" required autocomplete="new-password" placeholder="At least 8 characters">
                            <button type="button" class="toggle-pw" id="togglePw" aria-label="Show or hide passwords" aria-pressed="false">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                            </button>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="pw2">Confirm new password</label>
                        <div class="input-wrap">
                            <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                            <input class="form-input" type="password" name="confirm_password" id="pw2" required autocomplete="new-password" placeholder="Re-enter your password">
                        </div>
                        <div class="match-text" id="matchText" aria-live="polite"></div>
                    </div>

                    <button type="submit" class="btn-primary" id="resetBtn">
                        <span>Reset Password</span>
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                    </button>
                </form>

                <div class="otp-actions">
                    <form method="POST">
                        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="resend">
                        <button type="submit" class="link-btn" id="resendBtn" <?= $resendWait > 0 ? 'disabled' : '' ?>>Resend code</button>
                    </form>
                    <form method="POST">
                        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="change_email">
                        <button type="submit" class="link-btn">Use a different email</button>
                    </form>
                </div>

            <?php else: ?>

                <div class="done-state">
                    <div class="done-ic"><svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></div>
                    <p>You can now log in with your new password.</p>
                    <a href="user_login.php" class="btn-primary">Go to Login</a>
                </div>

            <?php endif; ?>

            <?php if ($step !== 'done' && registration_open()): ?>
            <div class="login-link">
                Don't have an account? <a href="register.php">Create one</a>
            </div>
            <?php endif; ?>
        </div>
    </main>
</div>

<script>
(function () {
    const RESEND_WAIT = <?= (int)$resendWait ?>;

    /* ---------- Step 1: prevent double submit ---------- */
    const emailForm = document.getElementById('emailForm');
    if (emailForm) {
        emailForm.addEventListener('submit', function () {
            const b = document.getElementById('sendBtn');
            b.disabled = true;
            b.querySelector('span').textContent = 'Sending…';
        });
    }

    /* ---------- Step 2: OTP boxes ---------- */
    const boxes = Array.from(document.querySelectorAll('.otp-box'));
    const hidden = document.getElementById('otpValue');
    const resetForm = document.getElementById('resetForm');

    if (boxes.length && hidden && resetForm) {
        const otpError = document.getElementById('otpError');

        const sync = () => {
            hidden.value = boxes.map(b => b.value).join('');
            boxes.forEach(b => b.classList.toggle('filled', !!b.value));
            if (hidden.value.length === 6) otpError.classList.remove('show');
        };
        const fillFrom = (start, digits) => {
            digits.split('').forEach((c, k) => { if (boxes[start + k]) boxes[start + k].value = c; });
            sync();
            boxes[Math.min(start + digits.length, 5)].focus();
        };

        boxes.forEach((b, i) => {
            b.addEventListener('input', () => {
                const digits = b.value.replace(/\D/g, '');
                if (digits.length > 1) { b.value = ''; fillFrom(i, digits.slice(0, 6 - i)); return; }  // SMS/autofill or paste
                b.value = digits;
                sync();
                if (digits && i < 5) boxes[i + 1].focus();
            });
            b.addEventListener('keydown', e => {
                if (e.key === 'Backspace' && !b.value && i > 0) { boxes[i - 1].value = ''; boxes[i - 1].focus(); sync(); }
                else if (e.key === 'ArrowLeft' && i > 0) boxes[i - 1].focus();
                else if (e.key === 'ArrowRight' && i < 5) boxes[i + 1].focus();
            });
            b.addEventListener('paste', e => {
                e.preventDefault();
                const d = ((e.clipboardData || window.clipboardData).getData('text') || '').replace(/\D/g, '').slice(0, 6);
                if (d) fillFrom(0, d);
            });
            b.addEventListener('focus', () => b.select());
        });

        /* password visibility + match feedback */
        const pw = document.getElementById('pw'), pw2 = document.getElementById('pw2'), match = document.getElementById('matchText');
        const toggle = document.getElementById('togglePw');
        toggle.addEventListener('click', () => {
            const show = pw.type === 'password';
            pw.type = pw2.type = show ? 'text' : 'password';
            toggle.setAttribute('aria-pressed', String(show));
        });
        const check = () => {
            if (!pw2.value) { match.textContent = ''; match.className = 'match-text'; pw2.setCustomValidity(''); return; }
            const ok = pw.value === pw2.value;
            match.textContent = ok ? '✓ Passwords match' : 'Passwords do not match';
            match.className = 'match-text ' + (ok ? 'ok' : 'bad');
            pw2.setCustomValidity(ok ? '' : 'Passwords do not match.');
        };
        pw.addEventListener('input', check);
        pw2.addEventListener('input', check);

        /* submit: validate code + passwords first */
        resetForm.addEventListener('submit', e => {
            sync();
            if (hidden.value.length !== 6) {
                e.preventDefault();
                otpError.classList.add('show');
                const row = document.querySelector('.otp-row');
                row.classList.remove('shake'); void row.offsetWidth; row.classList.add('shake');
                (boxes.find(b => !b.value) || boxes[0]).focus();
                return;
            }
            if (!resetForm.checkValidity()) { e.preventDefault(); resetForm.reportValidity(); return; }
            const btn = document.getElementById('resetBtn');
            btn.disabled = true;
            btn.querySelector('span').textContent = 'Resetting…';
        });

        /* After a wrong code, clear the boxes and refocus */
        if (document.getElementById('serverError')) boxes[0].focus();

        /* resend countdown */
        const resendBtn = document.getElementById('resendBtn');
        if (resendBtn && RESEND_WAIT > 0) {
            let left = RESEND_WAIT;
            const tick = () => {
                if (left <= 0) { resendBtn.disabled = false; resendBtn.textContent = 'Resend code'; return; }
                resendBtn.textContent = 'Resend code in ' + left + 's';
                left--;
                setTimeout(tick, 1000);
            };
            tick();
        }
    }

    /* Browser Back button: undo any "Sending…" state */
    window.addEventListener('pageshow', e => {
        if (!e.persisted) return;
        ['sendBtn', 'resetBtn'].forEach(id => { const b = document.getElementById(id); if (b) b.disabled = false; });
    });
})();
</script>

</body>
</html>