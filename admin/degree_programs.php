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
<link rel="stylesheet" href="../asset/css/admin/degree_programs.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/degree_programs.css') ?>">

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
window.DEGREE_PROGRAMS_DATA = {
    CSRF: <?= json_encode($csrf) ?>,
    EXISTING: <?= json_encode(array_reduce($programs, static function ($acc, $pr) {
        $acc[(int)$pr['campus_id']][] = [(int)$pr['id'], mb_strtolower(trim((string)$pr['program_name'])), (int)$pr['applicants']];
        return $acc;
    }, []), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?: '{}' ?>,
};
</script>
<script src="../asset/js/admin/degree_programs.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/degree_programs.js') ?>"></script>
