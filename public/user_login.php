<?php
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/registration.php'; // Allow Applicant Registration toggle
require_once __DIR__ . '/../config/email_verification.php'; // Require Email Verification toggle
require_once __DIR__ . '/../config/account_help.php'; // "Need help?" line

$pdo = db();

/* ------------------------------------------------------------------
 * ROUTING
 * ------------------------------------------------------------------ */
// Programs are listed on the public website; old ?page=browse links go there.
if (($_GET['page'] ?? '') === 'browse') {
    header('Location: website.php#programs');
    exit;
}
$allowedPages = ['login', 'browse'];
$page = $_GET['page'] ?? 'login';
if (!in_array($page, $allowedPages, true)) {
    $page = 'login';
}

function e($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/* ==================================================================
 * STATE VARIABLES
 * ================================================================== */
$login_error    = '';
$login_notice   = '';
$login_unverified = '';   // email of an account that still has to confirm its address
$login_username = $_COOKIE['remember_user'] ?? '';
$login_remember = !empty($_COOKIE['remember_user']);

/* ==================================================================
 * POST HANDLING (LOGIN ONLY) — USER PORTAL ONLY
 * ================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $page === 'login' && ($_POST['action'] ?? '') === 'resend_verification') {
    /* "Send a new link" for an account that has not confirmed its email yet.
       The answer is the same whether or not the address has such an account. */
    $resendEmail = trim((string)($_POST['email'] ?? ''));
    if (filter_var($resendEmail, FILTER_VALIDATE_EMAIL)) {
        ev_resend($pdo, $resendEmail);
    }
    $login_username = $resendEmail;
    $login_notice = 'If that account is waiting for confirmation, a new link is on its way. Check your inbox and spam folder; the link works for ' . EV_LINK_HOURS . ' hours.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $page === 'login') {

    $login_username = trim($_POST['username'] ?? '');
    $password       = $_POST['password'] ?? '';
    $login_remember = isset($_POST['remember']);

    if ($login_username === '' || $password === '') {
        $login_error = 'Please enter your email and password.';
    } else {
        // Applicants may sign in with their login email or the other email on their account
        // (PSU institutional or personal); the login email wins if both match different accounts.
        $stmt = $pdo->prepare("
            SELECT id, first_name, email, user_role, password_hash
            FROM users
            WHERE email = :username OR alternate_email = :username2
            ORDER BY (email = :username3) DESC
            LIMIT 1
        ");
        $stmt->execute([':username' => $login_username, ':username2' => $login_username, ':username3' => $login_username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user || !password_verify($password, $user['password_hash'])) {
            $login_error = 'Invalid email or password. Please try again.';
        } else {
            $role = strtolower(trim($user['user_role'] ?? ''));

            if (in_array($role, [
                'admin', 'super admin', 'campus coordinator', 'ovplia staff', 'approving official', 'bor secretary'
            ], true)) {
                $login_error = 'Invalid email or password. Please try again.';
            } elseif (in_array($role, ['applicant', 'student', 'faculty', 'user', 'ap'], true) && ev_login_blocked($pdo, $user)) {
                // Admin > General Settings > Require Email Verification
                $login_error = 'Please confirm your email address first. Open the link we sent to ' . $user['email'] . ' when you registered.';
                $login_unverified = (string)$user['email'];
            } elseif (in_array($role, ['applicant', 'student', 'faculty', 'user', 'ap'], true)) {

                session_regenerate_id(true);
                $_SESSION['user_id']    = $user['id'];
                $_SESSION['username']   = $user['email'];
                $_SESSION['first_name'] = $user['first_name'];
                $_SESSION['user_role']  = $user['user_role'];

                $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

                if ($login_remember) {
                    setcookie('remember_user', $login_username, [
                        'expires'  => time() + 60 * 60 * 24 * 30,
                        'path'     => '/',
                        'secure'   => $isHttps,
                        'httponly' => true,
                        'samesite' => 'Lax',
                    ]);
                } else {
                    setcookie('remember_user', '', [
                        'expires'  => time() - 3600,
                        'path'     => '/',
                    ]);
                }

                header('Location: ../user/home.php');
                exit();
            } else {
                $login_error = 'Your account does not have access to this portal.';
            }
        }
    }
}

/* ==================================================================
 * BROWSE DATA
 * ================================================================== */
$programs = [];
$loadError = null;
$typeCounts = ['exchange' => 0, 'internship' => 0, 'research' => 0, 'training' => 0];
$countrySet = [];
$totalPrograms = 0;
$totalCountries = 0;

if ($page === 'browse') {
    try {
        $stmt = $pdo->prepare("
            SELECT p.id, p.program_name, p.program_type, p.program_types, p.description, p.start_date, p.end_date,
                   p.application_start_date, p.application_end_date, p.eligible_participant_types,
                   p.eligible_account_type, p.status, p.partner_id, p.country_id, c.country_name, pr.institution_name
            FROM programs p
            LEFT JOIN countries c ON p.country_id = c.id
            LEFT JOIN partners pr ON p.partner_id = pr.id
            WHERE p.status = 'Active'
              AND COALESCE(p.mobility_direction, 'outbound') = 'outbound'
              AND (p.application_start_date IS NULL OR p.application_start_date <= CURDATE())
              AND (p.application_end_date IS NULL OR p.application_end_date >= CURDATE())
              AND (
                    (JSON_VALID(p.eligible_participant_types) = 1 AND JSON_CONTAINS(p.eligible_participant_types, '\"student\"'))
                    OR (JSON_VALID(p.eligible_participant_types) = 0 AND LOWER(p.eligible_account_type) IN ('student', 'both'))
                    OR p.eligible_participant_types IS NULL
              )
            ORDER BY p.id DESC
        ");
        $stmt->execute();
        $programs = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $ex) {
        error_log('index.php (browse) query failed: ' . $ex->getMessage());
        $loadError = 'We ran into a problem loading programs. Please try again shortly.';
    }

    foreach ($programs as $p) {
        $t = strtolower($p['program_type'] ?? '');
        if (isset($typeCounts[$t])) $typeCounts[$t]++;
        if (!empty($p['country_name'])) $countrySet[$p['country_name']] = true;
    }
    $totalPrograms = count($programs);
    $totalCountries = count($countrySet);
}

$pageTitles = [
    'login'    => 'Log in — PSU Internationalization',
    'browse'   => 'PSU Internationalization — Student Programs Portal',
];
$pageTitle = $pageTitles[$page];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle) ?></title>

    <?php if ($page === 'login'): ?>
        <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@500;600;700;800&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../asset/css/public/user_login.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/public/user_login.css') ?>">
    <?php else: ?>
        <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@500;600;700;800&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
        <link rel="stylesheet" href="../asset/css/website.css">
    <?php endif; ?>
    <link rel="stylesheet" href="../asset/css/responsive.css">
    <link rel="stylesheet" href="../asset/css/public/account.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/public/account.css') ?>">
    <?php if ($page === 'login'): ?>
    <link rel="stylesheet" href="../asset/css/public/account_globe.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/public/account_globe.css') ?>">
    <?php endif; ?>
</head>

<body<?= $page === 'login' ? ' class="account has-globe"' : '' ?>>

<?php if ($page === 'login'): ?>

    <!-- Cinematic Airplane Loading Overlay -->
    <div class="loading-overlay" id="loadingOverlay">
        <div class="flight-container">
            <div class="flight-path"></div>
            <div class="light-trail"></div>
            <svg class="airplane" viewBox="0 0 24 24" fill="currentColor" xmlns="http://www.w3.org/2000/svg">
                <path d="M21.989 2.011C21.989 2.011 17.959 1.441 14.109 1.611C10.259 1.781 3.12 6.44 2.989 7.33C2.859 8.22 8.239 8.33 8.239 8.33C8.239 8.33 8.869 11.86 10.349 13.85C11.829 15.84 15.369 16.42 15.369 16.42C15.369 16.42 15.499 21.69 16.369 21.55C17.239 21.41 21.839 14.29 22.009 10.49C22.179 6.69 21.989 2.011 21.989 2.011Z" />
            </svg>
        </div>
        <div class="loading-text">Welcome back!</div>
        <div class="loading-subtext">Loading your dashboard...</div>

        <div class="progress-bar-container">
            <div class="progress-bar-fill" id="progressBarFill"></div>
        </div>
    </div>

    <canvas id="globeBg" aria-hidden="true"></canvas>

    <a class="skip-link" href="#username">Skip to login</a>
    <div class="page">
        <!-- LOGO -->
        <header class="hero">
            <div class="hero-top">
                <a href="website.php" class="brand">
                    <span class="brand-logo"><img src="../asset/img/psu_logo.png" alt="PSU logo" onerror="this.parentNode.classList.add('nologo')"><b>PSU</b></span>
                    <div class="divider-line"></div>
                    PSU Internationalization
                </a>
            </div>
        </header>

        <!-- FORM SIDE -->
        <main class="form-side">
            <div class="login-card">
                <div class="login-header">
                    <h1>Welcome back</h1>
                    <p>Log in with the email you used to register.</p>
                </div>

                <?php if ($login_error): ?>
                    <div class="alert-error" role="alert">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                        <div><?= e($login_error) ?></div>
                    </div>
                    <?php if ($login_unverified !== ''): ?>
                    <form method="POST" action="?page=login" class="verify-resend">
                        <input type="hidden" name="action" value="resend_verification">
                        <input type="hidden" name="email" value="<?= e($login_unverified) ?>">
                        <span>Didn't get the email, or the link expired?</span>
                        <button type="submit">Send a new link</button>
                    </form>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($login_notice !== ''): ?>
                    <div class="alert-notice" role="status"><?= e($login_notice) ?></div>
                <?php endif; ?>

                <form method="POST" action="?page=login" id="loginForm">
                    <div class="form-group">
                        <label class="form-label" for="username">Email <span class="req" aria-hidden="true">*</span></label>
                        <div class="input-wrap">
                            <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M22 7l-10 6L2 7"/></svg>
                            <input class="form-input" type="email" name="username" id="username"
                                placeholder="Your PSU or personal email"
                                value="<?= e($login_username) ?>"
                                required autocomplete="username" autofocus autocapitalize="off" spellcheck="false" inputmode="email">
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="password">Password <span class="req" aria-hidden="true">*</span></label>
                        <div class="input-wrap">
                            <svg class="lead-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                            <input class="form-input" type="password" name="password" id="password"
                                placeholder="Enter your password"
                                required autocomplete="current-password" style="padding-right:48px;">
                            <button type="button" class="toggle-pw" onclick="togglePw()" aria-label="Show or hide password" aria-pressed="false">
                                <svg id="eye-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                            </button>
                        </div>
                        <div class="caps-hint" id="capsHint" hidden>
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M12 19V5M5 12l7-7 7 7"/></svg>
                            Caps Lock is on
                        </div>
                    </div>

                    <div class="form-options">
                        <label>
                            <input type="checkbox" name="remember" <?= $login_remember ? 'checked' : '' ?>>
                            Remember me
                        </label>
                        <a href="user_forgot_pass.php">Forgot password?</a>
                    </div>

                    <p class="req-note"><span class="req">*</span> means you must fill it in.</p>
                    <button type="submit" class="btn-submit" id="submitBtn">
                        <span>Log in</span>
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                    </button>
                </form>

                <div class="divider">New here?</div>

                <?php if (!registration_open()): ?>
                <p class="login-reg-closed" role="status"><?= htmlspecialchars(registration_closed_message(), ENT_QUOTES, 'UTF-8') ?></p>
                <?php else: ?>
                <a href="register.php" class="btn-register">
                    Create an account
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </a>
                <?php endif; ?>

                <?= account_help_html() ?>
                <div class="login-footer">
                    By logging in, you agree to our <a href="#">Terms of Service</a> and <a href="#">Privacy Policy</a>.
                    <div class="card-links"><a class="back-link" href="website.php"><span aria-hidden="true">&larr;</span> Back to programs</a></div>
                </div>
            </div>
            <p class="account-foot">&copy; <?= date('Y') ?> Pangasinan State University &middot; Internationalization Office</p>
        </main>
    </div>

<script>
window.USER_LOGIN_DATA = {
    loginFailed: <?= $login_error ? 'true' : 'false' ?>,
};
</script>
<script src="../asset/js/public/account.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/public/account.js') ?>"></script>
<script src="../asset/js/public/user_login.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/public/user_login.js') ?>"></script>
<script src="../asset/js/public/globe.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/public/globe.js') ?>"></script>

<?php elseif ($page === 'browse'): ?>

    <!-- ============================== BROWSE PROGRAMS ============================== -->
    <nav>
      <div class="nav-logo">PSU <span>Internationalization</span></div>
      <ul class="nav-links">
        <li><a href="?page=browse">Browse Programs</a></li>
        <li><a href="partner_ins.php">Partner Institutions</a></li>
        <li><a href="how_it_works.php">How It Works</a></li>
        <?php if (registration_open()): ?><li><a href="register.php" class="nav-cta">Register Now</a></li><?php endif; ?>
      </ul>
    </nav>

    <section class="hero">
      <div class="hero-inner">
        <div class="hero-eyebrow">Student Mobility &amp; Internship Portal</div>
        <h1>Find your next program, <em>abroad</em>.</h1>
        <p>Discover internships, exchange programs, and research opportunities from partner institutions around the world — open to PSU students.</p>
        <div class="search-bar">
          <input type="text" placeholder="Search by program name, country, or field…" id="searchInput"/>
          <select id="typeFilter">
            <option value="">All Types</option>
            <option value="exchange">Exchange</option>
            <option value="internship">Internship</option>
            <option value="research">Research</option>
            <option value="training">Training</option>
          </select>
          <button onclick="applySearch()">Search Programs</button>
        </div>
        <div class="stats-strip">
          <div class="stat"><strong><?= $totalPrograms ?></strong> Active Programs</div>
          <div class="stat"><strong><?= $totalCountries ?></strong> Partner Countries</div>
          <div class="stat"><strong>130+</strong> Students Placed</div>
        </div>
      </div>
    </section>

    <div class="page-body">
      <aside class="sidebar">
        <div class="filter-card">
          <h3>Program Type</h3>
          <div class="filter-group">
            <label><input type="checkbox" data-filter="type" value="exchange" onchange="filterCards()"> Student Exchange <span class="badge-count"><?= $typeCounts['exchange'] ?></span></label>
            <label><input type="checkbox" data-filter="type" value="internship" onchange="filterCards()"> Internship <span class="badge-count"><?= $typeCounts['internship'] ?></span></label>
            <label><input type="checkbox" data-filter="type" value="research" onchange="filterCards()"> Research <span class="badge-count"><?= $typeCounts['research'] ?></span></label>
            <label><input type="checkbox" data-filter="type" value="training" onchange="filterCards()"> Training <span class="badge-count"><?= $typeCounts['training'] ?></span></label>
          </div>
        </div>

        <div class="filter-card">
          <h3>Country / Region</h3>
          <select id="countryFilter" onchange="filterCards()">
            <option value="">All Countries</option>
            <?php foreach (array_keys($countrySet) as $countryName): ?>
              <option><?= e($countryName) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="filter-card">
          <h3>Duration</h3>
          <div class="filter-group">
            <label><input type="checkbox" onchange="filterCards()"> 1 – 3 months</label>
            <label><input type="checkbox" onchange="filterCards()"> 4 – 6 months</label>
            <label><input type="checkbox" onchange="filterCards()"> 1 semester</label>
            <label><input type="checkbox" onchange="filterCards()"> 1 academic year</label>
          </div>
        </div>

        <div class="filter-card">
          <h3>Funding</h3>
          <div class="filter-group">
            <label><input type="checkbox" data-filter="funding" value="full scholarship" onchange="filterCards()"> With Scholarship</label>
            <label><input type="checkbox" data-filter="funding" value="partial" onchange="filterCards()"> Partially Funded</label>
            <label><input type="checkbox" data-filter="funding" value="self-funded" onchange="filterCards()"> Self-funded</label>
          </div>
        </div>

        <button class="clear-btn" onclick="clearFilters()">Clear all filters</button>
      </aside>

      <main>
        <div class="listings-header">
          <div>
            <h2>Available Programs</h2>
            <span id="resultCount">Showing <?= $totalPrograms ?> of <?= $totalPrograms ?> programs</span>
          </div>
          <select class="sort-select" id="sortSelect">
            <option value="deadline">Sort: Deadline (Soonest)</option>
            <option value="slots">Sort: Most Slots</option>
            <option value="az">Sort: A → Z</option>
          </select>
        </div>

        <?php if ($loadError): ?>
          <div class="programs-empty"><p><?= e($loadError) ?></p></div>
        <?php elseif ($totalPrograms === 0): ?>
          <div class="programs-empty"><p>No programs are available right now. Please check back soon.</p></div>
        <?php else: ?>
          <div id="programList"></div>
          <div class="pagination" id="paginationBar"></div>
        <?php endif; ?>
      </main>
    </div>

    <div class="modal-overlay" id="modalOverlay" onclick="closeModal(event)">
      <div class="modal" id="modalBox">
        <div class="modal-header">
          <div class="modal-logo" id="modalLogo"></div>
          <div>
            <div class="modal-title" id="modalTitle"></div>
            <div class="modal-institution" id="modalInstitution"></div>
            <div class="card-tags" id="modalTags"></div>
          </div>
          <button class="modal-close" onclick="closeModalDirect()" aria-label="Close">✕</button>
        </div>
        <div class="modal-body">
          <div class="modal-section">
            <h4>About this Program</h4>
            <p id="modalDesc"></p>
          </div>
          <div class="modal-section">
            <h4>Program Details</h4>
            <div class="modal-meta" id="modalMeta"></div>
          </div>
          <div class="modal-section">
            <h4>Requirements</h4>
            <ul class="requirements-list" id="modalReqs"></ul>
          </div>
          <a href="#" id="applyLink" class="apply-btn">Apply for this Program</a>
        </div>
      </div>
    </div>

    <footer>
      <strong>PSU Internationalization Management System</strong><br/>
      Pangasinan State University · Office of International Affairs · <a href="#" style="color:rgba(255,255,255,.55)">Contact Us</a>
    </footer>

    <?php if (!$loadError && $totalPrograms > 0): ?>
    <script>
    window.USER_LOGIN_PROGRAMS_DATA = {
        rawPrograms: <?= json_encode($programs, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    };
    </script>
    <script src="../asset/js/public/user_login_programs.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/public/user_login_programs.js') ?>"></script>
    <?php endif; ?>

<?php endif; ?>

</body>
</html>