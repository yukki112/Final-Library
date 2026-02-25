<?php
/**
 * Storage Management - Request books and ebooks from external API
 * Fetches data directly from API and creates requests for property custodian
 * 
 * ALL FUNCTIONS ARE PREFIXED WITH 'storage_' TO AVOID CONFLICTS
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';

$pdo = DB::conn();

// Generate CSRF token
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
$csrf_token = $_SESSION['csrf_token'] ?? '';
if (empty($csrf_token)) {
    $csrf_token = bin2hex(random_bytes(32));
    $_SESSION['csrf_token'] = $csrf_token;
}

// Get current user
$currentUserId = $_SESSION['user_id'] ?? null;
$currentUserRole = $_SESSION['role'] ?? '';

// Get filter parameters
$activeTab = $_GET['tab'] ?? 'books';
$searchTerm = $_GET['search'] ?? '';
$statusFilter = $_GET['status'] ?? '';
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 15;
$offset = ($page - 1) * $limit;

// Handle actions
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    // Verify CSRF token
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $csrf_token) {
        $error = 'Invalid security token. Please try again.';
    } else {
        try {
            $pdo->beginTransaction();
            
            switch ($_POST['action']) {
                case 'create_request':
                    if (!isset($_POST['type']) || !isset($_POST['item_data'])) {
                        throw new Exception('Missing required parameters');
                    }
                    
                    $type = $_POST['type'];
                    // Convert 'books' to 'book' and 'ebooks' to 'ebook' for database storage
                    $dbType = ($type === 'books') ? 'book' : (($type === 'ebooks') ? 'ebook' : $type);
                    
                    $itemData = json_decode($_POST['item_data'], true);
                    
                    if (!$itemData) {
                        throw new Exception('Invalid item data');
                    }
                    
                    $result = storageCreateRequest($pdo, $dbType, $itemData, $currentUserId);
                    
                    // Commit first
                    $pdo->commit();
                    
                    // Set success message
                    $_SESSION['flash_message'] = "Request created successfully. Request ID: {$result}";
                    $_SESSION['flash_type'] = 'success';
                    
                    // Redirect to avoid resubmission
                    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
                    exit;
                    break;
                    
                case 'update_request_status':
                    if (!isset($_POST['request_id']) || !isset($_POST['status']) || !isset($_POST['type'])) {
                        throw new Exception('Missing required parameters');
                    }
                    
                    $requestId = (int)$_POST['request_id'];
                    $status = $_POST['status'];
                    $type = $_POST['type'];
                    // Convert 'books' to 'book' and 'ebooks' to 'ebook' for database storage
                    $dbType = ($type === 'books') ? 'book' : (($type === 'ebooks') ? 'ebook' : $type);
                    $rejectionReason = $_POST['rejection_reason'] ?? '';
                    
                    $result = storageUpdateRequestStatus($pdo, $requestId, $status, $dbType, $rejectionReason);
                    
                    $pdo->commit();
                    $_SESSION['flash_message'] = "Request #{$requestId} updated to {$status}";
                    $_SESSION['flash_type'] = 'success';
                    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
                    exit;
                    break;
                    
                case 'import_approved':
                    if (!isset($_POST['request_id']) || !isset($_POST['type'])) {
                        throw new Exception('Missing required parameters');
                    }
                    
                    $requestId = (int)$_POST['request_id'];
                    $type = $_POST['type'];
                    // Convert 'books' to 'book' and 'ebooks' to 'ebook' for database storage
                    $dbType = ($type === 'books') ? 'book' : (($type === 'ebooks') ? 'ebook' : $type);
                    
                    $result = storageImportApprovedItem($pdo, $requestId, $dbType);
                    
                    $pdo->commit();
                    $_SESSION['flash_message'] = "Item imported successfully to main catalog. ID: {$result}";
                    $_SESSION['flash_type'] = 'success';
                    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
                    exit;
                    break;
            }
            
        } catch (Exception $e) {
            $pdo->rollBack();
            $_SESSION['flash_message'] = 'Error: ' . $e->getMessage();
            $_SESSION['flash_type'] = 'error';
            header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
            exit;
        }
    }
}

// Check for flash messages
if (isset($_SESSION['flash_message'])) {
    $message = $_SESSION['flash_message'];
    $error = $_SESSION['flash_type'] === 'error' ? $_SESSION['flash_message'] : '';
    $message = $_SESSION['flash_type'] === 'success' ? $_SESSION['flash_message'] : '';
    unset($_SESSION['flash_message']);
    unset($_SESSION['flash_type']);
}

// Get statistics
function storageGetStats($pdo) {
    $stats = [];
    
    // Books requests
    $stmt = $pdo->query("SELECT 
                            COUNT(*) as total,
                            SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
                            SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) as approved,
                            SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected,
                            SUM(CASE WHEN status = 'imported' THEN 1 ELSE 0 END) as imported
                         FROM storage_requests 
                         WHERE type = 'book'");
    $stats['books'] = $stmt->fetch(PDO::FETCH_ASSOC);
    
    // Ebooks requests
    $stmt = $pdo->query("SELECT 
                            COUNT(*) as total,
                            SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
                            SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) as approved,
                            SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected,
                            SUM(CASE WHEN status = 'imported' THEN 1 ELSE 0 END) as imported
                         FROM storage_requests 
                         WHERE type = 'ebook'");
    $stats['ebooks'] = $stmt->fetch(PDO::FETCH_ASSOC);
    
    return $stats;
}

// Create a new request
function storageCreateRequest($pdo, $type, $itemData, $userId) {
    // Generate unique request ID
    $requestId = 'REQ-' . strtoupper(uniqid());
    
    // Check if already requested
    $stmt = $pdo->prepare("SELECT id FROM storage_requests 
                          WHERE remote_id = ? AND type = ? AND status IN ('pending', 'approved')");
    $stmt->execute([$itemData['id'], $type]);
    
    if ($stmt->fetch()) {
        throw new Exception('This item already has a pending or approved request');
    }
    
    // Insert request
    $stmt = $pdo->prepare("INSERT INTO storage_requests (
        request_id, type, remote_id, title, author, isbn, 
        publisher, year_published, price, description, cover_image,
        quantity, reason, requested_by, status, created_at
    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', NOW())");
    
    $stmt->execute([
        $requestId,
        $type,
        $itemData['id'],
        $itemData['title'] ?? '',
        $itemData['author'] ?? '',
        $itemData['isbn'] ?? null,
        $itemData['publisher'] ?? null,
        $itemData['year_published'] ?? null,
        $itemData['price'] ?? 0,
        $itemData['description'] ?? null,
        $itemData['cover_image'] ?? null,
        $_POST['quantity'] ?? 1,
        $_POST['reason'] ?? '',
        $userId
    ]);
    
    $id = $pdo->lastInsertId();
    
    // Log the action
    $stmt = $pdo->prepare("INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
                          VALUES (?, 'create_request', 'storage', ?, ?, NOW())");
    $stmt->execute([
        $userId,
        $id,
        json_encode(['request_id' => $requestId, 'type' => $type, 'title' => $itemData['title']])
    ]);
    
    return $requestId;
}

// Update request status (for property custodian API)
function storageUpdateRequestStatus($pdo, $requestId, $status, $type, $rejectionReason = '') {
    // Get request
    $stmt = $pdo->prepare("SELECT * FROM storage_requests WHERE id = ? AND type = ?");
    $stmt->execute([$requestId, $type]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$request) {
        throw new Exception('Request not found');
    }
    
    // Update status
    $stmt = $pdo->prepare("UPDATE storage_requests SET 
                          status = ?,
                          custodian_status = ?,
                          custodian_notes = ?,
                          custodian_updated_at = NOW(),
                          updated_at = NOW()
                          WHERE id = ?");
    
    $custodianStatus = $status === 'approved' ? 'processing' : ($status === 'rejected' ? 'rejected' : 'pending');
    $stmt->execute([$status, $custodianStatus, $rejectionReason, $requestId]);
    
    // Log the action
    $stmt = $pdo->prepare("INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
                          VALUES (?, 'update_request_status', 'storage', ?, ?, NOW())");
    $stmt->execute([
        null, // API call, no user
        $requestId,
        json_encode(['status' => $status, 'rejection_reason' => $rejectionReason])
    ]);
    
    return true;
}

// Import approved item to main catalog - FIXED VERSION
function storageImportApprovedItem($pdo, $requestId, $type) {
    // Get request
    $stmt = $pdo->prepare("SELECT * FROM storage_requests WHERE id = ? AND type = ? AND status = 'approved'");
    $stmt->execute([$requestId, $type]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$request) {
        throw new Exception('Approved request not found');
    }
    
    $importedId = null;
    
    if ($type === 'book') {
        // Check if book already exists
        $stmt = $pdo->prepare("SELECT id FROM books WHERE isbn = ? OR (title = ? AND author = ?)");
        $stmt->execute([$request['isbn'], $request['title'], $request['author']]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($existing) {
            $importedId = $existing['id'];
            
            // Update existing book's copies count
            $stmt = $pdo->prepare("UPDATE books SET 
                                  total_copies_cache = total_copies_cache + ?,
                                  available_copies_cache = available_copies_cache + ?,
                                  updated_at = NOW()
                                  WHERE id = ?");
            $stmt->execute([$request['quantity'], $request['quantity'], $importedId]);
            
        } else {
            // Insert new book
            $stmt = $pdo->prepare("INSERT INTO books (
                title, author, isbn, publisher, year_published, price,
                description, cover_image, is_active, total_copies_cache,
                available_copies_cache, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, NOW())");
            
            $stmt->execute([
                $request['title'],
                $request['author'],
                $request['isbn'],
                $request['publisher'],
                $request['year_published'],
                $request['price'],
                $request['description'],
                $request['cover_image'],
                $request['quantity'],
                $request['quantity']
            ]);
            
            $importedId = $pdo->lastInsertId();
        }
        
        // Create copies for the book
        for ($i = 1; $i <= $request['quantity']; $i++) {
            // Get existing copy count to generate unique copy number
            $stmt = $pdo->prepare("SELECT COUNT(*) as copy_count FROM book_copies WHERE book_id = ?");
            $stmt->execute([$importedId]);
            $copyCount = $stmt->fetch(PDO::FETCH_ASSOC)['copy_count'];
            
            $copyNumber = str_pad($importedId . '-' . ($copyCount + 1), 8, '0', STR_PAD_LEFT);
            $barcode = 'BC' . date('Y') . str_pad($importedId, 6, '0', STR_PAD_LEFT) . str_pad(($copyCount + 1), 3, '0', STR_PAD_LEFT);
            
            $copyStmt = $pdo->prepare("INSERT INTO book_copies (
                book_id, copy_number, barcode, status, book_condition,
                acquisition_date, notes, created_at
            ) VALUES (?, ?, ?, 'available', 'good', CURDATE(), ?, NOW())");
            
            $notes = "Imported from request ID: {$request['request_id']}";
            $copyStmt->execute([$importedId, $copyNumber, $barcode, $notes]);
        }
        
    } else if ($type === 'ebook') {
        // Check if ebook exists
        $stmt = $pdo->prepare("SELECT id FROM ebooks WHERE isbn = ? OR (title = ? AND author = ?)");
        $stmt->execute([$request['isbn'], $request['title'], $request['author']]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($existing) {
            $importedId = $existing['id'];
            
            // Update existing ebook
            $stmt = $pdo->prepare("UPDATE ebooks SET 
                                  updated_at = NOW()
                                  WHERE id = ?");
            $stmt->execute([$importedId]);
            
        } else {
            // FIX: Generate a placeholder file path for the ebook
            // Since we don't have an actual file, create a placeholder
            $fileName = preg_replace('/[^a-zA-Z0-9]/', '_', $request['title']);
            $fileName = substr($fileName, 0, 50) . '_' . uniqid() . '.pdf';
            $filePath = 'uploads/ebooks/imported/' . $fileName;
            
            // Create directory if it doesn't exist
            $uploadDir = __DIR__ . '/../uploads/ebooks/imported/';
            if (!file_exists($uploadDir)) {
                mkdir($uploadDir, 0777, true);
            }
            
            // Create a placeholder text file with information about the requested ebook
            $placeholderContent = "This ebook was requested from storage.\n\n";
            $placeholderContent .= "Title: " . $request['title'] . "\n";
            $placeholderContent .= "Author: " . $request['author'] . "\n";
            $placeholderContent .= "ISBN: " . ($request['isbn'] ?? 'N/A') . "\n";
            $placeholderContent .= "Publisher: " . ($request['publisher'] ?? 'N/A') . "\n";
            $placeholderContent .= "Year: " . ($request['year_published'] ?? 'N/A') . "\n\n";
            $placeholderContent .= "The actual ebook file needs to be uploaded by an administrator.\n";
            $placeholderContent .= "Request ID: " . $request['request_id'] . "\n";
            $placeholderContent .= "Import Date: " . date('Y-m-d H:i:s') . "\n";
            
            file_put_contents($uploadDir . $fileName, $placeholderContent);
            
            // Insert new ebook with file_path
            $stmt = $pdo->prepare("INSERT INTO ebooks (
                title, author, isbn, publisher, year_published, price,
                description, cover_image, file_path, file_format, file_size,
                access_type, access_duration_days, view_only, allow_download, 
                is_active, created_at, uploaded_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pdf', ?, 'restricted', 7, 1, 1, 1, NOW(), ?)");
            
            // Calculate approximate file size (just for placeholder)
            $fileSize = strlen($placeholderContent);
            
            $stmt->execute([
                $request['title'],
                $request['author'],
                $request['isbn'],
                $request['publisher'],
                $request['year_published'],
                $request['price'],
                $request['description'] ?: "Imported from storage request. Original file needs to be uploaded.",
                $request['cover_image'],
                $filePath,
                $fileSize,
                $_SESSION['user_id'] ?? null
            ]);
            
            $importedId = $pdo->lastInsertId();
        }
    }
    
    // Update request status
    $stmt = $pdo->prepare("UPDATE storage_requests SET 
                          status = 'imported',
                          imported_at = NOW(),
                          imported_id = ?,
                          custodian_status = 'completed',
                          updated_at = NOW()
                          WHERE id = ?");
    $stmt->execute([$importedId, $requestId]);
    
    // Log the import
    $stmt = $pdo->prepare("INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
                          VALUES (?, 'import_approved', ?, ?, ?, NOW())");
    $stmt->execute([
        $_SESSION['user_id'] ?? null,
        $type . 's',
        $importedId,
        json_encode(['request_id' => $request['request_id'], 'title' => $request['title']])
    ]);
    
    return $importedId;
}

// Fetch data from API
function storageFetchFromAPI($type, $search = '') {
    $url = 'https://qcprotektado.com/api/' . ($type === 'books' ? 'books.php' : 'ebooks.php');
    if ($search) {
        $url .= '?search=' . urlencode($search);
    }
    
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    
    if (curl_errno($ch)) {
        throw new Exception('CURL error: ' . curl_error($ch));
    }
    
    curl_close($ch);
    
    if ($httpCode !== 200) {
        throw new Exception('API returned HTTP code: ' . $httpCode);
    }
    
    $data = json_decode($response, true);
    
    if (!isset($data['success']) || !$data['success']) {
        throw new Exception('API returned error: ' . ($data['message'] ?? 'Unknown error'));
    }
    
    return $data['data'] ?? [];
}

// Get requests
function storageGetRequests($pdo, $type, $status = '', $limit = 15, $offset = 0) {
    $params = [];
    $where = ["type = ?"];
    $params[] = $type;
    
    if ($status) {
        $where[] = "status = ?";
        $params[] = $status;
    }
    
    $whereClause = 'WHERE ' . implode(' AND ', $where);
    
    // Get total count
    $stmt = $pdo->prepare("SELECT COUNT(*) as total FROM storage_requests $whereClause");
    $stmt->execute($params);
    $total = $stmt->fetch(PDO::FETCH_ASSOC)['total'];
    
    // Get paginated data
    $sql = "SELECT *, 
            DATE_FORMAT(created_at, '%Y-%m-%d %H:%i') as created_at_formatted,
            DATE_FORMAT(imported_at, '%Y-%m-%d %H:%i') as imported_at_formatted,
            DATE_FORMAT(custodian_updated_at, '%Y-%m-%d %H:%i') as custodian_updated_at_formatted
            FROM storage_requests 
            $whereClause 
            ORDER BY 
                CASE status 
                    WHEN 'pending' THEN 1
                    WHEN 'approved' THEN 2
                    WHEN 'rejected' THEN 3
                    WHEN 'imported' THEN 4
                END,
                created_at DESC 
            LIMIT ? OFFSET ?";
    
    $params[] = $limit;
    $params[] = $offset;
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    return ['data' => $data, 'total' => $total];
}

// Get statistics
$stats = storageGetStats($pdo);

// Get requests data based on active tab
$requestsData = [];
$totalItems = 0;

switch ($activeTab) {
    case 'books':
        $result = storageGetRequests($pdo, 'book', $statusFilter, $limit, $offset);
        $requestsData = $result['data'];
        $totalItems = $result['total'];
        break;
    case 'ebooks':
        $result = storageGetRequests($pdo, 'ebook', $statusFilter, $limit, $offset);
        $requestsData = $result['data'];
        $totalItems = $result['total'];
        break;
}

$totalPages = ceil($totalItems / $limit);

// Helper function for pagination URL
function storageBuildPaginationUrl($page) {
    $params = $_GET;
    $params['page'] = $page;
    return http_build_query($params);
}

// Format bytes function
function storageFormatBytes($bytes, $precision = 2) {
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= pow(1024, $pow);
    return round($bytes, $precision) . ' ' . $units[$pow];
}

// Include header
include __DIR__ . '/_header.php';
?>

<div class="storage-container">
    <!-- Header Section -->
    <div class="storage-header">
        <div class="header-content">
            <div>
                <h1 class="page-title">Storage Requests</h1>
                <p class="page-subtitle">Browse external catalog and request items from property custodian</p>
            </div>
            <div class="header-actions">
                <button type="button" class="btn-browse" onclick="storageOpenBrowseModal('<?php echo $activeTab; ?>')">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="11" cy="11" r="8"/>
                        <path d="m21 21-4.35-4.35"/>
                    </svg>
                    Browse <?php echo ucfirst($activeTab); ?>
                </button>
            </div>
        </div>
        
        <?php if ($message): ?>
        <div class="alert alert-success">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                <polyline points="22 4 12 14.01 9 11.01"/>
            </svg>
            <?php echo htmlspecialchars($message); ?>
        </div>
        <?php endif; ?>
        
        <?php if ($error): ?>
        <div class="alert alert-error">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="12" cy="12" r="10"/>
                <line x1="12" y1="8" x2="12" y2="12"/>
                <line x1="12" y1="16" x2="12.01" y2="16"/>
            </svg>
            <?php echo htmlspecialchars($error); ?>
        </div>
        <?php endif; ?>
    </div>
    
    <!-- Stats Cards -->
    <div class="stats-grid">
        <div class="stat-card">
            <div class="stat-icon books">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/>
                    <path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/>
                </svg>
            </div>
            <div class="stat-details">
                <h3>Books</h3>
                <div class="stat-numbers">
                    <span class="stat-total"><?php echo number_format($stats['books']['total'] ?? 0); ?></span>
                </div>
                <div class="stat-breakdown">
                    <span class="stat-pending"><?php echo number_format($stats['books']['pending'] ?? 0); ?> pending</span>
                    <span class="stat-approved"><?php echo number_format($stats['books']['approved'] ?? 0); ?> approved</span>
                    <span class="stat-imported"><?php echo number_format($stats['books']['imported'] ?? 0); ?> imported</span>
                </div>
            </div>
            <a href="?tab=books" class="stat-link <?php echo $activeTab === 'books' ? 'active' : ''; ?>">View</a>
        </div>
        
        <div class="stat-card">
            <div class="stat-icon ebooks">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/>
                    <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>
                </svg>
            </div>
            <div class="stat-details">
                <h3>E-books</h3>
                <div class="stat-numbers">
                    <span class="stat-total"><?php echo number_format($stats['ebooks']['total'] ?? 0); ?></span>
                </div>
                <div class="stat-breakdown">
                    <span class="stat-pending"><?php echo number_format($stats['ebooks']['pending'] ?? 0); ?> pending</span>
                    <span class="stat-approved"><?php echo number_format($stats['ebooks']['approved'] ?? 0); ?> approved</span>
                    <span class="stat-imported"><?php echo number_format($stats['ebooks']['imported'] ?? 0); ?> imported</span>
                </div>
            </div>
            <a href="?tab=ebooks" class="stat-link <?php echo $activeTab === 'ebooks' ? 'active' : ''; ?>">View</a>
        </div>
    </div>
    
    <!-- Tab Navigation -->
    <div class="storage-tabs">
        <a href="?tab=books" class="tab <?php echo $activeTab === 'books' ? 'active' : ''; ?>">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/>
                <path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/>
            </svg>
            Books Requests
            <span class="tab-count"><?php echo number_format($stats['books']['total'] ?? 0); ?></span>
        </a>
        <a href="?tab=ebooks" class="tab <?php echo $activeTab === 'ebooks' ? 'active' : ''; ?>">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/>
                <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>
            </svg>
            E-books Requests
            <span class="tab-count"><?php echo number_format($stats['ebooks']['total'] ?? 0); ?></span>
        </a>
    </div>
    
    <!-- Filters Bar -->
    <div class="filters-bar">
        <form method="GET" id="storageFilterForm" class="filters-form">
            <input type="hidden" name="tab" value="<?php echo htmlspecialchars($activeTab); ?>">
            
            <div class="filter-group search-group">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="11" cy="11" r="8"/>
                    <path d="m21 21-4.35-4.35"/>
                </svg>
                <input type="text" 
                       name="search" 
                       placeholder="Search requests..." 
                       value="<?php echo htmlspecialchars($searchTerm); ?>"
                       class="filter-input">
            </div>
            
            <div class="filter-group">
                <select name="status" class="filter-select">
                    <option value="">All Status</option>
                    <option value="pending" <?php echo $statusFilter === 'pending' ? 'selected' : ''; ?>>Pending</option>
                    <option value="approved" <?php echo $statusFilter === 'approved' ? 'selected' : ''; ?>>Approved</option>
                    <option value="rejected" <?php echo $statusFilter === 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                    <option value="imported" <?php echo $statusFilter === 'imported' ? 'selected' : ''; ?>>Imported</option>
                </select>
            </div>
            
            <button type="submit" class="btn-apply">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/>
                </svg>
                Apply Filters
            </button>
            
            <a href="?tab=<?php echo $activeTab; ?>" class="btn-clear">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M18 6 6 18"/>
                    <path d="m6 6 12 12"/>
                </svg>
                Clear
            </a>
        </form>
    </div>
    
    <!-- Requests Table -->
    <div class="storage-table-container">
        <table class="storage-table">
            <thead>
                <tr>
                    <th>Request ID</th>
                    <th>Title</th>
                    <th>Author</th>
                    <th>ISBN</th>
                    <th>Qty</th>
                    <th>Request Date</th>
                    <th>Status</th>
                    <th>Custodian Status</th>
                    <th width="150">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($requestsData)): ?>
                    <tr>
                        <td colspan="9" class="empty-table">
                            <div class="empty-state">
                                <div class="empty-icon">
                                    <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <circle cx="12" cy="12" r="10"/>
                                        <line x1="12" y1="8" x2="12" y2="12"/>
                                        <line x1="12" y1="16" x2="12.01" y2="16"/>
                                    </svg>
                                </div>
                                <h3>No requests found</h3>
                                <p>Click the "Browse <?php echo ucfirst($activeTab); ?>" button to create a new request.</p>
                                <button onclick="storageOpenBrowseModal('<?php echo $activeTab; ?>')" class="btn-primary">
                                    Browse <?php echo ucfirst($activeTab); ?>
                                </button>
                            </div>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($requestsData as $request): ?>
                        <tr>
                            <td>
                                <span class="request-id"><?php echo htmlspecialchars($request['request_id']); ?></span>
                            </td>
                            <td>
                                <div class="item-title">
                                    <?php if ($request['cover_image']): ?>
                                        <img src="<?php echo htmlspecialchars($request['cover_image']); ?>" 
                                             alt="Cover" 
                                             class="item-thumb"
                                             onerror="this.style.display='none';">
                                    <?php endif; ?>
                                    <span><?php echo htmlspecialchars($request['title']); ?></span>
                                </div>
                            </td>
                            <td><?php echo htmlspecialchars($request['author']); ?></td>
                            <td><?php echo htmlspecialchars($request['isbn'] ?: 'N/A'); ?></td>
                            <td><?php echo $request['quantity']; ?></td>
                            <td><?php echo $request['created_at_formatted']; ?></td>
                            <td>
                                <span class="status-badge status-<?php echo $request['status']; ?>">
                                    <?php echo ucfirst($request['status']); ?>
                                </span>
                                <?php if ($request['status'] === 'rejected' && $request['custodian_notes']): ?>
                                    <span class="rejection-note" title="<?php echo htmlspecialchars($request['custodian_notes']); ?>">ⓘ</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="custodian-status status-<?php echo $request['custodian_status'] ?? 'pending'; ?>">
                                    <?php echo ucfirst($request['custodian_status'] ?? 'pending'); ?>
                                </span>
                                <?php if ($request['custodian_updated_at']): ?>
                                    <br>
                                    <small><?php echo $request['custodian_updated_at_formatted']; ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="action-buttons">
                                    <button class="btn-view" onclick="storageViewRequest(<?php echo $request['id']; ?>, '<?php echo $activeTab; ?>')">
                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                            <circle cx="12" cy="12" r="3"/>
                                            <path d="M22 12c-2.667 4.667-6 7-10 7s-7.333-2.333-10-7c2.667-4.667 6-7 10-7s7.333 2.333 10 7z"/>
                                        </svg>
                                    </button>
                                    
                                    <?php if ($request['status'] === 'approved'): ?>
                                        <button class="btn-import" onclick="storageImportApproved(<?php echo $request['id']; ?>, '<?php echo $activeTab; ?>')">
                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                                                <polyline points="7 10 12 15 17 10"/>
                                                <line x1="12" y1="15" x2="12" y2="3"/>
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
    
    <!-- Pagination -->
    <?php if ($totalPages > 1): ?>
    <div class="pagination-container">
        <div class="pagination-info">
            Showing <?php echo count($requestsData); ?> of <?php echo number_format($totalItems); ?> requests
        </div>
        <div class="pagination">
            <?php if ($page > 1): ?>
                <a href="?<?php echo storageBuildPaginationUrl($page - 1); ?>" class="pagination-btn prev">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M15 18l-6-6 6-6"/>
                    </svg>
                    Previous
                </a>
            <?php endif; ?>
            
            <div class="pagination-pages">
                <?php
                $startPage = max(1, $page - 2);
                $endPage = min($totalPages, $page + 2);
                
                if ($startPage > 1) {
                    echo '<a href="?' . storageBuildPaginationUrl(1) . '" class="page-number">1</a>';
                    if ($startPage > 2) echo '<span class="page-dots">...</span>';
                }
                
                for ($i = $startPage; $i <= $endPage; $i++) {
                    if ($i == $page) {
                        echo '<span class="page-number active">' . $i . '</span>';
                    } else {
                        echo '<a href="?' . storageBuildPaginationUrl($i) . '" class="page-number">' . $i . '</a>';
                    }
                }
                
                if ($endPage < $totalPages) {
                    if ($endPage < $totalPages - 1) echo '<span class="page-dots">...</span>';
                    echo '<a href="?' . storageBuildPaginationUrl($totalPages) . '" class="page-number">' . $totalPages . '</a>';
                }
                ?>
            </div>
            
            <?php if ($page < $totalPages): ?>
                <a href="?<?php echo storageBuildPaginationUrl($page + 1); ?>" class="pagination-btn next">
                    Next
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M9 18l6-6-6-6"/>
                    </svg>
                </a>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- Browse Items Modal -->
<div id="storageBrowseModal" class="modal">
    <div class="modal-content modal-lg">
        <div class="modal-header">
            <h2 class="modal-title">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="11" cy="11" r="8"/>
                    <path d="m21 21-4.35-4.35"/>
                </svg>
                <span id="storageBrowseModalTitle">Browse Items</span>
            </h2>
            <button class="modal-close" onclick="storageCloseBrowseModal()">&times;</button>
        </div>
        <div class="modal-body">
            <!-- Search Bar -->
            <div class="browse-search">
                <div class="search-input-group">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="11" cy="11" r="8"/>
                        <path d="m21 21-4.35-4.35"/>
                    </svg>
                    <input type="text" 
                           id="storageBrowseSearch" 
                           placeholder="Search by title, author, or ISBN..." 
                           onkeyup="if(event.key === 'Enter') storageSearchItems()"
                           class="search-input">
                </div>
                <button class="btn-search" onclick="storageSearchItems()">
                    Search
                </button>
            </div>
            
            <!-- Loading State -->
            <div id="storageBrowseLoading" class="loading-state" style="display: none;">
                <div class="spinner"></div>
                <p>Loading items...</p>
            </div>
            
            <!-- Error State -->
            <div id="storageBrowseError" class="empty-state error" style="display: none;">
                <div class="empty-icon">
                    <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"/>
                        <line x1="12" y1="8" x2="12" y2="12"/>
                        <line x1="12" y1="16" x2="12.01" y2="16"/>
                    </svg>
                </div>
                <h3>Unable to Load Items</h3>
                <p id="storageBrowseErrorMessage"></p>
            </div>
            
            <!-- Results Grid -->
            <div id="storageBrowseResults" class="browse-results" style="display: none;"></div>
        </div>
        <div class="modal-footer">
            <button class="btn-secondary" onclick="storageCloseBrowseModal()">Close</button>
        </div>
    </div>
</div>

<!-- Request Modal -->
<div id="storageRequestModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2 class="modal-title">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                    <polyline points="7 10 12 15 17 10"/>
                    <line x1="12" y1="15" x2="12" y2="3"/>
                </svg>
                Request Item
            </h2>
            <button class="modal-close" onclick="storageCloseRequestModal()">&times;</button>
        </div>
        <form method="POST" id="storageRequestForm" onsubmit="return storageSubmitRequest(event)">
            <div class="modal-body">
                <input type="hidden" name="action" value="create_request">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                <input type="hidden" name="type" id="storageRequestType" value="">
                <input type="hidden" name="item_data" id="storageRequestItemData" value="">
                
                <div id="storageRequestPreview" class="request-preview"></div>
                
                <div class="form-group">
                    <label class="form-label">Quantity</label>
                    <input type="number" 
                           name="quantity" 
                           id="storageRequestQuantity"
                           min="1" 
                           max="10" 
                           value="1"
                           class="form-input"
                           required>
                </div>
                
                <div class="form-group">
                    <label class="form-label">Reason for Request</label>
                    <textarea name="reason" 
                              id="storageRequestReason"
                              rows="4"
                              class="form-input"
                              placeholder="Please explain why you need this item..."
                              required></textarea>
                </div>
                
                <div class="form-info">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"/>
                        <line x1="12" y1="12" x2="12" y2="16"/>
                        <line x1="12" y1="8" x2="12.01" y2="8"/>
                    </svg>
                    <span>This request will be sent to the property custodian for approval.</span>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-secondary" onclick="storageCloseRequestModal()">Cancel</button>
                <button type="submit" class="btn-primary">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                        <polyline points="7 10 12 15 17 10"/>
                        <line x1="12" y1="15" x2="12" y2="3"/>
                    </svg>
                    Submit Request
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Request Details Modal -->
<div id="storageRequestDetailsModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2 class="modal-title">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="11" cy="11" r="8"/>
                    <path d="m21 21-4.35-4.35"/>
                </svg>
                Request Details
            </h2>
            <button class="modal-close" onclick="storageCloseDetailsModal()">&times;</button>
        </div>
        <div class="modal-body">
            <div id="storageDetailsLoading" class="loading-state">
                <div class="spinner"></div>
                <p>Loading details...</p>
            </div>
            <div id="storageDetailsContent" class="details-content" style="display: none;"></div>
        </div>
        <div class="modal-footer">
            <button class="btn-secondary" onclick="storageCloseDetailsModal()">Close</button>
            <button id="storageDetailsImportBtn" class="btn-primary" onclick="storageImportFromDetails()" style="display: none;">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                    <polyline points="7 10 12 15 17 10"/>
                    <line x1="12" y1="15" x2="12" y2="3"/>
                </svg>
                Import to Main
            </button>
        </div>
    </div>
</div>

<!-- CSRF Token -->
<input type="hidden" id="storageCsrfToken" value="<?php echo $csrf_token; ?>">

<script>
// ============================================
// STORAGE MANAGEMENT - REQUEST SYSTEM
// ============================================

const storageCsrfToken = document.getElementById('storageCsrfToken').value;
let storageCurrentBrowseType = 'books';
let storageCurrentRequestItem = null;
let storageCurrentDetailsRequest = null;

// Format bytes
function storageFormatBytes(bytes) {
    if (!bytes || bytes === 0) return '0 B';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    const i = Math.floor(Math.log(bytes) / Math.log(1024));
    return (bytes / Math.pow(1024, i)).toFixed(2) + ' ' + units[i];
}

// Escape HTML
function storageEscapeHtml(text) {
    if (!text) return '';
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

// Open browse modal
function storageOpenBrowseModal(type) {
    storageCurrentBrowseType = type;
    const modal = document.getElementById('storageBrowseModal');
    const title = document.getElementById('storageBrowseModalTitle');
    
    title.textContent = 'Browse ' + (type === 'books' ? 'Books' : 'E-books');
    modal.style.display = 'flex';
    document.body.style.overflow = 'hidden';
    
    // Clear previous results
    document.getElementById('storageBrowseResults').style.display = 'none';
    document.getElementById('storageBrowseError').style.display = 'none';
    document.getElementById('storageBrowseSearch').value = '';
    
    // Load initial items
    storageSearchItems();
}

// Close browse modal
function storageCloseBrowseModal() {
    document.getElementById('storageBrowseModal').style.display = 'none';
    document.body.style.overflow = 'auto';
}

// Search items
function storageSearchItems() {
    const search = document.getElementById('storageBrowseSearch').value;
    const loading = document.getElementById('storageBrowseLoading');
    const results = document.getElementById('storageBrowseResults');
    const error = document.getElementById('storageBrowseError');
    
    loading.style.display = 'flex';
    results.style.display = 'none';
    error.style.display = 'none';
    
    let url = `../api/storage_fetch.php?type=${storageCurrentBrowseType}`;
    if (search) {
        url += `&search=${encodeURIComponent(search)}`;
    }
    
    fetch(url)
        .then(response => response.json())
        .then(data => {
            loading.style.display = 'none';
            
            if (data.success) {
                if (data.data && data.data.length > 0) {
                    storageDisplayBrowseResults(data.data);
                } else {
                    error.style.display = 'flex';
                    document.getElementById('storageBrowseErrorMessage').textContent = 
                        'No items found. Try a different search term.';
                }
            } else {
                throw new Error(data.message || 'Failed to load items');
            }
        })
        .catch(error => {
            console.error('Error:', error);
            loading.style.display = 'none';
            error.style.display = 'flex';
            document.getElementById('storageBrowseErrorMessage').textContent = 
                error.message || 'Error loading items from API';
        });
}

// Display browse results
function storageDisplayBrowseResults(items) {
    const results = document.getElementById('storageBrowseResults');
    let html = '';
    
    items.forEach(item => {
        html += `
            <div class="browse-item">
                <div class="browse-item-cover">
                    <img src="${item.cover_image || (storageCurrentBrowseType === 'books' ? '../assets/images/default-book-cover.jpg' : '../assets/images/default-ebook-cover.jpg')}" 
                         alt="Cover"
                         onerror="this.src='${storageCurrentBrowseType === 'books' ? '../assets/images/default-book-cover.jpg' : '../assets/images/default-ebook-cover.jpg'}';">
                </div>
                <div class="browse-item-details">
                    <h4 class="browse-item-title">${storageEscapeHtml(item.title)}</h4>
                    <p class="browse-item-author">by ${storageEscapeHtml(item.author)}</p>
                    <p class="browse-item-isbn">ISBN: ${storageEscapeHtml(item.isbn || 'N/A')}</p>
                    <p class="browse-item-publisher">${storageEscapeHtml(item.publisher || 'N/A')} (${item.year_published || 'N/A'})</p>
                    ${item.price ? `<p class="browse-item-price">₱${parseFloat(item.price).toFixed(2)}</p>` : ''}
                </div>
                <div class="browse-item-actions">
                    <button class="btn-request" onclick="storageOpenRequestModal('${storageCurrentBrowseType}', ${JSON.stringify(item).replace(/"/g, '&quot;')})">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                            <polyline points="7 10 12 15 17 10"/>
                            <line x1="12" y1="15" x2="12" y2="3"/>
                        </svg>
                        Request
                    </button>
                </div>
            </div>
        `;
    });
    
    results.innerHTML = html;
    results.style.display = 'block';
}

// Open request modal
function storageOpenRequestModal(type, item) {
    storageCurrentRequestItem = item;
    
    document.getElementById('storageRequestType').value = type;
    document.getElementById('storageRequestItemData').value = JSON.stringify(item);
    
    // Build preview
    const preview = document.getElementById('storageRequestPreview');
    preview.innerHTML = `
        <div class="request-preview-item">
            <div class="preview-cover">
                <img src="${item.cover_image || (type === 'books' ? '../assets/images/default-book-cover.jpg' : '../assets/images/default-ebook-cover.jpg')}" 
                     alt="Cover"
                     onerror="this.src='${type === 'books' ? '../assets/images/default-book-cover.jpg' : '../assets/images/default-ebook-cover.jpg'}';">
            </div>
            <div class="preview-details">
                <h4>${storageEscapeHtml(item.title)}</h4>
                <p><strong>Author:</strong> ${storageEscapeHtml(item.author)}</p>
                <p><strong>ISBN:</strong> ${storageEscapeHtml(item.isbn || 'N/A')}</p>
                <p><strong>Publisher:</strong> ${storageEscapeHtml(item.publisher || 'N/A')} (${item.year_published || 'N/A'})</p>
                <p><strong>Price:</strong> ₱${parseFloat(item.price || 0).toFixed(2)}</p>
            </div>
        </div>
    `;
    
    document.getElementById('storageRequestModal').style.display = 'flex';
    document.body.style.overflow = 'hidden';
    storageCloseBrowseModal();
}

// Close request modal
function storageCloseRequestModal() {
    document.getElementById('storageRequestModal').style.display = 'none';
    document.body.style.overflow = 'auto';
    storageCurrentRequestItem = null;
}

// Submit request - NOW USING NORMAL FORM SUBMISSION INSTEAD OF AJAX
function storageSubmitRequest(event) {
    event.preventDefault();
    
    const form = event.target;
    const quantity = document.getElementById('storageRequestQuantity').value;
    const reason = document.getElementById('storageRequestReason').value;
    
    // Validate form
    if (!quantity || quantity < 1) {
        alert('Please enter a valid quantity (minimum 1)');
        return false;
    }
    
    if (!reason || reason.trim() === '') {
        alert('Please provide a reason for your request');
        return false;
    }
    
    // Use normal form submission
    form.submit();
    
    return false;
}

// Show notification (for AJAX responses - kept for other functions)
function storageShowNotification(message, type = 'success') {
    // Remove existing notification
    const existingNotif = document.querySelector('.storage-notification');
    if (existingNotif) {
        existingNotif.remove();
    }
    
    // Create notification element
    const notification = document.createElement('div');
    notification.className = `storage-notification storage-notification-${type}`;
    notification.innerHTML = `
        <div class="notification-content">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                ${type === 'success' 
                    ? '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/>'
                    : '<circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>'
                }
            </svg>
            <span>${message}</span>
        </div>
        <button class="notification-close" onclick="this.parentElement.remove()">×</button>
    `;
    
    document.body.appendChild(notification);
    
    // Auto remove after 5 seconds
    setTimeout(() => {
        if (notification.parentNode) {
            notification.remove();
        }
    }, 5000);
}

// View request details
function storageViewRequest(requestId, type) {
    storageCurrentDetailsRequest = { id: requestId, type: type };
    
    const modal = document.getElementById('storageRequestDetailsModal');
    const loading = document.getElementById('storageDetailsLoading');
    const content = document.getElementById('storageDetailsContent');
    const importBtn = document.getElementById('storageDetailsImportBtn');
    
    modal.style.display = 'flex';
    document.body.style.overflow = 'hidden';
    loading.style.display = 'flex';
    content.style.display = 'none';
    importBtn.style.display = 'none';
    
    // Fetch request details
    fetch(`../api/storage_request_details.php?id=${requestId}&type=${type}`)
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                let html = storageBuildRequestDetailsHTML(data.data);
                content.innerHTML = html;
                
                if (data.data.status === 'approved') {
                    importBtn.style.display = 'inline-flex';
                }
                
                loading.style.display = 'none';
                content.style.display = 'block';
            } else {
                throw new Error(data.message || 'Failed to load details');
            }
        })
        .catch(error => {
            console.error('Error:', error);
            content.innerHTML = `
                <div class="empty-state error">
                    <div class="empty-icon">
                        <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10"/>
                            <line x1="12" y1="8" x2="12" y2="12"/>
                            <line x1="12" y1="16" x2="12.01" y2="16"/>
                        </svg>
                    </div>
                    <h3>Unable to Load Details</h3>
                    <p>${error.message}</p>
                </div>
            `;
            loading.style.display = 'none';
            content.style.display = 'block';
        });
}

// Build request details HTML
function storageBuildRequestDetailsHTML(request) {
    return `
        <div class="details-header">
            <div class="request-cover">
                <img src="${request.cover_image || (request.type === 'book' ? '../assets/images/default-book-cover.jpg' : '../assets/images/default-ebook-cover.jpg')}" 
                     alt="Cover"
                     onerror="this.src='${request.type === 'book' ? '../assets/images/default-book-cover.jpg' : '../assets/images/default-ebook-cover.jpg'}';">
            </div>
            <div class="request-basic-info">
                <h3 class="request-title-large">${storageEscapeHtml(request.title)}</h3>
                <p><strong>Request ID:</strong> ${storageEscapeHtml(request.request_id)}</p>
                <p><strong>Type:</strong> ${request.type === 'book' ? 'Book' : 'E-book'}</p>
                <p><strong>Status:</strong> <span class="status-badge status-${request.status}">${request.status}</span></p>
                <p><strong>Request Date:</strong> ${request.created_at_formatted}</p>
                <p><strong>Quantity:</strong> ${request.quantity}</p>
            </div>
        </div>
        
        <div class="details-grid">
            <div class="details-section">
                <h4>Item Information</h4>
                <div class="detail-item">
                    <span class="detail-label">Title:</span>
                    <span class="detail-value">${storageEscapeHtml(request.title)}</span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Author:</span>
                    <span class="detail-value">${storageEscapeHtml(request.author)}</span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">ISBN:</span>
                    <span class="detail-value">${storageEscapeHtml(request.isbn || 'N/A')}</span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Publisher:</span>
                    <span class="detail-value">${storageEscapeHtml(request.publisher || 'N/A')}</span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Year:</span>
                    <span class="detail-value">${request.year_published || 'N/A'}</span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Price:</span>
                    <span class="detail-value">₱${parseFloat(request.price || 0).toFixed(2)}</span>
                </div>
            </div>
            
            <div class="details-section">
                <h4>Request Information</h4>
                <div class="detail-item">
                    <span class="detail-label">Requested By:</span>
                    <span class="detail-value">User #${request.requested_by || 'N/A'}</span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Reason:</span>
                    <span class="detail-value">${storageEscapeHtml(request.reason || 'N/A')}</span>
                </div>
            </div>
            
            <div class="details-section">
                <h4>Custodian Status</h4>
                <div class="detail-item">
                    <span class="detail-label">Status:</span>
                    <span class="detail-value custodian-status-${request.custodian_status || 'pending'}">
                        ${request.custodian_status ? request.custodian_status.charAt(0).toUpperCase() + request.custodian_status.slice(1) : 'Pending'}
                    </span>
                </div>
                ${request.custodian_notes ? `
                <div class="detail-item">
                    <span class="detail-label">Notes:</span>
                    <span class="detail-value">${storageEscapeHtml(request.custodian_notes)}</span>
                </div>
                ` : ''}
                ${request.custodian_updated_at ? `
                <div class="detail-item">
                    <span class="detail-label">Last Updated:</span>
                    <span class="detail-value">${request.custodian_updated_at_formatted}</span>
                </div>
                ` : ''}
            </div>
            
            ${request.imported_at ? `
            <div class="details-section">
                <h4>Import Information</h4>
                <div class="detail-item">
                    <span class="detail-label">Imported At:</span>
                    <span class="detail-value">${request.imported_at_formatted}</span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Imported ID:</span>
                    <span class="detail-value">#${request.imported_id}</span>
                </div>
            </div>
            ` : ''}
            
            ${request.description ? `
            <div class="details-section full-width">
                <h4>Description</h4>
                <div class="detail-notes">${storageEscapeHtml(request.description).replace(/\n/g, '<br>')}</div>
            </div>
            ` : ''}
        </div>
    `;
}

// Import approved item
function storageImportApproved(requestId, type) {
    if (!confirm('Import this approved item to the main catalog?')) {
        return;
    }
    
    const form = document.createElement('form');
    form.method = 'POST';
    form.innerHTML = `
        <input type="hidden" name="action" value="import_approved">
        <input type="hidden" name="request_id" value="${requestId}">
        <input type="hidden" name="type" value="${type}">
        <input type="hidden" name="csrf_token" value="${storageCsrfToken}">
    `;
    document.body.appendChild(form);
    form.submit();
}

// Import from details modal
function storageImportFromDetails() {
    if (storageCurrentDetailsRequest) {
        storageImportApproved(storageCurrentDetailsRequest.id, storageCurrentDetailsRequest.type);
    }
}

// Close details modal
function storageCloseDetailsModal() {
    document.getElementById('storageRequestDetailsModal').style.display = 'none';
    document.body.style.overflow = 'auto';
    storageCurrentDetailsRequest = null;
}

// Close modals when clicking outside
window.addEventListener('click', function(event) {
    const browseModal = document.getElementById('storageBrowseModal');
    const requestModal = document.getElementById('storageRequestModal');
    const detailsModal = document.getElementById('storageRequestDetailsModal');
    
    if (event.target === browseModal) {
        storageCloseBrowseModal();
    }
    if (event.target === requestModal) {
        storageCloseRequestModal();
    }
    if (event.target === detailsModal) {
        storageCloseDetailsModal();
    }
});

// Initialize on page load
document.addEventListener('DOMContentLoaded', function() {
    console.log('Storage module loaded successfully - Request system');
});
</script>

<!-- CSS -->
<style>
:root {
    --primary: #4f46e5;
    --primary-dark: #4338ca;
    --primary-light: #eef2ff;
    --success: #10b981;
    --success-dark: #059669;
    --danger: #ef4444;
    --warning: #f59e0b;
    --info: #3b82f6;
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
    --shadow: 0 1px 3px 0 rgba(0, 0, 0, 0.1), 0 1px 2px -1px rgba(0, 0, 0, 0.1);
    --shadow-md: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -2px rgba(0, 0, 0, 0.1);
    --shadow-lg: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -4px rgba(0, 0, 0, 0.1);
    --shadow-xl: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 8px 10px -6px rgba(0, 0, 0, 0.1);
    --radius-sm: 0.375rem;
    --radius: 0.5rem;
    --radius-md: 0.75rem;
    --radius-lg: 1rem;
}

/* Storage Container */
.storage-container {
    max-width: 1400px;
    margin: 0 auto;
    padding: 24px;
}

/* Header */
.storage-header {
    margin-bottom: 24px;
}

.header-content {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    margin-bottom: 16px;
}

.page-title {
    font-size: 2rem;
    font-weight: 700;
    color: var(--gray-900);
    margin-bottom: 4px;
    background: linear-gradient(135deg, var(--primary), var(--primary-dark));
    -webkit-background-clip: text;
    -webkit-text-fill-color: transparent;
}

.page-subtitle {
    font-size: 1rem;
    color: var(--gray-600);
    margin: 0;
}

.btn-browse {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 10px 20px;
    background: linear-gradient(135deg, var(--primary), var(--primary-dark));
    color: white;
    border: none;
    border-radius: var(--radius);
    font-weight: 600;
    font-size: 0.95rem;
    cursor: pointer;
    transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
}

.btn-browse:hover {
    transform: translateY(-2px);
    box-shadow: var(--shadow-lg);
}

/* Alert Messages */
.alert {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px 16px;
    border-radius: var(--radius);
    margin-bottom: 16px;
    animation: slideIn 0.3s ease;
}

.alert-success {
    background: #f0fdf4;
    border: 1px solid #86efac;
    color: var(--success-dark);
}

.alert-error {
    background: #fef2f2;
    border: 1px solid #fecaca;
    color: var(--danger);
}

@keyframes slideIn {
    from {
        transform: translateY(-20px);
        opacity: 0;
    }
    to {
        transform: translateY(0);
        opacity: 1;
    }
}

/* Stats Grid */
.stats-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
    gap: 20px;
    margin-bottom: 24px;
}

.stat-card {
    background: white;
    border: 1px solid var(--gray-200);
    border-radius: var(--radius-lg);
    padding: 20px;
    display: flex;
    align-items: flex-start;
    gap: 16px;
    transition: all 0.3s ease;
    position: relative;
}

.stat-card:hover {
    border-color: var(--gray-300);
    box-shadow: var(--shadow-md);
    transform: translateY(-2px);
}

.stat-icon {
    width: 48px;
    height: 48px;
    border-radius: 12px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}

.stat-icon.books {
    background: linear-gradient(135deg, #eef2ff, #dbeafe);
    color: var(--primary);
}

.stat-icon.ebooks {
    background: linear-gradient(135deg, #fef3c7, #fde68a);
    color: var(--warning);
}

.stat-details {
    flex: 1;
}

.stat-details h3 {
    margin: 0 0 8px 0;
    font-size: 0.875rem;
    color: var(--gray-600);
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.stat-numbers {
    display: flex;
    align-items: baseline;
    gap: 8px;
    margin-bottom: 4px;
}

.stat-total {
    font-size: 1.5rem;
    font-weight: 700;
    color: var(--gray-900);
}

.stat-breakdown {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    font-size: 0.75rem;
}

.stat-pending {
    color: var(--warning);
    background: #fef3c7;
    padding: 2px 8px;
    border-radius: 12px;
}

.stat-approved {
    color: var(--success-dark);
    background: #f0fdf4;
    padding: 2px 8px;
    border-radius: 12px;
}

.stat-imported {
    color: var(--primary-dark);
    background: var(--primary-light);
    padding: 2px 8px;
    border-radius: 12px;
}

.stat-link {
    position: absolute;
    top: 20px;
    right: 20px;
    padding: 4px 12px;
    background: var(--gray-100);
    color: var(--gray-700);
    border: 1px solid var(--gray-300);
    border-radius: 16px;
    font-size: 0.75rem;
    font-weight: 600;
    text-decoration: none;
    transition: all 0.3s ease;
}

.stat-link:hover {
    background: var(--primary);
    color: white;
    border-color: var(--primary);
    text-decoration: none;
}

.stat-link.active {
    background: var(--primary);
    color: white;
    border-color: var(--primary);
}

/* Tabs */
.storage-tabs {
    display: flex;
    gap: 4px;
    margin-bottom: 20px;
    border-bottom: 1px solid var(--gray-200);
    padding-bottom: 4px;
}

.tab {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 10px 16px;
    color: var(--gray-600);
    font-weight: 500;
    font-size: 0.95rem;
    border-radius: var(--radius) var(--radius) 0 0;
    transition: all 0.3s ease;
    text-decoration: none;
    border: 1px solid transparent;
    border-bottom: none;
}

.tab:hover {
    background: var(--gray-50);
    color: var(--gray-900);
    text-decoration: none;
}

.tab.active {
    background: white;
    color: var(--primary);
    border-color: var(--gray-200);
    border-bottom-color: white;
    margin-bottom: -1px;
}

.tab-count {
    background: var(--gray-200);
    color: var(--gray-700);
    padding: 2px 8px;
    border-radius: 12px;
    font-size: 0.75rem;
    font-weight: 600;
}

.tab.active .tab-count {
    background: var(--primary-light);
    color: var(--primary-dark);
}

/* Filters Bar */
.filters-bar {
    background: white;
    border: 1px solid var(--gray-200);
    border-radius: var(--radius-lg);
    padding: 16px 20px;
    margin-bottom: 20px;
    box-shadow: var(--shadow-sm);
}

.filters-form {
    display: flex;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
}

.filter-group {
    display: flex;
    align-items: center;
    gap: 8px;
    background: var(--gray-50);
    border: 1px solid var(--gray-200);
    border-radius: var(--radius);
    padding: 4px 12px;
    flex: 1 1 200px;
}

.search-group {
    flex: 2 1 300px;
}

.filter-input,
.filter-select {
    border: none;
    background: transparent;
    padding: 8px 0;
    font-size: 0.95rem;
    color: var(--gray-800);
    width: 100%;
    outline: none;
}

.filter-input::placeholder {
    color: var(--gray-400);
}

.filter-select {
    cursor: pointer;
}

.btn-apply,
.btn-clear {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 8px 16px;
    border: none;
    border-radius: var(--radius);
    font-weight: 500;
    font-size: 0.875rem;
    cursor: pointer;
    transition: all 0.3s ease;
}

.btn-apply {
    background: var(--primary);
    color: white;
}

.btn-apply:hover {
    background: var(--primary-dark);
    transform: translateY(-2px);
}

.btn-clear {
    background: var(--gray-100);
    color: var(--gray-600);
    border: 1px solid var(--gray-300);
    text-decoration: none;
}

.btn-clear:hover {
    background: var(--gray-200);
    border-color: var(--gray-400);
    text-decoration: none;
}

/* Storage Table */
.storage-table-container {
    background: white;
    border: 1px solid var(--gray-200);
    border-radius: var(--radius-lg);
    overflow: auto;
    margin-bottom: 20px;
    box-shadow: var(--shadow-sm);
}

.storage-table {
    width: 100%;
    border-collapse: collapse;
    min-width: 1000px;
}

.storage-table th {
    background: var(--gray-50);
    padding: 14px 12px;
    font-size: 0.75rem;
    font-weight: 600;
    color: var(--gray-600);
    text-transform: uppercase;
    letter-spacing: 0.5px;
    text-align: left;
    border-bottom: 1px solid var(--gray-200);
}

.storage-table td {
    padding: 16px 12px;
    font-size: 0.875rem;
    color: var(--gray-700);
    border-bottom: 1px solid var(--gray-200);
    vertical-align: middle;
}

.storage-table tr:last-child td {
    border-bottom: none;
}

.storage-table tr:hover td {
    background: var(--gray-50);
}

/* Request Elements */
.request-id {
    font-family: monospace;
    font-size: 0.8125rem;
    background: var(--gray-100);
    padding: 2px 6px;
    border-radius: 4px;
}

.status-badge {
    display: inline-block;
    padding: 4px 10px;
    border-radius: 16px;
    font-size: 0.75rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.status-pending {
    background: #fff7ed;
    color: #c2410c;
    border: 1px solid #fed7aa;
}

.status-approved {
    background: #f0fdf4;
    color: var(--success-dark);
    border: 1px solid #86efac;
}

.status-rejected {
    background: #fef2f2;
    color: var(--danger);
    border: 1px solid #fecaca;
}

.status-imported {
    background: var(--primary-light);
    color: var(--primary-dark);
    border: 1px solid #c7d2fe;
}

.custodian-status {
    display: inline-block;
    padding: 2px 8px;
    border-radius: 12px;
    font-size: 0.6875rem;
    font-weight: 600;
    text-transform: uppercase;
}

.custodian-status.pending {
    background: #f3f4f6;
    color: var(--gray-600);
}

.custodian-status.rejected {
    background: #fef2f2;
    color: var(--danger);
}

.custodian-status.processing {
    background: #dbeafe;
    color: var(--primary-dark);
}

.custodian-status.completed {
    background: #f0fdf4;
    color: var(--success-dark);
}

.rejection-note {
    display: inline-block;
    margin-left: 4px;
    color: var(--danger);
    cursor: help;
}

/* Action Buttons */
.action-buttons {
    display: flex;
    gap: 6px;
    justify-content: flex-start;
}

.btn-view,
.btn-import {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 6px;
    border: none;
    border-radius: var(--radius-sm);
    cursor: pointer;
    transition: all 0.3s ease;
    background: var(--gray-100);
    color: var(--gray-700);
}

.btn-view:hover,
.btn-import:hover {
    transform: translateY(-2px);
}

.btn-view:hover {
    background: var(--info);
    color: white;
}

.btn-import:hover {
    background: var(--success);
    color: white;
}

/* Empty State */
.empty-table {
    padding: 60px 20px !important;
}

.empty-state {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    text-align: center;
    padding: 40px 20px;
}

.empty-state.error {
    background: #fef2f2;
    border-radius: var(--radius);
}

.empty-icon {
    color: var(--gray-300);
    margin-bottom: 16px;
}

.empty-state h3 {
    margin: 0 0 8px 0;
    color: var(--gray-800);
    font-size: 1.125rem;
}

.empty-state p {
    margin: 0 0 20px 0;
    color: var(--gray-500);
    max-width: 400px;
}

/* Pagination */
.pagination-container {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 16px 0;
    margin-top: 8px;
}

/* Storage Notification */
.storage-notification {
    position: fixed;
    top: 20px;
    right: 20px;
    z-index: 9999;
    min-width: 300px;
    max-width: 400px;
    background: white;
    border-radius: var(--radius);
    box-shadow: var(--shadow-xl);
    animation: slideInRight 0.3s ease;
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 16px;
    border-left: 4px solid;
}

.storage-notification-success {
    border-left-color: var(--success);
}

.storage-notification-success .notification-content svg {
    color: var(--success);
}

.storage-notification-error {
    border-left-color: var(--danger);
}

.storage-notification-error .notification-content svg {
    color: var(--danger);
}

.notification-content {
    display: flex;
    align-items: center;
    gap: 12px;
    flex: 1;
}

.notification-content span {
    font-size: 0.9375rem;
    color: var(--gray-800);
    line-height: 1.4;
}

.notification-close {
    background: none;
    border: none;
    font-size: 1.5rem;
    cursor: pointer;
    color: var(--gray-400);
    padding: 0 4px;
    line-height: 1;
    transition: color 0.3s ease;
}

.notification-close:hover {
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

/* Small spinner for button */
.spinner-small {
    display: inline-block;
    width: 16px;
    height: 16px;
    border: 2px solid rgba(255, 255, 255, 0.3);
    border-radius: 50%;
    border-top-color: white;
    animation: spin 0.8s linear infinite;
    margin-right: 4px;
    vertical-align: middle;
}

.pagination-info {
    font-size: 0.875rem;
    color: var(--gray-600);
}

.pagination {
    display: flex;
    align-items: center;
    gap: 8px;
}

.pagination-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px;
    background: white;
    color: var(--gray-700);
    border: 1px solid var(--gray-300);
    border-radius: var(--radius);
    font-size: 0.875rem;
    font-weight: 500;
    cursor: pointer;
    transition: all 0.3s ease;
    text-decoration: none;
}

.pagination-btn:hover {
    background: var(--gray-50);
    border-color: var(--gray-400);
    text-decoration: none;
}

.pagination-pages {
    display: flex;
    gap: 4px;
}

.page-number {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 32px;
    height: 32px;
    border: 1px solid var(--gray-300);
    border-radius: var(--radius);
    background: white;
    color: var(--gray-700);
    font-size: 0.875rem;
    font-weight: 500;
    cursor: pointer;
    transition: all 0.3s ease;
    text-decoration: none;
}

.page-number:hover:not(.active) {
    background: var(--gray-50);
    border-color: var(--gray-400);
    text-decoration: none;
}

.page-number.active {
    background: var(--primary);
    color: white;
    border-color: var(--primary);
}

.page-dots {
    display: flex;
    align-items: center;
    padding: 0 4px;
    color: var(--gray-400);
}

/* Modal */
.modal {
    display: none;
    position: fixed;
    z-index: 1000;
    left: 0;
    top: 0;
    width: 100%;
    height: 100%;
    background-color: rgba(0, 0, 0, 0.5);
    animation: fadeIn 0.3s ease;
}

.modal-content {
    position: relative;
    background-color: white;
    margin: 5% auto;
    padding: 0;
    width: 90%;
    max-width: 600px;
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-xl);
    animation: slideIn 0.3s ease;
    max-height: 90vh;
    display: flex;
    flex-direction: column;
}

.modal-content.modal-lg {
    max-width: 900px;
}

.modal-header {
    padding: 20px 24px;
    background: linear-gradient(135deg, var(--primary), var(--primary-dark));
    color: white;
    border-radius: var(--radius-lg) var(--radius-lg) 0 0;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-shrink: 0;
}

.modal-title {
    margin: 0;
    font-size: 1.25rem;
    font-weight: 600;
    display: flex;
    align-items: center;
    gap: 10px;
}

.modal-close {
    background: none;
    border: none;
    color: white;
    font-size: 1.75rem;
    cursor: pointer;
    padding: 0;
    width: 36px;
    height: 36px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    transition: all 0.3s ease;
}

.modal-close:hover {
    background: rgba(255, 255, 255, 0.1);
}

.modal-body {
    padding: 24px;
    overflow-y: auto;
    flex: 1;
}

.modal-footer {
    padding: 16px 24px;
    border-top: 1px solid var(--gray-200);
    display: flex;
    justify-content: flex-end;
    gap: 12px;
    flex-shrink: 0;
    background: var(--gray-50);
}

/* Browse Modal */
.browse-search {
    display: flex;
    gap: 12px;
    margin-bottom: 20px;
}

.search-input-group {
    flex: 1;
    display: flex;
    align-items: center;
    gap: 8px;
    background: var(--gray-50);
    border: 1px solid var(--gray-200);
    border-radius: var(--radius);
    padding: 8px 16px;
}

.search-input {
    border: none;
    background: transparent;
    padding: 8px 0;
    font-size: 0.95rem;
    color: var(--gray-800);
    width: 100%;
    outline: none;
}

.btn-search {
    padding: 12px 24px;
    background: var(--primary);
    color: white;
    border: none;
    border-radius: var(--radius);
    font-weight: 500;
    cursor: pointer;
    transition: all 0.3s ease;
}

.btn-search:hover {
    background: var(--primary-dark);
}

/* Browse Results */
.browse-results {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
    gap: 16px;
    max-height: 500px;
    overflow-y: auto;
    padding: 4px;
}

.browse-item {
    background: white;
    border: 1px solid var(--gray-200);
    border-radius: var(--radius);
    padding: 16px;
    display: flex;
    gap: 16px;
    transition: all 0.3s ease;
}

.browse-item:hover {
    border-color: var(--primary);
    box-shadow: var(--shadow-md);
    transform: translateY(-2px);
}

.browse-item-cover {
    width: 60px;
    height: 80px;
    flex-shrink: 0;
    border-radius: 4px;
    overflow: hidden;
    border: 1px solid var(--gray-200);
}

.browse-item-cover img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.browse-item-details {
    flex: 1;
}

.browse-item-title {
    margin: 0 0 4px 0;
    font-size: 0.9375rem;
    font-weight: 600;
    color: var(--gray-800);
}

.browse-item-author {
    font-size: 0.8125rem;
    color: var(--gray-600);
    margin: 0 0 4px 0;
}

.browse-item-isbn {
    font-size: 0.75rem;
    color: var(--gray-500);
    margin: 0 0 4px 0;
    font-family: monospace;
}

.browse-item-publisher {
    font-size: 0.75rem;
    color: var(--gray-500);
    margin: 0 0 4px 0;
}

.browse-item-price {
    font-size: 0.8125rem;
    font-weight: 600;
    color: var(--success);
    margin: 0;
}

.browse-item-actions {
    display: flex;
    align-items: center;
}

.btn-request {
    padding: 6px 12px;
    background: var(--success);
    color: white;
    border: none;
    border-radius: var(--radius-sm);
    font-size: 0.75rem;
    font-weight: 500;
    cursor: pointer;
    transition: all 0.3s ease;
    display: inline-flex;
    align-items: center;
    gap: 4px;
}

.btn-request:hover {
    background: var(--success-dark);
    transform: translateY(-2px);
}

/* Request Preview */
.request-preview-item {
    display: flex;
    gap: 20px;
    padding: 16px;
    background: var(--gray-50);
    border: 1px solid var(--gray-200);
    border-radius: var(--radius);
    margin-bottom: 20px;
}

.preview-cover {
    width: 80px;
    height: 100px;
    flex-shrink: 0;
    border-radius: 4px;
    overflow: hidden;
    border: 1px solid var(--gray-200);
}

.preview-cover img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.preview-details h4 {
    margin: 0 0 8px 0;
    color: var(--gray-800);
    font-size: 1rem;
}

.preview-details p {
    margin: 2px 0;
    color: var(--gray-600);
    font-size: 0.875rem;
}

/* Form */
.form-group {
    margin-bottom: 20px;
}

.form-label {
    display: block;
    margin-bottom: 8px;
    font-size: 0.875rem;
    font-weight: 600;
    color: var(--gray-700);
}

.form-input {
    width: 100%;
    padding: 10px 12px;
    border: 1px solid var(--gray-300);
    border-radius: var(--radius);
    font-size: 0.95rem;
    transition: all 0.3s ease;
}

.form-input:focus {
    border-color: var(--primary);
    outline: none;
    box-shadow: 0 0 0 3px var(--primary-light);
}

textarea.form-input {
    min-height: 100px;
    resize: vertical;
}

.form-info {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 12px;
    background: #f0f9ff;
    border: 1px solid #bae6fd;
    border-radius: var(--radius);
    color: #0369a1;
    font-size: 0.875rem;
}

/* Loading State */
.loading-state {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 60px 20px;
}

.spinner {
    width: 40px;
    height: 40px;
    border: 3px solid var(--gray-200);
    border-top: 3px solid var(--primary);
    border-radius: 50%;
    animation: spin 1s linear infinite;
    margin-bottom: 16px;
}

@keyframes spin {
    0% { transform: rotate(0deg); }
    100% { transform: rotate(360deg); }
}

/* Details Modal Content */
.details-content {
    display: flex;
    flex-direction: column;
    gap: 24px;
}

.details-header {
    display: flex;
    gap: 24px;
    padding-bottom: 20px;
    border-bottom: 1px solid var(--gray-200);
}

.request-cover {
    width: 100px;
    height: 140px;
    flex-shrink: 0;
    border-radius: 8px;
    overflow: hidden;
    border: 1px solid var(--gray-200);
    background: var(--gray-100);
}

.request-cover img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.request-basic-info {
    flex: 1;
}

.request-title-large {
    margin: 0 0 12px 0;
    font-size: 1.25rem;
    color: var(--gray-900);
    font-weight: 600;
}

.request-basic-info p {
    margin: 4px 0;
    color: var(--gray-600);
    font-size: 0.875rem;
}

.request-basic-info strong {
    color: var(--gray-800);
}

.details-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
    gap: 20px;
}

.details-section {
    background: var(--gray-50);
    border: 1px solid var(--gray-200);
    border-radius: var(--radius);
    padding: 16px;
}

.details-section.full-width {
    grid-column: 1 / -1;
}

.details-section h4 {
    margin: 0 0 16px 0;
    color: var(--gray-800);
    font-size: 1rem;
    font-weight: 600;
    padding-bottom: 8px;
    border-bottom: 1px solid var(--gray-200);
}

.detail-item {
    margin-bottom: 12px;
}

.detail-item:last-child {
    margin-bottom: 0;
}

.detail-label {
    display: block;
    font-size: 0.6875rem;
    color: var(--gray-500);
    text-transform: uppercase;
    letter-spacing: 0.5px;
    margin-bottom: 2px;
}

.detail-value {
    font-weight: 500;
    color: var(--gray-800);
    font-size: 0.875rem;
    word-break: break-word;
}

.detail-notes {
    font-size: 0.875rem;
    color: var(--gray-600);
    line-height: 1.6;
    background: white;
    padding: 12px;
    border-radius: var(--radius-sm);
    border: 1px solid var(--gray-200);
}

.custodian-status-pending {
    color: var(--warning);
    font-weight: 600;
}

.custodian-status-processing {
    color: var(--info);
    font-weight: 600;
}

.custodian-status-completed {
    color: var(--success-dark);
    font-weight: 600;
}

.custodian-status-rejected {
    color: var(--danger);
    font-weight: 600;
}

/* Buttons */
.btn-primary,
.btn-secondary {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 8px 16px;
    border: none;
    border-radius: var(--radius);
    font-weight: 500;
    font-size: 0.875rem;
    cursor: pointer;
    transition: all 0.3s ease;
}

.btn-primary {
    background: var(--primary);
    color: white;
}

.btn-primary:hover {
    background: var(--primary-dark);
    transform: translateY(-2px);
}

.btn-secondary {
    background: var(--gray-200);
    color: var(--gray-700);
}

.btn-secondary:hover {
    background: var(--gray-300);
    transform: translateY(-2px);
}

/* Responsive */
@media (max-width: 1024px) {
    .stats-grid {
        grid-template-columns: repeat(2, 1fr);
    }
    
    .filters-form {
        flex-direction: column;
        align-items: stretch;
    }
    
    .filter-group {
        width: 100%;
    }
}

@media (max-width: 768px) {
    .storage-container {
        padding: 16px;
    }
    
    .page-title {
        font-size: 1.75rem;
    }
    
    .stats-grid {
        grid-template-columns: 1fr;
    }
    
    .storage-tabs {
        flex-direction: column;
        gap: 2px;
    }
    
    .tab {
        border-radius: var(--radius);
        border: 1px solid var(--gray-200);
        margin-bottom: 0;
    }
    
    .tab.active {
        background: var(--primary-light);
        border-color: var(--primary);
    }
    
    .browse-search {
        flex-direction: column;
    }
    
    .btn-search {
        width: 100%;
    }
    
    .browse-results {
        grid-template-columns: 1fr;
    }
    
    .browse-item {
        flex-direction: column;
    }
    
    .browse-item-cover {
        width: 100%;
        height: 150px;
    }
    
    .request-preview-item {
        flex-direction: column;
        align-items: center;
        text-align: center;
    }
    
    .preview-cover {
        width: 120px;
        height: 160px;
    }
    
    .details-header {
        flex-direction: column;
        align-items: center;
        text-align: center;
    }
    
    .request-cover {
        width: 120px;
        height: 160px;
    }
    
    .modal-content {
        width: 95%;
        margin: 2% auto;
    }
    
    .modal-footer {
        flex-direction: column;
    }
    
    .modal-footer .btn-primary,
    .modal-footer .btn-secondary {
        width: 100%;
    }
    
    .pagination-container {
        flex-direction: column;
        gap: 12px;
        align-items: flex-start;
    }
    
    .pagination {
        width: 100%;
        justify-content: space-between;
    }
}
</style>

<?php include __DIR__ . '/_footer.php'; ?>