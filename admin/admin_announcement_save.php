<?php
/**
 * admin/admin_announcement_save.php: saves the "New / Edit announcement" form of admin_announcements.php.
 * POST, logged in, allowed to manage announcements, valid CSRF token. Answers with JSON {ok, message}.
 */
require_once __DIR__ . '/admin_staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/admin_role_helpers.php';

function announcementReply(bool $ok, string $message, int $code = 200): void
{
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code($code);
    header('Content-Type: application/json');
    exit(json_encode(['ok' => $ok, 'message' => $message]));
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') announcementReply(false, 'Invalid request.', 405);
if (!canManageAnnouncements()) announcementReply(false, 'You do not have permission to manage announcements.', 403);
if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) announcementReply(false, 'The file is too big for this server.', 413);
if (!hash_equals((string)($_SESSION['csrf_token'] ?? ''), (string)($_POST['csrf_token'] ?? ''))) {
    announcementReply(false, 'Your session ended. Refresh the page and try again.', 403);
}

$id     = (int)($_POST['id'] ?? 0);
$title  = trim((string)($_POST['title'] ?? ''));
$text   = trim((string)($_POST['announcement'] ?? ''));
$from   = (string)($_POST['publish_date'] ?? '');
$until  = (string)($_POST['expiry_date'] ?? '');
$status = ($_POST['status'] ?? '') === 'completed' ? 'completed' : 'ongoing';
$isDate = static fn(string $d): bool => ($x = DateTime::createFromFormat('!Y-m-d', $d)) && $x->format('Y-m-d') === $d;

if ($title === '' || $text === '')              announcementReply(false, 'Add a title and the text.', 422);
if (mb_strlen($title) > 255)                    announcementReply(false, 'The title is too long (255 letters at most).', 422);
if (mb_strlen($text) > 5000)                    announcementReply(false, 'The text is too long (5,000 letters at most).', 422);
if (!$isDate($from) || !$isDate($until))        announcementReply(false, 'Add the posting date and the expiry date.', 422);
if ($until < $from)                             announcementReply(false, 'The expiry date cannot be earlier than the posting date.', 422);

/* The file: PDF, Word, JPG or PNG, up to 10 MB. The name on the server is made here, never taken from the visitor. */
$path = null;
$file = $_FILES['attachment'] ?? null;
if ($file && $file['error'] !== UPLOAD_ERR_NO_FILE) {
    if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > 10 * 1024 * 1024) announcementReply(false, 'The file could not be uploaded. It must be 10 MB or smaller.', 422);
    $ext   = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
    $types = [
        'pdf' => ['application/pdf'], 'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'],
        'doc' => ['application/msword', 'application/x-ole-storage', 'application/CDFV2', 'application/octet-stream'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
    ];
    if (!isset($types[$ext]) || !in_array((new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']), $types[$ext], true)) {
        announcementReply(false, 'The file must be a PDF, Word, JPG or PNG.', 422);
    }
    $dir = __DIR__ . '/../uploads/announcements/';
    $name = bin2hex(random_bytes(12)) . '.' . $ext;
    if ((!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) || !move_uploaded_file($file['tmp_name'], $dir . $name)) {
        announcementReply(false, 'The file could not be saved on the server.', 500);
    }
    $path = 'uploads/announcements/' . $name;
}
$remove = static function (?string $p): void {
    if ($p && preg_match('~^uploads/announcements/[A-Za-z0-9._ -]+$~', $p) && !str_contains($p, '..')) @unlink(__DIR__ . '/../' . $p);
};

try {
    $pdo = db();
    if ($id > 0) {
        $st = $pdo->prepare('SELECT attachment_path FROM announcements WHERE id = ?');
        $st->execute([$id]);
        $old = $st->fetch(PDO::FETCH_ASSOC);
        if (!$old) {
            $remove($path);
            announcementReply(false, 'This announcement does not exist anymore.', 404);
        }
        $pdo->prepare('UPDATE announcements SET title = ?, announcement = ?, publish_date = ?, expiry_date = ?, status = ?, attachment_path = COALESCE(?, attachment_path) WHERE id = ?')
            ->execute([$title, $text, $from, $until, $status, $path, $id]);
        if ($path) $remove($old['attachment_path']);          // the new file takes its place
        adminLog($pdo, 'update_announcement', 'Announcement #' . $id . ' updated');
        announcementReply(true, 'Announcement updated.');
    }
    $pdo->prepare('INSERT INTO announcements (title, announcement, publish_date, expiry_date, attachment_path, status, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$title, $text, $from, $until, $path, $status, (int)$_SESSION['user_id']]);
    adminLog($pdo, 'create_announcement', 'Announcement #' . $pdo->lastInsertId() . ' created');
    announcementReply(true, 'Announcement published.');
} catch (Throwable $e) {
    error_log('announcement save: ' . $e->getMessage());
    $remove($path);
    announcementReply(false, 'The announcement could not be saved. Please try again.', 500);
}
