<?php
/**
 * user/forms_templates_view.php: Forms & Templates (?page=forms_requirements)
 *
 * Rendered by user/documents.php, which loads the data and handles uploads:
 *   $programForms   checklist items of the selected application that have a template
 *                   (the requirement's own file, or a form linked from the Forms library)
 *   $availableForms other active forms from the office (download or fill online)
 *
 * Flow per form: download the template -> complete and sign it -> upload the signed PDF.
 * Each form shows: Not submitted / Submitted · pending review / Approved / Needs attention.
 */
if (!isset($renderReq, $programForms, $availableForms)) {
    return;
}
?>
<link rel="stylesheet" href="../asset/css/user/forms_templates_view.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/forms_templates_view.css') ?>">
<?php if ($selectedApp && count($myApps) > 1): ?>
    <div class="wf-label">Forms for</div>
    <nav class="wf-apps" aria-label="Choose application">
        <?php foreach ($myApps as $ma): ?>
            <a class="wf-app-tab <?= (int)$ma['id'] === $selectedAppId ? 'is-active' : '' ?>"
               href="?page=<?= h($page) ?>&application=<?= (int)$ma['id'] ?>"
               <?= (int)$ma['id'] === $selectedAppId ? 'aria-current="true"' : '' ?>>
                <strong><?= h($ma['program_name'] ?? 'Program') ?></strong>
                <small><?= h(wfStatusLabel($ma['status'])) ?></small>
            </a>
        <?php endforeach; ?>
    </nav>
<?php endif; ?>

<!-- How it works -->
<ol class="ft-steps" aria-label="How to submit a form">
    <li><span>1</span><div><strong>Download</strong><small>Get the template the office provides.</small></div></li>
    <li><span>2</span><div><strong>Complete and sign</strong><small>Fill it in, sign it, and scan or save it as a PDF.</small></div></li>
    <li><span>3</span><div><strong>Upload the signed PDF</strong><small>The office reviews it and you see the result here.</small></div></li>
</ol>

<section class="doc-group" id="program-forms">
    <?php if (!$selectedApp): ?>
        <h3 class="ft-title"><i class="fa-solid fa-file-signature" aria-hidden="true"></i> Forms for your program</h3>
        <div class="empty-state">
            <div class="empty-icon"><i class="fa-solid fa-file-signature" aria-hidden="true"></i></div>
            <h4>No application on file</h4>
            <p>Apply to a program first. The forms and templates it requires will appear here.</p>
            <a href="?page=available_programs" class="docs-btn-gold"><i class="fa-solid fa-globe" aria-hidden="true"></i> Browse Programs</a>
        </div>
    <?php elseif ($isRejectedApp): ?>
        <h3 class="ft-title"><i class="fa-solid fa-file-signature" aria-hidden="true"></i> Forms for <?= h($selectedApp['program_name'] ?? 'your program') ?></h3>
        <div class="empty-state is-danger">
            <div class="empty-icon"><i class="fa-solid fa-ban" aria-hidden="true"></i></div>
            <h4>No forms needed</h4>
            <p>This application was not approved, so there is nothing to submit for it.</p>
        </div>
    <?php else: ?>
        <div class="ft-head">
            <div>
                <h3><i class="fa-solid fa-file-signature" aria-hidden="true"></i> Forms for <?= h($selectedApp['program_name'] ?? 'your program') ?></h3>
                <p>Required for <?= h($typeLabel) ?> applicants · Application #<?= $selectedAppId ?></p>
            </div>
            <?php if ($programForms): ?>
                <div class="ft-counts" aria-label="Form status summary">
                    <span class="wf-chip approved"><i class="fa-solid fa-circle-check"></i> <?= (int)$formsSummary['approved'] ?> approved</span>
                    <span class="wf-chip submitted"><i class="fa-solid fa-clock"></i> <?= (int)$formsSummary['submitted'] ?> pending review</span>
                    <span class="wf-chip attention"><i class="fa-solid fa-triangle-exclamation"></i> <?= (int)$formsSummary['attention'] ?> need attention</span>
                    <?php if ($formsSummary['missing']): ?>
                        <span class="wf-chip missing"><i class="fa-solid fa-circle"></i> <?= (int)$formsSummary['missing'] ?> not submitted</span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($programForms): ?>
            <div class="checklist-grid">
                <?php foreach ($programForms as $req) $renderReq($req); ?>
            </div>
            <p class="ft-note">
                <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                <span>Other required documents (no template) and your passport are on the
                <a href="?page=documents&application=<?= $selectedAppId ?>">Documents</a> page.</span>
            </p>
        <?php else: ?>
            <div class="empty-state">
                <div class="empty-icon"><i class="fa-solid fa-file-circle-check" aria-hidden="true"></i></div>
                <h4>No forms to complete</h4>
                <p><?= h($selectedApp['program_name'] ?? 'This program') ?> has no forms or templates for <?= h($typeLabel) ?> applicants. See the <a href="?page=documents&application=<?= $selectedAppId ?>">Documents</a> page for any other requirements.</p>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</section>

<section class="managed-forms" id="other-forms">
    <h3 class="ft-title"><i class="fa-solid fa-folder-tree" aria-hidden="true"></i> Other forms from the office</h3>
    <p class="ft-sub">General forms you may be asked for. Download them, or fill them in online.</p>
    <?php if ($availableForms): ?>
        <ul class="form-download-list">
            <?php foreach ($availableForms as $form):
                $isOnline = ($form['form_type'] ?? 'downloadable') === 'online';
                $subStatus = $formSubmissionStatus[(int)$form['id']] ?? null;
            ?>
                <li class="form-download-item <?= $isOnline ? 'is-online' : '' ?>">
                    <span class="ft-form-icon" aria-hidden="true"><i class="fa-solid <?= $isOnline ? 'fa-pen-to-square' : 'fa-file-arrow-down' ?>"></i></span>
                    <div class="ft-form-text">
                        <strong><?= h($form['form_name']) ?></strong>
                        <small><?= $isOnline ? 'Online form' : 'Downloadable form' ?></small>
                        <?php if ($isOnline): ?>
                            <div>
                                <?php if ($subStatus === 'approved'): ?>
                                    <span class="wf-chip approved"><i class="fa-solid fa-circle-check"></i> Approved</span>
                                <?php elseif ($subStatus === 'submitted'): ?>
                                    <span class="wf-chip submitted"><i class="fa-solid fa-clock"></i> Submitted · pending review</span>
                                <?php else: ?>
                                    <span class="wf-chip missing"><i class="fa-solid fa-circle"></i> Not submitted</span>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    <?php if ($isOnline): ?>
                        <a href="?page=<?= h($page) ?>&application=<?= $selectedAppId ?>&fill_form=<?= (int)$form['id'] ?>#fill-online" aria-label="<?= $subStatus ? 'Edit answers for ' : 'Fill online: ' ?><?= h($form['form_name']) ?>">
                            <i class="fa-solid fa-pen-to-square"></i> <?= $subStatus ? 'Edit answers' : 'Fill online' ?>
                        </a>
                    <?php else: ?>
                        <a href="dashboard.php?page=<?= h($page) ?>&download_type=managed_form&id=<?= (int)$form['id'] ?>" aria-label="Download <?= h($form['form_name']) ?>">
                            <i class="fa-solid fa-download"></i> Download
                        </a>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php else: ?>
        <p class="ft-empty"><i class="fa-regular fa-folder-open" aria-hidden="true"></i> No other forms are available right now.</p>
    <?php endif; ?>
</section>

<?php if ($onlineFormId > 0): ?>
    <?php
    /* Guarded: a forms table without form_type / form_schema, or no form_submissions table,
       used to stop the whole page. Now the online form simply does not open. */
    $selectedOnlineForm = false;
    $existingAnswers = [];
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
    ?>
    <?php if (!$selectedOnlineForm): ?>
        <p class="ft-empty" id="fill-online"><i class="fa-solid fa-circle-info" aria-hidden="true"></i> This online form is not available right now. Please try again later or contact the office.</p>
    <?php else: ?>
        <section class="ft-online" id="fill-online" aria-labelledby="fill-online-title">
            <h3 class="ft-title" id="fill-online-title"><i class="fa-solid fa-pen-to-square" aria-hidden="true"></i> Fill online: <?= h($selectedOnlineForm['form_name']) ?></h3>
            <p class="ft-sub">Fields marked <span style="color:#dc2626">*</span> are required. You can come back and edit your answers later.</p>
            <form method="POST" class="wf-form">
                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                <input type="hidden" name="online_form_id" value="<?= (int)$selectedOnlineForm['id'] ?>">
                <?php foreach ((json_decode((string)$selectedOnlineForm['form_schema'], true) ?: []) as $field):
                    $name = trim((string)($field['name'] ?? ''));
                    if ($name === '') continue;
                    $label = h($field['label'] ?? ucwords(str_replace('_', ' ', $name)));
                    $isReq = !empty($field['required']);
                    $required = $isReq ? 'required' : '';
                    $value = h($existingAnswers[$name] ?? '');
                    /* A field without a "type" used to read $field['type'] directly (undefined key warning) */
                    $ftype = (string)($field['type'] ?? 'text');
                    $fid = 'ff-' . preg_replace('/[^A-Za-z0-9_\-]/', '_', $name);
                ?>
                    <div class="wf-field <?= $ftype === 'textarea' ? 'is-wide' : '' ?>">
                        <label for="<?= h($fid) ?>"><?= $label ?><?php if ($isReq): ?><span class="req" aria-hidden="true">*</span><?php endif; ?></label>
                        <?php if ($ftype === 'textarea'): ?>
                            <textarea id="<?= h($fid) ?>" name="form_<?= h($name) ?>" <?= $required ?>><?= $value ?></textarea>
                        <?php elseif ($ftype === 'select'): ?>
                            <select id="<?= h($fid) ?>" name="form_<?= h($name) ?>" <?= $required ?>>
                                <option value="">Select...</option>
                                <?php foreach ((array)($field['options'] ?? []) as $option): ?>
                                    <option value="<?= h($option) ?>" <?= ($existingAnswers[$name] ?? '') === $option ? 'selected' : '' ?>><?= h($option) ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php else: ?>
                            <input id="<?= h($fid) ?>" type="<?= h(in_array($ftype, ['text', 'email', 'date'], true) ? $ftype : 'text') ?>"
                                   name="form_<?= h($name) ?>" value="<?= $value ?>" <?= $required ?>>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
                <div class="ft-online-actions">
                    <a class="ft-cancel" href="?page=<?= h($page) ?>&application=<?= $selectedAppId ?>#other-forms">Cancel</a>
                    <button type="submit" class="upload-btn"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i> <?= !empty($existingAnswers) ? 'Update answers' : 'Submit form' ?></button>
                </div>
            </form>
        </section>
    <?php endif; ?>
<?php endif; ?>