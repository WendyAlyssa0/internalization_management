<?php
if (!isset($pdo, $userId) || !($pdo instanceof PDO)) {
    header('Location: dashboard.php?page=settings');
    exit;
}

$message = '';
$messageType = '';

/* Inbound participants: the office created their account with a temporary password, and their
   details (institution, program, stay) are managed by the office, so this page is their account page. */
if (!isset($user) || !is_array($user)) {
    $st = $pdo->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([$userId]);
    $user = $st->fetch(PDO::FETCH_ASSOC) ?: [];
}
$isInbound = false;
$inboundRec = null;
if (is_file(__DIR__ . '/../config/inbound.php')) {
    require_once __DIR__ . '/../config/inbound.php';
    $isInbound = function_exists('isInboundUser') && isInboundUser($user);
    if ($isInbound && function_exists('inboundRecordForUser')) {
        try {
            $inboundRec = inboundRecordForUser($pdo, (int)$userId) ?: null;
        } catch (Throwable $e) {
            error_log('settings (inbound record): ' . $e->getMessage());
        }
    }
}
$stDay = static fn($d) => (!empty($d) && ($t = strtotime((string)$d)) > 0) ? date('M d, Y', $t) : 'To be confirmed';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $current = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
    $new     = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
    $confirm = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';

    if (!checkCsrf()) {
        $message = 'Your session expired. Please refresh the page and try again.';
        $messageType = 'error';
    } elseif ($current === '' || $new === '' || $confirm === '') {
        $message = 'Please complete all password fields.';
        $messageType = 'error';
    } else {
        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $hash = $stmt->fetchColumn();

        if (!is_string($hash) || !password_verify($current, $hash)) {
            $message = 'Your current password is incorrect.';
            $messageType = 'error';
        } elseif (mb_strlen($new) < 8) {
            $message = 'New password must be at least 8 characters long.';
            $messageType = 'error';
        } elseif ($new !== $confirm) {
            $message = 'New passwords do not match.';
            $messageType = 'error';
        } elseif (hash_equals($current, $new)) {
            $message = 'Choose a new password that is different from your current one.';
            $messageType = 'error';
        } else {
            $stmt = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
            $stmt->execute([password_hash($new, PASSWORD_DEFAULT), $userId]);
            session_regenerate_id(true);   // new session id after a credential change
            $message = $isInbound
                ? 'Your password has been updated. Use it the next time you sign in; the temporary password no longer works.'
                : 'Your password has been updated.';
            $messageType = 'success';
        }
    }
}
$lockSvg = '<svg class="lead-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>';
$pwFields = [
    ['current-password', 'current_password', $isInbound ? 'Current (or temporary) Password' : 'Current Password', 'current-password', 'Enter current password', false],
    ['new-password',     'new_password',     'New Password',         'new-password',     'At least 8 characters',  true],
    ['confirm-password', 'confirm_password', 'Confirm New Password', 'new-password',     'Re-type new password',   true],
];
?>

<link rel="stylesheet" href="../asset/css/user/settings.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/settings.css') ?>">

<section class="content-card st-page" aria-labelledby="settings-title">
    <header class="st-header">
        <div class="st-tile" aria-hidden="true"><i class="fa-solid fa-shield-halved"></i></div>
        <div>
            <h2 id="settings-title"><?= $isInbound ? 'Account &amp; Security' : 'Security Settings' ?></h2>
            <p><?= $isInbound ? 'Your portal account details and password.' : 'Update your account password. Use at least 8 characters.' ?></p>
        </div>
    </header>

    <div class="st-body">
        <?php if ($message): ?>
            <div class="alert-box alert-<?= h($messageType) ?>" role="<?= $messageType === 'success' ? 'status' : 'alert' ?>">
                <i class="fa-solid <?= $messageType === 'success' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>" aria-hidden="true"></i>
                <?= h($message) ?>
            </div>
        <?php endif; ?>

        <?php if ($isInbound): ?>
            <?php if ($messageType !== 'success'): ?>
                <div class="st-temp" role="note"><i class="fa-solid fa-key" aria-hidden="true"></i>
                    <span><strong>Signed in with a temporary password?</strong> The Internationalization Office created your account.
                    Please set your own password below so only you know it.</span>
                </div>
            <?php endif; ?>

            <h3 class="st-section">Your account</h3>
            <dl class="st-facts">
                <div class="wide"><dt>Name</dt><dd><?= h(trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: '—') ?></dd></div>
                <div class="wide"><dt>Sign-in email</dt><dd><?= h($user['email'] ?? '—') ?></dd></div>
                <?php if ($inboundRec): ?>
                    <div><dt>Home institution</dt><dd><?= h(($inboundRec['home_institution'] ?? '') ?: '—') ?></dd></div>
                    <div><dt>Country</dt><dd><?= h(($inboundRec['country_name'] ?? '') ?: '—') ?></dd></div>
                    <div class="wide"><dt>PSU program</dt><dd><?= h(($inboundRec['program_name'] ?? '') ?: 'To be assigned by the office') ?></dd></div>
                    <div><dt>Arrival</dt><dd><?= h($stDay($inboundRec['arrival_date'] ?? null)) ?></dd></div>
                    <div><dt>Departure</dt><dd><?= h($stDay($inboundRec['departure_date'] ?? null)) ?></dd></div>
                <?php endif; ?>
            </dl>
            <p class="st-managed"><i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                These details are managed by the Internationalization Office. Contact the office if anything is wrong.</p>
            <hr class="st-divider">
            <h3 class="st-section">Change password</h3>
        <?php endif; ?>

        <form method="post" class="settings-form">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">

            <?php foreach ($pwFields as [$fid, $fname, $flabel, $fauto, $fph, $fmin]): ?>
                <div class="form-group">
                    <label class="form-label" for="<?= $fid ?>"><?= h($flabel) ?></label>
                    <div class="input-wrapper">
                        <?= $lockSvg ?>
                        <input id="<?= $fid ?>" class="form-control" type="password" name="<?= $fname ?>" autocomplete="<?= $fauto ?>" <?= $fmin ? 'minlength="8"' : '' ?> required placeholder="<?= h($fph) ?>">
                        <button type="button" class="toggle-password" data-for="<?= $fid ?>" aria-pressed="false" aria-label="Show password" title="Show password">
                            <i class="fa-regular fa-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                    <?php if ($fid === 'new-password'): ?>
                        <div class="st-strength" id="stStrength" data-level="0" aria-hidden="true"><span></span><span></span><span></span><span></span></div>
                        <span class="st-hint" id="stStrengthText" aria-live="polite">Strength: not set</span>
                    <?php elseif ($fid === 'confirm-password'): ?>
                        <span class="st-hint" id="stMatch" aria-live="polite"></span>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>

            <button type="submit" class="btn-submit">
                <i class="fa-solid fa-shield-halved" aria-hidden="true"></i> Update Password
            </button>
        </form>

        <p class="st-tip"><i class="fa-solid fa-circle-info" aria-hidden="true"></i>
            A longer password with upper- and lowercase letters, numbers and symbols is stronger.
            <?php if ($isInbound): ?>
                Next: submit your reports on the <a href="?page=post_program">Post-program</a> page.
            <?php else: ?>
                Your personal details are on the <a href="?page=profile">Profile</a> page.
            <?php endif; ?></p>
    </div>
</section>

<script src="../asset/js/user/settings.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/user/settings.js') ?>"></script>