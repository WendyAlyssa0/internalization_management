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
   AUTHORIZATION (Strictly Admins)
   Based on the DFD, the Administrator receives "Activity logs".
   Approvers, Coordinators, and Applicants should NOT see this.
========================= */
if (!canViewAuditTrail()) { // Super Admin only (role_helpers.php)
    http_response_code(403);
    exit('Forbidden — only a Super Admin can view the Audit Trail.');
}

$pdo = db();

/* =========================
   HELPERS
========================= */
if (!function_exists('h')) {
    function h($v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }
}

function actionIcon($action): string
{
    $action = strtolower((string)$action);
    return match (true) {
        str_contains($action, 'create') => 'fa-solid fa-plus',
        str_contains($action, 'update') => 'fa-solid fa-pen',
        str_contains($action, 'delete') => 'fa-solid fa-trash',
        str_contains($action, 'logout') => 'fa-solid fa-right-from-bracket',
        str_contains($action, 'login')  => 'fa-solid fa-right-to-bracket',
        str_contains($action, 'approve')=> 'fa-solid fa-check',
        str_contains($action, 'reject') => 'fa-solid fa-xmark',
        str_contains($action, 'view')   => 'fa-solid fa-eye',
        default                         => 'fa-solid fa-circle-dot',
    };
}

function actionTone($action): string
{
    $action = strtolower((string)$action);
    return match (true) {
        str_contains($action, 'create') => 'tone-success',
        str_contains($action, 'update') => 'tone-info',
        str_contains($action, 'delete') => 'tone-error',
        str_contains($action, 'logout') => 'tone-warning',
        str_contains($action, 'login')  => 'tone-info',
        str_contains($action, 'approve')=> 'tone-success',
        str_contains($action, 'reject') => 'tone-error',
        default                         => 'tone-neutral',
    };
}

function auditInitials(string $name): string
{
    $out = '';
    foreach (preg_split('/\s+/', trim($name)) ?: [] as $w) {
        if ($w === '') continue;
        $out .= mb_strtoupper(mb_substr($w, 0, 1));
        if (mb_strlen($out) >= 2) break;
    }
    return $out !== '' ? $out : '?';
}

/* "5 minutes ago", "Yesterday", ... (the exact time is shown next to it) */
function timeAgo(string $datetime): string
{
    $ts = strtotime($datetime);
    if ($ts === false) return '';
    $diff = time() - $ts;
    if ($diff < 60)        return 'Just now';
    if ($diff < 3600)      return (int)floor($diff / 60) . ' min ago';
    if ($diff < 86400)     return (int)floor($diff / 3600) . ' hr ago';
    if ($diff < 172800)    return 'Yesterday';
    if ($diff < 604800)    return (int)floor($diff / 86400) . ' days ago';
    return date('M d, Y', $ts);
}

/* =========================
   PAGINATION & FILTERS
========================= */
$limit  = 8;
$page   = isset($_GET['p']) ? max(1, (int)$_GET['p']) : 1;

$search = trim((string)($_GET['q'] ?? ''));
$action = trim((string)($_GET['action'] ?? ''));

/* Named placeholders only: mixing ? with :limit/:offset makes PDO refuse the query */
$conds  = [];
$params = [];
if ($search !== '') {
    $like = '%' . addcslashes($search, '%_\\') . '%';
    $conds[] = "(a.action LIKE :q1 OR a.description LIKE :q2 OR CONCAT_WS(' ', u.first_name, u.last_name) LIKE :q3)";
    $params[':q1'] = $like;
    $params[':q2'] = $like;
    $params[':q3'] = $like;
}
if ($action !== '') {
    $conds[] = "a.action = :action";
    $params[':action'] = $action;
}
$where = $conds ? 'WHERE ' . implode(' AND ', $conds) : '';

/* Action types for the filter */
$actionTypes = $pdo->query("SELECT DISTINCT action FROM audit_trail WHERE action IS NOT NULL AND action <> '' ORDER BY action")
                   ->fetchAll(PDO::FETCH_COLUMN);

/* Count for pagination */
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM audit_trail a LEFT JOIN users u ON u.id = a.user_id $where");
$countStmt->execute($params);
$totalLogs  = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalLogs / $limit));
if ($page > $totalPages) $page = $totalPages;
$offset = ($page - 1) * $limit;

/* Today's activity (for the summary line) */
$todayCount = (int)$pdo->query("SELECT COUNT(*) FROM audit_trail WHERE DATE(created_at) = CURDATE()")->fetchColumn();

/* The logs, with who did it */
$stmt = $pdo->prepare("
    SELECT a.*, CONCAT_WS(' ', u.first_name, u.last_name) AS user_name, u.user_role
    FROM audit_trail a
    LEFT JOIN users u ON u.id = a.user_id
    $where
    ORDER BY a.created_at DESC, a.id DESC
    LIMIT :limit OFFSET :offset
");
foreach ($params as $k => $v) {
    $stmt->bindValue($k, $v);
}
$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* Keep ?page=audit_trail and the filters in every link */
$baseQ = $_GET;
unset($baseQ['p']);
$pageUrl = static fn(int $n): string => '?' . http_build_query(array_merge($baseQ, ['p' => $n]));

/* Page numbers: first, last, and two either side of the current page */
$pageList = [];
for ($i = 1; $i <= $totalPages; $i++) {
    if ($i === 1 || $i === $totalPages || abs($i - $page) <= 2) {
        $pageList[] = $i;
    } elseif (end($pageList) !== '…') {
        $pageList[] = '…';
    }
}
$hasFilter = ($search !== '' || $action !== '');
?>

<link rel="stylesheet" href="../asset/css/audit_trail.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

<div class="content apps-page">

    <header class="pp-head">
        <h2 class="pp-head-title">Audit Trail</h2>
        <p class="pp-head-sub">System activity records and user tracking.</p>
    </header>

    <div class="review-hint" role="note">
        <span class="rh-step"><i class="fa-solid fa-bolt" aria-hidden="true"></i> <b><?= $todayCount ?></b> actions today</span>
    </div>

    <div class="apps-toolbar">
        <div class="search-wrap">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input type="text" name="q" form="auditFilter" value="<?= h($search) ?>" placeholder="Search action / description / user" aria-label="Search the audit trail">
        </div>
    </div>

    <form class="apps-filter" method="get" action="dashboard.php" id="auditFilter">
        <input type="hidden" name="page" value="audit_trail">
        <select name="action" aria-label="Action type" onchange="this.form.submit()">
            <option value="">All Actions</option>
            <?php foreach ($actionTypes as $t): ?>
                <option value="<?= h($t) ?>" <?= $action === $t ? 'selected' : '' ?>><?= h(ucwords(str_replace('_', ' ', (string)$t))) ?></option>
            <?php endforeach; ?>
        </select>
        <?php if ($hasFilter): ?>
            <a class="apps-btn is-light" href="dashboard.php?page=audit_trail"><i class="fa fa-rotate-left"></i> Reset</a>
        <?php endif; ?>
        <button type="submit" class="apps-btn"><i class="fa fa-filter"></i> Filter</button>
    </form>

    <div class="table-card">
        <table>
            <thead>
                <tr>
                    <th>Action</th>
                    <th>User</th>
                    <th>Description</th>
                    <th>Date &amp; Time</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($logs)): ?>
                    <?php foreach ($logs as $log):
                        $icon  = actionIcon($log['action']);
                        $tone  = actionTone($log['action']);
                        $ts    = strtotime((string)$log['created_at']);
                        $who   = trim((string)($log['user_name'] ?? ''));
                        $whoRole = ucwords(str_replace('_', ' ', (string)($log['user_role'] ?? '')));
                    ?>
                    <tr>
                        <td>
                            <div class="action-cell">
                                <div class="action-icon <?= h($tone) ?>"><i class="<?= h($icon) ?>"></i></div>
                                <span class="action-name"><?= h(ucwords(str_replace('_', ' ', (string)$log['action']))) ?></span>
                            </div>
                        </td>
                        <td>
                            <?php if ($who !== ''): ?>
                                <div class="user-cell">
                                    <div class="user-avatar"><?= h(auditInitials($who)) ?></div>
                                    <div><strong><?= h($who) ?></strong><?php if ($whoRole !== ''): ?><small><?= h($whoRole) ?></small><?php endif; ?></div>
                                </div>
                            <?php else: ?>
                                <span class="muted"><?= !empty($log['user_id']) ? 'Deleted user #' . (int)$log['user_id'] : 'System' ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="desc-cell"><?= h($log['description']) ?></td>
                        <td class="date-cell">
                            <?php if ($ts): ?>
                                <strong><?= h(timeAgo((string)$log['created_at'])) ?></strong>
                                <small><?= h(date('M d, Y · g:i A', $ts)) ?></small>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="4">
                            <div class="empty-state">
                                <div class="empty-state-icon"><i class="fa-solid fa-clock-rotate-left"></i></div>
                                <h3>No activity found</h3>
                                <p><?= $hasFilter ? 'No records match your search or filter.' : 'Actions will appear here as people use the system.' ?></p>
                            </div>
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>

        <div class="pagination">
            <span>
                <?php if ($totalLogs > 0): ?>
                    Showing <?= $offset + 1 ?>–<?= $offset + count($logs) ?> of <?= number_format($totalLogs) ?> records
                <?php else: ?>
                    0 records
                <?php endif; ?>
            </span>
            <div class="pages">
                <?php if ($page > 1): ?>
                    <a class="page-arrow" href="<?= h($pageUrl($page - 1)) ?>" aria-label="Previous page"><i class="fa fa-angle-left"></i></a>
                <?php else: ?>
                    <button class="page-arrow" disabled aria-label="Previous page"><i class="fa fa-angle-left"></i></button>
                <?php endif; ?>

                <?php foreach ($pageList as $n): ?>
                    <?php if ($n === '…'): ?>
                        <span class="page-gap">…</span>
                    <?php else: ?>
                        <a href="<?= h($pageUrl($n)) ?>" class="<?= $n === $page ? 'active' : '' ?>" <?= $n === $page ? 'aria-current="page"' : '' ?>><?= $n ?></a>
                    <?php endif; ?>
                <?php endforeach; ?>

                <?php if ($page < $totalPages): ?>
                    <a class="page-arrow" href="<?= h($pageUrl($page + 1)) ?>" aria-label="Next page"><i class="fa fa-angle-right"></i></a>
                <?php else: ?>
                    <button class="page-arrow" disabled aria-label="Next page"><i class="fa fa-angle-right"></i></button>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>