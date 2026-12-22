<?php
/*
 * download_handler.php
 * Handles ?download_type=template | user_doc | passport | managed_form
 *
 * Location: user/ (same folder as dashboard.php).
 * Include it where $pdo already exists. If $pdo is not set yet it does nothing,
 * so a later include (after the database connection) handles the request.
 * dashboard.php buffers output with ob_start(), so sending the file from here works.
 */
if (!isset($_GET['download_type'])) {
    return;
}

// No database connection yet in this scope: do nothing (a later require will handle it)
if (!isset($pdo) || !($pdo instanceof PDO)) {
    return;
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* ---------- Friendly error page (portal colours) instead of a bare text message ---------- */
if (!function_exists('dlFail')) {
    function dlFail(int $code, string $title, string $text): void
    {
        while (ob_get_level() > 0) { ob_end_clean(); }
        http_response_code($code);
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store');
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $back = $code === 403 ? '../public/user_login.php' : 'dashboard.php?page=' . rawurlencode(is_string($_GET['page'] ?? null) ? $_GET['page'] : 'home');
        $backLabel = $code === 403 ? 'Go to log in' : 'Back to the portal';
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
           . '<title>' . $e($title) . ' · PSU Internationalization</title><style>'
           . 'body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;font-family:Inter,system-ui,sans-serif;color:#0f172a;'
           . 'background:radial-gradient(520px 300px at 100% 0%,rgba(240,180,41,.18),transparent 60%),linear-gradient(160deg,#0c1f4a 0%,#12296b 55%,#1d3f93 120%)}'
           . '.card{max-width:440px;width:100%;background:#fff;border-radius:20px;padding:34px 30px 30px;text-align:center;border-top:5px solid #f0b429;box-shadow:0 30px 60px -20px rgba(0,0,0,.5)}'
           . '.ic{width:64px;height:64px;margin:0 auto 16px;border-radius:50%;display:grid;place-items:center;font:800 1.6rem system-ui;'
           . 'background:linear-gradient(135deg,#0c1f4a,#1d3f93);color:#f0b429;box-shadow:0 0 0 8px rgba(240,180,41,.14)}'
           . 'h1{margin:0 0 8px;font:800 1.3rem "Plus Jakarta Sans",system-ui,sans-serif;color:#0c1f4a}'
           . 'p{margin:0 0 22px;color:#475569;line-height:1.6}'
           . 'a{display:inline-flex;align-items:center;gap:8px;padding:12px 22px;border-radius:10px;background:#f0b429;color:#0c1f4a;font-weight:700;text-decoration:none}'
           . 'a:hover{background:#f6cf6b}a:focus-visible{outline:3px solid #1d3f93;outline-offset:3px}'
           . '</style></head><body><main class="card" role="alert"><div class="ic" aria-hidden="true">!</div>'
           . '<h1>' . $e($title) . '</h1><p>' . $e($text) . '</p>'
           . '<a href="' . $e($back) . '">&larr; ' . $e($backLabel) . '</a></main></body></html>';
        exit;
    }
}

/* ---------- Logged-in user ---------- */
$dlUserId = (int)($_SESSION['user_id'] ?? 0);
if ($dlUserId <= 0) {
    dlFail(403, 'Please log in', 'Your session has ended. Log in again to open this file.');
}

$dlType   = (string)$_GET['download_type'];
$dlRoot   = realpath(__DIR__ . '/..');          // project root (internalization_management)
$dlRel    = null;                               // path stored in the database
$dlName   = null;                               // nice download name
$dlInline = false;                              // open in browser instead of downloading
$dlOnlyIn = null;                               // if set, the file must live in this uploads sub-folder

switch ($dlType) {
    case 'template':
        /* Template of one of the applicant's own applications. Every template is open while the
           application is active (same rule as dashboard.php and the Documents page). */
        $id    = (int)($_GET['id'] ?? 0);
        $appId = (int)($_GET['application'] ?? 0);
        require_once __DIR__ . '/../config/application_documents.php';
        if ($id < 0) {   // travel requirement template
            if ($tt = appDocTravelTemplate($pdo, -$id, $dlUserId, $appId)) { [$dlRel, $dlName] = $tt; }
            break;
        }
        [$tplCols, $tplJoin] = appDocTemplateSql($pdo, 'pr');
        $st = $pdo->prepare("
            SELECT $tplCols,
                   COALESCE(NULLIF(" . prCol('pr', 'requirement_name') . ", ''), r.requirement_name, 'Template') AS requirement_name
            FROM program_requirements pr
            LEFT JOIN requirements r ON r.id = pr.requirement_id
            INNER JOIN applications a ON a.program_id = pr.program_id
            $tplJoin
            WHERE pr.id = ? AND a.applicant_id = ?
              AND (? = 0 OR a.id = ?)
              AND LOWER(TRIM(COALESCE(a.status, ''))) NOT IN ('rejected', 'cancelled', 'canceled', 'withdrawn')
            LIMIT 1
        ");
        $st->execute([$id, $dlUserId, $appId, $appId]);
        if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            /* appDocTemplateSql() names the path column template_file or file_path depending on the schema */
            $dlRel  = $row['template_file'] ?? $row['file_path'] ?? reset($row);
            $dlName = $row['requirement_name'];
        }
        break;

    case 'passport':
        /* The applicant's own passport copy */
        try {
            $st = $pdo->prepare("SELECT file_path FROM applicant_passports WHERE user_id = ? LIMIT 1");
            $st->execute([$dlUserId]);
            $dlRel = $st->fetchColumn() ?: null;
        } catch (PDOException $e) {
            $dlRel = null;
        }
        $dlName   = 'Passport';
        $dlInline = true;
        break;

    case 'user_doc':
        /* The file belongs to one application: match it, or an older row saved before application_id existed */
        $req   = (int)($_GET['req'] ?? $_GET['id'] ?? 0);
        $appId = (int)($_GET['application'] ?? 0);
        require_once __DIR__ . '/../config/application_documents.php';
        [$req, $srcSql] = appDocUploadKey($pdo, $req);   // negative id = travel requirement
        $st  = $pdo->prepare("
            SELECT file_path FROM user_documents
            WHERE user_id = ? AND requirement_id = ?{$srcSql}
              AND (? = 0 OR application_id = ? OR application_id IS NULL)
            ORDER BY (application_id IS NULL) ASC, uploaded_at DESC
            LIMIT 1
        ");
        $st->execute([$dlUserId, $req, $appId, $appId]);
        $dlRel    = $st->fetchColumn() ?: null;
        $dlInline = true;
        break;

    case 'managed_form':
        /* Same rule as dashboard.php: only active forms stored in uploads/forms */
        $id = (int)($_GET['id'] ?? 0);
        $st = $pdo->prepare("SELECT file_path, form_name FROM forms WHERE id = ? AND status = 'active' AND file_path LIKE 'uploads/forms/%' LIMIT 1");
        $st->execute([$id]);
        if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $dlRel  = $row['file_path'];
            $dlName = $row['form_name'];
        }
        $dlOnlyIn = 'forms';
        break;

    default:
        return;
}

if (!is_string($dlRel) || trim($dlRel) === '') {
    dlFail(404, 'No file attached', 'There is no file for this item yet, or you do not have access to it.');
}

/* Try the stored path as-is, then common folders in case only a filename was saved.
   The basename fallbacks are only used for templates and forms (shared files), never for
   personal uploads, so a missing personal file can never resolve to someone else's file. */
$dlRel = ltrim(str_replace('\\', '/', $dlRel), '/');
$candidates = [$dlRel];
if (in_array($dlType, ['template', 'managed_form'], true)) {
    $candidates[] = 'uploads/requirements/' . basename($dlRel);
    $candidates[] = 'uploads/templates/'    . basename($dlRel);
    $candidates[] = 'uploads/forms/'        . basename($dlRel);
}

$uploadsDir = $dlRoot . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR;
$dlFull = null;
foreach ($candidates as $c) {
    $p = realpath($dlRoot . '/' . $c);
    // must exist and stay inside <project>/uploads (or the required sub-folder)
    $base = $dlOnlyIn ? $uploadsDir . $dlOnlyIn . DIRECTORY_SEPARATOR : $uploadsDir;
    if ($p && is_file($p) && str_starts_with($p, $base)) {
        $dlFull = $p;
        break;
    }
}

if ($dlFull === null) {
    error_log('Download: file not found for stored path "' . $dlRel . '"');
    dlFail(404, 'File not found', 'This file could not be found on the server. Please upload it again or contact the Internationalization Office.');
}

$ext  = strtolower(pathinfo($dlFull, PATHINFO_EXTENSION));
$mime = (new finfo(FILEINFO_MIME_TYPE))->file($dlFull) ?: 'application/octet-stream';

/* Only PDFs and images open in the browser; anything else downloads, so an unexpected
   file type can never run as a web page under the portal's address. */
if ($dlInline && $mime !== 'application/pdf' && !in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) {
    $dlInline = false;
}

/* Download name: readable ASCII version plus the exact UTF-8 name for modern browsers */
$base  = $dlName !== null && trim($dlName) !== '' ? trim($dlName) : pathinfo($dlFull, PATHINFO_FILENAME);
$ascii = trim(preg_replace('/[^A-Za-z0-9 _\-.]/', '', $base)) ?: 'document';
$suffix = $ext !== '' ? '.' . $ext : '';

while (ob_get_level() > 0) {
    ob_end_clean();
}
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($dlFull));
header('Content-Disposition: ' . ($dlInline ? 'inline' : 'attachment')
     . '; filename="' . $ascii . $suffix . '"; filename*=UTF-8\'\'' . rawurlencode($base . $suffix));
header('X-Content-Type-Options: nosniff');
/* Personal documents (passport, uploads) must not be kept by shared computers or proxies */
header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');
readfile($dlFull);
exit;