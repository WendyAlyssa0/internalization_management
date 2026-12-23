<?php
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/role_helpers.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* =========================
   ACCESS CONTROL
   dashboard.php only calls requireLogin(), so guard here.
========================= */
if (!(canManageActivities() || isApprover() || isAdmin())) {
    echo '<div class="alert alert-info" style="margin:16px 0;padding:12px 16px;border-radius:8px;background:#fee2e2;color:#b91c1c;border:1px solid #fecaca;">You do not have access to this dashboard.</div>';
    return;
}

$pdo = db();

/* Philippine time for the greeting, the date pill and "at PSU now" (XAMPP's PHP defaults to UTC,
   which showed "Good afternoon" late at night). The database session follows the same offset. */
date_default_timezone_set('Asia/Manila');
try { $pdo->exec("SET time_zone = '+08:00'"); } catch (Throwable $e) { /* keep the server time zone */ }

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

/* ===================================================
   S34: FETCH DASHBOARD METRICS
=================================================== */

// 1. Total Partners
$totalPartners = (int)$pdo->query("SELECT COUNT(*) FROM partners")->fetchColumn();

// 2. Total Programs + Breakdown by Type
$programTypes = $pdo->query("
    SELECT COALESCE(NULLIF(program_type, ''), 'Uncategorized') AS type_name, COUNT(*) AS cnt
    FROM programs
    GROUP BY type_name
    ORDER BY cnt DESC
")->fetchAll(PDO::FETCH_ASSOC);
$totalPrograms = (int)array_sum(array_column($programTypes, 'cnt'));

// 3. Mobility counts
if (!function_exists('getMobilityCount')) {
    /* Applications that passed approval (approved, traveling, completed). The direction comes from
       the application's mobility_type, or from the program's mobility_direction when that is empty,
       and an application with neither is outbound (PSU people applying to go abroad).
       A query problem shows 0 instead of stopping the whole page. */
    function getMobilityCount(PDO $pdo, string $accountType, string $direction): int {
        $queries = [
            "SELECT COUNT(*) FROM applications a
             INNER JOIN users u ON a.applicant_id = u.id
             LEFT JOIN programs p ON p.id = a.program_id
             WHERE LOWER(TRIM(a.status)) IN ('approved', 'traveling', 'completed')
               AND LOWER(TRIM(u.account_type)) = ?
               AND LOWER(TRIM(COALESCE(NULLIF(TRIM(a.mobility_type), ''), NULLIF(TRIM(p.mobility_direction), ''), 'outbound'))) = ?",
            /* older database without programs.mobility_direction */
            "SELECT COUNT(*) FROM applications a
             INNER JOIN users u ON a.applicant_id = u.id
             WHERE LOWER(TRIM(a.status)) IN ('approved', 'traveling', 'completed')
               AND LOWER(TRIM(u.account_type)) = ?
               AND LOWER(TRIM(COALESCE(NULLIF(TRIM(a.mobility_type), ''), 'outbound'))) = ?",
        ];
        foreach ($queries as $sql) {
            try {
                $stmt = $pdo->prepare($sql);
                $stmt->execute([strtolower($accountType), strtolower($direction)]);
                return (int)$stmt->fetchColumn();
            } catch (PDOException $e) {
                error_log('reports: mobility count: ' . $e->getMessage());
            }
        }
        return 0;
    }
}

if (!function_exists('getInboundParticipantCounts')) {
    /* Inbound participants are recorded by the office on the Inbound Participants page
       (inbound_participants), not through applications, so they are counted from there.
       Returns [type => ['total' => n, 'here' => n at PSU today]]. */
    function getInboundParticipantCounts(PDO $pdo): array {
        $out = ['student' => ['total' => 0, 'here' => 0], 'faculty' => ['total' => 0, 'here' => 0], 'non-teaching' => ['total' => 0, 'here' => 0]];
        try {
            $rows = $pdo->query("
                SELECT LOWER(TRIM(participant_type)) AS t, COUNT(*) AS total,
                       SUM(arrival_date IS NOT NULL AND arrival_date <= CURDATE()
                           AND (departure_date IS NULL OR departure_date >= CURDATE())) AS here
                FROM inbound_participants
                GROUP BY t
            ")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $t = str_replace([' ', '_'], '-', (string)$r['t']);
                if ($t === 'nonteaching') $t = 'non-teaching';
                if (!isset($out[$t])) $t = 'student';   // unknown type: count with students
                $out[$t]['total'] += (int)$r['total'];
                $out[$t]['here']  += (int)$r['here'];
            }
        } catch (Throwable $e) {
            error_log('reports: inbound participants count: ' . $e->getMessage());   // table not installed yet
        }
        return $out;
    }
}

$inboundRecords   = getInboundParticipantCounts($pdo);
$outboundStudents = getMobilityCount($pdo, 'student', 'outbound');
$outboundFaculty  = getMobilityCount($pdo, 'faculty', 'outbound');
/* Inbound = recorded inbound participants + any approved inbound applications */
$inboundStudents  = $inboundRecords['student']['total'] + getMobilityCount($pdo, 'student', 'inbound');
$inboundFaculty   = $inboundRecords['faculty']['total'] + getMobilityCount($pdo, 'faculty', 'inbound');
$inboundStaff     = $inboundRecords['non-teaching']['total'];

// 4. Mobility Status
$mobilityStatuses = $pdo->query("
    SELECT status, COUNT(*) AS cnt
    FROM applications
    GROUP BY status
    ORDER BY cnt DESC
")->fetchAll(PDO::FETCH_ASSOC);

// 5. Recent Applications
$recentApplications = $pdo->query("
    SELECT a.id, a.created_at, a.status, a.mobility_type,
           CONCAT(u.first_name, ' ', u.last_name) AS applicant_name,
           p.program_name
    FROM applications a
    LEFT JOIN users u ON a.applicant_id = u.id
    LEFT JOIN programs p ON a.program_id = p.id
    ORDER BY a.created_at DESC
    LIMIT 5
")->fetchAll(PDO::FETCH_ASSOC);

$canDownloadReports = (canManageActivities() || isAdmin());
$statusTotal = max(1, (int)array_sum(array_column($mobilityStatuses, 'cnt')));
$totalMobility = $outboundStudents + $inboundStudents + $outboundFaculty + $inboundFaculty + $inboundStaff;
/* Needs your attention: work waiting for staff. Each count is its own query, so a missing
   table (older database) shows 0 instead of stopping the page. */
$countOf = static function (string $sql) use ($pdo): int {
    try { return (int)$pdo->query($sql)->fetchColumn(); } catch (Throwable $e) { return 0; }
};
$attention = [
    ['Applications to review', 'fa-file-circle-question', '?page=applications&view=new',
        $countOf("SELECT COUNT(*) FROM applications WHERE LOWER(TRIM(status)) IN ('submitted', 'under_review', 'pending', '')"),
        'Submitted and waiting for approval'],
    ['Documents to check', 'fa-folder-open', '?page=documents',
        $countOf("SELECT COUNT(*) FROM user_documents WHERE LOWER(TRIM(status)) IN ('pending', 'submitted', '')")
        + $countOf("SELECT COUNT(*) FROM applicant_passports WHERE file_path IS NOT NULL AND file_path <> '' AND LOWER(TRIM(status)) IN ('pending', 'submitted', '')"),
        'Uploads and passports waiting for review'],
    ['Weekly reports to reply to', 'fa-comment-dots', '?page=activity_reports&view=reply',
        $countOf("SELECT COUNT(*) FROM activity_monitoring WHERE supervisor_feedback IS NULL OR TRIM(supervisor_feedback) = ''"),
        'Participants waiting for your feedback'],
    ['Final reports to review', 'fa-flag-checkered', '?page=activity_reports&view=review',
        $countOf("SELECT COUNT(*) FROM post_program_submissions WHERE LOWER(TRIM(status)) IN ('pending', 'submitted', '')"),
        'Post-program files waiting for approval'],
];
$attentionTotal = array_sum(array_column($attention, 3));

$hour = (int)date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
?>

<style>
/* ============================================================
   Dashboard: same design as Applications and the other admin pages.
   White cards (1px #e3e9f3, 16px radius), light icon tiles, solid blue
   buttons with gold icons, gold line under table headers, no animation.
   ============================================================ */
.rp-page { display: grid; gap: 20px; }
.rp-strip { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 10px; padding: 12px 16px; background: #fff; border: 1px solid #e2e8f0; border-left: 4px solid #f0b429; border-radius: 12px; box-shadow: 0 1px 2px rgba(12,31,74,.06); font-size: .82rem; color: #475569; }
.rp-strip .rh-step { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 9999px; background: #eef3fc; color: #1d3f93; font-weight: 500; }
.rp-strip .rh-step b { font-variant-numeric: tabular-nums; }
.rp-strip .rh-sep { font-size: .65rem; color: #cbd5e1; }

.rp-card { background: #fff; border: 1px solid #e3e9f3; border-radius: 16px; box-shadow: 0 1px 3px rgba(15, 35, 80, .05); }
.rp-tile { width: 44px; height: 44px; flex: none; border-radius: 12px; display: grid; place-items: center; background: #eef3fb; color: #1d3f93; font-size: 1.05rem; }

.rp-section-title { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin: 0 0 12px; }
.rp-section-title h3 { margin: 0; font-size: 1rem; font-weight: 700; color: #0c1f4a; display: flex; align-items: center; gap: 8px; }
.rp-section-title h3 i { color: #1d3f93; }
.rp-section-title a { font-size: .82rem; font-weight: 600; color: #1d3f93; text-decoration: none; }
.rp-section-title a:hover { text-decoration: underline; }

/* Needs your attention */
.rp-attn { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; }
.rp-attn a { display: flex; gap: 12px; align-items: center; padding: 16px; text-decoration: none; color: inherit; }
.rp-attn a:hover { border-color: #c4d2ec; }
.rp-attn strong { display: block; font-size: 1.45rem; line-height: 1.1; color: #0c1f4a; font-variant-numeric: tabular-nums; }
.rp-attn .lbl { display: block; font-size: .84rem; font-weight: 600; color: #0c1f4a; }
.rp-attn small { display: block; font-size: .74rem; color: #64748b; }
.rp-attn .has-work .rp-tile { background: #fdf6e3; color: #b98512; }
.rp-attn .has-work strong { color: #b45309; }
.rp-attn-clear { padding: 14px 16px; display: flex; align-items: center; gap: 10px; color: #047857; font-size: .88rem; font-weight: 600; }

/* Mobility cards */
.rp-stats { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; }
.rp-stat { padding: 18px; display: flex; gap: 14px; align-items: flex-start; }
.rp-stat h4 { margin: 0 0 2px; font-size: .74rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: #64748b; }
.rp-stat .num { font-size: 1.8rem; font-weight: 800; line-height: 1.1; color: #0c1f4a; font-variant-numeric: tabular-nums; }
.rp-stat .sub { display: block; margin-top: 2px; font-size: .76rem; color: #047857; font-weight: 600; }
.rp-stat a, .rp-stat button.rp-linkbtn { display: inline-flex; align-items: center; gap: 6px; margin-top: 8px; font: inherit; font-size: .8rem; font-weight: 600; color: #1d3f93; text-decoration: none; background: none; border: 0; padding: 0; cursor: pointer; }
.rp-stat a:hover, .rp-stat button.rp-linkbtn:hover { text-decoration: underline; }

/* Two columns: recent applications + status */
.rp-cols { display: grid; grid-template-columns: minmax(0, 1.7fr) minmax(280px, 1fr); gap: 20px; align-items: start; }
.rp-table { width: 100%; border-collapse: collapse; font-size: .86rem; }
.rp-table thead { border-bottom: 2px solid #f0b429; }
.rp-table th { padding: 12px 16px; text-align: left; font-size: .72rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: #17306b; background: #f8fafd; }
.rp-table td { padding: 12px 16px; border-top: 1px solid #f1f5f9; color: #334155; vertical-align: middle; }
.rp-table tbody tr { cursor: pointer; }
.rp-table tbody tr:hover { background: #eef3fc; }
.rp-person { display: flex; align-items: center; gap: 10px; }
.rp-av { width: 34px; height: 34px; flex: none; border-radius: 50%; display: grid; place-items: center; background: linear-gradient(135deg, #1d3f93, #0c1f4a); color: #fff; border: 2px solid #f0b429; font-size: .74rem; font-weight: 700; }
.rp-person strong { display: block; color: #0c1f4a; }
.rp-person small, .rp-muted { color: #64748b; font-size: .76rem; }
.rp-badge { display: inline-flex; align-items: center; gap: 5px; padding: 3px 10px; border-radius: 999px; font-size: .74rem; font-weight: 600; white-space: nowrap; background: #eef3fc; color: #1d3f93; }
.rp-badge::before { content: ''; width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
.rp-badge.is-approved { background: #dcfce7; color: #15803d; }
.rp-badge.is-completed { background: #0c1f4a; color: #fff; }
.rp-badge.is-rejected, .rp-badge.is-cancelled { background: #fef2f2; color: #b91c1c; }
.rp-badge.is-submitted, .rp-badge.is-pending, .rp-badge.is-under_review { background: #fdf6e3; color: #92400e; }
.rp-foot { display: flex; justify-content: flex-end; padding: 12px 16px; border-top: 1px solid #f1f5f9; }
.rp-foot a { font-size: .82rem; font-weight: 600; color: #1d3f93; text-decoration: none; }
.rp-foot a:hover { text-decoration: underline; }
.rp-empty { padding: 26px 16px; text-align: center; color: #64748b; font-size: .86rem; }

.rp-status { padding: 6px 18px 14px; }
.rp-srow { display: grid; grid-template-columns: 110px 1fr auto; gap: 12px; align-items: center; padding: 10px 0; border-bottom: 1px solid #f1f5f9; font-size: .84rem; }
.rp-srow:last-child { border-bottom: 0; }
.rp-srow .lbl { color: #334155; font-weight: 600; text-transform: capitalize; }
.rp-bar { height: 8px; border-radius: 99px; background: #edf1f7; overflow: hidden; }
.rp-bar span { display: block; height: 100%; border-radius: 99px; background: #2f62c9; }
.rp-srow.s-approved .rp-bar span, .rp-srow.s-traveling .rp-bar span { background: #22a35a; }
.rp-srow.s-completed .rp-bar span { background: #0c1f4a; }
.rp-srow.s-rejected .rp-bar span, .rp-srow.s-cancelled .rp-bar span { background: #dc2626; }
.rp-srow.s-submitted .rp-bar span, .rp-srow.s-pending .rp-bar span, .rp-srow.s-under_review .rp-bar span { background: #f0b429; }
.rp-srow .cnt { min-width: 28px; text-align: center; padding: 2px 8px; border-radius: 999px; background: #eef3fc; color: #1d3f93; font-weight: 700; font-size: .78rem; }

/* Reports */
.rp-reports { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; padding: 0 18px 18px; }
.rp-report { display: flex; flex-direction: column; gap: 10px; padding: 16px; border: 1px solid #e3e9f3; border-radius: 14px; background: #fbfcfe; }
.rp-report h4 { margin: 0; font-size: .92rem; color: #0c1f4a; }
.rp-report p { margin: 0; font-size: .8rem; color: #64748b; flex: 1; }
.rp-btn { align-self: flex-start; display: inline-flex; align-items: center; gap: 8px; height: 38px; padding: 0 16px; border-radius: 10px; background: #1d3f93; color: #fff; font-size: .82rem; font-weight: 600; text-decoration: none; }
.rp-btn:hover { background: #2f62c9; color: #fff; }
.rp-btn i { color: #f6cf6b; }
.rp-card-head { padding: 16px 18px 12px; }
.rp-card-head p { margin: 4px 0 0; font-size: .84rem; color: #64748b; }

/* Program breakdown modal (same shell as the Applications modals) */
.rp-modal { display: none; position: fixed; inset: 0; z-index: 1000; background: rgba(12, 31, 74, .45); align-items: center; justify-content: center; padding: 20px; }
.rp-modal.open { display: flex; }
.rp-modal-box { width: 100%; max-width: 440px; background: #fff; border-radius: 16px; box-shadow: 0 24px 48px -12px rgba(12, 31, 74, .35); overflow: hidden; }
.rp-modal-head { display: flex; justify-content: space-between; align-items: center; padding: 18px 22px; border-bottom: 1px solid #e2e8f0; }
.rp-modal-head h3 { margin: 0; font-size: 1.05rem; color: #0c1f4a; }
.rp-modal-close { width: 34px; height: 34px; border-radius: 8px; border: 1px solid #e2e8f0; background: #fff; color: #64748b; cursor: pointer; }
.rp-modal-body { padding: 8px 22px 12px; }
.rp-modal-foot { display: flex; justify-content: flex-end; padding: 14px 22px; border-top: 1px solid #e2e8f0; }
.rp-modal-foot button { height: 38px; padding: 0 16px; border-radius: 10px; border: 1px solid #e2e8f0; background: #fff; color: #1d3f93; font: inherit; font-weight: 600; cursor: pointer; }

@media (max-width: 1100px) { .rp-attn { grid-template-columns: repeat(2, minmax(0, 1fr)); } .rp-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); } .rp-cols { grid-template-columns: 1fr; } }
@media (max-width: 760px) { .rp-reports { grid-template-columns: 1fr; } }
@media (max-width: 560px) { .rp-attn, .rp-stats { grid-template-columns: 1fr; } .rp-table th:nth-child(3), .rp-table td:nth-child(3) { display: none; } }
</style>

<div class="content apps-page rp-page">
    <header class="pp-head" style="margin:0">
        <h2 class="pp-head-title">Dashboard Overview</h2>
        <p class="pp-head-sub"><?= h($greeting) ?>, <?= h($_SESSION['first_name'] ?? 'Administrator') ?>. Here is your mobility snapshot.</p>
    </header>

    <div class="rp-strip" role="note">
        <span class="rh-step"><i class="fa-regular fa-calendar" aria-hidden="true"></i> <?= h(date('D, M j, Y')) ?></span><i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-earth-asia" aria-hidden="true"></i> <b><?= number_format($totalMobility) ?></b> in mobility</span><i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-list-check" aria-hidden="true"></i> <b><?= number_format($attentionTotal) ?></b> waiting for review</span>
    </div>

    <!-- Needs your attention -->
    <section aria-labelledby="rp-attn-h">
        <div class="rp-section-title"><h3 id="rp-attn-h"><i class="fa-solid fa-list-check" aria-hidden="true"></i> Needs your attention</h3></div>
        <?php if ($attentionTotal === 0): ?>
            <div class="rp-card rp-attn-clear"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> All caught up. Nothing is waiting for review.</div>
        <?php else: ?>
            <div class="rp-attn">
                <?php foreach ($attention as [$label, $icon, $href, $n, $hint]): ?>
                    <a class="rp-card<?= $n > 0 ? ' has-work' : '' ?>" href="<?= h($href) ?>">
                        <span class="rp-tile" aria-hidden="true"><i class="fa-solid <?= h($icon) ?>"></i></span>
                        <span><strong><?= number_format($n) ?></strong><span class="lbl"><?= h($label) ?></span><small><?= h($hint) ?></small></span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <!-- Mobility -->
    <section aria-labelledby="rp-mob-h">
        <div class="rp-section-title"><h3 id="rp-mob-h"><i class="fa-solid fa-plane" aria-hidden="true"></i> Mobility</h3></div>
        <div class="rp-stats">
            <div class="rp-card rp-stat">
                <span class="rp-tile" aria-hidden="true"><i class="fa-solid fa-plane-departure"></i></span>
                <div><h4>Outbound Students</h4><div class="num"><?= number_format($outboundStudents) ?></div>
                    <a href="?page=outbound_students">View outbound participants <i class="fa fa-arrow-right"></i></a></div>
            </div>
            <div class="rp-card rp-stat">
                <span class="rp-tile" aria-hidden="true"><i class="fa-solid fa-chalkboard-user"></i></span>
                <div><h4>Outbound Faculty</h4><div class="num"><?= number_format($outboundFaculty) ?></div>
                    <a href="?page=outbound_students">View outbound participants <i class="fa fa-arrow-right"></i></a></div>
            </div>
            <div class="rp-card rp-stat">
                <span class="rp-tile" aria-hidden="true"><i class="fa-solid fa-graduation-cap"></i></span>
                <div><h4>Programs</h4><div class="num"><?= number_format($totalPrograms) ?></div>
                    <button type="button" class="rp-linkbtn" data-open-modal><i class="fa fa-chart-pie"></i> Breakdown by type</button></div>
            </div>
            <div class="rp-card rp-stat">
                <span class="rp-tile" aria-hidden="true"><i class="fa-solid fa-plane-arrival"></i></span>
                <div><h4>Inbound Students</h4><div class="num"><?= number_format($inboundStudents) ?></div>
                    <?php if ($inboundRecords['student']['here'] > 0): ?><span class="sub"><?= (int)$inboundRecords['student']['here'] ?> at PSU now</span><?php endif; ?>
                    <a href="?page=inbound_students">View inbound participants <i class="fa fa-arrow-right"></i></a></div>
            </div>
            <div class="rp-card rp-stat">
                <span class="rp-tile" aria-hidden="true"><i class="fa-solid fa-user-tie"></i></span>
                <div><h4>Inbound Faculty</h4><div class="num"><?= number_format($inboundFaculty) ?></div>
                    <?php if ($inboundStaff > 0 || $inboundRecords['faculty']['here'] > 0): ?>
                        <span class="sub"><?= h(implode(' · ', array_filter([
                            $inboundRecords['faculty']['here'] > 0 ? (int)$inboundRecords['faculty']['here'] . ' at PSU now' : '',
                            $inboundStaff > 0 ? '+' . (int)$inboundStaff . ' non-teaching staff' : '',
                        ]))) ?></span>
                    <?php endif; ?>
                    <a href="?page=inbound_students">View inbound participants <i class="fa fa-arrow-right"></i></a></div>
            </div>
            <div class="rp-card rp-stat">
                <span class="rp-tile" aria-hidden="true"><i class="fa-solid fa-handshake"></i></span>
                <div><h4>Partners</h4><div class="num"><?= number_format($totalPartners) ?></div>
                    <a href="?page=partners">View all partners <i class="fa fa-arrow-right"></i></a></div>
            </div>
        </div>
    </section>

    <!-- Recent applications + status -->
    <div class="rp-cols">
        <section class="rp-card" aria-labelledby="rp-recent-h" style="overflow:hidden">
            <div class="rp-card-head rp-section-title" style="margin:0"><h3 id="rp-recent-h"><i class="fa-regular fa-file-lines" aria-hidden="true"></i> Recent Applications</h3></div>
            <?php if (empty($recentApplications)): ?>
                <div class="rp-empty">No applications yet.</div>
            <?php else: ?>
                <table class="rp-table">
                    <thead><tr><th>Applicant</th><th>Program</th><th>Applied</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($recentApplications as $app):
                        $name = trim((string)($app['applicant_name'] ?? '')) ?: 'Unknown';
                        $ini = '';
                        foreach (explode(' ', $name) as $part) { if ($part !== '') $ini .= mb_strtoupper(mb_substr($part, 0, 1)); if (mb_strlen($ini) >= 2) break; }
                        $st = strtolower(str_replace(' ', '_', trim((string)$app['status']))) ?: 'submitted'; ?>
                        <tr onclick="location.href='?page=applications'" title="Open Applications">
                            <td><div class="rp-person"><span class="rp-av" aria-hidden="true"><?= h($ini ?: '?') ?></span><span><strong><?= h($name) ?></strong><small><?= h(ucfirst(strtolower((string)($app['mobility_type'] ?: 'Outbound')))) ?></small></span></div></td>
                            <td><?= h($app['program_name'] ?? '—') ?></td>
                            <td class="rp-muted" style="white-space:nowrap"><?= !empty($app['created_at']) ? h(date('M j, Y', strtotime((string)$app['created_at']))) : '—' ?></td>
                            <td><span class="rp-badge is-<?= h($st) ?>"><?= h(ucwords(str_replace('_', ' ', $st))) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <div class="rp-foot"><a href="?page=applications">View all applications <i class="fa fa-arrow-right"></i></a></div>
            <?php endif; ?>
        </section>

        <section class="rp-card" aria-labelledby="rp-status-h">
            <div class="rp-card-head rp-section-title" style="margin:0"><h3 id="rp-status-h"><i class="fa-solid fa-chart-simple" aria-hidden="true"></i> Application Status</h3></div>
            <div class="rp-status">
                <?php if (empty($mobilityStatuses)): ?>
                    <div class="rp-empty">No application data yet.</div>
                <?php else: foreach ($mobilityStatuses as $ms):
                    $sKey = strtolower(str_replace(' ', '_', trim((string)$ms['status']))) ?: 'submitted';
                    $sPct = round((int)$ms['cnt'] / $statusTotal * 100, 1); ?>
                    <div class="rp-srow s-<?= h($sKey) ?>">
                        <span class="lbl"><?= h(str_replace('_', ' ', $sKey)) ?></span>
                        <span class="rp-bar" role="img" aria-label="<?= h($sPct) ?>%"><span style="width: <?= h($sPct) ?>%"></span></span>
                        <span class="cnt"><?= (int)$ms['cnt'] ?></span>
                    </div>
                <?php endforeach; endif; ?>
            </div>
        </section>
    </div>

    <!-- Accreditation reports -->
    <section class="rp-card" aria-labelledby="rp-rep-h">
        <div class="rp-card-head">
            <div class="rp-section-title" style="margin:0"><h3 id="rp-rep-h"><i class="fa-solid fa-award" aria-hidden="true"></i> Accreditation &amp; Documentation Reports</h3></div>
            <p>Download required documentation for institutional accreditation, evaluation, and reporting.</p>
        </div>
        <?php if (!$canDownloadReports): ?>
            <div class="rp-empty" style="text-align:left;padding-top:0">Report downloads are available to coordinators and administrators.</div>
        <?php else: ?>
            <div class="rp-reports">
                <div class="rp-report">
                    <span class="rp-tile" aria-hidden="true"><i class="fa-solid fa-file-invoice"></i></span>
                    <h4>Evaluation Reports</h4>
                    <p>Annual performance and mobility evaluations.</p>
                    <a href="report_download.php?type=evaluation" class="rp-btn"><i class="fa fa-download"></i> Download PDF</a>
                </div>
                <div class="rp-report">
                    <span class="rp-tile" aria-hidden="true"><i class="fa-solid fa-book-open"></i></span>
                    <h4>Narrative Reports</h4>
                    <p>Participants' weekly activity reports and the office's feedback.</p>
                    <a href="report_download.php?type=narrative" class="rp-btn"><i class="fa fa-download"></i> Download PDF</a>
                </div>
                <div class="rp-report">
                    <span class="rp-tile" aria-hidden="true"><i class="fa-solid fa-images"></i></span>
                    <h4>Pictures / Documentation</h4>
                    <p>Visual evidence of programs and events.</p>
                    <a href="report_download.php?type=pictures" class="rp-btn"><i class="fa fa-file-zipper"></i> Download ZIP</a>
                </div>
            </div>
        <?php endif; ?>
    </section>
</div>

<!-- PROGRAM BREAKDOWN MODAL -->
<div id="programModal" class="rp-modal" role="dialog" aria-modal="true" aria-labelledby="rp-modal-h">
    <div class="rp-modal-box">
        <div class="rp-modal-head">
            <h3 id="rp-modal-h">Programs by Type</h3>
            <button type="button" class="rp-modal-close" data-close-modal aria-label="Close"><i class="fa fa-times"></i></button>
        </div>
        <div class="rp-modal-body">
            <?php if (empty($programTypes)): ?>
                <div class="rp-empty">No program data yet.</div>
            <?php else: foreach ($programTypes as $pt):
                $pPct = round((int)$pt['cnt'] / max(1, $totalPrograms) * 100, 1); ?>
                <div class="rp-srow">
                    <span class="lbl"><?= h($pt['type_name']) ?></span>
                    <span class="rp-bar"><span style="width: <?= h($pPct) ?>%"></span></span>
                    <span class="cnt"><?= (int)$pt['cnt'] ?></span>
                </div>
            <?php endforeach; endif; ?>
        </div>
        <div class="rp-modal-foot"><button type="button" data-close-modal>Close</button></div>
    </div>
</div>

<script>
(function () {
    var modal = document.getElementById('programModal');
    function open() { modal.classList.add('open'); document.body.style.overflow = 'hidden'; }
    function close() { modal.classList.remove('open'); document.body.style.overflow = ''; }
    document.querySelectorAll('[data-open-modal]').forEach(function (b) { b.addEventListener('click', open); });
    modal.addEventListener('click', function (e) { if (e.target === modal || e.target.closest('[data-close-modal]')) close(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
})();
</script>