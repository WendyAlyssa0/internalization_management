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
   Edits the text shown in the About Us section of the public
   website (settings key: about_office_role). General Settings
   edits the same text, so both places always stay in sync.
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

$orKey      = 'about_office_role';
$orMaxChars = 5000;

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

/* =========================
   SAVE (POST)
========================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['or_action'] ?? '') === 'save') {
    $text = str_replace(["\r\n", "\r"], "\n", trim((string)($_POST[$orKey] ?? '')));

    if (!hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {
        $_SESSION['or_flash'] = ['type' => 'error', 'message' => 'Your session expired. Please try again.'];
        $_SESSION['or_draft'] = $text;
    } elseif (mb_strlen($text) > $orMaxChars) {
        $_SESSION['or_flash'] = ['type' => 'error', 'message' => 'The text is too long. Please keep it under ' . number_format($orMaxChars) . ' characters.'];
        $_SESSION['or_draft'] = $text;
    } else {
        try {
            $pdo = db();
            $editor = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')) ?: 'Administrator';
            $up = $pdo->prepare("
                INSERT INTO settings (setting_key, setting_value)
                VALUES (?, ?)
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
            ");
            $up->execute([$orKey, $text]);
            $up->execute([$orKey . '_updated_at', date('Y-m-d H:i:s')]);
            $up->execute([$orKey . '_updated_by', $editor]);

            logAudit($pdo, (int)($_SESSION['user_id'] ?? 0), 'update_office_role', $text === ''
                ? 'Cleared the Role of the Internationalization Office (public website)'
                : 'Updated the Role of the Internationalization Office (public website)');

            $_SESSION['or_flash'] = $text === ''
                ? ['type' => 'success', 'message' => 'Cleared. The website now shows "To be posted soon" for this section.']
                : ['type' => 'success', 'message' => 'Saved. The public website now shows the updated text.'];
        } catch (Throwable $e) {
            error_log('office_role save: ' . $e->getMessage());
            $_SESSION['or_flash'] = ['type' => 'error', 'message' => 'Could not save the changes. Please try again.'];
            $_SESSION['or_draft'] = $text;
        }
    }

    header('Location: dashboard.php?page=office_role');
    exit;
}

/* =========================
   LOAD
========================= */
$saved = ['text' => '', 'updated_at' => '', 'updated_by' => ''];
$loadError = '';
try {
    $pdo = db();
    $st = $pdo->prepare("SELECT setting_key, setting_value FROM settings WHERE setting_key IN (?, ?, ?)");
    $st->execute([$orKey, $orKey . '_updated_at', $orKey . '_updated_by']);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $value = (string)$row['setting_value'];
        if ($row['setting_key'] === $orKey)                    $saved['text'] = str_replace(["\r\n", "\r"], "\n", trim($value));
        elseif ($row['setting_key'] === $orKey . '_updated_at') $saved['updated_at'] = $value;
        else                                                    $saved['updated_by'] = $value;
    }
} catch (Throwable $e) {
    error_log('office_role load: ' . $e->getMessage());
    $loadError = 'The saved text could not be loaded. Please refresh the page.';
}

$flash = $_SESSION['or_flash'] ?? null;
$draft = $_SESSION['or_draft'] ?? null;
unset($_SESSION['or_flash'], $_SESSION['or_draft']);

$editorValue = is_string($draft) ? $draft : $saved['text'];
$isLive      = $saved['text'] !== '';

$updatedLine = '';
if ($saved['updated_at'] !== '' && ($ts = strtotime($saved['updated_at']))) {
    $updatedLine = 'Last saved ' . date('M j, Y, g:i A', $ts) . ($saved['updated_by'] !== '' ? ' by ' . $saved['updated_by'] : '');
}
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
    display: flex; align-items: center; gap: 10px;
    padding: 12px 16px; border-radius: 12px; margin: 0 0 18px;
    font-size: 14px; font-weight: 500; border: 1px solid;
}
.or-flash.is-success { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
.or-flash.is-error   { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }

/* ---- Layout ---- */
.or-grid { display: grid; grid-template-columns: minmax(0, 1.15fr) minmax(0, .85fr); gap: 20px; align-items: start; }
.or-card {
    background: #fff; border: 1px solid #e2e8f0; border-radius: 16px;
    box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 12px 28px -18px rgba(12, 31, 74, .25);
    padding: 20px 22px;
}
.or-card-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 16px; flex-wrap: wrap; }
.or-card-title { display: flex; align-items: center; gap: 10px; font-weight: 600; font-size: 15px; color: #0c1f4a; }
.or-card-title i {
    width: 34px; height: 34px; border-radius: 10px; display: inline-flex; align-items: center; justify-content: center;
    background: linear-gradient(135deg, #0c1f4a, #1d3f93); color: #f0b429; font-size: 14px;
}

/* ---- Status chip ---- */
.or-status { display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px; border-radius: 999px; font-size: 12px; font-weight: 600; }
.or-status::before { content: ''; width: 7px; height: 7px; border-radius: 50%; background: currentColor; }
.or-status.is-live  { background: #dcfce7; color: #15803d; }
.or-status.is-empty { background: #f1f5f9; color: #64748b; }
.or-status.is-dirty { background: #fef3c7; color: #b45309; }

/* ---- Editor ---- */
.or-label { display: block; font-size: 13px; font-weight: 600; color: #0c1f4a; margin-bottom: 8px; }
.or-textarea {
    width: 100%; min-height: 320px; resize: vertical; box-sizing: border-box;
    padding: 14px 16px; border: 1px solid #dbe3ef; border-radius: 12px; background: #f8fafd;
    font: 14.5px/1.65 'Inter', system-ui, -apple-system, 'Segoe UI', sans-serif; color: #0f172a;
    transition: border-color .15s, box-shadow .15s, background .15s;
}
.or-textarea:hover { border-color: #b8c6dc; }
.or-textarea:focus { outline: none; border-color: #1d3f93; background: #fff; box-shadow: 0 0 0 3px rgba(29, 63, 147, .14); }
.or-textarea::placeholder { color: #94a3b8; }
.or-meta-row { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; margin-top: 8px; }
.or-hint { font-size: 12.5px; color: #64748b; line-height: 1.5; }
.or-count { font-size: 12.5px; color: #64748b; white-space: nowrap; font-variant-numeric: tabular-nums; }
.or-count.is-near { color: #b45309; font-weight: 600; }

.or-actions {
    display: flex; align-items: center; gap: 10px; flex-wrap: wrap;
    margin-top: 18px; padding-top: 16px; border-top: 1px solid #eef2f7;
}
.or-updated { margin-right: auto; font-size: 12.5px; color: #64748b; display: inline-flex; align-items: center; gap: 6px; }
.or-btn {
    display: inline-flex; align-items: center; gap: 8px; padding: 10px 18px; border-radius: 10px;
    font-size: 14px; font-weight: 600; cursor: pointer; border: 1px solid transparent;
    transition: background .15s, color .15s, border-color .15s, box-shadow .15s, opacity .15s;
}
.or-btn:focus-visible { outline: 3px solid rgba(29, 63, 147, .3); outline-offset: 2px; }
.or-btn:disabled { opacity: .45; cursor: not-allowed; box-shadow: none; }
.or-btn-primary { background: linear-gradient(135deg, #0c1f4a, #1d3f93); color: #fff; box-shadow: 0 8px 18px -10px rgba(12, 31, 74, .7); }
.or-btn-primary:not(:disabled):hover { background: linear-gradient(135deg, #17306b, #1d3f93); }
.or-btn-ghost { background: #fff; color: #475569; border-color: #e2e8f0; }
.or-btn-ghost:not(:disabled):hover { background: #f8fafc; color: #0c1f4a; border-color: #cbd5e1; }

/* ---- Website preview ---- */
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
.or-browser-body { padding: 22px 20px 24px; max-height: 520px; overflow: auto; }
.or-eyebrow {
    display: inline-block; font-size: 11px; font-weight: 700; letter-spacing: .12em; text-transform: uppercase;
    color: #b98512; margin-bottom: 12px;
}
.or-about-card {
    background: #fff; border: 1px solid #e6ebf3; border-radius: 16px; padding: 20px 22px;
    border-top: 4px solid #f0b429; box-shadow: 0 10px 24px -18px rgba(12, 31, 74, .45);
}
.or-about-card h3 { margin: 0 0 10px; font: 700 17px/1.3 'Plus Jakarta Sans', 'Inter', sans-serif; color: #0c1f4a; }
.or-preview-text { margin: 0; font: 14px/1.7 'Inter', system-ui, sans-serif; color: #475569; white-space: pre-line; overflow-wrap: anywhere; }
.or-preview-text.is-pending { font-style: italic; color: #94a3b8; }

.or-tips { list-style: none; margin: 16px 0 0; padding: 0; display: grid; gap: 8px; }
.or-tips li { display: flex; gap: 10px; font-size: 12.5px; line-height: 1.5; color: #475569; }
.or-tips i { color: #b98512; margin-top: 3px; }

@media (max-width: 1100px) {
    .or-grid { grid-template-columns: 1fr; }
    .or-browser-body { max-height: none; }
}
@media (max-width: 560px) {
    .or-card { padding: 16px; }
    .or-meta-row { flex-direction: column; gap: 4px; }
    .or-actions .or-btn { flex: 1; justify-content: center; }
    .or-updated { width: 100%; }
}
</style>

<div class="content or-page">
    <header class="pp-head">
        <h2 class="pp-head-title">Role of the Internationalization Office</h2>
        <p class="pp-head-sub">Describe what the Internationalization Office does. This text appears in the About Us section of the public website.</p>
    </header>

    <?php if ($flash): ?>
        <div class="or-flash is-<?= ($flash['type'] ?? '') === 'success' ? 'success' : 'error' ?>" role="status">
            <i class="fa-solid <?= ($flash['type'] ?? '') === 'success' ? 'fa-circle-check' : 'fa-circle-exclamation' ?>"></i>
            <?= h($flash['message'] ?? '') ?>
        </div>
    <?php elseif ($loadError): ?>
        <div class="or-flash is-error" role="alert"><i class="fa-solid fa-circle-exclamation"></i> <?= h($loadError) ?></div>
    <?php endif; ?>

    <div class="or-grid">
        <!-- EDITOR -->
        <form class="or-card" method="POST" id="orForm">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
            <input type="hidden" name="or_action" value="save">

            <div class="or-card-head">
                <div class="or-card-title"><i class="fa-solid fa-pen-to-square"></i> Edit content</div>
                <span class="or-status <?= $isLive ? 'is-live' : 'is-empty' ?>" id="orStatus"
                      data-live="<?= $isLive ? '1' : '0' ?>"><?= $isLive ? 'Live on website' : 'Not posted yet' ?></span>
            </div>

            <label class="or-label" for="orText">Office role and functions</label>
            <textarea class="or-textarea" id="orText" name="<?= h($orKey) ?>" maxlength="<?= (int)$orMaxChars ?>" spellcheck="true"
                      placeholder="The Internationalization Office leads the University's international linkages and mobility programs. It:&#10;• builds and maintains partnerships with institutions abroad&#10;• coordinates student, faculty and staff exchange and internship programs&#10;• guides inbound and outbound participants through requirements and travel"><?= h($editorValue) ?></textarea>

            <div class="or-meta-row">
                <span class="or-hint">Each new line you type starts a new line on the website. Leave it blank to show &ldquo;To be posted soon&rdquo;.</span>
                <span class="or-count" id="orCount"><b>0</b> / <?= number_format($orMaxChars) ?></span>
            </div>

            <div class="or-actions">
                <span class="or-updated">
                    <i class="fa-regular fa-clock"></i>
                    <?= $updatedLine !== '' ? h($updatedLine) : 'Not saved from this page yet' ?>
                </span>
                <button type="button" class="or-btn or-btn-ghost" id="orDiscard" disabled>
                    <i class="fa-solid fa-rotate-left"></i> Discard changes
                </button>
                <button type="submit" class="or-btn or-btn-primary" id="orSave" disabled>
                    <i class="fa-solid fa-floppy-disk"></i> <span>Save changes</span>
                </button>
            </div>
        </form>

        <!-- LIVE PREVIEW -->
        <aside class="or-card" aria-label="Website preview">
            <div class="or-card-head">
                <div class="or-card-title"><i class="fa-solid fa-eye"></i> Website preview</div>
                <a class="or-link" href="../public/website.php#about" target="_blank" rel="noopener noreferrer">
                    Open website <i class="fa-solid fa-arrow-up-right-from-square"></i>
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
                </div>
            </div>

            <ul class="or-tips">
                <li><i class="fa-solid fa-lightbulb"></i><span>Open with one sentence that sums up what the office does.</span></li>
                <li><i class="fa-solid fa-list-ul"></i><span>Put each function on its own line. Starting a line with &bull; or - makes it read like a list.</span></li>
                <li><i class="fa-solid fa-mobile-screen"></i><span>Keep it short. Three to six lines read best on phones.</span></li>
            </ul>
        </aside>
    </div>
</div>

<script>
(function () {
    const SAVED   = <?= json_encode($saved['text'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const MAX     = <?= (int)$orMaxChars ?>;
    const PENDING = 'To be posted soon by the Office of International Affairs.';

    const form    = document.getElementById('orForm');
    const text    = document.getElementById('orText');
    const preview = document.getElementById('orPreview');
    const count   = document.getElementById('orCount');
    const status  = document.getElementById('orStatus');
    const save    = document.getElementById('orSave');
    const discard = document.getElementById('orDiscard');
    const isLive  = status.dataset.live === '1';
    let submitting = false;

    const clean = v => v.replace(/\r\n?/g, '\n').trim();
    const isDirty = () => clean(text.value) !== clean(SAVED);

    function refresh() {
        const value = clean(text.value);
        const n = [...text.value].length;

        preview.textContent = value || PENDING;
        preview.classList.toggle('is-pending', !value);

        count.innerHTML = '<b>' + n.toLocaleString() + '</b> / ' + MAX.toLocaleString();
        count.classList.toggle('is-near', n > MAX * 0.9);

        const dirty = isDirty();
        save.disabled = discard.disabled = !dirty;
        status.className = 'or-status ' + (dirty ? 'is-dirty' : (isLive ? 'is-live' : 'is-empty'));
        status.textContent = dirty ? 'Unsaved changes' : (isLive ? 'Live on website' : 'Not posted yet');
    }

    text.addEventListener('input', refresh);

    discard.addEventListener('click', () => {
        if (!confirm('Discard your unsaved changes?')) return;
        text.value = SAVED;
        refresh();
        text.focus();
    });

    form.addEventListener('submit', e => {
        if (!isDirty()) { e.preventDefault(); return; }
        submitting = true;
        save.disabled = true;
        save.querySelector('span').textContent = 'Saving…';
    });

    // Ctrl+S / Cmd+S saves
    document.addEventListener('keydown', e => {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
            e.preventDefault();
            if (isDirty()) form.requestSubmit ? form.requestSubmit(save) : form.submit();
        }
    });

    // Warn before leaving with unsaved changes
    window.addEventListener('beforeunload', e => {
        if (!submitting && isDirty()) { e.preventDefault(); e.returnValue = ''; }
    });

    refresh();
})();
</script>