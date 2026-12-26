<?php
require_once __DIR__ . '/admin_staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/admin_role_helpers.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* AUTH & ROLE */
if (!isset($_SESSION['user_id'])) {
    header('Location: ../public/admin_login.php');
    exit();
}
if (!canManagePartners()) {
    http_response_code(403);
    exit('Access denied.');
}

/* CSRF TOKEN */
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$pdo = db();

/* logo_path / website_url come from database/migrations/migration_add_partner_logo_website.sql */
$partnerColumns = [];
try {
    foreach ($pdo->query("SHOW COLUMNS FROM partners")->fetchAll(PDO::FETCH_ASSOC) as $c) $partnerColumns[strtolower((string)$c['Field'])] = true;
} catch (Throwable $e) {
    error_log('partners columns: ' . $e->getMessage());
}
$partnerHasLogo    = isset($partnerColumns['logo_path']);
$partnerHasWebsite = isset($partnerColumns['website_url']);

/* Logo rules (shared by server check and the form hint). */
const PARTNER_LOGO_MAX_BYTES = 2 * 1024 * 1024; // 2 MB
const PARTNER_LOGO_MIMES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

function formatContactName(?string $first, ?string $mi, ?string $last): string {
    $first = trim((string)$first); $mi = trim((string)$mi); $last = trim((string)$last);
    $parts = [];
    if ($first !== '') $parts[] = $first;
    if ($mi !== '')    $parts[] = strtoupper($mi) . '.';
    if ($last !== '')  $parts[] = $last;
    return $parts ? implode(' ', $parts) : 'N/A';
}

/** Nature of partnership: value saved => label shown. Also used by the MOA reader. */
const PARTNERSHIP_TYPES = [
    'trainings'           => 'Trainings',
    'conferences'         => 'Conferences',
    'research'            => 'Research',
    'staff exchange'      => 'Staff exchange',
    'student exchange'    => 'Student exchange / internship',
    'academic programs'   => 'Academic programs',
    'community extension' => 'Community extension',
];

/** Full world country list (S11). Existing DB spellings are merged in below. */
const WORLD_COUNTRIES = "Afghanistan|Albania|Algeria|Andorra|Angola|Antigua and Barbuda|Argentina|Armenia|Australia|Austria|Azerbaijan|Bahamas|Bahrain|Bangladesh|Barbados|Belarus|Belgium|Belize|Benin|Bhutan|Bolivia|Bosnia and Herzegovina|Botswana|Brazil|Brunei|Bulgaria|Burkina Faso|Burundi|Cabo Verde|Cambodia|Cameroon|Canada|Central African Republic|Chad|Chile|China|Colombia|Comoros|Congo|Costa Rica|Côte d'Ivoire|Croatia|Cuba|Cyprus|Czech Republic|Democratic Republic of the Congo|Denmark|Djibouti|Dominica|Dominican Republic|Ecuador|Egypt|El Salvador|Equatorial Guinea|Eritrea|Estonia|Eswatini|Ethiopia|Fiji|Finland|France|Gabon|Gambia|Georgia|Germany|Ghana|Greece|Grenada|Guatemala|Guinea|Guinea-Bissau|Guyana|Haiti|Honduras|Hong Kong|Hungary|Iceland|India|Indonesia|Iran|Iraq|Ireland|Israel|Italy|Jamaica|Japan|Jordan|Kazakhstan|Kenya|Kiribati|Kosovo|Kuwait|Kyrgyzstan|Laos|Latvia|Lebanon|Lesotho|Liberia|Libya|Liechtenstein|Lithuania|Luxembourg|Macau|Madagascar|Malawi|Malaysia|Maldives|Mali|Malta|Marshall Islands|Mauritania|Mauritius|Mexico|Micronesia|Moldova|Monaco|Mongolia|Montenegro|Morocco|Mozambique|Myanmar|Namibia|Nauru|Nepal|Netherlands|New Zealand|Nicaragua|Niger|Nigeria|North Korea|North Macedonia|Norway|Oman|Pakistan|Palau|Palestine|Panama|Papua New Guinea|Paraguay|Peru|Philippines|Poland|Portugal|Qatar|Romania|Russia|Rwanda|Saint Kitts and Nevis|Saint Lucia|Saint Vincent and the Grenadines|Samoa|San Marino|Sao Tome and Principe|Saudi Arabia|Senegal|Serbia|Seychelles|Sierra Leone|Singapore|Slovakia|Slovenia|Solomon Islands|Somalia|South Africa|South Korea|South Sudan|Spain|Sri Lanka|Sudan|Suriname|Sweden|Switzerland|Syria|Taiwan|Tajikistan|Tanzania|Thailand|Timor-Leste|Togo|Tonga|Trinidad and Tobago|Tunisia|Turkey|Turkmenistan|Tuvalu|Uganda|Ukraine|United Arab Emirates|United Kingdom|United States|Uruguay|Uzbekistan|Vanuatu|Vatican City|Venezuela|Vietnam|Yemen|Zambia|Zimbabwe";

/** Newly stored files in this request, so they can be removed if the save fails. */
$GLOBALS['newPartnerUploads'] = [];

function partnerUploadRoot(): string {
    return dirname(__DIR__);
}

function savePartnerUpload(string $field, array $allowedMimes, ?string $existing = null, int $maxBytes = 10 * 1024 * 1024): ?string
{
    if (!isset($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE) {
        return $existing;
    }

    $file = $_FILES[$field];
    if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > $maxBytes) {
        $label = $field === 'logo' ? 'The logo' : 'Each attachment';
        throw new RuntimeException($label . ' must be no larger than ' . round($maxBytes / 1048576, 1) . ' MB.');
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!isset($allowedMimes[$mime])) {
        throw new RuntimeException('Attachment type is not supported.');
    }

    $directory = partnerUploadRoot() . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'partners';
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('Unable to prepare partner attachment storage.');
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $allowedMimes[$mime];
    $target = $directory . DIRECTORY_SEPARATOR . $filename;
    if (!move_uploaded_file($file['tmp_name'], $target)) {
        throw new RuntimeException('Unable to save the partner attachment.');
    }
    $GLOBALS['newPartnerUploads'][] = $target;
    return 'uploads/partners/' . $filename;
}

function deletePartnerFile(string $relative): void {
    if (!preg_match('#^uploads/partners/[a-f0-9]{32}\.[a-z]{3,4}$#', $relative)) return;
    $full = partnerUploadRoot() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    if (is_file($full)) @unlink($full);
}

/* =========================================================
   AJAX HANDLERS (SAVE / DEACTIVATE)
   Runs before any HTML so the response is always clean JSON.
========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: application/json');

    if (!hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {
        echo json_encode(['success' => false, 'message' => 'Invalid CSRF token']);
        exit;
    }

    $action = $_POST['action'];

    /* Suggested institutions for a country, from database/data/world_institutions.json
       (built from the public Hipo university-domains-list, MIT licence). */
    if ($action === 'institutions') {
        $country = mb_strtolower(trim((string)($_POST['country'] ?? '')));
        $list = [];
        $file = dirname(__DIR__) . '/database/data/world_institutions.json';
        if ($country !== '' && is_file($file)) {
            static $world = null;
            $world = $world ?? (json_decode((string)file_get_contents($file), true) ?: []);
            foreach ($world as $name => $rows) {
                if (mb_strtolower($name) === $country) {
                    foreach ($rows as $r) $list[] = ['name' => $r[0], 'region' => $r[1] ?? '', 'web' => $r[2] ?? ''];
                    break;
                }
            }
        }
        echo json_encode(['success' => true, 'institutions' => $list], JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    /* Soft delete / restore: partner records are kept for accreditation / linked programs. */
    if ($action === 'deactivate' || $action === 'activate') {
        $id = (int)($_POST['id'] ?? 0);
        $newStatus = $action === 'activate' ? 'Active' : 'Inactive';
        if ($id <= 0) {
            echo json_encode(['success' => false, 'message' => 'Partner institution not found.']);
            exit;
        }
        try {
            $pdo->prepare("UPDATE partners SET status = ? WHERE id = ?")->execute([$newStatus, $id]);
            echo json_encode(['success' => true, 'status' => $newStatus]);
        } catch (PDOException $e) {
            error_log("partner $action: " . $e->getMessage());
            echo json_encode(['success' => false, 'message' => 'Unable to ' . $action . ' partner.']);
        }
        exit;
    }

    if ($action === 'save') {
        $id = (int)($_POST['edit_id'] ?? 0);
        $addressRecordId = (int)($_POST['address_record_id'] ?? 0);

        /* ---- Country (picked from the dropdown; resolved to a countries row on save) ---- */
        $typedCountry = trim((string)($_POST['country_name'] ?? ''));
        $known = [];
        foreach (explode('|', WORLD_COUNTRIES) as $n) { $known[mb_strtolower($n)] = $n; }
        foreach ($pdo->query("SELECT country_name FROM countries")->fetchAll(PDO::FETCH_COLUMN) as $n) {
            $n = trim((string)$n);
            if ($n !== '') $known[mb_strtolower($n)] = $n;
        }
        foreach ($pdo->query("SELECT DISTINCT country_name FROM countries_addresses")->fetchAll(PDO::FETCH_COLUMN) as $n) {
            $n = trim((string)$n);
            if ($n !== '') $known[mb_strtolower($n)] = $n;
        }
        $countryName = $known[mb_strtolower($typedCountry)] ?? '';
        if ($countryName === '') {
            echo json_encode(['success' => false, 'message' => 'Please pick a country from the list.']);
            exit;
        }

        /* ---- Address must belong to the chosen country ---- */
        $addrCount = $pdo->prepare("SELECT COUNT(*) FROM countries_addresses WHERE LOWER(status) = 'active' AND LOWER(country_name) = LOWER(?)");
        $addrCount->execute([$countryName]);
        $countryHasAddresses = (int)$addrCount->fetchColumn() > 0;

        if ($addressRecordId > 0) {
            $chk = $pdo->prepare("SELECT country_name FROM countries_addresses WHERE id = ?");
            $chk->execute([$addressRecordId]);
            $addrCountry = $chk->fetchColumn();
            if ($addrCountry === false || mb_strtolower(trim((string)$addrCountry)) !== mb_strtolower($countryName)) {
                echo json_encode(['success' => false, 'message' => 'The selected address does not belong to that country.']);
                exit;
            }
        } elseif ($countryHasAddresses) {
            echo json_encode(['success' => false, 'message' => 'Select the region, city and full address for this institution.']);
            exit;
        }

        $collaborationAreas = $_POST['collaboration_areas'] ?? [];
        $allowedAreas = array_keys(PARTNERSHIP_TYPES);
        if (!is_array($collaborationAreas) || array_diff($collaborationAreas, $allowedAreas)) {
            echo json_encode(['success' => false, 'message' => 'Select valid areas of collaboration.']);
            exit;
        }

        $institutionName = trim((string)($_POST['institution_name'] ?? ''));
        $contactEmail = trim((string)($_POST['contact_email'] ?? ''));

        if ($institutionName === '' || mb_strlen($institutionName) > 255) {
            echo json_encode(['success' => false, 'message' => 'Enter an institution name up to 255 characters.']);
            exit;
        }
        if ($contactEmail !== '' && !filter_var($contactEmail, FILTER_VALIDATE_EMAIL)) {
            echo json_encode(['success' => false, 'message' => 'Enter a valid contact email address.']);
            exit;
        }

        $websiteUrl = trim((string)($_POST['website_url'] ?? ''));
        if ($websiteUrl !== '' && !preg_match('#^https?://#i', $websiteUrl)) $websiteUrl = 'https://' . $websiteUrl;
        if ($websiteUrl !== '' && (mb_strlen($websiteUrl) > 500 || !filter_var($websiteUrl, FILTER_VALIDATE_URL))) {
            echo json_encode(['success' => false, 'message' => 'Enter a valid website address, e.g. https://www.example.edu.']);
            exit;
        }
        $logoUploaded = isset($_FILES['logo']) && ($_FILES['logo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        $removeLogo   = !empty($_POST['remove_logo']) && !$logoUploaded; // a new upload wins over "remove"
        if (!$partnerHasWebsite && $websiteUrl !== '') {
            echo json_encode(['success' => false, 'message' => 'The website field needs a database update first: run database/migrations/migration_add_partner_logo_website.sql.']);
            exit;
        }
        if (!$partnerHasLogo && $logoUploaded) {
            echo json_encode(['success' => false, 'message' => 'Logo upload needs a database update first: run database/migrations/migration_add_partner_logo_website.sql.']);
            exit;
        }

        $status = (string)($_POST['status'] ?? 'Active');
        if (!in_array($status, ['Active', 'Inactive'], true)) {
            echo json_encode(['success' => false, 'message' => 'Invalid status.']);
            exit;
        }

        $expiry = trim((string)($_POST['expiry_date'] ?? ''));
        if ($expiry !== '') {
            $d = DateTime::createFromFormat('Y-m-d', $expiry);
            if (!$d || $d->format('Y-m-d') !== $expiry) {
                echo json_encode(['success' => false, 'message' => 'Enter a valid expiry date.']);
                exit;
            }
        }

        // Agreement type lookup
        $agreementName = trim((string)($_POST['agreement_type'] ?? ''));
        $agreementId = null;
        if ($agreementName !== '') {
            $stmt = $pdo->prepare("SELECT id FROM agreement_types WHERE agreement_name = ? LIMIT 1");
            $stmt->execute([$agreementName]);
            $agreementId = $stmt->fetchColumn() ?: null;
        }

        $existingPartner = [];
        if ($id > 0) {
            $existingStmt = $pdo->prepare('SELECT profile_photos, brochure_path, moa_path' . ($partnerHasLogo ? ', logo_path' : '') . ' FROM partners WHERE id = ?');
            $existingStmt->execute([$id]);
            $existingPartner = $existingStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            if (!$existingPartner) {
                echo json_encode(['success' => false, 'message' => 'Partner institution not found.']);
                exit;
            }
        }

        $removedPhotos = [];
        try {
            $pdo->beginTransaction();

            /* find or create the countries row (write happens on save only) */
            $cs = $pdo->prepare("SELECT id FROM countries WHERE LOWER(country_name) = LOWER(?) ORDER BY (LOWER(status) = 'active') DESC, id ASC LIMIT 1");
            $cs->execute([$countryName]);
            $countryId = (int)($cs->fetchColumn() ?: 0);
            if ($countryId <= 0) {
                $pdo->prepare("INSERT INTO countries (country_name, status) VALUES (?, 'Active')")->execute([$countryName]);
                $countryId = (int)$pdo->lastInsertId();
            }

            /* photos: keep existing, drop ticked ones, add new (max 10) */
            $photoPaths = json_decode((string)($existingPartner['profile_photos'] ?? '[]'), true);
            $photoPaths = is_array($photoPaths) ? $photoPaths : [];
            $toRemove = $_POST['remove_photos'] ?? [];
            if (is_array($toRemove) && $toRemove) {
                $removedPhotos = array_values(array_intersect($photoPaths, $toRemove));
                $photoPaths = array_values(array_diff($photoPaths, $removedPhotos));
            }
            $photoMimes = ['image/jpeg' => 'jpg', 'image/png' => 'png'];
            if (isset($_FILES['profile_photos']) && is_array($_FILES['profile_photos']['name'] ?? null)) {
                foreach ($_FILES['profile_photos']['name'] as $index => $unusedName) {
                    if ($_FILES['profile_photos']['error'][$index] === UPLOAD_ERR_NO_FILE) {
                        continue;
                    }
                    $_FILES['_partner_photo'] = [
                        'name' => $_FILES['profile_photos']['name'][$index],
                        'type' => $_FILES['profile_photos']['type'][$index],
                        'tmp_name' => $_FILES['profile_photos']['tmp_name'][$index],
                        'error' => $_FILES['profile_photos']['error'][$index],
                        'size' => $_FILES['profile_photos']['size'][$index],
                    ];
                    $photoPaths[] = savePartnerUpload('_partner_photo', $photoMimes);
                }
                unset($_FILES['_partner_photo']);
            }
            $photoPaths = array_values(array_unique($photoPaths));
            if (count($photoPaths) > 10) {
                throw new RuntimeException('A partner can have at most 10 photos.');
            }

            $data = [
                'institution_name'     => $institutionName,
                'country_id'           => $countryId,
                'address_record_id'    => $addressRecordId > 0 ? $addressRecordId : null,
                'tagline'              => trim((string)($_POST['tagline'] ?? '')),
                'background'           => trim((string)($_POST['background'] ?? '')),
                'offerings'            => trim((string)($_POST['offerings'] ?? '')),
                'contact_first_name'   => trim((string)($_POST['contact_first_name'] ?? '')),
                'contact_middle_name'  => trim((string)($_POST['contact_mi'] ?? '')),
                'contact_last_name'    => trim((string)($_POST['contact_last_name'] ?? '')),
                'contact_email'        => $contactEmail,
                'agreement_type_id'    => $agreementId,
                'expiry_date'          => $expiry !== '' ? $expiry : null,
                'notes'                => trim((string)($_POST['notes'] ?? '')),
                'collaboration_areas'  => json_encode(array_values(array_unique($collaborationAreas))),
                'profile_photos'       => json_encode($photoPaths),
                'brochure_path'        => savePartnerUpload('brochure', [
                    'application/pdf' => 'pdf',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
                ], $existingPartner['brochure_path'] ?? null),
                'moa_path'             => savePartnerUpload('moa', [
                    'application/pdf' => 'pdf',
                    'application/msword' => 'doc',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
                ], $existingPartner['moa_path'] ?? null),
                'status'               => $status,
            ];
            if ($partnerHasWebsite) {
                $data['website_url'] = $websiteUrl !== '' ? $websiteUrl : null;
            }
            if ($partnerHasLogo) {
                $oldLogo = $existingPartner['logo_path'] ?? null;
                $data['logo_path'] = $removeLogo
                    ? null
                    : savePartnerUpload('logo', PARTNER_LOGO_MIMES, $oldLogo, PARTNER_LOGO_MAX_BYTES);
                if (!empty($oldLogo) && $data['logo_path'] !== $oldLogo) {
                    $removedPhotos[] = (string)$oldLogo; // old logo file is deleted after commit
                }
            }

            $cols = array_keys($data);
            if ($id > 0) {
                $set  = implode(', ', array_map(static function ($c) { return "$c = ?"; }, $cols));
                $stmt = $pdo->prepare("UPDATE partners SET $set WHERE id = ?");
                $stmt->execute(array_merge(array_values($data), [$id]));
                $savedId = $id;
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO partners (' . implode(', ', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')'
                );
                $stmt->execute(array_values($data));
                $savedId = (int)$pdo->lastInsertId();
            }
            $pdo->commit();

            foreach ($removedPhotos as $p) { deletePartnerFile((string)$p); }
            echo json_encode(['success' => true, 'id' => $savedId]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            foreach ($GLOBALS['newPartnerUploads'] as $f) { if (is_file($f)) @unlink($f); }
            error_log('partner save: ' . $e->getMessage());
            echo json_encode([
                'success' => false,
                'message' => $e instanceof RuntimeException ? $e->getMessage() : 'Database error while saving. Please try again.'
            ]);
        }
        exit;
    }
}

/* =========================================================
   FETCH DATA
========================================================= */
$limit  = 8;
$page   = isset($_GET['p']) ? max(1, (int)$_GET['p']) : 1;
$offset = ($page - 1) * $limit;

/* Tabs, search (school, country, contact) and country. They work across all pages. */
$views = [
    'site'   => ['On the website', "LOWER(COALESCE(p.status, 'active')) = 'active'"],
    'hidden' => ['Hidden', "LOWER(COALESCE(p.status, 'active')) <> 'active'"],
    'nodate' => ['Needs end date', 'p.expiry_date IS NULL'],
];
$view = isset($views[$_GET['view'] ?? '']) ? (string)$_GET['view'] : 'site';
$q    = trim((string)($_GET['q'] ?? ''));
$countryPick = trim((string)($_GET['country'] ?? ''));

$found = 'WHERE 1 = 1';
$searchParams = [];
if ($q !== '') {
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $found .= " AND (p.institution_name LIKE :q1
              OR c.country_name LIKE :q2
              OR CONCAT_WS(' ', p.contact_first_name, p.contact_middle_name, p.contact_last_name) LIKE :q3)";
    $searchParams = [':q1' => $like, ':q2' => $like, ':q3' => $like];
}
$partnerFrom = 'FROM partners p LEFT JOIN countries c ON c.id = p.country_id';
$tabCounts = [];
foreach ($views as $key => [, $rule]) {
    $st = $pdo->prepare("SELECT COUNT(*) $partnerFrom $found AND $rule");
    $st->execute($searchParams);
    $tabCounts[$key] = (int)$st->fetchColumn();
}
/* a search that finds partners only in another tab opens that tab */
if ($q !== '' && !isset($_GET['view']) && $tabCounts['site'] === 0 && $tabCounts['hidden'] > 0) $view = 'hidden';
$where = $found . ' AND ' . $views[$view][1];

/* Countries of this tab, the most partners first */
$st = $pdo->prepare("SELECT c.country_name, COUNT(*) AS n $partnerFrom $where AND c.country_name IS NOT NULL GROUP BY c.country_name ORDER BY n DESC, c.country_name");
$st->execute($searchParams);
$countryCounts = array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
if ($countryPick !== '') {
    $where .= ' AND c.country_name = :country';
    $searchParams[':country'] = $countryPick;
}

$countStmt = $pdo->prepare("SELECT COUNT(*) $partnerFrom $where");
$countStmt->execute($searchParams);
$totalPartners = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalPartners / $limit));
[$allPartners, $allCountries, $allShown] = array_map('intval', $pdo->query("SELECT COUNT(*), COUNT(DISTINCT country_id), SUM(LOWER(COALESCE(status, 'active')) = 'active') FROM partners")->fetch(PDO::FETCH_NUM));
if ($page > $totalPages) { $page = $totalPages; $offset = ($page - 1) * $limit; }

/* country choices for the searchable field: world list + anything already in the DB (read-only) */
$countryChoices = [];
foreach (explode('|', WORLD_COUNTRIES) as $n) { $countryChoices[mb_strtolower($n)] = $n; }
foreach ($pdo->query("SELECT country_name FROM countries WHERE LOWER(status) = 'active'")->fetchAll(PDO::FETCH_COLUMN) as $n) {
    $n = trim((string)$n);
    if ($n !== '') $countryChoices[mb_strtolower($n)] = $n;
}
foreach ($pdo->query("SELECT DISTINCT country_name FROM countries_addresses WHERE LOWER(status) = 'active'")->fetchAll(PDO::FETCH_COLUMN) as $n) {
    $n = trim((string)$n);
    if ($n !== '') $countryChoices[mb_strtolower($n)] = $n;
}
natcasesort($countryChoices);

/* If countries_addresses records which institution an address belongs to,
   use it: picking that institution also fills in its address. */
$addrInstCol = null;
try {
    $addrCols = array_map('strtolower', $pdo->query("SHOW COLUMNS FROM countries_addresses")->fetchAll(PDO::FETCH_COLUMN));
    foreach (['institution_name', 'institution', 'school_name', 'university_name', 'university', 'school'] as $cand) {
        if (in_array($cand, $addrCols, true)) { $addrInstCol = $cand; break; }
    }
} catch (Throwable $e) {
    $addrInstCol = null;
}
$addressOptions = $pdo->query("
    SELECT id, country_name, region, province, city, postal_code, street_address"
    . ($addrInstCol ? ", `{$addrInstCol}` AS institution_name" : ", NULL AS institution_name") . "
    FROM countries_addresses
    WHERE LOWER(status) = 'active'
    ORDER BY country_name, region, province, city, street_address
")->fetchAll(PDO::FETCH_ASSOC);

/* Institution choices per country: from saved addresses and from partners already registered */
$institutionOptions = [];
foreach ($addressOptions as $a) {
    $n = trim((string)($a['institution_name'] ?? ''));
    if ($n !== '') $institutionOptions[] = ['name' => $n, 'country' => (string)$a['country_name'], 'address_id' => (int)$a['id']];
}
try {
    foreach ($pdo->query("
        SELECT DISTINCT p.institution_name, c.country_name, p.address_record_id
        FROM partners p INNER JOIN countries c ON c.id = p.country_id
        WHERE p.institution_name IS NOT NULL AND p.institution_name <> ''
    ")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $institutionOptions[] = ['name' => trim((string)$r['institution_name']), 'country' => (string)$r['country_name'],
                                 'address_id' => (int)($r['address_record_id'] ?? 0)];
    }
} catch (Throwable $e) {
    error_log('partner institution list: ' . $e->getMessage());
}

$agreementTypes = $pdo->query("SELECT id, agreement_name FROM agreement_types WHERE status = 'Active' ORDER BY agreement_name")->fetchAll(PDO::FETCH_ASSOC);

$stmt = $pdo->prepare("
    SELECT
        p.*,
        c.country_name,
        ag.agreement_name,
        a.region, a.province, a.city, a.street_address, a.postal_code
    FROM partners p
    LEFT JOIN countries c ON c.id = p.country_id
    LEFT JOIN agreement_types ag ON ag.id = p.agreement_type_id
    LEFT JOIN countries_addresses a ON a.id = p.address_record_id
    $where
    ORDER BY p.institution_name ASC
    LIMIT :limit OFFSET :offset
");
foreach ($searchParams as $k => $v) { $stmt->bindValue($k, $v); }
$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$partners = $stmt->fetchAll(PDO::FETCH_ASSOC);

function partnerInitials(string $name): string {
    $skip = ['of', 'the', 'and', 'de', 'for', '&'];
    $letters = '';
    foreach (preg_split('/\s+/u', trim($name)) ?: [] as $w) {
        if ($w === '' || in_array(mb_strtolower($w), $skip, true)) continue;
        $letters .= mb_strtoupper(mb_substr($w, 0, 1));
        if (mb_strlen($letters) === 2) break;
    }
    return $letters !== '' ? $letters : '?';
}

function partnerLogoValid(?string $path): bool {
    return (bool)preg_match('#^uploads/partners/[a-f0-9]{32}\.[a-z]{3,4}$#', (string)$path);
}

function expiryClass(?string $date): string {
    if (empty($date)) return '';
    $timestamp = strtotime($date);
    if ($timestamp === false) return '';
    $days = ($timestamp - time()) / 86400;
    if ($days < 0) return 'expiry-expired';
    if ($days <= 30) return 'expiry-soon';
    return '';
}

/* Shared form body for Add and Edit so the two cannot drift apart. */
$renderFields = function (string $p, bool $isEdit) use ($agreementTypes, $countryChoices, $partnerHasLogo, $partnerHasWebsite): void { ?>
                <?php if ($partnerHasLogo): ?>
                <div class="form-group">
                    <label class="form-label"><i class="fa fa-image"></i> Institution Logo</label>
                    <div class="logo-field" data-prefix="<?= $p ?>">
                        <div class="logo-drop" id="<?= $p ?>LogoPreview" title="Drop an image here">
                            <i class="fa fa-cloud-arrow-up"></i>
                        </div>
                        <div class="logo-meta">
                            <div class="logo-title" id="<?= $p ?>LogoTitle">No logo yet</div>
                            <div class="logo-hint">PNG, JPG or WEBP · up to 2 MB · square images look best</div>
                            <div class="logo-actions">
                                <label class="logo-btn">
                                    <i class="fa fa-upload"></i> <span id="<?= $p ?>LogoBtnText">Upload logo</span>
                                    <input type="file" name="logo" id="<?= $p ?>Logo" accept="image/png,image/jpeg,image/webp" hidden>
                                </label>
                                <button type="button" class="logo-btn logo-btn-ghost" id="<?= $p ?>LogoRemove" hidden>
                                    <i class="fa fa-trash-can"></i> Remove
                                </button>
                            </div>
                        </div>
                        <input type="hidden" name="remove_logo" id="<?= $p ?>RemoveLogo" value="0">
                    </div>
                </div>
                <?php endif; ?>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label"><i class="fa fa-globe"></i> Country *</label>
                        <select name="country_name" id="<?= $p ?>Country" class="form-input country-input" required>
                            <option value="">Select country</option>
                            <?php foreach ($countryChoices as $name): ?>
                                <option value="<?= h($name) ?>"><?= h($name) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label"><i class="fa fa-building"></i> Institution Name *</label>
                        <select id="<?= $p ?>InstitutionSelect" class="form-input inst-select" required disabled>
                            <option value="">Select country first</option>
                        </select>
                        <input type="text" name="institution_name" id="<?= $p ?>Institution" class="form-input inst-other"
                               maxlength="255" placeholder="Type the institution name" hidden style="margin-top:8px;">
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">Region</label>
                        <select class="form-input addr-region" disabled><option value="">Select country first</option></select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Province</label>
                        <select class="form-input addr-province" disabled><option value=""></option></select>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">City</label>
                        <select class="form-input addr-city" disabled><option value=""></option></select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Full Address *</label>
                        <select name="address_record_id" id="<?= $p ?>Address" class="form-input addr-street" disabled><option value=""></option></select>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label"><i class="fa fa-file-contract"></i> Agreement Type</label>
                        <select name="agreement_type" id="<?= $p ?>Agreement" class="form-input">
                            <option value="">Select Type</option>
                            <?php foreach ($agreementTypes as $t): ?>
                                <option value="<?= h($t['agreement_name']) ?>"><?= h($t['agreement_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label"><i class="fa fa-circle-dot"></i> Status</label>
                        <select name="status" id="<?= $p ?>Status" class="form-input" required>
                            <option value="Active">Active</option>
                            <option value="Inactive">Inactive</option>
                        </select>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label"><i class="fa fa-user"></i> Contact Person</label>
                    <div class="form-row" style="grid-template-columns: 1fr 70px 1fr;">
                        <input type="text" name="contact_first_name" id="<?= $p ?>ContactFirst" class="form-input" placeholder="First name" required>
                        <input type="text" name="contact_mi" id="<?= $p ?>ContactMi" class="form-input" placeholder="M.I." maxlength="1" style="text-align:center;">
                        <input type="text" name="contact_last_name" id="<?= $p ?>ContactLast" class="form-input" placeholder="Last name" required>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label"><i class="fa fa-envelope"></i> Contact Email</label>
                    <input type="email" name="contact_email" id="<?= $p ?>Email" class="form-input">
                </div>
                <div class="form-group">
                    <label class="form-label"><i class="fa fa-calendar-xmark"></i> Expiry Date</label>
                    <input type="date" name="expiry_date" id="<?= $p ?>Expiry" class="form-input">
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">Institution Tagline</label>
                        <input type="text" name="tagline" id="<?= $p ?>Tagline" class="form-input" maxlength="255">
                    </div>
                    <div class="form-group">
                        <label class="form-label">What the institution offers</label>
                        <textarea name="offerings" id="<?= $p ?>Offerings" class="form-input"></textarea>
                    </div>
                </div>
                <?php if ($partnerHasWebsite): ?>
                <div class="form-group">
                    <label class="form-label"><i class="fa fa-link"></i> Website</label>
                    <input type="url" name="website_url" id="<?= $p ?>Website" class="form-input" maxlength="500" placeholder="https://www.example.edu">
                </div>
                <?php endif; ?>
                <?php if (!$partnerHasLogo || !$partnerHasWebsite): ?>
                <p style="font-size:.8rem;color:#64748b;margin:0 0 12px;">To enable the <?= !$partnerHasLogo ? 'logo upload' : '' ?><?= (!$partnerHasLogo && !$partnerHasWebsite) ? ' and ' : '' ?><?= !$partnerHasWebsite ? 'website link' : '' ?>, run <code>database/migrations/migration_add_partner_logo_website.sql</code>.</p>
                <?php endif; ?>
                <div class="form-group">
                    <label class="form-label">Institution Background</label>
                    <textarea name="background" id="<?= $p ?>Background" class="form-input"></textarea>
                </div>
                <fieldset class="form-group" id="<?= $p ?>CollaborationAreas">
                    <legend>Nature of Partnership</legend>
                    <div class="moa-detect" id="<?= $p ?>MoaDetect">Ticked automatically from the MOA / MOU you upload. You can still adjust it.</div>
                    <?php foreach (PARTNERSHIP_TYPES as $value => $label): ?>
                        <label><input type="checkbox" name="collaboration_areas[]" value="<?= h($value) ?>"> <?= h($label) ?></label>
                    <?php endforeach; ?>
                </fieldset>
                <?php if ($isEdit): ?>
                    <div class="form-group" id="editExistingPhotos"></div>
                <?php endif; ?>
                <div class="form-row">
                    <label class="form-group"><?= $isEdit ? 'Add photos' : 'Photos' ?> (max 10) <input type="file" name="profile_photos[]" accept="image/jpeg,image/png" multiple style="margin-top:5px;"></label>
                    <label class="form-group"><?= $isEdit ? 'Replace brochure' : 'Brochure' ?> <input type="file" name="brochure" accept=".pdf,.docx" style="margin-top:5px;"></label>
                    <label class="form-group"><?= $isEdit ? 'Replace MOA / MOU' : 'MOA / MOU' ?> <input type="file" name="moa" id="<?= $p ?>Moa" accept=".pdf,.doc,.docx" style="margin-top:5px;"></label>
                </div>
                <div class="form-group">
                    <label class="form-label"><i class="fa fa-note-sticky"></i> Notes</label>
                    <textarea name="notes" id="<?= $p ?>Notes" class="form-input"></textarea>
                </div>
<?php };
?>

<link rel="stylesheet" href="../asset/css/admin/admin_programs_base.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link rel="stylesheet" href="../asset/css/admin/admin_partners.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/admin_partners.css') ?>">

<?php
require_once __DIR__ . '/admin_report_data.php';   // reportAgreement(): Valid, Ends soon, Ended, No end date
$linkQ = array_filter(['page' => 'partners', 'view' => $view, 'q' => $q, 'country' => $countryPick], static fn($v) => $v !== '');
$to = static fn(array $change): string => '?' . h(http_build_query(array_filter(array_merge($linkQ, $change), static fn($v) => $v !== '')));
?>
<div class="tp mk parts">
    <?= adminHead(['Partner', 'institutions'], adminCount($allPartners, 'partner') . ' in ' . adminCount($allCountries, 'country', 'countries') . '. ' . $allShown . ' ' . ($allShown === 1 ? 'shows' : 'show') . ' on the website.',
        '<button type="button" class="u-btn is-white" id="btnAddPartner"><i class="fa-solid fa-plus" aria-hidden="true"></i> <span>Add partner</span></button>') ?>

    <div class="k-card u-table">
        <form class="k-tools parts-find" method="get">
            <input type="hidden" name="page" value="partners">
            <input type="hidden" name="view" value="<?= h($view) ?>">
            <label class="a-search"><span class="u-sr">Search</span><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                <input type="search" id="searchInput" name="q" value="<?= h($q) ?>" placeholder="Search by institution / country / contact person"></label>
            <select class="o-pick" data-go aria-label="Country">
                <option value="<?= $to(['country' => '']) ?>">All Countries</option>
                <?php foreach ($countryCounts as $name => $n): ?><option value="<?= $to(['country' => $name]) ?>"<?= $countryPick === $name ? ' selected' : '' ?>><?= h($name) ?> (<?= (int)$n ?>)</option><?php endforeach; ?>
            </select>
            <select class="o-pick" data-go aria-label="Partners to show">
                <?php foreach ($views as $key => [$label]): ?><option value="<?= $to(['view' => $key, 'country' => '']) ?>"<?= $view === $key ? ' selected' : '' ?>><?= $label ?> (<?= (int)$tabCounts[$key] ?>)</option><?php endforeach; ?>
            </select>
        </form>
        <?php if (!$partners): ?>
        <div class="u-none"><span class="u-ico" aria-hidden="true"><i class="fa-solid fa-building-columns"></i></span><h3>No partners here</h3>
            <p class="u-s"><?= $q !== '' ? 'Try another word.' : 'Press Add partner to add one.' ?></p></div>
        <div id="tableBody" hidden></div>
        <?php else: ?>
        <table>
            <thead><tr><th>Institution</th><th>Status</th><th>Country</th><th>Contact Person</th><th>Agreement Type</th><th>Expiry</th><th>Actions</th></tr></thead>
            <tbody id="tableBody">
            <?php foreach ($partners as $partner):
                $name  = (string)$partner['institution_name'];
                $shown = strtolower((string)($partner['status'] ?? 'Active')) !== 'inactive';
                $logo  = (string)($partner['logo_path'] ?? '');
                [$state, $stateClass] = reportAgreement($partner['expiry_date'] ?? null);
                $jsonData = htmlspecialchars(json_encode($partner, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '{}', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                <tr data-id="<?= (int)$partner['id'] ?>" data-partner="<?= $jsonData ?>">
                    <td><span class="u-who"><span class="k-logo" aria-hidden="true"><?= h(partnerInitials($name)) ?><?php if (partnerLogoValid($logo)): ?><img src="admin_open_file.php?path=<?= h(rawurlencode($logo)) ?>" alt="" loading="lazy" onerror="this.remove()"><?php endif; ?></span>
                        <span><button type="button" class="k-name" data-act="view" title="View details"><?= h($name) ?></button></span></span></td>
                    <td><span class="u-tag <?= $stateClass ?>"><?= $state ?></span></td>
                    <td data-l="Country"><span><?= h($partner['country_name'] ?? 'No country') ?></span></td>
                    <td data-l="Contact person"><span><b><?= h(trim(preg_replace('/\s+/', ' ', ($partner['contact_first_name'] ?? '') . ' ' . ($partner['contact_middle_name'] ?? '') . ' ' . ($partner['contact_last_name'] ?? ''))) ?: 'Not set') ?></b><small><?= h($partner['contact_email'] ?? '') ?></small></span></td>
                    <td data-l="Agreement type"><span><?= h($partner['agreement_name'] ?: 'Not set') ?></span></td>
                    <td data-l="Expiry"><span><?= !empty($partner['expiry_date']) ? h(date('M d, Y', strtotime((string)$partner['expiry_date']))) : 'Not set' ?></span></td>
                    <td><span class="u-acts">
                        <button type="button" class="k-act" data-act="view" title="View details" aria-label="View <?= h($name) ?>"><i class="fa-solid fa-eye" aria-hidden="true"></i></button>
                        <button type="button" class="k-act" data-act="edit" title="Edit" aria-label="Edit <?= h($name) ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i></button>
                        <?php if ($shown): ?><button type="button" class="k-act" data-act="deactivate" title="Hide from the website" aria-label="Hide <?= h($name) ?> from the website"><i class="fa-solid fa-ban" aria-hidden="true"></i></button>
                        <?php else: ?><button type="button" class="k-act" data-act="activate" title="Show on the website" aria-label="Show <?= h($name) ?> on the website"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i></button><?php endif; ?>
                    </span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <div class="u-foot">
            <span><?= $offset + 1 ?> to <?= $offset + count($partners) ?> of <?= $totalPartners ?></span>
            <?php if ($totalPages > 1): ?>
            <nav class="u-pages" aria-label="Pages">
                <?php if ($page > 1): ?><a href="<?= $to(['p' => $page - 1]) ?>" aria-label="Previous page"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i></a><?php endif; ?>
                <?php for ($i = max(1, min($page - 1, $totalPages - 2)); $i <= min($totalPages, max($page + 1, 3)); $i++): ?>
                <a href="<?= $to(['p' => $i]) ?>"<?= $i === $page ? ' class="is-on" aria-current="page"' : '' ?> aria-label="Page <?= $i ?>"><?= $i ?></a>
                <?php endfor; ?>
                <?php if ($page < $totalPages): ?><a href="<?= $to(['p' => $page + 1]) ?>" aria-label="Next page"><i class="fa-solid fa-chevron-right" aria-hidden="true"></i></a><?php endif; ?>
            </nav>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- ===================== ADD MODAL ===================== -->
<div id="addModal" class="modal-overlay">
    <div class="modal-box">
        <div class="modal-header">
            <div class="modal-header-left">
                <div class="modal-icon"><i class="fa fa-handshake"></i></div>
                <div><h3>Add Partner Institution</h3><p class="modal-subtitle">Register a new partner, then add its program.</p></div>
            </div>
            <button class="modal-close" data-close="addModal"><i class="fa fa-times"></i></button>
        </div>

        <form id="addForm" enctype="multipart/form-data" autocomplete="off">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
            <div class="modal-body">
                <?php $renderFields('add', false); ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-secondary" data-close="addModal">Cancel</button>
                <button type="submit" class="btn-confirm"><i class="fa fa-floppy-disk"></i> Save Partner</button>
                <button type="submit" class="btn-confirm" data-next="programs" style="background:#0284c7;"><i class="fa fa-arrow-right"></i> Save &amp; Add Program</button>
            </div>
        </form>
    </div>
</div>

<!-- ===================== EDIT MODAL ===================== -->
<div id="editModal" class="modal-overlay">
    <div class="modal-box">
        <div class="modal-header">
            <div class="modal-header-left">
                <div class="modal-icon"><i class="fa fa-pen-to-square"></i></div>
                <div><h3>Edit Partner</h3><p class="modal-subtitle">Update record.</p></div>
            </div>
            <button class="modal-close" data-close="editModal"><i class="fa fa-times"></i></button>
        </div>

        <form id="editForm" enctype="multipart/form-data" autocomplete="off">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
            <input type="hidden" name="edit_id" id="editId">
            <div class="modal-body">
                <?php $renderFields('edit', true); ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-secondary" data-close="editModal">Cancel</button>
                <button type="submit" class="btn-confirm"><i class="fa fa-floppy-disk"></i> Update Partner</button>
            </div>
        </form>
    </div>
</div>

<!-- ===================== VIEW MODAL ===================== -->
<div id="viewModal" class="modal-overlay">
    <div class="modal-box" style="max-width: 600px;">
        <div class="modal-header">
            <div class="modal-header-left">
                <div class="modal-icon" style="background: #e0f2fe; color: #0284c7;"><i class="fa fa-eye" aria-hidden="true"></i></div>
                <div><h3>Partner Details</h3></div>
            </div>
            <button class="modal-close" data-close="viewModal"><i class="fa fa-times"></i></button>
        </div>
        <div class="modal-body" style="padding: 24px; max-height: 70vh; overflow-y: auto;">
            <div id="viewLogoWrap" style="display:none; text-align:center; margin-bottom:20px;">
                <img id="viewLogo" alt="Institution logo">
            </div>
            <div style="display:grid; grid-template-columns: 1fr 1fr; gap: 20px;">
                <div><small style="color:#64748b;">Institution</small><p id="viewInstitution" style="font-weight:600; margin-top:4px;"></p></div>
                <div><small style="color:#64748b;">Country</small><p id="viewCountry" style="font-weight:600; margin-top:4px;"></p></div>
                <div><small style="color:#64748b;">Agreement</small><p id="viewAgreement" style="margin-top:4px;"></p></div>
                <div><small style="color:#64748b;">Status</small><p id="viewStatus" style="margin-top:4px;"></p></div>
                <div><small style="color:#64748b;">Expiry Date</small><p id="viewExpiry" style="margin-top:4px;"></p></div>
            </div>
            <hr style="border:0; border-top:1px solid #e2e8f0; margin: 20px 0;">
            <div><small style="color:#64748b;">Address</small><p id="viewAddress" style="margin-top:4px;"></p></div>
            <div style="margin-top: 15px;"><small style="color:#64748b;">Website</small><p id="viewWebsite" style="margin-top:4px;"></p></div>
            <div style="margin-top: 15px;"><small style="color:#64748b;">Tagline</small><p id="viewTagline" style="margin-top:4px;"></p></div>
            <div style="margin-top: 15px;"><small style="color:#64748b;">Contact Person</small><p id="viewContactName" style="font-weight:600; margin-top:4px;"></p><p id="viewContactEmail" style="color:#64748b; font-size:0.9rem;"></p></div>
            <div style="margin-top: 15px;"><small style="color:#64748b;">Notes</small><p id="viewNotes" style="color:#334155; line-height:1.6; margin-top:4px; white-space:pre-line;"></p></div>
            <div style="margin-top: 15px;"><small style="color:#64748b;">Background</small><p id="viewBackground" style="margin-top:4px;"></p></div>
            <div style="margin-top: 15px;"><small style="color:#64748b;">What they offer</small><p id="viewOfferings" style="margin-top:4px;"></p></div>
            <div style="margin-top: 15px;"><small style="color:#64748b;">Nature of partnership</small><p id="viewCollaboration" style="margin-top:4px;"></p></div>
            <div style="margin-top: 20px;" id="viewPartnerFiles"></div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn-secondary" data-close="viewModal">Close</button>
        </div>
    </div>
</div>

<script>
window.PARTNERS_DATA = {
    CSRF: <?= json_encode($csrfToken) ?>,
    ADDRESSES: <?= json_encode($addressOptions, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>,
    INSTITUTIONS: <?= json_encode($institutionOptions, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>,
    PARTNERSHIP_LABELS: <?= json_encode(PARTNERSHIP_TYPES, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    LOGO_MAX: <?= (int)PARTNER_LOGO_MAX_BYTES ?>,
    LOGO_TYPES: <?= json_encode(array_keys(PARTNER_LOGO_MIMES)) ?>,
};
</script>
<script src="../asset/js/admin/admin_partners.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/admin_partners.js') ?>"></script>