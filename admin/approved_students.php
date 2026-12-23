<?php
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/roles.php'; // Includes session_start()
require_once __DIR__ . '/role_helpers.php';

/* =========================
   AUTHENTICATION
========================= */
if (!isset($_SESSION['user_id'])) {
    header('Location: ../public/login.php');
    exit();
}

/* =========================
   AUTHORIZATION
   Only Staff (Admin, Approvers, Coordinators) can view this list.
   Applicants cannot see other applicants' data.
========================= */
if (!canManageActivities() && !isApprover() && !isAdmin()) {
    http_response_code(403);
    exit('Forbidden — you do not have permission to view approved students.');
}

$pdo = db();
date_default_timezone_set('Asia/Manila');

$limit = 8; // rows per page (paging runs in the browser)

if (!function_exists('h')) {
    function h($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

/** True when $table has $column (the page also works on older databases). */
if (!function_exists('asHasColumn')) {
    function asHasColumn(PDO $pdo, string $table, string $column): bool
    {
        static $cache = [];
        $key = $table . '.' . $column;
        if (!array_key_exists($key, $cache)) {
            try {
                $cache[$key] = (bool)$pdo->query("SHOW COLUMNS FROM `$table` LIKE " . $pdo->quote($column))->fetchColumn();
            } catch (Throwable $e) {
                $cache[$key] = false;
            }
        }
        return $cache[$key];
    }
}

/*
|--------------------------------------------------------------------------
| Approved participants
|--------------------------------------------------------------------------
| Approved, traveling and completed all passed approval: listing only "approved"
| made people disappear once they travelled.
| - Mobility: the application's own type, else the program's direction, else Outbound.
| - Partner institution: the application's, else the program's partner.
| - Arrival: the participant's check-in on Mobility & Travel ("I have arrived"),
|   when travel_information has arrival_confirmed_at (Sir Kim: how to know they arrived).
*/
$hasDirection = asHasColumn($pdo, 'programs', 'mobility_direction');
$hasApprovalDate = asHasColumn($pdo, 'applications', 'approval_date');
$hasArrival = asHasColumn($pdo, 'travel_information', 'arrival_confirmed_at');
$hasTravelApp = asHasColumn($pdo, 'travel_information', 'application_id');
$hasTravelStatus = asHasColumn($pdo, 'travel_information', 'travel_status');
$hasPartnerId = asHasColumn($pdo, 'programs', 'partner_id');

$travelMatch = $hasTravelApp ? "t.user_id = a.applicant_id AND (t.application_id = a.id OR t.application_id IS NULL)" : "t.user_id = a.applicant_id";

$sql = "
SELECT
    a.id,
    CONCAT(
        u.first_name, ' ',
        IF(u.middle_name IS NULL OR u.middle_name = '', '', CONCAT(LEFT(u.middle_name, 1), '. ')),
        u.last_name
    ) AS student_name,
    u.account_type,
    p.program_name,
    c.country_name,
    " . ($hasPartnerId ? "COALESCE(NULLIF(TRIM(a.institution), ''), partner.institution_name)" : "a.institution") . " AS institution_name,
    COALESCE(NULLIF(TRIM(a.mobility_type), ''), " . ($hasDirection ? "NULLIF(TRIM(p.mobility_direction), ''), " : '') . "'Outbound') AS mobility_type,
    a.semester,
    a.school_year,
    " . ($hasApprovalDate ? "COALESCE(a.approval_date, a.reviewed_at)" : "a.reviewed_at") . " AS approval_date,
    a.documents_status,
    a.status,
    " . ($hasArrival ? "(SELECT MAX(t.arrival_confirmed_at) FROM travel_information t WHERE $travelMatch)" : "NULL") . " AS arrived_at,
    " . ($hasTravelStatus ? "(SELECT t.travel_status FROM travel_information t WHERE $travelMatch ORDER BY t.id DESC LIMIT 1)" : "NULL") . " AS travel_status
FROM applications a
LEFT JOIN users u ON a.applicant_id = u.id
LEFT JOIN programs p ON a.program_id = p.id
" . ($hasPartnerId ? "LEFT JOIN partners partner ON partner.id = p.partner_id" : '') . "
LEFT JOIN countries c ON p.country_id = c.id
WHERE LOWER(TRIM(a.status)) IN ('approved', 'traveling', 'completed')
ORDER BY approval_date DESC, a.id DESC
";

$loadError = '';
try {
    $students = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('approved_students: ' . $e->getMessage());
    $loadError = 'Some details could not be loaded, so a shorter list is shown.';
    try {   // the original, simpler query
        $students = $pdo->query("
            SELECT a.id, CONCAT(u.first_name, ' ', u.last_name) AS student_name, u.account_type,
                   p.program_name, c.country_name, a.institution AS institution_name,
                   COALESCE(NULLIF(TRIM(a.mobility_type), ''), 'Outbound') AS mobility_type,
                   a.semester, a.school_year, a.reviewed_at AS approval_date, a.documents_status, a.status,
                   NULL AS arrived_at, NULL AS travel_status
            FROM applications a
            LEFT JOIN users u ON a.applicant_id = u.id
            LEFT JOIN programs p ON a.program_id = p.id
            LEFT JOIN countries c ON p.country_id = c.id
            WHERE LOWER(TRIM(a.status)) IN ('approved', 'traveling', 'completed')
            ORDER BY a.reviewed_at DESC
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e2) {
        error_log('approved_students fallback: ' . $e2->getMessage());
        $students = [];
        $loadError = 'The approved list could not be loaded right now.';
    }
}

/** Travel state for the Travel column: [key, label] */
$travelState = static function (array $r): array {
    $status = strtolower(trim((string)$r['status']));
    $travel = strtolower(trim((string)($r['travel_status'] ?? '')));
    if ($status === 'completed' || $travel === 'completed') return ['completed', 'Completed'];
    if (!empty($r['arrived_at']))                          return ['arrived', 'Arrived'];
    if ($travel === 'rejected')                            return ['cancelled', 'Trip cancelled'];
    if ($status === 'traveling' || $travel === 'traveling') return ['traveling', 'Traveling'];
    return ['waiting', 'Not yet traveled'];
};
$fmtDay = static fn($d) => (!empty($d) && ($t = strtotime((string)$d)) > 0) ? date('M d, Y', $t) : '—';

/* Filter options come from the real data, so nothing is guessed */
$mobilityTypes = [];
$countryNames  = [];
$typeNames     = [];
$arrivedCount  = 0;
$travelCounts  = [];
foreach ($students as $r) {
    $m = trim((string)($r['mobility_type'] ?? ''));
    $c = trim((string)($r['country_name'] ?? ''));
    $t = trim((string)($r['account_type'] ?? ''));
    if ($m !== '') $mobilityTypes[strtolower($m)] = ucfirst(strtolower($m));
    if ($c !== '') $countryNames[strtolower($c)]  = $c;
    if ($t !== '') $typeNames[strtolower($t)]     = ucwords(strtolower($t));
    if (in_array($travelState($r)[0], ['arrived', 'completed'], true)) $arrivedCount++;
    $travelCounts[$travelState($r)[0]] = ($travelCounts[$travelState($r)[0]] ?? 0) + 1;
}
ksort($mobilityTypes);
ksort($countryNames);
ksort($typeNames);
?>

<link rel="stylesheet" href="../asset/css/users.css">
<link rel="stylesheet" href="../asset/css/workflow_admin.css">

<style>
/* ============================================================
   Approved Participants: same design as Applications
   (users.css + workflow_admin.css, navy / blue / gold). Scoped to .apps-page.
   ============================================================ */
.apps-page {
    --brand-900: #0c1f4a; --brand-800: #17306b; --blue-700: #1d3f93;
    --gold: #f0b429; --gold-deep: #b98512;
    --gradient-primary: linear-gradient(135deg, #2f62c9, #1d3f93);
    --gradient-primary-hover: linear-gradient(135deg, #2755b5, #17306b);
    --tint: #eef3fc; --focus-ring: rgba(29, 63, 147, .22);
    --line: #e2e8f0; --muted: #64748b; --soft: #475569;
}
.content.apps-page { margin: 0 !important; padding: 0 !important; min-height: 0 !important; }

/* Header */
.pp-head { display: flex; flex-direction: column; align-items: flex-start; gap: 12px; margin: 0 0 18px; }
.pp-head-title { font-family: var(--font, 'Oswald', sans-serif); font-size: 26px; font-weight: 600; line-height: 1.15; color: var(--brand-900); margin: 0; }
.pp-head-title::after { content: ''; display: block; width: 44px; height: 4px; border-radius: 4px; margin-top: 10px; background: linear-gradient(90deg, var(--gold), var(--gold-deep)); }
.pp-head-sub { margin: 0; max-width: 720px; font-size: 13.5px; line-height: 1.5; color: var(--muted); }

/* Summary strip (same look as the Applications review-flow strip) */
.apps-page .review-hint { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 10px; margin: 0 0 18px; padding: 12px 16px; background: #fff; border: 1px solid var(--line); border-left: 4px solid var(--gold); border-radius: 12px; box-shadow: 0 1px 2px rgba(12,31,74,.06); font-size: .82rem; color: var(--soft); }
.apps-page .review-hint .rh-step { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 9999px; background: var(--tint); color: var(--blue-700); font-weight: 500; }
.apps-page .review-hint .rh-step b { font-variant-numeric: tabular-nums; }
.apps-page .review-hint .rh-sep { font-size: .65rem; color: #cbd5e1; }

/* Toolbar: search + tabs */
.apps-page .toolbar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 14px; }
.apps-page .search-wrap { flex: 1; min-width: 250px; max-width: 460px; }
.apps-page .search-wrap:focus-within { border-color: var(--blue-700); box-shadow: 0 0 0 3px var(--focus-ring); }
.apps-page .tabs { display: flex; gap: 4px; background: #fff; border: 1px solid var(--line); border-radius: 9999px; padding: 4px; box-shadow: 0 1px 2px rgba(12,31,74,.06); flex-wrap: wrap; }
.apps-page .tabs button { border: 0; background: transparent; font: inherit; font-size: .875rem; font-weight: 500; color: var(--soft); padding: 6px 16px; border-radius: 9999px; cursor: pointer; transition: background .2s, color .2s; display: inline-flex; align-items: center; gap: 6px; }
.apps-page .tabs button:hover:not(.active) { background: var(--tint); color: var(--blue-700); }
.apps-page .tabs button.active { background: var(--gradient-primary); color: #fff; box-shadow: 0 4px 10px -4px rgba(29,63,147,.5); }
.apps-page .tabs .tab-count { min-width: 18px; height: 18px; padding: 0 5px; border-radius: 999px; background: #fdf6e3; color: var(--gold-deep); font-size: .7rem; font-weight: 700; display: inline-grid; place-items: center; }
.apps-page .tabs button.active .tab-count { background: rgba(255,255,255,.2); color: #fff; }

/* Filter bar */
.apps-page .filter-bar { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)) auto auto; gap: 12px; align-items: center; margin-bottom: 20px; padding: 14px 16px; background: #fff; border: 1px solid var(--line); border-top: 3px solid var(--gold); border-radius: 16px; box-shadow: 0 1px 2px rgba(12,31,74,.06); }
.apps-page .filter-bar select { width: 100%; min-width: 0; padding: 9px 34px 9px 12px; font-size: .875rem; font-family: inherit; color: #0f172a; border: 1px solid var(--line); border-radius: 12px; background-color: #f7f9fc; cursor: pointer; appearance: none; -webkit-appearance: none;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%23475569' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E");
    background-repeat: no-repeat; background-position: right 12px center; transition: border-color .2s, box-shadow .2s, background-color .2s; }
.apps-page .filter-bar select:focus { outline: none; background-color: #fff; border-color: var(--blue-700); box-shadow: 0 0 0 3px var(--focus-ring); }
.apps-page .filter-bar button { height: 40px; padding: 0 18px; border-radius: 12px; border: none; background: var(--gradient-primary); color: #fff; font-weight: 600; font-size: .875rem; font-family: inherit; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; gap: 7px; white-space: nowrap; box-shadow: 0 6px 14px -6px rgba(29,63,147,.45); transition: background .2s, transform .2s; }
.apps-page .filter-bar button:hover { background: var(--gradient-primary-hover); transform: translateY(-1px); }
.apps-page .filter-bar button i { color: #f6cf6b; }
.apps-page .filter-bar .btn-reset { background: #fff; color: var(--blue-700); border: 1px solid var(--line); box-shadow: none; }
.apps-page .filter-bar .btn-reset:hover { background: var(--tint); }
.apps-page .filter-bar .btn-reset i { color: var(--blue-700); }

/* Table */
.apps-page .table-card thead { border-bottom: 2px solid var(--gold); }
.apps-page .table-card thead th { color: var(--brand-800); }
.apps-page .table-card tbody tr:hover { background: var(--tint); }
.apps-page .cell-person { font-weight: 600; color: var(--brand-900); }
.apps-page .user-avatar { background: linear-gradient(135deg, var(--blue-700), var(--brand-900)); color: #fff; border: 2px solid var(--gold); }
.apps-page .cell-stack { display: flex; flex-direction: column; gap: 4px; align-items: flex-start; }
.apps-page .cell-note { font-size: .76rem; color: var(--muted); }
.apps-page .status-badge { text-transform: none; white-space: nowrap; }
.status-badge.status-submitted { background: var(--tint, #eef3fc); color: var(--blue-700, #1d3f93); }
.status-badge.status-approved, .status-badge.status-completed { background: #dcfce7; color: #15803d; }
.status-badge.status-rejected { background: #fef2f2; color: #b91c1c; }
.status-badge.status-pending { background: #fdf6e3; color: #92400e; }
.status-badge.status-none { background: #f1f5f9; color: #64748b; }
.status-badge.status-done { background: #0c1f4a; color: #fff; }
.apps-page .trip-link { display: inline-flex; align-items: center; gap: 4px; font-size: .76rem; font-weight: 600; color: var(--blue-700); text-decoration: none; }
.apps-page .trip-link:hover { text-decoration: underline; }
.apps-page .as-note { margin: 0 0 16px; padding: 12px 16px; border-radius: 12px; background: #fffbeb; border: 1px solid #fde68a; color: #92400e; font-size: .85rem; }

/* Pagination */
.apps-page .pages a.active { background: var(--gradient-primary); color: #fff; border-color: var(--blue-700); }

@media (max-width: 1200px) { .apps-page .filter-bar { grid-template-columns: repeat(2, minmax(0, 1fr)); } .apps-page .filter-bar button { width: 100%; } }
@media (max-width: 640px) {
    .apps-page .filter-bar { grid-template-columns: 1fr; }
    .apps-page .toolbar { flex-direction: column; align-items: stretch; }
    .apps-page .search-wrap { max-width: none; }
    .apps-page .tabs { justify-content: center; }
}
</style>

<div class="content apps-page">
    <header class="pp-head">
        <h2 class="pp-head-title">Approved Participants</h2>
        <p class="pp-head-sub">Students, faculty and staff approved in Applications Management, including those already traveling or completed. Inbound visitors are on the Inbound Participants page.</p>
    </header>

    <?php if ($loadError !== ''): ?>
        <div class="as-note" role="alert"><i class="fa-solid fa-triangle-exclamation"></i> <?= h($loadError) ?></div>
    <?php endif; ?>

    <!-- Summary (updates with the search and filters) -->
    <div class="review-hint" role="note">
        <span class="rh-step"><i class="fa-solid fa-user-check" aria-hidden="true"></i> <b id="count-total"><?= count($students) ?></b> Approved</span>
        <?php foreach ($mobilityTypes as $key => $label): ?>
            <i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
            <span class="rh-step"><i class="fa-solid <?= $key === 'inbound' ? 'fa-plane-arrival' : 'fa-plane-departure' ?>" aria-hidden="true"></i> <b data-count-mobility="<?= h($key) ?>">0</b> <?= h($label) ?></span>
        <?php endforeach; ?>
        <i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <b id="count-arrived"><?= $arrivedCount ?></b> Arrived at host</span>
    </div>

    <div class="toolbar">
        <div class="search-wrap">
            <i class="fa fa-search"></i>
            <input type="text" id="searchInput" placeholder="Search by name / program / country / partner">
        </div>
        <div class="tabs" id="travelTabs" role="tablist" aria-label="Travel">
            <?php foreach (['' => 'All', 'waiting' => 'Not yet traveled', 'traveling' => 'Traveling', 'arrived' => 'Arrived', 'completed' => 'Completed'] as $tk => $tl): ?>
                <button type="button" role="tab" data-travel="<?= h($tk) ?>" class="<?= $tk === '' ? 'active' : '' ?>" aria-selected="<?= $tk === '' ? 'true' : 'false' ?>"><?= h($tl) ?><?php if ($tk !== '' && !empty($travelCounts[$tk])): ?><span class="tab-count"><?= (int)$travelCounts[$tk] ?></span><?php endif; ?></button>
            <?php endforeach; ?>
            <?php if (!empty($travelCounts['cancelled'])): ?>
                <button type="button" role="tab" data-travel="cancelled" aria-selected="false">Cancelled<span class="tab-count"><?= (int)$travelCounts['cancelled'] ?></span></button>
            <?php endif; ?>
        </div>
    </div>

    <div class="filter-bar">
        <select id="typeFilter" aria-label="Participant type">
            <option value="">All Types</option>
            <?php foreach ($typeNames as $key => $label): ?>
                <option value="<?= h($key) ?>"><?= h($label) ?></option>
            <?php endforeach; ?>
        </select>
        <select id="mobilityFilter" aria-label="Mobility type">
            <option value="">All Mobility Types</option>
            <?php foreach ($mobilityTypes as $key => $label): ?>
                <option value="<?= h($key) ?>"><?= h($label) ?></option>
            <?php endforeach; ?>
        </select>
        <select id="countryFilter" aria-label="Country">
            <option value="">All Countries</option>
            <?php foreach ($countryNames as $key => $label): ?>
                <option value="<?= h($key) ?>"><?= h($label) ?></option>
            <?php endforeach; ?>
        </select>
        <select id="docsFilter" aria-label="Documents">
            <option value="">All Documents</option>
            <option value="complete">Complete</option>
            <option value="incomplete">Not complete</option>
        </select>
        <button type="button" id="resetFilters" class="btn-reset"><i class="fa fa-rotate-left"></i> Reset</button>
        <button type="button" id="exportCsv" title="Download the rows that match the filters"><i class="fa-solid fa-file-csv"></i> Export CSV</button>
    </div>

    <div class="table-card">
        <table>
            <thead>
                <tr>
                    <th>Participant</th>
                    <th>Program</th>
                    <th>Destination</th>
                    <th>Documents</th>
                    <th>Travel</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody id="tableBody">
            <?php if ($students): ?>
                <?php foreach ($students as $row):
                    $initials = '';
                    foreach (explode(' ', trim($row['student_name'] ?? '')) as $part) {
                        if ($part !== '') $initials .= mb_strtoupper(mb_substr($part, 0, 1));
                        if (mb_strlen($initials) >= 2) break;
                    }
                    $mobilityKey = strtolower(trim((string)($row['mobility_type'] ?? '')));
                    $countryKey  = strtolower(trim((string)($row['country_name'] ?? '')));
                    $typeKey     = strtolower(trim((string)($row['account_type'] ?? '')));
                    $docsKey     = strtolower(trim((string)($row['documents_status'] ?? '')));
                    $statusKey   = strtolower(trim((string)($row['status'] ?? '')));
                    [$travelKey, $travelLabel] = $travelState($row);
                    $planeIcon   = $mobilityKey === 'inbound' ? 'fa-plane-arrival' : 'fa-plane-departure';
                    $term        = trim(($row['semester'] ?? '') . ' ' . ($row['school_year'] ?? ''));
                    $travelCls   = ['waiting' => 'status-none', 'traveling' => 'status-submitted', 'arrived' => 'status-approved', 'completed' => 'status-done', 'cancelled' => 'status-rejected'][$travelKey];
                    $statusCls   = $statusKey === 'completed' ? 'status-done' : ($statusKey === 'traveling' ? 'status-submitted' : 'status-approved');
                ?>
                <tr data-search="<?= h(mb_strtolower(($row['student_name'] ?? '') . ' ' . ($row['program_name'] ?? '') . ' ' . ($row['country_name'] ?? '') . ' ' . ($row['institution_name'] ?? ''))) ?>"
                    data-mobility="<?= h($mobilityKey) ?>" data-country="<?= h($countryKey) ?>" data-type="<?= h($typeKey) ?>"
                    data-docs="<?= h($docsKey) ?>" data-travel="<?= h($travelKey) ?>">
                    <td data-csv="<?= h(trim(($row['student_name'] ?? '') . ($typeKey !== '' ? ' (' . ucwords($typeKey) . ')' : ''))) ?>">
                        <div class="user-name-cell">
                            <div class="user-avatar"><?= h($initials ?: '?') ?></div>
                            <div>
                                <div class="cell-person"><?= h($row['student_name']) ?></div>
                                <?php if ($typeKey !== ''): ?><div class="cell-sub"><?= h(ucwords($typeKey)) ?></div><?php endif; ?>
                            </div>
                        </div>
                    </td>
                    <td data-csv="<?= h(implode(' · ', array_filter([($row['program_name'] ?? ''), ucfirst($mobilityKey), $term]))) ?>">
                        <div class="cell-stack">
                            <span><?= h($row['program_name'] ?? '—') ?></span>
                            <?php if ($term !== ''): ?><span class="cell-note"><?= h($term) ?></span><?php endif; ?>
                            <span class="status-badge status-submitted"><i class="fa-solid <?= $planeIcon ?>"></i> <?= h(ucfirst($mobilityKey)) ?></span>
                        </div>
                    </td>
                    <td data-csv="<?= h(trim(($row['institution_name'] ?? '') . ', ' . ($row['country_name'] ?? ''), ', ')) ?>">
                        <div class="cell-stack">
                            <span><?= h(($row['country_name'] ?? '') ?: '—') ?></span>
                            <?php if (!empty($row['institution_name'])): ?><span class="cell-note"><?= h($row['institution_name']) ?></span><?php endif; ?>
                        </div>
                    </td>
                    <td>
                        <span class="status-badge <?= $docsKey === 'complete' ? 'status-approved' : ($docsKey !== '' ? 'status-pending' : 'status-none') ?>"><?= $docsKey !== '' ? h(ucfirst($docsKey)) : 'Not submitted' ?></span>
                    </td>
                    <td data-csv="<?= h($travelLabel . ($travelKey === 'arrived' && !empty($row['arrived_at']) ? ' ' . date('M d, Y g:i A', strtotime((string)$row['arrived_at'])) : '')) ?>">
                        <div class="cell-stack">
                            <span class="status-badge <?= $travelCls ?>"><?= h($travelLabel) ?></span>
                            <?php if ($travelKey === 'arrived' && !empty($row['arrived_at'])): ?>
                                <span class="cell-note"><?= h(date('M d, Y g:i A', strtotime((string)$row['arrived_at']))) ?></span>
                            <?php elseif ($travelKey === 'waiting' || $travelKey === 'traveling'): ?>
                                <a class="trip-link" href="dashboard.php?page=travel_information&amp;search=<?= h(rawurlencode((string)array_slice(preg_split('/\s+/', trim((string)($row['student_name'] ?? ''))) ?: [''], -1)[0])) ?>">Open trip <i class="fa-solid fa-angle-right"></i></a>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td data-csv="<?= h(ucfirst($statusKey) . ' (approved ' . $fmtDay($row['approval_date'] ?? null) . ')') ?>">
                        <div class="cell-stack">
                            <span class="status-badge <?= $statusCls ?>"><?= h(ucfirst($statusKey)) ?></span>
                            <span class="cell-note" style="white-space:nowrap">Approved <?= h($fmtDay($row['approval_date'] ?? null)) ?></span>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                <tr id="noMatchRow" style="display:none;">
                    <td colspan="6">
                        <div class="empty-state">
                            <h3>No participants found</h3>
                            <p>Try adjusting your search or filters.</p>
                        </div>
                    </td>
                </tr>
            <?php else: ?>
                <tr>
                    <td colspan="6">
                        <div class="empty-state">
                            <div class="empty-state-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="16 11 18 13 22 9"/></svg>
                            </div>
                            <h3>No approved participants yet</h3>
                            <p>Applicants appear here once they are approved in Applications Management.</p>
                        </div>
                    </td>
                </tr>
            <?php endif; ?>
            </tbody>
        </table>

        <div class="pagination">
            <span id="pageInfo">Showing <?= min((int)$limit, count($students)) ?> of <?= count($students) ?> participant<?= count($students) === 1 ? '' : 's' ?></span>
            <div class="pages" id="pageButtons"></div>
        </div>
    </div>
</div>

<script>
(function () {
    const searchInput    = document.getElementById('searchInput');
    const typeFilter     = document.getElementById('typeFilter');
    const mobilityFilter = document.getElementById('mobilityFilter');
    const countryFilter  = document.getElementById('countryFilter');
    const docsFilter     = document.getElementById('docsFilter');
    const tabs           = Array.from(document.querySelectorAll('#travelTabs button'));
    const resetBtn       = document.getElementById('resetFilters');
    const exportBtn      = document.getElementById('exportCsv');
    const rows           = Array.from(document.querySelectorAll('#tableBody tr[data-search]'));
    const noMatchRow     = document.getElementById('noMatchRow');
    const pageInfo       = document.getElementById('pageInfo');
    const pageButtons    = document.getElementById('pageButtons');
    const PAGE_SIZE      = <?= max(1, (int)$limit) ?>;
    let travel           = '';
    let currentPage      = 1;
    let currentMatches   = rows.slice();

    function renderPage(matches) {
        const totalPages = Math.max(1, Math.ceil(matches.length / PAGE_SIZE));
        if (currentPage > totalPages) currentPage = totalPages;
        const first  = (currentPage - 1) * PAGE_SIZE;
        const onPage = matches.slice(first, first + PAGE_SIZE);
        rows.forEach(function (row) { row.style.display = onPage.indexOf(row) !== -1 ? '' : 'none'; });
        pageInfo.textContent = 'Showing ' + onPage.length + ' of ' + matches.length + ' participant' + (matches.length === 1 ? '' : 's');
        pageButtons.innerHTML = '';
        function addButton(html, page, opts) {
            let el;
            if (opts.disabled) { el = document.createElement('button'); el.disabled = true; }
            else {
                el = document.createElement('a'); el.href = '#';
                el.addEventListener('click', function (e) { e.preventDefault(); currentPage = page; renderPage(matches); });
            }
            el.innerHTML = html;
            if (opts.arrow) el.classList.add('page-arrow');
            if (opts.active) el.classList.add('active');
            if (opts.label) el.setAttribute('aria-label', opts.label);
            pageButtons.appendChild(el);
        }
        addButton('<i class="fa fa-angle-left"></i>', currentPage - 1, { arrow: true, label: 'Previous page', disabled: currentPage <= 1 });
        for (let i = 1; i <= totalPages; i++) addButton(String(i), i, { active: i === currentPage, label: 'Page ' + i });
        addButton('<i class="fa fa-angle-right"></i>', currentPage + 1, { arrow: true, label: 'Next page', disabled: currentPage >= totalPages });
    }

    function applyFilters() {
        const keyword  = searchInput.value.toLowerCase().trim();
        const type     = typeFilter.value, mobility = mobilityFilter.value, country = countryFilter.value, docs = docsFilter.value;
        const perMobility = {};
        let arrived = 0;
        const matches = rows.filter(function (row) {
            const show = (row.dataset.search || '').includes(keyword)
                && (!type     || row.dataset.type === type)
                && (!mobility || row.dataset.mobility === mobility)
                && (!country  || row.dataset.country === country)
                && (!travel   || row.dataset.travel === travel)
                && (!docs || (docs === 'complete' ? row.dataset.docs === 'complete' : row.dataset.docs !== 'complete'));
            if (show) {
                perMobility[row.dataset.mobility] = (perMobility[row.dataset.mobility] || 0) + 1;
                if (row.dataset.travel === 'arrived' || row.dataset.travel === 'completed') arrived++;
            }
            return show;
        });
        document.getElementById('count-total').textContent = matches.length;
        document.getElementById('count-arrived').textContent = arrived;
        document.querySelectorAll('[data-count-mobility]').forEach(function (el) { el.textContent = perMobility[el.dataset.countMobility] || 0; });
        if (noMatchRow) noMatchRow.style.display = (matches.length === 0 && rows.length > 0) ? '' : 'none';
        currentMatches = matches;
        renderPage(matches);
    }

    function refilter() { currentPage = 1; applyFilters(); }
    function setTab(key) {
        travel = key;
        tabs.forEach(function (t) { const on = t.dataset.travel === key; t.classList.toggle('active', on); t.setAttribute('aria-selected', on ? 'true' : 'false'); });
        refilter();
    }
    tabs.forEach(function (t) { t.addEventListener('click', function () { setTab(t.dataset.travel); }); });
    searchInput.addEventListener('input', refilter);
    [typeFilter, mobilityFilter, countryFilter, docsFilter].forEach(function (s) { s.addEventListener('change', refilter); });
    resetBtn.addEventListener('click', function () {
        searchInput.value = '';
        [typeFilter, mobilityFilter, countryFilter, docsFilter].forEach(function (s) { s.value = ''; });
        setTab('');
    });

    /* Export CSV: every row that matches the search, tab and filters (all pages) */
    exportBtn.addEventListener('click', function () {
        const head = Array.from(document.querySelectorAll('.table-card thead th')).map(function (th) { return th.textContent.trim(); });
        const text = function (cell) { return cell.dataset.csv !== undefined ? cell.dataset.csv : cell.textContent.replace(/\s+/g, ' ').trim(); };
        const esc = function (v) { return '"' + String(v).replace(/"/g, '""') + '"'; };
        const lines = [head.map(esc).join(',')];
        currentMatches.forEach(function (row) { lines.push(Array.from(row.cells).map(function (c) { return esc(text(c)); }).join(',')); });
        const blob = new Blob(['\ufeff' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' });
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = 'approved-participants-' + new Date().toISOString().slice(0, 10) + '.csv';
        document.body.appendChild(a); a.click();
        setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 500);
    });

    applyFilters();
})();
</script>