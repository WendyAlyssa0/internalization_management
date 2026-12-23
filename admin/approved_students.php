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

<link rel="stylesheet" href="../asset/css/admin/approved_students.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/approved_students.css') ?>">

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
window.APPROVED_STUDENTS_DATA = {
    PAGE_SIZE: <?= max(1, (int)$limit) ?>,
};
</script>
<script src="../asset/js/admin/approved_students.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/approved_students.js') ?>"></script>