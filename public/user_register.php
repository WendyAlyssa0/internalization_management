<?php
require_once __DIR__ . '/../config/session.php';
portalSession('user');   // staff and applicants have separate logins in the same browser
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/participant_profile.php';
require_once __DIR__ . '/../config/account_help.php'; // "Need help?" line
require_once __DIR__ . '/../config/registration.php';
require_once __DIR__ . '/../config/email_verification.php'; // Require Email Verification toggle

$pdo = db();

/* Admin > General Settings > Allow Applicant Registration (config/registration.php) */
$registrationOpen = registration_open();

function e($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function post_str(string $key): string {
    $v = $_POST[$key] ?? '';
    return is_string($v) ? trim($v) : '';
}

/* ==================================================================
 * DUPLICATE ACCOUNTS (Sir Kim #10)
 * One account per person: the same email (as login or personal email), the same
 * student / employee number (dashes and spaces ignored: 21-UR-0001 = 21UR0001), or the
 * same name with the same date of birth means the person is already registered.
 * ================================================================== */
function reg_norm_id(string $id): string {
    return strtoupper(preg_replace('/[\s-]+/', '', $id));
}
function reg_email_taken(PDO $pdo, string $email): bool {
    if ($email === '') return false;
    $st = $pdo->prepare("SELECT 1 FROM users WHERE LOWER(TRIM(email)) = ? OR LOWER(TRIM(COALESCE(alternate_email, ''))) = ? LIMIT 1");
    $st->execute([strtolower($email), strtolower($email)]);
    return (bool)$st->fetchColumn();
}
function reg_id_taken(PDO $pdo, string $id): bool {
    $id = reg_norm_id($id);
    if ($id === '') return false;
    $st = $pdo->prepare("SELECT 1 FROM users
        WHERE REPLACE(REPLACE(UPPER(TRIM(COALESCE(student_id_number, ''))), '-', ''), ' ', '') = ?
           OR REPLACE(REPLACE(UPPER(TRIM(COALESCE(employee_id_number, ''))), '-', ''), ' ', '') = ? LIMIT 1");
    $st->execute([$id, $id]);
    return (bool)$st->fetchColumn();
}
function reg_person_taken(PDO $pdo, string $first, string $last, string $dob): bool {
    if ($first === '' || $last === '' || $dob === '') return false;
    $st = $pdo->prepare("SELECT 1 FROM users
        WHERE LOWER(TRIM(first_name)) = ? AND LOWER(TRIM(last_name)) = ? AND birthdate = ? LIMIT 1");
    $st->execute([mb_strtolower(trim($first)), mb_strtolower(trim($last)), $dob]);
    return (bool)$st->fetchColumn();
}

/* Live check while the form is filled in (so the applicant learns at step 1-3, not after step 4).
   Answers only taken / not taken, and is limited per session. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'check_duplicate') {
    header('Content-Type: application/json; charset=utf-8');
    $now = time();
    $_SESSION['reg_checks'] = array_values(array_filter($_SESSION['reg_checks'] ?? [], static fn($t) => $t > $now - 600));
    if (count($_SESSION['reg_checks']) >= 40 || !registration_open()) {
        echo json_encode(['ok' => false]);
        exit;
    }
    $_SESSION['reg_checks'][] = $now;
    $field = (string)($_POST['field'] ?? '');
    $taken = false;
    try {
        if ($field === 'email') {
            $v = strtolower(post_str('value'));
            $taken = filter_var($v, FILTER_VALIDATE_EMAIL) ? reg_email_taken($pdo, $v) : false;
        } elseif ($field === 'id') {
            $taken = reg_id_taken($pdo, post_str('value'));
        } elseif ($field === 'person') {
            $d = DateTime::createFromFormat('!Y-m-d', post_str('dob'));
            $taken = $d ? reg_person_taken($pdo, post_str('first'), post_str('last'), $d->format('Y-m-d')) : false;
        }
        echo json_encode(['ok' => true, 'taken' => $taken]);
    } catch (Throwable $ex) {
        error_log('register duplicate check: ' . $ex->getMessage());
        echo json_encode(['ok' => false]);
    }
    exit;
}

$accountTypes = participant_types();
$typeIcons = [
    'Student' => '<path d="M22 10 12 5 2 10l10 5 10-5z"/><path d="M6 12v5c3 2 9 2 12 0v-5"/>',
    'Faculty' => '<path d="M3 4h18M4 4v10h16V4M12 14v4M8 21l4-3 4 3"/>',
    'Non-teaching' => '<rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/>',
];
$yearLevels   = psu_year_levels();
$facultyRanks = psu_faculty_ranks();

// Campus-first selection: campuses and the degree programs each one offers.
$campuses = [];
$programsByCampus = [];
$setupError = '';
try {
    $campuses = psu_active_campuses($pdo);
    $programsByCampus = psu_programs_by_campus($pdo);
} catch (PDOException $ex) {
    error_log('register: campus lookup failed: ' . $ex->getMessage());
    $setupError = 'Registration is temporarily unavailable (campus list could not be loaded). Please contact the office.';
}

/* ==================================================================
 * STATE VARIABLES
 * ================================================================== */
$reg_errors      = [];
$reg_success     = false;
$reg_verify      = null;   // null: no verification; true: link sent; false: link could not be sent

$reg_first_name  = '';
$reg_middle_name = '';
$reg_last_name   = '';
$reg_suffix      = '';
$reg_sex         = '';
$reg_dob         = '';

// Panel: the PSU email is the main email and the login. The personal email is optional.
$reg_email       = '';   // PSU institutional email (required)
$reg_alt_email   = '';   // personal email (optional)

$reg_account_type   = 'Student';
$reg_campus_id      = 0;
$reg_program        = '';  // Student / Teaching: degree program offered by the campus (used for program eligibility)
$reg_department     = '';  // typed by the applicant
$reg_office         = '';  // Office / unit, typed by the applicant
$reg_id_number      = '';  // student or employee ID number
$reg_position       = '';  // Position / role
$reg_year_level     = '';
$reg_faculty_rank   = '';
$reg_term           = '';

$reg_step = 1;

/** Records an error and moves the form back to the earliest step with a problem. */
$failAt = function (string $message, int $step) use (&$reg_errors, &$reg_step) {
    $reg_errors[] = $message;
    if (count($reg_errors) === 1 || $step < $reg_step) {
        $reg_step = $step;
    }
};

/* ==================================================================
 * POST HANDLING
 * ================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $setupError === '' && $registrationOpen) {
    // Step 1 – personal
    $reg_first_name  = post_str('first_name');
    $reg_middle_name = post_str('middle_name');
    $reg_last_name   = post_str('last_name');
    $reg_suffix      = post_str('suffix');
    $reg_sex         = post_str('sex');
    $reg_dob         = post_str('date_of_birth');

    // Step 2 – classification, campus and profile
    $reg_account_type   = participant_type_key(post_str('account_type'));
    $reg_campus_id      = (int)post_str('campus_id');
    $reg_program        = post_str('program');
    $reg_department     = post_str('department');
    $reg_office         = post_str('office');
    $reg_id_number      = strtoupper(preg_replace('/\s+/', '', post_str('id_number'))); // "21-ur-0001 " -> "21-UR-0001"
    $reg_position       = post_str('position');
    $reg_year_level     = post_str('year_level');
    $reg_faculty_rank   = post_str('faculty_rank');
    $reg_term           = post_str('term');

    // Step 3 – account
    $reg_email     = strtolower(post_str('email'));
    $reg_alt_email = strtolower(post_str('alternate_email'));

    // Step 4 – security
    $password    = $_POST['password'] ?? '';
    $confirm     = $_POST['confirm_password'] ?? '';
    $agree_terms = isset($_POST['agree_terms']);

    /* ---------- Step 1 ---------- */
    if ($reg_first_name === '' || $reg_last_name === '') {
        $failAt('Please enter your first and last name.', 1);
    }
    if (mb_strlen($reg_first_name) > 100 || mb_strlen($reg_middle_name) > 100 || mb_strlen($reg_last_name) > 100) {
        $failAt('Names must be 100 characters or fewer.', 1);
    }
    if (mb_strlen($reg_suffix) > 20) {
        $failAt('Suffix must be 20 characters or fewer.', 1);
    }
    if (!in_array($reg_sex, ['Male', 'Female', 'Prefer not to say'], true)) {
        $failAt('Please select your sex.', 1);
    }

    $dobForDb = null;
    if ($reg_dob === '') {
        $failAt('Please enter your date of birth.', 1);
    } else {
        $d = DateTime::createFromFormat('!Y-m-d', $reg_dob);
        if (!$d || $d->format('Y-m-d') !== $reg_dob) {
            $failAt('Please enter a valid date of birth.', 1);
        } elseif ($d > new DateTime()) {
            $failAt('Date of birth cannot be in the future.', 1);
        } else {
            $dobForDb = $reg_dob;
        }
    }

    /* ---------- Step 2: classification, campus and profile ---------- */
    if ($reg_account_type === '') {
        $failAt('Please select whether you are a student, teaching (faculty), or non-teaching staff.', 2);
        $reg_account_type = 'Student';
    }
    $isStudent     = $reg_account_type === 'Student';
    $isFaculty     = $reg_account_type === 'Faculty';
    $isNonTeaching = $reg_account_type === 'Non-teaching';

    // Campus first; students and teaching staff then pick a program offered on that campus.
    if (!isset($campuses[$reg_campus_id])) {
        $failAt('Please select your PSU campus.', 2);
    } elseif (!$isNonTeaching && !psu_campus_offers($programsByCampus, $reg_campus_id, $reg_program)) {
        $failAt($isStudent
            ? 'Please select a program offered at ' . $campuses[$reg_campus_id] . '.'
            : 'Please select the program you teach in at ' . $campuses[$reg_campus_id] . '.', 2);
    }

    // Department, office and unit are typed in by the applicant.
    if (mb_strlen($reg_department) > 150 || mb_strlen($reg_office) > 150 || mb_strlen($reg_position) > 150) {
        $failAt('Department, office/unit and position/role must be 150 characters or fewer.', 2);
    }
    if (!$isNonTeaching && $reg_department === '') {
        $failAt('Please type your department (for example, College of Engineering).', 2);
    }
    if ($isNonTeaching && $reg_office === '') {
        $failAt('Please type your office/unit.', 2);
    }
    if (!$isStudent && $reg_position === '') {
        $failAt('Please type your position/role.', 2);
    }
    $idWord = $isStudent ? 'student number' : 'employee number';
    if ($reg_id_number === '') {
        $failAt('Please enter your ' . $idWord . '.', 2);
    } elseif (!preg_match('/^[A-Z0-9][A-Z0-9-]{3,29}$/', $reg_id_number)) {
        $failAt('Your ' . $idWord . ' should be 4 to 30 letters, numbers and dashes only (for example ' . ($isStudent ? '21-UR-0001' : 'PSU-2015-0123') . ').', 2);
    }
    if ($isStudent && !in_array($reg_year_level, $yearLevels, true)) {
        $failAt('Please select your year level.', 2);
    }
    if ($isFaculty && !in_array($reg_faculty_rank, $facultyRanks, true)) {
        $failAt('Please select your academic rank.', 2);
    }

    /* ---------- Step 3: the PSU email is required, the personal email is optional ---------- */
    if ($reg_email === '') {
        $failAt('Enter your PSU email. It ends in @' . PSU_EMAIL_DOMAIN . '.', 3);
    } else {
        if (!filter_var($reg_email, FILTER_VALIDATE_EMAIL) || mb_strlen($reg_email) > 150) {
            $failAt('Invalid institutional email address.', 3);
        } elseif (!is_psu_institutional_email($reg_email)) {
            $failAt('Your PSU email must end in @' . PSU_EMAIL_DOMAIN . '. Put any other address under Personal email.', 3);
        }
    }
    if ($reg_alt_email !== '') {
        if (!filter_var($reg_alt_email, FILTER_VALIDATE_EMAIL) || mb_strlen($reg_alt_email) > 150) {
            $failAt('Invalid personal email address.', 3);
        } elseif ($reg_email !== '' && strcasecmp($reg_alt_email, $reg_email) === 0) {
            $failAt('Your personal email must be different from your institutional email.', 3);
        }
    }
    // The login is always the PSU email.
    $loginEmail    = $reg_email;
    $personalEmail = $reg_alt_email !== '' ? $reg_alt_email : null;

    /* ---------- Step 4 ---------- */
    if ($password === '' || $confirm === '') {
        $failAt('Please create a password.', 4);
    } elseif (strlen($password) < 8) {
        $failAt('Password must be at least 8 characters long.', 4);
    } elseif ($password !== $confirm) {
        $failAt('Passwords do not match.', 4);
    }
    if (!$agree_terms) {
        $failAt('You must agree to the Terms of Service and Privacy Policy.', 4);
    }

    // Save to database
    if (!$reg_errors) {
        // Neither address may already belong to an account (as login or personal email).
        $taken = array_values(array_filter([$reg_email, $reg_alt_email], static fn($a) => $a !== '' && reg_email_taken($pdo, $a)));
        $idTaken     = reg_id_taken($pdo, $reg_id_number);                                    // dashes/spaces ignored
        $personTaken = $dobForDb !== null && reg_person_taken($pdo, $reg_first_name, $reg_last_name, $dobForDb);

        if ($personTaken) {
            $failAt('An account for ' . $reg_first_name . ' ' . $reg_last_name . ' with this date of birth already exists. '
                . 'Log in instead, or contact the Internationalization Office if this is not your account.', 1);
        } elseif ($idTaken) {
            $failAt('An account with ' . ($isStudent ? 'student' : 'employee') . ' number ' . $reg_id_number
                . ' already exists. Log in instead, or contact the Internationalization Office if this is not your account.', 2);
        } elseif ($taken) {
            $failAt('Already registered: ' . implode(', ', $taken) . '. Log in instead, or use a different address.', 3);
        } else {
            try {
                $hasOffice = psu_has_office_column($pdo);
                $stmt = $pdo->prepare("
                    INSERT INTO users (
                        first_name, middle_name, last_name, suffix, email, alternate_email,
                        campus_id, department, " . ($hasOffice ? 'office_unit, ' : '') . "program, year_level, faculty_rank, designation,
                        student_id_number, employee_id_number,
                        password_hash, sex, birthdate, user_role, account_type, status
                    ) VALUES (
                        :first_name, :middle_name, :last_name, :suffix, :email, :alternate_email,
                        :campus_id, :department, " . ($hasOffice ? ':office_unit, ' : '') . ":program, :year_level, :faculty_rank, :designation,
                        :student_id_number, :employee_id_number,
                        :password_hash, :sex, :birthdate, :user_role, :account_type, :status
                    )
                ");

                $params = [
                    ':first_name'         => $reg_first_name,
                    ':middle_name'        => $reg_middle_name !== '' ? $reg_middle_name : null,
                    ':last_name'          => $reg_last_name,
                    ':suffix'             => $reg_suffix !== '' ? $reg_suffix : null,
                    ':email'              => $loginEmail,
                    ':alternate_email'    => $personalEmail,
                    ':campus_id'          => $reg_campus_id,
                    // Without the office_unit column, a non-teaching office stays in department (older schema).
                    ':department'         => $hasOffice
                        ? ($reg_department !== '' ? $reg_department : null)
                        : ($isNonTeaching ? $reg_office : $reg_department),
                    ':program'            => $isNonTeaching ? null : $reg_program,
                    ':year_level'         => $isStudent ? $reg_year_level : null,
                    ':faculty_rank'       => $isFaculty ? $reg_faculty_rank : null,
                    ':designation'        => $reg_position !== '' ? $reg_position : null,
                    ':student_id_number'  => $isStudent ? $reg_id_number : null,
                    ':employee_id_number' => $isStudent ? null : $reg_id_number,
                    ':password_hash'      => password_hash($password, PASSWORD_DEFAULT),
                    ':sex'                => $reg_sex,
                    ':birthdate'          => $dobForDb,
                    ':user_role'          => 'applicant',
                    ':account_type'       => $reg_account_type,
                    ':status'             => 'active',
                ];
                if ($hasOffice) $params[':office_unit'] = $reg_office !== '' ? $reg_office : null;
                $result = $stmt->execute($params);

                if ($result) {
                    $reg_success = true;
                    $newUserId = (int)$pdo->lastInsertId();
                    if (ev_required($pdo)) {
                        // Admin > General Settings > Require Email Verification: the account stays
                        // closed until the emailed link is opened (config/email_verification.php).
                        $token = ev_issue_token($pdo, $newUserId);
                        $reg_verify = ev_send_email($loginEmail, $reg_first_name, $token);
                    } else {
                        ev_mark_verified($pdo, $newUserId);
                        header('refresh:2;url=user_login.php');
                    }
                } else {
                    $reg_errors[] = 'Registration failed. Please try again.';
                }

            } catch (PDOException $ex) {
                error_log('register: ' . $ex->getMessage());
                $reg_errors[] = 'Database error while registering. Please try again or contact the office.';
            }
        }
    }
}

if ($setupError !== '') {
    $reg_errors[] = $setupError;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Account — PSU Internationalization</title>
    <link rel="stylesheet" href="../asset/css/shared/font.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/shared/font.css') ?>">
    <link rel="icon" type="image/png" href="../asset/img/psu_logo.png">
    <link rel="stylesheet" href="../asset/css/public/user_register.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/public/user_register.css') ?>">
    <link rel="stylesheet" href="../asset/css/shared/responsive.css">
    <link rel="stylesheet" href="../asset/css/public/account.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/public/account.css') ?>">
    <link rel="stylesheet" href="../asset/css/public/account_globe.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/public/account_globe.css') ?>">
    <script src="../asset/js/public/account_start.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/public/account_start.js') ?>"></script>
</head>
<body class="account has-globe">

<canvas id="globeBg" aria-hidden="true"></canvas>

<a class="skip-link" href="#step-1">Skip to form</a>
    <a class="page-back" href="website.php"><svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6"/></svg><span>Back to website</span></a>

<div class="page">
    <!-- LOGO -->
    <header class="hero">
        <div class="hero-top">
            <a href="website.php" class="brand">
                <span class="brand-logo"><img src="../asset/img/psu_logo.png" alt="PSU logo" onerror="this.parentNode.classList.add('nologo')"><b>PSU</b></span>
                <div class="divider-line"></div>
                PSU Internationalization
            </a>
        </div>
    </header>

    <!-- RIGHT FORM CARD -->
    <main class="form-side">
        <div class="register-card is-wide">
            <!-- Log in | Sign up -->
            <nav class="switch is-second" aria-label="Log in or sign up">
                <a href="user_login.php">Log in</a>
                <a href="user_register.php" class="on" aria-current="page">Sign up</a>
            </nav>
            <div class="register-header">
                <h1>Create your account</h1>
                <p id="stepText"><?= !$registrationOpen ? 'Registration is closed' : ($reg_success ? 'You are almost there' : 'Write your name as it appears on your PSU ID.') ?></p>
            </div>

            <?php if (!$registrationOpen): ?>
            <div class="reg-closed" role="status">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                <p><?= e(registration_closed_message()) ?></p>
            </div>
            <?php else: ?>
            <!-- Stepper -->
            <div class="stepper" id="stepper"<?= $reg_verify !== null ? ' hidden' : '' ?>>
                <div class="st" data-s="1"><div class="dot"><span>1</span></div><div class="lbl">You</div></div>
                <div class="line"><i></i></div>
                <div class="st" data-s="2"><div class="dot"><span>2</span></div><div class="lbl">Role</div></div>
                <div class="line"><i></i></div>
                <div class="st" data-s="3"><div class="dot"><span>3</span></div><div class="lbl">Email</div></div>
                <div class="line"><i></i></div>
                <div class="st" data-s="4"><div class="dot"><span>4</span></div><div class="lbl">Password</div></div>
            </div>

            <?php if (!empty($reg_errors)): ?>
                <div class="alert-error" role="alert">
                    <div>
                        <?php foreach ($reg_errors as $error): ?>
                            &bull; <?= e($error) ?><br>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($reg_success): ?>
                <div class="alert-success" role="status">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
                    <?php if ($reg_verify === true): ?>
                        <span>Account created. We sent a confirmation link to <strong><?= e($loginEmail) ?></strong>. Open it to activate your account, then <a href="user_login.php">log in</a>. The link works for <?= (int)EV_LINK_HOURS ?> hours.</span>
                    <?php elseif ($reg_verify === false): ?>
                        <span>Account created, but we could not send the confirmation email to <strong><?= e($loginEmail) ?></strong>. Go to the <a href="user_login.php">login page</a> and choose <em>Send a new link</em>, or contact the Internationalization Office.</span>
                    <?php else: ?>
                        Registration successful! Redirecting...
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="user_register.php" id="registerForm" novalidate<?= $reg_verify !== null ? ' hidden' : '' ?>>

                <!-- STEP 1: PERSONAL INFO -->
                <div class="form-step <?= ($reg_step === 1) ? 'active' : '' ?>" id="step-1">
                    <div class="step-title" tabindex="-1"><div class="ic"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg></div><div><h3>About you</h3><p>Step 1 of 4. Write your name as it appears on your PSU ID.</p></div></div>

                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">First name <span class="req" aria-hidden="true">*</span></label>
                            <div class="input-wrap">
                                <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                                <input class="form-input" type="text" name="first_name" placeholder="e.g. Juan" autocomplete="given-name" required value="<?= e($reg_first_name) ?>">
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Last name <span class="req" aria-hidden="true">*</span></label>
                            <div class="input-wrap">
                                <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                                <input class="form-input" type="text" name="last_name" placeholder="e.g. Dela Cruz" autocomplete="family-name" required value="<?= e($reg_last_name) ?>">
                            </div>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Sex <span class="req" aria-hidden="true">*</span></label>
                            <div class="input-wrap">
                                <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="5"/><path d="M12 13v8M9 18h6"/></svg>
                                <select class="form-input" name="sex" required>
                                    <option value="">Choose one</option>
                                    <option value="Male" <?= $reg_sex === 'Male' ? 'selected' : '' ?>>Male</option>
                                    <option value="Female" <?= $reg_sex === 'Female' ? 'selected' : '' ?>>Female</option>
                                    <option value="Prefer not to say" <?= $reg_sex === 'Prefer not to say' ? 'selected' : '' ?>>Prefer not to say</option>
                                </select>
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Date of birth <span class="req" aria-hidden="true">*</span></label>
                            <div class="input-wrap">
                                <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
                                <input class="form-input" type="date" name="date_of_birth" id="date_of_birth" required value="<?= e($reg_dob) ?>" max="<?= date('Y-m-d') ?>">
                            </div>
                        </div>
                    </div>

                    <div class="dup-note" id="personDup" role="alert" hidden>You may already have an account: one exists with this name and date of birth. <a href="user_login.php">Log in</a> instead, or contact the Internationalization Office.</div>

                    <p class="req-note"><span class="req">*</span> Required</p>
                    <div class="form-actions" style="justify-content: flex-end;">
                        <button type="button" class="btn-primary" onclick="nextStep(2, 1)">Next</button>
                    </div>
                </div>

                <!-- STEP 2: CLASSIFICATION, CAMPUS & PROFILE -->
                <div class="form-step <?= ($reg_step === 2) ? 'active' : '' ?>" id="step-2">
                    <div class="step-title" tabindex="-1"><div class="ic"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 21h18M5 21V10l7-5 7 5v11M9 21v-6h6v6"/></svg></div><div><h3>Your role at PSU</h3><p>Step 2 of 4. This helps us show the programs open to you.</p></div></div>

                    <div class="form-group">
                        <label class="form-label">I am a <span class="req" aria-hidden="true">*</span></label>
                        <div class="radio-group">
                            <?php foreach ($accountTypes as $typeValue => $typeLabel): ?>
                                <label class="radio-pill"><input type="radio" name="account_type" value="<?= e($typeValue) ?>" <?= $reg_account_type === $typeValue ? 'checked' : '' ?> onclick="toggleAccountType(this.value)" required><span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?= $typeIcons[$typeValue] ?? '' ?></svg><?= e($typeLabel) ?></span></label>
                            <?php endforeach; ?>
                        </div>
                        <div class="type-hint" id="typeHint"></div>
                    </div>

                    <!-- Student number / employee number: one account per number -->
                    <div class="form-group">
                        <label class="form-label" id="idLabel">Student number <span class="req" aria-hidden="true">*</span></label>
                        <div class="input-wrap">
                            <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><circle cx="8" cy="12" r="2.5"/><path d="M13 10h5M13 14h4"/></svg>
                            <input class="form-input" type="text" name="id_number" id="id_number" maxlength="30" required
                                   pattern="[A-Za-z0-9][A-Za-z0-9\-]{3,29}" autocapitalize="characters" spellcheck="false" autocomplete="off"
                                   placeholder="e.g. 21-UR-0001" value="<?= e($reg_id_number) ?>">
                        </div>
                        <div class="type-hint" id="idHint">It is printed on your PSU ID.</div>
                        <div class="dup-note" id="idDup" role="alert" hidden>This number already has an account. <a href="user_login.php">Log in</a> instead, or contact the Internationalization Office if it is not yours.</div>
                    </div>

                    <!-- Campus comes first; it decides which programs are listed. -->
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">PSU campus <span class="req" aria-hidden="true">*</span></label>
                            <select class="form-input no-ic" name="campus_id" id="campus_id" required onchange="filterPrograms()">
                                <option value="">Choose your campus</option>
                                <?php foreach ($campuses as $campusId => $campusName): ?>
                                    <option value="<?= (int)$campusId ?>" <?= $reg_campus_id === (int)$campusId ? 'selected' : '' ?>><?= e($campusName) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <!-- STUDENT / TEACHING: program offered on the selected campus -->
                        <div class="form-group" id="program-field">
                            <label class="form-label" id="programLabel">Program <span class="req" aria-hidden="true">*</span></label>
                            <select class="form-input no-ic" name="program" id="program" disabled>
                                <option value="">Select a campus first</option>
                            </select>
                        </div>
                    </div>

                    <div class="profile-box">
                        <div class="profile-box-title">Profile details <span>Type these in as they appear on your PSU records.</span></div>
                        <div class="form-row">
                            <div class="form-group" style="grid-column: 1 / -1;">
                                <label class="form-label" id="departmentLabel">Department</label>
                                <input class="form-input no-ic" type="text" name="department" id="department" maxlength="150" placeholder="e.g. College of Engineering" value="<?= e($reg_department) ?>">
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label class="form-label" id="positionLabel">Position</label>
                                <input class="form-input no-ic" type="text" name="position" id="position" maxlength="150" placeholder="e.g. Instructor I, Program Chair" value="<?= e($reg_position) ?>">
                            </div>
                            <div class="form-group">
                                <label class="form-label" id="officeLabel">Office or unit</label>
                                <input class="form-input no-ic" type="text" name="office" id="office" maxlength="150" placeholder="e.g. Registrar's Office" value="<?= e($reg_office) ?>">
                            </div>
                        </div>
                        <div class="form-row">
                            <!-- STUDENT -->
                            <div class="form-group" id="year-field">
                                <label class="form-label">Year level <span class="req" aria-hidden="true">*</span></label>
                                <select class="form-input no-ic" name="year_level" id="student_year">
                                    <option value="">Choose one</option>
                                    <?php foreach ($yearLevels as $level): ?>
                                        <option value="<?= e($level) ?>" <?= $reg_year_level === $level ? 'selected' : '' ?>><?= e($level) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <!-- TEACHING -->
                            <div class="form-group" id="rank-field">
                                <label class="form-label">Academic rank <span class="req" aria-hidden="true">*</span></label>
                                <select class="form-input no-ic" name="faculty_rank" id="faculty_rank">
                                    <option value="">Choose one</option>
                                    <?php foreach ($facultyRanks as $rank): ?>
                                        <option value="<?= e($rank) ?>" <?= $reg_faculty_rank === $rank ? 'selected' : '' ?>><?= e($rank) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Term <span class="opt">(optional)</span></label>
                                <input class="form-input no-ic" type="text" name="term" placeholder="1st Sem 2026" value="<?= e($reg_term) ?>">
                            </div>
                        </div>
                        <button type="button" class="more-fields" id="moreFields" aria-expanded="false" hidden></button>
                    </div>

                    <p class="req-note"><span class="req">*</span> Required</p>
                    <div class="form-actions">
                        <button type="button" class="btn-secondary" onclick="nextStep(1)">Back</button>
                        <button type="button" class="btn-primary" onclick="nextStep(3, 2)">Next</button>
                    </div>
                </div>

                <!-- STEP 3: ACCOUNT (the PSU email is required, the personal email is optional) -->
                <div class="form-step <?= ($reg_step === 3) ? 'active' : '' ?>" id="step-3">
                    <div class="step-title" tabindex="-1"><div class="ic"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M22 7l-10 6L2 7"/></svg></div><div><h3>Your email</h3><p>Step 3 of 4. You will use it to log in.</p></div></div>

                    <div class="account-note" role="note">
                        <strong>Use your PSU email.</strong> No PSU email yet? Ask your campus Internationalization Coordinator.
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="institutional_email">PSU email <span class="req" aria-hidden="true">*</span></label>
                        <div class="input-wrap">
                            <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M22 7l-10 6L2 7"/></svg>
                            <input class="form-input" type="email" name="email" id="institutional_email" required autocomplete="email" autocapitalize="off" spellcheck="false" placeholder="juan.delacruz@<?= e(PSU_EMAIL_DOMAIN) ?>" maxlength="150" value="<?= e($reg_email) ?>">
                        </div>
                        <div class="type-hint" id="loginHint" aria-live="polite"></div>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="personal_email">Personal email <span class="opt">(optional)</span></label>
                        <div class="input-wrap">
                            <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M22 7l-10 6L2 7"/></svg>
                            <input class="form-input" type="email" name="alternate_email" id="personal_email" autocapitalize="off" spellcheck="false" placeholder="juan.delacruz@gmail.com" maxlength="150" value="<?= e($reg_alt_email) ?>">
                        </div>
                        <div class="dup-note" id="emailDup" role="alert" hidden></div>
                    </div>

                    <p class="req-note"><span class="req">*</span> Required</p>
                    <div class="form-actions">
                        <button type="button" class="btn-secondary" onclick="nextStep(2)">Back</button>
                        <button type="button" class="btn-primary" onclick="nextStep(4, 3)">Next</button>
                    </div>
                </div>

                <!-- STEP 4: SECURITY -->
                <div class="form-step <?= ($reg_step === 4) ? 'active' : '' ?>" id="step-4">
                    <div class="step-title" tabindex="-1"><div class="ic"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg></div><div><h3>Your password</h3><p>Step 4 of 4. Last step!</p></div></div>

                    <div class="form-group">
                        <label class="form-label">Password <span class="req" aria-hidden="true">*</span></label>
                        <div class="input-wrap">
                            <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                            <input class="form-input" type="password" name="password" id="pw" placeholder="Create a password" required minlength="8" autocomplete="new-password" style="padding-right:46px;">
                            <button type="button" class="toggle-pw" onclick="togglePw()" aria-label="Show or hide password" aria-pressed="false">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                            </button>
                        </div>
                        <div class="strength" id="strength"><i></i><i></i><i></i><i></i></div>
                        <div class="strength-text" id="strengthText"></div>
                        <div class="pw-rule">Use at least 8 characters. Adding numbers and symbols makes it stronger.</div>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Type the password again <span class="req" aria-hidden="true">*</span></label>
                        <div class="input-wrap">
                            <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                            <input class="form-input" type="password" name="confirm_password" id="pw2" placeholder="Same password" required autocomplete="new-password" style="padding-right:46px;">
                             <button type="button" class="toggle-pw" onclick="togglePw()" aria-label="Show or hide password">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                            </button>
                        </div>
                        <div class="match-text" id="matchText" aria-live="polite"></div>
                    </div>

                    <label class="checkbox-group">
                        <input type="checkbox" name="agree_terms" required>
                        <span>I agree to the <a href="legal.php?page=terms" target="_blank" rel="noopener">Terms of Service</a> and <a href="legal.php?page=privacy" target="_blank" rel="noopener">Privacy Policy</a>. <span class="req" aria-hidden="true">*</span></span>
                    </label>

                    <p class="req-note"><span class="req">*</span> Required</p>
                    <div class="form-actions">
                        <button type="button" class="btn-secondary" onclick="nextStep(3)">Back</button>
                        <button type="submit" class="btn-primary" id="submitBtn" onclick="return validateFinal()">Create my account</button>
                    </div>
                </div>

            </form>
            <?php endif; ?>

            <?= account_help_html() ?>
        </div>
            <p class="account-foot">&copy; <?= date('Y') ?> Pangasinan State University &middot; Internationalization Office</p>
    </main>
</div>

<script src="../asset/js/public/account.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/public/account.js') ?>"></script>
<?php if ($registrationOpen): ?>
<script>
window.REGISTER_DATA = {
    PROGRAMS_BY_CAMPUS: <?= json_encode((object)$programsByCampus, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    EMAIL_DOMAIN: <?= json_encode('@' . PSU_EMAIL_DOMAIN) ?>,
    selectedProgram: <?= json_encode($reg_program, JSON_HEX_TAG) ?>,
    step: <?= (int)$reg_step ?>,
    accountType: <?= json_encode($reg_account_type) ?>,
};
</script>
<script src="../asset/js/public/user_register.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/public/user_register.js') ?>"></script>
<script>
/* If user_register.js is missing, say so instead of a Next button that does nothing */
if (typeof nextStep !== 'function') {
    document.getElementById('registerForm').insertAdjacentHTML('afterbegin', '<div class="alert-error" role="alert"><div>This form could not load. Please refresh the page. If it stays, the file asset/js/public/user_register.js is missing.</div></div>');
}
</script>
<?php endif; ?>
<script src="../asset/js/public/globe.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/public/globe.js') ?>"></script>

</body>
</html>