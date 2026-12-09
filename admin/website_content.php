<?php
/**
 * admin/website_content.php (?page=website_content)
 *
 * Content of the public website that changes over time:
 *   - Activity photos  internationalization activities (from the OVP), with the activity date;
 *                      shown in the Photos section and in the moving diagonal panels behind the hero
 *   - History          timeline milestones for the History section (the narrative text is
 *                      the "Background and History" field in General Settings)
 *
 * Office holder profiles are managed on Role of the Office (office_role.php).
 *
 * Tables: gallery_photos, history_milestones (config/migration_client_feedback_dec2026.sql).
 */
declare(strict_types=1);
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/role_helpers.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: ../public/login.php');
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
    header('Location: dashboard.php?page=website_content&tab=' . $wcTab);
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
$wcLionVideo = is_file($wcRoot . 'asset/video/psu-lion.mp4') || is_file($wcRoot . 'asset/video/psu-lion.webm');
$wcLionPhoto = !$wcLionVideo && is_file($wcRoot . 'asset/img/psu-lion-hero.jpg');
$wcPanelsOn  = !$wcLionVideo && !$wcLionPhoto;
$onSite = $inHero = 0;
foreach ($photos as &$p) {
    $path = ltrim(str_replace('\\', '/', (string)$p['file_path']), '/');
    $p['file_ok'] = (bool)preg_match('#^uploads/gallery/[A-Za-z0-9._-]+$#', $path) && is_file($wcRoot . $path);
    $p['on_site'] = $p['status'] === 'published' && $p['file_ok'] && $onSite < $WC_SITE_LIMIT;
    if ($p['on_site']) $onSite++;
    $p['in_hero'] = $p['on_site'] && (int)$p['show_in_hero'] && $inHero < $WC_HERO_LIMIT;
    if ($p['in_hero']) $inHero++;
}
unset($p);

$editMilestone = null;
foreach ($milestones as $m) if ((int)$m['id'] === (int)($_GET['edit'] ?? 0) && $wcTab === 'history') $editMilestone = $m;
?>
<link rel="stylesheet" href="../asset/css/website_content.css?v=<?= is_file(__DIR__ . '/../asset/css/website_content.css') ? (int)filemtime(__DIR__ . '/../asset/css/website_content.css') : 1 ?>">

<div class="wc-wrap">
    <div class="page-header">
        <h2>Website Content</h2>
        <p>Activity photos and history shown on the public website.<?php if (canManageSystem()): ?> Office holder profiles are edited on <a href="?page=office_role">Role of the Office</a>.<?php endif; ?> <a href="../public/website.php" target="_blank" rel="noopener">Open the website ↗</a></p>
    </div>

    <details style="margin:0 0 18px;padding:10px 14px;background:#f7f9fc;border:1px solid #e2e8f0;border-radius:12px;font-size:.84rem;color:#475569;">
        <summary style="cursor:pointer;font-weight:600;color:#17306b;">Where each part of the public website is edited</summary>
        <ul style="margin:8px 0 0;padding-left:18px;"><li style="margin:2px 0;"><a href="?page=office_role" style="font-weight:600;color:#1d3f93;">Role of the Office</a>: Role text, Contact Information, Functional Organization (About Us); footer Facebook and email</li><li style="margin:2px 0;"><a href="?page=settings" style="font-weight:600;color:#1d3f93;">General Settings</a>: Vision, Mission, Background and History</li><li style="margin:2px 0;"><strong style="color:#0c1f4a;">Website Content (this page)</strong>: Activity photos (Photos section, hero background), History timeline</li><li style="margin:2px 0;"><a href="?page=site_content" style="font-weight:600;color:#1d3f93;">Texts &amp; Options</a>: Hero text, About intro, section headings, program banners, How to apply, FAQ, call-to-action, footer text, Instagram and handbook links</li></ul>
        <p style="margin:6px 0 0;">Programs, partner institutions and announcements come from their own admin modules. <a href="../public/website.php" target="_blank" rel="noopener" style="color:#1d3f93;">Open the website ↗</a></p>
    </details>

    <?php if ($wcFlash): ?>
        <div class="wc-card" role="status" style="border-left:4px solid <?= $wcFlash['type'] === 'success' ? '#16a34a' : '#b91c1c' ?>;padding:14px 18px;">
            <strong style="color:<?= $wcFlash['type'] === 'success' ? '#15803d' : '#b91c1c' ?>;"><?= $wcFlash['type'] === 'success' ? 'Done.' : 'Please check:' ?></strong>
            <?= h($wcFlash['message']) ?>
        </div>
    <?php endif; ?>

    <?php if (!$wcReady): ?>
        <div class="wc-card"><h3>Not set up yet</h3><p class="hint">Run <code>config/migration_client_feedback_dec2026.sql</code> on the database first.</p></div>
    <?php else: ?>

    <nav class="wc-tabs" aria-label="Website content">
        <a href="?page=website_content&tab=photos" class="<?= $wcTab === 'photos' ? 'on' : '' ?>">Activity Photos <span class="wc-tab-count"><?= count($photos) ?></span></a>
        <a href="?page=website_content&tab=history" class="<?= $wcTab === 'history' ? 'on' : '' ?>">History <span class="wc-tab-count"><?= count($milestones) ?></span></a>
    </nav>

    <?php if ($wcTab === 'photos'): ?>
        <section class="wc-card">
            <h3>Add activity photos</h3>
            <p class="hint">Real photos of PSU internationalization activities (from the OVP). The website's Photos section shows the newest 60 published photos with their date.
                Up to 12 photos marked <em>Hero</em> move in the diagonal panels behind the hero, when no lion video or lion photo fills it.
                Upload at most <?= h(ini_get('post_max_size')) ?> at a time.</p>
            <p class="hint" style="padding:10px 12px;border-radius:10px;background:<?= $wcPanelsOn ? '#ecfdf5' : '#fffbeb' ?>;color:<?= $wcPanelsOn ? '#047857' : '#92400e' ?>;">
                <strong>On the website now:</strong>
                <?= $onSite ?> photo<?= $onSite === 1 ? '' : 's' ?> in the Photos section.
                <?php if ($wcPanelsOn): ?>
                    <?= $inHero ?> photo<?= $inHero === 1 ? '' : 's' ?> moving in the hero background<?= $inHero ? '' : ' (tick Hero on a published photo to add one)' ?>.
                <?php else: ?>
                    The hero background currently shows the lion <?= $wcLionVideo ? 'video' : 'photo' ?>, so photos marked Hero are not shown there.
                    Remove <code><?= $wcLionVideo ? 'asset/video/psu-lion.mp4 / .webm' : 'asset/img/psu-lion-hero.jpg' ?></code> to use them.
                <?php endif; ?>
            </p>
            <form method="post" enctype="multipart/form-data" class="wc-grid">
                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                <input type="hidden" name="wc_action" value="photo_add">
                <div class="wide"><label for="wc_photos">Photos * (JPG, PNG or WEBP, up to 5 MB each)</label><input type="file" id="wc_photos" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple required>
                    <small class="hint" id="wc_photos_note" aria-live="polite"></small></div>
                <div><label for="wc_caption">Caption / activity</label><input type="text" id="wc_caption" name="caption" maxlength="255" placeholder="e.g. MOA signing with Chiang Mai University"></div>
                <div><label for="wc_date">Activity date</label><input type="date" id="wc_date" name="activity_date"></div>
                <div style="align-self:end"><label class="wc-check"><input type="checkbox" name="show_in_hero" checked> Use in the moving hero background</label></div>
                <div style="align-self:end"><button class="wc-btn" type="submit">Upload photos</button></div>
            </form>
        </section>

        <section class="wc-card">
            <h3>Photos on the website</h3>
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
                                <span class="wc-badge is-hero">In hero</span>
                            <?php elseif ((int)$p['show_in_hero'] && $p['on_site']): ?>
                                <span class="wc-badge" title="<?= $wcPanelsOn ? 'Only the newest ' . (int)$WC_HERO_LIMIT . ' Hero photos are used.' : 'The hero currently shows the lion ' . ($wcLionVideo ? 'video' : 'photo') . '.' ?>">Hero (not used)</span>
                            <?php endif; ?>
                        </div>
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                            <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                            <input type="text" name="caption" maxlength="255" value="<?= h($p['caption'] ?? '') ?>" placeholder="Caption" aria-label="Caption">
                            <input type="date" name="activity_date" value="<?= h($p['activity_date'] ?? '') ?>" aria-label="Activity date">
                            <div class="wc-row">
                                <label><input type="checkbox" name="show_in_hero" <?= (int)$p['show_in_hero'] ? 'checked' : '' ?>> Hero</label>
                                <select name="status" aria-label="Visibility">
                                    <option value="published" <?= $p['status'] === 'published' ? 'selected' : '' ?>>Published</option>
                                    <option value="hidden" <?= $p['status'] === 'hidden' ? 'selected' : '' ?>>Hidden</option>
                                </select>
                            </div>
                            <div class="wc-row">
                                <button class="wc-btn sm" type="submit" name="wc_action" value="photo_update">Save</button>
                                <button class="wc-btn danger sm" type="submit" name="wc_action" value="photo_delete" onclick="return confirm('Delete this photo?')">Delete</button>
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
                ordered by Display order, then Year. The text itself is edited in <a href="?page=settings">General Settings › Background and History</a>.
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
                            <a class="wc-btn ghost sm" href="?page=website_content&tab=history&edit=<?= (int)$m['id'] ?>#milestone-form">Edit</a>
                            <form method="post" onsubmit="return confirm('Remove this milestone?')">
                                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                                <button class="wc-btn danger sm" type="submit" name="wc_action" value="milestone_delete">Remove</button>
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

<script>
(function () {
    var input = document.getElementById('wc_photos');
    if (!input) return;
    var note = document.getElementById('wc_photos_note');
    input.addEventListener('change', function () {
        var bad = [], total = 0;
        for (var i = 0; i < input.files.length; i++) {
            var f = input.files[i];
            total += f.size;
            if (!/^image\/(jpeg|png|webp)$/.test(f.type)) bad.push(f.name + ' is not a JPG, PNG or WEBP photo');
            else if (f.size > 5 * 1024 * 1024) bad.push(f.name + ' is larger than 5 MB');
        }
        if (bad.length) {
            alert(bad.join('\n'));
            input.value = '';
            note.textContent = '';
            return;
        }
        note.textContent = input.files.length + ' photo' + (input.files.length === 1 ? '' : 's') + ' selected (' + (total / 1048576).toFixed(1) + ' MB).';
    });
})();
</script>