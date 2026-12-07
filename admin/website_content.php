<?php
/**
 * admin/website_content.php (?page=website_content)
 *
 * Content of the public website that changes over time:
 *   - Activity photos  internationalization activities (from the OVP), with the activity date;
 *                      shown in the Photos section and in the moving diagonal panels behind the hero
 *   - Officials        office holders with their details and email (edit when roles change)
 *   - History          timeline milestones for the History section (the narrative text is
 *                      the "Background and History" field in General Settings)
 *
 * Tables: gallery_photos, officials, history_milestones (config/migration_client_feedback_dec2026.sql).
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

$wcTab = in_array($_GET['tab'] ?? '', ['photos', 'officials', 'history'], true) ? $_GET['tab'] : 'photos';

$wcReady = false;
try {
    $wcReady = (bool)$pdo->query("SHOW TABLES LIKE 'officials'")->fetchColumn()
            && (bool)$pdo->query("SHOW TABLES LIKE 'gallery_photos'")->fetchColumn()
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

function wcDeleteImage(?string $rel): void {
    if (!is_string($rel) || !preg_match('#^uploads/(gallery|officials)/[a-f0-9]{32}\.(jpg|png|webp)$#', $rel)) return;
    $full = __DIR__ . '/../' . $rel;
    if (is_file($full)) @unlink($full);
}

/* ================= POST: save, then redirect (post / redirect / get) ================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $wcReady) {
    $flash = 'Saved.';
    if (!hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {
        $flash = 'Your session expired. Please try again.';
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
                    break;
                case 'photo_update':
                    $wcTab = 'photos';
                    $date = $str('activity_date', 10);
                    $d = DateTime::createFromFormat('!Y-m-d', $date);
                    $pdo->prepare("UPDATE gallery_photos SET caption = ?, activity_date = ?, show_in_hero = ?, status = ? WHERE id = ?")
                        ->execute([$str('caption', 255) ?: null, ($d && $d->format('Y-m-d') === $date) ? $date : null,
                                   isset($_POST['show_in_hero']) ? 1 : 0, ($_POST['status'] ?? '') === 'hidden' ? 'hidden' : 'published', (int)($_POST['id'] ?? 0)]);
                    $flash = 'Photo updated.';
                    break;
                case 'photo_delete':
                    $wcTab = 'photos';
                    $st = $pdo->prepare("SELECT file_path FROM gallery_photos WHERE id = ?");
                    $st->execute([(int)($_POST['id'] ?? 0)]);
                    if ($p = $st->fetchColumn()) {
                        $pdo->prepare("DELETE FROM gallery_photos WHERE id = ?")->execute([(int)$_POST['id']]);
                        wcDeleteImage((string)$p);
                    }
                    $flash = 'Photo deleted.';
                    break;

                /* ---------- Officials ---------- */
                case 'official_save':
                    $wcTab = 'officials';
                    $id = (int)($_POST['id'] ?? 0);
                    $name = $str('full_name', 150); $pos = $str('position', 150); $email = $str('email', 150);
                    if ($name === '' || $pos === '') { $flash = 'Name and position are required.'; break; }
                    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { $flash = 'Enter a valid email address.'; break; }
                    [$photo, $err] = wcStoreImage($_FILES['photo'] ?? [], 'officials', false);
                    if ($err) { $flash = $err; break; }
                    $vals = [$name, $pos, $str('office', 150) ?: null, $email ?: null, $str('phone', 40) ?: null,
                             $str('bio', 2000) ?: null, (int)($_POST['sort_order'] ?? 0),
                             ($_POST['status'] ?? '') === 'inactive' ? 'inactive' : 'active'];
                    if ($id > 0) {
                        $old = $pdo->prepare("SELECT photo_path FROM officials WHERE id = ?");
                        $old->execute([$id]);
                        $oldPhoto = $old->fetchColumn();
                        $pdo->prepare("UPDATE officials SET full_name = ?, position = ?, office = ?, email = ?, phone = ?, bio = ?, sort_order = ?, status = ?"
                                    . ($photo ? ', photo_path = ?' : '') . " WHERE id = ?")
                            ->execute(array_merge($vals, $photo ? [$photo] : [], [$id]));
                        if ($photo && $oldPhoto) wcDeleteImage((string)$oldPhoto);
                        $flash = 'Official updated.';
                    } else {
                        $pdo->prepare("INSERT INTO officials (full_name, position, office, email, phone, bio, sort_order, status, photo_path) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
                            ->execute(array_merge($vals, [$photo]));
                        $flash = 'Official added.';
                    }
                    break;
                case 'official_delete':
                    $wcTab = 'officials';
                    $st = $pdo->prepare("SELECT photo_path FROM officials WHERE id = ?");
                    $st->execute([(int)($_POST['id'] ?? 0)]);
                    $p = $st->fetchColumn();
                    $pdo->prepare("DELETE FROM officials WHERE id = ?")->execute([(int)($_POST['id'] ?? 0)]);
                    if ($p) wcDeleteImage((string)$p);
                    $flash = 'Official removed.';
                    break;

                /* ---------- History ---------- */
                case 'milestone_save':
                    $wcTab = 'history';
                    $id = (int)($_POST['id'] ?? 0);
                    $year = $str('year_label', 20); $title = $str('title', 200);
                    if ($year === '' || $title === '') { $flash = 'Year and title are required.'; break; }
                    $vals = [$year, $title, $str('description', 3000) ?: null, (int)($_POST['sort_order'] ?? 0)];
                    if ($id > 0) {
                        $pdo->prepare("UPDATE history_milestones SET year_label = ?, title = ?, description = ?, sort_order = ? WHERE id = ?")->execute(array_merge($vals, [$id]));
                    } else {
                        $pdo->prepare("INSERT INTO history_milestones (year_label, title, description, sort_order) VALUES (?, ?, ?, ?)")->execute($vals);
                    }
                    $flash = 'Milestone saved.';
                    break;
                case 'milestone_delete':
                    $wcTab = 'history';
                    $pdo->prepare("DELETE FROM history_milestones WHERE id = ?")->execute([(int)($_POST['id'] ?? 0)]);
                    $flash = 'Milestone removed.';
                    break;
                default:
                    $flash = 'Unknown action.';
            }
        } catch (Throwable $e) {
            error_log('website_content: ' . $e->getMessage());
            $flash = 'Could not save. Please try again.';
        }
    }
    $_SESSION['flash'] = $flash;
    while (ob_get_level() > 0) ob_end_clean();
    header('Location: dashboard.php?page=website_content&tab=' . $wcTab);
    exit;
}

/* ================= Load ================= */
$photos = $officials = $milestones = [];
if ($wcReady) {
    $photos     = $pdo->query("SELECT * FROM gallery_photos ORDER BY COALESCE(activity_date, DATE(created_at)) DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
    $officials  = $pdo->query("SELECT * FROM officials ORDER BY sort_order, full_name")->fetchAll(PDO::FETCH_ASSOC);
    $milestones = $pdo->query("SELECT * FROM history_milestones ORDER BY sort_order, year_label")->fetchAll(PDO::FETCH_ASSOC);
}
$editOfficial = null;
foreach ($officials as $o) if ((int)$o['id'] === (int)($_GET['edit'] ?? 0) && $wcTab === 'officials') $editOfficial = $o;
$editMilestone = null;
foreach ($milestones as $m) if ((int)$m['id'] === (int)($_GET['edit'] ?? 0) && $wcTab === 'history') $editMilestone = $m;
?>
<style>
    .wc-wrap { display: flex; flex-direction: column; gap: 20px; }
    .wc-tabs { display: flex; gap: 8px; flex-wrap: wrap; }
    .wc-tabs a { padding: 9px 18px; border-radius: 999px; border: 1px solid #cbd5e1; background: #fff; color: #0f172a; text-decoration: none; font-weight: 600; font-size: .9rem; }
    .wc-tabs a.on { background: #00094f; border-color: #00094f; color: #fff; }
    .wc-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 22px; }
    .wc-card h3 { margin: 0 0 6px; color: #00094f; }
    .wc-card p.hint { margin: 0 0 16px; color: #64748b; font-size: .88rem; }
    .wc-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px 16px; }
    .wc-grid .wide { grid-column: 1 / -1; }
    .wc-grid label { display: block; font-weight: 600; font-size: .82rem; margin-bottom: 4px; color: #334155; }
    .wc-grid input[type=text], .wc-grid input[type=email], .wc-grid input[type=date], .wc-grid input[type=number], .wc-grid select, .wc-grid textarea, .wc-grid input[type=file] {
        width: 100%; padding: 9px 11px; border: 1px solid #cbd5e1; border-radius: 8px; font: inherit; font-size: .9rem; box-sizing: border-box; }
    .wc-btn { padding: 10px 20px; border: 0; border-radius: 8px; background: #00094f; color: #fff; font-weight: 700; cursor: pointer; }
    .wc-btn.ghost { background: #fff; color: #00094f; border: 1px solid #cbd5e1; text-decoration: none; display: inline-block; }
    .wc-btn.danger { background: #fee2e2; color: #b91c1c; }
    .wc-photos { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 14px; }
    .wc-photo { border: 1px solid #e2e8f0; border-radius: 12px; overflow: hidden; background: #f8fafc; }
    .wc-photo img { width: 100%; height: 150px; object-fit: cover; display: block; }
    .wc-photo form { padding: 10px; display: grid; gap: 6px; font-size: .82rem; }
    .wc-photo input[type=text], .wc-photo input[type=date], .wc-photo select { width: 100%; padding: 6px 8px; border: 1px solid #cbd5e1; border-radius: 6px; font: inherit; font-size: .82rem; box-sizing: border-box; }
    .wc-row { display: flex; gap: 6px; align-items: center; justify-content: space-between; }
    .wc-table { width: 100%; border-collapse: collapse; font-size: .88rem; }
    .wc-table th, .wc-table td { text-align: left; padding: 10px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
    .wc-table img { width: 48px; height: 48px; border-radius: 50%; object-fit: cover; }
    .wc-badge { padding: 2px 8px; border-radius: 999px; font-size: .72rem; font-weight: 700; background: #ecfdf5; color: #047857; }
    .wc-badge.off { background: #f1f5f9; color: #64748b; }
</style>

<div class="wc-wrap">
    <div class="page-header">
        <h2>Website Content</h2>
        <p>Photos, officials and history shown on the public website. <a href="../public/website.php" target="_blank" rel="noopener">Open the website ↗</a></p>
    </div>

    <?php if (!$wcReady): ?>
        <div class="wc-card"><h3>Not set up yet</h3><p class="hint">Run <code>config/migration_client_feedback_dec2026.sql</code> on the database first.</p></div>
    <?php else: ?>

    <nav class="wc-tabs" aria-label="Website content">
        <a href="?page=website_content&tab=photos" class="<?= $wcTab === 'photos' ? 'on' : '' ?>">Activity Photos (<?= count($photos) ?>)</a>
        <a href="?page=website_content&tab=officials" class="<?= $wcTab === 'officials' ? 'on' : '' ?>">Officials (<?= count($officials) ?>)</a>
        <a href="?page=website_content&tab=history" class="<?= $wcTab === 'history' ? 'on' : '' ?>">History (<?= count($milestones) ?>)</a>
    </nav>

    <?php if ($wcTab === 'photos'): ?>
        <section class="wc-card">
            <h3>Add activity photos</h3>
            <p class="hint">Real photos of PSU internationalization activities (from the OVP). They appear in the website's Photos section with their date, and in the moving diagonal panels behind the hero.</p>
            <form method="post" enctype="multipart/form-data" class="wc-grid">
                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                <input type="hidden" name="wc_action" value="photo_add">
                <div class="wide"><label for="wc_photos">Photos * (JPG, PNG or WEBP, up to 5 MB each)</label><input type="file" id="wc_photos" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple required></div>
                <div><label for="wc_caption">Caption / activity</label><input type="text" id="wc_caption" name="caption" maxlength="255" placeholder="e.g. MOA signing with Chiang Mai University"></div>
                <div><label for="wc_date">Activity date</label><input type="date" id="wc_date" name="activity_date"></div>
                <div style="align-self:end"><label><input type="checkbox" name="show_in_hero" checked> Use in the moving hero background</label></div>
                <div style="align-self:end"><button class="wc-btn" type="submit">Upload photos</button></div>
            </form>
        </section>

        <section class="wc-card">
            <h3>Photos on the website</h3>
            <?php if (!$photos): ?><p class="hint">No photos yet. The website shows a placeholder until photos are added.</p><?php endif; ?>
            <div class="wc-photos">
                <?php foreach ($photos as $p): ?>
                    <div class="wc-photo">
                        <img src="../<?= h($p['file_path']) ?>" alt="<?= h($p['caption'] ?? 'Activity photo') ?>" loading="lazy">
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
                                <button class="wc-btn" type="submit" name="wc_action" value="photo_update">Save</button>
                                <button class="wc-btn danger" type="submit" name="wc_action" value="photo_delete" onclick="return confirm('Delete this photo?')">Delete</button>
                            </div>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>

    <?php elseif ($wcTab === 'officials'): ?>
        <section class="wc-card" id="official-form">
            <h3><?= $editOfficial ? 'Edit official' : 'Add an official' ?></h3>
            <p class="hint">Office holders shown on the website. When a role changes, edit the entry or mark it inactive and add the new office holder.</p>
            <form method="post" enctype="multipart/form-data" class="wc-grid">
                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                <input type="hidden" name="wc_action" value="official_save">
                <input type="hidden" name="id" value="<?= (int)($editOfficial['id'] ?? 0) ?>">
                <div><label for="of_name">Full name *</label><input type="text" id="of_name" name="full_name" maxlength="150" required value="<?= h($editOfficial['full_name'] ?? '') ?>"></div>
                <div><label for="of_pos">Position *</label><input type="text" id="of_pos" name="position" maxlength="150" required value="<?= h($editOfficial['position'] ?? '') ?>" placeholder="e.g. Vice President for Linkages and Internationalization"></div>
                <div><label for="of_office">Office / Unit</label><input type="text" id="of_office" name="office" maxlength="150" value="<?= h($editOfficial['office'] ?? '') ?>"></div>
                <div><label for="of_email">Email address</label><input type="email" id="of_email" name="email" maxlength="150" value="<?= h($editOfficial['email'] ?? '') ?>"></div>
                <div><label for="of_phone">Phone</label><input type="text" id="of_phone" name="phone" maxlength="40" value="<?= h($editOfficial['phone'] ?? '') ?>"></div>
                <div><label for="of_sort">Display order</label><input type="number" id="of_sort" name="sort_order" value="<?= (int)($editOfficial['sort_order'] ?? 0) ?>"></div>
                <div><label for="of_status">Status</label>
                    <select id="of_status" name="status">
                        <option value="active">Active (shown)</option>
                        <option value="inactive" <?= ($editOfficial['status'] ?? '') === 'inactive' ? 'selected' : '' ?>>Inactive (hidden)</option>
                    </select></div>
                <div><label for="of_photo">Photo <?= !empty($editOfficial['photo_path']) ? '(upload to replace)' : '' ?></label><input type="file" id="of_photo" name="photo" accept="image/jpeg,image/png,image/webp"></div>
                <div class="wide"><label for="of_bio">Profile / personal details</label><textarea id="of_bio" name="bio" rows="4" maxlength="2000" placeholder="Education, background, areas of responsibility"><?= h($editOfficial['bio'] ?? '') ?></textarea></div>
                <div class="wide">
                    <button class="wc-btn" type="submit"><?= $editOfficial ? 'Save changes' : 'Add official' ?></button>
                    <?php if ($editOfficial): ?><a class="wc-btn ghost" href="?page=website_content&tab=officials">Cancel</a><?php endif; ?>
                </div>
            </form>
        </section>

        <section class="wc-card">
            <h3>Officials</h3>
            <?php if (!$officials): ?><p class="hint">No officials added yet.</p><?php else: ?>
            <table class="wc-table">
                <thead><tr><th></th><th>Name</th><th>Position / Office</th><th>Email</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($officials as $o): ?>
                    <tr>
                        <td><?php if (!empty($o['photo_path'])): ?><img src="../<?= h($o['photo_path']) ?>" alt=""><?php endif; ?></td>
                        <td><strong><?= h($o['full_name']) ?></strong></td>
                        <td><?= h($o['position']) ?><?php if (!empty($o['office'])): ?><br><small><?= h($o['office']) ?></small><?php endif; ?></td>
                        <td><?= h($o['email'] ?? '') ?></td>
                        <td><span class="wc-badge <?= $o['status'] === 'active' ? '' : 'off' ?>"><?= h(ucfirst($o['status'])) ?></span></td>
                        <td style="white-space:nowrap">
                            <a class="wc-btn ghost" href="?page=website_content&tab=officials&edit=<?= (int)$o['id'] ?>#official-form">Edit</a>
                            <form method="post" style="display:inline" onsubmit="return confirm('Remove this official?')">
                                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                <input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
                                <button class="wc-btn danger" type="submit" name="wc_action" value="official_delete">Remove</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </section>

    <?php else: ?>
        <section class="wc-card" id="milestone-form">
            <h3><?= $editMilestone ? 'Edit milestone' : 'Add a history milestone' ?></h3>
            <p class="hint">Milestones appear as a timeline in the website's History section. The narrative text comes from
                <a href="?page=settings">General Settings › Background and History</a>.</p>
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
            <?php if (!$milestones): ?><p class="hint">No milestones yet.</p><?php else: ?>
            <table class="wc-table">
                <thead><tr><th>Year</th><th>Milestone</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($milestones as $m): ?>
                    <tr>
                        <td><strong><?= h($m['year_label']) ?></strong></td>
                        <td><?= h($m['title']) ?><?php if (!empty($m['description'])): ?><br><small><?= h($m['description']) ?></small><?php endif; ?></td>
                        <td style="white-space:nowrap">
                            <a class="wc-btn ghost" href="?page=website_content&tab=history&edit=<?= (int)$m['id'] ?>#milestone-form">Edit</a>
                            <form method="post" style="display:inline" onsubmit="return confirm('Remove this milestone?')">
                                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                                <button class="wc-btn danger" type="submit" name="wc_action" value="milestone_delete">Remove</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </section>
    <?php endif; ?>
    <?php endif; ?>
</div>
