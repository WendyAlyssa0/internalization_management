<?php
/* Adds the partner institutions from the official PSU website (main.psu.edu.ph, checked December 25, 2026).
   Open http://localhost/internationalization_management/add_partners.php on this computer, check the list, press the button, then delete this file.
   - A partner that is already in the system is skipped, never changed.
   - Nothing is deleted. If something goes wrong, no partner is added. */
declare(strict_types=1);
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) { http_response_code(404); exit; }
if (!is_file(__DIR__ . '/config/db.php')) exit('Move add_partners.php to the main folder, internationalization_management, next to the config folder.');
require_once __DIR__ . '/config/db.php';
if (session_status() === PHP_SESSION_NONE) session_start();
$_SESSION['addp'] ??= bin2hex(random_bytes(16));
$pdo = db();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

const PSU = 'https://main.psu.edu.ph/';
const LOGOS = PSU . 'wp-content/uploads/2022/07/';
$pdf   = 'PSU list of linkages (PDF, 2014-2023)';
$moa   = 'PSU page: MOA Signing';
$ialo  = 'PSU page: International Affairs and Linkages Office';
$nafsa = 'PSU news: NAFSA 2025';

/* [name, country, agreement, what the PSU website says, areas, website, logo, source] */
$current = [
    ['Huachiew Chalermprakiet University', 'Thailand', 'MOU', 'Signed June 24, 2026', ['research', 'staff exchange'], 'https://www.hcu.ac.th/', '', 'PSU news, June 29, 2026'],
    ['Dr. Bhimrao Ambedkar University', 'India', 'MOU', 'Signed June 13, 2025, for 5 years', [], '', '', 'PSU news, June 11, 2025'],
    ['CSIR - Central Salt and Marine Chemicals Research Institute', 'India', 'MOU', 'Signed June 2025', ['trainings', 'research', 'staff exchange'], '', '', 'PSU news, June 11, 2025'],
    ['Isparta University of Applied Sciences', 'Turkey', 'MOU', 'Signed at NAFSA 2025 (May 29 to June 1, 2025)', [], '', '', $nafsa],
    ['Ankara Yildirim Beyazit University', 'Turkey', 'MOU', 'Signed at NAFSA 2025 (May 29 to June 1, 2025)', [], 'https://aybu.edu.tr/', '', $nafsa],
    ['Universitas Sebelas Maret', 'Indonesia', 'MOU', 'Signed February 23, 2025', ['research'], 'http://www.uns.ac.id/', '', 'PSU news, February 23, 2025'],
    ['Universitas Muhammadiyah Sidoarjo', 'Indonesia', 'MOU', 'MOU confirmed in March 2026. Signing date not given', [], 'http://www.umsida.ac.id/', '', 'PSU news, March 2026'],
    ['Sunan Ampel State Islamic University Surabaya', 'Indonesia', '', 'October 9, 2024. MOA or MOU not given', [], '', '', $moa],
    ['Institut Teknologi Sepuluh Nopember', 'Indonesia', '', 'October 9, 2024. MOA or MOU not given', [], 'http://www.its.ac.id/', '', $moa],
    ['Universitas Bina Bangsa', 'Indonesia', '', 'September 12, 2024. MOA or MOU not given', [], '', '', $moa],
    ['Universitas Borneo Tarakan', 'Indonesia', '', 'September 12, 2024. MOA or MOU not given', [], '', 'Borneo-Tarakan-University.jpg', $moa],
    ['Universitas Bina Mandiri Gorontalo', 'Indonesia', '', 'September 12, 2024. MOA or MOU not given', [], '', '', $moa],
    ['Politeknik Negeri Banyuwangi', 'Indonesia', '', 'September 12, 2024. MOA or MOU not given', [], '', '', $moa],
    ['Universitas Muhammadiyah Prof. Dr. Hamka', 'Indonesia', '', 'September 12, 2024. MOA or MOU not given', [], '', '', $moa],
    ['Thu Duc College of Technology', 'Vietnam', 'MOU', 'Signed again July 5, 2023. Term not given', ['research', 'staff exchange'], '', '', $moa],
    ['Islamic University of Kalimantan (UNISKA) Muhammad Arsyad Al Banjari Banjarmasin', 'Indonesia', 'MOU', 'Signed 2023, for 5 years', [], '', '', $pdf],
    ['International Student Institute (ISI)', 'China', 'MOA', 'Signed 2023, for 5 years', ['conferences', 'research', 'staff exchange'], '', '', $pdf],
    ['INTI International University and Colleges', 'Malaysia', 'MOA', 'Signed 2022, for 5 years', [], 'https://newinti.edu.my/', 'INTI-International-University-and-Colleges.jpg', $pdf],
    ['IPB University', 'Indonesia', 'MOU', 'Signed 2022, for 5 years. The PDF shows only the link name "IIPBogor", so please check it', ['research'], 'http://www.ipb.ac.id/', 'IPB-University.jpg', $pdf],
];
$past = [
    ['Universitas Muhammadiyah Surakarta', 'Indonesia', 'MOU', 'Signed 2021, for 5 years', ['research', 'staff exchange'], 'http://www.ums.ac.id/', 'Universitas-Muhammadiyah-Surakarta.png', $pdf],
    ['Pangkep State Polytechnic of Agriculture', 'Indonesia', 'MOU', 'Signed 2021, for 5 years', [], '', 'Pangkep-State-Polytechnic-of-Agriculture.png', $pdf],
    ['Universitas Pendidikan Ganesha', 'Indonesia', 'MOA', 'Signed 2021, for 5 years', [], '', 'Universitas-Pendidikan-Ganesha.png', $pdf],
    ['Universitas Muhammadiyah Pontianak', 'Indonesia', 'MOA', 'Signed 2021, for 5 years', ['staff exchange'], '', 'Universitas-Muhammadiyah-Pontianak.png', $pdf],
    ['Universitas Negeri Malang', 'Indonesia', 'MOU', 'Signed 2020, for 5 years', ['research', 'staff exchange'], 'http://www.um.ac.id/', 'Universitas-Negeri-Malang.png', $pdf],
    ['Universitas Negeri Medan', 'Indonesia', 'MOU', 'Signed 2020, for 5 years', ['trainings', 'research', 'staff exchange'], 'http://www.unimed.ac.id/', 'Universitas-Negeri-Medan.jpg', $pdf],
    ['Hainan Tropical Ocean University', 'China', 'MOU', 'Signed 2020, for 5 years', ['research', 'staff exchange'], '', 'Hainan-Tropical-Ocean-University.png', $pdf],
    ['Politeknik Negeri Batam', 'Indonesia', 'MOU', 'Signed 2019, for 5 years', ['trainings', 'conferences', 'research', 'staff exchange'], '', 'Politeknik-Negeri-Batam.png', $pdf],
    ['Namseoul University', 'South Korea', 'MOU', 'Signed 2017, for 5 years', ['research', 'staff exchange'], 'http://www.nsu.ac.kr/', '', $pdf],
    ['Maejo University', 'Thailand', 'MOU', 'Signed 2016, for 5 years. A signing was also held in 2017', ['research', 'staff exchange'], 'https://www.mju.ac.th/', 'Maejo-University-Chiang-Mai.png', $pdf],
    ['Phranakhon Rajabhat University', 'Thailand', 'MOU', 'Signed 2016, for 5 years', ['research', 'staff exchange'], '', 'Phranakhon-Rajabhat-University.jpg', $pdf],
    ['Chiba University', 'Japan', 'MOA', 'Signed 2016, for 5 years', ['research', 'staff exchange'], 'https://chiba-u.jp/', '', $pdf],
    ['Universitas Dhyana Pura', 'Indonesia', 'MOU', 'Signed 2016, for 5 years', ['staff exchange'], '', 'Universitas-Dyana-Pura.jpg', $pdf],
    ['National Pingtung University of Science and Technology', 'Taiwan', 'MOU', 'Signed 2014, for 5 years', ['research', 'staff exchange'], 'http://www.npust.edu.tw/', 'National-Pingtung-University-of-Science-and-Technology.jpg', $pdf],
    ['Universiti Malaysia Perlis', 'Malaysia', 'MOU', 'Signed 2014, for 5 years', ['research', 'staff exchange'], 'http://www.unimap.edu.my/', 'Universitas-Malaysi-Perlis-Malaysia.png', $pdf],
    ['Tansian University', 'Nigeria', 'MOU', 'Signed 2014, for 2 years', ['research', 'staff exchange'], 'http://www.tansianuniversity.edu.ng/', 'Tansian-University-Nigeria.jpg', $pdf],
    ['Soka University', 'Japan', 'MOA', 'Signed 2014. Term not given', [], 'http://www.soka.ac.jp/', '', $ialo],
    ['Universitas Tidar', 'Indonesia', '', 'Logo is on the PSU page. No agreement or date given', [], 'http://www.untidar.ac.id/', 'Universitas-Tidar.jpg', $ialo],
    ['Universitas Sriwijaya', 'Indonesia', '', 'Logo is on the PSU page. No agreement or date given', [], 'http://www.unsri.ac.id/', 'Universitas-Sriwijaya.jpg', $ialo],
];
$all = array_merge($current, $past);
$key = static fn(string $n): string => (string)preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($n));

$columns = array_map('strtolower', $pdo->query('SHOW COLUMNS FROM partners')->fetchAll(PDO::FETCH_COLUMN));
$have = [];
foreach ($pdo->query('SELECT p.id, p.institution_name, p.status, c.country_name FROM partners p LEFT JOIN countries c ON c.id = p.country_id ORDER BY p.institution_name')->fetchAll(PDO::FETCH_ASSOC) as $r) $have[$key((string)$r['institution_name'])] = $r;
$official = array_flip(array_map(static fn($p) => $key($p[0]), $all));
$others = array_filter($have, static fn($r, $k) => !isset($official[$k]) && $r['status'] === 'Active', ARRAY_FILTER_USE_BOTH);

/* A logo from the PSU website, saved in uploads/partners. Returns '' when it cannot be read. */
$getLogo = static function (string $file): string {
    if ($file === '' || !function_exists('curl_init')) return '';
    $c = curl_init(LOGOS . $file);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 12, CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => 'Mozilla/5.0 (PSU Internationalization portal)']);
    $data = curl_exec($c);
    $ok = is_string($data) && (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE) === 200 && strlen($data) <= 5 * 1024 * 1024;
    if (!$ok) return '';
    $info = @getimagesizefromstring($data);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png'][$info['mime'] ?? ''] ?? '';
    $dir = __DIR__ . '/uploads/partners';
    if ($ext === '' || (!is_dir($dir) && !@mkdir($dir, 0750, true))) return '';
    $path = 'uploads/partners/' . bin2hex(random_bytes(16)) . '.' . $ext;
    return @file_put_contents(__DIR__ . '/' . $path, $data) === strlen($data) ? $path : '';
};

if ($_SERVER['REQUEST_METHOD'] === 'POST' && hash_equals($_SESSION['addp'], (string)($_POST['t'] ?? ''))) {
    set_time_limit(400);
    $show = array_map('intval', (array)($_POST['show'] ?? []));
    $hide = array_map('intval', (array)($_POST['hide'] ?? []));
    $added = $logos = 0; $noLogo = []; $saved = [];
    try {
        /* logos first, so the database is not kept waiting */
        $logoOf = []; $misses = 0;
        foreach ($all as $i => $p) {
            if ($p[6] === '' || isset($have[$key($p[0])]) || !in_array('logo_path', $columns, true)) continue;
            $logoOf[$i] = $misses < 3 ? $getLogo($p[6]) : '';       // no internet: stop trying after 3
            if ($logoOf[$i] === '') { $misses++; $noLogo[] = $p[0]; } else { $misses = 0; $logos++; $saved[] = $logoOf[$i]; }
        }
        $pdo->beginTransaction();
        $findC = $pdo->prepare("SELECT id FROM countries WHERE LOWER(country_name) = LOWER(?) ORDER BY (LOWER(status) = 'active') DESC, id LIMIT 1");
        $findA = $pdo->prepare('SELECT id FROM agreement_types WHERE agreement_name = ? LIMIT 1');
        foreach ($all as $i => [$name, $country, $agreement, $says, $areas, $web, , $source]) {
            if (isset($have[$key($name)])) continue;
            $findC->execute([$country]);
            $countryId = (int)$findC->fetchColumn();
            if ($countryId === 0) {
                $pdo->prepare("INSERT INTO countries (country_name, status) VALUES (?, 'Active')")->execute([$country]);
                $countryId = (int)$pdo->lastInsertId();
            }
            $findA->execute([$agreement]);
            $row = [
                'institution_name'    => $name,
                'country_id'          => $countryId,
                'agreement_type_id'   => $agreement !== '' ? ($findA->fetchColumn() ?: null) : null,
                'collaboration_areas' => json_encode($areas),
                'profile_photos'      => '[]',
                'status'              => in_array($i, $show, true) ? 'Active' : 'Inactive',
                'notes'               => $says . '. Source: ' . $source . '. The expiry date is not on the PSU website, so please add it from the signed copy.',
                'website_url'         => $web !== '' ? $web : null,
                'logo_path'           => ($logoOf[$i] ?? '') !== '' ? $logoOf[$i] : null,
            ];
            $row = array_intersect_key($row, array_flip($columns));
            $pdo->prepare('INSERT INTO partners (`' . implode('`,`', array_keys($row)) . '`) VALUES (' . rtrim(str_repeat('?,', count($row)), ',') . ')')->execute(array_values($row));
            $added++;
        }
        $hidden = 0;
        foreach ($others as $r) if (in_array((int)$r['id'], $hide, true)) {
            $pdo->prepare("UPDATE partners SET status = 'Inactive' WHERE id = ?")->execute([$r['id']]);
            $hidden++;
        }
        $pdo->commit();
        $_SESSION['addp_msg'] = [true, "$added partners added, $logos logos saved" . ($hidden ? ", $hidden hidden from the website." : '.'), $noLogo];
    } catch (Throwable $x) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        foreach ($saved as $f) @unlink(__DIR__ . '/' . $f);
        $_SESSION['addp_msg'] = [false, 'Nothing was added. ' . $x->getMessage(), []];
    }
    header('Location: add_partners.php');
    exit;
}
$msg = $_SESSION['addp_msg'] ?? null; unset($_SESSION['addp_msg']);
$left = count(array_filter($all, static fn($p) => !isset($have[$key($p[0])])));

$table = static function (array $list, int $from, bool $tick) use ($e, $have, $key): void { ?>
<table><thead><tr><th>On website</th><th>Partner</th><th>Agreement</th></tr></thead><tbody>
<?php foreach ($list as $i => $p): $r = $have[$key($p[0])] ?? null; $n = $from + $i; ?>
<tr><td><?php if ($r): ?><small>Already added</small><?php else: ?><input type="checkbox" id="p<?= $n ?>" name="show[]" value="<?= $n ?>"<?= $tick ? ' checked' : '' ?>><?php endif; ?></td>
<td><label for="p<?= $n ?>"><b><?= $e($p[0]) ?></b></label><small><?= $e($p[1]) ?></small></td>
<td><?= $e($p[2] !== '' ? $p[2] : 'Not given') ?><small><?= $e($p[3]) ?></small><small>From <?= $e($p[7]) ?></small></td></tr>
<?php endforeach; ?></tbody></table>
<?php };
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Add PSU partners</title>
<style>*{box-sizing:border-box}body{font:16px/1.55 Inter,"Segoe UI",system-ui,sans-serif;max-width:880px;margin:0 auto;padding:32px 20px 110px;color:#14254f;background:#fcfcfd}h1{margin:0 0 4px;font-size:1.7rem}h2{margin:28px 0 4px;font-size:1.2rem}p{margin:0 0 12px;color:#566079}table{width:100%;border-collapse:separate;border-spacing:0;overflow:hidden;border:1px solid #dce1ea;border-radius:16px;background:#fff}th{padding:11px 14px;background:#2f529f;color:#fff;text-align:left;font-size:.9rem}td{padding:10px 14px;border-top:1px solid #e8ebf2;vertical-align:top;font-size:.94rem}td:first-child,th:first-child{width:106px;text-align:center}td:last-child{width:42%}b{display:block;overflow-wrap:anywhere}small{display:block;color:#566079;font-size:.85rem}label{cursor:pointer}input{width:20px;height:20px;margin:3px 0;accent-color:#2f529f}button,.go{display:inline-block;padding:12px 24px;border:0;border-radius:99px;background:#2f529f;color:#fff;font:700 1rem/1.25 inherit;font-family:inherit;text-decoration:none;cursor:pointer}button:hover,.go:hover{background:#14254f}button:disabled{opacity:.6}.msg{padding:12px 18px;border-radius:14px;background:#e9c45c;color:#14254f;font-weight:600}.msg.bad{background:#fbe9e7;color:#8c1d18}.bar{position:fixed;inset:auto 0 0;padding:14px 20px;border-top:3px solid #e9c45c;background:#fff;text-align:center}@media(max-width:560px){td:first-child,th:first-child{width:76px;padding-inline:6px}td:last-child{width:38%}}</style></head><body>
<h1>Add PSU partners</h1>
<p>From the official PSU website, checked December 25, 2026. A tick means the partner shows on your public website. You can change it later in Admin, Partner Institutions.</p>
<?php if ($msg): ?><p class="msg<?= $msg[0] ? '' : ' bad' ?>" role="status"><?= $e($msg[1]) ?><?php if ($msg[2]): ?><br>No logo was saved for: <?= $e(implode(', ', $msg[2])) ?>. Add them in Partner Institutions.<?php endif; ?></p><?php endif; ?>
<form method="post" onsubmit="var b=this.querySelector('button');b.disabled=true;b.textContent='Adding, please wait...'"><input type="hidden" name="t" value="<?= $e($_SESSION['addp']) ?>">
<h2>Current partners (<?= count($current) ?>)</h2><p>Signed or listed from 2022 to 2026.</p><?php $table($current, 0, true); ?>
<h2>Older partners (<?= count($past) ?>)</h2><p>The term has ended, is ending in 2026, or has no date. They are added but hidden. Tick the ones that were renewed.</p><?php $table($past, count($current), false); ?>
<?php if ($others && $left): ?><h2>Not on the PSU website (<?= count($others) ?>)</h2><p>These are already in your system. Tick the test ones you want to hide from the website.</p>
<table><thead><tr><th>Hide</th><th>Partner</th></tr></thead><tbody><?php foreach ($others as $r): ?><tr><td><input type="checkbox" id="h<?= (int)$r['id'] ?>" name="hide[]" value="<?= (int)$r['id'] ?>"></td><td style="width:auto"><label for="h<?= (int)$r['id'] ?>"><b><?= $e($r['institution_name']) ?></b></label><small><?= $e($r['country_name']) ?></small></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
<div class="bar"><?php if ($left): ?><button>Add <?= $left ?> partners</button><?php else: ?>All partners are in the system. Delete add_partners.php now. &nbsp; <a class="go" href="admin/dashboard.php?page=partners">Open Partner Institutions</a><?php endif; ?></div>
</form></body></html>