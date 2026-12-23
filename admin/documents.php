<?php
declare(strict_types=1);
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/role_helpers.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id'])) {
    header('Location: ../public/login.php');
    exit();
}

/* CSRF TOKEN */
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$pdo = db();

/* =========================
   USER CONTEXT
========================= */
$user_id = (int)$_SESSION['user_id'];
$role    = strtolower(trim((string)($_SESSION['user_role'] ?? '')));
$role    = str_replace('_', ' ', $role);

/* =========================
   HELPERS
========================= */
if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

/* =========================
   FILTERS
========================= */
$search = trim((string)($_GET['search'] ?? ''));
$type   = trim((string)($_GET['type'] ?? ''));
$view   = (string)($_GET['view'] ?? 'all');
$applicationId = max(0, (int)($_GET['application_id'] ?? 0));

/* =========================
   PAGINATION
========================= */
$limit  = 6;
$page   = isset($_GET['p']) ? max(1, (int)$_GET['p']) : 1;
$offset = ($page - 1) * $limit;

/* ROLE ACCESS: reviewers (approvers, admins, super admins) see everyone's
   uploads; everyone else only sees their own. Uses the same helpers as the
   Approve / Mark incomplete buttons, so anyone who can review can see what
   they review. */
$isAdminRole = in_array($role, ['admin', 'super admin', 'ad', 'sa'], true)
    || isApprover() || isAdmin() || isSuperAdmin();
$like = '%' . addcslashes($search, '%_\\') . '%';

/* S1: a campus coordinator only sees uploads from their own campus.
   ASSUMES $_SESSION['campus_id'] (same key as applications.php). */
$scopedCampusId = ($isAdminRole && !isSuperAdmin() && !empty($_SESSION['campus_id'])) ? (int)$_SESSION['campus_id'] : 0;

/* =========================================================
   SCHEMA CHECKS
   - travel_requirements: travel requirements live in their own table
     (database/migrations/migration_create_travel_requirements.sql)
   - user_documents.requirement_source: says whether requirement_id points
     at program_requirements or travel_requirements
     (database/migrations/migration_add_user_documents_source.sql)
   - program_requirements.requirement_category: older installs kept travel
     rows here; those are left out of program counts
   - applications/users.applicant_type: used to count only the requirements
     for the applicant's own type
========================================================= */
$hasColumn = static function (PDO $pdo, string $table, string $column): bool {
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `$table` LIKE " . $pdo->quote($column));
        return (bool)($stmt ? $stmt->fetchColumn() : false);
    } catch (Throwable $e) {
        return false;
    }
};
$travelTableReady = false;
try {
    $travelTableReady = (bool)$pdo->query("SHOW TABLES LIKE 'travel_requirements'")->fetchColumn();
} catch (Throwable $e) {
    $travelTableReady = false;
}
$udSourceReady  = $hasColumn($pdo, 'user_documents', 'requirement_source');
$prCategoryCol  = $hasColumn($pdo, 'program_requirements', 'requirement_category');
$travelReady    = $travelTableReady && $udSourceReady;

/* An upload counts as done unless it was sent back */
$udNotReturned = "LOWER(COALESCE(ud.status, 'pending')) NOT IN ('rejected', 'incomplete')";
/* Which table an upload's requirement_id points at */
$udIsProgram = $udSourceReady ? "COALESCE(ud.requirement_source, 'program') = 'program'" : '1=1';
$udIsTravel  = "ud.requirement_source = 'travel'";
$prIsProgram = $prCategoryCol ? "COALESCE(pr.requirement_category, 'program') = 'program'" : '1=1';

/* =========================================================
   SOURCE A: documents table (general uploaded documents)
========================================================= */
$whereA  = "WHERE 1=1";
$paramsA = [];

if (!$isAdminRole) {
    $whereA .= " AND d.user_id = :user_id";
    $paramsA[':user_id'] = $user_id;
}
if ($search !== '') {
    $whereA .= " AND (
        d.id LIKE :s1 OR
        d.title LIKE :s2 OR
        d.file_type LIKE :s3 OR
        COALESCE(CONCAT(u.first_name,' ',u.last_name), '') LIKE :s4
    )";
    $paramsA[':s1'] = $like;
    $paramsA[':s2'] = $like;
    $paramsA[':s3'] = $like;
    $paramsA[':s4'] = $like;
}
if ($type !== '') {
    $whereA .= " AND LOWER(d.file_type) = LOWER(:type)";
    $paramsA[':type'] = $type;
}
if ($view === 'new') {
    $whereA .= " AND LOWER(d.status) = 'pending'";
}
if ($applicationId > 0) {
    $whereA .= " AND EXISTS (
        SELECT 1 FROM applications app
        WHERE app.id = :application_id AND app.applicant_id = d.user_id
    )";
    $paramsA[':application_id'] = $applicationId;
}
if ($scopedCampusId > 0) {
    $whereA .= " AND u.campus_id = :campus_id";
    $paramsA[':campus_id'] = $scopedCampusId;
}

$docsFromDocuments = [];
$stmtA = $pdo->prepare("
    SELECT
        d.id,
        d.title,
        d.file_type,
        d.file_path,
        d.status,
        d.created_at,
        COALESCE(CONCAT(u.first_name,' ',u.last_name), 'Unknown') AS uploader
    FROM documents d
    LEFT JOIN users u ON d.user_id = u.id
    $whereA
    ORDER BY d.created_at DESC
    LIMIT 2000
");
$stmtA->execute($paramsA);
foreach ($stmtA->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $row['source'] = 'document';
    $docsFromDocuments[] = $row;
}

/* =========================================================
   SOURCE B: user_documents table (applicant requirement uploads)
========================================================= */
$docsFromApplicants = [];

/* Program requirement uploads, then travel requirement uploads */
$requirementSources = [
    ['table' => 'program_requirements', 'kind' => 'applicant', 'match' => $udIsProgram . ' AND ' . $prIsProgram],
];
if ($travelReady) {
    $requirementSources[] = ['table' => 'travel_requirements', 'kind' => 'travel', 'match' => $udIsTravel];
}

foreach ($requirementSources as $reqSource) {
    $extExpr = "LOWER(SUBSTRING_INDEX(ud.file_path, '.', -1))";
    $whereB  = "WHERE " . $reqSource['match'];
    $paramsB = [];

    if ($view === 'new') {
        $whereB .= " AND LOWER(COALESCE(ud.status, 'pending')) = 'pending'";
    }

    if (!$isAdminRole) {
        $whereB .= " AND ud.user_id = :user_id";
        $paramsB[':user_id'] = $user_id;
    }
    if ($search !== '') {
        $whereB .= " AND (
            ud.id LIKE :s1 OR
            r.requirement_name LIKE :s2 OR
            COALESCE(p.program_name, '') LIKE :s3 OR
            COALESCE(CONCAT(u.first_name,' ',u.last_name), '') LIKE :s4
        )";
        $paramsB[':s1'] = $like;
        $paramsB[':s2'] = $like;
        $paramsB[':s3'] = $like;
        $paramsB[':s4'] = $like;
    }
    if ($type !== '') {
        if (strtolower($type) === 'image') {
            $whereB .= " AND $extExpr IN ('jpg','jpeg','png')";
        } else {
            $whereB .= " AND $extExpr = LOWER(:type)";
            $paramsB[':type'] = $type;
        }
    }
    if ($applicationId > 0) {
        $whereB .= " AND EXISTS (
            SELECT 1 FROM applications app
            WHERE app.id = :application_id
              AND app.applicant_id = ud.user_id
              AND app.program_id = pr.program_id
        )";
        $paramsB[':application_id'] = $applicationId;
    }
    if ($scopedCampusId > 0) {
        $whereB .= " AND u.campus_id = :campus_id";
        $paramsB[':campus_id'] = $scopedCampusId;
    }

    try {
        $stmtB = $pdo->prepare("
            SELECT
                ud.id,
                CONCAT_WS(' - ', r.requirement_name, p.program_name) AS title,
                $extExpr AS file_type,
                ud.file_path,
                COALESCE(ud.status, 'pending') AS status,
                ud.uploaded_at AS created_at,
                COALESCE(CONCAT(u.first_name,' ',u.last_name), 'Unknown') AS uploader
            FROM user_documents ud
            INNER JOIN {$reqSource['table']} pr ON pr.id = ud.requirement_id
            INNER JOIN requirements r          ON r.id  = pr.requirement_id
            LEFT JOIN programs p               ON p.id  = pr.program_id
            LEFT JOIN users u                  ON u.id  = ud.user_id
            $whereB
            ORDER BY ud.uploaded_at DESC
            LIMIT 2000
        ");
        $stmtB->execute($paramsB);
        foreach ($stmtB->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row['source'] = 'applicant';          // endpoints act on user_documents
            $row['kind']   = $reqSource['kind'];   // display only: program or travel
            $docsFromApplicants[] = $row;
        }
    } catch (PDOException $e) {
        error_log('documents page: ' . $reqSource['kind'] . ' uploads query failed: ' . $e->getMessage());
    }
}

/* =========================================================
   SOURCE C: applicant_passports (passport copies, one per applicant)
========================================================= */
$docsFromPassports = [];

if ($type === '' || strtolower($type) === 'pdf') {
    $whereC  = "WHERE ap.file_path IS NOT NULL AND ap.file_path <> ''";
    $paramsC = [];

    if ($view === 'new') {
        $whereC .= " AND LOWER(COALESCE(ap.status, 'pending')) = 'pending'";
    }

    if (!$isAdminRole) {
        $whereC .= " AND ap.user_id = :user_id";
        $paramsC[':user_id'] = $user_id;
    }
    if ($search !== '') {
        $whereC .= " AND ('passport' LIKE :s1 OR COALESCE(CONCAT(u.first_name,' ',u.last_name), '') LIKE :s2)";
        $paramsC[':s1'] = $like;
        $paramsC[':s2'] = $like;
    }
    if ($applicationId > 0) {
        $whereC .= " AND EXISTS (SELECT 1 FROM applications app WHERE app.id = :application_id AND app.applicant_id = ap.user_id)";
        $paramsC[':application_id'] = $applicationId;
    }
    if ($scopedCampusId > 0) {
        $whereC .= " AND u.campus_id = :campus_id";
        $paramsC[':campus_id'] = $scopedCampusId;
    }

    try {
        $stmtC = $pdo->prepare("
            SELECT
                ap.id,
                CONCAT('Passport copy', CASE WHEN ap.expiry_date IS NOT NULL
                    THEN CONCAT(' (expires ', DATE_FORMAT(ap.expiry_date, '%b %d, %Y'), ')') ELSE '' END) AS title,
                'pdf' AS file_type,
                ap.file_path,
                ap.status,
                ap.updated_at AS created_at,
                COALESCE(CONCAT(u.first_name,' ',u.last_name), 'Unknown') AS uploader
            FROM applicant_passports ap
            LEFT JOIN users u ON u.id = ap.user_id
            $whereC
            ORDER BY ap.updated_at DESC
            LIMIT 2000
        ");
        $stmtC->execute($paramsC);
        foreach ($stmtC->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row['source'] = 'passport';
            $docsFromPassports[] = $row;
        }
    } catch (PDOException $e) {
        // Table not created yet (database/migrations/migration_add_applicant_passports.sql)
        error_log('documents page: passport query skipped: ' . $e->getMessage());
    }
}

/* =========================================================
   SOURCE D: post_program_submissions (narrative report, evaluation,
   certificate, photos and documentation)
========================================================= */
$docsFromPostProgram = [];
$ppLabels = [
    'narrative_report' => 'Narrative report',
    'evaluation'       => 'Program evaluation',
    'certificate'      => 'Certificate of participation/completion',
    'documentation'    => 'Photos and documentation',
];

{
    $extExprD = "LOWER(SUBSTRING_INDEX(pp.file_path, '.', -1))";
    $whereD  = "WHERE 1=1";
    $paramsD = [];

    if ($view === 'new') {
        $whereD .= " AND LOWER(COALESCE(pp.status, 'pending')) = 'pending'";
    }

    if (!$isAdminRole) {
        $whereD .= " AND pp.user_id = :user_id";
        $paramsD[':user_id'] = $user_id;
    }
    if ($search !== '') {
        $whereD .= " AND (pp.item LIKE :s1 OR COALESCE(pp.caption, '') LIKE :s2 OR COALESCE(p.program_name, '') LIKE :s3
                          OR COALESCE(CONCAT(u.first_name,' ',u.last_name), '') LIKE :s4 OR 'post-program' LIKE :s5)";
        foreach ([':s1', ':s2', ':s3', ':s4', ':s5'] as $k) $paramsD[$k] = $like;
    }
    if ($type !== '') {
        if (strtolower($type) === 'image') {
            $whereD .= " AND $extExprD IN ('jpg','jpeg','png')";
        } else {
            $whereD .= " AND $extExprD = LOWER(:type)";
            $paramsD[':type'] = $type;
        }
    }
    if ($applicationId > 0) {
        $whereD .= " AND pp.application_id = :application_id";
        $paramsD[':application_id'] = $applicationId;
    }
    if ($scopedCampusId > 0) {
        $whereD .= " AND u.campus_id = :campus_id";
        $paramsD[':campus_id'] = $scopedCampusId;
    }

    try {
        /* Inbound participants' files belong to their inbound record (database/migrations/migration_inbound_portal.sql) */
        $hasInboundCol = (bool)$pdo->query("SHOW COLUMNS FROM post_program_submissions LIKE 'inbound_id'")->fetchColumn();
        $inboundSel  = $hasInboundCol ? "COALESCE(p.program_name, ipp.program_name) AS program_name, (pp.inbound_id IS NOT NULL) AS is_inbound"
                                      : "p.program_name, 0 AS is_inbound";
        $inboundJoin = $hasInboundCol ? "LEFT JOIN inbound_participants ip ON ip.id = pp.inbound_id
                                         LEFT JOIN programs ipp ON ipp.id = ip.program_id" : "";
        $stmtD = $pdo->prepare("
            SELECT pp.id, pp.item, pp.caption, $inboundSel,
                   $extExprD AS file_type,
                   pp.file_path,
                   pp.status,
                   pp.uploaded_at AS created_at,
                   COALESCE(CONCAT(u.first_name,' ',u.last_name), 'Unknown') AS uploader
            FROM post_program_submissions pp
            LEFT JOIN applications a ON a.id = pp.application_id
            LEFT JOIN programs p     ON p.id = a.program_id
            $inboundJoin
            LEFT JOIN users u        ON u.id = pp.user_id
            $whereD
            ORDER BY pp.uploaded_at DESC
            LIMIT 2000
        ");
        $stmtD->execute($paramsD);
        foreach ($stmtD->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $label = $ppLabels[$row['item']] ?? 'Post-program file';
            $row['title'] = implode(' - ', array_filter([$label, $row['program_name']]))
                          . (!empty($row['caption']) ? ' (' . $row['caption'] . ')' : '')
                          . (!empty($row['is_inbound']) ? ' · inbound' : '');
            $row['source'] = 'postprogram';
            $docsFromPostProgram[] = $row;
        }
    } catch (PDOException $e) {
        // Table not created yet (database/migrations/migration_add_post_program.sql)
        error_log('documents page: post-program query skipped: ' . $e->getMessage());
    }
}

/* =========================
   MERGE + SORT + PAGINATE
========================= */
$allDocs = array_merge($docsFromDocuments, $docsFromApplicants, $docsFromPassports, $docsFromPostProgram);
usort($allDocs, static function (array $a, array $b): int {
    return strtotime((string)$b['created_at']) <=> strtotime((string)$a['created_at']);
});

$totalDocs  = count($allDocs);
$totalPages = max(1, (int)ceil($totalDocs / $limit));
$documents  = array_slice($allDocs, $offset, $limit);

/* =========================
   PERMISSION FLAGS FOR UI
========================= */
$canReview = isApprover() || isAdmin() || isSuperAdmin();
$canDelete = canManageSystem() || isAdmin() || isSuperAdmin();

$applicationReviews = [];
if ($isAdminRole) {
    /* Only count requirements for the applicant's own type (student / faculty /
       non-teaching). Uses applications.applicant_type, else users.applicant_type;
       if neither exists, every type is counted as before. */
    $applicantTypeExpr = $hasColumn($pdo, 'applications', 'applicant_type') ? 'a.applicant_type'
                       : ($hasColumn($pdo, 'users', 'applicant_type') ? 'u.applicant_type' : null);
    $typeMatch = $applicantTypeExpr
        ? " AND REPLACE(LOWER(pr.applicant_type), '_', '-') = REPLACE(LOWER(COALESCE($applicantTypeExpr, pr.applicant_type)), '_', '-')"
        : '';

    $udApproved = "LOWER(COALESCE(ud.status, 'pending')) IN ('approved', 'verified')";
    $countSql = static function (string $table, string $prMatch, string $udMatch, bool $uploaded, bool $approvedOnly = false) use ($typeMatch, $udNotReturned, $udApproved): string {
        $udCond = $approvedOnly ? $udApproved : $udNotReturned;
        $exists = $uploaded
            ? " AND EXISTS (SELECT 1 FROM user_documents ud
                            WHERE ud.user_id = a.applicant_id AND ud.requirement_id = pr.id
                              AND $udMatch AND $udCond)"
            : '';
        return "(SELECT COUNT(*) FROM $table pr
                 WHERE pr.program_id = a.program_id AND pr.is_required = 1
                   AND $prMatch $typeMatch $exists)";
    };

    $travelCols = $travelReady
        ? $countSql('travel_requirements', '1=1', $udIsTravel, false) . " AS travel_required_count,
           " . $countSql('travel_requirements', '1=1', $udIsTravel, true) . " AS travel_uploaded_count"
        : "0 AS travel_required_count, 0 AS travel_uploaded_count";

    $reviewWhere = $scopedCampusId > 0 ? 'WHERE u.campus_id = ?' : '';
    $stmtR = $pdo->prepare("
        SELECT a.id, a.applicant_id, a.program_id, a.status,
               CONCAT_WS(' ', u.first_name, u.last_name) AS applicant,
               p.program_name,
               " . $countSql('program_requirements', $prIsProgram, $udIsProgram, false) . " AS required_count,
               " . $countSql('program_requirements', $prIsProgram, $udIsProgram, true) . " AS uploaded_count,
               " . $countSql('program_requirements', $prIsProgram, $udIsProgram, true, true) . " AS approved_count,
               $travelCols
        FROM applications a
        LEFT JOIN users u ON u.id = a.applicant_id
        LEFT JOIN programs p ON p.id = a.program_id
        $reviewWhere
        ORDER BY a.created_at DESC
        LIMIT 100
    ");
    $stmtR->execute($scopedCampusId > 0 ? [$scopedCampusId] : []);
    $applicationReviews = $stmtR->fetchAll(PDO::FETCH_ASSOC);
}
?>
<link rel="stylesheet" href="../asset/css/applications.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@2.44.0/tabler-icons.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

<link rel="stylesheet" href="../asset/css/admin/documents.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/documents.css') ?>">

<?php
/* Small display helpers for this page */
$initialsOf = static function (string $name): string {
    $out = '';
    foreach (preg_split('/\s+/', trim($name)) ?: [] as $w) {
        if ($w === '') continue;
        $out .= mb_strtoupper(mb_substr($w, 0, 1));
        if (mb_strlen($out) >= 2) break;
    }
    return $out !== '' ? $out : '?';
};
$sourceInfo = [
    'document'    => ['General document',        'fa-file-lines',     ''],
    'applicant'   => ['Program requirement',     'fa-clipboard-check', ''],
    'travel'      => ['Travel requirement',      'fa-plane-departure', 'is-travel'],
    'passport'    => ['Applicant passport',      'fa-passport',       'is-passport'],
    'postprogram' => ['Post-program submission', 'fa-flag-checkered', 'is-postprogram'],
];
/* Find an upload on disk however its path was saved: "uploads/x", "uploads\\x",
   "../uploads/x", "C:/xampp/htdocs/<project>/uploads/x" or "user_docs/x".
   Returns the path relative to the project root (what file.php expects), or null. */
$projectRoot = realpath(dirname(__DIR__));
$uploadsDir  = $projectRoot ? $projectRoot . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR : '';
$normalizeUploadPath = static function (string $raw): string {
    $p = str_replace('\\', '/', trim($raw));
    $p = preg_replace('#^(?:\./|\.\./)+#', '', $p);
    return ltrim((string)$p, '/');
};
$resolveUpload = static function (string $raw) use ($projectRoot, $uploadsDir, $normalizeUploadPath): ?string {
    $p = $normalizeUploadPath($raw);
    if ($p === '' || !$projectRoot) return null;
    $candidates = [];
    if (($pos = stripos($p, 'uploads/')) !== false) $candidates[] = substr($p, $pos);
    $candidates[] = $p;
    $candidates[] = 'uploads/' . $p;
    foreach (array_unique($candidates) as $c) {
        if (str_contains($c, '..')) continue;
        $abs = realpath($projectRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $c));
        if ($abs && is_file($abs) && stripos($abs, $uploadsDir) === 0) return $c; // case-insensitive for Windows
    }
    return null;
};

/* Keep ?page=documents (and other dashboard params) when filtering */
$keepParams = $_GET;
unset($keepParams['type'], $keepParams['p']);
?>

<div class="content docs-page apps-page">

    <header class="pp-head">
        <h2 class="pp-head-title">Document Management</h2>
        <p class="pp-head-sub">Handles all uploaded documents, including program and travel requirement uploads, passports and post-program submissions.</p>
    </header>

    <?php if ($isAdminRole): ?>
    <section class="docs-section">
        <div class="section-head">
            <h3><i class="fa-solid fa-list-check"></i> Application requirement review</h3>
            <span class="section-count"><?= count($applicationReviews) ?> application<?= count($applicationReviews) === 1 ? '' : 's' ?></span>
        </div>
        <div class="table-card">
            <table>
                <thead>
                    <tr>
                        <th>Applicant</th>
                        <th>Program</th>
                        <th>Required uploads</th>
                        <th>Application</th>
                        <th class="actions-cell">Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($applicationReviews as $review): ?>
                    <?php
                        $req  = (int)$review['required_count'];
                        $done = (int)$review['uploaded_count'];
                        $pct  = $req > 0 ? (int)round(min($done, $req) / $req * 100) : 0;
                        $tReq  = (int)$review['travel_required_count'];
                        $tDone = (int)$review['travel_uploaded_count'];
                        $tPct  = $tReq > 0 ? (int)round(min($tDone, $tReq) / $tReq * 100) : 0;
                        $appStatus = strtolower(str_replace(' ', '_', (string)$review['status']));
                        $who  = trim((string)$review['applicant']) ?: 'Unknown applicant';
                    ?>
                    <tr class="<?= (int)$review['id'] === $applicationId ? 'is-current' : '' ?>">
                        <td>
                            <div class="person-cell">
                                <div class="person-avatar"><?= h($initialsOf($who)) ?></div>
                                <div><strong><?= h($who) ?></strong><small>Application #<?= (int)$review['id'] ?></small></div>
                            </div>
                        </td>
                        <td><?= h($review['program_name'] ?? 'N/A') ?></td>
                        <td class="progress-cell">
                            <?php if ($req > 0): ?>
                                <?php $appr = (int)($review['approved_count'] ?? 0); ?>
                                <span><?= $done ?> / <?= $req ?> uploaded · <?= $appr ?> approved</span>
                                <div class="mini-bar"><i class="<?= $appr >= $req ? 'is-full' : '' ?>" style="width: <?= $pct ?>%;"></i></div>
                            <?php else: ?>
                                <span style="color:var(--muted);font-weight:500;">No required uploads</span>
                            <?php endif; ?>
                            <?php if ($tReq > 0): ?>
                                <div class="progress-sub" title="Collected from approved applicants before travel">
                                    <span><i class="fa-solid fa-plane-departure"></i> Travel: <?= $tDone ?> / <?= $tReq ?></span>
                                    <div class="mini-bar"><i class="<?= $tDone >= $tReq ? 'is-full' : '' ?>" style="width: <?= $tPct ?>%;"></i></div>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td><span class="status-badge status-<?= h($appStatus) ?>"><?= h(ucwords(str_replace('_', ' ', (string)$review['status']))) ?></span></td>
                        <td class="actions-cell">
                            <a class="review-link" href="?page=documents&application_id=<?= (int)$review['id'] ?>" aria-label="Review documents of <?= h($who) ?>">
                                <i class="fa-solid fa-clipboard-check"></i> Review
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$applicationReviews): ?>
                    <tr><td colspan="5" class="empty-row"><i class="fa-solid fa-inbox"></i>No applications to review.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

    <section class="docs-section">
        <div class="section-head">
            <h3><i class="fa-solid fa-folder-open"></i> Uploaded documents</h3>
            <span class="section-count"><?= $totalDocs ?> file<?= $totalDocs === 1 ? '' : 's' ?></span>
        </div>

        <?php if ($applicationId > 0): ?>
            <div class="scope-note">
                <span><i class="fa-solid fa-filter"></i> Showing documents for application #<?= $applicationId ?> only.</span>
                <a href="?page=documents"><i class="fa-solid fa-xmark"></i> Show all applications</a>
            </div>
        <?php endif; ?>

        <div class="toolbar">
            <div class="search-wrap">
                <i class="fa fa-search"></i>
                <input type="text" id="searchInput" placeholder="Search by uploader / title / type" value="<?= h($search) ?>" aria-label="Search documents">
            </div>
            <form method="GET" class="filter-bar">
                <?php foreach ($keepParams as $k => $v): if (!is_scalar($v)) continue; ?>
                    <input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>">
                <?php endforeach; ?>
                <select name="type" aria-label="File type" onchange="this.form.submit()">
                    <option value="">All Types</option>
                    <option value="pdf"   <?= $type === 'pdf'   ? 'selected' : '' ?>>PDF</option>
                    <option value="docx"  <?= $type === 'docx'  ? 'selected' : '' ?>>DOCX</option>
                    <option value="image" <?= $type === 'image' ? 'selected' : '' ?>>Image</option>
                </select>
                <noscript><button type="submit" class="create-btn"><i class="fa-solid fa-filter"></i> Filter</button></noscript>
            </form>
        </div>

        <div class="table-card">
            <table>
                <thead>
                    <tr>
                        <th>Uploader</th>
                        <th>Document</th>
                        <th>Type</th>
                        <th>Status</th>
                        <th>Date</th>
                        <th class="actions-cell">Actions</th>
                    </tr>
                </thead>
                <tbody id="docsTableBody">
                <?php if (!empty($documents)): ?>
                    <?php foreach ($documents as $d): ?>
                        <?php
                            $statusKey = strtolower((string)$d['status']);
                            $rawPath   = (string)($d['file_path'] ?? '');
                            $foundPath = $resolveUpload($rawPath);              // null when not found on disk
                            $safePath  = $foundPath ?? $normalizeUploadPath($rawPath);
                            $hasFile   = $safePath !== '';
                            $linkable  = $foundPath !== null;
                            $href = 'file.php?path=' . rawurlencode($safePath); // private uploads are not served directly
                            [$srcLabel, $srcIcon, $srcClass] = $sourceInfo[$d['kind'] ?? $d['source']] ?? $sourceInfo['document'];
                            $uploader = (string)$d['uploader'];
                            $docTitle = (string)$d['title'];
                        ?>
                    <tr>
                        <td>
                            <div class="person-cell">
                                <div class="person-avatar"><?= h($initialsOf($uploader)) ?></div>
                                <div><strong><?= h($uploader) ?></strong></div>
                            </div>
                        </td>
                        <td>
                            <div class="doc-cell">
                                <div class="doc-icon <?= h($srcClass) ?>"><i class="fa-solid <?= h($srcIcon) ?>"></i></div>
                                <div><strong><?= h($docTitle) ?></strong><small><?= h($srcLabel) ?></small></div>
                            </div>
                        </td>
                        <td><span class="type-pill"><?= h($d['file_type'] ?: 'file') ?></span></td>
                        <td><span class="status-badge status-<?= h($statusKey) ?>"><?= h(ucfirst($statusKey)) ?></span></td>
                        <td class="date-cell"><?= h(date('M d, Y', strtotime((string)$d['created_at']))) ?></td>
                        <td class="actions-cell">
                            <div class="actions">
                                <?php
                                    $reviewKey = $d['source'] . ':' . (int)$d['id'];
                                    $isPendingDoc  = $statusKey === 'pending';
                                    $isApprovedDoc = in_array($statusKey, ['approved', 'verified', 'completed'], true);
                                ?>
                                <?php if ($hasFile): ?>
                                    <button type="button" class="action-btn view-btn" title="View document" aria-label="View <?= h($docTitle) ?>"
                                            data-missing="<?= $linkable ? '0' : '1' ?>"
                                            data-doc-view
                                            data-id="<?= (int)$d['id'] ?>"
                                            data-source="<?= h($d['source']) ?>"
                                            data-href="<?= h($href) ?>"
                                            data-title="<?= h($docTitle) ?>"
                                            data-uploader="<?= h($uploader) ?>"
                                            data-type="<?= h(strtolower((string)($d['file_type'] ?: pathinfo($safePath, PATHINFO_EXTENSION)))) ?>"
                                            data-status="<?= h($statusKey) ?>">
                                        <i class="fa fa-eye" aria-hidden="true"></i>
                                    </button>
                                <?php else: ?>
                                    <button type="button" class="action-btn view-btn" title="No file was uploaded" aria-label="No file uploaded" disabled>
                                        <i class="fa fa-eye-slash" aria-hidden="true"></i>
                                    </button>
                                <?php endif; ?>

                                <?php if ($canReview && $isPendingDoc && $hasFile): ?>
                                    <!-- Locked until the reviewer has opened the file (unlocked by script) -->
                                    <button type="button" class="action-btn approve-btn" disabled
                                            title="Open the document first" data-title-ready="Approve document"
                                            data-review-key="<?= h($reviewKey) ?>" aria-label="Approve <?= h($docTitle) ?>"
                                            onclick="docsConfirmAction('approve', <?= (int)$d['id'] ?>, '<?= h($d['source']) ?>')">
                                        <i class="fa fa-check"></i>
                                    </button>
                                    <button type="button" class="action-btn reject-btn" disabled
                                            title="Open the document first" data-title-ready="Mark incomplete (send feedback)"
                                            data-review-key="<?= h($reviewKey) ?>" aria-label="Mark incomplete: <?= h($docTitle) ?>"
                                            onclick="docsConfirmAction('reject', <?= (int)$d['id'] ?>, '<?= h($d['source']) ?>')">
                                        <i class="fa fa-xmark"></i>
                                    </button>
                                <?php endif; ?>

                                <?php if ($canDelete && !$isApprovedDoc): /* approved requirements can no longer be deleted */ ?>
                                    <button type="button" class="action-btn delete-btn" title="Delete document" aria-label="Delete <?= h($docTitle) ?>"
                                            onclick="docsConfirmAction('delete', <?= (int)$d['id'] ?>, '<?= h($d['source']) ?>')">
                                        <i class="fa fa-trash"></i>
                                    </button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="6" class="empty-row"><i class="fa-solid fa-folder-open"></i>No documents found<?= ($search !== '' || $type !== '') ? ' for this search or filter.' : '.' ?></td></tr>
                <?php endif; ?>
                </tbody>
            </table>

            <div class="pagination">
                <span>Showing <?= count($documents) ?> of <?= $totalDocs ?> documents</span>
                <div class="pages">
                    <?php $baseQ = $_GET; unset($baseQ['p']); ?>
                    <?php if ($page > 1): ?>
                        <a class="page-arrow" href="?<?= h(http_build_query(array_merge($baseQ, ['p' => $page - 1]))) ?>" aria-label="Previous page"><i class="fa fa-angle-left"></i></a>
                    <?php else: ?>
                        <button class="page-arrow" disabled aria-label="Previous page"><i class="fa fa-angle-left"></i></button>
                    <?php endif; ?>

                    <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                        <a href="?<?= h(http_build_query(array_merge($baseQ, ['p' => $i]))) ?>" class="<?= $i === $page ? 'active' : '' ?>"><?= $i ?></a>
                    <?php endfor; ?>

                    <?php if ($page < $totalPages): ?>
                        <a class="page-arrow" href="?<?= h(http_build_query(array_merge($baseQ, ['p' => $page + 1]))) ?>" aria-label="Next page"><i class="fa fa-angle-right"></i></a>
                    <?php else: ?>
                        <button class="page-arrow" disabled aria-label="Next page"><i class="fa fa-angle-right"></i></button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </section>
</div>

<!-- REVIEW MODAL: look at the file, then approve or mark incomplete -->
<div id="docReviewModal" class="modal-overlay" role="dialog" aria-modal="true" aria-labelledby="review-title">
    <div class="modal-box">
        <div class="modal-header">
            <div>
                <h3 id="review-title">Review document</h3>
                <small id="review-sub"></small>
            </div>
            <button type="button" class="modal-close" data-review-close aria-label="Close"><i class="fa fa-times"></i></button>
        </div>
        <div class="review-body">
            <div class="review-preview" id="review-preview"></div>
            <div class="review-note" id="review-note"></div>
        </div>
        <div class="modal-footer">
            <a id="review-open" class="btn-cancel review-open" href="#" target="_blank" rel="noopener"><i class="fa fa-up-right-from-square"></i> Open in new tab</a>
            <span style="flex:1"></span>
            <button type="button" class="btn-cancel" data-review-close>Close</button>
            <button type="button" id="review-reject" class="btn-action btn-action--reject" hidden><i class="fa fa-xmark"></i> Mark incomplete</button>
            <button type="button" id="review-approve" class="btn-action btn-action--approve" hidden><i class="fa fa-check"></i> Approve</button>
        </div>
    </div>
</div>

<!-- CONFIRM MODAL -->
<div id="confirmModal" class="modal-overlay" role="dialog" aria-modal="true"
     aria-labelledby="confirm-title" onclick="docsCloseConfirmOutside(event)">
    <div class="modal-box modal-box--sm">

        <div class="modal-header">
            <h3 id="confirm-title">Confirm Action</h3>
            <button type="button" class="modal-close" onclick="docsCloseConfirm()" aria-label="Close">
                <i class="ti ti-x"></i>
            </button>
        </div>

        <div class="confirm-body">
            <div class="confirm-icon-wrap" id="confirm-icon-wrap">
                <i id="confirm-icon" style="font-size:26px"></i>
            </div>
            <p class="confirm-title" id="confirm-heading"></p>
            <p class="confirm-message" id="confirm-message"></p>
            <!-- Feedback shown to the applicant when a document is marked incomplete -->
            <div id="remark-wrap" style="display:none;text-align:left;margin-top:12px">
                <label for="remark-input" style="display:block;font-weight:700;font-size:.85rem;margin-bottom:6px">Feedback for the applicant</label>
                <div style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:8px">
                    <?php foreach (['Incomplete – please comply.', 'Please upload this document.', 'File is unreadable. Please upload a clearer copy.', 'Missing signature. Please sign and upload again.', 'Wrong document uploaded.'] as $chip): ?>
                        <button type="button" class="remark-chip" style="border:1px solid #cbd5e1;background:#f8fafc;border-radius:999px;padding:4px 10px;font-size:.75rem;cursor:pointer"
                                onclick="document.getElementById('remark-input').value = this.textContent"><?= h($chip) ?></button>
                    <?php endforeach; ?>
                </div>
                <textarea id="remark-input" maxlength="500" rows="3" style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;font:inherit"
                          placeholder="Tell the applicant exactly what to fix"></textarea>
            </div>
        </div>

        <div class="modal-footer">
            <button type="button" class="btn-cancel" onclick="docsCloseConfirm()">Cancel</button>
            <button type="button" id="confirm-btn" class="btn-action" onclick="docsExecuteAction()">
                <i id="confirm-btn-icon" style="font-size:13px"></i>
                <span id="confirm-btn-label">Confirm</span>
            </button>
        </div>

    </div>
</div>

<script>
window.DOCUMENTS_DATA = {
    DOCS_CSRF: <?= json_encode($csrfToken) ?>,
    DOCS_CAN_REVIEW: <?= json_encode((bool)$canReview) ?>,
};
</script>
<script src="../asset/js/admin/documents.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/documents.js') ?>"></script>