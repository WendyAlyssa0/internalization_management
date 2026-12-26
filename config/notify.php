<?php
/**
 * Applicant notifications.
 *
 * Event notifications (sent when something happens):
 *   - application under review / approved / rejected / traveling / completed
 *       -> DB trigger notify_user_status_change (database/migrations/migration_add_notification_links.sql)
 *   - document, passport and post-program review results  -> notifyDocumentReview()
 *   - travel status and travel details changes            -> notifyTravelUpdate()
 *
 * Automatic reminders (syncApplicantNotifications(), run when the applicant opens the
 * portal, at most every few minutes; each one is sent once thanks to notifications.dedupe_key):
 *   - missing or rejected requirements (at most once a week per application, and on status changes)
 *   - program starting within 14 days
 *   - application deadline within 7 days for an open program the applicant can join
 *   - new program open to the applicant (invitation)
 *   - published announcements
 *   - post-program submissions due after the program ends
 *   - passport expiring within N months of the program end date (portal_passport_months)
 *
 * Links are relative to user/user_dashboard.php, e.g. "?page=documents&application=10".
 */
require_once __DIR__ . '/application_documents.php';
require_once __DIR__ . '/post_program_rules.php';

if (!function_exists('notifyUser')) {

    /** Which optional notification columns / types this database has. */
    function notifySchema(PDO $pdo): array {
        static $schema = null;
        if ($schema === null) {
            $schema = ['link' => false, 'dedupe' => false, 'types' => []];
            try {
                foreach ($pdo->query("SHOW COLUMNS FROM notifications")->fetchAll(PDO::FETCH_ASSOC) as $c) {
                    $f = strtolower((string)$c['Field']);
                    if ($f === 'link') $schema['link'] = true;
                    if ($f === 'dedupe_key') $schema['dedupe'] = true;
                    if ($f === 'type' && preg_match_all("/'([^']+)'/", (string)$c['Type'], $m)) $schema['types'] = $m[1];
                }
            } catch (Throwable $e) {
                error_log('notifySchema: ' . $e->getMessage());
            }
        }
        return $schema;
    }

    /**
     * Sends one notification. With $dedupeKey it is sent at most once per user and key.
     * Returns true when a new notification was stored.
     */
    function notifyUser(PDO $pdo, int $userId, string $type, string $title, string $message,
                        ?string $link = null, ?string $dedupeKey = null): bool {
        if ($userId <= 0) return false;
        $s = notifySchema($pdo);
        if ($s['types'] && !in_array($type, $s['types'], true)) {
            $type = $type === 'mobility' && in_array('reminder', $s['types'], true) ? 'reminder' : 'system';
        }
        $title   = mb_substr($title, 0, 255);
        $dedupe  = $dedupeKey !== null ? mb_substr($dedupeKey, 0, 120) : null;
        try {
            if ($dedupe !== null && !$s['dedupe']) {
                // No dedupe column yet: fall back to matching the title for this user
                $chk = $pdo->prepare("SELECT 1 FROM notifications WHERE user_id = ? AND title = ? AND message = ? LIMIT 1");
                $chk->execute([$userId, $title, $message]);
                if ($chk->fetchColumn()) return false;
            }
            $cols = ['user_id', 'type', 'title', 'message'];
            $vals = [$userId, $type, $title, $message];
            if ($s['link'])   { $cols[] = 'link';       $vals[] = $link; }
            if ($s['dedupe']) { $cols[] = 'dedupe_key'; $vals[] = $dedupe; }
            $sql = "INSERT IGNORE INTO notifications (" . implode(', ', $cols) . ") VALUES ("
                 . implode(', ', array_fill(0, count($cols), '?')) . ")";
            $st = $pdo->prepare($sql);
            $st->execute($vals);
            return $st->rowCount() > 0;
        } catch (Throwable $e) {
            error_log('notifyUser: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Tells the owner that a document was approved or rejected.
     * $source: applicant (requirement upload) | passport | postprogram | document
     */
    function notifyDocumentReview(PDO $pdo, string $source, int $id, string $status, string $remark = ''): void {
        $status = strtolower($status);
        if (!in_array($status, ['approved', 'rejected'], true)) return;
        $ok = $status === 'approved';
        try {
            switch ($source) {
                case 'applicant':
                    $st = $pdo->prepare("
                        SELECT ud.user_id, ud.application_id, pr.id AS pr_id, r.requirement_name AS name, p.program_name
                        FROM user_documents ud
                        INNER JOIN program_requirements pr ON pr.id = ud.requirement_id
                        INNER JOIN requirements r ON r.id = pr.requirement_id
                        LEFT JOIN programs p ON p.id = pr.program_id
                        WHERE ud.id = ?
                    ");
                    $st->execute([$id]);
                    $row = $st->fetch(PDO::FETCH_ASSOC);
                    if (!$row) return;
                    $link = '?page=documents' . ($row['application_id'] ? '&application=' . (int)$row['application_id'] : '') . '#req-' . (int)$row['pr_id'];
                    $what = $row['name'] . ($row['program_name'] ? ' for ' . $row['program_name'] : '');
                    break;
                case 'passport':
                    $st = $pdo->prepare("SELECT user_id, application_id FROM applicant_passports WHERE id = ?");
                    $st->execute([$id]);
                    $row = $st->fetch(PDO::FETCH_ASSOC);
                    if (!$row) return;
                    $link = '?page=documents' . ($row['application_id'] ? '&application=' . (int)$row['application_id'] : '') . '#passport';
                    $what = 'passport copy';
                    break;
                case 'postprogram':
                    require_once __DIR__ . '/inbound.php';
                    $inboundJoin = inboundPortalReady($pdo)
                        ? "LEFT JOIN inbound_participants ip ON ip.id = pp.inbound_id LEFT JOIN programs ipp ON ipp.id = ip.program_id"
                        : "LEFT JOIN (SELECT NULL AS program_name) ipp ON 1 = 0";
                    $st = $pdo->prepare("
                        SELECT pp.user_id, pp.application_id, pp.item, COALESCE(p.program_name, ipp.program_name) AS program_name
                        FROM post_program_submissions pp
                        LEFT JOIN applications a ON a.id = pp.application_id
                        LEFT JOIN programs p ON p.id = a.program_id
                        $inboundJoin
                        WHERE pp.id = ?
                    ");
                    $st->execute([$id]);
                    $row = $st->fetch(PDO::FETCH_ASSOC);
                    if (!$row) return;
                    $labels = ['narrative_report' => 'narrative report', 'evaluation' => 'program evaluation',
                               'certificate' => 'certificate of participation/completion', 'documentation' => 'photo or documentation file'];
                    $link = '?page=post_program' . (!empty($row['application_id']) ? '&application=' . (int)$row['application_id'] : '') . '#pp-' . $row['item'];
                    $what = ($labels[$row['item']] ?? 'post-program file') . ($row['program_name'] ? ' for ' . $row['program_name'] : '');
                    break;
                case 'document':
                    $st = $pdo->prepare("SELECT user_id, title AS name FROM documents WHERE id = ?");
                    $st->execute([$id]);
                    $row = $st->fetch(PDO::FETCH_ASSOC);
                    if (!$row) return;
                    $link = null;
                    $what = 'document "' . $row['name'] . '"';
                    break;
                default:
                    return;
            }
            notifyUser($pdo, (int)$row['user_id'], 'document',
                $ok ? 'Document Approved' : 'Incomplete – Please Comply',
                $ok ? 'Your ' . $what . ' was approved by the Internationalization Office.'
                    : 'Your ' . $what . ' is incomplete. ' . ($remark !== '' ? 'Feedback: ' . $remark . ' ' : '') . 'Please comply and upload a corrected copy.',
                $link);
        } catch (Throwable $e) {
            error_log('notifyDocumentReview: ' . $e->getMessage());
        }
    }

    /** Tells the traveler that their travel status or travel details changed. */
    function notifyTravelUpdate(PDO $pdo, int $travelId, string $what): void {
        try {
            $st = $pdo->prepare("SELECT user_id, application_id, flight_number, departure_date, departure_airport, travel_status
                                 FROM travel_information WHERE id = ?");
            $st->execute([$travelId]);
            $t = $st->fetch(PDO::FETCH_ASSOC);
            if (!$t || empty($t['user_id'])) return;
            $link = '?page=travel_information' . (!empty($t['application_id']) ? '&id=' . (int)$t['application_id'] : '') . '#travel-info';
            if ($what === 'status') {
                $label = ucfirst(strtolower((string)$t['travel_status']));
                $msg = match (strtolower((string)$t['travel_status'])) {
                    'traveling' => 'Your travel status is now Traveling. Have a safe trip!',
                    'completed' => 'Your travel is marked as completed. Welcome back! Please submit your post-program requirements.',
                    'rejected'  => 'Your travel record was not accepted. Please contact the Internationalization Office.',
                    default     => 'Your travel status is now ' . $label . '.',
                };
                notifyUser($pdo, (int)$t['user_id'], 'mobility', 'Travel Status: ' . $label, $msg, $link);
            } else {
                $when = !empty($t['departure_date']) ? date('M d, Y', strtotime((string)$t['departure_date'])) : 'a date to be confirmed';
                notifyUser($pdo, (int)$t['user_id'], 'mobility', $what === 'created' ? 'Travel Details Added' : 'Travel Details Updated',
                    (!empty($t['flight_number']) ? 'Flight ' . $t['flight_number'] . ' departing ' : 'Departing ') . $when
                    . (!empty($t['departure_airport']) ? ' from ' . $t['departure_airport'] : '') . '. Check your itinerary.',
                    $link);
            }
        } catch (Throwable $e) {
            error_log('notifyTravelUpdate: ' . $e->getMessage());
        }
    }

    /**
     * Automatic reminders for one applicant. Cheap enough to run on page loads;
     * throttled per session. Each reminder is stored once (dedupe key).
     */
    function syncApplicantNotifications(PDO $pdo, array $user, bool $force = false): void {
        $userId = (int)($user['id'] ?? 0);
        if ($userId <= 0) return;
        if (!$force && isset($_SESSION['notif_sync_at']) && time() - (int)$_SESSION['notif_sync_at'] < 300) return;
        $_SESSION['notif_sync_at'] = time();

        $today   = date('Y-m-d');
        $typeKey = applicantTypeKey($user);
        $fmt     = static fn($d) => date('M d, Y', strtotime((string)$d));

        /* Inbound participants: no applications, invitations or deadlines (the office enrolled
           them). They get announcements and a reminder for their post-program items. */
        require_once __DIR__ . '/inbound.php';
        $isInbound = isInboundUser($user);

        try {
            if ($isInbound) {
                $rec = inboundRecordForUser($pdo, $userId);
                if ($rec && ppReady($pdo)) {
                    $ended = !empty($rec['departure_date']) && $rec['departure_date'] <= date('Y-m-d', strtotime('+7 days'));
                    if ($rec['portal_status'] === 'completed' || $ended) {
                        $subs = ppSubmissions($pdo, (int)$rec['id'], $userId, true);
                        $todo = [];
                        foreach (ppItems(true) as $k => $def) {
                            if (ppItemStatus($subs[$k], true)[0] === 'attention') $todo[] = strtolower($def['label']);
                        }
                        if ($todo) {
                            notifyUser($pdo, $userId, 'reminder', 'Post-program Submissions Due',
                                ($rec['portal_status'] === 'completed'
                                    ? 'Your stay at PSU' . ($rec['program_name'] ? ' (' . $rec['program_name'] . ')' : '') . ' has ended.'
                                    : 'Your stay at PSU ends on ' . $fmt($rec['departure_date']) . '.')
                                . ' Please submit: ' . implode(', ', $todo) . '.',
                                '?page=post_program',
                                'inbound_post_program:' . (int)$rec['id'] . ':' . date('o-W'));
                        }
                    }
                }
            }

            /* ---- The applicant's applications ---- */
            $apps = [];
            if (!$isInbound) {
                $st = $pdo->prepare("
                    SELECT a.id, a.status, a.program_id, p.program_name, p.start_date, p.end_date
                    FROM applications a
                    LEFT JOIN programs p ON p.id = a.program_id
                    WHERE a.applicant_id = ? AND a.program_id IS NOT NULL
                ");
                $st->execute([$userId]);
                $apps = $st->fetchAll(PDO::FETCH_ASSOC);
            }
            $appliedPrograms = array_map(static fn($a) => (int)$a['program_id'], $apps);
            $passport = passportLoad($pdo, $userId);

            foreach ($apps as $a) {
                $appId  = (int)$a['id'];
                $status = wfNormalize($a['status']);
                $name   = (string)($a['program_name'] ?? 'your program');
                if ($status === 'rejected') continue;

                /* Missing / incomplete requirements (open uploads only) */
                $needs = [];
                foreach (applicationChecklist($pdo, $userId, $appId, (int)$a['program_id'], $typeKey) as $r) {
                    if (empty($r['is_required']) || !checklistCanUpload($r, $status)) continue;
                    if ($r['state'] === 'missing')  $needs[] = $r['requirement_name'];
                    if ($r['state'] === 'rejected') $needs[] = $r['requirement_name'] . ' (upload a new copy)';
                }
                if ($status === 'approved' && passportTableReady($pdo)) {
                    [$pk] = passportState($passport);
                    if (in_array($pk, ['none', 'no_copy', 'rejected'], true)) $needs[] = 'Passport information';
                }
                if ($needs) {
                    sort($needs);
                    notifyUser($pdo, $userId, 'reminder', 'Incomplete Requirements',
                        $name . ': ' . count($needs) . (count($needs) === 1 ? ' required item is still missing or needs attention: ' : ' required items are still missing or need attention: ')
                        . implode(', ', $needs) . '.',
                        '?page=documents&application=' . $appId,
                        'missing:' . $appId . ':' . $status . ':' . date('o-W'));
                }

                /* Program starting within 14 days */
                if (in_array($status, ['approved', 'traveling'], true) && !empty($a['start_date'])
                    && $a['start_date'] >= $today && $a['start_date'] <= date('Y-m-d', strtotime('+14 days'))) {
                    notifyUser($pdo, $userId, 'reminder', 'Program Starts Soon',
                        $name . ' starts on ' . $fmt($a['start_date']) . '.'
                        . ($needs ? ' Complete your remaining requirements before you leave.' : ' Check your travel details and documents.'),
                        '?page=travel_information&id=' . $appId,
                        'start_soon:' . $appId);
                }

                /* Passport expiring within N months of the program end (Admin > Website & Portal Content) */
                $ppMonths = site_number('portal_passport_months');
                if ($passport && ($passport['availability'] ?? '') === 'available' && !empty($passport['expiry_date'])
                    && in_array($status, ['approved', 'traveling'], true) && !empty($a['end_date'])
                    && strtotime((string)$passport['expiry_date']) < strtotime('+' . $ppMonths . ' months', strtotime((string)$a['end_date']))) {
                    notifyUser($pdo, $userId, 'reminder', 'Passport Expiring',
                        'Your passport expires on ' . $fmt($passport['expiry_date']) . ', within ' . $ppMonths . ' months of the end of ' . $name
                        . '. Many host countries require ' . $ppMonths . ' months of validity. Consider renewing it.',
                        '?page=documents&application=' . $appId . '#passport',
                        'passport_expiry:' . $appId . ':' . $passport['expiry_date']);
                }

                /* Post-program submissions due once the program has ended */
                $ended = !empty($a['end_date']) && $a['end_date'] < $today;
                if (ppReady($pdo) && ($status === 'completed' || (in_array($status, ['approved', 'traveling'], true) && $ended))) {
                    $subs = ppSubmissions($pdo, $appId, $userId);
                    $todo = [];
                    foreach (ppItems() as $k => $def) {
                        if (ppItemStatus($subs[$k], true)[0] === 'attention') $todo[] = strtolower($def['label']);
                    }
                    if ($todo) {
                        notifyUser($pdo, $userId, 'reminder', 'Post-program Submissions Due',
                            'Your participation in ' . $name . ' is complete. Please submit: ' . implode(', ', $todo) . '.',
                            '?page=post_program&application=' . $appId,
                            'post_program:' . $appId . ':' . date('o-W'));
                    }
                }
            }

            /* ---- Programs the applicant can still apply to ---- */
            $st = $pdo->prepare("
                SELECT p.id, p.program_name, p.application_end_date, p.end_date, p.created_at
                FROM programs p
                INNER JOIN users applicant ON applicant.id = ?
                LEFT JOIN degree_programs degree
                    ON degree.campus_id = applicant.campus_id AND degree.program_name = applicant.program
                WHERE p.status IN ('Active', 'Upcoming')
                  AND " . programApplicationWindowSql('p') . "
                  AND " . programEligibilitySql('p', 'applicant', 'degree') . "
            ");
            $st->execute([$userId]);
            foreach ($isInbound ? [] : $st->fetchAll(PDO::FETCH_ASSOC) as $p) {
                if (in_array((int)$p['id'], $appliedPrograms, true)) continue;
                $closes = $p['application_end_date'] ?: $p['end_date'];
                /* Invitation: a program opened in the last 14 days */
                if (!empty($p['created_at']) && strtotime((string)$p['created_at']) >= strtotime('-14 days')) {
                    notifyUser($pdo, $userId, 'announcement', 'Invitation: New Program Open',
                        $p['program_name'] . ' is now open for applications' . ($closes ? ' until ' . $fmt($closes) : '') . '. You are eligible to apply.',
                        '?page=program_detail&id=' . (int)$p['id'],
                        'program_open:' . (int)$p['id']);
                }
                /* Deadline: applications close within 7 days */
                if ($closes && $closes >= $today && $closes <= date('Y-m-d', strtotime('+7 days'))) {
                    notifyUser($pdo, $userId, 'reminder', 'Application Deadline',
                        'Applications for ' . $p['program_name'] . ' close on ' . $fmt($closes) . '.',
                        '?page=program_detail&id=' . (int)$p['id'],
                        'apply_deadline:' . (int)$p['id'] . ':' . $closes);
                }
            }

            /* ---- Announcements published in the last 30 days ---- */
            $st = $pdo->query("
                SELECT id, title, announcement, publish_date, expiry_date
                FROM announcements
                WHERE LOWER(status) IN ('published', 'ongoing')
                  AND publish_date <= CURDATE()
                  AND publish_date >= CURDATE() - INTERVAL 30 DAY
                  AND (expiry_date IS NULL OR expiry_date >= CURDATE())
            ");
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $an) {
                $text = trim(preg_replace('/\s+/', ' ', strip_tags((string)$an['announcement'])));
                if (mb_strlen($text) > 300) $text = mb_substr($text, 0, 297) . '...';
                notifyUser($pdo, $userId, 'announcement', 'Announcement: ' . $an['title'],
                    $text . (!empty($an['expiry_date']) ? ' (Until ' . $fmt($an['expiry_date']) . '.)' : ''),
                    '../public/website.php#announcements',
                    'announcement:' . (int)$an['id']);
            }
        } catch (Throwable $e) {
            error_log('syncApplicantNotifications: ' . $e->getMessage());
        }
    }
}
