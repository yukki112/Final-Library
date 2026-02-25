<?php
/**
 * manage_items.php - Library items management with request system
 * Browse external API and request items from property custodian
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/config.php';
require_login();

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

// API Configuration
define('ITEMS_API_URL', 'https://qcprotektado.com/api/items.php');

// Function to fetch item details from API
function fetchItemDetailsFromAPI($itemId) {
    $url = ITEMS_API_URL . '?id=' . urlencode($itemId);
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($httpCode !== 200) {
        return null;
    }
    
    $data = json_decode($response, true);
    
    if ($data['success'] && !empty($data['data'])) {
        // If API returns array, get the first item
        if (is_array($data['data']) && isset($data['data'][0])) {
            return $data['data'][0];
        }
        return $data['data'];
    }
    
    return null;
}

// Handle status update for existing items
if (isset($_POST['action']) && $_POST['action'] === 'update_status') {
    header('Content-Type: application/json');
    
    try {
        if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
            throw new Exception('Invalid security token');
        }
        
        $item_id = intval($_POST['item_id'] ?? 0);
        $new_status = $_POST['status'] ?? '';
        
        if (!$item_id || !in_array($new_status, ['available', 'in_use', 'maintenance', 'damaged', 'lost', 'retired'])) {
            throw new Exception('Invalid item ID or status');
        }
        
        $stmt = $pdo->prepare("SELECT * FROM synced_items WHERE id = ?");
        $stmt->execute([$item_id]);
        $item = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$item) {
            throw new Exception('Item not found');
        }
        
        $stmt = $pdo->prepare("UPDATE synced_items SET status = ?, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$new_status, $item_id]);
        
        $stmt = $pdo->prepare("
            INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
            VALUES (?, 'update', 'item_status', ?, ?, NOW())
        ");
        $details = json_encode([
            'item_name' => $item['item_name'],
            'item_code' => $item['item_code'],
            'old_status' => $item['status'],
            'new_status' => $new_status
        ]);
        $stmt->execute([$_SESSION['user_id'] ?? null, $item_id, $details]);
        
        echo json_encode([
            'success' => true,
            'message' => 'Status updated successfully',
            'item_id' => $item_id,
            'new_status' => $new_status
        ]);
        exit;
        
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }
}

// Handle create request
if (isset($_POST['action']) && $_POST['action'] === 'create_request') {
    try {
        if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
            throw new Exception('Invalid security token');
        }
        
        if (!isset($_POST['item_data']) || !isset($_POST['quantity']) || !isset($_POST['reason'])) {
            throw new Exception('Missing required parameters');
        }
        
        $itemData = json_decode($_POST['item_data'], true);
        if (!$itemData) {
            throw new Exception('Invalid item data');
        }
        
        $quantity = intval($_POST['quantity']);
        $reason = trim($_POST['reason']);
        
        if ($quantity < 1 || $quantity > 10) {
            throw new Exception('Quantity must be between 1 and 10');
        }
        
        if (empty($reason)) {
            throw new Exception('Please provide a reason for your request');
        }
        
        // Generate unique request ID
        $requestId = 'REQ-' . strtoupper(uniqid());
        
        // Check if already requested
        $stmt = $pdo->prepare("SELECT id FROM storage_requests 
                              WHERE remote_id = ? AND type = 'item' AND status IN ('pending', 'approved')");
        $stmt->execute([$itemData['id']]);
        
        if ($stmt->fetch()) {
            throw new Exception('This item already has a pending or approved request');
        }
        
        // Insert request
        $stmt = $pdo->prepare("INSERT INTO storage_requests (
            request_id, type, remote_id, title, author, description,
            quantity, reason, requested_by, status, created_at
        ) VALUES (?, 'item', ?, ?, 'N/A', ?, ?, ?, ?, 'pending', NOW())");
        
        $stmt->execute([
            $requestId,
            $itemData['id'],
            $itemData['item_name'] ?? 'Unknown Item',
            $itemData['description'] ?? '',
            $quantity,
            $reason,
            $_SESSION['user_id'] ?? null
        ]);
        
        $requestDbId = $pdo->lastInsertId();
        
        // Log the action
        $stmt = $pdo->prepare("INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
                              VALUES (?, 'create_request', 'storage', ?, ?, NOW())");
        $stmt->execute([
            $_SESSION['user_id'] ?? null,
            $requestDbId,
            json_encode(['request_id' => $requestId, 'type' => 'item', 'title' => $itemData['item_name']])
        ]);
        
        // Set success message
        $_SESSION['flash_message'] = "Request created successfully. Request ID: {$requestId}";
        $_SESSION['flash_type'] = 'success';
        
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
        exit;
        
    } catch (Exception $e) {
        $_SESSION['flash_message'] = 'Error: ' . $e->getMessage();
        $_SESSION['flash_type'] = 'error';
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
        exit;
    }
}

// Handle import approved item
if (isset($_POST['action']) && $_POST['action'] === 'import_approved') {
    try {
        if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
            throw new Exception('Invalid security token');
        }
        
        $request_id = intval($_POST['request_id'] ?? 0);
        
        if (!$request_id) {
            throw new Exception('Invalid request ID');
        }
        
        // Get the request
        $stmt = $pdo->prepare("SELECT * FROM storage_requests WHERE id = ? AND type = 'item' AND status = 'approved'");
        $stmt->execute([$request_id]);
        $request = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$request) {
            throw new Exception('Approved request not found');
        }
        
        // Fetch complete item details from API
        $apiItem = fetchItemDetailsFromAPI($request['remote_id']);
        
        if (!$apiItem) {
            throw new Exception('Could not fetch item details from API');
        }
        
        // Begin transaction
        $pdo->beginTransaction();
        
        // Check if item already exists
        $stmt = $pdo->prepare("SELECT id FROM synced_items WHERE remote_id = ?");
        $stmt->execute([$request['remote_id']]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($existing) {
            // Update existing item with all fields
            $stmt = $pdo->prepare("UPDATE synced_items SET 
                                  item_code = ?,
                                  item_name = ?,
                                  item_type = ?,
                                  category_id = ?,
                                  category_name = ?,
                                  description = ?,
                                  brand = ?,
                                  model = ?,
                                  serial_number = ?,
                                  purchase_date = ?,
                                  purchase_price = ?,
                                  current_value = ?,
                                  `condition` = ?,
                                  location_section = ?,
                                  location_room = ?,
                                  location_details = ?,
                                  quantity = quantity + ?,
                                  available_quantity = available_quantity + ?,
                                  last_maintenance_date = ?,
                                  next_maintenance_date = ?,
                                  depreciation_rate = ?,
                                  warranty_expiry = ?,
                                  notes = ?,
                                  updated_at = NOW()
                                  WHERE remote_id = ?");
            
            $stmt->execute([
                $apiItem['item_code'] ?? null,
                $apiItem['item_name'] ?? $request['title'],
                $apiItem['item_type'] ?? null,
                $apiItem['category_id'] ?? null,
                $apiItem['category_name'] ?? null,
                $apiItem['description'] ?? $request['description'],
                $apiItem['brand'] ?? null,
                $apiItem['model'] ?? null,
                $apiItem['serial_number'] ?? null,
                $apiItem['purchase_date'] ?? null,
                $apiItem['purchase_price'] ?? 0,
                $apiItem['current_value'] ?? $apiItem['purchase_price'] ?? 0,
                $apiItem['condition'] ?? 'good',
                $apiItem['location_section'] ?? null,
                $apiItem['location_room'] ?? null,
                $apiItem['location_details'] ?? null,
                $request['quantity'],
                $request['quantity'],
                $apiItem['last_maintenance_date'] ?? null,
                $apiItem['next_maintenance_date'] ?? null,
                $apiItem['depreciation_rate'] ?? 0,
                $apiItem['warranty_expiry'] ?? null,
                $apiItem['notes'] ?? null,
                $request['remote_id']
            ]);
            
            $importedId = $existing['id'];
            
        } else {
            // Create new item with all fields from API
            $itemCode = $apiItem['item_code'] ?? ('LIB-ITEM-' . str_pad($request['remote_id'], 5, '0', STR_PAD_LEFT));
            
            $stmt = $pdo->prepare("INSERT INTO synced_items (
                remote_id, item_code, item_name, item_type, category_id, category_name,
                description, brand, model, serial_number, purchase_date, purchase_price,
                current_value, `condition`, location_section, location_room, location_details,
                status, quantity, available_quantity, last_maintenance_date, next_maintenance_date,
                depreciation_rate, warranty_expiry, notes, created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'available', ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())");
            
            $stmt->execute([
                $request['remote_id'],
                $itemCode,
                $apiItem['item_name'] ?? $request['title'],
                $apiItem['item_type'] ?? null,
                $apiItem['category_id'] ?? null,
                $apiItem['category_name'] ?? null,
                $apiItem['description'] ?? $request['description'],
                $apiItem['brand'] ?? null,
                $apiItem['model'] ?? null,
                $apiItem['serial_number'] ?? null,
                $apiItem['purchase_date'] ?? null,
                $apiItem['purchase_price'] ?? 0,
                $apiItem['current_value'] ?? $apiItem['purchase_price'] ?? 0,
                $apiItem['condition'] ?? 'good',
                $apiItem['location_section'] ?? null,
                $apiItem['location_room'] ?? null,
                $apiItem['location_details'] ?? null,
                $request['quantity'],
                $request['quantity'],
                $apiItem['last_maintenance_date'] ?? null,
                $apiItem['next_maintenance_date'] ?? null,
                $apiItem['depreciation_rate'] ?? 0,
                $apiItem['warranty_expiry'] ?? null,
                $apiItem['notes'] ?? null
            ]);
            
            $importedId = $pdo->lastInsertId();
        }
        
        // Update request status
        $stmt = $pdo->prepare("UPDATE storage_requests SET 
                              status = 'imported',
                              imported_at = NOW(),
                              imported_id = ?,
                              updated_at = NOW()
                              WHERE id = ?");
        $stmt->execute([$importedId, $request_id]);
        
        // Log the import
        $stmt = $pdo->prepare("INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
                              VALUES (?, 'import_approved', 'item', ?, ?, NOW())");
        $stmt->execute([
            $_SESSION['user_id'] ?? null,
            $importedId,
            json_encode(['request_id' => $request['request_id'], 'title' => $request['title']])
        ]);
        
        $pdo->commit();
        
        $_SESSION['flash_message'] = "Item imported successfully to inventory. ID: {$importedId}";
        $_SESSION['flash_type'] = 'success';
        
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['flash_message'] = 'Error: ' . $e->getMessage();
        $_SESSION['flash_type'] = 'error';
    }
    
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}

// Get statistics
$stats = [
    'total_items' => 0,
    'available_items' => 0,
    'in_use_items' => 0,
    'maintenance_items' => 0,
    'damaged_items' => 0,
    'lost_items' => 0,
    'retired_items' => 0,
    'pending_requests' => 0,
    'approved_requests' => 0,
    'imported_requests' => 0
];

$stmt = $pdo->query("
    SELECT 
        COUNT(*) as total_items,
        SUM(CASE WHEN status = 'available' THEN 1 ELSE 0 END) as available_items,
        SUM(CASE WHEN status = 'in_use' THEN 1 ELSE 0 END) as in_use_items,
        SUM(CASE WHEN status = 'maintenance' THEN 1 ELSE 0 END) as maintenance_items,
        SUM(CASE WHEN status = 'damaged' THEN 1 ELSE 0 END) as damaged_items,
        SUM(CASE WHEN status = 'lost' THEN 1 ELSE 0 END) as lost_items,
        SUM(CASE WHEN status = 'retired' THEN 1 ELSE 0 END) as retired_items
    FROM synced_items
");
$itemStats = $stmt->fetch(PDO::FETCH_ASSOC);
if ($itemStats) {
    $stats = array_merge($stats, $itemStats);
}

// Get request statistics
$stmt = $pdo->query("
    SELECT 
        COUNT(*) as total_requests,
        SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_requests,
        SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) as approved_requests,
        SUM(CASE WHEN status = 'imported' THEN 1 ELSE 0 END) as imported_requests
    FROM storage_requests 
    WHERE type = 'item'
");
$requestStats = $stmt->fetch(PDO::FETCH_ASSOC);
if ($requestStats) {
    $stats['pending_requests'] = $requestStats['pending_requests'] ?? 0;
    $stats['approved_requests'] = $requestStats['approved_requests'] ?? 0;
    $stats['imported_requests'] = $requestStats['imported_requests'] ?? 0;
}

// Get synced items
$stmt = $pdo->query("
    SELECT * FROM synced_items 
    ORDER BY updated_at DESC, created_at DESC
");
$synced_items = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get recent requests
$stmt = $pdo->query("
    SELECT *, 
           DATE_FORMAT(created_at, '%Y-%m-%d %H:%i') as created_at_formatted,
           DATE_FORMAT(imported_at, '%Y-%m-%d %H:%i') as imported_at_formatted
    FROM storage_requests 
    WHERE type = 'item' 
    ORDER BY 
        CASE status 
            WHEN 'pending' THEN 1
            WHEN 'approved' THEN 2
            WHEN 'imported' THEN 3
            WHEN 'rejected' THEN 4
        END,
        created_at DESC 
    LIMIT 20
");
$recent_requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Process filters
$categoryFilter = $_GET['category'] ?? '';
$typeFilter = $_GET['type'] ?? '';
$statusFilter = $_GET['status'] ?? '';
$searchTerm = $_GET['search'] ?? '';
$sortBy = $_GET['sort'] ?? 'id';
$sortOrder = $_GET['order'] ?? 'desc';
$activeTab = $_GET['tab'] ?? 'all'; // all, available, in_use, requests

// Pagination
$itemsPerPage = 12;
$currentPage = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;

// Process items for display
$processedItems = [];
$categories = [];
$types = [];
$statuses = [];

foreach ($synced_items as $item) {
    // Format dates and values
    $item['purchase_date_formatted'] = !empty($item['purchase_date']) ? date('M d, Y', strtotime($item['purchase_date'])) : 'N/A';
    $item['last_maintenance_formatted'] = !empty($item['last_maintenance_date']) ? date('M d, Y', strtotime($item['last_maintenance_date'])) : 'N/A';
    $item['next_maintenance_formatted'] = !empty($item['next_maintenance_date']) ? date('M d, Y', strtotime($item['next_maintenance_date'])) : 'N/A';
    
    if (!empty($item['next_maintenance_date'])) {
        $nextMaintenance = new DateTime($item['next_maintenance_date']);
        $today = new DateTime();
        $item['days_to_maintenance'] = $today->diff($nextMaintenance)->days;
        $item['maintenance_overdue'] = $today > $nextMaintenance;
    } else {
        $item['days_to_maintenance'] = null;
        $item['maintenance_overdue'] = false;
    }
    
    $item['purchase_price_formatted'] = isset($item['purchase_price']) ? '₱' . number_format($item['purchase_price'], 2) : '₱0.00';
    $item['current_value_formatted'] = isset($item['current_value']) ? '₱' . number_format($item['current_value'], 2) : '₱0.00';
    
    // Collect filter options
    if (!empty($item['category_name']) && !in_array($item['category_name'], $categories)) {
        $categories[] = $item['category_name'];
    }
    if (!empty($item['item_type']) && !in_array($item['item_type'], $types)) {
        $types[] = $item['item_type'];
    }
    if (!empty($item['status']) && !in_array($item['status'], $statuses)) {
        $statuses[] = $item['status'];
    }
    
    $processedItems[] = $item;
}

// Apply filters
$filteredItems = $processedItems;

if ($activeTab === 'available') {
    $filteredItems = array_filter($filteredItems, fn($item) => ($item['status'] ?? '') === 'available');
} elseif ($activeTab === 'in_use') {
    $filteredItems = array_filter($filteredItems, fn($item) => ($item['status'] ?? '') === 'in_use');
}

if (!empty($categoryFilter)) {
    $filteredItems = array_filter($filteredItems, fn($item) => ($item['category_name'] ?? '') === $categoryFilter);
}
if (!empty($typeFilter)) {
    $filteredItems = array_filter($filteredItems, fn($item) => ($item['item_type'] ?? '') === $typeFilter);
}
if (!empty($statusFilter) && $activeTab === 'all') {
    $filteredItems = array_filter($filteredItems, fn($item) => ($item['status'] ?? '') === $statusFilter);
}
if (!empty($searchTerm)) {
    $searchTermLower = strtolower($searchTerm);
    $filteredItems = array_filter($filteredItems, function($item) use ($searchTermLower) {
        return strpos(strtolower($item['item_name'] ?? ''), $searchTermLower) !== false ||
               strpos(strtolower($item['item_code'] ?? ''), $searchTermLower) !== false ||
               strpos(strtolower($item['description'] ?? ''), $searchTermLower) !== false ||
               strpos(strtolower($item['brand'] ?? ''), $searchTermLower) !== false;
    });
}

// Apply sorting
usort($filteredItems, function($a, $b) use ($sortBy, $sortOrder) {
    $valA = $a[$sortBy] ?? '';
    $valB = $b[$sortBy] ?? '';
    $result = is_numeric($valA) && is_numeric($valB) ? $valA - $valB : strcasecmp((string)$valA, (string)$valB);
    return $sortOrder === 'asc' ? $result : -$result;
});

// Pagination
$totalItems = count($filteredItems);
$totalPages = ceil($totalItems / $itemsPerPage);
$offset = ($currentPage - 1) * $itemsPerPage;
$paginatedItems = array_slice($filteredItems, $offset, $itemsPerPage);

$sortOptions = [
    'id' => 'ID',
    'item_name' => 'Name',
    'item_code' => 'Code',
    'category_name' => 'Category',
    'item_type' => 'Type',
    'status' => 'Status',
    'purchase_price' => 'Price',
    'purchase_date' => 'Purchase Date'
];

include __DIR__ . '/_header.php';

// Check for flash messages
$flashMessage = $_SESSION['flash_message'] ?? '';
$flashType = $_SESSION['flash_type'] ?? '';
unset($_SESSION['flash_message'], $_SESSION['flash_type']);
?>

<div class="page-container">
    <div class="page-header">
        <div class="header-content">
            <div class="header-title-row">
                <div>
                    <h1 class="page-title">Library Items Management</h1>
                    <p class="page-subtitle">Manage library equipment and request new items from property custodian</p>
                </div>
                <div class="header-actions">
                    <button class="btn-request" onclick="openBrowseModal()">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="11" cy="11" r="8"/>
                            <path d="m21 21-4.35-4.35"/>
                            <line x1="12" y1="8" x2="12" y2="16"/>
                            <line x1="8" y1="12" x2="16" y2="12"/>
                        </svg>
                        Request Items
                    </button>
                </div>
            </div>
        </div>
        
        <?php if ($flashMessage): ?>
        <div class="alert alert-<?php echo $flashType === 'error' ? 'error' : 'success'; ?>">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <?php if ($flashType === 'error'): ?>
                <circle cx="12" cy="12" r="10"/>
                <line x1="12" y1="8" x2="12" y2="12"/>
                <line x1="12" y1="16" x2="12.01" y2="16"/>
                <?php else: ?>
                <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                <polyline points="22 4 12 14.01 9 11.01"/>
                <?php endif; ?>
            </svg>
            <?php echo htmlspecialchars($flashMessage); ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- Statistics Cards -->
    <div class="stats-grid">
        <div class="stat-card">
            <div class="stat-icon total">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <rect x="2" y="7" width="20" height="14" rx="2" ry="2"/>
                    <path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/>
                </svg>
            </div>
            <div class="stat-details">
                <span class="stat-label">Total Items</span>
                <span class="stat-value"><?php echo number_format($stats['total_items'] ?? 0); ?></span>
            </div>
        </div>
        
        <div class="stat-card">
            <div class="stat-icon available">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                    <polyline points="22 4 12 14.01 9 11.01"/>
                </svg>
            </div>
            <div class="stat-details">
                <span class="stat-label">Available</span>
                <span class="stat-value"><?php echo number_format($stats['available_items'] ?? 0); ?></span>
            </div>
        </div>
        
        <div class="stat-card">
            <div class="stat-icon in-use">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="10"/>
                    <path d="M12 6v6l4 2"/>
                </svg>
            </div>
            <div class="stat-details">
                <span class="stat-label">In Use</span>
                <span class="stat-value"><?php echo number_format($stats['in_use_items'] ?? 0); ?></span>
            </div>
        </div>
        
        <div class="stat-card">
            <div class="stat-icon pending">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="10"/>
                    <polyline points="12 6 12 12 16 14"/>
                </svg>
            </div>
            <div class="stat-details">
                <span class="stat-label">Pending Requests</span>
                <span class="stat-value"><?php echo number_format($stats['pending_requests'] ?? 0); ?></span>
            </div>
        </div>
        
        <div class="stat-card">
            <div class="stat-icon approved">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                    <polyline points="22 4 12 14.01 9 11.01"/>
                </svg>
            </div>
            <div class="stat-details">
                <span class="stat-label">Approved</span>
                <span class="stat-value"><?php echo number_format($stats['approved_requests'] ?? 0); ?></span>
            </div>
        </div>
        
        <div class="stat-card">
            <div class="stat-icon imported">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                    <polyline points="7 10 12 15 17 10"/>
                    <line x1="12" y1="15" x2="12" y2="3"/>
                </svg>
            </div>
            <div class="stat-details">
                <span class="stat-label">Imported</span>
                <span class="stat-value"><?php echo number_format($stats['imported_requests'] ?? 0); ?></span>
            </div>
        </div>
    </div>

    <!-- Recent Requests Bar -->
    <?php if (!empty($recent_requests)): ?>
    <div class="recent-requests-bar">
        <span class="recent-label">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="12" cy="12" r="10"/>
                <polyline points="12 6 12 12 16 14"/>
            </svg>
            Recent Requests:
        </span>
        <div class="recent-list">
            <?php foreach (array_slice($recent_requests, 0, 5) as $req): ?>
            <div class="request-item <?php echo $req['status']; ?>">
                <span class="request-id"><?php echo htmlspecialchars($req['request_id']); ?></span>
                <span class="request-title"><?php echo htmlspecialchars(substr($req['title'], 0, 20)) . (strlen($req['title']) > 20 ? '...' : ''); ?></span>
                <span class="request-status status-<?php echo $req['status']; ?>">
                    <?php echo ucfirst($req['status']); ?>
                </span>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- Tabs Navigation -->
    <div class="tabs-navigation">
        <a href="?tab=all" class="tab-btn <?php echo $activeTab === 'all' ? 'active' : ''; ?>">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <rect x="2" y="7" width="20" height="14" rx="2" ry="2"/>
                <path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/>
            </svg>
            All Items
            <span class="tab-count"><?php echo number_format($stats['total_items'] ?? 0); ?></span>
        </a>
        <a href="?tab=available" class="tab-btn <?php echo $activeTab === 'available' ? 'active' : ''; ?>">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                <polyline points="22 4 12 14.01 9 11.01"/>
            </svg>
            Available
            <span class="tab-count"><?php echo number_format($stats['available_items'] ?? 0); ?></span>
        </a>
        <a href="?tab=in_use" class="tab-btn <?php echo $activeTab === 'in_use' ? 'active' : ''; ?>">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="12" cy="12" r="10"/>
                <path d="M12 6v6l4 2"/>
            </svg>
            In Use
            <span class="tab-count"><?php echo number_format($stats['in_use_items'] ?? 0); ?></span>
        </a>
        <a href="?tab=requests" class="tab-btn <?php echo $activeTab === 'requests' ? 'active' : ''; ?>">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="12" cy="12" r="10"/>
                <polyline points="12 6 12 12 16 14"/>
            </svg>
            My Requests
            <span class="tab-count"><?php echo number_format(($stats['pending_requests'] ?? 0) + ($stats['approved_requests'] ?? 0) + ($stats['imported_requests'] ?? 0)); ?></span>
        </a>
    </div>

    <?php if ($activeTab === 'requests'): ?>
        <!-- Requests View -->
        <div class="requests-section card">
            <div class="section-header">
                <h3>
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"/>
                        <polyline points="12 6 12 12 16 14"/>
                    </svg>
                    Item Requests
                </h3>
            </div>
            
            <?php if (empty($recent_requests)): ?>
                <div class="empty-state">
                    <div class="empty-icon">
                        <svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10"/>
                            <line x1="12" y1="8" x2="12" y2="16"/>
                            <line x1="8" y1="12" x2="16" y2="12"/>
                        </svg>
                    </div>
                    <h3>No Requests Found</h3>
                    <p>Click the "Request Items" button to request items from the property custodian.</p>
                    <button onclick="openBrowseModal()" class="btn-primary">Request Items</button>
                </div>
            <?php else: ?>
                <div class="requests-table">
                    <table>
                        <thead>
                            <tr>
                                <th>Request ID</th>
                                <th>Item</th>
                                <th>Quantity</th>
                                <th>Request Date</th>
                                <th>Status</th>
                                <th>Reason</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recent_requests as $req): ?>
                            <tr>
                                <td><span class="request-id-badge"><?php echo htmlspecialchars($req['request_id']); ?></span></td>
                                <td><?php echo htmlspecialchars($req['title']); ?></td>
                                <td><?php echo $req['quantity']; ?></td>
                                <td><?php echo $req['created_at_formatted']; ?></td>
                                <td>
                                    <span class="status-badge status-<?php echo $req['status']; ?>">
                                        <?php echo ucfirst($req['status']); ?>
                                    </span>
                                    <?php if ($req['status'] === 'imported' && $req['imported_id']): ?>
                                    <br><small>ID: #<?php echo $req['imported_id']; ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo htmlspecialchars(substr($req['reason'] ?? '', 0, 30)) . (strlen($req['reason'] ?? '') > 30 ? '...' : ''); ?></td>
                                <td>
                                    <?php if ($req['status'] === 'approved'): ?>
                                    <form method="POST" style="display: inline;">
                                        <input type="hidden" name="action" value="import_approved">
                                        <input type="hidden" name="request_id" value="<?php echo $req['id']; ?>">
                                        <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                                        <button type="submit" class="btn-import" onclick="return confirm('Import this item to inventory?')">
                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                                                <polyline points="7 10 12 15 17 10"/>
                                                <line x1="12" y1="15" x2="12" y2="3"/>
                                            </svg>
                                            Import
                                        </button>
                                    </form>
                                    <?php elseif ($req['status'] === 'imported' && $req['imported_id']): ?>
                                    <button class="btn-view" onclick="viewImportedItem(<?php echo $req['imported_id']; ?>)">
                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                            <circle cx="11" cy="11" r="8"/>
                                            <path d="m21 21-4.35-4.35"/>
                                        </svg>
                                        View
                                    </button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <!-- Items View -->
        <div class="request-container">
            <!-- Filters Card -->
            <div class="filters-section card">
                <div class="filters-header">
                    <h3>
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/>
                        </svg>
                        Filters & Search
                    </h3>
                    <button class="btn-clear-filters" onclick="clearFilters()">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M18 6 6 18"/>
                            <path d="m6 6 12 12"/>
                        </svg>
                        Clear All
                    </button>
                </div>
                
                <form id="filterForm" method="GET" class="filters-grid compact-grid">
                    <input type="hidden" name="tab" value="<?php echo htmlspecialchars($activeTab); ?>">
                    
                    <div class="filter-group">
                        <label class="filter-label">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="11" cy="11" r="8"/>
                                <path d="m21 21-4.35-4.35"/>
                            </svg>
                            Search
                        </label>
                        <input type="text" name="search" placeholder="Search items, codes, brands..." 
                               value="<?php echo htmlspecialchars($searchTerm); ?>" class="search-input">
                    </div>
                    
                    <div class="filter-group">
                        <label class="filter-label">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="3" y="3" width="7" height="7"/>
                                <rect x="14" y="3" width="7" height="7"/>
                                <rect x="14" y="14" width="7" height="7"/>
                                <rect x="3" y="14" width="7" height="7"/>
                            </svg>
                            Category
                        </label>
                        <select name="category" class="form-select">
                            <option value="">All Categories</option>
                            <?php sort($categories); foreach ($categories as $cat): ?>
                                <option value="<?php echo htmlspecialchars($cat); ?>" <?php echo $categoryFilter === $cat ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($cat); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <label class="filter-label">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M20 7h-4.5a2.5 2.5 0 0 1 0-5H20"/>
                                <path d="M4 7h4.5a2.5 2.5 0 0 0 0-5H4"/>
                                <path d="M4 17h4.5a2.5 2.5 0 0 1 0 5H4"/>
                                <path d="M20 17h-4.5a2.5 2.5 0 0 0 0 5H20"/>
                            </svg>
                            Type
                        </label>
                        <select name="type" class="form-select">
                            <option value="">All Types</option>
                            <?php sort($types); foreach ($types as $type): ?>
                                <option value="<?php echo htmlspecialchars($type); ?>" <?php echo $typeFilter === $type ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars(ucfirst($type)); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <?php if ($activeTab === 'all'): ?>
                    <div class="filter-group">
                        <label class="filter-label">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="10"/>
                                <path d="M12 6v6l4 2"/>
                            </svg>
                            Status
                        </label>
                        <select name="status" class="form-select">
                            <option value="">All Statuses</option>
                            <?php sort($statuses); foreach ($statuses as $status): ?>
                                <option value="<?php echo htmlspecialchars($status); ?>" <?php echo $statusFilter === $status ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars(ucfirst($status)); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endif; ?>
                    
                    <div class="filter-group">
                        <label class="filter-label">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M3 9l4-4 4 4"/>
                                <path d="M7 5v14"/>
                                <path d="M21 15l-4 4-4-4"/>
                                <path d="M17 19V5"/>
                            </svg>
                            Sort By
                        </label>
                        <div class="sort-group">
                            <select name="sort" class="form-select sort-select">
                                <?php foreach ($sortOptions as $key => $label): ?>
                                    <option value="<?php echo $key; ?>" <?php echo $sortBy === $key ? 'selected' : ''; ?>>
                                        <?php echo $label; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <select name="order" class="form-select order-select">
                                <option value="desc" <?php echo $sortOrder === 'desc' ? 'selected' : ''; ?>>Desc</option>
                                <option value="asc" <?php echo $sortOrder === 'asc' ? 'selected' : ''; ?>>Asc</option>
                            </select>
                        </div>
                    </div>
                    
                    <div class="filter-actions">
                        <button type="submit" class="btn-apply-filters">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="11" cy="11" r="8"/>
                                <path d="m21 21-4.35-4.35"/>
                            </svg>
                            Apply Filters
                        </button>
                    </div>
                </form>
            </div>

            <!-- Results Card -->
            <div class="results-section card">
                <div class="results-header">
                    <h3>
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <rect x="2" y="7" width="20" height="14" rx="2" ry="2"/>
                            <path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/>
                        </svg>
                        <?php 
                        if ($activeTab === 'available') echo 'Available Items';
                        elseif ($activeTab === 'in_use') echo 'Items In Use';
                        else echo 'All Library Assets';
                        ?>
                        <span class="results-count"><?php echo $totalItems; ?> items found</span>
                    </h3>
                    <div class="results-actions">
                        <button class="btn-export" onclick="exportToCSV()" <?php echo empty($filteredItems) ? 'disabled' : ''; ?>>
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                                <polyline points="7 10 12 15 17 10"/>
                                <line x1="12" y1="15" x2="12" y2="3"/>
                            </svg>
                            Export CSV
                        </button>
                    </div>
                </div>

                <?php if (empty($synced_items)): ?>
                    <div class="empty-state">
                        <div class="empty-icon">
                            <svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="2" y="7" width="20" height="14" rx="2" ry="2"/>
                                <path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/>
                                <line x1="9" y1="12" x2="15" y2="12"/>
                            </svg>
                        </div>
                        <h3>No Items Found</h3>
                        <p>Click the "Request Items" button to request items from the property custodian.</p>
                        <button onclick="openBrowseModal()" class="btn-primary">Request Items</button>
                    </div>
                <?php elseif (empty($paginatedItems)): ?>
                    <div class="empty-state">
                        <div class="empty-icon">
                            <svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="2" y="7" width="20" height="14" rx="2" ry="2"/>
                                <path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/>
                                <line x1="9" y1="12" x2="15" y2="12"/>
                            </svg>
                        </div>
                        <h3>No Items Match Filters</h3>
                        <p>Try adjusting your filters or search terms.</p>
                        <button onclick="clearFilters()" class="btn-primary">Clear All Filters</button>
                    </div>
                <?php else: ?>
                    <div class="items-grid">
                        <?php foreach ($paginatedItems as $item): 
                            $status = strtolower($item['status'] ?? 'unknown');
                            $statusColors = [
                                'available' => '#10b981',
                                'in_use' => '#3b82f6',
                                'maintenance' => '#f59e0b',
                                'damaged' => '#ef4444',
                                'lost' => '#6b7280',
                                'retired' => '#8b5cf6'
                            ];
                            $statusColor = $statusColors[$status] ?? '#6b7280';
                            
                            $condition = strtolower($item['condition'] ?? 'good');
                            $conditionColors = [
                                'new' => '#10b981',
                                'good' => '#3b82f6',
                                'fair' => '#f59e0b',
                                'poor' => '#ef4444',
                                'damaged' => '#dc2626'
                            ];
                            $conditionColor = $conditionColors[$condition] ?? '#6b7280';
                        ?>
                        <div class="item-card" data-id="<?php echo $item['id'] ?? ''; ?>">
                            <div class="item-card-header">
                                <div class="item-code"><?php echo htmlspecialchars($item['item_code'] ?? 'N/A'); ?></div>
                                <span class="item-status" style="background: <?php echo $statusColor; ?>20; color: <?php echo $statusColor; ?>; border-color: <?php echo $statusColor; ?>;">
                                    <?php echo htmlspecialchars(ucfirst($item['status'] ?? 'Unknown')); ?>
                                </span>
                            </div>
                            
                            <div class="item-icon-container">
                                <?php
                                $iconType = $item['item_type'] ?? 'default';
                                $iconMap = [
                                    'furniture' => '<rect x="4" y="4" width="16" height="16" rx="2"/><path d="M8 20v2M16 20v2"/>',
                                    'computer' => '<rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/>',
                                    'av' => '<rect x="2" y="7" width="20" height="12" rx="2"/><polyline points="16 3 12 7 8 3"/>',
                                    'storage' => '<rect x="4" y="2" width="16" height="20" rx="2"/><line x1="9" y1="22" x2="9" y2="2"/><line x1="15" y1="22" x2="15" y2="2"/>',
                                    'lighting' => '<path d="M9 18h6"/><path d="M10 22h4"/><path d="M12 2v4"/><path d="M8 10l-4 4 4 4"/><path d="M16 10l4 4-4 4"/>',
                                    'default' => '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>'
                                ];
                                $iconSvg = $iconMap[$iconType] ?? $iconMap['default'];
                                ?>
                                <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" class="item-icon">
                                    <?php echo $iconSvg; ?>
                                </svg>
                            </div>
                            
                            <div class="item-details">
                                <h4 class="item-name"><?php echo htmlspecialchars($item['item_name'] ?? 'Unnamed Item'); ?></h4>
                                
                                <div class="item-meta">
                                    <?php if (!empty($item['category_name'])): ?>
                                    <span class="meta-tag category-tag"><?php echo htmlspecialchars($item['category_name']); ?></span>
                                    <?php endif; ?>
                                    
                                    <?php if (!empty($item['item_type'])): ?>
                                    <span class="meta-tag type-tag"><?php echo htmlspecialchars(ucfirst($item['item_type'])); ?></span>
                                    <?php endif; ?>
                                    
                                    <span class="meta-tag condition-tag" style="background: <?php echo $conditionColor; ?>20; color: <?php echo $conditionColor; ?>;">
                                        <?php echo htmlspecialchars(ucfirst($item['condition'] ?? 'Good')); ?>
                                    </span>
                                </div>
                                
                                <?php if (!empty($item['brand']) || !empty($item['model'])): ?>
                                <div class="item-specs">
                                    <?php if (!empty($item['brand'])): ?>
                                    <span class="spec-item"><strong>Brand:</strong> <?php echo htmlspecialchars($item['brand']); ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($item['model'])): ?>
                                    <span class="spec-item"><strong>Model:</strong> <?php echo htmlspecialchars($item['model']); ?></span>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>
                                
                                <div class="item-location">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/>
                                        <circle cx="12" cy="10" r="3"/>
                                    </svg>
                                    <span>
                                        <?php 
                                        $location = [];
                                        if (!empty($item['location_section'])) $location[] = 'Section ' . $item['location_section'];
                                        if (!empty($item['location_room'])) $location[] = $item['location_room'];
                                        echo !empty($location) ? implode(' - ', $location) : 'Location not specified';
                                        ?>
                                    </span>
                                </div>
                            </div>
                            
                            <div class="item-financial">
                                <div class="price-info">
                                    <div class="price-label">Purchase Price</div>
                                    <div class="price-value"><?php echo $item['purchase_price_formatted']; ?></div>
                                </div>
                                <div class="price-info">
                                    <div class="price-label">Current Value</div>
                                    <div class="price-value current"><?php echo $item['current_value_formatted']; ?></div>
                                </div>
                            </div>
                            
                            <?php if (($item['quantity'] ?? 1) > 1): ?>
                            <div class="item-quantity">
                                <span class="quantity-badge">Quantity: <?php echo $item['quantity']; ?> (<?php echo $item['available_quantity'] ?? $item['quantity']; ?> available)</span>
                            </div>
                            <?php endif; ?>
                            
                            <div class="item-actions">
                                <button class="btn-action btn-status" onclick="showStatusForm(<?php echo htmlspecialchars(json_encode($item)); ?>)">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <circle cx="12" cy="12" r="10"/>
                                        <path d="M12 6v6l4 2"/>
                                    </svg>
                                    Change Status
                                </button>
                                <button class="btn-action btn-view-details" onclick="viewItemDetails(<?php echo htmlspecialchars(json_encode($item)); ?>)">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <circle cx="11" cy="11" r="8"/>
                                        <path d="m21 21-4.35-4.35"/>
                                    </svg>
                                    Details
                                </button>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    
                    <?php if ($totalPages > 1): ?>
                    <div class="pagination-container">
                        <div class="pagination-info">
                            Showing <?php echo count($paginatedItems); ?> of <?php echo $totalItems; ?> items • Page <?php echo $currentPage; ?> of <?php echo $totalPages; ?>
                        </div>
                        <div class="pagination">
                            <?php if ($currentPage > 1): ?>
                                <a href="?<?php echo buildPaginationUrl($currentPage - 1); ?>" class="pagination-btn prev">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M15 18l-6-6 6-6"/>
                                    </svg>
                                    Previous
                                </a>
                            <?php endif; ?>
                            
                            <div class="pagination-pages">
                                <?php
                                $startPage = max(1, $currentPage - 2);
                                $endPage = min($totalPages, $currentPage + 2);
                                
                                if ($startPage > 1) {
                                    echo '<a href="?' . buildPaginationUrl(1) . '" class="page-number">1</a>';
                                    if ($startPage > 2) echo '<span class="page-dots">...</span>';
                                }
                                
                                for ($i = $startPage; $i <= $endPage; $i++) {
                                    if ($i == $currentPage) {
                                        echo '<span class="page-number active">' . $i . '</span>';
                                    } else {
                                        echo '<a href="?' . buildPaginationUrl($i) . '" class="page-number">' . $i . '</a>';
                                    }
                                }
                                
                                if ($endPage < $totalPages) {
                                    if ($endPage < $totalPages - 1) echo '<span class="page-dots">...</span>';
                                    echo '<a href="?' . buildPaginationUrl($totalPages) . '" class="page-number">' . $totalPages . '</a>';
                                }
                                ?>
                            </div>
                            
                            <?php if ($currentPage < $totalPages): ?>
                                <a href="?<?php echo buildPaginationUrl($currentPage + 1); ?>" class="pagination-btn next">
                                    Next
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M9 18l6-6-6-6"/>
                                    </svg>
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<!-- Browse Items Modal -->
<div id="browseModal" class="modal">
    <div class="modal-content modal-lg">
        <div class="modal-header">
            <h2 class="modal-title">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="11" cy="11" r="8"/>
                    <path d="m21 21-4.35-4.35"/>
                </svg>
                Browse Items from Property Custodian
            </h2>
            <button class="modal-close" onclick="closeBrowseModal()">&times;</button>
        </div>
        <div class="modal-body">
            <div class="browse-search">
                <div class="search-input-group">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="11" cy="11" r="8"/>
                        <path d="m21 21-4.35-4.35"/>
                    </svg>
                    <input type="text" id="browseSearch" placeholder="Search items by name, brand, or description..." 
                           onkeyup="if(event.key === 'Enter') searchItems()" class="search-input">
                </div>
                <button class="btn-search" onclick="searchItems()">Search</button>
            </div>
            
            <div id="browseLoading" class="loading-state" style="display: none;">
                <div class="spinner"></div>
                <p>Loading items...</p>
            </div>
            
            <div id="browseError" class="empty-state error" style="display: none;">
                <div class="empty-icon">
                    <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"/>
                        <line x1="12" y1="8" x2="12" y2="12"/>
                        <line x1="12" y1="16" x2="12.01" y2="16"/>
                    </svg>
                </div>
                <h3>Unable to Load Items</h3>
                <p id="browseErrorMessage"></p>
            </div>
            
            <div id="browseResults" class="browse-results" style="display: none;"></div>
        </div>
        <div class="modal-footer">
            <button class="btn-secondary" onclick="closeBrowseModal()">Close</button>
        </div>
    </div>
</div>

<!-- Request Modal -->
<div id="requestModal" class="modal">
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
            <button class="modal-close" onclick="closeRequestModal()">&times;</button>
        </div>
        <form method="POST" id="requestForm">
            <div class="modal-body">
                <input type="hidden" name="action" value="create_request">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                <input type="hidden" name="item_data" id="requestItemData" value="">
                
                <div id="requestPreview" class="request-preview"></div>
                
                <div class="form-group">
                    <label class="form-label">Quantity</label>
                    <input type="number" name="quantity" id="requestQuantity" min="1" max="10" value="1" class="form-input" required>
                </div>
                
                <div class="form-group">
                    <label class="form-label">Reason for Request</label>
                    <textarea name="reason" id="requestReason" rows="4" class="form-input" 
                              placeholder="Please explain why you need this item..." required></textarea>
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
                <button type="button" class="btn-secondary" onclick="closeRequestModal()">Cancel</button>
                <button type="submit" class="btn-primary">Submit Request</button>
            </div>
        </form>
    </div>
</div>

<!-- Status Update Modal -->
<div id="statusModal" class="modal">
    <div class="modal-content modal-sm">
        <div class="modal-header">
            <h2 class="modal-title">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="10"/>
                    <path d="M12 6v6l4 2"/>
                </svg>
                Update Item Status
            </h2>
            <button class="modal-close" onclick="closeStatusModal()">&times;</button>
        </div>
        <div class="modal-body">
            <div id="statusFormContent"></div>
        </div>
    </div>
</div>

<!-- Item Details Modal -->
<div id="detailsModal" class="modal">
    <div class="modal-content modal-lg">
        <div class="modal-header">
            <h2 class="modal-title">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <rect x="2" y="7" width="20" height="14" rx="2" ry="2"/>
                    <path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/>
                </svg>
                Item Details
            </h2>
            <button class="modal-close" onclick="closeDetailsModal()">&times;</button>
        </div>
        <div class="modal-body">
            <div id="detailsContent" class="details-content"></div>
        </div>
    </div>
</div>

<input type="hidden" id="csrfToken" value="<?php echo $csrf_token; ?>">

<script>
const csrfToken = document.getElementById('csrfToken').value;
let currentRequestItem = null;

// Helper functions
function escapeHtml(text) {
    if (!text) return '';
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

function formatNumber(num) {
    if (num === null || num === undefined) return '0.00';
    return parseFloat(num).toFixed(2).replace(/\d(?=(\d{3})+\.)/g, '$&,');
}

function ucfirst(str) {
    if (!str) return '';
    return str.charAt(0).toUpperCase() + str.slice(1);
}

// Browse modal functions
function openBrowseModal() {
    const modal = document.getElementById('browseModal');
    modal.style.display = 'flex';
    document.body.style.overflow = 'hidden';
    document.getElementById('browseSearch').value = '';
    searchItems();
}

function closeBrowseModal() {
    document.getElementById('browseModal').style.display = 'none';
    document.body.style.overflow = 'auto';
}

function searchItems() {
    const search = document.getElementById('browseSearch').value;
    const loading = document.getElementById('browseLoading');
    const results = document.getElementById('browseResults');
    const error = document.getElementById('browseError');
    
    loading.style.display = 'flex';
    results.style.display = 'none';
    error.style.display = 'none';
    
    let url = 'https://qcprotektado.com/api/items.php';
    if (search) {
        url += '?search=' + encodeURIComponent(search);
    }
    
    fetch(url)
        .then(response => response.json())
        .then(data => {
            loading.style.display = 'none';
            
            if (data.success && data.data && data.data.length > 0) {
                displayBrowseResults(data.data);
            } else {
                error.style.display = 'flex';
                document.getElementById('browseErrorMessage').textContent = 
                    'No items found. Try a different search term.';
            }
        })
        .catch(err => {
            console.error('Error:', err);
            loading.style.display = 'none';
            error.style.display = 'flex';
            document.getElementById('browseErrorMessage').textContent = 
                'Error loading items from API. Please try again.';
        });
}

function displayBrowseResults(items) {
    const results = document.getElementById('browseResults');
    let html = '';
    
    items.forEach(item => {
        html += `
            <div class="browse-item">
                <div class="browse-item-icon">
                    <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                        <rect x="2" y="7" width="20" height="14" rx="2" ry="2"/>
                        <path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/>
                    </svg>
                </div>
                <div class="browse-item-details">
                    <h4 class="browse-item-title">${escapeHtml(item.item_name)}</h4>
                    <p class="browse-item-code">${escapeHtml(item.item_code || 'No Code')}</p>
                    <p class="browse-item-category">${escapeHtml(item.category_name || 'Uncategorized')} • ${escapeHtml(item.item_type || 'Item')}</p>
                    ${item.brand ? `<p class="browse-item-brand">Brand: ${escapeHtml(item.brand)} ${item.model ? '/ ' + escapeHtml(item.model) : ''}</p>` : ''}
                    <p class="browse-item-price">₱${formatNumber(item.purchase_price)}</p>
                </div>
                <div class="browse-item-actions">
                    <button class="btn-request" onclick='openRequestModal(${JSON.stringify(item).replace(/'/g, "\\'")})'>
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

// Request modal functions
function openRequestModal(item) {
    currentRequestItem = item;
    
    document.getElementById('requestItemData').value = JSON.stringify(item);
    
    const preview = document.getElementById('requestPreview');
    preview.innerHTML = `
        <div class="request-preview-item">
            <div class="preview-icon">
                <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                    <rect x="2" y="7" width="20" height="14" rx="2" ry="2"/>
                    <path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/>
                </svg>
            </div>
            <div class="preview-details">
                <h4>${escapeHtml(item.item_name)}</h4>
                <p><strong>Code:</strong> ${escapeHtml(item.item_code || 'N/A')}</p>
                <p><strong>Category:</strong> ${escapeHtml(item.category_name || 'Uncategorized')}</p>
                <p><strong>Brand/Model:</strong> ${escapeHtml(item.brand || 'N/A')} ${item.model ? '/ ' + escapeHtml(item.model) : ''}</p>
                <p><strong>Price:</strong> ₱${formatNumber(item.purchase_price)}</p>
            </div>
        </div>
    `;
    
    document.getElementById('requestModal').style.display = 'flex';
    document.body.style.overflow = 'hidden';
    closeBrowseModal();
}

function closeRequestModal() {
    document.getElementById('requestModal').style.display = 'none';
    document.body.style.overflow = 'auto';
    currentRequestItem = null;
}

// View imported item
function viewImportedItem(itemId) {
    // Find the item in the items list or fetch it
    window.location.href = '?tab=all&search=id:' + itemId;
}

// Filter functions
function clearFilters() {
    const url = new URL(window.location.href);
    url.searchParams.delete('search');
    url.searchParams.delete('category');
    url.searchParams.delete('type');
    url.searchParams.delete('status');
    url.searchParams.delete('sort');
    url.searchParams.delete('order');
    url.searchParams.delete('page');
    url.searchParams.set('tab', '<?php echo $activeTab; ?>');
    window.location.href = url.toString();
}

// Status update functions
function showStatusForm(item) {
    const modal = document.getElementById('statusModal');
    const content = document.getElementById('statusFormContent');
    
    const statusOptions = ['available', 'in_use', 'maintenance', 'damaged', 'lost', 'retired'];
    const statusLabels = {
        'available': 'Available',
        'in_use': 'In Use',
        'maintenance': 'Maintenance',
        'damaged': 'Damaged',
        'lost': 'Lost',
        'retired': 'Retired'
    };
    
    const statusColors = {
        'available': '#10b981',
        'in_use': '#3b82f6',
        'maintenance': '#f59e0b',
        'damaged': '#ef4444',
        'lost': '#6b7280',
        'retired': '#8b5cf6'
    };
    
    let optionsHtml = '';
    statusOptions.forEach(status => {
        const color = statusColors[status] || '#6b7280';
        optionsHtml += `
            <label class="status-option ${item.status === status ? 'active' : ''}" style="border-color: ${color};">
                <input type="radio" name="new_status" value="${status}" ${item.status === status ? 'checked' : ''}>
                <span class="status-badge" style="background: ${color}20; color: ${color}; border-color: ${color};">
                    ${statusLabels[status]}
                </span>
            </label>
        `;
    });
    
    content.innerHTML = `
        <div class="status-form">
            <div class="item-summary">
                <strong>Item:</strong> ${escapeHtml(item.item_name)}<br>
                <strong>Code:</strong> ${escapeHtml(item.item_code)}<br>
                <strong>Current Status:</strong> 
                <span class="status-badge" style="background: ${statusColors[item.status]}20; color: ${statusColors[item.status]}; border-color: ${statusColors[item.status]};">
                    ${statusLabels[item.status] || ucfirst(item.status)}
                </span>
            </div>
            
            <div class="status-options">
                <h4>Select New Status:</h4>
                ${optionsHtml}
            </div>
            
            <div class="form-actions">
                <button class="btn-primary" onclick="updateStatus(${item.id})">Update Status</button>
                <button class="btn-secondary" onclick="closeStatusModal()">Cancel</button>
            </div>
            
            <div id="statusUpdateMessage" class="status-message"></div>
        </div>
    `;
    
    modal.style.display = 'flex';
    document.body.style.overflow = 'hidden';
}

function updateStatus(itemId) {
    const selectedStatus = document.querySelector('input[name="new_status"]:checked');
    if (!selectedStatus) {
        showStatusMessage('Please select a status', 'error');
        return;
    }
    
    const newStatus = selectedStatus.value;
    const messageDiv = document.getElementById('statusUpdateMessage');
    
    messageDiv.innerHTML = '<div class="spinner-small"></div> Updating status...';
    
    fetch(window.location.href, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
            'action': 'update_status',
            'item_id': itemId,
            'status': newStatus,
            'csrf_token': csrfToken
        })
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            messageDiv.innerHTML = '<div class="success-message">✅ Status updated successfully!</div>';
            setTimeout(() => window.location.reload(), 1000);
        } else {
            messageDiv.innerHTML = `<div class="error-message">❌ Error: ${data.error || 'Unknown error'}</div>`;
        }
    })
    .catch(error => {
        messageDiv.innerHTML = `<div class="error-message">❌ Error: ${error.message}</div>`;
    });
}

function showStatusMessage(message, type) {
    const messageDiv = document.getElementById('statusUpdateMessage');
    messageDiv.innerHTML = `<div class="${type}-message">${message}</div>`;
}

function closeStatusModal() {
    document.getElementById('statusModal').style.display = 'none';
    document.body.style.overflow = 'auto';
}

// Item details
function viewItemDetails(item) {
    const modal = document.getElementById('detailsModal');
    const content = document.getElementById('detailsContent');
    
    const purchaseDate = item.purchase_date ? new Date(item.purchase_date).toLocaleDateString('en-US', {
        year: 'numeric', month: 'long', day: 'numeric'
    }) : 'Not specified';
    
    const lastMaintenance = item.last_maintenance_date ? new Date(item.last_maintenance_date).toLocaleDateString('en-US', {
        year: 'numeric', month: 'long', day: 'numeric'
    }) : 'Not specified';
    
    const nextMaintenance = item.next_maintenance_date ? new Date(item.next_maintenance_date).toLocaleDateString('en-US', {
        year: 'numeric', month: 'long', day: 'numeric'
    }) : 'Not specified';
    
    const warrantyExpiry = item.warranty_expiry ? new Date(item.warranty_expiry).toLocaleDateString('en-US', {
        year: 'numeric', month: 'long', day: 'numeric'
    }) : 'Not specified';
    
    const statusColors = {
        'available': '#10b981', 'in_use': '#3b82f6', 'maintenance': '#f59e0b',
        'damaged': '#ef4444', 'lost': '#6b7280', 'retired': '#8b5cf6'
    };
    const statusColor = statusColors[item.status?.toLowerCase()] || '#6b7280';
    
    const location = [];
    if (item.location_section) location.push(`Section ${item.location_section}`);
    if (item.location_room) location.push(item.location_room);
    if (item.location_details) location.push(item.location_details);
    const locationStr = location.length > 0 ? location.join(' - ') : 'Location not specified';
    
    const detailsHTML = `
        <div class="details-header">
            <div class="item-icon-large">
                <svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                    <rect x="2" y="7" width="20" height="14" rx="2" ry="2"/>
                    <path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/>
                </svg>
            </div>
            <div class="item-basic-info">
                <h3 class="item-title-large">${escapeHtml(item.item_name || 'Unnamed Item')}</h3>
                <div class="item-code-large">${escapeHtml(item.item_code || 'No Code')}</div>
                <div class="item-meta-large">
                    <span class="meta-badge" style="background: ${statusColor}20; color: ${statusColor};">${escapeHtml(ucfirst(item.status || 'Unknown'))}</span>
                    <span class="meta-badge">${escapeHtml(item.category_name || 'Uncategorized')}</span>
                    <span class="meta-badge">${escapeHtml(ucfirst(item.item_type || 'Item'))}</span>
                </div>
            </div>
        </div>
        
        <div class="details-grid">
            <div class="details-section">
                <h4>General Information</h4>
                <div class="detail-item"><span class="detail-label">ID:</span><span class="detail-value">#${escapeHtml(item.id || 'N/A')}</span></div>
                <div class="detail-item"><span class="detail-label">Category:</span><span class="detail-value">${escapeHtml(item.category_name || 'N/A')}</span></div>
                <div class="detail-item"><span class="detail-label">Type:</span><span class="detail-value">${escapeHtml(ucfirst(item.item_type || 'N/A'))}</span></div>
                <div class="detail-item"><span class="detail-label">Condition:</span><span class="detail-value">${escapeHtml(ucfirst(item.condition || 'Good'))}</span></div>
                ${item.quantity > 1 ? `<div class="detail-item"><span class="detail-label">Quantity:</span><span class="detail-value">${item.quantity} (${item.available_quantity || item.quantity} available)</span></div>` : ''}
            </div>
            
            <div class="details-section">
                <h4>Technical Details</h4>
                <div class="detail-item"><span class="detail-label">Brand:</span><span class="detail-value">${escapeHtml(item.brand || 'Not specified')}</span></div>
                <div class="detail-item"><span class="detail-label">Model:</span><span class="detail-value">${escapeHtml(item.model || 'Not specified')}</span></div>
                <div class="detail-item"><span class="detail-label">Serial Number:</span><span class="detail-value">${escapeHtml(item.serial_number || 'Not specified')}</span></div>
            </div>
            
            <div class="details-section">
                <h4>Financial</h4>
                <div class="detail-item"><span class="detail-label">Purchase Price:</span><span class="detail-value price">₱${formatNumber(item.purchase_price)}</span></div>
                <div class="detail-item"><span class="detail-label">Current Value:</span><span class="detail-value price">₱${formatNumber(item.current_value || item.purchase_price)}</span></div>
                <div class="detail-item"><span class="detail-label">Depreciation:</span><span class="detail-value">${item.depreciation_rate || 0}% annually</span></div>
            </div>
            
            <div class="details-section">
                <h4>Location</h4>
                <div class="detail-item"><span class="detail-label">Location:</span><span class="detail-value location-code">${escapeHtml(locationStr)}</span></div>
            </div>
            
            <div class="details-section">
                <h4>Dates</h4>
                <div class="detail-item"><span class="detail-label">Purchase:</span><span class="detail-value">${escapeHtml(purchaseDate)}</span></div>
                <div class="detail-item"><span class="detail-label">Last Maintenance:</span><span class="detail-value">${escapeHtml(lastMaintenance)}</span></div>
                <div class="detail-item"><span class="detail-label">Next Maintenance:</span><span class="detail-value ${item.maintenance_overdue ? 'overdue' : ''}">${escapeHtml(nextMaintenance)}</span></div>
                <div class="detail-item"><span class="detail-label">Warranty:</span><span class="detail-value">${escapeHtml(warrantyExpiry)}</span></div>
            </div>
            
            ${item.description ? `
            <div class="details-section full-width">
                <h4>Description</h4>
                <div class="detail-notes">${escapeHtml(item.description)}</div>
            </div>
            ` : ''}
            
            ${item.notes ? `
            <div class="details-section full-width">
                <h4>Notes</h4>
                <div class="detail-notes">${escapeHtml(item.notes)}</div>
            </div>
            ` : ''}
        </div>
    `;
    
    content.innerHTML = detailsHTML;
    modal.style.display = 'flex';
    document.body.style.overflow = 'hidden';
}

function closeDetailsModal() {
    document.getElementById('detailsModal').style.display = 'none';
    document.body.style.overflow = 'auto';
}

// Export to CSV
function exportToCSV() {
    const items = <?php echo json_encode($filteredItems); ?>;
    if (!items.length) return;
    
    const headers = ['ID', 'Code', 'Name', 'Category', 'Type', 'Brand', 'Model', 'Serial', 'Status', 'Condition', 'Price', 'Value', 'Purchase Date'];
    const rows = items.map(item => [
        item.id || '', item.item_code || '', item.item_name || '', item.category_name || '', 
        item.item_type || '', item.brand || '', item.model || '', item.serial_number || '',
        item.status || '', item.condition || '', item.purchase_price || 0, item.current_value || 0,
        item.purchase_date || ''
    ]);
    
    const csvContent = [headers.join(','), ...rows.map(row => row.map(cell => `"${cell}"`).join(','))].join('\n');
    const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
    const link = document.createElement('a');
    const url = URL.createObjectURL(blob);
    link.setAttribute('href', url);
    link.setAttribute('download', `items_${new Date().toISOString().split('T')[0]}.csv`);
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}

// Close modals when clicking outside
window.addEventListener('click', function(event) {
    const modals = ['browseModal', 'requestModal', 'statusModal', 'detailsModal'];
    modals.forEach(id => {
        const modal = document.getElementById(id);
        if (event.target === modal) {
            if (id === 'browseModal') closeBrowseModal();
            if (id === 'requestModal') closeRequestModal();
            if (id === 'statusModal') closeStatusModal();
            if (id === 'detailsModal') closeDetailsModal();
        }
    });
});
</script>

<style>
/* Import Button Styles */
.btn-import {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px;
    background: var(--success);
    color: white;
    border: none;
    border-radius: var(--radius-sm);
    font-size: 0.75rem;
    font-weight: 500;
    cursor: pointer;
    transition: var(--transition);
}

.btn-import:hover {
    background: var(--success-dark);
    transform: translateY(-2px);
}

.btn-view {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px;
    background: var(--info);
    color: white;
    border: none;
    border-radius: var(--radius-sm);
    font-size: 0.75rem;
    font-weight: 500;
    cursor: pointer;
    transition: var(--transition);
}

.btn-view:hover {
    background: var(--primary-dark);
    transform: translateY(-2px);
}

/* Stat Icon for Imported */
.stat-icon.imported {
    background: linear-gradient(135deg, #8b5cf6, #7c3aed);
}

/* Request ID Badge */
.request-id-badge {
    font-family: monospace;
    font-size: 0.8rem;
    background: var(--gray-100);
    padding: 2px 6px;
    border-radius: 4px;
    color: var(--gray-700);
}

/* Small text in status cell */
.status-badge + small {
    display: block;
    margin-top: 4px;
    color: var(--gray-500);
    font-size: 0.7rem;
}

/* Base Styles */
:root {
    --primary: #4f46e5;
    --primary-dark: #4338ca;
    --primary-light: #eef2ff;
    --secondary: #10b981;
    --secondary-dark: #059669;
    --danger: #ef4444;
    --warning: #f59e0b;
    --success: #10b981;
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
    --radius-xl: 1.5rem;
    
    --transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
}

* {
    box-sizing: border-box;
}

.page-container {
    max-width: 1400px;
    margin: 0 auto;
    padding: 20px;
}

.page-header {
    margin-bottom: 30px;
}

.page-title {
    font-size: 2.5rem;
    font-weight: 700;
    color: var(--gray-900);
    margin-bottom: 8px;
    background: linear-gradient(135deg, var(--primary), var(--primary-dark));
    -webkit-background-clip: text;
    -webkit-text-fill-color: transparent;
}

.page-subtitle {
    font-size: 1.125rem;
    color: var(--gray-600);
    margin-bottom: 0;
}

.header-title-row {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 20px;
}

.header-actions {
    display: flex;
    gap: 12px;
    align-items: center;
}

.btn-request {
    display: flex;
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
    transition: var(--transition);
}

.btn-request:hover {
    transform: translateY(-2px);
    box-shadow: var(--shadow-md);
}

.alert {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px 16px;
    border-radius: var(--radius);
    margin-top: 16px;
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
    from { transform: translateY(-20px); opacity: 0; }
    to { transform: translateY(0); opacity: 1; }
}

/* Stats Grid */
.stats-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: 20px;
    margin-bottom: 24px;
}

.stat-card {
    background: white;
    border-radius: var(--radius-lg);
    padding: 20px;
    box-shadow: var(--shadow);
    display: flex;
    align-items: center;
    gap: 16px;
    transition: var(--transition);
    border: 1px solid var(--gray-200);
}

.stat-card:hover {
    transform: translateY(-2px);
    box-shadow: var(--shadow-md);
    border-color: var(--gray-300);
}

.stat-icon {
    width: 48px;
    height: 48px;
    border-radius: 12px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: white;
    flex-shrink: 0;
}

.stat-icon.total { background: linear-gradient(135deg, #6366f1, #4f46e5); }
.stat-icon.available { background: linear-gradient(135deg, #10b981, #059669); }
.stat-icon.in-use { background: linear-gradient(135deg, #3b82f6, #2563eb); }
.stat-icon.maintenance { background: linear-gradient(135deg, #f59e0b, #d97706); }
.stat-icon.pending { background: linear-gradient(135deg, #f59e0b, #d97706); }
.stat-icon.approved { background: linear-gradient(135deg, #10b981, #059669); }

.stat-details {
    flex: 1;
}

.stat-label {
    display: block;
    font-size: 0.75rem;
    color: var(--gray-500);
    text-transform: uppercase;
    letter-spacing: 0.5px;
    margin-bottom: 4px;
}

.stat-value {
    display: block;
    font-size: 1.5rem;
    font-weight: 700;
    color: var(--gray-800);
    line-height: 1.2;
}

/* Recent Requests Bar */
.recent-requests-bar {
    background: white;
    border-radius: var(--radius);
    padding: 12px 16px;
    margin-bottom: 20px;
    border: 1px solid var(--gray-200);
    display: flex;
    align-items: center;
    gap: 16px;
    flex-wrap: wrap;
}

.recent-label {
    display: flex;
    align-items: center;
    gap: 6px;
    color: var(--gray-600);
    font-size: 0.875rem;
    font-weight: 500;
}

.recent-list {
    display: flex;
    gap: 12px;
    flex-wrap: wrap;
}

.request-item {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 4px 10px;
    background: var(--gray-50);
    border-radius: 20px;
    font-size: 0.75rem;
    border: 1px solid var(--gray-200);
}

.request-item.pending { border-color: var(--warning); background: #fff7ed; }
.request-item.approved { border-color: var(--success); background: #f0fdf4; }
.request-item.rejected { border-color: var(--danger); background: #fef2f2; }

.request-id {
    font-family: monospace;
    font-weight: 600;
    color: var(--gray-700);
}

.request-title {
    color: var(--gray-600);
}

.request-status {
    padding: 2px 6px;
    border-radius: 12px;
    font-size: 0.7rem;
    font-weight: 600;
}

.request-status.status-pending { color: var(--warning); }
.request-status.status-approved { color: var(--success); }
.request-status.status-rejected { color: var(--danger); }
.request-status.status-imported { color: var(--primary); }

/* Tabs Navigation */
.tabs-navigation {
    display: flex;
    gap: 8px;
    margin-bottom: 20px;
    background: white;
    padding: 8px;
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow);
    border: 1px solid var(--gray-200);
}

.tab-btn {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 10px 20px;
    border-radius: var(--radius);
    font-weight: 600;
    font-size: 0.95rem;
    color: var(--gray-600);
    cursor: pointer;
    transition: var(--transition);
    text-decoration: none;
    flex: 1;
    justify-content: center;
    background: transparent;
    border: none;
}

.tab-btn:hover {
    background: var(--gray-50);
    color: var(--gray-800);
}

.tab-btn.active {
    background: linear-gradient(135deg, var(--primary-light), white);
    color: var(--primary);
    box-shadow: var(--shadow-sm);
}

.tab-count {
    background: var(--gray-200);
    color: var(--gray-700);
    padding: 2px 8px;
    border-radius: 16px;
    font-size: 0.75rem;
    font-weight: 500;
}

.tab-btn.active .tab-count {
    background: var(--primary);
    color: white;
}

/* Card Styles */
.card {
    background: white;
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-lg);
    overflow: hidden;
    margin-bottom: 24px;
}

/* Filters Section */
.filters-section {
    margin-bottom: 24px;
}

.filters-header {
    padding: 16px 24px;
    border-bottom: 1px solid var(--gray-200);
    background: linear-gradient(135deg, var(--gray-50), white);
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.filters-header h3 {
    margin: 0;
    font-size: 1.125rem;
    color: var(--gray-800);
    display: flex;
    align-items: center;
    gap: 8px;
}

.btn-clear-filters {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px;
    background: var(--gray-100);
    color: var(--gray-700);
    border: 1px solid var(--gray-300);
    border-radius: var(--radius);
    font-size: 0.875rem;
    font-weight: 500;
    cursor: pointer;
    transition: var(--transition);
    border: none;
}

.btn-clear-filters:hover {
    background: var(--gray-200);
}

.compact-grid {
    padding: 20px 24px;
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 20px;
    align-items: start;
}

.filter-group {
    display: flex;
    flex-direction: column;
    gap: 6px;
}

.filter-label {
    font-weight: 500;
    color: var(--gray-700);
    font-size: 0.875rem;
    display: flex;
    align-items: center;
    gap: 6px;
}

.search-input {
    padding: 8px 12px;
    border: 1px solid var(--gray-300);
    border-radius: var(--radius);
    font-size: 0.95rem;
    color: var(--gray-800);
    background: white;
    width: 100%;
    transition: var(--transition);
}

.search-input:focus {
    outline: none;
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
}

.form-select {
    padding: 8px 12px;
    border: 1px solid var(--gray-300);
    border-radius: var(--radius);
    background: white;
    color: var(--gray-800);
    font-size: 0.95rem;
    transition: var(--transition);
    width: 100%;
}

.form-select:focus {
    outline: none;
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
}

.sort-group {
    display: flex;
    gap: 8px;
}

.sort-select { flex: 2; }
.order-select { flex: 1; }

.filter-actions {
    display: flex;
    flex-direction: column;
    justify-content: flex-end;
}

.btn-apply-filters {
    display: flex;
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
    transition: var(--transition);
    width: 100%;
    justify-content: center;
    margin-top: 16px;
}

.btn-apply-filters:hover {
    transform: translateY(-2px);
    box-shadow: var(--shadow-md);
}

/* Results Section */
.results-section {
    margin-bottom: 24px;
}

.results-header {
    padding: 16px 24px;
    border-bottom: 1px solid var(--gray-200);
    background: linear-gradient(135deg, var(--gray-50), white);
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.results-header h3 {
    margin: 0;
    font-size: 1.125rem;
    color: var(--gray-800);
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}

.results-count {
    font-size: 0.875rem;
    color: var(--gray-600);
    background: var(--gray-100);
    padding: 4px 10px;
    border-radius: 16px;
    font-weight: 500;
    margin-left: 10px;
}

.results-actions {
    display: flex;
    gap: 10px;
}

.btn-export {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px;
    background: var(--success);
    color: white;
    border: none;
    border-radius: var(--radius);
    font-weight: 500;
    font-size: 0.875rem;
    cursor: pointer;
    transition: var(--transition);
}

.btn-export:hover:not(:disabled) {
    background: var(--secondary-dark);
    transform: translateY(-2px);
}

.btn-export:disabled {
    opacity: 0.5;
    cursor: not-allowed;
}

/* Items Grid */
.items-grid {
    padding: 24px;
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(380px, 1fr));
    gap: 20px;
    min-height: 400px;
}

@media (max-width: 768px) {
    .items-grid {
        grid-template-columns: 1fr;
        padding: 16px;
    }
}

/* Item Card */
.item-card {
    background: white;
    border: 1px solid var(--gray-200);
    border-radius: var(--radius-lg);
    padding: 20px;
    transition: var(--transition);
    display: flex;
    flex-direction: column;
    gap: 16px;
    height: 100%;
    position: relative;
    overflow: hidden;
}

.item-card:hover {
    border-color: var(--gray-300);
    box-shadow: var(--shadow-md);
    transform: translateY(-2px);
}

.item-card-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding-bottom: 12px;
    border-bottom: 1px solid var(--gray-200);
}

.item-code {
    font-family: monospace;
    font-size: 0.875rem;
    color: var(--gray-500);
    font-weight: 600;
    background: var(--gray-100);
    padding: 4px 8px;
    border-radius: var(--radius-sm);
}

.item-status {
    padding: 4px 10px;
    border-radius: 16px;
    font-size: 0.75rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    border: 1px solid;
}

.item-icon-container {
    display: flex;
    justify-content: center;
    align-items: center;
    padding: 12px 0;
    color: var(--primary);
    background: var(--primary-light);
    border-radius: var(--radius);
    margin-bottom: 4px;
}

.item-icon {
    width: 48px;
    height: 48px;
}

.item-details {
    flex: 1;
}

.item-name {
    margin: 0 0 8px 0;
    font-size: 1.1rem;
    font-weight: 600;
    color: var(--gray-900);
    line-height: 1.4;
}

.item-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-bottom: 12px;
}

.meta-tag {
    font-size: 0.7rem;
    padding: 2px 8px;
    border-radius: 12px;
    background: var(--gray-100);
    color: var(--gray-600);
}

.category-tag {
    background: #e0f2fe;
    color: #0369a1;
}

.type-tag {
    background: #f3e8ff;
    color: #7c3aed;
}

.item-specs {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 12px;
    font-size: 0.85rem;
    color: var(--gray-600);
}

.spec-item {
    display: inline-flex;
    align-items: center;
    gap: 4px;
}

.item-location {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 0.85rem;
    color: var(--gray-600);
    margin-bottom: 12px;
    padding: 6px 10px;
    background: var(--gray-50);
    border-radius: var(--radius);
    border-left: 3px solid var(--info);
}

.item-financial {
    display: flex;
    gap: 16px;
    padding: 12px 0;
    border-top: 1px dashed var(--gray-200);
    border-bottom: 1px dashed var(--gray-200);
}

.price-info {
    flex: 1;
}

.price-label {
    font-size: 0.7rem;
    color: var(--gray-500);
    text-transform: uppercase;
    letter-spacing: 0.5px;
    margin-bottom: 4px;
}

.price-value {
    font-weight: 600;
    color: var(--gray-800);
    font-size: 0.95rem;
}

.price-value.current {
    color: var(--success);
}

.item-quantity {
    padding: 8px 0;
}

.quantity-badge {
    background: var(--gray-100);
    color: var(--gray-700);
    font-size: 0.8rem;
    padding: 4px 8px;
    border-radius: var(--radius);
    border: 1px solid var(--gray-300);
}

.item-actions {
    display: flex;
    gap: 8px;
    padding-top: 12px;
    border-top: 1px solid var(--gray-200);
}

.btn-action {
    flex: 1;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    padding: 8px 12px;
    border: none;
    border-radius: var(--radius);
    font-weight: 500;
    font-size: 0.875rem;
    cursor: pointer;
    transition: var(--transition);
}

.btn-action:hover {
    transform: translateY(-2px);
    box-shadow: var(--shadow-sm);
}

.btn-view-details {
    background: var(--gray-200);
    color: var(--gray-700);
}

.btn-view-details:hover {
    background: var(--gray-300);
}

.btn-status {
    background: var(--info);
    color: white;
}

.btn-status:hover {
    background: var(--primary);
}

/* Requests Table */
.requests-section {
    margin-top: 20px;
}

.section-header {
    padding: 16px 24px;
    border-bottom: 1px solid var(--gray-200);
    background: linear-gradient(135deg, var(--gray-50), white);
}

.section-header h3 {
    margin: 0;
    font-size: 1.125rem;
    color: var(--gray-800);
    display: flex;
    align-items: center;
    gap: 8px;
}

.requests-table {
    overflow-x: auto;
}

.requests-table table {
    width: 100%;
    border-collapse: collapse;
}

.requests-table th {
    text-align: left;
    padding: 14px 16px;
    background: var(--gray-50);
    color: var(--gray-600);
    font-size: 0.75rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    border-bottom: 1px solid var(--gray-200);
}

.requests-table td {
    padding: 14px 16px;
    color: var(--gray-700);
    font-size: 0.875rem;
    border-bottom: 1px solid var(--gray-200);
}

.requests-table tr:hover td {
    background: var(--gray-50);
}

.request-id-badge {
    font-family: monospace;
    font-size: 0.8rem;
    background: var(--gray-100);
    padding: 2px 6px;
    border-radius: 4px;
}

/* Status Badges */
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

/* Modal Styles */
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
    align-items: center;
    justify-content: center;
}

@keyframes fadeIn {
    from { opacity: 0; }
    to { opacity: 1; }
}

.modal-content {
    position: relative;
    background-color: white;
    width: 90%;
    max-width: 600px;
    border-radius: var(--radius-xl);
    box-shadow: var(--shadow-xl);
    animation: slideIn 0.3s ease;
    max-height: 90vh;
    display: flex;
    flex-direction: column;
}

.modal-lg {
    max-width: 900px;
}

.modal-sm {
    max-width: 450px;
}

@keyframes slideIn {
    from {
        transform: translateY(-50px);
        opacity: 0;
    }
    to {
        transform: translateY(0);
        opacity: 1;
    }
}

.modal-header {
    padding: 20px 24px;
    background: linear-gradient(135deg, var(--primary), var(--primary-dark));
    color: white;
    border-radius: var(--radius-xl) var(--radius-xl) 0 0;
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
    transition: var(--transition);
    line-height: 1;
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

.search-input-group input {
    border: none;
    background: transparent;
    padding: 8px 0;
    font-size: 0.95rem;
    color: var(--gray-800);
    width: 100%;
    outline: none;
}

.search-input-group svg {
    color: var(--gray-400);
    flex-shrink: 0;
}

.btn-search {
    padding: 12px 24px;
    background: var(--primary);
    color: white;
    border: none;
    border-radius: var(--radius);
    font-weight: 500;
    cursor: pointer;
    transition: var(--transition);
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
    transition: var(--transition);
}

.browse-item:hover {
    border-color: var(--primary);
    box-shadow: var(--shadow-md);
    transform: translateY(-2px);
}

.browse-item-icon {
    width: 48px;
    height: 48px;
    background: var(--primary-light);
    border-radius: 8px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--primary);
    flex-shrink: 0;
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

.browse-item-code {
    font-size: 0.75rem;
    color: var(--gray-500);
    font-family: monospace;
    margin-bottom: 4px;
}

.browse-item-category {
    font-size: 0.75rem;
    color: var(--gray-600);
    margin-bottom: 4px;
}

.browse-item-brand {
    font-size: 0.75rem;
    color: var(--gray-500);
    margin-bottom: 4px;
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
    transition: var(--transition);
    display: inline-flex;
    align-items: center;
    gap: 4px;
    white-space: nowrap;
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

.preview-icon {
    width: 60px;
    height: 60px;
    background: var(--primary-light);
    border-radius: 8px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--primary);
    flex-shrink: 0;
}

.preview-details {
    flex: 1;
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

/* Form Styles */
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
    transition: var(--transition);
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

/* Status Form */
.status-form {
    padding: 10px 0;
}

.item-summary {
    background: var(--gray-50);
    padding: 15px;
    border-radius: var(--radius);
    margin-bottom: 20px;
    border: 1px solid var(--gray-200);
    line-height: 1.8;
}

.status-options {
    margin-bottom: 20px;
}

.status-options h4 {
    margin-bottom: 15px;
    color: var(--gray-700);
    font-size: 0.95rem;
}

.status-option {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 10px;
    padding: 10px;
    border: 2px solid transparent;
    border-radius: var(--radius);
    transition: var(--transition);
    cursor: pointer;
}

.status-option:hover {
    background: var(--gray-50);
}

.status-option.active {
    background: var(--primary-light);
}

.status-option input[type="radio"] {
    margin: 0;
    width: 16px;
    height: 16px;
}

.form-actions {
    display: flex;
    gap: 10px;
    margin: 20px 0;
}

.btn-primary, .btn-secondary {
    padding: 10px 20px;
    border: none;
    border-radius: var(--radius);
    font-weight: 600;
    font-size: 0.95rem;
    cursor: pointer;
    transition: var(--transition);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
}

.btn-primary {
    background: linear-gradient(135deg, var(--primary), var(--primary-dark));
    color: white;
}

.btn-primary:hover {
    transform: translateY(-2px);
    box-shadow: var(--shadow-md);
}

.btn-secondary {
    background: var(--gray-200);
    color: var(--gray-700);
}

.btn-secondary:hover {
    background: var(--gray-300);
}

.status-message {
    margin-top: 15px;
    padding: 10px;
    border-radius: var(--radius);
    text-align: center;
}

.spinner-small {
    display: inline-block;
    width: 20px;
    height: 20px;
    border: 3px solid var(--gray-200);
    border-top: 3px solid var(--primary);
    border-radius: 50%;
    animation: spin 1s linear infinite;
    margin-right: 10px;
    vertical-align: middle;
}

.success-message {
    background: #d1fae5;
    color: #065f46;
    padding: 10px;
    border-radius: var(--radius);
    border: 1px solid #34d399;
}

.error-message {
    background: #fee2e2;
    color: #991b1b;
    padding: 10px;
    border-radius: var(--radius);
    border: 1px solid #f87171;
}

/* Loading State */
.loading-state {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 60px 20px;
    text-align: center;
}

.spinner {
    width: 40px;
    height: 40px;
    border: 4px solid var(--gray-200);
    border-top: 4px solid var(--primary);
    border-radius: 50%;
    animation: spin 1s linear infinite;
    margin-bottom: 16px;
}

@keyframes spin {
    0% { transform: rotate(0deg); }
    100% { transform: rotate(360deg); }
}

/* Empty State */
.empty-state {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 60px 20px;
    text-align: center;
    min-height: 400px;
}

.empty-icon {
    color: var(--gray-300);
    margin-bottom: 20px;
}

.empty-state h3 {
    margin: 0 0 12px 0;
    color: var(--gray-700);
    font-size: 1.25rem;
}

.empty-state p {
    margin: 0 0 20px 0;
    color: var(--gray-500);
    max-width: 400px;
    line-height: 1.6;
}

.empty-state.error {
    background: #fef2f2;
    border-radius: var(--radius);
}

/* Details Modal */
.details-header {
    display: flex;
    gap: 24px;
    margin-bottom: 30px;
    padding-bottom: 20px;
    border-bottom: 2px solid var(--gray-200);
}

.item-icon-large {
    width: 80px;
    height: 80px;
    background: var(--primary-light);
    border-radius: 16px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--primary);
    flex-shrink: 0;
}

.item-basic-info {
    flex: 1;
}

.item-title-large {
    margin: 0 0 6px 0;
    font-size: 1.8rem;
    color: var(--gray-900);
    font-weight: 600;
}

.item-code-large {
    font-family: monospace;
    font-size: 1rem;
    color: var(--gray-500);
    margin-bottom: 12px;
}

.item-meta-large {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
}

.meta-badge {
    padding: 4px 12px;
    border-radius: 20px;
    font-size: 0.8rem;
    font-weight: 500;
    background: var(--gray-100);
    color: var(--gray-700);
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
    margin: 0 0 15px 0;
    color: var(--gray-800);
    font-size: 1rem;
    padding-bottom: 10px;
    border-bottom: 1px solid var(--gray-200);
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.detail-item {
    margin-bottom: 12px;
    display: flex;
    flex-wrap: wrap;
}

.detail-label {
    width: 120px;
    font-size: 0.8rem;
    color: var(--gray-500);
    font-weight: 500;
}

.detail-value {
    flex: 1;
    font-weight: 500;
    color: var(--gray-800);
    font-size: 0.9rem;
    word-break: break-word;
}

.detail-value.price {
    color: var(--success);
    font-weight: 600;
}

.detail-value.overdue {
    color: var(--danger);
    font-weight: 600;
}

.location-code {
    font-family: monospace;
    background: white;
    padding: 4px 8px;
    border-radius: var(--radius-sm);
    border: 1px solid var(--gray-300);
    display: inline-block;
}

.detail-notes {
    font-size: 0.95rem;
    color: var(--gray-600);
    line-height: 1.6;
    padding: 12px;
    background: white;
    border-radius: var(--radius);
    border: 1px solid var(--gray-200);
}

/* Pagination */
.pagination-container {
    padding: 20px 24px;
    border-top: 1px solid var(--gray-200);
    background: var(--gray-50);
    display: flex;
    flex-direction: column;
    gap: 16px;
    align-items: center;
}

.pagination-info {
    font-size: 0.875rem;
    color: var(--gray-600);
    font-weight: 500;
}

.pagination {
    display: flex;
    align-items: center;
    gap: 12px;
}

.pagination-btn {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px;
    background: white;
    color: var(--gray-700);
    border: 1px solid var(--gray-300);
    border-radius: var(--radius);
    font-weight: 500;
    font-size: 0.875rem;
    cursor: pointer;
    transition: var(--transition);
    text-decoration: none;
}

.pagination-btn:hover:not(.disabled) {
    background: var(--gray-50);
    border-color: var(--gray-400);
    text-decoration: none;
}

.pagination-btn.disabled {
    opacity: 0.5;
    cursor: not-allowed;
    pointer-events: none;
}

.pagination-pages {
    display: flex;
    gap: 4px;
}

.page-number {
    width: 32px;
    height: 32px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: var(--radius);
    border: 1px solid var(--gray-300);
    background: white;
    color: var(--gray-700);
    cursor: pointer;
    font-weight: 500;
    font-size: 0.875rem;
    transition: var(--transition);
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
    padding: 0 6px;
    color: var(--gray-400);
}

/* Responsive */
@media (max-width: 1024px) {
    .page-title { font-size: 2rem; }
    .header-title-row { flex-direction: column; align-items: stretch; gap: 16px; }
    .stats-grid { grid-template-columns: repeat(2, 1fr); }
    .compact-grid { grid-template-columns: 1fr; }
    .sort-group { flex-direction: column; }
    .tabs-navigation { flex-direction: column; }
}

@media (max-width: 768px) {
    .page-container { padding: 16px; }
    .page-title { font-size: 1.75rem; }
    .stats-grid { grid-template-columns: 1fr; }
    .items-grid { grid-template-columns: 1fr; padding: 16px; }
    .item-financial { flex-direction: column; gap: 8px; }
    .details-header { flex-direction: column; align-items: center; text-align: center; }
    .details-grid { grid-template-columns: 1fr; }
    .detail-item { flex-direction: column; }
    .detail-label { width: 100%; margin-bottom: 4px; }
    .modal-content { width: 95%; margin: 2% auto; }
    .pagination { flex-direction: column; gap: 12px; }
    .pagination-pages { order: -1; }
    .recent-requests-bar { flex-direction: column; align-items: flex-start; }
    .recent-list { width: 100%; overflow-x: auto; padding-bottom: 8px; }
    .item-actions { flex-direction: column; }
    .form-actions { flex-direction: column; }
    .browse-search { flex-direction: column; }
    .btn-search { width: 100%; }
    .browse-results { grid-template-columns: 1fr; }
    .browse-item { flex-direction: column; }
    .browse-item-actions { align-self: flex-end; }
}
</style>

<?php 
// Helper function for building pagination URLs
function buildPaginationUrl($page) {
    $params = $_GET;
    $params['page'] = $page;
    return http_build_query($params);
}

include __DIR__ . '/_footer.php'; 
?>