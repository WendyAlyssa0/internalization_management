<?php
/**
 * admin/admin_website_content.php (?page=website_content)
 *
 * Content of the public website that changes over time:
 *   - Activity photos  internationalization activities (from the OVP), with the activity date;
 *                      shown in the Photos section and in the moving diagonal panels behind the hero
 *   - History          timeline milestones for the History section (the narrative text is
 *                      the "Background and History" field in General Settings)
 *
 * Office holder profiles are managed on Role of the Office (admin_office_role.php).
 *
 * Tables: gallery_photos, history_milestones (database/migrations/migration_client_feedback_dec2026.sql).
 */
declare(strict_types=1);
require_once __DIR__ . '/admin_staff_guard.php'; // user portal boundary: admin portal staff only

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/admin_role_helpers.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: ../public/admin_login.php');
    exit;
}
if (!canManageSystem() && !isAdmin()) {
    http_response_code(403);
    exit('Access denied.');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];
$pdo = db();

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

$wcTab = in_array($_GET['tab'] ?? '', ['photos', 'history'], true) ? $_GET['tab'] : 'photos';

$wcReady = false;
try {
    $wcReady = (bool)$pdo->query("SHOW TABLES LIKE 'gallery_photos'")->fetchColumn()
            && (bool)$pdo->query("SHOW TABLES LIKE 'history_milestones'")->fetchColumn();
} catch (Throwable $e) {
    $wcReady = false;
}

/** Validates and stores a public image (JPG, PNG or WEBP up to 5 MB) under uploads/$folder/. Returns [path|null, error|null]. */
function wcStoreImage(array $file, string $folder, bool $required): array {
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE) return [null, $required ? 'Please choose a photo.' : null];
    if ($err !== UPLOAD_ERR_OK) return [null, 'The upload failed (the file may be larger than the server allows).'];
    $tmp = (string)($file['tmp_name'] ?? '');
    if (!is_uploaded_file($tmp) || (int)$file['size'] <= 0 || (int)$file['size'] > 5 * 1024 * 1024) return [null, 'Each photo must be up to 5 MB.'];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if (!$ext || !@getimagesize($tmp)) return [null, 'Only JPG, PNG or WEBP photos are accepted.'];
    $dir = __DIR__ . '/../uploads/' . $folder . '/';
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) return [null, 'The upload folder is not available.'];
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($tmp, $dir . $name)) return [null, 'Could not save the photo.'];
    return ['uploads/' . $folder . '/' . $name, null];
}

function wcAudit(PDO $pdo, string $description): void {
    try {
        $pdo->prepare("INSERT INTO audit_trail (user_id, action, description, created_at) VALUES (?, 'Update Website Content', ?, NOW())")
            ->execute([(int)($_SESSION['user_id'] ?? 0), mb_substr($description, 0, 1000)]);
    } catch (Throwable $e) {
        error_log('website_content audit: ' . $e->getMessage());
    }
}

function wcDeleteImage(?string $rel): void {
    if (!is_string($rel) || !preg_match('#^uploads/gallery/[a-f0-9]{32}\.(jpg|png|webp)$#', $rel)) return;
    $full = __DIR__ . '/../' . $rel;
    if (is_file($full)) @unlink($full);
}

/* ================= POST: save, then redirect (post / redirect / get) ================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $wcReady) {
    $flash = 'Saved.';
    $flashType = 'success';
    if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $flash = 'The upload is larger than the server allows (' . ini_get('post_max_size') . ' in total). Please upload fewer photos at a time.';
        $flashType = 'error';
    } elseif (!hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {
        $flash = 'Your session expired. Please try again.';
        $flashType = 'error';
    } else {
        $str = static fn(string $k, int $max): string => mb_substr(trim(is_string($_POST[$k] ?? null) ? $_POST[$k] : ''), 0, $max);
        $act = (string)($_POST['wc_action'] ?? '');
        try {
            switch ($act) {
                /* ---------- Photos ---------- */
                case 'photo_add':
                    $wcTab = 'photos';
                    $date = $str('activity_date', 10);
                    $d = DateTime::createFromFormat('!Y-m-d', $date);
                    $date = ($d && $d->format('Y-m-d') === $date) ? $date : null;
                    if ($str('caption', 255) === '') { $flash = 'Write a caption first, so visitors know what the photo is about. No photo was added.'; $flashType = 'error'; break; }
                    // Several photos of the same activity can be added at once
                    $files = $_FILES['photos'] ?? null;
                    $added = 0; $errs = [];
                    if ($files && is_array($files['name'])) {
                        foreach ($files['name'] as $i => $n) {
                            [$path, $err] = wcStoreImage([
                                'error' => $files['error'][$i], 'tmp_name' => $files['tmp_name'][$i], 'size' => $files['size'][$i],
                            ], 'gallery', false);
                            if ($err) { $errs[] = $n . ': ' . $err; continue; }
                            if (!$path) continue;
                            $pdo->prepare("INSERT INTO gallery_photos (file_path, caption, activity_date, show_in_hero, status) VALUES (?, ?, ?, ?, 'published')")
                                ->execute([$path, $str('caption', 255) ?: null, $date, isset($_POST['show_in_hero']) ? 1 : 0]);
                            $added++;
                        }
                    }
                    $flash = $added ? "$added photo" . ($added === 1 ? '' : 's') . ' added.' : 'No photo was added.';
                    if ($errs) $flash .= ' ' . implode(' ', $errs);
                    if (!$added || $errs) $flashType = 'error';
                    if ($added) wcAudit($pdo, "Added $added activity photo" . ($added === 1 ? '' : 's') . ($str('caption', 255) !== '' ? ': ' . $str('caption', 255) : ''));
                    break;
                case 'photo_update':
                    $wcTab = 'photos';
                    $date = $str('activity_date', 10);
                    $d = DateTime::createFromFormat('!Y-m-d', $date);
                    $photoId = (int)($_POST['id'] ?? 0);
                    $exists = $pdo->prepare("SELECT 1 FROM gallery_photos WHERE id = ?");
                    $exists->execute([$photoId]);
                    if (!$exists->fetchColumn()) { $flash = 'That photo no longer exists.'; $flashType = 'error'; break; }
                    $pdo->prepare("UPDATE gallery_photos SET caption = ?, activity_date = ?, show_in_hero = ?, status = ? WHERE id = ?")
                        ->execute([$str('caption', 255) ?: null, ($d && $d->format('Y-m-d') === $date) ? $date : null,
                                   isset($_POST['show_in_hero']) ? 1 : 0, ($_POST['status'] ?? '') === 'hidden' ? 'hidden' : 'published', $photoId]);
                    wcAudit($pdo, "Updated activity photo #$photoId");
                    $flash = 'Photo updated.';
                    break;
                case 'photo_delete':
                    $wcTab = 'photos';
                    $st = $pdo->prepare("SELECT file_path FROM gallery_photos WHERE id = ?");
                    $st->execute([(int)($_POST['id'] ?? 0)]);
                    if ($p = $st->fetchColumn()) {
                        $pdo->prepare("DELETE FROM gallery_photos WHERE id = ?")->execute([(int)$_POST['id']]);
                        wcDeleteImage((string)$p);
                        wcAudit($pdo, 'Deleted activity photo #' . (int)$_POST['id']);
                        $flash = 'Photo deleted.';
                    } else {
                        $flash = 'That photo was already deleted.';
                        $flashType = 'error';
                    }
                    break;

                /* ---------- History ---------- */
                case 'milestone_save':
                    $wcTab = 'history';
                    $id = (int)($_POST['id'] ?? 0);
                    $year = $str('year_label', 20); $title = $str('title', 200);
                    if ($year === '' || $title === '') { $flash = 'Year and title are required.'; $flashType = 'error'; break; }
                    $vals = [$year, $title, $str('description', 3000) ?: null, (int)($_POST['sort_order'] ?? 0)];
                    if ($id > 0) {
                        $pdo->prepare("UPDATE history_milestones SET year_label = ?, title = ?, description = ?, sort_order = ? WHERE id = ?")->execute(array_merge($vals, [$id]));
                    } else {
                        $pdo->prepare("INSERT INTO history_milestones (year_label, title, description, sort_order) VALUES (?, ?, ?, ?)")->execute($vals);
                    }
                    wcAudit($pdo, ($id > 0 ? 'Edited' : 'Added') . " history milestone: $year, $title");
                    $flash = 'Milestone saved.';
                    break;
                case 'milestone_delete':
                    $wcTab = 'history';
                    $pdo->prepare("DELETE FROM history_milestones WHERE id = ?")->execute([(int)($_POST['id'] ?? 0)]);
                    wcAudit($pdo, 'Removed history milestone #' . (int)($_POST['id'] ?? 0));
                    $flash = 'Milestone removed.';
                    break;
                default:
                    $flash = 'Unknown action.';
                    $flashType = 'error';
            }
        } catch (Throwable $e) {
            error_log('website_content: ' . $e->getMessage());
            $flash = 'Could not save. Please try again.';
            $flashType = 'error';
        }
    }
    // Shown on this page (own key, so the dashboard does not show it a second time)
    $_SESSION['wc_flash'] = ['type' => $flashType, 'message' => $flash];
    while (ob_get_level() > 0) ob_end_clean();
    header('Location: admin_dashboard.php?page=website_content&tab=' . $wcTab);
    exit;
}

$wcFlash = $_SESSION['wc_flash'] ?? null;
unset($_SESSION['wc_flash']);

/* ================= Load ================= */
$photos = $milestones = [];
if ($wcReady) {
    $photos     = $pdo->query("SELECT * FROM gallery_photos ORDER BY COALESCE(activity_date, DATE(created_at)) DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
    $milestones = $pdo->query("SELECT * FROM history_milestones ORDER BY sort_order, year_label")->fetchAll(PDO::FETCH_ASSOC);
}
/* What the website really shows (website.php): published photos whose file exists,
   newest 60 in the Photos section, first 12 of those marked Hero in the hero panels.
   The hero panels only appear when there is no lion video or lion photo. */
$WC_SITE_LIMIT = 60;
$WC_HERO_LIMIT = 12;
$wcRoot = __DIR__ . '/../';
$wcLionVideo = is_file($wcRoot . 'asset/video/psu_lion.mp4') || is_file($wcRoot . 'asset/video/psu_lion.webm');
$wcLionPhoto = !$wcLionVideo && is_file($wcRoot . 'asset/img/psu_lion_hero.jpg');
$wcPanelsOn  = !$wcLionVideo && !$wcLionPhoto;
$onSite = $inHero = $needFix = 0;
const WC_GOOD_WIDTH = 1600; // recommended photo width in pixels
const WC_MIN_WIDTH  = 1200; // below this the photo looks blurry on a computer
/* Settings can be opened by a Super Admin only */
$wcCanSettings = !function_exists('canManageSettings') || canManageSettings();
foreach ($photos as &$p) {
    $path = ltrim(str_replace('\\', '/', (string)$p['file_path']), '/');
    $p['file_ok'] = (bool)preg_match('#^uploads/gallery/[A-Za-z0-9._-]+$#', $path) && is_file($wcRoot . $path);
    $p['on_site'] = $p['status'] === 'published' && $p['file_ok'] && $onSite < $WC_SITE_LIMIT;
    if ($p['on_site']) $onSite++;
    $p['in_hero'] = $p['on_site'] && (int)$p['show_in_hero'] && $inHero < $WC_HERO_LIMIT;
    if ($p['in_hero']) $inHero++;
    // What to fix, shown on the photo's card
    $p['fix'] = [];
    if (trim((string)($p['caption'] ?? '')) === '') $p['fix'][] = 'No caption. Visitors see only the date.';
    $size = $p['file_ok'] ? @getimagesize($wcRoot . $path) : false;
    if ($size && $size[0] < WC_MIN_WIDTH) $p['fix'][] = 'Small photo (' . $size[0] . ' × ' . $size[1] . '). It looks blurry on a computer. Upload one at least ' . WC_GOOD_WIDTH . ' pixels wide.';
    if ($p['on_site'] && $p['fix']) $needFix++;
}
unset($p);

$editMilestone = null;
foreach ($milestones as $m) if ((int)$m['id'] === (int)($_GET['edit'] ?? 0) && $wcTab === 'history') $editMilestone = $m;
?>
<link rel="stylesheet" href="../asset/css/admin/admin_website_content.css?v=<?= is_file(__DIR__ . '/../asset/css/admin/admin_website_content.css') ? (int)filemtime(__DIR__ . '/../asset/css/admin/admin_website_content.css') : 1 ?>">

<div class="wc-wrap">
    <?= adminBanner('Public website', ['Photos and', 'history'], 'Activity photos and the history timeline.') ?>

    <details class="a-note">
        <summary>Where each part of the public website is edited</summary>
        <ul style="margin:8px 0 0;padding-left:18px;"><li style="margin:2px 0;"><a href="?page=office_role">Role of the Office</a>: Role text, Contact Information, Functional Organization (About Us); footer Facebook and email</li><li style="margin:2px 0;"><?php if ($wcCanSettings): ?><a href="?page=settings">General Settings</a><?php else: ?><strong>General Settings (Super Admin)</strong><?php endif; ?>: Vision, Mission, Background and History</li><li style="margin:2px 0;"><strong style="color:#0c1f4a;">Photos &amp; History (this page)</strong>: Activity photos (Photos section, hero background), History timeline</li><li style="margin:2px 0;"><a href="?page=site_content">Texts &amp; Options</a>: Hero text, About intro, section headings, program banners, How to apply, FAQ, call-to-action, footer text, Instagram and handbook links</li></ul>
        <p style="margin:6px 0 0;">Programs, partner institutions and announcements come from their own admin modules. <a href="../public/website.php" target="_blank" rel="noopener" style="color:#1d3f93;">Open the website ↗</a></p>
    </details>

    <?php if ($wcFlash): ?>
        <div class="wc-card" role="status" data-flash="<?= $wcFlash['type'] === 'success' ? 'success' : 'error' ?>" style="border-left:4px solid <?= $wcFlash['type'] === 'success' ? '#16a34a' : '#b91c1c' ?>;padding:14px 18px;">
            <strong style="color:<?= $wcFlash['type'] === 'success' ? '#15803d' : '#b91c1c' ?>;"><?= $wcFlash['type'] === 'success' ? 'Done.' : 'Please check:' ?></strong>
            <?= h($wcFlash['message']) ?>
        </div>
    <?php endif; ?>

    <?php if (!$wcReady): ?>
        <div class="wc-card"><h3>Not set up yet</h3><p class="hint">Run <code>database/migrations/migration_client_feedback_dec2026.sql</code> on the database first.</p></div>
    <?php else: ?>

    <nav class="wc-tabs" aria-label="Website content">
        <a href="?page=website_content&tab=photos" class="<?= $wcTab === 'photos' ? 'on' : '' ?>">Activity Photos <span class="wc-tab-count"><?= count($photos) ?></span></a>
        <a href="?page=website_content&tab=history" class="<?= $wcTab === 'history' ? 'on' : '' ?>">History <span class="wc-tab-count"><?= count($milestones) ?></span></a>
    </nav>

    <?php if ($wcTab === 'photos'): ?>
        <section class="wc-card">
            <h3>Add activity photos</h3>
            <p class="hint">Show what the office has done: partner visits, exchange programs, agreement signings and events.
                Photos appear in the website's Photos section, newest first (up to <?= (int)$WC_SITE_LIMIT ?>).</p>
            <form method="post" enctype="multipart/form-data" class="wc-grid wc-add">
                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                <input type="hidden" name="wc_action" value="photo_add">
                <div class="wide"><label for="wc_photos">Photos <b class="wc-req">*</b></label>
                    <input type="file" id="wc_photos" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple required
                           data-good="<?= WC_GOOD_WIDTH ?>" data-min="<?= WC_MIN_WIDTH ?>">
                    <small class="wc-tip">JPG, PNG or WEBP, up to 5 MB each and <?= h(ini_get('post_max_size')) ?>B in total. Best size: <?= WC_GOOD_WIDTH ?> pixels wide or more.</small>
                    <small class="wc-tip" id="wc_photos_note" aria-live="polite"></small>
                    <div class="wc-previews" id="wc_previews" hidden></div></div>
                <div class="wc-cap"><label for="wc_caption">What happened in the photo? <b class="wc-req">*</b></label>
                    <input type="text" id="wc_caption" name="caption" maxlength="255" required placeholder="e.g. MOA signing with Chiang Mai University"></div>
                <div><label for="wc_date">Activity date</label><input type="date" id="wc_date" name="activity_date" max="<?= date('Y-m-d') ?>"></div>
                <?php if ($wcPanelsOn): ?>
                <div style="align-self:end"><label class="wc-check"><input type="checkbox" name="show_in_hero" checked> Also show in the top banner</label></div>
                <?php else: /* the banner shows the lion, so this choice has no effect now */ ?>
                <input type="hidden" name="show_in_hero" value="1">
                <?php endif; ?>
                <div class="wide"><button class="wc-btn" type="submit"><i class="fa-solid fa-upload" aria-hidden="true"></i> Upload photos</button></div>
            </form>
        </section>

        <section class="wc-card">
            <h3>Your photos</h3>
            <?php if ($photos): ?>
            <p class="hint"><?= $onSite ?> photo<?= $onSite === 1 ? '' : 's' ?> on the website now.<?php if ($wcPanelsOn): ?> <?= $inHero ?> in the top banner.<?php endif; ?></p>
            <?php if ($needFix): ?>
            <div class="wc-fix-sum"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> <?= $needFix ?> photo<?= $needFix === 1 ? ' needs' : 's need' ?> fixing. See the yellow note<?= $needFix === 1 ? '' : 's' ?> below.</div>
            <?php endif; endif; ?>
            <?php if (!$photos): ?><div class="wc-empty"><strong>No photos yet</strong>Upload photos above. Until then the website shows a short "photos coming soon" note.</div><?php endif; ?>
            <div class="wc-photos">
                <?php foreach ($photos as $p): ?>
                    <div class="wc-photo<?= !$p['on_site'] ? ' is-hidden' : '' ?>">
                        <img src="../<?= h($p['file_path']) ?>" alt="<?= h($p['caption'] ?? 'Activity photo') ?>" loading="lazy">
                        <div class="wc-photo-badges">
                            <?php if (!$p['file_ok']): ?>
                                <span class="wc-badge is-hidden" title="The image file is missing on the server, so the website skips it. Delete it and upload it again.">File missing</span>
                            <?php elseif ($p['status'] === 'hidden'): ?>
                                <span class="wc-badge is-hidden">Hidden</span>
                            <?php elseif (!$p['on_site']): ?>
                                <span class="wc-badge is-hidden" title="The website shows only the newest <?= (int)$WC_SITE_LIMIT ?> photos.">Not shown (older than newest <?= (int)$WC_SITE_LIMIT ?>)</span>
                            <?php endif; ?>
                            <?php if ($p['in_hero'] && $wcPanelsOn): ?>
                                <span class="wc-badge is-hero">In top banner</span>
                            <?php elseif ($wcPanelsOn && (int)$p['show_in_hero'] && $p['on_site']): ?>
                                <span class="wc-badge" title="Only the newest <?= (int)$WC_HERO_LIMIT ?> are used in the top banner.">Not in banner (over <?= (int)$WC_HERO_LIMIT ?>)</span>
                            <?php endif; ?>
                        </div>
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                            <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                            <?php if ($p['fix']): ?>
                            <ul class="wc-fix"><?php foreach ($p['fix'] as $fix): ?><li><?= h($fix) ?></li><?php endforeach; ?></ul>
                            <?php endif; ?>
                            <label class="wc-lab">Caption
                                <input type="text" name="caption" maxlength="255" value="<?= h($p['caption'] ?? '') ?>" placeholder="What happened in the photo?"></label>
                            <label class="wc-lab">Activity date
                                <input type="date" name="activity_date" value="<?= h($p['activity_date'] ?? '') ?>"></label>
                            <div class="wc-row">
                                <?php if ($wcPanelsOn): ?>
                                <label><input type="checkbox" name="show_in_hero" <?= (int)$p['show_in_hero'] ? 'checked' : '' ?>> Top banner</label>
                                <?php elseif ((int)$p['show_in_hero']): ?>
                                <input type="hidden" name="show_in_hero" value="1">
                                <?php endif; ?>
                                <select name="status" aria-label="Visibility">
                                    <option value="published" <?= $p['status'] === 'published' ? 'selected' : '' ?>>Shown on website</option>
                                    <option value="hidden" <?= $p['status'] === 'hidden' ? 'selected' : '' ?>>Hidden</option>
                                </select>
                            </div>
                            <div class="wc-row">
                                <button class="wc-btn sm" type="submit" name="wc_action" value="photo_update">Save</button>
                                <button class="wc-btn danger sm" type="submit" name="wc_action" value="photo_delete" data-ask="Delete this photo?">Delete</button>
                            </div>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>

    <?php else: ?>
        <section class="wc-card" id="milestone-form">
            <h3><?= $editMilestone ? 'Edit milestone' : 'Add a history milestone' ?></h3>
            <p class="hint">Milestones appear as a timeline beside the "Background and History" text in the website's History section,
                ordered by Display order, then Year. The text itself is edited in <?php if ($wcCanSettings): ?><a href="?page=settings">General Settings › Background and History</a><?php else: ?>General Settings by a Super Admin<?php endif; ?>.
                Without milestones, the History section shows the text only.</p>
            <form method="post" class="wc-grid">
                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                <input type="hidden" name="wc_action" value="milestone_save">
                <input type="hidden" name="id" value="<?= (int)($editMilestone['id'] ?? 0) ?>">
                <div><label for="ms_year">Year *</label><input type="text" id="ms_year" name="year_label" maxlength="20" required value="<?= h($editMilestone['year_label'] ?? '') ?>" placeholder="e.g. 2015"></div>
                <div class="wide" style="grid-column:span 2"><label for="ms_title">Title *</label><input type="text" id="ms_title" name="title" maxlength="200" required value="<?= h($editMilestone['title'] ?? '') ?>"></div>
                <div><label for="ms_sort">Display order</label><input type="number" id="ms_sort" name="sort_order" value="<?= (int)($editMilestone['sort_order'] ?? 0) ?>"></div>
                <div class="wide"><label for="ms_desc">Description</label><textarea id="ms_desc" name="description" rows="3" maxlength="3000"><?= h($editMilestone['description'] ?? '') ?></textarea></div>
                <div class="wide">
                    <button class="wc-btn" type="submit">Save milestone</button>
                    <?php if ($editMilestone): ?><a class="wc-btn ghost" href="?page=website_content&tab=history">Cancel</a><?php endif; ?>
                </div>
            </form>
        </section>
        <section class="wc-card">
            <h3>Timeline</h3>
            <?php if (!$milestones): ?><div class="wc-empty"><strong>No milestones yet</strong>Add the first one with the form above.</div><?php else: ?>
            <div class="wc-table-wrap">
            <table class="wc-table">
                <thead><tr><th>Year</th><th>Milestone</th><th><span class="sr-only">Actions</span></th></tr></thead>
                <tbody>
                <?php foreach ($milestones as $m): ?>
                    <tr>
                        <td><span class="wc-year"><?= h($m['year_label']) ?></span></td>
                        <td><strong class="wc-ms-title"><?= h($m['title']) ?></strong><?php if (!empty($m['description'])): ?><small><?= h($m['description']) ?></small><?php endif; ?></td>
                        <td class="wc-actions">
                            <a class="action-btn" href="?page=website_content&tab=history&edit=<?= (int)$m['id'] ?>#milestone-form" title="Edit" aria-label="Edit <?= h($m['title']) ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i></a>
                            <form method="post" data-ask="Remove this milestone?">
                                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                                <button class="action-btn delete-btn" type="submit" name="wc_action" value="milestone_delete" title="Remove" aria-label="Remove <?= h($m['title']) ?>"><i class="fa-solid fa-trash" aria-hidden="true"></i></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
    <?php endif; ?>
</div>

<script src="../asset/js/admin/admin_website_content.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/admin_website_content.js') ?>"></script>