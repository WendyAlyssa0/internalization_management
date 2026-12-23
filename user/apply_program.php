<?php
/**
 * Application handler — processes "Start Application" / "Apply" form submissions.
 * Included from home.php (or routed via ?page=apply_program).
 */

if (!isset($pdo, $userId) || !($pdo instanceof PDO)) {
    header('Location: dashboard.php?page=available_programs');
    exit;
}
require_once __DIR__ . '/../config/program_eligibility.php';

/* =========================================================
   CONFIGURE THESE IF YOUR SCHEMA DIFFERS
   ========================================================= */
$APP_USER_COL = 'applicant_id';

if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
/* Guarded: another page may already declare these names ("Cannot redeclare" stops the page) */
if (!function_exists('csrf_ok')) {
function csrf_ok(): bool {
    return isset($_POST['csrf_token'], $_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token']);
}
}

/** 'YYYY-MM-DD' (or datetime) -> 'YYYY-MM-DD', or '' when empty/invalid. */
if (!function_exists('apDay')) {
function apDay($value): string {
    $value = trim((string)$value);
    if ($value === '' || strpos($value, '0000-00-00') === 0) return '';
    $ts = strtotime($value);
    return $ts ? date('Y-m-d', $ts) : '';
}
}
if (!function_exists('apNice')) {
function apNice(string $day): string {
    return $day !== '' ? date('M d, Y', strtotime($day)) : '';
}
}

/**
 * Why this program cannot take an application today, or '' when it can.
 * Checks the program status and the APPLICATION window (application_start_date /
 * application_end_date). The program's own start/end dates are only used when no
 * application window was set.
 */
if (!function_exists('apDateProblem')) {
function apDateProblem(array $p, string $today): string {
    if (!in_array((string)($p['status'] ?? ''), ['Active', 'Upcoming'], true)) {
        return 'This program is not currently accepting applications.';
    }
    $appStart = apDay($p['application_start_date'] ?? '');
    $appEnd   = apDay($p['application_end_date'] ?? '');
    $progStart = apDay($p['start_date'] ?? '');
    $progEnd   = apDay($p['end_date'] ?? '');

    if ($progEnd !== '' && $today > $progEnd) {
        return 'This program ended on ' . apNice($progEnd) . '.';
    }
    if ($appStart !== '' && $appEnd !== '' && $appEnd < $appStart) {
        return 'The application period for this program is set incorrectly. Please contact the Internationalization Office.';
    }
    if ($appStart !== '' && $today < $appStart) {
        return 'Applications for this program open on ' . apNice($appStart) . '.';
    }
    if ($appEnd !== '' && $today > $appEnd) {
        return 'Applications for this program closed on ' . apNice($appEnd) . '.';
    }
    if ($appEnd === '') {
        // No application deadline set: stop applications once the program itself has started.
        if ($progStart !== '' && $today >= $progStart) {
            return 'This program already started on ' . apNice($progStart) . ', so applications are closed.';
        }
    }
    return '';
}
}

$today     = date('Y-m-d');
$programId = (int)($_POST['program_id'] ?? $_GET['program_id'] ?? 0);
$action    = (string)($_POST['action'] ?? $_GET['action'] ?? 'start');

$flash = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        $flash = ['type' => 'error', 'msg' => 'Session expired. Please try again.'];
    } elseif ($programId <= 0) {
        $flash = ['type' => 'error', 'msg' => 'Invalid program selected.'];
    } else {
        // 1. Does the program exist? (no eligibility or date filters yet, so the message can say why)
        $stmt = $pdo->prepare("
            SELECT p.id, p.program_name, p.status, p.start_date, p.end_date,
                   p.application_start_date, p.application_end_date, p.mobility_direction
            FROM programs p
            WHERE p.id = ?
            LIMIT 1
        ");
        $stmt->execute([$programId]);
        $program = $stmt->fetch(PDO::FETCH_ASSOC);

        $problem = '';
        if (!$program) {
            $problem = 'Program not found.';
        } elseif (strtolower(trim((string)($program['mobility_direction'] ?? 'outbound'))) === 'inbound') {
            $problem = 'This program is for incoming participants and is handled by the office.';
        } else {
            // 2. Status and application dates
            $problem = apDateProblem($program, $today);
        }

        // 3. Is this applicant eligible (campus, degree program, participant type) and is the window open?
        if ($problem === '' && $action !== 'cancel') {
            $stmt = $pdo->prepare("
                SELECT p.id
                FROM programs p
                INNER JOIN users applicant ON applicant.id = ?
                LEFT JOIN degree_programs degree
                    ON degree.campus_id = applicant.campus_id
                   AND degree.program_name = applicant.program
                WHERE p.id = ?
                  AND " . programApplicationWindowSql() . "
                  AND " . programEligibilitySql() . "
                LIMIT 1
            ");
            $stmt->execute([$userId, $programId]);
            if (!$stmt->fetchColumn()) {
                $problem = 'This program is not open to your account. Check that your campus, degree program and role (student, faculty or non-teaching) in your profile match the program.';
            }
        }

        if ($problem !== '' && $action !== 'cancel') {
            $flash = ['type' => 'error', 'msg' => $problem];
        } elseif (!$program) {
            $flash = ['type' => 'error', 'msg' => 'Program not found.'];
        } else {
            $stmt = $pdo->prepare("SELECT id, status FROM applications WHERE {$APP_USER_COL} = ? AND program_id = ? LIMIT 1");
            $stmt->execute([$userId, $programId]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($action === 'cancel') {
                if ($existing && $existing['status'] === 'draft') {
                    $del = $pdo->prepare("DELETE FROM applications WHERE id = ? AND {$APP_USER_COL} = ? AND status = 'draft'");
                    $del->execute([$existing['id'], $userId]);
                    $_SESSION['apply_flash'] = ['type' => 'success', 'msg' => 'Draft application cancelled.'];
                } else {
                    $_SESSION['apply_flash'] = ['type' => 'error', 'msg' => 'Only draft applications can be cancelled.'];
                }
                header('Location: ?page=my_applications');
                exit;
            }

            if ($existing) {
                if ($existing['status'] === 'draft') {
                    header('Location: ?page=apply&program_id=' . $programId);
                    exit;
                }
                $_SESSION['apply_flash'] = ['type' => 'error', 'msg' => 'You have already applied to this program.'];
                header('Location: ?page=my_application_detail&id=' . (int)$existing['id']);
                exit;
            }

            /* Applications are made on the full pre-registration form (apply.php): term, school year,
               statement of purpose, required materials and the slot check. Inserting a bare
               'submitted' row here skipped all of that, so "Apply now" opens the form instead. */
            header('Location: ?page=apply&program_id=' . $programId);
            exit;
        }
    }
}

$stmt = $pdo->prepare("
    SELECT p.id, p.program_name, p.description, p.start_date, p.end_date, p.status,
           p.application_start_date, p.application_end_date,
           country.country_name,
           EXISTS (SELECT 1 FROM applications a WHERE a.{$APP_USER_COL} = ? AND a.program_id = p.id) AS already_applied
    FROM programs p
    INNER JOIN users applicant ON applicant.id = ?
    LEFT JOIN degree_programs degree
        ON degree.campus_id = applicant.campus_id
       AND degree.program_name = applicant.program
    LEFT JOIN countries country ON country.id = p.country_id
    WHERE p.status IN ('Active', 'Upcoming')
      AND " . programApplicationWindowSql() . "
      AND " . programEligibilitySql() . "
    ORDER BY p.start_date, p.program_name
");
$stmt->execute([$userId, $userId]);
$programs = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (!empty($_SESSION['apply_flash'])) {
    $flash = $_SESSION['apply_flash'];
    unset($_SESSION['apply_flash']);
}
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>

<link rel="stylesheet" href="../asset/css/upload_docs.css">
<link rel="stylesheet" href="../asset/css/user/apply_program.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/user/apply_program.css') ?>">

<div class="content-card apply-page">
    <div class="page-header">
        <div>
            <h2>Apply to a Program</h2>
            <p>Choose a program below to start your application.</p>
            <?php if (!empty($programs)): ?>
                <span class="ap-count"><?= count($programs) ?> program<?= count($programs) === 1 ? '' : 's' ?> open to you</span>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($flash): ?>
        <div class="alert alert-<?= $h($flash['type']) ?>">
            <i class="fa-solid <?= $flash['type'] === 'success' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"></i>
            <?= $h($flash['msg']) ?>
        </div>
    <?php endif; ?>

    <?php if (empty($programs)): ?>
        <div class="ap-empty">
            <i class="fa-regular fa-calendar"></i>
            No programs are open for application right now. New calls are posted under Announcements.
        </div>
    <?php else: ?>
        <div class="program-grid">
            <?php foreach ($programs as $p):
                $pStart   = apDay($p['start_date'] ?? '');
                $pEnd     = apDay($p['end_date'] ?? '');
                $appEnd   = apDay($p['application_end_date'] ?? '');
                $daysLeft = $appEnd !== '' ? (int)floor((strtotime($appEnd) - strtotime($today)) / 86400) : null;
                $canApply = apDateProblem($p, $today) === '';
            ?>
            <div class="program-card">
                <div class="program-card-head">
                    <h3><?= $h($p['program_name']) ?></h3>
                    <?php if (!empty($p['country_name'])): ?>
                        <span class="country-chip"><i class="fa-solid fa-location-dot"></i> <?= $h($p['country_name']) ?></span>
                    <?php endif; ?>
                </div>
                <p class="program-desc"><?= $h(mb_strimwidth((string)($p['description'] ?? ''), 0, 160, '…')) ?></p>
                <div class="program-meta">
                    <?php if ($pStart !== '' && $pEnd !== ''): ?>
                        <span><i class="fa-regular fa-calendar"></i> <?= $h(apNice($pStart)) ?> – <?= $h(apNice($pEnd)) ?></span>
                    <?php endif; ?>
                    <?php if ($appEnd !== ''): ?>
                        <span class="ap-deadline<?= $daysLeft !== null && $daysLeft <= 7 ? ' is-urgent' : '' ?>">
                            <i class="fa-regular fa-clock"></i>
                            Apply by <?= $h(apNice($appEnd)) ?><?php if ($daysLeft !== null): ?> · <?= $daysLeft === 0 ? 'last day' : $daysLeft . ' day' . ($daysLeft === 1 ? '' : 's') . ' left' ?><?php endif; ?>
                        </span>
                    <?php endif; ?>
                </div>
                <div class="program-card-actions">
                    <?php if ($p['already_applied']): ?>
                        <span class="badge-success"><i class="fa-solid fa-circle-check"></i> Already applied</span>
                        <a class="btn-secondary" href="?page=my_applications">View status</a>
                    <?php else: ?>
                        <a class="btn-secondary" href="?page=program_detail&id=<?= (int)$p['id'] ?>">View details</a>
                        <?php if ($canApply): ?>
                        <form method="POST" style="display:inline">
                            <input type="hidden" name="csrf_token" value="<?= $h($_SESSION['csrf_token']) ?>">
                            <input type="hidden" name="program_id" value="<?= (int)$p['id'] ?>">
                            <input type="hidden" name="action" value="start">
                            <button type="submit" class="btn-primary">Apply now <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></button>
                        </form>
                        <?php else: ?>
                        <span class="badge-success" style="background:#fff8e6;color:#7a5200"><?= $h(apDateProblem($p, $today)) ?></span>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>