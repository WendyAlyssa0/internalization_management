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
$fmtDate = static fn($d) => $d ? date('M d, Y', strtotime((string)$d)) : 'TBA';
?>
<link rel="stylesheet" href="../asset/css/workflow_ui.css">
<style>
    .pp-intro { display: flex; justify-content: space-between; align-items: center; gap: 16px; flex-wrap: wrap; background: var(--bg-main); border: 1px solid var(--border-light); border-radius: var(--radius); padding: 20px 24px; margin-bottom: 24px; }
    .pp-intro h3 { margin: 0 0 4px; font-family: var(--font-heading); color: var(--psu-navy); font-size: 1.1rem; }
    .pp-intro p { margin: 0; color: var(--text-muted); font-size: .88rem; }
    .pp-progress { min-width: 220px; }
    .pp-progress strong { display: block; font-family: var(--font-heading); color: var(--psu-navy); margin-bottom: 6px; }
    .pp-bar { height: 10px; background: var(--border-light); border-radius: 999px; overflow: hidden; }
    .pp-bar span { display: block; height: 100%; background: linear-gradient(90deg, var(--psu-gold), var(--psu-gold-light)); }
    .pp-grid { display: flex; flex-direction: column; gap: 18px; }
    .pp-item { background: var(--white); border: 1px solid var(--border-light); border-radius: var(--radius); padding: 22px 24px; position: relative; overflow: hidden; }
    .pp-item::before { content: ''; position: absolute; left: 0; top: 0; bottom: 0; width: 4px; background: var(--border-light); }
    .pp-item.s-approved::before { background: #047857; } .pp-item.s-submitted::before { background: var(--psu-gold); } .pp-item.s-attention::before { background: #b91c1c; }
    .pp-item-head { display: flex; gap: 14px; align-items: flex-start; justify-content: space-between; flex-wrap: wrap; }
    .pp-item-title { display: flex; gap: 14px; align-items: flex-start; }
    .pp-item-icon { width: 44px; height: 44px; border-radius: 50%; background: var(--bg-main); color: var(--psu-navy); display: flex; align-items: center; justify-content: center; font-size: 1.1rem; flex-shrink: 0; }
    .pp-item h4 { margin: 0 0 2px; font-family: var(--font-heading); color: var(--psu-navy); font-size: 1.05rem; }
    .pp-item p.help { margin: 0; color: var(--text-muted); font-size: .86rem; max-width: 640px; }
    .wf-chip.submitted { background: #fffbeb; color: #92400e; border-color: #fde68a; }
    .wf-chip.attention { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
    .wf-chip.missing   { background: var(--bg-main); color: var(--text-muted); border-color: var(--border-light); }
    .pp-template { margin-top: 12px; font-size: .84rem; color: var(--text-muted); }
    .pp-template a { font-weight: 700; color: var(--psu-navy); }
    .pp-files { list-style: none; padding: 0; margin: 14px 0 0; display: grid; gap: 8px; }
    .pp-files li { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; justify-content: space-between; background: var(--bg-main); border-radius: var(--radius-sm); padding: 10px 14px; font-size: .86rem; }
    .pp-files .f-name { font-weight: 600; color: var(--psu-navy); overflow-wrap: anywhere; }
    .pp-files .f-meta { color: var(--text-muted); font-size: .78rem; }
    .pp-files .f-actions { display: flex; gap: 10px; align-items: center; }
    .pp-files .f-actions a, .pp-files .f-actions button { font-size: .8rem; font-weight: 700; color: var(--psu-navy); background: none; border: 0; cursor: pointer; padding: 0; text-decoration: none; }
    .pp-files .f-actions button { color: #b91c1c; }
    .pp-upload { margin-top: 14px; display: flex; gap: 12px; align-items: flex-end; flex-wrap: wrap; border-top: 1px dashed var(--border-light); padding-top: 14px; }
    .pp-upload label { display: block; font-size: .8rem; font-weight: 700; color: var(--psu-navy); margin-bottom: 4px; }
    .pp-upload input[type=file], .pp-upload input[type=text] { font: inherit; font-size: .85rem; padding: 8px 10px; border: 1px solid var(--border-light); border-radius: var(--radius-sm); background: #fff; }
    .pp-upload input[type=text] { width: 260px; max-width: 100%; }
    .pp-upload small { display: block; color: var(--text-muted); font-size: .76rem; margin-top: 4px; }
    .pp-btn { padding: 10px 18px; background: var(--psu-navy); color: #fff; border: 1px solid var(--psu-navy); border-radius: var(--radius-sm); font-weight: 700; font-size: .85rem; cursor: pointer; }
    .pp-btn:hover { background: var(--psu-blue); }
    .pp-narr { flex: 1 1 100%; }
    .pp-narr textarea { width: 100%; font: inherit; font-size: .9rem; padding: 10px 12px; border: 1px solid var(--border-light); border-radius: var(--radius-sm); resize: vertical; }
    .f-remark { margin-top: 6px; color: #b91c1c; font-size: .8rem; background: #fef2f2; border: 1px solid #fecaca; border-radius: 6px; padding: 6px 10px; }
</style>

<div class="content-card">
    <div class="page-header">
        <div>
            <h2>Post-program Submissions</h2>
            <p><?= $isInbound
                ? 'Submit your narrative report, evaluation, and photos and other documentation requested by the university about your stay at PSU.'
                : 'After your program, submit your narrative report, evaluation, certificate, and photos and documentation for the university.' ?></p>
        </div>
    </div>

    <?php if ($message): ?>
        <div class="program-alert <?= h($msgType) ?>" role="<?= $msgType === 'success' ? 'status' : 'alert' ?>">
            <i class="fa-solid <?= $msgType === 'success' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"></i>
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

        <div class="pp-intro" id="pp-summary">
            <div>
                <h3><?= h($app['program_name'] ?? 'Your program') ?></h3>
                <p><?php if ($isInbound): ?>Your stay at PSU: <?= h($fmtDate($app['start_date'] ?? null)) ?> – <?= h($fmtDate($app['end_date'] ?? null)) ?> · <?= h(ucfirst((string)$app['status'])) ?><?php else: ?>Program dates: <?= h($fmtDate($app['start_date'] ?? null)) ?> – <?= h($fmtDate($app['end_date'] ?? null)) ?> · Application #<?= $appId ?> · <?= h(wfStatusLabel($app['status'])) ?><?php endif; ?></p>
            </div>
            <div class="pp-progress">
                <strong><?= $doneCount ?> of <?= count($items) ?> approved</strong>
                <div class="pp-bar" role="progressbar" aria-valuemin="0" aria-valuemax="<?= count($items) ?>" aria-valuenow="<?= $doneCount ?>">
                    <span style="width: <?= (int)round($doneCount / max(1, count($items)) * 100) ?>%;"></span>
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
                // The narrative report is posted once: after submitting, only an "incomplete" decision reopens it.
                $canSubmit = $isNarr
                    ? ($narrOpen && (!$files || strtolower((string)$files[0]['status']) === 'rejected'))
                    : ($isOpen && !$locked && (!$def['multiple'] || count($files) < PP_MAX_DOCUMENTATION_FILES));
                $tpl = $templates[$key] ?? null;
            ?>
                <section class="pp-item s-<?= h($sKey) ?>" id="pp-<?= h($key) ?>">
                    <div class="pp-item-head">
                        <div class="pp-item-title">
                            <div class="pp-item-icon"><i class="fa-solid <?= h($def['icon']) ?>" aria-hidden="true"></i></div>
                            <div>
                                <h4><?= h($def['label']) ?> <small style="color:var(--text-muted); font-weight:600;">· Required</small></h4>
                                <p class="help"><?= h($def['help']) ?></p>
                            </div>
                        </div>
                        <span class="wf-chip <?= h($sKey) ?>"><i class="fa-solid <?= h($sIcon) ?>"></i> <?= h($sLabel) ?></span>
                    </div>

                    <?php if ($tpl): ?>
                        <div class="pp-template">
                            <i class="fa-solid fa-file-arrow-down"></i>
                            Template: <a href="dashboard.php?page=post_program&download_type=pp_template&item=<?= h($key) ?>"><?= h($tpl['form_name']) ?></a>.
                            Download it, complete<?= $key === 'narrative_report' ? '' : ' and sign' ?> it, then upload the completed copy.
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
                            ?>
                                <li>
                                    <div>
                                        <div class="f-name"><?= h($f['original_name'] ?: basename((string)$f['file_path'])) ?></div>
                                        <div class="f-meta">
                                            Uploaded <?= h(date('M d, Y g:i A', strtotime((string)$f['uploaded_at']))) ?>
                                            <?php if (!empty($f['caption'])): ?> · <?= h($f['caption']) ?><?php endif; ?>
                                        </div>
                                        <?php if ($fs === 'rejected'): ?>
                                            <div class="f-remark"><i class="fa-solid fa-comment-dots"></i> <strong>Feedback:</strong> <?= h(($f['remark'] ?? '') !== '' ? $f['remark'] : 'Incomplete – please comply. Please upload a corrected copy.') ?></div>
                                        <?php endif; ?>
                                    </div>
                                    <div class="f-actions">
                                        <span class="wf-chip <?= h($fKey) ?>"><?= h($fLabel) ?></span>
                                        <a href="dashboard.php?page=post_program&download_type=pp_file&id=<?= (int)$f['id'] ?>" target="_blank" rel="noopener"><i class="fa-solid fa-eye"></i> View</a>
                                        <?php if ($def['multiple'] && $fs !== 'approved' && $isOpen): ?>
                                            <form method="POST" action="?page=post_program&application=<?= $appId ?>#pp-<?= h($key) ?>" onsubmit="return confirm('Remove this file?');">
                                                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                                <input type="hidden" name="application_id" value="<?= $appId ?>">
                                                <input type="hidden" name="item" value="<?= h($key) ?>">
                                                <input type="hidden" name="file_id" value="<?= (int)$f['id'] ?>">
                                                <button type="submit" name="pp_remove" value="1"><i class="fa-solid fa-trash"></i> Remove</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>

                    <?php if ($isNarr && !$narrOpen && $isOpen): ?>
                        <p class="pp-template"><i class="fa-solid fa-calendar-check"></i> <?= h($narrReason) ?></p>
                    <?php elseif ($isNarr && $files && !$canSubmit && !$locked): ?>
                        <p class="pp-template"><i class="fa-solid fa-lock"></i> Submitted once. You can submit again only if the office marks it incomplete.</p>
                    <?php endif; ?>
                    <?php if ($canSubmit): ?>
                        <form class="pp-upload" method="POST" enctype="multipart/form-data" action="?page=post_program&application=<?= $appId ?>#pp-<?= h($key) ?>">
                            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                            <input type="hidden" name="application_id" value="<?= $appId ?>">
                            <input type="hidden" name="item" value="<?= h($key) ?>">
                            <div>
                                <label for="f-<?= h($key) ?>"><?= $def['multiple'] ? 'Add photos or documents' : ($files ? 'Replace file' : 'Upload file') ?></label>
                                <input id="f-<?= h($key) ?>" type="file" name="files[]" <?= $isNarr ? '' : 'required' ?>
                                       accept="<?= $def['images'] ? 'application/pdf,.pdf,image/jpeg,.jpg,.jpeg,image/png,.png' : 'application/pdf,.pdf' ?>"
                                       <?= $def['multiple'] ? 'multiple data-max="8"' : '' ?>>
                                <small><?= $def['images'] ? 'JPG, PNG or PDF, up to 5 MB each, up to 8 at a time.' : 'PDF only, up to 5 MB.' ?></small>
                            </div>
                            <?php if ($isNarr): ?>
                                <div class="pp-narr">
                                    <label for="t-<?= h($key) ?>">Write your narrative report here</label>
                                    <textarea id="t-<?= h($key) ?>" name="report_text" rows="10" maxlength="20000" placeholder="Describe your activities, what you learned, and how the program benefits you and the university. (300 to 20,000 characters)"></textarea>
                                    <small>Write it here <strong>or</strong> upload a PDF on the right. Submitted once, at the end of the program.</small>
                                </div>
                            <?php endif; ?>
                            <?php if ($def['multiple']): ?>
                                <div>
                                    <label for="c-<?= h($key) ?>">Caption (optional)</label>
                                    <input id="c-<?= h($key) ?>" type="text" name="caption" maxlength="255" placeholder="e.g. Orientation day at the host university">
                                </div>
                            <?php endif; ?>
                            <button type="submit" name="pp_upload" value="1" class="pp-btn"<?= $isNarr ? ' onclick="return confirm(\x27Submit your narrative report? It is submitted once and cannot be edited unless the office returns it.\x27)"' : '' ?>><i class="fa-solid fa-upload"></i> Submit</button>
                        </form>
                    <?php elseif ($locked): ?>
                        <p class="pp-template"><i class="fa-solid fa-lock"></i> Approved. This file is locked.</p>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<script>
document.querySelectorAll('.pp-upload input[type=file]').forEach(function (input) {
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
</script>
