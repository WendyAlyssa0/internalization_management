<?php
// user/get_program_ajax.php: program details for the Available Programs modal.
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/program_info.php';

if (session_status() === PHP_SESSION_NONE) session_start();
header('Content-Type: application/json');
if (ob_get_level() > 0) ob_clean();

if (empty($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$pdo = db();
$userId = (int)$_SESSION['user_id'];
$programId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($programId <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid program ID']);
    exit;
}

try {
    $program = loadEligibleProgram($pdo, $programId, $userId);
    if (!$program) {
        echo json_encode(['success' => false, 'message' => 'This program is not open for you.']);
        exit;
    }

    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $info = programInfo($pdo, $program, applicantTypeKey($user));

    $stmt = $pdo->prepare('SELECT id, status FROM applications WHERE applicant_id = ? AND program_id = ? LIMIT 1');
    $stmt->execute([$userId, $programId]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    $info['application'] = $existing ? ['id' => (int)$existing['id'], 'status' => (string)$existing['status']] : null;
    $info['slots_full']  = $info['slots'] !== null && $info['slots']['left'] <= 0;

    echo json_encode(['success' => true, 'data' => $info]);
} catch (Throwable $e) {
    error_log('get_program_ajax: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Could not load program details. Please try again.']);
}
