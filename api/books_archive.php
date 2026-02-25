<?php
/**
 * Books Archive API
 * Handles viewing and restoring archived books
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_login();

// Only staff roles (admin, librarian, assistant) can access archive operations
if (!in_array(current_user()['role'], ['admin','librarian','assistant'], true)) {
    http_response_code(403);
    echo json_encode(['error' => 'Access denied']);
    exit;
}

$pdo = DB::conn();
$action = $_GET['action'] ?? '';

// Set current user ID for triggers - ensure it's an integer
$current_user = current_user();
if ($current_user && isset($current_user['id']) && is_numeric($current_user['id'])) {
    $current_user_id = (int)$current_user['id'];
    if ($current_user_id > 0) {
        $pdo->exec("SET @current_user_id = {$current_user_id}");
    }
} else {
    error_log("Warning: No valid user session in books_archive.php");
    http_response_code(401);
    echo json_encode(['error' => 'Invalid user session']);
    exit;
}

switch ($action) {
    case 'view':
        viewArchive($_GET['id'] ?? 0);
        break;
    case 'restore':
        restoreBook();
        break;
    case 'list':
        listArchive();
        break;
    default:
        http_response_code(400);
        echo json_encode(['error' => 'Invalid action']);
        break;
}

function viewArchive($archive_id) {
    global $pdo;
    
    $archive_id = filter_var($archive_id, FILTER_VALIDATE_INT);
    if (!$archive_id) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid archive ID']);
        return;
    }
    
    try {
        $stmt = $pdo->prepare("
            SELECT ba.*, 
                   u1.name as deleted_by_name, 
                   u2.name as restored_by_name,
                   c.name as category_name
            FROM books_archive ba
            LEFT JOIN users u1 ON ba.deleted_by = u1.id
            LEFT JOIN users u2 ON ba.restored_by = u2.id
            LEFT JOIN categories c ON ba.category_id = c.id
            WHERE ba.id = ?
        ");
        $stmt->execute([$archive_id]);
        $archive = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        
        if (!$archive) {
            http_response_code(404);
            echo json_encode(['error' => 'Archived book not found']);
            return;
        }
        
        // Parse copies JSON data
        if (!empty($archive['copies_data'])) {
            $archive['copies'] = json_decode($archive['copies_data'], true);
        } else {
            $archive['copies'] = [];
        }
        
        echo json_encode($archive);
        
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Database error: ' . $e->getMessage()]);
    }
}

/**
 * Restore a book from archive
 */
function restoreBook() {
    global $pdo, $current_user_id;
    
    // Validate user ID first
    if (!$current_user_id || $current_user_id <= 0) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid user session. Please log in again.']);
        return;
    }
    
    // Get POST data
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!$input || !isset($input['archive_id'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Missing archive_id']);
        return;
    }
    
    $archive_id = filter_var($input['archive_id'], FILTER_VALIDATE_INT);
    $restore_notes = trim($input['notes'] ?? '');
    
    if (!$archive_id) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid archive ID']);
        return;
    }
    
    try {
        // First, verify the archive record exists and is deletable
        $check_stmt = $pdo->prepare("
            SELECT id, title, archive_status 
            FROM books_archive 
            WHERE id = ? AND archive_status = 'deleted'
        ");
        $check_stmt->execute([$archive_id]);
        $archive = $check_stmt->fetch(PDO::FETCH_ASSOC);
        $check_stmt->closeCursor();
        
        if (!$archive) {
            http_response_code(404);
            echo json_encode(['error' => 'Archive record not found or already restored']);
            return;
        }
        
        // Call the stored procedure with correct parameter order:
        // 1. archive_id
        // 2. restoration_notes  
        // 3. restored_by (user_id)
        $stmt = $pdo->prepare("CALL restore_book_from_archive(?, ?, ?)");
        $stmt->execute([$archive_id, $restore_notes, $current_user_id]);
        
        // Fetch the result
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        
        // Check if the stored procedure returned an error
        if (isset($result['error_message'])) {
            throw new Exception($result['error_message']);
        }
        
        // Log the restoration
        $log_stmt = $pdo->prepare("
            INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
            VALUES (?, 'restore', 'books_archive', ?, ?, NOW())
        ");
        $log_stmt->execute([
            $current_user_id,
            $archive_id,
            json_encode([
                'title' => $archive['title'],
                'notes' => $restore_notes
            ])
        ]);
        $log_stmt->closeCursor();
        
        echo json_encode([
            'success' => true,
            'message' => 'Book restored successfully',
            'result' => $result
        ]);
        
    } catch (PDOException $e) {
        error_log("PDO Error in restoreBook: " . $e->getMessage());
        http_response_code(500);
        
        // Check for specific error messages
        if (strpos($e->getMessage(), 'No copies data found') !== false) {
            echo json_encode(['error' => 'Cannot restore: No copies data found in archive']);
        } elseif (strpos($e->getMessage(), 'already exists') !== false) {
            echo json_encode(['error' => 'Cannot restore: A book with this ISBN already exists']);
        } else {
            echo json_encode(['error' => 'Restore failed: ' . $e->getMessage()]);
        }
        
    } catch (Exception $e) {
        error_log("General Error in restoreBook: " . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
}

/**
 * List archived books with filters
 */
function listArchive() {
    global $pdo;
    
    $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
    $per_page = isset($_GET['per_page']) ? min(50, max(1, (int)$_GET['per_page'])) : 10;
    $offset = ($page - 1) * $per_page;
    
    $status = $_GET['status'] ?? '';
    $search = $_GET['search'] ?? '';
    
    $query = "
        SELECT ba.*, 
               u1.name as deleted_by_name, 
               u2.name as restored_by_name,
               c.name as category_name
        FROM books_archive ba
        LEFT JOIN users u1 ON ba.deleted_by = u1.id
        LEFT JOIN users u2 ON ba.restored_by = u2.id
        LEFT JOIN categories c ON ba.category_id = c.id
        WHERE 1=1
    ";
    $params = [];
    
    if ($status === 'deleted' || $status === 'restored') {
        $query .= " AND ba.archive_status = ?";
        $params[] = $status;
    }
    
    if ($search) {
        $query .= " AND (ba.title LIKE ? OR ba.author LIKE ? OR ba.isbn LIKE ?)";
        $searchTerm = "%$search%";
        $params[] = $searchTerm;
        $params[] = $searchTerm;
        $params[] = $searchTerm;
    }
    
    // Get total count
    $count_query = str_replace(
        "SELECT ba.*, u1.name as deleted_by_name, u2.name as restored_by_name, c.name as category_name",
        "SELECT COUNT(*) as total",
        $query
    );
    $count_stmt = $pdo->prepare($count_query);
    $count_stmt->execute($params);
    $total = $count_stmt->fetchColumn();
    $count_stmt->closeCursor();
    
    // Get paginated results
    $query .= " ORDER BY ba.deleted_at DESC LIMIT ? OFFSET ?";
    $params[] = $per_page;
    $params[] = $offset;
    
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $archives = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    
    echo json_encode([
        'data' => $archives,
        'total' => (int)$total,
        'page' => $page,
        'per_page' => $per_page,
        'total_pages' => ceil($total / $per_page)
    ]);
}
?>