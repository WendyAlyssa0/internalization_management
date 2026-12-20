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

<style>
    /* Security settings: clean style (same as Home and Profile). Scoped under .st-page. */
    html body .st-page, html body .st-page * { box-sizing: border-box; }
    html body section.content-card.st-page {
        --st-navy: #0c1f4a; --st-blue: #1d3f93; --st-blue2: #2f62c9; --st-line: #e3e9f3; --st-tint: #eef3fb; --st-muted: #64748b;
        max-width: 680px; padding: 0 !important; overflow: hidden; background: #fff !important;
        border: 1px solid var(--st-line) !important; border-radius: 16px !important;
        box-shadow: 0 1px 2px rgba(12, 31, 74, .04), 0 8px 24px -18px rgba(12, 31, 74, .25) !important;
    }
    html body .st-page .st-header { display: flex; align-items: center; gap: 16px; padding: 22px 26px; border-bottom: 1px solid #edf1f7; }
    html body .st-page .st-tile { width: 48px; height: 48px; flex: 0 0 48px; display: grid; place-items: center; border-radius: 14px; background: var(--st-tint); color: var(--st-blue); font-size: 1.15rem; }
    html body .st-page .st-header h2 { margin: 0 0 4px; color: var(--st-navy); font-family: var(--font-heading); font-size: clamp(1.3rem, 2.2vw, 1.6rem); font-weight: 800; }
    html body .st-page .st-header p { margin: 0; color: var(--st-muted); font-size: .9rem; }
    html body .st-page .st-body { padding: 22px 26px 26px; }

    html body .st-page .alert-box { display: flex; align-items: center; gap: 12px; padding: 12px 16px; margin-bottom: 20px; border-radius: 12px; font-size: .9rem; font-weight: 600; border: 1px solid; }
    html body .st-page .alert-success { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
    html body .st-page .alert-error { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }

    html body .st-page .settings-form { display: flex; flex-direction: column; gap: 18px; }
    html body .st-page .form-group { display: flex; flex-direction: column; gap: 6px; }
    html body .st-page .form-label { font-size: .82rem; font-weight: 700; color: var(--st-navy); }
    html body .st-page .input-wrapper { position: relative; display: flex; align-items: center; }
    html body .st-page .lead-icon { position: absolute; left: 14px; width: 18px; height: 18px; color: #94a3b8; pointer-events: none; transition: color .2s; }
    html body .st-page .form-control { width: 100%; padding: 11px 46px 11px 44px; border: 1px solid #d3ddef; border-radius: 10px; font: inherit; font-size: .92rem; color: var(--st-navy); background: #fff; outline: none; transition: border-color .2s, box-shadow .2s; }
    html body .st-page .form-control:focus { border-color: var(--st-blue2); box-shadow: 0 0 0 3px rgba(47, 98, 201, .15); }
    html body .st-page .input-wrapper:focus-within .lead-icon { color: var(--st-blue2); }
    html body .st-page .toggle-password { position: absolute; right: 6px; width: 34px; height: 34px; display: grid; place-items: center; padding: 0; border: 0; border-radius: 8px; background: transparent; color: #64748b; cursor: pointer; transition: background .2s, color .2s; }
    html body .st-page .toggle-password:hover, html body .st-page .toggle-password[aria-pressed="true"] { background: var(--st-tint); color: var(--st-blue); }

    html body .st-page .st-strength { display: grid; grid-template-columns: repeat(4, 1fr); gap: 4px; margin-top: 4px; }
    html body .st-page .st-strength span { height: 5px; border-radius: 99px; background: #e7edf7; transition: background .2s; }
    html body .st-page .st-strength[data-level="1"] span:nth-child(-n+1) { background: #dc2626; }
    html body .st-page .st-strength[data-level="2"] span:nth-child(-n+2) { background: #f59e0b; }
    html body .st-page .st-strength[data-level="3"] span:nth-child(-n+3) { background: #2f62c9; }
    html body .st-page .st-strength[data-level="4"] span { background: #16a34a; }
    html body .st-page .st-hint { font-size: .76rem; color: var(--st-muted); min-height: 1em; }
    html body .st-page .st-hint.ok { color: #047857; font-weight: 700; }
    html body .st-page .st-hint.bad { color: #b91c1c; font-weight: 700; }

    html body .st-page .btn-submit { display: inline-flex; align-items: center; justify-content: center; gap: 8px; width: 100%; margin-top: 4px; padding: 12px; border: 0; border-radius: 10px; background: var(--st-blue); color: #fff; font: 700 .95rem var(--font-heading); cursor: pointer; transition: background .2s; }
    html body .st-page .btn-submit i { color: #f6cf6b; }
    html body .st-page .btn-submit:hover { background: var(--st-blue2); }
    html body .st-page .btn-submit:focus-visible, html body .st-page .toggle-password:focus-visible { outline: 3px solid #f6cf6b; outline-offset: 2px; }
    html body .st-page .st-tip { margin: 18px 0 0; padding: 11px 14px; border-radius: 10px; background: var(--st-tint); color: var(--st-navy); font-size: .84rem; line-height: 1.5; }
    html body .st-page .st-tip i { color: var(--st-blue); margin-right: 4px; }
    html body .st-page .st-tip a { color: var(--st-blue); font-weight: 700; }

    /* Inbound: account details and temporary-password notice */
    html body .st-page .st-temp { display: flex; gap: 12px; align-items: flex-start; margin: 0 0 20px; padding: 12px 14px; border-radius: 12px; background: #fffbeb; border: 1px solid #fde68a; color: #78350f; font-size: .87rem; line-height: 1.5; }
    html body .st-page .st-temp i { margin-top: 3px; color: #b45309; }
    html body .st-page .st-temp strong { color: #92400e; }
    html body .st-page .st-section { margin: 0 0 12px; font-family: var(--font-heading); font-size: .98rem; font-weight: 800; color: var(--st-navy); }
    html body .st-page .st-facts { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; margin: 0 0 8px; }
    html body .st-page .st-facts div { padding: 10px 12px; border-radius: 10px; background: #f8fafd; border: 1px solid #edf1f7; min-width: 0; }
    html body .st-page .st-facts .wide { grid-column: 1 / -1; }
    html body .st-page .st-facts dt { font-size: .7rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--st-muted); }
    html body .st-page .st-facts dd { margin: 2px 0 0; font-weight: 700; font-size: .9rem; color: var(--st-navy); overflow-wrap: anywhere; }
    html body .st-page .st-managed { margin: 0 0 22px; font-size: .8rem; color: var(--st-muted); }
    html body .st-page .st-managed i { color: var(--st-blue); margin-right: 4px; }
    html body .st-page .st-divider { height: 1px; margin: 0 0 20px; background: #edf1f7; border: 0; }

    @media (max-width: 600px) {
        html body .st-page .st-facts { grid-template-columns: 1fr; }
        html body .st-page .st-header { padding: 18px 16px; }
        html body .st-page .st-body { padding: 18px 16px 22px; }
    }
</style>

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

<script>
(function () {
    /* Show / hide password */
    document.querySelectorAll('.st-page .toggle-password').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var input = document.getElementById(btn.dataset.for);
            if (!input) return;
            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            btn.setAttribute('aria-pressed', show ? 'true' : 'false');
            btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            btn.title = show ? 'Hide password' : 'Show password';
            var icon = btn.querySelector('i');
            if (icon) icon.className = 'fa-regular ' + (show ? 'fa-eye-slash' : 'fa-eye');
        });
    });

    /* Strength and match */
    var pw = document.getElementById('new-password'), pc = document.getElementById('confirm-password');
    var meter = document.getElementById('stStrength'), text = document.getElementById('stStrengthText'), match = document.getElementById('stMatch');
    function strength(v) {
        if (!v) return 0;
        var s = 0;
        if (v.length >= 8) s++;
        if (v.length >= 12) s++;
        if (/[a-z]/.test(v) && /[A-Z]/.test(v)) s++;
        if (/\d/.test(v) && /[^A-Za-z0-9]/.test(v)) s++;
        return Math.max(1, Math.min(4, s));
    }
    function update() {
        var lvl = strength(pw.value);
        meter.dataset.level = lvl;
        text.textContent = 'Strength: ' + ['not set', 'weak', 'fair', 'good', 'strong'][lvl] + (pw.value && pw.value.length < 8 ? ' (at least 8 characters)' : '');
        if (!pc.value) { match.textContent = ''; match.className = 'st-hint'; }
        else if (pc.value === pw.value) { match.textContent = 'Passwords match'; match.className = 'st-hint ok'; }
        else { match.textContent = 'Passwords do not match yet'; match.className = 'st-hint bad'; }
    }
    if (pw && pc && meter && text && match) { pw.addEventListener('input', update); pc.addEventListener('input', update); }
})();
</script>