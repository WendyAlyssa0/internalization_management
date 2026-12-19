<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/program_info.php';
require_once __DIR__ . '/../config/brand.php';
require_once __DIR__ . '/../config/site_content.php'; // Admin > Website & Portal Content
require_once __DIR__ . '/../config/website_texts.php'; // Admin > Texts & Options > Section headings & texts
require_once __DIR__ . '/../config/registration.php';  // Admin > General Settings > Allow Applicant Registration
$registrationOpen = registration_open();

$pdo = db();

/** A stored upload path that is safe to link from the public site, or ''. */
function publicUploadPath($path): string {
    $path = ltrim(trim((string)$path), '/\\');
    return ($path !== '' && strpos($path, '..') === false && preg_match('#^uploads/[A-Za-z0-9_./-]+$#', $path)) ? $path : '';
}

/* ================= Programs =================
   Open outbound programs, described with the same helpers the applicant portal uses
   (types, participant groups, duration, requirements, application window). */
$GROUP_KEYS = ['student', 'faculty', 'non-teaching'];
$programsByGroup = ['student' => [], 'faculty' => [], 'non-teaching' => []];
$loadError = null;

try {
    $stmt = $pdo->query("
        SELECT p.*, c.country_name, pr.institution_name AS partner_name
        FROM programs p
        LEFT JOIN countries c ON p.country_id = c.id
        LEFT JOIN partners pr ON p.partner_id = pr.id
        WHERE p.status IN ('Active', 'Upcoming')
          AND COALESCE(LOWER(TRIM(p.mobility_direction)), 'outbound') = 'outbound'
          AND " . programApplicationWindowSql('p') . "
        ORDER BY p.id DESC
    ");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $groups = array_map(static fn($t) => str_replace(['nonteaching', 'non_teaching', 'staff'], 'non-teaching', strtolower(trim((string)$t))),
                            programJsonList($p['eligible_participant_types'] ?? null));
        if (!$groups) {
            $legacy = strtolower(trim((string)($p['eligible_account_type'] ?? '')));
            $groups = $legacy === 'both' ? ['student', 'faculty'] : ($legacy !== '' ? [$legacy] : []);
        }
        $groups = array_values(array_intersect($GROUP_KEYS, $groups));
        if (!$groups) continue;

        $requirements = [];
        foreach ($groups as $g) {
            try {
                $requirements[$g] = array_map(static fn($r) => [
                    'name'     => (string)$r['requirement_name'],
                    'required' => (bool)$r['is_required'],
                ], programRequirementsFor($pdo, (int)$p['id'], $g));
            } catch (Throwable $e) {
                error_log('website requirements: ' . $e->getMessage());
                $requirements[$g] = [];
            }
        }

        $public = [
            'id'            => (int)$p['id'],
            'title'         => (string)$p['program_name'],
            'description'   => trim((string)($p['description'] ?? '')),
            'types'         => programTypeList($p),
            'nature'        => trim((string)($p['nature_of_partnership'] ?? '')),
            'groups'        => $groups,
            'start_date'    => $p['start_date'] ?? null,
            'end_date'      => $p['end_date'] ?? null,
            'apply_start'   => $p['application_start_date'] ?? null,
            'apply_end'     => $p['application_end_date'] ?? null,
            'duration'      => programDuration($p['start_date'] ?? null, $p['end_date'] ?? null),
            'institution'   => trim((string)($p['partner_name'] ?? $p['partner_institution'] ?? '')),
            'country'       => trim((string)($p['country_name'] ?? '')),
            'requirements'  => $requirements,
        ];
        // A program open to several groups is listed under each of them
        foreach ($groups as $g) $programsByGroup[$g][] = $public;
    }
} catch (Throwable $ex) {
    error_log('website programs query failed: ' . $ex->getMessage());
    $loadError = 'We ran into a problem loading programs. Please try again shortly.';
}

/** Per-group figures for the banners and filters. */
function buildStats(array $programs): array {
    $typeCounts = [];
    $countrySet = [];
    foreach ($programs as $p) {
        foreach ($p['types'] as $t) $typeCounts[$t] = ($typeCounts[$t] ?? 0) + 1;
        if ($p['country'] !== '') $countrySet[$p['country']] = true;
    }
    ksort($typeCounts, SORT_NATURAL | SORT_FLAG_CASE);
    $countries = array_keys($countrySet);
    natcasesort($countries);
    return ['typeCounts' => $typeCounts, 'countries' => array_values($countries), 'totalPrograms' => count($programs)];
}
$studentStats     = buildStats($programsByGroup['student']);
$facultyStats     = buildStats($programsByGroup['faculty']);
$nonTeachingStats = buildStats($programsByGroup['non-teaching']);

$allTypes = [];
$distinctPrograms = [];
foreach ($programsByGroup as $list) {
    foreach ($list as $p) {
        $distinctPrograms[$p['id']] = $p;
        foreach ($p['types'] as $t) $allTypes[$t] = true;
    }
}
$allTypes = array_keys($allTypes);
natcasesort($allTypes);

/* ================= Partner institutions =================
   Every active partner, with the profile details the admin has supplied. */
$partnersForJs = [];
$areaLabels = ['trainings' => 'Trainings', 'conferences' => 'Conferences', 'research' => 'Research', 'staff exchange' => 'Staff exchange'];
try {
    try {
        $partnerRows = $pdo->query("
            SELECT pr.*, c.country_name,
                   a.street_address AS addr_street, a.city AS addr_city, a.province AS addr_province,
                   a.region AS addr_region, a.postal_code AS addr_postal
            FROM partners pr
            LEFT JOIN countries c ON c.id = pr.country_id
            LEFT JOIN countries_addresses a ON a.id = pr.address_record_id
            WHERE pr.status = 'Active'
            ORDER BY pr.institution_name
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $ex) {
        // Older databases without partners.address_record_id
        $partnerRows = $pdo->query("
            SELECT pr.*, c.country_name FROM partners pr
            LEFT JOIN countries c ON c.id = pr.country_id
            WHERE pr.status = 'Active' ORDER BY pr.institution_name
        ")->fetchAll(PDO::FETCH_ASSOC);
    }
    foreach ($partnerRows as $r) {
        $name = trim((string)($r['institution_name'] ?? ''));
        if ($name === '') continue;

        $url = trim((string)($r['website_url'] ?? ''));
        if ($url !== '' && !preg_match('#^https?://#i', $url)) $url = 'https://' . $url;
        if ($url !== '' && !filter_var($url, FILTER_VALIDATE_URL)) $url = '';

        $country = trim((string)($r['country_name'] ?? ''));
        $address = implode(', ', array_filter(array_map(static fn($k) => trim((string)($r[$k] ?? '')),
                   ['addr_street', 'addr_city', 'addr_province', 'addr_region', 'addr_postal'])));
        if ($address !== '' && $country !== '') $address .= ', ' . $country;

        $mi = trim((string)($r['contact_middle_name'] ?? ''));
        $contact = implode(' ', array_filter([
            trim((string)($r['contact_first_name'] ?? '')),
            $mi !== '' ? mb_strtoupper(mb_substr($mi, 0, 1)) . '.' : '',
            trim((string)($r['contact_last_name'] ?? '')),
        ]));

        $areas = [];
        foreach (programJsonList($r['collaboration_areas'] ?? null) as $a) {
            $a = strtolower(trim((string)$a));
            if ($a !== '') $areas[] = $areaLabels[$a] ?? ucfirst($a);
        }

        $photos = array_values(array_filter(array_map('publicUploadPath', programJsonList($r['profile_photos'] ?? null))));

        $partnersForJs[] = [
            'id'          => (int)$r['id'],
            'name'        => $name,
            'logo'        => publicUploadPath($r['logo_path'] ?? ''),
            'website'     => $url,
            'country'     => $country,
            'tagline'     => trim((string)($r['tagline'] ?? '')),
            'description' => trim((string)($r['background'] ?? '')),
            'offerings'   => trim((string)($r['offerings'] ?? '')),
            'address'     => $address,
            'contact'     => $contact,
            'areas'       => $areas,
            'brochure'    => publicUploadPath($r['brochure_path'] ?? ''),
            'photos'      => array_slice($photos, 0, 10),
        ];
    }
} catch (Throwable $ex) {
    error_log('website partners query failed: ' . $ex->getMessage());
}

/* ================= Summary figures (from system records) ================= */
// Open programs = the programs listed below (each counted once, even if open to several groups).
// Partner figures = Active partner records only, so they match the Partner Institutions section.
$totalAll = count($distinctPrograms);
$countrySet = [];
foreach ($partnersForJs as $pt) if ($pt['country'] !== '') $countrySet[mb_strtolower($pt['country'])] = true;
$totalCountries = count($countrySet);
$totalInstitutions = count($partnersForJs);

/* ================= About Us (Admin > General Settings) =================
   Only these keys are read: the settings table also holds SMTP credentials. */
$about = ['about_history' => '', 'about_office_role' => '', 'about_vision' => '', 'about_mission' => '',
          'about_contact_address' => '', 'about_contact_email' => '', 'about_contact_hours' => '',
          'about_contact_phone' => '', 'about_contact_facebook' => '', 'about_org_staff' => ''];
try {
    $st = $pdo->prepare("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('about_history', 'about_office_role', 'about_vision', 'about_mission', 'about_contact_address', 'about_contact_email', 'about_contact_hours', 'about_contact_phone', 'about_contact_facebook', 'about_org_staff')");
    $st->execute();
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) $about[$row['setting_key']] = trim((string)$row['setting_value']);
} catch (Throwable $ex) {
    error_log('website about settings: ' . $ex->getMessage());
}

/* ================= Activity photos and history (Admin > Website Content) ================= */
$galleryPhotos = $heroPhotos = $milestones = [];
$publicImage = static function ($p, string $folder): string {
    $p = ltrim(str_replace('\\', '/', (string)$p), '/');
    return preg_match('#^uploads/' . $folder . '/[A-Za-z0-9._-]+$#', $p) && is_file(__DIR__ . '/../' . $p) ? $p : '';
};
try {
    if ($pdo->query("SHOW TABLES LIKE 'gallery_photos'")->fetchColumn()) {
        foreach ($pdo->query("SELECT file_path, caption, activity_date, created_at, show_in_hero FROM gallery_photos
                              WHERE status = 'published' ORDER BY COALESCE(activity_date, DATE(created_at)) DESC, id DESC LIMIT 60")->fetchAll(PDO::FETCH_ASSOC) as $g) {
            $src = $publicImage($g['file_path'], 'gallery');
            if ($src === '') continue;
            // Dates are formatted here so every browser shows the same, correct date.
            $ts = strtotime((string)($g['activity_date'] ?: $g['created_at']));
            $photo = ['src' => $src, 'caption' => trim((string)$g['caption']),
                      'iso' => $ts ? date('Y-m-d', $ts) : '', 'date' => $ts ? date('F j, Y', $ts) : ''];
            $galleryPhotos[] = $photo;
            if ((int)$g['show_in_hero']) $heroPhotos[] = $photo;
        }
    }
    if ($pdo->query("SHOW TABLES LIKE 'history_milestones'")->fetchColumn()) {
        $milestones = $pdo->query("SELECT year_label, title, description FROM history_milestones ORDER BY sort_order, year_label")->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $ex) {
    error_log('website content query failed: ' . $ex->getMessage());
}
$heroPhotos = array_slice($heroPhotos, 0, 12);

/* ================= Announcements / invitations =================
   Admins never delete announcements; status and display dates decide visibility. */
$announcements = [];
$announcementLoadError = null;
try {
    $announcements = $pdo->query("
        SELECT title, announcement, publish_date, expiry_date, status, attachment_path
        FROM announcements
        WHERE status IN ('ongoing', 'Published')
          AND publish_date <= CURDATE()
          AND (expiry_date IS NULL OR expiry_date >= CURDATE())
        ORDER BY publish_date DESC
        LIMIT 6
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('public announcements query failed: ' . $ex->getMessage());
    $announcementLoadError = 'Announcements are temporarily unavailable.';
}

$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
/** Section header from Admin > Texts & Options > Section headings & texts */
$sectionHeader = static function (string $prefix) use ($h): string {
    $intro = website_text($prefix . '_intro');
    return '<div class="section-eyebrow">' . $h(website_text($prefix . '_eyebrow')) . '</div>'
         . '<h2>' . $h(website_text($prefix . '_title')) . ' <em>' . $h(website_text($prefix . '_highlight')) . '</em></h2>'
         . ($intro !== '' ? '<p>' . $h($intro) . '</p>' : '');
};
$aboutText = static fn(string $key): string => $about[$key] !== ''
    ? nl2br(htmlspecialchars($about[$key], ENT_QUOTES, 'UTF-8'))
    : '<span class="about-pending">To be posted soon by the Office of International Affairs.</span>';

/* Office page, laid out like the OVPLIA page: contact information + functional organization
   (managed on Admin > Public Website > Role of the Office). */
$officeContact = [];
foreach ([
    'about_contact_address'  => ['Address', 'pin'],
    'about_contact_email'    => ['Email', 'mail'],
    'about_contact_hours'    => ['Office Hours', 'clock'],
    'about_contact_phone'    => ['Phone Number/s', 'phone'],
    'about_contact_facebook' => ['Facebook', 'facebook'],
] as $key => [$label, $icon]) {
    if ($about[$key] !== '') $officeContact[$key] = ['label' => $label, 'icon' => $icon, 'value' => $about[$key]];
}
if (isset($officeContact['about_contact_facebook']) && !preg_match('#^https?://#i', $officeContact['about_contact_facebook']['value'])) {
    unset($officeContact['about_contact_facebook']);
}

/* Footer links: Facebook from Role of the Office > Contact; Instagram and handbook from Website & Portal Content */
$safeUrl = static fn(string $u): string => preg_match('#^https?://#i', $u) ? $u : '';
$facebookUrl  = $safeUrl((string)($officeContact['about_contact_facebook']['value'] ?? ''));
$instagramUrl = $safeUrl(site_text('web_instagram_url'));
$handbookUrl  = $safeUrl(site_text('web_handbook_url'));
$footerEmail  = isset($officeContact['about_contact_email'])
    ? (preg_split('/[\s,;]+/', $officeContact['about_contact_email']['value'], -1, PREG_SPLIT_NO_EMPTY)[0] ?? '')
    : '';
if ($footerEmail !== '' && !filter_var($footerEmail, FILTER_VALIDATE_EMAIL)) $footerEmail = '';
$officeStaff = [];
foreach ((array)json_decode($about['about_org_staff'] ?: '[]', true) as $person) {
    if (!is_array($person) || trim((string)($person['name'] ?? '')) === '') continue;
    $officeStaff[] = [
        'name'     => trim((string)$person['name']),
        'position' => trim((string)($person['position'] ?? '')),
        'photo'    => publicUploadPath($person['photo'] ?? ''),
        'email'    => filter_var(trim((string)($person['email'] ?? '')), FILTER_VALIDATE_EMAIL) ?: '',
        'details'  => trim((string)($person['details'] ?? '')),
    ];
}
$personInitials = static function (string $name): string {
    $out = '';
    foreach (preg_split('/\s+/', $name) as $w) {
        if ($w !== '' && ctype_alpha(substr($w, 0, 1))) $out .= strtoupper(substr($w, 0, 1));
        if (strlen($out) === 2) break;
    }
    return $out !== '' ? $out : '?';
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0"/>
<link rel="icon" type="image/png" href="../asset/img/psu_logo.png">
<title>PSU Internationalization — Programs Portal</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;700;800&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../asset/css/website.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/website.css') ?>">
<link rel="stylesheet" href="../asset/css/psu_lion.css">
<link rel="stylesheet" href="../asset/css/responsive.css">
<?php
  // Layout refresh. The ?v= number changes whenever the file changes, so browsers never keep an old copy.
  $refreshCss = __DIR__ . '/../asset/css/website-mockup.css';
  if (is_file($refreshCss)):
?>
<link rel="stylesheet" href="../asset/css/website-mockup.css?v=<?= (int)filemtime($refreshCss) ?>">
<?php else: ?>
<!-- asset/css/website-mockup.css was not found: upload it to asset/css/. Basic tab styles below keep the page usable. -->
<style>
.audience-switch{max-width:1200px;margin:0 auto;padding:64px 24px 0}
.audience-tabs{display:flex;gap:8px;flex-wrap:wrap;border-bottom:1px solid var(--border-light)}
.audience-tab{display:inline-flex;align-items:center;gap:10px;padding:14px 20px;margin-bottom:-1px;background:none;border:none;border-bottom:3px solid transparent;cursor:pointer;font:700 .98rem var(--font-heading);color:var(--text-muted)}
.audience-tab .ic{width:1.15em;height:1.15em}
.audience-tab[aria-selected="true"]{color:var(--psu-navy);border-bottom-color:var(--psu-gold)}
.audience-tab-count{min-width:24px;padding:2px 8px;border-radius:9999px;background:var(--bg-alt);font:700 .75rem var(--font-body);text-align:center}
.audience-tab[aria-selected="true"] .audience-tab-count{background:var(--psu-navy);color:#fff}
.audience-section[hidden]{display:none}
</style>
<?php endif; ?>
</head>
<body>
<a class="skip-link" href="#programs">Skip to programs</a>

<!-- NAV: Overview | Programs (Student / Faculty) | Partner Institutions -->
<div class="nav-wrapper" id="navWrapper">
  <nav>
    <a href="#overview" class="nav-brand">
      <div class="nav-logo-frame">
        <!-- Place the official PSU logo at ../asset/img/psu_logo.png -->
        <img src="../asset/img/psu_logo.png" alt="PSU logo" class="nav-logo-img"
             onerror="this.style.display='none';this.nextElementSibling.style.display='block'">
        <span class="nav-logo-fallback">PSU</span>
        <span class="logo-globe" aria-hidden="true"></span>
      </div>
      <div class="nav-divider"></div>
      <div class="nav-title">Internationalization</div>
    </a>

    <ul class="nav-links" id="navLinks">
      <li><a href="#overview" class="nav-link" data-spy="overview">Overview</a></li>
      <li class="nav-dropdown">
        <a href="#about" class="nav-link" data-spy="about">About Us ▾</a>
        <ul class="dropdown-menu">
          <li><a href="#about" data-spy="about">About the Office</a></li>
          <li><a href="#history" data-spy="history">History</a></li>
          <li><a href="#photos" data-spy="photos">Photos</a></li>
        </ul>
      </li>
      <li><a href="#announcements" class="nav-link" data-spy="announcements">Announcements</a></li>
      <li class="nav-dropdown">
        <a href="#programs" class="nav-link" data-spy="programs">Programs ▾</a>
        <ul class="dropdown-menu">
          <li><a href="#studentPrograms" data-spy="studentPrograms">Student Programs</a></li>
          <li><a href="#facultyPrograms" data-spy="facultyPrograms">Faculty Programs</a></li>
          <li><a href="#nonTeachingPrograms" data-spy="nonTeachingPrograms">Non-teaching Programs</a></li>
        </ul>
      </li>
      <li><a href="#institutionsGrid" class="nav-link" data-spy="institutionsGrid">Partner Institutions</a></li>
    </ul>

    <div class="nav-actions">
      <?php if ($registrationOpen): ?><a href="register.php" class="btn-outline">Create Account</a><?php endif; ?>
      <a href="user_login.php" class="btn-solid">
        Log In Now
        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 16l-4-4m0 0l4-4m-4 4h14m-5 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h7a3 3 0 013 3v1"></path></svg>
      </a>
      <button class="nav-hamburger" id="navToggle" aria-label="Menu"><span></span><span></span><span></span></button>
    </div>
  </nav>
</div>

<!-- HERO / OVERVIEW -->
<?php
if (!function_exists('ui_icon')) {
  function ui_icon(string $name): string {
    static $icons = [
      'cap' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 10 12 5 2 10l10 5 10-5z"/><path d="M6 12v5c3 2 9 2 12 0v-5"/></svg>',
      'teacher' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 4h18"/><path d="M4 4v10h16V4"/><path d="M12 14v4"/><path d="m8 21 4-3 4 3"/></svg>',
      'staff' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="11" r="2.5"/><path d="M5.5 17a4 4 0 0 1 7 0"/><path d="M15 10h3M15 14h3"/></svg>',
      'briefcase' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/></svg>',
      'exchange' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m17 1 4 4-4 4"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><path d="m7 23-4-4 4-4"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/></svg>',
      'flask' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 3h6"/><path d="M10 3v6L4 19a2 2 0 0 0 2 3h12a2 2 0 0 0 2-3l-6-10V3"/><path d="M7 15h10"/></svg>',
      'book' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>',
      'alert' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3 2 21h20L12 3z"/><path d="M12 10v5M12 18h.01"/></svg>',
      'inbox' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 12h-6l-2 3h-4l-2-3H2"/><path d="M5.5 5h13L22 12v6a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2v-6z"/></svg>',
      'clip' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21 11-9 9a5 5 0 0 1-7-7l9-9a3.5 3.5 0 0 1 5 5l-9 9a2 2 0 0 1-3-3l8-8"/></svg>',
      'pin' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s7-7 7-12a7 7 0 0 0-14 0c0 5 7 12 7 12z"/><circle cx="12" cy="10" r="2.5"/></svg>',
      'globe' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M2 12h20"/><path d="M12 2a15 15 0 0 1 0 20 15 15 0 0 1 0-20"/></svg>',
      'file' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h8"/></svg>',
      'calendar' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>',
      'search' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>',
      'building' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 21h18M5 21V10M19 21V10M9 21v-7M15 21v-7"/><path d="M2 10 12 4l10 6z"/></svg>',
      'users' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="8" r="4"/><path d="M2 21v-1a6 6 0 0 1 12 0v1"/><path d="M16 4a4 4 0 0 1 0 8"/><path d="M22 21v-1a6 6 0 0 0-4-5.6"/></svg>',
      'mail' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/></svg>',
      'phone' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/></svg>',
      'clock' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg>',
      'facebook' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z"/></svg>',
      'instagram' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="2" width="20" height="20" rx="5"/><circle cx="12" cy="12" r="4"/><path d="M17.5 6.5h.01"/></svg>',
      'clipboard' => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="M9 12h6M9 16h6"/></svg>'
    ];
    return $icons[$name] ?? '';
  }
}
?>
<?php
  // Animated lion: drop a short looping clip at asset/video/psu-lion.mp4 (and optionally .webm).
  // If no clip is there, the still lion image (asset/img/psu-lion.png) is shown instead.
  $lionVideoMp4  = __DIR__ . '/../asset/video/psu-lion.mp4';
  $lionVideoWebm = __DIR__ . '/../asset/video/psu-lion.webm';
  $hasLionVideo  = is_file($lionVideoMp4) || is_file($lionVideoWebm);
  $hasLionPhoto  = !$hasLionVideo && is_file(__DIR__ . '/../asset/img/psu-lion-hero.jpg');
?>
<?php
  // Moving diagonal panels of activity photos (Admin > Website Content) are the hero background
  // when no lion photo or video fills it; the golden mascot then stands in the foreground.
  $showPanels = $heroPhotos && !$hasLionVideo && !$hasLionPhoto;
  $showMascot = !$hasLionVideo && !$hasLionPhoto;
?>
<section class="hero<?= $hasLionVideo ? ' has-lion-video' : '' ?><?= $hasLionPhoto ? ' has-lion-photo' : '' ?><?= $showMascot ? ' has-mascot' : '' ?><?= $showPanels ? ' has-panels' : '' ?>" id="overview">
  <?php if ($showPanels): ?>
  <div class="hero-panels" aria-hidden="true">
    <div class="hero-panels-track">
      <?php for ($loop = 0; $loop < 2; $loop++): // the list twice, for a seamless loop
        foreach (array_pad($heroPhotos, max(6, count($heroPhotos)), null) as $i => $hp):
          $hp = $hp ?? $heroPhotos[$i % count($heroPhotos)]; ?>
        <div class="hero-panel" style="background-image:url('../<?= $h($hp['src']) ?>')"></div>
      <?php endforeach; endfor; ?>
    </div>
  </div>
  <?php endif; ?>
  <?php if ($showMascot): ?><div class="hero-mascot"><?= psu_lion() ?></div><?php endif; ?>
  <div class="hero-bg-dots"></div>
  <div class="hero-globe">
    <!-- Spinning globe -->
    <div class="orbit-text" aria-hidden="true">
      <div class="globe"><div class="globe-map"></div></div>
    </div>
    <!-- A small plane flies around the orbit -->
    <div class="orbit-plane" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M21 16v-2l-8-5V3.5a1.5 1.5 0 0 0-3 0V9l-8 5v2l8-2.5V19l-2 1.5V22l3.5-1 3.5 1v-1.5L13 19v-5.5z"/></svg></div>
  </div>
  <?php if ($hasLionVideo): ?>
  <video class="hero-lion-video" autoplay muted loop playsinline preload="metadata"
         poster="../asset/img/psu-lion.png" aria-hidden="true" tabindex="-1">
    <?php if (is_file($lionVideoWebm)): ?><source src="../asset/video/psu-lion.webm" type="video/webm"><?php endif; ?>
    <?php if (is_file($lionVideoMp4)): ?><source src="../asset/video/psu-lion.mp4" type="video/mp4"><?php endif; ?>
  </video>
  <?php elseif (is_file(__DIR__ . '/../asset/img/psu-lion-hero.jpg')): ?>
  <!-- Lion illustration (static) -->
  <div class="hero-lion" aria-hidden="true">
    <div class="hl-img hl-base"></div>
  </div>
  <?php endif; ?>
  <div class="hero-content">
    <div class="hero-eyebrow"><span><?= $h(site_text('web_hero_eyebrow')) ?></span></div>
    <h1><?= $h(site_text('web_hero_title')) ?> <em><?= $h(site_text('web_hero_highlight')) ?></em></h1>
    <p class="hero-desc"><?= $h(site_text('web_hero_desc')) ?></p>

    <div class="search-container">
      <div class="search-bar">
        <div class="search-input-wrapper">
          <svg class="search-icon" width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
          <input type="text" placeholder="Search programs or countries" aria-label="Search programs, countries or institutions" id="searchInput"/>
        </div>
        <div class="search-divider"></div>
        <div class="search-select-wrapper">
          <select id="typeFilter">
            <option value="">All Types</option>
            <?php foreach ($allTypes as $t): ?>
              <option value="<?= $h($t) ?>"><?= $h($t) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <button class="search-btn" onclick="applySearch()">
          <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
          Search Programs
        </button>
      </div>
    </div>

    <?php
      // Quick-search chips: countries that have open programs (from the programs listed below)
      $quickCountries = [];
      foreach ($distinctPrograms as $dp) if ($dp['country'] !== '') $quickCountries[$dp['country']] = true;
      $quickCountries = array_slice(array_keys($quickCountries), 0, 6);
      if ($quickCountries):
    ?>
    <div class="quick-search" aria-label="Quick search by country">
      <span>Try:</span>
      <?php foreach ($quickCountries as $qc): ?>
        <button type="button" class="quick-chip" data-q="<?= $h($qc) ?>"><?= ui_icon('pin') ?> <?= $h($qc) ?></button>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- Live counts -->
    <div class="stats-strip">
      <div class="stat-item"><div class="stat-value"><?= (int)$totalAll ?></div><div class="stat-label">Open Programs</div><div class="stat-underline"></div></div>
      <div class="stat-item"><div class="stat-value"><?= (int)$totalCountries ?></div><div class="stat-label">Partner Countries</div><div class="stat-underline"></div></div>
      <div class="stat-item"><div class="stat-value"><?= (int)$totalInstitutions ?></div><div class="stat-label">Partner Institutions</div><div class="stat-underline"></div></div>
      <a href="#programs" class="slide-btn" aria-label="Explore programs">
        <span class="slide-btn-text" aria-hidden="true"><span>Explore programs &#8226; Go global &#8226; Apply now &#8226;&nbsp;</span><span>Explore programs &#8226; Go global &#8226; Apply now &#8226;&nbsp;</span></span>
        <span class="slide-btn-arrow"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14M5 12l7 7 7-7"/></svg></span>
      </a>
    </div>
  </div>
  <?php
    // Moving text in the banner: a vertical column of program types
    $vWords = $allTypes ?: ['Student Exchange', 'Research', 'Internship', 'Training'];
  ?>
  <div class="hero-vmarquee" aria-hidden="true">
    <div class="vm-track">
      <?php for ($copy = 0; $copy < 2; $copy++): ?>
      <ul><?php foreach ($vWords as $vw): ?><li><?= $h($vw) ?></li><?php endforeach; ?></ul>
      <?php endfor; ?>
    </div>
  </div>
</section>

<?php
  /* Moving ribbon under the banner: partner universities and countries from the database */
  $tickerItems = [];
  foreach ($partnersForJs as $pt) {
      $tickerItems[] = ['name' => $pt['name'], 'country' => $pt['country']];
  }
  if ($tickerItems):
?>
<div class="psu-ticker" aria-label="Partner institutions">
  <div class="psu-ticker-track">
    <?php for ($copy = 0; $copy < 2; $copy++): // two copies for a seamless loop ?>
    <ul class="psu-ticker-list"<?= $copy ? ' aria-hidden="true"' : '' ?>>
      <?php foreach ($tickerItems as $ti): ?>
        <li><?= ui_icon('globe') ?> <strong><?= $h($ti['name']) ?></strong><?php if ($ti['country'] !== ''): ?> <span><?= $h($ti['country']) ?></span><?php endif; ?></li>
      <?php endforeach; ?>
    </ul>
    <?php endfor; ?>
  </div>
</div>
<?php endif; ?>

<!-- ABOUT -->
<section class="about-section" id="about">
  <div class="section-header">
    <div class="section-eyebrow">About Us</div>
    <h2>PSU <em>Internationalization</em></h2>
    <p><?= $h(site_text('web_about_intro')) ?></p>
  </div>
  <!-- Role: Admin > Role of the Office. Vision and Mission: Admin > General Settings. -->
  <div class="about-grid">
    <article class="about-card wide">
      <h3>Role of the Internationalization Office</h3>
      <p><?= $aboutText('about_office_role') ?></p>
    </article>
    <article class="about-card">
      <h3>Vision</h3>
      <p><?= $aboutText('about_vision') ?></p>
    </article>
    <article class="about-card">
      <h3>Mission</h3>
      <p><?= $aboutText('about_mission') ?></p>
    </article>
  </div>

  <?php if ($officeContact): ?>
  <!-- Contact Information (like the OVPLIA page) -->
  <div class="office-contact" aria-labelledby="officeContactTitle">
    <h3 class="office-block-title" id="officeContactTitle">Contact Information</h3>
    <ul class="office-contact-list">
      <?php foreach ($officeContact as $key => $c): ?>
        <li>
          <span class="office-contact-ic"><?= ui_icon($c['icon']) ?></span>
          <span>
            <strong><?= $h($c['label']) ?></strong>
            <?php if ($key === 'about_contact_facebook'): ?>
              <a href="<?= $h($c['value']) ?>" target="_blank" rel="noopener noreferrer">Visit our Facebook page ↗</a>
            <?php elseif ($key === 'about_contact_email'): ?>
              <?php foreach (preg_split('/[\s,;]+/', $c['value'], -1, PREG_SPLIT_NO_EMPTY) as $em): ?>
                <a href="mailto:<?= $h($em) ?>"><?= $h($em) ?></a>
              <?php endforeach; ?>
            <?php else: ?>
              <?= nl2br($h($c['value'])) ?>
            <?php endif; ?>
          </span>
        </li>
      <?php endforeach; ?>
    </ul>
  </div>
  <?php endif; ?>

  <?php if ($officeStaff): ?>
  <!-- Functional Organization (like the OVPLIA page) -->
  <div class="office-org" aria-labelledby="officeOrgTitle">
    <h3 class="office-block-title" id="officeOrgTitle">Functional Organization</h3>
    <div class="office-org-grid">
      <?php foreach ($officeStaff as $pi => $person): ?>
        <button type="button" class="office-person" data-person="<?= (int)$pi ?>" aria-haspopup="dialog"
                aria-label="<?= $h($person['name']) ?><?= $person['position'] !== '' ? ', ' . $h($person['position']) : '' ?>. View profile">
          <div class="office-person-photo">
            <?php if ($person['photo'] !== ''): ?>
              <img src="../<?= $h($person['photo']) ?>" alt="<?= $h($person['name']) ?>" loading="lazy"
                   onerror="this.remove()">
            <?php endif; ?>
            <span aria-hidden="true"><?= $h($personInitials($person['name'])) ?></span>
          </div>
          <span class="office-person-text">
            <strong><?= $h($person['name']) ?></strong>
            <?php if ($person['position'] !== ''): ?><span><?= $h($person['position']) ?></span><?php endif; ?>
            <em class="office-person-more">View profile →</em>
          </span>
        </button>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- Person profile window (opens when a photo card is clicked) -->
  <div class="person-overlay" id="personOverlay" hidden>
    <div class="person-modal" role="dialog" aria-modal="true" aria-labelledby="personName">
      <button type="button" class="person-close" id="personClose" aria-label="Close">✕</button>
      <div class="person-hero">
        <div class="person-photo" id="personPhoto"></div>
        <h3 id="personName"></h3>
        <p id="personPos"></p>
      </div>
      <div class="person-body">
        <a class="person-email" id="personEmail" hidden></a>
        <h4 id="personAboutTitle">Profile</h4>
        <p class="person-details" id="personDetails"></p>
      </div>
    </div>
  </div>
  <script>
    (function () {
      const STAFF = <?= json_encode($officeStaff, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
      const overlay = document.getElementById('personOverlay');
      document.body.appendChild(overlay); // the About section clips its children, so the window lives at page level
      const $ = id => document.getElementById(id);
      let opener = null;
      const initials = n => n.trim().split(/\s+/).filter(w => /[A-Za-z]/.test(w[0])).slice(0, 2).map(w => w[0]).join('').toUpperCase() || '?';

      function open(i, btn) {
        const p = STAFF[i];
        if (!p) return;
        opener = btn;
        const photo = $('personPhoto');
        photo.textContent = initials(p.name);
        if (p.photo) {
          const img = new Image();
          img.alt = p.name;
          img.src = '../' + p.photo;
          img.onerror = () => img.remove();
          photo.appendChild(img);
        }
        $('personName').textContent = p.name;
        $('personPos').textContent = p.position;
        $('personPos').hidden = !p.position;
        const mail = $('personEmail');
        mail.hidden = !p.email;
        if (p.email) { mail.href = 'mailto:' + p.email; mail.textContent = p.email; }
        $('personDetails').textContent = p.details || 'More information about ' + p.name + ' will be posted soon.';
        $('personDetails').classList.toggle('is-pending', !p.details);
        overlay.hidden = false;
        requestAnimationFrame(() => overlay.classList.add('open'));
        document.body.style.overflow = 'hidden';
        $('personClose').focus();
      }
      function close() {
        if (overlay.hidden) return;
        overlay.classList.remove('open');
        overlay.hidden = true;
        document.body.style.overflow = '';
        if (opener) opener.focus();
      }
      document.querySelectorAll('.office-person[data-person]').forEach(btn =>
        btn.addEventListener('click', () => open(+btn.dataset.person, btn)));
      $('personClose').addEventListener('click', close);
      overlay.addEventListener('click', e => { if (e.target === overlay) close(); });
      document.addEventListener('keydown', e => {
        if (overlay.hidden) return;
        if (e.key === 'Escape') close();
        if (e.key === 'Tab') { // keep focus inside the window
          const f = [...overlay.querySelectorAll('button, a[href]:not([hidden])')];
          const first = f[0], last = f[f.length - 1];
          if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
          else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
        }
      });
    })();
  </script>
  <?php endif; ?>
</section>

<!-- HISTORY (narrative: General Settings > Background and History; timeline: Website Content > History) -->
<section class="history-section" id="history">
  <div class="section-header">
    <div class="section-eyebrow">Our Story</div>
    <h2>History of <em>Internationalization</em> at PSU</h2>
  </div>
  <div class="history-wrap">
    <article class="about-card history-text">
      <h3>Background and History</h3>
      <p><?= $aboutText('about_history') ?></p>
    </article>
    <?php if ($milestones): ?>
    <ol class="history-timeline">
      <?php foreach ($milestones as $m): ?>
        <li>
          <span class="ht-year"><?= $h($m['year_label']) ?></span>
          <div class="ht-body">
            <strong><?= $h($m['title']) ?></strong>
            <?php if (!empty($m['description'])): ?><p><?= nl2br($h($m['description'])) ?></p><?php endif; ?>
          </div>
        </li>
      <?php endforeach; ?>
    </ol>
    <?php endif; ?>
  </div>
</section>

<!-- PHOTOS (Website Content > Activity Photos) -->
<section class="photos-section" id="photos">
  <div class="section-header">
    <?= $sectionHeader('webx_photos') ?>
  </div>
  <?php if (!$galleryPhotos): ?>
    <p class="about-pending" style="text-align:center"><?= $h(website_text('webx_photos_empty')) ?></p>
  <?php else: ?>
  <div class="photos-grid">
    <?php foreach ($galleryPhotos as $gp): ?>
      <figure class="photo-card">
        <a href="../<?= $h($gp['src']) ?>" target="_blank" rel="noopener"><img src="../<?= $h($gp['src']) ?>" alt="<?= $h($gp['caption'] ?: 'PSU internationalization activity') ?>" loading="lazy"></a>
        <figcaption>
          <?php if ($gp['date']): ?><time datetime="<?= $h($gp['iso']) ?>"><?= $h($gp['date']) ?></time><?php endif; ?>
          <?php if ($gp['caption']): ?><span><?= $h($gp['caption']) ?></span><?php endif; ?>
        </figcaption>
      </figure>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>

<!-- ANNOUNCEMENTS -->
<section id="announcements" class="announce-section">
  <div class="section-header">
    <?= $sectionHeader('webx_announce') ?>
  </div>
  <?php if ($announcementLoadError): ?>
    <div class="announce-empty" role="status"><?= ui_icon('alert') ?><p><?= $h($announcementLoadError) ?></p></div>
  <?php elseif (!$announcements): ?>
    <div class="announce-empty"><?= ui_icon('inbox') ?><p><?= $h(website_text('webx_announce_empty')) ?></p></div>
  <?php else: ?>
    <div class="announce-grid<?= count($announcements) === 1 ? ' is-single' : '' ?>">
      <?php foreach ($announcements as $ai => $announcement):
          $pubTs   = strtotime((string)$announcement['publish_date']);
          $isNew   = $pubTs && (time() - $pubTs) < 7 * 86400;
          $status  = strtolower((string)$announcement['status']) === 'published' ? 'Published' : 'Ongoing';
          $body    = (string)$announcement['announcement'];
          $isLong  = mb_strlen($body) > 260;
          $attachmentPath = ltrim((string)($announcement['attachment_path'] ?? ''), '/\\');
          $hasAttachment  = strpos($attachmentPath, 'uploads/announcements/') === 0 && strpos($attachmentPath, '..') === false;
      ?>
        <article class="announce-card<?= $ai === 0 ? ' is-featured' : '' ?>"<?= $ai === 0 && count($announcements) > 2 ? ' style="grid-row:span ' . (count($announcements) - 1) . '"' : '' ?>>
          <div class="announce-date" aria-hidden="true">
            <strong><?= $pubTs ? date('d', $pubTs) : '' ?></strong>
            <span><?= $pubTs ? date('M', $pubTs) : '' ?></span>
            <small><?= $pubTs ? date('Y', $pubTs) : '' ?></small>
          </div>
          <div class="announce-body">
            <div class="announce-pills">
              <span class="announce-pill is-status"><?= $h($status) ?></span>
              <?php if ($isNew): ?><span class="announce-pill is-new">New</span><?php endif; ?>
            </div>
            <h3><?= $h($announcement['title']) ?></h3>
            <p class="announce-meta">
              Posted <time datetime="<?= $h($announcement['publish_date']) ?>"><?= $h(date('M d, Y', $pubTs ?: time())) ?></time>
              <?php if (!empty($announcement['expiry_date'])): ?>
                · Until <time datetime="<?= $h($announcement['expiry_date']) ?>"><?= $h(date('M d, Y', strtotime((string)$announcement['expiry_date']))) ?></time>
              <?php endif; ?>
            </p>
            <p class="announce-text<?= $isLong ? ' is-clamped' : '' ?>" id="announce-text-<?= (int)$ai ?>"><?= $h($body) ?></p>
            <div class="announce-actions">
              <?php if ($isLong): ?>
                <button type="button" class="announce-more" aria-expanded="false" aria-controls="announce-text-<?= (int)$ai ?>">Read more</button>
              <?php endif; ?>
              <?php if ($hasAttachment): ?>
                <a class="announce-attach" href="../<?= $h($attachmentPath) ?>" target="_blank" rel="noopener noreferrer"><?= ui_icon('clip') ?> View attachment</a>
              <?php endif; ?>
            </div>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<?php if ($loadError): ?>
  <div class="audience-section" id="studentPrograms"><div class="programs-empty"><p><?= $h($loadError) ?></p></div></div>
<?php else: ?>
<?php
$audienceSections = [
    ['key' => 'student', 'id' => 'studentPrograms', 'suffix' => 'Student', 'banner' => 'students', 'icon' => 'cap',
     'title' => website_text('webx_banner_student_title'), 'list' => 'Available Student Programs', 'stats' => $studentStats,
     'text' => website_text('webx_banner_student_text')],
    ['key' => 'faculty', 'id' => 'facultyPrograms', 'suffix' => 'Faculty', 'banner' => 'faculty', 'icon' => 'teacher',
     'title' => website_text('webx_banner_faculty_title'), 'list' => 'Available Faculty Programs', 'stats' => $facultyStats,
     'text' => website_text('webx_banner_faculty_text')],
    ['key' => 'non-teaching', 'id' => 'nonTeachingPrograms', 'suffix' => 'NonTeaching', 'banner' => 'nonteaching', 'icon' => 'staff',
     'title' => website_text('webx_banner_nonteaching_title'), 'list' => 'Available Non-teaching Programs', 'stats' => $nonTeachingStats,
     'text' => website_text('webx_banner_nonteaching_text')],
];
?>
<!-- PROGRAMS: one section with a tab per audience (tabs are switched by the script at the end of the page) -->
<div class="audience-switch" id="programs">
  <div class="section-header">
    <?= $sectionHeader('webx_programs') ?>
  </div>
  <div class="audience-tabs" role="tablist" aria-label="Programs by participant group" hidden>
    <?php foreach ($audienceSections as $i => $a): ?>
      <button type="button" class="audience-tab" role="tab" id="tab-<?= $h($a['id']) ?>"
              aria-controls="<?= $h($a['id']) ?>" aria-selected="<?= $i === 0 ? 'true' : 'false' ?>"
              tabindex="<?= $i === 0 ? '0' : '-1' ?>" data-audience="<?= $h($a['key']) ?>">
        <?= ui_icon($a['icon']) ?>
        <?= $h(['student' => 'Students', 'faculty' => 'Faculty', 'non-teaching' => 'Non-teaching'][$a['key']]) ?>
        <span class="audience-tab-count" data-count-for="<?= $h($a['key']) ?>"><?= (int)$a['stats']['totalPrograms'] ?></span>
      </button>
    <?php endforeach; ?>
  </div>
</div>
<?php
foreach ($audienceSections as $i => $a):
    $k = $a['key']; $s = $a['stats'];
    $camel = lcfirst($a['suffix']);
?>
<!-- <?= $h(strtoupper($k)) ?> PROGRAMS -->
<section class="audience-section<?= $k === 'faculty' ? ' faculty-section' : '' ?>" id="<?= $a['id'] ?>" role="tabpanel" aria-labelledby="tab-<?= $h($a['id']) ?>">
  <div class="audience-banner <?= $a['banner'] ?>">
    <div class="audience-banner-icon"><?= ui_icon($a['icon']) ?></div>
    <div class="audience-banner-text">
      <h2><?= $h($a['title']) ?></h2>
      <p><?= $h($a['text']) ?></p>
    </div>
    <div class="audience-banner-count"><?= (int)$s['totalPrograms'] ?><small>Programs</small></div>
  </div>

  <div class="page-body">
    <aside class="sidebar">
      <div class="filter-card">
        <h3>Program Type</h3>
        <div class="filter-group">
          <?php if (!$s['typeCounts']): ?><p style="font-size:.85rem;color:var(--text-light)">No program types yet.</p><?php endif; ?>
          <?php foreach ($s['typeCounts'] as $type => $count): ?>
            <label><input type="checkbox" data-filter="type" data-audience="<?= $k ?>" value="<?= $h($type) ?>" onchange="filterCards('<?= $k ?>')"> <?= $h($type) ?> <span class="badge-count"><?= (int)$count ?></span></label>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="filter-card">
        <h3>Country / Region</h3>
        <select id="countryFilter<?= $a['suffix'] ?>" onchange="filterCards('<?= $k ?>')">
          <option value="">All Countries</option>
          <?php foreach ($s['countries'] as $countryName): ?>
            <option><?= $h($countryName) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="filter-card">
        <h3>Duration</h3>
        <div class="filter-group">
          <?php foreach (['Under 1 month', '1 – 3 months', '4 – 6 months', '1 semester', '1 academic year'] as $d): ?>
            <label><input type="checkbox" data-filter="duration" data-audience="<?= $k ?>" value="<?= $d ?>" onchange="filterCards('<?= $k ?>')"> <?= $d ?></label>
          <?php endforeach; ?>
        </div>
      </div>
      <button class="clear-btn" onclick="clearFilters('<?= $k ?>')">Clear all filters</button>
    </aside>

    <main>
      <div class="listings-header">
        <div>
          <h2><?= $h($a['list']) ?></h2>
          <span id="resultCount<?= $a['suffix'] ?>">Showing <?= (int)$s['totalPrograms'] ?> of <?= (int)$s['totalPrograms'] ?> programs</span>
          <p class="listings-hint">Open a program to see who can apply, its requirements, and how to apply.</p>
        </div>
        <select class="sort-select" id="sortSelect<?= $a['suffix'] ?>">
          <option value="deadline">Sort: Deadline (Soonest)</option>
          <option value="az">Sort: A → Z</option>
        </select>
      </div>
      <div id="<?= $camel ?>ProgramListContainer"></div>
      <div class="pagination" id="<?= $camel ?>PaginationBar"></div>
    </main>
  </div>
</section>

<?php endforeach; ?>
<?php endif; ?>

<!-- HOW IT WORKS (step texts: Admin > Texts & Options, the same steps shown in each program window) -->
<section class="how-section" id="how">
  <div class="section-header">
    <div class="section-eyebrow">How it works</div>
    <h2>Your path <em>abroad</em></h2>
    <p>Four steps from finding a program to flying out.</p>
  </div>
  <ol class="how-steps">
    <?php foreach ([1 => 'users', 2 => 'clipboard', 3 => 'file', 4 => 'globe'] as $step => $icon): ?>
    <li class="how-step">
      <span class="how-num"><?= $step ?></span>
      <div class="how-icon"><?= ui_icon($icon) ?></div>
      <h3><?= $h(website_text("webx_apply_{$step}_title")) ?></h3>
      <p><?= $h(website_text("webx_apply_{$step}_text")) ?></p>
    </li>
    <?php endforeach; ?>
  </ol>
</section>

<!-- PARTNER INSTITUTIONS (auto-updates from the partners table; logos link to each partner's site) -->
<section class="institutions-section" id="institutionsGrid">
  <div class="section-header">
    <?= $sectionHeader('webx_partners') ?>
  </div>
  <div class="institutions-grid" id="institutionsGridContainer"></div>
</section>

<!-- PROGRAM DETAIL MODAL -->
<div class="modal-overlay" id="modalOverlay" onclick="closeModal(event)">
  <div class="modal" id="modalBox" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
    <div class="modal-header">
      <div class="modal-logo" id="modalLogo"></div>
      <div>
        <div class="modal-title" id="modalTitle"></div>
        <a class="modal-institution" id="modalInstitution" onclick="openInstitutionFromModal(event)"></a>
        <div class="card-tags" id="modalTags"></div>
      </div>
      <button class="modal-close" onclick="closeModalDirect()" aria-label="Close">✕</button>
    </div>
    <div class="modal-body">
      <div class="modal-section"><h4>About this Program</h4><p id="modalDesc"></p></div>
      <div class="modal-section"><h4>Program Details</h4><div class="modal-meta" id="modalMeta"></div></div>
      <div class="modal-section"><h4>Requirements</h4><ul class="requirements-list" id="modalReqs"></ul></div>
      <div class="modal-section">
        <h4>How to apply</h4>
        <ol class="apply-steps">
          <?php for ($step = 1; $step <= 4; $step++): ?>
          <li><strong><?= $h(website_text("webx_apply_{$step}_title")) ?></strong><span><?= $h(website_text("webx_apply_{$step}_text")) ?></span></li>
          <?php endfor; ?>
        </ol>
      </div>
      <?php if ($registrationOpen): ?>
      <a href="register.php" id="applyLink" class="apply-btn">Pre-register for this Program</a>
      <?php else: ?>
      <p class="apply-btn apply-closed" role="status"><?= $h(registration_closed_message()) ?></p>
      <?php endif; ?>
      <p class="apply-note"><?= $h(website_text('webx_apply_note')) ?></p>
    </div>
  </div>
</div>

<!-- PARTNER PROFILE PANEL -->
<div class="profile-overlay" id="profileOverlay" onclick="closeProfile(event)">
  <div class="profile-panel" id="profilePanel" role="dialog" aria-modal="true" aria-labelledby="profileName">
    <div class="profile-banner">
      <button class="profile-close" onclick="closeProfileDirect()" aria-label="Close">✕</button>
      <div class="profile-banner-inner">
        <div class="profile-big-logo" id="profileLogo"></div>
        <div>
          <div class="profile-name" id="profileName"></div>
          <div class="profile-location" id="profileLocation"></div>
        </div>
      </div>
    </div>
    <div class="profile-stats">
      <div class="profile-stat"><strong id="profileStatPrograms">0</strong><span>Active Programs</span></div>
      <div class="profile-stat"><strong id="profileStatTypes">0</strong><span>Program Types</span></div>
      <div class="profile-stat"><strong id="profileStatCountry">—</strong><span>Location</span></div>
    </div>
    <div class="profile-body">
      <div class="profile-about"><h4>About this Institution</h4><p id="profileAbout"></p></div>
      <div id="profileDetails" class="profile-details"></div>
      <div class="profile-programs-header"><h4>Programs at this Institution</h4><span id="profileProgramCount"></span></div>
      <div id="profileProgramsList"></div>
    </div>
  </div>
</div>

<!-- FAQ + CTA -->
<section class="faq-section" id="faq">
  <div class="section-header">
    <div class="section-eyebrow">FAQ</div>
    <h2>Common <em>questions</em></h2>
  </div>
  <div class="faq-list">
    <?php foreach (site_faq('web_faq') as $fi => $faq): ?>
    <details class="faq-item"<?= $fi === 0 ? ' open' : '' ?>><summary><?= $h($faq['q']) ?></summary><p><?= $h($faq['a']) ?></p></details>
    <?php endforeach; ?>
  </div>
  <div class="faq-help">
    <span class="faq-help-ic"><?= ui_icon('mail') ?></span>
    <div>
      <strong>Still have questions?</strong>
      <span>The Office of International Affairs is happy to help.</span>
    </div>
    <div class="faq-help-actions">
      <?php if ($footerEmail !== ''): ?><a class="faq-help-btn" href="mailto:<?= $h($footerEmail) ?>">Email the office</a><?php endif; ?>
      <a class="faq-help-link" href="<?= $officeContact ? '#officeContactTitle' : '#about' ?>">Contact details</a>
    </div>
  </div>
</section>

<section class="cta-band">
  <div class="cta-inner">
    <div>
      <h2><?= $h(site_text('web_cta_title')) ?></h2>
      <p><?= $h($registrationOpen ? site_text('web_cta_text') : registration_closed_message()) ?></p>
      <p style="font-size:.85rem;opacity:.85;margin-top:6px"><?= $h(site_text('web_cta_inbound')) ?></p>
    </div>
    <div class="cta-actions">
      <?php if ($registrationOpen): ?><a href="register.php" class="cta-btn primary">Create Account</a><?php endif; ?>
      <a href="user_login.php" class="cta-btn ghost">Log In</a>
    </div>
  </div>
</section>

<!-- FOOTER (links: Facebook from Role of the Office > Contact; Instagram and handbook from Website & Portal Content) -->
<footer>
  <div class="footer-inner">
    <div class="footer-grid">
      <div class="footer-brand">
        <img src="../asset/img/psu_logo.png" alt="PSU logo" width="64" height="64" style="margin-bottom:14px" onerror="this.remove()">
        <h4>PSU Internationalization</h4>
        <p><?= $h(site_text('web_footer_about')) ?></p>
        <?php if ($officeContact): ?>
        <ul class="footer-contact">
          <?php foreach (['about_contact_address', 'about_contact_email', 'about_contact_phone', 'about_contact_hours'] as $fk):
              if (!isset($officeContact[$fk])) continue; $fc = $officeContact[$fk]; ?>
            <li><?= ui_icon($fc['icon']) ?>
              <?php if ($fk === 'about_contact_email' && $footerEmail !== ''): ?><a href="mailto:<?= $h($footerEmail) ?>"><?= $h($footerEmail) ?></a>
              <?php else: ?><span><?= $h(preg_replace('/\s+/', ' ', $fc['value'])) ?></span><?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
        <?php endif; ?>
      </div>
      <div class="footer-col">
        <h5>Explore</h5>
        <ul>
          <li><a href="#overview">Overview</a></li>
          <li><a href="#about">About Us</a></li>
          <li><a href="#history">History</a></li>
          <li><a href="#photos">Photos</a></li>
          <li><a href="#studentPrograms">Student Programs</a></li>
          <li><a href="#facultyPrograms">Faculty Programs</a></li>
          <li><a href="#nonTeachingPrograms">Non-teaching Programs</a></li>
          <li><a href="#institutionsGrid">Partner Institutions</a></li>
        </ul>
      </div>
      <div class="footer-col">
        <h5>Support</h5>
        <ul>
          <li><a href="<?= $officeContact ? '#officeContactTitle' : '#about' ?>">Contact Us</a></li>
          <li><a href="#how">How it works</a></li>
          <li><a href="#faq">FAQ</a></li>
          <li><a href="#announcements">Announcements</a></li>
          <?php if ($handbookUrl !== ''): ?><li><a href="<?= $h($handbookUrl) ?>" target="_blank" rel="noopener noreferrer">Student Handbook</a></li><?php endif; ?>
        </ul>
      </div>
      <div class="footer-col">
        <h5>Connect</h5>
        <ul>
          <?php if ($facebookUrl !== ''): ?><li><a href="<?= $h($facebookUrl) ?>" target="_blank" rel="noopener noreferrer">Facebook</a></li><?php endif; ?>
          <?php if ($instagramUrl !== ''): ?><li><a href="<?= $h($instagramUrl) ?>" target="_blank" rel="noopener noreferrer">Instagram</a></li><?php endif; ?>
          <?php if ($footerEmail !== ''): ?><li><a href="mailto:<?= $h($footerEmail) ?>">Email the office</a></li><?php endif; ?>
          <li><a href="user_login.php">Log In</a></li>
        </ul>
      </div>
    </div>
    <div class="footer-bottom">
      <p>&copy; <?= date('Y') ?> Pangasinan State University · Office of International Affairs. All rights reserved.</p>
      <?php if ($facebookUrl !== '' || $instagramUrl !== ''): ?>
      <div class="footer-socials">
        <?php if ($facebookUrl !== ''): ?><a href="<?= $h($facebookUrl) ?>" target="_blank" rel="noopener noreferrer" aria-label="Facebook"><?= ui_icon('facebook') ?></a><?php endif; ?>
        <?php if ($instagramUrl !== ''): ?><a href="<?= $h($instagramUrl) ?>" target="_blank" rel="noopener noreferrer" aria-label="Instagram"><?= ui_icon('instagram') ?></a><?php endif; ?>
      </div>
      <?php endif; ?>
    </div>
  </div>
</footer>

<script>
  const J = <?= json_encode([
      'student' => $programsByGroup['student'],
      'faculty' => $programsByGroup['faculty'],
      'non-teaching' => $programsByGroup['non-teaching'],
      'partners' => $partnersForJs,
  ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
  const rawPartners = J.partners;

  // Line icons (no emoji)
  const ICONS = {"cap": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M22 10 12 5 2 10l10 5 10-5z\"/><path d=\"M6 12v5c3 2 9 2 12 0v-5\"/></svg>", "teacher": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M3 4h18\"/><path d=\"M4 4v10h16V4\"/><path d=\"M12 14v4\"/><path d=\"m8 21 4-3 4 3\"/></svg>", "staff": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><rect x=\"3\" y=\"4\" width=\"18\" height=\"16\" rx=\"2\"/><circle cx=\"9\" cy=\"11\" r=\"2.5\"/><path d=\"M5.5 17a4 4 0 0 1 7 0\"/><path d=\"M15 10h3M15 14h3\"/></svg>", "briefcase": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><rect x=\"2\" y=\"7\" width=\"20\" height=\"14\" rx=\"2\"/><path d=\"M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2\"/></svg>", "exchange": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"m17 1 4 4-4 4\"/><path d=\"M3 11V9a4 4 0 0 1 4-4h14\"/><path d=\"m7 23-4-4 4-4\"/><path d=\"M21 13v2a4 4 0 0 1-4 4H3\"/></svg>", "flask": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M9 3h6\"/><path d=\"M10 3v6L4 19a2 2 0 0 0 2 3h12a2 2 0 0 0 2-3l-6-10V3\"/><path d=\"M7 15h10\"/></svg>", "book": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M4 19.5A2.5 2.5 0 0 1 6.5 17H20\"/><path d=\"M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z\"/></svg>", "alert": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M12 3 2 21h20L12 3z\"/><path d=\"M12 10v5M12 18h.01\"/></svg>", "inbox": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M22 12h-6l-2 3h-4l-2-3H2\"/><path d=\"M5.5 5h13L22 12v6a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2v-6z\"/></svg>", "clip": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"m21 11-9 9a5 5 0 0 1-7-7l9-9a3.5 3.5 0 0 1 5 5l-9 9a2 2 0 0 1-3-3l8-8\"/></svg>", "pin": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M12 22s7-7 7-12a7 7 0 0 0-14 0c0 5 7 12 7 12z\"/><circle cx=\"12\" cy=\"10\" r=\"2.5\"/></svg>", "globe": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><circle cx=\"12\" cy=\"12\" r=\"10\"/><path d=\"M2 12h20\"/><path d=\"M12 2a15 15 0 0 1 0 20 15 15 0 0 1 0-20\"/></svg>", "file": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z\"/><path d=\"M14 2v6h6M8 13h8M8 17h8\"/></svg>", "calendar": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><rect x=\"3\" y=\"4\" width=\"18\" height=\"18\" rx=\"2\"/><path d=\"M16 2v4M8 2v4M3 10h18\"/></svg>", "search": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><circle cx=\"11\" cy=\"11\" r=\"7\"/><path d=\"m21 21-4.3-4.3\"/></svg>", "building": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M3 21h18M5 21V10M19 21V10M9 21v-7M15 21v-7\"/><path d=\"M2 10 12 4l10 6z\"/></svg>", "users": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><circle cx=\"9\" cy=\"8\" r=\"4\"/><path d=\"M2 21v-1a6 6 0 0 1 12 0v1\"/><path d=\"M16 4a4 4 0 0 1 0 8\"/><path d=\"M22 21v-1a6 6 0 0 0-4-5.6\"/></svg>", "clock": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><circle cx=\"12\" cy=\"13\" r=\"8\"/><path d=\"M12 9v4l2.5 2\"/><path d=\"M9 2h6\"/></svg>", "clipboard": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><rect x=\"8\" y=\"2\" width=\"8\" height=\"4\" rx=\"1\"/><path d=\"M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2\"/><path d=\"M9 12h6M9 16h6\"/></svg>"};
  const ic = (name) => ICONS[name] || '';

  // Program types are admin-defined categories; pick an icon/colour by keyword
  const TYPE_STYLE = [
    [/exchange|mobility/i, ic('exchange'), 'exchange'],
    [/intern|immersion|practicum|ojt/i, ic('briefcase'), 'internship'],
    [/research|conference|publication/i, ic('flask'), 'research'],
    [/train|seminar|workshop|course|development/i, ic('book'), 'training'],
  ];
  function typeStyle(types) {
    for (const t of types) for (const [re, emoji, cls] of TYPE_STYLE) if (re.test(t)) return { emoji, cls };
    return { emoji: ic('cap'), cls: '' };
  }

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  }
  // 'YYYY-MM-DD' as a local date (new Date('YYYY-MM-DD') would be UTC)
  function parseDate(s) {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(s || '');
    return m ? new Date(+m[1], +m[2] - 1, +m[3]) : null;
  }
  function formatDate(dateStr) {
    const d = parseDate(dateStr);
    return d ? d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }) : '';
  }
  function dateRange(a, b) {
    const x = formatDate(a), y = formatDate(b);
    return x && y ? `${x} – ${y}` : (x ? 'From ' + x : (y ? 'Until ' + y : ''));
  }
  // Bucket for the Duration filter (the label shown is the exact duration)
  function durationBucket(start, end) {
    const s = parseDate(start), e = parseDate(end);
    if (!s || !e || e < s) return '';
    const days = (e - s) / 86400000 + 1;
    if (days < 28) return 'Under 1 month';
    const months = days / 30.4;
    if (months >= 10) return '1 academic year';
    if (months > 6) return '1 semester';
    if (months > 3) return '4 – 6 months';
    return '1 – 3 months';
  }
  function isUrgent(endDate) {
    const d = parseDate(endDate);
    if (!d) return false;
    const days = (d - new Date()) / 86400000;
    return days >= -1 && days <= 14;
  }
  function initials(name) {
    return name.split(' ').filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase();
  }
  function capitalize(s) { return s ? s.charAt(0).toUpperCase() + s.slice(1) : ''; }

  const GROUP_LABEL = { student: 'Students', faculty: 'Faculty', 'non-teaching': 'Non-teaching personnel' };
  function availabilityLabel(p) {
    const today = new Date(); today.setHours(0, 0, 0, 0);
    const st = parseDate(p.apply_start), en = parseDate(p.apply_end);
    if (st && st > today) return 'Opens ' + formatDate(p.apply_start);
    if (en) return 'Open until ' + formatDate(p.apply_end);
    return 'Open for applications';
  }

  function normalizeProgram(p, audience) {
    const types = (p.types || []).filter(Boolean);
    const style = typeStyle(types);
    // Deadline = application deadline when set, otherwise program end date
    const deadlineRaw = p.apply_end || p.end_date || '';
    const groups = (p.groups && p.groups.length) ? p.groups : [audience];
    return {
      id: p.id,
      title: p.title,
      types: types,
      typeLabel: types.join(', '),
      typeClass: style.cls,
      nature: p.nature || '',
      desc: p.description || '',
      institution: p.institution || 'Partner Institution',
      country: p.country || '',
      startDate: p.start_date,
      endDate: p.end_date,
      deadlineRaw: deadlineRaw,
      deadline: formatDate(deadlineRaw),
      applyPeriod: dateRange(p.apply_start, p.apply_end),
      duration: p.duration || '',
      durationBucket: durationBucket(p.start_date, p.end_date),
      groups: groups,
      eligible: groups.map(g => GROUP_LABEL[g] || capitalize(g)).join(', '),
      multiGroup: groups.length > 1,
      requirements: (p.requirements && p.requirements[audience]) || [],
      availability: availabilityLabel(p),
      emoji: style.emoji,
      urgent: isUrgent(deadlineRaw),
      audience: audience
    };
  }

  const studentPrograms = J.student.map(p => normalizeProgram(p, 'student'));
  const facultyPrograms = J.faculty.map(p => normalizeProgram(p, 'faculty'));
  const nonTeachingPrograms = J['non-teaching'].map(p => normalizeProgram(p, 'non-teaching'));
  const COUNTRY_FILTER = { student: 'countryFilterStudent', faculty: 'countryFilterFaculty', 'non-teaching': 'countryFilterNonTeaching' };
  const AUD_LABEL = { student: 'Student', faculty: 'Faculty', 'non-teaching': 'Non-teaching' };

  // Institutions: every partner from the database, with their programs attached
  const institutions = {};
  rawPartners.forEach(pt => {
    institutions[pt.name] = { ...pt, country: pt.country || '—', programs: [], types: new Set() };
  });
  [...studentPrograms, ...facultyPrograms, ...nonTeachingPrograms].forEach(p => {
    if (!institutions[p.institution]) {
      institutions[p.institution] = { name: p.institution, country: p.country, logo: '', website: '', programs: [], types: new Set() };
    }
    const inst = institutions[p.institution];
    if (inst.country === '—') inst.country = p.country;
    const dup = inst.programs.find(x => x.id === p.id);
    if (dup) { dup.audiences.add(p.audience); return; }
    p.audiences = new Set([p.audience]);
    inst.programs.push(p);
    p.types.forEach(t => inst.types.add(t));
  });
  const institutionList = Object.values(institutions);

  const PER_PAGE = 4;
  const state = {
    student: { all: studentPrograms, filtered: [...studentPrograms], page: 1, listContainer: 'studentProgramListContainer', paginationBar: 'studentPaginationBar', resultCount: 'resultCountStudent', sortSelect: 'sortSelectStudent' },
    faculty: { all: facultyPrograms, filtered: [...facultyPrograms], page: 1, listContainer: 'facultyProgramListContainer', paginationBar: 'facultyPaginationBar', resultCount: 'resultCountFaculty', sortSelect: 'sortSelectFaculty' },
    'non-teaching': { all: nonTeachingPrograms, filtered: [...nonTeachingPrograms], page: 1, listContainer: 'nonTeachingProgramListContainer', paginationBar: 'nonTeachingPaginationBar', resultCount: 'resultCountNonTeaching', sortSelect: 'sortSelectNonTeaching' }
  };

  /* ---------- Partner institutions (logo-only, link out) ---------- */
  function renderInstitutions() {
    const grid = document.getElementById('institutionsGridContainer');
    if (!grid) return;
    grid.innerHTML = '';
    if (!institutionList.length) {
      grid.innerHTML = '<div class="programs-empty" style="grid-column:1/-1"><p>Partner institutions will appear here.</p></div>';
      return;
    }
    // Moving logo strip when there are enough partners (and the visitor allows motion)
    const marquee = institutionList.length >= 4 && !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    let target = grid;
    if (marquee) {
      grid.classList.add('is-marquee');
      target = document.createElement('div');
      target.className = 'inst-track';
      target.style.setProperty('--inst-dur', Math.max(24, institutionList.length * 6) + 's');
      grid.appendChild(target);
    }
    const list = marquee ? institutionList.concat(institutionList) : institutionList;
    list.forEach((inst, idx) => {
      const isCopy = marquee && idx >= institutionList.length; // second copy only fills the loop
      // Logo only: the name shows on hover. With a website the logo links to it, otherwise it opens the partner profile.
      const card = document.createElement('div');
      card.className = 'institution-card is-logo-only';
      const logoLink = document.createElement(inst.website ? 'a' : 'button');
      logoLink.className = 'institution-logo-link';
      logoLink.title = inst.name + (inst.country && inst.country !== '—' ? ' · ' + inst.country : '');
      logoLink.setAttribute('aria-label', inst.name + (inst.website ? ' (opens the partner website)' : ' (view profile)'));
      if (inst.website) { logoLink.href = inst.website; logoLink.target = '_blank'; logoLink.rel = 'noopener noreferrer'; }
      else { logoLink.type = 'button'; logoLink.onclick = () => openProfile(inst.name); }
      const logo = document.createElement('div');
      logo.className = 'institution-logo-lg';
      if (inst.logo) {
        const img = document.createElement('img');
        img.src = '../' + inst.logo.replace(/^\/+/, '');
        img.alt = inst.name;
        img.onerror = () => { logo.textContent = initials(inst.name); };
        logo.appendChild(img);
      } else logo.textContent = initials(inst.name);
      logoLink.appendChild(logo);
      const caption = document.createElement('span');
      caption.className = 'institution-caption';
      caption.textContent = inst.name;
      logoLink.appendChild(caption);
      card.append(logoLink);
      if (isCopy) { card.setAttribute('aria-hidden', 'true'); logoLink.tabIndex = -1; }
      target.appendChild(card);
    });
  }

  function openProfile(name) {
    const inst = institutions[name];
    if (!inst) return;
    const logoEl = document.getElementById('profileLogo');
    logoEl.textContent = '';
    if (inst.logo) {
      const img = document.createElement('img');
      img.src = '../' + inst.logo.replace(/^\/+/, '');
      img.alt = inst.name;
      img.onerror = () => { logoEl.textContent = initials(inst.name); };
      logoEl.appendChild(img);
    } else logoEl.textContent = initials(inst.name);

    document.getElementById('profileName').textContent = inst.name;
    document.getElementById('profileLocation').innerHTML = ic('pin') + ' ' + esc(inst.country);
    document.getElementById('profileStatPrograms').textContent = inst.programs.length;
    document.getElementById('profileStatTypes').textContent = inst.types.size;
    document.getElementById('profileStatCountry').textContent = inst.country;

    const sc = inst.programs.filter(p => p.audiences.has('student')).length;
    const fc = inst.programs.filter(p => p.audiences.has('faculty')).length;
    const nc = inst.programs.filter(p => p.audiences.has('non-teaching')).length;
    document.getElementById('profileAbout').textContent =
      `${inst.name} is a partner institution of Pangasinan State University` + (inst.country !== '—' ? ` located in ${inst.country}` : '') + `. ` +
      `Through this partnership, PSU offers ${sc} student program${sc !== 1 ? 's' : ''}, ${fc} faculty program${fc !== 1 ? 's' : ''} and ${nc} non-teaching program${nc !== 1 ? 's' : ''} with this institution.`;
    document.getElementById('profileProgramCount').textContent = `${inst.programs.length} program${inst.programs.length !== 1 ? 's' : ''} available`;

    if (inst.description) document.getElementById('profileAbout').textContent = inst.description;
    const det = document.getElementById('profileDetails');
    const rows = [
      ['Tagline', inst.tagline],
      ['Country', inst.country !== '—' ? inst.country : ''],
      ['Full address', inst.address],
      ['Contact person', inst.contact],
      ['Areas of collaboration', (inst.areas || []).join(', ')],
      ['What the institution offers', inst.offerings],
    ].filter(x => x[1]);
    let html = rows.length ? '<div class="modal-meta">' + rows.map(([k, v]) => `<div class="meta-item"><div class="label">${esc(k)}</div><div class="value is-text">${esc(v)}</div></div>`).join('') + '</div>' : '';
    const links = [];
    if (inst.website) links.push(`<a href="${esc(inst.website)}" target="_blank" rel="noopener noreferrer" class="profile-link is-primary">${ic('globe')} Visit website ↗</a>`);
    if (inst.brochure) links.push(`<a href="../${esc(inst.brochure)}" target="_blank" rel="noopener noreferrer" class="profile-link">${ic('file')} Download brochure</a>`);
    if (links.length) html += `<div class="profile-links">${links.join('')}</div>`;
    if (inst.photos && inst.photos.length) html += '<div class="profile-photos">' + inst.photos.map(p => `<a href="../${esc(p)}" target="_blank" rel="noopener noreferrer"><img src="../${esc(p)}" alt="${esc(inst.name)} photo" loading="lazy" onerror="this.parentNode.remove()"></a>`).join('') + '</div>';
    det.innerHTML = html;

    const list = document.getElementById('profileProgramsList');
    list.innerHTML = '';
    inst.programs.forEach(p => {
      const item = document.createElement('div');
      item.className = 'profile-program-item';
      item.tabIndex = 0;
      item.setAttribute('role', 'button');
      item.onclick = () => { closeProfileDirect(); openModal(p); };
      item.onkeydown = e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); item.onclick(); } };
      const aud = [...p.audiences].map(a => AUD_LABEL[a]).join(' + ');
      item.innerHTML = `
        <div class="profile-program-emoji">${p.emoji}</div>
        <div>
          <div class="profile-program-title">${esc(p.title)}</div>
          <div class="profile-program-meta">${[aud, esc(p.typeLabel), p.duration ? ic('clock') + ' ' + esc(p.duration) : '', p.deadline ? 'Deadline: ' + esc(p.deadline) : ''].filter(Boolean).join(' · ')}</div>
        </div>`;
      list.appendChild(item);
    });
    document.getElementById('profileOverlay').classList.add('open');
    document.body.style.overflow = 'hidden';
  }
  function closeProfile(e) { if (e.target === document.getElementById('profileOverlay')) closeProfileDirect(); }
  function closeProfileDirect() {
    document.getElementById('profileOverlay').classList.remove('open');
    if (!document.getElementById('modalOverlay').classList.contains('open')) document.body.style.overflow = '';
  }

  /* ---------- Program listings ---------- */
  function renderPrograms(audience, page) {
    const s = state[audience];
    s.page = page || 1;
    const total = s.filtered.length;
    const totalPages = Math.max(1, Math.ceil(total / PER_PAGE));
    const start = (s.page - 1) * PER_PAGE;
    const container = document.getElementById(s.listContainer);
    if (!container) return;
    container.innerHTML = '';

    if (total === 0) {
      const noneAtAll = s.all.length === 0;
      container.innerHTML = noneAtAll
        ? `<div class="programs-empty"><span class="empty-emoji" aria-hidden="true">${ic('calendar')}</span><h3>No open programs right now</h3><p>There are no programs open to ${esc(GROUP_LABEL[audience].toLowerCase())} at the moment. New calls are posted under Announcements.</p></div>`
        : `<div class="programs-empty"><span class="empty-emoji" aria-hidden="true">${ic('search')}</span><h3>No programs match your filters</h3><p>Try a different search or clear the filters.</p><button type="button" class="empty-clear">Clear filters</button></div>`;
      const clr = container.querySelector('.empty-clear');
      if (clr) clr.onclick = () => clearFilters(audience);
      renderPagination(audience, 0, 1);
      document.getElementById(s.resultCount).textContent = noneAtAll ? 'No open programs' : 'No programs found';
      return;
    }

    s.filtered.slice(start, start + PER_PAGE).forEach(p => {
      const desc = p.desc.length > 130 ? p.desc.substring(0, 130) + '...' : p.desc;
      const isFaculty = p.audience === 'faculty';
      const card = document.createElement('div');
      card.className = 'program-card';
      card.tabIndex = 0;
      card.setAttribute('role', 'button');
      card.setAttribute('aria-label', `${p.title}, ${p.institution}. Open details`);
      card.onclick = () => openModal(p);
      card.onkeydown = e => { if (e.target === card && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); openModal(p); } };
      card.innerHTML = `
        <div class="card-logo${isFaculty ? ' faculty' : ''}">${p.emoji}</div>
        <div class="card-body">
          <div class="card-top">
            <div>
              <div class="card-title">${esc(p.title)}</div>
              <a class="card-institution" data-inst="${esc(p.institution)}">${ic('building')} ${esc(p.institution)}${p.country ? ' · ' + esc(p.country) : ''}</a>
            </div>
          </div>
          ${desc ? `<div class="card-desc">${esc(desc)}</div>` : ''}
          <div class="card-tags">
            ${p.types.map((t, i) => `<span class="tag${i === 0 && p.typeClass ? ' type-' + p.typeClass : ''}">${esc(t)}</span>`).join('')}
            ${p.duration ? `<span class="tag">${ic('clock')} ${esc(p.duration)}</span>` : ''}
            <span class="tag"${p.multiGroup ? ' style="font-weight:700"' : ''}>${ic('users')} ${p.multiGroup ? 'Open to: ' : ''}${esc(p.eligible)}</span>
            ${p.availability.startsWith('Opens') ? `<span class="tag">${ic('calendar')} ${esc(p.availability)}</span>` : ''}
          </div>
          <div class="card-foot">
            <div class="card-foot-info">
              ${p.deadline ? `<span class="card-deadline${p.urgent ? ' urgent' : ''}">${ic('calendar')} Apply by ${esc(p.deadline)}</span>` : ''}
              <span class="card-reqs">${ic('clipboard')} ${p.requirements.length ? p.requirements.length + ' requirement' + (p.requirements.length !== 1 ? 's' : '') : 'Requirements to follow'}</span>
            </div>
            <span class="card-cta">View details</span>
          </div>
        </div>`;
      const instLink = card.querySelector('.card-institution');
      instLink.tabIndex = 0;
      instLink.setAttribute('role', 'link');
      instLink.onclick = ev => { ev.stopPropagation(); openProfile(p.institution); };
      instLink.onkeydown = ev => { if (ev.key === 'Enter') { ev.preventDefault(); ev.stopPropagation(); openProfile(p.institution); } };
      container.appendChild(card);
    });

    document.getElementById(s.resultCount).textContent = `Showing ${start + 1}–${Math.min(start + PER_PAGE, total)} of ${total} programs`;
    renderPagination(audience, totalPages, s.page);
  }

  function renderPagination(audience, totalPages, active) {
    const pg = document.getElementById(state[audience].paginationBar);
    if (!pg) return;
    pg.innerHTML = '';
    if (totalPages <= 1) return;
    const btn = (label, page, disabled, isActive) => {
      const b = document.createElement('button');
      b.className = 'page-btn' + (isActive ? ' active' : '');
      b.textContent = label;
      b.disabled = disabled;
      if (!disabled && !isActive) b.onclick = () => renderPrograms(audience, page);
      return b;
    };
    pg.appendChild(btn('‹', active - 1, active === 1, false));
    let pages = [];
    if (totalPages <= 7) pages = Array.from({ length: totalPages }, (_, i) => i + 1);
    else {
      pages = [1];
      if (active > 3) pages.push('…');
      for (let i = Math.max(2, active - 1); i <= Math.min(totalPages - 1, active + 1); i++) pages.push(i);
      if (active < totalPages - 2) pages.push('…');
      pages.push(totalPages);
    }
    pages.forEach(p => {
      if (p === '…') {
        const sp = document.createElement('span');
        sp.textContent = '…';
        sp.style.cssText = 'padding:0 8px;color:var(--text-light);line-height:40px;';
        pg.appendChild(sp);
      } else pg.appendChild(btn(p, p, false, p === active));
    });
    pg.appendChild(btn('›', active + 1, active === totalPages, false));
  }

  /* ---------- Program modal: who it's for, dates, nature ---------- */
  let activeProgramForModal = null;
  function openModal(p) {
    activeProgramForModal = p;
    const isFaculty = p.audience === 'faculty';
    const logoEl = document.getElementById('modalLogo');
    logoEl.innerHTML = p.emoji;
    logoEl.className = 'modal-logo' + (isFaculty ? ' faculty' : '');
    document.getElementById('modalTitle').textContent = p.title;
    document.getElementById('modalInstitution').innerHTML = `${ic('building')} ${esc(p.institution)}${p.country ? ' · ' + esc(p.country) : ''} ↗`;
    document.getElementById('modalTags').innerHTML =
      p.types.map((t, i) => `<span class="tag${i === 0 && p.typeClass ? ' type-' + p.typeClass : ''}">${esc(t)}</span>`).join('') +
      (p.duration ? `<span class="tag">${ic('clock')} ${esc(p.duration)}</span>` : '') +
      `<span class="tag">${ic('users')} ${esc(p.eligible)}</span>`;
    document.getElementById('modalDesc').textContent = p.desc || 'No description has been posted for this program yet.';
    // Only the details the administrator supplied
    const others = p.groups.filter(g => g !== p.audience).map(g => GROUP_LABEL[g]);
    const meta = [
      ['Eligible participants', p.eligible + (others.length ? ` (also listed under ${others.join(' and ')} programs)` : '')],
      ['Type of activity', p.typeLabel],
      ['Nature of program', p.nature],
      ['Partner institution', p.institution],
      ['Country', p.country],
      ['Program dates', dateRange(p.startDate, p.endDate)],
      ['Duration', p.duration],
      ['Application period', p.applyPeriod],
      ['Application availability', p.availability],
    ].filter(x => x[1]);
    document.getElementById('modalMeta').innerHTML = meta.map(([k, v]) =>
      `<div class="meta-item"><div class="label">${esc(k)}</div><div class="value">${esc(v)}</div></div>`).join('');
    document.getElementById('modalReqs').innerHTML = p.requirements.length
      ? p.requirements.map(r => `<li>${esc(r.name)}${r.required ? '' : ' <small style="color:var(--text-light)">(optional)</small>'}</li>`).join('')
      : '<li>The International Affairs office has not posted requirements for this program yet. They will appear in your portal.</li>';
    const applyLink = document.getElementById('applyLink'); // absent while registration is closed
    if (applyLink) applyLink.href = 'register.php?program_id=' + encodeURIComponent(p.id) + '&account_type=' + p.audience;
    document.getElementById('modalOverlay').classList.add('open');
    document.body.style.overflow = 'hidden';
  }
  function openInstitutionFromModal(e) {
    e.preventDefault();
    if (!activeProgramForModal) return;
    const n = activeProgramForModal.institution;
    closeModalDirect();
    openProfile(n);
  }
  function closeModal(e) { if (e.target === document.getElementById('modalOverlay')) closeModalDirect(); }
  function closeModalDirect() {
    document.getElementById('modalOverlay').classList.remove('open');
    if (!document.getElementById('profileOverlay').classList.contains('open')) document.body.style.overflow = '';
  }

  /* ---------- Search, filters, sort ---------- */
  function applySearchToAudience(audience) {
    const s = state[audience];
    const q = document.getElementById('searchInput').value.toLowerCase().trim();
    const globalType = document.getElementById('typeFilter').value;
    const checked = f => [...document.querySelectorAll(`input[type=checkbox][data-filter="${f}"][data-audience="${audience}"]:checked`)].map(c => c.value);
    const checkedTypes = checked('type');
    const checkedDurations = checked('duration');
    const countryEl = document.getElementById(COUNTRY_FILTER[audience]);
    const countryVal = countryEl ? countryEl.value : '';

    s.filtered = s.all.filter(p =>
      (!q || [p.title, p.country, p.institution, p.typeLabel, p.nature].some(v => (v || '').toLowerCase().includes(q))) &&
      (!globalType || p.types.includes(globalType)) &&
      (!checkedTypes.length || checkedTypes.some(t => p.types.includes(t))) &&
      (!checkedDurations.length || checkedDurations.includes(p.durationBucket)) &&
      (!countryVal || p.country === countryVal)
    );
    renderPrograms(audience, 1);
  }
  function applySearch() { applySearchToAudience('student'); applySearchToAudience('faculty'); applySearchToAudience('non-teaching'); }
  function filterCards(audience) { applySearchToAudience(audience); }
  function clearFilters(audience) {
    document.querySelectorAll(`input[type=checkbox][data-audience="${audience}"]`).forEach(cb => cb.checked = false);
    const countryEl = document.getElementById(COUNTRY_FILTER[audience]);
    if (countryEl) countryEl.value = '';
    document.getElementById('searchInput').value = '';
    document.getElementById('typeFilter').value = '';
    applySearch();
  }
  function bindSort(audience) {
    const s = state[audience];
    const el = document.getElementById(s.sortSelect);
    if (!el) return;
    el.addEventListener('change', function () {
      const far = new Date(8640000000000000);
      const sorted = [...s.filtered];
      if (this.value === 'az') sorted.sort((a, b) => a.title.localeCompare(b.title));
      else sorted.sort((a, b) => (a.deadlineRaw ? new Date(a.deadlineRaw) : far) - (b.deadlineRaw ? new Date(b.deadlineRaw) : far));
      s.filtered = sorted;
      renderPrograms(audience, 1);
    });
  }

  /* ---------- Nav: shrink on scroll, mobile toggle, scroll-spy highlight ---------- */
  (function () {
    const wrap = document.getElementById('navWrapper');
    window.addEventListener('scroll', () => wrap.classList.toggle('scrolled', window.scrollY > 40), { passive: true });

    const links = document.getElementById('navLinks');
    document.getElementById('navToggle').addEventListener('click', () => links.classList.toggle('open'));
    links.addEventListener('click', e => { if (e.target.closest('a')) links.classList.remove('open'); });

    const ids = ['overview', 'about', 'history', 'photos', 'announcements', 'programs', 'studentPrograms', 'facultyPrograms', 'nonTeachingPrograms', 'institutionsGrid'];
    const sections = ids.map(id => document.getElementById(id)).filter(Boolean);
    const groupOf = id => (id === 'studentPrograms' || id === 'facultyPrograms' || id === 'nonTeachingPrograms') ? 'programs'
                        : (id === 'history' || id === 'photos') ? 'about'
                        : id;
    function setActive(id) {
      document.querySelectorAll('[data-spy]').forEach(a => a.classList.remove('active'));
      document.querySelectorAll(`[data-spy="${id}"], [data-spy="${groupOf(id)}"]`).forEach(a => a.classList.add('active'));
    }
    if ('IntersectionObserver' in window) {
      const io = new IntersectionObserver(entries => {
        entries.forEach(e => { if (e.isIntersecting) setActive(e.target.id); });
      }, { rootMargin: '-40% 0px -55% 0px' });
      sections.forEach(s => io.observe(s));
    }
    setActive('overview');
  })();

  document.getElementById('searchInput').addEventListener('keydown', e => { if (e.key === 'Enter') applySearch(); });
  document.getElementById('typeFilter').addEventListener('change', applySearch);
  document.addEventListener('keydown', e => { if (e.key === 'Escape') { closeModalDirect(); closeProfileDirect(); } });

  document.querySelectorAll('.announce-more').forEach(btn => {
    btn.addEventListener('click', () => {
      const text = document.getElementById(btn.getAttribute('aria-controls'));
      const open = text.classList.toggle('is-open');
      btn.setAttribute('aria-expanded', String(open));
      btn.textContent = open ? 'Show less' : 'Read more';
    });
  });

  renderInstitutions();
  renderPrograms('student', 1);
  renderPrograms('faculty', 1);
  renderPrograms('non-teaching', 1);
  bindSort('student');
  bindSort('faculty');
  bindSort('non-teaching');

  /* ---------- Program tabs: Students / Faculty / Non-teaching ---------- */
  (function () {
    const tabBar = document.querySelector('.audience-tabs');
    if (!tabBar) return;
    const tabs = [...tabBar.querySelectorAll('.audience-tab')];
    const panelIds = tabs.map(t => t.getAttribute('aria-controls'));
    tabBar.hidden = false;

    function show(id, focus) {
      if (!panelIds.includes(id)) return;
      tabs.forEach(t => {
        const on = t.getAttribute('aria-controls') === id;
        t.setAttribute('aria-selected', on ? 'true' : 'false');
        t.tabIndex = on ? 0 : -1;
        if (on && focus) t.focus();
      });
      panelIds.forEach(pid => { const el = document.getElementById(pid); if (el) el.hidden = pid !== id; });
    }
    tabs.forEach((t, i) => {
      t.addEventListener('click', () => show(t.getAttribute('aria-controls')));
      t.addEventListener('keydown', e => {
        const step = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
        if (!step) return;
        e.preventDefault();
        show(tabs[(i + step + tabs.length) % tabs.length].getAttribute('aria-controls'), true);
      });
    });

    // Links to #studentPrograms, #facultyPrograms or #nonTeachingPrograms (nav, footer, chips) open that tab first
    document.addEventListener('click', e => {
      const a = e.target.closest('a[href^="#"]');
      if (a && panelIds.includes(a.getAttribute('href').slice(1))) show(a.getAttribute('href').slice(1));
    }, true);
    window.addEventListener('hashchange', () => show(location.hash.slice(1)));

    // Tab counts follow the search box; if the open tab has no matches, move to one that does
    const baseRender = renderPrograms;
    renderPrograms = function (audience, page) {
      baseRender(audience, page);
      const badge = tabBar.querySelector(`[data-count-for="${audience}"]`);
      if (badge) badge.textContent = state[audience].filtered.length;
    };
    const baseSearch = applySearch;
    applySearch = function () {
      baseSearch();
      const open = tabs.find(t => t.getAttribute('aria-selected') === 'true');
      const openAud = open && open.dataset.audience;
      if (openAud && !state[openAud].filtered.length) {
        const other = tabs.find(t => state[t.dataset.audience].filtered.length);
        if (other) show(other.getAttribute('aria-controls'));
      }
    };

    show(panelIds.includes(location.hash.slice(1)) ? location.hash.slice(1) : panelIds[0]);
  })();
</script>
<script src="../asset/js/website.js"></script>
<script>
  /* ---------- Interactive touches (counting numbers, quick search, parallax, tilt, ripples, progress) ---------- */
  (function () {
    const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const finePointer = window.matchMedia('(hover: hover) and (pointer: fine)').matches;

    // 1. Banner numbers count up
    document.querySelectorAll('#overview .stat-value').forEach(el => {
      const end = parseInt(el.textContent, 10);
      if (!end || reduce) return;
      const start = performance.now(), dur = 1200;
      el.textContent = '0';
      (function tick(now) {
        const t = Math.min(1, (now - start) / dur);
        el.textContent = Math.round(end * (1 - Math.pow(1 - t, 3)));
        if (t < 1) requestAnimationFrame(tick);
      })(start);
    });

    // 2. Quick-search chips fill the search box and search
    document.querySelectorAll('.quick-chip').forEach(btn => btn.addEventListener('click', () => {
      const input = document.getElementById('searchInput');
      const already = btn.classList.contains('is-on');
      document.querySelectorAll('.quick-chip').forEach(b => b.classList.remove('is-on'));
      input.value = already ? '' : btn.dataset.q;
      if (!already) btn.classList.add('is-on');
      applySearch();
      if (!already) { const p = document.getElementById('programs'); if (p) p.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth' }); }
    }));

    // 3. Reading progress bar under the menu
    const nav = document.getElementById('navWrapper');
    if (nav) {
      const bar = document.createElement('div');
      bar.className = 'psu-progress';
      nav.appendChild(bar);
      const upd = () => {
        const h = document.documentElement.scrollHeight - innerHeight;
        bar.style.transform = 'scaleX(' + (h > 0 ? Math.min(1, scrollY / h) : 0) + ')';
      };
      addEventListener('scroll', upd, { passive: true }); addEventListener('resize', upd); upd();
    }

    // 4. Banner: light follows the mouse, rings shift a little
    const hero = document.getElementById('overview');
    if (hero && finePointer && !reduce) {
      const spot = document.createElement('div');
      spot.className = 'hero-spot';
      hero.prepend(spot);
      hero.addEventListener('pointermove', e => {
        const r = hero.getBoundingClientRect();
        const x = (e.clientX - r.left) / r.width, y = (e.clientY - r.top) / r.height;
        hero.style.setProperty('--sx', (x * 100) + '%');
        hero.style.setProperty('--sy', (y * 100) + '%');
        hero.style.setProperty('--mx', (x - .5).toFixed(3));
        hero.style.setProperty('--my', (y - .5).toFixed(3));
        hero.classList.add('is-pointer');
      });
      hero.addEventListener('pointerleave', () => hero.classList.remove('is-pointer'));
    }

    // 5. Cards tilt toward the mouse, with a glare
    if (finePointer && !reduce) {
      const SEL = '.program-card, .institution-card, .about-grid .about-card, .office-person';
      document.addEventListener('pointermove', e => {
        const card = e.target.closest(SEL);
        document.querySelectorAll('.is-tilting').forEach(c => { if (c !== card) resetTilt(c); });
        if (!card) return;
        const r = card.getBoundingClientRect();
        const x = (e.clientX - r.left) / r.width, y = (e.clientY - r.top) / r.height;
        const max = card.classList.contains('program-card') || card.classList.contains('about-card') ? 4 : 9;
        card.classList.add('is-tilting');
        card.style.transform = `perspective(900px) rotateX(${((.5 - y) * max).toFixed(2)}deg) rotateY(${((x - .5) * max).toFixed(2)}deg) translateY(-4px)`;
        card.style.setProperty('--gx', (x * 100) + '%');
        card.style.setProperty('--gy', (y * 100) + '%');
        if (!card.querySelector(':scope > .tilt-glare')) {
          const g = document.createElement('span'); g.className = 'tilt-glare'; g.setAttribute('aria-hidden', 'true'); card.appendChild(g);
        }
      }, { passive: true });
      function resetTilt(c) { c.classList.remove('is-tilting'); c.style.transform = ''; }
      document.addEventListener('pointerleave', () => document.querySelectorAll('.is-tilting').forEach(resetTilt));
    }

    // 6. Click ripples
    if (!reduce) {
      document.addEventListener('pointerdown', e => {
        const b = e.target.closest('.btn-solid, .btn-outline, .search-btn, .cta-btn, .card-cta, .audience-tab, .apply-btn, .quick-chip, .page-btn, .clear-btn');
        if (!b) return;
        const r = b.getBoundingClientRect(), size = Math.max(r.width, r.height) * 2;
        const s = document.createElement('span');
        s.className = 'psu-ripple';
        s.style.cssText = `width:${size}px;height:${size}px;left:${e.clientX - r.left - size / 2}px;top:${e.clientY - r.top - size / 2}px`;
        b.appendChild(s);
        setTimeout(() => s.remove(), 650);
      });
    }

    // 7. Program cards pop in one by one after every filter, search, sort or page change
    if (!reduce && typeof renderPrograms === 'function') {
      const base = renderPrograms;
      renderPrograms = function (audience, page) {
        base(audience, page);
        const box = document.getElementById(state[audience].listContainer);
        if (box) box.querySelectorAll('.program-card').forEach((c, i) => {
          c.classList.remove('pop-in'); void c.offsetWidth;
          c.style.animationDelay = (i * 70) + 'ms';
          c.classList.add('pop-in');
        });
      };
    }
  })();
</script>
<script>
  /* The "I am a..." audience buttons are built by website.js. Swap any emoji
     in them for the matching line icon (graduation cap / board / ID badge). */
  (function () {
    const EMOJI = /[\u{1F300}-\u{1FAFF}\u{2300}-\u{23FF}\u{2600}-\u{27BF}\u{2B00}-\u{2BFF}\u{FE0F}\u{200D}]/gu;
    function iconFor(chip) {
      const t = (chip.dataset.audience || chip.getAttribute('href') || chip.textContent || '').toLowerCase();
      if (/non.?teach|staff|personnel/.test(t)) return 'staff';
      if (/faculty|teacher/.test(t)) return 'teacher';
      return 'cap';
    }
    function fixChip(chip) {
      if (chip.dataset.icon === '1') return;
      // drop elements that hold only an emoji, and strip emoji from text
      chip.querySelectorAll('*').forEach(el => {
        if (!el.children.length && el.textContent.trim() && el.textContent.replace(EMOJI, '').trim() === '') el.remove();
      });
      const walker = document.createTreeWalker(chip, NodeFilter.SHOW_TEXT);
      const texts = []; while (walker.nextNode()) texts.push(walker.currentNode);
      texts.forEach(n => { if (EMOJI.test(n.nodeValue)) n.nodeValue = n.nodeValue.replace(EMOJI, '').replace(/^\s+/, ''); EMOJI.lastIndex = 0; });
      chip.insertAdjacentHTML('afterbegin', ic(iconFor(chip)));
      chip.dataset.icon = '1';
    }
    function run() { document.querySelectorAll('.audience-chip').forEach(fixChip); }
    run();
    document.addEventListener('DOMContentLoaded', run);
    new MutationObserver(run).observe(document.body, { childList: true, subtree: true });
  })();
</script>
</body>
</html>