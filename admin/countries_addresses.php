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

<link rel="stylesheet" href="../asset/css/admin/countries_addresses.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/countries_addresses.css') ?>">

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

<script src="../asset/js/admin/countries_addresses.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/countries_addresses.js') ?>"></script>