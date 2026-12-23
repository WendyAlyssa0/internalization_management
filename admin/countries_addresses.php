<?php
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only
ob_start();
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

if (!canManagePartners()) {
    http_response_code(403);
    exit('Forbidden — you do not have permission to manage countries and addresses.');
}

$pdo = db();

$limit  = 6;
$page   = isset($_GET['p']) ? max(1, (int)$_GET['p']) : 1;
$offset = ($page - 1) * $limit;

/* CSRF TOKEN */
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

function checkCsrf(): void {
    $sent = $_POST['csrf_token'] ?? '';
    if (!isset($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $sent)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Invalid CSRF token']);
        exit();
    }
}

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

/* Countries that have no province/state subdivision in the UI.
   For these, province is optional on the server. */
function countryHasProvinces(string $country): bool {
    static $noProvinces = [
        'singapore', 'monaco', 'vatican city', 'san marino', 'liechtenstein',
        'andorra', 'malta', 'luxembourg', 'bahrain', 'nauru', 'tuvalu',
        'marshall islands', 'palau', 'kiribati', 'maldives', 'seychelles',
        'mauritius', 'comoros', 'sao tome and pr�ncipe', 'sao tome and principe',
        'antigua and barbuda', 'barbados', 'grenada', 'dominica',
        'saint kitts and nevis', 'saint lucia', 'saint vincent and the grenadines',
        'trinidad and tobago', 'brunei', 'timor-leste', 'djibouti'
    ];
    return !in_array(mb_strtolower(trim($country)), $noProvinces, true);
}

/* Complete address for the table — deterministic rebuild from parts. */
function buildFullAddress(array $r): string {
    $street   = trim((string)($r['street_address'] ?? ''));
    $city     = trim((string)($r['city'] ?? ''));
    $province = trim((string)($r['province'] ?? ''));
    $region   = trim((string)($r['region'] ?? ''));
    $postal   = trim((string)($r['postal_code'] ?? ''));
    $country  = trim((string)($r['country_name'] ?? ''));

    $seen = [];
    $out  = [];
    foreach ([$street, $city, $province, $region, $postal, $country] as $part) {
        if ($part === '') continue;
        $k = mb_strtolower($part);
        if (isset($seen[$k])) continue;
        $seen[$k] = true;
        $out[] = $part;
    }
    return implode(', ', $out);
}

/* ===================================================
   AJAX ENDPOINTS
   =================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    while (ob_get_level()) { ob_end_clean(); }   // discard any dashboard HTML
    header('Content-Type: application/json');
    checkCsrf();

    $action = $_POST['action'];

    if ($action === 'add' || $action === 'edit') {
        $country  = trim((string)($_POST['country_name'] ?? ''));
        $region   = trim((string)($_POST['region'] ?? ''));
        $province = trim((string)($_POST['province'] ?? ''));
        $city     = trim((string)($_POST['city'] ?? ''));
        $postal   = trim((string)($_POST['postal_code'] ?? ''));
        $address  = trim((string)($_POST['address'] ?? ''));

        if ($country === '') {
            echo json_encode(['ok' => false, 'error' => 'Country name is required.']);
            exit();
        }
        // Province is only required for countries that actually have provinces.
        if ($province === '' && countryHasProvinces($country)) {
            echo json_encode(['ok' => false, 'error' => 'Province/State is required.']);
            exit();
        }

        if ($action === 'add') {
            $stmt = $pdo->prepare("
                INSERT INTO countries_addresses
                (country_name, region, province, city, postal_code, street_address, status)
                VALUES (?, ?, ?, ?, ?, ?, 'active')
            ");
            $stmt->execute([$country, $region, $province, $city, $postal, $address]);
        } else {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) {
                echo json_encode(['ok' => false, 'error' => 'Invalid record.']);
                exit();
            }
            $stmt = $pdo->prepare("
                UPDATE countries_addresses
                SET country_name = ?,
                    region = ?,
                    province = ?,
                    city = ?,
                    postal_code = ?,
                    street_address = ?
                WHERE id = ?
            ");
            $stmt->execute([$country, $region, $province, $city, $postal, $address, $id]);
        }

        echo json_encode(['ok' => true]);
        exit();
    }

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) {
            echo json_encode(['ok' => false, 'error' => 'Invalid record.']);
            exit();
        }

        $stmt = $pdo->prepare("DELETE FROM countries_addresses WHERE id = ?");
        $stmt->execute([$id]);

        echo json_encode(['ok' => true]);
        exit();
    }

    if ($action === 'toggle_status') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) {
            echo json_encode(['ok' => false, 'error' => 'Invalid record.']);
            exit();
        }

        $stmt = $pdo->prepare("SELECT status FROM countries_addresses WHERE id = ?");
        $stmt->execute([$id]);
        $current = $stmt->fetchColumn();

        if ($current === false) {
            echo json_encode(['ok' => false, 'error' => 'Record not found.']);
            exit();
        }

        $newStatus = (strtolower($current) === 'active') ? 'inactive' : 'active';

        $stmt = $pdo->prepare("UPDATE countries_addresses SET status = ? WHERE id = ?");
        $stmt->execute([$newStatus, $id]);

        echo json_encode(['ok' => true, 'status' => ucfirst($newStatus)]);
        exit();
    }

    echo json_encode(['ok' => false, 'error' => 'Unknown action.']);
    exit();
}

/* TABLE FILTERS (cascading dropdowns) */
$fCountry  = trim((string)($_GET['f_country'] ?? ''));
$fRegion   = trim((string)($_GET['f_region'] ?? ''));
$fProvince = trim((string)($_GET['f_province'] ?? ''));
$fCity     = trim((string)($_GET['f_city'] ?? ''));
$searchQ   = trim((string)($_GET['q'] ?? ''));

if ($fCountry === '')  { $fRegion = ''; }
if ($fRegion === '')   { $fProvince = ''; }
if ($fProvince === '') { $fCity = ''; }

function distinctValues(PDO $pdo, string $col, array $conds): array {
    $allowed = ['country_name', 'region', 'province', 'city'];
    if (!in_array($col, $allowed, true)) { return []; }
    $w = []; $p = [];
    foreach ($conds as $c => $v) {
        if (in_array($c, $allowed, true) && $v !== '') { $w[] = "$c = ?"; $p[] = $v; }
    }
    $sql = "SELECT DISTINCT $col FROM countries_addresses WHERE $col IS NOT NULL AND $col <> ''"
         . ($w ? ' AND ' . implode(' AND ', $w) : '')
         . " ORDER BY $col";
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

$optCountries = distinctValues($pdo, 'country_name', []);
$optRegions   = $fCountry  !== '' ? distinctValues($pdo, 'region',   ['country_name' => $fCountry]) : [];
$optProvinces = $fRegion   !== '' ? distinctValues($pdo, 'province', ['country_name' => $fCountry, 'region' => $fRegion]) : [];
$optCities    = $fProvince !== '' ? distinctValues($pdo, 'city',     ['country_name' => $fCountry, 'region' => $fRegion, 'province' => $fProvince]) : [];

$where = []; $params = [];
foreach ([['country_name', $fCountry], ['region', $fRegion], ['province', $fProvince], ['city', $fCity]] as [$col, $val]) {
    if ($val !== '') { $where[] = "$col = ?"; $params[] = $val; }
}

/* Server-side search across ALL pages */
if ($searchQ !== '') {
    $like = '%' . $searchQ . '%';
    $where[] = "(country_name LIKE ? OR region LIKE ? OR province LIKE ? OR city LIKE ? OR postal_code LIKE ? OR street_address LIKE ?)";
    array_push($params, $like, $like, $like, $like, $like, $like);
}

$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$hasFilter = ($fCountry !== '' || $searchQ !== '');

/* FETCH PAGINATION */
$cnt = $pdo->prepare("SELECT COUNT(*) FROM countries_addresses $whereSql");
$cnt->execute($params);
$totalCount = (int)$cnt->fetchColumn();
$totalPages = max(1, (int)ceil($totalCount / $limit));
if ($page > $totalPages) { $page = $totalPages; $offset = ($page - 1) * $limit; }

$stmt = $pdo->prepare("
    SELECT *
    FROM countries_addresses
    $whereSql
    ORDER BY id DESC
    LIMIT " . (int)$limit . " OFFSET " . (int)$offset . "
");
$stmt->execute($params);

$countries = $stmt->fetchAll(PDO::FETCH_ASSOC);

$keepQ = $_GET;
unset($keepQ['p'], $keepQ['f_country'], $keepQ['f_region'], $keepQ['f_province'], $keepQ['f_city'], $keepQ['q']);
?>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Oswald:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

<style>
    /* ============================================================
       Countries & Addresses — same navy / blue / gold design as
       partners.css, agreement_types.css and category.css.
       ============================================================ */
    :root {
        --brand-900: #0c1f4a; --brand-800: #17306b; --blue-700: #1d3f93;
        --gold: #f0b429; --gold-deep: #b98512;

        --color-primary: #1d3f93; --color-primary-hover: #17306b; --color-accent: #1d3f93;
        --gradient-primary: linear-gradient(135deg, #2f62c9, #1d3f93);
        --gradient-primary-hover: linear-gradient(135deg, #2755b5, #17306b);
        --color-tint: #eef3fc; --focus-ring: rgba(29, 63, 147, .22);

        --color-success: #16a34a; --color-success-bg: #dcfce7; --color-success-text: #15803d;
        --color-error: #b91c1c; --color-error-bg: #fef2f2; --color-error-text: #b91c1c;

        --color-bg: #f7f9fc; --color-surface: #ffffff; --color-border: #e2e8f0; --color-border-focus: #1d3f93;
        --color-text-primary: #0f172a; --color-text-secondary: #475569; --color-text-muted: #64748b;

        --radius-sm: 8px; --radius-md: 12px; --radius-lg: 16px; --radius-xl: 24px; --radius-full: 9999px;
        --shadow-sm: 0 1px 2px rgba(12,31,74,.06);
        --shadow-md: 0 4px 6px -1px rgba(12,31,74,.10), 0 2px 4px -1px rgba(12,31,74,.06);
        --shadow-lg: 0 10px 15px -3px rgba(12,31,74,.12), 0 4px 6px -2px rgba(12,31,74,.06);
        --shadow-modal: 0 25px 50px -12px rgba(29,63,147,.35);
        --transition: .2s cubic-bezier(.4, 0, .2, 1);
        --font-sans: 'Oswald', 'Segoe UI', system-ui, sans-serif;
    }
    *, *::before, *::after { box-sizing: border-box; }

    /* .container (dashboard.css) already pads the page; .content adds none of its own. */
    .content { padding: 0; margin: 0; font-family: var(--font-sans); color: var(--color-text-primary); }

    /* ---------- Header ---------- */
    .page-header { display: flex; flex-direction: column; align-items: flex-start; gap: 12px; margin: 0 0 22px; padding: 0; }
    .page-header h2 { font-size: 26px; font-weight: 600; line-height: 1.15; color: var(--brand-900); margin: 0; }
    .page-header h2::after { content: ''; display: block; width: 44px; height: 4px; border-radius: 4px; margin-top: 10px; background: linear-gradient(90deg, var(--gold), var(--gold-deep)); }
    .page-header p { font-size: 13.5px; line-height: 1.5; color: var(--color-text-muted); margin: 0; padding: 0; border: 0; max-width: 720px; }

    /* ---------- Toolbar ---------- */
    .toolbar { display: flex; align-items: center; gap: 12px; margin-bottom: 16px; flex-wrap: wrap; }
    .search-wrap { flex: 1; min-width: 240px; display: flex; align-items: center; gap: 10px; background: var(--color-surface); border: 1px solid var(--color-border); border-radius: var(--radius-full); padding: 0 18px; height: 44px; box-shadow: var(--shadow-sm); transition: border-color var(--transition), box-shadow var(--transition); }
    .search-wrap:focus-within { border-color: var(--color-border-focus); box-shadow: 0 0 0 3px var(--focus-ring); }
    .search-wrap i { color: var(--color-text-muted); font-size: .9rem; flex-shrink: 0; }
    .search-wrap input { flex: 1; border: none; outline: none; font-size: .9rem; color: var(--color-text-primary); background: transparent; font-family: var(--font-sans); }
    .search-wrap input::placeholder { color: #94a3b8; }

    .create-btn { display: inline-flex; align-items: center; gap: 8px; padding: 0 20px; height: 44px; background: var(--gradient-primary); color: #fff; border: none; border-radius: var(--radius-md); font-size: .875rem; font-weight: 600; font-family: var(--font-sans); cursor: pointer; white-space: nowrap; box-shadow: 0 6px 14px -6px rgba(29,63,147,.45); transition: background var(--transition), transform var(--transition), box-shadow var(--transition); }
    .create-btn:hover { background: var(--gradient-primary-hover); transform: translateY(-1px); box-shadow: 0 10px 18px -6px rgba(29,63,147,.5); }
    .create-btn:active { transform: translateY(0); box-shadow: var(--shadow-sm); }

    .filter-clear { display: inline-flex; align-items: center; gap: 6px; height: 44px; padding: 0 16px; border: 1px solid var(--color-border); border-radius: var(--radius-full); font-size: .85rem; font-weight: 500; color: var(--color-text-secondary); text-decoration: none; background: var(--color-surface); box-shadow: var(--shadow-sm); transition: all var(--transition); }
    .filter-clear:hover { background: var(--color-error-bg); color: var(--color-error); border-color: #fecaca; }

    /* ---------- Filter bar ---------- */
    .filter-bar { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; margin-bottom: 20px; background: var(--color-surface); border: 1px solid var(--color-border); border-top: 3px solid var(--gold); border-radius: var(--radius-lg); padding: 16px 18px; box-shadow: var(--shadow-sm); }
    .filter-item { display: flex; flex-direction: column; gap: 6px; min-width: 0; }
    .filter-item label { font-size: .7rem; font-weight: 600; text-transform: uppercase; color: var(--brand-800); letter-spacing: .06em; }
    .filter-item select {
        width: 100%; padding: 9px 34px 9px 12px; font-size: .875rem; font-family: var(--font-sans);
        border: 1px solid var(--color-border); border-radius: var(--radius-md); background-color: var(--color-bg); color: var(--color-text-primary); cursor: pointer;
        appearance: none; -webkit-appearance: none;
        background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%23475569' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E");
        background-repeat: no-repeat; background-position: right 12px center;
        transition: border-color var(--transition), box-shadow var(--transition), background-color var(--transition);
    }
    .filter-item select:focus { outline: none; background-color: var(--color-surface); border-color: var(--color-border-focus); box-shadow: 0 0 0 3px var(--focus-ring); }
    .filter-item select:disabled { background-color: #f1f5f9; color: #94a3b8; cursor: not-allowed; }

    /* ---------- Table ---------- */
    .table-card { background: var(--color-surface); border-radius: var(--radius-lg); border: 1px solid var(--color-border); overflow: hidden; box-shadow: var(--shadow-md); }
    .table-card table { width: 100%; border-collapse: collapse; font-size: .875rem; }
    .table-card thead { background: var(--color-bg); border-bottom: 2px solid var(--gold); }
    .table-card thead th { padding: 16px 20px; text-align: left; font-size: .75rem; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; color: var(--brand-800); white-space: nowrap; }
    .table-card tbody tr { border-bottom: 1px solid var(--color-border); transition: background var(--transition); }
    .table-card tbody tr:last-child { border-bottom: none; }
    .table-card tbody tr:hover { background: var(--color-tint); }
    .table-card tbody td { padding: 16px 20px; color: var(--color-text-secondary); vertical-align: middle; max-width: 260px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .table-card tbody td.address-cell { white-space: normal; min-width: 260px; max-width: 360px; line-height: 1.45; overflow: visible; text-overflow: clip; word-break: break-word; color: var(--color-text-primary); }

    .country-cell { display: flex; align-items: center; gap: 12px; }
    .country-icon { width: 38px; height: 38px; border-radius: var(--radius-sm); background: var(--color-tint); color: var(--color-primary); display: flex; align-items: center; justify-content: center; font-size: .95rem; flex-shrink: 0; }
    .country-info strong { display: block; font-size: .875rem; font-weight: 600; color: var(--brand-900); }

    /* Status badge doubles as the toggle button */
    .status-badge { display: inline-flex; align-items: center; gap: 6px; padding: 4px 12px; border-radius: var(--radius-full); font-size: .76rem; font-weight: 600; font-family: var(--font-sans); white-space: nowrap; border: 1px solid transparent; cursor: pointer; transition: box-shadow var(--transition), border-color var(--transition); }
    .status-badge::before { content: ''; width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
    .status-badge:hover { border-color: currentColor; box-shadow: 0 2px 6px rgba(12,31,74,.12); }
    .status-badge:focus-visible { outline: 3px solid var(--focus-ring); outline-offset: 2px; }
    .status-badge:disabled { opacity: .6; cursor: wait; }
    .status-active { background: var(--color-success-bg); color: var(--color-success-text); }
    .status-active::before { animation: pulse 2s infinite; }
    @keyframes pulse { 0% { box-shadow: 0 0 0 0 rgba(22,163,74,.4); } 70% { box-shadow: 0 0 0 4px rgba(22,163,74,0); } 100% { box-shadow: 0 0 0 0 rgba(22,163,74,0); } }
    .status-inactive { background: #f1f5f9; color: #64748b; }

    /* ---------- Actions ---------- */
    .actions-cell { width: 1%; white-space: nowrap; }
    .table-card tbody td.actions-cell { max-width: none; overflow: visible; }
    .actions { display: flex; flex-wrap: nowrap; align-items: center; gap: 6px; }
    .action-btn { width: 34px; height: 34px; padding: 0; flex-shrink: 0; border: 1px solid var(--color-border); border-radius: var(--radius-sm); cursor: pointer; display: inline-flex; align-items: center; justify-content: center; font-size: .85rem; line-height: 1; background: var(--color-surface); color: var(--color-text-muted); transition: background var(--transition), color var(--transition), border-color var(--transition); }
    .action-btn i { pointer-events: none; }
    .action-btn:focus-visible { outline: 3px solid var(--focus-ring); outline-offset: 2px; }
    .edit-btn:hover { background: #fdf6e3; color: var(--gold-deep); border-color: #f6dd9f; }
    .delete-btn:hover { background: var(--color-error-bg); color: var(--color-error); border-color: #fecaca; }

    /* ---------- Empty state ---------- */
    .empty-state { padding: 56px 24px !important; }
    .empty-state-icon { width: 72px; height: 72px; margin: 0 auto 16px !important; border-radius: 50%; display: flex; align-items: center; justify-content: center; background: var(--color-tint); color: var(--color-primary) !important; box-shadow: 0 0 0 6px #fdf3d6; }

    /* ---------- Pagination ---------- */
    .pagination { display: flex; align-items: center; justify-content: space-between; padding: 16px 20px; background: var(--color-surface); border-top: 1px solid var(--color-border); flex-wrap: wrap; gap: 12px; }
    .pagination > span { font-size: .85rem; color: var(--color-text-muted); }
    .pages { display: flex; align-items: center; gap: 6px; }
    .pages a, .pages button { min-width: 34px; height: 34px; padding: 0 8px; display: inline-flex; align-items: center; justify-content: center; border-radius: var(--radius-sm); font-size: .85rem; font-weight: 500; font-family: var(--font-sans); text-decoration: none; border: 1px solid transparent; color: var(--color-text-secondary); background: transparent; cursor: pointer; transition: all var(--transition); }
    .pages a:hover:not(.active), .pages button:hover:not(:disabled) { background: var(--color-tint); border-color: var(--color-border); color: var(--color-primary); }
    .pages a.active { background: var(--gradient-primary); color: #fff; border-color: var(--color-primary); box-shadow: var(--shadow-sm); }
    .pages button:disabled { opacity: .35; cursor: not-allowed; }
    .pages .page-arrow { border: 1px solid var(--color-border); background: var(--color-surface); }

    /* ---------- Modals ---------- */
    .modal-overlay { display: none; position: fixed; inset: 0; background: rgba(12,31,74,.55); backdrop-filter: blur(3px); z-index: 1000; align-items: center; justify-content: center; padding: 20px; animation: fadeIn .18s ease; }
    .modal-overlay.open { display: flex; }
    @keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
    .modal-box { background: var(--color-surface); border-radius: var(--radius-xl); box-shadow: var(--shadow-modal); width: 100%; max-width: 640px; max-height: 90vh; display: flex; flex-direction: column; overflow: hidden; animation: slideUp .22s ease; }
    #countryForm { display: flex; flex-direction: column; flex: 1 1 auto; min-height: 0; }
    @keyframes slideUp { from { opacity: 0; transform: translateY(16px) scale(.98); } to { opacity: 1; transform: translateY(0) scale(1); } }
    .modal-header { display: flex; align-items: center; justify-content: space-between; padding: 20px 24px; border-bottom: 1px solid var(--color-border); flex-shrink: 0; }
    .modal-header-left { display: flex; align-items: center; gap: 14px; }
    .modal-icon { width: 44px; height: 44px; border-radius: var(--radius-sm); background: var(--gradient-primary); color: #fff; display: flex; align-items: center; justify-content: center; font-size: 1.05rem; flex-shrink: 0; box-shadow: 0 0 0 3px #fbe7b0; }
    .modal-header h3 { font-size: 1.15rem; font-weight: 600; color: var(--brand-900); margin: 0 0 2px; }
    .modal-subtitle { font-size: .8rem; color: var(--color-text-muted); margin: 0; }
    .modal-close { width: 32px; height: 32px; border: none; background: var(--color-bg); border-radius: var(--radius-sm); cursor: pointer; display: flex; align-items: center; justify-content: center; font-size: 1.1rem; color: var(--color-text-secondary); transition: background var(--transition), color var(--transition); }
    .modal-close:hover { background: var(--color-error-bg); color: var(--color-error); }
    .modal-body { padding: 24px; overflow-y: auto; overscroll-behavior: contain; flex: 1 1 auto; min-height: 0; }

    .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
    .form-row .form-group { margin-bottom: 0; }
    .form-row + .form-group { margin-top: 18px; }
    .form-group { margin-bottom: 18px; }
    .form-group:last-child { margin-bottom: 0; }
    .form-label { display: flex; align-items: center; gap: 6px; font-size: .8rem; font-weight: 600; color: var(--brand-800); margin-bottom: 7px; }
    .form-label i { font-size: .75rem; color: var(--color-text-muted); }
    .form-label span[id$="Star"] { color: var(--color-error); }
    .form-input { width: 100%; padding: 10px 14px; font-size: .875rem; font-family: var(--font-sans); color: var(--color-text-primary); border: 1px solid var(--color-border); border-radius: var(--radius-md); background: var(--color-bg); box-shadow: var(--shadow-sm); transition: border-color var(--transition), box-shadow var(--transition), background var(--transition); }
    .form-input:focus { outline: none; background: var(--color-surface); border-color: var(--color-border-focus); box-shadow: 0 0 0 3px var(--focus-ring); }
    .form-input::placeholder { color: #94a3b8; }
    textarea.form-input { resize: vertical; min-height: 90px; line-height: 1.5; }

    .combo { position: relative; }
    .combo-list { display: none; position: absolute; left: 0; right: 0; top: calc(100% + 4px); max-height: 220px; overflow-y: auto; margin: 0; padding: 4px; list-style: none; background: var(--color-surface); border: 1px solid var(--color-border); border-radius: var(--radius-md); box-shadow: var(--shadow-lg); z-index: 1100; }
    .combo-list.open { display: block; }
    .combo-list li { padding: 8px 10px; border-radius: var(--radius-sm); font-size: .875rem; cursor: pointer; color: var(--color-text-secondary); }
    .combo-list li.active, .combo-list li:hover { background: var(--color-tint); color: var(--color-primary); }
    .combo-list li.combo-empty { color: var(--color-text-muted); cursor: default; background: transparent; font-style: italic; }

    .regen-btn { border: 1px solid #f6dd9f; background: #fdf6e3; color: var(--gold-deep); font-family: var(--font-sans); font-size: .75rem; font-weight: 600; cursor: pointer; padding: 3px 10px; border-radius: var(--radius-full); display: inline-flex; align-items: center; gap: 5px; transition: background var(--transition); }
    .regen-btn:hover { background: #fbe7b0; }

    .modal-footer { padding: 16px 24px; border-top: 1px solid var(--color-border); display: flex; justify-content: flex-end; gap: 10px; background: var(--color-bg); flex-shrink: 0; }
    .btn-secondary { padding: 9px 20px; background: var(--color-surface); border: 1px solid var(--color-border); border-radius: var(--radius-md); font-size: .875rem; font-weight: 600; font-family: var(--font-sans); color: var(--color-text-secondary); cursor: pointer; transition: background var(--transition), border-color var(--transition); }
    .btn-secondary:hover { background: var(--color-tint); border-color: #c7d6f3; }
    .btn-confirm { display: inline-flex; align-items: center; gap: 7px; padding: 9px 20px; background: var(--gradient-primary); color: #fff; border: none; border-radius: var(--radius-md); font-size: .875rem; font-weight: 600; font-family: var(--font-sans); cursor: pointer; transition: background var(--transition), transform var(--transition); }
    .btn-confirm:hover:not(:disabled) { background: var(--gradient-primary-hover); transform: translateY(-1px); }
    .btn-confirm:disabled { opacity: .55; cursor: not-allowed; transform: none; }
    #deleteConfirm { background: var(--color-error) !important; }
    #deleteConfirm:hover:not(:disabled) { background: #991b1b !important; }
    #deleteModal .modal-icon { background: var(--color-error-bg) !important; color: var(--color-error) !important; box-shadow: 0 0 0 3px #fee2e2; }

    .create-btn:focus-visible, .pages a:focus-visible, .pages button:focus-visible, .modal-close:focus-visible,
    .btn-secondary:focus-visible, .btn-confirm:focus-visible, .filter-clear:focus-visible, .regen-btn:focus-visible { outline: 3px solid var(--focus-ring); outline-offset: 2px; }

    /* ---------- Toast ---------- */
    .toast { position: fixed; bottom: 28px; right: 28px; z-index: 2000; display: flex; align-items: center; gap: 10px; min-width: 260px; max-width: 380px; padding: 14px 20px; border-radius: var(--radius-md); border-left: 4px solid var(--gold); font-size: .875rem; font-weight: 500; font-family: var(--font-sans); color: #fff; background: var(--brand-900); box-shadow: var(--shadow-lg); transform: translateY(12px); opacity: 0; pointer-events: none; transition: opacity .25s ease, transform .25s ease; }
    .toast--show { opacity: 1; transform: translateY(0); }
    .toast--success { background: var(--brand-900); }
    .toast--error { background: var(--color-error); border-left-color: #fecaca; }

    /* ---------- Responsive ---------- */
    @media (max-width: 1100px) { .filter-bar { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 900px) {
        .table-card { overflow-x: auto; }
        .table-card table { min-width: 900px; }
        .form-row { grid-template-columns: 1fr; }
    }
    @media (max-width: 640px) {
        .toolbar { flex-direction: column; align-items: stretch; }
        .create-btn, .filter-clear { width: 100%; justify-content: center; }
        .filter-bar { grid-template-columns: 1fr; }
        .pagination { flex-direction: column; align-items: center; }
        .modal-footer { flex-direction: column-reverse; }
        .modal-footer .btn-secondary, .modal-footer .btn-confirm { width: 100%; justify-content: center; }
    }
    @media (prefers-reduced-motion: reduce) { *, *::before, *::after { transition: none !important; animation: none !important; } }
</style>

<div class="content apps-page">
  <header class="pp-head">
        <h2 class="pp-head-title">Country & Address Management</h2>
        <p class="pp-head-sub">Manage partner countries and their associated addresses.</p>
    </header>

  <form method="get" id="searchForm" class="toolbar apps-toolbar">
    <?php /* keep ?page=countries_addresses (and anything else) so the dashboard stays on this page */ ?>
    <?php foreach ($keepQ as $k => $v): if (!is_scalar($v)) continue; ?>
      <input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>">
    <?php endforeach; ?>
    <?php foreach (['f_country' => $fCountry, 'f_region' => $fRegion, 'f_province' => $fProvince, 'f_city' => $fCity] as $k => $v): if ($v === '') continue; ?>
      <input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>">
    <?php endforeach; ?>
    <div class="search-wrap">
      <i class="fa-solid fa-magnifying-glass"></i>
      <input type="text" id="searchInput" name="q" placeholder="Search countries, regions, cities…" value="<?= h($searchQ) ?>">
    </div>
    <?php if ($hasFilter): ?>
      <a class="filter-clear" href="?<?= h(http_build_query($keepQ)) ?>" title="Clear filters"><i class="fa-solid fa-xmark"></i> Clear</a>
    <?php endif; ?>
    <button type="button" class="create-btn" id="btnAddCountry">
      <i class="fa-solid fa-plus"></i> Add Country / Address
    </button>
  </form>

  <form method="get" class="filter-bar" id="filterForm">
    <?php foreach ($keepQ as $k => $v): if (!is_scalar($v)) continue; ?>
      <input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>">
    <?php endforeach; ?>
    <input type="hidden" name="q" value="<?= h($searchQ) ?>">
    <div class="filter-item">
      <label for="f_country">Country</label>
      <select name="f_country" id="f_country" onchange="this.form.submit()">
        <option value="">All Countries</option>
        <?php foreach ($optCountries as $c): ?>
          <option value="<?= h($c) ?>" <?= $fCountry === $c ? 'selected' : '' ?>><?= h($c) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="filter-item">
      <label for="f_region">Region</label>
      <select name="f_region" id="f_region" onchange="this.form.submit()" <?= $fCountry === '' ? 'disabled' : '' ?>>
        <option value="">All Regions</option>
        <?php foreach ($optRegions as $r): ?>
          <option value="<?= h($r) ?>" <?= $fRegion === $r ? 'selected' : '' ?>><?= h($r) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="filter-item">
      <label for="f_province">Province</label>
      <select name="f_province" id="f_province" onchange="this.form.submit()" <?= $fRegion === '' ? 'disabled' : '' ?>>
        <option value="">All Provinces</option>
        <?php foreach ($optProvinces as $p): ?>
          <option value="<?= h($p) ?>" <?= $fProvince === $p ? 'selected' : '' ?>><?= h($p) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="filter-item">
      <label for="f_city">City</label>
      <select name="f_city" id="f_city" onchange="this.form.submit()" <?= $fProvince === '' ? 'disabled' : '' ?>>
        <option value="">All Cities</option>
        <?php foreach ($optCities as $ct): ?>
          <option value="<?= h($ct) ?>" <?= $fCity === $ct ? 'selected' : '' ?>><?= h($ct) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
  </form>

  <div class="table-card">
    <table id="countriesTable">
      <thead>
        <tr>
          <th>Country</th>
          <th>Region</th>
          <th>Province</th>
          <th>City</th>
          <th>Full Address</th>
          <th>Status</th>
          <th class="actions-cell">Action</th>
        </tr>
      </thead>
      <tbody id="countriesBody">
        <?php if (!empty($countries)): ?>
          <?php foreach ($countries as $row): ?>
            <?php
              $status   = $row['status'] ?? 'active';
              $isActive = (strtolower($status) === 'active');
              $displayStatus = $isActive ? 'Active' : 'Inactive';
              $fullAddress = buildFullAddress($row);
            ?>
        <tr data-id="<?= (int)$row['id'] ?>">
            <td>
                <div class="country-cell">
                    <div class="country-icon"><i class="fa fa-flag"></i></div>
                    <div class="country-info"><strong><?= h($row['country_name']) ?></strong></div>
                </div>
            </td>
            <td><?= h($row['region']) ?></td>
            <td><?= h($row['province']) ?></td>
            <td><?= h($row['city']) ?></td>
            <td class="address-cell" title="<?= h($fullAddress) ?>"><?= h($fullAddress) ?></td>
            <td>
                <button type="button" class="status-badge status-toggle <?= $isActive ? 'status-active' : 'status-inactive' ?>" title="Click to <?= $isActive ? 'deactivate' : 'activate' ?>" data-id="<?= (int)$row['id'] ?>" data-status="<?= h($displayStatus) ?>">
                    <?= h($displayStatus) ?>
                </button>
            </td>
            <td class="actions-cell">
                <?php $rowLabel = trim(implode(', ', array_filter([$row['city'] ?? '', $row['province'] ?? '', $row['country_name'] ?? '']))); ?>
                <div class="actions">
                  <button type="button" class="action-btn edit-btn" title="Edit" aria-label="Edit <?= h($rowLabel) ?>" data-id="<?= (int)$row['id'] ?>" data-country="<?= h($row['country_name']) ?>" data-region="<?= h($row['region']) ?>" data-province="<?= h($row['province']) ?>" data-city="<?= h($row['city']) ?>" data-postal="<?= h($row['postal_code'] ?? '') ?>" data-address="<?= h($row['street_address']) ?>">
                    <i class="fa-solid fa-pen"></i>
                  </button>
                  <button type="button" class="action-btn delete-btn" title="Delete" aria-label="Delete <?= h($rowLabel) ?>" data-id="<?= (int)$row['id'] ?>">
                    <i class="fa-solid fa-trash"></i>
                  </button>
                </div>
            </td>
        </tr>
          <?php endforeach; ?>
        <?php else: ?>
          <tr>
              <td colspan="7">
                  <div class="empty-state" style="text-align:center; padding:40px;">
                      <div class="empty-state-icon" style="font-size:2rem; color:#94a3b8; margin-bottom:12px;"><i class="fa-solid fa-earth-americas"></i></div>
                      <h3 style="margin-bottom:6px; color:#0f172a;">No Countries Found</h3>
                      <p style="color:#64748b; font-size:0.85rem;">No country and address records match your criteria.</p>
                  </div>
              </td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>

    <div class="pagination">
        <span>Showing <?= count($countries) ?> of <?= $totalCount ?> Countries Addresses<?= $hasFilter ? ' (filtered)' : '' ?></span>
        <div class="pages">
            <?php
                $baseQ = $_GET;
                unset($baseQ['p']);
            ?>
            <?php if ($page > 1): ?>
                <a class="page-arrow" href="?<?= h(http_build_query(array_merge($baseQ, ['p' => $page - 1]))) ?>"><i class="fa fa-angle-left"></i></a>
            <?php else: ?>
                <button class="page-arrow" disabled><i class="fa fa-angle-left"></i></button>
            <?php endif; ?>

            <?php
              $start = max(1, $page - 2);
              $end   = min($totalPages, $page + 2);
              for ($i = $start; $i <= $end; $i++):
            ?>
                <a href="?<?= h(http_build_query(array_merge($baseQ, ['p' => $i]))) ?>" class="<?= $i === $page ? 'active' : '' ?>"><?= $i ?></a>
            <?php endfor; ?>

            <?php if ($page < $totalPages): ?>
                <a class="page-arrow" href="?<?= h(http_build_query(array_merge($baseQ, ['p' => $page + 1]))) ?>"><i class="fa fa-angle-right"></i></a>
            <?php else: ?>
                <button class="page-arrow" disabled><i class="fa fa-angle-right"></i></button>
            <?php endif; ?>
        </div>
    </div>
  </div>
</div>

<!-- MODALS -->
<div class="modal-overlay" id="countryModal">
  <div class="modal-box">
    <div class="modal-header">
      <div class="modal-header-left">
        <div class="modal-icon"><i class="fa-solid fa-earth-americas" id="modalIcon"></i></div>
        <div>
          <h3 id="modalTitle">Add Country / Address</h3>
          <p class="modal-subtitle" id="modalSubtitle">Create a new country record</p>
        </div>
      </div>
      <button type="button" class="modal-close" id="modalClose">&times;</button>
    </div>

    <form id="countryForm">
      <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
      <input type="hidden" name="action" id="formAction" value="add">
      <input type="hidden" name="id" id="formId" value="">

      <div class="modal-body">
        <div class="form-row">
          <div class="form-group">
            <label class="form-label" for="country_name"><i class="fa-solid fa-flag"></i> Country Name *</label>
            <div class="combo">
              <input type="text" id="country_name" name="country_name" class="form-input" placeholder="Type a letter to search…" maxlength="100" autocomplete="off">
              <ul class="combo-list" id="country_list"></ul>
            </div>
          </div>
          <div class="form-group">
            <label class="form-label" for="region"><i class="fa-solid fa-map"></i> Region <span id="regionStar">*</span></label>
            <div class="combo">
              <input type="text" id="region" name="region" class="form-input" placeholder="Type a letter to search…" maxlength="100" autocomplete="off">
              <ul class="combo-list" id="region_list"></ul>
            </div>
          </div>
          <div class="form-group">
            <label class="form-label" for="province"><i class="fa-solid fa-location-dot"></i> Province/State <span id="provinceStar">*</span></label>
            <div class="combo">
              <input type="text" id="province" name="province" class="form-input" placeholder="Type a letter to search…" maxlength="100" autocomplete="off">
              <ul class="combo-list" id="province_list"></ul>
            </div>
          </div>
          <div class="form-group">
            <label class="form-label" for="city">City/Municipality</label>
            <div class="combo">
              <input type="text" id="city" name="city" class="form-input" placeholder="Type a letter to search…" maxlength="100" autocomplete="off">
              <ul class="combo-list" id="city_list"></ul>
            </div>
          </div>
          <div class="form-group">
            <label class="form-label" for="postal_code">Postal Code</label>
            <input type="text" id="postal_code" name="postal_code" class="form-input" placeholder="e.g. 100-0001" maxlength="20">
          </div>
        </div>
        <div class="form-group">
          <label class="form-label" for="street_part"><i class="fa-solid fa-road"></i> Street / Building / Barangay</label>
          <input type="text" id="street_part" class="form-input" placeholder="e.g. 123 Rizal St., Brgy. Poblacion" maxlength="200" autocomplete="off">
        </div>
        <div class="form-group">
          <label class="form-label" for="address" style="justify-content:space-between;">
            <span><i class="fa-solid fa-location-dot"></i> Complete Address</span>
            <button type="button" id="btnRegen" class="regen-btn"><i class="fa-solid fa-wand-magic-sparkles"></i> Auto-generate</button>
          </label>
          <textarea id="address" name="address" class="form-input" placeholder="Generated automatically from the selections above…" maxlength="500"></textarea>
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn-secondary" id="modalCancel">Cancel</button>
        <button type="submit" class="btn-confirm" id="formSubmit"><i class="fa-solid fa-check"></i> <span id="formSubmitLabel">Save</span></button>
      </div>
    </form>
  </div>
</div>

<div class="modal-overlay" id="deleteModal">
  <div class="modal-box" style="width:420px;">
    <div class="modal-header">
      <div class="modal-header-left">
        <div class="modal-icon" style="background:#fff5f5;color:#dc2626;"><i class="fa-solid fa-triangle-exclamation"></i></div>
        <div>
          <h3>Delete Record</h3>
          <p class="modal-subtitle">This action cannot be undone</p>
        </div>
      </div>
      <button type="button" class="modal-close" id="deleteModalClose">&times;</button>
    </div>
    <div class="modal-body">
      <p style="font-size:13.5px;color:#475569;line-height:1.6;">Are you sure you want to permanently delete this country/address record?</p>
    </div>
    <div class="modal-footer">
      <button type="button" class="btn-secondary" id="deleteCancel">Cancel</button>
      <button type="button" class="btn-confirm" id="deleteConfirm" style="background:#dc2626;"><i class="fa-solid fa-trash"></i> Delete</button>
    </div>
  </div>
</div>

<div class="toast" id="toast">
  <i class="fa-solid fa-circle-check"></i> <span id="toastMessage">Saved successfully</span>
</div>

<script>
  window.COUNTRIES_CSRF = <?= json_encode($csrfToken) ?>;
</script>

<script>
document.addEventListener("DOMContentLoaded", () => {
  const csrfToken = window.COUNTRIES_CSRF;
const endpoint = window.location.pathname + '?page=countries_addresses';
  /* ---------- DATA ---------- */
  const COUNTRIES = "Afghanistan,Albania,Algeria,Andorra,Angola,Antigua and Barbuda,Argentina,Armenia,Australia,Austria,Azerbaijan,Bahamas,Bahrain,Bangladesh,Barbados,Belarus,Belgium,Belize,Benin,Bhutan,Bolivia,Bosnia and Herzegovina,Botswana,Brazil,Brunei,Bulgaria,Burkina Faso,Burundi,Cabo Verde,Cambodia,Cameroon,Canada,Central African Republic,Chad,Chile,China,Colombia,Comoros,Congo,Costa Rica,Croatia,Cuba,Cyprus,Czech Republic,Denmark,Djibouti,Dominica,Dominican Republic,Ecuador,Egypt,El Salvador,Equatorial Guinea,Eritrea,Estonia,Eswatini,Ethiopia,Fiji,Finland,France,Gabon,Gambia,Georgia,Germany,Ghana,Greece,Grenada,Guatemala,Guinea,Guinea-Bissau,Guyana,Haiti,Honduras,Hungary,Iceland,India,Indonesia,Iran,Iraq,Ireland,Israel,Italy,Ivory Coast,Jamaica,Japan,Jordan,Kazakhstan,Kenya,Kiribati,Kuwait,Kyrgyzstan,Laos,Latvia,Lebanon,Lesotho,Liberia,Libya,Liechtenstein,Lithuania,Luxembourg,Madagascar,Malawi,Malaysia,Maldives,Mali,Malta,Marshall Islands,Mauritania,Mauritius,Mexico,Micronesia,Moldova,Monaco,Mongolia,Montenegro,Morocco,Mozambique,Myanmar,Namibia,Nauru,Nepal,Netherlands,New Zealand,Nicaragua,Niger,Nigeria,North Korea,North Macedonia,Norway,Oman,Pakistan,Palau,Palestine,Panama,Papua New Guinea,Paraguay,Peru,Philippines,Poland,Portugal,Qatar,Romania,Russia,Rwanda,Saint Kitts and Nevis,Saint Lucia,Saint Vincent and the Grenadines,Samoa,San Marino,Sao Tome and Principe,Saudi Arabia,Senegal,Serbia,Seychelles,Sierra Leone,Singapore,Slovakia,Slovenia,Solomon Islands,Somalia,South Africa,South Korea,South Sudan,Spain,Sri Lanka,Sudan,Suriname,Sweden,Switzerland,Syria,Taiwan,Tajikistan,Tanzania,Thailand,Timor-Leste,Togo,Tonga,Trinidad and Tobago,Tunisia,Turkey,Turkmenistan,Tuvalu,Uganda,Ukraine,United Arab Emirates,United Kingdom,United States,Uruguay,Uzbekistan,Vanuatu,Vatican City,Venezuela,Vietnam,Yemen,Zambia,Zimbabwe".split(",");

  /* Countries that have no province/state subdivision in the UI. */
  const NO_PROVINCE_COUNTRIES = new Set([
    "singapore","monaco","vatican city","san marino","liechtenstein","andorra",
    "malta","luxembourg","bahrain","nauru","tuvalu","marshall islands","palau",
    "kiribati","maldives","seychelles","mauritius","comoros","sao tome and principe",
    "antigua and barbuda","barbados","grenada","dominica","saint kitts and nevis",
    "saint lucia","saint vincent and the grenadines","trinidad and tobago","brunei",
    "timor-leste","djibouti"
  ]);

  // Country -> Region -> Province -> [Cities]  (Philippines built-in)
  const LOCATIONS = {
    "Philippines": {
      "Metro Manila": {
        "Capital District (1st District)": ["Manila"],
        "Eastern Manila District (2nd District)": ["Mandaluyong","Marikina","Pasig","Quezon City","San Juan"],
        "Northern Manila District (3rd District)": ["Caloocan","Malabon","Navotas","Valenzuela"],
        "Southern Manila District (4th District)": ["Las Piñas","Makati","Muntinlupa","Parañaque","Pasay","Pateros","Taguig"]
      },
      "Ilocos Region": { "Ilocos Norte": ["Laoag","Batac"], "Ilocos Sur": ["Vigan","Candon"], "La Union": ["San Fernando","Bauang"], "Pangasinan": ["Agno","Aguilar","Alcala","Anda","Asingan","Balungao","Bani","Basista","Bautista","Bayambang","Binalonan","Binmaley","Bolinao","Bugallon","Burgos","Calasiao","Dasol","Infanta","Labrador","Laoac","Lingayen","Mabini","Malasiqui","Manaoag","Mangaldan","Mangatarem","Mapandan","Natividad","Pozorrubio","Rosales","San Fabian","San Jacinto","San Manuel","San Nicolas","San Quintin","Santa Barbara","Santa Maria","Santo Tomas","Sison","Sual","Umingan","Urbiztondo","Villasis"] },
      "Cagayan Valley": { "Batanes": [], "Cagayan": ["Tuguegarao"], "Isabela": ["Ilagan","Cauayan","Santiago"], "Nueva Vizcaya": ["Bayombong"], "Quirino": [] },
      "Central Luzon": { "Aurora": [], "Bataan": ["Balanga"], "Bulacan": ["Malolos","Meycauayan","San Jose del Monte"], "Nueva Ecija": ["Cabanatuan","Gapan","Palayan","San Jose"], "Pampanga": ["Angeles","San Fernando","Mabalacat"], "Tarlac": ["Tarlac City"], "Zambales": ["Olongapo"] },
      "Calabarzon": { "Batangas": ["Batangas City","Lipa","Tanauan"], "Cavite": ["Bacoor","Cavite City","Dasmariñas","Imus","Naic","Tagaytay","Trece Martires","General Trias","Carmona"], "Laguna": ["Calamba","San Pablo","Santa Rosa","Biñan","Cabuyao","San Pedro"], "Quezon": ["Lucena","Tayabas"], "Rizal": ["Antipolo"] },
      "Mimaropa": { "Marinduque": [], "Occidental Mindoro": [], "Oriental Mindoro": ["Calapan"], "Palawan": ["Puerto Princesa"], "Romblon": [] },
      "Bicol Region": { "Albay": ["Legazpi","Ligao","Tabaco"], "Camarines Norte": [], "Camarines Sur": ["Naga","Iriga"], "Catanduanes": [], "Masbate": [], "Sorsogon": ["Sorsogon City"] },
      "Western Visayas": { "Aklan": [], "Antique": [], "Capiz": ["Roxas"], "Guimaras": [], "Iloilo": ["Iloilo City","Passi"], "Negros Occidental": ["Bacolod","Bago","Kabankalan"] },
      "Central Visayas": { "Bohol": ["Tagbilaran"], "Cebu": ["Cebu City","Lapu-Lapu","Mandaue","Talisay"], "Negros Oriental": ["Dumaguete"], "Siquijor": [] },
      "Eastern Visayas": { "Biliran": [], "Eastern Samar": [], "Leyte": ["Tacloban","Ormoc"], "Northern Samar": [], "Samar": [], "Southern Leyte": [] },
      "Zamboanga Peninsula": { "Zamboanga del Norte": ["Dipolog","Dapitan"], "Zamboanga del Sur": ["Pagadian"], "Zamboanga Sibugay": [] },
      "Northern Mindanao": { "Bukidnon": ["Malaybalay","Valencia"], "Camiguin": [], "Lanao del Norte": ["Iligan"], "Misamis Occidental": ["Oroquieta","Ozamiz"], "Misamis Oriental": ["Cagayan de Oro"] },
      "Davao Region": { "Davao de Oro": [], "Davao del Norte": ["Tagum"], "Davao del Sur": ["Davao City","Digos"], "Davao Occidental": [], "Davao Oriental": ["Mati"] },
      "Soccsksargen": { "Cotabato": ["Kidapawan"], "Sarangani": [], "South Cotabato": ["General Santos","Koronadal"], "Sultan Kudarat": [] },
      "Caraga": { "Agusan del Norte": ["Butuan"], "Agusan del Sur": [], "Dinagat Islands": [], "Surigao del Norte": ["Surigao City"], "Surigao del Sur": ["Tandag","Bislig"] },
      "Cordillera Administrative Region": { "Abra": [], "Apayao": [], "Benguet": ["Baguio"], "Ifugao": [], "Kalinga": [], "Mountain Province": [] },
      "BARMM": { "Basilan": [], "Lanao del Sur": ["Marawi"], "Maguindanao del Norte": [], "Maguindanao del Sur": [], "Sulu": [], "Tawi-Tawi": [] }
    }
  };

  /* ---------- ELEMENTS ---------- */
  const addBtn = document.getElementById("btnAddCountry");
  const tableBody = document.getElementById("countriesBody");
  const searchForm = document.getElementById("searchForm");
  const searchInput = document.getElementById("searchInput");

  const form = document.getElementById("countryForm");
  const formAction = document.getElementById("formAction");
  const formId = document.getElementById("formId");
  const submitLabel = document.getElementById("formSubmitLabel");

  const postalInput = document.getElementById("postal_code");
  const addressInput = document.getElementById("address");

  const modal = document.getElementById("countryModal");
  const deleteModal = document.getElementById("deleteModal");
  const modalTitle = document.getElementById("modalTitle");
  const modalSubtitle = document.getElementById("modalSubtitle");
  const modalIcon = document.getElementById("modalIcon");

  const toast = document.getElementById("toast");
  const toastMessage = document.getElementById("toastMessage");

  const regionStar = document.getElementById("regionStar");
  const provinceStar = document.getElementById("provinceStar");

  let deleteId = null;
  let toastTimer = null;

  /* ---------- TYPE-AHEAD DROPDOWNS ---------- */
  const LEVELS = ["country", "region", "province", "city"];
  const IDS = { country: "country_name", region: "region", province: "province", city: "city" };
  const LABELS = { country: "Country", region: "Region", province: "Province/State", city: "City" };
  const combos = {};
  LEVELS.forEach((l) => {
    combos[l] = {
      input: document.getElementById(IDS[l]),
      list: document.getElementById(l + "_list"),
      label: LABELS[l],
      items: [],
      active: -1
    };
  });
  const countryInput = combos.country.input;
  let original = { country: "", region: "", province: "", city: "" };

  function esc(s) {
    return String(s).replace(/&/g, "&amp;").replace(/"/g, "&quot;").replace(/</g, "&lt;").replace(/>/g, "&gt;");
  }

  /* ---------- WORLD DATA ---------- */
  const API = "https://countriesnow.space/api/v0.1";
  const remote = { states: {}, cities: {} };
  const pending = {};
  const failed = {};

  let OFFLINE = null;
  let offlinePromise = null;
  function loadOffline() {
    if (OFFLINE) return Promise.resolve(OFFLINE);
    if (!offlinePromise) {
      offlinePromise = fetch('locations-full.json')
        .then(r => r.ok ? r.json() : {})
        .then(j => { OFFLINE = j || {}; return OFFLINE; })
        .catch(() => (OFFLINE = {}));
    }
    return offlinePromise;
  }

  const val = (l) => combos[l].input.value.trim();
  const hasBuiltIn = (c) => Object.prototype.hasOwnProperty.call(LOCATIONS, c);
  const sortAZ = (arr) => arr.filter(Boolean).sort((a, b) => a.localeCompare(b));
  const hasNoProvinces = (c) => NO_PROVINCE_COUNTRIES.has((c || "").toLowerCase());

  async function postJSON(path, payload) {
    const res = await fetch(API + path, {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(payload)
    });
    if (!res.ok) throw new Error("HTTP " + res.status);
    const text = await res.text();
    try {
      return JSON.parse(text);   // callers read .states / the city array from this
    } catch {
      console.error("Location lookup returned invalid JSON:", text);
      throw new Error("invalid JSON");   // falls back to locations-full.json
    }
  }

  function refreshOpenLists() {
    LEVELS.forEach((l) => { if (combos[l].list.classList.contains("open")) renderList(l); });
  }

  function loadStates(country) {
    const key = "s|" + country;
    if (!country || !COUNTRIES.includes(country) || hasBuiltIn(country) ||
        hasNoProvinces(country) ||
        remote.states[country] || pending[key] || failed[key]) return;
    pending[key] = true;

    postJSON("/countries/states", { country })
      .then(d => {
        const raw = (d && d.data && d.data.states) || (d && d.states) || [];
        const states = sortAZ(raw.map(x => x.name));
        if (states.length) remote.states[country] = states;
        else failed[key] = true;
      })
      .catch(async (err) => {
        const off = await loadOffline();
        const entry = off[country];
        if (entry) {
          remote.states[country] = sortAZ(Object.keys(entry));
        } else if (err.message && /^HTTP 4/.test(err.message)) {
          failed[key] = true; // permanent 4xx — no point retrying
        }
        // network / 5xx: leave uncached so a later focus retries
      })
      .finally(() => { delete pending[key]; refreshOpenLists(); });
  }

  function stripSuffix(n) {
    return n.replace(/\s+(Prefecture|Province|State|Region|Department|County|District|Governorate)$/i, "");
  }

  function loadCities(country, state) {
    const key = "c|" + country + "|" + state;
    if (!country || !state || !COUNTRIES.includes(country) || hasBuiltIn(country) ||
        remote.cities[country + "|" + state] || pending[key] || failed[key]) return;
    pending[key] = true;

    const attempt = (st) => postJSON("/countries/state/cities", { country, state: st });
    attempt(state)
      .catch(() => {
        const alt = stripSuffix(state);
        if (alt === state) throw new Error("no cities");
        return attempt(alt);
      })
      .then(d => {
        const cities = sortAZ(Array.isArray(d) ? d : (d && Array.isArray(d.data) ? d.data : []));
        if (cities.length) {
          remote.cities[country + "|" + state] = cities;
        } else {
          throw new Error("empty");
        }
      })
      .catch(async (err) => {
        const off = await loadOffline();
        const entry = off[country] && off[country][state];
        if (Array.isArray(entry)) {
          remote.cities[country + "|" + state] = sortAZ(entry);
        } else if (err.message && /^HTTP 4/.test(err.message)) {
          failed[key] = true;
        }
        // else: leave uncached to retry later
      })
      .finally(() => { delete pending[key]; refreshOpenLists(); });
  }

  function isLoading(level) {
    const c = val("country"), p = val("province");
    if (hasBuiltIn(c) || hasNoProvinces(c)) return false;
    if (level === "province") return !!pending["s|" + c];
    if (level === "city") return !!pending["c|" + c + "|" + p];
    return false;
  }

  function optionsFor(level) {
    const c = val("country"), r = val("region"), p = val("province");
    if (level === "country") return COUNTRIES;

    if (hasBuiltIn(c)) {
      const d = LOCATIONS[c];
      if (level === "region")   return Object.keys(d);
      if (level === "province") return d[r] ? Object.keys(d[r]) : [];
      if (level === "city")     return (d[r] && d[r][p]) ? d[r][p].filter(Boolean) : [];
      return [];
    }

    if (hasNoProvinces(c)) {
      // No subdivisions — user types city directly.
      if (level === "province") return [];
      if (level === "city")     return remote.cities[c + "|" + c] || [];
      return [];
    }

    if (level === "province") { loadStates(c); return remote.states[c] || []; }
    if (level === "city")     { loadCities(c, p); return remote.cities[c + "|" + p] || []; }
    return [];
  }

  function canonical(level, value) {
    const v = value.trim().toLowerCase();
    return optionsFor(level).find((o) => o.toLowerCase() === v) || null;
  }

  function suggest(level, term) {
    const all = optionsFor(level);
    const t = term.trim().toLowerCase();
    if (!t) return all;
    const starts = [], wordStarts = [];
    all.forEach((o) => {
      const low = o.toLowerCase();
      if (low.startsWith(t)) starts.push(o);
      else if (low.split(/[\s\-\/]+/).some((w) => w.startsWith(t))) wordStarts.push(o);
    });
    return starts.concat(wordStarts);
  }

  function highlight(level) {
    const c = combos[level];
    [...c.list.querySelectorAll("li[data-i]")].forEach((li, i) => {
      li.classList.toggle("active", i === c.active);
      if (i === c.active) li.scrollIntoView({ block: "nearest" });
    });
  }

  function closeList(level) {
    combos[level].list.classList.remove("open");
    combos[level].active = -1;
  }

  function renderList(level) {
    const c = combos[level];
    const term = c.input.value.trim();
    c.items = suggest(level, term);
    c.active = (term && c.items.length) ? 0 : -1;

    if (!c.items.length) {
      let msg;
      if (isLoading(level)) msg = "Loading…";
      else if (level === "country") msg = "No matching country";
      else if (level === "region" && !hasBuiltIn(val("country"))) msg = "Optional for this country — leave blank or type it";
      else if (level === "province" && hasNoProvinces(val("country"))) msg = "Not used for this country — optional";
      else if (!optionsFor(level).length) msg = "No list available — type it manually";
      else msg = "No match — you can type it manually";
      c.list.innerHTML = '<li class="combo-empty">' + msg + "</li>";
    } else {
      c.list.innerHTML = c.items.map((o, i) => '<li data-i="' + i + '">' + esc(o) + "</li>").join("");
    }
    c.list.classList.add("open");
    highlight(level);
  }

  function clearChildren(level) {
    LEVELS.slice(LEVELS.indexOf(level) + 1).forEach((l) => {
      if (combos[l].input.value !== "") {
        combos[l].input.value = "";
      }
      closeList(l);
    });
  }

  function choose(level, value) {
    const c = combos[level];
    const changed = c.input.value !== value;
    c.input.value = value;
    closeList(level);
    if (changed) clearChildren(level);
    afterChange(level);
  }

  LEVELS.forEach((level) => {
    const c = combos[level];

    c.input.addEventListener("focus", () => renderList(level));

    c.input.addEventListener("input", () => {
      // Only clear children when the parent value actually changes meaningfully
      if (level !== "city") clearChildren(level);
      renderList(level);
      afterChange(level);
    });

    c.input.addEventListener("keydown", (e) => {
      const open = c.list.classList.contains("open");
      if (e.key === "ArrowDown") {
        e.preventDefault();
        if (!open) { renderList(level); return; }
        if (c.items.length) { c.active = (c.active + 1) % c.items.length; highlight(level); }
      } else if (e.key === "ArrowUp") {
        e.preventDefault();
        if (open && c.items.length) { c.active = (c.active - 1 + c.items.length) % c.items.length; highlight(level); }
      } else if (e.key === "Enter") {
        if (open && c.active >= 0 && c.items[c.active]) {
          e.preventDefault();
          choose(level, c.items[c.active]);
        }
      } else if (e.key === "Escape") {
        if (open) { e.stopPropagation(); closeList(level); }
      } else if (e.key === "Tab") {
        closeList(level);
      }
    });

    c.input.addEventListener("blur", () => {
      closeList(level);
      const canon = canonical(level, c.input.value);
      if (canon) c.input.value = canon;
      afterChange(level);
    });

    c.list.addEventListener("mousedown", (e) => {
      e.preventDefault();
      const li = e.target.closest("li[data-i]");
      if (li) choose(level, c.items[Number(li.dataset.i)]);
    });
  });

  function setLocation(country, region, province, city) {
    combos.country.input.value = country || "";
    combos.region.input.value = region || "";
    combos.province.input.value = province || "";
    combos.city.input.value = city || "";
    original = { country: country || "", region: region || "", province: province || "", city: city || "" };
    LEVELS.forEach(closeList);
    loadStates(val("country"));
    loadCities(val("country"), val("province"));
    updateRequiredStars();
  }

  /* ---------- COMPLETE ADDRESS GENERATOR ---------- */
  const streetInput = document.getElementById("street_part");
  const regenBtn = document.getElementById("btnRegen");
  let addrManual = false;

  function updateRequiredStars() {
    const c = val("country");
    // Region required only for built-in (PH) list, optional elsewhere
    regionStar.style.display = (!c || hasBuiltIn(c)) ? "" : "none";
    // Province required unless the country has no provinces
    provinceStar.style.display = (!c || hasNoProvinces(c)) ? "none" : "";
  }

  function buildAddress() {
    const parts = [streetInput.value.trim(), val("city"), val("province"), val("region"), postalInput.value.trim(), val("country")];
    const seen = new Set();
    return parts.filter((p) => {
      if (!p) return false;
      const k = p.toLowerCase();
      if (seen.has(k)) return false;
      seen.add(k);
      return true;
    }).join(", ");
  }

  function autoAddress() {
    if (!addrManual) addressInput.value = buildAddress();
  }

  function afterChange(level) {
    if (level === "country") loadStates(val("country"));
    if (level === "province") loadCities(val("country"), val("province"));
    updateRequiredStars();
    autoAddress();
  }

  streetInput.addEventListener("input", autoAddress);
  postalInput.addEventListener("input", autoAddress);
  addressInput.addEventListener("input", () => { addrManual = addressInput.value.trim() !== ""; });
  regenBtn.addEventListener("click", () => {
    addrManual = false;
    autoAddress();
    showToast("Address generated.");
  });

  /* ---------- UI HELPERS ---------- */
  function showToast(message, type = "success") {
    toastMessage.textContent = message;
    toast.classList.remove("toast--success", "toast--error");
    toast.classList.add(type === "error" ? "toast--error" : "toast--success");
    toast.querySelector("i").className = type === "error" ? "fa-solid fa-circle-exclamation" : "fa-solid fa-circle-check";
    toast.classList.add("toast--show");
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => toast.classList.remove("toast--show"), 3200);
  }

  const openModal = () => modal.classList.add("open");
  const closeModal = () => modal.classList.remove("open");
  const openDeleteModal = () => deleteModal.classList.add("open");
  const closeDeleteModal = () => deleteModal.classList.remove("open");

  function resetForm() {
    form.reset();
    formId.value = "";
    formAction.value = "add";
    addrManual = false;
    setLocation("", "", "", "");
  }

  /* ---------- EVENTS ---------- */
  addBtn.addEventListener("click", () => {
    resetForm();
    modalTitle.textContent = "Add Country / Address";
    modalSubtitle.textContent = "Create a new country record";
    modalIcon.className = "fa-solid fa-earth-americas";
    submitLabel.textContent = "Save";
    openModal();
    countryInput.focus();
  });

  tableBody.addEventListener("click", (e) => {
    const editBtn = e.target.closest(".edit-btn");
    const deleteBtn = e.target.closest(".delete-btn");
    const statusBtn = e.target.closest(".status-toggle");

    if (editBtn) {
      resetForm();
      formAction.value = "edit";
      formId.value = editBtn.dataset.id;

      setLocation(
        editBtn.dataset.country || "",
        editBtn.dataset.region || "",
        editBtn.dataset.province || "",
        editBtn.dataset.city || ""
      );
      postalInput.value = editBtn.dataset.postal || "";
      addressInput.value = editBtn.dataset.address || "";
      addrManual = addressInput.value.trim() !== "";

      modalTitle.textContent = "Edit Country / Address";
      modalSubtitle.textContent = "Update existing record";
      modalIcon.className = "fa-solid fa-pen";
      submitLabel.textContent = "Update";
      openModal();
      return;
    }

    if (deleteBtn) {
      deleteId = deleteBtn.dataset.id;
      openDeleteModal();
      return;
    }

    if (statusBtn) {
      statusBtn.disabled = true;
      const body = new URLSearchParams({ action: "toggle_status", id: statusBtn.dataset.id, csrf_token: csrfToken });
      fetch(endpoint, { method: "POST", body }).then(res => res.json()).then(data => {
        if (data.ok) {
          statusBtn.textContent = data.status;
          statusBtn.classList.toggle("status-active", data.status === "Active");
          statusBtn.classList.toggle("status-inactive", data.status !== "Active");
          statusBtn.title = data.status === "Active" ? "Click to deactivate" : "Click to activate";
        }
        statusBtn.disabled = false;
      }).catch(() => {
        statusBtn.disabled = false;
        showToast("Network error.", "error");
      });
    }
  });

  form.addEventListener("submit", async (e) => {
    e.preventDefault();

    for (const lvl of LEVELS) {
      const c = combos[lvl];
      const v = c.input.value.trim();
      if (!v) {
        const noProv = lvl === "province" && hasNoProvinces(val("country"));
        if (lvl === "city"
            || (lvl === "region" && !hasBuiltIn(val("country")))
            || noProv) continue;
        showToast(c.label + " is required.", "error");
        c.input.focus();
        return;
      }
      const canon = canonical(lvl, v);
      if (canon) {
        c.input.value = canon;
      } else if (optionsFor(lvl).length && v !== original[lvl]) {
        showToast("Please choose a valid " + c.label + " from the list.", "error");
        c.input.focus();
        return;
      }
    }

    const submitBtn = document.getElementById("formSubmit");
    submitBtn.disabled = true;

    try {
      const body = new URLSearchParams(new FormData(form));
      const res = await fetch(endpoint, { method: "POST", body });
      const data = await res.json();

      if (!data.ok) {
        showToast(data.error || "Something went wrong.", "error");
        return;
      }
      showToast("Saved successfully!");
      setTimeout(() => location.reload(), 700);
        } catch (err) {
      console.error("Fetch Error Details:", err); // <--- ADD THIS
      showToast("Network error: " + err.message, "error");
    } finally {
      submitBtn.disabled = false;
    }
  });

  document.getElementById("deleteConfirm").addEventListener("click", async () => {
    if (!deleteId) return;
    const confirmBtn = document.getElementById("deleteConfirm");
    confirmBtn.disabled = true;

    try {
      const body = new URLSearchParams({ action: "delete", id: deleteId, csrf_token: csrfToken });
      const res = await fetch(endpoint, { method: "POST", body });
      const data = await res.json();

      if (data.ok) {
        closeDeleteModal();
        showToast("Record deleted.");
        setTimeout(() => location.reload(), 700);
      } else {
        showToast(data.error || "Could not delete.", "error");
      }
    } catch (err) {
      showToast("Network error.", "error");
    } finally {
      confirmBtn.disabled = false;
      deleteId = null;
    }
  });

  document.getElementById("modalClose").onclick = closeModal;
  document.getElementById("modalCancel").onclick = closeModal;
  document.getElementById("deleteModalClose").onclick = closeDeleteModal;
  document.getElementById("deleteCancel").onclick = closeDeleteModal;

  /* ---------- SERVER-SIDE SEARCH (debounced GET) ---------- */
  let searchTimer = null;
  searchInput.addEventListener("input", () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => {
      searchForm.submit();
    }, 450);
  });
});
</script>