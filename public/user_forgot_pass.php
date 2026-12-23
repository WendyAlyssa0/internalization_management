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
    <link rel="stylesheet" href="../asset/css/public/user_forgot_pass.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/public/user_forgot_pass.css') ?>">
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
window.USER_FORGOT_PASS_DATA = {
    RESEND_WAIT: <?= (int)$resendWait ?>,
};
</script>
<script src="../asset/js/public/user_forgot_pass.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/public/user_forgot_pass.js') ?>"></script>

</body>
</html>