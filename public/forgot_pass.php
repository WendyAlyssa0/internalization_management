<?php
declare(strict_types=1);

// Show errors only while developing. Keep this OFF in production.
ini_set('display_errors', '0');
error_reporting(E_ALL);

if (session_status() === PHP_SESSION_NONE) session_start();

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/db.php';

$error   = '';
$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = strtolower(trim($_POST['email'] ?? ''));

    if ($email === '') {
        $error = 'Please enter your email address.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Invalid email format.';
    } else {
        try {
            $pdo = db();

            // 60-second rate limit
            $stmt = $pdo->prepare(
                'SELECT 1 FROM password_resets
                 WHERE email = ? AND created_at > (NOW() - INTERVAL 60 SECOND) LIMIT 1'
            );
            $stmt->execute([$email]);

            if ($stmt->fetchColumn()) {
                $error = 'Please wait a minute before requesting another code.';
            } else {
                $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
                $stmt->execute([$email]);
                $userId = $stmt->fetchColumn();

                // Always show the same message (no email enumeration)
                $message = 'If that email is registered, a 6-digit code has been sent.';

                if ($userId) {
                    // Invalidate previous codes
                    $pdo->prepare('UPDATE password_resets SET used_at = NOW()
                                   WHERE email = ? AND used_at IS NULL')
                        ->execute([$email]);

                    $otp  = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                    $hash = password_hash($otp, PASSWORD_DEFAULT);

                    $pdo->prepare(
                        'INSERT INTO password_resets (user_id, email, otp_hash, expires_at)
                         VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE))'
                    )->execute([$userId, $email, $hash]);

                    // Stash email so the verify step knows who we're working with
                    $_SESSION['reset_email'] = $email;

                    if (!sendPasswordResetOTP($email, $otp) && !MAIL_DEBUG) {
                        $message = 'Could not send the email right now. Please try again later.';
                    }
                }
            }
        } catch (PDOException $e) {
            error_log('[forgot_password] ' . $e->getMessage());
            $error = 'Something went wrong. Please try again.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot Password · PSU Internationalization</title>
    <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,400;9..144,500;9..144,600;9..144,700&family=Inter:wght@400;500;600;700&family=Oswald:wght@400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../asset/css/login.css">
    <link rel="stylesheet" href="../asset/css/responsive.css">
</head>
<body>

<div class="login-card">

    <!-- LEFT PANEL -->
    <div class="login-left">
        <div class="top-line"></div>
        <div class="world-map" aria-hidden="true"></div>

        <svg class="flight-path" viewBox="0 0 480 380" preserveAspectRatio="none" aria-hidden="true">
            <path class="route-line" d="M 40 300 Q 180 60 260 140 T 440 60" />
            <circle class="route-node" cx="40" cy="300" r="4" />
            <circle class="route-node" cx="260" cy="140" r="4" />
            <circle class="route-node route-node--home" cx="440" cy="60" r="5" />
        </svg>

        <div class="left-content">
            <div class="left-eyebrow">Pangasinan State University</div>
            <div class="left-title"><span class="accent">PSU</span><br>Internationalization</div>
            <div class="left-underline"></div>
            <div class="left-sub">Password recovery &mdash; we'll get you back in securely.</div>
        </div>

        <div class="left-footer">
            <div class="left-tagline">Admin Portal &nbsp;·&nbsp; Secure Access</div>
        </div>
    </div>

    <!-- RIGHT PANEL -->
    <div class="login-right">
        <div class="form-header">
            <div class="icon-header" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 6.5 8 6 8-6"/></svg>
            </div>
            <div class="form-title">Reset Password</div>
            <div class="form-subtitle">Enter your email and we'll send you a 6-digit code</div>
        </div>

        <?php if ($error): ?>
            <div class="error" role="alert"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <?php if ($message): ?>
            <div class="success" role="status"><?= htmlspecialchars($message) ?></div>
        <?php endif; ?>

        <form method="POST" novalidate>
            <div class="field">
                <label for="email">Email Address</label>
                <div class="field-wrap">
                    <svg class="icon-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 6.5 8 6 8-6"/></svg>
                    <input type="email" id="email" name="email"
                        placeholder="Enter your email"
                        maxlength="254"
                        required autofocus autocomplete="email">
                </div>
            </div>

            <button type="submit" class="login-btn">
                <span class="btn-label">Send Code</span>
                <svg class="icon-svg btn-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="3" y1="12" x2="21" y2="12"/><polyline points="14 5 21 12 14 19"/></svg>
            </button>
        </form>

        <?php if ($message): ?>
            <a href="verify_otp.php" class="code-link">Enter the 6-digit code &rarr;</a>
        <?php endif; ?>

        <a href="login.php" class="back-link">
            <svg class="icon-svg" style="width:16px;height:16px" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="21" y1="12" x2="3" y2="12"/><polyline points="10 5 3 12 10 19"/></svg>
            Back to Login
        </a>

        <div class="form-footer">
            &copy; <?= date('Y') ?> Pangasinan State University &nbsp;·&nbsp; PSU Internationalization
        </div>
    </div>

</div>

</body>
</html>