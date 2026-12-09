<?php
declare(strict_types=1);
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth_middleware.php';
require_once __DIR__ . '/../config/site_content.php';
require_once __DIR__ . '/../config/website_texts.php'; // website section headings & texts (webx_*)
require_once __DIR__ . '/role_helpers.php';
require_once __DIR__ . '/module_map.php';
requireLogin();

/* ==========================================================
   WEBSITE & PORTAL CONTENT: TEXTS & OPTIONS
   Text and option lists that used to be written into the pages.
   The form is built from site_content_registry() (config/site_content.php),
   grouped by module (Public Website / User Portal); every section says where
   it appears. Values are saved in the settings table. A blank field means
   "use the default text".
========================================================== */

if (!canManageSystem()) {
    http_response_code(403);
    echo '<div class="content"><p style="padding:24px;">Access denied. You do not have permission to edit website and portal content.</p></div>';
    return;
}

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

const SC_MAX = ['text' => 300, 'url' => 300, 'textarea' => 2000, 'list' => 3000, 'faq' => 8000, 'number' => 4];
$fields = site_content_fields();
$xFields = website_text_fields(); // Public Website: section headings & texts
$X_MAX = ['text' => 300, 'textarea' => 2000];

/* =========================
   SAVE
========================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $errors = [];
    $values = [];
    if (!hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {
        $errors[] = 'Your session expired. Please try again.';
    }

    foreach ($fields as $key => $f) {
        $raw = is_string($_POST[$key] ?? null) ? str_replace("\r\n", "\n", trim($_POST[$key])) : '';
        $type = $f['type'];
        if (mb_strlen($raw) > SC_MAX[$type]) {
            $errors[] = $f['label'] . ' is too long (up to ' . number_format(SC_MAX[$type]) . ' characters).';
            continue;
        }
        if ($type === 'url' && $raw !== '' && (!preg_match('#^https?://[^\s]+$#i', $raw) || !filter_var($raw, FILTER_VALIDATE_URL))) {
            $errors[] = $f['label'] . ' must be a full link starting with http:// or https:// (the website hides anything else).';
        }
        if ($type === 'number' && $raw !== '' && (!preg_match('/^\d+$/', $raw) || (int)$raw < $f['min'] || (int)$raw > $f['max'])) {
            $errors[] = $f['label'] . " must be a whole number from {$f['min']} to {$f['max']}.";
        }
        if ($type === 'list') {
            $items = array_values(array_unique(array_filter(array_map('trim', explode("\n", $raw)), static fn($i) => $i !== '')));
            foreach ($items as $item) {
                if (mb_strlen($item) > 100) $errors[] = $f['label'] . ': "' . mb_substr($item, 0, 40) . '…" is longer than 100 characters.';
            }
            $raw = implode("\n", $items);
        }
        // Text equal to the default is stored blank, so it follows future default changes.
        $values[$key] = ($raw === trim((string)$f['default'])) ? '' : $raw;
    }

    $xValues = [];
    foreach ($xFields as $key => $f) {
        $raw = is_string($_POST[$key] ?? null) ? str_replace("\r\n", "\n", trim($_POST[$key])) : '';
        if (mb_strlen($raw) > $X_MAX[$f['type']]) {
            $errors[] = $f['label'] . ' is too long (up to ' . number_format($X_MAX[$f['type']]) . ' characters).';
            continue;
        }
        $xValues[$key] = ($raw === trim((string)$f['default'])) ? '' : $raw;
    }

    if ($errors) {
        $_SESSION['sc_flash'] = ['type' => 'error', 'message' => 'Nothing was saved. Please fix the following:', 'list' => array_values(array_unique($errors))];
        $_SESSION['sc_draft'] = array_map(static fn($v) => is_string($v) ? $v : '', array_intersect_key($_POST, $fields + $xFields));
    } else {
        try {
            $pdo = db();
            $editor = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')) ?: 'Administrator';
            $before = site_content_saved();
            $pdo->beginTransaction();
            $up = $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
            $changed = [];
            foreach ($values as $key => $value) {
                if (($before[$key] ?? '') !== $value) $changed[] = $fields[$key]['label'];
                $up->execute([$key, $value]);
            }
            $xBefore = website_text_saved(true);
            $xSections = website_text_sections();
            foreach ($xValues as $key => $value) {
                if (($xBefore[$key] ?? '') !== $value) {
                    foreach ($xSections as $xs) if (isset($xs['fields'][$key])) { $changed[] = $xs['title'] . ': ' . $xFields[$key]['label']; break; }
                }
                $up->execute([$key, $value]);
            }
            $up->execute(['site_content_updated_at', date('Y-m-d H:i:s')]);
            $up->execute(['site_content_updated_by', $editor]);
            $pdo->commit();

            if ($changed) {
                try {
                    $pdo->prepare('INSERT INTO audit_trail (user_id, action, description, created_at) VALUES (?, ?, ?, NOW())')
                        ->execute([(int)($_SESSION['user_id'] ?? 0), 'Update Website & Portal Content',
                            mb_substr('Changed: ' . implode(', ', $changed), 0, 1000)]);
                } catch (Throwable $e) {
                    error_log('site_content audit: ' . $e->getMessage());
                }
            }
            $_SESSION['sc_flash'] = ['type' => 'success', 'message' => $changed
                ? 'Saved. ' . count($changed) . ' item' . (count($changed) === 1 ? '' : 's') . ' changed; the website and portal now show the new text.'
                : 'Saved. Nothing had changed.'];
        } catch (Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
            error_log('site_content save: ' . $e->getMessage());
            $_SESSION['sc_flash'] = ['type' => 'error', 'message' => 'Could not save the changes. Please try again.'];
            $_SESSION['sc_draft'] = $values + $xValues;
        }
    }

    $anchor = preg_match('/^[a-z_]+$/', (string)($_POST['sc_anchor'] ?? '')) ? '#' . $_POST['sc_anchor'] : '';
    header('Location: dashboard.php?page=site_content' . $anchor);
    exit;
}

/* =========================
   VIEW DATA
========================= */
$flash = $_SESSION['sc_flash'] ?? null;
$draft = $_SESSION['sc_draft'] ?? null;
unset($_SESSION['sc_flash'], $_SESSION['sc_draft']);

$saved = site_content_saved(true);
/** What the field shows: the draft after a failed save, else the current text (saved or default). */
$valueOf = static function (string $key) use ($draft, $saved, $fields): string {
    if (is_array($draft) && array_key_exists($key, $draft)) return (string)$draft[$key];
    $v = trim($saved[$key] ?? '');
    return $v !== '' ? $v : (string)$fields[$key]['default'];
};
$isCustom = static fn(string $key): bool => trim($saved[$key] ?? '') !== '';

$xSaved = website_text_saved(true);
$xValueOf = static function (string $key) use ($draft, $xSaved, $xFields): string {
    if (is_array($draft) && array_key_exists($key, $draft)) return (string)$draft[$key];
    $v = trim($xSaved[$key] ?? '');
    return $v !== '' ? $v : (string)$xFields[$key]['default'];
};
$xIsCustom = static fn(string $key): bool => trim($xSaved[$key] ?? '') !== '';

$meta = [];
try {
    $st = db()->query("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('site_content_updated_at', 'site_content_updated_by')");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $meta[$r['setting_key']] = (string)$r['setting_value'];
} catch (Throwable $e) {
    error_log('site_content meta: ' . $e->getMessage());
}
$updatedLine = '';
if (!empty($meta['site_content_updated_at']) && ($ts = strtotime($meta['site_content_updated_at']))) {
    $updatedLine = 'Last saved ' . date('M j, Y, g:i A', $ts) . (!empty($meta['site_content_updated_by']) ? ' by ' . $meta['site_content_updated_by'] : '');
}

$registry  = site_content_registry();
$audiences = adminAudiences();
?>

<link rel="stylesheet" href="../asset/css/site_content.css?v=<?= is_file(__DIR__ . '/../asset/css/site_content.css') ? (int)filemtime(__DIR__ . '/../asset/css/site_content.css') : 1 ?>">

<div class="content sc-page">
    <div class="pp-head">
        <h1 class="pp-head-title">Texts &amp; Options</h1>
        <p class="pp-head-sub">Words and option lists that visitors and applicants read, grouped by where they appear. Edit a field and press Save; the change shows at once. Clear a field (or use <em>Use default</em>) to go back to the original text.</p>
    </div>

    <details style="margin:0 0 18px;padding:10px 14px;background:#f7f9fc;border:1px solid #e2e8f0;border-radius:12px;font-size:.84rem;color:#475569;">
        <summary style="cursor:pointer;font-weight:600;color:#17306b;">Where each part of the public website is edited</summary>
        <ul style="margin:8px 0 0;padding-left:18px;"><li style="margin:2px 0;"><a href="?page=office_role" style="font-weight:600;color:#1d3f93;">Role of the Office</a>: Role text, Contact Information, Functional Organization (About Us); footer Facebook and email</li><li style="margin:2px 0;"><a href="?page=settings" style="font-weight:600;color:#1d3f93;">General Settings</a>: Vision, Mission, Background and History</li><li style="margin:2px 0;"><a href="?page=website_content" style="font-weight:600;color:#1d3f93;">Website Content</a>: Activity photos (Photos section, hero background), History timeline</li><li style="margin:2px 0;"><strong style="color:#0c1f4a;">Texts &amp; Options (this page)</strong>: Hero text, About intro, section headings, program banners, How to apply, FAQ, call-to-action, footer text, Instagram and handbook links</li></ul>
        <p style="margin:6px 0 0;">Programs, partner institutions and announcements come from their own admin modules. <a href="../public/website.php" target="_blank" rel="noopener" style="color:#1d3f93;">Open the website ↗</a></p>
    </details>

    <?php if ($flash): ?>
        <div class="sc-flash is-<?= ($flash['type'] ?? '') === 'success' ? 'success' : 'error' ?>" role="status">
            <i class="fa-solid <?= ($flash['type'] ?? '') === 'success' ? 'fa-circle-check' : 'fa-circle-exclamation' ?>"></i>
            <div><?= h($flash['message'] ?? '') ?>
                <?php if (!empty($flash['list'])): ?><ul><?php foreach ($flash['list'] as $err): ?><li><?= h($err) ?></li><?php endforeach; ?></ul><?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <nav class="sc-jump" aria-label="Modules">
        <?php foreach ($registry as $mid => $m): ?>
            <a href="#mod_<?= h($mid) ?>"><i class="<?= h($m['icon']) ?>"></i> <?= h($m['label']) ?></a>
        <?php endforeach; ?>
        <a href="#mod_webx"><i class="<?= h($audiences['website'][2] ?? 'fa-solid fa-globe') ?>"></i> Website: section headings &amp; texts</a>
    </nav>

    <form method="POST" action="dashboard.php?page=site_content" id="scForm" novalidate>
        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
        <input type="hidden" name="sc_anchor" id="scAnchor" value="">

        <?php foreach ($registry as $mid => $m): ?>
        <section class="sc-module" id="mod_<?= h($mid) ?>" aria-labelledby="modt_<?= h($mid) ?>">
            <div class="sc-module-head aud-<?= h($mid) ?>">
                <div class="sc-module-icon"><i class="<?= h($m['icon']) ?>"></i></div>
                <div>
                    <h2 id="modt_<?= h($mid) ?>">Module: <?= h($m['label']) ?></h2>
                    <p><?= h($m['about']) ?></p>
                </div>
            </div>
            <div class="sc-module-body">
                <?php foreach ($m['sections'] as $sid => $s): ?>
                <div class="sc-card" id="<?= h($sid) ?>">
                    <div class="sc-card-head">
                        <h3 class="sc-card-title"><?= h($s['title']) ?></h3>
                        <div class="sc-where" aria-label="Where this appears">
                            <?php foreach ($s['where'] as $place):
                                $aud = str_starts_with($place, 'Admin') ? 'admin' : (str_starts_with($place, 'Public Website') ? 'website' : 'portal'); ?>
                                <span class="aud-<?= h($aud) ?>"><i class="<?= h($audiences[$aud][2]) ?>"></i> <?= h($place) ?></span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="sc-fields">
                        <?php foreach ($s['fields'] as $key => $f):
                            $type = $f['type'];
                            $wide = in_array($type, ['textarea', 'faq'], true) || ($type === 'text' && count($s['fields']) === 1); ?>
                        <div class="sc-field <?= $wide ? 'is-wide' : '' ?>">
                            <div class="sc-label-row">
                                <label class="sc-label" for="f_<?= h($key) ?>"><?= h($f['label']) ?><?php if ($isCustom($key)): ?><span class="sc-custom">edited</span><?php endif; ?></label>
                                <?php if ((string)$f['default'] !== ''): ?>
                                    <button type="button" class="sc-reset" data-target="f_<?= h($key) ?>">Use default</button>
                                <?php endif; ?>
                            </div>
                            <?php if (in_array($type, ['textarea', 'list', 'faq'], true)): ?>
                                <textarea class="sc-textarea <?= $type === 'faq' ? 'is-tall' : '' ?>" id="f_<?= h($key) ?>" name="<?= h($key) ?>"
                                    maxlength="<?= (int)SC_MAX[$type] ?>" rows="<?= $type === 'list' ? 6 : 3 ?>"
                                    data-default="<?= h($f['default']) ?>"><?= h($valueOf($key)) ?></textarea>
                            <?php else: ?>
                                <input class="sc-input" id="f_<?= h($key) ?>" name="<?= h($key) ?>"
                                    type="<?= $type === 'number' ? 'number' : ($type === 'url' ? 'url' : 'text') ?>"
                                    <?= $type === 'number' ? 'min="' . (int)$f['min'] . '" max="' . (int)$f['max'] . '"' : 'maxlength="' . (int)SC_MAX[$type] . '"' ?>
                                    <?= $type === 'url' ? 'placeholder="https://"' : '' ?>
                                    value="<?= h($valueOf($key)) ?>" data-default="<?= h($f['default']) ?>">
                            <?php endif; ?>
                            <?php if (!empty($f['help'])): ?><span class="sc-hint"><?= h($f['help']) ?></span><?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endforeach; ?>

        <section class="sc-module" id="mod_webx" aria-labelledby="modt_webx">
            <div class="sc-module-head aud-website">
                <div class="sc-module-icon"><i class="<?= h($audiences['website'][2] ?? 'fa-solid fa-globe') ?>"></i></div>
                <div>
                    <h2 id="modt_webx">Module: Public Website: section headings &amp; texts</h2>
                    <p>Headings of the Photos, Announcements, Programs and Partner Institutions sections, the program banners and the "How to apply" steps. Each heading is shown as: small label, heading, then the highlighted word(s).</p>
                </div>
            </div>
            <div class="sc-module-body">
                <?php foreach (website_text_sections() as $sid => $s): ?>
                <div class="sc-card" id="<?= h($sid) ?>">
                    <div class="sc-card-head">
                        <h3 class="sc-card-title"><?= h($s['title']) ?></h3>
                        <div class="sc-where" aria-label="Where this appears">
                            <span class="aud-website"><i class="<?= h($audiences['website'][2] ?? 'fa-solid fa-globe') ?>"></i> <?= h($s['where']) ?></span>
                        </div>
                    </div>
                    <div class="sc-fields">
                        <?php foreach ($s['fields'] as $key => $f): ?>
                        <div class="sc-field <?= $f['type'] === 'textarea' ? 'is-wide' : '' ?>">
                            <div class="sc-label-row">
                                <label class="sc-label" for="f_<?= h($key) ?>"><?= h($f['label']) ?><?php if ($xIsCustom($key)): ?><span class="sc-custom">edited</span><?php endif; ?></label>
                                <button type="button" class="sc-reset" data-target="f_<?= h($key) ?>">Use default</button>
                            </div>
                            <?php if ($f['type'] === 'textarea'): ?>
                                <textarea class="sc-textarea" id="f_<?= h($key) ?>" name="<?= h($key) ?>" maxlength="<?= (int)$X_MAX['textarea'] ?>" rows="2"
                                    data-default="<?= h($f['default']) ?>"><?= h($xValueOf($key)) ?></textarea>
                            <?php else: ?>
                                <input class="sc-input" id="f_<?= h($key) ?>" name="<?= h($key) ?>" type="text" maxlength="<?= (int)$X_MAX['text'] ?>"
                                    value="<?= h($xValueOf($key)) ?>" data-default="<?= h($f['default']) ?>">
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </section>

        <div class="sc-savebar">
            <small><?= $updatedLine !== '' ? h($updatedLine) : 'Not edited yet: the website and portal show the default text.' ?></small>
            <button type="submit" class="sc-save"><i class="fa-solid fa-floppy-disk"></i> Save changes</button>
        </div>
    </form>
</div>

<script>
(function () {
    document.querySelectorAll('.sc-reset').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var el = document.getElementById(btn.dataset.target);
            if (el) { el.value = el.dataset.default || ''; el.focus(); }
        });
    });
    // Come back to the section that was being edited after saving
    var form = document.getElementById('scForm'), anchor = document.getElementById('scAnchor');
    var dirty = <?= is_array($draft) ? 'true' : 'false' ?>, submitting = false;
    form.addEventListener('input', function () { dirty = true; });
    document.querySelectorAll('.sc-reset').forEach(function (btn) { btn.addEventListener('click', function () { dirty = true; }); });
    form.addEventListener('submit', function () { submitting = true; });
    window.addEventListener('beforeunload', function (e) {
        if (dirty && !submitting) { e.preventDefault(); e.returnValue = ''; }
    });
    form.addEventListener('focusin', function (e) {
        var card = e.target.closest('.sc-card');
        if (card) anchor.value = card.id;
    });
})();
</script>