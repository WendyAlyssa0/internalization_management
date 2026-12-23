<?php
/* require_once: dashboard.php already loads this file; loading it twice can stop the page
   with "Cannot redeclare" as soon as it declares a function. */
require_once __DIR__ . '/download_handler.php';
if (!isset($pdo, $userId, $user) || !($pdo instanceof PDO)) {
    header('Location: dashboard.php?page=home');
    exit;
}
require_once __DIR__ . '/../config/application_documents.php';
require_once __DIR__ . '/../config/journey.php';
require_once __DIR__ . '/../config/post_program.php';
require_once __DIR__ . '/../config/travel.php';
/* Requirements apply per participant type (student / faculty / non-teaching) */
$docTypeKey = applicantTypeKey($user ?? []);
$docTypePr  = appDocTypeSql('pr', $docTypeKey);
$docTypePr2 = appDocTypeSql('pr2', $docTypeKey);

/*
 * Applicant dashboard: only the logged-in user's own applications, mobility,
 * requirements and notifications. No institution-wide statistics or admin charts.
 */

/* Approved application (if any) */
$stmt = $pdo->prepare("
    SELECT
        a.id,
        p.program_name,
        c.country_name AS host_country,
        p.start_date AS program_start_date,
        p.end_date AS program_end_date
    FROM applications a
    LEFT JOIN programs p ON p.id = a.program_id
    LEFT JOIN countries c ON c.id = p.country_id
    WHERE a.applicant_id = ? AND LOWER(TRIM(a.status)) = 'approved'
    ORDER BY COALESCE(a.reviewed_at, a.updated_at, a.created_at) DESC
    LIMIT 1
");
$stmt->execute([$userId]);
$approved = $stmt->fetch(PDO::FETCH_ASSOC);

/* Application counts for stats */
$stmt = $pdo->prepare("
    SELECT status, COUNT(*) AS application_count
    FROM applications
    WHERE applicant_id = ?
    GROUP BY status
");
$stmt->execute([$userId]);
$statusCounts = [];
foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $st => $n) {   // "Approved" and "approved" count together
    $key = strtolower(trim((string)$st));
    $statusCounts[$key] = ($statusCounts[$key] ?? 0) + (int)$n;
}
$pendingCount = (int)($statusCounts['pending'] ?? 0) + (int)($statusCounts['submitted'] ?? 0);
$underReviewCount = (int)($statusCounts['under_review'] ?? 0);
// Approved includes applications that have moved on to traveling or completed.
$approvedCount = (int)($statusCounts['approved'] ?? 0) + (int)($statusCounts['traveling'] ?? 0)
               + (int)($statusCounts['completed'] ?? 0);

/* Unread notifications: counted here, before the layout renders the sidebar badge */
$unreadCount = 0;
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
    $stmt->execute([$userId]);
    $unreadCount = (int)$stmt->fetchColumn();
} catch (PDOException $e) {
    error_log('home unread count error: ' . $e->getMessage());
}

/* =====================================================
   MY PROGRESS — the logged-in user's own data only
   Every query below is scoped by applicant_id / user_id = $userId
   ===================================================== */
$progressApps = [];
$travelInfo   = null;
try {
    $stmt = $pdo->prepare("
        SELECT
            a.id, a.status, a.documents_status, a.created_at, a.reviewed_at,
            p.program_name, p.start_date, p.end_date,
            c.country_name,
            (SELECT COUNT(*) FROM program_requirements pr
              WHERE pr.program_id = a.program_id AND pr.is_required = 1 AND $docTypePr) AS req_total,
            (SELECT COUNT(DISTINCT ud.requirement_id) FROM user_documents ud
              INNER JOIN program_requirements pr2 ON pr2.id = ud.requirement_id
              WHERE ud.user_id = a.applicant_id AND pr2.program_id = a.program_id
                AND pr2.is_required = 1 AND $docTypePr2
                AND (ud.application_id = a.id OR ud.application_id IS NULL)
                AND COALESCE(ud.status, 'pending') <> 'rejected') AS req_done,
            (SELECT COUNT(DISTINCT ud.requirement_id) FROM user_documents ud
              INNER JOIN program_requirements pr2 ON pr2.id = ud.requirement_id
              WHERE ud.user_id = a.applicant_id AND pr2.program_id = a.program_id
                AND pr2.is_required = 1 AND $docTypePr2
                AND (ud.application_id = a.id OR ud.application_id IS NULL)
                AND ud.status = 'approved') AS req_approved
        FROM applications a
        LEFT JOIN programs p ON p.id = a.program_id
        LEFT JOIN countries c ON c.id = p.country_id
        WHERE a.applicant_id = ?
        ORDER BY a.created_at DESC
    ");
    $stmt->execute([$userId]);
    $progressApps = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /* Travel record of each application (review + travel status) for the journey tracker */
    $travelReviewOn = travelReviewReady($pdo);
    $trSt = $pdo->prepare("SELECT id, travel_status, " . ($travelReviewOn ? 'review_status, review_remark' : 'NULL AS review_status, NULL AS review_remark') . "
                           FROM travel_information WHERE user_id = ? AND (application_id = ? OR application_id IS NULL)
                           ORDER BY (application_id IS NULL), id DESC LIMIT 1");
    foreach ($progressApps as &$pa) {
        $trSt->execute([$userId, (int)$pa['id']]);
        $tr = $trSt->fetch(PDO::FETCH_ASSOC) ?: [];
        $pa['travel_review'] = $tr ? (string)($tr['review_status'] ?? ($travelReviewOn ? 'pending' : 'approved')) : '';
        $pa['travel_remark'] = (string)($tr['review_remark'] ?? '');
        $pa['travel_status'] = (string)($tr['travel_status'] ?? '');
    }
    unset($pa);

    /* The user's travel record: the next upcoming flight, or else the latest one */
    $stmt = $pdo->prepare("
        SELECT *
        FROM travel_information
        WHERE user_id = ?
        ORDER BY (departure_date IS NOT NULL AND departure_date >= ?) DESC,
                 CASE WHEN departure_date >= ? THEN departure_date END ASC,
                 departure_date DESC, id DESC
        LIMIT 1
    ");
    $today = date('Y-m-d');
    $stmt->execute([$userId, $today, $today]);
    $travelInfo = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (PDOException $e) {
    error_log('home progress query error: ' . $e->getMessage());
}
/* A flight is shown only while the user has an approved / traveling / completed application.
   Without one (for example the application was removed), an old travel record made a flight
   card appear next to "0 applications" and a locked Mobility & travel menu. */
$hasPassedApp = (bool)array_filter($progressApps, static fn($a) => wfPassedApproval(strtolower(trim((string)($a['status'] ?? '')))));
if (!$hasPassedApp) {
    $travelInfo = null;
}

/* =====================================================
   PENDING / INCOMPLETE REQUIREMENTS
   Same rules as the Documents page: the checklist opens once an application
   is approved; an upload counts for this application (or is unassigned), and
   a rejected file has to be uploaded again.
   "Unassigned" (application_id IS NULL) is only a fallback for files uploaded
   before uploads were tied to an application. New uploads must always save
   application_id, otherwise an old file counts again on a re-application.
   ===================================================== */
$pendingReqs = [];   // application id => ['app' => row, 'items' => [...]]
// Every item says what to do: "Please upload this", or the office's feedback ("Incomplete – please comply ...").
try {
    $udRemark = (bool)$pdo->query("SHOW COLUMNS FROM user_documents LIKE 'remark'")->fetchColumn() ? 'ud.remark' : 'NULL';
    $reqStmt = $pdo->prepare("
        SELECT COALESCE(NULLIF(" . prCol('pr', 'requirement_name') . ", ''), r.requirement_name, 'Requirement') AS requirement_name,
               ud.status AS review_status, ud.file_path, $udRemark AS remark
        FROM program_requirements pr
        LEFT JOIN requirements r ON r.id = pr.requirement_id
        LEFT JOIN user_documents ud ON ud.id = (
            SELECT ud2.id FROM user_documents ud2
            WHERE ud2.user_id = ? AND ud2.requirement_id = pr.id
              AND (ud2.application_id = ? OR ud2.application_id IS NULL)
            ORDER BY (ud2.application_id IS NULL) ASC, ud2.uploaded_at DESC
            LIMIT 1
        )
        WHERE pr.program_id = (SELECT program_id FROM applications WHERE id = ? AND applicant_id = ?)
          AND pr.is_required = 1 AND $docTypePr
        ORDER BY (ud.status = 'rejected') DESC, (ud.file_path IS NULL) DESC, requirement_name
    ");
    $ppReady = ppReady($pdo);
    foreach ($progressApps as $pa) {
        $appId = (int)$pa['id'];
        $items = [];

        /* 1. Documents (open once the application is approved) */
        if (wfDocumentsUnlocked($pa['status'] ?? '')) {
            $reqStmt->execute([$userId, $appId, $appId, $userId]);
            foreach ($reqStmt->fetchAll(PDO::FETCH_ASSOC) as $req) {
                $state = empty($req['file_path']) ? 'missing' : (string)($req['review_status'] ?? 'pending');
                if ($state !== 'approved') {
                    $items[] = ['name' => $req['requirement_name'], 'state' => $state, 'remark' => (string)($req['remark'] ?? ''),
                                'link' => '?page=documents&application=' . $appId];
                }
            }
        }

        /* 2. Travel requirements (after approval) */
        if (wfPassedApproval($pa['status'] ?? '') && ($travelReviewOn ?? false) && wfNormalize($pa['status']) !== 'completed') {
            $tr = strtolower((string)$pa['travel_review']);
            if ($tr === '' || $tr === 'incomplete' || $tr === 'pending') {
                $items[] = ['name' => 'Travel details and travel document', 'state' => $tr === '' ? 'missing' : ($tr === 'incomplete' ? 'rejected' : 'pending'),
                            'remark' => $pa['travel_remark'] ?? '', 'link' => '?page=travel_information&id=' . $appId . '#travel-info'];
            }
        }

        /* 3. Post-program requirements (once the program is under way) */
        if ($ppReady && ppOpenState((string)$pa['status'], $pa['start_date'] ?? null)[0] && wfNormalize($pa['status']) !== 'completed') {
            $subs = ppSubmissions($pdo, $appId, $userId);
            [$narrOpenH] = ppNarrativeOpenState((string)$pa['status'], $pa['end_date'] ?? null, strtolower((string)$pa['travel_status']) === 'completed');
            foreach (ppItems() as $key => $def) {
                if ($key === 'narrative_report' && !$narrOpenH && !$subs[$key]) continue; // due at the end of the program
                $files = $subs[$key];
                $rej = array_values(array_filter($files, static fn($f) => strtolower((string)$f['status']) === 'rejected'));
                $state = !$files ? 'missing' : ($rej ? 'rejected' : (array_filter($files, static fn($f) => strtolower((string)$f['status']) === 'pending') ? 'pending' : 'approved'));
                if ($state !== 'approved') {
                    $items[] = ['name' => $def['label'] . ' (post-program)', 'state' => $state, 'remark' => (string)($rej[0]['remark'] ?? ''),
                                'link' => '?page=post_program&application=' . $appId . '#pp-' . $key];
                }
            }
        }

        if ($items) {
            $pendingReqs[$appId] = ['app' => $pa, 'items' => $items];
        }
    }
} catch (Throwable $e) {
    error_log('home requirements query error: ' . $e->getMessage());
}

/* Helpers are guarded with function_exists so a page or config file that
   declares the same name cannot cause a "Cannot redeclare" fatal error.
   They can later move into a shared config file. */

/** Requirement state -> [label, pill tone, icon] */
if (!function_exists('reqStateBadge')) {
    function reqStateBadge(string $state): array {
        return match ($state) {
            'missing'  => ['Please upload this',         'red',  'fa-circle-exclamation'],
            'rejected' => ['Incomplete – please comply', 'red',  'fa-rotate-right'],
            default    => ['Submitted, for review',      'gold', 'fa-hourglass-half'],
        };
    }
}

/* =====================================================
   IMPORTANT NOTIFICATIONS: the user's own unread notifications
   ===================================================== */
$recentAlerts = [];
try {
    $stmt = $pdo->prepare("
        SELECT id, type, title, message, created_at
        FROM notifications
        WHERE user_id = ? AND is_read = 0
        ORDER BY created_at DESC, id DESC
        LIMIT 3
    ");
    $stmt->execute([$userId]);
    $recentAlerts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('home notifications query error: ' . $e->getMessage());
}

/** Notification type -> [pill tone, icon] */
if (!function_exists('alertTypeStyle')) {
    function alertTypeStyle(string $type): array {
        return match ($type) {
            'approval'     => ['green', 'fa-circle-check'],
            'rejected'     => ['red',   'fa-circle-xmark'],
            'document'     => ['gold',  'fa-file-circle-exclamation'],
            'reminder'     => ['gold',  'fa-bell'],
            'announcement' => ['blue',  'fa-bullhorn'],
            default        => ['navy',  'fa-circle-info'],
        };
    }
}

/* Simple status indicators (label, color tone, icon) */
if (!function_exists('appStatusBadge')) {
    function appStatusBadge(string $status): array {
        return match ($status) {
            'submitted', 'pending' => ['Pending',    'gold',  'fa-clock'],
            'under_review'         => ['For Review', 'blue',  'fa-magnifying-glass'],
            'approved'             => ['Approved',   'green', 'fa-circle-check'],
            'rejected'             => ['Rejected',   'red',   'fa-circle-xmark'],
            'traveling'            => ['Traveling',  'blue',  'fa-plane-departure'],
            'completed'            => ['Completed',  'navy',  'fa-flag-checkered'],
            default                => [ucwords(str_replace('_', ' ', $status ?: 'pending')), 'gray', 'fa-circle-info'],
        };
    }
}
if (!function_exists('docStatusBadge')) {
    function docStatusBadge(string $status): array {
        return match ($status) {
            'complete'   => ['Documents complete',   'green', 'fa-circle-check'],
            'incomplete' => ['Documents incomplete', 'red',   'fa-triangle-exclamation'],
            default      => ['Documents pending',    'gold',  'fa-clock'],
        };
    }
}

/* Mobility progress derived from program dates + status */
if (!function_exists('mobilityProgress')) {
function mobilityProgress(array $a): array {
    $status = (string)($a['status'] ?? '');
    $today  = new DateTimeImmutable('today');
    $start  = !empty($a['start_date']) ? new DateTimeImmutable($a['start_date']) : null;
    $end    = !empty($a['end_date'])   ? new DateTimeImmutable($a['end_date'])   : null;

    if ($status === 'rejected')  return ['label' => 'Not proceeding', 'pct' => 0,   'tone' => 'red',   'note' => 'This application was not approved.'];
    if (!in_array($status, ['approved', 'traveling', 'completed'], true))
                                 return ['label' => 'Awaiting approval', 'pct' => 0, 'tone' => 'gold',  'note' => 'Mobility starts once your application is approved.'];
    if ($status === 'completed')
                                 return ['label' => 'Completed', 'pct' => 100, 'tone' => 'green', 'note' => 'Your mobility is complete.'];
    if ($end && $today > $end)   // dates are over, but post-program requirements may still be open
                                 return ['label' => 'Program ended', 'pct' => 100, 'tone' => 'blue', 'note' => 'The program period has ended. Finish your post-program requirements.'];
    if (!$start || !$end)        return $status === 'traveling'
                                     ? ['label' => 'Traveling', 'pct' => 0, 'tone' => 'green', 'note' => 'You are on your mobility. Program dates have not been set yet.']
                                     : ['label' => 'Approved — dates pending', 'pct' => 0, 'tone' => 'blue', 'note' => 'Program dates have not been set yet.'];
    if ($today < $start) {
        $days = (int)$today->diff($start)->days;
        if ($status === 'traveling') {
            return ['label' => 'Traveling', 'pct' => 0, 'tone' => 'green', 'note' => "Program starts in {$days} day" . ($days === 1 ? '' : 's') . '.'];
        }
        return ['label' => 'Upcoming', 'pct' => 0, 'tone' => 'blue', 'note' => "Departs in {$days} day" . ($days === 1 ? '' : 's') . '.'];
    }
    $total = max(1, (int)$start->diff($end)->days);
    $done  = (int)$start->diff($today)->days;
    $left  = (int)$today->diff($end)->days;
    return ['label' => 'Ongoing', 'pct' => (int)min(100, round($done / $total * 100)), 'tone' => 'green',
            'note' => "{$left} day" . ($left === 1 ? '' : 's') . ' remaining.'];
}
}

/* Travel card helpers */
if (!function_exists('travelWhen')) {
function travelWhen($date, $time = ''): string {
    $date = trim((string)$date);
    $time = trim((string)$time);
    if ($date === '' || $date === '0000-00-00' || !strtotime($date)) return '';
    $ts = strtotime($date . ($time !== '' ? ' ' . $time : ''));
    return date('D, M j, Y', $ts) . ($time !== '' ? ' · ' . date('g:i A', $ts) : '');
}
}
if (!function_exists('travelCountdown')) {
function travelCountdown(?array $t): array {
    if (!$t) return ['', ''];
    $status = strtolower(trim((string)($t['travel_status'] ?? '')));
    if ($status === 'rejected')  return ['Trip cancelled', 'red'];
    if ($status === 'completed') return ['Trip completed', 'navy'];
    $today = strtotime(date('Y-m-d'));
    $dep = !empty($t['departure_date']) ? strtotime((string)$t['departure_date']) : false;
    $ret = !empty($t['return_date']) ? strtotime((string)$t['return_date']) : false;
    if ($status === 'traveling' || ($dep && $dep < $today)) {
        if ($ret && $ret >= $today) {
            $d = (int)round(($ret - $today) / 86400);
            return [$d === 0 ? 'You fly home today' : 'Return flight in ' . $d . ' day' . ($d === 1 ? '' : 's'), 'blue'];
        }
        return [$status === 'traveling' ? 'You are on your mobility' : 'Departed', 'blue'];
    }
    if (!$dep) return ['Departure date to be set', 'gray'];
    $d = (int)round(($dep - $today) / 86400);
    if ($d === 0) return ['You fly today', 'gold'];
    if ($d === 1) return ['You fly tomorrow', 'gold'];
    return ['Departs in ' . $d . ' days', $d <= 14 ? 'gold' : 'green'];
}
}
[$travelCountText, $travelCountTone] = travelCountdown($travelInfo);

/* Dates: an empty or invalid value shows a dash instead of "Jan 1, 1970" */
if (!function_exists('hdDate')) {
    function hdDate($value, string $format = 'M j, Y'): string {
        $v = trim((string)$value);
        if ($v === '' || str_starts_with($v, '0000-00-00')) return '—';
        $ts = strtotime($v);
        return $ts ? date($format, $ts) : '—';
    }
}
/* "5 minutes ago", "Yesterday", then the date */
if (!function_exists('hdAgo')) {
    function hdAgo($value): string {
        $ts = strtotime((string)$value);
        if (!$ts) return '';
        $diff = time() - $ts;
        if ($diff < 60)     return 'Just now';
        if ($diff < 3600)   { $m = (int)floor($diff / 60);   return $m . ' minute' . ($m === 1 ? '' : 's') . ' ago'; }
        if ($diff < 86400 && date('Y-m-d', $ts) === date('Y-m-d')) { $h = (int)floor($diff / 3600); return $h . ' hour' . ($h === 1 ? '' : 's') . ' ago'; }
        if (date('Y-m-d', $ts) === date('Y-m-d', strtotime('-1 day'))) return 'Yesterday, ' . date('g:i A', $ts);
        return date('M j, Y g:i A', $ts);
    }
}

$hourNow  = (int)date('G');
$greeting = $hourNow < 12 ? 'Good morning' : ($hourNow < 18 ? 'Good afternoon' : 'Good evening');

/* Profile completeness: the same details the Apply form needs (see profile.php) */
$ptype = strtolower(trim((string)($user['account_type'] ?? 'student')));
$isStudentP = !in_array($ptype, ['faculty', 'non-teaching', 'non_teaching', 'nonteaching', 'staff'], true);
$isNonTeachP = in_array($ptype, ['non-teaching', 'non_teaching', 'nonteaching', 'staff'], true);
$profileChecks = [
    'contact number' => trim((string)($user['contact'] ?? '')) !== '',
    'birthdate'      => !empty($user['birthdate']) && !str_starts_with((string)$user['birthdate'], '0000'),
    'sex'            => trim((string)($user['sex'] ?? '')) !== '',
    'PSU campus'     => (int)($user['campus_id'] ?? 0) > 0,
    'ID number'      => trim((string)($isStudentP ? ($user['student_id_number'] ?? '') : ($user['employee_id_number'] ?? ''))) !== '',
];
if (!$isNonTeachP) $profileChecks['program'] = trim((string)($user['program'] ?? '')) !== '';
if ($isStudentP)   $profileChecks['year level'] = trim((string)($user['year_level'] ?? '')) !== '';
$profileMissing = array_keys(array_filter($profileChecks, static fn($ok) => !$ok));
$profilePct = (int)round((count($profileChecks) - count($profileMissing)) / max(1, count($profileChecks)) * 100);

/* =====================================================
   YOUR NEXT STEP: the one thing to do now, in plain words
   ===================================================== */
$firstTodo = null;
foreach ($pendingReqs as $grp) {
    foreach ($grp['items'] as $it) {
        if (in_array($it['state'], ['missing', 'rejected'], true)) { $firstTodo ??= $it; }
    }
}
$todoCount = 0;
foreach ($pendingReqs as $grp) {
    $todoCount += count(array_filter($grp['items'], static fn($it) => in_array($it['state'], ['missing', 'rejected'], true)));
}
$latestApp    = $progressApps[0] ?? null;
/* Someone who has not applied yet: show only the next step, quick links and notifications */
$isNewUser    = !$progressApps && empty($isInbound);
$latestStatus = $latestApp ? strtolower(trim((string)$latestApp['status'])) : '';
$activeApp    = null;
foreach ($progressApps as $pa0) {
    if (in_array(strtolower(trim((string)$pa0['status'])), ['approved', 'traveling'], true)) { $activeApp = $pa0; break; }
}

/* Where the applicant is in the whole process (tracker under "Your next step") */
$trackSteps = ['Profile', 'Apply', 'Review', 'Documents', 'Travel', 'Program'];
if (!$progressApps) {
    $trackAt = $profileMissing ? 0 : 1;
} elseif ($activeApp) {
    $trackAt = strtolower(trim((string)$activeApp['status'])) === 'traveling' ? 5 : ($todoCount > 0 ? 3 : 4);
} elseif ($latestStatus === 'completed') {
    $trackAt = 6;                       // everything done
} elseif ($latestStatus === 'rejected') {
    $trackAt = 1;                       // apply again
} else {
    $trackAt = 2;                       // waiting for review
}

/* Programs this applicant can apply to now: the same eligibility and application-window rules
   as the Available Programs page (config/program_info.php), minus programs already applied to,
   closed or full. Soonest deadline first. Any query problem just hides the card. */
$openPrograms = [];
$openCount    = 0;
if (empty($isInbound) && !$activeApp) {
    try {
        require_once __DIR__ . '/../config/program_info.php';
        $opSt = $pdo->prepare("
            SELECT p.*, country.country_name
            FROM programs p
            INNER JOIN users applicant ON applicant.id = ?
            LEFT JOIN degree_programs degree
                ON degree.campus_id = applicant.campus_id
               AND degree.program_name = applicant.program
            LEFT JOIN countries country ON country.id = p.country_id
            WHERE p.status IN ('Active', 'Upcoming')
              AND " . programApplicationWindowSql() . "
              AND " . programEligibilitySql() . "
              AND NOT EXISTS (SELECT 1 FROM applications a WHERE a.applicant_id = ? AND a.program_id = p.id)
            ORDER BY p.start_date, p.program_name
        ");
        $opSt->execute([$userId, $userId]);
        $todayD = date('Y-m-d');
        $day = static function ($v): string {
            $v = trim((string)$v);
            if ($v === '' || str_starts_with($v, '0000-00-00')) return '';
            $ts = strtotime($v);
            return $ts ? date('Y-m-d', $ts) : '';
        };
        foreach ($opSt->fetchAll(PDO::FETCH_ASSOC) as $op) {
            $pStart = $day($op['start_date'] ?? '');
            $pEnd   = $day($op['end_date'] ?? '');
            $aStart = $day($op['application_start_date'] ?? '');
            $aEnd   = $day($op['application_end_date'] ?? '');
            /* Same closed rules as Available Programs and the Apply page */
            if (($pEnd !== '' && $todayD > $pEnd) || ($aStart !== '' && $todayD < $aStart)
                || ($aEnd !== '' && $todayD > $aEnd) || ($aEnd === '' && $pStart !== '' && $todayD >= $pStart)) {
                continue;
            }
            $slots = function_exists('programSlots') ? programSlots($pdo, $op) : null;
            if ($slots !== null && (int)$slots['left'] <= 0) continue;   // full
            $op['apply_end']  = $aEnd;
            $op['slots_left'] = $slots !== null ? (int)$slots['left'] : null;
            $openPrograms[] = $op;
        }
        /* Soonest deadline first; programs without a deadline last */
        usort($openPrograms, static fn($x, $y) => [$x['apply_end'] === '' ? 1 : 0, $x['apply_end'], (string)$x['program_name']]
                                              <=> [$y['apply_end'] === '' ? 1 : 0, $y['apply_end'], (string)$y['program_name']]);
        $openCount    = count($openPrograms);
        $openPrograms = array_slice($openPrograms, 0, 3);
    } catch (Throwable $e) {
        error_log('home open programs: ' . $e->getMessage());
        $openPrograms = [];
    }
}


if (!$progressApps && empty($isInbound) && $profileMissing) {
    $nextStep = ['fa-user-pen', 'Complete your profile first',
        'The application form uses your profile. Still needed: ' . implode(', ', $profileMissing) . '.',
        'Complete profile', '?page=profile&tab=profile'];
} elseif (!$progressApps) {
    $nextStep = !empty($isInbound)
        ? ['fa-hourglass-half', 'Your PSU program is being set up', 'The Internationalization Office will assign your program. You will get a notification when it is ready.', 'Notifications', '?page=notifications']
        : ['fa-globe', 'Choose a program to apply for', 'Browse the exchange and mobility programs open to you, then send your application in a few steps.', 'Browse programs', '?page=available_programs'];
} elseif ($firstTodo) {
    $nextStep = ['fa-file-arrow-up',
        $todoCount === 1 ? '1 requirement needs your attention' : $todoCount . ' requirements need your attention',
        ($firstTodo['state'] === 'rejected' ? 'The office asked you to fix: ' : 'Next to upload: ') . $firstTodo['name'] . '.',
        $firstTodo['state'] === 'rejected' ? 'Fix it now' : 'Upload now', $firstTodo['link']];
} elseif ($activeApp && !$travelInfo && strtolower(trim((string)$activeApp['status'])) === 'approved') {
    $nextStep = ['fa-plane-departure', 'Add your travel details', 'Your application is approved. Add your flight and upload your travel document so the office can prepare your trip.', 'Add travel details', '?page=travel_information'];
} elseif ($activeApp && strtolower(trim((string)$activeApp['status'])) === 'traveling') {
    $nextStep = ['fa-pen-to-square', 'Send your weekly activity report', 'Tell the office what you did this week. After the program, submit your final reports on the same page.', 'Post-program', '?page=post_program&application=' . (int)$activeApp['id']];
} elseif (in_array($latestStatus, ['submitted', 'pending', 'under_review', ''], true)) {
    $nextStep = ['fa-magnifying-glass', 'Your application is being reviewed', 'Nothing to do for now. We will notify you as soon as the office makes a decision. You can already prepare the required documents.', 'View my application', '?page=my_application_detail&id=' . (int)$latestApp['id']];
} elseif ($latestStatus === 'rejected') {
    $nextStep = ['fa-globe', 'Try another program', 'Your last application was not approved. Other programs may still be open to you.', 'Browse programs', '?page=available_programs'];
} elseif ($latestStatus === 'completed') {
    $nextStep = ['fa-flag-checkered', 'You finished your program. Congratulations!', 'Looking for your next experience? See what programs are open now.', 'Browse programs', '?page=available_programs'];
} else {
    $nextStep = ['fa-circle-check', 'You are all set', 'Everything is up to date. Check back here for updates on your application and travel.', 'My applications', '?page=my_applications'];
}
?>

<link rel="stylesheet" href="../asset/css/user/home.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/home.css') ?>">


<div class="home-dashboard">

    <?php /* Welcome photo banner removed (another stylesheet turned .welcome-header into a dark photo banner). */ ?>
    <div class="hd-hello">
        <div>
            <h2><?= h($greeting) ?>, <?= h($user['first_name'] ?? 'there') ?>!</h2>
            <p>Here is what is happening with your applications today.</p>
        </div>
        <span class="hd-date"><i class="fa-regular fa-calendar"></i> <?= h(date('l, M j')) ?></span>
    </div>

    <section class="hd-next" aria-labelledby="next-title">
        <span class="hd-next-icon" aria-hidden="true"><i class="fa-solid <?= h($nextStep[0]) ?>"></i></span>
        <div class="hd-next-body">
            <small>Your next step</small>
            <h3 id="next-title"><?= h($nextStep[1]) ?></h3>
            <p><?= h($nextStep[2]) ?></p>
            <?php if (empty($isInbound) && !$progressApps): /* once applied, the progress section below shows the steps */ ?>
            <ol class="hd-track" aria-label="Your progress">
                <?php foreach ($trackSteps as $ti => $tLabel):
                    $tState = $ti < $trackAt ? 'done' : ($ti === $trackAt ? 'now' : 'todo'); ?>
                    <li class="is-<?= $tState ?>"<?= $tState === 'now' ? ' aria-current="step"' : '' ?>>
                        <span class="hd-track-dot" aria-hidden="true"><?= $tState === 'done' ? '<i class="fa-solid fa-check"></i>' : ($ti + 1) ?></span>
                        <span class="hd-track-label"><?= h($tLabel) ?><span class="sr-only"><?= $tState === 'done' ? ' (done)' : ($tState === 'now' ? ' (current step)' : '') ?></span></span>
                    </li>
                <?php endforeach; ?>
            </ol>
            <?php endif; ?>
        </div>
        <a class="hd-next-btn" href="<?= h($nextStep[4]) ?>"><?= h($nextStep[3]) ?> <i class="fa-solid fa-arrow-right"></i></a>
    </section>


    <?php if ($openPrograms): ?>
    <section class="progress-card hd-open" aria-labelledby="open-title">
        <div class="progress-head">
            <div>
                <div class="progress-title" id="open-title"><i class="fa-solid fa-calendar-check"></i> Programs you can apply for</div>
                <div class="progress-sub">Open now and matched to your campus, program and participant type.</div>
            </div>
            <a class="progress-link" href="?page=available_programs"><?= $openCount > 3 ? 'See all ' . (int)$openCount . ' &rarr;' : 'All programs &rarr;' ?></a>
        </div>
        <ul class="hd-open-list">
            <?php foreach ($openPrograms as $op):
                $hasDue = $op['apply_end'] !== '';
                $dLeft  = $hasDue ? (int)floor((strtotime($op['apply_end']) - strtotime(date('Y-m-d'))) / 86400) : null;
                $dText  = !$hasDue ? '' : ($dLeft <= 0 ? 'Last day today' : ($dLeft === 1 ? '1 day left' : $dLeft . ' days left')); ?>
                <li>
                    <span class="hd-open-info">
                        <b><?= h($op['program_name']) ?></b>
                        <small><?= !empty($op['country_name']) ? h($op['country_name']) . ' · ' : '' ?>Starts <?= h(hdDate($op['start_date'])) ?><?= $op['slots_left'] !== null ? ' · ' . (int)$op['slots_left'] . ' slot' . ($op['slots_left'] === 1 ? '' : 's') . ' left' : '' ?></small>
                    </span>
                    <?php if ($hasDue): ?>
                        <span class="hd-open-due<?= $dLeft <= 7 ? ' is-urgent' : '' ?>"><i class="fa-regular fa-clock"></i> Apply by <?= h(hdDate($op['apply_end'], 'M j')) ?> · <?= h($dText) ?></span>
                    <?php else: ?>
                        <span class="hd-open-due"><i class="fa-solid fa-door-open"></i> Open now</span>
                    <?php endif; ?>
                    <a class="hd-open-btn" href="?page=program_detail&id=<?= (int)$op['id'] ?>" aria-label="View <?= h($op['program_name']) ?>">View</a>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>
    <!-- The approval shows in "Your next step" and in My Application & Mobility Progress below -->

    <?php if ($travelInfo):
        $tFrom   = trim((string)($travelInfo['departure_airport'] ?? ''));
        $tTo     = trim((string)($travelInfo['arrival_airport'] ?? ''));
        $tDep    = travelWhen($travelInfo['departure_date'] ?? '', $travelInfo['departure_time'] ?? '');
        $tArr    = travelWhen($travelInfo['arrival_date'] ?? '', $travelInfo['arrival_time'] ?? '');
        $tRet    = travelWhen($travelInfo['return_date'] ?? '', $travelInfo['return_time'] ?? '');
        $tPlace  = implode(', ', array_filter([trim((string)($travelInfo['destination_city'] ?? '')), trim((string)($travelInfo['destination_country'] ?? ''))]));
        $tHost   = trim((string)($travelInfo['host_institution'] ?? ''));
        $tFacts  = array_filter([
            'Flight'            => trim((string)($travelInfo['flight_number'] ?? '')),
            'Airline'           => trim((string)($travelInfo['airline'] ?? '')),
            'Booking reference' => trim((string)($travelInfo['booking_reference'] ?? '')),
            'Destination'       => trim($tPlace . ($tHost !== '' ? ($tPlace !== '' ? ' · ' : '') . $tHost : '')),
            'Return flight'     => trim($tRet . (!empty($travelInfo['return_flight_number']) ? ' · ' . $travelInfo['return_flight_number'] : ''), ' ·'),
        ], static fn($v) => $v !== '');
    ?>
    <section class="travel-pass" id="travel-info" aria-labelledby="travel-pass-title">
        <div class="tp-head">
            <h3 id="travel-pass-title"><i class="fa-solid fa-plane-departure"></i> My Flight</h3>
            <?php if ($travelCountText !== ''): ?><span class="pill <?= h($travelCountTone) ?>"><?= h($travelCountText) ?></span><?php endif; ?>
        </div>
        <div class="tp-route">
            <div><small>From</small><b><?= h($tFrom !== '' ? $tFrom : '—') ?></b><span><?= h($tDep !== '' ? $tDep : 'Date to be announced') ?></span></div>
            <div class="tp-plane" aria-hidden="true"><i class="fa-solid fa-plane"></i></div>
            <div class="to"><small>To</small><b><?= h($tTo !== '' ? $tTo : '—') ?></b><span><?= h($tArr !== '' ? $tArr : 'Date to be announced') ?></span></div>
        </div>
        <?php if ($tFacts): ?>
        <div class="tp-facts">
            <?php foreach ($tFacts as $label => $value): ?>
                <div class="tp-fact"><small><?= h($label) ?></small><strong><?= h($value) ?></strong></div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <div class="tp-foot">
            <?php if (!empty($travelInfo['remarks'])): ?>
                <p><i class="fa-solid fa-circle-info"></i><?= h($travelInfo['remarks']) ?></p>
            <?php else: ?>
                <p><i class="fa-solid fa-circle-info"></i>Keep these details up to date under Mobility &amp; travel. The Internationalization Office reviews them.</p>
            <?php endif; ?>
            <a class="progress-link" href="?page=travel_information">Mobility &amp; travel &rarr;</a>
        </div>
    </section>
    <?php endif; ?>

    <?php if (!$isNewUser): ?>
    <!-- Stat Cards -->
    <div class="stat-grid" id="stats">
        <a class="stat-card blue" href="?page=my_applications">
            <div class="stat-icon blue" aria-hidden="true"><i class="fa-regular fa-file-lines"></i></div>
            <div class="stat-content">
                <span class="stat-value"><?= array_sum($statusCounts) ?></span>
                <span class="stat-label">Applications</span>
            </div>
            <i class="fa-solid fa-chevron-right stat-go" aria-hidden="true"></i>
        </a>
        <a class="stat-card gold" href="?page=my_applications">
            <div class="stat-icon gold" aria-hidden="true"><i class="fa-solid fa-hourglass-half"></i></div>
            <div class="stat-content">
                <span class="stat-value"><?= $pendingCount + $underReviewCount ?></span>
                <span class="stat-label">Waiting for review</span>
            </div>
            <i class="fa-solid fa-chevron-right stat-go" aria-hidden="true"></i>
        </a>
        <a class="stat-card green" href="?page=my_applications">
            <div class="stat-icon green" aria-hidden="true"><i class="fa-solid fa-circle-check"></i></div>
            <div class="stat-content">
                <span class="stat-value"><?= $approvedCount ?></span>
                <span class="stat-label">Approved</span>
            </div>
            <i class="fa-solid fa-chevron-right stat-go" aria-hidden="true"></i>
        </a>
        <a class="stat-card red" href="?page=notifications">
            <div class="stat-icon red" aria-hidden="true"><i class="fa-regular fa-bell"></i></div>
            <div class="stat-content">
                <span class="stat-value"><?= $unreadCount ?? 0 ?></span>
                <span class="stat-label">New notifications</span>
            </div>
            <i class="fa-solid fa-chevron-right stat-go" aria-hidden="true"></i>
        </a>
    </div>
    <?php endif; ?>

    <!-- Action needed: pending requirements + important notifications (own data only) -->
    <div class="action-grid<?= $isNewUser ? ' is-single' : '' ?>" id="action-needed">
        <?php if (!$isNewUser): ?>
        <section class="progress-card" aria-labelledby="reqs-title">
            <div class="progress-head">
                <div class="progress-title" id="reqs-title"><i class="fa-solid fa-list-check"></i> Pending Requirements</div>
                <a class="progress-link" href="?page=documents">My documents &rarr;</a>
            </div>
            <?php if (!$pendingReqs): ?>
                <p class="action-empty">
                    <?php if (array_filter($progressApps, static fn($a) => wfDocumentsUnlocked($a['status'] ?? ''))): ?>
                        <i class="fa-solid fa-circle-check" style="color:#16a34a"></i> Nothing pending. All your requirements are submitted and approved.
                    <?php else: ?>
                        No requirements due yet. Document upload opens once an application is approved.
                    <?php endif; ?>
                </p>
            <?php endif; ?>
            <?php if ($pendingReqs): ?><div class="hd-scroll"><!-- long list: scrolls inside the card --><?php endif; ?>
            <?php foreach ($pendingReqs as $appId => $group): ?>
                <div class="req-group">
                    <div class="req-group-head">
                        <span><?= h($group['app']['program_name'] ?? 'Program') ?></span>
                        <a class="progress-link" href="?page=my_application_detail&id=<?= (int)$appId ?>">Details &rarr;</a>
                    </div>
                    <ul class="action-list">
                        <?php foreach ($group['items'] as $item): [$rLabel, $rTone, $rIcon] = reqStateBadge($item['state']); ?>
                            <li class="req-item req-<?= h($item['state']) ?>">
                                <span class="req-main">
                                    <a class="action-name" href="<?= h($item['link']) ?>"><?= h($item['name']) ?></a>
                                    <span class="pill <?= h($rTone) ?>"><i class="fa-solid <?= h($rIcon) ?>"></i><?= h($rLabel) ?></span>
                                </span>
                                <?php if ($item['state'] === 'rejected'): ?>
                                    <span class="req-feedback"><i class="fa-solid fa-comment-dots"></i> <strong>Admin feedback:</strong> <?= h(trim($item['remark']) !== '' ? $item['remark'] : 'Incomplete – please comply. Upload a corrected copy.') ?></span>
                                <?php elseif ($item['state'] === 'missing'): ?>
                                    <span class="req-feedback todo"><i class="fa-solid fa-arrow-up-from-bracket"></i> Please upload this. <a href="<?= h($item['link']) ?>">Go &rarr;</a></span>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endforeach; ?>
            <?php if ($pendingReqs): ?></div><?php endif; ?>
        </section>
        <?php endif; ?>

        <section class="progress-card" aria-labelledby="alerts-title">
            <div class="progress-head">
                <div class="progress-title" id="alerts-title"><i class="fa-regular fa-bell"></i> Important Notifications</div>
                <a class="progress-link" href="?page=notifications">View all &rarr;</a>
            </div>
            <?php if (!$recentAlerts): ?>
                <p class="action-empty"><i class="fa-solid fa-circle-check" style="color:#16a34a"></i> You're all caught up. No unread notifications.</p>
            <?php else: ?>
                <ul class="action-list alerts hd-scroll">
                    <?php foreach ($recentAlerts as $alert): [$aTone, $aIcon] = alertTypeStyle((string)$alert['type']); ?>
                        <li>
                            <span class="alert-icon pill <?= h($aTone) ?>"><i class="fa-solid <?= h($aIcon) ?>"></i></span>
                            <span class="alert-body">
                                <strong><?= h($alert['title']) ?></strong>
                                <span><?= h(mb_strimwidth((string)$alert['message'], 0, 140, '…')) ?></span>
                                <small><time datetime="<?= h(hdDate($alert['created_at'], 'c')) ?>"><?= h(hdAgo($alert['created_at'])) ?></time></small>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($unreadCount > count($recentAlerts)): ?>
                    <p class="action-more"><?= $unreadCount - count($recentAlerts) ?> more unread in <a class="progress-link" href="?page=notifications">Notifications</a>.</p>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </div>

    <?php if (!$isNewUser): ?>
    <!-- My Progress: application + mobility (own data only) -->
    <section class="progress-section" id="my-progress">
        <h3><i class="fa-solid fa-route" aria-hidden="true"></i> My Application &amp; Mobility Progress</h3>

        <?php if (!$progressApps): ?>
            <div class="progress-empty">
                <?php if (!empty($isInbound)): ?>
                    <!-- Inbound participants do not pre-register; the office assigns their PSU program -->
                    Your PSU program has not been assigned yet. The Internationalization Office will add it for you.
                <?php else: ?>
                    You haven't applied to a program yet.
                    <a class="progress-link" href="?page=available_programs">Browse programs</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if (count($progressApps) > 1): ?><div class="hd-scroll hd-scroll-apps"><!-- more than one application --><?php endif; ?>
        <?php foreach ($progressApps as $pa):
            $status  = strtolower(trim((string)$pa['status']));
            $pa['status'] = $status;
            $mob     = mobilityProgress($pa);
            $reqTot  = (int)$pa['req_total'];
            $reqDone = min((int)$pa['req_done'], $reqTot);
            $docPct  = $reqTot > 0 ? (int)round($reqDone / $reqTot * 100) : 0;
            [$stLabel, $stTone, $stIcon] = appStatusBadge($status);
            [$jLabel, $jTone] = journeyStatusLabel($pa);
            [$dcLabel, $dcTone, $dcIcon] = docStatusBadge((string)($pa['documents_status'] ?? 'pending'));
        ?>
        <div class="progress-card">
            <div class="progress-head">
                <div>
                    <div class="progress-title"><?= h($pa['program_name'] ?? 'Program unavailable') ?></div>
                    <div class="progress-sub">
                        <?php if (!empty($pa['country_name'])): ?><?= h($pa['country_name']) ?> &bull; <?php endif; ?>
                        Applied <?= h(hdDate($pa['created_at'])) ?>
                    </div>
                    <div class="badge-row">
                        <span class="pill <?= h($stTone) ?>"><i class="fa-solid <?= h($stIcon) ?>"></i><?= h($stLabel) ?></span>
                        <?php if ($jLabel !== $stLabel): ?><span class="pill <?= h($jTone) ?>"><i class="fa-solid fa-route"></i><?= h($jLabel) ?></span><?php endif; ?>
                        <span class="pill <?= h($dcTone) ?>"><i class="fa-solid <?= h($dcIcon) ?>"></i><?= h($dcLabel) ?></span>
                    </div>
                </div>
                <a class="progress-link" href="?page=my_application_detail&id=<?= (int)$pa['id'] ?>">View details &rarr;</a>
            </div>

            <!-- Whole journey: documents -> travel -> ongoing -> travel completed -> program completed -->
            <?= journeyRender($pa) ?>

            <!-- Document progress (the checklist opens once the application is approved) -->
            <?php if ($reqTot > 0 && wfPassedApproval($status)): ?>
                <div class="bar gold" aria-hidden="true"><span style="width: <?= $docPct ?>%"></span></div>
                <div class="bar-label"><span>Required documents uploaded</span><span><?= $reqDone ?> / <?= $reqTot ?></span></div>
            <?php endif; ?>

            <!-- Mobility progress -->
            <div class="mobility-block">
                <div class="progress-head">
                    <div class="progress-title">Mobility</div>
                    <span class="pill <?= h($mob['tone']) ?>"><?= h($mob['label']) ?></span>
                </div>
                <div class="bar <?= $mob['tone'] === 'green' ? 'green' : '' ?>" aria-hidden="true"><span style="width: <?= (int)$mob['pct'] ?>%"></span></div>
                <div class="bar-label"><span><?= h($mob['note']) ?></span><span><?= (int)$mob['pct'] ?>%</span></div>
                <div class="progress-meta">
                    <?php if (!empty($pa['start_date']) && !empty($pa['end_date'])): ?>
                        <span><i class="fa-regular fa-calendar"></i> <strong><?= h(hdDate($pa['start_date'])) ?></strong> – <strong><?= h(hdDate($pa['end_date'])) ?></strong></span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
        <?php if (count($progressApps) > 1): ?></div><?php endif; ?>

    </section>
    <?php endif; ?>

    <section class="hd-help" aria-labelledby="help-title">
        <span class="hd-help-icon" aria-hidden="true"><i class="fa-regular fa-life-ring"></i></span>
        <div>
            <h3 id="help-title">Need help?</h3>
            <p>Questions about programs, requirements or travel? Read the FAQs or contact the Internationalization Office.</p>
        </div>
        <div class="hd-help-actions">
            <a href="../public/website.php#faq" target="_blank" rel="noopener"><i class="fa-regular fa-circle-question"></i> FAQs</a>
            <a href="../public/website.php#contact" target="_blank" rel="noopener"><i class="fa-regular fa-envelope"></i> Contact the office</a>
        </div>
    </section>

</div>