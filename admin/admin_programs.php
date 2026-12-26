<?php
require_once __DIR__ . '/admin_staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/admin_role_helpers.php';
require_once __DIR__ . '/../config/trip_ui.php';   // the blue banner

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* AUTH & ROLE */
if (!isset($_SESSION['user_id'])) {
    header('Location: ../public/admin_login.php');
    exit();
}
if (!canManagePrograms()) {
    http_response_code(403);
    exit('Access denied.');
}

/* CSRF TOKEN */
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('programJsonList')) {
    function programJsonList(?string $value): array {
        $decoded = json_decode((string)$value, true);
        return is_array($decoded) ? $decoded : [];
    }
}
if (!function_exists('programDate')) {
    function programDate(?string $value): string {
        $ts = $value ? strtotime($value) : false;
        return $ts ? date('M d, Y', $ts) : 'TBD';
    }
}
/* Nature of partnership labels: same list as the Partners page (ticked from the partner's MOA) */
const PROGRAM_PARTNERSHIP_LABELS = [
    'trainings'           => 'Trainings',
    'conferences'         => 'Conferences',
    'research'            => 'Research',
    'staff exchange'      => 'Staff exchange',
    'student exchange'    => 'Student exchange / internship',
    'academic programs'   => 'Academic programs',
    'community extension' => 'Community extension',
];
/** "Research, Staff exchange" from a partner's collaboration_areas JSON */
function partnershipFromAreas(?string $json): string {
    $areas = json_decode((string)$json, true);
    if (!is_array($areas)) return '';
    $labels = [];
    foreach ($areas as $a) {
        $a = strtolower(trim((string)$a));
        if ($a !== '') $labels[] = PROGRAM_PARTNERSHIP_LABELS[$a] ?? ucwords($a);
    }
    return implode(', ', array_unique($labels));
}

if (!function_exists('placeholders')) {
    function placeholders(array $items): string {
        return implode(',', array_fill(0, count($items), '?'));
    }
}
if (!function_exists('cleanIds')) {
    function cleanIds($input): array {
        if (!is_array($input)) return [];
        $ids = array_filter(array_map('intval', $input), static function ($v) { return $v > 0; });
        return array_values(array_unique($ids));
    }
}
if (!function_exists('cleanStrings')) {
    function cleanStrings($input): array {
        if (!is_array($input)) return [];
        $vals = array_filter(array_map('trim', array_map('strval', $input)), 'strlen');
        return array_values(array_unique($vals));
    }
}

$pdo = db();

/* ------------------------------------------------------------------
   S7: one-time seed for OUS and SAS.
------------------------------------------------------------------ */
try {
    $ousCampus = $pdo->prepare("SELECT id FROM campuses WHERE LOWER(campus_name) IN ('ous','open university system') LIMIT 1");
    $ousCampus->execute();
    if ($ousId = (int)$ousCampus->fetchColumn()) {
        $chk = $pdo->prepare("SELECT COUNT(*) FROM degree_programs WHERE campus_id = ? AND LOWER(program_name) LIKE '%open university%'");
        $chk->execute([$ousId]);
        if ((int)$chk->fetchColumn() === 0) {
            $pdo->prepare("INSERT INTO degree_programs (program_name, campus_id, status) VALUES ('Open University System', ?, 'Active')")->execute([$ousId]);
        }
    }

    $sasCampus = $pdo->prepare("SELECT id FROM campuses WHERE LOWER(campus_name) = 'sas' LIMIT 1");
    $sasCampus->execute();
    if ($sasId = (int)$sasCampus->fetchColumn()) {
        $chk = $pdo->prepare("SELECT COUNT(*) FROM degree_programs WHERE campus_id = ? AND LOWER(program_name) = 'sas'");
        $chk->execute([$sasId]);
        if ((int)$chk->fetchColumn() === 0) {
            $pdo->prepare("INSERT INTO degree_programs (program_name, campus_id, status) VALUES ('SAS', ?, 'Active')")->execute([$sasId]);
        }
    }
} catch (Throwable $e) {
    error_log('seed OUS/SAS: ' . $e->getMessage());
}

/* Dropdown data */
$programTypes = $pdo->query("SELECT id, category_name FROM program_category WHERE LOWER(status) = 'active' ORDER BY category_name")->fetchAll(PDO::FETCH_ASSOC);
$campusOptions = $pdo->query("SELECT id, campus_name FROM campuses WHERE LOWER(status) = 'active'" . (adminCampusId() > 0 ? ' AND id = ' . adminCampusId() : '') . " ORDER BY campus_name")->fetchAll(PDO::FETCH_ASSOC);
$degreeProgramOptions = $pdo->query("
    SELECT dp.id, dp.program_name, dp.campus_id, c.campus_name
    FROM degree_programs dp
    INNER JOIN campuses c ON c.id = dp.campus_id
    WHERE LOWER(dp.status) = 'active' AND LOWER(c.status) = 'active'
    ORDER BY c.campus_name, dp.program_name
")->fetchAll(PDO::FETCH_ASSOC);

$campusNamesById = [];
foreach ($campusOptions as $campusOption) {
    $campusNamesById[(int)$campusOption['id']] = $campusOption['campus_name'];
}
$degreeNamesById = [];
foreach ($degreeProgramOptions as $degreeOption) {
    $degreeNamesById[(int)$degreeOption['id']] = $degreeOption['program_name'];
}

$limit  = 6;
$page   = isset($_GET['p']) ? max(1, (int)$_GET['p']) : 1;
$offset = ($page - 1) * $limit;
$search = trim((string)($_GET['q'] ?? ''));

/* =========================================================
   AJAX HANDLERS (SAVE / DELETE / DUPLICATE)
========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/json');

    $fail = static function (string $message) {
        echo json_encode(['success' => false, 'message' => $message]);
        exit;
    };

    if (!hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {
        $fail('Invalid CSRF token. Please refresh the page and try again.');
    }

    $action = $_POST['action'];
    /* A Campus Coordinator changes only the programs of their own campus */
    if ((int)($_POST['id'] ?? 0) > 0) adminCampusStop($pdo, 'program', (int)$_POST['id']);
    if (adminCampusId() > 0 && $action === 'save') $_POST['eligible_campuses'] = [adminCampusId()];

    /* ---------- DELETE ---------- */
    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            $pdo->prepare("DELETE FROM programs WHERE id = ?")->execute([$id]);
            echo json_encode(['success' => true, 'message' => 'Program deleted.']);
        } catch (PDOException $e) {
            error_log('program delete: ' . $e->getMessage());
            echo json_encode(['success' => false, 'message' => 'Cannot delete program. It may be linked to applications.']);
        }
        exit;
    }

    /* ---------- S10: DUPLICATE AS NEW BATCH ---------- */
    if ($action === 'duplicate') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) {
            $fail('Invalid program.');
        }

        $src = $pdo->prepare("SELECT * FROM programs WHERE id = ?");
        $src->execute([$id]);
        $row = $src->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $fail('Program not found.');
        }

        /* 1. Verify the parent records still exist */
        $chkPartner = $pdo->prepare("SELECT COUNT(*) FROM partners WHERE id = ?");
        $chkPartner->execute([(int)$row['partner_id']]);
        if ((int)$chkPartner->fetchColumn() === 0) {
            $fail('Cannot duplicate: the original program’s partner institution no longer exists.');
        }

        $chkCountry = $pdo->prepare("SELECT COUNT(*) FROM countries WHERE id = ?");
        $chkCountry->execute([(int)$row['country_id']]);
        if ((int)$chkCountry->fetchColumn() === 0) {
            $fail('Cannot duplicate: the original program’s country no longer exists.');
        }

        /* 2. Derive "Base Title Batch N" */
        $baseTitle = preg_replace('/\s*Batch\s+\d+\s*$/i', '', $row['program_name']);
        $batchStmt = $pdo->prepare("SELECT program_name FROM programs WHERE program_name LIKE ?");
        $batchStmt->execute([addcslashes($baseTitle, '%_\\') . ' Batch %']);
        $maxBatch = 0;
        foreach ($batchStmt->fetchAll(PDO::FETCH_COLUMN) as $existingName) {
            if (preg_match('/Batch\s+(\d+)\s*$/i', $existingName, $m)) {
                $maxBatch = max($maxBatch, (int)$m[1]);
            }
        }
        $newTitle = $baseTitle . ' Batch ' . ($maxBatch + 1);

        /* Fallback in case the title is UNIQUE and still collides */
        $check = $pdo->prepare("SELECT COUNT(*) FROM programs WHERE program_name = ?");
        $check->execute([$newTitle]);
        if ((int)$check->fetchColumn() > 0) {
            $newTitle .= ' (' . date('YmdHis') . ')';
        }

        /* 3. Reset per-batch values (Uses placeholder dates to prevent NOT NULL DB errors) */
        $row['program_name']           = $newTitle;
        $row['status']                 = 'Upcoming';
        $row['slots']                  = max(1, (int)($row['slots'] ?? 0));
        $row['start_date']             = date('Y-m-d');
        $row['end_date']               = date('Y-m-d');
        $row['application_start_date'] = date('Y-m-d');
        $row['application_end_date']   = date('Y-m-d');

        /* 4. Strip auto-managed columns */
        unset(
            $row['id'],
            $row['created_at'],
            $row['updated_at']
        );

        try {
            $cols = array_keys($row);
            $stmt = $pdo->prepare(
                'INSERT INTO programs (' . implode(', ', $cols) . ') VALUES (' . placeholders($cols) . ')'
            );
            $stmt->execute(array_values($row));

            echo json_encode([
                'success' => true,
                'message' => 'Created "' . $newTitle . '". All its dates are set to today as placeholders. Edit it to set the real program and application dates.',
                'new_id'  => (int)$pdo->lastInsertId(),
            ]);
        } catch (PDOException $e) {
            error_log('program duplicate: ' . $e->getMessage());
            echo json_encode(['success' => false, 'message' => 'Database error while duplicating. Check error logs.']);
        }
        exit;
    }

    /* ---------- SAVE (add / edit) ---------- */
    if ($action === 'save') {
        $id = (int)($_POST['id'] ?? 0);

        $programTypeNames  = cleanStrings($_POST['program_types'] ?? []);
        $participantTypes  = cleanStrings($_POST['eligible_participant_types'] ?? []);
        $eligibleCampusIds = cleanIds($_POST['eligible_campuses'] ?? []);
        $eligibleDegreeIds = cleanIds($_POST['eligible_degree_programs'] ?? []);
        $otherType         = trim((string)($_POST['other_program_type'] ?? ''));

        /* S5: "Others" replaced by the custom type typed by the admin */
        $usesOthers = in_array('Others', $programTypeNames, true);
        if ($usesOthers) {
            if ($otherType === '') {
                $fail('Enter the custom program type for Others.');
            }
            $programTypeNames = array_values(array_diff($programTypeNames, ['Others']));
            $programTypeNames[] = $otherType;
            $programTypeNames = array_values(array_unique($programTypeNames));
        }

        /* Validate program types */
        $validTypeNames = array_column($programTypes, 'category_name');
        if ($usesOthers) {
            $validTypeNames[] = $otherType;
        }
        $invalidTypes = array_diff($programTypeNames, $validTypeNames);

        /* Validate participant types (S4) */
        $validParticipantTypes = ['student', 'faculty', 'non-teaching'];
        $invalidParticipants   = array_diff($participantTypes, $validParticipantTypes);

        if (!$programTypeNames || $invalidTypes) {
            $fail('Select at least one valid program type.');
        }
        if (!$participantTypes || $invalidParticipants) {
            $fail('Select at least one eligible participant type.');
        }
        if (!$eligibleCampusIds) {
            $fail('Select at least one eligible campus.');
        }
        if (!$eligibleDegreeIds) {
            $fail('Select at least one eligible degree program.');
        }

        /* Validate campuses exist and are active */
        $st = $pdo->prepare("SELECT COUNT(*) FROM campuses WHERE LOWER(status) = 'active' AND id IN (" . placeholders($eligibleCampusIds) . ")");
        $st->execute($eligibleCampusIds);
        if ((int)$st->fetchColumn() !== count($eligibleCampusIds)) {
            $fail('One or more selected campuses are invalid.');
        }

        /* Validate degree programs (S7: per campus) */
        $st = $pdo->prepare(
            "SELECT program_name FROM degree_programs
             WHERE LOWER(status) = 'active'
               AND id IN (" . placeholders($eligibleDegreeIds) . ")
               AND campus_id IN (" . placeholders($eligibleCampusIds) . ")
             ORDER BY program_name"
        );
        $st->execute(array_merge($eligibleDegreeIds, $eligibleCampusIds));
        $degreeNames = $st->fetchAll(PDO::FETCH_COLUMN);
        if (count($degreeNames) !== count($eligibleDegreeIds)) {
            $fail('One or more degree programs do not belong to the selected campuses.');
        }

        /* Legacy columns kept for older pages */
        $legacyType         = implode(', ', $programTypeNames);
        $legacyParticipants = count($participantTypes) === 1 ? ucfirst($participantTypes[0]) : 'Both';
        $legacyDegrees      = $degreeNames ? implode(', ', $degreeNames) : 'All Departments';

        /* Dates */
        $startDate = trim((string)($_POST['start_date'] ?? ''));
        $endDate   = trim((string)($_POST['end_date'] ?? ''));
        $dateRe    = '/^\d{4}-\d{2}-\d{2}$/';
        if (!preg_match($dateRe, $startDate) || !preg_match($dateRe, $endDate)) {
            $fail('Enter a valid program start and end date.');
        }
        if ($endDate < $startDate) {
            $fail('Program end date cannot be before its start date.');
        }

        /* S9: the application window is locked once the first application is received.
           Until then it stays editable, so a duplicated batch (placeholder dates) can be fixed. */
        $applicationStart = trim((string)($_POST['application_start_date'] ?? '')) ?: null;
        $applicationEnd   = trim((string)($_POST['application_end_date'] ?? '')) ?: null;
        if ($id > 0) {
            $windowStmt = $pdo->prepare('SELECT application_start_date, application_end_date FROM programs WHERE id = ?');
            $windowStmt->execute([$id]);
            $applicationWindow = $windowStmt->fetch(PDO::FETCH_ASSOC);
            if (!$applicationWindow) {
                $fail('Program not found.');
            }
            $appCountStmt = $pdo->prepare('SELECT COUNT(*) FROM applications WHERE program_id = ?');
            $appCountStmt->execute([$id]);
            if ((int)$appCountStmt->fetchColumn() > 0 || $applicationStart === null || $applicationEnd === null) {
                $applicationStart = $applicationWindow['application_start_date'];
                $applicationEnd   = $applicationWindow['application_end_date'];
            }
        }
        if ($applicationStart === null || $applicationEnd === null ||
            !preg_match($dateRe, $applicationStart) || !preg_match($dateRe, $applicationEnd) ||
            $applicationEnd < $applicationStart) {
            $fail('Enter a valid application start and end date.');
        }

        /* Other fields */
        $programName = trim((string)($_POST['program_name'] ?? ''));
        if ($programName === '') {
            $fail('Program name is required.');
        }
        $status = trim((string)($_POST['status'] ?? 'Active'));
        if (!in_array($status, ['Active', 'Upcoming', 'Completed', 'Suspended'], true)) {
            $fail('Invalid status.');
        }
        $direction = trim((string)($_POST['mobility_direction'] ?? 'outbound'));
        if (!in_array($direction, ['inbound', 'outbound'], true)) {
            $fail('Choose whether this program is inbound or outbound.');
        }
        $countryId = (int)($_POST['country_id'] ?? 0);
        $partnerId = (int)($_POST['partner_id'] ?? 0);
        if ($countryId <= 0 || $partnerId <= 0) {
            $fail('Select a country and a partner institution.');
        }
        $pc = $pdo->prepare('SELECT country_id, institution_name, collaboration_areas FROM partners WHERE id = ?');
        $pc->execute([$partnerId]);
        $partner = $pc->fetch(PDO::FETCH_ASSOC);
        if (!$partner || (int)$partner['country_id'] !== $countryId) {
            $fail('The selected partner institution is not in the selected country.');
        }

        /* Slots are required: at least 1 (a program with 0 slots cannot take anyone) */
        $slotsRaw = trim((string)($_POST['slots'] ?? ''));
        if ($slotsRaw === '' || !ctype_digit($slotsRaw) || (int)$slotsRaw < 1) {
            $fail('Enter the number of slots. It must be at least 1.');
        }
        $slots = (int)$slotsRaw;
        if ($slots > 10000) {
            $fail('Enter a realistic number of slots (10,000 or fewer).');
        }

        $data = [
            'program_name'               => $programName,
            'program_type'               => $legacyType,
            'program_types'              => json_encode($programTypeNames, JSON_UNESCAPED_UNICODE),
            /* from the partner's MOA (Partners page); typed text is only kept when the partner has none */
            'nature_of_partnership'      => mb_substr(partnershipFromAreas($partner['collaboration_areas'] ?? null)
                                               ?: trim((string)($_POST['nature_of_partnership'] ?? '')), 0, 255),
            'eligible_department'        => $legacyDegrees,
            'eligible_degree_programs'   => json_encode($eligibleDegreeIds),
            'eligible_campuses'          => json_encode($eligibleCampusIds),
            'eligible_account_type'      => $legacyParticipants,
            'eligible_participant_types' => json_encode($participantTypes),
            'status'                     => $status,
            'mobility_direction'         => $direction,
            'country_id'                 => $countryId,
            'partner_id'                 => $partnerId,
            'partner_institution'        => $partner['institution_name'],
            'slots'                      => $slots,
            'start_date'                 => $startDate,
            'end_date'                   => $endDate,
            'application_start_date'     => $applicationStart,
            'application_end_date'       => $applicationEnd,
            'description'                => trim((string)($_POST['description'] ?? '')),
        ];

        try {
            $warning = null;

            /* S5: persist the custom type only once everything else has validated */
            if ($usesOthers && $otherType !== '') {
                $chk = $pdo->prepare("SELECT id FROM program_category WHERE LOWER(category_name) = LOWER(?) LIMIT 1");
                $chk->execute([$otherType]);
                if (!$chk->fetchColumn()) {
                    $pdo->prepare("INSERT INTO program_category (category_name, status) VALUES (?, 'Active')")
                        ->execute([$otherType]);
                }
            }

            if ($id > 0) {
                /* Don't block when the slots drop below the approved count — just warn */
                if ($slots > 0) {
                    $filledStmt = $pdo->prepare("SELECT COUNT(*) FROM applications WHERE program_id = ? AND LOWER(TRIM(status)) = 'approved'");
                    $filledStmt->execute([$id]);
                    $filled = (int)$filledStmt->fetchColumn();
                    if ($slots < $filled) {
                        $warning = "Note: $filled applicant(s) are already approved, more than the new $slots slot(s).";
                    }
                }

                $cols = array_keys($data);
                $set  = implode(', ', array_map(static function ($c) { return "$c = ?"; }, $cols));
                $stmt = $pdo->prepare("UPDATE programs SET $set WHERE id = ?");
                $stmt->execute(array_merge(array_values($data), [$id]));

                echo json_encode([
                    'success' => true,
                    'message' => 'Program updated successfully.',
                    'warning' => $warning,
                ]);
            } else {
                $cols = array_keys($data);
                $stmt = $pdo->prepare(
                    'INSERT INTO programs (' . implode(', ', $cols) . ') VALUES (' . placeholders($cols) . ')'
                );
                $stmt->execute(array_values($data));
                echo json_encode(['success' => true, 'message' => 'Program created successfully.']);
            }
        } catch (PDOException $e) {
            error_log('program save: ' . $e->getMessage());
            echo json_encode(['success' => false, 'message' => 'Database error while saving. Check the PHP error log.']);
        }
        exit;
    }

    $fail('Unknown action.');
}

/* =========================================================
   FETCH DATA
========================================================= */
$partners = $pdo->query("SELECT id, country_id, institution_name, status, collaboration_areas FROM partners ORDER BY institution_name")->fetchAll(PDO::FETCH_ASSOC);
foreach ($partners as &$pp) {
    $pp['nature'] = partnershipFromAreas($pp['collaboration_areas'] ?? null);
    unset($pp['collaboration_areas']);
}
unset($pp);

/* Countries that have at least one partner. Read-only: nothing is written on page load. */
$countries = $pdo->query("
    SELECT DISTINCT c.id, c.country_name
    FROM countries c
    INNER JOIN partners pr ON pr.country_id = c.id
    ORDER BY c.country_name
")->fetchAll(PDO::FETCH_ASSOC);

/* Names for the table come from every country so older programs never show N/A */
$countryMap = [];
foreach ($pdo->query("SELECT id, country_name FROM countries")->fetchAll(PDO::FETCH_ASSOC) as $c) {
    $countryMap[(int)$c['id']] = $c['country_name'];
}

/* "Save & Add Program" on the Partners page links here with ?partner_id= */
$prefill = null;
$prefillPartnerId = (int)($_GET['partner_id'] ?? 0);
foreach ($partners as $pp) {
    if ($prefillPartnerId > 0 && (int)$pp['id'] === $prefillPartnerId && strtolower((string)$pp['status']) === 'active') {
        $prefill = ['partner_id' => (int)$pp['id'], 'country_id' => (int)$pp['country_id']];
    }
}

/* Search: program, partner or country */
$from   = "FROM programs p LEFT JOIN partners pr ON p.partner_id = pr.id LEFT JOIN countries co ON co.id = p.country_id";
$where  = 'WHERE 1=1' . adminProgramSql('p');
$params = [];
if ($search !== '') {
    $where .= " AND (p.program_name LIKE :q1 OR pr.institution_name LIKE :q2 OR co.country_name LIKE :q3)";
    $params = array_fill_keys([':q1', ':q2', ':q3'], '%' . addcslashes($search, '%_\\') . '%');
}

/* Status cells on top of the table: how many programs in each status */
$views = [   // key => [name, icon, colour class]
    'all' => ['All', '', ''], 'active' => ['Active', 'fa-check', 's-ok'], 'upcoming' => ['Upcoming', 'fa-calendar', 's-rev'],
    'completed' => ['Completed', 'fa-graduation-cap', 's-done'], 'suspended' => ['Suspended', 'fa-pause', 's-bad'],
];
$view = isset($views[$_GET['view'] ?? '']) ? (string)$_GET['view'] : 'all';

/* Outbound or inbound (empty = outbound) */
$direction = in_array($_GET['dir'] ?? '', ['outbound', 'inbound'], true) ? $_GET['dir'] : 'all';
$dirSql    = "CASE WHEN LOWER(TRIM(p.mobility_direction)) = 'inbound' THEN 'inbound' ELSE 'outbound' END";
$statusSql = "LOWER(TRIM(COALESCE(p.status, '')))";
$tabCounts = ['all' => 0, 'outbound' => 0, 'inbound' => 0];   // in the chosen status
$viewCounts = array_fill_keys(array_keys($views), 0);          // in the chosen direction
$countStmt = $pdo->prepare("SELECT $dirSql AS dir, $statusSql AS st, COUNT(*) AS n $from $where GROUP BY dir, st");
$countStmt->execute($params);
foreach ($countStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $n = (int)$row['n'];
    if ($view === 'all' || $view === $row['st']) { $tabCounts[$row['dir']] += $n; $tabCounts['all'] += $n; }
    if ($direction === 'all' || $direction === $row['dir']) { $viewCounts['all'] += $n; if (isset($viewCounts[$row['st']])) $viewCounts[$row['st']] += $n; }
}
if ($direction !== 'all') $where .= " AND $dirSql = '$direction'";
if ($view !== 'all') $where .= " AND $statusSql = '$view'";
$totalPrograms = $viewCounts[$view];
$totalPages = max(1, (int)ceil($totalPrograms / $limit));
if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $limit;
}

/* S9: expose applications_closed so the UI can flag it */
$stmt = $pdo->prepare("
    SELECT p.*,
           pr.institution_name, " . (adminCampusId() > 0 ? '(' . adminProgramCampusText('p') . " = '," . adminCampusId() . ",')" : '1') . " AS can_change,
           (SELECT COUNT(*) FROM applications a
             WHERE a.program_id = p.id AND LOWER(TRIM(a.status)) = 'approved') AS filled_slots,
           (SELECT COUNT(*) FROM applications a2 WHERE a2.program_id = p.id) AS application_count,
           CASE
             WHEN COALESCE(p.application_end_date, p.end_date) < CURDATE() THEN 1
             ELSE 0
           END AS applications_closed
    $from
    $where
    ORDER BY p.id DESC
    LIMIT :limit OFFSET :offset
");
foreach ($params as $k => $v) {
    $stmt->bindValue($k, $v, PDO::PARAM_STR);
}
$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$programs = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>

<link rel="stylesheet" href="../asset/css/admin/admin_programs_base.css">
<?php /* the table looks the same as on Applications, so both use admin_applications.css */ ?>
<link rel="stylesheet" href="../asset/css/admin/admin_applications.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/admin_applications.css') ?>">
<link rel="stylesheet" href="../asset/css/admin/admin_programs.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/admin_programs.css') ?>">

<?php
$linkQ = $_GET;
unset($linkQ['p'], $linkQ['delete'], $linkQ['partner_id']);
$to = static fn(array $change): string => '?' . h(http_build_query(array_merge($linkQ, $change)));
?>
<div class="tp mk progs">
    <?= adminHead(['Mobility', 'programs'], 'These show on the public website and in the applicant portal.',
        '<button type="button" class="u-btn is-white" id="btnAddProgram"><i class="fa-solid fa-plus" aria-hidden="true"></i> <span>Add program</span></button>') ?>

    <div class="k-card ap-list">
        <nav class="ap-tabs" aria-label="Status">
            <?php foreach ($views as $key => [$label, $icon, $colour]): ?>
            <a class="<?= trim($colour . ($view === $key ? ' is-on' : '')) ?>"<?= $view === $key ? ' aria-current="page"' : '' ?> href="<?= $to(['view' => $key]) ?>"><b><?php if ($icon): ?><i class="fa-solid <?= $icon ?>" aria-hidden="true"></i><?php endif; ?><?= $viewCounts[$key] ?></b><span><?= $label ?></span></a>
            <?php endforeach; ?>
        </nav>
        <div class="ap-bar" aria-hidden="true"><?php foreach ($views as $key => [, , $colour]) if ($colour && $viewCounts[$key]) echo '<i class="' . $colour . '" style="flex:' . $viewCounts[$key] . '"></i>'; ?></div>

        <div class="k-tools">
            <label class="a-search"><span class="u-sr">Search</span><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                <input type="search" id="searchInput" value="<?= h($search) ?>" placeholder="Search a program, partner or country"></label>
            <nav class="a-tabs" aria-label="Direction">
                <?php foreach (['all' => 'All', 'outbound' => 'Outbound', 'inbound' => 'Inbound'] as $key => $label): ?>
                <a href="<?= $to(['dir' => $key]) ?>"<?= $direction === $key ? ' class="is-on" aria-current="page"' : '' ?>><?= $label ?> <span><?= $tabCounts[$key] ?></span></a>
                <?php endforeach; ?>
            </nav>
        </div>

        <?php if (!$programs): ?>
        <div class="u-none"><span class="u-ico" aria-hidden="true"><i class="fa-solid fa-graduation-cap"></i></span>
            <h3>No programs here</h3>
            <p class="u-s"><?= $search !== '' ? 'Try another word.' : 'Press "Add program" to make one.' ?></p></div>
        <?php else: ?>
        <table class="ap-table">
            <thead><tr><th>Program</th><th class="is-wide">Trip</th><th class="is-wide">Slots</th><th>Status</th><th class="is-wide"><span class="u-sr">Actions</span></th></tr></thead>
            <tbody id="tableBody">
            <?php foreach ($programs as $p):
                $slotsTotal  = (int)($p['slots'] ?? 0);
                $slotsFilled = (int)($p['filled_slots'] ?? 0);
                $appClosed   = (int)($p['applications_closed'] ?? 0) === 1;
                $status      = trim((string)($p['status'] ?? '')) ?: 'Not set';
                $statusClass = ['active' => 'is-ok', 'suspended' => 'is-stop', 'upcoming' => 'is-soon', 'completed' => 'is-done'][strtolower($status)] ?? 'is-off';

                $types = programJsonList($p['program_types'] ?? null) ?: array_filter([(string)($p['program_type'] ?? '')]);
                $for   = programJsonList($p['eligible_participant_types'] ?? null)
                      ?: (($p['eligible_account_type'] ?? '') === 'Both' ? ['student', 'faculty'] : [strtolower((string)($p['eligible_account_type'] ?? '') ?: 'student')]);

                /* names of the chosen campuses and degree programs, each once */
                $names    = static fn(?string $json, array $all): array => array_values(array_unique(array_intersect_key($all, array_flip(array_map('intval', programJsonList($json))))));
                $campuses = $names($p['eligible_campuses'] ?? null, $campusNamesById);
                $degrees  = $names($p['eligible_degree_programs'] ?? null, $degreeNamesById);

                $country = $countryMap[(int)$p['country_id']] ?? 'Not set';
                $partner = $p['institution_name'] ?? 'No partner';
                $range   = static fn($from, $to): string => ($from || $to) ? programDate($from) . ' to ' . programDate($to) : 'Not set'; ?>
                <tr data-id="<?= (int)$p['id'] ?>" class="<?= $views[strtolower($status)][2] ?? 's-off' ?>">
                    <td><span class="ap-who"><span class="u-ava" aria-hidden="true"><i class="fa-solid <?= strtolower((string)$p['mobility_direction']) === 'inbound' ? 'fa-plane-arrival' : 'fa-plane-departure' ?>"></i></span><span><button type="button" class="ap-name open-btn"><b><?= h($p['program_name']) ?></b></button><small><?= h(count($types) > 1 ? count($types) . ' types' : ($types ? reset($types) : 'No type')) ?></small></span></span></td>
                    <td class="is-wide"><b class="ap-trip"><?php $inbound = strtolower((string)$p['mobility_direction']) === 'inbound'; ?><?= h($inbound ? $country : 'PSU') ?> <i class="fa-solid fa-arrow-right" aria-hidden="true"></i><span class="u-sr">to</span> <?= h($inbound ? 'PSU' : $country) ?></b><small><?= h($partner) ?></small></td>
                    <td class="is-wide"><?php if ($slotsTotal > 0): ?><span class="p-slots" style="--p:<?= min(100, (int)round($slotsFilled / $slotsTotal * 100)) ?>%"><b><?= $slotsFilled ?> of <?= $slotsTotal ?></b><i aria-hidden="true"></i></span><?php else: ?><small>Not set</small><?php endif; ?></td>
                    <td><span class="u-tag <?= $statusClass ?>"><?= h($status) ?></span><?php if ($appClosed && strtolower($status) === 'active'): ?><small class="p-closed">Applications closed</small><?php endif; ?></td>
                    <td class="is-wide">
                        <span class="u-acts">
                            <button type="button" class="k-act open-btn" title="View details" aria-label="View <?= h($p['program_name']) ?>"><i class="fa-solid fa-eye" aria-hidden="true"></i></button>
                            <?php if (!empty($p['can_change'])): ?>
                            <button type="button" class="k-act edit-btn" title="Edit" aria-label="Edit <?= h($p['program_name']) ?>" data-program='<?= htmlspecialchars(json_encode($p, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '{}', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>'><i class="fa-solid fa-pen" aria-hidden="true"></i></button>
                            <button type="button" class="k-act delete-btn" title="Delete" aria-label="Delete <?= h($p['program_name']) ?>" data-id="<?= (int)$p['id'] ?>"><i class="fa-solid fa-trash" aria-hidden="true"></i></button>
                            <?php else: ?><span class="k-act is-lock" title="Office program. Only the Internationalization Office can change it." aria-label="Office program" role="img"><i class="fa-solid fa-lock" aria-hidden="true"></i></span><?php endif; ?>
                        </span>
                        <!-- What the window shows (admin_programs.js) -->
                        <template>
                            <?= tripRows([
                                'Status'            => $status . ($appClosed ? ', applications closed' : ''),
                                'Type'              => implode(', ', $types),
                                'For'               => implode(', ', array_map('ucwords', $for)),
                                'Direction'         => ucfirst((string)($p['mobility_direction'] ?: 'outbound')),
                                'Country'           => $country,
                                'Partner'           => $partner,
                                'Program dates'     => $range($p['start_date'] ?? null, $p['end_date'] ?? null),
                                'Application dates' => $range($p['application_start_date'] ?? null, $p['application_end_date'] ?? null),
                                'Slots'             => $slotsTotal > 0 ? $slotsFilled . ' of ' . $slotsTotal . ($slotsFilled >= $slotsTotal ? ' (full)' : ' taken') : 'Not set. Press the pencil to add it.',
                                'Applications'      => (string)(int)($p['application_count'] ?? 0),
                            ]) ?>
                            <?php foreach ([['Campuses', $campuses], ['Degree programs', $degrees]] as [$label, $list]): ?>
                            <h4><?= $label ?><?= $list ? ' (' . count($list) . ')' : '' ?></h4>
                            <?php if ($list): ?><ul class="p-list"><?php foreach ($list as $name): ?><li><?= h($name) ?></li><?php endforeach; ?></ul>
                            <?php else: ?><p class="u-s">Not set</p><?php endif; ?>
                            <?php endforeach; ?>
                        </template>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <div class="u-foot">
            <span><?= $offset + 1 ?> to <?= $offset + count($programs) ?> of <?= $totalPrograms ?></span>
            <?php if ($totalPages > 1): ?>
            <nav class="u-pages" aria-label="Pages">
                <?php if ($page > 1): ?><a href="<?= $to(['p' => $page - 1]) ?>" aria-label="Previous page"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i></a><?php endif; ?>
                <?php for ($i = max(1, min($page - 1, $totalPages - 2)); $i <= min($totalPages, max($page + 1, 3)); $i++): ?>
                <a href="?<?= h(http_build_query(array_merge($linkQ, ['p' => $i]))) ?>"<?= $i === $page ? ' class="is-on" aria-current="page"' : '' ?> aria-label="Page <?= $i ?>"><?= $i ?></a>
                <?php endfor; ?>
                <?php if ($page < $totalPages): ?><a href="?<?= h(http_build_query(array_merge($linkQ, ['p' => $page + 1]))) ?>" aria-label="Next page"><i class="fa-solid fa-chevron-right" aria-hidden="true"></i></a><?php endif; ?>
            </nav>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- One program: everything that is not in the table -->
    <div class="u-win" id="programWin" role="dialog" aria-modal="true" aria-labelledby="pw-name">
        <div class="u-win-box">
            <div class="u-win-top"><h3 id="pw-name"></h3><button type="button" class="u-x" data-win-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></div>
            <div class="u-win-in" id="pw-in"></div>
            <div class="u-win-end">
                <button type="button" class="k-act delete-btn" id="pw-delete" title="Delete" aria-label="Delete this program"><i class="fa-solid fa-trash" aria-hidden="true"></i></button>
                <button type="button" class="k-act duplicate-btn" id="pw-copy" title="New batch (a copy with new dates)" aria-label="New batch: a copy with new dates"><i class="fa-solid fa-copy" aria-hidden="true"></i></button>
                <button type="button" class="k-act" id="pw-edit" title="Edit" aria-label="Edit this program"><i class="fa-solid fa-pen" aria-hidden="true"></i></button>
            </div>
        </div>
    </div>
</div>

<!-- ========================= EDIT PROGRAM MODAL ========================= -->
<div id="editProgramModal" class="modal-overlay">
    <div class="modal-box">
        <div class="modal-header">
            <div class="modal-header-left">
                <div class="modal-icon"><i class="fa fa-pen-to-square"></i></div>
                <div><h3>Edit Program</h3><p class="modal-subtitle">Update program details</p></div>
            </div>
            <button type="button" class="modal-close" aria-label="Close" data-close="editProgramModal"><i class="fa fa-times"></i></button>
        </div>

        <form id="editProgramForm">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
            <input type="hidden" name="id" id="edit_id">

            <div class="modal-body">
                <div class="modal-section">
                    <p class="modal-section-title">Basic Information</p>

                    <div class="form-group">
                        <label for="edit_program_name">Program Name</label>
                        <input type="text" name="program_name" id="edit_program_name" class="form-input" required>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="edit_program_types">Program Types</label>
                            <select name="program_types[]" id="edit_program_types" class="form-input" multiple required>
                                <?php foreach ($programTypes as $type): ?>
                                    <option value="<?= h($type['category_name']) ?>"><?= h($type['category_name']) ?></option>
                                <?php endforeach; ?>
                                <option value="Others">Others</option>
                            </select>
                            <small class="form-hint">Hold Ctrl (or Cmd) to select more than one.</small>
                        </div>
                        <div class="form-group other-type-group is-hidden" id="edit_other_type_group">
                            <label for="edit_other_program_type">Custom Program Type</label>
                            <input type="text" name="other_program_type" id="edit_other_program_type" class="form-input" maxlength="100" placeholder="Enter the custom type...">
                            <small class="form-hint">Shown when "Others" is selected.</small>
                        </div>
                    </div>
                </div>

                <div class="modal-section">
                    <p class="modal-section-title">Eligibility</p>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="edit_eligible_campuses">Eligible Campuses</label>
                            <select name="eligible_campuses[]" id="edit_eligible_campuses" class="form-input" multiple required>
                                <?php foreach ($campusOptions as $campus): ?>
                                    <option value="<?= (int)$campus['id'] ?>"><?= h($campus['campus_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <small class="form-hint">Hold Ctrl (or Cmd) to select more than one.</small>
                        </div>
                        <div class="form-group">
                            <label for="edit_eligible_degree_programs">Eligible Degree Programs</label>
                            <select name="eligible_degree_programs[]" id="edit_eligible_degree_programs" class="form-input" multiple required>
                                <?php foreach ($degreeProgramOptions as $degree): ?>
                                    <option value="<?= (int)$degree['id'] ?>" data-campus="<?= (int)$degree['campus_id'] ?>"><?= h($degree['program_name'] . ' — ' . $degree['campus_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <small class="form-hint">Shows degree programs of the selected campuses. <a href="admin_degree_programs.php">Manage degree programs</a></small>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>Eligible Participants</label>
                            <fieldset id="edit_participant_types">
                                <label><input type="checkbox" name="eligible_participant_types[]" value="student"> Student</label>
                                <label><input type="checkbox" name="eligible_participant_types[]" value="faculty"> Faculty</label>
                                <label><input type="checkbox" name="eligible_participant_types[]" value="non-teaching"> Non-teaching</label>
                            </fieldset>
                        </div>
                        <div class="form-group">
                            <label for="edit_status">Status</label>
                            <select name="status" id="edit_status" class="form-input" required>
                                <option value="Active">Active</option>
                                <option value="Upcoming">Upcoming</option>
                                <option value="Completed">Completed</option>
                                <option value="Suspended">Suspended</option>
                            </select>

                            <label for="edit_mobility_direction" style="margin-top:14px;">Mobility Direction</label>
                            <select name="mobility_direction" id="edit_mobility_direction" class="form-input" required>
                                <option value="outbound">Outbound</option>
                                <option value="inbound">Inbound</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="modal-section">
                    <p class="modal-section-title">Partner &amp; Location</p>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="edit_program_country">Country</label>
                            <select name="country_id" id="edit_program_country" class="form-input" required>
                                <option value="">Select Country</option>
                                <?php foreach ($countries as $country): ?>
                                    <option value="<?= (int)$country['id'] ?>"><?= h($country['country_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="edit_program_partner">Partner Institution</label>
                            <select name="partner_id" id="edit_program_partner" class="form-input" required>
                                <option value="">Select Country First</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="edit_slots">Number of Slots *</label>
                        <input type="number" name="slots" id="edit_slots" class="form-input" min="1" max="10000" step="1" required
                               inputmode="numeric" placeholder="At least 1">
                        <small class="form-hint">At least 1. Lowering it below the number of approved applicants only shows a warning.</small>
                    </div>
                </div>

                <div class="modal-section">
                    <p class="modal-section-title">Schedule</p>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="edit_start">Program Start Date</label>
                            <input type="date" name="start_date" id="edit_start" class="form-input" required>
                        </div>
                        <div class="form-group">
                            <label for="edit_end">Program End Date</label>
                            <input type="date" name="end_date" id="edit_end" class="form-input" required>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="edit_application_start_date">Application opens</label>
                            <input type="date" name="application_start_date" id="edit_application_start_date" class="form-input">
                        </div>
                        <div class="form-group">
                            <label for="edit_application_end_date">Application closes</label>
                            <input type="date" name="application_end_date" id="edit_application_end_date" class="form-input">
                        </div>
                    </div>
                    <small class="form-hint" id="edit_app_hint"></small>
                </div>

                <div class="modal-section">
                    <p class="modal-section-title">Additional Details</p>

                    <div class="form-group">
                        <label for="edit_nature_of_partnership">Nature of Partnership <small style="font-weight:400;color:#64748b;">(from the partner's MOA)</small></label>
                        <input type="text" name="nature_of_partnership" id="edit_nature_of_partnership" class="form-input nature-auto" maxlength="255"
                               readonly placeholder="Select a partner institution first" style="background:#f8fafc;">
                        <small class="form-hint" id="edit_nature_hint">Filled in automatically from the partner institution's MOA / MOU. To change it, edit the partner on the Partners page.</small>
                    </div>

                    <div class="form-group">
                        <label for="edit_description">Description</label>
                        <textarea name="description" id="edit_description" class="form-input" required></textarea>
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn-secondary" data-close="editProgramModal">Cancel</button>
                <button type="submit" class="btn-confirm"><i class="fa fa-floppy-disk"></i> Update Program</button>
            </div>
        </form>
    </div>
</div>

<!-- ========================= ADD PROGRAM MODAL ========================= -->
<div id="addProgramModal" class="modal-overlay">
    <div class="modal-box">
        <div class="modal-header">
            <div class="modal-header-left">
                <div class="modal-icon"><i class="fa fa-graduation-cap"></i></div>
                <div><h3>Add Program</h3><p class="modal-subtitle">Create a new program.</p></div>
            </div>
            <button type="button" class="modal-close" aria-label="Close" data-close="addProgramModal"><i class="fa fa-times"></i></button>
        </div>

        <form id="addProgramForm">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">

            <div class="modal-body">
                <div class="modal-section">
                    <p class="modal-section-title">Basic Information</p>

                    <div class="form-group">
                        <label class="form-label" for="add_program_name"><i class="fa fa-book"></i> Program Name</label>
                        <input type="text" name="program_name" id="add_program_name" class="form-input" required>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label" for="add_program_types"><i class="fa fa-tag"></i> Program Types</label>
                            <select name="program_types[]" id="add_program_types" class="form-input" multiple required>
                                <?php foreach ($programTypes as $type): ?>
                                    <option value="<?= h($type['category_name']) ?>"><?= h($type['category_name']) ?></option>
                                <?php endforeach; ?>
                                <option value="Others">Others</option>
                            </select>
                            <small class="form-hint">Hold Ctrl (or Cmd) to select more than one.</small>
                        </div>
                        <div class="form-group other-type-group is-hidden" id="add_other_type_group">
                            <label class="form-label" for="add_other_program_type">Custom Program Type</label>
                            <input type="text" name="other_program_type" id="add_other_program_type" class="form-input" maxlength="100" placeholder="Enter the custom type...">
                            <small class="form-hint">Shown when "Others" is selected.</small>
                        </div>
                    </div>
                </div>

                <div class="modal-section">
                    <p class="modal-section-title">Eligibility</p>

                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label" for="add_eligible_campuses">Eligible Campuses</label>
                            <select name="eligible_campuses[]" id="add_eligible_campuses" class="form-input" multiple required>
                                <?php foreach ($campusOptions as $campus): ?>
                                    <option value="<?= (int)$campus['id'] ?>"><?= h($campus['campus_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="add_eligible_degree_programs">Eligible Degree Programs</label>
                            <select name="eligible_degree_programs[]" id="add_eligible_degree_programs" class="form-input" multiple required>
                                <?php foreach ($degreeProgramOptions as $degree): ?>
                                    <option value="<?= (int)$degree['id'] ?>" data-campus="<?= (int)$degree['campus_id'] ?>"><?= h($degree['program_name'] . ' — ' . $degree['campus_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <small class="form-hint">Shows degree programs of the selected campuses.</small>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Eligible Participants</label>
                            <fieldset id="add_participant_types">
                                <label><input type="checkbox" name="eligible_participant_types[]" value="student"> Student</label>
                                <label><input type="checkbox" name="eligible_participant_types[]" value="faculty"> Faculty</label>
                                <label><input type="checkbox" name="eligible_participant_types[]" value="non-teaching"> Non-teaching</label>
                            </fieldset>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="add_status"><i class="fa fa-circle-dot"></i> Status</label>
                            <select name="status" id="add_status" class="form-input" required>
                                <option value="Active">Active</option>
                                <option value="Upcoming">Upcoming</option>
                                <option value="Completed">Completed</option>
                                <option value="Suspended">Suspended</option>
                            </select>

                            <label class="form-label" for="add_mobility_direction" style="margin-top:14px;">Mobility Direction</label>
                            <select name="mobility_direction" id="add_mobility_direction" class="form-input" required>
                                <option value="outbound">Outbound</option>
                                <option value="inbound">Inbound</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="modal-section">
                    <p class="modal-section-title">Partner &amp; Location</p>

                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label" for="add_program_country"><i class="fa fa-globe"></i> Country</label>
                            <select name="country_id" id="add_program_country" class="form-input" required>
                                <option value="">Select Country</option>
                                <?php foreach ($countries as $country): ?>
                                    <option value="<?= (int)$country['id'] ?>"><?= h($country['country_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="add_program_partner"><i class="fa fa-building"></i> Partner Institution</label>
                            <select name="partner_id" id="add_program_partner" class="form-input" required>
                                <option value="">Select Country First</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="add_slots"><i class="fa fa-chair"></i> Number of Slots *</label>
                        <input type="number" name="slots" id="add_slots" class="form-input" min="1" max="10000" step="1" value="1" required
                               inputmode="numeric" placeholder="At least 1">
                        <small class="form-hint">How many participants the program can take. At least 1.</small>
                    </div>
                </div>

                <div class="modal-section">
                    <p class="modal-section-title">Schedule</p>

                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label" for="add_start"><i class="fa fa-calendar"></i> Program Start Date</label>
                            <input type="date" name="start_date" id="add_start" class="form-input" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="add_end"><i class="fa fa-calendar-check"></i> Program End Date</label>
                            <input type="date" name="end_date" id="add_end" class="form-input" required>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label" for="add_application_start_date">Application opens</label>
                            <input type="date" name="application_start_date" id="add_application_start_date" class="form-input" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="add_application_end_date">Application closes</label>
                            <input type="date" name="application_end_date" id="add_application_end_date" class="form-input" required>
                        </div>
                    </div>
                    <small class="form-hint">The application closes automatically on its end date. The window locks once the first application is received.</small>
                </div>

                <div class="modal-section">
                    <p class="modal-section-title">Additional Details</p>

                    <div class="form-group">
                        <label class="form-label" for="add_nature_of_partnership">Nature of Partnership <small style="font-weight:400;color:#64748b;">(from the partner's MOA)</small></label>
                        <input type="text" name="nature_of_partnership" id="add_nature_of_partnership" class="form-input nature-auto" maxlength="255"
                               readonly placeholder="Select a partner institution first" style="background:#f8fafc;">
                        <small class="form-hint" id="add_nature_hint">Filled in automatically from the partner institution's MOA / MOU. To change it, edit the partner on the Partners page.</small>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="add_description"><i class="fa fa-align-left"></i> Description</label>
                        <textarea name="description" id="add_description" class="form-input" required></textarea>
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn-secondary" data-close="addProgramModal">Cancel</button>
                <button type="submit" class="btn-confirm"><i class="fa fa-floppy-disk"></i> Save Program</button>
            </div>
        </form>
    </div>
</div>

<script>
window.PROGRAMS_DATA = {
    allPartners: <?= json_encode($partners, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    csrfToken: <?= json_encode($csrfToken) ?>,
    prefill: <?= json_encode($prefill) ?>,
};
</script>
<script src="../asset/js/admin/admin_programs.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/admin_programs.js') ?>"></script>
