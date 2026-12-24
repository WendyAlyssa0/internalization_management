<?php
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/role_helpers.php';
require_once __DIR__ . '/../config/trip_ui.php';   // the blue banner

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

// 1. Mobility counts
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

// 2. Recent applications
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

/* Needs your attention: work waiting for staff. Each count is its own query, so a missing
   table (older database) shows 0 instead of stopping the page. */
$countOf = static function (string $sql) use ($pdo): int {
    try { return (int)$pdo->query($sql)->fetchColumn(); } catch (Throwable $e) { return 0; }
};
$attention = [
    ['Applications', 'fa-file-circle-question', '?page=applications',
        $countOf("SELECT COUNT(*) FROM applications WHERE LOWER(TRIM(status)) IN ('submitted', 'under_review', 'pending', '')"),
        'Waiting for approval'],
    ['Documents', 'fa-folder-open', '?page=documents',
        $countOf("SELECT COUNT(*) FROM user_documents WHERE LOWER(TRIM(status)) IN ('pending', 'submitted', '')")
        + $countOf("SELECT COUNT(*) FROM applicant_passports WHERE file_path IS NOT NULL AND file_path <> '' AND LOWER(TRIM(status)) IN ('pending', 'submitted', '')"),
        'Waiting for a check'],
    ['Weekly reports', 'fa-comment-dots', '?page=activity_reports&view=reply',
        $countOf("SELECT COUNT(*) FROM activity_monitoring WHERE supervisor_feedback IS NULL OR TRIM(supervisor_feedback) = ''"),
        'Waiting for a reply'],
    ['Final reports', 'fa-flag-checkered', '?page=activity_reports&view=review',
        $countOf("SELECT COUNT(*) FROM post_program_submissions WHERE LOWER(TRIM(status)) IN ('pending', 'submitted', '')"),
        'Waiting for approval'],
];
$attentionTotal = array_sum(array_column($attention, 3));

$hour = (int)date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');

/* People in mobility: [group, how many, at PSU today, page] */
$people = [
    ['Students going abroad', $outboundStudents, 0, 'outbound_students'],
    ['Faculty going abroad', $outboundFaculty, 0, 'outbound_students'],
    ['Students coming to PSU', $inboundStudents, $inboundRecords['student']['here'], 'inbound_students'],
    ['Faculty coming to PSU', $inboundFaculty, $inboundRecords['faculty']['here'], 'inbound_students'],
];
if ($inboundStaff > 0) $people[] = ['Staff coming to PSU', $inboundStaff, $inboundRecords['non-teaching']['here'], 'inbound_students'];

/* Reports to download: [name, what is inside, icon, type for report_download.php, file] */
$downloads = [
    ['Evaluation', 'Yearly performance and mobility', 'fa-chart-column', 'evaluation', 'PDF'],
    ['Narrative', 'Weekly reports and your replies', 'fa-file-lines', 'narrative', 'PDF'],
    ['Photos', 'Pictures of programs and events', 'fa-images', 'pictures', 'ZIP'],
];
?>

<link rel="stylesheet" href="../asset/css/admin/reports.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/reports.css') ?>">

<div class="tp dash">
    <?= tripBanner([
        'tag'   => date('l, M j, Y'),
        'title' => [$greeting . ',', trim((string)($_SESSION['first_name'] ?? '')) ?: 'Administrator', '!'],
        'text'  => $attentionTotal === 0 ? 'All caught up. Nothing is waiting for you.'
                 : number_format($attentionTotal) . ($attentionTotal === 1 ? ' thing is' : ' things are') . ' waiting for you today.',
    ]) ?>

    <section aria-labelledby="dashWork">
        <div class="u-title"><h3 id="dashWork">Needs <em>your attention</em></h3></div>
        <div class="d-work">
            <?php foreach ($attention as [$label, $icon, $href, $n, $hint]): ?>
            <article class="u-card u-mini<?= $n > 0 ? '' : ' is-done' ?>">
                <span class="u-ico" aria-hidden="true"><i class="fa-solid <?= h($icon) ?>"></i></span>
                <b class="d-num"><?= number_format($n) ?></b>
                <h3><?= h($label) ?></h3>
                <p class="u-s"><?= h($hint) ?></p>
                <a class="u-btn is-full<?= $n > 0 ? '' : ' is-off' ?>" href="<?= h($href) ?>" aria-label="<?= h(($n > 0 ? 'Open ' : 'All done: ') . strtolower($label)) ?>"><?= $n > 0 ? 'Open' : 'All done' ?></a>
            </article>
            <?php endforeach; ?>
        </div>
    </section>

    <section aria-labelledby="dashRecent">
        <div class="u-title"><h3 id="dashRecent">Recent <em>applications</em></h3><a href="?page=applications">See all</a></div>
        <div class="u-card u-table">
            <?php if (!$recentApplications): ?>
            <div class="u-none"><span class="u-ico" aria-hidden="true"><i class="fa-regular fa-file-lines"></i></span><h3>No applications yet</h3><p class="u-s">New applications show here.</p></div>
            <?php else: ?>
            <table>
                <thead><tr><th>Applicant</th><th>Status</th><th>Program</th><th>Applied</th><th><span class="u-sr">Open</span></th></tr></thead>
                <tbody>
                <?php foreach ($recentApplications as $app):
                    $name = trim((string)($app['applicant_name'] ?? '')) ?: 'Unknown';
                    [$stLabel, $stClass] = adminAppStatus($app['status']);
                    $toReview = in_array($stLabel, ['New', 'In review'], true); ?>
                    <tr>
                        <td><span class="u-who"><span class="u-ava" aria-hidden="true"><?= h(adminInitials($name)) ?></span><span><b><?= h($name) ?></b><small><?= strtolower((string)$app['mobility_type']) === 'inbound' ? 'Coming to PSU' : 'Going abroad' ?></small></span></span></td>
                        <td><span class="u-tag <?= h($stClass) ?>"><?= h($stLabel) ?></span></td>
                        <td data-l="Program"><b><?= h($app['program_name'] ?: 'No program') ?></b></td>
                        <td data-l="Applied" class="is-line1"><?= !empty($app['created_at']) ? h(date('M j, Y', strtotime((string)$app['created_at']))) : 'No date' ?></td>
                        <td><span class="u-acts"><a class="u-btn is-small<?= $toReview ? '' : ' is-line' ?>" href="?page=applications&amp;open=<?= (int)$app['id'] ?>" aria-label="<?= ($toReview ? 'Review' : 'Open') ?> the application of <?= h($name) ?>"><?= $toReview ? 'Review' : 'Open' ?></a></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>
    </section>

    <div class="d-two">
        <section aria-labelledby="dashPeople">
            <div class="u-title"><h3 id="dashPeople">People <em>in mobility</em></h3></div>
            <div class="u-card u-table is-two">
                <table>
                    <thead><tr><th>Group</th><th class="is-num">People</th></tr></thead>
                    <tbody>
                    <?php foreach ($people as [$group, $n, $here, $to]): ?>
                        <tr><td><a href="?page=<?= h($to) ?>"><?= h($group) ?></a><?php if ($here > 0): ?><small><?= (int)$here ?> at PSU now</small><?php endif; ?></td><td class="is-num"><b><?= number_format($n) ?></b></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <?php if ($canDownloadReports): ?>
        <section aria-labelledby="dashFiles">
            <div class="u-title"><h3 id="dashFiles">Reports <em>to download</em></h3></div>
            <div class="u-card u-table is-two">
                <table>
                    <thead><tr><th>Report</th><th class="is-num">File</th></tr></thead>
                    <tbody>
                    <?php foreach ($downloads as [$title, $inside, $icon, $type, $file]): ?>
                        <tr>
                            <td><span class="u-who"><span class="u-ico" aria-hidden="true"><i class="fa-solid <?= h($icon) ?>"></i></span><span><b><?= h($title) ?></b><small><?= h($inside) ?></small></span></span></td>
                            <td><span class="u-acts"><a class="u-btn is-small is-line" href="report_download.php?type=<?= h($type) ?>" aria-label="Download <?= h($title) ?> as <?= h($file) ?>"><i class="fa-solid fa-download" aria-hidden="true"></i> <?= h($file) ?></a></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>
    </div>
</div>

