<?php
// stream_pdf.php - Secure PDF streaming script
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_login();

$pdo = DB::conn();
$user = current_user();

$ebook_id = intval($_GET['id'] ?? 0);

if (!$ebook_id) {
    http_response_code(400);
    exit('Invalid eBook ID');
}

// Get the user's patron_id
$userStmt = $pdo->prepare('SELECT patron_id FROM users WHERE id = ?');
$userStmt->execute([$user['id']]);
$userData = $userStmt->fetch(PDO::FETCH_ASSOC);
$patron_id = $userData['patron_id'] ?? null;

// If patron_id is null, try to get it from patrons table
if (!$patron_id && !empty($user['student_id'])) {
    $patronStmt = $pdo->prepare('SELECT id FROM patrons WHERE library_id = ?');
    $patronStmt->execute([$user['student_id']]);
    $patron = $patronStmt->fetch(PDO::FETCH_ASSOC);
    $patron_id = $patron['id'] ?? null;
}

// Check access permission
$stmt = $pdo->prepare('
    SELECT e.*, er.access_expiry_date,
           DATEDIFF(er.access_expiry_date, CURDATE()) as days_remaining,
           e.access_type as ebook_access_type
    FROM ebooks e
    LEFT JOIN ebook_requests er ON e.id = er.ebook_id AND er.username = ? AND er.status = "approved"
    WHERE e.id = ? AND e.is_active = 1
');
$stmt->execute([$user['username'], $ebook_id]);
$ebook = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$ebook) {
    http_response_code(404);
    exit('eBook not found');
}

// Check if user has access
$has_access = false;
if ($ebook['ebook_access_type'] == 'free') {
    $has_access = true;
} elseif ($ebook['access_expiry_date'] && ($ebook['days_remaining'] ?? 0) >= 0) {
    $has_access = true;
}

if (!$has_access) {
    http_response_code(403);
    exit('Access denied');
}

// Check if file is PDF
if ($ebook['file_format'] !== 'pdf') {
    http_response_code(400);
    exit('Invalid file format');
}

// Build correct file path
$base_path = dirname(__DIR__);
$file_path = $base_path . '/uploads/ebooks/' . $ebook['file_path'];

// Check if file exists
if (!file_exists($file_path)) {
    // Try alternative path structure (common on live servers)
    $alt_path = $_SERVER['DOCUMENT_ROOT'] . '/uploads/ebooks/' . $ebook['file_path'];
    if (file_exists($alt_path)) {
        $file_path = $alt_path;
    } else {
        http_response_code(404);
        exit('File not found at: ' . $file_path);
    }
}

// Verify file is readable
if (!is_readable($file_path)) {
    http_response_code(403);
    exit('File not readable');
}

// Verify it's actually a PDF file
$finfo = finfo_open(FILEINFO_MIME_TYPE);
$mime_type = finfo_file($finfo, $file_path);
finfo_close($finfo);

if ($mime_type !== 'application/pdf') {
    http_response_code(400);
    exit('Invalid PDF file. MIME type: ' . $mime_type);
}

// Log access
$logStmt = $pdo->prepare('
    INSERT INTO ebook_access_logs 
    (ebook_id, patron_id, access_type, access_date, ip_address, user_agent, session_id)
    VALUES (?, ?, "view_stream", NOW(), ?, ?, ?)
');
$logStmt->execute([
    $ebook_id,
    $patron_id ?? 0,
    $_SERVER['REMOTE_ADDR'],
    $_SERVER['HTTP_USER_AGENT'],
    session_id()
]);

// Stream the PDF file
header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="' . basename($ebook['file_path']) . '"');
header('Content-Length: ' . filesize($file_path));
header('Cache-Control: private, max-age=0, must-revalidate');
header('Pragma: public');
header('Expires: 0');

// Clear output buffers
while (ob_get_level()) {
    ob_end_clean();
}

// Read and output the file
readfile($file_path);
exit;
?>