<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/program_info.php';
require_once __DIR__ . '/../config/brand.php';
require_once __DIR__ . '/../config/site_content_data.php'; // Admin > Website & Portal Content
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

/** Same text, but lines typed with a bullet become a real list. */
$aboutRich = static function (string $key) use ($about, $aboutText): string {
    if ($about[$key] === '') return '<p>' . $aboutText($key) . '</p>';
    $html = '';
    $inList = false;
    foreach (preg_split('/\R/', $about[$key]) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $isPoint = (bool)preg_match('/^(?:•|-|\*)\s*(.+)$/u', $line, $m);
        if ($isPoint !== $inList) { $html .= $isPoint ? '<ul class="about-points">' : '</ul>'; $inList = $isPoint; }
        $text = htmlspecialchars($isPoint ? $m[1] : $line, ENT_QUOTES, 'UTF-8');
        $html .= $isPoint ? "<li>$text</li>" : "<p>$text</p>";
    }
    return $html . ($inList ? '</ul>' : '');
};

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
<link rel="stylesheet" href="../asset/css/shared/font.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/shared/font.css') ?>">
<link rel="stylesheet" href="../asset/css/public/psu_lion.css">
<link rel="stylesheet" href="../asset/css/shared/responsive.css">
<link rel="stylesheet" href="../asset/css/public/website_clean.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/public/website_clean.css') ?>">
<!-- The design: deep blue, lion in the middle, glass boxes, yellow lines. Must stay the last file -->
<link rel="stylesheet" href="../asset/css/public/website_classic.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/public/website_classic.css') ?>">
</head>
<body>
<a class="skip-link" href="#programs">Skip to programs</a>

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
<!-- MENU: sliding underline, small menus with icons, and the phone menu are in website.js -->
<div class="nav-wrapper" id="navWrapper">
  <nav>
    <a href="#overview" class="nav-brand">
      <div class="nav-logo-frame">
        <!-- Place the official PSU logo at ../asset/img/psu_logo.png -->
        <img src="../asset/img/psu_logo.png" alt="PSU logo" class="nav-logo-img"
             onerror="this.style.display='none';this.nextElementSibling.style.display='block'">
        <span class="nav-logo-fallback">PSU</span>
      </div>
      <div class="nav-title">Internationalization<small>Pangasinan State University</small></div>
    </a>
    <?php
    $chevron = '<svg class="nav-chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';
    /* One line of a small menu: link, icon, name, short text, number of programs (or null) */
    $subLink = static function (string $id, string $icon, string $name, string $text, ?int $count = null) use ($h): void { ?>
          <li><a href="#<?= $id ?>" data-spy="<?= $id ?>">
            <span class="sub-ic"><?= ui_icon($icon) ?></span>
            <span class="sub-text"><b><?= $h($name) ?></b><small><?= $h($text) ?></small></span>
            <?php if ($count !== null): ?><span class="sub-count" title="<?= $count ?> open"><?= $count ?></span><?php endif; ?>
          </a></li>
    <?php }; ?>

    <ul class="nav-links" id="navLinks">
      <li><a href="#overview" class="nav-link" data-spy="overview">Home</a></li>
      <li class="nav-dropdown">
        <a href="#programs" class="nav-link" data-spy="programs">Programs <?= $chevron ?></a>
        <button type="button" class="nav-more" aria-expanded="false" aria-label="Show program groups"><?= $chevron ?></button>
        <ul class="dropdown-menu">
          <?php
          $subLink('studentPrograms', 'cap', 'Students', 'Exchange and internships', (int)($studentStats['totalPrograms'] ?? 0));
          $subLink('facultyPrograms', 'teacher', 'Faculty', 'Teaching and research', (int)($facultyStats['totalPrograms'] ?? 0));
          $subLink('nonTeachingPrograms', 'staff', 'Non-teaching', 'Training and staff mobility', (int)($nonTeachingStats['totalPrograms'] ?? 0));
          ?>
        </ul>
      </li>
      <li><a href="#announcements" class="nav-link" data-spy="announcements">Announcements</a></li>
      <li><a href="#institutionsGrid" class="nav-link" data-spy="institutionsGrid">Partners</a></li>
      <li class="nav-dropdown">
        <a href="#about" class="nav-link" data-spy="about">About <?= $chevron ?></a>
        <button type="button" class="nav-more" aria-expanded="false" aria-label="Show About pages"><?= $chevron ?></button>
        <ul class="dropdown-menu">
          <?php
          $subLink('about', 'building', 'The office', 'What we do and who we are');
          $subLink('history', 'clock', 'History', 'Our story since 2013');
          $subLink('photos', 'globe', 'Photos', 'Visits and activities');
          $subLink('faq', 'inbox', 'Questions', 'Answers to common questions');
          ?>
        </ul>
      </li>
      <li class="nav-phone">
        <?php if ($registrationOpen): ?><a href="user_register.php" class="btn-outline">Create account</a><?php endif; ?>
        <a href="user_login.php" class="btn-solid">Log in</a>
      </li>
    </ul>

    <div class="nav-actions">
      <?php if ($registrationOpen): ?><a href="user_register.php" class="btn-outline">Create account</a><?php endif; ?>
      <a href="user_login.php" class="btn-solid">Log in</a>
      <button type="button" class="nav-hamburger" id="navToggle" aria-label="Menu" aria-controls="navLinks"><span></span><span></span><span></span></button>
    </div>
  </nav>
</div>

<!-- HERO / OVERVIEW -->
<?php
  // Animated lion: drop a short looping clip at asset/video/psu_lion.mp4 (and optionally .webm).
  // If no clip is there, the still lion image (asset/img/psu_lion.png) is shown instead.
  $lionVideoMp4  = __DIR__ . '/../asset/video/psu_lion.mp4';
  $lionVideoWebm = __DIR__ . '/../asset/video/psu_lion.webm';
  $hasLionVideo  = is_file($lionVideoMp4) || is_file($lionVideoWebm);
  $hasLionPhoto  = !$hasLionVideo && is_file(__DIR__ . '/../asset/img/psu_lion_hero.jpg');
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
  <?php if ($hasLionVideo): ?>
  <video class="hero-lion-video" autoplay muted loop playsinline preload="metadata"
         poster="../asset/img/psu_lion.png" aria-hidden="true" tabindex="-1">
    <?php if (is_file($lionVideoWebm)): ?><source src="../asset/video/psu_lion.webm" type="video/webm"><?php endif; ?>
    <?php if (is_file($lionVideoMp4)): ?><source src="../asset/video/psu_lion.mp4" type="video/mp4"><?php endif; ?>
  </video>
  <?php elseif (is_file(__DIR__ . '/../asset/img/psu_lion_hero.jpg')): ?>
  <!-- Lion illustration (static) -->
  <div class="hero-lion" aria-hidden="true">
    <div class="hl-img hl-base"></div>
  </div>
  <!-- The moving globe of the login page (globe.js) -->
  <canvas id="globeBg" data-place="banner" data-side="edge" aria-hidden="true"></canvas>
  <?php endif; ?>
  <div class="hero-content">
    <div class="hero-eyebrow"><span><?= $h(site_text('web_hero_eyebrow')) ?></span></div>
    <h1><?= $h(site_text('web_hero_title')) ?> <em><?= $h(site_text('web_hero_highlight')) ?></em></h1>
    <?php if (trim(site_text('web_hero_desc')) !== ''): ?><p class="hero-intro"><?= $h(site_text('web_hero_desc')) ?></p><?php endif; ?>
    <div class="hero-card">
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
          Search
        </button>
      </div>
    </div>
    <ul class="hero-stats">
      <li><b><?= $totalAll ?></b><?= $totalAll === 1 ? 'Open program' : 'Open programs' ?></li>
      <li><b><?= $totalCountries ?></b><?= $totalCountries === 1 ? 'Country' : 'Countries' ?></li>
      <li><b><?= $totalInstitutions ?></b><?= $totalInstitutions === 1 ? 'Partner' : 'Partners' ?></li>
    </ul>
    </div>
  </div>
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
      <!-- The list comes from the database here; website_programs.js then takes over (details window, filters, pages) -->
      <div id="<?= $camel ?>ProgramListContainer">
        <?php if (!$programsByGroup[$k]): ?>
          <div class="programs-empty"><h3>No open programs right now</h3><p>New calls are posted under Announcements.</p></div>
        <?php endif; ?>
        <?php foreach ($programsByGroup[$k] as $p):
            $place = implode(' · ', array_filter([$p['institution'], $p['country']]));
            $deadlineTs = strtotime((string)($p['apply_end'] ?: $p['end_date'])); ?>
        <div class="program-card">
          <div class="card-head">
          <?php if ($deadlineTs): ?>
          <div class="card-logo card-date"><span>Apply by</span><strong><?= date('j', $deadlineTs) ?></strong><span><?= date('M Y', $deadlineTs) ?></span></div>
          <?php else: ?>
          <div class="card-logo"><?= ui_icon($a['icon']) ?></div>
          <?php endif; ?>
          </div>
          <div class="card-body">
            <div class="card-title"><?= $h($p['title']) ?></div>
            <?php if ($place !== ''): ?><span class="card-institution"><?= $h($place) ?></span><?php endif; ?>
            <?php if ($p['description'] !== ''): ?><div class="card-desc"><?= $h(mb_strimwidth($p['description'], 0, 130, '...')) ?></div><?php endif; ?>
            <div class="card-tags">
              <?php foreach ($p['types'] as $t): ?><span class="tag"><?= $h($t) ?></span><?php endforeach; ?>
              <?php if ((string)$p['duration'] !== ''): ?><span class="tag"><?= $h($p['duration']) ?></span><?php endif; ?>
            </div>
            <div class="card-foot">
              <a class="card-cta" style="text-decoration:none" href="<?= $registrationOpen ? 'user_register.php?program_id=' . (int)$p['id'] . '&amp;account_type=' . $h($k) : 'user_login.php' ?>"><?= $registrationOpen ? 'Pre-register' : 'Log in' ?></a>
            </div>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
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
    <div class="announce-grid">
      <?php foreach ($announcements as $ai => $announcement):
          $pubTs   = strtotime((string)$announcement['publish_date']);
          $isNew   = $pubTs && (time() - $pubTs) < 7 * 86400;
          $status  = strtolower((string)$announcement['status']) === 'published' ? 'Published' : 'Ongoing';
          $body    = (string)$announcement['announcement'];
          $isLong  = mb_strlen($body) > 90;
          $attachmentPath = ltrim((string)($announcement['attachment_path'] ?? ''), '/\\');
          $hasAttachment  = strpos($attachmentPath, 'uploads/announcements/') === 0 && strpos($attachmentPath, '..') === false;
      ?>
        <article class="announce-card">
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
              <span class="announce-posted">Posted <time datetime="<?= $h($announcement['publish_date']) ?>"><?= $h(date('M d, Y', $pubTs ?: time())) ?></time></span>
              <?php if (!empty($announcement['expiry_date'])): ?>
                Until <time datetime="<?= $h($announcement['expiry_date']) ?>"><?= $h(date('M d, Y', strtotime((string)$announcement['expiry_date']))) ?></time>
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

<!-- PARTNER INSTITUTIONS (auto-updates from the partners table; logos link to each partner's site) -->
<section class="institutions-section" id="institutionsGrid">
  <div class="section-header">
    <?= $sectionHeader('webx_partners') ?>
  </div>
  <div class="institutions-grid" id="institutionsGridContainer">
    <?php foreach ($partnersForJs as $pt): ?>
    <div class="institution-card">
      <a class="institution-logo-link" title="<?= $h($pt['name']) ?>"<?= $pt['website'] !== '' ? ' href="' . $h($pt['website']) . '" target="_blank" rel="noopener noreferrer"' : '' ?>>
        <?php if ($pt['logo'] !== ''): ?><img src="../<?= $h($pt['logo']) ?>" alt="<?= $h($pt['name']) ?>"><?php else: ?><span class="institution-name"><?= $h($pt['name']) ?></span><?php endif; ?>
      </a>
    </div>
    <?php endforeach; ?>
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
      <?= $aboutRich('about_office_role') ?>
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
    <!-- The first person in the list is the head of the office; the others are the team below -->
    <div class="office-org-chart">
      <?php foreach ($officeStaff as $pi => $person): ?>
        <?php if ($pi === 1): $teamSize = count($officeStaff) - 1; ?><div class="office-org-grid<?= $teamSize <= 4 ? ' is-one-row' : '' ?>" style="--team:<?= $teamSize ?>"><?php endif; ?>
        <button type="button" class="office-person<?= $pi === 0 ? ' is-head' : '' ?>" data-person="<?= (int)$pi ?>" aria-haspopup="dialog"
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
            <em class="office-person-more">View profile <span aria-hidden="true">→</span></em>
          </span>
        </button>
      <?php endforeach; ?>
      <?php if (count($officeStaff) > 1): ?></div><?php endif; ?>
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
  window.WEBSITE_STAFF_DATA = {
      STAFF: <?= json_encode($officeStaff, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
  };
  </script>
  <script src="../asset/js/public/website_staff.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/public/website_staff.js') ?>"></script>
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
      <p id="historyText"><?= $aboutText('about_history') ?></p>
    </article>
    <?php if ($milestones): ?>
    <!-- Many events: the first 4 show, a button opens the rest in a scrolling box (website.js) -->
    <div class="history-events">
    <div class="history-scroll" id="historyScroll">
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
    </div>
    </div>
    <?php endif; ?>
  </div>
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
      <a href="user_register.php" id="applyLink" class="apply-btn">Pre-register for this Program</a>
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
      <?php if ($registrationOpen): ?><a href="user_register.php" class="cta-btn primary">Create Account</a><?php endif; ?>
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
      <p class="footer-legal"><a href="legal.php?page=terms">Terms of Service</a><a href="legal.php?page=privacy">Privacy Policy</a></p>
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
window.WEBSITE_PROGRAMS_DATA = {
    J: <?= json_encode([
      'student' => $programsByGroup['student'],
      'faculty' => $programsByGroup['faculty'],
      'non-teaching' => $programsByGroup['non-teaching'],
      'partners' => $partnersForJs,
  ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
};
</script>
<script src="../asset/js/public/website_programs.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/public/website_programs.js') ?>"></script>
<script src="../asset/js/public/website.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/public/website.js') ?>"></script>
<script src="../asset/js/public/website_interactive.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/public/website_interactive.js') ?>"></script>
<?php if ($hasLionPhoto): ?><script src="../asset/js/public/globe.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/public/globe.js') ?>"></script><?php endif; ?>
</body>
</html>