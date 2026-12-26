<?php
/**
 * admin/admin_open_file.php?path=uploads/... : opens an uploaded file for Internationalization Office staff.
 *
 * Applicant and participant files (uploads/user_docs, documents, post_program, inbound,
 * passports) are blocked from direct access by uploads/.htaccess, so admin pages link
 * here instead. Only logged-in staff get through (admin_staff_guard.php), and only files
 * inside uploads/ are served.
 */
require_once __DIR__ . '/admin_staff_guard.php';

$rel = str_replace('\\', '/', ltrim(trim((string)($_GET['path'] ?? '')), '/\\'));
$root = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads');
$full = ($rel !== '' && strpos($rel, '..') === false && str_starts_with($rel, 'uploads/'))
    ? realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel))
    : false;

if (!$root || !$full || !str_starts_with($full, $root . DIRECTORY_SEPARATOR) || !is_file($full)) {
    http_response_code(404);
    exit('File not found.');
}

/* A Campus Coordinator opens only the files of their own campus. A file that belongs to nobody
   (a form, a photo of an announcement) opens for all staff. */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/admin_role_helpers.php';
if (adminCampusId() > 0) {
    $personal = [['user_documents', 'file_path'], ['documents', 'file_path'], ['applicant_passports', 'file_path'], ['post_program_submissions', 'file_path'],
                 ['travel_information', 'itinerary_path'], ['inbound_participants', 'narrative_report_path'], ['inbound_participants', 'evaluation_path']];
    $known = false;
    $mine  = false;
    foreach ($personal as [$fileTable, $fileColumn]) {
        try {
            $owner = db()->prepare("SELECT id FROM $fileTable WHERE REPLACE($fileColumn, '\\\\', '/') = ?");
            $owner->execute([$rel]);
            foreach ($owner->fetchAll(PDO::FETCH_COLUMN) as $fileRow) {
                $known = true;
                $mine  = $mine || adminCampusOwns(db(), $fileTable, (int)$fileRow);
            }
        } catch (Throwable $e) {
            error_log('file campus: ' . $e->getMessage());   // an older database without this table
        }
    }
    $isPersonalFolder = (bool)preg_match('~^uploads/(user_docs|documents|post_program|inbound|passports)/~', $rel);
    if (!$mine && ($known || $isPersonalFolder)) {
        http_response_code(403);
        exit('This file belongs to another campus.');
    }
}

$inlineTypes = [
    'pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
    'gif' => 'image/gif', 'webp' => 'image/webp', 'txt' => 'text/plain',
];
$ext = strtolower(pathinfo($full, PATHINFO_EXTENSION));
$mime = $inlineTypes[$ext] ?? 'application/octet-stream';
$disposition = isset($inlineTypes[$ext]) ? 'inline' : 'attachment';
$name = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($full));

/* An applicant's file: remember who opened it. An application can be approved only after that (admin_application_files.php). */
require_once __DIR__ . '/admin_application_files.php';
adminFileSeen(db(), $rel);

while (ob_get_level() > 0) ob_end_clean();
header('Content-Type: ' . $mime);
header('Content-Disposition: ' . $disposition . '; filename="' . $name . '"');
header('Content-Length: ' . filesize($full));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($full);
exit;
