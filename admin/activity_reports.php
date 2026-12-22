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
];

/* ---------- Filters ---------- */
$q    = trim((string)($_GET['q'] ?? ''));
$show = in_array($_GET['show'] ?? '', ['reply', 'behind', 'final_review', 'final_done', 'during', 'after'], true) ? $_GET['show'] : '';
$type = in_array($_GET['type'] ?? '', ['outbound', 'inbound'], true) ? $_GET['type'] : '';
$rows = array_values(array_filter($rows, static function ($r) use ($q, $show, $type) {
    if ($q !== '' && stripos($r['first_name'] . ' ' . $r['last_name'] . ' ' . $r['email'] . ' ' . $r['program_name'], $q) === false) return false;
    if ($type === 'inbound' && !$r['inbound']) return false;
    if ($type === 'outbound' && $r['inbound']) return false;
    return match ($show) {
        'reply'        => $r['waiting'] > 0,
        'behind'       => $r['missing'] > 0,
        'final_review' => $r['finalPending'] > 0,
        'final_done'   => $r['finalAll'] && $r['finalDone'] === $r['finalAll'],
        'during'       => !$r['done'],
        'after'        => $r['done'],
        default        => true,
    };
}));
// something to do first (files to review, reports to reply to), then most recent program start
usort($rows, static fn($a, $b) => [$b['finalPending'] + $b['waiting'] > 0, $b['start_date']] <=> [$a['finalPending'] + $a['waiting'] > 0, $a['start_date']]);

$perPage = 8;
$total   = count($rows);
$pages   = max(1, (int)ceil($total / $perPage));
$pageNo  = min(max(1, (int)($_GET['p'] ?? 1)), $pages);
$rows    = array_slice($rows, ($pageNo - 1) * $perPage, $perPage);
$openKey = (string)($_GET['open'] ?? ($_POST['row_key'] ?? ''));

$qs = static function (array $over = []) use ($q, $show, $type, $pageNo): string {
    $p = array_filter(['page' => 'activity_reports', 'q' => $q, 'show' => $show, 'type' => $type, 'p' => $pageNo > 1 ? $pageNo : ''] , 'strlen');
    foreach ($over as $k => $v) { if ($v === '' || $v === null) unset($p[$k]); else $p[$k] = $v; }
    return '?' . http_build_query($p);
};
$fmt = static fn(?string $d): string => $d ? date('M d, Y', strtotime($d)) : '—';
$stateLabel = ['missing' => 'Not submitted', 'attention' => 'Needs attention', 'submitted' => 'Pending review', 'approved' => 'Approved'];
$replyStatus = ['ongoing' => 'On track', 'completed' => 'Completed', 'delayed' => 'Needs follow-up'];
?>
<style>
.arp { display: grid; gap: 18px; }
.arp-card { background: #fff; border: 1px solid #e3e9f3; border-radius: 16px; box-shadow: 0 1px 3px rgba(15, 35, 80, .05); }
.arp-head { padding: 22px 24px; display: flex; align-items: center; gap: 16px; flex-wrap: wrap; }
.arp-tile { width: 46px; height: 46px; border-radius: 12px; display: grid; place-items: center; background: #eef3fb; color: #1d3f93; font-size: 1.15rem; flex: none; }
.arp-head h2 { margin: 0; font-size: 1.3rem; color: #0f2350; }
.arp-head p { margin: 3px 0 0; color: #5b6b86; font-size: .9rem; max-width: 760px; }
.arp-flow { display: grid; grid-template-columns: 1fr auto 1fr; gap: 12px; align-items: center; padding: 0 24px 22px; }
.arp-step { display: flex; gap: 12px; align-items: flex-start; padding: 14px 16px; border-radius: 12px; background: #f8fafd; border: 1px solid #edf1f7; }
.arp-step b { display: block; color: #0f2350; font-size: .9rem; }
.arp-step span { color: #5b6b86; font-size: .82rem; }
.arp-step .arp-tile { width: 36px; height: 36px; font-size: .95rem; border-radius: 10px; }
.arp-arrow { color: #9aa8bf; }
.arp-stats { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; }
.arp-stat { padding: 16px 18px; display: flex; gap: 12px; align-items: center; text-decoration: none; color: inherit; }
.arp-stat strong { display: block; font-size: 1.45rem; color: #0f2350; line-height: 1.1; }
.arp-stat span { color: #5b6b86; font-size: .82rem; }
.arp-tools { padding: 14px 16px; display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
.arp-tools input, .arp-tools select { padding: 10px 12px; border: 1px solid #d3ddef; border-radius: 10px; font: inherit; font-size: .88rem; background: #fff; color: #0f2350; }
.arp-tools input { flex: 1 1 240px; }
.arp-btn { display: inline-flex; align-items: center; gap: 8px; padding: 10px 16px; border: 0; border-radius: 10px; background: #1d3f93; color: #fff; font: inherit; font-size: .86rem; font-weight: 600; cursor: pointer; text-decoration: none; }
.arp-btn:hover { background: #2f62c9; color: #fff; }
.arp-btn i { color: #f6cf6b; }
.arp-ghost { display: inline-flex; align-items: center; gap: 6px; padding: 9px 14px; border-radius: 10px; border: 1px solid #d3ddef; background: #fff; color: #1d3f93; font-size: .84rem; font-weight: 600; text-decoration: none; }
.arp-ghost:hover { border-color: #1d3f93; }
.arp-list { display: grid; gap: 12px; }
.arp-row { overflow: hidden; }
.arp-row > summary { list-style: none; cursor: pointer; padding: 16px 20px; display: grid; grid-template-columns: minmax(200px, 1.3fr) minmax(170px, 1fr) minmax(220px, 1.4fr) auto; gap: 16px; align-items: center; }
.arp-row > summary::-webkit-details-marker { display: none; }
.arp-row[open] > summary { border-bottom: 1px solid #edf1f7; }
.arp-name { display: flex; gap: 12px; align-items: center; min-width: 0; }
.arp-av { width: 40px; height: 40px; border-radius: 50%; background: #eef3fb; color: #1d3f93; display: grid; place-items: center; font-weight: 700; flex: none; }
.arp-name strong { display: block; color: #0f2350; }
.arp-name small, .arp-sub { display: block; color: #5b6b86; font-size: .8rem; overflow-wrap: anywhere; }
.arp-lbl { display: block; font-size: .7rem; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: #8a97ad; margin-bottom: 4px; }
.arp-badge { display: inline-flex; align-items: center; gap: 5px; padding: 3px 9px; border-radius: 999px; font-size: .72rem; font-weight: 700; border: 1px solid transparent; white-space: nowrap; }
.b-blue { background: #eef3fb; color: #1d3f93; border-color: #d6e2f7; }
.b-amber { background: #fffbeb; color: #92400e; border-color: #fde68a; }
.b-green { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
.b-red { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
.b-grey { background: #f3f5f9; color: #5b6b86; border-color: #e3e9f3; }
.arp-chips { display: flex; gap: 6px; flex-wrap: wrap; }
.arp-chev { color: #8a97ad; transition: none; }
.arp-row[open] .arp-chev { transform: rotate(180deg); }
.arp-body { padding: 18px 20px 20px; display: grid; grid-template-columns: minmax(0, 1.6fr) minmax(240px, 1fr); gap: 20px; }
.arp-body h4 { margin: 0 0 10px; font-size: .92rem; color: #0f2350; display: flex; align-items: center; gap: 8px; }
.arp-body h4 i { color: #1d3f93; }
.arp-week { padding: 14px 16px; border-radius: 12px; background: #f8fafd; border: 1px solid #edf1f7; margin-bottom: 10px; }
.arp-week-head { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
.arp-week-head strong { color: #0f2350; }
.arp-week-head small { color: #5b6b86; }
.arp-week-head .arp-badge { margin-left: auto; }
.arp-week p { margin: 8px 0 0; color: #334155; font-size: .88rem; line-height: 1.6; overflow-wrap: anywhere; }
.arp-reply { margin-top: 10px; display: grid; gap: 8px; }
.arp-reply textarea { width: 100%; min-height: 70px; padding: 10px 12px; border: 1px solid #d3ddef; border-radius: 10px; font: inherit; font-size: .86rem; resize: vertical; box-sizing: border-box; }
.arp-reply-foot { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
.arp-reply select { padding: 9px 10px; border: 1px solid #d3ddef; border-radius: 10px; font: inherit; font-size: .84rem; }
.arp-given { margin-top: 10px; padding: 10px 12px; border-radius: 10px; background: #fff; border: 1px solid #e3e9f3; font-size: .85rem; color: #334155; }
.arp-given b { display: block; font-size: .76rem; color: #1d3f93; }
.arp-final li { display: flex; align-items: center; gap: 10px; padding: 10px 0; border-bottom: 1px solid #edf1f7; font-size: .86rem; color: #0f2350; }
.arp-final li:last-child { border-bottom: 0; }
.arp-final li .arp-badge { margin-left: auto; }
.arp-final ul { list-style: none; margin: 0 0 12px; padding: 0; }
.arp-file { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin: 0 0 8px 40px; padding: 8px 10px; border-radius: 10px; background: #f8fafd; border: 1px solid #edf1f7; font-size: .8rem; color: #334155; }
.arp-file > a { color: #1d3f93; font-weight: 600; text-decoration: none; overflow-wrap: anywhere; flex: 1 1 140px; }
.arp-file > a:hover { text-decoration: underline; }
.arp-file .arp-act { display: inline-flex; gap: 6px; margin-left: auto; }
.arp-file button { display: inline-flex; align-items: center; gap: 5px; padding: 5px 10px; border-radius: 8px; font: inherit; font-size: .76rem; font-weight: 600; cursor: pointer; border: 1px solid #d3ddef; background: #fff; color: #1d3f93; }
.arp-file button.ok { background: #1d3f93; border-color: #1d3f93; color: #fff; }
.arp-file button.ok i { color: #f6cf6b; }
.arp-file button:hover { border-color: #1d3f93; }
.arp-file button.ok:hover { background: #2f62c9; }
.arp-file button:disabled { opacity: .6; cursor: default; }
.arp-file .arp-remark { flex-basis: 100%; color: #b91c1c; font-size: .76rem; }
.arp-narr { margin: 0 0 8px 40px; padding: 10px 12px; border-radius: 10px; background: #fff; border: 1px solid #e3e9f3; font-size: .82rem; color: #334155; line-height: 1.55; max-height: 140px; overflow: auto; white-space: pre-line; overflow-wrap: anywhere; }
.arp-final li { flex-wrap: wrap; }
.arp-empty { padding: 34px 20px; text-align: center; color: #5b6b86; }
.arp-empty i { font-size: 1.6rem; color: #9aa8bf; display: block; margin-bottom: 8px; }
.arp-saved { color: #047857; font-size: .86rem; font-weight: 600; transition: opacity .6s; }
.arp-error { padding: 12px 16px; border-radius: 12px; background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }
.arp-pager { display: flex; gap: 6px; justify-content: center; align-items: center; flex-wrap: wrap; }
.arp-pager a, .arp-pager span { min-width: 36px; padding: 8px 10px; border-radius: 10px; text-align: center; font-size: .85rem; text-decoration: none; border: 1px solid #e3e9f3; background: #fff; color: #1d3f93; }
.arp-pager .on { background: #1d3f93; color: #fff; border-color: #1d3f93; }
@media (max-width: 1100px) { .arp-row > summary { grid-template-columns: 1fr 1fr; } .arp-body { grid-template-columns: 1fr; } }
@media (max-width: 760px) { .arp-stats { grid-template-columns: 1fr 1fr; } .arp-flow { grid-template-columns: 1fr; } .arp-arrow { display: none; } .arp-row > summary { grid-template-columns: 1fr; } }
</style>

<div class="arp">
    <div class="arp-card">
        <div class="arp-head">
            <div class="arp-tile" aria-hidden="true"><i class="fa-solid fa-flag-checkered"></i></div>
            <div>
                <h2>Post-program</h2>
                <p>Follow each participant from the first week of the program to the final reports. Reply to weekly reports and approve the final reports here.</p>
            </div>
        </div>
        <div class="arp-flow">
            <div class="arp-step"><div class="arp-tile" aria-hidden="true"><i class="fa-solid fa-calendar-week"></i></div>
                <div><b>During the program</b><span>The participant sends one short activity report each week. You reply with feedback.</span></div></div>
            <i class="fa-solid fa-arrow-right arp-arrow" aria-hidden="true"></i>
            <div class="arp-step"><div class="arp-tile" aria-hidden="true"><i class="fa-solid fa-flag-checkered"></i></div>
                <div><b>After the program</b><span>Narrative report, evaluation, certificate and photos. Approving all of them completes the program.</span></div></div>
        </div>
    </div>

    <?php if (!$ready): ?>
        <div class="arp-error"><i class="fa-solid fa-database"></i> Weekly activity reports need a database update. Run <b>database/activity_reports.sql</b> in phpMyAdmin, then reload this page.</div>
    <?php elseif ($loadError): ?>
        <div class="arp-error"><?= h($loadError) ?></div>
    <?php else: ?>

    <?php if ($noticeType === 'error'): ?><div class="arp-error" role="alert"><?= h($notice) ?></div><?php endif; ?>

    <div class="arp-stats">
        <a class="arp-card arp-stat" href="<?= h($qs(['show' => '', 'p' => ''])) ?>"><div class="arp-tile" aria-hidden="true"><i class="fa-solid fa-users"></i></div><div><strong><?= $stats['participants'] ?></strong><span>Participants reporting</span></div></a>
        <a class="arp-card arp-stat" href="<?= h($qs(['show' => 'reply', 'p' => ''])) ?>"><div class="arp-tile" aria-hidden="true"><i class="fa-solid fa-comment-dots"></i></div><div><strong><?= $stats['waiting'] ?></strong><span>Weekly reports to reply to</span></div></a>
        <a class="arp-card arp-stat" href="<?= h($qs(['show' => 'final_review', 'p' => ''])) ?>"><div class="arp-tile" aria-hidden="true"><i class="fa-solid fa-file-circle-check"></i></div><div><strong><?= $stats['toReview'] ?></strong><span>Final files to review</span></div></a>
        <a class="arp-card arp-stat" href="<?= h($qs(['show' => 'final_done', 'p' => ''])) ?>"><div class="arp-tile" aria-hidden="true"><i class="fa-solid fa-flag-checkered"></i></div><div><strong><?= $stats['finalDone'] ?></strong><span>Final reports complete</span></div></a>
    </div>

    <form class="arp-card arp-tools" method="GET">
        <input type="hidden" name="page" value="activity_reports">
        <input type="search" name="q" value="<?= h($q) ?>" placeholder="Search by name, email or program" aria-label="Search">
        <select name="show" aria-label="Show">
            <option value="">All participants</option>
            <option value="reply" <?= $show === 'reply' ? 'selected' : '' ?>>Weekly report waiting for reply</option>
            <option value="behind" <?= $show === 'behind' ? 'selected' : '' ?>>Missing weekly reports</option>
            <option value="during" <?= $show === 'during' ? 'selected' : '' ?>>Program ongoing</option>
            <option value="after" <?= $show === 'after' ? 'selected' : '' ?>>Program ended</option>
            <option value="final_review" <?= $show === 'final_review' ? 'selected' : '' ?>>Final reports to review</option>
            <option value="final_done" <?= $show === 'final_done' ? 'selected' : '' ?>>Final reports complete</option>
        </select>
        <select name="type" aria-label="Mobility">
            <option value="">Outbound and inbound</option>
            <option value="outbound" <?= $type === 'outbound' ? 'selected' : '' ?>>Outbound</option>
            <option value="inbound" <?= $type === 'inbound' ? 'selected' : '' ?>>Inbound</option>
        </select>
        <button class="arp-btn" type="submit"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Search</button>
        <?php if ($q !== '' || $show !== '' || $type !== ''): ?><a class="arp-ghost" href="?page=activity_reports">Clear</a><?php endif; ?>
        <?php if ($noticeType === 'saved'): ?><span class="arp-saved" id="arpSaved" role="status"><i class="fa-solid fa-check"></i> <?= h($notice) ?></span><?php endif; ?>
    </form>

    <?php if (!$rows): ?>
        <div class="arp-card arp-empty"><i class="fa-regular fa-folder-open" aria-hidden="true"></i>
            <?= ($q !== '' || $show !== '' || $type !== '') ? 'No participants match these filters.' : 'No participant has started a program yet. They appear here once their program starts.' ?>
        </div>
    <?php else: ?>
    <div class="arp-list">
        <?php foreach ($rows as $r):
            $key = ($r['inbound'] ? 'i' : 'a') . $r['id'];
            $name = trim($r['first_name'] . ' ' . $r['last_name']) ?: 'Participant';
            $initials = strtoupper(mb_substr((string)$r['first_name'], 0, 1) . mb_substr((string)$r['last_name'], 0, 1));
        ?>
        <details class="arp-card arp-row" id="row-<?= h($key) ?>" <?= $openKey === $key ? 'open' : '' ?>>
            <summary>
                <div class="arp-name">
                    <div class="arp-av" aria-hidden="true"><?= h($initials ?: '?') ?></div>
                    <div style="min-width:0"><strong><?= h($name) ?></strong><small><?= h($r['email']) ?></small></div>
                </div>
                <div>
                    <span class="arp-lbl"><?= h(ucfirst(strtolower($r['mobility']))) ?></span>
                    <span class="arp-sub" style="color:#0f2350;font-weight:600"><?= h($r['program_name'] ?: 'Program') ?></span>
                    <span class="arp-sub"><?= h($fmt($r['start_date'])) ?> – <?= h($fmt($r['end_date'])) ?></span>
                </div>
                <div>
                    <span class="arp-lbl">Weekly reports</span>
                    <div class="arp-chips">
                        <span class="arp-badge b-blue"><?= count($r['weekly']) ?> sent<?= $r['weeks'] ? ' · week ' . $r['week'] . ' of ' . $r['weeks'] : '' ?></span>
                        <?php if ($r['waiting']): ?><span class="arp-badge b-amber"><?= $r['waiting'] ?> waiting for reply</span><?php endif; ?>
                        <?php if ($r['missing']): ?><span class="arp-badge b-red"><?= $r['missing'] ?> missing</span><?php endif; ?>
                        <?php if ($r['done']): ?><span class="arp-badge b-grey">Program ended</span><?php endif; ?>
                    </div>
                    <span class="arp-lbl" style="margin-top:8px">Final reports</span>
                    <span class="arp-badge <?= $r['finalDone'] === $r['finalAll'] ? 'b-green' : ($r['finalPending'] ? 'b-amber' : 'b-grey') ?>">
                        <?= $r['finalDone'] ?> of <?= $r['finalAll'] ?> approved<?= $r['finalPending'] ? ' · ' . $r['finalPending'] . ' to review' : '' ?></span>
                </div>
                <i class="fa-solid fa-chevron-down arp-chev" aria-hidden="true"></i>
            </summary>

            <div class="arp-body">
                <div>
                    <h4><i class="fa-solid fa-calendar-week" aria-hidden="true"></i> During the program: weekly reports</h4>
                    <?php if (!$r['weekly']): ?>
                        <p class="arp-sub" style="margin:0">No weekly report yet.<?= $r['done'] ? '' : ' The participant sends them from Post-program on their portal.' ?></p>
                    <?php endif; ?>
                    <?php foreach ($r['weekly'] as $w): [$wk, $wl] = arStatus($w);
                        $cls = ['waiting' => 'b-amber', 'ok' => 'b-green', 'done' => 'b-green', 'followup' => 'b-red'][$wk]; ?>
                        <div class="arp-week">
                            <div class="arp-week-head">
                                <strong>Week <?= (int)$w['week_number'] ?></strong>
                                <small>Sent <?= h(date('M d, Y g:i A', strtotime((string)$w['created_at']))) ?></small>
                                <span class="arp-badge <?= $cls ?>"><?= h($wl) ?></span>
                            </div>
                            <p><?= nl2br(h($w['report'])) ?></p>
                            <?php if (trim((string)$w['supervisor_feedback']) !== '' && !$canReply): ?>
                                <div class="arp-given"><b>Reply<?= $w['feedback_at'] ? ' · ' . h(date('M d, Y', strtotime($w['feedback_at']))) : '' ?></b><?= nl2br(h($w['supervisor_feedback'])) ?></div>
                            <?php endif; ?>
                            <?php if ($canReply): ?>
                                <form class="arp-reply" method="POST" action="<?= h($qs(['open' => $key])) ?>#row-<?= h($key) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                                    <input type="hidden" name="ar_action" value="reply">
                                    <input type="hidden" name="report_id" value="<?= (int)$w['id'] ?>">
                                    <input type="hidden" name="row_key" value="<?= h($key) ?>">
                                    <label class="arp-lbl" for="fb<?= (int)$w['id'] ?>"><?= trim((string)$w['supervisor_feedback']) === '' ? 'Your reply' : 'Your reply' . ($w['feedback_at'] ? ' · ' . h(date('M d, Y', strtotime($w['feedback_at']))) : '') ?></label>
                                    <textarea id="fb<?= (int)$w['id'] ?>" name="feedback" maxlength="3000" required placeholder="Feedback the participant will see on their portal"><?= h($w['supervisor_feedback']) ?></textarea>
                                    <div class="arp-reply-foot">
                                        <select name="status" aria-label="Status of this week">
                                            <?php foreach ($replyStatus as $v => $l): ?>
                                                <option value="<?= $v ?>" <?= strtolower((string)$w['status']) === $v ? 'selected' : '' ?>><?= $l ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button class="arp-btn" type="submit"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i> <?= trim((string)$w['supervisor_feedback']) === '' ? 'Send reply' : 'Update reply' ?></button>
                                    </div>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="arp-final">
                    <h4><i class="fa-solid fa-flag-checkered" aria-hidden="true"></i> After the program: final reports</h4>
                    <ul>
                        <?php foreach ($r['final'] as $f):
                            $cls = ['missing' => 'b-grey', 'attention' => 'b-red', 'submitted' => 'b-amber', 'approved' => 'b-green'][$f['state']] ?? 'b-grey'; ?>
                            <li><span class="arp-tile" style="width:30px;height:30px;font-size:.8rem;border-radius:8px" aria-hidden="true"><i class="fa-solid <?= h($f['icon']) ?>"></i></span>
                                <span style="flex:1;min-width:0"><?= h($f['label']) ?></span><span class="arp-badge <?= $cls ?>"><?= h($stateLabel[$f['state']] ?? $f['state']) ?></span></li>
                            <?php foreach ($f['files'] as $file):
                                $fs = strtolower((string)$file['status']);
                                $path = ltrim(str_replace('\\', '/', (string)$file['file_path']), '/');
                                $isText = str_ends_with(strtolower($path), '.txt');
                                $name = $isText ? 'Written report' : ((string)($file['original_name'] ?: basename($path)));
                                if ($isText) {
                                    $full = realpath(__DIR__ . '/../' . $path);
                                    $uploads = realpath(__DIR__ . '/../uploads');
                                    $txt = ($full && $uploads && str_starts_with($full, $uploads) && is_file($full)) ? (string)file_get_contents($full, false, null, 0, 4000) : '';
                                    $txt = preg_replace('/^\xEF\xBB\xBF/', '', $txt);
                                } ?>
                                <?php if ($isText && $txt !== ''): ?><div class="arp-narr"><?= h($txt) ?><?= mb_strlen($txt) >= 3990 ? '…' : '' ?></div><?php endif; ?>
                                <div class="arp-file" data-id="<?= (int)$file['id'] ?>">
                                    <a href="file.php?path=<?= rawurlencode($path) ?>" target="_blank" rel="noopener"><i class="fa-regular fa-file" aria-hidden="true"></i> <?= h($isText ? 'Open full report' : $name) ?><?= !empty($file['caption']) ? ' · ' . h($file['caption']) : '' ?></a>
                                    <small><?= h(date('M d, Y', strtotime((string)$file['uploaded_at']))) ?></small>
                                    <span class="arp-badge <?= ['approved' => 'b-green', 'rejected' => 'b-red'][$fs] ?? 'b-amber' ?>"><?= h(['approved' => 'Approved', 'rejected' => 'Rejected'][$fs] ?? 'Pending') ?></span>
                                    <?php if ($canReview): ?>
                                        <span class="arp-act">
                                            <?php if ($fs !== 'approved'): ?><button type="button" class="ok" data-act="approve"><i class="fa-solid fa-check" aria-hidden="true"></i> Approve</button><?php endif; ?>
                                            <?php if ($fs !== 'rejected'): ?><button type="button" data-act="reject"><i class="fa-solid fa-xmark" aria-hidden="true"></i> Reject</button><?php endif; ?>
                                        </span>
                                    <?php endif; ?>
                                    <?php if ($fs === 'rejected' && !empty($file['remark'])): ?><span class="arp-remark">Reason: <?= h($file['remark']) ?></span><?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($r['finalDone'] === $r['finalAll'] && $r['finalAll']): ?>
                        <p class="arp-sub" style="margin:0"><i class="fa-solid fa-circle-check" style="color:#047857"></i> All final reports approved. The program is completed.</p>
                    <?php elseif (!array_filter(array_column($r['final'], 'files'))): ?>
                        <p class="arp-sub" style="margin:0">No final report yet. The participant submits them from Post-program on their portal.</p>
                    <?php endif; ?>
                </div>
            </div>
        </details>
        <?php endforeach; ?>
    </div>

    <?php if ($pages > 1): ?>
        <nav class="arp-pager" aria-label="Pages">
            <?php if ($pageNo > 1): ?><a href="<?= h($qs(['p' => $pageNo - 1])) ?>">‹</a><?php endif; ?>
            <?php for ($i = 1; $i <= $pages; $i++): ?>
                <?php if ($i === $pageNo): ?><span class="on"><?= $i ?></span><?php else: ?><a href="<?= h($qs(['p' => $i])) ?>"><?= $i ?></a><?php endif; ?>
            <?php endfor; ?>
            <?php if ($pageNo < $pages): ?><a href="<?= h($qs(['p' => $pageNo + 1])) ?>">›</a><?php endif; ?>
        </nav>
    <?php endif; ?>
    <?php endif; ?>
    <?php endif; ?>
</div>
<script>
(function () {
    /* Approve / reject a final file (same endpoints as the Documents page) */
    var token = <?= json_encode($csrf) ?>;
    document.querySelectorAll('.arp-file button[data-act]').forEach(function (b) {
        b.addEventListener('click', function () {
            var act = b.dataset.act, box = b.closest('.arp-file'), remark = '';
            if (act === 'reject') {
                remark = window.prompt('Reason for rejecting (the participant will see this):', 'Incomplete – please comply.');
                if (remark === null) return;
            } else if (!window.confirm('Approve this file?')) return;
            box.querySelectorAll('button').forEach(function (x) { x.disabled = true; });
            var fd = new FormData();
            fd.append('csrf_token', token); fd.append('id', box.dataset.id); fd.append('source', 'postprogram');
            if (act === 'reject') fd.append('remark', remark);
            fetch(act === 'approve' ? 'document_approve.php' : 'document_reject.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    if (!d.success) throw new Error(d.message || 'Could not save');
                    var row = box.closest('details'), u = new URL(location.href);
                    u.searchParams.set('open', row ? row.id.replace('row-', '') : '');
                    u.hash = row ? row.id : '';
                    u.hash = '';
                    var t = u.toString();
                    if (t === location.href.split('#')[0]) location.reload(); else location.replace(t);
                })
                .catch(function (e) { alert(e.message); box.querySelectorAll('button').forEach(function (x) { x.disabled = false; }); });
        });
    });
    var s = document.getElementById('arpSaved');
    if (s) setTimeout(function () { s.style.opacity = '0'; }, 2500);
})();
</script>
