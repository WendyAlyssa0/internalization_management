<?php
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/role_helpers.php';
require_once __DIR__ . '/../config/application_documents.php';
require_once __DIR__ . '/../config/trip_ui.php';   // the blue banner

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id'])) {
    header('Location: ../public/login.php');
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

/* =========================
   FILTERS  (S23 order: campus → degree → type → program → search)
========================= */
$search        = trim($_GET['search'] ?? '');
$campusId      = (int)($_GET['campus'] ?? 0);

/* S1: a campus coordinator only sees their own campus.
   See "CAMPUS LIMIT" in role_helpers.php. */
$scopedCampusId = adminCampusId();
if ($scopedCampusId > 0) {
    $campusId = $scopedCampusId;
}
$degreeProgram = trim($_GET['degree_program'] ?? '');
$applicantType = trim($_GET['applicant_type'] ?? '');
$program       = trim($_GET['program'] ?? '');
$view          = (string)($_GET['view'] ?? 'all');
if (!in_array($view, ['all', 'new', 'review', 'approved'], true)) {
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
$tabCounts = ['all' => 0, 'new' => 0, 'review' => 0, 'approved' => 0];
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
    if (in_array($row['st'], ['submitted', 'pending', ''], true)) $tabCounts['new'] += (int)$row['n'];
    elseif ($row['st'] === 'under_review') $tabCounts['review'] += (int)$row['n'];
    elseif (in_array($row['st'], ['approved', 'traveling', 'completed'], true)) $tabCounts['approved'] += (int)$row['n'];
}

if ($view === 'new') {
    $where .= " AND LOWER(TRIM(COALESCE(a.status, ''))) IN ('submitted', 'pending', '')";
} elseif ($view === 'review') {
    $where .= " AND LOWER(TRIM(a.status)) = 'under_review'";
} elseif ($view === 'approved') {
    $where .= " AND LOWER(TRIM(a.status)) IN ('approved', 'traveling', 'completed')";
}

/* ?open=12 (the Dashboard sends it): go to the page of the list that has this application;
   applications.js then opens it. */
$openId = (int)($_GET['open'] ?? 0);
if ($openId > 0 && $sortColumn === 'a.created_at' && $order === 'DESC') {
    $before = $pdo->prepare("
        SELECT COUNT(*)
        FROM applications a
        LEFT JOIN users u ON a.applicant_id = u.id
        LEFT JOIN programs p ON a.program_id = p.id
        INNER JOIN applications t ON t.id = ?
        $where AND (a.created_at > t.created_at OR (a.created_at = t.created_at AND a.id > t.id))
    ");
    $before->execute(array_merge([$openId], $params));
    $page   = intdiv((int)$before->fetchColumn(), $limit) + 1;
    $offset = ($page - 1) * $limit;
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

require_once __DIR__ . '/application_files.php';   // the files that must be opened before approving

/* The files sent with each listed application, and the passport details */
if ($applications) {
    foreach ($applications as &$appRow) $appRow['check'] = applicationFiles($pdo, (int)$appRow['id']);
    unset($appRow);

    /* Passport availability of each listed applicant (one record per person) */
    $passportByUser = [];
    try {
        $userIds = array_values(array_unique(array_map(static fn($a) => (int)$a['applicant_id'], $applications)));
        $inU = implode(',', array_fill(0, count($userIds), '?'));
        $ppStmt = $pdo->prepare("SELECT user_id, availability, expiry_date, expected_release_date, file_path, status FROM applicant_passports WHERE user_id IN ($inU)");
        $ppStmt->execute($userIds);
        foreach ($ppStmt->fetchAll(PDO::FETCH_ASSOC) as $pp) {
            if ($pp['availability'] === 'available') {
                $label = 'Available' . ($pp['expiry_date'] ? ', expires ' . date('M d, Y', strtotime((string)$pp['expiry_date'])) : '')
                       . (empty($pp['file_path']) ? ' (no copy uploaded)' : ' (copy ' . $pp['status'] . ')');
            } else {
                $label = 'Pending' . ($pp['expected_release_date'] ? ', expected ' . date('M d, Y', strtotime((string)$pp['expected_release_date'])) : '');
            }
            $passportByUser[(int)$pp['user_id']] = $label;
        }
    } catch (PDOException $e) {
        // applicant_passports not created yet (database/migrations/migration_add_applicant_passports.sql)
    }
    foreach ($applications as &$appRow) {
        $appRow['passport'] = $passportByUser[(int)$appRow['applicant_id']] ?? 'Not provided yet';
    }
    unset($appRow);
}

/* Who approved or did not approve each listed application (from the Audit Trail) */
if ($applications) {
    $decidedBy = [];
    try {
        $texts = [];
        foreach ($applications as $a) foreach (['approved', 'rejected'] as $s) $texts['Application #' . (int)$a['id'] . ' changed to ' . $s] = (int)$a['id'];
        $log = $pdo->prepare("SELECT t.description, TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS name
                              FROM audit_trail t LEFT JOIN users u ON u.id = t.user_id
                              WHERE t.action = 'update_application_status' AND t.description IN (" . implode(',', array_fill(0, count($texts), '?')) . ") ORDER BY t.id");
        $log->execute(array_keys($texts));
        foreach ($log->fetchAll(PDO::FETCH_ASSOC) as $row) $decidedBy[$texts[$row['description']] ?? 0] = $row['name'];
    } catch (Throwable $e) {
        error_log('applications decided by: ' . $e->getMessage());
    }
    foreach ($applications as &$appRow) $appRow['reviewed_by'] = $decidedBy[(int)$appRow['id']] ?? '';
    unset($appRow);
}

/* The label of the documents: [text, colour class] */
function appDocsLabel(string $status, string $documents): array {
    if (in_array($status, ['New', 'In review'], true)) return ['Opens after approval', ''];
    if (in_array($status, ['Not approved', 'Cancelled'], true)) return ['Closed', ''];
    $key = strtolower(str_replace(' ', '_', trim($documents)));
    if (in_array($key, ['complete', 'completed', 'verified', 'approved'], true)) return ['Complete', 'is-ok'];
    if (in_array($key, ['incomplete', 'missing', 'rejected'], true)) return ['Incomplete', 'is-bad'];
    return [$key === '' ? 'Pending' : ucfirst(str_replace('_', ' ', $key)), 'is-wait'];
}

$canDecide = canDecideApplications();
$toReview  = $tabCounts['new'] + $tabCounts['review'];
$filterCount = count(array_filter([$campusId > 0 && !$scopedCampusId, $degreeProgram !== '', $applicantType !== '', $program !== '', $by !== 'new']));
$byDate = $sortColumn === 'a.created_at';
$linkQ  = $_GET;
unset($linkQ['p'], $linkQ['open'], $linkQ['sort'], $linkQ['order']);
?>

<link rel="stylesheet" href="../asset/css/admin/applications.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/applications.css') ?>">

<div class="tp mk apps">
    <?= adminHead($toReview > 0 ? [$toReview . ' to', 'review'] : ['Review', 'applications'], $canDecide ? 'Click a name, open the documents, then approve or not approve.' : 'Click a name to see the details and documents.') ?>

    <div class="k-split">
        <div class="k-card">
            <form method="GET" id="filterForm">
                <input type="hidden" name="page" value="applications">
                <input type="hidden" name="view" value="<?= h($view) ?>">
                <nav class="k-tabs" aria-label="Status">
                    <?php foreach (['all' => 'All', 'new' => 'New', 'review' => 'In review', 'approved' => 'Approved'] as $tabKey => $tabLabel): ?>
                    <a href="?<?= h(http_build_query(array_merge($linkQ, ['view' => $tabKey]))) ?>"<?= $view === $tabKey ? ' class="is-on" aria-current="page"' : '' ?>><?= $tabLabel ?> <span><?= $tabCounts[$tabKey] ?></span></a>
                    <?php endforeach; ?>
                </nav>
                <div class="k-tools">
                    <label class="a-search"><span class="u-sr">Search</span><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                        <input type="search" id="searchInput" name="search" placeholder="Search a name or program" value="<?= h($search) ?>"></label>
                    <button type="button" class="u-btn is-line" data-filters="appFilters" aria-expanded="false" aria-label="Filters"><i class="fa-solid fa-sliders" aria-hidden="true"></i> <span class="k-word">Filters</span><?php if ($filterCount > 0): ?> <span class="a-dot"><?= $filterCount ?></span><?php endif; ?></button>
                </div>
                <div class="u-card a-filters" id="appFilters"<?= $filterCount > 0 ? ' data-open' : '' ?>>
                    <label class="u-bx"><span>Campus</span><select name="campus" id="campusFilter">
                <?php if (!$scopedCampusId): ?><option value="0">All campuses</option><?php endif; ?>
                <?php foreach ($campuses as $campus): ?>
                <option value="<?= (int)$campus['id'] ?>" <?= $campusId === (int)$campus['id'] ? 'selected' : '' ?>><?= h($campus['campus_name']) ?></option>
                <?php endforeach; ?>
            </select></label>
            <label class="u-bx"><span>Degree program</span><select name="degree_program">
                <option value="">All degree programs</option>
                <?php foreach ($degreePrograms as $degree): ?>
                <option value="<?= h($degree) ?>" <?= $degreeProgram === $degree ? 'selected' : '' ?>><?= h($degree) ?></option>
                <?php endforeach; ?>
            </select></label>
            <label class="u-bx"><span>Applicant type</span><select name="applicant_type">
                <option value="">All types</option>
                <?php foreach ($applicantTypes as $type): ?>
                <option value="<?= h($type) ?>" <?= strtolower($applicantType) === strtolower((string)$type) ? 'selected' : '' ?>><?= h(ucwords((string)$type)) ?></option>
                <?php endforeach; ?>
            </select></label>
            <label class="u-bx"><span>Program</span><select name="program">
                <option value="">All programs</option>
                <?php foreach ($programNames as $programName): ?>
                <option value="<?= h($programName) ?>" <?= $program === $programName ? 'selected' : '' ?>><?= h($programName) ?></option>
                <?php endforeach; ?>
            </select></label>
                    <label class="u-bx"><span>Order</span><select name="by">
                        <?php foreach ($orders as $key => [, , $orderText]): ?><option value="<?= $key ?>"<?= $by === $key ? ' selected' : '' ?>><?= $orderText ?></option><?php endforeach; ?>
                    </select></label>
                    <div class="u-acts">
                        <a class="u-btn is-line" href="?page=applications">Clear</a>
                        <button type="submit" class="u-btn">Show</button>
                    </div>
                </div>
            </form>

            <?php if (!$applications): ?>
            <div class="u-none"><span class="u-ico" aria-hidden="true"><i class="fa-regular fa-file-lines"></i></span>
                <h3>No applications found</h3>
                <p class="u-s"><?= ($search !== '' || $filterCount > 0) ? 'Try another word or clear the filters.' : 'Nothing is in this list right now.' ?></p></div>
            <?php else: ?>
            <div id="tableBody">
            <?php foreach ($applications as $a):
                $who = trim((string)($a['applicant_name'] ?? '')) ?: 'Unknown';
                [$stLabel, $stClass] = adminAppStatus($a['status']);
                [$docLabel, $docClass] = appDocsLabel($stLabel, (string)($a['documents_status'] ?? ''));
                /* what the details show and which buttons they have (applications.js) */
                $a['status_label'] = $stLabel;  $a['status_class'] = $stClass;
                $a['docs_label']   = $docLabel; $a['docs_class']   = $docClass;
                $a['initials']     = adminInitials($who);
                $a['can_decide']   = in_array($stLabel, ['New', 'In review'], true) && $canDecide;
                $a['docs_open']    = in_array($stLabel, ['Approved', 'Traveling', 'Completed'], true);
                $appJson = json_encode($a, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '{}'; ?>
                <button type="button" class="k-row view-btn" data-id="<?= (int)$a['id'] ?>" data-app="<?= htmlspecialchars($appJson, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                    <span class="u-ava" aria-hidden="true"><?= h($a['initials']) ?></span>
                    <div><b><?= h($who) ?></b><small><?= h($a['program'] ?: 'No program') ?></small></div>
                    <span class="u-tag <?= h($stClass) ?>"><?= h($stLabel) ?></span>
                </button>
            <?php endforeach; ?>
            </div>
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

        <!-- One application: beside the list on a computer, a full page on a phone -->
        <div class="u-win" id="appModal" role="dialog" aria-modal="true" aria-labelledby="m-name">
            <div class="u-win-box">
                <div class="u-win-top"><span class="u-who"><span class="u-ava" id="m-ava" aria-hidden="true"></span><span><h3 id="m-name">No application chosen</h3><p id="m-email">Click a name in the list.</p></span></span>
                    <span id="m-status"></span><button type="button" class="u-x" data-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></div>
                <div class="u-win-in" id="m-body" hidden>
                    <ol class="k-steps" id="m-steps" aria-label="Progress"><li>Applied</li><li>Review</li><li>Documents</li><li>Travel</li><li>Done</li></ol>
                    <dl class="k-facts">
                        <div><dt>Program</dt><dd id="m-program"></dd></div>
                        <div><dt>Going to</dt><dd id="m-country"></dd></div>
                        <div><dt>Applicant type</dt><dd id="m-type"></dd></div>
                        <div><dt>Campus</dt><dd id="m-campus"></dd></div>
                        <div><dt>Degree program</dt><dd id="m-department"></dd></div>
                        <div><dt>Term</dt><dd id="m-semester"></dd></div>
                        <div><dt>Applied</dt><dd id="m-created"></dd></div>
                        <div><dt>Reviewed</dt><dd id="m-reviewed"></dd></div>
                        <div class="is-wide"><dt>Statement of purpose</dt><dd id="m-reason" class="is-long"></dd></div>
                    </dl>
                    <div class="k-files" id="m-materials"></div>
                </div>
                <div class="u-win-end">
                    <p class="k-lock" id="m-lock" role="status" hidden></p>
                    <a class="u-btn" id="m-docs-link" href="#" hidden>Check documents</a>
                    <button type="button" class="u-btn is-red" id="m-reject" hidden>Not approve</button>
                    <button type="button" class="u-btn is-ok" id="m-approve" hidden>Approve</button>
                    <button type="button" class="u-btn is-line" id="m-close" data-close>Close</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Are you sure? -->
    <div class="u-win" id="confirmModal" role="alertdialog" aria-modal="true" aria-labelledby="confirm-title" aria-describedby="confirm-message">
        <div class="u-win-box is-small">
            <div class="u-win-top"><h3 id="confirm-title"></h3><button type="button" class="u-x" data-cancel aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></div>
            <div class="u-win-in"><p id="confirm-message"></p></div>
            <div class="u-win-end">
                <button type="button" class="u-btn is-line" data-cancel>Go back</button>
                <button type="button" class="u-btn" id="confirm-btn"></button>
            </div>
        </div>
    </div>
</div>

<script>
window.APPLICATIONS_DATA = { csrfToken: <?= json_encode($csrfToken) ?>, open: <?= $openId ?> };
</script>
<script src="../asset/js/admin/applications.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/applications.js') ?>"></script>
