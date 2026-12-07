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
if (!canManagePrograms()) {
    http_response_code(403);
    exit('Access denied.');
}

$pdo = db();

$limit  = 10;
$page   = isset($_GET['p']) ? max(1, (int)$_GET['p']) : 1;
$offset = ($page - 1) * $limit;

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

/* CSRF TOKEN */
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

function checkCsrf(): void {
    $sent = $_POST['csrf_token'] ?? '';
    if (!isset($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $sent)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Invalid CSRF token']);
        exit();
    }
}

/* ===================================================
   AJAX ENDPOINTS
   =================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    checkCsrf();

    $action = $_POST['action'];

    if ($action === 'add' || $action === 'edit') {
        $name = trim((string)($_POST['requirement_name'] ?? ''));
        $desc = trim((string)($_POST['description'] ?? ''));

        if ($name === '') {
            echo json_encode(['ok' => false, 'error' => 'Requirement name is required.']);
            exit();
        }

        if ($action === 'add') {
            $stmt = $pdo->prepare("INSERT INTO requirements (requirement_name, description, created_at) VALUES (?, ?, NOW())");
            $stmt->execute([$name, $desc]);
        } else {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) {
                echo json_encode(['ok' => false, 'error' => 'Invalid requirement.']);
                exit();
            }
            $stmt = $pdo->prepare("UPDATE requirements SET requirement_name = ?, description = ? WHERE id = ?");
            $stmt->execute([$name, $desc, $id]);
        }

        echo json_encode(['ok' => true]);
        exit();
    }

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) {
            echo json_encode(['ok' => false, 'error' => 'Invalid requirement.']);
            exit();
        }

        try {
            $stmt = $pdo->prepare("DELETE FROM requirements WHERE id = ?");
            $stmt->execute([$id]);
            echo json_encode(['ok' => true]);
        } catch (PDOException $e) {
            // Catch foreign key constraint (Requirement is in use by a program)
            if ($e->getCode() == '23000') {
                echo json_encode(['ok' => false, 'error' => 'Cannot delete: this requirement is currently assigned to one or more programs.']);
            } else {
                error_log('Requirement delete failed: ' . $e->getMessage());
                echo json_encode(['ok' => false, 'error' => 'Database error occurred.']);
            }
        }
        exit();
    }

    echo json_encode(['ok' => false, 'error' => 'Unknown action.']);
    exit();
}

/* FETCH */
$totalCount = (int)$pdo->query("SELECT COUNT(*) FROM requirements")->fetchColumn();
$totalPages = max(1, ceil($totalCount / $limit));

$stmt = $pdo->prepare("SELECT * FROM requirements ORDER BY id DESC LIMIT :limit OFFSET :offset");
$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();

$requirements = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Oswald:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link rel="stylesheet" href="../asset/css/requirements.css">
<style>
/* ============================================================
   Shared admin look (same as Partners): navy / blue / gold.
   Scoped to .pp-page so the page's own stylesheet is untouched.
   ============================================================ */
.pp-page, .pp-modal {
    --brand-900: #0c1f4a; --brand-800: #17306b; --blue-700: #1d3f93;
    --gold: #f0b429; --gold-deep: #b98512;
    --gradient-primary: linear-gradient(135deg, #2f62c9, #1d3f93);
    --gradient-primary-hover: linear-gradient(135deg, #2755b5, #17306b);
    --tint: #eef3fc; --focus-ring: rgba(29, 63, 147, .22);
    --bg: #f7f9fc; --line: #e2e8f0; --muted: #64748b; --soft: #475569; --ink: #0f172a;
    --shadow-sm: 0 1px 2px rgba(12,31,74,.06);
    --shadow-md: 0 4px 6px -1px rgba(12,31,74,.10), 0 2px 4px -1px rgba(12,31,74,.06);
}
/* .container (dashboard.css) already pads the page and offsets the top bar */
.pp-page { margin: 0 !important; padding: 0 !important; min-height: 0 !important; background: transparent !important; border: 0 !important; box-shadow: none !important; max-width: none !important; color: var(--ink); }

/* Header */
.pp-page .pp-head { display: flex; flex-direction: column; align-items: flex-start; gap: 12px; margin: 0 0 22px; }
.pp-page .pp-head-title { font-family: var(--font, 'Oswald', sans-serif); font-size: 26px; font-weight: 600; line-height: 1.15; color: var(--brand-900); margin: 0; }
.pp-page .pp-head-title::after { content: ''; display: block; width: 44px; height: 4px; border-radius: 4px; margin-top: 10px; background: linear-gradient(90deg, var(--gold), var(--gold-deep)); }
.pp-page .pp-head-sub { margin: 0; max-width: 720px; font-size: 13.5px; line-height: 1.5; color: var(--muted); }

/* Toolbar */
.pp-page .toolbar { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 20px; }
.pp-page .search-wrap { flex: 1; min-width: 240px; display: flex; align-items: center; gap: 10px; height: 44px; padding: 0 18px; background: #fff; border: 1px solid var(--line); border-radius: 999px; box-shadow: var(--shadow-sm); transition: border-color .2s, box-shadow .2s; }
.pp-page .search-wrap:focus-within { border-color: var(--blue-700); box-shadow: 0 0 0 3px var(--focus-ring); }
.pp-page .search-wrap i { color: var(--muted); font-size: .9rem; }
.pp-page .search-wrap input { flex: 1; border: none; outline: none; background: transparent; font: inherit; font-size: .9rem; color: var(--ink); }
.pp-page .pp-select {
    height: 44px; min-width: 170px; padding: 0 36px 0 14px; font: inherit; font-size: .875rem; color: var(--ink);
    border: 1px solid var(--line); border-radius: 12px; background-color: #fff; cursor: pointer; box-shadow: var(--shadow-sm);
    appearance: none; -webkit-appearance: none;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%23475569' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E");
    background-repeat: no-repeat; background-position: right 12px center;
}
.pp-page .pp-select:focus { outline: none; border-color: var(--blue-700); box-shadow: 0 0 0 3px var(--focus-ring); }
.pp-page .pp-create { display: inline-flex; align-items: center; gap: 7px; height: 44px; padding: 0 20px; border: none; border-radius: 12px; background: var(--gradient-primary); color: #fff; font: inherit; font-size: .875rem; font-weight: 600; cursor: pointer; white-space: nowrap; box-shadow: 0 6px 14px -6px rgba(29,63,147,.45); transition: background .2s, transform .2s; }
.pp-page .pp-create:hover { background: var(--gradient-primary-hover); transform: translateY(-1px); }

/* Table card */
.pp-page .table-card { background: #fff; border: 1px solid var(--line); border-radius: 16px; overflow: hidden; box-shadow: var(--shadow-md); }
.pp-page .table-card table { width: 100%; border-collapse: collapse; font-size: .875rem; }
.pp-page .table-card thead { background: var(--bg); border-bottom: 2px solid var(--gold); }
.pp-page .table-card thead th { padding: 16px 20px; text-align: left; font-size: .75rem; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; color: var(--brand-800); white-space: nowrap; }
.pp-page .table-card tbody tr { border-bottom: 1px solid var(--line); transition: background .2s; }
.pp-page .table-card tbody tr:last-child { border-bottom: none; }
.pp-page .table-card tbody tr:hover { background: var(--tint); }
.pp-page .table-card tbody td { padding: 16px 20px; color: var(--soft); vertical-align: middle; }

/* Name cell with icon tile */
.pp-page .name-cell { display: flex; align-items: center; gap: 12px; }
.pp-page .name-icon { width: 38px; height: 38px; flex-shrink: 0; border-radius: 8px; display: flex; align-items: center; justify-content: center; background: var(--tint); color: var(--blue-700); font-size: .95rem; }
.pp-page .name-icon.is-online { background: #ecfdf5; color: #047857; }
.pp-page .name-cell strong { display: block; font-size: .875rem; font-weight: 600; color: var(--brand-900); line-height: 1.35; }
.pp-page .name-cell small { display: block; font-size: .75rem; color: var(--muted); margin-top: 2px; }

/* Pills and badges */
.pp-page .pill { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px; font-size: .74rem; font-weight: 600; white-space: nowrap; background: #f1f5f9; color: var(--soft); }
.pp-page .pill.is-blue  { background: var(--tint); color: var(--blue-700); }
.pp-page .pill.is-green { background: #ecfdf5; color: #047857; }
.pp-page .pill.is-gold  { background: #fdf6e3; color: var(--gold-deep); }
.pp-page .status-badge { display: inline-flex; align-items: center; gap: 6px; padding: 4px 12px; border-radius: 999px; font-size: .76rem; font-weight: 600; white-space: nowrap; }
.pp-page .status-badge::before { content: ''; width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
.pp-page .status-badge.is-active   { background: #dcfce7; color: #15803d; }
.pp-page .status-badge.is-inactive { background: #f1f5f9; color: #64748b; }
.pp-page .status-badge.is-required { background: var(--tint); color: var(--blue-700); }
.pp-page .muted { color: #94a3b8; }

/* Actions: 34px bordered buttons, coloured on hover */
.pp-page .actions-cell { width: 1%; white-space: nowrap; }
.pp-page .actions { display: flex; flex-wrap: nowrap; align-items: center; gap: 6px; }
.pp-page .action-btn {
    position: relative; width: 34px; height: 34px; padding: 0; flex-shrink: 0;
    display: inline-flex; align-items: center; justify-content: center;
    border-radius: 8px; border: 1px solid var(--line); background: #fff;
    color: var(--muted); font-size: .85rem; line-height: 1; cursor: pointer; text-decoration: none;
    transition: background .15s, color .15s, border-color .15s;
}
.pp-page .action-btn i { pointer-events: none; }
.pp-page .action-btn:focus-visible, .pp-page .action-btn:focus-within { outline: 3px solid var(--focus-ring); outline-offset: 2px; }
.pp-page .action-btn:disabled { opacity: .5; cursor: wait; }
.pp-page .view-btn:hover     { background: var(--tint); color: var(--blue-700); border-color: #c7d6f3; }
.pp-page .edit-btn:hover     { background: #fdf6e3; color: var(--gold-deep); border-color: #f6dd9f; }
.pp-page .delete-btn:hover   { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
.pp-page .upload-btn         { background: var(--gradient-primary); color: #fff; border-color: transparent; }
.pp-page .upload-btn:hover   { background: var(--gradient-primary-hover); color: #fff; }
.pp-page .upload-btn.is-replace { background: #fff; color: var(--blue-700); border-color: #c7d6f3; }
.pp-page .upload-btn.is-replace:hover { background: var(--tint); }
.pp-page .upload-btn input[type="file"] { position: absolute; width: 1px; height: 1px; opacity: 0; overflow: hidden; clip: rect(0 0 0 0); }
.pp-page .link-btn { display: inline-flex; align-items: center; gap: 6px; height: 34px; padding: 0 12px; border-radius: 8px; background: #fdf6e3; color: var(--gold-deep); border: 1px solid #f6dd9f; font-size: .78rem; font-weight: 600; text-decoration: none; white-space: nowrap; transition: background .15s; }
.pp-page .link-btn:hover { background: #fbe7b0; }

/* Empty state */
.pp-page .empty-state { text-align: center; padding: 56px 24px; }
.pp-page .empty-state-icon { width: 72px; height: 72px; margin: 0 auto 16px; border-radius: 50%; display: flex; align-items: center; justify-content: center; background: var(--tint); color: var(--blue-700); box-shadow: 0 0 0 6px #fdf3d6; }
.pp-page .empty-state-icon svg { width: 34px; height: 34px; }
.pp-page .empty-state h3 { margin: 0 0 6px; font-size: 1.05rem; color: var(--brand-900); }
.pp-page .empty-state p { margin: 0; font-size: .875rem; color: var(--muted); }

/* Pagination */
.pp-page .pagination { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; padding: 16px 20px; background: #fff; border-top: 1px solid var(--line); }
.pp-page .pagination > span { font-size: .85rem; color: var(--muted); }
.pp-page .pages { display: flex; align-items: center; gap: 6px; }
.pp-page .pages a, .pp-page .pages button { min-width: 34px; height: 34px; padding: 0 8px; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; border: 1px solid transparent; background: transparent; color: var(--soft); font: inherit; font-size: .85rem; font-weight: 500; text-decoration: none; cursor: pointer; transition: all .2s; }
.pp-page .pages a:hover:not(.active) { background: var(--tint); border-color: var(--line); color: var(--blue-700); }
.pp-page .pages a.active { background: var(--gradient-primary); color: #fff; border-color: var(--blue-700); }
.pp-page .pages .page-arrow { border-color: var(--line); background: #fff; }
.pp-page .pages button:disabled { opacity: .35; cursor: not-allowed; }

/* Toast */
.toast { position: fixed; bottom: 28px; right: 28px; z-index: 2000; display: flex; align-items: center; gap: 10px; min-width: 260px; max-width: 380px; padding: 14px 20px; border-radius: 12px; border-left: 4px solid #f0b429; font-size: .875rem; font-weight: 500; color: #fff; box-shadow: 0 10px 15px -3px rgba(12,31,74,.12), 0 4px 6px -2px rgba(12,31,74,.06); transform: translateY(12px); opacity: 0; pointer-events: none; transition: opacity .25s ease, transform .25s ease; }
.toast--show { opacity: 1; transform: translateY(0); }
.toast--success { background: #0c1f4a; }
.toast--error   { background: #b91c1c; border-left-color: #fecaca; }

/* Modal touches (brand header + buttons) */
.pp-modal .modal-box { border-radius: 24px; overflow: hidden; }
.pp-modal .modal-header h3 { color: var(--brand-900); }
.pp-modal .modal-icon { background: var(--gradient-primary); color: #fff; box-shadow: 0 0 0 3px #fbe7b0; }
.pp-modal .form-section-title { color: var(--brand-800); border-bottom: 2px solid var(--gold); padding-bottom: 6px; }
.pp-modal .btn-confirm, .pp-modal .btn-submit { background: var(--gradient-primary); border: none; color: #fff; }
.pp-modal .btn-confirm:hover, .pp-modal .btn-submit:hover { background: var(--gradient-primary-hover); }
.pp-modal a { color: var(--blue-700); }

@media (max-width: 900px) {
    .pp-page .table-card { overflow-x: auto; }
    .pp-page .table-card table { min-width: 820px; }
}
@media (max-width: 640px) {
    .pp-page .toolbar { flex-direction: column; align-items: stretch; }
    .pp-page .pp-select, .pp-page .pp-create { width: 100%; justify-content: center; }
    .pp-page .pagination { flex-direction: column; }
}

/* ---------- Requirements specifics ---------- */
.pp-page .desc-cell { max-width: 420px; color: var(--soft); line-height: 1.5; }
.pp-page .desc-cell .clamp { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.pp-page .date-cell { white-space: nowrap; }
.pp-page .empty-row td { text-align: center; }
/* Delete window: red accents */
#deleteModal .modal-icon { background: #fef2f2 !important; color: #b91c1c !important; box-shadow: 0 0 0 3px #fee2e2; }
#deleteModal .btn-danger { background: #b91c1c; border: none; color: #fff; }
#deleteModal .btn-danger:hover { background: #991b1b; }
#deleteModal .delete-text { margin: 0; font-size: .9rem; color: var(--soft); line-height: 1.6; }
#deleteModal .delete-text strong { color: var(--brand-900); }
</style>

<div class="content pp-page">

  <header class="pp-head">
    <h2 class="pp-head-title">Document Requirements</h2>
    <p class="pp-head-sub">The master list of documents applicants can be asked to submit. Assign them to programs on the Program Requirements page.</p>
  </header>

  <div class="toolbar">
    <div class="search-wrap">
      <i class="fa-solid fa-magnifying-glass"></i>
      <input type="text" id="searchInput" placeholder="Search requirements…" aria-label="Search requirements">
    </div>
    <button type="button" class="pp-create" id="btnAddRequirement">
      <i class="fa-solid fa-plus"></i> Add Requirement
    </button>
  </div>

  <div class="table-card">
    <table id="requirementsTable">
      <thead>
        <tr>
          <th>Requirement</th>
          <th>Description</th>
          <th>Date Added</th>
          <th class="actions-cell">Action</th>
        </tr>
      </thead>
      <tbody id="requirementsBody">
        <?php if (!empty($requirements)): ?>
          <?php foreach ($requirements as $r): ?>
            <?php
              $dateAdded = !empty($r['created_at']) ? date('M j, Y', strtotime($r['created_at'])) : 'N/A';
              $rName = (string)$r['requirement_name'];
              $rDesc = trim((string)($r['description'] ?? ''));
            ?>
            <tr data-id="<?= (int)$r['id'] ?>" data-search="<?= h(strtolower($rName . ' ' . $rDesc)) ?>">
              <td>
                <div class="name-cell">
                  <div class="name-icon"><i class="fa-solid fa-file-lines"></i></div>
                  <div><strong><?= h($rName) ?></strong></div>
                </div>
              </td>
              <td class="desc-cell" title="<?= h($rDesc) ?>">
                <?= $rDesc !== '' ? '<span class="clamp">' . h($rDesc) . '</span>' : '<span class="muted">No description</span>' ?>
              </td>
              <td class="date-cell"><?= h($dateAdded) ?></td>
              <td class="actions-cell">
                <div class="actions">
                  <button type="button" class="action-btn edit-btn" title="Edit" aria-label="Edit <?= h($rName) ?>"
                          data-id="<?= (int)$r['id'] ?>"
                          data-name="<?= h($rName) ?>"
                          data-desc="<?= h($rDesc) ?>">
                    <i class="fa-solid fa-pen"></i>
                  </button>
                  <button type="button" class="action-btn delete-btn" title="Delete" aria-label="Delete <?= h($rName) ?>"
                          data-id="<?= (int)$r['id'] ?>" data-name="<?= h($rName) ?>">
                    <i class="fa-solid fa-trash"></i>
                  </button>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php else: ?>
          <tr class="empty-row">
            <td colspan="4">
              <div class="empty-state">
                <div class="empty-state-icon"><i class="fa-solid fa-file-circle-plus" style="font-size:1.6rem;"></i></div>
                <h3>No requirements yet</h3>
                <p>Click "Add Requirement" to create the first one.</p>
              </div>
            </td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>

    <div class="pagination">
        <span>Showing <?= count($requirements) ?> of <?= $totalCount ?> requirement<?= $totalCount === 1 ? '' : 's' ?></span>
        <div class="pages">
            <?php $baseQ = array_merge($_GET, []); unset($baseQ['p']); ?>
            <?php if ($page > 1): ?>
                <a class="page-arrow" href="?<?= h(http_build_query(array_merge($baseQ, ['p' => $page - 1]))) ?>" aria-label="Previous page"><i class="fa fa-angle-left"></i></a>
            <?php else: ?>
                <button class="page-arrow" disabled aria-label="Previous page"><i class="fa fa-angle-left"></i></button>
            <?php endif; ?>
            <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                <a href="?<?= h(http_build_query(array_merge($baseQ, ['p' => $i]))) ?>" class="<?= $i === $page ? 'active' : '' ?>"><?= $i ?></a>
            <?php endfor; ?>
            <?php if ($page < $totalPages): ?>
                <a class="page-arrow" href="?<?= h(http_build_query(array_merge($baseQ, ['p' => $page + 1]))) ?>" aria-label="Next page"><i class="fa fa-angle-right"></i></a>
            <?php else: ?>
                <button class="page-arrow" disabled aria-label="Next page"><i class="fa fa-angle-right"></i></button>
            <?php endif; ?>
        </div>
    </div>
  </div>
</div>

<!-- ===================== ADD / EDIT MODAL ===================== -->
<div class="modal-overlay pp-modal" id="requirementModal" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
  <div class="modal-box">
    <div class="modal-header">
      <div class="modal-header-left">
        <div class="modal-icon"><i class="fa-solid fa-file-circle-plus" id="modalIcon"></i></div>
        <div>
          <h3 id="modalTitle">Add Requirement</h3>
          <p class="modal-subtitle" id="modalSubtitle">Create a new document requirement</p>
        </div>
      </div>
      <button type="button" class="modal-close" id="modalClose" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
    </div>

    <form id="requirementForm">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
      <input type="hidden" name="action" id="formAction" value="add">
      <input type="hidden" name="id" id="formId" value="">

      <div class="modal-body">
        <div class="form-group">
          <label class="form-label" for="requirement_name"><i class="fa-solid fa-tag"></i> Requirement Name</label>
          <input type="text" id="requirement_name" name="requirement_name" class="form-input" placeholder="e.g. Valid Passport Copy" required maxlength="150">
        </div>
        <div class="form-group">
          <label class="form-label" for="description"><i class="fa-solid fa-align-left"></i> Description</label>
          <textarea id="description" name="description" class="form-input" placeholder="Briefly describe what's required…" maxlength="1000"></textarea>
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn-secondary" id="modalCancel">Cancel</button>
        <button type="submit" class="btn-confirm" id="formSubmit">
          <i class="fa-solid fa-check"></i> <span id="formSubmitLabel">Save Requirement</span>
        </button>
      </div>
    </form>
  </div>
</div>

<!-- ===================== DELETE CONFIRM MODAL ===================== -->
<div class="modal-overlay pp-modal" id="deleteModal" role="dialog" aria-modal="true" aria-labelledby="deleteTitle">
  <div class="modal-box" style="max-width:420px;">
    <div class="modal-header">
      <div class="modal-header-left">
        <div class="modal-icon"><i class="fa-solid fa-triangle-exclamation"></i></div>
        <div><h3 id="deleteTitle">Delete Requirement</h3><p class="modal-subtitle">This action cannot be undone</p></div>
      </div>
      <button type="button" class="modal-close" id="deleteModalClose" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <div class="modal-body">
      <p class="delete-text">Permanently delete <strong id="deleteName">this requirement</strong>? Requirements already assigned to a program cannot be deleted.</p>
    </div>
    <div class="modal-footer">
      <button type="button" class="btn-secondary" id="deleteCancel">Cancel</button>
      <button type="button" class="btn-danger btn-confirm" id="deleteConfirm"><i class="fa-solid fa-trash"></i> Delete</button>
    </div>
  </div>
</div>

<!-- ===================== TOAST ===================== -->
<div class="toast" id="toast">
  <i class="fa-solid fa-circle-check"></i> <span id="toastMessage">Saved successfully</span>
</div>

<script>
document.addEventListener("DOMContentLoaded", () => {
  const csrfToken = <?= json_encode($csrfToken) ?>;
  const endpoint = window.location.pathname + window.location.search;

  const addBtn = document.getElementById("btnAddRequirement");
  const tableBody = document.getElementById("requirementsBody");
  const searchInput = document.getElementById("searchInput");

  const form = document.getElementById("requirementForm");
  const formAction = document.getElementById("formAction");
  const formId = document.getElementById("formId");
  const submitLabel = document.getElementById("formSubmitLabel");

  const nameInput = document.getElementById("requirement_name");
  const descInput = document.getElementById("description");

  const modal = document.getElementById("requirementModal");
  const deleteModal = document.getElementById("deleteModal");
  const modalTitle = document.getElementById("modalTitle");
  const modalSubtitle = document.getElementById("modalSubtitle");
  const modalIcon = document.getElementById("modalIcon");

  const toast = document.getElementById("toast");
  const toastMessage = document.getElementById("toastMessage");

  let deleteId = null;
  let toastTimer = null;

  function showToast(message, type = "success") {
    toastMessage.textContent = message;
    toast.classList.remove("toast--success", "toast--error");
    toast.classList.add(type === "error" ? "toast--error" : "toast--success");
    toast.querySelector("i").className = type === "error" ? "fa-solid fa-circle-exclamation" : "fa-solid fa-circle-check";
    toast.classList.add("toast--show");
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => toast.classList.remove("toast--show"), 3200);
  }

  const openModal = () => modal.classList.add("open");
  const closeModal = () => modal.classList.remove("open");
  const openDeleteModal = () => deleteModal.classList.add("open");
  const closeDeleteModal = () => deleteModal.classList.remove("open");

  function resetForm() {
    form.reset();
    formId.value = "";
    formAction.value = "add";
  }

  addBtn.addEventListener("click", () => {
    resetForm();
    modalTitle.textContent = "Add Requirement";
    modalSubtitle.textContent = "Create a new document requirement";
    modalIcon.className = "fa-solid fa-file-circle-plus";
    submitLabel.textContent = "Save Requirement";
    openModal();
    nameInput.focus();
  });

  tableBody.addEventListener("click", (e) => {
    const editBtn = e.target.closest(".edit-btn");
    const deleteBtn = e.target.closest(".delete-btn");

    if (editBtn) {
      resetForm();
      formAction.value = "edit";
      formId.value = editBtn.dataset.id;
      nameInput.value = editBtn.dataset.name || "";
      descInput.value = editBtn.dataset.desc || "";
      modalTitle.textContent = "Edit Requirement";
      modalSubtitle.textContent = "Update existing requirement";
      modalIcon.className = "fa-solid fa-pen";
      submitLabel.textContent = "Update Requirement";
      openModal();
      return;
    }

    if (deleteBtn) {
      deleteId = deleteBtn.dataset.id;
      document.getElementById("deleteName").textContent = deleteBtn.dataset.name || "this requirement";
      openDeleteModal();
      return;
    }
  });

  form.addEventListener("submit", async (e) => {
    e.preventDefault();
    const submitBtn = document.getElementById("formSubmit");
    submitBtn.disabled = true;

    try {
      const body = new URLSearchParams(new FormData(form));
      body.append('csrf_token', csrfToken); // Ensure CSRF is there
      
      const res = await fetch(endpoint, { method: "POST", body });
      const data = await res.json();

      if (!data.ok) {
        showToast(data.error || "Something went wrong.", "error");
        return;
      }
      showToast("Saved successfully!");
      setTimeout(() => location.reload(), 700);
    } catch (err) {
      showToast("Network error.", "error");
    } finally {
      submitBtn.disabled = false;
    }
  });

  document.getElementById("deleteConfirm").addEventListener("click", async () => {
      if (!deleteId) return;
      const confirmBtn = document.getElementById("deleteConfirm");
      confirmBtn.disabled = true;

      try {
        const body = new URLSearchParams({ action: "delete", id: deleteId, csrf_token: csrfToken });
        const res = await fetch(endpoint, { method: "POST", body });
        const data = await res.json();
        
        if(data.ok) {
            closeDeleteModal();
            showToast("Requirement deleted.");
            setTimeout(() => location.reload(), 700);
        } else {
            showToast(data.error, "error");
            closeDeleteModal();
        }
      } catch (err) {
        showToast("Network error.", "error");
      } finally {
        confirmBtn.disabled = false;
        deleteId = null;
      }
    });

  document.getElementById("modalClose").onclick = closeModal;
  document.getElementById("modalCancel").onclick = closeModal;
  document.getElementById("deleteModalClose").onclick = closeDeleteModal;
  document.getElementById("deleteCancel").onclick = closeDeleteModal;

  /* Close on a click outside the box, or with Esc */
  modal.addEventListener("click", (e) => { if (e.target === modal) closeModal(); });
  deleteModal.addEventListener("click", (e) => { if (e.target === deleteModal) closeDeleteModal(); });
  document.addEventListener("keydown", (e) => {
    if (e.key !== "Escape") return;
    closeModal();
    closeDeleteModal();
  });

  searchInput.addEventListener("input", () => {
    const term = searchInput.value.trim().toLowerCase();
    tableBody.querySelectorAll("tr[data-search]").forEach((row) => {
      row.style.display = row.dataset.search.includes(term) ? "" : "none";
    });
  });
});
</script>