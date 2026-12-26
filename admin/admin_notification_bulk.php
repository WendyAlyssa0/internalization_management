<?php
require_once __DIR__ . '/admin_staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/../config/db.php';
if (session_status() === PHP_SESSION_NONE) session_start();

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true) ?: [];

if (!hash_equals($_SESSION['csrf_token'] ?? '', $input['csrf_token'] ?? '')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Invalid CSRF token']);
    exit;
}

$ids = array_values(array_filter(array_map('intval', $input['ids'] ?? []), fn($i) => $i > 0));
if (empty($ids)) {
    echo json_encode(['success' => false, 'message' => 'No items selected.']);
    exit;
}

$action = $input['action'] ?? '';
$placeholders = implode(',', array_fill(0, count($ids), '?'));

if ($action === 'read') {
    $sql = "UPDATE notifications SET is_read = 1
            WHERE user_id = ? AND id IN ($placeholders)";
} elseif ($action === 'delete') {
    $sql = "DELETE FROM notifications
            WHERE user_id = ? AND id IN ($placeholders)";
} else {
    echo json_encode(['success' => false, 'message' => 'Invalid action.']);
    exit;
}

$params = array_merge([$_SESSION['user_id']], $ids);
$stmt = db()->prepare($sql);
$stmt->execute($params);

echo json_encode([
    'success'  => true,
    'affected' => $stmt->rowCount()
]);