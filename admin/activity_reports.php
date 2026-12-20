<?php
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/../config/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* =========================
   PAGE MODE
   false = full page (coordinators/admins can update, Super Admin can delete)
   true  = view-only page (no edit/delete buttons for anyone)
========================= */
$AM_VIEW_ONLY_PAGE = false;
$AM_TITLE = 'Activity & Application Monitoring';

/* =========================
   AUTHENTICATION
========================= */
if (!isset($_SESSION['user_id'])) {
    header('Location: ../public/login.php');
    exit();
}

/* =========================
   AUTHORIZATION (ROLE CHECK)
   Login saves the role in $_SESSION['user_role'] with spaces ("super admin"),
   so both spellings are accepted.
========================= */
$role = str_replace([' ', '-'], '_', strtolower(trim((string)($_SESSION['user_role'] ?? $_SESSION['role'] ?? 'applicant'))));
/* The rest of the admin portal uses short role names (dashboard.php: admin, coordinator,
   ovplia staff, approver). Without these aliases coordinators and approvers got "Forbidden". */
$role = [
    'administrator' => 'admin', 'superadmin' => 'super_admin',
    'coordinator' => 'campus_coordinator', 'approver' => 'approving_official',
][$role] ?? $role;
$allowedRoles = [
    'super_admin', 'admin',
    'applicant', 'student', 'faculty',
    'campus_coordinator', 'ovplia_staff',
    'approving_official', 'bor_secretary',
];
if (!in_array($role, $allowedRoles, true)) {
    /* A message inside the dashboard instead of exit(), which blanked the whole page */
    echo '<div class="am-error" style="display:flex;gap:10px;align-items:center;padding:12px 16px;margin:16px 0;border-radius:12px;background:#fef2f2;color:#b91c1c;border:1px solid #fecaca;">You do not have access to Activity Reports.</div>';
    return;
}

$userId = (int)$_SESSION['user_id'];

/* =========================
   ROLE-BASED PERMISSION FLAGS (Based on DFD)
========================= */
$isSuperAdmin  = $role === 'super_admin';
$isAdmin       = $role === 'admin';
$isApplicant   = in_array($role, ['applicant', 'student', 'faculty'], true);
$isCoordinator = in_array($role, ['campus_coordinator', 'ovplia_staff'], true);
$isApprover    = in_array($role, ['approving_official', 'bor_secretary'], true);

$canEditStatus = !$AM_VIEW_ONLY_PAGE && ($isSuperAdmin || $isAdmin || $isCoordinator);
$canDelete     = !$AM_VIEW_ONLY_PAGE && $isSuperAdmin;
$isReadOnly    = $isApprover || $AM_VIEW_ONLY_PAGE;

if (!function_exists('h')) {
    function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}

/* =========================
   FILTERS (kept in the URL; ?page= belongs to the dashboard, so the list page is ?p=)
========================= */
$q       = trim((string)($_GET['q'] ?? ''));
$stFilter = in_array($_GET['st'] ?? '', ['ongoing', 'completed', 'delayed'], true) ? $_GET['st'] : '';
$perPage = 25;
$pageNo  = max(1, (int)($_GET['p'] ?? 1));

$isDone    = "(LOWER(COALESCE(am.status,'')) = 'completed' OR COALESCE(am.progress,0) >= 100)";
$isDelayed = "(LOWER(COALESCE(am.status,'')) = 'delayed' AND NOT $isDone)";

$where  = [];
$params = [];
if ($isApplicant) {                       // applicants see only their own records
    $where[] = 'am.student_id = :sid';
    $params['sid'] = $userId;
}
$scopeWhere  = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$scopeParams = $params;

if ($q !== '') {
    $where[] = "(u.first_name LIKE :q1 OR u.last_name LIKE :q2 OR CONCAT(COALESCE(u.first_name,''), ' ', COALESCE(u.last_name,'')) LIKE :q3 OR am.report LIKE :q4)";
    foreach (['q1', 'q2', 'q3', 'q4'] as $k) $params[$k] = '%' . $q . '%';
}
if ($stFilter === 'completed') $where[] = $isDone;
if ($stFilter === 'delayed')   $where[] = $isDelayed;
if ($stFilter === 'ongoing')   $where[] = "(NOT $isDone AND NOT $isDelayed)";
$listWhere = $where ? ' WHERE ' . implode(' AND ', $where) : '';

/* =========================
   FETCH
   activity_monitoring.student_id holds the applicant's users.id,
   so names come from the users table.
========================= */
$activities = [];
$stats = ['total' => 0, 'ongoing' => 0, 'completed' => 0, 'delayed' => 0];
$totalRecords = 0;
$loadError = '';
try {
    $pdo = db();
    $from = ' FROM activity_monitoring am LEFT JOIN users u ON u.id = am.student_id ';

    // Stats for everything this user may see (not just this page)
    $st = $pdo->prepare("SELECT COUNT(*) AS total,
                                SUM(CASE WHEN $isDone THEN 1 ELSE 0 END) AS completed,
                                SUM(CASE WHEN $isDelayed THEN 1 ELSE 0 END) AS delayed
                         $from $scopeWhere");
    $st->execute($scopeParams);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $stats['total']     = (int)($r['total'] ?? 0);
    $stats['completed'] = (int)($r['completed'] ?? 0);
    $stats['delayed']   = (int)($r['delayed'] ?? 0);
    $stats['ongoing']   = max(0, $stats['total'] - $stats['completed'] - $stats['delayed']);

    $st = $pdo->prepare("SELECT COUNT(*) $from $listWhere");
    $st->execute($params);
    $totalRecords = (int)$st->fetchColumn();

    $totalPages = max(1, (int)ceil($totalRecords / $perPage));
    $pageNo = min($pageNo, $totalPages);

    $st = $pdo->prepare("SELECT am.*, u.first_name, u.last_name, u.email, u.account_type
                         $from $listWhere
                         ORDER BY am.created_at DESC, am.id DESC
                         LIMIT :limit OFFSET :offset");
    foreach ($params as $k => $v) $st->bindValue(':' . $k, $v);
    $st->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $st->bindValue(':offset', ($pageNo - 1) * $perPage, PDO::PARAM_INT);
    $st->execute();
    $activities = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('activity monitoring: ' . $e->getMessage());
    $loadError = 'Activity records could not be loaded. Please refresh the page.';
}
$totalPages = max(1, (int)ceil($totalRecords / $perPage));

foreach ($activities as &$a) {
    $a['progress'] = max(0, min(100, (int)($a['progress'] ?? 0)));
    $s = strtolower((string)($a['status'] ?? ''));
    $a['computed_status'] = ($s === 'completed' || $a['progress'] >= 100) ? 'completed' : ($s === 'delayed' ? 'delayed' : 'ongoing');
    $name = trim(($a['first_name'] ?? '') . ' ' . ($a['last_name'] ?? ''));
    $a['display_name'] = $name !== '' ? $name : 'Unknown applicant';
    $ini = '';
    foreach (preg_split('/\s+/', $name) as $w) { if ($w !== '') $ini .= mb_strtoupper(mb_substr($w, 0, 1)); if (mb_strlen($ini) === 2) break; }
    $a['initials'] = $ini !== '' ? $ini : '?';
}
unset($a);

/** Link to this list with some filters changed (keeps ?page= for the dashboard) */
$amUrl = static function (array $changes): string {
    $qs = array_merge($_GET, $changes);
    foreach ($qs as $k => $v) if ($v === '' || $v === null) unset($qs[$k]);
    return '?' . http_build_query($qs);
};

$roleDescriptions = [
    'super_admin'        => 'Super Admin: full oversight of activity records, with update and delete rights.',
    'admin'              => 'Administrator: monitor activity logs and update statuses.',
    'campus_coordinator' => 'Campus Coordinator: verify reports, update statuses and give feedback.',
    'ovplia_staff'       => 'OVPLIA Staff: verify reports, update statuses and give feedback.',
    'approving_official' => 'Approving Official: review reports and progress (read-only).',
    'bor_secretary'      => 'BOR Secretary: review reports and progress (read-only).',
];
$roleDescription = $AM_VIEW_ONLY_PAGE
    ? 'Weekly reports and progress of participants (view only).'
    : ($roleDescriptions[$role] ?? 'Track your weekly reports and progress.');
$statusInfo = [
    'ongoing'   => ['Ongoing', 'ti-progress'],
    'completed' => ['Completed', 'ti-circle-check'],
    'delayed'   => ['Delayed', 'ti-alert-triangle'],
];
$showActions = $canEditStatus || $canDelete;
$canDownloadNarrative = ($isSuperAdmin || $isAdmin || $isCoordinator)
    || (function_exists('canManageActivities') && canManageActivities());
?>

<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@latest/tabler-icons.min.css">
<style>
/* ---- Page wrapper (same reset as the other admin pages) ---- */
.content.am-page{margin:0!important;padding:0!important;position:static!important;top:auto!important;transform:none!important;min-height:0!important;height:auto!important;display:block!important}
.content.am-page::before,.content.am-page::after{content:none!important;display:none!important}
.am-page .pp-head{display:flex;align-items:flex-end;justify-content:space-between;gap:16px;flex-wrap:wrap;margin:0 0 20px}
.am-page .pp-head-title{font-family:var(--font,'Oswald',sans-serif);font-size:26px;font-weight:600;line-height:1.15;color:var(--ink,#0c1f4a);margin:0}
.am-page .pp-head-title::after{content:'';display:block;width:44px;height:4px;border-radius:4px;margin-top:10px;background:linear-gradient(90deg,var(--gold,#f0b429),var(--gold-deep,#b98512))}
.am-page .pp-head-sub{margin:12px 0 0;font-size:13.5px;line-height:1.5;color:var(--text-soft,#64748b)}
.am-role{display:inline-flex;align-items:center;gap:8px;padding:7px 14px;border-radius:999px;background:#eef3fc;color:#1d3f93;font-size:12.5px;font-weight:600}
.am-role i{font-size:16px}
.am-role .ro{margin-left:4px;padding:2px 8px;border-radius:999px;background:#fef3c7;color:#b45309;font-size:11px}

/* stats (click to filter) */
.am-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin-bottom:18px}
.am-stat{display:flex;align-items:center;gap:14px;background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:14px 16px;text-decoration:none;color:inherit;box-shadow:0 1px 2px rgba(15,23,42,.04);transition:border-color .15s,box-shadow .15s,transform .15s}
.am-stat:hover{border-color:#c7d6f3;transform:translateY(-1px)}
.am-stat.active{border-color:#1d3f93;box-shadow:0 0 0 3px rgba(29,63,147,.12)}
.am-stat > i{width:42px;height:42px;border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:20px;flex-shrink:0}
.am-stat b{display:block;font-size:22px;line-height:1.1;color:#0c1f4a;font-variant-numeric:tabular-nums}
.am-stat span{font-size:12.5px;color:#64748b}
.t-all{background:#eef3fc;color:#1d3f93}.t-ongoing{background:#e0f2fe;color:#0369a1}.t-completed{background:#dcfce7;color:#15803d}.t-delayed{background:#fef2f2;color:#b91c1c}

/* card, toolbar */
.am-card{background:#fff;border:1px solid #e2e8f0;border-radius:16px;box-shadow:0 1px 2px rgba(15,23,42,.04),0 12px 28px -20px rgba(12,31,74,.3);overflow:hidden}
.am-toolbar{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:14px 16px;border-bottom:1px solid #eef2f7}
.am-search{position:relative;flex:1 1 260px;max-width:420px}
.am-search i{position:absolute;left:12px;top:50%;transform:translateY(-50%);color:#94a3b8;font-size:17px;pointer-events:none}
.am-search input{width:100%;box-sizing:border-box;padding:9px 12px 9px 36px;border:1px solid #dbe3ef;border-radius:10px;background:#f8fafd;font-size:13.5px;color:#0f172a}
.am-search input:focus{outline:none;border-color:#1d3f93;background:#fff;box-shadow:0 0 0 3px rgba(29,63,147,.14)}
.am-btn{display:inline-flex;align-items:center;gap:6px;padding:9px 14px;border-radius:10px;font-size:13px;font-weight:600;cursor:pointer;border:1px solid #e2e8f0;background:#fff;color:#334155;text-decoration:none;white-space:nowrap}
.am-btn:hover{background:#eef3fc;color:#1d3f93;border-color:#c7d6f3}
.am-btn.is-primary{background:linear-gradient(135deg,#0c1f4a,#1d3f93);color:#fff;border-color:transparent}
.am-chip{display:inline-flex;align-items:center;gap:6px;padding:5px 10px;border-radius:999px;background:#eef3fc;color:#1d3f93;font-size:12px;font-weight:600;text-decoration:none}
.am-chip:hover{background:#dbe6fa}

/* table */
.am-table-wrap{overflow-x:auto}
.am-table{width:100%;border-collapse:collapse;font-size:13.5px}
.am-table th{padding:12px 16px;text-align:left;font-size:11.5px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#17306b;background:#f8fafd;border-bottom:2px solid #f0b429;white-space:nowrap}
.am-table td{padding:14px 16px;border-bottom:1px solid #f1f5f9;vertical-align:top;color:#475569}
.am-table tr:last-child td{border-bottom:none}
.am-table tbody tr:hover{background:#fbfcfe}
.am-person{display:flex;align-items:center;gap:10px;min-width:180px}
.am-avatar{width:38px;height:38px;border-radius:50%;flex-shrink:0;display:flex;align-items:center;justify-content:center;background:linear-gradient(135deg,#1d3f93,#0c1f4a);color:#fff;font-size:13px;font-weight:700;box-shadow:0 0 0 2px #fff,0 0 0 4px #f0b429}
.am-person b{display:block;color:#0c1f4a;font-size:13.5px}
.am-person small{color:#94a3b8;font-size:12px}
.am-week{display:inline-flex;flex-direction:column;align-items:center;justify-content:center;width:52px;height:52px;border-radius:12px;background:#f8fafd;border:1px solid #e6ebf3;color:#0c1f4a;line-height:1}
.am-week small{font-size:10px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#94a3b8}
.am-week b{font-size:18px;margin-top:3px}
.am-text{max-width:320px;min-width:180px;font-size:13px;line-height:1.5;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;overflow-wrap:anywhere}
.am-text.is-empty{color:#cbd5e1;font-style:italic}
.am-date{display:block;margin-top:4px;font-size:11.5px;color:#94a3b8}
.am-progress{min-width:130px}
.am-bar{height:8px;border-radius:999px;background:#eef2f7;overflow:hidden}
.am-bar i{display:block;height:100%;border-radius:999px;background:linear-gradient(90deg,#1d3f93,#2f62c9)}
.am-bar.is-completed i{background:linear-gradient(90deg,#16a34a,#22c55e)}
.am-bar.is-delayed i{background:linear-gradient(90deg,#dc2626,#f87171)}
.am-progress small{display:block;margin-top:5px;font-size:12px;font-weight:700;color:#0c1f4a}
.am-badge{display:inline-flex;align-items:center;gap:6px;padding:4px 11px;border-radius:999px;font-size:12px;font-weight:600;white-space:nowrap}
.am-badge::before{content:'';width:7px;height:7px;border-radius:50%;background:currentColor}
.am-badge.is-ongoing{background:#e0f2fe;color:#0369a1}
.am-badge.is-completed{background:#dcfce7;color:#15803d}
.am-badge.is-delayed{background:#fef2f2;color:#b91c1c}
.am-actions{display:flex;gap:6px}
.am-icon{width:34px;height:34px;border-radius:8px;border:1px solid #e2e8f0;background:#fff;color:#64748b;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;font-size:16px;text-decoration:none;transition:background .15s,color .15s,border-color .15s}
.am-icon.view:hover{background:#eef3fc;color:#1d3f93;border-color:#c7d6f3}
.am-icon.edit:hover{background:#fdf6e3;color:#b98512;border-color:#f6dd9f}
.am-icon.del:hover{background:#fef2f2;color:#b91c1c;border-color:#fecaca}
.am-icon:focus-visible,.am-btn:focus-visible,.am-stat:focus-visible{outline:3px solid rgba(29,63,147,.3);outline-offset:2px}

.am-empty{padding:56px 20px;text-align:center;color:#64748b}
.am-empty i{display:inline-flex;width:72px;height:72px;border-radius:50%;align-items:center;justify-content:center;background:#eef3fc;color:#1d3f93;font-size:34px;margin-bottom:12px;box-shadow:0 0 0 6px #fdf3d6}
.am-empty h3{margin:0 0 6px;font-size:16px;color:#0c1f4a}
.am-empty p{margin:0;font-size:13.5px}
.am-foot{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:12px 16px;font-size:12.5px;color:#64748b;background:#fbfcfe;border-top:1px solid #eef2f7}
.am-pages{display:flex;gap:4px;flex-wrap:wrap}
.am-pages a,.am-pages span{min-width:32px;height:32px;padding:0 8px;display:inline-flex;align-items:center;justify-content:center;border-radius:8px;border:1px solid #e2e8f0;background:#fff;color:#475569;font-size:13px;font-weight:600;text-decoration:none}
.am-pages a:hover{border-color:#c7d6f3;color:#1d3f93;background:#eef3fc}
.am-pages .active{background:linear-gradient(135deg,#0c1f4a,#1d3f93);color:#fff;border-color:transparent}
.am-pages .disabled{opacity:.4}
.am-pages .gap{border:none;background:none}
.am-error{display:flex;gap:10px;align-items:center;padding:12px 16px;margin-bottom:16px;border-radius:12px;background:#fef2f2;color:#b91c1c;border:1px solid #fecaca;font-size:14px}

/* details window */
.am-overlay{position:fixed;inset:0;z-index:1000;display:none;align-items:center;justify-content:center;padding:20px;background:rgba(12,31,74,.55);backdrop-filter:blur(3px)}
.am-overlay.open{display:flex}
.am-modal{width:100%;max-width:640px;max-height:calc(100vh - 40px);overflow:auto;background:#fff;border-radius:20px;box-shadow:0 25px 50px -12px rgba(29,63,147,.4);border-top:4px solid #f0b429}
.am-mhead{display:flex;align-items:center;gap:12px;padding:18px 22px;border-bottom:1px solid #eef2f7}
.am-mhead h3{margin:0;font-size:17px;color:#0c1f4a}
.am-mhead p{margin:2px 0 0;font-size:12.5px;color:#64748b}
.am-x{margin-left:auto;width:34px;height:34px;border-radius:9px;border:none;background:#f1f5f9;color:#475569;font-size:18px;cursor:pointer}
.am-x:hover{background:#fef2f2;color:#b91c1c}
.am-mbody{padding:20px 22px;display:grid;gap:16px}
.am-mbody h4{margin:0 0 6px;font-size:11.5px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#b98512}
.am-mbody p{margin:0;font-size:14px;line-height:1.65;color:#334155;white-space:pre-line;overflow-wrap:anywhere}
.am-mbody p.is-empty{color:#94a3b8;font-style:italic}
.am-mmeta{display:flex;gap:16px;flex-wrap:wrap;align-items:center}
.am-mfoot{display:flex;justify-content:flex-end;gap:8px;padding:14px 22px;border-top:1px solid #eef2f7;background:#f8fafd}

@media (max-width:900px){.am-stats{grid-template-columns:repeat(2,minmax(0,1fr))}}

/* Same blue as the public website and the portals: #2f62c9 → #1d3f93, gold #f0b429 */
.am-head-right{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.am-page .pp-head-title::after{width:120px;background:linear-gradient(90deg,#1d3f93,#2f62c9 60%,#f0b429)}
.am-btn.is-primary,.am-pages .active{background:linear-gradient(160deg,#2f62c9,#1d3f93);border-radius:999px;box-shadow:0 8px 18px -10px rgba(29,63,147,.8)}
.am-btn.is-primary:hover{background:linear-gradient(160deg,#3a70d8,#1d3f93);color:#fff}
.am-btn.is-primary i{color:#f0b429}
.am-pages .active{border-radius:8px}
.am-stat{border-color:#d3ddef;border-radius:16px;position:relative;overflow:hidden;animation:amIn .4s ease both}
.am-stat::before{content:"";position:absolute;left:0;right:0;top:0;height:3px;background:linear-gradient(90deg,#1d3f93,#2f62c9 55%,#f0b429)}
.am-stat:nth-child(2){animation-delay:.05s}.am-stat:nth-child(3){animation-delay:.1s}.am-stat:nth-child(4){animation-delay:.15s}
.am-stat:hover{transform:translateY(-3px);border-color:#b9c9ea;box-shadow:0 16px 30px -20px rgba(29,63,147,.55)}
.am-stat > i.t-all{background:linear-gradient(160deg,#2f62c9,#1d3f93);color:#f0b429}
.am-card{border-color:#d3ddef;border-radius:18px}
.am-table th{background:#eef3fb;color:#1d3f93}
.am-table tbody tr{transition:background .15s}
.am-table tbody tr:hover{background:#f4f7fd}
.am-avatar{background:linear-gradient(160deg,#2f62c9,#1d3f93)}
.am-bar i{position:relative;overflow:hidden}
.am-bar i::after{content:"";position:absolute;inset:0;width:40%;background:linear-gradient(90deg,transparent,rgba(255,255,255,.55),transparent);animation:amShine 2.6s ease-in-out infinite}
.am-role{background:#eef3fb;border:1px solid #d3ddef}
@keyframes amIn{from{opacity:0;translate:0 8px}to{opacity:1;translate:0 0}}
@keyframes amShine{0%{transform:translateX(-120%)}100%{transform:translateX(320%)}}
@media (prefers-reduced-motion:reduce){.am-stat,.am-bar i::after{animation:none}.am-stat:hover{transform:none}}
</style>

<div class="content am-page">
    <header class="pp-head">
        <div>
            <h2 class="pp-head-title"><?= h($AM_TITLE) ?></h2>
            <p class="pp-head-sub"><?= h($roleDescription) ?></p>
        </div>
        <div class="am-head-right">
        <?php if ($canDownloadNarrative): ?>
            <a class="am-btn is-primary" href="report_download.php?type=narrative" target="_blank" rel="noopener"><i class="ti ti-file-download"></i> Narrative report</a>
        <?php endif; ?>
        <span class="am-role"><i class="ti ti-shield-check"></i> <?= h(['bor_secretary' => 'BOR Secretary', 'ovplia_staff' => 'OVPLIA Staff'][$role] ?? ucwords(str_replace('_', ' ', $role))) ?>
            <?php if ($isReadOnly): ?><span class="ro">Read-only</span><?php endif; ?></span>
        </div>
    </header>

    <?php if ($loadError): ?>
        <div class="am-error" role="alert"><i class="ti ti-alert-circle"></i> <?= h($loadError) ?></div>
    <?php endif; ?>

    <div class="am-stats">
        <a class="am-stat<?= $stFilter === '' ? ' active' : '' ?>" href="<?= h($amUrl(['st' => '', 'p' => ''])) ?>"><i class="ti ti-list-details t-all"></i><div><b><?= (int)$stats['total'] ?></b><span>Total records</span></div></a>
        <?php foreach ($statusInfo as $key => [$label, $icon]): ?>
            <a class="am-stat<?= $stFilter === $key ? ' active' : '' ?>" href="<?= h($amUrl(['st' => $key, 'p' => ''])) ?>"><i class="ti <?= h($icon) ?> t-<?= h($key) ?>"></i><div><b><?= (int)$stats[$key] ?></b><span><?= h($label) ?></span></div></a>
        <?php endforeach; ?>
    </div>

    <div class="am-card">
        <form class="am-toolbar" method="get">
            <?php foreach ($_GET as $k => $v): if (in_array($k, ['q', 'p'], true) || !is_scalar($v)) continue; ?>
                <input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>">
            <?php endforeach; ?>
            <div class="am-search">
                <i class="ti ti-search"></i>
                <input type="search" name="q" value="<?= h($q) ?>" placeholder="<?= $isApplicant ? 'Search your reports' : 'Search by name or report' ?>" aria-label="Search">
            </div>
            <button type="submit" class="am-btn is-primary"><i class="ti ti-search"></i> Search</button>
            <?php if ($q !== '' || $stFilter !== ''): ?>
                <a class="am-chip" href="<?= h($amUrl(['q' => '', 'st' => '', 'p' => ''])) ?>"><i class="ti ti-x"></i> Clear filters</a>
            <?php endif; ?>
        </form>

        <?php if ($activities): ?>
        <div class="am-table-wrap">
            <table class="am-table">
                <thead>
                    <tr>
                        <?php if (!$isApplicant): ?><th>Applicant</th><?php endif; ?>
                        <th>Week</th>
                        <th>Report / Proposal</th>
                        <th>Feedback / Review</th>
                        <th>Progress</th>
                        <th>Status</th>
                        <th style="width:1%">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($activities as $a):
                    $status = $a['computed_status'];
                    $created = !empty($a['created_at']) ? strtotime((string)$a['created_at']) : 0;
                    $detail = [
                        'name' => $a['display_name'], 'week' => $a['week_number'] ?? '',
                        'report' => (string)($a['report'] ?? ''), 'feedback' => (string)($a['supervisor_feedback'] ?? ''),
                        'progress' => $a['progress'], 'status' => $statusInfo[$status][0],
                        'date' => $created ? date('M j, Y g:i A', $created) : '',
                    ];
                ?>
                    <tr>
                        <?php if (!$isApplicant): ?>
                        <td>
                            <div class="am-person">
                                <span class="am-avatar"><?= h($a['initials']) ?></span>
                                <div><b><?= h($a['display_name']) ?></b><?php if (!empty($a['account_type'])): ?><small><?= h($a['account_type']) ?></small><?php endif; ?></div>
                            </div>
                        </td>
                        <?php endif; ?>
                        <td><span class="am-week"><small>Week</small><b><?= h($a['week_number'] ?? '—') ?></b></span></td>
                        <td>
                            <div class="am-text<?= trim((string)($a['report'] ?? '')) === '' ? ' is-empty' : '' ?>"><?= h(trim((string)($a['report'] ?? '')) ?: 'No report yet') ?></div>
                            <?php if ($created): ?><span class="am-date">Submitted <?= h(date('M j, Y', $created)) ?></span><?php endif; ?>
                        </td>
                        <td><div class="am-text<?= trim((string)($a['supervisor_feedback'] ?? '')) === '' ? ' is-empty' : '' ?>"><?= h(trim((string)($a['supervisor_feedback'] ?? '')) ?: 'No feedback yet') ?></div></td>
                        <td>
                            <div class="am-progress">
                                <div class="am-bar is-<?= h($status) ?>" role="progressbar" aria-valuenow="<?= (int)$a['progress'] ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Progress"><i style="width:<?= (int)$a['progress'] ?>%"></i></div>
                                <small><?= (int)$a['progress'] ?>%</small>
                            </div>
                        </td>
                        <td><span class="am-badge is-<?= h($status) ?>"><?= h($statusInfo[$status][0]) ?></span></td>
                        <td>
                            <div class="am-actions">
                                <button type="button" class="am-icon view" title="View details" aria-label="View details"
                                        onclick='amOpen(<?= json_encode($detail, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>)'><i class="ti ti-eye"></i></button>
                                <?php if ($canEditStatus): ?>
                                    <a class="am-icon edit" href="update_status.php?id=<?= (int)$a['id'] ?>" title="Update status / feedback" aria-label="Update status / feedback"><i class="ti ti-pencil"></i></a>
                                <?php endif; ?>
                                <?php if ($canDelete): ?>
                                    <a class="am-icon del" href="delete_activity.php?id=<?= (int)$a['id'] ?>" title="Delete (Super Admin only)" aria-label="Delete"
                                       onclick="return confirm('Delete this record permanently?');"><i class="ti ti-trash"></i></a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
            <div class="am-empty">
                <i class="ti ti-<?= ($q !== '' || $stFilter !== '') ? 'search' : 'clipboard-list' ?>"></i>
                <h3><?= ($q !== '' || $stFilter !== '') ? 'No records match your filters' : 'No activity records yet' ?></h3>
                <p><?= ($q !== '' || $stFilter !== '') ? 'Try another search word or status.' : 'Weekly reports submitted by participants will appear here.' ?></p>
            </div>
        <?php endif; ?>

        <div class="am-foot">
            <span>
                <?php if ($totalRecords):
                    $from = ($pageNo - 1) * $perPage + 1; $to = min($pageNo * $perPage, $totalRecords); ?>
                    Showing <?= $from ?>–<?= $to ?> of <?= $totalRecords ?> record<?= $totalRecords === 1 ? '' : 's' ?>
                <?php else: ?>No records<?php endif; ?>
            </span>
            <?php if ($totalPages > 1): ?>
            <nav class="am-pages" aria-label="Pages">
                <?php if ($pageNo > 1): ?><a href="<?= h($amUrl(['p' => $pageNo - 1])) ?>" aria-label="Previous page">&lsaquo;</a><?php else: ?><span class="disabled">&lsaquo;</span><?php endif; ?>
                <?php
                $shown = array_unique(array_filter([1, $pageNo - 1, $pageNo, $pageNo + 1, $totalPages], static fn($n) => $n >= 1 && $n <= $totalPages));
                sort($shown); $prev = 0;
                foreach ($shown as $n):
                    if ($n - $prev > 1): ?><span class="gap">…</span><?php endif;
                    if ($n === $pageNo): ?><span class="active" aria-current="page"><?= $n ?></span><?php else: ?><a href="<?= h($amUrl(['p' => $n])) ?>"><?= $n ?></a><?php endif;
                    $prev = $n;
                endforeach; ?>
                <?php if ($pageNo < $totalPages): ?><a href="<?= h($amUrl(['p' => $pageNo + 1])) ?>" aria-label="Next page">&rsaquo;</a><?php else: ?><span class="disabled">&rsaquo;</span><?php endif; ?>
            </nav>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Details window -->
<div class="am-overlay" id="amOverlay">
    <div class="am-modal" role="dialog" aria-modal="true" aria-labelledby="amTitle">
        <div class="am-mhead">
            <span class="am-avatar" id="amAvatar"></span>
            <div><h3 id="amTitle"></h3><p id="amSub"></p></div>
            <button type="button" class="am-x" id="amClose" aria-label="Close">&times;</button>
        </div>
        <div class="am-mbody">
            <div class="am-mmeta">
                <span class="am-badge" id="amBadge"></span>
                <div class="am-progress" style="flex:1;max-width:260px"><div class="am-bar" id="amBar"><i></i></div><small id="amPct"></small></div>
            </div>
            <div><h4>Report / Proposal</h4><p id="amReport"></p></div>
            <div><h4>Feedback / Review</h4><p id="amFeedback"></p></div>
        </div>
        <div class="am-mfoot"><button type="button" class="am-btn" id="amClose2">Close</button></div>
    </div>
</div>

<script>
(function () {
    const $ = id => document.getElementById(id);
    const overlay = $('amOverlay');
    let last = null;
    const cls = { Ongoing: 'ongoing', Completed: 'completed', Delayed: 'delayed' };
    window.amOpen = d => {
        last = document.activeElement;
        $('amAvatar').textContent = d.name.split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase() || '?';
        $('amTitle').textContent = d.name + (d.week !== '' ? ' · Week ' + d.week : '');
        $('amSub').textContent = d.date ? 'Submitted ' + d.date : '';
        $('amBadge').className = 'am-badge is-' + cls[d.status];
        $('amBadge').textContent = d.status;
        $('amBar').className = 'am-bar is-' + cls[d.status];
        $('amBar').firstElementChild.style.width = d.progress + '%';
        $('amPct').textContent = d.progress + '% complete';
        const set = (id, text, empty) => { $(id).textContent = text.trim() || empty; $(id).classList.toggle('is-empty', !text.trim()); };
        set('amReport', d.report, 'No report submitted yet.');
        set('amFeedback', d.feedback, 'No feedback yet.');
        overlay.classList.add('open');
        document.body.style.overflow = 'hidden';
        $('amClose').focus();
    };
    const close = () => { overlay.classList.remove('open'); document.body.style.overflow = ''; if (last) last.focus(); };
    $('amClose').onclick = close; $('amClose2').onclick = close;
    overlay.addEventListener('click', e => { if (e.target === overlay) close(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && overlay.classList.contains('open')) close(); });
})();
</script>