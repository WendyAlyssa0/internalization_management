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
$hour = (int)date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
?>

<style>
    /* S34 Dashboard Cards Layout */
    .dashboard-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
        gap: 20px;
        margin-bottom: 30px;
    }
    .stat-card {
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        padding: 20px;
        box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);
        display: flex;
        align-items: center;
        gap: 16px;
        position: relative;
        overflow: hidden;
    }
    .stat-icon {
        width: 48px; height: 48px;
        border-radius: 12px;
        display: flex; align-items: center; justify-content: center;
        font-size: 24px; flex-shrink: 0;
    }
    .stat-icon--blue   { background: #e0f2fe; color: #0284c7; }
    .stat-icon--green  { background: #dcfce7; color: #16a34a; }
    .stat-icon--purple { background: #f3e8ff; color: #7e22ce; }
    .stat-icon--orange { background: #ffedd5; color: #ea580c; }
    .stat-icon--cyan   { background: #cffafe; color: #0891b2; }
    .stat-icon--pink   { background: #fce7f3; color: #db2777; }

    .stat-info h4 { margin: 0 0 4px; font-size: 0.85rem; color: #64748b; font-weight: 500; text-transform: uppercase; letter-spacing: 0.5px; }
    .stat-info h2 { margin: 0; font-size: 1.8rem; font-weight: 700; color: #0f172a; }
    .stat-info a { font-size: 0.8rem; color: #2563eb; text-decoration: none; display: inline-block; margin-top: 8px; font-weight: 600; cursor: pointer; }
    .stat-info a:hover { text-decoration: underline; }

    /* S34 Bottom Grid */
    .dashboard-bottom {
        display: grid;
        grid-template-columns: 1fr;
        gap: 20px;
    }
    @media (max-width: 900px) { .dashboard-bottom { grid-template-columns: 1fr; } }

    .panel-card {
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        padding: 20px;
        box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);
    }
    .panel-card h3 {
        margin: 0 0 16px;
        font-size: 1rem;
        font-weight: 600;
        color: #0f172a;
        padding-bottom: 12px;
        border-bottom: 1px solid #e2e8f0;
    }

    .status-row { display: flex; justify-content: space-between; align-items: center; padding: 10px 0; border-bottom: 1px solid #f1f5f9; font-size: 0.875rem; }
    .status-row:last-child { border-bottom: none; }
    .status-label { color: #475569; font-weight: 500; text-transform: capitalize; }
    .status-count { font-weight: 700; color: #0f172a; background: #f1f5f9; padding: 2px 10px; border-radius: 20px; font-size: 0.8rem; }

    .recent-table { width: 100%; border-collapse: collapse; font-size: 0.875rem; }
    .recent-table th { text-align: left; padding: 10px 0; color: #64748b; font-weight: 600; border-bottom: 1px solid #e2e8f0; font-size: 0.8rem; text-transform: uppercase; }
    .recent-table td { padding: 12px 0; border-bottom: 1px solid #f1f5f9; color: #334155; }

    .badge-status { font-size: 0.75rem; padding: 2px 8px; border-radius: 12px; font-weight: 600; text-transform: capitalize; background: #f1f5f9; color: #475569; }
    .badge-status--approved  { background: #dcfce7; color: #15803d; }
    .badge-status--pending   { background: #fef9c3; color: #a16207; }
    .badge-status--rejected  { background: #fee2e2; color: #b91c1c; }
    .badge-status--submitted { background: #e0f2fe; color: #0369a1; }

    /* S35 Accreditation Reports Grid */
    .accreditation-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
        gap: 20px;
        margin-top: 16px;
    }
    .accreditation-card {
        border: 1px dashed #cbd5e1;
        border-radius: 10px;
        padding: 24px;
        text-align: center;
        background: #f8fafc;
        transition: all 0.2s;
    }
    .accreditation-card:hover { border-color: #2563eb; background: #eff6ff; }
    .accreditation-card i { font-size: 2rem; color: #94a3b8; margin-bottom: 12px; }
    .accreditation-card h4 { margin: 0 0 8px; font-size: 1rem; color: #0f172a; }
    .accreditation-card p { margin: 0 0 16px; font-size: 0.8rem; color: #64748b; }
    .accreditation-card .btn-download {
        display: inline-flex; align-items: center; gap: 6px;
        padding: 8px 16px; border-radius: 6px; font-size: 0.8rem;
        font-weight: 600; color: #fff; background: #2563eb; text-decoration: none;
    }
    .accreditation-card .btn-download:hover { background: #1d4ed8; }

    /* Modal Styles */
    .modal-backdrop {
        display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0;
        background: rgba(15, 23, 42, 0.5); backdrop-filter: blur(4px);
        z-index: 9999; align-items: center; justify-content: center; padding: 20px;
    }
    .modal-backdrop.open { display: flex; }
    .modal-box {
        background: #fff; border-radius: 12px; width: 100%; max-width: 440px;
        box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1); padding: 24px;
    }
    .modal-header { display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #e2e8f0; padding-bottom: 12px; margin-bottom: 16px; }
    .modal-header h3 { margin: 0; font-size: 1.1rem; color: #0f172a; }
    .modal-close { background: none; border: none; font-size: 1.2rem; color: #64748b; cursor: pointer; }
</style>

<?php /* Same blue as the public website, sign-in pages and applicant portal: #2f62c9 → #1d3f93, gold #f0b429. */ ?>
<style>
    .rp-head { display: flex; justify-content: space-between; align-items: flex-end; gap: 16px; flex-wrap: wrap; margin-bottom: 22px; padding-bottom: 16px; border-bottom: 1px solid #d3ddef; position: relative; }
    .rp-head::after { content: ""; position: absolute; left: 0; bottom: -1px; width: 120px; height: 3px; border-radius: 3px; background: linear-gradient(90deg, #1d3f93, #2f62c9 60%, #f0b429); }
    .rp-head h2 { margin: 0 0 4px; font-size: 1.6rem; font-weight: 800; color: #0c1f4a; letter-spacing: -.02em; }
    .rp-head p { margin: 0; color: #475569; font-size: .92rem; }
    .rp-head-pills { display: flex; gap: 8px; flex-wrap: wrap; }
    .rp-pill { display: inline-flex; align-items: center; gap: 8px; padding: 8px 14px; border-radius: 999px; background: #fff; border: 1px solid #d3ddef; color: #1d3f93; font-size: .82rem; font-weight: 700; box-shadow: 0 6px 16px -12px rgba(29, 63, 147, .5); }
    .rp-pill i { color: #b98512; }
    .rp-pill strong { color: #0c1f4a; font-variant-numeric: tabular-nums; }
    .dashboard-grid .stat-card { border-color: #d3ddef; border-radius: 16px; transition: transform .2s, box-shadow .2s, border-color .2s; animation: rpIn .45s ease both; }
    .dashboard-grid .stat-card::before { content: ""; position: absolute; left: 0; right: 0; top: 0; height: 4px; background: linear-gradient(90deg, #1d3f93, #2f62c9 55%, #f0b429); }
    .dashboard-grid .stat-card:nth-child(2) { animation-delay: .05s; } .dashboard-grid .stat-card:nth-child(3) { animation-delay: .1s; }
    .dashboard-grid .stat-card:nth-child(4) { animation-delay: .15s; } .dashboard-grid .stat-card:nth-child(n+5) { animation-delay: .2s; }
    .dashboard-grid .stat-card:hover { transform: translateY(-3px); border-color: #b9c9ea; box-shadow: 0 20px 36px -22px rgba(29, 63, 147, .55); }
    .dashboard-grid .stat-icon { width: 54px; height: 54px; border-radius: 14px; background: linear-gradient(160deg, #2f62c9, #1d3f93) !important; color: #f0b429 !important; box-shadow: 0 10px 20px -10px rgba(29, 63, 147, .8); transition: transform .25s; }
    .dashboard-grid .stat-card:hover .stat-icon { transform: rotate(-6deg) scale(1.06); }
    .dashboard-grid .stat-icon--green, .dashboard-grid .stat-icon--orange { background: linear-gradient(160deg, #f6cf6b, #f0b429) !important; color: #0c1f4a !important; box-shadow: 0 10px 20px -10px rgba(240, 180, 41, .8); }
    .stat-info h4 { color: #475569; font-weight: 700; font-size: .75rem; letter-spacing: .08em; }
    .stat-info h2 { color: #0c1f4a; font-size: 2rem; font-variant-numeric: tabular-nums; }
    .stat-info a { color: #1d3f93; }
    /* Six cards: always 3 per row (2 rows), 2 per row on tablets, 1 on phones; same height per row */
    .dashboard-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); align-items: stretch; }
    .dashboard-grid .stat-card { height: 100%; }
    @media (max-width: 1100px) { .dashboard-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 640px)  { .dashboard-grid { grid-template-columns: 1fr; } }
    .stat-info .rp-sub { display: block; margin-top: 2px; font-size: .76rem; font-weight: 600; color: #047857; }

    .panel-card { border-color: #d3ddef; border-radius: 16px; position: relative; overflow: hidden; }
    .panel-card::before { content: ""; position: absolute; left: 0; right: 0; top: 0; height: 4px; background: linear-gradient(90deg, #1d3f93, #2f62c9 55%, #f0b429); }
    .panel-card h3 { display: flex; align-items: center; gap: 10px; color: #0c1f4a; font-weight: 800; }
    .panel-card h3 > i { width: 32px; height: 32px; display: inline-grid; place-items: center; border-radius: 50%; background: linear-gradient(160deg, #2f62c9, #1d3f93); color: #f0b429; font-size: .8rem; }
    .recent-table tbody tr { cursor: pointer; transition: background .2s; }
    .recent-table tbody tr:hover { background: #eef3fb; }
    .recent-table td:first-child, .recent-table th:first-child { padding-left: 10px; }
    .recent-table td small { color: #64748b; font-size: .78rem; }
    .badge-status--under_review, .badge-status--traveling { background: #eef3fb; color: #1d3f93; }
    .badge-status--completed { background: #0c1f4a; color: #fff; }
    .rp-link { font-size: .82rem; color: #1d3f93 !important; text-decoration: none; font-weight: 700; }
    .rp-link:hover { text-decoration: underline; }

    .status-row { display: grid; grid-template-columns: 150px 1fr auto; gap: 14px; }
    .status-bar { height: 10px; border-radius: 99px; background: #e8edf6; overflow: hidden; }
    .status-bar span { display: block; height: 100%; border-radius: 99px; background: linear-gradient(90deg, #2f62c9, #1d3f93); transform-origin: left; animation: rpGrow .9s ease both; }
    .status-row.s-approved .status-bar span, .status-row.s-completed .status-bar span { background: linear-gradient(90deg, #22c55e, #15803d); }
    .status-row.s-rejected .status-bar span { background: linear-gradient(90deg, #f87171, #dc2626); }
    .status-row.s-pending .status-bar span, .status-row.s-submitted .status-bar span { background: linear-gradient(90deg, #f6cf6b, #f0b429); }
    .status-count { background: #eef3fb; color: #1d3f93; }

    .accreditation-card { border-color: #c4d2ec; background: #f7f9fc; border-radius: 14px; transition: transform .2s, border-color .2s, background .2s; }
    .accreditation-card:hover { transform: translateY(-3px); border-color: #2f62c9; background: #eef3fb; }
    .accreditation-card i { color: #2f62c9; }
    .accreditation-card .btn-download { background: linear-gradient(160deg, #2f62c9, #1d3f93); border-radius: 999px; }
    .accreditation-card .btn-download i { color: #f0b429; font-size: 1em; margin: 0; }
    .modal-box { border-top: 4px solid #f0b429; border-radius: 16px; }

    @keyframes rpIn    { from { opacity: 0; translate: 0 10px; } to { opacity: 1; translate: 0 0; } }
    @keyframes rpGrow  { from { transform: scaleX(0); } to { transform: scaleX(1); } }
    @media (max-width: 600px) { .status-row { grid-template-columns: 1fr auto; } .status-bar { grid-column: 1 / -1; grid-row: 2; } }
    @media (prefers-reduced-motion: reduce) {
        .dashboard-grid .stat-card, .status-bar span { animation: none; }
        .dashboard-grid .stat-card:hover, .accreditation-card:hover, .dashboard-grid .stat-card:hover .stat-icon { transform: none; }
    }
</style>

<div class="rp-head">
    <div>
        <h2>Dashboard Overview</h2>
        <p><?= h($greeting) ?>, <?= h($_SESSION['first_name'] ?? 'Administrator') ?>. Here is your mobility snapshot.</p>
    </div>
    <div class="rp-head-pills">
        <span class="rp-pill"><i class="fa-regular fa-calendar"></i> <?= h(date('D, M j, Y')) ?></span>
        <span class="rp-pill"><i class="fa-solid fa-earth-asia"></i> <strong data-count="<?= (int)$totalMobility ?>"><?= number_format($totalMobility) ?></strong> in mobility</span>
    </div>
</div>

<!-- S34: Top Stat Cards -->
<div class="dashboard-grid">
    <div class="stat-card accent-blue">
        <div class="stat-icon stat-icon--blue"><i class="fa-solid fa-handshake"></i></div>
        <div class="stat-info">
            <h4>Total Partners</h4>
            <h2 data-count="<?= (int)$totalPartners ?>"><?= number_format($totalPartners) ?></h2>
            <a href="?page=partners">View all partners <i class="fa fa-arrow-right"></i></a>
        </div>
    </div>

    <div class="stat-card accent-green">
        <div class="stat-icon stat-icon--green"><i class="fa-solid fa-graduation-cap"></i></div>
        <div class="stat-info">
            <h4>Total Programs</h4>
            <h2 data-count="<?= (int)$totalPrograms ?>"><?= number_format($totalPrograms) ?></h2>
            <a href="javascript:void(0)" onclick="openProgramModal()"><i class="fa fa-chart-pie"></i> Breakdown by type</a>
        </div>
    </div>

    <div class="stat-card accent-purple">
        <div class="stat-icon stat-icon--purple"><i class="fa-solid fa-plane-departure"></i></div>
        <div class="stat-info">
            <h4>Outbound Students</h4>
            <h2 data-count="<?= (int)$outboundStudents ?>"><?= number_format($outboundStudents) ?></h2>
        </div>
    </div>

    <div class="stat-card accent-teal">
        <div class="stat-icon stat-icon--cyan"><i class="fa-solid fa-plane-arrival"></i></div>
        <div class="stat-info">
            <h4>Inbound Students</h4>
            <h2 data-count="<?= (int)$inboundStudents ?>"><?= number_format($inboundStudents) ?></h2>
            <?php if ($inboundRecords['student']['here'] > 0): ?><small class="rp-sub"><?= (int)$inboundRecords['student']['here'] ?> at PSU now</small><?php endif; ?>
            <a href="?page=inbound_students">View inbound participants <i class="fa fa-arrow-right"></i></a>
        </div>
    </div>

    <div class="stat-card accent-orange">
        <div class="stat-icon stat-icon--orange"><i class="fa-solid fa-chalkboard-user"></i></div>
        <div class="stat-info">
            <h4>Outbound Faculty</h4>
            <h2 data-count="<?= (int)$outboundFaculty ?>"><?= number_format($outboundFaculty) ?></h2>
        </div>
    </div>

    <div class="stat-card" style="--accent:#db2777;">
        <div class="stat-icon stat-icon--pink"><i class="fa-solid fa-user-tie"></i></div>
        <div class="stat-info">
            <h4>Inbound Faculty</h4>
            <h2 data-count="<?= (int)$inboundFaculty ?>"><?= number_format($inboundFaculty) ?></h2>
            <?php if ($inboundStaff > 0 || $inboundRecords['faculty']['here'] > 0): ?>
                <small class="rp-sub"><?= implode(' · ', array_filter([
                    $inboundRecords['faculty']['here'] > 0 ? (int)$inboundRecords['faculty']['here'] . ' at PSU now' : '',
                    $inboundStaff > 0 ? '+' . (int)$inboundStaff . ' non-teaching staff' : '',
                ])) ?></small>
            <?php endif; ?>
            <a href="?page=inbound_students">View inbound participants <i class="fa fa-arrow-right"></i></a>
        </div>
    </div>
</div>

<!-- U13: Recent applications directly under the overview cards -->
<div class="panel-card" style="margin-bottom:20px;">
    <h3><i class="fa-regular fa-file-lines" aria-hidden="true"></i> Recent Applications</h3>
    <?php if (empty($recentApplications)): ?>
        <p style="color:#94a3b8; font-size:0.875rem;">No recent applications found.</p>
    <?php else: ?>
        <table class="recent-table">
            <thead>
                <tr>
                    <th>Applicant</th>
                    <th>Program</th>
                    <th>Applied</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($recentApplications as $app): ?>
                    <?php $statusClass = 'badge-status--' . strtolower(str_replace(' ', '_', (string)$app['status'])); ?>
                    <tr onclick="location.href='?page=applications'" title="Open Applications">
                        <td><strong><?= h($app['applicant_name'] ?? 'Unknown') ?></strong></td>
                        <td><?= h($app['program_name'] ?? 'N/A') ?></td>
                        <td><small><?= !empty($app['created_at']) ? h(date('M j, Y', strtotime((string)$app['created_at']))) : '—' ?></small></td>
                        <td><span class="badge-status <?= h($statusClass) ?>"><?= h(str_replace('_', ' ', (string)$app['status'])) ?></span></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <div style="text-align:right; margin-top:12px;">
            <a href="?page=applications" class="rp-link">View all applications <i class="fa fa-arrow-right"></i></a>
        </div>
    <?php endif; ?>
</div>

<!-- Mobility status -->
<div class="dashboard-bottom">
    <div class="panel-card">
        <h3><i class="fa-solid fa-chart-simple" aria-hidden="true"></i> Application Status</h3>
        <?php if (empty($mobilityStatuses)): ?>
            <p style="color:#94a3b8; font-size:0.875rem;">No application data available yet.</p>
        <?php else: ?>
            <?php foreach ($mobilityStatuses as $ms):
                $sKey = strtolower(str_replace(' ', '_', trim((string)$ms['status']))) ?: 'submitted';
                $sPct = round((int)$ms['cnt'] / $statusTotal * 100, 1); ?>
                <div class="status-row s-<?= h($sKey) ?>">
                    <span class="status-label"><?= h(str_replace('_', ' ', (string)($ms['status'] ?: 'submitted'))) ?></span>
                    <span class="status-bar" role="img" aria-label="<?= h($sPct) ?>%"><span style="width: <?= h($sPct) ?>%"></span></span>
                    <span class="status-count"><?= h($ms['cnt']) ?></span>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<!-- S35: Accreditation Reports -->
<div class="panel-card" style="margin-top: 20px;">
    <h3><i class="fa-solid fa-award" aria-hidden="true"></i> Accreditation &amp; Documentation Reports</h3>
    <p style="margin:0 0 16px; font-size:0.875rem; color:#64748b;">Download required documentation for institutional accreditation, evaluation, and reporting.</p>

    <?php if (!$canDownloadReports): ?>
        <p style="color:#94a3b8; font-size:0.875rem;">Report downloads are available to coordinators and administrators.</p>
    <?php else: ?>
    <div class="accreditation-grid">
        <div class="accreditation-card">
            <i class="fa-solid fa-file-invoice"></i>
            <h4>Evaluation Reports</h4>
            <p>Annual performance and mobility evaluations.</p>
            <a href="report_download.php?type=evaluation" class="btn-download"><i class="fa fa-download"></i> Download PDF</a>
        </div>

        <div class="accreditation-card">
            <i class="fa-solid fa-book-open"></i>
            <h4>Narrative Reports</h4>
            <p>Participants' weekly activity reports and supervisor feedback.</p>
            <a href="report_download.php?type=narrative" class="btn-download"><i class="fa fa-download"></i> Download PDF</a>
        </div>

        <div class="accreditation-card">
            <i class="fa-solid fa-images"></i>
            <h4>Pictures / Documentation</h4>
            <p>Visual evidence of programs and events.</p>
            <a href="report_download.php?type=pictures" class="btn-download"><i class="fa fa-file-zipper"></i> Download ZIP</a>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- PROGRAM BREAKDOWN MODAL (S34) -->
<div id="programModal" class="modal-backdrop" onclick="closeProgramModalOutside(event)">
    <div class="modal-box">
        <div class="modal-header">
            <h3>Program Breakdown by Type</h3>
            <button class="modal-close" onclick="closeProgramModal()" aria-label="Close"><i class="fa fa-times"></i></button>
        </div>
        <div>
            <?php if (empty($programTypes)): ?>
                <p style="color:#94a3b8; font-size:0.875rem;">No program data available.</p>
            <?php else: ?>
                <?php foreach ($programTypes as $pt): ?>
                    <div class="status-row">
                        <span class="status-label"><?= h($pt['type_name']) ?></span>
                        <span class="status-count"><?= h($pt['cnt']) ?></span>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <div style="text-align:right; margin-top:20px;">
            <button class="btn-cancel" onclick="closeProgramModal()" style="padding:8px 16px; border-radius:6px; border:1px solid #cbd5e1; background:#fff; cursor:pointer;">Close</button>
        </div>
    </div>
</div>

<script>
    function openProgramModal() {
        document.getElementById('programModal').classList.add('open');
    }
    function closeProgramModal() {
        document.getElementById('programModal').classList.remove('open');
    }
    function closeProgramModalOutside(e) {
        if (e.target.id === 'programModal') closeProgramModal();
    }
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') closeProgramModal();
    });

    /* Numbers count up when the page opens (skipped when the device asks for less motion) */
    (function () {
        if (window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        document.querySelectorAll('[data-count]').forEach(function (el) {
            var end = parseInt(el.dataset.count, 10) || 0, t0 = null;
            if (end < 2) return;
            function step(ts) {
                if (!t0) t0 = ts;
                var p = Math.min(1, (ts - t0) / 900), v = Math.round(end * (1 - Math.pow(1 - p, 3)));
                el.textContent = v.toLocaleString();
                if (p < 1) requestAnimationFrame(step);
            }
            el.textContent = '0';
            requestAnimationFrame(step);
        });
    })();
</script>