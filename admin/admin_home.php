<?php
require_once __DIR__ . '/admin_staff_guard.php'; // user portal boundary: admin portal staff only

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/admin_role_helpers.php';
require_once __DIR__ . '/../config/trip_ui.php';   // the blue banner

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* =========================
   ACCESS CONTROL
   admin_dashboard.php only calls requireLogin(), so guard here.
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
   THE DASHBOARD
   1. title   2. number cards   3. Recent Applications   4. Mobility Status   5. reports to download
   The numbers come from admin/admin_report_data.php, the same as the Reports page.
=================================================== */
require_once __DIR__ . '/admin_report_data.php';

$filters   = reportFilters(['campus' => $_GET['campus'] ?? 0]);
$campusId  = $filters['campus'];
$ownCampus = adminCampusId() > 0;             // a Campus Coordinator: the campus is locked
$campuses  = reportCampuses($pdo);
$campusQ   = (!$ownCampus && $campusId) ? '&campus=' . $campusId : '';   // keeps the campus on the Applications page
$campusText = $campusId ? ($campuses[$campusId] ?? 'My campus') : 'All campuses';

$people   = reportPeople($pdo, $filters);
$moving   = reportMoving($people);
$programs = array_values(array_filter(reportPrograms($pdo, $filters), static fn($p) => $p['open']));
$partners = reportPartners($pdo);

/* ---------- Work waiting ---------- */
$countOf = static function (string $sql) use ($pdo): int {
    try { return (int)$pdo->query($sql)->fetchColumn(); } catch (Throwable $e) { return 0; }
};
$of = static fn(string $column): string => adminCampusSql($column, $campusId);
$attention = [
    ['Applications', '?page=applications' . $campusQ, 'Waiting for approval',
        $countOf("SELECT COUNT(*) FROM applications WHERE LOWER(TRIM(status)) IN ('submitted', 'under_review', 'pending', '')" . $of('applicant_id'))],
    ['Documents', '?page=documents', 'Waiting for a check',
        $countOf("SELECT COUNT(*) FROM user_documents WHERE LOWER(TRIM(status)) IN ('pending', 'submitted', '')" . $of('user_id'))
        + $countOf("SELECT COUNT(*) FROM applicant_passports WHERE file_path IS NOT NULL AND file_path <> '' AND LOWER(TRIM(status)) IN ('pending', 'submitted', '')" . $of('user_id'))],
    ['Weekly reports', '?page=activity_reports&view=reply', 'Waiting for a reply',
        $countOf("SELECT COUNT(*) FROM activity_monitoring WHERE (supervisor_feedback IS NULL OR TRIM(supervisor_feedback) = '')" . $of('student_id'))],
    ['Final reports', '?page=activity_reports&view=review', 'Waiting for approval',
        $countOf("SELECT COUNT(*) FROM post_program_submissions WHERE LOWER(TRIM(status)) IN ('pending', 'submitted', '')" . $of('user_id'))],
];
if (!canManageActivities() && !isAdmin()) $attention = array_slice($attention, 0, 2);   // approving officials do not have the Post-program page
$waiting = array_sum(array_column($attention, 3));

/* ---------- Who is going out and who is coming in ---------- */
$outbound = array_values(array_filter($moving, static fn($r) => $r['dir'] === 'Outbound'));
$inbound  = array_values(array_filter($moving, static fn($r) => $r['dir'] === 'Inbound'));

/* ---------- Applications in each status ---------- */
$byStatus = [];
foreach (reportRows($pdo, "SELECT LOWER(TRIM(a.status)) AS s, COUNT(*) AS n FROM applications a WHERE 1 = 1" . $of('a.applicant_id') . ' GROUP BY LOWER(TRIM(a.status))') as $r) {
    $s = in_array($r['s'], ['', 'pending'], true) ? 'submitted' : (string)$r['s'];
    $byStatus[$s] = ($byStatus[$s] ?? 0) + (int)$r['n'];
}

$recentApplications = $pdo->query("
    SELECT a.id, a.status, CONCAT(u.first_name, ' ', u.last_name) AS applicant_name, p.program_name
    FROM applications a
    LEFT JOIN users u ON a.applicant_id = u.id
    LEFT JOIN programs p ON a.program_id = p.id
    WHERE 1 = 1" . $of('a.applicant_id') . "
    ORDER BY a.created_at DESC, a.id DESC
    LIMIT 5
")->fetchAll(PDO::FETCH_ASSOC);

/* ---------- The cards ---------- */
$students = static fn(array $rows): int => count(array_filter($rows, static fn($r) => stripos((string)$r['group'], 'student') !== false));
$seeMoving = canManageActivities() || isAdmin();
$allPrograms = reportPrograms($pdo, $filters);
$cards = [   // name, icon, number, page, link, may open
    ['Total Partners', 'fa-handshake', count($partners), 'partners', 'View all partners', canManagePartners()],
    ['Total Programs', 'fa-graduation-cap', count($allPrograms), 'programs', 'View all programs', canManagePrograms()],
    ['Outbound Students', 'fa-plane-departure', $students($outbound), 'outbound_students', '', $seeMoving],
    ['Inbound Students', 'fa-plane-arrival', $students($inbound), 'inbound_students', '', $seeMoving],
    ['Outbound Faculty', 'fa-person-chalkboard', count($outbound) - $students($outbound), 'outbound_students', '', $seeMoving],
    ['Inbound Faculty', 'fa-user-tie', count($inbound) - $students($inbound), 'inbound_students', '', $seeMoving],
];

/* The campus box beside the title */
ob_start();
if ($ownCampus): ?>
<span class="k-campus" title="Your account works with this campus only"><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= h($campusText) ?> <i class="fa-solid fa-lock" aria-hidden="true"></i></span>
<?php else: ?>
<form method="GET" class="k-campus"><i class="fa-solid fa-location-dot" aria-hidden="true"></i>
    <input type="hidden" name="page" value="home">
    <select name="campus" aria-label="Campus" data-send>
        <option value="0">All campuses</option>
        <?php foreach ($campuses as $id => $name): ?><option value="<?= (int)$id ?>"<?= $campusId === (int)$id ? ' selected' : '' ?>><?= h($name) ?></option><?php endforeach; ?>
    </select><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></form>
<?php endif;
$campusBox = (string)ob_get_clean();
?>

<div class="tp mk dash">
    <?= adminHead(['Dashboard', 'Overview'], 'Welcome back, ' . (trim((string)($_SESSION['first_name'] ?? '')) ?: 'Administrator') . '. Here is your mobility snapshot.') ?>

    <div class="c-cards n-cards">
        <?php foreach ($cards as [$label, $icon, $n, $to, $link, $mayOpen]): ?>
        <?= $mayOpen ? '<a class="c-card" href="?page=' . h($to) . '">' : '<div class="c-card">' ?><i class="fa-solid <?= $icon ?>" aria-hidden="true"></i><span><small><?= h($label) ?></small><b><?= number_format($n) ?></b><?php if ($mayOpen && $link !== ''): ?><em><?= h($link) ?> <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></em><?php endif; ?></span><?= $mayOpen ? '</a>' : '</div>' ?>

        <?php endforeach; ?>
    </div>

    <section class="o-box">
        <h3>Recent Applications</h3>
        <?php if (!$recentApplications): ?><p class="k-none">No applications yet. New ones show here.</p><?php else: ?>
        <table class="o-table">
            <thead><tr><th>Applicant</th><th>Program</th><th>Status</th></tr></thead>
            <tbody>
            <?php foreach ($recentApplications as $app): [$stLabel, $stClass] = adminAppStatus($app['status']); ?>
                <tr><td><a href="?page=applications&amp;open=<?= (int)$app['id'] ?>"><?= h(trim((string)($app['applicant_name'] ?? '')) ?: 'Unknown') ?></a></td><td><?= h($app['program_name'] ?: 'No program') ?></td><td><span class="u-tag <?= h($stClass) ?>"><?= h($stLabel) ?></span></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
        <p class="o-more"><a href="?page=applications<?= h($campusQ) ?>">View all applications <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a></p>
    </section>

    <section class="o-box">
        <h3>Mobility Status <?= $campusBox ?></h3>
        <?php if (!$byStatus): ?><p class="k-none">No applications yet.</p><?php endif; ?>
        <ul class="o-list">
            <?php foreach ($byStatus as $status => $n): ?>
            <li><span><?= h(adminAppStatus($status)[0]) ?></span><b><?= number_format($n) ?></b></li>
            <?php endforeach; ?>
            <?php foreach ($attention as [$label, $to, $text, $n]): if ($n < 1 || $label === 'Applications') continue; ?>
            <li><a href="<?= h($to) ?>"><?= h($label) ?>: <?= h(strtolower($text)) ?></a><b class="is-wait"><?= number_format($n) ?></b></li>
            <?php endforeach; ?>
        </ul>
    </section>

    <?php if (canDownloadReports()): ?>
    <section class="o-box">
        <h3>Accreditation &amp; Documentation Reports</h3>
        <p class="o-text">Download required documentation for institutional accreditation, evaluation, and reporting.</p>
        <div class="o-files">
            <?php foreach ([['fa-file-lines', 'Evaluation Reports', 'Annual performance and mobility evaluations.', 'evaluation'], ['fa-book-open', 'Narrative Reports', 'Descriptive summaries of internationalization efforts.', 'narrative'], ['fa-images', 'Pictures / Documentation', 'Visual evidence of programs and events.', 'pictures']] as [$icon, $name, $text, $type]): ?>
            <div><i class="fa-solid <?= $icon ?>" aria-hidden="true"></i><h4><?= $name ?></h4><p><?= $text ?></p><a class="u-btn" href="?page=reports&amp;type=<?= $type ?>"><i class="fa-solid fa-download" aria-hidden="true"></i> Open report</a></div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>
</div>
