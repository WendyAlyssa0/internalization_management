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
<style>
/* Apply to a Program: same blue and gold look as the public website (scoped to this page) */
.apply-page{--ap-blue:#1d3f93;--ap-blue2:#2f62c9;--ap-navy:#0c1f4a;--ap-gold:#f0b429;--ap-line:#d3ddef;--ap-soft:#eef3fb}
.apply-page .page-header{position:relative;padding:22px 24px;margin-bottom:22px;border-radius:18px;color:#fff;overflow:hidden;
  background:radial-gradient(420px 220px at 90% 0%,rgba(240,180,41,.28),transparent 62%),linear-gradient(160deg,var(--ap-blue2),var(--ap-blue))}
.apply-page .page-header::after{content:'';position:absolute;right:-40px;bottom:-70px;width:200px;height:200px;border-radius:50%;border:28px solid rgba(255,255,255,.08)}
.apply-page .page-header h2{color:#fff;margin:0 0 4px;font-weight:800}
.apply-page .page-header p{color:rgba(255,255,255,.88);margin:0}
.apply-page .ap-count{display:inline-block;margin-top:10px;background:var(--ap-gold);color:var(--ap-navy);font-weight:800;font-size:.78rem;padding:4px 12px;border-radius:999px}
.apply-page .alert{border-radius:12px}
.apply-page .program-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:18px}
.apply-page .program-card{position:relative;display:flex;flex-direction:column;gap:10px;background:#fff;border:1px solid var(--ap-line);border-radius:18px;padding:20px 20px 18px 24px;overflow:hidden;
  box-shadow:0 2px 4px rgba(12,31,74,.04),0 12px 26px -18px rgba(12,31,74,.35);transition:transform .25s,box-shadow .25s,border-color .25s}
.apply-page .program-card::before{content:'';position:absolute;left:0;top:0;bottom:0;width:5px;background:linear-gradient(180deg,var(--ap-blue2),var(--ap-blue));transition:background .25s,width .25s}
.apply-page .program-card:hover{transform:translateY(-4px);border-color:#c3d0ec;box-shadow:0 22px 40px -22px rgba(12,31,74,.5)}
.apply-page .program-card:hover::before{width:7px;background:linear-gradient(180deg,var(--ap-gold),#f6cf6b)}
.apply-page .program-card-head{display:flex;flex-direction:column;gap:8px}
.apply-page .program-card-head h3{margin:0;color:var(--ap-navy);font-size:1.05rem;font-weight:800;line-height:1.3}
.apply-page .country-chip{align-self:flex-start;display:inline-flex;align-items:center;gap:6px;background:var(--ap-soft);color:var(--ap-blue);font-weight:700;font-size:.78rem;padding:4px 12px;border-radius:999px}
.apply-page .program-desc{margin:0;color:#475569;font-size:.9rem;line-height:1.55}
.apply-page .program-meta{display:flex;flex-wrap:wrap;gap:8px;margin-top:auto}
.apply-page .program-meta span{display:inline-flex;align-items:center;gap:6px;font-size:.78rem;font-weight:600;color:#475569;background:#f7f9fc;border:1px solid var(--ap-line);padding:4px 10px;border-radius:999px}
.apply-page .program-meta .ap-deadline{background:#fff8e6;border-color:#f6dd9f;color:#7a5200}
.apply-page .program-meta .ap-deadline.is-urgent{background:#fff1f2;border-color:#fecdd3;color:#be123c}
.apply-page .program-card-actions{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding-top:12px;border-top:1px dashed var(--ap-line)}
.apply-page .program-card-actions form{margin:0}
.apply-page .btn-primary{position:relative;overflow:hidden;display:inline-flex;align-items:center;gap:6px;border:none;cursor:pointer;color:#fff;font-weight:700;text-decoration:none;
  padding:9px 18px;border-radius:999px;background:linear-gradient(180deg,var(--ap-blue2),var(--ap-blue));border-bottom:3px solid var(--ap-gold);box-shadow:0 10px 20px -10px rgba(29,63,147,.7)}
.apply-page .btn-primary:hover{background:linear-gradient(180deg,#2755b5,#17306b)}
.apply-page .btn-primary::after{content:'';position:absolute;top:0;bottom:0;left:-60%;width:40%;transform:skewX(-20deg);
  background:linear-gradient(90deg,transparent,rgba(255,255,255,.45),transparent);transition:left .6s ease;pointer-events:none}
.apply-page .btn-primary:hover::after{left:120%}
.apply-page .btn-secondary{display:inline-flex;align-items:center;padding:8px 16px;border-radius:999px;border:1.5px dashed #b9c6df;color:var(--ap-blue);font-weight:700;text-decoration:none;background:#fff}
.apply-page .btn-secondary:hover{background:var(--ap-blue);border-style:solid;border-color:var(--ap-blue);color:#fff}
.apply-page .btn-primary,.apply-page .btn-secondary{font-size:.88rem;line-height:1.2}
.apply-page .badge-success{display:inline-flex;align-items:center;gap:6px;background:#ecfdf5;color:#047857;font-weight:700;font-size:.8rem;padding:6px 12px;border-radius:999px}
.apply-page .ap-empty{text-align:center;padding:40px 20px;border:2px dashed var(--ap-line);border-radius:18px;background:#f7f9fc;color:#475569}
.apply-page .ap-empty i{display:block;font-size:2rem;color:var(--ap-blue);margin-bottom:10px}
@media (prefers-reduced-motion:reduce){.apply-page .program-card{transition:none}.apply-page .program-card:hover{transform:none}}
/* Clean look, same as the home page: white header, one card style, solid buttons */
.apply-page .page-header{background:#fff;color:#0c1f4a;border:1px solid #e3e9f3;box-shadow:none}
.apply-page .page-header::after{content:none}
.apply-page .page-header h2{color:#0c1f4a}.apply-page .page-header p{color:#64748b}
.apply-page .ap-count{background:#eef3fb;color:#1d3f93}
.apply-page .program-card{border-color:#e3e9f3;box-shadow:0 1px 2px rgba(12,31,74,.04),0 8px 24px -20px rgba(12,31,74,.25);padding-left:20px}
.apply-page .program-card::before{content:none}
.apply-page .program-card:hover{transform:none;border-color:#c3d0ec}
.apply-page .btn-primary{background:#1d3f93;border-bottom:0;box-shadow:none;border-radius:10px}
.apply-page .btn-primary:hover{background:#2f62c9}.apply-page .btn-primary::after{content:none}
.apply-page .btn-primary i{color:#f6cf6b}
.apply-page .btn-secondary{border-style:solid;border-color:#c3d0ec;border-radius:10px}
.apply-page .program-card-actions{border-top-style:solid;border-top-color:#edf1f7}
.apply-page .ap-empty{border:1px dashed #c3d0ec}
</style>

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