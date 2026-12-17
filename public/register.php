<?php
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/participant_profile.php';
require_once __DIR__ . '/../config/brand.php';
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

$accountTypes = participant_types();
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

// Either account is enough: the institutional email when the applicant has one,
// otherwise the personal email becomes the login.
$reg_email       = '';   // PSU institutional email (optional when a personal email is given)
$reg_alt_email   = '';   // personal email (optional when an institutional email is given)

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
    $reg_email     = post_str('email');
    $reg_alt_email = post_str('alternate_email');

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
    if ($reg_dob !== '') {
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

    /* ---------- Step 3: one account is required, the other is optional ---------- */
    if ($reg_email === '' && $reg_alt_email === '') {
        $failAt('Enter your PSU institutional email or your personal email. One of them is enough.', 3);
    }
    if ($reg_email !== '') {
        if (!filter_var($reg_email, FILTER_VALIDATE_EMAIL) || mb_strlen($reg_email) > 150) {
            $failAt('Invalid institutional email address.', 3);
        } elseif (!is_psu_institutional_email($reg_email)) {
            $failAt('The institutional email must end in @' . PSU_EMAIL_DOMAIN . '. Put any other address under Personal Email.', 3);
        }
    }
    if ($reg_alt_email !== '') {
        if (!filter_var($reg_alt_email, FILTER_VALIDATE_EMAIL) || mb_strlen($reg_alt_email) > 150) {
            $failAt('Invalid personal email address.', 3);
        } elseif ($reg_email !== '' && strcasecmp($reg_alt_email, $reg_email) === 0) {
            $failAt('Your personal email must be different from your institutional email.', 3);
        }
    }
    // The login is the institutional email when given, otherwise the personal email.
    $loginEmail    = $reg_email !== '' ? $reg_email : $reg_alt_email;
    $personalEmail = $reg_email !== '' && $reg_alt_email !== '' ? $reg_alt_email : null;

    /* ---------- Step 4 ---------- */
    if ($password === '' || $confirm === '') {
        $failAt('Please create a password.', 4);
    } elseif (strlen($password) < 8) {
        $failAt('Password must be at least 8 characters long.', 4);
    } elseif ($password !== $confirm) {
        $failAt('Passwords do not match.', 4);
    }
    if (!$agree_terms) {
        $failAt('You must agree to the Terms and Conditions.', 4);
    }

    // Save to database
    if (!$reg_errors) {
        // Neither address may already belong to an account (as login or personal email).
        $taken = [];
        $check = $pdo->prepare("SELECT 1 FROM users WHERE email = ? OR alternate_email = ? LIMIT 1");
        foreach (array_filter([$reg_email, $reg_alt_email]) as $addr) {
            $check->execute([$addr, $addr]);
            if ($check->fetchColumn()) $taken[] = $addr;
        }

        /* One account per student / employee number */
        $idTaken = false;
        if ($reg_id_number !== '') {
            $idCheck = $pdo->prepare("SELECT 1 FROM users
                WHERE UPPER(TRIM(student_id_number)) = ? OR UPPER(TRIM(employee_id_number)) = ? LIMIT 1");
            $idCheck->execute([$reg_id_number, $reg_id_number]);
            $idTaken = (bool)$idCheck->fetchColumn();
        }

        if ($idTaken) {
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
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@500;600;700;800&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="icon" type="image/png" href="../asset/img/psu_logo.png">
    <link rel="stylesheet" href="../asset/css/psu_lion.css">
    <style>
        /* ===== CSS DESIGN TOKENS (colors sampled from the PSU logo, same as website.css) ===== */
        :root {
            --psu-navy: #0c1f4a;
            --psu-navy-light: #17306b;
            --psu-blue: #1d3f93;
            --psu-gold: #f0b429;
            --psu-gold-light: #f6cf6b;
            --psu-gold-deep: #b98512;

            --bg-main: #f4f7fb;
            --white: #ffffff;
            --text-main: #0f172a;
            --text-muted: #475569;
            --text-light: #64748b;

            --border-light: #e2e8f0;

            --radius-sm: 8px;
            --radius: 12px;
            --radius-lg: 20px;
            --radius-full: 9999px;

            --shadow-sm: 0 1px 2px rgba(0,0,0,0.05);
            --shadow-card: 0 20px 40px -10px rgba(12, 31, 74, 0.14), 0 0 0 1px rgba(12, 31, 74, 0.04);

            --font-heading: 'Plus Jakarta Sans', sans-serif;
            --font-body: 'Inter', sans-serif;
            --transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
        }

        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        body {
            font-family: var(--font-body);
            background-color: var(--bg-main);
            color: var(--text-main);
            min-height: 100vh;
            display: flex;
            -webkit-font-smoothing: antialiased;
            line-height: 1.5;
            position: relative;
            overflow-x: hidden;
        }

        /* Background Map Pattern */
        body::before {
            content: '';
            position: absolute;
            inset: 0;
            background-image: url('data:image/svg+xml;utf8,<svg width="100" height="100" viewBox="0 0 100 100" xmlns="http://www.w3.org/2000/svg"><path d="M10 10h80v80H10z" fill="none" stroke="%23cbd5e1" stroke-width="0.5" opacity="0.3"/></svg>');
            background-size: 800px;
            background-position: center;
            opacity: 0.8;
            z-index: -1;
        }

        /* Decorative Bottom Waves (navy + logo yellow) */
        body::after {
            content: '';
            position: absolute;
            bottom: 0;
            left: 0;
            width: 100%;
            height: 25vh;
            background-image: url('data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1440 320"><path fill="%230c1f4a" fill-opacity="1" d="M0,224L48,213.3C96,203,192,181,288,181.3C384,181,480,203,576,224C672,245,768,267,864,250.7C960,235,1056,181,1152,165.3C1248,149,1344,171,1392,181.3L1440,192L1440,320L1392,320C1344,320,1248,320,1152,320C1056,320,960,320,864,320C768,320,672,320,576,320C480,320,384,320,288,320C192,320,96,320,48,320L0,320Z"></path><path fill="%23f0b429" fill-opacity="1" d="M0,288L48,272C96,256,192,224,288,213.3C384,203,480,213,576,229.3C672,245,768,267,864,261.3C960,256,1056,224,1152,208C1248,192,1344,192,1392,192L1440,192L1440,320L1392,320C1344,320,1248,320,1152,320C1056,320,960,320,864,320C768,320,672,320,576,320C480,320,384,320,288,320C192,320,96,320,48,320L0,320Z"></path></svg>');
            background-size: cover;
            background-repeat: no-repeat;
            background-position: bottom center;
            z-index: -1;
        }

        .page {
            display: flex;
            width: 100%;
            min-height: 100vh;
        }

        /* ===== LEFT SIDE: HERO ===== */
        .hero {
            flex: 1;
            padding: 60px 80px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            position: relative;
            z-index: 1;
        }

        .hero-top {
            position: absolute;
            top: 60px;
            left: 80px;
        }

        .brand {
            display: inline-flex;
            align-items: center;
            gap: 16px;
            text-decoration: none;
            font-family: var(--font-heading);
            font-size: 1.5rem;
            font-weight: 700;
            color: var(--psu-navy);
        }

        .brand .badge {
            background: linear-gradient(135deg, var(--psu-navy), var(--psu-blue));
            color: var(--white);
            font-size: 1rem;
            font-weight: 800;
            padding: 10px 14px;
            border-radius: var(--radius-sm);
            letter-spacing: 0.5px;
        }

        .brand .divider-line {
            width: 2px;
            height: 24px;
            background: var(--psu-gold);
            box-shadow: 0 0 0 1px rgba(185, 133, 18, 0.35);
            border-radius: 2px;
        }

        .hero-body {
            max-width: 600px;
        }

        .eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 12px;
            background: var(--white);
            border: 1px solid rgba(185, 133, 18, 0.55);
            padding: 8px 24px;
            border-radius: var(--radius-full);
            font-size: 0.9rem;
            font-weight: 600;
            color: var(--psu-navy);
            box-shadow: var(--shadow-sm);
            margin-bottom: 32px;
        }

        .eyebrow i {
            width: 20px;
            height: 20px;
            background: url('data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="%231d3f93" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15 15 0 0 1 0 20M12 2a15 15 0 0 0 0 20"/></svg>') no-repeat center;
            display: inline-block;
        }

        .hero h2 {
            font-family: var(--font-heading);
            font-size: 4rem;
            line-height: 1.1;
            font-weight: 800;
            color: var(--psu-navy);
            letter-spacing: -1.5px;
            margin-bottom: 24px;
        }

        .hero h2 em {
            color: var(--psu-blue);
            font-style: normal;
        }

        .hero .lead {
            font-size: 1.15rem;
            color: var(--text-muted);
            line-height: 1.7;
            margin-bottom: 64px;
            max-width: 500px;
        }

        .features {
            list-style: none;
            display: flex;
            gap: 40px;
            padding-top: 40px;
            border-top: 1px solid rgba(12, 31, 74, 0.1);
        }

        .features li {
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            gap: 12px;
            flex: 1;
            position: relative;
        }

        .features li:not(:last-child)::after {
            content: '';
            position: absolute;
            right: -20px;
            top: 20%;
            height: 60%;
            width: 1px;
            background: rgba(12, 31, 74, 0.1);
        }

        .features .ico {
            width: 48px;
            height: 48px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--psu-blue);
        }

        .features strong {
            font-family: var(--font-heading);
            font-size: 1rem;
            color: var(--psu-navy);
            font-weight: 700;
        }

        .features small {
            font-size: 0.85rem;
            color: var(--text-muted);
            line-height: 1.4;
        }

        .hero-foot {
            position: absolute;
            bottom: 40px;
            left: 80px;
            font-size: 0.85rem;
            color: var(--text-muted);
        }

        /* ===== RIGHT SIDE: FORM CARD ===== */
        .form-side {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 40px 80px 40px 20px;
            position: relative;
            z-index: 2;
        }

        .register-card {
            background: var(--white);
            width: 100%;
            max-width: 580px;
            border-radius: var(--radius-lg);
            padding: 48px 56px;
            box-shadow: var(--shadow-card);
            border: 1px solid rgba(255, 255, 255, 0.5);
            border-top: 4px solid var(--psu-gold);
            position: relative;
            margin-top: 40px;
            margin-bottom: 40px;
        }

        .register-header {
            text-align: center;
            margin-bottom: 32px;
        }

        .user-plus-icon {
            width: 56px;
            height: 56px;
            background: #eef2ff;
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 16px;
            position: relative;
        }

        .user-plus-icon svg {
            color: var(--psu-blue);
        }

        .user-plus-icon::after {
            content: '+';
            position: absolute;
            right: -2px;
            bottom: -2px;
            background: var(--psu-gold);
            color: var(--psu-navy);
            width: 20px;
            height: 20px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 16px;
            font-weight: 700;
            border: 2px solid var(--white);
        }

        .register-header h1 {
            font-family: var(--font-heading);
            font-size: 2rem;
            color: var(--psu-navy);
            font-weight: 800;
            margin-bottom: 8px;
        }

        .register-header p {
            color: var(--text-muted);
            font-size: 0.95rem;
        }

        /* Stepper */
        .stepper {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 36px;
            padding: 0 10px;
        }

        .stepper .st {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 8px;
            position: relative;
            z-index: 2;
        }

        .stepper .dot {
            width: 32px;
            height: 32px;
            border-radius: 50%;
            background: var(--white);
            border: 2px solid var(--border-light);
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: var(--font-heading);
            font-weight: 700;
            font-size: 0.9rem;
            color: var(--text-light);
            transition: var(--transition);
        }

        .stepper .lbl {
            font-size: 0.8rem;
            font-weight: 600;
            color: var(--text-light);
            transition: var(--transition);
        }

        .stepper .st.active .dot {
            background: linear-gradient(135deg, var(--psu-navy), var(--psu-blue));
            border-color: var(--psu-blue);
            color: var(--white);
            box-shadow: 0 4px 10px rgba(29, 63, 147, 0.3);
        }

        .stepper .st.active .lbl { color: var(--psu-blue); }

        .stepper .st.done .dot {
            background: var(--psu-gold);
            border-color: var(--psu-gold-deep);
            color: var(--psu-navy);
        }

        .stepper .st.done .lbl { color: var(--psu-navy); }

        .stepper .line {
            flex: 1;
            height: 2px;
            background: var(--border-light);
            margin: 0 8px;
            margin-bottom: 24px;
            border-radius: 2px;
            position: relative;
        }

        .stepper .line i {
            position: absolute;
            left: 0;
            top: 0;
            height: 100%;
            width: 0;
            background: var(--psu-gold-deep);
            border-radius: 2px;
            transition: var(--transition);
        }

        .stepper .line.fill i { width: 100%; }

        /* Alerts */
        .alert-error, .alert-success {
            padding: 16px 20px;
            border-radius: var(--radius-sm);
            font-size: 0.9rem;
            margin-bottom: 24px;
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .alert-error {
            background: #fef2f2;
            color: #b91c1c;
            border: 1px solid #fecaca;
        }

        .alert-success {
            background: #ecfdf5;
            color: #047857;
            border: 1px solid #a7f3d0;
        }

        /* Forms */
        .form-step { display: none; animation: fadeIn 0.4s ease; }
        .form-step.active { display: block; }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .step-title {
            display: flex;
            align-items: center;
            gap: 16px;
            margin-bottom: 24px;
        }

        .step-title .ic {
            width: 44px;
            height: 44px;
            background: #eef2ff;
            border-radius: var(--radius);
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--psu-blue);
        }

        .step-title h3 {
            font-family: var(--font-heading);
            font-size: 1.1rem;
            color: var(--psu-navy);
            font-weight: 700;
        }

        .step-title p {
            font-size: 0.85rem;
            color: var(--text-muted);
        }

        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
            margin-bottom: 16px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
            gap: 8px;
            margin-bottom: 16px;
        }

        .form-row .form-group { margin-bottom: 0; }

        .form-label {
            font-size: 0.85rem;
            font-weight: 600;
            color: var(--psu-navy);
        }

        .form-label .opt {
            color: var(--text-light);
            font-weight: 400;
            font-size: 0.8rem;
        }

        .input-wrap {
            position: relative;
            display: flex;
            align-items: center;
        }

        .lead-ic {
            position: absolute;
            left: 16px;
            width: 18px;
            height: 18px;
            color: var(--text-light);
            pointer-events: none;
            z-index: 1;
            transition: color 0.2s;
        }

        .input-wrap:focus-within .lead-ic { color: var(--psu-blue); }

        .form-input {
            width: 100%;
            padding: 12px 16px;
            border: 1px solid var(--border-light);
            border-radius: var(--radius-sm);
            font-family: var(--font-body);
            font-size: 0.9rem;
            color: var(--psu-navy);
            background: var(--white);
            transition: var(--transition);
            outline: none;
        }

        .form-input::placeholder { color: var(--text-light); opacity: .75; }

        .form-input:focus {
            border-color: var(--psu-blue);
            box-shadow: 0 0 0 3px rgba(29, 63, 147, 0.12);
        }

        .input-wrap .form-input { padding-left: 44px; }
        .form-input.no-ic { padding-left: 16px; }

        select.form-input {
            appearance: none;
            background-image: url('data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="%230c1f4a" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>');
            background-repeat: no-repeat;
            background-position: right 16px center;
            padding-right: 40px;
            cursor: pointer;
        }

        .radio-group {
            display: flex;
            gap: 12px;
            flex-wrap: wrap;
        }

        .radio-pill {
            flex: 1;
            min-width: 110px;
            cursor: pointer;
            position: relative;
        }

        .radio-pill input {
            position: absolute;
            opacity: 0;
            width: 0; height: 0;
        }

        .radio-pill span {
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 12px;
            background: var(--white);
            border: 1px solid var(--border-light);
            border-radius: var(--radius-sm);
            font-size: 0.9rem;
            font-weight: 500;
            color: var(--text-muted);
            transition: var(--transition);
            white-space: nowrap;
        }

        .radio-pill:hover span { border-color: var(--psu-blue); }

        .radio-pill input:checked + span {
            background: #eef2ff;
            border-color: var(--psu-blue);
            color: var(--psu-blue);
            font-weight: 700;
            box-shadow: inset 0 -3px 0 var(--psu-gold);
        }

        .radio-pill input:focus-visible + span {
            box-shadow: 0 0 0 3px rgba(29, 63, 147, 0.2);
        }

        .type-hint {
            font-size: 0.8rem;
            color: var(--text-muted);
            margin-top: 2px;
        }

        .toggle-pw {
            position: absolute;
            right: 16px;
            background: none;
            border: none;
            cursor: pointer;
            color: var(--text-light);
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 0;
        }

        .toggle-pw:hover { color: var(--psu-blue); }

        /* Password Strength */
        .strength {
            display: flex;
            gap: 4px;
            margin-top: 4px;
        }

        .strength i {
            flex: 1;
            height: 4px;
            background: var(--border-light);
            border-radius: 2px;
            transition: var(--transition);
        }

        .strength-text {
            font-size: 0.75rem;
            color: var(--text-light);
            font-weight: 600;
            margin-top: 2px;
        }

        .checkbox-group {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            margin: 20px 0 24px;
            cursor: pointer;
        }

        .checkbox-group input {
            width: 18px;
            height: 18px;
            margin-top: 2px;
            accent-color: var(--psu-blue);
            cursor: pointer;
        }

        .checkbox-group span {
            font-size: 0.85rem;
            color: var(--text-muted);
            line-height: 1.5;
        }

        .checkbox-group a {
            color: var(--psu-blue);
            font-weight: 600;
            text-decoration: underline;
        }

        /* Actions */
        .form-actions {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-top: 24px;
            gap: 16px;
        }

        .btn-primary, .btn-secondary {
            padding: 14px 24px;
            border-radius: var(--radius-sm);
            font-family: var(--font-body);
            font-size: 0.95rem;
            font-weight: 600;
            cursor: pointer;
            transition: var(--transition);
            border: none;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
        }

        .btn-primary {
            background: linear-gradient(135deg, var(--psu-navy), var(--psu-blue));
            color: var(--white);
            flex: 1;
            box-shadow: 0 6px 18px -6px rgba(29, 63, 147, 0.45);
        }

        .btn-primary:hover {
            background: linear-gradient(135deg, var(--psu-navy-light), var(--psu-blue));
            transform: translateY(-1px);
            box-shadow: 0 10px 24px -6px rgba(29, 63, 147, 0.55);
        }

        .btn-secondary {
            background: var(--white);
            color: var(--text-muted);
            border: 1px solid var(--border-light);
        }

        .btn-secondary:hover {
            background: #eef2ff;
            border-color: var(--psu-blue);
            color: var(--psu-blue);
        }

        .login-link {
            text-align: center;
            margin-top: 32px;
            font-size: 0.9rem;
            color: var(--text-muted);
        }

        .login-link a {
            color: var(--psu-blue);
            font-weight: 700;
            text-decoration: none;
            margin-left: 4px;
        }

        .login-link a:hover { text-decoration: underline; }

        /* Responsive */
        @media (max-width: 1100px) {
            .hero { padding: 60px 40px; }
            .hero h2 { font-size: 3rem; }
            .form-side { padding: 40px; }
            .register-card { padding: 36px 40px; }
        }

        @media (max-width: 900px) {
            .page { flex-direction: column; }
            .hero { padding: 100px 24px 40px; align-items: center; text-align: center; }
            .hero-top { top: 30px; left: 50%; transform: translateX(-50%); width: 100%; display: flex; justify-content: center; }
            .hero .lead { margin: 0 auto 40px; }
            .features { display: none; }
            .hero-foot { position: relative; bottom: 0; left: 0; margin-top: 40px; }
            .form-side { padding: 0 24px 40px; }
            .register-card { margin-top: 0; }
        }

        @media (max-width: 600px) {
            .form-row { grid-template-columns: 1fr; }
            .register-card { padding: 24px; }
            .stepper .lbl { display: none; }
            .hero h2 { font-size: 2.5rem; }
            .radio-pill { min-width: 100%; }
        }

        /* ===================== RICHER LAYER (matches website.php) ===================== */
        body{background:linear-gradient(180deg,#f6f8fc,#eaeff8)}
        body::after{display:none}
        :focus-visible{outline:3px solid var(--psu-blue);outline-offset:3px;border-radius:6px}
        .skip-link{position:fixed;top:-60px;left:16px;z-index:10000;background:var(--psu-navy);color:#fff;padding:12px 20px;border-radius:var(--radius-full);font-weight:600;text-decoration:none;transition:top .2s}
        .skip-link:focus{top:12px}

        .hero{
            color:#fff;overflow:hidden;
            background:
                radial-gradient(700px 380px at 90% 0%,rgba(240,180,41,.22),transparent 60%),
                radial-gradient(600px 460px at 0% 100%,rgba(29,63,147,.6),transparent 65%),
                linear-gradient(160deg,var(--psu-navy) 0%,#12296b 60%,var(--psu-blue) 140%);
            border-bottom-right-radius:48px;
        }
        .hero::before{content:'';position:absolute;right:-20px;bottom:70px;width:min(380px,60%);aspect-ratio:942/701;
            background:url('../asset/img/psu-lion.png') no-repeat center/contain;filter:brightness(0) invert(1);opacity:.07;pointer-events:none}
        .hero::after{content:'';position:absolute;left:0;right:0;bottom:0;height:5px;background:linear-gradient(90deg,var(--psu-gold),var(--psu-gold-deep))}
        .brand{color:#fff}
        .brand-logo{position:relative;width:52px;height:52px;border-radius:50%;background:#fff;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;box-shadow:0 0 0 4px rgba(255,255,255,.15)}
        .brand-logo img{width:44px;height:44px;object-fit:contain}
        .brand-logo b{display:none;font:800 .85rem var(--font-heading);color:var(--psu-navy)}
        .brand-logo.nologo img{display:none}.brand-logo.nologo b{display:block}
        .brand .divider-line{box-shadow:none}
        .eyebrow{background:var(--psu-gold);border:none;color:var(--psu-navy);font-weight:800;letter-spacing:.04em;box-shadow:0 8px 22px -8px rgba(240,180,41,.7)}
        .hero h2{color:#fff;text-wrap:balance}
        .hero h2 em{color:var(--psu-gold)}
        .hero .lead{color:rgba(255,255,255,.82)}
        .features{border-top:none;padding-top:0;gap:16px}
        .features li{background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.18);border-radius:var(--radius-lg);padding:20px 12px;backdrop-filter:blur(8px);transition:var(--transition)}
        .features li:hover{background:rgba(255,255,255,.15);transform:translateY(-4px)}
        .features li:not(:last-child)::after{display:none}
        .features .ico{color:var(--psu-gold);width:52px;height:52px;border-radius:50%;background:rgba(240,180,41,.14)}
        .features strong{color:#fff}
        .hero-foot{color:rgba(255,255,255,.6)}

        .register-card{border-top:5px solid var(--psu-gold);box-shadow:0 30px 60px -15px rgba(12,31,74,.28),0 0 0 1px rgba(12,31,74,.05)}
        .user-plus-icon{background:linear-gradient(135deg,var(--psu-navy),var(--psu-blue));width:62px;height:62px;box-shadow:0 12px 26px -10px rgba(12,31,74,.6)}
        .user-plus-icon svg{color:var(--psu-gold)}
        .step-title .ic{background:linear-gradient(135deg,var(--psu-navy),var(--psu-blue));color:var(--psu-gold);box-shadow:0 8px 18px -8px rgba(12,31,74,.5)}
        .stepper .st.done{cursor:pointer}
        .stepper .st.done:hover .dot{transform:scale(1.08)}
        .stepper .line i{background:var(--psu-gold)}
        .form-input{background:#f8fafd;border-color:#dbe3ef}
        .form-input:hover{border-color:#b8c6dc}
        .form-input:focus{background:#fff}
        .form-input.touched:invalid{border-color:#dc2626;background:#fef8f8}
        .form-input.touched:invalid:focus{box-shadow:0 0 0 3px rgba(220,38,38,.15)}
        .radio-pill input:checked + span{background:#eef2fb}
        .btn-primary{box-shadow:0 10px 24px -8px rgba(12,31,74,.55)}
        .btn-primary:disabled{opacity:.7;cursor:wait;transform:none}
        .btn-secondary:hover{background:var(--psu-blue);color:#fff}
        .match-text{font-size:.75rem;font-weight:600;min-height:1.1em}
        .match-text.ok{color:#047857}.match-text.bad{color:#b91c1c}
        .pw-rule{font-size:.78rem;color:var(--text-light)}
        .back-link{display:block;text-align:center;margin-top:14px;font-size:.85rem;font-weight:600;color:var(--text-muted);text-decoration:none}
        .back-link:hover{color:var(--psu-blue)}
        .login-link{padding-top:20px;border-top:1px solid var(--border-light)}

    /* ===================== WEBSITE HERO LOOK =====================
           Same navy panel and stripe as the homepage hero, with a line-drawn
           globe, gold flight paths and a dot pattern (no lion picture). */
        .hero::before{display:none}
        .hero-dots{position:absolute;inset:0;z-index:0;pointer-events:none;opacity:.14;
            background-image:radial-gradient(#fff 1px,transparent 1px);background-size:22px 22px;
            -webkit-mask-image:linear-gradient(to bottom,#000 0%,transparent 70%);mask-image:linear-gradient(to bottom,#000 0%,transparent 70%)}
        .hero-art{position:absolute;z-index:0;pointer-events:none;
            right:-230px;top:-40px;width:min(680px,86%);height:auto;opacity:.95}
        .hero{background:
            radial-gradient(520px 360px at 12% 18%,rgba(29,63,147,.55),transparent 65%),
            radial-gradient(700px 420px at 95% 0%,rgba(240,180,41,.20),transparent 60%),
            radial-gradient(600px 460px at 0% 100%,rgba(29,63,147,.6),transparent 65%),
            linear-gradient(160deg,var(--psu-navy) 0%,#12296b 60%,var(--psu-blue) 140%)}
        .hero::after{height:4px;background:linear-gradient(90deg,var(--psu-navy),var(--psu-blue) 55%,var(--psu-gold));z-index:1}
        .hero-top,.hero-foot{z-index:2}
        .hero-body{position:relative;z-index:2}
        .hero h2,.hero .lead,.brand{text-shadow:0 2px 18px rgba(4,12,34,.8)}
        .features li{background:rgba(12,31,74,.45);border-color:rgba(255,255,255,.20)}
        .features li:hover{background:rgba(12,31,74,.62)}
        body{background:linear-gradient(180deg,#f6f8fc 0%,#eef2f9 100%)}

        @media (max-width:900px){
            .hero{border-radius:0 0 32px 32px;padding-bottom:56px}
            .form-side{margin-top:-24px}
            .hero-art{right:-150px;top:-60px;width:420px;opacity:.6}
        }
        @media (prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}}

        /* ===================== LARGE LION + LOGO (matches the main website) ===================== */
        .hero::before{display:none}
        .hero-seal{position:absolute;top:44px;right:48px;width:112px;height:112px;border-radius:50%;background:#fff;
            display:flex;align-items:center;justify-content:center;box-shadow:0 0 0 6px rgba(255,247,78,.35),0 18px 40px -12px rgba(0,0,0,.5);z-index:2}
        .hero-seal img{width:96px;height:96px;object-fit:contain}
        .hero-lion{position:absolute;right:-40px;bottom:36px;z-index:1}
        .hero-lion .psu-lion{--lion-size:min(520px,40vw)}
        .hero-body{position:relative;z-index:2}
        .features{position:relative;z-index:2}
        .profile-box{border:1px solid #dbe3ef;border-radius:var(--radius);padding:16px 16px 4px;margin:4px 0 16px;background:#fbfcfe}
        .profile-box-title{font:700 .9rem var(--font-heading);color:var(--psu-navy);margin-bottom:12px}
        .profile-box-title span{display:block;font:500 .78rem var(--font-body);color:var(--text-light);margin-top:2px}
        .account-note{background:#fffbea;border:1px solid #f3d36b;border-left:4px solid var(--psu-gold);border-radius:var(--radius-sm);
            padding:12px 14px;font-size:.85rem;color:#5b4a0b;margin-bottom:18px}
        .form-input.no-ic{padding-left:14px}
        @media (max-width:1200px){.hero-lion .psu-lion{--lion-size:34vw}.hero-seal{width:88px;height:88px}.hero-seal img{width:74px;height:74px}}
        @media (max-width:900px){.hero-lion{position:relative;right:auto;bottom:auto;margin:24px auto 0}.hero-lion .psu-lion{--lion-size:min(360px,80vw)}.hero-seal{top:24px;right:24px;width:72px;height:72px}.hero-seal img{width:60px;height:60px}}
        .stepper[hidden],#registerForm[hidden]{display:none!important}
        .alert-success a{color:inherit;font-weight:700}
        .reg-closed{display:flex;gap:12px;align-items:flex-start;margin:8px 0 20px;padding:16px 18px;border-radius:var(--radius,14px);background:#fffbea;border:1px solid #f3d36b;border-left:4px solid var(--psu-gold,#f0b429);color:#5b4a0b}
        .reg-closed svg{flex-shrink:0;margin-top:2px}
        .reg-closed p{margin:0;font-size:.95rem;line-height:1.55}
        /* Phones: the brand row already shows the logo, so the seal would sit on top of the title */
        @media (max-width:600px){.hero-seal{display:none}.hero{padding-top:88px}.hero-top .brand{font-size:1.05rem}.hero-lion .psu-lion{--lion-size:min(240px,62vw)}.hero h2{font-size:2.1rem}}
    </style>
    <link rel="stylesheet" href="../asset/css/responsive.css">
</head>
<body>

<a class="skip-link" href="#step-1">Skip to form</a>

<div class="page">
    <!-- LEFT HERO SECTION -->
    <aside class="hero">
        <svg class="hero-art" viewBox="0 0 660 660" aria-hidden="true" focusable="false"><defs><radialGradient id="lgGlow" cx="50%" cy="45%" r="55%"><stop offset="0" stop-color="#f0b429" stop-opacity=".18"/><stop offset="1" stop-color="#f0b429" stop-opacity="0"/></radialGradient><linearGradient id="lgArc" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#f0b429" stop-opacity=".15"/><stop offset=".5" stop-color="#f6cf6b" stop-opacity=".95"/><stop offset="1" stop-color="#f0b429" stop-opacity=".25"/></linearGradient></defs><circle cx="330" cy="330" r="310" fill="url(#lgGlow)"/><g fill="none" stroke="#ffffff" stroke-opacity=".14" stroke-width="1.2"><circle cx="330" cy="330" r="240" stroke-opacity=".22" stroke-width="1.6"/><ellipse cx="330" cy="330" rx="60.0" ry="240"/><ellipse cx="330" cy="330" rx="120.0" ry="240"/><ellipse cx="330" cy="330" rx="180.0" ry="240"/><ellipse cx="330" cy="330" rx="240.0" ry="240"/><ellipse cx="330" cy="122.2" rx="120.0" ry="19.2"/><ellipse cx="330" cy="210.0" rx="207.8" ry="33.3"/><ellipse cx="330" cy="330.0" rx="240.0" ry="38.4"/><ellipse cx="330" cy="450.0" rx="207.8" ry="33.3"/><ellipse cx="330" cy="537.8" rx="120.0" ry="19.2"/></g><ellipse cx="330" cy="330" rx="288" ry="92.2" fill="none" stroke="#f0b429" stroke-opacity=".22" stroke-width="1.2" transform="rotate(-18 330 330)" stroke-dasharray="2 7" stroke-linecap="round"/><path d="M205,250 Q312.5,110.0 420,190" fill="none" stroke="url(#lgArc)" stroke-width="1.8" stroke-dasharray="5 6" stroke-linecap="round"/><path d="M420,190 Q445.0,215.0 470,380" fill="none" stroke="url(#lgArc)" stroke-width="1.8" stroke-dasharray="5 6" stroke-linecap="round"/><path d="M205,250 Q245.0,387.5 285,445" fill="none" stroke="url(#lgArc)" stroke-width="1.8" stroke-dasharray="5 6" stroke-linecap="round"/><path d="M360,300 Q415.0,280.0 470,380" fill="none" stroke="url(#lgArc)" stroke-width="1.8" stroke-dasharray="5 6" stroke-linecap="round"/><path d="M285,445 Q322.5,302.5 360,300" fill="none" stroke="url(#lgArc)" stroke-width="1.8" stroke-dasharray="5 6" stroke-linecap="round"/><circle cx="205" cy="250" r="11" fill="#f0b429" fill-opacity=".14"/><circle cx="205" cy="250" r="4.2" fill="#f6cf6b"/><circle cx="420" cy="190" r="11" fill="#f0b429" fill-opacity=".14"/><circle cx="420" cy="190" r="4.2" fill="#f6cf6b"/><circle cx="470" cy="380" r="11" fill="#f0b429" fill-opacity=".14"/><circle cx="470" cy="380" r="4.2" fill="#f6cf6b"/><circle cx="285" cy="445" r="11" fill="#f0b429" fill-opacity=".14"/><circle cx="285" cy="445" r="4.2" fill="#f6cf6b"/><circle cx="360" cy="300" r="11" fill="#f0b429" fill-opacity=".14"/><circle cx="360" cy="300" r="4.2" fill="#f6cf6b"/><g transform="translate(318 168) rotate(12) scale(1.05)" fill="#ffffff" fill-opacity=".9"><path d="M-14 0 L6 -2 L13 -9 L16 -9 L12 -1 L18 0 L12 1 L16 9 L13 9 L6 2 L-14 0 Z"/><path d="M-14 0 L-18 -5 L-16 -5 L-10 -1 Z M-14 0 L-18 5 L-16 5 L-10 1 Z"/></g></svg>
        <span class="hero-dots" aria-hidden="true"></span>
        <div class="hero-top">
            <a href="website.php" class="brand">
                <span class="brand-logo"><img src="../asset/img/psu_logo.png" alt="PSU logo" onerror="this.parentNode.classList.add('nologo')"><b>PSU</b></span>
                <div class="divider-line"></div>
                PSU Internationalization
            </a>
        </div>

        <div class="hero-body">
            <div class="eyebrow"><i></i> Student, Faculty &amp; Staff Mobility Portal</div>
            <h2>Your journey to the <em>world</em> starts here.</h2>
            <p class="lead">Create your account to explore international exchange, study abroad, and global learning programs offered by Pangasinan State University.</p>

            <ul class="features">
                <li>
                    <div class="ico"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 2L11 13M22 2l-7 20-4-9-9-4 20-7z"/></svg></div>
                    <div><strong>Explore<br>Programs</strong></div>
                </li>
                <li>
                    <div class="ico"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg></div>
                    <div><strong>Build<br>Global Connections</strong></div>
                </li>
                <li>
                    <div class="ico"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15 15 0 0 1 0 20M12 2a15 15 0 0 0 0 20"/></svg></div>
                    <div><strong>Broaden<br>Your Horizons</strong></div>
                </li>
            </ul>
        </div>

        <div class="hero-seal"><img src="../asset/img/psu_logo.png" alt="Pangasinan State University seal"></div>
        <div class="hero-lion"><?= psu_lion() ?></div>

        <div class="hero-foot">&copy; <?= date('Y') ?> Pangasinan State University &middot; Internationalization Office</div>
    </aside>

    <!-- RIGHT FORM CARD -->
    <main class="form-side">
        <div class="register-card">
            <div class="register-header">
                <div class="user-plus-icon">
                    <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg>
                </div>
                <h1>Create Account</h1>
                <p><?= $registrationOpen ? 'Join PSU Internationalization to apply for global programs' : 'Registration is closed' ?></p>
            </div>

            <?php if (!$registrationOpen): ?>
            <div class="reg-closed" role="status">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                <p><?= e(registration_closed_message()) ?></p>
            </div>
            <?php else: ?>
            <!-- Stepper -->
            <div class="stepper" id="stepper"<?= $reg_verify !== null ? ' hidden' : '' ?>>
                <div class="st" data-s="1"><div class="dot"><span>1</span></div><div class="lbl">Personal</div></div>
                <div class="line"><i></i></div>
                <div class="st" data-s="2"><div class="dot"><span>2</span></div><div class="lbl">Role &amp; Profile</div></div>
                <div class="line"><i></i></div>
                <div class="st" data-s="3"><div class="dot"><span>3</span></div><div class="lbl">Account</div></div>
                <div class="line"><i></i></div>
                <div class="st" data-s="4"><div class="dot"><span>4</span></div><div class="lbl">Security</div></div>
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

            <form method="POST" action="register.php" id="registerForm" novalidate<?= $reg_verify !== null ? ' hidden' : '' ?>>

                <!-- STEP 1: PERSONAL INFO -->
                <div class="form-step <?= ($reg_step === 1) ? 'active' : '' ?>" id="step-1">
                    <div class="step-title"><div class="ic"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg></div><div><h3>Personal information</h3><p>Step 1 of 4 &middot; Tell us about yourself</p></div></div>

                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">First Name *</label>
                            <div class="input-wrap">
                                <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                                <input class="form-input" type="text" name="first_name" placeholder="Enter your first name" required value="<?= e($reg_first_name) ?>">
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Last Name *</label>
                            <div class="input-wrap">
                                <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                                <input class="form-input" type="text" name="last_name" placeholder="Enter your last name" required value="<?= e($reg_last_name) ?>">
                            </div>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Sex *</label>
                            <div class="input-wrap">
                                <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="10" r="4"/><path d="M12 14v7M8 18h8M19 5l-3 3M17 3l2 2"/></svg>
                                <select class="form-input" name="sex" required>
                                    <option value="">Select sex</option>
                                    <option value="Male" <?= $reg_sex === 'Male' ? 'selected' : '' ?>>Male</option>
                                    <option value="Female" <?= $reg_sex === 'Female' ? 'selected' : '' ?>>Female</option>
                                    <option value="Prefer not to say" <?= $reg_sex === 'Prefer not to say' ? 'selected' : '' ?>>Prefer not to say</option>
                                </select>
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Date of Birth *</label>
                            <div class="input-wrap">
                                <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
                                <input class="form-input" type="date" name="date_of_birth" required value="<?= e($reg_dob) ?>" max="<?= date('Y-m-d') ?>">
                            </div>
                        </div>
                    </div>

                    <div class="form-actions" style="justify-content: flex-end;">
                        <button type="button" class="btn-primary" onclick="nextStep(2, 1)">Next &rarr;</button>
                    </div>
                </div>

                <!-- STEP 2: CLASSIFICATION, CAMPUS & PROFILE -->
                <div class="form-step <?= ($reg_step === 2) ? 'active' : '' ?>" id="step-2">
                    <div class="step-title"><div class="ic"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 21h18M5 21V10l7-5 7 5v11M9 21v-6h6v6"/></svg></div><div><h3>Your role at PSU</h3><p>Step 2 of 4 &middot; Classification, campus and profile</p></div></div>

                    <div class="form-group">
                        <label class="form-label">I am a... *</label>
                        <div class="radio-group">
                            <?php foreach ($accountTypes as $typeValue => $typeLabel): ?>
                                <label class="radio-pill"><input type="radio" name="account_type" value="<?= e($typeValue) ?>" <?= $reg_account_type === $typeValue ? 'checked' : '' ?> onclick="toggleAccountType(this.value)" required><span><?= e($typeLabel) ?></span></label>
                            <?php endforeach; ?>
                        </div>
                        <div class="type-hint" id="typeHint"></div>
                    </div>

                    <!-- Student number / employee number: one account per number -->
                    <div class="form-group">
                        <label class="form-label" id="idLabel">Student Number *</label>
                        <div class="input-wrap">
                            <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><circle cx="8" cy="12" r="2.5"/><path d="M13 10h5M13 14h4"/></svg>
                            <input class="form-input" type="text" name="id_number" id="id_number" maxlength="30" required
                                   pattern="[A-Za-z0-9][A-Za-z0-9\-]{3,29}" autocapitalize="characters" spellcheck="false" autocomplete="off"
                                   placeholder="e.g. 21-UR-0001" value="<?= e($reg_id_number) ?>">
                        </div>
                        <div class="type-hint" id="idHint">As printed on your PSU ID. Letters, numbers and dashes only. One account per number.</div>
                    </div>

                    <!-- Campus comes first; it decides which programs are listed. -->
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">PSU Campus *</label>
                            <select class="form-input no-ic" name="campus_id" id="campus_id" required onchange="filterPrograms()">
                                <option value="">Select your campus</option>
                                <?php foreach ($campuses as $campusId => $campusName): ?>
                                    <option value="<?= (int)$campusId ?>" <?= $reg_campus_id === (int)$campusId ? 'selected' : '' ?>><?= e($campusName) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <!-- STUDENT / TEACHING: program offered on the selected campus -->
                        <div class="form-group" id="program-field">
                            <label class="form-label" id="programLabel">Program *</label>
                            <select class="form-input no-ic" name="program" id="program" disabled>
                                <option value="">Select a campus first</option>
                            </select>
                        </div>
                    </div>

                    <div class="profile-box">
                        <div class="profile-box-title">Profile details <span>Type these in as they appear on your PSU records.</span></div>
                        <div class="form-row">
                            <div class="form-group" style="grid-column: 1 / -1;">
                                <label class="form-label" id="departmentLabel">Department *</label>
                                <input class="form-input no-ic" type="text" name="department" id="department" maxlength="150" placeholder="e.g. College of Engineering" value="<?= e($reg_department) ?>">
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label class="form-label" id="positionLabel">Position / Role *</label>
                                <input class="form-input no-ic" type="text" name="position" id="position" maxlength="150" placeholder="e.g. Instructor I, Program Chair" value="<?= e($reg_position) ?>">
                            </div>
                            <div class="form-group">
                                <label class="form-label" id="officeLabel">Office / Unit</label>
                                <input class="form-input no-ic" type="text" name="office" id="office" maxlength="150" placeholder="e.g. Registrar's Office" value="<?= e($reg_office) ?>">
                            </div>
                        </div>
                        <div class="form-row">
                            <!-- STUDENT -->
                            <div class="form-group" id="year-field">
                                <label class="form-label">Year Level *</label>
                                <select class="form-input no-ic" name="year_level" id="student_year">
                                    <option value="">Select</option>
                                    <?php foreach ($yearLevels as $level): ?>
                                        <option value="<?= e($level) ?>" <?= $reg_year_level === $level ? 'selected' : '' ?>><?= e($level) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <!-- TEACHING -->
                            <div class="form-group" id="rank-field">
                                <label class="form-label">Academic Rank *</label>
                                <select class="form-input no-ic" name="faculty_rank" id="faculty_rank">
                                    <option value="">Select</option>
                                    <?php foreach ($facultyRanks as $rank): ?>
                                        <option value="<?= e($rank) ?>" <?= $reg_faculty_rank === $rank ? 'selected' : '' ?>><?= e($rank) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Term <span class="opt">(Optional)</span></label>
                                <input class="form-input no-ic" type="text" name="term" placeholder="1st Sem 2026" value="<?= e($reg_term) ?>">
                            </div>
                        </div>
                    </div>

                    <div class="form-actions">
                        <button type="button" class="btn-secondary" onclick="nextStep(1)">&larr; Back</button>
                        <button type="button" class="btn-primary" onclick="nextStep(3, 2)">Next &rarr;</button>
                    </div>
                </div>

                <!-- STEP 3: ACCOUNT (one email is required, the other optional) -->
                <div class="form-step <?= ($reg_step === 3) ? 'active' : '' ?>" id="step-3">
                    <div class="step-title"><div class="ic"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M22 7l-10 6L2 7"/></svg></div><div><h3>Your account</h3><p>Step 3 of 4 &middot; One email is enough to sign in</p></div></div>

                    <div class="account-note" role="note">
                        <strong>No institutional account yet?</strong> That's fine. Enter at least <em>one</em> email below.
                        If you give your PSU email, it is your login; otherwise your personal email is.
                    </div>

                    <div class="form-group">
                        <label class="form-label">PSU Institutional Email <span class="opt">(Optional if you give a personal email)</span></label>
                        <div class="input-wrap">
                            <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M22 7l-10 6L2 7"/></svg>
                            <input class="form-input" type="email" name="email" id="institutional_email" autocomplete="email" autocapitalize="off" spellcheck="false" placeholder="juan.delacruz@<?= e(PSU_EMAIL_DOMAIN) ?>" maxlength="150" value="<?= e($reg_email) ?>">
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Personal Email <span class="opt">(Optional if you give a PSU email)</span></label>
                        <div class="input-wrap">
                            <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M22 7l-10 6L2 7"/></svg>
                            <input class="form-input" type="email" name="alternate_email" id="personal_email" autocapitalize="off" spellcheck="false" placeholder="juan.delacruz@gmail.com" maxlength="150" value="<?= e($reg_alt_email) ?>">
                        </div>
                        <div class="type-hint" id="loginHint" aria-live="polite"></div>
                    </div>

                    <div class="form-actions">
                        <button type="button" class="btn-secondary" onclick="nextStep(2)">&larr; Back</button>
                        <button type="button" class="btn-primary" onclick="nextStep(4, 3)">Next &rarr;</button>
                    </div>
                </div>

                <!-- STEP 4: SECURITY -->
                <div class="form-step <?= ($reg_step === 4) ? 'active' : '' ?>" id="step-4">
                    <div class="step-title"><div class="ic"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg></div><div><h3>Secure your account</h3><p>Step 4 of 4 &middot; Create a password</p></div></div>

                    <div class="form-group">
                        <label class="form-label">Password *</label>
                        <div class="input-wrap">
                            <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                            <input class="form-input" type="password" name="password" id="pw" placeholder="Create a password" required minlength="8" autocomplete="new-password" style="padding-right:46px;">
                            <button type="button" class="toggle-pw" onclick="togglePw()" aria-label="Show or hide password" aria-pressed="false">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                            </button>
                        </div>
                        <div class="strength" id="strength"><i></i><i></i><i></i><i></i></div>
                        <div class="strength-text" id="strengthText"></div>
                        <div class="pw-rule">Use at least 8 characters. Mix letters, numbers and symbols for a stronger password.</div>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Confirm Password *</label>
                        <div class="input-wrap">
                            <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                            <input class="form-input" type="password" name="confirm_password" id="pw2" placeholder="Confirm password" required autocomplete="new-password" style="padding-right:46px;">
                             <button type="button" class="toggle-pw" onclick="togglePw()" aria-label="Show or hide password">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                            </button>
                        </div>
                        <div class="match-text" id="matchText" aria-live="polite"></div>
                    </div>

                    <label class="checkbox-group">
                        <input type="checkbox" name="agree_terms" required>
                        <span>I agree to the <a href="#">Terms and Conditions</a> and <a href="#">Privacy Policy</a>.</span>
                    </label>

                    <div class="form-actions">
                        <button type="button" class="btn-secondary" onclick="nextStep(3)">&larr; Back</button>
                        <button type="submit" class="btn-primary" id="submitBtn" onclick="return validateFinal()">Register Account &rarr;</button>
                    </div>
                </div>

            </form>
            <?php endif; ?>

            <div class="login-link">
                Already have an account? <a href="user_login.php">Log in</a>
            </div>
            <a class="back-link" href="website.php">&larr; Back to programs</a>

        </div>
    </main>
</div>

<?php if ($registrationOpen): ?>
<script>
    const stepNodes = document.querySelectorAll('#stepper .st');
    const lineNodes = document.querySelectorAll('#stepper .line');

    function updateStepper(step) {
        stepNodes.forEach(node => {
            const s = Number(node.dataset.s);
            node.classList.toggle('active', s === step);
            node.classList.toggle('done', s < step);
            node.setAttribute('role', s < step ? 'button' : 'presentation');
            node.setAttribute('tabindex', s < step ? '0' : '-1');
            node.setAttribute('aria-current', s === step ? 'step' : 'false');
        });
        lineNodes.forEach((line, i) => line.classList.toggle('fill', i + 1 < step));
    }

    function validateStep(n) {
        // Visible fields only; this also catches custom rules such as "one email is required".
        const inputs = document.getElementById('step-' + n).querySelectorAll('input, select');
        for (const input of inputs) {
            if (input.type !== 'radio' && input.offsetParent === null) continue;
            if (!input.checkValidity()) { input.reportValidity(); return false; }
        }
        return true;
    }

    function nextStep(step, validateFrom = null) {
        if (validateFrom !== null && !validateStep(validateFrom)) return;
        document.querySelectorAll('.form-step').forEach(el => el.classList.remove('active'));
        document.getElementById('step-' + step).classList.add('active');
        updateStepper(step);
        const card = document.querySelector('.register-card');
        if (card && card.getBoundingClientRect().top < 0) card.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    // Completed steps in the stepper are clickable
    stepNodes.forEach(node => {
        const go = () => { if (node.classList.contains('done')) nextStep(Number(node.dataset.s)); };
        node.addEventListener('click', go);
        node.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); go(); } });
    });

    // Enter moves to the next step instead of submitting early
    document.getElementById('registerForm').addEventListener('keydown', e => {
        const t = e.target;
        if (e.key !== 'Enter' || t.tagName !== 'INPUT' || t.type === 'checkbox' || t.type === 'radio') return;
        const n = Number(t.closest('.form-step').id.split('-')[1]);
        if (n < 4) { e.preventDefault(); nextStep(n + 1, n); }
    });

    // Prevent double submits
    document.getElementById('registerForm').addEventListener('submit', () => {
        const b = document.getElementById('submitBtn');
        b.disabled = true; b.textContent = 'Creating account…';
    });
    window.addEventListener('pageshow', e => {
        if (!e.persisted) return;
        const b = document.getElementById('submitBtn');
        b.disabled = false; b.innerHTML = 'Register Account &rarr;';
    });

    function validateFinal() {
        for (let n = 1; n <= 4; n++) {
            if (!validateStep(n)) { nextStep(n); validateStep(n); return false; }
        }
        return true;
    }

    function togglePw() {
        const pw = document.getElementById('pw');
        const pw2 = document.getElementById('pw2');
        const type = pw.type === 'password' ? 'text' : 'password';
        pw.type = type; pw2.type = type;
        document.querySelectorAll('.toggle-pw').forEach(b => b.setAttribute('aria-pressed', String(type === 'text')));
    }

    document.getElementById('pw').addEventListener('input', function () {
        const v = this.value;
        let score = 0;
        if (v.length >= 8) score++;
        if (/[A-Z]/.test(v) && /[a-z]/.test(v)) score++;
        if (/\d/.test(v)) score++;
        if (/[^A-Za-z0-9]/.test(v)) score++;
        const colors = ['#ef4444', '#f59e0b', '#84cc16', '#10b981'];
        const labels = ['Weak', 'Fair', 'Good', 'Strong'];
        document.querySelectorAll('#strength i').forEach((bar, i) => {
            bar.style.background = (v && i < score) ? colors[score - 1] : '';
        });
        document.getElementById('strengthText').textContent = v ? labels[Math.max(score - 1, 0)] : '';
    });

    const TYPE_HINTS = {
        'Student': 'Enrolled PSU students applying for exchange, internship, research or training programs.',
        'Faculty': 'Teaching personnel (instructors and professors).',
        'Non-teaching': 'Administrative and support staff. Type your office/unit and position.'
    };
    const ID_PLACEHOLDER = { 'Student': 'e.g. 21-UR-0001', 'Faculty': 'e.g. PSU-2015-0123', 'Non-teaching': 'e.g. PSU-2015-0123' };

    // campus_id => [program names], from the degree_programs table.
    const PROGRAMS_BY_CAMPUS = <?= json_encode((object)$programsByCampus, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const EMAIL_DOMAIN = <?= json_encode('@' . PSU_EMAIL_DOMAIN) ?>;
    let selectedProgram = <?= json_encode($reg_program, JSON_HEX_TAG) ?>;
    let currentType = 'Student';

    // The program list stays locked until a campus is chosen, then shows only that campus's programs.
    function filterPrograms() {
        const campusId = document.getElementById('campus_id').value;
        const select = document.getElementById('program');
        if (select.value) selectedProgram = select.value;

        select.innerHTML = '';
        const programs = campusId ? (PROGRAMS_BY_CAMPUS[campusId] || []) : [];
        const placeholder = new Option(
            !campusId ? 'Select a campus first'
                : (programs.length ? 'Select' : 'No programs listed for this campus'), '');
        select.add(placeholder);
        programs.forEach(name => select.add(new Option(name, name, false, name === selectedProgram)));
        select.disabled = !campusId || programs.length === 0;
        select.required = currentType !== 'Non-teaching';
    }

    function showField(id, visible, requiredInputId = null) {
        document.getElementById(id).style.display = visible ? '' : 'none';
        if (requiredInputId) document.getElementById(requiredInputId).required = visible;
    }

    function setLabel(id, text, required) {
        document.getElementById(id).innerHTML = text + (required ? ' *' : ' <span class="opt">(Optional)</span>');
    }

    function toggleAccountType(type) {
        currentType = type;
        const isStudent = type === 'Student';
        const isFaculty = type === 'Faculty';
        const isNonTeaching = type === 'Non-teaching';

        showField('program-field', !isNonTeaching, 'program');
        showField('year-field', isStudent, 'student_year');
        showField('rank-field', isFaculty, 'faculty_rank');

        // Typed profile fields: which are required depends on the classification.
        document.getElementById('department').required = !isNonTeaching;
        document.getElementById('office').required = isNonTeaching;
        document.getElementById('position').required = !isStudent;
        setLabel('departmentLabel', isStudent ? 'Department / College' : 'Department', !isNonTeaching);
        setLabel('officeLabel', 'Office / Unit', isNonTeaching);
        setLabel('positionLabel', 'Position / Role', !isStudent);
        setLabel('idLabel', isStudent ? 'Student Number' : 'Employee Number', true);
        document.getElementById('id_number').placeholder = ID_PLACEHOLDER[type] || '';
        document.getElementById('position').placeholder = isStudent ? 'e.g. Student, Class President'
            : (isFaculty ? 'e.g. Instructor I, Program Chair' : 'e.g. Administrative Officer II');

        document.getElementById('programLabel').textContent = (isFaculty ? 'Program you teach in' : 'Program') + ' *';
        document.getElementById('typeHint').textContent = TYPE_HINTS[type] || '';
        filterPrograms();
    }

    // Student / employee number: capital letters, no spaces, clear message when the format is wrong
    (function () {
        const idInput = document.getElementById('id_number');
        const check = () => {
            idInput.value = idInput.value.toUpperCase().replace(/\s+/g, '');
            const word = currentType === 'Student' ? 'student number' : 'employee number';
            idInput.setCustomValidity(idInput.value && !/^[A-Z0-9][A-Z0-9-]{3,29}$/.test(idInput.value)
                ? 'Your ' + word + ' should be 4 to 30 letters, numbers and dashes only.' : '');
        };
        idInput.addEventListener('input', check);
        idInput.addEventListener('blur', check);
    })();

    // One account is required: the PSU email or a personal email. The PSU email must be on the PSU domain.
    function checkEmails() {
        const inst = document.getElementById('institutional_email');
        const pers = document.getElementById('personal_email');
        const v = inst.value.trim().toLowerCase(), p = pers.value.trim();
        inst.setCustomValidity(v && !v.endsWith(EMAIL_DOMAIN)
            ? 'The institutional email must end in ' + EMAIL_DOMAIN + '. Put any other address under Personal Email.' : '');
        pers.setCustomValidity(!v && !p ? 'Enter your PSU email or a personal email. One of them is enough.'
            : (v && p && v === p.toLowerCase() ? 'Your personal email must be different from your institutional email.' : ''));
        document.getElementById('loginHint').textContent = v ? 'You will log in with ' + inst.value.trim() + '.'
            : (p ? 'You will log in with ' + p + '.' : '');
    }
    document.getElementById('institutional_email').addEventListener('input', checkEmails);
    document.getElementById('personal_email').addEventListener('input', checkEmails);

    // Live "passwords match" feedback
    function checkMatch() {
        const a = document.getElementById('pw'), b = document.getElementById('pw2'), t = document.getElementById('matchText');
        if (!b.value) { t.textContent = ''; t.className = 'match-text'; b.setCustomValidity(''); return; }
        const ok = a.value === b.value;
        t.textContent = ok ? '✓ Passwords match' : 'Passwords do not match';
        t.className = 'match-text ' + (ok ? 'ok' : 'bad');
        b.setCustomValidity(ok ? '' : 'Passwords do not match.');
    }
    document.getElementById('pw').addEventListener('input', checkMatch);
    document.getElementById('pw2').addEventListener('input', checkMatch);

    // Link labels to fields; mark fields "touched" after the user leaves them (inline error styling)
    document.querySelectorAll('.form-group').forEach(g => {
        const l = g.querySelector('label.form-label');
        const f = g.querySelector('input:not([type=radio]):not([type=checkbox]), select');
        if (l && f) { if (!f.id) f.id = 'f_' + f.name; l.htmlFor = f.id; }
    });
    document.querySelectorAll('.form-input').forEach(el => {
        el.addEventListener('blur', () => el.classList.add('touched'));
        el.addEventListener('change', () => el.classList.add('touched'));
    });

    document.addEventListener('DOMContentLoaded', () => {
        updateStepper(<?= (int)$reg_step ?>);
        toggleAccountType(<?= json_encode($reg_account_type) ?>);
        checkEmails();
    });
</script>
<?php endif; ?>

</body>
</html>