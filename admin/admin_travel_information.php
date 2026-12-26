<?php
declare(strict_types=1);
require_once __DIR__ . '/admin_staff_guard.php'; // user portal boundary: admin portal staff only

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/admin_role_helpers.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* AUTH */
if (!isset($_SESSION['user_id'])) {
    header('Location: ../public/admin_login.php');
    exit();
}
if (!canManageActivities() && !isAdmin()) {
    http_response_code(403);
    exit('Access denied.');
}

$pdo = db();
date_default_timezone_set('Asia/Manila');
try { $pdo->exec("SET time_zone = '+08:00'"); } catch (Throwable $e) { /* keep server time */ }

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

$tiStatuses = [
    'pending'   => ['Pending',   'fa-clock'],
    'traveling' => ['Traveling', 'fa-plane-departure'],
    'completed' => ['Completed', 'fa-circle-check'],
    'rejected'  => ['Cancelled', 'fa-circle-xmark'],
];

/* Columns that really exist in travel_information.
   New fields (destination, airline, return flight…) are only used
   after database/migrations/migration_travel_information_columns.sql has been run. */
$tvCols = [];
try {
    $meta = $pdo->query("SELECT * FROM travel_information LIMIT 0");
    for ($i = 0; $i < $meta->columnCount(); $i++) {
        $m = $meta->getColumnMeta($i);
        if (!empty($m['name'])) $tvCols[$m['name']] = true;
    }
} catch (Throwable $e) {
    error_log('travel columns: ' . $e->getMessage());
}
$has = static function (string $c) use (&$tvCols): bool { return isset($tvCols[$c]); };

/* Approved applications and their programs.
   applications(applicant_id, program_id, status) → programs → countries / partners */
$hasApps = false;
$hasGeo  = false;
try {
    $pdo->query("SELECT a.id, a.applicant_id, a.program_id, a.status, p.program_name FROM applications a LEFT JOIN programs p ON p.id = a.program_id LIMIT 0");
    $hasApps = true;
    $pdo->query("SELECT c.country_name, pr.institution_name FROM programs p LEFT JOIN countries c ON c.id = p.country_id LEFT JOIN partners pr ON pr.id = p.partner_id LIMIT 0");
    $hasGeo = true;
} catch (Throwable $e) {
    error_log('travel programs: ' . $e->getMessage());
}
/* Program start / end dates (programs.start_date, programs.end_date) */
$hasProgDates = false;
if ($hasApps) {
    try {
        $pdo->query("SELECT start_date, end_date FROM programs LIMIT 0");
        $hasProgDates = true;
    } catch (Throwable $e) {
        error_log('travel program dates: ' . $e->getMessage());
    }
}
$progDateCols = $hasProgDates
    ? "p.start_date AS program_start, p.end_date AS program_end"
    : "NULL AS program_start, NULL AS program_end";

/* "Past approval": approved, plus applications that moved on to traveling or completed.
   Marking a trip as traveling changes the application to 'traveling', so the office
   must still be able to edit that trip's flight details afterwards. */
$approvedSql = "LOWER(TRIM(COALESCE(%s.status,''))) IN ('approved', 'traveling', 'completed')";

/* Form fields: name => [label, type, max length] */
$tvFields = [
    'destination_country'   => ['Country', 'text', 100],
    'destination_city'      => ['City', 'text', 100],
    'host_institution'      => ['Host institution / partner', 'text', 191],
    'airline'               => ['Airline', 'text', 100],
    'flight_number'         => ['Flight number', 'text', 50],
    'booking_reference'     => ['Booking reference', 'text', 30],
    'departure_airport'     => ['Departure airport', 'text', 150],
    'departure_date'        => ['Departure date', 'date', 10],
    'departure_time'        => ['Departure time', 'time', 8],
    'arrival_airport'       => ['Arrival airport', 'text', 150],
    'arrival_date'          => ['Arrival date', 'date', 10],
    'arrival_time'          => ['Arrival time', 'time', 8],
    'return_flight_number'  => ['Return flight number', 'text', 50],
    'return_date'           => ['Return date', 'date', 10],
    'return_time'           => ['Return time', 'time', 8],
    'remarks'               => ['Notes', 'textarea', 1000],
];

/** JSON reply for the AJAX actions (clears the dashboard's layout output first) */
$tvJson = static function (array $data): void {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
};
$tvAudit = static function (string $action, string $text) use ($pdo): void {
    if (!function_exists('logAudit')) return;
    try { logAudit($pdo, (int)$_SESSION['user_id'], $action, $text); } catch (Throwable $e) { /* optional */ }
};

/* =========================================================
   AJAX: UPDATE STATUS
========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_status') {
    if (!hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {
        $tvJson(['success' => false, 'message' => 'Your session expired. Please refresh the page.']);
    }
    if (!$has('travel_status')) {
        $tvJson(['success' => false, 'message' => 'Run database/migrations/migration_travel_information_columns.sql first to turn on travel statuses.']);
    }
    $id = (int)($_POST['id'] ?? 0);
    $status = (string)($_POST['status'] ?? '');
    if ($id <= 0 || !isset($tiStatuses[$status])) {
        $tvJson(['success' => false, 'message' => 'Invalid data.']);
    }
    adminCampusStop($pdo, 'travel_information', $id);
    try {
        $chk = $pdo->prepare("SELECT COUNT(*) FROM travel_information WHERE id = ?");
        $chk->execute([$id]);
        if (!(int)$chk->fetchColumn()) {
            $tvJson(['success' => false, 'message' => 'This travel record no longer exists.']);
        }
        $pdo->prepare("UPDATE travel_information SET travel_status = ? WHERE id = ?")->execute([$status, $id]);
        $tvAudit('update_travel_status', 'Travel record #' . $id . ' set to ' . $tiStatuses[$status][0]);

        // Keep the application status current: an approved participant who departs is now ongoing (Traveling).
        // The program is completed only after the post-program requirements are approved.
        if ($status === 'traveling' && $has('application_id')) {
            $pdo->prepare("UPDATE applications a INNER JOIN travel_information t ON t.application_id = a.id
                           SET a.status = 'traveling', a.updated_at = NOW()
                           WHERE t.id = ? AND a.status = 'approved'")->execute([$id]);
        }
        try {
            require_once __DIR__ . '/../config/notify.php';
            notifyTravelUpdate($pdo, $id, 'status');
        } catch (Throwable $e) { error_log('travel notify: ' . $e->getMessage()); }
        $tvJson(['success' => true, 'label' => $tiStatuses[$status][0]]);
    } catch (PDOException $e) {
        error_log('travel update failed: ' . $e->getMessage());
        $tvJson(['success' => false, 'message' => 'Database error. Please try again.']);
    }
}

/* =========================================================
   AJAX: MARK ARRIVED / UNDO
   Sir Kim: how to know the participant has arrived. The participant checks in on
   their Mobility & Travel page ("I have arrived"); the office can also record it here.
========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(($_POST['action'] ?? ''), ['arrived', 'not_arrived'], true)) {
    if (!hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {
        $tvJson(['success' => false, 'message' => 'Your session expired. Please refresh the page.']);
    }
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        $tvJson(['success' => false, 'message' => 'Invalid data.']);
    }
    adminCampusStop($pdo, 'travel_information', $id);
    try {
        $st = $pdo->prepare("SELECT * FROM travel_information WHERE id = ?");
        $st->execute([$id]);
        $trip = $st->fetch(PDO::FETCH_ASSOC);
        if (!$trip) {
            $tvJson(['success' => false, 'message' => 'This travel record no longer exists.']);
        }
        $tripStatus = strtolower(trim((string)($trip['travel_status'] ?? 'pending'))) ?: 'pending';
        if (!$has('arrival_confirmed_at')) {
            // first use on an older database (same column as database/migrations/migration_inbound_portal.sql)
            $pdo->exec("ALTER TABLE travel_information ADD COLUMN arrival_confirmed_at DATETIME NULL DEFAULT NULL");
            $tvCols['arrival_confirmed_at'] = true;
        }
        if ($_POST['action'] === 'arrived') {
            if (in_array($tripStatus, ['rejected', 'completed'], true)) {
                $tvJson(['success' => false, 'message' => 'This trip is ' . ($tripStatus === 'rejected' ? 'cancelled' : 'already completed') . '.']);
            }
            $pdo->prepare("UPDATE travel_information SET arrival_confirmed_at = COALESCE(arrival_confirmed_at, NOW())"
                        . ($has('travel_status') ? ", travel_status = IF(LOWER(COALESCE(travel_status,'')) IN ('', 'pending'), 'traveling', travel_status)" : '')
                        . " WHERE id = ?")->execute([$id]);
            // Arrived at the host institution = the program is ongoing
            if ($has('application_id') && !empty($trip['application_id'])) {
                $pdo->prepare("UPDATE applications SET status = 'traveling' WHERE id = ? AND LOWER(TRIM(status)) = 'approved'")
                    ->execute([(int)$trip['application_id']]);
            }
            $tvAudit('travel_arrived', 'Travel record #' . $id . ' marked as arrived');
            if (!empty($trip['user_id'])) {
                try {
                    require_once __DIR__ . '/../config/notify.php';
                    if (function_exists('notifyUser')) {
                        notifyUser($pdo, (int)$trip['user_id'], 'mobility', 'Arrival recorded',
                            'The Internationalization Office recorded your arrival. Have a great program!',
                            '?page=travel_information' . (!empty($trip['application_id']) ? '&id=' . (int)$trip['application_id'] : ''),
                            'travel_arrived:' . $id);
                    }
                } catch (Throwable $e) { error_log('travel arrival notify: ' . $e->getMessage()); }
            }
            $tvJson(['success' => true, 'message' => 'Marked as arrived.']);
        }
        $pdo->prepare("UPDATE travel_information SET arrival_confirmed_at = NULL WHERE id = ?")->execute([$id]);
        $tvAudit('travel_not_arrived', 'Arrival removed from travel record #' . $id);
        $tvJson(['success' => true, 'message' => 'Arrival removed.']);
    } catch (Throwable $e) {
        error_log('travel arrival failed: ' . $e->getMessage());
        $tvJson(['success' => false, 'message' => 'The arrival could not be saved. Please try again.']);
    }
}

/* =========================================================
   AJAX: ADD / EDIT TRAVEL DETAILS
========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_travel') {
    if (!hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {
        $tvJson(['success' => false, 'message' => 'Your session expired. Please refresh the page.']);
    }
    $id = (int)($_POST['id'] ?? 0);
    $userIdIn = 0;
    $appIdIn = 0;
    $errors = [];
    $values = [];

    if ($hasApps) {
        $appIdIn = (int)($_POST['application_id'] ?? 0);
        if ($appIdIn <= 0) {
            $errors['application_id'] = 'Choose an approved applicant.';
        } else {
            $u = $pdo->prepare("SELECT a.applicant_id FROM applications a JOIN users u ON u.id = a.applicant_id
                                WHERE a.id = ? AND " . sprintf($approvedSql, 'a'));
            $u->execute([$appIdIn]);
            $userIdIn = (int)$u->fetchColumn();
            if ($userIdIn <= 0) $errors['application_id'] = 'This application has not been approved, so travel can’t be added for it.';
        }
    } else {
        $userIdIn = (int)($_POST['user_id'] ?? 0);
        $u = $pdo->prepare("SELECT COUNT(*) FROM users WHERE id = ?");
        $u->execute([$userIdIn]);
        if ($userIdIn <= 0 || !(int)$u->fetchColumn()) $errors['application_id'] = 'Choose the participant.';
    }

    if ($id > 0) adminCampusStop($pdo, 'travel_information', $id);
    if ($userIdIn > 0) adminCampusStop($pdo, 'users', $userIdIn);

    foreach ($tvFields as $name => [$label, $type, $max]) {
        if (!$has($name)) continue;                       // column not added yet
        $v = trim((string)($_POST[$name] ?? ''));
        if ($v === '') { $values[$name] = null; continue; }
        if (mb_strlen($v) > $max) { $errors[$name] = $label . ' is too long.'; continue; }
        if ($type === 'date') {
            $d = DateTime::createFromFormat('!Y-m-d', $v);
            if (!$d || $d->format('Y-m-d') !== $v) { $errors[$name] = 'Enter a valid date.'; continue; }
        }
        if ($type === 'time') {
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $v)) { $errors[$name] = 'Enter a valid time.'; continue; }
            if (strlen($v) === 5) $v .= ':00';
        }
        if (in_array($name, ['flight_number', 'return_flight_number', 'booking_reference'], true)) $v = strtoupper($v);
        $values[$name] = $v;
    }

    if (empty($values['departure_date']) && !isset($errors['departure_date'])) {
        $errors['departure_date'] = 'Enter the departure date.';
    }
    if ($has('destination_country') && empty($values['destination_country']) && !isset($errors['destination_country'])) {
        $errors['destination_country'] = 'Enter the destination country.';
    }
    $dep = $values['departure_date'] ?? null;
    if ($dep && !empty($values['arrival_date']) && $values['arrival_date'] < $dep) {
        $errors['arrival_date'] = 'Arrival can’t be before departure.';
    }
    if ($dep && !empty($values['return_date']) && $values['return_date'] < $dep) {
        $errors['return_date'] = 'Return can’t be before departure.';
    }

    if ($errors) {
        $tvJson(['success' => false, 'message' => 'Please check the highlighted fields.', 'errors' => $errors]);
    }

    try {
        $values['user_id'] = $userIdIn;
        if ($has('application_id') && $appIdIn > 0) $values['application_id'] = $appIdIn;
        if ($has('applicant_name')) {
            $nm = $pdo->prepare("SELECT CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,'')) FROM users WHERE id = ?");
            $nm->execute([$userIdIn]);
            $values['applicant_name'] = trim((string)$nm->fetchColumn()) ?: null;
        }
        // One trip record per application: if the applicant already submitted their travel
        // details from the Mobility & Travel page, "Add" completes that record instead of making a second one.
        if ($id <= 0 && $has('application_id') && $appIdIn > 0) {
            $ex = $pdo->prepare("SELECT id FROM travel_information WHERE application_id = ? ORDER BY id DESC LIMIT 1");
            $ex->execute([$appIdIn]);
            $id = (int)$ex->fetchColumn();
        }
        $isNew = $id <= 0;
        if ($id > 0) {
            $chk = $pdo->prepare("SELECT COUNT(*) FROM travel_information WHERE id = ?");
            $chk->execute([$id]);
            if (!(int)$chk->fetchColumn()) {
                $tvJson(['success' => false, 'message' => 'This travel record no longer exists.']);
            }
            $set = [];
            foreach ($values as $k => $v) $set[] = "$k = :$k";
            if ($has('updated_at')) $set[] = 'updated_at = NOW()';
            $st = $pdo->prepare('UPDATE travel_information SET ' . implode(', ', $set) . ' WHERE id = :id');
            $values['id'] = $id;
            $st->execute($values);
            $tvAudit('update_travel_info', 'Updated travel details #' . $id);
        } else {
            $cols = array_keys($values);
            $marks = array_map(static function ($c) { return ':' . $c; }, $cols);
            if ($has('travel_status')) { $cols[] = 'travel_status'; $marks[] = "'pending'"; }
            // Details entered by the office itself need no review step
            if ($has('review_status')) { $cols[] = 'review_status'; $marks[] = "'approved'"; }
            if ($has('created_at'))    { $cols[] = 'created_at';    $marks[] = 'NOW()'; }
            $st = $pdo->prepare('INSERT INTO travel_information (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $marks) . ')');
            $st->execute($values);
            $id = (int)$pdo->lastInsertId();
            $tvAudit('add_travel_info', 'Added travel details #' . $id);
        }
        // Tell the participant: it shows on their Mobility & Travel page
        try {
            require_once __DIR__ . '/../config/notify.php';
            notifyTravelUpdate($pdo, $id, $isNew ? 'created' : 'updated');
        } catch (Throwable $e) { error_log('travel notify: ' . $e->getMessage()); }
        $tvJson(['success' => true, 'id' => $id]);
    } catch (PDOException $e) {
        error_log('travel save failed: ' . $e->getMessage());
        $tvJson(['success' => false, 'message' => 'Database error. Please try again.']);
    }
}

/* =========================================================
   AJAX: REVIEW the travel requirements the participant submitted
   (approve / incomplete with feedback). Needs the client-feedback migration.
========================================================= */
require_once __DIR__ . '/../config/travel.php';
$reviewOn = travelReviewReady($pdo);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'review') {
    if (!hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {
        $tvJson(['success' => false, 'message' => 'Your session expired. Please refresh the page.']);
    }
    $id       = (int)($_POST['id'] ?? 0);
    $decision = (string)($_POST['decision'] ?? '');
    $remark   = mb_substr(trim((string)($_POST['remark'] ?? '')), 0, 500);
    if ($id <= 0 || !in_array($decision, ['approved', 'incomplete'], true) || !$reviewOn) {
        $tvJson(['success' => false, 'message' => 'Invalid data.']);
    }
    adminCampusStop($pdo, 'travel_information', $id);
    if ($decision === 'incomplete' && $remark === '') $remark = 'Incomplete – please comply.';
    try {
        $pdo->prepare("UPDATE travel_information SET review_status = ?, review_remark = ?, reviewed_at = NOW() WHERE id = ?")
            ->execute([$decision, $decision === 'incomplete' ? $remark : null, $id]);
        $tvAudit('review_travel', 'Travel record #' . $id . ' ' . ($decision === 'approved' ? 'approved' : 'marked incomplete'));
        $st = $pdo->prepare("SELECT user_id" . ($has('application_id') ? ', application_id' : ', NULL AS application_id') . " FROM travel_information WHERE id = ?");
        $st->execute([$id]);
        if (($t = $st->fetch(PDO::FETCH_ASSOC)) && !empty($t['user_id'])) {
            require_once __DIR__ . '/../config/notify.php';
            $link = '?page=travel_information' . (!empty($t['application_id']) ? '&id=' . (int)$t['application_id'] : '') . '#travel-info';
            notifyUser($pdo, (int)$t['user_id'], 'mobility',
                $decision === 'approved' ? 'Travel Requirements Approved' : 'Travel Requirements Incomplete',
                $decision === 'approved' ? 'Your travel details and travel document were approved.' : 'Your travel requirements need changes: ' . $remark,
                $link);
        }
        $tvJson(['success' => true]);
    } catch (Throwable $e) {
        error_log('travel review failed: ' . $e->getMessage());
        $tvJson(['success' => false, 'message' => 'Database error. Please try again.']);
    }
}

/* =========================================================
   FILTERS (?page= belongs to the dashboard, so paging uses ?p=)
========================================================= */
$search       = trim((string)($_GET['search'] ?? ''));
$statusFilter = (string)($_GET['status'] ?? '');
if (!isset($tiStatuses[$statusFilter])) $statusFilter = '';
$progFilter = $hasApps ? max(0, (int)($_GET['prog'] ?? 0)) : 0;
/* Arrival: yes = arrival confirmed, no = trip still active but no arrival yet */
$hasArrival = $has('arrival_confirmed_at');
$arrFilter  = (string)($_GET['arrival'] ?? '');
if (!in_array($arrFilter, ['yes', 'no'], true) || !$hasArrival) $arrFilter = '';
$perPage = 25;
$pageNo  = max(1, (int)($_GET['p'] ?? 1));

$statusSql = $has('travel_status') ? "LOWER(COALESCE(NULLIF(t.travel_status,''),'pending'))" : "'pending'";
$from = " FROM travel_information t LEFT JOIN users u ON t.user_id = u.id ";
$progCols = ", NULL AS program_id, NULL AS program_name, NULL AS program_country, NULL AS program_partner, NULL AS app_id, NULL AS program_start, NULL AS program_end, NULL AS app_mobility_type, NULL AS app_term";
if ($hasApps) {
    // The trip's own application, or else the person's latest approved application
    $latestApp = "(SELECT MAX(a2.id) FROM applications a2 WHERE a2.applicant_id = t.user_id AND " . sprintf($approvedSql, 'a2') . ")";
    $from .= " LEFT JOIN applications a ON a.id = " . ($has('application_id') ? "COALESCE(t.application_id, $latestApp)" : $latestApp)
           . " LEFT JOIN programs p ON p.id = a.program_id ";
    if ($hasGeo) {
        $from .= " LEFT JOIN countries c ON c.id = p.country_id LEFT JOIN partners pr ON pr.id = p.partner_id ";
    }
    $progCols = ", p.id AS program_id, p.program_name, " . ($hasGeo ? "c.country_name AS program_country, pr.institution_name AS program_partner" : "NULL AS program_country, NULL AS program_partner") . ", a.id AS app_id, " . $progDateCols
              . ", a.mobility_type AS app_mobility_type, TRIM(CONCAT(COALESCE(a.semester,''),' ',COALESCE(a.school_year,''))) AS app_term";
}

$ownCampus = '1 = 1' . adminCampusSql('t.user_id');   // a coordinator sees only their campus
$where = [$ownCampus];
$params = [];
if ($search !== '') {
    $or = ["CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,'')) LIKE ?"];
    if ($has('applicant_name')) $or[] = 't.applicant_name LIKE ?';
    if ($hasApps) $or[] = 'p.program_name LIKE ?';
    foreach (['flight_number', 'departure_airport', 'arrival_airport', 'destination_country', 'destination_city', 'host_institution', 'airline'] as $c) {
        if ($has($c)) $or[] = "t.$c LIKE ?";
    }
    $where[] = '(' . implode(' OR ', $or) . ')';
    $params = array_merge($params, array_fill(0, count($or), '%' . $search . '%'));
}
if ($statusFilter !== '') {
    $where[] = "$statusSql = ?";
    $params[] = $statusFilter;
}
if ($progFilter > 0) {
    $where[] = 'p.id = ?';
    $params[] = $progFilter;
}
if ($arrFilter === 'yes') {
    $where[] = 't.arrival_confirmed_at IS NOT NULL';
} elseif ($arrFilter === 'no') {
    $where[] = "t.arrival_confirmed_at IS NULL AND $statusSql IN ('pending', 'traveling')";
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

/* =========================================================
   FETCH DATA
========================================================= */
$travel = [];
$upcoming = [];
$participants = [];
$programs = [];
$stats = ['total' => 0, 'pending' => 0, 'traveling' => 0, 'completed' => 0, 'rejected' => 0, 'arrived' => 0];
$totalRecords = 0;
$loadError = '';
$todayStr = date('Y-m-d');
try {
    $statsSql = $has('travel_status')
        ? "SELECT $statusSql AS s, COUNT(*) AS n $from WHERE $ownCampus GROUP BY $statusSql"
        : "SELECT 'pending' AS s, COUNT(*) AS n FROM travel_information t WHERE $ownCampus";
    foreach ($pdo->query($statsSql) as $r) {
        $stats['total'] += (int)$r['n'];
        if (isset($stats[$r['s']])) $stats[$r['s']] += (int)$r['n'];
    }
    if ($hasArrival) {
        $stats['arrived'] = (int)$pdo->query("SELECT COUNT(*) FROM travel_information t WHERE t.arrival_confirmed_at IS NOT NULL AND $ownCampus")->fetchColumn();
    }

    $st = $pdo->prepare("SELECT COUNT(*) $from $whereSql");
    $st->execute($params);
    $totalRecords = (int)$st->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRecords / $perPage));
    $pageNo = min($pageNo, $totalPages);

    $st = $pdo->prepare("SELECT t.*, u.first_name, u.last_name, u.email AS user_email $progCols
                         $from $whereSql
                         ORDER BY t.created_at DESC, t.id DESC
                         LIMIT " . (int)$perPage . " OFFSET " . (int)(($pageNo - 1) * $perPage));
    $st->execute($params);
    $travel = $st->fetchAll(PDO::FETCH_ASSOC);

    // Next departures (pending trips in the next 30 days)
    $st = $pdo->prepare("SELECT t.*, u.first_name, u.last_name, u.email AS user_email $progCols
                         $from WHERE $ownCampus AND $statusSql = 'pending' AND t.departure_date >= ? AND t.departure_date <= ?
                         ORDER BY t.departure_date ASC, t.departure_time ASC LIMIT 6");
    $st->execute([$todayStr, date('Y-m-d', strtotime('+30 days'))]);
    $upcoming = $st->fetchAll(PDO::FETCH_ASSOC);

    // Who can be picked in the form: approved applicants only, with their program
    $programs = [];
    if ($hasApps) {
        $st = $pdo->query("SELECT a.id AS app_id, a.applicant_id, u.first_name, u.last_name, u.email,
                                  p.id AS program_id, p.program_name, " . $progDateCols
                          . ($hasGeo ? ", c.country_name, pr.institution_name" : ", NULL AS country_name, NULL AS institution_name") . "
                           FROM applications a
                           JOIN users u ON u.id = a.applicant_id
                           LEFT JOIN programs p ON p.id = a.program_id"
                          . ($hasGeo ? " LEFT JOIN countries c ON c.id = p.country_id LEFT JOIN partners pr ON pr.id = p.partner_id" : "") . "
                           WHERE " . sprintf($approvedSql, 'a') . adminCampusSql('a.applicant_id') . "
                           ORDER BY p.program_name, u.last_name, u.first_name");
        $participants = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($participants as $ap) {
            if (!empty($ap['program_id'])) $programs[(int)$ap['program_id']] = (string)$ap['program_name'];
        }
        asort($programs, SORT_NATURAL | SORT_FLAG_CASE);
    } else {
        $participants = $pdo->query("SELECT NULL AS app_id, id AS applicant_id, first_name, last_name, email, NULL AS program_id,
                                            NULL AS program_name, NULL AS country_name, NULL AS institution_name,
                                            NULL AS program_start, NULL AS program_end
                                     FROM users WHERE 1 = 1" . adminCampusSql('id') . " ORDER BY last_name, first_name LIMIT 2000")->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    error_log('travel list failed: ' . $e->getMessage());
    $loadError = 'Travel records could not be loaded. Please refresh the page.';
}
$totalPages = max(1, (int)ceil($totalRecords / $perPage));
$needsSql = !$has('destination_country') || !$has('travel_status');
$hasStatus = $has('travel_status');

/** "Dec 12, 2026 · 8:30 AM" from separate date and time columns */
$tiWhen = static function ($date, $time): string {
    $date = trim((string)$date);
    $time = trim((string)$time);
    if ($date === '' || $date === '0000-00-00') return $time !== '' ? date('g:i A', strtotime($time) ?: 0) : '';
    $ts = strtotime($date . ($time !== '' ? ' ' . $time : ''));
    if (!$ts) return trim($date . ' ' . $time);
    return date('M j, Y', $ts) . ($time !== '' ? ' · ' . date('g:i A', $ts) : '');
};
/** Program period: "Jan 5 – Feb 20, 2027", "Dec 1, 2026 – Jan 15, 2027", "Starts Jan 5, 2027", or "" */
$tvRange = static function ($start, $end): string {
    $ok = static function ($d): ?int {
        $d = trim((string)$d);
        if ($d === '' || $d === '0000-00-00') return null;
        $ts = strtotime($d);
        return $ts ?: null;
    };
    $s = $ok($start);
    $e = $ok($end);
    if ($s && $e) {
        if (date('Y-m-d', $s) === date('Y-m-d', $e)) return date('M j, Y', $s);
        return (date('Y', $s) === date('Y', $e) ? date('M j', $s) : date('M j, Y', $s)) . ' – ' . date('M j, Y', $e);
    }
    if ($s) return 'Starts ' . date('M j, Y', $s);
    if ($e) return 'Ends ' . date('M j, Y', $e);
    return '';
};
/** Days from today to a date (null if no date) */
$tvDays = static function ($date): ?int {
    $date = trim((string)$date);
    if ($date === '' || $date === '0000-00-00' || !strtotime($date)) return null;
    return (int)round((strtotime($date) - strtotime(date('Y-m-d'))) / 86400);
};
/** Short countdown text for a row */
$tvCountdown = static function (array $t, string $status) use ($tvDays): array {
    if ($status === 'pending') {
        $d = $tvDays($t['departure_date'] ?? '');
        if ($d === null) return ['', ''];
        if ($d < 0)  return ['Departure date passed', 'late'];
        if ($d === 0) return ['Departs today', 'soon'];
        if ($d === 1) return ['Departs tomorrow', 'soon'];
        return ['Departs in ' . $d . ' days', $d <= 7 ? 'soon' : ''];
    }
    if ($status === 'traveling') {
        $d = $tvDays($t['return_date'] ?? '');
        if ($d === null) return ['Abroad now', 'away'];
        if ($d < 0)  return ['Return date passed', 'late'];
        if ($d === 0) return ['Returns today', 'away'];
        return ['Returns in ' . $d . ' day' . ($d === 1 ? '' : 's'), 'away'];
    }
    return ['', ''];
};
/** Arrival state: [key, label]. arrived = confirmed; unconfirmed = arrival date passed, nobody confirmed */
$tvArrival = static function (array $t, string $status) use ($tvDays): array {
    if (!empty($t['arrival_confirmed_at']) && ($ts = strtotime((string)$t['arrival_confirmed_at']))) {
        return ['arrived', 'Arrived ' . date('M j', $ts)];
    }
    if (!in_array($status, ['pending', 'traveling'], true)) return ['', ''];
    $d = $tvDays(($t['arrival_date'] ?? '') ?: ($t['departure_date'] ?? ''));
    if ($d !== null && $d < 0) return ['unconfirmed', 'Arrival not confirmed'];
    return ['', ''];
};
$tvName = static function (array $t): string {
    $n = trim(($t['first_name'] ?? '') . ' ' . ($t['last_name'] ?? ''));
    if ($n === '') $n = trim((string)($t['applicant_name'] ?? ''));
    return $n !== '' ? $n : 'Unknown participant';
};
$tvInitials = static function (string $name): string {
    $ini = '';
    foreach (preg_split('/\s+/', $name) as $w) { if ($w !== '') $ini .= mb_strtoupper(mb_substr($w, 0, 1)); if (mb_strlen($ini) === 2) break; }
    return $ini !== '' ? $ini : '?';
};
$tvPlace = static function (array $t): string {
    $country = trim((string)($t['destination_country'] ?? '')) ?: trim((string)($t['program_country'] ?? ''));
    return implode(', ', array_filter([trim((string)($t['destination_city'] ?? '')), $country]));
};
/* Details used by the windows (one per trip) */
$tvDetail = static function (array $t) use ($tiStatuses, $tiWhen, $tvName, $tvPlace, $tvFields, $tvRange, $reviewOn): array {
    $status = strtolower(trim((string)($t['travel_status'] ?? '')));
    if (!isset($tiStatuses[$status])) $status = 'pending';
    $raw = ['application_id' => (string)($t['app_id'] ?? ''), 'user_id' => (string)($t['user_id'] ?? '')];
    foreach ($tvFields as $f => $def) {
        $v = (string)($t[$f] ?? '');
        if ($def[1] === 'time' && $v !== '') $v = substr($v, 0, 5);
        if ($def[1] === 'date' && $v === '0000-00-00') $v = '';
        $raw[$f] = $v;
    }
    return [
        'id' => (int)$t['id'], 'name' => $tvName($t), 'email' => (string)($t['user_email'] ?? ''),
        'place' => $tvPlace($t), 'host' => (string)(($t['host_institution'] ?? '') ?: ($t['program_partner'] ?? '')),
        'program' => (string)($t['program_name'] ?? ''),
        'progDates' => $tvRange($t['program_start'] ?? '', $t['program_end'] ?? ''),
        'flight' => (string)($t['flight_number'] ?? ''), 'airline' => (string)($t['airline'] ?? ''),
        'booking' => (string)($t['booking_reference'] ?? ''),
        'from' => (string)($t['departure_airport'] ?? ''), 'dep' => $tiWhen($t['departure_date'] ?? '', $t['departure_time'] ?? ''),
        'to' => (string)($t['arrival_airport'] ?? ''), 'arr' => $tiWhen($t['arrival_date'] ?? '', $t['arrival_time'] ?? ''),
        'retFlight' => (string)($t['return_flight_number'] ?? ''), 'ret' => $tiWhen($t['return_date'] ?? '', $t['return_time'] ?? ''),
        'status' => $status, 'label' => $tiStatuses[$status][0],
        'notes' => (string)($t['remarks'] ?? ''),
        // From the participant's Mobility & Travel page
        'mobility' => (string)($t['app_mobility_type'] ?? ''), 'term' => (string)($t['app_term'] ?? ''),
        'source' => !empty($t['submitted_by_applicant']) ? 'Submitted by the participant' : 'Entered by the office',
        'review' => $reviewOn ? travelReviewState($t)[1] : '', 'reviewNote' => (string)($t['review_remark'] ?? ''),
        'doc' => !empty($t['itinerary_path']) ? 'admin_open_file.php?path=' . rawurlencode((string)$t['itinerary_path']) : '',
        'arrivedAt' => !empty($t['arrival_confirmed_at']) && strtotime((string)$t['arrival_confirmed_at']) ? date('M j, Y · g:i A', strtotime((string)$t['arrival_confirmed_at'])) : '',
        'arrivalNote' => (string)($t['arrival_note'] ?? ''),
        'added' => !empty($t['created_at']) && strtotime((string)$t['created_at']) ? date('M j, Y', strtotime((string)$t['created_at'])) : '',
        'raw' => $raw,
    ];
};
$tvAttr = static function (array $d): string { return (string)json_encode($d, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP); };

/** Link to this list with some filters changed (keeps ?page= for the dashboard) */
$tiUrl = static function (array $changes): string {
    $qs = array_merge($_GET, $changes);
    foreach ($qs as $k => $v) if ($v === '' || $v === null) unset($qs[$k]);
    return '?' . http_build_query($qs);
};
?>

<link rel="stylesheet" href="../asset/css/admin/admin_travel_information.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/admin_travel_information.css') ?>">

<div class="content tv-page apps-page">
    <?= adminBanner(adminCount($stats['total'] ?? 0, 'trip'), ['Travel', 'information'], 'Where each participant goes and when they fly.') ?>

    <?php if ($loadError): ?>
        <div class="tv-error" role="alert"><i class="fa-solid fa-circle-exclamation"></i> <?= h($loadError) ?></div>
    <?php elseif ($needsSql): ?>
        <div class="tv-error is-warn" role="status"><i class="fa-solid fa-database"></i> <span>Travel status, destination, airline and return-flight fields are not in the database yet. Run <b>database/migrations/migration_travel_information_columns.sql</b> in phpMyAdmin to turn them on.</span></div>
    <?php endif; ?>


    <?php if ($upcoming): ?>
    <section class="tv-up" aria-label="Upcoming departures">
        <div class="tv-up-head"><i class="fa-solid fa-plane-departure"></i> Upcoming departures <span>Next 30 days</span></div>
        <div class="tv-up-list">
            <?php foreach ($upcoming as $t):
                $d = $tvDetail($t); $ts = strtotime((string)$t['departure_date']); [$cd] = $tvCountdown($t, 'pending'); ?>
                <button type="button" class="tv-up-card" onclick='tvView(<?= $tvAttr($d) ?>)'>
                    <span class="tv-up-date"><small><?= h(date('M', $ts)) ?></small><b><?= h(date('j', $ts)) ?></b></span>
                    <span>
                        <strong><?= h($d['name']) ?></strong>
                        <?php if ($d['program'] !== ''): ?><em class="prog"><?= h($d['program']) ?></em><?php endif; ?>
                        <?php if ($d['progDates'] !== ''): ?><em class="dates"><i class="fa-solid fa-calendar-days" aria-hidden="true"></i> Program <?= h($d['progDates']) ?></em><?php endif; ?>
                        <em><?= h($d['place'] ?: ($d['to'] ?: 'Destination not set')) ?><?= !empty($t['departure_time']) ? ' · ' . h(date('g:i A', (int)strtotime((string)$t['departure_time']))) : '' ?></em>
                        <i class="tag"><?= h($cd) ?></i>
                    </span>
                </button>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <div class="apps-toolbar">
        <div class="search-wrap">
            <i class="fa fa-search"></i>
            <input type="search" name="search" form="tvFilter" value="<?= h($search) ?>" placeholder="Search participant / program / country / flight" aria-label="Search">
        </div>
        <div class="apps-tabs" aria-label="Trip status">
            <a class="<?= $statusFilter === '' && $arrFilter === '' ? 'active' : '' ?>" href="<?= h($tiUrl(['status' => '', 'arrival' => '', 'p' => ''])) ?>">All<?php if ((int)$stats['total']): ?><span class="tab-count"><?= (int)$stats['total'] ?></span><?php endif; ?></a>
            <?php foreach ($tiStatuses as $key => [$label, $icon]): ?>
                <a class="<?= $statusFilter === $key ? 'active' : '' ?>" href="<?= h($tiUrl(['status' => $key, 'arrival' => '', 'p' => ''])) ?>"><?= h($label) ?><?php if ((int)$stats[$key]): ?><span class="tab-count"><?= (int)$stats[$key] ?></span><?php endif; ?></a>
            <?php endforeach; ?>
            <a class="<?= $arrFilter === 'yes' ? 'active' : '' ?>" href="<?= h($tiUrl(['arrival' => 'yes', 'status' => '', 'p' => ''])) ?>" title="Participant checked in, or the office marked the arrival">Arrived<?php if ((int)$stats['arrived']): ?><span class="tab-count"><?= (int)$stats['arrived'] ?></span><?php endif; ?></a>
        </div>
    </div>

    <form class="apps-filter" method="get" id="tvFilter">
        <?php foreach ($_GET as $k => $v): if (in_array($k, ['search', 'status', 'prog', 'arrival', 'p'], true) || !is_scalar($v)) continue; ?>
            <input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>">
        <?php endforeach; ?>
        <?php if (!isset($_GET['page'])): ?><input type="hidden" name="page" value="travel_information"><?php endif; ?>
        <select name="status"  aria-label="Status" onchange="this.form.submit()">
            <option value="">All statuses</option>
            <?php foreach ($tiStatuses as $key => [$label]): ?>
                <option value="<?= h($key) ?>"<?= $statusFilter === $key ? ' selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
        </select>
        <?php if ($hasApps): ?>
        <select name="prog" class="tv-prog" aria-label="Program" onchange="this.form.submit()">
            <option value="">All programs</option>
            <?php foreach ($programs as $pid => $pname): ?>
                <option value="<?= (int)$pid ?>"<?= $progFilter === (int)$pid ? ' selected' : '' ?>><?= h($pname) ?></option>
            <?php endforeach; ?>
        </select>
        <?php endif; ?>
        <?php if ($hasArrival): ?>
        <select name="arrival"  aria-label="Arrival" onchange="this.form.submit()">
            <option value="">All arrivals</option>
            <option value="yes"<?= $arrFilter === 'yes' ? ' selected' : '' ?>>Arrived</option>
            <option value="no"<?= $arrFilter === 'no' ? ' selected' : '' ?>>Not yet arrived</option>
        </select>
        <?php endif; ?>
        <button type="submit" class="apps-btn"><i class="fa fa-filter"></i> Filter</button>
        <?php if ($search !== '' || $statusFilter !== '' || $progFilter > 0 || $arrFilter !== ''): ?>
            <a class="apps-btn is-light" href="<?= h($tiUrl(['search' => '', 'status' => '', 'prog' => '', 'arrival' => '', 'p' => ''])) ?>"><i class="fa fa-rotate-left"></i> Reset</a>
        <?php endif; ?>
        <button type="button" class="apps-btn" onclick="tvForm(null)"><i class="fa fa-plus"></i> Add travel info</button>
    </form>

    <div class="tv-card">

        <?php if ($travel): ?>
        <div class="tv-table-wrap">
            <table class="tv-table">
                <thead>
                    <tr>
                        <th>Participant</th>
                        <th class="is-more">Destination</th>
                        <th class="is-more">Flight</th>
                        <th>Departure &amp; arrival</th>
                        <th>Status</th>
                        <th class="is-more">Update</th>
                        <th style="width:1%">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($travel as $t):
                    $d = $tvDetail($t);
                    $status = $d['status'];
                    [$cdText, $cdClass] = $tvCountdown($t, $status);
                    [$arrKey, $arrLabel] = $tvArrival($t, $status);
                    $json = $tvAttr($d);
                ?>
                    <tr>
                        <td>
                            <div class="tv-person">
                                <span class="tv-avatar"><?= h($tvInitials($d['name'])) ?></span>
                                <div>
                                    <b><?= h($d['name']) ?></b>
                                    <?php if ($d['program'] !== ''): ?><span class="tv-prog-tag"><i class="fa-solid fa-school"></i><?= h($d['program']) ?></span><?php elseif ($d['email'] !== ''): ?><small><?= h($d['email']) ?></small><?php endif; ?>
                                    <?php if ($d['progDates'] !== ''): ?><span class="tv-prog-dates" title="Program start and end"><i class="fa-solid fa-calendar-days" aria-hidden="true"></i><?= h($d['progDates']) ?></span><?php endif; ?>
                                </div>
                            </div>
                        </td>
                        <td>
                            <div class="tv-dest">
                                <?php if ($d['place'] !== ''): ?>
                                    <b><i class="fa-solid fa-location-dot"></i><?= h($d['place']) ?></b>
                                    <?php if ($d['host'] !== ''): ?><small><?= h($d['host']) ?></small><?php endif; ?>
                                <?php elseif ($d['to'] !== ''): ?>
                                    <b><i class="fa-solid fa-location-dot"></i><?= h($d['to']) ?></b>
                                <?php else: ?><span class="tv-none">Not set</span><?php endif; ?>
                            </div>
                        </td>
                        <td>
                            <?php if ($d['flight'] !== ''): ?><span class="tv-flight"><i class="fa-solid fa-plane-up"></i><?= h($d['flight']) ?></span>
                            <?php else: ?><span class="tv-none">Not set</span><?php endif; ?>
                            <?php if ($d['airline'] !== ''): ?><span class="tv-airline"><?= h($d['airline']) ?></span><?php endif; ?>
                        </td>
                        <td>
                            <div class="tv-route">
                                <div class="tv-leg"><b><?= h($d['from'] ?: '—') ?></b><small><?= h($d['dep'] ?: 'Date not set') ?></small></div>
                                <span class="tv-path" aria-hidden="true"><i class="fa-solid fa-plane"></i></span>
                                <div class="tv-leg"><b><?= h($d['to'] ?: '—') ?></b><small><?= h($d['arr'] ?: 'Date not set') ?></small></div>
                            </div>
                            <?php if ($d['ret'] !== ''): ?>
                                <div class="tv-return"><i class="fa-solid fa-plane-arrival"></i> Return <?= h($d['ret']) ?><?= $d['retFlight'] !== '' ? ' · ' . h($d['retFlight']) : '' ?></div>
                            <?php endif; ?>
                            <?php if ($cdText !== ''): ?><span class="tv-tag <?= h($cdClass) ?>"><?= h($cdText) ?></span><?php endif; ?>
                        </td>
                        <td>
                            <span class="tv-badge is-<?= h($status) ?>"><?= h($d['label']) ?></span>
                            <?php if ($reviewOn):
                                [$rvKey, $rvLabel] = travelReviewState($t); ?>
                                <span class="tv-review is-<?= h($rvKey) ?>" title="<?= h((string)($t['review_remark'] ?? '')) ?>"><?= h($rvKey === 'approved' ? 'Requirements approved' : ($rvKey === 'incomplete' ? 'Incomplete' : 'For review')) ?></span>
                            <?php endif; ?>
                            <?php if ($arrKey !== ''): ?>
                                <span class="tv-arr is-<?= h($arrKey) ?>"<?= $arrKey === 'arrived' ? ' title="' . h('Confirmed ' . $d['arrivedAt'] . ($d['arrivalNote'] !== '' ? ' — ' . $d['arrivalNote'] : '')) . '"' : ' title="The arrival date has passed. Follow up, or mark the arrival."' ?>><?= h($arrLabel) ?></span>
                                <?php if ($arrKey === 'arrived'): ?><button type="button" class="tv-icon back" title="Undo arrival" aria-label="Undo arrival" onclick='tvArrive(<?= $json ?>, false)'><i class="fa-solid fa-rotate-left" aria-hidden="true"></i></button><?php endif; ?>
                            <?php endif; ?>
                            <?php if (!empty($t['itinerary_path'])): ?>
                                <a class="tv-doc" href="admin_open_file.php?path=<?= rawurlencode((string)$t['itinerary_path']) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-file-lines"></i> Travel document</a>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="tv-actions tv-update">
                                <?php if ($reviewOn && strtolower((string)($t['review_status'] ?? 'pending')) !== 'approved'): ?>
                                    <button type="button" class="tv-icon done" title="Approve travel requirements" aria-label="Approve travel requirements" onclick="tvReview(<?= (int)$t['id'] ?>, 'approved')"><i class="fa-solid fa-file-circle-check"></i></button>
                                    <button type="button" class="tv-icon cancel" title="Mark incomplete (send feedback)" aria-label="Mark travel requirements incomplete" onclick="tvReview(<?= (int)$t['id'] ?>, 'incomplete')"><i class="fa-solid fa-file-circle-exclamation"></i></button>
                                <?php endif; ?>
                                <?php if ($arrKey !== 'arrived' && in_array($status, ['pending', 'traveling'], true)): ?>
                                    <button type="button" class="tv-icon arrive" title="Mark as arrived" aria-label="Mark as arrived" onclick='tvArrive(<?= $json ?>, true)'><i class="fa-solid fa-location-dot"></i></button>
                                <?php endif; ?>
                                <?php if ($hasStatus && $status === 'pending'): ?>
                                    <button type="button" class="tv-icon go" title="Mark as traveling" aria-label="Mark as traveling" onclick='tvAsk(<?= $json ?>, "traveling")'><i class="fa-solid fa-plane-departure"></i></button>
                                <?php endif; ?>
                                <?php if (!$hasStatus): ?>
                                <?php elseif ($status === 'pending' || $status === 'traveling'): ?>
                                    <button type="button" class="tv-icon done" title="Mark as completed" aria-label="Mark as completed" onclick='tvAsk(<?= $json ?>, "completed")'><i class="fa-solid fa-circle-check"></i></button>
                                    <button type="button" class="tv-icon cancel" title="Cancel trip" aria-label="Cancel trip" onclick='tvAsk(<?= $json ?>, "rejected")'><i class="fa-solid fa-circle-xmark"></i></button>
                                <?php else: ?>
                                    <button type="button" class="tv-icon back" title="Move back to pending" aria-label="Move back to pending" onclick='tvAsk(<?= $json ?>, "pending")'><i class="fa-solid fa-rotate-left"></i></button>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td>
                            <div class="tv-actions">
                                <button type="button" class="tv-icon view" title="View details" aria-label="View details" onclick='tvView(<?= $json ?>)'><i class="fa-solid fa-eye"></i></button>
                                <button type="button" class="tv-icon edit" title="Edit travel info" aria-label="Edit travel info" onclick='tvForm(<?= $json ?>)'><i class="fa-solid fa-pen"></i></button>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
            <div class="tv-empty">
                <i class="fa-solid fa-<?= ($search !== '' || $statusFilter !== '' || $progFilter > 0 || $arrFilter !== '') ? 'magnifying-glass' : 'plane-slash' ?>"></i>
                <h3><?= ($search !== '' || $statusFilter !== '' || $progFilter > 0 || $arrFilter !== '') ? 'No trips match your filters' : 'No travel records yet' ?></h3>
                <p><?= ($search !== '' || $statusFilter !== '' || $progFilter > 0 || $arrFilter !== '') ? 'Try another search word or status.' : 'Click “Add travel info” to record where a participant is going and when they fly.' ?></p>
            </div>
        <?php endif; ?>

        <div class="tv-foot">
            <span>
                <?php if ($totalRecords):
                    $fromN = ($pageNo - 1) * $perPage + 1; $toN = min($pageNo * $perPage, $totalRecords); ?>
                    Showing <?= $fromN ?>–<?= $toN ?> of <?= $totalRecords ?> trip<?= $totalRecords === 1 ? '' : 's' ?>
                <?php else: ?>No trips<?php endif; ?>
            </span>
            <?php if ($totalPages > 1): ?>
            <nav class="tv-pages" aria-label="Pages">
                <?php if ($pageNo > 1): ?><a href="<?= h($tiUrl(['p' => $pageNo - 1])) ?>" aria-label="Previous page">&lsaquo;</a><?php else: ?><span class="disabled">&lsaquo;</span><?php endif; ?>
                <?php
                $shown = array_unique(array_filter([1, $pageNo - 1, $pageNo, $pageNo + 1, $totalPages], static function ($n) use ($totalPages) { return $n >= 1 && $n <= $totalPages; }));
                sort($shown); $prev = 0;
                foreach ($shown as $n):
                    if ($n - $prev > 1): ?><span class="gap">…</span><?php endif;
                    if ($n === $pageNo): ?><span class="active" aria-current="page"><?= $n ?></span><?php else: ?><a href="<?= h($tiUrl(['p' => $n])) ?>"><?= $n ?></a><?php endif;
                    $prev = $n;
                endforeach; ?>
                <?php if ($pageNo < $totalPages): ?><a href="<?= h($tiUrl(['p' => $pageNo + 1])) ?>" aria-label="Next page">&rsaquo;</a><?php else: ?><span class="disabled">&rsaquo;</span><?php endif; ?>
            </nav>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Details window -->
<div class="tv-overlay" id="tvViewWin">
    <div class="tv-modal" role="dialog" aria-modal="true" aria-labelledby="tvvName">
        <div class="tv-mhead">
            <span class="tv-avatar" id="tvvAvatar"></span>
            <div><h3 id="tvvName"></h3><p id="tvvEmail"></p></div>
            <button type="button" class="tv-x" data-close aria-label="Close">&times;</button>
        </div>
        <div class="tv-mbody">
            <div class="tv-ticket">
                <div><small>From</small><b id="tvvFrom"></b><span id="tvvDep"></span></div>
                <i class="fa-solid fa-plane"></i>
                <div class="to"><small>To</small><b id="tvvTo"></b><span id="tvvArr"></span></div>
                <div class="tv-ticket-dest" id="tvvDest"><i class="fa-solid fa-location-dot"></i><span></span></div>
            </div>
            <div class="tv-facts" id="tvvFacts"></div>
        </div>
        <div class="tv-mfoot">
            <button type="button" class="tv-btn" id="tvvEdit"><i class="fa-solid fa-pen"></i> Edit</button>
            <button type="button" class="tv-btn is-primary" data-close>Close</button>
        </div>
    </div>
</div>

<!-- Add / edit window -->
<div class="tv-overlay" id="tvFormWin">
    <form class="tv-modal is-wide" id="tvFormEl" role="dialog" aria-modal="true" aria-labelledby="tvfTitle" novalidate>
        <div class="tv-mhead">
            <div><h3 id="tvfTitle">Add travel info</h3><p>Fields marked <span style="color:#dc2626">*</span> are required.</p></div>
            <button type="button" class="tv-x" data-close aria-label="Close">&times;</button>
        </div>
        <div class="tv-mbody">
            <input type="hidden" name="id" value="0">
            <?php if ($needsSql): ?><p class="tv-hint">Only the flight fields can be saved until <b>database/migrations/migration_travel_information_columns.sql</b> is run.</p><?php endif; ?>

            <fieldset class="tv-fs">
                <legend><i class="fa-solid fa-location-dot"></i> Participant &amp; destination</legend>
                <div class="tv-grid">
                    <div class="tv-f span-3" data-f="application_id">
                        <label for="tvf_user"><?= $hasApps ? 'Approved applicant &amp; program' : 'Participant' ?> <em>*</em></label>
                        <select id="tvf_user" name="<?= $hasApps ? 'application_id' : 'user_id' ?>" required>
                            <option value=""><?= $participants ? 'Choose an approved applicant…' : 'No approved applicants yet' ?></option>
                            <?php
                            $lastProg = null;
                            foreach ($participants as $u):
                                $nm = trim(($u['last_name'] ?? '') . ', ' . ($u['first_name'] ?? ''), ', ');
                                $prog = (string)($u['program_name'] ?? '');
                                if ($hasApps && $prog !== $lastProg):
                                    if ($lastProg !== null) echo '</optgroup>';
                                    echo '<optgroup label="' . h($prog !== '' ? $prog : 'No program') . '">';
                                    $lastProg = $prog;
                                endif; ?>
                                <option value="<?= (int)($hasApps ? $u['app_id'] : $u['applicant_id']) ?>"
                                        data-country="<?= h($u['country_name'] ?? '') ?>" data-host="<?= h($u['institution_name'] ?? '') ?>" data-program="<?= h($prog) ?>"
                                        data-dates="<?= h($tvRange($u['program_start'] ?? '', $u['program_end'] ?? '')) ?>"><?= h(($nm !== '' ? $nm : 'User #' . $u['applicant_id']) . (!empty($u['email']) ? ' — ' . $u['email'] : '')) ?></option>
                            <?php endforeach;
                            if ($hasApps && $lastProg !== null) echo '</optgroup>'; ?>
                        </select>
                        <span class="err"></span>
                        <span class="tv-picked" id="tvfPicked" hidden><i class="fa-solid fa-school"></i><span></span></span>
                    </div>
                    <?php if ($has('destination_country')): ?>
                    <div class="tv-f" data-f="destination_country"><label for="tvf_country">Country <em>*</em></label><input id="tvf_country" name="destination_country" maxlength="100" placeholder="e.g. Thailand" required><span class="err"></span></div>
                    <?php endif; ?>
                    <?php if ($has('destination_city')): ?>
                    <div class="tv-f" data-f="destination_city"><label for="tvf_city">City</label><input id="tvf_city" name="destination_city" maxlength="100" placeholder="e.g. Chiang Mai"><span class="err"></span></div>
                    <?php endif; ?>
                    <?php if ($has('host_institution')): ?>
                    <div class="tv-f" data-f="host_institution"><label for="tvf_host">Host institution</label><input id="tvf_host" name="host_institution" maxlength="191" placeholder="e.g. Maejo University"><span class="err"></span></div>
                    <?php endif; ?>
                </div>
            </fieldset>

            <fieldset class="tv-fs">
                <legend><i class="fa-solid fa-plane-departure"></i> Departure flight</legend>
                <div class="tv-grid">
                    <?php if ($has('airline')): ?>
                    <div class="tv-f" data-f="airline"><label for="tvf_airline">Airline</label><input id="tvf_airline" name="airline" maxlength="100" placeholder="e.g. Philippine Airlines"><span class="err"></span></div>
                    <?php endif; ?>
                    <div class="tv-f" data-f="flight_number"><label for="tvf_flight">Flight number</label><input id="tvf_flight" name="flight_number" maxlength="50" placeholder="e.g. PR 732" style="text-transform:uppercase"><span class="err"></span></div>
                    <?php if ($has('booking_reference')): ?>
                    <div class="tv-f" data-f="booking_reference"><label for="tvf_booking">Booking reference</label><input id="tvf_booking" name="booking_reference" maxlength="30" placeholder="e.g. X7K2LM" style="text-transform:uppercase"><span class="err"></span></div>
                    <?php endif; ?>
                    <div class="tv-f" data-f="departure_airport"><label for="tvf_from">Leaving from (airport)</label><input id="tvf_from" name="departure_airport" maxlength="150" placeholder="e.g. Manila (MNL)"><span class="err"></span></div>
                    <div class="tv-f" data-f="departure_date"><label for="tvf_depdate">Departure date <em>*</em></label><input id="tvf_depdate" type="date" name="departure_date" required><span class="err"></span></div>
                    <div class="tv-f" data-f="departure_time"><label for="tvf_deptime">Departure time</label><input id="tvf_deptime" type="time" name="departure_time"><span class="err"></span></div>
                    <div class="tv-f" data-f="arrival_airport"><label for="tvf_to">Arriving at (airport)</label><input id="tvf_to" name="arrival_airport" maxlength="150" placeholder="e.g. Bangkok (BKK)"><span class="err"></span></div>
                    <div class="tv-f" data-f="arrival_date"><label for="tvf_arrdate">Arrival date</label><input id="tvf_arrdate" type="date" name="arrival_date"><span class="err"></span></div>
                    <div class="tv-f" data-f="arrival_time"><label for="tvf_arrtime">Arrival time</label><input id="tvf_arrtime" type="time" name="arrival_time"><span class="err"></span></div>
                </div>
            </fieldset>

            <?php if ($has('return_date')): ?>
            <fieldset class="tv-fs">
                <legend><i class="fa-solid fa-plane-arrival"></i> Return flight</legend>
                <div class="tv-grid">
                    <div class="tv-f" data-f="return_flight_number"><label for="tvf_retflight">Return flight number</label><input id="tvf_retflight" name="return_flight_number" maxlength="50" placeholder="e.g. PR 733" style="text-transform:uppercase"><span class="err"></span></div>
                    <div class="tv-f" data-f="return_date"><label for="tvf_retdate">Return date</label><input id="tvf_retdate" type="date" name="return_date"><span class="err"></span></div>
                    <div class="tv-f" data-f="return_time"><label for="tvf_rettime">Return time</label><input id="tvf_rettime" type="time" name="return_time"><span class="err"></span></div>
                </div>
            </fieldset>
            <?php endif; ?>

            <?php if ($has('remarks')): ?>
            <fieldset class="tv-fs">
                <legend><i class="fa-solid fa-note-sticky"></i> Notes</legend>
                <div class="tv-grid">
                    <div class="tv-f span-3" data-f="remarks"><label for="tvf_notes">Other travel info</label><textarea id="tvf_notes" name="remarks" maxlength="1000" placeholder="Layovers, baggage, airport pick-up, accommodation, contact person abroad…"></textarea><span class="err"></span></div>
                </div>
            </fieldset>
            <?php endif; ?>
        </div>
        <div class="tv-mfoot">
            <button type="button" class="tv-btn" data-close>Cancel</button>
            <button type="submit" class="tv-btn is-primary" id="tvfSave"><i class="fa-solid fa-floppy-disk"></i> Save</button>
        </div>
    </form>
</div>

<!-- Confirm window -->
<div class="tv-overlay" id="tvAskWin">
    <div class="tv-modal is-small" role="alertdialog" aria-modal="true" aria-labelledby="tvaTitle" aria-describedby="tvaText">
        <div class="tv-mhead">
            <div><h3 id="tvaTitle"></h3></div>
            <button type="button" class="tv-x" data-close aria-label="Close">&times;</button>
        </div>
        <div class="tv-mbody">
            <div class="tv-confirm"><i id="tvaIcon"></i><p id="tvaText"></p></div>
        </div>
        <div class="tv-mfoot">
            <button type="button" class="tv-btn" data-close>Keep as is</button>
            <button type="button" class="tv-btn is-primary" id="tvaGo"></button>
        </div>
    </div>
</div>

<div class="tv-toast" id="tvToast" role="status" aria-live="polite"><i class="fa-solid fa-circle-check"></i><span></span></div>

<script>
window.TRAVEL_INFORMATION_DATA = {
    CSRF: <?= json_encode($csrfToken) ?>,
};
</script>
<script src="../asset/js/admin/admin_travel_information.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/admin_travel_information.js') ?>"></script>