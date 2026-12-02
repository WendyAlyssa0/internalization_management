<?php
/**
 * admin/file.php?path=uploads/... : opens an uploaded file for Internationalization Office staff.
 *
 * Applicant and participant files (uploads/user_docs, documents, post_program, inbound,
 * passports) are blocked from direct access by uploads/.htaccess, so admin pages link
 * here instead. Only logged-in staff get through (staff_guard.php), and only files
 * inside uploads/ are served.
 */
require_once __DIR__ . '/staff_guard.php';

$rel = str_replace('\\', '/', ltrim(trim((string)($_GET['path'] ?? '')), '/\\'));
$root = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads');
$full = ($rel !== '' && strpos($rel, '..') === false && str_starts_with($rel, 'uploads/'))
    ? realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel))
    : false;

if (!$root || !$full || !str_starts_with($full, $root . DIRECTORY_SEPARATOR) || !is_file($full)) {
    http_response_code(404);
    exit('File not found.');
}

$inlineTypes = [
    'pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
    'gif' => 'image/gif', 'webp' => 'image/webp', 'txt' => 'text/plain',
];
$ext = strtolower(pathinfo($full, PATHINFO_EXTENSION));
$mime = $inlineTypes[$ext] ?? 'application/octet-stream';
$disposition = isset($inlineTypes[$ext]) ? 'inline' : 'attachment';
$name = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($full));

while (ob_get_level() > 0) ob_end_clean();
header('Content-Type: ' . $mime);
header('Content-Disposition: ' . $disposition . '; filename="' . $name . '"');
header('Content-Length: ' . filesize($full));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($full);
exit;
