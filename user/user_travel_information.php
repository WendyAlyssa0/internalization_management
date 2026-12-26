<?php
/**
 * user/user_travel_information.php  —  "Mobility & Travel" (participant view)
 *
 * Loaded by user/user_dashboard.php (?page=travel_information), which supplies
 * $pdo, $userId, $user, h() and checkCsrf().
 *
 *  1. Approved mobility information + current mobility status
 *  2. Travel information (flight itinerary) and passport details / documents
 *  3. Progress through the mobility process
 *  4. A "request" form that notifies staff when something is missing
 */
if (!isset($pdo, $userId) || !($pdo instanceof PDO)) {
    header('Location: user_dashboard.php?page=travel_information');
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
   (see database/migrations/migration_arrival_checkin.sql); without them the staff notification is the record. */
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
            // same columns the admin pages use (database/migrations/migration_inbound_portal.sql)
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

/* ---------- what the page says ---------- */
require_once __DIR__ . '/../config/trip_ui.php';
$place   = trim((string)($app['country_name'] ?? ''));
$program = (string)($app['program_name'] ?? 'your program');
$canFile = $app && $isApproved && $travelReviewOn && $trKey !== 'approved';         // the applicant may send travel details
$showForm = $canFile && (!$travel || $trKey === 'incomplete' || $travelErrors);     // else the form is under "Change..."
if (!$app) {
    $banner = ['title' => ['Your', 'travel', ''], 'text' => site_text('portal_intro_travel'), 'button' => ['?page=available_programs', 'Browse programs']];
} else {
    $next = match (true) {
        $isRejected               => 'This application was not approved, so there is no travel to show.',
        !$isApproved              => 'Travel opens after the office approves your application.',
        $isCompleted              => 'Your mobility is completed. Welcome back!',
        (bool)$arrivedAt          => 'You arrived. Enjoy your program!',
        !$travelReviewOn          => $travel ? 'Your flight details are below.' : 'The office will add your flight details.',
        !$travel                  => 'Next: add your flight and travel document.',
        $trKey === 'incomplete'   => 'Next: correct your travel details and send them again.',
        $trKey === 'pending'      => 'The office is checking your travel details.',
        $canArrive                => 'Next: tell the office when you arrive.',
        default                   => 'Your travel details are approved.',
    };
    $steps = [];
    foreach ($stages as $i => [$label, $icon, $done]) {
        $state = $done ? 'done' : (($i === $firstOpen && !$isRejected) ? 'now' : '');
        if ($isRejected && $i === 2) { $state = 'fail'; $icon = 'fa-xmark'; $label = 'Not approved'; }
        $steps[] = [$label, $icon, $state];
    }
    $banner = [
        'tag'   => $isRejected ? 'Not approved' : $doneCount . ' of ' . count($stages) . ' steps',
        'title' => $isRejected ? ['Not approved for', $program, ''] : ($place !== '' ? ['Your trip to', $place, ''] : ['Your trip for', $program, '']),
        'text'  => $next, 'to' => $place, 'steps' => $steps,
    ];
}
$shortWhen = static fn($d, $t): string => trim(($fmtDate($d, 'M j') ?? '') . ($d && $t ? ', ' : '') . ($fmtTime($t) ?? '')) ?: '—';
?>
<?= tripAssets() ?>

<link rel="stylesheet" href="../asset/css/user/user_travel_information.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/user_travel_information.css') ?>">

<section class="tp mt-page">
    <?php if ($flash): ?>
        <div class="u-note <?= ['success' => 'is-ok', 'error' => 'is-bad'][$flash[0]] ?? '' ?>" role="status"><i class="fa-solid <?= ['success' => 'fa-circle-check', 'error' => 'fa-triangle-exclamation'][$flash[0]] ?? 'fa-circle-info' ?>" aria-hidden="true"></i><span><?= h($flash[1]) ?></span></div>
    <?php endif; ?>
    <?= tripApps(array_map(static fn($a) => ['?page=travel_information&id=' . (int)$a['id'], $a['program_name'] ?? 'Program',
        ucfirst(str_replace('_', ' ', (string)$a['status'] ?: 'unknown')), (int)$a['id'] === (int)$app['id']], $apps)) ?>
    <?= tripBanner($banner) ?>

    <?php if (!$app): ?>
        <div class="u-note"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><span>There is nothing here yet. After you apply and the office approves you, add your flight here.</span></div>
    <?php elseif (!$isApproved): ?>
            <div class="u-note<?= $isRejected ? ' is-bad' : '' ?>"><i class="fa-solid <?= $isRejected ? 'fa-circle-xmark' : 'fa-lock' ?>" aria-hidden="true"></i>
                <span><?= $isRejected ? 'You can still apply for another program.' : 'Your flight, passport and travel documents will show here after approval.' ?>
                <a href="?page=my_application_detail&id=<?= (int)$app['id'] ?>">See your application</a></span></div>
    <?php else: ?>

    <div class="u-two mt-grid">
        <div class="u-col">
            <!-- Travel details -->
            <section class="u-card mt-first" id="travel-info" aria-labelledby="ti-h">
                <div class="u-head">
                    <div>
                        <h3 id="ti-h">Your <em>travel details</em></h3>
                        <p class="u-s"><?= $showForm ? 'Fill this in after you book your flight.' : ($travel ? 'What the office has on file.' : 'Staff will add them once travel is arranged.') ?></p>
                    </div>
                    <?php if ($travelReviewOn): ?>
                        <span class="u-tag <?= ['approved' => 'is-ok', 'incomplete' => 'is-bad', 'pending' => 'is-wait'][$travel ? $trKey : ''] ?? '' ?>"><?= h($travel ? $trLabel : 'Not sent yet') ?></span>
                    <?php endif; ?>
                </div>

                <?php if ($travelReviewOn && $travel && $trKey === 'incomplete'): ?>
                    <div class="u-note is-bad" role="alert"><i class="fa-solid fa-comment-dots" aria-hidden="true"></i>
                        <span><strong>From the office:</strong> <?= h(($travel['review_remark'] ?? '') !== '' ? $travel['review_remark'] : 'Incomplete. Please comply.') ?></span></div>
                <?php endif; ?>
                <?php foreach ($travelErrors as $te): ?>
                    <div class="u-note is-bad" role="alert"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><span><?= h($te) ?></span></div>
                <?php endforeach; ?>

                <?php if ($travel && !$showForm):
                    /* Details the Internationalization Office adds on its Travel Information page */
                    $tDest = implode(', ', array_filter([trim((string)($travel['destination_city'] ?? '')), trim((string)($travel['destination_country'] ?? ''))]));
                    $tRet  = trim(($fmtDate($travel['return_date'] ?? null) ?? '') . ' ' . ($fmtTime($travel['return_time'] ?? null) ?? ''));
                    if (!empty($travel['return_flight_number'])) $tRet = ($tRet !== '' ? $tRet : 'Date to be confirmed') . ', flight ' . $travel['return_flight_number'];
                ?>
                    <?= tripRows([
                        'Departure'         => implode(', ', array_filter([$fmtDate($travel['departure_date']), $fmtTime($travel['departure_time']), $travel['departure_airport'] ?? ''])),
                        'Arrival'           => implode(', ', array_filter([$fmtDate($travel['arrival_date']), $fmtTime($travel['arrival_time']), $travel['arrival_airport'] ?? ''])),
                        'Flight number'     => $travel['flight_number'] ?? '',
                        'Airline'           => $travel['airline'] ?? '',
                        'Booking reference' => $travel['booking_reference'] ?? '',
                        'Return'            => $tRet,
                        'Destination'       => $tDest,
                        'Host institution'  => $travel['host_institution'] ?? '',
                        'Travel status'     => strtolower((string)($travel['travel_status'] ?? '')) === 'pending' ? '' : ucfirst(strtolower((string)($travel['travel_status'] ?? ''))),
                        'Notes from the office' => $travel['remarks'] ?? '',
                    ]) ?>
                    <?php if (!empty($travel['itinerary_path'])): ?>
                        <a class="u-btn is-line is-small" href="user_dashboard.php?page=travel_information&amp;download_type=travel_doc&amp;id=<?= (int)$travel['id'] ?>" target="_blank" rel="noopener"><i class="fa-solid fa-eye" aria-hidden="true"></i> View travel document</a>
                    <?php endif; ?>
                <?php elseif (!$travel && !$travelReviewOn): ?>
                    <p class="u-s">Your flight details have not been filed yet. You can ask for them below.</p>
                <?php endif; ?>

                <?php if ($canFile): ?>
                    <?php if (!$showForm): ?><details class="mt-more"><summary>Change travel details</summary><?php endif; ?>
                    <form class="u-form" id="travelForm" method="post" enctype="multipart/form-data" action="user_dashboard.php?page=travel_information&amp;id=<?= (int)$app['id'] ?>#travel-info">
                        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
                        <div class="u-legs">
                            <?php foreach ([['departure', 'Departure', 'e.g. Manila (MNL)'], ['arrival', 'Arrival', 'Airport where you land']] as [$leg, $legName, $legHint]): ?>
                            <fieldset>
                                <legend><i class="fa-solid fa-plane-<?= $leg ?>" aria-hidden="true"></i> <?= $legName ?></legend>
                                <div>
                                    <label class="u-bx"><span>Date <i class="u-req">*</i></span><input type="date" name="<?= $leg ?>_date" required value="<?= h($travelForm[$leg . '_date']) ?>"></label>
                                    <label class="u-bx"><span>Time</span><input type="time" name="<?= $leg ?>_time" value="<?= h($travelForm[$leg . '_time']) ?>"></label>
                                    <label class="u-bx"><span>Airport</span><input type="text" name="<?= $leg ?>_airport" maxlength="150" value="<?= h($travelForm[$leg . '_airport']) ?>" placeholder="<?= $legHint ?>"></label>
                                </div>
                            </fieldset>
                            <?php endforeach; ?>
                        </div>
                        <label class="u-bx"><span>Flight number <small>(optional)</small></span><input type="text" name="flight_number" maxlength="50" value="<?= h($travelForm['flight_number']) ?>" placeholder="e.g. PR 432"></label>
                        <?php $hasDoc = !empty($travel['itinerary_path']); ?>
                        <div class="u-up">
                            <i class="fa-solid fa-file-arrow-up" aria-hidden="true"></i>
                            <span><strong>Travel document <?= $hasDoc ? '' : '<i class="u-req">*</i>' ?></strong>
                                <span data-name><?= $hasDoc ? 'We have your file. Choose one only to replace it.' : 'E-ticket, itinerary or travel authority. PDF only, up to 5 MB.' ?></span></span>
                            <span class="u-btn is-line" aria-hidden="true">Choose file</span>
                            <input type="file" name="travel_document" aria-label="Travel document: PDF only, up to 5 MB" accept="application/pdf,.pdf"<?= $hasDoc ? ' data-has="1"' : ' required' ?>>
                        </div>
                        <div class="u-end">
                            <span class="u-s"><i class="u-req">*</i> Required</span>
                            <?php if (!$showForm): ?><button type="submit" name="travel_submit" value="1" class="u-btn">Send for review again</button><?php endif; ?>
                        </div>
                    </form>
                    <?php if (!$showForm): ?></details><?php endif; ?>
                <?php endif; ?>
            </section>

            <div class="u-col mt-after">
                <?php if ($docs): ?>
                <!-- Documents -->
                <section class="u-card" id="travel-documents">
                    <h3>Travel and passport <em>documents</em></h3>
                    <ul class="e-list mt-files">
                        <?php foreach ($docs as $d): $dState = strtolower((string)$d['status']); ?>
                            <li><div><b><?= h($d['requirement_name']) ?></b><small>Sent <?= h($fmtDate($d['uploaded_at']) ?? '—') ?></small></div>
                                <span class="u-tag <?= ['approved' => 'is-ok', 'rejected' => 'is-bad'][$dState] ?? 'is-wait' ?>"><?= h(ucfirst($dState)) ?></span>
                                <a href="?page=documents&amp;download_type=user_doc&amp;id=<?= (int)$d['requirement_id'] ?>&amp;application=<?= (int)$app['id'] ?>" target="_blank" rel="noopener" aria-label="View <?= h($d['requirement_name']) ?>">View</a></li>
                        <?php endforeach; ?>
                    </ul>
                </section>
                <?php endif; ?>

                <div class="u-three"<?= $docs ? '' : ' id="travel-documents"' ?>>
                    <!-- Passport -->
                    <section class="u-card u-mini" id="passport">
                        <span class="u-ico" aria-hidden="true"><i class="fa-solid fa-passport"></i></span>
                        <h3>Passport</h3>
                        <p class="u-s">
                        <?php if ($passportNo !== '' || $passportExp): ?>
                            <?php if ($passportNo !== ''): ?><span class="mt-num" id="mtPassNo" data-masked="<?= h($passportMasked) ?>" data-full="<?= h($passportNo) ?>"><?= h($passportMasked) ?></span><button type="button" class="mt-reveal" id="mtReveal" aria-controls="mtPassNo" aria-pressed="false">Show</button><br><?php endif; ?>
                            Expires <?= h($fmtDate($passportExp) ?? 'date not given') ?><?= $ppRecord ? '<br>' . h($passportStatusLabel) : '' ?>
                        <?php elseif ($ppRecord && $ppRecord['availability'] === 'pending'): ?>
                            Still waiting for your passport<?= !empty($ppRecord['expected_release_date']) ? ', expected ' . h($fmtDate($ppRecord['expected_release_date'])) : '' ?>.
                        <?php else: ?>No passport details yet.<?php endif; ?>
                        </p>
                        <a class="u-btn is-line is-full" href="?page=documents&application=<?= (int)$app['id'] ?>#passport"><?= $ppRecord ? 'Open passport' : 'Add passport' ?></a>
                    </section>

                    <!-- Arrival check-in -->
                    <section class="u-card u-mini<?= $canArrive ? ' is-on' : '' ?>" id="arrival-checkin">
                        <span class="u-ico" aria-hidden="true"><i class="fa-solid fa-location-dot"></i></span>
                        <h3>Arrival check-in</h3>
                        <p class="u-s"><?php
                            if ($arrivedAt)          echo ($arrByOffice ? 'The office recorded your arrival on ' : 'You arrived on ') . h($fmtDate($arrivedAt, 'M j, Y, g:i A') ?? '') . '.' . (!$arrByOffice && $arrNote !== '' ? ' Your note: ' . h($arrNote) : '');
                            elseif ($canArrive)      echo 'Arrived safely? Tell the office.';
                            elseif ($arrFinished)    echo 'Your mobility is completed.';
                            elseif (!$arrTravelOk)   echo 'Opens after your travel details are approved.';
                            elseif (!$arrDate)       echo 'Your arrival date is not set yet.';
                            else                     echo 'Opens on your arrival date, ' . h($fmtDate($arrDate)) . '.';
                        ?></p>
                        <?php if ($arrivedAt): ?><span class="u-tag is-ok">Arrived</span>
                        <?php elseif ($canArrive): ?><button type="button" class="u-btn is-full" data-opens="arrivalForm">I have arrived</button>
                        <?php else: ?><span class="u-btn is-off is-full"><i class="fa-solid fa-lock" aria-hidden="true"></i> Not open yet</span><?php endif; ?>
                    </section>

                    <!-- Request -->
                    <section class="u-card u-mini">
                        <span class="u-ico" aria-hidden="true"><i class="fa-solid fa-circle-question"></i></span>
                        <h3>Something missing?</h3>
                        <p class="u-s">Ask the office to update your information.</p>
                        <button type="button" class="u-btn is-line is-full" data-opens="request-info">Send a request</button>
                    </section>
                </div>

                <?php if ($expSoon): ?>
                    <div class="u-note is-wait" style="margin:0"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><span>Your passport expires within <?= (int)site_number('portal_passport_months') ?> months of your program end date. Many countries need at least <?= (int)site_number('portal_passport_months') ?> months, so think about renewing it.</span></div>
                <?php endif; ?>

                <?php if ($canArrive): ?>
                <form class="u-card u-form" id="arrivalForm" method="post" action="user_dashboard.php?page=travel_information&amp;id=<?= (int)$app['id'] ?>#arrival-checkin"
                      data-panel data-confirm="Confirm that you have arrived? The office will be notified.">
                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
                    <h3>You <em>arrived</em></h3>
                    <label class="u-bx"><span>Note <small>(optional)</small></span><textarea name="arrival_note" maxlength="300" rows="2" placeholder="e.g. Arrived safely and checked in at the dormitory"></textarea></label>
                    <div class="u-end"><span class="u-s">The office will be notified.</span><button type="submit" name="mt_arrived" value="1" class="u-btn">Confirm my arrival</button></div>
                </form>
                <?php endif; ?>

                <form class="u-card u-form" id="request-info" data-panel method="post" action="user_dashboard.php?page=travel_information&amp;id=<?= (int)$app['id'] ?>">
                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
                    <h3>Ask <em>the office</em></h3>
                    <div class="mt-ask">
                        <label class="u-bx"><span>What do you need? <i class="u-req">*</i></span>
                            <select name="request_type" required>
                                <?php foreach ($requestTypes as $k => $label): ?><option value="<?= h($k) ?>"><?= h($label) ?></option><?php endforeach; ?>
                            </select></label>
                        <div><label class="u-bx"><span>Note <small>(optional)</small></span><textarea id="mtNote" name="request_note" maxlength="300" rows="2" placeholder="e.g. My flight changed to Dec 2"></textarea></label>
                            <span class="mt-count" id="mtNoteCount" aria-live="polite">0 / 300</span></div>
                    </div>
                    <div class="u-end"><span class="u-s">The office will follow up.</span><button type="submit" name="mt_request" value="1" class="u-btn">Send request</button></div>
                </form>
            </div>
        </div>

        <div class="u-col">
            <!-- Ticket: fills in while you type (asset/js/user/user_travel_information.js) -->
            <section class="u-pass" id="pass" aria-label="Your trip">
                <?= tripTicketTop(trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')), $travelForm['flight_number'], $place !== '' ? $place : 'Host', 'psFlight') ?>
                <dl class="u-facts">
                    <div><dt>Leaves</dt><dd id="psLeaves"><?= h($shortWhen($travelForm['departure_date'], $travelForm['departure_time'])) ?></dd></div>
                    <div><dt>Lands</dt><dd id="psLands"><?= h($shortWhen($travelForm['arrival_date'], $travelForm['arrival_time'])) ?></dd></div>
                    <div><dt>From</dt><dd id="psFrom"><?= h($travelForm['departure_airport'] ?: '—') ?></dd></div>
                    <div><dt>To</dt><dd id="psTo"><?= h($travelForm['arrival_airport'] ?: '—') ?></dd></div>
                </dl>
                <?php if ($showForm): ?>
                <div class="u-cut"></div>
                <div class="u-pass-end">
                    <ul class="u-check" id="psCheck">
                        <li data-need="departure_date"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>Departure date</li>
                        <li data-need="arrival_date"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>Arrival date</li>
                        <li data-need="travel_document"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>Travel document</li>
                    </ul>
                    <button type="submit" form="travelForm" name="travel_submit" value="1" class="u-btn is-full" id="tfSubmit">Submit for review</button>
                    <p class="u-s mt-say" id="psSay" aria-live="polite">The office will check it.</p>
                </div>
                <?php endif; ?>
            </section>

            <!-- Program -->
            <section class="u-card mt-program" id="mobility-info">
                <h3>Your <em>program</em></h3>
                <?= tripRows([
                    'Program'  => $app['program_name'] ?? '',
                    'Type'     => $app['mobility_type'] ?? '',
                    'Host'     => $app['partner_institution'] ?? '',
                    'Starts'   => $fmtDate($app['start_date']) ?? 'Not set yet',
                    'Ends'     => $fmtDate($app['end_date']) ?? 'Not set yet',
                    'Term'     => trim(($app['semester'] ?? '') . ' ' . ($app['school_year'] ?? '')),
                    'Approved' => $fmtDate($app['approval_date']) ?? $fmtDate($app['reviewed_at']) ?? '',
                    'Status'   => $statusLabel,
                ]) ?>
            </section>
        </div>
    </div>
    <script src="../asset/js/user/user_travel_information.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/user/user_travel_information.js') ?>" defer></script>
    <?php endif; ?>
</section>
<?= tripScripts(true) ?>
