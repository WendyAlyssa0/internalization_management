<?php
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/role_helpers.php';
require_once __DIR__ . '/../config/application_documents.php';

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
   ASSUMES the campus is stored in $_SESSION['campus_id'] - change the key if yours differs. */
$scopedCampusId = (!isSuperAdmin() && !empty($_SESSION['campus_id'])) ? (int)$_SESSION['campus_id'] : 0;
if ($scopedCampusId > 0) {
    $campusId = $scopedCampusId;
}
$degreeProgram = trim($_GET['degree_program'] ?? '');
$applicantType = trim($_GET['applicant_type'] ?? '');
$program       = trim($_GET['program'] ?? '');
$view          = (string)($_GET['view'] ?? 'all');
if (!in_array($view, ['all', 'new', 'review'], true)) {
    $view = 'all';
}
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

if ($view === 'new') {
    $where .= " AND a.status = 'submitted'";
} elseif ($view === 'review') {
    $where .= " AND a.status = 'under_review'";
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

/* Initial application materials (e.g. letter of intent) submitted with each listed application */
if ($applications) {
    $ids = array_map(static fn($a) => (int)$a['id'], $applications);
    $in  = implode(',', array_fill(0, count($ids), '?'));
    $matStmt = $pdo->prepare("
        SELECT ud.application_id, r.requirement_name, ud.file_path, ud.status
        FROM user_documents ud
        INNER JOIN program_requirements pr ON pr.id = ud.requirement_id
        INNER JOIN requirements r ON r.id = pr.requirement_id
        WHERE ud.application_id IN ($in) AND " . prCol('pr', 'submit_with_application', '0') . " = 1
        ORDER BY r.requirement_name
    ");
    $matStmt->execute($ids);
    $materialsByApp = [];
    foreach ($matStmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $path = str_replace('\\', '/', (string)$m['file_path']);
        $materialsByApp[(int)$m['application_id']][] = [
            'name'   => (string)$m['requirement_name'],
            'status' => (string)($m['status'] ?? 'pending'),
            'href'   => (str_starts_with($path, 'uploads/user_docs/') && !str_contains($path, '..')) ? 'file.php?path=' . rawurlencode($path) : null,
        ];
    }
    foreach ($applications as &$appRow) {
        $appRow['materials'] = $materialsByApp[(int)$appRow['id']] ?? [];
    }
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

function sortHeader(string $label, string $col, string $sort, string $order): string {
    $isActive = $sort === $col;
    $nextOrder = ($isActive && $order === 'DESC') ? 'ASC' : 'DESC';
    $icon = $isActive ? ($order === 'DESC' ? 'fa-sort-down' : 'fa-sort-up') : 'fa-sort';
    $cls = $isActive ? 'sort-icon sort-icon--active' : 'sort-icon';
    $url = http_build_query(array_merge($_GET, ['sort' => $col, 'order' => $nextOrder]));
    return '<span class="th-inner"><a href="?' . h($url) . '" class="th-link">' . h($label) . '</a><i class="fa ' . $cls . '"></i></span>';
}

function appStatusClass(string $status): string {
    $s = strtolower(str_replace(' ', '_', $status));
    if (in_array($s, ['approved', 'completed'], true)) return 'status-approved';
    if (in_array($s, ['rejected', 'cancelled', 'declined'], true)) return 'status-rejected';
    if (in_array($s, ['submitted', 'under_review', 'pending'], true)) return 'status-submitted';
    return 'status-submitted';
}

/* S22: show at a glance whether an applicant's requirements are complete */
function docStatusClass(string $status): string {
    $s = strtolower(str_replace(' ', '_', $status));
    if (in_array($s, ['complete', 'completed', 'verified', 'approved'], true)) return 'status-approved';
    if (in_array($s, ['incomplete', 'missing', 'rejected'], true)) return 'status-rejected';
    return 'status-submitted';
}
?>

<link rel="stylesheet" href="../asset/css/users.css">
<!-- UI CHANGE: admin review-table styles (locked-docs label, review hint strip) -->
<link rel="stylesheet" href="../asset/css/workflow_admin.css">
<link href="https://fonts.googleapis.com/css2?family=Oswald:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

<link rel="stylesheet" href="../asset/css/admin/applications.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/applications.css') ?>">

<div class="content apps-page">
    <header class="pp-head">
        <h2 class="pp-head-title">Applications Management</h2>
        <p class="pp-head-sub">Handles all submitted mobility applications.</p>
    </header>

    <!-- UI CHANGE: static reminder of the review flow. Visual only, no logic. -->
    <div class="review-hint" role="note">
        <span class="rh-step"><i class="fa-solid fa-inbox" aria-hidden="true"></i> Submitted</span><i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Review</span><i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Approve / Reject (applicant is notified)</span><i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-clipboard-check" aria-hidden="true"></i> Documents open after approval</span>
    </div>

    <!-- S23: campus → degree → applicant type → program, then search with ghost text -->
    <div class="toolbar">
        <div class="search-wrap">
            <i class="fa fa-search"></i>
            <input type="text" id="searchInput" name="search" form="filterForm"
                   placeholder="Search by applicant name / email / program"
                   value="<?= h($search) ?>">
        </div>
        <div class="tabs">
            <?php $tabQ = $_GET; unset($tabQ['p'], $tabQ['view']); ?>
            <?php foreach (['all' => 'All', 'new' => 'New', 'review' => 'Review'] as $tabKey => $tabLabel): ?>
                <a href="?<?= h(http_build_query(array_merge($tabQ, ['view' => $tabKey]))) ?>" class="<?= $view === $tabKey ? 'active' : '' ?>"><?= $tabLabel ?></a>
            <?php endforeach; ?>
        </div>
    </div>

    <form method="GET" class="filter-bar" id="filterForm">
        <?php if (isset($_GET['page']) && is_scalar($_GET['page'])): ?>
            <input type="hidden" name="page" value="<?= h($_GET['page']) ?>">
        <?php endif; ?>
        <input type="hidden" name="view"  value="<?= h($view) ?>">
        <input type="hidden" name="sort"  value="<?= h($sort) ?>">
        <input type="hidden" name="order" value="<?= h($order) ?>">

        <select name="campus" aria-label="Campus" id="campusFilter">
            <option value="0">All Campuses</option>
            <?php foreach ($campuses as $campus): ?>
                <option value="<?= (int)$campus['id'] ?>" <?= $campusId === (int)$campus['id'] ? 'selected' : '' ?>><?= h($campus['campus_name']) ?></option>
            <?php endforeach; ?>
        </select>

        <select name="degree_program" aria-label="Degree program">
            <option value="">All Degree Programs</option>
            <?php foreach ($degreePrograms as $degree): ?>
                <option value="<?= h($degree) ?>" <?= $degreeProgram === $degree ? 'selected' : '' ?>><?= h($degree) ?></option>
            <?php endforeach; ?>
        </select>

        <select name="applicant_type" aria-label="Applicant type">
            <option value="">All Applicant Types</option>
            <?php foreach ($applicantTypes as $type): ?>
                <option value="<?= h($type) ?>" <?= strtolower($applicantType) === strtolower((string)$type) ? 'selected' : '' ?>><?= h(ucwords((string)$type)) ?></option>
            <?php endforeach; ?>
        </select>

        <select name="program" aria-label="Program or event">
            <option value="">All Programs / Events</option>
            <?php foreach ($programNames as $programName): ?>
                <option value="<?= h($programName) ?>" <?= $program === $programName ? 'selected' : '' ?>><?= h($programName) ?></option>
            <?php endforeach; ?>
        </select>

        <button type="submit"><i class="fa fa-filter"></i> Filter</button>
    </form>

    <div class="table-card">
        <table>
            <thead>
                <tr>
                    <th><?= sortHeader('Applicant',       'applicant',      $sort, $order) ?></th>
                    <th><?= sortHeader('Program',         'program',        $sort, $order) ?></th>
                    <th><?= sortHeader('Degree Program',  'degree_program', $sort, $order) ?></th>
                    <th><?= sortHeader('Status',          'status',         $sort, $order) ?></th>
                    <th>Documents</th>
                    <th><?= sortHeader('Country',         'country',        $sort, $order) ?></th>
                    <th><?= sortHeader('Date',            'created_at',     $sort, $order) ?></th>
                    <th class="actions-cell">Actions</th>
                </tr>
            </thead>
            <tbody id="tableBody">
            <?php if ($applications): ?>
                <?php foreach ($applications as $a): ?>
                    <?php
                        $initials = '';
                        $parts = explode(' ', trim($a['applicant_name'] ?? ''));
                        foreach ($parts as $p) {
                            if ($p !== '') $initials .= strtoupper(substr($p, 0, 1));
                            if (strlen($initials) >= 2) break;
                        }
                        $statusRaw   = (string)($a['status'] ?? 'unknown');
                        $statusLabel = ucwords(str_replace('_', ' ', $statusRaw));
                        $statusKey   = strtolower(str_replace(' ', '_', $statusRaw));
                        $isPending   = in_array($statusKey, ['submitted', 'under_review', 'pending'], true);
                        /* Document stage exists only for approved applications */
                        $docsOpen    = in_array($statusKey, ['approved', 'traveling', 'completed'], true);
                    ?>
                <tr>
                    <td>
                        <div class="user-name-cell">
                            <div class="user-avatar"><?= h($initials ?: '?') ?></div>
                            <div>
                                <div class="cell-person"><?= h($a['applicant_name']) ?></div>
                                <div class="cell-sub"><?= h($a['applicant_email']) ?></div>
                            </div>
                        </div>
                    </td>
                    <td><?= h($a['program']) ?></td>
                    <td><?= h($a['degree_program'] ?? '—') ?></td>
                    <td>
                        <span class="status-badge <?= h(appStatusClass($statusRaw)) ?>">
                            <?= h($statusLabel) ?>
                        </span>
                    </td>
                    <td>
                        <?php $ds = (string)($a['documents_status'] ?? ''); ?>
                        <?php if (!$docsOpen): ?>
                            <span class="docs-locked" title="Document submission opens after approval">
                                <?php if ($isPending): ?><i class="fa-solid fa-lock" aria-hidden="true"></i> Locked until approved<?php else: ?>—<?php endif; ?>
                            </span>
                        <?php elseif ($ds !== ''): ?>
                            <span class="status-badge <?= h(docStatusClass($ds)) ?>"><?= h(ucwords(str_replace('_', ' ', $ds))) ?></span>
                        <?php else: ?>
                            <span class="docs-none">—</span>
                        <?php endif; ?>
                    </td>
                    <td><?= h($a['country']) ?></td>
                    <td><?= !empty($a['created_at']) ? date('M d, Y', strtotime($a['created_at'])) : '—' ?></td>
                    <td class="actions-cell">
                        <?php $who = trim((string)($a['applicant_name'] ?? '')) ?: 'applicant'; ?>
                        <div class="actions">
                            <?php $appJson = json_encode($a, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '{}'; ?>
                            <button type="button" class="action-btn view-btn" title="View details" aria-label="View application of <?= h($who) ?>" data-app="<?= htmlspecialchars($appJson, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                                <i class="fa fa-eye" aria-hidden="true"></i>
                            </button>

                            <!-- S17/S22: Document review entry point (requirements checklist) -->
                            <?php if ($docsOpen): ?>
                            <a class="review-link" href="?page=documents&application_id=<?= (int)$a['id'] ?>" title="Review documents" aria-label="Review documents of <?= h($who) ?>">
                                <i class="fa-solid fa-clipboard-check"></i> Review
                            </a>
                            <?php endif; ?>

                            <?php if ($isPending && (isApprover() || isSuperAdmin())): ?>
                                <button type="button" class="action-btn approve-btn" title="Approve" aria-label="Approve application of <?= h($who) ?>" onclick="appsConfirmAction('approve', <?= (int)$a['id'] ?>)">
                                    <i class="fa fa-check"></i>
                                </button>
                                <button type="button" class="action-btn reject-btn" title="Reject" aria-label="Reject application of <?= h($who) ?>" onclick="appsConfirmAction('reject', <?= (int)$a['id'] ?>)">
                                    <i class="fa fa-xmark"></i>
                                </button>
                            <?php endif; ?>

                            <?php if (canManageSystem()): ?>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td colspan="8">
                        <div class="empty-state">
                            <div class="empty-state-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                                    <path d="M14 2v6h6"/>
                                    <path d="M9 15h6"/>
                                    <path d="M9 11h6"/>
                                </svg>
                            </div>
                            <h3>No applications found</h3>
                            <p>Try adjusting your search or filters.</p>
                        </div>
                    </td>
                </tr>
            <?php endif; ?>
            </tbody>
        </table>

        <div class="pagination">
            <span>Showing <?= count($applications) ?> of <?= $totalApplications ?> applications</span>
            <div class="pages">
                <?php
                    $baseQ = $_GET;
                    unset($baseQ['p']);
                ?>
                <?php if ($page > 1): ?>
                    <a class="page-arrow" href="?<?= h(http_build_query(array_merge($baseQ, ['p' => $page - 1]))) ?>"><i class="fa fa-angle-left"></i></a>
                <?php else: ?>
                    <button class="page-arrow" disabled><i class="fa fa-angle-left"></i></button>
                <?php endif; ?>

                <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                    <a href="?<?= h(http_build_query(array_merge($baseQ, ['p' => $i]))) ?>" class="<?= $i === $page ? 'active' : '' ?>"><?= $i ?></a>
                <?php endfor; ?>

                <?php if ($page < $totalPages): ?>
                    <a class="page-arrow" href="?<?= h(http_build_query(array_merge($baseQ, ['p' => $page + 1]))) ?>"><i class="fa fa-angle-right"></i></a>
                <?php else: ?>
                    <button class="page-arrow" disabled><i class="fa fa-angle-right"></i></button>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- VIEW MODAL (unchanged behavior, restyled shell) -->
<div id="appModal" class="modal-backdrop" role="dialog" aria-modal="true" onclick="appsCloseModalOutside(event)">
    <div class="modal-box">
        <div class="modal-header">
            <div>
                <h3>Application Details</h3>
                <p>Review submitted application data.</p>
            </div>
            <button type="button" class="modal-close" onclick="appsCloseModal()" aria-label="Close"><i class="fa fa-times"></i></button>
        </div>
        <div class="modal-body">
            <div class="form-section-title">Applicant</div>
            <div class="form-grid">
                <div class="form-group col-6"><label>Name</label><span id="m-name" style="font-weight:500;"></span></div>
                <div class="form-group col-6"><label>Email</label><span id="m-email" style="font-weight:500;"></span></div>
            </div>

            <div class="form-section-title">Application</div>
            <div class="form-grid">
                <div class="form-group col-6"><label>Program</label><span id="m-program" style="font-weight:500;"></span></div>
                <div class="form-group col-6"><label>Degree Program</label><span id="m-department" style="font-weight:500;"></span></div>
                <div class="form-group col-6"><label>Mobility Type</label><span id="m-mobility" style="font-weight:500;"></span></div>
                <div class="form-group col-6"><label>Institution</label><span id="m-institution" style="font-weight:500;"></span></div>
                <div class="form-group col-6"><label>Country</label><span id="m-country" style="font-weight:500;"></span></div>
            </div>

            <div class="form-section-title">Status</div>
            <div class="form-grid">
                <div class="form-group col-6"><label>Application Status</label><span id="m-status"></span></div>
                <div class="form-group col-6"><label>Documents Status</label><span id="m-docs-status"></span></div>
                <div class="form-group col-6"><label>Submitted</label><span id="m-created" style="font-weight:500;"></span></div>
                <div class="form-group col-6"><label>Reviewed</label><span id="m-reviewed" style="font-weight:500;"></span></div>
            </div>

            <div class="form-section-title">Pre-registration</div>
            <div class="form-grid">
                <div class="form-group col-6"><label>Term</label><span id="m-semester" style="font-weight:500;"></span></div>
                <div class="form-group col-6"><label>School Year</label><span id="m-school-year" style="font-weight:500;"></span></div>
                <div class="form-group col-12"><label>Statement of Purpose</label><p id="m-reason" style="margin:0; white-space:pre-wrap; font-weight:500;"></p></div>
                <div class="form-group col-12"><label>Initial Application Materials</label><div id="m-materials" style="font-weight:500;"></div></div>
                <div class="form-group col-12"><label>Passport</label><span id="m-passport" style="font-weight:500;"></span></div>
            </div>
        </div>
        <div class="form-actions">
            <button type="button" class="btn-cancel" onclick="appsCloseModal()">Close</button>
        </div>
    </div>
</div>

<!-- CONFIRM MODAL -->
<div id="confirmModal" class="modal-backdrop" role="dialog" aria-modal="true" onclick="appsCloseConfirmOutside(event)">
    <div class="modal-box" style="max-width:440px;">
        <div class="modal-header">
            <div><h3 id="confirm-title">Confirm Action</h3></div>
            <button type="button" class="modal-close" onclick="appsCloseConfirm()" aria-label="Close"><i class="fa fa-times"></i></button>
        </div>
        <div class="modal-body">
            <div id="confirm-icon" style="text-align:center; margin-bottom:14px;"></div>
            <p id="confirm-message" style="text-align:center; color:#475569; margin:0;"></p>
        </div>
        <div class="form-actions">
            <button type="button" class="btn-cancel" onclick="appsCloseConfirm()">Cancel</button>
            <button type="button" id="confirm-btn" class="btn-submit" onclick="appsExecuteAction()">Confirm</button>
        </div>
    </div>
</div>

<script>
window.APPLICATIONS_DATA = {
    csrfToken: <?= json_encode($csrfToken) ?>,
};
</script>
<script src="../asset/js/admin/applications.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/applications.js') ?>"></script>