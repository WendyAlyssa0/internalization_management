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
<style>
    /* Forms & Templates: pieces only this view uses. The page shell, checklist rows and chips
       come from documents.php and workflow_ui.css. Colours: navy #0c1f4a, PSU blue #1d3f93, gold #f0b429. */
    .docs-page .ft-steps { counter-reset: none; }
    .docs-page .ft-steps li { position: relative; align-items: center; padding: 14px 16px; }
    .docs-page .ft-steps li > span { width: 32px; height: 32px; flex: 0 0 32px; box-shadow: 0 8px 18px -8px rgba(12, 31, 74, .6); }
    .docs-page .ft-head { align-items: center; margin-bottom: 16px; }
    .docs-page .ft-head h3, .docs-page .ft-title {
        display: flex; align-items: center; gap: 10px; margin: 0 0 4px;
        font-family: var(--font-heading); font-size: 1.15rem; font-weight: 800; color: #0c1f4a;
    }
    .docs-page .ft-head h3 > i, .docs-page .ft-title > i {
        width: 34px; height: 34px; flex: 0 0 34px; display: inline-grid; place-items: center; border-radius: 50%; font-size: .85rem;
        background: linear-gradient(135deg, #0c1f4a, #1d3f93); color: #f0b429; box-shadow: 0 8px 18px -8px rgba(12, 31, 74, .6);
    }
    .docs-page .ft-head p, .docs-page .ft-sub { margin: 0 0 0 44px; color: var(--text-muted); font-size: .88rem; }
    .docs-page .ft-counts .wf-chip { padding: 5px 12px; font-size: .76rem; }
    .docs-page .ft-note {
        display: flex; gap: 10px; align-items: flex-start; margin-top: 14px; padding: 12px 14px; border-radius: 12px;
        background: #eef2fb; border-left: 4px solid #1d3f93; color: #0c1f4a; font-size: .86rem;
    }
    .docs-page .ft-note i { margin-top: 3px; color: #1d3f93; }
    .docs-page .doc-group > .ft-note { margin-left: 0; }
    .docs-page .ft-note a { color: #1d3f93; font-weight: 700; }

    /* Other forms: cards with an icon tile and a clear action button */
    .docs-page .managed-forms { margin-top: 8px; }
    .docs-page .ft-sub { margin-bottom: 16px; }
    .docs-page .form-download-list { gap: 12px; grid-template-columns: repeat(auto-fill, minmax(min(100%, 340px), 1fr)); }
    .docs-page .form-download-item {
        align-items: center; gap: 14px; padding: 14px 16px; background: #fff; border-radius: 14px;
        box-shadow: 0 1px 2px rgba(12, 31, 74, .05), 0 12px 28px -22px rgba(12, 31, 74, .35);
    }
    .docs-page .form-download-item:hover { border-color: #d5def0; transform: translateY(-2px); }
    .docs-page .ft-form-icon {
        width: 40px; height: 40px; flex: 0 0 40px; display: inline-grid; place-items: center; border-radius: 12px;
        background: #f3f6fc; color: #1d3f93; font-size: 1rem; box-shadow: inset 0 0 0 1px #dfe6f3;
    }
    .docs-page .form-download-item.is-online .ft-form-icon { background: #fffbeb; color: #b98512; box-shadow: inset 0 0 0 1px #fde68a; }
    .docs-page .ft-form-text { flex: 1; min-width: 0; }
    .docs-page .ft-form-text strong { display: block; color: #0c1f4a; font-size: .92rem; overflow-wrap: anywhere; }
    .docs-page .ft-form-text small { display: block; margin-top: 2px; color: var(--text-muted); font-size: .76rem; }
    .docs-page .ft-form-text .wf-chip { margin-top: 6px; }
    .docs-page .form-download-item > a {
        flex-shrink: 0; padding: 8px 14px; border-radius: 10px; text-decoration: none;
        background: linear-gradient(135deg, #0c1f4a, #1d3f93); color: #fff; font-size: .8rem; font-weight: 700;
        box-shadow: 0 8px 18px -10px rgba(12, 31, 74, .8); transition: transform .2s;
    }
    .docs-page .form-download-item > a i { color: #f0b429; }
    .docs-page .form-download-item > a:hover { text-decoration: none; transform: translateY(-1px); }
    .docs-page .form-download-item.is-online > a { background: #f0b429; color: #0c1f4a; box-shadow: 0 8px 18px -10px rgba(240, 180, 41, .8); }
    .docs-page .form-download-item.is-online > a i { color: #0c1f4a; }
    .docs-page .ft-empty { display: flex; align-items: center; gap: 10px; padding: 14px 16px; border-radius: 12px; background: #f3f6fc; color: var(--text-muted); }

    /* Online form card */
    .docs-page .ft-online {
        margin-top: 24px; padding: 22px 24px; border-radius: 16px; background: #fff;
        border: 1px solid var(--border-light); border-top: 4px solid #f0b429;
        box-shadow: 0 1px 2px rgba(12, 31, 74, .05), 0 14px 32px -20px rgba(12, 31, 74, .28);
        scroll-margin-top: calc(var(--topbar-h, 72px) + 16px);
    }
    .docs-page .ft-online .wf-form { max-width: none; grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .docs-page .ft-online .wf-field.is-wide, .docs-page .ft-online .ft-online-actions { grid-column: 1 / -1; }
    .docs-page .ft-online .wf-field label .req { color: #dc2626; margin-left: 2px; }
    .docs-page .ft-online .wf-field input, .docs-page .ft-online .wf-field textarea, .docs-page .ft-online .wf-field select { border-width: 1.5px; border-radius: 10px; }
    .docs-page .ft-online-actions { display: flex; justify-content: flex-end; gap: 10px; flex-wrap: wrap; padding-top: 14px; border-top: 1px solid var(--border-light); }
    .docs-page .ft-cancel {
        display: inline-flex; align-items: center; padding: 10px 18px; border-radius: 10px; border: 1.5px solid var(--border-light);
        color: #0c1f4a; font-weight: 700; font-size: .86rem; text-decoration: none; background: #fff;
    }
    .docs-page .ft-cancel:hover { border-color: #0c1f4a; }

    @media (max-width: 640px) {
        .docs-page .ft-head p, .docs-page .ft-sub { margin-left: 0; }
        .docs-page .ft-online { padding: 18px 16px; }
        .docs-page .ft-online .wf-form { grid-template-columns: 1fr; }
        .docs-page .form-download-item { flex-wrap: wrap; }
        .docs-page .form-download-item > a { width: 100%; text-align: center; }
    }
    @media (prefers-reduced-motion: reduce) {
        .docs-page .form-download-item, .docs-page .form-download-item > a { transition: none; }
        .docs-page .form-download-item:hover, .docs-page .form-download-item > a:hover { transform: none; }
    }

    /* Clean look, same as the Documents page: soft icon tiles, solid buttons, no gradients */
    .docs-page .ft-steps li { background: #f5f8fd; border: 1px solid #e3e9f3; }
    .docs-page .ft-steps li > span { background: #eef3fb; color: #1d3f93; box-shadow: none; border-radius: 10px; }
    .docs-page .ft-head h3 > i, .docs-page .ft-title > i { background: #eef3fb; color: #1d3f93; box-shadow: none; border-radius: 10px; }
    .docs-page .ft-note { background: #f5f8fd; border-left-width: 3px; border-left-color: #2f62c9; }
    .docs-page .form-download-item { border-color: #e3e9f3; box-shadow: 0 1px 2px rgba(12, 31, 74, .04), 0 8px 24px -20px rgba(12, 31, 74, .25); }
    .docs-page .form-download-item:hover { transform: none; border-color: #c3d0ec; }
    .docs-page .ft-form-icon { background: #eef3fb; box-shadow: none; }
    .docs-page .form-download-item.is-online .ft-form-icon { background: #fdf6e3; box-shadow: none; }
    .docs-page .form-download-item > a { background: #1d3f93; box-shadow: none; }
    .docs-page .form-download-item > a:hover { background: #2f62c9; transform: none; }
    .docs-page .form-download-item > a i { color: #f6cf6b; }
    .docs-page .form-download-item.is-online > a { background: #fff; color: #1d3f93; border: 1px solid #c3d0ec; box-shadow: none; }
    .docs-page .form-download-item.is-online > a i { color: #b98512; }
    .docs-page .form-download-item.is-online > a:hover { background: #eef3fb; }
    .docs-page .ft-empty { background: #f5f8fd; }
    .docs-page .ft-online { border: 1px solid #e3e9f3; border-left: 4px solid #f0b429; box-shadow: 0 1px 2px rgba(12, 31, 74, .04), 0 8px 24px -20px rgba(12, 31, 74, .25); }
    .docs-page .ft-cancel { border-color: #c3d0ec; }
</style>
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