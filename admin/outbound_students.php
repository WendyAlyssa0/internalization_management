<?php
declare(strict_types=1);
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/role_helpers.php';
if (is_file(__DIR__ . '/../config/notify.php')) {
    require_once __DIR__ . '/../config/notify.php';
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['user_id']) || (!canManageActivities() && !isApprover() && !canManageSystem())) {
    http_response_code(empty($_SESSION['user_id']) ? 401 : 403);
    exit('Access denied.');
}

date_default_timezone_set('Asia/Manila');
$pdo = db();
date_default_timezone_set('Asia/Manila');
try { $pdo->exec("SET time_zone = '+08:00'"); } catch (Throwable $e) { /* keep server time */ }
$limit = 8; // rows per page (paging runs in the browser)

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

function outboundEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function outboundInitials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $out = '';
    foreach (array_slice($parts, 0, 2) as $p) {
        $out .= mb_strtoupper(mb_substr($p, 0, 1));
    }
    return $out ?: '?';
}

function outboundStatusClass(string $status): string
{
    $status = strtolower($status);
    if (in_array($status, ['approved', 'traveling', 'completed'], true)) return 'status-active';
    if (in_array($status, ['rejected', 'cancelled', 'canceled', 'declined', 'withdrawn'], true)) return 'status-inactive';
    return 'status-pending';
}

/** True when $table has $column (the page also works on older databases). */
function outboundHasColumn(PDO $pdo, string $table, string $column): bool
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

$hasTravel    = outboundHasColumn($pdo, 'travel_information', 'user_id');
$hasTravelApp = outboundHasColumn($pdo, 'travel_information', 'application_id');
$travelMatch  = $hasTravelApp ? "t.user_id = a.applicant_id AND (t.application_id = a.id OR t.application_id IS NULL)" : "t.user_id = a.applicant_id";

/* =========================
   MARK ARRIVED (POST)
   Sir Kim: how to know the participant has arrived. The participant checks in on
   Mobility & Travel ("I have arrived"); the office can also record it here.
========================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $back = 'Location: dashboard.php?page=outbound_students';
    if (!hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        $_SESSION['outbound_error'] = 'Your session expired. Refresh the page and try again.';
        header($back);
        exit;
    }
    $action = (string)($_POST['action'] ?? '');
    $appId  = (int)($_POST['app_id'] ?? 0);
    try {
        if (!in_array($action, ['arrived', 'not_arrived'], true) || $appId <= 0) {
            throw new RuntimeException('Unknown action.');
        }
        if (!$hasTravel) {
            throw new RuntimeException('Travel information is not set up on this database yet.');
        }
        $st = $pdo->prepare("SELECT a.id, a.applicant_id, a.status, CONCAT_WS(' ', u.first_name, u.last_name) AS name
                             FROM applications a LEFT JOIN users u ON u.id = a.applicant_id WHERE a.id = ?");
        $st->execute([$appId]);
        $app = $st->fetch(PDO::FETCH_ASSOC);
        if (!$app) throw new RuntimeException('Application not found.');
        if (!in_array(strtolower(trim((string)$app['status'])), ['approved', 'traveling', 'completed'], true)) {
            throw new RuntimeException('Only approved participants can be marked as arrived.');
        }
        if (!outboundHasColumn($pdo, 'travel_information', 'arrival_confirmed_at')) {
            // first use on an older database (same as config/migration_inbound_portal.sql)
            $pdo->exec("ALTER TABLE travel_information ADD COLUMN arrival_confirmed_at DATETIME NULL DEFAULT NULL");
        }
        $t = $pdo->prepare("SELECT t.id FROM travel_information t WHERE " . str_replace('a.applicant_id', '?', str_replace('a.id', '?', $travelMatch))
                         . " ORDER BY t.id DESC LIMIT 1");
        $t->execute($hasTravelApp ? [(int)$app['applicant_id'], $appId] : [(int)$app['applicant_id']]);
        $travelId = (int)$t->fetchColumn();
        if ($travelId <= 0) {
            throw new RuntimeException(($app['name'] ?: 'This participant') . ' has no travel details yet. They submit them on Mobility & Travel; then the arrival can be recorded.');
        }

        if ($action === 'arrived') {
            $pdo->prepare("UPDATE travel_information SET arrival_confirmed_at = COALESCE(arrival_confirmed_at, NOW()) WHERE id = ?")->execute([$travelId]);
            // Arrived at the host institution = now traveling
            if (strtolower(trim((string)$app['status'])) === 'approved') {
                $pdo->prepare("UPDATE applications SET status = 'traveling' WHERE id = ? AND LOWER(TRIM(status)) = 'approved'")->execute([$appId]);
            }
            if (function_exists('notifyUser')) {
                try {
                    notifyUser($pdo, (int)$app['applicant_id'], 'mobility', 'Arrival recorded',
                        'The Internationalization Office recorded your arrival at your host institution. Have a great program!',
                        '?page=travel_information&id=' . $appId, 'outbound_arrived:' . $appId);
                } catch (Throwable $e) {
                    error_log('outbound arrival notify: ' . $e->getMessage());
                }
            }
            $_SESSION['outbound_notice'] = ($app['name'] ?: 'Participant') . ' marked as arrived.';
        } else {
            $pdo->prepare("UPDATE travel_information SET arrival_confirmed_at = NULL WHERE id = ?")->execute([$travelId]);
            $_SESSION['outbound_notice'] = 'Arrival removed for ' . ($app['name'] ?: 'the participant') . '.';
        }
        $_SESSION['outbound_saved_id'] = $appId;
    } catch (Throwable $e) {
        error_log('outbound arrival: ' . $e->getMessage());
        $_SESSION['outbound_error'] = $e instanceof RuntimeException ? $e->getMessage() : 'The arrival could not be saved. Please try again.';
    }
    header($back);
    exit;
}

$error   = (string)($_SESSION['outbound_error'] ?? '');
$notice  = (string)($_SESSION['outbound_notice'] ?? '');
$savedId = (int)($_SESSION['outbound_saved_id'] ?? 0);
unset($_SESSION['outbound_error'], $_SESSION['outbound_notice'], $_SESSION['outbound_saved_id']);

$search = trim((string)($_GET['search'] ?? ''));

/* Mobility Program = the program's category on the programs table.
   Uses the first of these columns that exists (same as Program Requirements). */
$programCategoryCol = null;
foreach (['category', 'program_category', 'program_type', 'type'] as $candidate) {
    if (outboundHasColumn($pdo, 'programs', $candidate)) {
        $programCategoryCol = $candidate;
        break;
    }
}
$programCategorySel = $programCategoryCol ? "p.`{$programCategoryCol}`" : "NULL";

/* Outbound = the application's mobility type, else the program's direction, else outbound
   (an application with neither is a PSU person going abroad; such rows used to be missing). */
$direction = "LOWER(TRIM(COALESCE(NULLIF(TRIM(a.mobility_type), ''), "
           . (outboundHasColumn($pdo, 'programs', 'mobility_direction') ? "NULLIF(TRIM(p.mobility_direction), ''), " : '')
           . "'outbound')))";
$where  = "WHERE $direction LIKE 'outbound%'";
$params = [];
if ($search !== '') {
    $where .= " AND (CONCAT_WS(' ', u.first_name, u.last_name) LIKE ? OR u.email LIKE ? OR p.program_name LIKE ?"
            . ($programCategoryCol ? " OR $programCategorySel LIKE ?" : '') . ")";
    $like = '%' . $search . '%';
    $params = $programCategoryCol ? [$like, $like, $like, $like] : [$like, $like, $like];
}

$arrivalSel = ($hasTravel && outboundHasColumn($pdo, 'travel_information', 'arrival_confirmed_at'))
    ? "(SELECT MAX(t.arrival_confirmed_at) FROM travel_information t WHERE $travelMatch)" : "NULL";
$travelSel  = $hasTravel ? "(SELECT COUNT(*) FROM travel_information t WHERE $travelMatch)" : "0";

$applications = [];
try {
    $stmt = $pdo->prepare("
        SELECT a.id, a.status, a.created_at, a.institution,
               CONCAT_WS(' ', u.first_name, u.last_name) AS applicant, u.email,
               COALESCE(NULLIF(u.account_type, ''), u.user_role) AS participant_type,
               u.program AS degree_program, c.campus_name, p.program_name,
               $programCategorySel AS mobility_program,
               $arrivalSel AS arrived_at,
               $travelSel AS travel_rows
        FROM applications a
        LEFT JOIN users u ON u.id = a.applicant_id
        LEFT JOIN campuses c ON c.id = u.campus_id
        LEFT JOIN programs p ON p.id = a.program_id
        $where
        ORDER BY a.created_at DESC, a.id DESC
        LIMIT 1000
    ");
    $stmt->execute($params);
    $applications = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('outbound list: ' . $e->getMessage());
    $error = trim($error . ' The outbound list could not be loaded right now.');
}

/** Travel state: [key, label] */
$travelState = static function (array $r): array {
    $s = strtolower(trim((string)$r['status']));
    if ($s === 'completed')                         return ['completed', 'Completed'];
    if (!in_array($s, ['approved', 'traveling'], true)) return ['na', '—'];
    if (!empty($r['arrived_at']))                   return ['arrived', 'Arrived ' . date('M d', strtotime((string)$r['arrived_at']))];
    if ((int)$r['travel_rows'] === 0)               return ['nodetails', 'No travel details'];
    return ['waiting', 'Not yet arrived'];
};

/* Filters and counts */
$mobilityPrograms = [];
$counts = ['total' => count($applications), 'review' => 0, 'approved' => 0, 'arrived' => 0, 'waiting' => 0];
foreach ($applications as $row) {
    $c = trim((string)($row['mobility_program'] ?? ''));
    if ($c !== '') $mobilityPrograms[strtolower($c)] = ucwords($c);
    $s = strtolower(trim((string)$row['status']));
    if (in_array($s, ['', 'pending', 'submitted', 'under_review'], true)) $counts['review']++;
    if (in_array($s, ['approved', 'traveling', 'completed'], true))       $counts['approved']++;
    $tk = $travelState($row)[0];
    if ($tk === 'arrived' || $tk === 'completed') $counts['arrived']++;
    if ($tk === 'waiting' || $tk === 'nodetails') $counts['waiting']++;
}
ksort($mobilityPrograms);
$fmtDay = static fn($d) => (!empty($d) && ($t = strtotime((string)$d)) > 0) ? date('M d, Y', $t) : '—';
?>

<link rel="stylesheet" href="../asset/css/users.css">
<link href="https://fonts.googleapis.com/css2?family=Oswald:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

<style>
    /* Outbound participants: additions to users.css (same look as Inbound Participants) */
    .ob-stats { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 12px; margin: 0 0 18px; }
    .ob-stat { display: flex; align-items: center; gap: 12px; padding: 14px 16px; background: #fff; border: 1px solid #e3e9f3; border-radius: 14px; box-shadow: 0 1px 2px rgba(12,31,74,.04); }
    .ob-stat i { width: 40px; height: 40px; flex: 0 0 40px; display: grid; place-items: center; border-radius: 12px; background: #eef3fb; color: #1d3f93; }
    .ob-stat strong { display: block; font-size: 1.35rem; line-height: 1.1; color: #0c1f4a; font-variant-numeric: tabular-nums; }
    .ob-stat span { font-size: .78rem; color: #64748b; font-weight: 600; }
    .ob-travel { display: inline-flex; align-items: center; gap: 5px; padding: 2px 9px; border-radius: 999px; font-size: .72rem; font-weight: 700; border: 1px solid transparent; white-space: nowrap; }
    .ob-travel.arrived   { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
    .ob-travel.waiting   { background: #fff7ed; color: #c2410c; border-color: #fed7aa; }
    .ob-travel.nodetails { background: #f8fafc; color: #64748b; border-color: #e2e8f0; }
    .ob-travel.completed { background: #eef3fb; color: #1d3f93; border-color: #c4d2ec; }
    .ob-arrive-form { display: block; margin: 0; }
    .ob-arrive { display: inline-flex; align-items: center; gap: 5px; margin-top: 6px; padding: 3px 10px; border-radius: 8px; border: 1px solid #a7f3d0; background: #fff; color: #047857; font-size: .74rem; font-weight: 700; cursor: pointer; }
    .ob-arrive:hover { background: #ecfdf5; }
    .ob-undo { margin-top: 4px; padding: 0; border: 0; background: none; color: #64748b; font-size: .72rem; text-decoration: underline; cursor: pointer; }
    .ob-sub { display: block; font-size: .75rem; color: #64748b; font-weight: 500; }
    .ob-tag { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px; background: #fdf6e3; color: #b98512; font-size: .74rem; font-weight: 600; white-space: nowrap; }
    .ob-saved { display: inline-flex; align-items: center; gap: 6px; margin: -6px 0 12px; font-size: .84rem; font-weight: 600; color: #047857; transition: opacity .6s; }
    .ob-saved i { color: #16a34a; }
    .ob-saved.is-gone { opacity: 0; }
    #tableBody tr.ob-just-saved td { background: #f0fdf4; transition: background 1.2s; }
    #tableBody tr.ob-just-saved.is-faded td { background: transparent; }
    @media (max-width: 1100px) { .ob-stats { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
    @media (max-width: 700px)  { .ob-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
</style>

<div class="content apps-page">

    <?php if ($error !== ''): ?>
        <div class="error-box" style="margin-bottom:20px;" role="alert">
            <i class="fa-solid fa-circle-exclamation"></i> <?= outboundEscape($error) ?>
        </div>
    <?php endif; ?>

    <header class="pp-head">
        <h2 class="pp-head-title">Outbound Participants</h2>
        <p class="pp-head-sub">PSU students, faculty and staff applying to go abroad. Once approved, see who has arrived at their host institution: participants check in on Mobility &amp; Travel, or the office marks them here.</p>
    </header>

    <?php if ($notice !== ''): ?>
        <div class="ob-saved" id="obSaved" role="status"><i class="fa-solid fa-check" aria-hidden="true"></i> <?= outboundEscape($notice) ?></div>
    <?php endif; ?>

    <div class="review-hint" role="note" aria-label="Outbound summary">
        <span class="rh-step"><i class="fa-solid fa-users" aria-hidden="true"></i> <b><?= $counts['total'] ?></b> Applications</span><i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-hourglass-half" aria-hidden="true"></i> <b><?= $counts['review'] ?></b> For review</span><i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-user-check" aria-hidden="true"></i> <b><?= $counts['approved'] ?></b> Approved</span><i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-plane-arrival" aria-hidden="true"></i> <b><?= $counts['arrived'] ?></b> Arrived at host</span><i class="fa-solid fa-chevron-right rh-sep" aria-hidden="true"></i>
        <span class="rh-step"><i class="fa-solid fa-plane-departure" aria-hidden="true"></i> <b><?= $counts['waiting'] ?></b> Not yet arrived</span>
    </div>

    <div class="apps-toolbar">
        <div class="search-wrap">
            <i class="fa fa-search"></i>
            <input type="text" id="searchInput" placeholder="Search by name / email / program / mobility program" value="<?= outboundEscape($search) ?>">
        </div>
    </div>

    <div class="apps-filter">
        <select class="filter-select" id="typeFilter" aria-label="Participant type">
            <option value="">All Types</option>
            <option value="student">Student</option>
            <option value="faculty">Faculty</option>
            <option value="non-teaching">Non-teaching</option>
        </select>
        <?php if ($programCategoryCol && $mobilityPrograms): ?>
        <select class="filter-select" id="mobilityFilter" aria-label="Mobility program">
            <option value="">All Mobility Programs</option>
            <?php foreach ($mobilityPrograms as $key => $label): ?>
                <option value="<?= outboundEscape($key) ?>"><?= outboundEscape($label) ?></option>
            <?php endforeach; ?>
        </select>
        <?php endif; ?>
        <select class="filter-select" id="statusFilter" aria-label="Status">
            <option value="">All Statuses</option>
            <option value="review">For review</option>
            <option value="approved">Approved</option>
            <option value="traveling">Traveling</option>
            <option value="completed">Completed</option>
            <option value="rejected">Rejected</option>
        </select>
        <select class="filter-select" id="travelFilter" aria-label="Arrival">
            <option value="">All Arrivals</option>
            <option value="arrived">Arrived</option>
            <option value="waiting">Not yet arrived</option>
            <option value="nodetails">No travel details</option>
        </select>
    </div>

    <div class="table-card">
        <table>
            <thead>
                <tr>
                    <th>Applicant</th>
                    <th>Type</th>
                    <th>Campus</th>
                    <th>Degree Program</th>
                    <th>Mobility Program</th>
                    <th>Status</th>
                    <th>Arrival</th>
                    <th>Submitted</th>
                </tr>
            </thead>
            <tbody id="tableBody">
            <?php if (!empty($applications)): ?>
                <?php foreach ($applications as $application): ?>
                    <?php
                        $applicantName  = $application['applicant'] ?: 'Unknown';
                        $participantRaw = (string)$application['participant_type'];
                        $participantKey = strtolower(str_replace(' ', '-', $participantRaw));
                        $statusRaw      = (string)$application['status'];
                        $statusKey      = strtolower(str_replace(' ', '_', trim($statusRaw)));
                        $statusGroup    = in_array($statusKey, ['', 'pending', 'submitted', 'under_review'], true) ? 'review'
                                        : (in_array($statusKey, ['rejected', 'cancelled', 'canceled', 'declined', 'withdrawn'], true) ? 'rejected' : $statusKey);
                        $programLabel   = $application['program_name'] ?? $application['institution'] ?? '';
                        $mobilityRaw    = trim((string)($application['mobility_program'] ?? ''));
                        [$tKey, $tLabel] = $travelState($application);
                        $appId          = (int)$application['id'];
                    ?>
                    <tr data-name="<?= outboundEscape(mb_strtolower($applicantName . ' ' . ($application['email'] ?? '') . ' ' . $programLabel . ' ' . $mobilityRaw)) ?>"
                        data-type="<?= outboundEscape($participantKey) ?>"
                        data-status="<?= outboundEscape($statusGroup) ?>"
                        data-travel="<?= outboundEscape($tKey) ?>"
                        data-mobility="<?= outboundEscape(strtolower($mobilityRaw)) ?>"
                        <?= $appId === $savedId ? 'class="ob-just-saved" id="obSavedRow"' : '' ?>>
                        <td>
                            <div class="user-name-cell">
                                <div class="user-avatar"><?= outboundEscape(outboundInitials($applicantName)) ?></div>
                                <span style="display:flex;flex-direction:column;min-width:0;">
                                    <span style="font-weight:600; color:#0f172a;"><?= outboundEscape($applicantName) ?></span>
                                    <?php if (!empty($application['email'])): ?><span class="ob-sub"><?= outboundEscape($application['email']) ?></span><?php endif; ?>
                                </span>
                            </div>
                        </td>
                        <td>
                            <span class="badge"><?= outboundEscape(ucwords($participantRaw) ?: '—') ?></span>
                        </td>
                        <td><?= outboundEscape(($application['campus_name'] ?? '') ?: '—') ?></td>
                        <td><?= outboundEscape(($application['degree_program'] ?? '') ?: '—') ?></td>
                        <td>
                            <?php if ($mobilityRaw !== ''): ?>
                                <span class="ob-tag"><i class="fa-solid fa-tag"></i> <?= outboundEscape(ucwords($mobilityRaw)) ?></span>
                            <?php else: ?>
                                <span style="color:#94a3b8;">—</span>
                            <?php endif; ?>
                            <?php if ($programLabel !== ''): ?>
                                <small style="display:block;margin-top:4px;font-size:.75rem;color:#64748b;"><?= outboundEscape($programLabel) ?></small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="status-badge <?= outboundEscape(outboundStatusClass($statusRaw)) ?>">
                                <?= outboundEscape(ucwords(str_replace('_', ' ', $statusRaw ?: 'submitted'))) ?>
                            </span>
                        </td>
                        <td>
                            <?php if ($tKey === 'na'): ?>
                                <span style="color:#94a3b8;">—</span>
                            <?php else: ?>
                                <span class="ob-travel <?= outboundEscape($tKey) ?>"<?= $tKey === 'arrived' ? ' title="Arrival confirmed ' . outboundEscape(date('M d, Y g:i A', strtotime((string)$application['arrived_at']))) . '"' : '' ?>><?= outboundEscape($tLabel) ?></span>
                                <?php if ($tKey === 'waiting'): ?>
                                    <form method="post" action="outbound_students.php" class="ob-arrive-form"
                                          onsubmit="return confirm('Record that <?= outboundEscape(addslashes($applicantName)) ?> has arrived at the host institution?')">
                                        <input type="hidden" name="csrf_token" value="<?= outboundEscape($csrf) ?>">
                                        <input type="hidden" name="action" value="arrived">
                                        <input type="hidden" name="app_id" value="<?= $appId ?>">
                                        <button type="submit" class="ob-arrive"><i class="fa-solid fa-check"></i> Mark arrived</button>
                                    </form>
                                <?php elseif ($tKey === 'arrived'): ?>
                                    <form method="post" action="outbound_students.php" class="ob-arrive-form"
                                          onsubmit="return confirm('Remove the recorded arrival for <?= outboundEscape(addslashes($applicantName)) ?>?')">
                                        <input type="hidden" name="csrf_token" value="<?= outboundEscape($csrf) ?>">
                                        <input type="hidden" name="action" value="not_arrived">
                                        <input type="hidden" name="app_id" value="<?= $appId ?>">
                                        <button type="submit" class="ob-undo">Undo</button>
                                    </form>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <td><?= outboundEscape($fmtDay($application['created_at'] ?? null)) ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr id="noMatchRow" style="display:none;">
                    <td colspan="8" style="text-align:center; padding:32px; color:#64748b;">No outbound applications match your search or filters.</td>
                </tr>
            <?php else: ?>
                <tr>
                    <td colspan="8">
                        <div class="empty-state">
                            <div class="empty-state-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M2 12h20"/>
                                    <path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/>
                                    <circle cx="12" cy="12" r="10"/>
                                </svg>
                            </div>
                            <h3>No outbound applications found</h3>
                            <p><?= $search !== '' ? 'Try a different search term.' : 'Outbound applications will appear here once submitted.' ?></p>
                        </div>
                    </td>
                </tr>
            <?php endif; ?>
            </tbody>
        </table>

        <!-- Same paging bar as User Management -->
        <div class="pagination">
            <span id="pageInfo">Showing <?= min($limit, count($applications)) ?> of <?= count($applications) ?> application<?= count($applications) === 1 ? '' : 's' ?></span>
            <div class="pages" id="pageButtons"></div>
        </div>
    </div>
</div>

<script>
(function () {
    var searchInput    = document.getElementById('searchInput');
    var typeFilter     = document.getElementById('typeFilter');
    var statusFilter   = document.getElementById('statusFilter');
    var travelFilter   = document.getElementById('travelFilter');
    var mobilityFilter = document.getElementById('mobilityFilter');
    var rows           = Array.prototype.slice.call(document.querySelectorAll('#tableBody tr[data-name]'));
    var noMatchRow     = document.getElementById('noMatchRow');
    var pageInfo       = document.getElementById('pageInfo');
    var pageButtons    = document.getElementById('pageButtons');
    var PAGE_SIZE      = <?= max(1, (int)$limit) ?>;
    var currentPage    = 1;

    function render() {
        var search   = searchInput.value.toLowerCase().trim();
        var type     = typeFilter.value;
        var status   = statusFilter.value;
        var travel   = travelFilter.value;
        var mobility = mobilityFilter ? mobilityFilter.value : '';
        var matches = rows.filter(function (row) {
            return (!search   || (row.dataset.name || '').includes(search))
                && (!type     || row.dataset.type === type)
                && (!status   || row.dataset.status === status)
                && (!travel   || row.dataset.travel === travel)
                && (!mobility || row.dataset.mobility === mobility);
        });
        var totalPages = Math.max(1, Math.ceil(matches.length / PAGE_SIZE));
        if (currentPage > totalPages) currentPage = totalPages;
        var first = (currentPage - 1) * PAGE_SIZE;
        var onPage = matches.slice(first, first + PAGE_SIZE);
        rows.forEach(function (row) { row.style.display = onPage.indexOf(row) !== -1 ? '' : 'none'; });
        if (noMatchRow) noMatchRow.style.display = rows.length && !matches.length ? '' : 'none';
        pageInfo.textContent = 'Showing ' + onPage.length + ' of ' + matches.length + ' application' + (matches.length === 1 ? '' : 's');

        pageButtons.innerHTML = '';
        function addButton(html, page, opts) {
            var el;
            if (opts.disabled) { el = document.createElement('button'); el.disabled = true; }
            else {
                el = document.createElement('a'); el.href = '#';
                el.addEventListener('click', function (e) { e.preventDefault(); currentPage = page; render(); });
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
    function refilter() { currentPage = 1; render(); }

    searchInput.addEventListener('input', refilter);
    [typeFilter, statusFilter, travelFilter, mobilityFilter].forEach(function (s) { if (s) s.addEventListener('change', refilter); });

    /* Server-side search too: Enter reloads with ?search= (finds rows past the first 1000) */
    searchInput.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter') return;
        e.preventDefault();
        var url = new URL(window.location.href);
        url.searchParams.set('page', 'outbound_students');
        if (searchInput.value.trim() === '') url.searchParams.delete('search');
        else url.searchParams.set('search', searchInput.value.trim());
        window.location.href = url.toString();
    });

    /* After an arrival change: open the page with that row, then fade the highlight */
    var savedRow = document.getElementById('obSavedRow');
    if (savedRow) {
        var idx = rows.indexOf(savedRow);
        if (idx >= 0) currentPage = Math.floor(idx / PAGE_SIZE) + 1;
        setTimeout(function () { savedRow.classList.add('is-faded'); }, 2500);
    }
    render();

    var saved = document.getElementById('obSaved');
    if (saved) setTimeout(function () { saved.classList.add('is-gone'); setTimeout(function () { saved.remove(); }, 700); }, 3500);
})();
</script>