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
        .hero-art{animation:fpSpin 90s linear infinite;transform-origin:50% 50%}
        .hero-art path{animation:fpDash 3s linear infinite}
        @keyframes fpSpin{to{transform:rotate(360deg)}}
        @keyframes fpDash{to{stroke-dashoffset:-22}}
        .eyebrow{gap:10px}
        .eyebrow::before{content:'';width:8px;height:8px;border-radius:50%;background:var(--psu-navy);animation:fpPulse 2.2s ease-out infinite}
        @keyframes fpPulse{0%{box-shadow:0 0 0 0 rgba(12,31,74,.45)}80%,100%{box-shadow:0 0 0 8px rgba(12,31,74,0)}}
        /* the three steps float one after another, with a gold line linking them */
        .features{position:relative}
        .features li{background:rgba(255,255,255,.10);border:1px solid rgba(255,255,255,.24);animation:fpFloat 5s ease-in-out infinite;position:relative;z-index:1}
        .features li:nth-child(2){animation-delay:-1.6s}.features li:nth-child(3){animation-delay:-3.2s}
        .features li:hover{background:rgba(255,255,255,.18)}
        .features .ico{background:var(--psu-gold);color:var(--psu-navy);box-shadow:0 10px 20px -10px rgba(240,180,41,.9)}
        .features .num{background:#fff;color:var(--psu-blue);box-shadow:0 0 0 2px var(--psu-gold)}
        @keyframes fpFloat{0%,100%{translate:0 0}50%{translate:0 -8px}}

        /* Card */
        .register-card{border-top:none;overflow:hidden;box-shadow:0 30px 60px -18px rgba(12,31,74,.35),0 0 0 1px rgba(29,63,147,.08)}
        .register-card::before{content:'';position:absolute;left:0;right:0;top:0;height:5px;background:linear-gradient(90deg,var(--psu-blue),var(--psu-blue-2) 55%,var(--psu-gold))}
        .user-plus-icon{background:linear-gradient(160deg,var(--psu-blue-2),var(--psu-blue));box-shadow:0 0 0 6px #eef3fb,0 14px 28px -12px rgba(29,63,147,.8);animation:fpFloat 4.5s ease-in-out infinite}
        .register-header h1,.form-label{color:var(--psu-navy)}
        .form-input{background:#f7f9fc;border-color:#d3ddef;border-radius:12px}
        .form-input:hover{border-color:#b9c6df}
        .form-input:focus{border-color:var(--psu-blue);box-shadow:0 0 0 4px rgba(29,63,147,.14);background:#fff}
        .btn-primary{position:relative;overflow:hidden;border-radius:999px;background:linear-gradient(180deg,var(--psu-blue-2),var(--psu-blue));border-bottom:3px solid var(--psu-gold);box-shadow:0 12px 26px -10px rgba(29,63,147,.6)}
        .btn-primary:hover{background:linear-gradient(180deg,#2755b5,#17306b)}
        .btn-primary::after{content:'';position:absolute;top:0;bottom:0;left:-60%;width:40%;transform:skewX(-20deg);
          background:linear-gradient(90deg,transparent,rgba(255,255,255,.45),transparent);transition:left .6s ease;pointer-events:none}
        .btn-primary:hover::after{left:120%}
        .btn-primary svg{transition:transform .25s}.btn-primary:hover svg{transform:translateX(4px)}
        .btn-secondary{border-radius:999px;border:1.5px dashed #b9c6df;color:var(--psu-blue)}
        .btn-secondary:hover{background:var(--psu-blue);border-style:solid;border-color:var(--psu-blue);color:#fff}
        .login-link a,.link-btn{color:var(--psu-blue)}
        /* stepper: active dot uses the login gradient, the line fills in gold */
        .otp-stepper .st.active .dot{background:linear-gradient(160deg,var(--psu-blue-2),var(--psu-blue));border-color:var(--psu-blue);box-shadow:0 0 0 4px rgba(29,63,147,.14)}
        .otp-stepper .bar{width:34px;height:3px}
        .otp-stepper .bar.fill{background:linear-gradient(90deg,var(--psu-gold),var(--psu-gold-light))}
        /* code boxes */
        .otp-box{border-color:#d3ddef;background:#f7f9fc;border-radius:14px;transition:transform .15s,border-color .2s,box-shadow .2s}
        .otp-box:focus{border-color:var(--psu-blue);box-shadow:0 0 0 4px rgba(29,63,147,.14);transform:translateY(-2px)}
        .otp-box.filled{border-color:var(--psu-blue);background:#fff;box-shadow:inset 0 -3px 0 var(--psu-gold)}
        .done-ic{background:linear-gradient(160deg,var(--psu-blue-2),var(--psu-blue));box-shadow:0 0 0 8px #eef3fb,0 16px 30px -12px rgba(29,63,147,.7)}
        ::selection{background:var(--psu-gold);color:var(--psu-navy)}
        @media (max-width:480px){.eyebrow::before{display:none}}
        @media (prefers-reduced-motion:reduce){.hero-art,.hero-art path,.features li,.user-plus-icon,.eyebrow::before{animation:none}}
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