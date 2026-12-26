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
   1. title and campus   2. Needs your attention   3. Mobility   4. Recent applications, Application status   5. Coming up, Numbers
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

/* ---------- Overview: number, name, [[title, counts], [title, counts]], page ---------- */
$onePerPerson = static function (array $rows): array { $out = []; foreach ($rows as $r) $out[$r['person']] ??= $r; return array_values($out); };
$applicants   = $onePerPerson($people);
$outbound     = array_values(array_filter($moving, static fn($r) => $r['dir'] === 'Outbound'));
$inbound      = array_values(array_filter($moving, static fn($r) => $r['dir'] === 'Inbound'));
$forWhom      = [];
foreach ($programs as $p) foreach ($p['for'] as $g) $forWhom[$g] = ($forWhom[$g] ?? 0) + 1;
arsort($forWhom);
$first = $campusId ? ['program', 'by program'] : ['campus', 'by campus'];   // one campus: a campus list has only one line
$overview = [
    'partners'   => [count($partners), 'Partner institutions', [['Partners by country', reportCountBy($partners, 'country')], ['Partners by agreement', reportCountBy($partners, 'agreement')]], 'partners', canManagePartners()],
    'programs'   => [count($programs), 'Open programs', [['Programs by country', reportCountBy($programs, 'country')], ['Programs by group', $forWhom]], 'programs', canManagePrograms()],
    'applicants' => [count($applicants), 'Applicants', [['Applicants ' . $first[1], reportCountBy($applicants, $first[0])], ['Applicants by group', reportCountBy($applicants, 'group')]], 'applications', true],
    'outbound'   => [count($outbound), 'Outbound', [['Outbound ' . $first[1], reportCountBy($outbound, $first[0])], ['Outbound by group', reportCountBy($outbound, 'group')]], 'outbound_students', canManageActivities() || isAdmin()],
    'inbound'    => [count($inbound), 'Inbound', [['Inbound by home country', reportCountBy($inbound, 'country')], ['Inbound by group', reportCountBy($inbound, 'group')]], 'inbound_students', canManageActivities() || isAdmin()],
];

/* ---------- Mobility journey ---------- */
$byStatus = array_count_values(array_column($people, 'status'));
$journey = [
    ['New', 'fa-file-lines', $byStatus['submitted'] ?? 0, 'new'], ['In review', 'fa-magnifying-glass', $byStatus['under_review'] ?? 0, 'review'],
    ['Approved', 'fa-circle-check', $byStatus['approved'] ?? 0, 'approved'], ['Traveling', 'fa-plane', $byStatus['traveling'] ?? 0, 'traveling'],
    ['Completed', 'fa-graduation-cap', $byStatus['completed'] ?? 0, 'completed'],
];

$recentApplications = $pdo->query("
    SELECT a.id, a.status, CONCAT(u.first_name, ' ', u.last_name) AS applicant_name, p.program_name
    FROM applications a
    LEFT JOIN users u ON a.applicant_id = u.id
    LEFT JOIN programs p ON a.program_id = p.id
    WHERE 1 = 1" . $of('a.applicant_id') . "
    ORDER BY a.created_at DESC, a.id DESC
    LIMIT 5
")->fetchAll(PDO::FETCH_ASSOC);

/* ---------- Coming up: the next dates, the nearest first ---------- */
$coming = [];
$place = static fn($city, $country) => trim(implode(', ', array_filter([$city, $country])));
foreach (reportRows($pdo, "
    SELECT t.departure_date, t.return_date, t.flight_number, t.destination_city, t.destination_country, u.first_name
    FROM travel_information t JOIN users u ON u.id = t.user_id
    WHERE (t.departure_date >= CURDATE() OR t.return_date >= CURDATE()) AND LOWER(COALESCE(t.travel_status, '')) <> 'rejected'" . $of('t.user_id') . "
    ORDER BY t.departure_date LIMIT 20") as $t) {
    $to = $place($t['destination_city'], $t['destination_country']);
    if ($t['departure_date'] >= date('Y-m-d')) $coming[] = [$t['departure_date'], $t['first_name'] . ' leaves', implode(', ', array_filter([$to !== '' ? 'To ' . $to : '', $t['flight_number']])) ?: 'Outbound', 'travel_information'];
    if ($t['return_date'] && $t['return_date'] >= date('Y-m-d')) $coming[] = [$t['return_date'], $t['first_name'] . ' comes home', $to !== '' ? 'From ' . $to : 'Outbound', 'travel_information'];
}
foreach ($programs as $p) if ($p['last'] && $p['last'] >= date('Y-m-d')) $coming[] = [$p['last'], 'Applications close', $p['name'], 'programs'];
foreach ($partners as $p) if ($p['expiry_date'] && $p['expiry_date'] >= date('Y-m-d') && strtolower((string)$p['status']) === 'active') $coming[] = [$p['expiry_date'], 'Agreement ends', $p['institution_name'], 'partners'];
foreach ($inbound as $r) {
    $who = strtok($r['name'], ' ');
    if ($r['start'] && $r['start'] >= date('Y-m-d')) $coming[] = [$r['start'], $who . ' arrives at PSU', $r['program'], 'inbound_students'];
    if ($r['end'] && $r['end'] >= date('Y-m-d')) $coming[] = [$r['end'], $who . ' finishes', $r['program'], 'inbound_students'];
}
usort($coming, static fn($a, $b) => strcmp((string)$a[0], (string)$b[0]));
$coming = array_slice($coming, 0, 5);

/* ---------- The cards ---------- */
$attentionIcon = ['Applications' => 'fa-file-lines', 'Documents' => 'fa-folder-open', 'Weekly reports' => 'fa-comment-dots', 'Final reports' => 'fa-flag-checkered'];
$students = static fn(array $rows): int => count(array_filter($rows, static fn($r) => stripos((string)$r['group'], 'student') !== false));
$seeMoving = canManageActivities() || isAdmin();
$cards = [
    ['Outbound students', 'fa-plane-departure', $students($outbound), 'outbound_students', 'View outbound', $seeMoving],
    ['Outbound faculty and staff', 'fa-person-chalkboard', count($outbound) - $students($outbound), 'outbound_students', 'View outbound', $seeMoving],
    ['Open programs', 'fa-graduation-cap', count($programs), 'programs', 'View programs', canManagePrograms()],
    ['Inbound students', 'fa-plane-arrival', $students($inbound), 'inbound_students', 'View inbound', $seeMoving],
    ['Inbound faculty and staff', 'fa-user-tie', count($inbound) - $students($inbound), 'inbound_students', 'View inbound', $seeMoving],
    ['Partners', 'fa-handshake', count($partners), 'partners', 'View partners', canManagePartners()],
];

$hour = (int)date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');

/* Lines with a bar; the longest is 100% */
$bars = static function (string $title, array $counts): string {
    $html = '<div><h4>' . h($title) . '</h4>';
    if (!$counts) return $html . '<p class="k-none">Nothing yet</p></div>';
    $max  = max($counts);
    $rest = array_slice($counts, 5, null, true);
    foreach (array_slice($counts, 0, 5, true) as $name => $n) {
        $name = preg_replace('/ Campus$/', '', (string)$name);
        $html .= '<p><span>' . h($name) . '</span><s style="width:' . max(3, (int)round($n / $max * 100)) . '%"></s><b>' . number_format($n) . '</b></p>';
    }
    if ($rest) $html .= '<p class="k-rest"><span>' . count($rest) . ' more</span><s style="width:' . max(3, (int)round(min($max, array_sum($rest)) / $max * 100)) . '%"></s><b>' . number_format(array_sum($rest)) . '</b></p>';
    return $html . '</div>';
};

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

$opened = 'applicants';
?>

<div class="tp mk dash">
    <?= adminHead(['Dashboard', 'Overview'], $greeting . ', ' . (trim((string)($_SESSION['first_name'] ?? '')) ?: 'Administrator') . '. Here is your mobility snapshot.', $campusBox) ?>

    <div class="review-hint">
        <span class="rh-step"><i class="fa-regular fa-calendar" aria-hidden="true"></i> <?= date('D, M j, Y') ?></span>
        <span class="rh-step"><i class="fa-solid fa-earth-asia" aria-hidden="true"></i> <b><?= number_format(count($moving)) ?></b> in mobility</span>
        <span class="rh-step"><i class="fa-solid fa-list-check" aria-hidden="true"></i> <b><?= number_format($waiting) ?></b> waiting for you</span>
    </div>

    <h3 class="c-title"><i class="fa-solid fa-list-check" aria-hidden="true"></i> Needs your attention</h3>
    <div class="c-cards is-four">
        <?php foreach ($attention as [$label, $to, $text, $n]): ?>
        <a class="c-card<?= $n > 0 ? ' is-new' : '' ?>" href="<?= h($to) ?>"><i class="fa-solid <?= $attentionIcon[$label] ?>" aria-hidden="true"></i><span><b><?= number_format($n) ?></b><strong><?= h($label) ?></strong><small><?= $n > 0 ? h($text) : 'All done' ?></small></span></a>
        <?php endforeach; ?>
    </div>

    <h3 class="c-title"><i class="fa-solid fa-plane" aria-hidden="true"></i> Mobility</h3>
    <div class="c-cards">
        <?php foreach ($cards as [$label, $icon, $n, $to, $link, $mayOpen]): ?>
        <?= $mayOpen ? '<a class="c-card" href="?page=' . h($to) . '">' : '<div class="c-card">' ?><i class="fa-solid <?= $icon ?>" aria-hidden="true"></i><span><small><?= h($label) ?></small><b><?= number_format($n) ?></b><?php if ($mayOpen): ?><em><?= h($link) ?> <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></em><?php endif; ?></span><?= $mayOpen ? '</a>' : '</div>' ?>
        <?php endforeach; ?>
    </div>

    <div class="k-two">
        <section class="k-card" aria-labelledby="dashRecent">
            <div class="k-ch"><h3 id="dashRecent">Recent applications</h3><a href="?page=applications">See all</a></div>
            <?php if (!$recentApplications): ?><p class="k-none">No applications yet. New ones show here.</p><?php endif; ?>
            <?php foreach ($recentApplications as $app):
                $name = trim((string)($app['applicant_name'] ?? '')) ?: 'Unknown';
                [$stLabel, $stClass] = adminAppStatus($app['status']);
                $toReview = in_array($stLabel, ['New', 'In review'], true) && canDecideApplications(); ?>
            <div class="k-row"><span class="u-ava" aria-hidden="true"><?= h(adminInitials($name)) ?></span>
                <div><b><?= h($name) ?></b><small><?= h($app['program_name'] ?: 'No program') ?></small></div>
                <span class="u-tag <?= h($stClass) ?>"><?= h($stLabel) ?></span>
                <a class="u-btn is-small<?= $toReview ? '' : ' is-line' ?>" href="?page=applications&amp;open=<?= (int)$app['id'] ?>" aria-label="<?= $toReview ? 'Review' : 'Open' ?> the application of <?= h($name) ?>"><?= $toReview ? 'Review' : 'Open' ?></a></div>
            <?php endforeach; ?>
        </section>

        <section class="k-card" aria-labelledby="dashWay">
            <div class="k-ch"><h3 id="dashWay">Application status</h3><small><?= h($campusText) ?></small></div>
            <div class="c-bars">
                <?php $most = max(1, ...array_column($journey, 2)); foreach ($journey as [$label, $icon, $n, $view]): ?>
                <a href="?page=applications&amp;view=<?= $view . h($campusQ) ?>"><span><i class="fa-solid <?= $icon ?>" aria-hidden="true"></i> <?= $label ?></span><s><u style="width:<?= (int)round($n / $most * 100) ?>%"></u></s><b><?= number_format($n) ?></b></a>
                <?php endforeach; ?>
            </div>
        </section>
    </div>

    <div class="k-two">
        <section class="k-card" aria-labelledby="dashNext">
            <div class="k-ch"><h3 id="dashNext">Coming up</h3></div>
            <?php if (!$coming): ?><p class="k-none">No dates yet. Flights, deadlines and agreements that end show here.</p><?php endif; ?>
            <?php foreach ($coming as [$day, $what, $detail, $to]): $time = strtotime((string)$day); ?>
            <a class="k-row" href="?page=<?= h($to) ?>"><span class="k-day"><?= date('M', $time) ?><b><?= date('j', $time) ?></b><?= date('Y', $time) !== date('Y') ? date('Y', $time) : '' ?></span>
                <div><b><?= h($what) ?></b><small><?= h($detail) ?></small></div></a>
            <?php endforeach; ?>
        </section>
        <section class="k-card" aria-labelledby="dashOver">
            <div class="k-ch"><h3 id="dashOver">Numbers by campus and group</h3><small>Choose one</small></div>
            <div class="k-fig" role="tablist" aria-label="Overview">
                <?php foreach ($overview as $key => [$n, $label]): ?>
                <button type="button" role="tab" id="tab-<?= $key ?>" aria-controls="over-<?= $key ?>" aria-selected="<?= $key === $opened ? 'true' : 'false' ?>"><b><?= number_format($n) ?></b><span><?= h($label) ?></span><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>
                <?php endforeach; ?>
            </div>
            <?php foreach ($overview as $key => [$n, $label, [$left, $right], $to, $mayOpen]): ?>
            <div class="k-bars" role="tabpanel" id="over-<?= $key ?>" aria-labelledby="tab-<?= $key ?>"<?= $key === $opened ? '' : ' hidden' ?>>
                <?= $bars(...$left) ?>
                <?= $bars(...$right) ?>
                <?php if ($mayOpen): ?><a class="k-link" href="?page=<?= h($to) ?>">Open <?= h(strtolower($label)) ?> <i class="fa-solid fa-chevron-right" aria-hidden="true"></i></a><?php endif; ?>
            </div>
            <?php endforeach; ?>
        </section>
    </div>
</div>
