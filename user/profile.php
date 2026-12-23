<?php
if (!isset($pdo, $userId, $user) || !($pdo instanceof PDO)) {
    header('Location: dashboard.php?page=profile');
    exit;
}

require_once __DIR__ . '/../config/participant_profile.php';

/* Inbound participants: the office created their account and manages their record (institution,
   program, stay). They have no PSU campus, program or ID number, so they get a shorter profile:
   name locked, contact details editable, no Danger Zone (the office manages the account). */
$isInbound  = false;
$inboundRec = null;
if (is_file(__DIR__ . '/../config/inbound.php')) {
    require_once __DIR__ . '/../config/inbound.php';
    $isInbound = function_exists('isInboundUser') && isInboundUser($user);
    if ($isInbound && function_exists('inboundRecordForUser')) {
        try {
            $inboundRec = inboundRecordForUser($pdo, (int)$userId) ?: null;
        } catch (Throwable $e) {
            error_log('profile (inbound record): ' . $e->getMessage());
        }
    }
}
$pfDay = static fn($d) => (!empty($d) && ($t = strtotime((string)$d)) > 0) ? date('M d, Y', $t) : 'To be confirmed';

/* Only known tabs: any other value used to show an empty page */
$profileTabs = $isInbound ? ['profile', 'security', 'notifications'] : ['profile', 'security', 'notifications', 'danger'];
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

        /* --- 1a. INBOUND: contact details only (name and stay are managed by the office) --- */
        if ($action === 'update_profile' && $isInbound) {
            $field = static function (string $key): string {
                $v = $_POST[$key] ?? '';
                return is_string($v) ? trim($v) : '';
            };
            $contact   = $field('contact');
            $birthdate = $field('birthdate');
            $sex       = $field('sex');
            $altEmail  = $field('alternate_email');

            if (mb_strlen($contact) > 20) $errors[] = 'Contact number must be 20 characters or fewer.';
            if ($sex !== '' && !in_array($sex, ['Male', 'Female', 'Prefer not to say'], true)) $errors[] = 'Select a valid sex.';
            if ($birthdate !== '') {
                $d = DateTime::createFromFormat('!Y-m-d', $birthdate);
                if (!$d || $d->format('Y-m-d') !== $birthdate || $d > new DateTime()) $errors[] = 'Enter a valid birthdate.';
            }
            if ($altEmail !== '') {
                if (!filter_var($altEmail, FILTER_VALIDATE_EMAIL) || mb_strlen($altEmail) > 150) {
                    $errors[] = 'Enter a valid email address.';
                } elseif (strcasecmp($altEmail, (string)($user['email'] ?? '')) === 0) {
                    $errors[] = 'The second email must be different from your sign-in email.';
                } else {
                    $dupe = $pdo->prepare('SELECT 1 FROM users WHERE (email = ? OR alternate_email = ?) AND id <> ? LIMIT 1');
                    $dupe->execute([$altEmail, $altEmail, $userId]);
                    if ($dupe->fetchColumn()) $errors[] = 'That email already belongs to another account.';
                }
            }
            if (!$errors) {
                $pdo->prepare('UPDATE users SET contact = ?, birthdate = ?, sex = ?, alternate_email = ? WHERE id = ?')
                    ->execute([$contact !== '' ? $contact : null, $birthdate !== '' ? $birthdate : null,
                               $sex !== '' ? $sex : null, $altEmail !== '' ? $altEmail : null, $userId]);
                $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
                $stmt->execute([$userId]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);
                $saved = true;
                $successMsg = 'Profile updated successfully.';
            }
            $action = '';
        }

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
        if ($isInbound && ($action === 'deactivate_account' || $action === 'delete_account')) {
            $errors[] = 'Your account is managed by the Internationalization Office. Please contact the office.';
            $action = '';
        }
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
if ($isInbound) {   // no campus / ID / program for inbound participants
    $completeChecks = array_intersect_key($completeChecks, array_flip(['Contact number', 'Birthdate', 'Sex']));
} else {
if (!$isNonTeaching) $completeChecks['Program'] = trim((string)($user['program'] ?? '')) !== '';
if ($isStudent)      $completeChecks['Year level'] = trim((string)($user['year_level'] ?? '')) !== '';
if ($isFaculty)      $completeChecks['Academic rank'] = trim((string)($user['faculty_rank'] ?? '')) !== '';
if (!$isStudent)     $completeChecks['Position / role'] = trim((string)($user['designation'] ?? '')) !== '';
}
$completeDone = count(array_filter($completeChecks));
$completePct  = (int)round($completeDone / max(1, count($completeChecks)) * 100);
$completeMissing = array_keys(array_filter($completeChecks, static fn($v) => !$v));
$unreadProfile = count(array_filter($profileNotifications, static fn($n) => empty($n['is_read'])));
?>

<link rel="stylesheet" href="../asset/css/user/profile.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/profile.css') ?>">


<section class="content-card pf-page" aria-labelledby="profile-title">

    <div class="pf-header">
        <div class="profile-avatar-large" aria-hidden="true"><?= h($initials) ?></div>
        <div class="pf-who">
            <h2 id="profile-title"><?= h($fullName ?: 'My Account') ?></h2>
            <div class="pf-chips">
                <span class="pf-chip"><i class="fa-solid fa-envelope" aria-hidden="true"></i> <?= h($user['email'] ?? 'No email') ?></span>
                <span class="pf-chip"><i class="fa-solid fa-user-tag" aria-hidden="true"></i> <?= $isInbound ? 'Inbound participant' : h($accountTypes[$participantType] ?? $participantType) ?></span>
                <?php if ($isInbound && $inboundRec && !empty($inboundRec['home_institution'])): ?><span class="pf-chip"><i class="fa-solid fa-building-columns" aria-hidden="true"></i> <?= h($inboundRec['home_institution']) ?></span><?php endif; ?>
                <?php if (!$isInbound && $campusName !== ''): ?><span class="pf-chip"><i class="fa-solid fa-building-columns" aria-hidden="true"></i> <?= h($campusName) ?></span><?php endif; ?>
            </div>
        </div>
        <div class="pf-complete<?= $completeMissing ? '' : ' is-done' ?>">
            <strong><span>Profile complete</span><b><?= $completePct ?>%</b></strong>
            <div class="bar" role="progressbar" aria-label="Profile completeness" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $completePct ?>"><span style="width: <?= $completePct ?>%"></span></div>
            <small><?php if ($isInbound): ?><?= $completeMissing ? 'Add your ' . h(strtolower(implode(', ', $completeMissing))) . ' so the office can reach you.' : 'Your contact details are complete.' ?><?php else: ?><?= $completeMissing ? 'Still needed to apply: ' . h(implode(', ', $completeMissing)) . '.' : 'Everything the Apply form needs is filled in.' ?><?php endif; ?></small>
        </div>
    </div>

    <!-- Tabs -->
    <nav class="profile-tabs" aria-label="Profile sections">
        <a href="?page=profile&tab=profile" class="profile-tab <?= $activeTab === 'profile' ? 'active' : '' ?>" <?= $activeTab === 'profile' ? 'aria-current="page"' : '' ?>><i class="fa-regular fa-id-card" aria-hidden="true"></i> Personal Info</a>
        <a href="?page=profile&tab=security" class="profile-tab <?= $activeTab === 'security' ? 'active' : '' ?>" <?= $activeTab === 'security' ? 'aria-current="page"' : '' ?>><i class="fa-solid fa-shield-halved" aria-hidden="true"></i> Security</a>
        <a href="?page=profile&tab=notifications" class="profile-tab <?= $activeTab === 'notifications' ? 'active' : '' ?>" <?= $activeTab === 'notifications' ? 'aria-current="page"' : '' ?>><i class="fa-regular fa-bell" aria-hidden="true"></i> Notifications<?php if ($unreadProfile): ?> <span class="pf-tab-count"><?= $unreadProfile ?></span><?php endif; ?></a>
        <?php if (!$isInbound): ?><a href="?page=profile&tab=danger" class="profile-tab danger-tab <?= $activeTab === 'danger' ? 'active' : '' ?>" <?= $activeTab === 'danger' ? 'aria-current="page"' : '' ?>><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> Danger Zone</a><?php endif; ?>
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
                            <small><?= h(($t = strtotime((string)$notification['created_at'])) ? date('M d, Y g:i A', $t) : '') ?></small>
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
    <?php if ($activeTab === 'profile' && $isInbound): ?>
    <?php $opt = ' <span class="opt">(optional)</span>'; ?>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
        <input type="hidden" name="action" value="update_profile">

        <div class="pf-card">
            <h3><i class="fa-solid fa-earth-asia" aria-hidden="true"></i> Your stay at PSU</h3>
            <p class="pf-sub">Managed by the Internationalization Office. Contact the office if anything is wrong.</p>
            <div class="profile-form-grid">
                <?php
                $ibFacts = [
                    ['user',     'Name',             trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: '—'],
                    ['mail',     'Sign-in email',    $user['email'] ?? '—'],
                    ['building', 'Home institution', ($inboundRec['home_institution'] ?? '') ?: '—'],
                    ['hash',     'Country',          ($inboundRec['country_name'] ?? '') ?: '—'],
                    ['cap',      'PSU program',      ($inboundRec['program_name'] ?? '') ?: 'To be assigned by the office'],
                    ['calendar', 'Stay',             $pfDay($inboundRec['arrival_date'] ?? null) . ' – ' . $pfDay($inboundRec['departure_date'] ?? null)],
                ];
                foreach ($ibFacts as $fi => [$fIcon, $fLabel, $fValue]): ?>
                    <div class="profile-form-group">
                        <label for="ib_fact_<?= $fi ?>"><?= h($fLabel) ?> <i class="fa-solid fa-lock lock" aria-hidden="true"></i></label>
                        <div class="input-wrapper"><?= $svg($icon[$fIcon]) ?>
                            <input type="text" id="ib_fact_<?= $fi ?>" value="<?= h($fValue) ?>" disabled></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="pf-card">
            <h3><i class="fa-regular fa-address-book" aria-hidden="true"></i> Contact details</h3>
            <p class="pf-sub">So the office can reach you during your stay.</p>
            <div class="profile-form-grid">
                <div class="profile-form-group">
                    <label for="pf_contact">Contact Number</label>
                    <div class="input-wrapper"><?= $svg($icon['phone']) ?>
                        <input type="tel" id="pf_contact" name="contact" maxlength="20" autocomplete="tel" value="<?= h($user['contact'] ?? '') ?>" placeholder="e.g. +81 90 1234 5678"></div>
                </div>
                <div class="profile-form-group">
                    <label for="pf_alt">Other Email<?= $opt ?></label>
                    <div class="input-wrapper"><?= $svg($icon['mail']) ?>
                        <input type="email" id="pf_alt" name="alternate_email" maxlength="150" autocomplete="email" value="<?= h($user['alternate_email'] ?? '') ?>" placeholder="e.g. personal email"></div>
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
                            <?php foreach (['Male', 'Female', 'Prefer not to say'] as $sx): ?>
                                <option value="<?= $sx ?>" <?= ($user['sex'] ?? '') === $sx ? 'selected' : '' ?>><?= $sx ?></option>
                            <?php endforeach; ?>
                        </select></div>
                </div>
            </div>
        </div>

        <div class="pf-savebar">
            <small>Change your password on the Security tab.</small>
            <button type="submit" class="btn-save"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i> Save Changes</button>
        </div>
    </form>
    <?php endif; ?>

    <?php if ($activeTab === 'profile' && !$isInbound): ?>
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
                        <input type="email" id="pf_alt" name="alternate_email" maxlength="150" autocomplete="email" value="<?= h($user['alternate_email'] ?? '') ?>" placeholder="<?= is_psu_institutional_email((string)($user['email'] ?? '')) ? 'juan.delacruz@gmail.com' : 'juan.delacruz@' . h(PSU_EMAIL_DOMAIN) ?>"></div>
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
    window.PROFILE_PROGRAMS_DATA = {
        PROGRAMS_BY_CAMPUS: <?= json_encode((object)$programsByCampus, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        selected: <?= json_encode($userProgram, JSON_HEX_TAG) ?>,
    };
    </script>
    <script src="../asset/js/user/profile_programs.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/user/profile_programs.js') ?>"></script>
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
                    <label for="pw_current"><?= $isInbound ? 'Current (or temporary) Password' : 'Current Password' ?></label>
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

<script src="../asset/js/user/profile.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/user/profile.js') ?>"></script>