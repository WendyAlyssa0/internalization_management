<?php
// apply.php: pre-registration / application form for ?page=apply&program_id=X
require_once __DIR__ . '/../config/program_info.php';
require_once __DIR__ . '/../config/application_documents.php';

if (!isset($pdo, $userId, $user) || !($pdo instanceof PDO)) {
    header('Location: dashboard.php?page=available_programs');
    exit;
}

$programId = (int)($_GET['program_id'] ?? $_POST['program_id'] ?? 0);
$program = $programId > 0 ? loadEligibleProgram($pdo, $programId, $userId) : null;
if (!$program) {
    header('Location: dashboard.php?page=available_programs');
    exit;
}

/* One application per program: go straight to it if it exists. */
$check = $pdo->prepare("SELECT id FROM applications WHERE applicant_id = ? AND program_id = ? LIMIT 1");
$check->execute([$userId, $programId]);
if ($existingId = (int)$check->fetchColumn()) {
    header('Location: dashboard.php?page=my_application_detail&id=' . $existingId);
    exit;
}

$typeKey   = applicantTypeKey($user);
$info      = programInfo($pdo, $program, $typeKey);
$materials = array_values(array_filter($info['requirements'], static fn($r) => $r['submit_with_application']));
$slotsFull = $info['slots'] !== null && $info['slots']['left'] <= 0;

/* Applicant details come from the profile (set at registration). */
$participantType = participant_type_key($user['account_type'] ?? '') ?: 'Student';
$isStudent     = $participantType === 'Student';
$isFaculty     = $participantType === 'Faculty';
$isNonTeaching = $participantType === 'Non-teaching';

$campusName = '';
if (!empty($user['campus_id'])) {
    $st = $pdo->prepare('SELECT campus_name FROM campuses WHERE id = ?');
    $st->execute([(int)$user['campus_id']]);
    $campusName = (string)($st->fetchColumn() ?: '');
}
$userOffice      = psu_user_office($user);
$programOrOffice = $isNonTeaching ? $userOffice : (string)($user['program'] ?? '');

/* What the profile must have before applying, per classification. */
$missingProfile = [];
if ($campusName === '')       $missingProfile[] = 'PSU campus';
if ($programOrOffice === '')  $missingProfile[] = $isNonTeaching ? 'office / unit' : 'program';
if ($isStudent) {
    if (trim((string)($user['year_level'] ?? '')) === '')        $missingProfile[] = 'year level';
} elseif ($isFaculty && trim((string)($user['faculty_rank'] ?? '')) === '') {
    $missingProfile[] = 'academic rank';
}

/* The applicant takes part as a participant / representative of one group: student, teaching or non-teaching.
   Only the groups this program accepts can be chosen; the profile classification is preselected. */
$groupKeys   = ['student' => 'Student', 'faculty' => 'Faculty', 'non-teaching' => 'Non-teaching'];
$groupLabels = ['Student' => 'Student', 'Faculty' => 'Teaching (Faculty)', 'Non-teaching' => 'Non-teaching Staff'];
$openGroups  = [];
foreach (programParticipantGroups($program) as $label) {
    $k = ['Students' => 'Student', 'Faculty' => 'Faculty', 'Non-teaching staff' => 'Non-teaching'][$label] ?? null;
    if ($k) $openGroups[$k] = $groupLabels[$k];
}
if (!$openGroups) $openGroups = $groupLabels;           // program open to everyone
if (!isset($openGroups[$participantType])) $openGroups = [$participantType => $groupLabels[$participantType]] + $openGroups;

$termOptions  = ['1st Semester', '2nd Semester', 'Midyear / Summer', 'Full Academic Year'];

$errors   = [];
$form = [
    'contact'          => (string)($user['contact'] ?? ''),
    'semester'         => '',
    'school_year'      => '',
    'reason'           => '',
    'participant_type' => $participantType,
    'id_number'        => (string)($isStudent ? ($user['student_id_number'] ?? '') : ($user['employee_id_number'] ?? '')),
    'department'       => (string)($user['department'] ?? ''),
    'office'           => $userOffice,
    'position'         => (string)($user['designation'] ?? ''),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_application'])) {
    $str = static fn(string $k): string => is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '';
    $form = [
        'contact'          => $str('contact'),
        'semester'         => $str('semester'),
        'school_year'      => $str('school_year'),
        'reason'           => $str('reason'),
        'participant_type' => participant_type_key($str('participant_type')),
        'id_number'        => $str('id_number'),
        'department'       => $str('department'),
        'office'           => $str('office'),
        'position'         => $str('position'),
    ];

    if (!checkCsrf()) {
        $errors[] = 'Your session expired. Please refresh the page and try again.';
    } else {
        if ($missingProfile) {
            $errors[] = 'Complete your profile first: ' . implode(', ', $missingProfile) . '.';
        }
        $pType = $form['participant_type'];
        if ($pType === '' || !isset($openGroups[$pType])) {
            $errors[] = 'Choose whether you are participating as a student, teaching, or non-teaching representative.';
            $pType = $participantType;
        }
        if ($form['id_number'] === '' || mb_strlen($form['id_number']) > 30) {
            $errors[] = 'Enter your ' . strtolower(psu_id_label($pType)) . ' (30 characters max).';
        }
        if (mb_strlen($form['department']) > 150 || mb_strlen($form['office']) > 150 || mb_strlen($form['position']) > 150) {
            $errors[] = 'Department, office/unit and position/role must be 150 characters or fewer.';
        }
        if ($pType !== 'Non-teaching' && $form['department'] === '') $errors[] = 'Type your department.';
        if ($pType === 'Non-teaching' && $form['office'] === '')     $errors[] = 'Type your office/unit.';
        if ($pType !== 'Student' && $form['position'] === '')        $errors[] = 'Type your position/role.';
        if ($slotsFull) {
            $errors[] = 'All slots for this program have been filled.';
        }
        if ($form['contact'] === '' || !preg_match('/^[0-9+()\-\s]{7,20}$/', $form['contact'])) {
            $errors[] = 'Enter a valid contact number (7–20 digits; +, spaces, dashes and brackets allowed).';
        }
        if (!in_array($form['semester'], $termOptions, true)) {
            $errors[] = 'Select the term you are applying for.';
        }
        if (!preg_match('/^(\d{4})-(\d{4})$/', $form['school_year'], $sy) || (int)$sy[2] !== (int)$sy[1] + 1) {
            $errors[] = 'Enter the school year as YYYY-YYYY, for example 2027-2028.';
        }
        $reasonLen = mb_strlen($form['reason']);
        if ($reasonLen < 30 || $reasonLen > 500) {
            $errors[] = 'Your statement of purpose must be 30 to 500 characters (currently ' . $reasonLen . ').';
        }
        if (!isset($_POST['certify'])) {
            $errors[] = 'Please confirm that the information you provided is correct.';
        }

        /* Initial application materials (e.g. letter of intent). PDF only.
           Validate every file before saving anything. */
        $uploads = [];
        foreach ($materials as $m) {
            $err = (int)($_FILES['material']['error'][$m['id']] ?? UPLOAD_ERR_NO_FILE);
            if ($err === UPLOAD_ERR_NO_FILE) {
                if ($m['is_required']) $errors[] = 'Upload your ' . $m['requirement_name'] . ' (PDF).';
                continue;
            }
            $tmp  = (string)($_FILES['material']['tmp_name'][$m['id']] ?? '');
            $size = (int)($_FILES['material']['size'][$m['id']] ?? 0);
            if ($msg = appDocPdfError($err, $tmp, $size)) {
                $errors[] = $m['requirement_name'] . ': ' . $msg;
            } else {
                $uploads[$m['id']] = $tmp;
            }
        }

        if (!$errors) {
            $saved = [];
            try {
                $pdo->beginTransaction();

                /* The details typed here keep the profile current (the participant type chosen
                   here becomes the profile classification, so requirements follow it). */
                $hasOffice = psu_has_office_column($pdo);
                $pdo->prepare('UPDATE users SET contact = ?, account_type = ?, department = ?, designation = ?,
                                      student_id_number = ?, employee_id_number = ?' . ($hasOffice ? ', office_unit = ?' : '') . '
                               WHERE id = ?')
                    ->execute(array_merge([
                        $form['contact'], $pType,
                        $hasOffice ? ($form['department'] !== '' ? $form['department'] : null)
                                   : ($pType === 'Non-teaching' ? $form['office'] : $form['department']),
                        $form['position'] !== '' ? $form['position'] : null,
                        $pType === 'Student' ? $form['id_number'] : ($user['student_id_number'] ?? null),
                        $pType === 'Student' ? ($user['employee_id_number'] ?? null) : $form['id_number'],
                    ], $hasOffice ? [$form['office'] !== '' ? $form['office'] : null] : [], [$userId]));

                $unitForApp = $pType === 'Non-teaching' ? $form['office'] : ($form['department'] !== '' ? $form['department'] : $programOrOffice);
                $hasPType = (bool)$pdo->query("SHOW COLUMNS FROM applications LIKE 'participant_type'")->fetchColumn();
                $ins = $pdo->prepare("
                    INSERT INTO applications
                        (applicant_id, program_id, reason, department, mobility_type, " . ($hasPType ? 'participant_type, ' : '') . "semester, school_year,
                         institution, country, status, created_at, updated_at)
                    VALUES (?, ?, ?, ?, 'Outbound', " . ($hasPType ? '?, ' : '') . "?, ?, ?, ?, 'submitted', NOW(), NOW())
                ");
                $ins->execute(array_merge(
                    [$userId, $programId, $form['reason'], mb_substr($unitForApp, 0, 100)],
                    $hasPType ? [strtolower($pType)] : [],
                    [
                        $form['semester'], $form['school_year'],
                        $info['partner_institution'] !== null ? mb_substr($info['partner_institution'], 0, 150) : null,
                        $info['country_name'] !== null ? mb_substr($info['country_name'], 0, 100) : null,
                    ]
                ));
                $appId = (int)$pdo->lastInsertId();

                $doc = $pdo->prepare("
                    INSERT INTO user_documents (user_id, application_id, requirement_id, file_path, status, uploaded_at)
                    VALUES (?, ?, ?, ?, 'pending', NOW())
                ");
                foreach ($uploads as $reqId => $tmp) {
                    $rel = appDocStorePdf($tmp);
                    $saved[] = $rel;
                    $doc->execute([$userId, $appId, (int)$reqId, $rel]);
                }

                $pdo->commit();
                header('Location: dashboard.php?page=my_application_detail&id=' . $appId . '&submitted=1');
                exit;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                foreach ($saved as $rel) appDocDeleteFile($rel);
                error_log('apply: ' . $e->getMessage());
                $errors[] = 'Could not submit your application. Please try again.';
            }
        }
    }
}

$csrfToken = $_SESSION['csrf_token'] ?? '';
$fmt = static fn($d) => $d ? date('M d, Y', strtotime((string)$d)) : 'TBA';
$canSubmit = !$missingProfile && !$slotsFull;
$defaultYear = (int)date('Y');
?>
<style>
    .apply-page { padding: 32px; background: var(--white); border: 1px solid var(--border-light); border-radius: var(--radius-lg); box-shadow: var(--shadow-card); }
    .apply-page h2 { font-family: var(--font-heading); color: var(--psu-navy); margin-bottom: 6px; }
    .apply-page .lead { color: var(--text-muted); margin-bottom: 20px; }
    .apply-summary { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin-bottom: 28px; }
    .apply-summary div { padding: 12px 14px; background: var(--bg-main); border-radius: var(--radius-sm); }
    .apply-summary small, .apply-field small.label { display: block; text-transform: uppercase; font-size: 0.68rem; color: var(--text-light); font-weight: 700; letter-spacing: .05em; margin-bottom: 4px; }
    .apply-summary strong { color: var(--psu-navy); font-size: .9rem; }
    .apply-section { border: 1px solid var(--border-light); border-radius: var(--radius); padding: 22px; margin-bottom: 20px; }
    .apply-section h3 { font-family: var(--font-heading); font-size: 1.02rem; color: var(--psu-navy); margin: 0 0 4px; }
    .apply-section h3 span { display: inline-flex; width: 24px; height: 24px; border-radius: 50%; background: var(--psu-navy); color: #fff; font-size: .75rem; align-items: center; justify-content: center; margin-right: 8px; }
    .apply-section > p { color: var(--text-muted); font-size: .86rem; margin: 0 0 16px; }
    .apply-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; }
    .apply-field strong { color: var(--psu-navy); font-size: .92rem; overflow-wrap: anywhere; }
    .apply-field.wide { grid-column: 1 / -1; }
    .apply-input label { display: block; font-weight: 700; font-size: .85rem; color: var(--psu-navy); margin-bottom: 6px; }
    .apply-input input[type=text], .apply-input select, .apply-input textarea {
        width: 100%; padding: 11px 13px; border: 1px solid var(--border-light); border-radius: var(--radius-sm);
        font: inherit; font-size: .92rem; background: #fff; color: var(--text-main, #0f172a); box-sizing: border-box; }
    .apply-input textarea { min-height: 130px; resize: vertical; }
    .apply-input .hint { font-size: .78rem; color: var(--text-muted); margin-top: 4px; display: flex; justify-content: space-between; }
    .apply-material { display: flex; justify-content: space-between; align-items: center; gap: 16px; flex-wrap: wrap; padding: 14px 0; border-top: 1px solid var(--border-light); }
    .apply-material:first-of-type { border-top: 0; padding-top: 0; }
    .apply-material strong { color: var(--psu-navy); }
    .apply-material small { display: block; color: var(--text-muted); }
    .apply-material a { font-size: .82rem; font-weight: 700; }
    .apply-certify { display: flex; gap: 10px; align-items: flex-start; font-size: .9rem; margin: 8px 0 4px; }
    .apply-certify input { margin-top: 3px; width: 16px; height: 16px; }
    .apply-actions { display: flex; gap: 12px; margin-top: 20px; flex-wrap: wrap; }
    .btn-apply { padding: 12px 24px; background: var(--psu-navy); color: #fff; border: 1px solid var(--psu-navy); border-radius: var(--radius-sm); font-weight: 700; cursor: pointer; }
    .btn-apply:hover { background: var(--psu-blue); border-color: var(--psu-blue); }
    .btn-apply:disabled { opacity: .5; cursor: not-allowed; }
    .btn-back { padding: 12px 24px; background: var(--white); color: var(--psu-navy); border: 1px solid var(--border-light); border-radius: var(--radius-sm); text-decoration: none; font-weight: 600; }
    .program-alert { padding: 14px 18px; border-radius: var(--radius-sm); margin-bottom: 20px; border: 1px solid; font-size: .9rem; }
    .program-alert ul { margin: 6px 0 0; padding-left: 18px; }
    .program-alert.error { color: #b91c1c; background: #fef2f2; border-color: #fecaca; }
    .program-alert.warning { color: #92400e; background: #fffbeb; border-color: #fde68a; }
    .apply-ptype { border: 0; padding: 0; margin: 0 0 18px; display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 10px; }
    .apply-ptype legend { font-weight: 700; font-size: .85rem; color: var(--psu-navy); margin-bottom: 8px; padding: 0; }
    .apply-ptype-opt { display: flex; gap: 10px; align-items: flex-start; padding: 12px 14px; border: 1.5px solid var(--border-light); border-radius: var(--radius-sm); cursor: pointer; background: #fff; }
    .apply-ptype-opt:has(input:checked) { border-color: var(--psu-navy); background: #f5f7ff; box-shadow: inset 4px 0 0 var(--psu-gold); }
    .apply-ptype-opt input { margin-top: 3px; }
    .apply-ptype-opt strong { display: block; color: var(--psu-navy); font-size: .9rem; }
    .apply-ptype-opt small { color: var(--text-muted); font-size: .78rem; }
    @media (max-width: 800px) { .apply-summary, .apply-grid { grid-template-columns: 1fr 1fr; } }
    @media (max-width: 520px) { .apply-summary, .apply-grid { grid-template-columns: 1fr; } .apply-page { padding: 20px; } }
</style>

<div class="apply-page">
    <a href="?page=available_programs" style="display: inline-flex; gap: 6px; align-items: center; font-size: .85rem; font-weight: 600; margin-bottom: 10px;"><i class="fa-solid fa-arrow-left"></i> Back to Programs</a>
    <h2>Apply to <?= h($info['program_name']) ?></h2>
    <p class="lead">Complete your pre-registration. The Internationalization Office reviews it and notifies you of the decision.</p>

    <div class="apply-summary">
        <div><small>Partner Institution</small><strong><?= h($info['partner_institution'] ?? 'Not specified') ?></strong></div>
        <div><small>Location</small><strong><?= h($info['country_name'] ?? 'TBA') ?></strong></div>
        <div><small>Program Dates</small><strong><?= h($fmt($info['start_date'])) ?> – <?= h($fmt($info['end_date'])) ?></strong></div>
        <div><small>Available Slots</small><strong><?= $info['slots'] ? (int)$info['slots']['left'] . ' of ' . (int)$info['slots']['total'] : 'Not limited' ?></strong></div>
    </div>

    <?php if ($errors): ?>
        <div class="program-alert error" role="alert"><strong>Please fix the following:</strong>
            <ul><?php foreach ($errors as $err): ?><li><?= h($err) ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>
    <?php if ($missingProfile): ?>
        <div class="program-alert warning" role="status">
            Your profile is missing: <strong><?= h(implode(', ', $missingProfile)) ?></strong>.
            <a href="?page=profile&tab=profile">Complete your profile</a> before applying.
        </div>
    <?php elseif ($slotsFull): ?>
        <div class="program-alert warning" role="status">All slots for this program have been filled, so new applications are closed.</div>
    <?php endif; ?>

    <form method="POST" enctype="multipart/form-data" action="?page=apply&program_id=<?= (int)$programId ?>">
        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
        <input type="hidden" name="program_id" value="<?= (int)$programId ?>">

        <section class="apply-section">
            <h3><span>1</span>Personal Details</h3>
            <p>From your profile. <a href="?page=profile&tab=profile">Edit in My Profile</a> if anything is wrong.</p>
            <div class="apply-grid">
                <div class="apply-field"><small class="label">Full Name</small><strong><?= h(trim(($user['first_name'] ?? '') . ' ' . ($user['middle_name'] ?? '') . ' ' . ($user['last_name'] ?? '') . ' ' . ($user['suffix'] ?? ''))) ?></strong></div>
                <div class="apply-field"><small class="label">Institutional Email</small><strong><?= h($user['email'] ?? '') ?></strong></div>
                <div class="apply-field"><small class="label">Personal Email</small><strong><?= h(($user['alternate_email'] ?? '') ?: '—') ?></strong></div>
                <div class="apply-field"><small class="label">Sex</small><strong><?= h(($user['sex'] ?? '') ?: '—') ?></strong></div>
                <div class="apply-field"><small class="label">Date of Birth</small><strong><?= !empty($user['birthdate']) ? h(date('M d, Y', strtotime($user['birthdate']))) : '—' ?></strong></div>
                <div class="apply-input">
                    <label for="contact">Contact Number *</label>
                    <input type="text" id="contact" name="contact" maxlength="20" required value="<?= h($form['contact']) ?>" placeholder="e.g. 0917 123 4567">
                </div>
            </div>
        </section>

        <section class="apply-section">
            <h3><span>2</span>Participant / Representative Information</h3>
            <p>Choose what you are participating as, then check your details. Changes here also update <a href="?page=profile&tab=profile">My Profile</a>.</p>

            <fieldset class="apply-ptype">
                <legend>I am participating as *</legend>
                <?php foreach ($openGroups as $gKey => $gLabel): ?>
                    <label class="apply-ptype-opt">
                        <input type="radio" name="participant_type" value="<?= h($gKey) ?>" required <?= $form['participant_type'] === $gKey ? 'checked' : '' ?>>
                        <span><strong><?= h($gLabel) ?></strong>
                            <small><?= $gKey === 'Student' ? 'Student participant or representative' : ($gKey === 'Faculty' ? 'Teaching personnel participant or representative' : 'Non-teaching personnel participant or representative') ?></small></span>
                    </label>
                <?php endforeach; ?>
            </fieldset>

            <div class="apply-grid">
                <div class="apply-field"><small class="label">Campus</small><strong><?= h($campusName ?: '—') ?></strong></div>
                <?php if (!empty($user['program'])): ?>
                    <div class="apply-field"><small class="label">Program</small><strong><?= h($user['program']) ?></strong></div>
                <?php endif; ?>
                <?php if ($isStudent && !empty($user['year_level'])): ?>
                    <div class="apply-field"><small class="label">Year Level</small><strong><?= h($user['year_level']) ?></strong></div>
                <?php elseif ($isFaculty && !empty($user['faculty_rank'])): ?>
                    <div class="apply-field"><small class="label">Academic Rank</small><strong><?= h($user['faculty_rank']) ?></strong></div>
                <?php endif; ?>
                <div class="apply-input">
                    <label for="id_number" id="idNumberLabel">ID Number *</label>
                    <input type="text" id="id_number" name="id_number" maxlength="30" required value="<?= h($form['id_number']) ?>">
                </div>
                <div class="apply-input">
                    <label for="department">Department</label>
                    <input type="text" id="department" name="department" maxlength="150" value="<?= h($form['department']) ?>" placeholder="e.g. College of Engineering">
                </div>
                <div class="apply-input">
                    <label for="office">Office / Unit</label>
                    <input type="text" id="office" name="office" maxlength="150" value="<?= h($form['office']) ?>" placeholder="e.g. Registrar's Office">
                </div>
                <div class="apply-input">
                    <label for="position">Position / Role</label>
                    <input type="text" id="position" name="position" maxlength="150" value="<?= h($form['position']) ?>" placeholder="e.g. Instructor I, Class President">
                </div>
            </div>
        </section>

        <section class="apply-section">
            <h3><span>3</span>Application Details</h3>
            <p>Tell us when you plan to go and why you are applying.</p>
            <div class="apply-grid">
                <div class="apply-input">
                    <label for="semester">Term *</label>
                    <select id="semester" name="semester" required>
                        <option value="">Select term</option>
                        <?php foreach ($termOptions as $t): ?>
                            <option value="<?= h($t) ?>" <?= $form['semester'] === $t ? 'selected' : '' ?>><?= h($t) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="apply-input">
                    <label for="school_year">School Year *</label>
                    <input type="text" id="school_year" name="school_year" required pattern="\d{4}-\d{4}" maxlength="9"
                           placeholder="<?= $defaultYear ?>-<?= $defaultYear + 1 ?>" value="<?= h($form['school_year']) ?>">
                </div>
                <div class="apply-input apply-field wide">
                    <label for="reason">Statement of Purpose *</label>
                    <textarea id="reason" name="reason" required minlength="30" maxlength="500"
                              placeholder="Why do you want to join this program, and what do you hope to gain?"><?= h($form['reason']) ?></textarea>
                    <div class="hint"><span>30 to 500 characters.</span><span id="reasonCount"><?= mb_strlen($form['reason']) ?> / 500</span></div>
                </div>
            </div>
        </section>

        <?php if ($materials): ?>
        <section class="apply-section">
            <h3><span>4</span>Initial Application Materials</h3>
            <p>This program asks for these with your application. PDF only, up to 5 MB each. Where a template is provided, download it, complete and sign it, then upload the completed copy.</p>
            <?php foreach ($materials as $m): ?>
                <div class="apply-material">
                    <div>
                        <strong><?= h($m['requirement_name']) ?><?= $m['is_required'] ? ' *' : ' (optional)' ?></strong>
                        <?php if ($m['description'] !== ''): ?><small><?= h($m['description']) ?></small><?php endif; ?>
                        <?php if (!empty($m['template_path'])): ?>
                            <a href="?page=apply&program_id=<?= (int)$programId ?>&download_type=application_template&id=<?= (int)$m['id'] ?>"><i class="fa-solid fa-download"></i> Download template</a>
                        <?php endif; ?>
                    </div>
                    <div class="apply-input">
                        <input type="file" name="material[<?= (int)$m['id'] ?>]" accept="application/pdf,.pdf" <?= $m['is_required'] ? 'required' : '' ?> aria-label="<?= h($m['requirement_name']) ?>">
                    </div>
                </div>
            <?php endforeach; ?>
        </section>
        <?php endif; ?>

        <?php $laterReqs = array_filter($info['requirements'], static fn($r) => !$r['submit_with_application']); ?>
        <?php if ($laterReqs): ?>
            <p style="color: var(--text-muted); font-size: .85rem;">
                <i class="fa-solid fa-circle-info"></i> After approval you will also upload:
                <?= h(implode(', ', array_map(static fn($r) => $r['requirement_name'], $laterReqs))) ?>.
            </p>
        <?php endif; ?>

        <label class="apply-certify">
            <input type="checkbox" name="certify" required>
            <span>I certify that the information above is true and correct.</span>
        </label>

        <div class="apply-actions">
            <a class="btn-back" href="?page=available_programs">Cancel</a>
            <button type="submit" name="submit_application" class="btn-apply" <?= $canSubmit ? '' : 'disabled' ?>>Submit Application</button>
        </div>
    </form>
</div>
<script>
    (function () {
        var r = document.getElementById('reason'), c = document.getElementById('reasonCount');
        if (r && c) r.addEventListener('input', function () { c.textContent = r.value.length + ' / 500'; });

        // Which typed details are required depends on what the applicant participates as.
        function req(id, label, on) {
            var el = document.getElementById(id);
            el.required = on;
            el.labels[0].textContent = label + (on ? ' *' : ' (optional)');
        }
        function syncType() {
            var t = (document.querySelector('input[name=participant_type]:checked') || {}).value || '';
            req('id_number', t === 'Student' ? 'Student ID Number' : 'Employee ID Number', true);
            req('department', 'Department', t !== 'Non-teaching');
            req('office', 'Office / Unit', t === 'Non-teaching');
            req('position', 'Position / Role', t !== 'Student');
        }
        document.querySelectorAll('input[name=participant_type]').forEach(function (r) { r.addEventListener('change', syncType); });
        syncType();
    })();
</script>
