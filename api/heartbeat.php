<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/csrf.php';

start_app_session();
header('Content-Type: application/json');

// Only accept POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// Check if user is logged in
if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['error' => 'Not authenticated']);
    exit;
}

// Verify CSRF token
$body = json_decode(file_get_contents('php://input'), true);
$csrf_token = $body['csrf'] ?? '';

if (!verify_csrf_token($csrf_token)) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid CSRF token']);
    exit;
}

// Extend session by updating last activity time
$_SESSION['LAST_ACTIVITY'] = time();

// Log the heartbeat for audit (optional)
$user = current_user();
if ($user) {
    $pdo = DB::conn();
    $stmt = $pdo->prepare("INSERT INTO audit_logs (user_id, action, entity, details, created_at) VALUES (?, 'heartbeat', 'session', ?, NOW())");
    $stmt->execute([$user['id'], json_encode(['extended' => true])]);
}

echo json_encode([
    'success' => true,
    'timestamp' => time(),
    'message' => 'Session extended'
]);