<?php
declare(strict_types=1);
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth_middleware.php';
require_once __DIR__ . '/../config/site_content.php';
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
        if ($type === 'url' && $raw !== '' && !preg_match('#^https?://[^\s]+$#i', $raw)) {
            $errors[] = $f['label'] . ' must start with http:// or https://';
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

    if ($errors) {
        $_SESSION['sc_flash'] = ['type' => 'error', 'message' => 'Nothing was saved. Please fix the following:', 'list' => array_values(array_unique($errors))];
        $_SESSION['sc_draft'] = array_map(static fn($v) => is_string($v) ? $v : '', array_intersect_key($_POST, $fields));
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
            $_SESSION['sc_draft'] = $values;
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

<style>
.content.sc-page { margin: 0 !important; padding: 0 !important; position: static !important; transform: none !important; min-height: 0 !important; height: auto !important; display: block !important; }
.content.sc-page::before, .content.sc-page::after { content: none !important; display: none !important; }

.sc-page .pp-head { display: flex; flex-direction: column; align-items: flex-start; gap: 12px; margin: 0 0 18px; }
.sc-page .pp-head-title { font-family: var(--font, 'Oswald', sans-serif); font-size: 26px; font-weight: 600; line-height: 1.15; color: var(--ink, #0c1f4a); margin: 0; }
.sc-page .pp-head-title::after { content: ''; display: block; width: 44px; height: 4px; border-radius: 4px; margin-top: 10px; background: linear-gradient(90deg, var(--gold, #f0b429), var(--gold-deep, #b98512)); }
.sc-page .pp-head-sub { margin: 0; max-width: 760px; font-size: 13.5px; line-height: 1.5; color: var(--text-soft, #64748b); }

.sc-flash { display: flex; gap: 10px; padding: 12px 16px; border-radius: 12px; margin: 0 0 18px; font-size: 14px; font-weight: 500; border: 1px solid; }
.sc-flash ul { margin: 6px 0 0 18px; padding: 0; font-weight: 400; }
.sc-flash.is-success { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
.sc-flash.is-error { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }

.sc-jump { display: flex; flex-wrap: wrap; gap: 8px; margin: 0 0 20px; }
.sc-jump a { display: inline-flex; align-items: center; gap: 8px; padding: 8px 14px; border-radius: 999px; background: #fff; border: 1px solid #e2e8f0; color: #0c1f4a; font-size: 13px; font-weight: 600; text-decoration: none; }
.sc-jump a:hover { border-color: #1d3f93; }

.sc-module { margin: 0 0 28px; scroll-margin-top: 90px; }
.sc-module-head { display: flex; align-items: center; gap: 14px; padding: 16px 18px; border-radius: 14px 14px 0 0; color: #fff; }
.sc-module-head.aud-website { background: linear-gradient(135deg, #0c1f4a, #1d3f93); border-bottom: 4px solid #f0b429; }
.sc-module-head.aud-portal { background: linear-gradient(135deg, #064e3b, #047857); border-bottom: 4px solid #34d399; }
.sc-module-icon { width: 42px; height: 42px; border-radius: 12px; background: rgba(255,255,255,.14); display: flex; align-items: center; justify-content: center; font-size: 18px; flex-shrink: 0; }
.sc-module-head h2 { margin: 0; font: 600 19px/1.2 var(--font, 'Oswald', sans-serif); color: #fff !important; }
.sc-module-head p { color: rgba(255,255,255,.85) !important; }
.sc-module-head p { margin: 3px 0 0; font-size: 12.5px; opacity: .85; }
.sc-module-body { display: grid; gap: 14px; padding: 16px; background: #f8fafc; border: 1px solid #e2e8f0; border-top: 0; border-radius: 0 0 14px 14px; }

.sc-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 16px 18px; scroll-margin-top: 90px; }
.sc-card-head { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: 8px 14px; margin-bottom: 12px; }
.sc-card-title { font: 600 15.5px/1.3 var(--font, 'Oswald', sans-serif); color: #0c1f4a; margin: 0; }
.sc-where { display: flex; flex-wrap: wrap; gap: 6px; }
.sc-where span { display: inline-flex; align-items: center; gap: 5px; padding: 3px 9px; border-radius: 999px; font-size: 11.5px; border: 1px solid; }
.sc-where .aud-website { background: #fffbeb; color: #92400e; border-color: #fde68a; }
.sc-where .aud-portal { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
.sc-where .aud-admin { background: #f1f5f9; color: #334155; border-color: #e2e8f0; }

.sc-fields { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px 16px; }
.sc-field { display: flex; flex-direction: column; gap: 5px; min-width: 0; }
.sc-field.is-wide { grid-column: 1 / -1; }
.sc-label-row { display: flex; align-items: baseline; justify-content: space-between; gap: 8px; }
.sc-label { font-size: 12.5px; font-weight: 600; color: #1e293b; }
.sc-custom { font-size: 10.5px; font-weight: 600; color: #1d3f93; background: #eef3fc; border-radius: 999px; padding: 1px 7px; margin-left: 6px; }
.sc-reset { border: 0; background: none; color: #64748b; font-size: 11.5px; cursor: pointer; padding: 0; white-space: nowrap; }
.sc-reset:hover { color: #1d3f93; text-decoration: underline; }
.sc-input, .sc-textarea { width: 100%; box-sizing: border-box; padding: 9px 12px; border: 1px solid #dbe3ef; border-radius: 10px; background: #fbfcfe; font: 13.5px/1.5 'Inter', system-ui, sans-serif; color: #0f172a; }
.sc-textarea { min-height: 76px; resize: vertical; }
.sc-textarea.is-tall { min-height: 260px; }
.sc-input:focus, .sc-textarea:focus { outline: none; border-color: #1d3f93; background: #fff; box-shadow: 0 0 0 3px rgba(29,63,147,.14); }
.sc-hint { font-size: 11.5px; color: #64748b; }

.sc-savebar { position: sticky; bottom: 0; z-index: 5; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; padding: 12px 16px; margin-top: 8px; background: rgba(255,255,255,.96); border: 1px solid #e2e8f0; border-radius: 12px; box-shadow: 0 -6px 18px -12px rgba(12,31,74,.35); }
.sc-savebar small { color: #64748b; font-size: 12px; }
.sc-save { display: inline-flex; align-items: center; gap: 8px; padding: 10px 22px; border: 0; border-radius: 10px; background: linear-gradient(135deg, #1d3f93, #0c1f4a); color: #fff; font-weight: 600; font-size: 14px; cursor: pointer; }
.sc-save:hover { filter: brightness(1.1); }

@media (max-width: 760px) { .sc-fields { grid-template-columns: minmax(0, 1fr); } .sc-save { width: 100%; justify-content: center; } }
</style>

<div class="content sc-page">
    <div class="pp-head">
        <h1 class="pp-head-title">Texts &amp; Options</h1>
        <p class="pp-head-sub">Words and option lists that visitors and applicants read, grouped by where they appear. Edit a field and press Save; the change shows at once. Clear a field (or use <em>Use default</em>) to go back to the original text.</p>
    </div>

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
    form.addEventListener('focusin', function (e) {
        var card = e.target.closest('.sc-card');
        if (card) anchor.value = card.id;
    });
})();
</script>
