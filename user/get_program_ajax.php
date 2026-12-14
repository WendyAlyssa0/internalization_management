<?php
// user/get_program_ajax.php: program details for the Available Programs modal.
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/program_info.php';

if (session_status() === PHP_SESSION_NONE) session_start();

/* Discard anything an included file may have printed, so the response is pure JSON */
while (ob_get_level() > 0) ob_end_clean();

header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');   // personal data: eligibility, own application

/**
 * Send one JSON answer and stop.
 * Answers stay HTTP 200 on purpose: available_programs_ui.js reads the "success" flag,
 * and a 4xx status could make it skip the message. The flag is what the modal checks.
 */
function programJson(array $payload): void
{
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {   // never send an empty body: the modal would fail without a message
        error_log('get_program_ajax: json_encode failed: ' . json_last_error_msg());
        $json = '{"success":false,"message":"Could not load program details. Please try again."}';
    }
    echo $json;
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    programJson(['success' => false, 'message' => 'Invalid request.']);
}

if (empty($_SESSION['user_id'])) {
    programJson(['success' => false, 'message' => 'Your session has ended. Please log in again.', 'login' => true]);
}

$pdo       = db();
$userId    = (int)$_SESSION['user_id'];
$programId = isset($_GET['id']) && is_string($_GET['id']) ? (int)$_GET['id'] : 0;

if ($programId <= 0) {
    programJson(['success' => false, 'message' => 'Invalid program ID.']);
}

try {
    $program = loadEligibleProgram($pdo, $programId, $userId);
    if (!$program) {
        programJson(['success' => false, 'message' => 'This program is not open for you.']);
    }

    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $info = programInfo($pdo, $program, applicantTypeKey($user));

    /* Do not send server file paths to the browser. Templates are downloaded through
       dashboard.php by requirement id, so the modal only needs to know one exists.
       The keys stay (as true/false) so any "if (r.template_path)" check in the script still works. */
    if (!empty($info['requirements']) && is_array($info['requirements'])) {
        foreach ($info['requirements'] as &$req) {
            if (!is_array($req)) continue;
            $hasTemplate = false;
            foreach (['template_path', 'template_file', 'file_path'] as $k) {
                if (array_key_exists($k, $req)) {
                    $hasTemplate = $hasTemplate || (is_string($req[$k]) && trim($req[$k]) !== '');
                    $req[$k] = is_string($req[$k]) && trim($req[$k]) !== '';
                }
            }
            $req['has_template'] = $hasTemplate;
        }
        unset($req);
    }

    $stmt = $pdo->prepare('SELECT id, status FROM applications WHERE applicant_id = ? AND program_id = ? LIMIT 1');
    $stmt->execute([$userId, $programId]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    $info['application'] = $existing ? ['id' => (int)$existing['id'], 'status' => strtolower(trim((string)$existing['status']))] : null;
    $info['slots_full']  = $info['slots'] !== null && (int)$info['slots']['left'] <= 0;

    programJson(['success' => true, 'data' => $info]);
} catch (Throwable $e) {
    error_log('get_program_ajax: ' . $e->getMessage());
    programJson(['success' => false, 'message' => 'Could not load program details. Please try again.']);
}