<?php
if (!isset($pdo, $userId, $user) || !($pdo instanceof PDO)) {
    header('Location: dashboard.php?page=profile');
    exit;
}

require_once __DIR__ . '/../config/participant_profile.php';
/* Only known tabs: any other value used to show an empty page */
$profileTabs = ['profile', 'security', 'notifications', 'danger'];
$activeTab = is_string($_GET['tab'] ?? null) && in_array($_GET['tab'], $profileTabs, true) ? $_GET['tab'] : 'profile';

// The participant classification is chosen at registration; the profile shows the matching fields.
$accountTypes    = participant_types();
$participantType = participant_type_key($user['account_type'] ?? '') ?: 'Student';
$isStudent       = $participantType === 'Student';
$isFaculty       = $participantType === 'Faculty';
$isNonTeaching   = $participantType === 'Non-teaching';
$yearLevels      = psu_year_levels();
$facultyRanks    = psu_faculty_ranks();

$campuses = [];
$programsByCampus = [];
try {
    $campuses = psu_active_campuses($pdo);
    $programsByCampus = psu_programs_by_campus($pdo);
} catch (PDOException $e) {
    error_log('profile: campus lookup failed: ' . $e->getMessage());
}

$saved = false;
$errors = [];
$successMsg = '';

/* =========================================================
   HANDLE FORM SUBMISSIONS
   ========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!checkCsrf()) {
        $errors[] = 'Your session expired. Please refresh the page and try again.';
    } else {
        $action = $_POST['action'] ?? 'update_profile';

        /* --- 1. UPDATE PROFILE --- */
        if ($action === 'update_profile') {
            $field = static function (string $key): string {
                $v = $_POST[$key] ?? '';
                return is_string($v) ? trim($v) : '';
            };
            $first         = $field('first_name');
            $middle        = $field('middle_name');
            $last          = $field('last_name');
            $suffix        = $field('suffix');
            $contact       = $field('contact');
            $birthdate     = $field('birthdate');
            $sex           = $field('sex');
            $altEmail      = $field('alternate_email');
            $campusId      = (int)$field('campus_id');
            $program       = $field('program');
            $office        = $field('office');
            $department    = $field('department');
            $idNumber      = $field('id_number');
            $yearLevel     = $field('year_level');
            $facultyRank   = $field('faculty_rank');
            $position      = $field('position');

            if ($first === '') $errors[] = 'First name is required.';
            if ($last === '')  $errors[] = 'Last name is required.';
            if (mb_strlen($first) > 100 || mb_strlen($middle) > 100 || mb_strlen($last) > 100) {
                $errors[] = 'Names must be 100 characters or fewer.';
            }
            if (mb_strlen($suffix) > 20) $errors[] = 'Suffix must be 20 characters or fewer.';
            if (mb_strlen($contact) > 20) $errors[] = 'Contact number must be 20 characters or fewer.';
            if ($sex !== '' && !in_array($sex, ['Male', 'Female', 'Prefer not to say'], true)) {
                $errors[] = 'Select a valid sex.';
            }
            if ($birthdate !== '') {
                $d = DateTime::createFromFormat('!Y-m-d', $birthdate);
                if (!$d || $d->format('Y-m-d') !== $birthdate || $d > new DateTime()) {
                    $errors[] = 'Enter a valid birthdate.';
                }
            }

            // The other email on the account is optional (the login email itself cannot change here).
            if ($altEmail !== '') {
                if (!filter_var($altEmail, FILTER_VALIDATE_EMAIL) || mb_strlen($altEmail) > 150) {
                    $errors[] = 'Enter a valid email address.';
                } elseif (strcasecmp($altEmail, (string)($user['email'] ?? '')) === 0) {
                    $errors[] = 'The second email must be different from your login email.';
                } else {
                    $dupe = $pdo->prepare('SELECT 1 FROM users WHERE (email = ? OR alternate_email = ?) AND id <> ? LIMIT 1');
                    $dupe->execute([$altEmail, $altEmail, $userId]);
                    if ($dupe->fetchColumn()) $errors[] = 'That email already belongs to another account.';
                }
            }

            // Campus first; students and teaching staff pick a program offered on that campus.
            if (!isset($campuses[$campusId])) {
                $errors[] = 'Select your PSU campus.';
            } elseif (!$isNonTeaching && !psu_campus_offers($programsByCampus, $campusId, $program)) {
                $errors[] = 'Select a program offered at ' . $campuses[$campusId] . '.';
            }

            // Department, office/unit and position/role are typed in.
            if (mb_strlen($department) > 150 || mb_strlen($office) > 150 || mb_strlen($position) > 150) {
                $errors[] = 'Department, office/unit and position/role must be 150 characters or fewer.';
            }
            if (!$isNonTeaching && $department === '') $errors[] = 'Type your department.';
            if ($isNonTeaching && $office === '')      $errors[] = 'Type your office/unit.';
            if (!$isStudent && $position === '')       $errors[] = 'Type your position/role.';
            if ($idNumber === '' || mb_strlen($idNumber) > 30) {
                $errors[] = 'Enter your ' . strtolower(psu_id_label($participantType)) . ' (30 characters max).';
            } else {
                /* Sir Kim: no duplicate student / employee numbers. Compared without spaces and case. */
                $idCol = $isStudent ? 'student_id_number' : 'employee_id_number';
                try {
                    $dupeId = $pdo->prepare("SELECT 1 FROM users WHERE id <> ? AND UPPER(REPLACE($idCol, ' ', '')) = UPPER(REPLACE(?, ' ', '')) LIMIT 1");
                    $dupeId->execute([$userId, $idNumber]);
                    if ($dupeId->fetchColumn()) {
                        $errors[] = 'That ' . strtolower(psu_id_label($participantType)) . ' is already used by another account. Check the number, or contact the office if it is yours.';
                    }
                } catch (PDOException $e) {
                    error_log('profile: id number duplicate check: ' . $e->getMessage());
                }
            }
            if ($isStudent && !in_array($yearLevel, $yearLevels, true)) {
                $errors[] = 'Select your year level.';
            }
            if ($isFaculty && !in_array($facultyRank, $facultyRanks, true)) {
                $errors[] = 'Select your academic rank.';
            }

            if (!$errors) {
                $hasOffice = psu_has_office_column($pdo);
                $stmt = $pdo->prepare("
                    UPDATE users
                    SET first_name = ?, middle_name = ?, last_name = ?, suffix = ?,
                        contact = ?, birthdate = ?, sex = ?, alternate_email = ?,
                        campus_id = ?, department = ?, program = ?, year_level = ?,
                        faculty_rank = ?, designation = ?, student_id_number = ?, employee_id_number = ?"
                        . ($hasOffice ? ', office_unit = ?' : '') . "
                    WHERE id = ?
                ");
                $values = [
                    $first, $middle !== '' ? $middle : null, $last, $suffix !== '' ? $suffix : null,
                    $contact !== '' ? $contact : null, $birthdate !== '' ? $birthdate : null,
                    $sex !== '' ? $sex : null, $altEmail !== '' ? $altEmail : null,
                    $campusId,
                    // Without the office_unit column, a non-teaching office stays in department (older schema).
                    $hasOffice ? ($department !== '' ? $department : null) : ($isNonTeaching ? $office : $department),
                    $isNonTeaching ? null : $program,
                    $isStudent ? $yearLevel : null,
                    $isFaculty ? $facultyRank : null,
                    $position !== '' ? $position : null,
                    $isStudent ? $idNumber : null,
                    $isStudent ? null : $idNumber,
                ];
                if ($hasOffice) $values[] = $office !== '' ? $office : null;
                $values[] = $userId;
                $stmt->execute($values);

                $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
                $stmt->execute([$userId]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);
                $_SESSION['first_name'] = $first;
                $saved = true;
                $successMsg = 'Profile updated successfully.';
            }
        }

        /* --- 2. UPDATE PASSWORD --- */
        if ($action === 'update_password') {
            $activeTab = 'security';
            $current = $_POST['current_password'] ?? '';
            $new     = $_POST['new_password'] ?? '';
            $confirm = $_POST['confirm_password'] ?? '';

            if ($current === '' || $new === '' || $confirm === '') {
                $errors[] = 'Please complete all password fields.';
            } else {
                $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
                $stmt->execute([$userId]);
                $hash = $stmt->fetchColumn();

                if (!is_string($hash) || !password_verify($current, $hash)) {
                    $errors[] = 'Your current password is incorrect.';
                } elseif (mb_strlen($new) < 8) {
                    $errors[] = 'New password must be at least 8 characters long.';
                } elseif ($new !== $confirm) {
                    $errors[] = 'New passwords do not match.';
                } elseif (hash_equals($current, $new)) {
                    $errors[] = 'Choose a new password that is different from your current one.';
                } else {
                    $stmt = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
                    $stmt->execute([password_hash($new, PASSWORD_DEFAULT), $userId]);
                    session_regenerate_id(true);   // new session id after a credential change
                    $successMsg = 'Password updated successfully.';
                }
            }
        }

        /* --- 3 & 4. Danger zone: confirm with the current password (and "DELETE" to delete).
           A browser confirm() alone let anyone at an unlocked, logged-in computer remove the account. */
        if ($action === 'deactivate_account' || $action === 'delete_account') {
            $activeTab = 'danger';
            $dzPassword = is_string($_POST['danger_password'] ?? null) ? $_POST['danger_password'] : '';
            $st = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
            $st->execute([$userId]);
            $dzHash = $st->fetchColumn();
            if ($dzPassword === '' || !is_string($dzHash) || !password_verify($dzPassword, $dzHash)) {
                $errors[] = 'Enter your current password to confirm.';
                $action = '';
            } elseif ($action === 'delete_account' && trim((string)($_POST['delete_confirm'] ?? '')) !== 'DELETE') {
                $errors[] = 'Type DELETE in capital letters to confirm that you want to delete your account.';
                $action = '';
            }
        }

        /* --- 3. DEACTIVATE ACCOUNT --- */
        if ($action === 'deactivate_account') {
            $activeTab = 'danger';
            try {
                $stmt = $pdo->prepare("UPDATE users SET status = 'inactive' WHERE id = ?");
                $stmt->execute([$userId]);
                session_destroy();
                header('Location: ../public/user_login.php?msg=account_deactivated');
                exit;
            } catch (PDOException $e) {
                $errors[] = 'Could not deactivate account. Please contact support.';
            }
        }

        /* --- 4. DELETE ACCOUNT --- */
        if ($action === 'delete_account') {
            $activeTab = 'danger';
            try {
                $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
                $stmt->execute([$userId]);
                session_destroy();
                header('Location: ../public/user_login.php?msg=account_deleted');
                exit;
            } catch (PDOException $e) {
                $errors[] = 'Could not delete account. Please contact support.';
            }
        }
    }
}

$fullName = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
/* mb_ functions so names like "Ñino" do not produce a broken character */
$initials = mb_strtoupper(mb_substr((string)($user['first_name'] ?? 'A'), 0, 1) . mb_substr((string)($user['last_name'] ?? ''), 0, 1));
$profileNotifications = [];
if (isset($pdo, $userId)) {
    $notificationStmt = $pdo->prepare("
        SELECT id, type, title, message, is_read, created_at
        FROM notifications
        WHERE user_id = ?
        ORDER BY created_at DESC
        LIMIT 20
    ");
    $notificationStmt->execute([$userId]);
    $profileNotifications = $notificationStmt->fetchAll(PDO::FETCH_ASSOC);
}

/* ---------- View helpers ---------- */
$svg = static function (string $paths): string {
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths . '</svg>';
};
$icon = [
    'user'     => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
    'hash'     => '<path d="M4 9h16M4 15h16M10 3L8 21M16 3l-2 18"/>',
    'mail'     => '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="M22 7l-10 6L2 7"/>',
    'phone'    => '<path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/>',
    'calendar' => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
    'sex'      => '<circle cx="12" cy="10" r="4"/><path d="M12 14v7M8 18h8"/>',
    'building' => '<path d="M3 21h18M5 21V10l7-5 7 5v11M9 21v-6h6v6"/>',
    'cap'      => '<path d="M22 10L12 5 2 10l10 5 10-5z"/><path d="M6 12v5c3 2 9 2 12 0v-5"/>',
    'id'       => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="11" r="2"/><path d="M15 9h3M15 13h3M6 17c.5-2 2-3 3-3s2.5 1 3 3"/>',
    'brief'    => '<rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/>',
    'layers'   => '<path d="M4 19h16M4 15h16M4 11h16M4 7h16"/>',
    'star'     => '<path d="M12 2l3 7h7l-5.5 4 2 7-6.5-4.5L5.5 20l2-7L2 9h7z"/>',
    'lock'     => '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
];

/* Profile completeness: the details the Apply form needs */
$campusName = $campuses[(int)($user['campus_id'] ?? 0)] ?? '';
$completeChecks = [
    'Contact number' => trim((string)($user['contact'] ?? '')) !== '',
    'Birthdate'      => !empty($user['birthdate']),
    'Sex'            => trim((string)($user['sex'] ?? '')) !== '',
    'PSU campus'     => $campusName !== '',
    'ID number'      => trim((string)($isStudent ? ($user['student_id_number'] ?? '') : ($user['employee_id_number'] ?? ''))) !== '',
];
if (!$isNonTeaching) $completeChecks['Program'] = trim((string)($user['program'] ?? '')) !== '';
if ($isStudent)      $completeChecks['Year level'] = trim((string)($user['year_level'] ?? '')) !== '';
if ($isFaculty)      $completeChecks['Academic rank'] = trim((string)($user['faculty_rank'] ?? '')) !== '';
if (!$isStudent)     $completeChecks['Position / role'] = trim((string)($user['designation'] ?? '')) !== '';
$completeDone = count(array_filter($completeChecks));
$completePct  = (int)round($completeDone / max(1, count($completeChecks)) * 100);
$completeMissing = array_keys(array_filter($completeChecks, static fn($v) => !$v));
$unreadProfile = count(array_filter($profileNotifications, static fn($n) => empty($n['is_read'])));
?>

<style>
    /* =====================================================
       PROFILE PAGE. Colours follow the sign-in page, sidebar and dashboard:
       navy #0c1f4a to PSU blue #1d3f93, gold #f0b429. Scoped under .pf-page.
       ===================================================== */
    .content-card.pf-page {
        --pf-navy: #0c1f4a; --pf-mid: #12296b; --pf-blue: #1d3f93;
        --pf-gold: #f0b429; --pf-gold-light: #f6cf6b; --pf-gold-deep: #b98512;
        --pf-tint: #f3f6fc; --pf-line: var(--border-light, #e2e8f0); --pf-muted: var(--text-muted, #475569);
        --pf-shadow: 0 1px 2px rgba(12, 31, 74, .05), 0 14px 32px -20px rgba(12, 31, 74, .28);
        padding: 0; overflow: hidden; border-top: 0;
    }

    /* ---------- Header ---------- */
    .pf-page .pf-header {
        position: relative; overflow: hidden;
        display: flex; align-items: center; gap: 22px; flex-wrap: wrap;
        padding: 30px 32px 34px; color: #fff;
        background:
            radial-gradient(520px 300px at 100% 0%, rgba(240, 180, 41, .18), transparent 60%),
            radial-gradient(480px 380px at 0% 100%, rgba(29, 63, 147, .6), transparent 70%),
            linear-gradient(160deg, var(--pf-navy) 0%, var(--pf-mid) 55%, var(--pf-blue) 120%);
    }
    .pf-page .pf-header::after { content: ""; position: absolute; left: 0; right: 0; bottom: 0; height: 5px; background: linear-gradient(90deg, var(--pf-gold), var(--pf-gold-deep)); }
    .pf-page .profile-avatar-large {
        width: 92px; height: 92px; flex: 0 0 92px; border-radius: 50%; display: grid; place-items: center;
        background: var(--pf-gold); color: var(--pf-navy); font: 800 2.1rem var(--font-heading);
        box-shadow: 0 0 0 5px rgba(255, 255, 255, .95), 0 0 0 9px rgba(240, 180, 41, .45), 0 16px 30px -12px rgba(0, 0, 0, .6);
    }
    .pf-page .pf-who { flex: 1; min-width: 220px; }
    .pf-page .pf-who h2 { margin: 0 0 10px; color: #fff; font-family: var(--font-heading); font-size: clamp(1.45rem, 2.4vw, 1.85rem); font-weight: 800; letter-spacing: -.02em; }
    .pf-page .pf-chips { display: flex; flex-wrap: wrap; gap: 8px; }
    .pf-page .pf-chip {
        display: inline-flex; align-items: center; gap: 7px; padding: 5px 12px; border-radius: 999px; max-width: 100%;
        background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .18); color: rgba(255, 255, 255, .92); font-size: .8rem; font-weight: 600; overflow-wrap: anywhere;
    }
    .pf-page .pf-chip i { color: var(--pf-gold); }
    /* Completeness tile */
    .pf-page .pf-complete { min-width: 210px; padding: 14px 16px; border-radius: 14px; background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .18); backdrop-filter: blur(8px); }
    .pf-page .pf-complete strong { display: flex; justify-content: space-between; gap: 10px; font: 700 .82rem var(--font-heading); color: #fff; }
    .pf-page .pf-complete strong b { color: var(--pf-gold); font-size: 1.05rem; }
    .pf-page .pf-complete .bar { height: 8px; margin: 8px 0 6px; border-radius: 99px; background: rgba(255, 255, 255, .18); overflow: hidden; }
    .pf-page .pf-complete .bar span { display: block; height: 100%; border-radius: 99px; background: linear-gradient(90deg, var(--pf-gold-light), var(--pf-gold)); }
    .pf-page .pf-complete small { display: block; color: rgba(255, 255, 255, .75); font-size: .74rem; line-height: 1.4; }

    /* ---------- Tabs ---------- */
    .pf-page .profile-tabs { display: flex; gap: 6px; margin: 0; padding: 14px 28px 0; border-bottom: 1px solid var(--pf-line); overflow-x: auto; scrollbar-width: none; }
    .pf-page .profile-tabs::-webkit-scrollbar { height: 0; }
    .pf-page .profile-tab {
        display: inline-flex; align-items: center; gap: 8px; padding: 12px 16px; margin-bottom: -1px; white-space: nowrap; text-decoration: none;
        border-bottom: 3px solid transparent; color: var(--pf-muted); font: 700 .9rem var(--font-heading); transition: color .2s, border-color .2s;
    }
    .pf-page .profile-tab i { color: #94a3b8; transition: color .2s; }
    .pf-page .profile-tab:hover { color: var(--pf-navy); }
    .pf-page .profile-tab:hover i { color: var(--pf-blue); }
    .pf-page .profile-tab.active { color: var(--pf-navy); border-bottom-color: var(--pf-gold); }
    .pf-page .profile-tab.active i { color: var(--pf-gold-deep); }
    .pf-page .profile-tab .pf-tab-count { padding: 0 7px; border-radius: 999px; background: var(--pf-gold); color: var(--pf-navy); font-size: .7rem; }
    .pf-page .profile-tab.danger-tab { color: #b91c1c; margin-left: auto; }
    .pf-page .profile-tab.danger-tab i { color: #dc2626; }
    .pf-page .profile-tab.danger-tab.active { border-bottom-color: #dc2626; }
    .pf-page .profile-tab:focus-visible { outline: 3px solid var(--pf-gold); outline-offset: -3px; border-radius: 8px; }

    .pf-page .pf-body { padding: 24px 28px 30px; }

    /* ---------- Alerts ---------- */
    .pf-page .alert-box { display: flex; gap: 12px; align-items: flex-start; padding: 14px 18px; margin-bottom: 20px; border-radius: 12px; font-size: .9rem; font-weight: 600; border: 1px solid; border-left-width: 4px; }
    .pf-page .alert-box i { margin-top: 3px; }
    .pf-page .alert-box ul { margin: 0; padding-left: 16px; display: grid; gap: 2px; }
    .pf-page .alert-success { background: #ecfdf5; color: #047857; border-color: #a7f3d0; border-left-color: #16a34a; }
    .pf-page .alert-error { background: #fef2f2; color: #b91c1c; border-color: #fecaca; border-left-color: #dc2626; }

    /* ---------- Section cards ---------- */
    .pf-page .pf-card { padding: 22px 24px; margin-bottom: 18px; border-radius: 16px; background: #fff; border: 1px solid var(--pf-line); border-top: 4px solid var(--pf-gold); box-shadow: var(--pf-shadow); }
    .pf-page .pf-card h3 { display: flex; align-items: center; gap: 10px; margin: 0 0 4px; font-family: var(--font-heading); font-size: 1.08rem; font-weight: 800; color: var(--pf-navy); }
    .pf-page .pf-card h3 > i {
        width: 34px; height: 34px; flex: 0 0 34px; display: inline-grid; place-items: center; border-radius: 50%; font-size: .85rem;
        background: linear-gradient(135deg, var(--pf-navy), var(--pf-blue)); color: var(--pf-gold); box-shadow: 0 8px 18px -8px rgba(12, 31, 74, .6);
    }
    .pf-page .pf-card > p.pf-sub { margin: 0 0 18px 44px; color: var(--pf-muted); font-size: .86rem; }

    /* ---------- Form ---------- */
    .pf-page .profile-form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px 18px; margin: 0; }
    .pf-page .profile-form-group { display: flex; flex-direction: column; gap: 6px; min-width: 0; }
    .pf-page .profile-form-group.full-width { grid-column: 1 / -1; }
    .pf-page .profile-form-group label { font-size: .82rem; font-weight: 700; color: var(--pf-navy); }
    .pf-page .profile-form-group label .opt { color: var(--pf-muted); font-weight: 500; }
    .pf-page .profile-form-group label .req { color: #dc2626; }
    .pf-page .profile-form-group label .lock { margin-left: 4px; color: var(--pf-gold-deep); font-size: .78em; }
    .pf-page .input-wrapper { position: relative; display: flex; align-items: center; }
    .pf-page .input-wrapper svg { position: absolute; left: 14px; width: 18px; height: 18px; color: #94a3b8; pointer-events: none; transition: color .2s; }
    .pf-page .profile-form-group input, .pf-page .profile-form-group select {
        width: 100%; padding: 12px 14px 12px 44px; border: 1.5px solid var(--pf-line); border-radius: 10px;
        font: inherit; font-size: .92rem; color: var(--pf-navy); background: #fff; outline: none; transition: border-color .2s, box-shadow .2s;
    }
    .pf-page .profile-form-group input:focus, .pf-page .profile-form-group select:focus { border-color: var(--pf-blue); box-shadow: 0 0 0 4px rgba(29, 63, 147, .12); }
    .pf-page .profile-form-group input:user-invalid, .pf-page .profile-form-group select:user-invalid { border-color: #dc2626; }
    .pf-page .input-wrapper:focus-within svg { color: var(--pf-blue); }
    .pf-page .profile-form-group input:disabled, .pf-page .profile-form-group select:disabled { background: var(--pf-tint); color: var(--pf-muted); cursor: not-allowed; border-style: dashed; }
    .pf-page .pf-hint { font-size: .76rem; color: var(--pf-muted); }
    /* Show / hide password: round icon button inside the field */
    .pf-page .pf-show {
        position: absolute; right: 6px; width: 36px; height: 36px; display: grid; place-items: center;
        padding: 0; border: 0; border-radius: 50%; cursor: pointer;
        background: transparent; color: #64748b; font-size: .95rem; transition: background .2s, color .2s;
    }
    .pf-page .pf-show:hover { background: #eef2fb; color: var(--pf-blue); }
    .pf-page .pf-show[aria-pressed="true"] { background: #eef2fb; color: var(--pf-blue); }
    .pf-page .pf-show:focus-visible { outline: 3px solid var(--pf-gold); outline-offset: 1px; }
    .pf-page .pf-has-toggle input { padding-right: 48px; }

    /* Password strength */
    .pf-page .pf-strength { display: grid; grid-template-columns: repeat(4, 1fr); gap: 4px; margin-top: 4px; }
    .pf-page .pf-strength span { height: 5px; border-radius: 99px; background: #e8edf6; transition: background .2s; }
    .pf-page .pf-strength[data-level="1"] span:nth-child(-n+1) { background: #dc2626; }
    .pf-page .pf-strength[data-level="2"] span:nth-child(-n+2) { background: #f59e0b; }
    .pf-page .pf-strength[data-level="3"] span:nth-child(-n+3) { background: #1d3f93; }
    .pf-page .pf-strength[data-level="4"] span { background: #16a34a; }
    .pf-page .pf-match { font-size: .76rem; font-weight: 700; min-height: 1em; }
    .pf-page .pf-match.ok { color: #047857; }
    .pf-page .pf-match.bad { color: #b91c1c; }

    /* Save bar */
    .pf-page .pf-savebar {
        position: sticky; bottom: 0; z-index: 2; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap;
        margin: 4px -28px -30px; padding: 14px 28px; background: rgba(255, 255, 255, .94); backdrop-filter: blur(8px); border-top: 1px solid var(--pf-line);
    }
    .pf-page .pf-savebar small { color: var(--pf-muted); }
    .pf-page .btn-save {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px; padding: 12px 24px; border: 0; border-radius: 10px; cursor: pointer;
        background: linear-gradient(135deg, var(--pf-navy), var(--pf-blue)); color: #fff; font: 700 .92rem var(--font-heading);
        box-shadow: 0 12px 26px -12px rgba(12, 31, 74, .8); transition: transform .2s, box-shadow .2s;
    }
    .pf-page .btn-save i { color: var(--pf-gold); }
    .pf-page .btn-save:hover { transform: translateY(-1px); box-shadow: 0 16px 30px -12px rgba(12, 31, 74, .85); }
    .pf-page .btn-save:focus-visible, .pf-page button:focus-visible, .pf-page a:focus-visible { outline: 3px solid var(--pf-gold); outline-offset: 2px; }

    /* ---------- Notifications tab ---------- */
    .pf-page .pf-notifs { display: flex; flex-direction: column; gap: 10px; }
    .pf-page .pf-notif { position: relative; padding: 14px 16px 14px 20px; border-radius: 12px; background: #fff; border: 1px solid var(--pf-line); overflow: hidden; }
    .pf-page .pf-notif::before { content: ""; position: absolute; left: 0; top: 0; bottom: 0; width: 4px; background: transparent; }
    .pf-page .pf-notif.is-unread { background: #fffdf5; border-color: #f6e3a8; }
    .pf-page .pf-notif.is-unread::before { background: var(--pf-gold); }
    .pf-page .pf-notif strong { display: block; color: var(--pf-navy); font-size: .94rem; }
    .pf-page .pf-notif p { margin: 4px 0 6px; color: var(--pf-muted); font-size: .86rem; line-height: 1.5; }
    .pf-page .pf-notif small { color: #64748b; font-size: .76rem; font-weight: 600; }
    .pf-page .pf-more { display: inline-flex; align-items: center; gap: 8px; margin-top: 14px; padding: 10px 18px; border-radius: 10px; background: #eef2fb; border: 1px solid #c9d6f2; color: var(--pf-blue); font-weight: 700; font-size: .86rem; text-decoration: none; }
    .pf-page .pf-more:hover { background: var(--pf-blue); color: #fff; }
    .pf-page .pf-empty { padding: 32px 16px; text-align: center; border-radius: 14px; background: var(--pf-tint); border: 2px dashed #cbd5e1; color: var(--pf-muted); }

    /* ---------- Danger zone ---------- */
    .pf-page .danger-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
    .pf-page .danger-card { padding: 20px 22px; border-radius: 16px; background: #fff; border: 1px solid #fecaca; border-top: 4px solid #f59e0b; }
    .pf-page .danger-card.is-delete { border-top-color: #dc2626; background: #fffafa; }
    .pf-page .danger-card h3 { display: flex; align-items: center; gap: 10px; margin: 0 0 8px; font: 800 1.02rem var(--font-heading); color: #92400e; }
    .pf-page .danger-card.is-delete h3 { color: #b91c1c; }
    .pf-page .danger-card h3 i { width: 32px; height: 32px; display: inline-grid; place-items: center; border-radius: 50%; background: #fffbeb; color: #b45309; }
    .pf-page .danger-card.is-delete h3 i { background: #fef2f2; color: #dc2626; }
    .pf-page .danger-card p { margin: 0 0 14px; color: #7f1d1d; font-size: .88rem; line-height: 1.6; }
    .pf-page .danger-card:not(.is-delete) p { color: #78350f; }
    .pf-page .danger-card .profile-form-group { margin-bottom: 12px; }
    .pf-page .btn-danger-outline, .pf-page .btn-danger-solid {
        display: inline-flex; align-items: center; gap: 8px; padding: 11px 20px; border-radius: 10px; cursor: pointer; font: 700 .88rem var(--font-heading); transition: background .2s, color .2s;
    }
    .pf-page .btn-danger-outline { background: #fff; border: 2px solid #f59e0b; color: #b45309; }
    .pf-page .btn-danger-outline:hover { background: #f59e0b; color: #fff; }
    .pf-page .btn-danger-solid { background: #dc2626; border: 2px solid #dc2626; color: #fff; }
    .pf-page .btn-danger-solid:hover:not(:disabled) { background: #b91c1c; border-color: #b91c1c; }
    .pf-page .btn-danger-solid:disabled { opacity: .5; cursor: not-allowed; }

    @media (max-width: 760px) {
        .pf-page .danger-grid { grid-template-columns: 1fr; }
        .pf-page .pf-complete { width: 100%; }
    }
    @media (max-width: 600px) {
        .pf-page .pf-header { padding: 22px 20px 26px; justify-content: center; text-align: center; }
        .pf-page .pf-chips { justify-content: center; }
        .pf-page .profile-tabs { padding: 10px 12px 0; }
        .pf-page .profile-tab.danger-tab { margin-left: 0; }
        .pf-page .pf-body { padding: 18px 14px 22px; }
        .pf-page .pf-card { padding: 18px 16px; }
        .pf-page .pf-card > p.pf-sub { margin-left: 0; }
        .pf-page .profile-form-grid { grid-template-columns: 1fr; }
        .pf-page .pf-savebar { margin: 4px -14px -22px; padding: 12px 14px; }
        .pf-page .btn-save { width: 100%; }
    }
    @media (prefers-reduced-motion: reduce) { .pf-page .btn-save { transition: none; } .pf-page .btn-save:hover { transform: none; } }
</style>

<?php /* Same blue as the public website and sign-in pages: #2f62c9 → #1d3f93, gold #f0b429. Scoped to .pf-page. */ ?>
<style>
    .content-card.pf-page { --pf-grad: linear-gradient(160deg, #2f62c9, #1d3f93); --pf-tint: #eef3fb; border-radius: 18px; border: 1px solid #d3ddef; }
    .pf-page .pf-header {
        background:
            radial-gradient(420px 260px at 100% 0%, rgba(240, 180, 41, .26), transparent 62%),
            radial-gradient(rgba(255, 255, 255, .10) 1px, transparent 1px) 0 0 / 20px 20px,
            linear-gradient(160deg, #2f62c9 0%, #1d3f93 70%, #17306b 100%);
    }
    .pf-page .pf-header > * { position: relative; z-index: 1; }
    .pf-page .pf-header::before {
        content: ""; position: absolute; right: -70px; top: -80px; width: 240px; height: 240px; border-radius: 50%;
        border: 2px dashed rgba(240, 180, 41, .45); animation: pfSpin 40s linear infinite; pointer-events: none;
    }
    .pf-page .pf-header::after { height: 4px; background: linear-gradient(90deg, #f0b429, #f6cf6b, #f0b429); background-size: 200% 100%; animation: pfFlow 6s linear infinite; }
    .pf-page .profile-avatar-large { position: relative; animation: pfFloat 5s ease-in-out infinite; }
    .pf-page .profile-avatar-large::after { content: ""; position: absolute; inset: -14px; border-radius: 50%; border: 2px dashed rgba(240, 180, 41, .6); animation: pfSpin 22s linear infinite; }
    .pf-page .pf-chip { transition: background .2s, transform .2s; }
    .pf-page .pf-chip:hover { background: rgba(255, 255, 255, .16); transform: translateY(-1px); }
    .pf-page .pf-complete .bar span { position: relative; overflow: hidden; }
    .pf-page .pf-complete .bar span::after { content: ""; position: absolute; inset: 0; width: 40%; background: linear-gradient(90deg, transparent, rgba(255,255,255,.65), transparent); animation: pfShine 2.6s ease-in-out infinite; }

    .pf-page .profile-tab { border-radius: 10px 10px 0 0; }
    .pf-page .profile-tab:hover { background: var(--pf-tint); color: #1d3f93; }
    .pf-page .profile-tab.active { color: #1d3f93; background: var(--pf-tint); border-bottom-color: #f0b429; }
    .pf-page .profile-tab.danger-tab:hover { background: #fef2f2; color: #b91c1c; }

    .pf-page .pf-card { border-top: 0; position: relative; overflow: hidden; transition: box-shadow .2s, transform .2s; }
    .pf-page .pf-card::before { content: ""; position: absolute; left: 0; right: 0; top: 0; height: 4px; background: linear-gradient(90deg, #1d3f93, #2f62c9 55%, #f0b429); }
    .pf-page .pf-card:hover { box-shadow: 0 20px 38px -24px rgba(29, 63, 147, .5); }
    .pf-page .pf-card h3 > i { background: var(--pf-grad); }
    .pf-page .profile-form-group input:focus, .pf-page .profile-form-group select:focus { border-color: #2f62c9; box-shadow: 0 0 0 4px rgba(47, 98, 201, .15); }
    .pf-page .input-wrapper:focus-within svg { color: #2f62c9; }
    .pf-page .btn-save { background: var(--pf-grad); border-radius: 999px; position: relative; overflow: hidden; }
    .pf-page .btn-save::after { content: ""; position: absolute; top: 0; left: -60%; width: 40%; height: 100%; background: linear-gradient(100deg, transparent, rgba(255,255,255,.35), transparent); transform: skewX(-18deg); transition: left .6s; }
    .pf-page .btn-save:hover::after { left: 120%; }
    .pf-page .pf-savebar { border-top: 2px solid transparent; border-image: linear-gradient(90deg, #1d3f93, #2f62c9 55%, #f0b429) 1; }
    .pf-page .pf-strength[data-level="3"] span:nth-child(-n+3) { background: #2f62c9; }
    .pf-page .pf-notif.is-unread::before { background: linear-gradient(180deg, #f0b429, #f6cf6b); }
    .pf-page .pf-more { background: var(--pf-tint); border-color: #d3ddef; border-radius: 999px; }
    .pf-page .pf-more:hover { background: #1d3f93; }

    @keyframes pfSpin  { to { transform: rotate(360deg); } }
    @keyframes pfFlow  { to { background-position: -200% 0; } }
    @keyframes pfFloat { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-5px); } }
    @keyframes pfShine { 0% { transform: translateX(-120%); } 100% { transform: translateX(320%); } }
    @media (prefers-reduced-motion: reduce) {
        .pf-page .pf-header::before, .pf-page .pf-header::after, .pf-page .profile-avatar-large, .pf-page .profile-avatar-large::after,
        .pf-page .pf-complete .bar span::after { animation: none; }
        .pf-page .pf-chip:hover { transform: none; }
    }
</style>

<section class="content-card pf-page" aria-labelledby="profile-title">

    <div class="pf-header">
        <div class="profile-avatar-large" aria-hidden="true"><?= h($initials) ?></div>
        <div class="pf-who">
            <h2 id="profile-title"><?= h($fullName ?: 'My Account') ?></h2>
            <div class="pf-chips">
                <span class="pf-chip"><i class="fa-solid fa-envelope" aria-hidden="true"></i> <?= h($user['email'] ?? 'No email') ?></span>
                <span class="pf-chip"><i class="fa-solid fa-user-tag" aria-hidden="true"></i> <?= h($accountTypes[$participantType] ?? $participantType) ?></span>
                <?php if ($campusName !== ''): ?><span class="pf-chip"><i class="fa-solid fa-building-columns" aria-hidden="true"></i> <?= h($campusName) ?></span><?php endif; ?>
            </div>
        </div>
        <div class="pf-complete">
            <strong><span>Profile complete</span><b><?= $completePct ?>%</b></strong>
            <div class="bar" role="progressbar" aria-label="Profile completeness" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $completePct ?>"><span style="width: <?= $completePct ?>%"></span></div>
            <small><?= $completeMissing ? 'Still needed to apply: ' . h(implode(', ', $completeMissing)) . '.' : 'Everything the Apply form needs is filled in.' ?></small>
        </div>
    </div>

    <!-- Tabs -->
    <nav class="profile-tabs" aria-label="Profile sections">
        <a href="?page=profile&tab=profile" class="profile-tab <?= $activeTab === 'profile' ? 'active' : '' ?>" <?= $activeTab === 'profile' ? 'aria-current="page"' : '' ?>><i class="fa-regular fa-id-card" aria-hidden="true"></i> Personal Info</a>
        <a href="?page=profile&tab=security" class="profile-tab <?= $activeTab === 'security' ? 'active' : '' ?>" <?= $activeTab === 'security' ? 'aria-current="page"' : '' ?>><i class="fa-solid fa-shield-halved" aria-hidden="true"></i> Security</a>
        <a href="?page=profile&tab=notifications" class="profile-tab <?= $activeTab === 'notifications' ? 'active' : '' ?>" <?= $activeTab === 'notifications' ? 'aria-current="page"' : '' ?>><i class="fa-regular fa-bell" aria-hidden="true"></i> Notifications<?php if ($unreadProfile): ?> <span class="pf-tab-count"><?= $unreadProfile ?></span><?php endif; ?></a>
        <a href="?page=profile&tab=danger" class="profile-tab danger-tab <?= $activeTab === 'danger' ? 'active' : '' ?>" <?= $activeTab === 'danger' ? 'aria-current="page"' : '' ?>><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> Danger Zone</a>
    </nav>

    <div class="pf-body">
    <?php if ($successMsg): ?>
        <div class="alert-box alert-success" role="status"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> <span><?= h($successMsg) ?></span></div>
    <?php endif; ?>
    <?php if ($errors): ?>
        <div class="alert-box alert-error" role="alert">
            <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
            <div><ul><?php foreach ($errors as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul></div>
        </div>
    <?php endif; ?>

    <!-- ==========================================
         NOTIFICATIONS
         ========================================== -->
    <?php if ($activeTab === 'notifications'): ?>
        <div class="pf-card">
            <h3><i class="fa-regular fa-bell" aria-hidden="true"></i> Recent notifications</h3>
            <p class="pf-sub">Your latest 20 notifications. Open the Notifications page to filter them and mark them as read.</p>
            <?php if (empty($profileNotifications)): ?>
                <div class="pf-empty">No notifications yet.</div>
            <?php else: ?>
                <div class="pf-notifs">
                    <?php foreach ($profileNotifications as $notification): ?>
                        <div class="pf-notif <?= empty($notification['is_read']) ? 'is-unread' : '' ?>">
                            <strong><?= h($notification['title']) ?></strong>
                            <p><?= h($notification['message']) ?></p>
                            <small><?= h(date('M d, Y g:i A', strtotime($notification['created_at']))) ?></small>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <a class="pf-more" href="?page=notifications"><i class="fa-solid fa-arrow-right" aria-hidden="true"></i> Open Notifications</a>
        </div>
    <?php endif; ?>

    <!-- ==========================================
         PERSONAL INFO
         ========================================== -->
    <?php if ($activeTab === 'profile'): ?>
    <?php
        $userCampusId = (int)($user['campus_id'] ?? 0);
        $userProgram  = (string)($user['program'] ?? '');
        $userOffice     = psu_user_office($user);
        // Older non-teaching accounts kept their office in department; do not show it twice.
        $userDepartment = ($isNonTeaching && trim((string)($user['office_unit'] ?? '')) === '') ? '' : (string)($user['department'] ?? '');
        $req = '<span class="req" aria-hidden="true">*</span>';
        $opt = ' <span class="opt">(optional)</span>';
    ?>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
        <input type="hidden" name="action" value="update_profile">

        <div class="pf-card">
            <h3><i class="fa-regular fa-id-card" aria-hidden="true"></i> Personal information</h3>
            <p class="pf-sub">Your name and contact details. These also fill in your applications.</p>
            <div class="profile-form-grid">
                <div class="profile-form-group">
                    <label for="pf_first">First Name <?= $req ?></label>
                    <div class="input-wrapper"><?= $svg($icon['user']) ?>
                        <input type="text" id="pf_first" name="first_name" maxlength="100" autocomplete="given-name" value="<?= h($user['first_name'] ?? '') ?>" required></div>
                </div>
                <div class="profile-form-group">
                    <label for="pf_middle">Middle Name<?= $opt ?></label>
                    <div class="input-wrapper"><?= $svg($icon['user']) ?>
                        <input type="text" id="pf_middle" name="middle_name" maxlength="100" autocomplete="additional-name" value="<?= h($user['middle_name'] ?? '') ?>"></div>
                </div>
                <div class="profile-form-group">
                    <label for="pf_last">Last Name <?= $req ?></label>
                    <div class="input-wrapper"><?= $svg($icon['user']) ?>
                        <input type="text" id="pf_last" name="last_name" maxlength="100" autocomplete="family-name" value="<?= h($user['last_name'] ?? '') ?>" required></div>
                </div>
                <div class="profile-form-group">
                    <label for="pf_suffix">Suffix<?= $opt ?></label>
                    <div class="input-wrapper"><?= $svg($icon['hash']) ?>
                        <input type="text" id="pf_suffix" name="suffix" maxlength="20" autocomplete="honorific-suffix" value="<?= h($user['suffix'] ?? '') ?>" placeholder="e.g. Jr., III"></div>
                </div>
                <div class="profile-form-group">
                    <label for="pf_email">Login Email <i class="fa-solid fa-lock lock" aria-hidden="true"></i></label>
                    <div class="input-wrapper"><?= $svg($icon['mail']) ?>
                        <input type="email" id="pf_email" value="<?= h($user['email'] ?? '') ?>" disabled aria-describedby="pf_email_hint"></div>
                    <span class="pf-hint" id="pf_email_hint">Your login email cannot be changed here.</span>
                </div>
                <div class="profile-form-group">
                    <label for="pf_alt"><?= is_psu_institutional_email((string)($user['email'] ?? '')) ? 'Personal Email' : 'PSU Institutional Email' ?><?= $opt ?></label>
                    <div class="input-wrapper"><?= $svg($icon['mail']) ?>
                        <input type="email" id="pf_alt" name="alternate_email" maxlength="150" autocomplete="email" value="<?= h($user['alternate_email'] ?? '') ?>" placeholder="juan.delacruz@gmail.com"></div>
                </div>
                <div class="profile-form-group">
                    <label for="pf_contact">Contact Number</label>
                    <div class="input-wrapper"><?= $svg($icon['phone']) ?>
                        <input type="tel" id="pf_contact" name="contact" maxlength="20" autocomplete="tel" value="<?= h($user['contact'] ?? '') ?>" placeholder="e.g. 0917 123 4567"></div>
                </div>
                <div class="profile-form-group">
                    <label for="pf_birth">Birthdate</label>
                    <div class="input-wrapper"><?= $svg($icon['calendar']) ?>
                        <input type="date" id="pf_birth" name="birthdate" autocomplete="bday" value="<?= h($user['birthdate'] ?? '') ?>" max="<?= date('Y-m-d') ?>"></div>
                </div>
                <div class="profile-form-group">
                    <label for="pf_sex">Sex</label>
                    <div class="input-wrapper"><?= $svg($icon['sex']) ?>
                        <select id="pf_sex" name="sex">
                            <option value="">Prefer not to specify</option>
                            <option value="Male" <?= ($user['sex'] ?? '') === 'Male' ? 'selected' : '' ?>>Male</option>
                            <option value="Female" <?= ($user['sex'] ?? '') === 'Female' ? 'selected' : '' ?>>Female</option>
                            <option value="Prefer not to say" <?= ($user['sex'] ?? '') === 'Prefer not to say' ? 'selected' : '' ?>>Prefer not to say</option>
                        </select></div>
                </div>
            </div>
        </div>

        <!-- Participant details: classification, campus first, then program/office and classification-specific fields -->
        <div class="pf-card">
            <h3><i class="fa-solid fa-building-columns" aria-hidden="true"></i> Participant details</h3>
            <p class="pf-sub">Your PSU campus and role. Programs are listed for the campus you choose.</p>
            <div class="profile-form-grid">
                <div class="profile-form-group">
                    <label for="pf_class">Classification <i class="fa-solid fa-lock lock" aria-hidden="true"></i></label>
                    <div class="input-wrapper"><?= $svg($icon['user']) ?>
                        <input type="text" id="pf_class" value="<?= h($accountTypes[$participantType]) ?>" disabled aria-describedby="pf_class_hint"></div>
                    <span class="pf-hint" id="pf_class_hint">Contact the office to change your classification.</span>
                </div>
                <div class="profile-form-group">
                    <label for="profile_campus">PSU Campus <?= $req ?></label>
                    <div class="input-wrapper"><?= $svg($icon['building']) ?>
                        <select name="campus_id" id="profile_campus" required onchange="filterProfilePrograms()">
                            <option value="">Select your campus</option>
                            <?php foreach ($campuses as $campusOptionId => $cName): ?>
                                <option value="<?= (int)$campusOptionId ?>" <?= $userCampusId === (int)$campusOptionId ? 'selected' : '' ?>><?= h($cName) ?></option>
                            <?php endforeach; ?>
                        </select></div>
                </div>

                <?php if (!$isNonTeaching): ?>
                    <div class="profile-form-group">
                        <label for="profile_program"><?= $isFaculty ? 'Program you teach in' : 'Program' ?> <?= $req ?></label>
                        <div class="input-wrapper"><?= $svg($icon['cap']) ?>
                            <select name="program" id="profile_program" required>
                                <option value="">Select a campus first</option>
                            </select></div>
                    </div>
                <?php endif; ?>

                <div class="profile-form-group">
                    <label for="pf_id"><?= h(psu_id_label($participantType)) ?> <?= $req ?></label>
                    <div class="input-wrapper"><?= $svg($icon['id']) ?>
                        <input type="text" id="pf_id" name="id_number" maxlength="30" required value="<?= h($isStudent ? ($user['student_id_number'] ?? '') : ($user['employee_id_number'] ?? '')) ?>"></div>
                </div>
                <div class="profile-form-group">
                    <label for="pf_dept">Department<?= $isNonTeaching ? $opt : ' ' . $req ?></label>
                    <div class="input-wrapper"><?= $svg($icon['building']) ?>
                        <input type="text" id="pf_dept" name="department" maxlength="150" <?= $isNonTeaching ? '' : 'required' ?> value="<?= h($userDepartment) ?>" placeholder="e.g. College of Engineering"></div>
                </div>
                <div class="profile-form-group">
                    <label for="pf_office">Office / Unit<?= $isNonTeaching ? ' ' . $req : $opt ?></label>
                    <div class="input-wrapper"><?= $svg($icon['building']) ?>
                        <input type="text" id="pf_office" name="office" maxlength="150" <?= $isNonTeaching ? 'required' : '' ?> value="<?= h($userOffice) ?>" placeholder="e.g. Registrar's Office"></div>
                </div>
                <div class="profile-form-group">
                    <label for="pf_position">Position / Role<?= $isStudent ? $opt : ' ' . $req ?></label>
                    <div class="input-wrapper"><?= $svg($icon['brief']) ?>
                        <input type="text" id="pf_position" name="position" maxlength="150" <?= $isStudent ? '' : 'required' ?> value="<?= h($user['designation'] ?? '') ?>" placeholder="<?= $isStudent ? 'e.g. Student, Class President' : ($isFaculty ? 'e.g. Instructor I, Program Chair' : 'e.g. Administrative Officer II') ?>"></div>
                </div>

                <?php if ($isStudent): ?>
                    <div class="profile-form-group">
                        <label for="pf_year">Year Level <?= $req ?></label>
                        <div class="input-wrapper"><?= $svg($icon['layers']) ?>
                            <select id="pf_year" name="year_level" required>
                                <option value="">Select</option>
                                <?php foreach ($yearLevels as $level): ?>
                                    <option value="<?= h($level) ?>" <?= ($user['year_level'] ?? '') === $level ? 'selected' : '' ?>><?= h($level) ?></option>
                                <?php endforeach; ?>
                            </select></div>
                    </div>
                <?php endif; ?>

                <?php if ($isFaculty): ?>
                    <div class="profile-form-group">
                        <label for="pf_rank">Academic Rank <?= $req ?></label>
                        <div class="input-wrapper"><?= $svg($icon['star']) ?>
                            <select id="pf_rank" name="faculty_rank" required>
                                <option value="">Select</option>
                                <?php foreach ($facultyRanks as $rank): ?>
                                    <option value="<?= h($rank) ?>" <?= ($user['faculty_rank'] ?? '') === $rank ? 'selected' : '' ?>><?= h($rank) ?></option>
                                <?php endforeach; ?>
                            </select></div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="pf-savebar">
            <small><span style="color:#dc2626">*</span> Required to apply for programs.</small>
            <button type="submit" class="btn-save"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i> Save Changes</button>
        </div>
    </form>
    <?php if (!$isNonTeaching): ?>
    <script>
        (function () {
            const PROGRAMS_BY_CAMPUS = <?= json_encode((object)$programsByCampus, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            let selected = <?= json_encode($userProgram, JSON_HEX_TAG) ?>;

            // Only programs offered on the selected campus are listed.
            window.filterProfilePrograms = function () {
                const campusId = document.getElementById('profile_campus').value;
                const select = document.getElementById('profile_program');
                if (select.value) selected = select.value;
                const programs = campusId ? (PROGRAMS_BY_CAMPUS[campusId] || []) : [];
                select.innerHTML = '';
                select.add(new Option(!campusId ? 'Select a campus first'
                    : (programs.length ? 'Select' : 'No programs listed for this campus'), ''));
                programs.forEach(name => select.add(new Option(name, name, false, name === selected)));
                select.disabled = !campusId || programs.length === 0;
            };
            window.filterProfilePrograms();
        })();
    </script>
    <?php endif; ?>
    <?php endif; ?>

    <!-- ==========================================
         SECURITY (PASSWORD)
         ========================================== -->
    <?php if ($activeTab === 'security'): ?>
    <div class="pf-card" style="max-width: 620px;">
        <h3><i class="fa-solid fa-shield-halved" aria-hidden="true"></i> Change password</h3>
        <p class="pf-sub">Use at least 8 characters. A longer password with letters, numbers and symbols is stronger.</p>
        <form method="post" id="pwForm">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
            <input type="hidden" name="action" value="update_password">
            <div class="profile-form-grid" style="grid-template-columns: 1fr;">
                <div class="profile-form-group">
                    <label for="pw_current">Current Password</label>
                    <div class="input-wrapper pf-has-toggle"><?= $svg($icon['lock']) ?>
                        <input type="password" id="pw_current" name="current_password" required autocomplete="current-password" placeholder="Enter current password">
                        <button type="button" class="pf-show" data-for="pw_current" aria-pressed="false" aria-label="Show password" title="Show password"><i class="fa-regular fa-eye" aria-hidden="true"></i></button></div>
                </div>
                <div class="profile-form-group">
                    <label for="pw_new">New Password</label>
                    <div class="input-wrapper pf-has-toggle"><?= $svg($icon['lock']) ?>
                        <input type="password" id="pw_new" name="new_password" minlength="8" required autocomplete="new-password" placeholder="At least 8 characters" aria-describedby="pw_strength_text">
                        <button type="button" class="pf-show" data-for="pw_new" aria-pressed="false" aria-label="Show password" title="Show password"><i class="fa-regular fa-eye" aria-hidden="true"></i></button></div>
                    <div class="pf-strength" id="pw_strength" data-level="0" aria-hidden="true"><span></span><span></span><span></span><span></span></div>
                    <span class="pf-hint" id="pw_strength_text" aria-live="polite">Strength: not set</span>
                </div>
                <div class="profile-form-group">
                    <label for="pw_confirm">Confirm New Password</label>
                    <div class="input-wrapper pf-has-toggle"><?= $svg($icon['lock']) ?>
                        <input type="password" id="pw_confirm" name="confirm_password" minlength="8" required autocomplete="new-password" placeholder="Re-type new password">
                        <button type="button" class="pf-show" data-for="pw_confirm" aria-pressed="false" aria-label="Show password" title="Show password"><i class="fa-regular fa-eye" aria-hidden="true"></i></button></div>
                    <span class="pf-match" id="pw_match" aria-live="polite"></span>
                </div>
            </div>
            <button type="submit" class="btn-save" style="margin-top: 18px;"><i class="fa-solid fa-shield-halved" aria-hidden="true"></i> Update Password</button>
        </form>
    </div>
    <?php endif; ?>

    <!-- ==========================================
         DANGER ZONE
         ========================================== -->
    <?php if ($activeTab === 'danger'): ?>
        <div class="danger-grid">
            <!-- Deactivate -->
            <form method="post" class="danger-card" data-confirm="Deactivate your account? You can contact the office to reactivate it later.">
                <h3><i class="fa-solid fa-user-slash" aria-hidden="true"></i> Deactivate account</h3>
                <p>Take a break. You are signed out and cannot log in until the office reactivates your account. Your applications and documents are kept.</p>
                <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
                <input type="hidden" name="action" value="deactivate_account">
                <div class="profile-form-group">
                    <label for="dz_pw_deact">Current password</label>
                    <div class="input-wrapper pf-has-toggle"><?= $svg($icon['lock']) ?>
                        <input type="password" id="dz_pw_deact" name="danger_password" required autocomplete="current-password">
                        <button type="button" class="pf-show" data-for="dz_pw_deact" aria-pressed="false" aria-label="Show password" title="Show password"><i class="fa-regular fa-eye" aria-hidden="true"></i></button></div>
                </div>
                <button type="submit" class="btn-danger-outline"><i class="fa-solid fa-user-slash" aria-hidden="true"></i> Deactivate Account</button>
            </form>

            <!-- Delete -->
            <form method="post" class="danger-card is-delete" data-confirm="This permanently deletes your account and all of your data. It cannot be undone. Continue?">
                <h3><i class="fa-solid fa-trash-can" aria-hidden="true"></i> Delete account</h3>
                <p>There is no going back. All of your applications, documents and data are permanently erased.</p>
                <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
                <input type="hidden" name="action" value="delete_account">
                <div class="profile-form-group">
                    <label for="dz_pw_del">Current password</label>
                    <div class="input-wrapper pf-has-toggle"><?= $svg($icon['lock']) ?>
                        <input type="password" id="dz_pw_del" name="danger_password" required autocomplete="current-password">
                        <button type="button" class="pf-show" data-for="dz_pw_del" aria-pressed="false" aria-label="Show password" title="Show password"><i class="fa-regular fa-eye" aria-hidden="true"></i></button></div>
                </div>
                <div class="profile-form-group">
                    <label for="dz_confirm">Type <strong>DELETE</strong> to confirm</label>
                    <div class="input-wrapper"><?= $svg($icon['hash']) ?>
                        <input type="text" id="dz_confirm" name="delete_confirm" required autocomplete="off" pattern="DELETE" placeholder="DELETE"></div>
                </div>
                <button type="submit" class="btn-danger-solid" id="dz_delete_btn" disabled><i class="fa-solid fa-trash-can" aria-hidden="true"></i> Permanently Delete Account</button>
            </form>
        </div>
    <?php endif; ?>
    </div>
</section>

<script>
(function () {
    /* Show / hide password fields */
    document.querySelectorAll('.pf-page .pf-show').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var input = document.getElementById(btn.dataset.for);
            if (!input) return;
            var show = input.type === 'password';
            var label = show ? 'Hide password' : 'Show password';
            input.type = show ? 'text' : 'password';
            btn.setAttribute('aria-pressed', show ? 'true' : 'false');
            btn.setAttribute('aria-label', label);
            btn.title = label;
            var icon = btn.querySelector('i');
            if (icon) icon.className = 'fa-regular ' + (show ? 'fa-eye-slash' : 'fa-eye');
        });
    });

    /* Confirm before danger-zone actions */
    document.querySelectorAll('.pf-page form[data-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (e) { if (!window.confirm(form.dataset.confirm)) e.preventDefault(); });
    });

    /* Delete button unlocks only when DELETE is typed */
    var dz = document.getElementById('dz_confirm'), dzBtn = document.getElementById('dz_delete_btn');
    if (dz && dzBtn) dz.addEventListener('input', function () { dzBtn.disabled = dz.value.trim() !== 'DELETE'; });

    /* Password strength and match */
    var pw = document.getElementById('pw_new'), pc = document.getElementById('pw_confirm');
    var meter = document.getElementById('pw_strength'), meterText = document.getElementById('pw_strength_text'), match = document.getElementById('pw_match');
    function strength(v) {
        if (!v) return 0;
        var s = 0;
        if (v.length >= 8) s++;
        if (v.length >= 12) s++;
        if (/[a-z]/.test(v) && /[A-Z]/.test(v)) s++;
        if (/\d/.test(v) && /[^A-Za-z0-9]/.test(v)) s++;
        return Math.max(1, Math.min(4, s));
    }
    function update() {
        if (!pw) return;
        var lvl = strength(pw.value);
        if (meter) meter.dataset.level = lvl;
        if (meterText) meterText.textContent = 'Strength: ' + ['not set', 'weak', 'fair', 'good', 'strong'][lvl] + (pw.value && pw.value.length < 8 ? ' (at least 8 characters)' : '');
        if (match && pc) {
            if (!pc.value) { match.textContent = ''; match.className = 'pf-match'; }
            else if (pc.value === pw.value) { match.textContent = 'Passwords match'; match.className = 'pf-match ok'; }
            else { match.textContent = 'Passwords do not match yet'; match.className = 'pf-match bad'; }
        }
    }
    if (pw) pw.addEventListener('input', update);
    if (pc) pc.addEventListener('input', update);
})();
</script>