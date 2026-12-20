<?php
require_once __DIR__ . '/../config/program_info.php';

if (!isset($pdo, $userId, $user) || !($pdo instanceof PDO)) {
    header('Location: dashboard.php?page=available_programs');
    exit;
}

$message = '';
$msgType = '';

/* Fetch available programs for the grid */
try {
    $stmt = $pdo->prepare("
        SELECT
            p.*,
            country.country_name,
            EXISTS(
                SELECT 1
                FROM applications a
                WHERE a.applicant_id = ? AND a.program_id = p.id
            ) AS already_applied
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

    // Card facts: type, eligible groups, slots.
    $today = date('Y-m-d');
    $apDay = static function ($v): string {
        $v = trim((string)$v);
        if ($v === '' || strpos($v, '0000-00-00') === 0) return '';
        $ts = strtotime($v);
        return $ts ? date('Y-m-d', $ts) : '';
    };
    foreach ($programs as &$prog) {
        $prog['types']  = programTypeList($prog);
        $prog['groups'] = programParticipantGroups($prog);
        $prog['slots_info'] = programSlots($pdo, $prog);

        /* Application dates: same rules as the Apply page and the application form */
        $pStart = $apDay($prog['start_date'] ?? '');
        $pEnd   = $apDay($prog['end_date'] ?? '');
        $aStart = $apDay($prog['application_start_date'] ?? '');
        $aEnd   = $apDay($prog['application_end_date'] ?? '');
        $nice   = static fn(string $d): string => date('M d, Y', strtotime($d));
        $closed = '';
        if ($pEnd !== '' && $today > $pEnd)                  $closed = 'Ended ' . $nice($pEnd);
        elseif ($aStart !== '' && $today < $aStart)          $closed = 'Opens ' . $nice($aStart);
        elseif ($aEnd !== '' && $today > $aEnd)              $closed = 'Closed ' . $nice($aEnd);
        elseif ($aEnd === '' && $pStart !== '' && $today >= $pStart) $closed = 'Already started';
        $prog['closed_reason'] = $closed;
        $prog['apply_end']     = $aEnd;
        $prog['days_left']     = $aEnd !== '' ? (int)floor((strtotime($aEnd) - strtotime($today)) / 86400) : null;
    }
    unset($prog);

    /* Open programs first (soonest deadline first), then applied, full and closed */
    $rank = static function (array $p): int {
        if (!empty($p['already_applied'])) return 1;
        if ($p['closed_reason'] !== '')     return 3;
        if ($p['slots_info'] !== null && $p['slots_info']['left'] <= 0) return 2;
        return 0;
    };
    usort($programs, static fn($a, $b) => [$rank($a), $a['apply_end'] === '' ? 1 : 0, $a['apply_end'], (string)$a['start_date'], (string)$a['program_name']]
                                        <=> [$rank($b), $b['apply_end'] === '' ? 1 : 0, $b['apply_end'], (string)$b['start_date'], (string)$b['program_name']]);
    $openForYou = count(array_filter($programs, static fn($p) => $rank($p) === 0));

} catch (PDOException $e) {
    error_log('Error loading programs: ' . $e->getMessage());
    $programs = [];
    $message = 'Unable to load programs right now. Please try again later.';
    $msgType = 'error';
}
$openForYou = $openForYou ?? 0;

/* Programs are matched to the profile (campus, degree program, participant type). Without these,
   the list comes back empty and "No programs available" was misleading. */
$apType = strtolower(trim((string)($user['account_type'] ?? '')));
$apNonTeaching = in_array($apType, ['non-teaching', 'non_teaching', 'nonteaching', 'staff'], true);
$profileGaps = [];
if ((int)($user['campus_id'] ?? 0) <= 0)                            $profileGaps[] = 'PSU campus';
if (!$apNonTeaching && trim((string)($user['program'] ?? '')) === '') $profileGaps[] = 'degree program';
if ($apType === '')                                                  $profileGaps[] = 'participant type';
?>

<!-- UI: stylesheet for this page (path is relative to user/dashboard.php) -->
<link rel="stylesheet" href="../asset/css/available_programs_ui.css">
<?php /* Look for this page, loaded after available_programs_ui.css and scoped to .ap-page and
         #programModal so it wins over that file and touches nothing else.
         Colours follow the sign-in page, sidebar and home dashboard:
         navy #0c1f4a to PSU blue #1d3f93, gold #f0b429. */ ?>
<style>
.content-card.ap-page, #programModal {
    --ap-navy: #0c1f4a; --ap-mid: #12296b; --ap-blue: #1d3f93;
    --ap-gold: #f0b429; --ap-gold-light: #f6cf6b; --ap-gold-deep: #b98512;
    --ap-tint: #f3f6fc; --ap-line: var(--border-light, #e2e8f0); --ap-muted: var(--text-muted, #475569);
    --ap-shadow: 0 1px 2px rgba(12, 31, 74, .05), 0 14px 32px -20px rgba(12, 31, 74, .28);
}
.content-card.ap-page { padding: 0; overflow: hidden; border-top: 0; }

/* ---------- Header: navy-to-blue banner like the sign-in panel ---------- */
.ap-page .ap-header {
    position: relative; overflow: hidden;
    display: flex; align-items: center; justify-content: space-between; gap: 24px; flex-wrap: wrap;
    margin: 0; padding: 32px 32px 36px;
    background:
        radial-gradient(520px 300px at 100% 0%, rgba(240, 180, 41, .18), transparent 60%),
        radial-gradient(480px 380px at 0% 100%, rgba(29, 63, 147, .6), transparent 70%),
        linear-gradient(160deg, var(--ap-navy) 0%, var(--ap-mid) 55%, var(--ap-blue) 120%);
    color: #fff;
}
.ap-page .ap-header::after { content: ""; position: absolute; left: 0; right: 0; bottom: 0; height: 5px; background: linear-gradient(90deg, var(--ap-gold), var(--ap-gold-deep)); }
.ap-page .ap-header-text { max-width: 640px; }
.ap-page .ap-eyebrow {
    display: inline-flex; align-items: center; gap: 8px; margin-bottom: 14px;
    padding: 6px 14px; border-radius: 999px;
    background: var(--ap-gold); color: var(--ap-navy);
    font-size: .74rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase;
    box-shadow: 0 8px 20px -8px rgba(240, 180, 41, .7);
}
.ap-page .ap-header h2 { margin: 0 0 8px; color: #fff; font-family: var(--font-heading); font-size: clamp(1.6rem, 2.6vw, 2.1rem); font-weight: 800; letter-spacing: -.02em; }
.ap-page .ap-header p { margin: 0; color: rgba(255, 255, 255, .82); line-height: 1.6; }
/* Count tile: glass, like the step cards on the sign-in page */
.ap-page .ap-header-stat {
    display: flex; flex-direction: column; align-items: center; justify-content: center;
    min-width: 132px; padding: 16px 22px; border-radius: 16px; text-align: center;
    background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .18);
    backdrop-filter: blur(8px);
}
.ap-page .ap-header-stat strong { font: 800 2.4rem/1 var(--font-heading); color: var(--ap-gold); font-variant-numeric: tabular-nums; }
.ap-page .ap-header-stat span { margin-top: 6px; font-size: .78rem; font-weight: 600; color: rgba(255, 255, 255, .8); text-transform: uppercase; letter-spacing: .08em; }

/* Body spacing now that the header is full-bleed */
.ap-page > .ap-alert, .ap-page > .ap-toolbar, .ap-page > .ap-count,
.ap-page > .ap-grid, .ap-page > .ap-empty { margin-left: 28px; margin-right: 28px; }
.ap-page > .ap-alert, .ap-page > .ap-toolbar, .ap-page > .ap-empty:not(.ap-empty-filter) { margin-top: 24px; }
.ap-page > .ap-grid, .ap-page > .ap-empty-filter { margin-bottom: 28px; }
.ap-page > .ap-empty:not(.ap-empty-filter) { margin-bottom: 28px; }

/* ---------- Alerts ---------- */
.ap-page .ap-alert { display: flex; align-items: center; gap: 10px; padding: 14px 16px; border-radius: 10px; font-size: .9rem; font-weight: 600; }
.ap-page .ap-alert-error   { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }
.ap-page .ap-alert-success { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }

/* ---------- Toolbar: search + segmented filter ---------- */
.ap-page .ap-toolbar { display: flex; align-items: center; justify-content: space-between; gap: 14px; flex-wrap: wrap; }
.ap-page .ap-search { position: relative; flex: 1 1 280px; max-width: 440px; }
.ap-page .ap-search i { position: absolute; left: 16px; top: 50%; transform: translateY(-50%); color: #94a3b8; pointer-events: none; transition: color .2s; }
.ap-page .ap-search input {
    width: 100%; height: 46px; padding: 0 16px 0 44px;
    border: 1.5px solid var(--ap-line); border-radius: 999px; background: var(--ap-tint);
    font: 500 .92rem var(--font-body, inherit); color: var(--ap-navy);
    transition: border-color .2s, box-shadow .2s, background .2s;
}
.ap-page .ap-search input::placeholder { color: #94a3b8; }
.ap-page .ap-search input:focus { outline: none; background: #fff; border-color: var(--ap-blue); box-shadow: 0 0 0 4px rgba(29, 63, 147, .12); }
.ap-page .ap-search:focus-within i { color: var(--ap-blue); }
.ap-page .ap-filter { display: inline-flex; gap: 4px; padding: 4px; border-radius: 999px; background: var(--ap-tint); border: 1px solid var(--ap-line); }
.ap-page .ap-filter-btn {
    padding: 8px 18px; border: 0; border-radius: 999px; background: transparent; cursor: pointer;
    font: 600 .86rem var(--font-body, inherit); color: var(--ap-muted);
    transition: background .2s, color .2s, box-shadow .2s;
}
.ap-page .ap-filter-btn:hover { color: var(--ap-navy); background: rgba(255, 255, 255, .7); }
.ap-page .ap-filter-btn.is-active { background: linear-gradient(135deg, var(--ap-navy), var(--ap-blue)); color: #fff; box-shadow: 0 6px 16px -8px rgba(12, 31, 74, .7); }
.ap-page .ap-count { margin-top: 14px; margin-bottom: 14px; font-size: .85rem; color: var(--ap-muted); min-height: 1em; }

/* ---------- Program cards ---------- */
.ap-page .ap-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 20px; }
.ap-page .ap-card {
    position: relative; display: flex; flex-direction: column; gap: 12px;
    padding: 22px; border-radius: 16px;
    background: #fff; border: 1px solid var(--ap-line); box-shadow: var(--ap-shadow);
    transition: transform .25s, box-shadow .25s, border-color .25s;
}
.ap-page .ap-card::before {
    content: ""; position: absolute; left: 0; right: 0; top: 0; height: 4px; border-radius: 16px 16px 0 0;
    background: linear-gradient(90deg, var(--ap-blue), var(--ap-gold)); opacity: 0; transition: opacity .25s;
}
.ap-page .ap-card:hover { transform: translateY(-4px); border-color: #d5def0; box-shadow: 0 22px 44px -22px rgba(12, 31, 74, .4); }
.ap-page .ap-card:hover::before { opacity: 1; }
.ap-page .ap-card.is-applied { background: linear-gradient(180deg, #f7f9fe, #fff 40%); }
.ap-page .ap-card.is-applied::before { opacity: 1; background: var(--ap-blue); }

.ap-page .ap-card-top { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
.ap-page .ap-chip {
    display: inline-flex; align-items: center; gap: 6px; padding: 4px 11px; border-radius: 999px;
    background: var(--ap-tint); color: var(--ap-navy); border: 1px solid #e3e9f5;
    font-size: .76rem; font-weight: 600; line-height: 1.4;
}
.ap-page .ap-chip i { color: var(--ap-gold-deep); font-size: .85em; }
.ap-page .ap-badge { display: inline-flex; align-items: center; gap: 6px; padding: 4px 11px; border-radius: 999px; font-size: .74rem; font-weight: 800; letter-spacing: .02em; border: 1px solid transparent; }
.ap-page .ap-badge-open    { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
.ap-page .ap-badge-success { background: #eef2fb; color: var(--ap-blue); border-color: #c9d6f2; }
.ap-page .ap-badge-full    { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }

.ap-page .ap-card-title { margin: 4px 0 0; font: 800 1.12rem/1.3 var(--font-heading); color: var(--ap-navy); letter-spacing: -.01em; }
.ap-page .ap-card-tags { display: flex; flex-wrap: wrap; gap: 6px; }
.ap-page .ap-card-desc { margin: 0; font-size: .88rem; line-height: 1.6; color: var(--ap-muted); }

.ap-page .ap-facts { display: grid; gap: 8px; margin-top: 2px; }
.ap-page .ap-fact { display: flex; align-items: center; gap: 12px; padding: 9px 12px; border-radius: 10px; background: var(--ap-tint); border-left: 3px solid var(--ap-gold); }
.ap-page .ap-fact > i {
    width: 30px; height: 30px; flex: 0 0 30px; display: inline-grid; place-items: center; border-radius: 50%;
    background: linear-gradient(135deg, var(--ap-navy), var(--ap-blue)); color: var(--ap-gold); font-size: .8rem;
}
.ap-page .ap-fact small { display: block; font-size: .66rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--ap-muted); }
.ap-page .ap-fact strong { display: block; margin-top: 1px; font-size: .88rem; color: var(--ap-navy); }

/* Actions sit at the bottom so buttons line up across a row */
.ap-page .ap-card-actions { margin-top: auto; padding-top: 6px; }
.ap-page .ap-card-actions .ap-btn { width: 100%; justify-content: center; }

/* ---------- Buttons (page and modal) ---------- */
.ap-page .ap-btn, #programModal .ap-btn {
    display: inline-flex; align-items: center; gap: 8px; padding: 12px 20px; border-radius: 10px; cursor: pointer;
    font: 700 .9rem var(--font-heading); text-decoration: none; border: 1.5px solid transparent;
    transition: transform .2s, box-shadow .2s, background .2s, color .2s, border-color .2s;
}
.ap-page .ap-btn-primary, #programModal .ap-btn-primary {
    background: linear-gradient(135deg, var(--ap-navy), var(--ap-blue)); color: #fff;
    box-shadow: 0 10px 22px -10px rgba(12, 31, 74, .7);
}
.ap-page .ap-btn-primary:hover, #programModal .ap-btn-primary:hover { transform: translateY(-1px); box-shadow: 0 14px 28px -12px rgba(12, 31, 74, .8); }
.ap-page .ap-btn-primary i, #programModal .ap-btn-primary i { color: var(--ap-gold); transition: transform .2s; }
.ap-page .ap-btn-primary:hover i, #programModal .ap-btn-primary:hover i { transform: translateX(3px); }
.ap-page .ap-btn-soft { background: #eef2fb; color: var(--ap-blue); border-color: #c9d6f2; }
.ap-page .ap-btn-soft:hover { background: var(--ap-blue); color: #fff; }
#programModal .ap-btn-ghost { background: #fff; color: var(--ap-muted); border-color: var(--ap-line); }
#programModal .ap-btn-ghost:hover { color: var(--ap-navy); border-color: var(--ap-navy); }

/* ---------- Empty states ---------- */
.ap-page .ap-empty { padding: 44px 20px; text-align: center; border-radius: 16px; background: var(--ap-tint); border: 2px dashed #cbd5e1; }
.ap-page .ap-empty-icon {
    width: 68px; height: 68px; margin: 0 auto 14px; display: grid; place-items: center; border-radius: 50%;
    background: linear-gradient(135deg, var(--ap-navy), var(--ap-blue)); color: var(--ap-gold); font-size: 1.6rem;
    box-shadow: 0 0 0 8px rgba(240, 180, 41, .14);
}
.ap-page .ap-empty h3 { margin: 0 0 6px; font: 800 1.1rem var(--font-heading); color: var(--ap-navy); }
.ap-page .ap-empty p { margin: 0; color: var(--ap-muted); }

/* ---------- Program modal ---------- */
#programModal.ap-modal-overlay { background: rgba(8, 20, 52, .62); backdrop-filter: blur(4px); }
#programModal .ap-modal { border-radius: 20px; overflow: hidden; box-shadow: 0 30px 70px -20px rgba(8, 20, 52, .6); }
#programModal .ap-modal-header {
    position: relative; display: flex; align-items: flex-start; justify-content: space-between; gap: 16px;
    padding: 24px 28px 26px; color: #fff; border-bottom: 0;
    background:
        radial-gradient(420px 220px at 100% 0%, rgba(240, 180, 41, .2), transparent 60%),
        linear-gradient(160deg, var(--ap-navy), var(--ap-blue));
}
#programModal .ap-modal-header::after { content: ""; position: absolute; left: 0; right: 0; bottom: 0; height: 4px; background: linear-gradient(90deg, var(--ap-gold), var(--ap-gold-deep)); }
#programModal .ap-modal-header h3 { margin: 0 0 6px; color: #fff; font: 800 1.35rem/1.25 var(--font-heading); }
#programModal .ap-modal-header p { margin: 0; color: rgba(255, 255, 255, .82); font-size: .9rem; }
#programModal .ap-modal-header p i { color: var(--ap-gold); margin-right: 4px; }
#programModal .ap-modal-close {
    flex-shrink: 0; width: 38px; height: 38px; border-radius: 50%; border: 0; cursor: pointer;
    background: rgba(255, 255, 255, .14); color: #fff; transition: background .2s, transform .2s;
}
#programModal .ap-modal-close:hover { background: rgba(255, 255, 255, .28); transform: rotate(90deg); }
#programModal .ap-modal-footer { gap: 10px; padding: 16px 28px; background: var(--ap-tint); border-top: 1px solid var(--ap-line); }

/* ---------- Focus ---------- */
.ap-page .ap-filter-btn:focus-visible, .ap-page .ap-btn:focus-visible,
#programModal .ap-btn:focus-visible { outline: 3px solid var(--ap-gold); outline-offset: 2px; }
#programModal .ap-modal-close:focus-visible { outline: 3px solid var(--ap-gold); outline-offset: 2px; }

/* ---------- Small screens ---------- */
@media (max-width: 640px) {
    .ap-page .ap-header { padding: 24px 20px 28px; }
    .ap-page .ap-header-stat { flex-direction: row; gap: 10px; min-width: 0; padding: 10px 16px; }
    .ap-page .ap-header-stat strong { font-size: 1.6rem; }
    .ap-page .ap-header-stat span { margin-top: 0; }
    .ap-page > .ap-alert, .ap-page > .ap-toolbar, .ap-page > .ap-count,
    .ap-page > .ap-grid, .ap-page > .ap-empty { margin-left: 16px; margin-right: 16px; }
    .ap-page .ap-search { max-width: none; }
    .ap-page .ap-filter { width: 100%; }
    .ap-page .ap-filter-btn { flex: 1; }
    .ap-page .ap-grid { grid-template-columns: 1fr; }
    #programModal .ap-modal-header { padding: 20px; }
    #programModal .ap-modal-footer { padding: 14px 20px; }
}
@media (prefers-reduced-motion: reduce) {
    .ap-page .ap-card, .ap-page .ap-btn, #programModal .ap-btn, #programModal .ap-modal-close { transition: none; }
    .ap-page .ap-card:hover, .ap-page .ap-btn-primary:hover, #programModal .ap-modal-close:hover { transform: none; }
}

/* ---------- Same blue as the public website and sign-in pages (#2f62c9 → #1d3f93) ---------- */
.ap-page .ap-header, #programModal .ap-modal-header {
    background:
        radial-gradient(520px 300px at 100% 0%, rgba(240, 180, 41, .26), transparent 60%),
        radial-gradient(480px 380px at 0% 100%, rgba(90, 140, 230, .38), transparent 70%),
        linear-gradient(160deg, #2f62c9 0%, #1d3f93 100%);
}
.ap-page .ap-header::after, #programModal .ap-modal-header::after { background: linear-gradient(90deg, var(--ap-gold), var(--ap-gold-light)); }
.ap-page .ap-header::before { content: ""; position: absolute; right: 160px; top: -90px; width: 240px; height: 240px; border-radius: 50%; border: 34px solid rgba(255, 255, 255, .07); pointer-events: none; }
.ap-page .ap-header-stat { background: rgba(255, 255, 255, .12); border-color: rgba(255, 255, 255, .26); position: relative; }
.ap-page .ap-filter-btn.is-active { background: linear-gradient(180deg, #2f62c9, #1d3f93); }
.ap-page .ap-card { border-color: #d3ddef; border-radius: 18px; overflow: hidden; }
.ap-page .ap-card::before { left: 0; right: auto; top: 0; bottom: 0; width: 5px; height: auto; border-radius: 0; opacity: 1;
    background: linear-gradient(180deg, #2f62c9, #1d3f93); transition: width .25s, background .25s; }
.ap-page .ap-card:hover::before { width: 7px; background: linear-gradient(180deg, var(--ap-gold), var(--ap-gold-light)); }
.ap-page .ap-card.is-applied::before { background: linear-gradient(180deg, #10b981, #047857); }
.ap-page .ap-fact > i, .ap-page .ap-empty-icon { background: linear-gradient(160deg, #2f62c9, #1d3f93); }
.ap-page .ap-fact-deadline { background: #fff8e6; border-left-color: var(--ap-gold); }
.ap-page .ap-fact-deadline > i { background: var(--ap-gold); color: var(--ap-navy); }
.ap-page .ap-fact-deadline.is-urgent { background: #fff1f2; border-left-color: #e11d48; }
.ap-page .ap-fact-deadline.is-urgent > i { background: #e11d48; color: #fff; }
.ap-page .ap-fact-deadline.is-urgent strong { color: #be123c; }
.ap-page .ap-btn, #programModal .ap-btn { border-radius: 999px; }
.ap-page .ap-btn-primary, #programModal .ap-btn-primary { position: relative; overflow: hidden; background: linear-gradient(180deg, #2f62c9, #1d3f93); border-bottom: 3px solid var(--ap-gold); }
.ap-page .ap-btn-primary:hover, #programModal .ap-btn-primary:hover { background: linear-gradient(180deg, #2755b5, #17306b); }
.ap-page .ap-btn-primary::after, #programModal .ap-btn-primary::after { content: ""; position: absolute; top: 0; bottom: 0; left: -60%; width: 40%; transform: skewX(-20deg);
    background: linear-gradient(90deg, transparent, rgba(255, 255, 255, .45), transparent); transition: left .6s ease; pointer-events: none; }
.ap-page .ap-btn-primary:hover::after, #programModal .ap-btn-primary:hover::after { left: 120%; }
.ap-page .ap-btn-soft { background: #eef3fb; border: 1.5px dashed #b9c6df; }
#programModal .ap-btn-ghost { border: 1.5px dashed #b9c6df; color: #1d3f93; }
.ap-page .ap-btn, #programModal .ap-btn { box-sizing: border-box; max-width: 100%; }
.ap-page .ap-btn-closed { width: 100%; justify-content: center; background: #f1f5f9; color: #64748b; border-color: #e2e8f0; cursor: not-allowed; }

/* ---------- Clean look, same as the home page ---------- */
.content-card.ap-page { border-color: #e3e9f3; border-radius: 18px; }
.ap-page .ap-header { background: #fff !important; color: #0c1f4a; padding: 24px 28px 20px; border-bottom: 1px solid #e3e9f3; }
.ap-page .ap-header::before, .ap-page .ap-header::after { content: none !important; }
.ap-page .ap-eyebrow { background: #eef3fb; color: #1d3f93; box-shadow: none; margin-bottom: 10px; }
.ap-page .ap-header h2 { color: #0c1f4a; font-size: 1.6rem; }
.ap-page .ap-header p { color: #64748b; }
.ap-page .ap-header-stat { background: #eef3fb; border: 0; backdrop-filter: none; min-width: 120px; padding: 12px 18px; }
.ap-page .ap-header-stat strong { color: #1d3f93; font-size: 2rem; }
.ap-page .ap-header-stat span { color: #475569; }
.ap-page .ap-alert-warn { background: #fffbeb; color: #92400e; border: 1px solid #fde68a; font-weight: 500; }
.ap-page .ap-alert-warn a { color: #1d3f93; font-weight: 700; }
.ap-page .ap-filter-btn.is-active { background: #1d3f93; box-shadow: none; }
.ap-page .ap-card { border-color: #e3e9f3; box-shadow: 0 1px 2px rgba(12, 31, 74, .04), 0 8px 24px -20px rgba(12, 31, 74, .25); }
.ap-page .ap-card::before, .ap-page .ap-card:hover::before { content: none; }
.ap-page .ap-card:hover { transform: none; border-color: #c3d0ec; box-shadow: 0 12px 28px -20px rgba(29, 63, 147, .5); }
.ap-page .ap-card.is-applied { background: #fff; }
.ap-page .ap-chip { background: #f5f8fd; border-color: #e3e9f3; }
.ap-page .ap-fact { background: #f5f8fd; border-left: 0; }
.ap-page .ap-fact > i { background: #eef3fb !important; color: #1d3f93 !important; border-radius: 10px; }
.ap-page .ap-fact-deadline { background: #fffbeb; }
.ap-page .ap-fact-deadline > i { background: #fdf3d6 !important; color: #b98512 !important; }
.ap-page .ap-fact-deadline.is-urgent { background: #fef2f2; }
.ap-page .ap-fact-deadline.is-urgent > i { background: #fee2e2 !important; color: #dc2626 !important; }
.ap-page .ap-btn, #programModal .ap-btn { border-radius: 10px; }
.ap-page .ap-btn-primary, #programModal .ap-btn-primary { background: #1d3f93; border-bottom: 0; box-shadow: none; }
.ap-page .ap-btn-primary:hover, #programModal .ap-btn-primary:hover { background: #2f62c9; transform: none; }
.ap-page .ap-btn-primary::after, #programModal .ap-btn-primary::after { content: none; }
.ap-page .ap-btn-primary i, #programModal .ap-btn-primary i { color: #f6cf6b; }
.ap-page .ap-btn-soft, #programModal .ap-btn-ghost { border-style: solid; border-color: #c3d0ec; }
.ap-page .ap-empty { border: 1px dashed #c3d0ec; background: #f5f8fd; }
.ap-page .ap-empty-icon { background: #eef3fb !important; color: #1d3f93; box-shadow: none; }
#programModal .ap-modal-header { background: linear-gradient(135deg, #1d3f93, #2f62c9) !important; }
#programModal .ap-modal-header::after { content: none; }
</style>

<div class="content-card ap-page">
    <div class="ap-header">
        <div class="ap-header-text">
            <span class="ap-eyebrow"><i class="fa-solid fa-earth-asia"></i> Internationalization</span>
            <h2>Available Programs</h2>
            <p><?= h(site_text('portal_intro_programs')) ?></p>
        </div>
        <?php if (!empty($programs)): ?>
        <div class="ap-header-stat" aria-label="Programs open for you">
            <strong><?= (int)$openForYou ?></strong>
            <span>open for you</span>
        </div>
        <?php endif; ?>
    </div>

    <?php if (!empty($message)): ?>
        <div class="ap-alert ap-alert-<?= h($msgType) ?>" role="<?= $msgType === 'success' ? 'status' : 'alert' ?>">
            <i class="fa-solid <?= $msgType === 'success' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"></i>
            <span><?= h($message) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($profileGaps): ?>
        <div class="ap-alert ap-alert-warn" role="status">
            <i class="fa-solid fa-user-pen"></i>
            <span>Programs are matched to your profile. Add your <strong><?= h(implode(', ', $profileGaps)) ?></strong> in
            <a href="?page=profile&tab=profile">My Profile</a> to see every program you can apply for.</span>
        </div>
    <?php endif; ?>

    <?php if (empty($programs)): ?>
        <div class="ap-empty">
            <div class="ap-empty-icon"><i class="fa-solid fa-suitcase-rolling"></i></div>
            <h3><?= $profileGaps ? 'Complete your profile to see programs' : 'No programs open right now' ?></h3>
            <p><?= $profileGaps ? 'Programs appear here once your campus and program are in your profile.' : 'There are no programs open to you at the moment. New calls are announced in Notifications, so check back soon.' ?></p>
        </div>
    <?php else: ?>
    <div class="ap-toolbar">
        <div class="ap-search">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input type="search" id="apSearch" placeholder="Search by program or country" aria-label="Search programs" autocomplete="off">
        </div>
        <div class="ap-filter" role="group" aria-label="Filter programs">
            <button type="button" class="ap-filter-btn is-active" data-filter="all">All</button>
            <button type="button" class="ap-filter-btn" data-filter="open">Not applied</button>
            <button type="button" class="ap-filter-btn" data-filter="applied">Applied</button>
        </div>
    </div>
    <div class="ap-count" id="apCount" aria-live="polite"></div>

    <div class="ap-grid" id="apGrid">
        <?php foreach ($programs as $p): ?>
        <article class="ap-card<?= $p['already_applied'] ? ' is-applied' : '' ?>"
                 data-applied="<?= $p['already_applied'] ? '1' : '0' ?>"
                 data-search="<?= h(strtolower($p['program_name'] . ' ' . ($p['country_name'] ?? ''))) ?>"
                 data-start="<?= h($p['start_date'] ?? '') ?>"
                 data-end="<?= h($p['end_date'] ?? '') ?>">
            <div class="ap-card-top">
                <?php if (!empty($p['country_name'])): ?>
                    <span class="ap-chip"><i class="fa-solid fa-location-dot"></i> <?= h($p['country_name']) ?></span>
                <?php else: ?>
                    <span class="ap-chip"><i class="fa-solid fa-location-dot"></i> Location TBA</span>
                <?php endif; ?>
                <?php $isFull = $p['slots_info'] !== null && $p['slots_info']['left'] <= 0; ?>
                <?php if ($p['already_applied']): ?>
                    <span class="ap-badge ap-badge-success"><i class="fa-solid fa-check"></i> Applied</span>
                <?php elseif ($p['closed_reason'] !== ''): ?>
                    <span class="ap-badge ap-badge-full"><i class="fa-solid fa-lock"></i> Closed</span>
                <?php elseif ($isFull): ?>
                    <span class="ap-badge ap-badge-full"><i class="fa-solid fa-ban"></i> Full</span>
                <?php else: ?>
                    <span class="ap-badge ap-badge-open"><i class="fa-solid fa-door-open"></i> Open</span>
                <?php endif; ?>
            </div>

            <h3 class="ap-card-title"><?= h($p['program_name']) ?></h3>
            <?php if ($p['types'] || $p['groups']): ?>
                <div class="ap-card-tags">
                    <?php foreach ($p['types'] as $type): ?>
                        <span class="ap-chip"><i class="fa-solid fa-tag"></i> <?= h($type) ?></span>
                    <?php endforeach; ?>
                    <?php if ($p['groups']): ?>
                        <span class="ap-chip"><i class="fa-solid fa-users"></i> <?= h(implode(', ', $p['groups'])) ?></span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <p class="ap-card-desc"><?= h(mb_strimwidth((string)$p['description'], 0, 140, '…')) ?></p>

            <div class="ap-facts">
                <div class="ap-fact">
                    <i class="fa-regular fa-calendar"></i>
                    <div>
                        <small>Program dates</small>
                        <?php if (!empty($p['start_date']) && !empty($p['end_date'])): ?>
                            <strong>
                                <?= h(date('M d, Y', strtotime($p['start_date']))) ?>
                                – <?= h(date('M d, Y', strtotime($p['end_date']))) ?>
                            </strong>
                        <?php else: ?>
                            <strong>Dates TBA</strong>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="ap-fact">
                    <i class="fa-regular fa-hourglass-half"></i>
                    <div>
                        <small>Duration</small>
                        <strong class="ap-duration">TBA</strong>
                    </div>
                </div>
                <?php if ($p['apply_end'] !== ''): $urgent = $p['days_left'] !== null && $p['days_left'] <= 7 && $p['closed_reason'] === ''; ?>
                <div class="ap-fact ap-fact-deadline<?= $urgent ? ' is-urgent' : '' ?>">
                    <i class="fa-regular fa-clock"></i>
                    <div>
                        <small>Apply by</small>
                        <strong><?= h(date('M d, Y', strtotime($p['apply_end']))) ?><?php if ($p['closed_reason'] === '' && $p['days_left'] !== null): ?> · <?= $p['days_left'] === 0 ? 'last day' : (int)$p['days_left'] . ' day' . ($p['days_left'] === 1 ? '' : 's') . ' left' ?><?php endif; ?></strong>
                    </div>
                </div>
                <?php endif; ?>
                <?php if ($p['slots_info'] !== null): ?>
                <div class="ap-fact">
                    <i class="fa-solid fa-chair"></i>
                    <div>
                        <small>Available slots</small>
                        <strong><?= (int)$p['slots_info']['left'] ?> of <?= (int)$p['slots_info']['total'] ?> remaining</strong>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <div class="ap-card-actions">
                <?php if ($p['already_applied']): ?>
                    <a class="ap-btn ap-btn-soft" href="?page=my_applications"><i class="fa-solid fa-list-check"></i> View Status</a>
                <?php elseif ($p['closed_reason'] !== ''): ?>
                    <button type="button" class="ap-btn ap-btn-closed" disabled><i class="fa-solid fa-lock"></i> <?= h($p['closed_reason']) ?></button>
                <?php elseif ($isFull): ?>
                    <button type="button" class="ap-btn ap-btn-closed" disabled><i class="fa-solid fa-ban"></i> Slots full</button>
                <?php else: ?>
                    <button type="button" class="ap-btn ap-btn-primary" onclick="openProgramModal(<?= (int)$p['id'] ?>)">
                        View Details &amp; Apply <i class="fa-solid fa-arrow-right"></i>
                    </button>
                <?php endif; ?>
            </div>
        </article>
        <?php endforeach; ?>
    </div>

    <div class="ap-empty ap-empty-filter" id="apNoMatch" hidden>
        <div class="ap-empty-icon"><i class="fa-solid fa-magnifying-glass"></i></div>
        <h3>No matching programs</h3>
        <p>Try a different search or filter.</p>
    </div>
    <?php endif; ?>
</div>

<!-- The Modal -->
<div class="ap-modal-overlay" id="programModal" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
    <div class="ap-modal">
        <div class="ap-modal-header">
            <div>
                <h3 id="modalTitle">Program Title</h3>
                <p id="modalLocation"><i class="fa-solid fa-location-dot"></i> Loading...</p>
            </div>
            <button type="button" class="ap-modal-close" aria-label="Close program details" onclick="closeProgramModal()"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <div class="ap-modal-body" id="modalBody">
            <!-- Dynamic Content Loaded Here -->
        </div>

        <div class="ap-modal-footer" id="modalFooter" style="display: none;">
            <button type="button" class="ap-btn ap-btn-ghost" onclick="closeProgramModal()">Cancel</button>
            <a class="ap-btn ap-btn-primary" id="applyLink" href="#">
                Apply Now <i class="fa-solid fa-arrow-right"></i>
            </a>
        </div>
    </div>
</div>

<!-- UI: script for this page -->
<script src="../asset/js/available_programs_ui.js"></script>