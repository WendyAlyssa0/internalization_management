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

<link rel="stylesheet" href="../asset/css/admin/reports.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/reports.css') ?>">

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

<script src="../asset/js/admin/reports.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/reports.js') ?>"></script>