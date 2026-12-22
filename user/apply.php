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

/* ---------- Program dates: automatic term / school year, and date checks ----------
   PSU calendar: 1st Semester Aug–Dec, 2nd Semester Jan–May, Midyear / Summer Jun–Jul.
   A school year runs from August to July (e.g. 2026-2027). */
$apDay = static function ($v): string {
    $v = trim((string)$v);
    if ($v === '' || strpos($v, '0000-00-00') === 0) return '';
    $ts = strtotime($v);
    return $ts ? date('Y-m-d', $ts) : '';
};
$apNice  = static fn(string $d): string => $d !== '' ? date('M d, Y', strtotime($d)) : '';
$termOf  = static function (string $d): string {
    $m = (int)date('n', strtotime($d));
    return $m >= 8 ? '1st Semester' : ($m <= 5 ? '2nd Semester' : 'Midyear / Summer');
};
$syOf    = static function (string $d): string {
    $y = (int)date('Y', strtotime($d));
    return (int)date('n', strtotime($d)) >= 8 ? $y . '-' . ($y + 1) : ($y - 1) . '-' . $y;
};

// loadEligibleProgram() may not select every date column: read any that are missing from the programs table.
if (!array_key_exists('application_end_date', $program) || !array_key_exists('application_start_date', $program) || !array_key_exists('status', $program)) {
    try {
        $st = $pdo->prepare('SELECT status, start_date, end_date, application_start_date, application_end_date FROM programs WHERE id = ? LIMIT 1');
        $st->execute([$programId]);
        $program += (array)($st->fetch(PDO::FETCH_ASSOC) ?: []);
    } catch (PDOException $e) {
        error_log('apply: program dates: ' . $e->getMessage());
    }
}

$progStart = $apDay($info['start_date'] ?? ($program['start_date'] ?? ''));
$progEnd   = $apDay($info['end_date'] ?? ($program['end_date'] ?? ''));
$appStart  = $apDay($program['application_start_date'] ?? '');
$appEnd    = $apDay($program['application_end_date'] ?? '');
$today     = date('Y-m-d');

// Terms and school years the program actually runs in (empty = no dates, anything goes).
$allowedTerms = [];
$allowedYears = [];
if ($progStart !== '') {
    $last = $progEnd !== '' && $progEnd >= $progStart ? $progEnd : $progStart;
    for ($d = date('Y-m-01', strtotime($progStart)); $d <= $last; $d = date('Y-m-01', strtotime($d . ' +1 month'))) {
        $allowedTerms[$termOf($d)] = true;
        $allowedYears[$syOf($d)]   = true;
    }
    $allowedTerms[$termOf($last)] = true;
    $allowedYears[$syOf($last)]   = true;
    // Eight months or longer can be taken as a full academic year
    if ($progEnd !== '' && (strtotime($progEnd) - strtotime($progStart)) >= 240 * 86400) {
        $allowedTerms['Full Academic Year'] = true;
    }
}
$suggestTerm = $progStart !== '' ? (isset($allowedTerms['Full Academic Year']) ? 'Full Academic Year' : $termOf($progStart)) : '';
$suggestYear = $progStart !== '' ? $syOf($progStart) : '';

// Is the application period open today? (same rules as the Apply to a Program page)
$windowProblem = '';
if (!in_array((string)($program['status'] ?? 'Active'), ['Active', 'Upcoming'], true)) {
    $windowProblem = 'This program is not currently accepting applications.';
} elseif ($progEnd !== '' && $today > $progEnd) {
    $windowProblem = 'This program ended on ' . $apNice($progEnd) . '.';
} elseif ($appStart !== '' && $appEnd !== '' && $appEnd < $appStart) {
    $windowProblem = 'The application period for this program is set incorrectly. Please contact the Internationalization Office.';
} elseif ($appStart !== '' && $today < $appStart) {
    $windowProblem = 'Applications for this program open on ' . $apNice($appStart) . '.';
} elseif ($appEnd !== '' && $today > $appEnd) {
    $windowProblem = 'Applications for this program closed on ' . $apNice($appEnd) . '.';
} elseif ($appEnd === '' && $progStart !== '' && $today >= $progStart) {
    $windowProblem = 'This program already started on ' . $apNice($progStart) . ', so applications are closed.';
}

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
    'semester'         => $suggestTerm,   // filled in automatically from the program dates
    'school_year'      => $suggestYear,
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
        } elseif ($allowedYears && !isset($allowedYears[$form['school_year']])) {
            $errors[] = 'The school year must match the program dates (' . $apNice($progStart) . ($progEnd !== '' ? ' – ' . $apNice($progEnd) : '')
                      . '): ' . implode(' or ', array_keys($allowedYears)) . '.';
        }
        if ($allowedTerms && in_array($form['semester'], $termOptions, true) && !isset($allowedTerms[$form['semester']])) {
            $errors[] = 'The term must match the program dates (' . $apNice($progStart) . ($progEnd !== '' ? ' – ' . $apNice($progEnd) : '')
                      . '): ' . implode(' or ', array_keys($allowedTerms)) . '.';
        }
        if ($windowProblem !== '') {
            $errors[] = $windowProblem;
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
$canSubmit = !$missingProfile && !$slotsFull && $windowProblem === '';
$defaultYear = (int)date('Y');
?>
<style>
    /* Apply form. Colours follow the sign-in page, sidebar and dashboard:
       navy #0c1f4a to PSU blue #1d3f93, gold #f0b429. Scoped under .apply-page. */
    .apply-page {
        --ap-navy: #0c1f4a; --ap-mid: #12296b; --ap-blue: #1d3f93;
        --ap-gold: #f0b429; --ap-gold-light: #f6cf6b; --ap-gold-deep: #b98512;
        --ap-tint: #f3f6fc; --ap-line: var(--border-light, #e2e8f0); --ap-muted: var(--text-muted, #475569);
        background: var(--white); border: 1px solid var(--ap-line); border-radius: var(--radius-lg, 20px);
        box-shadow: var(--shadow-card); overflow: hidden;
    }

    /* ---------- Header banner ---------- */
    .apply-page .apply-hero {
        position: relative; overflow: hidden; padding: 26px 32px 34px; color: #fff;
        background:
            radial-gradient(520px 300px at 100% 0%, rgba(240, 180, 41, .18), transparent 60%),
            radial-gradient(480px 380px at 0% 100%, rgba(29, 63, 147, .6), transparent 70%),
            linear-gradient(160deg, var(--ap-navy) 0%, var(--ap-mid) 55%, var(--ap-blue) 120%);
    }
    .apply-page .apply-hero::after { content: ""; position: absolute; left: 0; right: 0; bottom: 0; height: 5px; background: linear-gradient(90deg, var(--ap-gold), var(--ap-gold-deep)); }
    .apply-page .apply-back {
        display: inline-flex; align-items: center; gap: 8px; margin-bottom: 18px; padding: 7px 14px; border-radius: 999px;
        background: rgba(255, 255, 255, .1); border: 1px solid rgba(255, 255, 255, .2); color: #fff; font-size: .82rem; font-weight: 600; text-decoration: none;
        transition: background .2s;
    }
    .apply-page .apply-back:hover { background: rgba(255, 255, 255, .2); color: #fff; }
    .apply-page .apply-eyebrow {
        display: inline-flex; align-items: center; gap: 8px; margin: 0 0 12px 10px; padding: 6px 14px; border-radius: 999px;
        background: var(--ap-gold); color: var(--ap-navy); font-size: .72rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase;
        box-shadow: 0 8px 20px -8px rgba(240, 180, 41, .7);
    }
    .apply-page h2 { margin: 0 0 8px; color: #fff; font-family: var(--font-heading); font-size: clamp(1.5rem, 2.6vw, 2rem); font-weight: 800; letter-spacing: -.02em; }
    .apply-page h2 em { font-style: normal; color: var(--ap-gold); }
    .apply-page .lead { margin: 0; max-width: 64ch; color: rgba(255, 255, 255, .82); line-height: 1.6; }

    /* Program facts as glass tiles */
    .apply-summary { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; margin-top: 20px; }
    .apply-summary div {
        display: flex; align-items: center; gap: 10px; padding: 10px 12px; border-radius: 12px;
        background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .18); backdrop-filter: blur(8px);
    }
    .apply-summary div > i { width: 30px; height: 30px; flex: 0 0 30px; display: inline-grid; place-items: center; border-radius: 50%; background: rgba(240, 180, 41, .16); color: var(--ap-gold); font-size: .8rem; }
    .apply-summary small { display: block; margin-bottom: 2px; font-size: .64rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: rgba(255, 255, 255, .7); }
    .apply-summary strong { display: block; color: #fff; font-size: .88rem; overflow-wrap: anywhere; }
    .apply-summary .is-full strong { color: #fecaca; }

    .apply-body { padding: 24px 28px 28px; }

    /* ---------- Alerts ---------- */
    .apply-page .program-alert { display: block; padding: 14px 18px; border-radius: 12px; margin-bottom: 20px; border: 1px solid; border-left-width: 4px; font-size: .9rem; font-weight: 500; }
    .apply-page .program-alert ul { margin: 6px 0 0; padding-left: 18px; display: grid; gap: 2px; }
    .apply-page .program-alert.error   { color: #b91c1c; background: #fef2f2; border-color: #fecaca; border-left-color: #dc2626; }
    .apply-page .program-alert.warning { color: #92400e; background: #fffbeb; border-color: #fde68a; border-left-color: #f59e0b; }
    .apply-page .program-alert a { color: inherit; font-weight: 700; text-decoration: underline; }

    /* ---------- Sections ---------- */
    .apply-section { border: 1px solid var(--ap-line); border-radius: 16px; padding: 22px 24px; margin-bottom: 18px; background: #fff;
        box-shadow: 0 1px 2px rgba(12, 31, 74, .04), 0 12px 28px -22px rgba(12, 31, 74, .3); transition: border-color .2s; }
    .apply-section:focus-within { border-color: #c9d6f2; }
    .apply-section h3 { display: flex; align-items: center; gap: 10px; font-family: var(--font-heading); font-size: 1.05rem; font-weight: 800; color: var(--ap-navy); margin: 0 0 6px; }
    .apply-section h3 span {
        width: 30px; height: 30px; flex: 0 0 30px; display: inline-grid; place-items: center; margin: 0; border-radius: 50%;
        background: linear-gradient(135deg, var(--ap-navy), var(--ap-blue)); color: var(--ap-gold); font-size: .82rem; font-weight: 800;
        box-shadow: 0 8px 18px -8px rgba(12, 31, 74, .6);
    }
    .apply-section > p { color: var(--ap-muted); font-size: .86rem; margin: 0 0 16px 40px; }
    .apply-section a { color: var(--ap-blue); font-weight: 700; }

    .apply-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px 14px; }
    /* Read-only profile facts */
    .apply-field:not(.apply-input) { padding: 10px 12px; border-radius: 10px; background: var(--ap-tint); border-left: 3px solid var(--ap-gold); }
    .apply-field small.label { display: block; margin-bottom: 3px; text-transform: uppercase; font-size: .64rem; color: var(--ap-muted); font-weight: 800; letter-spacing: .08em; }
    .apply-field strong { color: var(--ap-navy); font-size: .92rem; overflow-wrap: anywhere; }
    .apply-field.wide { grid-column: 1 / -1; }

    /* Inputs */
    .apply-input label { display: block; font-weight: 700; font-size: .84rem; color: var(--ap-navy); margin-bottom: 6px; }
    .apply-input input[type=text], .apply-input select, .apply-input textarea {
        width: 100%; padding: 11px 13px; border: 1.5px solid var(--ap-line); border-radius: 10px;
        font: inherit; font-size: .92rem; background: #fff; color: var(--text-main, #0f172a); box-sizing: border-box;
        transition: border-color .2s, box-shadow .2s;
    }
    .apply-input input[type=text]::placeholder, .apply-input textarea::placeholder { color: #94a3b8; }
    .apply-input input[type=text]:focus, .apply-input select:focus, .apply-input textarea:focus {
        outline: none; border-color: var(--ap-blue); box-shadow: 0 0 0 4px rgba(29, 63, 147, .12);
    }
    .apply-input input:user-invalid, .apply-input select:user-invalid, .apply-input textarea:user-invalid { border-color: #dc2626; }
    .apply-input textarea { min-height: 140px; resize: vertical; line-height: 1.6; }
    .apply-input .hint { font-size: .78rem; color: var(--ap-muted); margin-top: 6px; display: flex; justify-content: space-between; gap: 12px; }
    #reasonCount { font-weight: 700; font-variant-numeric: tabular-nums; }
    #reasonCount.is-short { color: #b45309; }
    #reasonCount.is-ok { color: #047857; }

    /* Participant type cards */
    .apply-ptype { border: 0; padding: 0; margin: 0 0 18px; display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 10px; }
    .apply-ptype legend { font-weight: 700; font-size: .84rem; color: var(--ap-navy); margin-bottom: 8px; padding: 0; }
    .apply-ptype-opt {
        display: flex; gap: 10px; align-items: flex-start; padding: 12px 14px; border: 1.5px solid var(--ap-line); border-radius: 12px; cursor: pointer; background: #fff;
        transition: border-color .2s, background .2s;
    }
    .apply-ptype-opt:hover { border-color: #c9d6f2; }
    .apply-ptype-opt:has(input:checked) { border-color: var(--ap-blue); background: #eef2fb; box-shadow: inset 4px 0 0 var(--ap-gold); }
    .apply-ptype-opt:has(input:focus-visible) { outline: 3px solid var(--ap-gold); outline-offset: 2px; }
    .apply-ptype-opt input { margin-top: 3px; accent-color: var(--ap-blue); }
    .apply-ptype-opt strong { display: block; color: var(--ap-navy); font-size: .9rem; }
    .apply-ptype-opt small { color: var(--ap-muted); font-size: .78rem; }

    /* Initial materials: each one a tile with a file picker */
    .apply-material {
        display: flex; justify-content: space-between; align-items: center; gap: 16px; flex-wrap: wrap;
        padding: 14px 16px; margin-top: 10px; border-radius: 12px; background: var(--ap-tint); border: 1px dashed #c9d6f2;
    }
    .apply-section > .apply-material:first-of-type { margin-top: 0; }
    .apply-material strong { color: var(--ap-navy); }
    .apply-material small { display: block; margin-top: 2px; color: var(--ap-muted); font-size: .82rem; }
    .apply-material a {
        display: inline-flex; align-items: center; gap: 6px; margin-top: 8px; padding: 4px 11px; border-radius: 999px;
        background: #eef2fb; border: 1px solid #c9d6f2; color: var(--ap-blue); font-size: .78rem; font-weight: 700; text-decoration: none;
    }
    .apply-material a:hover { background: var(--ap-blue); color: #fff; }
    .apply-material input[type=file] { font: inherit; font-size: .82rem; color: var(--ap-muted); max-width: 100%; }
    .apply-material input[type=file]::file-selector-button {
        margin-right: 10px; padding: 9px 16px; border: 0; border-radius: 10px; cursor: pointer;
        background: linear-gradient(135deg, var(--ap-navy), var(--ap-blue)); color: #fff; font: 700 .82rem var(--font-heading);
    }

    .apply-later { display: flex; gap: 10px; align-items: flex-start; margin: 4px 0 16px; padding: 12px 14px; border-radius: 12px;
        background: #eef2fb; border-left: 4px solid var(--ap-blue); color: var(--ap-navy); font-size: .86rem; line-height: 1.55; }
    .apply-later i { margin-top: 3px; color: var(--ap-blue); }

    /* ---------- Certify + actions ---------- */
    .apply-certify { display: flex; gap: 12px; align-items: flex-start; margin: 8px 0 4px; padding: 14px 16px; border-radius: 12px;
        background: #fffbeb; border: 1px solid #fde68a; font-size: .9rem; color: var(--ap-navy); cursor: pointer; }
    .apply-certify input { margin-top: 2px; width: 18px; height: 18px; accent-color: var(--ap-blue); flex-shrink: 0; }
    .apply-actions { display: flex; justify-content: flex-end; gap: 12px; margin-top: 20px; flex-wrap: wrap; padding-top: 18px; border-top: 1px solid var(--ap-line); }
    .btn-apply {
        display: inline-flex; align-items: center; gap: 10px; padding: 13px 26px; border: 0; border-radius: 10px; cursor: pointer;
        background: linear-gradient(135deg, var(--ap-navy), var(--ap-blue)); color: #fff; font: 700 .95rem var(--font-heading);
        box-shadow: 0 12px 26px -12px rgba(12, 31, 74, .8); transition: transform .2s, box-shadow .2s;
    }
    .btn-apply i { color: var(--ap-gold); }
    .btn-apply:hover:not(:disabled) { transform: translateY(-1px); box-shadow: 0 16px 30px -12px rgba(12, 31, 74, .85); }
    .btn-apply:disabled { opacity: .5; cursor: not-allowed; box-shadow: none; }
    .btn-back { display: inline-flex; align-items: center; padding: 13px 24px; background: #fff; color: var(--ap-navy); border: 1.5px solid var(--ap-line);
        border-radius: 10px; text-decoration: none; font-weight: 700; transition: border-color .2s; }
    .btn-back:hover { border-color: var(--ap-navy); }
    .apply-page a:focus-visible, .btn-apply:focus-visible { outline: 3px solid var(--ap-gold); outline-offset: 2px; }

    @media (max-width: 900px) { .apply-summary { grid-template-columns: 1fr 1fr; } .apply-grid { grid-template-columns: 1fr 1fr; } }
    @media (max-width: 560px) {
        .apply-page .apply-hero { padding: 20px 20px 26px; }
        .apply-body { padding: 18px 16px 22px; }
        .apply-summary, .apply-grid { grid-template-columns: 1fr; }
        .apply-section { padding: 18px 16px; }
        .apply-section > p { margin-left: 0; }
        .apply-actions { flex-direction: column-reverse; }
        .btn-apply, .btn-back { width: 100%; justify-content: center; }
    }
    @media (prefers-reduced-motion: reduce) { .btn-apply, .apply-input input, .apply-ptype-opt { transition: none; } .btn-apply:hover:not(:disabled) { transform: none; } }

    /* ---------- Same blue as the public website and sign-in pages (#2f62c9 → #1d3f93) ---------- */
    .apply-page .apply-hero {
        background:
            radial-gradient(520px 300px at 100% 0%, rgba(240, 180, 41, .26), transparent 60%),
            radial-gradient(480px 380px at 0% 100%, rgba(90, 140, 230, .38), transparent 70%),
            linear-gradient(160deg, #2f62c9 0%, #1d3f93 100%);
    }
    .apply-page .apply-hero::after { background: linear-gradient(90deg, var(--ap-gold), var(--ap-gold-light)); }
    .apply-page .apply-hero::before { content: ""; position: absolute; right: -50px; top: -80px; width: 240px; height: 240px; border-radius: 50%; border: 34px solid rgba(255, 255, 255, .07); pointer-events: none; }
    .apply-page h2 em { background: linear-gradient(transparent 70%, rgba(240, 180, 41, .3) 70%, rgba(240, 180, 41, .3) 92%, transparent 92%); padding: 0 4px; }
    .apply-summary div { background: rgba(255, 255, 255, .12); border-color: rgba(255, 255, 255, .24); }
    .apply-summary div > i { background: var(--ap-gold); color: var(--ap-navy); }
    .apply-section h3 span { background: linear-gradient(160deg, #2f62c9, #1d3f93); }
    .apply-section { border-color: #d3ddef; border-radius: 18px; }
    .apply-input input[type=text], .apply-input select, .apply-input textarea { background: #f7f9fc; border-color: #d3ddef; border-radius: 12px; }
    .apply-input input[type=text]:focus, .apply-input select:focus, .apply-input textarea:focus { background: #fff; box-shadow: 0 0 0 4px rgba(29, 63, 147, .14); }
    .apply-input .hint.ap-auto { color: #1d3f93; font-weight: 600; }
    .apply-input .hint.ap-auto i { color: var(--ap-gold-deep); margin-right: 4px; }
    .apply-ptype-opt:has(input:checked) { background: #eef3fb; }
    .apply-material input[type=file]::file-selector-button { background: linear-gradient(180deg, #2f62c9, #1d3f93); border-radius: 999px; }
    .btn-apply { position: relative; overflow: hidden; border-radius: 999px; background: linear-gradient(180deg, #2f62c9, #1d3f93); border-bottom: 3px solid var(--ap-gold); }
    .btn-apply:hover:not(:disabled) { background: linear-gradient(180deg, #2755b5, #17306b); }
    .btn-apply::after { content: ""; position: absolute; top: 0; bottom: 0; left: -60%; width: 40%; transform: skewX(-20deg);
        background: linear-gradient(90deg, transparent, rgba(255, 255, 255, .45), transparent); transition: left .6s ease; pointer-events: none; }
    .btn-apply:hover:not(:disabled)::after { left: 120%; }
    .btn-back { border-radius: 999px; border: 1.5px dashed #b9c6df; color: #1d3f93; }
    .btn-back:hover { background: #1d3f93; border-style: solid; border-color: #1d3f93; color: #fff; }
    .apply-page .apply-back { border-radius: 999px; }
/* ===== Clean style (same as Program Details, Documents and Mobility & Travel) =====
       White header, light icon tiles, solid blue buttons; no glow, shine or gold strips. */
    html body .apply-page .apply-hero { background: #fff; color: #0c1f4a; padding: 22px 28px 24px; border-bottom: 1px solid #edf1f7; }
    html body .apply-page .apply-hero::before, html body .apply-page .apply-hero::after { display: none; }
    html body .apply-page .apply-back { background: none; border: 0; padding: 0; margin-bottom: 10px; color: #1d3f93; font-weight: 700; }
    html body .apply-page .apply-back:hover { background: none; color: #2f62c9; text-decoration: underline; }
    html body .apply-page h2 { color: #0c1f4a; }
    html body .apply-page h2 em { color: #1d3f93; background: none; padding: 0; }
    html body .apply-page .lead { color: #64748b; }
    html body .apply-page .apply-summary div { background: #f8fafd; border: 1px solid #e3e9f3; backdrop-filter: none; }
    html body .apply-page .apply-summary div > i { background: #eef3fb; color: #1d3f93; }
    html body .apply-page .apply-summary small { color: #64748b; }
    html body .apply-page .apply-summary strong { color: #0c1f4a; }
    html body .apply-page .apply-summary .is-full strong { color: #b91c1c; }
    html body .apply-field:not(.apply-input) { background: #f8fafd; border: 1px solid #edf1f7; border-left: 1px solid #edf1f7; }
    html body .apply-section h3 span { background: #eef3fb; color: #1d3f93; }
    html body .btn-apply { background: #1d3f93; border-bottom: 0; border-radius: 10px; box-shadow: none; }
    html body .btn-apply:hover:not(:disabled) { background: #2f62c9; }
    html body .btn-apply::after { display: none; }
    html body .apply-material input[type=file]::file-selector-button { background: #1d3f93; border-radius: 8px; }
</style>

<div class="apply-page">
  <div class="apply-hero">
    <a href="?page=available_programs" class="apply-back"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to Programs</a>
    <h2>Apply to <em><?= h($info['program_name']) ?></em></h2>
    <p class="lead">Complete your pre-registration. The Internationalization Office reviews it and notifies you of the decision.</p>

    <div class="apply-summary">
        <div><i class="fa-solid fa-building-columns" aria-hidden="true"></i><span><small>Partner Institution</small><strong><?= h($info['partner_institution'] ?? 'Not specified') ?></strong></span></div>
        <div><i class="fa-solid fa-location-dot" aria-hidden="true"></i><span><small>Location</small><strong><?= h($info['country_name'] ?? 'TBA') ?></strong></span></div>
        <div><i class="fa-regular fa-calendar" aria-hidden="true"></i><span><small>Program Dates</small><strong><?= h($fmt($info['start_date'])) ?> – <?= h($fmt($info['end_date'])) ?></strong></span></div>
        <div class="<?= $slotsFull ? 'is-full' : '' ?>"><i class="fa-solid fa-chair" aria-hidden="true"></i><span><small>Available Slots</small><strong><?= $info['slots'] ? (int)$info['slots']['left'] . ' of ' . (int)$info['slots']['total'] : 'Not limited' ?></strong></span></div>
    </div>
  </div>

  <div class="apply-body">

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
    <?php elseif ($windowProblem !== ''): ?>
        <div class="program-alert warning" role="status"><?= h($windowProblem) ?></div>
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
                    <?php if ($allowedTerms): ?><div class="hint ap-auto"><span><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> Filled in from the program dates. Allowed: <?= h(implode(', ', array_keys($allowedTerms))) ?></span></div><?php endif; ?>
                </div>
                <div class="apply-input">
                    <label for="school_year">School Year *</label>
                    <input type="text" id="school_year" name="school_year" required pattern="\d{4}-\d{4}" maxlength="9"
                           placeholder="<?= $defaultYear ?>-<?= $defaultYear + 1 ?>" value="<?= h($form['school_year']) ?>">
                    <?php if ($allowedYears): ?><div class="hint ap-auto"><span><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> Allowed: <?= h(implode(', ', array_keys($allowedYears))) ?></span></div><?php endif; ?>
                </div>
                <?php if ($appEnd !== ''): ?>
                <div class="apply-field"><small class="label">Application deadline</small><strong><?= h($apNice($appEnd)) ?></strong></div>
                <?php endif; ?>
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
            <p class="apply-later">
                <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                <span><strong>After approval</strong> you will also upload:
                <?= h(implode(', ', array_map(static fn($r) => $r['requirement_name'], $laterReqs))) ?>.</span>
            </p>
        <?php endif; ?>

        <label class="apply-certify">
            <input type="checkbox" name="certify" required>
            <span>I certify that the information above is true and correct.</span>
        </label>

        <div class="apply-actions">
            <a class="btn-back" href="?page=available_programs">Cancel</a>
            <button type="submit" name="submit_application" class="btn-apply" <?= $canSubmit ? '' : 'disabled' ?>>
                Submit Application <i class="fa-solid fa-paper-plane" aria-hidden="true"></i>
            </button>
        </div>
    </form>
  </div>
</div>
<script>
    (function () {
        var r = document.getElementById('reason'), c = document.getElementById('reasonCount');
        // Character counter turns amber below 30 and green once the length is valid
        function count() {
            var n = r.value.length;
            c.textContent = n + ' / 500';
            c.classList.toggle('is-short', n > 0 && n < 30);
            c.classList.toggle('is-ok', n >= 30 && n <= 500);
        }
        if (r && c) { r.addEventListener('input', count); count(); }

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