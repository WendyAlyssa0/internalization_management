<?php
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/../config/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id'])) {
    header('Location: ../public/login.php');
    exit();
}

/* CSRF TOKEN */
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

/* FETCH NOTIFICATIONS */
$notifications = [];
$loadError = '';
try {
    $pdo = db();
    $stmt = $pdo->prepare("
        SELECT id, type, title, message, is_read, created_at
        FROM notifications
        WHERE user_id = ?
        ORDER BY created_at DESC
        LIMIT 50
    ");
    $stmt->execute([$_SESSION['user_id']]);
    $notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('notifications load: ' . $e->getMessage());
    $loadError = 'Notifications could not be loaded. Please refresh the page.';
}

/* TYPE MAP: icon, label, colour class */
$typeMap = [
    'application'  => ['ti-clipboard-check', 'Application', 'is-blue'],
    'approval'     => ['ti-circle-check',    'Approval',    'is-green'],
    'document'     => ['ti-file-alert',      'Document',    'is-amber'],
    'reminder'     => ['ti-alarm',           'Reminder',    'is-purple'],
    'announcement' => ['ti-speakerphone',    'Announcement','is-gold'],
    'default'      => ['ti-bell',            'Notification','is-slate'],
];

$counts = ['all' => count($notifications), 'unread' => 0];
foreach ($notifications as $n) {
    if (!$n['is_read']) $counts['unread']++;
    $t = isset($typeMap[$n['type']]) ? $n['type'] : 'default';
    $counts[$t] = ($counts[$t] ?? 0) + 1;
}

/** "5 min ago", "Yesterday", or a date */
function nt_relative(int $ts): string {
    $d = time() - $ts;
    if ($d < 60)        return 'Just now';
    if ($d < 3600)      return floor($d / 60) . ' min ago';
    if ($d < 86400)     return floor($d / 3600) . ' hr' . (floor($d / 3600) == 1 ? '' : 's') . ' ago';
    if ($d < 172800)    return 'Yesterday';
    if ($d < 7 * 86400) return floor($d / 86400) . ' days ago';
    return date('M j, Y', $ts);
}

$filters = [
    'all'          => ['All', 'ti-inbox'],
    'unread'       => ['Unread', 'ti-point-filled'],
    'application'  => ['Applications', 'ti-clipboard-check'],
    'approval'     => ['Approvals', 'ti-circle-check'],
    'document'     => ['Documents', 'ti-file-alert'],
    'reminder'     => ['Reminders', 'ti-alarm'],
    'announcement' => ['Announcements', 'ti-speakerphone'],
];
?>

<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@latest/tabler-icons.min.css">
<style>
/* ---- Page wrapper (same reset as the other admin pages) ---- */
.content.nt-page{margin:0!important;padding:0!important;position:static!important;top:auto!important;transform:none!important;min-height:0!important;height:auto!important;display:block!important}
.content.nt-page::before,.content.nt-page::after{content:none!important;display:none!important}

/* ---- Header (matches Partners) ---- */
.nt-page .pp-head{display:flex;align-items:flex-end;justify-content:space-between;gap:16px;flex-wrap:wrap;margin:0 0 20px}
.nt-page .pp-head-title{font-family:var(--font,'Oswald',sans-serif);font-size:26px;font-weight:600;line-height:1.15;color:var(--ink,#0c1f4a);margin:0}
.nt-page .pp-head-title::after{content:'';display:block;width:44px;height:4px;border-radius:4px;margin-top:10px;background:linear-gradient(90deg,var(--gold,#f0b429),var(--gold-deep,#b98512))}
.nt-page .pp-head-sub{margin:12px 0 0;font-size:13.5px;line-height:1.5;color:var(--text-soft,#64748b)}

/* ---- Summary cards ---- */
.nt-stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px;margin-bottom:18px}
.nt-stat{display:flex;align-items:center;gap:14px;background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:14px 16px;box-shadow:0 1px 2px rgba(15,23,42,.04)}
.nt-stat i{width:42px;height:42px;border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:20px;flex-shrink:0}
.nt-stat b{display:block;font-size:22px;line-height:1.1;color:#0c1f4a;font-variant-numeric:tabular-nums}
.nt-stat span{font-size:12.5px;color:#64748b}
.nt-stat .s-all{background:#eef3fc;color:#1d3f93}
.nt-stat .s-unread{background:#fef3c7;color:#b45309}
.nt-stat .s-read{background:#dcfce7;color:#15803d}

/* ---- Card ---- */
.nt-card{background:#fff;border:1px solid #e2e8f0;border-radius:16px;box-shadow:0 1px 2px rgba(15,23,42,.04),0 12px 28px -20px rgba(12,31,74,.3);overflow:hidden}

/* toolbar */
.nt-toolbar{display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:14px 16px;border-bottom:1px solid #eef2f7}
.nt-search{position:relative;flex:1 1 240px;max-width:360px}
.nt-search i{position:absolute;left:12px;top:50%;transform:translateY(-50%);color:#94a3b8;font-size:17px;pointer-events:none}
.nt-search input{width:100%;box-sizing:border-box;padding:9px 12px 9px 36px;border:1px solid #dbe3ef;border-radius:10px;background:#f8fafd;font-size:13.5px;color:#0f172a}
.nt-search input:focus{outline:none;border-color:#1d3f93;background:#fff;box-shadow:0 0 0 3px rgba(29,63,147,.14)}
.nt-toolbar-actions{display:flex;gap:8px;margin-left:auto;flex-wrap:wrap}

/* buttons */
.nt-btn{display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border-radius:10px;font-size:13px;font-weight:600;cursor:pointer;border:1px solid #e2e8f0;background:#fff;color:#334155;transition:background .15s,color .15s,border-color .15s;white-space:nowrap}
.nt-btn i{font-size:16px}
.nt-btn:hover:not(:disabled){background:#eef3fc;color:#1d3f93;border-color:#c7d6f3}
.nt-btn.is-primary{background:linear-gradient(135deg,#0c1f4a,#1d3f93);color:#fff;border-color:transparent}
.nt-btn.is-primary:hover:not(:disabled){background:linear-gradient(135deg,#17306b,#1d3f93);color:#fff}
.nt-btn.is-danger{color:#b91c1c}
.nt-btn.is-danger:hover:not(:disabled){background:#fef2f2;color:#b91c1c;border-color:#fecaca}
.nt-btn:disabled{opacity:.45;cursor:not-allowed}
.nt-btn:focus-visible,.nt-tab:focus-visible,.nt-icon:focus-visible{outline:3px solid rgba(29,63,147,.3);outline-offset:2px}

/* filter tabs */
.nt-tabs{display:flex;gap:6px;overflow-x:auto;padding:10px 16px;border-bottom:1px solid #eef2f7;scrollbar-width:thin}
.nt-tab{display:inline-flex;align-items:center;gap:6px;padding:7px 12px;border-radius:999px;border:1px solid transparent;background:none;font-size:13px;font-weight:600;color:#64748b;cursor:pointer;white-space:nowrap;transition:background .15s,color .15s}
.nt-tab i{font-size:15px}
.nt-tab:hover{background:#f1f5f9;color:#0c1f4a}
.nt-tab.active{background:#0c1f4a;color:#fff}
.nt-tab .n{min-width:20px;padding:1px 7px;border-radius:999px;background:#eef2f7;color:#475569;font-size:11px;font-weight:700;text-align:center}
.nt-tab.active .n{background:rgba(255,255,255,.2);color:#fff}
.nt-tab[data-filter="unread"] .n{background:#fef3c7;color:#b45309}
.nt-tab.active[data-filter="unread"] .n{background:#f0b429;color:#0c1f4a}

/* bulk bar */
.nt-bulk{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:10px 16px;background:#f8fafd;border-bottom:1px solid #eef2f7;font-size:13px;color:#475569}
.nt-bulk label{display:inline-flex;align-items:center;gap:8px;cursor:pointer;font-weight:600}
.nt-bulk input{width:16px;height:16px;accent-color:#1d3f93;cursor:pointer}
.nt-bulk-actions{display:none;align-items:center;gap:8px;margin-left:auto}
.nt-bulk-actions.show{display:flex}
.nt-bulk-count{font-weight:700;color:#0c1f4a;margin-right:4px}

/* list */
.nt-list{list-style:none;margin:0;padding:0}
.nt-item{display:grid;grid-template-columns:20px 42px minmax(0,1fr) auto;gap:14px;align-items:start;padding:14px 16px;border-bottom:1px solid #f1f5f9;position:relative;transition:background .15s}
.nt-item:hover{background:#fbfcfe}
.nt-item.is-unread{background:#f7f9ff}
.nt-item.is-unread::before{content:'';position:absolute;left:0;top:0;bottom:0;width:3px;background:#1d3f93}
.nt-item.is-selected{background:#eef3fc}
.nt-item input[type=checkbox]{width:16px;height:16px;margin-top:12px;accent-color:#1d3f93;cursor:pointer}
.nt-type{width:42px;height:42px;border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:20px}
.nt-type.is-blue{background:#eef3fc;color:#1d3f93}
.nt-type.is-green{background:#dcfce7;color:#15803d}
.nt-type.is-amber{background:#fef3c7;color:#b45309}
.nt-type.is-purple{background:#f3e8ff;color:#7e22ce}
.nt-type.is-gold{background:#fdf6e3;color:#b98512}
.nt-type.is-slate{background:#f1f5f9;color:#475569}
.nt-body{min-width:0}
.nt-top{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.nt-title{font-size:14px;font-weight:600;color:#0c1f4a}
.nt-item.is-unread .nt-title{font-weight:700}
.nt-dot{width:8px;height:8px;border-radius:50%;background:#1d3f93;display:none}
.nt-item.is-unread .nt-dot{display:inline-block}
.nt-label{font-size:11px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:#94a3b8}
.nt-msg{margin:4px 0 0;font-size:13.5px;line-height:1.55;color:#475569;overflow-wrap:anywhere;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.nt-item.is-open .nt-msg{display:block;-webkit-line-clamp:unset}
.nt-more{background:none;border:none;padding:0;margin-top:4px;font-size:12.5px;font-weight:600;color:#1d3f93;cursor:pointer}
.nt-more:hover{text-decoration:underline}
.nt-side{display:flex;flex-direction:column;align-items:flex-end;gap:8px}
.nt-time{font-size:12px;color:#64748b;white-space:nowrap}
.nt-actions{display:flex;gap:6px}
.nt-icon{width:32px;height:32px;border-radius:8px;border:1px solid #e2e8f0;background:#fff;color:#64748b;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;font-size:16px;transition:background .15s,color .15s,border-color .15s}
.nt-icon.read:hover{background:#dcfce7;color:#15803d;border-color:#bbf7d0}
.nt-icon.del:hover{background:#fef2f2;color:#b91c1c;border-color:#fecaca}
.nt-item:not(.is-unread) .nt-icon.read{display:none}

/* empty + footer */
.nt-empty{padding:56px 20px;text-align:center;color:#64748b}
.nt-empty i{display:inline-flex;width:72px;height:72px;border-radius:50%;align-items:center;justify-content:center;background:#eef3fc;color:#1d3f93;font-size:34px;margin-bottom:12px;box-shadow:0 0 0 6px #fdf3d6}
.nt-empty h3{margin:0 0 6px;font-size:16px;color:#0c1f4a}
.nt-empty p{margin:0;font-size:13.5px}
.nt-empty[hidden]{display:none}
.nt-foot{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px 16px;font-size:12.5px;color:#64748b;background:#fbfcfe}
.nt-error{display:flex;gap:10px;align-items:center;padding:12px 16px;margin-bottom:16px;border-radius:12px;background:#fef2f2;color:#b91c1c;border:1px solid #fecaca;font-size:14px}

/* toast */
.nt-toast{position:fixed;right:24px;bottom:24px;z-index:9999;display:flex;align-items:center;gap:10px;padding:12px 18px;border-radius:12px;color:#fff;font-size:14px;font-weight:500;box-shadow:0 14px 30px -12px rgba(12,31,74,.5);opacity:0;transform:translateY(10px);transition:opacity .2s,transform .2s}
.nt-toast.show{opacity:1;transform:none}
.nt-toast.success{background:#0c1f4a}
.nt-toast.success i{color:#4ade80}
.nt-toast.error{background:#b91c1c}

@media (max-width:760px){
  .nt-stats{grid-template-columns:1fr 1fr 1fr;gap:8px}
  .nt-stat{flex-direction:column;align-items:flex-start;gap:8px;padding:12px}
  .nt-toolbar-actions{margin-left:0;width:100%}
  .nt-toolbar-actions .nt-btn{flex:1;justify-content:center}
  .nt-item{grid-template-columns:20px 36px minmax(0,1fr);gap:10px}
  .nt-type{width:36px;height:36px;font-size:17px}
  .nt-side{grid-column:3;flex-direction:row;align-items:center;justify-content:space-between}
}
</style>

<div class="content nt-page apps-page">
    <header class="pp-head">
        <h2 class="pp-head-title">Notifications</h2>
        <p class="pp-head-sub">System-wide alerts and updates about applications, approvals, documents and announcements.</p>
    </header>

    <?php if ($loadError): ?>
        <div class="nt-error" role="alert"><i class="ti ti-alert-circle"></i> <?= h($loadError) ?></div>
    <?php endif; ?>

    <div class="review-hint" role="note" aria-label="Notification summary">
        <span class="rh-step"><i class="fa-solid fa-inbox" aria-hidden="true"></i> <b id="statAll"><?= (int)$counts['all'] ?></b> Total</span><i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-bell" aria-hidden="true"></i> <b id="statUnread"><?= (int)$counts['unread'] ?></b> Unread</span><i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-check-double" aria-hidden="true"></i> <b id="statRead"><?= (int)($counts['all'] - $counts['unread']) ?></b> Read</span>
    </div>

    <div class="apps-toolbar">
        <div class="search-wrap">
            <i class="fa fa-search"></i>
            <input type="search" id="ntSearch" placeholder="Search notifications" aria-label="Search notifications">
        </div>
        <div class="apps-tabs" role="tablist" aria-label="Filter notifications">
            <?php foreach ($filters as $key => [$label, $icon]):
                $n = $key === 'all' ? $counts['all'] : ($counts[$key] ?? 0); ?>
                <button type="button" class="nt-tab<?= $key === 'all' ? ' active' : '' ?>" data-filter="<?= h($key) ?>" role="tab" aria-selected="<?= $key === 'all' ? 'true' : 'false' ?>">
                    <?= h($label) ?> <span class="n tab-count" data-count="<?= h($key) ?>"><?= (int)$n ?></span>
                </button>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="apps-filter">
        <span style="flex:1;color:#64748b;font-size:.85rem">Open a notification to go to the page it is about.</span>
        <button type="button" class="apps-btn is-light" id="ntSort" title="Change the order"><i class="ti ti-sort-descending"></i> <span>Newest first</span></button>
        <button type="button" class="apps-btn" id="ntMarkAll" <?= $counts['unread'] ? '' : 'disabled' ?>><i class="fa fa-check-double"></i> Mark all as read</button>
        <button type="button" class="apps-btn is-light" id="ntClearAll" style="color:#b91c1c" <?= $counts['all'] ? '' : 'disabled' ?>><i class="fa fa-trash"></i> Clear all</button>
    </div>

    <div class="nt-card">
        <div class="nt-bulk">
            <label><input type="checkbox" id="ntSelectAll"> Select all shown</label>
            <div class="nt-bulk-actions" id="ntBulk">
                <span class="nt-bulk-count" id="ntBulkCount"></span>
                <button type="button" class="nt-btn" id="ntBulkRead"><i class="ti ti-check"></i> Mark as read</button>
                <button type="button" class="nt-btn is-danger" id="ntBulkDelete"><i class="ti ti-trash"></i> Delete</button>
            </div>
        </div>

        <ul class="nt-list" id="ntList">
            <?php foreach ($notifications as $n):
                $key   = isset($typeMap[$n['type']]) ? $n['type'] : 'default';
                [$icon, $label, $tone] = $typeMap[$key];
                $ts    = strtotime((string)$n['created_at']) ?: time();
                $unread = !$n['is_read'];
                $long  = mb_strlen((string)$n['message']) > 160;
            ?>
            <li class="nt-item<?= $unread ? ' is-unread' : '' ?>"
                data-id="<?= (int)$n['id'] ?>" data-type="<?= h($key) ?>"
                data-read="<?= $unread ? 'unread' : 'read' ?>" data-date="<?= (int)$ts ?>"
                data-search="<?= h(mb_strtolower($n['title'] . ' ' . $n['message'] . ' ' . $label)) ?>">
                <input type="checkbox" class="nt-check" aria-label="Select: <?= h($n['title']) ?>">
                <span class="nt-type <?= h($tone) ?>" title="<?= h($label) ?>"><i class="ti <?= h($icon) ?>"></i></span>
                <div class="nt-body">
                    <div class="nt-top">
                        <span class="nt-dot" aria-hidden="true"></span>
                        <span class="nt-title"><?= h($n['title']) ?></span>
                        <span class="nt-label"><?= h($label) ?></span>
                    </div>
                    <p class="nt-msg"><?= nl2br(h($n['message'])) ?></p>
                    <?php if ($long): ?><button type="button" class="nt-more">Show more</button><?php endif; ?>
                </div>
                <div class="nt-side">
                    <time class="nt-time" datetime="<?= h(date('c', $ts)) ?>" title="<?= h(date('M d, Y g:i A', $ts)) ?>"><?= h(nt_relative($ts)) ?></time>
                    <div class="nt-actions">
                        <button type="button" class="nt-icon read" data-act="read" title="Mark as read" aria-label="Mark as read"><i class="ti ti-check"></i></button>
                        <button type="button" class="nt-icon del" data-act="delete" title="Delete" aria-label="Delete"><i class="ti ti-trash"></i></button>
                    </div>
                </div>
            </li>
            <?php endforeach; ?>
        </ul>

        <div class="nt-empty" id="ntEmpty" <?= $notifications ? 'hidden' : '' ?>>
            <i class="ti ti-bell-off"></i>
            <h3 id="ntEmptyTitle">No notifications yet</h3>
            <p id="ntEmptyText">You're all caught up. New alerts will appear here.</p>
        </div>

        <div class="nt-foot">
            <span id="ntFootCount"></span>
            <span>Showing the 50 most recent notifications</span>
        </div>
    </div>
</div>

<script>
(function () {
    const CSRF = <?= json_encode($csrfToken) ?>;
    const $ = id => document.getElementById(id);
    const list = $('ntList');
    let filter = 'all', query = '', sortDir = 'desc';

    const rows      = () => [...list.querySelectorAll('.nt-item')];
    const visible   = () => rows().filter(r => !r.hidden);
    const selected  = () => rows().filter(r => !r.hidden && r.querySelector('.nt-check').checked);

    async function post(url, payload, asForm) {
        let opts;
        if (asForm) {
            const fd = new FormData();
            Object.entries(payload).forEach(([k, v]) => fd.append(k, v));
            opts = { method: 'POST', body: fd };
        } else {
            opts = { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) };
        }
        const res = await fetch(url, opts);
        const text = await res.text();
        try { return JSON.parse(text); } catch { throw new Error('Server did not return JSON'); }
    }

    function toast(type, message) {
        document.querySelectorAll('.nt-toast').forEach(t => t.remove());
        const t = document.createElement('div');
        t.className = 'nt-toast ' + type;
        t.setAttribute('role', 'status');
        t.innerHTML = `<i class="ti ti-${type === 'success' ? 'circle-check' : 'alert-circle'}"></i><span></span>`;
        t.querySelector('span').textContent = message;
        document.body.appendChild(t);
        requestAnimationFrame(() => t.classList.add('show'));
        setTimeout(() => { t.classList.remove('show'); setTimeout(() => t.remove(), 250); }, 3000);
    }

    /* ---------- show / hide by tab + search ---------- */
    function apply() {
        rows().forEach(r => {
            const byTab = filter === 'all' || (filter === 'unread' ? r.dataset.read === 'unread' : r.dataset.type === filter);
            const bySearch = !query || r.dataset.search.includes(query);
            r.hidden = !(byTab && bySearch);
            if (r.hidden) r.querySelector('.nt-check').checked = false;
        });
        refresh();
        checkMore();
    }

    /* ---------- counts, badges, empty state, bulk bar ---------- */
    function refresh() {
        const all = rows(), unread = all.filter(r => r.dataset.read === 'unread').length;
        $('statAll').textContent = all.length;
        $('statUnread').textContent = unread;
        $('statRead').textContent = all.length - unread;
        document.querySelectorAll('[data-count]').forEach(el => {
            const k = el.dataset.count;
            el.textContent = k === 'all' ? all.length : k === 'unread' ? unread : all.filter(r => r.dataset.type === k).length;
        });
        $('ntMarkAll').disabled = unread === 0;
        $('ntClearAll').disabled = all.length === 0;

        const shown = visible().length;
        $('ntFootCount').textContent = shown === all.length
            ? `${all.length} notification${all.length === 1 ? '' : 's'}`
            : `${shown} of ${all.length} notifications shown`;

        const empty = $('ntEmpty');
        empty.hidden = shown > 0;
        if (!all.length) { $('ntEmptyTitle').textContent = 'No notifications yet'; $('ntEmptyText').textContent = "You're all caught up. New alerts will appear here."; }
        else if (filter === 'unread' && !query) { $('ntEmptyTitle').textContent = 'No unread notifications'; $('ntEmptyText').textContent = "You're all caught up."; }
        else { $('ntEmptyTitle').textContent = 'Nothing matches'; $('ntEmptyText').textContent = 'Try another filter or search word.'; }

        const sel = selected().length;
        $('ntBulk').classList.toggle('show', sel > 0);
        $('ntBulkCount').textContent = sel + ' selected';
        const vis = visible();
        $('ntSelectAll').checked = vis.length > 0 && sel === vis.length;
        $('ntSelectAll').indeterminate = sel > 0 && sel < vis.length;
        rows().forEach(r => r.classList.toggle('is-selected', r.querySelector('.nt-check').checked));
    }

    function setRead(row) {
        row.classList.remove('is-unread');
        row.dataset.read = 'read';
    }
    function removeRows(list) { list.forEach(r => r.remove()); }

    /* ---------- tabs, search, sort ---------- */
    document.querySelectorAll('.nt-tab').forEach(tab => tab.addEventListener('click', () => {
        document.querySelectorAll('.nt-tab').forEach(t => { t.classList.remove('active'); t.setAttribute('aria-selected', 'false'); });
        tab.classList.add('active'); tab.setAttribute('aria-selected', 'true');
        filter = tab.dataset.filter;
        apply();
    }));
    let timer;
    $('ntSearch').addEventListener('input', e => {
        clearTimeout(timer);
        timer = setTimeout(() => { query = e.target.value.trim().toLowerCase(); apply(); }, 120);
    });
    $('ntSort').addEventListener('click', () => {
        sortDir = sortDir === 'desc' ? 'asc' : 'desc';
        rows().sort((a, b) => (a.dataset.date - b.dataset.date) * (sortDir === 'asc' ? 1 : -1)).forEach(r => list.appendChild(r));
        $('ntSort').querySelector('i').className = 'ti ti-sort-' + (sortDir === 'asc' ? 'ascending' : 'descending');
        $('ntSort').querySelector('span').textContent = sortDir === 'asc' ? 'Oldest first' : 'Newest first';
    });

    /* ---------- selection ---------- */
    list.addEventListener('change', e => { if (e.target.classList.contains('nt-check')) refresh(); });
    $('ntSelectAll').addEventListener('change', e => {
        visible().forEach(r => r.querySelector('.nt-check').checked = e.target.checked);
        refresh();
    });

    /* ---------- single actions ---------- */
    list.addEventListener('click', async e => {
        const more = e.target.closest('.nt-more');
        if (more) {
            const row = more.closest('.nt-item');
            const open = row.classList.toggle('is-open');
            more.textContent = open ? 'Show less' : 'Show more';
            return;
        }
        const btn = e.target.closest('[data-act]');
        if (!btn) return;
        const row = btn.closest('.nt-item');
        btn.disabled = true;
        try {
            if (btn.dataset.act === 'read') {
                const res = await post('markread.php', { id: row.dataset.id, csrf_token: CSRF });
                if (res.success) { setRead(row); apply(); }
                else toast('error', res.message || 'Could not mark the notification as read.');
            } else {
                if (!confirm('Delete this notification?')) return;
                const res = await post('delete_notification.php', { id: row.dataset.id, csrf_token: CSRF });
                if (res.success) { row.remove(); refresh(); toast('success', 'Notification deleted.'); }
                else toast('error', res.message || 'Could not delete the notification.');
            }
        } catch { toast('error', 'Could not reach the server. Please try again.'); }
        finally { if (btn.isConnected) btn.disabled = false; }
    });

    /* ---------- bulk actions ---------- */
    async function bulk(action, targets, okText) {
        const ids = targets.map(r => r.dataset.id);
        if (!ids.length) return;
        try {
            const res = await post('bulk_action.php', { ids, action, csrf_token: CSRF });
            if (!res || !res.success) return toast('error', (res && res.message) || 'The action failed.');
            if (action === 'delete') removeRows(targets); else targets.forEach(setRead);
            targets.forEach(r => { const c = r.querySelector('.nt-check'); if (c) c.checked = false; });
            apply();
            toast('success', okText(ids.length));
        } catch { toast('error', 'Could not reach the server. Please try again.'); }
    }
    $('ntBulkRead').addEventListener('click', () =>
        bulk('read', selected(), n => `${n} notification${n === 1 ? '' : 's'} marked as read.`));
    $('ntBulkDelete').addEventListener('click', () => {
        const sel = selected();
        if (!sel.length || !confirm(`Delete ${sel.length} selected notification${sel.length === 1 ? '' : 's'}?`)) return;
        bulk('delete', sel, n => `${n} notification${n === 1 ? '' : 's'} deleted.`);
    });
    $('ntClearAll').addEventListener('click', () => {
        if (!rows().length || !confirm('Delete all notifications? This cannot be undone.')) return;
        bulk('delete', rows(), () => 'All notifications cleared.');
    });
    $('ntMarkAll').addEventListener('click', async () => {
        const btn = $('ntMarkAll');
        btn.disabled = true;
        try {
            const res = await post('markallread.php', { csrf_token: CSRF }, true);
            if (res.success) { rows().forEach(setRead); apply(); toast('success', 'All notifications marked as read.'); }
            else { toast('error', res.message || 'Could not mark all notifications as read.'); refresh(); }
        } catch { toast('error', 'Could not reach the server. Please try again.'); refresh(); }
    });

    // "Show more" only where the message is actually cut off
    function checkMore() {
        document.querySelectorAll('.nt-more').forEach(b => {
            const row = b.closest('.nt-item');
            if (row.classList.contains('is-open')) return;
            const msg = row.querySelector('.nt-msg');
            b.hidden = msg.scrollHeight <= msg.clientHeight + 1;
        });
    }
    window.addEventListener('resize', checkMore);

    apply();
    checkMore();
})();
</script>