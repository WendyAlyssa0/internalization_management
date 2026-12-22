<?php
/**
 * user/travel_information.php  —  "Mobility & Travel" (participant view)
 *
 * Loaded by user/dashboard.php (?page=travel_information), which supplies
 * $pdo, $userId, $user, h() and checkCsrf().
 *
 *  1. Approved mobility information + current mobility status
 *  2. Travel information (flight itinerary) and passport details / documents
 *  3. Progress through the mobility process
 *  4. A "request" form that notifies staff when something is missing
 */
if (!isset($pdo, $userId) || !($pdo instanceof PDO)) {
    header('Location: dashboard.php?page=travel_information');
    exit;
}

date_default_timezone_set('Asia/Manila');   // XAMPP PHP defaults to UTC
try { $pdo->exec("SET time_zone = '+08:00'"); } catch (Throwable $e) { /* NOW() stays in server time */ }

/* ---------- helpers ---------- */
$hasCol = static function (PDO $pdo, string $table, string $col): bool {
    static $cache = [];
    $key = $table . '.' . $col;
    if (!isset($cache[$key])) {
        try {
            $st = $pdo->prepare("SHOW COLUMNS FROM `{$table}` LIKE ?");
            $st->execute([$col]);
            $cache[$key] = (bool)$st->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $cache[$key] = false;
        }
    }
    return $cache[$key];
};
$fmtDate = static fn($d, string $f = 'M j, Y') => ($d && $d !== '0000-00-00') ? date($f, strtotime((string)$d)) : null;
$fmtTime = static fn($t) => $t ? date('g:i A', strtotime((string)$t)) : null;

/* ---------- load applications ---------- */
$flash = null;
try {
    $st = $pdo->prepare("
        SELECT a.id, a.status, a.documents_status, a.mobility_type, a.semester, a.school_year,
               a.approval_date, a.created_at, a.reviewed_at,
               p.program_name, p.start_date, p.end_date,
               partner.institution_name AS partner_institution,
               c.country_name
        FROM applications a
        LEFT JOIN programs p        ON p.id = a.program_id
        LEFT JOIN partners partner  ON partner.id = p.partner_id
        LEFT JOIN countries c       ON c.id = p.country_id
        WHERE a.applicant_id = ?
        ORDER BY a.created_at DESC
    ");
    $st->execute([$userId]);
    $apps = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('travel_information (apps): ' . $e->getMessage());
    echo '<section class="content-card"><p>Unable to load your mobility information right now. Please try again later.</p></section>';
    return;
}

$liveStatuses = ['approved', 'traveling', 'completed'];
$app = null;
$wantedId = (int)($_GET['id'] ?? 0);
foreach ($apps as $a) {                       // explicit ?id= (must be the user's own)
    if ($wantedId && (int)$a['id'] === $wantedId) { $app = $a; break; }
}
if (!$app) {                                  // else newest approved/active one
    foreach ($apps as $a) {
        if (in_array(strtolower((string)$a['status']), $liveStatuses, true)) { $app = $a; break; }
    }
}
if (!$app && $apps) { $app = $apps[0]; }      // else newest application (shows progress only)

require_once __DIR__ . '/../config/application_documents.php';

/* ---------- travel record, passport, documents ---------- */
$travel = null;
$docs   = [];
if ($app) {
    $appStatus = strtolower((string)$app['status']);

    try {
        if ($hasCol($pdo, 'travel_information', 'application_id')) {
            $st = $pdo->prepare("SELECT * FROM travel_information WHERE user_id = ?
                                 AND (application_id = ? OR application_id IS NULL)
                                 ORDER BY (application_id IS NULL), departure_date DESC, id DESC LIMIT 1");
            $st->execute([$userId, (int)$app['id']]);
        } else {
            $st = $pdo->prepare("SELECT * FROM travel_information WHERE user_id = ?
                                 ORDER BY departure_date DESC, id DESC LIMIT 1");
            $st->execute([$userId]);
        }
        $travel = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        error_log('travel_information (travel): ' . $e->getMessage());
    }

    try {
        /* Requirement name typed on the program requirement first, then the library name, so
           requirements without a row in the requirements library are not dropped. */
        $reqName = "COALESCE(r.requirement_name, 'Requirement')";
        if (function_exists('appDocReqNameSql')) {
            try { $reqName = appDocReqNameSql('pr', 'r'); } catch (Throwable $e) { /* keep the library name */ }
        }
        $st = $pdo->prepare("
            SELECT ud.requirement_id, ud.status, ud.uploaded_at, $reqName AS requirement_name
            FROM user_documents ud
            INNER JOIN program_requirements pr ON pr.id = ud.requirement_id
            LEFT JOIN requirements r ON r.id = pr.requirement_id
            WHERE ud.user_id = ?
              AND (ud.application_id = ? OR ud.application_id IS NULL)
              " . (appDocUdSourceReady($pdo) ? "AND COALESCE(ud.requirement_source, 'program') = 'program'" : '') . "
              AND $reqName REGEXP 'passport|visa|travel|flight|ticket|itinerary'
            ORDER BY ud.uploaded_at DESC
        ");
        $st->execute([$userId, (int)$app['id']]);
        $docs = $st->fetchAll(PDO::FETCH_ASSOC);

        /* Uploads for the program's Travel Requirements (admin > Travel Requirements).
           Negative id = travel requirement, the same key the Documents page and downloads use. */
        if (appDocTravelReady($pdo)) {
            $st = $pdo->prepare("
                SELECT -t.id AS requirement_id, ud.status, ud.uploaded_at,
                       COALESCE(r.requirement_name, 'Travel requirement') AS requirement_name
                FROM user_documents ud
                INNER JOIN travel_requirements t ON t.id = ud.requirement_id
                LEFT JOIN requirements r ON r.id = t.requirement_id
                WHERE ud.user_id = ? AND ud.requirement_source = 'travel'
                  AND (ud.application_id = ? OR ud.application_id IS NULL)
                ORDER BY ud.uploaded_at DESC
            ");
            $st->execute([$userId, (int)$app['id']]);
            $docs = array_merge($st->fetchAll(PDO::FETCH_ASSOC), $docs);
        }
    } catch (Throwable $e) {
        error_log('travel_information (docs): ' . $e->getMessage());
    }
}

/* ---------- travel requirements: applicant submits, the office approves or marks incomplete ---------- */
require_once __DIR__ . '/../config/travel.php';
$travelReviewOn = travelReviewReady($pdo);
$travelForm = [
    'flight_number'     => (string)($travel['flight_number'] ?? ''),
    'departure_date'    => (string)($travel['departure_date'] ?? ''),
    'departure_time'    => $travel && !empty($travel['departure_time']) ? substr((string)$travel['departure_time'], 0, 5) : '',
    'departure_airport' => (string)($travel['departure_airport'] ?? ''),
    'arrival_date'      => (string)($travel['arrival_date'] ?? ''),
    'arrival_time'      => $travel && !empty($travel['arrival_time']) ? substr((string)$travel['arrival_time'], 0, 5) : '',
    'arrival_airport'   => (string)($travel['arrival_airport'] ?? ''),
];
$travelErrors = [];
if ($app && $travelReviewOn && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['travel_submit'])) {
    foreach (array_keys($travelForm) as $k) {
        $travelForm[$k] = is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '';
    }
    $validDate = static function (string $v): bool {
        $d = DateTime::createFromFormat('!Y-m-d', $v);
        return $d && $d->format('Y-m-d') === $v;
    };
    $validTime = static fn(string $v): bool => $v === '' || (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v);

    if (!checkCsrf()) {
        $travelErrors[] = 'Your session expired. Please reload the page and try again.';
    } elseif (!in_array(strtolower((string)$app['status']), $liveStatuses, true)) {
        $travelErrors[] = 'Travel details can be submitted once your application is approved.';
    } elseif ($travel && strtolower((string)($travel['review_status'] ?? '')) === 'approved') {
        $travelErrors[] = 'Your travel details are already approved. Send a request below if something changed.';
    } else {
        if (!$validDate($travelForm['departure_date'])) $travelErrors[] = 'Enter your departure date.';
        if (!$validDate($travelForm['arrival_date']))   $travelErrors[] = 'Enter your arrival date.';
        if (!$travelErrors && $travelForm['arrival_date'] < $travelForm['departure_date']) {
            $travelErrors[] = 'The arrival date cannot be before the departure date.';
        }
        if (!$validTime($travelForm['departure_time']) || !$validTime($travelForm['arrival_time'])) {
            $travelErrors[] = 'Enter times as HH:MM.';
        }
        if (mb_strlen($travelForm['flight_number']) > 50) $travelErrors[] = 'The flight number is too long (50 characters max).';
        if (mb_strlen($travelForm['departure_airport']) > 150 || mb_strlen($travelForm['arrival_airport']) > 150) {
            $travelErrors[] = 'Airport names must be 150 characters or fewer.';
        }

        // The travel document is required on the first submission; later it may be replaced.
        $fErr = (int)($_FILES['travel_document']['error'] ?? UPLOAD_ERR_NO_FILE);
        $newExt = '';
        if ($fErr !== UPLOAD_ERR_NO_FILE || empty($travel['itinerary_path'])) {
            [$uErr, $newExt] = travelValidateUpload($fErr, (string)($_FILES['travel_document']['tmp_name'] ?? ''), (int)($_FILES['travel_document']['size'] ?? 0));
            if ($uErr) $travelErrors[] = $uErr;
        }

        if (!$travelErrors) {
            $newPath = null;
            try {
                if ($newExt !== '') $newPath = travelStoreUpload((string)$_FILES['travel_document']['tmp_name'], $newExt);
                $name = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
                $vals = [
                    $travelForm['flight_number'] !== '' ? $travelForm['flight_number'] : null,
                    $travelForm['departure_date'], $travelForm['departure_time'] !== '' ? $travelForm['departure_time'] : null,
                    $travelForm['departure_airport'] !== '' ? $travelForm['departure_airport'] : null,
                    $travelForm['arrival_date'], $travelForm['arrival_time'] !== '' ? $travelForm['arrival_time'] : null,
                    $travelForm['arrival_airport'] !== '' ? $travelForm['arrival_airport'] : null,
                ];
                if ($travel) {
                    $pdo->prepare("UPDATE travel_information
                                   SET flight_number = ?, departure_date = ?, departure_time = ?, departure_airport = ?,
                                       arrival_date = ?, arrival_time = ?, arrival_airport = ?,
                                       itinerary_path = COALESCE(?, itinerary_path), application_id = COALESCE(application_id, ?),
                                       review_status = 'pending', review_remark = NULL, reviewed_at = NULL, submitted_by_applicant = 1
                                   WHERE id = ? AND user_id = ?")
                        ->execute(array_merge($vals, [$newPath, (int)$app['id'], (int)$travel['id'], $userId]));
                    if ($newPath && !empty($travel['itinerary_path'])) travelDeleteFile($travel['itinerary_path']);
                } else {
                    $pdo->prepare("INSERT INTO travel_information
                                   (user_id, application_id, applicant_name, flight_number, departure_date, departure_time, departure_airport,
                                    arrival_date, arrival_time, arrival_airport, itinerary_path, review_status, submitted_by_applicant)
                                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', 1)")
                        ->execute(array_merge([$userId, (int)$app['id'], $name], $vals, [$newPath]));
                }

                // Let the office know there is something to review
                $staff = $pdo->query("SELECT id FROM users WHERE user_role IN ('admin','super admin') AND status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
                $ins = $pdo->prepare("INSERT INTO notifications (user_id, type, title, message) VALUES (?, 'system', 'Travel requirements submitted', ?)");
                foreach ($staff as $sid) {
                    $ins->execute([(int)$sid, $name . ' submitted travel details for ' . ($app['program_name'] ?? 'a program') . '. Review them on the Travel Information page.']);
                }

                $flash = ['success', 'Travel details submitted. The Internationalization Office will review them.'];
                $st = $pdo->prepare("SELECT * FROM travel_information WHERE user_id = ? AND (application_id = ? OR application_id IS NULL)
                                     ORDER BY (application_id IS NULL), departure_date DESC, id DESC LIMIT 1");
                $st->execute([$userId, (int)$app['id']]);
                $travel = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            } catch (Throwable $e) {
                if ($newPath) travelDeleteFile($newPath);
                error_log('travel_information (submit): ' . $e->getMessage());
                $travelErrors[] = 'Your travel details could not be saved. Please try again.';
            }
        }
    }
}
[$trKey, $trLabel, $trIcon] = travelReviewState($travel);

/* ---------- participant request -> notify staff ---------- */
$requestTypes = [
    'travel'   => 'Travel / flight information',
    'passport' => 'Passport details',
    'document' => 'Travel or passport documents',
];
if ($app && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mt_request'])) {
    $type = (string)($_POST['request_type'] ?? '');
    $note = trim((string)($_POST['request_note'] ?? ''));
    if (!checkCsrf()) {
        $flash = ['error', 'Your session expired. Please reload the page and try again.'];
    } elseif (!isset($requestTypes[$type])) {
        $flash = ['error', 'Please choose what you are requesting.'];
    } elseif (mb_strlen($note, 'UTF-8') > 300) {
        $flash = ['error', 'Please keep your note under 300 characters.'];
    } else {
        try {
            $tag = '[user #' . $userId . ' / app #' . (int)$app['id'] . ' / ' . $type . ']';
            $dup = $pdo->prepare("SELECT 1 FROM notifications
                                  WHERE title = 'Travel Information Request' AND message LIKE ?
                                    AND created_at > (NOW() - INTERVAL 1 DAY) LIMIT 1");
            $dup->execute(['%' . $tag . '%']);
            if ($dup->fetchColumn()) {
                $flash = ['info', 'You already sent this request in the last 24 hours. Staff have been notified.'];
            } else {
                $name = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
                $msg  = $name . ' requested: ' . $requestTypes[$type] . ' for ' . ($app['program_name'] ?? 'a program') . '.'
                      . ($note !== '' ? ' Note: ' . $note : '') . ' ' . $tag;
                $staff = $pdo->query("SELECT id FROM users WHERE user_role IN ('admin','super admin') AND status = 'active'")
                             ->fetchAll(PDO::FETCH_COLUMN);
                $ins = $pdo->prepare("INSERT INTO notifications (user_id, type, title, message)
                                      VALUES (?, 'system', 'Travel Information Request', ?)");
                foreach ($staff as $sid) { $ins->execute([(int)$sid, $msg]); }
                $flash = ['success', 'Request sent. The Internationalization Office will follow up.'];
            }
        } catch (Throwable $e) {
            error_log('travel_information (request): ' . $e->getMessage());
            $flash = ['error', 'We could not send your request. Please try again.'];
        }
    }
}

/* ---------- arrival check-in ----------
   Sir Kim: "How do we know the applicant has arrived?" Once the travel details are approved and the
   arrival date has come, the participant confirms arrival here and the office is notified.
   Saved in travel_information.arrival_confirmed_at / arrival_note when those columns exist
   (see config/migration_arrival_checkin.sql); without them the staff notification is the record. */
$arrCol     = $hasCol($pdo, 'travel_information', 'arrival_confirmed_at');
$arrNoteCol = $arrCol && $hasCol($pdo, 'travel_information', 'arrival_note');
$arrTag     = $app ? '[arrival / user #' . $userId . ' / app #' . (int)$app['id'] . ']' : '';
$arrivedAt  = null;
$arrNote    = '';
$arrByOffice = false;   // true when the office recorded it (Mark arrived on the admin pages), not the participant
if ($app && $travel) {
    if ($arrCol) {
        $arrivedAt = !empty($travel['arrival_confirmed_at']) ? (string)$travel['arrival_confirmed_at'] : null;
        $arrNote   = $arrNoteCol ? (string)($travel['arrival_note'] ?? '') : '';
        if ($arrivedAt) {
            try {   // the participant's own check-in leaves a "Participant arrived" notification for staff
                $st = $pdo->prepare("SELECT 1 FROM notifications WHERE title = 'Participant arrived' AND message LIKE ? LIMIT 1");
                $st->execute(['%' . $arrTag . '%']);
                $arrByOffice = !$st->fetchColumn();
            } catch (Throwable $e) {
                $arrByOffice = false;
            }
        }
    } else {
        try {
            $st = $pdo->prepare("SELECT MIN(created_at) FROM notifications WHERE title = 'Participant arrived' AND message LIKE ?");
            $st->execute(['%' . $arrTag . '%']);
            $arrivedAt = $st->fetchColumn() ?: null;
        } catch (Throwable $e) {
            $arrivedAt = null;
        }
    }
}
$arrDate     = $travel ? $fmtDate($travel['arrival_date'] ?? null, 'Y-m-d') : null;
$arrTravelOk = $travel && (!$travelReviewOn || $trKey === 'approved');
$arrFinished = $app && (strtolower((string)$app['status']) === 'completed' || strtolower((string)($travel['travel_status'] ?? '')) === 'completed');
$arrLive     = $app && in_array(strtolower((string)$app['status']), $liveStatuses, true);
// One day early is allowed: the arrival date is local time at the destination, which can be ahead of Manila
$canArrive   = $arrLive && $arrTravelOk && !$arrivedAt && !$arrFinished && $arrDate && date('Y-m-d', strtotime('+1 day')) >= $arrDate;


if ($app && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mt_arrived'])) {
    $note = trim((string)($_POST['arrival_note'] ?? ''));
    if (!checkCsrf()) {
        $flash = ['error', 'Your session expired. Please reload the page and try again.'];
    } elseif ($arrivedAt) {
        $flash = ['info', 'You already confirmed your arrival. The office has been notified.'];
    } elseif (!$canArrive) {
        $flash = ['error', 'You can confirm your arrival once your travel details are approved and your arrival date has come.'];
    } elseif (mb_strlen($note, 'UTF-8') > 300) {
        $flash = ['error', 'Please keep your note under 300 characters.'];
    } else {
        try {
            // same columns the admin pages use (config/migration_inbound_portal.sql)
            try {
                if (!$arrCol) {
                    $pdo->exec("ALTER TABLE travel_information ADD COLUMN arrival_confirmed_at DATETIME NULL DEFAULT NULL");
                    $arrCol = true;
                }
                if (!$arrNoteCol) {
                    $pdo->exec("ALTER TABLE travel_information ADD COLUMN arrival_note VARCHAR(300) NULL DEFAULT NULL");
                    $arrNoteCol = true;
                }
            } catch (Throwable $e) {
                error_log('travel_information (arrival columns): ' . $e->getMessage());
            }
            if ($arrCol) {
                $sql = "UPDATE travel_information SET arrival_confirmed_at = NOW()" . ($arrNoteCol ? ', arrival_note = ?' : '')
                     . (array_key_exists('travel_status', $travel) ? ", travel_status = IF(LOWER(COALESCE(travel_status,'')) IN ('', 'pending'), 'traveling', travel_status)" : '')
                     . " WHERE id = ? AND user_id = ?";
                $params = $arrNoteCol ? [$note !== '' ? $note : null, (int)$travel['id'], $userId] : [(int)$travel['id'], $userId];
                $pdo->prepare($sql)->execute($params);
            }
            $name  = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
            $where = trim((string)($travel['arrival_airport'] ?? '')) ?: (string)($app['country_name'] ?? 'the destination');
            $msg   = $name . ' confirmed arrival at ' . $where . ' for ' . ($app['program_name'] ?? 'a program') . '.'
                   . ($note !== '' ? ' Note: ' . $note : '') . ' ' . $arrTag;
            $staff = $pdo->query("SELECT id FROM users WHERE user_role IN ('admin','super admin') AND status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
            $ins   = $pdo->prepare("INSERT INTO notifications (user_id, type, title, message) VALUES (?, 'system', 'Participant arrived', ?)");
            foreach ($staff as $sid) $ins->execute([(int)$sid, $msg]);

            // Arrived at the host institution = the program is ongoing (same as Mark arrived on the admin pages)
            $pdo->prepare("UPDATE applications SET status = 'traveling' WHERE id = ? AND applicant_id = ? AND LOWER(TRIM(status)) = 'approved'")
                ->execute([(int)$app['id'], $userId]);
            if (strtolower((string)$app['status']) === 'approved') $app['status'] = 'traveling';

            $arrivedAt = date('Y-m-d H:i:s');
            $arrNote   = $note;
            $canArrive = false;
            $flash = ['success', 'Arrival confirmed. The office was notified.'];
        } catch (Throwable $e) {
            error_log('travel_information (arrival): ' . $e->getMessage());
            $flash = ['error', 'We could not save your arrival. Please try again.'];
        }
    }
}

/* ---------- status + progress ---------- */
$stages = [];
$statusLabel = 'No application yet';
$statusTone  = 'pending';
$isRejected = $isApproved = false;

if ($app) {
    $appStatus    = strtolower((string)$app['status']);
    $isRejected   = $appStatus === 'rejected';
    $isApproved   = in_array($appStatus, $liveStatuses, true);
    $travelStatus = strtolower((string)($travel['travel_status'] ?? ''));
    $isCompleted  = $appStatus === 'completed' || $travelStatus === 'completed';
    $isTraveling  = $isCompleted || $appStatus === 'traveling' || $travelStatus === 'traveling' || $arrivedAt;
    $docsComplete = strtolower((string)$app['documents_status']) === 'complete';

    $stages = [
        ['Submitted',          'fa-paper-plane',        true],
        ['Under review',       'fa-magnifying-glass',   $isApproved || $isRejected || $appStatus === 'under_review'],
        ['Approved',           'fa-circle-check',       $isApproved],
        ['Documents verified', 'fa-file-circle-check',  $isApproved && $docsComplete],
        ['Travel approved',    'fa-plane-departure',    $isApproved && $travel && (!$travelReviewOn || $trKey === 'approved')],
        ['Traveling',          'fa-plane',              $isApproved && $isTraveling],
        ['Completed',          'fa-flag-checkered',     $isApproved && $isCompleted],
    ];

    if ($isRejected)            { $statusLabel = 'Application not approved'; $statusTone = 'rejected'; }
    elseif ($isCompleted)       { $statusLabel = 'Mobility completed';       $statusTone = 'approved'; }
    elseif ($arrivedAt)         { $statusLabel = 'Arrived at host';          $statusTone = 'approved'; }
    elseif ($isTraveling)       { $statusLabel = 'Traveling';                $statusTone = 'approved'; }
    elseif ($isApproved)        { $statusLabel = 'Approved';                 $statusTone = 'approved'; }
    elseif ($appStatus === 'under_review') { $statusLabel = 'Under review';  $statusTone = 'pending'; }
    else                        { $statusLabel = 'Submitted';                $statusTone = 'pending'; }
}
$firstOpen = null;
foreach ($stages as $i => $s) { if (!$s[2]) { $firstOpen = $i; break; } }
$doneCount = count(array_filter($stages, static fn($s) => $s[2]));
$pct = $stages ? (int)round($doneCount / count($stages) * 100) : 0;

/* passport (only meaningful once approved) */
/* The applicant's own passport record (Documents page) comes first; the travel record is the fallback. */
$ppRecord = null;
try {
    $ppRecord = passportLoad($pdo, (int)$userId);
} catch (Throwable $e) {
    error_log('travel_information (passport): ' . $e->getMessage());
}
$ppAvailable = $ppRecord && $ppRecord['availability'] === 'available';
$passportNo  = $isApproved ? trim((string)($ppAvailable ? $ppRecord['passport_number'] : ($travel['passport_number'] ?? ''))) : '';
$passportExp = $isApproved ? ($ppAvailable ? $ppRecord['expiry_date'] : ($travel['passport_expiry_date'] ?? null)) : null;
$passportStatusLabel = passportState($ppRecord)[1];
$passportMasked = $passportNo !== '' ? str_repeat('•', max(0, mb_strlen($passportNo) - 4)) . mb_substr($passportNo, -4) : '';
$expSoon = $passportExp && strtotime((string)$passportExp) < strtotime('+' . site_number('portal_passport_months') . ' months', strtotime((string)($app['end_date'] ?? 'now')));

$docTone = static fn(string $s): string => match (strtolower($s)) { 'approved' => 'approved', 'rejected' => 'rejected', default => 'pending' };
?>

<style>
    /* Mobility & Travel: clean style (same as Home and Documents). Scoped under .mt-page. */
    html body .mt-page, html body .mt-page * { box-sizing: border-box; }
    html body section.content-card.mt-page {
        --mt-navy: #0c1f4a; --mt-blue: #1d3f93; --mt-blue2: #2f62c9; --mt-line: #e3e9f3; --mt-tint: #eef3fb; --mt-muted-c: #64748b;
        padding: 0 !important; overflow: hidden; background: #fff !important;
        border: 1px solid var(--mt-line) !important; border-radius: 16px !important;
        box-shadow: 0 1px 2px rgba(12, 31, 74, .04), 0 8px 24px -18px rgba(12, 31, 74, .25) !important;
    }

    /* Header (white) */
    html body .mt-page .mt-header { display: flex; align-items: center; justify-content: space-between; gap: 18px; flex-wrap: wrap; padding: 22px 26px; border-bottom: 1px solid #edf1f7; background: #fff; }
    html body .mt-page .mt-head-copy { display: flex; align-items: center; gap: 16px; min-width: 0; flex: 1 1 340px; }
    html body .mt-page .mt-tile { width: 48px; height: 48px; flex: 0 0 48px; display: grid; place-items: center; border-radius: 14px; background: var(--mt-tint); color: var(--mt-blue); font-size: 1.15rem; }
    html body .mt-page .mt-header h2 { margin: 0 0 4px; color: var(--mt-navy); font-family: var(--font-heading); font-size: clamp(1.3rem, 2.2vw, 1.6rem); font-weight: 800; }
    html body .mt-page .mt-header p { margin: 0; max-width: 64ch; color: var(--mt-muted-c); font-size: .9rem; line-height: 1.55; }
    html body .mt-page .mt-header .mt-badge { padding: 7px 14px; font-size: .82rem; }

    html body .mt-page .mt-body { padding: 22px 26px 26px; }

    /* Badges */
    html body .mt-page .mt-badge { display: inline-flex; align-items: center; gap: 6px; padding: 4px 11px; border-radius: 999px; border: 1px solid transparent; font-size: .76rem; font-weight: 700; text-transform: none; letter-spacing: 0; white-space: nowrap; }
    html body .mt-page .mt-badge.approved { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
    html body .mt-page .mt-badge.pending  { background: #fffbeb; color: #92400e; border-color: #fde68a; }
    html body .mt-page .mt-badge.rejected { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }

    html body .mt-page .mt-muted { color: var(--mt-muted-c); font-size: .9rem; }
    html body .mt-page .mt-alert { display: flex; gap: 10px; align-items: flex-start; padding: 11px 14px; border-radius: 12px; margin: 0 0 16px; font-weight: 600; font-size: .88rem; border: 1px solid; line-height: 1.5; }
    html body .mt-page .mt-alert i { margin-top: 3px; }
    html body .mt-page .mt-alert.success { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
    html body .mt-page .mt-alert.error, html body .mt-page .mt-alert.rejected { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
    html body .mt-page .mt-alert.info, html body .mt-page .mt-alert.warn { background: #fffbeb; color: #92400e; border-color: #fde68a; }
    html body .mt-page .mt-alert a { color: inherit; text-decoration: underline; }

    /* Application picker */
    html body .mt-page .mt-picker { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin: 0 0 16px; }
    html body .mt-page .mt-picker label { margin: 0; font-size: .74rem; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; color: var(--mt-muted-c); }
    html body .mt-page .mt-picker select { padding: 9px 36px 9px 12px; border: 1px solid #d3ddef; border-radius: 10px; font: inherit; font-weight: 600; color: var(--mt-navy); background-color: #fff; }
    html body .mt-page .mt-picker select:focus { outline: none; border-color: var(--mt-blue2); box-shadow: 0 0 0 3px rgba(47, 98, 201, .15); }

    /* Cards */
    html body .mt-page .mt-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 360px), 1fr)); gap: 18px; margin-top: 18px; align-items: start; }
    html body .mt-page .mt-card { background: #fff; border: 1px solid var(--mt-line); border-radius: 14px; padding: 20px 22px; scroll-margin-top: calc(var(--topbar-h, 72px) + 16px); }
    html body .mt-page .mt-card.is-wide { grid-column: 1 / -1; }
    html body .mt-page .mt-card h3 { display: flex; align-items: center; flex-wrap: wrap; gap: 10px; margin: 0 0 14px; font-family: var(--font-heading); font-size: 1.04rem; font-weight: 800; color: var(--mt-navy); }
    html body .mt-page .mt-card h3 > i { width: 34px; height: 34px; flex: 0 0 34px; display: inline-grid; place-items: center; border-radius: 10px; font-size: .85rem; background: var(--mt-tint); color: var(--mt-blue); }
    html body .mt-page .mt-card h3 .mt-badge { margin-left: auto; }

    /* Fact tiles */
    html body .mt-page .mt-dl { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 200px), 1fr)); gap: 8px; margin: 0; }
    html body .mt-page .mt-dl > div { padding: 10px 12px; border-radius: 10px; background: #f8fafd; border: 1px solid #edf1f7; min-width: 0; }
    html body .mt-page .mt-dl > div.is-wide { grid-column: 1 / -1; }
    html body .mt-page .mt-dl dt { margin-bottom: 2px; font-size: .7rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--mt-muted-c); }
    html body .mt-page .mt-dl dd { margin: 0; font-weight: 700; font-size: .92rem; color: var(--mt-navy); overflow-wrap: anywhere; }
    html body .mt-page .mt-dl dd .mt-muted { font-weight: 500; font-size: .82rem; }

    /* Progress */
    html body .mt-page .mt-progress-top { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 10px; }
    html body .mt-page .mt-progress-top h3 { margin: 0; }
    html body .mt-page .mt-pct { padding: 4px 12px; border-radius: 999px; background: var(--mt-tint); color: var(--mt-blue); font-size: .8rem; font-weight: 700; }
    html body .mt-page .mt-pct b { color: var(--mt-navy); }
    html body .mt-page .mt-bar { height: 8px; background: #e7edf7; border-radius: 99px; overflow: hidden; margin-bottom: 22px; }
    html body .mt-page .mt-bar > span { display: block; height: 100%; border-radius: 99px; background: var(--mt-blue); }
    html body .mt-page .mt-steps { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(7, 1fr); gap: 6px; }
    html body .mt-page .mt-step { position: relative; text-align: center; font-size: .78rem; font-weight: 600; color: var(--mt-muted-c); }
    html body .mt-page .mt-step::before { content: ""; position: absolute; top: 18px; left: -50%; width: 100%; height: 2px; background: var(--mt-line); z-index: 0; }
    html body .mt-page .mt-step:first-child::before { display: none; }
    html body .mt-page .mt-step.done::before, html body .mt-page .mt-step.current::before { background: var(--mt-blue); }
    html body .mt-page .mt-step .dot { position: relative; z-index: 1; width: 38px; height: 38px; margin: 0 auto 8px; border-radius: 50%; display: grid; place-items: center; background: #fff; border: 2px solid var(--mt-line); color: #94a3b8; font-size: .86rem; }
    html body .mt-page .mt-step.done { color: var(--mt-navy); }
    html body .mt-page .mt-step.done .dot { background: var(--mt-blue); border-color: var(--mt-blue); color: #fff; }
    html body .mt-page .mt-step.current { color: var(--mt-blue); font-weight: 800; }
    html body .mt-page .mt-step.current .dot { background: #fff; border-color: var(--mt-blue); color: var(--mt-blue); }
    html body .mt-page .mt-step.failed { color: #b91c1c; }
    html body .mt-page .mt-step.failed .dot { background: #fef2f2; border-color: #dc2626; color: #dc2626; }

    /* Flight route strip (plain blue banner) */
    html body .mt-page .mt-route { display: grid; grid-template-columns: 1fr auto 1fr; align-items: center; gap: 16px; margin: 0 0 12px; padding: 16px 18px; border-radius: 12px; color: #fff; background: linear-gradient(135deg, #1d3f93, #2f62c9); }
    html body .mt-page .mt-route small { display: block; font-size: .66rem; font-weight: 800; letter-spacing: .1em; text-transform: uppercase; color: #f6cf6b; }
    html body .mt-page .mt-route b { display: block; margin-top: 3px; font-family: var(--font-heading); font-size: 1.02rem; overflow-wrap: anywhere; }
    html body .mt-page .mt-route span { display: block; margin-top: 3px; font-size: .8rem; color: rgba(255, 255, 255, .85); }
    html body .mt-page .mt-route .to { text-align: right; }
    html body .mt-page .mt-plane { display: flex; align-items: center; gap: 6px; color: #f6cf6b; font-size: 1.1rem; }
    html body .mt-page .mt-plane::before, html body .mt-page .mt-plane::after { content: ''; width: 24px; border-top: 2px dashed rgba(255, 255, 255, .5); }

    /* Documents table */
    html body .mt-page .mt-table-wrap { overflow-x: auto; border: 1px solid var(--mt-line); border-radius: 12px; }
    html body .mt-page .mt-table { width: 100%; border-collapse: collapse; font-size: .88rem; }
    html body .mt-page .mt-table th, html body .mt-page .mt-table td { text-align: left; padding: 10px 14px; border-bottom: 1px solid #edf1f7; white-space: nowrap; }
    html body .mt-page .mt-table tbody tr:last-child td { border-bottom: 0; }
    html body .mt-page .mt-table tbody tr:hover { background: #f8fafd; }
    html body .mt-page .mt-table th { background: #f8fafd; color: var(--mt-muted-c); font-size: .7rem; font-weight: 800; text-transform: uppercase; letter-spacing: .06em; }
    html body .mt-page .mt-table td:first-child { font-weight: 700; color: var(--mt-navy); }
    html body .mt-page .mt-link { display: inline-flex; align-items: center; gap: 6px; font-weight: 700; color: var(--mt-blue); }
    html body .mt-page .mt-link:hover { color: var(--mt-blue2); text-decoration: underline; }
    html body .mt-page .mt-table .mt-link, html body .mt-page .mt-dl .mt-link { padding: 4px 11px; border-radius: 8px; background: #fff; border: 1px solid #c4d2ec; text-decoration: none; font-size: .78rem; }
    html body .mt-page .mt-table .mt-link:hover, html body .mt-page .mt-dl .mt-link:hover { background: var(--mt-blue); border-color: var(--mt-blue); color: #fff; }

    /* Forms */
    html body .mt-page .mt-form label { display: block; margin: 0 0 6px; font-size: .82rem; font-weight: 700; color: var(--mt-navy); }
    html body .mt-page .mt-form select, html body .mt-page .mt-form textarea,
    html body .mt-page .mt-form input[type=date], html body .mt-page .mt-form input[type=time], html body .mt-page .mt-form input[type=text] {
        width: 100%; padding: 10px 12px; margin-bottom: 12px; border: 1px solid #d3ddef; border-radius: 10px;
        font: inherit; font-size: .9rem; background: #fff; color: var(--mt-navy); transition: border-color .2s, box-shadow .2s;
    }
    html body .mt-page .mt-form :is(select, textarea, input[type=date], input[type=time], input[type=text]):focus { outline: none; border-color: var(--mt-blue2); box-shadow: 0 0 0 3px rgba(47, 98, 201, .15); }
    html body .mt-page .mt-form textarea { resize: vertical; min-height: 76px; }
    html body .mt-page .mt-form input[type=file] { width: 100%; margin-bottom: 6px; font: inherit; font-size: .84rem; color: var(--mt-muted-c); }
    html body .mt-page .mt-form input[type=file]::file-selector-button { margin-right: 10px; padding: 8px 14px; border: 1px solid #c4d2ec; border-radius: 8px; cursor: pointer; background: #fff; color: var(--mt-blue); font: 700 .82rem var(--font-heading); }
    html body .mt-page .mt-form small { display: block; margin: 0 0 10px; font-size: .78rem; }
    html body .mt-page .mt-form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 0 14px; }
    html body .mt-page .mt-form-grid .wide { grid-column: 1 / -1; }
    html body .mt-page .mt-opt { color: var(--mt-muted-c); font-weight: 500; }
    html body .mt-page .mt-counter { display: block; margin: -6px 0 12px; text-align: right; font-size: .76rem; color: var(--mt-muted-c); font-variant-numeric: tabular-nums; }
    html body .mt-page .mt-btn { display: inline-flex; align-items: center; gap: 8px; padding: 10px 20px; border: 0; border-radius: 10px; cursor: pointer; background: var(--mt-blue); color: #fff; font-family: var(--font-heading); font-weight: 700; font-size: .88rem; transition: background .2s; text-decoration: none; }
    html body .mt-page .mt-btn i { color: #f6cf6b; }
    html body .mt-page .mt-btn:hover { background: var(--mt-blue2); color: #fff; }
    html body .mt-page .mt-btn.is-gold { background: var(--mt-blue); color: #fff; }
    html body .mt-page .mt-btn.is-green { background: #16a34a; }
    html body .mt-page .mt-btn.is-green i { color: #fff; }
    html body .mt-page .mt-btn.is-green:hover { background: #15803d; }
    html body .mt-page .mt-reveal { margin-left: 8px; padding: 2px 10px; border-radius: 8px; background: #fff; border: 1px solid #c4d2ec; color: var(--mt-blue); font-size: .74rem; font-weight: 700; cursor: pointer; }
    html body .mt-page .mt-reveal:hover { background: var(--mt-blue); color: #fff; }

    html body .mt-page .mt-travel-form { margin-top: 14px; padding: 14px 16px; border-radius: 12px; background: #f8fafd; border: 1px dashed #c4d2ec; }
    html body .mt-page .mt-travel-form summary { display: inline-flex; align-items: center; gap: 8px; padding: 7px 14px; border-radius: 8px; cursor: pointer; list-style: none; background: #fff; color: var(--mt-blue); font-weight: 700; font-size: .86rem; border: 1px solid #c4d2ec; }
    html body .mt-page .mt-travel-form summary::-webkit-details-marker { display: none; }
    html body .mt-page .mt-travel-form summary::before { content: "+"; font-weight: 800; }
    html body .mt-page .mt-travel-form[open] summary { margin-bottom: 14px; }
    html body .mt-page .mt-travel-form[open] summary::before { content: "–"; }

    /* Arrival check-in */
    html body .mt-page .mt-arrived { display: flex; gap: 12px; align-items: flex-start; padding: 14px 16px; border-radius: 12px; background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; font-size: .9rem; line-height: 1.5; }
    html body .mt-page .mt-arrived i { margin-top: 2px; font-size: 1.1rem; color: #16a34a; }
    html body .mt-page .mt-arrived strong { display: block; color: #047857; }

    /* Quiet "saved" line (fades out) */
    html body .mt-page .mt-saved { display: flex; align-items: center; gap: 8px; margin: 0 0 14px; font-size: .88rem; font-weight: 600; color: #047857; transition: opacity .6s; }
    html body .mt-page .mt-saved i { color: #16a34a; }
    html body .mt-page .mt-saved.is-gone { opacity: 0; }

    /* Empty state */
    html body .mt-page .mt-empty { text-align: center; padding: 40px 24px; background: #f8fafd; border-radius: 14px; border: 1px dashed #cbd5e1; }
    html body .mt-page .mt-empty-icon { width: 60px; height: 60px; margin: 0 auto 12px; display: grid; place-items: center; border-radius: 14px; font-size: 1.4rem; background: var(--mt-tint); color: var(--mt-blue); }
    html body .mt-page .mt-empty h4 { margin: 0 0 6px; font: 800 1.15rem var(--font-heading); color: var(--mt-navy); }
    html body .mt-page .mt-empty p { max-width: 420px; margin: 0 auto 18px; }

    html body .mt-page a:focus-visible, html body .mt-page button:focus-visible { outline: 3px solid #f6cf6b; outline-offset: 2px; }

    @media (max-width: 860px) {
        html body .mt-page .mt-steps { grid-template-columns: 1fr; gap: 10px; }
        html body .mt-page .mt-step { display: flex; align-items: center; gap: 12px; text-align: left; }
        html body .mt-page .mt-step::before { display: none; }
        html body .mt-page .mt-step .dot { margin: 0; flex: 0 0 38px; }
    }
    @media (max-width: 640px) {
        html body .mt-page .mt-header { padding: 18px 16px; }
        html body .mt-page .mt-body { padding: 16px 14px 20px; }
        html body .mt-page .mt-card { padding: 16px 14px; }
        html body .mt-page .mt-form-grid { grid-template-columns: 1fr; }
        html body .mt-page .mt-route { grid-template-columns: 1fr; }
        html body .mt-page .mt-route .to { text-align: left; }
        html body .mt-page .mt-plane { transform: rotate(90deg); justify-self: start; }
        html body .mt-page .mt-btn { width: 100%; justify-content: center; }
    }
</style>


<?php
$statusIcon = $statusTone === 'approved' ? 'fa-circle-check' : ($statusTone === 'rejected' ? 'fa-circle-xmark' : 'fa-clock');
$flashIcon  = static fn(string $t): string => match ($t) { 'success' => 'fa-circle-check', 'error' => 'fa-triangle-exclamation', default => 'fa-circle-info' };
?>
<section class="content-card mt-page">
    <div class="mt-header">
        <div class="mt-head-copy">
            <div class="mt-tile" aria-hidden="true"><i class="fa-solid fa-plane-departure"></i></div>
            <div>
                <h2>Mobility &amp; Travel</h2>
                <p><?= h(site_text('portal_intro_travel')) ?></p>
            </div>
        </div>
        <?php if ($app): ?>
            <span class="mt-badge <?= h($statusTone) ?>">
                <i class="fa-solid <?= $statusIcon ?>" aria-hidden="true"></i>
                <?= h($statusLabel) ?>
            </span>
        <?php endif; ?>
    </div>

    <div class="mt-body">
    <?php if ($flash && $flash[0] === 'success'): ?>
        <div class="mt-saved" id="mtSaved" role="status"><i class="fa-solid fa-check" aria-hidden="true"></i> <?= h($flash[1]) ?></div>
    <?php elseif ($flash): ?>
        <div class="mt-alert <?= h($flash[0]) ?>" role="status"><i class="fa-solid <?= $flashIcon($flash[0]) ?>" aria-hidden="true"></i><span><?= h($flash[1]) ?></span></div>
    <?php endif; ?>

    <?php if (!$app): ?>
        <div class="mt-empty">
            <div class="mt-empty-icon" aria-hidden="true"><i class="fa-solid fa-plane-departure"></i></div>
            <h4>No mobility record yet</h4>
            <p class="mt-muted">Once you apply to a program and it is approved, your mobility and travel information will appear here.</p>
            <a class="mt-btn is-gold" href="dashboard.php?page=available_programs"><i class="fa-solid fa-globe" aria-hidden="true"></i> Browse Programs</a>
        </div>
    <?php else: ?>

        <?php if (count($apps) > 1): ?>
            <form class="mt-picker" method="get" action="dashboard.php">
                <input type="hidden" name="page" value="travel_information">
                <label for="mtApp">Application</label>
                <select id="mtApp" name="id" onchange="this.form.submit()">
                    <?php foreach ($apps as $a): ?>
                        <option value="<?= (int)$a['id'] ?>" <?= (int)$a['id'] === (int)$app['id'] ? 'selected' : '' ?>>
                            <?= h($a['program_name'] ?? 'Program') ?> — <?= h(ucfirst(str_replace('_', ' ', (string)$a['status'] ?: 'unknown'))) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <noscript><button class="mt-btn" type="submit">View</button></noscript>
            </form>
        <?php endif; ?>

        <?php if ($isRejected): ?>
            <div class="mt-alert rejected"><i class="fa-solid fa-circle-xmark" aria-hidden="true"></i>
                <span>This application was not approved, so there is no mobility or travel information to show.
                <a href="?page=my_application_detail&id=<?= (int)$app['id'] ?>">See application details</a>.</span></div>
        <?php endif; ?>

        <!-- Progress -->
        <div class="mt-card" id="mobility-progress">
            <div class="mt-progress-top">
                <h3><i class="fa-solid fa-route" aria-hidden="true"></i> Mobility progress</h3>
                <span class="mt-pct"><b><?= (int)$doneCount ?></b> of <?= count($stages) ?> steps · <?= (int)$pct ?>%</span>
            </div>
            <div class="mt-bar" role="progressbar" aria-label="Mobility progress" aria-valuenow="<?= (int)$pct ?>" aria-valuemin="0" aria-valuemax="100"><span style="width:<?= (int)$pct ?>%"></span></div>
            <ol class="mt-steps">
                <?php foreach ($stages as $i => [$label, $icon, $done]):
                    $cls = $done ? 'done' : (($i === $firstOpen && !$isRejected) ? 'current' : '');
                    if ($isRejected && $i === 2) { $cls = 'failed'; $icon = 'fa-circle-xmark'; $label = 'Not approved'; }
                ?>
                    <li class="mt-step <?= $cls ?>"<?= $cls === 'current' ? ' aria-current="step"' : '' ?>>
                        <div class="dot" aria-hidden="true"><i class="fa-solid <?= h($icon) ?>"></i></div>
                        <span><?= h($label) ?></span>
                    </li>
                <?php endforeach; ?>
            </ol>
        </div>

        <?php if ($isApproved): ?>
        <div class="mt-grid">
            <!-- Approved mobility information -->
            <div class="mt-card" id="mobility-info">
                <h3><i class="fa-solid fa-earth-asia" aria-hidden="true"></i> Approved mobility information</h3>
                <dl class="mt-dl">
                    <div class="is-wide"><dt>Program</dt><dd><?= h($app['program_name'] ?? '—') ?></dd></div>
                    <div><dt>Type</dt><dd><?= h($app['mobility_type'] ?? '—') ?></dd></div>
                    <div><dt>Country</dt><dd><?= h($app['country_name'] ?? '—') ?></dd></div>
                    <div class="is-wide"><dt>Host institution</dt><dd><?= h($app['partner_institution'] ?? '—') ?></dd></div>
                    <div><dt>Program dates</dt>
                        <dd><?php
                            $s = $fmtDate($app['start_date']); $e = $fmtDate($app['end_date']);
                            echo $s ? h($s . ($e ? ' – ' . $e : '')) : 'Dates pending';
                        ?></dd></div>
                    <?php if (!empty($app['semester']) || !empty($app['school_year'])): ?>
                        <div><dt>Term</dt><dd><?= h(trim(($app['semester'] ?? '') . ' ' . ($app['school_year'] ?? ''))) ?></dd></div>
                    <?php endif; ?>
                    <div><dt>Approved on</dt><dd><?= h($fmtDate($app['approval_date']) ?? $fmtDate($app['reviewed_at']) ?? '—') ?></dd></div>
                    <div><dt>Mobility status</dt><dd><span class="mt-badge <?= h($statusTone) ?>"><i class="fa-solid <?= $statusIcon ?>" aria-hidden="true"></i> <?= h($statusLabel) ?></span></dd></div>
                </dl>
            </div>

            <!-- Travel information -->
            <div class="mt-card" id="travel-info">
                <h3><i class="fa-solid fa-plane-departure" aria-hidden="true"></i> Travel requirements
                    <?php if ($travelReviewOn): ?>
                        <span class="mt-badge <?= $trKey === 'approved' ? 'approved' : ($trKey === 'incomplete' ? 'rejected' : 'pending') ?>"><i class="fa-solid <?= h($trIcon) ?>" aria-hidden="true"></i> <?= h($trLabel) ?></span>
                    <?php endif; ?>
                </h3>
                <?php if ($travelReviewOn && $trKey === 'incomplete'): ?>
                    <div class="mt-alert rejected" role="alert"><i class="fa-solid fa-comment-dots" aria-hidden="true"></i>
                        <span><strong>Feedback from the office:</strong>
                        <?= h(($travel['review_remark'] ?? '') !== '' ? $travel['review_remark'] : 'Incomplete – please comply.') ?>
                        Correct the details below and submit again.</span>
                    </div>
                <?php elseif ($travelReviewOn && $trKey === 'pending'): ?>
                    <div class="mt-alert info"><i class="fa-solid fa-clock" aria-hidden="true"></i><span>Submitted. The Internationalization Office is reviewing your travel details.</span></div>
                <?php endif; ?>
                <?php foreach ($travelErrors as $te): ?>
                    <div class="mt-alert error" role="alert"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><span><?= h($te) ?></span></div>
                <?php endforeach; ?>
                <?php if ($travel): ?>
                    <?php
                    /* Details the Internationalization Office adds on its Travel Information page */
                    $tDest = implode(', ', array_filter([trim((string)($travel['destination_city'] ?? '')), trim((string)($travel['destination_country'] ?? ''))]));
                    $tRet  = trim(($fmtDate($travel['return_date'] ?? null) ?? '') . ' ' . ($fmtTime($travel['return_time'] ?? null) ?? ''));
                    $tDep  = trim(($fmtDate($travel['departure_date']) ?? '—') . ' · ' . ($fmtTime($travel['departure_time']) ?? ''), ' ·');
                    $tArr  = trim(($fmtDate($travel['arrival_date']) ?? '—') . ' · ' . ($fmtTime($travel['arrival_time']) ?? ''), ' ·');
                    $tStat = strtolower((string)($travel['travel_status'] ?? ''));
                    ?>
                    <div class="mt-route" aria-label="Flight route">
                        <div><small>From</small><b><?= h($travel['departure_airport'] ?: 'Airport not specified') ?></b><span><?= h($tDep) ?></span></div>
                        <div class="mt-plane" aria-hidden="true"><i class="fa-solid fa-plane"></i></div>
                        <div class="to"><small>To</small><b><?= h($travel['arrival_airport'] ?: 'Airport not specified') ?></b><span><?= h($tArr) ?></span></div>
                    </div>
                    <dl class="mt-dl">
                        <?php if ($tDest !== ''): ?><div><dt>Destination</dt><dd><?= h($tDest) ?></dd></div><?php endif; ?>
                        <?php if (!empty($travel['host_institution'])): ?><div><dt>Host institution</dt><dd><?= h($travel['host_institution']) ?></dd></div><?php endif; ?>
                        <?php if (!empty($travel['airline'])): ?><div><dt>Airline</dt><dd><?= h($travel['airline']) ?></dd></div><?php endif; ?>
                        <div><dt>Flight number</dt><dd><?= h(($travel['flight_number'] ?? '') ?: 'Not provided (optional)') ?></dd></div>
                        <?php if (!empty($travel['booking_reference'])): ?><div><dt>Booking reference</dt><dd><?= h($travel['booking_reference']) ?></dd></div><?php endif; ?>
                        <?php if ($tRet !== '' || !empty($travel['return_flight_number'])): ?>
                            <div><dt>Return</dt>
                                <dd><?= h($tRet !== '' ? $tRet : 'Date to be confirmed') ?><?php if (!empty($travel['return_flight_number'])): ?><br>
                                    <span class="mt-muted">Flight <?= h($travel['return_flight_number']) ?></span><?php endif; ?></dd></div>
                        <?php endif; ?>
                        <?php if (isset($travel['travel_status'])): ?>
                            <div><dt>Travel status</dt>
                                <dd><span class="mt-badge <?= $tStat === 'rejected' ? 'rejected' : ($tStat === 'pending' ? 'pending' : 'approved') ?>"><?= h(ucfirst($tStat)) ?></span></dd></div>
                        <?php endif; ?>
                        <?php if (!empty($travel['itinerary_path'])): ?>
                            <div><dt>Travel document</dt>
                                <dd><a class="mt-link" href="dashboard.php?page=travel_information&amp;download_type=travel_doc&amp;id=<?= (int)$travel['id'] ?>" target="_blank" rel="noopener"><i class="fa-solid fa-eye" aria-hidden="true"></i> View</a></dd></div>
                        <?php endif; ?>
                        <?php if (!empty($travel['remarks'])): ?>
                            <div class="is-wide"><dt>Notes from the office</dt><dd style="white-space:pre-line; font-weight:500"><?= h($travel['remarks']) ?></dd></div>
                        <?php endif; ?>
                    </dl>
                <?php elseif (!$travelReviewOn): ?>
                    <p class="mt-muted">Your flight details have not been filed yet. Staff will add them once travel is arranged. You can ask for them below.</p>
                <?php endif; ?>

                <?php if ($travelReviewOn && $trKey !== 'approved'): ?>
                    <details class="mt-travel-form" <?= (!$travel || $trKey === 'incomplete' || $travelErrors) ? 'open' : '' ?>>
                        <summary><?= $travel ? 'Update and resubmit travel details' : 'Submit your travel details' ?></summary>
                        <form class="mt-form" method="post" enctype="multipart/form-data" action="dashboard.php?page=travel_information&amp;id=<?= (int)$app['id'] ?>#travel-info">
                            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
                            <div class="mt-form-grid">
                                <div><label for="tf_dep_date">Departure date *</label><input type="date" id="tf_dep_date" name="departure_date" required value="<?= h($travelForm['departure_date']) ?>"></div>
                                <div><label for="tf_dep_time">Departure time</label><input type="time" id="tf_dep_time" name="departure_time" value="<?= h($travelForm['departure_time']) ?>"></div>
                                <div class="wide"><label for="tf_dep_air">Departure airport</label><input type="text" id="tf_dep_air" name="departure_airport" maxlength="150" value="<?= h($travelForm['departure_airport']) ?>" placeholder="e.g. Clark International Airport (CRK)"></div>
                                <div><label for="tf_arr_date">Arrival date *</label><input type="date" id="tf_arr_date" name="arrival_date" required value="<?= h($travelForm['arrival_date']) ?>"></div>
                                <div><label for="tf_arr_time">Arrival time</label><input type="time" id="tf_arr_time" name="arrival_time" value="<?= h($travelForm['arrival_time']) ?>"></div>
                                <div class="wide"><label for="tf_arr_air">Arrival airport</label><input type="text" id="tf_arr_air" name="arrival_airport" maxlength="150" value="<?= h($travelForm['arrival_airport']) ?>" placeholder="e.g. Narita International Airport (NRT)"></div>
                                <div class="wide"><label for="tf_flight">Flight number <span class="mt-opt">(optional)</span></label><input type="text" id="tf_flight" name="flight_number" maxlength="50" value="<?= h($travelForm['flight_number']) ?>" placeholder="e.g. PR 432 — leave blank if not yet known"></div>
                                <div class="wide"><label for="tf_doc">Travel document <?= empty($travel['itinerary_path']) ? '*' : '<span class="mt-opt">(upload only to replace)</span>' ?></label>
                                    <input type="file" id="tf_doc" name="travel_document" accept="application/pdf,.pdf,image/jpeg,.jpg,.jpeg,image/png,.png" <?= empty($travel['itinerary_path']) ? 'required' : '' ?>>
                                    <small class="mt-muted">E-ticket, flight itinerary or travel authority. PDF, JPG or PNG, up to 5 MB.</small></div>
                            </div>
                            <button type="submit" name="travel_submit" value="1" class="mt-btn"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Submit for review</button>
                        </form>
                    </details>
                <?php endif; ?>
            </div>

            <!-- Arrival check-in -->
            <div class="mt-card" id="arrival-checkin">
                <h3><i class="fa-solid fa-location-dot" aria-hidden="true"></i> Arrival check-in
                    <span class="mt-badge <?= $arrivedAt ? 'approved' : 'pending' ?>"><i class="fa-solid <?= $arrivedAt ? 'fa-circle-check' : 'fa-clock' ?>" aria-hidden="true"></i> <?= $arrivedAt ? 'Arrived' : 'Not yet' ?></span>
                </h3>
                <?php if ($arrivedAt): ?>
                    <div class="mt-arrived" role="status"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                        <?php if ($arrByOffice): ?>
                            <span><strong>Your arrival was recorded on <?= h($fmtDate($arrivedAt, 'M j, Y g:i A') ?? '') ?>.</strong>
                            The Internationalization Office confirmed that you are at your host institution.</span>
                        <?php else: ?>
                            <span><strong>You confirmed your arrival on <?= h($fmtDate($arrivedAt, 'M j, Y g:i A') ?? '') ?>.</strong>
                            The Internationalization Office was notified.<?= $arrNote !== '' ? ' Your note: “' . h($arrNote) . '”' : '' ?></span>
                        <?php endif; ?>
                    </div>
                <?php elseif ($canArrive): ?>
                    <p class="mt-muted" style="margin:-4px 0 12px;">Arrived safely? Let the Internationalization Office know so they can confirm you are at your host institution.</p>
                    <form class="mt-form" method="post" action="dashboard.php?page=travel_information&amp;id=<?= (int)$app['id'] ?>#arrival-checkin"
                          data-confirm="Confirm that you have arrived? The office will be notified.">
                        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
                        <label for="mtArrNote">Note <span class="mt-opt">(optional)</span></label>
                        <textarea id="mtArrNote" name="arrival_note" maxlength="300" rows="2" placeholder="e.g. Arrived safely and checked in at the university dormitory"></textarea>
                        <button type="submit" name="mt_arrived" value="1" class="mt-btn is-green"><i class="fa-solid fa-location-dot" aria-hidden="true"></i> I have arrived</button>
                    </form>
                <?php elseif ($arrFinished): ?>
                    <p class="mt-muted">Your mobility is completed.</p>
                <?php elseif (!$arrTravelOk): ?>
                    <p class="mt-muted">You can check in here once your travel details are <?= $travel ? 'approved by the office' : 'submitted and approved' ?>.</p>
                <?php elseif (!$arrDate): ?>
                    <p class="mt-muted">Your arrival date is not set yet. It is needed before you can check in.</p>
                <?php else: ?>
                    <p class="mt-muted">You can check in here from your arrival date, <strong><?= h($fmtDate($arrDate)) ?></strong>. If you can't, tell the office and they will record it for you.</p>
                <?php endif; ?>
            </div>

            <!-- Passport -->
            <div class="mt-card" id="passport">
                <h3><i class="fa-solid fa-passport" aria-hidden="true"></i> Passport details</h3>
                <?php if ($passportNo !== '' || $passportExp): ?>
                    <dl class="mt-dl">
                        <div><dt>Passport no.</dt>
                            <dd>
                                <span id="mtPassNo" data-masked="<?= h($passportMasked) ?>" data-full="<?= h($passportNo) ?>"><?= h($passportMasked ?: '—') ?></span>
                                <?php if ($passportNo !== ''): ?>
                                    <button type="button" class="mt-reveal" id="mtReveal" aria-controls="mtPassNo" aria-pressed="false">Show</button>
                                <?php endif; ?>
                            </dd></div>
                        <div><dt>Expiry date</dt><dd><?= h($fmtDate($passportExp) ?? '—') ?></dd></div>
                        <?php if ($ppRecord): ?><div><dt>Status</dt><dd><?= h($passportStatusLabel) ?></dd></div><?php endif; ?>
                    </dl>
                    <?php if ($expSoon): ?>
                        <div class="mt-alert warn" style="margin:14px 0 0"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><span>Your passport expires within <?= (int)site_number('portal_passport_months') ?> months of your program end date. Many host countries require at least <?= (int)site_number('portal_passport_months') ?> months of validity, so consider renewing.</span></div>
                    <?php endif; ?>
                <?php elseif ($ppRecord && $ppRecord['availability'] === 'pending'): ?>
                    <p class="mt-muted">Passport still pending<?= !empty($ppRecord['expected_release_date']) ? ' (expected ' . h($fmtDate($ppRecord['expected_release_date'])) . ')' : '' ?>.
                        <a class="mt-link" href="?page=documents&application=<?= (int)$app['id'] ?>#passport">Update it</a> once you receive it.</p>
                <?php else: ?>
                    <p class="mt-muted">No passport details are on file yet. <a class="mt-link" href="?page=documents&application=<?= (int)$app['id'] ?>#passport">Add them on the Documents page</a>.</p>
                <?php endif; ?>
            </div>

            <!-- Documents -->
            <div class="mt-card" id="travel-documents">
                <h3><i class="fa-solid fa-folder-open" aria-hidden="true"></i> Travel &amp; passport documents</h3>
                <?php if ($docs): ?>
                    <div class="mt-table-wrap">
                        <table class="mt-table">
                            <thead><tr><th scope="col">Document</th><th scope="col">Status</th><th scope="col">Uploaded</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
                            <tbody>
                            <?php foreach ($docs as $d): ?>
                                <tr>
                                    <td><?= h($d['requirement_name']) ?></td>
                                    <td><span class="mt-badge <?= $docTone((string)$d['status']) ?>"><?= h(ucfirst((string)$d['status'])) ?></span></td>
                                    <td><?= h($fmtDate($d['uploaded_at']) ?? '—') ?></td>
                                    <td><a class="mt-link" href="?page=documents&amp;download_type=user_doc&amp;id=<?= (int)$d['requirement_id'] ?>&amp;application=<?= (int)$app['id'] ?>" target="_blank" rel="noopener" aria-label="View <?= h($d['requirement_name']) ?>"><i class="fa-solid fa-eye" aria-hidden="true"></i> View</a></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <p class="mt-muted">No travel or passport documents uploaded yet.
                        <a class="mt-link" href="?page=documents&application=<?= (int)$app['id'] ?>#required-documents">Go to Documents</a>.</p>
                <?php endif; ?>
            </div>

            <!-- Request -->
            <div class="mt-card is-wide" id="request-info">
                <h3><i class="fa-solid fa-headset" aria-hidden="true"></i> Request information</h3>
                <p class="mt-muted" style="margin:-6px 0 14px;">Missing or out-of-date? Send a request and the Internationalization Office will be notified.</p>
                <form class="mt-form" method="post" action="dashboard.php?page=travel_information&amp;id=<?= (int)$app['id'] ?>#request-info">
                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
                    <div class="mt-form-grid">
                        <div>
                            <label for="mtType">What do you need?</label>
                            <select id="mtType" name="request_type" required>
                                <?php foreach ($requestTypes as $k => $label): ?>
                                    <option value="<?= h($k) ?>"><?= h($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label for="mtNote">Note <span class="mt-opt">(optional)</span></label>
                            <textarea id="mtNote" name="request_note" maxlength="300" rows="2" placeholder="e.g. My flight changed to Dec 2"></textarea>
                            <span class="mt-counter" id="mtNoteCount" aria-live="polite">0 / 300</span>
                        </div>
                    </div>
                    <button type="submit" name="mt_request" value="1" class="mt-btn"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Send request</button>
                </form>
            </div>
        </div>

        <script>
        (function () {
            /* Show / hide the full passport number */
            var b = document.getElementById('mtReveal'), s = document.getElementById('mtPassNo');
            if (b && s) {
                b.addEventListener('click', function () {
                    var show = b.getAttribute('aria-pressed') !== 'true';
                    s.textContent = show ? s.dataset.full : s.dataset.masked;
                    b.textContent = show ? 'Hide' : 'Show';
                    b.setAttribute('aria-pressed', show ? 'true' : 'false');
                });
            }
            /* Confirmation before checking in */
            document.querySelectorAll('.mt-page form[data-confirm]').forEach(function (f) {
                f.addEventListener('submit', function (e) { if (!window.confirm(f.dataset.confirm)) e.preventDefault(); });
            });
            /* Request note counter */
            var n = document.getElementById('mtNote'), c = document.getElementById('mtNoteCount');
            if (n && c) n.addEventListener('input', function () { c.textContent = n.value.length + ' / 300'; });
        })();
        </script>
        <?php else: ?>
            <?php if (!$isRejected): ?>
                <div class="mt-alert info" style="margin-top:18px"><i class="fa-solid fa-lock" aria-hidden="true"></i><span>Mobility, travel and passport details are shown here once your application is approved.</span></div>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
    </div>
</section>
<script>
(function () {
    var saved = document.getElementById('mtSaved');
    if (saved) setTimeout(function () { saved.classList.add('is-gone'); setTimeout(function () { saved.remove(); }, 700); }, 4000);
})();
</script>