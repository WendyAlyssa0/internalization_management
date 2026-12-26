<?php
/**
 * user/user_forms_templates.php: Forms & Templates (?page=forms_requirements)
 *
 * Rendered by user/user_documents.php, which loads the data and handles uploads:
 *   $programForms   checklist items of the selected application that have a template
 *                   (the requirement's own file, or a form linked from the Forms library)
 *   $availableForms other active forms from the office (download or fill online)
 *
 * Flow per form: download the template -> complete and sign it -> upload the signed PDF.
 */
if (!isset($renderReq, $programForms, $availableForms)) {
    if (!isset($pdo)) { header('Location: user_dashboard.php?page=forms_requirements'); exit; }   // opened by itself
    return;
}
/* These come from user/user_dashboard.php and user/user_documents.php. The list tells VS Code about them, so it does not mark them in red. */
/** @var PDO $pdo */
/** @var string $page */
/** @var string $csrfToken */
/** @var string $typeLabel */
/** @var int $user_id */
/** @var int $selectedAppId */
/** @var int $onlineFormId */
/** @var bool $isRejectedApp */
/** @var array|null $selectedApp */
/** @var array $myApps */
/** @var array $formsSummary */
/** @var array $formSubmissionStatus */
/** @var string $msgType */
require_once __DIR__ . '/../config/trip_ui.php';

$program  = (string)($selectedApp['program_name'] ?? 'your program');
$docsLink = '?page=documents&application=' . $selectedAppId;
$todo     = (int)$formsSummary['missing'] + (int)$formsSummary['attention'];
if (!$selectedApp) {
    $banner = ['title' => ['Forms for', 'your program', ''], 'text' => 'Apply to a program first. Its forms will show here.', 'button' => ['?page=available_programs', 'Browse programs']];
} elseif ($isRejectedApp) {
    $banner = ['tag' => 'Not approved', 'title' => ['No forms needed for', $program, ''], 'text' => 'This application was not approved, so there is nothing to send.', 'button' => ['?page=available_programs', 'Browse programs']];
} elseif (!$programForms) {
    $banner = ['tag' => 'Nothing to do', 'title' => ['No forms needed for', $program, ''], 'text' => 'This program has no forms for ' . lcfirst($typeLabel) . ' applicants.', 'button' => [$docsLink, 'See documents']];
} elseif ($todo) {
    $toFix  = count(array_filter($programForms, static fn($r) => ($r['state'] ?? '') === 'rejected'));
    $canUp  = wfDocumentsUnlocked($selectedApp['status']);
    $banner = ['tag' => $typeLabel . ' forms', 'title' => [$todo . ($todo === 1 ? ' form' : ' forms') . ($canUp ? ' to send for' : ' to prepare for'), $program, ''],
               'text' => ($canUp ? 'Download, sign and upload each form.' : 'You can download and sign them now. Uploading opens after approval.') . ($toFix ? ' ' . $toFix . ' must be fixed.' : ''),
               'ring' => [(int)$formsSummary['approved'], (int)$formsSummary['total']]];
} else {
    $allOk  = (int)$formsSummary['approved'] === (int)$formsSummary['total'];
    $banner = ['tag' => $typeLabel . ' forms', 'title' => [$allOk ? 'All forms are approved for' : 'All forms are sent for', $program, ''],
               'text' => $allOk ? 'Nothing more to do here.' : 'The office is checking them.', 'ring' => [(int)$formsSummary['approved'], (int)$formsSummary['total']]];
}

/* The online form the applicant opened. Guarded: without form_type / form_schema or the
   form_submissions table, the online form simply does not open. */
$showOnline = $onlineFormId > 0 && ($msgType ?? '') !== 'success';
$selectedOnlineForm = false;
$existingAnswers = [];
if ($showOnline) {
    try {
        $onlineStmt = $pdo->prepare("SELECT id, form_name, form_schema FROM forms WHERE id = ? AND form_type = 'online' AND status = 'active'");
        $onlineStmt->execute([$onlineFormId]);
        $selectedOnlineForm = $onlineStmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('forms view: online form: ' . $e->getMessage());
    }
    if ($selectedOnlineForm) {
        try {
            $submissionStmt = $pdo->prepare("SELECT answers FROM form_submissions WHERE form_id = ? AND user_id = ? LIMIT 1");
            $submissionStmt->execute([$onlineFormId, $user_id]);
            $answerJson = $submissionStmt->fetchColumn();
            $decodedAnswers = is_string($answerJson) ? json_decode($answerJson, true) : null;
            $existingAnswers = is_array($decodedAnswers) ? $decodedAnswers : [];
        } catch (Throwable $e) {
            error_log('forms view: saved answers: ' . $e->getMessage());
        }
    }
}
?>
<?= tripAssets() ?>

<link rel="stylesheet" href="../asset/css/user/user_forms_templates.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/user_forms_templates.css') ?>">

<div class="tp ft-page">
    <?php if ($selectedApp): ?>
        <?= tripApps(array_map(static fn($ma) => ['?page=' . $page . '&application=' . (int)$ma['id'], $ma['program_name'] ?? 'Program', wfStatusLabel($ma['status']), (int)$ma['id'] === $selectedAppId], $myApps)) ?>
    <?php endif; ?>
    <?= tripBanner($banner) ?>

    <?php if ($showOnline && !$selectedOnlineForm): ?>
        <p class="u-note is-wait" id="fill-online"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><span>This online form is not available right now. Please try again later or contact the office.</span></p>
    <?php elseif ($showOnline): ?>
        <!-- Fill online -->
        <section class="u-card ft-online" id="fill-online" aria-labelledby="fill-online-title">
            <div class="u-head"><div><h3 id="fill-online-title">Fill online: <em><?= h($selectedOnlineForm['form_name']) ?></em></h3>
                <p class="u-s">You can come back and change your answers later.</p></div></div>
            <form method="POST" class="u-form">
                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                <input type="hidden" name="online_form_id" value="<?= (int)$selectedOnlineForm['id'] ?>">
                <div class="ft-fields">
                <?php foreach ((json_decode((string)$selectedOnlineForm['form_schema'], true) ?: []) as $field):
                    $name = trim((string)($field['name'] ?? ''));
                    if ($name === '') continue;
                    $ftype    = (string)($field['type'] ?? 'text');
                    $required = !empty($field['required']) ? 'required' : '';
                    $value    = (string)($existingAnswers[$name] ?? '');
                ?>
                    <label class="u-bx <?= $ftype === 'textarea' ? 'is-wide' : '' ?>"><span><?= h($field['label'] ?? ucwords(str_replace('_', ' ', $name))) ?><?= $required ? ' <i class="u-req">*</i>' : '' ?></span>
                        <?php if ($ftype === 'textarea'): ?>
                            <textarea name="form_<?= h($name) ?>" rows="3" <?= $required ?>><?= h($value) ?></textarea>
                        <?php elseif ($ftype === 'select'): ?>
                            <select name="form_<?= h($name) ?>" <?= $required ?>>
                                <option value="">Choose one</option>
                                <?php foreach ((array)($field['options'] ?? []) as $option): ?>
                                    <option value="<?= h($option) ?>" <?= $value === (string)$option ? 'selected' : '' ?>><?= h($option) ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php else: ?>
                            <input type="<?= h(in_array($ftype, ['text', 'email', 'date'], true) ? $ftype : 'text') ?>" name="form_<?= h($name) ?>" value="<?= h($value) ?>" <?= $required ?>>
                        <?php endif; ?>
                    </label>
                <?php endforeach; ?>
                </div>
                <div class="u-end">
                    <span class="u-s"><i class="u-req">*</i> Required</span>
                    <span class="ft-tags"><a class="u-btn is-line" href="?page=<?= h($page) ?>&application=<?= $selectedAppId ?>">Cancel</a>
                    <button type="submit" class="u-btn"><?= $existingAnswers ? 'Save changes' : 'Submit form' ?></button></span>
                </div>
            </form>
        </section>
    <?php endif; ?>

    <div class="u-two">
        <div class="u-col">
            <?php if ($programForms && $selectedApp && !$isRejectedApp): ?>
            <!-- Forms of the program -->
            <section id="program-forms" aria-labelledby="pf-h">
                <div class="u-head"><h3 id="pf-h">Forms for <em><?= h($program) ?></em></h3></div>
                <ul class="e-list e-card">
                    <?php foreach ($programForms as $req) $renderReq($req); ?>
                </ul>
                <p class="u-s" style="margin-top:10px">Your other documents and passport are on the <a href="<?= h($docsLink) ?>">Documents</a> page.</p>
            </section>
            <?php endif; ?>

            <!-- Other forms -->
            <section id="other-forms" aria-labelledby="of-h">
                <div class="u-head"><div><h3 id="of-h">Other forms <em>from the office</em></h3><p class="u-s">Fill them in only if you are asked to.</p></div></div>
                <div class="u-pair">
                    <?php foreach ($availableForms as $form):
                        $isOnline  = ($form['form_type'] ?? 'downloadable') === 'online';
                        $subStatus = $formSubmissionStatus[(int)$form['id']] ?? null;
                    ?>
                    <article class="u-card u-mini">
                        <span class="u-ico" aria-hidden="true"><i class="fa-solid <?= $isOnline ? 'fa-pen-to-square' : 'fa-file-arrow-down' ?>"></i></span>
                        <h3><?= h($form['form_name']) ?></h3>
                        <p class="u-s"><?= $isOnline ? 'Online form' : 'Form to download' ?></p>
                        <?php if ($isOnline): ?>
                            <span class="u-tag <?= ['approved' => 'is-ok', 'submitted' => 'is-wait'][$subStatus] ?? '' ?>"><?= ['approved' => 'Approved', 'submitted' => 'In review'][$subStatus] ?? 'Not sent yet' ?></span>
                            <a class="u-btn is-full <?= $subStatus ? 'is-line' : '' ?>" href="?page=<?= h($page) ?>&application=<?= $selectedAppId ?>&fill_form=<?= (int)$form['id'] ?>#fill-online"><?= $subStatus ? 'Change answers' : 'Fill online' ?><span class="u-sr">: <?= h($form['form_name']) ?></span></a>
                        <?php else: ?>
                            <a class="u-btn is-full" href="user_dashboard.php?page=<?= h($page) ?>&download_type=managed_form&id=<?= (int)$form['id'] ?>">Download<span class="u-sr">: <?= h($form['form_name']) ?></span></a>
                        <?php endif; ?>
                    </article>
                    <?php endforeach; ?>
                    <?php if (count($availableForms) % 2 || !$availableForms): ?>
                    <article class="u-card u-mini is-blank">
                        <span class="u-ico" aria-hidden="true"><i class="fa-solid fa-plus"></i></span>
                        <h3><?= $availableForms ? 'More forms' : 'No other forms yet' ?></h3>
                        <p class="u-s">New forms from the office show here.</p>
                    </article>
                    <?php endif; ?>
                </div>
            </section>
        </div>

        <!-- How it works -->
        <section class="u-card" aria-labelledby="hw-h">
            <h3 id="hw-h">How it <em>works</em></h3>
            <ol class="u-line">
                <li class="is-num"><b aria-hidden="true">1</b><strong>Download</strong><span class="u-s">Get the form from this page.</span></li>
                <li class="is-num"><b aria-hidden="true">2</b><strong>Complete and sign</strong><span class="u-s">Then scan it or save it as a PDF.</span></li>
                <li class="is-num"><b aria-hidden="true">3</b><strong>Upload the PDF</strong><span class="u-s">See the result here after review.</span></li>
            </ol>
        </section>
    </div>
</div>
<?= tripScripts() ?>
