<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_login();
require_role(['admin', 'librarian']);

$pdo = DB::conn();
$user = current_user();

// Generate CSRF token for the page
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
$csrf_token = $_SESSION['csrf_token'] ?? '';
if (empty($csrf_token)) {
    $csrf_token = bin2hex(random_bytes(32));
    $_SESSION['csrf_token'] = $csrf_token;
}

// ========== Pagination Settings ==========
$items_per_page = 10;
$page = isset($_GET['page']) && is_numeric($_GET['page']) ? (int)$_GET['page'] : 1;
$offset = ($page - 1) * $items_per_page;

// Get total count for pagination
$total_query = 'SELECT COUNT(*) as total FROM ebooks e WHERE 1=1';
$total_params = [];

// Apply same filters to count query
if (!empty($_GET['search'])) {
    $total_query .= ' AND (e.title LIKE ? OR e.author LIKE ? OR e.isbn LIKE ?)';
    $search_term = "%{$_GET['search']}%";
    $total_params[] = $search_term;
    $total_params[] = $search_term;
    $total_params[] = $search_term;
}

if (!empty($_GET['category'])) {
    $total_query .= ' AND e.category_id = ?';
    $total_params[] = $_GET['category'];
}

if (!empty($_GET['status'])) {
    if ($_GET['status'] === 'active') {
        $total_query .= ' AND e.is_active = 1';
    } elseif ($_GET['status'] === 'archived') {
        $total_query .= ' AND e.is_active = 0';
    }
}

if (!empty($_GET['access_type'])) {
    $total_query .= ' AND e.access_type = ?';
    $total_params[] = $_GET['access_type'];
}

$total_stmt = $pdo->prepare($total_query);
$total_stmt->execute($total_params);
$total_ebooks = $total_stmt->fetch(PDO::FETCH_ASSOC)['total'];
$total_pages = ceil($total_ebooks / $items_per_page);
// ========== END: Pagination Settings ==========

// ========== Handle eBook Request Actions ==========
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_type'])) {
    try {
        $action_type = $_POST['action_type'];
        $request_id = intval($_POST['request_id'] ?? 0);
        
        if (!$request_id) {
            throw new Exception('Invalid request ID');
        }
        
        // Get request details
        $stmt = $pdo->prepare('
            SELECT er.*, e.title as ebook_title, e.access_duration_days, 
                   p.name as patron_name, p.library_id,
                   (SELECT COUNT(*) FROM borrow_logs WHERE patron_id = er.patron_id) as total_borrows
            FROM ebook_requests er
            JOIN ebooks e ON er.ebook_id = e.id
            JOIN patrons p ON er.patron_id = p.id
            WHERE er.id = ?
        ');
        $stmt->execute([$request_id]);
        $request = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$request) {
            throw new Exception('Access request not found');
        }
        
        if ($request['status'] !== 'pending') {
            throw new Exception('This request has already been processed');
        }
        
        switch ($action_type) {
            case 'approve':
                // Calculate access period
                $access_start_date = date('Y-m-d');
                $access_expiry_date = date('Y-m-d', strtotime("+{$request['access_duration_days']} days"));
                
                // Update request
                $update_stmt = $pdo->prepare('
                    UPDATE ebook_requests 
                    SET status = "approved",
                        approved_by = ?,
                        approved_at = NOW(),
                        access_start_date = ?,
                        access_expiry_date = ?,
                        updated_at = NOW()
                    WHERE id = ?
                ');
                $update_stmt->execute([
                    $user['id'],
                    $access_start_date,
                    $access_expiry_date,
                    $request_id
                ]);
                
                // Create notification for patron
                $notification_stmt = $pdo->prepare('
                    INSERT INTO notifications (user_id, type, message, meta, is_read, created_at)
                    VALUES ((SELECT id FROM users WHERE patron_id = ?), "ebook_request_approved", ?, ?, 0, NOW())
                ');
                $notification_stmt->execute([
                    $request['patron_id'],
                    'Your ebook access request has been approved',
                    json_encode([
                        'request_id' => $request_id,
                        'ebook_id' => $request['ebook_id'],
                        'ebook_title' => $request['ebook_title'],
                        'access_start_date' => $access_start_date,
                        'access_expiry_date' => $access_expiry_date,
                        'duration_days' => $request['access_duration_days']
                    ])
                ]);
                
                // Log the action
                $logStmt = $pdo->prepare('
                    INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
                    VALUES (?, "approve", "ebook_requests", ?, ?, NOW())
                ');
                $logStmt->execute([
                    $user['id'],
                    $request_id,
                    json_encode([
                        'ebook_id' => $request['ebook_id'],
                        'ebook_title' => $request['ebook_title'],
                        'patron_id' => $request['patron_id'],
                        'patron_borrow_count' => $request['total_borrows']
                    ])
                ]);
                
                $message = "Access request approved successfully! The patron now has access for {$request['access_duration_days']} days.";
                break;
                
            case 'reject':
                $rejection_reason = trim($_POST['rejection_reason'] ?? '');
                
                if (empty($rejection_reason)) {
                    throw new Exception('Please provide a reason for rejection');
                }
                
                // Update request
                $update_stmt = $pdo->prepare('
                    UPDATE ebook_requests 
                    SET status = "rejected",
                        approved_by = ?,
                        approved_at = NOW(),
                        rejection_reason = ?,
                        updated_at = NOW()
                    WHERE id = ?
                ');
                $update_stmt->execute([
                    $user['id'],
                    $rejection_reason,
                    $request_id
                ]);
                
                // Create notification for patron
                $notification_stmt = $pdo->prepare('
                    INSERT INTO notifications (user_id, type, message, meta, is_read, created_at)
                    VALUES ((SELECT id FROM users WHERE patron_id = ?), "ebook_request_rejected", ?, ?, 0, NOW())
                ');
                $notification_stmt->execute([
                    $request['patron_id'],
                    'Your ebook access request has been rejected',
                    json_encode([
                        'request_id' => $request_id,
                        'ebook_id' => $request['ebook_id'],
                        'ebook_title' => $request['ebook_title'],
                        'rejection_reason' => $rejection_reason
                    ])
                ]);
                
                // Log the action
                $logStmt = $pdo->prepare('
                    INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
                    VALUES (?, "reject", "ebook_requests", ?, ?, NOW())
                ');
                $logStmt->execute([
                    $user['id'],
                    $request_id,
                    json_encode([
                        'ebook_id' => $request['ebook_id'],
                        'ebook_title' => $request['ebook_title'],
                        'patron_id' => $request['patron_id'],
                        'rejection_reason' => $rejection_reason
                    ])
                ]);
                
                $message = "Access request rejected successfully.";
                break;
                
            default:
                throw new Exception('Invalid action');
        }
        
        // Return success response
        echo json_encode([
            'success' => true,
            'message' => $message,
            'action' => $action_type
        ]);
        exit;
        
    } catch (Exception $e) {
        echo json_encode([
            'success' => false,
            'message' => $e->getMessage()
        ]);
        exit;
    }
}
// ========== END: Handle Access Request Actions ==========

// ========== Handle New eBook Request Submission ==========
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_ebook'])) {
    try {
        // Validate input
        $title = trim($_POST['title'] ?? '');
        $author = trim($_POST['author'] ?? '');
        $isbn = trim($_POST['isbn'] ?? '');
        $category_id = intval($_POST['category_id'] ?? 0);
        $publisher = trim($_POST['publisher'] ?? '');
        $year = intval($_POST['year_published'] ?? date('Y'));
        $price = floatval($_POST['price'] ?? 0.00);
        $description = trim($_POST['description'] ?? '');
        $reason = trim($_POST['reason'] ?? '');
        $requested_by_type = $_POST['requested_by_type'] ?? 'staff';
        
        if (empty($title) || empty($author)) {
            throw new Exception('Title and Author are required');
        }
        
        if (empty($reason)) {
            throw new Exception('Please provide a reason for requesting this eBook');
        }
        
        if ($price < 0) {
            throw new Exception('Price cannot be negative');
        }
        
        // Check if ISBN already exists in ebooks
        if (!empty($isbn)) {
            $check_stmt = $pdo->prepare('SELECT id FROM ebooks WHERE isbn = ?');
            $check_stmt->execute([$isbn]);
            if ($check_stmt->fetch()) {
                throw new Exception('An eBook with this ISBN already exists in the library');
            }
        }
        
        // Insert into ebook_request table
        $stmt = $pdo->prepare('
            INSERT INTO ebook_request 
            (title, author, isbn, category_id, publisher, year_published, price, 
             description, reason, requested_by_type, requested_by_name, 
             requested_by_user, status, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "pending", NOW())
        ');
        
        $stmt->execute([
            $title,
            $author,
            $isbn ?: null,
            $category_id ?: null,
            $publisher ?: null,
            $year ?: null,
            $price,
            $description ?: null,
            $reason,
            $requested_by_type,
            $user['name'],
            $user['id']
        ]);
        
        $request_id = $pdo->lastInsertId();
        
        // Log the action
        $logStmt = $pdo->prepare('
            INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
            VALUES (?, "request", "ebook_request", ?, ?, NOW())
        ');
        $logStmt->execute([
            $user['id'],
            $request_id,
            json_encode([
                'title' => $title,
                'author' => $author,
                'reason' => $reason,
                'price' => $price
            ])
        ]);
        
        echo json_encode([
            'success' => true,
            'message' => 'eBook request submitted successfully! The financial department will review it.',
            'request_id' => $request_id
        ]);
        exit;
        
    } catch (Exception $e) {
        echo json_encode([
            'success' => false,
            'message' => $e->getMessage()
        ]);
        exit;
    }
}
// ========== END: Handle New eBook Request Submission ==========

// Handle modal data requests via AJAX
if (isset($_GET['modal']) && isset($_GET['ebook_id'])) {
    $ebook_id = intval($_GET['ebook_id']);
    $modal_type = $_GET['modal'];
    
    if ($modal_type === 'view') {
        // Get eBook details for view modal
        $stmt = $pdo->prepare('
            SELECT e.*, c.name as category_name, u.name as uploader_name 
            FROM ebooks e 
            LEFT JOIN ebook_categories c ON e.category_id = c.id 
            LEFT JOIN users u ON e.uploaded_by = u.id 
            WHERE e.id = ?
        ');
        $stmt->execute([$ebook_id]);
        $ebook = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($ebook) {
            echo json_encode([
                'success' => true,
                'data' => $ebook
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => 'eBook not found']);
        }
        exit;
    }
    
    if ($modal_type === 'edit') {
        // Get eBook details for edit modal
        $stmt = $pdo->prepare('
            SELECT e.*, c.name as category_name, u.name as uploader_name 
            FROM ebooks e 
            LEFT JOIN ebook_categories c ON e.category_id = c.id 
            LEFT JOIN users u ON e.uploaded_by = u.id 
            WHERE e.id = ?
        ');
        $stmt->execute([$ebook_id]);
        $ebook = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($ebook) {
            echo json_encode([
                'success' => true,
                'data' => $ebook
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => 'eBook not found']);
        }
        exit;
    }
}

// ========== Get eBook Request Details for Modal ==========
if (isset($_GET['get_ebook_request']) && isset($_GET['request_id'])) {
    $request_id = intval($_GET['request_id']);
    
    $stmt = $pdo->prepare('
        SELECT er.*, 
               ec.name as category_name,
               u.name as approver_name,
               e.title as created_ebook_title,
               e.id as created_ebook_id
        FROM ebook_request er
        LEFT JOIN ebook_categories ec ON er.category_id = ec.id
        LEFT JOIN users u ON er.approved_by = u.id
        LEFT JOIN ebooks e ON er.ebook_id = e.id
        WHERE er.id = ?
    ');
    $stmt->execute([$request_id]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($request) {
        echo json_encode([
            'success' => true,
            'data' => $request
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Request not found']);
    }
    exit;
}
// ========== END: Get eBook Request Details ==========

// ========== Get Access Request Details for Modal ==========
if (isset($_GET['get_request']) && isset($_GET['request_id'])) {
    try {
        $request_id = intval($_GET['request_id']);
        
        // First, get the basic request details
        $stmt = $pdo->prepare('
            SELECT er.*, 
                   e.title as ebook_title, e.author, e.access_type, e.access_duration_days,
                   e.view_only, e.allow_download, e.file_format, e.price,
                   p.name as patron_name, p.library_id, p.email, p.department,
                   u2.name as approver_name,
                   DATEDIFF(er.access_expiry_date, CURDATE()) as days_remaining
            FROM ebook_requests er
            JOIN ebooks e ON er.ebook_id = e.id
            LEFT JOIN patrons p ON er.patron_id = p.id
            LEFT JOIN users u2 ON er.approved_by = u2.id
            WHERE er.id = ?
        ');
        $stmt->execute([$request_id]);
        $request = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$request) {
            echo json_encode(['success' => false, 'message' => 'Request not found']);
            exit;
        }
        
        // Get patron borrowing statistics separately
        $patron_id = $request['patron_id'];
        
        if ($patron_id) {
            // Get basic stats
            $stats_stmt = $pdo->prepare('
                SELECT 
                    COUNT(*) as total_borrows,
                    SUM(CASE WHEN status = "returned" THEN 1 ELSE 0 END) as returned_books,
                    SUM(CASE WHEN status IN ("borrowed", "overdue") THEN 1 ELSE 0 END) as active_borrows,
                    COUNT(DISTINCT book_id) as unique_books_borrowed,
                    MAX(borrowed_at) as last_borrow_date
                FROM borrow_logs 
                WHERE patron_id = ?
            ');
            $stats_stmt->execute([$patron_id]);
            $patron_stats = $stats_stmt->fetch(PDO::FETCH_ASSOC);
            
            // Get patron ranking (simplified)
            $ranking_stmt = $pdo->prepare('
                SELECT COUNT(*) + 1 as ranking
                FROM (
                    SELECT patron_id, COUNT(*) as borrow_count
                    FROM borrow_logs
                    GROUP BY patron_id
                    HAVING COUNT(*) > (
                        SELECT COUNT(*)
                        FROM borrow_logs
                        WHERE patron_id = ?
                    )
                ) as top_users
            ');
            $ranking_stmt->execute([$patron_id]);
            $ranking_result = $ranking_stmt->fetch(PDO::FETCH_ASSOC);
            $patron_ranking = $ranking_result ? $ranking_result['ranking'] : 1;
        } else {
            $patron_stats = [
                'total_borrows' => 0,
                'returned_books' => 0,
                'active_borrows' => 0,
                'unique_books_borrowed' => 0,
                'last_borrow_date' => null
            ];
            $patron_ranking = 999;
        }
        
        // Get access history
        $history_stmt = $pdo->prepare('
            SELECT * FROM ebook_access_logs 
            WHERE ebook_id = ? AND patron_id = ?
            ORDER BY access_date DESC
            LIMIT 10
        ');
        $history_stmt->execute([$request['ebook_id'], $request['patron_id']]);
        $access_history = $history_stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Merge all data
        $request = array_merge($request, $patron_stats);
        $request['patron_ranking'] = $patron_ranking;
        $request['access_history'] = $access_history;
        $request['is_top_user'] = $patron_ranking <= 10;
        
        echo json_encode([
            'success' => true,
            'data' => $request
        ]);
        
    } catch (Exception $e) {
        echo json_encode([
            'success' => false,
            'message' => 'Database error: ' . $e->getMessage()
        ]);
    }
    exit;
}
// ========== END: Get Access Request Details ==========

// ========== Get Top Users Statistics ==========
if (isset($_GET['get_top_users'])) {
    try {
        // Get top 10 users by borrowing activity
        $top_users_stmt = $pdo->query('
            SELECT 
                p.id,
                p.name,
                p.library_id,
                p.email,
                p.department,
                COUNT(DISTINCT bl.id) as total_borrows,
                COUNT(DISTINCT CASE WHEN bl.status = "returned" THEN bl.id END) as returned_books,
                COUNT(DISTINCT CASE WHEN bl.status IN ("borrowed", "overdue") THEN bl.id END) as active_borrows,
                COUNT(DISTINCT bl.book_id) as unique_books,
                MAX(bl.borrowed_at) as last_borrow_date,
                COUNT(DISTINCT er.id) as ebook_requests,
                COUNT(DISTINCT CASE WHEN er.status = "approved" THEN er.id END) as approved_ebook_requests
            FROM patrons p
            LEFT JOIN borrow_logs bl ON p.id = bl.patron_id
            LEFT JOIN ebook_requests er ON p.id = er.patron_id
            GROUP BY p.id, p.name, p.library_id, p.email, p.department
            HAVING total_borrows > 0
            ORDER BY total_borrows DESC
            LIMIT 10
        ');
        
        $top_users = $top_users_stmt->fetchAll(PDO::FETCH_ASSOC);
        
        echo json_encode([
            'success' => true,
            'data' => $top_users
        ]);
        exit;
        
    } catch (Exception $e) {
        echo json_encode([
            'success' => false,
            'message' => $e->getMessage()
        ]);
        exit;
    }
}
// ========== END: Get Top Users Statistics ==========

// ========== Get Access Request History for Archive ==========
if (isset($_GET['get_history']) && isset($_GET['request_id'])) {
    try {
        $request_id = intval($_GET['request_id']);
        
        $stmt = $pdo->prepare('
            SELECT er.*, 
                   e.title as ebook_title, e.author,
                   p.name as patron_name, p.library_id,
                   u.name as approver_name,
                   DATEDIFF(er.access_expiry_date, er.access_start_date) as duration_days,
                   DATEDIFF(CURDATE(), er.access_expiry_date) as days_expired
            FROM ebook_requests er
            JOIN ebooks e ON er.ebook_id = e.id
            LEFT JOIN patrons p ON er.patron_id = p.id
            LEFT JOIN users u ON er.approved_by = u.id
            WHERE er.id = ?
        ');
        $stmt->execute([$request_id]);
        $request = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$request) {
            echo json_encode(['success' => false, 'message' => 'Request not found']);
            exit;
        }
        
        // Get access logs for this request
        $logs_stmt = $pdo->prepare('
            SELECT * FROM ebook_access_logs 
            WHERE ebook_id = ? AND patron_id = ?
            ORDER BY access_date DESC
        ');
        $logs_stmt->execute([$request['ebook_id'], $request['patron_id']]);
        $access_logs = $logs_stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $request['access_logs'] = $access_logs;
        
        echo json_encode([
            'success' => true,
            'data' => $request
        ]);
        
    } catch (Exception $e) {
        echo json_encode([
            'success' => false,
            'message' => 'Database error: ' . $e->getMessage()
        ]);
    }
    exit;
}
// ========== END: Get Access Request History ==========

// Handle update action via AJAX (for modal)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_ebook_modal'])) {
    try {
        $ebook_id = intval($_POST['ebook_id']);
        
        // Validate input
        $title = trim($_POST['title'] ?? '');
        $author = trim($_POST['author'] ?? '');
        $isbn = trim($_POST['isbn'] ?? '');
        $category_id = intval($_POST['category_id'] ?? 0);
        $publisher = trim($_POST['publisher'] ?? '');
        $year = intval($_POST['year_published'] ?? date('Y'));
        $price = floatval($_POST['price'] ?? 0.00);
        $description = trim($_POST['description'] ?? '');
        $access_type = $_POST['access_type'] ?? 'restricted';
        $access_duration = intval($_POST['access_duration_days'] ?? 7);
        $view_only = isset($_POST['view_only']) ? 1 : 0;
        $allow_download = isset($_POST['allow_download']) ? 1 : 0;
        $is_active = isset($_POST['is_active']) ? 1 : 0;
        
        if (empty($title) || empty($author)) {
            throw new Exception('Title and Author are required');
        }
        
        if ($price < 0) {
            throw new Exception('Price cannot be negative');
        }
        
        // Handle cover image upload
        $cover_image = null;
        $stmt = $pdo->prepare('SELECT cover_image FROM ebooks WHERE id = ?');
        $stmt->execute([$ebook_id]);
        $current_ebook = $stmt->fetch(PDO::FETCH_ASSOC);
        $cover_image = $current_ebook['cover_image'];
        
        if (isset($_FILES['cover_image']) && $_FILES['cover_image']['error'] === UPLOAD_ERR_OK) {
            $cover_dir = '../uploads/ebook_covers/';
            if (!is_dir($cover_dir)) {
                mkdir($cover_dir, 0777, true);
            }
            
            $cover_info = $_FILES['cover_image'];
            $cover_ext = strtolower(pathinfo($cover_info['name'], PATHINFO_EXTENSION));
            $allowed_cover_types = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
            
            if (in_array($cover_ext, $allowed_cover_types)) {
                // Delete old cover if exists
                if (!empty($current_ebook['cover_image']) && file_exists($cover_dir . $current_ebook['cover_image'])) {
                    unlink($cover_dir . $current_ebook['cover_image']);
                }
                
                $cover_name = uniqid() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $cover_info['name']);
                $cover_target = $cover_dir . $cover_name;
                
                if (move_uploaded_file($cover_info['tmp_name'], $cover_target)) {
                    $cover_image = $cover_name;
                }
            }
        }
        
        // Handle file upload
        $file_path = null;
        $file_format = null;
        $file_size = null;
        
        // Get current file info
        $file_stmt = $pdo->prepare('SELECT file_path, file_format, file_size FROM ebooks WHERE id = ?');
        $file_stmt->execute([$ebook_id]);
        $current_file = $file_stmt->fetch(PDO::FETCH_ASSOC);
        
        $file_path = $current_file['file_path'];
        $file_format = $current_file['file_format'];
        $file_size = $current_file['file_size'];
        
        if (isset($_FILES['ebook_file']) && $_FILES['ebook_file']['error'] === UPLOAD_ERR_OK) {
            $file = $_FILES['ebook_file'];
            $allowed_types = ['pdf', 'epub', 'mobi', 'doc', 'docx', 'txt'];
            $file_ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            
            if (!in_array($file_ext, $allowed_types)) {
                throw new Exception('Invalid file type. Allowed: ' . implode(', ', $allowed_types));
            }
            
            if ($file['size'] > 100 * 1024 * 1024) {
                throw new Exception('File size exceeds 100MB limit');
            }
            
            $upload_dir = '../uploads/ebooks/';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0777, true);
            }
            
            // Delete old file if exists
            if (!empty($current_file['file_path']) && file_exists($upload_dir . $current_file['file_path'])) {
                unlink($upload_dir . $current_file['file_path']);
            }
            
            $unique_name = uniqid() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $file['name']);
            $target_file = $upload_dir . $unique_name;
            
            if (move_uploaded_file($file['tmp_name'], $target_file)) {
                $file_path = $unique_name;
                $file_format = in_array($file_ext, ['pdf', 'epub', 'mobi', 'txt']) ? $file_ext : 'doc';
                $file_size = $file['size'];
            }
        }
        
        // Update database
        $stmt = $pdo->prepare('
            UPDATE ebooks 
            SET title = ?, author = ?, isbn = ?, category_id = ?, 
                publisher = ?, year_published = ?, price = ?, description = ?,
                cover_image = ?, file_path = ?, file_format = ?, file_size = ?,
                access_type = ?, access_duration_days = ?, view_only = ?,
                allow_download = ?, is_active = ?, updated_at = NOW()
            WHERE id = ?
        ');
        
        $stmt->execute([
            $title, $author, $isbn ?: null, $category_id ?: null, 
            $publisher ?: null, $year ?: null, $price, $description ?: null,
            $cover_image, $file_path, $file_format, $file_size,
            $access_type, $access_duration, $view_only, $allow_download, $is_active,
            $ebook_id
        ]);
        
        // Log the action
        $logStmt = $pdo->prepare('
            INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
            VALUES (?, "update", "ebooks", ?, ?, NOW())
        ');
        $logStmt->execute([$user['id'], $ebook_id, json_encode(['title' => $title])]);
        
        echo json_encode([
            'success' => true,
            'message' => 'eBook updated successfully!'
        ]);
        exit;
        
    } catch (Exception $e) {
        echo json_encode([
            'success' => false,
            'message' => $e->getMessage()
        ]);
        exit;
    }
}

// ========== Handle Archive Action ==========
if (isset($_GET['archive_id']) && !isset($_GET['modal'])) {
    try {
        $archive_id = intval($_GET['archive_id']);
        
        // Verify CSRF token
        if (!isset($_GET['csrf_token']) || $_GET['csrf_token'] !== $csrf_token) {
            throw new Exception('Invalid security token');
        }
        
        // Begin transaction
        $pdo->beginTransaction();
        
        // Get ebook info before archiving
        $stmt = $pdo->prepare('SELECT * FROM ebooks WHERE id = ?');
        $stmt->execute([$archive_id]);
        $ebook = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$ebook) {
            throw new Exception('eBook not found');
        }
        
        // Insert into archive table with proper column mapping
        $archiveStmt = $pdo->prepare('
            INSERT INTO ebooks_archive (
                id, title, author, isbn, category_id, publisher, year_published, price,
                description, cover_image, file_path, file_format, file_size,
                access_type, access_duration_days, view_only, allow_download,
                download_count, view_count, uploaded_by, is_active, created_at, updated_at,
                archived_at, archived_by
            ) VALUES (
                :id, :title, :author, :isbn, :category_id, :publisher, :year_published, :price,
                :description, :cover_image, :file_path, :file_format, :file_size,
                :access_type, :access_duration_days, :view_only, :allow_download,
                :download_count, :view_count, :uploaded_by, 0, :created_at, NOW(),
                NOW(), :archived_by
            )
        ');
        
        $archiveStmt->execute([
            ':id' => $ebook['id'],
            ':title' => $ebook['title'],
            ':author' => $ebook['author'],
            ':isbn' => $ebook['isbn'],
            ':category_id' => $ebook['category_id'],
            ':publisher' => $ebook['publisher'],
            ':year_published' => $ebook['year_published'],
            ':price' => $ebook['price'],
            ':description' => $ebook['description'],
            ':cover_image' => $ebook['cover_image'],
            ':file_path' => $ebook['file_path'],
            ':file_format' => $ebook['file_format'],
            ':file_size' => $ebook['file_size'],
            ':access_type' => $ebook['access_type'],
            ':access_duration_days' => $ebook['access_duration_days'],
            ':view_only' => $ebook['view_only'],
            ':allow_download' => $ebook['allow_download'],
            ':download_count' => $ebook['download_count'],
            ':view_count' => $ebook['view_count'],
            ':uploaded_by' => $ebook['uploaded_by'],
            ':created_at' => $ebook['created_at'],
            ':archived_by' => $user['id']
        ]);
        
        // Soft delete - set is_active to 0
        $updateStmt = $pdo->prepare('UPDATE ebooks SET is_active = 0, updated_at = NOW() WHERE id = ?');
        $updateStmt->execute([$archive_id]);
        
        // Log the action
        $logStmt = $pdo->prepare('
            INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
            VALUES (?, "archive", "ebooks", ?, ?, NOW())
        ');
        $logStmt->execute([$user['id'], $archive_id, json_encode(['title' => $ebook['title']])]);
        
        // Commit transaction
        $pdo->commit();
        
        header('Location: ebooks.php?tab=archive-history&action=archived');
        exit;
        
    } catch (Exception $e) {
        // Rollback on error
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Archive error: ' . $e->getMessage());
        header('Location: ebooks.php?tab=archive-history&action=archive_error');
        exit;
    }
}

// Handle bulk archive
if (isset($_POST['bulk_action']) && isset($_POST['selected_ebooks']) && $_POST['bulk_action'] === 'archive') {
    try {
        $selected_ids = array_map('intval', $_POST['selected_ebooks']);
        
        // Begin transaction
        $pdo->beginTransaction();
        
        // Get all ebooks to archive
        $placeholders = implode(',', array_fill(0, count($selected_ids), '?'));
        $ebooks_stmt = $pdo->prepare("SELECT * FROM ebooks WHERE id IN ($placeholders)");
        $ebooks_stmt->execute($selected_ids);
        $ebooks_to_archive = $ebooks_stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Insert each ebook into archive
        $archiveStmt = $pdo->prepare('
            INSERT INTO ebooks_archive (
                id, title, author, isbn, category_id, publisher, year_published, price,
                description, cover_image, file_path, file_format, file_size,
                access_type, access_duration_days, view_only, allow_download,
                download_count, view_count, uploaded_by, is_active, created_at, updated_at,
                archived_at, archived_by
            ) VALUES (
                :id, :title, :author, :isbn, :category_id, :publisher, :year_published, :price,
                :description, :cover_image, :file_path, :file_format, :file_size,
                :access_type, :access_duration_days, :view_only, :allow_download,
                :download_count, :view_count, :uploaded_by, 0, :created_at, NOW(),
                NOW(), :archived_by
            )
        ');
        
        foreach ($ebooks_to_archive as $ebook) {
            $archiveStmt->execute([
                ':id' => $ebook['id'],
                ':title' => $ebook['title'],
                ':author' => $ebook['author'],
                ':isbn' => $ebook['isbn'],
                ':category_id' => $ebook['category_id'],
                ':publisher' => $ebook['publisher'],
                ':year_published' => $ebook['year_published'],
                ':price' => $ebook['price'],
                ':description' => $ebook['description'],
                ':cover_image' => $ebook['cover_image'],
                ':file_path' => $ebook['file_path'],
                ':file_format' => $ebook['file_format'],
                ':file_size' => $ebook['file_size'],
                ':access_type' => $ebook['access_type'],
                ':access_duration_days' => $ebook['access_duration_days'],
                ':view_only' => $ebook['view_only'],
                ':allow_download' => $ebook['allow_download'],
                ':download_count' => $ebook['download_count'],
                ':view_count' => $ebook['view_count'],
                ':uploaded_by' => $ebook['uploaded_by'],
                ':created_at' => $ebook['created_at'],
                ':archived_by' => $user['id']
            ]);
        }
        
        // Soft delete all selected ebooks
        $updateStmt = $pdo->prepare("UPDATE ebooks SET is_active = 0, updated_at = NOW() WHERE id IN ($placeholders)");
        $updateStmt->execute($selected_ids);
        
        // Log the action
        $logStmt = $pdo->prepare('
            INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
            VALUES (?, "bulk_archive", "ebooks", ?, ?, NOW())
        ');
        $logStmt->execute([$user['id'], 0, json_encode(['archived_ids' => $selected_ids, 'count' => count($selected_ids)])]);
        
        // Commit transaction
        $pdo->commit();
        
        header('Location: ebooks.php?tab=archive-history&action=bulk_archived');
        exit;
        
    } catch (Exception $e) {
        // Rollback on error
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Bulk archive error: ' . $e->getMessage());
        header('Location: ebooks.php?tab=archive-history&action=bulk_error');
        exit;
    }
}

// Handle restore from archive
if (isset($_GET['restore_id'])) {
    try {
        $restore_id = intval($_GET['restore_id']);
        
        // Verify CSRF token
        if (!isset($_GET['csrf_token']) || $_GET['csrf_token'] !== $csrf_token) {
            throw new Exception('Invalid security token');
        }
        
        // Begin transaction
        $pdo->beginTransaction();
        
        // Restore ebook - set is_active to 1
        $restoreStmt = $pdo->prepare('UPDATE ebooks SET is_active = 1, updated_at = NOW() WHERE id = ?');
        $restoreStmt->execute([$restore_id]);
        
        // Delete from archive table (optional - you can keep it or delete)
        $deleteArchiveStmt = $pdo->prepare('DELETE FROM ebooks_archive WHERE id = ?');
        $deleteArchiveStmt->execute([$restore_id]);
        
        // Log the action
        $logStmt = $pdo->prepare('
            INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
            VALUES (?, "restore", "ebooks", ?, ?, NOW())
        ');
        $logStmt->execute([$user['id'], $restore_id, json_encode(['restored' => true])]);
        
        // Commit transaction
        $pdo->commit();
        
        header('Location: ebooks.php?tab=archive-history&action=restored');
        exit;
        
    } catch (Exception $e) {
        // Rollback on error
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Restore error: ' . $e->getMessage());
        header('Location: ebooks.php?tab=archive-history&action=restore_error');
        exit;
    }
}

// ========== Export to CSV ==========
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    try {
        // Get all active ebooks for export
        $query = 'SELECT e.*, c.name as category_name 
                  FROM ebooks e 
                  LEFT JOIN ebook_categories c ON e.category_id = c.id 
                  WHERE e.is_active = 1
                  ORDER BY e.created_at DESC';
        $stmt = $pdo->query($query);
        $ebooks = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Set headers for CSV download
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="ebooks_export_' . date('Y-m-d') . '.csv"');
        
        // Create output stream
        $output = fopen('php://output', 'w');
        
        // Add UTF-8 BOM for Excel compatibility
        fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));
        
        // Add headers
        fputcsv($output, [
            'ID',
            'Title',
            'Author',
            'ISBN',
            'Category',
            'Publisher',
            'Year',
            'Price',
            'Access Type',
            'Format',
            'File Size',
            'Downloads',
            'Views',
            'Status',
            'Created Date'
        ]);
        
        // Add data rows
        foreach ($ebooks as $ebook) {
            fputcsv($output, [
                $ebook['id'],
                $ebook['title'],
                $ebook['author'],
                $ebook['isbn'] ?? '',
                $ebook['category_name'] ?? 'Uncategorized',
                $ebook['publisher'] ?? '',
                $ebook['year_published'] ?? '',
                $ebook['price'],
                $ebook['access_type'],
                strtoupper($ebook['file_format']),
                formatFileSize($ebook['file_size']),
                $ebook['download_count'],
                $ebook['view_count'],
                $ebook['is_active'] ? 'Active' : 'Archived',
                date('Y-m-d', strtotime($ebook['created_at']))
            ]);
        }
        
        fclose($output);
        exit;
        
    } catch (Exception $e) {
        // If error, redirect back with error message
        header('Location: ebooks.php?tab=reports&action=export_error');
        exit;
    }
}
// ========== END: Export to CSV ==========

// Get categories for dropdown
$categories = $pdo->query('SELECT id, name FROM ebook_categories WHERE is_active = 1 ORDER BY name')->fetchAll();

// Get filter parameters
$search = $_GET['search'] ?? '';
$category_filter = $_GET['category'] ?? '';
$status_filter = $_GET['status'] ?? 'active'; // Default to active only
$access_filter = $_GET['access_type'] ?? '';

// Get ebooks with pagination - SHOW ONLY ACTIVE EBOOKS (not archived)
$query = 'SELECT e.*, c.name as category_name, u.name as uploader_name 
          FROM ebooks e 
          LEFT JOIN ebook_categories c ON e.category_id = c.id 
          LEFT JOIN users u ON e.uploaded_by = u.id 
          WHERE e.is_active = 1';
$params = [];

if ($search) {
    $query .= ' AND (e.title LIKE ? OR e.author LIKE ? OR e.isbn LIKE ?)';
    $search_term = "%$search%";
    $params[] = $search_term;
    $params[] = $search_term;
    $params[] = $search_term;
}

if ($category_filter) {
    $query .= ' AND e.category_id = ?';
    $params[] = $category_filter;
}

if ($status_filter === 'active') {
    $query .= ' AND e.is_active = 1';
}

if ($access_filter) {
    $query .= ' AND e.access_type = ?';
    $params[] = $access_filter;
}

$query .= ' ORDER BY e.created_at DESC LIMIT ? OFFSET ?';
$params[] = $items_per_page;
$params[] = $offset;

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$ebooks = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ========== Get Archive History ==========
$archive_page = isset($_GET['archive_page']) && is_numeric($_GET['archive_page']) ? (int)$_GET['archive_page'] : 1;
$archive_offset = ($archive_page - 1) * $items_per_page;

// Get total archived count
$total_archived_query = 'SELECT COUNT(*) as total FROM ebooks WHERE is_active = 0';
$total_archived_stmt = $pdo->query($total_archived_query);
$total_archived = $total_archived_stmt->fetch(PDO::FETCH_ASSOC)['total'];
$total_archive_pages = ceil($total_archived / $items_per_page);

// Get archived ebooks with proper archive info
$archived_query = '
    SELECT e.*, 
           c.name as category_name, 
           u.name as uploader_name,
           ea.archived_at,
           ua.name as archived_by_name
    FROM ebooks e 
    LEFT JOIN ebook_categories c ON e.category_id = c.id 
    LEFT JOIN users u ON e.uploaded_by = u.id
    LEFT JOIN ebooks_archive ea ON e.id = ea.id
    LEFT JOIN users ua ON ea.archived_by = ua.id
    WHERE e.is_active = 0
    ORDER BY ea.archived_at DESC, e.updated_at DESC
    LIMIT ? OFFSET ?
';
$archived_stmt = $pdo->prepare($archived_query);
$archived_stmt->execute([$items_per_page, $archive_offset]);
$archived_ebooks = $archived_stmt->fetchAll(PDO::FETCH_ASSOC);
// ========== END: Get Archive History ==========

// ========== Get eBook Requests (for financial department) ==========
$request_status_filter = $_GET['request_status'] ?? 'pending';
$ebook_requests_query = '
    SELECT er.*, 
           ec.name as category_name,
           u.name as requester_name,
           u2.name as approver_name,
           e.title as created_ebook_title
    FROM ebook_request er
    LEFT JOIN ebook_categories ec ON er.category_id = ec.id
    LEFT JOIN users u ON er.requested_by_user = u.id
    LEFT JOIN users u2 ON er.approved_by = u2.id
    LEFT JOIN ebooks e ON er.ebook_id = e.id
    WHERE 1=1
';

$ebook_requests_params = [];

if ($request_status_filter) {
    $ebook_requests_query .= ' AND er.status = ?';
    $ebook_requests_params[] = $request_status_filter;
}

$ebook_requests_query .= ' ORDER BY er.created_at DESC';
$ebook_requests_stmt = $pdo->prepare($ebook_requests_query);
$ebook_requests_stmt->execute($ebook_requests_params);
$ebook_requests = $ebook_requests_stmt->fetchAll(PDO::FETCH_ASSOC);

// Get pending requests count for notification
$pending_requests_count_stmt = $pdo->query('SELECT COUNT(*) as count FROM ebook_request WHERE status = "pending"');
$pending_requests_count = $pending_requests_count_stmt->fetch(PDO::FETCH_ASSOC)['count'];
// ========== END: Get eBook Requests ==========

// ========== Get Access Requests ==========
$access_request_status_filter = $_GET['access_request_status'] ?? 'pending';
$request_ebook_filter = $_GET['request_ebook'] ?? '';

$requests_query = '
    SELECT er.*, 
           e.title as ebook_title, e.author, e.access_type,
           e.access_duration_days, e.price,
           p.name as patron_name, p.library_id, p.email,
           u2.name as approver_name,
           DATEDIFF(er.access_expiry_date, CURDATE()) as days_remaining,
           (SELECT COUNT(*) FROM borrow_logs WHERE patron_id = er.patron_id) as patron_borrow_count
    FROM ebook_requests er
    JOIN ebooks e ON er.ebook_id = e.id
    LEFT JOIN patrons p ON er.patron_id = p.id
    LEFT JOIN users u2 ON er.approved_by = u2.id
    WHERE 1=1
';

$requests_params = [];

if ($access_request_status_filter) {
    $requests_query .= ' AND er.status = ?';
    $requests_params[] = $access_request_status_filter;
}

if ($request_ebook_filter) {
    $requests_query .= ' AND er.ebook_id = ?';
    $requests_params[] = $request_ebook_filter;
}

$requests_query .= ' ORDER BY er.request_date DESC';
$requests_stmt = $pdo->prepare($requests_query);
$requests_stmt->execute($requests_params);
$all_requests = $requests_stmt->fetchAll(PDO::FETCH_ASSOC);

// Get pending access requests count for notification
$pending_access_count_stmt = $pdo->query('SELECT COUNT(*) as count FROM ebook_requests WHERE status = "pending"');
$pending_access_count = $pending_access_count_stmt->fetch(PDO::FETCH_ASSOC)['count'];
// ========== END: Get Access Requests ==========

// Get statistics
$stats = $pdo->query('
    SELECT 
        COUNT(*) as total_ebooks,
        SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_ebooks,
        SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END) as archived_ebooks,
        SUM(download_count) as total_downloads,
        SUM(view_count) as total_views,
        COUNT(DISTINCT category_id) as categories_count,
        SUM(price) as total_value
    FROM ebooks
')->fetch(PDO::FETCH_ASSOC);

// Get request statistics
$requestStats = $pdo->query('
    SELECT 
        COUNT(*) as total_requests,
        SUM(CASE WHEN status = "pending" THEN 1 ELSE 0 END) as pending_requests,
        SUM(CASE WHEN status = "approved" THEN 1 ELSE 0 END) as approved_requests,
        SUM(CASE WHEN status = "rejected" THEN 1 ELSE 0 END) as rejected_requests,
        SUM(CASE WHEN status = "completed" THEN 1 ELSE 0 END) as completed_requests
    FROM ebook_request
')->fetch(PDO::FETCH_ASSOC);

// Function to format file size
function formatFileSize($bytes) {
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 2) . ' GB';
    } elseif ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    } elseif ($bytes >= 1024) {
        return number_format($bytes / 1024, 2) . ' KB';
    } elseif ($bytes > 1) {
        return $bytes . ' bytes';
    } elseif ($bytes == 1) {
        return '1 byte';
    } else {
        return '0 bytes';
    }
}

// Function to get file icon
function getFileIcon($format) {
    $icons = [
        'pdf' => '📕',
        'epub' => '📘',
        'mobi' => '📗',
        'doc' => '📄',
        'docx' => '📄',
        'txt' => '📝'
    ];
    return $icons[strtolower($format)] ?? '📁';
}

// Include header
include __DIR__ . '/_header.php';
?>

<div class="page-container">
    <!-- Success Messages -->
    <?php if (isset($_GET['action']) && $_GET['action'] === 'updated'): ?>
        <div class="alert alert-success">
            <div class="alert-icon">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                    <polyline points="22 4 12 14.01 9 11.01"/>
                </svg>
            </div>
            <div class="alert-content">eBook updated successfully!</div>
        </div>
    <?php endif; ?>
    
    <?php if (isset($_GET['action']) && $_GET['action'] === 'archived'): ?>
        <div class="alert alert-success">
            <div class="alert-icon">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                    <polyline points="22 4 12 14.01 9 11.01"/>
                </svg>
            </div>
            <div class="alert-content">eBook archived successfully and moved to history!</div>
        </div>
    <?php endif; ?>
    
    <?php if (isset($_GET['action']) && $_GET['action'] === 'bulk_archived'): ?>
        <div class="alert alert-success">
            <div class="alert-icon">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                    <polyline points="22 4 12 14.01 9 11.01"/>
                </svg>
            </div>
            <div class="alert-content">eBooks archived successfully and moved to history!</div>
        </div>
    <?php endif; ?>
    
    <?php if (isset($_GET['action']) && $_GET['action'] === 'restored'): ?>
        <div class="alert alert-success">
            <div class="alert-icon">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                    <polyline points="22 4 12 14.01 9 11.01"/>
                </svg>
            </div>
            <div class="alert-content">eBook restored successfully!</div>
        </div>
    <?php endif; ?>
    
    <?php if (isset($_GET['action']) && $_GET['action'] === 'uploaded'): ?>
        <div class="alert alert-success">
            <div class="alert-icon">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                    <polyline points="22 4 12 14.01 9 11.01"/>
                </svg>
            </div>
            <div class="alert-content">eBook uploaded successfully!</div>
        </div>
    <?php endif; ?>
    
    <?php if (isset($_GET['action']) && $_GET['action'] === 'export_error'): ?>
        <div class="alert alert-danger">
            <div class="alert-icon">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="10"/>
                    <line x1="12" y1="8" x2="12" y2="12"/>
                    <line x1="12" y1="16" x2="12.01" y2="16"/>
                </svg>
            </div>
            <div class="alert-content">Failed to export CSV. Please try again.</div>
        </div>
    <?php endif; ?>

    <!-- Main Management Mode -->
    <div class="page-header">
        <div class="header-content">
            <div class="header-title-row">
                <div>
                    <h1 class="page-title">eBook Management</h1>
                    <p class="page-subtitle">Manage eBooks, track access requests, and view archive history</p>
                </div>
                <div class="header-actions">
                    <button class="btn-primary" onclick="showRequestModal()">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10"/>
                            <path d="M12 16v-4"/>
                            <path d="M12 8h.01"/>
                        </svg>
                        Request New eBook
                    </button>
                    <button class="btn-refresh" onclick="window.location.reload()">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M23 4v6h-6"/>
                            <path d="M1 20v-6h6"/>
                            <path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/>
                        </svg>
                        Refresh
                    </button>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Statistics Cards -->
    <div class="stats-bar">
        <div class="stat-card">
            <div class="stat-content">
                <span class="stat-label">Active eBooks</span>
                <span class="stat-value"><?php echo $stats['active_ebooks'] ?? 0; ?></span>
            </div>
            <div class="stat-icon">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/>
                    <polyline points="17 21 17 13 7 13 7 21"/>
                    <polyline points="7 3 7 8 15 8"/>
                </svg>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-content">
                <span class="stat-label">Archived</span>
                <span class="stat-value"><?php echo $stats['archived_ebooks'] ?? 0; ?></span>
            </div>
            <div class="stat-icon">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M21 8v13H3V8"/>
                    <path d="M1 3h22v5H1z"/>
                    <path d="M10 12h4"/>
                </svg>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-content">
                <span class="stat-label">Pending Requests</span>
                <span class="stat-value"><?php echo $pending_requests_count; ?></span>
            </div>
            <div class="stat-icon">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="10"/>
                    <path d="M12 16v-4"/>
                    <path d="M12 8h.01"/>
                </svg>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-content">
                <span class="stat-label">Pending Access</span>
                <span class="stat-value"><?php echo $pending_access_count; ?></span>
            </div>
            <div class="stat-icon">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/>
                    <circle cx="9" cy="7" r="4"/>
                    <path d="M23 21v-2a4 4 0 0 0-3-3.87"/>
                    <path d="M16 3.13a4 4 0 0 1 0 7.75"/>
                </svg>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-content">
                <span class="stat-label">Total Downloads</span>
                <span class="stat-value"><?php echo number_format($stats['total_downloads'] ?? 0); ?></span>
            </div>
            <div class="stat-icon">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2 2v-4"/>
                    <polyline points="7 10 12 15 17 10"/>
                    <line x1="12" y1="15" x2="12" y2="3"/>
                </svg>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-content">
                <span class="stat-label">Total Value</span>
                <span class="stat-value">₱<?php echo number_format($stats['total_value'] ?? 0, 2); ?></span>
            </div>
            <div class="stat-icon">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="10"/>
                    <path d="M12 6v12"/>
                    <path d="M9 9h6"/>
                    <path d="M9 15h6"/>
                </svg>
            </div>
        </div>
    </div>
    
    <!-- Tabs -->
    <div class="tabs-container card">
        <div class="tabs-header">
            <div class="tabs">
                <button class="tab-btn active" onclick="openTab('tab-manage', this)">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/>
                        <polyline points="17 21 17 13 7 13 7 21"/>
                        <polyline points="7 3 7 8 15 8"/>
                    </svg>
                    Manage eBooks
                </button>
               
                <button class="tab-btn" onclick="openTab('tab-ebook-requests', this)">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"/>
                        <path d="M12 16v-4"/>
                        <path d="M12 8h.01"/>
                    </svg>
                    Purchase Requests
                    <?php if ($pending_requests_count > 0): ?>
                        <span class="badge badge-danger" style="margin-left: 6px; font-size: 0.7rem;"><?php echo $pending_requests_count; ?></span>
                    <?php endif; ?>
                </button>
                <button class="tab-btn" onclick="openTab('tab-access-requests', this)">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/>
                        <circle cx="9" cy="7" r="4"/>
                        <path d="M23 21v-2a4 4 0 0 0-3-3.87"/>
                        <path d="M16 3.13a4 4 0 0 1 0 7.75"/>
                    </svg>
                    Access Requests
                    <?php if ($pending_access_count > 0): ?>
                        <span class="badge badge-warning" style="margin-left: 6px; font-size: 0.7rem;"><?php echo $pending_access_count; ?></span>
                    <?php endif; ?>
                </button>
                <button class="tab-btn" onclick="openTab('tab-reports', this)">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M3 3v18h18"/>
                        <path d="M18 17V9"/>
                        <path d="M13 17V5"/>
                        <path d="M8 17v-3"/>
                    </svg>
                    Reports
                </button>
                 <button class="tab-btn" onclick="openTab('tab-archive-history', this)">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M21 8v13H3V8"/>
                        <path d="M1 3h22v5H1z"/>
                        <path d="M10 12h4"/>
                    </svg>
                    Archive History
                    <?php if ($stats['archived_ebooks'] > 0): ?>
                        <span class="badge badge-secondary" style="margin-left: 6px; font-size: 0.7rem;"><?php echo $stats['archived_ebooks']; ?></span>
                    <?php endif; ?>
                </button>
            </div>
        </div>
        
        <!-- Manage eBooks Tab -->
        <div id="tab-manage" class="tab-content active">
            <div class="card-inner">
                <div class="card-header">
                    <div class="header-content">
                        <h2 class="card-title">
                            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/>
                                <polyline points="17 21 17 13 7 13 7 21"/>
                                <polyline points="7 3 7 8 15 8"/>
                            </svg>
                            Active eBooks
                        </h2>
                        <div class="header-actions">
                            <button class="btn-export" onclick="exportToCSV()">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2 2v-4"/>
                                    <polyline points="7 10 12 15 17 10"/>
                                    <line x1="12" y1="15" x2="12" y2="3"/>
                                </svg>
                                Export CSV
                            </button>
                        </div>
                    </div>
                    
                    <!-- Search and Filter -->
                    <div class="filters-section compact">
                        <form method="GET" class="filters-grid compact-grid">
                            <input type="hidden" name="tab" value="manage">
                            <div class="filter-group">
                                <input type="text" name="search" placeholder="Search by title, author, ISBN..." 
                                       class="search-input" value="<?php echo htmlspecialchars($search ?? ''); ?>">
                            </div>
                            
                            <div class="filter-group">
                                <select name="category" class="form-select">
                                    <option value="">All Categories</option>
                                    <?php foreach ($categories as $cat): ?>
                                        <option value="<?php echo $cat['id']; ?>" 
                                            <?php echo ($category_filter ?? '') == $cat['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($cat['name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <div class="filter-group">
                                <select name="status" class="form-select">
                                    <option value="active" <?php echo ($status_filter ?? '') == 'active' ? 'selected' : ''; ?>>Active</option>
                                </select>
                            </div>
                            
                            <div class="filter-group">
                                <select name="access_type" class="form-select">
                                    <option value="">All Access Types</option>
                                    <option value="free" <?php echo ($access_filter ?? '') == 'free' ? 'selected' : ''; ?>>Free Access</option>
                                    <option value="restricted" <?php echo ($access_filter ?? '') == 'restricted' ? 'selected' : ''; ?>>Restricted</option>
                                </select>
                            </div>
                            
                            <div class="filter-group filter-actions">
                                <button type="submit" class="btn-apply-filters">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <circle cx="11" cy="11" r="8"/>
                                        <path d="m21 21-4.35-4.35"/>
                                    </svg>
                                    Apply Filters
                                </button>
                                <a href="ebooks.php" class="btn-secondary" style="padding: 8px 12px;">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/>
                                        <path d="M3 3v5h5"/>
                                    </svg>
                                    Reset
                                </a>
                            </div>
                        </form>
                    </div>
                </div>
                
                <!-- Bulk Actions -->
                <form method="POST" id="bulkForm">
                    <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                    <div class="bulk-actions-bar">
                        <div class="bulk-controls">
                            <select name="bulk_action" class="form-select" style="width: 200px;">
                                <option value="">Bulk Actions</option>
                                <option value="archive">Archive Selected</option>
                            </select>
                            <button type="submit" class="btn-secondary" onclick="return confirmBulkAction()">
                                Apply
                            </button>
                        </div>
                        <div class="results-count">
                            <?php echo count($ebooks ?? []); ?> active eBooks (Page <?php echo $page; ?> of <?php echo $total_pages; ?>)
                        </div>
                    </div>
                    
                    <!-- eBooks Table -->
                    <div class="table-responsive">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th style="width: 40px;">
                                        <input type="checkbox" id="selectAll" onchange="toggleSelectAll()" class="checkbox-input">
                                    </th>
                                    <th>Title & Details</th>
                                    <th>Author</th>
                                    <th>Category</th>
                                    <th>Price</th>
                                    <th>Access Type</th>
                                    <th>Downloads</th>
                                    <th>Views</th>
                                    <th>Uploaded</th>
                                    <th style="width: 140px;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($ebooks)): ?>
                                    <tr>
                                        <td colspan="10">
                                            <div class="empty-state compact">
                                                <div class="empty-icon">
                                                    <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                        <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/>
                                                        <polyline points="17 21 17 13 7 13 7 21"/>
                                                        <polyline points="7 3 7 8 15 8"/>
                                                        <line x1="9" y1="15" x2="15" y2="15"/>
                                                    </svg>
                                                </div>
                                                <h3>No Active eBooks Found</h3>
                                                <p>No active eBooks match your current filters.</p>
                                                <?php if ($search || $category_filter || $access_filter): ?>
                                                    <a href="ebooks.php" class="btn-primary">Clear All Filters</a>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($ebooks as $ebook): ?>
                                        <tr>
                                            <td>
                                                <input type="checkbox" name="selected_ebooks[]" 
                                                       value="<?php echo $ebook['id']; ?>" class="ebook-checkbox checkbox-input">
                                            </td>
                                            <td>
                                                <div class="ebook-info">
                                                    <?php if ($ebook['cover_image']): ?>
                                                        <img src="../uploads/ebook_covers/<?php echo htmlspecialchars($ebook['cover_image']); ?>" 
                                                             alt="Cover" class="ebook-thumb">
                                                    <?php else: ?>
                                                        <div class="ebook-thumb placeholder">
                                                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                                <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/>
                                                                <polyline points="17 21 17 13 7 13 7 21"/>
                                                                <polyline points="7 3 7 8 15 8"/>
                                                            </svg>
                                                        </div>
                                                    <?php endif; ?>
                                                    <div class="ebook-details">
                                                        <strong class="ebook-title"><?php echo htmlspecialchars($ebook['title']); ?></strong>
                                                        <div class="ebook-meta">
                                                            <?php if ($ebook['isbn']): ?>
                                                                <span class="meta-item">ISBN: <?php echo htmlspecialchars($ebook['isbn']); ?></span>
                                                            <?php endif; ?>
                                                            <span class="meta-item">Format: <?php echo strtoupper($ebook['file_format']); ?></span>
                                                            <span class="meta-item">Size: <?php echo formatFileSize($ebook['file_size']); ?></span>
                                                        </div>
                                                    </div>
                                                </div>
                                            </td>
                                            <td><?php echo htmlspecialchars($ebook['author']); ?></td>
                                            <td><?php echo htmlspecialchars($ebook['category_name'] ?? 'Uncategorized'); ?></td>
                                            <td>
                                                <div class="price-value">₱<?php echo number_format($ebook['price'], 2); ?></div>
                                            </td>
                                            <td>
                                                <span class="badge <?php echo $ebook['access_type'] == 'free' ? 'badge-success' : 'badge-warning'; ?>">
                                                    <?php echo $ebook['access_type'] == 'free' ? 'Free' : 'Restricted'; ?>
                                                </span>
                                            </td>
                                            <td>
                                                <div class="stat-number"><?php echo number_format($ebook['download_count']); ?></div>
                                            </td>
                                            <td>
                                                <div class="stat-number"><?php echo number_format($ebook['view_count']); ?></div>
                                            </td>
                                            <td>
                                                <div class="date-value"><?php echo date('M d, Y', strtotime($ebook['created_at'])); ?></div>
                                                <small class="text-muted">by <?php echo htmlspecialchars($ebook['uploader_name'] ?? 'System'); ?></small>
                                            </td>
                                            <td>
                                                <div class="action-buttons">
                                                    <button type="button" class="btn-action btn-view" 
                                                            onclick="showViewModal(<?php echo $ebook['id']; ?>)" 
                                                            title="View">
                                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                            <circle cx="11" cy="11" r="4"/>
                                                            <path d="M16 8v5a3 3 0 0 0 6 0v-1a10 10 0 1 0-4 8"/>
                                                        </svg>
                                                    </button>
                                                    <button type="button" class="btn-action btn-edit" 
                                                            onclick="showEditModal(<?php echo $ebook['id']; ?>)" 
                                                            title="Edit">
                                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                            <path d="M12 20h9"/>
                                                            <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/>
                                                        </svg>
                                                    </button>
                                                    <a href="../uploads/ebooks/<?php echo htmlspecialchars($ebook['file_path']); ?>" 
                                                       target="_blank" class="btn-action btn-download" title="Download">
                                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2 2v-4"/>
                                                            <polyline points="7 10 12 15 17 10"/>
                                                            <line x1="12" y1="15" x2="12" y2="3"/>
                                                        </svg>
                                                    </a>
                                                    <button type="button" class="btn-action btn-archive" 
                                                            onclick="showArchiveModal(<?php echo $ebook['id']; ?>, '<?php echo htmlspecialchars(addslashes($ebook['title'])); ?>')"
                                                            title="Archive">
                                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                            <path d="M21 8v13H3V8"/>
                                                            <path d="M1 3h22v5H1z"/>
                                                            <path d="M10 12h4"/>
                                                        </svg>
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </form>
                
                <!-- Pagination -->
                <?php if ($total_pages > 1): ?>
                <div class="pagination-container">
                    <div class="pagination">
                        <?php if ($page > 1): ?>
                            <a href="?<?php echo http_build_query(array_merge($_GET, ['page' => $page - 1])); ?>" class="pagination-btn prev">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <polyline points="15 18 9 12 15 6"/>
                                </svg>
                                Previous
                            </a>
                        <?php else: ?>
                            <span class="pagination-btn prev disabled">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <polyline points="15 18 9 12 15 6"/>
                                </svg>
                                Previous
                            </span>
                        <?php endif; ?>
                        
                        <div class="pagination-pages">
                            <?php
                            $start = max(1, $page - 2);
                            $end = min($total_pages, $page + 2);
                            
                            if ($start > 1) {
                                echo '<a href="?' . http_build_query(array_merge($_GET, ['page' => 1])) . '" class="pagination-page">1</a>';
                                if ($start > 2) {
                                    echo '<span class="pagination-ellipsis">...</span>';
                                }
                            }
                            
                            for ($i = $start; $i <= $end; $i++):
                            ?>
                                <a href="?<?php echo http_build_query(array_merge($_GET, ['page' => $i])); ?>" 
                                   class="pagination-page <?php echo $i == $page ? 'active' : ''; ?>">
                                    <?php echo $i; ?>
                                </a>
                            <?php endfor; ?>
                            
                            <?php if ($end < $total_pages): ?>
                                <?php if ($end < $total_pages - 1): ?>
                                    <span class="pagination-ellipsis">...</span>
                                <?php endif; ?>
                                <a href="?<?php echo http_build_query(array_merge($_GET, ['page' => $total_pages])); ?>" class="pagination-page">
                                    <?php echo $total_pages; ?>
                                </a>
                            <?php endif; ?>
                        </div>
                        
                        <?php if ($page < $total_pages): ?>
                            <a href="?<?php echo http_build_query(array_merge($_GET, ['page' => $page + 1])); ?>" class="pagination-btn next">
                                Next
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <polyline points="9 18 15 12 9 6"/>
                                </svg>
                            </a>
                        <?php else: ?>
                            <span class="pagination-btn next disabled">
                                Next
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <polyline points="9 18 15 12 9 6"/>
                                </svg>
                            </span>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
        
        <!-- Archive History Tab -->
        <div id="tab-archive-history" class="tab-content">
            <div class="card-inner">
                <div class="card-header">
                    <h2 class="card-title">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M21 8v13H3V8"/>
                            <path d="M1 3h22v5H1z"/>
                            <path d="M10 12h4"/>
                        </svg>
                        Archive History
                    </h2>
                    <p class="card-subtitle">View and manage archived eBooks</p>
                </div>
                
                <!-- Archived eBooks Table -->
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Title & Details</th>
                                <th>Author</th>
                                <th>Category</th>
                                <th>Archived Date</th>
                                <th>Archived By</th>
                                <th>Original Upload</th>
                                <th style="width: 100px;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($archived_ebooks)): ?>
                                <tr>
                                    <td colspan="7">
                                        <div class="empty-state compact">
                                            <div class="empty-icon">
                                                <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                    <path d="M21 8v13H3V8"/>
                                                    <path d="M1 3h22v5H1z"/>
                                                    <path d="M10 12h4"/>
                                                </svg>
                                            </div>
                                            <h3>No Archived eBooks</h3>
                                            <p>The archive history is empty.</p>
                                        </div>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($archived_ebooks as $ebook): ?>
                                    <tr>
                                        <td>
                                            <div class="ebook-info">
                                                <?php if ($ebook['cover_image']): ?>
                                                    <img src="../uploads/ebook_covers/<?php echo htmlspecialchars($ebook['cover_image']); ?>" 
                                                         alt="Cover" class="ebook-thumb" style="opacity: 0.7;">
                                                <?php else: ?>
                                                    <div class="ebook-thumb placeholder" style="opacity: 0.7;">
                                                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                            <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/>
                                                            <polyline points="17 21 17 13 7 13 7 21"/>
                                                            <polyline points="7 3 7 8 15 8"/>
                                                        </svg>
                                                    </div>
                                                <?php endif; ?>
                                                <div class="ebook-details">
                                                    <strong class="ebook-title"><?php echo htmlspecialchars($ebook['title']); ?></strong>
                                                    <div class="ebook-meta">
                                                        <?php if ($ebook['isbn']): ?>
                                                            <span class="meta-item">ISBN: <?php echo htmlspecialchars($ebook['isbn']); ?></span>
                                                        <?php endif; ?>
                                                        <span class="meta-item">Format: <?php echo strtoupper($ebook['file_format']); ?></span>
                                                    </div>
                                                </div>
                                            </div>
                                        </td>
                                        <td><?php echo htmlspecialchars($ebook['author']); ?></td>
                                        <td><?php echo htmlspecialchars($ebook['category_name'] ?? 'Uncategorized'); ?></td>
                                        <td>
                                            <div class="date-value">
                                                <?php echo isset($ebook['archived_at']) ? date('M d, Y', strtotime($ebook['archived_at'])) : date('M d, Y', strtotime($ebook['updated_at'])); ?>
                                            </div>
                                            <small class="text-muted">
                                                <?php echo isset($ebook['archived_at']) ? date('h:i A', strtotime($ebook['archived_at'])) : ''; ?>
                                            </small>
                                        </td>
                                        <td>
                                            <?php echo htmlspecialchars($ebook['archived_by_name'] ?? 'System'); ?>
                                        </td>
                                        <td>
                                            <div class="date-value"><?php echo date('M d, Y', strtotime($ebook['created_at'])); ?></div>
                                            <small class="text-muted">by <?php echo htmlspecialchars($ebook['uploader_name'] ?? 'System'); ?></small>
                                        </td>
                                        <td>
                                            <div class="action-buttons">
                                                <button type="button" class="btn-action btn-view" 
                                                        onclick="showViewModal(<?php echo $ebook['id']; ?>)" 
                                                        title="View Details">
                                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                        <circle cx="11" cy="11" r="4"/>
                                                        <path d="M16 8v5a3 3 0 0 0 6 0v-1a10 10 0 1 0-4 8"/>
                                                    </svg>
                                                </button>
                                                <a href="ebooks.php?restore_id=<?php echo $ebook['id']; ?>&csrf_token=<?php echo $csrf_token; ?>" 
                                                   class="btn-action btn-success" 
                                                   onclick="return confirm('Are you sure you want to restore this eBook? It will become active again.')"
                                                   title="Restore">
                                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                        <path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/>
                                                        <path d="M3 3v5h5"/>
                                                    </svg>
                                                </a>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                
                <!-- Archive Pagination -->
                <?php if ($total_archive_pages > 1): ?>
                <div class="pagination-container">
                    <div class="pagination">
                        <?php if ($archive_page > 1): ?>
                            <a href="?<?php echo http_build_query(array_merge($_GET, ['archive_page' => $archive_page - 1, 'tab' => 'archive-history'])); ?>" class="pagination-btn prev">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <polyline points="15 18 9 12 15 6"/>
                                </svg>
                                Previous
                            </a>
                        <?php else: ?>
                            <span class="pagination-btn prev disabled">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <polyline points="15 18 9 12 15 6"/>
                                </svg>
                                Previous
                            </span>
                        <?php endif; ?>
                        
                        <div class="pagination-pages">
                            <?php
                            $start = max(1, $archive_page - 2);
                            $end = min($total_archive_pages, $archive_page + 2);
                            
                            if ($start > 1) {
                                echo '<a href="?' . http_build_query(array_merge($_GET, ['archive_page' => 1, 'tab' => 'archive-history'])) . '" class="pagination-page">1</a>';
                                if ($start > 2) {
                                    echo '<span class="pagination-ellipsis">...</span>';
                                }
                            }
                            
                            for ($i = $start; $i <= $end; $i++):
                            ?>
                                <a href="?<?php echo http_build_query(array_merge($_GET, ['archive_page' => $i, 'tab' => 'archive-history'])); ?>" 
                                   class="pagination-page <?php echo $i == $archive_page ? 'active' : ''; ?>">
                                    <?php echo $i; ?>
                                </a>
                            <?php endfor; ?>
                            
                            <?php if ($end < $total_archive_pages): ?>
                                <?php if ($end < $total_archive_pages - 1): ?>
                                    <span class="pagination-ellipsis">...</span>
                                <?php endif; ?>
                                <a href="?<?php echo http_build_query(array_merge($_GET, ['archive_page' => $total_archive_pages, 'tab' => 'archive-history'])); ?>" class="pagination-page">
                                    <?php echo $total_archive_pages; ?>
                                </a>
                            <?php endif; ?>
                        </div>
                        
                        <?php if ($archive_page < $total_archive_pages): ?>
                            <a href="?<?php echo http_build_query(array_merge($_GET, ['archive_page' => $archive_page + 1, 'tab' => 'archive-history'])); ?>" class="pagination-btn next">
                                Next
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <polyline points="9 18 15 12 9 6"/>
                                </svg>
                            </a>
                        <?php else: ?>
                            <span class="pagination-btn next disabled">
                                Next
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <polyline points="9 18 15 12 9 6"/>
                                </svg>
                            </span>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
        
        <!-- eBook Requests Tab (Financial Department) -->
        <div id="tab-ebook-requests" class="tab-content">
            <div class="card-inner">
                <div class="card-header">
                    <h2 class="card-title">eBook Purchase Requests</h2>
                    <p class="card-subtitle">Requests sent to financial department for approval</p>
                    
                    <!-- Request Filters -->
                    <div class="filters-section compact">
                        <form method="GET" class="filters-grid compact-grid">
                            <input type="hidden" name="tab" value="ebook-requests">
                            <div class="filter-group">
                                <select name="request_status" class="form-select" onchange="this.form.submit()">
                                    <option value="">All Status</option>
                                    <option value="pending" <?php echo ($request_status_filter ?? '') == 'pending' ? 'selected' : ''; ?>>Pending</option>
                                    <option value="approved" <?php echo ($request_status_filter ?? '') == 'approved' ? 'selected' : ''; ?>>Approved</option>
                                    <option value="rejected" <?php echo ($request_status_filter ?? '') == 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                                    <option value="completed" <?php echo ($request_status_filter ?? '') == 'completed' ? 'selected' : ''; ?>>Completed</option>
                                </select>
                            </div>
                            
                            <div class="filter-group filter-actions">
                                <a href="ebooks.php?tab=ebook-requests" class="btn-secondary" style="padding: 8px 12px;">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/>
                                        <path d="M3 3v5h5"/>
                                    </svg>
                                    Reset
                                </a>
                            </div>
                        </form>
                    </div>
                </div>
                
                <!-- Requests Table -->
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Request ID</th>
                                <th>eBook Details</th>
                                <th>Requester</th>
                                <th>Reason</th>
                                <th>Price</th>
                                <th>Request Date</th>
                                <th>Status</th>
                                <th>Financial Notes</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($ebook_requests)): ?>
                                <tr>
                                    <td colspan="9">
                                        <div class="empty-state compact">
                                            <div class="empty-icon">
                                                <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                    <circle cx="12" cy="12" r="10"/>
                                                    <path d="M12 16v-4"/>
                                                    <path d="M12 8h.01"/>
                                                </svg>
                                            </div>
                                            <h3>No eBook Requests Found</h3>
                                            <p>No eBook requests match your current filters.</p>
                                        </div>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($ebook_requests as $request): ?>
                                    <tr>
                                        <td>#<?php echo $request['id']; ?></td>
                                        <td>
                                            <strong><?php echo htmlspecialchars($request['title']); ?></strong><br>
                                            <small class="text-muted">
                                                by <?php echo htmlspecialchars($request['author']); ?><br>
                                                <?php if ($request['isbn']): ?>ISBN: <?php echo htmlspecialchars($request['isbn']); ?><?php endif; ?>
                                            </small>
                                        </td>
                                        <td>
                                            <div><?php echo htmlspecialchars($request['requester_name']); ?></div>
                                            <small class="text-muted">
                                                <?php echo ucfirst($request['requested_by_type']); ?>
                                            </small>
                                        </td>
                                        <td>
                                            <?php if ($request['reason']): ?>
                                                <span title="<?php echo htmlspecialchars($request['reason']); ?>" style="cursor: help;">
                                                    <?php echo strlen($request['reason']) > 50 ? htmlspecialchars(substr($request['reason'], 0, 50)) . '...' : htmlspecialchars($request['reason']); ?>
                                                </span>
                                            <?php else: ?>
                                                <em>No reason provided</em>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="price-value">₱<?php echo number_format($request['price'], 2); ?></div>
                                        </td>
                                        <td><?php echo date('M d, Y', strtotime($request['created_at'])); ?></td>
                                        <td>
                                            <?php
                                            $status_class = [
                                                'pending' => 'warning',
                                                'approved' => 'success',
                                                'rejected' => 'danger',
                                                'completed' => 'info'
                                            ][$request['status']] ?? 'secondary';
                                            ?>
                                            <span class="badge badge-<?php echo $status_class; ?>">
                                                <?php echo ucfirst($request['status']); ?>
                                            </span>
                                            <?php if ($request['approved_by'] && $request['approver_name']): ?>
                                                <br><small>by <?php echo htmlspecialchars($request['approver_name']); ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($request['financial_dept_notes']): ?>
                                                <span title="<?php echo htmlspecialchars($request['financial_dept_notes']); ?>" style="cursor: help;">
                                                    <?php echo strlen($request['financial_dept_notes']) > 30 ? htmlspecialchars(substr($request['financial_dept_notes'], 0, 30)) . '...' : htmlspecialchars($request['financial_dept_notes']); ?>
                                                </span>
                                            <?php else: ?>
                                                <em>No notes</em>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="action-buttons">
                                                <button type="button" class="btn-action btn-view" 
                                                        onclick="showEbookRequestModal(<?php echo $request['id']; ?>)" 
                                                        title="View Details">
                                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                        <circle cx="11" cy="11" r="4"/>
                                                        <path d="M16 8v5a3 3 0 0 0 6 0v-1a10 10 0 1 0-4 8"/>
                                                    </svg>
                                                </button>
                                                
                                                <?php if ($request['status'] == 'approved' && $request['ebook_id']): ?>
                                                    <a href="?modal=view&ebook_id=<?php echo $request['ebook_id']; ?>" 
                                                       class="btn-action btn-success" title="View Created eBook">
                                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                            <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/>
                                                            <polyline points="17 21 17 13 7 13 7 21"/>
                                                            <polyline points="7 3 7 8 15 8"/>
                                                        </svg>
                                                    </a>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                
                <!-- Request Statistics -->
                <div class="card-footer">
                    <div class="stats-row">
                        <div class="stat-box">
                            <div class="stat-number"><?php echo $requestStats['total_requests']; ?></div>
                            <div class="stat-label">Total Requests</div>
                        </div>
                        <div class="stat-box warning">
                            <div class="stat-number"><?php echo $requestStats['pending_requests']; ?></div>
                            <div class="stat-label">Pending</div>
                        </div>
                        <div class="stat-box success">
                            <div class="stat-number"><?php echo $requestStats['approved_requests']; ?></div>
                            <div class="stat-label">Approved</div>
                        </div>
                        <div class="stat-box danger">
                            <div class="stat-number"><?php echo $requestStats['rejected_requests']; ?></div>
                            <div class="stat-label">Rejected</div>
                        </div>
                        <div class="stat-box info">
                            <div class="stat-number"><?php echo $requestStats['completed_requests']; ?></div>
                            <div class="stat-label">Completed</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        
        <!-- Access Requests Tab -->
        <div id="tab-access-requests" class="tab-content">
            <div class="card-inner">
                <div class="card-header">
                    <h2 class="card-title">eBook Access Requests Management</h2>
                    
                    <!-- Request Filters -->
                    <div class="filters-section compact">
                        <form method="GET" class="filters-grid compact-grid">
                            <input type="hidden" name="tab" value="access-requests">
                            <div class="filter-group">
                                <select name="access_request_status" class="form-select" onchange="this.form.submit()">
                                    <option value="">All Status</option>
                                    <option value="pending" <?php echo ($access_request_status_filter ?? '') == 'pending' ? 'selected' : ''; ?>>Pending</option>
                                    <option value="approved" <?php echo ($access_request_status_filter ?? '') == 'approved' ? 'selected' : ''; ?>>Approved</option>
                                    <option value="rejected" <?php echo ($access_request_status_filter ?? '') == 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                                    <option value="expired" <?php echo ($access_request_status_filter ?? '') == 'expired' ? 'selected' : ''; ?>>Expired</option>
                                </select>
                            </div>
                            
                            <div class="filter-group">
                                <select name="request_ebook" class="form-select" onchange="this.form.submit()">
                                    <option value="">All eBooks</option>
                                    <?php foreach ($ebooks as $ebook): ?>
                                        <?php if ($ebook['access_type'] == 'restricted'): ?>
                                            <option value="<?php echo $ebook['id']; ?>" 
                                                <?php echo ($request_ebook_filter ?? '') == $ebook['id'] ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($ebook['title']); ?>
                                            </option>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <div class="filter-group filter-actions">
                                <a href="ebooks.php?tab=access-requests" class="btn-secondary" style="padding: 8px 12px;">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/>
                                        <path d="M3 3v5h5"/>
                                    </svg>
                                    Reset
                                </a>
                            </div>
                        </form>
                    </div>
                </div>
                
                <!-- Requests Table -->
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Request ID</th>
                                <th>eBook</th>
                                <th>Student</th>
                                <th>Borrowing Activity</th>
                                <th>Reason</th>
                                <th>Request Date</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($all_requests)): ?>
                                <tr>
                                    <td colspan="8">
                                        <div class="empty-state compact">
                                            <div class="empty-icon">
                                                <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                    <circle cx="12" cy="12" r="10"/>
                                                    <path d="M12 16v-4"/>
                                                    <path d="M12 8h.01"/>
                                                </svg>
                                            </div>
                                            <h3>No Access Requests Found</h3>
                                            <p>No access requests match your current filters.</p>
                                        </div>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($all_requests as $request): ?>
                                    <?php
                                    // Determine if top user
                                    $is_top_user = ($request['patron_borrow_count'] ?? 0) >= 5; // Top users have 5+ borrows
                                    ?>
                                    <tr>
                                        <td>#<?php echo $request['id']; ?></td>
                                        <td>
                                            <strong><?php echo htmlspecialchars($request['ebook_title']); ?></strong><br>
                                            <small class="text-muted">by <?php echo htmlspecialchars($request['author']); ?></small>
                                        </td>
                                        <td>
                                            <div><?php echo htmlspecialchars($request['patron_name']); ?></div>
                                            <small class="text-muted">
                                                ID: <?php echo htmlspecialchars($request['library_id']); ?>
                                                <?php if ($is_top_user): ?>
                                                    <span class="badge badge-success" style="margin-left: 4px;">Top User</span>
                                                <?php endif; ?>
                                            </small>
                                        </td>
                                        <td>
                                            <?php if ($request['patron_borrow_count'] > 0): ?>
                                                <span class="badge badge-info"><?php echo $request['patron_borrow_count']; ?> books borrowed</span>
                                            <?php else: ?>
                                                <span class="badge badge-secondary">No borrowing history</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($request['reason']): ?>
                                                <span title="<?php echo htmlspecialchars($request['reason']); ?>" style="cursor: help;">
                                                    <?php echo strlen($request['reason']) > 50 ? htmlspecialchars(substr($request['reason'], 0, 50)) . '...' : htmlspecialchars($request['reason']); ?>
                                                </span>
                                            <?php else: ?>
                                                <em>No reason provided</em>
                                            <?php endif; ?>
                                        </td>
                                        <td><?php echo date('M d, Y H:i', strtotime($request['request_date'])); ?></td>
                                        <td>
                                            <?php
                                            $status_class = [
                                                'pending' => 'warning',
                                                'approved' => 'success',
                                                'rejected' => 'danger',
                                                'expired' => 'secondary'
                                            ][$request['status']] ?? 'secondary';
                                            ?>
                                            <span class="badge badge-<?php echo $status_class; ?>">
                                                <?php echo ucfirst($request['status']); ?>
                                                <?php if ($request['status'] == 'approved' && $request['days_remaining'] !== null): ?>
                                                    (<?php echo $request['days_remaining']; ?>d left)
                                                <?php endif; ?>
                                            </span>
                                        </td>
                                        <td>
                                            <div class="action-buttons">
                                                <button type="button" class="btn-action btn-view" 
                                                        onclick="showAccessRequestModal(<?php echo $request['id']; ?>)" 
                                                        title="View Details">
                                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                        <circle cx="11" cy="11" r="4"/>
                                                        <path d="M16 8v5a3 3 0 0 0 6 0v-1a10 10 0 1 0-4 8"/>
                                                    </svg>
                                                </button>
                                                
                                                <?php if ($request['status'] == 'pending'): ?>
                                                    <button type="button" class="btn-action btn-success" 
                                                            onclick="approveAccessRequest(<?php echo $request['id']; ?>)" 
                                                            title="Approve">
                                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                            <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                                                            <polyline points="22 4 12 14.01 9 11.01"/>
                                                        </svg>
                                                    </button>
                                                    <button type="button" class="btn-action btn-danger" 
                                                            onclick="rejectAccessRequest(<?php echo $request['id']; ?>)" 
                                                            title="Reject">
                                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                            <circle cx="12" cy="12" r="10"/>
                                                            <line x1="15" y1="9" x2="9" y2="15"/>
                                                            <line x1="9" y1="9" x2="15" y2="15"/>
                                                        </svg>
                                                    </button>
                                                <?php elseif ($request['status'] == 'approved'): ?>
                                                    <button type="button" class="btn-action btn-info" 
                                                            onclick="showAccessHistoryModal(<?php echo $request['id']; ?>)" 
                                                            title="View Access History">
                                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                            <circle cx="12" cy="12" r="10"/>
                                                            <polyline points="12 6 12 12 16 14"/>
                                                        </svg>
                                                    </button>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                
                <!-- Request Statistics -->
                <?php
                $accessRequestStats = $pdo->query('
                    SELECT 
                        COUNT(*) as total_requests,
                        SUM(CASE WHEN status = "pending" THEN 1 ELSE 0 END) as pending_requests,
                        SUM(CASE WHEN status = "approved" THEN 1 ELSE 0 END) as approved_requests,
                        SUM(CASE WHEN status = "rejected" THEN 1 ELSE 0 END) as rejected_requests,
                        SUM(CASE WHEN status = "expired" THEN 1 ELSE 0 END) as expired_requests
                    FROM ebook_requests
                ')->fetch(PDO::FETCH_ASSOC);
                ?>
                
                <div class="card-footer">
                    <div class="stats-row">
                        <div class="stat-box">
                            <div class="stat-number"><?php echo $accessRequestStats['total_requests']; ?></div>
                            <div class="stat-label">Total Requests</div>
                        </div>
                        <div class="stat-box warning">
                            <div class="stat-number"><?php echo $accessRequestStats['pending_requests']; ?></div>
                            <div class="stat-label">Pending</div>
                        </div>
                        <div class="stat-box success">
                            <div class="stat-number"><?php echo $accessRequestStats['approved_requests']; ?></div>
                            <div class="stat-label">Approved</div>
                        </div>
                        <div class="stat-box danger">
                            <div class="stat-number"><?php echo $accessRequestStats['rejected_requests']; ?></div>
                            <div class="stat-label">Rejected</div>
                        </div>
                        <div class="stat-box secondary">
                            <div class="stat-number"><?php echo $accessRequestStats['expired_requests']; ?></div>
                            <div class="stat-label">Expired</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        
        <!-- Reports Tab -->
        <div id="tab-reports" class="tab-content">
            <div class="card-inner">
                <div class="card-header">
                    <h2 class="card-title">eBook Reports & Analytics</h2>
                    <div class="header-actions">
                        <button class="btn-export" onclick="exportToCSV()">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2 2v-4"/>
                                <polyline points="7 10 12 15 17 10"/>
                                <line x1="12" y1="15" x2="12" y2="3"/>
                            </svg>
                            Export CSV
                        </button>
                    </div>
                </div>
                
                <!-- Top Users Section -->
                <div class="report-card full-width" style="margin-bottom: 24px;">
                    <h3>🏆 Top 10 Library Users</h3>
                    <div class="report-chart" id="topUsersContainer">
                        <div class="text-center" style="padding: 40px;">
                            <div class="spinner" style="margin: 0 auto;"></div>
                            <p>Loading top users...</p>
                        </div>
                    </div>
                </div>
                
                <div class="reports-grid">
                    <div class="report-card full-width">
                        <h3>eBook Request Trends</h3>
                        <div class="report-chart">
                            <?php
                            $trends = $pdo->query('
                                SELECT 
                                    DATE(created_at) as request_day,
                                    COUNT(*) as total_requests,
                                    SUM(CASE WHEN status = "approved" THEN 1 ELSE 0 END) as approved,
                                    SUM(CASE WHEN status = "rejected" THEN 1 ELSE 0 END) as rejected
                                FROM ebook_request
                                WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
                                GROUP BY DATE(created_at)
                                ORDER BY request_day DESC
                                LIMIT 10
                            ')->fetchAll(PDO::FETCH_ASSOC);
                            ?>
                            
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>Date</th>
                                        <th>Total Requests</th>
                                        <th>Approved</th>
                                        <th>Rejected</th>
                                        <th>Approval Rate</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($trends)): ?>
                                        <tr>
                                            <td colspan="5" class="text-center">No data available for the last 30 days</td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($trends as $trend): ?>
                                            <tr>
                                                <td><?php echo date('M d, Y', strtotime($trend['request_day'])); ?></td>
                                                <td><?php echo $trend['total_requests']; ?></td>
                                                <td><?php echo $trend['approved']; ?></td>
                                                <td><?php echo $trend['rejected']; ?></td>
                                                <td>
                                                    <?php 
                                                    $rate = $trend['total_requests'] > 0 ? ($trend['approved'] / $trend['total_requests'] * 100) : 0;
                                                    echo number_format($rate, 1) . '%';
                                                    ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    
                    <div class="report-card">
                        <h3>Most Requested eBooks</h3>
                        <div class="report-chart">
                            <?php
                            $popularRequests = $pdo->query('
                                SELECT title, author, price,
                                       COUNT(*) as request_count,
                                       SUM(CASE WHEN status = "approved" THEN 1 ELSE 0 END) as approved_count
                                FROM ebook_request
                                GROUP BY title, author, price
                                ORDER BY request_count DESC
                                LIMIT 5
                            ')->fetchAll(PDO::FETCH_ASSOC);
                            ?>
                            
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>Title</th>
                                        <th>Price</th>
                                        <th>Requests</th>
                                        <th>Approved</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($popularRequests)): ?>
                                        <tr>
                                            <td colspan="4" class="text-center">No data available</td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($popularRequests as $ebook): ?>
                                            <tr>
                                                <td><?php echo htmlspecialchars($ebook['title']); ?></td>
                                                <td>₱<?php echo number_format($ebook['price'], 2); ?></td>
                                                <td><?php echo $ebook['request_count']; ?></td>
                                                <td><?php echo $ebook['approved_count']; ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    
                    <div class="report-card">
                        <h3>Financial Summary</h3>
                        <div class="report-chart">
                            <?php
                            $financialStats = $pdo->query('
                                SELECT 
                                    SUM(price) as total_requested_value,
                                    SUM(CASE WHEN status = "approved" THEN price ELSE 0 END) as total_approved_value,
                                    SUM(CASE WHEN status = "rejected" THEN price ELSE 0 END) as total_rejected_value,
                                    AVG(price) as average_price
                                FROM ebook_request
                                WHERE status IN ("pending", "approved", "rejected")
                            ')->fetch(PDO::FETCH_ASSOC);
                            ?>
                            
                            <div class="stats-grid">
                                <div class="quick-stat">
                                    <div class="stat-value">₱<?php echo number_format($financialStats['total_requested_value'] ?? 0, 2); ?></div>
                                    <div class="stat-label">Total Requested Value</div>
                                </div>
                                <div class="quick-stat success">
                                    <div class="stat-value">₱<?php echo number_format($financialStats['total_approved_value'] ?? 0, 2); ?></div>
                                    <div class="stat-label">Total Approved Value</div>
                                </div>
                                <div class="quick-stat">
                                    <div class="stat-value">₱<?php echo number_format($financialStats['average_price'] ?? 0, 2); ?></div>
                                    <div class="stat-label">Average eBook Price</div>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <div class="report-card full-width">
                        <h3>Top eBooks by Usage</h3>
                        <div class="report-chart">
                            <?php
                            $topEbooks = $pdo->query('
                                SELECT title, author, download_count, view_count,
                                       (download_count + view_count) as total_usage
                                FROM ebooks
                                WHERE is_active = 1
                                ORDER BY total_usage DESC
                                LIMIT 10
                            ')->fetchAll(PDO::FETCH_ASSOC);
                            ?>
                            
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>Title</th>
                                        <th>Author</th>
                                        <th>Downloads</th>
                                        <th>Views</th>
                                        <th>Total Usage</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($topEbooks)): ?>
                                        <tr>
                                            <td colspan="5" class="text-center">No data available</td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($topEbooks as $ebook): ?>
                                            <tr>
                                                <td><?php echo htmlspecialchars($ebook['title']); ?></td>
                                                <td><?php echo htmlspecialchars($ebook['author']); ?></td>
                                                <td><?php echo number_format($ebook['download_count']); ?></td>
                                                <td><?php echo number_format($ebook['view_count']); ?></td>
                                                <td><strong><?php echo number_format($ebook['total_usage']); ?></strong></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Request eBook Modal -->
<div id="requestModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Request New eBook</h2>
            <button class="modal-close" onclick="closeModal('requestModal')">&times;</button>
        </div>
        <form id="requestEbookForm" method="POST">
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                <input type="hidden" name="request_ebook" value="1">
                <input type="hidden" name="requested_by_type" value="staff">
                
                <div class="alert alert-info">
                    <div class="alert-icon">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10"/>
                            <path d="M12 16v-4"/>
                            <path d="M12 8h.01"/>
                        </svg>
                    </div>
                    <div class="alert-content">
                        <p><strong>This request will be sent to the Financial Department for approval.</strong></p>
                        <p>Once approved, you will be notified and the eBook will be added to the library catalog.</p>
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label for="request_title" class="form-label required">Title</label>
                        <input type="text" id="request_title" name="title" class="form-input" 
                               placeholder="Enter eBook title" required>
                    </div>
                    
                    <div class="form-group">
                        <label for="request_author" class="form-label required">Author</label>
                        <input type="text" id="request_author" name="author" class="form-input" 
                               placeholder="Enter author name" required>
                    </div>
                    
                    <div class="form-group">
                        <label for="request_isbn" class="form-label">ISBN</label>
                        <input type="text" id="request_isbn" name="isbn" class="form-input" 
                               placeholder="Enter ISBN number">
                        <small class="form-hint">Optional. Helps identify the exact edition</small>
                    </div>
                    
                    <div class="form-group">
                        <label for="request_category_id" class="form-label">Category</label>
                        <select id="request_category_id" name="category_id" class="form-select">
                            <option value="">Select Category</option>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?php echo $cat['id']; ?>">
                                    <?php echo htmlspecialchars($cat['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label for="request_publisher" class="form-label">Publisher</label>
                        <input type="text" id="request_publisher" name="publisher" class="form-input" 
                               placeholder="Enter publisher name">
                    </div>
                    
                    <div class="form-group">
                        <label for="request_year_published" class="form-label">Year Published</label>
                        <input type="number" id="request_year_published" name="year_published" class="form-input" 
                               value="<?php echo date('Y'); ?>" 
                               min="1900" max="<?php echo date('Y'); ?>"
                               placeholder="Year">
                    </div>
                    
                    <div class="form-group">
                        <label for="request_price" class="form-label required">Estimated Price (₱)</label>
                        <input type="number" id="request_price" name="price" class="form-input" 
                               value="0.00" step="0.01" min="0" required
                               placeholder="0.00">
                        <small class="form-hint">Estimated purchase price from licensed author/publisher</small>
                    </div>
                    
                    <div class="form-group full-width">
                        <label for="request_description" class="form-label">Description</label>
                        <textarea id="request_description" name="description" class="form-textarea" rows="4" 
                                  placeholder="Enter eBook description"></textarea>
                    </div>
                    
                    <div class="form-group full-width">
                        <label for="request_reason" class="form-label required">Reason for Request</label>
                        <textarea id="request_reason" name="reason" class="form-textarea" rows="4" 
                                  placeholder="Explain why this eBook is needed (high demand, academic requirement, etc.)" required></textarea>
                        <small class="form-hint">This will help the financial department evaluate the request</small>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-secondary" onclick="closeModal('requestModal')">Cancel</button>
                <button type="submit" class="btn-primary">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M22 2H2v20h20V2z"/>
                        <path d="M7 10h10"/>
                        <path d="M7 14h4"/>
                        <path d="M16 2v4"/>
                        <path d="M8 2v4"/>
                    </svg>
                    Submit Request
                </button>
            </div>
        </form>
    </div>
</div>

<!-- View Modal -->
<div id="viewModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>eBook Details</h2>
            <button class="modal-close" onclick="closeModal('viewModal')">&times;</button>
        </div>
        <div class="modal-body" id="viewModalContent">
            <div class="modal-loading">
                <div class="spinner"></div>
                <p>Loading eBook details...</p>
            </div>
        </div>
        <div class="modal-footer">
            <button class="btn-secondary" onclick="closeModal('viewModal')">Close</button>
            <button class="btn-primary" id="viewModalEditBtn" onclick="">Edit eBook</button>
        </div>
    </div>
</div>

<!-- Edit Modal -->
<div id="editModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Edit eBook</h2>
            <button class="modal-close" onclick="closeModal('editModal')">&times;</button>
        </div>
        <form id="editEbookForm" method="POST" enctype="multipart/form-data">
            <div class="modal-body" id="editModalContent">
                <div class="modal-loading">
                    <div class="spinner"></div>
                    <p>Loading eBook details...</p>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-secondary" onclick="closeModal('editModal')">Cancel</button>
                <button type="submit" class="btn-primary">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/>
                        <path d="M17 21v-8H7v8"/>
                        <path d="M7 3v5h5"/>
                    </svg>
                    Update eBook
                </button>
            </div>
        </form>
    </div>
</div>

<!-- eBook Request Details Modal -->
<div id="ebookRequestModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>eBook Request Details</h2>
            <button class="modal-close" onclick="closeModal('ebookRequestModal')">&times;</button>
        </div>
        <div class="modal-body" id="ebookRequestModalContent">
            <div class="modal-loading">
                <div class="spinner"></div>
                <p>Loading request details...</p>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn-secondary" onclick="closeModal('ebookRequestModal')">Close</button>
        </div>
    </div>
</div>

<!-- Access Request Details Modal -->
<div id="accessRequestModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Access Request Details</h2>
            <button class="modal-close" onclick="closeModal('accessRequestModal')">&times;</button>
        </div>
        <div class="modal-body" id="accessRequestModalContent">
            <div class="modal-loading">
                <div class="spinner"></div>
                <p>Loading request details...</p>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn-secondary" onclick="closeModal('accessRequestModal')">Close</button>
            <div id="accessRequestActions" style="display: none;">
                <button type="button" class="btn-success" onclick="approveAccessRequest(currentAccessRequestId)">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                        <polyline points="22 4 12 14.01 9 11.01"/>
                    </svg>
                    Approve Request
                </button>
                <button type="button" class="btn-danger" onclick="rejectAccessRequest(currentAccessRequestId)">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"/>
                        <line x1="15" y1="9" x2="9" y2="15"/>
                        <line x1="9" y1="9" x2="15" y2="15"/>
                    </svg>
                    Reject Request
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Access History Modal -->
<div id="accessHistoryModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Access Request History</h2>
            <button class="modal-close" onclick="closeModal('accessHistoryModal')">&times;</button>
        </div>
        <div class="modal-body" id="accessHistoryModalContent">
            <div class="modal-loading">
                <div class="spinner"></div>
                <p>Loading access history...</p>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn-secondary" onclick="closeModal('accessHistoryModal')">Close</button>
        </div>
    </div>
</div>

<!-- Archive Confirmation Modal -->
<div id="archiveModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Archive eBook</h2>
            <button class="modal-close" onclick="closeModal('archiveModal')">&times;</button>
        </div>
        <div class="modal-body">
            <div class="alert alert-warning">
                <div class="alert-icon">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"/>
                        <line x1="12" y1="8" x2="12" y2="12"/>
                        <line x1="12" y1="16" x2="12.01" y2="16"/>
                    </svg>
                </div>
                <div class="alert-content">
                    <p>Are you sure you want to archive <strong id="archiveEbookTitle"></strong>?</p>
                    <p>Archived eBooks will be moved to the Archive History and hidden from users. They can be restored later.</p>
                </div>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn-secondary" onclick="closeModal('archiveModal')">Cancel</button>
            <a href="#" id="archiveEbookLink" class="btn-warning">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M21 8v13H3V8"/>
                    <path d="M1 3h22v5H1z"/>
                    <path d="M10 12h4"/>
                </svg>
                Archive eBook
            </a>
        </div>
    </div>
</div>

<!-- Reject Reason Modal -->
<div id="rejectModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Reject Access Request</h2>
            <button class="modal-close" onclick="closeModal('rejectModal')">&times;</button>
        </div>
        <form id="rejectRequestForm">
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                <input type="hidden" name="action_type" value="reject">
                <input type="hidden" name="request_id" id="rejectRequestId" value="">
                
                <div class="alert alert-warning">
                    <div class="alert-icon">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10"/>
                            <line x1="12" y1="8" x2="12" y2="12"/>
                            <line x1="12" y1="16" x2="12.01" y2="16"/>
                        </svg>
                    </div>
                    <div class="alert-content">
                        <p>Please provide a reason for rejecting this access request:</p>
                    </div>
                </div>
                
                <div class="form-group">
                    <label for="rejection_reason" class="form-label required">Rejection Reason</label>
                    <textarea id="rejection_reason" name="rejection_reason" class="form-textarea" 
                              rows="4" placeholder="Explain why this request is being rejected..." required></textarea>
                    <small class="form-hint">This reason will be shown to the student</small>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-secondary" onclick="closeModal('rejectModal')">Cancel</button>
                <button type="submit" class="btn-danger">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"/>
                        <line x1="15" y1="9" x2="9" y2="15"/>
                        <line x1="9" y1="9" x2="15" y2="15"/>
                    </svg>
                    Reject Request
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Toast Notification -->
<div id="toastContainer"></div>

<script>
const csrfToken = '<?php echo $csrf_token; ?>';
let currentEbookId = null;
let currentEbookTitle = null;
let currentRequestId = null;
let currentAccessRequestId = null;

// Show request modal
function showRequestModal() {
    const modal = document.getElementById('requestModal');
    modal.style.display = 'block';
    document.body.style.overflow = 'hidden';
}

function openTab(tabId, element) {
    // Hide all tab content
    document.querySelectorAll('.tab-content').forEach(tab => {
        tab.classList.remove('active');
    });
    
    // Remove active class from all tab buttons
    document.querySelectorAll('.tab-btn').forEach(btn => {
        btn.classList.remove('active');
    });
    
    // Show selected tab content
    const tabContent = document.getElementById(tabId);
    if (tabContent) {
        tabContent.classList.add('active');
    }
    
    // Add active class to clicked button
    element.classList.add('active');
    
    // Update URL with tab parameter
    const url = new URL(window.location);
    url.searchParams.set('tab', tabId.replace('tab-', ''));
    window.history.pushState({}, '', url);
    
    // If opening reports tab, load top users
    if (tabId === 'tab-reports') {
        loadTopUsers();
    }
}

function toggleSelectAll() {
    const selectAll = document.getElementById('selectAll');
    const checkboxes = document.querySelectorAll('.ebook-checkbox');
    
    checkboxes.forEach(checkbox => {
        checkbox.checked = selectAll.checked;
    });
}

function confirmBulkAction() {
    const action = document.querySelector('[name="bulk_action"]').value;
    const selected = document.querySelectorAll('.ebook-checkbox:checked');
    
    if (!action) {
        showToast('Please select a bulk action', 'error');
        return false;
    }
    
    if (selected.length === 0) {
        showToast('Please select at least one eBook', 'error');
        return false;
    }
    
    let message = `Are you sure you want to archive ${selected.length} eBook(s)?\n\nArchived eBooks will be moved to the Archive History and hidden from users. They can be restored later.`;
    
    return confirm(message);
}

function showViewModal(ebookId) {
    currentEbookId = ebookId;
    const modal = document.getElementById('viewModal');
    const content = document.getElementById('viewModalContent');
    
    // Show loading state
    content.innerHTML = `
        <div class="modal-loading">
            <div class="spinner"></div>
            <p>Loading eBook details...</p>
        </div>
    `;
    
    // Show modal
    modal.style.display = 'block';
    document.body.style.overflow = 'hidden';
    
    // Load eBook data via AJAX
    fetch(`?modal=view&ebook_id=${ebookId}`)
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                renderViewModal(data.data);
            } else {
                content.innerHTML = `
                    <div class="alert alert-error">
                        <div class="alert-icon">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="10"/>
                                <line x1="12" y1="8" x2="12" y2="12"/>
                                <line x1="12" y1="16" x2="12.01" y2="16"/>
                            </svg>
                        </div>
                        <div class="alert-content">${data.message || 'Failed to load eBook details'}</div>
                    </div>
                `;
            }
        })
        .catch(error => {
            console.error('Error:', error);
            content.innerHTML = `
                <div class="alert alert-error">
                    <div class="alert-icon">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10"/>
                            <line x1="12" y1="8" x2="12" y2="12"/>
                            <line x1="12" y1="16" x2="12.01" y2="16"/>
                        </svg>
                    </div>
                    <div class="alert-content">Failed to load eBook details. Please try again.</div>
                </div>
            `;
        });
}

function renderViewModal(ebook) {
    const content = document.getElementById('viewModalContent');
    const editBtn = document.getElementById('viewModalEditBtn');
    
    // Format file size
    function formatFileSize(bytes) {
        if (bytes >= 1073741824) {
            return (bytes / 1073741824).toFixed(2) + ' GB';
        } else if (bytes >= 1048576) {
            return (bytes / 1048576).toFixed(2) + ' MB';
        } else if (bytes >= 1024) {
            return (bytes / 1024).toFixed(2) + ' KB';
        } else {
            return bytes + ' bytes';
        }
    }
    
    // Get file icon
    function getFileIcon(format) {
        const icons = {
            'pdf': '📕',
            'epub': '📘',
            'mobi': '📗',
            'doc': '📄',
            'docx': '📄',
            'txt': '📝'
        };
        return icons[format.toLowerCase()] || '📁';
    }
    
    // Format date
    function formatDate(dateString) {
        const date = new Date(dateString);
        return date.toLocaleDateString('en-US', { 
            year: 'numeric', 
            month: 'long', 
            day: 'numeric' 
        });
    }
    
    editBtn.onclick = () => {
        closeModal('viewModal');
        showEditModal(ebook.id);
    };
    
    content.innerHTML = `
        <div class="ebook-detail-view">
            <div class="ebook-detail-header">
                ${ebook.cover_image ? `
                    <img src="../uploads/ebook_covers/${escapeHtml(ebook.cover_image)}" 
                         alt="Cover" class="ebook-detail-cover">
                ` : `
                    <div class="ebook-detail-cover placeholder">
                        <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/>
                            <polyline points="17 21 17 13 7 13 7 21"/>
                            <polyline points="7 3 7 8 15 8"/>
                        </svg>
                    </div>
                `}
                <div class="ebook-detail-title">
                    <h1>${escapeHtml(ebook.title)}</h1>
                    <h2>by ${escapeHtml(ebook.author)}</h2>
                    <div class="ebook-detail-meta">
                        ${ebook.isbn ? `
                            <span class="meta-item">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <rect x="3" y="3" width="18" height="18" rx="2" ry="2"/>
                                    <path d="M7 7h10"/>
                                    <path d="M7 12h10"/>
                                    <path d="M7 17h4"/>
                                </svg>
                                ISBN: ${escapeHtml(ebook.isbn)}
                            </span>
                        ` : ''}
                        <span class="meta-item">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="3" y="3" width="7" height="7"/>
                                <rect x="14" y="3" width="7" height="7"/>
                                <rect x="14" y="14" width="7" height="7"/>
                                <rect x="3" y="14" width="7" height="7"/>
                            </svg>
                            Category: ${escapeHtml(ebook.category_name || 'Uncategorized')}
                        </span>
                        <span class="meta-item">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="3" y="4" width="18" height="18" rx="2" ry="2"/>
                                <line x1="16" y1="2" x2="16" y2="6"/>
                                <line x1="8" y1="2" x2="8" y2="6"/>
                                <line x1="3" y1="10" x2="21" y2="10"/>
                            </svg>
                            Year: ${escapeHtml(ebook.year_published)}
                        </span>
                        <span class="meta-item">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="10"/>
                                <path d="M12 8v8"/>
                                <path d="M8 12h8"/>
                            </svg>
                            Price: ₱${parseFloat(ebook.price).toFixed(2)}
                        </span>
                    </div>
                </div>
            </div>
            
            <div class="ebook-detail-stats">
                <div class="stat-box">
                    <div class="stat-value">${getFileIcon(ebook.file_format)}</div>
                    <div class="stat-label">${ebook.file_format.toUpperCase()} Format</div>
                </div>
                <div class="stat-box">
                    <div class="stat-value">${formatFileSize(ebook.file_size)}</div>
                    <div class="stat-label">File Size</div>
                </div>
                <div class="stat-box">
                    <div class="stat-value">${parseInt(ebook.download_count).toLocaleString()}</div>
                    <div class="stat-label">Downloads</div>
                </div>
                <div class="stat-box">
                    <div class="stat-value">${parseInt(ebook.view_count).toLocaleString()}</div>
                    <div class="stat-label">Views</div>
                </div>
            </div>
            
            <div class="ebook-detail-info">
                <div class="info-section">
                    <h3>Description</h3>
                    <p>${ebook.description ? nl2br(escapeHtml(ebook.description)) : 'No description available.'}</p>
                </div>
                
                <div class="info-grid">
                    <div class="info-item">
                        <label>Publisher</label>
                        <span>${escapeHtml(ebook.publisher || 'Not specified')}</span>
                    </div>
                    <div class="info-item">
                        <label>Price</label>
                        <span class="price-value">₱${parseFloat(ebook.price).toFixed(2)}</span>
                    </div>
                    <div class="info-item">
                        <label>Access Type</label>
                        <span class="badge ${ebook.access_type == 'free' ? 'badge-success' : 'badge-warning'}">
                            ${ebook.access_type == 'free' ? 'Free Access' : 'Restricted Access'}
                        </span>
                    </div>
                    <div class="info-item">
                        <label>Access Duration</label>
                        <span>${ebook.access_duration_days} days</span>
                    </div>
                    <div class="info-item">
                        <label>Permissions</label>
                        <span>
                            ${ebook.view_only ? 'View Only' : `View ${ebook.allow_download ? '& Download' : ''}`}
                        </span>
                    </div>
                    <div class="info-item">
                        <label>Uploaded By</label>
                        <span>${escapeHtml(ebook.uploader_name || 'System')}</span>
                    </div>
                    <div class="info-item">
                        <label>Upload Date</label>
                        <span>${formatDate(ebook.created_at)}</span>
                    </div>
                </div>
                
                <div class="info-section">
                    <h3>File Information</h3>
                    <div class="file-info">
                        <div class="file-icon">${getFileIcon(ebook.file_format)}</div>
                        <div class="file-details">
                            <strong>${escapeHtml(ebook.file_path)}</strong>
                            <div class="file-meta">
                                <span>Format: ${ebook.file_format.toUpperCase()}</span>
                                <span>Size: ${formatFileSize(ebook.file_size)}</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="ebook-detail-actions">
                <a href="../uploads/ebooks/${escapeHtml(ebook.file_path)}" 
                   class="btn-primary" target="_blank" download>
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2 2v-4"/>
                        <polyline points="17 10 12 15 7 10"/>
                        <line x1="12" y1="15" x2="12" y2="3"/>
                    </svg>
                    Download eBook
                </a>
                <a href="../uploads/ebooks/${escapeHtml(ebook.file_path)}" 
                   class="btn-secondary" target="_blank">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="4"/>
                        <path d="M16 8v5a3 3 0 0 0 6 0v-1a10 10 0 1 0-4 8"/>
                    </svg>
                    Preview in Browser
                </a>
            </div>
        </div>
    `;
}

function showEditModal(ebookId) {
    currentEbookId = ebookId;
    const modal = document.getElementById('editModal');
    const content = document.getElementById('editModalContent');
    
    // Show loading state
    content.innerHTML = `
        <div class="modal-loading">
            <div class="spinner"></div>
            <p>Loading eBook details...</p>
        </div>
    `;
    
    // Show modal
    modal.style.display = 'block';
    document.body.style.overflow = 'hidden';
    
    // Load eBook data via AJAX
    fetch(`?modal=edit&ebook_id=${ebookId}`)
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                renderEditModal(data.data);
            } else {
                content.innerHTML = `
                    <div class="alert alert-error">
                        <div class="alert-icon">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="10"/>
                                <line x1="12" y1="8" x2="12" y2="12"/>
                                <line x1="12" y1="16" x2="12.01" y2="16"/>
                            </svg>
                        </div>
                        <div class="alert-content">${data.message || 'Failed to load eBook details'}</div>
                    </div>
                `;
            }
        })
        .catch(error => {
            console.error('Error:', error);
            content.innerHTML = `
                <div class="alert alert-error">
                    <div class="alert-icon">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10"/>
                            <line x1="12" y1="8" x2="12" y2="12"/>
                            <line x1="12" y1="16" x2="12.01" y2="16"/>
                        </svg>
                    </div>
                    <div class="alert-content">Failed to load eBook details. Please try again.</div>
                </div>
            `;
        });
}

function renderEditModal(ebook) {
    const content = document.getElementById('editModalContent');
    
    content.innerHTML = `
        <input type="hidden" name="csrf_token" value="${csrfToken}">
        <input type="hidden" name="update_ebook_modal" value="1">
        <input type="hidden" name="ebook_id" value="${ebook.id}">
        
        <div class="form-grid">
            <div class="form-group">
                <label for="edit_title" class="form-label required">Title</label>
                <input type="text" id="edit_title" name="title" class="form-input" 
                       value="${escapeHtml(ebook.title)}" 
                       placeholder="Enter eBook title" required>
            </div>
            
            <div class="form-group">
                <label for="edit_author" class="form-label required">Author</label>
                <input type="text" id="edit_author" name="author" class="form-input" 
                       value="${escapeHtml(ebook.author)}" 
                       placeholder="Enter author name" required>
            </div>
            
            <div class="form-group">
                <label for="edit_isbn" class="form-label">ISBN</label>
                <input type="text" id="edit_isbn" name="isbn" class="form-input" 
                       value="${escapeHtml(ebook.isbn || '')}"
                       placeholder="Enter ISBN number">
            </div>
            
            <div class="form-group">
                <label for="edit_category_id" class="form-label">Category</label>
                <select id="edit_category_id" name="category_id" class="form-select">
                    <option value="">Select Category</option>
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?php echo $cat['id']; ?>" 
                            ${ebook.category_id == <?php echo $cat['id']; ?> ? 'selected' : ''}>
                            <?php echo htmlspecialchars($cat['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            
            <div class="form-group">
                <label for="edit_publisher" class="form-label">Publisher</label>
                <input type="text" id="edit_publisher" name="publisher" class="form-input" 
                       value="${escapeHtml(ebook.publisher || '')}"
                       placeholder="Enter publisher name">
            </div>
            
            <div class="form-group">
                <label for="edit_year_published" class="form-label">Year Published</label>
                <input type="number" id="edit_year_published" name="year_published" class="form-input" 
                       value="${escapeHtml(ebook.year_published || new Date().getFullYear())}" 
                       min="1900" max="${new Date().getFullYear()}"
                       placeholder="Year">
            </div>
            
            <div class="form-group">
                <label for="edit_price" class="form-label">Price (₱)</label>
                <input type="number" id="edit_price" name="price" class="form-input" 
                       value="${parseFloat(ebook.price || 0).toFixed(2)}" step="0.01" min="0"
                       placeholder="0.00">
                <small class="form-hint">Purchase price from licensed author</small>
            </div>
            
            <div class="form-group full-width">
                <label for="edit_description" class="form-label">Description</label>
                <textarea id="edit_description" name="description" class="form-textarea" rows="4" 
                          placeholder="Enter eBook description">${escapeHtml(ebook.description || '')}</textarea>
            </div>
            
            <div class="form-group">
                <label for="edit_cover_image" class="form-label">Cover Image</label>
                <input type="file" id="edit_cover_image" name="cover_image" class="form-input-file" 
                       accept=".jpg,.jpeg,.png,.gif,.webp">
                <small class="form-hint">Leave empty to keep current cover. Max 5MB. Allowed: JPG, PNG, GIF, WebP</small>
                ${ebook.cover_image ? `
                    <div style="margin-top: 8px;">
                        <small>Current cover: ${escapeHtml(ebook.cover_image)}</small>
                    </div>
                ` : ''}
            </div>
            
            <div class="form-group">
                <label for="edit_ebook_file" class="form-label">eBook File</label>
                <input type="file" id="edit_ebook_file" name="ebook_file" class="form-input-file" 
                       accept=".pdf,.epub,.mobi,.doc,.docx,.txt">
                <small class="form-hint">Leave empty to keep current file. Max 100MB. Allowed: PDF, EPUB, MOBI, DOC, TXT</small>
            </div>
            
            <div class="form-group">
                <label for="edit_access_type" class="form-label required">Access Type</label>
                <select id="edit_access_type" name="access_type" class="form-select" required>
                    <option value="free" ${ebook.access_type == 'free' ? 'selected' : ''}>Free Access</option>
                    <option value="restricted" ${ebook.access_type == 'restricted' ? 'selected' : ''}>Restricted Access (Requires Approval)</option>
                </select>
            </div>
            
            <div class="form-group">
                <label for="edit_access_duration_days" class="form-label">Access Duration (Days)</label>
                <input type="number" id="edit_access_duration_days" name="access_duration_days" 
                       class="form-input" value="${ebook.access_duration_days || 7}" 
                       min="1" max="365" required
                       placeholder="Number of days">
                <small class="form-hint">How long students can access after approval</small>
            </div>
            
            <div class="form-group">
                <div class="checkbox-group">
                    <input type="checkbox" id="edit_view_only" name="view_only" value="1" 
                           ${ebook.view_only ? 'checked' : ''}
                           class="checkbox-input">
                    <label for="edit_view_only" class="checkbox-label">
                        <span class="checkbox-custom"></span>
                        View Only (No Download)
                    </label>
                </div>
            </div>
            
            <div class="form-group">
                <div class="checkbox-group">
                    <input type="checkbox" id="edit_allow_download" name="allow_download" value="1" 
                           ${ebook.allow_download ? 'checked' : ''}
                           class="checkbox-input">
                    <label for="edit_allow_download" class="checkbox-label">
                        <span class="checkbox-custom"></span>
                        Allow Download
                    </label>
                </div>
            </div>
            
            <div class="form-group">
                <div class="checkbox-group">
                    <input type="checkbox" id="edit_is_active" name="is_active" value="1" 
                           ${ebook.is_active ? 'checked' : ''}
                           class="checkbox-input">
                    <label for="edit_is_active" class="checkbox-label">
                        <span class="checkbox-custom"></span>
                        Active (Visible to Users)
                    </label>
                </div>
            </div>
        </div>
    `;
}

function showArchiveModal(ebookId, ebookTitle) {
    currentEbookId = ebookId;
    currentEbookTitle = ebookTitle;
    
    document.getElementById('archiveEbookTitle').textContent = ebookTitle;
    document.getElementById('archiveEbookLink').href = `ebooks.php?archive_id=${ebookId}&csrf_token=${csrfToken}`;
    
    const modal = document.getElementById('archiveModal');
    modal.style.display = 'block';
    document.body.style.overflow = 'hidden';
}

function showAccessHistoryModal(requestId) {
    currentAccessRequestId = requestId;
    const modal = document.getElementById('accessHistoryModal');
    const content = document.getElementById('accessHistoryModalContent');
    
    // Show loading state
    content.innerHTML = `
        <div class="modal-loading">
            <div class="spinner"></div>
            <p>Loading access history...</p>
        </div>
    `;
    
    // Show modal
    modal.style.display = 'block';
    document.body.style.overflow = 'hidden';
    
    // Load history data via AJAX
    fetch(`?get_history=1&request_id=${requestId}`)
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                renderAccessHistoryModal(data.data);
            } else {
                content.innerHTML = `
                    <div class="alert alert-error">
                        <div class="alert-icon">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="10"/>
                                <line x1="12" y1="8" x2="12" y2="12"/>
                                <line x1="12" y1="16" x2="12.01" y2="16"/>
                            </svg>
                        </div>
                        <div class="alert-content">${data.message || 'Failed to load history'}</div>
                    </div>
                `;
            }
        })
        .catch(error => {
            console.error('Error:', error);
            content.innerHTML = `
                <div class="alert alert-error">
                    <div class="alert-icon">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10"/>
                            <line x1="12" y1="8" x2="12" y2="12"/>
                            <line x1="12" y1="16" x2="12.01" y2="16"/>
                        </svg>
                    </div>
                    <div class="alert-content">Failed to load access history. Please try again.</div>
                </div>
            `;
        });
}

function renderAccessHistoryModal(request) {
    const content = document.getElementById('accessHistoryModalContent');
    
    function formatDateTime(dateString) {
        if (!dateString) return 'Not set';
        const date = new Date(dateString);
        return date.toLocaleDateString('en-US', { 
            year: 'numeric', 
            month: 'long', 
            day: 'numeric',
            hour: '2-digit',
            minute: '2-digit'
        });
    }
    
    let logsHtml = '';
    if (request.access_logs && request.access_logs.length > 0) {
        request.access_logs.forEach(log => {
            logsHtml += `
                <tr>
                    <td>${formatDateTime(log.access_date)}</td>
                    <td>${log.access_type || 'Access'}</td>
                    <td>${log.ip_address || 'N/A'}</td>
                    <td>${log.user_agent ? escapeHtml(log.user_agent.substring(0, 50)) + '...' : 'N/A'}</td>
                </tr>
            `;
        });
    } else {
        logsHtml = `
            <tr>
                <td colspan="4" class="text-center">No access logs found</td>
            </tr>
        `;
    }
    
    content.innerHTML = `
        <div class="request-detail-view">
            <div class="request-detail-header">
                <h2>Access Request History</h2>
                <div class="request-status">
                    <span class="badge badge-info">Request #${request.id}</span>
                </div>
            </div>
            
            <div class="info-section">
                <h3>Request Summary</h3>
                <div class="info-grid">
                    <div class="info-item">
                        <label>eBook</label>
                        <span>${escapeHtml(request.ebook_title)}</span>
                    </div>
                    <div class="info-item">
                        <label>Student</label>
                        <span>${escapeHtml(request.patron_name)} (${escapeHtml(request.library_id)})</span>
                    </div>
                    <div class="info-item">
                        <label>Access Period</label>
                        <span>${formatDateTime(request.access_start_date)} to ${formatDateTime(request.access_expiry_date)}</span>
                    </div>
                    <div class="info-item">
                        <label>Duration</label>
                        <span>${request.duration_days} days</span>
                    </div>
                    <div class="info-item">
                        <label>Status</label>
                        <span class="badge badge-success">Approved</span>
                    </div>
                    <div class="info-item">
                        <label>Days Expired</label>
                        <span>${request.days_expired > 0 ? request.days_expired + ' days ago' : 'Not expired'}</span>
                    </div>
                    <div class="info-item">
                        <label>Approved By</label>
                        <span>${escapeHtml(request.approver_name)}</span>
                    </div>
                    <div class="info-item">
                        <label>Approval Date</label>
                        <span>${formatDateTime(request.approved_at)}</span>
                    </div>
                </div>
            </div>
            
            <div class="info-section">
                <h3>Access Logs</h3>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Access Date</th>
                                <th>Action</th>
                                <th>IP Address</th>
                                <th>User Agent</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${logsHtml}
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    `;
}

// eBook Request Functions
function showEbookRequestModal(requestId) {
    currentRequestId = requestId;
    const modal = document.getElementById('ebookRequestModal');
    const content = document.getElementById('ebookRequestModalContent');
    
    // Show loading state
    content.innerHTML = `
        <div class="modal-loading">
            <div class="spinner"></div>
            <p>Loading request details...</p>
        </div>
    `;
    
    // Show modal
    modal.style.display = 'block';
    document.body.style.overflow = 'hidden';
    
    // Load request data via AJAX
    fetch(`?get_ebook_request=1&request_id=${requestId}`)
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                renderEbookRequestModal(data.data);
            } else {
                content.innerHTML = `
                    <div class="alert alert-error">
                        <div class="alert-icon">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="10"/>
                                <line x1="12" y1="8" x2="12" y2="12"/>
                                <line x1="12" y1="16" x2="12.01" y2="16"/>
                            </svg>
                        </div>
                        <div class="alert-content">${data.message || 'Failed to load request details'}</div>
                    </div>
                `;
            }
        })
        .catch(error => {
            console.error('Error:', error);
            content.innerHTML = `
                <div class="alert alert-error">
                    <div class="alert-icon">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10"/>
                            <line x1="12" y1="8" x2="12" y2="12"/>
                            <line x1="12" y1="16" x2="12.01" y2="16"/>
                        </svg>
                    </div>
                    <div class="alert-content">Failed to load request details. Please try again.</div>
                </div>
            `;
        });
}

function renderEbookRequestModal(request) {
    const content = document.getElementById('ebookRequestModalContent');
    
    // Format date
    function formatDate(dateString) {
        if (!dateString) return 'Not set';
        const date = new Date(dateString);
        return date.toLocaleDateString('en-US', { 
            year: 'numeric', 
            month: 'long', 
            day: 'numeric' 
        });
    }
    
    // Format date time
    function formatDateTime(dateString) {
        if (!dateString) return 'Not set';
        const date = new Date(dateString);
        return date.toLocaleDateString('en-US', { 
            year: 'numeric', 
            month: 'long', 
            day: 'numeric',
            hour: '2-digit',
            minute: '2-digit'
        });
    }
    
    // Get status badge
    function getStatusBadge(status) {
        const badges = {
            'pending': '<span class="badge badge-warning">Pending</span>',
            'approved': '<span class="badge badge-success">Approved</span>',
            'rejected': '<span class="badge badge-danger">Rejected</span>',
            'completed': '<span class="badge badge-info">Completed</span>'
        };
        return badges[status] || '<span class="badge badge-secondary">' + status + '</span>';
    }
    
    content.innerHTML = `
        <div class="request-detail-view">
            <div class="request-detail-header">
                <h2>eBook Request #${request.id}</h2>
                <div class="request-status">
                    ${getStatusBadge(request.status)}
                </div>
            </div>
            
            <div class="info-grid">
                <div class="info-section">
                    <h3>Request Details</h3>
                    <div class="info-grid">
                        <div class="info-item">
                            <label>Title</label>
                            <span>${escapeHtml(request.title)}</span>
                        </div>
                        <div class="info-item">
                            <label>Author</label>
                            <span>${escapeHtml(request.author)}</span>
                        </div>
                        <div class="info-item">
                            <label>ISBN</label>
                            <span>${request.isbn ? escapeHtml(request.isbn) : '<em>Not provided</em>'}</span>
                        </div>
                        <div class="info-item">
                            <label>Category</label>
                            <span>${escapeHtml(request.category_name || 'Uncategorized')}</span>
                        </div>
                        <div class="info-item">
                            <label>Publisher</label>
                            <span>${request.publisher ? escapeHtml(request.publisher) : '<em>Not provided</em>'}</span>
                        </div>
                        <div class="info-item">
                            <label>Year Published</label>
                            <span>${request.year_published || '<em>Not provided</em>'}</span>
                        </div>
                        <div class="info-item">
                            <label>Price</label>
                            <span class="price-value">₱${parseFloat(request.price).toFixed(2)}</span>
                        </div>
                    </div>
                </div>
                
                <div class="info-section">
                    <h3>Request Information</h3>
                    <div class="info-grid">
                        <div class="info-item full-width">
                            <label>Reason for Request</label>
                            <div class="reason-box" style="background: #f8fafc; padding: 16px; border-radius: 8px; border: 1px solid #e5e7eb; margin-top: 8px;">
                                <p style="margin: 0; line-height: 1.6; color: #4b5563;">${escapeHtml(request.reason || 'No reason provided')}</p>
                            </div>
                        </div>
                        <div class="info-item">
                            <label>Description</label>
                            <span>${request.description ? escapeHtml(request.description) : '<em>No description</em>'}</span>
                        </div>
                        <div class="info-item">
                            <label>Requester</label>
                            <span>${escapeHtml(request.requested_by_name)}</span>
                        </div>
                        <div class="info-item">
                            <label>Requester Type</label>
                            <span>${escapeHtml(request.requested_by_type)}</span>
                        </div>
                        <div class="info-item">
                            <label>Request Date</label>
                            <span>${formatDateTime(request.created_at)}</span>
                        </div>
                    </div>
                </div>
                
                ${request.status !== 'pending' ? `
                    <div class="info-section">
                        <h3>Approval Information</h3>
                        <div class="info-grid">
                            <div class="info-item">
                                <label>Status</label>
                                ${getStatusBadge(request.status)}
                            </div>
                            ${request.approved_by ? `
                                <div class="info-item">
                                    <label>Approved By</label>
                                    <span>${escapeHtml(request.approver_name)}</span>
                                </div>
                                <div class="info-item">
                                    <label>Approval Date</label>
                                    <span>${formatDateTime(request.approved_at)}</span>
                                </div>
                            ` : ''}
                            ${request.rejection_reason ? `
                                <div class="info-item full-width">
                                    <label>Rejection Reason</label>
                                    <div class="alert alert-danger" style="margin-top: 8px;">
                                        ${escapeHtml(request.rejection_reason)}
                                    </div>
                                </div>
                            ` : ''}
                            ${request.financial_dept_notes ? `
                                <div class="info-item full-width">
                                    <label>Financial Department Notes</label>
                                    <div class="alert alert-info" style="margin-top: 8px;">
                                        ${escapeHtml(request.financial_dept_notes)}
                                    </div>
                                </div>
                            ` : ''}
                            ${request.ebook_id ? `
                                <div class="info-item">
                                    <label>Created eBook</label>
                                    <span>
                                        <a href="?modal=view&ebook_id=${request.ebook_id}" target="_blank">
                                            ${escapeHtml(request.created_ebook_title || 'View eBook')}
                                        </a>
                                    </span>
                                </div>
                            ` : ''}
                        </div>
                    </div>
                ` : ''}
            </div>
        </div>
    `;
}

// Access Request Functions
function showAccessRequestModal(requestId) {
    currentAccessRequestId = requestId;
    const modal = document.getElementById('accessRequestModal');
    const content = document.getElementById('accessRequestModalContent');
    const actions = document.getElementById('accessRequestActions');
    
    // Show loading state
    content.innerHTML = `
        <div class="modal-loading">
            <div class="spinner"></div>
            <p>Loading request details...</p>
        </div>
    `;
    actions.style.display = 'none';
    
    // Show modal
    modal.style.display = 'block';
    document.body.style.overflow = 'hidden';
    
    // Load request data via AJAX
    fetch(`?get_request=1&request_id=${requestId}`)
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                renderAccessRequestModal(data.data);
                if (data.data.status === 'pending') {
                    actions.style.display = 'flex';
                    actions.style.gap = '10px';
                }
            } else {
                content.innerHTML = `
                    <div class="alert alert-error">
                        <div class="alert-icon">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="10"/>
                                <line x1="12" y1="8" x2="12" y2="12"/>
                                <line x1="12" y1="16" x2="12.01" y2="16"/>
                            </svg>
                        </div>
                        <div class="alert-content">${data.message || 'Failed to load request details'}</div>
                    </div>
                `;
            }
        })
        .catch(error => {
            console.error('Error:', error);
            content.innerHTML = `
                <div class="alert alert-error">
                    <div class="alert-icon">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10"/>
                            <line x1="12" y1="8" x2="12" y2="12"/>
                            <line x1="12" y1="16" x2="12.01" y2="16"/>
                        </svg>
                    </div>
                    <div class="alert-content">Failed to load request details. Please try again.</div>
                </div>
            `;
        });
}

function renderAccessRequestModal(request) {
    const content = document.getElementById('accessRequestModalContent');
    
    // Format date
    function formatDate(dateString) {
        if (!dateString) return 'Not set';
        const date = new Date(dateString);
        return date.toLocaleDateString('en-US', { 
            year: 'numeric', 
            month: 'long', 
            day: 'numeric' 
        });
    }
    
    // Format date time
    function formatDateTime(dateString) {
        if (!dateString) return 'Not set';
        const date = new Date(dateString);
        return date.toLocaleDateString('en-US', { 
            year: 'numeric', 
            month: 'long', 
            day: 'numeric',
            hour: '2-digit',
            minute: '2-digit'
        });
    }
    
    // Get status badge
    function getStatusBadge(status) {
        const badges = {
            'pending': '<span class="badge badge-warning">Pending</span>',
            'approved': '<span class="badge badge-success">Approved</span>',
            'rejected': '<span class="badge badge-danger">Rejected</span>',
            'expired': '<span class="badge badge-secondary">Expired</span>'
        };
        return badges[status] || '<span class="badge badge-secondary">' + status + '</span>';
    }
    
    content.innerHTML = `
        <div class="request-detail-view">
            <div class="request-detail-header">
                <h2>Access Request #${request.id}</h2>
                <div class="request-status">
                    ${getStatusBadge(request.status)}
                    ${request.status === 'approved' && request.days_remaining ? 
                        `<span class="badge ${request.days_remaining <= 3 ? 'badge-warning' : 'badge-info'}" style="margin-left: 8px;">
                            ${request.days_remaining} days remaining
                        </span>` : ''
                    }
                </div>
            </div>
            
            <div class="info-grid">
                <div class="info-section">
                    <h3>Request Information</h3>
                    <div class="info-grid">
                        <div class="info-item">
                            <label>eBook Title</label>
                            <span>${escapeHtml(request.ebook_title)}</span>
                        </div>
                        <div class="info-item">
                            <label>Author</label>
                            <span>${escapeHtml(request.author)}</span>
                        </div>
                        <div class="info-item">
                            <label>Price</label>
                            <span class="price-value">₱${parseFloat(request.price).toFixed(2)}</span>
                        </div>
                        <div class="info-item">
                            <label>Access Type</label>
                            <span class="badge badge-warning">Restricted</span>
                        </div>
                        <div class="info-item">
                            <label>Access Duration</label>
                            <span>${request.access_duration_days} days</span>
                        </div>
                    </div>
                </div>
                
                <div class="info-section">
                    <h3>Student Information</h3>
                    <div class="info-grid">
                        <div class="info-item">
                            <label>Name</label>
                            <span>${escapeHtml(request.patron_name)}</span>
                        </div>
                        <div class="info-item">
                            <label>Library ID</label>
                            <span>${escapeHtml(request.library_id)}</span>
                        </div>
                        <div class="info-item">
                            <label>Email</label>
                            <span>${escapeHtml(request.email)}</span>
                        </div>
                        <div class="info-item">
                            <label>Department</label>
                            <span>${escapeHtml(request.department || 'Not specified')}</span>
                        </div>
                    </div>
                </div>
                
                <div class="info-section">
                    <h3>Borrowing Activity</h3>
                    <div class="info-grid">
                        <div class="info-item">
                            <label>Total Borrows</label>
                            <span class="${request.total_borrows >= 5 ? 'badge badge-success' : ''}">${request.total_borrows || 0}</span>
                        </div>
                        <div class="info-item">
                            <label>Returned Books</label>
                            <span>${request.returned_books || 0}</span>
                        </div>
                        <div class="info-item">
                            <label>Active Borrows</label>
                            <span>${request.active_borrows || 0}</span>
                        </div>
                        <div class="info-item">
                            <label>Unique Books</label>
                            <span>${request.unique_books_borrowed || 0}</span>
                        </div>
                        <div class="info-item">
                            <label>Student Ranking</label>
                            <span>${request.patron_ranking ? '#' + request.patron_ranking : 'N/A'}</span>
                        </div>
                        <div class="info-item">
                            <label>Last Borrow Date</label>
                            <span>${request.last_borrow_date ? formatDate(request.last_borrow_date) : 'Never'}</span>
                        </div>
                    </div>
                    ${request.patron_ranking <= 10 ? `
                        <div class="alert alert-success" style="margin-top: 12px;">
                            <div class="alert-icon">🏆</div>
                            <div class="alert-content">
                                <strong>Top ${request.patron_ranking} User!</strong> This student is among the most active library users.
                            </div>
                        </div>
                    ` : ''}
                </div>
                
                <div class="info-section">
                    <h3>Request Details</h3>
                    <div class="info-grid">
                        <div class="info-item">
                            <label>Request Date</label>
                            <span>${formatDateTime(request.request_date)}</span>
                        </div>
                        <div class="info-item full-width">
                            <label>Reason for Request</label>
                            <div class="reason-box" style="background: #f8fafc; padding: 16px; border-radius: 8px; border: 1px solid #e5e7eb; margin-top: 8px;">
                                <p style="margin: 0; line-height: 1.6; color: #4b5563;">${escapeHtml(request.reason || 'No reason provided')}</p>
                            </div>
                        </div>
                        ${request.approved_by ? `
                            <div class="info-item">
                                <label>Approved By</label>
                                <span>${escapeHtml(request.approver_name)}</span>
                            </div>
                            <div class="info-item">
                                <label>Approval Date</label>
                                <span>${formatDateTime(request.approved_at)}</span>
                            </div>
                        ` : ''}
                        ${request.access_start_date ? `
                            <div class="info-item">
                                <label>Access Start Date</label>
                                <span>${formatDate(request.access_start_date)}</span>
                            </div>
                        ` : ''}
                        ${request.access_expiry_date ? `
                            <div class="info-item">
                                <label>Access Expiry Date</label>
                                <span>${formatDate(request.access_expiry_date)}</span>
                            </div>
                        ` : ''}
                        ${request.rejection_reason ? `
                            <div class="info-item full-width">
                                <label>Rejection Reason</label>
                                <div class="alert alert-danger" style="margin-top: 8px;">
                                    ${escapeHtml(request.rejection_reason)}
                                </div>
                            </div>
                        ` : ''}
                    </div>
                </div>
            </div>
        </div>
    `;
}

function approveAccessRequest(requestId) {
    if (!confirm('Are you sure you want to approve this access request? The student will have access for the specified duration.')) {
        return;
    }
    
    const formData = new FormData();
    formData.append('csrf_token', csrfToken);
    formData.append('action_type', 'approve');
    formData.append('request_id', requestId);
    
    fetch('ebooks.php', {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            showToast(data.message, 'success');
            closeModal('accessRequestModal');
            
            // Reload page after a short delay
            setTimeout(() => {
                window.location.reload();
            }, 1500);
        } else {
            showToast(data.message, 'error');
        }
    })
    .catch(error => {
        console.error('Error:', error);
        showToast('An error occurred. Please try again.', 'error');
    });
}

function rejectAccessRequest(requestId) {
    showRejectForm(requestId);
}

function showRejectForm(requestId) {
    currentAccessRequestId = requestId;
    document.getElementById('rejectRequestId').value = requestId;
    closeModal('accessRequestModal');
    
    const modal = document.getElementById('rejectModal');
    modal.style.display = 'block';
    document.body.style.overflow = 'hidden';
}

// Handle request form submission
document.getElementById('requestEbookForm').addEventListener('submit', function(e) {
    e.preventDefault();
    
    const formData = new FormData(this);
    const submitBtn = this.querySelector('button[type="submit"]');
    const originalText = submitBtn.innerHTML;
    
    // Disable submit button
    submitBtn.disabled = true;
    submitBtn.innerHTML = `
        <div class="spinner" style="width: 16px; height: 16px; margin-right: 8px;"></div>
        Submitting...
    `;
    
    fetch('ebooks.php', {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            showToast(data.message, 'success');
            closeModal('requestModal');
            
            // Reload page after a short delay
            setTimeout(() => {
                window.location.reload();
            }, 1500);
        } else {
            showToast(data.message, 'error');
            submitBtn.disabled = false;
            submitBtn.innerHTML = originalText;
        }
    })
    .catch(error => {
        console.error('Error:', error);
        showToast('An error occurred. Please try again.', 'error');
        submitBtn.disabled = false;
        submitBtn.innerHTML = originalText;
    });
});

// Handle reject form submission
document.getElementById('rejectRequestForm').addEventListener('submit', function(e) {
    e.preventDefault();
    
    const formData = new FormData(this);
    const submitBtn = this.querySelector('button[type="submit"]');
    const originalText = submitBtn.innerHTML;
    
    // Disable submit button
    submitBtn.disabled = true;
    submitBtn.innerHTML = `
        <div class="spinner" style="width: 16px; height: 16px; margin-right: 8px;"></div>
        Processing...
    `;
    
    fetch('ebooks.php', {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            showToast(data.message, 'success');
            closeModal('rejectModal');
            
            // Reload page after a short delay
            setTimeout(() => {
                window.location.reload();
            }, 1500);
        } else {
            showToast(data.message, 'error');
            submitBtn.disabled = false;
            submitBtn.innerHTML = originalText;
        }
    })
    .catch(error => {
        console.error('Error:', error);
        showToast('An error occurred. Please try again.', 'error');
        submitBtn.disabled = false;
        submitBtn.innerHTML = originalText;
    });
});

// Handle edit form submission
document.getElementById('editEbookForm').addEventListener('submit', function(e) {
    e.preventDefault();
    
    const formData = new FormData(this);
    const submitBtn = this.querySelector('button[type="submit"]');
    const originalText = submitBtn.innerHTML;
    
    // Disable submit button
    submitBtn.disabled = true;
    submitBtn.innerHTML = `
        <div class="spinner" style="width: 16px; height: 16px; margin-right: 8px;"></div>
        Updating...
    `;
    
    fetch('ebooks.php', {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            showToast(data.message, 'success');
            closeModal('editModal');
            
            // Reload page after a short delay
            setTimeout(() => {
                window.location.reload();
            }, 1500);
        } else {
            showToast(data.message, 'error');
            submitBtn.disabled = false;
            submitBtn.innerHTML = originalText;
        }
    })
    .catch(error => {
        console.error('Error:', error);
        showToast('An error occurred. Please try again.', 'error');
        submitBtn.disabled = false;
        submitBtn.innerHTML = originalText;
    });
});

function loadTopUsers() {
    const container = document.getElementById('topUsersContainer');
    if (!container) return;
    
    container.innerHTML = `
        <div class="text-center" style="padding: 40px;">
            <div class="spinner" style="margin: 0 auto;"></div>
            <p>Loading top users...</p>
        </div>
    `;
    
    fetch('?get_top_users=1')
        .then(response => response.json())
        .then(data => {
            if (data.success && data.data.length > 0) {
                let html = `
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Rank</th>
                                <th>Student</th>
                                <th>Library ID</th>
                                <th>Department</th>
                                <th>Total Borrows</th>
                                <th>Active Borrows</th>
                                <th>Unique Books</th>
                                <th>eBook Requests</th>
                                <th>Last Borrow</th>
                            </tr>
                        </thead>
                        <tbody>
                `;
                
                data.data.forEach((user, index) => {
                    html += `
                        <tr>
                            <td><strong>#${index + 1}</strong></td>
                            <td>${escapeHtml(user.name)}</td>
                            <td>${escapeHtml(user.library_id)}</td>
                            <td>${escapeHtml(user.department || 'N/A')}</td>
                            <td><span class="badge badge-success">${user.total_borrows}</span></td>
                            <td>${user.active_borrows}</td>
                            <td>${user.unique_books}</td>
                            <td>${user.ebook_requests} (${user.approved_ebook_requests} approved)</td>
                            <td>${user.last_borrow_date ? new Date(user.last_borrow_date).toLocaleDateString() : 'Never'}</td>
                        </tr>
                    `;
                });
                
                html += `
                        </tbody>
                    </table>
                `;
                container.innerHTML = html;
            } else {
                container.innerHTML = `
                    <div class="empty-state compact">
                        <div class="empty-icon">📊</div>
                        <h3>No User Data</h3>
                        <p>No borrowing activity recorded yet.</p>
                    </div>
                `;
            }
        })
        .catch(error => {
            console.error('Error:', error);
            container.innerHTML = `
                <div class="alert alert-error">
                    Failed to load top users data.
                </div>
            `;
        });
}

function closeModal(modalId) {
    const modal = document.getElementById(modalId);
    modal.style.display = 'none';
    document.body.style.overflow = 'auto';
    
    // Reset forms if closing modals
    if (modalId === 'requestModal') {
        document.getElementById('requestEbookForm').reset();
    }
    if (modalId === 'rejectModal') {
        document.getElementById('rejectRequestForm').reset();
    }
    if (modalId === 'editModal') {
        document.getElementById('editEbookForm').reset();
    }
}

// Close modal when clicking outside
window.onclick = function(event) {
    const modals = document.querySelectorAll('.modal');
    modals.forEach(modal => {
        if (event.target == modal) {
            closeModal(modal.id);
        }
    });
};

function exportToCSV() {
    const params = new URLSearchParams(window.location.search);
    params.set('export', 'csv');
    const exportUrl = window.location.pathname + '?' + params.toString();
    window.open(exportUrl, '_blank');
}

function showToast(message, type = 'info') {
    const existingToasts = document.querySelectorAll('.toast');
    existingToasts.forEach(toast => toast.remove());
    
    const toast = document.createElement('div');
    toast.className = `toast toast-${type}`;
    
    let icon = 'ℹ';
    if (type === 'success') icon = '✓';
    if (type === 'error') icon = '✗';
    if (type === 'warning') icon = '⚠';
    
    toast.innerHTML = `
        <div class="toast-icon">${icon}</div>
        <div class="toast-message">${escapeHtml(message)}</div>
        <button class="toast-close" onclick="this.parentElement.remove()">&times;</button>
    `;
    
    document.getElementById('toastContainer').appendChild(toast);
    
    setTimeout(() => {
        if (toast.parentElement) {
            toast.remove();
        }
    }, 5000);
}

function escapeHtml(s) {
    const div = document.createElement('div');
    div.textContent = s;
    return div.innerHTML;
}

function nl2br(str) {
    return str.replace(/\n/g, '<br>');
}

// Initialize tab functionality
document.addEventListener('DOMContentLoaded', () => {
    // Check if there's a tab in URL parameters
    const urlParams = new URLSearchParams(window.location.search);
    const tab = urlParams.get('tab');
    
    if (tab) {
        const tabId = 'tab-' + tab;
        const tabElement = document.getElementById(tabId);
        const tabButton = document.querySelector(`.tab-btn[onclick*="${tabId}"]`);
        
        if (tabElement && tabButton) {
            openTab(tabId, tabButton);
        }
    }
    
    // Show success message if action parameter exists
    const action = urlParams.get('action');
    if (action === 'uploaded') {
        showToast('eBook uploaded successfully!', 'success');
    } else if (action === 'updated') {
        showToast('eBook updated successfully!', 'success');
    } else if (action === 'archived' || action === 'bulk_archived') {
        showToast('eBook archived successfully and moved to history!', 'success');
    } else if (action === 'restored') {
        showToast('eBook restored successfully!', 'success');
    }
    
    // If on reports tab, load top users
    if (tab === 'reports') {
        loadTopUsers();
    }
});
</script>

<link rel="stylesheet" href="styles/ebooks.css">
<style>
    /* eBook Management Styles - Enhanced Design */
    :root {
        --primary: #2563eb;
        --primary-hover: #1d4ed8;
        --success: #059669;
        --warning: #d97706;
        --danger: #dc2626;
        --info: #0284c7;
        --gray-50: #f9fafb;
        --gray-100: #f3f4f6;
        --gray-200: #e5e7eb;
        --gray-300: #d1d5db;
        --gray-400: #9ca3af;
        --gray-500: #6b7280;
        --gray-600: #4b5563;
        --gray-700: #374151;
        --gray-800: #1f2937;
        --gray-900: #111827;
        --shadow-sm: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
        --shadow: 0 1px 3px 0 rgba(0, 0, 0, 0.1), 0 1px 2px 0 rgba(0, 0, 0, 0.06);
        --shadow-md: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
        --shadow-lg: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05);
        --radius: 8px;
        --radius-sm: 4px;
        --radius-lg: 12px;
    }

    /* Page Container */
    .page-container {
        max-width: 1400px;
        margin: 0 auto;
        padding: 24px;
    }

    /* Page Header */
    .page-header {
        background: white;
        border-radius: var(--radius-lg);
        padding: 24px;
        margin-bottom: 24px;
        box-shadow: var(--shadow);
        border: 1px solid var(--gray-200);
    }

    .header-title-row {
        display: flex;
        justify-content: space-between;
        align-items: center;
    }

    .page-title {
        font-size: 1.875rem;
        font-weight: 700;
        color: var(--gray-900);
        margin: 0 0 8px 0;
        letter-spacing: -0.025em;
    }

    .page-subtitle {
        color: var(--gray-500);
        margin: 0;
        font-size: 1rem;
    }

    .header-actions {
        display: flex;
        gap: 12px;
    }

    /* Buttons */
    .btn-primary, .btn-secondary, .btn-refresh, .btn-export, .btn-apply-filters {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 10px 16px;
        border-radius: var(--radius);
        font-size: 0.875rem;
        font-weight: 500;
        border: none;
        cursor: pointer;
        transition: all 0.2s;
        background: white;
        border: 1px solid var(--gray-200);
        color: var(--gray-700);
    }

    .btn-primary {
        background: var(--primary);
        color: white;
        border: none;
    }

    .btn-primary:hover {
        background: var(--primary-hover);
        transform: translateY(-1px);
        box-shadow: var(--shadow-md);
    }

    .btn-secondary:hover, .btn-refresh:hover, .btn-export:hover, .btn-apply-filters:hover {
        background: var(--gray-50);
        border-color: var(--gray-300);
    }

    .btn-warning {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 10px 16px;
        background: var(--warning);
        color: white;
        border-radius: var(--radius);
        font-size: 0.875rem;
        font-weight: 500;
        border: none;
        cursor: pointer;
        transition: all 0.2s;
    }

    .btn-warning:hover {
        background: #b45309;
        transform: translateY(-1px);
        box-shadow: var(--shadow-md);
    }

    .btn-success {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 10px 16px;
        background: var(--success);
        color: white;
        border-radius: var(--radius);
        font-size: 0.875rem;
        font-weight: 500;
        border: none;
        cursor: pointer;
        transition: all 0.2s;
    }

    .btn-success:hover {
        background: #047857;
        transform: translateY(-1px);
        box-shadow: var(--shadow-md);
    }

    .btn-danger {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 10px 16px;
        background: var(--danger);
        color: white;
        border-radius: var(--radius);
        font-size: 0.875rem;
        font-weight: 500;
        border: none;
        cursor: pointer;
        transition: all 0.2s;
    }

    .btn-danger:hover {
        background: #b91c1c;
        transform: translateY(-1px);
        box-shadow: var(--shadow-md);
    }

    .btn-sm {
        padding: 6px 12px;
        font-size: 0.75rem;
    }

    .btn-apply-filters {
        background: var(--primary);
        color: white;
        border: none;
    }

    .btn-apply-filters:hover {
        background: var(--primary-hover);
    }

    /* Stats Bar */
    .stats-bar {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
        gap: 20px;
        margin-bottom: 24px;
    }

    .stat-card {
        background: white;
        border-radius: var(--radius-lg);
        padding: 20px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        border: 1px solid var(--gray-200);
        box-shadow: var(--shadow-sm);
        transition: all 0.2s;
    }

    .stat-card:hover {
        box-shadow: var(--shadow-md);
        border-color: var(--gray-300);
    }

    .stat-content {
        display: flex;
        flex-direction: column;
    }

    .stat-label {
        font-size: 0.875rem;
        color: var(--gray-500);
        margin-bottom: 4px;
        font-weight: 500;
    }

    .stat-value {
        font-size: 1.875rem;
        font-weight: 700;
        color: var(--gray-900);
        line-height: 1.2;
    }

    .stat-icon {
        color: var(--primary);
        opacity: 0.8;
    }

    /* Tabs */
    .tabs-container {
        background: white;
        border-radius: var(--radius-lg);
        border: 1px solid var(--gray-200);
        overflow: hidden;
    }

    .tabs-header {
        background: var(--gray-50);
        border-bottom: 1px solid var(--gray-200);
        padding: 4px 16px 0;
    }

    .tabs {
        display: flex;
        gap: 8px;
    }

    .tab-btn {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 12px 20px;
        background: transparent;
        border: none;
        border-bottom: 2px solid transparent;
        color: var(--gray-600);
        font-size: 0.875rem;
        font-weight: 500;
        cursor: pointer;
        transition: all 0.2s;
    }

    .tab-btn:hover {
        color: var(--gray-900);
        background: var(--gray-100);
    }

    .tab-btn.active {
        color: var(--primary);
        border-bottom-color: var(--primary);
        background: white;
    }

    .tab-content {
        display: none;
    }

    .tab-content.active {
        display: block;
    }

    /* Card */
    .card {
        background: white;
    }

    .card-inner {
        padding: 24px;
    }

    .card-header {
        margin-bottom: 24px;
    }

    .card-title {
        display: flex;
        align-items: center;
        gap: 10px;
        font-size: 1.25rem;
        font-weight: 600;
        color: var(--gray-900);
        margin: 0 0 8px 0;
    }

    .card-subtitle {
        color: var(--gray-500);
        margin: 0 0 16px 0;
        font-size: 0.875rem;
    }

    /* Filters */
    .filters-section {
        margin-top: 20px;
    }

    .filters-section.compact {
        margin-top: 16px;
    }

    .filters-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
        gap: 16px;
        align-items: end;
    }

    .filters-grid.compact-grid {
        grid-template-columns: 1fr 200px 150px 150px 200px;
    }

    .filter-group {
        display: flex;
        flex-direction: column;
    }

    .filter-actions {
        display: flex;
        gap: 8px;
        align-items: center;
    }

    .search-input, .form-select, .form-input, .form-textarea {
        width: 100%;
        padding: 10px 12px;
        border: 1px solid var(--gray-300);
        border-radius: var(--radius);
        font-size: 0.875rem;
        color: var(--gray-900);
        background: white;
        transition: all 0.2s;
    }

    .search-input:focus, .form-select:focus, .form-input:focus, .form-textarea:focus {
        outline: none;
        border-color: var(--primary);
        box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1);
    }

    .form-input-file {
        width: 100%;
        padding: 8px 0;
        font-size: 0.875rem;
    }

    .form-hint {
        font-size: 0.75rem;
        color: var(--gray-500);
        margin-top: 4px;
    }

    .form-label {
        display: block;
        font-size: 0.875rem;
        font-weight: 500;
        color: var(--gray-700);
        margin-bottom: 6px;
    }

    .form-label.required:after {
        content: " *";
        color: var(--danger);
    }

    .form-grid {
        display: grid;
        grid-template-columns: repeat(2, 1fr);
        gap: 20px;
    }

    .form-group.full-width {
        grid-column: span 2;
    }

    .checkbox-group {
        display: flex;
        align-items: center;
        gap: 8px;
    }

    .checkbox-label {
        display: flex;
        align-items: center;
        gap: 8px;
        font-size: 0.875rem;
        color: var(--gray-700);
        cursor: pointer;
    }

    .checkbox-custom {
        width: 18px;
        height: 18px;
        border: 2px solid var(--gray-300);
        border-radius: var(--radius-sm);
        display: inline-block;
        position: relative;
    }

    .checkbox-input {
        display: none;
    }

    .checkbox-input:checked + .checkbox-label .checkbox-custom {
        background: var(--primary);
        border-color: var(--primary);
    }

    .checkbox-input:checked + .checkbox-label .checkbox-custom:after {
        content: "";
        position: absolute;
        left: 5px;
        top: 2px;
        width: 5px;
        height: 10px;
        border: solid white;
        border-width: 0 2px 2px 0;
        transform: rotate(45deg);
    }

    /* Bulk Actions */
    .bulk-actions-bar {
        display: flex;
        justify-content: space-between;
        align-items: center;
        padding: 16px 0;
        border-bottom: 1px solid var(--gray-200);
        margin-bottom: 20px;
    }

    .bulk-controls {
        display: flex;
        gap: 12px;
        align-items: center;
    }

    .results-count {
        color: var(--gray-500);
        font-size: 0.875rem;
    }

    /* Table */
    .table-responsive {
        overflow-x: auto;
    }

    .data-table {
        width: 100%;
        border-collapse: collapse;
    }

    .data-table th {
        text-align: left;
        padding: 12px 16px;
        background: var(--gray-50);
        color: var(--gray-600);
        font-size: 0.75rem;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        border-bottom: 1px solid var(--gray-200);
    }

    .data-table td {
        padding: 16px;
        border-bottom: 1px solid var(--gray-200);
        color: var(--gray-700);
        font-size: 0.875rem;
    }

    .data-table tr:hover td {
        background: var(--gray-50);
    }

    /* eBook Info */
    .ebook-info {
        display: flex;
        align-items: center;
        gap: 12px;
    }

    .ebook-thumb {
        width: 40px;
        height: 60px;
        object-fit: cover;
        border-radius: var(--radius-sm);
        border: 1px solid var(--gray-200);
    }

    .ebook-thumb.placeholder {
        display: flex;
        align-items: center;
        justify-content: center;
        background: var(--gray-100);
        color: var(--gray-400);
    }

    .ebook-details {
        flex: 1;
    }

    .ebook-title {
        display: block;
        font-weight: 600;
        color: var(--gray-900);
        margin-bottom: 4px;
    }

    .ebook-meta {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        font-size: 0.75rem;
        color: var(--gray-500);
    }

    .meta-item {
        display: flex;
        align-items: center;
        gap: 4px;
    }

    /* Badges */
    .badge {
        display: inline-flex;
        align-items: center;
        padding: 4px 10px;
        border-radius: 9999px;
        font-size: 0.75rem;
        font-weight: 500;
        line-height: 1;
    }

    .badge-success {
        background: #d1fae5;
        color: #065f46;
    }

    .badge-warning {
        background: #fed7aa;
        color: #92400e;
    }

    .badge-danger {
        background: #fee2e2;
        color: #991b1b;
    }

    .badge-info {
        background: #dbeafe;
        color: #1e40af;
    }

    .badge-secondary {
        background: var(--gray-200);
        color: var(--gray-700);
    }

    /* Price */
    .price-value {
        font-weight: 600;
        color: var(--success);
    }

    /* Action Buttons */
    .action-buttons {
        display: flex;
        gap: 8px;
    }

    .btn-action {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 32px;
        height: 32px;
        border-radius: var(--radius-sm);
        border: 1px solid var(--gray-200);
        background: white;
        color: var(--gray-600);
        cursor: pointer;
        transition: all 0.2s;
        text-decoration: none;
    }

    .btn-action:hover {
        background: var(--gray-50);
        border-color: var(--gray-300);
        color: var(--gray-900);
    }

    .btn-view:hover {
        background: #dbeafe;
        border-color: #93c5fd;
        color: #1e40af;
    }

    .btn-edit:hover {
        background: #fef3c7;
        border-color: #fcd34d;
        color: #92400e;
    }

    .btn-download:hover {
        background: #d1fae5;
        border-color: #6ee7b7;
        color: #065f46;
    }

    .btn-archive:hover {
        background: #fee2e2;
        border-color: #fca5a5;
        color: #991b1b;
    }

    .btn-success {
        background: var(--success);
        color: white;
        border: none;
    }

    .btn-danger {
        background: var(--danger);
        color: white;
        border: none;
    }

    .btn-info {
        background: var(--info);
        color: white;
        border: none;
    }

    /* Empty State */
    .empty-state {
        text-align: center;
        padding: 48px 24px;
    }

    .empty-state.compact {
        padding: 32px 24px;
    }

    .empty-icon {
        color: var(--gray-400);
        margin-bottom: 16px;
    }

    .empty-state h3 {
        color: var(--gray-900);
        font-size: 1.125rem;
        font-weight: 600;
        margin: 0 0 8px 0;
    }

    .empty-state p {
        color: var(--gray-500);
        margin: 0 0 20px 0;
    }

    /* Pagination */
    .pagination-container {
        margin-top: 32px;
        display: flex;
        justify-content: center;
    }

    .pagination {
        display: flex;
        align-items: center;
        gap: 8px;
        background: white;
        padding: 8px;
        border-radius: var(--radius-lg);
        border: 1px solid var(--gray-200);
        box-shadow: var(--shadow-sm);
    }

    .pagination-btn {
        display: flex;
        align-items: center;
        gap: 6px;
        padding: 8px 14px;
        border: 1px solid var(--gray-200);
        border-radius: var(--radius);
        background: white;
        color: var(--gray-700);
        font-size: 0.875rem;
        font-weight: 500;
        cursor: pointer;
        transition: all 0.2s;
        text-decoration: none;
    }

    .pagination-btn:hover:not(.disabled) {
        background: var(--gray-50);
        border-color: var(--gray-300);
        color: var(--gray-900);
    }

    .pagination-btn.disabled {
        opacity: 0.5;
        cursor: not-allowed;
        pointer-events: none;
    }

    .pagination-pages {
        display: flex;
        align-items: center;
        gap: 4px;
    }

    .pagination-page {
        display: flex;
        align-items: center;
        justify-content: center;
        min-width: 36px;
        height: 36px;
        padding: 0 8px;
        border: 1px solid transparent;
        border-radius: var(--radius);
        background: white;
        color: var(--gray-700);
        font-size: 0.875rem;
        font-weight: 500;
        cursor: pointer;
        transition: all 0.2s;
        text-decoration: none;
    }

    .pagination-page:hover {
        background: var(--gray-50);
        border-color: var(--gray-200);
    }

    .pagination-page.active {
        background: var(--primary);
        color: white;
        border-color: var(--primary);
    }

    .pagination-ellipsis {
        display: flex;
        align-items: center;
        justify-content: center;
        min-width: 36px;
        height: 36px;
        color: var(--gray-500);
        font-size: 0.875rem;
    }

    /* Stats Row */
    .stats-row {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
        gap: 16px;
        margin-top: 24px;
    }

    .stat-box {
        text-align: center;
        padding: 16px;
        background: white;
        border-radius: var(--radius);
        border: 1px solid var(--gray-200);
        box-shadow: var(--shadow-sm);
    }

    .stat-box.warning {
        background: #fffbeb;
        border-color: #f59e0b;
    }

    .stat-box.success {
        background: #f0fdf4;
        border-color: #10b981;
    }

    .stat-box.danger {
        background: #fef2f2;
        border-color: #ef4444;
    }

    .stat-box.secondary {
        background: #f8fafc;
        border-color: #94a3b8;
    }

    .stat-box.info {
        background: #f0f9ff;
        border-color: #0ea5e9;
    }

    .stat-number {
        font-size: 1.5rem;
        font-weight: 700;
        color: var(--gray-900);
        line-height: 1.2;
        margin-bottom: 4px;
    }

    .stat-label {
        font-size: 0.75rem;
        color: var(--gray-500);
        text-transform: uppercase;
        letter-spacing: 0.05em;
        font-weight: 600;
    }

    /* Reports Grid */
    .reports-grid {
        display: grid;
        grid-template-columns: repeat(2, 1fr);
        gap: 24px;
    }

    .report-card {
        background: white;
        border-radius: var(--radius-lg);
        border: 1px solid var(--gray-200);
        padding: 20px;
    }

    .report-card.full-width {
        grid-column: span 2;
    }

    .report-card h3 {
        margin: 0 0 16px 0;
        font-size: 1rem;
        font-weight: 600;
        color: var(--gray-900);
        display: flex;
        align-items: center;
        gap: 8px;
    }

    .stats-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
        gap: 12px;
    }

    .quick-stat {
        text-align: center;
        padding: 16px;
        background: var(--gray-50);
        border-radius: var(--radius);
        border: 1px solid var(--gray-200);
    }

    .quick-stat.success {
        background: #f0fdf4;
        border-color: #10b981;
    }

    /* Modal Styles */
    .modal {
        display: none;
        position: fixed;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        background: rgba(0, 0, 0, 0.5);
        z-index: 9999;
        overflow-y: auto;
        padding: 40px 20px;
    }

    .modal-content {
        background: white;
        max-width: 800px;
        margin: 0 auto;
        border-radius: var(--radius-lg);
        box-shadow: var(--shadow-lg);
        position: relative;
        animation: modalSlideIn 0.3s ease;
    }

    .modal-header {
        padding: 20px 24px;
        border-bottom: 1px solid var(--gray-200);
        display: flex;
        justify-content: space-between;
        align-items: center;
    }

    .modal-header h2 {
        margin: 0;
        font-size: 1.25rem;
        font-weight: 600;
        color: var(--gray-900);
    }

    .modal-close {
        background: none;
        border: none;
        font-size: 1.5rem;
        line-height: 1;
        color: var(--gray-500);
        cursor: pointer;
        padding: 4px;
        transition: all 0.2s;
    }

    .modal-close:hover {
        color: var(--gray-900);
    }

    .modal-body {
        padding: 24px;
        max-height: 70vh;
        overflow-y: auto;
    }

    .modal-footer {
        padding: 16px 24px;
        border-top: 1px solid var(--gray-200);
        display: flex;
        justify-content: flex-end;
        gap: 12px;
    }

    .modal-loading {
        text-align: center;
        padding: 48px 24px;
    }

    .spinner {
        display: inline-block;
        width: 40px;
        height: 40px;
        border: 3px solid var(--gray-200);
        border-top-color: var(--primary);
        border-radius: 50%;
        animation: spin 1s linear infinite;
        margin-bottom: 16px;
    }

    @keyframes spin {
        to { transform: rotate(360deg); }
    }

    @keyframes modalSlideIn {
        from {
            opacity: 0;
            transform: translateY(-30px);
        }
        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    /* Alert Styles */
    .alert {
        display: flex;
        align-items: flex-start;
        gap: 12px;
        padding: 16px;
        border-radius: var(--radius);
        margin-bottom: 20px;
    }

    .alert-success {
        background: #d1fae5;
        border: 1px solid #a7f3d0;
        color: #065f46;
    }

    .alert-warning {
        background: #fffbeb;
        border: 1px solid #fde68a;
        color: #92400e;
    }

    .alert-danger, .alert-error {
        background: #fee2e2;
        border: 1px solid #fecaca;
        color: #991b1b;
    }

    .alert-info {
        background: #dbeafe;
        border: 1px solid #bfdbfe;
        color: #1e40af;
    }

    .alert-icon {
        flex-shrink: 0;
    }

    .alert-content {
        flex: 1;
    }

    /* Import Styles */
    .import-grid {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 24px;
    }

    .import-section {
        background: white;
        border-radius: var(--radius);
        border: 1px solid var(--gray-200);
        overflow: hidden;
    }

    .import-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        padding: 16px;
        background: var(--gray-50);
        border-bottom: 1px solid var(--gray-200);
    }

    .import-header h3 {
        margin: 0;
        font-size: 1rem;
        font-weight: 600;
        color: var(--gray-900);
    }

    .import-list {
        padding: 12px;
    }

    .import-item {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        padding: 12px;
        border-bottom: 1px solid var(--gray-200);
    }

    .import-item:last-child {
        border-bottom: none;
    }

    .import-item-info {
        display: flex;
        flex-direction: column;
        gap: 4px;
    }

    .import-item-info strong {
        color: var(--gray-900);
        font-size: 0.875rem;
    }

    .import-item-info small {
        color: var(--gray-500);
        font-size: 0.75rem;
    }

    .import-tabs {
        display: flex;
        gap: 16px;
        margin-bottom: 20px;
        border-bottom: 1px solid var(--gray-200);
    }

    .import-tab-btn {
        padding: 10px 16px;
        background: none;
        border: none;
        border-bottom: 2px solid transparent;
        color: var(--gray-600);
        font-weight: 500;
        cursor: pointer;
        transition: all 0.2s;
    }

    .import-tab-btn.active {
        color: var(--primary);
        border-bottom-color: var(--primary);
    }

    .import-tab-content {
        display: none;
    }

    .import-tab-content.active {
        display: block;
    }

    /* Toast Notifications */
    #toastContainer {
        position: fixed;
        top: 20px;
        right: 20px;
        z-index: 99999;
    }

    .toast {
        display: flex;
        align-items: center;
        gap: 12px;
        padding: 16px 20px;
        background: white;
        border-radius: var(--radius);
        box-shadow: var(--shadow-lg);
        margin-bottom: 12px;
        min-width: 350px;
        max-width: 450px;
        animation: slideInRight 0.3s ease;
        border-left: 4px solid var(--primary);
    }

    .toast-success {
        border-left-color: var(--success);
    }

    .toast-error {
        border-left-color: var(--danger);
    }

    .toast-warning {
        border-left-color: var(--warning);
    }

    .toast-info {
        border-left-color: var(--info);
    }

    .toast-icon {
        font-size: 1.25rem;
    }

    .toast-message {
        flex: 1;
        font-size: 0.875rem;
        color: var(--gray-900);
    }

    .toast-close {
        background: none;
        border: none;
        color: var(--gray-400);
        cursor: pointer;
        font-size: 1.25rem;
        padding: 0;
        width: 24px;
        height: 24px;
        display: flex;
        align-items: center;
        justify-content: center;
        border-radius: var(--radius-sm);
    }

    .toast-close:hover {
        background: var(--gray-100);
        color: var(--gray-600);
    }

    @keyframes slideInRight {
        from {
            transform: translateX(100%);
            opacity: 0;
        }
        to {
            transform: translateX(0);
            opacity: 1;
        }
    }

    /* eBook Detail View */
    .ebook-detail-view {
        max-height: 70vh;
        overflow-y: auto;
        padding-right: 8px;
    }

    .ebook-detail-header {
        display: flex;
        gap: 24px;
        margin-bottom: 24px;
        padding-bottom: 24px;
        border-bottom: 1px solid var(--gray-200);
    }

    .ebook-detail-cover {
        width: 120px;
        height: 180px;
        object-fit: cover;
        border-radius: var(--radius);
        border: 1px solid var(--gray-200);
        box-shadow: var(--shadow);
    }

    .ebook-detail-cover.placeholder {
        display: flex;
        align-items: center;
        justify-content: center;
        background: var(--gray-100);
        color: var(--gray-400);
    }

    .ebook-detail-title {
        flex: 1;
    }

    .ebook-detail-title h1 {
        margin: 0 0 8px 0;
        font-size: 1.5rem;
        font-weight: 700;
        color: var(--gray-900);
    }

    .ebook-detail-title h2 {
        margin: 0 0 16px 0;
        font-size: 1.125rem;
        font-weight: 400;
        color: var(--gray-600);
    }

    .ebook-detail-meta {
        display: flex;
        flex-wrap: wrap;
        gap: 16px;
        font-size: 0.875rem;
        color: var(--gray-600);
    }

    .ebook-detail-stats {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
        gap: 16px;
        margin-bottom: 24px;
        padding: 20px;
        background: var(--gray-50);
        border-radius: var(--radius);
        border: 1px solid var(--gray-200);
    }

    .ebook-detail-info {
        margin-bottom: 24px;
    }

    .info-section {
        margin-bottom: 24px;
    }

    .info-section h3 {
        margin: 0 0 16px 0;
        font-size: 1.125rem;
        font-weight: 600;
        color: var(--gray-800);
    }

    .info-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
        gap: 16px;
    }

    .info-item {
        display: flex;
        flex-direction: column;
    }

    .info-item.full-width {
        grid-column: 1 / -1;
    }

    .info-item label {
        font-size: 0.75rem;
        color: var(--gray-500);
        margin-bottom: 4px;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.05em;
    }

    .info-item span {
        color: var(--gray-900);
        font-size: 0.875rem;
    }

    .file-info {
        display: flex;
        align-items: center;
        gap: 16px;
        padding: 16px;
        background: var(--gray-50);
        border-radius: var(--radius);
        border: 1px solid var(--gray-200);
    }

    .file-icon {
        font-size: 2rem;
    }

    .file-details {
        flex: 1;
    }

    .file-details strong {
        display: block;
        margin-bottom: 4px;
        color: var(--gray-900);
        font-size: 0.875rem;
    }

    .file-meta {
        display: flex;
        gap: 12px;
        font-size: 0.75rem;
        color: var(--gray-500);
    }

    .ebook-detail-actions {
        display: flex;
        gap: 12px;
        margin-top: 24px;
        padding-top: 24px;
        border-top: 1px solid var(--gray-200);
    }

    /* Request Detail View */
    .request-detail-view {
        max-height: 70vh;
        overflow-y: auto;
        padding-right: 8px;
    }

    .request-detail-header {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        margin-bottom: 24px;
        padding-bottom: 16px;
        border-bottom: 1px solid var(--gray-200);
    }

    .request-detail-header h2 {
        margin: 0;
        font-size: 1.25rem;
        font-weight: 600;
        color: var(--gray-900);
    }

    .request-status {
        display: flex;
        align-items: center;
        gap: 8px;
    }

    .reason-box {
        background: var(--gray-50);
        padding: 16px;
        border-radius: var(--radius);
        border: 1px solid var(--gray-200);
        margin-top: 8px;
    }

    /* Responsive */
    @media (max-width: 1200px) {
        .filters-grid.compact-grid {
            grid-template-columns: 1fr 1fr 1fr;
        }
    }

    @media (max-width: 1024px) {
        .filters-grid.compact-grid {
            grid-template-columns: 1fr 1fr;
        }
        
        .import-grid {
            grid-template-columns: 1fr;
        }
        
        .reports-grid {
            grid-template-columns: 1fr;
        }
        
        .report-card.full-width {
            grid-column: span 1;
        }
    }

    @media (max-width: 768px) {
        .page-container {
            padding: 16px;
        }
        
        .stats-bar {
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
        }
        
        .filters-grid.compact-grid {
            grid-template-columns: 1fr;
        }
        
        .stats-row {
            grid-template-columns: 1fr 1fr;
        }
        
        .header-title-row {
            flex-direction: column;
            align-items: flex-start;
            gap: 16px;
        }
        
        .header-actions {
            width: 100%;
            flex-wrap: wrap;
        }
        
        .tabs {
            flex-wrap: wrap;
        }
        
        .ebook-detail-header {
            flex-direction: column;
            align-items: center;
            text-align: center;
        }
        
        .ebook-detail-meta {
            justify-content: center;
        }
        
        .form-grid {
            grid-template-columns: 1fr;
        }
        
        .form-group.full-width {
            grid-column: span 1;
        }
    }

    @media (max-width: 480px) {
        .stats-row {
            grid-template-columns: 1fr;
        }
        
        .bulk-actions-bar {
            flex-direction: column;
            gap: 12px;
            align-items: flex-start;
        }
        
        .bulk-controls {
            width: 100%;
            flex-direction: column;
            align-items: stretch;
        }
        
        .toast {
            min-width: unset;
            width: calc(100vw - 40px);
        }
    }

    /* Utility Classes */
    .text-center {
        text-align: center;
    }

    .text-muted {
        color: var(--gray-500) !important;
    }

    .d-none {
        display: none;
    }

    .d-block {
        display: block;
    }

    .d-flex {
        display: flex;
    }

    .gap-2 {
        gap: 8px;
    }

    .gap-4 {
        gap: 16px;
    }

    .mt-4 {
        margin-top: 16px;
    }

    .mb-4 {
        margin-bottom: 16px;
    }

    .p-4 {
        padding: 16px;
    }

    /* Form Select for Status */
    .form-select[disabled] {
        background: var(--gray-100);
        color: var(--gray-500);
        cursor: not-allowed;
    }
</style>
<?php include __DIR__ . '/_footer.php'; ?>