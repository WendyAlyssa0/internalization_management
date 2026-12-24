<?php
/**
 * user/post_program.php: Post-program submissions (?page=post_program)
 *
 * Loaded by user/dashboard.php, which supplies $pdo, $userId, $user, h() and checkCsrf().
 *
 * For one application, after the program has started:
 *   - narrative report, program evaluation, certificate of participation/completion (PDF, one each)
 *   - photos and documentation (JPG / PNG / PDF, several files, optional caption)
 *   - download the template from the Forms library where one is provided,
 *     complete/sign it and upload the completed copy
 *   - every file shows its review status; approved files are locked
 */
if (!isset($pdo, $userId) || !($pdo instanceof PDO)) {
    header('Location: dashboard.php?page=post_program');
    exit;
}
require_once __DIR__ . '/../config/post_program.php';
require_once __DIR__ . '/../config/inbound.php';
require_once __DIR__ . '/../config/activity_reports.php';

/* Inbound participants submit against their inbound record (added by the admin), not an application */
$isInbound = isInboundUser($user ?? []);
$items     = ppItems($isInbound);
$ready     = ppReady($pdo) && (!$isInbound || inboundPortalReady($pdo));
$csrfToken = $_SESSION['csrf_token'] ?? '';
$message   = '';
$msgType   = '';
$ownerCol  = $isInbound ? 'inbound_id' : 'application_id';
$ppHasRemark = false;
try { $ppHasRemark = $ready && (bool)$pdo->query("SHOW COLUMNS FROM post_program_submissions LIKE 'remark'")->fetchColumn(); } catch (Throwable $e) {}

if ($isInbound) {
    $rec  = inboundRecordForUser($pdo, (int)$userId);
    $apps = $rec ? [[
        'id'           => (int)$rec['id'],
        'status'       => $rec['portal_status'],
        'program_name' => $rec['program_name'] ?: 'Your PSU program',
        'start_date'   => $rec['arrival_date'],
        'end_date'     => $rec['departure_date'],
    ]] : [];
} else {
    /* Applications: approved / traveling / completed first */
    $st = $pdo->prepare("
        SELECT a.id, a.status, p.program_name, p.start_date, p.end_date
        FROM applications a
        LEFT JOIN programs p ON p.id = a.program_id
        WHERE a.applicant_id = ? AND a.program_id IS NOT NULL
        ORDER BY (LOWER(TRIM(a.status)) IN ('traveling','completed','approved')) DESC, p.start_date ASC, a.created_at DESC
    ");
    $st->execute([$userId]);
    $apps = $st->fetchAll(PDO::FETCH_ASSOC);
}

$wantId = (int)($_POST['application_id'] ?? $_GET['application'] ?? 0);
$app = null;
foreach ($apps as $a) {
    if ((int)$a['id'] === $wantId) { $app = $a; break; }
}
$app ??= $apps[0] ?? null;
$appId = (int)($app['id'] ?? 0);
if ($isInbound) {
    $wantId = $appId; // one inbound record per participant
    [$isOpen, $closedReason] = $rec ? inboundOpenState($rec) : [false, ''];
} else {
    [$isOpen, $closedReason] = $app ? ppOpenState((string)$app['status'], $app['start_date'] ?? null) : [false, ''];
}

/* The narrative report is posted once, at the end of the program (not daily). */
$travelDone = false;
if ($app && !$isInbound) {
    try {
        $st = $pdo->prepare("SELECT 1 FROM travel_information WHERE user_id = ? AND application_id = ? AND travel_status = 'completed' LIMIT 1");
        $st->execute([$userId, $appId]);
        $travelDone = (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        $travelDone = false;
    }
}
[$narrOpen, $narrReason] = $isInbound ? [$isOpen, $closedReason]
    : ($app ? ppNarrativeOpenState((string)$app['status'], $app['end_date'] ?? null, $travelDone) : [false, '']);
$narrOpen = $narrOpen && $isOpen;
if ($isOpen && !$narrOpen && $narrReason === '') $narrReason = $closedReason;

/* ---------- Weekly activity reports (during the program) ----------
   One short report per week while the program runs; the office reads them on admin Post-program
   and replies. They close when the program is completed; the final reports below take over. */
$arOn       = $app && arReady($pdo);
$appDone    = $app && ($isInbound ? strtolower((string)$app['status']) === 'completed' : wfNormalize((string)$app['status']) === 'completed');
$weeklyOpen = $arOn && $isOpen && !$appDone;
$curWeek    = $app ? arWeekOf($app['start_date'] ?? null) : 1;
$weekly     = $arOn ? arReports($pdo, (int)$userId, $appId, $isInbound) : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ar_submit'])) {
    $week = (int)($_POST['week_number'] ?? 0);
    $text = trim((string)($_POST['ar_report'] ?? ''));
    $len  = mb_strlen($text);
    $done = array_map('intval', array_column($weekly, 'week_number'));
    if (!checkCsrf()) {
        $message = 'Your session expired. Please refresh and try again.'; $msgType = 'error';
    } elseif (!$app || $wantId !== $appId) {
        $message = 'Please choose which program this report belongs to.'; $msgType = 'error';
    } elseif (!$weeklyOpen) {
        $message = $appDone ? 'Your program is completed. Submit your final reports below.' : ($closedReason ?: 'Weekly reports open when your program starts.');
        $msgType = 'error';
    } elseif ($week < 1 || $week > $curWeek) {
        $message = 'Choose a week from 1 to ' . $curWeek . '.'; $msgType = 'error';
    } elseif (in_array($week, $done, true)) {
        $message = 'You already sent your report for week ' . $week . '.'; $msgType = 'error';
    } elseif ($len < AR_MIN_CHARS || $len > AR_MAX_CHARS) {
        $message = 'Your weekly report must be ' . AR_MIN_CHARS . ' to ' . number_format(AR_MAX_CHARS) . ' characters (currently ' . number_format($len) . ').';
        $msgType = 'error';
    } else {
        try {
            $pdo->prepare("INSERT INTO activity_monitoring (student_id, " . ($isInbound ? 'inbound_id' : 'application_id') . ", week_number, report, progress, status, created_at)
                           VALUES (?, ?, ?, ?, ?, 'ongoing', NOW())")
                ->execute([(int)$userId, $appId, $week, $text, arProgressOf($app['start_date'] ?? null, $app['end_date'] ?? null) ?? 0]);
            $who = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
            $staff = $pdo->query("SELECT id FROM users WHERE user_role IN ('admin','super admin') AND status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
            $hasLink = (bool)$pdo->query("SHOW COLUMNS FROM notifications LIKE 'link'")->fetchColumn();
            $ins = $pdo->prepare($hasLink
                ? "INSERT INTO notifications (user_id, type, title, message, link) VALUES (?, 'system', 'Weekly activity report', ?, '?page=activity_reports&show=reply')"
                : "INSERT INTO notifications (user_id, type, title, message) VALUES (?, 'system', 'Weekly activity report', ?)");
            foreach ($staff as $sid) $ins->execute([(int)$sid, $who . ' sent the week ' . $week . ' report for ' . ($app['program_name'] ?? 'a program') . '. Read it on Post-program.']);
            $message = 'Week ' . $week . ' report sent. The Internationalization Office will read it and reply here.';
            $msgType = 'success';
            $weekly = arReports($pdo, (int)$userId, $appId, $isInbound);
        } catch (Throwable $e) {
            error_log('activity report: ' . $e->getMessage());
            $message = 'Your weekly report could not be saved. Please try again.'; $msgType = 'error';
        }
    }
}
$doneWeeks = array_map('intval', array_column($weekly, 'week_number'));
$openWeeks = array_values(array_diff(range(1, max(1, $curWeek)), $doneWeeks));

/* ---------- Upload / remove ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    // Larger than post_max_size: PHP drops the whole request
    $message = 'The upload is larger than the server limit. Please send fewer or smaller files.';
    $msgType = 'error';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready && (isset($_POST['pp_upload']) || isset($_POST['pp_remove']))) {
    $item = (string)($_POST['item'] ?? '');
    $submissions = $app ? ppSubmissions($pdo, $appId, $userId, $isInbound) : [];

    if (!checkCsrf()) {
        $message = 'Your session expired. Please refresh and try again.';
        $msgType = 'error';
    } elseif (!$app || $wantId !== $appId) {
        $message = 'Please choose which application this submission belongs to.';
        $msgType = 'error';
    } elseif (!$isOpen) {
        $message = $closedReason;
        $msgType = 'error';
    } elseif (!isset($items[$item])) {
        $message = 'Unknown submission type.';
        $msgType = 'error';

    } elseif ($item === 'narrative_report' && isset($_POST['pp_upload']) && !$narrOpen) {
        $message = $narrReason;
        $msgType = 'error';

    } elseif ($item === 'narrative_report' && isset($_POST['pp_upload']) && $submissions[$item]
              && strtolower((string)$submissions[$item][0]['status']) !== 'rejected') {
        $message = 'Your narrative report was already submitted. It is posted once; you can submit it again only if the office marks it incomplete.';
        $msgType = 'error';

    } elseif ($item === 'narrative_report' && isset($_POST['pp_upload']) && trim((string)($_POST['report_text'] ?? '')) !== '') {
        /* Narrative report written in the portal */
        $text = trim((string)$_POST['report_text']);
        $len  = mb_strlen($text);
        $existing = $submissions[$item];
        if ($len < 300 || $len > 20000) {
            $message = 'Your narrative report must be 300 to 20,000 characters (currently ' . number_format($len) . ').';
            $msgType = 'error';
        } else {
            try {
                $rel  = ppStoreText($text);
                $name = 'Narrative report (written in portal).txt';
                if ($existing) {
                    $pdo->prepare("UPDATE post_program_submissions SET file_path = ?, original_name = ?, status = 'pending', uploaded_at = NOW()" . ($ppHasRemark ? ', remark = NULL' : '') . "
                                   WHERE id = ? AND user_id = ?")->execute([$rel, $name, (int)$existing[0]['id'], $userId]);
                    ppDeleteFile($existing[0]['file_path']);
                } else {
                    $pdo->prepare("INSERT INTO post_program_submissions ($ownerCol, user_id, item, file_path, original_name, status)
                                   VALUES (?, ?, 'narrative_report', ?, ?, 'pending')")->execute([$appId, $userId, $rel, $name]);
                }
                $who = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
                $staff = $pdo->query("SELECT id FROM users WHERE user_role IN ('admin','super admin') AND status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
                $ins = $pdo->prepare("INSERT INTO notifications (user_id, type, title, message) VALUES (?, 'system', 'Post-program submission', ?)");
                foreach ($staff as $sid) $ins->execute([(int)$sid, $who . ' posted a narrative report for ' . ($app['program_name'] ?? 'a program') . '. Review it on the Documents page.']);
                $message = 'Narrative report submitted. It is now pending review.';
                $msgType = 'success';
            } catch (Throwable $e) {
                error_log('post_program narrative: ' . $e->getMessage());
                $message = 'Your narrative report could not be saved. Please try again.';
                $msgType = 'error';
            }
        }

    } elseif (isset($_POST['pp_remove'])) {
        /* Remove one of your own files that is not approved yet */
        $fileId = (int)($_POST['file_id'] ?? 0);
        $target = null;
        foreach ($submissions[$item] as $f) {
            if ((int)$f['id'] === $fileId) { $target = $f; break; }
        }
        if (!$target) {
            $message = 'That file was not found.';
            $msgType = 'error';
        } elseif ($target['status'] === 'approved') {
            $message = 'Approved files can no longer be removed.';
            $msgType = 'error';
        } else {
            $pdo->prepare("DELETE FROM post_program_submissions WHERE id = ? AND user_id = ? AND status <> 'approved'")
                ->execute([$fileId, $userId]);
            ppDeleteFile($target['file_path']);
            $message = 'File removed.';
            $msgType = 'success';
        }

    } else {
        /* Upload: one file for reports, several for photos and documentation */
        $def      = $items[$item];
        $existing = $submissions[$item];
        $caption  = mb_substr(trim((string)($_POST['caption'] ?? '')), 0, 255);
        $raw      = $_FILES['files'] ?? null;
        $files    = [];
        if ($raw && is_array($raw['name'])) {
            foreach ($raw['name'] as $i => $n) {
                if ((int)$raw['error'][$i] === UPLOAD_ERR_NO_FILE) continue;
                $files[] = ['name' => (string)$n, 'error' => (int)$raw['error'][$i], 'tmp' => (string)$raw['tmp_name'][$i], 'size' => (int)$raw['size'][$i]];
            }
        }

        $errors = [];
        if (!$files) $errors[] = 'Please choose a file to upload.';
        if (!$def['multiple'] && count($files) > 1) $errors[] = 'Upload one file for the ' . strtolower($def['label']) . '.';
        if (!$def['multiple'] && $existing && $existing[0]['status'] === 'approved') $errors[] = 'Your ' . strtolower($def['label']) . ' is already approved.';
        if ($def['multiple'] && count($existing) + count($files) > PP_MAX_DOCUMENTATION_FILES) {
            $errors[] = 'You can keep up to ' . PP_MAX_DOCUMENTATION_FILES . ' photos and documents. Remove some before adding more.';
        }
        $valid = [];
        foreach ($files as $f) {
            [$err, $ext] = ppValidateUpload($item, $f['error'], $f['tmp'], $f['size']);
            if ($err) $errors[] = $f['name'] . ': ' . $err;
            else $valid[] = $f + ['ext' => $ext];
        }

        if ($errors) {
            $message = implode(' ', $errors);
            $msgType = 'error';
        } else {
            $saved = [];
            try {
                $pdo->beginTransaction();
                foreach ($valid as $f) {
                    $rel = ppStoreUpload($f['tmp'], $f['ext']);
                    $saved[] = $rel;
                    $name = mb_substr(basename($f['name']), 0, 255);
                    if (!$def['multiple'] && $existing) {
                        // Replace the earlier copy; it goes back to review
                        $pdo->prepare("UPDATE post_program_submissions
                                       SET file_path = ?, original_name = ?, status = 'pending', uploaded_at = NOW()" . ($ppHasRemark ? ', remark = NULL' : '') . "
                                       WHERE id = ? AND user_id = ?")
                            ->execute([$rel, $name, (int)$existing[0]['id'], $userId]);
                    } else {
                        $pdo->prepare("INSERT INTO post_program_submissions
                                       ($ownerCol, user_id, item, file_path, original_name, caption, status)
                                       VALUES (?, ?, ?, ?, ?, ?, 'pending')")
                            ->execute([$appId, $userId, $item, $rel, $name, $caption !== '' ? $caption : null]);
                    }
                }
                $pdo->commit();
                if (!$def['multiple'] && $existing) ppDeleteFile($existing[0]['file_path']);

                /* Let the office know there is something to review */
                try {
                    $who = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
                    $msg = $who . ($isInbound ? ' (inbound participant)' : '') . ' submitted: ' . $def['label'] . (count($valid) > 1 ? ' (' . count($valid) . ' files)' : '')
                         . ' for ' . ($app['program_name'] ?? 'a program') . '. Review it on the Documents page.';
                    $staff = $pdo->query("SELECT id FROM users WHERE user_role IN ('admin','super admin') AND status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
                    $ins = $pdo->prepare("INSERT INTO notifications (user_id, type, title, message) VALUES (?, 'system', 'Post-program submission', ?)");
                    foreach ($staff as $sid) $ins->execute([(int)$sid, $msg]);
                } catch (Throwable $e) {
                    error_log('post_program notify: ' . $e->getMessage());
                }

                $message = $def['label'] . (count($valid) > 1 ? ': ' . count($valid) . ' files' : '') . ' submitted. It is now pending review.';
                $msgType = 'success';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                foreach ($saved as $rel) ppDeleteFile($rel);
                error_log('post_program upload: ' . $e->getMessage());
                $message = 'Your submission could not be saved. Please try again.';
                $msgType = 'error';
            }
        }
    }
}

$submissions = ($app && $ready) ? ppSubmissions($pdo, $appId, $userId, $isInbound) : array_fill_keys(array_keys($items), []);
$templates   = ppTemplates($pdo);
$doneCount   = 0;
foreach ($items as $key => $def) {
    if (ppItemStatus($submissions[$key], $isOpen)[0] === 'approved') $doneCount++;
}

/* ---------- what the page says ---------- */
require_once __DIR__ . '/../config/trip_ui.php';
$program = (string)($app['program_name'] ?? 'your program');
$total   = count($items);
$toSend  = [];                                   // items with nothing sent, or returned by the office
foreach ($items as $key => $def) {
    if (in_array(ppItemStatus($submissions[$key], $isOpen)[0], ['missing', 'attention'], true)) $toSend[] = $key;
}
$daysLeft = !empty($app['end_date']) ? (int)floor((strtotime((string)$app['end_date']) - strtotime('today')) / 86400) : 0;
$refused = $app && !$isInbound && wfNormalize((string)$app['status']) === 'rejected';
if ($refused && $ready) {
    $banner = ['tag' => 'Not approved', 'title' => ['Nothing to send for', $program, ''], 'text' => $closedReason];
} elseif ($app && $ready) {
    $banner = [
        'tag'   => $isOpen && !$appDone && $daysLeft > 0 ? $daysLeft . ' day' . ($daysLeft === 1 ? '' : 's') . ' left' : ($isOpen ? 'Program ended' : 'Not open yet'),
        'title' => $toSend ? [count($toSend) . (count($toSend) === 1 ? ' thing' : ' things') . ' to send for', $program, '']
                           : ($doneCount === $total ? ['All done for', $program, '!'] : ['Everything is sent for', $program, '']),
        'text'  => !$isOpen ? $closedReason
                 : (!$toSend ? ($doneCount === $total ? 'The office approved everything. Thank you!' : 'The office is checking your files.')
                 : (!$narrOpen && !$submissions['narrative_report'] ? 'You can send these early. The narrative report opens at the end.' : 'Choose a card, then send your file.')),
        'ring'  => [$doneCount, $total],
    ];
} else {
    $banner = ['title' => ['Your', 'reports', ''], 'text' => $isInbound
        ? 'Send your reports, evaluation and photos here at the end of your stay.'
        : 'Send your report, evaluation, certificate and photos here after your program.'];
}
/* The narrative report comes last while it is still closed */
$cards = $items;
if (!$narrOpen && isset($cards['narrative_report']) && !$submissions['narrative_report']) {
    $narr = $cards['narrative_report'];
    unset($cards['narrative_report']);
    $cards['narrative_report'] = $narr;
}
$chosen = is_string($_POST['item'] ?? null) && isset($items[$_POST['item']]) ? $_POST['item'] : '';
$canSend = [];
foreach ($cards as $key => $def) {
    $files  = $submissions[$key];
    $locked = !$def['multiple'] && $files && $files[0]['status'] === 'approved';
    // The narrative report is posted once: after submitting, only an "incomplete" decision reopens it.
    $canSend[$key] = $key === 'narrative_report'
        ? ($narrOpen && (!$files || strtolower((string)$files[0]['status']) === 'rejected'))
        : ($isOpen && !$locked && (!$def['multiple'] || count($files) < PP_MAX_DOCUMENTATION_FILES));
    if ($chosen === '' && $canSend[$key] && in_array($key, $toSend, true)) $chosen = $key;
}
if ($chosen === '') $chosen = (string)array_key_first($cards);
?>
<?= tripAssets() ?>

<link rel="stylesheet" href="../asset/css/user/post_program.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/post_program.css') ?>">

<div class="tp pp-page">
    <?php if ($message): ?>
        <div class="u-note <?= $msgType === 'success' ? 'is-ok' : 'is-bad' ?>" role="<?= $msgType === 'success' ? 'status' : 'alert' ?>">
            <i class="fa-solid <?= $msgType === 'success' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>" aria-hidden="true"></i><span><?= h($message) ?></span>
        </div>
    <?php endif; ?>
    <?= tripApps(array_map(static fn($a) => ['?page=post_program&application=' . (int)$a['id'], $a['program_name'] ?? 'Program', wfStatusLabel($a['status']), (int)$a['id'] === $appId], $isInbound ? [] : $apps)) ?>
    <?= tripBanner($banner) ?>

    <?php if (!$ready): ?>
        <div class="u-note is-wait"><i class="fa-solid fa-screwdriver-wrench" aria-hidden="true"></i><span>Post-program submissions are not set up yet. Please ask the administrator to run <code>database/migrations/migration_requirements_catchup.sql</code>.</span></div>
    <?php elseif ($refused): ?>
        <div class="u-note"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><span>You can still apply for another program. <a href="?page=available_programs">Browse programs</a></span></div>
    <?php elseif (!$app): ?>
        <div class="u-note"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><span><?= $isInbound
            ? 'The Internationalization Office has not linked your portal account to your participant record yet. Please contact the office.'
            : 'There is nothing to send yet. After you join a program, its reports show here. <a href="?page=available_programs">Browse programs</a>' ?></span></div>
    <?php else: ?>

        <?php if ($arOn): ?>
        <!-- During the program: weekly activity reports -->
        <section class="u-card pp-item" id="weekly-reports" aria-labelledby="ar-h">
            <div class="u-head">
                <div><h3 id="ar-h">Your <em>weekly report</em></h3>
                    <p class="u-s">What you did, what you learned and any concerns. Send one each week; the office replies here.</p></div>
                <span class="u-tag <?= $weeklyOpen ? 'is-gold' : '' ?>"><?= $weeklyOpen ? 'Week ' . $curWeek : ($appDone ? 'Program completed' : 'Not open yet') ?></span>
            </div>
            <?php if ($weeklyOpen && $openWeeks): ?>
                <form class="pp-weekly u-form" method="POST" action="?page=post_program&application=<?= $appId ?>#weekly-reports"
                      data-confirm="Send this weekly report? It cannot be edited after sending.">
                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="application_id" value="<?= $appId ?>">
                    <label class="u-bx"><span>Week <i class="u-req">*</i></span>
                        <select name="week_number" required>
                            <?php foreach (array_reverse($openWeeks) as $w): ?>
                                <option value="<?= $w ?>">Week <?= $w ?><?= $w === $curWeek ? ' (this week)' : '' ?></option>
                            <?php endforeach; ?>
                        </select></label>
                    <label class="u-bx"><span>Your report <i class="u-req">*</i></span>
                        <textarea name="ar_report" rows="4" maxlength="<?= AR_MAX_CHARS ?>" data-count="ar-cnt" data-min="<?= AR_MIN_CHARS ?>" data-max="<?= AR_MAX_CHARS ?>" required
                                  placeholder="e.g. Attended classes in software engineering, joined the cultural night, started my research with my host adviser."></textarea></label>
                    <div class="pp-narr-foot"><span><?= AR_MIN_CHARS ?> to <?= number_format(AR_MAX_CHARS) ?> characters</span><span class="pp-count" id="ar-cnt" aria-live="polite">0 / <?= number_format(AR_MAX_CHARS) ?></span></div>
                    <div class="u-end"><span class="u-s"><i class="u-req">*</i> Required</span><button type="submit" name="ar_submit" value="1" class="u-btn pp-btn">Send report</button></div>
                </form>
            <?php elseif ($weeklyOpen): ?>
                <p class="u-note is-ok"><i class="fa-solid fa-circle-check" aria-hidden="true"></i><span>Your week <?= $curWeek ?> report is in. The next one opens on <?= h(date('M j, Y', strtotime(($app['start_date'] ?? 'today') . ' +' . ($curWeek * 7) . ' days'))) ?>.</span></p>
            <?php else: ?>
                <p class="u-note"><i class="fa-solid fa-lock" aria-hidden="true"></i><span><?= h($appDone ? 'Your program is completed, so weekly reports are closed. Send your final reports below.' : ($closedReason ?: 'Weekly reports open when your program starts.')) ?></span></p>
            <?php endif; ?>
            <?php if ($weekly): ?>
                <ul class="ar-list">
                    <?php foreach ($weekly as $r): [$rKey, $rLabel] = arStatus($r); ?>
                        <li>
                            <div class="u-end"><div><b>Week <?= (int)$r['week_number'] ?></b> <span class="u-s">Sent <?= h(date('M j, Y', strtotime((string)$r['created_at']))) ?></span></div>
                                <span class="u-tag <?= ['waiting' => 'is-wait', 'ok' => 'is-ok', 'done' => 'is-ok', 'followup' => 'is-bad'][$rKey] ?? '' ?>"><?= h($rLabel) ?></span></div>
                            <p><?= nl2br(h($r['report'])) ?></p>
                            <?php if (trim((string)$r['supervisor_feedback']) !== ''): ?>
                                <div class="ar-reply"><strong>Reply from the office<?= !empty($r['feedback_at']) ? ', ' . h(date('M j, Y', strtotime((string)$r['feedback_at']))) : '' ?></strong><?= nl2br(h($r['supervisor_feedback'])) ?></div>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <!-- The cards: choose one, its part opens below (asset/js/user/post_program.js) -->
        <ol class="pp-path<?= $total === 3 ? ' is-three' : '' ?>" id="pp-items">
            <?php foreach ($cards as $key => $def):
                [$sKey] = ppItemStatus($submissions[$key], $isOpen);
                $files = $submissions[$key];
                $wait  = $key === 'narrative_report' && $isOpen && !$narrOpen && !$files;
                [$tag, $tone] = match (true) {
                    $sKey === 'approved'  => ['Approved', 'is-ok'],
                    $sKey === 'submitted' => ['In review', 'is-wait'],
                    (bool)$files          => ['Please fix', 'is-bad'],
                    $wait                 => [!empty($app['end_date']) ? 'Opens ' . date('M j, Y', strtotime((string)$app['end_date'])) : 'Opens at the end', ''],
                    default               => [($def['required'] ?? true) ? 'Not sent yet' : 'Optional', ''],
                };
            ?>
            <li>
                <div class="u-card u-mini<?= $key === $chosen ? ' is-on' : '' ?>" data-card="pp-<?= h($key) ?>">
                    <span class="u-ico" aria-hidden="true"><i class="fa-solid <?= h($def['icon']) ?>"></i></span>
                    <h3><?= h($def['label']) ?></h3>
                    <p class="u-s"><?= h($def['help']) ?></p>
                    <span class="u-tag <?= $tone ?>"><?= h($tag) ?></span>
                    <a class="u-btn is-line is-full pp-pick" href="#pp-<?= h($key) ?>"><span class="when-off"><?= $canSend[$key] ? ($files && !$def['multiple'] ? 'Send again' : 'Upload') : 'Open' ?></span><span class="when-on">Selected</span><span class="u-sr">: <?= h($def['label']) ?></span></a>
                </div>
            </li>
            <?php endforeach; ?>
        </ol>

        <?php foreach ($cards as $key => $def):
            $files  = $submissions[$key];
            $locked = !$def['multiple'] && $files && $files[0]['status'] === 'approved';
            $isNarr = $key === 'narrative_report';
            $tpl    = $templates[$key] ?? null;
        ?>
        <section class="u-card pp-item" id="pp-<?= h($key) ?>" data-part aria-labelledby="pp-h-<?= h($key) ?>">
            <div class="u-head"><div><h3 id="pp-h-<?= h($key) ?>"><em><?= h($def['label']) ?></em></h3><p class="u-s"><?= h($def['help']) ?></p></div></div>

            <?php if ($tpl): ?>
                <p class="u-note"><i class="fa-solid fa-file-arrow-down" aria-hidden="true"></i><span>Use this form: <a href="dashboard.php?page=post_program&download_type=pp_template&item=<?= h($key) ?>"><?= h($tpl['form_name']) ?></a>. Download it, complete<?= $isNarr ? '' : ' and sign' ?> it, then upload it here.</span></p>
            <?php endif; ?>

            <?php if ($files): ?>
                <ul class="pp-files">
                    <?php foreach ($files as $f):
                        $fs = strtolower((string)$f['status']);
                        $fName = (string)($f['original_name'] ?: basename((string)$f['file_path']));
                        $fExt  = strtolower(pathinfo((string)$f['file_path'], PATHINFO_EXTENSION));
                        $fUrl  = 'dashboard.php?page=post_program&download_type=pp_file&id=' . (int)$f['id'];
                    ?>
                        <li>
                            <span class="pp-thumb" aria-hidden="true"><?php if (in_array($fExt, ['jpg', 'jpeg', 'png'], true)): ?><img src="<?= h($fUrl) ?>" alt="" loading="lazy"><?php else: ?><i class="fa-solid <?= $fExt === 'pdf' ? 'fa-file-pdf' : 'fa-file-lines' ?>"></i><?php endif; ?></span>
                            <div class="pp-about"><b><?= h($fName) ?></b><span class="u-s">Sent <?= h(date('M j, Y, g:i A', strtotime((string)$f['uploaded_at']))) ?><?= !empty($f['caption']) ? '. ' . h($f['caption']) : '' ?></span></div>
                            <div class="f-actions">
                                <span class="u-tag <?= ['approved' => 'is-ok', 'rejected' => 'is-bad'][$fs] ?? 'is-wait' ?>"><?= ['approved' => 'Approved', 'rejected' => 'Please fix'][$fs] ?? 'In review' ?></span>
                                <a class="u-btn is-line is-small" href="<?= h($fUrl) ?>" target="_blank" rel="noopener" aria-label="View <?= h($fName) ?>">View</a>
                                <?php if ($def['multiple'] && $fs !== 'approved' && $isOpen): ?>
                                    <form method="POST" action="?page=post_program&application=<?= $appId ?>#pp-<?= h($key) ?>" data-confirm="Remove this file?">
                                        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                        <input type="hidden" name="application_id" value="<?= $appId ?>">
                                        <input type="hidden" name="item" value="<?= h($key) ?>">
                                        <input type="hidden" name="file_id" value="<?= (int)$f['id'] ?>">
                                        <button class="u-btn is-red is-small" type="submit" name="pp_remove" value="1" aria-label="Remove <?= h($fName) ?>">Remove</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </li>
                        <?php if ($fs === 'rejected'): ?>
                            <li class="u-note is-bad"><i class="fa-solid fa-comment-dots" aria-hidden="true"></i><span><strong>From the office:</strong> <?= h(($f['remark'] ?? '') !== '' ? $f['remark'] : 'Incomplete. Please upload a corrected copy.') ?></span></li>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <?php if ($canSend[$key]): ?>
                <form class="pp-upload" method="POST" enctype="multipart/form-data" action="?page=post_program&application=<?= $appId ?>#pp-<?= h($key) ?>"
                      <?= $isNarr ? 'data-confirm="Submit your narrative report? It is submitted once and cannot be edited unless the office returns it."' : '' ?>>
                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="application_id" value="<?= $appId ?>">
                    <input type="hidden" name="item" value="<?= h($key) ?>">
                    <div class="pp-left">
                        <?php if ($isNarr): ?>
                            <label class="u-bx"><span>Write your report here</span>
                                <textarea name="report_text" rows="8" maxlength="20000" data-count="cnt-<?= h($key) ?>" placeholder="Your activities, what you learned, and how the program helps you and the university."></textarea></label>
                            <div class="pp-narr-foot"><span>300 to 20,000 characters</span><span class="pp-count" id="cnt-<?= h($key) ?>" aria-live="polite">0 / 20,000</span></div>
                            <div class="pp-or">or upload a PDF</div>
                        <?php endif; ?>
                        <div class="u-up <?= $isNarr ? '' : 'is-tall' ?>">
                            <i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i>
                            <span><strong><?= $def['multiple'] ? 'Drop your photos or documents here' : ($files ? 'Drop the new file here' : 'Drop your file here') ?> <?= $isNarr ? '' : '<i class="u-req">*</i>' ?></strong><span data-name>or choose <?= $def['multiple'] ? 'them' : 'it' ?> from your device</span></span>
                            <span class="u-btn is-line" aria-hidden="true">Choose file<?= $def['multiple'] ? 's' : '' ?></span>
                            <input type="file" name="files[]" aria-label="<?= h($def['label']) ?>: <?= $def['images'] ? 'JPG, PNG or PDF' : 'PDF' ?>, up to 5 MB" <?= $isNarr ? '' : 'required' ?>
                                   accept="<?= $def['images'] ? 'application/pdf,.pdf,image/jpeg,.jpg,.jpeg,image/png,.png' : 'application/pdf,.pdf' ?>"
                                   <?= $def['multiple'] ? 'multiple data-max="8"' : '' ?>>
                        </div>
                        <?php if ($def['multiple']): ?>
                            <label class="u-bx"><span>Caption <small>(optional)</small></span><input type="text" name="caption" maxlength="255" placeholder="e.g. Orientation day at the host university"></label>
                        <?php endif; ?>
                    </div>
                    <div class="pp-side">
                        <h3>Before you send</h3>
                        <ul class="u-check">
                            <?php foreach (match ($key) {
                                'narrative_report' => ['Write it or upload a PDF', 'You can send it only once', 'PDF up to 5 MB'],
                                'evaluation'       => ['All parts are filled in', 'You signed it', 'PDF only, up to 5 MB'],
                                'documentation'    => ['JPG, PNG or PDF', 'Up to 5 MB each', 'Up to 8 files at a time'],
                                default            => ['The scan is easy to read', 'PDF only, up to 5 MB'],
                            } as $tip): ?><li class="is-in"><i class="fa-solid fa-check" aria-hidden="true"></i><?= h($tip) ?></li><?php endforeach; ?>
                        </ul>
                        <button type="submit" name="pp_upload" value="1" class="u-btn is-full pp-btn">Submit</button>
                    </div>
                </form>
            <?php elseif ($locked): ?>
                <p class="u-note is-ok" style="margin-bottom:0"><i class="fa-solid fa-lock" aria-hidden="true"></i><span>Approved. Nothing more to do here.</span></p>
            <?php elseif ($isNarr && $files): ?>
                <p class="u-note" style="margin-bottom:0"><i class="fa-solid fa-lock" aria-hidden="true"></i><span>Sent. You can send it again only if the office returns it.</span></p>
            <?php else: ?>
                <p class="u-note" style="margin-bottom:0"><i class="fa-solid fa-lock" aria-hidden="true"></i><span><?= h($isNarr && $isOpen ? $narrReason : ($closedReason ?: 'You already have ' . PP_MAX_DOCUMENTATION_FILES . ' files. Remove one to add another.')) ?></span></p>
            <?php endif; ?>
        </section>
        <?php endforeach; ?>
        <script>/* no jump: show only the chosen part before the page is painted */
        document.querySelectorAll('.pp-page [data-part]').forEach(function (p) { p.hidden = p.id !== 'pp-<?= h($chosen) ?>'; });</script>
    <?php endif; ?>
</div>

<?= tripScripts(true) ?>
<script src="../asset/js/user/post_program.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/user/post_program.js') ?>"></script>
