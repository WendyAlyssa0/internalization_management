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
$fmtDate = static fn($d) => (!empty($d) && ($t = strtotime((string)$d)) > 0) ? date('M d, Y', $t) : 'TBA';
?>
<link rel="stylesheet" href="../asset/css/workflow_ui.css">
<link rel="stylesheet" href="../asset/css/user/post_program.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/post_program.css') ?>">


<div class="content-card pp-page">
    <div class="pp-header">
        <div class="pp-tile" aria-hidden="true"><i class="fa-solid fa-flag-checkered"></i></div>
        <div>
            <h2>Post-program</h2>
            <p><?= $isInbound
                ? 'During your stay, send a short report each week. At the end, submit your narrative report, evaluation, and photos and documentation for the university.'
                : 'During your program, send a short report each week. After the program, submit your narrative report, evaluation, certificate, and photos and documentation.' ?></p>
        </div>
    </div>

    <div class="pp-body">
    <?php if ($message): ?>
        <div class="program-alert <?= h($msgType) ?>" role="<?= $msgType === 'success' ? 'status' : 'alert' ?>">
            <i class="fa-solid <?= $msgType === 'success' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>" aria-hidden="true"></i>
            <?= h($message) ?>
        </div>
    <?php endif; ?>

    <?php if (!$ready): ?>
        <div class="empty-state">
            <div class="empty-icon"><i class="fa-solid fa-screwdriver-wrench" aria-hidden="true"></i></div>
            <h4>Post-program submissions are not set up yet</h4>
            <p>Please ask the administrator to run <code>database/migrations/migration_requirements_catchup.sql</code>.</p>
        </div>
    <?php elseif (!$app): ?>
        <div class="empty-state">
            <div class="empty-icon"><i class="fa-solid fa-flag-checkered" aria-hidden="true"></i></div>
            <h4><?= $isInbound ? 'Your participant record is not ready yet' : 'No application on file' ?></h4>
            <p><?= $isInbound ? 'The Internationalization Office has not linked your portal account to your participant record yet. Please contact the office.' : 'Once you join a program, its post-program submissions appear here.' ?></p>
            <?php if (!$isInbound): ?><a href="?page=available_programs" class="btn-gold"><i class="fa-solid fa-globe" aria-hidden="true"></i> Browse Programs</a><?php endif; ?>
        </div>
    <?php else: ?>

        <?php if (count($apps) > 1): ?>
            <div class="wf-label">Submissions for</div>
            <nav class="wf-apps" aria-label="Choose application">
                <?php foreach ($apps as $a): ?>
                    <a class="wf-app-tab <?= (int)$a['id'] === $appId ? 'is-active' : '' ?>"
                       href="?page=post_program&application=<?= (int)$a['id'] ?>"
                       <?= (int)$a['id'] === $appId ? 'aria-current="true"' : '' ?>>
                        <strong><?= h($a['program_name'] ?? 'Program') ?></strong>
                        <small><?= h(wfStatusLabel($a['status'])) ?></small>
                    </a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>

        <?php if ($arOn): ?>
        <!-- 1. During the program: weekly activity reports -->
        <h3 class="pp-part"><span>1</span> During the program: weekly activity reports</h3>
        <section class="pp-item ar-box" id="weekly-reports" aria-labelledby="ar-h">
            <div class="pp-item-head">
                <div class="pp-item-title">
                    <div class="pp-item-icon" aria-hidden="true"><i class="fa-solid fa-calendar-week"></i></div>
                    <div>
                        <h4 id="ar-h">Weekly activity report
                            <span class="pp-req is-required">One per week</span>
                        </h4>
                        <p class="help">What you did this week, what you learned and any concerns. The office replies to each report.</p>
                    </div>
                </div>
                <span class="wf-chip <?= $weeklyOpen ? 'submitted' : 'missing' ?>"><i class="fa-solid fa-<?= $weeklyOpen ? 'pen' : 'lock' ?>" aria-hidden="true"></i>
                    <?= $weeklyOpen ? 'Week ' . $curWeek . ' of your program' : ($appDone ? 'Program completed' : 'Not open yet') ?></span>
            </div>

            <?php if ($weeklyOpen && $openWeeks): ?>
                <form class="pp-upload" method="POST" action="?page=post_program&application=<?= $appId ?>#weekly-reports"
                      data-confirm="Send this weekly report? It cannot be edited after sending.">
                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="application_id" value="<?= $appId ?>">
                    <div>
                        <label for="ar-week">Week</label>
                        <select id="ar-week" name="week_number" class="ar-select">
                            <?php foreach (array_reverse($openWeeks) as $w): ?>
                                <option value="<?= $w ?>">Week <?= $w ?><?= $w === $curWeek ? ' (this week)' : '' ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="pp-narr">
                        <label for="ar-text">Your report</label>
                        <textarea id="ar-text" name="ar_report" rows="6" maxlength="<?= AR_MAX_CHARS ?>" data-count="ar-cnt" data-min="<?= AR_MIN_CHARS ?>" data-max="<?= AR_MAX_CHARS ?>" required
                                  placeholder="e.g. Attended classes in software engineering, joined the cultural night, started my research with my host adviser."></textarea>
                        <div class="pp-narr-foot">
                            <small><?= AR_MIN_CHARS ?> to <?= number_format(AR_MAX_CHARS) ?> characters.</small>
                            <small class="pp-count" id="ar-cnt" aria-live="polite">0 / <?= number_format(AR_MAX_CHARS) ?></small>
                        </div>
                    </div>
                    <button type="submit" name="ar_submit" value="1" class="pp-btn"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Send report</button>
                </form>
            <?php elseif ($weeklyOpen): ?>
                <p class="pp-note is-locked"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> <span>Your week <?= $curWeek ?> report is in. Next week's report opens on <?= h(date('M d, Y', strtotime(($app['start_date'] ?? 'today') . ' +' . ($curWeek * 7) . ' days'))) ?>.</span></p>
            <?php elseif ($appDone): ?>
                <p class="pp-note"><i class="fa-solid fa-flag-checkered" aria-hidden="true"></i> <span>Your program is completed, so weekly reports are closed. Submit your final reports in part 2 below.</span></p>
            <?php else: ?>
                <p class="pp-note"><i class="fa-solid fa-lock" aria-hidden="true"></i> <span><?= h($closedReason ?: 'Weekly reports open when your program starts.') ?></span></p>
            <?php endif; ?>

            <?php if ($weekly): ?>
                <ul class="ar-list">
                    <?php foreach ($weekly as $r): [$rKey, $rLabel] = arStatus($r); ?>
                        <li class="ar-entry">
                            <div class="ar-entry-head">
                                <strong>Week <?= (int)$r['week_number'] ?></strong>
                                <small>Sent <?= h(date('M d, Y g:i A', strtotime((string)$r['created_at']))) ?></small>
                                <span class="ar-chip ar-<?= h($rKey) ?>"><?= h($rLabel) ?></span>
                            </div>
                            <p class="ar-text"><?= nl2br(h($r['report'])) ?></p>
                            <?php if (trim((string)$r['supervisor_feedback']) !== ''): ?>
                                <div class="ar-feedback"><i class="fa-solid fa-comment-dots" aria-hidden="true"></i>
                                    <div><strong>Reply from the office<?= !empty($r['feedback_at']) ? ' · ' . h(date('M d, Y', strtotime((string)$r['feedback_at']))) : '' ?></strong>
                                    <?= nl2br(h($r['supervisor_feedback'])) ?></div>
                                </div>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <!-- 2. After the program: final submissions -->
        <h3 class="pp-part"><span>2</span> After the program: final reports</h3>
        <?php endif; ?>

        <?php $pct = (int)round($doneCount / max(1, count($items)) * 100); ?>
        <div class="pp-intro" id="pp-summary">
            <div>
                <h3><i class="fa-solid fa-earth-asia" aria-hidden="true"></i> <?= h($app['program_name'] ?? 'Your program') ?></h3>
                <div class="pp-meta">
                    <span><i class="fa-regular fa-calendar" aria-hidden="true"></i> <?= $isInbound ? 'Your stay: ' : '' ?><?= h($fmtDate($app['start_date'] ?? null)) ?> – <?= h($fmtDate($app['end_date'] ?? null)) ?></span>
                    <?php if (!$isInbound): ?><span><i class="fa-solid fa-hashtag" aria-hidden="true"></i> Application <?= $appId ?></span><?php endif; ?>
                    <span><i class="fa-solid fa-circle-info" aria-hidden="true"></i> <?= h($isInbound ? ucfirst((string)$app['status']) : wfStatusLabel($app['status'])) ?></span>
                </div>
            </div>
            <div class="pp-progress">
                <strong><span><?= $doneCount ?> of <?= count($items) ?> approved</span><b><?= $pct ?>%</b></strong>
                <div class="pp-bar" role="progressbar" aria-label="Approved submissions" aria-valuemin="0" aria-valuemax="<?= count($items) ?>" aria-valuenow="<?= $doneCount ?>">
                    <span style="width: <?= $pct ?>%;"></span>
                </div>
            </div>
        </div>

        <?php if (!$isOpen): ?>
            <div class="wf-panel wf-info" role="status">
                <i class="fa-solid fa-lock" aria-hidden="true"></i>
                <div>
                    <h4>Not open yet</h4>
                    <p><?= h($closedReason) ?> You can already download the templates below.</p>
                </div>
            </div>
        <?php endif; ?>

        <div class="pp-grid" id="pp-items">
            <?php foreach ($items as $key => $def):
                $files = $submissions[$key];
                [$sKey, $sLabel, $sIcon] = ppItemStatus($files, $isOpen);
                $locked = !$def['multiple'] && $files && $files[0]['status'] === 'approved';
                $isNarr = $key === 'narrative_report';
                $isRequired = (bool)($def['required'] ?? true);
                // The narrative report is posted once: after submitting, only an "incomplete" decision reopens it.
                $canSubmit = $isNarr
                    ? ($narrOpen && (!$files || strtolower((string)$files[0]['status']) === 'rejected'))
                    : ($isOpen && !$locked && (!$def['multiple'] || count($files) < PP_MAX_DOCUMENTATION_FILES));
                $tpl = $templates[$key] ?? null;
            ?>
                <section class="pp-item s-<?= h($sKey) ?>" id="pp-<?= h($key) ?>" aria-labelledby="pp-h-<?= h($key) ?>">
                    <div class="pp-item-head">
                        <div class="pp-item-title">
                            <div class="pp-item-icon" aria-hidden="true"><i class="fa-solid <?= h($def['icon']) ?>"></i></div>
                            <div>
                                <h4 id="pp-h-<?= h($key) ?>"><?= h($def['label']) ?>
                                    <span class="pp-req <?= $isRequired ? 'is-required' : 'is-optional' ?>"><?= $isRequired ? 'Required' : 'Optional' ?></span>
                                </h4>
                                <p class="help"><?= h($def['help']) ?></p>
                            </div>
                        </div>
                        <span class="wf-chip <?= h($sKey) ?>"><i class="fa-solid <?= h($sIcon) ?>" aria-hidden="true"></i> <?= h($sLabel) ?></span>
                    </div>

                    <?php if ($tpl): ?>
                        <div class="pp-template">
                            <i class="fa-solid fa-file-arrow-down" aria-hidden="true"></i>
                            <span>Template: <a href="dashboard.php?page=post_program&download_type=pp_template&item=<?= h($key) ?>"><?= h($tpl['form_name']) ?></a>.
                            Download it, complete<?= $key === 'narrative_report' ? '' : ' and sign' ?> it, then upload the completed copy.</span>
                        </div>
                    <?php endif; ?>

                    <?php if ($files): ?>
                        <ul class="pp-files">
                            <?php foreach ($files as $f):
                                $fs = strtolower((string)$f['status']);
                                [$fKey, $fLabel] = match ($fs) {
                                    'approved' => ['approved', 'Approved'],
                                    'rejected' => ['attention', 'Incomplete – please comply'],
                                    default    => ['submitted', 'Pending review'],
                                };
                                $fName = (string)($f['original_name'] ?: basename((string)$f['file_path']));
                                $fExt  = strtolower(pathinfo((string)$f['file_path'], PATHINFO_EXTENSION));
                                $fUrl  = 'dashboard.php?page=post_program&download_type=pp_file&id=' . (int)$f['id'];
                            ?>
                                <li>
                                    <div class="pp-file-main">
                                        <?php if (in_array($fExt, ['jpg', 'jpeg', 'png'], true)): ?>
                                            <span class="pp-thumb"><img src="<?= h($fUrl) ?>" alt="" loading="lazy"></span>
                                        <?php else: ?>
                                            <span class="pp-thumb <?= $fExt === 'pdf' ? 'is-pdf' : 'is-text' ?>" aria-hidden="true"><i class="fa-solid <?= $fExt === 'pdf' ? 'fa-file-pdf' : 'fa-file-lines' ?>"></i></span>
                                        <?php endif; ?>
                                        <div>
                                            <div class="f-name"><?= h($fName) ?></div>
                                            <div class="f-meta">
                                                Uploaded <?= h(date('M d, Y g:i A', strtotime((string)$f['uploaded_at']))) ?>
                                                <?php if (!empty($f['caption'])): ?> · <?= h($f['caption']) ?><?php endif; ?>
                                            </div>
                                            <?php if ($fs === 'rejected'): ?>
                                                <div class="f-remark"><i class="fa-solid fa-comment-dots" aria-hidden="true"></i> <strong>Feedback:</strong> <?= h(($f['remark'] ?? '') !== '' ? $f['remark'] : 'Incomplete – please comply. Please upload a corrected copy.') ?></div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <div class="f-actions">
                                        <span class="wf-chip <?= h($fKey) ?>"><?= h($fLabel) ?></span>
                                        <a href="<?= h($fUrl) ?>" target="_blank" rel="noopener" aria-label="View <?= h($fName) ?>"><i class="fa-solid fa-eye" aria-hidden="true"></i> View</a>
                                        <?php if ($def['multiple'] && $fs !== 'approved' && $isOpen): ?>
                                            <form method="POST" action="?page=post_program&application=<?= $appId ?>#pp-<?= h($key) ?>" data-confirm="Remove this file?">
                                                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                                <input type="hidden" name="application_id" value="<?= $appId ?>">
                                                <input type="hidden" name="item" value="<?= h($key) ?>">
                                                <input type="hidden" name="file_id" value="<?= (int)$f['id'] ?>">
                                                <button type="submit" name="pp_remove" value="1" aria-label="Remove <?= h($fName) ?>"><i class="fa-solid fa-trash" aria-hidden="true"></i> Remove</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>

                    <?php if ($isNarr && !$narrOpen && $isOpen): ?>
                        <p class="pp-note is-wait"><i class="fa-solid fa-calendar-check" aria-hidden="true"></i> <span><?= h($narrReason) ?></span></p>
                    <?php elseif ($isNarr && $files && !$canSubmit && !$locked): ?>
                        <p class="pp-note is-wait"><i class="fa-solid fa-lock" aria-hidden="true"></i> <span>Submitted once. You can submit again only if the office marks it incomplete.</span></p>
                    <?php endif; ?>
                    <?php if ($canSubmit): ?>
                        <form class="pp-upload" method="POST" enctype="multipart/form-data" action="?page=post_program&application=<?= $appId ?>#pp-<?= h($key) ?>"
                              <?= $isNarr ? 'data-confirm="Submit your narrative report? It is submitted once and cannot be edited unless the office returns it."' : '' ?>>
                            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                            <input type="hidden" name="application_id" value="<?= $appId ?>">
                            <input type="hidden" name="item" value="<?= h($key) ?>">
                            <?php if ($isNarr): ?>
                                <div class="pp-narr">
                                    <label for="t-<?= h($key) ?>">Write your narrative report here</label>
                                    <textarea id="t-<?= h($key) ?>" name="report_text" rows="10" maxlength="20000" data-count="cnt-<?= h($key) ?>"
                                              placeholder="Describe your activities, what you learned, and how the program benefits you and the university."></textarea>
                                    <div class="pp-narr-foot">
                                        <small>300 to 20,000 characters. Submitted once, at the end of the program.</small>
                                        <small class="pp-count" id="cnt-<?= h($key) ?>" aria-live="polite">0 / 20,000</small>
                                    </div>
                                </div>
                                <div class="pp-or">or upload a PDF instead</div>
                            <?php endif; ?>
                            <div>
                                <label for="f-<?= h($key) ?>"><?= $def['multiple'] ? 'Add photos or documents' : ($files ? 'Replace file' : 'Upload file') ?></label>
                                <input id="f-<?= h($key) ?>" type="file" name="files[]" <?= $isNarr ? '' : 'required' ?>
                                       accept="<?= $def['images'] ? 'application/pdf,.pdf,image/jpeg,.jpg,.jpeg,image/png,.png' : 'application/pdf,.pdf' ?>"
                                       <?= $def['multiple'] ? 'multiple data-max="8"' : '' ?>>
                                <small><?= $def['images'] ? 'JPG, PNG or PDF, up to 5 MB each, up to 8 at a time.' : 'PDF only, up to 5 MB.' ?></small>
                            </div>
                            <?php if ($def['multiple']): ?>
                                <div>
                                    <label for="c-<?= h($key) ?>">Caption (optional)</label>
                                    <input id="c-<?= h($key) ?>" type="text" name="caption" maxlength="255" placeholder="e.g. Orientation day at the host university">
                                </div>
                            <?php endif; ?>
                            <button type="submit" name="pp_upload" value="1" class="pp-btn"><i class="fa-solid fa-upload" aria-hidden="true"></i> Submit</button>
                        </form>
                    <?php elseif ($locked): ?>
                        <p class="pp-note is-locked"><i class="fa-solid fa-lock" aria-hidden="true"></i> <span>Approved. This file is locked.</span></p>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    </div>
</div>

<script src="../asset/js/user/post_program.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/user/post_program.js') ?>"></script>