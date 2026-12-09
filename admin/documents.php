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
$limit  = 10;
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
     (config/migration_create_travel_requirements.sql)
   - user_documents.requirement_source: says whether requirement_id points
     at program_requirements or travel_requirements
     (config/migration_add_user_documents_source.sql)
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
        // Table not created yet (config/migration_add_applicant_passports.sql)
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
        /* Inbound participants' files belong to their inbound record (config/migration_inbound_portal.sql) */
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
        // Table not created yet (config/migration_add_post_program.sql)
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

    $countSql = static function (string $table, string $prMatch, string $udMatch, bool $uploaded) use ($typeMatch, $udNotReturned): string {
        $exists = $uploaded
            ? " AND EXISTS (SELECT 1 FROM user_documents ud
                            WHERE ud.user_id = a.applicant_id AND ud.requirement_id = pr.id
                              AND $udMatch AND $udNotReturned)"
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

<style>
/* ============================================================
   Document Management — same navy / blue / gold design as Partners.
   Scoped to .docs-page and #confirmModal so applications.css is untouched.
   ============================================================ */
.docs-page, #confirmModal {
    --brand-900: #0c1f4a; --brand-800: #17306b; --blue-700: #1d3f93;
    --gold: #f0b429; --gold-deep: #b98512;
    --gradient-primary: linear-gradient(135deg, #2f62c9, #1d3f93);
    --gradient-primary-hover: linear-gradient(135deg, #2755b5, #17306b);
    --tint: #eef3fc; --focus-ring: rgba(29, 63, 147, .22);
    --bg: #f7f9fc; --line: #e2e8f0; --muted: #64748b; --soft: #475569; --ink: #0f172a;
    --shadow-sm: 0 1px 2px rgba(12,31,74,.06);
    --shadow-md: 0 4px 6px -1px rgba(12,31,74,.10), 0 2px 4px -1px rgba(12,31,74,.06);
}

/* .container (dashboard.css) already pads the page; .content adds none of its own. */
.content.docs-page { margin: 0 !important; padding: 0 !important; min-height: 0 !important; color: var(--ink); }

/* ---------- Header ---------- */
.docs-page .pp-head { display: flex; flex-direction: column; align-items: flex-start; gap: 12px; margin: 0 0 22px; }
.docs-page .pp-head-title { font-family: var(--font, 'Oswald', sans-serif); font-size: 26px; font-weight: 600; line-height: 1.15; color: var(--brand-900); margin: 0; }
.docs-page .pp-head-title::after { content: ''; display: block; width: 44px; height: 4px; border-radius: 4px; margin-top: 10px; background: linear-gradient(90deg, var(--gold), var(--gold-deep)); }
.docs-page .pp-head-sub { margin: 0; max-width: 720px; font-size: 13.5px; line-height: 1.5; color: var(--muted); }

/* ---------- Section titles ---------- */
.docs-page .section-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin: 0 0 12px; }
.docs-page .section-head h3 { display: flex; align-items: center; gap: 10px; margin: 0; font-size: 1.05rem; font-weight: 600; color: var(--brand-900); }
.docs-page .section-head h3 i { width: 32px; height: 32px; border-radius: 8px; display: inline-flex; align-items: center; justify-content: center; background: var(--tint); color: var(--blue-700); font-size: .9rem; }
.docs-page .section-count { font-size: .75rem; font-weight: 600; padding: 3px 10px; border-radius: 999px; background: var(--bg); border: 1px solid var(--line); color: var(--muted); }
.docs-page .docs-section { margin-bottom: 28px; }

/* ---------- Toolbar + filter ---------- */
.docs-page .toolbar { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 16px; }
.docs-page .search-wrap { flex: 1; min-width: 240px; display: flex; align-items: center; gap: 10px; height: 44px; padding: 0 18px; background: #fff; border: 1px solid var(--line); border-radius: 999px; box-shadow: var(--shadow-sm); transition: border-color .2s, box-shadow .2s; }
.docs-page .search-wrap:focus-within { border-color: var(--blue-700); box-shadow: 0 0 0 3px var(--focus-ring); }
.docs-page .search-wrap i { color: var(--muted); font-size: .9rem; }
.docs-page .search-wrap input { flex: 1; border: none; outline: none; background: transparent; font: inherit; font-size: .9rem; color: var(--ink); }
.docs-page .filter-bar { display: flex; align-items: center; gap: 10px; margin: 0; }
.docs-page .filter-bar select {
    height: 44px; min-width: 170px; padding: 0 36px 0 14px; font: inherit; font-size: .875rem; color: var(--ink);
    border: 1px solid var(--line); border-radius: 12px; background-color: #fff; cursor: pointer; box-shadow: var(--shadow-sm);
    appearance: none; -webkit-appearance: none;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%23475569' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E");
    background-repeat: no-repeat; background-position: right 12px center;
}
.docs-page .filter-bar select:focus { outline: none; border-color: var(--blue-700); box-shadow: 0 0 0 3px var(--focus-ring); }
.docs-page .create-btn { display: inline-flex; align-items: center; gap: 7px; height: 44px; padding: 0 20px; border: none; border-radius: 12px; background: var(--gradient-primary); color: #fff; font: inherit; font-size: .875rem; font-weight: 600; cursor: pointer; text-decoration: none; white-space: nowrap; box-shadow: 0 6px 14px -6px rgba(29,63,147,.45); transition: background .2s, transform .2s; }
.docs-page .create-btn:hover { background: var(--gradient-primary-hover); transform: translateY(-1px); }
.docs-page .create-btn.is-ghost { background: #fff; color: var(--blue-700); border: 1px solid var(--line); box-shadow: var(--shadow-sm); }
.docs-page .create-btn.is-ghost:hover { background: var(--tint); }

/* Filtered-to-one-application notice */
.docs-page .scope-note { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin: 0 0 16px; padding: 12px 16px; background: #fffbeb; border: 1px solid #fde68a; border-left: 4px solid var(--gold); border-radius: 12px; font-size: .88rem; color: #78350f; }
.docs-page .scope-note a { display: inline-flex; align-items: center; gap: 6px; font-weight: 600; color: var(--blue-700); text-decoration: none; }
.docs-page .scope-note a:hover { text-decoration: underline; }

/* ---------- Table card (same as Partners) ---------- */
.docs-page .table-card { background: #fff; border: 1px solid var(--line); border-radius: 16px; overflow: hidden; box-shadow: var(--shadow-md); }
.docs-page .table-card table { width: 100%; border-collapse: collapse; font-size: .875rem; }
.docs-page .table-card thead { background: var(--bg); border-bottom: 2px solid var(--gold); }
.docs-page .table-card thead th { padding: 16px 20px; text-align: left; font-size: .75rem; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; color: var(--brand-800); white-space: nowrap; }
.docs-page .table-card tbody tr { border-bottom: 1px solid var(--line); transition: background .2s; }
.docs-page .table-card tbody tr:last-child { border-bottom: none; }
.docs-page .table-card tbody tr:hover { background: var(--tint); }
.docs-page .table-card tbody tr.is-current { background: #fffbeb; box-shadow: inset 4px 0 0 var(--gold); }
.docs-page .table-card tbody td { padding: 16px 20px; color: var(--soft); vertical-align: middle; }

/* Cells */
.docs-page .person-cell { display: flex; align-items: center; gap: 12px; }
.docs-page .person-avatar { width: 38px; height: 38px; flex-shrink: 0; border-radius: 50%; display: flex; align-items: center; justify-content: center; background: linear-gradient(135deg, var(--blue-700), var(--brand-900)); color: #fff; border: 2px solid var(--gold); font-size: .78rem; font-weight: 700; letter-spacing: .5px; }
.docs-page .person-cell strong { display: block; font-size: .875rem; font-weight: 600; color: var(--brand-900); }
.docs-page .person-cell small { display: block; font-size: .75rem; color: var(--muted); }
.docs-page .doc-cell { display: flex; align-items: center; gap: 12px; }
.docs-page .doc-icon { width: 38px; height: 38px; flex-shrink: 0; border-radius: 8px; display: flex; align-items: center; justify-content: center; background: var(--tint); color: var(--blue-700); font-size: .95rem; }
.docs-page .doc-icon.is-passport    { background: #fdf6e3; color: var(--gold-deep); }
.docs-page .doc-icon.is-postprogram { background: #ecfdf5; color: #047857; }
.docs-page .doc-icon.is-travel      { background: #f0f9ff; color: #0369a1; }
.docs-page .progress-cell .progress-sub { margin-top: 10px; }
.docs-page .progress-cell .progress-sub span { font-weight: 500; color: var(--soft); }
.docs-page .progress-cell .progress-sub .mini-bar i { background: linear-gradient(90deg, #38bdf8, #0369a1); }
.docs-page .progress-cell .progress-sub .mini-bar i.is-full { background: #16a34a; }
.docs-page .doc-cell strong { display: block; font-size: .875rem; font-weight: 600; color: var(--brand-900); line-height: 1.35; }
.docs-page .doc-cell small { display: block; font-size: .75rem; color: var(--muted); }
.docs-page .type-pill { display: inline-flex; padding: 3px 10px; border-radius: 999px; background: #f1f5f9; color: var(--soft); font-size: .72rem; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; }
.docs-page .date-cell { white-space: nowrap; }
.docs-page .progress-cell { min-width: 150px; }
.docs-page .progress-cell span { display: block; font-size: .8rem; font-weight: 600; color: var(--brand-900); margin-bottom: 6px; }
.docs-page .mini-bar { height: 6px; border-radius: 999px; background: var(--line); overflow: hidden; }
.docs-page .mini-bar i { display: block; height: 100%; border-radius: 999px; background: linear-gradient(90deg, var(--gold), #f6cf6b); }
.docs-page .mini-bar i.is-full { background: #16a34a; }

/* Status badges */
.docs-page .status-badge { display: inline-flex; align-items: center; gap: 6px; padding: 4px 12px; border-radius: 999px; font-size: .76rem; font-weight: 600; white-space: nowrap; background: var(--tint); color: var(--blue-700); }
.docs-page .status-badge::before { content: ''; width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
.docs-page .status-pending, .docs-page .status-submitted, .docs-page .status-under_review { background: #fffbeb; color: #92400e; }
.docs-page .status-approved, .docs-page .status-verified, .docs-page .status-completed { background: #dcfce7; color: #15803d; }
.docs-page .status-rejected, .docs-page .status-cancelled { background: #fef2f2; color: #b91c1c; }

/* Actions: 34px bordered buttons, coloured on hover */
.docs-page .actions-cell { width: 1%; white-space: nowrap; }
.docs-page .actions { display: flex; flex-wrap: nowrap; align-items: center; gap: 6px; }
.docs-page .action-btn {
    width: 34px; height: 34px; padding: 0; flex-shrink: 0;
    display: inline-flex; align-items: center; justify-content: center;
    border-radius: 8px; border: 1px solid var(--line); background: #fff;
    color: var(--muted); font-size: .85rem; line-height: 1; cursor: pointer; text-decoration: none;
    transition: background .15s, color .15s, border-color .15s;
}
.docs-page .action-btn i { pointer-events: none; }
.docs-page .action-btn:focus-visible { outline: 3px solid var(--focus-ring); outline-offset: 2px; }
.docs-page .action-btn:disabled { cursor: not-allowed; opacity: .45; border-style: dashed; }
.docs-page .view-btn:hover:not(:disabled) { background: var(--tint); color: var(--blue-700); border-color: #c7d6f3; }
.docs-page .approve-btn:hover { background: #dcfce7; color: #15803d; border-color: #bbf7d0; }
.docs-page .reject-btn:hover,
.docs-page .delete-btn:hover  { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
.docs-page .review-link { display: inline-flex; align-items: center; gap: 6px; height: 34px; padding: 0 12px; border-radius: 8px; background: #fdf6e3; color: var(--gold-deep); border: 1px solid #f6dd9f; font-size: .78rem; font-weight: 600; text-decoration: none; white-space: nowrap; transition: background .15s; }
.docs-page .review-link:hover { background: #fbe7b0; }

/* Empty row */
.docs-page .empty-row { text-align: center; padding: 48px 20px !important; color: var(--muted) !important; }
.docs-page .empty-row i { display: block; font-size: 1.6rem; color: var(--blue-700); margin-bottom: 10px; }

/* Pagination */
.docs-page .pagination { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; padding: 16px 20px; background: #fff; border-top: 1px solid var(--line); }
.docs-page .pagination > span { font-size: .85rem; color: var(--muted); }
.docs-page .pages { display: flex; align-items: center; gap: 6px; }
.docs-page .pages a, .docs-page .pages button { min-width: 34px; height: 34px; padding: 0 8px; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; border: 1px solid transparent; background: transparent; color: var(--soft); font: inherit; font-size: .85rem; font-weight: 500; text-decoration: none; cursor: pointer; transition: all .2s; }
.docs-page .pages a:hover:not(.active) { background: var(--tint); border-color: var(--line); color: var(--blue-700); }
.docs-page .pages a.active { background: var(--gradient-primary); color: #fff; border-color: var(--blue-700); }
.docs-page .pages .page-arrow { border-color: var(--line); background: #fff; }
.docs-page .pages button:disabled { opacity: .35; cursor: not-allowed; }

/* ---------- Confirm modal ---------- */
#confirmModal.modal-overlay { display: none; position: fixed; inset: 0; z-index: 9999; align-items: center; justify-content: center; padding: 20px; background: rgba(12,31,74,.55); backdrop-filter: blur(3px); }
#confirmModal.modal-overlay.open { display: flex; }
#confirmModal .modal-box { width: 100%; max-width: 420px; background: #fff; border-radius: 24px; overflow: hidden; box-shadow: 0 25px 50px -12px rgba(29,63,147,.35); transform: scale(.96); opacity: 0; transition: transform .2s ease, opacity .2s ease; }
#confirmModal.open .modal-box { transform: scale(1); opacity: 1; }
#confirmModal .modal-header { display: flex; align-items: center; justify-content: space-between; padding: 18px 22px; border-bottom: 1px solid var(--line); }
#confirmModal .modal-header h3 { margin: 0; font-size: 1.05rem; font-weight: 600; color: var(--brand-900); }
#confirmModal .modal-close { width: 32px; height: 32px; border: none; border-radius: 8px; background: var(--bg); color: var(--soft); cursor: pointer; display: flex; align-items: center; justify-content: center; transition: background .2s, color .2s; }
#confirmModal .modal-close:hover { background: #fef2f2; color: #b91c1c; }
#confirmModal .confirm-body { padding: 26px 22px; text-align: center; }
#confirmModal .confirm-icon-wrap { width: 56px; height: 56px; margin: 0 auto 16px; border-radius: 50%; display: flex; align-items: center; justify-content: center; }
#confirmModal .confirm-icon-wrap--view    { background: var(--tint); box-shadow: 0 0 0 6px rgba(29,63,147,.08); }
#confirmModal .confirm-icon-wrap--approve { background: #dcfce7;    box-shadow: 0 0 0 6px rgba(22,163,74,.08); }
#confirmModal .confirm-icon-wrap--reject,
#confirmModal .confirm-icon-wrap--delete  { background: #fef2f2;    box-shadow: 0 0 0 6px rgba(185,28,28,.08); }
#confirmModal .confirm-title { margin: 0 0 6px; font-size: 1.05rem; font-weight: 600; color: var(--brand-900); }
#confirmModal .confirm-message { margin: 0; font-size: .88rem; line-height: 1.5; color: var(--muted); }
#confirmModal .modal-footer { display: flex; justify-content: flex-end; gap: 10px; padding: 14px 22px; background: var(--bg); border-top: 1px solid var(--line); }
#confirmModal .btn-cancel { padding: 9px 18px; border-radius: 12px; border: 1px solid var(--line); background: #fff; color: var(--soft); font: inherit; font-size: .875rem; font-weight: 600; cursor: pointer; transition: background .2s; }
#confirmModal .btn-cancel:hover { background: var(--tint); }
#confirmModal .btn-action { display: inline-flex; align-items: center; gap: 7px; padding: 9px 18px; border-radius: 12px; border: none; color: #fff; font: inherit; font-size: .875rem; font-weight: 600; cursor: pointer; transition: background .2s, transform .2s; }
#confirmModal .btn-action:hover:not(:disabled) { transform: translateY(-1px); }
#confirmModal .btn-action:disabled { opacity: .6; cursor: not-allowed; }
#confirmModal .btn-action--view    { background: var(--gradient-primary); }
#confirmModal .btn-action--view:hover { background: var(--gradient-primary-hover); }
#confirmModal .btn-action--approve { background: #15803d; }
#confirmModal .btn-action--approve:hover { background: #166534; }
#confirmModal .btn-action--reject,
#confirmModal .btn-action--delete  { background: #b91c1c; }
#confirmModal .btn-action--reject:hover,
#confirmModal .btn-action--delete:hover { background: #991b1b; }

/* ---------- Responsive ---------- */
@media (max-width: 900px) {
    .docs-page .table-card { overflow-x: auto; }
    .docs-page .table-card table { min-width: 820px; }
}
@media (max-width: 640px) {
    .docs-page .toolbar, .docs-page .filter-bar { flex-direction: column; align-items: stretch; }
    .docs-page .filter-bar select, .docs-page .create-btn { width: 100%; justify-content: center; }
    .docs-page .pagination { flex-direction: column; }
}
</style>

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
/* Keep ?page=documents (and other dashboard params) when filtering */
$keepParams = $_GET;
unset($keepParams['type'], $keepParams['p']);
?>

<div class="content docs-page">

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
                                <span><?= $done ?> / <?= $req ?> uploaded</span>
                                <div class="mini-bar"><i class="<?= $done >= $req ? 'is-full' : '' ?>" style="width: <?= $pct ?>%;"></i></div>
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
                <tbody>
                <?php if (!empty($documents)): ?>
                    <?php foreach ($documents as $d): ?>
                        <?php
                            $statusKey = strtolower((string)$d['status']);
                            $safePath  = ltrim((string)$d['file_path'], '/');
                            $uploadsRoot  = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads');
                            $absolutePath = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $safePath));
                            $linkable = $uploadsRoot && $absolutePath
                                && str_starts_with($absolutePath, $uploadsRoot . DIRECTORY_SEPARATOR)
                                && is_file($absolutePath);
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
                                <?php if ($linkable): ?>
                                    <button type="button" class="action-btn view-btn" title="View document" aria-label="View <?= h($docTitle) ?>"
                                            onclick="confirmAction('view', <?= (int)$d['id'] ?>, '<?= h($d['source']) ?>', <?= h(json_encode($href, JSON_UNESCAPED_SLASHES)) ?>)">
                                        <i class="fa fa-eye"></i>
                                    </button>
                                <?php else: ?>
                                    <button type="button" class="action-btn view-btn" title="File not found on the server" aria-label="File not found" disabled>
                                        <i class="fa fa-eye-slash"></i>
                                    </button>
                                <?php endif; ?>

                                <?php if ($canReview && $statusKey === 'pending'): ?>
                                    <button type="button" class="action-btn approve-btn" title="Approve document" aria-label="Approve <?= h($docTitle) ?>"
                                            onclick="confirmAction('approve', <?= (int)$d['id'] ?>, '<?= h($d['source']) ?>')">
                                        <i class="fa fa-check"></i>
                                    </button>
                                    <button type="button" class="action-btn reject-btn" title="Mark incomplete (send feedback)" aria-label="Mark incomplete: <?= h($docTitle) ?>"
                                            onclick="confirmAction('reject', <?= (int)$d['id'] ?>, '<?= h($d['source']) ?>')">
                                        <i class="fa fa-xmark"></i>
                                    </button>
                                <?php endif; ?>

                                <?php if ($canDelete): ?>
                                    <button type="button" class="action-btn delete-btn" title="Delete document" aria-label="Delete <?= h($docTitle) ?>"
                                            onclick="confirmAction('delete', <?= (int)$d['id'] ?>, '<?= h($d['source']) ?>')">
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

<!-- CONFIRM MODAL -->
<div id="confirmModal" class="modal-overlay" role="dialog" aria-modal="true"
     aria-labelledby="confirm-title" onclick="closeConfirmOutside(event)">
    <div class="modal-box modal-box--sm">

        <div class="modal-header">
            <h3 id="confirm-title">Confirm Action</h3>
            <button type="button" class="modal-close" onclick="closeConfirm()" aria-label="Close">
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
            <button type="button" class="btn-cancel" onclick="closeConfirm()">Cancel</button>
            <button type="button" id="confirm-btn" class="btn-action" onclick="executeAction()">
                <i id="confirm-btn-icon" style="font-size:13px"></i>
                <span id="confirm-btn-label">Confirm</span>
            </button>
        </div>

    </div>
</div>

<script>
const DOCS_CSRF = <?= json_encode($csrfToken) ?>;

let pendingAction = null;
let pendingId     = null;
let pendingSource = 'document';
let pendingHref   = null;
let isSubmitting  = false;

const ACTION_CONFIG = {
    view: {
        title:     'View Document',
        heading:   'Open this document?',
        message:   'The document will open in a new tab.',
        icon:      'ti ti-eye',
        iconColor: '#1d3f93',
        wrapClass: 'confirm-icon-wrap--view',
        btnClass:  'btn-action--view',
        btnIcon:   'ti ti-external-link',
        btnLabel:  'Open',
        endpoint:  null
    },
    approve: {
        title:     'Approve Document',
        heading:   'Approve this document?',
        message:   'This will mark the document as approved and notify the uploader.',
        icon:      'ti ti-circle-check',
        iconColor: '#15803d',
        wrapClass: 'confirm-icon-wrap--approve',
        btnClass:  'btn-action--approve',
        btnIcon:   'ti ti-check',
        btnLabel:  'Approve',
        endpoint:  './document_approve.php'
    },
    reject: {
        title:     'Mark as Incomplete',
        heading:   'Return this document to the applicant?',
        message:   'The applicant sees it as "Incomplete – please comply" together with your feedback below.',
        icon:      'ti ti-circle-x',
        iconColor: '#b91c1c',
        wrapClass: 'confirm-icon-wrap--reject',
        btnClass:  'btn-action--reject',
        btnIcon:   'ti ti-x',
        btnLabel:  'Mark incomplete',
        endpoint:  './document_reject.php'
    },
    delete: {
        title:     'Delete Document',
        heading:   'Delete this document?',
        message:   'This action is permanent and cannot be undone. The file will be removed.',
        icon:      'ti ti-trash',
        iconColor: '#b91c1c',
        wrapClass: 'confirm-icon-wrap--delete',
        btnClass:  'btn-action--delete',
        btnIcon:   'ti ti-trash',
        btnLabel:  'Delete',
        endpoint:  './document_delete.php'
    }
};

function confirmAction(action, id, source = 'document', href = null) {
    const c = ACTION_CONFIG[action];
    if (!c) return;

    pendingAction = action;
    pendingId     = id;
    pendingSource = source;
    pendingHref   = href;
    isSubmitting  = false;

    document.getElementById('confirm-title').textContent   = c.title;
    document.getElementById('confirm-heading').textContent = c.heading;
    document.getElementById('confirm-message').textContent = c.message;

    const iconEl = document.getElementById('confirm-icon');
    iconEl.className   = c.icon;
    iconEl.style.color = c.iconColor;

    document.getElementById('confirm-icon-wrap').className =
        'confirm-icon-wrap ' + c.wrapClass;

    const btn = document.getElementById('confirm-btn');
    btn.className = 'btn-action ' + c.btnClass;
    btn.disabled  = false;

    document.getElementById('confirm-btn-icon').className = c.btnIcon;
    document.getElementById('confirm-btn-label').textContent = c.btnLabel;

    const remarkWrap = document.getElementById('remark-wrap');
    remarkWrap.style.display = action === 'reject' ? '' : 'none';
    document.getElementById('remark-input').value = action === 'reject' ? 'Incomplete – please comply.' : '';

    document.getElementById('confirmModal').classList.add('open');
    (action === 'reject' ? document.getElementById('remark-input') : btn).focus();
}

function closeConfirm() {
    document.getElementById('confirmModal').classList.remove('open');
    pendingAction = null;
    pendingId     = null;
    pendingSource = 'document';
    pendingHref   = null;
    isSubmitting  = false;
}

function closeConfirmOutside(e) {
    if (e.target.id === 'confirmModal') closeConfirm();
}

document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closeConfirm();
});

function executeAction() {
    if (isSubmitting || !pendingAction || pendingId === null) return;

    const cfg = ACTION_CONFIG[pendingAction];

    /* View: no AJAX call, just open the file in a new tab */
    if (pendingAction === 'view') {
        if (pendingHref) window.open(pendingHref, '_blank', 'noopener');
        closeConfirm();
        return;
    }

    if (!cfg.endpoint) return;

    isSubmitting = true;
    const btn = document.getElementById('confirm-btn');
    const labelEl = document.getElementById('confirm-btn-label');
    const originalLabel = labelEl.textContent;
    btn.disabled = true;
    labelEl.textContent = 'Working…';

    const formData = new FormData();
    formData.append('id', pendingId);
    formData.append('csrf_token', DOCS_CSRF);
    formData.append('source', pendingSource);
    if (pendingAction === 'reject') formData.append('remark', document.getElementById('remark-input').value.trim());

    fetch(cfg.endpoint, {
        method: 'POST',
        body: formData,
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(async r => {
        const text = await r.text();
        let data;
        try { data = JSON.parse(text); }
        catch { throw new Error('Invalid server response'); }
        if (!r.ok) throw new Error(data.message || 'Request failed (' + r.status + ')');
        return data;
    })
    .then(data => {
        if (data.success) {
            location.reload();
        } else {
            alert(data.message || 'Action failed');
            btn.disabled = false;
            labelEl.textContent = originalLabel;
            isSubmitting = false;
        }
    })
    .catch(err => {
        alert(err.message || 'Server error.');
        btn.disabled = false;
        labelEl.textContent = originalLabel;
        isSubmitting = false;
    });
}

/* Debounced search → reload with ?search= */
let searchTimer;
const searchInput = document.getElementById('searchInput');
if (searchInput) {
    searchInput.addEventListener('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => {
            const url = new URL(window.location.href);
            url.searchParams.set('search', searchInput.value.trim());
            url.searchParams.delete('p');
            window.location.href = url.toString();
        }, 400);
    });
}
</script>