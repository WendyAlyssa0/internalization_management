<?php
declare(strict_types=1);
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/role_helpers.php';

if (empty($_SESSION['user_id']) || !canManageSystem()) {
    http_response_code(empty($_SESSION['user_id']) ? 401 : 403);
    exit('Access denied.');
}

$pdo = db();
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    if (!hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(419);
        echo json_encode(['success' => false, 'message' => 'Your session expired. Refresh the page and try again.']);
        exit;
    } else {
        $action = (string)($_POST['action'] ?? '');
        $id = (int)($_POST['id'] ?? 0);
        try {
            if ($action === 'save') {
                $campusId = (int)($_POST['campus_id'] ?? 0);
                $programName = trim((string)($_POST['program_name'] ?? ''));
                if ($campusId <= 0 || $programName === '' || mb_strlen($programName) > 255) {
                    throw new RuntimeException('Choose a campus and enter a degree-program name up to 255 characters.');
                }
                $campusCheck = $pdo->prepare("SELECT id FROM campuses WHERE id = ? AND status = 'active'");
                $campusCheck->execute([$campusId]);
                if (!$campusCheck->fetchColumn()) {
                    throw new RuntimeException('Choose an active campus.');
                }
                if ($id > 0) {
                    $existingCheck = $pdo->prepare('SELECT campus_id, program_name FROM degree_programs WHERE id = ?');
                    $existingCheck->execute([$id]);
                    $before = $existingCheck->fetch(PDO::FETCH_ASSOC);
                    if (!$before) {
                        throw new RuntimeException('Degree program not found.');
                    }
                    $pdo->beginTransaction();
                    $stmt = $pdo->prepare('UPDATE degree_programs SET campus_id = ?, program_name = ? WHERE id = ?');
                    $stmt->execute([$campusId, $programName, $id]);
                    /* Applicants keep their degree program as text: a rename on the same campus
                       follows them, so their profile and the Applications filters stay matched. */
                    $moved = 0;
                    if ((int)$before['campus_id'] === $campusId && $before['program_name'] !== $programName) {
                        $sync = $pdo->prepare('UPDATE users SET program = ? WHERE campus_id = ? AND program = ?');
                        $sync->execute([$programName, $campusId, $before['program_name']]);
                        $moved = $sync->rowCount();
                    }
                    $pdo->commit();
                    echo json_encode(['success' => true, 'message' => 'Degree program updated.'
                        . ($moved ? ' ' . $moved . ' applicant' . ($moved === 1 ? '' : 's') . ' now show the new name.' : '')]);
                } else {
                    $stmt = $pdo->prepare("INSERT INTO degree_programs (campus_id, program_name, status) VALUES (?, ?, 'active')");
                    $stmt->execute([$campusId, $programName]);
                    echo json_encode(['success' => true, 'message' => 'Degree program added.']);
                }
                exit;
            }
            if ($action === 'toggle' && $id > 0) {
                $existingCheck = $pdo->prepare('SELECT id FROM degree_programs WHERE id = ?');
                $existingCheck->execute([$id]);
                if (!$existingCheck->fetchColumn()) {
                    throw new RuntimeException('Degree program not found.');
                }
                $stmt = $pdo->prepare("
                    UPDATE degree_programs
                    SET status = CASE WHEN status = 'active' THEN 'inactive' ELSE 'active' END
                    WHERE id = ?
                ");
                $stmt->execute([$id]);
                echo json_encode(['success' => true, 'message' => 'Degree program status updated.']);
                exit;
            }
            throw new RuntimeException('Unknown degree-program action.');
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('degree program save failed: ' . $exception->getMessage());
            $message = $exception->getCode() === '23000'
                ? 'That degree program is already listed for this campus.'
                : 'Unable to save the degree program. Check the database and try again.';
            echo json_encode(['success' => false, 'message' => $message]);
            exit;
        } catch (RuntimeException $exception) {
            echo json_encode(['success' => false, 'message' => $exception->getMessage()]);
            exit;
        }
    }
}

$campuses = $pdo->query("SELECT id, campus_name FROM campuses WHERE status = 'active' ORDER BY campus_name")->fetchAll(PDO::FETCH_ASSOC);
$programs = $pdo->query("
    SELECT dp.id, dp.program_name, dp.status, c.campus_name, dp.campus_id
    FROM degree_programs dp
    INNER JOIN campuses c ON c.id = dp.campus_id
    ORDER BY c.campus_name, dp.program_name
")->fetchAll(PDO::FETCH_ASSOC);

/* Applicants using each degree program (users.program holds the name, per campus) */
$usage = [];
try {
    foreach ($pdo->query("SELECT campus_id, LOWER(TRIM(program)) AS p, COUNT(*) AS n FROM users
                          WHERE program IS NOT NULL AND TRIM(program) <> '' GROUP BY campus_id, p") as $u) {
        $usage[(int)$u['campus_id'] . '|' . $u['p']] = (int)$u['n'];
    }
} catch (Throwable $e) { /* users.program / campus_id missing on an older database */ }
$counts = ['all' => count($programs), 'active' => 0, 'inactive' => 0];
foreach ($programs as &$pr) {
    $st = strtolower((string)$pr['status']) === 'active' ? 'active' : 'inactive';
    $counts[$st]++;
    $pr['applicants'] = $usage[(int)$pr['campus_id'] . '|' . mb_strtolower(trim((string)$pr['program_name']))] ?? 0;
}
unset($pr);
$campusesUsed = count(array_unique(array_column($programs, 'campus_id')));

if (!function_exists('h')) {
    function h($str): string {
        return htmlspecialchars((string) $str, ENT_QUOTES, 'UTF-8');
    }
}
?>

<link rel="stylesheet" href="../asset/css/users.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<style>
/* Degree Programs: Applications design (shared rules in dashboard.php), page details here */
.dp-page .actions-cell { width: 1%; white-space: nowrap; }
.dp-page .actions { display: flex; flex-wrap: nowrap; align-items: center; gap: 6px; }
.dp-page .action-btn { width: 34px; height: 34px; padding: 0; flex-shrink: 0; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; border: 1px solid #e2e8f0; background: #fff; color: #64748b; font-size: .85rem; line-height: 1; cursor: pointer; transition: background .15s, color .15s, border-color .15s; }
.dp-page .action-btn i { pointer-events: none; }
.dp-page .action-btn:focus-visible { outline: 3px solid rgba(29, 63, 147, .25); outline-offset: 2px; }
.dp-page .edit-btn:hover       { background: #eef3fc; color: #1d3f93; border-color: #c7d6f3; }
.dp-page .deactivate-btn:hover { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
.dp-page .activate-btn:hover   { background: #dcfce7; color: #15803d; border-color: #bbf7d0; }
.dp-page .dp-campus { display: inline-flex; align-items: center; gap: 8px; color: #334155; }
.dp-page .dp-campus i { width: 30px; height: 30px; border-radius: 8px; display: grid; place-items: center; background: #eef3fb; color: #1d3f93; font-size: .8rem; flex: none; }
.dp-page .dp-name { font-weight: 600; color: #0c1f4a; display: block; }
.dp-page .dp-use { font-size: .76rem; color: #64748b; }
.dp-page .dp-use.has { color: #1d3f93; font-weight: 600; }
.dp-page .status-badge { text-transform: none; }
.dp-page .status-badge.status-active { background: #dcfce7; color: #15803d; }
.dp-page .status-badge.status-inactive { background: #f1f5f9; color: #64748b; }
#createModal .modal-header h3, #dpConfirm .modal-header h3 { color: #0c1f4a; }
#createModal .form-section-title { color: #17306b; border-bottom: 2px solid #f0b429; padding-bottom: 6px; }
#createModal .dp-modal { max-width: 540px; }
#createModal .dp-modal-icon { width: 44px; height: 44px; flex: none; border-radius: 12px; display: grid; place-items: center; background: #eef3fb; color: #1d3f93; font-size: 1.05rem; }
#createModal .dp-field { margin: 0 0 18px; }
#createModal .dp-field:last-of-type { margin-bottom: 4px; }
#createModal .dp-field label { display: block; margin-bottom: 6px; font-size: .82rem; font-weight: 600; color: #17306b; }
#createModal .dp-field .form-instructions { margin: 6px 0 0; font-size: .76rem; color: #64748b; }
#createModal .dp-field-foot { display: flex; justify-content: space-between; gap: 12px; align-items: flex-start; }
#createModal .dp-count { margin-top: 6px; font-size: .74rem; color: #94a3b8; white-space: nowrap; font-variant-numeric: tabular-nums; }
#createModal .form-instructions.is-warn { color: #b45309; font-weight: 600; }
#createModal input.is-warn { border-color: #f0b429; }
#createModal .dp-rename-note { display: flex; gap: 8px; margin-top: 14px; padding: 10px 12px; border-radius: 10px; background: #eef3fc; color: #1d3f93; font-size: .8rem; line-height: 1.45; }
#createModal .dp-rename-note[hidden] { display: none; }
#createModal .dp-rename-note i { margin-top: 2px; }
#createModal .dp-form-error { display: none; margin: 0 0 14px; padding: 10px 12px; border-radius: 10px; background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; font-size: .85rem; }
#createModal .dp-form-error.show { display: block; }
#dpConfirm .btn-submit.is-success { background: #15803d; }
#dpConfirm .btn-submit.is-danger { background: #b91c1c; }
#dpConfirm .btn-submit.is-success:hover { background: #166534; }
#dpConfirm .btn-submit.is-danger:hover { background: #991b1b; }
.toast { position: fixed; bottom: 28px; right: 28px; z-index: 2000; display: flex; align-items: center; gap: 10px; min-width: 260px; max-width: 380px; padding: 14px 20px; border-radius: 12px; border-left: 4px solid #f0b429; font-size: .875rem; font-weight: 500; color: #fff; box-shadow: 0 10px 15px -3px rgba(12,31,74,.12); transform: translateY(12px); opacity: 0; pointer-events: none; transition: opacity .25s ease, transform .25s ease; }
.toast--show { opacity: 1; transform: translateY(0); }
.toast--success { background: #0c1f4a; }
.toast--error { background: #b91c1c; border-left-color: #fecaca; }
</style>

<div class="content dp-page apps-page">

    <?php if ($error !== ''): ?>
        <div class="error-box" style="margin-bottom:20px;">
            <i class="fa-solid fa-circle-exclamation"></i> <?= h($error) ?>
        </div>
    <?php endif; ?>

    <header class="pp-head">
        <h2 class="pp-head-title">Degree Program Lists</h2>
        <p class="pp-head-sub">Maintain the campus-specific degree programs used for eligibility and applicant accounts. Applicants choose from the active programs of their campus.</p>
    </header>

    <div class="review-hint" role="note">
        <span class="rh-step"><i class="fa-solid fa-graduation-cap" aria-hidden="true"></i> <b><?= $counts['all'] ?></b> Degree programs</span><i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> <b><?= $counts['active'] ?></b> Active</span><i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-ban" aria-hidden="true"></i> <b><?= $counts['inactive'] ?></b> Inactive</span><i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-building-columns" aria-hidden="true"></i> <b><?= $campusesUsed ?></b> Campuses</span>
    </div>

    <div class="apps-toolbar">
        <div class="search-wrap">
            <i class="fa fa-search"></i>
            <input type="text" id="searchInput" placeholder="Search by degree program / campus">
        </div>
        <div class="apps-toolbar-right">
            <div class="apps-tabs" id="statusTabs" role="tablist" aria-label="Status">
                <?php foreach (['' => ['All', $counts['all']], 'active' => ['Active', $counts['active']], 'inactive' => ['Inactive', $counts['inactive']]] as $k => [$l, $n]): ?>
                    <button type="button" role="tab" data-status="<?= $k ?>" class="<?= $k === '' ? 'active' : '' ?>" aria-selected="<?= $k === '' ? 'true' : 'false' ?>"><?= $l ?><?php if ($n): ?><span class="tab-count"><?= $n ?></span><?php endif; ?></button>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <div class="apps-filter">
        <select id="campusFilter" aria-label="Campus">
            <option value="">All Campuses</option>
            <?php foreach ($campuses as $campus): ?>
                <option value="<?= h(strtolower($campus['campus_name'])) ?>"><?= h($campus['campus_name']) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="button" class="apps-btn is-light" id="resetFilters"><i class="fa fa-rotate-left"></i> Reset</button>
        <button class="apps-btn" id="openModalBtn" type="button"><i class="fa fa-plus"></i> Add Degree Program</button>
    </div>

    <div class="table-card">
        <table>
            <thead>
                <tr>
                    <th>Campus</th>
                    <th>Degree Program</th>
                    <th>Status</th>
                    <th class="actions-cell">Actions</th>
                </tr>
            </thead>
            <tbody id="tableBody">
            <?php if (!empty($programs)): ?>
                <?php foreach ($programs as $program):
                    $status = strtolower((string)($program['status'] ?? '')) === 'active' ? 'active' : 'inactive';
                    $campusName = (string)$program['campus_name'];
                    $programName = (string)$program['program_name'];
                    $n = (int)$program['applicants'];
                    $isActive = $status === 'active';
                ?>
                    <tr data-name="<?= h(mb_strtolower($programName)) ?>" data-campus="<?= h(mb_strtolower($campusName)) ?>" data-status="<?= $status ?>">
                        <td><span class="dp-campus"><i class="fa-solid fa-building-columns" aria-hidden="true"></i> <?= h($campusName) ?></span></td>
                        <td>
                            <span class="dp-name"><?= h($programName) ?></span>
                            <span class="dp-use<?= $n ? ' has' : '' ?>"><?= $n ? $n . ' applicant' . ($n === 1 ? '' : 's') : 'No applicants yet' ?></span>
                        </td>
                        <td><span class="status-badge status-<?= $status ?>"><?= $isActive ? 'Active' : 'Inactive' ?></span></td>
                        <td class="actions-cell">
                            <div class="actions">
                                <button type="button" class="action-btn edit-btn edit-degree-btn" title="Edit" aria-label="Edit <?= h($programName) ?>"
                                        data-id="<?= (int)$program['id'] ?>" data-campus-id="<?= (int)$program['campus_id'] ?>" data-program-name="<?= h($programName) ?>">
                                    <i class="fa fa-pen"></i>
                                </button>
                                <button type="button" class="action-btn <?= $isActive ? 'deactivate-btn' : 'activate-btn' ?> toggle-degree-btn"
                                        title="<?= $isActive ? 'Deactivate' : 'Reactivate' ?>" aria-label="<?= ($isActive ? 'Deactivate ' : 'Reactivate ') . h($programName) ?>"
                                        data-id="<?= (int)$program['id'] ?>" data-active="<?= $isActive ? '1' : '0' ?>"
                                        data-label="<?= h($programName . ' (' . $campusName . ')') ?>" data-applicants="<?= $n ?>">
                                    <i class="fa <?= $isActive ? 'fa-ban' : 'fa-rotate-left' ?>"></i>
                                </button>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td colspan="4">
                        <div class="empty-state">
                            <div class="empty-state-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c3 3 9 3 12 0v-5"/></svg>
                            </div>
                            <h3>No degree programs yet</h3>
                            <p>Click "Add Degree Program" to create the first one.</p>
                        </div>
                    </td>
                </tr>
            <?php endif; ?>
                <tr id="noMatchRow" style="display:none;">
                    <td colspan="4">
                        <div class="empty-state"><h3>No degree programs found</h3><p>Try adjusting your search or filters.</p></div>
                    </td>
                </tr>
            </tbody>
        </table>

        <div class="pagination">
            <span id="pageInfo">Showing <?= min(10, count($programs)) ?> of <?= count($programs) ?> degree program<?= count($programs) === 1 ? '' : 's' ?></span>
            <div class="pages" id="pageButtons"></div>
        </div>
    </div>
</div>

<!-- ADD / EDIT MODAL -->
<div id="createModal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="createModalTitle">
    <div class="modal-box dp-modal">
        <div class="modal-header">
            <div class="modal-header-left">
                <span class="dp-modal-icon" aria-hidden="true"><i class="fa-solid fa-graduation-cap" id="createModalIcon"></i></span>
                <div>
                    <h3 id="createModalTitle">Add Degree Program</h3>
                    <p id="createModalSub">Applicants of the campus can choose it when they sign up and on My Profile.</p>
                </div>
            </div>
            <button type="button" class="modal-close" data-close aria-label="Close"><i class="fa fa-xmark"></i></button>
        </div>
        <form method="post" id="createProgramForm" novalidate>
            <div class="modal-body">
                <div class="dp-form-error" id="formError" role="alert"></div>
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="id" value="">

                <div class="form-group dp-field">
                    <label for="dpCampus">Campus <span class="required">*</span></label>
                    <select name="campus_id" id="dpCampus" required>
                        <option value="">Select campus</option>
                        <?php foreach ($campuses as $campus): ?>
                            <option value="<?= (int)$campus['id'] ?>"><?= h($campus['campus_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="form-instructions" id="dpCampusHint">Only active campuses are listed.</p>
                </div>

                <div class="form-group dp-field">
                    <label for="dpName">Degree Program <span class="required">*</span></label>
                    <input type="text" name="program_name" id="dpName" maxlength="255" required autocomplete="off" placeholder="e.g. Bachelor of Science in Information Technology">
                    <div class="dp-field-foot">
                        <p class="form-instructions" id="dpNameHint">Write the full name as applicants should see it. Must be unique per campus.</p>
                        <span class="dp-count" id="dpCount">0 / 255</span>
                    </div>
                </div>

                <div class="dp-rename-note" id="dpRenameNote" hidden><i class="fa-solid fa-circle-info" aria-hidden="true"></i> <span></span></div>
            </div>
            <div class="form-actions">
                <button type="button" class="btn-cancel" data-close>Cancel</button>
                <button type="submit" class="btn-submit" id="createSubmit"><i class="fa-solid fa-plus"></i> Add Degree Program</button>
            </div>
        </form>
    </div>
</div>

<!-- CONFIRM MODAL (same as Applications) -->
<div id="dpConfirm" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="dpc-title">
    <div class="modal-box" style="max-width:440px;">
        <div class="modal-header">
            <div><h3 id="dpc-title">Confirm Action</h3></div>
            <button type="button" class="modal-close" data-close aria-label="Close"><i class="fa fa-times"></i></button>
        </div>
        <div class="modal-body">
            <div id="dpc-icon" style="text-align:center; margin-bottom:14px;"></div>
            <p id="dpc-message" style="text-align:center; color:#475569; margin:0;"></p>
        </div>
        <div class="form-actions">
            <button type="button" class="btn-cancel" data-close>Cancel</button>
            <button type="button" id="dpc-btn" class="btn-submit">Confirm</button>
        </div>
    </div>
</div>

<script>
(function () {
    var CSRF = <?= json_encode($csrf) ?>;
    /* campus id -> [[degree program id, lower-case name, applicants], ...] for the live checks in the form */
    var EXISTING = <?= json_encode(array_reduce($programs, static function ($acc, $pr) {
        $acc[(int)$pr['campus_id']][] = [(int)$pr['id'], mb_strtolower(trim((string)$pr['program_name'])), (int)$pr['applicants']];
        return $acc;
    }, []), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?: '{}' ?>;
    var searchInput  = document.getElementById('searchInput');
    var campusFilter = document.getElementById('campusFilter');
    var tabs         = Array.prototype.slice.call(document.querySelectorAll('#statusTabs button'));
    var status       = '';

    /* ---------- Toast (a message saved before a reload shows after it) ---------- */
    function showToast(type, message) {
        var old = document.querySelector('.toast'); if (old) old.remove();
        var t = document.createElement('div');
        t.className = 'toast toast--' + type;
        t.innerHTML = '<i class="fa fa-' + (type === 'success' ? 'check-circle' : 'exclamation-circle') + '"></i><span></span>';
        t.querySelector('span').textContent = message;
        document.body.appendChild(t);
        requestAnimationFrame(function () { t.classList.add('toast--show'); });
        setTimeout(function () { t.classList.remove('toast--show'); setTimeout(function () { t.remove(); }, 300); }, 3200);
    }
    function reloadWith(message) {
        try { sessionStorage.setItem('degreeProgramsToast', message); } catch (e) {}
        location.reload();
    }
    try {
        var pending = sessionStorage.getItem('degreeProgramsToast');
        if (pending) { sessionStorage.removeItem('degreeProgramsToast'); showToast('success', pending); }
    } catch (e) {}

    /* ---------- Filters + paging (10 per page) ---------- */
    var PAGE_SIZE = 10, currentPage = 1;
    var rows = Array.prototype.slice.call(document.querySelectorAll('#tableBody tr[data-name]'));
    var noMatchRow = document.getElementById('noMatchRow'), pageInfo = document.getElementById('pageInfo'), pageButtons = document.getElementById('pageButtons');
    try { var saved = parseInt(sessionStorage.getItem('degreeProgramsPage') || '1', 10); if (saved > 0) currentPage = saved; } catch (e) {}

    function render() {
        var q = searchInput.value.toLowerCase().trim(), campus = campusFilter.value;
        var matches = rows.filter(function (row) {
            return (!q || row.dataset.name.indexOf(q) !== -1 || row.dataset.campus.indexOf(q) !== -1)
                && (!campus || row.dataset.campus === campus)
                && (!status || row.dataset.status === status);
        });
        var totalPages = Math.max(1, Math.ceil(matches.length / PAGE_SIZE));
        if (currentPage > totalPages) currentPage = totalPages;
        var first = (currentPage - 1) * PAGE_SIZE, visible = matches.slice(first, first + PAGE_SIZE);
        rows.forEach(function (row) { row.style.display = visible.indexOf(row) !== -1 ? '' : 'none'; });
        if (noMatchRow) noMatchRow.style.display = (rows.length > 0 && matches.length === 0) ? '' : 'none';
        pageInfo.textContent = 'Showing ' + visible.length + ' of ' + matches.length + ' degree program' + (matches.length === 1 ? '' : 's');
        pageButtons.innerHTML = '';
        function addButton(html, page, opts) {
            var el;
            if (opts.disabled) { el = document.createElement('button'); el.disabled = true; }
            else {
                el = document.createElement('a'); el.href = '#';
                el.addEventListener('click', function (e) {
                    e.preventDefault(); currentPage = page;
                    try { sessionStorage.setItem('degreeProgramsPage', String(page)); } catch (err) {}
                    render();
                });
            }
            el.innerHTML = html;
            if (opts.arrow) el.classList.add('page-arrow');
            if (opts.active) el.classList.add('active');
            if (opts.label) el.setAttribute('aria-label', opts.label);
            pageButtons.appendChild(el);
        }
        addButton('<i class="fa fa-angle-left"></i>', currentPage - 1, { arrow: true, label: 'Previous page', disabled: currentPage <= 1 });
        for (var i = 1; i <= totalPages; i++) addButton(String(i), i, { active: i === currentPage, label: 'Page ' + i });
        addButton('<i class="fa fa-angle-right"></i>', currentPage + 1, { arrow: true, label: 'Next page', disabled: currentPage >= totalPages });
    }
    function refilter() { currentPage = 1; try { sessionStorage.setItem('degreeProgramsPage', '1'); } catch (e) {} render(); }
    function setTab(key) {
        status = key;
        tabs.forEach(function (t) { var on = t.dataset.status === key; t.classList.toggle('active', on); t.setAttribute('aria-selected', on ? 'true' : 'false'); });
        refilter();
    }
    tabs.forEach(function (t) { t.addEventListener('click', function () { setTab(t.dataset.status); }); });
    searchInput.addEventListener('input', refilter);
    campusFilter.addEventListener('change', refilter);
    document.getElementById('resetFilters').addEventListener('click', function () { searchInput.value = ''; campusFilter.value = ''; setTab(''); });
    render();

    /* ---------- Modals ---------- */
    var createModal = document.getElementById('createModal'), confirmModal = document.getElementById('dpConfirm');
    function openModal(m) { m.classList.add('open'); document.body.style.overflow = 'hidden'; }
    function closeModal(m) { m.classList.remove('open'); if (!document.querySelector('.modal-backdrop.open')) document.body.style.overflow = ''; }
    [createModal, confirmModal].forEach(function (m) {
        m.addEventListener('click', function (e) { if (e.target === m || e.target.closest('[data-close]')) closeModal(m); });
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        if (confirmModal.classList.contains('open')) closeModal(confirmModal); else if (createModal.classList.contains('open')) closeModal(createModal);
    });

    function post(fd) {
        return fetch(window.location.href, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (res) { return res.text().then(function (t) { try { return JSON.parse(t); } catch (e) { throw new Error('Invalid server response'); } }); });
    }

    /* ---------- Add / Edit ---------- */
    var form = document.getElementById('createProgramForm'), formError = document.getElementById('formError'), submit = document.getElementById('createSubmit');
    function showFormError(msg) { formError.textContent = msg; formError.classList.toggle('show', !!msg); }
    var nameInput = document.getElementById('dpName'), nameHint = document.getElementById('dpNameHint'),
        countEl = document.getElementById('dpCount'), renameNote = document.getElementById('dpRenameNote'),
        nameHintText = nameHint.textContent, editing = null;

    /* Live checks: character count, duplicate on the chosen campus, and what a rename changes */
    function checkName() {
        var name = nameInput.value.trim(), lower = name.toLowerCase(), campus = form.elements.campus_id.value;
        countEl.textContent = nameInput.value.length + ' / 255';
        var dup = campus && lower && (EXISTING[campus] || []).some(function (r) { return r[1] === lower && String(r[0]) !== String(editing ? editing.id : ''); });
        nameHint.textContent = dup ? 'This campus already has a degree program with this name.' : nameHintText;
        nameHint.classList.toggle('is-warn', !!dup);
        nameInput.classList.toggle('is-warn', !!dup);
        var note = '';
        if (editing && editing.applicants > 0 && lower && lower !== editing.programName.toLowerCase()) {
            note = String(campus) === String(editing.campusId)
                ? 'The ' + editing.applicants + ' applicant' + (editing.applicants === 1 ? '' : 's') + ' who chose "' + editing.programName + '" will show the new name.'
                : 'Moving it to another campus keeps the ' + editing.applicants + ' applicant' + (editing.applicants === 1 ? '' : 's') + ' on the old name; change them on User Management if needed.';
        }
        renameNote.hidden = !note;
        renameNote.querySelector('span').textContent = note;
    }
    nameInput.addEventListener('input', checkName);
    form.elements.campus_id.addEventListener('change', checkName);

    function openForm(data) {
        form.reset(); showFormError('');
        editing = data;
        form.elements.id.value = data ? data.id : '';
        if (data) { form.elements.campus_id.value = data.campusId; form.elements.program_name.value = data.programName; }
        document.getElementById('createModalTitle').textContent = data ? 'Edit Degree Program' : 'Add Degree Program';
        document.getElementById('createModalIcon').className = 'fa-solid ' + (data ? 'fa-pen' : 'fa-graduation-cap');
        document.getElementById('createModalSub').textContent = data
            ? (data.applicants ? data.applicants + ' applicant' + (data.applicants === 1 ? '' : 's') + ' chose this program.' : 'No applicant has chosen this program yet.')
            : 'Applicants of the campus can choose it when they sign up and on My Profile.';
        submit.innerHTML = data ? '<i class="fa-solid fa-floppy-disk"></i> Save Changes' : '<i class="fa-solid fa-plus"></i> Add Degree Program';
        checkName();
        openModal(createModal);
        setTimeout(function () { form.elements[data ? 'program_name' : 'campus_id'].focus(); }, 60);
    }
    document.getElementById('openModalBtn').addEventListener('click', function () { openForm(null); });
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (!form.elements.campus_id.value) { showFormError('Choose a campus.'); form.elements.campus_id.focus(); return; }
        if (!form.elements.program_name.value.trim()) { showFormError('Enter the degree program name.'); form.elements.program_name.focus(); return; }
        if (nameInput.classList.contains('is-warn')) { showFormError('This campus already has a degree program with this name.'); nameInput.focus(); return; }
        showFormError(''); submit.disabled = true;
        post(new FormData(form))
            .then(function (r) { if (!r.success) throw new Error(r.message || 'Unable to save the degree program.'); reloadWith(r.message); })
            .catch(function (err) { showFormError(err.message); submit.disabled = false; });
    });

    /* ---------- Row buttons: edit, deactivate / reactivate ---------- */
    var pendingId = null;
    document.getElementById('tableBody').addEventListener('click', function (e) {
        var edit = e.target.closest('.edit-degree-btn');
        if (edit) {
            var tr = edit.closest('tr'), tog2 = tr ? tr.querySelector('.toggle-degree-btn') : null;
            openForm({ id: edit.dataset.id, campusId: edit.dataset.campusId, programName: edit.dataset.programName,
                       applicants: tog2 ? parseInt(tog2.dataset.applicants || '0', 10) : 0 });
            return;
        }
        var tog = e.target.closest('.toggle-degree-btn');
        if (!tog) return;
        var active = tog.dataset.active === '1', n = parseInt(tog.dataset.applicants || '0', 10);
        pendingId = tog.dataset.id;
        document.getElementById('dpc-title').textContent = active ? 'Deactivate Degree Program' : 'Reactivate Degree Program';
        document.getElementById('dpc-message').textContent = active
            ? 'Deactivate ' + tog.dataset.label + '? New applicants will no longer see it.' + (n ? ' The ' + n + ' applicant' + (n === 1 ? '' : 's') + ' who already chose it keep it.' : '')
            : 'Reactivate ' + tog.dataset.label + '? Applicants of that campus can choose it again.';
        document.getElementById('dpc-icon').innerHTML = active
            ? '<i class="fa fa-ban" style="color:#b91c1c;font-size:2.2rem;"></i>'
            : '<i class="fa fa-check-circle" style="color:#15803d;font-size:2.2rem;"></i>';
        var btn = document.getElementById('dpc-btn');
        btn.textContent = active ? 'Yes, Deactivate' : 'Yes, Reactivate';
        btn.className = 'btn-submit ' + (active ? 'is-danger' : 'is-success');
        btn.disabled = false;
        openModal(confirmModal);
    });
    document.getElementById('dpc-btn').addEventListener('click', function () {
        if (!pendingId) return;
        var btn = this; btn.disabled = true; btn.textContent = 'Processing...';
        var fd = new FormData(); fd.append('csrf_token', CSRF); fd.append('action', 'toggle'); fd.append('id', pendingId);
        post(fd)
            .then(function (r) { if (!r.success) throw new Error(r.message || 'Unable to update the status.'); reloadWith(r.message); })
            .catch(function (err) { closeModal(confirmModal); showToast('error', err.message); });
    });
})();
</script>
