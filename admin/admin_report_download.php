<?php
require_once __DIR__ . '/admin_staff_guard.php'; // user portal boundary: admin portal staff only

/*
 * The files of the Reports page (admin_reports.php).
 *   ?type=mobility|participants|programs|partners|campus|evaluation|narrative|pictures
 *   &as=pdf|excel (pictures: always a ZIP)   &campus=10&year=2026-2027&dir=Outbound&group=Faculty
 *
 * Runs on its own, NOT through admin_dashboard.php: the dashboard adds HTML around every page,
 * which would break a file. What is inside each report: admin/admin_report_data.php.
 * PDF: uses Dompdf when it is installed (composer require dompdf/dompdf). Without it, the
 * report opens as a page to print, and the browser can save it as PDF.
 */

require_once __DIR__ . '/../config/auth_middleware.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/admin_report_data.php';

requireLogin();

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!canDownloadReports()) {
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

/* ---------- Output ---------- */
function pdfShell(string $title, string $info, string $body, bool $wide = false): string
{
    return '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>' . hh($title) . '</title><link rel="stylesheet" href="../asset/css/shared/font.css"><style>
        @page { size: A4' . ($wide ? ' landscape' : '') . '; margin: 18mm 16mm; }
        body { font-family: \'PSU Font\', DejaVu Sans, sans-serif; font-size: 11px; color: #0f172a; }
        .head { border-bottom: 3px solid #2f529f; padding-bottom: 8px; margin-bottom: 14px; }
        .head h1 { font-size: 16px; margin: 0; color: #14254f; }
        .head h2 { font-size: 13px; margin: 4px 0 0; color: #2f529f; }
        .head p { margin: 4px 0 0; color: #64748b; font-size: 10px; }
        h3 { font-size: 12.5px; margin: 18px 0 6px; color: #14254f; }
        small, .muted { color: #64748b; }
        table { width: 100%; border-collapse: collapse; margin-top: 6px; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: left; vertical-align: top; }
        th { background: #eef3fb; color: #14254f; }
        td.num, th.num { text-align: right; }
        .entry { padding: 10px 0; border-bottom: 1px solid #e2e8f0; page-break-inside: avoid; }
        .entry h3 { margin: 0 0 2px; }
        .entry p { margin: 6px 0 0; line-height: 1.55; }
        .print-bar { position: sticky; top: 0; background: #2f529f; color: #fff; padding: 10px 14px; margin: -8px -8px 14px; font-size: 13px; }
        .print-bar button { margin-left: 10px; padding: 6px 14px; border: 0; border-radius: 999px; background: #e9c45c; color: #14254f; font-weight: bold; cursor: pointer; }
        @media print { .print-bar { display: none; } }
    </style></head><body>
    <div class="head">
        <h1>Pangasinan State University - Internationalization Office</h1>
        <h2>' . hh($title) . '</h2>
        <p>' . hh($info) . '. Made on ' . date('F j, Y g:i A') . '</p>
    </div>' . $body . '</body></html>';
}

function streamPdf(string $html, string $filename, bool $hasDompdf, bool $wide = false): void
{
    if ($hasDompdf) {
        try {
            $maker = 'Dompdf\\Dompdf';   // an extra library; without it the page below opens the print window
            $pdf = new $maker();
            $pdf->loadHtml($html);
            $pdf->setPaper('A4', $wide ? 'landscape' : 'portrait');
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

/* ---------- The file ---------- */
$filters = reportFilters($_GET);
$info    = reportFilterText($pdo, $filters);
if (!isset(reportList()[$type])) {
    http_response_code(400);
    exit('Unknown report type.');
}
$file = strtolower(str_replace([' ', '-'], '_', $type)) . '_report_' . date('Ymd');

if ($type === 'pictures') {
    if (!class_exists('ZipArchive')) {
        http_response_code(500);
        exit('ZIP downloads need the PHP "zip" extension. In XAMPP, open php.ini, remove the ; before extension=zip, then restart Apache.');
    }
    $tmp = tempnam(sys_get_temp_dir(), 'doc');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
        http_response_code(500);
        exit('Could not create the ZIP file.');
    }
    $i = 0;
    foreach (reportPictures($pdo, $filters) as $full => $table) {
        $zip->addFile($full, $table . '/' . str_pad((string)(++$i), 3, '0', STR_PAD_LEFT) . '_' . basename($full));
    }
    if ($i === 0) $zip->addFromString('README.txt', "No pictures found.\r\nPictures come from activity reports, post-program files and announcements (JPG, PNG, GIF or WEBP).");
    $zip->close();
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="photos_' . date('Ymd') . '.zip"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    unlink($tmp);
    exit;
}

$report = reportGet($pdo, $type, $filters);
if (($_GET['as'] ?? 'pdf') === 'excel') reportExcel($report, $info, $file);

$body = '';
$wide = false;
foreach ($report['tables'] as [$heading, $columns, $rows]) {
    $body .= '<h3>' . hh($heading) . ' <small>(' . count($rows) . ')</small></h3>';
    if (!$rows) { $body .= '<p class="muted">Nothing yet.</p>'; continue; }
    if ($type === 'narrative') {   // long text: one block for each weekly report
        foreach ($rows as [$name, $campus, $program, $week, $date, $progress, $status, $text, $reply]) {
            $body .= '<div class="entry"><h3>' . hh($name) . '</h3><small>' . hh(implode(', ', array_filter([$campus, $program, 'Week ' . $week, $date, $progress, $status]))) . '</small>'
                   . '<p>' . ($text !== '' ? nl2br(hh($text)) : 'No report written.') . '</p>' . ($reply !== '' ? '<p><b>Reply of the office:</b> ' . nl2br(hh($reply)) . '</p>' : '') . '</div>';
        }
        continue;
    }
    $wide  = $wide || count($columns) > 7;
    $body .= '<table><thead><tr>' . implode('', array_map(static fn($c) => '<th>' . hh($c) . '</th>', $columns)) . '</tr></thead><tbody>';
    foreach ($rows as $row) $body .= '<tr>' . implode('', array_map(static fn($v) => '<td' . (is_int($v) ? ' class="num"' : '') . '>' . hh($v) . '</td>', $row)) . '</tr>';
    $body .= '</tbody></table>';
}
streamPdf(pdfShell($report['title'], $info, $body, $wide), $file . '.pdf', $hasDompdf, $wide);
