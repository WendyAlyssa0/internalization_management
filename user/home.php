<?php
require __DIR__ . '/download_handler.php';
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
        SELECT r.requirement_name, ud.status AS review_status, ud.file_path, $udRemark AS remark
        FROM program_requirements pr
        INNER JOIN requirements r ON r.id = pr.requirement_id
        LEFT JOIN user_documents ud ON ud.id = (
            SELECT ud2.id FROM user_documents ud2
            WHERE ud2.user_id = ? AND ud2.requirement_id = pr.id
              AND (ud2.application_id = ? OR ud2.application_id IS NULL)
            ORDER BY (ud2.application_id IS NULL) ASC, ud2.uploaded_at DESC
            LIMIT 1
        )
        WHERE pr.program_id = (SELECT program_id FROM applications WHERE id = ? AND applicant_id = ?)
          AND pr.is_required = 1 AND $docTypePr
        ORDER BY (ud.status = 'rejected') DESC, (ud.file_path IS NULL) DESC, r.requirement_name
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
        LIMIT 5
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
?>

<style>
    /* Local scoped styles for home dashboard to ensure consistency */
    .home-dashboard {
        display: flex;
        flex-direction: column;
        gap: 24px;
        width: 100%;
    }

    /* Welcome Header */
    .welcome-header {
        margin-bottom: 8px;
    }
    .welcome-header h2 {
        font-family: var(--font-heading);
        font-size: 1.8rem;
        font-weight: 800;
        color: var(--psu-navy);
        margin-bottom: 6px;
        letter-spacing: -0.02em;
    }
    .welcome-header p {
        color: var(--text-muted);
        font-size: 1rem;
    }

    /* Stat Cards Grid */
    .stat-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
        gap: 20px;
    }

    .stat-card {
        background: var(--white);
        border: 1px solid var(--border-light);
        border-radius: var(--radius);
        padding: 24px;
        display: flex;
        align-items: center;
        gap: 16px;
        box-shadow: var(--shadow-sm);
        transition: var(--transition);
    }

    .stat-card:hover {
        border-color: var(--psu-gold);
        box-shadow: var(--shadow-card);
        transform: translateY(-2px);
    }

    .stat-icon {
        width: 56px;
        height: 56px;
        border-radius: 14px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.4rem;
        flex-shrink: 0;
    }
    .stat-icon.blue  { background: #eff6ff; color: #2563eb; }
    .stat-icon.gold  { background: #fefce8; color: #ca8a04; }
    .stat-icon.green { background: #f0fdf4; color: #16a34a; }
    .stat-icon.red   { background: #fef2f2; color: #dc2626; }

    .stat-content {
        display: flex;
        flex-direction: column;
    }
    .stat-value {
        font-family: var(--font-heading);
        font-size: 1.75rem;
        font-weight: 800;
        color: var(--psu-navy);
        line-height: 1.1;
    }
    .stat-label {
        font-size: 0.85rem;
        font-weight: 500;
        color: var(--text-muted);
        margin-top: 4px;
    }

    /* Approved Banner */
    .approval-banner {
        background: linear-gradient(135deg, var(--psu-navy) 0%, #162c4d 100%);
        background-image: 
            linear-gradient(rgba(255, 255, 255, 0.04) 1px, transparent 1px),
            linear-gradient(90deg, rgba(255, 255, 255, 0.04) 1px, transparent 1px),
            linear-gradient(135deg, var(--psu-navy) 0%, #162c4d 100%);
        background-size: 40px 40px, 40px 40px, 100% 100%;
        border-radius: var(--radius-lg);
        padding: 32px;
        display: flex;
        gap: 24px;
        align-items: flex-start;
        color: var(--white);
        border: 1px solid rgba(255, 255, 255, 0.1);
        box-shadow: 0 10px 25px -5px rgba(11, 26, 48, 0.4);
        margin-top: 8px;
    }

    .banner-icon {
        width: 56px;
        height: 56px;
        background: rgba(228, 177, 52, 0.15);
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
        color: var(--psu-gold);
        font-size: 1.75rem;
        flex-shrink: 0;
        border: 1px solid rgba(228, 177, 52, 0.3);
    }

    .banner-body h3 {
        color: var(--white);
        font-family: var(--font-heading);
        font-size: 1.35rem;
        margin-bottom: 8px;
    }
    .banner-body p {
        color: var(--text-light);
        font-size: 0.95rem;
        margin-bottom: 6px;
    }
    .banner-body p strong {
        color: var(--white);
        font-weight: 600;
    }
    .banner-dates {
        display: flex;
        align-items: center;
        gap: 8px;
        font-size: 0.85rem;
        color: #cbd5e1 !important;
        margin-bottom: 20px !important;
    }

    .btn-gold {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        background: var(--psu-gold);
        color: var(--psu-navy);
        font-family: var(--font-heading);
        font-weight: 700;
        font-size: 0.9rem;
        padding: 12px 24px;
        border-radius: var(--radius-sm);
        transition: var(--transition);
        box-shadow: 0 4px 12px rgba(228, 177, 52, 0.2);
    }
    .btn-gold:hover {
        background: var(--psu-gold-light);
        transform: translateY(-1px);
        box-shadow: 0 6px 16px rgba(228, 177, 52, 0.3);
    }

    /* My Progress */
    .progress-section { display: flex; flex-direction: column; gap: 20px; }
    .progress-section > h3 { font-family: var(--font-heading); font-size: 1.2rem; font-weight: 800; color: var(--psu-navy); }
    .progress-card {
        background: var(--white); border: 1px solid var(--border-light);
        border-radius: var(--radius); padding: 24px; box-shadow: var(--shadow-sm);
    }
    .progress-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap; margin-bottom: 20px; }
    .progress-title { font-family: var(--font-heading); font-weight: 700; font-size: 1.05rem; color: var(--psu-navy); }
    .progress-sub { font-size: .85rem; color: var(--text-muted); margin-top: 2px; }
    .progress-link { font-size: .85rem; font-weight: 700; color: var(--psu-blue); }
    .progress-link:hover { color: var(--psu-gold); }

    /* Journey tracker (config/journey.php) */
    .journey { list-style: none; margin: 0 0 20px; padding: 0; display: grid; grid-template-columns: repeat(6, 1fr); gap: 6px; }
    .journey-step { position: relative; text-align: center; font-size: .76rem; color: var(--text-light); }
    .journey-step::before { content: ''; position: absolute; top: 17px; left: -50%; width: 100%; height: 3px; background: var(--border-light); z-index: 0; }
    .journey-step:first-child::before { display: none; }
    .journey-dot { position: relative; z-index: 1; width: 36px; height: 36px; margin: 0 auto 8px; border-radius: 50%; display: flex; align-items: center; justify-content: center;
                   background: var(--white); border: 3px solid var(--border-light); font-size: .85rem; }
    .journey-text strong { display: block; color: inherit; font-size: .8rem; }
    .journey-text small { display: block; font-size: .7rem; color: var(--text-muted); margin-top: 2px; }
    .journey-step.j-done { color: var(--psu-navy); }
    .journey-step.j-done::before, .journey-step.j-current::before { background: #16a34a; }
    .journey-step.j-done .journey-dot { background: #16a34a; border-color: #16a34a; color: #fff; }
    .journey-step.j-current { color: var(--psu-navy); }
    .journey-step.j-current .journey-dot { border-color: var(--psu-gold); background: #fffbeb; color: #92400e; box-shadow: 0 0 0 4px rgba(255, 214, 64, .25); }
    .journey-step.j-error { color: #b91c1c; }
    .journey-step.j-error .journey-dot { background: #dc2626; border-color: #dc2626; color: #fff; }
    @media (max-width: 760px) {
        .journey { grid-template-columns: 1fr; gap: 10px; }
        .journey-step { display: flex; align-items: center; gap: 12px; text-align: left; }
        .journey-step::before { display: none; }
        .journey-dot { margin: 0; flex: 0 0 36px; }
    }
    .bar { height: 10px; background: var(--border-light); border-radius: 999px; overflow: hidden; }
    .bar > span { display: block; height: 100%; border-radius: 999px; background: var(--psu-blue); }
    .bar.green > span { background: #16a34a; }
    .bar.gold  > span { background: var(--psu-gold); }
    .bar-label { display: flex; justify-content: space-between; font-size: .8rem; color: var(--text-muted); margin: 6px 0 14px; }
    .progress-meta { display: flex; flex-wrap: wrap; gap: 10px 24px; font-size: .85rem; color: var(--text-muted); }
    .progress-meta strong { color: var(--psu-navy); }
    .pill { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: .72rem; font-weight: 800; text-transform: uppercase; letter-spacing: .04em; }
    .pill.green { background: #ecfdf5; color: #047857; }
    .pill.gold  { background: #fffbeb; color: #92400e; }
    .pill.blue  { background: #eff6ff; color: #1d4ed8; }
    .pill.red   { background: #fef2f2; color: #b91c1c; }
    .pill.navy { background: #e2e8f0; color: var(--psu-navy); }
    .pill.gray { background: #f1f5f9; color: var(--text-muted); }
    .pill i { margin-right: 4px; }
    .badge-row { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; }
    .progress-empty { text-align: center; color: var(--text-muted); padding: 28px 16px; border: 2px dashed var(--border-light); border-radius: var(--radius); }

    /* Action needed: pending requirements + notifications */
    .action-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 20px; align-items: start; }
    .action-grid .progress-title i { color: var(--psu-gold-deep, #c9b800); margin-right: 6px; }
    .action-empty { color: var(--text-muted); font-size: .9rem; margin: 0; }
    .action-more { color: var(--text-muted); font-size: .82rem; margin: 12px 0 0; }
    .req-item { flex-direction: column; align-items: stretch !important; gap: 6px !important; padding: 10px 12px; border-radius: 10px; background: var(--bg-main, #f7f9fc); border-left: 4px solid var(--border-light); }
    .req-item.req-rejected { border-left-color: #dc2626; background: #fef6f6; }
    .req-item.req-missing { border-left-color: #f59e0b; }
    .req-item.req-pending { border-left-color: var(--psu-gold); }
    .req-main { display: flex; justify-content: space-between; align-items: center; gap: 12px; }
    .req-main .action-name { font-weight: 600; color: var(--psu-navy); }
    .req-feedback { font-size: .82rem; color: #b91c1c; }
    .req-feedback.todo { color: #92400e; }
    .req-feedback a { font-weight: 700; }
    .req-group + .req-group { margin-top: 16px; padding-top: 16px; border-top: 1px solid var(--border-light); }
    .req-group-head { display: flex; justify-content: space-between; gap: 12px; font-weight: 700; color: var(--psu-navy); font-size: .9rem; margin-bottom: 8px; }
    .action-list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 10px; }
    .action-list li { display: flex; justify-content: space-between; align-items: center; gap: 12px; font-size: .88rem; }
    .action-name { color: var(--text-main, #0f172a); }
    .action-list.alerts li { justify-content: flex-start; align-items: flex-start; }
    .alert-icon { flex-shrink: 0; padding: 6px 8px; }
    .alert-icon i { margin: 0; }
    .alert-body { display: flex; flex-direction: column; gap: 2px; min-width: 0; }
    .alert-body strong { color: var(--psu-navy); font-size: .88rem; }
    .alert-body span { color: var(--text-muted); font-size: .84rem; overflow-wrap: anywhere; }
    .alert-body small { color: var(--text-light); font-size: .75rem; }
    @media (max-width: 900px) { .action-grid { grid-template-columns: 1fr; } }

    /* My flight (from Travel Information) */
    .travel-pass { background: var(--white); border: 1px solid var(--border-light); border-radius: var(--radius-lg, 18px); box-shadow: var(--shadow-sm); overflow: hidden; }
    .tp-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; padding: 18px 24px; border-bottom: 1px dashed var(--border-light); }
    .tp-head h3 { margin: 0; font-family: var(--font-heading); font-size: 1.1rem; font-weight: 800; color: var(--psu-navy); display: flex; align-items: center; gap: 10px; }
    .tp-head h3 i { color: var(--psu-gold); }
    .tp-route { display: grid; grid-template-columns: 1fr auto 1fr; align-items: center; gap: 18px; padding: 22px 24px;
        background: linear-gradient(135deg, var(--psu-navy) 0%, #1d3f93 100%); color: #fff; }
    .tp-route small { display: block; font-size: .68rem; font-weight: 800; letter-spacing: .12em; text-transform: uppercase; color: var(--psu-gold); }
    .tp-route b { display: block; margin-top: 4px; font-family: var(--font-heading); font-size: 1.25rem; overflow-wrap: anywhere; }
    .tp-route span { display: block; margin-top: 4px; font-size: .85rem; color: #cbd5e1; }
    .tp-route .to { text-align: right; }
    .tp-plane { display: flex; align-items: center; gap: 8px; color: var(--psu-gold); font-size: 1.3rem; }
    .tp-plane::before, .tp-plane::after { content: ''; width: 34px; border-top: 2px dashed rgba(240, 180, 41, .6); }
    .tp-facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); background: var(--white); overflow: hidden; }
    .tp-fact { background: var(--white); padding: 14px 20px; box-shadow: 1px 0 0 var(--border-light), 0 1px 0 var(--border-light); }
    .tp-fact small { display: block; font-size: .7rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--text-muted); }
    .tp-fact strong { display: block; margin-top: 4px; color: var(--psu-navy); font-size: .95rem; overflow-wrap: anywhere; }
    .tp-foot { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; flex-wrap: wrap; padding: 16px 24px; border-top: 1px solid var(--border-light); font-size: .88rem; color: var(--text-muted); }
    .tp-foot p { margin: 0; white-space: pre-line; overflow-wrap: anywhere; }
    .tp-foot i { color: var(--psu-gold); margin-right: 6px; }
    .banner-body .banner-countdown { display: flex; width: fit-content; align-items: center; gap: 8px; margin: 0 0 16px; padding: 6px 14px; border-radius: 999px; background: rgba(240, 180, 41, .16); color: var(--psu-gold); font-weight: 700; font-size: .88rem; }
    @media (max-width: 600px) {
        .tp-route { grid-template-columns: 1fr; text-align: left; }
        .tp-route .to { text-align: left; }
        .tp-plane { transform: rotate(90deg); justify-self: start; }
    }

    @media (max-width: 600px) {
        .approval-banner {
            flex-direction: column;
            gap: 16px;
            padding: 24px;
        }
    }
</style>

<div class="home-dashboard">

    <!-- Welcome Header -->
    <div class="welcome-header" id="overview">
        <h2>Welcome back, <?= h($user['first_name'] ?? 'Applicant') ?>!</h2>
        <p><?= h(site_text('portal_intro_home')) ?></p>
    </div>

    <!-- Approved Banner (Moved to top for immediate visibility) -->
    <?php if ($approved): ?>
    <div class="approval-banner">
        <div class="banner-icon">
            <i class="fa-solid fa-circle-check"></i>
        </div>
        <div class="banner-body">
            <h3>Your application was approved!</h3>
            <p><strong><?= h($approved['program_name'] ?? 'Approved program') ?></strong>
               <?php if (!empty($approved['host_country'])): ?> — <?= h($approved['host_country']) ?><?php endif; ?>
            </p>
            <?php if (!empty($approved['program_start_date']) && !empty($approved['program_end_date'])): ?>
                <p class="banner-dates">
                    <i class="fa-regular fa-calendar"></i> 
                    <?= h(date('M d, Y', strtotime($approved['program_start_date']))) ?> – <?= h(date('M d, Y', strtotime($approved['program_end_date']))) ?>
                </p>
            <?php endif; ?>
            <?php if ($travelInfo && $travelCountText !== ''): ?>
                <p class="banner-countdown"><i class="fa-solid fa-plane-departure"></i> <?= h($travelCountText) ?></p>
            <?php endif; ?>
            <a class="btn-gold" href="?page=my_application_detail&id=<?= (int)$approved['id'] ?>">
                View Full Details <i class="fa-solid fa-arrow-right"></i>
            </a>
        </div>
    </div>
    <?php endif; ?>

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

    <!-- Stat Cards -->
    <div class="stat-grid" id="stats">
        <div class="stat-card">
            <div class="stat-icon blue"><i class="fa-regular fa-file-lines"></i></div>
            <div class="stat-content">
                <span class="stat-value"><?= array_sum($statusCounts) ?></span>
                <span class="stat-label">Total Applications</span>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon gold"><i class="fa-solid fa-hourglass-half"></i></div>
            <div class="stat-content">
                <span class="stat-value"><?= $pendingCount + $underReviewCount ?></span>
                <span class="stat-label">Pending / In Review</span>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon green"><i class="fa-solid fa-circle-check"></i></div>
            <div class="stat-content">
                <span class="stat-value"><?= $approvedCount ?></span>
                <span class="stat-label">Approved</span>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon red"><i class="fa-regular fa-bell"></i></div>
            <div class="stat-content">
                <span class="stat-value"><?= $unreadCount ?? 0 ?></span>
                <span class="stat-label">Unread Alerts</span>
            </div>
        </div>
    </div>

    <!-- Action needed: pending requirements + important notifications (own data only) -->
    <div class="action-grid" id="action-needed">
        <section class="progress-card" aria-labelledby="reqs-title">
            <div class="progress-head" style="margin-bottom: 14px;">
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
        </section>

        <section class="progress-card" aria-labelledby="alerts-title">
            <div class="progress-head" style="margin-bottom: 14px;">
                <div class="progress-title" id="alerts-title"><i class="fa-regular fa-bell"></i> Important Notifications</div>
                <a class="progress-link" href="?page=notifications">View all &rarr;</a>
            </div>
            <?php if (!$recentAlerts): ?>
                <p class="action-empty"><i class="fa-solid fa-circle-check" style="color:#16a34a"></i> You're all caught up. No unread notifications.</p>
            <?php else: ?>
                <ul class="action-list alerts">
                    <?php foreach ($recentAlerts as $alert): [$aTone, $aIcon] = alertTypeStyle((string)$alert['type']); ?>
                        <li>
                            <span class="alert-icon pill <?= h($aTone) ?>"><i class="fa-solid <?= h($aIcon) ?>"></i></span>
                            <span class="alert-body">
                                <strong><?= h($alert['title']) ?></strong>
                                <span><?= h(mb_strimwidth((string)$alert['message'], 0, 140, '…')) ?></span>
                                <small><?= h(date('M j, Y g:i A', strtotime((string)$alert['created_at']))) ?></small>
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

    <!-- My Progress: application + mobility (own data only) -->
    <section class="progress-section" id="my-progress">
        <h3>My Application &amp; Mobility Progress</h3>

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
                        Applied <?= h(date('M j, Y', strtotime((string)$pa['created_at']))) ?>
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
            <div style="border-top: 1px solid var(--border-light); padding-top: 16px;">
                <div class="progress-head" style="margin-bottom: 10px;">
                    <div class="progress-title" style="font-size: .95rem;">Mobility</div>
                    <span class="pill <?= h($mob['tone']) ?>"><?= h($mob['label']) ?></span>
                </div>
                <div class="bar <?= $mob['tone'] === 'green' ? 'green' : '' ?>" aria-hidden="true"><span style="width: <?= (int)$mob['pct'] ?>%"></span></div>
                <div class="bar-label"><span><?= h($mob['note']) ?></span><span><?= (int)$mob['pct'] ?>%</span></div>
                <div class="progress-meta">
                    <?php if (!empty($pa['start_date']) && !empty($pa['end_date'])): ?>
                        <span><i class="fa-regular fa-calendar"></i> <strong><?= h(date('M j, Y', strtotime($pa['start_date']))) ?></strong> – <strong><?= h(date('M j, Y', strtotime($pa['end_date']))) ?></strong></span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endforeach; ?>

    </section>

</div>