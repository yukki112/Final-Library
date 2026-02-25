<?php
/**
 * Endpoint for students and non‑staff to request new book acquisitions.
 * When a user submits a request for a book that is not found in the
 * catalogue, this API will record the request by inserting a new
 * notification for administrators. The notification type is
 * `book_request` and the message includes the requested title. The
 * optional URL field allows patrons to provide a link to an online
 * resource or reference for the requested book.
 */

// Set JSON content type header first
header('Content-Type: application/json');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/notify.php';

// Error handler to catch any errors and return as JSON
function exception_error_handler($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
}
set_error_handler('exception_error_handler');

// Exception handler to return JSON for any uncaught exceptions
function exception_handler($exception) {
    http_response_code(500);
    echo json_encode(['error' => $exception->getMessage()]);
    exit;
}
set_exception_handler('exception_handler');

try {
    start_app_session();

    // Only logged‑in users may request books.
    if (!is_logged_in()) {
        http_response_code(401);
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }

    $u = current_user();
    $role = $u['role'] ?? '';
    
    // Allow ALL logged-in users to submit book requests
    if (!in_array($role, ['admin', 'librarian', 'assistant', 'student', 'non_staff', 'teacher'], true)) {
        http_response_code(403);
        echo json_encode(['error' => 'Forbidden - Invalid role']);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed']);
        exit;
    }

    $body = read_json_body();
    
    // Log received data for debugging (remove in production)
    error_log('Book request received: ' . json_encode($body));
    
    $title = trim((string)($body['title'] ?? ''));
    $author = trim((string)($body['author'] ?? ''));
    $url   = trim((string)($body['url'] ?? ''));

    if ($title === '') {
        http_response_code(400);
        echo json_encode(['error' => 'title is required']);
        exit;
    }

    if ($author === '') {
        http_response_code(400);
        echo json_encode(['error' => 'author is required']);
        exit;
    }

    // Determine if requester is staff or patron based on role
    // Staff roles: admin, librarian, assistant
    // Patron roles: student, non_staff, teacher
    $staff_roles = ['admin', 'librarian', 'assistant'];
    $requester_type = in_array($role, $staff_roles) ? 'staff' : 'patron';

    // Compose a message for the notification
    $message = sprintf('%s (%s) requested a new book: %s by %s', 
        $u['name'] ?: $u['username'], 
        $role,
        $title, 
        $author
    );
    
    $meta = [
        'url' => $url, 
        'requester_id' => $u['id'], 
        'requester_name' => $u['name'] ?: $u['username'],
        'requester_role' => $role,
        'requester_type' => $requester_type,
        'title' => $title,
        'author' => $author,
        'isbn' => $body['isbn'] ?? null,
        'publisher' => $body['publisher'] ?? null,
        'year_published' => $body['year_published'] ?? null,
        'price' => $body['price'] ?? null,
        'category' => $body['category'] ?? null,
        'category_id' => $body['category_id'] ?? null,
        'description' => $body['description'] ?? null,
        'reason' => $body['reason'] ?? null,
        'copies' => $body['copies'] ?? 1
    ];

    // FIXED: Direct database insertion instead of using notify_user function
    // This bypasses any potential issues with the notify_user function
    
    $pdo = DB::conn();
    
    // Insert notification directly for admin
    $stmt = $pdo->prepare("
        INSERT INTO notifications (role_target, type, message, meta, is_read, created_at)
        VALUES ('admin', 'book_request', ?, ?, 0, NOW())
    ");
    
    $meta_json = json_encode($meta);
    $success = $stmt->execute([$message, $meta_json]);
    
    if (!$success) {
        $error = $stmt->errorInfo();
        error_log('Database error in book_request: ' . json_encode($error));
        http_response_code(500);
        echo json_encode(['error' => 'Database error: ' . ($error[2] ?? 'Unknown error')]);
        exit;
    }
    
    $notification_id = $pdo->lastInsertId();
    
    // ALSO INSERT INTO book_requests table for the requests tab to see
    $request_stmt = $pdo->prepare("
        INSERT INTO book_requests (
            title, author, isbn, category, category_id, publisher, 
            year_published, price, description, reason, requested_by, 
            requested_by_type, requested_by_name, requested_by_user, 
            copies_added, status, created_at
        ) VALUES (
            ?, ?, ?, ?, ?, ?, 
            ?, ?, ?, ?, ?, 
            ?, ?, ?, 
            ?, 'pending', NOW()
        )
    ");
    
    // Map the role to either 'staff' or 'patron' for the requested_by_type enum
    $request_success = $request_stmt->execute([
        $title,
        $author,
        $body['isbn'] ?? null,
        $body['category'] ?? null,
        $body['category_id'] ?? null,
        $body['publisher'] ?? null,
        $body['year_published'] ?? null,
        $body['price'] ?? null,
        $body['description'] ?? null,
        $body['reason'] ?? null,
        $u['id'], // requested_by (user id)
        $requester_type, // requested_by_type - FIXED: now either 'staff' or 'patron'
        $u['name'] ?: $u['username'], // requested_by_name
        $u['id'], // requested_by_user
        $body['copies'] ?? 1 // copies_added
    ]);
    
    if (!$request_success) {
        $error = $request_stmt->errorInfo();
        error_log('Book requests table insert error: ' . json_encode($error));
        // Don't fail the whole request, just log it
    }
    
    // Also insert a notification for the requester to confirm submission
    $user_stmt = $pdo->prepare("
        INSERT INTO notifications (user_id, type, message, meta, is_read, created_at)
        VALUES (?, 'book_request_submitted', ?, ?, 0, NOW())
    ");
    
    $user_message = 'Your book request has been submitted: ' . $title;
    $user_meta = json_encode([
        'title' => $title,
        'author' => $author,
        'request_id' => $notification_id
    ]);
    
    $user_success = $user_stmt->execute([$u['id'], $user_message, $user_meta]);
    if (!$user_success) {
        $error = $user_stmt->errorInfo();
        error_log('User notification insert error: ' . json_encode($error));
    }
    
    // Log to audit_logs
    $audit_stmt = $pdo->prepare("
        INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
        VALUES (?, 'create', 'book_request', ?, ?, NOW())
    ");
    
    $audit_details = json_encode([
        'title' => $title,
        'author' => $author,
        'copies' => $meta['copies'],
        'requester_type' => $requester_type
    ]);
    
    // Use the notification_id as the entity_id for the audit log
    $audit_success = $audit_stmt->execute([$u['id'], $notification_id, $audit_details]);
    if (!$audit_success) {
        $error = $audit_stmt->errorInfo();
        error_log('Audit log insert error: ' . json_encode($error));
    }
    
    echo json_encode([
        'ok' => true, 
        'message' => 'Book request submitted successfully. The Financial Department will review your request.'
    ]);
    
} catch (PDOException $e) {
    error_log('PDO Error in book_request: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Database error: ' . $e->getMessage()]);
} catch (Exception $e) {
    error_log('General Error in book_request: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}
?>