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
<style>
    /* Post-program page: clean style (same as Home and Documents). Scoped under .pp-page. */
    html body .pp-page, html body .pp-page * { box-sizing: border-box; }
    html body div.content-card.pp-page {
        --pp-navy: #0c1f4a; --pp-blue: #1d3f93; --pp-blue2: #2f62c9; --pp-line: #e3e9f3; --pp-tint: #eef3fb; --pp-muted: #64748b;
        --pp-shadow: 0 1px 2px rgba(12, 31, 74, .04), 0 8px 24px -18px rgba(12, 31, 74, .25);
        padding: 0 !important; overflow: hidden; background: #fff !important;
        border: 1px solid var(--pp-line) !important; border-radius: 16px !important; box-shadow: var(--pp-shadow) !important;
    }

    /* Header (white) */
    html body .pp-page .pp-header { display: flex; align-items: center; gap: 16px; padding: 22px 26px; border-bottom: 1px solid #edf1f7; background: #fff; }
    html body .pp-page .pp-tile { width: 48px; height: 48px; flex: 0 0 48px; display: grid; place-items: center; border-radius: 14px; background: var(--pp-tint); color: var(--pp-blue); font-size: 1.15rem; }
    html body .pp-page .pp-header h2 { margin: 0 0 4px; color: var(--pp-navy); font-family: var(--font-heading); font-size: clamp(1.3rem, 2.2vw, 1.6rem); font-weight: 800; }
    html body .pp-page .pp-header p { margin: 0; max-width: 70ch; color: var(--pp-muted); font-size: .9rem; line-height: 1.55; }

    html body .pp-page .pp-body { padding: 22px 26px 26px; }
    html body .pp-page .program-alert { border-radius: 12px; border-left-width: 4px; margin-bottom: 16px; }

    /* Summary card */
    html body .pp-page .pp-intro { display: flex; justify-content: space-between; align-items: center; gap: 18px; flex-wrap: wrap; background: #f8fafd; border: 1px solid #edf1f7; border-radius: 14px; padding: 18px 20px; margin-bottom: 20px; }
    html body .pp-page .pp-intro h3 { display: flex; align-items: center; gap: 10px; margin: 0 0 8px; font-family: var(--font-heading); color: var(--pp-navy); font-size: 1.08rem; font-weight: 800; }
    html body .pp-page .pp-intro h3 i { width: 34px; height: 34px; flex: 0 0 34px; display: inline-grid; place-items: center; border-radius: 10px; font-size: .85rem; background: var(--pp-tint); color: var(--pp-blue); }
    html body .pp-page .pp-meta { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 0 44px; }
    html body .pp-page .pp-meta span { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 999px; background: #fff; border: 1px solid var(--pp-line); color: var(--pp-navy); font-size: .78rem; font-weight: 600; }
    html body .pp-page .pp-meta i { color: var(--pp-blue); }
    html body .pp-page .pp-progress { min-width: 240px; }
    html body .pp-page .pp-progress strong { display: flex; justify-content: space-between; gap: 10px; margin-bottom: 8px; font-family: var(--font-heading); color: var(--pp-navy); font-size: .88rem; }
    html body .pp-page .pp-progress strong b { color: var(--pp-blue); }
    html body .pp-page .pp-bar { height: 8px; background: #e2e9f5; border-radius: 999px; overflow: hidden; }
    html body .pp-page .pp-bar span { display: block; height: 100%; border-radius: 999px; background: var(--pp-blue); }

    /* Items */
    html body .pp-page .pp-grid { display: flex; flex-direction: column; gap: 14px; }
    html body .pp-page .pp-item { padding: 20px 22px; border-radius: 14px; background: #fff; border: 1px solid var(--pp-line); border-left: 4px solid var(--pp-line); scroll-margin-top: calc(var(--topbar-h, 72px) + 16px); }
    html body .pp-page .pp-item.s-approved  { border-left-color: #16a34a; }
    html body .pp-page .pp-item.s-submitted { border-left-color: #f0b429; }
    html body .pp-page .pp-item.s-attention { border-left-color: #dc2626; }
    html body .pp-page .pp-item-head { display: flex; gap: 14px; align-items: flex-start; justify-content: space-between; flex-wrap: wrap; }
    html body .pp-page .pp-item-title { display: flex; gap: 14px; align-items: flex-start; min-width: 0; }
    html body .pp-page .pp-item-icon { width: 42px; height: 42px; flex: 0 0 42px; display: grid; place-items: center; border-radius: 12px; font-size: 1.05rem; background: var(--pp-tint); color: var(--pp-blue); }
    html body .pp-page .pp-item.s-approved .pp-item-icon  { background: #ecfdf5; color: #16a34a; }
    html body .pp-page .pp-item.s-attention .pp-item-icon { background: #fef2f2; color: #dc2626; }
    html body .pp-page .pp-item h4 { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; margin: 0 0 4px; font-family: var(--font-heading); color: var(--pp-navy); font-size: 1.02rem; font-weight: 800; }
    html body .pp-page .pp-req { padding: 2px 9px; border-radius: 999px; font: 700 .68rem var(--font-body, inherit); letter-spacing: .04em; text-transform: uppercase; }
    html body .pp-page .pp-req.is-required { background: #fffbeb; color: #92400e; border: 1px solid #fde68a; }
    html body .pp-page .pp-req.is-optional { background: #fff; color: var(--pp-muted); border: 1px solid var(--pp-line); }
    html body .pp-page .pp-item p.help { margin: 0; max-width: 640px; color: var(--pp-muted); font-size: .86rem; line-height: 1.55; }
    html body .pp-page .pp-item-head > .wf-chip { padding: 5px 12px; font-size: .76rem; border-radius: 999px; }

    /* Notes and template line */
    html body .pp-page .pp-template, html body .pp-page .pp-note { display: flex; align-items: flex-start; gap: 10px; margin: 14px 0 0; padding: 10px 14px; border-radius: 10px; font-size: .84rem; line-height: 1.5; color: var(--pp-navy); background: var(--pp-tint); border: 0; }
    html body .pp-page .pp-template i, html body .pp-page .pp-note i { margin-top: 3px; color: var(--pp-blue); }
    html body .pp-page .pp-template a { color: var(--pp-blue); font-weight: 700; }
    html body .pp-page .pp-note.is-locked { background: #ecfdf5; color: #065f46; }
    html body .pp-page .pp-note.is-locked i { color: #16a34a; }
    html body .pp-page .pp-note.is-wait { background: #fffbeb; color: #78350f; }
    html body .pp-page .pp-note.is-wait i { color: #b45309; }

    /* Submitted files */
    html body .pp-page .pp-files { list-style: none; padding: 0; margin: 14px 0 0; display: grid; gap: 8px; }
    html body .pp-page .pp-files li { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; justify-content: space-between; padding: 10px 12px; border-radius: 12px; background: #f8fafd; border: 1px solid #edf1f7; font-size: .86rem; }
    html body .pp-page .pp-file-main { display: flex; align-items: center; gap: 12px; min-width: 0; flex: 1 1 260px; }
    html body .pp-page .pp-thumb { width: 48px; height: 48px; flex: 0 0 48px; border-radius: 10px; overflow: hidden; display: grid; place-items: center; background: #fff; color: var(--pp-blue); font-size: 1.15rem; border: 1px solid var(--pp-line); }
    html body .pp-page .pp-thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
    html body .pp-page .pp-thumb.is-pdf { color: #dc2626; }
    html body .pp-page .pp-files .f-name { font-weight: 700; color: var(--pp-navy); overflow-wrap: anywhere; }
    html body .pp-page .pp-files .f-meta { color: var(--pp-muted); font-size: .78rem; }
    html body .pp-page .pp-files .f-actions { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
    html body .pp-page .pp-files .f-actions form { margin: 0; }
    html body .pp-page .pp-files .f-actions a, html body .pp-page .pp-files .f-actions button { display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px; border-radius: 8px; cursor: pointer; font: 700 .76rem var(--font-body, inherit); text-decoration: none; border: 1px solid transparent; transition: background .2s, color .2s; }
    html body .pp-page .pp-files .f-actions a { background: #fff; color: var(--pp-blue); border-color: #c4d2ec; }
    html body .pp-page .pp-files .f-actions a:hover { background: var(--pp-blue); border-color: var(--pp-blue); color: #fff; }
    html body .pp-page .pp-files .f-actions button { background: #fff; color: #b91c1c; border-color: #fecaca; }
    html body .pp-page .pp-files .f-actions button:hover { background: #fef2f2; }
    html body .pp-page .f-remark { margin-top: 6px; padding: 6px 10px; border-radius: 8px; background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; font-size: .8rem; }

    /* Upload form */
    html body .pp-page .pp-upload { display: flex; gap: 14px; align-items: flex-end; flex-wrap: wrap; margin-top: 16px; padding: 16px; border-radius: 12px; background: #f8fafd; border: 1px dashed #c4d2ec; }
    html body .pp-page .pp-upload label { display: block; margin-bottom: 6px; font-size: .8rem; font-weight: 700; color: var(--pp-navy); }
    html body .pp-page .pp-upload input[type=file] { font: inherit; font-size: .84rem; color: var(--pp-muted); max-width: 100%; }
    html body .pp-page .pp-upload input[type=file]::file-selector-button { margin-right: 10px; padding: 8px 14px; border: 1px solid #c4d2ec; border-radius: 8px; cursor: pointer; background: #fff; color: var(--pp-blue); font: 700 .82rem var(--font-heading); }
    html body .pp-page .pp-upload input[type=text], html body .pp-page .pp-narr textarea { width: 280px; max-width: 100%; padding: 10px 12px; border: 1px solid #d3ddef; border-radius: 10px; font: inherit; font-size: .88rem; background: #fff; transition: border-color .2s, box-shadow .2s; }
    html body .pp-page .pp-upload input[type=text]:focus, html body .pp-page .pp-narr textarea:focus { outline: none; border-color: var(--pp-blue2); box-shadow: 0 0 0 3px rgba(47, 98, 201, .15); }
    html body .pp-page .pp-upload small { display: block; margin-top: 5px; color: var(--pp-muted); font-size: .76rem; }
    html body .pp-page .pp-narr { flex: 1 1 100%; order: -1; }
    html body .pp-page .pp-narr textarea { width: 100%; min-height: 200px; resize: vertical; line-height: 1.6; }
    html body .pp-page .pp-narr-foot { display: flex; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
    html body .pp-page .pp-count { font-weight: 700; font-variant-numeric: tabular-nums; }
    html body .pp-page .pp-count.is-short { color: #b45309; }
    html body .pp-page .pp-count.is-ok { color: #047857; }
    html body .pp-page .pp-or { display: flex; align-items: center; gap: 10px; flex: 1 1 100%; color: var(--pp-muted); font-size: .74rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; }
    html body .pp-page .pp-or::before, html body .pp-page .pp-or::after { content: ""; flex: 1; height: 1px; background: #d3ddef; }
    html body .pp-page .pp-btn { display: inline-flex; align-items: center; gap: 8px; margin-left: auto; padding: 10px 20px; border: 0; border-radius: 10px; cursor: pointer; background: var(--pp-blue); color: #fff; font: 700 .86rem var(--font-heading); transition: background .2s; }
    html body .pp-page .pp-btn i { color: #f6cf6b; }
    html body .pp-page .pp-btn:hover { background: var(--pp-blue2); }
    html body .pp-page .pp-btn:disabled { opacity: .6; cursor: wait; }
    html body .pp-page .pp-btn:focus-visible, html body .pp-page .pp-files a:focus-visible, html body .pp-page .pp-files button:focus-visible { outline: 3px solid #f6cf6b; outline-offset: 2px; }

    /* Weekly activity reports */
    html body .pp-page .pp-part { display: flex; align-items: center; gap: 10px; margin: 6px 0 12px; font-family: var(--font-heading); font-size: 1rem; font-weight: 800; color: var(--pp-navy); }
    html body .pp-page .pp-part span { width: 26px; height: 26px; display: grid; place-items: center; border-radius: 8px; background: var(--pp-tint); color: var(--pp-blue); font-size: .8rem; }
    html body .pp-page .ar-box { margin-bottom: 24px; }
    html body .pp-page .ar-select { padding: 10px 12px; border: 1px solid #d3ddef; border-radius: 10px; font: inherit; font-size: .88rem; background: #fff; color: var(--pp-navy); }
    html body .pp-page .ar-list { list-style: none; margin: 16px 0 0; padding: 0; display: grid; gap: 10px; }
    html body .pp-page .ar-entry { padding: 14px 16px; border-radius: 12px; background: #f8fafd; border: 1px solid #edf1f7; }
    html body .pp-page .ar-entry-head { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    html body .pp-page .ar-entry-head strong { color: var(--pp-navy); font-family: var(--font-heading); }
    html body .pp-page .ar-entry-head small { color: var(--pp-muted); font-size: .78rem; }
    html body .pp-page .ar-chip { margin-left: auto; padding: 3px 10px; border-radius: 999px; font-size: .72rem; font-weight: 700; border: 1px solid transparent; }
    html body .pp-page .ar-waiting  { background: #fffbeb; color: #92400e; border-color: #fde68a; }
    html body .pp-page .ar-ok, html body .pp-page .ar-done { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
    html body .pp-page .ar-followup { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
    html body .pp-page .ar-text { margin: 8px 0 0; color: #334155; font-size: .88rem; line-height: 1.6; overflow-wrap: anywhere; }
    html body .pp-page .ar-feedback { display: flex; gap: 10px; margin-top: 10px; padding: 10px 12px; border-radius: 10px; background: #fff; border: 1px solid var(--pp-line); font-size: .86rem; color: #334155; line-height: 1.55; }
    html body .pp-page .ar-feedback i { margin-top: 3px; color: var(--pp-blue); }
    html body .pp-page .ar-feedback strong { display: block; color: var(--pp-navy); font-size: .8rem; }

    /* Empty states */
    html body .pp-page .empty-state { text-align: center; padding: 40px 20px; border-radius: 14px; background: #f8fafd; border: 1px dashed #cbd5e1; }
    html body .pp-page .empty-state .empty-icon { width: 60px; height: 60px; margin: 0 auto 12px; display: grid; place-items: center; border-radius: 14px; background: var(--pp-tint); color: var(--pp-blue); font-size: 1.4rem; box-shadow: none; }
    html body .pp-page .empty-state .btn-gold { display: inline-flex; align-items: center; gap: 8px; margin-top: 14px; padding: 10px 18px; border-radius: 10px; background: var(--pp-blue); color: #fff; font-weight: 700; text-decoration: none; box-shadow: none; }
    html body .pp-page .empty-state .btn-gold i { color: #f6cf6b; }
    html body .pp-page .empty-state .btn-gold:hover { background: var(--pp-blue2); }

    @media (max-width: 640px) {
        html body .pp-page .pp-header { padding: 18px 16px; align-items: flex-start; }
        html body .pp-page .pp-body { padding: 16px 14px 20px; }
        html body .pp-page .pp-meta { margin-left: 0; }
        html body .pp-page .pp-progress { min-width: 0; width: 100%; }
        html body .pp-page .pp-item { padding: 16px 14px; }
        html body .pp-page .pp-upload input[type=text] { width: 100%; }
        html body .pp-page .pp-btn { width: 100%; justify-content: center; margin-left: 0; }
    }
</style>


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
            <p>Please ask the administrator to run <code>config/migration_requirements_catchup.sql</code>.</p>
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

<script>
/* File checks before upload (type, size, how many at a time) */
document.querySelectorAll('.pp-page .pp-upload input[type=file]').forEach(function (input) {
    input.addEventListener('change', function () {
        var max = parseInt(input.dataset.max || '1', 10);
        var images = input.accept.indexOf('image/') !== -1;
        if (input.files.length > max) {
            alert('Please choose up to ' + max + ' files at a time.');
            input.value = ''; return;
        }
        for (var i = 0; i < input.files.length; i++) {
            var f = input.files[i];
            var okType = images ? /\.(pdf|jpe?g|png)$/i.test(f.name) : /\.pdf$/i.test(f.name);
            if (!okType) { alert(f.name + ': ' + (images ? 'only JPG, PNG or PDF files are accepted.' : 'only PDF files are accepted.')); input.value = ''; return; }
            if (f.size > 5 * 1024 * 1024) { alert(f.name + ' is larger than 5 MB.'); input.value = ''; return; }
        }
    });
});

/* Confirmations. The narrative report's prompt used to be written with \x27 inside an
   onclick attribute, which is invalid JavaScript there, so it never showed. */
document.querySelectorAll('.pp-page form[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (e) {
        if (!window.confirm(form.dataset.confirm)) e.preventDefault();
    });
});

/* One click only: disable the Submit button while the upload is sending */
document.querySelectorAll('.pp-page form.pp-upload').forEach(function (form) {
    form.addEventListener('submit', function (e) {
        if (e.defaultPrevented) return;
        var btn = form.querySelector('.pp-btn');
        if (btn) setTimeout(function () { btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> Sending…'; }, 0);
    });
});

/* Narrative report: live character count (300 minimum, 20,000 maximum) */
document.querySelectorAll('.pp-page textarea[data-count]').forEach(function (ta) {
    var out = document.getElementById(ta.dataset.count);
    if (!out) return;
    var min = parseInt(ta.dataset.min || '300', 10), max = parseInt(ta.dataset.max || '20000', 10);
    var update = function () {
        var n = ta.value.trim().length;
        out.textContent = n.toLocaleString() + ' / ' + max.toLocaleString();
        out.classList.toggle('is-short', n > 0 && n < min);
        out.classList.toggle('is-ok', n >= min);
    };
    ta.addEventListener('input', update);
    update();
});
</script>