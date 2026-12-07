<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/program_info.php';
require_once __DIR__ . '/../config/brand.php';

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
$about = ['about_history' => '', 'about_office_role' => '', 'about_vision' => '', 'about_mission' => ''];
try {
    $st = $pdo->prepare("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('about_history', 'about_office_role', 'about_vision', 'about_mission')");
    $st->execute();
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) $about[$row['setting_key']] = trim((string)$row['setting_value']);
} catch (Throwable $ex) {
    error_log('website about settings: ' . $ex->getMessage());
}

/* ================= Activity photos, officials, history (Admin > Website Content) ================= */
$galleryPhotos = $heroPhotos = $officials = $milestones = [];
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
    if ($pdo->query("SHOW TABLES LIKE 'officials'")->fetchColumn()) {
        $officials = $pdo->query("SELECT full_name, position, office, email, phone, bio, photo_path FROM officials
                                  WHERE status = 'active' ORDER BY sort_order, full_name")->fetchAll(PDO::FETCH_ASSOC);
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
$aboutText = static fn(string $key): string => $about[$key] !== ''
    ? nl2br(htmlspecialchars($about[$key], ENT_QUOTES, 'UTF-8'))
    : '<span class="about-pending">To be posted soon by the Office of International Affairs.</span>';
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
<link rel="stylesheet" href="../asset/css/website.css">
<link rel="stylesheet" href="../asset/css/psu_lion.css">
</head>
<body>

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
          <li><a href="#officials" data-spy="officials">Officials</a></li>
          <li><a href="#photos" data-spy="photos">Photos</a></li>
        </ul>
      </li>
      <li><a href="#announcements" class="nav-link" data-spy="announcements">Announcements</a></li>
      <li class="nav-dropdown">
        <a href="#studentPrograms" class="nav-link" data-spy="programs">Programs ▾</a>
        <ul class="dropdown-menu">
          <li><a href="#studentPrograms" data-spy="studentPrograms">Student Programs</a></li>
          <li><a href="#facultyPrograms" data-spy="facultyPrograms">Faculty Programs</a></li>
          <li><a href="#nonTeachingPrograms" data-spy="nonTeachingPrograms">Non-teaching Programs</a></li>
        </ul>
      </li>
      <li><a href="#institutionsGrid" class="nav-link" data-spy="institutionsGrid">Partner Institutions</a></li>
    </ul>

    <div class="nav-actions">
      <a href="register.php" class="btn-outline">Create Account</a>
      <a href="user_login.php" class="btn-solid">
        Log In Now
        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 16l-4-4m0 0l4-4m-4 4h14m-5 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h7a3 3 0 013 3v1"></path></svg>
      </a>
      <button class="nav-hamburger" id="navToggle" aria-label="Menu"><span></span><span></span><span></span></button>
    </div>
  </nav>
</div>

<!-- HERO / OVERVIEW -->
<section class="hero has-lion<?= $heroPhotos ? ' has-panels' : '' ?>" id="overview">
  <?php if ($heroPhotos): ?>
  <!-- Moving diagonal panels of internationalization activity photos (Admin > Website Content) -->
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
  <div class="hero-bg-dots"></div>
  <div class="hero-globe"></div>
  <div class="hero-lion"><?= psu_lion() ?></div>
  <div class="hero-content">
    <div class="hero-eyebrow"><span>Student, Faculty &amp; Staff Mobility Portal</span></div>
    <h1>Find your next program, <em>abroad.</em></h1>
    <p class="hero-desc">Discover opportunities for PSU students, faculty, and non-teaching personnel — from internships and exchanges to research collaborations and teaching programs with our partner institutions worldwide.</p>

    <div class="search-container">
      <div class="search-bar">
        <div class="search-input-wrapper">
          <svg class="search-icon" width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
          <input type="text" placeholder="Search programs, countries, institutions" id="searchInput"/>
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

    <!-- Live counts -->
    <div class="stats-strip">
      <div class="stat-item"><div class="stat-value"><?= (int)$totalAll ?></div><div class="stat-label">Open Programs</div><div class="stat-underline"></div></div>
      <div class="stat-item"><div class="stat-value"><?= (int)$totalCountries ?></div><div class="stat-label">Partner Countries</div><div class="stat-underline"></div></div>
      <div class="stat-item"><div class="stat-value"><?= (int)$totalInstitutions ?></div><div class="stat-label">Partner Institutions</div><div class="stat-underline"></div></div>
    </div>
  </div>
</section>

<!-- ABOUT -->
<section class="about-section" id="about">
  <div class="section-header">
    <div class="section-eyebrow">About Us</div>
    <h2>PSU <em>Internationalization</em></h2>
    <p>Building global opportunities for Pangasinan State University students, faculty, and non-teaching personnel.</p>
  </div>
  <!-- Content is maintained on Admin > General Settings > Public Website: About Us -->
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

<!-- OFFICIALS (Website Content > Officials; updated when office holders change) -->
<section class="officials-section" id="officials">
  <div class="section-header">
    <div class="section-eyebrow">Our People</div>
    <h2>Officials and <em>Office Holders</em></h2>
    <p>The people who lead and coordinate internationalization at Pangasinan State University.</p>
  </div>
  <?php if (!$officials): ?>
    <p class="about-pending" style="text-align:center">To be posted soon by the Office of International Affairs.</p>
  <?php else: ?>
  <div class="officials-grid">
    <?php foreach ($officials as $o):
      $op = $publicImage($o['photo_path'] ?? '', 'officials');
      $initials = implode('', array_map(static fn($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim((string)$o['full_name'])), 0, 2))); ?>
      <article class="official-card">
        <div class="official-photo"><?php if ($op): ?><img src="../<?= $h($op) ?>" alt="<?= $h($o['full_name']) ?>" loading="lazy"><?php else: ?><span><?= $h(mb_strtoupper($initials)) ?></span><?php endif; ?></div>
        <h3><?= $h($o['full_name']) ?></h3>
        <div class="official-pos"><?= $h($o['position']) ?></div>
        <?php if (!empty($o['office'])): ?><div class="official-office"><?= $h($o['office']) ?></div><?php endif; ?>
        <?php if (!empty($o['bio'])): ?><p class="official-bio"><?= nl2br($h($o['bio'])) ?></p><?php endif; ?>
        <div class="official-contact">
          <?php if (!empty($o['email'])): ?><a href="mailto:<?= $h($o['email']) ?>"><?= $h($o['email']) ?></a><?php endif; ?>
          <?php if (!empty($o['phone'])): ?><span><?= $h($o['phone']) ?></span><?php endif; ?>
        </div>
      </article>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>

<!-- PHOTOS (Website Content > Activity Photos) -->
<section class="photos-section" id="photos">
  <div class="section-header">
    <div class="section-eyebrow">Photos</div>
    <h2>Internationalization <em>in Action</em></h2>
    <p>Activities, visits and programs of PSU with its partners around the world.</p>
  </div>
  <?php if (!$galleryPhotos): ?>
    <p class="about-pending" style="text-align:center">Photos of our activities will be posted here soon.</p>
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
  <div style="margin-bottom:20px;">
    <p style="color:#64748b;font-weight:700;text-transform:uppercase;letter-spacing:.08em;">Latest updates</p>
    <h2 style="font-size:2rem;color:#0b1a30;font-family:var(--font-heading);">Announcements &amp; Invitations</h2>
  </div>
  <?php if ($announcementLoadError): ?>
    <p role="status"><?= htmlspecialchars($announcementLoadError, ENT_QUOTES, 'UTF-8') ?></p>
  <?php elseif (!$announcements): ?>
    <p style="color:#64748b;">There are no current announcements.</p>
  <?php else: ?>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px;">
      <?php foreach ($announcements as $announcement): ?>
        <article style="padding:20px;background:#fff;border:1px solid #e2e8f0;border-radius:12px;box-shadow:0 4px 12px rgba(15,23,42,.04);">
          <h3 style="margin:0 0 8px;color:#0b1a30;"><?= htmlspecialchars($announcement['title'], ENT_QUOTES, 'UTF-8') ?></h3>
          <p style="margin:0 0 12px;color:#64748b;font-size:.875rem;">
            <span style="display:inline-block;padding:2px 8px;margin-right:6px;border-radius:999px;background:#ecfdf5;color:#047857;font-size:.75rem;font-weight:700;">Ongoing</span>
            Posted <time datetime="<?= $h($announcement['publish_date']) ?>"><?= $h(date('M d, Y', strtotime($announcement['publish_date']))) ?></time>
            <?php if (!empty($announcement['expiry_date'])): ?>
              · Displayed until <time datetime="<?= $h($announcement['expiry_date']) ?>"><?= $h(date('M d, Y', strtotime($announcement['expiry_date']))) ?></time>
            <?php endif; ?>
          </p>
          <p style="white-space:pre-line;color:#334155;"><?= htmlspecialchars($announcement['announcement'], ENT_QUOTES, 'UTF-8') ?></p>
          <?php
            $attachmentPath = ltrim((string)($announcement['attachment_path'] ?? ''), '/\\');
            if (strpos($attachmentPath, 'uploads/announcements/') === 0 && strpos($attachmentPath, '..') === false):
          ?>
            <a href="../<?= htmlspecialchars($attachmentPath, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" style="display:inline-block;margin-top:12px;color:#1c3d6e;font-weight:600;">View attachment</a>
          <?php endif; ?>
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
    ['key' => 'student', 'id' => 'studentPrograms', 'suffix' => 'Student', 'banner' => 'students', 'icon' => '🎓',
     'title' => 'Programs for Students', 'list' => 'Available Student Programs', 'stats' => $studentStats,
     'text' => 'Internships, exchanges, research, and training opportunities open to currently enrolled PSU students.'],
    ['key' => 'faculty', 'id' => 'facultyPrograms', 'suffix' => 'Faculty', 'banner' => 'faculty', 'icon' => '👩‍🏫',
     'title' => 'Programs for Faculty', 'list' => 'Available Faculty Programs', 'stats' => $facultyStats,
     'text' => 'Teaching exchanges, research collaborations, and faculty development opportunities with our partner institutions.'],
    ['key' => 'non-teaching', 'id' => 'nonTeachingPrograms', 'suffix' => 'NonTeaching', 'banner' => 'nonteaching', 'icon' => '🧑‍💼',
     'title' => 'Programs for Non-teaching Personnel', 'list' => 'Available Non-teaching Programs', 'stats' => $nonTeachingStats,
     'text' => 'Training, exchanges, internships, and development opportunities open to PSU non-teaching personnel and staff.'],
];
foreach ($audienceSections as $i => $a):
    $k = $a['key']; $s = $a['stats'];
    $camel = lcfirst($a['suffix']);
?>
<!-- <?= $h(strtoupper($a['title'])) ?> -->
<section class="audience-section<?= $k === 'faculty' ? ' faculty-section' : '' ?>" id="<?= $a['id'] ?>">
  <div class="audience-banner <?= $a['banner'] ?>">
    <div class="audience-banner-icon"><?= $a['icon'] ?></div>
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
          <p style="margin:4px 0 0;font-size:.85rem;color:var(--text-light)">Open a program to see who can apply, its requirements, and how to apply.</p>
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

<!-- PARTNER INSTITUTIONS (auto-updates from the partners table; logos link to each partner's site) -->
<section class="institutions-section" id="institutionsGrid">
  <div class="section-header">
    <div class="section-eyebrow">Our Partners</div>
    <h2>Partner <em>Institutions</em></h2>
    <p>Click a logo to visit the partner's website, or open a profile to see the programs we run together.</p>
  </div>
  <div class="institutions-grid" id="institutionsGridContainer"></div>
</section>

<!-- PROGRAM DETAIL MODAL -->
<div class="modal-overlay" id="modalOverlay" onclick="closeModal(event)">
  <div class="modal" id="modalBox">
    <div class="modal-header">
      <div class="modal-logo" id="modalLogo"></div>
      <div>
        <div class="modal-title" id="modalTitle"></div>
        <a class="modal-institution" id="modalInstitution" onclick="openInstitutionFromModal(event)"></a>
        <div class="card-tags" id="modalTags"></div>
      </div>
      <button class="modal-close" onclick="closeModalDirect()">✕</button>
    </div>
    <div class="modal-body">
      <div class="modal-section"><h4>About this Program</h4><p id="modalDesc"></p></div>
      <div class="modal-section"><h4>Program Details</h4><div class="modal-meta" id="modalMeta"></div></div>
      <div class="modal-section"><h4>Requirements</h4><ul class="requirements-list" id="modalReqs"></ul></div>
      <div class="modal-section">
        <h4>How to apply</h4>
        <ol class="requirements-list" style="counter-reset:s">
          <li style="counter-increment:s">Check that you are an eligible participant and note the application period above.</li>
          <li style="counter-increment:s">Pre-register: create an account with your PSU email and choose this program.</li>
          <li style="counter-increment:s">The International Affairs office reviews your application. You are notified of the decision in your portal.</li>
          <li style="counter-increment:s">Once approved, upload the requirements listed above from your portal.</li>
        </ol>
      </div>
      <a href="register.php" id="applyLink" class="apply-btn">Pre-register for this Program</a>
      <p style="margin-top:12px;font-size:.8rem;color:var(--text-light);text-align:center">Creating an account is pre-registration only. The International Affairs office reviews and approves your application before you can upload requirements. Use your PSU email address.</p>
    </div>
  </div>
</div>

<!-- PARTNER PROFILE PANEL -->
<div class="profile-overlay" id="profileOverlay" onclick="closeProfile(event)">
  <div class="profile-panel" id="profilePanel">
    <div class="profile-banner">
      <button class="profile-close" onclick="closeProfileDirect()" style="position:absolute;top:20px;right:20px">✕</button>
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
      <div id="profileDetails" style="margin-bottom:32px"></div>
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
    <details class="faq-item" open><summary>Who can apply?</summary><p>Currently enrolled PSU students, full-time PSU faculty, and PSU non-teaching personnel. Each program lists which groups are eligible.</p></details>
    <details class="faq-item"><summary>How do I apply?</summary><p>Create an account with your PSU email (pre-registration). The International Affairs office then reviews and approves your application, and once approved you upload your requirements in your portal.</p></details>
    <details class="faq-item"><summary>Does creating an account mean I am accepted?</summary><p>No. Creating an account is pre-registration only. Your application must be reviewed and approved by the International Affairs office first.</p></details>
    <details class="faq-item"><summary>Which email should I use?</summary><p>Use your PSU email address when you register.</p></details>
    <details class="faq-item"><summary>When do I upload my requirements?</summary><p>After your application is approved. The upload option becomes available in your portal.</p></details>
    <details class="faq-item"><summary>I am a foreign / inbound participant coming to PSU. Do I register here?</summary><p>No. Account registration on this site is for PSU students, faculty, and non-teaching personnel applying to outbound programs. Inbound participants are enrolled by the Office of International Affairs, which creates your portal account and gives you your sign-in details. Use <a href="user_login.php">Log In</a> with those details.</p></details>
  </div>
</section>

<section class="cta-band">
  <div class="cta-inner">
    <div>
      <h2>Ready to take your next step abroad?</h2>
      <p>PSU students, faculty, and non-teaching personnel: pre-register with your PSU email and the International Affairs office will take it from there.</p>
      <p style="font-size:.85rem;opacity:.85;margin-top:6px">Inbound (foreign) participants: your account is created by the Office of International Affairs. Log in with the details they gave you.</p>
    </div>
    <div class="cta-actions">
      <a href="register.php" class="cta-btn primary">Create Account</a>
      <a href="user_login.php" class="cta-btn ghost">Log In</a>
    </div>
  </div>
</section>

<!-- FOOTER -->
<footer>
  <div class="footer-inner">
    <div class="footer-grid">
      <div class="footer-brand">
        <img src="../asset/img/psu_logo.png" alt="PSU logo" width="64" height="64" style="margin-bottom:14px">
        <h4>PSU Internationalization</h4>
        <p>The official student and faculty mobility portal of Pangasinan State University's Office of International Affairs.</p>
      </div>
      <div class="footer-col">
        <h5>Explore</h5>
        <ul>
          <li><a href="#overview">Overview</a></li>
          <li><a href="#about">About Us</a></li>
          <li><a href="#history">History</a></li>
          <li><a href="#officials">Officials</a></li>
          <li><a href="#photos">Photos</a></li>
          <li><a href="#studentPrograms">Student Programs</a></li>
          <li><a href="#facultyPrograms">Faculty Programs</a></li>
          <li><a href="#nonTeachingPrograms">Non-teaching Programs</a></li>
          <li><a href="#institutionsGrid">Partner Institutions</a></li>
        </ul>
      </div>
      <div class="footer-col">
        <h5>Support</h5>
        <ul><li><a href="#">Contact Us</a></li><li><a href="#faq">FAQ</a></li><li><a href="#">Student Handbook</a></li></ul>
      </div>
      <div class="footer-col">
        <h5>Connect</h5>
        <ul><li><a href="#">Facebook</a></li><li><a href="#">Instagram</a></li></ul>
      </div>
    </div>
    <div class="footer-bottom">
      <p>&copy; <?= date('Y') ?> Pangasinan State University · Office of International Affairs. All rights reserved.</p>
      <div class="footer-socials">
        <a href="#" title="Facebook">f</a><a href="#" title="Instagram">ig</a>
      </div>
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

  // Program types are admin-defined categories; pick an icon/colour by keyword
  const TYPE_STYLE = [
    [/exchange|mobility/i, '🔄', 'exchange'],
    [/intern|immersion|practicum|ojt/i, '💼', 'internship'],
    [/research|conference|publication/i, '🔬', 'research'],
    [/train|seminar|workshop|course|development/i, '📚', 'training'],
  ];
  function typeStyle(types) {
    for (const t of types) for (const [re, emoji, cls] of TYPE_STYLE) if (re.test(t)) return { emoji, cls };
    return { emoji: '🎓', cls: '' };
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
  const AUD_LABEL = { student: '🎓 Student', faculty: '👩‍🏫 Faculty', 'non-teaching': '🧑‍💼 Non-teaching' };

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
    institutionList.forEach(inst => {
      const card = document.createElement('div');
      card.className = 'institution-card';
      const logoLink = document.createElement(inst.website ? 'a' : 'div');
      logoLink.className = 'institution-logo-link';
      logoLink.title = inst.name;
      if (inst.website) { logoLink.href = inst.website; logoLink.target = '_blank'; logoLink.rel = 'noopener noreferrer'; }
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
      const meta = document.createElement('div');
      meta.className = 'institution-name';
      meta.textContent = inst.name;
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'institution-profile-btn';
      btn.textContent = inst.programs.length ? `View profile · ${inst.programs.length} program${inst.programs.length !== 1 ? 's' : ''}` : 'View profile';
      btn.onclick = () => openProfile(inst.name);
      card.append(logoLink, meta, btn);
      grid.appendChild(card);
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
    document.getElementById('profileLocation').textContent = '📍 ' + inst.country;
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
    let html = rows.length ? '<div class="modal-meta">' + rows.map(([k, v]) => `<div class="meta-item"><div class="label">${esc(k)}</div><div class="value" style="font-weight:500;white-space:pre-line">${esc(v)}</div></div>`).join('') + '</div>' : '';
    const links = [];
    if (inst.website) links.push(`<a href="${esc(inst.website)}" target="_blank" rel="noopener noreferrer" class="institution-profile-btn" style="text-decoration:none;display:inline-block">Visit website ↗</a>`);
    if (inst.brochure) links.push(`<a href="../${esc(inst.brochure)}" target="_blank" rel="noopener noreferrer" class="institution-profile-btn" style="text-decoration:none;display:inline-block">Download brochure</a>`);
    if (links.length) html += `<div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:16px">${links.join('')}</div>`;
    if (inst.photos && inst.photos.length) html += '<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px;margin-top:16px">' + inst.photos.map(p => `<img src="../${esc(p)}" alt="${esc(inst.name)} photo" loading="lazy" style="width:100%;height:110px;object-fit:cover;border-radius:var(--radius-sm)" onerror="this.remove()">`).join('') + '</div>';
    det.innerHTML = html;

    const list = document.getElementById('profileProgramsList');
    list.innerHTML = '';
    inst.programs.forEach(p => {
      const item = document.createElement('div');
      item.className = 'profile-program-item';
      item.onclick = () => { closeProfileDirect(); openModal(p); };
      const aud = [...p.audiences].map(a => AUD_LABEL[a]).join(' + ');
      item.innerHTML = `
        <div class="profile-program-emoji">${p.emoji}</div>
        <div>
          <div class="profile-program-title">${esc(p.title)}</div>
          <div class="profile-program-meta">${[aud, esc(p.typeLabel), p.duration ? '⏱ ' + esc(p.duration) : '', p.deadline ? 'Deadline: ' + esc(p.deadline) : ''].filter(Boolean).join(' · ')}</div>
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
      container.innerHTML = '<div class="programs-empty"><p>No programs match your filters. Try adjusting your search or clearing filters.</p></div>';
      renderPagination(audience, 0, 1);
      document.getElementById(s.resultCount).textContent = 'No programs found';
      return;
    }

    s.filtered.slice(start, start + PER_PAGE).forEach(p => {
      const desc = p.desc.length > 130 ? p.desc.substring(0, 130) + '...' : p.desc;
      const isFaculty = p.audience === 'faculty';
      const card = document.createElement('div');
      card.className = 'program-card';
      card.onclick = () => openModal(p);
      card.innerHTML = `
        <div class="card-logo${isFaculty ? ' faculty' : ''}">${p.emoji}</div>
        <div class="card-body">
          <div class="card-top">
            <div>
              <div class="card-title">${esc(p.title)}</div>
              <a class="card-institution" data-inst="${esc(p.institution)}">🏛 ${esc(p.institution)}${p.country ? ' · ' + esc(p.country) : ''}</a>
            </div>
            ${p.deadline ? `<span class="card-deadline${p.urgent ? ' urgent' : ''}">Deadline: ${esc(p.deadline)}</span>` : ''}
          </div>
          ${desc ? `<div class="card-desc">${esc(desc)}</div>` : ''}
          <div class="card-tags">
            ${p.types.map((t, i) => `<span class="tag${i === 0 && p.typeClass ? ' type-' + p.typeClass : ''}">${esc(t)}</span>`).join('')}
            ${p.duration ? `<span class="tag">⏱ ${esc(p.duration)}</span>` : ''}
            <span class="tag"${p.multiGroup ? ' style="font-weight:700"' : ''}>👥 ${p.multiGroup ? 'Open to: ' : ''}${esc(p.eligible)}</span>
            <span class="tag">📅 ${esc(p.availability)}</span>
          </div>
        </div>`;
      card.querySelector('.card-institution').onclick = ev => { ev.stopPropagation(); openProfile(p.institution); };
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
    logoEl.textContent = p.emoji;
    logoEl.className = 'modal-logo' + (isFaculty ? ' faculty' : '');
    document.getElementById('modalTitle').textContent = p.title;
    document.getElementById('modalInstitution').textContent = `🏛 ${p.institution}${p.country ? ' · ' + p.country : ''} ↗`;
    document.getElementById('modalTags').innerHTML =
      p.types.map((t, i) => `<span class="tag${i === 0 && p.typeClass ? ' type-' + p.typeClass : ''}">${esc(t)}</span>`).join('') +
      (p.duration ? `<span class="tag">⏱ ${esc(p.duration)}</span>` : '') +
      `<span class="tag">👥 ${esc(p.eligible)}</span>`;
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
    document.getElementById('applyLink').href = 'register.php?program_id=' + encodeURIComponent(p.id) + '&account_type=' + p.audience;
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

    const ids = ['overview', 'about', 'announcements', 'studentPrograms', 'facultyPrograms', 'nonTeachingPrograms', 'institutionsGrid'];
    const sections = ids.map(id => document.getElementById(id)).filter(Boolean);
    const groupOf = id => (id === 'studentPrograms' || id === 'facultyPrograms' || id === 'nonTeachingPrograms') ? 'programs'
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

  renderInstitutions();
  renderPrograms('student', 1);
  renderPrograms('faculty', 1);
  renderPrograms('non-teaching', 1);
  bindSort('student');
  bindSort('faculty');
  bindSort('non-teaching');
</script>
<script src="../asset/js/website.js"></script>
</body>
</html>