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
foreach ($students as $r) {
    $m = trim((string)($r['mobility_type'] ?? ''));
    $c = trim((string)($r['country_name'] ?? ''));
    $t = trim((string)($r['account_type'] ?? ''));
    if ($m !== '') $mobilityTypes[strtolower($m)] = ucfirst(strtolower($m));
    if ($c !== '') $countryNames[strtolower($c)]  = $c;
    if ($t !== '') $typeNames[strtolower($t)]     = ucwords(strtolower($t));
    if (in_array($travelState($r)[0], ['arrived', 'completed'], true)) $arrivedCount++;
}
ksort($mobilityTypes);
ksort($countryNames);
ksort($typeNames);
?>

<link rel="stylesheet" href="../asset/css/applications.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

<style>
    .summary-row { display: flex; flex-wrap: wrap; gap: 12px; margin-bottom: 20px; }
    .summary-card {
        display: flex; align-items: center; gap: 12px;
        min-width: 170px; padding: 14px 18px;
        background: #fff; border: 1px solid #e3e9f3; border-radius: 14px;
    }
    .summary-card i { width: 40px; height: 40px; flex: 0 0 40px; display: grid; place-items: center; border-radius: 12px; background: #eef3fb; color: #1d3f93; }
    .summary-card .summary-num { font-size: 1.5rem; font-weight: 800; line-height: 1.1; color: #0c1f4a; font-variant-numeric: tabular-nums; }
    .summary-card .summary-label { font-size: 0.8rem; color: #64748b; margin-top: 2px; }
    .filter-row { display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 16px; align-items: center; }
    .filter-row select, .filter-row button {
        padding: 10px 14px; border: 1px solid #e2e8f0; border-radius: 8px;
        background: #fff; font-size: 0.9rem; min-width: 160px;
    }
    .filter-row button { min-width: 0; cursor: pointer; }
    .filter-row .as-export { margin-left: auto; background: #1d3f93; color: #fff; border-color: #1d3f93; font-weight: 600; }
    .filter-row .as-export:hover { background: #2f62c9; }
    .filter-row .as-export i { color: #f6cf6b; }
    .as-note { margin: 0 0 16px; padding: 10px 14px; border-radius: 10px; background: #fffbeb; border: 1px solid #fde68a; color: #92400e; font-size: .85rem; }
    .as-type { display: block; font-size: .75rem; color: #64748b; font-weight: 500; }
    .as-travel { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px; font-size: .75rem; font-weight: 700; white-space: nowrap; border: 1px solid transparent; }
    .as-travel.waiting   { background: #f8fafc; color: #64748b; border-color: #e2e8f0; }
    .as-travel.traveling { background: #eef3fb; color: #1d3f93; border-color: #c4d2ec; }
    .as-travel.arrived   { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
    .as-travel.completed { background: #0c1f4a; color: #fff; }
    .as-travel.cancelled { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
    .as-travel-link { display: block; margin-top: 4px; font-size: .72rem; font-weight: 600; color: #1d3f93; text-decoration: none; }
    .as-travel-link:hover { text-decoration: underline; }
    .as-travel-when { display: block; margin-top: 3px; font-size: .72rem; color: #64748b; }

    /* Paging bar: same look as User Management */
    .as-pagination { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px;
        padding: 16px 20px; background: #fff; border: 1px solid #e2e8f0; border-top: 0; border-radius: 0 0 16px 16px; }
    .as-pagination > span { font-size: .85rem; color: #64748b; }
    .as-pages { display: flex; align-items: center; gap: 6px; }
    .as-pages a, .as-pages button {
        min-width: 34px; height: 34px; padding: 0 8px; display: inline-flex; align-items: center; justify-content: center;
        border-radius: 8px; border: 1px solid transparent; background: transparent; color: #475569;
        font: inherit; font-size: .85rem; font-weight: 500; text-decoration: none; cursor: pointer; transition: all .2s;
    }
    .as-pages a:hover:not(.active) { background: #eef3fc; border-color: #e2e8f0; color: #1d3f93; }
    .as-pages a.active { background: #1d3f93; color: #fff; border-color: #1d3f93; }
    .as-pages .page-arrow { border-color: #e2e8f0; background: #fff; }
    .as-pages button:disabled { opacity: .35; cursor: not-allowed; }
    @media (max-width: 700px) { .filter-row select { flex: 1 1 140px; min-width: 0; } .filter-row .as-export { margin-left: 0; } }
</style>

<div class="content">

    <div class="page-header">
        <h2>Approved Participants</h2>
        <p>Students, faculty and staff approved in Applications Management, including those already traveling or completed. Inbound visitors are on the Inbound Participants page.</p>
    </div>

    <?php if ($loadError !== ''): ?>
        <div class="as-note" role="alert"><i class="fa-solid fa-triangle-exclamation"></i> <?= h($loadError) ?></div>
    <?php endif; ?>

    <!-- SUMMARY (updates with the filters) -->
    <div class="summary-row">
        <div class="summary-card">
            <i class="fa-solid fa-user-check" aria-hidden="true"></i>
            <div><div class="summary-num" id="count-total"><?= count($students) ?></div><div class="summary-label">Approved</div></div>
        </div>
        <?php foreach ($mobilityTypes as $key => $label): ?>
            <div class="summary-card">
                <i class="fa-solid <?= $key === 'inbound' ? 'fa-plane-arrival' : 'fa-plane-departure' ?>" aria-hidden="true"></i>
                <div><div class="summary-num" data-count-mobility="<?= h($key) ?>">0</div><div class="summary-label"><?= h($label) ?></div></div>
            </div>
        <?php endforeach; ?>
        <div class="summary-card">
            <i class="fa-solid fa-location-dot" aria-hidden="true"></i>
            <div><div class="summary-num" id="count-arrived"><?= $arrivedCount ?></div><div class="summary-label">Arrived at host</div></div>
        </div>
    </div>

    <div class="toolbar">
        <div class="search-wrap">
            <i class="fa fa-search"></i>
            <input type="text" id="searchInput" placeholder="Search by name, program, country, or partner...">
        </div>
    </div>

    <div class="filter-row">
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

        <select id="travelFilter" aria-label="Travel">
            <option value="">All Travel</option>
            <option value="waiting">Not yet traveled</option>
            <option value="traveling">Traveling</option>
            <option value="arrived">Arrived</option>
            <option value="completed">Completed</option>
            <option value="cancelled">Trip cancelled</option>
        </select>

        <button type="button" id="resetFilters"><i class="fa fa-rotate-left"></i> Reset</button>
        <button type="button" id="exportCsv" class="as-export" title="Download the rows that match the filters"><i class="fa-solid fa-file-csv"></i> Export CSV</button>
    </div>

    <div class="table-section">
        <table class="table-card">
            <thead>
                <tr>
                    <th>Participant</th>
                    <th>Program</th>
                    <th>Country</th>
                    <th>Partner Institution</th>
                    <th>Mobility</th>
                    <th>Term</th>
                    <th>Approved</th>
                    <th>Documents</th>
                    <th>Travel</th>
                    <th>Status</th>
                </tr>
            </thead>

            <tbody id="tableBody">
            <?php if ($students): ?>
                <?php foreach ($students as $row): ?>

                <?php
                    $initials = '';
                    $parts = explode(' ', trim($row['student_name'] ?? ''));
                    foreach ($parts as $part) {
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
                ?>

                <tr data-search="<?= h(mb_strtolower(($row['student_name'] ?? '') . ' ' . ($row['program_name'] ?? '') . ' ' . ($row['country_name'] ?? '') . ' ' . ($row['institution_name'] ?? ''))) ?>"
                    data-mobility="<?= h($mobilityKey) ?>"
                    data-country="<?= h($countryKey) ?>"
                    data-type="<?= h($typeKey) ?>"
                    data-docs="<?= h($docsKey) ?>"
                    data-travel="<?= h($travelKey) ?>">

                    <td>
                        <div class="applicant-cell">
                            <div class="applicant-avatar"><?= h($initials ?: '?') ?></div>
                            <div class="applicant-info">
                                <strong><?= h($row['student_name']) ?></strong>
                                <?php if ($typeKey !== ''): ?><span class="as-type"><?= h(ucwords($typeKey)) ?></span><?php endif; ?>
                            </div>
                        </div>
                    </td>

                    <td><?= h($row['program_name'] ?? '—') ?></td>
                    <td><?= h(($row['country_name'] ?? '') ?: '—') ?></td>
                    <td><?= h(($row['institution_name'] ?? '') ?: '—') ?></td>

                    <td>
                        <span class="status-badge status-submitted">
                            <i class="fa-solid <?= $planeIcon ?>"></i> <?= h(ucfirst($mobilityKey)) ?>
                        </span>
                    </td>

                    <td><?= h($term !== '' ? $term : '—') ?></td>

                    <td class="date-cell"><?= h($fmtDay($row['approval_date'] ?? null)) ?></td>

                    <td>
                        <span class="status-badge <?= $docsKey === 'complete' ? 'status-approved' : 'status-submitted' ?>">
                            <?= $docsKey !== '' ? h(ucfirst($docsKey)) : 'Not submitted' ?>
                        </span>
                    </td>

                    <td>
                        <span class="as-travel <?= h($travelKey) ?>"><?= h($travelLabel) ?></span>
                        <?php if ($travelKey === 'arrived' && !empty($row['arrived_at'])): ?>
                            <span class="as-travel-when"><?= h(date('M d, Y g:i A', strtotime((string)$row['arrived_at']))) ?></span>
                        <?php elseif ($travelKey === 'waiting' || $travelKey === 'traveling'): ?>
                            <a class="as-travel-link" href="dashboard.php?page=travel_information&amp;search=<?= h(rawurlencode((string)array_slice(preg_split('/\s+/', trim((string)($row['student_name'] ?? ''))) ?: [''], -1)[0])) ?>">Open trip &rsaquo;</a>
                        <?php endif; ?>
                    </td>

                    <td>
                        <span class="status-badge status-approved">
                            <?= h(ucfirst($statusKey)) ?>
                        </span>
                    </td>
                </tr>
                <?php endforeach; ?>

                <tr id="noMatchRow" style="display:none;">
                    <td colspan="10" style="text-align:center; padding:28px; color:#64748b;">
                        No participants match your search or filters.
                    </td>
                </tr>
            <?php else: ?>
                <tr>
                    <td colspan="10">
                        <div class="empty-state">
                            <div class="empty-state-icon">
                                <i class="fa fa-folder-open" style="font-size: 30px; color: var(--color-info);"></i>
                            </div>
                            <h3>No approved participants yet</h3>
                            <p>Applicants appear here once they are approved in Applications Management.</p>
                        </div>
                    </td>
                </tr>
            <?php endif; ?>
            </tbody>
        </table>

        <!-- Same paging bar as User Management -->
        <div class="pagination as-pagination">
            <span id="pageInfo">Showing <?= min((int)$limit, count($students)) ?> of <?= count($students) ?> participant<?= count($students) === 1 ? '' : 's' ?></span>
            <div class="pages as-pages" id="pageButtons"></div>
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
    const travelFilter   = document.getElementById('travelFilter');
    const resetBtn       = document.getElementById('resetFilters');
    const exportBtn      = document.getElementById('exportCsv');
    const rows           = Array.from(document.querySelectorAll('#tableBody tr[data-search]'));
    const noMatchRow     = document.getElementById('noMatchRow');
    const pageInfo       = document.getElementById('pageInfo');
    const pageButtons    = document.getElementById('pageButtons');
    const PAGE_SIZE      = <?= max(1, (int)$limit) ?>;
    let currentPage      = 1;
    let currentMatches   = rows.slice();

    function renderPage(matches) {
        const totalPages = Math.max(1, Math.ceil(matches.length / PAGE_SIZE));
        if (currentPage > totalPages) currentPage = totalPages;
        const first   = (currentPage - 1) * PAGE_SIZE;
        const onPage  = matches.slice(first, first + PAGE_SIZE);
        rows.forEach(function (row) { row.style.display = onPage.indexOf(row) !== -1 ? '' : 'none'; });

        pageInfo.textContent = 'Showing ' + onPage.length + ' of ' + matches.length + ' participant' + (matches.length === 1 ? '' : 's');
        pageButtons.innerHTML = '';
        function addButton(html, page, opts) {
            let el;
            if (opts.disabled) {
                el = document.createElement('button');
                el.disabled = true;
            } else {
                el = document.createElement('a');
                el.href = '#';
                el.addEventListener('click', function (e) {
                    e.preventDefault();
                    currentPage = page;
                    renderPage(matches);
                });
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
        const type     = typeFilter.value;
        const mobility = mobilityFilter.value;
        const country  = countryFilter.value;
        const docs     = docsFilter.value;
        const travel   = travelFilter.value;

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
        document.querySelectorAll('[data-count-mobility]').forEach(function (el) {
            el.textContent = perMobility[el.dataset.countMobility] || 0;
        });

        if (noMatchRow) noMatchRow.style.display = (matches.length === 0 && rows.length > 0) ? '' : 'none';
        currentMatches = matches;
        renderPage(matches);
    }

    function refilter() { currentPage = 1; applyFilters(); }
    searchInput.addEventListener('input', refilter);
    [typeFilter, mobilityFilter, countryFilter, docsFilter, travelFilter].forEach(function (s) { s.addEventListener('change', refilter); });
    resetBtn.addEventListener('click', function () {
        searchInput.value = '';
        [typeFilter, mobilityFilter, countryFilter, docsFilter, travelFilter].forEach(function (s) { s.value = ''; });
        refilter();
    });

    /* Export CSV: every row that matches the filters (all pages), for reports */
    exportBtn.addEventListener('click', function () {
        const head = Array.from(document.querySelectorAll('.table-card thead th')).map(function (th) { return th.textContent.trim(); });
        const clean = function (cell) {
            const info = cell.querySelector('.applicant-info');   // skip the avatar initials
            const copy = (info || cell).cloneNode(true);
            copy.querySelectorAll('.as-travel-link').forEach(function (a) { a.remove(); });
            return copy.textContent.replace(/\s+/g, ' ').trim();
        };
        const esc = function (v) { return '"' + String(v).replace(/"/g, '""') + '"'; };
        const lines = [head.map(esc).join(',')];
        currentMatches.forEach(function (row) {
            lines.push(Array.from(row.cells).map(function (c) { return esc(clean(c)); }).join(','));
        });
        const blob = new Blob(['\ufeff' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' });
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = 'approved-participants-' + new Date().toISOString().slice(0, 10) + '.csv';
        document.body.appendChild(a);
        a.click();
        setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 500);
    });

    applyFilters();
})();
</script>