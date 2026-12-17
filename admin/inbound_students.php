<?php
declare(strict_types=1);
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/role_helpers.php';
require_once __DIR__ . '/../config/inbound.php';
require_once __DIR__ . '/../config/notify.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['user_id'])) {
    header('Location: ../public/login.php');
    exit;
}
if (!canManageActivities() && !canManageSystem()) {
    http_response_code(403);
    exit('Access denied.');
}

$pdo = db();

$limit  = 6; // rows per page (paging runs in the browser)

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];
$error = (string)($_SESSION['inbound_error'] ?? '');
unset($_SESSION['inbound_error']);

function inboundEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** True when $table has $column (lets the page work on older databases). */
function inboundHasColumn(PDO $pdo, string $table, string $column): bool
{
    static $cache = [];
    $key = $table . '.' . $column;
    if (!array_key_exists($key, $cache)) {
        try {
            $cache[$key] = (bool)$pdo->query("SHOW COLUMNS FROM `$table` LIKE " . $pdo->quote($column))->fetchColumn();
        } catch (Throwable $e) {
            $cache[$key] = false;
        }
    }
    return $cache[$key];
}

/** Short, readable reason for a database error (admin-only page). */
function inboundDbReason(Throwable $e): string
{
    $msg = $e->getMessage();
    if (preg_match("/Unknown column '([^']+)'/", $msg, $m))          return 'the database is missing the column "' . $m[1] . '". Run the latest migrations in config/.';
    if (preg_match("/Table '(?:[^'.]*\\.)?([^']+)' doesn't exist/", $msg, $m)) return 'the table "' . $m[1] . '" does not exist yet. Run config/migration_inbound_portal.sql (and the inbound migration).';
    if (preg_match("/Field '([^']+)' doesn't have a default value/", $msg, $m)) return 'the field "' . $m[1] . '" must be filled but this form does not set it.';
    if (stripos($msg, 'foreign key') !== false)                       return 'other records still point to this participant (for example post-program submissions).';
    if (stripos($msg, 'Duplicate entry') !== false)                   return 'that value is already used by another record.';
    if (stripos($msg, 'Data truncated') !== false || stripos($msg, 'Incorrect') !== false) return 'one of the values does not fit its database column (' . mb_substr($msg, 0, 160) . ').';
    return mb_substr($msg, 0, 200);
}

function inboundUpload(string $field, string $kind, ?string $existing = null): ?string
{
    if (empty($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE) {
        return $existing;
    }

    $file = $_FILES[$field];
    if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > 10 * 1024 * 1024) {
        throw new RuntimeException('Each report must be no larger than 10 MB.');
    }

    if (!is_uploaded_file($file['tmp_name'])) {
        throw new RuntimeException('The uploaded report could not be verified.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $extensions = [
        'application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];
    if (!isset($extensions[$mime])) {
        throw new RuntimeException('Reports must be PDF, DOC, DOCX, JPG, or PNG files.');
    }

    $directory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'inbound';
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('Unable to prepare inbound report storage.');
    }

    $filename = $kind . '-' . bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
    if (!move_uploaded_file($file['tmp_name'], $directory . DIRECTORY_SEPARATOR . $filename)) {
        throw new RuntimeException('Unable to save the uploaded report.');
    }

    return 'uploads/inbound/' . $filename;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(419);
        $_SESSION['inbound_error'] = 'Your session expired. Refresh the page and try again.';
        header('Location: dashboard.php?page=inbound_students');
        exit;
    } else {
        $action = (string)($_POST['action'] ?? '');
        $id = (int)($_POST['id'] ?? 0);

        try {
            if ($action === 'delete' && $id > 0) {
                if (inboundPortalReady($pdo)) {
                    $subs = $pdo->prepare('SELECT COUNT(*) FROM post_program_submissions WHERE inbound_id = ?');
                    $subs->execute([$id]);
                    if ((int)$subs->fetchColumn() > 0) {
                        throw new RuntimeException('This participant already has post-program submissions, so the record cannot be removed. Review or remove the submissions on the Documents page first.');
                    }
                }
                $stmt = $pdo->prepare('DELETE FROM inbound_participants WHERE id = ?');
                $stmt->execute([$id]);
                $_SESSION['flash'] = 'Inbound participant removed.';
                header('Location: dashboard.php?page=inbound_students');
                exit;
            }

            if ($action === 'save') {
                $participant = [
                    'first_name' => trim((string)($_POST['first_name'] ?? '')),
                    'last_name' => trim((string)($_POST['last_name'] ?? '')),
                    'participant_type' => (string)($_POST['participant_type'] ?? ''),
                    'home_institution' => trim((string)($_POST['home_institution'] ?? '')),
                    'country_name' => trim((string)($_POST['country_name'] ?? '')),
                    'program_id' => (int)($_POST['program_id'] ?? 0) ?: null,
                    'arrival_date' => trim((string)($_POST['arrival_date'] ?? '')) ?: null,
                    'departure_date' => trim((string)($_POST['departure_date'] ?? '')) ?: null,
                    'notes' => trim((string)($_POST['notes'] ?? '')),
                ];

                if ($participant['first_name'] === '' || $participant['last_name'] === '' ||
                    $participant['home_institution'] === '' || $participant['country_name'] === '' ||
                    !in_array($participant['participant_type'], ['student', 'faculty', 'non-teaching'], true)) {
                    throw new RuntimeException('Name, participant type, institution, and country are required.');
                }
                if (mb_strlen($participant['first_name']) > 120 || mb_strlen($participant['last_name']) > 120 ||
                    mb_strlen($participant['home_institution']) > 255 || mb_strlen($participant['country_name']) > 120) {
                    throw new RuntimeException('A participant field exceeds its maximum length.');
                }
                if ($participant['program_id'] !== null) {
                    $programCheck = $pdo->prepare("SELECT id FROM programs WHERE id = ?"
                        . (inboundHasColumn($pdo, 'programs', 'mobility_direction') ? " AND LOWER(mobility_direction) = 'inbound'" : '')
                        . (inboundHasColumn($pdo, 'programs', 'status') ? " AND LOWER(status) = 'active'" : ''));
                    $programCheck->execute([$participant['program_id']]);
                    if (!$programCheck->fetchColumn()) {
                        throw new RuntimeException('Choose an active inbound program.');
                    }
                }
                foreach (['arrival_date' => 'arrival', 'departure_date' => 'departure'] as $dk => $dl) {
                    if ($participant[$dk] !== null) {
                        $dt = DateTime::createFromFormat('!Y-m-d', (string)$participant[$dk]);
                        if (!$dt || $dt->format('Y-m-d') !== $participant[$dk]) {
                            throw new RuntimeException('Enter a valid ' . $dl . ' date.');
                        }
                    }
                }
                if ($participant['arrival_date'] && $participant['departure_date'] &&
                    $participant['departure_date'] < $participant['arrival_date']) {
                    throw new RuntimeException('Departure date cannot be before arrival date.');
                }

                /* Optional portal account (lets the participant submit post-program reports) */
                $portalEmail = strtolower(trim((string)($_POST['email'] ?? '')));
                if ($portalEmail !== '' && (!filter_var($portalEmail, FILTER_VALIDATE_EMAIL) || mb_strlen($portalEmail) > 150)) {
                    throw new RuntimeException('Enter a valid email for the portal account, or leave it blank.');
                }
                if ($portalEmail !== '' && !inboundPortalReady($pdo)) {
                    throw new RuntimeException('Portal accounts need config/migration_inbound_portal.sql to be run first.');
                }
                $pdo->beginTransaction();

                $existing = [];
                if ($id > 0) {
                    $stmt = $pdo->prepare('SELECT narrative_report_path, evaluation_path FROM inbound_participants WHERE id = ?');
                    $stmt->execute([$id]);
                    $existing = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
                    if (!$existing) {
                        throw new RuntimeException('Inbound participant not found.');
                    }
                }
                $participant['narrative_report_path'] = inboundUpload('narrative_report', 'narrative', $existing['narrative_report_path'] ?? null);
                $participant['evaluation_path'] = inboundUpload('evaluation', 'evaluation', $existing['evaluation_path'] ?? null);
                $saveValues = [
                    $participant['first_name'],
                    $participant['last_name'],
                    $participant['participant_type'],
                    $participant['home_institution'],
                    $participant['country_name'],
                    $participant['program_id'],
                    $participant['arrival_date'],
                    $participant['departure_date'],
                    $participant['narrative_report_path'],
                    $participant['evaluation_path'],
                    $participant['notes'],
                ];

                if ($id > 0) {
                    $stmt = $pdo->prepare("
                        UPDATE inbound_participants
                        SET first_name=?, last_name=?, participant_type=?, home_institution=?, country_name=?,
                            program_id=?, arrival_date=?, departure_date=?, narrative_report_path=?, evaluation_path=?, notes=?
                        WHERE id=?
                    ");
                    $stmt->execute([...$saveValues, $id]);
                } else {
                    $stmt = $pdo->prepare("
                        INSERT INTO inbound_participants
                            (first_name, last_name, participant_type, home_institution, country_name, program_id,
                             arrival_date, departure_date, narrative_report_path, evaluation_path, notes, created_by)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    $stmt->execute([...$saveValues, (int)$_SESSION['user_id']]);
                }
                $savedId = $id > 0 ? $id : (int)$pdo->lastInsertId();

                /* Link or create the portal account */
                $accountNote = '';
                $welcomeUserId = 0;
                if (inboundPortalReady($pdo)) {
                    if ($portalEmail === '') {
                        $pdo->prepare('UPDATE inbound_participants SET email = NULL, user_id = NULL WHERE id = ?')->execute([$savedId]);
                    } else {
                        $acct = $pdo->prepare('SELECT id, account_type FROM users WHERE email = ? LIMIT 1');
                        $acct->execute([$portalEmail]);
                        $account = $acct->fetch(PDO::FETCH_ASSOC);
                        if ($account) {
                            if (!isInboundUser($account)) {
                                throw new RuntimeException('That email already belongs to a PSU applicant or staff account. Use the participant\'s own email.');
                            }
                            $other = $pdo->prepare('SELECT id FROM inbound_participants WHERE user_id = ? AND id <> ? LIMIT 1');
                            $other->execute([(int)$account['id'], $savedId]);
                            if ($other->fetchColumn()) {
                                throw new RuntimeException('That portal account is already linked to another inbound participant.');
                            }
                            $portalUserId = (int)$account['id'];
                        } else {
                            /* New account: temporary password shown once to the admin */
                            $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
                            $tempPassword = '';
                            for ($i = 0; $i < 12; $i++) $tempPassword .= $alphabet[random_int(0, strlen($alphabet) - 1)];
                            $userCols = [
                                'first_name'    => mb_substr($participant['first_name'], 0, 100),
                                'last_name'     => mb_substr($participant['last_name'], 0, 100),
                                'email'         => $portalEmail,
                                'user_role'     => 'applicant',
                                'account_type'  => INBOUND_ACCOUNT_TYPE,
                                'status'        => 'active',
                                'password_hash' => password_hash($tempPassword, PASSWORD_DEFAULT),
                            ];
                            if (inboundHasColumn($pdo, 'users', 'institution')) {
                                $userCols['institution'] = mb_substr($participant['home_institution'], 0, 150);
                            }
                            $pdo->prepare('INSERT INTO users (' . implode(', ', array_keys($userCols)) . ') VALUES ('
                                . implode(', ', array_fill(0, count($userCols), '?')) . ')')
                                ->execute(array_values($userCols));
                            $portalUserId = (int)$pdo->lastInsertId();
                            $accountNote = ' Portal account created for ' . $portalEmail . '. Temporary password: ' . $tempPassword
                                         . ' (shown only once). Share it securely; the participant can change it under My profile > Security.';
                        }
                        $wasLinked = $pdo->prepare('SELECT user_id FROM inbound_participants WHERE id = ?');
                        $wasLinked->execute([$savedId]);
                        if ((int)$wasLinked->fetchColumn() !== $portalUserId) {
                            $welcomeUserId = $portalUserId;
                            if ($accountNote === '') $accountNote = ' Linked to the portal account ' . $portalEmail . '.';
                        }
                        $pdo->prepare('UPDATE inbound_participants SET email = ?, user_id = ? WHERE id = ?')
                            ->execute([$portalEmail, $portalUserId, $savedId]);
                    }
                }
                $pdo->commit();

                if ($welcomeUserId > 0) {
                    $progName = null;
                    if ($participant['program_id']) {
                        $pn = $pdo->prepare('SELECT program_name FROM programs WHERE id = ?');
                        $pn->execute([$participant['program_id']]);
                        $progName = $pn->fetchColumn() ?: null;
                    }
                    notifyUser($pdo, $welcomeUserId, 'mobility', 'Welcome to Pangasinan State University',
                        'You are registered as an inbound participant' . ($progName ? ' in ' . $progName : '')
                        . ($participant['arrival_date'] ? ', arriving ' . date('M d, Y', strtotime($participant['arrival_date'])) : '')
                        . '. You do not need to apply. During and after your stay, submit your narrative report, evaluation and requested documentation on the Post-program page.',
                        '?page=post_program', 'inbound_welcome:' . $savedId);
                }

                $_SESSION['flash'] = ($id > 0 ? 'Inbound participant updated.' : 'Inbound participant recorded.') . $accountNote;
                header('Location: dashboard.php?page=inbound_students');
                exit;
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('inbound participant save failed: ' . $exception->getMessage());
            $_SESSION['inbound_error'] = $exception instanceof RuntimeException
                ? $exception->getMessage()
                : 'Unable to ' . ($action === 'delete' ? 'remove' : 'save') . ' the inbound participant: ' . inboundDbReason($exception);
            header('Location: dashboard.php?page=inbound_students');
            exit;
        }
    }
}

$portalReady = inboundPortalReady($pdo);
$participants = $programs = $countries = [];
try {
$participants = $pdo->query("
    SELECT i.*, p.program_name" . ($portalReady ? ",
           (SELECT COUNT(*) FROM post_program_submissions pp WHERE pp.inbound_id = i.id) AS pp_total,
           (SELECT COUNT(*) FROM post_program_submissions pp WHERE pp.inbound_id = i.id AND pp.status = 'pending') AS pp_pending" : ",
           0 AS pp_total, 0 AS pp_pending") . "
    FROM inbound_participants i
    LEFT JOIN programs p ON p.id = i.program_id
    ORDER BY i.created_at DESC, i.id DESC
")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('inbound list: ' . $e->getMessage());
    $error = trim($error . ' Could not load inbound participants: ' . inboundDbReason($e));
}
try {
    $programs = $pdo->query("
        SELECT id, program_name
        FROM programs
        WHERE 1 = 1"
        . (inboundHasColumn($pdo, 'programs', 'mobility_direction') ? " AND LOWER(mobility_direction) = 'inbound'" : '')
        . (inboundHasColumn($pdo, 'programs', 'status') ? " AND LOWER(status) = 'active'" : '') . "
        ORDER BY program_name
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('inbound programs: ' . $e->getMessage());
}
/* Countries: saved ones, plus every country already used by a participant */
$countrySet = [];
foreach (["SELECT country_name FROM countries", "SELECT DISTINCT country_name FROM countries_addresses",
          "SELECT DISTINCT country_name FROM inbound_participants"] as $sql) {
    try {
        foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $c) {
            $c = trim((string)$c);
            if ($c !== '') $countrySet[mb_strtolower($c)] = $c;
        }
    } catch (Throwable $e) {
        // table not there on this install
    }
}
natcasesort($countrySet);
$countries = array_values($countrySet);
?>

<link rel="stylesheet" href="../asset/css/users.css">
<link href="https://fonts.googleapis.com/css2?family=Oswald:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

<div class="content">

    <?php if ($error !== ''): ?>
        <div class="error-box" style="margin-bottom:20px;">
            <i class="fa-solid fa-circle-exclamation"></i> <?= inboundEscape($error) ?>
        </div>
    <?php endif; ?>

    <div class="page-header">
        <h2>Inbound Participants</h2>
        <p>Record visiting students, faculty, and non-teaching staff and assign their PSU program. Inbound participants do not pre-register. Add an email to give them a portal account for post-program submissions (narrative report, evaluation, documentation).</p>
    </div>

    <div class="toolbar">
        <div class="search-wrap">
            <i class="fa fa-search"></i>
            <input type="text" id="searchInput" placeholder="Search by name, institution, country or email...">
        </div>
        <select class="filter-select" id="typeFilter">
            <option value="">All Types</option>
            <option value="student">Student</option>
            <option value="faculty">Faculty</option>
            <option value="non-teaching">Non-teaching</option>
        </select>
        <select class="filter-select" id="programFilter">
            <option value="">All Programs</option>
            <?php foreach ($programs as $program): ?>
                <option value="<?= inboundEscape(strtolower($program['program_name'])) ?>"><?= inboundEscape($program['program_name']) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="create-btn" id="openModalBtn" type="button">
            <i class="fa fa-plus"></i> Add Participant
        </button>
    </div>

    <div class="table-card">
        <table>
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Type</th>
                    <th>Institution</th>
                    <th>Country</th>
                    <th>Program</th>
                    <th>Dates</th>
                    <th>Reports</th>
                    <th>Portal</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody id="tableBody">
            <?php if (!empty($participants)): ?>
                <?php foreach ($participants as $participant): ?>
                    <?php
                        $fn       = (string)($participant['first_name'] ?? '');
                        $ln       = (string)($participant['last_name'] ?? '');
                        $fullname = trim($fn . ' ' . $ln);
                        $ptype    = strtolower((string)($participant['participant_type'] ?? ''));
                        $editJson = json_encode($participant, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP
                                    | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '{}';
                        $progName = $participant['program_name'] ?? '';
                    ?>
                    <tr data-name="<?= inboundEscape(mb_strtolower($fullname . ' ' . ($participant['home_institution'] ?? '') . ' ' . ($participant['country_name'] ?? '') . ' ' . ($participant['email'] ?? ''))) ?>"
                        data-type="<?= inboundEscape($ptype) ?>"
                        data-program="<?= inboundEscape(strtolower($progName)) ?>">
                        <td>
                            <div class="user-name-cell">
                                <div class="user-avatar">
                                    <?= inboundEscape(mb_strtoupper(mb_substr($fn, 0, 1) . mb_substr($ln, 0, 1)) ?: '?') ?>
                                </div>
                                <span style="font-weight:600; color:#0f172a;"><?= inboundEscape($fullname) ?></span>
                            </div>
                        </td>
                        <td>
                            <span class="badge"><?= inboundEscape(ucwords($ptype) ?: '—') ?></span>
                        </td>
                        <td><?= inboundEscape($participant['home_institution']) ?></td>
                        <td><?= inboundEscape($participant['country_name']) ?></td>
                        <td><?= inboundEscape($progName ?: '—') ?></td>
                        <td>
                            <?= !empty($participant['arrival_date']) ? inboundEscape(date('M d, Y', strtotime((string)$participant['arrival_date']))) : '—' ?>
                            &nbsp;–&nbsp;
                            <?= !empty($participant['departure_date']) ? inboundEscape(date('M d, Y', strtotime((string)$participant['departure_date']))) : '—' ?>
                        </td>
                        <td>
                            <?php if (!empty($participant['narrative_report_path']) || !empty($participant['evaluation_path'])): ?>
                                <?php if (!empty($participant['narrative_report_path'])): ?>
                                    <a href="file.php?path=<?= inboundEscape(rawurlencode((string)$participant['narrative_report_path'])) ?>" target="_blank" rel="noopener" class="badge" style="text-decoration:none;">
                                        <i class="fa-regular fa-file-lines"></i> Narrative
                                    </a>
                                <?php endif; ?>
                                <?php if (!empty($participant['evaluation_path'])): ?>
                                    <a href="file.php?path=<?= inboundEscape(rawurlencode((string)$participant['evaluation_path'])) ?>" target="_blank" rel="noopener" class="badge" style="text-decoration:none;">
                                        <i class="fa-regular fa-clipboard"></i> Evaluation
                                    </a>
                                <?php endif; ?>
                            <?php else: ?>
                                <span style="color:#94a3b8;">None uploaded</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (!empty($participant['user_id'])): ?>
                                <div style="font-size:.8rem; color:#0f172a;"><i class="fa-regular fa-user"></i> <?= inboundEscape($participant['email'] ?? '') ?></div>
                                <?php if ((int)($participant['pp_total'] ?? 0) > 0): ?>
                                    <a href="dashboard.php?page=documents&amp;search=<?= rawurlencode($fullname) ?>" style="font-size:.75rem;">
                                        <?= (int)$participant['pp_total'] ?> submitted<?= (int)($participant['pp_pending'] ?? 0) ? ' · ' . (int)$participant['pp_pending'] . ' to review' : '' ?>
                                    </a>
                                <?php else: ?>
                                    <span style="font-size:.75rem; color:#94a3b8;">No submissions yet</span>
                                <?php endif; ?>
                            <?php else: ?>
                                <span style="color:#94a3b8;">No account</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="actions">
                                <button type="button"
                                        class="action-btn edit-btn"
                                        title="Edit participant"
                                        data-participant="<?= inboundEscape($editJson) ?>">
                                    <i class="fa fa-pen"></i>
                                </button>
                                <form method="post" action="inbound_students.php" style="display:inline;"
                                      onsubmit="return confirm('Remove this inbound participant record?')">
                                    <input type="hidden" name="csrf_token" value="<?= inboundEscape($csrf) ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= (int)$participant['id'] ?>">
                                    <button type="submit" class="action-btn delete-btn" title="Remove participant">
                                        <i class="fa fa-trash"></i>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td colspan="9">
                        <div class="empty-state">
                            <div class="empty-state-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/>
                                    <circle cx="9" cy="7" r="4"/>
                                    <path d="M23 21v-2a4 4 0 0 0-3-3.87"/>
                                    <path d="M16 3.13a4 4 0 0 1 0 7.75"/>
                                </svg>
                            </div>
                            <h3>No inbound participants yet</h3>
                            <p>Click "Add Participant" to record the first visiting participant.</p>
                        </div>
                    </td>
                </tr>
            <?php endif; ?>
                <tr id="noMatchRow" style="display:none;">
                    <td colspan="9" style="text-align:center; padding:32px; color:#64748b;">
                        No inbound participants match your search or filters.
                    </td>
                </tr>
            </tbody>
        </table>

        <!-- Same paging bar as User Management -->
        <div class="pagination">
            <span id="pageInfo">Showing <?= min((int)$limit, count($participants)) ?> of <?= count($participants) ?> participant<?= count($participants) === 1 ? '' : 's' ?></span>
            <div class="pages" id="pageButtons"></div>
        </div>
    </div>
</div>

<!-- ADD / EDIT PARTICIPANT MODAL -->
<div id="participantModal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="participantModalTitle">
    <div class="modal-box">
        <div class="modal-header">
            <div>
                <h3 id="participantModalTitle">Add Inbound Participant</h3>
                <p>Inbound participants do not pre-register: you assign their PSU program here.</p>
            </div>
            <button class="modal-close" id="closeModalBtn" type="button" aria-label="Close modal">
                <i class="fa fa-xmark"></i>
            </button>
        </div>

        <div class="modal-body">
            <form method="post" action="inbound_students.php" enctype="multipart/form-data" id="inboundParticipantForm">
                <input type="hidden" name="csrf_token" value="<?= inboundEscape($csrf) ?>">
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="id" value="">

                <div class="form-section-title">Participant Details</div>
                <div class="form-grid">
                    <div class="form-group col-6">
                        <label>First Name <span class="required">*</span></label>
                        <input name="first_name" required maxlength="120">
                    </div>
                    <div class="form-group col-6">
                        <label>Last Name <span class="required">*</span></label>
                        <input name="last_name" required maxlength="120">
                    </div>
                    <div class="form-group col-4">
                        <label>Participant Type <span class="required">*</span></label>
                        <select name="participant_type" required>
                            <option value="student">Student</option>
                            <option value="faculty">Faculty</option>
                            <option value="non-teaching">Non-teaching</option>
                        </select>
                    </div>
                    <div class="form-group col-4">
                        <label>Home Institution <span class="required">*</span></label>
                        <input name="home_institution" required maxlength="255">
                    </div>
                    <div class="form-group col-4">
                        <label>Country <span class="required">*</span></label>
                        <select name="country_name" required>
                            <option value="">Select country</option>
                            <?php foreach ($countries as $country): ?>
                                <option value="<?= inboundEscape($country) ?>"><?= inboundEscape($country) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <?php if ($portalReady): ?>
                    <div class="form-section-title">Portal Account (optional)</div>
                    <div class="form-grid">
                        <div class="form-group col-12">
                            <label>Participant Email</label>
                            <input type="email" name="email" maxlength="150" placeholder="e.g. participant@partner-university.edu">
                            <p class="form-instructions">
                                Creates a portal login so the participant can submit their narrative report, evaluation and
                                requested documentation. A temporary password is shown once after saving. Leave blank for a record only.
                            </p>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="form-section-title">Program &amp; Schedule</div>
                <div class="form-grid">
                    <div class="form-group col-4">
                        <label>Inbound Program</label>
                        <select name="program_id">
                            <option value="">Not assigned</option>
                            <?php foreach ($programs as $program): ?>
                                <option value="<?= (int)$program['id'] ?>"><?= inboundEscape($program['program_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="form-instructions">Only active inbound programs are listed.</p>
                    </div>
                    <div class="form-group col-4">
                        <label>Arrival Date</label>
                        <input type="date" name="arrival_date">
                    </div>
                    <div class="form-group col-4">
                        <label>Departure Date</label>
                        <input type="date" name="departure_date">
                    </div>
                </div>

                <div class="form-section-title">Reports</div>
                <div class="form-grid">
                    <div class="form-group col-6">
                        <label>Narrative Report</label>
                        <input type="file" name="narrative_report" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png">
                        <p class="form-instructions">PDF, DOC, DOCX, JPG, or PNG. Max 10 MB. Leave blank to keep existing.</p>
                    </div>
                    <div class="form-group col-6">
                        <label>Evaluation</label>
                        <input type="file" name="evaluation" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png">
                        <p class="form-instructions">PDF, DOC, DOCX, JPG, or PNG. Max 10 MB. Leave blank to keep existing.</p>
                    </div>
                </div>

                <div class="form-grid">
                    <div class="form-group col-12">
                        <label>Notes</label>
                        <textarea name="notes" rows="3" placeholder="Optional notes about this participant"></textarea>
                    </div>
                </div>

                <div class="form-actions">
                    <button type="button" class="btn-cancel" id="cancelModalBtn">Cancel</button>
                    <button type="submit" class="btn-submit" id="inboundSubmitButton">
                        <i class="fa-solid fa-user-plus"></i> Save Participant
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
(function () {
    var searchInput   = document.getElementById('searchInput');
    var typeFilter    = document.getElementById('typeFilter');
    var programFilter = document.getElementById('programFilter');

    /* ---------- Filters + paging ($limit per page, same bar as User Management) ---------- */
    var PAGE_SIZE   = <?= max(1, (int)$limit) ?>;
    var currentPage = 1;
    var rows        = Array.prototype.slice.call(document.querySelectorAll('#tableBody tr[data-name]'));
    var noMatchRow  = document.getElementById('noMatchRow');
    var pageInfo    = document.getElementById('pageInfo');
    var pageButtons = document.getElementById('pageButtons');

    /* Stay on the same page after the reload that follows a save or removal */
    try {
        var saved = parseInt(sessionStorage.getItem('inboundPage') || '1', 10);
        if (saved > 0) currentPage = saved;
    } catch (e) {}

    function render() {
        var search  = searchInput.value.toLowerCase().trim();
        var type    = typeFilter.value.toLowerCase();
        var program = programFilter.value.toLowerCase();

        var matches = rows.filter(function (row) {
            return (!search  || (row.dataset.name || '').includes(search)) &&
                   (!type    || row.dataset.type === type) &&
                   (!program || row.dataset.program === program);
        });

        var totalPages = Math.max(1, Math.ceil(matches.length / PAGE_SIZE));
        if (currentPage > totalPages) currentPage = totalPages;
        var first   = (currentPage - 1) * PAGE_SIZE;
        var visible = matches.slice(first, first + PAGE_SIZE);

        rows.forEach(function (row) { row.style.display = visible.indexOf(row) !== -1 ? '' : 'none'; });
        if (noMatchRow) noMatchRow.style.display = (rows.length > 0 && matches.length === 0) ? '' : 'none';

        pageInfo.textContent = 'Showing ' + visible.length + ' of ' + matches.length +
            ' participant' + (matches.length === 1 ? '' : 's');

        pageButtons.innerHTML = '';
        function addButton(html, page, opts) {
            var el;
            if (opts.disabled) {
                el = document.createElement('button');
                el.disabled = true;
            } else {
                el = document.createElement('a');
                el.href = '#';
                el.addEventListener('click', function (e) {
                    e.preventDefault();
                    currentPage = page;
                    try { sessionStorage.setItem('inboundPage', String(page)); } catch (err) {}
                    render();
                });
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

    function refilter() {
        currentPage = 1;
        try { sessionStorage.setItem('inboundPage', '1'); } catch (e) {}
        render();
    }

    if (searchInput)   searchInput.addEventListener('input',  refilter);
    if (typeFilter)    typeFilter.addEventListener('change',  refilter);
    if (programFilter) programFilter.addEventListener('change', refilter);
    render();

    var modal         = document.getElementById('participantModal');
    var openBtn       = document.getElementById('openModalBtn');
    var closeBtn      = document.getElementById('closeModalBtn');
    var cancelBtn     = document.getElementById('cancelModalBtn');
    var form          = document.getElementById('inboundParticipantForm');
    var submitBtn     = document.getElementById('inboundSubmitButton');
    var modalTitle    = document.getElementById('participantModalTitle');

    function openModal()  { modal.classList.add('open');    document.body.style.overflow = 'hidden'; }
    function closeModal() { modal.classList.remove('open'); document.body.style.overflow = ''; }

    function resetForm() {
        form.reset();
        form.elements.id.value = '';
        submitBtn.innerHTML = '<i class="fa-solid fa-user-plus"></i> Save Participant';
        modalTitle.textContent = 'Add Inbound Participant';
    }

    if (openBtn)   openBtn.addEventListener('click', function () { resetForm(); openModal(); });
    if (closeBtn)  closeBtn.addEventListener('click', closeModal);
    if (cancelBtn) cancelBtn.addEventListener('click', closeModal);
    modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && modal.classList.contains('open')) closeModal();
    });

    function setField(name, value) {
        var el = form.elements[name];
        if (!el || el.type === 'file') return;
        value = value == null ? '' : String(value);
        if (el.type === 'date') value = value.slice(0, 10);           // "2026-05-01 00:00:00" -> "2026-05-01"
        if (el.tagName === 'SELECT' && value !== '') {
            var match = Array.prototype.find.call(el.options, function (o) { return o.value.toLowerCase() === value.toLowerCase(); });
            if (match) value = match.value;
            else el.add(new Option(value + (name === 'program_id' ? ' (inactive program)' : ''), value)); // keep what was saved
        }
        el.value = value;
    }

    document.getElementById('tableBody').addEventListener('click', function (e) {
        var btn = e.target.closest('.edit-btn[data-participant]');
        if (!btn) return;
        var data;
        try { data = JSON.parse(btn.getAttribute('data-participant') || '{}'); }
        catch (err) { alert('This participant record could not be opened.'); return; }
        window.editInboundParticipant(data);
    });

    window.editInboundParticipant = function (participant) {
        resetForm();
        Object.keys(participant || {}).forEach(function (key) {
            if (key !== 'id') setField(key, participant[key]);
        });
        form.elements.id.value = participant.id;
        submitBtn.innerHTML = '<i class="fa-solid fa-user-check"></i> Update Participant';
        modalTitle.textContent = 'Edit Inbound Participant';
        openModal();
    };
})();
</script>