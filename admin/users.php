<?php
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/role_helpers.php';

$pdo = db();

/* =========================
   HELPERS (guarded)
========================= */
if (!function_exists('h')) {
    function h($str): string {
        return htmlspecialchars((string) $str, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('initials')) {
    function initials(string $name): string {
        $parts = preg_split('/\s+/', trim($name));
        $out = '';
        foreach (array_slice($parts ?: [], 0, 2) as $p) {
            $out .= mb_strtoupper(mb_substr($p, 0, 1));
        }
        return $out ?: '?';
    }
}

if (!function_exists('logAudit')) {
    function logAudit(PDO $pdo, int $userId, string $action, string $description): void {
        try {
            $pdo->prepare("INSERT INTO audit_trail (user_id, action, description, created_at) VALUES (?, ?, ?, NOW())")
                ->execute([$userId, $action, $description]);
        } catch (Throwable $e) {
            error_log('audit log failed: ' . $e->getMessage());
        }
    }
}

/* Contact number: an 11-digit Philippine mobile number, 09XXXXXXXXX.
   Spaces/dashes are dropped and +63 / 63 is turned into 0. */
const CONTACT_DIGITS = 11;
if (!function_exists('normalizeContact')) {
    function normalizeContact(string $raw): string {
        $digits = preg_replace('/\D+/', '', trim($raw));
        if ($digits === '') return '';
        if (str_starts_with($digits, '63') && strlen($digits) === 12) $digits = '0' . substr($digits, 2);
        return $digits;
    }
}
if (!function_exists('isValidContact')) {
    function isValidContact(string $normalized): bool {
        return $normalized === '' || (bool)preg_match('/^09\d{9}$/', $normalized);
    }
}

if (!function_exists('generateEmail')) {
    function generateEmail(string $firstName, string $lastName, string $role): string {
        $prefix = match (strtolower($role)) {
            'super admin' => 'SA', 'admin' => 'AD', 'applicant' => 'AP',
            'campus coordinator' => 'CC', 'ovplia staff' => 'OS',
            'approving official' => 'AO', 'bor secretary' => 'BS',
            default => 'US',
        };
        $first = strtolower(mb_substr($firstName, 0, 1));
        $last  = strtolower(preg_replace('/[^a-z]/i', '', $lastName));
        return $prefix . $first . $last . '@psuxizn.com';
    }
}

/* Sir Kim: student / employee number when creating accounts, with no duplicates.
   Compared without spaces and case, so "21-LN-0123" and "21-ln-0123 " are the same number. */
if (!function_exists('idNumberTaken')) {
    function idNumberTaken(PDO $pdo, string $value, int $excludeId = 0): bool {
        try {
            $st = $pdo->prepare("SELECT 1 FROM users WHERE id <> ? AND (
                    UPPER(REPLACE(COALESCE(student_id_number, ''), ' ', '')) = UPPER(REPLACE(?, ' ', ''))
                 OR UPPER(REPLACE(COALESCE(employee_id_number, ''), ' ', '')) = UPPER(REPLACE(?, ' ', ''))) LIMIT 1");
            $st->execute([$excludeId, $value, $value]);
            return (bool)$st->fetchColumn();
        } catch (Throwable $e) {
            error_log('users.php id number check: ' . $e->getMessage());
            return false;
        }
    }
}
/* Inbound participants (visiting students / staff) have applicant accounts with account_type "Inbound".
   They are created on the Inbound Participants page and have no PSU campus, program or ID number. */
if (!function_exists('isInboundAccount')) {
    function isInboundAccount($accountType): bool {
        return strcasecmp(trim((string)$accountType), 'inbound') === 0;
    }
}

/* =========================
   AUTH CHECK
========================= */
if (!isset($_SESSION['user_id'])) {
    header('Location: ../public/login.php');
    exit();
}

$currentRole = adminCurrentRole();
$isSuperAdmin = ($currentRole === 'super admin');
$isCampusCoordinator = ($currentRole === 'campus coordinator');

$currentUserStmt = $pdo->prepare('SELECT campus_id FROM users WHERE id = ?');
$currentUserStmt->execute([(int)$_SESSION['user_id']]);
$currentCampusId = (int)($currentUserStmt->fetchColumn() ?: 0);

if (!in_array($currentRole, ['super admin', 'admin', 'campus coordinator'], true)) {
    $_SESSION['error'] = 'You are not allowed to access User Management.';
    header('Location: dashboard.php?page=home');
    exit();
}
if ($isCampusCoordinator && $currentCampusId <= 0) {
    http_response_code(403);
    exit('Your account is not assigned to a campus.');
}

$campuses = $pdo->query("SELECT id, campus_name FROM campuses WHERE status = 'active' ORDER BY campus_name")->fetchAll(PDO::FETCH_ASSOC);
$degreePrograms = $pdo->query("
    SELECT id, campus_id, program_name
    FROM degree_programs
    WHERE status = 'active'
    ORDER BY program_name
")->fetchAll(PDO::FETCH_ASSOC);

/* =========================
   CSRF TOKEN
========================= */
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf'];

/* =========================
   DELETE USER (POST)
========================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_id'])) {
    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        die("Invalid CSRF token");
    }

    $deleteId = (int) $_POST['delete_id'];

    if ($deleteId === (int)$_SESSION['user_id']) {
        $_SESSION['error'] = 'You cannot delete your own account.';
        header("Location: dashboard.php?page=users");
        exit();
    }

    $targetStmt = $pdo->prepare("SELECT user_role, campus_id, account_type, CONCAT(first_name, ' ', last_name) as name FROM users WHERE id = ?");
    $targetStmt->execute([$deleteId]);
    $target = $targetStmt->fetch(PDO::FETCH_ASSOC);

    if (!$target) {
        $_SESSION['error'] = 'User not found.';
        header("Location: dashboard.php?page=users");
        exit();
    }

    if ($isCampusCoordinator && (int)$target['campus_id'] !== $currentCampusId) {
        http_response_code(403);
        exit('You can only manage accounts from your campus.');
    }
    $targetRole = strtolower(str_replace('_', ' ', (string)$target['user_role']));
    if ($isCampusCoordinator && $targetRole !== 'applicant') {
        http_response_code(403);
        exit('Campus coordinators can only manage applicant accounts.');
    }
    if (!$isSuperAdmin && $targetRole === 'campus coordinator') {
        http_response_code(403);
        exit('Only a Super Admin can delete a campus coordinator.');
    }
    if (!$isSuperAdmin && $targetRole === 'super admin') {
        $_SESSION['error'] = 'Only a Super Admin can delete another Super Admin.';
        header("Location: dashboard.php?page=users");
        exit();
    }

    try {
        $pdo->beginTransaction();
        if (isInboundAccount($target['account_type'] ?? '')) {
            /* Keep the inbound record; only its portal link is removed. A new account can be
               created later by saving the participant's email again on the Inbound Participants page. */
            try {
                $pdo->prepare("UPDATE inbound_participants SET user_id = NULL WHERE user_id = ?")->execute([$deleteId]);
            } catch (Throwable $e) { /* inbound table not installed */ }
        }
        $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$deleteId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('users.php delete: ' . $e->getMessage());
        $_SESSION['error'] = "{$target['name']} could not be deleted because other records (for example applications or documents) still belong to this account. Set the account to Inactive instead.";
        header("Location: dashboard.php?page=users");
        exit();
    }
    logAudit($pdo, (int)$_SESSION['user_id'], 'delete_user', "Deleted user account #{$deleteId} ({$target['name']})");

    $_SESSION['flash'] = isInboundAccount($target['account_type'] ?? '')
        ? 'Portal account deleted. The inbound participant record is kept; save their email on the Inbound Participants page to create a new account.'
        : 'User account deleted successfully.';
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    header("Location: dashboard.php?page=users");
    exit();
}

/* =========================
   CREATE USER (POST)
========================= */
$createErrors  = [];
$createSuccess = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['user_create'])) {
    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        die("Invalid CSRF token");
    }

    $firstName     = trim($_POST['first_name']    ?? '');
    $middleName    = trim($_POST['middle_name']    ?? '');
    $lastName      = trim($_POST['last_name']      ?? '');
    $extensionName = trim($_POST['extension_name'] ?? '');
    $birthdate     = trim($_POST['birthdate']      ?? '');
    $role          = strtolower(trim($_POST['role'] ?? ''));
    $accountType   = strtolower(trim($_POST['account_type'] ?? ''));
    $campusId      = $isCampusCoordinator ? $currentCampusId : (int)($_POST['campus_id'] ?? 0);
    $program       = trim($_POST['program']        ?? '');
    $contact       = normalizeContact((string)($_POST['contact'] ?? ''));
    $password      = $_POST['password']            ?? '';
    $idNumber      = trim((string)($_POST['id_number'] ?? ''));

    if ($firstName === '' || $lastName === '' || $role === '') {
        $createErrors[] = 'Please fill in all required fields.';
    }

    if (!in_array($role, [
        'super admin', 'admin', 'applicant', 'campus coordinator',
        'ovplia staff', 'approving official', 'bor secretary',
    ], true)) {
        $createErrors[] = 'Invalid role.';
    }
    if ($role === 'campus coordinator' && !$isSuperAdmin) {
        $createErrors[] = 'Only a Super Admin can create a campus coordinator.';
    }
    if ($isCampusCoordinator && $role !== 'applicant') {
        $createErrors[] = 'Campus coordinators can create applicant accounts only.';
    }
    if (!$isSuperAdmin && $role === 'super admin') {
        $createErrors[] = 'Only a Super Admin can create another Super Admin.';
    }
    if ($role === 'applicant' && !in_array($accountType, ['student', 'faculty', 'non-teaching'], true)) {
        $createErrors[] = 'Choose Student, Faculty, or Non-teaching as the applicant type.';
    }
    if ($role === 'applicant' && ($program === '' || $campusId <= 0)) {
        $createErrors[] = 'Campus and degree program are required for applicant accounts.';
    }
    if ($role === 'campus coordinator' && $campusId <= 0) {
        $createErrors[] = 'Choose a campus for the coordinator account.';
    }
    $idLabel = $accountType === 'student' ? 'student number' : 'employee number';
    if ($role === 'applicant') {
        if ($idNumber === '') {
            $createErrors[] = 'Enter the ' . $idLabel . ' for the applicant account.';
        } elseif (mb_strlen($idNumber) > 30 || !preg_match('/^[A-Za-z0-9][A-Za-z0-9 \-\/.]*$/', $idNumber)) {
            $createErrors[] = 'The ' . $idLabel . ' may use letters, numbers, spaces, - / . (30 characters max).';
        } elseif (idNumberTaken($pdo, $idNumber)) {
            $createErrors[] = 'That ' . $idLabel . ' already belongs to another account.';
        }
    }
    if ($campusId > 0) {
        $campusCheck = $pdo->prepare("SELECT id FROM campuses WHERE id = ? AND status = 'active'");
        $campusCheck->execute([$campusId]);
        if (!$campusCheck->fetchColumn()) {
            $createErrors[] = 'Choose a valid active campus.';
        }
    }
    if ($role === 'applicant' && $program !== '') {
        $degreeCheck = $pdo->prepare("SELECT id FROM degree_programs WHERE campus_id = ? AND program_name = ? AND status = 'active'");
        $degreeCheck->execute([$campusId, $program]);
        if (!$degreeCheck->fetchColumn()) {
            $createErrors[] = 'Choose a degree program offered by the selected campus.';
        }
    }
    if ($role === 'campus coordinator' && $campusId > 0) {
        $coordinatorCheck = $pdo->prepare("
            SELECT id FROM users
            WHERE campus_id = ? AND LOWER(REPLACE(user_role, '_', ' ')) = 'campus coordinator'
            LIMIT 1
        ");
        $coordinatorCheck->execute([$campusId]);
        if ($coordinatorCheck->fetchColumn()) {
            $createErrors[] = 'A campus coordinator account already exists for that campus.';
        }
    }
    if (!isValidContact($contact)) {
        $createErrors[] = 'Enter an 11-digit mobile number starting with 09 (e.g. 09171234567).';
    }
    if (strlen($password) < 8) {
        $createErrors[] = 'Password must be at least 8 characters long.';
    }

    if (!$createErrors) {
        /* Two people can share a name: APjcruz@…, then APjcruz2@…, APjcruz3@… */
        $baseEmail    = generateEmail($firstName, $lastName, $role);
        $createdEmail = $baseEmail;
        $check = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
        for ($n = 2; $n <= 200; $n++) {
            $check->execute([$createdEmail]);
            if (!$check->fetch()) break;
            $createdEmail = preg_replace('/@/', $n . '@', $baseEmail, 1);
        }
        $check->execute([$createdEmail]);

        if ($check->fetch()) {
            $createErrors[] = 'No free email could be generated for this name. Please contact the system administrator.';
        } else {
            try {
                $pdo->prepare("
                    INSERT INTO users
                        (first_name, middle_name, last_name, extension_name,
                         birthdate, program, email, contact, user_role, account_type, campus_id,
                         student_id_number, employee_id_number,
                         status, password_hash, created_at)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                ")->execute([
                    $firstName, $middleName ?: null, $lastName, $extensionName ?: null,
                    $birthdate ?: null, $program ?: null, $createdEmail, $contact ?: null,
                    $role, $role === 'applicant' ? $accountType : 'Student', $campusId ?: null,
                    ($role === 'applicant' && $accountType === 'student') ? $idNumber : null,
                    ($role === 'applicant' && $accountType !== 'student') ? $idNumber : null,
                    'active', password_hash($password, PASSWORD_DEFAULT), date('Y-m-d H:i:s'),
                ]);

                $newId = (int)$pdo->lastInsertId();
                logAudit($pdo, (int)$_SESSION['user_id'], 'create_user', "Created new {$role} account #{$newId} ({$firstName} {$lastName})");

                $createSuccess = true;
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
                $_SESSION['flash'] = "Account created for {$firstName} {$lastName}. Sign-in email: {$createdEmail}";
                header('Location: dashboard.php?page=users');
                exit();
            } catch (PDOException $e) {
                $createErrors[] = 'Database error. Please try again.';
                error_log('users.php create error: ' . $e->getMessage());
            }
        }
    }
}

/* =========================
   EDIT USER (POST / GET)
========================= */
$editErrors  = [];
$editSuccess = false;
$editUser    = null;
$editId      = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['user_edit'])) {
    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        die("Invalid CSRF token");
    }

    $editId        = (int) ($_POST['edit_id'] ?? 0);
    $firstName     = trim($_POST['edit_first_name']     ?? '');
    $middleName    = trim($_POST['edit_middle_name']     ?? '');
    $lastName      = trim($_POST['edit_last_name']       ?? '');
    $extensionName = trim($_POST['edit_extension_name']  ?? '');
    $email         = trim($_POST['edit_email']           ?? '');
    $role          = strtolower(trim($_POST['edit_role'] ?? ''));
    $accountType   = strtolower(trim($_POST['edit_account_type'] ?? ''));
    $campusId      = $isCampusCoordinator ? $currentCampusId : (int)($_POST['edit_campus_id'] ?? 0);
    $program       = trim($_POST['edit_program'] ?? '');
    $status        = strtolower(trim($_POST['edit_status'] ?? ''));
    $contact       = normalizeContact((string)($_POST['edit_contact'] ?? ''));
    $password      = $_POST['edit_password'] ?? '';
    $idNumber      = trim((string)($_POST['edit_id_number'] ?? ''));

    /* Inbound accounts keep their type and have no campus / program / ID number */
    $inbStmt = $pdo->prepare("SELECT account_type FROM users WHERE id = ?");
    $inbStmt->execute([$editId]);
    $editTargetInbound = isInboundAccount($inbStmt->fetchColumn());
    if ($editTargetInbound) {
        $role = 'applicant';
        $accountType = 'inbound';
        $campusId = 0;
        $program = '';
        $idNumber = '';
    }

    if ($firstName === '') $editErrors[] = 'First name is required.';
    if ($lastName  === '') $editErrors[] = 'Last name is required.';
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) $editErrors[] = 'Valid email is required.';
    if (!in_array($role, [
        'super admin', 'admin', 'applicant', 'campus coordinator',
        'ovplia staff', 'approving official', 'bor secretary',
    ], true)) $editErrors[] = 'Invalid role.';
    if (!in_array($status, ['active', 'inactive'], true)) $editErrors[] = 'Invalid status.';
    if ($password !== '' && strlen($password) < 8) $editErrors[] = 'Password must be at least 8 characters.';
    if (!isValidContact($contact)) $editErrors[] = 'Enter an 11-digit mobile number starting with 09 (e.g. 09171234567).';
    if ($isCampusCoordinator && $role !== 'applicant') $editErrors[] = 'Campus coordinators can only manage applicant accounts.';
    if ($role === 'applicant' && !$editTargetInbound && !in_array($accountType, ['student', 'faculty', 'non-teaching'], true)) {
        $editErrors[] = 'Choose Student, Faculty, or Non-teaching as the applicant type.';
    }
    if ($role === 'applicant' && !$editTargetInbound && ($campusId <= 0 || $program === '')) {
        $editErrors[] = 'Campus and degree program are required for applicant accounts.';
    }
    if ($role === 'applicant' && $idNumber !== '') {
        $editIdLabel = $accountType === 'student' ? 'student number' : 'employee number';
        if (mb_strlen($idNumber) > 30 || !preg_match('/^[A-Za-z0-9][A-Za-z0-9 \-\/.]*$/', $idNumber)) {
            $editErrors[] = 'The ' . $editIdLabel . ' may use letters, numbers, spaces, - / . (30 characters max).';
        } elseif (idNumberTaken($pdo, $idNumber, $editId)) {
            $editErrors[] = 'That ' . $editIdLabel . ' already belongs to another account.';
        }
    }
    if ($campusId > 0) {
        $campusCheck = $pdo->prepare("SELECT id FROM campuses WHERE id = ? AND status = 'active'");
        $campusCheck->execute([$campusId]);
        if (!$campusCheck->fetchColumn()) $editErrors[] = 'Choose a valid active campus.';
    }
    if ($role === 'applicant' && $program !== '') {
        $degreeCheck = $pdo->prepare("SELECT id FROM degree_programs WHERE campus_id = ? AND program_name = ? AND status = 'active'");
        $degreeCheck->execute([$campusId, $program]);
        if (!$degreeCheck->fetchColumn()) $editErrors[] = 'Choose a degree program offered by the selected campus.';
    }
    if ($role === 'campus coordinator' && $campusId > 0) {
        $coordinatorCheck = $pdo->prepare("
            SELECT id FROM users
            WHERE campus_id = ? AND LOWER(REPLACE(user_role, '_', ' ')) = 'campus coordinator' AND id <> ?
            LIMIT 1
        ");
        $coordinatorCheck->execute([$campusId, $editId]);
        if ($coordinatorCheck->fetchColumn()) {
            $editErrors[] = 'A campus coordinator account already exists for that campus.';
        }
    }
    if (!$isSuperAdmin && $role === 'super admin') {
        $editErrors[] = 'Only a Super Admin can grant Super Admin privileges.';
    }
    if (!$isSuperAdmin && $role === 'campus coordinator') {
        $editErrors[] = 'Only a Super Admin can assign the campus coordinator role.';
    }
    if ($role === 'campus coordinator' && $campusId <= 0) {
        $editErrors[] = 'Choose a campus for the coordinator account.';
    }

    $targetStmt = $pdo->prepare("SELECT user_role, campus_id FROM users WHERE id = ?");
    $targetStmt->execute([$editId]);
    $target = $targetStmt->fetch(PDO::FETCH_ASSOC);
    $targetRole = strtolower(str_replace('_', ' ', (string)($target['user_role'] ?? '')));

    if (!$target) $editErrors[] = 'User account not found.';
    if (!$isSuperAdmin && $targetRole === 'campus coordinator') {
        $editErrors[] = 'Only a Super Admin can edit a campus coordinator.';
    }
    if ($isCampusCoordinator && $target && (int)$target['campus_id'] !== $currentCampusId) {
        $editErrors[] = 'You can only manage accounts from your campus.';
    }
    if ($isCampusCoordinator && $targetRole !== 'applicant') {
        $editErrors[] = 'Campus coordinators can only manage applicant accounts.';
    }
    if (!$isSuperAdmin && $targetRole === 'super admin') {
        $editErrors[] = 'Only a Super Admin can edit another Super Admin.';
    }

    if (empty($editErrors)) {
        $check = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ? LIMIT 1");
        $check->execute([$email, $editId]);
        if ($check->fetch()) {
            $editErrors[] = 'Email already exists for another account.';
        }
    }

    if (empty($editErrors)) {
        $params = [
            ':first_name'     => $firstName,
            ':last_name'      => $lastName,
            ':extension_name' => $extensionName ?: null,
            ':email'          => $email,
            ':user_role'      => $role,
            ':middle_name'    => $middleName ?: null,
            ':program'        => ($role === 'applicant' && !$editTargetInbound) ? $program : null,
            ':account_type'   => $editTargetInbound ? 'Inbound' : ($role === 'applicant' ? $accountType : 'Student'),
            ':campus_id'      => $editTargetInbound ? null : ($role === 'applicant' ? $campusId : ($campusId ?: null)),
            ':status'         => $status,
            ':contact'        => $contact !== '' ? $contact : null,
            ':id'             => $editId,
        ];

        if ($password !== '') {
            $params[':password_hash'] = password_hash($password, PASSWORD_DEFAULT);
            $sql = "UPDATE users SET first_name=:first_name, middle_name=:middle_name, last_name=:last_name,
                        extension_name=:extension_name, email=:email, user_role=:user_role,
                        program=:program, account_type=:account_type, campus_id=:campus_id,
                        status=:status, contact=:contact, password_hash=:password_hash WHERE id=:id";
        } else {
            $sql = "UPDATE users SET first_name=:first_name, middle_name=:middle_name, last_name=:last_name,
                        extension_name=:extension_name, email=:email, user_role=:user_role,
                        program=:program, account_type=:account_type, campus_id=:campus_id,
                        status=:status, contact=:contact WHERE id=:id";
        }

        if ($role === 'applicant' && !$editTargetInbound && $idNumber !== '') {
            // The number goes in the column for the applicant type; left blank = keep what is saved
            $sql = str_replace(' WHERE id=:id', ', student_id_number=:sid, employee_id_number=:eid WHERE id=:id', $sql);
            $params[':sid'] = $accountType === 'student' ? $idNumber : null;
            $params[':eid'] = $accountType === 'student' ? null : $idNumber;
        }
        $pdo->prepare($sql)->execute($params);
        logAudit($pdo, (int)$_SESSION['user_id'], 'update_user', "Updated user account #{$editId} ({$firstName} {$lastName})");

        $editSuccess = true;
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        $_SESSION['flash'] = "Changes saved for {$firstName} {$lastName}.";
        header('Location: dashboard.php?page=users');
        exit();
    }

    // Re-fetch the target so the modal re-renders with the original DB values
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$editId]);
    $editUser = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

} elseif (isset($_GET['edit_id'])) {
    $editId = (int) $_GET['edit_id'];
    $stmt   = $pdo->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$editId]);
    $editUser = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($editUser && !$isSuperAdmin && strtolower($editUser['user_role']) === 'super admin') {
        $_SESSION['error'] = 'Only a Super Admin can edit another Super Admin.';
        header("Location: dashboard.php?page=users");
        exit();
    }
    if ($editUser && $isCampusCoordinator && (int)$editUser['campus_id'] !== $currentCampusId) {
        http_response_code(403);
        exit('You can only manage accounts from your campus.');
    }
    if ($editUser && $isCampusCoordinator && strtolower((string)$editUser['user_role']) !== 'applicant') {
        http_response_code(403);
        exit('Campus coordinators can only manage applicant accounts.');
    }
    if ($editUser && !$isSuperAdmin && strtolower((string)$editUser['user_role']) === 'campus coordinator') {
        http_response_code(403);
        exit('Only a Super Admin can edit a campus coordinator.');
    }
}

$editIsInbound = $editUser && isInboundAccount($editUser['account_type'] ?? '');

$reopenCreateModal = ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['user_create']) && !empty($createErrors));
$reopenEditModal   = ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['user_edit']) && !empty($editErrors)) || ($editUser !== null && isset($_GET['edit_id']));

/* =========================
   USERS
   All users are loaded and paged in the browser (10 per page), so search and the
   filters look through every account, not only the 10 on the current page.
========================= */
$limit = 10;
$stmt = $pdo->prepare("
    SELECT u.id, u.first_name, u.last_name, u.extension_name, u.email, u.user_role, u.account_type,
           u.student_id_number, u.employee_id_number,
           u.campus_id, c.campus_name, u.status, u.created_at
    FROM users u
    LEFT JOIN campuses c ON c.id = u.campus_id
    WHERE (:campus_id = 0 OR (
        u.campus_id = :campus_id2
        AND LOWER(REPLACE(u.user_role, '_', ' ')) = 'applicant'
    ))
    ORDER BY u.id DESC
");
$stmt->bindValue(':campus_id', $isCampusCoordinator ? $currentCampusId : 0, PDO::PARAM_INT);
$stmt->bindValue(':campus_id2', $isCampusCoordinator ? $currentCampusId : 0, PDO::PARAM_INT);
$stmt->execute();
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);
$totalUsers = count($users);
$activeUsers = count(array_filter($users, static fn($u) => strtolower((string)$u['status']) === 'active'));
?>

<link rel="stylesheet" href="../asset/css/users.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Fraunces:wght@600;700&display=swap" rel="stylesheet">
<style>
/* Contact number field: phone icon inside the input */
.contact-input { position: relative; width: 100%; }
.contact-input > i { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); font-size: .8rem; color: #94a3b8; pointer-events: none; }
.contact-input > input.contact-field { width: 100%; padding-left: 34px !important; }
.contact-input > input.contact-field:focus + i, .contact-input:focus-within > i { color: #1d3f93; }
.contact-input > input.contact-field:not(:placeholder-shown):invalid { border-color: #fca5a5; }
.contact-count { float: right; font-weight: 600; color: #94a3b8; font-variant-numeric: tabular-nums; }
.contact-count.is-done { color: #15803d; }
.um-note { display: flex; gap: 10px; align-items: flex-start; margin: 0 0 14px; padding: 10px 12px; border-radius: 10px; background: #eef3fb; border: 1px solid #c4d2ec; color: #0c1f4a; font-size: .84rem; line-height: 1.5; }
.um-note i { margin-top: 3px; color: #1d3f93; }
.um-note a { color: #1d3f93; font-weight: 700; }
.badge.badge-inbound { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
.um-saved { display: inline-flex; align-items: center; gap: 6px; margin: 0 0 12px; font-size: .85rem; font-weight: 600; color: #047857; transition: opacity .6s; }
.um-saved i { color: #16a34a; }
.um-saved.is-gone { opacity: 0; }
.um-sub { display: block; font-size: .75rem; color: #64748b; font-weight: 500; }
.um-cell-text { display: flex; flex-direction: column; min-width: 0; }
.um-pw-row { display: flex; gap: 8px; }
.um-pw-row input { flex: 1; }
.um-gen { flex-shrink: 0; padding: 0 14px; border-radius: 8px; border: 1px solid #c4d2ec; background: #fff; color: #1d3f93; font-weight: 600; font-size: .82rem; cursor: pointer; white-space: nowrap; }
.um-gen:hover { background: #eef3fb; }
#umNoMatch td { text-align: center; padding: 28px; color: #64748b; }
</style>

<div class="content apps-page">

    <?php if (isset($_SESSION['error'])): ?>
        <div class="error-box" role="alert">
            <i class="fa-solid fa-circle-exclamation"></i> <?= h($_SESSION['error']) ?>
        </div>
        <?php unset($_SESSION['error']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['flash'])): ?>
        <div class="um-saved" id="umSaved" role="status"><i class="fa-solid fa-check" aria-hidden="true"></i> <?= h($_SESSION['flash']) ?></div>
        <?php unset($_SESSION['flash']); ?>
    <?php endif; ?>

    <header class="pp-head">
        <h2 class="pp-head-title">User Management</h2>
        <p class="pp-head-sub"><?= $isCampusCoordinator ? 'Manage applicant accounts for your campus.' : 'Manage system accounts, coordinator assignments, and applicant types.' ?></p>
    </header>

    <div class="apps-toolbar">
        <div class="search-wrap">
            <i class="fa fa-search"></i>
            <input type="text" id="searchInput" placeholder="Search by name / email / ID number">
        </div>
        <button class="apps-btn" id="openModalBtn" type="button">
            <i class="fa fa-plus"></i> Add Account
        </button>
    </div>

    <div class="apps-filter">
        <select class="filter-select" id="roleFilter" aria-label="Filter by role">
            <option value="">All Roles</option>
            <option value="super admin">Super Admin</option>
            <option value="admin">Admin</option>
            <option value="campus coordinator">Campus Coordinator</option>
            <option value="ovplia staff">OVPLIA Staff</option>
            <option value="approving official">Approving Official</option>
            <option value="bor secretary">BOR Secretary</option>
            <option value="applicant">Applicant</option>
            <option value="inbound">Inbound Participant</option>
        </select>
        <select class="filter-select" id="statusFilter" aria-label="Filter by status">
            <option value="">All Status</option>
            <option value="active">Active</option>
            <option value="inactive">Inactive</option>
        </select>
        <?php if (!$isCampusCoordinator && $campuses): ?>
            <select class="filter-select" id="campusFilter" aria-label="Filter by campus">
                <option value="">All Campuses</option>
                <?php foreach ($campuses as $campus): ?>
                    <option value="<?= (int)$campus['id'] ?>"><?= h($campus['campus_name']) ?></option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
    </div>

    <div class="table-card">
        <table>
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Role</th>
                    <th>Applicant Type</th>
                    <th>Campus</th>
                    <th>Status</th>
                    <th>Created</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody id="tableBody">
            <?php if (!empty($users)): ?>
                <?php foreach ($users as $u): ?>
                    <?php
                        $fullname = trim(
                            $u['first_name'] . ' ' . $u['last_name'] .
                            (!empty($u['extension_name']) ? ' ' . $u['extension_name'] : '')
                        );
                        $role   = strtolower(str_replace('_', ' ', (string)$u['user_role']));
                        $status = strtolower($u['status']);
                        $rowInbound = isInboundAccount($u['account_type'] ?? '');
                        $rowId = trim((string)(($u['student_id_number'] ?? '') ?: ($u['employee_id_number'] ?? '')));
                    ?>
                    <tr data-name="<?= h(mb_strtolower($fullname . ' ' . ($u['email'] ?? '') . ' ' . $rowId)) ?>"
                        data-role="<?= h($role) ?>"
                        data-status="<?= h($status) ?>"
                        data-campus="<?= (int)($u['campus_id'] ?? 0) ?>"
                        data-inbound="<?= $rowInbound ? '1' : '0' ?>">

                        <td>
                            <div class="user-name-cell">
                                <div class="user-avatar"><?= h(initials($fullname)) ?></div>
                                <span class="um-cell-text">
                                    <span><?= h($fullname) ?></span>
                                    <span class="um-sub"><?= h($u['email'] ?? '') ?><?= $rowId !== '' ? ' · ' . h($rowId) : '' ?></span>
                                </span>
                            </div>
                        </td>
                        <td>
                            <span class="badge"><?= h(ucwords($role)) ?></span>
                        </td>
                        <td>
                            <?php if ($rowInbound): ?>
                                <span class="badge badge-inbound"><i class="fa-solid fa-plane-arrival"></i> Inbound</span>
                            <?php else: ?>
                                <?= h($role === 'applicant' && $u['account_type'] ? ucwords((string)$u['account_type']) : '—') ?>
                            <?php endif; ?>
                        </td>
                        <td><?= h($u['campus_name'] ?? '—') ?></td>
                        <td>
                            <span class="status-badge status-<?= h($status) ?>">
                                <?= h(ucfirst($u['status'])) ?>
                            </span>
                        </td>
                        <td><?= !empty($u['created_at']) && strtotime((string)$u['created_at']) > 0 ? date('M d, Y', strtotime((string)$u['created_at'])) : '—' ?></td>
                        <td>
                            <div class="actions">
                                <a href="?page=users&edit_id=<?= (int)$u['id'] ?>"
                                   class="action-btn edit-btn"
                                   title="Edit user"
                                   aria-label="Edit <?= h($fullname) ?>">
                                    <i class="fa fa-pen"></i>
                                </a>
                                <form method="POST" style="display:inline;" class="delete-user-form">
                                    <input type="hidden" name="delete_id" value="<?= (int)$u['id'] ?>">
                                    <input type="hidden" name="csrf"      value="<?= h($csrf) ?>">
                                    <button type="submit"
                                            class="action-btn delete-btn"
                                            title="Delete user"
                                            aria-label="Delete <?= h($fullname) ?>"
                                            data-name="<?= h($fullname) ?>"
                                            data-inbound="<?= $rowInbound ? '1' : '0' ?>">
                                        <i class="fa fa-trash"></i>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td colspan="7">
                        <div class="empty-state">
                            <div class="empty-state-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
                                    <circle cx="9" cy="7" r="4"/>
                                    <path d="M22 21v-2a4 4 0 0 0-3-3.87"/>
                                    <path d="M16 3.13a4 4 0 0 1 0 7.75"/>
                                </svg>
                            </div>
                            <h3>No users found</h3>
                            <p>Click "Add Account" to create your first user.</p>
                        </div>
                    </td>
                </tr>
            <?php endif; ?>
                <tr id="umNoMatch" style="display:none;"><td colspan="7">No users match your search or filters.</td></tr>
            </tbody>
        </table>

        <div class="pagination">
            <span id="pageInfo">Showing <?= min($limit, $totalUsers) ?> of <?= $totalUsers ?> user<?= $totalUsers === 1 ? '' : 's' ?> · <?= $activeUsers ?> active</span>
            <div class="pages" id="pageButtons"></div>
        </div>
    </div>
</div>

<!-- CREATE USER MODAL -->
<div id="createModal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="createModalTitle">
    <div class="modal-box">
        <div class="modal-header">
            <div class="modal-header-left">
                <div class="modal-icon"><i class="fa-solid fa-user-plus"></i></div>
                <div>
                    <h3 id="createModalTitle">Add Account</h3>
                    <p>Super Admins can create campus coordinators; campus coordinators create applicant accounts for their campus.</p>
                </div>
            </div>
            <button class="modal-close" id="closeCreateModalBtn" type="button" aria-label="Close modal">
                <i class="fa fa-xmark"></i>
            </button>
        </div>

        <div class="modal-body">
            <?php if (!empty($createErrors)): ?>
                <div class="error-box" role="alert">
                    <?php foreach ($createErrors as $err): ?>
                        <div><i class="fa-solid fa-circle-exclamation"></i> <?= h($err) ?></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($createSuccess): ?>
                <div class="success-box" role="status">
                    <div><strong><i class="fa-solid fa-circle-check"></i> Account created successfully!</strong></div>
                    <div class="success-detail">
                        The user can now log in using their email and the password you set.
                    </div>
                </div>
            <?php endif; ?>

            <?php if (!$isCampusCoordinator): ?>
                <div class="um-note"><i class="fa-solid fa-plane-arrival" aria-hidden="true"></i>
                    <span>Adding a visiting (inbound) participant? Use the <a href="dashboard.php?page=inbound_students">Inbound Participants</a> page. It creates their portal account and links it to their PSU program.</span>
                </div>
            <?php endif; ?>
            <form method="POST" id="createUserForm">
                <input type="hidden" name="user_create" value="1">
                <input type="hidden" name="csrf"         value="<?= h($csrf) ?>">

                <div class="form-section-title">Personal Details</div>
                <div class="form-grid">
                    <div class="form-group col-5">
                        <label>First Name <span class="required">*</span></label>
                        <input type="text" name="first_name" required value="<?= h($_POST['first_name'] ?? '') ?>">
                    </div>
                    <div class="form-group col-2">
                        <label>M.I.</label>
                        <input type="text" name="middle_name" maxlength="5" placeholder="-" value="<?= h($_POST['middle_name'] ?? '') ?>">
                    </div>
                    <div class="form-group col-5">
                        <label>Last Name <span class="required">*</span></label>
                        <input type="text" name="last_name" required value="<?= h($_POST['last_name'] ?? '') ?>">
                    </div>
                    <div class="form-group col-4">
                        <label>Extension</label>
                        <select name="extension_name">
                            <?php
                            $extensions   = ['', 'Jr.', 'Sr.', 'I', 'II', 'III', 'IV'];
                            $selectedCExt = $_POST['extension_name'] ?? '';
                            foreach ($extensions as $ext):
                            ?>
                                <option value="<?= h($ext) ?>" <?= $selectedCExt === $ext ? 'selected' : '' ?>>
                                    <?= $ext === '' ? 'None' : h($ext) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group col-4">
                        <label>Birthdate</label>
                        <input type="date" name="birthdate" value="<?= h($_POST['birthdate'] ?? '') ?>">
                    </div>
                    <div class="form-group col-4">
                        <label>System Role <span class="required">*</span></label>
                        <select name="role" id="roleSelect" required>
                            <?php
                            /* Every role the server accepts; Super Admin and Campus Coordinator only for Super Admins */
                            $roles = [
                                'applicant'          => 'Applicant',
                                'admin'              => 'Admin',
                                'campus coordinator' => 'Campus Coordinator',
                                'ovplia staff'       => 'OVPLIA Staff',
                                'approving official' => 'Approving Official',
                                'bor secretary'      => 'BOR Secretary',
                                'super admin'        => 'Super Admin',
                            ];
                            if (!$isSuperAdmin) unset($roles['super admin'], $roles['campus coordinator']);
                            if ($isCampusCoordinator) $roles = ['applicant' => 'Applicant'];
                            $selectedCRole = $_POST['role'] ?? 'applicant';
                            foreach ($roles as $val => $label):
                            ?>
                                <option value="<?= h($val) ?>" <?= $selectedCRole === $val ? 'selected' : '' ?>>
                                    <?= h($label) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group col-6" id="campusField">
                        <label>Campus <span class="required">*</span></label>
                        <select name="campus_id" id="campusSelect" <?= $isCampusCoordinator ? 'disabled' : '' ?>>
                            <option value="">Select Campus</option>
                            <?php foreach ($campuses as $campus): ?>
                                <option value="<?= (int)$campus['id'] ?>" <?= (int)($_POST['campus_id'] ?? $currentCampusId) === (int)$campus['id'] ? 'selected' : '' ?>><?= h($campus['campus_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($isCampusCoordinator): ?><input type="hidden" name="campus_id" value="<?= $currentCampusId ?>"><?php endif; ?>
                    </div>
                    <div class="form-group col-6" id="accountTypeField">
                        <label>Applicant Type <span class="required">*</span></label>
                        <select name="account_type" id="accountTypeSelect">
                            <option value="">Select type</option>
                            <?php foreach (['student' => 'Student', 'faculty' => 'Faculty', 'non-teaching' => 'Non-teaching'] as $value => $label): ?>
                                <option value="<?= h($value) ?>" <?= ($_POST['account_type'] ?? '') === $value ? 'selected' : '' ?>><?= h($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group col-6" id="programField">
                        <label>Degree Program <span class="required">*</span></label>
                        <select name="program" id="programSelect">
                            <option value="">Select Degree Program</option>
                            <?php foreach ($degreePrograms as $degree): ?>
                                <option value="<?= h($degree['program_name']) ?>" data-campus="<?= (int)$degree['campus_id'] ?>" <?= ($_POST['program'] ?? '') === $degree['program_name'] ? 'selected' : '' ?>><?= h($degree['program_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="form-instructions">Required for applicant accounts; options follow the selected campus.</p>
                    </div>
                    <div class="form-group col-6" id="idNumberField">
                        <label for="idNumberInput"><span id="idNumberLabel">Student Number</span> <span class="required">*</span></label>
                        <input type="text" name="id_number" id="idNumberInput" maxlength="30" autocomplete="off"
                               placeholder="e.g. 21-LN-0123" value="<?= h($_POST['id_number'] ?? '') ?>">
                        <p class="form-instructions">Must be unique. Students use their student number; faculty and non-teaching staff their employee number.</p>
                    </div>
                </div>

                <div class="form-section-title">Contact &amp; Account</div>
                <div class="form-grid">
                    <div class="form-group col-6">
                        <label for="createContact">Contact Number</label>
                        <div class="contact-input">
                            <i class="fa-solid fa-phone" aria-hidden="true"></i>
                            <input type="tel" id="createContact" name="contact" class="contact-field"
                                   inputmode="numeric" autocomplete="tel" maxlength="11" minlength="11"
                                   placeholder="09XXXXXXXXX"
                                   pattern="09[0-9]{9}"
                                   title="11-digit mobile number starting with 09, e.g. 09171234567"
                                   value="<?= h($_POST['contact'] ?? '') ?>">
                        </div>
                        <p class="form-instructions">Optional. 11 digits, starting with 09 (e.g. 09171234567). <span class="contact-count" data-for="createContact">0/11</span></p>
                    </div>
                    <div class="form-group col-6">
                        <label>Generated Email Preview</label>
                        <input type="text" id="emailPreview" readonly placeholder="Fill in name and role to preview">
                        <p class="form-instructions">Generated from the role and name. If it is taken, a number is added (e.g. APjcruz2@psuxizn.com).</p>
                    </div>
                    <div class="form-group col-12">
                        <label>Initial Password <span class="required">*</span></label>
                        <div class="um-pw-row">
                            <input type="password" name="password" id="createPassword" required minlength="8" placeholder="Minimum 8 characters" autocomplete="new-password">
                            <button type="button" class="um-gen" id="genPassword"><i class="fa-solid fa-wand-magic-sparkles"></i> Generate</button>
                        </div>
                        <p class="form-instructions">Set a secure initial password, or click Generate (it is shown so you can copy it). Share it with the user securely.</p>
                    </div>
                </div>

                <div class="form-actions">
                    <button type="button" class="btn-cancel" id="cancelCreateModalBtn">Cancel</button>
                    <button type="submit" class="btn-submit">
                        <i class="fa-solid fa-user-plus"></i> Create Account
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- EDIT USER MODAL -->
<div id="editModal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="editModalTitle" aria-describedby="editModalSubtitle">
    <div class="modal-box">
        <div class="modal-header">
            <div class="modal-header-left">
                <div class="modal-icon"><i class="fa-solid fa-user-pen"></i></div>
                <div>
                    <h3 id="editModalTitle">Edit User</h3>
                    <p id="editModalSubtitle">
                        <?php if ($editUser): ?>
                            Modifying account #<?= h($editUser['id']) ?> — <?= h($editUser['first_name'] . ' ' . $editUser['last_name']) ?>
                        <?php else: ?>
                            Update account details and credentials.
                        <?php endif; ?>
                    </p>
                </div>
            </div>
            <button class="modal-close" id="closeEditModalBtn" type="button" aria-label="Close modal">
                <i class="fa fa-xmark"></i>
            </button>
        </div>

        <div class="modal-body">
            <?php if (!empty($editErrors)): ?>
                <div class="error-box" role="alert">
                    <?php foreach ($editErrors as $err): ?>
                        <div><i class="fa-solid fa-circle-exclamation"></i> <?= h($err) ?></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($editSuccess): ?>
                <div class="success-box" role="status">
                    <div><strong><i class="fa-solid fa-circle-check"></i> Changes saved successfully!</strong></div>
                    <div class="success-detail">The user record has been updated.</div>
                </div>
            <?php endif; ?>

            <?php
            $ev = function($postKey, $userKey) use ($editUser) {
                return h($_POST[$postKey] ?? $editUser[$userKey] ?? '');
            };
            ?>

            <?php if ($editIsInbound): ?>
                <div class="um-note"><i class="fa-solid fa-plane-arrival" aria-hidden="true"></i>
                    <span>This is an <strong>inbound participant's</strong> portal account. You can change the name, email, status, contact number or set a new password here.
                    Their institution, program and stay are managed on the <a href="dashboard.php?page=inbound_students">Inbound Participants</a> page.</span>
                </div>
            <?php endif; ?>
            <form method="POST" id="editUserForm" data-inbound="<?= $editIsInbound ? '1' : '0' ?>">
                <input type="hidden" name="user_edit" value="1">
                <input type="hidden" name="edit_id"   value="<?= h($editId ?? '') ?>">
                <input type="hidden" name="csrf"       value="<?= h($csrf) ?>">

                <div class="form-section-title">Personal Details</div>
                <div class="form-grid">
                    <div class="form-group col-5">
                        <label>First Name <span class="required">*</span></label>
                        <input type="text" name="edit_first_name" required value="<?= $ev('edit_first_name', 'first_name') ?>">
                    </div>
                    <div class="form-group col-2">
                        <label>M.I.</label>
                        <input type="text" name="edit_middle_name" maxlength="5" placeholder="-" value="<?= $ev('edit_middle_name', 'middle_name') ?>">
                    </div>
                    <div class="form-group col-5">
                        <label>Last Name <span class="required">*</span></label>
                        <input type="text" name="edit_last_name" required value="<?= $ev('edit_last_name', 'last_name') ?>">
                    </div>
                    <div class="form-group col-4">
                        <label>Extension</label>
                        <select name="edit_extension_name">
                            <?php
                            $extensions  = ['', 'Jr.', 'Sr.', 'I', 'II', 'III', 'IV'];
                            $selectedExt = $_POST['edit_extension_name'] ?? ($editUser['extension_name'] ?? '');
                            foreach ($extensions as $ext):
                            ?>
                                <option value="<?= h($ext) ?>" <?= $selectedExt === $ext ? 'selected' : '' ?>>
                                    <?= $ext === '' ? 'None' : h($ext) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group col-4">
                        <label>System Role <span class="required">*</span></label>
                        <select name="edit_role" required>
                            <?php
                            $roles = [
                                'super admin' => 'Super Admin',
                                'admin' => 'Admin',
                                'applicant' => 'Applicant',
                                'campus coordinator' => 'Campus Coordinator',
                                'ovplia staff' => 'OVPLIA Staff',
                                'approving official' => 'Approving Official',
                                'bor secretary' => 'BOR Secretary',
                            ];
                            if (!$isSuperAdmin) unset($roles['super admin'], $roles['campus coordinator']);
                            if ($isCampusCoordinator || $editIsInbound) $roles = ['applicant' => $editIsInbound ? 'Applicant (Inbound participant)' : 'Applicant'];
                            $selectedRole = strtolower(str_replace('_', ' ', (string)($_POST['edit_role'] ?? ($editUser['user_role'] ?? ''))));
                            foreach ($roles as $val => $label):
                            ?>
                                <option value="<?= h($val) ?>" <?= $selectedRole === $val ? 'selected' : '' ?>>
                                    <?= h($label) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group col-4">
                        <label>Account Status <span class="required">*</span></label>
                        <select name="edit_status" required>
                            <?php
                            $statuses       = ['active' => 'Active', 'inactive' => 'Inactive'];
                            $selectedStatus = strtolower($_POST['edit_status'] ?? ($editUser['status'] ?? 'active'));
                            foreach ($statuses as $val => $label):
                            ?>
                                <option value="<?= h($val) ?>" <?= $selectedStatus === $val ? 'selected' : '' ?>>
                                    <?= h($label) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="form-grid">
                    <div class="form-group col-4" id="editCampusField">
                        <label>Campus</label>
                        <select name="edit_campus_id" id="editCampusSelect" <?= $isCampusCoordinator ? 'disabled' : '' ?>>
                            <option value="">Select Campus</option>
                            <?php
                            $selectedEditCampus = (int)($_POST['edit_campus_id'] ?? ($editUser['campus_id'] ?? 0));
                            foreach ($campuses as $campus):
                            ?>
                                <option value="<?= (int)$campus['id'] ?>" <?= $selectedEditCampus === (int)$campus['id'] ? 'selected' : '' ?>><?= h($campus['campus_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($isCampusCoordinator): ?><input type="hidden" name="edit_campus_id" value="<?= $currentCampusId ?>"><?php endif; ?>
                    </div>
                    <div class="form-group col-4" id="editAccountTypeField">
                        <label>Applicant Type</label>
                        <select name="edit_account_type" id="editAccountTypeSelect">
                            <option value="">Not an applicant</option>
                            <?php foreach (['student' => 'Student', 'faculty' => 'Faculty', 'non-teaching' => 'Non-teaching'] as $value => $label): ?>
                                <option value="<?= h($value) ?>" <?= strtolower((string)($editUser['account_type'] ?? '')) === $value ? 'selected' : '' ?>><?= h($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group col-4" id="editProgramField">
                        <label>Degree Program</label>
                        <select name="edit_program" id="editProgramSelect">
                            <option value="">Select Degree Program</option>
                            <?php foreach ($degreePrograms as $degree): ?>
                                <option value="<?= h($degree['program_name']) ?>" data-campus="<?= (int)$degree['campus_id'] ?>" <?= ($editUser['program'] ?? '') === $degree['program_name'] ? 'selected' : '' ?>><?= h($degree['program_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php
                    $editType = strtolower((string)($editUser['account_type'] ?? ''));
                    $editIdValue = $_POST['edit_id_number'] ?? ($editType === 'student' ? ($editUser['student_id_number'] ?? '') : ($editUser['employee_id_number'] ?? ''));
                    ?>
                    <div class="form-group col-4" id="editIdNumberField">
                        <label for="editIdNumberInput"><span id="editIdNumberLabel"><?= $editType === 'student' ? 'Student Number' : 'Employee Number' ?></span></label>
                        <input type="text" name="edit_id_number" id="editIdNumberInput" maxlength="30" autocomplete="off" value="<?= h($editIdValue) ?>" placeholder="Leave blank to keep">
                    </div>
                </div>

                <div class="form-section-title">Contact &amp; Credentials</div>
                <div class="form-grid">
                    <div class="form-group col-6">
                        <label>Email Address <span class="required">*</span></label>
                        <input type="email" name="edit_email" required value="<?= $ev('edit_email', 'email') ?>">
                    </div>
                    <div class="form-group col-6">
                        <label for="editContact">Contact Number</label>
                        <div class="contact-input">
                            <i class="fa-solid fa-phone" aria-hidden="true"></i>
                            <input type="tel" id="editContact" name="edit_contact" class="contact-field"
                                   inputmode="numeric" autocomplete="tel" maxlength="11" minlength="11"
                                   placeholder="09XXXXXXXXX"
                                   pattern="09[0-9]{9}"
                                   title="11-digit mobile number starting with 09, e.g. 09171234567"
                                   value="<?= $ev('edit_contact', 'contact') ?>">
                        </div>
                        <p class="form-instructions">11 digits, starting with 09. <span class="contact-count" data-for="editContact">0/11</span></p>
                    </div>
                    <div class="form-group col-12">
                        <label>New Password</label>
                        <input type="password" name="edit_password" placeholder="Leave blank to keep existing" minlength="8">
                    </div>
                    <div class="form-group col-12">
                        <p class="form-instructions">
                            Required fields are marked with <span class="required">*</span>.
                            <?php if ($editUser && !empty($editUser['created_at'])): ?>
                                &nbsp;·&nbsp;
                                <i class="fa-regular fa-clock"></i>
                                Account created: <strong><?= date('M d, Y', strtotime($editUser['created_at'])) ?></strong>
                            <?php endif; ?>
                        </p>
                    </div>
                </div>

                <div class="form-actions">
                    <button type="button" class="btn-cancel" id="cancelEditModalBtn">Cancel</button>
                    <button type="submit" class="btn-submit">
                        <i class="fa-solid fa-user-check"></i> Save Changes
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- DELETE CONFIRM MODAL -->
<div id="deleteModal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="deleteModalTitle">
    <div class="modal-box" style="max-width: 460px;">
        <div class="modal-header">
            <div class="modal-header-left">
                <div class="modal-icon" style="background: var(--color-error); box-shadow: 0 0 0 3px #fecaca;">
                    <i class="fa-solid fa-trash"></i>
                </div>
                <div>
                    <h3 id="deleteModalTitle">Delete Account</h3>
                    <p>This action cannot be undone.</p>
                </div>
            </div>
            <button class="modal-close" id="closeDeleteModalBtn" type="button" aria-label="Close">
                <i class="fa fa-xmark"></i>
            </button>
        </div>
        <div class="modal-body">
            <p style="margin: 0 0 4px; font-size: 0.9rem; color: var(--color-text-secondary);">
                Are you sure you want to delete
            </p>
            <p style="margin: 0; font-size: 1rem; font-weight: 600; color: var(--brand-900);" id="deleteTargetName"></p>
        </div>
        <div class="form-actions" style="padding: 16px 24px; margin: 0; border-top: 1px solid var(--color-border); background: var(--color-bg);">
            <button type="button" class="btn-cancel" id="cancelDeleteBtn">Cancel</button>
            <button type="button" class="btn-submit" id="confirmDeleteBtn" style="background: var(--color-error);">
                <i class="fa-solid fa-trash"></i> Delete
            </button>
        </div>
    </div>
</div>

<!-- TOAST -->
<div class="toast" id="toast" role="status" aria-live="polite">
    <i class="fa-solid fa-circle-check"></i>
    <span id="toastMessage"></span>
</div>

<script>
(function () {
    var searchInput = document.getElementById('searchInput');
    var roleFilter  = document.getElementById('roleFilter');

    var statusFilter = document.getElementById('statusFilter');
    var campusFilter = document.getElementById('campusFilter');
    var rows         = Array.prototype.slice.call(document.querySelectorAll('#tableBody tr[data-name]'));
    var noMatch      = document.getElementById('umNoMatch');
    var pageInfo     = document.getElementById('pageInfo');
    var pageButtons  = document.getElementById('pageButtons');
    var PAGE_SIZE    = <?= (int)$limit ?>;
    var currentPage  = 1;

    /* Search and filters look through every user; then 10 per page */
    function filterTable() {
        var search = (searchInput.value || '').toLowerCase().trim();
        var role   = (roleFilter.value || '').toLowerCase();
        var status = statusFilter ? statusFilter.value : '';
        var campus = campusFilter ? campusFilter.value : '';
        var matches = rows.filter(function (row) {
            var userRole = row.dataset.role || '';
            var roleOk = !role || (role === 'inbound' ? row.dataset.inbound === '1'
                                                      : (userRole === role && (role !== 'applicant' || row.dataset.inbound !== '1')));
            return (!search || (row.dataset.name || '').includes(search)) && roleOk
                && (!status || row.dataset.status === status)
                && (!campus || row.dataset.campus === campus);
        });
        var totalPages = Math.max(1, Math.ceil(matches.length / PAGE_SIZE));
        if (currentPage > totalPages) currentPage = totalPages;
        var first = (currentPage - 1) * PAGE_SIZE;
        var onPage = matches.slice(first, first + PAGE_SIZE);
        rows.forEach(function (row) { row.style.display = onPage.indexOf(row) !== -1 ? '' : 'none'; });
        if (noMatch) noMatch.style.display = rows.length && !matches.length ? '' : 'none';
        if (pageInfo) pageInfo.textContent = 'Showing ' + onPage.length + ' of ' + matches.length + ' user' + (matches.length === 1 ? '' : 's');
        if (!pageButtons) return;
        pageButtons.innerHTML = '';
        function addButton(html, page, opts) {
            var el;
            if (opts.disabled) { el = document.createElement('button'); el.disabled = true; }
            else {
                el = document.createElement('a'); el.href = '#';
                el.addEventListener('click', function (e) { e.preventDefault(); currentPage = page; filterTable(); });
            }
            el.innerHTML = html;
            if (opts.arrow) el.classList.add('page-arrow');
            if (opts.active) el.classList.add('active');
            if (opts.label) el.setAttribute('aria-label', opts.label);
            pageButtons.appendChild(el);
        }
        addButton('<i class="fa fa-angle-left"></i>', currentPage - 1, { arrow: true, label: 'Previous page', disabled: currentPage <= 1 });
        for (var i = 1; i <= totalPages; i++) addButton(String(i), i, { active: i === currentPage, label: 'Page ' + i });
        addButton('<i class="fa fa-angle-right"></i>', currentPage + 1, { arrow: true, label: 'Next page', disabled: currentPage >= totalPages });
    }
    function refilter() { currentPage = 1; filterTable(); }

    if (searchInput)  searchInput.addEventListener('input',  refilter);
    if (roleFilter)   roleFilter.addEventListener('change', refilter);
    if (statusFilter) statusFilter.addEventListener('change', refilter);
    if (campusFilter) campusFilter.addEventListener('change', refilter);
    filterTable();

    /* Quiet saved line fades away */
    var umSaved = document.getElementById('umSaved');
    if (umSaved) setTimeout(function () { umSaved.classList.add('is-gone'); setTimeout(function () { umSaved.remove(); }, 700); }, 5000);

    /* Generate a strong initial password (shown so it can be copied) */
    var genBtn = document.getElementById('genPassword');
    if (genBtn) genBtn.addEventListener('click', function () {
        var chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
        var arr = new Uint32Array(12), out = '';
        (window.crypto || window.msCrypto).getRandomValues(arr);
        for (var i = 0; i < arr.length; i++) out += chars[arr[i] % chars.length];
        var pw = document.getElementById('createPassword');
        pw.type = 'text';
        pw.value = out;
        pw.select();
    });

    /* ---------- Toast ---------- */
    var toast        = document.getElementById('toast');
    var toastMessage = document.getElementById('toastMessage');
    var toastTimer   = null;
    function showToast(message, isError) {
        toastMessage.textContent = message;
        toast.classList.toggle('toast--error',   !!isError);
        toast.classList.toggle('toast--success', !isError);
        toast.classList.add('toast--show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { toast.classList.remove('toast--show'); }, 3200);
    }

    /* ---------- Modal helpers ---------- */
    var lastFocused = null;

    function openModal(modal) {
        lastFocused = document.activeElement;
        modal.classList.add('open');
        document.body.style.overflow = 'hidden';
        var focusable = modal.querySelector('input:not([type="hidden"]), select, textarea, button');
        if (focusable) focusable.focus();
    }

    function closeModal(modal) {
        modal.classList.remove('open');
        document.body.style.overflow = '';
        if (lastFocused && typeof lastFocused.focus === 'function') lastFocused.focus();
    }

    function trapFocus(modal, event) {
        if (event.key !== 'Tab') return;
        var focusables = modal.querySelectorAll(
            'a[href], button:not([disabled]), input:not([type="hidden"]), select, textarea, [tabindex]:not([tabindex="-1"])'
        );
        if (!focusables.length) return;
        var first = focusables[0];
        var last  = focusables[focusables.length - 1];
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
        else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    }

    /* ---------- Bind modals ---------- */
    var createModal = document.getElementById('createModal');
    var editModal   = document.getElementById('editModal');
    var deleteModal = document.getElementById('deleteModal');

    function bindModal(modal, openBtnId, closeBtnId, cancelBtnId) {
        var openBtn   = openBtnId   ? document.getElementById(openBtnId)   : null;
        var closeBtn  = closeBtnId  ? document.getElementById(closeBtnId)  : null;
        var cancelBtn = cancelBtnId ? document.getElementById(cancelBtnId) : null;

        if (openBtn)   openBtn.addEventListener('click',  function () { openModal(modal); });
        if (closeBtn)  closeBtn.addEventListener('click', function () { closeModal(modal); });
        if (cancelBtn) cancelBtn.addEventListener('click',function () { closeModal(modal); });

        modal.addEventListener('click', function (e) {
            if (e.target === modal) closeModal(modal);
        });
        modal.addEventListener('keydown', function (e) { trapFocus(modal, e); });
    }

    bindModal(createModal, 'openModalBtn', 'closeCreateModalBtn', 'cancelCreateModalBtn');
    bindModal(editModal,   null,           'closeEditModalBtn',   'cancelEditModalBtn');
    bindModal(deleteModal, null,           'closeDeleteModalBtn', 'cancelDeleteBtn');

    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        [createModal, editModal, deleteModal].forEach(function (m) {
            if (m && m.classList.contains('open')) closeModal(m);
        });
    });

    /* ---------- Reopen after failed POST ---------- */
    if (<?= $reopenCreateModal ? 'true' : 'false' ?>) openModal(createModal);
    if (<?= $reopenEditModal   ? 'true' : 'false' ?>) openModal(editModal);

    /* ---------- Email preview ---------- */
    function generateEmailPreview() {
        var fEl = document.querySelector('#createUserForm [name="first_name"]');
        var lEl = document.querySelector('#createUserForm [name="last_name"]');
        var rEl = document.getElementById('roleSelect');
        var preview = document.getElementById('emailPreview');
        if (!fEl || !lEl || !rEl || !preview) return;

        var f = fEl.value.trim();
        var l = lEl.value.trim();
        var r = rEl.value;
        if (!f || !l || !r) { preview.value = ''; return; }

        var prefix = {
            'super admin': 'SA', 'admin': 'AD', 'applicant': 'AP',
            'campus coordinator': 'CC', 'ovplia staff': 'OS',
            'approving official': 'AO', 'bor secretary': 'BS'
        }[r] || 'US';
        preview.value = prefix + f[0].toLowerCase() + l.toLowerCase().replace(/[^a-z]/g, '') + '@psuxizn.com';
    }

    /* ---------- Degree filter helper ---------- */
    function filterDegrees(campusSelect, programSelect) {
        if (!campusSelect || !programSelect) return;
        var selectedValue = programSelect.value;
        var selectedHidden = false;
        Array.from(programSelect.options).forEach(function (option) {
            if (!option.value) return;
            var match = !!campusSelect.value && option.dataset.campus === campusSelect.value;
            option.hidden   = !match;
            option.disabled = !match;
            if (!match && option.value === selectedValue) selectedHidden = true;
        });
        if (selectedHidden) programSelect.value = '';
    }

    /* ---------- Create modal: program/campus visibility ---------- */
    function toggleProgram() {
        var roleEl = document.getElementById('roleSelect');
        var field  = document.getElementById('programField');
        var select = document.getElementById('programSelect');
        var campusField      = document.getElementById('campusField');
        var campusSelect     = document.getElementById('campusSelect');
        var accountTypeField = document.getElementById('accountTypeField');
        var accountTypeSelect= document.getElementById('accountTypeSelect');
        if (!roleEl || !field || !select) return;

        var applicant   = roleEl.value === 'applicant';
        var needsCampus = applicant || roleEl.value === 'campus coordinator';

        field.style.display           = applicant ? 'flex' : 'none';
        campusField.style.display     = needsCampus ? 'flex' : 'none';
        accountTypeField.style.display= applicant ? 'flex' : 'none';

        if (applicant) {
            select.setAttribute('required', 'required');
            accountTypeSelect.setAttribute('required', 'required');
        } else {
            select.removeAttribute('required');
            accountTypeSelect.removeAttribute('required');
        }

        if (needsCampus) {
            campusSelect.setAttribute('required', 'required');
        } else {
            campusSelect.removeAttribute('required');
            if (campusSelect) campusSelect.value = '';
        }

        var idField = document.getElementById('idNumberField');
        var idInput = document.getElementById('idNumberInput');
        if (idField && idInput) {
            idField.style.display = applicant ? 'flex' : 'none';
            if (applicant) idInput.setAttribute('required', 'required'); else idInput.removeAttribute('required');
        }
        updateIdLabel('accountTypeSelect', 'idNumberLabel');

        filterDegrees(campusSelect, select);
    }

    /* Student Number for students, Employee Number for faculty / non-teaching */
    function updateIdLabel(typeId, labelId) {
        var type = document.getElementById(typeId), label = document.getElementById(labelId);
        if (type && label) label.textContent = type.value === 'student' || type.value === '' ? 'Student Number' : 'Employee Number';
    }
    var accountTypeEl = document.getElementById('accountTypeSelect');
    if (accountTypeEl) accountTypeEl.addEventListener('change', function () { updateIdLabel('accountTypeSelect', 'idNumberLabel'); });
    var editTypeEl = document.getElementById('editAccountTypeSelect');
    if (editTypeEl) editTypeEl.addEventListener('change', function () { updateIdLabel('editAccountTypeSelect', 'editIdNumberLabel'); });

    /* ---------- Edit modal: applicant fields visibility ---------- */
    function toggleEditApplicantFields() {
        var role = document.querySelector('#editUserForm [name="edit_role"]');
        if (!role) return;
        var inbound     = document.getElementById('editUserForm').dataset.inbound === '1';
        var applicant   = role.value === 'applicant' && !inbound;   // inbound: no campus / program / type / ID
        var needsCampus = applicant || role.value === 'campus coordinator';

        var idField = document.getElementById('editIdNumberField');
        if (idField) idField.style.display = applicant ? 'flex' : 'none';
        document.getElementById('editProgramField').style.display     = applicant ? 'flex' : 'none';
        document.getElementById('editAccountTypeField').style.display = applicant ? 'flex' : 'none';
        document.getElementById('editCampusField').style.display      = needsCampus ? 'flex' : 'none';

        var campus  = document.getElementById('editCampusSelect');
        var program = document.getElementById('editProgramSelect');

        if (applicant) {
            document.getElementById('editAccountTypeSelect').setAttribute('required', 'required');
            program.setAttribute('required', 'required');
            campus.setAttribute('required', 'required');
        } else {
            document.getElementById('editAccountTypeSelect').removeAttribute('required');
            program.removeAttribute('required');
            campus.removeAttribute('required');
        }

        filterDegrees(campus, program);
    }

    /* ---------- Wire events ---------- */
    var createFirstName = document.querySelector('#createUserForm [name="first_name"]');
    var createLastName  = document.querySelector('#createUserForm [name="last_name"]');
    var roleSelectEl    = document.getElementById('roleSelect');

    if (createFirstName) createFirstName.addEventListener('input', generateEmailPreview);
    if (createLastName)  createLastName.addEventListener('input',  generateEmailPreview);
    if (roleSelectEl)    roleSelectEl.addEventListener('change',   function () {
        generateEmailPreview();
        toggleProgram();
    });

    var campusSelectEl = document.getElementById('campusSelect');
    if (campusSelectEl) campusSelectEl.addEventListener('change', function () {
        filterDegrees(campusSelectEl, document.getElementById('programSelect'));
    });

    var editRoleSelect = document.querySelector('#editUserForm [name="edit_role"]');
    if (editRoleSelect) editRoleSelect.addEventListener('change', toggleEditApplicantFields);

    var editCampusSelect = document.getElementById('editCampusSelect');
    if (editCampusSelect) editCampusSelect.addEventListener('change', function () {
        filterDegrees(editCampusSelect, document.getElementById('editProgramSelect'));
    });

    /* Contact number: digits only, at most 11, with a live counter.
       A pasted +63 / 63 number is turned into 09... */
    document.querySelectorAll('.contact-field').forEach(function (input) {
        var counter = document.querySelector('.contact-count[data-for="' + input.id + '"]');
        function update() {
            var digits = input.value.replace(/\D/g, '');
            if (digits.length === 12 && digits.indexOf('63') === 0) digits = '0' + digits.slice(2);
            digits = digits.slice(0, 11);
            if (digits !== input.value) input.value = digits;
            if (counter) {
                counter.textContent = digits.length + '/11';
                counter.classList.toggle('is-done', digits.length === 11);
            }
        }
        input.addEventListener('input', update);
        update();
    });

    generateEmailPreview();
    toggleProgram();
    toggleEditApplicantFields();

    /* ---------- Delete confirmation ---------- */
    var deleteTargetForm = null;
    var deleteTargetName = document.getElementById('deleteTargetName');

    document.querySelectorAll('.delete-user-form').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            deleteTargetForm = form;
            var btn = form.querySelector('button[type="submit"]');
            deleteTargetName.textContent = (btn ? (btn.dataset.name || 'this account') : 'this account')
                + (btn && btn.dataset.inbound === '1' ? ' (inbound portal account; their inbound record is kept)' : '');
            openModal(deleteModal);
        });
    });

    document.getElementById('confirmDeleteBtn').addEventListener('click', function () {
        if (deleteTargetForm) deleteTargetForm.submit();
    });
})();
</script>