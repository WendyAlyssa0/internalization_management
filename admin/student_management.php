<?php
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/role_helpers.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* AUTH & ROLE */
if (!isset($_SESSION['user_id'])) {
    header('Location: ../public/login.php');
    exit();
}
if (!canManageActivities() && !isAdmin()) {
    http_response_code(403);
    exit('Access denied.');
}

$pdo = db();

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

/* Load Departments dynamically */
$departmentOptions = require __DIR__ . '/../config/academic_departments.php';

/* =========================
   FILTERS + PAGINATION
========================= */
$search     = trim($_GET['search'] ?? '');
$department = $_GET['department'] ?? '';
$mobilityProgram = trim((string)($_GET['mobility_program'] ?? ''));

/* Mobility Program = the program's category on the programs table.
   Uses the first of these columns that exists (same as Program Requirements
   and Outbound Participants). */
$programCategoryCol = null;
foreach (['category', 'program_category', 'program_type', 'type'] as $candidate) {
    try {
        if ($pdo->query("SHOW COLUMNS FROM programs LIKE " . $pdo->quote($candidate))->fetchColumn()) {
            $programCategoryCol = $candidate;
            break;
        }
    } catch (Throwable $e) {
        break;
    }
}
$programCategorySel = $programCategoryCol ? "p.`{$programCategoryCol}`" : "NULL";

$limit  = 10;
$page   = isset($_GET['p']) ? max(1, (int)$_GET['p']) : 1;
$offset = ($page - 1) * $limit;

/* =========================
   WHERE (APPROVED ONLY)
========================= */
$where  = "WHERE a.status = 'approved'";
$params = [];

if ($search !== '') {
    $where .= " AND (
        CONCAT(u.first_name,' ',u.last_name) LIKE ?
        OR p.program_name LIKE ?
        OR a.department LIKE ?
        OR a.mobility_type LIKE ?
        OR a.institution LIKE ?
        OR c.country_name LIKE ?"
        . ($programCategoryCol ? " OR $programCategorySel LIKE ?" : '') . "
    )";
    $like = '%' . addcslashes($search, '%_\\') . '%';
    array_push($params, $like, $like, $like, $like, $like, $like);
    if ($programCategoryCol) $params[] = $like;
}

if ($mobilityProgram !== '' && $programCategoryCol) {
    $where .= " AND LOWER($programCategorySel) = LOWER(?)";
    $params[] = $mobilityProgram;
}

if ($department !== '') {
    $where .= " AND a.department = ?";
    $params[] = $department;
}

$joins = "
FROM applications a
LEFT JOIN users u ON a.applicant_id = u.id
LEFT JOIN programs p ON a.program_id = p.id
LEFT JOIN countries c ON p.country_id = c.id
";

/* COUNT */
$countStmt = $pdo->prepare("SELECT COUNT(*) $joins $where");
$countStmt->execute($params);
$totalStudents = (int)$countStmt->fetchColumn();
$totalPages    = max(1, (int)ceil($totalStudents / $limit));

/* DATA ($limit and $offset are integers, safe to inline) */
$sql = "
SELECT
    a.id,
    p.program_name AS program,
    $programCategorySel AS mobility_program,
    a.department,
    a.mobility_type,
    a.institution,
    c.country_name AS country,
    a.status,
    a.reviewed_at,
    a.created_at,
    a.documents_status,
    CONCAT(u.first_name,' ',u.last_name) AS student_name,
    u.email AS student_email
$joins
$where
ORDER BY a.reviewed_at DESC
LIMIT $limit OFFSET $offset
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$students = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* Mobility programs for the filter: every category a program has */
$mobilityPrograms = [];
if ($programCategoryCol) {
    $rows = $pdo->query("SELECT DISTINCT TRIM(p.`{$programCategoryCol}`) FROM programs p
                         WHERE p.`{$programCategoryCol}` IS NOT NULL AND TRIM(p.`{$programCategoryCol}`) <> ''")
                ->fetchAll(PDO::FETCH_COLUMN);
    foreach ($rows as $c) $mobilityPrograms[strtolower((string)$c)] = ucwords((string)$c);
    ksort($mobilityPrograms);
}
?>

<link rel="stylesheet" href="../asset/css/users.css">
<link rel="stylesheet" href="../asset/css/workflow_admin.css">

<link rel="stylesheet" href="../asset/css/admin/student_management.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/student_management.css') ?>">

<div class="content apps-page">
    <header class="pp-head">
        <h2 class="pp-head-title">Applicant Directory</h2>
        <p class="pp-head-sub">Approved mobility applicants and their records. Open one to see their program, mobility and timeline.</p>
    </header>

    <div class="toolbar">
        <div class="search-wrap">
            <i class="fa fa-search"></i>
            <input type="text" name="search" id="searchInput" form="filterForm" placeholder="Search by name / program / institution / country" value="<?= h($search) ?>">
        </div>
    </div>

    <form method="GET" class="filter-bar" id="filterForm">
        <input type="hidden" name="page" value="student_management">
        <select name="department" aria-label="Department">
            <option value="">All Departments</option>
            <?php foreach ($departmentOptions as $deptKey => $deptLabel): ?>
                <option value="<?= h($deptKey) ?>" <?= $department === $deptKey ? 'selected' : '' ?>><?= h($deptLabel) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="mobility_program" aria-label="Mobility program" <?= $programCategoryCol ? '' : 'disabled' ?>>
            <option value="">All Mobility Programs</option>
            <?php foreach ($mobilityPrograms as $mpKey => $mpLabel): ?>
                <option value="<?= h($mpKey) ?>" <?= strtolower($mobilityProgram) === $mpKey ? 'selected' : '' ?>><?= h($mpLabel) ?></option>
            <?php endforeach; ?>
        </select>
        <a class="btn-reset" href="?page=student_management"><i class="fa fa-rotate-left"></i> Reset</a>
        <button type="submit"><i class="fa fa-filter"></i> Filter</button>
    </form>

    <div class="table-card">
        <table>
            <thead>
                <tr>
                    <th>Applicant</th>
                    <th>Program</th>
                    <th>Department</th>
                    <th>Destination</th>
                    <th>Approved</th>
                    <th class="actions-cell">Actions</th>
                </tr>
            </thead>
            <tbody id="tableBody">
            <?php if (!empty($students)): ?>
                <?php foreach ($students as $s):
                    $initials = '';
                    foreach (explode(' ', trim((string)$s['student_name'])) as $part) {
                        if ($part !== '') $initials .= mb_strtoupper(mb_substr($part, 0, 1));
                        if (mb_strlen($initials) >= 2) break;
                    }
                    $mp = trim((string)($s['mobility_program'] ?? ''));
                    $mt = trim((string)($s['mobility_type'] ?? ''));
                    $sJson = json_encode($s, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '{}';
                ?>
                <tr>
                    <td>
                        <div class="user-name-cell">
                            <div class="user-avatar"><?= h($initials ?: '?') ?></div>
                            <div>
                                <div class="cell-person"><?= h($s['student_name']) ?></div>
                                <div class="cell-sub"><?= h($s['student_email']) ?></div>
                            </div>
                        </div>
                    </td>
                    <td>
                        <div class="cell-stack">
                            <span><?= h($s['program'] ?: '—') ?></span>
                            <?php if ($mp !== ''): ?><span class="mp-pill"><i class="fa-solid fa-tag"></i> <?= h(ucwords($mp)) ?></span><?php endif; ?>
                        </div>
                    </td>
                    <td><?= h(($s['department'] ?? '') ?: '—') ?></td>
                    <td>
                        <div class="cell-stack">
                            <span><?= h(($s['country'] ?? '') ?: '—') ?></span>
                            <?php if (!empty($s['institution'])): ?><span class="cell-note"><?= h($s['institution']) ?></span><?php endif; ?>
                            <?php if ($mt !== ''): ?><span class="status-badge status-submitted"><i class="fa-solid <?= strtolower($mt) === 'inbound' ? 'fa-plane-arrival' : 'fa-plane-departure' ?>"></i> <?= h(ucfirst(strtolower($mt))) ?></span><?php endif; ?>
                        </div>
                    </td>
                    <td style="white-space:nowrap"><?= !empty($s['reviewed_at']) ? h(date('M d, Y', strtotime($s['reviewed_at']))) : '—' ?></td>
                    <td class="actions-cell">
                        <button type="button" class="action-btn view-btn" data-student="<?= htmlspecialchars($sJson, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" title="View details" aria-label="View details of <?= h($s['student_name']) ?>">
                            <i class="fa fa-eye" aria-hidden="true"></i>
                        </button>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td colspan="6">
                        <div class="empty-state">
                            <div class="empty-state-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c3 3 9 3 12 0v-5"/></svg>
                            </div>
                            <h3>No approved applicants found</h3>
                            <p><?= ($search !== '' || $department !== '' || $mobilityProgram !== '') ? 'Try adjusting your search or filters.' : 'Approved mobility applicants will appear here.' ?></p>
                        </div>
                    </td>
                </tr>
            <?php endif; ?>
            </tbody>
        </table>

        <div class="pagination">
            <span>Showing <?= count($students) ?> of <?= $totalStudents ?> applicant<?= $totalStudents === 1 ? '' : 's' ?></span>
            <div class="pages">
                <?php $baseQ = $_GET; unset($baseQ['p']); ?>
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

<!-- VIEW MODAL (same shell as Applications) -->
<div id="studentModal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="m-header-name">
    <div class="modal-box">
        <div class="modal-header">
            <div>
                <h3 id="m-header-name">Applicant Details</h3>
                <p id="m-header-email">—</p>
            </div>
            <button type="button" class="modal-close" data-close aria-label="Close"><i class="fa fa-times"></i></button>
        </div>
        <div class="modal-body">
            <div class="form-section-title">Applicant</div>
            <div class="form-grid">
                <div class="form-group col-6"><label>Full Name</label><span id="m-name" style="font-weight:500;"></span></div>
                <div class="form-group col-6"><label>Email</label><span id="m-email" style="font-weight:500;"></span></div>
                <div class="form-group col-6"><label>Program</label><span id="m-program" style="font-weight:500;"></span></div>
                <div class="form-group col-6"><label>Department</label><span id="m-department" style="font-weight:500;"></span></div>
            </div>

            <div class="form-section-title">Mobility</div>
            <div class="form-grid">
                <div class="form-group col-6"><label>Mobility Program</label><span id="m-mobility-program" style="font-weight:500;"></span></div>
                <div class="form-group col-6"><label>Mobility Type</label><span id="m-mobility"></span></div>
                <div class="form-group col-6"><label>Institution</label><span id="m-institution" style="font-weight:500;"></span></div>
                <div class="form-group col-6"><label>Country</label><span id="m-country" style="font-weight:500;"></span></div>
                <div class="form-group col-6"><label>Documents Status</label><span id="m-docs"></span></div>
            </div>

            <div class="form-section-title">Timeline</div>
            <div class="form-grid">
                <div class="form-group col-6"><label>Date Applied</label><span id="m-created" style="font-weight:500;"></span></div>
                <div class="form-group col-6"><label>Date Approved</label><span id="m-reviewed" style="font-weight:500;"></span></div>
                <div class="form-group col-6"><label>Status</label><span id="m-status"></span></div>
            </div>
        </div>
        <div class="form-actions">
            <button type="button" class="btn-cancel" data-close>Close</button>
        </div>
    </div>
</div>

<script src="../asset/js/admin/student_management.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/student_management.js') ?>"></script>
