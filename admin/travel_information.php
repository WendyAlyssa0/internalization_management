<?php
declare(strict_types=1);
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/role_helpers.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* AUTH */
if (!isset($_SESSION['user_id'])) {
    header('Location: ../public/login.php');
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
    'pending'   => ['Pending',   'ti-clock-hour-4'],
    'traveling' => ['Traveling', 'ti-plane-departure'],
    'completed' => ['Completed', 'ti-circle-check'],
    'rejected'  => ['Cancelled', 'ti-circle-x'],
];

/* Columns that really exist in travel_information.
   New fields (destination, airline, return flight…) are only used
   after config/migration_travel_information_columns.sql has been run. */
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
        $tvJson(['success' => false, 'message' => 'Run config/migration_travel_information_columns.sql first to turn on travel statuses.']);
    }
    $id = (int)($_POST['id'] ?? 0);
    $status = (string)($_POST['status'] ?? '');
    if ($id <= 0 || !isset($tiStatuses[$status])) {
        $tvJson(['success' => false, 'message' => 'Invalid data.']);
    }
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
    try {
        $st = $pdo->prepare("SELECT * FROM travel_information WHERE id = ?");
        $st->execute([$id]);
        $trip = $st->fetch(PDO::FETCH_ASSOC);
        if (!$trip) {
            $tvJson(['success' => false, 'message' => 'This travel record no longer exists.']);
        }
        $tripStatus = strtolower(trim((string)($trip['travel_status'] ?? 'pending'))) ?: 'pending';
        if (!$has('arrival_confirmed_at')) {
            // first use on an older database (same column as config/migration_inbound_portal.sql)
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

$where = [];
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
        ? "SELECT $statusSql AS s, COUNT(*) AS n $from GROUP BY $statusSql"
        : "SELECT 'pending' AS s, COUNT(*) AS n FROM travel_information";
    foreach ($pdo->query($statsSql) as $r) {
        $stats['total'] += (int)$r['n'];
        if (isset($stats[$r['s']])) $stats[$r['s']] += (int)$r['n'];
    }
    if ($hasArrival) {
        $stats['arrived'] = (int)$pdo->query("SELECT COUNT(*) FROM travel_information WHERE arrival_confirmed_at IS NOT NULL")->fetchColumn();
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
                         $from WHERE $statusSql = 'pending' AND t.departure_date >= ? AND t.departure_date <= ?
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
                           WHERE " . sprintf($approvedSql, 'a') . "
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
                                     FROM users ORDER BY last_name, first_name LIMIT 2000")->fetchAll(PDO::FETCH_ASSOC);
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
        'doc' => !empty($t['itinerary_path']) ? 'file.php?path=' . rawurlencode((string)$t['itinerary_path']) : '',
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

<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@latest/tabler-icons.min.css">
<style>
/* ---- Page wrapper (same reset as the other admin pages) ---- */
.content.tv-page{margin:0!important;padding:0!important;position:static!important;top:auto!important;transform:none!important;min-height:0!important;height:auto!important;display:block!important}
.content.tv-page::before,.content.tv-page::after{content:none!important;display:none!important}
.tv-page .pp-head{display:flex;align-items:flex-end;justify-content:space-between;gap:16px;flex-wrap:wrap;margin:0 0 20px}
.tv-page .pp-head-title{font-family:var(--font,'Oswald',sans-serif);font-size:26px;font-weight:600;line-height:1.15;color:var(--ink,#0c1f4a);margin:0}
.tv-page .pp-head-title::after{content:'';display:block;width:44px;height:4px;border-radius:4px;margin-top:10px;background:linear-gradient(90deg,var(--gold,#f0b429),var(--gold-deep,#b98512))}
.tv-page .pp-head-sub{margin:12px 0 0;font-size:13.5px;line-height:1.5;color:var(--text-soft,#64748b)}

/* stats (click to filter) */
.tv-stats{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:14px;margin-bottom:18px}
.tv-stat{display:flex;align-items:center;gap:14px;background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:14px 16px;text-decoration:none;color:inherit;box-shadow:0 1px 2px rgba(15,23,42,.04);transition:border-color .15s,box-shadow .15s,transform .15s}
.tv-stat:hover{border-color:#c7d6f3;transform:translateY(-1px)}
.tv-stat.active{border-color:#1d3f93;box-shadow:0 0 0 3px rgba(29,63,147,.12)}
.tv-stat > i{width:42px;height:42px;border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:20px;flex-shrink:0}
.tv-stat b{display:block;font-size:22px;line-height:1.1;color:#0c1f4a;font-variant-numeric:tabular-nums}
.tv-stat span{font-size:12.5px;color:#64748b}
.c-all{background:#eef3fc;color:#1d3f93}.c-pending{background:#fdf6e3;color:#b98512}.c-traveling{background:#e0f2fe;color:#0369a1}.c-completed{background:#dcfce7;color:#15803d}.c-rejected{background:#fef2f2;color:#b91c1c}.c-arrived{background:#ecfdf5;color:#047857}

/* upcoming departures */
.tv-up{margin-bottom:18px;padding:16px 18px;border-radius:16px;background:linear-gradient(135deg,#1d3f93,#2f62c9);color:#fff;box-shadow:0 12px 28px -18px rgba(12,31,74,.6)}
.tv-up-head{display:flex;align-items:center;gap:8px;margin-bottom:12px;font-size:13px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#f0b429}
.tv-up-head span{margin-left:auto;font-size:12px;font-weight:500;letter-spacing:0;text-transform:none;color:#c7d6f3}
.tv-up-list{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:10px}
.tv-up-card{display:flex;gap:12px;align-items:center;padding:12px;border-radius:12px;background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.14);color:#fff;text-align:left;cursor:pointer;font:inherit;transition:background .15s}
.tv-up-card:hover{background:rgba(255,255,255,.14)}
.tv-up-date{flex-shrink:0;width:48px;padding:6px 0;border-radius:10px;background:#fff;color:#0c1f4a;text-align:center;line-height:1}
.tv-up-date small{display:block;font-size:10px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#b98512}
.tv-up-date b{display:block;margin-top:3px;font-size:20px}
.tv-up-card strong{display:block;font-size:13.5px;overflow-wrap:anywhere}
.tv-up-card em{display:block;margin-top:2px;font-style:normal;font-size:12px;color:#c7d6f3;overflow-wrap:anywhere}
.tv-up-card i.tag{display:inline-block;margin-top:5px;padding:1px 8px;border-radius:999px;background:#f0b429;color:#0c1f4a;font-style:normal;font-size:11px;font-weight:700}

/* card, toolbar */
.apps-page .tv-table thead tr{border-bottom:2px solid #f0b429}.apps-page .tv-table thead th{color:#17306b}
.tv-card{background:#fff;border:1px solid #e2e8f0;border-radius:16px;box-shadow:0 1px 2px rgba(15,23,42,.04),0 12px 28px -20px rgba(12,31,74,.3);overflow:hidden}
.tv-toolbar{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:14px 16px;border-bottom:1px solid #eef2f7}
.tv-search{position:relative;flex:1 1 260px;max-width:420px}
.tv-search i{position:absolute;left:12px;top:50%;transform:translateY(-50%);color:#94a3b8;font-size:17px;pointer-events:none}
.tv-search input,.tv-select{width:100%;box-sizing:border-box;padding:9px 12px 9px 36px;border:1px solid #dbe3ef;border-radius:10px;background:#f8fafd;font-size:13.5px;color:#0f172a;font-family:inherit}
.tv-select{width:auto;padding:9px 12px;cursor:pointer}
.tv-search input:focus,.tv-select:focus{outline:none;border-color:#1d3f93;background:#fff;box-shadow:0 0 0 3px rgba(29,63,147,.14)}
.tv-btn{display:inline-flex;align-items:center;gap:6px;padding:9px 14px;border-radius:10px;font-size:13px;font-weight:600;cursor:pointer;border:1px solid #e2e8f0;background:#fff;color:#334155;text-decoration:none;white-space:nowrap;font-family:inherit}
.tv-btn:hover{background:#eef3fc;color:#1d3f93;border-color:#c7d6f3}
.tv-btn.is-primary{background:linear-gradient(135deg,#0c1f4a,#1d3f93);color:#fff;border-color:transparent}
.tv-btn.is-primary:hover{filter:brightness(1.1)}
.tv-btn.is-gold{background:linear-gradient(135deg,#f0b429,#d99b14);color:#0c1f4a;border-color:transparent}
.tv-btn.is-gold:hover{filter:brightness(1.05)}
.tv-btn.is-danger{background:#dc2626;color:#fff;border-color:transparent}
.tv-btn:disabled{opacity:.6;cursor:wait}
.tv-toolbar .tv-btn.is-gold{margin-left:auto}
.tv-chip{display:inline-flex;align-items:center;gap:6px;padding:5px 10px;border-radius:999px;background:#eef3fc;color:#1d3f93;font-size:12px;font-weight:600;text-decoration:none}
.tv-chip:hover{background:#dbe6fa}

/* table */
.tv-table-wrap{overflow-x:auto}
.tv-table{width:100%;border-collapse:collapse;font-size:13.5px}
.tv-table th{padding:12px 16px;text-align:left;font-size:11.5px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#17306b;background:#f8fafd;border-bottom:2px solid #f0b429;white-space:nowrap}
.tv-table td{padding:14px 16px;border-bottom:1px solid #f1f5f9;vertical-align:middle;color:#475569}
.tv-table tr:last-child td{border-bottom:none}
.tv-table tbody tr:hover{background:#fbfcfe}
.tv-person{display:flex;align-items:center;gap:10px;min-width:170px}
.tv-avatar{width:38px;height:38px;border-radius:50%;flex-shrink:0;display:flex;align-items:center;justify-content:center;background:linear-gradient(135deg,#1d3f93,#0c1f4a);color:#fff;font-size:13px;font-weight:700}
.tv-person b{display:block;color:#0c1f4a;font-size:13.5px}
.tv-person small{color:#94a3b8;font-size:12px;overflow-wrap:anywhere}
.tv-prog-tag{display:inline-flex;align-items:center;gap:4px;margin-top:3px;padding:2px 8px;border-radius:999px;background:#fdf6e3;color:#92400e;font-size:11.5px;font-weight:600;max-width:240px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.tv-prog-tag i{font-size:13px;color:#b98512}
.tv-prog-dates{display:flex;align-items:center;gap:4px;margin-top:4px;font-size:11.5px;color:#64748b;white-space:nowrap}
.tv-prog-dates i{font-size:13px;color:#1d3f93}
.tv-up-card em.dates{color:#e2e8f0;font-size:11.5px}
.tv-up-card em.prog{color:#f0b429;font-weight:600}
.tv-prog{max-width:240px}
.tv-picked{display:flex;align-items:center;gap:6px;margin-top:8px;padding:8px 11px;border-radius:10px;background:#fdf6e3;color:#92400e;font-size:12.5px;font-weight:600}
.tv-picked[hidden]{display:none}
.tv-picked i{color:#b98512;font-size:16px}
.tv-dest{min-width:160px}
.tv-dest b{display:flex;align-items:center;gap:5px;color:#0c1f4a;font-size:13.5px}
.tv-dest b i{color:#b98512;font-size:15px}
.tv-dest small{display:block;margin-top:2px;font-size:12px;color:#64748b;overflow-wrap:anywhere}
.tv-flight{display:inline-flex;align-items:center;gap:6px;padding:5px 10px;border-radius:8px;background:#f8fafd;border:1px solid #e6ebf3;color:#0c1f4a;font-weight:700;font-size:13px;letter-spacing:.03em;white-space:nowrap}
.tv-flight i{color:#1d3f93;font-size:15px}
.tv-airline{display:block;margin-top:4px;font-size:12px;color:#64748b;white-space:nowrap}
.tv-none{color:#cbd5e1;font-style:italic}
.tv-route{display:grid;grid-template-columns:minmax(110px,1fr) auto minmax(110px,1fr);align-items:center;gap:10px;min-width:310px}
.tv-leg b{display:block;color:#0c1f4a;font-size:13.5px;overflow-wrap:anywhere}
.tv-leg small{display:block;margin-top:2px;font-size:12px;color:#64748b;white-space:nowrap}
.tv-path{display:flex;align-items:center;gap:4px;color:#b98512}
.tv-path::before,.tv-path::after{content:'';width:14px;border-top:2px dashed #e5c46d}
.tv-path i{font-size:17px}
.tv-return{display:flex;align-items:center;gap:5px;margin-top:8px;font-size:12px;color:#64748b}
.tv-return i{color:#1d3f93;font-size:14px}
.tv-tag{display:inline-block;margin-top:6px;padding:2px 8px;border-radius:999px;background:#f1f5f9;color:#475569;font-size:11px;font-weight:700;white-space:nowrap}
.tv-tag.soon{background:#fdf6e3;color:#b45309}
.tv-tag.away{background:#e0f2fe;color:#0369a1}
.tv-tag.late{background:#fef2f2;color:#b91c1c}
.tv-badge{display:inline-flex;align-items:center;gap:6px;padding:4px 11px;border-radius:999px;font-size:12px;font-weight:600;white-space:nowrap}
.tv-badge::before{content:'';width:7px;height:7px;border-radius:50%;background:currentColor}
.tv-review{display:block;width:max-content;margin-top:6px;padding:2px 9px;border-radius:999px;font-size:11px;font-weight:700}
.tv-review.is-pending{background:#eff6ff;color:#1d4ed8}.tv-review.is-approved{background:#ecfdf5;color:#047857}.tv-review.is-incomplete{background:#fef2f2;color:#b91c1c}
.tv-doc{display:inline-flex;align-items:center;gap:4px;margin-top:6px;font-size:12px;font-weight:600;color:#00094f}
.tv-badge.is-pending{background:#fdf6e3;color:#b45309}
.tv-badge.is-traveling{background:#e0f2fe;color:#0369a1}
.tv-badge.is-completed{background:#dcfce7;color:#15803d}
.tv-badge.is-rejected{background:#fef2f2;color:#b91c1c}
.tv-actions{display:flex;gap:6px}
.tv-icon{width:34px;height:34px;border-radius:8px;border:1px solid #e2e8f0;background:#fff;color:#64748b;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;font-size:16px;transition:background .15s,color .15s,border-color .15s}
.tv-icon.view:hover,.tv-icon.edit:hover{background:#eef3fc;color:#1d3f93;border-color:#c7d6f3}
.tv-icon.go:hover{background:#e0f2fe;color:#0369a1;border-color:#bae6fd}
.tv-icon.done:hover{background:#dcfce7;color:#15803d;border-color:#bbf7d0}
.tv-icon.cancel:hover{background:#fef2f2;color:#b91c1c;border-color:#fecaca}
.tv-icon.back:hover{background:#fdf6e3;color:#b98512;border-color:#f6dd9f}
.tv-icon:focus-visible,.tv-btn:focus-visible,.tv-stat:focus-visible,.tv-up-card:focus-visible{outline:3px solid rgba(29,63,147,.3);outline-offset:2px}

.tv-empty{padding:56px 20px;text-align:center;color:#64748b}
.tv-empty > i{display:inline-flex;width:72px;height:72px;border-radius:50%;align-items:center;justify-content:center;background:#eef3fc;color:#1d3f93;font-size:34px;margin-bottom:12px;box-shadow:0 0 0 6px #fdf3d6}
.tv-empty h3{margin:0 0 6px;font-size:16px;color:#0c1f4a}
.tv-empty p{margin:0;font-size:13.5px}
.tv-foot{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:12px 16px;font-size:12.5px;color:#64748b;background:#fbfcfe;border-top:1px solid #eef2f7}
.tv-pages{display:flex;gap:4px;flex-wrap:wrap}
.tv-pages a,.tv-pages span{min-width:32px;height:32px;padding:0 8px;display:inline-flex;align-items:center;justify-content:center;border-radius:8px;border:1px solid #e2e8f0;background:#fff;color:#475569;font-size:13px;font-weight:600;text-decoration:none}
.tv-pages a:hover{border-color:#c7d6f3;color:#1d3f93;background:#eef3fc}
.tv-pages .active{background:linear-gradient(135deg,#0c1f4a,#1d3f93);color:#fff;border-color:transparent}
.tv-pages .disabled{opacity:.4}
.tv-pages .gap{border:none;background:none}
.tv-error{display:flex;gap:10px;align-items:center;padding:12px 16px;margin-bottom:16px;border-radius:12px;background:#fef2f2;color:#b91c1c;border:1px solid #fecaca;font-size:14px}
.tv-error.is-warn{background:#fdf6e3;color:#92400e;border-color:#f6dd9f}

/* windows */
.tv-overlay{position:fixed;inset:0;z-index:1000;display:none;align-items:center;justify-content:center;padding:20px;background:rgba(12,31,74,.55);backdrop-filter:blur(3px)}
.tv-overlay.open{display:flex}
.tv-modal{width:100%;max-width:620px;max-height:calc(100vh - 40px);display:flex;flex-direction:column;background:#fff;border-radius:20px;box-shadow:0 25px 50px -12px rgba(29,63,147,.4);border-top:4px solid #f0b429;overflow:hidden;margin:0}
.tv-modal.is-small{max-width:420px}
.tv-modal.is-wide{max-width:760px}
.tv-mhead{display:flex;align-items:center;gap:12px;padding:18px 22px;border-bottom:1px solid #eef2f7;flex-shrink:0}
.tv-mhead h3{margin:0;font-size:17px;color:#0c1f4a}
.tv-mhead p{margin:2px 0 0;font-size:12.5px;color:#64748b}
.tv-x{margin-left:auto;width:34px;height:34px;border-radius:9px;border:none;background:#f1f5f9;color:#475569;font-size:18px;cursor:pointer}
.tv-x:hover{background:#fef2f2;color:#b91c1c}
.tv-mbody{padding:20px 22px;overflow:auto}
.tv-ticket{display:grid;grid-template-columns:1fr auto 1fr;gap:14px;align-items:center;padding:18px;border-radius:14px;background:linear-gradient(135deg,#0c1f4a,#1d3f93);color:#fff}
.tv-ticket small{display:block;font-size:10.5px;font-weight:700;letter-spacing:.1em;text-transform:uppercase;color:#f0b429}
.tv-ticket b{display:block;margin-top:4px;font-size:17px;overflow-wrap:anywhere}
.tv-ticket span{display:block;margin-top:3px;font-size:12.5px;color:#c7d6f3}
.tv-ticket .to{text-align:right}
.tv-ticket > i{font-size:26px;color:#f0b429}
.tv-ticket-dest{grid-column:1/-1;display:flex;align-items:center;gap:8px;padding-top:12px;border-top:1px dashed rgba(255,255,255,.25);font-size:13.5px}
.tv-ticket-dest[hidden]{display:none}
.tv-ticket-dest i{color:#f0b429;font-size:17px}
.tv-ticket-dest span{margin:0;color:#fff;font-size:13.5px}
.tv-facts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin-top:16px}
.tv-fact{padding:12px 14px;border-radius:12px;background:#f8fafd;border:1px solid #eef2f7}
.tv-fact.is-wide{grid-column:1/-1}
.tv-fact small{display:block;font-size:11px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#b98512}
.tv-fact b{display:block;margin-top:4px;font-size:14px;color:#0c1f4a;overflow-wrap:anywhere;white-space:pre-line}
.tv-confirm{display:flex;gap:14px;align-items:flex-start}
.tv-confirm > i{width:46px;height:46px;border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:22px;flex-shrink:0}
.tv-confirm p{margin:0;font-size:14px;line-height:1.6;color:#334155}
.tv-mfoot{display:flex;justify-content:flex-end;gap:8px;padding:14px 22px;border-top:1px solid #eef2f7;background:#f8fafd;flex-shrink:0}

/* add / edit form */
.tv-fs{margin:0 0 18px;padding:0;border:none;min-width:0}
.tv-fs:last-child{margin-bottom:0}
.tv-fs legend{display:flex;align-items:center;gap:8px;width:100%;padding:0 0 10px;margin-bottom:12px;border-bottom:1px solid #eef2f7;font-size:12px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#17306b}
.tv-fs legend i{display:inline-flex;width:26px;height:26px;border-radius:8px;align-items:center;justify-content:center;background:#fdf6e3;color:#b98512;font-size:15px}
.tv-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px 14px}
.tv-grid .span-3{grid-column:1/-1}
.tv-f label{display:block;margin-bottom:5px;font-size:12.5px;font-weight:600;color:#334155}
.tv-f label em{color:#dc2626;font-style:normal}
.tv-f input,.tv-f select,.tv-f textarea{width:100%;box-sizing:border-box;padding:9px 11px;border:1px solid #dbe3ef;border-radius:10px;background:#f8fafd;font-size:13.5px;color:#0f172a;font-family:inherit}
.tv-f textarea{min-height:74px;resize:vertical}
.tv-f input::placeholder{text-transform:none;color:#94a3b8}
.tv-f input:focus,.tv-f select:focus,.tv-f textarea:focus{outline:none;border-color:#1d3f93;background:#fff;box-shadow:0 0 0 3px rgba(29,63,147,.14)}
.tv-f.has-error input,.tv-f.has-error select,.tv-f.has-error textarea{border-color:#dc2626;background:#fff7f7}
.tv-f .err{display:none;margin-top:4px;font-size:12px;color:#b91c1c}
.tv-f.has-error .err{display:block}
.tv-hint{margin:0 0 14px;padding:10px 12px;border-radius:10px;background:#eef3fc;color:#1d3f93;font-size:12.5px;line-height:1.5}

.tv-toast{position:fixed;right:24px;bottom:24px;z-index:1100;display:flex;align-items:center;gap:10px;padding:12px 16px;border-radius:12px;background:#0c1f4a;color:#fff;font-size:13.5px;box-shadow:0 14px 30px -10px rgba(12,31,74,.5);transform:translateY(20px);opacity:0;pointer-events:none;transition:opacity .2s,transform .2s}
.tv-toast.show{opacity:1;transform:none}
.tv-toast.is-error{background:#b91c1c}
.tv-toast i{font-size:18px;color:#f0b429}
.tv-toast.is-error i{color:#fff}

/* arrival */
.tv-arr{display:block;width:max-content;margin-top:6px;padding:2px 9px;border-radius:999px;font-size:11px;font-weight:700;border:1px solid transparent}
.tv-arr.is-arrived{background:#ecfdf5;color:#047857;border-color:#a7f3d0}
.tv-arr.is-unconfirmed{background:#fff7ed;color:#c2410c;border-color:#fed7aa}
.tv-undo{display:block;margin-top:3px;padding:0;border:0;background:none;color:#64748b;font-size:11.5px;text-decoration:underline;cursor:pointer;font-family:inherit}
.tv-icon.arrive:hover{background:#ecfdf5;color:#047857;border-color:#a7f3d0}
@media (max-width:1100px){.tv-stats{grid-template-columns:repeat(3,minmax(0,1fr))}}
@media (max-width:640px){.tv-stats{grid-template-columns:repeat(2,minmax(0,1fr))}.tv-facts,.tv-grid{grid-template-columns:1fr}}
</style>

<div class="content tv-page apps-page">
    <header class="pp-head">
        <h2 class="pp-head-title">Travel Information</h2>
        <p class="pp-head-sub">Where each participant is going, when they fly, and their flight details.</p>
    </header>

    <?php if ($loadError): ?>
        <div class="tv-error" role="alert"><i class="ti ti-alert-circle"></i> <?= h($loadError) ?></div>
    <?php elseif ($needsSql): ?>
        <div class="tv-error is-warn" role="status"><i class="ti ti-database"></i> <span>Travel status, destination, airline and return-flight fields are not in the database yet. Run <b>config/migration_travel_information_columns.sql</b> in phpMyAdmin to turn them on.</span></div>
    <?php endif; ?>


    <?php if ($upcoming): ?>
    <section class="tv-up" aria-label="Upcoming departures">
        <div class="tv-up-head"><i class="ti ti-plane-departure"></i> Upcoming departures <span>Next 30 days</span></div>
        <div class="tv-up-list">
            <?php foreach ($upcoming as $t):
                $d = $tvDetail($t); $ts = strtotime((string)$t['departure_date']); [$cd] = $tvCountdown($t, 'pending'); ?>
                <button type="button" class="tv-up-card" onclick='tvView(<?= $tvAttr($d) ?>)'>
                    <span class="tv-up-date"><small><?= h(date('M', $ts)) ?></small><b><?= h(date('j', $ts)) ?></b></span>
                    <span>
                        <strong><?= h($d['name']) ?></strong>
                        <?php if ($d['program'] !== ''): ?><em class="prog"><?= h($d['program']) ?></em><?php endif; ?>
                        <?php if ($d['progDates'] !== ''): ?><em class="dates"><i class="ti ti-calendar-event" aria-hidden="true"></i> Program <?= h($d['progDates']) ?></em><?php endif; ?>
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
                        <th>Destination</th>
                        <th>Flight</th>
                        <th>Departure &amp; arrival</th>
                        <th>Status</th>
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
                                    <?php if ($d['program'] !== ''): ?><span class="tv-prog-tag"><i class="ti ti-school"></i><?= h($d['program']) ?></span><?php elseif ($d['email'] !== ''): ?><small><?= h($d['email']) ?></small><?php endif; ?>
                                    <?php if ($d['progDates'] !== ''): ?><span class="tv-prog-dates" title="Program start and end"><i class="ti ti-calendar-event" aria-hidden="true"></i><?= h($d['progDates']) ?></span><?php endif; ?>
                                </div>
                            </div>
                        </td>
                        <td>
                            <div class="tv-dest">
                                <?php if ($d['place'] !== ''): ?>
                                    <b><i class="ti ti-map-pin"></i><?= h($d['place']) ?></b>
                                    <?php if ($d['host'] !== ''): ?><small><?= h($d['host']) ?></small><?php endif; ?>
                                <?php elseif ($d['to'] !== ''): ?>
                                    <b><i class="ti ti-map-pin"></i><?= h($d['to']) ?></b>
                                <?php else: ?><span class="tv-none">Not set</span><?php endif; ?>
                            </div>
                        </td>
                        <td>
                            <?php if ($d['flight'] !== ''): ?><span class="tv-flight"><i class="ti ti-plane-tilt"></i><?= h($d['flight']) ?></span>
                            <?php else: ?><span class="tv-none">Not set</span><?php endif; ?>
                            <?php if ($d['airline'] !== ''): ?><span class="tv-airline"><?= h($d['airline']) ?></span><?php endif; ?>
                        </td>
                        <td>
                            <div class="tv-route">
                                <div class="tv-leg"><b><?= h($d['from'] ?: '—') ?></b><small><?= h($d['dep'] ?: 'Date not set') ?></small></div>
                                <span class="tv-path" aria-hidden="true"><i class="ti ti-plane"></i></span>
                                <div class="tv-leg"><b><?= h($d['to'] ?: '—') ?></b><small><?= h($d['arr'] ?: 'Date not set') ?></small></div>
                            </div>
                            <?php if ($d['ret'] !== ''): ?>
                                <div class="tv-return"><i class="ti ti-plane-arrival"></i> Return <?= h($d['ret']) ?><?= $d['retFlight'] !== '' ? ' · ' . h($d['retFlight']) : '' ?></div>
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
                                <?php if ($arrKey === 'arrived'): ?><button type="button" class="tv-undo" onclick='tvArrive(<?= $json ?>, false)'>Undo arrival</button><?php endif; ?>
                            <?php endif; ?>
                            <?php if (!empty($t['itinerary_path'])): ?>
                                <a class="tv-doc" href="file.php?path=<?= rawurlencode((string)$t['itinerary_path']) ?>" target="_blank" rel="noopener"><i class="ti ti-file-text"></i> Travel document</a>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="tv-actions">
                                <button type="button" class="tv-icon view" title="View details" aria-label="View details" onclick='tvView(<?= $json ?>)'><i class="ti ti-eye"></i></button>
                                <button type="button" class="tv-icon edit" title="Edit travel info" aria-label="Edit travel info" onclick='tvForm(<?= $json ?>)'><i class="ti ti-pencil"></i></button>
                                <?php if ($reviewOn && strtolower((string)($t['review_status'] ?? 'pending')) !== 'approved'): ?>
                                    <button type="button" class="tv-icon done" title="Approve travel requirements" aria-label="Approve travel requirements" onclick="tvReview(<?= (int)$t['id'] ?>, 'approved')"><i class="ti ti-file-check"></i></button>
                                    <button type="button" class="tv-icon cancel" title="Mark incomplete (send feedback)" aria-label="Mark travel requirements incomplete" onclick="tvReview(<?= (int)$t['id'] ?>, 'incomplete')"><i class="ti ti-file-alert"></i></button>
                                <?php endif; ?>
                                <?php if ($arrKey !== 'arrived' && in_array($status, ['pending', 'traveling'], true)): ?>
                                    <button type="button" class="tv-icon arrive" title="Mark as arrived" aria-label="Mark as arrived" onclick='tvArrive(<?= $json ?>, true)'><i class="ti ti-map-pin-check"></i></button>
                                <?php endif; ?>
                                <?php if ($hasStatus && $status === 'pending'): ?>
                                    <button type="button" class="tv-icon go" title="Mark as traveling" aria-label="Mark as traveling" onclick='tvAsk(<?= $json ?>, "traveling")'><i class="ti ti-plane-departure"></i></button>
                                <?php endif; ?>
                                <?php if (!$hasStatus): ?>
                                <?php elseif ($status === 'pending' || $status === 'traveling'): ?>
                                    <button type="button" class="tv-icon done" title="Mark as completed" aria-label="Mark as completed" onclick='tvAsk(<?= $json ?>, "completed")'><i class="ti ti-circle-check"></i></button>
                                    <button type="button" class="tv-icon cancel" title="Cancel trip" aria-label="Cancel trip" onclick='tvAsk(<?= $json ?>, "rejected")'><i class="ti ti-circle-x"></i></button>
                                <?php else: ?>
                                    <button type="button" class="tv-icon back" title="Move back to pending" aria-label="Move back to pending" onclick='tvAsk(<?= $json ?>, "pending")'><i class="ti ti-arrow-back-up"></i></button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
            <div class="tv-empty">
                <i class="ti ti-<?= ($search !== '' || $statusFilter !== '' || $progFilter > 0 || $arrFilter !== '') ? 'search' : 'plane-off' ?>"></i>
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
                <i class="ti ti-plane"></i>
                <div class="to"><small>To</small><b id="tvvTo"></b><span id="tvvArr"></span></div>
                <div class="tv-ticket-dest" id="tvvDest"><i class="ti ti-map-pin"></i><span></span></div>
            </div>
            <div class="tv-facts" id="tvvFacts"></div>
        </div>
        <div class="tv-mfoot">
            <button type="button" class="tv-btn" id="tvvEdit"><i class="ti ti-pencil"></i> Edit</button>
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
            <?php if ($needsSql): ?><p class="tv-hint">Only the flight fields can be saved until <b>config/migration_travel_information_columns.sql</b> is run.</p><?php endif; ?>

            <fieldset class="tv-fs">
                <legend><i class="ti ti-map-pin"></i> Participant &amp; destination</legend>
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
                        <span class="tv-picked" id="tvfPicked" hidden><i class="ti ti-school"></i><span></span></span>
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
                <legend><i class="ti ti-plane-departure"></i> Departure flight</legend>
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
                <legend><i class="ti ti-plane-arrival"></i> Return flight</legend>
                <div class="tv-grid">
                    <div class="tv-f" data-f="return_flight_number"><label for="tvf_retflight">Return flight number</label><input id="tvf_retflight" name="return_flight_number" maxlength="50" placeholder="e.g. PR 733" style="text-transform:uppercase"><span class="err"></span></div>
                    <div class="tv-f" data-f="return_date"><label for="tvf_retdate">Return date</label><input id="tvf_retdate" type="date" name="return_date"><span class="err"></span></div>
                    <div class="tv-f" data-f="return_time"><label for="tvf_rettime">Return time</label><input id="tvf_rettime" type="time" name="return_time"><span class="err"></span></div>
                </div>
            </fieldset>
            <?php endif; ?>

            <?php if ($has('remarks')): ?>
            <fieldset class="tv-fs">
                <legend><i class="ti ti-notes"></i> Notes</legend>
                <div class="tv-grid">
                    <div class="tv-f span-3" data-f="remarks"><label for="tvf_notes">Other travel info</label><textarea id="tvf_notes" name="remarks" maxlength="1000" placeholder="Layovers, baggage, airport pick-up, accommodation, contact person abroad…"></textarea><span class="err"></span></div>
                </div>
            </fieldset>
            <?php endif; ?>
        </div>
        <div class="tv-mfoot">
            <button type="button" class="tv-btn" data-close>Cancel</button>
            <button type="submit" class="tv-btn is-primary" id="tvfSave"><i class="ti ti-device-floppy"></i> Save</button>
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

<div class="tv-toast" id="tvToast" role="status" aria-live="polite"><i class="ti ti-circle-check"></i><span></span></div>

<script>
(function () {
    const $ = id => document.getElementById(id);
    const CSRF = <?= json_encode($csrfToken) ?>;
    const STATUS = {
        traveling: { title: 'Mark as traveling?', btn: 'Mark traveling', icon: 'ti-plane-departure c-traveling', text: n => n + ' will be shown as currently traveling.' },
        completed: { title: 'Mark trip as completed?', btn: 'Mark completed', icon: 'ti-circle-check c-completed', text: n => 'The trip of ' + n + ' will be marked as completed.' },
        rejected:  { title: 'Cancel this trip?', btn: 'Cancel trip', icon: 'ti-circle-x c-rejected', text: n => 'The trip of ' + n + ' will be marked as cancelled. You can move it back to pending later.', danger: true },
        pending:   { title: 'Move back to pending?', btn: 'Move to pending', icon: 'ti-arrow-back-up c-pending', text: n => 'The trip of ' + n + ' will be set to pending again.' }
    };
    const stack = [];
    let pending = null, current = null;

    const open = (win, focusEl) => {
        stack.push({ win, back: document.activeElement });
        win.classList.add('open');
        document.body.style.overflow = 'hidden';
        (focusEl || win.querySelector('.is-primary') || win.querySelector('[data-close]')).focus();
    };
    const close = win => {
        win.classList.remove('open');
        const i = stack.findIndex(s => s.win === win);
        const item = i >= 0 ? stack.splice(i, 1)[0] : null;
        if (!stack.length) document.body.style.overflow = '';
        if (item && item.back && document.contains(item.back)) item.back.focus();
    };
    document.querySelectorAll('.tv-overlay').forEach(win => {
        win.addEventListener('click', e => { if (e.target === win || e.target.closest('[data-close]')) close(win); });
        document.body.appendChild(win);
    });
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && stack.length) close(stack[stack.length - 1].win);
    });

    let toastTimer;
    const toast = (msg, isError) => {
        const t = $('tvToast');
        t.querySelector('span').textContent = msg;
        t.querySelector('i').className = 'ti ' + (isError ? 'ti-alert-circle' : 'ti-circle-check');
        t.classList.toggle('is-error', !!isError);
        t.classList.add('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => t.classList.remove('show'), 3200);
    };
    const post = async fd => {
        fd.append('csrf_token', CSRF);
        try {
            const res = await fetch(location.href, { method: 'POST', body: fd, credentials: 'same-origin' });
            return await res.json();
        } catch (e) {
            return { success: false, message: 'Server error. Please try again.' };
        }
    };

    /* ---------- details ---------- */
    window.tvView = d => {
        current = d;
        $('tvvAvatar').textContent = d.name.split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase() || '?';
        $('tvvName').textContent = d.name;
        $('tvvEmail').textContent = d.email;
        $('tvvFrom').textContent = d.from || '—';
        $('tvvDep').textContent = d.dep || 'Date not set';
        $('tvvTo').textContent = d.to || '—';
        $('tvvArr').textContent = d.arr || 'Date not set';
        const dest = [d.place, d.host].filter(Boolean).join(' · ');
        $('tvvDest').hidden = !dest;
        $('tvvDest').querySelector('span').textContent = dest;
        const facts = [];
        if (d.program) facts.push(['Program', d.program, true]);
        if (d.progDates) facts.push(['Program dates', d.progDates, true]);
        if (d.mobility) facts.push(['Mobility type', d.mobility]);
        if (d.term) facts.push(['Term', d.term]);
        facts.push(['Travel details', d.source]);
        if (d.review) facts.push(['Requirements review', d.review + (d.reviewNote ? ' – ' + d.reviewNote : '')]);
        facts.push(['Status', d.label]);
        facts.push(['Arrival', d.arrivedAt ? 'Arrived ' + d.arrivedAt + (d.arrivalNote ? '\n' + d.arrivalNote : '') : 'Not confirmed yet']);
        facts.push(['Flight number', d.flight || 'Not set']);
        if (d.airline) facts.push(['Airline', d.airline]);
        if (d.booking) facts.push(['Booking reference', d.booking]);
        if (d.ret) facts.push(['Return flight', d.ret + (d.retFlight ? ' · ' + d.retFlight : '')]);
        if (d.added) facts.push(['Record added', d.added]);
        if (d.notes) facts.push(['Notes', d.notes, true]);
        const box = $('tvvFacts');
        box.textContent = '';
        facts.forEach(([k, v, wide]) => {
            const div = document.createElement('div'); div.className = 'tv-fact' + (wide ? ' is-wide' : '');
            const s = document.createElement('small'); s.textContent = k;
            const b = document.createElement('b'); b.textContent = v;
            div.append(s, b); box.append(div);
        });
        if (d.doc) {
            const div = document.createElement('div'); div.className = 'tv-fact is-wide';
            const s = document.createElement('small'); s.textContent = 'Travel document';
            const a = document.createElement('a'); a.className = 'tv-doc'; a.href = d.doc; a.target = '_blank'; a.rel = 'noopener';
            a.textContent = 'Open the uploaded e-ticket / itinerary';
            div.append(s, a); box.append(div);
        }
        open($('tvViewWin'));
    };
    $('tvvEdit').addEventListener('click', () => { const d = current; close($('tvViewWin')); tvForm(d); });

    /* ---------- add / edit ---------- */
    const form = $('tvFormEl');
    const depDate = form.elements.departure_date;
    const clearErrors = () => form.querySelectorAll('.tv-f.has-error').forEach(f => { f.classList.remove('has-error'); f.querySelector('.err').textContent = ''; });
    const showErrors = errors => {
        let first = null;
        Object.entries(errors).forEach(([name, msg]) => {
            const f = form.querySelector('.tv-f[data-f="' + name + '"]');
            if (!f) return;
            f.classList.add('has-error');
            f.querySelector('.err').textContent = msg;
            first = first || f.querySelector('input,select,textarea');
        });
        if (first) first.focus();
    };
    const syncMins = () => ['arrival_date', 'return_date'].forEach(n => { if (form.elements[n]) form.elements[n].min = depDate.value; });
    window.tvForm = d => {
        form.reset();
        clearErrors();
        const sel = $('tvf_user');
        form.elements.id.value = d ? d.id : 0;
        $('tvfTitle').textContent = d ? 'Edit travel info · ' + d.name : 'Add travel info';
        if (d) {
            Object.entries(d.raw).forEach(([k, v]) => { if (form.elements[k] && form.elements[k] !== sel) form.elements[k].value = v; });
            const key = sel.name === 'application_id' ? d.raw.application_id : d.raw.user_id;
            sel.value = key || '';
            if (sel.value !== String(key || '')) sel.value = '';   // no longer approved → choose again
        }
        syncMins();
        showPicked();
        open($('tvFormWin'), sel);
    };
    // show the program of the chosen applicant and fill in its country / host if empty
    const showPicked = () => {
        const opt = $('tvf_user').selectedOptions[0];
        const prog = opt && opt.value ? opt.dataset.program : '';
        const dates = opt && opt.value ? (opt.dataset.dates || '') : '';
        $('tvfPicked').hidden = !prog;
        $('tvfPicked').querySelector('span').textContent = prog ? 'Program: ' + prog + (dates ? ' · ' + dates : '') : '';
    };
    $('tvf_user').addEventListener('change', () => {
        const opt = $('tvf_user').selectedOptions[0];
        showPicked();
        if (!opt || !opt.value) return;
        if (form.elements.destination_country && !form.elements.destination_country.value && opt.dataset.country) form.elements.destination_country.value = opt.dataset.country;
        if (form.elements.host_institution && !form.elements.host_institution.value && opt.dataset.host) form.elements.host_institution.value = opt.dataset.host;
    });
    depDate.addEventListener('change', () => {
        syncMins();
        if (form.elements.arrival_date && !form.elements.arrival_date.value) form.elements.arrival_date.value = depDate.value;
    });
    form.addEventListener('input', e => { const f = e.target.closest('.tv-f'); if (f) f.classList.remove('has-error'); });
    form.addEventListener('submit', async e => {
        e.preventDefault();
        clearErrors();
        const local = {};
        if (!$('tvf_user').value) local.application_id = 'Choose an approved applicant.';
        if (form.elements.destination_country && !form.elements.destination_country.value.trim()) local.destination_country = 'Enter the destination country.';
        if (!depDate.value) local.departure_date = 'Enter the departure date.';
        if (Object.keys(local).length) { showErrors(local); return; }
        const btn = $('tvfSave');
        btn.disabled = true;
        const fd = new FormData(form);
        fd.append('action', 'save_travel');
        const data = await post(fd);
        btn.disabled = false;
        if (!data.success) {
            if (data.errors) showErrors(data.errors);
            toast(data.message || 'Could not save.', true);
            return;
        }
        close($('tvFormWin'));
        toast('Travel info saved.');
        setTimeout(() => location.reload(), 700);
    });

    /* ---------- status ---------- */
    window.tvAsk = (d, status) => {
        const s = STATUS[status];
        pending = { id: d.id, status };
        $('tvaTitle').textContent = s.title;
        $('tvaText').textContent = s.text(d.name) + (d.flight ? ' (Flight ' + d.flight + ')' : '');
        $('tvaIcon').className = 'ti ' + s.icon;
        const go = $('tvaGo');
        go.textContent = s.btn;
        go.className = 'tv-btn ' + (s.danger ? 'is-danger' : 'is-primary');
        go.disabled = false;
        open($('tvAskWin'), go);
    };
    $('tvaGo').addEventListener('click', async () => {
        if (!pending) return;
        const go = $('tvaGo');
        go.disabled = true;
        const fd = new FormData();
        fd.append('id', pending.id);
        if ('arrival' in pending) {
            fd.append('action', pending.arrival ? 'arrived' : 'not_arrived');
        } else {
            fd.append('action', 'update_status');
            fd.append('status', pending.status);
        }
        const data = await post(fd);
        if (!data.success) { go.disabled = false; toast(data.message || 'Failed to update.', true); return; }
        close($('tvAskWin'));
        toast(data.message || ('Status changed to ' + data.label + '.'));
        setTimeout(() => location.reload(), 700);
    });

    /* ---------- arrival ---------- */
    window.tvArrive = (d, arrived) => {
        pending = { id: d.id, arrival: arrived };
        $('tvaTitle').textContent = arrived ? 'Mark as arrived?' : 'Remove the arrival?';
        $('tvaText').textContent = arrived
            ? 'Record that ' + d.name + ' has arrived' + (d.place ? ' in ' + d.place : '') + '. A pending trip becomes Traveling, and the participant is notified.'
            : 'The recorded arrival of ' + d.name + ' will be removed.';
        $('tvaIcon').className = 'ti ' + (arrived ? 'ti-map-pin-check c-arrived' : 'ti-arrow-back-up c-pending');
        const go = $('tvaGo');
        go.textContent = arrived ? 'Mark arrived' : 'Remove arrival';
        go.className = 'tv-btn is-primary';
        go.disabled = false;
        open($('tvAskWin'), go);
    };

    /* ---------- review of the participant's travel requirements ---------- */
    window.tvReview = async (id, decision) => {
        let remark = '';
        if (decision === 'incomplete') {
            const r = prompt('Feedback for the participant (what to fix or upload):', 'Incomplete – please comply.');
            if (r === null) return;
            remark = r.trim();
        } else if (!confirm('Approve these travel requirements?')) {
            return;
        }
        const fd = new FormData();
        fd.append('action', 'review');
        fd.append('id', id);
        fd.append('decision', decision);
        fd.append('remark', remark);
        const data = await post(fd);
        if (!data.success) { toast(data.message || 'Could not save the review.', true); return; }
        toast(decision === 'approved' ? 'Travel requirements approved.' : 'Marked incomplete. The participant was notified.');
        setTimeout(() => location.reload(), 700);
    };
})();
</script>