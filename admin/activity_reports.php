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
            if (!$rep || !adminCampusOwns($pdo, 'activity_monitoring', $rid)) throw new RuntimeException('not found');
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
            WHERE (LOWER(TRIM(a.status)) IN ('traveling', 'completed')
               OR (LOWER(TRIM(a.status)) = 'approved' AND p.start_date IS NOT NULL AND p.start_date <= CURDATE())
               OR EXISTS ($withReports))" . adminCampusSql('a.applicant_id') . "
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
            WHERE ((i.arrival_date IS NOT NULL AND i.arrival_date <= CURDATE())
               OR i.arrived_at IS NOT NULL
               OR EXISTS (SELECT 1 FROM activity_monitoring x WHERE x.inbound_id = i.id))" . adminInboundSql('i') . "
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

<link rel="stylesheet" href="../asset/css/admin/activity_reports.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/activity_reports.css') ?>">

<div class="content apps-page">
    <?= adminBanner(adminCount($total ?? 0, 'participant'), ['Post-program', 'reports'], 'Weekly reports, and the final reports after the program.') ?>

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
window.ACTIVITY_REPORTS_DATA = {
    token: <?= json_encode($csrf) ?>,
    openKey: <?= json_encode($openKey) ?>,
    savedMsg: <?= json_encode($noticeType === 'saved' ? $notice : '') ?>,
};
</script>
<script src="../asset/js/admin/activity_reports.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/activity_reports.js') ?>"></script>