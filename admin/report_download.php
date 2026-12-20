<?php
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only

/*
 * S35: Accreditation report downloads (buttons on the admin Home page, reports.php).
 *   ?type=evaluation  Evaluation Report      (PDF)
 *   ?type=narrative   Narrative Report       (PDF)
 *   ?type=pictures    Pictures/Documentation (ZIP)
 *
 * Runs on its own, NOT through dashboard.php: the dashboard adds HTML around every page,
 * which would corrupt a PDF or ZIP.
 *
 * - PDF: uses Dompdf when it is installed (composer require dompdf/dompdf). Without it,
 *   the same report opens as a printable page and the browser's "Save as PDF" dialog appears.
 * - Tables and columns are detected, not assumed, so a different column name no longer
 *   breaks a report; a missing table just shows "no entries".
 */

require_once __DIR__ . '/../config/auth_middleware.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/role_helpers.php';

requireLogin();

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!(canManageActivities() || isAdmin())) {
    http_response_code(403);
    exit('Forbidden');
}

$pdo  = db();
$type = (string)($_GET['type'] ?? '');

$autoload = __DIR__ . '/../vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
}
$hasDompdf = class_exists('Dompdf\\Dompdf');

function hh($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

/* ---------- Schema helpers ---------- */
function rdColumns(PDO $pdo, string $table): array
{
    static $cache = [];
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) return [];
    if (!array_key_exists($table, $cache)) {
        try {
            $cache[$table] = array_map('strtolower', $pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN));
        } catch (PDOException $e) {
            $cache[$table] = [];   // table does not exist
        }
    }
    return $cache[$table];
}
function rdPick(array $cols, array $candidates): ?string
{
    foreach ($candidates as $c) {
        if (in_array($c, $cols, true)) return $c;
    }
    return null;
}
function rdCount(PDO $pdo, string $sql): int
{
    try { return (int)$pdo->query($sql)->fetchColumn(); }
    catch (PDOException $e) { error_log('report_download: ' . $e->getMessage()); return 0; }
}
function rdRows(PDO $pdo, string $sql): array
{
    try { return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC); }
    catch (PDOException $e) { error_log('report_download: ' . $e->getMessage()); return []; }
}
function rdDate($v): string
{
    $ts = $v ? strtotime((string)$v) : false;
    return $ts ? date('F j, Y', $ts) : '';
}

/* ---------- Output ---------- */
function pdfShell(string $title, string $body): string
{
    return '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>' . hh($title) . '</title><style>
        @page { size: A4; margin: 18mm 16mm; }
        body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 11px; color: #0f172a; }
        .head { border-bottom: 3px solid #1d3f93; padding-bottom: 8px; margin-bottom: 14px; }
        .head h1 { font-size: 16px; margin: 0; color: #0c1f4a; }
        .head h2 { font-size: 13px; margin: 4px 0 0; color: #1d3f93; }
        .head p { margin: 4px 0 0; color: #64748b; font-size: 10px; }
        h3 { font-size: 12.5px; margin: 18px 0 6px; color: #0c1f4a; }
        small, .muted { color: #64748b; }
        table { width: 100%; border-collapse: collapse; margin-top: 6px; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: left; vertical-align: top; }
        th { background: #eef3fb; color: #0c1f4a; }
        td.num, th.num { text-align: right; }
        .entry { padding: 10px 0; border-bottom: 1px solid #e2e8f0; page-break-inside: avoid; }
        .entry h3 { margin: 0 0 2px; }
        .entry p { margin: 6px 0 0; line-height: 1.55; }
        .print-bar { position: sticky; top: 0; background: #1d3f93; color: #fff; padding: 10px 14px; margin: -8px -8px 14px; font-family: Arial, sans-serif; font-size: 13px; }
        .print-bar button { margin-left: 10px; padding: 6px 14px; border: 0; border-radius: 999px; background: #f0b429; color: #0c1f4a; font-weight: bold; cursor: pointer; }
        @media print { .print-bar { display: none; } }
    </style></head><body>
    <div class="head">
        <h1>Pangasinan State University - Internationalization Office</h1>
        <h2>' . hh($title) . '</h2>
        <p>Generated ' . date('F j, Y g:i A') . '</p>
    </div>' . $body . '</body></html>';
}

function streamPdf(string $html, string $filename, bool $hasDompdf): void
{
    if ($hasDompdf) {
        try {
            $pdf = new \Dompdf\Dompdf();
            $pdf->loadHtml($html);
            $pdf->setPaper('A4');
            $pdf->render();
            $pdf->stream($filename, ['Attachment' => true]);
            exit;
        } catch (Throwable $e) {
            error_log('report_download: Dompdf failed: ' . $e->getMessage());
            // fall through to the printable page
        }
    }
    /* No Dompdf: printable page, opens the browser's print / Save as PDF dialog */
    $bar = '<div class="print-bar">Choose <b>Save as PDF</b> in the print window to download this report.'
         . '<button type="button" onclick="window.print()">Print / Save as PDF</button></div>';
    $html = str_replace('<body>', '<body>' . $bar, $html);
    $html = str_replace('</body>', '<script>window.addEventListener("load", function () { setTimeout(function () { window.print(); }, 300); });</script></body>', $html);
    header('Content-Type: text/html; charset=UTF-8');
    echo $html;
    exit;
}

/* ---------- Evaluation Report ---------- */
if ($type === 'evaluation') {
    $passed = "LOWER(TRIM(a.status)) IN ('approved', 'traveling', 'completed')";

    $totals = [
        'Partner institutions' => rdCount($pdo, "SELECT COUNT(*) FROM partners"),
        'Programs'             => rdCount($pdo, "SELECT COUNT(*) FROM programs"),
        'Applications'         => rdCount($pdo, "SELECT COUNT(*) FROM applications"),
        'Approved participants (approved, traveling, completed)' => rdCount($pdo, "SELECT COUNT(*) FROM applications a WHERE $passed"),
    ];

    $appCols  = rdColumns($pdo, 'applications');
    $hasMob   = in_array('mobility_type', $appCols, true);
    $mobExpr  = $hasMob ? "COALESCE(NULLIF(TRIM(a.mobility_type), ''), 'Not set')" : "'Not set'";

    $mobility = rdRows($pdo, "
        SELECT COALESCE(NULLIF(TRIM(u.account_type), ''), 'Unknown') AS account_type, $mobExpr AS direction, COUNT(*) AS cnt
        FROM applications a
        LEFT JOIN users u ON a.applicant_id = u.id
        WHERE $passed
        GROUP BY account_type, direction
        ORDER BY account_type, direction
    ");

    $statuses = rdRows($pdo, "
        SELECT $mobExpr AS direction, COALESCE(NULLIF(TRIM(a.status), ''), 'submitted') AS status, COUNT(*) AS cnt
        FROM applications a
        GROUP BY direction, status
        ORDER BY direction, status
    ");

    $partnersByCountry = rdRows($pdo, "
        SELECT COALESCE(c.country_name, 'Not set') AS country, COUNT(*) AS cnt
        FROM partners pa
        LEFT JOIN countries c ON c.id = pa.country_id
        GROUP BY country
        ORDER BY cnt DESC, country
    ");

    $body = '<h3>Overview</h3><table><tr><th>Metric</th><th class="num">Total</th></tr>';
    foreach ($totals as $label => $n) {
        $body .= '<tr><td>' . hh($label) . '</td><td class="num">' . number_format($n) . '</td></tr>';
    }
    $body .= '</table>';

    $body .= '<h3>Approved Mobility by Participant Type</h3>';
    if ($mobility) {
        $body .= '<table><tr><th>Participant type</th><th>Direction</th><th class="num">Count</th></tr>';
        foreach ($mobility as $r) {
            $body .= '<tr><td>' . hh(ucfirst((string)$r['account_type'])) . '</td><td>' . hh(ucfirst((string)$r['direction']))
                   . '</td><td class="num">' . (int)$r['cnt'] . '</td></tr>';
        }
        $body .= '</table>';
    } else {
        $body .= '<p class="muted">No approved participants yet.</p>';
    }

    $body .= '<h3>Applications by Direction and Status</h3>';
    if ($statuses) {
        $body .= '<table><tr><th>Direction</th><th>Status</th><th class="num">Count</th></tr>';
        foreach ($statuses as $r) {
            $body .= '<tr><td>' . hh(ucfirst((string)$r['direction'])) . '</td><td>' . hh(ucfirst(str_replace('_', ' ', (string)$r['status'])))
                   . '</td><td class="num">' . (int)$r['cnt'] . '</td></tr>';
        }
        $body .= '</table>';
    } else {
        $body .= '<p class="muted">No applications yet.</p>';
    }

    if ($partnersByCountry) {
        $body .= '<h3>Partner Institutions by Country</h3><table><tr><th>Country</th><th class="num">Partners</th></tr>';
        foreach ($partnersByCountry as $r) {
            $body .= '<tr><td>' . hh($r['country']) . '</td><td class="num">' . (int)$r['cnt'] . '</td></tr>';
        }
        $body .= '</table>';
    }

    streamPdf(pdfShell('Evaluation Report', $body), 'evaluation_report_' . date('Ymd') . '.pdf', $hasDompdf);
}

/* ---------- Narrative Report ----------
   Weekly reports come from activity_monitoring (Student Mobility › Activity Reports):
   student_id (users.id), week_number, report, supervisor_feedback, progress, status, created_at.
   Older installs with an activity_reports table are included too. */
if ($type === 'narrative') {
    $body  = '';
    $found = 0;

    $am = rdColumns($pdo, 'activity_monitoring');
    if ($am) {
        $col = static fn(string $c, string $fallback = 'NULL') => in_array($c, $am, true) ? "am.`$c`" : $fallback;
        $rows = rdRows($pdo, "
            SELECT am.student_id,
                   TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS name,
                   u.account_type,
                   " . $col('week_number') . " AS week_number,
                   " . $col('report', "''") . " AS report,
                   " . $col('supervisor_feedback', "''") . " AS feedback,
                   " . $col('progress', '0') . " AS progress,
                   " . $col('status', "''") . " AS status,
                   " . $col('created_at') . " AS created_at
            FROM activity_monitoring am
            LEFT JOIN users u ON u.id = am.student_id
            ORDER BY name, am.student_id, week_number, created_at
        ");

        if ($rows) {
            $found += count($rows);
            $statusOf = static function (array $r): string {
                $s = strtolower(trim((string)$r['status']));
                $p = (int)$r['progress'];
                return ($s === 'completed' || $p >= 100) ? 'Completed' : ($s === 'delayed' ? 'Delayed' : 'Ongoing');
            };
            $byPerson = [];
            foreach ($rows as $r) $byPerson[(int)$r['student_id']][] = $r;
            $counts = ['Ongoing' => 0, 'Completed' => 0, 'Delayed' => 0];
            foreach ($rows as $r) $counts[$statusOf($r)]++;

            $body .= '<h3>Summary</h3><table><tr><th>Participants</th><th class="num">Weekly reports</th><th class="num">Ongoing</th><th class="num">Completed</th><th class="num">Delayed</th></tr>'
                   . '<tr><td>' . count($byPerson) . '</td><td class="num">' . count($rows) . '</td><td class="num">' . $counts['Ongoing']
                   . '</td><td class="num">' . $counts['Completed'] . '</td><td class="num">' . $counts['Delayed'] . '</td></tr></table>';

            foreach ($byPerson as $list) {
                $first  = $list[0];
                $latest = end($list);
                $name   = trim((string)$first['name']) !== '' ? $first['name'] : 'Unknown participant';
                $body  .= '<h3 style="margin-top:22px;border-bottom:2px solid #f0b429;padding-bottom:4px">' . hh($name)
                        . (trim((string)$first['account_type']) !== '' ? ' <small>(' . hh(ucfirst((string)$first['account_type'])) . ')</small>' : '')
                        . ' <small>· ' . count($list) . ' report' . (count($list) === 1 ? '' : 's') . ' · latest progress ' . max(0, min(100, (int)$latest['progress'])) . '% · ' . hh($statusOf($latest)) . '</small></h3>';
                foreach ($list as $r) {
                    $meta = array_filter([
                        $r['week_number'] !== null && $r['week_number'] !== '' ? 'Week ' . $r['week_number'] : '',
                        rdDate($r['created_at']),
                        max(0, min(100, (int)$r['progress'])) . '% · ' . $statusOf($r),
                    ]);
                    $body .= '<div class="entry"><small><b>' . hh(implode(' · ', $meta)) . '</b></small>'
                           . (trim((string)$r['report']) !== '' ? '<p>' . nl2br(hh($r['report'])) . '</p>' : '<p class="muted">No report written.</p>')
                           . (trim((string)$r['feedback']) !== '' ? '<p><b>Supervisor feedback:</b> ' . nl2br(hh($r['feedback'])) . '</p>' : '')
                           . '</div>';
                }
            }
        }
    }

    /* Older table, if this installation has one */
    $cols = rdColumns($pdo, 'activity_reports');
    $tCol = rdPick($cols, ['title', 'activity_title', 'report_title', 'activity_name', 'name']);
    $nCol = rdPick($cols, ['narrative', 'narrative_report', 'description', 'summary', 'content', 'details', 'report', 'remarks']);
    $dCol = rdPick($cols, ['activity_date', 'date', 'event_date', 'start_date', 'submitted_at', 'created_at']);
    if ($cols && ($tCol || $nCol)) {
        $old = rdRows($pdo, 'SELECT ' . ($tCol ? "`$tCol`" : "'Activity'") . ' AS title, ' . ($nCol ? "`$nCol`" : "''") . ' AS narrative, '
                          . ($dCol ? "`$dCol`" : 'NULL') . ' AS report_date FROM activity_reports ORDER BY ' . ($dCol ? "`$dCol` DESC" : '1'));
        if ($old) {
            $found += count($old);
            $body .= '<h3 style="margin-top:22px">Activities</h3>';
            foreach ($old as $r) {
                $body .= '<div class="entry"><h3>' . hh($r['title'] ?: 'Activity') . '</h3><small>' . hh(rdDate($r['report_date'])) . '</small>'
                       . (trim((string)$r['narrative']) !== '' ? '<p>' . nl2br(hh($r['narrative'])) . '</p>' : '') . '</div>';
            }
        }
    }

    if (!$found) {
        $body = '<p class="muted">No weekly reports yet. They appear here once participants submit reports (Student Mobility › Activity Reports).</p>';
    }

    streamPdf(pdfShell('Narrative Report', $body), 'narrative_report_' . date('Ymd') . '.pdf', $hasDompdf);
}

/* ---------- Pictures / Documentation ZIP ---------- */
if ($type === 'pictures') {
    if (!class_exists('ZipArchive')) {
        http_response_code(500);
        exit('ZIP downloads need the PHP "zip" extension. In XAMPP, open php.ini, remove the ; before extension=zip, then restart Apache.');
    }
    $projectRoot = realpath(__DIR__ . '/..');
    $uploadsDir  = realpath(__DIR__ . '/../uploads');
    if ($projectRoot === false || $uploadsDir === false) {
        http_response_code(500);
        exit('Uploads folder not found.');
    }

    /* Tables that can hold pictures, and the columns their paths may be in */
    $sources = [
        'activity_monitoring'      => ['photo_path', 'image_path', 'attachment_path', 'attachment', 'file_path', 'proof_path', 'photo', 'photos'],
        'activity_reports'         => ['photo_path', 'image_path', 'picture', 'photo', 'photos', 'file_path', 'attachment_path'],
        'activity_report_photos'   => ['file_path', 'photo_path', 'image_path'],
        'activity_photos'          => ['file_path', 'photo_path', 'image_path'],
        'post_program_submissions' => ['file_path'],
        'documents'                => ['file_path'],
        'announcements'            => ['image_path', 'photo_path', 'image', 'file_path'],
    ];
    $isImage = static fn(string $p): bool => (bool)preg_match('~\.(jpe?g|png|gif|webp)$~i', $p);

    /* Accept "uploads/x.jpg" (as the portals save it) and "x.jpg" (relative to uploads) */
    $resolve = static function (string $stored) use ($projectRoot, $uploadsDir): ?string {
        $rel = ltrim(str_replace('\\', '/', trim($stored)), '/');
        if ($rel === '' || preg_match('~(^|/)\.\.(/|$)~', $rel)) return null;
        foreach ([$projectRoot . '/' . $rel, $uploadsDir . '/' . preg_replace('~^uploads/~', '', $rel)] as $try) {
            $full = realpath($try);
            if ($full && str_starts_with($full, $uploadsDir . DIRECTORY_SEPARATOR) && is_file($full)) return $full;
        }
        return null;
    };

    $files = [];
    foreach ($sources as $table => $candidates) {
        $cols = rdColumns($pdo, $table);
        if (!$cols) continue;
        foreach ($candidates as $col) {
            if (!in_array($col, $cols, true)) continue;
            foreach (rdRows($pdo, "SELECT `$col` AS p FROM `$table` WHERE `$col` IS NOT NULL AND `$col` <> ''") as $r) {
                /* A column may hold several paths (JSON list or comma separated) */
                $raw  = (string)$r['p'];
                $list = json_decode($raw, true);
                $list = is_array($list) ? $list : preg_split('/[,;\n]+/', $raw);
                foreach ($list as $one) {
                    $one = is_string($one) ? trim($one) : '';
                    if ($one === '' || !$isImage($one)) continue;
                    if ($full = $resolve($one)) $files[$full] = $table;
                }
            }
        }
    }

    $tmp = tempnam(sys_get_temp_dir(), 'doc');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
        http_response_code(500);
        exit('Could not create the ZIP file.');
    }
    $i = 0;
    foreach ($files as $full => $table) {
        $zip->addFile($full, $table . '/' . str_pad((string)(++$i), 3, '0', STR_PAD_LEFT) . '_' . basename($full));
    }
    if ($i === 0) {
        $zip->addFromString('README.txt', "No pictures or documentation found.\r\nPictures come from activity reports, post-program submissions and announcements (JPG, PNG, GIF or WEBP).");
    }
    $zip->close();

    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="documentation_' . date('Ymd') . '.zip"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    unlink($tmp);
    exit;
}

http_response_code(400);
echo 'Unknown report type.';