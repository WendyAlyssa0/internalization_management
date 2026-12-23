<?php
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/role_helpers.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* AUTH & ROLE */
if (!isset($_SESSION['user_id'])) {
    header('Location: ../public/login.php');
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

/* logo_path / website_url come from config/migration_add_partner_logo_website.sql */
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

    /* Suggested institutions for a country, from config/world_institutions.json
       (built from the public Hipo university-domains-list, MIT licence). */
    if ($action === 'institutions') {
        $country = mb_strtolower(trim((string)($_POST['country'] ?? '')));
        $list = [];
        $file = dirname(__DIR__) . '/config/world_institutions.json';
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
            echo json_encode(['success' => false, 'message' => 'The website field needs a database update first: run config/migration_add_partner_logo_website.sql.']);
            exit;
        }
        if (!$partnerHasLogo && $logoUploaded) {
            echo json_encode(['success' => false, 'message' => 'Logo upload needs a database update first: run config/migration_add_partner_logo_website.sql.']);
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
$limit  = 6;
$page   = isset($_GET['p']) ? max(1, (int)$_GET['p']) : 1;
$offset = ($page - 1) * $limit;

/* server-side search (works across all pages) */
$q = trim((string)($_GET['q'] ?? ''));
$where = '';
$searchParams = [];
if ($q !== '') {
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $where = "WHERE (p.institution_name LIKE :q1
              OR c.country_name LIKE :q2
              OR CONCAT_WS(' ', p.contact_first_name, p.contact_middle_name, p.contact_last_name) LIKE :q3)";
    $searchParams = [':q1' => $like, ':q2' => $like, ':q3' => $like];
}

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM partners p LEFT JOIN countries c ON c.id = p.country_id $where");
$countStmt->execute($searchParams);
$totalPartners = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalPartners / $limit));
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
                <p style="font-size:.8rem;color:#64748b;margin:0 0 12px;">To enable the <?= !$partnerHasLogo ? 'logo upload' : '' ?><?= (!$partnerHasLogo && !$partnerHasWebsite) ? ' and ' : '' ?><?= !$partnerHasWebsite ? 'website link' : '' ?>, run <code>config/migration_add_partner_logo_website.sql</code>.</p>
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

<link rel="stylesheet" href="../asset/css/programs.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<style>
/* ---- Page wrapper: .container in dashboard.css already gives 28px top padding,
        so this page adds none of its own, whatever other stylesheets set on .content. ---- */
.content.partners-page {
    margin: 0 !important; padding: 0 !important;
    position: static !important; top: auto !important; transform: none !important;
    min-height: 0 !important; height: auto !important;
    display: block !important;
}
.content.partners-page::before, .content.partners-page::after { content: none !important; display: none !important; }

/* ---- Page header: own class names so no shared .page-header rule can reach it ---- */
.pp-head {
    display: flex; flex-direction: column; align-items: flex-start;
    gap: 12px; margin: 0 0 22px;
}
.pp-head-title {
    font-family: var(--font, 'Oswald', sans-serif);
    font-size: 26px; font-weight: 600; line-height: 1.15;
    color: var(--ink, #0c1f4a); margin: 0;
}
.pp-head-title::after {
    content: ''; display: block; width: 44px; height: 4px; border-radius: 4px; margin-top: 10px;
    background: linear-gradient(90deg, var(--gold, #f0b429), var(--gold-deep, #b98512));
}
.pp-head-sub {
    margin: 0; max-width: 720px;
    font-size: 13.5px; line-height: 1.5; color: var(--text-soft, #64748b);
}

/* ---- Actions column ---- */
.partners-page .actions-cell { width: 1%; white-space: nowrap; }
.partners-page .actions { display: flex; align-items: center; gap: 6px; }
.partners-page .action-btn {
    width: 34px; height: 34px; padding: 0;
    display: inline-flex; align-items: center; justify-content: center;
    border-radius: 8px; border: 1px solid #e2e8f0; background: #fff;
    color: #64748b; font-size: .85rem; cursor: pointer;
    transition: background .15s, color .15s, border-color .15s;
}
.partners-page .action-btn:focus-visible { outline: 3px solid rgba(29, 63, 147, .25); outline-offset: 2px; }
.partners-page .action-btn:disabled { opacity: .5; cursor: wait; }
.partners-page .view-btn { width: auto; padding: 0 12px; gap: 6px; font-weight: 600; color: #1d3f93; }
.partners-page .pp-inst-name {
    display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical;
    overflow: hidden; max-width: 340px; line-height: 1.3;
}
.partners-page .pp-sub { font-size: .75rem; color: #64748b; margin-top: 3px; }
.partners-page .pp-sub .fa { font-size: .7rem; margin-right: 2px; }
.partners-page .view-btn:hover       { background: #eef3fc; color: #1d3f93; border-color: #c7d6f3; }
.partners-page .edit-btn:hover       { background: #fdf6e3; color: #b98512; border-color: #f6dd9f; }
.partners-page .deactivate-btn:hover { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
.partners-page .activate-btn:hover   { background: #dcfce7; color: #15803d; border-color: #bbf7d0; }

/* ---- Logo in the table ---- */
.partner-logo {
    position: relative; flex-shrink: 0;
    width: 44px; height: 44px; border-radius: 12px;
    display: flex; align-items: center; justify-content: center;
    background: linear-gradient(135deg, var(--navy, #1d3f93), var(--ink, #0c1f4a));
    border: 2px solid var(--gold, #f0b429);
    color: #fff; font-weight: 700; font-size: .85rem; letter-spacing: .5px;
    overflow: hidden; box-shadow: 0 1px 2px rgba(15, 23, 42, .08);
}
.partner-logo.has-img { background: #fff; border: 1px solid #e2e8f0; }
.partner-logo.has-img .partner-logo-initials { visibility: hidden; }
.partner-logo img {
    position: absolute; inset: 0; width: 100%; height: 100%;
    object-fit: contain; padding: 4px; background: #fff;
}
.program-name { display: flex; align-items: center; gap: 12px; }

/* ---- Logo field in the Add / Edit forms ---- */
.logo-field {
    display: flex; align-items: center; gap: 16px;
    padding: 14px; border: 1px solid #e2e8f0; border-radius: 14px; background: #f8fafc;
}
.logo-drop {
    width: 88px; height: 88px; flex-shrink: 0; border-radius: 14px;
    border: 2px dashed #cbd5e1; background: #fff; overflow: hidden;
    display: flex; align-items: center; justify-content: center;
    color: #94a3b8; font-size: 1.6rem; cursor: pointer;
    transition: border-color .15s, background .15s;
}
.logo-drop:hover, .logo-drop.dragover { border-color: #2563eb; background: #eff6ff; color: #2563eb; }
.logo-drop.has-img { border-style: solid; border-color: #e2e8f0; }
.logo-drop img { width: 100%; height: 100%; object-fit: contain; padding: 6px; }
.logo-meta { flex: 1; min-width: 0; }
.logo-title { font-weight: 600; color: #0f172a; font-size: .9rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.logo-hint { font-size: .78rem; color: #64748b; margin-top: 2px; }
.logo-actions { display: flex; gap: 8px; margin-top: 10px; flex-wrap: wrap; }
.logo-btn {
    display: inline-flex; align-items: center; gap: 6px;
    padding: 7px 14px; border-radius: 8px; border: 1px solid #2563eb;
    background: #2563eb; color: #fff; font-size: .82rem; font-weight: 600;
    cursor: pointer; line-height: 1.2;
}
.logo-btn:hover { background: #1d4ed8; }
.logo-btn-ghost { background: #fff; color: #dc2626; border-color: #fecaca; }
.logo-btn-ghost:hover { background: #fef2f2; }
.logo-btn[hidden] { display: none; }

/* ---- Nature of partnership: what was read from the MOA ---- */
.moa-detect { font-size: .78rem; color: #64748b; margin: 2px 0 8px; }
.moa-detect.ok   { color: #15803d; }
.moa-detect.warn { color: #b45309; }

/* ---- Logo in the details view ---- */
#viewLogo { max-width: 140px; max-height: 140px; object-fit: contain; border: 1px solid #e2e8f0; border-radius: 14px; padding: 10px; background: #fff; }
</style>

<div class="content partners-page apps-page">
    <header class="pp-head">
        <h2 class="pp-head-title">Partner Institution Management</h2>
        <p class="pp-head-sub">Manage international partner database, MOA/MOU agreements, collaboration records, and institutional profiles.</p>
    </header>

    <div class="toolbar">
        <form class="search-wrap" method="get" action="">
            <?php foreach ($_GET as $k => $v): if (in_array($k, ['p', 'q'], true) || !is_scalar($v)) continue; ?>
                <input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>">
            <?php endforeach; ?>
            <i class="fa fa-search"></i>
            <input type="text" id="searchInput" name="q" value="<?= h($q) ?>" placeholder="Search by institution / country / contact person">
        </form>
        <button type="button" class="create-btn" id="btnAddPartner">
            <i class="fa fa-plus"></i> Add Partner
        </button>
        <a class="create-btn" href="dashboard.php?page=programs" style="background:#0284c7;">Continue to Programs</a>
    </div>

    <div class="table-card">
        <table>
            <thead>
                <tr>
                    <th>Institution</th>
                    <th>Contact Person</th>
                    <th>Agreement</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody id="tableBody">
            <?php if (!empty($partners)): ?>
                <?php foreach ($partners as $partner):
                    $contactName = formatContactName($partner['contact_first_name'], $partner['contact_middle_name'], $partner['contact_last_name']);
                    $status = strtolower($partner['status'] ?? 'Active');
                    $expClass = expiryClass($partner['expiry_date'] ?? null);
                    $jsonData = htmlspecialchars(json_encode($partner, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '{}', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                ?>
                <tr data-id="<?= (int)$partner['id'] ?>" data-partner="<?= $jsonData ?>">
                    <td>
                        <div class="program-name">
                            <?php $logo = (string)($partner['logo_path'] ?? ''); ?>
                            <div class="partner-logo<?= partnerLogoValid($logo) ? ' has-img' : '' ?>">
                                <span class="partner-logo-initials"><?= h(partnerInitials((string)$partner['institution_name'])) ?></span>
                                <?php if (partnerLogoValid($logo)): ?>
                                    <img src="file.php?path=<?= h(rawurlencode($logo)) ?>" alt="<?= h($partner['institution_name']) ?> logo"
                                         loading="lazy" onerror="this.parentNode.classList.remove('has-img'); this.remove();">
                                <?php endif; ?>
                            </div>
                            <div class="program-info">
                                <strong class="pp-inst-name" title="<?= h($partner['institution_name']) ?>"><?= h($partner['institution_name']) ?></strong>
                                <div class="pp-sub"><i class="fa fa-globe"></i> <?= h($partner['country_name'] ?? 'N/A') ?></div>
                            </div>
                        </div>
                    </td>
                    <td>
                        <div class="contact-cell">
                            <strong><?= h($contactName) ?></strong>
                            <?php if (!empty($partner['contact_email'])): ?>
                                <div style="font-size:0.75rem; color:#64748b;"><?= h($partner['contact_email']) ?></div>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td>
                        <div><?= h($partner['agreement_name'] ?: 'N/A') ?></div>
                        <div class="pp-sub">Expires:
                            <span class="expiry-cell <?= $expClass ?>">
                                <?= !empty($partner['expiry_date']) ? date('M d, Y', strtotime($partner['expiry_date'])) : 'N/A' ?>
                            </span>
                        </div>
                    </td>
                    <td><span class="status-badge status-<?= h($status) ?>"><?= h(ucfirst($status)) ?></span></td>
                    <td class="actions-cell">
                        <?php $iname = h($partner['institution_name']); ?>
                        <div class="actions">
                            <button type="button" class="action-btn view-btn" data-act="view"
                                    title="View details" aria-label="View details of <?= $iname ?>"><i class="fa fa-eye" aria-hidden="true"></i> <span>View details</span></button>
                            <button type="button" class="action-btn edit-btn" data-act="edit"
                                    title="Edit" aria-label="Edit <?= $iname ?>"><i class="fa fa-pen"></i></button>
                            <?php if ($status === 'inactive'): ?>
                                <button type="button" class="action-btn activate-btn" data-act="activate"
                                        title="Reactivate" aria-label="Reactivate <?= $iname ?>"><i class="fa fa-rotate-left"></i></button>
                            <?php else: ?>
                                <button type="button" class="action-btn deactivate-btn" data-act="deactivate"
                                        title="Deactivate" aria-label="Deactivate <?= $iname ?>"><i class="fa fa-ban"></i></button>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr><td colspan="5" style="text-align:center; padding:40px;">
                    <?= $q !== '' ? 'No partner institutions match your search.' : 'No partner institutions found. Click "Add Partner" to register one.' ?>
                </td></tr>
            <?php endif; ?>
            </tbody>
        </table>

        <div class="pagination">
            <span>Showing <?= count($partners) ?> of <?= $totalPartners ?> partners</span>
            <div class="pages">
                <?php $baseQ = array_merge($_GET, []); unset($baseQ['p']); ?>
                <?php if ($page > 1): ?>
                    <a class="page-arrow" href="?<?= h(http_build_query(array_merge($baseQ, ['p' => $page - 1]))) ?>"><i class="fa fa-angle-left"></i></a>
                <?php else: ?>
                    <button class="page-arrow" disabled><i class="fa fa-angle-left"></i></button>
                <?php endif; ?>

                <?php for ($i = 1; $i <= $totalPages; $i++): ?>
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
document.addEventListener('DOMContentLoaded', () => {
    const CSRF = <?= json_encode($csrfToken) ?>;
    const ADDRESSES = <?= json_encode($addressOptions, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
    const INSTITUTIONS = <?= json_encode($institutionOptions, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
    const OTHER_INST = '__other';
    const norm = s => (s || '').trim().toLowerCase();
    const uniq = a => [...new Set(a.filter(Boolean))].sort((x, y) => x.localeCompare(y));
    const SAFE_PATH = /^[A-Za-z0-9_./-]+$/;
    const PARTNERSHIP_LABELS = <?= json_encode(PARTNERSHIP_TYPES, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    // Modal helpers
    const openModal = (id) => document.getElementById(id).classList.add('open');
    const closeModal = (id) => document.getElementById(id).classList.remove('open');
    document.querySelectorAll('[data-close]').forEach(btn => btn.addEventListener('click', () => closeModal(btn.dataset.close)));
    document.querySelectorAll('.modal-overlay').forEach(overlay => {
        overlay.addEventListener('click', function (e) { if (e.target === this) closeModal(this.id); });
    });

    /* Suggested institutions per country (cached for the visit) */
    const suggestionCache = {};
    function loadSuggestions(countryName) {
        const key = norm(countryName);
        if (!suggestionCache[key]) {
            const fd = new FormData();
            fd.append('action', 'institutions');
            fd.append('csrf_token', CSRF);
            fd.append('country', countryName);
            suggestionCache[key] = fetch('', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(d => (d && d.success && Array.isArray(d.institutions)) ? d.institutions : [])
                .catch(() => { delete suggestionCache[key]; return []; });
        }
        return suggestionCache[key];
    }

    /* Region -> Province -> City -> Full address cascade, driven by the typed country.
       A level with no values for that country is skipped. */
    function initCascade(form) {
        const country  = form.querySelector('.country-input');
        const region   = form.querySelector('.addr-region');
        const province = form.querySelector('.addr-province');
        const city     = form.querySelector('.addr-city');
        const street   = form.querySelector('.addr-street');

        function setOptions(select, values, placeholder, keep) {
            select.replaceChildren(new Option(placeholder, ''));
            values.forEach(v => select.add(new Option(v, v)));
            select.disabled = values.length === 0;
            select.value = values.includes(keep) ? keep : '';
        }

        function update(preset) {
            const p = preset || {};
            const pick = (key, sel) => (p[key] !== undefined ? p[key] : sel.value);
            const all = ADDRESSES.filter(a => norm(a.country_name) === norm(country.value));

            const regions = uniq(all.map(r => r.region));
            setOptions(region, regions, regions.length ? 'Select region' : 'N/A', pick('region', region));
            let rows = regions.length ? all.filter(r => r.region === region.value) : all;

            const provinces = uniq(rows.map(r => r.province));
            setOptions(province, provinces, provinces.length ? 'Select province' : 'N/A', pick('province', province));
            rows = provinces.length ? rows.filter(r => r.province === province.value) : rows;

            const cities = uniq(rows.map(r => r.city));
            setOptions(city, cities, cities.length ? 'Select city' : 'N/A', pick('city', city));
            rows = cities.length ? rows.filter(r => r.city === city.value) : rows;

            const keepId = p.id !== undefined ? String(p.id) : street.value;
            street.replaceChildren(new Option(all.length ? 'Select full address' : 'No saved addresses for this country', ''));
            rows.forEach(r => street.add(new Option(
                [r.street_address, r.postal_code].filter(Boolean).join(', ') || '(no street recorded)', r.id)));
            street.disabled = rows.length === 0;
            street.required = all.length > 0;
            if ([...street.options].some(o => o.value === keepId)) street.value = keepId;
        }

        /* ---- Institution dropdown: every institution of the selected country ---- */
        const instSel   = form.querySelector('.inst-select');
        const instOther = form.querySelector('.inst-other');

        function showOther(on) {
            instOther.hidden = !on;
            instOther.required = on;
            if (on) instOther.focus();
        }

        let instToken = 0;
        function fillInstitutions(keepName) {
            const c = norm(country.value);
            const token = ++instToken;
            const keep = (keepName || '').trim();

            /* Saved institutions (addresses + partners already registered) */
            const byName = new Map();
            INSTITUTIONS.filter(i => norm(i.country) === c).forEach(i => {
                const k = norm(i.name);
                if (!byName.has(k) || (!byName.get(k).address_id && i.address_id)) byName.set(k, i);
            });
            const saved = [...byName.values()].sort((a, b) => a.name.localeCompare(b.name));

            function render(suggested, loading) {
                const current = instSel.value && instSel.value !== OTHER_INST ? instSel.value : '';
                instSel.replaceChildren(new Option(!c ? 'Select country first' : 'Select institution', ''));
                if (saved.length) {
                    const g = document.createElement('optgroup'); g.label = 'Saved institutions';
                    saved.forEach(i => { const o = new Option(i.name, i.name); o.dataset.addressId = i.address_id || ''; g.append(o); });
                    instSel.add(g);
                }
                const savedKeys = new Set(saved.map(i => norm(i.name)));
                const extra = (suggested || []).filter(i => !savedKeys.has(norm(i.name)));
                if (extra.length) {
                    const g = document.createElement('optgroup'); g.label = 'Suggested institutions in ' + country.value;
                    extra.forEach(i => { const o = new Option(i.name + (i.region ? ' (' + i.region + ')' : ''), i.name); o.dataset.web = i.web || ''; g.append(o); });
                    instSel.add(g);
                }
                if (loading) { const o = new Option('Loading suggestions…', ''); o.disabled = true; instSel.add(o); }
                if (c) instSel.add(new Option('+ Other (not in the list)…', OTHER_INST));
                instSel.disabled = !c;

                const want = keep || current;
                const match = want ? [...instSel.options].find(o => o.value && o.value !== OTHER_INST && norm(o.value) === norm(want)) : null;
                if (match) { instSel.value = match.value; instOther.value = match.value; showOther(false); }
                else if (keep && !loading) { instSel.value = OTHER_INST; instOther.value = keep; showOther(true); }
                else if (!want) { instSel.value = ''; instOther.value = ''; showOther(false); }
            }

            render([], !!c);
            if (!c) return;
            loadSuggestions(country.value).then(list => { if (token === instToken) render(list, false); });
        }

        instSel.addEventListener('change', () => {
            if (instSel.value === OTHER_INST) { instOther.value = ''; showOther(true); return; }
            instOther.value = instSel.value;
            showOther(false);
            const picked = instSel.selectedOptions[0];
            const web = form.querySelector('input[name="website_url"]');
            if (picked && picked.dataset.web && web && !web.value.trim()) web.value = picked.dataset.web;
            /* a saved address for this institution fills in Region / Province / City / Full address */
            const addrId = instSel.selectedOptions[0] && instSel.selectedOptions[0].dataset.addressId;
            const row = addrId ? ADDRESSES.find(a => String(a.id) === String(addrId)) : null;
            if (row) update({ region: row.region || '', province: row.province || '', city: row.city || '', id: row.id });
        });

        country.addEventListener('change', () => {
            update({ region: '', province: '', city: '', id: '' });
            fillInstitutions('');
        });
        [region, province, city].forEach(s => s.addEventListener('change', () => update()));
        form.updateAddress = update;
        form.fillInstitutions = fillInstitutions;
        update();
        fillInstitutions('');
    }
    document.querySelectorAll('#addForm, #editForm').forEach(initCascade);

    /* ---- Logo upload: preview + client-side check (server re-checks) ---- */
    const LOGO_MAX = <?= (int)PARTNER_LOGO_MAX_BYTES ?>;
    const LOGO_TYPES = <?= json_encode(array_keys(PARTNER_LOGO_MIMES)) ?>;
    const fileUrl = path => 'file.php?path=' + encodeURIComponent(String(path).replace(/^\/+/, ''));

    /* One state per form: a newly picked file, else the saved logo (unless removed), else empty. */
    const logoUI = {};
    ['add', 'edit'].forEach(prefix => {
        const input = document.getElementById(prefix + 'Logo');
        if (!input) return;
        const ui = logoUI[prefix] = {
            input,
            drop:    document.getElementById(prefix + 'LogoPreview'),
            title:   document.getElementById(prefix + 'LogoTitle'),
            btnText: document.getElementById(prefix + 'LogoBtnText'),
            remove:  document.getElementById(prefix + 'LogoRemove'),
            removed: document.getElementById(prefix + 'RemoveLogo'),
            current: '', objectUrl: '',
        };

        ui.render = () => {
            const file = input.files && input.files[0];
            if (ui.objectUrl) { URL.revokeObjectURL(ui.objectUrl); ui.objectUrl = ''; }
            let src = '', title = 'No logo yet';
            if (file) { src = ui.objectUrl = URL.createObjectURL(file); title = file.name; }
            else if (ui.current && ui.removed.value !== '1') { src = ui.current; title = 'Current logo'; }
            else if (ui.current) { title = 'Logo will be removed when you save'; }

            ui.drop.replaceChildren();
            ui.drop.classList.toggle('has-img', !!src);
            if (src) {
                const img = document.createElement('img');
                img.src = src; img.alt = 'Logo preview';
                ui.drop.append(img);
            } else {
                const i = document.createElement('i');
                i.className = 'fa fa-cloud-arrow-up';
                ui.drop.append(i);
            }
            ui.title.textContent = title;
            ui.btnText.textContent = src ? 'Change logo' : 'Upload logo';
            ui.remove.hidden = !src;
        };

        ui.reset = (currentUrl) => {
            input.value = '';
            ui.current = currentUrl || '';
            ui.removed.value = '0';
            ui.render();
        };

        const accept = (file) => {
            if (!LOGO_TYPES.includes(file.type)) { alert('The logo must be a PNG, JPG or WEBP image.'); return false; }
            if (file.size > LOGO_MAX) { alert('The logo must be no larger than ' + (LOGO_MAX / 1048576) + ' MB.'); return false; }
            return true;
        };

        input.addEventListener('change', () => {
            const file = input.files && input.files[0];
            if (file && !accept(file)) input.value = '';
            if (input.files && input.files[0]) ui.removed.value = '0'; // a new file replaces, not removes
            ui.render();
        });

        ui.remove.addEventListener('click', () => {
            if (input.files && input.files[0]) input.value = '';   // drop the picked file first
            else if (ui.current) ui.removed.value = '1';           // then the saved one
            ui.render();
        });

        // click or drop an image on the preview box
        ui.drop.addEventListener('click', () => input.click());
        ['dragenter', 'dragover'].forEach(ev => ui.drop.addEventListener(ev, e => { e.preventDefault(); ui.drop.classList.add('dragover'); }));
        ['dragleave', 'drop'].forEach(ev => ui.drop.addEventListener(ev, () => ui.drop.classList.remove('dragover')));
        ui.drop.addEventListener('drop', e => {
            e.preventDefault();
            const file = e.dataTransfer.files && e.dataTransfer.files[0];
            if (!file || !accept(file)) return;
            const dt = new DataTransfer();
            dt.items.add(file);
            input.files = dt.files;
            ui.removed.value = '0';
            ui.render();
        });

        ui.render();
    });

    /* ---- Nature of partnership: read the uploaded MOA / MOU and tick what it covers ---- */
    const PDFJS_SRC = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js';
    const JSZIP_SRC = 'https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js';
    const scriptCache = {};
    const loadScript = src => scriptCache[src] || (scriptCache[src] = new Promise((ok, fail) => {
        const s = document.createElement('script');
        s.src = src; s.onload = ok; s.onerror = () => { delete scriptCache[src]; fail(new Error('load ' + src)); };
        document.head.append(s);
    }));

    async function moaText(file) {
        const name = file.name.toLowerCase();
        if (file.type === 'application/pdf' || name.endsWith('.pdf')) {
            await loadScript(PDFJS_SRC);
            pdfjsLib.GlobalWorkerOptions.workerSrc = PDFJS_SRC.replace('pdf.min.js', 'pdf.worker.min.js');
            const pdf = await pdfjsLib.getDocument({ data: await file.arrayBuffer() }).promise;
            let text = '';
            for (let i = 1; i <= Math.min(pdf.numPages, 40); i++) {
                const content = await (await pdf.getPage(i)).getTextContent();
                text += content.items.map(it => it.str).join(' ') + '\n';
            }
            return text;
        }
        if (name.endsWith('.docx')) {
            await loadScript(JSZIP_SRC);
            const zip = await JSZip.loadAsync(await file.arrayBuffer());
            const entry = zip.file('word/document.xml');
            if (!entry) return '';
            const xml = await entry.async('string');
            const doc = new DOMParser().parseFromString(xml.replace(/<\/w:p>/g, '</w:p>\n'), 'application/xml');
            return doc.documentElement.textContent || '';
        }
        return null; // old .doc files cannot be read in the browser
    }

    /* keyword rules for each nature of partnership (values match the checkboxes) */
    const NATURE_RULES = {
        'trainings':      /\btrainings?\b|\bworkshops?\b|\bseminars?\b|capacity[\s-]building/i,
        'conferences':    /\bconferences?\b|\bsymposi(?:um|a)\b|\bforums?\b|\bcongress(?:es)?\b|\bcolloqui(?:um|a)\b/i,
        'research':       /\bresearch\b|\bjoint\s+(?:stud(?:y|ies)|publications?|projects?)\b|\bco-?authorship\b/i,
        'staff exchange': /\b(?:staff|faculty|personnel|academic|employee)s?\s+(?:exchange|mobility)\b|\bexchange\s+of\s+(?:staff|faculty|personnel|academics?)\b|\bvisiting\s+(?:professors?|scholars?|faculty|lecturers?)\b/i,
        'student exchange':    /\bstudents?\s+(?:exchange|mobility|placements?|immersions?)\b|\bexchange\s+of\s+students\b|\binternships?\b|\bOJT\b|\bon[\s-]the[\s-]job\s+training\b|\bpracticum\b/i,
        'academic programs':   /\b(?:joint|dual|double)\s+degrees?\b|\bcurricul(?:um|a)\s+development\b|\bcredit\s+transfers?\b|\bacademic\s+programs?\b|\b(?:twinning|articulation|collaborative\s+degree)\s+programs?\b|\b2\s*\+\s*2\b/i,
        'community extension': /\bcommunity\s+(?:extension|service|engagement|development|outreach)\b|\bextension\s+(?:services?|programs?|projects?|activities|work)\b|\boutreach\b|\bcultural\s+exchange\b/i,
    };

    function detectAgreement(text) {
        const moa = text.search(/memorandum\s+of\s+agreement|\bMOA\b/i);
        const mou = text.search(/memorandum\s+of\s+understanding|\bMOU\b/i);
        if (moa < 0 && mou < 0) return null;
        return (mou < 0 || (moa >= 0 && moa < mou)) ? 'moa' : 'mou'; // the one named first is the document's own title
    }

    const moaTokens = {};
    function resetMoaDetect(prefix) {
        const el = document.getElementById(prefix + 'MoaDetect');
        if (!el) return;
        moaTokens[prefix] = (moaTokens[prefix] || 0) + 1;
        el.className = 'moa-detect';
        el.textContent = 'Ticked automatically from the MOA / MOU you upload. You can still adjust it.';
    }

    ['add', 'edit'].forEach(prefix => {
        const input = document.getElementById(prefix + 'Moa');
        const status = document.getElementById(prefix + 'MoaDetect');
        if (!input || !status) return;
        const say = (msg, cls) => { status.className = 'moa-detect' + (cls ? ' ' + cls : ''); status.textContent = msg; };

        input.addEventListener('change', async () => {
            const file = input.files && input.files[0];
            const token = moaTokens[prefix] = (moaTokens[prefix] || 0) + 1;
            if (!file) { resetMoaDetect(prefix); return; }
            say('Reading the MOA / MOU…');
            let text;
            try { text = await moaText(file); }
            catch (err) { if (token === moaTokens[prefix]) say('Could not read this file. Please tick the nature of partnership yourself.', 'warn'); return; }
            if (token !== moaTokens[prefix]) return; // a newer file was picked meanwhile
            if (text === null) { say('Old .doc files cannot be read automatically. Save it as PDF or DOCX, or tick the boxes yourself.', 'warn'); return; }
            if (!text.trim()) { say('No text found in this file (it may be a scanned image). Please tick the nature of partnership yourself.', 'warn'); return; }

            const found = Object.keys(NATURE_RULES).filter(k => NATURE_RULES[k].test(text));
            const boxes = document.querySelectorAll('#' + prefix + 'CollaborationAreas input[name="collaboration_areas[]"]');
            if (found.length) boxes.forEach(cb => { cb.checked = found.includes(cb.value); });

            // agreement type: pick the matching option if the list has one
            let agreementNote = '';
            const kind = detectAgreement(text);
            const sel = document.getElementById(prefix + 'Agreement');
            if (kind && sel) {
                const words = kind === 'moa' ? /agreement|\bmoa\b/i : /understanding|\bmou\b/i;
                const opt = [...sel.options].find(o => o.value && words.test(o.value));
                if (opt) { sel.value = opt.value; agreementNote = ' Agreement type set to ' + opt.value + '.'; }
            }

            const labels = [...boxes].filter(cb => cb.checked).map(cb => cb.parentNode.textContent.trim());
            if (found.length) say('From the MOA / MOU: ' + labels.join(', ') + '.' + agreementNote + ' You can still adjust it.', 'ok');
            else say('No nature of partnership was found in the MOA / MOU. Please tick it yourself.' + agreementNote, 'warn');
        });
    });

    document.getElementById('btnAddPartner').addEventListener('click', () => {
        const f = document.getElementById('addForm');
        f.reset();
        f.updateAddress({ region: '', province: '', city: '', id: '' });
        f.fillInstitutions('');
        if (logoUI.add) logoUI.add.reset('');
        resetMoaDetect('add');
        openModal('addModal');
    });

    // AJAX submit (Save / Update / Save & Add Program)
    const handleFormSubmit = (e) => {
        e.preventDefault();
        const form = e.target;
        const nextPage = e.submitter && e.submitter.dataset.next;
        const formData = new FormData(form);
        const buttons = form.querySelectorAll('[type="submit"]');
        const saved = Array.from(buttons, b => b.innerHTML);
        buttons.forEach(b => b.disabled = true);
        if (e.submitter) e.submitter.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Saving...';
        const restore = () => buttons.forEach((b, i) => { b.disabled = false; b.innerHTML = saved[i]; });

        fetch('', { method: 'POST', body: formData })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    if (nextPage === 'programs') {
                        window.location.href = 'dashboard.php?page=programs&partner_id=' + encodeURIComponent(data.id);
                    } else {
                        location.reload();
                    }
                } else {
                    alert(data.message || 'Error saving partner.');
                    restore();
                }
            })
            .catch(() => { alert('Server error. The response was not valid JSON — check the server log.'); restore(); });
    };
    document.getElementById('addForm').addEventListener('submit', handleFormSubmit);
    document.getElementById('editForm').addEventListener('submit', handleFormSubmit);

    // Table actions
    document.getElementById('tableBody').addEventListener('click', (e) => {
        const btn = e.target.closest('.action-btn[data-act]');
        if (!btn) return;
        const tr = btn.closest('tr');
        const act = btn.dataset.act;
        let data = {};
        try { data = JSON.parse(tr.dataset.partner || '{}'); } catch (error) { return; }

        if (act === 'view') {
            const set = (id, v) => { document.getElementById(id).textContent = v; };
            set('viewInstitution', data.institution_name);
            const logoWrap = document.getElementById('viewLogoWrap');
            if (data.logo_path && SAFE_PATH.test(data.logo_path)) {
                document.getElementById('viewLogo').src = fileUrl(data.logo_path);
                logoWrap.style.display = '';
            } else {
                document.getElementById('viewLogo').removeAttribute('src');
                logoWrap.style.display = 'none';
            }
            set('viewCountry', data.country_name || 'N/A');
            set('viewAddress', [data.region, data.province, data.city, data.street_address, data.postal_code].filter(Boolean).join(', ')
                || (/^Address:/.test(data.notes || '') ? 'See Notes' : 'N/A'));
            const web = document.getElementById('viewWebsite');
            web.replaceChildren();
            if (data.website_url && /^https?:\/\//i.test(data.website_url)) {
                const a = document.createElement('a');
                a.href = data.website_url; a.target = '_blank'; a.rel = 'noopener noreferrer';
                a.textContent = data.website_url;
                web.append(a);
            } else web.textContent = 'N/A';
            set('viewTagline', data.tagline || 'N/A');
            set('viewAgreement', data.agreement_name || 'N/A');
            set('viewStatus', data.status || 'N/A');
            set('viewExpiry', data.expiry_date || 'N/A');
            set('viewContactName', [data.contact_first_name,
                data.contact_middle_name ? data.contact_middle_name.toUpperCase() + '.' : '',
                data.contact_last_name].filter(Boolean).join(' ') || 'N/A');
            set('viewContactEmail', data.contact_email || 'N/A');
            set('viewNotes', data.notes || 'No notes provided.');
            set('viewBackground', data.background || 'N/A');
            set('viewOfferings', data.offerings || 'N/A');
            let areas = [], photos = [];
            try { areas = JSON.parse(data.collaboration_areas || '[]'); } catch (error) {}
            try { photos = JSON.parse(data.profile_photos || '[]'); } catch (error) {}
            set('viewCollaboration', areas.length ? areas.map(a => PARTNERSHIP_LABELS[a] || a).join(', ') : 'N/A');
            const fileContainer = document.getElementById('viewPartnerFiles');
            fileContainer.replaceChildren();
            [['Logo', data.logo_path], ['Brochure', data.brochure_path], ['MOA / MOU', data.moa_path],
             ...photos.map((path, i) => ['Photo ' + (i + 1), path])].forEach(([label, path]) => {
                if (!path || !SAFE_PATH.test(path)) return;
                const link = document.createElement('a');
                link.href = 'file.php?path=' + encodeURIComponent(path.replace(/^\/+/, ''));
                link.target = '_blank';
                link.rel = 'noopener';
                link.textContent = label;
                fileContainer.append(link, document.createElement('br'));
            });
            openModal('viewModal');
        }

        if (act === 'edit') {
            const form = document.getElementById('editForm');
            const val = (id, v) => { document.getElementById(id).value = v || ''; };
            val('editId', data.id);
            const countrySel = document.getElementById('editCountry');
            const savedCountry = (data.country_name || '').trim();
            const match = [...countrySel.options].find(o => o.value && norm(o.value) === norm(savedCountry));
            if (match) countrySel.value = match.value;
            else if (savedCountry) { countrySel.add(new Option(savedCountry, savedCountry)); countrySel.value = savedCountry; }
            else countrySel.value = '';
            const row = ADDRESSES.find(a => String(a.id) === String(data.address_record_id));
            form.updateAddress(row
                ? { region: row.region || '', province: row.province || '', city: row.city || '', id: row.id }
                : { region: '', province: '', city: '', id: '' });
            form.fillInstitutions(data.institution_name || '');
            val('editTagline', data.tagline);
            if (document.getElementById('editWebsite')) val('editWebsite', data.website_url);
            if (logoUI.edit) {
                logoUI.edit.reset(data.logo_path && SAFE_PATH.test(data.logo_path) ? fileUrl(data.logo_path) : '');
            }
            val('editBackground', data.background);
            val('editOfferings', data.offerings);
            val('editAgreement', data.agreement_name);
            val('editStatus', data.status || 'Active');
            val('editContactFirst', data.contact_first_name);
            val('editContactMi', data.contact_middle_name);
            val('editContactLast', data.contact_last_name);
            val('editEmail', data.contact_email);
            val('editExpiry', data.expiry_date);
            val('editNotes', data.notes);
            let selectedAreas = [], photos = [];
            try { selectedAreas = JSON.parse(data.collaboration_areas || '[]'); } catch (error) {}
            try { photos = JSON.parse(data.profile_photos || '[]'); } catch (error) {}
            document.querySelectorAll('#editCollaborationAreas input[name="collaboration_areas[]"]').forEach(input => {
                input.checked = selectedAreas.includes(input.value);
            });

            // existing photos with a "remove" tick box
            const box = document.getElementById('editExistingPhotos');
            box.replaceChildren();
            const valid = photos.filter(p => SAFE_PATH.test(p));
            if (valid.length) {
                const title = document.createElement('small');
                title.textContent = 'Current photos (tick to remove)';
                box.append(title, document.createElement('br'));
                valid.forEach((path, i) => {
                    const label = document.createElement('label');
                    label.style.marginRight = '12px';
                    const cb = document.createElement('input');
                    cb.type = 'checkbox'; cb.name = 'remove_photos[]'; cb.value = path;
                    const a = document.createElement('a');
                    a.href = 'file.php?path=' + encodeURIComponent(path.replace(/^\/+/, '')); a.target = '_blank'; a.rel = 'noopener';
                    a.textContent = ' Photo ' + (i + 1);
                    label.append(cb, a);
                    box.append(label);
                });
            }
            resetMoaDetect('edit');
            openModal('editModal');
        }

        if (act === 'deactivate' || act === 'activate') {
            const name = data.institution_name || 'this partner';
            const question = act === 'deactivate'
                ? `Deactivate ${name}? The record and its history are kept, and you can reactivate it at any time.`
                : `Reactivate ${name}?`;
            if (!confirm(question)) return;
            const formData = new FormData();
            formData.append('action', act);
            formData.append('id', tr.dataset.id);
            formData.append('csrf_token', CSRF);
            btn.disabled = true;
            fetch('', { method: 'POST', body: formData })
                .then(res => res.json())
                .then(res => {
                    if (res.success) location.reload();
                    else { alert(res.message || 'Unable to update partner status.'); btn.disabled = false; }
                })
                .catch(() => { alert('Server error.'); btn.disabled = false; });
        }
    });
});
</script>