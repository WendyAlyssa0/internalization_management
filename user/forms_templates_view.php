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
        <h3>Forms for your program</h3>
        <div class="empty-state">
            <div class="empty-icon"><i class="fa-solid fa-file-signature" aria-hidden="true"></i></div>
            <h4>No application on file</h4>
            <p>Apply to a program first. The forms and templates it requires will appear here.</p>
            <a href="?page=available_programs" class="btn-gold"><i class="fa-solid fa-globe" aria-hidden="true"></i> Browse Programs</a>
        </div>
    <?php elseif ($isRejectedApp): ?>
        <h3>Forms for <?= h($selectedApp['program_name'] ?? 'your program') ?></h3>
        <div class="empty-state is-danger">
            <div class="empty-icon"><i class="fa-solid fa-ban" aria-hidden="true"></i></div>
            <h4>No forms needed</h4>
            <p>This application was not approved, so there is nothing to submit for it.</p>
        </div>
    <?php else: ?>
        <div class="ft-head">
            <div>
                <h3>Forms for <?= h($selectedApp['program_name'] ?? 'your program') ?></h3>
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
            <p class="muted-note" style="margin-top:14px;">
                <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                Other required documents (no template) and your passport are on the
                <a href="?page=documents&application=<?= $selectedAppId ?>">Documents</a> page.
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
    <h3 class="section-title">Other forms from the office</h3>
    <p class="section-sub">General forms you may be asked for. Download them, or fill them in online.</p>
    <?php if ($availableForms): ?>
        <ul class="form-download-list">
            <?php foreach ($availableForms as $form):
                $isOnline = ($form['form_type'] ?? 'downloadable') === 'online';
                $subStatus = $formSubmissionStatus[(int)$form['id']] ?? null;
            ?>
                <li class="form-download-item">
                    <div>
                        <strong><?= h($form['form_name']) ?></strong>
                        <?php if ($isOnline): ?>
                            <div style="margin-top:6px;">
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
                        <a href="?page=<?= h($page) ?>&application=<?= $selectedAppId ?>&fill_form=<?= (int)$form['id'] ?>#fill-online">
                            <i class="fa-solid fa-pen-to-square"></i> <?= $subStatus ? 'Edit answers' : 'Fill online' ?>
                        </a>
                    <?php else: ?>
                        <a href="dashboard.php?page=<?= h($page) ?>&download_type=managed_form&id=<?= (int)$form['id'] ?>">
                            <i class="fa-solid fa-download"></i> Download
                        </a>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php else: ?>
        <p class="muted-note"><i class="fa-regular fa-folder-open" aria-hidden="true"></i> No other forms are available right now.</p>
    <?php endif; ?>
</section>

<?php if ($onlineFormId > 0): ?>
    <?php
    $onlineStmt = $pdo->prepare("SELECT id, form_name, form_schema FROM forms WHERE id = ? AND form_type = 'online' AND status = 'active'");
    $onlineStmt->execute([$onlineFormId]);
    $selectedOnlineForm = $onlineStmt->fetch(PDO::FETCH_ASSOC);
    $existingAnswers = [];
    if ($selectedOnlineForm) {
        $submissionStmt = $pdo->prepare("SELECT answers FROM form_submissions WHERE form_id = ? AND user_id = ? LIMIT 1");
        $submissionStmt->execute([$onlineFormId, $user_id]);
        $answerJson = $submissionStmt->fetchColumn();
        $decodedAnswers = is_string($answerJson) ? json_decode($answerJson, true) : null;
        $existingAnswers = is_array($decodedAnswers) ? $decodedAnswers : [];
    }
    ?>
    <?php if ($selectedOnlineForm): ?>
        <section class="managed-forms" id="fill-online">
            <h3 class="section-title">Fill Online: <?= h($selectedOnlineForm['form_name']) ?></h3>
            <form method="POST" class="wf-form">
                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                <input type="hidden" name="online_form_id" value="<?= (int)$selectedOnlineForm['id'] ?>">
                <?php foreach ((json_decode((string)$selectedOnlineForm['form_schema'], true) ?: []) as $field):
                    $name = trim((string)($field['name'] ?? ''));
                    if ($name === '') continue;
                    $label = h($field['label'] ?? ucwords(str_replace('_', ' ', $name)));
                    $required = !empty($field['required']) ? 'required' : '';
                    $value = h($existingAnswers[$name] ?? '');
                ?>
                    <div class="wf-field">
                        <label><?= $label ?></label>
                        <?php if (($field['type'] ?? 'text') === 'textarea'): ?>
                            <textarea name="form_<?= h($name) ?>" <?= $required ?>><?= $value ?></textarea>
                        <?php elseif (($field['type'] ?? 'text') === 'select'): ?>
                            <select name="form_<?= h($name) ?>" <?= $required ?>>
                                <option value="">Select...</option>
                                <?php foreach ((array)($field['options'] ?? []) as $option): ?>
                                    <option value="<?= h($option) ?>" <?= ($existingAnswers[$name] ?? '') === $option ? 'selected' : '' ?>><?= h($option) ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php else: ?>
                            <input type="<?= h(in_array($field['type'] ?? 'text', ['text','email','date'], true) ? $field['type'] : 'text') ?>"
                                   name="form_<?= h($name) ?>" value="<?= $value ?>" <?= $required ?>>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
                <button type="submit" class="upload-btn">Submit Form</button>
            </form>
        </section>
    <?php endif; ?>
<?php endif; ?>
