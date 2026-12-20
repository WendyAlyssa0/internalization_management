<?php
declare(strict_types=1);
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth_middleware.php';
requireAdmin();

/* =========================
   ROLE CHECK — normalize both spellings
========================= */
$currentRole = strtolower(trim((string)($_SESSION['user_role'] ?? '')));
$currentRole = str_replace('_', ' ', $currentRole);

if ($currentRole !== 'super admin') {
    http_response_code(403);
    echo '<p style="padding:24px;font-family:Oswald,sans-serif;">Access Denied — Super Admin only.</p>';
    exit;
}

/* =========================
   CSRF
========================= */
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

/* =========================
   HELPERS
========================= */
if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

/* Number settings and their allowed range (same as the form) */
const SETTINGS_NUMBERS = [
    'session_timeout' => [1, 1440],
    'password_length' => [6, 64],
    'login_attempts'  => [1, 20],
    'smtp_port'       => [1, 65535],
];

/* =========================
   SAVE SETTINGS (POST HANDLER)
========================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Verify CSRF
    if (!hash_equals($csrfToken, $_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        die('Invalid CSRF token.');
    }

    try {
        $pdo = db();
        
        // Array of text/number fields
        $fields = [
            'system_name', 'organization', 'academic_year', 'semester',
            'session_timeout', 'password_length', 'login_attempts',
            'maintenance_message', 'smtp_host', 'smtp_port', 'smtp_email', 'smtp_sender',
            // Public website > About Us (the role text is edited on Role of the Office)
            'about_history', 'about_vision', 'about_mission'
        ];

        $updateStmt = $pdo->prepare("
            INSERT INTO settings (setting_key, setting_value) 
            VALUES (?, ?) 
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
        ");

        /* Check numbers and the sender email before saving anything */
        $errors = [];
        foreach (SETTINGS_NUMBERS as $key => [$min, $max]) {
            $raw = is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
            if ($raw === '' && $key === 'smtp_port') continue; // optional
            if (!preg_match('/^\d+$/', $raw) || (int)$raw < $min || (int)$raw > $max) {
                $errors[] = ucfirst(str_replace('_', ' ', $key)) . " must be a whole number from $min to $max.";
            }
        }
        $year = is_string($_POST['academic_year'] ?? null) ? trim($_POST['academic_year']) : '';
        if ($year !== '' && (!preg_match('/^(\d{4})\s*[-–]\s*(\d{4})$/u', $year, $ym) || (int)$ym[2] !== (int)$ym[1] + 1)) {
            $errors[] = 'Academic year must look like 2026-2027 (the second year right after the first).';
        }
        $smtpEmail = is_string($_POST['smtp_email'] ?? null) ? trim($_POST['smtp_email']) : '';
        if ($smtpEmail !== '' && !filter_var($smtpEmail, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'SMTP email must be a valid email address.';
        }
        if ($errors) {
            $_SESSION['settings_flash'] = ['type' => 'error', 'message' => implode(' ', $errors) . ' Nothing was saved.'];
            header('Location: dashboard.php?page=settings');
            exit;
        }

        foreach ($fields as $key) {
            if (isset($_POST[$key]) && is_string($_POST[$key])) {
                $value = mb_substr(trim(str_replace("\r\n", "\n", $_POST[$key])), 0, 5000);
                if ($key === 'academic_year') $value = preg_replace('/\s*[-–]\s*/u', '-', $value);
                if (isset(SETTINGS_NUMBERS[$key]) && $value !== '') $value = (string)(int)$value;
                $updateStmt->execute([$key, $value]);
            }
        }

        // Handle Checkboxes (1 if checked, 0 if not)
        $toggles = ['allow_registration', 'email_verification', 'maintenance_mode'];
        foreach ($toggles as $key) {
            $val = isset($_POST[$key]) ? '1' : '0';
            $updateStmt->execute([$key, $val]);
        }

        // Handle Password (Only update if not blank)
        if (!empty($_POST['smtp_password']) && is_string($_POST['smtp_password'])) {
            // Note: If your system encrypts/hashes passwords, do it here.
            $updateStmt->execute(['smtp_password', trim($_POST['smtp_password'])]);
        }

        $_SESSION['settings_flash'] = ['type' => 'success', 'message' => 'Settings saved successfully.'];
        
    } catch (Throwable $e) {
        error_log('settings save: ' . $e->getMessage());
        $_SESSION['settings_flash'] = ['type' => 'error', 'message' => 'Failed to save settings.'];
    }

    // Redirect to prevent form resubmission on refresh
    header('Location: dashboard.php?page=settings');
    exit;
}

/* =========================
   LOAD CURRENT SETTINGS
========================= */
$settings = [];
try {
    $pdo = db();
    $stmt = $pdo->query("SELECT setting_key, setting_value FROM settings");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $settings[$row['setting_key']] = $row['setting_value'];
    }
} catch (Throwable $e) {
    error_log('general_settings load: ' . $e->getMessage());
}

function setting(array $settings, string $key, string $default = ''): string {
    return $settings[$key] ?? $default;
}
function settingBool(array $settings, string $key, bool $default = false): bool {
    if (!array_key_exists($key, $settings)) return $default;
    return in_array(strtolower($settings[$key]), ['1', 'true', 'yes', 'on'], true);
}

/* Flash message. Success is shown quietly in the save bar ("Saved just now"), not as a banner;
   only errors get a banner, because nothing was saved and the admin must see why. */
$flash = $_SESSION['settings_flash'] ?? null;
unset($_SESSION['settings_flash']);
$justSaved = is_array($flash) && ($flash['type'] ?? '') === 'success';
if ($justSaved) $flash = null;
?>

<link rel="stylesheet" href="../asset/css/general_settings.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<style>
    /* Quiet "Saved just now" in the save bar instead of a success banner */
    .settings-actions .save-note.is-saved { color: #047857; font-weight: 600; }
    .settings-actions .save-note.is-saved i { color: #16a34a; }
</style>

<?php
/* One card header: icon tile, title, short description */
$cardHead = static function (string $icon, string $title, string $desc, string $status = '', string $statusType = ''): void { ?>
            <div class="settings-card-header">
                <div class="card-icon"><i class="fa-solid <?= h($icon) ?>"></i></div>
                <div class="card-head-text">
                    <h3><?= h($title) ?></h3>
                    <p><?= h($desc) ?></p>
                </div>
                <?php if ($status !== ''): ?><span class="card-status is-<?= h($statusType) ?>"><?= h($status) ?></span><?php endif; ?>
                <span class="card-dirty" aria-hidden="true"><i class="fa-solid fa-circle"></i> Unsaved</span>
            </div>
<?php };

/* One toggle row: switch, label, description, On/Off pill */
$toggle = static function (string $name, string $label, string $desc, bool $checked): void { ?>
                <label class="toggle-switch">
                    <input type="checkbox" name="<?= h($name) ?>" value="1" <?= $checked ? 'checked' : '' ?>>
                    <span class="toggle-slider" aria-hidden="true"></span>
                    <span class="toggle-text">
                        <span class="toggle-label"><?= h($label) ?></span>
                        <span class="toggle-desc"><?= h($desc) ?></span>
                    </span>
                    <span class="toggle-state" aria-hidden="true"></span>
                </label>
<?php };
?>
<div class="content">

    <div class="page-header">
        <h2>General Settings</h2>
        <p>Configure system-wide settings for the Internationalization Management System.</p>
    </div>

    <?php if ($flash && ($flash['type'] ?? '') !== 'success'): ?>
        <?php $ftype = in_array($flash['type'] ?? '', ['success', 'error'], true) ? $flash['type'] : 'info'; ?>
        <div class="flash flash--<?= h($ftype) ?>" role="<?= $ftype === 'error' ? 'alert' : 'status' ?>">
            <i class="fa-solid <?= $ftype === 'success' ? 'fa-circle-check' : ($ftype === 'error' ? 'fa-triangle-exclamation' : 'fa-circle-info') ?>"></i>
            <?= h($flash['message'] ?? '') ?>
        </div>
    <?php endif; ?>

    <?php
        $ovRegistration = settingBool($settings, 'allow_registration', true);
        $ovMaintenance  = settingBool($settings, 'maintenance_mode', false);
        $ovEmailReady   = setting($settings, 'smtp_host') !== '' && setting($settings, 'smtp_email') !== '';
        $ovAboutFilled  = count(array_filter(['about_history', 'about_vision', 'about_mission', 'about_office_role'],
                                static fn($k) => trim(setting($settings, $k)) !== ''));
        $ovSmtpFrom     = setting($settings, 'smtp_email');
    ?>
    <div class="settings-overview">
        <a class="ov-card" href="#set-system">
            <span class="ov-icon"><i class="fa-solid fa-calendar-days"></i></span>
            <span><small>Academic period</small><strong><?= h(setting($settings, 'academic_year', '2026-2027')) ?></strong><em><?= h(setting($settings, 'semester', 'First Semester')) ?></em></span>
        </a>
        <a class="ov-card <?= $ovRegistration ? 'is-ok' : 'is-off' ?>" href="#set-registration">
            <span class="ov-icon"><i class="fa-solid fa-user-plus"></i></span>
            <span><small>Registration</small><strong><?= $ovRegistration ? 'Open' : 'Closed' ?></strong><em><?= settingBool($settings, 'email_verification', true) ? 'Email verification on' : 'No email verification' ?></em></span>
        </a>
        <a class="ov-card <?= $ovMaintenance ? 'is-warn' : 'is-ok' ?>" href="#set-maintenance">
            <span class="ov-icon"><i class="fa-solid <?= $ovMaintenance ? 'fa-triangle-exclamation' : 'fa-circle-check' ?>"></i></span>
            <span><small>Applicant portal</small><strong><?= $ovMaintenance ? 'Maintenance' : 'Online' ?></strong><em><?= $ovMaintenance ? 'Applicants are locked out' : 'Open to applicants' ?></em></span>
        </a>
        <a class="ov-card <?= $ovEmailReady ? 'is-ok' : 'is-warn' ?>" href="#set-email">
            <span class="ov-icon"><i class="fa-solid fa-envelope"></i></span>
            <span><small>Email (SMTP)</small><strong><?= $ovEmailReady ? 'Configured' : 'Not set up' ?></strong><em><?= $ovEmailReady ? 'Sends as ' . h($ovSmtpFrom) : 'Notifications are not emailed' ?></em></span>
        </a>
        <a class="ov-card <?= $ovAboutFilled === 4 ? 'is-ok' : 'is-warn' ?>" href="#set-about">
            <span class="ov-icon"><i class="fa-solid fa-globe"></i></span>
            <span><small>Public website</small><strong><?= $ovAboutFilled ?>/4 About texts</strong><em><?= $ovAboutFilled === 4 ? 'All About Us texts posted' : (4 - $ovAboutFilled) . ' still show "to be posted soon"' ?></em></span>
        </a>
    </div>

    <div class="settings-layout">
    <nav class="settings-nav" id="settingsNav" aria-label="Settings sections">
        <span class="settings-nav-title">Sections</span>
        <a href="#set-system"><i class="fa-solid fa-server"></i> System</a>
        <a href="#set-about"><i class="fa-solid fa-landmark"></i> About Us</a>
        <a href="#set-security"><i class="fa-solid fa-shield-halved"></i> Security</a>
        <a href="#set-registration"><i class="fa-solid fa-user-plus"></i> Registration</a>
        <a href="#set-maintenance"><i class="fa-solid fa-triangle-exclamation"></i> Maintenance</a>
        <a href="#set-email"><i class="fa-solid fa-envelope"></i> Email</a>
    </nav>

    <!-- No action: POSTs back to dashboard.php?page=settings -->
    <form method="POST" class="settings-form" id="settingsForm">
        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">

        <!-- System Information -->
        <section class="settings-card" id="set-system">
            <?php $cardHead('fa-server', 'System Information', 'Basic system identity and academic period settings.'); ?>
            <div class="settings-card-body">
                <div class="form-grid">
                    <div class="form-group col-6">
                        <label for="system_name">System Name</label>
                        <input type="text" id="system_name" name="system_name"
                               value="<?= h(setting($settings, 'system_name', 'PSU Internationalization Management System')) ?>"
                               maxlength="150">
                    </div>
                    <div class="form-group col-6">
                        <label for="organization">Organization</label>
                        <input type="text" id="organization" name="organization"
                               value="<?= h(setting($settings, 'organization', 'Pangasinan State University')) ?>"
                               maxlength="150">
                    </div>
                    <div class="form-group col-6">
                        <label for="academic_year">Academic Year</label>
                        <input type="text" id="academic_year" name="academic_year"
                               value="<?= h(setting($settings, 'academic_year', '2026-2027')) ?>"
                               maxlength="20" placeholder="2026-2027"
                               pattern="\d{4}\s*[\-–]\s*\d{4}"
                               title="Format: 2026-2027">
                        <p class="form-hint">Format: 2026-2027</p>
                    </div>
                    <div class="form-group col-6">
                        <label for="semester">Semester</label>
                        <?php $sem = setting($settings, 'semester', 'First Semester'); ?>
                        <select id="semester" name="semester">
                            <?php foreach (['First Semester', 'Second Semester', 'Summer'] as $opt): ?>
                                <option value="<?= h($opt) ?>" <?= $sem === $opt ? 'selected' : '' ?>><?= h($opt) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </div>
        </section>

        <!-- Public website: About Us -->
        <section class="settings-card" id="set-about">
            <?php $cardHead('fa-landmark', 'Public Website: About Us', 'Texts shown on the public website. A blank field shows "To be posted soon by the Office of International Affairs."',
                $ovAboutFilled . '/4 posted', $ovAboutFilled === 4 ? 'ok' : 'warn'); ?>
            <div class="settings-card-body">
                <div class="form-grid">
                    <?php foreach ([
                        'about_vision'  => ['Vision', 'Website › About Us', '#about', 3],
                        'about_mission' => ['Mission', 'Website › About Us', '#about', 3],
                        'about_history' => ['Background and History of PSU Internationalization', 'Website › History', '#history', 6],
                    ] as $key => [$label, $where, $anchor, $rows]):
                        $filled = trim(setting($settings, $key)) !== ''; ?>
                    <div class="form-group col-12">
                        <label for="<?= h($key) ?>">
                            <span class="label-main"><?= h($label) ?>
                                <span class="field-status <?= $filled ? 'is-ok' : 'is-empty' ?>"><?= $filled ? 'Live' : 'Empty' ?></span>
                            </span>
                            <small class="char-count" data-for="<?= h($key) ?>"></small>
                        </label>
                        <textarea id="<?= h($key) ?>" name="<?= h($key) ?>" rows="<?= (int)$rows ?>" maxlength="5000"><?= h(setting($settings, $key)) ?></textarea>
                        <p class="form-hint field-where">
                            <i class="fa-solid fa-location-dot"></i> <?= h($where) ?>
                            · <a href="../public/website.php<?= h($anchor) ?>" target="_blank" rel="noopener">View on website ↗</a>
                            · Line breaks are kept.
                        </p>
                    </div>
                    <?php endforeach; ?>
                    <div class="form-group col-12">
                        <a class="linked-setting" href="?page=office_role">
                            <span class="linked-icon"><i class="fa-solid fa-sitemap"></i></span>
                            <span>
                                <strong>Role of the Internationalization Office, Contact Information and Functional Organization</strong>
                                <small><?= trim(setting($settings, 'about_office_role')) !== '' ? 'Role text is live.' : 'Role text is still empty.' ?> These are edited on the Role of the Office page, with a live preview.</small>
                            </span>
                            <i class="fa-solid fa-arrow-right linked-arrow"></i>
                        </a>
                    </div>
                </div>
            </div>
        </section>

        <!-- Security -->
        <section class="settings-card" id="set-security">
            <?php $cardHead('fa-shield-halved', 'Security', 'Configure session timeouts and password policies.'); ?>
            <div class="settings-card-body">
                <div class="form-grid">
                    <div class="form-group col-4">
                        <label for="session_timeout">Session Timeout</label>
                        <div class="input-unit"><input type="number" id="session_timeout" name="session_timeout" required
                               value="<?= h(setting($settings, 'session_timeout', '30')) ?>" min="1" max="1440" step="1"><span>minutes</span></div>
                        <p class="form-hint">Signed-out after this long without activity. 1 to 1440.</p>
                    </div>
                    <div class="form-group col-4">
                        <label for="password_length">Password Min Length</label>
                        <div class="input-unit"><input type="number" id="password_length" name="password_length" required
                               value="<?= h(setting($settings, 'password_length', '8')) ?>" min="6" max="64" step="1"><span>characters</span></div>
                        <p class="form-hint">For new and changed passwords. 6 to 64.</p>
                    </div>
                    <div class="form-group col-4">
                        <label for="login_attempts">Max Login Attempts</label>
                        <div class="input-unit"><input type="number" id="login_attempts" name="login_attempts" required
                               value="<?= h(setting($settings, 'login_attempts', '5')) ?>" min="1" max="20" step="1"><span>tries</span></div>
                        <p class="form-hint">Wrong passwords before the account is locked. 1 to 20.</p>
                    </div>
                </div>
            </div>
        </section>

        <!-- Registration -->
        <section class="settings-card" id="set-registration">
            <?php $cardHead('fa-user-plus', 'Registration', 'Control who can register and how they verify their accounts.', $ovRegistration ? 'Open' : 'Closed', $ovRegistration ? 'ok' : 'off'); ?>
            <div class="settings-card-body">
                <div class="toggle-group">
                    <?php $toggle('allow_registration', 'Allow Applicant Registration', 'Applicants can create their own accounts from the public site.', settingBool($settings, 'allow_registration', true)); ?>
                    <?php $toggle('email_verification', 'Require Email Verification', 'New accounts must confirm their email address before logging in.', settingBool($settings, 'email_verification', true)); ?>
                </div>
                <?php
                require_once __DIR__ . '/../config/email_verification.php';
                if (!ev_ready(db())): ?>
                    <p class="form-hint" style="margin-top:12px;color:#b45309;">
                        <i class="fa-solid fa-triangle-exclamation"></i>
                        Email verification is not active yet: run <code>config/migration_add_email_verification.sql</code> in phpMyAdmin.
                        Until then new accounts can log in without confirming their email.
                    </p>
                <?php endif; ?>
            </div>
        </section>

        <!-- Maintenance -->
        <section class="settings-card is-maintenance" id="set-maintenance">
            <?php $cardHead('fa-triangle-exclamation', 'Maintenance', 'Temporarily lock the system for applicants. Staff can still sign in.', $ovMaintenance ? 'On' : 'Off', $ovMaintenance ? 'warn' : 'ok'); ?>
            <div class="settings-card-body">
                <div class="toggle-group" style="margin-bottom:16px;">
                    <?php $toggle('maintenance_mode', 'Enable Maintenance Mode', 'Applicants see the message below instead of the portal.', settingBool($settings, 'maintenance_mode', false)); ?>
                </div>
                <div class="form-group">
                    <label for="maintenance_message">Maintenance Message <small class="char-count" data-for="maintenance_message"></small></label>
                    <textarea id="maintenance_message" name="maintenance_message" rows="3"
                              placeholder="E.g., The system is currently undergoing scheduled maintenance. Please check back later."
                              maxlength="1000"><?= h(setting($settings, 'maintenance_message')) ?></textarea>
                </div>
                <div class="maint-preview" aria-live="polite">
                    <span class="maint-preview-label">What applicants see</span>
                    <div class="maint-preview-box">
                        <i class="fa-solid fa-screwdriver-wrench"></i>
                        <div>
                            <strong>We'll be back soon</strong>
                            <p id="maintPreviewText"></p>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- Email -->
        <section class="settings-card" id="set-email">
            <?php $cardHead('fa-envelope', 'Email (SMTP)', 'Configure the mail server used for system notifications.', $ovEmailReady ? 'Configured' : 'Not set up', $ovEmailReady ? 'ok' : 'warn'); ?>
            <div class="settings-card-body">
                <div class="form-grid">
                    <div class="form-group col-8">
                        <label for="smtp_host">SMTP Host</label>
                        <input type="text" id="smtp_host" name="smtp_host" placeholder="smtp.gmail.com"
                               value="<?= h(setting($settings, 'smtp_host')) ?>" maxlength="150">
                    </div>
                    <div class="form-group col-4">
                        <label for="smtp_port">SMTP Port</label>
                        <input type="number" id="smtp_port" name="smtp_port" placeholder="587"
                               value="<?= h(setting($settings, 'smtp_port')) ?>" min="1" max="65535" step="1">
                        <p class="form-hint port-presets">Common: <button type="button" data-port="587">587 (TLS)</button> <button type="button" data-port="465">465 (SSL)</button></p>
                    </div>
                    <div class="form-group col-6">
                        <label for="smtp_email">SMTP Email</label>
                        <input type="email" id="smtp_email" name="smtp_email" placeholder="noreply@psu.edu.ph"
                               value="<?= h(setting($settings, 'smtp_email')) ?>" maxlength="150">
                    </div>
                    <div class="form-group col-6">
                        <label for="smtp_sender">Sender Name</label>
                        <input type="text" id="smtp_sender" name="smtp_sender" placeholder="PSU Internationalization"
                               value="<?= h(setting($settings, 'smtp_sender')) ?>" maxlength="150">
                    </div>
                    <div class="form-group col-12">
                        <label for="smtp_password">SMTP Password
                            <?php if (setting($settings, 'smtp_password') !== ''): ?>
                                <span class="field-status is-ok"><i class="fa-solid fa-lock"></i> Saved</span>
                            <?php else: ?>
                                <span class="field-status is-empty">Not saved yet</span>
                            <?php endif; ?>
                        </label>
                        <div class="input-with-btn">
                            <input type="password" id="smtp_password" name="smtp_password" placeholder="••••••••" autocomplete="new-password">
                            <button type="button" class="input-btn" id="togglePassword" aria-label="Show password" aria-pressed="false">
                                <i class="fa-solid fa-eye"></i>
                            </button>
                        </div>
                        <p class="form-hint"><?= setting($settings, 'smtp_password') !== '' ? 'Leave blank to keep the saved password. For Gmail, use an app password.' : 'For Gmail, use an app password, not your normal password.' ?></p>
                    </div>
                </div>
            </div>
        </section>

        <div class="settings-actions">
            <span class="save-note<?= $justSaved ? ' is-saved' : '' ?>" id="saveNote"><i class="fa-solid fa-circle-check"></i> <?= $justSaved ? 'Saved just now.' : 'Everything is saved.' ?></span>
            <div class="save-buttons">
                <button type="button" class="btn-ghost" id="discardBtn" disabled>
                    <i class="fa-solid fa-rotate-left"></i> Discard
                </button>
                <button type="submit" class="btn-confirm" id="saveBtn" title="Ctrl + S">
                    <i class="fa-solid fa-floppy-disk"></i> Save Changes <kbd>Ctrl S</kbd>
                </button>
            </div>
        </div>
    </form>
    </div><!-- /.settings-layout -->
</div>

<script>
(function () {
    var form    = document.getElementById('settingsForm');
    var note    = document.getElementById('saveNote');
    var discard = document.getElementById('discardBtn');
    var saveBtn = document.getElementById('saveBtn');
    if (!form) return;

    /* Character counters on the long text fields */
    var counters = [];
    document.querySelectorAll('.char-count').forEach(function (counter) {
        var field = document.getElementById(counter.dataset.for);
        if (!field) return;
        var max = Number(field.getAttribute('maxlength'));
        var update = function () {
            counter.textContent = field.value.length + ' / ' + max;
            counter.classList.toggle('is-near', field.value.length > max * 0.9);
        };
        field.addEventListener('input', update);
        update();
        counters.push(update);
    });

    /* Remember the starting value of every field, so we know what changed */
    var fields = Array.from(form.elements).filter(function (el) {
        return el.name && el.type !== 'hidden' && el.type !== 'submit' && el.type !== 'button';
    });
    var valueOf = function (el) { return el.type === 'checkbox' ? String(el.checked) : el.value; };
    var start = new Map(fields.map(function (el) { return [el, valueOf(el)]; }));
    var dirty = false;

    function refresh() {
        var changedCards = new Set();
        fields.forEach(function (el) {
            var changed = valueOf(el) !== start.get(el);
            var group = el.closest('.form-group, .toggle-switch');
            if (group) group.classList.toggle('is-changed', changed);
            if (changed) {
                var card = el.closest('.settings-card');
                if (card) changedCards.add(card);
            }
        });
        document.querySelectorAll('.settings-card').forEach(function (card) {
            card.classList.toggle('is-dirty', changedCards.has(card));
        });
        document.querySelectorAll('#settingsNav a').forEach(function (a) {
            var card = document.querySelector(a.getAttribute('href'));
            a.classList.toggle('is-dirty', !!card && changedCards.has(card));
        });
        dirty = changedCards.size > 0;
        discard.disabled = !dirty;
        note.classList.toggle('is-dirty', dirty);
        if (dirty) note.classList.remove('is-saved');
        note.innerHTML = dirty
            ? '<i class="fa-solid fa-pen"></i> Unsaved changes in ' + changedCards.size + ' section' + (changedCards.size === 1 ? '' : 's') + '.'
            : '<i class="fa-solid fa-circle-check"></i> Everything is saved.';
    }
    form.addEventListener('input', refresh);
    form.addEventListener('change', refresh);
    if (note.classList.contains('is-saved')) {
        setTimeout(function () {
            if (dirty) return;
            note.classList.remove('is-saved');
            note.innerHTML = '<i class="fa-solid fa-circle-check"></i> Everything is saved.';
        }, 4000);
    }

    /* Discard: put every field back to how the page loaded */
    discard.addEventListener('click', function () {
        if (!confirm('Discard all unsaved changes?')) return;
        fields.forEach(function (el) {
            var v = start.get(el);
            if (el.type === 'checkbox') el.checked = v === 'true'; else el.value = v;
        });
        counters.forEach(function (fn) { fn(); });
        updatePreview();
        refresh();
    });

    /* Maintenance: live preview of the applicant screen */
    var maintText = document.getElementById('maintenance_message');
    var maintPrev = document.getElementById('maintPreviewText');
    function updatePreview() {
        if (!maintText || !maintPrev) return;
        var v = maintText.value.trim();
        maintPrev.textContent = v || 'No message entered yet. Write one above so applicants know when to come back.';
        maintPrev.classList.toggle('is-empty', !v);
    }
    if (maintText) maintText.addEventListener('input', updatePreview);
    updatePreview();

    /* SMTP port presets */
    document.querySelectorAll('.port-presets [data-port]').forEach(function (b) {
        b.addEventListener('click', function () {
            var port = document.getElementById('smtp_port');
            port.value = b.dataset.port;
            port.dispatchEvent(new Event('input', { bubbles: true }));
            port.focus();
        });
    });

    /* Ctrl/Cmd + S saves */
    document.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
            e.preventDefault();
            if (form.requestSubmit) form.requestSubmit(saveBtn); else saveBtn.click();
        }
    });

    /* A field the browser rejects: scroll to it and open its section */
    form.addEventListener('invalid', function (e) {
        var card = e.target.closest('.settings-card');
        if (card) card.classList.add('has-error');
    }, true);
    form.addEventListener('input', function (e) {
        var card = e.target.closest('.settings-card');
        if (card && !card.querySelector(':invalid')) card.classList.remove('has-error');
    });

    /* Saving: spinner, and no "leave page?" warning */
    form.addEventListener('submit', function () {
        dirty = false;
        saveBtn.disabled = true;
        saveBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Saving…';
    });
    window.addEventListener('beforeunload', function (e) {
        if (!dirty) return;
        e.preventDefault();
        e.returnValue = '';
    });

    /* Show / hide the SMTP password */
    var pw = document.getElementById('smtp_password');
    var pwBtn = document.getElementById('togglePassword');
    if (pw && pwBtn) pwBtn.addEventListener('click', function () {
        var show = pw.type === 'password';
        pw.type = show ? 'text' : 'password';
        pwBtn.setAttribute('aria-pressed', String(show));
        pwBtn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        pwBtn.querySelector('i').className = 'fa-solid ' + (show ? 'fa-eye-slash' : 'fa-eye');
    });

    /* Side menu: highlight the section currently on screen */
    var links = Array.from(document.querySelectorAll('#settingsNav a'));
    if ('IntersectionObserver' in window && links.length) {
        var visible = new Map();
        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) { visible.set(en.target.id, en.isIntersecting ? en.intersectionRatio : 0); });
            var best = null, bestRatio = 0;
            visible.forEach(function (r, id) { if (r > bestRatio) { bestRatio = r; best = id; } });
            if (best) links.forEach(function (a) { a.classList.toggle('is-active', a.getAttribute('href') === '#' + best); });
        }, { rootMargin: '-90px 0px -40% 0px', threshold: [0, 0.25, 0.5, 0.75, 1] });
        document.querySelectorAll('.settings-card[id]').forEach(function (c) { io.observe(c); });
    }
})();
</script>