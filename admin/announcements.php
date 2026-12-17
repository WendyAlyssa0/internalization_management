<?php
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/role_helpers.php';

/* =========================
   AUTHENTICATION
========================= */
if (!isset($_SESSION['user_id'])) {
    header('Location: ../public/login.php');
    exit();
}

/* =========================
   AUTHORIZATION
========================= */
if (!canManageAnnouncements()) {
    http_response_code(403);
    exit('Forbidden — you do not have permission to manage announcements.');
}

/* CSRF TOKEN */
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$limit  = 6; // rows per page (paging runs in the browser)

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

/* FETCH */
$announcements = [];
$loadError = '';
try {
    $pdo = db();
    $announcements = $pdo->query("
        SELECT id, title, announcement, publish_date, expiry_date, attachment_path, status
        FROM announcements
        ORDER BY publish_date DESC, id DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('announcements load: ' . $e->getMessage());
    $loadError = 'Announcements could not be loaded. Please refresh the page.';
}

/* Where each announcement stands on the public website
   (the website shows status ongoing/Published, already posted, not yet expired). */
$today = date('Y-m-d');
$stateInfo = [
    'live'      => ['Live on website', 'ti-broadcast'],
    'scheduled' => ['Scheduled', 'ti-calendar-time'],
    'ended'     => ['Ended', 'ti-archive'],
];
$counts = ['all' => count($announcements), 'live' => 0, 'scheduled' => 0, 'ended' => 0];
foreach ($announcements as &$row) {
    $status  = strtolower(trim((string)$row['status']));
    $pub     = substr((string)$row['publish_date'], 0, 10);
    $exp     = $row['expiry_date'] ? substr((string)$row['expiry_date'], 0, 10) : '';
    if ($status === 'completed' || ($exp !== '' && $exp < $today)) $row['state'] = 'ended';
    elseif ($pub > $today)                                          $row['state'] = 'scheduled';
    else                                                            $row['state'] = 'live';
    $counts[$row['state']]++;

    $row['days_left'] = ($row['state'] === 'live' && $exp !== '') ? (int)floor((strtotime($exp) - strtotime($today)) / 86400) : null;
    $ext = strtolower(pathinfo((string)$row['attachment_path'], PATHINFO_EXTENSION));
    $row['file_icon'] = in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true) ? 'ti-photo'
                      : ($ext === 'pdf' ? 'ti-file-type-pdf' : (in_array($ext, ['doc', 'docx'], true) ? 'ti-file-type-doc' : 'ti-paperclip'));
}
unset($row);

$fmt = static fn($d) => $d ? date('M j, Y', strtotime((string)$d)) : '—';
?>

<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@latest/tabler-icons.min.css">
<style>
/* ---- Page wrapper (same reset as the other admin pages) ---- */
.content.an-page{margin:0!important;padding:0!important;position:static!important;top:auto!important;transform:none!important;min-height:0!important;height:auto!important;display:block!important}
.content.an-page::before,.content.an-page::after{content:none!important;display:none!important}

/* ---- Header (matches Partners) ---- */
.an-page .pp-head{display:flex;align-items:flex-end;justify-content:space-between;gap:16px;flex-wrap:wrap;margin:0 0 20px}
.an-page .pp-head-title{font-family:var(--font,'Oswald',sans-serif);font-size:26px;font-weight:600;line-height:1.15;color:var(--ink,#0c1f4a);margin:0}
.an-page .pp-head-title::after{content:'';display:block;width:44px;height:4px;border-radius:4px;margin-top:10px;background:linear-gradient(90deg,var(--gold,#f0b429),var(--gold-deep,#b98512))}
.an-page .pp-head-sub{margin:12px 0 0;font-size:13.5px;line-height:1.5;color:var(--text-soft,#64748b)}

/* ---- Buttons ---- */
.an-btn{display:inline-flex;align-items:center;gap:7px;padding:9px 16px;border-radius:10px;font-size:13.5px;font-weight:600;cursor:pointer;border:1px solid #e2e8f0;background:#fff;color:#334155;text-decoration:none;white-space:nowrap;transition:background .15s,color .15s,border-color .15s,box-shadow .15s}
.an-btn i{font-size:17px}
.an-btn:hover:not(:disabled){background:#eef3fc;color:#1d3f93;border-color:#c7d6f3}
.an-btn.is-primary{background:linear-gradient(135deg,#0c1f4a,#1d3f93);color:#fff;border-color:transparent;box-shadow:0 8px 18px -10px rgba(12,31,74,.7)}
.an-btn.is-primary:hover:not(:disabled){background:linear-gradient(135deg,#17306b,#1d3f93);color:#fff}
.an-btn:disabled{opacity:.5;cursor:not-allowed}
.an-btn:focus-visible,.an-tab:focus-visible,.an-icon:focus-visible,.an-x:focus-visible{outline:3px solid rgba(29,63,147,.3);outline-offset:2px}

/* ---- Summary cards ---- */
.an-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin-bottom:18px}
.an-stat{display:flex;align-items:center;gap:14px;background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:14px 16px;box-shadow:0 1px 2px rgba(15,23,42,.04)}
.an-stat > i{width:42px;height:42px;border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:20px;flex-shrink:0}
.an-stat b{display:block;font-size:22px;line-height:1.1;color:#0c1f4a;font-variant-numeric:tabular-nums}
.an-stat span{font-size:12.5px;color:#64748b}
.tone-all{background:#eef3fc;color:#1d3f93}.tone-live{background:#dcfce7;color:#15803d}
.tone-scheduled{background:#fef3c7;color:#b45309}.tone-ended{background:#f1f5f9;color:#64748b}

/* ---- Card + toolbar + tabs ---- */
.an-card{background:#fff;border:1px solid #e2e8f0;border-radius:16px;box-shadow:0 1px 2px rgba(15,23,42,.04),0 12px 28px -20px rgba(12,31,74,.3);overflow:hidden}
.an-toolbar{display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:14px 16px;border-bottom:1px solid #eef2f7}
.an-search{position:relative;flex:1 1 240px;max-width:380px}
.an-search i{position:absolute;left:12px;top:50%;transform:translateY(-50%);color:#94a3b8;font-size:17px;pointer-events:none}
.an-search input{width:100%;box-sizing:border-box;padding:9px 12px 9px 36px;border:1px solid #dbe3ef;border-radius:10px;background:#f8fafd;font-size:13.5px;color:#0f172a}
.an-search input:focus{outline:none;border-color:#1d3f93;background:#fff;box-shadow:0 0 0 3px rgba(29,63,147,.14)}
.an-tabs{display:flex;gap:6px;overflow-x:auto;padding:10px 16px;border-bottom:1px solid #eef2f7}
.an-tab{display:inline-flex;align-items:center;gap:6px;padding:7px 12px;border-radius:999px;border:none;background:none;font-size:13px;font-weight:600;color:#64748b;cursor:pointer;white-space:nowrap}
.an-tab i{font-size:15px}
.an-tab:hover{background:#f1f5f9;color:#0c1f4a}
.an-tab.active{background:#0c1f4a;color:#fff}
.an-tab .n{min-width:20px;padding:1px 7px;border-radius:999px;background:#eef2f7;color:#475569;font-size:11px;font-weight:700;text-align:center}
.an-tab.active .n{background:rgba(255,255,255,.2);color:#fff}

/* ---- Table ---- */
.an-table-wrap{overflow-x:auto}
.an-table{width:100%;border-collapse:collapse;font-size:13.5px}
.an-table th{padding:12px 16px;text-align:left;font-size:11.5px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#17306b;background:#f8fafd;border-bottom:2px solid #f0b429;white-space:nowrap}
.an-table td{padding:14px 16px;border-bottom:1px solid #f1f5f9;vertical-align:top;color:#475569}
.an-table tr:last-child td{border-bottom:none}
.an-table tbody tr:hover{background:#fbfcfe}
.an-main{display:flex;gap:12px;min-width:280px;max-width:560px}
.an-ic{width:40px;height:40px;border-radius:11px;display:flex;align-items:center;justify-content:center;font-size:19px;flex-shrink:0}
.an-title{font-weight:700;color:#0c1f4a;font-size:14px;line-height:1.35}
.an-snippet{margin-top:3px;font-size:13px;line-height:1.5;color:#64748b;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;overflow-wrap:anywhere}
.an-dates{white-space:nowrap;font-size:13px;line-height:1.6}
.an-dates b{display:inline-block;width:52px;font-size:11px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:#94a3b8}
.an-left{display:inline-block;margin-top:4px;font-size:11.5px;font-weight:600;color:#b45309;background:#fef3c7;border-radius:999px;padding:1px 8px}
.an-file{display:inline-flex;align-items:center;gap:6px;padding:5px 10px;border-radius:8px;background:#fdf6e3;border:1px solid #f6dd9f;color:#946a0e;font-size:12.5px;font-weight:600;text-decoration:none;white-space:nowrap}
.an-file:hover{background:#f0b429;color:#0c1f4a}
.an-file i{font-size:15px}
.an-none{color:#cbd5e1}
.an-badge{display:inline-flex;align-items:center;gap:6px;padding:4px 11px;border-radius:999px;font-size:12px;font-weight:600;white-space:nowrap}
.an-badge::before{content:'';width:7px;height:7px;border-radius:50%;background:currentColor}
.an-badge.is-live{background:#dcfce7;color:#15803d}
.an-badge.is-scheduled{background:#fef3c7;color:#b45309}
.an-badge.is-ended{background:#f1f5f9;color:#64748b}
.an-actions{display:flex;gap:6px}
.an-icon{width:34px;height:34px;border-radius:8px;border:1px solid #e2e8f0;background:#fff;color:#64748b;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;font-size:16px;text-decoration:none;transition:background .15s,color .15s,border-color .15s}
.an-icon.edit:hover{background:#fdf6e3;color:#b98512;border-color:#f6dd9f}
.an-icon.view:hover{background:#eef3fc;color:#1d3f93;border-color:#c7d6f3}
.an-empty{padding:56px 20px;text-align:center;color:#64748b}
.an-empty i{display:inline-flex;width:72px;height:72px;border-radius:50%;align-items:center;justify-content:center;background:#eef3fc;color:#1d3f93;font-size:34px;margin-bottom:12px;box-shadow:0 0 0 6px #fdf3d6}
.an-empty h3{margin:0 0 6px;font-size:16px;color:#0c1f4a}
.an-empty p{margin:0 0 14px;font-size:13.5px}
.an-empty[hidden]{display:none}
.an-foot{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;padding:14px 16px;font-size:12.5px;color:#64748b;background:#fff;border-top:1px solid #eef2f7}
.an-foot[hidden]{display:none}
.an-pages{display:flex;align-items:center;gap:6px}
.an-pages a,.an-pages button{min-width:34px;height:34px;padding:0 8px;display:inline-flex;align-items:center;justify-content:center;border-radius:8px;border:1px solid transparent;background:transparent;color:#475569;font:inherit;font-size:13px;font-weight:500;text-decoration:none;cursor:pointer;transition:all .2s}
.an-pages a:hover:not(.active){background:#eef3fc;border-color:#e2e8f0;color:#1d3f93}
.an-pages a.active{background:linear-gradient(135deg,#2f62c9,#1d3f93);color:#fff;border-color:#1d3f93}
.an-pages .page-arrow{border-color:#e2e8f0;background:#fff}
.an-pages button:disabled{opacity:.35;cursor:not-allowed}
.an-error{display:flex;gap:10px;align-items:center;padding:12px 16px;margin-bottom:16px;border-radius:12px;background:#fef2f2;color:#b91c1c;border:1px solid #fecaca;font-size:14px}

/* ---- Modal ---- */
.an-overlay{position:fixed;inset:0;z-index:1000;display:none;align-items:center;justify-content:center;padding:20px;background:rgba(12,31,74,.55);backdrop-filter:blur(3px)}
.an-overlay.open{display:flex}
.an-modal{width:100%;max-width:680px;max-height:calc(100vh - 40px);display:flex;flex-direction:column;background:#fff;border-radius:20px;box-shadow:0 25px 50px -12px rgba(29,63,147,.4);overflow:hidden;animation:anUp .2s ease}
@keyframes anUp{from{opacity:0;transform:translateY(14px) scale(.98)}to{opacity:1;transform:none}}
.an-modal form{display:flex;flex-direction:column;min-height:0;flex:1}
.an-mhead{display:flex;align-items:center;gap:14px;padding:18px 22px;border-bottom:1px solid #eef2f7;border-top:4px solid #f0b429}
.an-mhead .an-ic{background:linear-gradient(135deg,#0c1f4a,#1d3f93);color:#f0b429}
.an-mhead h3{margin:0;font-size:17px;color:#0c1f4a}
.an-mhead p{margin:2px 0 0;font-size:12.5px;color:#64748b}
.an-x{margin-left:auto;width:34px;height:34px;border-radius:9px;border:none;background:#f1f5f9;color:#475569;font-size:18px;cursor:pointer}
.an-x:hover{background:#fef2f2;color:#b91c1c}
.an-mbody{padding:20px 22px;overflow-y:auto;display:grid;gap:16px}
.an-field label{display:block;font-size:12.5px;font-weight:600;color:#17306b;margin-bottom:6px}
.an-field label small{font-weight:400;color:#94a3b8}
.an-input{width:100%;box-sizing:border-box;padding:10px 12px;border:1px solid #dbe3ef;border-radius:10px;background:#f8fafd;font:14px/1.5 'Inter',system-ui,sans-serif;color:#0f172a;transition:border-color .15s,box-shadow .15s,background .15s}
.an-input:focus{outline:none;border-color:#1d3f93;background:#fff;box-shadow:0 0 0 3px rgba(29,63,147,.14)}
textarea.an-input{min-height:150px;resize:vertical;line-height:1.6}
.an-input.is-bad{border-color:#dc2626;background:#fef8f8}
.an-row{display:grid;grid-template-columns:1fr 1fr 1fr;gap:12px}
.an-hint{display:flex;justify-content:space-between;gap:10px;margin-top:5px;font-size:12px;color:#94a3b8}
.an-hint.is-error{color:#b91c1c}
.an-field label.an-drop{display:flex;margin:0;font-weight:400;align-items:center;gap:14px;padding:14px;border:1.5px dashed #cbd5e1;border-radius:12px;background:#fbfcfe;cursor:pointer;transition:border-color .15s,background .15s}
.an-drop:hover,.an-drop.drag{border-color:#1d3f93;background:#eef3fc}
.an-drop > i{width:42px;height:42px;border-radius:11px;background:#fff;border:1px solid #e2e8f0;display:flex;align-items:center;justify-content:center;font-size:20px;color:#1d3f93;flex-shrink:0}
.an-field .an-drop strong{display:block;font-size:13.5px;color:#0c1f4a}
.an-field .an-drop span{display:block;font-size:12px;color:#64748b}
.an-drop input{position:absolute;width:1px;height:1px;opacity:0}
.an-current{display:none;align-items:center;gap:8px;margin-top:8px;font-size:12.5px;color:#475569}
.an-current.show{display:flex}
.an-current a{color:#1d3f93;font-weight:600}
.an-mfoot{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:14px 22px;border-top:1px solid #eef2f7;background:#f8fafd}
.an-mfoot .an-note{font-size:12px;color:#64748b}
.an-mfoot .an-mbtns{display:flex;gap:8px}

/* ---- Toast ---- */
.an-toast{position:fixed;right:24px;bottom:24px;z-index:2000;display:flex;align-items:center;gap:10px;padding:12px 18px;border-radius:12px;color:#fff;font-size:14px;font-weight:500;border-left:4px solid #f0b429;box-shadow:0 14px 30px -12px rgba(12,31,74,.5);opacity:0;transform:translateY(10px);transition:opacity .2s,transform .2s;pointer-events:none;background:#0c1f4a}
.an-toast.show{opacity:1;transform:none}
.an-toast.error{background:#b91c1c;border-left-color:#fecaca}

@media (max-width:900px){
  .an-stats{grid-template-columns:repeat(2,minmax(0,1fr))}
  .an-row{grid-template-columns:1fr 1fr}
  .an-row .an-field:last-child{grid-column:1/-1}
}
@media (max-width:560px){
  .an-row{grid-template-columns:1fr}
  .an-mfoot{flex-direction:column;align-items:stretch}
  .an-mfoot .an-mbtns .an-btn{flex:1;justify-content:center}
  .an-page .pp-head .an-btn{width:100%;justify-content:center}
}
@media (prefers-reduced-motion:reduce){.an-modal{animation:none}}
</style>

<div class="content an-page">
    <header class="pp-head">
        <div>
            <h2 class="pp-head-title">Announcement Management</h2>
            <p class="pp-head-sub">Create and manage announcements and invitations shown on the public website.</p>
        </div>
        <button type="button" class="an-btn is-primary" onclick="openAddModal()"><i class="ti ti-plus"></i> New Announcement</button>
    </header>

    <?php if ($loadError): ?>
        <div class="an-error" role="alert"><i class="ti ti-alert-circle"></i> <?= h($loadError) ?></div>
    <?php endif; ?>

    <div class="an-stats">
        <div class="an-stat"><i class="ti ti-speakerphone tone-all"></i><div><b><?= (int)$counts['all'] ?></b><span>Total</span></div></div>
        <div class="an-stat"><i class="ti ti-broadcast tone-live"></i><div><b><?= (int)$counts['live'] ?></b><span>Live on website</span></div></div>
        <div class="an-stat"><i class="ti ti-calendar-time tone-scheduled"></i><div><b><?= (int)$counts['scheduled'] ?></b><span>Scheduled</span></div></div>
        <div class="an-stat"><i class="ti ti-archive tone-ended"></i><div><b><?= (int)$counts['ended'] ?></b><span>Ended</span></div></div>
    </div>

    <div class="an-card">
        <div class="an-toolbar">
            <div class="an-search">
                <i class="ti ti-search"></i>
                <input type="search" id="searchAnnouncement" placeholder="Search by title or content" aria-label="Search announcements">
            </div>
            <a class="an-btn" href="../public/website.php#announcements" target="_blank" rel="noopener noreferrer"><i class="ti ti-external-link"></i> View on website</a>
        </div>

        <div class="an-tabs" role="tablist" aria-label="Filter announcements">
            <?php foreach (['all' => ['All', 'ti-list']] + $stateInfo as $key => [$label, $icon]): ?>
                <button type="button" class="an-tab<?= $key === 'all' ? ' active' : '' ?>" data-filter="<?= h($key) ?>" role="tab" aria-selected="<?= $key === 'all' ? 'true' : 'false' ?>">
                    <i class="ti <?= h($icon) ?>"></i> <?= h($label) ?> <span class="n"><?= (int)$counts[$key] ?></span>
                </button>
            <?php endforeach; ?>
        </div>

        <div class="an-table-wrap">
            <table class="an-table">
                <thead>
                    <tr>
                        <th>Announcement</th>
                        <th>Dates</th>
                        <th>Attachment</th>
                        <th>Status</th>
                        <th style="width:1%">Actions</th>
                    </tr>
                </thead>
                <tbody id="announcementTable">
                <?php foreach ($announcements as $row):
                    $state = $row['state'];
                    $tone  = ['live' => 'tone-live', 'scheduled' => 'tone-scheduled', 'ended' => 'tone-ended'][$state];
                    $editData = [
                        'id' => (int)$row['id'], 'title' => $row['title'], 'announcement' => $row['announcement'],
                        'publish_date' => substr((string)$row['publish_date'], 0, 10),
                        'expiry_date' => $row['expiry_date'] ? substr((string)$row['expiry_date'], 0, 10) : '',
                        'status' => strtolower((string)$row['status']) === 'completed' ? 'completed' : 'ongoing',
                        'attachment_path' => (string)$row['attachment_path'],
                    ];
                ?>
                    <tr data-state="<?= h($state) ?>" data-search="<?= h(mb_strtolower($row['title'] . ' ' . $row['announcement'])) ?>">
                        <td>
                            <div class="an-main">
                                <span class="an-ic <?= $tone ?>"><i class="ti ti-speakerphone"></i></span>
                                <div style="min-width:0">
                                    <div class="an-title"><?= h($row['title']) ?></div>
                                    <div class="an-snippet"><?= h($row['announcement']) ?></div>
                                </div>
                            </div>
                        </td>
                        <td class="an-dates">
                            <div><b>Posted</b><?= h($fmt($row['publish_date'])) ?></div>
                            <div><b>Until</b><?= h($fmt($row['expiry_date'])) ?></div>
                            <?php if ($row['days_left'] !== null && $row['days_left'] <= 7): ?>
                                <span class="an-left"><?= $row['days_left'] === 0 ? 'Ends today' : 'Ends in ' . $row['days_left'] . ' day' . ($row['days_left'] === 1 ? '' : 's') ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($row['attachment_path']): ?>
                                <a class="an-file" href="../<?= h($row['attachment_path']) ?>" target="_blank" rel="noopener noreferrer"><i class="ti <?= h($row['file_icon']) ?>"></i> View file</a>
                            <?php else: ?><span class="an-none">—</span><?php endif; ?>
                        </td>
                        <td><span class="an-badge is-<?= h($state) ?>"><?= h($stateInfo[$state][0]) ?></span></td>
                        <td>
                            <div class="an-actions">
                                <button type="button" class="an-icon edit" title="Edit" aria-label="Edit <?= h($row['title']) ?>"
                                        onclick='openEditModal(<?= json_encode($editData, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}' ?>)'>
                                    <i class="ti ti-pencil"></i>
                                </button>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="an-empty" id="anEmpty" <?= $announcements ? 'hidden' : '' ?>>
            <i class="ti ti-speakerphone"></i>
            <h3 id="anEmptyTitle"><?= $announcements ? 'Nothing matches' : 'No announcements yet' ?></h3>
            <p id="anEmptyText"><?= $announcements ? 'Try another filter or search word.' : 'Post your first announcement and it will appear on the public website.' ?></p>
            <?php if (!$announcements): ?><button type="button" class="an-btn is-primary" onclick="openAddModal()"><i class="ti ti-plus"></i> New Announcement</button><?php endif; ?>
        </div>
        <!-- Same paging bar as User Management -->
        <div class="an-foot" id="anFoot">
            <span id="anPageInfo"></span>
            <div class="an-pages" id="anPageButtons"></div>
        </div>
    </div>
</div>

<!-- ===================== ADD / EDIT MODAL ===================== -->
<div class="an-overlay" id="announcementModal">
  <div class="an-modal" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
    <form id="announcementForm" enctype="multipart/form-data" novalidate>
      <div class="an-mhead">
        <span class="an-ic"><i class="ti ti-speakerphone" id="modalIcon"></i></span>
        <div>
          <h3 id="modalTitle">New Announcement</h3>
          <p id="modalSubtitle">Create a new announcement</p>
        </div>
        <button type="button" class="an-x" id="modalClose" aria-label="Close">&times;</button>
      </div>

      <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
      <input type="hidden" name="action" id="formAction" value="save">
      <input type="hidden" name="id" id="formId" value="">

      <div class="an-mbody">
        <div class="an-field">
          <label for="title">Title *</label>
          <input type="text" id="title" name="title" class="an-input" placeholder="e.g. Application Deadline Extended" required maxlength="255">
        </div>

        <div class="an-field">
          <label for="announcement">Announcement content *</label>
          <textarea id="announcement" name="announcement" class="an-input" placeholder="Write your announcement here. Line breaks are kept on the website." required maxlength="5000"></textarea>
          <div class="an-hint"><span>Shown on the website with &ldquo;Read more&rdquo; when it is long.</span><span id="contentCount">0 / 5,000</span></div>
        </div>

        <div class="an-row">
          <div class="an-field">
            <label for="publish_date">Posting date *</label>
            <input type="date" id="publish_date" name="publish_date" class="an-input" required>
          </div>
          <div class="an-field">
            <label for="expiry_date">Expiry date *</label>
            <input type="date" id="expiry_date" name="expiry_date" class="an-input" required>
          </div>
          <div class="an-field">
            <label for="status">Status</label>
            <select id="status" name="status" class="an-input">
              <option value="ongoing">Ongoing</option>
              <option value="completed">Completed</option>
            </select>
          </div>
        </div>
        <div class="an-hint" id="dateHint" style="margin-top:-8px"><span id="dateHintText"></span></div>

        <div class="an-field">
          <label>Brochure or attachment <small>(optional: PDF, Word, JPG or PNG)</small></label>
          <label class="an-drop" id="dropZone">
            <i class="ti ti-cloud-upload"></i>
            <div><strong id="dropTitle">Choose a file or drop it here</strong><span id="dropHint">Leave empty to keep the current attachment when editing.</span></div>
            <input type="file" id="attachment" name="attachment" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png">
          </label>
          <div class="an-current" id="currentFile"><i class="ti ti-paperclip"></i> Current file: <a href="#" target="_blank" rel="noopener noreferrer" id="currentFileLink">View</a></div>
        </div>
      </div>

      <div class="an-mfoot">
        <span class="an-note" id="liveNote"></span>
        <div class="an-mbtns">
          <button type="button" class="an-btn" id="modalCancel">Cancel</button>
          <button type="submit" class="an-btn is-primary" id="formSubmit"><i class="ti ti-check"></i> <span id="formSubmitLabel">Save Announcement</span></button>
        </div>
      </div>
    </form>
  </div>
</div>

<div class="an-toast" id="toast" role="status" aria-live="polite"><i class="ti ti-circle-check"></i><span id="toastMessage"></span></div>

<script>
(function () {
  const $ = id => document.getElementById(id);
  const modal = $('announcementModal'), form = $('announcementForm');
  const titleIn = $('title'), contentIn = $('announcement'), pubIn = $('publish_date'), expIn = $('expiry_date'), statusIn = $('status'), fileIn = $('attachment');
  let lastFocus = null, toastTimer = null, filter = 'all', query = '', page = 1;
  const PAGE_SIZE = <?= max(1, (int)$limit) ?>;

  const pad = n => String(n).padStart(2, '0');
  const localToday = () => { const d = new Date(); return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); };
  const addDays = (s, n) => { const d = new Date(s + 'T00:00:00'); d.setDate(d.getDate() + n); return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); };

  function showToast(message, type) {
    const t = $('toast');
    $('toastMessage').textContent = message;
    t.className = 'an-toast' + (type === 'error' ? ' error' : '');
    t.querySelector('i').className = 'ti ' + (type === 'error' ? 'ti-alert-circle' : 'ti-circle-check');
    requestAnimationFrame(() => t.classList.add('show'));
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => t.classList.remove('show'), 3200);
  }

  /* ---------- filter + search ---------- */
  const rows = () => [...document.querySelectorAll('#announcementTable tr')];
  function applyFilter() {
    const all = rows();
    const matches = all.filter(r => (filter === 'all' || r.dataset.state === filter) && (!query || (r.dataset.search || '').includes(query)));
    const total = all.length;

    const totalPages = Math.max(1, Math.ceil(matches.length / PAGE_SIZE));
    if (page > totalPages) page = totalPages;
    const first = (page - 1) * PAGE_SIZE;
    const onPage = matches.slice(first, first + PAGE_SIZE);
    all.forEach(r => { r.hidden = !onPage.includes(r); });

    $('anEmpty').hidden = matches.length > 0;
    if (total) { $('anEmptyTitle').textContent = 'Nothing matches'; $('anEmptyText').textContent = 'Try another filter or search word.'; }

    $('anFoot').hidden = !total || matches.length === 0;
    $('anPageInfo').textContent = `Showing ${onPage.length} of ${matches.length} announcement${matches.length === 1 ? '' : 's'}`;
    const btns = $('anPageButtons');
    btns.innerHTML = '';
    const add = (html, target, o) => {
      let el;
      if (o.disabled) { el = document.createElement('button'); el.type = 'button'; el.disabled = true; }
      else {
        el = document.createElement('a'); el.href = '#';
        el.addEventListener('click', e => { e.preventDefault(); page = target; applyFilter(); });
      }
      el.innerHTML = html;
      if (o.arrow) el.classList.add('page-arrow');
      if (o.active) el.classList.add('active');
      if (o.label) el.setAttribute('aria-label', o.label);
      btns.append(el);
    };
    add('<i class="ti ti-chevron-left"></i>', page - 1, { arrow: true, label: 'Previous page', disabled: page <= 1 });
    for (let i = 1; i <= totalPages; i++) add(String(i), i, { active: i === page, label: 'Page ' + i });
    add('<i class="ti ti-chevron-right"></i>', page + 1, { arrow: true, label: 'Next page', disabled: page >= totalPages });
  }
  document.querySelectorAll('.an-tab').forEach(tab => tab.addEventListener('click', () => {
    document.querySelectorAll('.an-tab').forEach(t => { t.classList.remove('active'); t.setAttribute('aria-selected', 'false'); });
    tab.classList.add('active'); tab.setAttribute('aria-selected', 'true');
    filter = tab.dataset.filter; page = 1; applyFilter();
  }));
  $('searchAnnouncement').addEventListener('input', e => { query = e.target.value.trim().toLowerCase(); page = 1; applyFilter(); });

  /* ---------- modal ---------- */
  function openModal() {
    lastFocus = document.activeElement;
    modal.classList.add('open');
    document.body.style.overflow = 'hidden';
    setTimeout(() => titleIn.focus(), 30);
  }
  function closeModal() {
    modal.classList.remove('open');
    document.body.style.overflow = '';
    if (lastFocus) lastFocus.focus();
  }
  function resetForm() {
    form.reset();
    $('formId').value = '';
    $('formAction').value = 'save';
    [titleIn, contentIn, pubIn, expIn].forEach(i => i.classList.remove('is-bad'));
    $('dropTitle').textContent = 'Choose a file or drop it here';
    $('currentFile').classList.remove('show');
  }
  function updateHints() {
    const n = [...contentIn.value].length;
    $('contentCount').textContent = n.toLocaleString() + ' / 5,000';
    const pub = pubIn.value, exp = expIn.value, today = localToday();
    const hint = $('dateHint'), text = $('dateHintText');
    let msg = '', bad = false;
    if (pub && exp && exp < pub) { msg = 'The expiry date cannot be earlier than the posting date.'; bad = true; }
    else if (pub && exp) {
      const days = Math.round((new Date(exp + 'T00:00:00') - new Date(pub + 'T00:00:00')) / 86400000) + 1;
      msg = `Shown on the website for ${days} day${days === 1 ? '' : 's'}.`;
    }
    hint.classList.toggle('is-error', bad);
    expIn.classList.toggle('is-bad', bad);
    text.textContent = msg;
    const note = $('liveNote');
    if (statusIn.value === 'completed') note.textContent = 'Completed: hidden from the website.';
    else if (pub && pub > today) note.textContent = 'Scheduled: appears on the website on ' + new Date(pub + 'T00:00:00').toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }) + '.';
    else if (exp && exp < today) note.textContent = 'This date range has already ended, so it will not show on the website.';
    else note.textContent = 'Shown on the website right after saving.';
  }
  [contentIn, pubIn, expIn, statusIn].forEach(el => el.addEventListener('input', updateHints));
  statusIn.addEventListener('change', updateHints);

  window.openAddModal = () => {
    resetForm();
    $('modalTitle').textContent = 'New Announcement';
    $('modalSubtitle').textContent = 'It appears in Announcements & Invitations on the public website.';
    $('modalIcon').className = 'ti ti-speakerphone';
    $('formSubmitLabel').textContent = 'Publish Announcement';
    pubIn.value = localToday();
    expIn.value = addDays(localToday(), 30);
    $('dropHint').textContent = 'PDF, Word, JPG or PNG.';
    updateHints();
    openModal();
  };

  window.openEditModal = (data) => {
    resetForm();
    $('formId').value = data.id;
    titleIn.value = data.title || '';
    contentIn.value = data.announcement || '';
    pubIn.value = data.publish_date || '';
    expIn.value = data.expiry_date || '';
    statusIn.value = data.status || 'ongoing';
    $('modalTitle').textContent = 'Edit Announcement';
    $('modalSubtitle').textContent = 'Changes appear on the public website right after saving.';
    $('modalIcon').className = 'ti ti-pencil';
    $('formSubmitLabel').textContent = 'Save Changes';
    $('dropHint').textContent = 'Leave empty to keep the current attachment.';
    if (data.attachment_path) {
      $('currentFileLink').href = '../' + data.attachment_path;
      $('currentFileLink').textContent = data.attachment_path.split('/').pop();
      $('currentFile').classList.add('show');
    }
    updateHints();
    openModal();
  };

  $('modalClose').onclick = closeModal;
  $('modalCancel').onclick = closeModal;
  modal.addEventListener('click', e => { if (e.target === modal) closeModal(); });
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && modal.classList.contains('open')) closeModal(); });

  /* ---------- attachment picker ---------- */
  const drop = $('dropZone');
  fileIn.addEventListener('change', () => {
    const f = fileIn.files[0];
    if (!f) { $('dropTitle').textContent = 'Choose a file or drop it here'; return; }
    if (f.size > 10 * 1024 * 1024) { showToast('That file is larger than 10 MB.', 'error'); fileIn.value = ''; return; }
    $('dropTitle').textContent = f.name + ' (' + (f.size / 1024 / 1024).toFixed(1) + ' MB)';
  });
  ['dragenter', 'dragover'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.add('drag'); }));
  ['dragleave', 'drop'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.remove('drag'); }));
  drop.addEventListener('drop', e => {
    if (!e.dataTransfer.files.length) return;
    fileIn.files = e.dataTransfer.files;
    fileIn.dispatchEvent(new Event('change'));
  });

  /* ---------- submit (same request as before) ---------- */
  form.addEventListener('submit', async e => {
    e.preventDefault();
    let firstBad = null;
    [titleIn, contentIn, pubIn, expIn].forEach(i => {
      const bad = !i.value.trim();
      i.classList.toggle('is-bad', bad);
      if (bad && !firstBad) firstBad = i;
    });
    if (firstBad) { showToast('Please fill in all required fields.', 'error'); firstBad.focus(); return; }
    if (expIn.value < pubIn.value) { showToast('The expiry date cannot be earlier than the posting date.', 'error'); expIn.focus(); return; }

    const btn = $('formSubmit'), label = $('formSubmitLabel'), old = label.textContent;
    btn.disabled = true; label.textContent = 'Saving…';
    try {
      const res = await fetch('announcement_save.php', { method: 'POST', body: new FormData(form) });
      const data = await res.json();
      if (!data.ok) { showToast(data.message || 'Something went wrong.', 'error'); return; }
      showToast($('formId').value !== '' ? 'Announcement updated.' : 'Announcement published.');
      setTimeout(() => location.reload(), 700);
    } catch (err) {
      showToast('Network error. Please try again.', 'error');
    } finally {
      btn.disabled = false; label.textContent = old;
    }
  });

  applyFilter();
})();
</script>