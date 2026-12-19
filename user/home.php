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
    /* =====================================================================
       Home dashboard. Colours follow the sign-in / forgot-password pages:
       navy #0c1f4a to PSU blue #1d3f93, gold #f0b429 (light #f6cf6b, deep #b98512).
       Every rule is scoped under .home-dashboard so other portal pages are not affected.
       ===================================================================== */
    .home-dashboard {
        --hd-navy: #0c1f4a; --hd-mid: #12296b; --hd-blue: #1d3f93;
        --hd-gold: #f0b429; --hd-gold-light: #f6cf6b; --hd-gold-deep: #b98512;
        --hd-tint: #f3f6fc; --hd-line: var(--border-light, #e2e8f0);
        --hd-muted: var(--text-muted, #475569);
        --hd-card-shadow: 0 1px 2px rgba(12, 31, 74, .05), 0 14px 32px -20px rgba(12, 31, 74, .28);
        display: flex;
        flex-direction: column;
        gap: 24px;
        width: 100%;
    }

    /* ---------- Welcome ----------
       Kept at low specificity on purpose: another stylesheet turns this header into a
       dark photo banner with white text, and these rules must not override it. */
    .welcome-header { margin-bottom: 0; }
    .welcome-header h2 { font-family: var(--font-heading); font-size: 1.8rem; font-weight: 800; color: var(--psu-navy); margin-bottom: 6px; letter-spacing: -0.02em; }
    .welcome-header p { color: var(--text-muted); font-size: 1rem; }

    /* ---------- Shared card look (gold top edge, soft shadow) ---------- */
    .home-dashboard .progress-card,
    .home-dashboard .travel-pass {
        background: var(--white, #fff);
        border: 1px solid var(--hd-line);
        border-top: 4px solid var(--hd-gold);
        border-radius: 16px;
        box-shadow: var(--hd-card-shadow);
    }
    .home-dashboard .progress-card { padding: 22px 24px; }

    /* Card titles: navy-to-blue icon circle with a gold icon (same as the inbound page) */
    .home-dashboard .progress-title,
    .home-dashboard .tp-head h3,
    .home-dashboard .progress-section > h3 {
        display: flex; align-items: center; gap: 10px;
        font-family: var(--font-heading); font-weight: 800; color: var(--hd-navy);
    }
    .home-dashboard .progress-title { font-size: 1.05rem; }
    .home-dashboard .progress-title > i,
    .home-dashboard .tp-head h3 > i,
    .home-dashboard .progress-section > h3 > i {
        width: 34px; height: 34px; flex-shrink: 0; margin: 0;
        display: inline-flex; align-items: center; justify-content: center;
        border-radius: 50%; font-size: .85rem;
        background: linear-gradient(135deg, var(--hd-navy), var(--hd-blue));
        color: var(--hd-gold);
        box-shadow: 0 8px 18px -8px rgba(12, 31, 74, .6);
    }

    .home-dashboard .progress-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap; margin-bottom: 18px; }
    .home-dashboard .progress-sub { font-size: .85rem; color: var(--hd-muted); margin-top: 4px; }
    .home-dashboard .progress-link {
        display: inline-flex; align-items: center; gap: 4px; white-space: nowrap;
        font-size: .85rem; font-weight: 700; color: var(--hd-blue);
        padding: 4px 10px; margin: -4px -10px; border-radius: 999px;
        transition: background .2s, color .2s;
    }
    .home-dashboard .progress-link:hover { background: #eef2fb; color: var(--hd-navy); }

    /* ---------- Stat cards (now links) ---------- */
    .home-dashboard .stat-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
        gap: 16px;
    }
    .home-dashboard .stat-card {
        position: relative; overflow: hidden;
        display: flex; align-items: center; gap: 16px;
        padding: 20px 22px;
        background: var(--white, #fff);
        border: 1px solid var(--hd-line);
        border-radius: 16px;
        box-shadow: var(--hd-card-shadow);
        color: inherit; text-decoration: none;
        transition: transform .2s, box-shadow .2s, border-color .2s;
    }
    .home-dashboard .stat-card::before {
        content: ""; position: absolute; left: 0; top: 0; bottom: 0; width: 4px;
        background: var(--stat-accent, var(--hd-blue));
    }
    .home-dashboard .stat-card:hover { transform: translateY(-3px); border-color: var(--hd-gold); box-shadow: 0 18px 36px -18px rgba(12, 31, 74, .35); }
    .home-dashboard .stat-card.blue  { --stat-accent: var(--hd-blue); }
    .home-dashboard .stat-card.gold  { --stat-accent: var(--hd-gold); }
    .home-dashboard .stat-card.green { --stat-accent: #16a34a; }
    .home-dashboard .stat-card.red   { --stat-accent: #dc2626; }
    .home-dashboard .stat-icon {
        width: 52px; height: 52px; flex-shrink: 0; border-radius: 14px;
        display: flex; align-items: center; justify-content: center; font-size: 1.3rem;
    }
    .home-dashboard .stat-icon.blue  { background: linear-gradient(135deg, var(--hd-navy), var(--hd-blue)); color: var(--hd-gold); }
    .home-dashboard .stat-icon.gold  { background: #fdf3d6; color: var(--hd-gold-deep); }
    .home-dashboard .stat-icon.green { background: #ecfdf5; color: #16a34a; }
    .home-dashboard .stat-icon.red   { background: #fef2f2; color: #dc2626; }
    .home-dashboard .stat-content { display: flex; flex-direction: column; min-width: 0; }
    .home-dashboard .stat-value {
        font-family: var(--font-heading); font-size: 1.9rem; font-weight: 800; line-height: 1;
        color: var(--hd-navy); font-variant-numeric: tabular-nums;
    }
    .home-dashboard .stat-label { font-size: .84rem; font-weight: 600; color: var(--hd-muted); margin-top: 6px; }
    .home-dashboard .stat-go {
        margin-left: auto; align-self: center; font-size: .8rem; color: #94a3b8;
        transition: transform .2s, color .2s;
    }
    .home-dashboard .stat-card:hover .stat-go { color: var(--hd-blue); transform: translateX(3px); }

    /* ---------- Buttons ---------- */
    .home-dashboard .btn-gold {
        display: inline-flex; align-items: center; gap: 8px;
        background: var(--hd-gold); color: var(--hd-navy);
        font-family: var(--font-heading); font-weight: 700; font-size: .9rem;
        padding: 12px 24px; border-radius: var(--radius-sm, 8px);
        box-shadow: 0 10px 24px -8px rgba(240, 180, 41, .7);
        transition: background .2s, transform .2s, box-shadow .2s;
    }
    .home-dashboard .btn-gold:hover { background: var(--hd-gold-light); transform: translateY(-1px); }

    /* Approved Banner: same colours as the sign-in / forgot-password panel
       (navy #0c1f4a to PSU blue #1d3f93, gold #f0b429). Colours use !important
       because another stylesheet gives this card a light background, which left
       its white text unreadable. */
    .home-dashboard .approval-banner {
        position: relative;
        overflow: hidden;
        background:
            radial-gradient(520px 300px at 100% 0%, rgba(240, 180, 41, .18), transparent 60%),
            radial-gradient(480px 380px at 0% 100%, rgba(29, 63, 147, .6), transparent 70%),
            linear-gradient(160deg, #0c1f4a 0%, #12296b 55%, #1d3f93 120%) !important;
        border: 1px solid rgba(255, 255, 255, .08) !important;
        border-radius: var(--radius-lg);
        padding: 32px 32px 36px;
        display: flex;
        gap: 24px;
        align-items: flex-start;
        color: #fff !important;
        box-shadow: 0 24px 48px -16px rgba(12, 31, 74, .45);
        margin-top: 8px;
    }
    .home-dashboard .approval-banner::before { content: none !important; }
    .home-dashboard .approval-banner::after {
        content: "" !important; display: block !important;
        position: absolute; left: 0; right: 0; bottom: 0; top: auto;
        width: auto; height: 5px; border-radius: 0; opacity: 1; filter: none;
        background: linear-gradient(90deg, #f0b429, #b98512) !important;
    }

    .home-dashboard .approval-banner .banner-icon {
        width: 56px;
        height: 56px;
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        font-size: 1.6rem;
        background: #f0b429 !important;
        color: #0c1f4a !important;
        border: 0 !important;
        box-shadow: 0 0 0 6px rgba(240, 180, 41, .18), 0 10px 22px -8px rgba(240, 180, 41, .7);
    }
    .home-dashboard .approval-banner .banner-icon i { color: inherit !important; }

    .home-dashboard .approval-banner .banner-body h3 {
        color: #fff !important;
        font-family: var(--font-heading);
        font-size: 1.35rem;
        margin-bottom: 8px;
    }
    .home-dashboard .approval-banner .banner-body p {
        color: rgba(255, 255, 255, .82) !important;
        font-size: 0.95rem;
        margin-bottom: 10px;
    }
    .home-dashboard .approval-banner .banner-body p strong {
        color: #fff !important;
        font-weight: 700;
    }
    /* Dates: glass pill, like the step cards on the sign-in page */
    .home-dashboard .approval-banner .banner-dates {
        display: flex;
        width: fit-content;
        align-items: center;
        gap: 8px;
        padding: 6px 14px;
        border-radius: 999px;
        background: rgba(255, 255, 255, .08) !important;
        border: 1px solid rgba(255, 255, 255, .16);
        font-size: 0.85rem;
        color: #e2e8f0 !important;
        margin-bottom: 12px !important;
    }
    .home-dashboard .approval-banner .banner-dates i { color: #f0b429 !important; }

    .home-dashboard .approval-banner .banner-countdown { display: flex; width: fit-content; align-items: center; gap: 8px; margin: 0 0 18px; padding: 6px 14px; border-radius: 999px;
        background: rgba(240, 180, 41, .16) !important; border: 1px solid rgba(240, 180, 41, .4); color: #f6cf6b !important; font-weight: 700; font-size: .88rem; }
    .home-dashboard .approval-banner .banner-countdown i { color: #f0b429 !important; }

    /* ---------- My flight ---------- */
    .home-dashboard .travel-pass { overflow: hidden; }
    .home-dashboard .tp-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; padding: 16px 24px; }
    .home-dashboard .tp-head h3 { margin: 0; font-size: 1.1rem; }
    .home-dashboard .tp-route {
        position: relative;
        display: grid; grid-template-columns: 1fr auto 1fr; align-items: center; gap: 18px;
        padding: 24px;
        background:
            radial-gradient(420px 200px at 100% 0%, rgba(240, 180, 41, .16), transparent 60%),
            linear-gradient(160deg, var(--hd-navy) 0%, var(--hd-mid) 55%, var(--hd-blue) 120%);
        color: #fff;
    }
    .home-dashboard .tp-route small { display: block; font-size: .68rem; font-weight: 800; letter-spacing: .12em; text-transform: uppercase; color: var(--hd-gold); }
    .home-dashboard .tp-route b { display: block; margin-top: 4px; font-family: var(--font-heading); font-size: 1.35rem; color: #fff; overflow-wrap: anywhere; }
    .home-dashboard .tp-route span { display: block; margin-top: 4px; font-size: .85rem; color: rgba(255, 255, 255, .78); }
    .home-dashboard .tp-route .to { text-align: right; }
    .home-dashboard .tp-plane { display: flex; align-items: center; gap: 8px; color: var(--hd-gold); font-size: 1.3rem; }
    .home-dashboard .tp-plane::before, .home-dashboard .tp-plane::after { content: ''; width: 40px; border-top: 2px dashed rgba(240, 180, 41, .6); }
    .home-dashboard .tp-facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 10px; padding: 16px 24px 4px; }
    .home-dashboard .tp-fact { background: var(--hd-tint); border-left: 3px solid var(--hd-gold); border-radius: 8px; padding: 10px 14px; box-shadow: none; }
    .home-dashboard .tp-fact small { display: block; font-size: .68rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--hd-muted); }
    .home-dashboard .tp-fact strong { display: block; margin-top: 3px; color: var(--hd-navy); font-size: .95rem; overflow-wrap: anywhere; }
    .home-dashboard .tp-foot { display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap; padding: 14px 24px 18px; font-size: .86rem; color: var(--hd-muted); }
    .home-dashboard .tp-foot p { margin: 0; white-space: pre-line; overflow-wrap: anywhere; }
    .home-dashboard .tp-foot i { color: var(--hd-blue); margin-right: 6px; }

    /* ---------- Pills (sentence case reads better than all caps) ---------- */
    .home-dashboard .pill {
        display: inline-flex; align-items: center; gap: 6px;
        padding: 4px 11px; border-radius: 999px; border: 1px solid transparent;
        font-size: .76rem; font-weight: 700; line-height: 1.4; white-space: nowrap;
    }
    .home-dashboard .pill i { margin: 0; font-size: .8em; }
    .home-dashboard .pill.green { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
    .home-dashboard .pill.gold  { background: #fffbeb; color: #92400e; border-color: #fde68a; }
    .home-dashboard .pill.blue  { background: #eef2fb; color: var(--hd-blue); border-color: #c9d6f2; }
    .home-dashboard .pill.red   { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
    .home-dashboard .pill.navy  { background: var(--hd-navy); color: #fff; }
    .home-dashboard .pill.gray  { background: #f1f5f9; color: var(--hd-muted); border-color: var(--hd-line); }
    .home-dashboard .badge-row { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }

    /* ---------- Needs attention ---------- */
    .home-dashboard .action-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 20px; align-items: start; }
    .home-dashboard .action-grid .progress-head { margin-bottom: 14px; align-items: center; }
    .home-dashboard .action-empty {
        display: flex; align-items: flex-start; gap: 10px; margin: 0;
        padding: 14px 16px; border-radius: 10px; background: var(--hd-tint);
        color: var(--hd-muted); font-size: .9rem;
    }
    .home-dashboard .action-empty i { margin-top: 3px; }
    .home-dashboard .action-more { color: var(--hd-muted); font-size: .82rem; margin: 12px 0 0; }
    .home-dashboard .action-list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 10px; }
    .home-dashboard .action-list li { display: flex; justify-content: space-between; align-items: center; gap: 12px; font-size: .88rem; }
    .home-dashboard .req-group + .req-group { margin-top: 16px; padding-top: 16px; border-top: 1px dashed var(--hd-line); }
    .home-dashboard .req-group-head { display: flex; justify-content: space-between; align-items: center; gap: 12px; font-weight: 700; color: var(--hd-navy); font-size: .9rem; margin-bottom: 10px; }
    .home-dashboard .req-item {
        flex-direction: column; align-items: stretch !important; gap: 6px !important;
        padding: 12px 14px; border-radius: 10px;
        background: var(--hd-tint); border-left: 4px solid var(--hd-line);
        transition: background .2s;
    }
    .home-dashboard .req-item:hover { background: #eef2fb; }
    .home-dashboard .req-item.req-rejected { border-left-color: #dc2626; background: #fef6f6; }
    .home-dashboard .req-item.req-missing  { border-left-color: #f59e0b; background: #fffaf0; }
    .home-dashboard .req-item.req-pending  { border-left-color: var(--hd-gold); }
    .home-dashboard .req-main { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; }
    .home-dashboard .req-main .action-name { font-weight: 700; color: var(--hd-navy); }
    .home-dashboard .req-main .action-name:hover { color: var(--hd-blue); text-decoration: underline; }
    .home-dashboard .req-feedback { font-size: .82rem; color: #b91c1c; line-height: 1.5; }
    .home-dashboard .req-feedback.todo { color: #92400e; }
    .home-dashboard .req-feedback a { font-weight: 700; color: inherit; text-decoration: underline; }

    /* Notifications */
    .home-dashboard .action-list.alerts li {
        justify-content: flex-start; align-items: flex-start;
        padding: 10px 12px; border-radius: 10px; transition: background .2s;
    }
    .home-dashboard .action-list.alerts li:hover { background: var(--hd-tint); }
    .home-dashboard .alert-icon.pill {
        flex-shrink: 0; width: 34px; height: 34px; padding: 0; justify-content: center; border-radius: 50%;
    }
    .home-dashboard .alert-body { display: flex; flex-direction: column; gap: 2px; min-width: 0; }
    .home-dashboard .alert-body strong { color: var(--hd-navy); font-size: .9rem; }
    .home-dashboard .alert-body span { color: var(--hd-muted); font-size: .84rem; overflow-wrap: anywhere; }
    .home-dashboard .alert-body small { color: #64748b; font-size: .75rem; }

    /* ---------- Progress ---------- */
    .home-dashboard .progress-section { display: flex; flex-direction: column; gap: 16px; }
    .home-dashboard .progress-section > h3 { font-size: 1.2rem; margin: 4px 0 0; }
    .home-dashboard .progress-card > .progress-head .progress-title { font-size: 1.1rem; }
    .home-dashboard .progress-empty {
        text-align: center; color: var(--hd-muted); padding: 32px 16px;
        background: var(--hd-tint); border: 2px dashed #cbd5e1; border-radius: 16px;
    }
    .home-dashboard .progress-empty .progress-link { margin-left: 4px; }
    .home-dashboard .mobility-block { margin-top: 6px; padding-top: 16px; border-top: 1px dashed var(--hd-line); }
    .home-dashboard .mobility-block .progress-head { margin-bottom: 10px; align-items: center; }
    .home-dashboard .mobility-block .progress-title { font-size: .95rem; }

    /* Journey tracker (markup from config/journey.php) */
    .home-dashboard .journey { list-style: none; margin: 0 0 20px; padding: 0; display: grid; grid-template-columns: repeat(6, 1fr); gap: 6px; }
    .home-dashboard .journey-step { position: relative; text-align: center; font-size: .76rem; color: #64748b; }
    .home-dashboard .journey-step::before { content: ''; position: absolute; top: 17px; left: -50%; width: 100%; height: 3px; background: var(--hd-line); z-index: 0; }
    .home-dashboard .journey-step:first-child::before { display: none; }
    .home-dashboard .journey-dot {
        position: relative; z-index: 1; width: 36px; height: 36px; margin: 0 auto 8px; border-radius: 50%;
        display: flex; align-items: center; justify-content: center;
        background: var(--white, #fff); border: 3px solid var(--hd-line); font-size: .85rem;
    }
    .home-dashboard .journey-text strong { display: block; color: inherit; font-size: .8rem; }
    .home-dashboard .journey-text small { display: block; font-size: .7rem; color: var(--hd-muted); margin-top: 2px; }
    .home-dashboard .journey-step.j-done { color: var(--hd-navy); }
    .home-dashboard .journey-step.j-done::before,
    .home-dashboard .journey-step.j-current::before { background: linear-gradient(90deg, var(--hd-blue), var(--hd-gold)); }
    .home-dashboard .journey-step.j-done .journey-dot { background: linear-gradient(135deg, var(--hd-navy), var(--hd-blue)); border-color: var(--hd-blue); color: var(--hd-gold); }
    .home-dashboard .journey-step.j-current { color: var(--hd-navy); font-weight: 700; }
    .home-dashboard .journey-step.j-current .journey-dot { border-color: var(--hd-gold); background: #fffbeb; color: #92400e; box-shadow: 0 0 0 5px rgba(240, 180, 41, .22); }
    .home-dashboard .journey-step.j-error { color: #b91c1c; }
    .home-dashboard .journey-step.j-error .journey-dot { background: #dc2626; border-color: #dc2626; color: #fff; }

    /* Progress bars */
    .home-dashboard .bar { height: 10px; background: #e8edf6; border-radius: 999px; overflow: hidden; }
    .home-dashboard .bar > span { display: block; height: 100%; border-radius: 999px; background: linear-gradient(90deg, var(--hd-navy), var(--hd-blue)); }
    .home-dashboard .bar.green > span { background: linear-gradient(90deg, #15803d, #22c55e); }
    .home-dashboard .bar.gold  > span { background: linear-gradient(90deg, var(--hd-gold-deep), var(--hd-gold)); }
    .home-dashboard .bar-label { display: flex; justify-content: space-between; gap: 12px; font-size: .8rem; color: var(--hd-muted); margin: 6px 0 14px; }
    .home-dashboard .bar-label span:last-child { font-weight: 700; color: var(--hd-navy); }
    .home-dashboard .progress-meta { display: flex; flex-wrap: wrap; gap: 10px 24px; font-size: .85rem; color: var(--hd-muted); }
    .home-dashboard .progress-meta strong { color: var(--hd-navy); }
    .home-dashboard .progress-meta i { color: var(--hd-gold-deep); margin-right: 4px; }

    /* ---------- Keyboard focus ---------- */
    .home-dashboard a:focus-visible { outline: 3px solid var(--hd-blue); outline-offset: 3px; border-radius: 8px; }

    /* ---------- Responsive ---------- */
    @media (max-width: 900px) { .home-dashboard .action-grid { grid-template-columns: 1fr; } }
    @media (max-width: 760px) {
        .home-dashboard .journey { grid-template-columns: 1fr; gap: 10px; }
        .home-dashboard .journey-step { display: flex; align-items: center; gap: 12px; text-align: left; }
        .home-dashboard .journey-step::before { display: none; }
        .home-dashboard .journey-dot { margin: 0; flex: 0 0 36px; }
    }
    @media (max-width: 600px) {
        .home-dashboard .tp-route { grid-template-columns: 1fr; text-align: left; }
        .home-dashboard .tp-route .to { text-align: left; }
        .home-dashboard .tp-plane { transform: rotate(90deg); justify-self: start; }
        .home-dashboard .approval-banner { flex-direction: column; gap: 16px; padding: 24px; }
        .home-dashboard .progress-card { padding: 18px; }
        .home-dashboard .stat-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
        .home-dashboard .stat-card { flex-direction: column; align-items: flex-start; gap: 10px; padding: 16px; }
        .home-dashboard .stat-go { display: none; }
    }
    @media (prefers-reduced-motion: reduce) {
        .home-dashboard .stat-card, .home-dashboard .stat-go, .home-dashboard .btn-gold { transition: none; }
        .home-dashboard .stat-card:hover, .home-dashboard .btn-gold:hover { transform: none; }
    }

    /* =====================================================================
       Same blue as the public website and sign-in pages (#2f62c9 → #1d3f93),
       with gold accents and gentle motion. Scoped under .home-dashboard.
       ===================================================================== */
    .home-dashboard { --hd-blue2: #2f62c9; --hd-line: #d3ddef; --hd-tint: #eef3fb; }

    /* Approval banner + flight route: login-page gradient, soft ring, gold edge */
    .home-dashboard .approval-banner {
        background:
            radial-gradient(520px 300px at 100% 0%, rgba(240, 180, 41, .26), transparent 60%),
            radial-gradient(480px 380px at 0% 100%, rgba(90, 140, 230, .38), transparent 70%),
            linear-gradient(160deg, #2f62c9 0%, #1d3f93 100%) !important;
    }
    .home-dashboard .approval-banner::before {
        content: "" !important; display: block !important; position: absolute; right: -60px; top: -90px;
        width: 260px; height: 260px; border-radius: 50%; border: 36px solid rgba(255, 255, 255, .07); pointer-events: none;
    }
    .home-dashboard .approval-banner::after { background: linear-gradient(90deg, #f0b429, #f6cf6b) !important; }
    .home-dashboard .approval-banner > * { position: relative; z-index: 1; }
    .home-dashboard .approval-banner .banner-icon { animation: hdFloat 4.5s ease-in-out infinite; }
    .home-dashboard .approval-banner .banner-dates { background: rgba(255, 255, 255, .14) !important; border-color: rgba(255, 255, 255, .26); }
    .home-dashboard .tp-route {
        background:
            radial-gradient(420px 200px at 100% 0%, rgba(240, 180, 41, .22), transparent 60%),
            linear-gradient(160deg, #2f62c9 0%, #1d3f93 100%);
    }
    .home-dashboard .tp-plane i { animation: hdFly 3s ease-in-out infinite; }

    /* Buttons: gold pill with a shine */
    .home-dashboard .btn-gold { position: relative; overflow: hidden; border-radius: 999px; }
    .home-dashboard .btn-gold::after {
        content: ""; position: absolute; top: 0; bottom: 0; left: -60%; width: 40%; transform: skewX(-20deg);
        background: linear-gradient(90deg, transparent, rgba(255, 255, 255, .55), transparent); transition: left .6s ease; pointer-events: none;
    }
    .home-dashboard .btn-gold:hover::after { left: 120%; }
    .home-dashboard .btn-gold i { transition: transform .25s; }
    .home-dashboard .btn-gold:hover i { transform: translateX(4px); }

    /* Cards: blue-to-gold top bar instead of plain gold */
    .home-dashboard .progress-card, .home-dashboard .travel-pass { position: relative; border-top: 0; border-radius: 18px; overflow: hidden; }
    .home-dashboard .progress-card::before, .home-dashboard .travel-pass::before {
        content: ""; position: absolute; left: 0; right: 0; top: 0; height: 4px; z-index: 2;
        background: linear-gradient(90deg, #1d3f93, #2f62c9 55%, #f0b429);
    }
    .home-dashboard .progress-card { padding-top: 24px; }

    /* Icon circles, stat icons, journey dots and bars */
    .home-dashboard .progress-title > i,
    .home-dashboard .tp-head h3 > i,
    .home-dashboard .progress-section > h3 > i,
    .home-dashboard .stat-icon.blue,
    .home-dashboard .journey-step.j-done .journey-dot { background: linear-gradient(160deg, #2f62c9, #1d3f93); }
    .home-dashboard .stat-card { border-radius: 18px; }
    .home-dashboard .stat-card .stat-icon { transition: transform .25s; }
    .home-dashboard .stat-card:hover .stat-icon { transform: translateY(-3px) rotate(-4deg); }
    .home-dashboard .stat-card.blue { --stat-accent: #2f62c9; }
    .home-dashboard .bar > span { background: linear-gradient(90deg, #1d3f93, #2f62c9); }
    .home-dashboard .bar.gold > span { background: linear-gradient(90deg, #f0b429, #f6cf6b); }
    .home-dashboard .bar > span { position: relative; overflow: hidden; }
    .home-dashboard .bar > span::after {
        content: ""; position: absolute; inset: 0; transform: translateX(-100%);
        background: linear-gradient(90deg, transparent, rgba(255, 255, 255, .45), transparent); animation: hdShine 2.8s ease-in-out infinite;
    }
    .home-dashboard .journey-step.j-current .journey-dot { animation: hdPulse 2.2s ease-out infinite; }
    .home-dashboard .pill.blue { background: #eef3fb; color: #1d3f93; border-color: #c3d0ec; }
    .home-dashboard .progress-link:hover { background: #eef3fb; color: #1d3f93; }
    .home-dashboard .req-item:hover, .home-dashboard .action-list.alerts li:hover { background: #eef3fb; }
    .home-dashboard .progress-empty { border-color: #c3d0ec; background: #f7f9fc; }

    @keyframes hdFloat { 0%, 100% { translate: 0 0; } 50% { translate: 0 -6px; } }
    @keyframes hdFly   { 0%, 100% { transform: translateX(-4px); } 50% { transform: translateX(6px); } }
    @keyframes hdShine { 0% { transform: translateX(-100%); } 60%, 100% { transform: translateX(100%); } }
    @keyframes hdPulse { 0% { box-shadow: 0 0 0 0 rgba(240, 180, 41, .45); } 80%, 100% { box-shadow: 0 0 0 9px rgba(240, 180, 41, 0); } }
    @media (prefers-reduced-motion: reduce) {
        .home-dashboard .approval-banner .banner-icon, .home-dashboard .tp-plane i,
        .home-dashboard .bar > span::after, .home-dashboard .journey-step.j-current .journey-dot { animation: none; }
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
        <a class="stat-card blue" href="?page=my_applications">
            <div class="stat-icon blue" aria-hidden="true"><i class="fa-regular fa-file-lines"></i></div>
            <div class="stat-content">
                <span class="stat-value"><?= array_sum($statusCounts) ?></span>
                <span class="stat-label">Total Applications</span>
            </div>
            <i class="fa-solid fa-chevron-right stat-go" aria-hidden="true"></i>
        </a>
        <a class="stat-card gold" href="?page=my_applications">
            <div class="stat-icon gold" aria-hidden="true"><i class="fa-solid fa-hourglass-half"></i></div>
            <div class="stat-content">
                <span class="stat-value"><?= $pendingCount + $underReviewCount ?></span>
                <span class="stat-label">Pending / In Review</span>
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
                <span class="stat-label">Unread Alerts</span>
            </div>
            <i class="fa-solid fa-chevron-right stat-go" aria-hidden="true"></i>
        </a>
    </div>

    <!-- Action needed: pending requirements + important notifications (own data only) -->
    <div class="action-grid" id="action-needed">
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
            <div class="progress-head">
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
            <div class="mobility-block">
                <div class="progress-head">
                    <div class="progress-title">Mobility</div>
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