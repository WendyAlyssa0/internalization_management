<?php
/**
 * admin/activity_reports.php: Post-program (sidebar: Student Mobility > Post-program)
 *
 * One reporting flow per participant mobility:
 *   During the program  - the participant sends a weekly activity report (user/post_program.php);
 *                         the office reads it here and replies.
 *   After the program   - the participant submits the final post-program reports; this page
 *                         reviews (opens, approves, rejects) them here. Approving every item
 *                         completes the program (ppSyncCompletion in document_approve.php).
 */
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/application_workflow.php';
require_once __DIR__ . '/../config/post_program.php';
require_once __DIR__ . '/../config/activity_reports.php';
require_once __DIR__ . '/../config/notify.php';
require_once __DIR__ . '/role_helpers.php';

if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['user_id'])) { header('Location: ../public/login.php'); exit(); }
date_default_timezone_set('Asia/Manila');

if (!function_exists('h')) {
    function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}

/* ---------- Roles ----------
   Login saves "super admin" with a space; the rest of the portal uses short names. */
$role = str_replace([' ', '-'], '_', strtolower(trim((string)($_SESSION['user_role'] ?? $_SESSION['role'] ?? ''))));
$role = ['administrator' => 'admin', 'superadmin' => 'super_admin', 'coordinator' => 'campus_coordinator',
         'approver' => 'approving_official'][$role] ?? $role;
$staffRoles = ['super_admin', 'admin', 'campus_coordinator', 'ovplia_staff', 'approving_official', 'bor_secretary'];
if (!in_array($role, $staffRoles, true)) {
    echo '<div style="padding:12px 16px;margin:16px 0;border-radius:12px;background:#fef2f2;color:#b91c1c;border:1px solid #fecaca;">You do not have access to Post-program.</div>';
    return;
}
$canReply = in_array($role, ['super_admin', 'admin', 'campus_coordinator', 'ovplia_staff'], true);
$staffId  = (int)$_SESSION['user_id'];
/* Same rule as document_approve.php / document_reject.php */
$canReview = isApprover() || isAdmin() || isSuperAdmin();

if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['csrf_token'];

$pdo   = db();
$ready = arReady($pdo);
$ppOn  = ppReady($pdo);
$notice = ''; $noticeType = '';

/* ---------- Reply to a weekly report ---------- */
if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ar_action'] ?? '') === 'reply') {
    $rid  = (int)($_POST['report_id'] ?? 0);
    $text = trim((string)($_POST['feedback'] ?? ''));
    $stat = in_array($_POST['status'] ?? '', ['ongoing', 'completed', 'delayed'], true) ? $_POST['status'] : 'ongoing';
    if (!$canReply) {
        $notice = 'Your role can read weekly reports but not reply to them.'; $noticeType = 'error';
    } elseif (!hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        $notice = 'Your session expired. Please refresh the page and try again.'; $noticeType = 'error';
    } elseif ($text === '' || mb_strlen($text) > 3000) {
        $notice = 'Write a reply of up to 3,000 characters.'; $noticeType = 'error';
    } else {
        try {
            $st = $pdo->prepare("SELECT * FROM activity_monitoring WHERE id = ?");
            $st->execute([$rid]);
            $rep = $st->fetch(PDO::FETCH_ASSOC);
            if (!$rep) throw new RuntimeException('not found');
            $first = trim((string)$rep['supervisor_feedback']) === '';
            $pdo->prepare("UPDATE activity_monitoring SET supervisor_feedback = ?, status = ?, feedback_at = NOW(), feedback_by = ? WHERE id = ?")
                ->execute([$text, $stat, $staffId, $rid]);
            $owner = (int)($rep['application_id'] ?: $rep['inbound_id']);
            notifyUser($pdo, (int)$rep['student_id'], 'system',
                $first ? 'Reply to your weekly report' : 'Updated reply to your weekly report',
                'The Internationalization Office replied to your week ' . (int)$rep['week_number'] . ' activity report.',
                '?page=post_program&application=' . $owner . '#weekly-reports');
            $notice = 'Reply saved'; $noticeType = 'saved';
        } catch (Throwable $e) {
            error_log('activity reply: ' . $e->getMessage());
            $notice = 'The reply could not be saved. Please try again.'; $noticeType = 'error';
        }
    }
}

/* ---------- Participants who are reporting ----------
   Outbound / applied: application traveling or completed, or approved with the program started.
   Inbound: a portal account and an arrival date that has come. Anyone with weekly reports is listed too. */
$rows = [];
$loadError = '';
if ($ready) {
    try {
        $withReports = "SELECT 1 FROM activity_monitoring x WHERE x.application_id = a.id";
        $apps = $pdo->query("
            SELECT a.id, a.applicant_id AS user_id, a.status, COALESCE(NULLIF(a.mobility_type,''), 'Outbound') AS mobility,
                   p.program_name, p.start_date, p.end_date, u.first_name, u.last_name, u.email
            FROM applications a
            JOIN users u ON u.id = a.applicant_id
            LEFT JOIN programs p ON p.id = a.program_id
            WHERE LOWER(TRIM(a.status)) IN ('traveling', 'completed')
               OR (LOWER(TRIM(a.status)) = 'approved' AND p.start_date IS NOT NULL AND p.start_date <= CURDATE())
               OR EXISTS ($withReports)
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($apps as $a) {
            $a['inbound'] = false;
            $a['done'] = wfNormalize($a['status']) === 'completed';
            $rows[] = $a;
        }
        $inb = $pdo->query("
            SELECT i.id, i.user_id, i.status, 'Inbound' AS mobility, p.program_name,
                   i.arrival_date AS start_date, i.departure_date AS end_date,
                   COALESCE(NULLIF(u.first_name,''), i.first_name) AS first_name,
                   COALESCE(NULLIF(u.last_name,''), i.last_name) AS last_name, u.email
            FROM inbound_participants i
            JOIN users u ON u.id = i.user_id
            LEFT JOIN programs p ON p.id = i.program_id
            WHERE (i.arrival_date IS NOT NULL AND i.arrival_date <= CURDATE())
               OR i.arrived_at IS NOT NULL
               OR EXISTS (SELECT 1 FROM activity_monitoring x WHERE x.inbound_id = i.id)
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($inb as $a) {
            $a['inbound'] = true;
            $a['done'] = strtolower((string)$a['status']) === 'completed'
                      || (!empty($a['end_date']) && $a['end_date'] < date('Y-m-d'));
            $a['program_name'] = $a['program_name'] ?: 'PSU program';
            $rows[] = $a;
        }

        foreach ($rows as &$r) {
            $r['weekly']   = arReports($pdo, (int)$r['user_id'], (int)$r['id'], $r['inbound']);
            $r['waiting']  = count(array_filter($r['weekly'], static fn($w) => trim((string)$w['supervisor_feedback']) === ''));
            $r['followup'] = count(array_filter($r['weekly'], static fn($w) => arStatus($w)[0] === 'followup'));
            $r['week']     = arWeekOf($r['start_date']);
            $r['weeks']    = ($r['start_date'] && $r['end_date'])
                ? max(1, (int)ceil((strtotime($r['end_date']) - strtotime($r['start_date']) + 86400) / (7 * 86400))) : null;
            if ($r['weeks'] && $r['week'] > $r['weeks']) $r['week'] = $r['weeks'];
            $r['missing']  = $r['done'] ? 0 : max(0, $r['week'] - count($r['weekly']));
            // final post-program items
            $r['final'] = []; $r['finalDone'] = 0;
            $subs = $ppOn ? ppSubmissions($pdo, (int)$r['id'], (int)$r['user_id'], $r['inbound']) : [];
            foreach (ppItems($r['inbound']) as $key => $item) {
                $st = ppItemStatus($subs[$key] ?? [], false);
                $r['final'][$key] = ['label' => $item['label'], 'icon' => $item['icon'], 'state' => $st[0], 'files' => $subs[$key] ?? []];
                if ($st[0] === 'approved') $r['finalDone']++;
            }
            $r['finalAll']     = count($r['final']);
            $r['finalPending'] = count(array_filter($r['final'], static fn($f) => $f['state'] === 'submitted'));
        }
        unset($r);
    } catch (Throwable $e) {
        error_log('activity reports: ' . $e->getMessage());
        $loadError = 'Activity reports could not be loaded right now.';
    }
}

/* ---------- Stats (before filters) ---------- */
$stats = [
    'participants' => count($rows),
    'reports'      => array_sum(array_map(static fn($r) => count($r['weekly']), $rows)),
    'waiting'      => array_sum(array_column($rows, 'waiting')),
    'finalDone'    => count(array_filter($rows, static fn($r) => $r['finalAll'] && $r['finalDone'] === $r['finalAll'])),
    'toReview'     => array_sum(array_column($rows, 'finalPending')),
    'replyRows'    => count(array_filter($rows, static fn($r) => $r['waiting'] > 0)),
    'reviewRows'   => count(array_filter($rows, static fn($r) => $r['finalPending'] > 0)),
];
$programNames = array_values(array_unique(array_filter(array_column($rows, 'program_name'))));
sort($programNames);

/* ---------- Filters (same order as Applications: tabs, then filter bar, then search) ---------- */
$q     = trim((string)($_GET['q'] ?? ''));
$view  = in_array($_GET['view'] ?? '', ['reply', 'review', 'completed'], true) ? $_GET['view'] : 'all';
$show  = in_array($_GET['show'] ?? '', ['behind', 'during', 'after'], true) ? $_GET['show'] : '';
$type  = in_array($_GET['type'] ?? '', ['outbound', 'inbound'], true) ? $_GET['type'] : '';
$progF = trim((string)($_GET['program'] ?? ''));
$rows = array_values(array_filter($rows, static function ($r) use ($q, $view, $show, $type, $progF) {
    if ($q !== '' && stripos($r['first_name'] . ' ' . $r['last_name'] . ' ' . $r['email'] . ' ' . $r['program_name'], $q) === false) return false;
    if ($type === 'inbound' && !$r['inbound']) return false;
    if ($type === 'outbound' && $r['inbound']) return false;
    if ($progF !== '' && $r['program_name'] !== $progF) return false;
    if ($show === 'behind' && $r['missing'] < 1) return false;
    if ($show === 'during' && $r['done']) return false;
    if ($show === 'after' && !$r['done']) return false;
    return match ($view) {
        'reply'     => $r['waiting'] > 0,
        'review'    => $r['finalPending'] > 0,
        'completed' => $r['finalAll'] && $r['finalDone'] === $r['finalAll'],
        default     => true,
    };
}));
// something to do first (files to review, reports to reply to), then most recent program start
usort($rows, static fn($a, $b) => [$b['finalPending'] + $b['waiting'] > 0, $b['start_date']] <=> [$a['finalPending'] + $a['waiting'] > 0, $a['start_date']]);

$perPage = 6;
$total   = count($rows);
$pages   = max(1, (int)ceil($total / $perPage));
$pageNo  = min(max(1, (int)($_GET['p'] ?? 1)), $pages);
$rows    = array_slice($rows, ($pageNo - 1) * $perPage, $perPage);
$openKey = preg_replace('/[^ai0-9]/', '', (string)($_GET['open'] ?? ($_POST['row_key'] ?? '')));

$qs = static function (array $over = []) use ($q, $view, $show, $type, $progF, $pageNo): string {
    $p = array_filter(['page' => 'activity_reports', 'q' => $q, 'view' => $view === 'all' ? '' : $view, 'show' => $show,
                       'type' => $type, 'program' => $progF, 'p' => $pageNo > 1 ? $pageNo : ''], 'strlen');
    foreach ($over as $k => $v) { if ($v === '' || $v === null) unset($p[$k]); else $p[$k] = $v; }
    return '?' . http_build_query($p);
};
$fmt = static fn(?string $d): string => $d ? date('M d, Y', strtotime($d)) : '—';
$stateLabel  = ['missing' => 'Not submitted', 'attention' => 'Needs attention', 'submitted' => 'Pending review', 'approved' => 'Approved'];
$stateClass  = ['missing' => 'status-none', 'attention' => 'status-rejected', 'submitted' => 'status-pending', 'approved' => 'status-approved'];
$replyStatus = ['ongoing' => 'On track', 'completed' => 'Completed', 'delayed' => 'Needs follow-up'];
$weekClass   = ['waiting' => 'status-pending', 'ok' => 'status-approved', 'done' => 'status-approved', 'followup' => 'status-rejected'];
?>

<link rel="stylesheet" href="../asset/css/users.css">
<link rel="stylesheet" href="../asset/css/workflow_admin.css">

<style>
/* ============================================================
   Post-program: same design as Applications (users.css + workflow_admin.css,
   navy / blue / gold). Scoped to .apps-page and the two modals.
   ============================================================ */
.apps-page, #ppModal, #ppConfirm {
    --brand-900: #0c1f4a; --brand-800: #17306b; --blue-700: #1d3f93;
    --gold: #f0b429; --gold-deep: #b98512;
    --gradient-primary: linear-gradient(135deg, #2f62c9, #1d3f93);
    --gradient-primary-hover: linear-gradient(135deg, #2755b5, #17306b);
    --tint: #eef3fc; --focus-ring: rgba(29, 63, 147, .22);
    --line: #e2e8f0; --muted: #64748b; --soft: #475569;
}
.content.apps-page { margin: 0 !important; padding: 0 !important; min-height: 0 !important; }

/* Header */
.pp-head { display: flex; flex-direction: column; align-items: flex-start; gap: 12px; margin: 0 0 18px; }
.pp-head-title { font-family: var(--font, 'Oswald', sans-serif); font-size: 26px; font-weight: 600; line-height: 1.15; color: var(--brand-900); margin: 0; }
.pp-head-title::after { content: ''; display: block; width: 44px; height: 4px; border-radius: 4px; margin-top: 10px; background: linear-gradient(90deg, var(--gold), var(--gold-deep)); }
.pp-head-sub { margin: 0; max-width: 720px; font-size: 13.5px; line-height: 1.5; color: var(--muted); }

/* Review-flow strip */
.apps-page .review-hint { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 10px; margin: 0 0 18px; padding: 12px 16px; background: #fff; border: 1px solid var(--line); border-left: 4px solid var(--gold); border-radius: 12px; box-shadow: 0 1px 2px rgba(12,31,74,.06); font-size: .82rem; color: var(--soft); }
.apps-page .review-hint .rh-step { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 9999px; background: var(--tint); color: var(--blue-700); font-weight: 500; }
.apps-page .review-hint .rh-sep { font-size: .65rem; color: #cbd5e1; }

/* Toolbar: search + tabs */
.apps-page .toolbar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 14px; }
.apps-page .search-wrap { flex: 1; min-width: 250px; max-width: 460px; }
.apps-page .search-wrap:focus-within { border-color: var(--blue-700); box-shadow: 0 0 0 3px var(--focus-ring); }
.apps-page .tabs { display: flex; gap: 4px; background: #fff; border: 1px solid var(--line); border-radius: 9999px; padding: 4px; box-shadow: 0 1px 2px rgba(12,31,74,.06); flex-wrap: wrap; }
.apps-page .tabs a { text-decoration: none; font-size: .875rem; font-weight: 500; color: var(--soft); padding: 6px 18px; border-radius: 9999px; transition: background .2s, color .2s; display: inline-flex; align-items: center; gap: 6px; }
.apps-page .tabs a:hover:not(.active) { background: var(--tint); color: var(--blue-700); }
.apps-page .tabs a.active { background: var(--gradient-primary); color: #fff; box-shadow: 0 4px 10px -4px rgba(29,63,147,.5); }
.apps-page .tabs .tab-count { min-width: 18px; height: 18px; padding: 0 5px; border-radius: 999px; background: #fdf6e3; color: var(--gold-deep); font-size: .7rem; font-weight: 700; display: inline-grid; place-items: center; }
.apps-page .tabs a.active .tab-count { background: rgba(255,255,255,.2); color: #fff; }

/* Filter bar */
.apps-page .filter-bar { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)) auto; gap: 12px; align-items: center; margin-bottom: 20px; padding: 14px 16px; background: #fff; border: 1px solid var(--line); border-top: 3px solid var(--gold); border-radius: 16px; box-shadow: 0 1px 2px rgba(12,31,74,.06); }
.apps-page .filter-bar select { width: 100%; min-width: 0; padding: 9px 34px 9px 12px; font-size: .875rem; font-family: inherit; color: #0f172a; border: 1px solid var(--line); border-radius: 12px; background-color: #f7f9fc; cursor: pointer; appearance: none; -webkit-appearance: none;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%23475569' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E");
    background-repeat: no-repeat; background-position: right 12px center; transition: border-color .2s, box-shadow .2s, background-color .2s; }
.apps-page .filter-bar select:focus { outline: none; background-color: #fff; border-color: var(--blue-700); box-shadow: 0 0 0 3px var(--focus-ring); }
.apps-page .filter-bar button { height: 40px; padding: 0 18px; border-radius: 12px; border: none; background: var(--gradient-primary); color: #fff; font-weight: 600; font-size: .875rem; font-family: inherit; cursor: pointer; display: inline-flex; align-items: center; gap: 7px; white-space: nowrap; box-shadow: 0 6px 14px -6px rgba(29,63,147,.45); transition: background .2s, transform .2s; }
.apps-page .filter-bar button:hover { background: var(--gradient-primary-hover); transform: translateY(-1px); }

/* Table */
.apps-page .table-card thead { border-bottom: 2px solid var(--gold); }
.apps-page .table-card thead th { color: var(--brand-800); }
.apps-page .table-card tbody tr:hover { background: var(--tint); }
.apps-page .cell-person { font-weight: 600; color: var(--brand-900); }
.apps-page .user-avatar { background: linear-gradient(135deg, var(--blue-700), var(--brand-900)); color: #fff; border: 2px solid var(--gold); }
.apps-page .cell-stack { display: flex; flex-direction: column; gap: 4px; align-items: flex-start; }
.apps-page .cell-note { font-size: .76rem; color: var(--muted); }

/* Status badges */
.status-badge.status-submitted, .status-badge.status-pending { background: var(--tint, #eef3fc); color: var(--blue-700, #1d3f93); }
.status-badge.status-pending { background: #fdf6e3; color: #92400e; }
.status-badge.status-approved { background: #dcfce7; color: #15803d; }
.status-badge.status-rejected { background: #fef2f2; color: #b91c1c; }
.status-badge.status-none { background: #f1f5f9; color: #64748b; }
.apps-page .status-badge, #ppModal .status-badge { text-transform: none; }

/* Actions */
.apps-page .actions-cell { width: 1%; white-space: nowrap; }
.apps-page .actions { display: flex; flex-wrap: nowrap; align-items: center; gap: 6px; }
.apps-page .action-btn { width: 34px; height: 34px; padding: 0; flex-shrink: 0; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; border: 1px solid var(--line); background: #fff; color: var(--muted); font-size: .85rem; line-height: 1; cursor: pointer; transition: background .15s, color .15s, border-color .15s; }
.apps-page .action-btn i { pointer-events: none; }
.apps-page .view-btn:hover { background: var(--tint); color: var(--blue-700); border-color: #c7d6f3; }
.apps-page .review-link { display: inline-flex; align-items: center; gap: 6px; height: 34px; padding: 0 12px; border-radius: 8px; background: #fdf6e3; color: var(--gold-deep); border: 1px solid #f6dd9f; font-size: .78rem; font-weight: 600; text-decoration: none; white-space: nowrap; cursor: pointer; font-family: inherit; transition: background .15s; }
.apps-page .review-link:hover { background: #fbe7b0; }

/* Pagination */
.apps-page .pages a.active { background: var(--gradient-primary); color: #fff; border-color: var(--blue-700); }

/* Details modal */
#ppModal .modal-box { max-width: 880px; }
#ppModal .modal-header h3, #ppConfirm .modal-header h3 { color: var(--brand-900); }
#ppModal .form-section-title { color: var(--brand-800); border-bottom: 2px solid var(--gold); padding-bottom: 6px; display: flex; align-items: center; gap: 8px; }
#ppModal .pp-week, #ppModal .pp-item { border: 1px solid var(--line); border-radius: 12px; padding: 12px 14px; margin-bottom: 10px; background: #fbfcfe; }
#ppModal .pp-week-head, #ppModal .pp-item-head { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
#ppModal .pp-week-head strong, #ppModal .pp-item-head strong { color: var(--brand-900); }
#ppModal .pp-week-head small { color: var(--muted); }
#ppModal .pp-week-head .status-badge, #ppModal .pp-item-head .status-badge { margin-left: auto; }
#ppModal .pp-text { margin: 8px 0 0; color: #334155; font-size: .88rem; line-height: 1.6; white-space: pre-line; overflow-wrap: anywhere; }
#ppModal .pp-narr { max-height: 160px; overflow: auto; padding: 10px 12px; margin-top: 8px; background: #fff; border: 1px solid var(--line); border-radius: 10px; }
#ppModal .pp-reply { margin-top: 10px; display: grid; gap: 8px; }
#ppModal .pp-reply label { font-size: .76rem; font-weight: 600; color: var(--soft); }
#ppModal .pp-reply textarea { width: 100%; min-height: 70px; padding: 10px 12px; border: 1px solid var(--line); border-radius: 10px; font: inherit; font-size: .86rem; resize: vertical; box-sizing: border-box; }
#ppModal .pp-reply textarea:focus, #ppConfirm textarea:focus { outline: none; border-color: var(--blue-700); box-shadow: 0 0 0 3px var(--focus-ring); }
#ppModal .pp-reply-foot { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
#ppModal .pp-reply select { padding: 9px 10px; border: 1px solid var(--line); border-radius: 10px; font: inherit; font-size: .84rem; background: #fff; }
#ppModal .pp-given { margin-top: 10px; padding: 10px 12px; border-radius: 10px; background: #fff; border: 1px solid var(--line); font-size: .85rem; color: #334155; }
#ppModal .pp-file { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin-top: 8px; padding: 8px 10px; background: #fff; border: 1px solid var(--line); border-radius: 10px; font-size: .82rem; }
#ppModal .pp-file > a { color: var(--blue-700); font-weight: 600; text-decoration: none; flex: 1 1 160px; overflow-wrap: anywhere; }
#ppModal .pp-file > a:hover { text-decoration: underline; }
#ppModal .pp-file small { color: var(--muted); }
#ppModal .pp-file-act { display: inline-flex; gap: 6px; margin-left: auto; }
#ppModal .pp-file-act button { display: inline-flex; align-items: center; gap: 5px; height: 30px; padding: 0 10px; border-radius: 8px; border: 1px solid var(--line); background: #fff; color: var(--muted); font: inherit; font-size: .78rem; font-weight: 600; cursor: pointer; }
#ppModal .pp-file-act .ok:hover { background: #dcfce7; color: #15803d; border-color: #bbf7d0; }
#ppModal .pp-file-act .no:hover { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
#ppModal .pp-remark { flex-basis: 100%; color: #b91c1c; font-size: .78rem; }
#ppModal .pp-empty { color: var(--muted); font-size: .86rem; margin: 0 0 10px; }
#ppModal .pp-btn { display: inline-flex; align-items: center; gap: 7px; height: 38px; padding: 0 16px; border-radius: 10px; border: none; background: var(--gradient-primary); color: #fff; font: inherit; font-size: .84rem; font-weight: 600; cursor: pointer; }
#ppModal .pp-btn:hover { background: var(--gradient-primary-hover); }
#ppConfirm textarea { width: 100%; min-height: 80px; margin-top: 12px; padding: 10px 12px; border: 1px solid var(--line); border-radius: 10px; font: inherit; font-size: .86rem; box-sizing: border-box; }
#ppConfirm .btn-submit.is-success { background: #15803d; }
#ppConfirm .btn-submit.is-danger  { background: #b91c1c; }
#ppConfirm .btn-submit.is-success:hover { background: #166534; }
#ppConfirm .btn-submit.is-danger:hover  { background: #991b1b; }

/* Toast */
.toast { position: fixed; bottom: 28px; right: 28px; z-index: 2000; display: flex; align-items: center; gap: 10px; min-width: 260px; max-width: 380px; padding: 14px 20px; border-radius: 12px; border-left: 4px solid #f0b429; font-size: .875rem; font-weight: 500; color: #fff; box-shadow: 0 10px 15px -3px rgba(12,31,74,.12), 0 4px 6px -2px rgba(12,31,74,.06); transform: translateY(12px); opacity: 0; pointer-events: none; transition: opacity .25s ease, transform .25s ease; }
.toast--show { opacity: 1; transform: translateY(0); }
.toast--success { background: #0c1f4a; }
.toast--error   { background: #b91c1c; border-left-color: #fecaca; }

.apps-page .pp-alert { margin: 0 0 16px; padding: 12px 16px; border-radius: 12px; background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; font-size: .875rem; }

@media (max-width: 1100px) { .apps-page .filter-bar { grid-template-columns: repeat(2, minmax(0, 1fr)); } .apps-page .filter-bar button { grid-column: 1 / -1; justify-content: center; } }
@media (max-width: 640px) {
    .apps-page .filter-bar { grid-template-columns: 1fr; }
    .apps-page .toolbar { flex-direction: column; align-items: stretch; }
    .apps-page .search-wrap { max-width: none; }
    .apps-page .tabs { justify-content: center; }
}
</style>

<div class="content apps-page">
    <header class="pp-head">
        <h2 class="pp-head-title">Post-program Management</h2>
        <p class="pp-head-sub">Weekly activity reports during the program and the final reports after it, for every outbound and inbound participant.</p>
    </header>

    <div class="review-hint" role="note">
        <span class="rh-step"><i class="fa-solid fa-plane-departure" aria-hidden="true"></i> Program starts</span><i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-calendar-week" aria-hidden="true"></i> Weekly reports (office replies)</span><i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-file-arrow-up" aria-hidden="true"></i> Final reports submitted</span><i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-flag-checkered" aria-hidden="true"></i> All approved = program completed</span>
    </div>

    <?php if (!$ready): ?>
        <div class="pp-alert"><i class="fa-solid fa-database"></i> Weekly activity reports need a database update. Run <b>database/activity_reports.sql</b> in phpMyAdmin, then reload this page.</div>
    <?php elseif ($loadError): ?>
        <div class="pp-alert"><?= h($loadError) ?></div>
    <?php else: ?>
    <?php if ($noticeType === 'error'): ?><div class="pp-alert" role="alert"><?= h($notice) ?></div><?php endif; ?>

    <div class="toolbar">
        <div class="search-wrap">
            <i class="fa fa-search"></i>
            <input type="text" id="searchInput" name="q" form="filterForm" placeholder="Search by participant name / email / program" value="<?= h($q) ?>">
        </div>
        <div class="tabs">
            <?php foreach (['all' => ['All', 0], 'reply' => ['Reply', $stats['replyRows']], 'review' => ['Review', $stats['reviewRows']], 'completed' => ['Completed', 0]] as $tabKey => [$tabLabel, $tabCount]): ?>
                <a href="<?= h($qs(['view' => $tabKey === 'all' ? '' : $tabKey, 'p' => ''])) ?>" class="<?= $view === $tabKey ? 'active' : '' ?>"><?= $tabLabel ?><?php if ($tabCount): ?><span class="tab-count"><?= $tabCount ?></span><?php endif; ?></a>
            <?php endforeach; ?>
        </div>
    </div>

    <form method="GET" class="filter-bar" id="filterForm">
        <input type="hidden" name="page" value="activity_reports">
        <?php if ($view !== 'all'): ?><input type="hidden" name="view" value="<?= h($view) ?>"><?php endif; ?>
        <select name="type" aria-label="Mobility">
            <option value="">All Mobility Types</option>
            <option value="outbound" <?= $type === 'outbound' ? 'selected' : '' ?>>Outbound</option>
            <option value="inbound" <?= $type === 'inbound' ? 'selected' : '' ?>>Inbound</option>
        </select>
        <select name="program" aria-label="Program">
            <option value="">All Programs / Events</option>
            <?php foreach ($programNames as $pn): ?>
                <option value="<?= h($pn) ?>" <?= $progF === $pn ? 'selected' : '' ?>><?= h($pn) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="show" aria-label="Program stage">
            <option value="">All Stages</option>
            <option value="during" <?= $show === 'during' ? 'selected' : '' ?>>Program ongoing</option>
            <option value="after" <?= $show === 'after' ? 'selected' : '' ?>>Program ended</option>
            <option value="behind" <?= $show === 'behind' ? 'selected' : '' ?>>Missing weekly reports</option>
        </select>
        <button type="submit"><i class="fa fa-filter"></i> Filter</button>
    </form>

    <div class="table-card">
        <table>
            <thead>
                <tr>
                    <th>Participant</th>
                    <th>Program</th>
                    <th>Weekly Reports</th>
                    <th>Final Reports</th>
                    <th>Program Dates</th>
                    <th class="actions-cell">Actions</th>
                </tr>
            </thead>
            <tbody id="tableBody">
            <?php if ($rows): ?>
                <?php foreach ($rows as $r):
                    $key = ($r['inbound'] ? 'i' : 'a') . $r['id'];
                    $name = trim($r['first_name'] . ' ' . $r['last_name']) ?: 'Participant';
                    $initials = strtoupper(mb_substr((string)$r['first_name'], 0, 1) . mb_substr((string)$r['last_name'], 0, 1));
                    $todo = $r['waiting'] + $r['finalPending'];
                    $finalCls = ($r['finalAll'] && $r['finalDone'] === $r['finalAll']) ? 'status-approved' : ($r['finalPending'] ? 'status-pending' : 'status-none');
                ?>
                <tr>
                    <td>
                        <div class="user-name-cell">
                            <div class="user-avatar"><?= h($initials ?: '?') ?></div>
                            <div>
                                <div class="cell-person"><?= h($name) ?></div>
                                <div class="cell-sub"><?= h($r['email']) ?></div>
                            </div>
                        </div>
                    </td>
                    <td>
                        <div class="cell-stack">
                            <span><?= h($r['program_name'] ?: 'Program') ?></span>
                            <span class="status-badge status-submitted"><?= h(ucfirst(strtolower($r['mobility']))) ?></span>
                        </div>
                    </td>
                    <td>
                        <div class="cell-stack">
                            <span style="white-space:nowrap"><?= count($r['weekly']) ?> sent</span>
                            <?php if ($r['weeks']): ?><span class="cell-note" style="white-space:nowrap">Week <?= $r['week'] ?> of <?= $r['weeks'] ?></span><?php endif; ?>
                            <?php if ($r['waiting']): ?><span class="status-badge status-pending"><?= $r['waiting'] ?> to reply</span><?php endif; ?>
                            <?php if ($r['missing']): ?><span class="status-badge status-rejected"><?= $r['missing'] ?> missing</span><?php endif; ?>
                        </div>
                    </td>
                    <td>
                        <div class="cell-stack">
                            <span class="status-badge <?= $finalCls ?>"><?= $r['finalDone'] ?> of <?= $r['finalAll'] ?> approved</span>
                            <?php if ($r['finalPending']): ?><span class="cell-note"><?= $r['finalPending'] ?> to review</span><?php endif; ?>
                        </div>
                    </td>
                    <td>
                        <div class="cell-stack">
                            <span><?= h($fmt($r['start_date'])) ?> – <?= h($fmt($r['end_date'])) ?></span>
                            <span class="cell-note"><?= $r['done'] ? 'Program ended' : 'Ongoing' ?></span>
                        </div>
                    </td>
                    <td class="actions-cell">
                        <div class="actions">
                            <button type="button" class="action-btn view-btn" data-open="<?= h($key) ?>" title="View details" aria-label="View post-program of <?= h($name) ?>"><i class="fa fa-eye" aria-hidden="true"></i></button>
                            <?php if ($todo): ?>
                                <button type="button" class="review-link" data-open="<?= h($key) ?>" aria-label="Review post-program of <?= h($name) ?>"><i class="fa-solid fa-clipboard-check"></i> Review</button>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td colspan="6">
                        <div class="empty-state">
                            <div class="empty-state-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 22V4a1 1 0 0 1 1-1h9l1 2h5a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1h-6l-1-2H5"/></svg>
                            </div>
                            <h3>No participants found</h3>
                            <p><?= ($q !== '' || $view !== 'all' || $show !== '' || $type !== '' || $progF !== '') ? 'Try adjusting your search or filters.' : 'Participants appear here once their program starts.' ?></p>
                        </div>
                    </td>
                </tr>
            <?php endif; ?>
            </tbody>
        </table>

        <div class="pagination">
            <span>Showing <?= count($rows) ?> of <?= $total ?> participants</span>
            <div class="pages">
                <?php if ($pageNo > 1): ?>
                    <a class="page-arrow" href="<?= h($qs(['p' => $pageNo - 1])) ?>"><i class="fa fa-angle-left"></i></a>
                <?php else: ?>
                    <button class="page-arrow" disabled><i class="fa fa-angle-left"></i></button>
                <?php endif; ?>
                <?php for ($i = 1; $i <= $pages; $i++): ?>
                    <a href="<?= h($qs(['p' => $i > 1 ? $i : ''])) ?>" class="<?= $i === $pageNo ? 'active' : '' ?>"><?= $i ?></a>
                <?php endfor; ?>
                <?php if ($pageNo < $pages): ?>
                    <a class="page-arrow" href="<?= h($qs(['p' => $pageNo + 1])) ?>"><i class="fa fa-angle-right"></i></a>
                <?php else: ?>
                    <button class="page-arrow" disabled><i class="fa fa-angle-right"></i></button>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Details of each listed participant; the View modal shows one of them -->
    <?php foreach ($rows as $r):
        $key = ($r['inbound'] ? 'i' : 'a') . $r['id'];
        $name = trim($r['first_name'] . ' ' . $r['last_name']) ?: 'Participant'; ?>
        <template id="pp-detail-<?= h($key) ?>" data-name="<?= h($name) ?>" data-sub="<?= h(($r['program_name'] ?: 'Program') . ' · ' . ucfirst(strtolower($r['mobility'])) . ' · ' . $fmt($r['start_date']) . ' – ' . $fmt($r['end_date'])) ?>">
            <div class="form-section-title"><i class="fa-solid fa-calendar-week" aria-hidden="true"></i> During the program: weekly reports</div>
            <?php if (!$r['weekly']): ?>
                <p class="pp-empty">No weekly report yet.<?= $r['done'] ? '' : ' The participant sends them from Post-program on their portal.' ?></p>
            <?php endif; ?>
            <?php foreach ($r['weekly'] as $w): [$wk, $wl] = arStatus($w); $hasFb = trim((string)$w['supervisor_feedback']) !== ''; ?>
                <div class="pp-week">
                    <div class="pp-week-head">
                        <strong>Week <?= (int)$w['week_number'] ?></strong>
                        <small>Sent <?= h(date('M d, Y g:i A', strtotime((string)$w['created_at']))) ?></small>
                        <span class="status-badge <?= $weekClass[$wk] ?>"><?= h($wl) ?></span>
                    </div>
                    <p class="pp-text"><?= h($w['report']) ?></p>
                    <?php if ($canReply): ?>
                        <form class="pp-reply" method="POST" action="<?= h($qs(['open' => $key])) ?>">
                            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                            <input type="hidden" name="ar_action" value="reply">
                            <input type="hidden" name="report_id" value="<?= (int)$w['id'] ?>">
                            <input type="hidden" name="row_key" value="<?= h($key) ?>">
                            <label>Your reply<?= $hasFb && $w['feedback_at'] ? ' · ' . h(date('M d, Y', strtotime($w['feedback_at']))) : '' ?></label>
                            <textarea name="feedback" maxlength="3000" required placeholder="Feedback the participant will see on their portal"><?= h($w['supervisor_feedback']) ?></textarea>
                            <div class="pp-reply-foot">
                                <select name="status" aria-label="Status of this week">
                                    <?php foreach ($replyStatus as $v => $l): ?>
                                        <option value="<?= $v ?>" <?= strtolower((string)$w['status']) === $v ? 'selected' : '' ?>><?= $l ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button class="pp-btn" type="submit"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i> <?= $hasFb ? 'Update reply' : 'Send reply' ?></button>
                            </div>
                        </form>
                    <?php elseif ($hasFb): ?>
                        <div class="pp-given"><b>Reply</b><br><?= nl2br(h($w['supervisor_feedback'])) ?></div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>

            <div class="form-section-title" style="margin-top:18px"><i class="fa-solid fa-flag-checkered" aria-hidden="true"></i> After the program: final reports</div>
            <?php if ($r['finalAll'] && $r['finalDone'] === $r['finalAll']): ?>
                <p class="pp-empty"><i class="fa-solid fa-circle-check" style="color:#15803d"></i> All final reports approved. The program is completed.</p>
            <?php endif; ?>
            <?php foreach ($r['final'] as $f): ?>
                <div class="pp-item">
                    <div class="pp-item-head">
                        <i class="fa-solid <?= h($f['icon']) ?>" style="color:#1d3f93" aria-hidden="true"></i>
                        <strong><?= h($f['label']) ?></strong>
                        <span class="status-badge <?= $stateClass[$f['state']] ?? 'status-none' ?>"><?= h($stateLabel[$f['state']] ?? $f['state']) ?></span>
                    </div>
                    <?php foreach ($f['files'] as $file):
                        $fs = strtolower((string)$file['status']);
                        $path = ltrim(str_replace('\\', '/', (string)$file['file_path']), '/');
                        $isText = str_ends_with(strtolower($path), '.txt');
                        $txt = '';
                        if ($isText) {
                            $full = realpath(__DIR__ . '/../' . $path);
                            $uploads = realpath(__DIR__ . '/../uploads');
                            $txt = ($full && $uploads && str_starts_with($full, $uploads) && is_file($full)) ? (string)file_get_contents($full, false, null, 0, 4000) : '';
                            $txt = preg_replace('/^\xEF\xBB\xBF/', '', $txt);
                        }
                        $name = $isText ? 'Open full report' : ((string)($file['original_name'] ?: basename($path))); ?>
                        <?php if ($txt !== ''): ?><div class="pp-text pp-narr"><?= h($txt) ?><?= mb_strlen($txt) >= 3990 ? '…' : '' ?></div><?php endif; ?>
                        <div class="pp-file" data-id="<?= (int)$file['id'] ?>" data-row="<?= h($key) ?>">
                            <a href="file.php?path=<?= rawurlencode($path) ?>" target="_blank" rel="noopener"><i class="fa-regular fa-file" aria-hidden="true"></i> <?= h($name) ?><?= !empty($file['caption']) ? ' · ' . h($file['caption']) : '' ?></a>
                            <small><?= h(date('M d, Y', strtotime((string)$file['uploaded_at']))) ?></small>
                            <span class="status-badge <?= ['approved' => 'status-approved', 'rejected' => 'status-rejected'][$fs] ?? 'status-pending' ?>"><?= h(['approved' => 'Approved', 'rejected' => 'Rejected'][$fs] ?? 'Pending') ?></span>
                            <?php if ($canReview): ?>
                                <span class="pp-file-act">
                                    <?php if ($fs !== 'approved'): ?><button type="button" class="ok" data-act="approve" title="Approve"><i class="fa fa-check"></i> Approve</button><?php endif; ?>
                                    <?php if ($fs !== 'rejected'): ?><button type="button" class="no" data-act="reject" title="Reject"><i class="fa fa-xmark"></i> Reject</button><?php endif; ?>
                                </span>
                            <?php endif; ?>
                            <?php if ($fs === 'rejected' && !empty($file['remark'])): ?><span class="pp-remark">Reason: <?= h($file['remark']) ?></span><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        </template>
    <?php endforeach; ?>
    <?php endif; ?>
</div>

<!-- VIEW MODAL -->
<div id="ppModal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="ppm-name">
    <div class="modal-box">
        <div class="modal-header">
            <div>
                <h3 id="ppm-name">Post-program</h3>
                <p id="ppm-sub"></p>
            </div>
            <button type="button" class="modal-close" data-close="ppModal" aria-label="Close"><i class="fa fa-times"></i></button>
        </div>
        <div class="modal-body" id="ppm-body"></div>
        <div class="form-actions">
            <button type="button" class="btn-cancel" data-close="ppModal">Close</button>
        </div>
    </div>
</div>

<!-- CONFIRM MODAL -->
<div id="ppConfirm" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="ppc-title">
    <div class="modal-box" style="max-width:440px;">
        <div class="modal-header">
            <div><h3 id="ppc-title">Confirm Action</h3></div>
            <button type="button" class="modal-close" data-close="ppConfirm" aria-label="Close"><i class="fa fa-times"></i></button>
        </div>
        <div class="modal-body">
            <div id="ppc-icon" style="text-align:center; margin-bottom:14px;"></div>
            <p id="ppc-message" style="text-align:center; color:#475569; margin:0;"></p>
            <textarea id="ppc-remark" maxlength="500" placeholder="Reason the participant will see" hidden></textarea>
        </div>
        <div class="form-actions">
            <button type="button" class="btn-cancel" data-close="ppConfirm">Cancel</button>
            <button type="button" id="ppc-btn" class="btn-submit">Confirm</button>
        </div>
    </div>
</div>

<script>
(function () {
    var token = <?= json_encode($csrf) ?>;
    var openKey = <?= json_encode($openKey) ?>;
    var savedMsg = <?= json_encode($noticeType === 'saved' ? $notice : '') ?>;
    var modal = document.getElementById('ppModal'), confirmBox = document.getElementById('ppConfirm');
    var current = '';

    /* Search: debounced submit of the filter form */
    var searchInput = document.getElementById('searchInput'), timer;
    if (searchInput) searchInput.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(function () { document.getElementById('filterForm').submit(); }, 400);
    });

    function lock(on) { document.body.style.overflow = on ? 'hidden' : ''; }
    function openDetail(key) {
        var tpl = document.getElementById('pp-detail-' + key);
        if (!tpl) return;
        current = key;
        document.getElementById('ppm-name').textContent = tpl.dataset.name;
        document.getElementById('ppm-sub').textContent = tpl.dataset.sub;
        var body = document.getElementById('ppm-body');
        body.replaceChildren(tpl.content.cloneNode(true));
        modal.classList.add('open'); lock(true);
    }
    function close(id) {
        document.getElementById(id).classList.remove('open');
        if (!modal.classList.contains('open') && !confirmBox.classList.contains('open')) lock(false);
        else lock(true);
    }
    document.addEventListener('click', function (e) {
        var o = e.target.closest('[data-open]');
        if (o) { openDetail(o.dataset.open); return; }
        var c = e.target.closest('[data-close]');
        if (c) { close(c.dataset.close); return; }
        if (e.target === modal) close('ppModal');
        if (e.target === confirmBox) close('ppConfirm');
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        if (confirmBox.classList.contains('open')) close('ppConfirm'); else close('ppModal');
    });

    /* Approve / reject a final file (same endpoints as the Documents page) */
    var pending = null;
    var cfg = {
        approve: { title: 'Approve File', message: 'Approve this file? The participant is notified. When every final report is approved, the program is completed.', icon: '<i class="fa fa-check-circle" style="color:#15803d;font-size:2.2rem;"></i>', btn: 'Yes, Approve', cls: 'btn-submit is-success' },
        reject:  { title: 'Reject File', message: 'Reject this file? The participant is notified and can upload it again.', icon: '<i class="fa fa-times-circle" style="color:#b91c1c;font-size:2.2rem;"></i>', btn: 'Yes, Reject', cls: 'btn-submit is-danger' }
    };
    document.getElementById('ppm-body').addEventListener('click', function (e) {
        var b = e.target.closest('.pp-file button[data-act]');
        if (!b) return;
        var box = b.closest('.pp-file'), c = cfg[b.dataset.act];
        pending = { act: b.dataset.act, id: box.dataset.id, row: box.dataset.row };
        document.getElementById('ppc-title').textContent = c.title;
        document.getElementById('ppc-message').textContent = c.message;
        document.getElementById('ppc-icon').innerHTML = c.icon;
        var r = document.getElementById('ppc-remark');
        r.hidden = pending.act !== 'reject'; r.value = pending.act === 'reject' ? 'Incomplete – please comply.' : '';
        var btn = document.getElementById('ppc-btn');
        btn.textContent = c.btn; btn.className = c.cls; btn.disabled = false;
        confirmBox.classList.add('open'); lock(true);
    });
    document.getElementById('ppc-btn').addEventListener('click', function () {
        if (!pending) return;
        var btn = this; btn.disabled = true; btn.textContent = 'Processing...';
        var fd = new FormData();
        fd.append('csrf_token', token); fd.append('id', pending.id); fd.append('source', 'postprogram');
        if (pending.act === 'reject') fd.append('remark', document.getElementById('ppc-remark').value.trim());
        var row = pending.row;
        fetch(pending.act === 'approve' ? 'document_approve.php' : 'document_reject.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (res) { return res.text().then(function (t) { try { return JSON.parse(t); } catch (err) { throw new Error('Invalid server response'); } }); })
            .then(function (d) {
                close('ppConfirm');
                showToast(d.success ? 'success' : 'error', d.message || 'Unknown response');
                if (d.success) setTimeout(function () {
                    var u = new URL(location.href); u.searchParams.set('open', row); u.hash = '';
                    location.replace(u.toString());
                }, 900);
            })
            .catch(function (err) { console.error(err); close('ppConfirm'); showToast('error', 'Server error. Please try again.'); });
    });

    /* Toast */
    function showToast(type, message) {
        var old = document.querySelector('.toast'); if (old) old.remove();
        var t = document.createElement('div');
        t.className = 'toast toast--' + type;
        t.innerHTML = '<i class="fa fa-' + (type === 'success' ? 'check-circle' : 'exclamation-circle') + '"></i><span></span>';
        t.querySelector('span').textContent = message;
        document.body.appendChild(t);
        requestAnimationFrame(function () { t.classList.add('toast--show'); });
        setTimeout(function () { t.classList.remove('toast--show'); setTimeout(function () { t.remove(); }, 300); }, 3000);
    }

    if (openKey) openDetail(openKey);
    if (savedMsg) showToast('success', savedMsg);
})();
</script>