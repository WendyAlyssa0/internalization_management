<?php
require_once __DIR__ . '/admin_staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/admin_role_helpers.php';
require_once __DIR__ . '/../config/application_documents.php';
require_once __DIR__ . '/../config/trip_ui.php';   // the blue banner

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id'])) {
    header('Location: ../public/admin_login.php');
    exit();
}

if (!canManageActivities() && !isApprover() && !isAdmin()) {
    http_response_code(403);
    exit('Forbidden — you do not have permission to view applications.');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$pdo = db();


if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

/* ?open=12 : the review page of one application */
if ((int)($_GET['open'] ?? 0) > 0) {
    require __DIR__ . '/admin_application_review.php';
    return;
}

/* =========================
   FILTERS  (S23 order: campus → degree → type → program → search)
========================= */
$search        = trim($_GET['search'] ?? '');
$campusId      = (int)($_GET['campus'] ?? 0);

/* S1: a campus coordinator only sees their own campus.
   See "CAMPUS LIMIT" in admin_role_helpers.php. */
$scopedCampusId = adminCampusId();
if ($scopedCampusId > 0) {
    $campusId = $scopedCampusId;
}
$degreeProgram = trim($_GET['degree_program'] ?? '');
$applicantType = trim($_GET['applicant_type'] ?? '');
$program       = trim($_GET['program'] ?? '');
$view          = (string)($_GET['view'] ?? 'all');
if (!in_array($view, ['all', 'new', 'review', 'approved', 'traveling', 'completed', 'rejected'], true)) {
    $view = 'all';
}
/* "Order" in the filters: new, old, name, program (also accepts the older ?sort=...&order=...) */
$orders = ['new' => ['created_at', 'DESC', 'Newest first'], 'old' => ['created_at', 'ASC', 'Oldest first'], 'name' => ['applicant', 'ASC', 'Name A to Z'], 'program' => ['program', 'ASC', 'Program A to Z']];
$by = (string)($_GET['by'] ?? 'new');
if (!isset($orders[$by])) $by = 'new';
if (isset($_GET['by']) || !isset($_GET['sort'])) [$_GET['sort'], $_GET['order']] = $orders[$by];
$sort          = $_GET['sort'] ?? 'created_at';
$order         = strtoupper($_GET['order'] ?? 'DESC') === 'ASC' ? 'ASC' : 'DESC';

/* =========================
   PAGINATION
========================= */
$limit  = 6;
$page   = isset($_GET['p']) ? max(1, (int)$_GET['p']) : 1;
$offset = ($page - 1) * $limit;

/* =========================
   ALLOWED SORT COLUMNS
========================= */
$allowedSort = [
    'id'             => 'a.id',
    'applicant'      => 'applicant_name',
    'program'        => 'p.program_name',
    'degree_program' => 'u.program',
    'status'         => 'a.status',
    'country'        => 'c.country_name',
    'created_at'     => 'a.created_at',
];
$sortColumn = $allowedSort[$sort] ?? 'a.created_at';

/* =========================
   WHERE BUILDER
========================= */
$where  = "WHERE 1=1";
$params = [];

if ($search !== '') {
    $where .= " AND (
        a.id LIKE ? OR
        p.program_name LIKE ? OR
        p.program_type LIKE ? OR
        CONCAT(u.first_name,' ',u.last_name) LIKE ? OR
        u.email LIKE ?
    )";
    $like = '%' . addcslashes($search, '%_\\') . '%';
    $params = array_merge($params, [$like, $like, $like, $like, $like]);
}

if ($campusId > 0) {
    $where .= " AND u.campus_id = ?";
    $params[] = $campusId;
}

if ($degreeProgram !== '') {
    $where .= " AND u.program = ?";
    $params[] = $degreeProgram;
}

if ($applicantType !== '') {
    $where .= " AND LOWER(COALESCE(NULLIF(u.account_type, ''), u.user_role, '')) = ?";
    $params[] = strtolower($applicantType);
}

if ($program !== '') {
    $where .= " AND p.program_name = ?";
    $params[] = $program;
}

/* How many are in each tab, with the same search and filters */
$tabCounts = array_fill_keys(['all', 'new', 'review', 'approved', 'traveling', 'completed', 'rejected'], 0);
/* the words saved in the database for each tab */
$viewStatus = ['new' => ['submitted', 'pending', ''], 'review' => ['under_review'], 'approved' => ['approved'], 'traveling' => ['traveling'], 'completed' => ['completed'], 'rejected' => ['rejected', 'declined']];
$tabStmt = $pdo->prepare("
    SELECT LOWER(TRIM(COALESCE(a.status, ''))) AS st, COUNT(*) AS n
    FROM applications a
    LEFT JOIN users u ON a.applicant_id = u.id
    LEFT JOIN programs p ON a.program_id = p.id
    $where
    GROUP BY st
");
$tabStmt->execute($params);
foreach ($tabStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $tabCounts['all'] += (int)$row['n'];
    foreach ($viewStatus as $key => $words) if (in_array($row['st'], $words, true)) $tabCounts[$key] += (int)$row['n'];
}

if (isset($viewStatus[$view])) {
    $where .= " AND LOWER(TRIM(COALESCE(a.status, ''))) IN ('" . implode("', '", $viewStatus[$view]) . "')";
}

/* =========================
   COUNT QUERY
========================= */
$countSql = "
    SELECT COUNT(*)
    FROM applications a
    LEFT JOIN users u ON a.applicant_id = u.id
    LEFT JOIN programs p ON a.program_id = p.id
    $where
";
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($params);
$totalApplications = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalApplications / $limit));
if ($page > $totalPages) {
    $page   = $totalPages;
    $offset = ($page - 1) * $limit;
}

/* =========================
   FILTER OPTIONS
========================= */
$campuses = $pdo->query("SELECT id, campus_name FROM campuses WHERE LOWER(status) = 'active' ORDER BY campus_name")->fetchAll(PDO::FETCH_ASSOC);
if ($scopedCampusId > 0) {
    $campuses = array_values(array_filter($campuses, static function ($c) use ($scopedCampusId) {
        return (int)$c['id'] === $scopedCampusId;
    }));
}

$degreeQuery = $pdo->prepare("
    SELECT DISTINCT degree_program
    FROM (
        SELECT dp.program_name AS degree_program
        FROM degree_programs dp
        WHERE LOWER(dp.status) = 'active' AND (? = 0 OR dp.campus_id = ?)
        UNION
        SELECT u.program AS degree_program
        FROM users u
        WHERE u.program IS NOT NULL AND u.program <> ''
          AND (? = 0 OR u.campus_id = ?)
    ) degree_options
    ORDER BY degree_program
");
$degreeQuery->execute([$campusId, $campusId, $campusId, $campusId]);
$degreePrograms = $degreeQuery->fetchAll(PDO::FETCH_COLUMN);

$applicantTypes = $pdo->query("
    SELECT DISTINCT COALESCE(NULLIF(account_type, ''), user_role) AS applicant_type
    FROM users
    WHERE COALESCE(NULLIF(account_type, ''), user_role) IS NOT NULL
    ORDER BY applicant_type
")->fetchAll(PDO::FETCH_COLUMN);

$programNames = $pdo->query("SELECT DISTINCT program_name FROM programs ORDER BY program_name")->fetchAll(PDO::FETCH_COLUMN);

/* =========================
   DATA QUERY  (S24: degree program replaces department)
========================= */
$sql = "
SELECT
    a.id,
    a.applicant_id,
    a.program_id,
    a.mobility_type,
    a.institution,
    a.documents_status,
    a.created_at,
    a.reviewed_at,
    a.semester,
    a.school_year,
    a.reason,
    p.program_name AS program,
    u.program AS degree_program,
    campus.campus_name AS campus,
    COALESCE(NULLIF(u.account_type, ''), u.user_role) AS applicant_type,
    c.country_name AS country,
    a.status       AS status,
    CONCAT(u.first_name,' ',u.last_name) AS applicant_name,
    u.email AS applicant_email
FROM applications a
LEFT JOIN users u ON a.applicant_id = u.id
LEFT JOIN programs p ON a.program_id = p.id
LEFT JOIN campuses campus ON campus.id = u.campus_id
LEFT JOIN countries c ON c.id = p.country_id
$where
ORDER BY $sortColumn $order, a.id DESC
LIMIT $limit OFFSET $offset
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$applications = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* What came with each listed application */
require_once __DIR__ . '/admin_application_files.php';
foreach ($applications as &$appRow) {
    $stLabel = adminAppStatus($appRow['status'])[0];
    $appRow['waiting'] = in_array($stLabel, ['New', 'In review'], true);
    if ($appRow['waiting']) {                                   // how many of its files did you open?
        $marks = array_map(static fn($f) => $f['state'] === 'seen', array_filter(applicationFiles($pdo, (int)$appRow['id'])['files'], static fn($f) => !in_array($f['state'], ['none', 'gone'], true)));
        $text  = $marks ? count(array_filter($marks)) . ' of ' . count($marks) . ' opened' : 'None asked';
    } elseif (in_array($stLabel, ['Not approved', 'Cancelled'], true)) {
        $marks = [];
        $text  = 'Closed';
    } else {                                                    // after approval: how many are sent
        $sum   = checklistSummary(applicationChecklist($pdo, (int)$appRow['applicant_id'], (int)$appRow['id'], (int)$appRow['program_id'], (string)$appRow['applicant_type'], false));
        $marks = $sum['total'] ? array_map(static fn($i) => $i < $sum['done'], range(0, $sum['total'] - 1)) : [];
        $text  = !$sum['total'] ? 'None asked' : ($sum['done'] >= $sum['total'] ? 'Complete' : $sum['done'] . ' of ' . $sum['total'] . ' sent');
    }
    $appRow['marks'] = array_values($marks);
    $appRow['marks_text'] = $text;
}
unset($appRow);

$canDecide = canDecideApplications();
$queue     = applicationQueue($pdo, $scopedCampusId);           // waiting, the oldest first
$slow      = count(array_filter($queue, static fn($q) => (int)$q['days'] > APPLICATION_SLOW_DAYS));
$nextFiles = $queue ? array_filter(applicationFiles($pdo, (int)$queue[0]['id'])['files'], static fn($f) => !in_array($f['state'], ['none', 'gone'], true)) : [];
$nextSeen  = count(array_filter($nextFiles, static fn($f) => $f['state'] === 'seen'));
$filterCount = count(array_filter([$campusId > 0 && !$scopedCampusId, $degreeProgram !== '', $applicantType !== '', $program !== '', $by !== 'new']));
$linkQ = $_GET;
unset($linkQ['p'], $linkQ['open'], $linkQ['sort'], $linkQ['order']);

$tabs = [   // key => [name, icon, colour class of the status]
    'all' => ['All', '', ''], 'new' => ['New', 'fa-star', 's-new'], 'review' => ['In review', 'fa-magnifying-glass', 's-rev'], 'approved' => ['Approved', 'fa-check', 's-ok'],
    'traveling' => ['Traveling', 'fa-plane', 's-go'], 'completed' => ['Completed', 'fa-graduation-cap', 's-done'], 'rejected' => ['Not approved', 'fa-xmark', 's-bad'],
];
$rowColour = ['New' => 's-new', 'In review' => 's-rev', 'Approved' => 's-ok', 'Traveling' => 's-go', 'Completed' => 's-done', 'Not approved' => 's-bad'];

$nextCard = '';
if ($queue && $canDecide) {
    $n = $queue[0];
    $total = count($nextFiles);
    $nextCard = '<a class="ap-next" href="?page=applications&amp;open=' . (int)$n['id'] . '">'
        . ($total ? '<span class="ap-ring" style="--p:' . (int)round($nextSeen / $total * 100) . '%"><span class="u-sr">Documents opened: </span>' . $nextSeen . '/' . $total . '</span>' : '')
        . '<span class="ap-next-who"><small>Next in line</small><b>' . h($n['name']) . '</b><small>' . h($n['program'] ?: 'No program') . '</small></span>'
        . '<span class="ap-go"><span>' . ($nextSeen ? 'Continue' : 'Review') . '</span> <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></span></a>';
}
$bannerText = !$queue ? 'Everything is checked. Well done.' : ($slow ? ($slow === 1 ? '1 has' : $slow . ' have') . ' waited more than ' . APPLICATION_SLOW_DAYS . ' days.' : 'The oldest one is first in line.');
?>

<link rel="stylesheet" href="../asset/css/admin/admin_applications.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/admin_applications.css') ?>">

<div class="tp mk apps">
    <?= adminHead($queue ? [count($queue) . ' to', 'review'] : ['Nothing to', 'review'], $bannerText) ?>

    <div class="review-hint" role="note">
        <span class="rh-step"><i class="fa-solid fa-inbox" aria-hidden="true"></i> Submitted</span><i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-folder-open" aria-hidden="true"></i> Open the documents</span><i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Approve / Not approve (applicant is notified)</span><i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-plane-departure" aria-hidden="true"></i> Travel</span>
    </div>

    <div class="k-card ap-list">
        <nav class="ap-tabs" aria-label="Status">
            <?php foreach ($tabs as $tabKey => [$tabLabel, $tabIcon, $tabColour]): ?>
            <a class="<?= trim($tabColour . ($view === $tabKey ? ' is-on' : '')) ?>"<?= $view === $tabKey ? ' aria-current="page"' : '' ?> href="?<?= h(http_build_query(array_merge($linkQ, ['view' => $tabKey]))) ?>"><b><?php if ($tabIcon): ?><i class="fa-solid <?= $tabIcon ?>" aria-hidden="true"></i><?php endif; ?><?= $tabCounts[$tabKey] ?></b><span><?= $tabLabel ?></span></a>
            <?php endforeach; ?>
        </nav>
        <div class="ap-bar" aria-hidden="true"><?php foreach ($tabs as $tabKey => [, , $tabColour]) if ($tabColour && $tabCounts[$tabKey]) echo '<i class="' . $tabColour . '" style="flex:' . $tabCounts[$tabKey] . '"></i>'; ?></div>

            <form method="GET" id="filterForm">
                <input type="hidden" name="page" value="applications">
                <input type="hidden" name="view" value="<?= h($view) ?>">
                <div class="k-tools">
                    <label class="a-search"><span class="u-sr">Search</span><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                        <input type="search" id="searchInput" name="search" placeholder="Search a name or program" value="<?= h($search) ?>"></label>
                    <button type="button" class="u-btn is-line" data-filters="appFilters" aria-expanded="false" aria-label="Filters"><i class="fa-solid fa-sliders" aria-hidden="true"></i> <span class="k-word">Filters</span><?php if ($filterCount > 0): ?> <span class="a-dot"><?= $filterCount ?></span><?php endif; ?></button>
                </div>
                <div class="u-card a-filters" id="appFilters"<?= $filterCount > 0 ? ' data-open' : '' ?>>
                    <label class="u-bx"><span>Campus</span><select name="campus" id="campusFilter">
                <?php if (!$scopedCampusId): ?><option value="0">All Campuses</option><?php endif; ?>
                <?php foreach ($campuses as $campus): ?>
                <option value="<?= (int)$campus['id'] ?>" <?= $campusId === (int)$campus['id'] ? 'selected' : '' ?>><?= h($campus['campus_name']) ?></option>
                <?php endforeach; ?>
            </select></label>
            <label class="u-bx"><span>Degree program</span><select name="degree_program">
                <option value="">All Degree Programs</option>
                <?php foreach ($degreePrograms as $degree): ?>
                <option value="<?= h($degree) ?>" <?= $degreeProgram === $degree ? 'selected' : '' ?>><?= h($degree) ?></option>
                <?php endforeach; ?>
            </select></label>
            <label class="u-bx"><span>Applicant type</span><select name="applicant_type">
                <option value="">All Applicant Types</option>
                <?php foreach ($applicantTypes as $type): ?>
                <option value="<?= h($type) ?>" <?= strtolower($applicantType) === strtolower((string)$type) ? 'selected' : '' ?>><?= h(ucwords((string)$type)) ?></option>
                <?php endforeach; ?>
            </select></label>
            <label class="u-bx"><span>Program</span><select name="program">
                <option value="">All Programs</option>
                <?php foreach ($programNames as $programName): ?>
                <option value="<?= h($programName) ?>" <?= $program === $programName ? 'selected' : '' ?>><?= h($programName) ?></option>
                <?php endforeach; ?>
            </select></label>
                    <label class="u-bx"><span>Order</span><select name="by">
                        <?php foreach ($orders as $key => [, , $orderText]): ?><option value="<?= $key ?>"<?= $by === $key ? ' selected' : '' ?>><?= $orderText ?></option><?php endforeach; ?>
                    </select></label>
                    <div class="u-acts">
                        <a class="u-btn is-line" href="?page=applications">Clear</a>
                        <button type="submit" class="u-btn"><i class="fa-solid fa-filter" aria-hidden="true"></i> Filter</button>
                    </div>
                </div>
            </form>

            <?php if (!$applications): ?>
            <div class="u-none"><span class="u-ico" aria-hidden="true"><i class="fa-regular fa-file-lines"></i></span>
                <h3>No applications found</h3>
                <p class="u-s"><?= ($search !== '' || $filterCount > 0) ? 'Try another word or clear the filters.' : 'Nothing is in this list right now.' ?></p></div>
            <?php else: ?>
            <table class="ap-table">
                <thead><tr><th>Applicant</th><th class="is-wide">Program</th><th class="is-wide">Degree Program</th><th>Status</th><th class="is-wide">Documents</th><th class="is-wide">Country</th><th class="is-wide">Date</th><th class="is-wide">Actions</th></tr></thead>
                <tbody id="tableBody">
                <?php foreach ($applications as $a):
                    $who = trim((string)($a['applicant_name'] ?? '')) ?: 'Unknown';
                    [$stLabel, $stClass] = adminAppStatus($a['status']);
                    $days = applicationDays($a['created_at']);
                    $late = $a['waiting'] && $days > APPLICATION_SLOW_DAYS;
                    $place = $a['country'] ?: 'Not set';
                    $trip = strtolower((string)$a['mobility_type']) === 'inbound' ? [$place, 'PSU'] : ['PSU', $place];
                    $open = '?page=applications&open=' . (int)$a['id']; ?>
                    <tr class="<?= $rowColour[$stLabel] ?? 's-off' ?>">
                        <td><span class="ap-who"><span class="u-ava" aria-hidden="true"><?= h(adminInitials($who)) ?></span><span><a class="ap-name" href="<?= h($open) ?>"><?= h($who) ?></a><small><?= h($a['applicant_email'] ?? '') ?></small></span></span></td>
                        <td class="is-wide"><?= h($a['program'] ?: 'No program') ?></td>
                        <td class="is-wide"><?= h($a['degree_program'] ?: 'Not set') ?></td>
                        <td><span class="u-tag <?= h($stClass) ?>"><?= h($stLabel) ?></span></td>
                        <td class="is-wide"><span class="ap-docs"><?php if ($a['marks'] && count($a['marks']) <= 6): ?><span class="ap-marks" aria-hidden="true"><?php foreach ($a['marks'] as $m) echo $m ? '<i class="is-y"></i>' : '<i></i>'; ?></span><?php endif; ?><small><?= h($a['marks_text']) ?></small></span></td>
                        <td class="is-wide"><?= h($place) ?></td>
                        <td class="is-wide"><b><?= h(date('M j', strtotime((string)$a['created_at']))) ?><?= date('Y', strtotime((string)$a['created_at'])) !== date('Y') ? h(date(', Y', strtotime((string)$a['created_at']))) : '' ?></b><?php if ($a['waiting']): ?><small<?= $late ? ' class="is-late"' : '' ?>><?php if ($late): ?><i class="fa-solid fa-clock" aria-hidden="true"></i> <?php endif; ?><?= $days === 0 ? 'Today' : adminCount($days, 'day') . ' waiting' ?></small><?php endif; ?></td>
                        <td class="is-wide"><span class="u-acts">
                            <a class="<?= $a['waiting'] && $canDecide ? 'o-review' : 'k-act' ?>" href="<?= h($open) ?>" title="<?= $a['waiting'] && $canDecide ? 'Review application' : 'View application' ?>" aria-label="<?= $a['waiting'] && $canDecide ? 'Review' : 'View' ?> the application of <?= h($who) ?>"><?php if ($a['waiting'] && $canDecide): ?><i class="fa-solid fa-clipboard-check" aria-hidden="true"></i> Review<?php else: ?><i class="fa-solid fa-eye" aria-hidden="true"></i><?php endif; ?></a>
                            <?php if (in_array($stLabel, ['Approved', 'Traveling', 'Completed'], true)): ?><a class="k-act" href="?page=documents&amp;application_id=<?= (int)$a['id'] ?>" title="Documents" aria-label="Documents of <?= h($who) ?>"><i class="fa-solid fa-folder-open" aria-hidden="true"></i></a><?php endif; ?>
                        </span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <div class="u-foot">
                <span><?= $offset + 1 ?> to <?= $offset + count($applications) ?> of <?= $totalApplications ?></span>
                <?php if ($totalPages > 1): ?>
                <nav class="u-pages" aria-label="Pages">
                    <?php if ($page > 1): ?><a href="?<?= h(http_build_query(array_merge($linkQ, ['p' => $page - 1]))) ?>" aria-label="Previous page"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i></a><?php endif; ?>
                    <?php for ($i = max(1, min($page - 1, $totalPages - 2)); $i <= min($totalPages, max($page + 1, 3)); $i++): ?>
                    <a href="?<?= h(http_build_query(array_merge($linkQ, ['p' => $i]))) ?>"<?= $i === $page ? ' class="is-on" aria-current="page"' : '' ?> aria-label="Page <?= $i ?>"><?= $i ?></a>
                    <?php endfor; ?>
                    <?php if ($page < $totalPages): ?><a href="?<?= h(http_build_query(array_merge($linkQ, ['p' => $page + 1]))) ?>" aria-label="Next page"><i class="fa-solid fa-chevron-right" aria-hidden="true"></i></a><?php endif; ?>
                </nav>
                <?php endif; ?>
            </div>
            <?php endif; ?>
    </div>
</div>

<script src="../asset/js/admin/admin_applications.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/admin_applications.js') ?>"></script>
