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

<style>
/* ============================================================
   Applicant Directory: same design as Applications
   (users.css + workflow_admin.css, navy / blue / gold). Scoped to .apps-page and #studentModal.
   ============================================================ */
.apps-page, #studentModal {
    --brand-900: #0c1f4a; --brand-800: #17306b; --blue-700: #1d3f93;
    --gold: #f0b429; --gold-deep: #b98512;
    --gradient-primary: linear-gradient(135deg, #2f62c9, #1d3f93);
    --gradient-primary-hover: linear-gradient(135deg, #2755b5, #17306b);
    --tint: #eef3fc; --focus-ring: rgba(29, 63, 147, .22);
    --line: #e2e8f0; --muted: #64748b; --soft: #475569;
}
.content.apps-page { margin: 0 !important; padding: 0 !important; min-height: 0 !important; }

.pp-head { display: flex; flex-direction: column; align-items: flex-start; gap: 12px; margin: 0 0 18px; }
.pp-head-title { font-family: var(--font, 'Oswald', sans-serif); font-size: 26px; font-weight: 600; line-height: 1.15; color: var(--brand-900); margin: 0; }
.pp-head-title::after { content: ''; display: block; width: 44px; height: 4px; border-radius: 4px; margin-top: 10px; background: linear-gradient(90deg, var(--gold), var(--gold-deep)); }
.pp-head-sub { margin: 0; max-width: 720px; font-size: 13.5px; line-height: 1.5; color: var(--muted); }

/* Toolbar: search alone, full row */
.apps-page .toolbar { display: flex; align-items: center; gap: 12px; margin-bottom: 14px; }
.apps-page .search-wrap { flex: 1; min-width: 250px; max-width: 460px; }
.apps-page .search-wrap:focus-within { border-color: var(--blue-700); box-shadow: 0 0 0 3px var(--focus-ring); }

/* Filter bar */
.apps-page .filter-bar { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)) auto auto; gap: 12px; align-items: center; margin-bottom: 20px; padding: 14px 16px; background: #fff; border: 1px solid var(--line); border-top: 3px solid var(--gold); border-radius: 16px; box-shadow: 0 1px 2px rgba(12,31,74,.06); }
.apps-page .filter-bar select { width: 100%; min-width: 0; padding: 9px 34px 9px 12px; font-size: .875rem; font-family: inherit; color: #0f172a; border: 1px solid var(--line); border-radius: 12px; background-color: #f7f9fc; cursor: pointer; appearance: none; -webkit-appearance: none;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%23475569' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E");
    background-repeat: no-repeat; background-position: right 12px center; transition: border-color .2s, box-shadow .2s, background-color .2s; }
.apps-page .filter-bar select:focus { outline: none; background-color: #fff; border-color: var(--blue-700); box-shadow: 0 0 0 3px var(--focus-ring); }
.apps-page .filter-bar button, .apps-page .filter-bar .btn-reset { height: 40px; padding: 0 18px; border-radius: 12px; border: none; background: var(--gradient-primary); color: #fff; font-weight: 600; font-size: .875rem; font-family: inherit; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; gap: 7px; white-space: nowrap; box-shadow: 0 6px 14px -6px rgba(29,63,147,.45); transition: background .2s, transform .2s; text-decoration: none; box-sizing: border-box; }
.apps-page .filter-bar button:hover { background: var(--gradient-primary-hover); transform: translateY(-1px); }
.apps-page .filter-bar .btn-reset { background: #fff; color: var(--blue-700); border: 1px solid var(--line); box-shadow: none; }
.apps-page .filter-bar .btn-reset:hover { background: var(--tint); }

/* Table */
.apps-page .table-card thead { border-bottom: 2px solid var(--gold); }
.apps-page .table-card thead th { color: var(--brand-800); }
.apps-page .table-card tbody tr:hover { background: var(--tint); }
.apps-page .cell-person { font-weight: 600; color: var(--brand-900); }
.apps-page .user-avatar { background: linear-gradient(135deg, var(--blue-700), var(--brand-900)); color: #fff; border: 2px solid var(--gold); }
.apps-page .cell-stack { display: flex; flex-direction: column; gap: 4px; align-items: flex-start; }
.apps-page .cell-note { font-size: .76rem; color: var(--muted); }
.apps-page .status-badge, #studentModal .status-badge { text-transform: none; white-space: nowrap; }
.status-badge.status-submitted { background: var(--tint, #eef3fc); color: var(--blue-700, #1d3f93); }
.status-badge.status-approved, .status-badge.status-complete, .status-badge.status-completed { background: #dcfce7; color: #15803d; }
.status-badge.status-rejected, .status-badge.status-incomplete { background: #fef2f2; color: #b91c1c; }
.status-badge.status-pending { background: #fdf6e3; color: #92400e; }
.apps-page .mp-pill { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px; background: #fdf6e3; color: var(--gold-deep); font-size: .74rem; font-weight: 600; white-space: nowrap; }
.apps-page .actions-cell { width: 1%; white-space: nowrap; }
.apps-page .action-btn { width: 34px; height: 34px; padding: 0; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; border: 1px solid var(--line); background: #fff; color: var(--muted); font-size: .85rem; cursor: pointer; transition: background .15s, color .15s, border-color .15s; }
.apps-page .action-btn i { pointer-events: none; }
.apps-page .view-btn:hover { background: var(--tint); color: var(--blue-700); border-color: #c7d6f3; }
.apps-page .pages a.active { background: var(--gradient-primary); color: #fff; border-color: var(--blue-700); }

/* Modal (same as the Applications view modal) */
#studentModal .modal-header h3 { color: var(--brand-900); }
#studentModal .form-section-title { color: var(--brand-800); border-bottom: 2px solid var(--gold); padding-bottom: 6px; }

@media (max-width: 900px) { .apps-page .filter-bar { grid-template-columns: 1fr 1fr; } }
@media (max-width: 640px) { .apps-page .filter-bar { grid-template-columns: 1fr; } .apps-page .search-wrap { max-width: none; } }
</style>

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

<script>
(function () {
    /* Search: debounced submit of the filter form (same as Applications) */
    var searchInput = document.getElementById('searchInput'), timer;
    if (searchInput) searchInput.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(function () { document.getElementById('filterForm').submit(); }, 400);
    });

    var modal = document.getElementById('studentModal');
    var fmt = function (v) { return (v !== null && v !== undefined && v !== '') ? String(v) : '—'; };
    var fmtDate = function (v) {
        if (!v) return '—';
        var d = new Date(String(v).replace(' ', 'T'));
        return isNaN(d) ? String(v) : d.toLocaleDateString('en-US', { year: 'numeric', month: 'short', day: 'numeric' });
    };
    var badge = function (el, value, cls) {
        el.textContent = '';
        if (!value) { el.textContent = '—'; return; }
        var s = document.createElement('span');
        s.className = 'status-badge ' + (cls || 'status-' + String(value).toLowerCase().replace(/[^a-z0-9]+/g, '_'));
        s.textContent = String(value).charAt(0).toUpperCase() + String(value).slice(1);
        el.appendChild(s);
    };
    var set = function (id, v) { document.getElementById(id).textContent = fmt(v); };

    function open(data) {
        set('m-header-name', data.student_name); set('m-header-email', data.student_email);
        set('m-name', data.student_name); set('m-email', data.student_email);
        set('m-program', data.program); set('m-department', data.department);
        set('m-mobility-program', data.mobility_program ? String(data.mobility_program).replace(/\b\w/g, function (c) { return c.toUpperCase(); }) : '');
        badge(document.getElementById('m-mobility'), data.mobility_type, 'status-submitted');
        set('m-institution', data.institution); set('m-country', data.country);
        badge(document.getElementById('m-docs'), data.documents_status);
        document.getElementById('m-created').textContent = fmtDate(data.created_at);
        document.getElementById('m-reviewed').textContent = fmtDate(data.reviewed_at);
        badge(document.getElementById('m-status'), data.status);
        modal.classList.add('open');
        document.body.style.overflow = 'hidden';
    }
    function close() { modal.classList.remove('open'); document.body.style.overflow = ''; }

    document.getElementById('tableBody').addEventListener('click', function (e) {
        var btn = e.target.closest('.view-btn[data-student]');
        if (!btn) return;
        try { open(JSON.parse(btn.getAttribute('data-student') || '{}')); } catch (err) { console.error(err); }
    });
    modal.addEventListener('click', function (e) { if (e.target === modal || e.target.closest('[data-close]')) close(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
})();
</script>
