<?php
declare(strict_types=1);
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth_middleware.php';
require_once __DIR__ . '/role_helpers.php';
requireLogin();

/* ==========================================================
   ROLE OF THE INTERNATIONALIZATION OFFICE
   Laid out like the OVPLIA page on main.psu.edu.ph:
     1. Role (intro text)            -> settings.about_office_role
     2. Contact Information          -> settings.about_contact_*
     3. Functional Organization      -> settings.about_org_staff (JSON)
   All three are shown in the About Us section of the public website.
   Staff photos are saved in uploads/office_staff/.
========================================================== */

if (!canManageSystem()) {
    http_response_code(403);
    echo '<div class="content"><p style="padding:24px;">Access denied. You do not have permission to edit the public website.</p></div>';
    return;
}

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('logAudit')) {
    function logAudit(PDO $pdo, int $userId, string $action, string $description): void {
        try {
            $pdo->prepare("INSERT INTO audit_trail (user_id, action, description, created_at) VALUES (?, ?, ?, NOW())")
                ->execute([$userId, $action, $description]);
        } catch (Throwable $e) {
            error_log('audit log failed: ' . $e->getMessage());
        }
    }
}

$OR_ROLE_KEY   = 'about_office_role';
$OR_STAFF_KEY  = 'about_org_staff';
$OR_MAX_CHARS  = 5000;
$OR_MAX_STAFF  = 40;
$OR_PHOTO_MAX  = 2 * 1024 * 1024; // 2 MB
$OR_PHOTO_DIR  = 'uploads/office_staff';            // relative to the project root
$OR_PHOTO_ABS  = dirname(__DIR__) . '/' . $OR_PHOTO_DIR;
$OR_CONTACT    = [                                    // key => [label, max length]
    'about_contact_address'  => ['Address', 300],
    'about_contact_email'    => ['Email', 150],
    'about_contact_hours'    => ['Office hours', 150],
    'about_contact_phone'    => ['Phone number/s', 150],
    'about_contact_facebook' => ['Facebook page', 300],
];

/** A stored staff photo path we created, or ''. */
$orSafePhoto = static function ($path) use ($OR_PHOTO_DIR): string {
    $path = (string)$path;
    return preg_match('#^' . preg_quote($OR_PHOTO_DIR, '#') . '/[A-Za-z0-9_.-]+$#', $path) && strpos($path, '..') === false ? $path : '';
};

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

/* =========================
   LOAD (also needed by the save handler to clean up old photos)
========================= */
$saved = ['role' => '', 'contact' => array_fill_keys(array_keys($OR_CONTACT), ''), 'staff' => [], 'updated_at' => '', 'updated_by' => '',
          'vision' => '', 'mission' => ''];
$loadError = '';
try {
    $pdo = db();
    $keys = array_merge([$OR_ROLE_KEY, $OR_STAFF_KEY, $OR_ROLE_KEY . '_updated_at', $OR_ROLE_KEY . '_updated_by', 'about_vision', 'about_mission'], array_keys($OR_CONTACT));
    $st = $pdo->prepare('SELECT setting_key, setting_value FROM settings WHERE setting_key IN (' . implode(',', array_fill(0, count($keys), '?')) . ')');
    $st->execute($keys);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $k = $row['setting_key'];
        $v = (string)$row['setting_value'];
        if ($k === $OR_ROLE_KEY)                         $saved['role'] = str_replace(["\r\n", "\r"], "\n", trim($v));
        elseif ($k === $OR_STAFF_KEY)                    $saved['staff'] = is_array($j = json_decode($v, true)) ? $j : [];
        elseif ($k === $OR_ROLE_KEY . '_updated_at')     $saved['updated_at'] = $v;
        elseif ($k === $OR_ROLE_KEY . '_updated_by')     $saved['updated_by'] = $v;
        elseif ($k === 'about_vision')                   $saved['vision'] = trim($v);
        elseif ($k === 'about_mission')                  $saved['mission'] = trim($v);
        elseif (isset($OR_CONTACT[$k]))                  $saved['contact'][$k] = $v;
    }
    // Keep only well-formed staff entries
    $saved['staff'] = array_values(array_filter(array_map(static fn($p) => is_array($p) ? [
        'name'     => trim((string)($p['name'] ?? '')),
        'position' => trim((string)($p['position'] ?? '')),
        'photo'    => $orSafePhoto($p['photo'] ?? ''),
        'email'    => trim((string)($p['email'] ?? '')),
        'details'  => str_replace(["\r\n", "\r"], "\n", trim((string)($p['details'] ?? ''))),
    ] : null, $saved['staff']), static fn($p) => $p && $p['name'] !== ''));
} catch (Throwable $e) {
    error_log('office_role load: ' . $e->getMessage());
    $loadError = 'The saved content could not be loaded. Please refresh the page.';
}

/* =========================
   SAVE (POST)
========================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $_SESSION['or_flash'] = ['type' => 'error', 'message' => 'Nothing was saved: the photos are larger than the server allows ('
        . ini_get('post_max_size') . ' in total). Please upload fewer or smaller photos at a time.'];
    header('Location: dashboard.php?page=office_role');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['or_action'] ?? '') === 'save') {
    $errors = [];

    // 1. Role text
    $role = str_replace(["\r\n", "\r"], "\n", trim((string)($_POST[$OR_ROLE_KEY] ?? '')));
    if (mb_strlen($role) > $OR_MAX_CHARS) {
        $errors[] = 'The role text is too long. Please keep it under ' . number_format($OR_MAX_CHARS) . ' characters.';
    }

    // 2. Contact information
    $contact = [];
    foreach ($OR_CONTACT as $key => [$label, $max]) {
        $v = trim(preg_replace('/[ \t]+/', ' ', str_replace(["\r\n", "\r"], "\n", (string)($_POST[$key] ?? ''))));
        if (mb_strlen($v) > $max) $errors[] = $label . ' must be ' . $max . ' characters or fewer.';
        $contact[$key] = $v;
    }
    if ($contact['about_contact_email'] !== '') {
        foreach (preg_split('/[\s,;]+/', $contact['about_contact_email'], -1, PREG_SPLIT_NO_EMPTY) as $em) {
            if (!filter_var($em, FILTER_VALIDATE_EMAIL)) { $errors[] = 'Please enter a valid email address (separate several with a comma).'; break; }
        }
    }
    if ($contact['about_contact_facebook'] !== '') {
        $fb = $contact['about_contact_facebook'];
        if (!preg_match('#^https?://#i', $fb)) $fb = 'https://' . ltrim($fb, '/');
        if (!filter_var($fb, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $fb)) $errors[] = 'Please enter a valid Facebook page link, e.g. https://www.facebook.com/yourpage';
        $contact['about_contact_facebook'] = $fb;
    }

    // 3. Functional organization (rows arrive in the order shown on screen)
    $rows    = is_array($_POST['staff'] ?? null) ? $_POST['staff'] : [];
    $files   = $_FILES['staff_photo'] ?? null;
    $staff   = [];
    $uploads = []; // index in $staff => [tmp path, extension]
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    foreach ($rows as $rk => $row) {
        if (!is_array($row) || !preg_match('/^[A-Za-z0-9]{1,24}$/', (string)$rk)) continue;
        $name     = trim((string)($row['name'] ?? ''));
        $position = trim((string)($row['position'] ?? ''));
        $pEmail   = trim((string)($row['email'] ?? ''));
        $details  = str_replace(["\r\n", "\r"], "\n", trim((string)($row['details'] ?? '')));
        $photo    = ($row['remove_photo'] ?? '0') === '1' ? '' : $orSafePhoto($row['photo'] ?? '');

        $upload = null;
        if (is_array($files) && isset($files['error'][$rk]) && $files['error'][$rk] !== UPLOAD_ERR_NO_FILE) {
            $label = $name !== '' ? $name : 'a person';
            if ($files['error'][$rk] !== UPLOAD_ERR_OK) {
                $errors[] = 'The photo for ' . $label . ' could not be uploaded. Please try again.';
            } elseif ($files['size'][$rk] > $OR_PHOTO_MAX) {
                $errors[] = 'The photo for ' . $label . ' is larger than 2 MB.';
            } else {
                $mime = (new finfo(FILEINFO_MIME_TYPE))->file($files['tmp_name'][$rk]) ?: '';
                if (!isset($allowed[$mime]) || !@getimagesize($files['tmp_name'][$rk])) {
                    $errors[] = 'The photo for ' . $label . ' must be a JPG, PNG or WebP image.';
                } else {
                    $upload = [$files['tmp_name'][$rk], $allowed[$mime]];
                }
            }
        }

        if ($name === '' && $position === '' && $pEmail === '' && $details === '' && $photo === '' && !$upload) continue; // empty row
        if ($name === '') { $errors[] = 'Every person in the Functional Organization needs a name.'; continue; }
        if (mb_strlen($name) > 120)     $errors[] = 'The name "' . mb_substr($name, 0, 40) . '…" is too long (120 characters max).';
        if (mb_strlen($position) > 150) $errors[] = 'The position of ' . $name . ' is too long (150 characters max).';
        if ($pEmail !== '' && (!filter_var($pEmail, FILTER_VALIDATE_EMAIL) || mb_strlen($pEmail) > 150)) $errors[] = 'Please enter a valid email for ' . $name . '.';
        if (mb_strlen($details) > 2000) $errors[] = 'The details for ' . $name . ' are too long (2,000 characters max).';

        $staff[] = ['name' => $name, 'position' => $position, 'photo' => $photo, 'email' => $pEmail, 'details' => $details];
        if ($upload) $uploads[count($staff) - 1] = $upload;
    }
    if (count($staff) > $OR_MAX_STAFF) $errors[] = 'You can list up to ' . $OR_MAX_STAFF . ' people.';

    if (!hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {
        $errors = ['Your session expired. Please try again.'];
    }

    if ($errors) {
        $_SESSION['or_flash'] = ['type' => 'error', 'message' => 'Nothing was saved. Please fix the following:', 'list' => array_values(array_unique($errors))];
        $_SESSION['or_draft'] = ['role' => $role, 'contact' => $contact, 'staff' => $staff];
    } else {
        try {
            // Move the new photos into place
            if ($uploads && !is_dir($OR_PHOTO_ABS) && !mkdir($OR_PHOTO_ABS, 0755, true) && !is_dir($OR_PHOTO_ABS)) {
                throw new RuntimeException('Cannot create ' . $OR_PHOTO_ABS);
            }
            foreach ($uploads as $i => [$tmp, $ext]) {
                $file = 'staff_' . bin2hex(random_bytes(8)) . '.' . $ext;
                if (!move_uploaded_file($tmp, $OR_PHOTO_ABS . '/' . $file)) {
                    throw new RuntimeException('Cannot save the photo for ' . $staff[$i]['name']);
                }
                $staff[$i]['photo'] = $OR_PHOTO_DIR . '/' . $file;
            }

            $pdo = db();
            $editor = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')) ?: 'Administrator';
            $up = $pdo->prepare("
                INSERT INTO settings (setting_key, setting_value)
                VALUES (?, ?)
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
            ");
            $up->execute([$OR_ROLE_KEY, $role]);
            foreach ($contact as $k => $v) $up->execute([$k, $v]);
            $up->execute([$OR_STAFF_KEY, json_encode($staff, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            $up->execute([$OR_ROLE_KEY . '_updated_at', date('Y-m-d H:i:s')]);
            $up->execute([$OR_ROLE_KEY . '_updated_by', $editor]);

            // Remove photo files that are no longer used
            $inUse = array_column($staff, 'photo');
            foreach ($saved['staff'] as $old) {
                if ($old['photo'] !== '' && !in_array($old['photo'], $inUse, true)) {
                    $abs = dirname(__DIR__) . '/' . $old['photo'];
                    if (is_file($abs)) @unlink($abs);
                }
            }

            logAudit($pdo, (int)($_SESSION['user_id'] ?? 0), 'update_office_role',
                'Updated the Role of the Internationalization Office page (public website): role text, contact information and ' . count($staff) . ' staff in the functional organization');

            $_SESSION['or_flash'] = ['type' => 'success', 'message' => 'Saved. The public website now shows the updated Role of the Internationalization Office.'];
        } catch (Throwable $e) {
            error_log('office_role save: ' . $e->getMessage());
            $_SESSION['or_flash'] = ['type' => 'error', 'message' => 'Could not save the changes. Please try again.'];
            foreach ($staff as &$p) { if (!is_file(dirname(__DIR__) . '/' . $p['photo'])) $p['photo'] = ''; }
            unset($p);
            $_SESSION['or_draft'] = ['role' => $role, 'contact' => $contact, 'staff' => $staff];
        }
    }

    header('Location: dashboard.php?page=office_role');
    exit;
}

/* =========================
   VIEW DATA
========================= */
$flash = $_SESSION['or_flash'] ?? null;
$draft = $_SESSION['or_draft'] ?? null;
unset($_SESSION['or_flash'], $_SESSION['or_draft']);

$form = is_array($draft) ? [
    'role'    => (string)($draft['role'] ?? ''),
    'contact' => array_merge($saved['contact'], (array)($draft['contact'] ?? [])),
    'staff'   => (array)($draft['staff'] ?? []),
] : ['role' => $saved['role'], 'contact' => $saved['contact'], 'staff' => $saved['staff']];

$isLive = $saved['role'] !== '' || array_filter($saved['contact']) || $saved['staff'];

$updatedLine = '';
if ($saved['updated_at'] !== '' && ($ts = strtotime($saved['updated_at']))) {
    $updatedLine = 'Last saved ' . date('M j, Y, g:i A', $ts) . ($saved['updated_by'] !== '' ? ' by ' . $saved['updated_by'] : '');
}
?>

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link rel="stylesheet" href="../asset/css/office_role.css?v=<?= is_file(__DIR__ . '/../asset/css/office_role.css') ? (int)filemtime(__DIR__ . '/../asset/css/office_role.css') : 1 ?>">

<div class="content or-page">
    <header class="pp-head">
        <h2 class="pp-head-title">Role of the Internationalization Office</h2>
        <p class="pp-head-sub">Set up the office page the way the OVPLIA page is laid out: what the office does, how to reach it, and who is in its functional organization. Everything here appears in the About Us section of the public website.</p>
    </header>

    <details style="margin:0 0 18px;padding:10px 14px;background:#f7f9fc;border:1px solid #e2e8f0;border-radius:12px;font-size:.84rem;color:#475569;">
        <summary style="cursor:pointer;font-weight:600;color:#17306b;">Where each part of the public website is edited</summary>
        <ul style="margin:8px 0 0;padding-left:18px;"><li style="margin:2px 0;"><strong style="color:#0c1f4a;">Role of the Office (this page)</strong>: Role text, Contact Information, Functional Organization (About Us); footer Facebook and email</li><li style="margin:2px 0;"><a href="?page=settings" style="font-weight:600;color:#1d3f93;">General Settings</a>: Vision, Mission, Background and History</li><li style="margin:2px 0;"><a href="?page=website_content" style="font-weight:600;color:#1d3f93;">Website Content</a>: Activity photos (Photos section, hero background), History timeline</li><li style="margin:2px 0;"><a href="?page=site_content" style="font-weight:600;color:#1d3f93;">Texts &amp; Options</a>: Hero text, About intro, section headings, program banners, How to apply, FAQ, call-to-action, footer text, Instagram and handbook links</li></ul>
        <p style="margin:6px 0 0;">Programs, partner institutions and announcements come from their own admin modules. <a href="../public/website.php" target="_blank" rel="noopener" style="color:#1d3f93;">Open the website ↗</a></p>
    </details>

    <?php if ($flash): ?>
        <div class="or-flash is-<?= ($flash['type'] ?? '') === 'success' ? 'success' : 'error' ?>" role="status">
            <i class="fa-solid <?= ($flash['type'] ?? '') === 'success' ? 'fa-circle-check' : 'fa-circle-exclamation' ?>"></i>
            <div>
                <?= h($flash['message'] ?? '') ?>
                <?php if (!empty($flash['list'])): ?>
                    <ul><?php foreach ($flash['list'] as $m): ?><li><?= h($m) ?></li><?php endforeach; ?></ul>
                <?php endif; ?>
            </div>
        </div>
    <?php elseif ($loadError): ?>
        <div class="or-flash is-error" role="alert"><i class="fa-solid fa-circle-exclamation"></i> <?= h($loadError) ?></div>
    <?php endif; ?>

    <div class="or-grid">
        <form class="or-col" method="POST" enctype="multipart/form-data" id="orForm" novalidate>
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
            <input type="hidden" name="or_action" value="save">

            <!-- 1. ROLE -->
            <section class="or-card" aria-labelledby="orRoleTitle">
                <div class="or-card-head">
                    <div class="or-card-title" id="orRoleTitle"><span class="or-num">1</span><div>Role of the office<small>The opening text, like the introduction on the OVPLIA page.</small></div></div>
                    <span class="or-status <?= $isLive ? 'is-live' : 'is-empty' ?>" id="orStatus" data-live="<?= $isLive ? '1' : '0' ?>"><?= $isLive ? 'Live on website' : 'Not posted yet' ?></span>
                </div>
                <label class="or-label" for="orText">What the office does</label>
                <textarea class="or-textarea is-role" id="orText" name="<?= h($OR_ROLE_KEY) ?>" maxlength="<?= (int)$OR_MAX_CHARS ?>" spellcheck="true"
                          placeholder="The Internationalization Office leads the University's international linkages and mobility programs. It:&#10;• builds and maintains partnerships with institutions abroad&#10;• coordinates student, faculty and staff exchange and internship programs&#10;• guides inbound and outbound participants through requirements and travel"><?= h($form['role']) ?></textarea>
                <div class="or-meta-row">
                    <span class="or-hint">The website keeps your line breaks and shows the text exactly as typed. For a list, start each line with &bull;.</span>
                    <span class="or-count" id="orCount"><b>0</b> / <?= number_format($OR_MAX_CHARS) ?></span>
                </div>
            </section>

            <!-- 2. CONTACT INFORMATION -->
            <section class="or-card" aria-labelledby="orContactTitle">
                <div class="or-card-head">
                    <div class="or-card-title" id="orContactTitle"><span class="or-num">2</span><div>Contact Information<small>Leave a field blank to hide it on the website. The Facebook link and the first email also appear in the website footer.</small></div></div>
                </div>
                <div class="or-fields">
                    <div class="is-wide">
                        <label class="or-label" for="c_address">Address</label>
                        <div class="or-field-ic"><i class="fa-solid fa-location-dot"></i>
                            <textarea class="or-textarea" id="c_address" name="about_contact_address" rows="2" maxlength="300" placeholder="e.g. 2nd Floor, Administration Building, PSU Lingayen Campus, Lingayen, Pangasinan"><?= h($form['contact']['about_contact_address']) ?></textarea>
                        </div>
                    </div>
                    <div>
                        <label class="or-label" for="c_email">Email <small>(several: separate with a comma)</small></label>
                        <div class="or-field-ic"><i class="fa-solid fa-envelope"></i>
                            <input class="or-input" type="text" inputmode="email" id="c_email" name="about_contact_email" maxlength="150" placeholder="e.g. ovplia@psu.edu.ph" value="<?= h($form['contact']['about_contact_email']) ?>">
                        </div>
                    </div>
                    <div>
                        <label class="or-label" for="c_phone">Phone number/s</label>
                        <div class="or-field-ic"><i class="fa-solid fa-phone"></i>
                            <input class="or-input" type="text" id="c_phone" name="about_contact_phone" maxlength="150" placeholder="e.g. (075) 600-0000 loc. 000" value="<?= h($form['contact']['about_contact_phone']) ?>">
                        </div>
                    </div>
                    <div>
                        <label class="or-label" for="c_hours">Office hours</label>
                        <div class="or-field-ic"><i class="fa-solid fa-clock"></i>
                            <input class="or-input" type="text" id="c_hours" name="about_contact_hours" maxlength="150" placeholder="e.g. Monday to Friday, 8:00 AM to 5:00 PM" value="<?= h($form['contact']['about_contact_hours']) ?>">
                        </div>
                    </div>
                    <div>
                        <label class="or-label" for="c_facebook">Facebook page</label>
                        <div class="or-field-ic"><i class="fa-brands fa-facebook-f"></i>
                            <input class="or-input" type="text" inputmode="url" id="c_facebook" name="about_contact_facebook" maxlength="300" placeholder="e.g. https://www.facebook.com/yourpage" value="<?= h($form['contact']['about_contact_facebook']) ?>">
                        </div>
                    </div>
                </div>
            </section>

            <!-- 3. FUNCTIONAL ORGANIZATION -->
            <section class="or-card" aria-labelledby="orOrgTitle">
                <div class="or-card-head">
                    <div class="or-card-title" id="orOrgTitle"><span class="or-num">3</span><div>Functional Organization<small>The people of the office, shown in this order. Click a photo circle to upload a photo (JPG, PNG or WebP, up to 2 MB).</small></div></div>
                </div>
                <div class="or-staff" id="orStaff"></div>
                <button type="button" class="or-add" id="orAdd"><i class="fa-solid fa-user-plus"></i> Add a person</button>
            </section>

            <div class="or-savebar">
                <span class="or-updated"><i class="fa-regular fa-clock"></i> <?= $updatedLine !== '' ? h($updatedLine) : 'Not saved from this page yet' ?></span>
                <button type="button" class="or-btn or-btn-ghost" id="orDiscard" disabled><i class="fa-solid fa-rotate-left"></i> Discard changes</button>
                <button type="submit" class="or-btn or-btn-primary" id="orSave" disabled><i class="fa-solid fa-floppy-disk"></i> <span>Save changes</span></button>
            </div>
        </form>

        <!-- LIVE PREVIEW -->
        <aside class="or-card or-preview-card" aria-label="Website preview">
            <div class="or-card-head">
                <div class="or-card-title"><i class="fa-solid fa-eye" style="color:#1d3f93"></i> Website preview</div>
                <a class="or-link" href="../public/website.php#about" target="_blank" rel="noopener noreferrer">Open website <i class="fa-solid fa-arrow-up-right-from-square"></i></a>
            </div>
            <div class="or-browser">
                <div class="or-browser-bar"><span></span><span></span><span></span><em>PSU Internationalization &middot; About Us</em></div>
                <div class="or-browser-body">
                    <div class="or-eyebrow">About Us</div>
                    <article class="pv-card">
                        <h3>Role of the Internationalization Office</h3>
                        <p class="pv-text" id="pvRole" style="white-space:pre-line;"></p>
                    </article>
                    <?php foreach (['Vision' => $saved['vision'], 'Mission' => $saved['mission']] as $vmLabel => $vmText): ?>
                    <article class="pv-card" title="Edited in General Settings">
                        <h3><?= h($vmLabel) ?> <a href="?page=settings" style="font-size:.7rem;font-weight:600;color:#1d3f93;">edit in General Settings</a></h3>
                        <p class="pv-text<?= $vmText === '' ? ' is-pending' : '' ?>" style="white-space:pre-line;"><?= $vmText !== '' ? h($vmText) : 'To be posted soon by the Office of International Affairs.' ?></p>
                    </article>
                    <?php endforeach; ?>
                    <article class="pv-card" id="pvContactCard">
                        <h3>Contact Information</h3>
                        <ul class="pv-contact" id="pvContact"></ul>
                    </article>
                    <div id="pvOrgWrap">
                        <h4 class="pv-org-title">Functional Organization</h4>
                        <div class="pv-org" id="pvOrg" style="margin-top:10px"></div>
                    </div>
                </div>
            </div>
        </aside>
    </div>
</div>

<script>
(function () {
    const STAFF   = <?= json_encode(array_values($form['staff']), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const MAX     = <?= (int)$OR_MAX_CHARS ?>;
    const MAX_STAFF = <?= (int)$OR_MAX_STAFF ?>;
    const PHOTO_MAX = <?= (int)$OR_PHOTO_MAX ?>;
    const STARTS_DIRTY = <?= is_array($draft) ? 'true' : 'false' ?>;
    const PENDING = 'To be posted soon by the Office of International Affairs.';

    const $ = id => document.getElementById(id);
    const form = $('orForm'), text = $('orText'), count = $('orCount'), status = $('orStatus');
    const save = $('orSave'), discard = $('orDiscard'), list = $('orStaff');
    const isLive = status.dataset.live === '1';
    let dirty = STARTS_DIRTY, submitting = false;

    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const initials = n => (n || '').trim().split(/\s+/).filter(w => /[A-Za-z]/.test(w[0] || '')).slice(0, 2).map(w => w[0]).join('').toUpperCase() || '?';
    const newKey = () => 'p' + Math.random().toString(36).slice(2, 10);

    /* ---------- Functional organization rows ---------- */
    function photoHtml(src, name) {
        return src ? `<img src="${esc(src)}" alt="">` : `<span class="or-initials">${esc(initials(name))}</span>`;
    }
    function addPerson(p, focus) {
        if (list.querySelectorAll('.or-person').length >= MAX_STAFF) { alert('You can list up to ' + MAX_STAFF + ' people.'); return; }
        const key = newKey();
        const row = document.createElement('div');
        row.className = 'or-person';
        row.dataset.src = p.photo ? '../' + p.photo : '';
        row.innerHTML = `
            <label class="or-photo" title="Upload a photo">
                <span class="or-photo-face">${photoHtml(row.dataset.src, p.name)}</span>
                <span class="or-photo-edit"><i class="fa-solid fa-camera"></i></span>
                <input type="file" name="staff_photo[${key}]" accept="image/jpeg,image/png,image/webp" aria-label="Photo">
            </label>
            <div class="or-person-fields">
                <input class="or-input is-name" type="text" name="staff[${key}][name]" maxlength="120" placeholder="Full name, e.g. Dr. Juan Dela Cruz" value="${esc(p.name || '')}" aria-label="Full name">
                <input class="or-input" type="text" name="staff[${key}][position]" maxlength="150" placeholder="Position, e.g. Director, International Affairs" value="${esc(p.position || '')}" aria-label="Position">
                <details class="or-more"${(p.email || p.details) ? ' open' : ''}>
                    <summary><i class="fa-solid fa-id-card"></i> More details <span>shown when someone clicks the photo on the website</span></summary>
                    <input class="or-input" type="email" name="staff[${key}][email]" maxlength="150" placeholder="Email (optional), e.g. name@psu.edu.ph" value="${esc(p.email || '')}" aria-label="Email">
                    <textarea class="or-textarea" name="staff[${key}][details]" rows="4" maxlength="2000" placeholder="Profile (optional): background, education, responsibilities in the office, areas of expertise..." aria-label="Profile">${esc(p.details || '')}</textarea>
                </details>
            </div>
            <input type="hidden" name="staff[${key}][photo]" value="${esc(p.photo || '')}">
            <input type="hidden" name="staff[${key}][remove_photo]" value="0">
            <div class="or-person-actions">
                <button type="button" class="or-icon-btn" data-act="up" title="Move up" aria-label="Move up"><i class="fa-solid fa-arrow-up"></i></button>
                <button type="button" class="or-icon-btn" data-act="down" title="Move down" aria-label="Move down"><i class="fa-solid fa-arrow-down"></i></button>
                <button type="button" class="or-icon-btn" data-act="nophoto" title="Remove photo" aria-label="Remove photo"><i class="fa-solid fa-image"></i></button>
                <button type="button" class="or-icon-btn is-danger" data-act="delete" title="Remove person" aria-label="Remove person"><i class="fa-solid fa-trash"></i></button>
            </div>`;
        list.appendChild(row);
        if (focus) row.querySelector('.is-name').focus();
        syncRows();
    }
    function setFace(row) {
        const name = row.querySelector('.is-name').value;
        row.querySelector('.or-photo-face').innerHTML = photoHtml(row.dataset.src, name);
        row.querySelector('[data-act="nophoto"]').disabled = !row.dataset.src;
    }
    function syncRows() {
        const rows = [...list.querySelectorAll('.or-person')];
        rows.forEach((r, i) => {
            r.querySelector('[data-act="up"]').disabled = i === 0;
            r.querySelector('[data-act="down"]').disabled = i === rows.length - 1;
            setFace(r);
        });
        let empty = list.querySelector('.or-staff-empty');
        if (!rows.length && !empty) {
            list.insertAdjacentHTML('beforeend', '<div class="or-staff-empty"><i class="fa-solid fa-users"></i>&nbsp; No one listed yet. Add the people of the office below.</div>');
        } else if (rows.length && empty) empty.remove();
    }

    list.addEventListener('click', e => {
        const btn = e.target.closest('[data-act]');
        if (!btn) return;
        const row = btn.closest('.or-person');
        const act = btn.dataset.act;
        if (act === 'up' && row.previousElementSibling) row.parentNode.insertBefore(row, row.previousElementSibling);
        if (act === 'down' && row.nextElementSibling) row.parentNode.insertBefore(row.nextElementSibling, row);
        if (act === 'nophoto') {
            row.querySelector('input[type=file]').value = '';
            row.querySelector('input[name$="[remove_photo]"]').value = '1';
            row.dataset.src = '';
        }
        if (act === 'delete') {
            const name = row.querySelector('.is-name').value.trim();
            if ((name || row.dataset.src) && !confirm('Remove ' + (name || 'this person') + ' from the functional organization?')) return;
            row.remove();
        }
        syncRows(); changed();
        if (act === 'up' || act === 'down') btn.focus();
    });
    list.addEventListener('change', e => {
        if (e.target.type !== 'file') return;
        const row = e.target.closest('.or-person');
        const file = e.target.files[0];
        if (!file) return;
        if (!/^image\/(jpeg|png|webp)$/.test(file.type)) { alert('Please choose a JPG, PNG or WebP image.'); e.target.value = ''; return; }
        if (file.size > PHOTO_MAX) { alert('That photo is larger than 2 MB. Please choose a smaller one.'); e.target.value = ''; return; }
        row.querySelector('input[name$="[remove_photo]"]').value = '0';
        row.dataset.src = URL.createObjectURL(file);
        syncRows(); changed();
    });
    list.addEventListener('input', e => { if (e.target.classList.contains('is-name')) setFace(e.target.closest('.or-person')); });
    $('orAdd').addEventListener('click', () => { addPerson({}, true); changed(); });

    /* ---------- Live preview ---------- */
    const CONTACT = [
        ['c_address', 'Address', 'fa-location-dot'],
        ['c_email', 'Email', 'fa-envelope'],
        ['c_hours', 'Office Hours', 'fa-clock'],
        ['c_phone', 'Phone Number/s', 'fa-phone'],
        ['c_facebook', 'Facebook', 'fa-brands fa-facebook-f'],
    ];
    function preview() {
        const role = text.value.trim();
        $('pvRole').textContent = role || PENDING;
        $('pvRole').classList.toggle('is-pending', !role);

        const items = CONTACT.map(([id, label, icon]) => [id, label, icon, $(id).value.trim()]).filter(x => x[3]);
        $('pvContact').innerHTML = items.map(([id, label, icon, v]) => {
            let shown = esc(v).replace(/\n/g, '<br>');
            if (id === 'c_facebook') shown = '<a href="#" onclick="return false">Visit our Facebook page ↗</a>';
            if (id === 'c_email') shown = v.split(/[\s,;]+/).filter(Boolean).map(em => `<a href="#" onclick="return false">${esc(em)}</a>`).join('<br>');
            return `<li><i class="${icon.includes('fa-brands') ? icon : 'fa-solid ' + icon}"></i><span><b>${esc(label)}</b>${shown}</span></li>`;
        }).join('');
        $('pvContactCard').hidden = !items.length;

        const people = [...list.querySelectorAll('.or-person')].map(r => ({
            name: r.querySelector('.is-name').value.trim(),
            pos: r.querySelector('input[name$="[position]"]').value.trim(),
            src: r.dataset.src,
        })).filter(p => p.name || p.pos || p.src);
        $('pvOrg').innerHTML = people.map(p => `
            <div class="pv-person" title="On the website, clicking this card shows the person's details">
                <div class="pv-avatar">${p.src ? `<img src="${esc(p.src)}" alt="">` : esc(initials(p.name))}</div>
                <div class="pv-name">${esc(p.name || 'Name')}</div>
                ${p.pos ? `<div class="pv-pos">${esc(p.pos)}</div>` : ''}
            </div>`).join('');
        $('pvOrgWrap').hidden = !people.length;

        const n = [...text.value].length;
        count.innerHTML = '<b>' + n.toLocaleString() + '</b> / ' + MAX.toLocaleString();
        count.classList.toggle('is-near', n > MAX * 0.9);
    }

    /* ---------- Dirty state, save, discard ---------- */
    function changed() {
        dirty = true;
        save.disabled = discard.disabled = false;
        status.className = 'or-status is-dirty';
        status.textContent = 'Unsaved changes';
        preview();
    }
    form.addEventListener('input', changed);

    discard.addEventListener('click', () => {
        if (!confirm('Discard your unsaved changes?')) return;
        dirty = false;
        location.href = 'dashboard.php?page=office_role';
    });

    form.addEventListener('submit', e => {
        if (!dirty) { e.preventDefault(); return; }
        const email = $('c_email').value.trim();
        const bad = email && email.split(/[\s,;]+/).filter(Boolean).find(x => !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(x));
        if (bad) { e.preventDefault(); alert('Please check the email address: ' + bad); $('c_email').focus(); return; }
        const noName = [...list.querySelectorAll('.or-person')].find(r => !r.querySelector('.is-name').value.trim()
            && (r.querySelector('input[name$="[position]"]').value.trim() || r.dataset.src));
        if (noName) { e.preventDefault(); alert('Every person needs a name.'); noName.querySelector('.is-name').focus(); return; }
        const badMail = [...list.querySelectorAll('input[name$="[email]"]')].find(i => i.value.trim() && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(i.value.trim()));
        if (badMail) { e.preventDefault(); badMail.closest('details').open = true; alert('Please check this email: ' + badMail.value); badMail.focus(); return; }
        submitting = true;
        save.disabled = true;
        save.querySelector('span').textContent = 'Saving…';
    });

    document.addEventListener('keydown', e => {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
            e.preventDefault();
            if (dirty) form.requestSubmit ? form.requestSubmit(save) : form.submit();
        }
    });
    window.addEventListener('beforeunload', e => {
        if (!submitting && dirty) { e.preventDefault(); e.returnValue = ''; }
    });

    STAFF.forEach(p => addPerson(p, false));
    syncRows();
    preview();
    if (STARTS_DIRTY) changed();
})();
</script>