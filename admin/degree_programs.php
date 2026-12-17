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
                    $existingCheck = $pdo->prepare('SELECT id FROM degree_programs WHERE id = ?');
                    $existingCheck->execute([$id]);
                    if (!$existingCheck->fetchColumn()) {
                        throw new RuntimeException('Degree program not found.');
                    }
                    $stmt = $pdo->prepare('UPDATE degree_programs SET campus_id = ?, program_name = ? WHERE id = ?');
                    $stmt->execute([$campusId, $programName, $id]);
                    echo json_encode(['success' => true, 'message' => 'Degree program updated.']);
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

if (!function_exists('h')) {
    function h($str): string {
        return htmlspecialchars((string) $str, ENT_QUOTES, 'UTF-8');
    }
}
?>

<link rel="stylesheet" href="../asset/css/users.css">
<link href="https://fonts.googleapis.com/css2?family=Oswald:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<style>
/* Page-scoped so the shared users.css is left as it is. */

/* .container (dashboard.css) already pads the page; this page adds none of its own. */
.content.dp-page { margin: 0 !important; padding: 0 !important; min-height: 0 !important; }

/* Header: title, short gold bar, description underneath (same as Partners) */
.pp-head { display: flex; flex-direction: column; align-items: flex-start; gap: 12px; margin: 0 0 22px; }
.pp-head-title {
    font-family: var(--font, 'Oswald', sans-serif);
    font-size: 26px; font-weight: 600; line-height: 1.15;
    color: var(--ink, #0c1f4a); margin: 0;
}
.pp-head-title::after {
    content: ''; display: block; width: 44px; height: 4px; border-radius: 4px; margin-top: 10px;
    background: linear-gradient(90deg, var(--gold, #f0b429), var(--gold-deep, #b98512));
}
.pp-head-sub { margin: 0; max-width: 720px; font-size: 13.5px; line-height: 1.5; color: var(--text-soft, #64748b); }

/* Actions: one row of same-size bordered buttons, coloured on hover */
.dp-page .actions-cell { width: 1%; white-space: nowrap; }
.dp-page .actions { display: flex; flex-wrap: nowrap; align-items: center; gap: 6px; }
.dp-page .actions form { display: contents; }
.dp-page .action-btn {
    width: 34px; height: 34px; padding: 0; flex-shrink: 0;
    display: inline-flex; align-items: center; justify-content: center;
    border-radius: 8px; border: 1px solid #e2e8f0; background: #fff;
    color: #64748b; font-size: .85rem; line-height: 1; cursor: pointer;
    transition: background .15s, color .15s, border-color .15s;
}
.dp-page .action-btn i { pointer-events: none; }
.dp-page .action-btn:focus-visible { outline: 3px solid rgba(29, 63, 147, .25); outline-offset: 2px; }
.dp-page .action-btn:disabled { opacity: .5; cursor: wait; }
.dp-page .edit-btn:hover       { background: #fdf6e3; color: #b98512; border-color: #f6dd9f; }
.dp-page .deactivate-btn:hover { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
.dp-page .activate-btn:hover   { background: #dcfce7; color: #15803d; border-color: #bbf7d0; }

.dp-page .program-name-text { font-weight: 600; color: #0f172a; }
</style>

<div class="content dp-page">

    <?php if ($error !== ''): ?>
        <div class="error-box" style="margin-bottom:20px;">
            <i class="fa-solid fa-circle-exclamation"></i> <?= h($error) ?>
        </div>
    <?php endif; ?>

    <header class="pp-head">
        <h2 class="pp-head-title">Degree Program Lists</h2>
        <p class="pp-head-sub">Maintain the campus-specific degree programs used for eligibility and applicant accounts.</p>
    </header>

    <div class="toolbar">
        <div class="search-wrap">
            <i class="fa fa-search"></i>
            <input type="text" id="searchInput" placeholder="Search degree programs...">
        </div>
        <select class="filter-select" id="campusFilter">
            <option value="">All Campuses</option>
            <?php foreach ($campuses as $campus): ?>
                <option value="<?= h($campus['campus_name']) ?>"><?= h($campus['campus_name']) ?></option>
            <?php endforeach; ?>
        </select>
        <select class="filter-select" id="statusFilter">
            <option value="">All Statuses</option>
            <option value="active">Active</option>
            <option value="inactive">Inactive</option>
        </select>
        <button class="create-btn" id="openModalBtn">
            <i class="fa fa-plus"></i> Add Degree Program
        </button>
    </div>

    <div class="table-card">
        <table>
            <thead>
                <tr>
                    <th>Campus</th>
                    <th>Degree Program</th>
                    <th>Status</th>
                    <th class="actions-cell">Action</th>
                </tr>
            </thead>
            <tbody id="tableBody">
            <?php if (!empty($programs)): ?>
                <?php foreach ($programs as $program): ?>
                    <?php
                        $status = strtolower((string)($program['status'] ?? ''));
                        $campusName = $program['campus_name'];
                        $programName = $program['program_name'];
                    ?>
                    <tr data-name="<?= h(strtolower($programName)) ?>"
                        data-campus="<?= h(strtolower($campusName)) ?>"
                        data-status="<?= h($status) ?>">
                        <td><?= h($campusName) ?></td>
                        <td>
                            <span class="program-name-text"><?= h($programName) ?></span>
                        </td>
                        <td>
                            <span class="status-badge status-<?= h($status) ?>">
                                <?= h(ucfirst($status)) ?>
                            </span>
                        </td>
                        <td class="actions-cell">
                            <?php $isActive = $status === 'active'; ?>
                            <div class="actions">
                                <button type="button" class="action-btn edit-btn edit-degree-btn"
                                        title="Edit" aria-label="Edit <?= h($programName) ?>"
                                        data-id="<?= (int)$program['id'] ?>"
                                        data-campus-id="<?= (int)$program['campus_id'] ?>"
                                        data-program-name="<?= h($programName) ?>">
                                    <i class="fa fa-pen"></i>
                                </button>
                                <form method="post" data-ajax
                                      data-confirm="<?= $isActive
                                          ? h('Deactivate ' . $programName . ' (' . $campusName . ')? It will no longer be offered to applicants.')
                                          : h('Reactivate ' . $programName . ' (' . $campusName . ')?') ?>">
                                    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                                    <input type="hidden" name="action" value="toggle">
                                    <input type="hidden" name="id" value="<?= (int)$program['id'] ?>">
                                    <button type="submit"
                                            class="action-btn <?= $isActive ? 'deactivate-btn' : 'activate-btn' ?>"
                                            title="<?= $isActive ? 'Deactivate' : 'Reactivate' ?>"
                                            aria-label="<?= ($isActive ? 'Deactivate ' : 'Reactivate ') . h($programName) ?>">
                                        <i class="fa <?= $isActive ? 'fa-ban' : 'fa-rotate-left' ?>"></i>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td colspan="4">
                        <div class="empty-state">
                            <div class="empty-state-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M22 10v6M2 10l10-5 10 5-10 5z"/>
                                    <path d="M6 12v5c3 3 9 3 12 0v-5"/>
                                </svg>
                            </div>
                            <h3>No degree programs yet</h3>
                            <p>Click "Add Degree Program" to create your first one.</p>
                        </div>
                    </td>
                </tr>
            <?php endif; ?>
                <tr id="noMatchRow" style="display:none;">
                    <td colspan="4" style="text-align:center; padding:32px; color:#64748b;">
                        No degree programs match your search or filters.
                    </td>
                </tr>
            </tbody>
        </table>

        <!-- Same paging bar as User Management -->
        <div class="pagination">
            <span id="pageInfo">Showing <?= min(10, count($programs)) ?> of <?= count($programs) ?> degree program<?= count($programs) === 1 ? '' : 's' ?></span>
            <div class="pages" id="pageButtons"></div>
        </div>
    </div>
</div>

<!-- ADD DEGREE PROGRAM MODAL -->
<div id="createModal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="createModalTitle">
    <div class="modal-box">
        <div class="modal-header">
            <div>
                <h3 id="createModalTitle">Add Degree Program</h3>
                <p>Assign a degree program to an active campus. It will be available to applicants for that campus.</p>
            </div>
            <button class="modal-close" id="closeCreateModalBtn" aria-label="Close modal">
                <i class="fa fa-xmark"></i>
            </button>
        </div>

        <div class="modal-body">
            <form method="post" data-ajax id="createProgramForm">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="id" value="">

                <div class="form-section-title">Degree Program Details</div>
                <div class="form-grid">
                    <div class="form-group col-6">
                        <label>Campus <span class="required">*</span></label>
                        <select name="campus_id" required>
                            <option value="">Select campus</option>
                            <?php foreach ($campuses as $campus): ?>
                                <option value="<?= (int)$campus['id'] ?>"><?= h($campus['campus_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group col-6">
                        <label>Degree Program <span class="required">*</span></label>
                        <input type="text" name="program_name" maxlength="255" required placeholder="e.g. BS Information Technology">
                        <p class="form-instructions">Up to 255 characters. Must be unique per campus.</p>
                    </div>
                </div>

                <div class="form-actions">
                    <button type="button" class="btn-cancel" id="cancelCreateModalBtn">Cancel</button>
                    <button type="submit" class="btn-submit">
                        <i class="fa-solid fa-plus"></i> Add Degree Program
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
(function () {
    var searchInput  = document.getElementById('searchInput');
    var campusFilter = document.getElementById('campusFilter');
    var statusFilter = document.getElementById('statusFilter');

    /* ---------- Filters + paging (10 per page, same bar as User Management) ---------- */
    var PAGE_SIZE   = 10;
    var currentPage = 1;
    var rows        = Array.prototype.slice.call(document.querySelectorAll('#tableBody tr[data-name]'));
    var noMatchRow  = document.getElementById('noMatchRow');
    var pageInfo    = document.getElementById('pageInfo');
    var pageButtons = document.getElementById('pageButtons');

    /* Remember the page across the reload that follows a save / status change */
    try {
        var saved = parseInt(sessionStorage.getItem('degreeProgramsPage') || '1', 10);
        if (saved > 0) currentPage = saved;
    } catch (e) {}

    function render() {
        var search = searchInput.value.toLowerCase().trim();
        var campus = campusFilter.value.toLowerCase();
        var status = statusFilter.value.toLowerCase();

        var matches = rows.filter(function (row) {
            return (!search || (row.dataset.name || '').includes(search) || (row.dataset.campus || '').includes(search)) &&
                   (!campus || row.dataset.campus === campus) &&
                   (!status || row.dataset.status === status);
        });

        var totalPages = Math.max(1, Math.ceil(matches.length / PAGE_SIZE));
        if (currentPage > totalPages) currentPage = totalPages;
        var first   = (currentPage - 1) * PAGE_SIZE;
        var visible = matches.slice(first, first + PAGE_SIZE);

        rows.forEach(function (row) { row.style.display = visible.indexOf(row) !== -1 ? '' : 'none'; });
        if (noMatchRow) noMatchRow.style.display = (rows.length > 0 && matches.length === 0) ? '' : 'none';

        pageInfo.textContent = 'Showing ' + visible.length + ' of ' + matches.length +
            ' degree program' + (matches.length === 1 ? '' : 's');

        pageButtons.innerHTML = '';
        function addButton(html, page, opts) {
            var el;
            if (opts.disabled) {
                el = document.createElement('button');
                el.disabled = true;
            } else {
                el = document.createElement('a');
                el.href = '#';
                el.addEventListener('click', function (e) {
                    e.preventDefault();
                    currentPage = page;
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

    function refilter() {
        currentPage = 1;
        try { sessionStorage.setItem('degreeProgramsPage', '1'); } catch (e) {}
        render();
    }

    if (searchInput)  searchInput.addEventListener('input',  refilter);
    if (campusFilter) campusFilter.addEventListener('change', refilter);
    if (statusFilter) statusFilter.addEventListener('change', refilter);
    render();

    function openModal(modal)  { modal.classList.add('open');    document.body.style.overflow = 'hidden'; }
    function closeModal(modal) { modal.classList.remove('open'); document.body.style.overflow = ''; }

    function bindModal(modalId, openBtnId, closeBtnId, cancelBtnId) {
        var modal     = document.getElementById(modalId);
        var openBtn   = openBtnId   ? document.getElementById(openBtnId)   : null;
        var closeBtn  = closeBtnId  ? document.getElementById(closeBtnId)  : null;
        var cancelBtn = cancelBtnId ? document.getElementById(cancelBtnId) : null;

        if (openBtn)   openBtn.addEventListener('click',  function() { openModal(modal); });
        if (closeBtn)  closeBtn.addEventListener('click', function() { closeModal(modal); });
        if (cancelBtn) cancelBtn.addEventListener('click',function() { closeModal(modal); });

        modal.addEventListener('click', function(e) {
            if (e.target === modal) closeModal(modal);
        });
    }

    bindModal('createModal', 'openModalBtn', 'closeCreateModalBtn', 'cancelCreateModalBtn');

    document.getElementById('openModalBtn').addEventListener('click', function () {
        var form = document.getElementById('createProgramForm');
        form.reset();
        form.elements.id.value = '';
        document.getElementById('createModalTitle').textContent = 'Add Degree Program';
        form.querySelector('button[type="submit"]').innerHTML = '<i class="fa-solid fa-plus"></i> Add Degree Program';
    });

    document.getElementById('tableBody').addEventListener('click', function (event) {
        var button = event.target.closest('.edit-degree-btn');
        if (!button) return;

        var form = document.getElementById('createProgramForm');
        form.reset();
        form.elements.id.value = button.dataset.id;
        form.elements.campus_id.value = button.dataset.campusId;
        form.elements.program_name.value = button.dataset.programName;
        document.getElementById('createModalTitle').textContent = 'Edit Degree Program';
        form.querySelector('button[type="submit"]').innerHTML = '<i class="fa-solid fa-floppy-disk"></i> Save Changes';
        openModal(document.getElementById('createModal'));
    });

    document.addEventListener('keydown', function(e) {
        if (e.key !== 'Escape') return;
        var m = document.getElementById('createModal');
        if (m && m.classList.contains('open')) closeModal(m);
    });

    document.querySelectorAll('form[data-ajax]').forEach(function (form) {
        form.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (form.dataset.confirm && !confirm(form.dataset.confirm)) return;
            var button = form.querySelector('button[type="submit"], button:not([type])');
            if (button) button.disabled = true;
            try {
                var response = await fetch(window.location.href, { method: 'POST', body: new FormData(form) });
                var result   = await response.json();
                if (!response.ok || !result.success) {
                    alert(result.message || 'Unable to save the degree program.');
                    return;
                }
                location.reload();
            } catch (error) {
                alert('Unable to reach the server. Please try again.');
            } finally {
                if (button) button.disabled = false;
            }
        });
    });
})();
</script>