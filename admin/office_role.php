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
   Manages the About Us section of the public website:
     1. Introduction text   -> settings key about_office_role
        (General Settings edits the same text, so both stay in sync)
     2. Office functions    -> table office_functions
        Each function has a photo, title and description, and is
        added, edited, hidden, reordered or deleted like a user.

   The table is created automatically the first time this page
   loads. To create it yourself instead, run:

   CREATE TABLE IF NOT EXISTS office_functions (
       id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
       title       VARCHAR(150) NOT NULL,
       position    VARCHAR(150) NOT NULL DEFAULT '',
       description TEXT         NOT NULL,
       photo       VARCHAR(255) NOT NULL DEFAULT '',
       is_active   TINYINT(1)   NOT NULL DEFAULT 1,
       sort_order  INT          NOT NULL DEFAULT 0,
       created_by  VARCHAR(150) NOT NULL DEFAULT '',
       updated_by  VARCHAR(150) NOT NULL DEFAULT '',
       created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
       updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
       KEY idx_office_functions_order (is_active, sort_order)
   ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
========================================================== */

if (!canManageSystem()) {
    http_response_code(403);
    echo '<div class="content"><p style="padding:24px;">Access denied. You do not have permission to edit the public website.</p></div>';
    return;
}

/* =========================
   HELPERS
========================= */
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
if (!function_exists('orNormalize')) {
    /** Unify line breaks and trim the ends. */
    function orNormalize(string $value): string {
        return str_replace(["\r\n", "\r"], "\n", trim($value));
    }
}
if (!function_exists('orOneLine')) {
    /** Collapse all whitespace to single spaces. */
    function orOneLine(string $value): string {
        return trim((string)preg_replace('/\s+/u', ' ', $value));
    }
}
if (!function_exists('orIniBytes')) {
    /** php.ini sizes like "2M" to bytes. */
    function orIniBytes(string $value): int {
        $value = trim($value);
        if ($value === '') return 0;
        $n = (int)$value;
        switch (strtolower(substr($value, -1))) {
            case 'g': $n *= 1024;
            // no break
            case 'm': $n *= 1024;
            // no break
            case 'k': $n *= 1024;
        }
        return $n;
    }
}
if (!function_exists('ofEnsureTable')) {
    function ofEnsureTable(PDO $pdo): void {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS office_functions (
                id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                title       VARCHAR(150) NOT NULL,
                position    VARCHAR(150) NOT NULL DEFAULT '',
                description TEXT         NOT NULL,
                photo       VARCHAR(255) NOT NULL DEFAULT '',
                is_active   TINYINT(1)   NOT NULL DEFAULT 1,
                sort_order  INT          NOT NULL DEFAULT 0,
                created_by  VARCHAR(150) NOT NULL DEFAULT '',
                updated_by  VARCHAR(150) NOT NULL DEFAULT '',
                created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY idx_office_functions_order (is_active, sort_order)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        // Tables made by the earlier version of this page have no position column yet
        if (!$pdo->query("SHOW COLUMNS FROM office_functions LIKE 'position'")->fetch()) {
            $pdo->exec("ALTER TABLE office_functions ADD COLUMN position VARCHAR(150) NOT NULL DEFAULT '' AFTER title");
        }
    }
}
if (!function_exists('ofDeletePhoto')) {
    /** Deletes a photo this page uploaded; refuses any other path. */
    function ofDeletePhoto(string $relPath, string $root): void {
        if (preg_match('#^uploads/office_functions/[a-f0-9]{32}\.(jpg|png|webp)$#', $relPath)) {
            $abs = $root . '/' . $relPath;
            if (is_file($abs) && !@unlink($abs)) {
                error_log('office_role: could not delete photo ' . $relPath);
            }
        }
    }
}
if (!function_exists('ofStorePhoto')) {
    /**
     * Checks and stores an uploaded photo.
     * Returns [relative path or '', error message or ''].
     */
    function ofStorePhoto(?array $file, string $root, string $rel, int $maxBytes, string $maxLabel): array {
        $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($file === null || $err === UPLOAD_ERR_NO_FILE) return ['', ''];
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE || (int)($file['size'] ?? 0) > $maxBytes) {
            return ['', 'That photo is too large. Please use one under ' . $maxLabel . '.'];
        }
        $tmp = (string)($file['tmp_name'] ?? '');
        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
            error_log('office_role upload error code ' . $err);
            return ['', 'The photo did not upload completely. Please try again.'];
        }

        $types = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $info  = @getimagesize($tmp);
        $mime  = is_array($info) ? (string)($info['mime'] ?? '') : '';
        if (function_exists('finfo_open') && ($fi = finfo_open(FILEINFO_MIME_TYPE))) {
            $sniffed = (string)finfo_file($fi, $tmp);
            finfo_close($fi);
            if ($sniffed !== $mime) $mime = ''; // both checks must agree
        }
        if (!isset($types[$mime])) {
            return ['', 'Please upload a JPG, PNG or WebP photo.'];
        }
        if ($info[0] < 200 || $info[1] < 150) {
            return ['', 'That photo is too small. Please use one at least 200 × 150 pixels (800 pixels wide looks best).'];
        }
        if ($info[0] > 8000 || $info[1] > 8000) {
            return ['', 'That photo is too big. Please use one under 8000 pixels on each side.'];
        }

        $dir = $root . '/' . $rel;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            error_log('office_role: cannot create ' . $dir);
            return ['', 'The photo could not be stored on the server. Please contact the system administrator.'];
        }
        $guard = $dir . '/.htaccess'; // never let anything in this folder run as code
        if (!is_file($guard)) {
            @file_put_contents($guard, "Options -Indexes\n<FilesMatch \"\\.(php\\d?|phtml|phar|cgi|pl|py|sh)$\">\n    Require all denied\n</FilesMatch>\n");
        }
        $name = bin2hex(random_bytes(16)) . '.' . $types[$mime];
        if (!@move_uploaded_file($tmp, $dir . '/' . $name)) {
            error_log('office_role: move_uploaded_file failed for ' . $dir);
            return ['', 'The photo could not be stored on the server. Please contact the system administrator.'];
        }
        @chmod($dir . '/' . $name, 0644);
        return [$rel . '/' . $name, ''];
    }
}

/* =========================
   SETTINGS
========================= */
$orKey      = 'about_office_role';
$orMaxChars = 5000;
$orPending  = 'To be posted soon by the Office of International Affairs.'; // what the website shows when empty

$ofMaxTitle = 120;
$ofMaxDesc  = 1000;
$ofRoot     = dirname(__DIR__);           // project root (the folder that holds config/)
$ofPhotoRel = 'uploads/office_functions';

$ofMaxPhoto = 5 * 1024 * 1024;            // 5 MB, or less if PHP's own limits are lower
foreach (['upload_max_filesize', 'post_max_size'] as $iniKey) {
    $limit = orIniBytes((string)ini_get($iniKey));
    if ($limit > 0) $ofMaxPhoto = min($ofMaxPhoto, $limit);
}
$ofMaxPhotoLabel = rtrim(rtrim(number_format($ofMaxPhoto / 1048576, 1), '0'), '.') . ' MB';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];
$userId    = (int)($_SESSION['user_id'] ?? 0);
$editor    = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')) ?: 'Administrator';

$backTo = static function (string $anchor = ''): void {
    header('Location: dashboard.php?page=office_role' . ($anchor !== '' ? '#' . $anchor : ''));
    exit;
};
$flash = static function (string $type, string $message): void {
    $_SESSION['or_flash'] = ['type' => $type, 'message' => $message];
};

/* =========================
   ACTIONS (POST)
========================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Request bigger than post_max_size: PHP drops every field
    if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $flash('error', 'That photo is too large to upload. Please use one under ' . $ofMaxPhotoLabel . '.');
        $backTo('functions');
    }

    $action = (string)($_POST['or_action'] ?? '');

    if (!hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {
        $flash('error', 'Your session expired. Please try again.');
        if ($action === 'save_intro') {
            $_SESSION['or_draft'] = orNormalize((string)($_POST[$orKey] ?? ''));
        }
        $backTo($action === 'save_intro' ? '' : 'functions');
    }

    /* ---------- Introduction text ---------- */
    if ($action === 'save_intro') {
        $text = orNormalize((string)($_POST[$orKey] ?? ''));
        $base = (string)($_POST['or_base'] ?? '');

        if (mb_strlen($text) > $orMaxChars) {
            $flash('error', 'The introduction is too long. Please keep it under ' . number_format($orMaxChars) . ' characters.');
            $_SESSION['or_draft'] = $text;
            $backTo();
        }

        $pdo = null;
        try {
            $pdo = db();
            $pdo->beginTransaction();
            $cur = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = ? FOR UPDATE");
            $cur->execute([$orKey]);
            $current = orNormalize((string)($cur->fetchColumn() ?: ''));

            if (!hash_equals(sha1($current), $base)) {
                $pdo->rollBack();
                $flash('error', 'Someone else changed the introduction while you were editing. Your version is kept below. Check the website, then save again to replace theirs.');
                $_SESSION['or_draft'] = $text;
            } elseif ($text === $current) {
                $pdo->rollBack();
                $flash('info', 'Nothing changed in the introduction, so nothing was saved.');
            } else {
                $up = $pdo->prepare("
                    INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
                    ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
                ");
                $up->execute([$orKey, $text]);
                $up->execute([$orKey . '_updated_at', date('Y-m-d H:i:s')]);
                $up->execute([$orKey . '_updated_by', $editor]);
                $pdo->commit();

                logAudit($pdo, $userId, 'update_office_role', $text === ''
                    ? 'Cleared the Role of the Internationalization Office introduction (public website)'
                    : 'Updated the Role of the Internationalization Office introduction (public website)');
                $flash('success', $text === ''
                    ? 'Introduction cleared. The website now shows "' . $orPending . '"'
                    : 'Introduction saved. The public website now shows the updated text.');
            }
        } catch (Throwable $e) {
            if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
            error_log('office_role save_intro: ' . $e->getMessage());
            $flash('error', 'Could not save the introduction. Please try again.');
            $_SESSION['or_draft'] = $text;
        }
        $backTo();
    }

    /* ---------- Add / edit a function ---------- */
    if ($action === 'save_function') {
        $id          = max(0, (int)($_POST['id'] ?? 0));
        $title       = orOneLine((string)($_POST['title'] ?? ''));
        $position    = orOneLine((string)($_POST['position'] ?? ''));
        $desc       = orNormalize((string)($_POST['description'] ?? ''));
        $active      = ($_POST['is_active'] ?? '0') === '1';
        $removePhoto = ($_POST['remove_photo'] ?? '0') === '1';
        $file        = $_FILES['photo'] ?? null;
        $hasUpload   = is_array($file) && (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

        $error = '';
        if ($title === '') {
            $error = 'Please enter a name or title.';
        } elseif (mb_strlen($title) > $ofMaxTitle) {
            $error = 'The name or title is too long. Please keep it under ' . $ofMaxTitle . ' characters.';
        } elseif (mb_strlen($position) > $ofMaxTitle) {
            $error = 'The position / role is too long. Please keep it under ' . $ofMaxTitle . ' characters.';
        } elseif ($desc === '') {
            $error = 'Please add the info.';
        } elseif (mb_strlen($desc) > $ofMaxDesc) {
            $error = 'The info is too long. Please keep it under ' . number_format($ofMaxDesc) . ' characters.';
        }

        $newPhoto = '';
        if ($error === '' && $hasUpload) {
            [$newPhoto, $error] = ofStorePhoto($file, $ofRoot, $ofPhotoRel, $ofMaxPhoto, $ofMaxPhotoLabel);
        }

        if ($error === '') {
            $pdo = null;
            try {
                $pdo = db();
                ofEnsureTable($pdo);
                $pdo->beginTransaction();

                if ($id > 0) {
                    $st = $pdo->prepare("SELECT * FROM office_functions WHERE id = ? FOR UPDATE");
                    $st->execute([$id]);
                    $row = $st->fetch(PDO::FETCH_ASSOC);

                    if (!$row) {
                        $pdo->rollBack();
                        $error = 'This function no longer exists. Someone may have deleted it. You can add it again as a new function.';
                        $id = 0;
                    } else {
                        $oldPhoto   = (string)$row['photo'];
                        $finalPhoto = $newPhoto !== '' ? $newPhoto : ($removePhoto ? '' : $oldPhoto);

                        $pdo->prepare("
                            UPDATE office_functions
                               SET title = ?, position = ?, description = ?, photo = ?, is_active = ?, updated_by = ?
                             WHERE id = ?
                        ")->execute([$title, $position, $desc, $finalPhoto, $active ? 1 : 0, $editor, $id]);
                        $pdo->commit();

                        if ($oldPhoto !== '' && $oldPhoto !== $finalPhoto) ofDeletePhoto($oldPhoto, $ofRoot);
                        $newPhoto = ''; // in use now

                        logAudit($pdo, $userId, 'update_office_function', 'Updated office function "' . $title . '" (public website)');
                        $flash('success', '"' . $title . '" was updated.' . ($active ? '' : ' It is hidden from the website.'));
                    }
                } else {
                    $next = (int)$pdo->query("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM office_functions")->fetchColumn();
                    $pdo->prepare("
                        INSERT INTO office_functions (title, position, description, photo, is_active, sort_order, created_by, updated_by)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                    ")->execute([$title, $position, $desc, $newPhoto, $active ? 1 : 0, $next, $editor, $editor]);
                    $pdo->commit();
                    $newPhoto = ''; // in use now

                    logAudit($pdo, $userId, 'add_office_function', 'Added office function "' . $title . '" (public website)');
                    $flash('success', '"' . $title . '" was added.' . ($active ? ' It now shows on the website.' : ' It is hidden from the website until you show it.'));
                }
            } catch (Throwable $e) {
                if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
                error_log('office_role save_function: ' . $e->getMessage());
                $error = 'Could not save the function. Please try again.';
            }
        }

        if ($newPhoto !== '') ofDeletePhoto($newPhoto, $ofRoot); // uploaded but not saved

        if ($error !== '') {
            if ($hasUpload && stripos($error, 'photo') === false) $error .= ' Please choose the photo again too.';
            $flash('error', $error);
            $_SESSION['of_draft'] = [
                'id' => $id, 'title' => $title, 'position' => $position, 'description' => $desc,
                'is_active' => $active, 'remove_photo' => $removePhoto,
            ];
        }
        $backTo('functions');
    }

    /* ---------- Delete a function ---------- */
    if ($action === 'delete_function') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            $pdo = db();
            $st = $pdo->prepare("SELECT title, photo FROM office_functions WHERE id = ?");
            $st->execute([$id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $flash('info', 'That function was already deleted.');
            } else {
                $pdo->prepare("DELETE FROM office_functions WHERE id = ?")->execute([$id]);
                ofDeletePhoto((string)$row['photo'], $ofRoot);
                logAudit($pdo, $userId, 'delete_office_function', 'Deleted office function "' . $row['title'] . '" (public website)');
                $flash('success', '"' . $row['title'] . '" was deleted.');
            }
        } catch (Throwable $e) {
            error_log('office_role delete_function: ' . $e->getMessage());
            $flash('error', 'Could not delete the function. Please try again.');
        }
        $backTo('functions');
    }

    /* ---------- Show / hide on the website ---------- */
    if ($action === 'toggle_function') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            $pdo = db();
            $st = $pdo->prepare("SELECT title, is_active FROM office_functions WHERE id = ?");
            $st->execute([$id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $flash('info', 'That function no longer exists.');
            } else {
                $nowActive = (int)$row['is_active'] === 1 ? 0 : 1;
                $pdo->prepare("UPDATE office_functions SET is_active = ?, updated_by = ? WHERE id = ?")->execute([$nowActive, $editor, $id]);
                logAudit($pdo, $userId, 'toggle_office_function', ($nowActive ? 'Showed' : 'Hid') . ' office function "' . $row['title'] . '" on the public website');
                $flash('success', '"' . $row['title'] . '" is now ' . ($nowActive ? 'shown on' : 'hidden from') . ' the website.');
            }
        } catch (Throwable $e) {
            error_log('office_role toggle_function: ' . $e->getMessage());
            $flash('error', 'Could not change whether the function is shown. Please try again.');
        }
        $backTo('functions');
    }

    /* ---------- Move up / down ---------- */
    if ($action === 'move_function') {
        $id  = (int)($_POST['id'] ?? 0);
        $dir = ($_POST['dir'] ?? '') === 'up' ? -1 : 1;
        $pdo = null;
        try {
            $pdo = db();
            $pdo->beginTransaction();
            $ids = array_map('intval', $pdo->query("SELECT id FROM office_functions ORDER BY sort_order, id FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN));
            $i = array_search($id, $ids, true);
            $j = $i === false ? false : $i + $dir;
            if ($i !== false && $j >= 0 && $j < count($ids)) {
                [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
                $upd = $pdo->prepare("UPDATE office_functions SET sort_order = ? WHERE id = ?");
                foreach ($ids as $pos => $fid) $upd->execute([$pos + 1, $fid]); // also repairs any gaps or ties
                $pdo->commit();
                logAudit($pdo, $userId, 'reorder_office_function', 'Changed the order of the office functions (public website)');
            } else {
                $pdo->rollBack();
            }
        } catch (Throwable $e) {
            if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
            error_log('office_role move_function: ' . $e->getMessage());
            $flash('error', 'Could not change the order. Please try again.');
        }
        $backTo('functions');
    }

    $backTo();
}

/* =========================
   LOAD
========================= */
$saved     = ['text' => '', 'updated_at' => '', 'updated_by' => ''];
$functions = [];
$loadError = '';
try {
    $pdo = db();
    $st = $pdo->prepare("SELECT setting_key, setting_value FROM settings WHERE setting_key IN (?, ?, ?)");
    $st->execute([$orKey, $orKey . '_updated_at', $orKey . '_updated_by']);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $value = (string)$row['setting_value'];
        if ($row['setting_key'] === $orKey)                    $saved['text'] = orNormalize($value);
        elseif ($row['setting_key'] === $orKey . '_updated_at') $saved['updated_at'] = $value;
        else                                                    $saved['updated_by'] = $value;
    }

    ofEnsureTable($pdo);
    $functions = $pdo->query("
        SELECT id, title, position, description, photo, is_active, updated_by, updated_at
          FROM office_functions
         ORDER BY sort_order, id
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('office_role load: ' . $e->getMessage());
    $loadError = 'The saved content could not be loaded, so editing is turned off to protect what is live on the website. Please refresh the page.';
}

$flashMsg = $_SESSION['or_flash'] ?? null;
$draft    = $_SESSION['or_draft'] ?? null;
$fnDraft  = $_SESSION['of_draft'] ?? null;
unset($_SESSION['or_flash'], $_SESSION['or_draft'], $_SESSION['of_draft']);

$canEdit     = $loadError === '';
$editorValue = is_string($draft) ? $draft : $saved['text'];
$isLive      = $saved['text'] !== '';

$updatedLine = '';
if ($saved['updated_at'] !== '' && ($ts = strtotime($saved['updated_at']))) {
    $updatedLine = 'Last saved ' . date('M j, Y, g:i A', $ts) . ($saved['updated_by'] !== '' ? ' by ' . $saved['updated_by'] : '');
}

$visibleCount = 0;
$fnForJs = [];
foreach ($functions as $f) {
    if ((int)$f['is_active'] === 1) $visibleCount++;
    $fnForJs[(int)$f['id']] = [
        'id'          => (int)$f['id'],
        'title'       => (string)$f['title'],
        'position'    => (string)($f['position'] ?? ''),
        'description' => (string)$f['description'],
        'photo'       => $f['photo'] !== '' ? '../' . $f['photo'] : '',
        'is_active'   => (int)$f['is_active'] === 1,
    ];
}
$photoUrl = static fn(array $f): string => $f['photo'] !== '' ? '../' . $f['photo'] : ''; // this page sits one folder below the project root

$flashType = in_array($flashMsg['type'] ?? '', ['success', 'error', 'info'], true) ? $flashMsg['type'] : 'error';
$flashIcon = ['success' => 'fa-circle-check', 'error' => 'fa-circle-exclamation', 'info' => 'fa-circle-info'][$flashType];
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
?>

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<style>
/* ---- Page wrapper (same reset as the other admin pages) ---- */
.content.or-page {
    margin: 0 !important; padding: 0 !important;
    position: static !important; top: auto !important; transform: none !important;
    min-height: 0 !important; height: auto !important; display: block !important;
}
.content.or-page::before, .content.or-page::after { content: none !important; display: none !important; }
.or-page [hidden], .of-modal [hidden] { display: none !important; }

/* ---- Page header (matches Partners) ---- */
.or-page .pp-head { display: flex; flex-direction: column; align-items: flex-start; gap: 12px; margin: 0 0 22px; }
.or-page .pp-head-title {
    font-family: var(--font, 'Oswald', sans-serif);
    font-size: 26px; font-weight: 600; line-height: 1.15; color: var(--ink, #0c1f4a); margin: 0;
}
.or-page .pp-head-title::after {
    content: ''; display: block; width: 44px; height: 4px; border-radius: 4px; margin-top: 10px;
    background: linear-gradient(90deg, var(--gold, #f0b429), var(--gold-deep, #b98512));
}
.or-page .pp-head-sub { margin: 0; max-width: 720px; font-size: 13.5px; line-height: 1.5; color: var(--text-soft, #64748b); }

/* ---- Flash ---- */
.or-flash {
    display: flex; align-items: flex-start; gap: 10px;
    padding: 12px 16px; border-radius: 12px; margin: 0 0 18px;
    font-size: 14px; font-weight: 500; line-height: 1.5; border: 1px solid;
}
.or-flash i { margin-top: 3px; }
.or-flash.is-success { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
.or-flash.is-error   { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
.or-flash.is-info    { background: #eff6ff; color: #1d4ed8; border-color: #bfdbfe; }

/* ---- Layout ---- */
.or-grid { display: grid; grid-template-columns: minmax(0, 1.15fr) minmax(0, .85fr); gap: 20px; align-items: start; }
.or-col { display: grid; gap: 20px; min-width: 0; }
.or-card {
    background: #fff; border: 1px solid #e2e8f0; border-radius: 16px;
    box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 12px 28px -18px rgba(12, 31, 74, .25);
    padding: 20px 22px; min-width: 0;
}
.or-card-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 16px; flex-wrap: wrap; }
.or-card-title { display: flex; align-items: center; gap: 10px; font-weight: 600; font-size: 15px; color: #0c1f4a; }
.or-card-title i {
    width: 34px; height: 34px; border-radius: 10px; display: inline-flex; align-items: center; justify-content: center;
    background: linear-gradient(135deg, #0c1f4a, #1d3f93); color: #f0b429; font-size: 14px;
}
.or-card-title small { font-weight: 500; font-size: 12.5px; color: #64748b; }

/* ---- Status chip ---- */
.or-status { display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px; border-radius: 999px; font-size: 12px; font-weight: 600; white-space: nowrap; }
.or-status::before { content: ''; width: 7px; height: 7px; border-radius: 50%; background: currentColor; }
.or-status.is-live  { background: #dcfce7; color: #15803d; }
.or-status.is-empty { background: #f1f5f9; color: #64748b; }
.or-status.is-dirty { background: #fef3c7; color: #b45309; }

/* ---- Form controls ---- */
.or-label-row { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 8px; }
.or-label { display: block; font-size: 13px; font-weight: 600; color: #0c1f4a; }
.or-label .req { color: #b91c1c; }
.or-label small { font-weight: 500; color: #94a3b8; }
.or-textarea, .or-input {
    width: 100%; box-sizing: border-box; border: 1px solid #dbe3ef; border-radius: 12px; background: #f8fafd;
    font: 14.5px/1.65 'Inter', system-ui, -apple-system, 'Segoe UI', sans-serif; color: #0f172a;
    transition: border-color .15s, box-shadow .15s, background .15s;
}
.or-textarea { min-height: 200px; resize: vertical; padding: 14px 16px; }
.or-input { padding: 10px 14px; border-radius: 10px; font-size: 14px; }
.or-textarea:hover, .or-input:hover { border-color: #b8c6dc; }
.or-textarea:focus, .or-input:focus { outline: none; border-color: #1d3f93; background: #fff; box-shadow: 0 0 0 3px rgba(29, 63, 147, .14); }
.or-textarea::placeholder, .or-input::placeholder { color: #94a3b8; }
.or-textarea[readonly] { background: #f1f5f9; color: #64748b; cursor: not-allowed; }
.or-meta-row { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; margin-top: 8px; }
.or-hint { font-size: 12.5px; color: #64748b; line-height: 1.5; }
.or-hint kbd { font: 600 11px/1 'Inter', system-ui, sans-serif; padding: 2px 5px; border: 1px solid #cbd5e1; border-bottom-width: 2px; border-radius: 4px; background: #fff; color: #475569; }
.or-count { font-size: 12.5px; color: #64748b; white-space: nowrap; font-variant-numeric: tabular-nums; }
.or-count.is-near { color: #b45309; font-weight: 600; }
.or-count.is-over { color: #b91c1c; font-weight: 700; }

.or-tool {
    display: inline-flex; align-items: center; gap: 6px; padding: 5px 10px; border-radius: 8px;
    font-size: 12.5px; font-weight: 600; color: #1d3f93; background: #eef2fb; border: 1px solid #dbe3f5; cursor: pointer;
}
.or-tool:hover:not(:disabled) { background: #e2e9f8; }
.or-tool:focus-visible { outline: 3px solid rgba(29, 63, 147, .3); outline-offset: 2px; }
.or-tool:disabled { opacity: .45; cursor: not-allowed; }
.or-tool.is-danger { color: #b91c1c; background: #fef2f2; border-color: #fecaca; }
.or-tool.is-danger:hover:not(:disabled) { background: #fee2e2; }

/* ---- Buttons ---- */
.or-actions { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-top: 18px; padding-top: 16px; border-top: 1px solid #eef2f7; }
.or-updated { margin-right: auto; font-size: 12.5px; color: #64748b; display: inline-flex; align-items: center; gap: 6px; }
.or-btn {
    display: inline-flex; align-items: center; justify-content: center; gap: 8px; padding: 10px 18px; border-radius: 10px;
    font-size: 14px; font-weight: 600; cursor: pointer; border: 1px solid transparent; text-decoration: none;
    transition: background .15s, color .15s, border-color .15s, box-shadow .15s, opacity .15s;
}
.or-btn:focus-visible { outline: 3px solid rgba(29, 63, 147, .3); outline-offset: 2px; }
.or-btn:disabled { opacity: .45; cursor: not-allowed; box-shadow: none; }
.or-btn-primary { background: linear-gradient(135deg, #0c1f4a, #1d3f93); color: #fff; box-shadow: 0 8px 18px -10px rgba(12, 31, 74, .7); }
.or-btn-primary:not(:disabled):hover { background: linear-gradient(135deg, #17306b, #1d3f93); }
.or-btn-ghost { background: #fff; color: #475569; border-color: #e2e8f0; }
.or-btn-ghost:not(:disabled):hover { background: #f8fafc; color: #0c1f4a; border-color: #cbd5e1; }
.or-btn-danger { background: #dc2626; color: #fff; }
.or-btn-danger:not(:disabled):hover { background: #b91c1c; }
.or-btn-sm { padding: 8px 14px; font-size: 13.5px; }

/* ---- Function list (like the users table) ---- */
.of-toolbar { display: flex; gap: 10px; margin-bottom: 14px; }
.of-search { position: relative; flex: 1; }
.of-search i { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: #94a3b8; font-size: 13px; }
.of-search .or-input { padding-left: 34px; }
.of-list { list-style: none; margin: 0; padding: 0; display: grid; gap: 10px; }
.of-row {
    display: grid; grid-template-columns: 30px 72px minmax(0, 1fr) auto; gap: 14px; align-items: center;
    padding: 10px 12px; border: 1px solid #e2e8f0; border-radius: 14px; background: #fff;
    transition: border-color .15s, box-shadow .15s;
}
.of-row:hover { border-color: #cbd5e1; box-shadow: 0 6px 16px -12px rgba(12, 31, 74, .35); }
.of-row.is-hidden { background: #f8fafc; }
.of-row.is-hidden .of-thumb, .of-row.is-hidden .of-main { opacity: .6; }
.of-num { font-size: 12px; font-weight: 700; color: #94a3b8; text-align: center; font-variant-numeric: tabular-nums; }
.of-thumb {
    width: 72px; height: 52px; border-radius: 10px; overflow: hidden; background: linear-gradient(135deg, #e8eefb, #f6f8fc);
    display: flex; align-items: center; justify-content: center; color: #1d3f93; font-size: 18px;
}
.of-thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
.of-main { min-width: 0; }
.of-title { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; font-weight: 600; font-size: 14px; color: #0c1f4a; }
.of-badge { padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 700; background: #e2e8f0; color: #475569; }
.of-position { margin-top: 2px; font-size: 12.5px; font-weight: 600; color: #b98512; display: flex; align-items: center; gap: 6px; }
.of-desc {
    margin-top: 3px; font-size: 12.5px; line-height: 1.5; color: #64748b;
    display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;
}
.of-row-actions { display: flex; align-items: center; gap: 4px; }
.of-row-actions form { margin: 0; display: contents; }
.of-icon {
    width: 32px; height: 32px; border-radius: 8px; border: 1px solid transparent; background: transparent;
    display: inline-flex; align-items: center; justify-content: center; color: #475569; cursor: pointer; font-size: 13px;
}
.of-icon:hover:not(:disabled) { background: #f1f5f9; border-color: #e2e8f0; color: #0c1f4a; }
.of-icon.is-danger:hover:not(:disabled) { background: #fef2f2; border-color: #fecaca; color: #b91c1c; }
.of-icon:focus-visible { outline: 3px solid rgba(29, 63, 147, .3); outline-offset: 1px; }
.of-icon:disabled { opacity: .3; cursor: not-allowed; }
.of-sep { width: 1px; height: 20px; background: #e2e8f0; margin: 0 4px; }
.of-empty {
    padding: 34px 16px; border: 2px dashed #e2e8f0; border-radius: 14px; text-align: center; color: #64748b; font-size: 14px;
}
.of-empty i { display: block; font-size: 26px; color: #b98512; margin-bottom: 10px; }
.of-empty p { margin: 0 0 14px; }

/* ---- Modal (add / edit, delete) ---- */
.of-modal {
    width: min(560px, calc(100vw - 32px)); max-height: calc(100vh - 32px); padding: 0; border: 0; border-radius: 18px;
    box-shadow: 0 30px 70px -20px rgba(12, 31, 74, .55); color: #0f172a; overflow: auto;
}
.of-modal::backdrop { background: rgba(12, 31, 74, .45); backdrop-filter: blur(2px); }
.of-modal form { margin: 0; }
.of-modal-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 18px 22px; border-bottom: 1px solid #eef2f7; }
.of-modal-head h3 { margin: 0; font-size: 17px; font-weight: 700; color: #0c1f4a; display: flex; align-items: center; gap: 10px; }
.of-modal-head h3 i { color: #b98512; }
.of-modal-body { padding: 18px 22px; display: grid; gap: 16px; }
.of-modal-foot { display: flex; justify-content: flex-end; gap: 10px; padding: 14px 22px 18px; border-top: 1px solid #eef2f7; background: #fbfcfe; }
.of-field-meta { display: flex; justify-content: space-between; gap: 10px; margin-top: 6px; }
.of-field-error { font-size: 12.5px; font-weight: 600; color: #b91c1c; }

.of-photo { display: grid; grid-template-columns: 150px minmax(0, 1fr); gap: 14px; align-items: center; }
.of-photo-box {
    position: relative; width: 150px; aspect-ratio: 4 / 3; border-radius: 12px; overflow: hidden;
    background: linear-gradient(135deg, #e8eefb, #f6f8fc); border: 2px dashed #cbd5e1;
    display: flex; align-items: center; justify-content: center; color: #1d3f93; cursor: pointer;
    transition: border-color .15s, background .15s;
}
.of-photo-box:hover, .of-photo-box.is-over { border-color: #1d3f93; }
.of-photo-box:focus-within { outline: 3px solid rgba(29, 63, 147, .3); outline-offset: 2px; }
.of-photo-box.has-photo { border-style: solid; border-color: #e2e8f0; }
.of-photo-box img { width: 100%; height: 100%; object-fit: cover; display: block; }
.of-photo-box .of-photo-empty { display: grid; justify-items: center; gap: 4px; font-size: 12px; font-weight: 600; text-align: center; padding: 8px; }
.of-photo-box .of-photo-empty i { font-size: 22px; }
.of-photo-box input { position: absolute; width: 1px; height: 1px; opacity: 0; pointer-events: none; }
.of-photo-side { display: grid; gap: 8px; min-width: 0; }
.of-photo-buttons { display: flex; gap: 8px; flex-wrap: wrap; }
.of-photo-note { font-size: 12px; color: #64748b; line-height: 1.5; }
.of-photo-note em { font-style: normal; font-weight: 600; color: #b45309; }

.of-switch { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 14px; border: 1px solid #e2e8f0; border-radius: 12px; cursor: pointer; }
.of-switch span { font-size: 13.5px; color: #0c1f4a; font-weight: 600; }
.of-switch small { display: block; font-weight: 500; color: #64748b; font-size: 12px; margin-top: 2px; }
.of-switch input { appearance: none; -webkit-appearance: none; width: 42px; height: 24px; border-radius: 999px; background: #cbd5e1; position: relative; cursor: pointer; flex-shrink: 0; transition: background .15s; margin: 0; }
.of-switch input::after { content: ''; position: absolute; top: 3px; left: 3px; width: 18px; height: 18px; border-radius: 50%; background: #fff; box-shadow: 0 1px 3px rgba(0,0,0,.25); transition: transform .15s; }
.of-switch input:checked { background: #16a34a; }
.of-switch input:checked::after { transform: translateX(18px); }
.of-switch input:focus-visible { outline: 3px solid rgba(29, 63, 147, .3); outline-offset: 2px; }

.of-confirm-body { padding: 22px; display: flex; gap: 14px; align-items: flex-start; }
.of-confirm-body > i { width: 42px; height: 42px; border-radius: 12px; background: #fef2f2; color: #dc2626; display: inline-flex; align-items: center; justify-content: center; font-size: 18px; flex-shrink: 0; }
.of-confirm-body h3 { margin: 0 0 6px; font-size: 16px; color: #0c1f4a; }
.of-confirm-body p { margin: 0; font-size: 13.5px; line-height: 1.55; color: #475569; }

/* ---- Website preview ---- */
.or-preview-col { position: sticky; top: 16px; }
.or-link { font-size: 13px; font-weight: 600; color: #1d3f93; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; }
.or-link:hover { text-decoration: underline; }
.or-browser { border: 1px solid #e2e8f0; border-radius: 14px; overflow: hidden; background: #f6f8fc; }
.or-browser-bar { display: flex; align-items: center; gap: 6px; padding: 9px 12px; background: #fff; border-bottom: 1px solid #e2e8f0; }
.or-browser-bar span { width: 9px; height: 9px; border-radius: 50%; background: #e2e8f0; }
.or-browser-bar span:nth-child(1) { background: #fca5a5; }
.or-browser-bar span:nth-child(2) { background: #fcd34d; }
.or-browser-bar span:nth-child(3) { background: #86efac; }
.or-browser-bar em {
    margin-left: 8px; flex: 1; font-style: normal; font-size: 11.5px; color: #64748b;
    background: #f1f5f9; border-radius: 6px; padding: 4px 10px; overflow: hidden; white-space: nowrap; text-overflow: ellipsis;
}
.or-browser-body { padding: 22px 20px 24px; max-height: 640px; overflow: auto; }
.or-eyebrow { display: inline-block; font-size: 11px; font-weight: 700; letter-spacing: .12em; text-transform: uppercase; color: #b98512; margin-bottom: 12px; }
.or-about-card {
    background: #fff; border: 1px solid #e6ebf3; border-radius: 16px; padding: 20px 22px;
    border-top: 4px solid #f0b429; box-shadow: 0 10px 24px -18px rgba(12, 31, 74, .45);
}
.or-about-card h3 { margin: 0 0 10px; font: 700 17px/1.3 'Plus Jakarta Sans', 'Inter', sans-serif; color: #0c1f4a; }
.or-preview-text { margin: 0; font: 14px/1.7 'Inter', system-ui, sans-serif; color: #475569; white-space: pre-line; overflow-wrap: anywhere; }
.or-preview-text.is-pending { font-style: italic; color: #94a3b8; }
.or-preview-fns { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 12px; margin-top: 16px; }
.or-preview-fn { background: #fff; border: 1px solid #e6ebf3; border-radius: 14px; overflow: hidden; box-shadow: 0 8px 18px -16px rgba(12, 31, 74, .5); }
.or-preview-fn-photo { aspect-ratio: 16 / 10; background: linear-gradient(135deg, #0c1f4a, #1d3f93); display: flex; align-items: center; justify-content: center; color: #f0b429; font-size: 20px; }
.or-preview-fn-photo img { width: 100%; height: 100%; object-fit: cover; display: block; }
.or-preview-fn-body { padding: 10px 12px 12px; }
.or-preview-fn h4 { margin: 0 0 4px; font: 700 13px/1.35 'Plus Jakarta Sans', 'Inter', sans-serif; color: #0c1f4a; }
.or-preview-fn-position { margin: -2px 0 6px; font-size: 11.5px; font-weight: 700; color: #b98512; }
.or-preview-fn p { margin: 0; font-size: 12px; line-height: 1.55; color: #64748b; white-space: pre-line; overflow-wrap: anywhere; }

.or-tips { list-style: none; margin: 16px 0 0; padding: 0; display: grid; gap: 8px; }
.or-tips li { display: flex; gap: 10px; font-size: 12.5px; line-height: 1.5; color: #475569; }
.or-tips i { color: #b98512; margin-top: 3px; width: 14px; text-align: center; }

@media (max-width: 1100px) {
    .or-grid { grid-template-columns: 1fr; }
    .or-preview-col { position: static; }
    .or-browser-body { max-height: none; }
}
@media (max-width: 640px) {
    .or-card { padding: 16px; }
    .or-meta-row { flex-direction: column; gap: 4px; }
    .or-actions .or-btn { flex: 1; }
    .or-updated { width: 100%; }
    .of-row { grid-template-columns: 56px minmax(0, 1fr); }
    .of-num { display: none; }
    .of-thumb { width: 56px; height: 44px; }
    .of-row-actions { grid-column: 1 / -1; justify-content: flex-end; border-top: 1px solid #eef2f7; padding-top: 6px; }
    .of-photo { grid-template-columns: 1fr; }
    .of-photo-box { width: 100%; }
}
</style>

<div class="content or-page">
    <header class="pp-head">
        <h2 class="pp-head-title">Role of the Internationalization Office</h2>
        <p class="pp-head-sub">Write a short introduction, then add each function of the office with a photo. Both appear in the About Us section of the public website.</p>
    </header>

    <?php if ($flashMsg): ?>
        <div class="or-flash is-<?= h($flashType) ?>" role="<?= $flashType === 'error' ? 'alert' : 'status' ?>">
            <i class="fa-solid <?= h($flashIcon) ?>" aria-hidden="true"></i>
            <span><?= h($flashMsg['message'] ?? '') ?></span>
        </div>
    <?php endif; ?>
    <?php if ($loadError): ?>
        <div class="or-flash is-error" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i> <span><?= h($loadError) ?></span></div>
    <?php endif; ?>

    <div class="or-grid">
        <div class="or-col">

            <!-- ================= INTRODUCTION ================= -->
            <form class="or-card" method="POST" id="orForm">
                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                <input type="hidden" name="or_action" value="save_intro">
                <input type="hidden" name="or_base" value="<?= h(sha1($saved['text'])) ?>">

                <div class="or-card-head">
                    <div class="or-card-title"><i class="fa-solid fa-pen-to-square" aria-hidden="true"></i> Introduction</div>
                    <span class="or-status <?= $isLive ? 'is-live' : 'is-empty' ?>" id="orStatus" aria-live="polite"
                          data-live="<?= $isLive ? '1' : '0' ?>"><?= $isLive ? 'Live on website' : 'Not posted yet' ?></span>
                </div>

                <label class="or-label" for="orText" style="margin-bottom:8px;">What the office does, in a few sentences</label>
                <textarea class="or-textarea" id="orText" name="<?= h($orKey) ?>" maxlength="<?= (int)$orMaxChars ?>" spellcheck="true"
                          aria-describedby="orHint orCount"<?= $canEdit ? '' : ' readonly' ?>
                          placeholder="The Internationalization Office leads the University's international linkages and mobility programs, connecting students, faculty and staff with partner institutions around the world."><?= h($editorValue) ?></textarea>

                <div class="or-meta-row">
                    <span class="or-hint" id="orHint">Leave it blank to show &ldquo;<?= h($orPending) ?>&rdquo; <kbd>Ctrl</kbd>+<kbd>S</kbd> saves.</span>
                    <span class="or-count" id="orCount"><b>0</b> / <?= number_format($orMaxChars) ?></span>
                </div>

                <div class="or-actions">
                    <span class="or-updated">
                        <i class="fa-regular fa-clock" aria-hidden="true"></i>
                        <?= $updatedLine !== '' ? h($updatedLine) : 'Not saved from this page yet' ?>
                    </span>
                    <button type="button" class="or-btn or-btn-ghost or-btn-sm" id="orDiscard" disabled>
                        <i class="fa-solid fa-rotate-left" aria-hidden="true"></i> Discard
                    </button>
                    <button type="submit" class="or-btn or-btn-primary or-btn-sm" id="orSave" disabled>
                        <i class="fa-solid fa-floppy-disk" aria-hidden="true"></i> <span>Save introduction</span>
                    </button>
                </div>
            </form>

            <!-- ================= FUNCTIONS ================= -->
            <section class="or-card" id="functions" aria-labelledby="ofHeading">
                <div class="or-card-head">
                    <div class="or-card-title" id="ofHeading">
                        <i class="fa-solid fa-layer-group" aria-hidden="true"></i>
                        <span>Office functions <small>&middot; <?= count($functions) ?> total, <?= $visibleCount ?> on the website</small></span>
                    </div>
                    <button type="button" class="or-btn or-btn-primary or-btn-sm" id="ofAdd"<?= $canEdit ? '' : ' disabled' ?>>
                        <i class="fa-solid fa-plus" aria-hidden="true"></i> Add function
                    </button>
                </div>

                <?php if (!$functions): ?>
                    <div class="of-empty">
                        <i class="fa-solid fa-layer-group" aria-hidden="true"></i>
                        <p>No functions yet. Add each thing the office does, such as partnerships, student exchange or international visitors.</p>
                        <button type="button" class="or-btn or-btn-ghost or-btn-sm" data-of-add<?= $canEdit ? '' : ' disabled' ?>>
                            <i class="fa-solid fa-plus" aria-hidden="true"></i> Add the first function
                        </button>
                    </div>
                <?php else: ?>
                    <?php if (count($functions) > 5): ?>
                        <div class="of-toolbar">
                            <label class="of-search">
                                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                                <input class="or-input" type="search" id="ofSearch" placeholder="Search functions" aria-label="Search functions">
                            </label>
                        </div>
                    <?php endif; ?>

                    <ol class="of-list" id="ofList">
                        <?php foreach ($functions as $i => $f):
                            $fid    = (int)$f['id'];
                            $active = (int)$f['is_active'] === 1;
                            $url    = $photoUrl($f);
                        ?>
                            <li class="of-row<?= $active ? '' : ' is-hidden' ?>" data-search="<?= h(mb_strtolower($f['title'] . ' ' . ($f['position'] ?? '') . ' ' . $f['description'])) ?>">
                                <span class="of-num"><?= $i + 1 ?></span>
                                <div class="of-thumb">
                                    <?php if ($url !== ''): ?>
                                        <img src="<?= h($url) ?>" alt="" loading="lazy">
                                    <?php else: ?>
                                        <i class="fa-solid fa-globe" aria-hidden="true"></i>
                                    <?php endif; ?>
                                </div>
                                <div class="of-main">
                                    <div class="of-title">
                                        <?= h($f['title']) ?>
                                        <?php if (!$active): ?><span class="of-badge">Hidden</span><?php endif; ?>
                                    </div>
                                    <?php if (($f['position'] ?? '') !== ''): ?>
                                        <div class="of-position"><i class="fa-solid fa-id-badge" aria-hidden="true"></i> <?= h($f['position']) ?></div>
                                    <?php endif; ?>
                                    <div class="of-desc"><?= h($f['description']) ?></div>
                                </div>
                                <div class="of-row-actions">
                                    <form method="POST" action="">
                                        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                        <input type="hidden" name="or_action" value="move_function">
                                        <input type="hidden" name="id" value="<?= $fid ?>">
                                        <button class="of-icon" name="dir" value="up" title="Move up" aria-label="Move <?= h($f['title']) ?> up"<?= $i === 0 || !$canEdit ? ' disabled' : '' ?>><i class="fa-solid fa-arrow-up" aria-hidden="true"></i></button>
                                        <button class="of-icon" name="dir" value="down" title="Move down" aria-label="Move <?= h($f['title']) ?> down"<?= $i === count($functions) - 1 || !$canEdit ? ' disabled' : '' ?>><i class="fa-solid fa-arrow-down" aria-hidden="true"></i></button>
                                    </form>
                                    <span class="of-sep" aria-hidden="true"></span>
                                    <form method="POST" action="">
                                        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                        <input type="hidden" name="or_action" value="toggle_function">
                                        <input type="hidden" name="id" value="<?= $fid ?>">
                                        <button class="of-icon" title="<?= $active ? 'Hide from website' : 'Show on website' ?>" aria-label="<?= $active ? 'Hide' : 'Show' ?> <?= h($f['title']) ?> <?= $active ? 'from' : 'on' ?> the website"<?= $canEdit ? '' : ' disabled' ?>>
                                            <i class="fa-solid <?= $active ? 'fa-eye' : 'fa-eye-slash' ?>" aria-hidden="true"></i>
                                        </button>
                                    </form>
                                    <button type="button" class="of-icon" data-of-edit="<?= $fid ?>" title="Edit" aria-label="Edit <?= h($f['title']) ?>"<?= $canEdit ? '' : ' disabled' ?>><i class="fa-solid fa-pen" aria-hidden="true"></i></button>
                                    <button type="button" class="of-icon is-danger" data-of-delete="<?= $fid ?>" title="Delete" aria-label="Delete <?= h($f['title']) ?>"<?= $canEdit ? '' : ' disabled' ?>><i class="fa-solid fa-trash-can" aria-hidden="true"></i></button>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                    <div class="of-empty" id="ofNoMatch" hidden><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><p>No functions match your search.</p></div>
                <?php endif; ?>
            </section>
        </div>

        <!-- ================= LIVE PREVIEW ================= -->
        <aside class="or-card or-preview-col" aria-label="Website preview">
            <div class="or-card-head">
                <div class="or-card-title"><i class="fa-solid fa-eye" aria-hidden="true"></i> Website preview</div>
                <a class="or-link" href="../public/website.php#about" target="_blank" rel="noopener noreferrer">
                    Open website <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i>
                </a>
            </div>

            <div class="or-browser">
                <div class="or-browser-bar"><span></span><span></span><span></span><em>PSU Internationalization &middot; About Us</em></div>
                <div class="or-browser-body">
                    <div class="or-eyebrow">About Us</div>
                    <article class="or-about-card">
                        <h3>Role of the Internationalization Office</h3>
                        <p class="or-preview-text" id="orPreview"></p>
                    </article>
                    <?php if ($visibleCount > 0): ?>
                        <div class="or-preview-fns">
                            <?php foreach ($functions as $f): if ((int)$f['is_active'] !== 1) continue; $url = $photoUrl($f); ?>
                                <div class="or-preview-fn">
                                    <div class="or-preview-fn-photo">
                                        <?php if ($url !== ''): ?><img src="<?= h($url) ?>" alt="" loading="lazy"><?php else: ?><i class="fa-solid fa-globe" aria-hidden="true"></i><?php endif; ?>
                                    </div>
                                    <div class="or-preview-fn-body">
                                        <h4><?= h($f['title']) ?></h4>
                                        <?php if (($f['position'] ?? '') !== ''): ?><div class="or-preview-fn-position"><?= h($f['position']) ?></div><?php endif; ?>
                                        <p><?= h($f['description']) ?></p>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <ul class="or-tips">
                <li><i class="fa-solid fa-lightbulb" aria-hidden="true"></i><span>Keep the introduction to two or three sentences. The functions carry the detail.</span></li>
                <li><i class="fa-solid fa-heading" aria-hidden="true"></i><span>Give each function a short title, like &ldquo;Student Mobility&rdquo; or &ldquo;International Partnerships&rdquo;.</span></li>
                <li><i class="fa-solid fa-image" aria-hidden="true"></i><span>Use bright, wide photos. The website crops them to the same shape.</span></li>
                <li><i class="fa-solid fa-eye-slash" aria-hidden="true"></i><span>Hide a function to take it off the website without deleting it.</span></li>
            </ul>
        </aside>
    </div>
</div>

<!-- ================= ADD / EDIT MODAL ================= -->
<dialog class="of-modal" id="ofModal" aria-labelledby="ofModalTitle">
    <form method="POST" enctype="multipart/form-data" id="ofForm" novalidate>
        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
        <input type="hidden" name="or_action" value="save_function">
        <input type="hidden" name="id" id="ofId" value="">
        <input type="hidden" name="remove_photo" id="ofRemovePhoto" value="0">

        <div class="of-modal-head">
            <h3 id="ofModalTitle"><i class="fa-solid fa-layer-group" aria-hidden="true"></i> <span>Add function</span></h3>
            <button type="button" class="of-icon" data-of-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
        </div>

        <div class="of-modal-body">
            <div>
                <span class="or-label" id="ofPhotoLabel" style="margin-bottom:8px;">Photo <small>(optional)</small></span>
                <div class="of-photo">
                    <label class="of-photo-box" id="ofPhotoBox">
                        <input type="file" name="photo" id="ofPhoto" accept="image/jpeg,image/png,image/webp" aria-labelledby="ofPhotoLabel" aria-describedby="ofPhotoNote">
                        <img id="ofPhotoImg" alt="" hidden>
                        <span class="of-photo-empty" id="ofPhotoEmpty"><i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i>Choose or drop a photo</span>
                    </label>
                    <div class="of-photo-side">
                        <div class="of-photo-buttons">
                            <button type="button" class="or-tool" id="ofPhotoPick"><i class="fa-solid fa-image" aria-hidden="true"></i> <span>Choose photo</span></button>
                            <button type="button" class="or-tool is-danger" id="ofPhotoRemove" hidden><i class="fa-solid fa-trash-can" aria-hidden="true"></i> Remove</button>
                        </div>
                        <div class="of-photo-note" id="ofPhotoNote">JPG, PNG or WebP, up to <?= h($ofMaxPhotoLabel) ?>. A landscape photo at least 800 px wide looks best.</div>
                        <div class="of-field-error" id="ofPhotoError" role="alert" hidden></div>
                    </div>
                </div>
            </div>

            <div>
                <label class="or-label" for="ofTitle" style="margin-bottom:8px;">Name or title <span class="req" aria-hidden="true">*</span></label>
                <input class="or-input" type="text" id="ofTitle" name="title" maxlength="<?= (int)$ofMaxTitle ?>" required
                       placeholder="e.g. Student and Faculty Mobility, or Dr. Maria Santos">
                <div class="of-field-meta">
                    <span class="of-field-error" id="ofTitleError" hidden>Please enter a name or title.</span>
                    <span class="or-count" id="ofTitleCount" style="margin-left:auto;"></span>
                </div>
            </div>

            <div>
                <label class="or-label" for="ofPosition" style="margin-bottom:8px;">Position / role <small>(optional)</small></label>
                <input class="or-input" type="text" id="ofPosition" name="position" maxlength="<?= (int)$ofMaxTitle ?>"
                       list="ofPositionList" placeholder="e.g. Director, Mobility Coordinator, Linkages Officer">
                <datalist id="ofPositionList">
                    <?php
                    $knownPositions = [];
                    foreach ($functions as $f) {
                        $p = trim((string)($f['position'] ?? ''));
                        if ($p !== '') $knownPositions[mb_strtolower($p)] = $p;
                    }
                    foreach ($knownPositions as $p): ?>
                        <option value="<?= h($p) ?>">
                    <?php endforeach; ?>
                </datalist>
            </div>

            <div>
                <label class="or-label" for="ofDesc" style="margin-bottom:8px;">Info <span class="req" aria-hidden="true">*</span></label>
                <textarea class="or-textarea" id="ofDesc" name="description" maxlength="<?= (int)$ofMaxDesc ?>" required style="min-height:120px;"
                          placeholder="e.g. Coordinates exchange, internship and study-abroad programs for students, faculty and staff, from application to return."></textarea>
                <div class="of-field-meta">
                    <span class="of-field-error" id="ofDescError" hidden>Please add the info.</span>
                    <span class="or-count" id="ofDescCount" style="margin-left:auto;"></span>
                </div>
            </div>

            <label class="of-switch">
                <span>Show on the website<small>Turn off to save it without publishing yet.</small></span>
                <input type="hidden" name="is_active" value="0">
                <input type="checkbox" name="is_active" id="ofActive" value="1" checked>
            </label>
        </div>

        <div class="of-modal-foot">
            <button type="button" class="or-btn or-btn-ghost or-btn-sm" data-of-close>Cancel</button>
            <button type="submit" class="or-btn or-btn-primary or-btn-sm" id="ofSubmit">
                <i class="fa-solid fa-floppy-disk" aria-hidden="true"></i> <span>Add function</span>
            </button>
        </div>
    </form>
</dialog>

<!-- ================= DELETE CONFIRM ================= -->
<dialog class="of-modal" id="ofDeleteModal" aria-labelledby="ofDeleteTitle" style="width:min(440px, calc(100vw - 32px));">
    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
        <input type="hidden" name="or_action" value="delete_function">
        <input type="hidden" name="id" id="ofDeleteId" value="">
        <div class="of-confirm-body">
            <i class="fa-solid fa-trash-can" aria-hidden="true"></i>
            <div>
                <h3 id="ofDeleteTitle">Delete this function?</h3>
                <p><b id="ofDeleteName"></b> and its photo will be removed from the website and deleted. This cannot be undone. To take it off the website for now, hide it instead.</p>
            </div>
        </div>
        <div class="of-modal-foot">
            <button type="button" class="or-btn or-btn-ghost or-btn-sm" data-of-close>Cancel</button>
            <button type="submit" class="or-btn or-btn-danger or-btn-sm"><i class="fa-solid fa-trash-can" aria-hidden="true"></i> Delete</button>
        </div>
    </form>
</dialog>

<script>
(function () {
    const $ = id => document.getElementById(id);
    const CAN_EDIT = <?= $canEdit ? 'true' : 'false' ?>;

    /* ================= INTRODUCTION ================= */
    const SAVED   = <?= json_encode($saved['text'], $jsonFlags) ?>;
    const PENDING = <?= json_encode($orPending, $jsonFlags) ?>;
    const MAX     = <?= (int)$orMaxChars ?>;

    const form = $('orForm'), text = $('orText'), preview = $('orPreview'), count = $('orCount');
    const status = $('orStatus'), save = $('orSave'), discard = $('orDiscard');
    const isLive = status.dataset.live === '1';
    let submitting = false;

    const clean   = v => v.replace(/\r\n?/g, '\n').trim();
    const len     = v => [...clean(v)].length;
    const isDirty = () => CAN_EDIT && clean(text.value) !== clean(SAVED);

    function refresh() {
        const value = clean(text.value), n = len(text.value), over = n > MAX;
        preview.textContent = value || PENDING;
        preview.classList.toggle('is-pending', !value);
        count.innerHTML = '<b>' + n.toLocaleString() + '</b> / ' + MAX.toLocaleString();
        count.classList.toggle('is-near', !over && n > MAX * 0.9);
        count.classList.toggle('is-over', over);
        const dirty = isDirty();
        discard.disabled = !dirty;
        save.disabled = submitting || !dirty || over;
        status.className = 'or-status ' + (dirty ? 'is-dirty' : (isLive ? 'is-live' : 'is-empty'));
        status.textContent = dirty ? 'Unsaved changes' : (isLive ? 'Live on website' : 'Not posted yet');
    }

    text.addEventListener('input', refresh);
    discard.addEventListener('click', () => {
        if (!confirm('Discard your changes to the introduction?')) return;
        text.value = SAVED;
        refresh();
        text.focus();
    });
    form.addEventListener('submit', e => {
        if (!isDirty() || submitting || len(text.value) > MAX) { e.preventDefault(); return; }
        if (clean(text.value) === '' && clean(SAVED) !== '' &&
            !confirm('This removes the introduction from the website, which will show "' + PENDING + '" instead. Continue?')) {
            e.preventDefault();
            return;
        }
        submitting = true;
        save.disabled = true;
        save.querySelector('span').textContent = 'Saving…';
    });

    /* ================= FUNCTIONS ================= */
    const FUNCTIONS = <?= json_encode((object)$fnForJs, $jsonFlags) ?>;
    const DRAFT     = <?= json_encode($fnDraft, $jsonFlags) ?>;
    const MAX_TITLE = <?= (int)$ofMaxTitle ?>, MAX_DESC = <?= (int)$ofMaxDesc ?>;
    const MAX_PHOTO = <?= (int)$ofMaxPhoto ?>, MAX_PHOTO_LABEL = <?= json_encode($ofMaxPhotoLabel, $jsonFlags) ?>;
    const TYPES     = ['image/jpeg', 'image/png', 'image/webp'];

    const modal = $('ofModal'), fnForm = $('ofForm');
    const fId = $('ofId'), fTitle = $('ofTitle'), fDesc = $('ofDesc'), fActive = $('ofActive');
    const fPhoto = $('ofPhoto'), fPhotoBox = $('ofPhotoBox'), fPhotoImg = $('ofPhotoImg'), fPhotoEmpty = $('ofPhotoEmpty');
    const fPick = $('ofPhotoPick'), fRemove = $('ofPhotoRemove'), fRemoveFlag = $('ofRemovePhoto');
    const fPhotoErr = $('ofPhotoError'), fPhotoNote = $('ofPhotoNote'), fSubmit = $('ofSubmit');
    const deleteModal = $('ofDeleteModal');
    const photoNoteDefault = fPhotoNote.innerHTML;

    let existingPhoto = '';   // photo already saved for the function being edited
    let photoState = 'keep';  // keep | new | remove
    let newUrl = null;
    let fnSubmitting = false;

    const sizeLabel = b => b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB';

    function photoErr(msg) { fPhotoErr.textContent = msg; fPhotoErr.hidden = !msg; }

    function renderModalPhoto() {
        const url = photoState === 'new' ? newUrl : (photoState === 'remove' ? '' : existingPhoto);
        fPhotoImg.hidden = !url;
        fPhotoEmpty.hidden = !!url;
        fPhotoBox.classList.toggle('has-photo', !!url);
        if (url) fPhotoImg.src = url; else fPhotoImg.removeAttribute('src');
        fRemove.hidden = !url;
        fPick.querySelector('span').textContent = url ? 'Replace photo' : 'Choose photo';
        fRemoveFlag.value = photoState === 'remove' ? '1' : '0';
        fPhotoNote.innerHTML = photoState === 'remove'
            ? '<em>The current photo will be removed when you save.</em>'
            : photoState === 'new' ? '<em>New photo, not saved yet.</em> ' + photoNoteDefault : photoNoteDefault;
    }

    function clearNewPhoto() {
        if (newUrl) URL.revokeObjectURL(newUrl);
        newUrl = null;
        fPhoto.value = '';
    }

    function takeFile(file) {
        photoErr('');
        if (!file) return;
        if (!TYPES.includes(file.type)) { fPhoto.value = ''; photoErr('Please choose a JPG, PNG or WebP photo.'); return; }
        if (file.size > MAX_PHOTO) { fPhoto.value = ''; photoErr('That photo is ' + sizeLabel(file.size) + '. Please use one under ' + MAX_PHOTO_LABEL + '.'); return; }
        if (newUrl) URL.revokeObjectURL(newUrl);
        newUrl = URL.createObjectURL(file);
        photoState = 'new';
        renderModalPhoto();
    }

    function counters() {
        const t = [...fTitle.value.trim()].length, d = [...clean(fDesc.value)].length;
        $('ofTitleCount').textContent = t + ' / ' + MAX_TITLE;
        $('ofDescCount').textContent = d.toLocaleString() + ' / ' + MAX_DESC.toLocaleString();
        $('ofTitleCount').classList.toggle('is-near', t > MAX_TITLE * 0.9);
        $('ofDescCount').classList.toggle('is-near', d > MAX_DESC * 0.9);
    }

    function openModal(data) {
        if (!CAN_EDIT) return;
        const editing = !!(data && data.id && FUNCTIONS[data.id]);
        const saved = editing ? FUNCTIONS[data.id] : null;

        fnForm.reset();
        clearNewPhoto();
        photoErr('');
        $('ofTitleError').hidden = $('ofDescError').hidden = true;
        fnSubmitting = false;

        fId.value = editing ? data.id : '';
        fTitle.value = data ? (data.title || '') : '';
        $('ofPosition').value = data ? (data.position || '') : '';
        fDesc.value = data ? (data.description || '') : '';
        fActive.checked = data ? data.is_active !== false : true;
        existingPhoto = saved ? saved.photo : '';
        photoState = existingPhoto && data && data.remove_photo ? 'remove' : 'keep';

        $('ofModalTitle').querySelector('span').textContent = editing ? 'Edit function' : 'Add function';
        fSubmit.querySelector('span').textContent = editing ? 'Save changes' : 'Add function';
        fSubmit.disabled = false;

        renderModalPhoto();
        counters();
        modal.showModal();
        fTitle.focus();
    }

    function closeDialog(d) { if (d.open) d.close(); }

    // Open / close
    $('ofAdd').addEventListener('click', () => openModal(null));
    document.querySelectorAll('[data-of-add]').forEach(b => b.addEventListener('click', () => openModal(null)));
    document.querySelectorAll('[data-of-edit]').forEach(b => b.addEventListener('click', () => {
        const fn = FUNCTIONS[b.dataset.ofEdit];
        if (fn) openModal(fn);
    }));
    document.querySelectorAll('[data-of-delete]').forEach(b => b.addEventListener('click', () => {
        const fn = FUNCTIONS[b.dataset.ofDelete];
        if (!fn) return;
        $('ofDeleteId').value = fn.id;
        $('ofDeleteName').textContent = '"' + fn.title + '"';
        deleteModal.showModal();
    }));
    document.querySelectorAll('[data-of-close]').forEach(b => b.addEventListener('click', () => closeDialog(b.closest('dialog'))));
    [modal, deleteModal].forEach(d => d.addEventListener('click', e => { if (e.target === d) closeDialog(d); })); // click on backdrop
    modal.addEventListener('close', clearNewPhoto);

    // Photo
    fPick.addEventListener('click', () => fPhoto.click());
    fPhoto.addEventListener('change', () => takeFile(fPhoto.files && fPhoto.files[0]));
    fRemove.addEventListener('click', () => {
        clearNewPhoto();
        photoErr('');
        photoState = existingPhoto ? 'remove' : 'keep';
        renderModalPhoto();
    });
    ['dragenter', 'dragover'].forEach(ev => fPhotoBox.addEventListener(ev, e => { e.preventDefault(); fPhotoBox.classList.add('is-over'); }));
    ['dragleave', 'dragend', 'drop'].forEach(ev => fPhotoBox.addEventListener(ev, () => fPhotoBox.classList.remove('is-over')));
    fPhotoBox.addEventListener('drop', e => {
        e.preventDefault();
        const files = e.dataTransfer && e.dataTransfer.files;
        if (!files || !files.length) return;
        try { fPhoto.files = files; } catch (err) { photoErr('Your browser cannot drop files here. Please click to choose the photo instead.'); return; }
        takeFile(files[0]);
    });

    // Fields
    fTitle.addEventListener('input', () => { $('ofTitleError').hidden = true; counters(); });
    fDesc.addEventListener('input', () => { $('ofDescError').hidden = true; counters(); });

    fnForm.addEventListener('submit', e => {
        if (fnSubmitting) { e.preventDefault(); return; }
        const noTitle = fTitle.value.trim() === '', noDesc = clean(fDesc.value) === '';
        $('ofTitleError').hidden = !noTitle;
        $('ofDescError').hidden = !noDesc;
        if (noTitle || noDesc) {
            e.preventDefault();
            (noTitle ? fTitle : fDesc).focus();
            return;
        }
        fnSubmitting = true;
        fSubmit.disabled = true;
        fSubmit.querySelector('span').textContent = photoState === 'new' ? 'Uploading…' : 'Saving…';
    });

    // Search
    const search = $('ofSearch');
    if (search) {
        search.addEventListener('input', () => {
            const q = search.value.trim().toLowerCase();
            let shown = 0;
            document.querySelectorAll('#ofList .of-row').forEach(row => {
                const hit = !q || row.dataset.search.includes(q);
                row.hidden = !hit;
                if (hit) shown++;
            });
            $('ofNoMatch').hidden = shown > 0;
        });
    }

    /* ================= SHORTCUTS & SAFETY ================= */
    // Ctrl+S / Cmd+S: saves the open form
    document.addEventListener('keydown', e => {
        if ((e.ctrlKey || e.metaKey) && !e.altKey && e.key.toLowerCase() === 's') {
            e.preventDefault();
            if (modal.open) {
                if (fnForm.requestSubmit) fnForm.requestSubmit(fSubmit); else fSubmit.click();
            } else if (!save.disabled) {
                if (form.requestSubmit) form.requestSubmit(save); else save.click();
            }
        }
    });

    window.addEventListener('beforeunload', e => {
        const modalBusy = modal.open && !fnSubmitting && (fTitle.value.trim() !== '' || photoState !== 'keep');
        if ((!submitting && isDirty()) || modalBusy) { e.preventDefault(); e.returnValue = ''; }
    });

    refresh();

    // A failed add/edit comes back with the form open and filled in
    if (DRAFT && CAN_EDIT) openModal(DRAFT);
})();
</script>