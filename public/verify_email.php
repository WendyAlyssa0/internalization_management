<?php
/**
 * public/verify_email.php: opened from the confirmation email sent at sign-up
 * (config/email_verification.php). Confirms the account, or explains why the link
 * no longer works and offers a new one.
 */
declare(strict_types=1);
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/email_verification.php';

$token  = is_string($_GET['token'] ?? null) ? strtolower(trim($_GET['token'])) : '';
$result = ['status' => 'invalid', 'email' => ''];
try {
    $result = ev_verify(db(), $token);
} catch (Throwable $e) {
    error_log('verify_email: ' . $e->getMessage());
    $result = ['status' => 'error', 'email' => ''];
}

$views = [
    'verified' => ['ok',   'Email confirmed', 'Your account is now active. You can log in to the PSU Internationalization portal.'],
    'expired'  => ['warn', 'This link has expired', 'Confirmation links work for ' . EV_LINK_HOURS . ' hours. Send yourself a new one below.'],
    'invalid'  => ['warn', 'This link does not work', 'It may have been used already or replaced by a newer link. If your account is already confirmed, just log in. Otherwise, log in to request a new link.'],
    'error'    => ['warn', 'Something went wrong', 'We could not check the link right now. Please try again in a moment.'],
];
[$tone, $title, $text] = $views[$result['status']] ?? $views['invalid'];
$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title><?= $e($title) ?> · PSU Internationalization</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@600;700;800&family=Inter:wght@400;500;600&display=swap" rel="stylesheet">
    <style>
        *{box-sizing:border-box}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;
             font-family:Inter,system-ui,sans-serif;color:#1e293b;
             background:radial-gradient(700px 380px at 90% 0%,rgba(240,180,41,.18),transparent 60%),linear-gradient(160deg,#0c1f4a,#12296b 60%,#1d3f93)}
        .card{width:100%;max-width:460px;background:#fff;border-radius:20px;padding:36px 32px;text-align:center;
              border-top:5px solid #f0b429;box-shadow:0 25px 50px -12px rgba(4,12,34,.55)}
        .logo{width:64px;height:64px;object-fit:contain;margin-bottom:12px}
        .icon{width:56px;height:56px;border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 16px}
        .icon.ok{background:#dcfce7;color:#15803d}.icon.warn{background:#fef3c7;color:#b45309}
        h1{font:800 1.5rem/1.25 'Plus Jakarta Sans',sans-serif;color:#0c1f4a;margin:0 0 10px}
        p{margin:0 0 22px;line-height:1.6;color:#475569;font-size:.95rem}
        .btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;width:100%;padding:13px 18px;border-radius:999px;border:0;
             background:linear-gradient(135deg,#1d3f93,#0c1f4a);color:#fff;font:600 .95rem Inter,sans-serif;text-decoration:none;cursor:pointer}
        .btn.ghost{background:#fff;color:#0c1f4a;border:1.5px solid #dbe3ef;margin-top:10px}
        form{margin:0}
        small{display:block;margin-top:18px;color:#94a3b8;font-size:.78rem}
    </style>
    <link rel="stylesheet" href="../asset/css/responsive.css">
</head>
<body>
<main class="card" role="main">
    <img class="logo" src="../asset/img/psu_logo.png" alt="PSU logo">
    <div class="icon <?= $e($tone) ?>" aria-hidden="true">
        <?php if ($tone === 'ok'): ?>
            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
        <?php else: ?>
            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
        <?php endif; ?>
    </div>
    <h1><?= $e($title) ?></h1>
    <p><?= $e($text) ?></p>

    <?php if ($result['status'] === 'expired' && $result['email'] !== ''): ?>
        <form method="POST" action="user_login.php?page=login">
            <input type="hidden" name="action" value="resend_verification">
            <input type="hidden" name="email" value="<?= $e($result['email']) ?>">
            <button type="submit" class="btn">Send a new link</button>
        </form>
        <a class="btn ghost" href="user_login.php">Go to login</a>
    <?php else: ?>
        <a class="btn" href="user_login.php">Go to login</a>
    <?php endif; ?>
    <small>PSU Internationalization · Pangasinan State University</small>
</main>
</body>
</html>
